<?php

namespace Tests\Feature\Workflow;

use App\Application\Copilot\Contracts\CaseRepository;
use App\Application\Copilot\Workflow\RunWorkflow;
use App\Application\Copilot\Workflow\WorkflowOrchestrator;
use App\Application\Copilot\Workflow\WorkflowResult;
use App\Domain\Copilot\WorkflowState;
use App\Models\User;
use App\Models\WorkflowRun;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

class RunWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private function officer(): User
    {
        return User::factory()->create(['role' => 'officer']);
    }

    private function makeRun(User $user, string $correlation = 'GSC-CORR-M3'): WorkflowRun
    {
        app(CaseRepository::class)->createConsultation($user->id, 'Title', 'Situation', 'reasoning', $correlation);

        return WorkflowRun::latest('id')->first();
    }

    private function mockOrchestrator(int $runId): void
    {
        $this->mock(WorkflowOrchestrator::class, function ($mock) use ($runId): void {
            $mock->shouldReceive('run')->once()->andReturn(new WorkflowResult(
                finalState: WorkflowState::PendingApproval,
                stateHistory: [WorkflowState::Received, WorkflowState::PendingApproval],
                responseText: 'draft',
                runId: $runId,
            ));
        });
    }

    public function test_container_resolves_run_workflow(): void
    {
        $this->assertInstanceOf(RunWorkflow::class, app(RunWorkflow::class));
    }

    public function test_rejects_missing_run(): void
    {
        $this->expectException(RuntimeException::class);

        app(RunWorkflow::class)->handle(999999, $this->officer()->id, 'question');
    }

    public function test_rejects_unauthorized_owner(): void
    {
        $owner = $this->officer();
        $intruder = $this->officer();
        $run = $this->makeRun($owner);

        $this->expectException(RuntimeException::class);

        app(RunWorkflow::class)->handle($run->id, $intruder->id, 'question');
    }

    public function test_rejects_non_received_run(): void
    {
        $user = $this->officer();
        $run = $this->makeRun($user);
        WorkflowRun::whereKey($run->id)->update(['current_state' => WorkflowState::PendingApproval->value]);

        $this->expectException(RuntimeException::class);

        app(RunWorkflow::class)->handle($run->id, $user->id, 'question');
    }

    public function test_invokes_orchestrator_for_received_run(): void
    {
        $user = $this->officer();
        $run = $this->makeRun($user);
        $this->mockOrchestrator($run->id);

        $result = app(RunWorkflow::class)->handle($run->id, $user->id, 'question');

        $this->assertSame(WorkflowState::PendingApproval, $result->finalState);
        $this->assertSame($run->id, $result->runId);
    }

    public function test_run_workflow_does_not_write_steps_directly(): void
    {
        $user = $this->officer();
        $run = $this->makeRun($user);
        $this->mockOrchestrator($run->id);

        app(RunWorkflow::class)->handle($run->id, $user->id, 'question');

        $this->assertSame(0, DB::table('workflow_steps')->where('workflow_run_id', $run->id)->count());
        $this->assertSame(
            WorkflowState::Received->value,
            WorkflowRun::find($run->id)->current_state,
        );
    }
}
