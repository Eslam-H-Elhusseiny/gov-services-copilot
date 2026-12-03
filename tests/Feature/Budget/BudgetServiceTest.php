<?php

namespace Tests\Feature\Budget;

use App\Application\Copilot\Budget\BudgetService;
use App\Models\User;
use App\Models\UserBudget;
use App\Models\WorkflowTokenUsage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BudgetServiceTest extends TestCase
{
    use RefreshDatabase;

    private function officer(): User
    {
        return User::factory()->create(['role' => 'officer']);
    }

    public function test_new_officer_receives_default_monthly_budget_of_50000_tokens(): void
    {
        $user = $this->officer();
        $service = app(BudgetService::class);

        $budget = $service->getOrCreateCurrentBudget($user->id);

        $this->assertSame(50000, (int) $budget->budget_limit);
        $this->assertSame(0, (int) $budget->consumed_tokens);
        $this->assertSame(0, (int) $budget->reserved_tokens);
        $this->assertSame(50000, (int) $budget->getAvailableTokensAttribute());
    }

    public function test_existing_custom_budget_limit_is_preserved(): void
    {
        $user = $this->officer();
        $service = app(BudgetService::class);

        UserBudget::create([
            'user_id' => $user->id,
            'period_start' => now()->startOfMonth()->toDateString(),
            'period_end' => now()->endOfMonth()->toDateString(),
            'budget_limit' => 100000,
            'consumed_tokens' => 0,
            'reserved_tokens' => 0,
        ]);

        $budget = $service->getOrCreateCurrentBudget($user->id);

        $this->assertSame(100000, (int) $budget->budget_limit);
        $this->assertSame(100000, (int) $budget->getAvailableTokensAttribute());
    }

    public function test_two_monthly_periods_create_separate_budget_records(): void
    {
        $user = $this->officer();
        $service = app(BudgetService::class);

        $january = $service->getOrCreateCurrentBudget($user->id);
        $january->period_start = '2026-01-01';
        $january->period_end = '2026-01-31';
        $january->save();

        $february = UserBudget::getOrCreateCurrentPeriod($user->id, 50000);
        $february->period_start = '2026-02-01';
        $february->period_end = '2026-02-28';
        $february->save();

        $this->assertCount(2, $user->budgets);
        $this->assertNotSame($january->id, $february->id);
    }

    public function test_reservation_succeeds_when_sufficient_tokens_remain(): void
    {
        $user = $this->officer();
        $service = app(BudgetService::class);

        $ledger = $service->reserve($user->id, 5000, [
            'provider' => 'groq',
            'model' => 'openai/gpt-oss-120b',
            'step' => 'eligibility_identifier',
            'attempt_number' => 1,
        ]);

        $this->assertNotNull($ledger);
        $this->assertSame('reserved', $ledger->status);
        $this->assertSame(5000, (int) $ledger->reserved_tokens);
        $this->assertSame(5000, (int) $ledger->estimated_input_tokens);

        $budget = UserBudget::getOrCreateCurrentPeriod($user->id);
        $this->assertSame(45000, (int) $budget->getAvailableTokensAttribute());
    }

    public function test_reservation_is_rejected_when_remaining_budget_is_insufficient(): void
    {
        $user = $this->officer();
        $service = app(BudgetService::class);

        $service->reserve($user->id, 49000, [
            'provider' => 'groq',
            'model' => 'openai/gpt-oss-120b',
        ]);

        $ledger = $service->reserve($user->id, 2000, [
            'provider' => 'groq',
            'model' => 'openai/gpt-oss-120b',
        ]);

        $this->assertNull($ledger);
        $budget = UserBudget::getOrCreateCurrentPeriod($user->id);
        $this->assertSame(1000, (int) $budget->getAvailableTokensAttribute());
        $this->assertSame(49000, (int) $budget->reserved_tokens);
    }

    public function test_consumed_and_reserved_tokens_are_calculated_correctly(): void
    {
        $user = $this->officer();
        $service = app(BudgetService::class);

        $service->reserve($user->id, 3000, [
            'provider' => 'groq',
            'model' => 'openai/gpt-oss-120b',
        ]);

        $budget = UserBudget::getOrCreateCurrentPeriod($user->id);
        $this->assertSame(0, (int) $budget->consumed_tokens);
        $this->assertSame(3000, (int) $budget->reserved_tokens);
        $this->assertSame(47000, (int) $budget->getAvailableTokensAttribute());
    }

    public function test_successful_reconciliation_updates_actual_usage_and_releases_reservation(): void
    {
        $user = $this->officer();
        $service = app(BudgetService::class);

        $ledger = $service->reserve($user->id, 5000, [
            'provider' => 'groq',
            'model' => 'openai/gpt-oss-120b',
        ]);

        $service->reconcile($ledger->id, 4200, 800, 'completed');

        $ledger->refresh();
        $this->assertSame('completed', $ledger->status);
        $this->assertSame(4200, (int) $ledger->actual_input_tokens);
        $this->assertSame(800, (int) $ledger->actual_output_tokens);
        $this->assertSame(5000, (int) $ledger->actual_total_tokens);

        $budget = UserBudget::getOrCreateCurrentPeriod($user->id);
        $this->assertSame(5000, (int) $budget->consumed_tokens);
        $this->assertSame(0, (int) $budget->reserved_tokens);
        $this->assertSame(45000, (int) $budget->getAvailableTokensAttribute());
    }

    public function test_actual_usage_greater_than_reservation_is_recorded_accurately(): void
    {
        $user = $this->officer();
        $service = app(BudgetService::class);

        $ledger = $service->reserve($user->id, 1000, [
            'provider' => 'groq',
            'model' => 'openai/gpt-oss-120b',
        ]);

        $service->reconcile($ledger->id, 7000, 1000, 'completed');

        $ledger->refresh();
        $this->assertSame('completed', $ledger->status);
        $this->assertSame(8000, (int) $ledger->actual_total_tokens);

        $budget = UserBudget::getOrCreateCurrentPeriod($user->id);
        $this->assertSame(8000, (int) $budget->consumed_tokens);
        $this->assertSame(0, (int) $budget->reserved_tokens);
        $this->assertSame(42000, (int) $budget->getAvailableTokensAttribute());
    }

    public function test_released_reservation_is_not_counted_as_consumed(): void
    {
        $user = $this->officer();
        $service = app(BudgetService::class);

        $ledger = $service->reserve($user->id, 3000, [
            'provider' => 'groq',
            'model' => 'openai/gpt-oss-120b',
        ]);

        $service->release($ledger->id);

        $ledger->refresh();
        $this->assertSame('released', $ledger->status);

        $budget = UserBudget::getOrCreateCurrentPeriod($user->id);
        $this->assertSame(0, (int) $budget->consumed_tokens);
        $this->assertSame(0, (int) $budget->reserved_tokens);
        $this->assertSame(50000, (int) $budget->getAvailableTokensAttribute());
    }

    public function test_unknown_usage_is_conservatively_accounted_for(): void
    {
        $user = $this->officer();
        $service = app(BudgetService::class);

        $ledger = $service->reserve($user->id, 4000, [
            'provider' => 'groq',
            'model' => 'openai/gpt-oss-120b',
        ]);

        $service->markUnknown($ledger->id);

        $ledger->refresh();
        $this->assertSame('unknown', $ledger->status);

        $budget = UserBudget::getOrCreateCurrentPeriod($user->id);
        $this->assertSame(4000, (int) $budget->consumed_tokens);
        $this->assertSame(0, (int) $budget->reserved_tokens);
        $this->assertSame(46000, (int) $budget->getAvailableTokensAttribute());
    }

    public function test_reconciliation_is_idempotent(): void
    {
        $user = $this->officer();
        $service = app(BudgetService::class);

        $ledger = $service->reserve($user->id, 3000, [
            'provider' => 'groq',
            'model' => 'openai/gpt-oss-120b',
        ]);

        $service->reconcile($ledger->id, 2500, 500, 'completed');

        $service->reconcile($ledger->id, 9999, 9999, 'completed');

        $ledger->refresh();
        $this->assertSame('completed', $ledger->status);
        $this->assertSame(2500, (int) $ledger->actual_input_tokens);
        $this->assertSame(500, (int) $ledger->actual_output_tokens);
        $this->assertSame(3000, (int) $ledger->actual_total_tokens);

        $budget = UserBudget::getOrCreateCurrentPeriod($user->id);
        $this->assertSame(3000, (int) $budget->consumed_tokens);
        $this->assertSame(0, (int) $budget->reserved_tokens);
    }

    public function test_old_outstanding_reservation_can_be_reconciled_after_new_monthly_period_begins(): void
    {
        $user = $this->officer();
        $service = app(BudgetService::class);

        $oldPeriod = UserBudget::create([
            'user_id' => $user->id,
            'period_start' => '2026-01-01',
            'period_end' => '2026-01-31',
            'budget_limit' => 50000,
            'consumed_tokens' => 0,
            'reserved_tokens' => 2000,
        ]);

        $oldLedger = WorkflowTokenUsage::create([
            'user_id' => $user->id,
            'user_budget_id' => $oldPeriod->id,
            'workflow_run_id' => null,
            'step' => 'eligibility_identifier',
            'provider' => 'groq',
            'model' => 'openai/gpt-oss-120b',
            'attempt_number' => 1,
            'estimated_input_tokens' => 2000,
            'reserved_tokens' => 2000,
            'status' => 'reserved',
        ]);

        $currentBudget = $service->getOrCreateCurrentBudget($user->id);

        $service->reconcile($oldLedger->id, 1800, 200, 'completed');

        $oldPeriod->refresh();
        $this->assertSame(2000, (int) $oldPeriod->consumed_tokens);
        $this->assertSame(0, (int) $oldPeriod->reserved_tokens);

        $currentBudget->refresh();
        $this->assertSame(0, (int) $currentBudget->consumed_tokens);
        $this->assertSame(0, (int) $currentBudget->reserved_tokens);
    }

    public function test_budget_summary_returns_current_period_balances(): void
    {
        $user = $this->officer();
        $service = app(BudgetService::class);

        $service->reserve($user->id, 3000, [
            'provider' => 'groq',
            'model' => 'openai/gpt-oss-120b',
        ]);

        $summary = $service->getSummary($user->id);

        $this->assertSame($user->id, $summary['user_id']);
        $this->assertSame(50000, $summary['budget_limit']);
        $this->assertSame(0, $summary['consumed_tokens']);
        $this->assertSame(3000, $summary['reserved_tokens']);
        $this->assertSame(47000, $summary['available_tokens']);
    }
}
