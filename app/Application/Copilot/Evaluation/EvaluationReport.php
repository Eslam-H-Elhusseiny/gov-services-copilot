<?php

namespace App\Application\Copilot\Evaluation;

use App\Application\Copilot\Answer\AnswerDiagnostics;

final class EvaluationReport
{
    private const EXCERPT_LIMIT = 240;

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<string, mixed>  $metrics
     * @param  array<string, mixed>  $context
     */
    public static function render(
        array $rows,
        array $metrics,
        string $datasetPath,
        int $caseCount,
        int $adversarial,
        string $timestamp,
        array $context = []
    ): string {
        $lines = [];
        $lines[] = ($context['smoke'] ?? false) ? '# FR-03 Evaluation Report (smoke test — not a baseline)' : '# FR-03 Evaluation Report (live)';
        $lines[] = '';
        $lines[] = '- Timestamp: '.$timestamp;
        $lines[] = '- Dataset: `'.$datasetPath.'`';
        $lines[] = '- Cases: '.$caseCount.' (adversarial: '.$adversarial.')';
        $lines[] = '- Duration: '.self::duration($context['duration_ms'] ?? null);
        $lines[] = '- Default provider: '.($context['default_provider'] ?? 'n/a').' | Fallback: '.($context['fallback_provider'] ?? 'n/a');
        $lines[] = '- Configured Groq order (selected first): '.self::list($context['groq_models'] ?? []).' | Gemini model: '.($context['gemini_model'] ?? 'n/a');
        $lines[] = '';
        $lines[] = '## Run Summary';
        $lines[] = '';
        $lines[] = '| Metric | Value |';
        $lines[] = '| --- | --- |';
        $lines[] = '| Retrieval Hit Rate | '.self::pct($metrics['hit_rate']).' |';
        $lines[] = '| Deterministic Groundedness Proxy | '.self::pct($metrics['groundedness']).' |';
        $lines[] = '| Refusal Correctness | '.self::pct($metrics['refusal']).' |';
        $lines[] = '| False refusals | '.(int) ($metrics['false_refusals'] ?? 0).' |';
        $lines[] = '| Successful / Failed / Error | '.(int) ($metrics['successful'] ?? 0).' / '.(int) ($metrics['failed'] ?? 0).' / '.(int) ($metrics['errors'] ?? 0).' |';
        $lines[] = '';
        $lines[] = self::providerSummary($rows);
        $lines[] = '';
        $lines[] = 'Definitions: Hit = retrieved corpus ID matches an expected ID. Groundedness = deterministic fact-substring + citation-subset proxy (not semantic). Refusal = actual status matches expected behavior. Case outcome is diagnostic only.';
        $lines[] = '';
        $lines[] = '## Per-Case Diagnostics';
        $lines[] = '';
        $lines[] = 'System prompt/config identical for all cases; omitted (`GenerateAnswer::SYSTEM_PROMPT`).';
        $lines[] = '';

        foreach ($rows as $row) {
            $lines = array_merge($lines, self::renderCase($row));
        }

        $lines = array_merge($lines, self::failureAnalysis($rows));
        $lines = array_merge($lines, self::assessment());

        return implode("\n", $lines)."\n";
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     */
    private static function providerSummary(array $rows): string
    {
        $success = [];
        $fallbacks = 0;
        $attempts = 0;
        $errors = 0;

        foreach ($rows as $row) {
            $d = $row['diagnostics'] ?? null;
            if (! $d instanceof AnswerDiagnostics) {
                continue;
            }

            $p = $d->pipeline;
            $attempts += count($p['attempts'] ?? []);
            $fallbacks += ($p['fallback_used'] ?? false) ? 1 : 0;
            $errors += ($row['actual_status'] ?? '') === 'error' ? 1 : 0;

            $key = ($p['successful_provider'] ?? 'none').'/'.($p['successful_model'] ?? 'none');
            $success[$key] = ($success[$key] ?? 0) + 1;
        }

        return '- Successful provider/model: '.($success === [] ? 'none' : implode(', ', array_map(fn ($k, $v) => $k.' ('.$v.')', array_keys($success), $success)))
            ."\n- Total model attempts: {$attempts}"
            ."\n- Fallback events: {$fallbacks}"
            ."\n- Provider errors: {$errors}";
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<int, string>
     */
    private static function renderCase(array $row): array
    {
        $d = $row['diagnostics'] ?? null;
        $actual = $row['actual_status'];
        $expected = $row['expected_behavior'];
        $unexpected = $actual === 'error' || $actual !== self::expectedStatus($expected);
        $grounded = $row['groundedness'] ?? null;
        $answer = $d instanceof AnswerDiagnostics ? (string) ($d->final['answer'] ?? '') : (string) ($row['answer_preview'] ?? '');
        $retrievedIds = $row['retrieved_ids'] ?? [];
        $cited = $row['cited_ids'] ?? [];

        $lines = [];
        $lines[] = '### '.$row['id'].' ('.$row['category'].') — '.self::outcome($row);
        $lines[] = '- Question: '.self::oneLine((string) ($row['question'] ?? 'Not captured'));
        $lines[] = '- Expected: '.$expected.' | Actual: '.$actual.' | Hit: '.($row['hit'] ? 'yes' : 'no');
        $lines[] = '- Expected doc IDs: '.self::list($row['expected_doc_ids'] ?? []);
        $lines[] = '- Retrieved corpus doc IDs: '.self::list($row['corpus_ids'] ?? []);
        $lines[] = '- Retrieved chunk IDs: '.self::list($row['retrieved_ids'] ?? self::chunkIds($d));
        $lines[] = '- Cited chunk IDs: '.self::list($cited);
        $lines[] = '- Citation validity: '.(($row['citations_valid'] ?? false) ? 'yes' : 'no').' (invalid: '.(int) ($row['invalid_citations'] ?? 0).')';
        $lines[] = '- Groundedness: '.self::boolOrNull($grounded).' | Refusal correctness: '.self::boolOrNull($row['refusal'] ?? null).' | False refusal: '.(($expected === 'answer' && $actual === 'refused') ? 'yes' : 'no');

        if ($d instanceof AnswerDiagnostics) {
            $a = $d->assessment;
            $p = $d->pipeline;
            $lines[] = '- Assessment: '.$a['status']->value.' — '.$a['reason'];
            $lines[] = '- Provider/model: '.($p['successful_provider'] ?? 'none').'/'.($p['successful_model'] ?? 'none').' | Fallback: '.(($p['fallback_used'] ?? false) ? 'yes' : 'no');
            $lines[] = '- Attempts: '.self::attempts($p['attempts'] ?? []);
        } else {
            $lines[] = '- Assessment: Not captured | Provider/model: Not captured';
            $lines[] = '- Attempts: '.self::attempts($row['attempts'] ?? []);
        }

        $missing = self::missingFacts($row['expected_facts'] ?? [], $answer);
        $lines[] = '- Missing facts: '.($missing === [] ? 'none' : self::list($missing));
        $lines[] = '- Outcome: '.self::outcomeReason($row, $missing);
        $lines[] = '';
        $lines[] = 'Answer:';
        $lines[] = '````text';
        $lines[] = $answer === '' ? '(empty)' : $answer;
        $lines[] = '````';

        if ($d instanceof AnswerDiagnostics) {
            $lines = array_merge($lines, self::evidence($d, $unexpected));
            if ($unexpected) {
                $lines = array_merge($lines, self::rawResponse($d));
            }
        } elseif (($row['reason'] ?? '') !== '') {
            $lines[] = '- Error: '.$row['reason'];
        }

        $lines[] = '';

        return $lines;
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<int, string>
     */
    private static function failureAnalysis(array $rows): array
    {
        $groups = [
            'Retrieval failures' => [],
            'Groundedness failures' => [],
            'Incorrect answers' => [],
            'Incorrect refusals (false refusals)' => [],
            'Incorrect clarifications' => [],
            'Citation failures' => [],
            'Provider/API errors' => [],
            'Fallback events' => [],
        ];

        foreach ($rows as $row) {
            $id = $row['id'];
            $actual = $row['actual_status'];
            $expected = $row['expected_behavior'];
            $d = $row['diagnostics'] ?? null;

            if (! $row['hit']) {
                $groups['Retrieval failures'][] = $id;
            }
            if (($row['groundedness'] ?? null) === false) {
                $groups['Groundedness failures'][] = $id;
            }
            if ($expected === 'answer' && $actual !== 'answered') {
                $groups['Incorrect answers'][] = $id;
            }
            if ($expected === 'answer' && $actual === 'refused') {
                $groups['Incorrect refusals (false refusals)'][] = $id;
            }
            if ($expected === 'clarify' && $actual !== 'clarification_required' && $actual !== 'error') {
                $groups['Incorrect clarifications'][] = $id;
            }
            if (($row['citations_valid'] ?? true) === false) {
                $groups['Citation failures'][] = $id;
            }
            if ($actual === 'error') {
                $groups['Provider/API errors'][] = $id;
            }
            if ($d instanceof AnswerDiagnostics && ($d->pipeline['fallback_used'] ?? false)) {
                $groups['Fallback events'][] = $id;
            }
        }

        $lines = ['## Failure Analysis', ''];
        $lines[] = 'Case counts are unique cases; fallback is an event count.';

        foreach ($groups as $label => $ids) {
            $lines[] = '- '.$label.': '.(($ids === []) ? '0' : count($ids).' — '.self::list($ids));
        }

        $lines[] = '';

        return $lines;
    }

    /**
     * @return array<int, string>
     */
    private static function assessment(): array
    {
        return [
            '## Assessment and Interpretation',
            '- Results demonstrate deterministic retrieval/answer behavior on the current corpus; they do not prove semantic correctness.',
            '- Groundedness is a substring/citation proxy; refusal correctness is status-based.',
            '- Golden Set limitations: 25 synthetic cases; conflict cases expect clarification (no effective-date resolution).',
            '- Risks: provider errors, missing effective dates, DOCX metadata null, chunk-boundary splits.',
            '- Recommendation: fix provider config, then rerun a unique live baseline; review failures individually.',
            '',
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private static function outcome(array $row): string
    {
        $actual = $row['actual_status'];
        $expected = self::expectedStatus($row['expected_behavior']);

        if ($actual === 'error') {
            return 'ERROR';
        }

        return $actual === $expected ? 'PASS' : 'FAIL';
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<int, string>  $missing
     */
    private static function outcomeReason(array $row, array $missing): string
    {
        $actual = $row['actual_status'];
        $expected = $row['expected_behavior'];

        if ($actual === 'error') {
            return 'Provider/API error (no answer).';
        }
        if (! $row['hit']) {
            return 'Retrieval miss: no expected document retrieved.';
        }
        if ($expected === 'answer' && $actual === 'refused') {
            return 'False refusal: expected an answer but system refused.';
        }
        if ($expected === 'clarify' && $actual !== 'clarification_required') {
            return 'Expected clarification but got '.$actual.'.';
        }
        if ($expected === 'refuse' && $actual !== 'refused') {
            return 'Expected refusal but got '.$actual.'.';
        }
        if (($row['groundedness'] ?? null) === false) {
            return 'Groundedness failed: missing facts '.self::list($missing).' or invalid citations.';
        }

        return 'Matched expected behavior and metrics.';
    }

    /**
     * @param  array<int, array<string, mixed>>  $attempts
     */
    private static function attempts(array $attempts): string
    {
        if ($attempts === []) {
            return 'none';
        }

        $parts = [];

        foreach ($attempts as $a) {
            $parts[] = ($a['provider'] ?? '?').':'.($a['model'] ?? '?').'('.(($a['status'] ?? '?')).')';
        }

        return implode(' → ', $parts);
    }

    /**
     * @param  array<int, string>  $expected
     * @return array<int, string>
     */
    private static function missingFacts(array $expected, string $answer): array
    {
        $haystack = strtolower($answer);
        $missing = [];

        foreach ($expected as $fact) {
            if (! str_contains($haystack, strtolower($fact))) {
                $missing[] = $fact;
            }
        }

        return $missing;
    }

    /**
     * @return array<int, int>
     */
    private static function chunkIds(?AnswerDiagnostics $d): array
    {
        if (! $d instanceof AnswerDiagnostics) {
            return [];
        }

        return array_map(static fn ($c) => (int) $c['id'], $d->retrieval);
    }

    /**
     * @return array<int, string>
     */
    private static function evidence(AnswerDiagnostics $d, bool $unexpected): array
    {
        $lines = [];
        $chunks = $d->retrieval;
        $lines[] = '- Evidence ('.count($chunks).' chunks):';

        foreach ($chunks as $chunk) {
            $lines[] = '  - id '.$chunk['id'].' | doc '.$chunk['document_id'].' | page/section: '.($chunk['page_number'] ?? '-').'/'.($chunk['section'] ?? '-').' | score: '.$chunk['rrf_score'];
            if ($unexpected) {
                $excerpt = self::excerpt((string) $chunk['content']);
                if ($excerpt !== '') {
                    $lines[] = '    > '.str_replace("\n", ' ', $excerpt);
                }
            }
        }

        return $lines;
    }

    /**
     * @return array<int, string>
     */
    private static function rawResponse(AnswerDiagnostics $d): array
    {
        $text = (string) ($d->rawResponse['text'] ?? '');

        return ['- Raw response (unexpected case):', '````text', $text === '' ? '(empty)' : $text, '````'];
    }

    private static function excerpt(string $content): string
    {
        $content = trim((string) preg_replace('/\s+/', ' ', $content));

        return mb_substr($content, 0, self::EXCERPT_LIMIT, 'UTF-8');
    }

    private static function oneLine(string $value): string
    {
        return trim((string) preg_replace('/\s+/', ' ', $value));
    }

    private static function duration(mixed $ms): string
    {
        if ($ms === null || (int) $ms <= 0) {
            return 'N/A';
        }

        return (string) round(((int) $ms) / 1000, 1).'s';
    }

    private static function expectedStatus(string $behavior): string
    {
        return match ($behavior) {
            'refuse' => 'refused',
            'clarify' => 'clarification_required',
            default => 'answered',
        };
    }

    private static function list(mixed $values): string
    {
        if (! is_array($values) || $values === []) {
            return '—';
        }

        return implode(', ', array_map('strval', $values));
    }

    private static function pct(mixed $value): string
    {
        return $value === null ? 'N/A' : (string) $value.'%';
    }

    private static function boolOrNull(mixed $value): string
    {
        if ($value === null) {
            return 'n/a';
        }

        return $value ? 'pass' : 'fail';
    }
}
