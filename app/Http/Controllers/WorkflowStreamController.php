<?php

namespace App\Http\Controllers;

use App\Domain\Copilot\WorkflowState;
use App\Jobs\RunWorkflowJob;
use App\Models\UserBudget;
use App\Models\WorkflowRun;
use App\Models\WorkflowRunEvent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\StreamedResponse;

class WorkflowStreamController extends Controller
{
    private const TERMINAL_STATES = [
        WorkflowState::PendingApproval->value,
        WorkflowState::NeedsInformation->value,
        WorkflowState::Approved->value,
        WorkflowState::Rejected->value,
        WorkflowState::Completed->value,
        WorkflowState::Failed->value,
        WorkflowState::Cancelled->value,
    ];

    public function start(Request $request, WorkflowRun $workflowRun): JsonResponse
    {
        $this->authorizeOwner($workflowRun);

        if ($workflowRun->current_state !== WorkflowState::Received->value || $workflowRun->cancellation_requested_at !== null) {
            return response()->json([
                'message' => 'Workflow run has already been started or cancelled.',
                'run_uuid' => $workflowRun->run_uuid,
                'state' => $workflowRun->current_state,
            ], 409);
        }

        RunWorkflowJob::dispatch(
            $workflowRun->id,
            (int) Auth::id(),
            (string) $workflowRun->serviceCase->situation,
            $request->input('model'),
        );

        return response()->json([
            'run_uuid' => $workflowRun->run_uuid,
            'correlation_id' => $workflowRun->correlation_id,
            'status' => 'accepted',
        ], 202);
    }

    public function stream(Request $request, WorkflowRun $workflowRun): StreamedResponse
    {
        $this->authorizeOwner($workflowRun);

        $cursor = (int) ($request->header('Last-Event-ID') ?? $request->query('last_event_id', 0));

        return response()->stream(function () use ($workflowRun, $cursor): void {
            $lastSequence = $cursor;
            $maxPolls = 120; // ~60s at 500ms interval

            for ($i = 0; $i < $maxPolls; $i++) {
                $events = WorkflowRunEvent::query()
                    ->where('workflow_run_id', $workflowRun->id)
                    ->where('sequence', '>', $lastSequence)
                    ->orderBy('sequence')
                    ->get();

                foreach ($events as $event) {
                    $lastSequence = $event->sequence;
                    $data = json_encode([
                        'sequence' => $event->sequence,
                        'type' => $event->type,
                        'payload' => $event->payload,
                        'created_at' => $event->created_at?->toIso8601String(),
                    ], JSON_UNESCAPED_UNICODE);

                    echo "id: {$event->sequence}\n";
                    echo "event: {$event->type}\n";
                    echo "data: {$data}\n\n";
                }

                if (ob_get_level() > 0) {
                    ob_flush();
                }
                flush();

                $freshState = WorkflowRun::query()->whereKey($workflowRun->id)->value('current_state');
                if (in_array($freshState, self::TERMINAL_STATES, true)) {
                    break;
                }

                if (connection_aborted()) {
                    break;
                }

                usleep(500_000);
            }
        }, 200, [
            'Content-Type' => 'text/event-stream',
            'Cache-Control' => 'no-cache, no-store, must-revalidate',
            'X-Accel-Buffering' => 'no',
        ]);
    }

    public function cancel(WorkflowRun $workflowRun): JsonResponse
    {
        $this->authorizeOwner($workflowRun);

        if ($workflowRun->cancellation_requested_at === null) {
            $workflowRun->cancellation_requested_at = now();
        }

        if ($workflowRun->current_state === WorkflowState::Received->value) {
            $workflowRun->current_state = WorkflowState::Cancelled->value;
            $workflowRun->completed_at = now();

            if ($workflowRun->reserved_tokens > 0) {
                UserBudget::where('user_id', Auth::id())
                    ->where('reserved_tokens', '>=', $workflowRun->reserved_tokens)
                    ->decrement('reserved_tokens', $workflowRun->reserved_tokens);
                $workflowRun->reserved_tokens = 0;
            }
        }

        $workflowRun->save();

        return response()->json([
            'run_uuid' => $workflowRun->run_uuid,
            'state' => $workflowRun->current_state,
            'cancellation_requested' => true,
        ]);
    }

    private function authorizeOwner(WorkflowRun $workflowRun): void
    {
        $workflowRun->loadMissing('serviceCase');

        if ((int) $workflowRun->serviceCase?->user_id !== (int) Auth::id()) {
            abort(403, 'You are not authorized to access this workflow run.');
        }
    }
}
