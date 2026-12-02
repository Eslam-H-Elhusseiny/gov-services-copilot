<?php

namespace App\Application\Copilot\Tools;

use App\Application\Copilot\Retrieval\RetrieveKnowledge;

/**
 * FR-04 tool: retrieves regulatory evidence via the existing retrieval service.
 * Does not query Qdrant directly and does not duplicate retrieval logic.
 */
final class SearchRegulationsTool implements WorkflowTool
{
    public function __construct(private RetrieveKnowledge $retrieve) {}

    public function name(): string
    {
        return 'search_regulations';
    }

    public function execute(int $userId, array $input): array
    {
        $query = (string) ($input['query'] ?? '');
        $limit = (int) ($input['limit'] ?? 5);

        $outcome = $this->retrieve->handle($userId, $query, $limit);

        return [
            'query' => $query,
            'outcome' => $outcome,
            'chunks' => $outcome->chunks,
        ];
    }
}
