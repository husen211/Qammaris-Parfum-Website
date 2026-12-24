<?php

/*
 * Private Order API v1 (ORD-02e, contract r4.1 baseline `1.0.0-rc.4.1`). Secret values live only in env;
 * they are never logged, shown in admin, or sent anywhere except as HMAC keys.
 */
return [
    // Off: every /integrations/qammaris-app/orders/v1 request answers 503 `unavailable`.
    'enabled' => (bool) env('QAMMARIS_ORDER_API_ENABLED', false),

    // App → Website requests.
    'client_id' => env('QAMMARIS_ORDER_API_CLIENT_ID', ''),
    'secret' => env('QAMMARIS_ORDER_API_SECRET', ''),
    'secret_previous' => env('QAMMARIS_ORDER_API_SECRET_PREVIOUS', ''),
    'timestamp_tolerance_seconds' => 300,
    'rate_limit_per_minute' => 120,
    'max_body_bytes' => 64 * 1024,
    // One photo of at most 2 MB (J&T QR, product photo) plus its multipart wrapping.
    'max_image_body_bytes' => 2 * 1024 * 1024 + 64 * 1024,
    'idempotency_days' => 7,
    // Recipient contact data disappears from closed orders after this many days (contract §6.1).
    'closed_recipient_days' => 30,

    // Website → App webhook (outbox). Retried with a new timestamp and signature on every attempt (K-B).
    'webhook_enabled' => (bool) env('QAMMARIS_ORDER_WEBHOOK_ENABLED', false),
    'webhook_url' => env('QAMMARIS_ORDER_WEBHOOK_URL', 'https://api.qammarisapp.com/api/integrations/website/orders/events'),
    'webhook_client_id' => env('QAMMARIS_ORDER_WEBHOOK_CLIENT_ID', 'qammaris-website'),
    'webhook_secret' => env('QAMMARIS_ORDER_WEBHOOK_SECRET', ''),
    'webhook_secret_previous' => env('QAMMARIS_ORDER_WEBHOOK_SECRET_PREVIOUS', ''),
    'webhook_timeout_seconds' => 10,
    'webhook_retry_schedule_seconds' => [0, 60, 300, 900, 3600, 21600],
    'webhook_give_up_after_seconds' => 86400,

    // WAIT-01: sold-out pages offer "Kabari saya saat ready" instead of WhatsApp and send each request to the App
    // Daftar Tunggu, signed with the webhook client and secret above. Turn on only after the App endpoint is live.
    'waitlist_enabled' => (bool) env('QAMMARIS_WAITLIST_ENABLED', false),
    'waitlist_url' => env('QAMMARIS_WAITLIST_URL', 'https://api.qammarisapp.com/api/integrations/website/waitlist/events'),

    // MEMBER-02 step 5: GET /customers hands the App name and number of every customer with a completed or running order,
    // for the one-off import.
    // On only while the import runs (Owner's go), then off again.
    'customers_export' => (bool) env('QAMMARIS_ORDER_API_CUSTOMERS', false),

    // WhatsApp group task links: Admin PWA until the App integration is live, then the App order page.
    'app_task_links' => (bool) env('QAMMARIS_ORDER_APP_TASK_LINKS', false),

    // ORD-08: active Qammaris App employees for "Uang siapa" (signed like the webhook). Empty = next to the webhook URL.
    'app_employees_url' => env('QAMMARIS_APP_EMPLOYEES_URL', ''),

    // App user IDs of the App Owners. Set on the server only, never taken from a request. They may create or change a proof
    // waiver (contract r4.2), and their assistant may work through /integrations/qammaris-app/owner/v1 (OWNER-API-01).
    // Empty means neither is accepted.
    'app_owner_ids' => array_values(array_filter(array_map('trim', explode(',', (string) env('QAMMARIS_APP_OWNER_IDS', ''))))),

    // Contract r4.2: Website (Admin PWA) staff may open V2 issues while the API is on, once the App reads
    // Issue.opened_by_source. Off until the App confirms r4.2 support.
    'website_issues' => (bool) env('QAMMARIS_ORDER_API_WEBSITE_ISSUES', false),
    'app_orders_url' => env('QAMMARIS_APP_ORDERS_URL', 'https://qammarisapp.com/orders'),
];
