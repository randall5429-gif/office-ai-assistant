<?php

return [
    // Claude model for the assistant (plan §4.6, D-006: Sonnet 5.5 by default).
    'model' => env('ASSISTANT_MODEL', 'claude-sonnet-5-5'),

    // Thinking depth/token spend. Sonnet 5.5's default is high; medium suits chat and
    // tool use. Measure before raising.
    'effort' => env('ASSISTANT_EFFORT', 'medium'),

    'max_tokens' => (int) env('ASSISTANT_MAX_TOKENS', 16000),

    // Claude API key: set ANTHROPIC_API_KEY in .env (never commit it). Optional
    // override of the API base URL (used by local tests with a fake API).
    'api_key' => env('ANTHROPIC_API_KEY'),
    'base_url' => env('ANTHROPIC_BASE_URL'),

    // Upper bound on Claude calls for one incoming message (tool loop guard).
    'max_steps' => (int) env('ASSISTANT_MAX_STEPS', 8),

    // How long a lookup tool call waits for the desktop worker.
    'lookup_timeout_seconds' => (int) env('ASSISTANT_LOOKUP_TIMEOUT', 900),

    // The office's time zone: message times given to Claude ("today") use it.
    'timezone' => env('ASSISTANT_TIMEZONE', 'Asia/Kuala_Lumpur'),

    // Every chat is also written as a text file here, to read when improving the assistant
    //. Default: storage\chat-logs in the project folder; empty turns it off.
    // The files hold client details, so keep the folder out of the repository.
    'chat_log_folder' => env('CHAT_LOG_FOLDER', storage_path('chat-logs')),

    // A worker counts as online if it sent a heartbeat this recently.
    'worker_online_seconds' => 90,
];
