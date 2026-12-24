<?php

declare(strict_types=1);

// Platform names are shared by the customer views and the installation inventory.
return [
    'platforms' => [
        'wordpress' => 'WordPress',
        'woocommerce' => 'WooCommerce',
        'web' => 'Web App',
        'shopify' => 'Shopify',
    ],
    'products' => [
        'foomake-iq' => [
            'name' => 'IQ by Foomake',
            'description' => 'Manage Foomake products and audit WordPress content.',
            'platforms' => ['wordpress'],
            'visibility' => 'coming_soon',
        ],
        'foomake-mrp' => [
            'name' => 'Foomake MRP',
            'description' => 'Plan production, manage inventory and track orders.',
            'platforms' => ['web'],
            'visibility' => 'published',
        ],
        'foomake-referrals' => [
            'name' => 'Foomake Referrals Free',
            'description' => 'Run a referral program and reward customers.',
            'platforms' => ['woocommerce'],
            'visibility' => 'draft',
        ],
        'foomake-referrals-pro' => [
            'name' => 'Foomake Referrals Pro',
            'description' => 'Create targeted referral programs and advanced rewards.',
            'platforms' => ['woocommerce'],
            'visibility' => 'draft',
        ],
    ],
    'reportable_plugins' => ['foomake-iq', 'foomake-referrals', 'foomake-referrals-pro'],
];
