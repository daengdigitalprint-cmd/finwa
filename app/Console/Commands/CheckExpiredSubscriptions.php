<?php

namespace App\Console\Commands;

use App\Models\Subscription;
use App\Models\Tenant;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class CheckExpiredSubscriptions extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'subscriptions:check-expired {--dry-run : Hanya tampilkan apa yang akan diproses, tanpa mengubah data}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Check and update expired subscriptions, downgrade to free plan';

    /**
     * Execute the console command.
     *
     * Tiap langganan diproses sendiri-sendiri: satu baris yang gagal dicatat lalu
     * dilewati, tidak menghentikan baris berikutnya. (Agu–Des 2026 satu langganan
     * tanpa tenant menggagalkan seluruh perintah setiap malam.)
     */
    public function handle()
    {
        $dryRun = (bool) $this->option('dry-run');

        $this->info('Checking for expired subscriptions...'.($dryRun ? ' (dry run)' : ''));

        // Find active paid subscriptions that have expired (exclude free — free never expires)
        $expiredSubscriptions = Subscription::where('status', 'active')
            ->whereNotNull('ends_at')
            ->where('ends_at', '<', Carbon::now())
            ->where('plan', '!=', 'free')
            ->orderBy('id')
            ->get();

        $expiredCount = 0;
        $downgradedCount = 0;
        $skippedCount = 0;
        $failedCount = 0;

        foreach ($expiredSubscriptions as $subscription) {
            // Langganan yatim: tenant sudah dihapus permanen. Baris seperti ini tidak bisa
            // di-update (foreign key) dan tidak punya pemilik untuk diturunkan ke free.
            if (! Tenant::withTrashed()->whereKey($subscription->tenant_id)->exists()) {
                $skippedCount++;
                $this->warn("Skipped subscription {$subscription->id}: tenant {$subscription->tenant_id} not found.");

                continue;
            }

            if ($dryRun) {
                $expiredCount++;
                $this->line("Would expire subscription {$subscription->id} (tenant {$subscription->tenant_id}, {$subscription->plan}, ended {$subscription->ends_at->toDateString()})");

                continue;
            }

            try {
                $downgraded = DB::transaction(fn () => $this->expireAndDowngrade($subscription));

                $expiredCount++;
                if ($downgraded) {
                    $downgradedCount++;
                }
            } catch (\Throwable $e) {
                $failedCount++;
                $this->error("Failed for subscription {$subscription->id}: {$e->getMessage()}");

                Log::error('Failed to expire subscription', [
                    'subscription_id' => $subscription->id,
                    'tenant_id' => $subscription->tenant_id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        if ($dryRun) {
            $this->info("Dry run: {$expiredCount} would be expired, {$skippedCount} skipped (no tenant). Nothing was changed.");

            return Command::SUCCESS;
        }

        $this->info("Updated {$expiredCount} expired subscriptions.");
        $this->info("Downgraded {$downgradedCount} tenants to free plan.");

        if ($skippedCount > 0) {
            $this->warn("Skipped {$skippedCount} subscriptions without a tenant.");
        }

        if ($failedCount > 0) {
            $this->error("Failed to process {$failedCount} subscriptions (see log).");

            return Command::FAILURE;
        }

        return Command::SUCCESS;
    }

    /**
     * Mark one subscription as expired and give the tenant a free plan if it has none.
     *
     * @return bool true bila paket free baru dibuat
     */
    protected function expireAndDowngrade(Subscription $subscription): bool
    {
        $subscription->update(['status' => 'expired']);

        // Check if tenant already has an active free subscription
        $hasActiveFree = Subscription::where('tenant_id', $subscription->tenant_id)
            ->where('status', 'active')
            ->where('plan', 'free')
            ->exists();

        if ($hasActiveFree) {
            return false;
        }

        // Auto-create free subscription so user can still access the app with limited features
        Subscription::create([
            'tenant_id' => $subscription->tenant_id,
            'plan' => 'free',
            'duration_months' => 0,
            'price' => 0,
            'status' => 'active',
            'starts_at' => Carbon::now(),
            'ends_at' => null, // Free plan never expires
            'payment_provider' => 'internal',
            'payment_reference' => null,
            'metadata' => [
                'downgraded_from' => $subscription->plan,
                'downgraded_at' => Carbon::now()->toIso8601String(),
                'previous_subscription_id' => $subscription->id,
                'previous_ends_at' => $subscription->ends_at->toIso8601String(),
            ],
        ]);

        Log::info('Subscription downgraded to free', [
            'tenant_id' => $subscription->tenant_id,
            'previous_plan' => $subscription->plan,
            'previous_subscription_id' => $subscription->id,
        ]);

        return true;
    }
}
