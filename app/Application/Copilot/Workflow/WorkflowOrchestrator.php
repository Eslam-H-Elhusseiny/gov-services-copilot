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
use App\Domain\Copilot\Budget\BudgetExceededException;
use App\Domain\Copilot\Llm\LlmProviderException;
use App\Domain\Copilot\Retrieval\RetrievedChunk;
use App\Domain\Copilot\WorkflowState;
use App\Domain\Copilot\WorkflowStateMachine;
use App\Models\WorkflowRun;
use App\Models\WorkflowStep;
use RuntimeException;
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

    private int $stepCount = 0;

    private ?string $correlationId = null;

    public function run(int $runId, int $userId, string $question, ?string $model = null, int $limit = 5): WorkflowResult
    {
        $state = WorkflowState::Received;
        $history = [$state];
        $this->stepCount = $this->persistedStepCount($runId);
        $this->correlationId = $this->resolveCorrelationId($runId);

        try {
            $state = $this->advance($runId, $state, WorkflowState::EligibilityCheck, $history);

            $outcome = $this->runWithTimeout('retrieval', fn () => $this->retrieveKnowledge->handle($userId, $question, $limit));

            $assessment = $this->assessor->assessDetailed($outcome, $question);
            if ($assessment['status'] !== AnswerStatus::Answered) {
                return $this->safeRefusal($runId, $state, $history, $outcome->chunks, $assessment['reason']);
            }

            $eligibility = $this->runWithTimeout('eligibility', fn () => $this->eligibilityAgent->analyze($question, $outcome->chunks, $userId, $runId, $this->correlationId));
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

            $state = $this->advance($runId, $state, WorkflowState::ProcedureResolution, $history);
            $resolution = $this->runWithTimeout('procedure', fn () => $this->procedureAgent->resolve($userId, $question, $limit, $outcome));
            $this->store->appendStep($runId, 'agent', 'procedure_resolver', ['question' => $question], [
                'status' => $resolution['status']->value,
                'reason' => $resolution['reason'],
            ]);

            if ($resolution['status'] !== AnswerStatus::Answered) {
                return $this->safeRefusal($runId, $state, $history, $resolution['chunks'], $resolution['reason']);
            }

            return $this->finishDrafting($runId, $userId, $question, $model, $resolution['chunks'], $state, $history);
        } catch (BudgetExceededException $e) {
            $state = $this->advance($runId, $state, WorkflowState::Cancelled, $history);

            return new WorkflowResult(
                finalState: $state,
                stateHistory: $history,
                responseText: 'Monthly token budget has been exhausted. Please try again next month.',
                evidence: [],
                runId: $runId,
                isFallback: false,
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

    public function resume(int $runId, int $userId, string $question, string $additionalInfo, ?string $model = null, int $limit = 5): WorkflowResult
    {
        $state = WorkflowState::NeedsInformation;
        $history = [$state];
        $this->stepCount = $this->persistedStepCount($runId);
        $this->correlationId = $this->resolveCorrelationId($runId);

        try {
            if ($this->stepCount >= $this->maxSteps()) {
                throw new RuntimeException('Maximum workflow step limit exceeded.');
            }

            $this->store->recordTransitionWithClarification(
                $runId,
                WorkflowState::NeedsInformation,
                WorkflowState::EligibilityCheck,
                $additionalInfo,
            );
            $state = WorkflowState::EligibilityCheck;
            $history[] = $state;
            $this->stepCount++;

            $outcome = $this->runWithTimeout('retrieval', fn () => $this->retrieveKnowledge->handle($userId, $question, $limit));

            $assessment = $this->assessor->assessDetailed($outcome, $question);
            if ($assessment['status'] !== AnswerStatus::Answered) {
                return $this->safeRefusal($runId, $state, $history, $outcome->chunks, $assessment['reason']);
            }

            $eligibility = $this->runWithTimeout('eligibility', fn () => $this->eligibilityAgent->analyze($question, $outcome->chunks, $userId, $runId, $this->correlationId));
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

            $state = $this->advance($runId, $state, WorkflowState::ProcedureResolution, $history);
            $resolution = $this->runWithTimeout('procedure', fn () => $this->procedureAgent->resolve($userId, $question, $limit, $outcome));
            $this->store->appendStep($runId, 'agent', 'procedure_resolver', ['question' => $question], [
                'status' => $resolution['status']->value,
                'reason' => $resolution['reason'],
            ]);

            if ($resolution['status'] !== AnswerStatus::Answered) {
                return $this->safeRefusal($runId, $state, $history, $resolution['chunks'], $resolution['reason']);
            }

            return $this->finishDrafting($runId, $userId, $question, $model, $resolution['chunks'], $state, $history);
        } catch (BudgetExceededException $e) {
            $state = $this->advance($runId, $state, WorkflowState::Cancelled, $history);

            return new WorkflowResult(
                finalState: $state,
                stateHistory: $history,
                responseText: 'Monthly token budget has been exhausted. Please try again next month.',
                evidence: [],
                runId: $runId,
                isFallback: false,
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

    private function finishDrafting(int $runId, int $userId, string $question, ?string $model, array $chunks, WorkflowState $state, array &$history): WorkflowResult
    {
        try {
            $state = $this->advance($runId, $state, WorkflowState::ResponseDrafting, $history);
            $llmResponse = $this->runWithTimeout('drafting', fn () => $this->drafterAgent->draft($question, $chunks, $model, $userId, $runId, $this->correlationId));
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
                    evidence: $chunks,
                    provider: $llmResponse->provider,
                    model: $llmResponse->model,
                    error: 'Empty LLM response.',
                    runId: $runId,
                );
            }

            $citation = $this->citationValidator->analyze($llmResponse->text, $chunks);

            if ($citation['valid_ids'] === []) {
                $state = $this->advance($runId, $state, WorkflowState::Failed, $history);

                return new WorkflowResult(
                    finalState: $state,
                    stateHistory: $history,
                    responseText: 'I could not produce a grounded response with valid citations.',
                    evidence: $chunks,
                    provider: $llmResponse->provider,
                    model: $llmResponse->model,
                    error: 'No valid citations in draft.',
                    runId: $runId,
                );
            }

            $this->store->saveDraft($runId, $llmResponse->text);

            $state = $this->advance($runId, $state, WorkflowState::PendingApproval, $history);

            return new WorkflowResult(
                finalState: $state,
                stateHistory: $history,
                responseText: $llmResponse->text,
                evidence: $chunks,
                provider: $llmResponse->provider,
                model: $llmResponse->model,
                runId: $runId,
            );
        } catch (LlmProviderException $e) {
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
        } catch (BudgetExceededException $e) {
            $state = $this->advance($runId, $state, WorkflowState::Cancelled, $history);

            return new WorkflowResult(
                finalState: $state,
                stateHistory: $history,
                responseText: 'Monthly token budget has been exhausted. Please try again next month.',
                evidence: [],
                runId: $runId,
                isFallback: false,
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

    private function safeRefusal(int $runId, WorkflowState $state, array &$history, array $chunks, string $reason): WorkflowResult
    {
        $state = $this->advance($runId, $state, WorkflowState::Cancelled, $history);

        $citations = $this->citations($chunks);

        $this->store->appendStep($runId, 'agent', 'procedure_resolver', ['reason' => $reason], [
            'outcome' => 'safe_refusal',
            'reason' => $reason,
            'citations' => $citations,
        ]);

        return new WorkflowResult(
            finalState: $state,
            stateHistory: $history,
            responseText: 'I do not have enough verified regulatory evidence to answer this request.',
            evidence: $chunks,
            error: $reason,
            runId: $runId,
            isFallback: false,
        );
    }

    /**
     * @param  list<WorkflowState>  $history
     */
    private function advance(int $runId, WorkflowState $from, WorkflowState $to, array &$history): WorkflowState
    {
        if ($this->stepCount >= $this->maxSteps() && $to !== WorkflowState::Failed) {
            throw new RuntimeException('Maximum workflow step limit exceeded.');
        }

        $next = $this->stateMachine->transition($from, $to);
        $this->store->recordTransition($runId, $from, $to);
        $this->stepCount++;
        $history[] = $next;

        return $next;
    }

    private function maxSteps(): int
    {
        try {
            return (int) config('copilot.workflow.max_steps', 20);
        } catch (Throwable) {
            return 20;
        }
    }

    private function stepTimeout(): int
    {
        try {
            return (int) config('copilot.workflow.step_timeout_seconds', 60);
        } catch (Throwable) {
            return 60;
        }
    }

    private function runWithTimeout(string $operation, callable $fn): mixed
    {
        $start = microtime(true);
        $result = $fn();
        $elapsed = microtime(true) - $start;

        if ($elapsed > $this->stepTimeout()) {
            throw new RuntimeException(sprintf(
                'Operation [%s] exceeded step timeout of %d seconds.',
                $operation,
                $this->stepTimeout(),
            ));
        }

        return $result;
    }

    private function persistedStepCount(int $runId): int
    {
        try {
            $run = WorkflowRun::find($runId);

            if ($run === null) {
                return 0;
            }

            return $run->steps()->where('step_type', WorkflowStep::TYPE_STATE)->count();
        } catch (Throwable $e) {
            try {
                if (app()->environment('testing')) {
                    return 0;
                }
            } catch (Throwable) {
                return 0;
            }

            throw $e;
        }
    }

    private function resolveCorrelationId(int $runId): ?string
    {
        try {
            return WorkflowRun::find($runId)?->correlation_id;
        } catch (Throwable) {
            return null;
        }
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
