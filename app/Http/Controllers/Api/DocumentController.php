<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Document;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class DocumentController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', Document::class);

        $documents = Document::query()
            ->with(['versions' => fn ($query) => $query->orderByDesc('created_at')])
            ->orderByDesc('updated_at')
            ->paginate(perPage: min(max((int) $request->integer('per_page', 15), 1), 50));

        return response()->json([
            'data' => $documents->map(fn (Document $document) => $this->serialize($document))->values(),
            'meta' => [
                'current_page' => $documents->currentPage(),
                'last_page' => $documents->lastPage(),
                'per_page' => $documents->perPage(),
                'total' => $documents->total(),
            ],
        ]);
    }

    public function status(Document $document): JsonResponse
    {
        Gate::authorize('viewAny', Document::class);

        $document->load(['versions' => fn ($query) => $query->orderByDesc('created_at')]);

        return response()->json($this->serialize($document));
    }

    /**
     * @return array<string, mixed>
     */
    private function serialize(Document $document): array
    {
        $latest = $document->versions->first();

        return [
            'id' => $document->id,
            'filename' => $document->filename,
            'created_at' => $document->created_at?->toIso8601String(),
            'updated_at' => $document->updated_at?->toIso8601String(),
            'latest_version' => $latest ? [
                'id' => $latest->id,
                'version_label' => $latest->version_label,
                'status' => $latest->status,
                'chunk_count' => $latest->chunk_count,
                'failure_details' => $latest->failure_details,
                'indexed_at' => $latest->indexed_at?->toIso8601String(),
                'created_at' => $latest->created_at?->toIso8601String(),
            ] : null,
        ];
    }
}
