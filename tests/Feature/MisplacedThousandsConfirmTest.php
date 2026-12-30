<?php

/**
 * Bug produksi 31 Des 2026: "Bop Dian 3000.000" dibalas sapaan ("Selamat malam! 👋").
 *  - FinWa-AI menebak intent "sapa" dan kode langsung membalas salam walau pesan
 *    bernominal (bahkan "Bop dian 3jt" semenit kemudian ikut dibalas salam).
 *  - Nominal berpemisah salah tempat sekarang DITANYAKAN dulu:
 *    "maksudnya Rp 3.000.000?" → ya / bukan / ketik nominal yang benar.
 */

use App\Jobs\ProcessIncomingMessage;
use App\Models\Balance;
use App\Models\Channel;
use App\Models\Message;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Category\CategoryManagerService;
use App\Services\WhatsAppService;
use App\Support\AmountParser;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

function mtSend(string $text): string
{
    $GLOBALS['mt_replies'] = [];
    $message = Message::create([
        'tenant_id' => test()->tenant->id, 'channel_id' => test()->channel->id, 'channel' => 'whatsapp',
        'channel_account' => '628999000333', 'sender_id' => '6281800000033',
        'message_id' => 'mt-'.uniqid('', true), 'type' => 'text', 'content' => $text, 'timestamp' => time(),
    ]);
    (new ProcessIncomingMessage($message))->handle();

    return implode("\n---\n", $GLOBALS['mt_replies']);
}

function mtUserTx()
{
    return Transaction::where('tenant_id', test()->tenant->id)
        ->where(fn ($q) => $q->whereNull('source')->orWhereNotIn('source', ['opening_balance', 'balance_adjustment']))
        ->get();
}

beforeEach(function () {
    Cache::flush();
    // FinWa-AI HIDUP dan selalu menebak "sapa" — persis kejadian di produksi
    config([
        'services.finwa_ai.enabled' => true,
        'services.finwa_ai.url' => 'https://finwa-ai.test',
        'services.finwa_hybrid_llm.enabled' => false,
        'services.finwa_chat_llm.enabled' => false,
        'finwa_reply_edit.enabled' => false,
        'finwa_push.enabled' => false,
    ]);
    Http::fake(function (Request $request) {
        if (str_contains($request->url(), '/process/text')) {
            return Http::response(['intent' => 'sapa', 'confidence' => 0.59, 'entities' => ['nominal' => 0]], 200);
        }

        return Http::response(['error' => 'offline'], 500);
    });

    $mock = $this->mock(WhatsAppService::class);
    $mock->shouldIgnoreMissing();
    $mock->shouldReceive('sendMessage')->andReturnUsing(function ($s, $to, $text) {
        $GLOBALS['mt_replies'][] = $text;

        return ['success' => true, 'data' => ['messageId' => 'wa-'.count($GLOBALS['mt_replies'])]];
    });

    $this->tenant = Tenant::create(['name' => 'Titik', 'slug' => 'titik', 'is_active' => true]);
    $this->channel = Channel::create([
        'tenant_id' => $this->tenant->id, 'type' => 'whatsapp', 'channel_account' => '628999000333',
        'name' => 'Titik', 'config' => ['session_id' => 'wa_titik'], 'is_active' => true,
    ]);
    User::create([
        'name' => 'Titik', 'email' => 'titik@example.com', 'password' => bcrypt('x'),
        'whatsapp_number' => '6281800000033', 'tenant_id' => $this->tenant->id,
    ]);
    Subscription::create(['tenant_id' => $this->tenant->id, 'plan' => 'pro', 'duration_months' => 1, 'price' => 0, 'status' => 'active']);
    (new CategoryManagerService)->createCategoriesForTenant($this->tenant->id);
    Balance::create([
        'tenant_id' => $this->tenant->id, 'account_name' => 'Dompet Utama', 'account_type' => 'cash', 'currency' => 'IDR',
        'balance' => 1_000_000, 'balance_date' => now()->toDateString(), 'is_active' => true, 'is_default' => true,
    ]);
});

it('misplacedThousands mengurai pesan satu baris dengan satu nominal salah titik', function () {
    expect(AmountParser::misplacedThousands('Bop Dian 3000.000'))->toBe([
        'raw' => '3000.000', 'amount' => 3_000_000, 'base' => 'Bop Dian', 'fixed' => 'Bop Dian 3000000',
    ])
        ->and(AmountParser::misplacedThousands('dp rumah Rp 1500.000 lunas')['base'])->toBe('dp rumah lunas')
        ->and(AmountParser::misplacedThousands('Bop Dian 3.000.000'))->toBeNull()
        ->and(AmountParser::misplacedThousands('Bop Dian 3jt'))->toBeNull()
        ->and(AmountParser::misplacedThousands('makan 15000.00'))->toBeNull()
        ->and(AmountParser::misplacedThousands("a 1000.000\nb 2000.000"))->toBeNull();
});

it('WA: "Bop Dian 3000.000" ditanya "maksudnya Rp 3.000.000?", bukan dibalas sapaan', function () {
    $reply = mtSend('Bop Dian 3000.000');

    expect($reply)->toContain('Bop Dian 3000.000')
        ->toContain('maksudnya *Rp 3.000.000*?')
        ->toContain('Ya, Rp 3.000.000')
        ->not->toContain('👋')
        ->and(mtUserTx())->toHaveCount(0);
});

it('WA: jawab "ya" → ditanya jenisnya, lalu tercatat Rp 3.000.000', function () {
    mtSend('Bop Dian 3000.000');

    $reply = mtSend('ya');
    expect($reply)->toContain('Konfirmasi Transaksi')
        ->toContain('Rp 3.000.000')
        ->and(mtUserTx())->toHaveCount(0);

    mtSend('1');
    $tx = mtUserTx()->sole();
    expect((int) $tx->amount)->toBe(3_000_000)->and($tx->type)->toBe('expense');
});

it('WA: jawab "bukan" → tidak dicatat', function () {
    mtSend('Bop Dian 3000.000');

    expect(mtSend('bukan'))->toContain('tidak dicatat')
        ->and(mtUserTx())->toHaveCount(0);
});

it('WA: boleh langsung mengetik nominal yang benar', function () {
    mtSend('Bop Dian 3000.000');

    expect(mtSend('3,5jt'))->toContain('Konfirmasi Transaksi')->toContain('Rp 3.500.000');
});

it('WA: pesan berkata transaksi langsung dicatat setelah "ya"', function () {
    expect(mtSend('gaji 1000.000'))->toContain('maksudnya *Rp 1.000.000*?');

    mtSend('ya');
    $tx = mtUserTx()->sole();
    expect((int) $tx->amount)->toBe(1_000_000)->and($tx->type)->toBe('income');
});

it('WA: "Bop dian 3jt" yang ditebak AI sebagai sapaan tetap diproses sebagai transaksi', function () {
    $reply = mtSend('Bop dian 3jt');

    expect($reply)->toContain('Konfirmasi Transaksi')
        ->toContain('Rp 3.000.000')
        ->not->toContain('👋');
});

it('WA: sapaan sungguhan tetap dibalas salam', function (string $text) {
    expect(mtSend($text))->toContain('👋')->and(mtUserTx())->toHaveCount(0);
})->with(['halo', 'selamat pagi', 'pagi kak 2026']);
