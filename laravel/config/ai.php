<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Single-Switch Modular Feature Flag
    |--------------------------------------------------------------------------
    | Set ATELIER_AI_ENABLED=false in .env to completely disable and hide all
    | AI Connect settings, topbar triggers, and endpoints across both panels.
    */
    'enabled' => (bool) env('ATELIER_AI_ENABLED', true),

    'timeout_seconds' => (int) env('ATELIER_AI_TIMEOUT', 45),

    'max_output_tokens' => 2800,

    /*
    |--------------------------------------------------------------------------
    | Universal Multi-Provider Presets
    |--------------------------------------------------------------------------
    */
    'providers' => [
        'dl_deepseek' => [
            'label' => 'DeepSeek via dl.new',
            'protocol' => 'openai',
            'base_url' => 'https://api.dl.new/v1',
            'default_model' => 'deepseek/deepseek-v4.1-flash-1017',
            'key_hint' => 'dl_sk_...',
            'models' => [
                'deepseek/deepseek-v4.1-flash-1017',
            ],
        ],
        'deepseek' => [
            'label' => 'DeepSeek Official API',
            'protocol' => 'openai',
            'base_url' => 'https://api.deepseek.com/v1',
            'default_model' => 'deepseek-chat',
            'key_hint' => 'sk-...',
            'models' => [
                'deepseek-chat',
                'deepseek-reasoner',
            ],
        ],
        'google' => [
            'label' => 'Google AI Studio (Gemini)',
            'protocol' => 'gemini',
            'base_url' => 'https://generativelanguage.googleapis.com/v1beta',
            'default_model' => 'gemini-3.5-flash-lite',
            'key_hint' => 'AQ... / AIza...',
            'models' => [
                'gemini-3.5-flash-lite',
                'gemini-2.5-flash',
                'gemini-2.5-pro',
            ],
        ],
        'openai' => [
            'label' => 'ChatGPT (OpenAI API)',
            'protocol' => 'openai',
            'base_url' => 'https://api.openai.com/v1',
            'default_model' => 'gpt-4o-mini',
            'key_hint' => 'sk-proj-...',
            'models' => [
                'gpt-4o-mini',
                'gpt-4.1-mini',
                'gpt-4o',
            ],
        ],
        'custom' => [
            'label' => 'Custom OpenAI-Compatible API',
            'protocol' => 'openai',
            'base_url' => 'https://api.openai.com/v1',
            'default_model' => 'gpt-4o-mini',
            'key_hint' => 'Bearer API key',
            'models' => [],
        ],
    ],
];
