<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\Penjualan;
use App\Support\Voucher;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

// Modul Voucher: template, penerbitan, penjualan di kasir, pemakaian sebagai metode bayar, void, Cek Voucher.
// Cabang A: service 5%, pajak 10%, eksklusif. Layanan 60 menit Rp200.000 (Balinese), 90 menit Rp300.000, Body Scrub Rp150.000.
class VoucherTest extends TestCase
{
    use RefreshDatabase;

    protected int $a;
    protected int $b;
    protected int $aya;
    protected int $balinese;
    protected int $v60;
    protected int $v90;
    protected int $scrub;
    protected int $vScrub;
    protected int $produk;
    protected int $cust;
    protected int $member;
    protected User $cs;
    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-26 03:00:00');   // 10.00 WIB
        $this->a = DB::table('branches')->insertGetId(['code' => 'AAA', 'name' => 'Kimaya A', 'tax_enabled' => true, 'tax_percent' => 10, 'service_enabled' => true, 'service_percent' => 5, 'created_at' => now(), 'updated_at' => now()]);
        $this->b = DB::table('branches')->insertGetId(['code' => 'BBB', 'name' => 'Kimaya B', 'created_at' => now(), 'updated_at' => now()]);
        $this->aya = DB::table('therapists')->insertGetId(['branch_id' => $this->a, 'name' => 'Aya', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        foreach (range(1, 7) as $w) {
            DB::table('therapist_schedules')->insert(['therapist_id' => $this->aya, 'weekday' => $w, 'start_time' => '00:00', 'end_time' => '23:59']);
        }
        $cat = DB::table('service_categories')->insertGetId(['name' => 'Massage', 'created_at' => now(), 'updated_at' => now()]);
        $this->balinese = DB::table('services')->insertGetId(['branch_id' => $this->a, 'category_id' => $cat, 'name' => 'Balinese Massage', 'created_at' => now(), 'updated_at' => now()]);
        $this->v60 = DB::table('service_variants')->insertGetId(['service_id' => $this->balinese, 'name' => 'Balinese 60', 'duration_min' => 60, 'base_price' => 200000, 'created_at' => now(), 'updated_at' => now()]);
        $this->v90 = DB::table('service_variants')->insertGetId(['service_id' => $this->balinese, 'name' => 'Balinese 90', 'duration_min' => 90, 'base_price' => 300000, 'created_at' => now(), 'updated_at' => now()]);
        $this->scrub = DB::table('services')->insertGetId(['branch_id' => $this->a, 'category_id' => $cat, 'name' => 'Body Scrub', 'created_at' => now(), 'updated_at' => now()]);
        $this->vScrub = DB::table('service_variants')->insertGetId(['service_id' => $this->scrub, 'name' => 'Scrub 60', 'duration_min' => 60, 'base_price' => 150000, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('member_benefit_services')->insert(['service_id' => $this->balinese, 'variant_id' => null]);
        $this->produk = DB::table('products')->insertGetId(['sku' => 'P-1', 'name' => 'Body Lotion', 'unit' => 'pcs', 'price' => 50000, 'is_sellable' => true, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('product_stocks')->insert(['product_id' => $this->produk, 'branch_id' => $this->a, 'qty' => 10]);

        $this->cust = DB::table('customers')->insertGetId(['name' => 'Sari Test', 'phone' => '6281234567890', 'birth_date' => '1990-01-01', 'created_at' => now(), 'updated_at' => now()]);
        $this->member = DB::table('customers')->insertGetId(['name' => 'Mira Member', 'phone' => '6281200000001', 'birth_date' => '1990-01-01', 'member_id' => 'MC-AAA-00001', 'member_since' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $this->cs = User::factory()->create(['role' => 'cs', 'branch_id' => $this->a]);
        $this->admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($this->cs);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ---------- bantuan

    public function test_detail_voucher_menampilkan_pemilik_dan_pemakaiannya(): void
    {
        $tpl = $this->tpl();
        $kode = $this->kode($tpl);
        $this->actingAs($this->admin)->get("/voucher/template/$tpl/detail")->assertInertia(fn (Assert $p) => $p->component('Voucher/Detail')
            ->where('voucher.id', $tpl)->where('ringkas.kode', 1)->where('codes.rows.0.code', $kode)->where('pakai.total', 0));
        $this->get("/voucher/template/$tpl/detail?q=tidak-ada")->assertInertia(fn (Assert $p) => $p->where('codes.total', 0));
    }

    public function test_form_voucher_hanya_menawarkan_layanan_yang_punya_varian_aktif(): void
    {
        $jumlah = fn () => $this->actingAs($this->admin)->get('/voucher/template/baru')->viewData('page')['props']['layanan'];
        $id = fn () => collect($jumlah())->flatMap(fn ($c) => collect($c['kategori'])->flatMap(fn ($k) => collect($k['services'])->pluck('id')))->all();
        $sid = $this->balinese;   // id layanan
        $this->assertContains($sid, $id());
        DB::table('service_variants')->where('service_id', $sid)->update(['is_active' => 0]);
        $this->assertNotContains($sid, $id());
    }

    protected function tpl(array $o = [], array $layanan = [], array $cabang = []): int
    {
        $id = DB::table('voucher_templates')->insertGetId(array_merge(['name' => 'T'.uniqid(), 'type' => 'nominal', 'value' => 200000, 'sell_price' => 200000, 'validity_mode' => 'days', 'validity_days' => 90,
            'all_branches' => ! $cabang, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()], $o));
        foreach ($layanan as [$s, $v]) {
            DB::table('voucher_template_services')->insert(['template_id' => $id, 'service_id' => $s, 'variant_id' => $v]);
        }
        foreach ($cabang as $c) {
            DB::table('voucher_template_branches')->insert(['template_id' => $id, 'branch_id' => $c]);
        }

        return $id;
    }

    protected function kode(int $tpl): string
    {
        return Voucher::terbit($tpl, 1, ['source' => 'free', 'user_id' => $this->admin->id, 'reason' => 'tes'])[0];
    }

    // ---------- E-Gift Compliment

    public function test_e_gift_compliment_dibuat_admin_tidak_dijual_dan_diberi_cs_dari_halaman_customer(): void
    {
        // Admin membuat compliment saldo berentang: harga jual diabaikan; tampil di tab Voucher kasir sebagai Gratis
        $this->actingAs($this->admin);
        $this->post('/voucher/template', ['name' => 'Compliment Saldo', 'type' => 'gift', 'is_compliment' => true, 'min_amount' => 50000, 'max_amount' => 200000, 'sell_price' => 99000,
            'validity_mode' => 'days', 'validity_days' => 30, 'branch_scope' => 'all', 'service_scope' => 'all', 'is_active' => true])->assertSessionHasNoErrors();
        $saldo = DB::table('voucher_templates')->where('name', 'Compliment Saldo')->first();
        $this->assertSame([1, null, 50000, 200000], [(int) $saldo->is_compliment, $saldo->sell_price, (int) $saldo->min_amount, (int) $saldo->max_amount]);
        $this->post('/voucher/template', ['name' => 'Compliment Nominal', 'type' => 'nominal', 'value' => 50000, 'is_compliment' => true,
            'validity_mode' => 'days', 'validity_days' => 30, 'branch_scope' => 'all', 'service_scope' => 'all', 'is_active' => true])->assertSessionHasErrors('type');   // hanya saldo / treatment
        $h = Voucher::hariIni();
        $this->assertSame(1, DB::table('voucher_templates')->whereRaw(Voucher::SYARAT_JUAL, [$h, $h, $h, $this->a])->where('id', $saldo->id)->count());
        $hanyaB = $this->tpl(['name' => 'Compliment B', 'type' => 'free_treatment', 'value' => null, 'sell_price' => null, 'is_compliment' => true], [[$this->balinese, null]], [$this->b]);

        // CS cabang A: hanya compliment yang berlaku di cabangnya, alasan wajib, nominal dalam rentang
        $this->actingAs($this->cs);
        $this->get("/customer/{$this->cust}")->assertInertia(fn (Assert $p) => $p->has('compliment', 1)->where('compliment.0.id', (int) $saldo->id));
        $beri = fn (array $o) => $this->post("/customer/{$this->cust}/compliment", ['template_id' => $saldo->id, 'amount' => 100000, 'reason' => 'Kompensasi antre', ...$o]);
        $beri(['reason' => ''])->assertSessionHasErrors('reason');
        $beri(['amount' => 300000])->assertSessionHasErrors('amount');
        $beri(['template_id' => $hanyaB])->assertSessionHasErrors('template_id');
        $beri([])->assertSessionHasNoErrors()->assertSessionHas('compliment');

        $c = DB::table('voucher_codes')->where('template_id', $saldo->id)->first();
        $this->assertSame([$this->cust, 100000, 'free', 'Kompensasi antre', $this->cs->id], [(int) $c->customer_id, (int) $c->balance, $c->source, $c->reason, (int) $c->issued_by]);
        $this->assertTrue(json_decode($c->terms, true)['compliment']);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'voucher.compliment')->count());
        $this->assertTrue($this->getJson("/kasir/customer/{$this->cust}")->json('vouchers.0.compliment'));

        // dipakai di kasir seperti Gift biasa
        $this->assertSame(100000, $this->hitung(['customer_id' => $this->cust, 'items' => [$this->layanan()], 'payments' => [$this->vc($c->code)]])['vouchers'][0]['amount']);

        // Admin: filter daftar kode; Owner tidak boleh memberi compliment
        $this->actingAs($this->admin);
        $this->get('/voucher/kode?asal=compliment')->assertInertia(fn (Assert $p) => $p->where('codes.total', 1)->where('codes.rows.0.compliment', true));
        $this->get("/voucher/template/{$saldo->id}/penerima")->assertInertia(fn (Assert $p) => $p->component('Voucher/Penerima')->where('codes.total', 1)->where('codes.rows.0.customer_id', $this->cust));
        $this->post('/voucher/terbitkan', ['template_id' => $saldo->id, 'qty' => 1, 'amount' => 100000, 'reason' => 'Coba'])->assertSessionHasErrors('template_id');   // compliment tidak lewat Terbitkan gratis
        $this->get('/voucher/kode')->assertInertia(fn (Assert $p) => $p->where('aktif', fn ($a) => collect($a)->doesntContain('id', $saldo->id)));
        $this->get("/voucher/template/{$this->tpl()}/penerima")->assertNotFound();   // hanya template compliment
        $this->actingAs(User::factory()->create(['role' => 'owner']));
        $this->post("/customer/{$this->cust}/compliment", ['template_id' => $saldo->id, 'amount' => 100000, 'reason' => 'Coba'])->assertForbidden();
    }

    // Voucher milik customer: dibeli atas namanya atau dikirim ke nomornya; Kasir hanya yang aktif, profil semua kecuali batal
    public function test_voucher_milik_customer_di_kasir_dan_profil(): void
    {
        $tpl = $this->tpl(['name' => 'Voucher 200K']);
        $o = ['source' => 'sold', 'user_id' => $this->admin->id];
        $beli = Voucher::terbit($tpl, 1, $o + ['customer_id' => $this->cust])[0];
        $kirim = Voucher::terbit($tpl, 1, $o + ['recipient_phone' => '6281234567890'])[0];
        $pakai = Voucher::terbit($tpl, 1, $o + ['customer_id' => $this->cust])[0];
        $batal = Voucher::terbit($tpl, 1, $o + ['customer_id' => $this->cust])[0];
        Voucher::terbit($tpl, 1, $o + ['customer_id' => $this->member]);   // milik orang lain
        DB::table('voucher_codes')->where('code', $pakai)->update(['status' => 'used']);
        DB::table('voucher_codes')->where('code', $batal)->update(['status' => 'cancelled']);

        $aktif = array_column($this->getJson("/kasir/customer/{$this->cust}")->assertOk()->json('vouchers'), 'code');
        $this->assertEqualsCanonicalizing([$beli, $kirim], $aktif);

        $this->actingAs($this->admin);
        $this->get("/customer/{$this->cust}")->assertInertia(fn (Assert $p) => $p->has('c.vouchers', 3)
            ->where('c.vouchers.2.code', $pakai)->where('c.vouchers.2.status', 'used')->where('c.vouchers.0.status', 'active'));
    }

    public function test_admin_memperpanjang_voucher_kedaluwarsa_dari_profil_customer(): void
    {
        $tpl = $this->tpl(['name' => 'Voucher 200K']);
        $kode = Voucher::terbit($tpl, 1, ['source' => 'sold', 'user_id' => $this->admin->id, 'customer_id' => $this->cust])[0];
        $id = DB::table('voucher_codes')->where('code', $kode)->value('id');
        DB::table('voucher_codes')->where('id', $id)->update(['expires_on' => '2026-11-20']);   // lewat 6 hari
        $url = "/voucher/kode/$id/perpanjang";

        $this->put($url, ['expires_on' => '2026-12-31', 'reason' => 'permintaan customer'])->assertForbidden();   // CS tidak boleh
        $this->actingAs($this->admin);
        $this->get("/customer/{$this->cust}")->assertInertia(fn (Assert $p) => $p->where('c.vouchers.0.status', 'expired')->where('c.vouchers.0.id', $id));
        $this->put($url, ['expires_on' => '2026-11-25', 'reason' => 'permintaan customer'])->assertSessionHasErrors(['expires_on' => 'Tanggal berlaku baru minimal hari ini.']);
        $this->put($url, ['expires_on' => '2026-12-31', 'reason' => ''])->assertSessionHasErrors('reason');

        $this->put($url, ['expires_on' => '2026-12-31', 'reason' => 'permintaan customer'])->assertSessionDoesntHaveErrors();
        $this->get("/customer/{$this->cust}")->assertInertia(fn (Assert $p) => $p->where('c.vouchers.0.status', 'active')->where('c.vouchers.0.expires_on', '2026-12-31'));
        $this->assertTrue(DB::table('audit_logs')->where('action', 'voucher.perpanjang')->where('record_id', $id)->exists());

        DB::table('voucher_codes')->where('id', $id)->update(['status' => 'used']);   // terpakai habis tidak bisa
        $this->put($url, ['expires_on' => '2027-01-31', 'reason' => 'permintaan customer'])->assertSessionHasErrors('expires_on');
    }

    protected function metode(string $type): int
    {
        return (int) DB::table('payment_methods')->where('type', $type)->value('id');
    }

    protected function layanan(int $variant = null): array
    {
        return ['type' => 'service', 'variant_id' => $variant ?? $this->v60, 'therapist_id' => $this->aya, 'qty' => 1];
    }

    protected function vc(string $kode): array
    {
        return ['method_id' => $this->metode('voucher'), 'code' => $kode];
    }

    protected function hitung(array $body): array
    {
        return $this->postJson('/kasir/hitung', $body)->assertOk()->json();
    }

    protected function bayar(array $body)
    {
        return $this->post('/kasir/bayar', $body)->assertRedirect()->assertSessionDoesntHaveErrors();
    }

    public function test_voucher_paket_bisa_dipakai_sekaligus_atau_satu_per_satu(): void
    {
        $form = ['name' => 'Paket BF', 'type' => 'free_treatment', 'sell_price' => 375000, 'per_treatment' => true, 'validity_mode' => 'days', 'validity_days' => 30,
            'branch_scope' => 'all', 'service_scope' => 'some', 'services' => [['service_id' => $this->balinese, 'variants' => [$this->v60]]], 'is_active' => true];
        $this->actingAs($this->admin);
        $this->post('/voucher/template', $form)->assertSessionHasErrors('per_treatment');   // baru 1 treatment
        $form['services'][] = ['service_id' => $this->scrub, 'variants' => [$this->vScrub]];
        $this->post('/voucher/template', $form)->assertSessionHasNoErrors();
        $kode = $this->kode((int) DB::table('voucher_templates')->where('name', 'Paket BF')->value('id'));
        $this->actingAs($this->cs);

        $bayar = [['method_id' => DB::table('payment_methods')->where('type', 'voucher')->value('id'), 'code' => $kode]];
        $baris = fn (int $v, int $qty = 1) => ['type' => 'service', 'variant_id' => $v, 'therapist_id' => $this->aya, 'qty' => $qty];
        $hitung = fn (array $items) => $this->postJson('/kasir/hitung', ['customer_id' => $this->cust, 'items' => $items, 'payments' => $bayar])->assertOk()->json();

        $r = $hitung([$baris($this->v60, 2), $baris($this->vScrub)]);   // Balinese kedua tetap dibayar
        $this->assertSame([350000, [0, 1]], [$r['vouchers'][0]['amount'], $r['vouchers'][0]['units']]);
        $sisa = fn (string $k) => (array) DB::selectOne('SELECT uses_left, status FROM voucher_codes WHERE code = ?', [$k]);
        $this->assertSame(['uses_left' => 2, 'status' => 'active'], $sisa($kode));

        // dicicil: Balinese dulu, voucher masih aktif untuk Body Scrub saja
        $this->pakaiVoucher($kode);
        $this->assertSame(['uses_left' => 1, 'status' => 'active'], $sisa($kode));
        $satu = (int) DB::table('sales')->max('id');
        $r = $hitung([$baris($this->v60)]);
        $this->assertStringContainsString('Sisa voucher: Body Scrub.', $r['vouchers'][0]['error']);
        $r = $hitung([$baris($this->v60), $baris($this->vScrub)]);
        $this->assertSame([150000, [1]], [$r['vouchers'][0]['amount'], $r['vouchers'][0]['units']]);

        // void mengembalikan treatment yang diambil faktur itu
        DB::transaction(function () use ($satu) {
            DB::update("UPDATE sales SET status = 'void' WHERE id = ?", [$satu]);
            Voucher::balikkan($satu, $this->admin->id, 'X');
        });
        $this->assertSame(['uses_left' => 2, 'status' => 'active'], $sisa($kode));

        Carbon::setTestNow('2026-11-26 07:00:00');   // terapis sudah kosong lagi
        // dua sekaligus: langsung habis, void mengembalikan dua-duanya
        $isi = ['customer_id' => $this->cust, 'items' => [$baris($this->v60), $baris($this->vScrub)], 'payments' => $bayar];
        $h = $this->postJson('/kasir/hitung', $isi)->json();
        $this->assertSame(350000, $h['vouchers'][0]['amount']);
        $this->assertStringContainsString('voucher habis', $h['vouchers'][0]['paket']);
        $isi['payments'][] = ['method_id' => $this->metode('cash'), 'amount' => $h['grand_total'] - 350000];
        $this->bayar($isi);
        $this->assertSame(['uses_left' => 0, 'status' => 'used'], $sisa($kode));
        $dua = (int) DB::table('sales')->max('id');
        $this->assertGreaterThan(0, DB::table('sale_items')->where('sale_id', $dua)->min('net_amount'));   // dasar komisi terapis tetap penuh
        DB::update("UPDATE sales SET status = 'void' WHERE id = ?", [$dua]);
        Voucher::balikkan($dua, $this->admin->id, 'X');
        $this->assertSame(['uses_left' => 2, 'status' => 'active'], $sisa($kode));
    }

    public function test_voucher_paket_beberapa_kali_dan_maks_sebulan_sekali_dihitung_per_treatment(): void
    {
        $this->actingAs($this->admin)->post('/voucher/template', ['name' => 'Paket 2x', 'type' => 'free_treatment', 'sell_price' => 700000, 'per_treatment' => true, 'max_uses' => 2, 'once_per_month' => true,
            'validity_mode' => 'days', 'validity_days' => 90, 'branch_scope' => 'all', 'service_scope' => 'some', 'is_active' => true,
            'services' => [['service_id' => $this->balinese, 'variants' => [$this->v60]], ['service_id' => $this->scrub, 'variants' => [$this->vScrub]]]])->assertSessionHasNoErrors();
        $kode = $this->kode((int) DB::table('voucher_templates')->where('name', 'Paket 2x')->value('id'));
        $this->assertSame(4, (int) DB::table('voucher_codes')->where('code', $kode)->value('uses_left'));
        $this->actingAs($this->cs);
        $this->pakaiVoucher($kode);

        $cek = fn (int $v) => $this->hitung(['customer_id' => $this->cust, 'items' => [['type' => 'service', 'variant_id' => $v, 'therapist_id' => $this->aya, 'qty' => 1]], 'payments' => [$this->vc($kode)]])['vouchers'][0];
        $this->assertStringContainsString('sudah dipakai bulan ini', $cek($this->v60)['error']);
        $this->assertNull($cek($this->vScrub)['error']);   // treatment lain di paket yang sama tetap boleh
        Carbon::setTestNow('2026-12-02 03:00:00');
        $this->assertNull($cek($this->v60)['error']);
    }

    // ---------- akses

    public function test_akses_per_role(): void
    {
        $this->get('/voucher')->assertRedirect('/voucher/cek');
        $this->get('/voucher/cek')->assertOk();
        $this->get('/voucher/template')->assertForbidden();
        $this->get('/voucher/kode')->assertForbidden();
        $this->post('/voucher/terbitkan', [])->assertForbidden();

        $this->actingAs(User::factory()->create(['role' => 'owner']));   // Owner hanya memantau (Beranda dan Analitik)
        foreach (['/voucher', '/voucher/cek', '/voucher/template', '/voucher/kode', '/voucher/template/baru'] as $u) {
            $this->get($u)->assertForbidden();
        }
        $this->post('/voucher/template', [])->assertForbidden();

        $this->actingAs($this->admin);
        $this->get('/voucher')->assertRedirect('/voucher/template');
        $this->get('/voucher/kode')->assertOk();
        $this->get('/voucher/template/baru')->assertOk();
    }

    // ---------- template

    public function test_admin_membuat_dan_mengubah_template(): void
    {
        $this->actingAs($this->admin);
        $body = ['name' => 'Disc 20% Body Care', 'type' => 'percent', 'value' => 20, 'max_discount' => 100000, 'sell_price' => 50000, 'validity_mode' => 'date', 'valid_until' => '2026-12-31',
            'branch_scope' => 'some', 'branch_ids' => [$this->a], 'service_scope' => 'some', 'services' => [['service_id' => $this->scrub, 'variants' => [$this->vScrub]]], 'is_active' => true];
        $this->post('/voucher/template', $body)->assertRedirect('/voucher/template')->assertSessionDoesntHaveErrors();

        $t = DB::table('voucher_templates')->first();
        $this->assertSame([20, 100000, 'date', '2026-12-31', 0], [(int) $t->value, (int) $t->max_discount, $t->validity_mode, $t->valid_until, (int) $t->all_branches]);
        // satu-satunya varian aktif dicentang = semua varian layanan (variant_id NULL)
        $this->assertSame([[$this->scrub, null]], DB::table('voucher_template_services')->get()->map(fn ($r) => [$r->service_id, $r->variant_id])->all());
        $this->assertSame([$this->a], DB::table('voucher_template_branches')->pluck('branch_id')->all());

        $this->put("/voucher/template/{$t->id}", [...$body, 'name' => 'Disc 25%', 'value' => 25, 'branch_scope' => 'all', 'service_scope' => 'all'])->assertRedirect()->assertSessionDoesntHaveErrors();
        $t = DB::table('voucher_templates')->first();
        $this->assertSame(['Disc 25%', 1, 0, 0], [$t->name, (int) $t->all_branches, DB::table('voucher_template_services')->count(), DB::table('voucher_template_branches')->count()]);
    }

    public function test_centang_komisi_cs_di_template(): void
    {
        $this->actingAs($this->admin);
        $body = ['name' => 'Voucher 250', 'type' => 'nominal', 'value' => 250000, 'sell_price' => 250000, 'validity_mode' => 'days', 'validity_days' => 90, 'branch_scope' => 'all', 'service_scope' => 'all', 'is_active' => true];
        $kolom = fn () => (int) DB::table('voucher_templates')->value('cs_commission');

        // dicentang
        $this->post('/voucher/template', [...$body, 'cs_commission' => true])->assertRedirect()->assertSessionDoesntHaveErrors();
        $this->assertSame(1, $kolom());
        $id = (int) DB::table('voucher_templates')->value('id');

        // centang dilepas = tanpa komisi; voucher tidak dijual juga tanpa komisi
        $this->put("/voucher/template/$id", $body)->assertRedirect()->assertSessionDoesntHaveErrors();
        $this->assertSame(0, $kolom());
        $this->put("/voucher/template/$id", [...$body, 'sell_price' => null, 'cs_commission' => true])->assertRedirect()->assertSessionDoesntHaveErrors();
        $this->assertSame(0, $kolom());

        // form menampilkan nilai dari aturan cakupan Voucher di menu Komisi
        DB::table('commission_rules')->insert(['scope' => 'voucher', 'type' => 'fixed', 'value' => 15000, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->get("/voucher/template/$id")->assertInertia(fn ($p) => $p->where('komisiVoucher', ['type' => 'fixed', 'value' => 15000]));
    }

    public function test_treatment_yang_ditambahkan_ke_template_berlaku_untuk_kode_lama(): void
    {
        $tpl = $this->tpl(['type' => 'free_treatment', 'value' => null], [[$this->balinese, null]]);
        $kode = $this->kode($tpl);
        $body = ['name' => 'Ubah', 'type' => 'free_treatment', 'validity_mode' => 'days', 'validity_days' => 90, 'branch_scope' => 'some', 'service_scope' => 'some', 'is_active' => true];
        $scrub = ['service_id' => $this->scrub, 'variants' => [$this->vScrub]];
        $this->actingAs($this->admin)->put("/voucher/template/$tpl", [...$body, 'branch_ids' => [$this->a], 'services' => [$scrub]])->assertSessionDoesntHaveErrors();
        $terms = json_decode(DB::table('voucher_codes')->where('code', $kode)->value('terms'), true);
        $this->assertEqualsCanonicalizing([$this->balinese, $this->scrub], array_column($terms['services'], 'service_id'));   // ditambah, yang lama tidak dicabut

        // cabang B punya layanan tapi tidak ada yang dicentang: ditolak
        DB::table('services')->insert(['branch_id' => $this->b, 'category_id' => DB::table('service_categories')->value('id'), 'name' => 'Body Scrub', 'created_at' => now(), 'updated_at' => now()]);
        $this->put("/voucher/template/$tpl", [...$body, 'branch_ids' => [$this->a, $this->b], 'services' => [$scrub]])->assertSessionHasErrors('services');
    }

    public function test_validasi_template(): void
    {
        $this->actingAs($this->admin);
        $dasar = ['name' => 'X', 'type' => 'nominal', 'value' => 1000, 'validity_mode' => 'days', 'validity_days' => 30, 'branch_scope' => 'all', 'service_scope' => 'all'];

        $this->post('/voucher/template', [...$dasar, 'type' => 'free_treatment', 'value' => null])->assertSessionHasErrors('services');   // gratis treatment wajib pilih layanan
        $this->post('/voucher/template', [...$dasar, 'type' => 'percent', 'value' => 101])->assertSessionHasErrors('value');
        $this->post('/voucher/template', [...$dasar, 'value' => null])->assertSessionHasErrors('value');
        $this->post('/voucher/template', [...$dasar, 'validity_days' => null])->assertSessionHasErrors('validity_days');
        $this->post('/voucher/template', [...$dasar, 'service_scope' => 'some', 'services' => [['service_id' => $this->scrub, 'variants' => [$this->v60]]]])->assertSessionHasErrors('services.0.variants');   // varian layanan lain
        $this->post('/voucher/template', [...$dasar, 'service_scope' => 'some', 'services' => [['service_id' => $this->scrub, 'variants' => []]]])->assertSessionHasErrors('services');

        $this->post('/voucher/template', $dasar)->assertSessionDoesntHaveErrors();
        $this->post('/voucher/template', $dasar)->assertSessionHasErrors('name');   // nama unik
    }

    public function test_layanan_template_dari_cabang_berlaku_dan_form_dikelompokkan_per_cabang(): void
    {
        $this->actingAs($this->admin);
        $dasar = ['name' => 'Gratis B', 'type' => 'free_treatment', 'validity_mode' => 'days', 'validity_days' => 30, 'service_scope' => 'some', 'services' => [['service_id' => $this->scrub, 'variants' => [$this->vScrub]]]];
        // Body Scrub milik cabang A: voucher yang hanya berlaku di B tidak boleh memakainya
        $this->post('/voucher/template', [...$dasar, 'branch_scope' => 'some', 'branch_ids' => [$this->b]])->assertSessionHasErrors('services');
        $this->post('/voucher/template', [...$dasar, 'branch_scope' => 'some', 'branch_ids' => [$this->a, $this->b]])->assertSessionDoesntHaveErrors();

        $this->get('/voucher/template/baru')->assertInertia(fn ($p) => $p->where('layanan.0.id', $this->a)->has('layanan.0.kategori.0.services', 2)->where('layanan.1.id', $this->b)->has('layanan.1.kategori', 0));
    }

    public function test_template_yang_punya_kode_tidak_bisa_dihapus(): void
    {
        $this->actingAs($this->admin);
        $kosong = $this->tpl();
        $terpakai = $this->tpl();
        $this->kode($terpakai);

        $this->delete("/voucher/template/$terpakai")->assertSessionHasErrors('hapus');
        $this->assertDatabaseHas('voucher_templates', ['id' => $terpakai]);
        $this->delete("/voucher/template/$kosong")->assertSessionDoesntHaveErrors();
        $this->assertDatabaseMissing('voucher_templates', ['id' => $kosong]);
    }

    public function test_kode_menyimpan_syarat_saat_terbit_perubahan_template_tidak_berlaku_mundur(): void
    {
        $t = $this->tpl(['value' => 200000]);
        $kode = $this->kode($t);
        DB::table('voucher_templates')->where('id', $t)->update(['value' => 50000]);

        $r = $this->hitung(['customer_id' => $this->cust, 'items' => [$this->layanan()], 'payments' => [$this->vc($kode)]]);
        $this->assertSame(200000, $r['vouchers'][0]['amount']);   // tetap 200.000, bukan 50.000
    }

    // ---------- terbit gratis

    public function test_admin_menerbitkan_kode_gratis(): void
    {
        $this->actingAs($this->admin);
        $t = $this->tpl();
        DB::table('voucher_templates')->update(['kind' => 'personal']);   // Terbitkan gratis hanya untuk jenis Untuk 1 customer
        $this->post('/voucher/terbitkan', ['template_id' => $t, 'qty' => 3, 'recipient_name' => 'Rudi', 'recipient_phone' => '0821 4455 6677', 'reason' => 'Kompensasi keterlambatan'])
            ->assertRedirect('/voucher/kode?asal=free')->assertSessionHas('terbit')->assertSessionDoesntHaveErrors();

        $kode = DB::table('voucher_codes')->get();
        $this->assertCount(3, $kode);
        $this->assertCount(3, $kode->pluck('code')->unique());
        $this->assertMatchesRegularExpression('/^[A-Z0-9]{8}$/', $kode[0]->code);
        $this->assertSame(['free', 'active', '2027-02-24', '6282144556677', 'Rudi', 0], [$kode[0]->source, $kode[0]->status, $kode[0]->expires_on, $kode[0]->recipient_phone, $kode[0]->recipient_name, (int) $kode[0]->price]);   // 26 Nov + 90 hari
        $this->assertDatabaseHas('audit_logs', ['action' => 'voucher.terbit_gratis', 'user_id' => $this->admin->id]);

        DB::table('voucher_templates')->update(['kind' => 'personal']);   // Terbitkan gratis hanya untuk jenis Untuk 1 customer
        $this->post('/voucher/terbitkan', ['template_id' => $t, 'qty' => 1, 'reason' => ''])->assertSessionHasErrors('reason');
        $this->post('/voucher/terbitkan', ['template_id' => $t, 'qty' => 1, 'reason' => 'ok promo', 'recipient_phone' => '12'])->assertSessionHasErrors('recipient_phone');
        $this->post('/voucher/terbitkan', ['template_id' => $t, 'qty' => 101, 'reason' => 'ok promo'])->assertSessionHasErrors('qty');
    }

    // ---------- gift voucher (saldo bertahap)

    public function test_gift_template_berbatas_nominal_tanpa_harga_jual_layanan_dan_minimal_transaksi(): void
    {
        $this->actingAs($this->admin);
        $body = ['name' => 'Gift Voucher', 'type' => 'gift', 'min_amount' => 100000, 'max_amount' => 5000000, 'value' => 999, 'sell_price' => 123, 'normal_price' => 456, 'min_transaction' => 50000,
            'quota' => 10, 'cs_commission' => true, 'validity_mode' => 'days', 'validity_days' => 365, 'branch_scope' => 'some', 'branch_ids' => [$this->a],
            'service_scope' => 'some', 'services' => [['service_id' => $this->scrub, 'variants' => [$this->vScrub]]], 'is_active' => true];
        $this->post('/voucher/template', $body)->assertRedirect('/voucher/template')->assertSessionDoesntHaveErrors();

        $t = DB::table('voucher_templates')->first();
        // nilai, harga jual, harga coret, minimal transaksi, dan layanan diabaikan; kuota & komisi tetap (gift selalu bisa dijual)
        $this->assertSame(['gift', 100000, 5000000, null, null, null, null, 10, 1], [$t->type, (int) $t->min_amount, (int) $t->max_amount, $t->value, $t->sell_price, $t->normal_price, $t->min_transaction, (int) $t->quota, (int) $t->cs_commission]);
        $this->assertSame(0, DB::table('voucher_template_services')->count());

        $this->post('/voucher/template', [...$body, 'name' => 'Gift 2', 'max_amount' => 50000])->assertSessionHasErrors('max_amount');
        $this->post('/voucher/template', [...$body, 'name' => 'Gift 3', 'min_amount' => null])->assertSessionHasErrors('min_amount');
    }

    public function test_gift_terbit_gratis_tanpa_alasan_nominal_dalam_batas_jadi_saldo(): void
    {
        $this->actingAs($this->admin);
        $t = $this->tpl(['type' => 'gift', 'value' => null, 'sell_price' => null, 'min_amount' => 100000, 'max_amount' => 1000000]);
        DB::table('voucher_templates')->update(['kind' => 'personal']);   // Terbitkan gratis hanya untuk jenis Untuk 1 customer
        $this->post('/voucher/terbitkan', ['template_id' => $t, 'qty' => 2, 'amount' => 300000])->assertRedirect('/voucher/kode?asal=free')->assertSessionDoesntHaveErrors();

        $kode = DB::table('voucher_codes')->get();
        $this->assertCount(2, $kode);
        $this->assertSame([300000, 0, null, 300000], [(int) $kode[0]->balance, (int) $kode[0]->price, $kode[0]->reason, json_decode($kode[0]->terms, true)['value']]);

        DB::table('voucher_templates')->update(['kind' => 'personal']);   // Terbitkan gratis hanya untuk jenis Untuk 1 customer
        $this->post('/voucher/terbitkan', ['template_id' => $t, 'qty' => 1, 'amount' => 50000])->assertSessionHasErrors('amount');
        $this->post('/voucher/terbitkan', ['template_id' => $t, 'qty' => 1, 'amount' => 1000001])->assertSessionHasErrors('amount');
        $this->post('/voucher/terbitkan', ['template_id' => $t, 'qty' => 1])->assertSessionHasErrors('amount');
        $this->assertSame(2, DB::table('voucher_codes')->count());

        // kode tipe lain tidak punya saldo; yang dijual di kasir harga = nominal
        $this->assertNull(DB::table('voucher_codes')->where('code', $this->kode($this->tpl()))->value('balance'));
        $jual = Voucher::terbit($t, 1, ['source' => 'sold', 'user_id' => $this->admin->id, 'amount' => 750000])[0];
        $this->assertSame([750000, 750000], array_map('intval', array_values((array) DB::table('voucher_codes')->where('code', $jual)->first(['price', 'balance']))));

        $this->get('/voucher/cek?kode='.$kode[0]->code)->assertInertia(fn ($p) => $p->where('detail.nilai', 'Gift  ·  saldo Rp 300.000 dari Rp 300.000')->where('detail.sekali', 'bisa dipakai bertahap sampai saldo habis')->etc());
    }

    protected function gift(int $saldo = 300000): string
    {
        $t = $this->tpl(['type' => 'gift', 'value' => null, 'sell_price' => null, 'min_amount' => 100000, 'max_amount' => 1000000]);

        return Voucher::terbit($t, 1, ['source' => 'free', 'user_id' => $this->admin->id, 'amount' => $saldo])[0];
    }

    // E-Gift Compliment di kasir: kartu Gratis, baris Rp0 (boleh digabung layanan), alasan wajib, kode terbit untuk customer faktur, tanpa komisi CS
    public function test_e_gift_compliment_di_kasir_rp0_dengan_alasan(): void
    {
        $t = $this->tpl(['name' => 'Free Creambath', 'type' => 'free_treatment', 'value' => null, 'sell_price' => null, 'is_compliment' => true, 'cs_commission' => true]);
        $this->get('/kasir')->assertInertia(fn ($p) => $p->where('voucher.0.id', $t)->where('voucher.0.compliment', true)->etc());

        $item = ['type' => 'voucher', 'voucher_id' => $t, 'qty' => 1];
        $this->assertContains('Isi alasan compliment Free Creambath.', $this->hitung(['customer_id' => $this->cust, 'items' => [$item]])['problems']);
        $item['reason'] = 'Kompensasi terapis telat';
        $r = $this->hitung(['customer_id' => $this->cust, 'items' => [$item]]);
        $this->assertSame([0, 0, []], [$r['subtotal'], $r['grand_total'], $r['problems']]);

        $this->bayar(['customer_id' => $this->cust, 'items' => [$item], 'payments' => []]);
        $c = DB::table('voucher_codes')->where('template_id', $t)->first();
        $this->assertSame(['free', 0, $this->cust, 'Kompensasi terapis telat'], [$c->source, (int) $c->price, (int) $c->customer_id, $c->reason]);
        $this->assertTrue(json_decode($c->terms, true)['compliment']);
        $this->assertSame([0, 0], [(int) DB::table('sales')->value('grand_total'), (int) DB::table('sale_items')->value('cs_commission_amount')]);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'voucher.compliment')->count());
    }

    public function test_gift_dijual_di_kasir_dengan_nominal_diketik_tanpa_pajak(): void
    {
        $t = $this->tpl(['type' => 'gift', 'value' => null, 'sell_price' => null, 'min_amount' => 100000, 'max_amount' => 1000000, 'cs_commission' => true]);
        $this->get('/kasir')->assertInertia(fn ($p) => $p->where('voucher.0.type', 'gift')->where('voucher.0.min', 100000)->where('voucher.0.max', 1000000)->etc());

        $item = ['type' => 'voucher', 'voucher_id' => $t, 'qty' => 1, 'amount' => 50000];
        $this->assertStringContainsString('Nominal', implode(' ', $this->hitung(['customer_id' => $this->cust, 'items' => [$item]])['problems']));   // di bawah minimal: masalah, pratinjau tetap jalan

        $item['amount'] = 500000;
        $r = $this->hitung(['customer_id' => $this->cust, 'items' => [$item]]);
        $this->assertSame([500000, 0, 0, 500000], [$r['subtotal'], $r['service_total'], $r['tax_total'], $r['grand_total']]);
        $this->bayar(['customer_id' => $this->cust, 'items' => [$item], 'payments' => [['method_id' => $this->metode('cash'), 'amount' => 500000, 'tendered' => 500000]]]);

        $c = DB::table('voucher_codes')->first();
        $this->assertSame(['sold', 500000, 500000, 500000], [$c->source, (int) $c->price, (int) $c->balance, json_decode($c->terms, true)['value']]);
        $sale = (int) DB::table('sales')->value('id');
        $this->get("/customer/faktur/$sale")->assertInertia(fn ($p) => $p->where('vouchers.0.nominal', 500000)->etc());
    }

    public function test_gift_nominal_tetap_harga_sama_dengan_nominal_dan_isian_nominal_diabaikan(): void
    {
        $this->actingAs($this->admin);
        $body = ['name' => 'Gift Tetap', 'type' => 'gift', 'min_amount' => 250000, 'validity_mode' => 'days', 'validity_days' => 365, 'branch_scope' => 'some', 'branch_ids' => [$this->a], 'service_scope' => 'all', 'is_active' => true];
        $this->post('/voucher/template', $body)->assertSessionDoesntHaveErrors();
        $t = DB::table('voucher_templates')->where('name', 'Gift Tetap')->first();
        $this->assertSame([250000, 250000], [(int) $t->min_amount, (int) $t->max_amount]);   // max kosong = nominal tetap

        // terbit gratis: saldo = nominal template, isian amount diabaikan
        DB::table('voucher_templates')->update(['kind' => 'personal']);   // Terbitkan gratis hanya untuk jenis Untuk 1 customer
        $this->post('/voucher/terbitkan', ['template_id' => $t->id, 'qty' => 1, 'amount' => 999])->assertSessionDoesntHaveErrors();
        $this->assertSame(250000, (int) DB::table('voucher_codes')->value('balance'));
        DB::table('voucher_templates')->where('id', $t->id)->update(['kind' => 'sold']);

        $this->actingAs($this->cs);
        // kasir: harga = nominal walau kasir mengirim angka lain
        $item = ['type' => 'voucher', 'voucher_id' => $t->id, 'qty' => 1, 'amount' => 1];
        $this->assertSame(250000, $this->hitung(['customer_id' => $this->cust, 'items' => [$item]])['grand_total']);
    }

    public function test_voucher_boleh_dijual_dengan_harga_nol(): void
    {
        $this->actingAs($this->admin);
        $body = ['name' => 'Voucher Gratis Jual', 'type' => 'nominal', 'value' => 50000, 'sell_price' => 0, 'validity_mode' => 'days', 'validity_days' => 30, 'branch_scope' => 'some', 'branch_ids' => [$this->a], 'service_scope' => 'all', 'is_active' => true];
        $this->post('/voucher/template', $body)->assertSessionDoesntHaveErrors();
        $t = DB::table('voucher_templates')->where('name', 'Voucher Gratis Jual')->first();
        $this->assertSame(0, (int) $t->sell_price);   // 0 = dijual gratis, beda dengan NULL (hanya terbit gratis oleh Admin)

        $this->actingAs($this->cs);
        $this->bayar(['customer_id' => $this->cust, 'items' => [['type' => 'voucher', 'voucher_id' => $t->id, 'qty' => 1]], 'payments' => []]);
        $this->assertSame(['sold', 0], [DB::table('voucher_codes')->value('source'), (int) DB::table('voucher_codes')->value('price')]);
    }

    // Satu tombol WA di faktur: semua kode aktif dalam satu pesan, bukan satu tombol per kode
    public function test_faktur_satu_tautan_wa_untuk_semua_kode_voucher(): void
    {
        $sale = DB::table('sales')->insertGetId(['invoice_no' => 'INV-W', 'branch_id' => $this->a, 'customer_id' => $this->cust, 'cashier_id' => $this->cs->id, 'subtotal' => 0, 'discount_total' => 0, 'grand_total' => 0, 'status' => 'completed', 'sold_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $tpl = $this->tpl();
        foreach (['KVA-111', 'KVA-222'] as $kode) {
            DB::table('voucher_codes')->insert(['template_id' => $tpl, 'issued_by' => $this->cs->id, 'issued_at' => now(), 'code' => $kode, 'name' => 'Voucher Uji', 'terms' => json_encode(['value' => 100000, 'branch_ids' => null]), 'status' => 'active', 'balance' => 100000, 'expires_on' => '2027-07-31', 'sale_id' => $sale, 'source' => 'sold', 'created_at' => now(), 'updated_at' => now()]);
        }
        $url = $this->get("/customer/faktur/$sale")->assertInertia(fn ($p) => $p->where('waVoucher.jumlah', 2)->has('vouchers', 2)->etc())->inertiaProps('waVoucher.url');
        $this->assertStringContainsString('KVA-111', urldecode($url));
        $this->assertStringContainsString('KVA-222', urldecode($url));
    }

    public function test_gift_dipakai_bertahap_sampai_habis_dan_jumlah_bisa_dikurangi(): void
    {
        $kode = $this->gift(300000);
        $r = $this->hitung(['customer_id' => $this->cust, 'items' => [$this->layanan()], 'payments' => [$this->vc($kode)]]);
        $this->assertSame([231000, 231000, 0, 0, 300000], [$r['grand_total'], $r['vouchers'][0]['amount'], $r['remaining'], $r['vouchers'][0]['hangus'], $r['vouchers'][0]['balance']]);   // pajak ikut dibayar saldo, sisa tidak hangus

        $this->bayar(['customer_id' => $this->cust, 'items' => [$this->layanan()], 'payments' => [$this->vc($kode)]]);
        $c = DB::table('voucher_codes')->where('code', $kode)->first();
        $this->assertSame([69000, 'active', null], [(int) $c->balance, $c->status, $c->used_sale_id]);

        // kasir mengurangi jumlah yang dipakai
        $r = $this->hitung(['customer_id' => $this->cust, 'items' => [$this->layanan()], 'payments' => [[...$this->vc($kode), 'amount' => 20000]]]);
        $this->assertSame([20000, 211000], [$r['vouchers'][0]['amount'], $r['remaining']]);

        // sisa 69.000 habis dipakai: status terpakai dengan faktur terakhir, sale_payments jadi riwayat
        $this->travel(2)->hours();   // transaksi layanan berikutnya, terapis sudah selesai
        $this->bayar(['customer_id' => $this->cust, 'items' => [$this->layanan()], 'payments' => [$this->vc($kode), ['method_id' => $this->metode('cash'), 'amount' => 162000, 'tendered' => 162000]]]);
        $c = DB::table('voucher_codes')->where('code', $kode)->first();
        $akhir = (int) DB::table('sales')->max('id');
        $this->assertSame([0, 'used', $akhir], [(int) $c->balance, $c->status, (int) $c->used_sale_id]);
        $this->assertSame([231000, 69000], DB::table('sale_payments')->where('voucher_code_id', $c->id)->orderBy('id')->pluck('amount')->map(fn ($a) => (int) $a)->all());
        $this->get("/customer/faktur/$akhir")->assertInertia(fn ($p) => $p->where('payments.0.voucher_balance', 0)->etc());

        $this->assertStringContainsString('Saldo sudah habis', $this->hitung(['customer_id' => $this->cust, 'items' => [$this->layanan()], 'payments' => [$this->vc($kode)]])['vouchers'][0]['error']);
    }

    public function test_gift_tanpa_poin_dan_tidak_membayar_magic_card(): void
    {
        $tanpaGift = $this->hitung(['customer_id' => $this->member, 'items' => [$this->layanan()], 'payments' => [['method_id' => $this->metode('cash'), 'amount' => 500000]]]);
        $this->assertGreaterThan(0, $tanpaGift['points_earned']);
        $kode = $this->gift(1000000);
        // member: voucher tidak bisa digabung diskon member, jadi layanan tanpa diskon member
        $r = $this->hitung(['customer_id' => $this->member, 'items' => [[...$this->layanan(), 'discount' => ['kind' => 'none']]], 'payments' => [$this->vc($kode)]]);
        $this->assertNull($r['vouchers'][0]['error']);
        $this->assertSame(0, $r['points_earned']);

        // Magic Card (berikut service & pajaknya) tidak bisa dibayar saldo gift
        $kartu = $this->hitung(['customer_id' => $this->cust, 'items' => [['type' => 'membership']], 'payments' => [$this->vc($kode)]]);
        $this->assertSame('Voucher ini tidak memberi potongan untuk keranjang saat ini.', $kartu['vouchers'][0]['error']);
        $campur = $this->hitung(['customer_id' => $this->cust, 'items' => [['type' => 'membership'], $this->layanan()], 'payments' => [$this->vc($kode)]]);
        $this->assertSame($campur['grand_total'] - $kartu['grand_total'], $campur['vouchers'][0]['amount']);
    }

    public function test_void_mengembalikan_saldo_gift_dan_gift_dijual_terpakai_sebagian_tidak_dibatalkan(): void
    {
        $kode = $this->gift(300000);
        $this->bayar(['customer_id' => $this->cust, 'items' => [$this->layanan()], 'payments' => [$this->vc($kode)]]);   // 231.000
        $satu = (int) DB::table('sales')->max('id');
        $this->travel(2)->hours();
        $this->bayar(['customer_id' => $this->cust, 'items' => [$this->layanan()], 'payments' => [$this->vc($kode), ['method_id' => $this->metode('cash'), 'amount' => 162000, 'tendered' => 162000]]]);   // sisa 69.000 habis
        $this->assertSame('used', DB::table('voucher_codes')->where('code', $kode)->value('status'));

        $this->assertStringContainsString("Saldo voucher $kode dikembalikan Rp 231.000", implode(' | ', Penjualan::dampakVoid($satu)));
        Penjualan::batalkan($satu, $this->admin->id);
        $c = DB::table('voucher_codes')->where('code', $kode)->first();
        $this->assertSame([231000, 'active', null], [(int) $c->balance, $c->status, $c->used_sale_id]);

        // gift dijual lalu terpakai sebagian: void penjualannya tidak membatalkan kode
        $t = $this->tpl(['type' => 'gift', 'value' => null, 'sell_price' => null, 'min_amount' => 100000, 'max_amount' => 1000000]);
        $this->bayar(['customer_id' => $this->cust, 'items' => [['type' => 'voucher', 'voucher_id' => $t, 'qty' => 1, 'amount' => 400000]], 'payments' => [['method_id' => $this->metode('cash'), 'amount' => 400000, 'tendered' => 400000]]]);
        $jual = (int) DB::table('sales')->max('id');
        $baru = DB::table('voucher_codes')->where('sale_id', $jual)->value('code');
        $this->travel(2)->hours();
        $this->bayar(['customer_id' => $this->cust, 'items' => [$this->layanan()], 'payments' => [$this->vc($baru)]]);
        $this->assertStringContainsString("Voucher $baru yang dijual sudah terpakai sebagian, tidak ikut dibatalkan", implode(' | ', Penjualan::dampakVoid($jual)));
        Penjualan::batalkan($jual, $this->admin->id);
        $this->assertSame(['active', 169000], array_values((array) DB::table('voucher_codes')->where('code', $baru)->first(['status', 'balance'])));
    }

    public function test_laporan_penukaran_mencatat_tiap_pemakaian_gift_dan_saldo_beredar(): void
    {
        $kode = $this->gift(300000);
        $this->bayar(['customer_id' => $this->cust, 'items' => [$this->layanan()], 'payments' => [[...$this->vc($kode), 'amount' => 100000], ['method_id' => $this->metode('cash'), 'amount' => 131000, 'tendered' => 131000]]]);
        $this->travel(2)->hours();
        $this->bayar(['customer_id' => $this->cust, 'items' => [$this->layanan()], 'payments' => [[...$this->vc($kode), 'amount' => 50000], ['method_id' => $this->metode('cash'), 'amount' => 181000, 'tendered' => 181000]]]);

        $this->actingAs($this->admin);
        // dua pemakaian sebagian (kode masih aktif) tetap tercatat, satu baris per faktur
        $this->get('/analitik/vtukar')->assertInertia(fn ($p) => $p->where('kpi.0.1', 1)->where('kpi.1.1', 150000)->has('bagian.0.data.rows', 2)->where('bagian.0.data.rows.0.amount', 50000));
        $this->get('/analitik/vsaldo')->assertInertia(fn ($p) => $p->where('kpi.1.1', 150000)->where('kpi.2.1', 150000)->where('bagian.0.data.rows.0.price', 150000));
    }

    public function test_template_kedaluwarsa_atau_nonaktif_tidak_bisa_diterbitkan(): void
    {
        $this->actingAs($this->admin);
        $lewat = $this->tpl(['validity_mode' => 'date', 'validity_days' => null, 'valid_until' => '2026-11-01']);
        $mati = $this->tpl(['is_active' => false]);
        DB::table('voucher_templates')->update(['kind' => 'personal']);   // Terbitkan gratis hanya untuk jenis Untuk 1 customer
        $this->post('/voucher/terbitkan', ['template_id' => $lewat, 'qty' => 1, 'reason' => 'ok promo'])->assertSessionHasErrors('template_id');
        $this->post('/voucher/terbitkan', ['template_id' => $mati, 'qty' => 1, 'reason' => 'ok promo'])->assertSessionHasErrors('template_id');
        $this->assertSame(0, DB::table('voucher_codes')->count());
    }

    // ---------- jual di kasir

    public function test_menjual_voucher_tanpa_pajak_dan_kode_terbit_setelah_lunas(): void
    {
        $t = $this->tpl(['sell_price' => 200000]);
        $item = ['type' => 'voucher', 'voucher_id' => $t, 'qty' => 2];

        $r = $this->hitung(['customer_id' => $this->cust, 'items' => [$item]]);
        $this->assertSame([400000, 0, 0, 400000, 0], [$r['subtotal'], $r['service_total'], $r['tax_total'], $r['grand_total'], $r['points_earned']]);   // tanpa service/pajak, tanpa poin

        $this->bayar(['customer_id' => $this->cust, 'items' => [$item], 'payments' => [['method_id' => $this->metode('cash'), 'amount' => 400000, 'tendered' => 400000]]]);

        $kode = DB::table('voucher_codes')->get();
        $this->assertCount(2, $kode);
        $sale = DB::table('sales')->first();
        $this->assertSame(['sold', 'active', 200000, (int) $sale->id, $this->cust, '2027-02-24'], [$kode[0]->source, $kode[0]->status, (int) $kode[0]->price, (int) $kode[0]->sale_id, (int) $kode[0]->customer_id, $kode[0]->expires_on]);
        $this->assertSame(0, (int) DB::table('sale_items')->value('commission_amount'));
        $this->assertSame(0, DB::table('point_ledger')->count());
    }

    public function test_periode_jual_kuota_harga_coret_dan_syarat_di_struk(): void
    {
        $item = fn (int $id, int $qty = 1) => ['customer_id' => $this->cust, 'items' => [['type' => 'voucher', 'voucher_id' => $id, 'qty' => $qty]]];
        // hari ini 26 Nov 2026 (WIB)
        $belum = $this->tpl(['sale_start_date' => '2026-11-27']);
        $selesai = $this->tpl(['sale_end_date' => '2026-11-25']);
        foreach ([$belum, $selesai] as $id) {
            $this->postJson('/kasir/hitung', $item($id))->assertStatus(422);
        }

        // kuota 2: jual 2 lolos, jual lagi ditolak; katalog kasir menyembunyikan yang habis
        $t = $this->tpl(['sale_start_date' => '2026-11-26', 'sale_end_date' => '2026-11-26', 'quota' => 2, 'normal_price' => 250000, 'description' => 'Tidak berlaku hari libur']);
        $this->get('/kasir')->assertInertia(fn ($p) => $p->has('voucher', 1)->where('voucher.0.normal', 250000)->where('voucher.0.sisa', 2));
        $this->postJson('/kasir/hitung', $item($t, 3))->assertStatus(422)->assertJsonValidationErrors('items.0.qty');
        $this->bayar([...$item($t, 2), 'payments' => [['method_id' => $this->metode('cash'), 'amount' => 400000, 'tendered' => 400000]]]);
        $this->postJson('/kasir/hitung', $item($t))->assertStatus(422);
        $this->get('/kasir')->assertInertia(fn ($p) => $p->has('voucher', 0));

        // syarat ikut salinan kode dan tampil di struk
        $sale = (int) DB::table('sales')->value('id');
        $this->get("/customer/faktur/$sale")->assertInertia(fn ($p) => $p->where('vouchers.0.syarat', 'Tidak berlaku hari libur'));

        // validasi form: harga coret harus di atas harga jual, berhenti dijual tidak sebelum mulai
        $this->actingAs($this->admin);
        $dasar = ['name' => 'V', 'type' => 'nominal', 'value' => 1000, 'sell_price' => 100000, 'validity_mode' => 'days', 'validity_days' => 30, 'branch_scope' => 'all', 'service_scope' => 'all'];
        $this->post('/voucher/template', [...$dasar, 'normal_price' => 90000])->assertSessionHasErrors('normal_price');
        $this->post('/voucher/template', [...$dasar, 'sale_start_date' => '2026-12-10', 'sale_end_date' => '2026-12-01'])->assertSessionHasErrors('sale_end_date');
        // tanpa harga jual: kolom penjualan dikosongkan
        $this->post('/voucher/template', [...$dasar, 'sell_price' => null, 'normal_price' => 90000, 'quota' => 5, 'sale_start_date' => '2026-12-01'])->assertSessionDoesntHaveErrors();
        $this->assertSame([null, null, null], array_values((array) DB::table('voucher_templates')->where('name', 'V')->select('normal_price', 'quota', 'sale_start_date')->first()));
    }

    public function test_voucher_dijual_bersama_layanan_pajak_hanya_untuk_layanan(): void
    {
        $t = $this->tpl(['sell_price' => 100000]);
        $r = $this->hitung(['customer_id' => $this->cust, 'items' => [$this->layanan(), ['type' => 'voucher', 'voucher_id' => $t, 'qty' => 1]]]);
        $this->assertSame([231000 + 100000, 10000, 21000], [$r['grand_total'], $r['service_total'], $r['tax_total']]);
    }

    public function test_voucher_hanya_dijual_di_cabang_berlaku_dan_bila_aktif_dan_harga_jual_ada(): void
    {
        $this->cs->update(['branch_id' => $this->a]);
        $item = fn (int $id) => ['customer_id' => $this->cust, 'items' => [['type' => 'voucher', 'voucher_id' => $id, 'qty' => 1]]];

        $cabangB = $this->tpl([], [], [$this->b]);
        $nonaktif = $this->tpl(['is_active' => false]);
        $gratisSaja = $this->tpl(['sell_price' => null]);
        $lewat = $this->tpl(['validity_mode' => 'date', 'validity_days' => null, 'valid_until' => '2026-11-01']);
        foreach ([$cabangB, $nonaktif, $gratisSaja, $lewat] as $id) {
            $this->postJson('/kasir/hitung', $item($id))->assertStatus(422);
        }
        $ok = $this->tpl([], [], [$this->a]);
        $this->postJson('/kasir/hitung', $item($ok))->assertOk();

        $this->get('/kasir')->assertInertia(fn ($p) => $p->has('voucher', 1)->where('voucher.0.id', $ok));   // katalog kasir hanya yang bisa dijual
    }

    public function test_voucher_tidak_bisa_didiskon(): void
    {
        $t = $this->tpl();
        $this->postJson('/kasir/hitung', ['customer_id' => $this->cust, 'items' => [['type' => 'voucher', 'voucher_id' => $t, 'qty' => 1, 'discount' => ['kind' => 'manual', 'mode' => 'percent', 'value' => 10, 'reason' => 'x']]]])->assertStatus(422);
    }

    // ---------- pakai: nominal, percent, gratis treatment

    public function test_pakai_voucher_nominal_sebagai_metode_bayar(): void
    {
        $kode = $this->kode($this->tpl(['value' => 200000]));
        $r = $this->hitung(['customer_id' => $this->cust, 'items' => [$this->layanan()], 'payments' => [$this->vc($kode)]]);
        $this->assertSame([231000, 200000, 31000, 0], [$r['grand_total'], $r['vouchers'][0]['amount'], $r['remaining'], $r['vouchers'][0]['hangus']]);   // pajak tetap dari harga penuh

        $this->bayar(['customer_id' => $this->cust, 'items' => [$this->layanan()], 'payments' => [['method_id' => $this->metode('qris'), 'amount' => 31000], $this->vc($kode)]]);

        $sale = DB::table('sales')->first();
        $this->assertSame(231000, (int) $sale->grand_total);   // omzet utuh
        $p = DB::table('sale_payments')->where('voucher_code_id', '!=', null)->first();
        $this->assertSame([200000, $kode], [(int) $p->amount, $p->reference]);
        $c = DB::table('voucher_codes')->where('code', $kode)->first();
        $this->assertSame(['used', (int) $sale->id], [$c->status, (int) $c->used_sale_id]);

        // struk: voucher tampil paling atas ("Dikurangi voucher" + nama + kode) walau dimasukkan setelah QRIS
        $this->get("/customer/faktur/{$sale->id}")->assertInertia(fn ($pg) => $pg
            ->where('payments.0.type', 'voucher')->where('payments.0.voucher_name', $c->name)->where('payments.0.reference', $kode)
            ->where('payments.1.type', 'qris')->where('payments.1.voucher_name', null));
    }

    public function test_sisa_nilai_nominal_hangus_dan_dilaporkan(): void
    {
        $kode = $this->kode($this->tpl(['value' => 500000]));
        $r = $this->hitung(['customer_id' => $this->cust, 'items' => [$this->layanan()], 'payments' => [$this->vc($kode)]]);
        $this->assertSame([231000, 0, 269000], [$r['vouchers'][0]['amount'], $r['remaining'], $r['vouchers'][0]['hangus']]);
        $this->assertSame([], $r['problems']);
    }

    public function test_voucher_nominal_dibatasi_total_layanan_berlaku(): void
    {
        // voucher 500rb hanya untuk Body Scrub; keranjang Balinese 200rb + Scrub 150rb -> maksimal 150rb
        $kode = $this->kode($this->tpl(['value' => 500000], [[$this->scrub, null]]));
        $r = $this->hitung(['customer_id' => $this->cust, 'items' => [$this->layanan(), $this->layanan($this->vScrub)], 'payments' => [$this->vc($kode)]]);
        $this->assertSame(150000, $r['vouchers'][0]['amount']);
    }

    public function test_voucher_persen_hanya_dari_layanan_dengan_batas_maksimum(): void
    {
        $bebas = $this->kode($this->tpl(['type' => 'percent', 'value' => 20, 'max_discount' => null]));
        $maks = $this->kode($this->tpl(['type' => 'percent', 'value' => 20, 'max_discount' => 30000]));
        $items = [$this->layanan(), ['type' => 'product', 'product_id' => $this->produk, 'qty' => 1]];

        $this->assertSame(40000, $this->hitung(['customer_id' => $this->cust, 'items' => $items, 'payments' => [$this->vc($bebas)]])['vouchers'][0]['amount']);   // 20% x 200rb, produk tidak ikut
        $this->assertSame(30000, $this->hitung(['customer_id' => $this->cust, 'items' => $items, 'payments' => [$this->vc($maks)]])['vouchers'][0]['amount']);

        $r = $this->hitung(['customer_id' => $this->cust, 'items' => [$items[1]], 'payments' => [$this->vc($bebas)]]);   // hanya produk
        $this->assertStringContainsString('hanya untuk layanan', $r['vouchers'][0]['error']);
    }

    public function test_voucher_gratis_treatment_hanya_varian_yang_dicentang(): void
    {
        $kode = $this->kode($this->tpl(['type' => 'free_treatment', 'value' => null], [[$this->balinese, $this->v60]]));

        $r = $this->hitung(['customer_id' => $this->cust, 'items' => [$this->layanan($this->v90)], 'payments' => [$this->vc($kode)]]);   // upgrade ke 90 menit ditolak
        $this->assertStringContainsString('berlaku untuk voucher', $r['vouchers'][0]['error']);
        $this->assertSame(0, $r['vouchers'][0]['amount']);

        $r = $this->hitung(['customer_id' => $this->cust, 'items' => [$this->layanan($this->v60)], 'payments' => [$this->vc($kode)]]);
        $this->assertSame(200000, $r['vouchers'][0]['amount']);

        // dua baris berlaku: yang termahal; di sini hanya 60 menit yang dicentang, jadi tetap harga varian 60
        $r = $this->hitung(['customer_id' => $this->cust, 'items' => [$this->layanan($this->v60), $this->layanan($this->v90)], 'payments' => [$this->vc($kode)]]);
        $this->assertSame(200000, $r['vouchers'][0]['amount']);
        $semua = $this->kode($this->tpl(['type' => 'free_treatment', 'value' => null], [[$this->balinese, null]]));
        $r = $this->hitung(['customer_id' => $this->cust, 'items' => [$this->layanan($this->v60), $this->layanan($this->v90)], 'payments' => [$this->vc($semua)]]);
        $this->assertSame(300000, $r['vouchers'][0]['amount']);
    }

    public function test_beberapa_voucher_gratis_treatment_dalam_satu_transaksi(): void
    {
        $bali = $this->tpl(['type' => 'free_treatment', 'value' => null], [[$this->balinese, null]]);
        [$b1, $b2] = [$this->kode($bali), $this->kode($bali)];
        $scrub = $this->kode($this->tpl(['type' => 'free_treatment', 'value' => null], [[$this->scrub, null]]));
        $items = [$this->layanan($this->v60), $this->layanan($this->v90), $this->layanan($this->vScrub)];

        // voucher Balinese kedua mengambil treatment Balinese yang lain, bukan yang sama dua kali
        $r = $this->hitung(['customer_id' => $this->cust, 'items' => $items, 'payments' => [$this->vc($b1), $this->vc($b2), $this->vc($scrub)]]);
        $this->assertSame([300000, 200000, 150000], array_column($r['vouchers'], 'amount'));
        $this->assertSame(750750 - 650000, $r['remaining']);   // 650rb + service 5% + pajak 10% = 750.750

        // kode yang sama dua kali ditolak; voucher Balinese ketiga tidak punya treatment tersisa
        $r = $this->hitung(['customer_id' => $this->cust, 'items' => $items, 'payments' => [$this->vc($b1), $this->vc($b1)]]);
        $this->assertSame('Kode ini sudah dimasukkan di transaksi ini. Satu transaksi hanya bisa 1 pemakaian, buat transaksi baru untuk jatah berikutnya.', $r['vouchers'][1]['error']);
        $b3 = $this->kode($bali);
        $r = $this->hitung(['customer_id' => $this->cust, 'items' => $items, 'payments' => [$this->vc($b1), $this->vc($b2), $this->vc($b3)]]);
        $this->assertStringContainsString('berlaku untuk voucher', $r['vouchers'][2]['error']);

        $this->bayar(['customer_id' => $this->cust, 'items' => $items, 'payments' => [$this->vc($b1), $this->vc($b2), $this->vc($scrub), ['method_id' => $this->metode('cash'), 'amount' => 100750, 'tendered' => 100750]]]);
        $this->assertSame(3, DB::table('voucher_codes')->whereIn('code', [$b1, $b2, $scrub])->where('status', 'used')->count());
    }

    // ---------- penolakan

    public function test_kode_ditolak_dengan_alasan(): void
    {
        $uji = function (string $kode, string $pesan, array $items = null) {
            $r = $this->hitung(['customer_id' => $this->cust, 'items' => $items ?? [$this->layanan()], 'payments' => [$this->vc($kode)]]);
            $this->assertStringContainsString($pesan, $r['vouchers'][0]['error']);
            $this->assertSame(0, $r['vouchers'][0]['amount']);
            $this->assertStringContainsString('tidak bisa dipakai', implode(' ', $r['problems']));   // tombol Bayar tetap tertutup
        };

        $uji('KEV-NONE-0000', 'tidak ditemukan');

        $batal = $this->kode($this->tpl());
        DB::table('voucher_codes')->where('code', $batal)->update(['status' => 'cancelled', 'cancel_reason' => 'salah terbit']);
        $uji($batal, 'sudah dibatalkan: salah terbit');

        $lewat = $this->kode($this->tpl());
        DB::table('voucher_codes')->where('code', $lewat)->update(['expires_on' => '2026-11-25']);
        $uji($lewat, 'kedaluwarsa pada 25 Nov 2026');

        $this->assertSame('active', DB::table('voucher_codes')->where('code', $this->kode($this->tpl(['validity_days' => 1])))->value('status'));
        $hariIni = $this->kode($this->tpl());
        DB::table('voucher_codes')->where('code', $hariIni)->update(['expires_on' => '2026-11-26']);   // hari terakhir masih berlaku
        $this->assertSame(200000, $this->hitung(['customer_id' => $this->cust, 'items' => [$this->layanan()], 'payments' => [$this->vc($hariIni)]])['vouchers'][0]['amount']);

        $uji($this->kode($this->tpl([], [], [$this->b])), 'tidak berlaku di cabang ini');
        $uji($this->kode($this->tpl(['min_transaction' => 500000])), 'Minimal transaksi Rp 500.000');
    }

    public function test_kode_diketik_tanpa_strip_atau_huruf_kecil_tetap_dikenali(): void
    {
        $kode = $this->kode($this->tpl());
        $acak = strtolower(str_replace('-', '', $kode));
        $r = $this->hitung(['customer_id' => $this->cust, 'items' => [$this->layanan()], 'payments' => [$this->vc("  $acak ")]]);
        $this->assertSame([$kode, 200000], [$r['vouchers'][0]['code'], $r['vouchers'][0]['amount']]);
    }

    public function test_kode_sekali_pakai_dan_pesan_tolak_menyebut_invoice(): void
    {
        $kode = $this->kode($this->tpl());
        $this->bayar(['customer_id' => $this->cust, 'items' => [$this->layanan()], 'payments' => [$this->vc($kode), ['method_id' => $this->metode('cash'), 'amount' => 31000, 'tendered' => 31000]]]);

        $r = $this->hitung(['customer_id' => $this->cust, 'items' => [$this->layanan()], 'payments' => [$this->vc($kode)]]);
        $this->assertStringContainsString('Sudah dipakai 26 Nov 2026 di Kimaya A', $r['vouchers'][0]['error']);
        $this->assertStringContainsString('Invoice KE-AAA-261126-0001', $r['vouchers'][0]['error']);

        $this->post('/kasir/bayar', ['customer_id' => $this->cust, 'items' => [$this->layanan()], 'payments' => [$this->vc($kode), ['method_id' => $this->metode('cash'), 'amount' => 31000, 'tendered' => 31000]]])->assertSessionHasErrors('problems');
        $this->assertSame(1, DB::table('sales')->count());
    }

    public function test_voucher_boleh_bareng_diskon_member_dan_lebih_dari_satu(): void
    {
        $k1 = $this->kode($this->tpl());
        $k2 = $this->kode($this->tpl());
        $this->postJson('/kasir/hitung', ['customer_id' => $this->member, 'items' => [[...$this->layanan(), 'discount' => ['kind' => 'member']]], 'payments' => [$this->vc($k1)]])->assertOk();
        $this->postJson('/kasir/hitung', ['customer_id' => $this->cust, 'items' => [$this->layanan()], 'payments' => [$this->vc($k1), $this->vc($k2)]])->assertOk()->assertJsonCount(2, 'vouchers');
        $this->hitung(['customer_id' => $this->member, 'items' => [$this->layanan()], 'payments' => [$this->vc($k1)]]);
    }

    public function test_voucher_tidak_membayar_penjualan_voucher(): void
    {
        // keranjang: layanan 200rb (tagihan 231rb) + beli voucher 100rb; voucher 500rb hanya boleh membayar bagian layanan
        $jual = $this->tpl(['sell_price' => 100000]);
        $kode = $this->kode($this->tpl(['value' => 500000]));
        $r = $this->hitung(['customer_id' => $this->cust, 'items' => [$this->layanan(), ['type' => 'voucher', 'voucher_id' => $jual, 'qty' => 1]], 'payments' => [$this->vc($kode)]]);
        $this->assertSame([331000, 231000, 100000], [$r['grand_total'], $r['vouchers'][0]['amount'], $r['remaining']]);
    }

    public function test_voucher_dimatikan_admin_tidak_bisa_dipakai_di_cabang_itu(): void
    {
        $kode = $this->kode($this->tpl());
        $m = $this->metode('voucher');
        DB::table('payment_methods')->where('id', $m)->update(['is_active' => false]);
        $this->postJson('/kasir/hitung', ['customer_id' => $this->cust, 'items' => [$this->layanan()], 'payments' => [$this->vc($kode)]])->assertStatus(422);
        $this->get('/kasir')->assertInertia(fn ($p) => $p->where('metodeVoucher', null));
    }

    // ---------- void

    public function test_void_mengembalikan_kode_yang_dipakai_dan_membatalkan_kode_yang_dijual(): void
    {
        $dipakai = $this->kode($this->tpl());
        $jual = $this->tpl(['sell_price' => 100000]);

        // faktur 1: pakai voucher + beli satu voucher baru
        $this->bayar(['customer_id' => $this->cust, 'items' => [$this->layanan(), ['type' => 'voucher', 'voucher_id' => $jual, 'qty' => 1]], 'payments' => [$this->vc($dipakai), ['method_id' => $this->metode('cash'), 'amount' => 131000, 'tendered' => 131000]]]);
        $sale = (int) DB::table('sales')->value('id');
        $baru = DB::table('voucher_codes')->where('sale_id', $sale)->value('code');
        $this->assertSame('used', DB::table('voucher_codes')->where('code', $dipakai)->value('status'));

        $dampak = implode(' | ', Penjualan::dampakVoid($sale));
        $this->assertStringContainsString("Voucher $dipakai yang dipakai kembali aktif", $dampak);
        $this->assertStringContainsString("Voucher $baru yang dijual dibatalkan", $dampak);

        Penjualan::batalkan($sale, $this->admin->id);
        $a = DB::table('voucher_codes')->where('code', $dipakai)->first();
        $this->assertSame(['active', null, null], [$a->status, $a->used_sale_id, $a->used_at]);
        $b = DB::table('voucher_codes')->where('code', $baru)->first();
        $this->assertSame(['cancelled', "Void KE-AAA-261126-0001"], [$b->status, $b->cancel_reason]);

        // kode yang dikembalikan bisa dipakai lagi
        $this->bayar(['customer_id' => $this->cust, 'items' => [$this->layanan()], 'payments' => [$this->vc($dipakai), ['method_id' => $this->metode('cash'), 'amount' => 31000, 'tendered' => 31000]]]);
        $this->assertSame('used', DB::table('voucher_codes')->where('code', $dipakai)->value('status'));
    }

    // Voucher layanan multi-pakai (impor Zenwel): sisa pemakaian turun tiap faktur, habis = used, void mengembalikan 1 pemakaian
    public function test_voucher_multi_pakai_turun_per_faktur_habis_jadi_used_dan_void_mengembalikan(): void
    {
        $kode = $this->kode($this->tpl(['type' => 'free_treatment', 'value' => null], [[$this->balinese, null]]));
        DB::table('voucher_codes')->where('code', $kode)->update(['uses_left' => 2]);
        $body = ['customer_id' => $this->cust, 'items' => [$this->layanan()], 'payments' => [$this->vc($kode), ['method_id' => $this->metode('cash'), 'amount' => 31000, 'tendered' => 31000]]];

        $this->bayar($body);
        $v = DB::table('voucher_codes')->where('code', $kode)->first();
        $this->assertSame(['active', 1, null], [$v->status, (int) $v->uses_left, $v->used_sale_id]);
        $this->assertSame(1, $this->hitung($body)['vouchers'][0]['uses_left']);   // sisa tampil di layar

        Carbon::setTestNow(now()->addHours(3));   // terapis yang sama sudah punya agenda di jam faktur pertama
        $this->bayar($body);
        $v = DB::table('voucher_codes')->where('code', $kode)->first();
        $this->assertSame(['used', 0], [$v->status, (int) $v->uses_left]);
        $kedua = (int) DB::table('sales')->orderByDesc('id')->value('id');
        $this->assertStringContainsString('Sudah dipakai', $this->hitung($body)['vouchers'][0]['error']);

        Penjualan::batalkan($kedua, $this->admin->id);   // void faktur terakhir: 1 pemakaian kembali
        $v = DB::table('voucher_codes')->where('code', $kode)->first();
        $this->assertSame(['active', 1, null], [$v->status, (int) $v->uses_left, $v->used_sale_id]);
    }

    // Sisa kali pakai tampil di semua layar: Kasir (hitung), profil customer, daftar kode, dan halaman Cek
    public function test_sisa_kali_pakai_tampil_di_kasir_profil_daftar_kode_dan_cek(): void
    {
        $kode = $this->kode($this->tpl(['type' => 'free_treatment', 'value' => null], [[$this->balinese, null]]));
        DB::table('voucher_codes')->where('code', $kode)->update(['uses_left' => 3, 'customer_id' => $this->cust]);

        $this->assertSame(3, $this->hitung(['customer_id' => $this->cust, 'items' => [$this->layanan()], 'payments' => [$this->vc($kode)]])['vouchers'][0]['uses_left']);
        $this->assertSame(3, $this->getJson("/kasir/customer/{$this->cust}")->assertOk()->json('vouchers.0.uses_left'));

        $this->actingAs($this->admin);
        $this->get("/customer/{$this->cust}")->assertInertia(fn (Assert $p) => $p->where('c.vouchers.0.uses_left', 3));
        $this->get('/voucher/kode')->assertInertia(fn (Assert $p) => $p->where('codes.rows.0.uses_left', 3));
        $this->get("/voucher/cek?kode=$kode")->assertInertia(fn (Assert $p) => $p->where('detail.sekali', 'voucher multi-pakai, sisa 3x'));
        DB::table('voucher_codes')->where('code', $kode)->update(['uses_left' => 0, 'status' => 'used']);
        $this->get("/voucher/cek?kode=$kode")->assertInertia(fn (Assert $p) => $p->where('detail.sekali', 'voucher multi-pakai, sudah habis dipakai'));
    }

    public function test_voucher_layanan_tanpa_batas_layanan_ditolak_bila_keranjang_tanpa_layanan(): void
    {
        $kode = $this->kode($this->tpl(['type' => 'free_treatment', 'value' => null]));   // tanpa daftar layanan (impor Zenwel yang tak terpetakan)
        $r = $this->hitung(['customer_id' => $this->cust, 'items' => [], 'payments' => [$this->vc($kode)]]);
        $this->assertNotEmpty($r['vouchers'][0]['error']);
        $r = $this->hitung(['customer_id' => $this->cust, 'items' => [$this->layanan()], 'payments' => [$this->vc($kode)]]);
        $this->assertSame(200000, $r['vouchers'][0]['amount']);
    }

    public function test_void_kode_dijual_yang_sudah_dipakai_tidak_ikut_dibatalkan(): void
    {
        $jual = $this->tpl(['sell_price' => 200000]);
        $this->bayar(['customer_id' => $this->cust, 'items' => [['type' => 'voucher', 'voucher_id' => $jual, 'qty' => 1]], 'payments' => [['method_id' => $this->metode('cash'), 'amount' => 200000, 'tendered' => 200000]]]);
        $faktur1 = (int) DB::table('sales')->value('id');
        $kode = DB::table('voucher_codes')->value('code');
        $this->bayar(['customer_id' => $this->cust, 'items' => [$this->layanan()], 'payments' => [$this->vc($kode), ['method_id' => $this->metode('cash'), 'amount' => 31000, 'tendered' => 31000]]]);

        $this->assertStringContainsString('sudah dipakai, tidak ikut berubah', implode(' | ', Penjualan::dampakVoid($faktur1)));
        Penjualan::batalkan($faktur1, $this->admin->id);
        $this->assertSame('used', DB::table('voucher_codes')->where('code', $kode)->value('status'));
    }

    public function test_void_kode_yang_sudah_kedaluwarsa_tetap_tidak_bisa_dipakai(): void
    {
        $kode = $this->kode($this->tpl());
        $this->bayar(['customer_id' => $this->cust, 'items' => [$this->layanan()], 'payments' => [$this->vc($kode), ['method_id' => $this->metode('cash'), 'amount' => 31000, 'tendered' => 31000]]]);
        $sale = (int) DB::table('sales')->value('id');
        DB::table('voucher_codes')->where('code', $kode)->update(['expires_on' => '2026-11-25']);

        $this->assertStringContainsString('sudah kedaluwarsa', implode(' | ', Penjualan::dampakVoid($sale)));
        Penjualan::batalkan($sale, $this->admin->id);
        $r = $this->hitung(['customer_id' => $this->cust, 'items' => [$this->layanan()], 'payments' => [$this->vc($kode)]]);
        $this->assertStringContainsString('kedaluwarsa', $r['vouchers'][0]['error']);
    }

    // ---------- Cek Voucher, daftar kode, batalkan

    public function test_cek_voucher_menampilkan_detail_dan_riwayat_pemakaian(): void
    {
        $kode = $this->kode($this->tpl(['name' => 'Gift 200K']));
        $this->bayar(['customer_id' => $this->cust, 'items' => [$this->layanan()], 'payments' => [$this->vc($kode), ['method_id' => $this->metode('cash'), 'amount' => 31000, 'tendered' => 31000]]]);

        $this->get('/voucher/cek?kode='.strtolower($kode))->assertInertia(fn ($p) => $p->where('detail.code', $kode)->where('detail.state', 'used')->where('detail.nilai', 'Nominal  ·  Rp 200.000')
            ->where('detail.pakai.0.invoice', 'KE-AAA-261126-0001')->where('detail.pakai.0.amount', 200000)->where('detail.pakai.0.branch', 'Kimaya A')->where('detail.bisaBatal', false)
            ->where('terakhir.0.code', $kode));

        $this->get('/voucher/cek?kode=KEV-ZZZZ-9999')->assertInertia(fn ($p) => $p->where('detail', null)->where('galat', 'Kode KEV-ZZZZ-9999 tidak ditemukan. Periksa penulisannya.'));
    }

    public function test_admin_membatalkan_kode_aktif_cs_tidak_bisa_dan_kode_terpakai_tidak_bisa(): void
    {
        $aktif = $this->kode($this->tpl());
        $id = (int) DB::table('voucher_codes')->where('code', $aktif)->value('id');

        $this->post("/voucher/kode/$id/batal", ['reason' => 'Salah terbit'])->assertForbidden();   // CS
        $this->actingAs($this->admin);
        $this->post("/voucher/kode/$id/batal", ['reason' => ''])->assertSessionHasErrors('reason');
        $this->post("/voucher/kode/$id/batal", ['reason' => 'Salah terbit'])->assertSessionDoesntHaveErrors();
        $c = DB::table('voucher_codes')->find($id);
        $this->assertSame(['cancelled', 'Salah terbit', $this->admin->id], [$c->status, $c->cancel_reason, (int) $c->cancelled_by]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'voucher.batal', 'record_id' => $id]);
        $this->post("/voucher/kode/$id/batal", ['reason' => 'Sekali lagi'])->assertSessionHasErrors('reason');   // sudah dibatalkan

        $pakai = $this->kode($this->tpl());
        DB::table('voucher_codes')->where('code', $pakai)->update(['status' => 'used']);
        $this->post('/voucher/kode/'.DB::table('voucher_codes')->where('code', $pakai)->value('id').'/batal', ['reason' => 'Coba'])->assertSessionHasErrors('reason');

        $this->get('/voucher/cek?kode='.$this->kode($this->tpl()))->assertInertia(fn ($p) => $p->where('detail.bisaBatal', true));
    }

    public function test_daftar_kode_filter_status_dan_hitungan(): void
    {
        $this->actingAs($this->admin);
        $t = $this->tpl();
        $aktif = $this->kode($t);
        $terpakai = $this->kode($t);
        $lewat = $this->kode($t);
        $batal = $this->kode($t);
        DB::table('voucher_codes')->where('code', $terpakai)->update(['status' => 'used']);
        DB::table('voucher_codes')->where('code', $lewat)->update(['expires_on' => '2026-11-01']);
        DB::table('voucher_codes')->where('code', $batal)->update(['status' => 'cancelled']);

        $this->get('/voucher/kode')->assertInertia(fn ($p) => $p->where('counts', ['semua' => 4, 'active' => 1, 'used' => 1, 'expired' => 1, 'cancelled' => 1]));
        foreach (['active' => $aktif, 'used' => $terpakai, 'expired' => $lewat, 'cancelled' => $batal] as $status => $kode) {
            $this->get("/voucher/kode?status=$status")->assertInertia(fn ($p) => $p->where('codes.total', 1)->where('codes.rows.0.code', $kode)->where('codes.rows.0.state', $status));
        }
        $this->get('/voucher/kode?q='.substr($aktif, 4, 4))->assertInertia(fn ($p) => $p->where('codes.total', 1));
    }

    public function test_statistik_tab_template(): void
    {
        $this->actingAs($this->admin);
        $t = $this->tpl(['sell_price' => 200000]);
        $this->tpl(['is_active' => false]);
        $this->kode($t);
        $jual = $this->tpl(['sell_price' => 100000, 'value' => 100000]);
        $this->actingAs($this->cs);
        $this->bayar(['customer_id' => $this->cust, 'items' => [['type' => 'voucher', 'voucher_id' => $jual, 'qty' => 1]], 'payments' => [['method_id' => $this->metode('cash'), 'amount' => 100000, 'tendered' => 100000]]]);
        $kodeJual = DB::table('voucher_codes')->where('source', 'sold')->value('code');
        $this->bayar(['customer_id' => $this->cust, 'items' => [$this->layanan()], 'payments' => [$this->vc($kodeJual), ['method_id' => $this->metode('cash'), 'amount' => 131000, 'tendered' => 131000]]]);   // voucher 100rb terpakai

        $this->actingAs($this->admin);
        $this->get('/voucher/template')->assertInertia(fn ($p) => $p->where('stats.aktif', 2)->where('stats.semua', 3)->where('stats.kodeAktif', 1)->where('stats.pakaiBulan', 1)->where('stats.potonganBulan', 100000)->where('stats.belumTerpakai', 0));
    }

    public function test_kirim_wa_kode_aktif_memakai_template_pesan(): void
    {
        $this->actingAs($this->admin);
        $kode = $this->kode($this->tpl(['name' => 'Gift 200K']));
        DB::table('voucher_codes')->where('code', $kode)->update(['recipient_name' => 'Rudi', 'recipient_phone' => '6282144556677']);

        $this->get('/voucher/kode')->assertInertia(function ($p) use ($kode) {
            $wa = $p->toArray()['props']['codes']['rows'][0]['wa'];
            $this->assertStringStartsWith('https://wa.me/6282144556677?text=', $wa);
            $this->assertStringContainsString(rawurlencode($kode), $wa);
            $this->assertStringContainsString(rawurlencode('semua cabang'), $wa);
        });
    }

    // ---------- voucher untuk produk

    protected function produkTpl(array $o, array $layanan = []): string
    {
        $id = $this->tpl($o, $layanan);
        DB::table('voucher_template_products')->insert(['template_id' => $id, 'product_id' => $this->produk]);

        return $this->kode($id);
    }

    public function test_template_menyimpan_produk_berlaku_dan_gratis_boleh_hanya_produk(): void
    {
        $this->actingAs($this->admin);
        $dasar = ['name' => 'Lotion 30K', 'type' => 'nominal', 'value' => 30000, 'sell_price' => 30000, 'validity_mode' => 'days', 'validity_days' => 30, 'branch_scope' => 'all', 'service_scope' => 'all', 'products' => [$this->produk], 'is_active' => true];
        $this->post('/voucher/template', $dasar)->assertSessionDoesntHaveErrors();
        $id = (int) DB::table('voucher_templates')->where('name', 'Lotion 30K')->value('id');
        $this->assertSame([$this->produk], DB::table('voucher_template_products')->where('template_id', $id)->pluck('product_id')->map(fn ($x) => (int) $x)->all());
        $this->get("/voucher/template/$id")->assertInertia(fn (Assert $p) => $p->where('template.products', [$this->produk])->has('produk', 1));
        $this->get('/voucher/template')->assertInertia(fn (Assert $p) => $p->where('templates.rows.0.layanan', 'Body Lotion'));

        // edit tanpa produk = baris produk dihapus
        $this->put("/voucher/template/$id", [...$dasar, 'products' => []])->assertSessionDoesntHaveErrors();
        $this->assertSame(0, DB::table('voucher_template_products')->where('template_id', $id)->count());

        // gratis cukup produk; produk yang tidak dijual ditolak; gift mengabaikan produk
        $this->post('/voucher/template', [...$dasar, 'name' => 'Gratis Lotion', 'type' => 'free_treatment', 'value' => null])->assertSessionDoesntHaveErrors();
        $this->post('/voucher/template', [...$dasar, 'name' => 'Gratis Kosong', 'type' => 'free_treatment', 'value' => null, 'products' => [], 'service_scope' => 'some', 'services' => []])->assertSessionHasErrors('services');
        $bahan = DB::table('products')->insertGetId(['sku' => 'B-1', 'name' => 'Oil Bahan', 'unit' => 'ml', 'is_sellable' => false, 'created_at' => now(), 'updated_at' => now()]);
        $this->post('/voucher/template', [...$dasar, 'name' => 'Bahan', 'products' => [$bahan]])->assertSessionHasErrors('products.0');
        $this->post('/voucher/template', [...$dasar, 'name' => 'Gift', 'type' => 'gift', 'value' => null, 'min_amount' => 100000])->assertSessionDoesntHaveErrors();
        $gift = (int) DB::table('voucher_templates')->where('name', 'Gift')->value('id');
        $this->assertSame(0, DB::table('voucher_template_products')->where('template_id', $gift)->count());
    }

    public function test_voucher_khusus_produk_hanya_memotong_produk_di_keranjang(): void
    {
        $lotion = ['type' => 'product', 'product_id' => $this->produk, 'qty' => 1];
        $cek = fn (string $kode, array $items) => $this->hitung(['customer_id' => $this->cust, 'items' => $items, 'payments' => [$this->vc($kode)]])['vouchers'][0];

        // nominal: dibatasi harga produk (Rp50.000), layanan di keranjang tidak ikut dipotong
        $this->assertSame(30000, $cek($this->produkTpl(['value' => 30000]), [$this->layanan(), $lotion])['amount']);
        $v = $cek($this->produkTpl(['value' => 80000]), [$this->layanan(), $lotion]);
        $this->assertSame([50000, 30000], [$v['amount'], $v['hangus']]);
        $this->assertStringContainsString('Tidak ada produk di keranjang', $cek($this->produkTpl(['value' => 30000]), [$this->layanan()])['error']);

        // persen hanya dari produk; gratis = 1 unit produk
        $this->assertSame(10000, $cek($this->produkTpl(['type' => 'percent', 'value' => 20]), [$this->layanan(), $lotion])['amount']);
        $this->assertSame(50000, $cek($this->produkTpl(['type' => 'free_treatment', 'value' => null]), [$this->layanan(), [...$lotion, 'qty' => 2]])['amount']);

        // treatment + produk: keduanya berlaku, layanan lain tidak
        $campur = $this->produkTpl(['type' => 'percent', 'value' => 10], [[$this->scrub, null]]);
        $this->assertSame(20000, $cek($campur, [$this->layanan(), $this->layanan($this->vScrub), $lotion])['amount']);

        // kode lama (syarat tanpa kunci products) tetap seperti sebelumnya: layanan saja
        $lama = $this->kode($this->tpl(['type' => 'percent', 'value' => 10]));
        $terms = json_decode(DB::table('voucher_codes')->where('code', $lama)->value('terms'), true);
        unset($terms['products']);
        DB::table('voucher_codes')->where('code', $lama)->update(['terms' => json_encode($terms)]);
        $this->assertSame(20000, $cek($lama, [$this->layanan(), $lotion])['amount']);

        // dibayar sungguhan: faktur jadi, kode terpakai
        $kode = $this->produkTpl(['value' => 30000]);
        $this->bayar(['customer_id' => $this->cust, 'items' => [$lotion], 'payments' => [$this->vc($kode), ['method_id' => $this->metode('cash'), 'amount' => 27750]]]);
        $this->assertSame('used', DB::table('voucher_codes')->where('code', $kode)->value('status'));
    }

    // ---------- jenis voucher (23 Des): Dijual, Promo tautan, Untuk 1 customer

    protected function isian(array $o = []): array
    {
        return [...['name' => 'V'.uniqid(), 'type' => 'nominal', 'value' => 50000, 'validity_mode' => 'days', 'validity_days' => 30, 'branch_scope' => 'all', 'service_scope' => 'all', 'is_active' => true], ...$o];
    }

    public function test_aturan_form_per_jenis(): void
    {
        $this->actingAs($this->admin);
        $simpan = fn (array $o) => $this->post('/voucher/template', $this->isian($o));
        $simpan(['kind' => 'sold'])->assertSessionHasErrors('sell_price');
        $simpan(['kind' => 'sold', 'sell_channel' => 'online', 'sell_price' => 0])->assertSessionHasErrors('sell_price');
        $simpan(['kind' => 'sold', 'sell_channel' => 'pos', 'sell_price' => 0])->assertSessionHasNoErrors();
        $simpan(['kind' => 'link'])->assertSessionHasErrors(['quota', 'sale_end_date']);
        $simpan(['kind' => 'link', 'type' => 'gift', 'min_amount' => 100000, 'quota' => 5, 'sale_end_date' => '2026-12-31'])->assertSessionHasErrors('type');
        // tidak boleh hangus sebelum masa jual atau klaim berakhir
        $simpan(['kind' => 'link', 'quota' => 5, 'sale_end_date' => '2026-12-31', 'validity_mode' => 'date', 'valid_until' => '2026-12-30'])->assertSessionHasErrors('valid_until');
        $simpan(['kind' => 'sold', 'sell_price' => 1000, 'sale_end_date' => '2026-12-31', 'valid_max' => '2026-12-30'])->assertSessionHasErrors('valid_max');

        $simpan(['name' => 'Promo Akhir Tahun', 'kind' => 'link', 'quota' => 5, 'sale_end_date' => '2026-12-31', 'sell_price' => 9000])->assertSessionHasNoErrors();
        $t = DB::table('voucher_templates')->where('name', 'Promo Akhir Tahun')->first();
        $this->assertSame(['link', 'promo-akhir-tahun', null, 5], [$t->kind, $t->claim_slug, $t->sell_price, (int) $t->quota]);
        // ganti nama: link yang sudah tersebar tetap
        $this->put("/voucher/template/{$t->id}", $this->isian(['name' => 'Nama Baru', 'kind' => 'link', 'quota' => 5, 'sale_end_date' => '2026-12-31']))->assertSessionHasNoErrors();
        $this->assertSame('promo-akhir-tahun', DB::table('voucher_templates')->where('id', $t->id)->value('claim_slug'));
        // Salin voucher: form baru terisi, tanpa id dan tanpa link asal
        $this->get("/voucher/template/baru?salin={$t->id}")->assertInertia(fn (Assert $p) => $p->where('template.id', null)->where('template.name', 'Salinan Nama Baru')->where('template.link', null)->where('salinDari', $t->id));
        // jenis selain Untuk 1 customer tidak bisa diterbitkan gratis
        $this->post('/voucher/terbitkan', ['template_id' => $t->id, 'qty' => 1, 'reason' => 'coba saja'])->assertSessionHasErrors('template_id');
    }

    public function test_klaim_lewat_link_satu_nomor_sekali_kuota_dan_masa_dijaga(): void
    {
        $t = $this->tpl(['kind' => 'link', 'claim_slug' => 'promo', 'sell_price' => null, 'quota' => 2, 'sale_end_date' => '2026-12-31']);
        auth()->logout();
        $klaim = fn (string $hp) => $this->post('/home/klaim/promo', ['name' => 'Budi', 'phone' => $hp]);
        $this->get('/home/klaim/promo')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Etalase/Klaim')->where('tutup', null)->where('kode', null));
        $klaim('123')->assertSessionHasErrors('phone');
        $klaim('081234500001')->assertRedirect('/home/klaim/promo')->assertSessionHasNoErrors();
        $k = DB::table('voucher_codes')->first();
        $this->assertSame(['free', 0, '6281234500001', $t], [$k->source, (int) $k->price, $k->claim_phone, (int) $k->template_id]);
        $this->get('/home/klaim/promo')->assertInertia(fn (Assert $p) => $p->where('kode.code', $k->code));

        $klaim('+62 812-3450-0001')->assertSessionHasErrors(['phone' => 'Nomor HP ini sudah pernah mengklaim voucher ini. Hubungi CS bila kodenya hilang.']);
        // kode dibatalkan: kuota tidak kembali dan nomor itu tetap tidak bisa klaim lagi
        DB::table('voucher_codes')->update(['status' => 'cancelled']);
        $klaim('081234500001')->assertSessionHasErrors('phone');
        $klaim('081234500002')->assertSessionHasNoErrors();
        $klaim('081234500003')->assertSessionHasErrors(['klaim' => 'Voucher ini sudah habis diklaim.']);

        DB::table('voucher_templates')->where('id', $t)->update(['quota' => 9, 'is_active' => 0]);
        $klaim('081234500003')->assertSessionHasErrors('klaim');
        DB::table('voucher_templates')->where('id', $t)->update(['is_active' => 1, 'sale_end_date' => '2026-01-01']);
        $klaim('081234500003')->assertSessionHasErrors('klaim');
        $this->assertSame(2, DB::table('voucher_codes')->count());
        $this->get('/home/klaim/tidak-ada')->assertNotFound();
    }

    public function test_voucher_beberapa_kali_pakai_maksimal_sekali_per_bulan_dan_void_mengembalikan_jatah(): void
    {
        $kode = $this->kode($this->tpl(['max_uses' => 2, 'once_per_month' => 1, 'validity_days' => 365]));
        $isi = fn () => ['customer_id' => $this->cust, 'items' => [$this->layanan()], 'payments' => [$this->vc($kode)]];
        $h = $this->hitung($isi())['vouchers'][0];
        $this->assertSame([null, 2, 2], [$h['error'], $h['uses_left'], $h['max_uses']]);
        $this->pakaiVoucher($kode);
        $sisa = fn () => (array) DB::table('voucher_codes')->where('code', $kode)->first(['uses_left', 'status']);
        $this->assertSame(['uses_left' => 1, 'status' => 'active'], $sisa());

        $awal = now(\App\Support\Jadwal::TZ)->startOfMonth()->addMonth();
        $this->assertSame('Voucher ini sudah dipakai bulan ini. Bisa dipakai lagi mulai '.Voucher::tgl($awal->toDateString()).'.', $this->hitung($isi())['vouchers'][0]['error']);
        // faktur dibatalkan: jatah kembali dan bulan ini boleh dipakai lagi
        \App\Support\Penjualan::batalkan((int) DB::table('sales')->max('id'), $this->admin->id);
        $this->assertSame(['uses_left' => 2, 'status' => 'active'], $sisa());
        $this->pakaiVoucher($kode);

        Carbon::setTestNow($awal->copy()->addHours(12)->utc());
        $this->pakaiVoucher($kode);
        $this->assertSame(['uses_left' => 0, 'status' => 'used'], $sisa());
    }

    private function pakaiVoucher(string $kode): void
    {
        $isi = ['customer_id' => $this->cust, 'items' => [$this->layanan()], 'payments' => [$this->vc($kode)]];
        $h = $this->hitung($isi);
        $this->assertNull($h['vouchers'][0]['error']);
        $sisa = $h['grand_total'] - $h['vouchers'][0]['amount'];
        if ($sisa > 0) {
            $isi['payments'][] = ['method_id' => $this->metode('cash'), 'amount' => $sisa];
        }
        $this->bayar(['jadwal' => now(\App\Support\Jadwal::TZ)->addHour()->format('Y-m-d\TH:i'), ...$isi]);
    }

    public function test_kuota_kasir_dan_online_jadi_satu_dan_pesanan_belum_bayar_menahan(): void
    {
        \App\Support\Setting::put('toko', [...\App\Support\Toko::atur(), 'rekening' => [$this->a => ['bank' => 'BCA', 'account_no' => '1', 'account_name' => 'A']]]);
        $t = $this->tpl(['quota' => 3, 'sell_channel' => 'both']);
        $pesan = fn (int $n) => \App\Support\Toko::pesan(['name' => 'Ani', 'phone' => '081200000009', 'branch_id' => $this->a, 'items' => [['template_id' => $t, 'qty' => $n]]]);
        $o = $pesan(2);
        $jual = fn (int $n) => $this->postJson('/kasir/hitung', ['customer_id' => $this->cust, 'items' => [['type' => 'voucher', 'voucher_id' => $t, 'qty' => $n]]]);
        $jual(1)->assertOk();
        $jual(2)->assertStatus(422)->assertJsonFragment(["Kuota ".DB::table('voucher_templates')->where('id', $t)->value('name').' tinggal 1, termasuk yang sedang dipesan online.']);
        \App\Support\Toko::lunas($o->id, ['via' => 'moota']);
        $this->assertSame(1, $this->sisaTpl($t));   // tidak terhitung dobel sesudah lunas
        $o2 = $pesan(1);
        $jual(1)->assertStatus(422);
        \App\Support\Toko::batal($o2->id);
        $jual(1)->assertOk();
    }

    public function test_batas_akhir_untuk_masa_berlaku_jumlah_hari(): void
    {
        $t = $this->tpl(['validity_days' => 90, 'valid_max' => now()->addDays(10)->toDateString()]);
        $this->assertSame(now()->addDays(10)->toDateString(), DB::table('voucher_codes')->where('code', $this->kode($t))->value('expires_on'));
    }

    // Semua voucher punya link; hanya Promo tautan yang memberi kode gratis
    public function test_link_semua_jenis_tidak_membocorkan_voucher_gratis(): void
    {
        $dasar = ['type' => 'nominal', 'value' => 50000, 'validity_mode' => 'days', 'validity_days' => 30, 'all_branches' => 1, 'is_active' => 1];
        $online = $this->tpl([...$dasar, 'kind' => 'sold', 'sell_channel' => 'both', 'sell_price' => 40000, 'claim_slug' => 'online']);
        $this->tpl([...$dasar, 'kind' => 'sold', 'sell_channel' => 'pos', 'sell_price' => 40000, 'claim_slug' => 'kasir']);
        $this->tpl([...$dasar, 'kind' => 'personal', 'sell_price' => null, 'claim_slug' => 'pribadi']);
        $this->get('/home/klaim/online')->assertInertia(fn (Assert $p) => $p->where('tutup', null)->where('beli', "/home/produk/t$online")->where('t.harga', 40000));
        foreach (['kasir' => 'kasir', 'pribadi' => 'langsung'] as $slug => $kata) {
            $this->get("/home/klaim/$slug")->assertInertia(fn (Assert $p) => $p->where('beli', null)->where('tutup', fn ($t) => str_contains($t, $kata)));
        }
        foreach (['online', 'kasir', 'pribadi'] as $slug) {
            $this->post("/home/klaim/$slug", ['name' => 'Coba', 'phone' => '081200001234'])->assertSessionHasErrors('klaim');
        }
        $this->assertSame(0, DB::table('voucher_codes')->whereNotNull('claim_phone')->count());
        DB::table('voucher_templates')->where('id', $online)->update(['is_active' => 0]);
        $this->get('/home/klaim/online')->assertInertia(fn (Assert $p) => $p->where('beli', null)->where('tutup', 'Voucher ini sedang tidak aktif.'));
        $this->assertSame('online-2', \App\Support\Voucher::slug('Online'));
    }
}
