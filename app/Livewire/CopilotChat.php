<?php

namespace App\Livewire;

use App\Application\Copilot\ApproveResponse;
use App\Application\Copilot\Budget\BudgetService;
use App\Application\Copilot\DeleteCase;
use App\Application\Copilot\Document\ArchiveDocument;
use App\Application\Copilot\RejectResponse;
use App\Application\Copilot\Retrieval\RetrieveKnowledge;
use App\Application\Copilot\SubmitConsultation;
use App\Application\Copilot\Workflow\RunWorkflow;
use App\Jobs\ProcessDocumentJob;
use App\Jobs\RunWorkflowJob;
use App\Models\AuditLog;
use App\Models\Document;
use App\Models\DocumentVersion;
use App\Models\ServiceCase;
use App\Models\WorkflowRun;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;
use Livewire\Component;
use RuntimeException;

class CopilotChat extends Component
{
    #[Url(as: 'case')]
    public ?int $activeCaseId = null;

    public ?int $lastWorkflowRunId = null;

    public ?int $streamingRunId = null;

    public bool $isSubmitting = false;

    public string $clarificationInput = '';

    public string $situationInput = '';

    public string $searchQuery = '';

    public string $selectedModel = 'reasoning';

    public string $activeView = 'consultation';

    public array $retrievalResults = [];

    public bool $retrievalSearched = false;

    public bool $sufficientEvidence = false;

    public string $knowledgeQuery = '';

    public ?int $retrievalCaseId = null;

    public bool $isEditModalOpen = false;

    public string $editedResponseText = '';

    public ?int $editingRunId = null;

    public bool $isRejectModalOpen = false;

    public string $rejectionComment = '';

    public ?int $rejectingRunId = null;

    public ?array $selectedCitation = null;

    public bool $isCitationModalOpen = false;

    private const VIEWS = ['consultation', 'approvals', 'corpus', 'usage', 'document-upload', 'home'];

    public function mount(): void
    {
        if (Auth::user()?->isAdmin()) {
            $this->activeView = 'home';

            return;
        }

        $this->budgetSummary = $this->loadBudgetSummary();

        // Honor a valid ?case=<id> (resolved through the ownership-scoped query);
        // otherwise fall back to the first accessible case.
        if ($this->activeCaseId !== null) {
            $requested = $this->baseCasesQuery()->find($this->activeCaseId);

            if ($requested !== null) {
                $this->activeCaseId = $requested->id;
                $this->runRetrieval($requested);

                return;
            }
        }

        $firstCase = $this->baseCasesQuery()->first();

        if ($firstCase) {
            $this->activeCaseId = $firstCase->id;
            $this->runRetrieval($firstCase);
        }
    }

    public function updatedActiveView(string $value): void
    {
        if (! in_array($value, self::VIEWS, true)) {
            $this->activeView = 'consultation';

            return;
        }

        if (($value === 'document-upload' || $value === 'home') && ! (Auth::user()?->isAdmin() ?? false)) {
            $this->activeView = 'consultation';
        }
    }

    public function getActiveCaseProperty(): ?ServiceCase
    {
        if (! $this->activeCaseId) {
            return null;
        }

        return $this->baseCasesQuery()
            ->with(['messages', 'workflowRuns.approvals.officer', 'workflowRuns.latestApproval', 'workflowRuns.steps'])
            ->find($this->activeCaseId);
    }

    public function getCasesProperty()
    {
        $query = $this->baseCasesQuery()
            ->withCount('messages')
            ->orderBy('updated_at', 'desc');

        if (! empty($this->searchQuery)) {
            $query->where(function ($q) {
                $q->where('title', 'like', '%'.$this->searchQuery.'%')
                    ->orWhere('situation', 'like', '%'.$this->searchQuery.'%');
            });
        }

        return $query->get();
    }

    public ?array $budgetSummary = null;

    private function loadBudgetSummary(): ?array
    {
        $userId = Auth::id();

        if ($userId === null) {
            return null;
        }

        return app(BudgetService::class)->getSummary($userId);
    }

    private function refreshBudgetSummary(): void
    {
        $this->budgetSummary = $this->loadBudgetSummary();
    }

    public function getPendingApprovalsCountProperty(): int
    {
        $query = WorkflowRun::where('current_state', 'PENDING_APPROVAL');

        if (! $this->isAdmin()) {
            $query->whereHas('serviceCase', fn ($q) => $q->where('user_id', Auth::id()));
        }

        return $query->count();
    }

