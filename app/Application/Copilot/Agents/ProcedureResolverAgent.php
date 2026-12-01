<?php

namespace App\Application\Copilot\Agents;

use App\Application\Copilot\Answer\AnswerStatus;
use App\Application\Copilot\Tools\GetServiceRequirementsTool;
use App\Application\Copilot\Tools\SearchRegulationsTool;
use App\Domain\Copilot\Retrieval\RetrievalOutcome;
use App\Domain\Copilot\Retrieval\RetrievedChunk;

/**
 * FR-04 Agent 2: Retrieves relevant regulatory evidence and organizes the
 * supported requirements, preserving the existing assessment/decision behavior.
 */
final class ProcedureResolverAgent
{
    public function __construct(
        private SearchRegulationsTool $search,
        private GetServiceRequirementsTool $requirements,
    ) {}

    /**
     * @return array{
     *     status: AnswerStatus,
     *     reason: string,
     *     chunks: array<int, RetrievedChunk>
     * }
     */
    public function resolve(int $userId, string $question, int $limit = 5, ?RetrievalOutcome $outcome = null): array
    {
        if ($outcome === null) {
            $search = $this->search->execute($userId, ['query' => $question, 'limit' => $limit]);
            $outcome = $search['outcome'];
        }

        $requirements = $this->requirements->execute($userId, [
            'outcome' => $outcome,
            'question' => $question,
        ]);

        return [
            'status' => AnswerStatus::from($requirements['status']),
            'reason' => $requirements['reason'],
            'chunks' => $requirements['chunks'] ?? $outcome->chunks,
        ];
    }
}
