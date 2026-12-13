<?php

namespace Tests\Unit;

use App\Helpers\WhatsAppRegistrationHelper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class WhatsAppRegistrationNameTest extends TestCase
{
    public static function names(): array
    {
        return [
            'kasus produksi 12 Des' => ['Nama lengkap nanda mell fica', 'Mell Fica'],
            'nama saya' => ['nama saya Budi Santoso', 'Budi Santoso'],
            'namaku' => ['Namaku Sari', 'Sari'],
            'nama dengan titik dua' => ['Nama: Andi Wijaya', 'Andi Wijaya'],
            'nama lengkap saya adalah' => ['Nama lengkap saya adalah Rina Putri', 'Rina Putri'],
            'perkenalkan' => ['Perkenalkan, nama saya Dewi', 'Dewi'],
            'saya' => ['Saya Joko', 'Joko'],
            'aku ananda' => ['aku ananda Rizky', 'Rizky'],
            'nama biasa tetap' => ['Budi Santoso', 'Budi Santoso'],
            'Nanda tanpa awalan tetap nama' => ['Nanda Pratama', 'Nanda Pratama'],
            'nama diawali Nama- tetap' => ['Namara Lestari', 'Namara Lestari'],
            'nama diawali Saya- tetap' => ['Sayaka Hartono', 'Sayaka Hartono'],
            'awalan saja tidak dikosongkan' => ['Nama saya', 'Nama saya'],
            'kapitalisasi campuran dibiarkan' => ['nama saya McDonald Siregar', 'McDonald Siregar'],
            'huruf besar semua dirapikan' => ['SITI AMINAH', 'Siti Aminah'],
            'spasi ganda dan zero-width' => ["  nama  saya\u{200B} Eko   Prasetyo ", 'Eko Prasetyo'],
        ];
    }

    #[DataProvider('names')]
    public function test_extract_name(string $input, string $expected): void
    {
        $this->assertSame($expected, WhatsAppRegistrationHelper::extractName($input));
    }
}
