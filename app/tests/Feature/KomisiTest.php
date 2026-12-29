<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\Komisi;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

// Modul Komisi: aturan (prioritas, CRUD), snapshot saat transaksi, laporan per terapis dan CS, ekspor, koreksi per faktur.
// Komisi CS (seperti Kimaya Reserve): CS bertugas di kasir mendapat komisi penjualan voucher dan Magic Card.
// Cabang A: tanpa pajak/service supaya nilai gampang dihitung. Layanan 60 menit Rp200.000, produk Rp50.000.
class KomisiTest extends TestCase
{
    use RefreshDatabase;

    protected int $a;
    protected int $b;
    protected int $aya;
    protected int $bimo;
    protected int $cici;
    protected int $svc;
    protected int $v60;
    protected int $v90;
    protected int $produk;
    protected int $cust;
    protected User $cs;
    protected User $admin;
    protected User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-26 03:00:00');   // 10.00 WIB
        $this->a = DB::table('branches')->insertGetId(['code' => 'AAA', 'name' => 'Kimaya A', 'created_at' => now(), 'updated_at' => now()]);
        $this->b = DB::table('branches')->insertGetId(['code' => 'BBB', 'name' => 'Kimaya B', 'created_at' => now(), 'updated_at' => now()]);
        foreach ([['aya', $this->a], ['bimo', $this->a], ['cici', $this->b]] as [$n, $br]) {
            $this->$n = DB::table('therapists')->insertGetId(['branch_id' => $br, 'name' => ucfirst($n), 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
            foreach (range(1, 7) as $w) {
                DB::table('therapist_schedules')->insert(['therapist_id' => $this->$n, 'weekday' => $w, 'start_time' => '00:00', 'end_time' => '23:59']);
            }
        }
        $cat = DB::table('service_categories')->insertGetId(['name' => 'Massage', 'created_at' => now(), 'updated_at' => now()]);
        $this->svc = DB::table('services')->insertGetId(['branch_id' => $this->a, 'category_id' => $cat, 'name' => 'Balinese Massage', 'created_at' => now(), 'updated_at' => now()]);
        $this->v60 = DB::table('service_variants')->insertGetId(['service_id' => $this->svc, 'name' => 'Balinese 60', 'duration_min' => 60, 'base_price' => 200000, 'created_at' => now(), 'updated_at' => now()]);
        $this->v90 = DB::table('service_variants')->insertGetId(['service_id' => $this->svc, 'name' => 'Balinese 90', 'duration_min' => 90, 'base_price' => 300000, 'created_at' => now(), 'updated_at' => now()]);
        $this->produk = DB::table('products')->insertGetId(['sku' => 'P-1', 'name' => 'Body Lotion', 'unit' => 'pcs', 'price' => 50000, 'is_sellable' => true, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('product_stocks')->insert(['product_id' => $this->produk, 'branch_id' => $this->a, 'qty' => 50]);
        $this->cust = DB::table('customers')->insertGetId(['name' => 'Sari Test', 'phone' => '6281234567890', 'birth_date' => '1990-01-01', 'created_at' => now(), 'updated_at' => now()]);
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

    // Jual satu baris tunai pas; kembalikan id faktur
    // tiap penjualan layanan masuk Agenda; jam mulai digeser 2 jam supaya terapis yang sama tidak bentrok antar penjualan
    private int $urutJual = 0;

    protected function jual(array $baris, int $harga): int
    {
        $this->post('/kasir/bayar', ['jadwal' => now()->timezone('Asia/Jakarta')->addHours(2 * ++$this->urutJual)->format('Y-m-d\TH:i'), 'customer_id' => $this->cust, 'items' => [$baris], 'payments' => [['method_id' => (int) DB::table('payment_methods')->where('type', 'cash')->value('id'), 'amount' => $harga, 'tendered' => $harga]]])
            ->assertRedirect()->assertSessionDoesntHaveErrors();

        return (int) DB::table('sales')->max('id');
    }

    protected function layanan(int $terapis, ?int $varian = null, int $qty = 1): array
    {
        return ['type' => 'service', 'variant_id' => $varian ?? $this->v60, 'therapist_id' => $terapis, 'qty' => $qty];
    }

    protected function aturan(array $o): int
    {
        return DB::table('commission_rules')->insertGetId(array_merge(['scope' => 'service', 'type' => 'percent', 'value' => 5, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()], $o));
    }

    // ---------- akses

    public function test_akses_per_role(): void
    {
        // CS: boleh membuka laporan cabangnya (total saja), tidak boleh aturan, ekspor, dan mengubah aturan
        $this->get('/komisi')->assertOk();
        $this->get('/komisi/aturan')->assertForbidden();
        $this->get('/komisi/ekspor')->assertForbidden();
        $this->post('/komisi/aturan', [])->assertForbidden();
        $this->put('/komisi/aturan/1', ['scope' => 'membership', 'type' => 'fixed', 'value' => 1])->assertForbidden();

        $this->actingAs($this->owner);                                      // Owner hanya memantau lewat Analitik (Laporan komisi), bukan menu Komisi
        $this->get('/komisi')->assertForbidden();
        $this->get('/komisi/aturan')->assertForbidden();
        $this->get('/komisi/ekspor')->assertForbidden();
        $this->post('/komisi/aturan', [])->assertForbidden();

        $this->actingAs($this->admin);
        $this->get('/komisi')->assertOk();
        $this->post('/komisi/aturan', [])->assertSessionHasErrors('scope');
    }

    // ---------- aturan dan prioritas

    public function test_prioritas_paling_spesifik_menang(): void
    {
        DB::table('commission_rules')->delete();
        $this->aturan(['value' => 5]);
        $this->assertSame([10000, '5%'], Komisi::hitung('service', $this->v60, $this->aya, 1, 200000));

        $this->aturan(['item_id' => $this->v60, 'value' => 8]);            // item
        $this->assertSame([16000, '8%'], Komisi::hitung('service', $this->v60, $this->aya, 1, 200000));
        $this->assertSame([15000, '5%'], Komisi::hitung('service', $this->v90, $this->aya, 1, 300000));   // varian lain tetap umum

        $this->aturan(['therapist_id' => $this->aya, 'value' => 6]);       // terapis mengalahkan item
        $this->assertSame([12000, '6%'], Komisi::hitung('service', $this->v60, $this->aya, 1, 200000));
        $this->assertSame([16000, '8%'], Komisi::hitung('service', $this->v60, $this->bimo, 1, 200000));   // terapis lain tidak terpengaruh

        $this->aturan(['therapist_id' => $this->aya, 'item_id' => $this->v60, 'value' => 10]);   // terapis + item paling kuat
        $this->assertSame([20000, '10%'], Komisi::hitung('service', $this->v60, $this->aya, 1, 200000));
    }

    public function test_nominal_dikali_qty_dan_tanpa_aturan_nol(): void
    {
        DB::table('commission_rules')->delete();
        $this->assertSame([0, null], Komisi::hitung('service', $this->v60, $this->aya, 1, 200000));
        $this->aturan(['scope' => 'product', 'type' => 'fixed', 'value' => 5000]);
        $this->assertSame([10000, 'Rp 5.000/unit'], Komisi::hitung('product', $this->produk, $this->aya, 2, 100000));
        $this->aturan(['therapist_id' => $this->aya, 'value' => 0]);       // nilai 0 sengaja: terapis ini tanpa komisi
        $this->assertSame([0, '0%'], Komisi::hitung('service', $this->v60, $this->aya, 1, 200000));
    }

    public function test_snapshot_tidak_berubah_saat_aturan_diubah(): void
    {
        $sale = $this->jual($this->layanan($this->aya), 200000);
        $i = DB::table('sale_items')->where('sale_id', $sale)->first();
        $this->assertSame([10000, '5%'], [(int) $i->commission_amount, $i->commission_label]);

        DB::table('commission_rules')->where('scope', 'service')->update(['value' => 20]);
        $this->assertSame(10000, (int) DB::table('sale_items')->where('sale_id', $sale)->value('commission_amount'));
        $this->assertSame(40000, Komisi::hitung('service', $this->v60, $this->aya, 1, 200000)[0]);
    }

    public function test_crud_aturan_dan_audit(): void
    {
        $this->actingAs($this->admin);
        $this->post('/komisi/aturan', ['scope' => 'service', 'therapist_id' => $this->aya, 'item_id' => $this->v60, 'type' => 'percent', 'value' => 10])->assertSessionDoesntHaveErrors();
        $id = (int) DB::table('commission_rules')->max('id');
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'komisi.aturan_tambah')->count());

        // kombinasi yang sama ditolak, kombinasi lain boleh
        $this->post('/komisi/aturan', ['scope' => 'service', 'therapist_id' => $this->aya, 'item_id' => $this->v60, 'type' => 'fixed', 'value' => 1000])->assertSessionHasErrors('item_id');
        $this->post('/komisi/aturan', ['scope' => 'service', 'therapist_id' => $this->bimo, 'item_id' => $this->v60, 'type' => 'fixed', 'value' => 1000])->assertSessionDoesntHaveErrors();

        $this->put("/komisi/aturan/$id", ['scope' => 'service', 'therapist_id' => $this->aya, 'item_id' => $this->v60, 'type' => 'percent', 'value' => 12])->assertSessionDoesntHaveErrors();
        $this->assertSame(12, (int) DB::table('commission_rules')->where('id', $id)->value('value'));
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'komisi.aturan_ubah')->count());

        // tidak ada hapus (seperti Kimaya Reserve): nonaktifkan + catatan; kombinasi yang sama boleh dibuat lagi setelah yang lama nonaktif
        $this->delete("/komisi/aturan/$id")->assertStatus(405);
        $this->put("/komisi/aturan/$id", ['scope' => 'service', 'therapist_id' => $this->aya, 'item_id' => $this->v60, 'type' => 'percent', 'value' => 12, 'is_active' => false, 'note' => 'Promo selesai'])->assertSessionDoesntHaveErrors();
        $r = DB::table('commission_rules')->find($id);
        $this->assertSame([0, 'Promo selesai'], [(int) $r->is_active, $r->note]);
        $this->assertSame(10000, Komisi::hitung('service', $this->v60, $this->aya, 1, 200000)[0]);   // aturan nonaktif tidak dipakai, kembali ke umum 5%
        $this->post('/komisi/aturan', ['scope' => 'service', 'therapist_id' => $this->aya, 'item_id' => $this->v60, 'type' => 'percent', 'value' => 7])->assertSessionDoesntHaveErrors();
        // mengaktifkan lagi aturan lama sekarang bentrok dengan yang baru
        $this->put("/komisi/aturan/$id", ['scope' => 'service', 'therapist_id' => $this->aya, 'item_id' => $this->v60, 'type' => 'percent', 'value' => 12, 'is_active' => true])->assertSessionHasErrors('item_id');
        $this->put('/komisi/aturan/99999', ['scope' => 'service', 'type' => 'percent', 'value' => 1])->assertNotFound();
    }

