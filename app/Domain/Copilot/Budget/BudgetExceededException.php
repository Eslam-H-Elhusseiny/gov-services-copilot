<?php

namespace App\Domain\Copilot\Budget;

use RuntimeException;

/**
 * Thrown when the monthly token budget hard cut-off is reached.
 *
 * Reservation failures are not provider errors and are not retryable;
 * the caller must surface a budget-exceeded outcome to the user.
 */
class BudgetExceededException extends RuntimeException
{
    public function __construct(
        public string $provider,
        string $message = 'Monthly token budget exhausted.',
        public int $remainingTokens = 0,
    ) {
        parent::__construct($message);
    }
}
