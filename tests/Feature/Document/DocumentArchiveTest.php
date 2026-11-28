<?php

namespace Tests\Feature\Document;

use App\Application\Copilot\Document\ArchiveDocument;
use App\Application\Copilot\Document\Contracts\DocumentRepository;
use App\Application\Copilot\Document\IngestDocument;
use App\Domain\Copilot\Document\DocumentParser;
use App\Domain\Copilot\Document\ParsedDocument;
use App\Domain\Copilot\Document\TextChunker;
use App\Domain\Copilot\Document\TextCleaner;
use App\Domain\Copilot\Embedding\EmbeddingProvider;
use App\Domain\Copilot\Embedding\EmbeddingResult;
use App\Domain\Copilot\Vector\VectorIndex;
use App\Domain\Copilot\Vector\VectorPoint;
use App\Jobs\ProcessDocumentJob;
use App\Livewire\CopilotChat;
use App\Models\AuditLog;
use App\Models\Document;
use App\Models\DocumentChunk;
use App\Models\DocumentVersion;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Mockery;
use RuntimeException;
use Tests\TestCase;
use Throwable;

class DocumentArchiveTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['role' => 'admin']);
    }

    private function officer(): User
    {
        return User::factory()->create(['role' => 'officer']);
    }

    private function makeVersion(string $status, bool $withChunk = false): DocumentVersion
    {
        $user = $this->officer();
        $document = Document::create(['filename' => 'law-'.uniqid().'.pdf']);

        $version = DocumentVersion::forceCreate([
            'document_id' => $document->id,
            'version_label' => 'v1',
            'content_hash' => 'hash-'.uniqid(),
            'file_path' => 'documents/law.pdf',
            'uploaded_by' => $user->id,
            'status' => $status,
            'created_at' => now(),
        ]);

        if ($withChunk) {
            DocumentChunk::create([
                'document_version_id' => $version->id,
                'chunk_index' => 0,
                'content' => 'some regulatory text',
                'created_at' => now(),
            ]);
        }

        return $version;
    }

    private function bindVectors(ArchiveRecordingVectorIndex $vectors): void
    {
        $this->app->instance(VectorIndex::class, $vectors);
    }

    public function test_admin_successfully_archives_indexed_version(): void
    {
        Storage::fake('local');
        Queue::fake();
        $vectors = new ArchiveRecordingVectorIndex;
        $this->bindVectors($vectors);

        $version = $this->makeVersion('indexed', withChunk: true);
        $admin = $this->admin();

        Livewire::actingAs($admin)
            ->test(CopilotChat::class)
            ->call('archiveDocument', $version->id)
            ->assertHasNoErrors();

        $this->assertSame('archived', $version->fresh()->status);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'ARCHIVE_DOCUMENT',
            'user_id' => $admin->id,
            'subject_id' => $version->document_id,
        ]);
        $this->assertSame([(int) DocumentChunk::first()->id], $vectors->deleted);
    }

    public function test_non_admin_cannot_archive(): void
    {
        Storage::fake('local');
        Queue::fake();
        $vectors = new ArchiveRecordingVectorIndex;
        $this->bindVectors($vectors);

        $version = $this->makeVersion('indexed', withChunk: true);

        Livewire::actingAs($this->officer())
            ->test(CopilotChat::class)
            ->call('archiveDocument', $version->id);

        $this->assertSame('indexed', $version->fresh()->status);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'ARCHIVE_DOCUMENT']);
        $this->assertSame([], $vectors->deleted);
    }

    public function test_processing_version_cannot_be_archived(): void
    {
        Storage::fake('local');
        Queue::fake();
        $vectors = new ArchiveRecordingVectorIndex;
        $this->bindVectors($vectors);

        $version = $this->makeVersion('processing');

        Livewire::actingAs($this->admin())
            ->test(CopilotChat::class)
            ->call('archiveDocument', $version->id);

        $this->assertSame('processing', $version->fresh()->status);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'ARCHIVE_DOCUMENT']);
    }

    public function test_repeated_archive_is_idempotent_single_audit(): void
    {
        Storage::fake('local');
        Queue::fake();
        $vectors = new ArchiveRecordingVectorIndex;
        $this->bindVectors($vectors);

        $version = $this->makeVersion('indexed', withChunk: true);
        $admin = $this->admin();

        $component = Livewire::actingAs($admin)->test(CopilotChat::class);
        $component->call('archiveDocument', $version->id);
        $component->call('archiveDocument', $version->id);

        $this->assertSame('archived', $version->fresh()->status);
        $this->assertSame(1, AuditLog::where('action', 'ARCHIVE_DOCUMENT')->count());
        $this->assertSame(2, $vectors->deleteAttempts);
    }

    public function test_original_file_remains_present(): void
    {
        Storage::fake('local');
        Queue::fake();
        $this->bindVectors(new ArchiveRecordingVectorIndex);

        $version = $this->makeVersion('indexed');
        Storage::disk('local')->put($version->file_path, 'original-bytes');

        app(ArchiveDocument::class)->handle($version->id, $this->admin()->id);

        $this->assertTrue(Storage::disk('local')->exists($version->file_path));
    }

    public function test_chunk_records_remain_present(): void
    {
        Storage::fake('local');
        Queue::fake();
        $this->bindVectors(new ArchiveRecordingVectorIndex);

        $version = $this->makeVersion('indexed', withChunk: true);
        $chunkId = DocumentChunk::first()->id;

        app(ArchiveDocument::class)->handle($version->id, $this->admin()->id);

        $this->assertDatabaseHas('document_chunks', ['id' => $chunkId, 'document_version_id' => $version->id]);
    }

    public function test_qdrant_vectors_are_deleted(): void
    {
        Storage::fake('local');
        Queue::fake();
        $vectors = new ArchiveRecordingVectorIndex;
        $this->bindVectors($vectors);

        $version = $this->makeVersion('indexed', withChunk: true);
        $chunkId = DocumentChunk::first()->id;

        app(ArchiveDocument::class)->handle($version->id, $this->admin()->id);

        $this->assertSame([$chunkId], $vectors->deleted);
    }

    public function test_qdrant_deletion_failure_is_handled_and_retried(): void
    {
        Storage::fake('local');
        Queue::fake();
        $vectors = new ArchiveRecordingVectorIndex;
        $vectors->throw = new RuntimeException('qdrant down');
        $this->bindVectors($vectors);

        $version = $this->makeVersion('indexed', withChunk: true);
        $admin = $this->admin();

        // The Livewire action must not report success; the version is still archived.
        Livewire::actingAs($admin)
            ->test(CopilotChat::class)
            ->call('archiveDocument', $version->id);

        $this->assertSame('archived', $version->fresh()->status);
        $this->assertSame(1, $vectors->deleteAttempts);
        $this->assertSame(1, AuditLog::where('action', 'ARCHIVE_DOCUMENT')->count());

        // Repeating the archive re-attempts cleanup and surfaces the failure.
        try {
            app(ArchiveDocument::class)->handle($version->id, $admin->id);
            $this->fail('Expected the vector cleanup failure to propagate.');
        } catch (RuntimeException) {
        }

        $this->assertSame(2, $vectors->deleteAttempts);
        $this->assertSame(1, AuditLog::where('action', 'ARCHIVE_DOCUMENT')->count());
    }

    public function test_archived_chunks_are_excluded_from_retrieval(): void
    {
        Storage::fake('local');
        Queue::fake();
        $this->bindVectors(new ArchiveRecordingVectorIndex);

        $version = $this->makeVersion('indexed', withChunk: true);
        $chunkId = DocumentChunk::first()->id;

        app(ArchiveDocument::class)->handle($version->id, $this->admin()->id);

        $rows = app(DocumentRepository::class)->findChunksByIds([$chunkId]);

        $this->assertSame([], $rows);
    }

    public function test_pending_job_does_not_process_archived_version(): void
    {
        Storage::fake('local');
        Queue::fake();
        $vectors = new ArchiveRecordingVectorIndex;
        $this->bindVectors($vectors);

        $version = $this->makeVersion('pending');
        app(ArchiveDocument::class)->handle($version->id, $this->admin()->id);

        $repo = app(DocumentRepository::class);
        $ingest = new IngestDocument(
            $repo,
            Mockery::mock(DocumentParser::class),
            new TextChunker,
            new TextCleaner,
            Mockery::mock(EmbeddingProvider::class),
            $vectors,
            50,
            10,
        );

        (new ProcessDocumentJob($version->id))->handle($ingest);

        $this->assertSame('archived', $version->fresh()->status);
        $this->assertSame([], $vectors->upserts);
        $this->assertSame(0, DocumentChunk::where('document_version_id', $version->id)->count());
    }

    public function test_running_job_cannot_overwrite_archived_or_recreate_vectors(): void
    {
        $repo = Mockery::mock(DocumentRepository::class);
        $repo->shouldReceive('findVersion')->once()->andReturn(['id' => 1, 'document_id' => 1, 'file_path' => 'x', 'status' => 'processing']);
        $repo->shouldReceive('claimForProcessing')->once()->andReturn(true);
        $repo->shouldReceive('clearChunks')->once();
        $repo->shouldReceive('saveChunk')->andReturn(1);
        $repo->shouldReceive('finalizeIfProcessing')->once()->andReturn(false);
        $repo->shouldReceive('deleteVectorsForVersion')->once()->with(1);

        $parser = Mockery::mock(DocumentParser::class);
        $parser->shouldReceive('parse')->once()->andReturn(new ParsedDocument('', [1 => str_repeat('a', 120)]));

        $embeddings = Mockery::mock(EmbeddingProvider::class);
        $embeddings->shouldReceive('embed')->andReturn(new EmbeddingResult('fake', 'fake-model', 3, [0.1, 0.2, 0.3], null));

        $vectors = Mockery::mock(VectorIndex::class);
        $vectors->shouldReceive('upsert');

        $ingest = new IngestDocument($repo, $parser, new TextChunker, new TextCleaner, $embeddings, $vectors, 50, 10);

        $ingest->execute(1);

        Mockery::close();
        $this->assertTrue(true);
    }
}

final class ArchiveRecordingVectorIndex implements VectorIndex
{
    public array $deleted = [];

    public array $upserts = [];

    public int $deleteAttempts = 0;

    public ?Throwable $throw = null;

    public function ensureCollection(): void {}

    public function upsert(VectorPoint $point): void
    {
        if ($this->throw !== null) {
            throw $this->throw;
        }

        $this->upserts[] = $point->id;
    }

    public function delete(int $pointId): void
    {
        $this->deleteAttempts++;

        if ($this->throw !== null) {
            throw $this->throw;
        }

        $this->deleted[] = $pointId;
    }

    public function search(array $vector, int $limit = 5): array
    {
        return [];
    }

    public function isReady(): bool
    {
        return true;
    }
}
