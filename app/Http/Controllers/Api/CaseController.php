<?php

namespace App\Http\Controllers\Api;

use App\Application\Copilot\DeleteCase;
use App\Application\Copilot\SubmitConsultation;
use App\Application\Copilot\Workflow\RunWorkflow;
use App\Http\Controllers\Controller;
use App\Http\Resources\ServiceCaseResource;
use App\Http\Resources\WorkflowRunResource;
use App\Models\ServiceCase;
use App\Models\WorkflowRun;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use RuntimeException;

class CaseController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = ServiceCase::query()->withCount('messages');

        if (! $request->user()->isAdmin()) {
            $query->where('user_id', $request->user()->id);
        }

        $cases = $query->orderByDesc('updated_at')->paginate(
            perPage: min(max((int) $request->integer('per_page', 15), 1), 50),
        );

        return ServiceCaseResource::collection($cases)->response();
    }

    public function store(Request $request, SubmitConsultation $submit): JsonResponse
    {
        $data = $request->validate([
            'situation' => ['required', 'string', 'min:10'],
            'model' => ['nullable', 'string'],
        ]);

        Gate::authorize('create', ServiceCase::class);

        $model = $data['model'] ?? 'reasoning';

        try {
            $caseId = $submit->handle($request->user()->id, $data['situation'], $model);

            $workflowRun = WorkflowRun::where('case_id', $caseId)->latest('id')->firstOrFail();

            app(RunWorkflow::class)->handle($workflowRun->id, $request->user()->id, $data['situation'], $model);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $case = ServiceCase::withCount('messages')->findOrFail($caseId);

        $payload = ServiceCaseResource::make($case)->resolve();

        $payload['workflow'] = WorkflowRunResource::make($workflowRun->fresh())->resolve();

        return response()->json($payload, 201)
            ->header('X-Correlation-Id', (string) $workflowRun->correlation_id);
    }

    public function show(ServiceCase $case): JsonResponse
    {
        Gate::authorize('view', $case);

        $case->load(['messages', 'workflowRuns.approvals', 'workflowRuns.steps']);

        $response = ServiceCaseResource::make($case)->response();

        $correlationId = $case->workflowRuns->first()?->correlation_id;

        if ($correlationId !== null && $correlationId !== '') {
            $response->header('X-Correlation-Id', (string) $correlationId);
        }

        return $response;
    }

    public function destroy(Request $request, ServiceCase $case, DeleteCase $delete): JsonResponse
    {
        Gate::authorize('delete', $case);

        $delete->handle($case->id, $request->user()->id);

        return response()->json(['message' => 'Consultation deleted.']);
    }
}
