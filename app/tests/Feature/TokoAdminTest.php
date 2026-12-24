<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\Toko;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

// Menu Toko Online (Admin): akses, produk dengan varian, kupon, pesanan, lunas manual dan pengaturan.
class TokoAdminTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;
    protected int $tpl;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-27 03:00:00');
        $this->admin = User::factory()->create(['role' => 'admin']);
        $this->tpl = DB::table('voucher_templates')->insertGetId(['name' => 'Free Balinese', 'type' => 'free_treatment', 'sell_price' => 200000, 'validity_mode' => 'days', 'validity_days' => 90, 'all_branches' => 1, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    protected function simpanProduk(array $o = [])
    {
        return $this->actingAs($this->admin)->post('/toko/produk', array_merge([
            'name' => 'Magic Card', 'is_active' => true, 'branch_id' => $this->outlet(),
            'variants' => [['price' => 100000, 'stock' => 3, 'is_active' => true]],
        ], $o));
    }

    public function test_owner_ditolak_cs_hanya_pesanan_produk_belum_selesai_admin_semuanya(): void
    {
        $cab = $this->outlet();
        $this->actingAs(User::factory()->create(['role' => 'owner']))->get('/toko/pesanan')->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => 'cs', 'branch_id' => $cab]));
        foreach (['/toko/pesanan', '/toko/produk', '/toko/belum-selesai'] as $u) {
            $this->get($u)->assertOk();
        }
        foreach (['/toko/kupon', '/toko/pengaturan'] as $u) {
            $this->get($u)->assertForbidden();   // kupon dan rekening toko hanya Admin
        }
        $this->post('/toko/pengaturan', ['expire_hours' => 5, 'bank' => 'BCA', 'account_no' => '1', 'account_name' => 'X'])->assertForbidden();

        $this->actingAs($this->admin)->get('/toko/pesanan')->assertOk();
        foreach (['/toko/produk', '/toko/kupon', '/toko/belum-selesai', '/toko/pengaturan'] as $u) {
            $this->get($u)->assertOk();
        }
    }

    // CS hanya melihat dan mengelola cabangnya; cabang lain 404, produk CS selalu masuk cabangnya sendiri
    public function test_cs_hanya_menyentuh_cabangnya_sendiri(): void
    {
        $a = $this->outlet('KA');
        $b = $this->outlet('KB');
        $csA = User::factory()->create(['role' => 'cs', 'branch_id' => $a]);
        $this->actingAs($this->admin)->post('/toko/produk', ['branch_id' => $b, 'name' => 'Produk B', 'variants' => [['price' => 100000, 'is_active' => true]]])->assertRedirect('/toko/produk');
        $pb = DB::table('shop_products')->first();
        $this->assertSame($b, (int) $pb->branch_id);
        $o = Toko::pesan(['name' => 'Budi', 'phone' => '081234567890', 'branch_id' => $b, 'items' => [['template_id' => $this->jualOnline($this->tpl), 'qty' => 1]]]);
        $this->assertSame($b, (int) $o->branch_id);

        $this->actingAs($csA);
        $this->get('/toko/pesanan')->assertInertia(fn (Assert $p) => $p->where('orders.total', 0)->where('cabang', $a)->where('branches', []));
        $this->get("/toko/pesanan/{$o->id}")->assertNotFound();
        $this->post("/toko/pesanan/{$o->id}/lunas", ['note' => 'coba'])->assertNotFound();
        $this->post("/toko/pesanan/{$o->id}/batal")->assertNotFound();
        $this->get("/toko/produk/{$pb->id}")->assertNotFound();
        $this->post("/toko/produk/{$pb->id}", ['name' => 'Dibajak', 'variants' => [['price' => 1]]])->assertNotFound();
        $this->get('/toko/produk')->assertInertia(fn (Assert $p) => $p->where('products.total', 0));

        // produk baru CS masuk cabangnya, walau browser mengirim cabang lain
        $this->post('/toko/produk', ['branch_id' => $b, 'name' => 'Produk A', 'variants' => [['price' => 100000, 'is_active' => true]]])->assertRedirect('/toko/produk');
        $this->assertSame($a, (int) DB::table('shop_products')->where('name', 'Produk A')->value('branch_id'));
    }

    // CS boleh Lunas manual untuk pesanan cabangnya, dan hanya dengan mutasi bernominal sama; faktur jatuh ke cabang pesanan
    public function test_admin_pilih_cabang_sekali_berlaku_di_semua_tab_toko(): void
    {
        $a = $this->outlet('KA');
        $this->actingAs($this->admin)->get("/toko/pesanan?cabang=$a")->assertInertia(fn (Assert $p) => $p->where('cabang', $a));
        $this->get('/toko/produk')->assertInertia(fn (Assert $p) => $p->where('cabang', $a));
        $this->get('/toko/belum-selesai')->assertInertia(fn (Assert $p) => $p->where('cabang', $a));
        // 0 = kembali ke semua cabang, juga diingat
        $this->get('/toko/produk?cabang=0')->assertInertia(fn (Assert $p) => $p->where('cabang', null));
        $this->get('/toko/pesanan')->assertInertia(fn (Assert $p) => $p->where('cabang', null));
    }

    public function test_cs_lunas_manual_boleh_nominal_beda_dengan_alasan_dan_selisih_diaudit(): void
    {
        $a = $this->outlet('KA');
        $csA = User::factory()->create(['role' => 'cs', 'branch_id' => $a]);
        $o = Toko::pesan(['name' => 'Budi', 'phone' => '081234567890', 'branch_id' => $a, 'items' => [['template_id' => $this->jualOnline($this->tpl), 'qty' => 1]]]);
        $mut = fn (string $id, int $jml) => DB::table('moota_mutations')->insertGetId(['bank_id' => 'B', 'moota_id' => $id, 'amount' => $jml, 'mutated_at' => now(), 'business_date' => '2026-11-27', 'raw_payload' => '{}', 'status' => 'unmatched', 'created_at' => now(), 'updated_at' => now()]);
        $salah = $mut('S', $o->payable_total + 500);
        $pas = $mut('P', (int) $o->payable_total);

        // CS melihat semua mutasi bebas, yang nominalnya pas di atas; tombol WA follow-up berisi rincian + total + rekening
        $this->actingAs($csA)->get("/toko/pesanan/{$o->id}")->assertInertia(fn (Assert $p) => $p->has('mutasiBebas', 2)->where('mutasiBebas.0.id', $pas)
            ->where('waPembeli', fn ($u) => str_contains(rawurldecode($u), '1x Free Balinese') && str_contains(rawurldecode($u), 'Total bayar: Rp'.number_format($o->payable_total, 0, ',', '.')) && str_contains(rawurldecode($u), 'Mohon transfer')));
        // nominal beda: alasan pendek ditolak, alasan jelas diterima dan selisihnya masuk audit
        $this->post("/toko/pesanan/{$o->id}/lunas", ['note' => 'lebih', 'mutation_id' => $salah])->assertSessionHasErrors('note');
        $this->post("/toko/pesanan/{$o->id}/lunas", ['note' => 'Pembeli konfirmasi WA, transfer dibulatkan', 'mutation_id' => $salah])->assertSessionHasNoErrors();
        $this->assertSame(500, json_decode(DB::table('audit_logs')->where('action', 'toko.lunas_manual')->value('new_values'), true)['selisih']);
        $this->assertSame('completed', DB::table('shop_orders')->where('id', $o->id)->value('status'));
        $this->assertSame($a, (int) DB::table('sales')->where('id', DB::table('shop_orders')->where('id', $o->id)->value('sale_id'))->value('branch_id'));
    }

    public function test_satu_pesanan_satu_cabang(): void
    {
        $this->simpanProduk(['branch_id' => $this->outlet('KA')]);
        $this->simpanProduk(['name' => 'Lain', 'branch_id' => $this->outlet('KB')]);
        [$x, $y] = array_map('intval', DB::table('shop_variants')->orderBy('id')->pluck('id')->all());
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        Toko::pesan(['name' => 'Budi', 'phone' => '081234567890', 'items' => [['variant_id' => $x, 'qty' => 1], ['variant_id' => $y, 'qty' => 1]]]);
    }

    // Produk di Member App hanya Magic Card; voucher dijual online lewat menu Voucher
    public function test_produk_magic_card_tersimpan_dan_diubah_tanpa_menambah_varian(): void
    {
        $this->simpanProduk(['variants' => [['price' => '']]])->assertSessionHasErrors('variants.0.price');
        $this->simpanProduk()->assertRedirect('/toko/produk');
        $p = DB::table('shop_products')->first();
        $v = DB::table('shop_variants')->first();
        $this->assertSame(['membership', null, 100000], [$v->kind, $v->voucher_template_id, (int) $v->price]);
        $this->post("/toko/produk/{$p->id}", ['name' => 'Magic Card', 'variants' => [['id' => $v->id, 'price' => 120000, 'is_active' => true]]])->assertSessionHasNoErrors();
        $this->assertSame([[$v->id, 120000]], DB::table('shop_variants')->get()->map(fn ($x) => [$x->id, (int) $x->price])->all());
    }

    public function test_kupon_kode_unik_dan_persen_maksimal_100(): void
    {
        $this->actingAs($this->admin)->post('/toko/kupon', ['code' => 'hemat', 'type' => 'percent', 'value' => 10])->assertSessionHasNoErrors();
        $this->assertSame('HEMAT', DB::table('shop_coupons')->value('code'));
        $this->post('/toko/kupon', ['code' => 'HEMAT', 'type' => 'nominal', 'value' => 5000])->assertSessionHasErrors('code');
        $this->post('/toko/kupon', ['code' => 'GILA', 'type' => 'percent', 'value' => 150])->assertSessionHasErrors('value');
    }

    public function test_lunas_manual_lewat_http_dan_detail_pesanan(): void
    {
        $o = Toko::pesan(['name' => 'Budi', 'phone' => '081234567890', 'branch_id' => $this->outlet(), 'items' => [['template_id' => $this->jualOnline($this->tpl), 'qty' => 1]]]);
        $this->actingAs($this->admin)->post("/toko/pesanan/{$o->id}/lunas", ['note' => ''])->assertSessionHasErrors('note');
        $this->post("/toko/pesanan/{$o->id}/lunas", ['note' => 'BCA 27 Nov 10.05'])->assertSessionHasErrors('paid_at');   // waktu transfer wajib bila tidak memilih mutasi
        $lunas = fn (string $wib) => $this->post("/toko/pesanan/{$o->id}/lunas", ['note' => 'BCA 27 Nov 10.05', 'paid_at' => $wib]);
        Carbon::setTestNow('2026-11-27 09:00:00');   // 16.00 WIB, staf baru mengecek
        $lunas('2026-11-27T09:59')->assertSessionHasErrors('paid_at');   // sebelum pesanan dibuat (10.00 WIB)
        $lunas('2026-11-27T16:01')->assertSessionHasErrors('paid_at');   // masa depan
        $lunas('2026-11-27T10:05')->assertSessionHasNoErrors();
        $this->assertSame('2026-11-27 03:05:00', DB::table('sales')->value('sold_at'));   // waktu penjualan = waktu transfer, disimpan UTC
        $this->get("/toko/pesanan/{$o->id}")->assertInertia(fn (Assert $p) => $p->where('o.status', 'completed')->has('kode', 1));
        $this->get('/toko/pesanan?status=completed')->assertInertia(fn (Assert $p) => $p->where('orders.total', 1));
    }

    public function test_pengaturan_tersimpan_dan_dipakai_batas_bayar(): void
    {
        $this->actingAs($this->admin)->post('/toko/pengaturan', ['expire_hours' => 5, 'wa_admin' => '0812 1111 2222', 'rekening' => [
            ['id' => $a = $this->outlet(), 'bank' => 'BCA', 'account_no' => '123', 'account_name' => 'PT Kimaya'], ['id' => $b = $this->outlet('KB'), 'bank' => '', 'account_no' => '', 'account_name' => '']]])->assertSessionHasNoErrors();
        $this->assertSame(5, Toko::atur()['expire_hours']);
        $this->assertSame(['bank' => 'BCA', 'account_no' => '123', 'account_name' => 'PT Kimaya'], Toko::rekening($a));
        $this->assertNull(Toko::rekening($b));   // kosong = belum menerima pesanan online
        $this->post('/toko/pengaturan', ['expire_hours' => 5, 'wa_admin' => 'x', 'rekening' => [['id' => $a, 'bank' => 'BCA', 'account_no' => '', 'account_name' => '']]])->assertSessionHasErrors(['wa_admin', 'rekening.0.account_no', 'rekening.0.account_name']);
        $this->get('/home/member/masuk')->assertInertia(fn (Assert $p) => $p->where('waAdmin', '6281211112222'));
    }

    // Penjaga: tiap menu utama di sidebar Admin harus membuka halaman sungguhan, bukan placeholder 'Segera'
    // (dulu /toko tertimpa rute placeholder karena lupa masuk daftar pengecualian di routes/web.php).
    public function test_menu_sidebar_admin_bukan_halaman_segera(): void
    {
        $this->actingAs($this->admin);
        foreach (config('permissions.menus') as $key => $menu) {
            if (! in_array('admin', $menu['roles'], true)) {
                continue;
            }
            $r = $this->get($menu['path']);
            if ($r->isRedirect()) {
                $r = $this->get($r->headers->get('Location'));
            }
            $r->assertOk();
            $this->assertNotSame('Segera', $r->viewData('page')['component'], "menu $key masih placeholder");
        }
    }
}
