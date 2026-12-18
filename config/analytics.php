<?php

return [
    // ANALYTICS-01: Cloudflare Web Analytics beacon token (cookieless, ~5 KB). Empty = no beacon.
    'cloudflare_token' => env('CLOUDFLARE_WEB_ANALYTICS_TOKEN'),

    // Google Search Console HTML-tag verification code. Empty = no meta tag (DNS verification needs none).
    'google_site_verification' => env('GOOGLE_SITE_VERIFICATION'),

    // CAT-GOOGLE-01: HTML-tag code of the store Google account's Merchant Center (public, rendered on every public page).
    // Kept beside the Search Console code above, which may belong to another Google account. Empty = no tag.
    'google_merchant_verification' => env('GOOGLE_MERCHANT_SITE_VERIFICATION', 'daUCE-LdLhXKg9V3JmWbUQEe8wkxyzlEE164qdkFhyw'),

    // ANALYTICS-02: opt-in GA4 city statistics. Empty = no consent UI or Google tag.
    'ga4_measurement_id' => env('GA4_MEASUREMENT_ID'),
];
