<?php

namespace App\Application\Copilot\Workflow;

use App\Domain\Copilot\Retrieval\RetrievedChunk;
use App\Domain\Copilot\WorkflowState;

/**
 * Structured output returned by the WorkflowOrchestrator.
 */
final class WorkflowResult
{
    /**
     * @param  list<WorkflowState>  $stateHistory
     * @param  array<int, RetrievedChunk>  $evidence
     * @param  array<int, string>  $missingInformation
     */
    public function __construct(
        public readonly WorkflowState $finalState,
        public readonly array $stateHistory,
        public readonly string $responseText,
        public readonly array $evidence = [],
        public readonly array $missingInformation = [],
        public readonly ?string $provider = null,
        public readonly ?string $model = null,
        public readonly ?string $error = null,
        public readonly ?int $runId = null,
        public readonly bool $isFallback = false,
    ) {}
}
