<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\Toko;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

// Saklar TOKO_AKTIF: mati = jual-beli, webhook Moota, dan menu Toko Online hilang; area member tetap jalan.
class TokoAktifTest extends TestCase
{
    use RefreshDatabase;

    public function test_toko_dimatikan_etalase_webhook_menu_admin_dan_cabang_online(): void
    {
        config(['app.toko_aktif' => false]);

        $this->get('/home')->assertNotFound();
        $this->get('/home/checkout')->assertNotFound();
        $this->post('/moota/webhook', [])->assertNotFound();

        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $this->get('/toko/pesanan')->assertNotFound();
        $this->get('/')->assertInertia(fn ($p) => $p->where('menu', fn ($m) => ! collect($m)->contains('key', 'toko')));

        Toko::siapkan();   // tidak membuat cabang Online lagi
        $this->assertSame(0, DB::table('branches')->where('kind', 'online')->count());
        $this->get('/home/member/masuk')->assertOk();   // area member tidak ikut mati
    }

    public function test_toko_aktif_bawaan_menu_dan_cabang_online_tersedia(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $this->get('/')->assertInertia(fn ($p) => $p->where('menu', fn ($m) => collect($m)->contains('key', 'toko')));

        Toko::siapkan();
        $this->assertSame(1, DB::table('branches')->where('kind', 'online')->count());
    }
}
