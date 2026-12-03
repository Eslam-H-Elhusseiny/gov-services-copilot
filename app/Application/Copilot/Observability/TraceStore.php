<?php

namespace App\Application\Copilot\Observability;

use App\Domain\Copilot\Observability\TraceRecord;

/**
 * Application-owned port for persisting LLM call traces.
 * Implemented in Infrastructure; no Eloquent/SDK dependencies here.
 */
interface TraceStore
{
    public function record(TraceRecord $record): void;
}
