<?php

namespace Tests\Unit;

use App\Application\Copilot\Llm\LlmProviderManager;
use App\Domain\Copilot\Llm\LlmCapability;
use App\Domain\Copilot\Llm\LlmProvider;
use App\Domain\Copilot\Llm\LlmProviderException;
use App\Domain\Copilot\Llm\LlmRequest;
use App\Domain\Copilot\Llm\LlmResponse;
use App\Domain\Copilot\Llm\TokenUsage;
use Tests\TestCase;

class LlmProviderManagerTest extends TestCase
{
    private function provider(string $name, int $failCount, bool $retryable, string $successText = 'ok'): LlmProvider
    {
        return new class($name, $failCount, $retryable, $successText) implements LlmProvider
        {
            public int $calls = 0;

            public function __construct(
                private string $name,
                private int $failCount,
                private bool $retryable,
                private string $successText,
            ) {}

            public function name(): string
            {
                return $this->name;
            }

            public function supports(LlmCapability $capability, ?string $model = null): bool
            {
                return $capability === LlmCapability::TextGeneration;
            }

            public function supportsRequest(LlmRequest $request): bool
            {
                return true;
            }

            public function generate(LlmRequest $request): LlmResponse
            {
                $this->calls++;

                if ($this->calls <= $this->failCount) {
                    throw new LlmProviderException($this->name, 'transient', 503, $this->retryable);
                }

                return new LlmResponse($this->successText, [], 'stop', new TokenUsage(1, 1, 2), $this->name, 'm', 1);
            }

            public function stream(LlmRequest $request, callable $onChunk, ?callable $shouldCancel = null): LlmResponse
            {
                return $this->generate($request);
            }

            public function cancel(string $requestId): void {}
        };
    }

    public function test_retryable_then_success(): void
    {
        config(['copilot.llm.max_retries' => 2, 'copilot.llm.retry_initial_ms' => 0]);
        $primary = $this->provider('groq', 1, true);
        $manager = new LlmProviderManager([$primary], 'groq', 'gemini');

        $response = $manager->generate(new LlmRequest('m', [], [], null, 0.0, 10));

        $this->assertSame('ok', $response->text);
        $this->assertSame(2, $primary->calls);
    }

    public function test_non_retryable_no_retry(): void
    {
        config(['copilot.llm.max_retries' => 2, 'copilot.llm.retry_initial_ms' => 0]);
        $primary = $this->provider('groq', 5, false);
        $manager = new LlmProviderManager([$primary], 'groq', 'gemini');

        try {
            $manager->generate(new LlmRequest('m', [], [], null, 0.0, 10));
            $this->fail('expected exception');
        } catch (LlmProviderException) {
        }

        $this->assertSame(1, $primary->calls);
    }

    public function test_provider_exhausts_then_fallback(): void
    {
        config(['copilot.llm.max_retries' => 1, 'copilot.llm.retry_initial_ms' => 0]);
        $primary = $this->provider('groq', 5, true);
        $fallback = $this->provider('gemini', 0, false, 'fallback-ok');
        $manager = new LlmProviderManager([$primary, $fallback], 'groq', 'gemini');

        $response = $manager->generate(new LlmRequest('m', [], [], null, 0.0, 10));

        $this->assertSame('fallback-ok', $response->text);
        $this->assertSame(2, $primary->calls); // 1 original + 1 retry
        $this->assertSame(1, $fallback->calls);
    }

    public function test_both_exhaust_preserves_exception(): void
    {
        config(['copilot.llm.max_retries' => 1, 'copilot.llm.retry_initial_ms' => 0]);
        $primary = $this->provider('groq', 5, true);
        $fallback = $this->provider('gemini', 5, true);
        $manager = new LlmProviderManager([$primary, $fallback], 'groq', 'gemini');

        $this->expectException(LlmProviderException::class);
        $manager->generate(new LlmRequest('m', [], [], null, 0.0, 10));
    }

    public function test_retry_count_respects_config(): void
    {
        config(['copilot.llm.max_retries' => 3, 'copilot.llm.retry_initial_ms' => 0]);
        $primary = $this->provider('groq', 5, true);
        $manager = new LlmProviderManager([$primary], 'groq', 'gemini');

        try {
            $manager->generate(new LlmRequest('m', [], [], null, 0.0, 10));
        } catch (LlmProviderException) {
        }

        $this->assertSame(4, $primary->calls); // 1 original + 3 retries
    }

    public function test_backoff_formula_and_cap(): void
    {
        config(['copilot.llm.max_retries' => 5, 'copilot.llm.retry_initial_ms' => 100, 'copilot.llm.retry_multiplier' => 2, 'copilot.llm.retry_max_ms' => 250]);
        $manager = new LlmProviderManager([], 'groq', 'gemini');

        $ref = new \ReflectionClass($manager);
        $method = $ref->getMethod('backoffMs');
        $method->setAccessible(true);

        $this->assertSame(100, $method->invoke($manager, 0, $this->retryConfig()));
        $this->assertSame(200, $method->invoke($manager, 1, $this->retryConfig()));
        $this->assertSame(250, $method->invoke($manager, 2, $this->retryConfig())); // capped
    }

    private function retryConfig(): array
    {
        return [
            'max_retries' => 5,
            'retry_initial_ms' => 100,
            'retry_multiplier' => 2,
            'retry_max_ms' => 250,
        ];
    }
}
