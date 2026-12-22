<?php

namespace App\Providers;

use App\Events\TransactionCreated;
use App\Listeners\SendTransactionNotificationToGroupMembers;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->forceCanonicalRootUrl();

        Event::listen(
            TransactionCreated::class,
            SendTransactionNotificationToGroupMembers::class,
        );

        // Push notification Android (FCM) untuk SEMUA jalur pembuatan transaksi
        \App\Models\Transaction::observe(\App\Observers\TransactionObserver::class);
        // Jejak audit semua perubahan transaksi (buat/ubah/hapus/pulihkan)
        \App\Models\Transaction::observe(\App\Observers\TransactionAuditObserver::class);
    }

    /**
     * Di produksi semua URL absolut (aset Vite, route(), tautan reset password,
     * header Link preload) dibangun dari APP_URL, bukan dari host permintaan.
     *
     * Server web di depan aplikasi meneruskan X-Forwarded-Host kiriman klien
     * sebagai Host, sehingga tanpa ini penyerang bisa membuat halaman memuat
     * skrip dari domainnya sendiri (host header injection / cache poisoning).
     */
    public function forceCanonicalRootUrl(): void
    {
        if (! $this->app->environment('production')) {
            return;
        }

        $root = rtrim((string) config('app.url'), '/');
        $parts = parse_url($root);

        if (empty($parts['scheme']) || empty($parts['host'])) {
            return;
        }

        URL::forceRootUrl($root);
        URL::forceScheme($parts['scheme']);
    }
}
