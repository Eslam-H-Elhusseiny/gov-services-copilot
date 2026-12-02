<?php

namespace App\Application\Copilot\Tools;

use App\Application\Copilot\Contracts\CaseRepository;

/**
 * FR-04 side-effecting tool: submits an approved official response.
 *
 * This tool performs a genuine write (transition APPROVED → COMPLETED) and is
 * protected by persisted approval validation at the repository boundary. It is
 * never injected into autonomous agents; it is invoked only by the approval
 * application flow after an officer approves.
 */
final class SubmitOfficialResponseTool implements WorkflowTool
{
    public function __construct(private CaseRepository $cases) {}

    public function name(): string
    {
        return 'submit_official_response';
    }

    public function execute(int $userId, array $input): array
    {
        $runId = (int) ($input['run_id'] ?? 0);

        if ($runId <= 0) {
            return ['submitted' => false, 'error' => 'run_id is required.'];
        }

        $this->cases->submitApprovedResponse($runId, $userId);

        return ['submitted' => true];
    }
}
