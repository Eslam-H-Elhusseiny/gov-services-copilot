<?php

namespace App\Application\Copilot\Agents;

/**
 * FR-04 Agent 1: Checks whether the incoming request has enough initial context
 * to proceed to regulatory retrieval.
 */
final class EligibilityIdentifierAgent
{
    /**
     * @return array{sufficient: bool, missing: list<string>}
     */
    public function analyze(string $question): array
    {
        $trimmed = trim($question);

        if ($trimmed === '' || mb_strlen($trimmed) < 5) {
            return [
                'sufficient' => false,
                'missing' => ['Please describe the citizen service or situation in more detail.'],
            ];
        }

        return [
            'sufficient' => true,
            'missing' => [],
        ];
    }
}
