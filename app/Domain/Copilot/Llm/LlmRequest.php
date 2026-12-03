<?php

namespace App\Domain\Copilot\Llm;

final readonly class LlmRequest
{
    /**
     * @param  array<int, LlmMessage>  $messages
     * @param  array<int, LlmTool>  $tools
     * @param  array<string, mixed>|null  $responseSchema
     * @param  int|null  $userId  Owning user for budget enforcement.
     * @param  int|null  $workflowRunId  Workflow run for ledger attribution.
     * @param  string|null  $step  Workflow step name for ledger attribution.
     * @param  int  $attemptNumber  Sequential attempt number across retries/fallback.
     * @param  string|null  $correlationId  Workflow correlation ID for end-to-end tracing.
     */
    public function __construct(
        public string $model,
        public array $messages,
        public array $tools = [],
        public ?array $responseSchema = null,
        public ?float $temperature = null,
        public ?int $maxTokens = null,
        public ?int $userId = null,
        public ?int $workflowRunId = null,
        public ?string $step = null,
        public int $attemptNumber = 0,
        public ?string $correlationId = null,
    ) {}
}
