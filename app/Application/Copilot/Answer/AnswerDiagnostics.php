<?php

namespace App\Application\Copilot\Answer;

/**
 * Application-level diagnostics for a single answer generation. Contains no
 * Golden Set / evaluation metadata and no secrets.
 */
final readonly class AnswerDiagnostics
{
    public function __construct(
        public array $retrieval,
        public array $request,
        public array $rawResponse,
        public array $citations,
        public array $assessment,
        public array $final,
        public array $pipeline,
    ) {}
}
