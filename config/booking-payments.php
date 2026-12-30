<?php

return [
    'simulator' => env('BOOKING_PAYMENTS_SIMULATOR', false),
    'mercado_pago' => [
        'sandbox' => env('MERCADO_PAGO_SANDBOX', false),
        'client_id' => env('MERCADO_PAGO_CLIENT_ID'),
        'client_secret' => env('MERCADO_PAGO_CLIENT_SECRET'),
        'webhook_secret' => env('MERCADO_PAGO_WEBHOOK_SECRET'),
        'origin' => env('MERCADO_PAGO_STAGING_ORIGIN'),
    ],
];
