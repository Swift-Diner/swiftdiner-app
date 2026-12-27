<?php

return [

    /*
    | SwiftDinner's own subscription billing. These credentials are separate from the
    | PAYSTACK_* values that restaurants use to collect payments from diners.
    */
    'paystack' => [
        'secret_key'      => env('BILLING_PAYSTACK_SECRET_KEY'),
        'webhook_secret'  => env('BILLING_PAYSTACK_WEBHOOK_SECRET'),
        'url'             => env('BILLING_PAYSTACK_URL', 'https://api.paystack.co'),
        'channels'        => ['card'],
        'signature_tolerance' => 300,
    ],

    // "report" logs what would be blocked, "enforce" blocks it. Existing restaurants start on "report"
    // and are switched one at a time with `php artisan billing:enforce`.
    'new_restaurant_enforcement' => env('BILLING_NEW_RESTAURANT_ENFORCEMENT', 'report'),

    'trial' => [
        'plan' => 'growth',
        'days' => 14,
    ],

    // Paid access continues this long after a missed renewal.
    'grace_days' => 7,

    // A renewal is charged at some point on the due date, so wait before calling it missed.
    'renewal_buffer_hours' => 24,

    // Immediate plan changes that cost less than this (in minor units) move to the next renewal.
    'minimum_charge' => (int) env('BILLING_MINIMUM_CHARGE', 5000),

    'checkout' => [
        'reuse_minutes'  => 60,
        'expire_hours'   => 48,
    ],

    // Receives alerts about provider events that need attention.
    'alert_email' => env('BILLING_ALERT_EMAIL'),

    'support_contact' => env('BILLING_SUPPORT_CONTACT', env('MAIL_FROM_ADDRESS')),

    'platform' => [
        'session_hours' => 12,
        'fresh_minutes' => 10,
        // Shown in the platform dashboard and in authenticator apps.
        'name'          => env('PLATFORM_NAME', 'SwiftDinner'),
    ],
];
