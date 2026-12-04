<?php

namespace Tests\Unit;

use App\Application\Copilot\Llm\LlmProviderManager;
use App\Domain\Copilot\Llm\LlmCapability;
use App\Domain\Copilot\Llm\LlmMessage;
use App\Domain\Copilot\Llm\LlmProvider;
use App\Domain\Copilot\Llm\LlmProviderException;
use App\Domain\Copilot\Llm\LlmRequest;
use App\Domain\Copilot\Llm\LlmResponse;
use RuntimeException;
use Tests\TestCase;

class LlmProviderManagerFallbackTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['copilot.llm.max_retries' => 0]);
    }

    private function request(): LlmRequest
    {
        return new LlmRequest('placeholder', [new LlmMessage('user', 'hi')], [], null, 0.0, 1024);
    }

    /**
     * @param  array<string, string>  $behavior  model => success|retryable|fatal
     */
    private function manager(array $groqBehavior, array $geminiBehavior = []): array
    {
        $groq = new QueueProvider('groq', $groqBehavior);
        $gemini = new QueueProvider('gemini', $geminiBehavior);

        $attempts = [
            ['provider' => 'groq', 'model' => 'openai/gpt-oss-120b', 'max_tokens' => 111],
            ['provider' => 'groq', 'model' => 'qwen/qwen3.8-27b', 'max_tokens' => 222],
            ['provider' => 'groq', 'model' => 'openai/gpt-oss-20b', 'max_tokens' => 333],
        ];

        $manager = new LlmProviderManager(
            [$groq, $gemini],
            'groq',
            'gemini',
            ['groq' => 'openai/gpt-oss-120b', 'gemini' => 'gemini-3.5-flash-lite'],
            $attempts,
        );

        return [$manager, $groq, $gemini];
    }

    public function test_first_model_succeeds_without_fallback(): void
    {
        [$manager, $groq, $gemini] = $this->manager(['openai/gpt-oss-120b' => 'success']);

        $manager->generate($this->request());

        $this->assertCount(1, $groq->calls);
        $this->assertCount(0, $gemini->calls);
        $this->assertFalse($manager->lastDiagnostics['fallback_used']);
        $this->assertSame('groq', $manager->lastDiagnostics['success_provider']);
    }

    public function test_first_429_advances_to_second_model(): void
    {
        [$manager, $groq] = $this->manager(['openai/gpt-oss-120b' => 'retryable']);

        $manager->generate($this->request());

        $this->assertSame(['openai/gpt-oss-120b', 'qwen/qwen3.8-27b'], array_column($groq->calls, 'model'));
        $this->assertSame('qwen/qwen3.8-27b', $manager->lastDiagnostics['success_model']);
    }

    public function test_first_two_retryable_third_succeeds(): void
    {
        [$manager, $groq] = $this->manager([
            'openai/gpt-oss-120b' => 'retryable',
            'qwen/qwen3.8-27b' => 'retryable',
        ]);

        $manager->generate($this->request());

        $this->assertCount(3, $groq->calls);
        $this->assertSame('openai/gpt-oss-20b', $manager->lastDiagnostics['success_model']);
    }

    public function test_all_groq_retryable_then_gemini_succeeds(): void
    {
        [$manager, $groq, $gemini] = $this->manager(
            ['openai/gpt-oss-120b' => 'retryable', 'qwen/qwen3.8-27b' => 'retryable', 'openai/gpt-oss-20b' => 'retryable'],
            ['gemini-3.5-flash-lite' => 'success'],
        );

        $manager->generate($this->request());

        $this->assertCount(3, $groq->calls);
        $this->assertCount(1, $gemini->calls);
        $this->assertTrue($manager->lastDiagnostics['fallback_used']);
        $this->assertSame('gemini', $manager->lastDiagnostics['success_provider']);
        $this->assertNotNull($manager->lastFallback);
    }

    public function test_all_fail_including_gemini_propagates(): void
    {
        [$manager] = $this->manager(
            ['openai/gpt-oss-120b' => 'retryable', 'qwen/qwen3.8-27b' => 'retryable', 'openai/gpt-oss-20b' => 'retryable'],
            ['gemini-3.5-flash-lite' => 'retryable'],
        );

        $this->expectException(LlmProviderException::class);
        $manager->generate($this->request());
    }

    public function test_non_retryable_shared_config_error_stops_iteration(): void
    {
        [$manager, $groq, $gemini] = $this->manager(['openai/gpt-oss-120b' => 'fatal']);

        try {
            $manager->generate($this->request());
            $this->fail('Expected LlmProviderException.');
        } catch (LlmProviderException) {
        }

        $this->assertCount(1, $groq->calls);
        $this->assertCount(0, $gemini->calls);
    }

    public function test_model_order_is_preserved(): void
    {
        [$manager, $groq] = $this->manager([
            'openai/gpt-oss-120b' => 'retryable',
            'qwen/qwen3.8-27b' => 'retryable',
        ]);

        $manager->generate($this->request());

        $this->assertSame(
            ['openai/gpt-oss-120b', 'qwen/qwen3.8-27b', 'openai/gpt-oss-20b'],
            array_column($groq->calls, 'model'),
        );
    }

    public function test_diagnostics_record_attempts_and_failures(): void
    {
        [$manager] = $this->manager([
            'openai/gpt-oss-120b' => 'retryable',
            'qwen/qwen3.8-27b' => 'retryable',
        ]);

        $manager->generate($this->request());

        $attempts = $manager->lastDiagnostics['attempts'];
        $this->assertCount(3, $attempts);
        $this->assertTrue($attempts[0]['retryable']);
        $this->assertSame(429, $attempts[0]['status']);
        $this->assertSame('success', $attempts[2]['status']);
    }
}

final class QueueProvider implements LlmProvider
{
    /** @var array<int, array{model: string, max_tokens: int|null}> */
    public array $calls = [];

    /**
     * @param  array<string, string>  $behavior
     */
    public function __construct(private string $providerName, private array $behavior) {}

    public function name(): string
    {
        return $this->providerName;
    }

    public function supports(LlmCapability $capability, ?string $model = null): bool
    {
        return true;
    }

    public function stream(LlmRequest $request, callable $onChunk, ?callable $shouldCancel = null): LlmResponse
    {

        return $this->generate($request);

    }

    public function supportsRequest(LlmRequest $request): bool
    {
        return true;
    }

    public function generate(LlmRequest $request): LlmResponse
    {
        $this->calls[] = ['model' => $request->model, 'max_tokens' => $request->maxTokens];

        $behavior = $this->behavior[$request->model] ?? 'success';

        if ($behavior === 'retryable') {
            throw new LlmProviderException($this->providerName, 'retry', 429, true);
        }

        if ($behavior === 'fatal') {
            throw new LlmProviderException($this->providerName, 'fatal', 400, false);
        }

        if ($behavior === 'exception') {
            throw new RuntimeException('boom');
        }

        return new LlmResponse('ok', [], 'stop', null, $this->providerName, $request->model, 1);
    }
}
