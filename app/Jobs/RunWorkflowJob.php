<?php

namespace App\Jobs;

use App\Application\Copilot\Workflow\WorkflowEventPublisher;
use App\Application\Copilot\Workflow\WorkflowOrchestrator;
use App\Domain\Copilot\WorkflowState;
use App\Models\WorkflowRun;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

final class RunWorkflowJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public function __construct(
        public readonly int $workflowRunId,
        public readonly int $userId,
        public readonly string $question,
        public readonly ?string $model = null,
    ) {
        $this->onQueue('default');
    }

    public function handle(WorkflowOrchestrator $orchestrator, WorkflowEventPublisher $publisher): void
    {
        $run = WorkflowRun::find($this->workflowRunId);

        if ($run === null) {
            return;
        }

        // Prevent duplicate execution if already started, completed, or cancelled.
        if ($run->current_state !== WorkflowState::Received->value || $run->cancellation_requested_at !== null) {
            return;
        }

        $orchestrator->runForRun($run, $this->userId, $this->question, $this->model, $publisher);
    }
}
