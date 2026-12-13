<?php

namespace App\Helpers;

use Illuminate\Support\Facades\Log;

/**
 * Helper untuk batch transaction - detect dan sum multiple amounts
 */
class BatchTransactionHelper
{
    /**
     * Check if text contains multiple amounts (batch transaction)
     */
    public static function isBatchTransaction(string $text): bool
    {
        // Skip if empty
        if (empty(trim($text))) {
            return false;
        }

        $textLower = strtolower($text);

        if (\App\Support\AmountParser::composite($text) !== null) {
            return false;
        }

        // INDICATORS THAT THIS IS A SINGLE RECEIPT (NOT A BATCH)
        // If it contains receipt keywords, it's likely a single transaction with multiple items
        $receiptKeywords = ['total', 'subtotal', 'tunai', 'kembali', 'change', 'grand total', 'pajak', 'tax', 'diskon', 'discount'];
        foreach ($receiptKeywords as $keyword) {
            if (preg_match('/\b'.preg_quote($keyword, '/').'\b/i', $textLower)) {
                return false;
            }
        }

        // Indicators of batch transaction:
        // 1. Multiple lines with dashes/bullets
        // 2. Multiple amounts found
        // 3. Contains list markers (-, *, •, numbers)

        $hasListMarkers = preg_match('/^\s*[-*•]\s+/m', $text) || preg_match('/^\s*\d+[.)]/m', $text);

        $amounts = self::extractAllAmounts($text);
        $hasMultipleAmounts = count($amounts) >= 2;

        // Check for line-by-line amount pattern
        // Valid batch usually has: [Description] [Amount] per line
        $lines = preg_split('/[\r\n]+/', trim($text));
        $linesWithAmount = 0;
        foreach ($lines as $line) {
            if (self::extractSingleAmount($line) > 0) {
                $linesWithAmount++;
            }
        }

        // Only consider it a batch if:
        // 1. Has explicit list markers AND multiple amounts
        // 2. Has multiple lines AND each line looks like a transaction (Description + Amount)
        // AND doesn't look like a single receipt (checked above)

        if ($hasListMarkers && $hasMultipleAmounts) {
            return true;
        }

        // Satu baris berisi ≥2 nominal (mis. "Beli rokok 24000 sama jajan 6000")
        // tetap batch, selama bukan struk (guard receipt di atas sudah jalan).
        if ($hasMultipleAmounts && count($lines) < 2) {
            return true;
        }

        // For non-marked lists, we need at least 2 distinct lines that each contain a valid amount
        // AND the number of amounts found should roughly match the number of lines with amounts
        if (count($lines) >= 2 && $linesWithAmount >= 2 && $hasMultipleAmounts) {
            // Additional guard: if it's a very long text (like raw OCR), be more skeptical
            if (strlen($text) > 500) {
                return false;
            }

            return true;
        }

        return false;
    }

