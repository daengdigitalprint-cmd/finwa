<?php

namespace App\Services\Wallet;

use App\Models\Balance;

/**
 * Mencari dompet MILIK USER yang disebut di sebuah teks.
 *
 * Kebalikan dari tebakan regex ("kata setelah pakai/via = dompet"): di sini nama
 * dompet diambil dari daftar dompet tenant, lalu dicari di teks. Jadi
 * "lewat rek mandiri" menemukan dompet "Bank Mandiri", sedangkan "pakai sendok"
 * tidak menemukan apa-apa. Tidak pernah membuat dompet baru.
 */
class WalletResolver
{
    /** Kata yang menandai cara bayar / dompet tujuan, tepat sebelum nama dompet. */
    private const CUE = '(?:pakai|pake|pakek|pk|menggunakan|gunakan|via|lewat|melalui|dari|dr|ke|masuk|tf|trf|transfer|debit|qris|saldo|dompet|rekening|rek|bank|akun|wallet|e-?wallet|kartu|atm)';

    /** Kata pengisi yang boleh berada di antara penanda dan nama dompet ("lewat rek mandiri"). */
    private const FILLER = '(?:(?:bank|rek|rekening|dompet|saldo|akun|wallet|e-?wallet|qris|debit|kartu|atm|ke|di|dari)\s+){0,2}';

    private const AMOUNT = '(?:rp\.?\s*)?\d[\d.,]*\s*(?:rb|ribu|rebu|k|jt|juta)?';

    /** Nama terlalu umum untuk dicocokkan sebagai kata lepas. */
    private const GENERIC = ['utama', 'pribadi', 'saya', 'aku', 'baru', 'lama', 'uang', 'kas'];

    /**
     * Nomor dompet tepat setelah nama ("bca 2", "mandiri 1") — bukan nominal ("bca 2jt",
     * "bca 100"), bukan jumlah/tanggal ("bca 2 kali", "bca 31 des").
     */
    public const INDEX = '\s+(\d{1,2})(?![\d.,\p{L}])(?!\s*(?:rb|ribu|rebu|k|jt|juta|x|kali|pcs|buah|biji|item|porsi|bungkus|botol|gelas|lembar|orang|kg|gram|liter|hari|minggu|bulan|tahun|jan|feb|mar|apr|mei|jun|jul|agu|agt|ags|aug|sep|okt|oct|nov|des|dec)\b)';

    /**
     * Nama dompet untuk dibandingkan: tanpa awalan umum, spasi, tanda baca, huruf besar.
     * "BCA 1" = "bca1" = "Bank BCA 1"; "Mandiri 2" = "mandiri2".
     */
    public static function compact(string $name): string
    {
        $n = mb_strtolower(trim($name));
        $n = (string) preg_replace('/^(?:(?:bank|saldo|rekening|rek|dompet|e-?wallet|wallet|akun)\s+)+/u', '', $n);

        return (string) preg_replace('/[^\p{L}\p{N}]+/u', '', $n);
    }

    /**
     * Nama bernomor ("mandiri2", "bca 2") yang dompetnya TIDAK ada, padahal user punya
     * dompet bernomor lain dari nama yang sama ("Mandiri1", "BCA 1"). Nama seperti ini
     * menunjuk satu dompet tertentu — tidak boleh dialihkan diam-diam ke saudaranya.
     *
     * @param  iterable<Balance>  $wallets  dompet aktif milik tenant
     */
    public static function isNumberedSiblingMiss(string $name, iterable $wallets): bool
    {
        $want = self::compact($name);
        if (! preg_match('/^(.*\p{L})\d{1,3}$/u', $want, $m)) {
            return false;
        }

        $sibling = '/^'.preg_quote($m[1], '/').'\d{1,3}$/u';
        $hasSibling = false;
        foreach ($wallets as $wallet) {
            $have = self::compact((string) $wallet->account_name);
            if ($have === $want) {
                return false; // dompetnya ada
            }
            $hasSibling = $hasSibling || preg_match($sibling, $have) === 1;
        }

        return $hasSibling;
    }

    /** "bca" + teks "… ke bca 2" → "bca 2" (nomor dompet ikut terbawa). */
    public static function withIndex(string $name, string $text): string
    {
        $name = trim($name);
        if ($name === '' || preg_match('/\d$/u', $name)) {
            return $name;
        }

        return preg_match('/(?<![\p{L}\p{N}])'.preg_quote($name, '/').self::INDEX.'/iu', $text, $m)
            ? $name.' '.$m[1]
            : $name;
    }

    /**
     * Pola nama dompet yang longgar terhadap spasi di batas huruf↔angka:
     * dompet "BCA1" cocok dengan "bca 1", dompet "Mandiri 2" cocok dengan "mandiri2".
     */
    private static function flexible(string $needle): string
    {
        $chunks = preg_split('/\s+|(?<=\p{L})(?=\p{N})|(?<=\p{N})(?=\p{L})/u', $needle, -1, PREG_SPLIT_NO_EMPTY) ?: [$needle];
        $pattern = '';
        foreach ($chunks as $i => $chunk) {
            if ($i > 0) {
                $prev = $chunks[$i - 1];
                $letterDigit = (bool) (preg_match('/\p{L}$/u', $prev) && preg_match('/^\p{N}/u', $chunk))
                    || (bool) (preg_match('/\p{N}$/u', $prev) && preg_match('/^\p{L}/u', $chunk));
                $pattern .= $letterDigit ? '\s*' : '\s+';
            }
            $pattern .= preg_quote($chunk, '/');
        }

        return $pattern;
    }

