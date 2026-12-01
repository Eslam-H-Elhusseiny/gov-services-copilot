<?php

namespace Tests\Feature\Workflow;

use App\Application\Copilot\Contracts\CaseRepository;
use App\Models\Approval;
use App\Models\User;
use App\Models\WorkflowRun;
use App\Models\WorkflowStep;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class RunTraceViewTest extends TestCase
{
    use RefreshDatabase;

    private function officer(): User
    {
        return User::factory()->create(['role' => 'officer']);
    }

    public function test_trace_renders_step_names_types_and_statuses(): void
    {
        $user = $this->officer();

        $caseId = app(CaseRepository::class)->createConsultation(
            $user->id,
            'Case title',
            'Situation text',
            'reasoning',
            'GSC-CORR-TEST',
        );

        $run = WorkflowRun::first();
        $run->update(['current_state' => 'PENDING_APPROVAL', 'draft_response' => 'Draft body']);

        WorkflowStep::create([
            'workflow_run_id' => $run->id,
            'step_type' => WorkflowStep::TYPE_STATE,
            'name' => 'RECEIVED → ELIGIBILITY_CHECK',
            'input' => [],
            'output' => [],
            'status' => 'completed',
            'created_at' => now()->subSeconds(3),
        ]);
        WorkflowStep::create([
            'workflow_run_id' => $run->id,
            'step_type' => WorkflowStep::TYPE_AGENT,
            'name' => 'eligibility_identifier',
            'input' => [],
            'output' => ['sufficient' => true, 'missing' => []],
            'status' => 'completed',
            'created_at' => now()->subSeconds(2),
        ]);
        WorkflowStep::create([
            'workflow_run_id' => $run->id,
            'step_type' => WorkflowStep::TYPE_TOOL,
            'name' => 'search_regulations',
            'input' => [],
            'output' => ['outcome' => 'ok'],
            'status' => 'completed',
            'created_at' => now()->subSeconds(1),
        ]);

        Livewire::actingAs($user)
            ->test('copilot-chat')
            ->call('selectCase', $caseId)
            ->assertSee('Execution Trace')
            ->assertSee('RECEIVED → ELIGIBILITY_CHECK')
            ->assertSee('eligibility_identifier')
            ->assertSee('search_regulations')
            ->assertSee('state')
            ->assertSee('agent')
            ->assertSee('tool');
    }

    public function test_trace_renders_steps_in_chronological_order(): void
    {
        $user = $this->officer();

        $caseId = app(CaseRepository::class)->createConsultation(
            $user->id,
            'Case title',
            'Situation text',
            'reasoning',
            'GSC-CORR-TEST',
        );

        $run = WorkflowRun::first();
        $run->update(['current_state' => 'PENDING_APPROVAL', 'draft_response' => 'Draft body']);

        WorkflowStep::create([
            'workflow_run_id' => $run->id,
            'step_type' => WorkflowStep::TYPE_STATE,
            'name' => 'FIRST_STEP',
            'input' => [],
            'output' => [],
            'status' => 'completed',
            'created_at' => now()->subSeconds(5),
        ]);
        WorkflowStep::create([
            'workflow_run_id' => $run->id,
            'step_type' => WorkflowStep::TYPE_STATE,
            'name' => 'SECOND_STEP',
            'input' => [],
            'output' => [],
            'status' => 'completed',
            'created_at' => now()->subSeconds(1),
        ]);

        $response = Livewire::actingAs($user)
            ->test('copilot-chat')
            ->call('selectCase', $caseId);

        $content = $response->html();
        $this->assertLessThan(strpos($content, 'SECOND_STEP'), strpos($content, 'FIRST_STEP'));
    }

    public function test_trace_does_not_expose_another_officers_run(): void
    {
        $owner = $this->officer();
        $intruder = $this->officer();

        $caseId = app(CaseRepository::class)->createConsultation(
            $owner->id,
            'Owner case',
            'Situation text',
            'reasoning',
            'GSC-CORR-TEST',
        );

        $run = WorkflowRun::first();
        $run->update(['current_state' => 'PENDING_APPROVAL', 'draft_response' => 'Secret draft']);

        WorkflowStep::create([
            'workflow_run_id' => $run->id,
            'step_type' => WorkflowStep::TYPE_STATE,
            'name' => 'OWNER_ONLY_STEP',
            'input' => [],
            'output' => [],
            'status' => 'completed',
            'created_at' => now(),
        ]);

        Livewire::actingAs($intruder)
            ->test('copilot-chat')
            ->assertDontSee('OWNER_ONLY_STEP')
            ->assertDontSee('Secret draft');
    }

    public function test_trace_renders_without_steps(): void
    {
        $user = $this->officer();

        $caseId = app(CaseRepository::class)->createConsultation(
            $user->id,
            'Case title',
            'Situation text',
            'reasoning',
            'GSC-CORR-TEST',
        );

        $run = WorkflowRun::first();
        $run->update(['current_state' => 'PENDING_APPROVAL', 'draft_response' => 'Draft body']);

        Livewire::actingAs($user)
            ->test('copilot-chat')
            ->call('selectCase', $caseId)
            ->assertSee('Execution Trace')
            ->assertSee('No execution steps recorded.');
    }

    public function test_trace_displays_persisted_state(): void
    {
        $user = $this->officer();

        $caseId = app(CaseRepository::class)->createConsultation(
            $user->id,
            'Case title',
            'Situation text',
            'reasoning',
            'GSC-CORR-TEST',
        );

        $run = WorkflowRun::first();
        $run->update(['current_state' => 'FAILED', 'draft_response' => null]);

        Livewire::actingAs($user)
            ->test('copilot-chat')
            ->call('selectCase', $caseId)
            ->assertSee('FAILED');
    }

    public function test_trace_displays_approval_info_when_available(): void
    {
        $user = $this->officer();

        $caseId = app(CaseRepository::class)->createConsultation(
            $user->id,
            'Case title',
            'Situation text',
            'reasoning',
            'GSC-CORR-TEST',
        );

        $run = WorkflowRun::first();
        $run->update(['current_state' => 'COMPLETED', 'draft_response' => 'Draft body', 'final_response' => 'Final body']);

        Approval::create([
            'workflow_run_id' => $run->id,
            'officer_id' => $user->id,
            'decision' => 'approve',
            'approved_content' => 'Final body',
            'created_at' => now(),
        ]);

        Livewire::actingAs($user)
            ->test('copilot-chat')
            ->call('selectCase', $caseId)
            ->assertSee('Officer Approval')
            ->assertSee('approve')
            ->assertSee($user->name)
            ->assertSee('Official Response Submitted');
    }

    public function test_trace_renders_without_approval(): void
    {
        $user = $this->officer();

        $caseId = app(CaseRepository::class)->createConsultation(
            $user->id,
            'Case title',
            'Situation text',
            'reasoning',
            'GSC-CORR-TEST',
        );

        $run = WorkflowRun::first();
        $run->update(['current_state' => 'PENDING_APPROVAL', 'draft_response' => 'Draft body']);

        Livewire::actingAs($user)
            ->test('copilot-chat')
            ->call('selectCase', $caseId)
            ->assertSee('Execution Trace')
            ->assertDontSee('Decision:');
    }
}
