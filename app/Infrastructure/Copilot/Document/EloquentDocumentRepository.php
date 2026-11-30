<?php

namespace App\Infrastructure\Copilot\Document;

use App\Application\Copilot\Document\Contracts\DocumentRepository;
use App\Application\Copilot\Document\DuplicateDocumentException;
use App\Domain\Copilot\Document\TextChunk;
use App\Domain\Copilot\Vector\VectorIndex;
use App\Models\AuditLog;
use App\Models\Document;
use App\Models\DocumentChunk;
use App\Models\DocumentVersion;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Throwable;

final class EloquentDocumentRepository implements DocumentRepository
{
    public function __construct(private VectorIndex $vectors) {}

    public function createDocumentVersion(
        int $userId,
        string $filename,
        string $contentHash,
        string $relativePath
    ): array {
        try {
            return DB::transaction(function () use ($userId, $filename, $contentHash, $relativePath) {
                $document = Document::firstOrCreate(['filename' => $filename]);

                $version = DocumentVersion::create([
                    'document_id' => $document->id,
                    'version_label' => 'v'.($document->versions()->count() + 1),
                    'content_hash' => $contentHash,
                    'file_path' => $relativePath,
                    'uploaded_by' => $userId,
                    'status' => 'pending',
                    'created_at' => now(),
                ]);

                return ['document_id' => $document->id, 'version_id' => $version->id];
            });
        } catch (QueryException $e) {
            if (self::isDuplicateContentHash($e)) {
                throw new DuplicateDocumentException('A document with this content already exists.');
            }

            throw $e;
        }
    }

    public function findVersion(int $versionId): ?array
    {
        $version = DocumentVersion::find($versionId);

        if ($version === null) {
            return null;
        }

        return [
            'id' => $version->id,
            'document_id' => $version->document_id,
            'file_path' => $version->file_path,
            'status' => $version->status,
        ];
    }

    public function saveChunk(int $versionId, TextChunk $chunk): int
    {
        $model = DocumentChunk::create([
            'document_version_id' => $versionId,
            'chunk_index' => $chunk->index,
            'content' => $chunk->content,
            'page_number' => $chunk->pageNumber,
            'section' => $chunk->section,
            'clause' => $chunk->clause,
            'created_at' => now(),
        ]);

        return (int) $model->id;
    }

    public function clearChunks(int $versionId): void
    {
        $ids = DocumentChunk::where('document_version_id', $versionId)->pluck('id')->all();

        if ($ids === []) {
            return;
        }

        // Delete MySQL chunks first so re-ingestion can never duplicate rows,
        // even if Qdrant cleanup fails.
        DocumentChunk::whereIn('id', $ids)->delete();

        foreach ($ids as $id) {
            try {
                $this->vectors->delete((int) $id);
            } catch (Throwable) {
                // Best-effort vector cleanup; MySQL is already clean.
            }
        }
    }

    public function findChunksByIds(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $chunks = DocumentChunk::with('documentVersion.document')
            ->whereIn('id', $ids)
            ->whereHas('documentVersion', fn ($query) => $query->where('status', 'indexed'))
            ->get();

        $result = [];

        foreach ($chunks as $chunk) {
            $version = $chunk->documentVersion;

            $result[] = [
                'id' => (int) $chunk->id,
                'content' => (string) $chunk->content,
                'document_id' => (int) $version->document_id,
                'document_version_id' => (int) $chunk->document_version_id,
                'filename' => (string) $version->document->filename,
                'page_number' => $chunk->page_number,
                'section' => $chunk->section !== null ? substr($chunk->section, 0, 255) : null,
                'clause' => $chunk->clause !== null ? substr($chunk->clause, 0, 255) : null,
            ];
        }

        return $result;
    }

    public function updateStatus(
        int $versionId,
        string $status,
        ?string $failure = null,
        ?int $chunkCount = null,
        bool $indexed = false
    ): void {
        $version = DocumentVersion::find($versionId);

        if ($version === null) {
            return;
        }

        $attributes = ['status' => $status];

        if ($failure !== null) {
            $attributes['failure_details'] = $this->sanitizeFailure($failure);
        }

        if ($chunkCount !== null) {
            $attributes['chunk_count'] = $chunkCount;
        }

        if ($indexed) {
            $attributes['indexed_at'] = now();
            $attributes['failure_details'] = null;
        }

        $version->forceFill($attributes)->save();
    }

    public function archiveVersion(int $versionId, int $adminId): bool
    {
        return DB::transaction(function () use ($versionId, $adminId) {
            $version = DocumentVersion::with('document')->find($versionId);

            if ($version === null) {
                return false;
            }

            $claimed = DocumentVersion::where('id', $versionId)
                ->whereIn('status', ['indexed', 'failed', 'pending'])
                ->update(['status' => 'archived']);

            if ($claimed === 0) {
                return false;
            }

            AuditLog::create([
                'user_id' => $adminId,
                'action' => 'ARCHIVE_DOCUMENT',
                'subject_type' => Document::class,
                'subject_id' => $version->document_id,
                'details' => [
                    'version_id' => $versionId,
                    'filename' => (string) ($version->document?->filename ?? ''),
                ],
                'created_at' => now(),
            ]);

            return true;
        });
    }

    public function deleteVectorsForVersion(int $versionId): void
    {
        $ids = DocumentChunk::where('document_version_id', $versionId)->pluck('id')->all();

        foreach ($ids as $id) {
            $this->vectors->delete((int) $id);
        }
    }

    public function claimForProcessing(int $versionId): bool
    {
        $claimed = DocumentVersion::where('id', $versionId)
            ->whereIn('status', ['pending', 'failed'])
            ->update(['status' => 'processing']);

        return $claimed > 0;
    }

    public function finalizeIfProcessing(int $versionId, int $chunkCount): bool
    {
        $finalized = DocumentVersion::where('id', $versionId)
            ->where('status', 'processing')
            ->update([
                'status' => 'indexed',
                'chunk_count' => $chunkCount,
                'indexed_at' => now(),
                'failure_details' => null,
            ]);

        return $finalized > 0;
    }

    public function failIfProcessing(int $versionId, string $failure): bool
    {
        $failed = DocumentVersion::where('id', $versionId)
            ->where('status', 'processing')
            ->update([
                'status' => 'failed',
                'failure_details' => $this->sanitizeFailure($failure),
            ]);

        return $failed > 0;
    }

    public static function isDuplicateContentHash(QueryException $e): bool
    {
        $code = $e->errorInfo[1] ?? null;

        return $code === 1062 && str_contains($e->getMessage(), 'content_hash');
    }

    private function sanitizeFailure(string $failure): string
    {
        $failure = trim((string) preg_replace('/\s+/', ' ', $failure));
        $failure = mb_scrub($failure, 'UTF-8');

        return mb_substr($failure, 0, 500, 'UTF-8');
    }
}
