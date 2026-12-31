<?php

/**
 * Bug produksi 31 Des 2026: dompet bernomor selalu jatuh ke dompet yang salah.
 *  - "dapet transfer 100rb ke Mandiri2" / "masuk 100rb ke mandiri2" → tercatat di Mandiri1
 *  - "masuk 100rb ke bca 1" / "… ke bca 2"                          → tercatat di BCA
 * Akar: nama dinormalkan jadi nama bank ("Mandiri2" → "Bank Mandiri") lalu diambil
 * dompet pertama yang mengandung kata itu; dan angka sesudah nama dibuang ("bca 2" → "bca").
 */

use App\Jobs\ProcessIncomingMessage;
use App\Models\Balance;
use App\Models\Channel;
use App\Models\Message;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\Transaction;
use App\Models\User;
use App\Services\BalanceService;
use App\Services\Category\CategoryManagerService;
use App\Services\Transaction\TransactionExtractorService;
use App\Services\Wallet\WalletResolver;
use App\Services\WhatsAppService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

function nwSend(string $text): string
{
    $GLOBALS['nw_replies'] = [];
    $message = Message::create([
        'tenant_id' => test()->tenant->id, 'channel_id' => test()->channel->id, 'channel' => 'whatsapp',
        'channel_account' => '628999000444', 'sender_id' => '6281800000044',
        'message_id' => 'nw-'.uniqid('', true), 'type' => 'text', 'content' => $text, 'timestamp' => time(),
    ]);
    (new ProcessIncomingMessage($message))->handle();

    return implode("\n---\n", $GLOBALS['nw_replies']);
}

function nwLastWallet(): ?string
{
    return Transaction::where('tenant_id', test()->tenant->id)
        ->where(fn ($q) => $q->whereNull('source')->orWhereNotIn('source', ['opening_balance', 'balance_adjustment']))
        ->latest('id')->first()?->balance?->account_name;
}

function nwWallet(string $name, bool $default = false): Balance
{
    return Balance::create([
        'tenant_id' => test()->tenant->id, 'account_name' => $name, 'account_type' => $default ? 'cash' : 'bank',
        'currency' => 'IDR', 'balance' => 1_000_000, 'balance_date' => now()->toDateString(),
        'is_active' => true, 'is_default' => $default,
    ]);
}

beforeEach(function () {
    Cache::flush();
    config(['services.finwa_ai.enabled' => false, 'finwa_reply_edit.enabled' => false, 'finwa_push.enabled' => false]);
    Http::fake(['*' => Http::response(['error' => 'offline'], 500)]);
    $mock = $this->mock(WhatsAppService::class);
    $mock->shouldIgnoreMissing();
    $mock->shouldReceive('sendMessage')->andReturnUsing(function ($s, $to, $text) {
        $GLOBALS['nw_replies'][] = $text;

        return ['success' => true, 'data' => ['messageId' => 'wa-'.count($GLOBALS['nw_replies'])]];
    });

    $this->tenant = Tenant::create(['name' => 'Nomor', 'slug' => 'nomor', 'is_active' => true]);
    $this->channel = Channel::create([
        'tenant_id' => $this->tenant->id, 'type' => 'whatsapp', 'channel_account' => '628999000444',
        'name' => 'Nomor', 'config' => ['session_id' => 'wa_nomor'], 'is_active' => true,
    ]);
    User::create([
        'name' => 'Nomor', 'email' => 'nomor@example.com', 'password' => bcrypt('x'),
        'whatsapp_number' => '6281800000044', 'tenant_id' => $this->tenant->id,
    ]);
    Subscription::create(['tenant_id' => $this->tenant->id, 'plan' => 'pro', 'duration_months' => 1, 'price' => 0, 'status' => 'active']);
    (new CategoryManagerService)->createCategoriesForTenant($this->tenant->id);

    // Urutan id sengaja: dompet "yang salah" dibuat lebih dulu (dulu selalu terpilih)
    nwWallet('Dompet Utama', true);
    nwWallet('BCA');
    nwWallet('BCA 1');
    nwWallet('Mandiri1');
    nwWallet('Mandiri 2');
});

// ── Unit ────────────────────────────────────────────────────────────────────

