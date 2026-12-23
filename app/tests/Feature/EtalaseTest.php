<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\Toko;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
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
        $this->get('/home')->assertOk()->assertInertia(fn (Assert $p) => $p->has('products', 1)->where('products.0.harga', 200000));
        $this->get("/home/produk/t{$this->v}?c=KE1")->assertInertia(fn (Assert $p) => $p->where('variants.0.masa', 'Berlaku 90 hari sejak dibayar'));
        $this->get("/home/checkout?c=KE1&i=t{$this->v}:2,9999:1")->assertInertia(fn (Assert $p) => $p->has('items', 1)->where('items.0.price', 200000)->where('items.0.qty', 2));
    }

    public function test_pesan_lalu_halaman_status_hanya_lewat_token_dan_kode_baru_tampil_setelah_lunas(): void
    {
        $r = $this->post('/home/pesan', ['name' => 'Budi', 'phone' => '081234567890', 'branch_id' => $this->outlet(), 'items' => [['template_id' => $this->v, 'qty' => 1]]]);
        $o = DB::table('shop_orders')->first();
        $r->assertRedirect("/home/pesanan/{$o->token}");

        $this->get("/home/pesanan/{$o->token}")->assertInertia(fn (Assert $p) => $p->where('o.status', 'unpaid')->where('o.payable_total', (int) $o->payable_total)->has('kode', 0)->where('o.cabang', DB::table('branches')->where('id', $o->branch_id)->value('name'))->missing('o.id'));
        $this->get('/home/pesanan/'.str_repeat('a', 40))->assertNotFound();

        Toko::lunas($o->id, ['via' => 'moota']);
        $this->get("/home/pesanan/{$o->token}")->assertInertia(fn (Assert $p) => $p->where('o.status', 'completed')->has('kode', 1));
    }

    public function test_stok_habis_ditolak_dan_keranjang_tertinggal_tersimpan_sekali_per_nomor(): void
    {
        $this->post('/home/pesan', ['name' => 'Budi', 'phone' => '081234567890', 'branch_id' => $this->outlet(), 'items' => [['template_id' => $this->v, 'qty' => 3]]])->assertSessionHasErrors('items');
        $this->assertSame(0, DB::table('shop_orders')->count());

        $item = ['name' => 'Free Balinese Massage 60 menit', 'qty' => 1, 'price' => 200000];
        $this->postJson('/home/keranjang', ['name' => 'Budi', 'phone' => '081234567890', 'branch_id' => $this->outlet(), 'items' => [$item]])->assertNoContent();
        $this->postJson('/home/keranjang', ['name' => 'Budi', 'phone' => '0812-3456-7890', 'branch_id' => $this->outlet(), 'items' => [[...$item, 'qty' => 2]]])->assertNoContent();
        $this->assertSame(1, DB::table('shop_carts')->count());
        $this->assertSame(400000, (int) DB::table('shop_carts')->value('total'));

        // checkout berhasil menghapus keranjang tertinggal nomor itu
        $this->post('/home/pesan', ['name' => 'Budi', 'phone' => '081234567890', 'branch_id' => $this->outlet(), 'items' => [['template_id' => $this->v, 'qty' => 1]]]);
        $this->assertSame(0, DB::table('shop_carts')->count());
    }

    // Pembeli memilih cabang dulu: satu cabang langsung dipakai, dua cabang menunggu pilihan, dan keranjang lintas cabang dipangkas
    public function test_katalog_per_cabang_dan_checkout_satu_cabang(): void
    {
        $this->get('/home')->assertInertia(fn (Assert $p) => $p->has('cabangs', 1)->where('cabang.code', 'KE1')->has('products', 1)->has('booking.hariIni'));
        $this->get('/home/katalog?c=KE1')->assertInertia(fn (Assert $p) => $p->component('Etalase/SemuaVoucher')->where('cabang.code', 'KE1')->has('products', 1));
        $this->flushSession();   // ?c= diingat di sesi; langkah berikutnya menguji pengunjung yang belum memilih

        $b = $this->outlet('KB');
        $vb = $this->jualOnline(DB::table('voucher_templates')->insertGetId(['name' => 'Khusus B', 'type' => 'nominal', 'value' => 100000, 'sell_price' => 90000, 'validity_mode' => 'days', 'validity_days' => 30, 'all_branches' => 0, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]));
        DB::table('voucher_template_branches')->insert(['template_id' => $vb, 'branch_id' => $b]);

        $this->get('/home')->assertInertia(fn (Assert $p) => $p->has('cabangs', 2)->where('cabang', null)->has('products', 0));
        $this->get('/home?c=KB')->assertInertia(fn (Assert $p) => $p->where('cabang.code', 'KB')->has('products', 2));
        $this->get('/home?c=KE1')->assertInertia(fn (Assert $p) => $p->has('products', 1)->where('products.0.name', 'Free Balinese'));
        $this->get('/home')->assertInertia(fn (Assert $p) => $p->where('cabang.code', 'KE1'));   // cabang terakhir diingat
        $this->flushSession();
        $m = DB::table('customers')->insertGetId(['name' => 'Sari', 'phone' => '6281200000001', 'branch_id' => $b, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('member_accounts')->insert(['customer_id' => $m, 'email' => 'sari@mail.com', 'created_at' => now(), 'updated_at' => now()]);
        $this->withSession(['member_customer_id' => $m])->get('/home')->assertInertia(fn (Assert $p) => $p->where('cabang.code', 'KB'));   // belum pernah memilih: cabang member
        $this->get('/home/member/katalog?c=KE1')->assertInertia(fn (Assert $p) => $p->component('Etalase/Member/Katalog')->where('cabang.code', 'KE1')->has('products', 1)->has('c'));
        $this->flushSession();
        $this->get('/etalase/checkout?c=KB')->assertStatus(301)->assertRedirect('/home/checkout?c=KB');   // alamat lama
        $this->get("/home/produk/t{$vb}?c=KE1")->assertNotFound();
        $this->get("/home/checkout?c=KE1&i=t{$this->v}:1,t{$vb}:1")->assertInertia(fn (Assert $p) => $p->has('items', 1)->where('cabang.code', 'KE1')->where('dibuang', true));

        $this->post('/home/pesan', ['name' => 'Budi', 'phone' => '081234567890', 'branch_id' => $this->outlet(), 'items' => [['template_id' => $this->v, 'qty' => 1], ['template_id' => $vb, 'qty' => 1]]])->assertSessionHasErrors('items');
        $this->assertSame(0, DB::table('shop_orders')->count());
    }

    // Faktur PDF dan data voucher: hanya setelah lunas, hanya lewat token
    public function test_bukti_transfer_diunggah_pembeli_dan_hanya_staf_yang_bisa_membuka(): void
    {
        Storage::fake('local');
        $this->post('/home/pesan', ['name' => 'Budi', 'phone' => '081234567890', 'branch_id' => $this->outlet(), 'items' => [['template_id' => $this->v, 'qty' => 1]]]);
        $o = DB::table('shop_orders')->first();

        $this->post("/home/pesanan/{$o->token}/bukti", ['bukti' => UploadedFile::fake()->create('virus.exe', 10)])->assertSessionHasErrors('bukti');
        $this->post("/home/pesanan/{$o->token}/bukti", ['bukti' => UploadedFile::fake()->image('transfer.jpg')])->assertSessionHasNoErrors();
        $lama = DB::table('shop_orders')->value('payment_proof');
        Storage::disk('local')->assertExists($lama);
        $this->post("/home/pesanan/{$o->token}/bukti", ['bukti' => UploadedFile::fake()->image('ulang.png')]);
        Storage::disk('local')->assertMissing($lama);
        $this->assertSame('unpaid', DB::table('shop_orders')->value('status'));   // bukti tidak membuat pesanan lunas sendiri

        $this->get("/toko/pesanan/{$o->id}/bukti")->assertRedirect();   // tamu diarahkan ke login staf
        $this->actingAs(User::factory()->create(['role' => 'admin', 'is_active' => 1]))->get("/toko/pesanan/{$o->id}/bukti")->assertOk();
    }

    public function test_unduh_faktur_pdf_hanya_setelah_lunas(): void
    {
        $this->post('/home/pesan', ['name' => 'Budi', 'phone' => '081234567890', 'branch_id' => $this->outlet(), 'items' => [['template_id' => $this->v, 'qty' => 1]]]);
        $o = DB::table('shop_orders')->first();
        $this->get("/home/pesanan/{$o->token}/faktur")->assertNotFound();   // belum lunas

        Toko::lunas($o->id, ['via' => 'moota']);
        $r = $this->get("/home/pesanan/{$o->token}/faktur")->assertOk();
        $this->assertStringContainsString('application/pdf', $r->headers->get('Content-Type'));
        $this->assertStringContainsString('faktur-'.$o->order_no.'.pdf', $r->headers->get('Content-Disposition'));
        $this->get('/home/pesanan/'.str_repeat('a', 40).'/faktur')->assertNotFound();
    }

    public function test_pembeli_membatalkan_pesanan_belum_bayar_dan_stok_kembali(): void
    {
        $this->post('/home/pesan', ['name' => 'Budi', 'phone' => '081234567890', 'branch_id' => $this->outlet(), 'items' => [['template_id' => $this->v, 'qty' => 1]]]);
        $o = DB::table('shop_orders')->first();
        $this->assertSame(1, $this->sisaTpl($this->v));

        $this->post("/home/pesanan/{$o->token}/batal")->assertRedirect("/home/pesanan/{$o->token}");
        $this->assertSame('cancelled', DB::table('shop_orders')->where('id', $o->id)->value('status'));
        $this->assertSame(2, $this->sisaTpl($this->v));

        // pesanan yang sudah lunas tidak bisa dibatalkan pembeli
        $this->post('/home/pesan', ['name' => 'Ani', 'phone' => '081234567891', 'branch_id' => $this->outlet(), 'items' => [['template_id' => $this->v, 'qty' => 1]]]);
        $p = DB::table('shop_orders')->orderByDesc('id')->first();
        Toko::lunas($p->id, ['via' => 'moota']);
        $this->post("/home/pesanan/{$p->token}/batal");
        $this->assertSame('completed', DB::table('shop_orders')->where('id', $p->id)->value('status'));
    }

    public function test_halaman_statis_tampil_dan_kontak_memuat_cabang_aktif(): void
    {
        $this->outlet('KA');
        DB::table('branches')->where('code', 'KA')->update(['address' => 'Jl. Contoh 1', 'phone' => '031123']);
        foreach (['tentang-kami', 'syarat-ketentuan', 'kebijakan-privasi', 'kontak'] as $h) {
            $this->get("/home/$h")->assertOk()->assertInertia(fn (Assert $p) => $p->component('Etalase/Halaman')->where('halaman', $h)->where('jamBayar', 2));
        }
        $this->get('/home/kontak')->assertInertia(fn (Assert $p) => $p->where('cabangs.0.address', 'Jl. Contoh 1'));
        $this->get('/home/halaman-lain')->assertNotFound();
    }

    // Hubungi CS: nomor WA per cabang, atau nomor pusat selama belum ada cabang yang mengisi nomor
    public function test_kontak_cs_per_cabang_dan_form_booking(): void
    {
        \App\Support\Setting::put('toko', [...Toko::atur(), 'wa_cs' => '081100000000']);
        $this->get('/home/booking')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Etalase/Booking')->has('cs', 1)->where('cs.0.wa', '6281100000000')->where('cabangs.0.wa', '6281100000000')->where('hariIni', '2026-11-27'));
        DB::table('branches')->where('id', $this->outlet())->update(['phone' => '0812-0000-1111', 'opening_hours' => '10.00 - 21.00']);
        $this->outlet('KB');
        $this->get('/home/booking')->assertInertia(fn (Assert $p) => $p->has('cs', 1)->where('cs.0.wa', '6281200001111')->has('cabangs', 2)->where('cabangs.1.wa', '6281200001111')->where('cabangs.0.wa', '6281100000000'));
    }
}
