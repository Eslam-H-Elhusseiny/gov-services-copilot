<?php

namespace App\Application\Copilot\Tools;

use App\Domain\Copilot\Retrieval\RetrievalOutcome;
use App\Domain\Copilot\Retrieval\RetrievedChunk;

/**
 * FR-04 tool: evidence-based fee/timeline extractor.
 *
 * There are no structured fee/timeline tables in this MVP, so this tool does
 * NOT calculate anything and does NOT verify any value. It only surfaces
 * candidate fee/timeline text that is explicitly present in the retrieved
 * evidence, with citations, and reports when information is unavailable or
 * ambiguous. No values are inferred and no formulas are applied.
 *
 * To avoid false positives from incidental keyword matches, a chunk is only
 * treated as a candidate when a marker word co-occurs with a numeric amount
 * (fees) or a numeric duration (timelines). When more than one chunk matches a
 * category, or when a single chunk contains more than one distinct numeric
 * value, applicability is unclear and the category is reported as ambiguous
 * rather than confirmed.
 */
final class CalculateFeesAndTimelineTool implements WorkflowTool
{
    private const FEE_MARKERS = ['fee', 'fees', 'payment', 'pay', 'cost', 'price', 'charge', 'currency', 's/', 'php'];

    private const TIMELINE_MARKERS = ['day', 'days', 'working day', 'working days', 'week', 'weeks', 'month', 'months', 'timeline', 'processing', 'duration', 'within'];

    public function name(): string
    {
        return 'calculate_fees_and_timeline';
    }

    public function execute(int $userId, array $input): array
    {
        $outcome = $input['outcome'] ?? null;
        $chunks = $outcome instanceof RetrievalOutcome
            ? $outcome->chunks
            : (array) ($input['chunks'] ?? []);

        $fees = [];
        $timelines = [];
        $feesAmbiguous = false;
        $timelinesAmbiguous = false;

        foreach ($chunks as $chunk) {
            $citation = $this->cite($chunk);

            if ($this->isFeeCandidate($chunk->content)) {
                $fees[] = ['text' => $chunk->content, 'citation' => $citation];

                if ($this->hasMultipleValues($chunk->content)) {
                    $feesAmbiguous = true;
                }
            }

            if ($this->isTimelineCandidate($chunk->content)) {
                $timelines[] = ['text' => $chunk->content, 'citation' => $citation];

                if ($this->hasMultipleDurations($chunk->content)) {
                    $timelinesAmbiguous = true;
                }
            }
        }

        $feesStatus = $this->categoryStatus($fees, $feesAmbiguous);
        $timelinesStatus = $this->categoryStatus($timelines, $timelinesAmbiguous);

        return [
            'fees_available' => $feesStatus === 'extracted',
            'timeline_available' => $timelinesStatus === 'extracted',
            'fees_status' => $feesStatus,
            'timelines_status' => $timelinesStatus,
            'fees' => $fees,
            'timelines' => $timelines,
            'status' => $this->overallStatus($feesStatus, $timelinesStatus),
            'note' => 'Extracted candidate text from regulatory evidence only; not verified, no calculations performed.',
        ];
    }

    /**
     * A fee candidate requires a fee marker and a numeric amount in the same
     * chunk. A general statement about cost with no amount is not a candidate.
     */
    private function isFeeCandidate(string $content): bool
    {
        return $this->matches($content, self::FEE_MARKERS) && $this->hasNumber($content);
    }

    /**
     * A timeline candidate requires a timeline marker and a numeric duration in
     * the same chunk. A general reference to "processing" with no number is not
     * a candidate.
     */
    private function isTimelineCandidate(string $content): bool
    {
        return $this->matches($content, self::TIMELINE_MARKERS) && $this->hasNumber($content);
    }

    /**
     * @param  array<int, array<string, mixed>>  $candidates
     */
    private function categoryStatus(array $candidates, bool $intraChunkAmbiguous): string
    {
        if ($candidates === []) {
            return 'unavailable';
        }

        if ($intraChunkAmbiguous || count($candidates) > 1) {
            return 'ambiguous';
        }

        return 'extracted';
    }

    private function overallStatus(string $feesStatus, string $timelinesStatus): string
    {
        if ($feesStatus === 'ambiguous' || $timelinesStatus === 'ambiguous') {
            return 'ambiguous';
        }

        if ($feesStatus === 'extracted' || $timelinesStatus === 'extracted') {
            return 'extracted';
        }

        return 'unavailable';
    }

    /**
     * @param  array<int, string>  $markers
     */
    private function matches(string $content, array $markers): bool
    {
        $blob = strtolower($content);

        foreach ($markers as $marker) {
            if (str_contains($blob, $marker)) {
                return true;
            }
        }

        return false;
    }

    private function hasNumber(string $content): bool
    {
        return preg_match('/\d/', $content) === 1;
    }

    /**
     * A chunk with more than one distinct numeric value is ambiguous for MVP
     * purposes: the tool cannot tell which value applies, so it must not be
     * treated as a single confirmed candidate. This is a small, explainable
     * heuristic, not parsing.
     */
    private function hasMultipleValues(string $content): bool
    {
        return count($this->distinctNumbers($content)) > 1;
    }

    /**
     * A timeline chunk is ambiguous when it contains more than one distinct
     * duration, distinguished by both the numeric value and its time unit.
     * "5 working days" and "5 calendar days" are different durations even
     * though the number is the same. Repeated mentions of the same
     * value+unit are not ambiguous. When a number cannot be paired with a
     * recognizable unit, the distinct numbers are used as a conservative
     * fallback (so unclassifiable text is treated as ambiguous, never
     * confirmed).
     */
    private function hasMultipleDurations(string $content): bool
    {
        return count($this->durationKeys($content)) > 1;
    }

    /**
     * @return array<int, string>
     */
    private function durationKeys(string $content): array
    {
        $blob = strtolower($content);

        preg_match_all('/(\d+)\s*(working\s+days?|calendar\s+days?|days?|weeks?|months?)/', $blob, $matches, PREG_SET_ORDER);

        $keys = [];

        foreach ($matches as $match) {
            $keys[] = $match[1].' '.preg_replace('/\s+/', ' ', $match[2]);
        }

        if ($keys !== []) {
            return array_values(array_unique($keys));
        }

        return $this->distinctNumbers($content);
    }

    /**
     * @return array<int, string>
     */
    private function distinctNumbers(string $content): array
    {
        preg_match_all('/\d+/', $content, $matches);

        return array_values(array_unique($matches[0]));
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
