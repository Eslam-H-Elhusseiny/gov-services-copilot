<?php

namespace App\Application\Copilot\Document\Contracts;

use App\Domain\Copilot\Document\TextChunk;

interface DocumentRepository
{
    /**
     * Create (or find) the logical document and a new version in one transaction.
     *
     * @return array{document_id: int, version_id: int}
     */
    public function createDocumentVersion(
        int $userId,
        string $filename,
        string $contentHash,
        string $relativePath
    ): array;

    /**
     * @return array{id: int, document_id: int, file_path: string, status: string}|null
     */
    public function findVersion(int $versionId): ?array;

    public function saveChunk(int $versionId, TextChunk $chunk): int;

    public function clearChunks(int $versionId): void;

    /**
     * @param  array<int, int>  $ids
     * @return array<int, array<string, mixed>>
     */
    public function findChunksByIds(array $ids): array;

    public function updateStatus(
        int $versionId,
        string $status,
        ?string $failure = null,
        ?int $chunkCount = null,
        bool $indexed = false
    ): void;

    /**
     * Atomically transition an archivable version to "archived" and record an
     * ARCHIVE_DOCUMENT audit entry. Returns false when the version was not in an
     * archivable state (already archived, processing, or otherwise ineligible).
     */
    public function archiveVersion(int $versionId, int $adminId): bool;

    /**
     * Delete the Qdrant vectors for a version's chunks without deleting the
     * document_chunks rows. Idempotent; propagates vector failures.
     */
    public function deleteVectorsForVersion(int $versionId): void;

    /**
     * Atomically claim a pending|failed version for processing. Returns false when
     * the version is not claimable (archived, processing, indexed).
     */
    public function claimForProcessing(int $versionId): bool;

    /**
     * Atomically finalize a processing version as indexed. Returns false when the
     * version is no longer processing (e.g. archived concurrently).
     */
    public function finalizeIfProcessing(int $versionId, int $chunkCount): bool;

    /**
     * Atomically mark a processing version as failed. Returns false when the
     * version is no longer processing (e.g. archived concurrently).
     */
    public function failIfProcessing(int $versionId, string $failure): bool;
}
