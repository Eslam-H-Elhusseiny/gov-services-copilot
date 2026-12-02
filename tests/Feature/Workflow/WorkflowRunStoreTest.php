<?php

namespace Tests\Feature\Workflow;

use App\Application\Copilot\Contracts\CaseRepository;
use App\Application\Copilot\Contracts\WorkflowRunStore;
use App\Domain\Copilot\WorkflowState;
use App\Infrastructure\Copilot\EloquentWorkflowRunStore;
use App\Models\User;
use App\Models\WorkflowRun;
use App\Models\WorkflowStep;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;
use Tests\TestCase;

class WorkflowRunStoreTest extends TestCase
{
    use RefreshDatabase;

    private function store(): WorkflowRunStore
    {
        return app(WorkflowRunStore::class);
    }

    private function officer(): User
    {
        return User::factory()->create(['role' => 'officer']);
    }

    private function makeRun(User $user, string $correlation = 'GSC-CORR-M2'): WorkflowRun
    {
        app(CaseRepository::class)->createConsultation($user->id, 'Title', 'Situation', 'reasoning', $correlation);

        return WorkflowRun::latest('id')->first();
    }

    public function test_container_resolves_store_to_eloquent_implementation(): void
    {
        $this->assertInstanceOf(EloquentWorkflowRunStore::class, $this->store());
    }

    public function test_record_transition_updates_current_state(): void
    {
        $run = $this->makeRun($this->officer());

        $this->store()->recordTransition($run->id, WorkflowState::Received, WorkflowState::EligibilityCheck);

        $this->assertSame(
            WorkflowState::EligibilityCheck->value,
            WorkflowRun::find($run->id)->current_state,
        );
    }

    public function test_record_transition_creates_exactly_one_state_step(): void
    {
        $run = $this->makeRun($this->officer());

        $this->store()->recordTransition($run->id, WorkflowState::Received, WorkflowState::EligibilityCheck);

        $steps = DB::table('workflow_steps')->where('workflow_run_id', $run->id)->get();

        $this->assertCount(1, $steps);
        $this->assertSame(WorkflowStep::TYPE_STATE, $steps[0]->step_type);
        $this->assertSame('RECEIVED → ELIGIBILITY_CHECK', $steps[0]->name);
    }

    public function test_record_transition_is_atomic_on_step_failure(): void
    {
        $run = $this->makeRun($this->officer());

        $fail = false;
        WorkflowStep::creating(function () use (&$fail): void {
            if ($fail) {
                throw new RuntimeException('forced step insert failure');
            }
        });

        $fail = true;

        try {
            $this->store()->recordTransition($run->id, WorkflowState::Received, WorkflowState::EligibilityCheck);
            $this->fail('Expected recordTransition to throw.');
        } catch (RuntimeException) {
            // expected
        } finally {
            $fail = false;
        }

        $this->assertSame(
            WorkflowState::Received->value,
            WorkflowRun::find($run->id)->current_state,
        );
        $this->assertSame(0, DB::table('workflow_steps')->where('workflow_run_id', $run->id)->count());
    }

    public function test_append_step_creates_agent_and_tool_steps_without_changing_state(): void
    {
        $run = $this->makeRun($this->officer());

        $this->store()->recordTransition($run->id, WorkflowState::Received, WorkflowState::EligibilityCheck);
        $this->store()->appendStep($run->id, WorkflowStep::TYPE_AGENT, 'eligibility');
        $this->store()->appendStep($run->id, WorkflowStep::TYPE_TOOL, 'search_regulations', status: 'completed', durationMs: 12);

        $steps = DB::table('workflow_steps')->where('workflow_run_id', $run->id)->get();

        $this->assertCount(3, $steps);
        $this->assertSame(WorkflowStep::TYPE_AGENT, $steps[1]->step_type);
        $this->assertSame(WorkflowStep::TYPE_TOOL, $steps[2]->step_type);
        $this->assertSame(12, (int) $steps[2]->duration_ms);
        $this->assertSame(
            WorkflowState::EligibilityCheck->value,
            WorkflowRun::find($run->id)->current_state,
        );
    }

    public function test_append_step_rejects_invalid_step_types(): void
    {
        $run = $this->makeRun($this->officer());

        $this->expectException(InvalidArgumentException::class);

        $this->store()->appendStep($run->id, WorkflowStep::TYPE_STATE, 'invalid');
    }

