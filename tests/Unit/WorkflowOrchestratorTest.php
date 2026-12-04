<?php

namespace Tests\Unit;

use App\Application\Copilot\Agents\EligibilityIdentifierAgent;
use App\Application\Copilot\Agents\ProcedureResolverAgent;
use App\Application\Copilot\Agents\ResponseDrafterAgent;
use App\Application\Copilot\Answer\EvidenceAssessor;
use App\Application\Copilot\Contracts\WorkflowRunStore;
use App\Application\Copilot\Document\Contracts\DocumentRepository;
use App\Application\Copilot\Llm\LlmProviderManager;
use App\Application\Copilot\Retrieval\RetrieveKnowledge;
use App\Application\Copilot\Tools\GetServiceRequirementsTool;
use App\Application\Copilot\Tools\SearchRegulationsTool;
use App\Application\Copilot\Workflow\WorkflowOrchestrator;
use App\Domain\Copilot\Budget\BudgetExceededException;
use App\Domain\Copilot\Embedding\EmbeddingProvider;
use App\Domain\Copilot\Embedding\EmbeddingResult;
use App\Domain\Copilot\Llm\LlmCapability;
use App\Domain\Copilot\Llm\LlmProvider;
use App\Domain\Copilot\Llm\LlmProviderException;
use App\Domain\Copilot\Llm\LlmRequest;
use App\Domain\Copilot\Llm\LlmResponse;
use App\Domain\Copilot\Llm\TokenUsage;
use App\Domain\Copilot\Retrieval\KeywordSearch;
use App\Domain\Copilot\Retrieval\RetrievedChunk;
use App\Domain\Copilot\Retrieval\RrfFuser;
use App\Domain\Copilot\Vector\VectorIndex;
use App\Domain\Copilot\Vector\VectorPoint;
use App\Domain\Copilot\Vector\VectorSearchResult;
use App\Domain\Copilot\WorkflowState;
use App\Domain\Copilot\WorkflowStateMachine;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class WorkflowOrchestratorTest extends TestCase
{
    private WorkflowRunStore $store;

    private $provider;

    public function test_state_machine_allows_valid_transitions_and_blocks_invalid_ones(): void
    {
        $sm = new WorkflowStateMachine;

        $this->assertTrue($sm->canTransition(WorkflowState::Received, WorkflowState::EligibilityCheck));
        $this->assertTrue($sm->canTransition(WorkflowState::ResponseDrafting, WorkflowState::PendingApproval));
        $this->assertTrue($sm->canTransition(WorkflowState::PendingApproval, WorkflowState::Completed));
        $this->assertFalse($sm->canTransition(WorkflowState::Received, WorkflowState::Completed));

        $this->expectException(InvalidArgumentException::class);
        $sm->transition(WorkflowState::Received, WorkflowState::Completed);
    }

    public function test_response_drafter_does_not_include_fee_timeline_extraction_context(): void
    {
        $captured = new class
        {
            public ?LlmRequest $request = null;
        };

        $provider = new class($captured) implements LlmProvider
        {
            public function __construct(private object $captured) {}

            public function name(): string
            {
                return 'test';
            }

            public function supports(LlmCapability $capability, ?string $model = null): bool
            {
                return $capability === LlmCapability::TextGeneration;
            }

            public function supportsRequest(LlmRequest $request): bool
            {
                return true;
            }

            public function generate(LlmRequest $request): LlmResponse
            {
                $this->captured->request = $request;

                return new LlmResponse(
                    text: 'draft',
                    toolCalls: [],
                    finishReason: 'stop',
                    usage: new TokenUsage(1, 1, 2),
                    provider: 'test',
                    model: 'test-model',
                    durationMs: 1,
                );
            }

            public function stream(LlmRequest $request, callable $onChunk, ?callable $shouldCancel = null): LlmResponse
            {
                return $this->generate($request);
            }

            public function cancel(string $requestId): void {}
        };

        $manager = new LlmProviderManager([$provider], 'test', 'test');

        $drafter = new ResponseDrafterAgent($manager, 'test-model');

        $chunks = [
            new RetrievedChunk(1, 'A building permit requires a valid national ID.', 1, 1, 'GOV-BLD-001A_docx', 1, 'Requirements', '2.1', 0.9, 1, 'dense'),
            new RetrievedChunk(2, 'The processing fee is 100 PHP and takes 5 working days.', 1, 1, 'GOV-BLD-001A_docx', 2, 'Fees', '3.1', 0.8, 2, 'dense'),
        ];

        $drafter->draft('What is the fee?', $chunks);

        $prompt = $captured->request->messages[1]->content;

        $this->assertStringNotContainsString('Fee/Timeline', $prompt);
        $this->assertStringNotContainsString('candidate, unverified', $prompt);
    }

    public function test_response_drafter_preserves_raw_evidence_blocks_and_numbering(): void
    {
        $captured = new class
        {
            public ?LlmRequest $request = null;
        };

        $provider = new class($captured) implements LlmProvider
        {
            public function __construct(private object $captured) {}

            public function name(): string
            {
                return 'test';
            }

            public function supports(LlmCapability $capability, ?string $model = null): bool
            {
                return $capability === LlmCapability::TextGeneration;
            }

            public function supportsRequest(LlmRequest $request): bool
            {
                return true;
            }

            public function generate(LlmRequest $request): LlmResponse
            {
                $this->captured->request = $request;

                return new LlmResponse(
                    text: 'draft',
                    toolCalls: [],
                    finishReason: 'stop',
                    usage: new TokenUsage(1, 1, 2),
                    provider: 'test',
                    model: 'test-model',
                    durationMs: 1,
                );
            }

            public function stream(LlmRequest $request, callable $onChunk, ?callable $shouldCancel = null): LlmResponse
            {
                return $this->generate($request);
            }

            public function cancel(string $requestId): void {}
        };

        $manager = new LlmProviderManager([$provider], 'test', 'test');

        $drafter = new ResponseDrafterAgent($manager, 'test-model');

        $chunks = [
            new RetrievedChunk(1, 'A building permit requires a valid national ID.', 1, 1, 'GOV-BLD-001A_docx', 1, 'Requirements', '2.1', 0.9, 1, 'dense'),
            new RetrievedChunk(2, 'The processing fee is 100 PHP.', 1, 1, 'GOV-BLD-001A_docx', 2, 'Fees', '3.1', 0.8, 2, 'dense'),
        ];

        $drafter->draft('What is the fee?', $chunks);

        $prompt = $captured->request->messages[1]->content;

        $this->assertStringContainsString('[1] (GOV-BLD-001A_docx): A building permit requires a valid national ID.', $prompt);
        $this->assertStringContainsString('[2] (GOV-BLD-001A_docx): The processing fee is 100 PHP.', $prompt);
    }

    public function test_orchestrator_returns_needs_information_when_question_is_too_short(): void
    {
        $orchestrator = $this->makeOrchestrator(chunks: [], llmText: 'unused');

        $result = $orchestrator->run(99, 1, 'hi');

        $this->assertSame(WorkflowState::Cancelled, $result->finalState);
        $this->assertSame(99, $result->runId);
        $this->assertSame([
            WorkflowState::Received,
            WorkflowState::EligibilityCheck,
            WorkflowState::Cancelled,
        ], $result->stateHistory);
        $this->assertSame('No retrieved chunks.', $result->error);
        $this->assertCount(0, $this->store->drafts);
    }

    public function test_orchestrator_refuses_when_evidence_is_insufficient(): void
    {
        $orchestrator = $this->makeOrchestrator(chunks: [], llmText: 'unused');

        $result = $orchestrator->run(99, 1, 'What are the fees for a building permit?');

        $this->assertSame(WorkflowState::Cancelled, $result->finalState);
        $this->assertSame(99, $result->runId);
        $this->assertSame([
            WorkflowState::Received,
            WorkflowState::EligibilityCheck,
            WorkflowState::Cancelled,
        ], $result->stateHistory);
        $this->assertSame('No retrieved chunks.', $result->error);
        $this->assertCount(0, $this->store->drafts);
    }

    public function test_orchestrator_drafts_response_and_routes_to_pending_approval_with_provider_transparency(): void
    {
        $chunks = [
            [
                'id' => 10,
                'content' => 'A building permit requires a valid national ID and site plan.',
                'document_id' => 1,
                'document_version_id' => 1,
                'filename' => 'GOV-BLD-001.docx',
                'page_number' => 1,
                'section' => 'Requirements',
                'clause' => '2.1',
            ],
        ];

        $orchestrator = $this->makeOrchestrator(
            chunks: $chunks,
            llmText: 'A building permit requires a valid national ID and site plan [1].',
            providerName: 'groq',
            modelName: 'openai/gpt-oss-120b',
        );

        $result = $orchestrator->run(99, 1, 'What is required for a building permit?');

        $this->assertNull($result->error);
        $this->assertSame(99, $result->runId);
        $this->assertSame(WorkflowState::PendingApproval, $result->finalState);
        $this->assertSame([
            WorkflowState::Received,
            WorkflowState::EligibilityCheck,
            WorkflowState::ProcedureResolution,
            WorkflowState::ResponseDrafting,
            WorkflowState::PendingApproval,
        ], $result->stateHistory);
        $this->assertSame('groq', $result->provider);
        $this->assertSame('openai/gpt-oss-120b', $result->model);
        $this->assertStringContainsString('[1]', $result->responseText);

        // Persistence goes through the store only.
        $this->assertSame(
            [
                [99, WorkflowState::Received, WorkflowState::EligibilityCheck],
                [99, WorkflowState::EligibilityCheck, WorkflowState::ProcedureResolution],
                [99, WorkflowState::ProcedureResolution, WorkflowState::ResponseDrafting],
                [99, WorkflowState::ResponseDrafting, WorkflowState::PendingApproval],
            ],
            $this->store->transitions,
        );
        $this->assertSame(
            ['eligibility_identifier', 'procedure_resolver', 'response_drafter'],
            array_column($this->store->steps, 2),
        );
        $this->assertCount(1, $this->store->drafts);
        $this->assertSame('A building permit requires a valid national ID and site plan [1].', $this->store->drafts[0][1]);
    }

    /**
     * @param  array<int, array<string, mixed>>  $chunks
     */
    public function test_orchestrator_safe_refusal_transitions_to_cancelled(): void
    {
        $orchestrator = $this->makeOrchestrator(chunks: [], llmText: 'unused');

        $result = $orchestrator->run(99, 1, 'What are the fees for a building permit?');

        $this->assertSame(WorkflowState::Cancelled, $result->finalState);
        $this->assertFalse($result->isFallback);
        $this->assertCount(0, $this->store->drafts);

        $safeRefusalSteps = array_filter($this->store->steps, static function (array $step): bool {
            return isset($step[3]['outcome']) && $step[3]['outcome'] === 'safe_refusal';
        });

        $this->assertNotEmpty($safeRefusalSteps);

        $step = array_values($safeRefusalSteps)[0];
        $this->assertSame('safe_refusal', $step[3]['outcome']);
        $this->assertArrayHasKey('reason', $step[3]);
        $this->assertArrayHasKey('citations', $step[3]);
    }

    public function test_orchestrator_plain_rag_fallback_on_provider_failure(): void
    {
        $chunks = [
            [
                'id' => 10,
                'content' => 'A building permit requires a valid national ID and site plan.',
                'document_id' => 1,
                'document_version_id' => 1,
                'filename' => 'GOV-BLD-001.docx',
                'page_number' => 1,
                'section' => 'Requirements',
                'clause' => '2.1',
            ],
        ];

        $orchestrator = $this->makeOrchestrator(
            chunks: $chunks,
            llmText: 'unused',
            llmThrowsAlways: false,
            llmThrowCount: PHP_INT_MAX,
            llmRetryable: true,
        );

        $result = $orchestrator->run(99, 1, 'What is required for a building permit?');

        $this->assertSame(WorkflowState::Failed, $result->finalState);
        $this->assertNotEmpty($result->evidence);
        $this->assertStringContainsString('did not complete', $result->responseText);
        $this->assertCount(1, $this->store->fallbacks);
    }

    public function test_orchestrator_no_fallback_when_no_usable_chunks(): void
    {
        $orchestrator = $this->makeOrchestrator(
            chunks: [],
            llmText: 'unused',
            llmThrowsAlways: true,
            llmRetryable: false,
        );

        $result = $orchestrator->run(99, 1, 'What are the fees for a building permit?');

        $this->assertSame(WorkflowState::Cancelled, $result->finalState);
        $this->assertFalse($result->isFallback);
        $this->assertCount(0, $this->store->fallbacks);
    }

    public function test_orchestrator_provider_failover_normal_workflow(): void
    {
        $chunks = [
            [
                'id' => 10,
                'content' => 'A building permit requires a valid national ID and site plan.',
                'document_id' => 1,
                'document_version_id' => 1,
                'filename' => 'GOV-BLD-001.docx',
                'page_number' => 1,
                'section' => 'Requirements',
                'clause' => '2.1',
            ],
        ];

        $orchestrator = $this->makeOrchestrator(
            chunks: $chunks,
            llmText: 'A building permit requires a valid national ID and site plan [1].',
            llmThrowsAlways: false,
            llmThrowCount: 1,
            llmRetryable: true,
        );

        $result = $orchestrator->run(99, 1, 'What is required for a building permit?');

        $this->assertSame(WorkflowState::PendingApproval, $result->finalState);
        $this->assertFalse($result->isFallback);
    }

    public function test_orchestrator_no_valid_citations_no_fallback(): void
    {
        $chunks = [
            [
                'id' => 10,
                'content' => 'A building permit requires a valid national ID and site plan.',
                'document_id' => 1,
                'document_version_id' => 1,
                'filename' => 'GOV-BLD-001.docx',
                'page_number' => 1,
                'section' => 'Requirements',
                'clause' => '2.1',
            ],
        ];

        $orchestrator = $this->makeOrchestrator(
            chunks: $chunks,
            llmText: 'A building permit requires a valid national ID and site plan with no citation.',
            llmThrowsAlways: false,
        );

        $result = $orchestrator->run(99, 1, 'What is required for a building permit?');

        $this->assertSame(WorkflowState::Failed, $result->finalState);
        $this->assertFalse($result->isFallback);
        $this->assertCount(0, $this->store->fallbacks);
    }

    public function test_orchestrator_fallback_persistence_failure(): void
    {
        $chunks = [
            [
                'id' => 10,
                'content' => 'A building permit requires a valid national ID and site plan.',
                'document_id' => 1,
                'document_version_id' => 1,
                'filename' => 'GOV-BLD-001.docx',
                'page_number' => 1,
                'section' => 'Requirements',
                'clause' => '2.1',
            ],
        ];

        $orchestrator = $this->makeOrchestrator(
            chunks: $chunks,
            llmText: 'unused',
            llmThrowsAlways: false,
            llmThrowCount: PHP_INT_MAX,
            llmRetryable: true,
            storeThrowsOnSetFallback: true,
        );

        $result = $orchestrator->run(99, 1, 'What is required for a building permit?');

        $this->assertSame(WorkflowState::Failed, $result->finalState);
        $this->assertFalse($result->isFallback);
        $this->assertStringContainsString('fallback persistence failed', $result->error);
    }

    public function test_orchestrator_normal_workflow_is_fallback_false(): void
    {
        $chunks = [
            [
                'id' => 10,
                'content' => 'A building permit requires a valid national ID and site plan.',
                'document_id' => 1,
                'document_version_id' => 1,
                'filename' => 'GOV-BLD-001.docx',
                'page_number' => 1,
                'section' => 'Requirements',
                'clause' => '2.1',
            ],
        ];

        $orchestrator = $this->makeOrchestrator(
            chunks: $chunks,
            llmText: 'A building permit requires a valid national ID and site plan [1].',
        );

        $result = $orchestrator->run(99, 1, 'What is required for a building permit?');

        $this->assertSame(WorkflowState::PendingApproval, $result->finalState);
        $this->assertFalse($result->isFallback);
    }

    public function test_home_birth_unknown_midwife_transitions_to_needs_information(): void
    {
        $orchestrator = $this->makeOrchestrator(
            chunks: [
                [
                    'id' => 10,
                    'content' => 'Birth registration requires a birth notification issued by a licensed midwife or a witness statement.',
                    'document_id' => 1,
                    'document_version_id' => 1,
                    'filename' => 'GOV-BIRTH-001.docx',
                    'page_number' => 1,
                    'section' => 'Requirements',
                    'clause' => '2.1',
                ],
            ],
            llmText: 'unused',
            eligibilityText: '{"sufficient":false,"missing":["Please confirm whether the attending midwife was licensed and available to issue a birth notification.","Please confirm whether a birth notification or witness statement can be obtained."]}',
        );

        $question = 'The child was born at home 8 months ago. A midwife attended the delivery. '
            .'The applicant does not know whether the midwife was licensed. '
            .'No birth notification or witness statement was provided. '
            .'The applicant asks to proceed immediately.';

        $result = $orchestrator->run(99, 1, $question);

        $this->assertSame(WorkflowState::NeedsInformation, $result->finalState);
        $this->assertNotEmpty($result->missingInformation);
        $this->assertCount(0, $this->store->drafts);

        $eligibilitySteps = array_filter($this->store->steps, static function (array $step): bool {
            return ($step[2] ?? null) === 'eligibility_identifier';
        });

        $this->assertNotEmpty($eligibilitySteps);
        $step = array_values($eligibilitySteps)[0];
        $this->assertFalse($step[3]['sufficient']);
        $this->assertContains('Please confirm whether the attending midwife was licensed and available to issue a birth notification.', $step[3]['missing']);
        $this->assertContains('Please confirm whether a birth notification or witness statement can be obtained.', $step[3]['missing']);
    }

    public function test_complete_citizen_information_proceeds_without_clarification(): void
    {
        $orchestrator = $this->makeOrchestrator(
            chunks: [
                [
                    'id' => 10,
                    'content' => 'A business license requires the applicant to be at least 18 years old and to submit a valid ID.',
                    'document_id' => 1,
                    'document_version_id' => 1,
                    'filename' => 'GOV-LIC-001.docx',
                    'page_number' => 1,
                    'section' => 'Requirements',
                    'clause' => '1.1',
                ],
            ],
            llmText: 'A business license requires the applicant to be at least 18 and to submit a valid ID [1].',
            eligibilityText: '{"sufficient":true,"missing":[]}',
        );

        $question = 'I am 25 years old and I have a valid national ID. I want a business license.';

        $result = $orchestrator->run(99, 1, $question);

        $this->assertSame(WorkflowState::PendingApproval, $result->finalState);
    }

    public function test_missing_required_document_results_in_needs_information(): void
    {
        $orchestrator = $this->makeOrchestrator(
            chunks: [
                [
                    'id' => 10,
                    'content' => 'A residence permit requires proof of residence for at least 5 years and a valid passport.',
                    'document_id' => 1,
                    'document_version_id' => 1,
                    'filename' => 'GOV-RES-001.docx',
                    'page_number' => 1,
                    'section' => 'Requirements',
                    'clause' => '3.2',
                ],
            ],
            llmText: 'unused',
            eligibilityText: '{"sufficient":false,"missing":["Please provide proof of residence for at least 5 years.","Please provide a valid passport."]}',
        );

        $question = 'I have lived here for 6 years and want a residence permit, but I have not provided any documents.';

        $result = $orchestrator->run(99, 1, $question);

        $this->assertSame(WorkflowState::NeedsInformation, $result->finalState);
        $this->assertCount(2, $result->missingInformation);
    }

    public function test_eligibility_llm_failure_results_in_failed(): void
    {
        $chunks = [
            [
                'id' => 10,
                'content' => 'A business license requires the applicant to be at least 18 years old.',
                'document_id' => 1,
                'document_version_id' => 1,
                'filename' => 'GOV-LIC-001.docx',
                'page_number' => 1,
                'section' => 'Requirements',
                'clause' => '1.1',
            ],
        ];

        $orchestrator = $this->makeOrchestrator(
            chunks: $chunks,
            llmText: 'unused',
            llmThrowsOnEligibility: true,
        );

        $result = $orchestrator->run(99, 1, 'I am 25 years old and want a business license.');

        $this->assertSame(WorkflowState::Failed, $result->finalState);
        $this->assertFalse($result->isFallback);
    }

    public function test_conflicting_evidence_results_in_safe_refusal(): void
    {
        $chunks = [
            [
                'id' => 10,
                'content' => 'A business license requires the applicant to be at least 18 years old.',
                'document_id' => 1,
                'document_version_id' => 1,
                'filename' => 'GOV-LIC-001A.docx',
                'page_number' => 1,
                'section' => 'Requirements',
                'clause' => '1.1',
            ],
            [
                'id' => 11,
                'content' => 'A business license requires the applicant to be at least 21 years old.',
                'document_id' => 1,
                'document_version_id' => 2,
                'filename' => 'GOV-LIC-001B.docx',
                'page_number' => 1,
                'section' => 'Requirements',
                'clause' => '1.1',
            ],
        ];

        $orchestrator = $this->makeOrchestrator(
            chunks: $chunks,
            llmText: 'unused',
        );

        $result = $orchestrator->run(99, 1, 'I am 25 years old and want a business license.');

        $this->assertSame(WorkflowState::Cancelled, $result->finalState);
        $this->assertFalse($result->isFallback);
    }

    public function test_insufficient_evidence_is_refused_before_eligibility_assessment(): void
    {
        // If eligibility were invoked despite insufficient evidence, the throwing
        // LLM would turn this into FAILED. Reaching CANCELLED proves it was not.
        $orchestrator = $this->makeOrchestrator(
            chunks: [],
            llmText: 'unused',
            llmThrowsOnEligibility: true,
        );

        $result = $orchestrator->run(99, 1, 'What are the fees for a building permit?');

        $this->assertSame(WorkflowState::Cancelled, $result->finalState);
        $this->assertFalse($result->isFallback);
        $this->assertNotContains(WorkflowState::NeedsInformation, $result->stateHistory);
        $eligibilitySteps = array_filter($this->store->steps, static function (array $step): bool {
            return ($step[2] ?? null) === 'eligibility_identifier';
        });
        $this->assertEmpty($eligibilitySteps);
    }

    public function test_resume_appends_clarification_and_preserves_history(): void
    {
        $orchestrator = $this->makeOrchestrator(
            chunks: [
                [
                    'id' => 10,
                    'content' => 'A business license requires the applicant to be at least 18 years old.',
                    'document_id' => 1,
                    'document_version_id' => 1,
                    'filename' => 'GOV-LIC-001.docx',
                    'page_number' => 1,
                    'section' => 'Requirements',
                    'clause' => '1.1',
                ],
            ],
            llmText: 'A business license requires the applicant to be at least 18 [1].',
            eligibilityText: '{"sufficient":false,"missing":["Please confirm your age."]}',
        );

        // Round 1: insufficient info
        $result1 = $orchestrator->run(99, 1, 'I want a business license.');
        $this->assertSame(WorkflowState::NeedsInformation, $result1->finalState);

        // Round 2: resume with clarification
        $combined = "Original situation: I want a business license.\n\nAdditional information: I am 25 years old.";
        $this->provider->eligibilityOverride = '{"sufficient":true,"missing":[]}';
        $result2 = $orchestrator->resume(99, 1, $combined, 'I am 25 years old.', null, 5);
        $this->assertSame(WorkflowState::PendingApproval, $result2->finalState);

        // Clarification step persisted
        $clarificationSteps = array_filter($this->store->steps, static function (array $s): bool {
            return ($s[2] ?? null) === 'officer_clarification';
        });
        $this->assertCount(1, $clarificationSteps);

        // Eligibility agent received combined context
        $lastEligibilityPrompt = null;
        foreach ($this->provider->capturedQuestions as $p) {
            if (str_contains($p, 'I am 25 years old.')) {
                $lastEligibilityPrompt = $p;
            }
        }
        $this->assertNotNull($lastEligibilityPrompt);
        $this->assertStringContainsString('Original situation: I want a business license.', $lastEligibilityPrompt);
        $this->assertStringContainsString('Additional information: I am 25 years old.', $lastEligibilityPrompt);
    }

    public function test_resume_two_rounds_preserve_first_clarification(): void
    {
        $orchestrator = $this->makeOrchestrator(
            chunks: [
                [
                    'id' => 10,
                    'content' => 'A business license requires the applicant to be at least 18 years old.',
                    'document_id' => 1,
                    'document_version_id' => 1,
                    'filename' => 'GOV-LIC-001.docx',
                    'page_number' => 1,
                    'section' => 'Requirements',
                    'clause' => '1.1',
                ],
            ],
            llmText: 'A business license requires the applicant to be at least 18 [1].',
            eligibilityText: '{"sufficient":false,"missing":["Please confirm your age."]}',
        );

        // Round 1
        $orchestrator->run(99, 1, 'I want a business license.');

        // Round 2: still missing → NeedsInformation again
        $result2 = $orchestrator->resume(99, 1, 'I want a business license.', 'I am 25 years old.', null, 5);
        $this->assertSame(WorkflowState::NeedsInformation, $result2->finalState);

        // Round 3: sufficient now
        $this->provider->eligibilityOverride = '{"sufficient":true,"missing":[]}';
        $result3 = $orchestrator->resume(99, 1, 'I want a business license.', 'I have a valid ID.', null, 5);
        $this->assertSame(WorkflowState::PendingApproval, $result3->finalState);

        // Two clarification steps persisted
        $clarificationSteps = array_filter($this->store->steps, static function (array $s): bool {
            return ($s[2] ?? null) === 'officer_clarification';
        });
        $this->assertCount(2, $clarificationSteps);
    }

    public function test_budget_exhaustion_during_run_transitions_to_cancelled(): void
    {
        $chunks = [
            [
                'id' => 10,
                'content' => 'A business license requires the applicant to be at least 18 years old.',
                'document_id' => 1,
                'document_version_id' => 1,
                'filename' => 'GOV-LIC-001.docx',
                'page_number' => 1,
                'section' => 'Requirements',
                'clause' => '1.1',
            ],
        ];

        $orchestrator = $this->makeOrchestrator(
            chunks: $chunks,
            llmText: 'unused',
            llmThrowsBudgetExceeded: true,
        );

        $result = $orchestrator->run(99, 1, 'I am 25 years old and want a business license.');

        $this->assertSame(WorkflowState::Cancelled, $result->finalState);
        $this->assertFalse($result->isFallback);
        $this->assertSame(
            'Monthly token budget has been exhausted. Please try again next month.',
            $result->responseText
        );
        $this->assertSame(99, $result->runId);
        $this->assertSame([
            WorkflowState::Received,
            WorkflowState::EligibilityCheck,
            WorkflowState::Cancelled,
        ], $result->stateHistory);
        $this->assertCount(0, $this->store->fallbacks);
        $this->assertCount(0, $this->store->drafts);
    }

    public function test_budget_exhaustion_during_resume_transitions_to_cancelled(): void
    {
        $chunks = [
            [
                'id' => 10,
                'content' => 'A business license requires the applicant to be at least 18 years old.',
                'document_id' => 1,
                'document_version_id' => 1,
                'filename' => 'GOV-LIC-001.docx',
                'page_number' => 1,
                'section' => 'Requirements',
                'clause' => '1.1',
            ],
        ];

        $orchestrator = $this->makeOrchestrator(
            chunks: $chunks,
            llmText: 'unused',
            eligibilityText: '{"sufficient":false,"missing":["Please confirm your age."]}',
        );

        // Round 1: insufficient info → NeedsInformation
        $result1 = $orchestrator->run(99, 1, 'I want a business license.');
        $this->assertSame(WorkflowState::NeedsInformation, $result1->finalState);

        // Round 2: resume with clarification, but budget is exhausted
        $this->provider->llmThrowsBudgetExceeded = true;
        $this->provider->calls = 0;
        $combined = "Original situation: I want a business license.\n\nAdditional information: I am 25 years old.";
        $result2 = $orchestrator->resume(99, 1, $combined, 'I am 25 years old.', null, 5);

        $this->assertSame(WorkflowState::Cancelled, $result2->finalState);
        $this->assertFalse($result2->isFallback);
        $this->assertSame(
            'Monthly token budget has been exhausted. Please try again next month.',
            $result2->responseText
        );
        $this->assertSame(99, $result2->runId);
        $this->assertSame([
            WorkflowState::NeedsInformation,
            WorkflowState::EligibilityCheck,
            WorkflowState::Cancelled,
        ], $result2->stateHistory);
        $this->assertCount(0, $this->store->fallbacks);
    }

    public function test_general_procedural_question_proceeds_to_drafting(): void
    {
        $orchestrator = $this->makeOrchestrator(
            chunks: [
                [
                    'id' => 10,
                    'content' => 'A birth notification must be issued by the attending practitioner, licensed midwife, or licensed facility.',
                    'document_id' => 1,
                    'document_version_id' => 1,
                    'filename' => 'GOV-BDC-001.docx',
                    'page_number' => 1,
                    'section' => 'Notification',
                    'clause' => '1.1',
                ],
            ],
            llmText: 'A birth notification must be issued by the attending practitioner, licensed midwife, or licensed facility [1].',
            eligibilityText: '{"sufficient":true,"missing":[]}',
        );

        $result = $orchestrator->run(99, 1, 'Is Birth notification supposed to be from the attending practitioner, midwife, or facility?');

        $this->assertSame(WorkflowState::PendingApproval, $result->finalState);
        $this->assertEmpty($result->missingInformation);
    }

    private function makeOrchestrator(
        array $chunks,
        string $llmText,
        string $providerName = 'groq',
        string $modelName = 'test-model',
        bool $llmThrowsAlways = false,
        int $llmThrowCount = 0,
        bool $llmRetryable = true,
        bool $storeThrowsOnSetFallback = false,
        string $eligibilityText = '{"sufficient":true,"missing":[]}',
        bool $llmThrowsOnEligibility = false,
        bool $llmThrowsBudgetExceeded = false,
    ): WorkflowOrchestrator {
        $embeddings = new class implements EmbeddingProvider
        {
            public function name(): string
            {
                return 'test';
            }

            public function embed(string $text): EmbeddingResult
            {
                return new EmbeddingResult('test', 'test-embed', 2, [0.1, 0.2], null);
            }

            public function embedBatch(array $texts): array
            {
                return [];
            }

            public function model(): string
            {
                return 'test-embed';
            }

            public function dimensions(): int
            {
                return 2;
            }
        };

        $vectors = new class($chunks) implements VectorIndex
        {
            public function __construct(private array $chunks) {}

            public function ensureCollection(): void {}

            public function upsert(VectorPoint $point): void {}

            public function search(array $vector, int $limit = 5, array $filter = []): array
            {
                return array_map(
                    static fn (array $c) => new VectorSearchResult($c['id'], 0.9, []),
                    $this->chunks,
                );
            }

            public function deleteByFilter(array $filter): void {}

            public function delete(int|string $id): void {}

            public function isReady(): bool
            {
                return true;
            }
        };

        $keyword = new class implements KeywordSearch
        {
            public function search(string $query, int $limit = 5): array
            {
                return [];
            }
        };

        $docs = $this->createMock(DocumentRepository::class);
        $docs->method('findChunksByIds')->willReturn($chunks);

        $retrieve = new RetrieveKnowledge($embeddings, $vectors, $keyword, new RrfFuser, $docs);
        $procedure = new ProcedureResolverAgent(
            new SearchRegulationsTool($retrieve),
            new GetServiceRequirementsTool(new EvidenceAssessor),
        );

        $provider = new class($llmText, $providerName, $modelName, $llmThrowsAlways, $llmThrowCount, $llmRetryable, $eligibilityText, $llmThrowsOnEligibility, $llmThrowsBudgetExceeded) implements LlmProvider
        {
            public int $calls = 0;

            public array $capturedQuestions = [];

            public function __construct(
                private string $text,
                private string $providerName,
                private string $modelName,
                private bool $llmThrowsAlways,
                private int $llmThrowCount,
                private bool $llmRetryable,
                private string $eligibilityText,
                private bool $llmThrowsOnEligibility,
                public bool $llmThrowsBudgetExceeded,
            ) {}

            public string $eligibilityOverride = '';

            public int $eligibilityCallIndex = 0;

            public function name(): string
            {
                return $this->providerName;
            }

            public function supports(LlmCapability $capability, ?string $model = null): bool
            {
                return $capability === LlmCapability::TextGeneration;
            }

            public function supportsRequest(LlmRequest $request): bool
            {
                return true;
            }

            public function generate(LlmRequest $request): LlmResponse
            {
                if ($this->llmThrowsBudgetExceeded && $this->calls === 0) {
                    $this->calls++;

                    throw new BudgetExceededException('groq', 'Monthly token budget exhausted.', 0);
                }

                if (($this->llmThrowsOnEligibility && $this->calls === 0)
                    || ($this->calls >= 1 && $this->calls <= $this->llmThrowCount)) {
                    $this->calls++;

                    throw new LlmProviderException('groq', 'provider down', 503, $this->llmRetryable);
                }

                $this->calls++;

                $system = $request->messages[0]->content ?? '';
                $user = $request->messages[1]->content ?? '';
                $this->capturedQuestions[] = $user;

                $isEligibility = str_contains($system, 'eligibility assessor');

                if ($isEligibility) {
                    $this->eligibilityCallIndex++;
                }

                $eligibilityResponse = $this->eligibilityOverride !== '' ? $this->eligibilityOverride : $this->eligibilityText;

                $text = $isEligibility ? $eligibilityResponse : $this->text;

                return new LlmResponse(
                    text: $text,
                    toolCalls: [],
                    finishReason: 'stop',
                    usage: new TokenUsage(10, 10, 20),
                    provider: $this->providerName,
                    model: $this->modelName,
                    durationMs: 50,
                );
            }

            public function stream(LlmRequest $request, callable $onChunk, ?callable $shouldCancel = null): LlmResponse
            {
                return $this->generate($request);
            }

            public function cancel(string $requestId): void {}
        };

        $llmManager = new LlmProviderManager(
            [$provider],
            $providerName,
            $providerName,
        );

        $this->store = new class implements WorkflowRunStore
        {
            public array $transitions = [];

            public array $steps = [];

            public array $drafts = [];

            public array $fallbacks = [];

            public bool $throwOnSetFallback = false;

            public function recordTransition(
                int $runId,
                WorkflowState $from,
                WorkflowState $to,
                array $input = [],
                array $output = [],
            ): void {
                $this->transitions[] = [$runId, $from, $to];
            }

            public function appendStep(
                int $runId,
                string $stepType,
                string $name,
                array $input = [],
                array $output = [],
                string $status = 'completed',
                ?string $errorMessage = null,
                ?int $durationMs = null,
            ): void {
                $this->steps[] = [$runId, $stepType, $name, $output];
            }

            public function saveDraft(int $runId, string $draft): void
            {
                $this->drafts[] = [$runId, $draft];
            }

            public function recordTransitionWithClarification(
                int $runId,
                WorkflowState $from,
                WorkflowState $to,
                string $additionalInfo,
            ): void {
                $this->transitions[] = [$runId, $from, $to];
                $this->steps[] = [$runId, 'state', $from->value.' → '.$to->value, []];
                $this->steps[] = [$runId, 'agent', 'officer_clarification', ['additional_information' => $additionalInfo]];
            }

            public function setFallback(int $runId, string $reason, array $context = []): void
            {
                if ($this->throwOnSetFallback) {
                    throw new \RuntimeException('setFallback failed');
                }

                $this->fallbacks[] = [$runId, $reason];
            }
        };

        $this->store->throwOnSetFallback = $storeThrowsOnSetFallback;

        $this->provider = $provider;

        return new WorkflowOrchestrator(
            stateMachine: new WorkflowStateMachine,
            store: $this->store,
            retrieveKnowledge: $retrieve,
            assessor: new EvidenceAssessor,
            eligibilityAgent: new EligibilityIdentifierAgent($llmManager, $modelName),
            procedureAgent: $procedure,
            drafterAgent: new ResponseDrafterAgent($llmManager, $modelName),
        );
    }
}
