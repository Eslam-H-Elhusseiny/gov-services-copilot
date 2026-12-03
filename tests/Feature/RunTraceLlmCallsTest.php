<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Copilot\Contracts\CaseRepository;
use App\Domain\Copilot\WorkflowState;
use App\Models\LlmCall;
use App\Models\ModelPricing;
use App\Models\User;
use App\Models\WorkflowRun;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RunTraceLlmCallsTest extends TestCase
{
    use RefreshDatabase;

    private function runFor(User $user, string $correlation = 'GSC-CORR-TRACE'): WorkflowRun
    {
        app(CaseRepository::class)->createConsultation($user->id, 'Title', 'Situation', 'reasoning', $correlation);

        $run = WorkflowRun::first();
        $run->update(['current_state' => WorkflowState::PendingApproval->value, 'draft_response' => 'Draft']);

        return $run;
    }

    private function pricing(): void
    {
        ModelPricing::create([
            'provider' => 'groq', 'model' => 'openai/gpt-oss-120b',
            'input_price_per_1k' => 0.00015, 'output_price_per_1k' => 0.0006,
            'currency' => 'USD', 'effective_from' => '2020-01-01', 'created_at' => now(),
        ]);
    }

    public function test_owner_sees_llm_calls_and_correlation_in_trace(): void
    {
        $this->pricing();
        $officer = User::factory()->create(['role' => 'officer']);
        $run = $this->runFor($officer);

        LlmCall::create([
            'workflow_run_id' => $run->id, 'user_id' => $officer->id, 'agent' => 'response_drafter',
            'provider' => 'groq', 'model' => 'openai/gpt-oss-120b',
            'input_tokens' => 1000, 'output_tokens' => 1000,
            'input_price_per_1k' => 0.00015, 'output_price_per_1k' => 0.0006,
            'currency' => 'USD', 'model_pricing_id' => ModelPricing::first()->id,
            'cost' => 0.00075, 'duration_ms' => 5, 'status' => 'success', 'created_at' => now(),
        ]);

        $response = $this->actingAs($officer)->get('/');
        $response->assertOk();
        $response->assertSee('GSC-CORR-TRACE', false);
        $response->assertSee('LLM Calls', false);
        $response->assertSee('response_drafter', false);
        $response->assertSee('Total LLM cost:', false);
    }

    public function test_missing_cost_shows_na_not_zero(): void
    {
        $this->pricing();
        $officer = User::factory()->create(['role' => 'officer']);
        $run = $this->runFor($officer);

        LlmCall::create([
            'workflow_run_id' => $run->id, 'user_id' => $officer->id, 'agent' => 'response_drafter',
            'provider' => 'groq', 'model' => 'openai/gpt-oss-120b',
            'input_tokens' => null, 'output_tokens' => null,
            'input_price_per_1k' => 0.00015, 'output_price_per_1k' => 0.0006,
            'currency' => 'USD', 'model_pricing_id' => ModelPricing::first()->id,
            'cost' => null, 'duration_ms' => 5, 'status' => 'success', 'created_at' => now(),
        ]);

        $response = $this->actingAs($officer)->get('/');
        $response->assertOk();
        $response->assertSee('cost N/A', false);
        $response->assertSee('Total LLM cost unavailable', false);
        $response->assertDontSee('Total LLM cost: 0.000000', false);
    }

    public function test_other_officer_cannot_see_run_llm_calls(): void
    {
        $this->pricing();
        $owner = User::factory()->create(['role' => 'officer']);
        $intruder = User::factory()->create(['role' => 'officer']);
        $run = $this->runFor($owner, 'GSC-CORR-SECRET');

        LlmCall::create([
            'workflow_run_id' => $run->id, 'user_id' => $owner->id, 'agent' => 'response_drafter',
            'provider' => 'groq', 'model' => 'openai/gpt-oss-120b',
            'input_tokens' => 1000, 'output_tokens' => 1000,
            'input_price_per_1k' => 0.00015, 'output_price_per_1k' => 0.0006,
            'currency' => 'USD', 'model_pricing_id' => ModelPricing::first()->id,
            'cost' => 0.00075, 'duration_ms' => 5, 'status' => 'success', 'created_at' => now(),
        ]);

        $response = $this->actingAs($intruder)->get('/');
        $response->assertOk();
        $response->assertDontSee('GSC-CORR-SECRET', false);
        $response->assertDontSee('response_drafter', false);
    }
}
