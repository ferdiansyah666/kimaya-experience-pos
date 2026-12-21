<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\Laporan;
use App\Support\Voucher;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

// Analitik, tab Laporan: katalog per role, kartu ringkasan, semua laporan jalan tanpa error SQL, angka kunci, ekspor CSV.
// Cabang A tanpa pajak/service. Layanan Rp200.000, produk Rp50.000. Hari ini 26 Nov 2026 10.00 WIB.
class AnalitikTest extends TestCase
{
    use RefreshDatabase;

    protected int $a;
    protected int $b;
    protected int $aya;
    protected int $v60;
    protected int $produk;
    protected int $cust;
    protected int $cash;
    protected int $qris;
    protected User $cs;
    protected User $admin;
    protected User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-26 03:00:00');
        $this->a = DB::table('branches')->insertGetId(['code' => 'AAA', 'name' => 'Kimaya A', 'created_at' => now(), 'updated_at' => now()]);
        $this->b = DB::table('branches')->insertGetId(['code' => 'BBB', 'name' => 'Kimaya B', 'created_at' => now(), 'updated_at' => now()]);
        $this->aya = DB::table('therapists')->insertGetId(['branch_id' => $this->a, 'name' => 'Aya', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        foreach (range(1, 7) as $w) {
            DB::table('therapist_schedules')->insert(['therapist_id' => $this->aya, 'weekday' => $w, 'start_time' => '00:00', 'end_time' => '23:59']);
        }
        $cat = DB::table('service_categories')->insertGetId(['name' => 'Massage', 'created_at' => now(), 'updated_at' => now()]);
        $svc = DB::table('services')->insertGetId(['branch_id' => $this->a, 'category_id' => $cat, 'name' => 'Balinese Massage', 'created_at' => now(), 'updated_at' => now()]);
        $this->v60 = DB::table('service_variants')->insertGetId(['service_id' => $svc, 'name' => 'Balinese 60', 'duration_min' => 60, 'base_price' => 200000, 'created_at' => now(), 'updated_at' => now()]);
        $this->produk = DB::table('products')->insertGetId(['sku' => 'P-1', 'name' => 'Body Lotion', 'unit' => 'pcs', 'price' => 50000, 'is_sellable' => true, 'min_stock' => 5, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('product_stocks')->insert(['product_id' => $this->produk, 'branch_id' => $this->a, 'qty' => 50]);
        $this->cust = DB::table('customers')->insertGetId(['name' => 'Sari Test', 'phone' => '6281234567890', 'birth_date' => '1990-01-01', 'created_at' => now(), 'updated_at' => now()]);
        $this->cash = (int) DB::table('payment_methods')->where('type', 'cash')->value('id');
        $this->qris = (int) DB::table('payment_methods')->where('type', 'qris')->value('id');
        $this->cs = User::factory()->create(['role' => 'cs', 'branch_id' => $this->a]);
        $this->admin = User::factory()->create(['role' => 'admin']);
        $this->owner = User::factory()->create(['role' => 'owner']);
        $this->actingAs($this->cs);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // tiap penjualan layanan masuk Agenda; jam mulai digeser 2 jam supaya terapis yang sama tidak bentrok antar penjualan
    private int $urutJual = 0;

    protected function jual(array $baris, int $harga, ?int $metode = null): int
    {
        $this->post('/kasir/bayar', ['jadwal' => now()->timezone('Asia/Jakarta')->addHours(2 * ++$this->urutJual)->format('Y-m-d\TH:i'), 'customer_id' => $this->cust, 'items' => [$baris], 'payments' => [['method_id' => $metode ?? $this->cash, 'amount' => $harga, 'tendered' => $harga]]])
            ->assertRedirect()->assertSessionDoesntHaveErrors();

        return (int) DB::table('sales')->max('id');
    }

    protected function layanan(): array
    {
        return ['type' => 'service', 'variant_id' => $this->v60, 'therapist_id' => $this->aya, 'qty' => 1];
    }

    // ---------- akses dan katalog

    public function test_katalog_per_role(): void
    {
        $ada = fn (User $u) => collect(Laporan::katalog($u->role))->flatten(1)->pluck('key')->all();
        $this->assertContains('harian', $ada($this->cs));
        $this->assertNotContains('rentang', $ada($this->cs));           // hanya Admin dan Owner
        $this->assertNotContains('vtukar', $ada($this->cs));
        $this->assertNotContains('koreksi', $ada($this->cs));          // CS tidak melihat laporan komisi apa pun
        $this->assertContains('koreksi', $ada($this->admin));
        $this->assertNotContains('komisi', $ada($this->cs));
        $this->assertContains('rentang', $ada($this->owner));
        $this->assertNotContains('koreksi', $ada($this->owner));
        $this->assertCount(count(Laporan::KATALOG), $ada($this->admin));            // Admin melihat semua laporan
    }

    public function test_akses_laporan_per_role(): void
    {
        $this->get('/analitik')->assertOk();
        $this->get('/analitik/harian')->assertOk();
        $this->get('/analitik/rentang')->assertForbidden();
        $this->get('/analitik/rentang/ekspor')->assertForbidden();
        $this->get('/analitik/tidakada')->assertNotFound();
        $this->get('/analitik/komisi')->assertNotFound();               // tautan luar, bukan halaman laporan
        $this->actingAs($this->owner)->get('/analitik/rentang')->assertOk();
        $this->actingAs($this->owner)->get('/analitik/koreksi')->assertForbidden();
    }

    // ---------- semua laporan jalan

    public function test_semua_laporan_dan_ekspor_jalan_tanpa_error(): void
    {
        // data: faktur layanan + produk (ada diskon manual), voucher terjual dan dipakai, member, agenda batal, faktur void
        $this->jual($this->layanan(), 200000, $this->qris);
        $this->jual(['type' => 'product', 'product_id' => $this->produk, 'qty' => 2], 100000);
        $void = $this->jual($this->layanan(), 200000);
        DB::table('sales')->where('id', $void)->update(['status' => 'void']);
        $tpl = DB::table('voucher_templates')->insertGetId(['name' => 'Gift 200K', 'type' => 'nominal', 'value' => 200000, 'sell_price' => 200000, 'validity_mode' => 'days', 'validity_days' => 90, 'all_branches' => true, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->jual(['type' => 'voucher', 'voucher_id' => $tpl, 'qty' => 1], 200000);
        Voucher::terbit($tpl, 1, ['source' => 'free', 'user_id' => $this->admin->id, 'reason' => 'tes']);
        DB::table('customers')->where('id', $this->cust)->update(['member_id' => 'MC-AAA-00001', 'member_since' => now()]);
        DB::table('point_ledger')->insert(['customer_id' => $this->cust, 'type' => 'earn', 'points' => 300, 'created_at' => now()]);
        $alasan = DB::table('cancellation_reasons')->insertGetId(['name' => 'Customer sakit', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $ag = DB::table('appointments')->insertGetId(['number' => 'AG-1', 'branch_id' => $this->a, 'customer_id' => $this->cust, 'start_at' => now(), 'status' => 'cancelled', 'cancel_reason_id' => $alasan, 'cancelled_by' => $this->cs->id, 'created_by' => $this->cs->id, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('appointment_items')->insert(['appointment_id' => $ag, 'variant_id' => $this->v60, 'therapist_id' => $this->aya, 'start_at' => now(), 'end_at' => now()->addHour()]);
        $sale = (int) DB::table('sales')->where('status', 'completed')->min('id');
        $item = (int) DB::table('sale_items')->where('sale_id', $sale)->value('id');
        $this->put("/customer/faktur/$sale/komisi/$item", ['therapist_id' => $this->aya, 'commission_amount' => 1234, 'reason' => 'uji laporan'])->assertSessionDoesntHaveErrors();

        $this->actingAs($this->admin);
        foreach (Laporan::KATALOG as $key => $r) {
            if (isset($r[4])) {
                continue;
            }
            foreach (['', "?cabang={$this->a}&q=a", "?cabang={$this->b}"] as $qs) {
                $res = $this->get("/analitik/$key$qs");
                $this->assertSame(200, $res->status(), "laporan $key$qs ".($res->exception?->getMessage() ?? ''));
                $res->assertInertia(fn (Assert $p) => $p->where('judul', $r[1])->has('kpi')->has('bagian'));
            }
            $this->get("/analitik/$key/ekspor")->assertOk()->assertDownload();
        }
    }

    // ---------- angka kunci

    public function test_harian_per_metode_dan_daftar_faktur(): void
    {
        $this->jual($this->layanan(), 200000);
        $this->jual($this->layanan(), 200000, $this->qris);
        $void = $this->jual($this->layanan(), 200000);
        DB::table('sales')->where('id', $void)->update(['status' => 'void']);

        $this->get('/analitik/harian')->assertInertia(fn (Assert $p) => $p
            ->where('kpi.0.1', 2)->where('kpi.0.3', '+2 dari Rabu')->where('kpi.3.1', 400000)
            ->where('bagian.0.data.rows.0.name', 'Tunai')->where('bagian.0.data.rows.0.total', 200000)->where('bagian.0.total_row', fn ($r) => $r['n'] === 2 && $r['total'] === 400000)->where('bagian.0.data.rows.0.redup', 0)->where('bagian.0.data.rows.1.name', 'QRIS')
            ->where('bagian.1.data.total', 2)->where('bagian.1.data.rows.0.metode', 'QRIS'));
        $this->get('/analitik/harian?q=zzz')->assertInertia(fn (Assert $p) => $p->where('bagian.1.data.total', 0));
        $this->get('/analitik/harian?tgl=2026-11-25')->assertInertia(fn (Assert $p) => $p->where('kpi.0.1', 0)->where('dari', '2026-11-25'));
    }

    public function test_cs_terkunci_ke_cabangnya_admin_bisa_semua(): void
    {
        $this->jual($this->layanan(), 200000);
        $lain = User::factory()->create(['role' => 'cs', 'branch_id' => $this->b]);
        $this->actingAs($lain)->get("/analitik/keuangan?cabang={$this->a}")->assertInertia(fn (Assert $p) => $p->where('cabang', $this->b)->where('kpi.0.1', 0));   // ?cabang= diabaikan
        $this->actingAs($this->admin)->get('/analitik/keuangan')->assertInertia(fn (Assert $p) => $p->where('cabang', null)->where('kpi.0.1', 200000));
        $this->get("/analitik/keuangan?cabang={$this->b}")->assertInertia(fn (Assert $p) => $p->where('kpi.0.1', 0));
    }

    // Owner cabang (users.branch_id terisi) hanya memantau cabangnya: laporan, daftar cabang, struk faktur, dan settlement cabang lain tertutup. Owner pusat tetap semua cabang.
    public function test_owner_cabang_hanya_melihat_cabangnya(): void
    {
        $faktur = $this->jual($this->layanan(), 200000);   // cabang A
        $ownerA = User::factory()->create(['role' => 'owner', 'branch_id' => $this->a]);
        $ownerB = User::factory()->create(['role' => 'owner', 'branch_id' => $this->b]);

        $this->actingAs($ownerA)->get("/analitik/keuangan?cabang={$this->b}")->assertInertia(fn (Assert $p) => $p->where('cabang', $this->a)->where('kpi.0.1', 200000)->where('branches', fn ($b) => collect($b)->pluck('id')->all() === [$this->a]));
        $this->actingAs($ownerB)->get("/analitik/keuangan?cabang={$this->a}")->assertInertia(fn (Assert $p) => $p->where('cabang', $this->b)->where('kpi.0.1', 0));
        $this->get('/')->assertInertia(fn (Assert $p) => $p->where('cabang', $this->b)->where('branches', fn ($b) => collect($b)->pluck('id')->all() === [$this->b]));
        $this->get("/customer/faktur/$faktur")->assertNotFound();
        $this->get('/analitik/settlement')->assertInertia(fn (Assert $p) => $p->where('cabang', $this->b));
        $this->actingAs($ownerA)->get("/customer/faktur/$faktur")->assertOk();
        $this->actingAs($this->owner)->get('/analitik/keuangan')->assertInertia(fn (Assert $p) => $p->where('cabang', null)->where('kpi.0.1', 200000));
    }

    public function test_keuangan_pembayaran_diskon_dan_perjam(): void
    {
        $this->jual($this->layanan(), 200000);
        $this->jual($this->layanan(), 200000, $this->qris);

        $this->get('/analitik/keuangan')->assertInertia(fn (Assert $p) => $p->where('bagian.0.data.rows.0', fn ($r) => $r['label'] === 'Penjualan kotor' && $r['nilai'] === 400000)->where('bagian.1.data.rows.0', fn ($r) => $r['faktur'] === 2 && $r['kotor'] === 400000 && $r['total'] === 400000 && $r['tgl'] === '2026-11-26'));
        $this->get('/analitik/pembayaran')->assertInertia(fn (Assert $p) => $p->where('kpi.0.1', 400000)->where('bagian.0.data.rows.0.jenis', 'Tunai'));
        $this->get('/analitik/perjam')->assertInertia(fn (Assert $p) => $p->where('bagian.0.data.rows.0', fn ($r) => $r['jam'] === '10.00 - 10.59' && $r['faktur'] === 2));
        $this->get('/analitik/diskon')->assertInertia(fn (Assert $p) => $p->where('kpi.1.1', 0)->where('bagian.0.data.total', 0));
    }

    // Rumus Zenwel: bersih = kotor - diskon - refund; refund = faktur void yang di-refund (bukan void biasa)
    public function test_penjualan_berdasarkan_item_dengan_refund(): void
    {
        $this->jual($this->layanan(), 200000);
        $refund = $this->jual($this->layanan(), 200000);
        DB::table('sales')->where('id', $refund)->update(['status' => 'void', 'refund_status' => 'refunded']);
        $void = $this->jual($this->layanan(), 200000);
        DB::table('sales')->where('id', $void)->update(['status' => 'void']);   // void tanpa refund: tidak ikut

        $this->get('/analitik/byitem')->assertInertia(fn (Assert $p) => $p->where('bagian.0.data.rows.0', fn ($r) => $r['n'] === 2 && $r['kotor'] === 400000 && $r['refund'] === -200000
            && $r['bersih'] === 200000 && $r['total'] === 200000)->where('bagian.0.total_row', fn ($r) => $r['total'] === 200000));
        $this->get('/analitik/refund')->assertInertia(fn (Assert $p) => $p->where('kpi.0.1', 1)->where('bagian.0.data.rows.0.amount', 200000));
    }

    public function test_tip_belum_lunas_jam_kerja_dan_poin(): void
    {
        $ok = $this->jual($this->layanan(), 200000);
        DB::table('sale_tips')->insert(['sale_id' => $ok, 'therapist_id' => $this->aya, 'amount' => 15000]);
        DB::table('sales')->where('id', $ok)->update(['tip_total' => 15000]);
        $belum = $this->jual($this->layanan(), 200000);
        DB::table('sales')->where('id', $belum)->update(['status' => 'unpaid']);
        DB::table('point_ledger')->insert(['customer_id' => $this->cust, 'type' => 'earn', 'points' => 300, 'sale_id' => $ok, 'created_at' => now()]);
        DB::table('zenwel_points')->insert(['customer_id' => $this->cust, 'status' => 'earned', 'points' => 50, 'occurred_at' => now()]);

        $this->get('/analitik/komisiringkas')->assertForbidden();   // laporan komisi hanya Admin
        $this->actingAs($this->admin);
        $this->get('/analitik/tips')->assertInertia(fn (Assert $p) => $p->where('kpi.0.1', 15000)->where('bagian.0.total_row.amount', 15000));
        $this->get('/analitik/tipstaff')->assertInertia(fn (Assert $p) => $p->where('bagian.0.data.rows.0', fn ($r) => $r['nama'] === 'Aya' && $r['total'] === 15000));
        $this->get('/analitik/belumlunas')->assertInertia(fn (Assert $p) => $p->where('kpi.0.1', 1)->where('kpi.1.1', 200000)->where('bagian.0.data.rows.0.status', 'Belum lunas'));
        $this->get('/analitik/jamkerja?dari=2026-11-26&sampai=2026-11-26')->assertInertia(fn (Assert $p) => $p->where('kpi.0.1', 1)->where('bagian.0.data.rows.0.durasi', '23 jam 59 mnt'));
        $this->get('/analitik/poinbisa')->assertInertia(fn (Assert $p) => $p->where('kpi.0.1', 350)->where('kpi.1.1', 2));
    }

    public function test_performa_produk_percs_dan_void(): void
    {
        $this->jual($this->layanan(), 200000);
        $this->jual(['type' => 'product', 'product_id' => $this->produk, 'qty' => 2], 100000);
        $void = $this->jual($this->layanan(), 200000);
        DB::table('sales')->where('id', $void)->update(['status' => 'void']);

        $this->get('/analitik/performa')->assertInertia(fn (Assert $p) => $p->where('kpi.0.1', 1)->where('kpi.1.1', 200000)
            ->where('bagian.0.data.rows.0.nama', 'Balinese Massage')->where('bagian.1.data.rows.0.nama', 'Aya'));
        $this->get('/analitik/produk')->assertInertia(fn (Assert $p) => $p->where('bagian.0.data.rows.0', fn ($r) => $r['nama'] === 'Body Lotion' && $r['n'] === 2 && $r['bersih'] === 100000 && $r['stok'] === 48));
        $this->get('/analitik/percs')->assertInertia(fn (Assert $p) => $p->where('bagian.0.data.rows.0', fn ($r) => $r['faktur'] === 2 && $r['total'] === 300000));
        $this->get('/analitik/void')->assertInertia(fn (Assert $p) => $p->where('kpi.0.1', 1)->where('kpi.1.1', 200000)->where('bagian.0.data.total', 1));
        $this->get('/analitik/faktur')->assertInertia(fn (Assert $p) => $p->where('bagian.0.data.total', 3)->where('kpi.1.1', 1));   // void ikut daftar
    }

    public function test_stok_filter_status_dan_pergerakan(): void
    {
        $this->jual(['type' => 'product', 'product_id' => $this->produk, 'qty' => 46], 2300000);   // stok 50 -> 4, di bawah minimum 5
        $this->get('/analitik/stok')->assertInertia(fn (Assert $p) => $p->where('kpi.1.1', 1)->where('bagian.0.data.rows', fn ($r) => collect($r)->firstWhere('cabang', 'Kimaya A')['status'] === 'menipis'));
        $this->get('/analitik/stok?filter=aman')->assertInertia(fn (Assert $p) => $p->where('bagian.0.data.rows', fn ($r) => collect($r)->every(fn ($x) => $x['status'] === 'aman')));
        $this->get('/analitik/gerak?filter=sale')->assertInertia(fn (Assert $p) => $p->where('bagian.0.data.total', 1)->where('bagian.0.data.rows.0.jumlah', '-46 pcs'));
        $this->get('/analitik/konsumsi')->assertInertia(fn (Assert $p) => $p->where('bagian.0.data.rows.0.terpakai', 46));
    }

    public function test_voucher_dan_koreksi(): void
    {
        $tpl = DB::table('voucher_templates')->insertGetId(['name' => 'Gift 200K', 'type' => 'nominal', 'value' => 200000, 'sell_price' => 200000, 'validity_mode' => 'days', 'validity_days' => 90, 'all_branches' => true, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->jual(['type' => 'voucher', 'voucher_id' => $tpl, 'qty' => 1], 200000);
        $kode = DB::table('voucher_codes')->value('code');
        $this->post('/kasir/bayar', ['customer_id' => $this->cust, 'items' => [$this->layanan()], 'payments' => [['method_id' => (int) DB::table('payment_methods')->where('type', 'voucher')->value('id'), 'code' => $kode]]])->assertSessionDoesntHaveErrors();

        $this->actingAs($this->admin);
        $this->get('/analitik/vjual')->assertInertia(fn (Assert $p) => $p->where('kpi.0.1', 1)->where('kpi.1.1', 200000)->where('bagian.0.data.rows.0.code', $kode));
        $this->get('/analitik/vtukar')->assertInertia(fn (Assert $p) => $p->where('kpi.0.1', 1)->where('kpi.1.1', 200000)->where('bagian.0.data.rows.0.code', $kode));
        $this->get('/analitik/vsaldo')->assertInertia(fn (Assert $p) => $p->where('kpi.0.1', 0));   // satu-satunya kode sudah terpakai

        $sale = (int) DB::table('sales')->min('id');
        $item = (int) DB::table('sale_items')->where('sale_id', $sale)->value('id');
        $this->put("/customer/faktur/$sale/komisi/$item", ['therapist_id' => null, 'commission_amount' => 0, 'reason' => 'bukan layanan'])->assertNotFound();   // baris voucher tidak berkomisi, tidak bisa dikoreksi
    }

    public function test_ringkasan_katalog_dibanding_periode_sebelumnya(): void
    {
        $this->jual($this->layanan(), 200000);
        $lalu = $this->jual($this->layanan(), 200000);
        DB::table('sales')->where('id', $lalu)->update(['sold_at' => '2026-11-10 03:00:00']);   // 16 hari lalu: ada di periode pembanding

        $this->actingAs($this->admin)->get('/analitik?dari=2026-11-17&sampai=2026-11-26')->assertInertia(fn (Assert $p) => $p
            ->where('kpi.bersih.nilai', 200000)->where('kpi.bersih.pct', 0)->where('kpi.faktur.nilai', 1)->where('kpi.rata.nilai', 200000)
            ->has('katalog.Keuangan', 9));
        $this->get('/analitik?dari=2026-11-01&sampai=2026-11-09')->assertInertia(fn (Assert $p) => $p->where('kpi.bersih.nilai', 0)->where('kpi.bersih.pct', null));   // pembanding kosong
    }

    public function test_ekspor_csv_isi_dan_zona_waktu(): void
    {
        $sale = $this->jual($this->layanan(), 200000);
        $inv = DB::table('sales')->where('id', $sale)->value('invoice_no');
        $csv = str_replace('"', '', $this->actingAs($this->admin)->get('/analitik/rentang/ekspor?dari=2026-11-01&sampai=2026-11-30')->assertDownload('rentang-2026-11-01-2026-11-30.csv')->streamedContent());
        $this->assertStringStartsWith("\xEF\xBB\xBFLaporan rentang tanggal - Daftar faktur\nFaktur;Tanggal;Customer;No HP;Cabang;Metode;Total", $csv);
        $this->assertStringContainsString("$inv;2026-11-26 10:00;Sari Test;0812 3456 7890;Kimaya A;Tunai;200000", $csv);   // HP berspasi = teks di Excel
    }

    public function test_saldo_poin_dengan_riwayat_member_terpilih(): void
    {
        $lain = DB::table('customers')->insertGetId(['name' => 'Budi Test', 'phone' => '6281234567891', 'member_id' => 'MC-AAA-00002', 'member_since' => now(), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('customers')->where('id', $this->cust)->update(['member_id' => 'MC-AAA-00001', 'member_since' => now()]);
        DB::table('point_ledger')->insert([
            ['customer_id' => $this->cust, 'type' => 'migration', 'points' => 500, 'note' => 'Saldo dari Zenwel', 'created_at' => '2026-11-01 03:00:00'],
            ['customer_id' => $this->cust, 'type' => 'redeem', 'points' => -250, 'note' => null, 'created_at' => '2026-11-10 03:00:00'],
            ['customer_id' => $lain, 'type' => 'earn', 'points' => 100, 'note' => null, 'created_at' => '2026-11-12 03:00:00'],
        ]);

        // bawaan: member saldo terbesar (Sari, 250) dengan saldo berjalan di tiap baris riwayat, terbaru di atas
        $this->actingAs($this->admin)->get('/analitik/saldopoin')->assertInertia(fn (Assert $p) => $p
            ->where('kpi.0.1', 350)->where('kpi.2.1', -250)->where('bagian.0.terpilih', $this->cust)
            ->where('bagian.0.data.rows.0.nama', 'Sari Test')->where('bagian.0.data.rows.0.rupiah', 5000)
            ->where('bagian.1.data.rows.0', fn ($r) => $r['type'] === 'redeem' && $r['points'] === -250 && $r['saldo'] === 250)
            ->where('bagian.1.data.rows.1', fn ($r) => $r['note'] === 'Saldo dari Zenwel' && $r['saldo'] === 500));
        // ?member= memilih member lain
        $this->get("/analitik/saldopoin?member=$lain")->assertInertia(fn (Assert $p) => $p->where('bagian.0.terpilih', $lain)->where('bagian.1.data.total', 1)->where('bagian.1.data.rows.0.saldo', 100));
    }

    public function test_performa_urutan_jumlah_dan_baris_total_tidak_masuk_csv(): void
    {
        $this->jual($this->layanan(), 200000);
        $this->actingAs($this->admin);
        $this->get('/analitik/performa?filter=jumlah')->assertInertia(fn (Assert $p) => $p->where('filter', 'jumlah')->where('bagian.0.tipe', 'bar')->where('bagian.0.data.rows.0.n', 1)->where('bagian.1.data.rows.0.cabang', 'Kimaya A'));
        $csv = $this->get('/analitik/harian/ekspor')->assertDownload()->streamedContent();
        $this->assertStringNotContainsString('Struk', $csv);   // kolom tombol tidak ikut ekspor
    }
}
