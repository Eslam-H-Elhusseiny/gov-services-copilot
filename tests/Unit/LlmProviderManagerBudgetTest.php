<?php

namespace Tests\Unit;

use App\Application\Copilot\Budget\BudgetService;
use App\Application\Copilot\Llm\LlmProviderManager;
use App\Domain\Copilot\Budget\BudgetExceededException;
use App\Domain\Copilot\Llm\LlmCapability;
use App\Domain\Copilot\Llm\LlmMessage;
use App\Domain\Copilot\Llm\LlmProvider;
use App\Domain\Copilot\Llm\LlmProviderException;
use App\Domain\Copilot\Llm\LlmRequest;
use App\Domain\Copilot\Llm\LlmResponse;
use App\Domain\Copilot\Llm\TokenUsage;
use App\Models\User;
use App\Models\UserBudget;
use App\Models\WorkflowTokenUsage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LlmProviderManagerBudgetTest extends TestCase
{
    use RefreshDatabase;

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
                return true;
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

                return new LlmResponse($this->successText, [], 'stop', new TokenUsage(10, 5, 15), $this->name, 'm', 1);
            }

            public function stream(LlmRequest $request, callable $onChunk, ?callable $shouldCancel = null): LlmResponse
            {
                return $this->generate($request);
            }

            public function cancel(string $requestId): void {}
        };
    }

    public function test_successful_call_reserves_and_reconciles_tokens(): void
    {
        config(['copilot.llm.max_retries' => 0, 'copilot.llm.retry_initial_ms' => 0]);

        $user = User::factory()->create(['role' => 'officer']);
        $budgetService = app(BudgetService::class);
        $budgetService->getOrCreateCurrentBudget($user->id);

        $provider = $this->provider('groq', 0, false);
        $manager = new LlmProviderManager([$provider], 'groq', 'gemini', [], [], $budgetService);

        $request = new LlmRequest('m', [new LlmMessage('user', 'hello world')], [], null, 0.0, 10, $user->id, null, 'test_step', 1);
        $response = $manager->generate($request);

        $this->assertSame('ok', $response->text);

        $ledger = WorkflowTokenUsage::where('user_id', $user->id)->first();
        $this->assertNotNull($ledger);
        $this->assertSame('completed', $ledger->status);
        $this->assertSame(15, (int) $ledger->actual_total_tokens);
        $this->assertSame('groq', $ledger->provider);
        $this->assertSame('test_step', $ledger->step);
        $this->assertSame(1, (int) $ledger->attempt_number);
        $this->assertNull($ledger->workflow_run_id);

        $budget = UserBudget::getOrCreateCurrentPeriod($user->id);
        $this->assertSame(15, (int) $budget->consumed_tokens);
        $this->assertSame(0, (int) $budget->reserved_tokens);
    }

    public function test_budget_exhaustion_throws_budget_exceeded_exception(): void
    {
        config(['copilot.llm.max_retries' => 0, 'copilot.llm.retry_initial_ms' => 0]);

        $user = User::factory()->create(['role' => 'officer']);
        $budgetService = app(BudgetService::class);
        $budgetService->getOrCreateCurrentBudget($user->id);

        // Consume the entire budget except 1 token via a prior reservation.
        $budgetService->reserve($user->id, 49999, [
            'provider' => 'groq',
            'model' => 'm',
            'step' => 'test_step',
            'attempt_number' => 1,
        ]);

        $provider = $this->provider('groq', 0, false);
        $manager = new LlmProviderManager([$provider], 'groq', 'gemini', [], [], $budgetService);

        $request = new LlmRequest('m', [new LlmMessage('user', 'a very long message that will definitely need more than one token')], [], null, 0.0, 10, $user->id, null, 'test_step', 1);

        $this->expectException(BudgetExceededException::class);
        $manager->generate($request);
    }

    public function test_retryable_failure_marks_unknown_and_retries(): void
    {
        config(['copilot.llm.max_retries' => 1, 'copilot.llm.retry_initial_ms' => 0]);

        $user = User::factory()->create(['role' => 'officer']);
        $budgetService = app(BudgetService::class);
        $budgetService->getOrCreateCurrentBudget($user->id);

        $provider = $this->provider('groq', 1, true);
        $manager = new LlmProviderManager([$provider], 'groq', 'gemini', [], [], $budgetService);

        $request = new LlmRequest('m', [new LlmMessage('user', 'hello world')], [], null, 0.0, 10, $user->id, null, 'test_step', 1);
        $response = $manager->generate($request);

        $this->assertSame('ok', $response->text);
        $this->assertSame(2, $provider->calls);

        // Two ledgers: one unknown (failed attempt, possibly processed), one completed (success).
        $ledgers = WorkflowTokenUsage::where('user_id', $user->id)->orderBy('id')->get();
        $this->assertCount(2, $ledgers);
        $this->assertSame('unknown', $ledgers->first()->status);
        $this->assertSame('completed', $ledgers->last()->status);
        $this->assertNull($ledgers->first()->workflow_run_id);
        $this->assertNull($ledgers->last()->workflow_run_id);

        $budget = UserBudget::getOrCreateCurrentPeriod($user->id);
        // Unknown reservation counts full estimated tokens as consumed.
        $this->assertSame((int) $ledgers->first()->reserved_tokens + (int) $ledgers->last()->actual_total_tokens, (int) $budget->consumed_tokens);
        $this->assertSame(0, (int) $budget->reserved_tokens);
    }

    public function test_non_retryable_failure_marks_unknown_and_propagates(): void
    {
        config(['copilot.llm.max_retries' => 2, 'copilot.llm.retry_initial_ms' => 0]);

        $user = User::factory()->create(['role' => 'officer']);
        $budgetService = app(BudgetService::class);
        $budgetService->getOrCreateCurrentBudget($user->id);

        $provider = $this->provider('groq', 5, false);
        $manager = new LlmProviderManager([$provider], 'groq', 'gemini', [], [], $budgetService);

        $request = new LlmRequest('m', [new LlmMessage('user', 'hello world')], [], null, 0.0, 10, $user->id, null, 'test_step', 1);

        $this->expectException(LlmProviderException::class);
        $manager->generate($request);

        $ledger = WorkflowTokenUsage::where('user_id', $user->id)->first();
        $this->assertNotNull($ledger);
        $this->assertSame('unknown', $ledger->status);

        $budget = UserBudget::getOrCreateCurrentPeriod($user->id);
        // Unknown consumption counts the full reservation as consumed.
        $this->assertSame((int) $ledger->reserved_tokens, (int) $budget->consumed_tokens);
        $this->assertSame(0, (int) $budget->reserved_tokens);
    }

    public function test_no_budget_service_skips_enforcement(): void
    {
        config(['copilot.llm.max_retries' => 0, 'copilot.llm.retry_initial_ms' => 0]);

        $provider = $this->provider('groq', 0, false);
        $manager = new LlmProviderManager([$provider], 'groq', 'gemini');

        $request = new LlmRequest('m', [new LlmMessage('user', 'hello world')]);
        $response = $manager->generate($request);

        $this->assertSame('ok', $response->text);
    }

    public function test_no_user_id_skips_enforcement(): void
    {
        config(['copilot.llm.max_retries' => 0, 'copilot.llm.retry_initial_ms' => 0]);

        $budgetService = app(BudgetService::class);
        $provider = $this->provider('groq', 0, false);
        $manager = new LlmProviderManager([$provider], 'groq', 'gemini', [], [], $budgetService);

        $request = new LlmRequest('m', [new LlmMessage('user', 'hello world')]);
        $response = $manager->generate($request);

        $this->assertSame('ok', $response->text);
        $this->assertCount(0, WorkflowTokenUsage::all());
    }

    public function test_output_allowance_is_included_in_reservation(): void
    {
        config(['copilot.llm.max_retries' => 0, 'copilot.llm.retry_initial_ms' => 0]);

        $user = User::factory()->create(['role' => 'officer']);
        $budgetService = app(BudgetService::class);
        $budgetService->getOrCreateCurrentBudget($user->id);

        $provider = $this->provider('groq', 0, false);
        $manager = new LlmProviderManager([$provider], 'groq', 'gemini', [], [], $budgetService);

        $request = new LlmRequest(
            'm',
            [new LlmMessage('user', 'hello world')],
            [],
            null,
            0.0,
            800,
            $user->id,
            null,
            'test_step',
            1,
        );

        $manager->generate($request);

        $ledger = WorkflowTokenUsage::where('user_id', $user->id)->first();
        $this->assertNotNull($ledger);

        // "hello world" = 11 chars / 4 = 2.75 -> ceil = 3 input tokens
        // safety margin 20%: 3 * 1.2 = 3.6 -> ceil = 4 input tokens
        // output: 800
        // total: 4 + 800 = 804
        $this->assertSame(804, (int) $ledger->reserved_tokens);
    }

    public function test_larger_maxtokens_results_in_larger_reservation(): void
    {
        config(['copilot.llm.max_retries' => 0, 'copilot.llm.retry_initial_ms' => 0]);

        $user = User::factory()->create(['role' => 'officer']);
        $budgetService = app(BudgetService::class);
        $budgetService->getOrCreateCurrentBudget($user->id);

        $provider = $this->provider('groq', 0, false);
        $manager = new LlmProviderManager([$provider], 'groq', 'gemini', [], [], $budgetService);

        $small = new LlmRequest('m', [new LlmMessage('user', 'hello')], [], null, 0.0, 100, $user->id, null, 'step', 1);
        $large = new LlmRequest('m', [new LlmMessage('user', 'hello')], [], null, 0.0, 2000, $user->id, null, 'step', 1);

        $manager->generate($small);
        $smallLedger = WorkflowTokenUsage::where('user_id', $user->id)->latest('id')->first();
        $smallReserved = (int) $smallLedger->reserved_tokens;

        $manager->generate($large);
        $largeLedger = WorkflowTokenUsage::where('user_id', $user->id)->latest('id')->first();
        $largeReserved = (int) $largeLedger->reserved_tokens;

        $this->assertTrue($largeReserved > $smallReserved);
    }

    public function test_safety_margin_is_applied_to_input_estimation(): void
    {
        config(['copilot.llm.max_retries' => 0, 'copilot.llm.retry_initial_ms' => 0]);
        config(['copilot.budget.token_estimation_safety_margin' => 50]);

        $user = User::factory()->create(['role' => 'officer']);
        $budgetService = app(BudgetService::class);
        $budgetService->getOrCreateCurrentBudget($user->id);

        $provider = $this->provider('groq', 0, false);
        $manager = new LlmProviderManager([$provider], 'groq', 'gemini', [], [], $budgetService);

        $request = new LlmRequest(
            'm',
            [new LlmMessage('user', 'hello world')],
            [],
            null,
            0.0,
            0,
            $user->id,
            null,
            'test_step',
            1,
        );

        $manager->generate($request);

        $ledger = WorkflowTokenUsage::where('user_id', $user->id)->first();
        $this->assertNotNull($ledger);

        // "hello world" = 11 chars / 4 = 2.75 -> ceil = 3 input tokens
        // safety margin 50%: 3 * 1.5 = 4.5 -> ceil = 5
        // output: 0
        // total: 5
        $this->assertSame(5, (int) $ledger->reserved_tokens);
    }

    public function test_tool_definitions_are_counted_in_reservation(): void
    {
        config(['copilot.llm.max_retries' => 0, 'copilot.llm.retry_initial_ms' => 0]);

        $user = User::factory()->create(['role' => 'officer']);
        $budgetService = app(BudgetService::class);
        $budgetService->getOrCreateCurrentBudget($user->id);

        $provider = $this->provider('groq', 0, false);
        $manager = new LlmProviderManager([$provider], 'groq', 'gemini', [], [], $budgetService);

        $tool = ['type' => 'function', 'function' => ['name' => 'search', 'parameters' => []]];
        $request = new LlmRequest(
            'm',
            [new LlmMessage('user', 'hello')],
            [$tool],
            null,
            0.0,
            0,
            $user->id,
            null,
            'test_step',
            1,
        );

        $manager->generate($request);

        $ledger = WorkflowTokenUsage::where('user_id', $user->id)->first();
        $this->assertNotNull($ledger);

        // "hello" = 5 chars / 4 = 1.25 -> ceil = 2 input tokens
        // safety margin 20%: 2 * 1.2 = 2.4 -> ceil = 3
        // tool JSON chars also count
        $this->assertGreaterThan(3, (int) $ledger->reserved_tokens);
    }

    public function test_retryable_failure_marks_unknown_not_release(): void
    {
        config(['copilot.llm.max_retries' => 0, 'copilot.llm.retry_initial_ms' => 0]);

        $user = User::factory()->create(['role' => 'officer']);
        $budgetService = app(BudgetService::class);
        $budgetService->getOrCreateCurrentBudget($user->id);

        // Provider always fails retryable
        $provider = $this->provider('groq', 5, true);
        $manager = new LlmProviderManager([$provider], 'groq', 'gemini', [], [], $budgetService);

        $request = new LlmRequest('m', [new LlmMessage('user', 'hello world')], [], null, 0.0, 10, $user->id, null, 'test_step', 1);

        $this->expectException(LlmProviderException::class);
        $manager->generate($request);

        $ledger = WorkflowTokenUsage::where('user_id', $user->id)->first();
        $this->assertNotNull($ledger);
        // Should be unknown (conservative), not released
        $this->assertSame('unknown', $ledger->status);

        $budget = UserBudget::getOrCreateCurrentPeriod($user->id);
        $this->assertSame((int) $ledger->reserved_tokens, (int) $budget->consumed_tokens);
        $this->assertSame(0, (int) $budget->reserved_tokens);
    }

    public function test_unexpected_exception_does_not_strand_reservation(): void
    {
        config(['copilot.llm.max_retries' => 0, 'copilot.llm.retry_initial_ms' => 0]);

        $user = User::factory()->create(['role' => 'officer']);
        $budgetService = app(BudgetService::class);
        $budgetService->getOrCreateCurrentBudget($user->id);

        // Provider throws a non-LlmProviderException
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
                throw new \RuntimeException('unexpected provider error');
            }

            public function stream(LlmRequest $request, callable $onChunk, ?callable $shouldCancel = null): LlmResponse
            {
                return $this->generate($request);
            }

            public function cancel(string $requestId): void {}
        };

        $manager = new LlmProviderManager([$provider], 'groq', 'gemini', [], [], $budgetService);

        $request = new LlmRequest('m', [new LlmMessage('user', 'hello world')], [], null, 0.0, 10, $user->id, null, 'test_step', 1);

        $this->expectException(\RuntimeException::class);
        $manager->generate($request);

        $ledger = WorkflowTokenUsage::where('user_id', $user->id)->first();
        $this->assertNotNull($ledger);
        // Should be unknown, not stranded in reserved
        $this->assertSame('unknown', $ledger->status);
    }

    public function test_successful_response_without_usage_marks_unknown(): void
    {
        config(['copilot.llm.max_retries' => 0, 'copilot.llm.retry_initial_ms' => 0]);

        $user = User::factory()->create(['role' => 'officer']);
        $budgetService = app(BudgetService::class);
        $budgetService->getOrCreateCurrentBudget($user->id);

        // Provider returns success with null usage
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
                return new LlmResponse('ok', [], 'stop', null, 'groq', 'm', 1);
            }

            public function stream(LlmRequest $request, callable $onChunk, ?callable $shouldCancel = null): LlmResponse
            {
                return $this->generate($request);
            }

            public function cancel(string $requestId): void {}
        };

        $manager = new LlmProviderManager([$provider], 'groq', 'gemini', [], [], $budgetService);

        $request = new LlmRequest('m', [new LlmMessage('user', 'hello world')], [], null, 0.0, 10, $user->id, null, 'test_step', 1);

        $response = $manager->generate($request);
        $this->assertSame('ok', $response->text);

        $ledger = WorkflowTokenUsage::where('user_id', $user->id)->first();
        $this->assertNotNull($ledger);
        // No usage reported -> marked unknown
        $this->assertSame('unknown', $ledger->status);

        $budget = UserBudget::getOrCreateCurrentPeriod($user->id);
        $this->assertSame((int) $ledger->reserved_tokens, (int) $budget->consumed_tokens);
        $this->assertSame(0, (int) $budget->reserved_tokens);
    }

    public function test_successful_response_with_usage_both_null_marks_unknown(): void
    {
        config(['copilot.llm.max_retries' => 0, 'copilot.llm.retry_initial_ms' => 0]);

        $user = User::factory()->create(['role' => 'officer']);
        $budgetService = app(BudgetService::class);
        $budgetService->getOrCreateCurrentBudget($user->id);

        // Provider reports usage but token counts are missing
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
                return new LlmResponse('ok', [], 'stop', new TokenUsage(null, null), 'groq', 'm', 1);
            }

            public function stream(LlmRequest $request, callable $onChunk, ?callable $shouldCancel = null): LlmResponse
            {
                return $this->generate($request);
            }

            public function cancel(string $requestId): void {}
        };

        $manager = new LlmProviderManager([$provider], 'groq', 'gemini', [], [], $budgetService);

        $request = new LlmRequest('m', [new LlmMessage('user', 'hello world')], [], null, 0.0, 10, $user->id, null, 'test_step', 1);

        $response = $manager->generate($request);
        $this->assertSame('ok', $response->text);

        $ledger = WorkflowTokenUsage::where('user_id', $user->id)->first();
        $this->assertNotNull($ledger);
        // Missing token counts -> marked unknown, not completed zero
        $this->assertSame('unknown', $ledger->status);
        $this->assertSame(0, (int) $ledger->actual_total_tokens);

        $budget = UserBudget::getOrCreateCurrentPeriod($user->id);
        $this->assertSame((int) $ledger->reserved_tokens, (int) $budget->consumed_tokens);
        $this->assertSame(0, (int) $budget->reserved_tokens);
    }

    public function test_successful_response_with_input_null_output_valid_marks_unknown(): void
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
                return new LlmResponse('ok', [], 'stop', new TokenUsage(null, 100), 'groq', 'm', 1);
            }

            public function stream(LlmRequest $request, callable $onChunk, ?callable $shouldCancel = null): LlmResponse
            {
                return $this->generate($request);
            }

            public function cancel(string $requestId): void {}
        };

        $manager = new LlmProviderManager([$provider], 'groq', 'gemini', [], [], $budgetService);

        $request = new LlmRequest('m', [new LlmMessage('user', 'hello world')], [], null, 0.0, 10, $user->id, null, 'test_step', 1);

        $manager->generate($request);

        $ledger = WorkflowTokenUsage::where('user_id', $user->id)->first();
        $this->assertNotNull($ledger);
        $this->assertSame('unknown', $ledger->status);

        $budget = UserBudget::getOrCreateCurrentPeriod($user->id);
        $this->assertSame((int) $ledger->reserved_tokens, (int) $budget->consumed_tokens);
        $this->assertSame(0, (int) $budget->reserved_tokens);
    }

    public function test_successful_response_with_input_valid_output_null_marks_unknown(): void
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
                return new LlmResponse('ok', [], 'stop', new TokenUsage(100, null), 'groq', 'm', 1);
            }

            public function stream(LlmRequest $request, callable $onChunk, ?callable $shouldCancel = null): LlmResponse
            {
                return $this->generate($request);
            }

            public function cancel(string $requestId): void {}
        };

        $manager = new LlmProviderManager([$provider], 'groq', 'gemini', [], [], $budgetService);

        $request = new LlmRequest('m', [new LlmMessage('user', 'hello world')], [], null, 0.0, 10, $user->id, null, 'test_step', 1);

        $manager->generate($request);

        $ledger = WorkflowTokenUsage::where('user_id', $user->id)->first();
        $this->assertNotNull($ledger);
        $this->assertSame('unknown', $ledger->status);

        $budget = UserBudget::getOrCreateCurrentPeriod($user->id);
        $this->assertSame((int) $ledger->reserved_tokens, (int) $budget->consumed_tokens);
        $this->assertSame(0, (int) $budget->reserved_tokens);
    }

    public function test_successful_response_with_genuine_zero_tokens_records_completed(): void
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
                return new LlmResponse('ok', [], 'stop', new TokenUsage(0, 0), 'groq', 'm', 1);
            }

            public function stream(LlmRequest $request, callable $onChunk, ?callable $shouldCancel = null): LlmResponse
            {
                return $this->generate($request);
            }

            public function cancel(string $requestId): void {}
        };

        $manager = new LlmProviderManager([$provider], 'groq', 'gemini', [], [], $budgetService);

        $request = new LlmRequest('m', [new LlmMessage('user', 'hello world')], [], null, 0.0, 10, $user->id, null, 'test_step', 1);

        $manager->generate($request);

        $ledger = WorkflowTokenUsage::where('user_id', $user->id)->first();
        $this->assertNotNull($ledger);
        $this->assertSame('completed', $ledger->status);
        $this->assertSame(0, (int) $ledger->actual_total_tokens);

        $budget = UserBudget::getOrCreateCurrentPeriod($user->id);
        $this->assertSame(0, (int) $budget->consumed_tokens);
        $this->assertSame(0, (int) $budget->reserved_tokens);
    }

    public function test_successful_response_with_valid_tokens_records_completed(): void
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
                return new LlmResponse('ok', [], 'stop', new TokenUsage(100, 50), 'groq', 'm', 1);
            }

            public function stream(LlmRequest $request, callable $onChunk, ?callable $shouldCancel = null): LlmResponse
            {
                return $this->generate($request);
            }

            public function cancel(string $requestId): void {}
        };

        $manager = new LlmProviderManager([$provider], 'groq', 'gemini', [], [], $budgetService);

        $request = new LlmRequest('m', [new LlmMessage('user', 'hello world')], [], null, 0.0, 10, $user->id, null, 'test_step', 1);

        $manager->generate($request);

        $ledger = WorkflowTokenUsage::where('user_id', $user->id)->first();
        $this->assertNotNull($ledger);
        $this->assertSame('completed', $ledger->status);
        $this->assertSame(100, (int) $ledger->actual_input_tokens);
        $this->assertSame(50, (int) $ledger->actual_output_tokens);
        $this->assertSame(150, (int) $ledger->actual_total_tokens);

        $budget = UserBudget::getOrCreateCurrentPeriod($user->id);
        $this->assertSame(150, (int) $budget->consumed_tokens);
        $this->assertSame(0, (int) $budget->reserved_tokens);
    }
}
