<?php

namespace App\Application\Copilot\Workflow;

use App\Application\Copilot\Contracts\CaseRepository;
use App\Domain\Copilot\WorkflowState;
use App\Models\WorkflowRun;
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

    public function resume(int $runId, int $userId, string $additionalInfo, ?string $model = null, int $limit = 5): WorkflowResult
    {
        $run = $this->cases->findRunForUser($runId, $userId);

        if ($run === null) {
            throw new RuntimeException('Workflow run not found or not authorized.');
        }

        if ($run['state'] !== WorkflowState::NeedsInformation) {
            throw new RuntimeException(sprintf(
                'Workflow run %d is not resumable in state %s.',
                $runId,
                $run['state']->value,
            ));
        }

        $additionalInfo = trim($additionalInfo);

        if ($additionalInfo === '' || mb_strlen($additionalInfo) < 5) {
            throw new RuntimeException('Additional information must be at least 5 characters.');
        }

        $originalSituation = (string) ($run['situation'] ?? '');

        $priorClarifications = [];
        $runModel = WorkflowRun::find($runId);
        if ($runModel !== null) {
            foreach ($runModel->steps()->where('name', 'officer_clarification')->orderBy('created_at')->get() as $step) {
                $output = is_array($step->output) ? $step->output : [];
                if (isset($output['additional_information']) && is_string($output['additional_information'])) {
                    $priorClarifications[] = $output['additional_information'];
                }
            }
        }

        $parts = [];
        if (trim($originalSituation) !== '') {
            $parts[] = 'Original situation: '.$originalSituation;
        }
        foreach ($priorClarifications as $index => $prior) {
            $parts[] = 'Officer clarification '.($index + 1).': '.$prior;
        }
        $parts[] = 'Additional information: '.$additionalInfo;

        $combinedQuestion = implode("\n\n", $parts);

        return $this->orchestrator->resume(
            $runId,
            $userId,
            $combinedQuestion,
            $additionalInfo,
            $model,
            $limit,
        );
    }
}