    public function test_save_draft_does_not_change_state(): void
    {
        $run = $this->makeRun($this->officer());

        $this->store()->saveDraft($run->id, 'Draft body');

        $fresh = WorkflowRun::find($run->id);
        $this->assertSame('Draft body', $fresh->draft_response);
        $this->assertSame(WorkflowState::Received->value, $fresh->current_state);
    }

    public function test_set_fallback_does_not_change_state_and_records_reason(): void
    {
        $run = $this->makeRun($this->officer());

        $this->store()->setFallback($run->id, 'all providers unavailable', ['provider' => 'groq']);

        $fresh = WorkflowRun::find($run->id);
        $this->assertSame(WorkflowState::Received->value, $fresh->current_state);

        $steps = DB::table('workflow_steps')->where('workflow_run_id', $run->id)->get();
        $this->assertCount(1, $steps);
        $this->assertSame(WorkflowStep::TYPE_TOOL, $steps[0]->step_type);
        $this->assertSame('plain_rag_fallback', $steps[0]->name);

        $output = json_decode($steps[0]->output, true);
        $this->assertTrue($output['is_fallback']);
        $this->assertSame('all providers unavailable', $output['reason']);
        $this->assertSame('groq', $output['provider']);
    }

    public function test_set_fallback_does_not_create_a_state_transition(): void
    {
        $run = $this->makeRun($this->officer());

        $this->store()->setFallback($run->id, 'providers down');

        $this->assertSame(
            0,
            DB::table('workflow_steps')
                ->where('workflow_run_id', $run->id)
                ->where('step_type', WorkflowStep::TYPE_STATE)
                ->count(),
        );
    }

    public function test_record_transition_rejects_invalid_transition(): void
    {
        $run = $this->makeRun($this->officer());

        try {
            $this->store()->recordTransition($run->id, WorkflowState::Received, WorkflowState::Completed);
            $this->fail('Expected invalid transition to throw.');
        } catch (InvalidArgumentException) {
            // expected
        }

        $this->assertSame(WorkflowState::Received->value, WorkflowRun::find($run->id)->current_state);
        $this->assertSame(0, DB::table('workflow_steps')->where('workflow_run_id', $run->id)->count());
    }

    public function test_record_transition_rejects_stale_state_without_overwriting(): void
    {
        $run = $this->makeRun($this->officer());

        $this->store()->recordTransition($run->id, WorkflowState::Received, WorkflowState::EligibilityCheck);

        try {
            // Persisted state is ELIGIBILITY_CHECK, so a transition FROM RECEIVED is stale.
            $this->store()->recordTransition($run->id, WorkflowState::Received, WorkflowState::EligibilityCheck);
            $this->fail('Expected stale state to throw.');
        } catch (RuntimeException) {
            // expected
        }

        $this->assertSame(
            WorkflowState::EligibilityCheck->value,
            WorkflowRun::find($run->id)->current_state,
        );
        $this->assertSame(1, DB::table('workflow_steps')->where('workflow_run_id', $run->id)->count());
    }

    public function test_migration_rollback_refuses_when_state_rows_exist(): void
    {
        $run = $this->makeRun($this->officer());
        $this->store()->recordTransition($run->id, WorkflowState::Received, WorkflowState::EligibilityCheck);

        $this->assertDatabaseHas('workflow_steps', [
            'workflow_run_id' => $run->id,
            'step_type' => WorkflowStep::TYPE_STATE,
        ]);

        $migration = require database_path('migrations/2026_12_01_000001_add_state_step_type_to_workflow_steps_table.php');

        try {
            $migration->down();
            $this->fail('Expected rollback to be blocked.');
        } catch (RuntimeException) {
            // expected
        }

        $this->assertDatabaseHas('workflow_steps', [
            'workflow_run_id' => $run->id,
            'step_type' => WorkflowStep::TYPE_STATE,
            'name' => 'RECEIVED → ELIGIBILITY_CHECK',
        ]);
    }

    public function test_migration_rollback_succeeds_when_no_state_rows_exist(): void
    {
        $this->makeRun($this->officer());

        $this->assertSame(0, DB::table('workflow_steps')->where('step_type', WorkflowStep::TYPE_STATE)->count());

        $migration = require database_path('migrations/2026_12_01_000001_add_state_step_type_to_workflow_steps_table.php');

        $migration->down();

        $this->assertSame(0, DB::table('workflow_steps')->where('step_type', WorkflowStep::TYPE_STATE)->count());
    }

