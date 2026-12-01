<?php

return [
    'server_key' => env('MIDTRANS_SERVER_KEY'),
    'client_key' => env('MIDTRANS_CLIENT_KEY'),
    'is_production' => env('MIDTRANS_IS_PRODUCTION', false),
    'is_sanitized' => true,
    'is_3ds' => true,

    // Batas waktu bayar setelah Snap dibuka. Lewat dari ini Midtrans menandai transaksi kedaluwarsa,
    // jadi pesanan yang tidak jadi dibayar tidak menggantung selamanya.
    'expiry_minutes' => (int) env('MIDTRANS_EXPIRY_MINUTES', 30),

    // Opsional. Contoh: https://xxxx.ngrok-free.dev/api/payments/midtrans/callback
    'notification_url' => env('MIDTRANS_NOTIFICATION_URL'),
];
