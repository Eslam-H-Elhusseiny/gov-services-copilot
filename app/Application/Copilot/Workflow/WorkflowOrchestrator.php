<?php

namespace App\Application\Copilot\Workflow;

use App\Application\Copilot\Agents\EligibilityIdentifierAgent;
use App\Application\Copilot\Agents\ProcedureResolverAgent;
use App\Application\Copilot\Agents\ResponseDrafterAgent;
use App\Application\Copilot\Answer\AnswerStatus;
use App\Application\Copilot\Answer\CitationValidator;
use App\Application\Copilot\Answer\EvidenceAssessor;
use App\Application\Copilot\Contracts\WorkflowRunStore;
use App\Application\Copilot\Retrieval\RetrieveKnowledge;
use App\Domain\Copilot\Llm\LlmProviderException;
use App\Domain\Copilot\Retrieval\RetrievedChunk;
use App\Domain\Copilot\WorkflowState;
use App\Domain\Copilot\WorkflowStateMachine;
use Throwable;

/**
 * FR-04 / FR-05 Orchestrator: coordinates the minimal multi-agent workflow
 * through explicit, guarded state machine transitions, persisting every
 * transition and agent step through the single WorkflowRunStore writer.
 */
class WorkflowOrchestrator
{
    public function __construct(
        private WorkflowStateMachine $stateMachine,
        private WorkflowRunStore $store,
        private RetrieveKnowledge $retrieveKnowledge,
        private EvidenceAssessor $assessor,
        private EligibilityIdentifierAgent $eligibilityAgent,
        private ProcedureResolverAgent $procedureAgent,
        private ResponseDrafterAgent $drafterAgent,
        private CitationValidator $citationValidator = new CitationValidator,
    ) {}

