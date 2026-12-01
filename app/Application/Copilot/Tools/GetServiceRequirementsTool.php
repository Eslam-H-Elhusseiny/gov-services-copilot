<?php

namespace App\Application\Copilot\Tools;

use App\Application\Copilot\Answer\AnswerStatus;
use App\Application\Copilot\Answer\EvidenceAssessor;
use App\Domain\Copilot\Retrieval\RetrievalOutcome;
use App\Domain\Copilot\Retrieval\RetrievedChunk;

/**
 * FR-04 tool: organizes service requirements from already-retrieved evidence.
 * Accepts the RetrievalOutcome produced by SearchRegulationsTool to avoid a
 * second retrieval pass. Never invents requirements.
 */
final class GetServiceRequirementsTool implements WorkflowTool
{
    public function __construct(private EvidenceAssessor $assessor) {}

    public function name(): string
    {
        return 'get_service_requirements';
    }

    public function execute(int $userId, array $input): array
    {
        $outcome = $input['outcome'] ?? null;
        $question = (string) ($input['question'] ?? '');

        if (! $outcome instanceof RetrievalOutcome) {
            return [
                'status' => AnswerStatus::Refused->value,
                'reason' => 'No regulatory evidence was provided.',
                'requirements' => [],
                'chunks' => [],
                'citations' => [],
            ];
        }

        $assessment = $this->assessor->assessDetailed($outcome, $question);
        $status = $assessment['status'];

        if ($status !== AnswerStatus::Answered) {
            return [
                'status' => $status->value,
                'reason' => $assessment['reason'],
                'requirements' => [],
                'chunks' => $outcome->chunks,
                'citations' => $this->citations($outcome->chunks),
            ];
        }

        $filtered = $this->assessor->filterConflicting($outcome->chunks);

        if ($filtered === null || $filtered === []) {
            return [
                'status' => AnswerStatus::ClarificationRequired->value,
                'reason' => 'Conflicting document versions require clarification.',
                'requirements' => [],
                'chunks' => $outcome->chunks,
                'citations' => $this->citations($outcome->chunks),
            ];
        }

        $requirements = [];

        foreach ($filtered as $chunk) {
            $requirements[] = [
                'content' => $chunk->content,
                'citation' => $this->cite($chunk),
            ];
        }

        return [
            'status' => AnswerStatus::Answered->value,
            'reason' => $assessment['reason'],
            'requirements' => $requirements,
            'chunks' => $filtered,
            'citations' => $this->citations($filtered),
        ];
    }

    /**
     * @param  array<int, RetrievedChunk>  $chunks
     * @return array<int, array<string, mixed>>
     */
    private function citations(array $chunks): array
    {
        $citations = [];

        foreach ($chunks as $index => $chunk) {
            $citations[] = ['n' => $index + 1] + $this->cite($chunk);
        }

        return $citations;
    }

    /**
     * @return array<string, mixed>
     */
    private function cite(RetrievedChunk $chunk): array
    {
        return [
            'document_id' => $chunk->documentId,
            'document_version_id' => $chunk->documentVersionId,
            'filename' => $chunk->filename,
            'page_number' => $chunk->pageNumber,
            'section' => $chunk->section,
            'clause' => $chunk->clause,
        ];
    }
}
