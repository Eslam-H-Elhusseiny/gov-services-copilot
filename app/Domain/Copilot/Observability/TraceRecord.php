<?php

namespace App\Domain\Copilot\Observability;

/**
 * Framework-independent trace record for a single provider invocation.
 * Correlated to a workflow via workflowRunId (no dedicated correlation column).
 */
final readonly class TraceRecord
{
    public function __construct(
        public ?int $workflowRunId,
        public ?int $userId,
        public ?string $agent,
        public string $provider,
        public string $model,
        public ?int $inputTokens,
        public ?int $outputTokens,
        public int $durationMs,
        public string $status,
        public ?string $errorMessage,
    ) {}
}