    public function test_aturan_magic_card_di_daftar_aturan_untuk_cs(): void
    {
        $this->actingAs($this->admin);
        $mc = (int) DB::table('commission_rules')->where('scope', 'membership')->value('id');
        $this->get('/komisi/aturan')->assertInertia(fn (Assert $p) => $p->where('rules.rows', fn ($r) => collect($r)->contains(fn ($x) => $x['scope'] === 'membership' && (int) $x['value'] === 20000)));

        // terapis/item dibuang (penerimanya CS bertugas); aturan Magic Card aktif kedua ditolak
        $this->put("/komisi/aturan/$mc", ['scope' => 'membership', 'therapist_id' => $this->aya, 'item_id' => $this->v60, 'type' => 'fixed', 'value' => 25000, 'is_active' => true, 'note' => 'naik'])->assertSessionDoesntHaveErrors();
        $r = DB::table('commission_rules')->find($mc);
        $this->assertSame([null, null, 25000, 'naik'], [$r->therapist_id, $r->item_id, (int) $r->value, $r->note]);
        $this->post('/komisi/aturan', ['scope' => 'membership', 'type' => 'fixed', 'value' => 1000])->assertSessionHasErrors('item_id');
        $this->assertSame([25000, 'Rp 25.000/unit'], Komisi::cs('membership', null, 1, 100000));

        // nonaktif = Magic Card tanpa komisi CS
        $this->put("/komisi/aturan/$mc", ['scope' => 'membership', 'type' => 'fixed', 'value' => 25000, 'is_active' => false])->assertSessionDoesntHaveErrors();
        $this->assertSame([0, null], Komisi::cs('membership', null, 1, 100000));
        $this->assertSame([0, null], Komisi::cs('voucher', null, 1, 100000));   // voucher tanpa centang di template
    }

