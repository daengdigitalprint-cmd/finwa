<?php

use App\Helpers\BatchTransactionHelper;
use App\Services\Transaction\TransactionExtractorService;
use App\Support\AmountParser;

/**
 * Bug produksi 30 Des 2026: "Dana masuk SHB 1000.000" tidak dibalas sama sekali.
 * Akar: pemisah ribuan salah tempat — pembaca nominal hanya menangkap ekor
 * "000.000" = Rp 0, lalu prompt konfirmasi batal diam-diam. Varian lain malah
 * tercatat dengan nominal salah ("2500.000" → Rp 500.000).
 */
it('membaca nominal dengan pemisah ribuan salah tempat', function (string $text, int $expected) {
    expect(BatchTransactionHelper::extractAmount($text))->toBe($expected);
})->with([
    ['Dana masuk SHB 1000.000', 1_000_000],
    ['gaji 1000.000', 1_000_000],
    ['beli hp 2500.000', 2_500_000],
    ['transfer 10000.000', 10_000_000],
    ['bayar 1000.500', 1_000_500],
    ['Dana masuk SHB 1000.000.', 1_000_000],
    ['dp rumah Rp.1500.000', 1_500_000],
    ['jual motor 12000,000', 12_000_000],
]);

it('tidak mengubah nominal yang formatnya sudah benar', function (string $text, int $expected) {
    expect(BatchTransactionHelper::extractAmount($text))->toBe($expected);
})->with([
    ['Dana masuk SHB 1.000.000', 1_000_000],
    ['Dana masuk SHB 1000000', 1_000_000],
    ['makan 15000.00', 15_000],
    ['beli kopi 25.000', 25_000],
    ['makan siang 50rb', 50_000],
    ['gaji 1,5jt', 1_500_000],
]);

it('fixMisplacedThousands hanya menyentuh angka 4+ digit yang diikuti kelompok 3 digit', function () {
    expect(AmountParser::fixMisplacedThousands('masuk 1000.000 dan 2500.000'))->toBe('masuk 1000000 dan 2500000')
        ->and(AmountParser::fixMisplacedThousands('makan 15000.00'))->toBe('makan 15000.00')
        ->and(AmountParser::fixMisplacedThousands('beli 1.250.000'))->toBe('beli 1.250.000')
        ->and(AmountParser::fixMisplacedThousands('tgl 2026.12.30'))->toBe('tgl 2026.12.30')
        ->and(AmountParser::fixMisplacedThousands('hp 0812.3456.789'))->toBe('hp 0812.3456.789');
});

it('jawaban nominal singkat "1000.000" terbaca satu juta', function () {
    expect(AmountParser::parseAnswer('1000.000'))->toBe(1_000_000);
});

it('deskripsi tidak menyisakan potongan angka', function () {
    $extractor = new TransactionExtractorService;

    expect($extractor->extractDescriptionFromLine('Dana masuk SHB 1000.000'))->toBe('Dana masuk SHB');
});
