<?php

return [
    'workflow' => [
        'max_steps' => (int) env('COPILOT_MAX_STEPS', 20),
        'step_timeout_seconds' => (int) env('COPILOT_STEP_TIMEOUT_SECONDS', 60),
    ],
];
