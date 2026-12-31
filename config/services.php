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

    'mailgun' => [
        'domain' => env('MAILGUN_DOMAIN'),
        'secret' => env('MAILGUN_SECRET'),
        'endpoint' => env('MAILGUN_ENDPOINT', 'api.mailgun.net'),
    ],

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],
    
    'websocket' => [
        'url' => env('WEBSOCKET_URL'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Firebase Cloud Messaging (mobile push notifications)
    |--------------------------------------------------------------------------
    | Common::FCMTokenPushNotification()/sendPushNotificationForMobile() used
    | to call env('FCM_...') directly instead of going through here — env()
    | outside a config/*.php file returns null after `php artisan
    | config:cache` (a completely standard deploy step, since Laravel stops
    | reading .env at all once the config cache exists), silently breaking
    | every push notification with no visible error beyond an FCM 401 in the
    | log. Routing through config() here fixes that regardless of caching.
    */
    // Mobile push driver: fcm (default) | null | log (on-prem without Google — see docs/on-prem-install.md).
    'push' => [
        'driver' => env('PUSH_DRIVER', 'fcm'),
    ],

    'fcm' => [
        'project_id' => env('FCM_PROJECT_ID'),
        'service_account_email' => env('FCM_SERVICE_ACCOUNT_EMAIL'),
        'private_key' => env('FCM_PRIVATE_KEY'),
    ],

    /*
    |--------------------------------------------------------------------------
    | OpenRouter (Wisdom AI chatbot)
    |--------------------------------------------------------------------------
    | Powers the in-app "Wisdom AI" HR assistant. The model is an
    | OpenAI-compatible chat-completions endpoint that supports tool calling.
    */
    'openrouter' => [
        'key'      => env('OPENROUTER_API_KEY'),
        // No default (Wisdom AI owner rule 7): set OPENROUTER_MODEL=anthropic/claude-haiku-5.5; Wisdom AI refuses when it is empty.
        'model'    => env('OPENROUTER_MODEL'),
        'base_url' => env('OPENROUTER_BASE_URL', 'https://openrouter.ai/api/v1'),
        'max_tokens' => (int) env('OPENROUTER_MAX_TOKENS', 2000),   // answers with tables need ~1-2k; 800 cut them off
        // Hidden reasoning budget for reasoning models (low | medium | high; empty = provider default).
        'reasoning_effort' => env('OPENROUTER_REASONING_EFFORT', 'low'),
        // Vision/PDF-capable model for in-app visa document extraction
        // (replaces the external PaddleOCR service). Must accept PDF/image input.
        'vision_model' => env('OPENROUTER_VISION_MODEL', 'google/gemini-2.5-flash'),
        // Model tiering (App\Services\Ai\AiModels::for($task)): small/fast model for extraction, classification and
        // routine drafting, the heavier one only for synthesis. 'standard' = 'model' above, 'vision' = 'vision_model'
        // above; 'fast' falls back to 'model' while OPENROUTER_MODEL_FAST is unset, so nothing changes until it is set.
        'tiers' => [
            'fast' => env('OPENROUTER_MODEL_FAST'),
        ],
        'tasks' => [
            'visa.extract'          => 'vision',
            'ta.applicant_summary'  => 'fast',
            'data_setup.mapping'    => 'fast',
            'wisdom.chat'           => 'standard',
            // Wave C applied AI (App\Services\Ai\AiComplete)
            'visa.forecast_narrative' => 'fast',
            'visa.xpat_filter'      => 'fast',
            'visa.receipt_read'     => 'vision',
            'leave.ticket_read'     => 'vision',
            'leave.seasonal_summary' => 'fast',
            'leave.risk_brief'      => 'fast',
            'files.classify'        => 'vision',
            'onboarding.concierge'  => 'fast',   // Wave D: employee onboarding Q&A (decision 4: cheap, policy-only)
            'payroll.commentary'    => 'fast',
            'people.workforce_health' => 'fast',
            'people.exit_letter'    => 'standard',
            // Wave C part 2b (compliance / support)
            'compliance.top_risks'  => 'fast',
            'support.triage'        => 'fast',
            'support.handoff_summary' => 'fast',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | AI work-details extraction (Visa document upload)
    |--------------------------------------------------------------------------
    | Same env()-outside-config bug as 'fcm' above — RenewalController,
    | XpactEmployeeController and FetchDataAiController all called
    | env('AI_extract_work_details_URL') directly, which returns null once
    | config:cache runs in prod. The concatenated URL then collapsed to just
    | the doc-type suffix (e.g. "passport"), and curl tried to resolve that
    | bare string as a hostname — "Could not resolve host: passport" in prod,
    | while working fine locally where config is never cached.
    */
    'ai_extract' => [
        'url' => env('AI_extract_work_details_URL'),
        'base_url' => env('AI_URL', 'http://localhost:8001/'),
    ],

    // Same env()-at-call-time problem as ai_extract above, hitting the
    // applicant CV-extract endpoint instead (T-07): with config cached in
    // prod, env('AI_BASE_URL') returns null and every call silently fell
    // back to localhost:8001.
    'cv_extractor' => [
        'url' => env('AI_BASE_URL', env('AI_URL', 'http://localhost:8001')),
    ],

    // The AI service's base URL for everything else (staffing forecast, budget recommendations…).
    // Read through config, never env() at call time: env() is null once config is cached.
    'ai_service' => [
        'url' => env('AI_BASE_URL') ?: env('AI_URL', 'http://localhost:8001'),
    ],

    // R-04: same env()-at-call-time problem as ai_extract/cv_extractor
    // above — ReportController::aiAnalysisText() and
    // Concerns\PredefinedReportActions::computeAiInsightsText() both read
    // env('AI_Report_fetch_URL') directly, which returns null once
    // config:cache runs in prod, silently dropping report rows (incl.
    // payroll bank accounts, passport numbers) into a request to nothing.
    'ai_report' => [
        'url' => env('AI_Report_fetch_URL'),
    ],

    // Shared secret sent as the X-Internal-Key header on every call to the
    // Wisdom AI Python service (ai_extract/cv_extractor/ai_report above are
    // all endpoints on that same service). It had zero authentication of
    // its own — any network caller could reach it — so every curl call
    // site to it now sends this header; the Python side rejects anything
    // without a matching key.
    'wisdom_ai' => [
        'internal_key' => env('WISDOM_AI_INTERNAL_KEY'),
        // Product support address the chatbot is allowed to give out.
        'support_email' => env('WISDOM_SUPPORT_EMAIL', 'support@thewisdom.ai'),

        // Chat usage limits (WisdomChatController). Daily limits are per user
        // per Maldives calendar day, by WisdomAccess tier; resorts.wisdom_daily_limit
        // overrides them for every tier of that resort.
        'daily_limits'  => ['full' => 100, 'gm' => 100, 'leader' => 50, 'finance' => 50, 'policy' => 50],
        'per_minute'    => 15,
        'max_in_flight' => 2,
        // Monthly AI spend cap per resort in USD (resorts.wisdom_monthly_budget
        // overrides). Null = no cap. Alert mail goes out at 80%.
        // USD per organization per month (owner rule 4); a per-organization value in the admin console overrides it.
        'resort_monthly_budget' => env('WISDOM_RESORT_MONTHLY_BUDGET', 10),
        'budget_alert_email'    => env('WISDOM_BUDGET_ALERT_EMAIL'),
    ],
    // Browser-side Maps JS key (public by design — restrict it to the app's domains in Google Cloud).
    'google_maps' => [
        'key' => env('GOOGLE_MAPS_API_KEY'),
    ],

];
