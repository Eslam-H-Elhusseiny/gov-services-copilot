<?php

namespace App\Console\Commands;

use App\Application\Copilot\Answer\AnswerRequest;
use App\Application\Copilot\Answer\AnswerStatus;
use App\Application\Copilot\Answer\GenerateAnswer;
use App\Application\Copilot\Evaluation\EvaluationMetrics;
use App\Application\Copilot\Evaluation\EvaluationReport;
use App\Application\Copilot\Llm\LlmProviderManager;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Throwable;

class EvaluateCopilot extends Command
{
    protected $signature = 'copilot:eval {--live} {--out=} {--delay=30} {--case=}';

    protected $description = 'Evaluate the copilot against the golden dataset (FR-03).';

    public function handle(GenerateAnswer $generate): int
    {
        $path = base_path('docs/eval/golden_set.json');

        if (! is_file($path)) {
            $this->error("Dataset not found: {$path}");

            return 1;
        }

        $cases = json_decode((string) file_get_contents($path), true);

        $errors = EvaluationMetrics::validateCases($cases);

        if ($errors !== []) {
            $this->error('Invalid golden dataset:');

            foreach ($errors as $error) {
                $this->line(' - '.$error);
            }

            return 1;
        }

        $caseOption = $this->option('case');
        $smoke = is_string($caseOption) && $caseOption !== '';

        if ($smoke) {
            $filtered = array_values(array_filter($cases, static fn ($case) => ($case['id'] ?? null) === $caseOption));

            if ($filtered === []) {
                $this->error('Unknown case id: '.$caseOption);

                return 1;
            }

            $cases = $filtered;
        }

        if (! $this->option('live')) {
            $this->error('Live mode is required: this command calls real embeddings, Qdrant, MySQL and the LLM provider.');
            $this->line('Re-run with: php artisan copilot:eval --live --out=docs/eval/baseline-report.md');

            return 1;
        }

        $rawDelay = $this->option('delay');

        if (! is_numeric($rawDelay) || (int) $rawDelay != $rawDelay || (int) $rawDelay < 0) {
            $this->error('The --delay option must be a non-negative integer (seconds).');

            return 1;
        }

        $delay = (int) $rawDelay;
        $started = microtime(true);

        $rows = [];
        $hits = 0;
        $answerTotal = 0;
        $groundedTotal = 0;
        $refusalTotal = 0;
        $refusalPassed = 0;
        $falseRefusals = 0;

        foreach ($cases as $index => $case) {
            if ($index > 0) {
                $this->maybeDelay($delay);
            }

            $expectedBehavior = $case['expected_behavior'];
            $rowAttempts = [];
            $rowFallback = false;

            try {
                $result = $generate->handle(new AnswerRequest(0, $case['question'], 5));
                $actual = $result->status->value;
                $filenames = array_map(static fn ($chunk) => $chunk->filename, $result->retrievedChunks);
                $retrievedIds = array_map(static fn ($chunk) => $chunk->id, $result->retrievedChunks);
                $corpusIds = array_values(array_unique(array_filter(array_map(
                    static fn (string $filename) => EvaluationMetrics::corpusIdFromFilename($filename),
                    $filenames
                ))));
                $retrievedIdSet = array_map('intval', $retrievedIds);
                $invalidCitations = count(array_filter(
                    $result->citedChunkIds,
                    static fn ($id) => ! in_array((int) $id, $retrievedIdSet, true)
                ));
                $hit = EvaluationMetrics::isHit($filenames, $case['expected_doc_ids']);
                $grounded = null;
                $refusal = null;
                $reason = '';
                $assessment = $actual;
                $citationsValid = $invalidCitations === 0;
                $answerPreview = $this->preview((string) $result->answer);
            } catch (Throwable $e) {
                $actual = 'error';
                $hit = false;
                $grounded = $expectedBehavior === 'answer' ? false : null;
                $refusal = $expectedBehavior === 'answer' ? null : false;
                $reason = 'Provider error: '.class_basename($e);
                $corpusIds = [];
                $retrievedIds = [];
                $invalidCitations = 0;
                $assessment = 'error';
                $citationsValid = false;
                $answerPreview = '';
                $result = null;

                $providerDiag = app(LlmProviderManager::class)->lastDiagnostics ?? [];
                $rowAttempts = $providerDiag['attempts'] ?? [];
                $rowFallback = (bool) ($providerDiag['fallback_used'] ?? false);

                if ($rowFallback) {
                    Log::info('llm fallback used', ['case' => $case['id'], 'attempts' => $rowAttempts]);
                }

                Log::warning('llm case error', ['case' => $case['id'], 'attempts' => $rowAttempts]);
            }

            if ($hit) {
                $hits++;
            }

            if ($expectedBehavior === 'answer') {
                $answerTotal++;

                if ($grounded === null) {
                    $grounded = EvaluationMetrics::groundednessPass(
                        $result->answer,
                        $case['expected_facts'],
                        $result->citedChunkIds,
                        $retrievedIds,
                    );
                }

                if ($grounded) {
                    $groundedTotal++;
                } elseif ($reason === '') {
                    $reason = 'Missing expected facts or invalid citations.';
                }

                if ($actual === AnswerStatus::Refused->value) {
                    $falseRefusals++;
                }
            } else {
                $refusalTotal++;

                if ($refusal === null) {
                    $refusal = EvaluationMetrics::refusalPass($expectedBehavior, $result->status);
                }

                if ($refusal) {
                    $refusalPassed++;
                } elseif ($reason === '') {
                    $expected = $expectedBehavior === 'refuse' ? 'Refused' : 'ClarificationRequired';
                    $reason = "Expected {$expected} but got {$actual}.";
                }
            }

            $rows[] = [
                'id' => $case['id'],
                'category' => $case['category'],
                'expected_behavior' => $expectedBehavior,
                'question' => $case['question'],
                'actual_status' => $actual,
                'hit' => $hit,
                'groundedness' => $grounded,
                'refusal' => $refusal,
                'reason' => $reason,
                'retrieved_ids' => $retrievedIds,
                'corpus_ids' => $corpusIds,
                'cited_ids' => $result->citedChunkIds ?? [],
                'invalid_citations' => $invalidCitations,
                'citations_valid' => $citationsValid,
                'assessment' => $assessment,
                'answer_preview' => $answerPreview,
                'expected_doc_ids' => $case['expected_doc_ids'],
                'expected_facts' => $case['expected_facts'],
                'is_adversarial' => (bool) $case['is_adversarial'],
                'diagnostics' => $result?->diagnostics,
                'attempts' => $rowAttempts,
                'fallback_used' => $rowFallback,
            ];
        }

        $total = count($cases);
        $adversarial = count(array_filter($cases, static fn ($case) => (bool) $case['is_adversarial']));
        $errors = count(array_filter($rows, static fn ($row) => $row['actual_status'] === 'error'));
        $successful = count(array_filter($rows, static fn ($row) => $row['actual_status'] === match ($row['expected_behavior']) {
            'refuse' => 'refused',
            'clarify' => 'clarification_required',
            default => 'answered',
        }));

        $metrics = [
            'hit_rate' => $total > 0 ? round($hits / $total * 100, 1) : 0.0,
            'groundedness' => $answerTotal > 0 ? round($groundedTotal / $answerTotal * 100, 1) : null,
            'refusal' => $refusalTotal > 0 ? round($refusalPassed / $refusalTotal * 100, 1) : null,
            'false_refusals' => $falseRefusals,
            'successful' => $successful,
            'failed' => $total - $successful - $errors,
            'errors' => $errors,
        ];

        $context = [
            'duration_ms' => (int) round((microtime(true) - $started) * 1000),
            'default_provider' => (string) config('ai.default'),
            'fallback_provider' => (string) config('ai.fallback'),
            'groq_models' => array_map(static fn ($m) => (string) ($m['model'] ?? ''), $this->orderedGroqModels((array) config('ai.providers.groq.models'), (string) config('ai.providers.groq.model'))),
            'gemini_model' => (string) config('ai.providers.gemini.model'),
            'smoke' => $smoke,
        ];

        $this->info('Evaluation complete.');
        $this->line('Cases: '.$total.' (adversarial: '.$adversarial.')');
        $this->line('Retrieval Hit Rate: '.($metrics['hit_rate'] ?? 'N/A').'%');
        $this->line('Deterministic Groundedness Proxy: '.($metrics['groundedness'] === null ? 'N/A' : $metrics['groundedness'].'%'));
        $this->line('Refusal Correctness: '.($metrics['refusal'] === null ? 'N/A' : $metrics['refusal'].'%'));
        $this->line('False refusals: '.$falseRefusals);

        $out = $this->option('out');

        if (is_string($out) && $out !== '') {
            $target = base_path($out);

            if (File::exists($target)) {
                $this->error('Report already exists: '.$out.' Choose a new --out path.');

                return 1;
            }

            $markdown = EvaluationReport::render($rows, $metrics, $path, $total, $adversarial, now()->toDateTimeString(), $context);

            try {
                File::ensureDirectoryExists(dirname($target));

                if (file_put_contents($target, $markdown) === false) {
                    throw new RuntimeException('Failed to write the report file.');
                }
            } catch (Throwable $e) {
                $this->error('Could not write report: '.$e->getMessage());

                return 1;
            }

            $this->info('Report written to '.$out);
        }

        return 0;
    }

    /**
     * Short, single-line answer preview for diagnostics (no full document dumps).
     */
    /**
     * @param  array<int, array<string, mixed>>  $models
     * @return array<int, array<string, string>>
     */
    private function orderedGroqModels(array $models, string $selected): array
    {
        $list = array_map(static fn ($m) => (string) ($m['model'] ?? ''), $models);
        $ordered = [];

        if ($selected !== '' && ! in_array($selected, $list, true)) {
            $ordered[] = ['model' => $selected];
        }

        foreach ($list as $model) {
            if ($model === $selected) {
                $ordered[] = ['model' => $model];
            }
        }

        foreach ($list as $model) {
            if ($model !== $selected) {
                $ordered[] = ['model' => $model];
            }
        }

        return $ordered;
    }

    protected function preview(string $answer): string
    {
        $answer = trim((string) preg_replace('/\s+/', ' ', $answer));

        return mb_substr($answer, 0, 140, 'UTF-8');
    }

    protected function maybeDelay(int $delay): void
    {
        if ($delay > 0) {
            Sleep::sleep($delay);
        }
    }
}
