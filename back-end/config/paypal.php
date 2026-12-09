<?php

return [
    'client_id' => env('PAYPAL_CLIENT_ID'),
    'client_secret' => env('PAYPAL_CLIENT_SECRET'),
    'frontend_url' => env('FRONTEND_URL', 'http://localhost:5173'),
    'mobile_return_url' => env('PAYPAL_MOBILE_RETURN_URL'),
    'sandbox_vnd_per_usd' => (int) env('PAYPAL_SANDBOX_VND_PER_USD', 25000),
];
