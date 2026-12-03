<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Application\Copilot\Contracts\CaseRepository;
use App\Domain\Copilot\WorkflowState;
use App\Models\ServiceCase;
use App\Models\User;
use App\Models\WorkflowRun;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CorrelationIdHeaderTest extends TestCase
{
    use RefreshDatabase;

    public function test_run_show_returns_correlation_id_header(): void
    {
        $officer = User::factory()->create(['role' => 'officer']);

        $caseId = app(CaseRepository::class)->createConsultation(
            $officer->id,
            'Case title',
            'Situation text',
            'reasoning',
            'GSC-CORR-HEADER1',
        );

        $run = WorkflowRun::first();
        $run->update(['current_state' => WorkflowState::PendingApproval->value, 'draft_response' => 'Draft']);

        $this->actingAs($officer)
            ->getJson('/api/workflow-runs/'.$run->id)
            ->assertStatus(200)
            ->assertHeader('X-Correlation-Id', 'GSC-CORR-HEADER1');
    }

    public function test_case_show_returns_latest_run_correlation_id_header(): void
    {
        $officer = User::factory()->create(['role' => 'officer']);

        $caseId = app(CaseRepository::class)->createConsultation(
            $officer->id,
            'Case title',
            'Situation text',
            'reasoning',
            'GSC-CORR-HEADER2',
        );

        $case = ServiceCase::with('workflowRuns')->findOrFail($caseId);

        $this->actingAs($officer)
            ->getJson('/api/cases/'.$case->id)
            ->assertStatus(200)
            ->assertHeader('X-Correlation-Id', 'GSC-CORR-HEADER2');
    }
}