    public function getPendingRunsProperty()
    {
        $query = WorkflowRun::with(['serviceCase.user', 'latestApproval'])
            ->where('current_state', 'PENDING_APPROVAL')
            ->latest();

        if (! $this->isAdmin()) {
            $query->whereHas('serviceCase', fn ($q) => $q->where('user_id', Auth::id()));
        }

        return $query->get();
    }

    public function getAuditLogsProperty()
    {
        $query = AuditLog::with('user')->latest()->take(10);

        if (! $this->isAdmin()) {
            $query->where('user_id', Auth::id());
        }

        return $query->get();
    }

    public function newCase(): void
    {
        $this->activeCaseId = null;
        $this->situationInput = '';
        $this->activeView = 'consultation';
        $this->resetRetrieval();
    }

    public function selectCase(int $id): void
    {
        $case = $this->baseCasesQuery()->find($id);

        if (! $case) {
            $this->dispatch('toast', type: 'error', message: 'Consultation not found.');

            return;
        }

        $this->activeCaseId = $id;
        $this->activeView = 'consultation';
        $this->resetRetrieval();
        $this->runRetrieval($case);
    }

    public function applyPrompt(string $prompt): void
    {
        $this->situationInput = $prompt;
    }

    public function submitSituation(SubmitConsultation $submit): void
    {
        $data = $this->validate([
            'situationInput' => 'required|min:10|string',
        ]);

        try {
            Gate::authorize('create', ServiceCase::class);
        } catch (AuthorizationException) {
            $this->dispatch('toast', type: 'error', message: 'You are not authorized to create consultations.');

            return;
        }

        if ($this->isSubmitting) {
            return;
        }

        $this->isSubmitting = true;

        try {
            $caseId = $submit->handle(Auth::id(), $data['situationInput'], $this->selectedModel);

            $run = WorkflowRun::where('case_id', $caseId)->latest('id')->first();

            if ($run === null) {
                throw new RuntimeException('Workflow run not found.');
            }

            RunWorkflowJob::dispatch($run->id, (int) Auth::id(), $data['situationInput'], $this->selectedModel);

            $this->activeCaseId = $caseId;
            $this->lastWorkflowRunId = $run->id;
            $this->streamingRunId = $run->id;
            $this->situationInput = '';

            $this->dispatch('workflow-stream-start', runId: $run->id);
            $this->dispatch('toast', type: 'info', message: 'Workflow started. Streaming progress...');
        } catch (AuthorizationException) {
            $this->dispatch('toast', type: 'error', message: 'You are not authorized to create consultations.');
        } catch (RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: 'Consultation could not be processed. Please try again.');
        } finally {
            $this->isSubmitting = false;
            $this->refreshBudgetSummary();
        }
    }

    public function finishStreaming(): void
    {
        $case = $this->activeCase;

        $this->streamingRunId = null;
        unset($this->activeCase);

        if ($case !== null) {
            $this->runRetrieval($case);
        }

        $this->refreshBudgetSummary();
    }

    public function approveResponse(int $runId, ApproveResponse $approve): void
    {
        $run = WorkflowRun::with('serviceCase')->find($runId);

        if ($run === null) {
            $this->dispatch('toast', type: 'error', message: 'Workflow run not found.');

            return;
        }

        try {
            Gate::authorize('approve', $run);
        } catch (AuthorizationException) {
            $this->dispatch('toast', type: 'error', message: 'You are not authorized to approve this response.');

            return;
        }

        try {
            $approve->handle($runId, Auth::id());
        } catch (RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());

            return;
        }

        $this->dispatch('toast', type: 'success', message: 'Official response approved and recorded in the audit registry.');
    }

    public function openEditModal(int $runId): void
    {
        $run = WorkflowRun::with('serviceCase')
            ->whereHas('serviceCase', fn ($q) => $q->where('user_id', Auth::id()))
            ->find($runId);

        if ($run === null) {
            $this->dispatch('toast', type: 'error', message: 'Workflow run not found.');

            return;
        }

        if ($run->current_state !== 'PENDING_APPROVAL') {
            $this->dispatch('toast', type: 'error', message: 'Only runs pending approval can be edited.');

            return;
        }

        $this->editingRunId = $run->id;
        $this->editedResponseText = $run->draft_response ?? '';
        $this->isEditModalOpen = true;
    }

    public function saveEditedApproval(ApproveResponse $approve): void
    {
        $this->validate([
            'editedResponseText' => 'required|min:20',
        ]);

        $run = WorkflowRun::with('serviceCase')->find($this->editingRunId);

        if ($run === null) {
            $this->dispatch('toast', type: 'error', message: 'Workflow run not found.');

            return;
        }

        try {
            Gate::authorize('approve', $run);
        } catch (AuthorizationException) {
            $this->dispatch('toast', type: 'error', message: 'You are not authorized to approve this response.');

            return;
        }

        try {
            $approve->handle($run->id, Auth::id(), $this->editedResponseText);
        } catch (RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());

            return;
        }

        $this->isEditModalOpen = false;
        $this->editingRunId = null;
        $this->dispatch('toast', type: 'success', message: 'Response edited, approved, and logged.');
    }

    public function openRejectModal(int $runId): void
    {
        $run = WorkflowRun::with('serviceCase')
            ->whereHas('serviceCase', fn ($q) => $q->where('user_id', Auth::id()))
            ->find($runId);

        if ($run === null) {
            $this->dispatch('toast', type: 'error', message: 'Workflow run not found.');

            return;
        }

        if ($run->current_state !== 'PENDING_APPROVAL') {
            $this->dispatch('toast', type: 'error', message: 'Only runs pending approval can be rejected.');

            return;
        }

        $this->rejectingRunId = $run->id;
        $this->rejectionComment = '';
        $this->isRejectModalOpen = true;
    }

    public function submitRejection(RejectResponse $reject): void
    {
        $this->validate([
            'rejectionComment' => 'required|min:5',
        ]);

        $run = WorkflowRun::with('serviceCase')->find($this->rejectingRunId);

        if ($run === null) {
            $this->dispatch('toast', type: 'error', message: 'Workflow run not found.');

            return;
        }

        try {
            Gate::authorize('reject', $run);
        } catch (AuthorizationException) {
            $this->dispatch('toast', type: 'error', message: 'You are not authorized to reject this response.');

            return;
        }

        try {
            $reject->handle($run->id, Auth::id(), $this->rejectionComment);
        } catch (RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());

            return;
        }

        $this->isRejectModalOpen = false;
        $this->rejectingRunId = null;
        $this->dispatch('toast', type: 'warning', message: 'Proposed draft rejected and logged for review.');
    }

    public function inspectCitation(array $citation): void
    {
        $this->selectedCitation = $citation;
        $this->isCitationModalOpen = true;
    }

    public function deleteCase(int $id, DeleteCase $delete): void
    {
        $case = $this->baseCasesQuery()->find($id);

        if ($case === null) {
            $this->dispatch('toast', type: 'error', message: 'Consultation not found.');

            return;
        }

        try {
            Gate::authorize('delete', $case);
        } catch (AuthorizationException) {
            $this->dispatch('toast', type: 'error', message: 'You are not authorized to delete this consultation.');

            return;
        }

        $delete->handle($id, Auth::id());

        if ($this->activeCaseId === $id) {
            $this->activeCaseId = $this->baseCasesQuery()->first()?->id;
        }

        $this->dispatch('toast', type: 'neutral', message: 'Consultation deleted.');
    }

    public function getDocumentsProperty()
    {
        return Document::with(['versions' => fn ($query) => $query->orderByDesc('created_at')])
            ->orderByDesc('updated_at')
            ->get();
    }

    #[On('document-uploaded')]
    public function showCorpus(): void
    {
        $this->activeView = 'corpus';
    }

    public function getFailedDocumentsProperty()
    {
        return DocumentVersion::with('document')
            ->where('status', 'failed')
            ->latest()
            ->get();
    }

    public function retryDocument(int $versionId): void
    {
        try {
            Gate::authorize('create', Document::class);
        } catch (AuthorizationException) {
            $this->dispatch('toast', type: 'error', message: 'You are not authorized to retry documents.');

            return;
        }

        $claimed = DocumentVersion::where('id', $versionId)
            ->where('status', 'failed')
            ->update(['status' => 'pending']);

        if ($claimed === 0) {
            $this->dispatch('toast', type: 'warning', message: 'Only failed documents can be retried.');

            return;
        }

        try {
            ProcessDocumentJob::dispatch($versionId);
        } catch (\Throwable $e) {
            DocumentVersion::where('id', $versionId)->update(['status' => 'failed']);
            $this->dispatch('toast', type: 'error', message: 'Could not queue the document for retry.');

            return;
        }

        $this->dispatch('toast', type: 'success', message: 'Document queued for reprocessing.');
    }

    public function archiveDocument(int $versionId, ArchiveDocument $archive): void
    {
        try {
            Gate::authorize('archive', Document::class);
        } catch (AuthorizationException) {
            $this->dispatch('toast', type: 'error', message: 'You are not authorized to archive documents.');

            return;
        }

        try {
            $archive->handle($versionId, Auth::id());
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Could not archive the document. Please try again.');

            return;
        }

        $this->dispatch('toast', type: 'success', message: 'Document archived and removed from retrieval.');
    }

    public function resumeClarification(): void
    {
        $data = $this->validate([
            'clarificationInput' => 'required|min:5|string',
        ]);

        $runId = $this->lastWorkflowRunId;

        if ($runId === null) {
            $activeCase = $this->activeCase;
            $runId = $activeCase?->workflowRuns?->first()?->id;
        }

        if ($runId === null) {
            $this->dispatch('toast', type: 'error', message: 'No workflow run available to resume.');

            return;
        }

        if ($this->isSubmitting) {
            return;
        }

        $this->isSubmitting = true;

        try {
            $result = app(RunWorkflow::class)->resume($runId, Auth::id(), $data['clarificationInput'], $this->selectedModel);

            $this->clarificationInput = '';
            $this->dispatch('toast', type: 'info', message: match ($result->finalState->value) {
                'PENDING_APPROVAL' => 'Workflow completed. Response is pending officer approval.',
                'NEEDS_INFORMATION' => 'Additional information is still required.',
                'CANCELLED' => $result->responseText ?? 'Workflow ended without a generated response.',
                'FAILED' => $result->isFallback
                    ? 'Workflow did not complete. Retrieved regulatory information is shown.'
                    : 'Workflow execution failed. Please try again.',
                default => 'Consultation updated.',
            });
        } catch (RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: 'Consultation could not be processed. Please try again.');
        } finally {
            $this->isSubmitting = false;
            $this->refreshBudgetSummary();
        }
    }

    public function searchKnowledge(RetrieveKnowledge $retrieve): void
    {
        Gate::authorize('viewAny', ServiceCase::class);

        $data = $this->validate([
            'knowledgeQuery' => 'required|string|min:3',
        ]);

        try {
            $outcome = $retrieve->handle(Auth::id(), $data['knowledgeQuery'], 5);
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Search failed. Please try again.');

            return;
        }

        $this->retrievalResults = array_map(static fn ($chunk) => [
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
        ], $outcome->chunks);

        $this->sufficientEvidence = $outcome->sufficientEvidence;
        $this->retrievalSearched = true;
    }

    private function resetRetrieval(): void
    {
        $this->retrievalResults = [];
        $this->retrievalSearched = false;
        $this->sufficientEvidence = false;
        $this->retrievalCaseId = null;
    }

    private function runRetrieval(ServiceCase $case): void
    {
        if ($this->retrievalCaseId === $case->id) {
            return;
        }

        $this->retrievalCaseId = $case->id;

        try {
            Gate::authorize('viewAny', ServiceCase::class);
        } catch (AuthorizationException) {
            return;
        }

        $question = (string) ($case->messages->firstWhere('sender_type', 'officer')?->content ?? $case->situation);

        if (trim($question) === '') {
            $this->retrievalResults = [];
            $this->sufficientEvidence = false;
            $this->retrievalSearched = true;

            return;
        }

        try {
            $outcome = app(RetrieveKnowledge::class)->handle(Auth::id(), $question, 5);
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Search failed. Please try again.');
            $this->retrievalResults = [];
            $this->sufficientEvidence = false;
            $this->retrievalSearched = true;

            return;
        }

        $this->retrievalResults = array_map(static fn ($chunk) => [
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
        ], $outcome->chunks);

        $this->sufficientEvidence = $outcome->sufficientEvidence;
        $this->retrievalSearched = true;
    }

    public function render()
    {
        return view('livewire.copilot-chat');
    }

    private function isAdmin(): bool
    {
        return (bool) (Auth::user()?->isAdmin());
    }

    private function baseCasesQuery()
    {
        $query = ServiceCase::query();

        if (! $this->isAdmin()) {
            $query->where('user_id', Auth::id());
        }

        return $query;
    }
}
