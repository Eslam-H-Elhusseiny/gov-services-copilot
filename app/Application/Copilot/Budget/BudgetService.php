<?php

namespace App\Application\Copilot\Budget;

use App\Models\UserBudget;
use App\Models\WorkflowTokenUsage;
use Illuminate\Support\Facades\DB;

class BudgetService
{
    /**
     * Get or create the current monthly budget record for a user.
     *
     * The returned row is locked for update within a transaction so that
     * concurrent callers cannot overdraw the balance.
     */
    public function getOrCreateCurrentBudget(int $userId, ?int $budgetLimit = null): UserBudget
    {
        return UserBudget::getOrCreateCurrentPeriod($userId, $budgetLimit);
    }

    /**
     * Estimate and reserve tokens for a provider attempt.
     *
     * Creates a `workflow_token_usages` record with status `reserved` and
     * atomically reserves the tokens against the user's current monthly
     * budget. Returns null when the reservation would exceed the remaining
     * budget (hard cut-off).
     *
     * @param  array{workflow_run_id?: int|null, step?: string|null, provider?: string, model?: string, attempt_number?: int, budget_limit?: int|null}  $context
     */
    public function reserve(int $userId, int $estimatedInputTokens, array $context = []): ?WorkflowTokenUsage
    {
        return DB::transaction(function () use ($userId, $estimatedInputTokens, $context) {
            $budget = UserBudget::getOrCreateCurrentPeriod(
                $userId,
                $context['budget_limit'] ?? null
            );

            // Re-lock the row so the balance check and reservation are atomic.
            $budget = UserBudget::where('id', $budget->id)->lockForUpdate()->first();

            if (! $budget->reserveTokens($estimatedInputTokens)) {
                return null;
            }

            return WorkflowTokenUsage::create([
                'user_id' => $userId,
                'user_budget_id' => $budget->id,
                'workflow_run_id' => $context['workflow_run_id'] ?? null,
                'step' => $context['step'] ?? null,
                'provider' => $context['provider'] ?? '',
                'model' => $context['model'] ?? '',
                'attempt_number' => $context['attempt_number'] ?? 1,
                'estimated_input_tokens' => $estimatedInputTokens,
                'reserved_tokens' => $estimatedInputTokens,
                'status' => 'reserved',
            ]);
        });
    }

    /**
     * Reconcile a reservation with actual usage.
     *
     * Idempotent: only ledger records still in `reserved` status are
     * updated. Already-completed, released, or unknown records are left
     * untouched.
     *
     * For `completed`: consumed_tokens increases by actual usage, the
     * reservation is released, and actual token fields are recorded.
     * For `unknown`: the full reservation is conservatively counted as
     * consumed. For `released`: the reservation is simply released.
     */
    public function reconcile(int $ledgerId, ?int $actualInput = null, ?int $actualOutput = null, string $status = 'completed'): void
    {
        DB::transaction(function () use ($ledgerId, $actualInput, $actualOutput, $status) {
            // Read without lock first to discover the budget id, then lock
            // in a consistent order (budget before ledger) to avoid deadlocks.
            $ledger = WorkflowTokenUsage::where('id', $ledgerId)->first();

            if ($ledger === null || $ledger->status !== 'reserved' || $ledger->user_budget_id === null) {
                return;
            }

            $budget = UserBudget::where('id', $ledger->user_budget_id)->lockForUpdate()->first();

            if ($budget === null) {
                return;
            }

            // Re-read the ledger now that the budget is locked, to ensure
            // we are acting on the latest committed state.
            $ledger = WorkflowTokenUsage::where('id', $ledgerId)->lockForUpdate()->first();

            if ($ledger === null || $ledger->status !== 'reserved') {
                return;
            }

            $actualInput = $actualInput ?? 0;
            $actualOutput = $actualOutput ?? 0;
            $actualTotal = $actualInput + $actualOutput;

            match ($status) {
                'completed' => $this->reconcileCompleted($budget, $ledger, $actualInput, $actualOutput, $actualTotal),
                'unknown' => $this->reconcileUnknown($budget, $ledger),
                'released' => $this->reconcileReleased($budget, $ledger),
            };
        });
    }

    /**
     * Release a reservation that is known not to have consumed tokens.
     */
    public function release(int $ledgerId): void
    {
        $this->reconcile($ledgerId, null, null, 'released');
    }

    /**
     * Mark a reservation as unknown usage, conservatively counted as consumed.
     */
    public function markUnknown(int $ledgerId): void
    {
        $this->reconcile($ledgerId, null, null, 'unknown');
    }

    /**
     * Get a budget summary for a user: current period balances and totals.
     */
    public function getSummary(int $userId): array
    {
        $budget = UserBudget::getOrCreateCurrentPeriod($userId);

        return [
            'user_id' => $userId,
            'period_start' => $budget->period_start,
            'period_end' => $budget->period_end,
            'budget_limit' => (int) $budget->budget_limit,
            'consumed_tokens' => (int) $budget->consumed_tokens,
            'reserved_tokens' => (int) $budget->reserved_tokens,
            'available_tokens' => (int) $budget->getAvailableTokensAttribute(),
            'percentage_used' => $budget->getPercentageUsedAttribute(),
        ];
    }

    private function reconcileCompleted(UserBudget $budget, WorkflowTokenUsage $ledger, int $actualInput, int $actualOutput, int $actualTotal): void
    {
        $budget->reconcileReservation($ledger->reserved_tokens, $actualInput, $actualOutput);

        $ledger->update([
            'actual_input_tokens' => $actualInput,
            'actual_output_tokens' => $actualOutput,
            'actual_total_tokens' => $actualTotal,
            'status' => 'completed',
        ]);
    }

    private function reconcileUnknown(UserBudget $budget, WorkflowTokenUsage $ledger): void
    {
        $budget->markUnknownConsumption($ledger->reserved_tokens);

        $ledger->update([
            'status' => 'unknown',
        ]);
    }

    private function reconcileReleased(UserBudget $budget, WorkflowTokenUsage $ledger): void
    {
        $budget->releaseReservation($ledger->reserved_tokens);

        $ledger->update([
            'status' => 'released',
        ]);
    }
}
