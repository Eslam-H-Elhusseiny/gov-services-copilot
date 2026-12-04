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

    public function test_needs_information_shows_latest_missing_questions(): void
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
        $run->update(['current_state' => 'NEEDS_INFORMATION', 'draft_response' => null]);

        WorkflowStep::create([
            'workflow_run_id' => $run->id,
            'step_type' => WorkflowStep::TYPE_AGENT,
            'name' => 'eligibility_identifier',
            'input' => [],
            'output' => ['sufficient' => false, 'missing' => ['What is the midwife license number?']],
            'status' => 'completed',
            'created_at' => now()->subMinute(),
        ]);
        WorkflowStep::create([
            'workflow_run_id' => $run->id,
            'step_type' => WorkflowStep::TYPE_AGENT,
            'name' => 'eligibility_identifier',
            'input' => [],
            'output' => ['sufficient' => false, 'missing' => ['Please provide the birth notification.']],
            'status' => 'completed',
            'created_at' => now(),
        ]);

        Livewire::actingAs($user)
            ->test('copilot-chat')
            ->call('selectCase', $caseId)
            ->assertSee('Additional Information Required')
            ->assertSee('Please provide the birth notification.')
            ->assertDontSee('What is the midwife license number?');
    }

    public function test_needs_information_shows_previously_provided_answers(): void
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
        $run->update(['current_state' => 'NEEDS_INFORMATION', 'draft_response' => null]);

        WorkflowStep::create([
            'workflow_run_id' => $run->id,
            'step_type' => WorkflowStep::TYPE_AGENT,
            'name' => 'officer_clarification',
            'input' => [],
            'output' => ['additional_information' => 'First answer text'],
            'status' => 'completed',
            'created_at' => now()->subMinute(),
        ]);
        WorkflowStep::create([
            'workflow_run_id' => $run->id,
            'step_type' => WorkflowStep::TYPE_AGENT,
            'name' => 'officer_clarification',
            'input' => [],
            'output' => ['additional_information' => 'Second answer text'],
            'status' => 'completed',
            'created_at' => now(),
        ]);

        WorkflowStep::create([
            'workflow_run_id' => $run->id,
            'step_type' => WorkflowStep::TYPE_AGENT,
            'name' => 'eligibility_identifier',
            'input' => [],
            'output' => ['sufficient' => false, 'missing' => ['More info needed.']],
            'status' => 'completed',
            'created_at' => now(),
        ]);

        Livewire::actingAs($user)
            ->test('copilot-chat')
            ->call('selectCase', $caseId)
            ->assertSee('Previously provided')
            ->assertSee('Your previous answer was saved.')
            ->assertSee('First answer text')
            ->assertSee('Second answer text');
    }

    public function test_needs_information_hides_previous_answers_when_none(): void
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
        $run->update(['current_state' => 'NEEDS_INFORMATION', 'draft_response' => null]);

        WorkflowStep::create([
            'workflow_run_id' => $run->id,
            'step_type' => WorkflowStep::TYPE_AGENT,
            'name' => 'eligibility_identifier',
            'input' => [],
            'output' => ['sufficient' => false, 'missing' => ['More info needed.']],
            'status' => 'completed',
            'created_at' => now(),
        ]);

        Livewire::actingAs($user)
            ->test('copilot-chat')
            ->call('selectCase', $caseId)
            ->assertDontSee('Previously provided')
            ->assertDontSee('Your previous answer was saved.');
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

    public function test_plain_rag_fallback_ui_shows_sources_not_verdict(): void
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

        WorkflowStep::create([
            'workflow_run_id' => $run->id,
            'step_type' => WorkflowStep::TYPE_TOOL,
            'name' => 'plain_rag_fallback',
            'input' => [],
            'output' => [
                'is_fallback' => true,
                'reason' => 'provider down',
                'citations' => [
                    ['n' => 1, 'filename' => 'GOV-BLD-001A_docx', 'clause' => '2.1'],
                ],
            ],
            'status' => 'completed',
            'created_at' => now(),
        ]);

        Livewire::actingAs($user)
            ->test('copilot-chat')
            ->call('selectCase', $caseId)
            ->assertSee('Workflow did not complete. Showing retrieved regulatory information only.')
            ->assertSee('GOV-BLD-001A_docx')
            ->assertDontSee('Pending Officer Approval');
    }

    public function test_safe_refusal_ui_distinct_from_needs_information(): void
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
        $run->update(['current_state' => 'CANCELLED', 'draft_response' => null]);

        WorkflowStep::create([
            'workflow_run_id' => $run->id,
            'step_type' => WorkflowStep::TYPE_AGENT,
            'name' => 'procedure_resolver',
            'input' => [],
            'output' => [
                'outcome' => 'safe_refusal',
                'reason' => 'Insufficient regulatory evidence.',
                'citations' => [],
            ],
            'status' => 'completed',
            'created_at' => now(),
        ]);

        Livewire::actingAs($user)
            ->test('copilot-chat')
            ->call('selectCase', $caseId)
            ->assertSee('Safe Refusal')
            ->assertSee('Insufficient or conflicting regulatory evidence')
            ->assertDontSee('Additional Information Required')
            ->assertDontSee('Workflow execution failed. Please try again.');
    }

    public function test_technical_failure_ui_no_fallback(): void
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
            ->assertSee('Workflow execution failed. Please try again.')
            ->assertDontSee('Workflow did not complete. Showing retrieved regulatory information only.');
    }

    public function test_run_history_shows_previous_runs_newest_first(): void
    {
        $user = $this->officer();

        $caseId = app(CaseRepository::class)->createConsultation(
            $user->id,
            'Case title',
            'Situation text',
            'reasoning',
            'GSC-CORR-TEST',
        );

        $latest = WorkflowRun::first();
        $latest->update(['current_state' => 'PENDING_APPROVAL', 'draft_response' => 'Latest draft']);

        $older = WorkflowRun::create([
            'run_uuid' => 'older-uuid-1234',
            'case_id' => $caseId,
            'correlation_id' => 'GSC-CORR-TEST',
            'current_state' => 'COMPLETED',
            'draft_response' => 'Older draft',
            'final_response' => 'Older final',
            'created_at' => now()->subDay(),
        ]);
        WorkflowStep::create([
            'workflow_run_id' => $older->id,
            'step_type' => WorkflowStep::TYPE_STATE,
            'name' => 'RECEIVED → ELIGIBILITY_CHECK',
            'input' => [],
            'output' => [],
            'status' => 'completed',
            'created_at' => now()->subDay(),
        ]);

        $html = Livewire::actingAs($user)
            ->test('copilot-chat')
            ->call('selectCase', $caseId)
            ->html();

        $this->assertStringContainsString('Run History', $html);
        $this->assertStringContainsString('older-uu', $html);
        $this->assertStringContainsString('Older final', $html);
    }

    public function test_run_history_excludes_latest_run(): void
    {
        $user = $this->officer();

        $caseId = app(CaseRepository::class)->createConsultation(
            $user->id,
            'Case title',
            'Situation text',
            'reasoning',
            'GSC-CORR-TEST',
        );

        $latest = WorkflowRun::first();
        $latest->update(['current_state' => 'PENDING_APPROVAL', 'draft_response' => 'Latest draft']);

        Livewire::actingAs($user)
            ->test('copilot-chat')
            ->call('selectCase', $caseId)
            ->assertDontSee('Run History');
    }

    public function test_run_history_is_scoped_to_case(): void
    {
        $user = $this->officer();

        $caseA = app(CaseRepository::class)->createConsultation(
            $user->id,
            'Case A',
            'Situation A',
            'reasoning',
            'GSC-CORR-A',
        );
        $latestA = WorkflowRun::first();
        $latestA->update(['current_state' => 'PENDING_APPROVAL', 'draft_response' => 'Latest A']);

        WorkflowRun::create([
            'run_uuid' => 'case-a-old-uuid',
            'case_id' => $caseA,
            'correlation_id' => 'GSC-CORR-A',
            'current_state' => 'COMPLETED',
            'draft_response' => 'Case A old',
            'final_response' => 'Case A old final',
            'created_at' => now()->subDay(),
        ]);

        $caseB = app(CaseRepository::class)->createConsultation(
            $user->id,
            'Case B',
            'Situation B',
            'reasoning',
            'GSC-CORR-B',
        );
        $latestB = WorkflowRun::latest('id')->first();
        $latestB->update(['current_state' => 'PENDING_APPROVAL', 'draft_response' => 'Latest B']);

        WorkflowRun::create([
            'run_uuid' => 'case-b-old-uuid',
            'case_id' => $caseB,
            'correlation_id' => 'GSC-CORR-B',
            'current_state' => 'COMPLETED',
            'draft_response' => 'Case B old',
            'final_response' => 'Case B old final',
            'created_at' => now()->subDay(),
        ]);

        $html = Livewire::actingAs($user)
            ->test('copilot-chat')
            ->call('selectCase', $caseB)
            ->html();

        $this->assertStringContainsString('Run History', $html);
        $this->assertStringContainsString('Case B old final', $html);
        $this->assertStringNotContainsString('Case A old final', $html);
    }

    public function test_run_history_has_no_mutation_actions(): void
    {
        $user = $this->officer();

        $caseId = app(CaseRepository::class)->createConsultation(
            $user->id,
            'Case title',
            'Situation text',
            'reasoning',
            'GSC-CORR-TEST',
        );

        $latest = WorkflowRun::first();
        $latest->update(['current_state' => 'PENDING_APPROVAL', 'draft_response' => 'Latest draft']);

        WorkflowRun::create([
            'run_uuid' => 'old-uuid-9999',
            'case_id' => $caseId,
            'correlation_id' => 'GSC-CORR-TEST',
            'current_state' => 'COMPLETED',
            'draft_response' => 'Old draft',
            'final_response' => 'Old final',
            'created_at' => now()->subDay(),
        ]);

        $html = Livewire::actingAs($user)
            ->test('copilot-chat')
            ->call('selectCase', $caseId)
            ->html();

        $this->assertStringContainsString('Run History', $html);

        $runHistoryStart = strpos($html, 'Run History');
        $this->assertNotFalse($runHistoryStart);
        $runHistory = substr($html, $runHistoryStart);

        $this->assertStringNotContainsString('wire:click="approveResponse', $runHistory);
        $this->assertStringNotContainsString('wire:click="resumeClarification', $runHistory);
    }
}
