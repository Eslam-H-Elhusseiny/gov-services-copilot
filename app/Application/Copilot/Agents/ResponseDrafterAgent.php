<?php

namespace App\Application\Copilot\Agents;

use App\Application\Copilot\Llm\LlmProviderManager;
use App\Domain\Copilot\Llm\LlmMessage;
use App\Domain\Copilot\Llm\LlmRequest;
use App\Domain\Copilot\Llm\LlmResponse;
use App\Domain\Copilot\Llm\LlmStreamChunk;
use App\Domain\Copilot\Retrieval\RetrievedChunk;

/**
 * FR-04 Agent 3: Drafts a grounded official response from validated evidence
 * while preserving provider and model transparency. The drafter relies only on
 * the retrieved evidence blocks; no separately extracted fee/timeline summary
 * is appended, because the retrieval flow does not provide a reliable service
 * identity to scope such extraction.
 */
final class ResponseDrafterAgent
{
    private const SYSTEM_PROMPT = <<<'TXT'
You are a government services assistant. Draft a concise, accurate response using ONLY the supplied evidence blocks.
Never invent eligibility conditions, fees, timelines, or required documents.
Cite factual claims using [1], [2], ... in the exact order of the supplied evidence.
TXT;

    public function __construct(
        private LlmProviderManager $llm,
        private string $defaultModel,
    ) {}

    /**
     * @param  array<int, RetrievedChunk>  $chunks
     */
    public function draft(string $question, array $chunks, ?string $model = null, int $userId = 0, int $workflowRunId = 0, ?string $correlationId = null): LlmResponse
    {
        $evidenceLines = [];

        foreach (array_values($chunks) as $index => $chunk) {
            $num = $index + 1;
            $evidenceLines[] = "[{$num}] ({$chunk->filename}): {$chunk->content}";
        }

        $userPrompt = "Question: {$question}\n\nEvidence:\n".implode("\n\n", $evidenceLines);

        $request = new LlmRequest(
            messages: [
                new LlmMessage('system', self::SYSTEM_PROMPT),
                new LlmMessage('user', $userPrompt),
            ],
            model: $model ?? $this->defaultModel,
            temperature: 0.2,
            maxTokens: 800,
            userId: $userId > 0 ? $userId : null,
            workflowRunId: $workflowRunId > 0 ? $workflowRunId : null,
            step: 'response_drafter',
            attemptNumber: 1,
            correlationId: $correlationId,
        );

        return $this->llm->generate($request);
    }

    /**
     * @param  array<int, RetrievedChunk>  $chunks
     * @param  callable(LlmStreamChunk): void  $onChunk
     * @param  (callable(): bool)|null  $shouldCancel
     */
    public function draftStream(
        string $question,
        array $chunks,
        callable $onChunk,
        ?callable $shouldCancel = null,
        ?string $model = null,
    ): LlmResponse {
        $evidenceLines = [];

        foreach (array_values($chunks) as $index => $chunk) {
            $num = $index + 1;
            $evidenceLines[] = "[{$num}] ({$chunk->filename}): {$chunk->content}";
        }

        $userPrompt = "Question: {$question}\n\nEvidence:\n".implode("\n\n", $evidenceLines);

        $request = new LlmRequest(
            messages: [
                new LlmMessage('system', self::SYSTEM_PROMPT),
                new LlmMessage('user', $userPrompt),
            ],
            model: $model ?? $this->defaultModel,
            temperature: 0.2,
            maxTokens: 800,
        );

        return $this->llm->stream($request, $onChunk, $shouldCancel);
    }
}
