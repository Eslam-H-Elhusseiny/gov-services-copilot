<?php

namespace App\Infrastructure\Copilot\Workflow;

use App\Application\Copilot\Workflow\WorkflowEventPublisher;
use App\Models\WorkflowRunEvent;
use Illuminate\Support\Facades\DB;

final class DatabaseWorkflowEventPublisher implements WorkflowEventPublisher
{
    /**
     * @param  array<string, mixed>  $payload
     */
    public function publish(int $workflowRunId, string $type, array $payload = []): WorkflowRunEvent
    {
        return DB::transaction(function () use ($workflowRunId, $type, $payload): WorkflowRunEvent {
            $nextSequence = (int) WorkflowRunEvent::where('workflow_run_id', $workflowRunId)->max('sequence') + 1;

            return WorkflowRunEvent::create([
                'workflow_run_id' => $workflowRunId,
                'sequence' => $nextSequence,
                'type' => $type,
                'payload' => $payload,
                'created_at' => now(),
            ]);
        });
    }
}
