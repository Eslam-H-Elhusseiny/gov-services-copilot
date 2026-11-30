<?php

namespace Tests\Unit;

use App\Application\Copilot\Answer\AnswerDiagnostics;
use App\Application\Copilot\Answer\AnswerStatus;
use App\Application\Copilot\Evaluation\EvaluationMetrics;
use App\Application\Copilot\Evaluation\EvaluationReport;
use PHPUnit\Framework\TestCase;

class EvaluationMetricsTest extends TestCase
{
    public function test_corpus_id_extracted_from_filename(): void
    {
        $this->assertSame('GOV-CIV-003A', EvaluationMetrics::corpusIdFromFilename('GOV-CIV-003A_Identity-Fee-Schedule_v1.docx'));
        $this->assertSame('GOV-BDC-001', EvaluationMetrics::corpusIdFromFilename('GOV-BDC-001_Birth-Registration_v1.pdf'));
        $this->assertNull(EvaluationMetrics::corpusIdFromFilename('random.pdf'));
    }

    public function test_retrieval_hit_and_miss(): void
    {
        $this->assertTrue(EvaluationMetrics::isHit(['GOV-BDC-001_Birth_v1.pdf'], ['GOV-BDC-001']));
        $this->assertFalse(EvaluationMetrics::isHit(['GOV-BDC-002_Death_v1.pdf'], ['GOV-BDC-001']));
    }

    public function test_groundedness_pass(): void
    {
        $this->assertTrue(EvaluationMetrics::groundednessPass('The fee is 200 [1].', ['200'], [1], [1, 2]));
    }

    public function test_groundedness_fails_on_missing_fact(): void
    {
        $this->assertFalse(EvaluationMetrics::groundednessPass('The fee is 200 [1].', ['500'], [1], [1]));
    }

    public function test_groundedness_fails_on_invalid_citation(): void
    {
        $this->assertFalse(EvaluationMetrics::groundednessPass('The fee is 200 [9].', ['200'], [9], [1]));
    }

    public function test_groundedness_normalizes_whitespace_and_separators(): void
    {
        $this->assertTrue(EvaluationMetrics::groundednessPass('Free within 12-month period.', ['12 months', 'free'], [], []));
        $this->assertTrue(EvaluationMetrics::groundednessPass("The fee is 1\u{00A0}200.", ['1,200'], [], []));
        $this->assertTrue(EvaluationMetrics::groundednessPass('no re-issue is required', ['no reissue'], [], []));
        $this->assertTrue(EvaluationMetrics::groundednessPass("Area 120\u{202F}square metres.", ['120 square metres'], [], []));
        $this->assertFalse(EvaluationMetrics::groundednessPass('The fee is 1 201.', ['1,200'], [], []));
    }

    public function test_refusal_correctness(): void
    {
        $this->assertTrue(EvaluationMetrics::refusalPass('refuse', AnswerStatus::Refused));
        $this->assertTrue(EvaluationMetrics::refusalPass('clarify', AnswerStatus::ClarificationRequired));
        $this->assertTrue(EvaluationMetrics::refusalPass('answer', AnswerStatus::Answered));
        $this->assertFalse(EvaluationMetrics::refusalPass('refuse', AnswerStatus::ClarificationRequired));
        $this->assertFalse(EvaluationMetrics::refusalPass('clarify', AnswerStatus::Refused));
    }

    public function test_validate_cases(): void
    {
        $valid = [[
            'id' => 'E1', 'category' => 'normal', 'question' => 'q',
            'expected_behavior' => 'answer', 'expected_doc_ids' => ['GOV-BDC-001'],
            'expected_facts' => ['free'], 'is_adversarial' => false,
        ]];

        $this->assertSame([], EvaluationMetrics::validateCases($valid));

        $missing = $valid;
        unset($missing[0]['question']);
        $this->assertNotEmpty(EvaluationMetrics::validateCases($missing));

        $dup = [$valid[0], $valid[0]];
        $this->assertNotEmpty(EvaluationMetrics::validateCases($dup));
    }

