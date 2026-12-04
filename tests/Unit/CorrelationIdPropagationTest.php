<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Application\Copilot\Agents\EligibilityIdentifierAgent;
use App\Application\Copilot\Agents\ResponseDrafterAgent;
use App\Application\Copilot\Llm\LlmProviderManager;
use App\Domain\Copilot\Llm\LlmCapability;
use App\Domain\Copilot\Llm\LlmMessage;
use App\Domain\Copilot\Llm\LlmProvider;
use App\Domain\Copilot\Llm\LlmProviderException;
use App\Domain\Copilot\Llm\LlmRequest;
use App\Domain\Copilot\Llm\LlmResponse;
use App\Domain\Copilot\Llm\TokenUsage;
use Tests\TestCase;

class CorrelationIdPropagationTest extends TestCase
{
    public ?LlmRequest $captured = null;

    public ?LlmRequest $fallbackCaptured = null;

    private function manager(): LlmProviderManager
    {
        $fake = new class($this) implements LlmProvider
        {
            public function __construct(private CorrelationIdPropagationTest $test) {}

            public function name(): string
            {
                return 'fake';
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
                $this->test->captured = $request;

                return new LlmResponse(
                    '{"sufficient": true, "missing": []}',
                    [],
                    'stop',
                    new TokenUsage(10, 5),
                    'fake',
                    $request->model,
                    1,
                );
            }
        };

        return new LlmProviderManager(
            [$fake],
            'fake',
            'fake',
            ['fake' => 'fake-model'],
            [['provider' => 'fake', 'model' => 'fake-model']],
        );
    }

    public function test_eligibility_agent_receives_correlation_id(): void
    {
        $agent = new EligibilityIdentifierAgent($this->manager(), 'fake-model');

        $agent->analyze('A citizen question long enough.', [], 1, 1, 'GSC-CORR-ABC123');

        $this->assertSame('GSC-CORR-ABC123', $this->captured?->correlationId);
    }

    public function test_drafter_agent_receives_correlation_id(): void
    {
        $agent = new ResponseDrafterAgent($this->manager(), 'fake-model');

        $agent->draft('A citizen question.', [], null, 1, 1, 'GSC-CORR-XYZ789');

        $this->assertSame('GSC-CORR-XYZ789', $this->captured?->correlationId);
    }

    public function test_correlation_id_survives_provider_fallback(): void
    {
        $default = new class implements LlmProvider
        {
            public function name(): string
            {
                return 'default';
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
                throw new LlmProviderException('default', 'retryable failure', 503, true);
            }
        };

        $fallback = new class($this) implements LlmProvider
        {
            public function __construct(private CorrelationIdPropagationTest $test) {}

            public function name(): string
            {
                return 'fallback';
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
                $this->test->fallbackCaptured = $request;

                return new LlmResponse('ok', [], 'stop', new TokenUsage(1, 1), 'fallback', $request->model, 1);
            }
        };

        $manager = new LlmProviderManager(
            [$default, $fallback],
            'default',
            'fallback',
            ['default' => 'model-a', 'fallback' => 'model-b'],
            [['provider' => 'default', 'model' => 'model-a']],
        );

        $request = new LlmRequest(
            model: 'model-a',
            messages: [new LlmMessage('user', 'question')],
            correlationId: 'GSC-CORR-FALLBACK',
        );

        $manager->generate($request);

        $this->assertNotNull($this->fallbackCaptured);
        $this->assertSame('GSC-CORR-FALLBACK', $this->fallbackCaptured?->correlationId);
    }
}
