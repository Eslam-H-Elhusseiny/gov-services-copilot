<?php

namespace App\Application\Copilot\Agents;

use App\Application\Copilot\Answer\AnswerStatus;
use App\Application\Copilot\Answer\EvidenceAssessor;
use App\Application\Copilot\Retrieval\RetrieveKnowledge;
use App\Domain\Copilot\Retrieval\RetrievedChunk;

/**
 * FR-04 Agent 2: Retrieves relevant regulatory evidence and assesses
 * whether it is sufficient, incomplete/conflicting, or insufficient.
 */
final class ProcedureResolverAgent
{
    public function __construct(
        private RetrieveKnowledge $retrieve,
        private EvidenceAssessor $assessor,
    ) {}

    /**
     * @return array{
     *     status: AnswerStatus,
     *     reason: string,
     *     chunks: array<int, RetrievedChunk>
     * }
     */
    public function resolve(int $userId, string $question, int $limit = 5): array
    {
        $outcome = $this->retrieve->handle($userId, $question, $limit);
        $assessment = $this->assessor->assessDetailed($outcome, $question);
        $status = $assessment['status'];

        if ($status !== AnswerStatus::Answered) {
            return [
                'status' => $status,
                'reason' => $assessment['reason'],
                'chunks' => $outcome->chunks,
            ];
        }

        $filtered = $this->assessor->filterConflicting($outcome->chunks);

        if ($filtered === null || $filtered === []) {
            return [
                'status' => AnswerStatus::ClarificationRequired,
                'reason' => 'Conflicting document versions require clarification.',
                'chunks' => $outcome->chunks,
            ];
        }

        return [
            'status' => AnswerStatus::Answered,
            'reason' => $assessment['reason'],
            'chunks' => $filtered,
        ];
    }
}
