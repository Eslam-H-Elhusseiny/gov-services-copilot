<?php

namespace App\Application\Copilot\Answer;

final readonly class AnswerRequest
{
    public function __construct(
        public int $userId,
        public string $question,
        public int $limit = 5,
    ) {}
}
