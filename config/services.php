<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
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

    'whatsapp' => [
        'url' => env('WHATSAPP_API_URL'),
        'device_id' => env('WHATSAPP_DEVICE_ID'),
        'username' => env('WHATSAPP_API_USERNAME'),
        'password' => env('WHATSAPP_API_PASSWORD'),
        'attendance_group_id' => env('WHATSAPP_ATTENDANCE_GROUP_ID', '120363426462821941@g.us'),
        'hr_permission_group_id' => env('WHATSAPP_HR_PERMISSION_GROUP_ID', env('WHATSAPP_ATTENDANCE_GROUP_ID', '120363426462821941@g.us')),
        'hr_extra_off_group_id' => env('WHATSAPP_HR_EXTRA_OFF_GROUP_ID', env('WHATSAPP_ATTENDANCE_GROUP_ID', '120363426462821941@g.us')),
        'it_support_group_id' => env('WHATSAPP_IT_SUPPORT_GROUP_ID', env('WHATSAPP_ATTENDANCE_GROUP_ID', '120363426462821941@g.us')),
        'attendance_warning_override_nik' => env('WHATSAPP_ATTENDANCE_WARNING_OVERRIDE_NIK'),
        'recruitment_notify_niks' => env('WHATSAPP_RECRUITMENT_NOTIFY_NIKS', ''),
        'recruitment_notify_phones' => env('WHATSAPP_RECRUITMENT_NOTIFY_PHONES', ''),
    ],

    'ollama' => [
        'url' => env('OLLAMA_BASE_URL', 'http://localhost:11434'),
        'model' => env('OLLAMA_MODEL', 'qwen3:8b'),
        'timeout' => (int) env('OLLAMA_TIMEOUT', 60),
    ],

    'openrouter' => [
        'api_key' => env('OPENROUTER_API_KEY'),
        'model' => env('OPENROUTER_MODEL', 'openrouter/free'),
        'timeout' => (int) env('OPENROUTER_TIMEOUT', 15),
    ],

    'tokenrouter' => [
        'api_key' => env('TOKENROUTER_API_KEY'),
        'base_url' => env('TOKENROUTER_BASE_URL', 'https://api.tokenrouter.com/v1'),
        'model' => env('TOKENROUTER_MODEL', 'z-ai/glm-5.3-free'),
        'timeout' => (int) env('TOKENROUTER_TIMEOUT', 15),
    ],

    'ninerouter' => [
        'api_key' => env('NINEROUTER_API_KEY', 'sk-05ab3b5d37835165-dvtlha-727df559'),
        'base_url' => env('NINEROUTER_BASE_URL', 'http://10.20.10.80:20128/v1'),
        'model' => env('NINEROUTER_MODEL', 'ag/gemini-4-argon-medium'),
        'timeout' => (int) env('NINEROUTER_TIMEOUT', 15),
    ],

    'gemini' => [
        'api_key' => env('GEMINI_API_KEY'),
        'api_keys' => array_values(array_filter(array_map(
            fn ($k) => trim((string) $k),
            explode(',', (string) env('GEMINI_API_KEYS', env('GEMINI_API_KEY', '')))
        ))),
        'model' => env('GEMINI_MODEL', 'gemini-3.6-flash'),
        'timeout' => (int) env('GEMINI_TIMEOUT', 10),
    ],

    'public_approval' => [
        'base_url' => env('PUBLIC_APPROVAL_BASE_URL', 'https://api-hr.hompimplay.id'),
        'expires_hours' => (int) env('PUBLIC_APPROVAL_EXPIRES_HOURS', 18),
    ],

    'frontend' => [
        'base_url' => 'https://hr.hompimplay.id',
    ],

    'firebase' => [
        'project_id' => env('FIREBASE_PROJECT_ID'),
        'credentials_file' => env('FIREBASE_CREDENTIALS_FILE'),
        'credentials_json' => env('FIREBASE_CREDENTIALS_JSON'),
    ],

    'google_calendar' => [
        'enabled' => filter_var(env('GOOGLE_CALENDAR_ENABLED', false), FILTER_VALIDATE_BOOL),
        'auth_mode' => env('GOOGLE_CALENDAR_AUTH_MODE', 'oauth'),
        'calendar_id' => env('GOOGLE_CALENDAR_ID', 'primary'),
        'client_id' => env('GOOGLE_CALENDAR_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CALENDAR_CLIENT_SECRET'),
        'refresh_token' => env('GOOGLE_CALENDAR_REFRESH_TOKEN'),
        'redirect_uri' => env('GOOGLE_CALENDAR_REDIRECT_URI'),
        'token_file' => env('GOOGLE_CALENDAR_TOKEN_FILE', storage_path('app/google-calendar-oauth.json')),
        'impersonate_email' => env('GOOGLE_CALENDAR_IMPERSONATE_EMAIL', 'hrbp@hompimplay.id'),
        'credentials_file' => env('GOOGLE_CALENDAR_CREDENTIALS_FILE'),
        'credentials_json' => env('GOOGLE_CALENDAR_CREDENTIALS_JSON'),
        'default_duration_minutes' => (int) env('GOOGLE_CALENDAR_DEFAULT_DURATION_MINUTES', 60),
        'send_updates' => env('GOOGLE_CALENDAR_SEND_UPDATES', 'all'),
        'auto_create_meet' => filter_var(env('GOOGLE_CALENDAR_AUTO_CREATE_MEET', true), FILTER_VALIDATE_BOOL),
        'timeout' => (int) env('GOOGLE_CALENDAR_TIMEOUT', 15),
    ],

    'ga_ems' => [
        'url' => env('GA_EMS_API_URL', 'http://127.0.0.1:8013'),
        'secret' => env('GA_EMS_SERVICE_SECRET', ''),
        'timeout' => (int) env('GA_EMS_TIMEOUT', 8),
    ],

    'villa_portal' => [
        'secret' => env('VILLA_PORTAL_SERVICE_SECRET', ''),
    ],

    'hris_agent' => [
        'enabled' => env('HRIS_AGENT_ENABLED', true),
        'persona_name' => env('HRIS_AGENT_PERSONA_NAME', 'Nova'),
        'created_date' => env('HRIS_AGENT_CREATED_DATE', '2026-05-28'),
        'trigger_prefix' => env('HRIS_AGENT_TRIGGER_PREFIX'),
        'webhook_token' => env('HRIS_AGENT_WEBHOOK_TOKEN'),
        'bot_url' => env('HRIS_AGENT_BOT_URL', 'http://127.0.0.1:3350'),
        'admin_phones' => env('HRIS_AGENT_ADMIN_PHONES', '6282117289833,082117289833'),
        'allowed_senders' => array_values(array_filter(array_map(
            fn ($sender) => trim((string) $sender),
            explode(',', env('HRIS_AGENT_ALLOWED_SENDERS', ''))
        ))),
    ],

];
