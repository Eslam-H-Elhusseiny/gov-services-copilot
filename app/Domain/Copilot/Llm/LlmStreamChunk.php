<?php

namespace App\Domain\Copilot\Llm;

final readonly class LlmStreamChunk
{
    public function __construct(
        public string $delta,
        public bool $isComplete = false,
        public ?string $finishReason = null,
        public ?TokenUsage $usage = null,
    ) {}
}
