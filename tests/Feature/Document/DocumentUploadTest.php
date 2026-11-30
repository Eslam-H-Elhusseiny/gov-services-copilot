<?php

namespace Tests\Feature\Document;

use App\Application\Copilot\Document\Contracts\DocumentRepository;
use App\Domain\Copilot\Document\TextChunk;
use App\Jobs\ProcessDocumentJob;
use App\Models\Document;
use App\Models\DocumentVersion;
use App\Models\User;
use Illuminate\Bus\Dispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use PhpOffice\PhpWord\IOFactory;
use PhpOffice\PhpWord\PhpWord;
use Tests\TestCase;

class DocumentUploadTest extends TestCase
{
    use RefreshDatabase;

    private const PDF = "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF";

    private function admin(): User
    {
        return User::factory()->create(['role' => 'admin']);
    }

    private function officer(): User
    {
        return User::factory()->create(['role' => 'officer']);
    }

    private function pdf(string $name = 'doc.pdf'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, self::PDF, 'application/pdf');
    }

    private function docx(): UploadedFile
    {
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.uniqid('gsc', true).'.docx';
        $phpWord = new PhpWord;
        $phpWord->addSection()->addText('hello');
        IOFactory::createWriter($phpWord, 'Word2007')->save($path);
        $file = UploadedFile::fake()->createWithContent('doc.docx', file_get_contents($path), 'application/vnd.openxmlformats-officedocument.wordprocessingml.document');
        @unlink($path);

        return $file;
    }

    public function test_obsolete_standalone_upload_route_is_removed(): void
    {
        $this->actingAs($this->admin())->get('/documents/upload')->assertNotFound();
    }

    public function test_upload_button_is_enabled_when_file_selected(): void
    {
        $html = Livewire::actingAs($this->admin())
            ->test('document-upload')
            ->set('files', [$this->pdf()])
            ->html();

        $this->assertDoesNotMatchRegularExpression('/<button[^>]*\sdisabled[\s>]/', $html);
    }

    public function test_loading_is_tied_to_the_upload_action(): void
    {
        Livewire::actingAs($this->admin())
            ->test('document-upload')
            ->assertSee('wire:target="submitUpload"', escape: false)
            ->assertSee('wire:loading', escape: false);
    }

    public function test_admin_can_upload_valid_pdf(): void
    {
        Storage::fake('local');
        Queue::fake();

        Livewire::actingAs($this->admin())
            ->test('document-upload')
            ->set('files', [$this->pdf()])
            ->call('submitUpload')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('document_versions', ['status' => 'pending']);
        $this->assertCount(1, Storage::disk('local')->files('documents'));
    }

    public function test_admin_can_upload_valid_docx(): void
    {
        Storage::fake('local');
        Queue::fake();

        Livewire::actingAs($this->admin())
            ->test('document-upload')
            ->set('files', [$this->docx()])
            ->call('submitUpload')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('document_versions', ['status' => 'pending']);
    }

    public function test_invalid_extension_is_rejected(): void
    {
        Storage::fake('local');
        Queue::fake();

        $component = Livewire::actingAs($this->admin())
            ->test('document-upload')
            ->set('files', [UploadedFile::fake()->createWithContent('doc.txt', 'plain', 'text/plain')])
            ->call('submitUpload')
            ->assertHasNoErrors();

        $results = $component->get('results');
        $this->assertCount(1, $results);
        $this->assertSame('error', $results[0]['type']);

        $this->assertCount(0, Storage::disk('local')->files('documents'));
        Queue::assertNothingPushed();
    }

    public function test_oversized_file_is_rejected(): void
    {
        Storage::fake('local');
        Queue::fake();

        // Lower the configured limit so the size check is exercised without a
        // 20 MB fake payload (which Livewire's test harness will not accept).
        config(['documents.max_upload_kb' => 1]);

        $big = UploadedFile::fake()->createWithContent('big.pdf', str_repeat('a', 2 * 1024), 'application/pdf');

        $component = Livewire::actingAs($this->admin())
            ->test('document-upload')
            ->set('files', [$big])
            ->call('submitUpload')
            ->assertHasNoErrors();

        $results = $component->get('results');
        $this->assertCount(1, $results);
        $this->assertSame('error', $results[0]['type']);

        $this->assertCount(0, Storage::disk('local')->files('documents'));
        Queue::assertNothingPushed();
    }

    public function test_duplicate_content_hash_deletes_only_new_file(): void
    {
        Storage::fake('local');
        Queue::fake();
        $admin = $this->admin();

        Livewire::actingAs($admin)->test('document-upload')->set('files', [$this->pdf()])->call('submitUpload');
        Livewire::actingAs($admin)->test('document-upload')->set('files', [$this->pdf()])->call('submitUpload');

        $this->assertSame(1, DocumentVersion::count());
        $this->assertCount(1, Storage::disk('local')->files('documents'));
    }

    public function test_unexpected_failure_deletes_new_file(): void
    {
        Storage::fake('local');
        Queue::fake();
        $this->app->instance(DocumentRepository::class, new FailingUploadRepository);

        Livewire::actingAs($this->admin())
            ->test('document-upload')
            ->set('files', [$this->pdf()])
            ->call('submitUpload');

        $this->assertCount(0, Storage::disk('local')->files('documents'));
        Queue::assertNothingPushed();
    }

    public function test_successful_upload_dispatches_job_with_version_id(): void
    {
        Storage::fake('local');
        Queue::fake();

        Livewire::actingAs($this->admin())
            ->test('document-upload')
            ->set('files', [$this->pdf()])
            ->call('submitUpload');

        $version = DocumentVersion::first();

        Queue::assertPushed(ProcessDocumentJob::class, fn (ProcessDocumentJob $job) => $job->versionId === $version->id);
    }

    public function test_officer_cannot_invoke_upload_action(): void
    {
        Storage::fake('local');
        Queue::fake();

        try {
            Livewire::actingAs($this->officer())
                ->test('document-upload')
                ->set('files', [$this->pdf()])
                ->call('submitUpload');
        } catch (\Throwable) {
            // Authorization (or Livewire render) error — the action is blocked.
        }

        Queue::assertNothingPushed();
        $this->assertSame(0, DocumentVersion::count());
        $this->assertCount(0, Storage::disk('local')->files('documents'));
    }

    public function test_stored_path_is_private_and_uuid_based(): void
    {
        Storage::fake('local');
        Queue::fake();

        Livewire::actingAs($this->admin())
            ->test('document-upload')
            ->set('files', [$this->pdf()])
            ->call('submitUpload');

        $path = DocumentVersion::first()->file_path;

        $this->assertMatchesRegularExpression('#^documents/[0-9a-f-]{36}\.pdf$#', $path);
        $this->assertTrue(Storage::disk('local')->exists($path));
    }

    public function test_original_filename_preserved_safely(): void
    {
        Storage::fake('local');
        Queue::fake();

        Livewire::actingAs($this->admin())
            ->test('document-upload')
            ->set('files', [$this->pdf('law.pdf')])
            ->call('submitUpload');

        $this->assertSame('law.pdf', Document::first()->filename);
    }

    public function test_multiple_valid_files_create_one_version_and_job_each(): void
    {
        Storage::fake('local');
        Queue::fake();

        $one = UploadedFile::fake()->createWithContent('one.pdf', self::PDF.'one', 'application/pdf');
        $two = UploadedFile::fake()->createWithContent('two.pdf', self::PDF.'two', 'application/pdf');

        Livewire::actingAs($this->admin())
            ->test('document-upload')
            ->set('files', [$one, $two, $this->docx()])
            ->call('submitUpload')
            ->assertHasNoErrors();

        $this->assertSame(3, DocumentVersion::count());
        $this->assertSame(3, Document::count());
        $this->assertCount(3, Storage::disk('local')->files('documents'));
        Queue::assertPushed(ProcessDocumentJob::class, 3);
    }

    public function test_mixed_valid_and_invalid_files_processes_valid_ones(): void
    {
        Storage::fake('local');
        Queue::fake();

        $component = Livewire::actingAs($this->admin())
            ->test('document-upload')
            ->set('files', [
                $this->pdf('good.pdf'),
                UploadedFile::fake()->createWithContent('bad.txt', 'plain', 'text/plain'),
            ])
            ->call('submitUpload');

        // The valid file is processed; the invalid one is rejected individually.
        $this->assertSame(1, DocumentVersion::count());
        $this->assertCount(1, Storage::disk('local')->files('documents'));
        Queue::assertPushed(ProcessDocumentJob::class, 1);

        $results = $component->get('results');
        $this->assertCount(2, $results);
        $this->assertSame('success', $results[0]['type']);
        $this->assertSame('error', $results[1]['type']);
    }

    public function test_duplicate_files_in_same_batch_are_not_double_ingested(): void
    {
        Storage::fake('local');
        Queue::fake();

        // Two files with identical content in one batch.
        $pdf = self::PDF;

        Livewire::actingAs($this->admin())
            ->test('document-upload')
            ->set('files', [
                UploadedFile::fake()->createWithContent('a.pdf', $pdf, 'application/pdf'),
                UploadedFile::fake()->createWithContent('b.pdf', $pdf, 'application/pdf'),
            ])
            ->call('submitUpload');

        // Only one version is stored; the duplicate is rejected and no second job.
        $this->assertSame(1, DocumentVersion::count());
        Queue::assertPushed(ProcessDocumentJob::class, 1);
    }

    public function test_batch_limit_rejects_more_than_ten_files(): void
    {
        Storage::fake('local');
        Queue::fake();

        $files = [];
        for ($i = 0; $i < 11; $i++) {
            $files[] = $this->pdf("file{$i}.pdf");
        }

        Livewire::actingAs($this->admin())
            ->test('document-upload')
            ->set('files', $files)
            ->call('submitUpload')
            ->assertHasErrors('files');

        $this->assertSame(0, DocumentVersion::count());
        $this->assertCount(0, Storage::disk('local')->files('documents'));
        Queue::assertNothingPushed();
    }

    public function test_livewire_temporary_upload_limit_is_twenty_megabytes(): void
    {
        // The vendor default caps Livewire temp uploads at 12 MB, below the
        // application's 20 MB per-file limit. config/livewire.php raises it so the
        // effective temporary upload limit matches documents.max_upload_kb.
        $rules = config('livewire.temporary_file_upload.rules');

        $this->assertContains('max:20480', $rules);
        $this->assertSame(20480, (int) config('documents.max_upload_kb'));
    }

    public function test_dispatch_failure_keeps_file_and_marks_version_failed(): void
    {
        Storage::fake('local');
        $admin = $this->admin();

        $dispatcher = \Mockery::mock(Dispatcher::class);
        $dispatcher->shouldReceive('dispatch')->once()->andThrow(new \RuntimeException('queue unavailable'));
        $this->app->instance(Dispatcher::class, $dispatcher);

        $component = Livewire::actingAs($admin)
            ->test('document-upload')
            ->set('files', [$this->pdf()])
            ->call('submitUpload');

        $results = $component->get('results');
        $this->assertCount(1, $results);
        $this->assertSame('error', $results[0]['type']);

        // The version already exists and is marked failed (retryable), not pending.
        $this->assertDatabaseHas('document_versions', ['status' => 'failed']);

        // The stored file is retained so the retry workflow can re-dispatch it.
        $this->assertCount(1, Storage::disk('local')->files('documents'));
    }
}

final class FailingUploadRepository implements DocumentRepository
{
    public function findChunksByIds(array $ids): array
    {
        return [];
    }

    public function createDocumentVersion(int $userId, string $filename, string $contentHash, string $relativePath): array
    {
        throw new \RuntimeException('database failure');
    }

    public function findVersion(int $versionId): ?array
    {
        return null;
    }

    public function saveChunk(int $versionId, TextChunk $chunk): int
    {
        return 1;
    }

    public function clearChunks(int $versionId): void {}

    public function updateStatus(int $versionId, string $status, ?string $failure = null, ?int $chunkCount = null, bool $indexed = false): void {}

    public function archiveVersion(int $versionId, int $adminId): bool
    {
        return false;
    }

    public function deleteVectorsForVersion(int $versionId): void {}

    public function claimForProcessing(int $versionId): bool
    {
        return false;
    }

    public function finalizeIfProcessing(int $versionId, int $chunkCount): bool
    {
        return false;
    }

    public function failIfProcessing(int $versionId, string $failure): bool
    {
        return false;
    }
}
