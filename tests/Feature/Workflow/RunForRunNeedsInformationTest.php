<?php

namespace Tests\Feature\Workflow;

use App\Application\Copilot\Contracts\CaseRepository;
use App\Application\Copilot\Workflow\WorkflowOrchestrator;
use App\Domain\Copilot\WorkflowState;
use App\Models\User;
use App\Models\WorkflowRun;
use App\Models\WorkflowStep;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

class RunForRunNeedsInformationTest extends TestCase
{
    use RefreshDatabase;

    private function officer(): User
    {
        return User::factory()->create(['role' => 'officer']);
    }

    public function test_run_for_run_persists_and_displays_missing_questions(): void
    {
        $user = $this->officer();

        $caseId = app(CaseRepository::class)->createConsultation(
            $user->id,
            'Title',
            'Home death without a recent physician and no coroner referral or conclusion.',
            'reasoning',
            'GSC-CORR-TEST',
        );

        $run = WorkflowRun::first();
        $run->update([
            'current_state' => WorkflowState::Received->value,
            'cancellation_requested_at' => null,
        ]);

        Http::fake([
            '*/chat/completions' => Http::response([
                'choices' => [[
                    'message' => [
                        'content' => '{"sufficient":false,"missing":["Has a coroner referral been initiated?","Is a coroner\'s conclusion available?"]}',
                    ],
                ]],
                'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 20],
            ]),
        ]);

        $result = app(WorkflowOrchestrator::class)->runForRun(
            $run,
            $user->id,
            'Home death without a recent physician and no coroner referral or conclusion.',
        );

        $this->assertSame(WorkflowState::NeedsInformation, $result->finalState);
        $this->assertNotEmpty($result->missingInformation);

        $step = WorkflowStep::where('workflow_run_id', $run->id)
            ->where('name', 'eligibility_identifier')
            ->first();

        $this->assertNotNull($step);
        $this->assertContains('Has a coroner referral been initiated?', $step->output['missing']);

        Livewire::actingAs($user)
            ->test('copilot-chat')
            ->call('selectCase', $caseId)
            ->assertSee('Additional Information Required')
            ->assertSee('Has a coroner referral been initiated?');
    }

    public function test_run_for_run_uses_fallback_when_missing_is_empty(): void
    {
        $user = $this->officer();

        $caseId = app(CaseRepository::class)->createConsultation(
            $user->id,
            'Title',
            'Citizen situation with insufficient details.',
            'reasoning',
            'GSC-CORR-TEST',
        );

        $run = WorkflowRun::first();
        $run->update([
            'current_state' => WorkflowState::Received->value,
            'cancellation_requested_at' => null,
        ]);

        Http::fake([
            '*/chat/completions' => Http::response([
                'choices' => [[
                    'message' => [
                        'content' => '{"sufficient":false,"missing":[]}',
                    ],
                ]],
                'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 20],
            ]),
        ]);

        $result = app(WorkflowOrchestrator::class)->runForRun(
            $run,
            $user->id,
            'Citizen situation with insufficient details.',
        );

        $this->assertSame(WorkflowState::NeedsInformation, $result->finalState);
        $this->assertNotEmpty($result->missingInformation);

        $step = WorkflowStep::where('workflow_run_id', $run->id)
            ->where('name', 'eligibility_identifier')
            ->first();

        $this->assertNotNull($step);
        $this->assertNotEmpty($step->output['missing']);
    }

    public function test_submit_situation_then_finish_streaming_shows_questions(): void
    {
        $user = $this->officer();

        Http::fake([
            '*/chat/completions' => Http::response([
                'choices' => [[
                    'message' => [
                        'content' => '{"sufficient":false,"missing":["Has a coroner referral been initiated?","Is a coroner\'s conclusion available?"]}',
                    ],
                ]],
                'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 20],
            ]),
        ]);

        Livewire::actingAs($user)
            ->test('copilot-chat')
            ->set('situationInput', 'Home death without a recent physician and no coroner referral or conclusion.')
            ->call('submitSituation')
            ->call('finishStreaming')
            ->assertSee('Additional Information Required')
            ->assertSee('Has a coroner referral been initiated?');
    }
}
