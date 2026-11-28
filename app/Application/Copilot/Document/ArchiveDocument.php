<?php

namespace App\Application\Copilot\Document;

use App\Application\Copilot\Document\Contracts\DocumentRepository;

final class ArchiveDocument
{
    public function __construct(private DocumentRepository $repository) {}

    public function handle(int $versionId, int $adminId): void
    {
        $version = $this->repository->findVersion($versionId);

        if ($version === null) {
            throw new CannotArchiveDocumentException('Document version not found.');
        }

        if ($version['status'] === 'processing') {
            throw new CannotArchiveDocumentException('A document that is currently processing cannot be archived.');
        }

        if ($version['status'] === 'archived') {
            // Idempotent repeat: re-attempt vector cleanup only, no new audit row.
            $this->repository->deleteVectorsForVersion($versionId);

            return;
        }

        if (! $this->repository->archiveVersion($versionId, $adminId)) {
            // The version changed state between the read and the atomic claim.
            $latest = $this->repository->findVersion($versionId);

            if ($latest !== null && $latest['status'] === 'archived') {
                $this->repository->deleteVectorsForVersion($versionId);

                return;
            }

            throw new CannotArchiveDocumentException('The document is no longer in an archivable state.');
        }

        // Vector cleanup runs after the DB transition. Failures propagate so the
        // caller never reports a successful archive while vectors remain.
        $this->repository->deleteVectorsForVersion($versionId);
    }
}
