<?php

/**
 * Super admin mengonfirmasi pembayaran (pending → active):
 * masa aktif dihitung sejak dikonfirmasi, bukan sejak pengajuan dibuat.
 * Tanggal yang sengaja diubah admin di form tetap dipakai apa adanya.
 */

use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use Carbon\Carbon;

beforeEach(function () {
    // Konfirmasi pada 23 Des 2026 04:27, pengajuan dibuat 22 Des 2026 21:55
    Carbon::setTestNow('2026-12-23 04:27:00');

    $this->admin = User::factory()->create();
    $this->admin->forceFill(['is_super_admin' => true, 'email_verified_at' => now()])->save();

    // Tenant tanpa user ber-WhatsApp → tidak ada notifikasi yang dikirim saat tes
    $this->tenant = Tenant::create(['name' => 'ANSOR', 'slug' => 'ansor', 'is_active' => true]);
});

afterEach(function () {
    Carbon::setTestNow();
});

function pendingRequest(Tenant $tenant, array $attrs = []): Subscription
{
    return Subscription::create(array_merge([
        'tenant_id' => $tenant->id,
        'plan' => 'growth',
        'duration_months' => 1,
        'price' => 20000,
        'status' => 'pending',
        'starts_at' => Carbon::parse('2026-12-22 21:55:57'),
        'ends_at' => Carbon::parse('2027-01-22 21:55:57'),
    ], $attrs));
}

function confirmSubscription($test, Subscription $sub, array $payload)
{
    return $test->actingAs($test->admin)
        ->put(route('superadmin.subscriptions.update', $sub), $payload)
        ->assertRedirect();
}

it('konfirmasi dengan tanggal bawaan form: masa aktif mulai saat dikonfirmasi', function () {
    $sub = pendingRequest($this->tenant);

    // Form edit mengirim tanggal tersimpan apa adanya
    confirmSubscription($this, $sub, ['status' => 'active', 'starts_at' => '2026-12-22', 'ends_at' => '2027-01-22']);

    $sub->refresh();
    expect($sub->status)->toBe('active')
        ->and($sub->starts_at->toDateTimeString())->toBe('2026-12-23 04:27:00')
        ->and($sub->ends_at->toDateTimeString())->toBe('2027-01-23 04:27:00');
});

it('konfirmasi beberapa hari setelah pengajuan tidak memotong masa aktif', function () {
    $sub = pendingRequest($this->tenant, [
        'duration_months' => 3,
        'starts_at' => Carbon::parse('2026-12-15 09:00:00'),
        'ends_at' => Carbon::parse('2027-03-15 09:00:00'),
    ]);

    confirmSubscription($this, $sub, ['status' => 'active', 'starts_at' => '2026-12-15', 'ends_at' => '2027-03-15']);

    expect($sub->fresh()->ends_at->toDateString())->toBe('2027-03-23');
});

it('tanggal yang diubah admin di form dipakai apa adanya', function () {
    $sub = pendingRequest($this->tenant);

    confirmSubscription($this, $sub, ['status' => 'active', 'starts_at' => '2026-12-20', 'ends_at' => '2027-02-20']);

    $sub->refresh();
    expect($sub->starts_at->toDateString())->toBe('2026-12-20')
        ->and($sub->ends_at->toDateString())->toBe('2027-02-20');
});

it('perpanjangan yang mulai di masa depan tidak digeser', function () {
    $sub = pendingRequest($this->tenant, [
        'starts_at' => Carbon::parse('2026-12-28 00:00:00'),
        'ends_at' => Carbon::parse('2027-01-28 00:00:00'),
    ]);

    confirmSubscription($this, $sub, ['status' => 'active', 'starts_at' => '2026-12-28', 'ends_at' => '2027-01-28']);

    $sub->refresh();
    expect($sub->starts_at->toDateString())->toBe('2026-12-28')
        ->and($sub->ends_at->toDateString())->toBe('2027-01-28');
});

it('mengedit tanggal langganan yang sudah aktif tidak menghitung ulang', function () {
    $sub = pendingRequest($this->tenant, ['status' => 'active']);

    confirmSubscription($this, $sub, ['status' => 'active', 'starts_at' => '2026-12-22', 'ends_at' => '2027-01-22']);

    expect($sub->fresh()->ends_at->toDateString())->toBe('2027-01-22');
});

it('menolak pengajuan (pending → cancelled) tidak mengubah tanggal', function () {
    $sub = pendingRequest($this->tenant);

    confirmSubscription($this, $sub, ['status' => 'cancelled', 'starts_at' => '2026-12-22', 'ends_at' => '2027-01-22']);

    $sub->refresh();
    expect($sub->status)->toBe('cancelled')
        ->and($sub->ends_at->toDateString())->toBe('2027-01-22');
});
