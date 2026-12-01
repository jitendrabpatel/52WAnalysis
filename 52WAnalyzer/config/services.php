<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    /*
    | "Continue with Google". Create an OAuth client at https://console.cloud.google.com/apis/credentials and
    | add the redirect URL {APP_URL}/auth/google/callback.
    */
    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'redirect' => '/auth/google/callback',
    ],

    /*
    | Groq (OpenAI-compatible) chat API, used to classify the sentiment of news
    | headlines and exchange announcements.
    */
    'groq' => [
        'key' => env('GROQ_API_KEY'),
        'model' => env('GROQ_MODEL', 'openai/gpt-oss-20b'),
        // gpt-oss models spend tokens "thinking" before they answer; low keeps classification fast and
        // inside Groq's per-minute token limit. Set GROQ_REASONING_EFFORT= (empty) for models without this option.
        'reasoning_effort' => env('GROQ_REASONING_EFFORT', 'low'),
        'base_url' => 'https://api.groq.com/openai/v1',
        'timeout_seconds' => 30,
        // Longest pause between retries when Groq reports a rate limit.
        'max_retry_wait_seconds' => 20,
        // The larger model used for research-report analysis (better reasoning, same free limits).
        'research_model' => env('GROQ_RESEARCH_MODEL', 'openai/gpt-oss-120b'),
    ],

    // Scheduled tasks and queued jobs normally run from a server cron (`php artisan schedule:run` every
    // minute). Without one, production runs them after answering visitors' page requests instead.
    'scheduler' => [
        'web_fallback' => (bool) env('SCHEDULER_WEB_FALLBACK', env('APP_ENV') === 'production'),
    ],

    // Google Gemini (free key at https://aistudio.google.com/apikey). Used first for research reports:
    // it reads whole documents and can search the web, with sources. Falls back to Groq when absent
    // or out of its daily free allowance.
    'gemini' => [
        'key' => env('GEMINI_API_KEY'),
        'model' => env('GEMINI_MODEL', 'gemini-3.5-flash'),
        'base_url' => 'https://generativelanguage.googleapis.com/v1beta',
        'timeout_seconds' => 120,
    ],

];
