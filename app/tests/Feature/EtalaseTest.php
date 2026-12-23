<?php

namespace Tests\Feature;

use App\Support\Toko;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

// Etalase publik: pembeli tanpa login. Harga dari server, token menjaga halaman pesanan, kode voucher hanya tampil setelah lunas.
class EtalaseTest extends TestCase
{
    use RefreshDatabase;

    protected int $v;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-27 03:00:00');
        $tpl = DB::table('voucher_templates')->insertGetId(['name' => 'Free Balinese', 'type' => 'free_treatment', 'sell_price' => 200000, 'validity_mode' => 'days', 'validity_days' => 90, 'all_branches' => 1, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $this->outlet();
        $this->v = $this->jualOnline($tpl, 2);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_katalog_produk_dan_checkout_memakai_harga_server(): void
    {
        $this->get('/etalase')->assertOk()->assertInertia(fn (Assert $p) => $p->has('products', 1)->where('products.0.harga', 200000));
        $this->get("/etalase/produk/t{$this->v}?c=KE1")->assertInertia(fn (Assert $p) => $p->where('variants.0.masa', 'Berlaku 90 hari sejak dibayar'));
        $this->get("/etalase/checkout?c=KE1&i=t{$this->v}:2,9999:1")->assertInertia(fn (Assert $p) => $p->has('items', 1)->where('items.0.price', 200000)->where('items.0.qty', 2));
    }

    public function test_pesan_lalu_halaman_status_hanya_lewat_token_dan_kode_baru_tampil_setelah_lunas(): void
    {
        $r = $this->post('/etalase/pesan', ['name' => 'Budi', 'phone' => '081234567890', 'branch_id' => $this->outlet(), 'items' => [['template_id' => $this->v, 'qty' => 1]]]);
        $o = DB::table('shop_orders')->first();
        $r->assertRedirect("/etalase/pesanan/{$o->token}");

        $this->get("/etalase/pesanan/{$o->token}")->assertInertia(fn (Assert $p) => $p->where('o.status', 'unpaid')->where('o.payable_total', (int) $o->payable_total)->has('kode', 0)->missing('o.id'));
        $this->get('/etalase/pesanan/'.str_repeat('a', 40))->assertNotFound();

        Toko::lunas($o->id, ['via' => 'moota']);
        $this->get("/etalase/pesanan/{$o->token}")->assertInertia(fn (Assert $p) => $p->where('o.status', 'completed')->has('kode', 1));
    }

    public function test_stok_habis_ditolak_dan_keranjang_tertinggal_tersimpan_sekali_per_nomor(): void
    {
        $this->post('/etalase/pesan', ['name' => 'Budi', 'phone' => '081234567890', 'branch_id' => $this->outlet(), 'items' => [['template_id' => $this->v, 'qty' => 3]]])->assertSessionHasErrors('items');
        $this->assertSame(0, DB::table('shop_orders')->count());

        $item = ['name' => 'Free Balinese Massage 60 menit', 'qty' => 1, 'price' => 200000];
        $this->postJson('/etalase/keranjang', ['name' => 'Budi', 'phone' => '081234567890', 'branch_id' => $this->outlet(), 'items' => [$item]])->assertNoContent();
        $this->postJson('/etalase/keranjang', ['name' => 'Budi', 'phone' => '0812-3456-7890', 'branch_id' => $this->outlet(), 'items' => [[...$item, 'qty' => 2]]])->assertNoContent();
        $this->assertSame(1, DB::table('shop_carts')->count());
        $this->assertSame(400000, (int) DB::table('shop_carts')->value('total'));

        // checkout berhasil menghapus keranjang tertinggal nomor itu
        $this->post('/etalase/pesan', ['name' => 'Budi', 'phone' => '081234567890', 'branch_id' => $this->outlet(), 'items' => [['template_id' => $this->v, 'qty' => 1]]]);
        $this->assertSame(0, DB::table('shop_carts')->count());
    }

    // Pembeli memilih cabang dulu: satu cabang langsung dipakai, dua cabang menunggu pilihan, dan keranjang lintas cabang dipangkas
    public function test_katalog_per_cabang_dan_checkout_satu_cabang(): void
    {
        $this->get('/etalase')->assertInertia(fn (Assert $p) => $p->has('cabangs', 1)->where('cabang.code', 'KE1')->has('products', 1));

        $b = $this->outlet('KB');
        $vb = $this->jualOnline(DB::table('voucher_templates')->insertGetId(['name' => 'Khusus B', 'type' => 'nominal', 'value' => 100000, 'sell_price' => 90000, 'validity_mode' => 'days', 'validity_days' => 30, 'all_branches' => 0, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]));
        DB::table('voucher_template_branches')->insert(['template_id' => $vb, 'branch_id' => $b]);

        $this->get('/etalase')->assertInertia(fn (Assert $p) => $p->has('cabangs', 2)->where('cabang', null)->has('products', 0));
        $this->get('/etalase?c=KB')->assertInertia(fn (Assert $p) => $p->where('cabang.code', 'KB')->has('products', 2));
        $this->get('/etalase?c=KE1')->assertInertia(fn (Assert $p) => $p->has('products', 1)->where('products.0.name', 'Free Balinese'));
        $this->get("/etalase/produk/t{$vb}?c=KE1")->assertNotFound();
        $this->get("/etalase/checkout?c=KE1&i=t{$this->v}:1,t{$vb}:1")->assertInertia(fn (Assert $p) => $p->has('items', 1)->where('cabang.code', 'KE1')->where('dibuang', true));

        $this->post('/etalase/pesan', ['name' => 'Budi', 'phone' => '081234567890', 'branch_id' => $this->outlet(), 'items' => [['template_id' => $this->v, 'qty' => 1], ['template_id' => $vb, 'qty' => 1]]])->assertSessionHasErrors('items');
        $this->assertSame(0, DB::table('shop_orders')->count());
    }

    // Kolom cari di header: menyaring produk dari nama; karakter % dan _ dianggap huruf biasa
    public function test_katalog_bisa_dicari_dari_nama_produk(): void
    {
        $nama = DB::table('voucher_templates')->value('name');
        $this->get('/etalase?q='.urlencode(substr($nama, 0, 3)))->assertInertia(fn (Assert $p) => $p->has('products', 1)->where('q', substr($nama, 0, 3)));
        $this->get('/etalase?q=zzzz-tidak-ada')->assertInertia(fn (Assert $p) => $p->has('products', 0));
        $this->get('/etalase?q=%25')->assertInertia(fn (Assert $p) => $p->has('products', 0));
    }

    // Faktur PDF dan data voucher: hanya setelah lunas, hanya lewat token
    public function test_unduh_faktur_pdf_hanya_setelah_lunas(): void
    {
        $this->post('/etalase/pesan', ['name' => 'Budi', 'phone' => '081234567890', 'branch_id' => $this->outlet(), 'items' => [['template_id' => $this->v, 'qty' => 1]]]);
        $o = DB::table('shop_orders')->first();
        $this->get("/etalase/pesanan/{$o->token}/faktur")->assertNotFound();   // belum lunas

        Toko::lunas($o->id, ['via' => 'moota']);
        $r = $this->get("/etalase/pesanan/{$o->token}/faktur")->assertOk();
        $this->assertStringContainsString('application/pdf', $r->headers->get('Content-Type'));
        $this->assertStringContainsString('faktur-'.$o->order_no.'.pdf', $r->headers->get('Content-Disposition'));
        $this->get('/etalase/pesanan/'.str_repeat('a', 40).'/faktur')->assertNotFound();
    }

    public function test_pembeli_membatalkan_pesanan_belum_bayar_dan_stok_kembali(): void
    {
        $this->post('/etalase/pesan', ['name' => 'Budi', 'phone' => '081234567890', 'branch_id' => $this->outlet(), 'items' => [['template_id' => $this->v, 'qty' => 1]]]);
        $o = DB::table('shop_orders')->first();
        $this->assertSame(1, $this->sisaTpl($this->v));

        $this->post("/etalase/pesanan/{$o->token}/batal")->assertRedirect("/etalase/pesanan/{$o->token}");
        $this->assertSame('cancelled', DB::table('shop_orders')->where('id', $o->id)->value('status'));
        $this->assertSame(2, $this->sisaTpl($this->v));

        // pesanan yang sudah lunas tidak bisa dibatalkan pembeli
        $this->post('/etalase/pesan', ['name' => 'Ani', 'phone' => '081234567891', 'branch_id' => $this->outlet(), 'items' => [['template_id' => $this->v, 'qty' => 1]]]);
        $p = DB::table('shop_orders')->orderByDesc('id')->first();
        Toko::lunas($p->id, ['via' => 'moota']);
        $this->post("/etalase/pesanan/{$p->token}/batal");
        $this->assertSame('completed', DB::table('shop_orders')->where('id', $p->id)->value('status'));
    }

    public function test_halaman_statis_tampil_dan_kontak_memuat_cabang_aktif(): void
    {
        $this->outlet('KA');
        DB::table('branches')->where('code', 'KA')->update(['address' => 'Jl. Contoh 1', 'phone' => '031123']);
        foreach (['tentang-kami', 'syarat-ketentuan', 'kebijakan-privasi', 'kontak'] as $h) {
            $this->get("/etalase/$h")->assertOk()->assertInertia(fn (Assert $p) => $p->component('Etalase/Halaman')->where('halaman', $h)->where('jamBayar', 2));
        }
        $this->get('/etalase/kontak')->assertInertia(fn (Assert $p) => $p->where('cabangs.0.address', 'Jl. Contoh 1'));
        $this->get('/etalase/halaman-lain')->assertNotFound();
    }

    // Hubungi CS: nomor WA per cabang, atau nomor pusat selama belum ada cabang yang mengisi nomor
    public function test_kontak_cs_per_cabang_dan_form_booking(): void
    {
        \App\Support\Setting::put('toko', [...Toko::atur(), 'wa_cs' => '081100000000']);
        $this->get('/etalase/booking')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Etalase/Booking')->has('cs', 1)->where('cs.0.wa', '6281100000000')->where('cabangs.0.wa', '6281100000000')->where('hariIni', '2026-11-27'));
        DB::table('branches')->where('id', $this->outlet())->update(['phone' => '0812-0000-1111', 'opening_hours' => '10.00 - 21.00']);
        $this->outlet('KB');
        $this->get('/etalase/booking')->assertInertia(fn (Assert $p) => $p->has('cs', 1)->where('cs.0.wa', '6281200001111')->has('cabangs', 2)->where('cabangs.1.wa', '6281200001111')->where('cabangs.0.wa', '6281100000000'));
    }
}
