<?php

namespace App\Http\Controllers\Api;

use App\Application\Copilot\Retrieval\RetrieveKnowledge;
use App\Http\Controllers\Controller;
use App\Models\ServiceCase;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class RetrievalController extends Controller
{
    public function search(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', ServiceCase::class);

        $data = $request->validate([
            'query' => ['required', 'string', 'min:3'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:20'],
        ]);

        $outcome = app(RetrieveKnowledge::class)->handle($request->user()->id, $data['query'], $data['limit'] ?? 5);

        return response()->json([
            'retrieval_mode' => $outcome->retrievalMode,
            'retrieval_reason' => $outcome->retrievalReason,
            'sufficient_evidence' => $outcome->sufficientEvidence,
            'potential_conflicts' => $outcome->potentialConflicts,
            'chunks' => array_map(static fn ($chunk) => [
                'id' => $chunk->id,
                'content' => $chunk->content,
                'document_id' => $chunk->documentId,
                'document_version_id' => $chunk->documentVersionId,
                'filename' => $chunk->filename,
                'page_number' => $chunk->pageNumber,
                'section' => $chunk->section,
                'clause' => $chunk->clause,
                'rrf_score' => $chunk->rrfScore,
                'rank' => $chunk->rank,
                'sources' => $chunk->sources,
            ], $outcome->chunks),
        ]);
    }
}