    public function test_validasi_aturan(): void
    {
        $this->actingAs($this->admin);
        $this->post('/komisi/aturan', ['scope' => 'service', 'type' => 'percent', 'value' => 101])->assertSessionHasErrors('value');
        $this->post('/komisi/aturan', ['scope' => 'service', 'type' => 'fixed', 'value' => -1])->assertSessionHasErrors('value');
        $this->post('/komisi/aturan', ['scope' => 'service', 'type' => 'fixed', 'value' => 5000, 'item_id' => 99999])->assertSessionHasErrors('item_id');
        $this->post('/komisi/aturan', ['scope' => 'service', 'therapist_id' => 99999, 'type' => 'fixed', 'value' => 5000])->assertSessionHasErrors('therapist_id');
        $this->post('/komisi/aturan', ['scope' => 'xx', 'type' => 'fixed', 'value' => 5000])->assertSessionHasErrors('scope');

        // cakupan Voucher: satu aturan aktif untuk CS bertugas
        $this->post('/komisi/aturan', ['scope' => 'voucher', 'type' => 'fixed', 'value' => 1000])->assertSessionDoesntHaveErrors();
        $this->post('/komisi/aturan', ['scope' => 'voucher', 'type' => 'percent', 'value' => 2])->assertSessionHasErrors();
    }

