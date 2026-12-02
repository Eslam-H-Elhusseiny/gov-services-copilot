<?php

return [
    'workflow' => [
        'max_steps' => (int) env('COPILOT_MAX_STEPS', 20),
        'step_timeout_seconds' => (int) env('COPILOT_STEP_TIMEOUT_SECONDS', 60),
    ],
    'llm' => [
        'max_retries' => (int) env('COPILOT_MAX_RETRIES', 2),
        'retry_initial_ms' => (int) env('COPILOT_RETRY_INITIAL_MS', 500),
        'retry_multiplier' => (int) env('COPILOT_RETRY_MULTIPLIER', 2),
        'retry_max_ms' => (int) env('COPILOT_RETRY_MAX_MS', 5000),
    ],
];
