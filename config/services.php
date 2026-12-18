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

    // ORD-13: shipping rates (GoSend, GrabExpress, J&T) through the Biteship aggregator. The key lives in .env only.
    // ORD-24: browser key for the pin map and place search (Maps JavaScript API + Places API (New)). It is public by
    // nature; Google Cloud restricts it to this site's address and caps daily use. Empty = OpenStreetMap map.
    'google_maps' => [
        'browser_key' => env('GOOGLE_MAPS_BROWSER_KEY'),
    ],

    // CAT-GOOGLE-02: the store's code in Google Business Profile (Kota Palu store), used in the local inventory file
    // that shows "in store" on Google Maps. Not a secret; Google assigned it. Shipped as the production default like the
    // Merchant Center verification code; other environments write no local file unless they set it. Empty = no file.
    'google_merchant' => [
        'store_code' => env('GOOGLE_MERCHANT_STORE_CODE', env('APP_ENV') === 'production' ? '07106405677633959709' : ''),
        // Step 2: Merchant API pushes of availability changes (free). The account id is not a secret; the service account
        // key is a JSON file in shared storage outside the web root and Git (no key file = no pushes).
        'account_id' => env('GOOGLE_MERCHANT_ACCOUNT_ID', env('APP_ENV') === 'production' ? '5937255460' : ''),
        'credentials' => env('GOOGLE_MERCHANT_CREDENTIALS', storage_path('app/google-merchant/service-account.json')),
        // With an email and no key file, the server makes the key itself (GoogleMerchantClient::ensureKey).
        'client_email' => env('GOOGLE_MERCHANT_CLIENT_EMAIL', env('APP_ENV') === 'production' ? 'website-merchant@qammaris-app.iam.gserviceaccount.com' : ''),
        'content_language' => 'id',
        'feed_label' => 'ID',
    ],

    'biteship' => [
        'key' => env('BITESHIP_API_KEY'),
        'base_url' => env('BITESHIP_BASE_URL', 'https://api.biteship.com'),
        'timeout' => 8,
        // ORD-14: secret part of the webhook URL registered in the Biteship dashboard (at least 32 characters).
        'webhook_secret' => env('BITESHIP_WEBHOOK_SECRET'),
        // ADR-060: Biteship events for orders the Website does not know (the App's) are passed on to the App. Both empty
        // (or not https / a secret under 32 characters) = nothing is passed on.
        'forward_url' => env('APP_BITESHIP_FORWARD_URL'),
        'forward_secret' => env('APP_BITESHIP_FORWARD_SECRET'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

];
