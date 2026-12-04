<?php

namespace Tests\Unit;

use App\Application\Copilot\Agents\EligibilityIdentifierAgent;
use App\Application\Copilot\Budget\BudgetService;
use App\Application\Copilot\Llm\LlmProviderManager;
use App\Domain\Copilot\Budget\BudgetExceededException;
use App\Domain\Copilot\Llm\LlmCapability;
use App\Domain\Copilot\Llm\LlmProvider;
use App\Domain\Copilot\Llm\LlmRequest;
use App\Domain\Copilot\Llm\LlmResponse;
use App\Domain\Copilot\Llm\TokenUsage;
use App\Domain\Copilot\Retrieval\RetrievedChunk;
use App\Models\ServiceCase;
use App\Models\User;
use App\Models\WorkflowRun;
use App\Models\WorkflowTokenUsage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class EligibilityIdentifierAgentBudgetTest extends TestCase
{
    use RefreshDatabase;

    public function test_eligibility_request_carries_budget_context_to_provider(): void
    {
        config(['copilot.llm.max_retries' => 0, 'copilot.llm.retry_initial_ms' => 0]);

        $user = User::factory()->create(['role' => 'officer']);
        $budgetService = app(BudgetService::class);
        $budgetService->getOrCreateCurrentBudget($user->id);

        $capturedRequest = null;
        $provider = new class('groq') implements LlmProvider
        {
            public ?LlmRequest $captured = null;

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
                $this->captured = $request;

                return new LlmResponse(
                    '{"sufficient": true, "missing": []}',
                    [],
                    'stop',
                    new TokenUsage(10, 5, 15),
                    'groq',
                    'm',
                    1,
                );
            }

            public function stream(LlmRequest $request, callable $onChunk, ?callable $shouldCancel = null): LlmResponse
            {
                return $this->generate($request);
            }

            public function cancel(string $requestId): void {}
        };

        $manager = new LlmProviderManager([$provider], 'groq', 'gemini', [], [], $budgetService);
        $agent = new EligibilityIdentifierAgent($manager, 'test-model');

        $chunks = [
            new RetrievedChunk(1, 'Some regulatory content here.', 1, 1, 'file.pdf', null, 'section', 'clause', 0.9, 1, ''),
        ];

        // Create a workflow run so the FK constraint on workflow_run_id is satisfied.
        $case = ServiceCase::create([
            'user_id' => $user->id,
            'title' => 'Test Case',
            'situation' => 'Test situation',
            'status' => 'received',
        ]);

        $workflowRun = WorkflowRun::create([
            'case_id' => $case->id,
            'run_uuid' => (string) Str::uuid(),
            'run_type' => 'officer',
            'current_state' => 'RECEIVED',
            'created_at' => now(),
        ]);

        $result = $agent->analyze('Do I qualify for this service?', $chunks, $user->id, $workflowRun->id);

        $this->assertTrue($result['sufficient']);
        $this->assertSame([], $result['missing']);

        $this->assertNotNull($provider->captured);
        $this->assertSame($user->id, $provider->captured->userId);
        $this->assertSame($workflowRun->id, $provider->captured->workflowRunId);
        $this->assertSame('eligibility_identifier', $provider->captured->step);
        $this->assertSame(1, $provider->captured->attemptNumber);

        // Budget ledger was created with the context
        $ledger = WorkflowTokenUsage::where('user_id', $user->id)->first();
        $this->assertNotNull($ledger);
        $this->assertSame($workflowRun->id, (int) $ledger->workflow_run_id);
        $this->assertSame('eligibility_identifier', $ledger->step);
        $this->assertSame('groq', $ledger->provider);
    }

    public function test_eligibility_request_without_user_context_skips_enforcement(): void
    {
        config(['copilot.llm.max_retries' => 0, 'copilot.llm.retry_initial_ms' => 0]);

        $budgetService = app(BudgetService::class);
        $provider = new class('groq') implements LlmProvider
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
                return new LlmResponse('{"sufficient": true, "missing": []}', [], 'stop', new TokenUsage(10, 5, 15), 'groq', 'm', 1);
            }

            public function stream(LlmRequest $request, callable $onChunk, ?callable $shouldCancel = null): LlmResponse
            {
                return $this->generate($request);
            }

            public function cancel(string $requestId): void {}
        };

        $manager = new LlmProviderManager([$provider], 'groq', 'gemini', [], [], $budgetService);
        $agent = new EligibilityIdentifierAgent($manager, 'test-model');

        $chunks = [
            new RetrievedChunk(1, 'Some regulatory content here.', 1, 1, 'file.pdf', null, 'section', 'clause', 0.9, 1, ''),
        ];

        // No userId or workflowRunId -> enforcement skipped
        $result = $agent->analyze('Do I qualify?', $chunks);

        $this->assertTrue($result['sufficient']);
        $this->assertCount(0, WorkflowTokenUsage::all());
    }

    public function test_eligibility_insufficient_question_returns_missing_without_llm_call(): void
    {
        config(['copilot.llm.max_retries' => 0, 'copilot.llm.retry_initial_ms' => 0]);

        $user = User::factory()->create(['role' => 'officer']);
        $budgetService = app(BudgetService::class);
        $budgetService->getOrCreateCurrentBudget($user->id);

        $provider = new class('groq') implements LlmProvider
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
                return new LlmResponse('{"sufficient": true, "missing": []}', [], 'stop', new TokenUsage(10, 5, 15), 'groq', 'm', 1);
            }

            public function stream(LlmRequest $request, callable $onChunk, ?callable $shouldCancel = null): LlmResponse
            {
                return $this->generate($request);
            }

            public function cancel(string $requestId): void {}
        };

        $manager = new LlmProviderManager([$provider], 'groq', 'gemini', [], [], $budgetService);
        $agent = new EligibilityIdentifierAgent($manager, 'test-model');

        $result = $agent->analyze('hi', [], $user->id, 1);

        $this->assertFalse($result['sufficient']);
        $this->assertCount(1, $result['missing']);
        $this->assertCount(0, WorkflowTokenUsage::all());
    }

    public function test_eligibility_agent_uses_injected_model(): void
    {
        config(['copilot.llm.max_retries' => 0]);

        $user = User::factory()->create(['role' => 'officer']);
        $budgetService = app(BudgetService::class);
        $budgetService->getOrCreateCurrentBudget($user->id);

        $provider = new class('groq') implements LlmProvider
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

                return new LlmResponse('{"sufficient": true, "missing": []}', [], 'stop', new TokenUsage(10, 5, 15), 'groq', $request->model, 1);
            }

            public function stream(LlmRequest $request, callable $onChunk, ?callable $shouldCancel = null): LlmResponse
            {
                return $this->generate($request);
            }

            public function cancel(string $requestId): void {}
        };

        $manager = new LlmProviderManager([$provider], 'groq', 'gemini', [], [], $budgetService);
        $agent = new EligibilityIdentifierAgent($manager, 'qwen/qwen3.8-27b');

        $chunks = [
            new RetrievedChunk(1, 'Some regulatory content here.', 1, 1, 'file.pdf', null, 'section', 'clause', 0.9, 1, ''),
        ];

        $case = ServiceCase::create([
            'user_id' => $user->id,
            'title' => 'Test Case',
            'situation' => 'Test situation',
            'status' => 'received',
        ]);

        $workflowRun = WorkflowRun::create([
            'case_id' => $case->id,
            'run_uuid' => (string) Str::uuid(),
            'run_type' => 'officer',
            'current_state' => 'RECEIVED',
            'created_at' => now(),
        ]);

        $result = $agent->analyze('Do I qualify for this service?', $chunks, $user->id, $workflowRun->id);

        $this->assertTrue($result['sufficient']);
        $this->assertSame('qwen/qwen3.8-27b', $provider->capturedModels[0]);
    }

    public function test_eligibility_agent_model_reaches_provider_and_ledger(): void
    {
        config(['copilot.llm.max_retries' => 0]);

        $user = User::factory()->create(['role' => 'officer']);
        $budgetService = app(BudgetService::class);
        $budgetService->getOrCreateCurrentBudget($user->id);

        $provider = new class('groq') implements LlmProvider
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

                return new LlmResponse('{"sufficient": true, "missing": []}', [], 'stop', new TokenUsage(10, 5, 15), 'groq', $request->model, 1);
            }

            public function stream(LlmRequest $request, callable $onChunk, ?callable $shouldCancel = null): LlmResponse
            {
                return $this->generate($request);
            }

            public function cancel(string $requestId): void {}
        };

        $manager = new LlmProviderManager([$provider], 'groq', 'gemini', [], [], $budgetService);
        $agent = new EligibilityIdentifierAgent($manager, 'qwen/qwen3.8-27b');

        $chunks = [
            new RetrievedChunk(1, 'Some regulatory content here.', 1, 1, 'file.pdf', null, 'section', 'clause', 0.9, 1, ''),
        ];

        $case = ServiceCase::create([
            'user_id' => $user->id,
            'title' => 'Test Case',
            'situation' => 'Test situation',
            'status' => 'received',
        ]);

        $workflowRun = WorkflowRun::create([
            'case_id' => $case->id,
            'run_uuid' => (string) Str::uuid(),
            'run_type' => 'officer',
            'current_state' => 'RECEIVED',
            'created_at' => now(),
        ]);

        $agent->analyze('Do I qualify for this service?', $chunks, $user->id, $workflowRun->id);

        // Model reaches provider
        $this->assertSame('qwen/qwen3.8-27b', $provider->capturedModels[0]);

        // Ledger records the agent's model
        $ledger = WorkflowTokenUsage::where('user_id', $user->id)->first();
        $this->assertNotNull($ledger);
        $this->assertSame('qwen/qwen3.8-27b', $ledger->model);
    }

    public function test_budget_exceeded_exception_propagates_unchanged_from_analyze(): void
    {
        config(['copilot.llm.max_retries' => 0, 'copilot.llm.retry_initial_ms' => 0]);

        $user = User::factory()->create(['role' => 'officer']);
        $budgetService = app(BudgetService::class);
        $budgetService->getOrCreateCurrentBudget($user->id);

        $provider = new class('groq') implements LlmProvider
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
                throw new BudgetExceededException('groq', 'Monthly token budget exhausted.', 0);
            }

            public function stream(LlmRequest $request, callable $onChunk, ?callable $shouldCancel = null): LlmResponse
            {
                return $this->generate($request);
            }

            public function cancel(string $requestId): void {}
        };

        $manager = new LlmProviderManager([$provider], 'groq', 'gemini', [], [], $budgetService);
        $agent = new EligibilityIdentifierAgent($manager, 'test-model');

        $chunks = [
            new RetrievedChunk(1, 'Some regulatory content here.', 1, 1, 'file.pdf', null, 'section', 'clause', 0.9, 1, ''),
        ];

        $case = ServiceCase::create([
            'user_id' => $user->id,
            'title' => 'Test Case',
            'situation' => 'Test situation',
            'status' => 'received',
        ]);

        $workflowRun = WorkflowRun::create([
            'case_id' => $case->id,
            'run_uuid' => (string) Str::uuid(),
            'run_type' => 'officer',
            'current_state' => 'RECEIVED',
            'created_at' => now(),
        ]);

        $this->expectException(BudgetExceededException::class);
        $agent->analyze('Do I qualify for this service?', $chunks, $user->id, $workflowRun->id);
    }
}
