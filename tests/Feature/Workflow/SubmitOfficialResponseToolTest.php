<?php

namespace Tests\Feature\Workflow;

use App\Application\Copilot\ApproveResponse;
use App\Application\Copilot\Contracts\CaseRepository;
use App\Application\Copilot\Tools\SubmitOfficialResponseTool;
use App\Domain\Copilot\WorkflowState;
use App\Models\Approval;
use App\Models\AuditLog;
use App\Models\ServiceCase;
use App\Models\User;
use App\Models\WorkflowRun;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SubmitOfficialResponseToolTest extends TestCase
{
    use RefreshDatabase;

    private function officer(): User
    {
        return User::factory()->create(['role' => 'officer']);
    }

    private function pendingRun(User $user): WorkflowRun
    {
        app(CaseRepository::class)->createConsultation($user->id, 'Title', 'Situation', 'reasoning', 'GSC-CORR-M13');

        $run = WorkflowRun::latest('id')->first();
        $run->update(['current_state' => WorkflowState::PendingApproval->value, 'draft_response' => 'Original draft']);

        return $run;
    }

    public function test_approve_then_submit_completes_run(): void
    {
        $user = $this->officer();
        $run = $this->pendingRun($user);

        app(ApproveResponse::class)->handle($run->id, $user->id);

        $this->assertSame(WorkflowState::Completed->value, WorkflowRun::find($run->id)->current_state);
        $this->assertSame('completed', ServiceCase::find($run->case_id)->status);
    }

    public function test_final_response_equals_approved_content(): void
    {
        $user = $this->officer();
        $run = $this->pendingRun($user);

        app(ApproveResponse::class)->handle($run->id, $user->id);

        $this->assertSame('Original draft', WorkflowRun::find($run->id)->final_response);
    }

    public function test_edit_and_approve_submits_edited_content(): void
    {
        $user = $this->officer();
        $run = $this->pendingRun($user);

        app(ApproveResponse::class)->handle($run->id, $user->id, 'Edited approved text');

        $this->assertSame('Edited approved text', WorkflowRun::find($run->id)->final_response);
    }

    public function test_tool_without_persisted_approval_is_rejected(): void
    {
        $user = $this->officer();
        $run = $this->pendingRun($user);
        WorkflowRun::find($run->id)->update(['current_state' => WorkflowState::Approved->value]);

        $tool = app(SubmitOfficialResponseTool::class);

        $this->expectException(\RuntimeException::class);
        $tool->execute($user->id, ['run_id' => $run->id]);
    }

    public function test_tool_when_state_not_approved_is_rejected(): void
    {
        $user = $this->officer();
        $run = $this->pendingRun($user);

        $tool = app(SubmitOfficialResponseTool::class);

        $this->expectException(\RuntimeException::class);
        $tool->execute($user->id, ['run_id' => $run->id]);
    }

    public function test_tool_ignores_arbitrary_content(): void
    {
        $user = $this->officer();
        $run = $this->pendingRun($user);
        app(ApproveResponse::class)->handle($run->id, $user->id);

        // Reset to Approved to re-submit with arbitrary content.
        WorkflowRun::find($run->id)->update(['current_state' => WorkflowState::Approved->value]);

        $tool = app(SubmitOfficialResponseTool::class);
        $tool->execute($user->id, ['run_id' => $run->id, 'content' => 'HACKED']);

        $this->assertSame('Original draft', WorkflowRun::find($run->id)->final_response);
    }

    public function test_unauthorized_officer_cannot_submit(): void
    {
        $owner = $this->officer();
        $intruder = $this->officer();
        $run = $this->pendingRun($owner);
        WorkflowRun::find($run->id)->update(['current_state' => WorkflowState::Approved->value]);

        $tool = app(SubmitOfficialResponseTool::class);

        $this->expectException(\RuntimeException::class);
        $tool->execute($intruder->id, ['run_id' => $run->id]);
    }

    public function test_retry_after_approval_completes_without_new_approval(): void
    {
        $user = $this->officer();
        $run = $this->pendingRun($user);

        app(ApproveResponse::class)->handle($run->id, $user->id);

        $this->assertSame(1, Approval::where('workflow_run_id', $run->id)->count());
        $this->assertSame(WorkflowState::Completed->value, WorkflowRun::find($run->id)->current_state);
    }

    public function test_submission_audit_recorded_once_approval_not_marked_submitted(): void
    {
        $user = $this->officer();
        $run = $this->pendingRun($user);

        app(ApproveResponse::class)->handle($run->id, $user->id);

        $approvalAudit = AuditLog::where('subject_id', $run->id)
            ->where('action', 'APPROVE_OFFICIAL_RESPONSE')
            ->first();
        $submitAudit = AuditLog::where('subject_id', $run->id)
            ->where('action', 'SUBMIT_OFFICIAL_RESPONSE')
            ->first();

        $this->assertNotNull($approvalAudit);
        $this->assertNull($approvalAudit->details['submitted'] ?? null);
        $this->assertNotNull($submitAudit);
        $this->assertTrue($submitAudit->details['submitted']);
    }

    public function test_duplicate_submission_after_completed_is_rejected(): void
    {
        $user = $this->officer();
        $run = $this->pendingRun($user);
        app(ApproveResponse::class)->handle($run->id, $user->id);

        $tool = app(SubmitOfficialResponseTool::class);

        $this->expectException(\RuntimeException::class);
        $tool->execute($user->id, ['run_id' => $run->id]);
    }
}
