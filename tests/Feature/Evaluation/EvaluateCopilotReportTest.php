<?php

namespace Tests\Feature\Evaluation;

use App\Application\Copilot\Document\Contracts\DocumentRepository;
use App\Domain\Copilot\Embedding\EmbeddingProvider;
use App\Domain\Copilot\Embedding\EmbeddingResult;
use App\Domain\Copilot\Retrieval\KeywordSearch;
use App\Domain\Copilot\Vector\VectorIndex;
use App\Domain\Copilot\Vector\VectorPoint;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Sleep;
use Mockery;
use Tests\TestCase;

class EvaluateCopilotReportTest extends TestCase
{
    private function bindFakes(): void
    {
        $this->app->instance(VectorIndex::class, new class implements VectorIndex
        {
            public function ensureCollection(): void {}

            public function upsert(VectorPoint $point): void {}

            public function delete(int $pointId): void {}

            public function search(array $vector, int $limit = 5): array
            {
                return [];
            }

            public function isReady(): bool
            {
                return true;
            }
        });

        $this->app->bind(KeywordSearch::class, fn () => new class implements KeywordSearch
        {
            public function search(string $query, int $limit): array
            {
                return [];
            }
        });

        $this->app->instance(EmbeddingProvider::class, new class implements EmbeddingProvider
        {
            public function name(): string
            {
                return 'fake';
            }

            public function dimensions(): int
            {
                return 3;
            }

            public function embed(string $text): EmbeddingResult
            {
                return new EmbeddingResult('fake', 'fake-model', 3, [0.1, 0.2, 0.3], null);
            }
        });

        $docs = Mockery::mock(DocumentRepository::class);
        $docs->shouldReceive('findChunksByIds')->andReturn([]);
        $this->app->instance(DocumentRepository::class, $docs);
    }

    public function test_report_is_written_when_parent_directory_is_missing(): void
    {
        $this->bindFakes();
        Sleep::fake();

        $relative = 'storage/framework/testing/eval/nested/report.md';
        $absolute = base_path($relative);
        File::deleteDirectory(base_path('storage/framework/testing/eval'));

        $this->artisan('copilot:eval --live --out='.$relative)->assertExitCode(0);

        $this->assertFileExists($absolute);
        $this->assertStringContainsString('FR-03 Evaluation Report (live)', (string) file_get_contents($absolute));

        File::deleteDirectory(base_path('storage/framework/testing/eval'));
    }

    public function test_existing_report_is_not_overwritten(): void
    {
        $this->bindFakes();
        Sleep::fake();

        $relative = 'storage/framework/testing/eval/existing.md';
        $absolute = base_path($relative);
        File::ensureDirectoryExists(dirname($absolute));
        file_put_contents($absolute, 'ORIGINAL');

        $this->artisan('copilot:eval --live --out='.$relative)->assertExitCode(1);

        $this->assertSame('ORIGINAL', (string) file_get_contents($absolute));

        File::deleteDirectory(base_path('storage/framework/testing/eval'));
    }

    public function test_single_case_smoke_run_and_invalid_case(): void
    {
        $this->bindFakes();
        Sleep::fake();

        config([
            'ai.providers.groq.model' => 'qwen/qwen3.8-27b',
            'ai.providers.groq.models' => [
                ['model' => 'qwen/qwen3.8-27b'],
                ['model' => 'openai/gpt-oss-120b'],
                ['model' => 'openai/gpt-oss-20b'],
            ],
        ]);

        $relative = 'storage/framework/testing/eval/single.md';
        $absolute = base_path($relative);
        File::deleteDirectory(base_path('storage/framework/testing/eval'));

        $this->artisan('copilot:eval --live --delay=0 --case=EVAL-001 --out='.$relative)->assertExitCode(0);

        $report = (string) file_get_contents($absolute);
        $this->assertStringContainsString('Configured Groq order (selected first): qwen/qwen3.8-27b', $report);
        $this->assertStringContainsString('smoke test', $report);
        $this->assertStringContainsString('EVAL-001', $report);
        $this->assertStringNotContainsString('EVAL-002', $report);

        $this->artisan('copilot:eval --live --case=NOPE')->assertExitCode(1);

        File::deleteDirectory(base_path('storage/framework/testing/eval'));
    }
}
