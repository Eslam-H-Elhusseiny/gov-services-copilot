<?php

namespace Tests\Feature\Document;

use App\Domain\Copilot\Vector\VectorIndex;
use App\Domain\Copilot\Vector\VectorPoint;
use App\Infrastructure\Copilot\Document\EloquentDocumentRepository;
use App\Models\Document;
use App\Models\DocumentChunk;
use App\Models\DocumentVersion;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class IngestDocumentTest extends TestCase
{
    use RefreshDatabase;

    public function test_clear_chunks_deletes_mysql_even_when_qdrant_fails(): void
    {
        $user = User::create(['name' => 'U', 'email' => 'u@test.gov', 'password' => 'x', 'role' => 'officer']);
        $document = Document::create(['filename' => 'x.pdf']);
        $version = DocumentVersion::forceCreate([
            'document_id' => $document->id,
            'version_label' => 'v1',
            'content_hash' => 'h',
            'file_path' => 'documents/x.pdf',
            'uploaded_by' => $user->id,
            'status' => 'indexed',
            'created_at' => now(),
        ]);
        DocumentChunk::create(['document_version_id' => $version->id, 'chunk_index' => 0, 'content' => 'a', 'created_at' => now()]);
        DocumentChunk::create(['document_version_id' => $version->id, 'chunk_index' => 1, 'content' => 'b', 'created_at' => now()]);

        $vectors = new class implements VectorIndex
        {
            public function ensureCollection(): void {}

            public function upsert(VectorPoint $point): void {}

            public function delete(int $pointId): void
            {
                throw new \RuntimeException('qdrant down');
            }

            public function search(array $vector, int $limit = 5): array
            {
                return [];
            }

            public function isReady(): bool
            {
                return false;
            }
        };

        $repo = new EloquentDocumentRepository($vectors);
        $repo->clearChunks($version->id);
        $repo->clearChunks($version->id);

        $this->assertSame(0, DocumentChunk::where('document_version_id', $version->id)->count());
    }
}
