<?php

namespace Tests\Feature\Workflow;

use App\Application\Copilot\Workflow\WorkflowEventPublisher;
use App\Application\Copilot\Workflow\WorkflowOrchestrator;
use App\Domain\Copilot\Llm\LlmMessage;
use App\Domain\Copilot\Llm\LlmProviderException;
use App\Domain\Copilot\Llm\LlmRequest;
use App\Domain\Copilot\Llm\LlmStreamChunk;
use App\Domain\Copilot\WorkflowState;
use App\Infrastructure\Copilot\Llm\GeminiProvider;
use App\Infrastructure\Copilot\Llm\GroqProvider;
use App\Jobs\RunWorkflowJob;
use App\Models\ServiceCase;
use App\Models\User;
use App\Models\WorkflowRun;
use App\Models\WorkflowRunEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class WorkflowStreamingTest extends TestCase
{
    use RefreshDatabase;

    public function test_start_dispatches_job_and_returns_202_and_prevents_duplicate_starts(): void
    {
        Bus::fake();

        $user = User::factory()->create();
        $run = $this->createRunForUser($user, WorkflowState::Received->value);

        $response = $this->actingAs($user)
            ->withSession(['_token' => 'test'])
            ->withHeaders(['X-CSRF-TOKEN' => 'test'])
            ->postJson("/api/workflows/{$run->id}/start");

        $response->assertStatus(202)
            ->assertJson([
                'run_uuid' => $run->run_uuid,
                'correlation_id' => $run->correlation_id,
                'status' => 'accepted',
            ]);

        Bus::assertDispatched(RunWorkflowJob::class, fn (RunWorkflowJob $job) => $job->workflowRunId === $run->id);

        $run->update(['current_state' => WorkflowState::EligibilityCheck->value]);

        $duplicate = $this->actingAs($user)
            ->withSession(['_token' => 'test'])
            ->withHeaders(['X-CSRF-TOKEN' => 'test'])
            ->postJson("/api/workflows/{$run->id}/start");
        $duplicate->assertStatus(409);
    }

    public function test_sse_stream_delivers_events_in_sequence_and_supports_last_event_id_resumption(): void
    {
        $user = User::factory()->create();
        $run = $this->createRunForUser($user, WorkflowState::PendingApproval->value);

        $publisher = app(WorkflowEventPublisher::class);
        $publisher->publish($run->id, 'workflow.started', ['correlation_id' => $run->correlation_id]);
        $publisher->publish($run->id, 'llm.token', ['delta' => 'Hello ', 'correlation_id' => $run->correlation_id]);
        $publisher->publish($run->id, 'workflow.completed', ['state' => 'PENDING_APPROVAL', 'correlation_id' => $run->correlation_id]);

        $response = $this->actingAs($user)
            ->withHeaders(['Last-Event-ID' => '1'])
            ->get("/api/workflows/{$run->id}/stream");

        $response->assertOk();
        $content = $response->streamedContent();

        $this->assertStringNotContainsString('id: 1', $content);
        $this->assertStringContainsString("id: 2\nevent: llm.token", $content);
        $this->assertStringContainsString("id: 3\nevent: workflow.completed", $content);
        $this->assertStringContainsString($run->correlation_id, $content);
    }

    public function test_unauthorized_user_cannot_access_stream_or_cancel_another_officers_run(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $run = $this->createRunForUser($owner, WorkflowState::Received->value);

        $this->actingAs($other)->get("/api/workflows/{$run->id}/stream")->assertStatus(403);
        $this->actingAs($other)
            ->withSession(['_token' => 'test'])
            ->withHeaders(['X-CSRF-TOKEN' => 'test'])
            ->postJson("/api/workflows/{$run->id}/cancel")
            ->assertStatus(403);
    }

    public function test_cancellation_stops_workflow_execution_and_persists_cancelled_event(): void
    {
        $user = User::factory()->create();
        $run = $this->createRunForUser($user, WorkflowState::Received->value);
        $run->update(['cancellation_requested_at' => now()]);

        $orchestrator = app(WorkflowOrchestrator::class);
        $publisher = app(WorkflowEventPublisher::class);

        $result = $orchestrator->runForRun($run, $user->id, 'What are the building permit fees?', null, $publisher);

        $this->assertSame(WorkflowState::Cancelled, $result->finalState);
        $this->assertSame(WorkflowState::Cancelled->value, $run->fresh()->current_state);

        $events = WorkflowRunEvent::where('workflow_run_id', $run->id)->orderBy('sequence')->get();
        $this->assertSame(['workflow.started', 'workflow.cancelled'], $events->pluck('type')->all());
        $this->assertSame($run->correlation_id, $events->last()->payload['correlation_id']);
    }

    public function test_groq_and_gemini_streaming_map_chunks_and_abort_on_cancellation(): void
    {
        $sseBody = "data: {\"choices\":[{\"delta\":{\"content\":\"Hello\"}}]}\n\n"
            ."data: {\"choices\":[{\"delta\":{\"content\":\" world\"},\"finish_reason\":\"stop\"}]}\n\n"
            ."data: [DONE]\n\n";

        Http::fake([
            'api.groq.com/*' => Http::response($sseBody, 200, ['Content-Type' => 'text/event-stream']),
        ]);

        $groq = new GroqProvider([
            'key' => 'test-key',
            'model' => 'openai/gpt-oss-120b',
            'base_uri' => 'https://api.groq.com/openai/v1',
            'timeout' => 10,
        ]);

        $chunks = [];
        $request = new LlmRequest('openai/gpt-oss-120b', [new LlmMessage('user', 'Hi')]);
        $response = $groq->stream($request, static function (LlmStreamChunk $chunk) use (&$chunks): void {
            $chunks[] = $chunk->delta;
        });

        $this->assertSame('Hello world', $response->text);
        $this->assertSame(['Hello', ' world', ''], $chunks);

        // Verify cancellation aborts the stream
        $this->expectException(LlmProviderException::class);
        $this->expectExceptionMessage('Cancelled by client.');
        $groq->stream($request, static function (): void {}, static fn (): bool => true);
    }

    public function test_gemini_streaming_maps_chunks(): void
    {
        $sseBody = "data: {\"candidates\":[{\"content\":{\"parts\":[{\"text\":\"Hi \"}]}}]}\n\n"
            ."data: {\"candidates\":[{\"content\":{\"parts\":[{\"text\":\"there\"}]},\"finishReason\":\"STOP\"}]}\n\n";

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response($sseBody, 200, ['Content-Type' => 'text/event-stream']),
        ]);

        $gemini = new GeminiProvider([
            'key' => 'test-key',
            'model' => 'gemini-3.5-flash-lite',
            'base_uri' => 'https://generativelanguage.googleapis.com/v1beta',
            'timeout' => 10,
        ]);

        $chunks = [];
        $request = new LlmRequest('gemini-3.5-flash-lite', [new LlmMessage('user', 'Hi')]);
        $response = $gemini->stream($request, static function (LlmStreamChunk $chunk) use (&$chunks): void {
            $chunks[] = $chunk->delta;
        });

        $this->assertSame('Hi there', $response->text);
        $this->assertSame(['Hi ', 'there', ''], $chunks);
    }

    private function createRunForUser(User $user, string $state): WorkflowRun
    {
        $case = ServiceCase::create([
            'user_id' => $user->id,
            'title' => 'Test Case',
            'situation' => 'What are the building permit fees?',
            'status' => 'pending_approval',
        ]);

        return WorkflowRun::create([
            'case_id' => $case->id,
            'run_uuid' => (string) Str::uuid(),
            'correlation_id' => 'GSC-CORR-TEST1234',
            'run_type' => 'officer',
            'current_state' => $state,
            'created_at' => now(),
        ]);
    }
}
