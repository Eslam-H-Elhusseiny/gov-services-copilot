<?php

namespace App\Application\Copilot\Document;

use App\Application\Copilot\Document\Contracts\DocumentRepository;
use App\Domain\Copilot\Document\DocumentParser;
use App\Domain\Copilot\Document\TextChunker;
use App\Domain\Copilot\Document\TextCleaner;
use App\Domain\Copilot\Embedding\EmbeddingException;
use App\Domain\Copilot\Embedding\EmbeddingProvider;
use App\Domain\Copilot\Vector\VectorException;
use App\Domain\Copilot\Vector\VectorIndex;
use App\Domain\Copilot\Vector\VectorPoint;
use RuntimeException;
use Throwable;

final class IngestDocument
{
    public function __construct(
        private DocumentRepository $repository,
        private DocumentParser $parser,
        private TextChunker $chunker,
        private TextCleaner $cleaner,
        private EmbeddingProvider $embeddings,
        private VectorIndex $vectors,
        private int $chunkSize,
        private int $chunkOverlap,
    ) {}

    public function execute(int $versionId): void
    {
        $version = $this->repository->findVersion($versionId);

        if ($version === null) {
            throw new RuntimeException('Document version not found.');
        }

        // Atomically claim pending|failed versions. Archived, processing, and
        // already-indexed versions are left untouched (archived can never be
        // reprocessed, and a running job cannot be double-claimed).
        if (! $this->repository->claimForProcessing($versionId)) {
            return;
        }

        $this->repository->clearChunks($versionId);

        try {
            $parsed = $this->cleaner->cleanParsed($this->parser->parse($version['file_path']));
            $chunks = $this->chunker->chunk($parsed, $this->chunkSize, $this->chunkOverlap);
        } catch (Throwable $e) {
            $this->markFailed($versionId, $e->getMessage() ?? 'Document processing failed.');

            return;
        }

        if ($chunks === []) {
            $this->markFailed($versionId, 'No extractable text');

            return;
        }

        try {
            foreach ($chunks as $chunk) {
                $chunk = $this->cleaner->cleanChunk($chunk);
                $chunkId = $this->repository->saveChunk($versionId, $chunk);
                $embedding = $this->embeddings->embed($chunk->content);

                $this->vectors->upsert(new VectorPoint(
                    $chunkId,
                    $embedding->vector,
                    [
                        'document_version_id' => $versionId,
                        'document_id' => $version['document_id'],
                        'chunk_id' => $chunkId,
                        'page_number' => $chunk->pageNumber,
                        'section' => $chunk->section !== null ? substr($chunk->section, 0, 255) : null,
                        'clause' => $chunk->clause !== null ? substr($chunk->clause, 0, 255) : null,
                        'source_filename' => $version['filename'] ?? null,
                    ],
                ));
            }
        } catch (Throwable $e) {
            $this->markFailed($versionId, $e->getMessage() ?? 'Document processing failed.');

            if ($e instanceof EmbeddingException || $e instanceof VectorException) {
                if (! $e->retryable) {
                    return;
                }
            }

            throw $e;
        }

        if (! $this->repository->finalizeIfProcessing($versionId, count($chunks))) {
            // The version was archived (or is no longer processing) while this job
            // ran. Remove the vectors created this run, strictly scoped to this
            // version's chunk ids. Cleanup failures propagate (not swallowed).
            $this->repository->deleteVectorsForVersion($versionId);

            return;
        }
    }

    private function markFailed(int $versionId, string $message): void
    {
        try {
            $this->repository->failIfProcessing($versionId, $this->sanitize($message));
        } catch (Throwable) {
            // A secondary status-update failure must not mask the original exception.
        }
    }

    private function sanitize(string $message): string
    {
        $message = trim((string) preg_replace('/\s+/', ' ', $message));
        $message = mb_scrub($message, 'UTF-8');

        return mb_substr($message, 0, 500, 'UTF-8');
    }
}
