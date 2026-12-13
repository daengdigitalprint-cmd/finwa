<?php

/**
 * 13 Des 2026: "Cash back 85" dibalas "pesan tidak dikenali". Pengguna menerima
 * cashback Rp 85, tetapi:
 *  - "cash back" (dua kata) tidak dikenal; hanya "cashback" yang dikenal,
 *  - angka polos di bawah 3 digit tidak dianggap nominal.
 * Nominal kecil sekarang diterima bila konteksnya jelas: kata cashback, atau
 * mata uang eksplisit ("Rp 85", "85 rupiah"). "makan 25" tetap tidak dicatat Rp 25.
 */

use App\Jobs\ProcessIncomingMessage;
use App\Models\Balance;
use App\Models\Category;
use App\Models\Channel;
use App\Models\Message;
use App\Models\Tenant;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Category\CategoryManagerService;
use App\Services\WhatsAppService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

function cbSend(string $text): string
{
    $GLOBALS['cb_replies'] = [];
    $message = Message::create([
        'tenant_id' => test()->tenant->id, 'channel_id' => test()->channel->id, 'channel' => 'whatsapp',
        'channel_account' => '628999000566', 'sender_id' => '6281800000066',
        'message_id' => 'cb-'.uniqid('', true), 'type' => 'text', 'content' => $text, 'timestamp' => time(),
    ]);
    (new ProcessIncomingMessage($message))->handle();

    return implode("\n---\n", $GLOBALS['cb_replies']);
}

beforeEach(function () {
    Cache::flush();
    config(['services.finwa_ai.enabled' => false, 'finwa_reply_edit.enabled' => false, 'finwa_push.enabled' => false]);
    Http::fake(['*' => Http::response(['error' => 'offline'], 500)]);
    $mock = $this->mock(WhatsAppService::class);
    $mock->shouldIgnoreMissing();
    $mock->shouldReceive('sendMessage')->andReturnUsing(function ($s, $to, $text) {
        $GLOBALS['cb_replies'][] = $text;

        return ['success' => true, 'data' => ['messageId' => 'wa-'.count($GLOBALS['cb_replies'])]];
    });

    $this->tenant = Tenant::create(['name' => 'Cashback', 'slug' => 'cashback-small', 'is_active' => true]);
    $this->channel = Channel::create([
        'tenant_id' => $this->tenant->id, 'type' => 'whatsapp', 'channel_account' => '628999000566',
        'name' => 'Cashback', 'config' => ['session_id' => 'wa_cb'], 'is_active' => true,
    ]);
    User::create([
        'name' => 'Cashback', 'email' => 'cashback@example.com', 'password' => bcrypt('x'),
        'whatsapp_number' => '6281800000066', 'tenant_id' => $this->tenant->id,
    ]);
    (new CategoryManagerService)->createCategoriesForTenant($this->tenant->id);
    Balance::create([
        'tenant_id' => $this->tenant->id, 'account_name' => 'Dompet Utama', 'account_type' => 'cash',
        'currency' => 'IDR', 'balance' => 1_000_000, 'balance_date' => now()->toDateString(),
        'is_active' => true, 'is_default' => true,
    ]);
});

it('mencatat cashback bernominal kecil sebagai pemasukan', function (string $text, int $expected) {
    $reply = cbSend($text);

    $tx = Transaction::where('tenant_id', $this->tenant->id)->latest('id')->first();
    expect($reply)->not->toContain('tidak dikenali');
    expect($tx)->not->toBeNull();
    expect((int) $tx->amount)->toBe($expected);
    expect($tx->type)->toBe('income');
    expect(Category::find($tx->category_id)?->type)->toBe('pendapatan_refund');
})->with([
    ['Cash back 85', 85],
    ['cashback 85', 85],
    ['dapat cash back 150', 150],
    ['cashback Rp 85', 85],
    ['cash back 85 rupiah', 85],
    ['Cash back 5000', 5000],
    ['cashback 2rb', 2000],
]);

it('angka 2 digit tanpa konteks tetap tidak dicatat sebagai rupiah', function () {
    cbSend('makan 25');

    expect(Transaction::where('tenant_id', $this->tenant->id)->where('amount', 25)->exists())->toBeFalse();
});

it('balasan cashback kecil menampilkan Rp 85', function () {
    expect(cbSend('Cash back 85'))->toContain('Rp 85')->not->toContain('85.000');
});

it('"bensin 50" tetap ditanyakan ribu atau juta', function () {
    $reply = cbSend('bensin 50');

    expect($reply)->toContain('maksudnya berapa');
    expect(Transaction::where('tenant_id', $this->tenant->id)->exists())->toBeFalse();
});
