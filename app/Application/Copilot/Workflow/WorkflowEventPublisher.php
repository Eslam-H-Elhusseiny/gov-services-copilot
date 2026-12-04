<?php

namespace App\Application\Copilot\Workflow;

use App\Models\WorkflowRunEvent;

interface WorkflowEventPublisher
{
    /**
     * @param  array<string, mixed>  $payload
     */
    public function publish(int $workflowRunId, string $type, array $payload = []): WorkflowRunEvent;
}
