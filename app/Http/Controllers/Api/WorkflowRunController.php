<?php

namespace App\Http\Controllers\Api;

use App\Application\Copilot\ApproveResponse;
use App\Application\Copilot\RejectResponse;
use App\Http\Controllers\Controller;
use App\Http\Resources\WorkflowRunResource;
use App\Models\WorkflowRun;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use RuntimeException;

class WorkflowRunController extends Controller
{
    public function show(WorkflowRun $run): JsonResponse
    {
        Gate::authorize('view', $run->serviceCase);

        $run->load(['serviceCase', 'steps', 'approvals']);

        return WorkflowRunResource::make($run)
            ->response()
            ->header('X-Correlation-Id', (string) $run->correlation_id);
    }

    public function approve(Request $request, WorkflowRun $run, ApproveResponse $approve): JsonResponse
    {
        Gate::authorize('approve', $run);

        return $this->dispatchApproval($request, $run, $approve, null);
    }

    public function editAndApprove(Request $request, WorkflowRun $run, ApproveResponse $approve): JsonResponse
    {
        $data = $request->validate([
            'content' => ['required', 'string', 'min:20'],
        ]);

        Gate::authorize('approve', $run);

        return $this->dispatchApproval($request, $run, $approve, $data['content']);
    }

    public function reject(Request $request, WorkflowRun $run, RejectResponse $reject): JsonResponse
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'min:5'],
        ]);

        Gate::authorize('reject', $run);

        try {
            $reject->handle($run->id, $request->user()->id, $data['reason']);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return WorkflowRunResource::make($run->fresh(['steps', 'approvals']))
            ->response()
            ->setStatusCode(200)
            ->header('X-Correlation-Id', (string) $run->correlation_id);
    }

    private function dispatchApproval(Request $request, WorkflowRun $run, ApproveResponse $approve, ?string $editedContent): JsonResponse
    {
        try {
            $approve->handle($run->id, $request->user()->id, $editedContent);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return WorkflowRunResource::make($run->fresh(['steps', 'approvals']))
            ->response()
            ->setStatusCode(200)
            ->header('X-Correlation-Id', (string) $run->correlation_id);
    }
}
