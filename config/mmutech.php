<?php

return [
    'brand' => [
        'name' => 'NetPilot',
        'product' => 'Router & Data Bundle Management',
        'tagline' => 'Intelligent network management',
        'support_email' => env('MMUTECH_SUPPORT_EMAIL', 'support@mmutech.local'),
    ],

    'seed' => [
        'admin_name' => env('MMUTECH_ADMIN_NAME', 'NetPilot Administrator'),
        'admin_email' => env('MMUTECH_ADMIN_EMAIL', 'admin@mmutech.local'),
        'admin_password' => env('MMUTECH_ADMIN_PASSWORD'),

        'network_admin_name' => env('MMUTECH_NETWORK_ADMIN_NAME', 'Network Admin'),
        'network_admin_email' => env('MMUTECH_NETWORK_ADMIN_EMAIL', 'network@mmutech.com'),
        'network_admin_password' => env('MMUTECH_NETWORK_ADMIN_PASSWORD', 'password'),

        'sales_agent_name' => env('MMUTECH_SALES_AGENT_NAME', 'Sales Agent Demo'),
        'sales_agent_email' => env('MMUTECH_SALES_AGENT_EMAIL', 'sales@mmutech.com'),
        'sales_agent_password' => env('MMUTECH_SALES_AGENT_PASSWORD', 'password'),

        'subscriber_subscription_type' => env('MMUTECH_SEED_SUBSCRIPTION_TYPE', 'monthly'),
    ],

    'portal' => [
        // Signed receipt/status links are bearer-style links. Keep them long
        // enough for a buyer to finish payment and reconnect, but not forever.
        'receipt_lifetime_hours' => (int) env('PORTAL_RECEIPT_LIFETIME_HOURS', 24),
        'callback_lifetime_hours' => (int) env('PORTAL_CALLBACK_LIFETIME_HOURS', 2),

        // Optional comma-separated hostnames/IPs for the RouterOS HotSpot
        // login page. When blank, private/link-local hosts and the router's
        // configured management host are accepted.
        'allowed_login_hosts' => array_values(array_filter(array_map(
            static fn (string $host): string => strtolower(trim($host)),
            explode(',', (string) env('PORTAL_ALLOWED_LOGIN_HOSTS', '')),
        ))),
    ],

    'router_certificate' => [
        // Self-signed certificates generated for RouterOS www-ssl and the
        // HotSpot HTTPS login. The private key is never stored by NetPilot.
        'validity_days' => (int) env('ROUTER_CERTIFICATE_VALIDITY_DAYS', 825),
        'key_size' => (int) env('ROUTER_CERTIFICATE_KEY_SIZE', 2048),
    ],

    'subscription' => [
        'currency' => env('MMUTECH_SUBSCRIPTION_CURRENCY', 'NGN'),
        'prices' => [
            'monthly' => env('MMUTECH_SUBSCRIPTION_MONTHLY_PRICE', 1500),
            'yearly' => env('MMUTECH_SUBSCRIPTION_YEARLY_PRICE', 15000),
        ],
        'renewal_window_days' => (int) env('MMUTECH_SUBSCRIPTION_RENEWAL_WINDOW_DAYS', 7),
        'reminder_time' => env('MMUTECH_SUBSCRIPTION_REMINDER_TIME', '08:00'),
    ],
];
