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
        'eligibility_model' => env('COPILOT_ELIGIBILITY_MODEL', 'qwen/qwen3.8-27b'),
        'drafter_model' => env('COPILOT_DRAFTER_MODEL', 'openai/gpt-oss-120b'),
    ],
    'budget' => [
        'monthly_token_limit' => (int) env('COPILOT_MONTHLY_TOKEN_LIMIT', 50000),
        'token_estimation_safety_margin' => (int) env('COPILOT_TOKEN_ESTIMATION_SAFETY_MARGIN', 20),
    ],
];
