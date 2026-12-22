<?php

namespace Tests\Unit;

use App\Support\Phone;
use PHPUnit\Framework\TestCase;

// Nomor HP disimpan E.164 tanpa "+". Indonesia boleh ditulis lokal; negara lain wajib "+kode".
class PhoneTest extends TestCase
{
    public function test_nomor_indonesia_dari_berbagai_penulisan(): void
    {
        foreach (['0812-6655-3301', '812 6655 3301', '+62 812 6655 3301', '+62 0812 6655 3301', '6281266553301'] as $in) {
            $this->assertSame('6281266553301', Phone::normalize($in), $in);
        }
    }

    public function test_nomor_luar_negeri_dengan_plus_dibiarkan_dan_dicek_per_negara(): void
    {
        $this->assertSame('6591234567', Phone::normalize('+65 9123 4567'));       // Singapura
        $this->assertSame('819012345678', Phone::normalize('+81 90 1234 5678'));  // Jepang, kode 81 tidak ditebak jadi 62
        $this->assertSame('14155552671', Phone::normalize('+1 415 555 2671'));    // AS
        $this->assertNull(Phone::normalize('+65 9123 45'));                       // terlalu pendek untuk Singapura
        $this->assertNull(Phone::normalize('+81 90 1234 5678 9012'));             // terlalu panjang untuk Jepang
    }

    public function test_bukan_nomor_ditolak(): void
    {
        foreach ([null, '', 'abc', '0812', '+62812', str_repeat('9', 16)] as $in) {
            $this->assertNull(Phone::normalize($in), (string) $in);
        }
    }

    public function test_kata_kunci_pencarian(): void
    {
        $this->assertSame('628126', Phone::cari('0812 6'));
        $this->assertSame('6591', Phone::cari('+65 91'));
        $this->assertSame('', Phone::cari('Budi'));   // tanpa angka: kolom HP dilewati
    }
}
