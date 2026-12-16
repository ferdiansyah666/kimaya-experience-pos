<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class WaTest extends TestCase
{
    use RefreshDatabase;

    private function as(string $role, string $name = 'Siska'): void
    {
        $this->actingAs(User::factory()->create(['role' => $role, 'name' => $name]));
    }

    private function payload(array $o = []): array
    {
        return array_merge([
            'konfirmasi' => 'Halo {nama}, reservasi di {cabang} pada {tanggal} {jam}, {layanan} dengan {terapis}.',
            'pengingat' => 'Halo {nama}, besok {tanggal} {jam} di {cabang}: {layanan} dengan {terapis}.',
            'voucher' => 'Halo {nama}, kode {kode} berlaku sampai {berlaku} di {cabang}.',
            'ulang_tahun' => 'Halo {nama}, selamat ulang tahun dari {cabang}. Klaim {treatment} sebelum {berlaku}.',
        ], $o);
    }

    public function test_teks_bawaan_tampil_empat_template_dengan_placeholder_masing_masing(): void
    {
        $this->as('admin');
        $this->get('/pengaturan/wa')->assertInertia(fn (Assert $p) => $p
            ->has('templates', 4)->where('templates.0.key', 'konfirmasi')->where('templates.2.vars', ['nama', 'kode', 'berlaku', 'cabang'])
            ->where('templates.3.key', 'ulang_tahun')->where('templates.3.text', fn ($t) => str_contains($t, '{treatment}') && str_contains($t, '{berlaku}'))
            ->where('updated.at', null)->where('sample.nama', 'Rina Wijaya')
            ->where('templates.0.text', fn ($t) => str_contains($t, '{nama}') && ! str_contains($t, "\r")));
    }

    public function test_simpan_mengubah_teks_dan_mencatat_siapa_dan_kapan(): void
    {
        $this->as('admin', 'Siska');
        $this->put('/pengaturan/wa', $this->payload(['voucher' => 'Kode Anda {kode}, berlaku {berlaku}.']))->assertSessionHasNoErrors();

        $wa = Setting::get('wa');
        $this->assertSame('Kode Anda {kode}, berlaku {berlaku}.', $wa['voucher']);
        $this->assertSame('Siska', $wa['updated_by']);
        $this->assertNotNull($wa['updated_at']);
        $this->get('/pengaturan/wa')->assertInertia(fn (Assert $p) => $p->where('updated.by', 'Siska')->where('templates.2.text', 'Kode Anda {kode}, berlaku {berlaku}.'));
    }

    public function test_placeholder_salah_ketik_atau_milik_template_lain_ditolak(): void
    {
        $this->as('admin');
        $this->put('/pengaturan/wa', $this->payload(['konfirmasi' => 'Halo {Nama}, sampai jumpa di {cabang}.']))->assertSessionHasErrors('konfirmasi');
        // {kode} hanya milik template voucher
        $this->put('/pengaturan/wa', $this->payload(['pengingat' => 'Halo {nama}, kode {kode} untuk besok.']))->assertSessionHasErrors('pengingat');
        $this->assertNull(Setting::get('wa')['updated_at']);
    }

    public function test_kosong_atau_terlalu_pendek_atau_terlalu_panjang_ditolak(): void
    {
        $this->as('admin');
        $this->put('/pengaturan/wa', $this->payload(['konfirmasi' => '']))->assertSessionHasErrors('konfirmasi');
        $this->put('/pengaturan/wa', $this->payload(['pengingat' => 'Halo']))->assertSessionHasErrors('pengingat');
        $this->put('/pengaturan/wa', $this->payload(['voucher' => str_repeat('a', 1001)]))->assertSessionHasErrors('voucher');
    }

    public function test_owner_dan_cs_tidak_punya_akses(): void
    {
        $this->as('owner');
        $this->get('/pengaturan/wa')->assertForbidden();
        $this->put('/pengaturan/wa', $this->payload())->assertForbidden();
        $this->as('cs');
        $this->get('/pengaturan/wa')->assertForbidden();
        $this->put('/pengaturan/wa', $this->payload())->assertForbidden();
    }
}
