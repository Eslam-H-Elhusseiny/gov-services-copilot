<?php

namespace Tests\Feature\Workflow;

use App\Application\Copilot\Contracts\CaseRepository;
use App\Application\Copilot\Workflow\RunWorkflow;
use App\Application\Copilot\Workflow\WorkflowOrchestrator;
use App\Application\Copilot\Workflow\WorkflowResult;
use App\Domain\Copilot\WorkflowState;
use App\Models\User;
use App\Models\WorkflowRun;
use App\Models\WorkflowStep;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ResumeClarificationTest extends TestCase
{
    use RefreshDatabase;

    private function officer(): User
    {
        return User::factory()->create(['role' => 'officer']);
    }

    private function needsInfoRun(User $user): WorkflowRun
    {
        app(CaseRepository::class)->createConsultation($user->id, 'Title', 'Original situation', 'reasoning', 'GSC-CORR-M9');

        $run = WorkflowRun::latest('id')->first();
        $run->update(['current_state' => WorkflowState::NeedsInformation->value]);

        return $run;
    }

    private function bindResumingOrchestrator(WorkflowResult $result): void
    {
        $this->mock(WorkflowOrchestrator::class, function ($mock) use ($result): void {
            $mock->shouldReceive('resume')->andReturnUsing(function (int $runId, int $userId, string $question, string $additionalInfo, ?string $model = null, int $limit = 5) use ($result): WorkflowResult {
                WorkflowStep::create([
                    'workflow_run_id' => $runId,
                    'step_type' => WorkflowStep::TYPE_AGENT,
                    'name' => 'officer_clarification',
                    'input' => [],
                    'output' => ['additional_information' => $additionalInfo],
                    'status' => 'completed',
                    'created_at' => now(),
                ]);

                return $result;
            });
        });
    }

    public function test_resume_reuses_same_run_and_uuid(): void
    {
        $user = $this->officer();
        $run = $this->needsInfoRun($user);
        $originalUuid = $run->run_uuid;

        $this->bindResumingOrchestrator(new WorkflowResult(
            finalState: WorkflowState::PendingApproval,
            stateHistory: [WorkflowState::NeedsInformation, WorkflowState::PendingApproval],
            responseText: 'draft',
            runId: $run->id,
        ));

        $result = app(RunWorkflow::class)->resume($run->id, $user->id, 'Additional info provided');

        $this->assertSame($run->id, $result->runId);
        $this->assertSame($originalUuid, WorkflowRun::find($run->id)->run_uuid);
    }

    public function test_resume_appends_officer_clarification_step(): void
    {
        $user = $this->officer();
        $run = $this->needsInfoRun($user);

        WorkflowStep::create([
            'workflow_run_id' => $run->id,
            'step_type' => WorkflowStep::TYPE_STATE,
            'name' => 'RECEIVED → ELIGIBILITY_CHECK',
            'input' => [],
            'output' => [],
            'status' => 'completed',
            'created_at' => now()->subMinute(),
        ]);

        $this->bindResumingOrchestrator(new WorkflowResult(
            finalState: WorkflowState::PendingApproval,
            stateHistory: [WorkflowState::NeedsInformation, WorkflowState::PendingApproval],
            responseText: 'draft',
            runId: $run->id,
        ));

        app(RunWorkflow::class)->resume($run->id, $user->id, 'Additional info provided');

        $clarificationSteps = WorkflowRun::find($run->id)->steps()
            ->where('name', 'officer_clarification')
            ->get();

        $this->assertCount(1, $clarificationSteps);
        $this->assertSame('Additional info provided', $clarificationSteps->first()->output['additional_information']);
    }

    public function test_two_consecutive_clarification_rounds_preserve_first_answer(): void
    {
        $user = $this->officer();
        $run = $this->needsInfoRun($user);

        $this->bindResumingOrchestrator(new WorkflowResult(
            finalState: WorkflowState::NeedsInformation,
            stateHistory: [WorkflowState::NeedsInformation, WorkflowState::NeedsInformation],
            responseText: 'still missing',
            runId: $run->id,
        ));

        app(RunWorkflow::class)->resume($run->id, $user->id, 'First clarification answer');

        WorkflowRun::find($run->id)->update(['current_state' => WorkflowState::NeedsInformation->value]);

        $this->bindResumingOrchestrator(new WorkflowResult(
            finalState: WorkflowState::PendingApproval,
            stateHistory: [WorkflowState::NeedsInformation, WorkflowState::PendingApproval],
            responseText: 'draft',
            runId: $run->id,
        ));

        app(RunWorkflow::class)->resume($run->id, $user->id, 'Second clarification answer');

        $clarificationSteps = WorkflowRun::find($run->id)->steps()
            ->where('name', 'officer_clarification')
            ->orderBy('created_at')
            ->get();

        $this->assertCount(2, $clarificationSteps);
        $this->assertSame('First clarification answer', $clarificationSteps[0]->output['additional_information']);
        $this->assertSame('Second clarification answer', $clarificationSteps[1]->output['additional_information']);
    }

    public function test_resume_rejects_empty_input(): void
    {
        $user = $this->officer();
        $run = $this->needsInfoRun($user);

        $this->expectException(\RuntimeException::class);

        app(RunWorkflow::class)->resume($run->id, $user->id, 'ok');
    }

    public function test_resume_rejects_non_owner(): void
    {
        $owner = $this->officer();
        $intruder = $this->officer();
        $run = $this->needsInfoRun($owner);

        $this->expectException(\RuntimeException::class);

        app(RunWorkflow::class)->resume($run->id, $intruder->id, 'Additional info provided here');
    }

    public function test_resume_rejects_non_needs_information_state(): void
    {
        $user = $this->officer();
        app(CaseRepository::class)->createConsultation($user->id, 'Title', 'Situation', 'reasoning', 'GSC-CORR-M9');

        $run = WorkflowRun::latest('id')->first();

        $this->expectException(\RuntimeException::class);

        app(RunWorkflow::class)->resume($run->id, $user->id, 'Additional info provided here');
    }
}