    /**
     * Extract ALL amounts from text (for batch transactions)
     * Returns array of amounts
     */
    public static function extractAllAmounts(string $text): array
    {
        $amounts = [];
        $text = \App\Support\AmountParser::normalize($text);
        $textLower = strtolower($text);

        // Pattern 0 (HIGHEST PRIORITY): Rp-prefixed amounts with dot separators
        // e.g., "Rp 13.730.000", "Rp 2.636.000", "Rp. 50.000"
        // Must be checked FIRST to avoid misinterpreting product dimensions ("100 X 50") as amounts
        if (preg_match_all('/rp\.?\s*(\d{1,3}(?:\.\d{3})+)/i', $text, $rpDotMatches)) {
            foreach ($rpDotMatches[1] as $match) {
                $amounts[] = (int) str_replace('.', '', $match);
            }
        }

        // Pattern 0b: Rp-prefixed amounts with suffix (e.g., "Rp 50rb", "Rp 1,5jt")
        if (empty($amounts) && preg_match_all('/rp\.?\s*(\d+(?:[.,]\d+)?)\s*(rb|ribu|rebu|k|jt|juta)/i', $textLower, $rpSufMatches, PREG_SET_ORDER)) {
            foreach ($rpSufMatches as $match) {
                $num = floatval(str_replace(',', '.', $match[1]));
                $suffix = strtolower($match[2]);
                $multipliers = [
                    'rb' => 1000, 'ribu' => 1000, 'rebu' => 1000, 'k' => 1000,
                    'jt' => 1000000, 'juta' => 1000000,
                ];
                $val = (int) ($num * ($multipliers[$suffix] ?? 1));
                if ($val > 0) {
                    $amounts[] = $val;
                }
            }
        }

        // If Rp-prefixed amounts found, return them (skip non-Rp patterns to avoid double-counting)
        if (! empty($amounts)) {
            return $amounts;
        }

        // Pattern 1: Numbers with suffix (10k, 5rb, 2jt)
        if (preg_match_all('/\b(\d+(?:[.,]\d+)?)\s*(rb|ribu|rebu|k|jt|juta)\b/i', $textLower, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                $num = floatval(str_replace(',', '.', $match[1]));
                $suffix = strtolower($match[2]);

                $multipliers = [
                    'rb' => 1000, 'ribu' => 1000, 'rebu' => 1000, 'k' => 1000,
                    'jt' => 1000000, 'juta' => 1000000,
                ];

                $val = (int) ($num * ($multipliers[$suffix] ?? 1));
                if ($val > 0) {
                    $amounts[] = $val;
                }
            }
        }

        // Pattern 2: Plain numbers with dots (10.000, 25.000)
        if (empty($amounts) && preg_match_all('/(\d{1,3}(?:\.\d{3})+)/', $text, $matches)) {
            foreach ($matches[1] as $match) {
                $amounts[] = (int) str_replace('.', '', $match);
            }
        }

        // Pattern 2b: Numbers with space-separated thousands (75 000, 1 500 000)
        // Guard boundary: jangan sampai "150000 27092026" match "000 270".
        if (empty($amounts) && preg_match_all('/(?<!\d)(\d{1,3}(?:\s+\d{3})+)(?!\d)/', $text, $matches)) {
            foreach ($matches[1] as $match) {
                $amounts[] = (int) str_replace(' ', '', $match);
            }
        }

        // Pattern 2c: Angka polos tanpa suffix/pemisah (24000, 6000)
        // Contoh nyata: "Beli rokok 24000 sama jajan 6000".
        // Sebelumnya angka polos tidak dikenali sama sekali → batch tidak
        // terdeteksi → hanya nominal TERAKIR yang tercatat.
        // Guard: 4–9 digit, bukan diawali 0 (hindari nomor HP), dan bukan
        // tanggal compact 8 digit (27092026) agar tidak ikut dijumlahkan.
        if (empty($amounts) && preg_match_all('/\b(\d{4,9})\b/', $text, $matches)) {
            foreach ($matches[1] as $match) {
                if (str_starts_with($match, '0')) {
                    continue;
                }
                // ddMMyyyy compact: hari 01–31, bulan 01–12, tahun 19xx/20xx
                if (strlen($match) === 8
                    && preg_match('/^(0[1-9]|[12]\d|3[01])(0[1-9]|1[0-2])(19|20)\d{2}$/', $match)) {
                    continue;
                }
                $amounts[] = (int) $match;
            }
        }

        return $amounts;
    }

