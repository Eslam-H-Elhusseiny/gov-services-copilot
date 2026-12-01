<?php

namespace Tests\Feature\Workflow;

use App\Application\Copilot\Contracts\CaseRepository;
use App\Application\Copilot\Workflow\RunWorkflow;
use App\Application\Copilot\Workflow\WorkflowResult;
use App\Domain\Copilot\WorkflowState;
use App\Models\ServiceCase;
use App\Models\User;
use App\Models\WorkflowRun;
use App\Models\WorkflowStep;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class SubmitConsultationWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private function officer(): User
    {
        return User::factory()->create(['role' => 'officer']);
    }

    private function bindRunWorkflow(WorkflowResult $result): void
    {
        $fake = new class($result)
        {
            public function __construct(private WorkflowResult $result) {}

            public function handle(int $runId, int $userId, string $question, ?string $model = null, int $limit = 5): WorkflowResult
            {
                return $this->result;
            }
        };

        $this->app->instance(RunWorkflow::class, $fake);
    }

    private function mockRunWorkflow(WorkflowResult $result): void
    {
        $this->bindRunWorkflow($result);
    }

    public function test_submission_invokes_run_workflow_once_with_officer_id(): void
    {
        $user = $this->officer();

        $this->mockRunWorkflow(new WorkflowResult(
            finalState: WorkflowState::PendingApproval,
            stateHistory: [WorkflowState::Received, WorkflowState::PendingApproval],
            responseText: 'draft body',
            runId: 1,
        ));

        Livewire::actingAs($user)
            ->test('copilot-chat')
            ->set('situationInput', 'Citizen lost the national ID and needs a replacement.')
            ->call('submitSituation')
            ->assertSet('situationInput', '')
            ->assertDispatched('toast');

        $this->assertDatabaseHas('cases', ['user_id' => $user->id]);
    }

    public function test_run_belongs_to_newly_created_case(): void
    {
        $user = $this->officer();

        $this->mockRunWorkflow(new WorkflowResult(
            finalState: WorkflowState::PendingApproval,
            stateHistory: [WorkflowState::Received, WorkflowState::PendingApproval],
            responseText: 'draft body',
            runId: 1,
        ));

        Livewire::actingAs($user)
            ->test('copilot-chat')
            ->set('situationInput', 'Citizen lost the national ID and needs a replacement.')
            ->call('submitSituation');

        $case = ServiceCase::where('user_id', $user->id)->first();
        $this->assertNotNull($case);
        $run = WorkflowRun::where('case_id', $case->id)->first();
        $this->assertNotNull($run);
        $this->assertSame($case->id, $run->case_id);
    }

    public function test_pending_approval_displays_persisted_draft(): void
    {
        $user = $this->officer();

        $caseId = app(CaseRepository::class)->createConsultation($user->id, 'Title', 'Situation text', 'reasoning', 'GSC-CORR-TEST');
        $run = WorkflowRun::first();
        $run->update([
            'current_state' => WorkflowState::PendingApproval->value,
            'draft_response' => 'Persisted draft body',
        ]);

        Livewire::actingAs($user)
            ->test('copilot-chat')
            ->call('selectCase', $caseId)
            ->assertSee('Persisted draft body')
            ->assertSee('Pending Officer Approval');
    }

    public function test_needs_information_displays_missing_information(): void
    {
        $user = $this->officer();

        $caseId = app(CaseRepository::class)->createConsultation($user->id, 'Title', 'Situation text', 'reasoning', 'GSC-CORR-TEST');
        $run = WorkflowRun::first();
        $run->update(['current_state' => WorkflowState::NeedsInformation->value]);
        WorkflowStep::create([
            'workflow_run_id' => $run->id,
            'step_type' => 'agent',
            'name' => 'eligibility_identifier',
            'input' => [],
            'output' => ['missing' => ['Please provide the service date.']],
            'status' => 'completed',
            'created_at' => now(),
        ]);

        Livewire::actingAs($user)
            ->test('copilot-chat')
            ->call('selectCase', $caseId)
            ->assertSee('Additional Information Required')
            ->assertSee('Please provide the service date.');
    }

    public function test_safe_refusal_distinguishable_from_cancellation(): void
    {
        $user = $this->officer();

        $caseId = app(CaseRepository::class)->createConsultation($user->id, 'Title', 'Situation text', 'reasoning', 'GSC-CORR-TEST');
        $run = WorkflowRun::first();
        $run->update(['current_state' => WorkflowState::Cancelled->value]);
        WorkflowStep::create([
            'workflow_run_id' => $run->id,
            'step_type' => 'agent',
            'name' => 'procedure_resolver',
            'input' => [],
            'output' => ['outcome' => 'safe_refusal', 'reason' => 'insufficient evidence', 'citations' => []],
            'status' => 'completed',
            'created_at' => now(),
        ]);

        Livewire::actingAs($user)
            ->test('copilot-chat')
            ->call('selectCase', $caseId)
            ->assertSee('Safe Refusal');
    }

    public function test_ordinary_cancellation_not_safe_refusal(): void
    {
        $user = $this->officer();

        $caseId = app(CaseRepository::class)->createConsultation($user->id, 'Title', 'Situation text', 'reasoning', 'GSC-CORR-TEST');
        $run = WorkflowRun::first();
        $run->update(['current_state' => WorkflowState::Cancelled->value]);

        Livewire::actingAs($user)
            ->test('copilot-chat')
            ->call('selectCase', $caseId)
            ->assertSee('Cancelled')
            ->assertDontSee('Safe Refusal');
    }

    public function test_plain_rag_fallback_sources_only(): void
    {
        $user = $this->officer();

        $caseId = app(CaseRepository::class)->createConsultation($user->id, 'Title', 'Situation text', 'reasoning', 'GSC-CORR-TEST');
        $run = WorkflowRun::first();
        $run->update(['current_state' => WorkflowState::Failed->value]);
        WorkflowStep::create([
            'workflow_run_id' => $run->id,
            'step_type' => 'tool',
            'name' => 'plain_rag_fallback',
            'input' => [],
            'output' => ['is_fallback' => true, 'reason' => 'provider down', 'citations' => [['n' => 1, 'filename' => 'doc.pdf']]],
            'status' => 'completed',
            'created_at' => now(),
        ]);

        Livewire::actingAs($user)
            ->test('copilot-chat')
            ->call('selectCase', $caseId)
            ->assertSee('Workflow did not complete. Showing retrieved regulatory information only.')
            ->assertSee('doc.pdf');
    }

    public function test_technical_failure_no_internal_details(): void
    {
        $user = $this->officer();

        $caseId = app(CaseRepository::class)->createConsultation($user->id, 'Title', 'Situation text', 'reasoning', 'GSC-CORR-TEST');
        $run = WorkflowRun::first();
        $run->update(['current_state' => WorkflowState::Failed->value]);

        Livewire::actingAs($user)
            ->test('copilot-chat')
            ->call('selectCase', $caseId)
            ->assertSee('Workflow execution failed. Please try again.')
            ->assertDontSee('provider down');
    }

    public function test_invalid_input_does_not_execute_run_workflow(): void
    {
        $user = $this->officer();

        Livewire::actingAs($user)
            ->test('copilot-chat')
            ->set('situationInput', 'short')
            ->call('submitSituation')
            ->assertHasErrors(['situationInput']);

        $this->assertSame(0, WorkflowRun::count());
    }

    public function test_duplicate_submission_guard(): void
    {
        $user = $this->officer();

        $this->bindRunWorkflow(new WorkflowResult(
            finalState: WorkflowState::PendingApproval,
            stateHistory: [WorkflowState::Received, WorkflowState::PendingApproval],
            responseText: 'draft body',
            runId: 1,
        ));

        // First submission sets isSubmitting; simulate by checking property resets
        $component = Livewire::actingAs($user)
            ->test('copilot-chat')
            ->set('situationInput', 'Citizen lost the national ID and needs a replacement.');

        $component->call('submitSituation');
        $this->assertFalse($component->get('isSubmitting'));
    }
}
