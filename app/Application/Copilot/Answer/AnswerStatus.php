<?php

namespace App\Application\Copilot\Answer;

enum AnswerStatus: string
{
    case Answered = 'answered';
    case Refused = 'refused';
    case ClarificationRequired = 'clarification_required';
}
