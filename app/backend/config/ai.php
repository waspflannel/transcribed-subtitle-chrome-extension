<?php

return [

    'default' => env('AI_PROVIDER', 'openai'),
    'default_for_transcription' => 'eleven',

    'providers' => [
        // Claude API. Each job carries its own model; fast mode adds `speed: fast` per request.
        'anthropic' => [
            'driver' => 'anthropic',
            'key' => env('ANTHROPIC_API_KEY'),
            'url' => env('ANTHROPIC_URL', 'https://api.anthropic.com/v1'),
            // structured-outputs makes the SDK send output_config.format instead of a forced tool call.
            'anthropic_beta' => 'structured-outputs-2025-11-13,fast-mode-2026-02-01',
            'models' => ['text' => ['default' => 'claude-sonnet-5-5']],
        ],

        'cerebras' => [
            // The installed SDK's Groq transport speaks strict-schema Chat Completions.
            // Register it under Cerebras so credentials, options and metadata stay separate.
            'driver' => 'cerebras',
            'key' => env('CEREBRAS_API_KEY'),
            'url' => env('CEREBRAS_URL', 'https://api.cerebras.ai/v1'),
            'models' => ['text' => ['default' => 'gpt-oss-120b']],
        ],

        'deepseek' => [
            'driver' => 'deepseek',
            'key' => env('DEEPSEEK_API_KEY'),
            'url' => env('DEEPSEEK_URL', 'https://api.deepseek.com/v1'),
            'models' => ['text' => ['default' => 'deepseek-chat']],
        ],

        'eleven' => [
            'driver' => 'eleven',
            'key' => env('ELEVENLABS_API_KEY'),
            'url' => env('ELEVENLABS_URL'),
            'models' => [
                'transcription' => [
                    'default' => 'scribe_v3',
                ],
            ],
        ],

        'gemini' => [
            'driver' => 'gemini',
            'key' => env('GEMINI_API_KEY'),
            'url' => env('GEMINI_URL'),
            'models' => ['text' => ['default' => 'gemini-2.5-flash']],
        ],

        'gemini_transcribe' => [
            'driver' => 'gemini_transcribe',
            'key' => env('GEMINI_TRANSCRIBE_API_KEY', env('GEMINI_API_KEY')),
            'url' => env('GEMINI_TRANSCRIBE_URL', env('GEMINI_URL', 'https://generativelanguage.googleapis.com')),
            'models' => [
                'transcription' => [
                    'default' => env('GEMINI_TRANSCRIBE_MODEL', 'gemini-transcribe-1'),
                ],
            ],
        ],

        'groq' => [
            'driver' => 'groq',
            'key' => env('GROQ_API_KEY'),
            'url' => env('GROQ_URL'),
            'models' => ['text' => ['default' => 'openai/gpt-oss-120b']],
        ],

        'mistral' => [
            'driver' => 'mistral',
            'key' => env('MISTRAL_API_KEY'),
            'url' => env('MISTRAL_URL'),
            'models' => ['text' => ['default' => 'mistral-small-latest']],
        ],

        'openai' => [
            'driver' => 'openai',
            'key' => env('OPENAI_API_KEY'),
            'url' => env('OPENAI_URL'),
            'provider_options' => [
                'reasoning' => ['effort' => env('OPENAI_REASONING_EFFORT', 'low')],
                ...(env('OPENAI_FAST_MODE_ENABLED', true) ? ['service_tier' => 'fast'] : []),
            ],
            'models' => ['text' => ['default' => 'gpt-6-luna']],
        ],

        'openai_compatible' => [
            'driver' => 'openai_compatible',
            'key' => env('OPENAI_COMPATIBLE_API_KEY'),
            'url' => env('OPENAI_COMPATIBLE_URL'),
            'label' => env('OPENAI_COMPATIBLE_LABEL', 'Custom'),
            'models' => ['text' => ['default' => env('OPENAI_COMPATIBLE_MODEL', '')]],
        ],

        'openrouter' => [
            'driver' => 'openrouter',
            'key' => env('OPENROUTER_API_KEY'),
            'url' => env('OPENROUTER_URL', 'https://openrouter.ai/api/v1'),
            'models' => ['text' => ['default' => 'openai/gpt-4.1-mini']],
        ],

        'whisper_compatible' => [
            'driver' => 'whisper_compatible',
            'key' => env('WHISPER_COMPATIBLE_API_KEY'),
            'url' => env('WHISPER_COMPATIBLE_URL', 'https://api.openai.com/v1'),
            'label' => env('WHISPER_COMPATIBLE_LABEL', 'OpenAI Whisper'),
            'models' => ['transcription' => ['default' => env('WHISPER_COMPATIBLE_MODEL', 'whisper-1')]],
        ],

        'cohere_local' => [
            'driver' => 'cohere_local',
            'key' => env('COHERE_LOCAL_API_KEY'),
            'url' => env('COHERE_LOCAL_URL'),
            'label' => env('COHERE_LOCAL_LABEL', 'Cohere Transcribe 2 (2B)'),
            'models' => ['transcription' => ['default' => env('COHERE_LOCAL_MODEL', 'cohere-transcribe-2.0')]],
        ],

        'cohere_local_nano' => [
            'driver' => 'cohere_local_nano',
            'key' => env('COHERE_LOCAL_NANO_API_KEY'),
            'url' => env('COHERE_LOCAL_NANO_URL'),
            'label' => env('COHERE_LOCAL_NANO_LABEL', 'Cohere Transcribe 2 Nano'),
            'models' => ['transcription' => ['default' => env('COHERE_LOCAL_NANO_MODEL', 'cohere-transcribe-2.0-nano')]],
        ],

        'xai' => [
            'driver' => 'xai',
            'key' => env('XAI_API_KEY'),
            'url' => env('XAI_URL'),
            'models' => ['text' => ['default' => 'grok-3-mini']],
        ],
    ],

];
