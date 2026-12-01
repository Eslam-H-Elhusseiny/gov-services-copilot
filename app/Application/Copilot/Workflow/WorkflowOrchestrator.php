<?php

namespace App\Application\Copilot\Workflow;

use App\Application\Copilot\Agents\EligibilityIdentifierAgent;
use App\Application\Copilot\Agents\ProcedureResolverAgent;
use App\Application\Copilot\Agents\ResponseDrafterAgent;
use App\Application\Copilot\Answer\AnswerStatus;
use App\Application\Copilot\Contracts\WorkflowRunStore;
use App\Domain\Copilot\Llm\LlmProviderException;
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
        private EligibilityIdentifierAgent $eligibilityAgent,
        private ProcedureResolverAgent $procedureAgent,
        private ResponseDrafterAgent $drafterAgent,
    ) {}

    public function run(int $runId, int $userId, string $question, ?string $model = null, int $limit = 5): WorkflowResult
    {
        $state = WorkflowState::Received;
        $history = [$state];

        try {
            // Step 1: Eligibility / Initial Information Check
            $state = $this->advance($runId, $state, WorkflowState::EligibilityCheck, $history);
            $eligibility = $this->eligibilityAgent->analyze($question);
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
                    runId: $runId,
                );
            }

            // Step 2: Procedure & Evidence Resolution
            $state = $this->advance($runId, $state, WorkflowState::ProcedureResolution, $history);
            $resolution = $this->procedureAgent->resolve($userId, $question, $limit);
            $this->store->appendStep($runId, 'agent', 'procedure_resolver', ['question' => $question], [
                'status' => $resolution['status']->value,
                'reason' => $resolution['reason'],
            ]);

            if ($resolution['status'] === AnswerStatus::ClarificationRequired) {
                $state = $this->advance($runId, $state, WorkflowState::NeedsInformation, $history);

                return new WorkflowResult(
                    finalState: $state,
                    stateHistory: $history,
                    responseText: 'The available regulatory guidance is incomplete or contains conflicting versions. Please clarify the missing details.',
                    evidence: $resolution['chunks'],
                    missingInformation: [$resolution['reason']],
                    runId: $runId,
                );
            }

            if ($resolution['status'] === AnswerStatus::Refused) {
                $state = $this->advance($runId, $state, WorkflowState::Failed, $history);

                return new WorkflowResult(
                    finalState: $state,
                    stateHistory: $history,
                    responseText: 'I do not have enough verified regulatory evidence to answer this request.',
                    evidence: $resolution['chunks'],
                    error: $resolution['reason'],
                    runId: $runId,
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
            $state = $this->advance($runId, $state, WorkflowState::Failed, $history);

            return new WorkflowResult(
                finalState: $state,
                stateHistory: $history,
                responseText: 'The AI provider is currently unavailable. Please try again later.',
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
}
