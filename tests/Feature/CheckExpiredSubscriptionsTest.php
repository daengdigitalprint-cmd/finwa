<?php

/**
 * subscriptions:check-expired — paket berbayar yang lewat tanggal ditandai expired
 * dan tenant diturunkan ke paket free. Satu baris yang gagal tidak boleh
 * menghentikan baris lain (di produksi satu langganan tanpa tenant menggagalkan
 * seluruh perintah tiap malam, Agu–Des 2026).
 */

use App\Models\Subscription;
use App\Models\Tenant;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    // Enum plan di SQLite tes belum memuat 'free' (migrasinya hanya untuk MySQL);
    // longgarkan kolomnya agar perintah bisa membuat paket free seperti di produksi.
    Schema::table('subscriptions', function (Blueprint $table) {
        $table->string('plan')->default('starter')->change();
    });
});

afterEach(function () {
    Subscription::flushEventListeners();
});

function expiryTenant(string $slug): Tenant
{
    return Tenant::create(['name' => strtoupper($slug), 'slug' => $slug, 'is_active' => true]);
}

function expirySub(Tenant $tenant, array $attrs = []): Subscription
{
    return Subscription::create(array_merge([
        'tenant_id' => $tenant->id,
        'plan' => 'growth',
        'duration_months' => 1,
        'price' => 20000,
        'status' => 'active',
        'starts_at' => Carbon::now()->subMonths(2),
        'ends_at' => Carbon::now()->subMonth(),
    ], $attrs));
}

it('paket berbayar lewat tanggal menjadi expired dan tenant mendapat paket free', function () {
    $tenant = expiryTenant('habis');
    $sub = expirySub($tenant);

    $this->artisan('subscriptions:check-expired')->assertSuccessful();

    expect($sub->fresh()->status)->toBe('expired');

    $free = Subscription::where('tenant_id', $tenant->id)->where('plan', 'free')->first();
    expect($free)->not->toBeNull()
        ->and($free->status)->toBe('active')
        ->and($free->ends_at)->toBeNull()
        ->and($free->metadata['previous_subscription_id'])->toBe($sub->id);
});

it('paket yang masih berlaku tidak disentuh', function () {
    $tenant = expiryTenant('berlaku');
    $sub = expirySub($tenant, ['ends_at' => Carbon::now()->addWeek()]);

    $this->artisan('subscriptions:check-expired')->assertSuccessful();

    expect($sub->fresh()->status)->toBe('active')
        ->and(Subscription::where('tenant_id', $tenant->id)->count())->toBe(1);
});

it('satu baris yang gagal tidak menghentikan baris berikutnya', function () {
    $bad = expirySub(expiryTenant('rusak'));
    $goodTenant = expiryTenant('sehat');
    $good = expirySub($goodTenant);

    // Tiru baris yang ditolak database (di produksi: foreign key tenant yang sudah tidak ada)
    Subscription::updating(function (Subscription $s) use ($bad) {
        if ($s->id === $bad->id) {
            throw new RuntimeException('foreign key constraint fails');
        }
    });

    $this->artisan('subscriptions:check-expired')
        ->expectsOutputToContain("Failed for subscription {$bad->id}")
        ->assertFailed();

    expect($bad->fresh()->status)->toBe('active')
        ->and($good->fresh()->status)->toBe('expired')
        ->and(Subscription::where('tenant_id', $goodTenant->id)->where('plan', 'free')->where('status', 'active')->exists())->toBeTrue();
});

it('gagal membuat paket free membatalkan perubahan baris itu saja', function () {
    $tenant = expiryTenant('batal');
    $sub = expirySub($tenant);

    Subscription::creating(function () {
        throw new RuntimeException('tidak bisa membuat paket free');
    });

    $this->artisan('subscriptions:check-expired')->assertFailed();

    // Tetap active supaya dicoba lagi malam berikutnya, bukan expired tanpa paket free
    expect($sub->fresh()->status)->toBe('active');
});

it('dry-run tidak mengubah data', function () {
    $tenant = expiryTenant('coba');
    $sub = expirySub($tenant);

    $this->artisan('subscriptions:check-expired', ['--dry-run' => true])
        ->expectsOutputToContain("Would expire subscription {$sub->id}")
        ->assertSuccessful();

    expect($sub->fresh()->status)->toBe('active')
        ->and(Subscription::where('tenant_id', $tenant->id)->count())->toBe(1);
});
