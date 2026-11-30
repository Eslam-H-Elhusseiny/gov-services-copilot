<?php

namespace Tests\Feature\Evaluation;

use App\Application\Copilot\Document\Contracts\DocumentRepository;
use App\Domain\Copilot\Embedding\EmbeddingProvider;
use App\Domain\Copilot\Embedding\EmbeddingResult;
use App\Domain\Copilot\Retrieval\KeywordSearch;
use App\Domain\Copilot\Vector\VectorIndex;
use App\Domain\Copilot\Vector\VectorPoint;
use Illuminate\Support\Sleep;
use Mockery;
use Tests\TestCase;

class EvaluateCopilotDelayTest extends TestCase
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

    public function test_default_delay_is_thirty_seconds_between_cases(): void
    {
        $this->bindFakes();
        Sleep::fake();

        $this->artisan('copilot:eval --live')->assertExitCode(0);

        Sleep::assertSlept(fn ($duration) => (int) $duration->totalSeconds === 30, 24);
    }

    public function test_zero_delay_disables_sleeping(): void
    {
        $this->bindFakes();
        Sleep::fake();

        $this->artisan('copilot:eval --live --delay=0')->assertExitCode(0);

        Sleep::assertNeverSlept();
    }

    public function test_negative_delay_is_rejected(): void
    {
        $this->bindFakes();
        Sleep::fake();

        $this->artisan('copilot:eval --live --delay=-1')->assertExitCode(1);
        Sleep::assertNeverSlept();
    }

    public function test_non_integer_delay_is_rejected(): void
    {
        $this->bindFakes();
        Sleep::fake();

        $this->artisan('copilot:eval --live --delay=abc')->assertExitCode(1);
        Sleep::assertNeverSlept();
    }
}
