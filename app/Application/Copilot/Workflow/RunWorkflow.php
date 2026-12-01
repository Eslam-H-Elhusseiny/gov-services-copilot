<?php

namespace App\Application\Copilot\Workflow;

use App\Application\Copilot\Contracts\CaseRepository;
use App\Domain\Copilot\WorkflowState;
use RuntimeException;

/**
 * Application entry point that executes an existing workflow run.
 *
 * Persistence is owned entirely by WorkflowRunStore (via the orchestrator);
 * this use case performs no run/step writes. Concurrency is guarded by the
 * store's conditional state update (CAS) on the first transition, not by the
 * read-only pre-check below.
 */
final class RunWorkflow
{
    public function __construct(
        private CaseRepository $cases,
        private WorkflowOrchestrator $orchestrator,
    ) {}

    public function handle(int $runId, int $userId, string $question, ?string $model = null, int $limit = 5): WorkflowResult
    {
        $run = $this->cases->findRunForUser($runId, $userId);

        if ($run === null) {
            throw new RuntimeException('Workflow run not found or not authorized.');
        }

        if ($run['state'] !== WorkflowState::Received) {
            throw new RuntimeException(sprintf(
                'Workflow run %d is not executable in state %s.',
                $runId,
                $run['state']->value,
            ));
        }

        return $this->orchestrator->run($runId, $userId, $question, $model, $limit);
    }
}