    /**
     * Extract amount with batch support
     * If batch detected, sum all amounts
     * Otherwise, return first amount
     */
    public static function extractAmount(string $text): ?int
    {
        $text = \App\Support\AmountParser::normalize($text);

        // Satu transaksi dengan 2 angka ("100rb kembalian 20rb", "3jt 400rb")
        if (($composite = \App\Support\AmountParser::composite($text)) !== null) {
            return $composite;
        }

        // Check if this is a batch transaction
        if (self::isBatchTransaction($text)) {
            $amounts = self::extractAllAmounts($text);
            if (! empty($amounts)) {
                $total = array_sum($amounts);
                Log::info('Batch transaction detected', [
                    'text' => substr($text, 0, 100),
                    'amounts' => $amounts,
                    'total' => $total,
                    'count' => count($amounts),
                ]);

                return $total;
            }
        }

        // Single transaction - extract first amount
        return self::extractSingleAmount($text);
    }

    /**
     * Extract single amount (original logic)
     */
    /**
     * Buang nomor HP/rekening agar tidak terbaca sebagai nominal
     * ("pulsa 50000 ke 0812345678" → nominal 50.000, bukan 812.345.678).
     */
    public static function stripPhoneNumbers(string $text): string
    {
        return (string) preg_replace('/(?<![\d.,])(?:\+?62|0)8\d{7,12}(?![\d.,])/', ' ', $text);
    }

