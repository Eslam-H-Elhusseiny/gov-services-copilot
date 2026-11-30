<?php

namespace App\Application\Copilot\Answer;

use RuntimeException;

final class AnswerGenerationException extends RuntimeException
{
    public function __construct(public string $provider, string $safeMessage)
    {
        parent::__construct($safeMessage);
    }
}
