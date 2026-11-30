<?php

namespace App\Application\Copilot\Answer;

use App\Domain\Copilot\Retrieval\RetrievalOutcome;
use App\Domain\Copilot\Retrieval\RetrievedChunk;

/**
 * Deterministic MVP evidence assessment.
 *
 * Limitations:
 * - Incompleteness is detected only via narrow phrases from the synthetic corpus.
 * - Out-of-corpus detection relies on empty retrieval.
 * - Conflicting versions are not resolved automatically; they require clarification.
 */
final class EvidenceAssessor
{
    private const INCOMPLETENESS_MARKERS = [
        'intentionally incomplete',
        'incomplete zoning rule',
        'not fully specified',
        'not specified in this document',
        'must clarify',
        'clarify the applicable conditions',
    ];

    private const MIN_CONTENT_LENGTH = 20;

    public function assess(RetrievalOutcome $outcome, string $question): AnswerStatus
    {
        return $this->assessDetailed($outcome, $question)['status'];
    }

    /**
     * @return array{status: AnswerStatus, reason: string, indicators: array<string, bool>}
     */
    public function assessDetailed(RetrievalOutcome $outcome, string $question): array
    {
        $indicators = [
            'empty_retrieval' => false,
            'insufficient_content' => false,
            'incomplete_markers' => false,
            'conflict' => false,
        ];

        if ($outcome->chunks === []) {
            $indicators['empty_retrieval'] = true;

            return ['status' => AnswerStatus::Refused, 'reason' => 'No retrieved chunks.', 'indicators' => $indicators];
        }

        $hasSubstantiveContent = false;
        foreach ($outcome->chunks as $chunk) {
            if (strlen(trim($chunk->content)) >= self::MIN_CONTENT_LENGTH) {
                $hasSubstantiveContent = true;
                break;
            }
        }

        if (! $hasSubstantiveContent) {
            $indicators['insufficient_content'] = true;

            return ['status' => AnswerStatus::Refused, 'reason' => 'Retrieved chunks have no substantive content.', 'indicators' => $indicators];
        }

        $blob = strtolower(implode(' ', array_map(static fn ($chunk) => $chunk->content, $outcome->chunks)));

        foreach (self::INCOMPLETENESS_MARKERS as $marker) {
            if (str_contains($blob, $marker)) {
                $indicators['incomplete_markers'] = true;

                return ['status' => AnswerStatus::ClarificationRequired, 'reason' => 'Incompleteness markers present in the evidence.', 'indicators' => $indicators];
            }
        }

        if ($this->hasConflict($outcome->chunks)) {
            $indicators['conflict'] = true;

            return ['status' => AnswerStatus::ClarificationRequired, 'reason' => 'Conflicting document versions require clarification.', 'indicators' => $indicators];
        }

        return ['status' => AnswerStatus::Answered, 'reason' => 'Sufficient evidence is available.', 'indicators' => $indicators];
    }

    /**
     * No automatic version resolution: conflicting logical documents require clarification.
     *
     * @param  array<int, RetrievedChunk>  $chunks
     * @return array<int, RetrievedChunk>|null
     */
    public function filterConflicting(array $chunks): ?array
    {
        $groups = [];

        foreach ($chunks as $chunk) {
            $groups[$this->logicalDocumentKey($chunk)][] = $chunk;
        }

        foreach ($groups as $group) {
            $versions = [];

            foreach ($group as $chunk) {
                $versions[$chunk->documentVersionId] = true;
            }

            if (count($versions) > 1) {
                return null;
            }
        }

        return $chunks;
    }

    /**
     * @param  array<int, RetrievedChunk>  $chunks
     */
    private function hasConflict(array $chunks): bool
    {
        $versions = [];

        foreach ($chunks as $chunk) {
            $versions[$this->logicalDocumentKey($chunk)][$chunk->documentVersionId] = true;
        }

        foreach ($versions as $group) {
            if (count($group) > 1) {
                return true;
            }
        }

        return false;
    }

    private function logicalDocumentKey(RetrievedChunk $chunk): string
    {
        if (preg_match('/^(GOV-[A-Z]{3}-\d{3})[A-Z]*_/i', $chunk->filename, $matches)) {
            return strtoupper($matches[1]);
        }

        return 'doc:'.$chunk->documentId;
    }
}
