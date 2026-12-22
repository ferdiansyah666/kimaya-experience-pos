<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\Circle;
use App\Support\Setting;
use App\Support\Toko;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

// Kimaya Circle di sisi Admin (menu Member App): keanggotaan, pencairan, pengaturan, pembatalan komisi per pesanan, dan nilai Circle di template voucher.
class CircleAdminTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private int $v;
    private int $tpl;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-22 03:00:00');
        $this->admin = User::factory()->create(['role' => 'admin', 'is_active' => 1]);
        $this->tpl = DB::table('voucher_templates')->insertGetId(['name' => 'Free Balinese', 'type' => 'free_treatment', 'sell_price' => 200000, 'validity_mode' => 'days', 'validity_days' => 90, 'all_branches' => 1, 'is_active' => 1, 'affiliate_enabled' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $p = DB::table('shop_products')->insertGetId(['branch_id' => $this->outlet(), 'name' => 'Free Balinese', 'created_at' => now(), 'updated_at' => now()]);
        $this->v = DB::table('shop_variants')->insertGetId(['product_id' => $p, 'kind' => 'voucher', 'voucher_template_id' => $this->tpl, 'duration_min' => 60, 'price' => 200000, 'stock' => 50, 'created_at' => now(), 'updated_at' => now()]);
        Setting::put('circle', array_merge(Circle::atur(), ['commission_type' => 'percent', 'commission_value' => 10, 'hold_days' => 3, 'min_payout' => 100000]));
        $this->actingAs($this->admin);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function cust(string $nama, string $hp): int
    {
        return DB::table('customers')->insertGetId(['name' => $nama, 'phone' => $hp, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function pesananLunas(object $a, string $hp = '081299990000', int $qty = 1): int
    {
        $o = Toko::pesan(['name' => 'Budi', 'phone' => $hp, 'items' => [['variant_id' => $this->v, 'qty' => $qty]]]);
        DB::table('shop_orders')->where('id', $o->id)->update(['affiliate_id' => $a->id]);
        Toko::lunas($o->id, ['via' => 'moota', 'reference' => 'MT-'.$o->id]);

        return $o->id;
    }

    public function test_hanya_admin_yang_membuka_circle_dan_pencairan(): void
    {
        $cs = User::factory()->create(['role' => 'cs', 'branch_id' => $this->outlet()]);
        $this->actingAs($cs);
        foreach (['/toko/circle', '/toko/pencairan'] as $u) {
            $this->get($u)->assertForbidden();
        }
        $this->post('/toko/circle/pengaturan', [])->assertForbidden();
        $this->post('/toko/circle/1/setujui')->assertForbidden();
        $this->post('/toko/pencairan/1/setujui')->assertForbidden();
        $this->post('/toko/pesanan/1/batal-komisi', ['note' => 'tes'])->assertForbidden();

        $this->actingAs($this->admin);
        foreach (['/toko/circle', '/toko/pencairan'] as $u) {
            $this->get($u)->assertOk();
        }
    }

    public function test_daftar_anggota_urut_menunggu_dulu_dengan_filter_dan_hitungan(): void
    {
        $a = Circle::tambah($this->cust('Aktif Satu', '6281100000001'), $this->admin->id);
        Circle::ajukan($this->cust('Pelamar Dua', '6281100000002'));
        $this->pesananLunas($a);

        $this->get('/toko/circle')->assertInertia(fn (Assert $p) => $p->component('Toko/Circle')
            ->where('anggota.rows.0.name', 'Pelamar Dua')->where('anggota.rows.0.status', 'diajukan')->where('anggota.rows.1.code', $a->code)
            ->where('anggota.rows.1.pesanan', 1)->where('anggota.rows.1.komisi', 20000)->where('anggota.rows.1.saldo', 20000)
            ->where('counts.all', 2)->where('counts.diajukan', 1)->where('counts.aktif', 1));
        $this->get('/toko/circle?status=aktif')->assertInertia(fn (Assert $p) => $p->has('anggota.rows', 1));
        $this->get('/toko/circle?q=Pelamar')->assertInertia(fn (Assert $p) => $p->has('anggota.rows', 1)->where('anggota.rows.0.name', 'Pelamar Dua'));
        $this->get("/toko/circle?q={$a->code}")->assertInertia(fn (Assert $p) => $p->has('anggota.rows', 1));
    }

    public function test_setujui_tolak_tangguhkan_pulihkan_dan_status_yang_salah(): void
    {
        $c1 = Circle::ajukan($this->cust('Satu', '6281100000001'));
        $c2 = Circle::ajukan($this->cust('Dua', '6281100000002'));

        $this->post("/toko/circle/{$c1->id}/setujui")->assertSessionHasNoErrors();
        $a = DB::table('affiliates')->find($c1->id);
        $this->assertSame('aktif', $a->status);
        $this->assertNotNull($a->code);
        $this->post("/toko/circle/{$c1->id}/setujui")->assertSessionHasErrors('affiliate');   // sudah diputuskan

        $this->post("/toko/circle/{$c2->id}/tolak", ['catatan' => 'Data belum lengkap'])->assertSessionHasNoErrors();
        $this->assertSame(['ditolak', 'Data belum lengkap'], [DB::table('affiliates')->find($c2->id)->status, DB::table('affiliates')->find($c2->id)->decision_note]);

        $this->post("/toko/circle/{$c1->id}/tangguhkan", ['catatan' => 'Curiga'])->assertSessionHasNoErrors();
        $this->assertSame('ditangguhkan', DB::table('affiliates')->find($c1->id)->status);
        $this->post("/toko/circle/{$c1->id}/tangguhkan")->assertSessionHasErrors('affiliate');   // hanya aktif yang bisa ditangguhkan
        $this->post("/toko/circle/{$c1->id}/pulihkan")->assertSessionHasNoErrors();
        $this->assertSame('aktif', DB::table('affiliates')->find($c1->id)->status);
        $this->assertSame($a->code, DB::table('affiliates')->find($c1->id)->code);   // kode tidak berubah

        $this->post("/toko/circle/{$c1->id}/ngawur")->assertNotFound();
        $this->post('/toko/circle/999/setujui')->assertSessionHasErrors('affiliate');
        $this->assertSame(4, DB::table('audit_logs')->where('action', 'like', 'circle.%')->count());   // setujui, tolak, tangguhkan, pulihkan
    }

    public function test_koreksi_saldo_wajib_alasan_dan_tercatat(): void
    {
        $a = Circle::tambah($this->cust('Satu', '6281100000001'), $this->admin->id);
        $this->post("/toko/circle/{$a->id}/koreksi", ['amount' => 0, 'note' => 'tes'])->assertSessionHasErrors('amount');
        $this->post("/toko/circle/{$a->id}/koreksi", ['amount' => 5000, 'note' => 'ab'])->assertSessionHasErrors('note');
        $this->post("/toko/circle/{$a->id}/koreksi", ['amount' => -20000, 'note' => 'Menutup salah catat'])->assertSessionHasNoErrors();
        $this->assertSame(-20000, Circle::saldo($a->id)['total']);
        $this->post("/toko/circle/{$a->id}/koreksi", ['amount' => 20000, 'note' => 'Dikembalikan'])->assertSessionHasNoErrors();
        $this->assertSame(0, Circle::saldo($a->id)['total']);
    }

    public function test_pengaturan_circle_disimpan_dan_divalidasi(): void
    {
        $ok = ['commission_type' => 'nominal', 'commission_value' => 15000, 'discount_type' => 'percent', 'discount_value' => 5, 'hold_days' => 7, 'min_payout' => 50000, 'ref_days' => 30];
        $this->post('/toko/circle/pengaturan', $ok)->assertSessionHasNoErrors();
        $this->assertSame($ok, array_intersect_key(Circle::atur(), $ok));
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'circle.pengaturan')->count());

        $this->post('/toko/circle/pengaturan', [...$ok, 'discount_value' => 150])->assertSessionHasErrors('discount_value');   // persen maks 100
        $this->post('/toko/circle/pengaturan', [...$ok, 'commission_type' => 'percent', 'commission_value' => 101])->assertSessionHasErrors('commission_value');
        $this->post('/toko/circle/pengaturan', [...$ok, 'min_payout' => 0])->assertSessionHasErrors('min_payout');
        $this->post('/toko/circle/pengaturan', [...$ok, 'ref_days' => 0])->assertSessionHasErrors('ref_days');
        $this->assertSame(5, Circle::atur()['discount_value']);   // yang gagal tidak mengubah apa pun
    }

    public function test_alur_pencairan_disetujui_lalu_selesai_dan_ditolak_mengembalikan_saldo(): void
    {
        $a = Circle::tambah($this->cust('Satu', '6281100000001'), $this->admin->id);
        $this->pesananLunas($a, '081299990000', 6);   // 6 x 20.000 = 120.000
        Carbon::setTestNow('2026-12-26 03:00:00');
        $p1 = Circle::ajukanPencairan($a->id, ['bank_name' => 'BCA', 'account_number' => '1234567890', 'account_name' => 'Satu']);

        $this->get('/toko/pencairan')->assertInertia(fn (Assert $p) => $p->component('Toko/Pencairan')->where('payouts.rows.0.amount', 120000)
            ->where('payouts.rows.0.account_number', '1234567890')->where('payouts.rows.0.status', 'diajukan')->where('counts.diajukan', 1));

        $this->post("/toko/pencairan/{$p1->id}/selesai")->assertSessionHasErrors('payout');   // belum disetujui
        $this->post("/toko/pencairan/{$p1->id}/setujui")->assertSessionHasNoErrors();
        $this->post("/toko/pencairan/{$p1->id}/selesai", ['catatan' => 'BCA 26 Des'])->assertSessionHasNoErrors();
        $row = DB::table('affiliate_payouts')->find($p1->id);
        $this->assertSame(['selesai', 'BCA 26 Des'], [$row->status, $row->reference]);
        $this->assertSame(0, Circle::saldo($a->id)['tersedia']);

        // pencairan kedua ditolak: wajib alasan, saldo kembali
        $this->pesananLunas($a, '081299990001', 6);
        Carbon::setTestNow('2026-12-30 03:00:00');
        $p2 = Circle::ajukanPencairan($a->id, ['bank_name' => 'BCA', 'account_number' => '1234567890', 'account_name' => 'Satu']);
        $this->post("/toko/pencairan/{$p2->id}/tolak")->assertSessionHasErrors('note');
        $this->post("/toko/pencairan/{$p2->id}/tolak", ['catatan' => 'Nama rekening beda'])->assertSessionHasNoErrors();
        $this->assertSame(120000, Circle::saldo($a->id)['tersedia']);
        $this->get('/toko/pencairan?status=ditolak')->assertInertia(fn (Assert $p) => $p->has('payouts.rows', 1)->where('payouts.rows.0.decision_note', 'Nama rekening beda'));
        $this->post("/toko/pencairan/{$p2->id}/setujui")->assertSessionHasErrors('payout');   // sudah ditolak
    }

    public function test_detail_pesanan_menampilkan_circle_tanda_beli_sendiri_dan_komisi_bisa_dibatalkan(): void
    {
        $a = Circle::tambah($this->cust('Pemilik Kode', '6281200000001'), $this->admin->id);
        $oSendiri = $this->pesananLunas($a, '081200000001');   // HP pembeli = HP pemilik kode
        $oBiasa = $this->pesananLunas($a, '081299990000');

        $this->get("/toko/pesanan/$oSendiri")->assertInertia(fn (Assert $p) => $p->where('circle.code', $a->code)->where('circle.sendiri', true)->where('circle.komisi', 20000));
        $this->get("/toko/pesanan/$oBiasa")->assertInertia(fn (Assert $p) => $p->where('circle.sendiri', false));

        $this->post("/toko/pesanan/$oSendiri/batal-komisi", ['note' => 'ab'])->assertSessionHasErrors('note');
        $this->post("/toko/pesanan/$oSendiri/batal-komisi", ['note' => 'Beli sendiri'])->assertSessionHasNoErrors();
        $this->assertSame(20000, Circle::saldo($a->id)['total']);   // hanya komisi pesanan biasa yang tersisa
        $this->get("/toko/pesanan/$oSendiri")->assertInertia(fn (Assert $p) => $p->where('circle.komisi', 0));
        $this->post("/toko/pesanan/$oSendiri/batal-komisi", ['note' => 'Beli sendiri'])->assertSessionHasErrors('order');   // sudah dibatalkan

        $biasa = Toko::pesan(['name' => 'X', 'phone' => '081277770000', 'items' => [['variant_id' => $this->v, 'qty' => 1]]]);
        $this->get("/toko/pesanan/{$biasa->id}")->assertInertia(fn (Assert $p) => $p->where('circle', null));   // tanpa kode Circle
    }

    public function test_pencarian_pesanan_dengan_nama_tidak_mencocokkan_semua_nomor_hp(): void
    {
        $budi = Toko::pesan(['name' => 'Budi Santoso', 'phone' => '081211110000', 'items' => [['variant_id' => $this->v, 'qty' => 1]]]);
        Toko::pesan(['name' => 'Sari Dewi', 'phone' => '081222220000', 'items' => [['variant_id' => $this->v, 'qty' => 1]]]);

        $this->get('/toko/pesanan?q=Budi')->assertInertia(fn (Assert $p) => $p->has('orders.rows', 1)->where('orders.rows.0.id', $budi->id));
        $this->get('/toko/pesanan?q=62812-2222')->assertInertia(fn (Assert $p) => $p->has('orders.rows', 1)->where('orders.rows.0.buyer_name', 'Sari Dewi'));   // dengan angka, HP tetap dicari
        $this->get('/toko/pesanan?q='.$budi->order_no)->assertInertia(fn (Assert $p) => $p->has('orders.rows', 1));
    }

    public function test_template_voucher_menyimpan_nilai_circle_dan_menolak_pasangan_tak_lengkap(): void
    {
        $body = ['name' => 'Voucher 250', 'type' => 'nominal', 'value' => 250000, 'sell_price' => 250000, 'validity_mode' => 'days', 'validity_days' => 90, 'branch_scope' => 'all', 'service_scope' => 'all', 'is_active' => true];
        $baca = fn () => DB::table('voucher_templates')->where('name', 'Voucher 250')->first();

        // ikut dengan nilai sendiri
        $this->post('/voucher/template', [...$body, 'affiliate_enabled' => true, 'affiliate_discount_type' => 'percent', 'affiliate_discount_value' => 10, 'affiliate_commission_type' => 'nominal', 'affiliate_commission_value' => 20000])->assertSessionDoesntHaveErrors();
        $t = $baca();
        $this->assertSame([1, 'percent', 10, 'nominal', 20000], [(int) $t->affiliate_enabled, $t->affiliate_discount_type, (int) $t->affiliate_discount_value, $t->affiliate_commission_type, (int) $t->affiliate_commission_value]);
        $this->get("/voucher/template/{$t->id}")->assertInertia(fn (Assert $p) => $p->where('template.affiliate_enabled', true)->where('template.affiliate_discount_type', 'percent')->where('circleBawaan.commission_value', 10));

        // ikut tanpa nilai sendiri = NULL (pakai bawaan)
        $this->put("/voucher/template/{$t->id}", [...$body, 'affiliate_enabled' => true])->assertSessionDoesntHaveErrors();
        $t = $baca();
        $this->assertSame([1, null, null, null, null], [(int) $t->affiliate_enabled, $t->affiliate_discount_type, $t->affiliate_discount_value, $t->affiliate_commission_type, $t->affiliate_commission_value]);

        // jenis tanpa nilai (atau sebaliknya) dan persen di atas 100 ditolak
        $this->put("/voucher/template/{$t->id}", [...$body, 'affiliate_enabled' => true, 'affiliate_discount_type' => 'percent'])->assertSessionHasErrors('affiliate_discount_value');
        $this->put("/voucher/template/{$t->id}", [...$body, 'affiliate_enabled' => true, 'affiliate_commission_value' => 5000])->assertSessionHasErrors('affiliate_commission_value');
        $this->put("/voucher/template/{$t->id}", [...$body, 'affiliate_enabled' => true, 'affiliate_discount_type' => 'percent', 'affiliate_discount_value' => 150])->assertSessionHasErrors('affiliate_discount_value');

        // tidak dijual = tidak bisa ikut Circle, nilai sendiri ikut dikosongkan
        $this->put("/voucher/template/{$t->id}", [...$body, 'sell_price' => null, 'affiliate_enabled' => true, 'affiliate_discount_type' => 'percent', 'affiliate_discount_value' => 5])->assertSessionDoesntHaveErrors();
        $t = $baca();
        $this->assertSame([0, null, null], [(int) $t->affiliate_enabled, $t->affiliate_discount_type, $t->affiliate_discount_value]);
    }
}