    public function run(int $runId, int $userId, string $question, ?string $model = null, int $limit = 5): WorkflowResult
    {
        $state = WorkflowState::Received;
        $history = [$state];

        $resolution = null;
        $outcome = null;

        try {
            // Step 1: Eligibility / Initial Information Check (evidence-driven)
            $state = $this->advance($runId, $state, WorkflowState::EligibilityCheck, $history);

            try {
                $outcome = $this->retrieveKnowledge->handle($userId, $question, $limit);
            } catch (Throwable $e) {
                throw $e;
            }

            // Assess regulatory evidence BEFORE eligibility clarification.
            $assessment = $this->assessor->assessDetailed($outcome, $question);
            if ($assessment['status'] !== AnswerStatus::Answered) {
                $state = $this->advance($runId, $state, WorkflowState::Cancelled, $history);

                $citations = $this->citations($outcome->chunks);

                $this->store->appendStep($runId, 'agent', 'procedure_resolver', ['question' => $question], [
                    'outcome' => 'safe_refusal',
                    'reason' => $assessment['reason'],
                    'citations' => $citations,
                ]);

                return new WorkflowResult(
                    finalState: $state,
                    stateHistory: $history,
                    responseText: 'I do not have enough verified regulatory evidence to answer this request.',
                    evidence: $outcome->chunks,
                    error: $assessment['reason'],
                    runId: $runId,
                    isFallback: false,
                );
            }

            $eligibility = $this->eligibilityAgent->analyze($question, $outcome->chunks);
            $this->store->appendStep($runId, 'agent', 'eligibility_identifier', ['question' => $question], [
                'sufficient' => $eligibility['sufficient'],
                'missing' => $eligibility['missing'],
            ]);

            if (! $eligibility['sufficient']) {
                $state = $this->advance($runId, $state, WorkflowState::NeedsInformation, $history);

                return new WorkflowResult(
                    finalState: $state,
                    stateHistory: $history,
                    responseText: 'Additional information is required before proceeding: '.implode(' ', $eligibility['missing']),
                    missingInformation: $eligibility['missing'],
                    evidence: $outcome->chunks,
                    runId: $runId,
                );
            }

            // Step 2: Procedure & Evidence Resolution (reuse retrieved chunks)
            $state = $this->advance($runId, $state, WorkflowState::ProcedureResolution, $history);
            $resolution = $this->procedureAgent->resolve($userId, $question, $limit, $outcome);
            $this->store->appendStep($runId, 'agent', 'procedure_resolver', ['question' => $question], [
                'status' => $resolution['status']->value,
                'reason' => $resolution['reason'],
            ]);

            if ($resolution['status'] !== AnswerStatus::Answered) {
                $state = $this->advance($runId, $state, WorkflowState::Cancelled, $history);

                $citations = $this->citations($resolution['chunks']);

                $this->store->appendStep($runId, 'agent', 'procedure_resolver', ['question' => $question], [
                    'outcome' => 'safe_refusal',
                    'reason' => $resolution['reason'],
                    'citations' => $citations,
                ]);

                return new WorkflowResult(
                    finalState: $state,
                    stateHistory: $history,
                    responseText: 'I do not have enough verified regulatory evidence to answer this request.',
                    evidence: $resolution['chunks'],
                    error: $resolution['reason'],
                    runId: $runId,
                    isFallback: false,
                );
            }

            // Step 3: Response Drafting
            $state = $this->advance($runId, $state, WorkflowState::ResponseDrafting, $history);
            $llmResponse = $this->drafterAgent->draft($question, $resolution['chunks'], $model);
            $this->store->appendStep($runId, 'agent', 'response_drafter', ['question' => $question, 'model' => $model], [
                'provider' => $llmResponse->provider,
                'model' => $llmResponse->model,
                'chars' => strlen($llmResponse->text),
            ]);

            if (trim($llmResponse->text) === '') {
                $state = $this->advance($runId, $state, WorkflowState::Failed, $history);

                return new WorkflowResult(
                    finalState: $state,
                    stateHistory: $history,
                    responseText: 'Unable to draft a grounded response from the retrieved evidence.',
                    evidence: $resolution['chunks'],
                    provider: $llmResponse->provider,
                    model: $llmResponse->model,
                    error: 'Empty LLM response.',
                    runId: $runId,
                );
            }

            $citation = $this->citationValidator->analyze($llmResponse->text, $resolution['chunks']);

            if ($citation['valid_ids'] === []) {
                $state = $this->advance($runId, $state, WorkflowState::Failed, $history);

                return new WorkflowResult(
                    finalState: $state,
                    stateHistory: $history,
                    responseText: 'I could not produce a grounded response with valid citations.',
                    evidence: $resolution['chunks'],
                    provider: $llmResponse->provider,
                    model: $llmResponse->model,
                    error: 'No valid citations in draft.',
                    runId: $runId,
                );
            }

            $this->store->saveDraft($runId, $llmResponse->text);

            // Step 4: Route to Officer Approval
            $state = $this->advance($runId, $state, WorkflowState::PendingApproval, $history);

            return new WorkflowResult(
                finalState: $state,
                stateHistory: $history,
                responseText: $llmResponse->text,
                evidence: $resolution['chunks'],
                provider: $llmResponse->provider,
                model: $llmResponse->model,
                runId: $runId,
            );
        } catch (LlmProviderException $e) {
            $chunks = $resolution['chunks'] ?? ($outcome !== null ? $outcome->chunks : []);

            if ($chunks !== []) {
                $state = $this->advance($runId, $state, WorkflowState::Failed, $history);

                try {
                    $this->store->setFallback($runId, $e->getMessage(), [
                        'citations' => $this->citations($chunks),
                    ]);
                } catch (Throwable $persistenceException) {
                    return new WorkflowResult(
                        finalState: $state,
                        stateHistory: $history,
                        responseText: 'Workflow execution failed due to an unexpected error.',
                        error: $e->getMessage().' (fallback persistence failed: '.$persistenceException->getMessage().')',
                        runId: $runId,
                        isFallback: false,
                    );
                }

                return new WorkflowResult(
                    finalState: $state,
                    stateHistory: $history,
                    responseText: 'The multi-agent workflow did not complete. Showing retrieved regulatory information only.',
                    evidence: $chunks,
                    provider: $e->provider,
                    error: $e->getMessage(),
                    runId: $runId,
                    isFallback: true,
                );
            }

            $state = $this->advance($runId, $state, WorkflowState::Failed, $history);

            return new WorkflowResult(
                finalState: $state,
                stateHistory: $history,
                responseText: 'The AI provider is currently unavailable. Please try again.',
                provider: $e->provider,
                error: $e->getMessage(),
                runId: $runId,
            );
        } catch (Throwable $e) {
            if ($this->stateMachine->canTransition($state, WorkflowState::Failed)) {
                $state = $this->advance($runId, $state, WorkflowState::Failed, $history);
            }

            return new WorkflowResult(
                finalState: $state,
                stateHistory: $history,
                responseText: 'Workflow execution failed due to an unexpected error.',
                error: $e->getMessage(),
                runId: $runId,
            );
        }
    }

    /**
     * @param  list<WorkflowState>  $history
     */
    private function advance(int $runId, WorkflowState $from, WorkflowState $to, array &$history): WorkflowState
    {
        $next = $this->stateMachine->transition($from, $to);
        $this->store->recordTransition($runId, $from, $to);
        $history[] = $next;

        return $next;
    }

    /**
     * @param  array<int, RetrievedChunk>  $chunks
     * @return array<int, array<string, mixed>>
     */
    private function citations(array $chunks): array
    {
        $result = [];

        foreach (array_values($chunks) as $index => $chunk) {
            $result[] = [
                'n' => $index + 1,
                'document_id' => $chunk->documentId,
                'document_version_id' => $chunk->documentVersionId,
                'filename' => $chunk->filename,
                'page_number' => $chunk->pageNumber,
                'section' => $chunk->section,
                'clause' => $chunk->clause,
            ];
        }

        return $result;
    }
}
