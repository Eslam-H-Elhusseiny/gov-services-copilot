<?php

namespace App\Domain\Copilot;

use InvalidArgumentException;

/**
 * Enforces valid state transitions for FR-05 Workflow Orchestration.
 */
final class WorkflowStateMachine
{
    /**
     * @var array<string, list<WorkflowState>>
     */
    private const TRANSITIONS = [
        WorkflowState::Received->value => [
            WorkflowState::EligibilityCheck,
            WorkflowState::Cancelled,
            WorkflowState::Failed,
        ],
        WorkflowState::EligibilityCheck->value => [
            WorkflowState::ProcedureResolution,
            WorkflowState::NeedsInformation,
            WorkflowState::Failed,
            WorkflowState::Cancelled,
        ],
        WorkflowState::ProcedureResolution->value => [
            WorkflowState::ResponseDrafting,
            WorkflowState::NeedsInformation,
            WorkflowState::Failed,
            WorkflowState::Cancelled,
        ],
        WorkflowState::ResponseDrafting->value => [
            WorkflowState::PendingApproval,
            WorkflowState::NeedsInformation,
            WorkflowState::Failed,
            WorkflowState::Cancelled,
        ],
        WorkflowState::NeedsInformation->value => [
            WorkflowState::EligibilityCheck,
            WorkflowState::Cancelled,
            WorkflowState::Failed,
        ],
        WorkflowState::PendingApproval->value => [
            WorkflowState::Approved,
            WorkflowState::Completed,
            WorkflowState::Rejected,
            WorkflowState::Cancelled,
            WorkflowState::Failed,
        ],
        WorkflowState::Approved->value => [
            WorkflowState::Completed,
            WorkflowState::Failed,
        ],
        WorkflowState::Rejected->value => [
            WorkflowState::Completed,
        ],
        WorkflowState::Completed->value => [],
        WorkflowState::Failed->value => [],
        WorkflowState::Cancelled->value => [],
    ];

    public function canTransition(WorkflowState $from, WorkflowState $to): bool
    {
        return in_array($to, self::TRANSITIONS[$from->value] ?? [], true);
    }

    public function transition(WorkflowState $from, WorkflowState $to): WorkflowState
    {
        if (! $this->canTransition($from, $to)) {
            throw new InvalidArgumentException(sprintf(
                'Invalid workflow state transition from %s to %s.',
                $from->value,
                $to->value,
            ));
        }

        return $to;
    }

    /**
     * @return list<WorkflowState>
     */
    public function allowedNextStates(WorkflowState $from): array
    {
        return self::TRANSITIONS[$from->value] ?? [];
    }
}