    /**
     * @param  bool  $anywhere  true: nama dompet cukup muncul sebagai kata utuh di mana pun
     *                          (untuk teks pendek yang memang berisi cara bayar, mis. keterangan
     *                          foto atau kandidat "masuk bca"). false: harus didahului penanda
     *                          cara bayar atau berada tepat setelah nominal di akhir pesan.
     */
    public function match(int $tenantId, string $text, bool $anywhere = false): ?Balance
    {
        $text = mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $text)));
        if ($text === '') {
            return null;
        }

        $best = null;
        $bestLen = 0;
        $wallets = Balance::where('tenant_id', $tenantId)->where('is_active', true)->get();

        foreach ($wallets as $wallet) {
            foreach ($this->needles((string) $wallet->account_name) as $needle) {
                if (mb_strlen($needle) <= $bestLen) {
                    continue;
                }
                $n = self::flexible($needle);
                // Nama berakhiran nomor ("bca 1") tidak boleh menelan nominal: "ke bca 1 juta"
                if (preg_match('/\d$/u', $needle)) {
                    $n .= '(?!\s*(?:rb|ribu|rebu|k|jt|juta)\b)(?![.,]\d)';
                }
                $word = '(?<![\p{L}\p{N}])'.$n.'(?![\p{L}\p{N}])';

                $hit = $anywhere
                    ? preg_match('/'.$word.'/u', $text)
                    : (preg_match('/(?<![\p{L}\p{N}])'.self::CUE.'\s+'.self::FILLER.$n.'(?![\p{L}\p{N}])/u', $text)
                        || preg_match('/'.self::AMOUNT.'\s+'.$n.'\s*[.!]*$/u', $text));

                // "ke bca 2" saat user punya "BCA" dan "BCA 1": yang dimaksud dompet
                // bernomor 2, bukan "BCA" — jangan dicocokkan ke nama tanpa nomornya.
                if ($hit && ! preg_match('/\d$/u', $needle)
                    && preg_match('/'.$word.self::INDEX.'/u', $text, $idx)
                    && self::isNumberedSiblingMiss($needle.$idx[1], $wallets)) {
                    $hit = false;
                }

                if ($hit) {
                    $best = $wallet;
                    $bestLen = mb_strlen($needle);
                }
            }
        }

        return $best;
    }

    /**
     * Bentuk nama dompet yang dicari: nama lengkap dan nama tanpa awalan umum
     * ("Bank Mandiri" → "bank mandiri", "mandiri").
     *
     * @return list<string>
     */
    private function needles(string $accountName): array
    {
        $full = mb_strtolower(trim($accountName));
        $short = trim((string) preg_replace('/^(?:bank|dompet|rekening|rek|e-?wallet|wallet|akun|saldo)\s+/u', '', $full));

        $needles = [];
        foreach (array_unique([$full, $short]) as $needle) {
            if (mb_strlen($needle) >= 3 && ! in_array($needle, self::GENERIC, true)) {
                $needles[] = $needle;
            }
        }

        return $needles;
    }

    /**
     * Kandidat nama yang tidak cocok dengan dompet mana pun: apakah memang nama
     * rekening/e-wallet (layak diperingatkan ke user), atau hanya kata biasa yang
     * salah ditebak ("makan siang", "bulan lalu") sehingga cukup diabaikan?
     */
    public function looksLikeWalletName(string $candidate, string $messageText = ''): bool
    {
        $c = mb_strtolower(trim($candidate));
        if ($c === '') {
            return false;
        }

        $known = 'bca|bri|brimo|bni|mandiri|livin|bsi|btn|cimb|permata|danamon|jago|seabank|blu|jenius|neo|ocbc|maybank|panin|mega|bjb|'
            .'gopay|ovo|dana|shopeepay|spay|linkaja|flazz|e-?money|brizzi|tapcash|cash|tunai|bank|tabungan|rekening|dompet|e-?wallet|wallet';
        // Boleh bernomor: "mandiri2", "bca 2"
        if (preg_match('/(?<![\p{L}\p{N}])(?:'.$known.')\d{0,3}(?![\p{L}\p{N}])/u', $c)) {
            return true;
        }

        // Disebut eksplisit sebagai dompet: "pakai dompet liburan"
        return $messageText !== '' && (bool) preg_match(
            '/(?<![\p{L}\p{N}])(?:dompet|rekening|rek|akun|wallet|e-?wallet|tabungan)\s+'.preg_quote($c, '/').'(?![\p{L}\p{N}])/u',
            mb_strtolower($messageText)
        );
    }
}