it('compact menyamakan spasi, huruf besar, dan awalan umum', function () {
    expect(WalletResolver::compact('BCA 1'))->toBe('bca1')
        ->and(WalletResolver::compact('bca1'))->toBe('bca1')
        ->and(WalletResolver::compact('Bank BCA 1'))->toBe('bca1')
        ->and(WalletResolver::compact('Mandiri 2'))->toBe('mandiri2')
        ->and(WalletResolver::compact('Dompet'))->toBe('dompet');
});

it('withIndex membawa nomor dompet, bukan nominal/jumlah/tanggal', function (string $name, string $text, string $expected) {
    expect(WalletResolver::withIndex($name, $text))->toBe($expected);
})->with([
    ['bca', 'masuk 100rb ke bca 2', 'bca 2'],
    ['bca', 'Nasi bakar 5rb BCA 1', 'bca 1'],
    ['bca', 'masuk ke bca 100rb', 'bca'],
    ['bca', 'masuk ke bca 2jt', 'bca'],
    ['bca', 'masuk ke bca 2 juta', 'bca'],
    ['bca', 'bayar pakai bca 2 kali 50rb', 'bca'],
    ['bca', 'transfer dari bca 31 des 500rb', 'bca'],
    ['bca', 'masuk ke bca 25.000', 'bca'],
    ['mandiri2', 'masuk 100rb ke mandiri2', 'mandiri2'],
]);

it('extractAccountNameFromMessage tidak lagi membuang nomor dompet', function (string $text, string $expected) {
    expect((new TransactionExtractorService)->extractAccountNameFromMessage($text))->toBe($expected);
})->with([
    ['masuk 100rb ke bca 1', 'bca 1'],
    ['masuk 100rb ke bca 2', 'bca 2'],
    ['masuk 100rb ke bca', 'bca'],
    ['masuk 100rb ke mandiri2', 'mandiri2'],
]);

it('findOrCreateBalance: nama bernomor menunjuk dompetnya sendiri', function (string $asked, ?string $expected) {
    expect(app(BalanceService::class)->findOrCreateBalance($this->tenant->id, $asked, null)?->account_name)->toBe($expected);
})->with([
    ['Mandiri2', 'Mandiri 2'],
    ['mandiri 2', 'Mandiri 2'],
    ['mandiri1', 'Mandiri1'],
    ['mandiri 1', 'Mandiri1'],
    ['bca 1', 'BCA 1'],
    ['bca1', 'BCA 1'],
    ['bca', 'BCA'],
    ['bank bca', 'BCA'],
    ['bca 2', null],      // tidak ada → jangan dialihkan ke BCA / BCA 1
    ['mandiri3', null],   // tidak ada → jangan dialihkan ke Mandiri1
]);

it('findOrCreateBalance: tanpa dompet bernomor, perilaku lama tetap', function () {
    Balance::where('tenant_id', $this->tenant->id)->whereIn('account_name', ['BCA 1', 'Mandiri1', 'Mandiri 2'])->delete();
    nwWallet('Bank Mandiri');

    $svc = app(BalanceService::class);
    expect($svc->findOrCreateBalance($this->tenant->id, 'mandiri', null)?->account_name)->toBe('Bank Mandiri')
        ->and($svc->findOrCreateBalance($this->tenant->id, 'bca', null)?->account_name)->toBe('BCA')
        ->and($svc->findOrCreateBalance($this->tenant->id, 'bca ya', null)?->account_name)->toBe('BCA');
});

it('findOrCreateBalance: dompet bernomor baru dibuat dengan nama aslinya', function () {
    $svc = app(BalanceService::class);

    expect($svc->findOrCreateBalance($this->tenant->id, 'Mandiri3', 'bank')?->account_name)->toBe('Mandiri3')
        ->and($svc->findOrCreateBalance($this->tenant->id, 'bca 2', 'bank')?->account_name)->toBe('BCA 2');
});

