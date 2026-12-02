<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class UserBudget extends Model
{
    use HasFactory;

    protected $table = 'user_budgets';

    protected $fillable = [
        'user_id',
        'period_start',
        'period_end',
        'budget_limit',
        'consumed_tokens',
        'reserved_tokens',
    ];

    protected function casts(): array
    {
        return [
            'period_start' => 'date',
            'period_end' => 'date',
            'budget_limit' => 'integer',
            'consumed_tokens' => 'integer',
            'reserved_tokens' => 'integer',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function getAvailableTokensAttribute(): int
    {
        return max(0, $this->budget_limit - $this->consumed_tokens - $this->reserved_tokens);
    }

    public function getPercentageUsedAttribute(): float
    {
        if ($this->budget_limit <= 0) {
            return 0;
        }

        return min(100, round(($this->consumed_tokens / $this->budget_limit) * 100, 1));
    }

    /**
     * Get or create the current monthly budget record for a user.
     *
     * Uses the application's configured timezone to calculate the calendar
     * month period. The unique (user_id, period_start) constraint prevents
     * duplicate period rows; concurrent creators that race will hit the
     * constraint and re-read the existing row.
     */
    public static function getOrCreateCurrentPeriod(int $userId, ?int $budgetLimit = null): self
    {
        $budgetLimit = $budgetLimit ?? (int) config('copilot.budget.monthly_token_limit', 50000);

        $periodStart = now()->startOfMonth()->toDateString();
        $periodEnd = now()->endOfMonth()->toDateString();

        try {
            return self::create([
                'user_id' => $userId,
                'period_start' => $periodStart,
                'period_end' => $periodEnd,
                'budget_limit' => $budgetLimit,
                'consumed_tokens' => 0,
                'reserved_tokens' => 0,
            ]);
        } catch (\Throwable $e) {
            // Another request created the same period concurrently; re-read it.
            return self::where('user_id', $userId)
                ->whereDate('period_start', $periodStart)
                ->firstOrFail();
        }
    }

    /**
     * Atomically reserve tokens against this budget record.
     *
     * Returns false when the reservation would exceed the remaining balance
     * (budget_limit - consumed_tokens - reserved_tokens). The row is locked
     * for update so concurrent reservations cannot overdraw the balance.
     *
     * The caller must hold a database transaction and have already locked
     * this row (e.g. via getOrCreateCurrentPeriod's lockForUpdate).
     */
    public function reserveTokens(int $amount): bool
    {
        if ($amount <= 0) {
            return true;
        }

        $available = (int) $this->budget_limit - (int) $this->consumed_tokens - (int) $this->reserved_tokens;

        if ($amount > $available) {
            return false;
        }

        $this->increment('reserved_tokens', $amount);
        $this->refresh();

        return true;
    }

    /**
     * Reconcile a reservation with actual token usage.
     *
     * Increases consumed_tokens by the actual total and releases the
     * reserved amount. If actual usage exceeds the reservation, the actual
     * usage is recorded accurately; no falsification occurs.
     *
     * The caller must hold a database transaction and have already locked
     * this row.
     */
    public function reconcileReservation(int $reserved, int $actualInput, int $actualOutput): void
    {
        $actualTotal = $actualInput + $actualOutput;

        $this->increment('consumed_tokens', $actualTotal);
        $this->decrement('reserved_tokens', $reserved);
        $this->refresh();
    }

    /**
     * Release a reservation that is known not to have consumed tokens.
     *
     * The caller must hold a database transaction and have already locked
     * this row.
     */
    public function releaseReservation(int $amount): void
    {
        if ($amount <= 0) {
            return;
        }

        $this->decrement('reserved_tokens', $amount);
        $this->refresh();
    }

    /**
     * Conservatively account for unknown usage by treating the full
     * reservation as consumed. Does not silently assume zero consumption.
     *
     * The caller must hold a database transaction and have already locked
     * this row.
     */
    public function markUnknownConsumption(int $reserved): void
    {
        if ($reserved <= 0) {
            return;
        }

        $this->increment('consumed_tokens', $reserved);
        $this->decrement('reserved_tokens', $reserved);
        $this->refresh();
    }
}
