<?php

use App\Domains\Finance\FinanceServiceProvider;

return [
    /*
    |--------------------------------------------------------------------------
    | Notification email
    |--------------------------------------------------------------------------
    |
    | Where the coach sends scheduled pings (morning, weekly, stuck checks).
    | Defaults to the first user's email if not set.
    |
    */
    'notification_email' => env('COACH_NOTIFICATION_EMAIL'),

    /*
    |--------------------------------------------------------------------------
    | Inbound webhook secret
    |--------------------------------------------------------------------------
    |
    | Shared secret for verifying inbound email webhook requests.
    | Configure your email provider (Resend, Mailgun, Postmark, etc.) to
    | send the X-Coach-Secret header with this value.
    |
    | Set to null to disable auth (NOT recommended in production).
    |
    */
    'webhook_secret' => env('COACH_WEBHOOK_SECRET'),

    /*
    |--------------------------------------------------------------------------
    | Reply domain
    |--------------------------------------------------------------------------
    |
    | Domain used to build the Reply-To address on outgoing pings, so that the
    | conversation id can be encoded as `reply+{conversationId}@{domain}`.
    | When the user replies, the inbound webhook extracts the id from the
    | To field and routes back into the same conversation.
    |
    | Falls back to parsing APP_URL host if not set.
    |
    */
    'reply_domain' => env('COACH_REPLY_DOMAIN'),

    /*
    |--------------------------------------------------------------------------
    | Tavily web search API key
    |--------------------------------------------------------------------------
    |
    | Powers the WebSearch tool. Sign up at https://tavily.com (free tier:
    | 1000 queries/month). Without this set the tool returns a "not configured"
    | message and the agent falls back to its training-data knowledge.
    |
    */
    'tavily_api_key' => env('TAVILY_API_KEY'),

    /*
    |--------------------------------------------------------------------------
    | Secret vault encryption key (ADR 0012)
    |--------------------------------------------------------------------------
    |
    | Optional dedicated key for encrypting SecureCredential payloads
    | (base64:... format). Falls back to APP_KEY when left empty.
    |
    */
    'vault' => [
        'key' => env('COACH_VAULT_KEY'),
    ],

    /*
    |--------------------------------------------------------------------------
    | AI provider routing & failover (ADR 0008)
    |--------------------------------------------------------------------------
    |
    | Instance-level fallback used when a user has no enabled BYOK profiles
    | in `user_ai_providers`. `failover` may map provider names to explicit
    | `['interactive' => ..., 'background' => ...]` models.
    |
    */
    'ai' => [
        'default_provider' => env('COACH_AI_PROVIDER', env('AI_DEFAULT_PROVIDER', 'gemini')),
        'fallback_to_env' => env('COACH_AI_FALLBACK_TO_ENV', true),
        'allow_local_urls' => env('COACH_ALLOW_LOCAL_AI_URLS', false),
        'failover' => [],
    ],

    /*
    |--------------------------------------------------------------------------
    | Default model slots
    |--------------------------------------------------------------------------
    |
    | Two abstract slots so we can use a more reliable model for interactive
    | multi-tool chat turns and a fast, low-cost model for cron pings and
    | email replies.
    |
    */
    'models' => [
        'interactive' => env('COACH_MODEL_INTERACTIVE', 'gemini-2.5-pro'),
        'background' => env('COACH_MODEL_BACKGROUND', 'gemini-2.5-flash'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Initial admin user (used by the database seeder)
    |--------------------------------------------------------------------------
    */
    'seeder' => [
        'admin_email' => env('SEEDER_ADMIN_EMAIL'),
        'admin_name' => env('SEEDER_ADMIN_NAME', 'Admin'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Enabled Domain Packs
    |--------------------------------------------------------------------------
    |
    | Each entry is the FQCN of a DomainPack service provider. The
    | PackServiceProvider registers each one at boot, and each pack
    | adds itself to the PackRegistry under its own label.
    |
    | Remove an entry to disable that pack — its tools, models, lang,
    | and signals stop loading. A fork that wants Coach without finance
    | (e.g. a fitness-only edition) ships an empty array here.
    |
    | See ADR 0001 for why Goal.label is the pack identifier, and
    | ADR 0002 for the signal contract.
    |
    */
    'enabled_packs' => [
        FinanceServiceProvider::class,
    ],

    /*
    |--------------------------------------------------------------------------
    | Agent layer
    |--------------------------------------------------------------------------
    |
    | The coaching agent — see ADR 0003. Set COACH_AGENT_ENABLED=false
    | to ship a Coach fork without the chat (Filament admin only, no
    | LLM, no conversation, no agent memory).
    |
    */
    'agent' => [
        'enabled' => env('COACH_AGENT_ENABLED', true),
    ],
];
