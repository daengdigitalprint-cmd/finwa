<?php

/**
 * Pesan WhatsApp setelah pembayaran dikonfirmasi:
 *  - pelanggan baru   → "Akun Anda Telah Diaktifkan" + panduan mulai
 *  - perpanjangan     → "Langganan Berhasil Diperpanjang", tanpa panduan pelanggan baru
 */

use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Services\WhatsAppNotificationService;
use Carbon\Carbon;

function renewalTenant(string $slug = 'ansor'): Tenant
{
    return Tenant::create(['name' => strtoupper($slug), 'slug' => $slug, 'is_active' => true]);
}

function renewalSub(Tenant $tenant, array $attrs = []): Subscription
{
    return Subscription::create(array_merge([
        'tenant_id' => $tenant->id,
        'plan' => 'growth',
        'duration_months' => 1,
        'price' => 20000,
        'status' => 'active',
        'starts_at' => Carbon::parse('2026-12-22 10:00:00'),
        'ends_at' => Carbon::parse('2027-01-22 10:00:00'),
    ], $attrs));
}

// Catatan: paket 'free' tidak bisa dibuat di SQLite tes (enum plan hanya diperluas di MySQL),
// jadi riwayat "belum pernah bayar" diwakili pengajuan yang dibatalkan.
it('pembelian pertama bukan perpanjangan, meski ada pengajuan lama yang dibatalkan', function () {
    $tenant = renewalTenant();
    renewalSub($tenant, ['status' => 'cancelled']);
    $new = renewalSub($tenant, ['metadata' => ['request_type' => 'upgrade']]);

    expect(app(WhatsAppNotificationService::class)->isRenewal($new))->toBeFalse();
});

it('langganan berbayar yang sudah berakhir lalu bayar lagi = perpanjangan', function () {
    $tenant = renewalTenant();
    renewalSub($tenant, ['status' => 'expired', 'starts_at' => Carbon::parse('2026-11-01'), 'ends_at' => Carbon::parse('2026-12-01')]);
    $new = renewalSub($tenant, ['metadata' => ['request_type' => 'upgrade']]);

    expect(app(WhatsAppNotificationService::class)->isRenewal($new))->toBeTrue();
});

// Kasus produksi: paket lama tidak pernah berstatus expired — ia langsung 'cancelled'
// saat paket baru diaktifkan, dan pengajuannya tercatat request_type 'new'.
it('mengajukan saat masih memakai paket berbayar = perpanjangan, meski paket lama kini cancelled', function () {
    $tenant = renewalTenant();
    $old = renewalSub($tenant, ['status' => 'cancelled', 'starts_at' => Carbon::parse('2026-10-31'), 'ends_at' => Carbon::parse('2026-12-01')]);
    $new = renewalSub($tenant, ['metadata' => ['request_type' => 'new', 'current_subscription_id' => $old->id]]);

    expect(app(WhatsAppNotificationService::class)->isRenewal($new))->toBeTrue();
});

it('current_subscription_id milik tenant lain tidak dihitung', function () {
    $foreign = renewalSub(renewalTenant('lain'));
    $new = renewalSub(renewalTenant(), ['metadata' => ['request_type' => 'new', 'current_subscription_id' => $foreign->id]]);

    expect(app(WhatsAppNotificationService::class)->isRenewal($new))->toBeFalse();
});

it('pengajuan dari tombol Perpanjang = perpanjangan', function () {
    $tenant = renewalTenant();
    $new = renewalSub($tenant, ['metadata' => ['request_type' => 'extend']]);

    expect(app(WhatsAppNotificationService::class)->isRenewal($new))->toBeTrue();
});

it('langganan expired milik tenant lain tidak dihitung', function () {
    renewalSub(renewalTenant('lain'), ['status' => 'expired']);
    $new = renewalSub(renewalTenant());

    expect(app(WhatsAppNotificationService::class)->isRenewal($new))->toBeFalse();
});

it('pesan perpanjangan tidak memakai sapaan & panduan pelanggan baru', function () {
    $user = new User(['name' => 'PC Ansor Kraksaan']);
    $sub = renewalSub(renewalTenant());

    $message = app(WhatsAppNotificationService::class)->buildActivationMessage($user, $sub, true);

    expect($message)
        ->toContain('*Langganan Berhasil Diperpanjang!*')
        ->toContain('Halo PC Ansor Kraksaan,')
        ->toContain('• Paket: Growth')
        ->toContain('• Durasi: 1 bulan')
        ->toContain('• Total: Rp 20.000')
        ->toContain('• Berlaku hingga: 22 Januari 2027')
        ->not->toContain('Akun Anda Telah Diaktifkan')
        ->not->toContain('Mulai Sekarang')
        ->not->toContain('makan siang 25rb');
});

it('pesan pelanggan baru tetap berisi panduan mulai', function () {
    $user = new User(['name' => 'Budi']);
    $sub = renewalSub(renewalTenant(), ['duration_months' => 12, 'price' => 204000]);

    $message = app(WhatsAppNotificationService::class)->buildActivationMessage($user, $sub, false);

    expect($message)
        ->toContain('*Akun Anda Telah Diaktifkan!*')
        ->toContain('• Durasi: 12 bulan (Hemat 15%! 🔥)')
        ->toContain('Mulai Sekarang')
        ->toContain('• Berlaku hingga: 22 Januari 2027')
        ->not->toContain('Diperpanjang');
});
