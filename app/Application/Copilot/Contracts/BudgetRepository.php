<?php

namespace App\Application\Copilot\Contracts;

use App\Models\UserBudget;
use App\Models\WorkflowTokenUsage;

interface BudgetRepository
{
    public function getOrCreateCurrentPeriod(int $userId, ?int $budgetLimit = null): UserBudget;

    public function lockBudget(int $id): ?UserBudget;

    public function reserveTokens(UserBudget $budget, int $amount): bool;

    public function createTokenUsage(array $attributes): WorkflowTokenUsage;

    public function findTokenUsage(int $id): ?WorkflowTokenUsage;

    public function lockTokenUsage(int $id): ?WorkflowTokenUsage;

    public function updateTokenUsage(WorkflowTokenUsage $ledger, array $attributes): void;

    public function reconcileReservation(UserBudget $budget, int $reserved, int $actualInput, int $actualOutput): void;

    public function releaseReservation(UserBudget $budget, int $amount): void;

    public function markUnknownConsumption(UserBudget $budget, int $reserved): void;

    public function inTransaction(callable $operation): mixed;
}
