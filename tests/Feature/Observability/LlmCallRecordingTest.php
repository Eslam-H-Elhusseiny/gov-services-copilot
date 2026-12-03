<?php

declare(strict_types=1);

namespace Tests\Feature\Observability;

use App\Application\Copilot\Contracts\CaseRepository;
use App\Application\Copilot\Llm\LlmProviderManager;
use App\Application\Copilot\Observability\TraceStore;
use App\Domain\Copilot\Llm\LlmCapability;
use App\Domain\Copilot\Llm\LlmMessage;
use App\Domain\Copilot\Llm\LlmProvider;
use App\Domain\Copilot\Llm\LlmProviderException;
use App\Domain\Copilot\Llm\LlmRequest;
use App\Domain\Copilot\Llm\LlmResponse;
use App\Domain\Copilot\Llm\TokenUsage;
use App\Models\LlmCall;
use App\Models\ModelPricing;
use App\Models\User;
use App\Models\WorkflowRun;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LlmCallRecordingTest extends TestCase
{
    use RefreshDatabase;

    private function pricing(string $provider, string $model): void
    {
        ModelPricing::create([
            'provider' => $provider,
            'model' => $model,
            'input_price_per_1k' => 0.001,
            'output_price_per_1k' => 0.002,
            'currency' => 'USD',
            'effective_from' => now()->toDateString(),
            'created_at' => now(),
        ]);
    }

    /**
     * @return array{user: User, run: WorkflowRun}
     */
    private function makeRun(): array
    {
        $user = User::factory()->create(['role' => 'officer']);
        app(CaseRepository::class)->createConsultation($user->id, 'Title', 'Situation', 'reasoning', 'GSC-CORR-REC');

        return ['user' => $user, 'run' => WorkflowRun::first()];
    }

    private function manager(TraceStore $store, array $providers, string $default, string $fallback, array $models, array $attempts): LlmProviderManager
    {
        return new LlmProviderManager($providers, $default, $fallback, $models, $attempts, null, $store);
    }

    public function test_successful_invocation_is_recorded_once(): void
    {
        $this->pricing('fake', 'fake-model');
        ['user' => $user, 'run' => $run] = $this->makeRun();

        $fake = new class implements LlmProvider
        {
            public function name(): string
            {
                return 'fake';
            }

            public function supports(LlmCapability $capability, ?string $model = null): bool
            {
                return true;
            }

            public function supportsRequest(LlmRequest $request): bool
            {
                return true;
            }

            public function generate(LlmRequest $request): LlmResponse
            {
                return new LlmResponse('ok', [], 'stop', new TokenUsage(10, 5), 'fake', $request->model, 7);
            }
        };

        $manager = $this->manager(app(TraceStore::class), [$fake], 'fake', 'fake', ['fake' => 'fake-model'], [['provider' => 'fake', 'model' => 'fake-model']]);

        $manager->generate(new LlmRequest(
            model: 'fake-model',
            messages: [new LlmMessage('user', 'q')],
            userId: $user->id,
            workflowRunId: $run->id,
            step: 'response_drafter',
            correlationId: 'GSC-CORR-REC',
        ));

        $this->assertSame(1, LlmCall::count());
        $call = LlmCall::first();
        $this->assertSame($run->id, $call->workflow_run_id);
        $this->assertSame($user->id, $call->user_id);
        $this->assertSame('response_drafter', $call->agent);
        $this->assertSame(10, $call->input_tokens);
        $this->assertSame(5, $call->output_tokens);
        $this->assertSame('success', $call->status);
        $this->assertSame(7, $call->duration_ms);
        $this->assertNull($call->cost);
    }

    public function test_missing_usage_is_recorded_with_null_tokens(): void
    {
        $this->pricing('fake', 'fake-model');
        ['user' => $user, 'run' => $run] = $this->makeRun();

        $fake = new class implements LlmProvider
        {
            public function name(): string
            {
                return 'fake';
            }

            public function supports(LlmCapability $capability, ?string $model = null): bool
            {
                return true;
            }

            public function supportsRequest(LlmRequest $request): bool
            {
                return true;
            }

            public function generate(LlmRequest $request): LlmResponse
            {
                return new LlmResponse('ok', [], 'stop', null, 'fake', $request->model, 3);
            }
        };

        $manager = $this->manager(app(TraceStore::class), [$fake], 'fake', 'fake', ['fake' => 'fake-model'], [['provider' => 'fake', 'model' => 'fake-model']]);

        $manager->generate(new LlmRequest(model: 'fake-model', messages: [new LlmMessage('user', 'q')], userId: $user->id, workflowRunId: $run->id, step: 'response_drafter'));

        $call = LlmCall::first();
        $this->assertNotNull($call);
        $this->assertNull($call->input_tokens);
        $this->assertNull($call->output_tokens);
        $this->assertSame('success', $call->status);
    }

    public function test_failed_attempt_is_recorded(): void
    {
        $this->pricing('fake', 'fake-model');
        ['user' => $user, 'run' => $run] = $this->makeRun();

        $fake = new class implements LlmProvider
        {
            public function name(): string
            {
                return 'fake';
            }

            public function supports(LlmCapability $capability, ?string $model = null): bool
            {
                return true;
            }

            public function supportsRequest(LlmRequest $request): bool
            {
                return true;
            }

            public function generate(LlmRequest $request): LlmResponse
            {
                throw new LlmProviderException('fake', 'boom', 500, false);
            }
        };

        $manager = $this->manager(app(TraceStore::class), [$fake], 'fake', 'fake', ['fake' => 'fake-model'], [['provider' => 'fake', 'model' => 'fake-model']]);

        try {
            $manager->generate(new LlmRequest(model: 'fake-model', messages: [new LlmMessage('user', 'q')], userId: $user->id, workflowRunId: $run->id, step: 'response_drafter'));
        } catch (LlmProviderException) {
        }

        $this->assertSame(1, LlmCall::count());
        $call = LlmCall::first();
        $this->assertSame('failed', $call->status);
        $this->assertNotNull($call->error_message);
    }

    public function test_retry_and_fallback_record_once_per_invocation(): void
    {
        $this->pricing('default', 'model-a');
        $this->pricing('fallback', 'model-b');
        ['user' => $user, 'run' => $run] = $this->makeRun();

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

            public function supportsRequest(LlmRequest $request): bool
            {
                return true;
            }

            public function generate(LlmRequest $request): LlmResponse
            {
                throw new LlmProviderException('default', 'retryable', 503, true);
            }
        };

        $fallback = new class implements LlmProvider
        {
            public function name(): string
            {
                return 'fallback';
            }

            public function supports(LlmCapability $capability, ?string $model = null): bool
            {
                return true;
            }

            public function supportsRequest(LlmRequest $request): bool
            {
                return true;
            }

            public function generate(LlmRequest $request): LlmResponse
            {
                return new LlmResponse('ok', [], 'stop', new TokenUsage(2, 1), 'fallback', $request->model, 4);
            }
        };

        $manager = $this->manager(app(TraceStore::class), [$default, $fallback], 'default', 'fallback', ['default' => 'model-a', 'fallback' => 'model-b'], [['provider' => 'default', 'model' => 'model-a']]);

        $manager->generate(new LlmRequest(model: 'model-a', messages: [new LlmMessage('user', 'q')], userId: $user->id, workflowRunId: $run->id, step: 'response_drafter'));

        // default retried (max 2 retries => 3 attempts) + 1 fallback success
        $this->assertSame(4, LlmCall::count());
        $this->assertSame(3, LlmCall::where('status', 'failed')->count());
        $this->assertSame(1, LlmCall::where('status', 'success')->count());
    }

    public function test_call_without_workflow_run_is_skipped(): void
    {
        $this->pricing('fake', 'fake-model');
        $user = User::factory()->create(['role' => 'officer']);

        $fake = new class implements LlmProvider
        {
            public function name(): string
            {
                return 'fake';
            }

            public function supports(LlmCapability $capability, ?string $model = null): bool
            {
                return true;
            }

            public function supportsRequest(LlmRequest $request): bool
            {
                return true;
            }

            public function generate(LlmRequest $request): LlmResponse
            {
                return new LlmResponse('ok', [], 'stop', new TokenUsage(1, 1), 'fake', $request->model, 1);
            }
        };

        $manager = $this->manager(app(TraceStore::class), [$fake], 'fake', 'fake', ['fake' => 'fake-model'], [['provider' => 'fake', 'model' => 'fake-model']]);

        $manager->generate(new LlmRequest(model: 'fake-model', messages: [new LlmMessage('user', 'q')], userId: $user->id, workflowRunId: null, step: 'generate_answer'));

        $this->assertSame(0, LlmCall::count());
    }

    public function test_call_without_pricing_is_skipped(): void
    {
        ['user' => $user, 'run' => $run] = $this->makeRun();

        $fake = new class implements LlmProvider
        {
            public function name(): string
            {
                return 'fake';
            }

            public function supports(LlmCapability $capability, ?string $model = null): bool
            {
                return true;
            }

            public function supportsRequest(LlmRequest $request): bool
            {
                return true;
            }

            public function generate(LlmRequest $request): LlmResponse
            {
                return new LlmResponse('ok', [], 'stop', new TokenUsage(1, 1), 'fake', $request->model, 1);
            }
        };

        $manager = $this->manager(app(TraceStore::class), [$fake], 'fake', 'fake', ['fake' => 'fake-model'], [['provider' => 'fake', 'model' => 'fake-model']]);

        $manager->generate(new LlmRequest(model: 'fake-model', messages: [new LlmMessage('user', 'q')], userId: $user->id, workflowRunId: $run->id, step: 'response_drafter'));

        $this->assertSame(0, LlmCall::count());
    }
}