    public function test_komisi_per_terapis_satu_cabang(): void
    {
        $this->aturan(['value' => 5]);
        $this->get('/komisi/terapis')->assertForbidden();
        $this->put('/komisi/terapis', ['cabang' => $this->a, 'persen' => [$this->aya => 8]])->assertForbidden();

        $this->actingAs($this->admin);
        $simpan = fn (array $persen) => $this->put('/komisi/terapis', ['cabang' => $this->a, 'persen' => $persen]);
        // cici milik cabang B: diabaikan walau ikut dikirim
        $simpan([$this->aya => 8, $this->bimo => null, $this->cici => 9])->assertRedirect()->assertSessionDoesntHaveErrors();
        $this->assertSame([8000, '8%'], Komisi::hitung('service', $this->v60, $this->aya, 1, 100000));
        $this->assertSame([5000, '5%'], Komisi::hitung('service', $this->v60, $this->bimo, 1, 100000));
        $this->assertSame([5000, '5%'], Komisi::hitung('service', $this->v60, $this->cici, 1, 100000));
        $this->get("/komisi/terapis?cabang={$this->a}")->assertInertia(fn (Assert $p) => $p->component('Komisi/Terapis')->has('terapis', 2)->where('terapis.0.value', 8)->where('terapis.1.value', null)->where('umum.value', 5));

        // ubah memakai aturan yang sama; 0% tetap aturan khusus, bukan "kosong"
        $simpan([$this->aya => 0, $this->bimo => 7]);
        $this->assertSame([0, '0%'], Komisi::hitung('service', $this->v60, $this->aya, 1, 100000));
        $this->assertSame(1, DB::table('commission_rules')->where('therapist_id', $this->aya)->count());

        // dikosongkan = kembali ke umum, aturannya dinonaktifkan; yang tidak dikirim tidak berubah
        $simpan([$this->aya => null]);
        $this->assertSame([5000, '5%'], Komisi::hitung('service', $this->v60, $this->aya, 1, 100000));
        $this->assertSame([7000, '7%'], Komisi::hitung('service', $this->v60, $this->bimo, 1, 100000));
        $this->assertSame(0, (int) DB::table('commission_rules')->where('therapist_id', $this->aya)->value('is_active'));

        // aturan nominal tidak ditimpa, persen di luar 0-100 ditolak
        DB::table('commission_rules')->where('therapist_id', $this->bimo)->update(['type' => 'fixed', 'value' => 10000]);
        $simpan([$this->bimo => 6]);
        $this->assertSame([10000, 'Rp 10.000/unit'], Komisi::hitung('service', $this->v60, $this->bimo, 1, 100000));
        $simpan([$this->aya => 101])->assertSessionHasErrors("persen.{$this->aya}");
    }

    public function test_daftar_aturan_prioritas_dan_cari(): void
    {
        $this->aturan(['therapist_id' => $this->aya, 'item_id' => $this->v60, 'value' => 10]);
        $this->actingAs($this->admin);
        $this->get('/komisi/aturan')->assertInertia(fn (Assert $p) => $p->where('rules.total', 3)->where('rules.rows.2.skor', 3)->where('rules.rows.2.therapist', 'Aya')->where('rules.rows.2.item_name', 'Balinese 60 - Kimaya A')->where('rules.rows.0.skor', 0));
        $this->get('/komisi/aturan?q=aya')->assertInertia(fn (Assert $p) => $p->where('rules.total', 1));
        $this->get('/komisi/aturan?q=balinese 60')->assertInertia(fn (Assert $p) => $p->where('rules.total', 1));
    }

    // ---------- laporan

    public function test_laporan_per_terapis_tanpa_faktur_void_dan_di_luar_periode(): void
    {
        $this->jual($this->layanan($this->aya), 200000);                 // Aya 10.000
        $this->jual($this->layanan($this->aya, $this->v90), 300000);     // Aya 15.000
        $this->jual($this->layanan($this->bimo), 200000);                // Bimo 10.000
        $void = $this->jual($this->layanan($this->bimo), 200000);        // dibatalkan di bawah
        DB::table('sales')->where('id', $void)->update(['status' => 'void']);
        $lama = $this->jual($this->layanan($this->bimo), 200000);        // bulan lalu
        DB::table('sales')->where('id', $lama)->update(['sold_at' => '2026-10-15 03:00:00']);

        $this->actingAs($this->admin);
        $this->get("/komisi?cabang={$this->a}&dari=2026-11-01&sampai=2026-11-26")->assertInertia(fn (Assert $p) => $p
            ->where('kpi', ['komisi' => 35000, 'omzet' => 700000, 'treatment' => 3, 'aktif' => 2])
            ->where('staf.rows.0.name', 'Aya')->where('staf.rows.0.komisi', 25000)->where('staf.rows.0.treatment', 2)->where('staf.rows.0.omzet', 500000)
            ->where('staf.rows.1.name', 'Bimo')->where('staf.rows.1.komisi', 10000)
            ->where('terpilih.name', 'Aya')->where('rincian.total', 2)->where('maks', 25000));

        // rincian terapis lain dan periode lain
        $this->get("/komisi?cabang={$this->a}&dari=2026-11-01&sampai=2026-11-26&staf={$this->bimo}")->assertInertia(fn (Assert $p) => $p->where('terpilih.name', 'Bimo')->where('rincian.total', 1));
        $this->get("/komisi?cabang={$this->a}&dari=2026-10-01&sampai=2026-10-31")->assertInertia(fn (Assert $p) => $p->where('kpi.komisi', 10000));
        // cabang lain hanya terapisnya sendiri; tanggal terbalik ditukar
        $this->get("/komisi?cabang={$this->b}&dari=2026-11-26&sampai=2026-11-01")->assertInertia(fn (Assert $p) => $p->where('dari', '2026-11-01')->where('kpi.komisi', 0)->where('staf.total', 1));
    }

