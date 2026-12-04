<?php

return [
    // Seconds to wait for one Midtrans request.
    'timeout' => (int) env('DK_PAYMENT_TIMEOUT', 30),

    // Requests per minute per IP on the public notification endpoint.
    'webhook_rate_limit' => (int) env('DK_PAYMENT_WEBHOOK_RATE_LIMIT', 120),

    // A pending transaction is reused only while it stays valid at least this many minutes more.
    'reuse_margin_minutes' => 10,

    // payment:check-pending re-checks pending transactions at least this old (minutes)...
    'check_after_minutes' => 5,

    // ...and gives up on unpaid ones this many days after they expired.
    'check_max_days' => 7,

    'midtrans' => [
        'sandbox' => [
            'snap' => 'https://app.sandbox.midtrans.com/snap/v1/transactions',
            'api' => 'https://api.sandbox.midtrans.com/v2',
        ],
        'production' => [
            'snap' => 'https://app.midtrans.com/snap/v1/transactions',
            'api' => 'https://api.midtrans.com/v2',
        ],
    ],
];
