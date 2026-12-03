<?php

namespace App\Infrastructure\Copilot\Budget;

use App\Application\Copilot\Contracts\BudgetRepository;
use App\Models\UserBudget;
use App\Models\WorkflowTokenUsage;
use Illuminate\Support\Facades\DB;

class EloquentBudgetRepository implements BudgetRepository
{
    public function getOrCreateCurrentPeriod(int $userId, ?int $budgetLimit = null): UserBudget
    {
        return UserBudget::getOrCreateCurrentPeriod($userId, $budgetLimit);
    }

    public function lockBudget(int $id): ?UserBudget
    {
        return UserBudget::where('id', $id)->lockForUpdate()->first();
    }

    public function reserveTokens(UserBudget $budget, int $amount): bool
    {
        return $budget->reserveTokens($amount);
    }

    public function createTokenUsage(array $attributes): WorkflowTokenUsage
    {
        return WorkflowTokenUsage::create($attributes);
    }

    public function findTokenUsage(int $id): ?WorkflowTokenUsage
    {
        return WorkflowTokenUsage::where('id', $id)->first();
    }

    public function lockTokenUsage(int $id): ?WorkflowTokenUsage
    {
        return WorkflowTokenUsage::where('id', $id)->lockForUpdate()->first();
    }

    public function updateTokenUsage(WorkflowTokenUsage $ledger, array $attributes): void
    {
        $ledger->update($attributes);
    }

    public function reconcileReservation(UserBudget $budget, int $reserved, int $actualInput, int $actualOutput): void
    {
        $budget->reconcileReservation($reserved, $actualInput, $actualOutput);
    }

    public function releaseReservation(UserBudget $budget, int $amount): void
    {
        $budget->releaseReservation($amount);
    }

    public function markUnknownConsumption(UserBudget $budget, int $reserved): void
    {
        $budget->markUnknownConsumption($reserved);
    }

    public function inTransaction(callable $operation): mixed
    {
        return DB::transaction($operation);
    }
}