    public function test_laporan_zona_wib_batas_hari(): void
    {
        // 25 Nov 18.00 UTC = 26 Nov 01.00 WIB: masuk periode 26 Nov saja
        $s = $this->jual($this->layanan($this->aya), 200000);
        DB::table('sales')->where('id', $s)->update(['sold_at' => '2026-11-25 18:00:00']);
        $this->actingAs($this->admin);
        $this->get("/komisi?cabang={$this->a}&dari=2026-11-26&sampai=2026-11-26")->assertInertia(fn (Assert $p) => $p->where('kpi.komisi', 10000));
        $this->get("/komisi?cabang={$this->a}&dari=2026-11-25&sampai=2026-11-25")->assertInertia(fn (Assert $p) => $p->where('kpi.komisi', 0));
    }

    public function test_produk_ikut_laporan_dan_bukan_treatment(): void
    {
        DB::table('commission_rules')->insert(['scope' => 'product', 'type' => 'fixed', 'value' => 5000, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->jual(['type' => 'product', 'product_id' => $this->produk, 'therapist_id' => $this->aya, 'qty' => 2], 100000);
        $this->actingAs($this->admin);
        $this->get("/komisi?cabang={$this->a}")->assertInertia(fn (Assert $p) => $p->where('kpi.komisi', 10000)->where('kpi.treatment', 0)->where('rincian.rows.0.item_type', 'product')->where('rincian.rows.0.commission_label', 'Rp 5.000/unit'));
    }

    // Aturan produk berpenerima CS: hanya CS bertugas yang dapat, terapis 0; produk lain tetap aturan terapis
    public function test_produk_dengan_penerima_cs(): void
    {
        $this->aturan(['scope' => 'product', 'type' => 'fixed', 'value' => 5000]);
        $lain = DB::table('products')->insertGetId(['sku' => 'P-2', 'name' => 'Aroma Oil', 'unit' => 'pcs', 'price' => 50000, 'is_sellable' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($this->admin);
        $this->post('/komisi/aturan', ['scope' => 'product', 'recipient' => 'cs', 'therapist_id' => $this->aya, 'item_id' => $this->produk, 'type' => 'fixed', 'value' => 25000])->assertSessionDoesntHaveErrors();
        $r = DB::table('commission_rules')->orderByDesc('id')->first();
        $this->assertSame(['cs', null], [$r->recipient, $r->therapist_id]);   // terapis diabaikan untuk penerima CS
        $this->post('/komisi/aturan', ['scope' => 'product', 'recipient' => 'cs', 'item_id' => $this->produk, 'type' => 'fixed', 'value' => 1])->assertSessionHasErrors('item_id');   // duplikat

        // beberapa produk dicentang = satu aturan per produk; satu bentrok = tidak ada yang tersimpan
        $ketiga = DB::table('products')->insertGetId(['sku' => 'P-3', 'name' => 'Body Scrub', 'unit' => 'pcs', 'price' => 50000, 'is_sellable' => true, 'created_at' => now(), 'updated_at' => now()]);
        $n = DB::table('commission_rules')->count();
        $this->post('/komisi/aturan', ['scope' => 'product', 'recipient' => 'cs', 'item_ids' => [$ketiga, $this->produk], 'type' => 'fixed', 'value' => 25000])->assertSessionHasErrors(['item_id' => 'Body Lotion: sudah ada aturan aktif untuk kombinasi cakupan, penerima, terapis, dan item ini. Ubah atau nonaktifkan aturan yang lama.']);
        $this->assertSame($n, DB::table('commission_rules')->count());
        $this->post('/komisi/aturan', ['scope' => 'product', 'recipient' => 'cs', 'item_ids' => [$ketiga, $ketiga], 'type' => 'fixed', 'value' => 25000])->assertSessionDoesntHaveErrors();
        $this->assertSame($n + 1, DB::table('commission_rules')->count());   // centang ganda dihitung sekali

        $this->actingAs($this->cs);
        $sale = $this->jual(['type' => 'product', 'product_id' => $this->produk, 'therapist_id' => $this->aya, 'qty' => 2], 100000);
        $i = DB::table('sale_items')->where('sale_id', $sale)->first();
        $this->assertSame([0, 50000, 'Rp 25.000/unit'], [(int) $i->commission_amount, (int) $i->cs_commission_amount, $i->cs_commission_label]);
        $sale = $this->jual(['type' => 'product', 'product_id' => $lain, 'therapist_id' => $this->aya, 'qty' => 1], 50000);
        $i = DB::table('sale_items')->where('sale_id', $sale)->first();
        $this->assertSame([5000, 0], [(int) $i->commission_amount, (int) $i->cs_commission_amount]);

        $this->actingAs($this->admin);
        $this->get("/komisi?cabang={$this->a}&peran=cs")->assertInertia(fn (Assert $p) => $p->where('kpi.komisi', 50000));
        $this->get("/komisi?cabang={$this->a}")->assertInertia(fn (Assert $p) => $p->where('kpi.komisi', 5000));
    }

    public function test_ekspor_csv(): void
    {
        $sale = $this->jual($this->layanan($this->aya), 200000);
        $inv = DB::table('sales')->where('id', $sale)->value('invoice_no');
        $this->actingAs($this->admin);
        $r = $this->get("/komisi/ekspor?cabang={$this->a}&dari=2026-11-01&sampai=2026-11-30");
        $r->assertOk()->assertDownload('komisi-terapis-AAA-2026-11-01-2026-11-30.csv');
        $csv = str_replace('"', '', $r->streamedContent());   // fputcsv memberi kutip pada isi yang berspasi
        $this->assertStringStartsWith("\xEF\xBB\xBFTanggal (WIB);Invoice;Terapis", $csv);
        $this->assertStringContainsString("2026-11-26 10:00;$inv;Aya;Balinese Massage 60 menit;service;1;200000;5%;10000;", $csv);
    }

    // ---------- komisi CS (voucher dan Magic Card)

    protected function staf(string $nama, int $cabang, string $kategori = 'cs'): int
    {
        return DB::table('therapists')->insertGetId(['branch_id' => $cabang, 'category' => $kategori, 'name' => $nama, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
    }

    protected function voucherJual(int $harga, array $o = []): int
    {
        return DB::table('voucher_templates')->insertGetId(array_merge(['name' => 'Voucher '.$harga.' '.uniqid(), 'type' => 'nominal', 'value' => $harga, 'sell_price' => $harga, 'validity_mode' => 'days', 'validity_days' => 90, 'all_branches' => true, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()], $o));
    }

    protected function bayar(array $items, int $total, ?int $cs)
    {
        return $this->post('/kasir/bayar', ['customer_id' => $this->cust, 'cs_id' => $cs, 'items' => $items, 'payments' => [['method_id' => (int) DB::table('payment_methods')->where('type', 'cash')->value('id'), 'amount' => $total, 'tendered' => $total]]]);
    }

    public function test_cs_bertugas_wajib_di_semua_transaksi(): void
    {
        $item = ['type' => 'product', 'product_id' => $this->produk, 'qty' => 1];
        $this->bayar([$item], 50000, null)->assertSessionHasErrors(['cs_id' => 'Belum ada staf CS aktif di cabang ini. Tambahkan di menu Terapis & CS, tab CS.']);   // cabang tanpa CS: tidak bisa transaksi
        $this->assertSame(0, DB::table('sales')->count());

        $dewi = $this->staf('Dewi', $this->a);
        $lain = $this->staf('Lina', $this->b);
        $this->bayar([$item], 50000, null)->assertSessionHasErrors('cs_id');
        $this->bayar([$item], 50000, $lain)->assertSessionHasErrors('cs_id');      // CS cabang lain
        $this->bayar([$item], 50000, $this->aya)->assertSessionHasErrors('cs_id'); // terapis bukan CS
        $this->bayar([$item], 50000, $dewi)->assertSessionDoesntHaveErrors();
        $this->assertSame($dewi, (int) DB::table('sales')->orderByDesc('id')->value('cs_id'));

        // staf CS tidak boleh dipilih sebagai terapis layanan
        $this->bayar([$this->layanan($dewi)], 200000, $dewi)->assertSessionHasErrors('items.0.therapist_id');
    }

    public function test_komisi_cs_voucher_dicentang_dan_magic_card(): void
    {
        $dewi = $this->staf('Dewi', $this->a);
        $umum = $this->voucherJual(100000);
        $khusus = $this->voucherJual(200000, ['cs_commission' => true]);
        $persen = $this->voucherJual(300000, ['cs_commission' => true]);
        // nilai dari aturan cakupan Voucher di menu Komisi (untuk CS bertugas, tanpa terapis/item)
        $this->actingAs($this->admin);
        $this->post('/komisi/aturan', ['scope' => 'voucher', 'therapist_id' => $this->aya, 'item_id' => 5, 'type' => 'fixed', 'value' => 7500])->assertSessionDoesntHaveErrors();
        $aturan = DB::table('commission_rules')->where('scope', 'voucher')->first();
        $this->assertSame([null, null], [$aturan->therapist_id, $aturan->item_id]);
        $this->actingAs($this->cs);

        // voucher tanpa centang "Beri komisi CS" = tanpa komisi; yang dicentang memakai aturan Voucher
        $this->bayar([['type' => 'voucher', 'voucher_id' => $umum, 'qty' => 1], ['type' => 'voucher', 'voucher_id' => $khusus, 'qty' => 2]], 500000, $dewi)->assertSessionDoesntHaveErrors();
        $baris = DB::table('sale_items')->orderBy('id')->get(['cs_commission_amount', 'cs_commission_label', 'commission_amount', 'therapist_id']);
        $this->assertSame([[0, null], [15000, 'Rp 7.500/unit']], $baris->map(fn ($b) => [(int) $b->cs_commission_amount, $b->cs_commission_label])->all());

        // aturan diubah ke 2%: transaksi baru ikut, transaksi lama tetap (snapshot)
        DB::table('commission_rules')->where('id', $aturan->id)->update(['type' => 'percent', 'value' => 2]);
        $this->bayar([['type' => 'voucher', 'voucher_id' => $umum, 'qty' => 1], ['type' => 'voucher', 'voucher_id' => $persen, 'qty' => 1]], 400000, $dewi)->assertSessionDoesntHaveErrors();
        $sale = (int) DB::table('sales')->max('id');
        $this->assertSame([0, 6000], DB::table('sale_items')->where('sale_id', $sale)->orderBy('id')->pluck('cs_commission_amount')->map(fn ($x) => (int) $x)->all());   // 2% dari harga jual 300.000

        // Magic Card: komisi ke CS bertugas (aturan bawaan Rp20.000), bukan ke terapis
        $this->bayar([['type' => 'membership', 'therapist_id' => $this->aya]], 100000, $dewi)->assertSessionDoesntHaveErrors();
        $mc = DB::table('sale_items')->where('item_type', 'membership')->first();
        $this->assertSame([20000, 0, null], [(int) $mc->cs_commission_amount, (int) $mc->commission_amount, $mc->therapist_id]);

        // laporan CS (admin): voucher + Magic Card, void tidak dihitung
        $void = $this->bayar([['type' => 'voucher', 'voucher_id' => $khusus, 'qty' => 1]], 200000, $dewi);
        DB::table('sales')->where('id', DB::table('sales')->max('id'))->update(['status' => 'void']);
        $this->actingAs($this->admin);
        $this->get("/komisi?cabang={$this->a}&peran=cs")->assertInertia(fn (Assert $p) => $p
            ->where('peran', 'cs')->where('kpi', ['komisi' => 41000, 'omzet' => 1000000, 'voucher' => 5, 'member' => 1])
            ->where('staf.rows.0.name', 'Dewi')->where('staf.rows.0.komisi', 41000)->where('terpilih.name', 'Dewi')->where('rincian.total', 5));
        // tab Terapis tidak memuat staf CS
        $this->get("/komisi?cabang={$this->a}")->assertInertia(fn (Assert $p) => $p->where('staf.rows', fn ($r) => ! collect($r)->pluck('name')->contains('Dewi')));
        $r = $this->get("/komisi/ekspor?cabang={$this->a}&peran=cs&dari=2026-11-01&sampai=2026-11-30");
        $r->assertDownload('komisi-cs-AAA-2026-11-01-2026-11-30.csv');
        $this->assertStringContainsString(';CS;', str_replace('"', '', $r->streamedContent()));
    }

    public function test_cs_hanya_melihat_total_komisi_cabangnya(): void
    {
        $dewi = $this->staf('Dewi', $this->a);
        $this->jual($this->layanan($this->aya), 200000);   // CS bertugas = Dewi (layanan tanpa komisi CS)
        $this->staf('Lina', $this->b);
        $this->bayar([['type' => 'membership']], 100000, $dewi)->assertSessionDoesntHaveErrors();

        $this->get("/komisi?cabang={$this->b}")->assertInertia(fn (Assert $p) => $p
            ->where('cabang', $this->a)->where('kpi', ['komisi' => 10000])->where('terpilih', null)->where('rincian.total', 0)
            ->where('staf.rows.0', fn ($r) => collect($r)->keys()->sort()->values()->all() === ['branch', 'id', 'is_active', 'komisi', 'name']));
        $this->get('/komisi?peran=cs')->assertInertia(fn (Assert $p) => $p->where('kpi', ['komisi' => 20000])->where('staf.total', 1)->where('staf.rows.0.name', 'Dewi'));
    }

    public function test_void_menampilkan_komisi_cs_yang_batal(): void
    {
        $dewi = $this->staf('Dewi', $this->a);
        $this->bayar([['type' => 'membership']], 100000, $dewi)->assertSessionDoesntHaveErrors();
        $this->assertContains('Komisi CS Dewi Rp 20.000 dibatalkan', \App\Support\Penjualan::dampakVoid((int) DB::table('sales')->max('id')));
    }

    // ---------- koreksi per faktur

    protected function koreksi(int $sale, array $body, ?int $item = null)
    {
        $item ??= (int) DB::table('sale_items')->where('sale_id', $sale)->value('id');

        return $this->put("/customer/faktur/$sale/komisi/$item", $body);
    }

    public function test_koreksi_ganti_terapis_dan_nilai_tercatat_audit(): void
    {
        $sale = $this->jual($this->layanan($this->aya), 200000);
        $this->actingAs($this->admin);
        $this->koreksi($sale, ['therapist_id' => $this->bimo, 'commission_amount' => 12000, 'reason' => 'Salah pilih terapis'])->assertSessionDoesntHaveErrors();

        $i = DB::table('sale_items')->where('sale_id', $sale)->first();
        $this->assertSame([$this->bimo, 12000, 1], [(int) $i->therapist_id, (int) $i->commission_amount, (int) $i->commission_corrected]);
        $a = DB::table('audit_logs')->where('action', 'komisi.koreksi')->first();
        $this->assertEquals(['terapis' => $this->aya, 'komisi' => 10000], json_decode($a->old_values, true));
        $this->assertSame('Salah pilih terapis', json_decode($a->new_values, true)['alasan']);

        // laporan memakai nilai koreksi dan menandainya
        $this->actingAs($this->admin);
        $this->get("/komisi?cabang={$this->a}")->assertInertia(fn (Assert $p) => $p->where('terpilih.name', 'Bimo')->where('terpilih.komisi', 12000)->where('rincian.rows.0.commission_corrected', 1));
    }

    public function test_koreksi_validasi(): void
    {
        $sale = $this->jual($this->layanan($this->aya), 200000);
        $this->actingAs($this->admin);
        $this->koreksi($sale, ['therapist_id' => $this->aya, 'commission_amount' => 10000, 'reason' => 'sama saja'])->assertSessionHasErrors('commission_amount');   // tidak berubah
        $this->koreksi($sale, ['therapist_id' => $this->cici, 'commission_amount' => 5000, 'reason' => 'cabang lain'])->assertSessionHasErrors('therapist_id');
        $this->koreksi($sale, ['therapist_id' => null, 'commission_amount' => 5000, 'reason' => 'tanpa terapis'])->assertSessionHasErrors('therapist_id');
        $this->koreksi($sale, ['therapist_id' => $this->aya, 'commission_amount' => 5000])->assertSessionHasErrors('reason');
        $this->koreksi($sale, ['therapist_id' => $this->aya, 'commission_amount' => -5, 'reason' => 'negatif'])->assertSessionHasErrors('commission_amount');
        $this->koreksi($sale, ['therapist_id' => null, 'commission_amount' => 0, 'reason' => 'tanpa komisi'])->assertSessionDoesntHaveErrors();   // boleh dikosongkan
        $this->assertSame(0, (int) DB::table('sale_items')->where('sale_id', $sale)->value('commission_amount'));
    }

    public function test_koreksi_hanya_faktur_selesai_cabang_sendiri_dan_bukan_owner(): void
    {
        $sale = $this->jual($this->layanan($this->aya), 200000);
        $item = (int) DB::table('sale_items')->where('sale_id', $sale)->value('id');

        $this->actingAs($this->owner);
        $this->koreksi($sale, ['therapist_id' => $this->bimo, 'commission_amount' => 1, 'reason' => 'owner'], $item)->assertForbidden();

        $this->actingAs(User::factory()->create(['role' => 'cs', 'branch_id' => $this->b]));
        $this->koreksi($sale, ['therapist_id' => $this->cici, 'commission_amount' => 1, 'reason' => 'cabang lain'], $item)->assertForbidden();   // CS tidak boleh koreksi komisi sama sekali

        $this->actingAs($this->admin);
        $this->koreksi($sale, ['therapist_id' => $this->aya, 'commission_amount' => 1, 'reason' => 'item bukan milik faktur'], $item + 999)->assertNotFound();
        DB::table('sales')->where('id', $sale)->update(['status' => 'void']);
        $this->koreksi($sale, ['therapist_id' => $this->aya, 'commission_amount' => 1, 'reason' => 'faktur void'], $item)->assertSessionHasErrors('commission_amount');
        $this->assertSame(10000, (int) DB::table('sale_items')->where('id', $item)->value('commission_amount'));
    }

    public function test_faktur_menyediakan_terapis_cabang_untuk_koreksi(): void
    {
        $sale = $this->jual($this->layanan($this->aya), 200000);
        $this->actingAs($this->admin);
        $this->get("/customer/faktur/$sale")->assertInertia(fn (Assert $p) => $p->where('terapisCabang', fn ($t) => collect($t)->pluck('name')->all() === ['Aya', 'Bimo']));
    }

    // Keputusan 27 Nov: CS tidak boleh melihat nilai, persen, atau aturan komisi. Dibuang di server, bukan hanya disembunyikan di layar.
    public function test_cs_tidak_menerima_data_komisi_di_faktur(): void
    {
        $sale = $this->jual($this->layanan($this->aya), 200000);
        $this->actingAs($this->cs);
        $this->get("/customer/faktur/$sale")->assertOk()->assertInertia(fn (Assert $p) => $p
            ->where('komisi', [])->where('terapisCabang', fn ($t) => collect($t)->every(fn ($x) => array_keys((array) $x) === ['id', 'name']))   // nama terapis untuk Ganti terapis, tanpa data komisi
            ->missing('items.0.commission_amount')->missing('items.0.commission_label')->missing('items.0.commission_corrected'));

        $this->actingAs($this->admin);
        $this->get("/customer/faktur/$sale")->assertInertia(fn (Assert $p) => $p->where('items.0.commission_amount', 10000));
    }
}
