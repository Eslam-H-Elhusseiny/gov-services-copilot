<?php

return [

    'default' => env('AI_DEFAULT_PROVIDER', 'groq'),

    'default_model' => env('AI_DEFAULT_MODEL', 'openai/gpt-oss-120b'),

    'fallback' => env('AI_FALLBACK_PROVIDER', 'gemini'),

    'providers' => [

        'groq' => [
            'key' => env('GROQ_API_KEY'),
            'model' => env('GROQ_COMPLETION_MODEL', 'openai/gpt-oss-120b'),
            'base_uri' => env('GROQ_BASE_URI', 'https://api.groq.com/openai/v1'),
            'timeout' => (int) env('GROQ_TIMEOUT', 30),
            // Ordered Groq model attempts.
            'models' => [
                ['model' => env('GROQ_MODEL_1', 'openai/gpt-oss-120b')],
                ['model' => env('GROQ_MODEL_2', 'qwen/qwen3.8-27b')],
                ['model' => env('GROQ_MODEL_3', 'openai/gpt-oss-20b')],
            ],
        ],

        'gemini' => [
            'key' => env('GEMINI_API_KEY'),
            'model' => env('GEMINI_COMPLETION_MODEL', 'gemini-3.5-flash-lite'),
            'base_uri' => env('GEMINI_BASE_URI', 'https://generativelanguage.googleapis.com/v1beta'),
            'timeout' => (int) env('GEMINI_TIMEOUT', 30),
        ],

    ],

];
