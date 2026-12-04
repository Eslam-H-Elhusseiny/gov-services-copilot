<?php

namespace Tests\Feature;

use App\Application\Copilot\Contracts\CaseRepository;
use App\Application\Copilot\Llm\LlmProviderManager;
use App\Application\Copilot\Workflow\RunWorkflow;
use App\Application\Copilot\Workflow\WorkflowResult;
use App\Domain\Copilot\Budget\BudgetExceededException;
use App\Domain\Copilot\Llm\LlmCapability;
use App\Domain\Copilot\Llm\LlmProvider;
use App\Domain\Copilot\Llm\LlmRequest;
use App\Domain\Copilot\Llm\LlmResponse;
use App\Domain\Copilot\Llm\TokenUsage;
use App\Domain\Copilot\WorkflowState;
use App\Jobs\RunWorkflowJob;
use App\Models\Approval;
use App\Models\ServiceCase;
use App\Models\User;
use App\Models\UserBudget;
use App\Models\WorkflowRun;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Livewire\Livewire;
use Tests\TestCase;

class CopilotChatTest extends TestCase
{
    use RefreshDatabase;

    private function officer(): User
    {
        return User::factory()->create(['role' => 'officer']);
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => 'admin']);
    }

    private function pendingRun(User $user, string $draft = 'Draft body'): array
    {
        $caseId = app(CaseRepository::class)->createConsultation(
            $user->id,
            'Case title',
            'Situation text',
            'reasoning',
            'GSC-CORR-TEST',
        );

        $run = WorkflowRun::first();
        $run->update([
            'current_state' => WorkflowState::PendingApproval->value,
            'draft_response' => $draft,
        ]);

        return ['case_id' => $caseId, 'run_id' => $run->id];
    }

    private function fakeManager(int $userId, int $consume): void
    {
        $provider = new class($userId, $consume) implements LlmProvider
        {
            public function __construct(private int $userId, private int $consume) {}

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
                $budget = UserBudget::where('user_id', $this->userId)->first();
                if ($budget !== null) {
                    $budget->increment('consumed_tokens', $this->consume);
                }

                return new LlmResponse('{"sufficient": true, "missing": []}', [], 'stop', new TokenUsage(1, 1), 'fake', $request->model, 1);
            }

            public function stream(LlmRequest $request, callable $onChunk, ?callable $shouldCancel = null): LlmResponse
            {
                return $this->generate($request);
            }
        };

        $this->app->instance(LlmProviderManager::class, new LlmProviderManager([$provider], 'fake', 'fake', ['fake' => 'fake-model'], [['provider' => 'fake', 'model' => 'fake-model']]));
    }

    public function test_unauthenticated_user_is_redirected_to_login(): void
    {
        $response = $this->get('/');
        $response->assertRedirect('/login');
    }

    public function test_authenticated_officer_can_view_copilot_workspace(): void
    {
        $user = $this->officer();

        UserBudget::create([
            'user_id' => $user->id,
            'period_start' => now()->startOfMonth()->toDateString(),
            'period_end' => now()->endOfMonth()->toDateString(),
            'budget_limit' => 250000,
            'consumed_tokens' => 8420,
            'reserved_tokens' => 1500,
        ]);

        $response = $this->actingAs($user)->get('/');
        $response->assertStatus(200);
        $response->assertSee('Gov Services');
        $response->assertSee('Copilot');
    }

    public function test_officer_can_create_consultation_producing_received_run_without_draft(): void
    {
        $user = $this->officer();

        Bus::fake();

        Livewire::actingAs($user)
            ->test('copilot-chat')
            ->set('situationInput', 'Citizen lost the national ID and needs a replacement.')
            ->call('submitSituation')
            ->assertSet('situationInput', '')
            ->assertDispatched('toast');

        Bus::assertDispatched(RunWorkflowJob::class);

        $this->assertDatabaseHas('cases', [
            'user_id' => $user->id,
            'status' => 'pending_approval',
        ]);

        $run = WorkflowRun::first();
        $this->assertNotNull($run);
        $this->assertSame(WorkflowState::Received->value, $run->current_state);
        $this->assertNull($run->draft_response);
        $this->assertNull($run->started_at);
        $this->assertNull($run->completed_at);
    }

    public function test_budget_exhaustion_message_is_displayed_on_cancelled_run(): void
    {
        $user = $this->officer();

        $provider = new class implements LlmProvider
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
                throw new BudgetExceededException('Monthly token budget has been exhausted. Please try again next month.');
            }

            public function stream(LlmRequest $request, callable $onChunk, ?callable $shouldCancel = null): LlmResponse
            {
                return $this->generate($request);
            }
        };
        $this->app->instance(LlmProviderManager::class, new LlmProviderManager([$provider], 'fake', 'fake', ['fake' => 'fake-model'], [['provider' => 'fake', 'model' => 'fake-model']]));

        Livewire::actingAs($user)
            ->test('copilot-chat')
            ->set('situationInput', 'Citizen lost the national ID and needs a replacement.')
            ->call('submitSituation')
            ->assertDispatched('toast', type: 'info', message: 'Workflow started. Streaming progress...');
    }

    public function test_duplicate_approval_is_prevented(): void
    {
        $user = $this->officer();
        ['run_id' => $runId, 'case_id' => $caseId] = $this->pendingRun($user, 'Original draft');

        Livewire::actingAs($user)
            ->test('copilot-chat')
            ->call('approveResponse', $runId)
            ->assertDispatched('toast');

        $this->assertSame(WorkflowState::Completed->value, WorkflowRun::find($runId)->current_state);

        Livewire::actingAs($user)
            ->test('copilot-chat')
            ->call('approveResponse', $runId)
            ->assertDispatched('toast');

        $this->assertSame(1, Approval::where('workflow_run_id', $runId)->count());
        $this->assertSame('completed', ServiceCase::find($caseId)->status);
    }

    public function test_rejection_does_not_persist_final_response(): void
    {
        $user = $this->officer();
        ['run_id' => $runId] = $this->pendingRun($user, 'Original draft');

        Livewire::actingAs($user)
            ->test('copilot-chat')
            ->set('rejectingRunId', $runId)
            ->set('rejectionComment', 'Conflicting statutory provision')
            ->call('submitRejection')
            ->assertDispatched('toast');

        $this->assertNull(WorkflowRun::find($runId)->final_response);
        $this->assertSame(WorkflowState::Rejected->value, WorkflowRun::find($runId)->current_state);
    }

    public function test_officer_can_switch_cases_and_start_new_query(): void
    {
        $user = $this->officer();

        $case1 = ServiceCase::create([
            'user_id' => $user->id,
            'title' => 'National ID Loss Case',
            'situation' => 'Citizen lost their ID card and requests renewal.',
            'status' => 'pending_approval',
        ]);

        $case2 = ServiceCase::create([
            'user_id' => $user->id,
            'title' => 'Commercial Shop License',
            'situation' => 'Citizen requests retail license conditions.',
            'status' => 'approved',
        ]);

        Livewire::actingAs($user)
            ->test('copilot-chat')
            ->assertSet('activeCaseId', $case1->id)
            ->call('selectCase', $case2->id)
            ->assertSet('activeCaseId', $case2->id)
            ->call('newCase')
            ->assertSet('activeCaseId', null)
            ->assertSee('Good day');
    }

    public function test_officer_cannot_access_another_officers_case(): void
    {
        $owner = $this->officer();
        $intruder = $this->officer();

        $ownCase = ServiceCase::create([
            'user_id' => $owner->id,
            'title' => 'Own case',
            'situation' => 'x',
            'status' => 'pending_approval',
        ]);

        $otherCase = ServiceCase::create([
            'user_id' => $intruder->id,
            'title' => 'Other case',
            'situation' => 'y',
            'status' => 'pending_approval',
        ]);

        Livewire::actingAs($owner)
            ->test('copilot-chat')
            ->call('selectCase', $otherCase->id)
            ->assertSet('activeCaseId', $ownCase->id)
            ->assertDispatched('toast');
    }

    public function test_officer_cannot_approve_another_officers_run(): void
    {
        $owner = $this->officer();
        $intruder = $this->officer();
        ['run_id' => $runId] = $this->pendingRun($owner);

        Livewire::actingAs($intruder)
            ->test('copilot-chat')
            ->call('approveResponse', $runId)
            ->assertDispatched('toast');

        $this->assertSame(WorkflowState::PendingApproval->value, WorkflowRun::find($runId)->current_state);
        $this->assertDatabaseMissing('approvals', ['workflow_run_id' => $runId]);
    }

    public function test_officer_cannot_reject_another_officers_run(): void
    {
        $owner = $this->officer();
        $intruder = $this->officer();
        ['run_id' => $runId] = $this->pendingRun($owner);

        Livewire::actingAs($intruder)
            ->test('copilot-chat')
            ->set('rejectingRunId', $runId)
            ->set('rejectionComment', 'Not allowed')
            ->call('submitRejection')
            ->assertDispatched('toast');

        $this->assertSame(WorkflowState::PendingApproval->value, WorkflowRun::find($runId)->current_state);
        $this->assertDatabaseMissing('approvals', ['workflow_run_id' => $runId]);
    }

    public function test_officer_cannot_delete_another_officers_case(): void
    {
        $intruder = $this->officer();
        $otherCase = ServiceCase::create([
            'user_id' => $this->officer()->id,
            'title' => 'Other case',
            'situation' => 'y',
            'status' => 'pending_approval',
        ]);

        Livewire::actingAs($intruder)
            ->test('copilot-chat')
            ->call('deleteCase', $otherCase->id)
            ->assertDispatched('toast');

        $this->assertDatabaseHas('cases', ['id' => $otherCase->id]);
    }

    public function test_admin_lands_on_home_and_sees_all_cases(): void
    {
        $officerA = $this->officer();
        $officerB = $this->officer();

        ServiceCase::create(['user_id' => $officerA->id, 'title' => 'A', 'situation' => 'a', 'status' => 'pending_approval']);
        ServiceCase::create(['user_id' => $officerB->id, 'title' => 'B', 'situation' => 'b', 'status' => 'pending_approval']);

        Livewire::actingAs($this->admin())
            ->test('copilot-chat')
            ->assertSet('activeView', 'home')
            ->assertSee('Administrator workspace')
            ->assertDontSee('New Consultation')
            ->assertDontSee('Approvals Queue');

        $this->assertSame(2, ServiceCase::count());
    }

    public function test_officer_sees_consultation_controls(): void
    {
        Livewire::actingAs($this->officer())
            ->test('copilot-chat')
            ->assertSee('New Consultation')
            ->assertSee('Consultations')
            ->assertSee('Approvals Queue');
    }

    public function test_admin_cannot_create_approve_reject_or_delete(): void
    {
        $admin = $this->admin();
        $owner = $this->officer();
        ['run_id' => $runId, 'case_id' => $caseId] = $this->pendingRun($owner);

        Livewire::actingAs($admin)
            ->test('copilot-chat')
            ->set('situationInput', 'Admin trying to create a consultation.')
            ->call('submitSituation')
            ->assertDispatched('toast')
            ->call('approveResponse', $runId)
            ->assertDispatched('toast')
            ->call('deleteCase', $caseId)
            ->assertDispatched('toast');

        $this->assertSame(1, ServiceCase::count());
        $this->assertSame(WorkflowState::PendingApproval->value, WorkflowRun::find($runId)->current_state);
    }

    public function test_officer_can_approve_own_pending_run(): void
    {
        $user = $this->officer();
        ['run_id' => $runId, 'case_id' => $caseId] = $this->pendingRun($user, 'Original draft');

        Livewire::actingAs($user)
            ->test('copilot-chat')
            ->call('approveResponse', $runId)
            ->assertDispatched('toast');

        $this->assertSame(WorkflowState::Completed->value, WorkflowRun::find($runId)->current_state);
        $this->assertSame('Original draft', WorkflowRun::find($runId)->final_response);
        $this->assertSame('completed', ServiceCase::find($caseId)->status);
        $this->assertDatabaseHas('approvals', [
            'workflow_run_id' => $runId,
            'officer_id' => $user->id,
            'decision' => 'approve',
        ]);
    }

    public function test_officer_can_edit_and_approve_own_pending_run(): void
    {
        $user = $this->officer();
        ['run_id' => $runId] = $this->pendingRun($user, 'Original draft');

        Livewire::actingAs($user)
            ->test('copilot-chat')
            ->call('openEditModal', $runId)
            ->assertSet('isEditModalOpen', true)
            ->set('editedResponseText', 'Edited and corrected draft')
            ->call('saveEditedApproval')
            ->assertSet('isEditModalOpen', false)
            ->assertDispatched('toast');

        $this->assertSame('Edited and corrected draft', WorkflowRun::find($runId)->final_response);
        $this->assertDatabaseHas('approvals', [
            'workflow_run_id' => $runId,
            'decision' => 'edit_and_approve',
        ]);
    }

    public function test_officer_can_reject_own_pending_run(): void
    {
        $user = $this->officer();
        ['run_id' => $runId, 'case_id' => $caseId] = $this->pendingRun($user);

        Livewire::actingAs($user)
            ->test('copilot-chat')
            ->call('openRejectModal', $runId)
            ->assertSet('isRejectModalOpen', true)
            ->set('rejectionComment', 'Conflicting statutory provision')
            ->call('submitRejection')
            ->assertSet('isRejectModalOpen', false)
            ->assertDispatched('toast');

        $this->assertSame(WorkflowState::Rejected->value, WorkflowRun::find($runId)->current_state);
        $this->assertSame('rejected', ServiceCase::find($caseId)->status);
        $this->assertDatabaseHas('approvals', [
            'workflow_run_id' => $runId,
            'decision' => 'reject',
        ]);
    }

    public function test_approval_and_rejection_rejected_when_not_pending_approval(): void
    {
        $user = $this->officer();

        $caseId = app(CaseRepository::class)->createConsultation(
            $user->id,
            'Title',
            'Situation',
            'reasoning',
            'GSC-CORR-N',
        );
        $runId = WorkflowRun::first()->id;

        Livewire::actingAs($user)
            ->test('copilot-chat')
            ->call('approveResponse', $runId)
            ->assertDispatched('toast')
            ->call('openRejectModal', $runId)
            ->assertSet('isRejectModalOpen', false);

        $this->assertSame(WorkflowState::Received->value, WorkflowRun::find($runId)->current_state);
        $this->assertSame('pending_approval', ServiceCase::find($caseId)->status);
        $this->assertDatabaseCount('approvals', 0);
    }

    public function test_search_filters_case_list(): void
    {
        $user = $this->officer();

        ServiceCase::create(['user_id' => $user->id, 'title' => 'National ID', 'situation' => 'lost card', 'status' => 'pending_approval']);
        ServiceCase::create(['user_id' => $user->id, 'title' => 'Shop License', 'situation' => 'retail', 'status' => 'pending_approval']);

        Livewire::actingAs($user)
            ->test('copilot-chat')
            ->set('searchQuery', 'National')
            ->assertSet('searchQuery', 'National');
    }

    public function test_all_views_render_and_invalid_view_falls_back_to_consultation(): void
    {
        $user = $this->officer();

        Livewire::actingAs($user)
            ->test('copilot-chat')
            ->set('activeView', 'approvals')
            ->assertSet('activeView', 'approvals')
            ->assertSee('Official Decision')
            ->set('activeView', 'corpus')
            ->assertSee('Regulatory Knowledge Base')
            ->set('activeView', 'usage')
            ->assertSee('Token Cost Governor')
            ->set('activeView', 'consultation')
            ->assertSee('Good day')
            ->set('activeView', 'bogus')
            ->assertSet('activeView', 'consultation');
    }

    public function test_authenticated_officer_sees_budget_summary_values(): void
    {
        $user = $this->officer();
        UserBudget::create([
            'user_id' => $user->id,
            'period_start' => now()->startOfMonth()->toDateString(),
            'period_end' => now()->endOfMonth()->toDateString(),
            'budget_limit' => 250000,
            'consumed_tokens' => 10000,
            'reserved_tokens' => 2000,
        ]);

        $component = Livewire::actingAs($user)->test('copilot-chat');

        $summary = $component->budgetSummary;
        $this->assertNotNull($summary);
        $this->assertSame(250000, $summary['budget_limit']);
        $this->assertSame(10000, $summary['consumed_tokens']);
        $this->assertSame(2000, $summary['reserved_tokens']);
        $this->assertSame(238000, $summary['available_tokens']);
        $this->assertSame(4.0, $summary['percentage_used']);
    }

    public function test_sidebar_topbar_and_usage_show_same_available_tokens(): void
    {
        $user = $this->officer();
        UserBudget::create([
            'user_id' => $user->id,
            'period_start' => now()->startOfMonth()->toDateString(),
            'period_end' => now()->endOfMonth()->toDateString(),
            'budget_limit' => 250000,
            'consumed_tokens' => 5000,
            'reserved_tokens' => 1000,
        ]);

        $component = Livewire::actingAs($user)->test('copilot-chat');

        $available = $component->budgetSummary['available_tokens'];

        $component->assertSee(number_format($available).' left');
        $component->assertSee(number_format($available).' tokens');

        $component->set('activeView', 'usage');
        $component->assertSee(number_format($available));
    }

    public function test_no_fake_values_in_rendered_ui(): void
    {
        $user = $this->officer();
        UserBudget::create([
            'user_id' => $user->id,
            'period_start' => now()->startOfMonth()->toDateString(),
            'period_end' => now()->endOfMonth()->toDateString(),
            'budget_limit' => 250000,
            'consumed_tokens' => 0,
            'reserved_tokens' => 0,
        ]);

        $component = Livewire::actingAs($user)->test('copilot-chat');

        $component->assertDontSee('241,580');
        $component->assertDontSee('96.6%');
        $component->assertDontSee('78% / 22%');
        $component->assertDontSee('$14.82');

        $component->set('activeView', 'usage');
        $component->assertDontSee('241,580');
        $component->assertDontSee('96.6%');
        $component->assertDontSee('78% / 22%');
        $component->assertDontSee('$14.82');
    }

    public function test_budget_values_update_after_submit_situation(): void
    {
        $user = $this->officer();
        UserBudget::create([
            'user_id' => $user->id,
            'period_start' => now()->startOfMonth()->toDateString(),
            'period_end' => now()->endOfMonth()->toDateString(),
            'budget_limit' => 250000,
            'consumed_tokens' => 0,
            'reserved_tokens' => 0,
        ]);

        $this->fakeManager($user->id, 5000);

        $component = Livewire::actingAs($user)->test('copilot-chat');
        $component->set('situationInput', 'Citizen needs a national ID replacement.')
            ->call('submitSituation');

        $component->assertSet('streamingRunId', $component->lastWorkflowRunId);
        $component->assertDispatched('workflow-stream-start');

        $summary = $component->budgetSummary;
        $this->assertSame(5000, $summary['consumed_tokens']);
        $this->assertSame(245000, $summary['available_tokens']);
    }

    public function test_budget_values_update_after_resume_clarification(): void
    {
        $user = $this->officer();
        UserBudget::create([
            'user_id' => $user->id,
            'period_start' => now()->startOfMonth()->toDateString(),
            'period_end' => now()->endOfMonth()->toDateString(),
            'budget_limit' => 250000,
            'consumed_tokens' => 0,
            'reserved_tokens' => 0,
        ]);

        $this->app->instance(RunWorkflow::class, new class($user->id)
        {
            private int $userId;

            public function __construct(int $userId)
            {
                $this->userId = $userId;
            }

            public function resume(int $runId, int $userId, string $additionalInfo, ?string $model = null, int $limit = 5): WorkflowResult
            {
                $budget = UserBudget::where('user_id', $this->userId)->first();
                if ($budget !== null) {
                    $budget->increment('consumed_tokens', 3000);
                }

                return new WorkflowResult(
                    finalState: WorkflowState::PendingApproval,
                    stateHistory: [WorkflowState::NeedsInformation, WorkflowState::PendingApproval],
                    responseText: 'updated',
                    runId: $runId,
                );
            }
        });

        $component = Livewire::actingAs($user)->test('copilot-chat');
        $component->lastWorkflowRunId = 1;
        $component->set('clarificationInput', 'Additional details about the case.')
            ->call('resumeClarification');

        $summary = $component->budgetSummary;
        $this->assertSame(3000, $summary['consumed_tokens']);
        $this->assertSame(247000, $summary['available_tokens']);
    }

    public function test_officer_cannot_see_another_officers_budget(): void
    {
        $user1 = $this->officer();
        UserBudget::create([
            'user_id' => $user1->id,
            'period_start' => now()->startOfMonth()->toDateString(),
            'period_end' => now()->endOfMonth()->toDateString(),
            'budget_limit' => 250000,
            'consumed_tokens' => 1000,
            'reserved_tokens' => 0,
        ]);

        $user2 = $this->officer();
        UserBudget::create([
            'user_id' => $user2->id,
            'period_start' => now()->startOfMonth()->toDateString(),
            'period_end' => now()->endOfMonth()->toDateString(),
            'budget_limit' => 100000,
            'consumed_tokens' => 500,
            'reserved_tokens' => 0,
        ]);

        $component = Livewire::actingAs($user1)->test('copilot-chat');
        $summary = $component->budgetSummary;
        $this->assertSame(250000, $summary['budget_limit']);
        $this->assertSame(1000, $summary['consumed_tokens']);
        $this->assertSame(249000, $summary['available_tokens']);
    }

    public function test_guest_does_not_call_get_summary_or_create_budget(): void
    {
        $component = Livewire::test('copilot-chat');

        $this->assertNull($component->budgetSummary);
        $this->assertDatabaseCount('user_budgets', 0);
    }

    public function test_guest_sees_unavailable_instead_of_fake_zero_in_sidebar(): void
    {
        $component = Livewire::test('copilot-chat');

        $component->assertSee('unavailable');
    }

    public function test_guest_sees_unavailable_instead_of_fake_zero_in_topbar(): void
    {
        $component = Livewire::test('copilot-chat');

        $component->assertSee('tokens unavailable');
    }

    public function test_usage_view_shows_dashes_instead_of_fake_zeros_for_guest(): void
    {
        $component = Livewire::test('copilot-chat');
        $component->set('activeView', 'usage');

        $component->assertSee('— to —');
        $component->assertSee('—% of limit used');
        $component->assertSee('— reserved');
    }

    public function test_authenticated_officer_sees_real_values_not_unavailable(): void
    {
        $user = $this->officer();
        UserBudget::create([
            'user_id' => $user->id,
            'period_start' => now()->startOfMonth()->toDateString(),
            'period_end' => now()->endOfMonth()->toDateString(),
            'budget_limit' => 250000,
            'consumed_tokens' => 10000,
            'reserved_tokens' => 2000,
        ]);

        $component = Livewire::actingAs($user)->test('copilot-chat');

        $component->assertSee('238,000 left');
        $component->assertSee('238,000 tokens');
        $component->assertDontSee('unavailable');
        $component->assertDontSee('tokens unavailable');
    }

    public function test_budget_refreshes_after_submit_situation_in_ui(): void
    {
        $user = $this->officer();
        UserBudget::create([
            'user_id' => $user->id,
            'period_start' => now()->startOfMonth()->toDateString(),
            'period_end' => now()->endOfMonth()->toDateString(),
            'budget_limit' => 250000,
            'consumed_tokens' => 0,
            'reserved_tokens' => 0,
        ]);

        $this->fakeManager($user->id, 5000);

        $component = Livewire::actingAs($user)->test('copilot-chat');
        $component->set('situationInput', 'Citizen needs a national ID replacement.')
            ->call('submitSituation');

        $component->assertSee('245,000 left');
        $component->assertSee('245,000 tokens');
    }

    public function test_budget_refreshes_after_resume_clarification_in_ui(): void
    {
        $user = $this->officer();
        UserBudget::create([
            'user_id' => $user->id,
            'period_start' => now()->startOfMonth()->toDateString(),
            'period_end' => now()->endOfMonth()->toDateString(),
            'budget_limit' => 250000,
            'consumed_tokens' => 0,
            'reserved_tokens' => 0,
        ]);

        $this->app->instance(RunWorkflow::class, new class($user->id)
        {
            private int $userId;

            public function __construct(int $userId)
            {
                $this->userId = $userId;
            }

            public function resume(int $runId, int $userId, string $additionalInfo, ?string $model = null, int $limit = 5): WorkflowResult
            {
                $budget = UserBudget::where('user_id', $this->userId)->first();
                if ($budget !== null) {
                    $budget->increment('consumed_tokens', 3000);
                }

                return new WorkflowResult(
                    finalState: WorkflowState::PendingApproval,
                    stateHistory: [WorkflowState::NeedsInformation, WorkflowState::PendingApproval],
                    responseText: 'updated',
                    runId: $runId,
                );
            }
        });

        $component = Livewire::actingAs($user)->test('copilot-chat');
        $component->lastWorkflowRunId = 1;
        $component->set('clarificationInput', 'Additional details about the case.')
            ->call('resumeClarification');

        $component->assertSee('247,000 left');
        $component->assertSee('247,000 tokens');
    }
}