it('WalletResolver: "bca 2" tidak dicocokkan ke dompet "BCA"', function () {
    $resolver = app(WalletResolver::class);

    expect($resolver->match($this->tenant->id, 'masuk 100rb ke bca 2')?->account_name)->toBeNull()
        ->and($resolver->match($this->tenant->id, 'masuk 100rb ke bca 1')?->account_name)->toBe('BCA 1')
        ->and($resolver->match($this->tenant->id, 'masuk 100rb ke bca1')?->account_name)->toBe('BCA 1')
        ->and($resolver->match($this->tenant->id, 'masuk 100rb ke bca')?->account_name)->toBe('BCA')
        ->and($resolver->match($this->tenant->id, 'masuk ke bca 1 juta')?->account_name)->toBe('BCA')
        ->and($resolver->match($this->tenant->id, 'masuk 100rb ke mandiri2')?->account_name)->toBe('Mandiri 2')
        ->and($resolver->match($this->tenant->id, 'masuk 100rb ke mandiri 1')?->account_name)->toBe('Mandiri1');
});

// ── WhatsApp ────────────────────────────────────────────────────────────────

it('WA: pesan dari laporan tercatat di dompet yang disebut', function (string $text, string $wallet) {
    nwSend($text);

    expect(nwLastWallet())->toBe($wallet);
})->with([
    ['dapet transfer 100rb ke Mandiri2', 'Mandiri 2'],
    ['Sarapan 5rb bca 1', 'BCA 1'],
    ['Nasi Bakar 5rb ambil dari bca 1', 'BCA 1'],
    ['Makan 20rb dari bca', 'BCA'],
    ['gaji 100rb ke mandiri2', 'Mandiri 2'],
    ['gaji 100rb ke bca 1', 'BCA 1'],
]);

// Tanpa AI, "masuk 100rb ke X" ditanya jenisnya dulu; dompet tujuan sudah harus benar
// di pertanyaannya, dan tetap benar setelah dijawab "2" (pemasukan).
it('WA: "masuk 100rb ke …" menawarkan lalu mencatat ke dompet yang disebut', function (string $text, string $wallet) {
    expect(nwSend($text))->toContain("ke *{$wallet}*");

    nwSend('2');
    expect(nwLastWallet())->toBe($wallet);
})->with([
    ['masuk 100rb ke mandiri2', 'Mandiri 2'],
    ['masuk 100rb ke bca', 'BCA'],
    ['masuk 100rb ke bca 1', 'BCA 1'],
]);

it('WA: "gaji 100rb ke bca 2" tidak masuk ke BCA dan user diberi tahu dompetnya belum ada', function () {
    $reply = nwSend('gaji 100rb ke bca 2');

    expect(nwLastWallet())->toBe('Dompet Utama')
        ->and($reply)->toContain('belum terdaftar')
        ->and($reply)->toContain('Bca 2');
});

// Di log yang sama: "tambah dompet Mandiri2" membuat dompet "Bank Mandiri" (angka "2"
// dianggap saldo awal dan dibuang), sehingga user tidak pernah bisa membuat Mandiri2.
it('WA: "tambah dompet" mempertahankan nomor di nama dompet', function (string $text, string $name, int $balance) {
    Balance::where('tenant_id', $this->tenant->id)->where('account_name', 'Mandiri 2')->delete();

    expect(nwSend($text))->toContain('Dompet Berhasil Ditambahkan')->toContain("*{$name}*");

    $wallet = Balance::where('tenant_id', $this->tenant->id)->where('account_name', $name)->sole();
    expect((int) $wallet->balance)->toBe($balance)
        ->and(Balance::where('tenant_id', $this->tenant->id)->where('account_name', 'like', 'Bank %')->count())->toBe(0);
})->with([
    ['tambah dompet Mandiri2', 'Mandiri2', 0],
    ['tambah dompet Mandiri2 100rb', 'Mandiri2', 100_000],
    ['tambah dompet bca 2', 'BCA 2', 0],
    ['tambah dompet bca 2 saldo 50000', 'BCA 2', 50_000],
    ['tambah dompet Jago 250000', 'Jago', 250_000],
]);

it('WA: "tambah dompet BCA1" ditolak bila "BCA 1" sudah ada', function () {
    expect(nwSend('tambah dompet BCA1'))->toContain('Dompet Sudah Ada')->toContain('BCA 1')
        ->and(Balance::where('tenant_id', $this->tenant->id)->where('account_name', 'BCA1')->count())->toBe(0);
});

it('WA: "masuk 100rb ke bca 2" tidak ditawarkan ke BCA', function () {
    expect(nwSend('masuk 100rb ke bca 2'))->not->toContain('ke *BCA*')->not->toContain('ke *BCA 1*');

    nwSend('2');
    expect(nwLastWallet())->toBe('Dompet Utama');
});