    private static function extractSingleAmount(string $text): ?int
    {
        $text = self::stripPhoneNumbers($text);
        $textLower = strtolower($text);

        // Pattern -1 (HIGHEST PRIORITY): Rp-prefixed amounts
        // e.g., "Rp 13.730.000", "Rp. 2.636.000", "Rp 50rb", "Rp 1,5jt"
        // Must check BEFORE multiplication to avoid misinterpreting product dimensions
        // like "CNP 100 X 50" or "Siku 4 X 4 X 4" as math expressions
        if (preg_match('/rp\.?\s*(\d{1,3}(?:\.\d{3})+)/i', $text, $rpMatch)) {
            return (int) str_replace('.', '', $rpMatch[1]);
        }
        if (preg_match('/rp\.?\s*(\d+(?:[.,]\d+)?)\s*(rb|ribu|rebu|k|jt|juta)/i', $textLower, $rpMatch)) {
            $num = floatval(str_replace(',', '.', $rpMatch[1]));
            $suffix = strtolower($rpMatch[2]);
            $multipliers = [
                'rb' => 1000, 'ribu' => 1000, 'rebu' => 1000, 'k' => 1000,
                'jt' => 1000000, 'juta' => 1000000,
            ];

            return (int) ($num * ($multipliers[$suffix] ?? 1));
        }
        if (preg_match('/rp\.?\s*(\d{4,})/i', $text, $rpMatch)) {
            return (int) $rpMatch[1];
        }
        if (preg_match('/rp\.?\s*(\d{1,3}(?:\s+\d{3})+)(?!\d)/i', $text, $rpMatch)) {
            return (int) str_replace(' ', '', $rpMatch[1]);
        }

        $suffixValues = [
            'rb' => 1000, 'ribu' => 1000, 'rebu' => 1000, 'k' => 1000,
            'jt' => 1000000, 'juta' => 1000000,
        ];

        // Pattern 0a: jumlah × harga satuan ("beli kursi 3x 1jt", "2 x 12.500", "3 kali 50rb")
        // Operan kedua bersatuan / berformat ribuan → itulah harganya, operan pertama jumlahnya.
        if (preg_match('/\b(\d{1,3})\s*(?:x|kali|\*)\s*(\d+(?:[.,]\d+)?)\s*(rb|ribu|rebu|k|jt|juta)\b/i', $textLower, $m)) {
            return (int) round((int) $m[1] * floatval(str_replace(',', '.', $m[2])) * $suffixValues[strtolower($m[3])]);
        }
        if (preg_match('/\b(\d{1,3})\s*(?:x|kali|\*)\s*(\d{1,3}(?:\.\d{3})+)(?![\d,])/i', $textLower, $m)) {
            return (int) $m[1] * (int) str_replace('.', '', $m[2]);
        }

        // Pattern 0: Multiplication patterns (33000 dikali 3, 50rb x 2)
        // Only match when NOT followed by an Rp amount (already handled above)
        if (preg_match('/(\d+(?:[.,]\d+)?)\s*(rb|ribu|rebu|k|jt|juta)?\s*(?:dikali|kali|x|\*)\s*(\d+)/i', $textLower, $matches)) {
            $base = floatval(str_replace(',', '.', $matches[1]));
            $suffix = strtolower($matches[2] ?? '');
            $multiplier = (int) $matches[3];

            $suffixMultipliers = [
                'rb' => 1000, 'ribu' => 1000, 'rebu' => 1000, 'k' => 1000,
                'jt' => 1000000, 'juta' => 1000000,
            ];

            // Apply suffix if present
            if (! empty($suffix)) {
                $base = $base * ($suffixMultipliers[$suffix] ?? 1);
            } elseif ($base < 1000) {
                // Small number without suffix - assume ribu (e.g., "33 dikali 3" = 33000 x 3)
                $base = $base * 1000;
            }
            // else: large number like 33000, use as-is

            $total = (int) ($base * $multiplier);

            Log::info('Multiplication detected in batch helper', [
                'base' => $base,
                'multiplier' => $multiplier,
                'total' => $total,
                'text' => substr($text, 0, 100),
            ]);

            return $total;
        }

        // Pattern 1: Number with suffix (60rb, 5jt, 25k)
        if (preg_match('/\b(\d+(?:[.,]\d+)?)\s*(rb|ribu|rebu|k|jt|juta)\b/i', $textLower, $matches)) {
            $num = floatval(str_replace(',', '.', $matches[1]));
            $suffix = strtolower($matches[2]);

            $multipliers = [
                'rb' => 1000, 'ribu' => 1000, 'rebu' => 1000, 'k' => 1000,
                'jt' => 1000000, 'juta' => 1000000,
            ];

            return (int) ($num * ($multipliers[$suffix] ?? 1));
        }

        // Pattern 2: Plain number with thousand separators (50.000, 250,000)
        if (preg_match('/(\d{1,3}(?:\.\d{3})+)/', $text, $matches)) {
            return (int) str_replace('.', '', $matches[1]);
        }
        if (preg_match('/(?<![\d.,])(\d{1,3}(?:,\d{3})+)(?![\d.,])/', $text, $matches)) {
            return (int) str_replace(',', '', $matches[1]);
        }

        // Pattern 2b: Number with space-separated thousands (75 000, 1 500 000)
        // Batas digit wajib: "pintu 2 88000" = jumlah 2 + harga 88.000, bukan "2 880".
        if (preg_match('/(?<!\d)(\d{1,3}(?:\s+\d{3})+)(?!\d)/', $text, $matches)) {
            return (int) str_replace(' ', '', $matches[1]);
        }

        // Pattern 3: Plain number at end (50000, at least 3 digits)
        if (preg_match('/(\d{3,})$/', trim($text), $matches)) {
            return (int) $matches[1];
        }

        // Pattern 4: Number anywhere (fallback)
        if (preg_match('/(\d{4,})/', $text, $matches)) {
            return (int) $matches[1];
        }

        // Pattern 5: nominal kecil (< 1.000) hanya bila konteksnya jelas rupiah:
        //   "Rp 85", "85 rupiah", atau cashback ("cashback 85" = Rp 85).
        // Tanpa konteks, "makan 25" tetap bukan nominal.
        if (preg_match('/\brp\.?\s*(\d{1,3})(?![\d.,])/i', $text, $matches)
            || preg_match('/(?<![\d.,])(\d{1,3})\s*rupiah\b/i', $text, $matches)) {
            return (int) $matches[1];
        }
        if (preg_match('/\bcashback\b/i', $text)
            && preg_match('/(?<![\d.,])(\d{1,3})(?![\d.,])/', $text, $matches)) {
            return (int) $matches[1];
        }

        return null;
    }
}