    public function test_report_contains_metrics_and_case(): void
    {
        $diagnostics = new AnswerDiagnostics(
            [[
                'id' => 1, 'document_id' => 1, 'document_version_id' => 1,
                'filename' => 'GOV-BDC-001_Birth_v1.pdf', 'page_number' => 1,
                'section' => 's', 'clause' => 'c', 'rrf_score' => 0.9, 'rank' => 1,
                'sources' => 'dense', 'content' => 'Full chunk text',
            ]],
            ['system' => 'SYS_MARKER', 'user' => 'USER', 'provider' => 'fake', 'model' => 'm', 'temperature' => 0.0, 'max_tokens' => 1024, 'sequence' => 1, 'timestamp' => 't'],
            ['text' => 'RAW', 'finish_reason' => 'stop', 'input_tokens' => 1, 'output_tokens' => 2, 'duration_ms' => 5, 'provider' => 'fake', 'model' => 'm', 'error' => null],
            ['raw_markers' => ['[1]'], 'parsed_ids' => [1], 'valid_ids' => [1], 'invalid_ids' => [], 'state' => 'all_valid'],
            ['status' => AnswerStatus::Answered, 'reason' => 'ok', 'indicators' => ['empty_retrieval' => false]],
            ['answer' => 'The fee is 200 [1].', 'status' => 'answered', 'refusal_reason' => null],
            ['retrieval_ops' => 1, 'ai_calls' => 1, 'embedding_calls' => 1, 'fallback_events' => [], 'retries' => 0, 'errors' => 0, 'total_ms' => 5, 'attempts' => [['provider' => 'groq', 'model' => 'm', 'status' => 'success', 'retryable' => false]], 'successful_provider' => 'groq', 'successful_model' => 'm', 'fallback_used' => false],
        );

        $rows = [[
            'id' => 'E1', 'category' => 'normal', 'expected_behavior' => 'answer',
            'question' => 'What is the fee?',
            'actual_status' => 'answered', 'hit' => true, 'groundedness' => true,
            'refusal' => null, 'reason' => '', 'expected_doc_ids' => ['GOV-BDC-001'],
            'expected_facts' => ['200'], 'is_adversarial' => false, 'diagnostics' => $diagnostics,
            'retrieved_ids' => [1], 'corpus_ids' => ['GOV-BDC-001'], 'cited_ids' => [1], 'citations_valid' => true, 'invalid_citations' => 0,
            'attempts' => [['provider' => 'groq', 'model' => 'm', 'status' => 'success']], 'fallback_used' => false,
        ]];

        $markdown = EvaluationReport::render($rows, [
            'hit_rate' => 100.0, 'groundedness' => 100.0, 'refusal' => null, 'false_refusals' => 0,
        ], 'docs/eval/golden_set.json', 1, 0, '2026-01-01 00:00:00');

        $this->assertStringContainsString('## Run Summary', $markdown);
        $this->assertStringContainsString('## Per-Case Diagnostics', $markdown);
        $this->assertStringContainsString('## Failure Analysis', $markdown);
        $this->assertStringContainsString('Retrieved corpus doc IDs', $markdown);
        $this->assertStringContainsString('Retrieved chunk IDs', $markdown);
        $this->assertStringContainsString('What is the fee?', $markdown);
        $this->assertStringContainsString('Outcome:', $markdown);
        $this->assertStringContainsString('The fee is 200 [1].', $markdown);
        $this->assertStringContainsString('- Evidence (1 chunks):', $markdown);
        $this->assertStringContainsString('Provider/model: groq/m', $markdown);
        $this->assertStringContainsString('N/A', $markdown);
        $this->assertStringNotContainsString('SYS_MARKER', $markdown);
    }

    public function test_report_handles_null_diagnostics(): void
    {
        $rows = [[
            'id' => 'E2', 'category' => 'normal', 'expected_behavior' => 'answer',
            'actual_status' => 'error', 'hit' => false, 'groundedness' => false,
            'refusal' => null, 'reason' => 'Provider error: AnswerGenerationException',
            'expected_doc_ids' => ['GOV-BDC-001'], 'expected_facts' => ['200'],
            'is_adversarial' => false, 'diagnostics' => null, 'answer_preview' => '',
            'retrieved_ids' => [], 'cited_ids' => [], 'citations_valid' => false, 'invalid_citations' => 0,
        ]];

        $markdown = EvaluationReport::render($rows, [
            'hit_rate' => 0.0, 'groundedness' => 0.0, 'refusal' => null, 'false_refusals' => 0,
        ], 'docs/eval/golden_set.json', 1, 0, '2026-01-01 00:00:00');

        $this->assertStringContainsString('### E2', $markdown);
        $this->assertStringContainsString('Assessment: Not captured', $markdown);
        $this->assertStringContainsString('Provider error: AnswerGenerationException', $markdown);
    }

    public function test_golden_set_shape_and_exact_facts(): void
    {
        $cases = json_decode((string) file_get_contents(__DIR__.'/../../docs/eval/golden_set.json'), true);

        $this->assertCount(25, $cases);
        $this->assertSame(10, count(array_filter($cases, static fn ($c) => $c['is_adversarial'])));

        $byId = [];
        foreach ($cases as $case) {
            $byId[$case['id']] = $case;
        }

        $this->assertSame(['first certificate', 'free', '12 months'], $byId['EVAL-001']['expected_facts']);
        $this->assertSame(['intentionally incomplete', 'must clarify'], $byId['EVAL-018']['expected_facts']);
        $this->assertSame(['not specified', 'must clarify'], $byId['EVAL-019']['expected_facts']);
    }
}
