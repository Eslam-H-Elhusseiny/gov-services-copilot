<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Application\Copilot\Contracts\CaseRepository;
use App\Application\Copilot\Retrieval\RetrieveKnowledge;
use App\Application\Copilot\Workflow\RunWorkflow;
use App\Application\Copilot\Workflow\WorkflowResult;
use App\Domain\Copilot\Retrieval\RetrievalOutcome;
use App\Domain\Copilot\WorkflowState;
use App\Models\Approval;
use App\Models\Document;
use App\Models\DocumentVersion;
use App\Models\ServiceCase;
use App\Models\User;
use App\Models\UserBudget;
use App\Models\WorkflowRun;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CopilotApiTest extends TestCase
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

    /**
     * @return array{case_id: int, run_id: int}
     */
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

    private function document(): Document
    {
        $document = Document::create(['filename' => 'law.pdf']);
        $version = DocumentVersion::create([
            'document_id' => $document->id,
            'version_label' => 'v1',
            'content_hash' => hash('sha256', 'law'),
            'file_path' => 'docs/law.pdf',
            'uploaded_by' => $this->admin()->id,
            'created_at' => now(),
        ]);
        $version->status = 'indexed';
        $version->chunk_count = 5;
        $version->save();

        return $document;
    }

    public function test_unauthenticated_requests_return_401(): void
    {
        $this->getJson('/api/cases')->assertStatus(401);
        $this->getJson('/api/budget/summary')->assertStatus(401);
        $this->postJson('/api/cases', ['situation' => 'A valid situation here.'])->assertStatus(401);
    }

    public function test_officer_lists_only_own_cases(): void
    {
        $officer = $this->officer();
        $other = $this->officer();

        ServiceCase::create(['user_id' => $officer->id, 'title' => 'Mine', 'situation' => 'a', 'status' => 'open']);
        ServiceCase::create(['user_id' => $other->id, 'title' => 'Theirs', 'situation' => 'b', 'status' => 'open']);

        $response = $this->actingAs($officer)->getJson('/api/cases')->assertStatus(200);

        $response->assertJsonCount(1, 'data');
        $response->assertJsonPath('data.0.title', 'Mine');
    }

    public function test_admin_lists_all_cases(): void
    {
        $admin = $this->admin();
        $officerA = $this->officer();
        $officerB = $this->officer();

        ServiceCase::create(['user_id' => $officerA->id, 'title' => 'A', 'situation' => 'a', 'status' => 'open']);
        ServiceCase::create(['user_id' => $officerB->id, 'title' => 'B', 'situation' => 'b', 'status' => 'open']);

        $this->actingAs($admin)->getJson('/api/cases')
            ->assertStatus(200)
            ->assertJsonCount(2, 'data');
    }

    public function test_officer_can_create_case_and_start_workflow(): void
    {
        $officer = $this->officer();

        $fake = new class
        {
            public function handle(int $runId, int $userId, string $question, ?string $model = null, int $limit = 5): WorkflowResult
            {
                return new WorkflowResult(
                    finalState: WorkflowState::PendingApproval,
                    stateHistory: [WorkflowState::Received, WorkflowState::PendingApproval],
                    responseText: 'draft',
                    runId: $runId,
                );
            }
        };
        $this->app->instance(RunWorkflow::class, $fake);

        $response = $this->actingAs($officer)->postJson('/api/cases', [
            'situation' => 'Citizen lost the national ID and needs a replacement.',
        ])->assertStatus(201);

        $response->assertJsonPath('status', 'pending_approval');
        $response->assertJsonStructure(['id', 'workflow' => ['id', 'current_state']]);

        $this->assertDatabaseHas('cases', ['user_id' => $officer->id, 'status' => 'pending_approval']);
        $this->assertNotNull(WorkflowRun::first());
    }

    public function test_admin_cannot_create_case(): void
    {
        $this->actingAs($this->admin())->postJson('/api/cases', [
            'situation' => 'Admin trying to create a consultation.',
        ])->assertStatus(403);
    }

    public function test_create_case_validation_error(): void
    {
        $this->actingAs($this->officer())->postJson('/api/cases', [
            'situation' => 'short',
        ])->assertStatus(422)->assertJsonValidationErrors('situation');
    }

    public function test_officer_can_view_own_case(): void
    {
        $officer = $this->officer();
        $case = ServiceCase::create(['user_id' => $officer->id, 'title' => 'Own', 'situation' => 'x', 'status' => 'open']);

        $this->actingAs($officer)->getJson('/api/cases/'.$case->id)
            ->assertStatus(200)
            ->assertJsonPath('data.id', $case->id);
    }

    public function test_officer_cannot_view_another_officers_case(): void
    {
        $intruder = $this->officer();
        $case = ServiceCase::create(['user_id' => $this->officer()->id, 'title' => 'Other', 'situation' => 'y', 'status' => 'open']);

        $this->actingAs($intruder)->getJson('/api/cases/'.$case->id)->assertStatus(403);
    }

    public function test_officer_can_delete_own_case(): void
    {
        $officer = $this->officer();
        $case = ServiceCase::create(['user_id' => $officer->id, 'title' => 'Own', 'situation' => 'x', 'status' => 'open']);

        $this->actingAs($officer)->deleteJson('/api/cases/'.$case->id)->assertStatus(200);

        $this->assertDatabaseMissing('cases', ['id' => $case->id]);
    }

    public function test_officer_cannot_delete_another_officers_case(): void
    {
        $intruder = $this->officer();
        $case = ServiceCase::create(['user_id' => $this->officer()->id, 'title' => 'Other', 'situation' => 'y', 'status' => 'open']);

        $this->actingAs($intruder)->deleteJson('/api/cases/'.$case->id)->assertStatus(403);

        $this->assertDatabaseHas('cases', ['id' => $case->id]);
    }

    public function test_officer_can_approve_own_pending_run(): void
    {
        $officer = $this->officer();
        ['run_id' => $runId, 'case_id' => $caseId] = $this->pendingRun($officer, 'Original draft');

        $this->actingAs($officer)->postJson('/api/workflow-runs/'.$runId.'/approve')
            ->assertStatus(200)
            ->assertJsonPath('data.current_state', WorkflowState::Completed->value);

        $this->assertSame('Original draft', WorkflowRun::find($runId)->final_response);
        $this->assertSame('completed', ServiceCase::find($caseId)->status);
        $this->assertDatabaseHas('approvals', [
            'workflow_run_id' => $runId,
            'officer_id' => $officer->id,
            'decision' => 'approve',
        ]);
    }

    public function test_officer_cannot_approve_another_officers_run(): void
    {
        $intruder = $this->officer();
        ['run_id' => $runId] = $this->pendingRun($this->officer());

        $this->actingAs($intruder)->postJson('/api/workflow-runs/'.$runId.'/approve')->assertStatus(403);

        $this->assertSame(WorkflowState::PendingApproval->value, WorkflowRun::find($runId)->current_state);
    }

    public function test_officer_can_edit_and_approve_own_run(): void
    {
        $officer = $this->officer();
        ['run_id' => $runId] = $this->pendingRun($officer, 'Original draft');

        $this->actingAs($officer)->postJson('/api/workflow-runs/'.$runId.'/edit-and-approve', [
            'content' => 'Edited and corrected draft body text.',
        ])->assertStatus(200);

        $this->assertSame('Edited and corrected draft body text.', WorkflowRun::find($runId)->final_response);
        $this->assertDatabaseHas('approvals', [
            'workflow_run_id' => $runId,
            'decision' => 'edit_and_approve',
        ]);
    }

    public function test_edit_and_approve_validation_error(): void
    {
        $officer = $this->officer();
        ['run_id' => $runId] = $this->pendingRun($officer);

        $this->actingAs($officer)->postJson('/api/workflow-runs/'.$runId.'/edit-and-approve', [
            'content' => 'too short',
        ])->assertStatus(422)->assertJsonValidationErrors('content');
    }

    public function test_officer_can_reject_own_run(): void
    {
        $officer = $this->officer();
        ['run_id' => $runId, 'case_id' => $caseId] = $this->pendingRun($officer);

        $this->actingAs($officer)->postJson('/api/workflow-runs/'.$runId.'/reject', [
            'reason' => 'Conflicting statutory provision',
        ])->assertStatus(200)->assertJsonPath('data.current_state', WorkflowState::Rejected->value);

        $this->assertSame('rejected', ServiceCase::find($caseId)->status);
        $this->assertNull(WorkflowRun::find($runId)->final_response);
    }

    public function test_reject_validation_error(): void
    {
        $officer = $this->officer();
        ['run_id' => $runId] = $this->pendingRun($officer);

        $this->actingAs($officer)->postJson('/api/workflow-runs/'.$runId.'/reject', [
            'reason' => 'no',
        ])->assertStatus(422)->assertJsonValidationErrors('reason');
    }

    public function test_officer_can_search_knowledge(): void
    {
        $officer = $this->officer();

        $fake = new class
        {
            public function handle(int $userId, string $query, int $limit = 5): RetrievalOutcome
            {
                return new RetrievalOutcome([], false, false, RetrievalOutcome::MODE_KEYWORD_ONLY, RetrievalOutcome::REASON_EMBEDDING_RATE_LIMITED);
            }
        };
        $this->app->instance(RetrieveKnowledge::class, $fake);

        $this->actingAs($officer)->postJson('/api/retrieval/search', ['query' => 'national id replacement'])
            ->assertStatus(200)
            ->assertJsonPath('retrieval_mode', RetrievalOutcome::MODE_KEYWORD_ONLY)
            ->assertJsonPath('sufficient_evidence', false);
    }

    public function test_retrieval_search_validation_error(): void
    {
        $this->actingAs($this->officer())->postJson('/api/retrieval/search', ['query' => 'ab'])
            ->assertStatus(422)->assertJsonValidationErrors('query');
    }

    public function test_budget_summary_returns_current_values(): void
    {
        $officer = $this->officer();
        UserBudget::create([
            'user_id' => $officer->id,
            'period_start' => now()->startOfMonth()->toDateString(),
            'period_end' => now()->endOfMonth()->toDateString(),
            'budget_limit' => 250000,
            'consumed_tokens' => 10000,
            'reserved_tokens' => 2000,
        ]);

        $this->actingAs($officer)->getJson('/api/budget/summary')
            ->assertStatus(200)
            ->assertJsonPath('budget_limit', 250000)
            ->assertJsonPath('consumed_tokens', 10000)
            ->assertJsonPath('available_tokens', 238000);
    }

    public function test_admin_can_list_documents(): void
    {
        $this->document();

        $this->actingAs($this->admin())->getJson('/api/documents')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.latest_version.status', 'indexed');
    }

    public function test_officer_cannot_list_documents(): void
    {
        $this->document();

        $this->actingAs($this->officer())->getJson('/api/documents')->assertStatus(403);
    }

    public function test_approval_is_idempotent_and_counts_once(): void
    {
        $officer = $this->officer();
        ['run_id' => $runId] = $this->pendingRun($officer);

        $this->actingAs($officer)->postJson('/api/workflow-runs/'.$runId.'/approve')->assertStatus(200);
        $this->actingAs($officer)->postJson('/api/workflow-runs/'.$runId.'/approve')->assertStatus(422);

        $this->assertSame(1, Approval::where('workflow_run_id', $runId)->count());
    }

    public function test_officer_can_view_own_run(): void
    {
        $officer = $this->officer();
        ['run_id' => $runId] = $this->pendingRun($officer, 'Draft body');

        $this->actingAs($officer)->getJson('/api/workflow-runs/'.$runId)
            ->assertStatus(200)
            ->assertJsonPath('data.id', $runId)
            ->assertJsonPath('data.current_state', WorkflowState::PendingApproval->value)
            ->assertJsonPath('data.draft_response', 'Draft body');
    }

    public function test_officer_cannot_view_another_officers_run(): void
    {
        $intruder = $this->officer();
        ['run_id' => $runId] = $this->pendingRun($this->officer());

        $this->actingAs($intruder)->getJson('/api/workflow-runs/'.$runId)->assertStatus(403);
    }

    public function test_unauthenticated_run_show_returns_401(): void
    {
        ['run_id' => $runId] = $this->pendingRun($this->officer());

        $this->getJson('/api/workflow-runs/'.$runId)->assertStatus(401);
    }

    public function test_admin_can_view_document_status(): void
    {
        $document = $this->document();

        $this->actingAs($this->admin())->getJson('/api/documents/'.$document->id.'/status')
            ->assertStatus(200)
            ->assertJsonPath('id', $document->id)
            ->assertJsonPath('latest_version.status', 'indexed');
    }

    public function test_officer_cannot_view_document_status(): void
    {
        $document = $this->document();

        $this->actingAs($this->officer())->getJson('/api/documents/'.$document->id.'/status')->assertStatus(403);
    }

    public function test_unauthenticated_document_status_returns_401(): void
    {
        $document = $this->document();

        $this->getJson('/api/documents/'.$document->id.'/status')->assertStatus(401);
    }

    public function test_missing_case_returns_404(): void
    {
        $this->actingAs($this->officer())->getJson('/api/cases/999999')->assertStatus(404);
    }

    public function test_missing_run_returns_404(): void
    {
        $this->actingAs($this->officer())->getJson('/api/workflow-runs/999999')->assertStatus(404);
    }

    public function test_missing_document_returns_404(): void
    {
        $this->actingAs($this->admin())->getJson('/api/documents/999999/status')->assertStatus(404);
    }
}
