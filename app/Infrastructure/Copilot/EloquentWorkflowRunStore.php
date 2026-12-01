<?php

namespace App\Infrastructure\Copilot;

use App\Application\Copilot\Contracts\WorkflowRunStore;
use App\Domain\Copilot\WorkflowState;
use App\Domain\Copilot\WorkflowStateMachine;
use App\Models\WorkflowRun;
use App\Models\WorkflowStep;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * Single writer for `workflow_runs` and `workflow_steps` during execution.
 *
 * Each operation commits immediately so already-completed history survives a
 * later failure. State changes are only performed through recordTransition().
 */
class EloquentWorkflowRunStore implements WorkflowRunStore
{
    public function __construct(private WorkflowStateMachine $stateMachine) {}

    public function recordTransition(
        int $runId,
        WorkflowState $from,
        WorkflowState $to,
        array $input = [],
        array $output = [],
    ): void {
        if (! $this->stateMachine->canTransition($from, $to)) {
            throw new InvalidArgumentException(sprintf(
                'Invalid workflow transition from %s to %s.',
                $from->value,
                $to->value,
            ));
        }

        DB::transaction(function () use ($runId, $from, $to, $input, $output): void {
            $affected = WorkflowRun::whereKey($runId)
                ->where('current_state', $from->value)
                ->update(['current_state' => $to->value]);

            if ($affected === 0) {
                throw new RuntimeException(sprintf(
                    'Workflow run %d is not in state %s; transition rejected.',
                    $runId,
                    $from->value,
                ));
            }

            WorkflowStep::create([
                'workflow_run_id' => $runId,
                'step_type' => WorkflowStep::TYPE_STATE,
                'name' => $from->value.' → '.$to->value,
                'input' => $input,
                'output' => $output,
                'status' => 'completed',
                'created_at' => now(),
            ]);
        });
    }

    public function appendStep(
        int $runId,
        string $stepType,
        string $name,
        array $input = [],
        array $output = [],
        string $status = 'completed',
        ?string $errorMessage = null,
        ?int $durationMs = null,
    ): void {
        if (! in_array($stepType, [WorkflowStep::TYPE_AGENT, WorkflowStep::TYPE_TOOL], true)) {
            throw new InvalidArgumentException(sprintf('Invalid workflow step type [%s].', $stepType));
        }

        WorkflowStep::create([
            'workflow_run_id' => $runId,
            'step_type' => $stepType,
            'name' => $name,
            'input' => $input,
            'output' => $output,
            'status' => $status,
            'error_message' => $errorMessage,
            'duration_ms' => $durationMs,
            'created_at' => now(),
        ]);
    }

    public function saveDraft(int $runId, string $draft): void
    {
        WorkflowRun::whereKey($runId)->update(['draft_response' => $draft]);
    }

    public function setFallback(int $runId, string $reason, array $context = []): void
    {
        WorkflowStep::create([
            'workflow_run_id' => $runId,
            'step_type' => WorkflowStep::TYPE_TOOL,
            'name' => 'plain_rag_fallback',
            'input' => [],
            'output' => array_merge(['is_fallback' => true, 'reason' => $reason], $context),
            'status' => 'completed',
            'created_at' => now(),
        ]);
    }

    public function recordTransitionWithClarification(
        int $runId,
        WorkflowState $from,
        WorkflowState $to,
        string $additionalInfo,
    ): void {
        if (! $this->stateMachine->canTransition($from, $to)) {
            throw new InvalidArgumentException(sprintf(
                'Invalid workflow transition from %s to %s.',
                $from->value,
                $to->value,
            ));
        }

        DB::transaction(function () use ($runId, $from, $to, $additionalInfo): void {
            $affected = WorkflowRun::whereKey($runId)
                ->where('current_state', $from->value)
                ->update(['current_state' => $to->value]);

            if ($affected === 0) {
                throw new RuntimeException(sprintf(
                    'Workflow run %d is not in state %s; transition rejected.',
                    $runId,
                    $from->value,
                ));
            }

            WorkflowStep::create([
                'workflow_run_id' => $runId,
                'step_type' => WorkflowStep::TYPE_STATE,
                'name' => $from->value.' → '.$to->value,
                'input' => [],
                'output' => [],
                'status' => 'completed',
                'created_at' => now(),
            ]);

            WorkflowStep::create([
                'workflow_run_id' => $runId,
                'step_type' => WorkflowStep::TYPE_AGENT,
                'name' => 'officer_clarification',
                'input' => [],
                'output' => ['additional_information' => $additionalInfo],
                'status' => 'completed',
                'created_at' => now(),
            ]);
        });
    }
}
