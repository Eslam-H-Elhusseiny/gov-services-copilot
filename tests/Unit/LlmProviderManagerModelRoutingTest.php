<?php

namespace Tests\Unit;

use App\Application\Copilot\Budget\BudgetService;
use App\Application\Copilot\Llm\LlmProviderManager;
use App\Domain\Copilot\Llm\LlmCapability;
use App\Domain\Copilot\Llm\LlmMessage;
use App\Domain\Copilot\Llm\LlmProvider;
use App\Domain\Copilot\Llm\LlmProviderException;
use App\Domain\Copilot\Llm\LlmRequest;
use App\Domain\Copilot\Llm\LlmResponse;
use App\Domain\Copilot\Llm\TokenUsage;
use App\Models\User;
use App\Models\WorkflowTokenUsage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LlmProviderManagerModelRoutingTest extends TestCase
{
    use RefreshDatabase;

    private function groqAttempts(): array
    {
        return [
            ['provider' => 'groq', 'model' => 'openai/gpt-oss-120b'],
            ['provider' => 'groq', 'model' => 'qwen/qwen3.8-27b'],
            ['provider' => 'groq', 'model' => 'openai/gpt-oss-20b'],
        ];
    }

    private function capturingProvider(string $name): LlmProvider
    {
        return new class($name) implements LlmProvider
        {
            public array $capturedModels = [];

            public function __construct(private string $name) {}

            public function name(): string
            {
                return $this->name;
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
                $this->capturedModels[] = $request->model;

                return new LlmResponse('ok', [], 'stop', new TokenUsage(10, 5, 15), $this->name, $request->model, 1);
            }

            public function stream(LlmRequest $request, callable $onChunk, ?callable $shouldCancel = null): LlmResponse
            {
                return $this->generate($request);
            }

            public function cancel(string $requestId): void {}
        };
    }

    private function failingProvider(string $name): LlmProvider
    {
        return new class($name) implements LlmProvider
        {
            public array $capturedModels = [];

            public function __construct(private string $name) {}

            public function name(): string
            {
                return $this->name;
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
                $this->capturedModels[] = $request->model;

                throw new LlmProviderException($this->name, 'overloaded', 503, true);
            }

            public function stream(LlmRequest $request, callable $onChunk, ?callable $shouldCancel = null): LlmResponse
            {
                return $this->generate($request);
            }

            public function cancel(string $requestId): void {}
        };
    }

    public function test_eligibility_model_prioritized_in_groq_attempts(): void
    {
        config(['copilot.llm.max_retries' => 0]);

        $user = User::factory()->create(['role' => 'officer']);
        $budgetService = app(BudgetService::class);
        $budgetService->getOrCreateCurrentBudget($user->id);

        $provider = $this->capturingProvider('groq');
        $manager = new LlmProviderManager(
            [$provider], 'groq', 'gemini',
            ['groq' => 'default', 'gemini' => 'gemini-model'],
            $this->groqAttempts(), $budgetService,
        );

        $request = new LlmRequest(
            'qwen/qwen3.8-27b', [new LlmMessage('user', 'hello')], [],
            null, 0.0, 10, $user->id, null, 'eligibility_identifier', 1,
        );

        $manager->generate($request);

        // Requested model is tried first (reordering works)
        $this->assertSame('qwen/qwen3.8-27b', $provider->capturedModels[0]);
    }

    public function test_drafter_model_prioritized_in_groq_attempts(): void
    {
        config(['copilot.llm.max_retries' => 0]);

        $user = User::factory()->create(['role' => 'officer']);
        $budgetService = app(BudgetService::class);
        $budgetService->getOrCreateCurrentBudget($user->id);

        $provider = $this->capturingProvider('groq');
        $manager = new LlmProviderManager(
            [$provider], 'groq', 'gemini',
            ['groq' => 'default', 'gemini' => 'gemini-model'],
            $this->groqAttempts(), $budgetService,
        );

        $request = new LlmRequest(
            'openai/gpt-oss-120b', [new LlmMessage('user', 'hello')], [],
            null, 0.0, 10, $user->id, null, 'response_drafter', 1,
        );

        $manager->generate($request);

        // Requested model is tried first (reordering works)
        $this->assertSame('openai/gpt-oss-120b', $provider->capturedModels[0]);
    }

    public function test_preferred_model_is_not_duplicated(): void
    {
        config(['copilot.llm.max_retries' => 0]);

        $user = User::factory()->create(['role' => 'officer']);
        $budgetService = app(BudgetService::class);
        $budgetService->getOrCreateCurrentBudget($user->id);

        $provider = $this->capturingProvider('groq');
        $manager = new LlmProviderManager(
            [$provider], 'groq', 'gemini',
            ['groq' => 'default', 'gemini' => 'gemini-model'],
            $this->groqAttempts(), $budgetService,
        );

        $request = new LlmRequest(
            'openai/gpt-oss-120b', [new LlmMessage('user', 'hello')], [],
            null, 0.0, 10, $user->id, null, 'test_step', 1,
        );

        $manager->generate($request);

        // Requested model is used (not duplicated)
        $this->assertSame('openai/gpt-oss-120b', $provider->capturedModels[0]);
        $this->assertSame(1, count($provider->capturedModels));
    }

    public function test_empty_requested_model_preserves_configured_order(): void
    {
        config(['copilot.llm.max_retries' => 0]);

        $user = User::factory()->create(['role' => 'officer']);
        $budgetService = app(BudgetService::class);
        $budgetService->getOrCreateCurrentBudget($user->id);

        $provider = $this->capturingProvider('groq');
        $manager = new LlmProviderManager(
            [$provider], 'groq', 'gemini',
            ['groq' => 'default', 'gemini' => 'gemini-model'],
            $this->groqAttempts(), $budgetService,
        );

        $request = new LlmRequest(
            '', [new LlmMessage('user', 'hello')], [],
            null, 0.0, 10, $user->id, null, 'test_step', 1,
        );

        $manager->generate($request);

        // Empty model preserves configured order (first configured model tried)
        $this->assertSame('openai/gpt-oss-120b', $provider->capturedModels[0]);
    }

    public function test_unknown_requested_model_is_handled_safely(): void
    {
        config(['copilot.llm.max_retries' => 0]);

        $user = User::factory()->create(['role' => 'officer']);
        $budgetService = app(BudgetService::class);
        $budgetService->getOrCreateCurrentBudget($user->id);

        $provider = $this->capturingProvider('groq');
        $manager = new LlmProviderManager(
            [$provider], 'groq', 'gemini',
            ['groq' => 'default', 'gemini' => 'gemini-model'],
            $this->groqAttempts(), $budgetService,
        );

        $request = new LlmRequest(
            'unknown/nonexistent-model', [new LlmMessage('user', 'hello')], [],
            null, 0.0, 10, $user->id, null, 'test_step', 1,
        );

        $manager->generate($request);

        // Unknown model is not reordered; first configured model tried
        $this->assertSame('openai/gpt-oss-120b', $provider->capturedModels[0]);
    }

    public function test_gemini_fallback_uses_its_own_model(): void
    {
        config(['copilot.llm.max_retries' => 0]);

        $user = User::factory()->create(['role' => 'officer']);
        $budgetService = app(BudgetService::class);
        $budgetService->getOrCreateCurrentBudget($user->id);

        $failingGroq = $this->failingProvider('groq');
        $geminiProvider = $this->capturingProvider('gemini');

        $manager = new LlmProviderManager(
            [$failingGroq, $geminiProvider], 'groq', 'gemini',
            ['groq' => 'default', 'gemini' => 'gemini-3.5-flash-lite'],
            $this->groqAttempts(), $budgetService,
        );

        $request = new LlmRequest(
            'qwen/qwen3.8-27b', [new LlmMessage('user', 'hello')], [],
            null, 0.0, 10, $user->id, null, 'test_step', 1,
        );

        $manager->generate($request);

        // Groq models tried first (reordered)
        $this->assertSame('qwen/qwen3.8-27b', $failingGroq->capturedModels[0]);
        // Gemini uses its own configured model, NOT the Groq requested model
        $this->assertSame('gemini-3.5-flash-lite', $geminiProvider->capturedModels[0]);
    }

    public function test_groq_requested_model_is_never_passed_to_gemini(): void
    {
        config(['copilot.llm.max_retries' => 0]);

        $user = User::factory()->create(['role' => 'officer']);
        $budgetService = app(BudgetService::class);
        $budgetService->getOrCreateCurrentBudget($user->id);

        $failingGroq = new class('groq') implements LlmProvider
        {
            public function name(): string
            {
                return 'groq';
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
                throw new LlmProviderException('groq', 'overloaded', 503, true);
            }

            public function stream(LlmRequest $request, callable $onChunk, ?callable $shouldCancel = null): LlmResponse
            {
                return $this->generate($request);
            }

            public function cancel(string $requestId): void {}
        };

        $geminiProvider = $this->capturingProvider('gemini');
        $manager = new LlmProviderManager(
            [$failingGroq, $geminiProvider], 'groq', 'gemini',
            ['groq' => 'default', 'gemini' => 'gemini-3.5-flash-lite'],
            $this->groqAttempts(), $budgetService,
        );

        $request = new LlmRequest(
            'qwen/qwen3.8-27b', [new LlmMessage('user', 'hello')], [],
            null, 0.0, 10, $user->id, null, 'test_step', 1,
        );

        $manager->generate($request);

        // Gemini captured its own model, never the Groq model
        foreach ($geminiProvider->capturedModels as $captured) {
            $this->assertSame('gemini-3.5-flash-lite', $captured);
        }
    }

    public function test_ledger_records_actual_routed_groq_model(): void
    {
        config(['copilot.llm.max_retries' => 0]);

        $user = User::factory()->create(['role' => 'officer']);
        $budgetService = app(BudgetService::class);
        $budgetService->getOrCreateCurrentBudget($user->id);

        $provider = $this->capturingProvider('groq');
        $manager = new LlmProviderManager(
            [$provider], 'groq', 'gemini',
            ['groq' => 'default', 'gemini' => 'gemini-model'],
            $this->groqAttempts(), $budgetService,
        );

        $request = new LlmRequest(
            'qwen/qwen3.8-27b', [new LlmMessage('user', 'hello')], [],
            null, 0.0, 10, $user->id, null, 'eligibility_identifier', 1,
        );

        $manager->generate($request);

        $ledger = WorkflowTokenUsage::where('user_id', $user->id)->first();
        $this->assertNotNull($ledger);
        $this->assertSame('qwen/qwen3.8-27b', $ledger->model);
        $this->assertSame('groq', $ledger->provider);
        $this->assertSame('completed', $ledger->status);
    }

    public function test_ledger_records_configured_gemini_model_on_fallback(): void
    {
        config(['copilot.llm.max_retries' => 0]);

        $user = User::factory()->create(['role' => 'officer']);
        $budgetService = app(BudgetService::class);
        $budgetService->getOrCreateCurrentBudget($user->id);

        $failingGroq = new class('groq') implements LlmProvider
        {
            public function name(): string
            {
                return 'groq';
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
                throw new LlmProviderException('groq', 'overloaded', 503, true);
            }

            public function stream(LlmRequest $request, callable $onChunk, ?callable $shouldCancel = null): LlmResponse
            {
                return $this->generate($request);
            }

            public function cancel(string $requestId): void {}
        };

        $geminiProvider = $this->capturingProvider('gemini');
        $manager = new LlmProviderManager(
            [$failingGroq, $geminiProvider], 'groq', 'gemini',
            ['groq' => 'default', 'gemini' => 'gemini-3.5-flash-lite'],
            $this->groqAttempts(), $budgetService,
        );

        $request = new LlmRequest(
            'qwen/qwen3.8-27b', [new LlmMessage('user', 'hello')], [],
            null, 0.0, 10, $user->id, null, 'test_step', 1,
        );

        $manager->generate($request);

        // Gemini fallback ledger records Gemini's configured model
        $ledgers = WorkflowTokenUsage::where('user_id', $user->id)->orderBy('id')->get();
        $geminiLedger = $ledgers->where('provider', 'gemini')->first();
        $this->assertNotNull($geminiLedger);
        $this->assertSame('gemini-3.5-flash-lite', $geminiLedger->model);
    }

    public function test_every_groq_attempt_has_own_ledger_record(): void
    {
        config(['copilot.llm.max_retries' => 0]);

        $user = User::factory()->create(['role' => 'officer']);
        $budgetService = app(BudgetService::class);
        $budgetService->getOrCreateCurrentBudget($user->id);

        // All Groq attempts fail
        $failingGroq = new class('groq') implements LlmProvider
        {
            public function name(): string
            {
                return 'groq';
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
                throw new LlmProviderException('groq', 'error', 503, true);
            }

            public function stream(LlmRequest $request, callable $onChunk, ?callable $shouldCancel = null): LlmResponse
            {
                return $this->generate($request);
            }

            public function cancel(string $requestId): void {}
        };

        $geminiProvider = new class('gemini') implements LlmProvider
        {
            public function name(): string
            {
                return 'gemini';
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
                return new LlmResponse('ok', [], 'stop', new TokenUsage(10, 5, 15), 'gemini', 'gemini-model', 1);
            }

            public function stream(LlmRequest $request, callable $onChunk, ?callable $shouldCancel = null): LlmResponse
            {
                return $this->generate($request);
            }

            public function cancel(string $requestId): void {}
        };

        $manager = new LlmProviderManager(
            [$failingGroq, $geminiProvider], 'groq', 'gemini',
            ['groq' => 'default', 'gemini' => 'gemini-model'],
            $this->groqAttempts(), $budgetService,
        );

        $request = new LlmRequest(
            'qwen/qwen3.8-27b', [new LlmMessage('user', 'hello')], [],
            null, 0.0, 10, $user->id, null, 'test_step', 1,
        );

        $manager->generate($request);

        // 3 Groq attempts + 1 Gemini fallback = 4 ledger records
        $ledgers = WorkflowTokenUsage::where('user_id', $user->id)->get();
        $this->assertCount(4, $ledgers);

        // All Groq attempts have unknown status (failed)
        $groqLedgers = $ledgers->where('provider', 'groq');
        $this->assertCount(3, $groqLedgers);
        foreach ($groqLedgers as $ledger) {
            $this->assertSame('unknown', $ledger->status);
        }

        // Gemini fallback has completed status
        $geminiLedger = $ledgers->where('provider', 'gemini')->first();
        $this->assertSame('completed', $geminiLedger->status);
    }
}
