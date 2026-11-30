<?php

namespace App\Livewire;

use App\Application\Copilot\Document\Contracts\DocumentRepository;
use App\Application\Copilot\Document\DuplicateDocumentException;
use App\Jobs\ProcessDocumentJob;
use App\Models\Document;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Component;
use Livewire\WithFileUploads;
use Throwable;

class DocumentUpload extends Component
{
    use WithFileUploads;

    public array $files = [];

    /**
     * Per-file results from the most recent upload attempt.
     *
     * Each entry: ['name' => string, 'type' => 'success'|'duplicate'|'error', 'message' => string].
     *
     * @var array<int, array{name: string, type: string, message: string}>
     */
    public array $results = [];

    public string $feedback = '';

    public string $feedbackType = 'success';

    public const MAX_FILES = 10;

    public function mount(): void
    {
        Gate::authorize('create', Document::class);
    }

    public function submitUpload(DocumentRepository $repository): void
    {
        Gate::authorize('create', Document::class);

        $this->results = [];

        // Batch-level validation only: a non-array or an over-limit batch aborts
        // safely before anything is stored. Per-file type/size validity is checked
        // inside processFile() so one bad file never blocks the valid ones.
        $data = $this->validate([
            'files' => 'required|array|max:'.self::MAX_FILES,
        ]);

        $files = $data['files'];

        $accepted = 0;

        foreach ($files as $file) {
            $result = $this->processFile($file, $repository);

            $this->results[] = $result;

            if ($result['type'] === 'success') {
                $accepted++;
            }
        }

        $this->files = [];

        if ($accepted > 0) {
            $this->feedbackType = 'success';
            $this->feedback = $accepted.' document(s) uploaded and queued for processing.';
            $this->dispatch('document-uploaded');
        } elseif ($this->results !== []) {
            $this->feedbackType = 'error';
            $this->feedback = 'No documents were accepted. See the results below.';
        } else {
            $this->feedbackType = 'error';
            $this->feedback = 'No files were submitted.';
        }
    }

    /**
     * Process a single uploaded file independently.
     *
     * @return array{name: string, type: string, message: string}
     */
    private function processFile($file, DocumentRepository $repository): array
    {
        $name = basename(str_replace('\\', '/', $file->getClientOriginalName()));
        $extension = strtolower($file->getClientOriginalExtension());

        if (! $file->isValid()) {
            return ['name' => $name, 'type' => 'error', 'message' => 'The upload failed. Please try again.'];
        }

        if (! in_array($extension, config('documents.allowed_extensions'), true)) {
            return ['name' => $name, 'type' => 'error', 'message' => 'Unsupported file type.'];
        }

        $maxKb = (int) config('documents.max_upload_kb');

        if ($file->getSize() > $maxKb * 1024) {
            return ['name' => $name, 'type' => 'error', 'message' => 'File exceeds the maximum size of '.round($maxKb / 1024, 1).' MB.'];
        }

        $disk = Storage::disk(config('documents.disk'));
        $relativePath = $disk->putFileAs('documents', $file, Str::uuid().'.'.$extension);

        if ($relativePath === false) {
            return ['name' => $name, 'type' => 'error', 'message' => 'Could not store the uploaded file.'];
        }

        try {
            $hash = hash_file('sha256', $disk->path($relativePath));
        } catch (Throwable) {
            $disk->delete($relativePath);

            return ['name' => $name, 'type' => 'error', 'message' => 'Could not process the uploaded file.'];
        }

        try {
            $result = $repository->createDocumentVersion(
                Auth::id(),
                $name,
                $hash,
                $relativePath,
            );
        } catch (DuplicateDocumentException) {
            $disk->delete($relativePath);

            return ['name' => $name, 'type' => 'duplicate', 'message' => 'This document has already been uploaded.'];
        } catch (Throwable) {
            $disk->delete($relativePath);

            return ['name' => $name, 'type' => 'error', 'message' => 'Upload failed. Please try again.'];
        }

        try {
            ProcessDocumentJob::dispatch($result['version_id']);
        } catch (Throwable) {
            // The version already exists and the file is stored. Do not delete the
            // file (that would leave a version pointing at a missing file); instead
            // mark the version failed so the existing retry workflow can re-dispatch
            // it. No duplicate version is created.
            $repository->updateStatus($result['version_id'], 'failed', 'Could not queue the document for processing.');

            return ['name' => $name, 'type' => 'error', 'message' => 'Could not queue the document for processing. The document is available for retry.'];
        }

        return ['name' => $name, 'type' => 'success', 'message' => 'Document uploaded and queued for processing.'];
    }

    public function render()
    {
        return view('livewire.document-upload');
    }
}
