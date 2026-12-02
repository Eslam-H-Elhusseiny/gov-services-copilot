<?php

namespace Tests\Feature\Workflow;

use App\Application\Copilot\Contracts\CaseRepository;
use App\Application\Copilot\Workflow\RunWorkflow;
use App\Domain\Copilot\WorkflowState;
use App\Models\User;
use App\Models\WorkflowRun;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MaxStepsTest extends TestCase
{
    use RefreshDatabase;

    private function officer(): User
    {
        return User::factory()->create(['role' => 'officer']);
    }

    public function test_max_steps_exceeded_fails_run(): void
    {
        $user = $this->officer();
        app(CaseRepository::class)->createConsultation($user->id, 'Title', 'Situation', 'reasoning', 'GSC-CORR-M14');
        $run = WorkflowRun::latest('id')->first();

        config(['copilot.workflow.max_steps' => 0]);

        $result = app(RunWorkflow::class)->handle($run->id, $user->id, 'What is required for a business license?');

        $this->assertSame(WorkflowState::Failed, $result->finalState);
        $this->assertStringContainsString('Maximum workflow step limit exceeded', (string) $result->error);
    }

    public function test_below_limit_does_not_trigger_max_steps(): void
    {
        $user = $this->officer();
        app(CaseRepository::class)->createConsultation($user->id, 'Title', 'Situation', 'reasoning', 'GSC-CORR-M14');
        $run = WorkflowRun::latest('id')->first();

        config(['copilot.workflow.max_steps' => 20]);

        $result = app(RunWorkflow::class)->handle($run->id, $user->id, 'What is required for a business license?');

        $this->assertStringNotContainsString('Maximum workflow step limit exceeded', (string) $result->error);
    }
}
