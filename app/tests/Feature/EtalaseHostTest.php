<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

// ETALASE_HOST diisi: domain order = etalase di akar, domain lain = staf. Rute didaftarkan saat aplikasi boot,
// jadi nilainya dipasang sebelum aplikasi dibuat (setUp), bukan lewat config() di tengah tes.
class EtalaseHostTest extends TestCase
{
    use RefreshDatabase;

    private const ORDER = 'http://order.kimaya.test';

    private const POS = 'http://pos.kimaya.test';

    protected function setUp(): void
    {
        putenv('ETALASE_HOST=order.kimaya.test');
        $_ENV['ETALASE_HOST'] = $_SERVER['ETALASE_HOST'] = 'order.kimaya.test';
        parent::setUp();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        putenv('ETALASE_HOST');
        unset($_ENV['ETALASE_HOST'], $_SERVER['ETALASE_HOST']);
    }

    public function test_domain_order_menampilkan_katalog_di_akar_dengan_alamat_bersih(): void
    {
        $this->get(self::ORDER.'/')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Etalase/Katalog')->where('etalaseBase', ''));
        $this->get(self::ORDER.'/checkout')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Etalase/Checkout'));
    }

    public function test_domain_order_menutup_semua_halaman_staf(): void
    {
        foreach (['/masuk', '/toko/pesanan', '/kasir', '/analitik', '/produk/1', '/customer'] as $path) {
            $this->assertSame(404, $this->get(self::ORDER.$path)->status(), $path);
        }
        $this->post(self::ORDER.'/masuk', [])->assertNotFound();
    }

    public function test_domain_staf_tidak_melayani_etalase_tapi_halaman_staf_normal(): void
    {
        $this->get(self::POS.'/masuk')->assertOk();
        $this->get(self::POS.'/')->assertRedirect('/masuk');            // Beranda staf (butuh login), bukan katalog
        $this->get(self::POS.'/checkout')->assertNotFound();             // tidak ada di domain staf
        $this->get(self::POS.'/produk/1')->assertRedirect('/masuk');     // /produk/{id} milik staf
    }

    public function test_tautan_lama_etalase_dialihkan_ke_domain_order(): void
    {
        $this->get(self::POS.'/etalase/produk/5')->assertStatus(301)->assertRedirect('http://order.kimaya.test/produk/5');
        $this->get(self::ORDER.'/etalase?c=SBY')->assertStatus(301)->assertRedirect('http://order.kimaya.test/?c=SBY');
        $this->get(self::POS.'/home/produk/5')->assertStatus(301)->assertRedirect('http://order.kimaya.test/produk/5');
        $this->get(self::ORDER.'/etalase')->assertStatus(301)->assertRedirect('http://order.kimaya.test/');
    }

    public function test_webhook_moota_tetap_terjangkau_dari_domain_mana_pun(): void
    {
        foreach ([self::ORDER, self::POS] as $host) {
            $this->assertNotSame(404, $this->postJson($host.'/moota/webhook', [])->status());
        }
    }
}