    public function test_transition_on_one_run_does_not_modify_another_run(): void
    {
        $user = $this->officer();
        $runA = $this->makeRun($user, 'GSC-CORR-A');
        $runB = $this->makeRun($user, 'GSC-CORR-B');

        $this->store()->recordTransition($runA->id, WorkflowState::Received, WorkflowState::EligibilityCheck);

        $this->assertSame(WorkflowState::EligibilityCheck->value, WorkflowRun::find($runA->id)->current_state);
        $this->assertSame(WorkflowState::Received->value, WorkflowRun::find($runB->id)->current_state);
    }

    public function test_existing_history_survives_a_later_failed_operation(): void
    {
        $run = $this->makeRun($this->officer());

        $this->store()->recordTransition($run->id, WorkflowState::Received, WorkflowState::EligibilityCheck);

        $fail = false;
        WorkflowStep::creating(function () use (&$fail): void {
            if ($fail) {
                throw new RuntimeException('forced append failure');
            }
        });

        $fail = true;

        try {
            $this->store()->appendStep($run->id, WorkflowStep::TYPE_AGENT, 'procedure');
            $this->fail('Expected appendStep to throw.');
        } catch (RuntimeException) {
            // expected
        } finally {
            $fail = false;
        }

        $this->assertSame(
            WorkflowState::EligibilityCheck->value,
            WorkflowRun::find($run->id)->current_state,
        );

        $steps = DB::table('workflow_steps')->where('workflow_run_id', $run->id)->get();
        $this->assertCount(1, $steps);
        $this->assertSame('RECEIVED → ELIGIBILITY_CHECK', $steps[0]->name);
    }

    public function test_record_transition_with_clarification_persists_both(): void
    {
        $run = $this->makeRun($this->officer());
        DB::table('workflow_runs')->where('id', $run->id)->update(['current_state' => 'NEEDS_INFORMATION']);

        $this->store()->recordTransitionWithClarification(
            $run->id,
            WorkflowState::NeedsInformation,
            WorkflowState::EligibilityCheck,
            'Officer clarification text',
        );

        $this->assertSame(
            WorkflowState::EligibilityCheck->value,
            WorkflowRun::find($run->id)->current_state,
        );

        $steps = WorkflowStep::where('workflow_run_id', $run->id)->get();
        $this->assertTrue($steps->contains(fn ($s) => $s->name === 'NEEDS_INFORMATION → ELIGIBILITY_CHECK'));
        $this->assertTrue($steps->contains(fn ($s) => $s->name === 'officer_clarification'
            && ($s->output['additional_information'] ?? null) === 'Officer clarification text'));
    }

    public function test_record_transition_with_clarification_cas_failure_leaves_no_orphan(): void
    {
        $run = $this->makeRun($this->officer());
        DB::table('workflow_runs')->where('id', $run->id)->update(['current_state' => 'RECEIVED']);

        $beforeSteps = WorkflowStep::where('workflow_run_id', $run->id)->count();

        try {
            $this->store()->recordTransitionWithClarification(
                $run->id,
                WorkflowState::NeedsInformation,
                WorkflowState::EligibilityCheck,
                'Orphan attempt',
            );
            $this->fail('Expected RuntimeException was not thrown.');
        } catch (RuntimeException $e) {
            // expected
        }

        $this->assertSame('RECEIVED', WorkflowRun::find($run->id)->current_state);
        $this->assertSame($beforeSteps, WorkflowStep::where('workflow_run_id', $run->id)->count());
    }

    public function test_record_transition_with_clarification_concurrent_second_throws(): void
    {
        $run = $this->makeRun($this->officer());
        DB::table('workflow_runs')->where('id', $run->id)->update(['current_state' => 'NEEDS_INFORMATION']);

        $this->store()->recordTransitionWithClarification(
            $run->id,
            WorkflowState::NeedsInformation,
            WorkflowState::EligibilityCheck,
            'First clarification',
        );

        $beforeSteps = WorkflowStep::where('workflow_run_id', $run->id)->count();

        try {
            $this->store()->recordTransitionWithClarification(
                $run->id,
                WorkflowState::NeedsInformation,
                WorkflowState::EligibilityCheck,
                'Second concurrent clarification',
            );
            $this->fail('Expected RuntimeException was not thrown.');
        } catch (RuntimeException $e) {
            // expected
        }

        $this->assertSame($beforeSteps, WorkflowStep::where('workflow_run_id', $run->id)->count());
    }
}
