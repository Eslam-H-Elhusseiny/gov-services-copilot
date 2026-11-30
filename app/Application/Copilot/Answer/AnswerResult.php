<?php

namespace App\Application\Copilot\Answer;

use App\Domain\Copilot\Retrieval\RetrievedChunk;

final readonly class AnswerResult
{
    /**
     * @param  array<int, int>  $citedChunkIds
     * @param  array<int, RetrievedChunk>  $retrievedChunks
     */
    public function __construct(
        public AnswerStatus $status,
        public string $answer,
        public array $citedChunkIds,
        public array $retrievedChunks,
        public ?AnswerDiagnostics $diagnostics = null,
    ) {}
}
