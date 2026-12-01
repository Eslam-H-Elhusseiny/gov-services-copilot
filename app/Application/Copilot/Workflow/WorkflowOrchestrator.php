<?php

namespace App\Application\Copilot\Workflow;

use App\Application\Copilot\Agents\EligibilityIdentifierAgent;
use App\Application\Copilot\Agents\ProcedureResolverAgent;
use App\Application\Copilot\Agents\ResponseDrafterAgent;
use App\Application\Copilot\Answer\AnswerStatus;
use App\Domain\Copilot\Llm\LlmProviderException;
use App\Domain\Copilot\WorkflowState;
use App\Domain\Copilot\WorkflowStateMachine;
use Throwable;

/**
 * FR-04 / FR-05 Orchestrator: coordinates the minimal multi-agent workflow
 * through explicit, guarded state machine transitions.
 */
final class WorkflowOrchestrator
{
    public function __construct(
        private WorkflowStateMachine $stateMachine,
        private EligibilityIdentifierAgent $eligibilityAgent,
        private ProcedureResolverAgent $procedureAgent,
        private ResponseDrafterAgent $drafterAgent,
    ) {}

    public function run(int $userId, string $question, ?string $model = null, int $limit = 5): WorkflowResult
    {
        $state = WorkflowState::Received;
        $history = [$state];

        try {
            // Step 1: Eligibility / Initial Information Check
            $state = $this->advance($state, WorkflowState::EligibilityCheck, $history);
            $eligibility = $this->eligibilityAgent->analyze($question);

            if (! $eligibility['sufficient']) {
                $state = $this->advance($state, WorkflowState::NeedsInformation, $history);

                return new WorkflowResult(
                    finalState: $state,
                    stateHistory: $history,
                    responseText: 'Additional information is required before proceeding: '.implode(' ', $eligibility['missing']),
                    missingInformation: $eligibility['missing'],
                );
            }

            // Step 2: Procedure & Evidence Resolution
            $state = $this->advance($state, WorkflowState::ProcedureResolution, $history);
            $resolution = $this->procedureAgent->resolve($userId, $question, $limit);

            if ($resolution['status'] === AnswerStatus::ClarificationRequired) {
                $state = $this->advance($state, WorkflowState::NeedsInformation, $history);

                return new WorkflowResult(
                    finalState: $state,
                    stateHistory: $history,
                    responseText: 'The available regulatory guidance is incomplete or contains conflicting versions. Please clarify the missing details.',
                    evidence: $resolution['chunks'],
                    missingInformation: [$resolution['reason']],
                );
            }

            if ($resolution['status'] === AnswerStatus::Refused) {
                $state = $this->advance($state, WorkflowState::Failed, $history);

                return new WorkflowResult(
                    finalState: $state,
                    stateHistory: $history,
                    responseText: 'I do not have enough verified regulatory evidence to answer this request.',
                    evidence: $resolution['chunks'],
                    error: $resolution['reason'],
                );
            }

            // Step 3: Response Drafting
            $state = $this->advance($state, WorkflowState::ResponseDrafting, $history);
            $llmResponse = $this->drafterAgent->draft($question, $resolution['chunks'], $model);

            if (trim($llmResponse->text) === '') {
                $state = $this->advance($state, WorkflowState::Failed, $history);

                return new WorkflowResult(
                    finalState: $state,
                    stateHistory: $history,
                    responseText: 'Unable to draft a grounded response from the retrieved evidence.',
                    evidence: $resolution['chunks'],
                    provider: $llmResponse->provider,
                    model: $llmResponse->model,
                    error: 'Empty LLM response.',
                );
            }

            // Step 4: Route to Officer Approval
            $state = $this->advance($state, WorkflowState::PendingApproval, $history);

            return new WorkflowResult(
                finalState: $state,
                stateHistory: $history,
                responseText: $llmResponse->text,
                evidence: $resolution['chunks'],
                provider: $llmResponse->provider,
                model: $llmResponse->model,
            );
        } catch (LlmProviderException $e) {
            $state = $this->advance($state, WorkflowState::Failed, $history);

            return new WorkflowResult(
                finalState: $state,
                stateHistory: $history,
                responseText: 'The AI provider is currently unavailable. Please try again later.',
                provider: $e->provider,
                error: $e->getMessage(),
            );
        } catch (Throwable $e) {
            if ($this->stateMachine->canTransition($state, WorkflowState::Failed)) {
                $state = $this->advance($state, WorkflowState::Failed, $history);
            }

            return new WorkflowResult(
                finalState: $state,
                stateHistory: $history,
                responseText: 'Workflow execution failed due to an unexpected error.',
                error: $e->getMessage(),
            );
        }
    }

    /**
     * @param  list<WorkflowState>  $history
     */
    private function advance(WorkflowState $from, WorkflowState $to, array &$history): WorkflowState
    {
        $next = $this->stateMachine->transition($from, $to);
        $history[] = $next;

        return $next;
    }
}
