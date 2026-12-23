<?php

namespace App\Services;

use App\Models\Bank;
use App\Models\Channel;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\Log;

class WhatsAppNotificationService
{
    protected $whatsappService;

    protected $systemTenantId = 1; // Tenant sistem untuk notifikasi

    protected $superAdminWhatsAppNumber; // Nomor WhatsApp super admin (config/services.php finwa.super_admin_number)

    public function __construct(WhatsAppService $whatsappService)
    {
        $this->whatsappService = $whatsappService;
        $this->superAdminWhatsAppNumber = (string) config('services.finwa.super_admin_number');
    }

    /**
     * Get system channel that is connected
     * Priority: Find channel by super admin WhatsApp number, fallback to system tenant
     */
    protected function getSystemChannel(): ?Channel
    {
        try {
            // First, try to find channel by super admin WhatsApp number (from any tenant)
            $superAdminChannel = Channel::where('type', 'whatsapp')
                ->where('channel_account', $this->superAdminWhatsAppNumber)
                ->where('is_active', true)
                ->get()
                ->first(function ($channel) {
                    $config = $channel->config ?? [];
                    $sessionId = $config['session_id'] ?? null;

                    if (! $sessionId) {
                        return false;
                    }

                    // Check if session is connected
                    $statusResult = $this->whatsappService->getSessionStatus($sessionId);
                    if ($statusResult['success']) {
                        $status = strtolower($statusResult['status'] ?? 'unknown');

                        return in_array($status, ['connected', 'authenticated']);
                    }

                    return false;
                });

            if ($superAdminChannel) {
                Log::info('Using super admin WhatsApp channel for notification', [
                    'channel_id' => $superAdminChannel->id,
                    'channel_account' => $superAdminChannel->channel_account,
                    'tenant_id' => $superAdminChannel->tenant_id,
                ]);

                return $superAdminChannel;
            }

            // Fallback: Get first connected WhatsApp channel from system tenant
            $channel = Channel::where('tenant_id', $this->systemTenantId)
                ->where('type', 'whatsapp')
                ->where('is_active', true)
                ->get()
                ->first(function ($channel) {
                    $config = $channel->config ?? [];
                    $sessionId = $config['session_id'] ?? null;

                    if (! $sessionId) {
                        return false;
                    }

                    // Check if session is connected
                    $statusResult = $this->whatsappService->getSessionStatus($sessionId);
                    if ($statusResult['success']) {
                        $status = strtolower($statusResult['status'] ?? 'unknown');

                        return in_array($status, ['connected', 'authenticated']);
                    }

                    return false;
                });

            if ($channel) {
                Log::info('Using system tenant WhatsApp channel for notification', [
                    'channel_id' => $channel->id,
                    'channel_account' => $channel->channel_account,
                    'tenant_id' => $channel->tenant_id,
                ]);
            }

            return $channel;
        } catch (\Exception $e) {
            Log::error('Error getting system channel', [
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Send notification message
     * Supports LID format for users who originally sent messages via LID
     *
     * @param  string  $toNumber  Phone number or LID address
     * @param  string  $message  Message to send
     * @param  int|null  $userId  Optional user ID to look up LID mapping
     */
    protected function sendNotification(string $toNumber, string $message, ?int $userId = null): bool
    {
        try {
            $channel = $this->getSystemChannel();

            if (! $channel) {
                Log::warning('System WhatsApp channel not available for notification', [
                    'to_number' => $toNumber,
                ]);

                return false;
            }

            $config = $channel->config ?? [];
            $sessionId = $config['session_id'] ?? null;

            if (! $sessionId) {
                Log::warning('System WhatsApp channel has no session ID', [
                    'channel_id' => $channel->id,
                    'to_number' => $toNumber,
                ]);

                return false;
            }

            // Check if we have a LID mapping for this user
            $lidAddress = null;
            if ($userId) {
                $lidMapping = \App\Models\UserWhatsAppNumber::where('user_id', $userId)
                    ->where('is_lid', true)
                    ->first();

                if ($lidMapping) {
                    $lidAddress = $lidMapping->whatsapp_number;
                    if (! str_contains($lidAddress, '@lid')) {
                        $lidAddress .= '@lid';
                    }
                    Log::info('Found LID mapping for user', [
                        'user_id' => $userId,
                        'lid_address' => $lidAddress,
                    ]);
                }
            }

            // Also check if the number itself looks like an internal ID (not a valid phone number)
            // Indonesian phone numbers with country code: 628xxxx = 12-13 digits max
            // Internal WhatsApp IDs can be 15+ digits
            $cleanNumber = preg_replace('/[^0-9]/', '', $toNumber);
            $isInternalId = strlen($cleanNumber) >= 14; // Indonesian numbers are max ~13 digits with country code

            if ($isInternalId && ! $lidAddress) {
                // This looks like an internal ID, try to send as LID
                $lidAddress = $cleanNumber.'@lid';
                Log::info('Number looks like internal ID, using as LID', [
                    'original' => $toNumber,
                    'lid_address' => $lidAddress,
                    'number_length' => strlen($cleanNumber),
                ]);
            }

            // Delay 2 detik antar pesan untuk menghindari WhatsApp restrict/ban
            sleep(2);

            // Send message via LID if available, otherwise normal phone number.
            // simulateTyping=false karena ini notifikasi sistem (registrasi/aktivasi), bukan percakapan.
            if ($lidAddress) {
                $result = $this->whatsappService->sendMessageToLid($sessionId, $lidAddress, $message, 'text', false);
            } else {
                $result = $this->whatsappService->sendMessage($sessionId, $toNumber, $message, 'text', null, false);
            }

            if ($result['success']) {
                Log::info('WhatsApp notification sent successfully', [
                    'to_number' => $toNumber,
                    'lid_address' => $lidAddress,
                    'channel_id' => $channel->id,
                ]);

                return true;
            } else {
                Log::error('Failed to send WhatsApp notification', [
                    'to_number' => $toNumber,
                    'lid_address' => $lidAddress,
                    'error' => $result['error'] ?? 'Unknown error',
                    'channel_id' => $channel->id,
                ]);

                return false;
            }
        } catch (\Exception $e) {
            Log::error('Exception sending WhatsApp notification', [
                'to_number' => $toNumber,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return false;
        }
    }

    /**
     * Send registration notification
     */
    public function sendRegistrationNotification(User $user, Tenant $tenant, ?\App\Models\Subscription $subscription = null): bool
    {
        if (! $user->whatsapp_number) {
            Log::warning('User has no WhatsApp number, skipping notification', [
                'user_id' => $user->id,
                'email' => $user->email,
            ]);

            return false;
        }

        // Get active banks for payment information
        $banks = Bank::where('is_active', true)
            ->orderBy('name')
            ->get();

        // Build message
        $message = "🎉 *Selamat! Akun Anda Berhasil Dibuat*\n\n";
        $message .= 'Halo '.$user->name.",\n\n";
        $message .= "Terima kasih telah mendaftar di FinWa.\n\n";

        $message .= "*📋 Informasi Akun:*\n";
        $message .= '• Nama: '.$user->name."\n";
        $message .= '• Email: '.$user->email."\n";
        $message .= '• WhatsApp: '.$user->whatsapp_number."\n";

        // Determine if this is a free or paid plan
        $isFree = ! $subscription || $subscription->price == 0 || $subscription->plan === 'free';

        $message .= "\n*💰 Status Paket:*\n";

        if ($isFree) {
            $message .= "• Paket: *GRATIS* ✨\n";
            $message .= "• 📊 50 transaksi/bulan | Catat via chat\n";
            $message .= "• Status: *AKTIF* ✅\n\n";
        } else {
            // Paid Plan (Pending)
            $planName = $subscription ? ucfirst($subscription->plan) : 'Premium';
            $message .= '• Paket: '.$planName."\n";
            if ($subscription) {
                $message .= '• Durasi: '.$subscription->duration_months." bulan\n";
                $message .= '• Total: Rp '.number_format($subscription->price, 0, ',', '.')."\n";
            }
            $message .= "• Status: *MENUNGGU PEMBAYARAN* ⏳\n\n";
        }

        if (! $isFree && $banks->count() > 0) {
            $message .= "*🏦 Rekening Pembayaran:*\n";
            foreach ($banks as $bank) {
                $message .= '• '.$bank->name."\n";
                $message .= '  No. Rek: '.$bank->account_number."\n";
                $message .= '  A/N: '.$bank->account_name."\n";
                if ($bank->description) {
                    $message .= '  '.$bank->description."\n";
                }
                $message .= "\n";
            }
            $message .= "Silakan transfer dan upload bukti pembayaran via Dashboard.\n\n";
        }

        $message .= "━━━━━━━━━━━━━━━━━\n\n";

        if ($isFree) {
            $message .= "🚀 *Mulai Sekarang!*\n\n";

            $message .= "🌐 Login di: https://finwa.web.id/login\n";
            $message .= "📱 Download di Play Store: https://play.google.com/store/apps/details?id=com.idea.finwa\n\n";

            $message .= "Anda bisa langsung mencatat keuangan:\n";
            $message .= "• Ketik: _\"makan siang 25rb\"_\n";
            $message .= "• Ketik: _\"gaji bulan ini 5jt\"_\n";
            $message .= "• Kirim foto struk belanja 📸\n\n";

            $message .= "💡 Ketik *help* untuk panduan lengkap\n";
            $message .= "📖 Panduan lengkap: https://finwa.web.id/panduan-umkm\n";
            $message .= "💬 Gabung Grup: https://chat.whatsapp.com/DAjG9zU2e9vAi8jiDp5jar\n\n";

            $message .= "🚀 *Upgrade ke Premium* untuk scan struk & download laporan!\n";
            $message .= "👉 https://finwa.web.id/subscriptions\n\n";
        } else {
            $message .= "Akun akan diaktifkan setelah pembayaran dikonfirmasi.\n\n";
        }

        $message .= 'Selamat menggunakan FinWa! 🎉';

        return $this->sendNotification($user->whatsapp_number, $message, $user->id);
    }

    /**
     * Send activation notification.
     *
     * Pelanggan yang memperpanjang mendapat pesan perpanjangan, bukan pesan
     * "akun diaktifkan" + panduan mulai yang ditujukan untuk pelanggan baru.
     *
     * @param  bool|null  $isRenewal  null = dideteksi dari riwayat langganan tenant
     */
    public function sendActivationNotification(User $user, Tenant $tenant, \App\Models\Subscription $subscription, ?bool $isRenewal = null): bool
    {
        if (! $user->whatsapp_number) {
            Log::warning('User has no WhatsApp number, skipping activation notification', [
                'user_id' => $user->id,
                'email' => $user->email,
            ]);

            return false;
        }

        $isRenewal ??= $this->isRenewal($subscription);

        $message = $this->buildActivationMessage($user, $subscription, $isRenewal);

        return $this->sendNotification($user->whatsapp_number, $message, $user->id);
    }

    /**
     * Perpanjangan = tenant sudah pernah punya paket berbayar sebelum langganan ini:
     *  - pengajuan dari tombol "Perpanjang" (request_type = extend), atau
     *  - saat mengajukan, tenant sedang memakai paket berbayar
     *    (metadata current_subscription_id menunjuk langganan berbayar), atau
     *  - ada langganan berbayar lain milik tenant yang sudah berakhir (expired).
     * Trial/free yang naik ke paket berbayar untuk pertama kali bukan perpanjangan.
     *
     * Status 'cancelled' saja tidak dipakai sebagai tanda: paket lama yang digantikan
     * paket baru dan pengajuan yang ditolak sama-sama berstatus cancelled.
     */
    public function isRenewal(\App\Models\Subscription $subscription): bool
    {
        $metadata = $subscription->metadata ?? [];

        if (($metadata['request_type'] ?? null) === 'extend') {
            return true;
        }

        $otherPaid = \App\Models\Subscription::where('tenant_id', $subscription->tenant_id)
            ->where('id', '!=', $subscription->id)
            ->whereNotIn('plan', ['free', 'trial']);

        $currentId = $metadata['current_subscription_id'] ?? null;
        if ($currentId && (clone $otherPaid)->where('id', $currentId)->exists()) {
            return true;
        }

        return $otherPaid->where('status', 'expired')->exists();
    }

    /**
     * Build activation / renewal message
     */
    public function buildActivationMessage(User $user, \App\Models\Subscription $subscription, bool $isRenewal = false): string
    {
        if ($isRenewal) {
            $message = "✅ *Langganan Berhasil Diperpanjang!*\n\n";
            $message .= 'Halo '.$user->name.",\n\n";
            $message .= "Pembayaran perpanjangan Anda sudah kami terima. Terima kasih sudah melanjutkan langganan FinWa. 🙏\n\n";
        } else {
            $message = "✅ *Akun Anda Telah Diaktifkan!*\n\n";
            $message .= 'Halo '.$user->name.",\n\n";
            $message .= "Selamat! Pembayaran Anda telah dikonfirmasi. 🎉\n\n";
        }

        // Duration label with discount info
        $durationLabel = $subscription->duration_months.' bulan';
        $discountLabel = '';
        switch ($subscription->duration_months) {
            case 3:
                $discountLabel = ' (Hemat 5%!)';
                break;
            case 6:
                $discountLabel = ' (Hemat 10%!)';
                break;
            case 12:
                $discountLabel = ' (Hemat 15%! 🔥)';
                break;
        }

        $message .= $isRenewal ? "*📋 Rincian Perpanjangan:*\n" : "*📋 Informasi Langganan:*\n";
        $message .= '• Paket: '.ucfirst($subscription->plan)." ✨\n";
        $message .= '• Durasi: '.$durationLabel.$discountLabel."\n";
        $message .= '• Total: Rp '.number_format($subscription->price, 0, ',', '.')."\n";
        $message .= "• Status: Aktif ✅\n";
        if ($subscription->ends_at) {
            $message .= '• Berlaku hingga: '.$subscription->ends_at->translatedFormat('d F Y')."\n";
        }
        $message .= "\n";

        $message .= "━━━━━━━━━━━━━━━━━\n\n";

        if ($isRenewal) {
            $message .= "Semua catatan keuangan Anda tetap tersimpan. Silakan lanjut mencatat seperti biasa lewat chat ini. 📝\n\n";
            $message .= '🔗 Dashboard: '.config('app.url')."/dashboard\n";
            $message .= "Butuh bantuan? Hubungi admin: https://wa.link/vcz1jx\n\n";
            $message .= 'Terima kasih telah setia bersama FinWa! 🌟';

            return $message;
        }

        $message .= "🚀 *Mulai Sekarang!*\n\n";
        $message .= "Catat keuangan Anda dengan mudah:\n";
        $message .= "• Ketik: _\"makan siang 25rb\"_\n";
        $message .= "• Ketik: _\"gaji bulan ini 5jt\"_\n";
        $message .= "• Kirim foto struk belanja 📸\n\n";

        $message .= "*📊 Cek Keuangan:*\n";
        $message .= "• Ketik: _\"ringkasan bulan ini\"_\n";
        $message .= "• Ketik: _\"cek cashflow\"_\n\n";

        $message .= "💡 Ketik *help* untuk panduan lengkap\n\n";
        $message .= '🔗 Dashboard: '.config('app.url')."/dashboard\n\n";
        $message .= 'Terima kasih telah berlangganan FinWa! 🌟';

        return $message;
    }
}
