<?php

namespace Tests\Feature\Evaluation;

use Tests\TestCase;

class EvaluateCopilotTest extends TestCase
{
    public function test_command_requires_live_mode_without_calling_external_services(): void
    {
        $this->artisan('copilot:eval')->assertExitCode(1);
    }
}
