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

    'stripe' => [
        'secret' => env('STRIPE_SECRET'),
        'webhook_secret' => env('STRIPE_WEBHOOK_SECRET'),
        'subscription_price_id' => env('STRIPE_SUBSCRIPTION_PRICE_ID'),
        'commercial_test_prices' => env('STRIPE_COMMERCIAL_TEST_PRICES'),
        'commercial_test_portal' => env('STRIPE_COMMERCIAL_TEST_PORTAL'),
        'commercial_live' => env('STRIPE_COMMERCIAL_LIVE', false),
        'commercial_live_sales' => env('STRIPE_COMMERCIAL_LIVE_SALES', false),
        'commercial_live_portal' => env('STRIPE_COMMERCIAL_LIVE_PORTAL'),
        'commercial_live_tax' => env('STRIPE_COMMERCIAL_LIVE_TAX', false),
    ],

    'iq' => [
        'directory_sync_digest' => env('IQ_DIRECTORY_SYNC_DIGEST', 'f383277e4876a7e7c8c859365f33dcc1714c90ce7fba06756134d1e134de786b'),
        'referrals_catalog_digest' => env('IQ_REFERRALS_CATALOG_DIGEST', '4572b65a1afaa88deafd4d35557cec7f8460b4f9409515442f198533896aa456'),
        'sandbox_receipt_seed' => env('IQ_SANDBOX_RECEIPT_SEED'),
        'sandbox_release_seed' => env('IQ_SANDBOX_RELEASE_SIGNING_SEED'),
        'sandbox_archive' => env('IQ_SANDBOX_ARCHIVE'),
        'allow_release_publication' => env('IQ_ALLOW_SANDBOX_RELEASE_PUBLICATION', false),
        'approved_stable_digest' => env('IQ_APPROVED_STABLE_SHA256'),
        'production_signers' => [
            'entitlement' => [
                'socket' => env('IQ_ENTITLEMENT_SIGNER_SOCKET'),
                'public_key' => env('IQ_ENTITLEMENT_SIGNER_PUBLIC_KEY'),
            ],
            'release' => [
                'socket' => env('IQ_RELEASE_SIGNER_SOCKET'),
                'public_key' => env('IQ_RELEASE_SIGNER_PUBLIC_KEY'),
            ],
        ],
        'sandbox_rollback_evidence' => env('IQ_SANDBOX_ROLLBACK_EVIDENCE'),
        'sandbox_support_retention' => env('IQ_SANDBOX_SUPPORT_RETENTION_SECONDS'),
        'sandbox_support_scan' => env('IQ_SANDBOX_SUPPORT_SCAN', false),
        'candidate_ingest_digest' => env('IQ_CANDIDATE_INGEST_SHA256', env('APP_ENV') === 'production' ? '5ab09af10a106a73291376cfaaa627d88c7277b099c5869459452ce96a024b96' : null),
        'candidate_repository' => env('IQ_CANDIDATE_REPOSITORY', env('APP_ENV') === 'production' ? 'unohuim/fm-wordpress' : null),
        'prepared_keysets' => [
            'entitlement' => env('IQ_ENTITLEMENT_PREPARED_KEYSET'),
            'release' => env('IQ_RELEASE_PREPARED_KEYSET'),
        ],
        'publisher_roots' => [
            'entitlement' => env('IQ_ENTITLEMENT_ROOT_PUBLIC_KEY'),
            'release' => env('IQ_RELEASE_ROOT_PUBLIC_KEY'),
        ],
    ],

    'google_search_console' => [
        'client_id' => env('GOOGLE_SEARCH_CONSOLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_SEARCH_CONSOLE_CLIENT_SECRET'),
        'redirect_uri' => env('GOOGLE_SEARCH_CONSOLE_REDIRECT_URI'),
        'site_url' => env('GOOGLE_SEARCH_CONSOLE_SITE_URL'),
    ],

];
