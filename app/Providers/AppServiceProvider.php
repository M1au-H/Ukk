<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        // Project ini pakai Sanctum token (Bearer), bukan session/cookie berbasis web,
        // jadi endpoint /broadcasting/auth WAJIB divalidasi pakai guard 'sanctum',
        // bukan default 'web' (yang mengandalkan cookie session dan tidak akan
        // mengenali token Bearer yang dikirim dari Postman atau Vue app nanti).
        Broadcast::routes(['middleware' => ['auth:sanctum']]);

        require base_path('routes/channels.php');

        // Login: 5 percobaan per menit untuk kombinasi email + alamat IP (mencegah tebak password).
        RateLimiter::for('login', fn (Request $request) => Limit::perMinute(5)
            ->by(strtolower((string) $request->input('email')).'|'.$request->ip()));

        // Buat pesanan: dibatasi per SESI pelanggan, bukan hanya per IP. Kalau hanya per IP, semua
        // pelanggan yang lewat satu alamat (misal ngrok) berbagi satu jatah. Batas IP dibuat longgar.
        RateLimiter::for('orders', fn (Request $request) => [
            Limit::perMinute(4)->by('sesi:'.($request->input('session_token') ?: $request->ip())),
            Limit::perMinute(120)->by('ip:'.$request->ip()),
        ]);

        // Cek pembayaran ke Midtrans: aplikasi pelanggan memanggilnya tiap beberapa detik, dibatasi per sesi.
        RateLimiter::for('sync', fn (Request $request) => Limit::perMinute(60)
            ->by('sync:'.($request->input('session_token') ?: $request->ip())));
    }
}
