<?php

namespace App\Application\Copilot\Contracts;

use App\Domain\Copilot\WorkflowState;

/**
 * Single persistence owner for workflow execution data (FR-05).
 *
 * During workflow execution this is the ONLY writer of `workflow_runs`
 * state and `workflow_steps` rows. The orchestrator, agents, tools and
 * Livewire components must not write these tables directly.
 */
interface WorkflowRunStore
{
    /**
     * Atomically update the run's current_state and append exactly one
     * state-transition step (step_type = state).
     *
     * Both the state change and the step row commit together or not at all.
     */
    public function recordTransition(
        int $runId,
        WorkflowState $from,
        WorkflowState $to,
        array $input = [],
        array $output = [],
    ): void;

    /**
     * Append an agent or tool step. Never modifies the run's current_state.
     *
     * @param  string  $stepType  One of WorkflowStep::TYPE_AGENT or TYPE_TOOL.
     * @param  string  $status  One of the workflow_steps status enum values.
     */
    public function appendStep(
        int $runId,
        string $stepType,
        string $name,
        array $input = [],
        array $output = [],
        string $status = 'completed',
        ?string $errorMessage = null,
        ?int $durationMs = null,
    ): void;

    /**
     * Persist the generated draft response. Never modifies the run's state.
     */
    public function saveDraft(int $runId, string $draft): void;

    /**
     * Atomically transition the run's state AND append an officer_clarification
     * step. Both commit together or not at all, preserving CAS semantics.
     */
    public function recordTransitionWithClarification(
        int $runId,
        WorkflowState $from,
        WorkflowState $to,
        string $additionalInfo,
    ): void;
}
