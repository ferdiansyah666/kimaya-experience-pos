<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\Jadwal;
use App\Support\Penjualan;
use App\Support\Poin;
use App\Support\Setting;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

// Mesin kasir (Support\Penjualan) lewat HTTP: harga, diskon, pajak, poin, stok, komisi, agenda.
// Cabang A: service charge 5%, pajak 10%, harga eksklusif. Layanan Rp200.000 (satu varian), produk Rp50.000.
class KasirTest extends TestCase
{
    use RefreshDatabase;

    protected int $a;
    protected int $b;
    protected int $aya;      // terapis cabang A
    protected int $cici;     // terapis cabang B
    protected int $v;        // varian layanan Rp200.000
    protected int $service;
    protected int $produk;   // dijual Rp50.000, stok awal 10
    protected int $bahan;    // bahan resep layanan, stok awal 100
    protected int $cust;     // bukan member
    protected int $member;   // member, lahir 1 Jan (jendela ulang tahun tidak aktif di 26 Nov)
    protected User $cs;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-26 03:00:00');   // 10.00 WIB
        $this->a = DB::table('branches')->insertGetId(['code' => 'AAA', 'name' => 'Kimaya A', 'tax_enabled' => true, 'tax_percent' => 10, 'service_enabled' => true, 'service_percent' => 5, 'created_at' => now(), 'updated_at' => now()]);
        $this->b = DB::table('branches')->insertGetId(['code' => 'BBB', 'name' => 'Kimaya B', 'created_at' => now(), 'updated_at' => now()]);
        $this->aya = DB::table('therapists')->insertGetId(['branch_id' => $this->a, 'name' => 'Aya', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->cici = DB::table('therapists')->insertGetId(['branch_id' => $this->b, 'name' => 'Cici', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        foreach ([$this->aya, $this->cici] as $t) {
            foreach (range(1, 7) as $w) {
                DB::table('therapist_schedules')->insert(['therapist_id' => $t, 'weekday' => $w, 'start_time' => '00:00', 'end_time' => '23:59']);
            }
        }
        $cat = DB::table('service_categories')->insertGetId(['name' => 'Massage', 'created_at' => now(), 'updated_at' => now()]);
        $this->service = DB::table('services')->insertGetId(['branch_id' => $this->a, 'category_id' => $cat, 'name' => 'Balinese Massage', 'created_at' => now(), 'updated_at' => now()]);
        $this->v = DB::table('service_variants')->insertGetId(['service_id' => $this->service, 'name' => 'Balinese 60', 'duration_min' => 60, 'base_price' => 200000, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('member_benefit_services')->insert(['service_id' => $this->service, 'variant_id' => null]);

        $this->produk = DB::table('products')->insertGetId(['sku' => 'P-1', 'name' => 'Body Lotion', 'unit' => 'pcs', 'price' => 50000, 'is_sellable' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->bahan = DB::table('products')->insertGetId(['sku' => 'B-1', 'name' => 'Minyak Pijat', 'unit' => 'ml', 'created_at' => now(), 'updated_at' => now()]);
        foreach ([[$this->produk, 10], [$this->bahan, 100]] as [$p, $q]) {
            DB::table('product_stocks')->insert(['product_id' => $p, 'branch_id' => $this->a, 'qty' => $q]);
        }
        DB::table('service_materials')->insert(['service_id' => $this->service, 'product_id' => $this->bahan, 'qty' => 5]);

        $this->cust = DB::table('customers')->insertGetId(['name' => 'Sari Test', 'phone' => '6281234567890', 'birth_date' => '1990-01-01', 'created_at' => now(), 'updated_at' => now()]);
        $this->member = DB::table('customers')->insertGetId(['name' => 'Mira Member', 'phone' => '6281200000001', 'birth_date' => '1990-01-01', 'member_id' => 'MC-AAA-00001', 'member_since' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $this->cs = User::factory()->create(['role' => 'cs', 'branch_id' => $this->a]);
        $this->actingAs($this->cs);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    protected function alasanBatal(): int
    {
        return (int) (DB::table('cancellation_reasons')->value('id') ?? DB::table('cancellation_reasons')->insertGetId(['name' => 'Lainnya', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]));
    }

    protected function metode(string $type): int
    {
        return (int) DB::table('payment_methods')->where('type', $type)->value('id');
    }

    protected function layanan(array $o = []): array
    {
        return array_merge(['type' => 'service', 'variant_id' => $this->v, 'therapist_id' => $this->aya, 'qty' => 1], $o);
    }

    // Pratinjau hasil hitung() lewat HTTP
    protected function hitung(array $body): array
    {
        return $this->postJson('/kasir/hitung', $body)->assertOk()->json();
    }

    // ---------- akses

    public function test_hanya_cs_boleh_masuk_kasir_admin_dan_owner_tidak(): void
    {
        $this->get('/kasir')->assertOk();
        $this->actingAs(User::factory()->create(['role' => 'admin']));   // Kasir khusus CS (keputusan 27 Nov)
        $this->get('/kasir')->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => 'owner']));
        $this->get('/kasir')->assertForbidden();
        $this->postJson('/kasir/hitung', ['items' => []])->assertForbidden();
    }

    public function test_admin_tidak_bisa_memakai_kasir_sama_sekali(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $this->get('/kasir')->assertForbidden();
        $this->post('/kasir/cabang', ['branch_id' => $this->a])->assertForbidden();
        $this->post('/kasir/hitung', ['items' => []])->assertForbidden();
        $this->post('/kasir/bayar', ['items' => [['type' => 'product', 'product_id' => $this->produk, 'qty' => 1]], 'payments' => []])->assertForbidden();
        $this->assertSame(0, DB::table('sales')->count());
    }

    public function test_cs_tidak_bisa_berganti_cabang(): void
    {
        $this->post('/kasir/cabang', ['branch_id' => $this->b])->assertForbidden();
    }

    // ---------- harga

    public function test_total_eksklusif_service_lalu_pajak(): void
    {
        // 200.000 + service 5% (10.000) = 210.000; pajak 10% = 21.000 -> 231.000
        $r = $this->hitung(['customer_id' => $this->cust, 'items' => [$this->layanan()]]);
        $this->assertSame(200000, $r['subtotal']);
        $this->assertSame(10000, $r['service_total']);
        $this->assertSame(21000, $r['tax_total']);
        $this->assertSame(231000, $r['grand_total']);
    }

    public function test_total_inklusif_tidak_mengubah_harga(): void
    {
        DB::table('branches')->where('id', $this->a)->update(['price_mode' => 'inclusive']);
        $r = $this->hitung(['customer_id' => $this->cust, 'items' => [$this->layanan()]]);
        $this->assertSame(200000, $r['grand_total']);
        $this->assertSame(200000, $r['service_total'] + $r['tax_total'] + (int) round(200000 / 1.05 / 1.1));
    }

    public function test_diskon_member_15_persen_dan_poin_dari_nilai_setelah_diskon(): void
    {
        // 200.000 - 30.000 = 170.000; service 8.500; pajak 10% dari 178.500 = 17.850 -> 196.350; poin 170
        $r = $this->hitung(['customer_id' => $this->member, 'items' => [$this->layanan(['discount' => ['kind' => 'member']])]]);
        $this->assertSame(30000, $r['discount_total']);
        $this->assertSame(196350, $r['grand_total']);
        $this->assertSame(170, $r['points_earned']);
    }

    public function test_non_member_tidak_dapat_diskon_atau_poin(): void
    {
        $this->postJson('/kasir/hitung', ['customer_id' => $this->cust, 'items' => [$this->layanan(['discount' => ['kind' => 'member']])]])->assertStatus(422);
        $this->assertSame(0, $this->hitung(['customer_id' => $this->cust, 'items' => [$this->layanan()]])['points_earned']);
    }

    public function test_diskon_member_tidak_bisa_digabung_diskon_lain(): void
    {
        $tipe = DB::table('discount_types')->insertGetId(['name' => 'Promo 10%', 'type' => 'percent', 'value' => 10, 'all_branches' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->postJson('/kasir/hitung', ['customer_id' => $this->member, 'items' => [$this->layanan(['discount' => ['kind' => 'member']]), $this->layanan(['discount' => ['kind' => 'preset', 'type_id' => $tipe]])]])->assertStatus(422);
        $this->postJson('/kasir/hitung', ['customer_id' => $this->member, 'items' => [$this->layanan(['discount' => ['kind' => 'member']])], 'trx' => ['kind' => 'preset', 'type_id' => $tipe]])->assertStatus(422);
    }

    public function test_diskon_manual_wajib_alasan_dan_diskon_transaksi_dibagi_proporsional(): void
    {
        $item = [$this->layanan(), ['type' => 'product', 'product_id' => $this->produk, 'qty' => 1]];
        $this->postJson('/kasir/hitung', ['customer_id' => $this->cust, 'items' => $item, 'trx' => ['kind' => 'manual', 'mode' => 'nominal', 'value' => 25000]])->assertStatus(422);

        $r = $this->hitung(['customer_id' => $this->cust, 'items' => $item, 'trx' => ['kind' => 'manual', 'mode' => 'nominal', 'value' => 25000, 'reason' => 'Komplain']]);
        $this->assertSame(25000, $r['discount_total']);
        $this->assertSame(25000, array_sum(array_column($r['lines'], 'discount')));   // pembagian tidak menyisakan rupiah
        $this->assertSame(225000, array_sum(array_column($r['lines'], 'net')));
    }

    public function test_layanan_wajib_terapis_dan_customer(): void
    {
        $r = $this->hitung(['customer_id' => $this->cust, 'items' => [$this->layanan(['therapist_id' => null])]]);
        $this->assertStringContainsString('terapis', implode(' ', $r['problems']));

        $r = $this->hitung(['items' => [$this->layanan()]]);
        $this->assertStringContainsString('customer', implode(' ', $r['problems']));

        // produk saja boleh tanpa customer (Umum)
        $r = $this->hitung(['items' => [['type' => 'product', 'product_id' => $this->produk, 'qty' => 2]]]);
        $this->assertStringNotContainsString('customer', implode(' ', $r['problems']));
    }

    public function test_terapis_cabang_lain_ditolak(): void
    {
        $this->postJson('/kasir/hitung', ['customer_id' => $this->cust, 'items' => [$this->layanan(['therapist_id' => $this->cici])]])->assertStatus(422);
    }

    public function test_layanan_dengan_banyak_bahan_wajib_pilih_satu_dan_hanya_itu_terpotong(): void
    {
        // layanan ini kini 3 bahan: Minyak Pijat 5 (dari setUp, tetap), Body Lotion 3 dan Olive Oil 7 (pilihan)
        $lain = DB::table('products')->insertGetId(['sku' => 'B-2', 'name' => 'Olive Oil', 'unit' => 'ml', 'created_at' => now(), 'updated_at' => now()]);
        $asing = DB::table('products')->insertGetId(['sku' => 'B-3', 'name' => 'Lain', 'unit' => 'ml', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('service_materials')->insert([
            ['service_id' => $this->service, 'product_id' => $this->produk, 'qty' => 3, 'is_choice' => 1],
            ['service_id' => $this->service, 'product_id' => $lain, 'qty' => 7, 'is_choice' => 1],
        ]);

        // kasir tidak menanyakan bahan: kosong boleh, bahan dipilih di Agenda saat Mulai dikerjakan
        $r = $this->hitung(['customer_id' => $this->cust, 'items' => [$this->layanan()]]);
        $this->assertStringNotContainsString('belum dipilih', implode(' ', $r['problems']));

        $r = $this->hitung(['customer_id' => $this->cust, 'items' => [$this->layanan(['options' => [['product_id' => $lain]]])]]);
        $this->assertStringNotContainsString('belum dipilih', implode(' ', $r['problems']));

        // bahan di luar layanan ini ditolak
        $this->postJson('/kasir/hitung', ['customer_id' => $this->cust, 'items' => [$this->layanan(['options' => [['product_id' => $asing]]])]])->assertStatus(422);

        // bayar: bahan tetap Minyak Pijat (5) + pilihan Olive Oil (7); Body Lotion tidak
        $stok = fn (int $p) => (int) DB::table('product_stocks')->where(['product_id' => $p, 'branch_id' => $this->a])->value('qty');
        $sebelum = [$stok($this->bahan), $stok($lain), $stok($this->produk)];
        $this->bayarLayananTunai(['items' => [$this->layanan(['options' => [['product_id' => $lain]]])]])->assertSessionDoesntHaveErrors();
        $this->assertSame([-5, -7, 0], [$stok($this->bahan) - $sebelum[0], $stok($lain) - $sebelum[1], $stok($this->produk) - $sebelum[2]]);
    }

    public function test_booking_berjadwal_boleh_tanpa_bahan_lalu_bahan_dipilih_di_agenda_memotong_stok_faktur(): void
    {
        $lain = DB::table('products')->insertGetId(['sku' => 'B-2', 'name' => 'Olive Oil', 'unit' => 'ml', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('service_materials')->insert([
            ['service_id' => $this->service, 'product_id' => $this->produk, 'qty' => 3, 'is_choice' => 1],
            ['service_id' => $this->service, 'product_id' => $lain, 'qty' => 7, 'is_choice' => 1],
        ]);
        $stok = fn (int $p) => (int) DB::table('product_stocks')->where(['product_id' => $p, 'branch_id' => $this->a])->value('qty');

        // jadwal sekarang, lewat, atau di depan: kasir tidak mewajibkan bahan
        foreach ([[], ['jadwal' => '2026-11-26T09:00'], ['jadwal' => '2026-11-27T14:30']] as $jadwal) {
            $this->assertStringNotContainsString('belum dipilih', implode(' ', $this->hitung(['customer_id' => $this->cust, 'items' => [$this->layanan()]] + $jadwal)['problems']));
        }

        $this->bayarLayananTunai(['jadwal' => '2026-11-27T14:30'])->assertSessionDoesntHaveErrors();
        $a = DB::table('appointments')->first();
        $item = DB::table('appointment_items')->where('appointment_id', $a->id)->first();
        $this->assertNull($item->options);
        $this->assertSame([95, 10, 0], [$stok($this->bahan), $stok($this->produk), $stok($lain)]);       // bahan pilihan belum terpotong

        // agenda lunas: treatment tidak bisa diganti, bahan bisa
        $v90 = DB::table('service_variants')->insertGetId(['service_id' => $this->service, 'name' => 'Balinese 90', 'duration_min' => 90, 'base_price' => 300000, 'created_at' => now(), 'updated_at' => now()]);
        $this->post("/agenda/{$a->id}/layanan/{$item->id}", ['variant_id' => $v90])->assertStatus(422);
        $this->post("/agenda/{$a->id}/layanan/{$item->id}", ['variant_id' => $this->v, 'options' => [['product_id' => $lain]]])->assertSessionDoesntHaveErrors();
        $this->assertSame([-7, 10], [$stok($lain), $stok($this->produk)]);

        // ganti bahan: Olive Oil kembali, Body Lotion terpotong; semua tercatat ke faktur
        $this->post("/agenda/{$a->id}/layanan/{$item->id}", ['variant_id' => $this->v, 'options' => [['product_id' => $this->produk]]])->assertSessionDoesntHaveErrors();
        $this->assertSame([0, 7], [$stok($lain), $stok($this->produk)]);
        $this->assertSame([['product_id' => $this->produk]], json_decode(DB::table('appointment_items')->where('id', $item->id)->value('options'), true));
        $sale = (int) DB::table('sales')->value('id');
        $this->assertSame(3, DB::table('stock_movements')->where('sale_id', $sale)->where('type', 'usage')->where('note', 'like', '%bahan diubah%')->count());

        // void faktur: semua stok kembali ke awal
        $req = $this->ajukan($sale);
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $this->post("/void/$req/putuskan", ['keputusan' => 'setuju', 'catatan' => 'ok'])->assertRedirect();
        $this->assertSame([100, 10, 0], [$stok($this->bahan), $stok($this->produk), $stok($lain)]);
    }

    public function test_bayar_tanpa_bahan_jadi_hadir_dan_mulai_dikerjakan_wajib_pilih_bahan(): void
    {
        $lain = DB::table('products')->insertGetId(['sku' => 'B-2', 'name' => 'Olive Oil', 'unit' => 'ml', 'created_at' => now(), 'updated_at' => now()]);
        $asing = DB::table('products')->insertGetId(['sku' => 'B-3', 'name' => 'Lain', 'unit' => 'ml', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('service_materials')->insert([
            ['service_id' => $this->service, 'product_id' => $this->produk, 'qty' => 3, 'is_choice' => 1],
            ['service_id' => $this->service, 'product_id' => $lain, 'qty' => 7, 'is_choice' => 1],
        ]);
        $stok = fn (int $p) => (int) DB::table('product_stocks')->where(['product_id' => $p, 'branch_id' => $this->a])->value('qty');
        $status = fn () => DB::table('appointments')->value('status');

        // jam sekarang tanpa bahan: tidak langsung Selesai, menunggu Mulai dikerjakan
        $this->bayarLayananTunai()->assertSessionDoesntHaveErrors();
        $a = DB::table('appointments')->first();
        $item = DB::table('appointment_items')->where('appointment_id', $a->id)->first();
        $this->assertSame('arrived', $a->status);

        // tanpa bahan atau bahan di luar pilihan: ditolak, status tetap Hadir, stok tidak berubah
        $this->post("/agenda/{$a->id}/maju")->assertStatus(422);
        $this->post("/agenda/{$a->id}/maju", ['bahan' => [$item->id => $asing]])->assertSessionHasErrors();
        $this->assertSame('arrived', $status());
        $this->assertSame([95, 10, 0], [$stok($this->bahan), $stok($this->produk), $stok($lain)]);

        // bahan dikirim bersama klik Mulai dikerjakan: tersimpan, stok pilihan terpotong ke faktur, status maju
        $this->post("/agenda/{$a->id}/maju", ['bahan' => [$item->id => $lain]])->assertSessionDoesntHaveErrors();
        $this->assertSame('in_progress', $status());
        $this->assertSame([['product_id' => $lain]], json_decode(DB::table('appointment_items')->where('id', $item->id)->value('options'), true));
        $this->assertSame([95, 10, -7], [$stok($this->bahan), $stok($this->produk), $stok($lain)]);

        $this->post("/agenda/{$a->id}/maju")->assertSessionDoesntHaveErrors();
        $this->assertSame('done', $status());
    }

    public function test_layanan_tanpa_pilihan_bahan_tetap_langsung_selesai(): void
    {
        $this->bayarLayananTunai()->assertSessionDoesntHaveErrors();
        $this->assertSame('done', DB::table('appointments')->value('status'));
    }

    // ---------- simpan

    protected function bayarLayananTunai(array $o = [], int $customer = null)
    {
        return $this->post('/kasir/bayar', array_merge([
            'customer_id' => $customer ?? $this->cust, 'items' => [$this->layanan()],
            'payments' => [['method_id' => $this->metode('cash'), 'amount' => 231000, 'tendered' => 250000]],
        ], $o));
    }

    public function test_bayar_menyimpan_faktur_stok_komisi_dan_kembalian(): void
    {
        $this->bayarLayananTunai()->assertRedirect()->assertSessionDoesntHaveErrors();

        $s = DB::table('sales')->first();
        $this->assertSame('KE-AAA-261126-0001', $s->invoice_no);
        $this->assertSame(231000, (int) $s->grand_total);
        $this->assertSame('completed', $s->status);
        $this->assertSame($this->cs->id, (int) $s->cashier_id);

        $i = DB::table('sale_items')->first();
        $this->assertSame('Balinese Massage 60 menit', $i->item_name);
        $this->assertSame(10000, (int) $i->commission_amount);      // 5% x 200.000
        $this->assertSame(95, (int) DB::table('product_stocks')->where(['product_id' => $this->bahan, 'branch_id' => $this->a])->value('qty'));   // resep -5
        $this->assertSame(250000, (int) DB::table('sale_payments')->value('tendered'));
        $this->assertSame(0, Poin::saldo($this->cust));              // non-member tidak dapat poin
    }

    public function test_terapis_tambahan_komisi_dibagi_rata_dan_ikut_agenda_laporan_faktur(): void
    {
        $bela = DB::table('therapists')->insertGetId(['branch_id' => $this->a, 'name' => 'Bela', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('commission_rules')->insert(['scope' => 'service', 'recipient' => 'terapis', 'therapist_id' => $bela, 'type' => 'percent', 'value' => 10, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);

        $this->bayarLayananTunai(['items' => [$this->layanan(['tambahan' => [$this->cici]])]])->assertSessionHasErrors('items.0.tambahan');   // cabang lain
        // ganda dan yang sama dengan terapis utama dibuang
        $this->bayarLayananTunai(['items' => [$this->layanan(['tambahan' => [$bela, $bela, $this->aya]])]])->assertRedirect()->assertSessionDoesntHaveErrors();

        $s = DB::table('sales')->first();
        $this->assertSame(231000, (int) $s->grand_total);                                    // harga treatment tetap sekali
        $i = DB::table('sale_items')->first();
        $this->assertSame(5000, (int) $i->commission_amount);                                // Aya 5% dibagi 2
        $this->assertSame([[$bela, 10000]], DB::table('sale_item_therapists')->where('sale_item_id', $i->id)->get()->map(fn ($x) => [(int) $x->therapist_id, (int) $x->commission_amount])->all());   // Bela 10% dibagi 2
        $item = DB::table('appointment_items')->where('appointment_id', $s->appointment_id)->value('id');
        $this->assertSame([$bela], DB::table('appointment_item_therapists')->where('item_id', $item)->pluck('therapist_id')->map(fn ($x) => (int) $x)->all());

        // Bela kini memegang jam itu: transaksi lain yang memakai Bela sebagai tambahan pada jam sama ditolak, namanya disebut
        $dewi = DB::table('therapists')->insertGetId(['branch_id' => $this->a, 'name' => 'Dewi', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->bayarLayananTunai(['items' => [$this->layanan(['therapist_id' => $dewi, 'tambahan' => [$bela]])]])->assertSessionHasErrors(['items.0.therapist_id' => 'Bela sudah punya agenda pada jam itu. Pilih terapis atau jam lain.']);
        $this->assertSame(1, DB::table('sales')->count());

        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $this->get("/komisi?cabang={$this->a}&dari=2026-11-26&sampai=2026-11-26")->assertInertia(fn (Assert $p) => $p
            ->where('kpi.komisi', 15000)->where('staf.rows.0.name', 'Bela')->where('staf.rows.0.komisi', 10000)->where('staf.rows.0.treatment', 1));
        $this->get("/komisi?cabang={$this->a}&dari=2026-11-26&sampai=2026-11-26&staf=$bela")->assertInertia(fn (Assert $p) => $p->where('rincian.total', 1)->where('rincian.rows.0.commission_amount', 10000));
        $rentang = "cabang={$this->a}&dari=2026-11-26&sampai=2026-11-26";
        $this->get("/analitik/komisiringkas?$rentang")->assertInertia(fn (Assert $p) => $p->where('kpi.1.1', 15000));   // Analitik = menu Komisi
        $this->get("/analitik/agenda?$rentang")->assertInertia(fn (Assert $p) => $p->where('bagian.0.data.rows.0.terapis', 'Aya, Bela'));
        $this->get("/?cabang={$this->a}")->assertInertia(fn (Assert $p) => $p->where('aktivitas.0.terapis', 'Aya, Bela'));
        $this->get("/customer/faktur/{$s->id}")->assertInertia(fn (Assert $p) => $p->where('items.0.tambahan', ['Bela'])->where('komisiTambahan.0.commission_amount', 10000));
        $this->assertContains('Komisi Bela Rp 10.000 dibatalkan', Penjualan::dampakVoid($s->id));

        // ganti tim setelah bayar: komisi dibagi ulang (sendirian = 5% penuh lagi, berdua = dibagi 2)
        $this->actingAs($this->cs);
        DB::table('appointments')->where('id', $s->appointment_id)->update(['status' => 'in_progress']);
        $komisi = fn () => [(int) DB::table('sale_items')->value('commission_amount'), (int) DB::table('sale_item_therapists')->sum('commission_amount')];
        $this->post("/agenda/{$s->appointment_id}/terapis/$item", ['therapist_id' => $this->aya, 'tambahan' => []])->assertRedirect()->assertSessionDoesntHaveErrors();
        $this->assertSame([10000, 0], $komisi());
        $this->post("/agenda/{$s->appointment_id}/terapis/$item", ['therapist_id' => $this->aya, 'tambahan' => [$bela]])->assertRedirect()->assertSessionDoesntHaveErrors();
        $this->assertSame([5000, 10000], $komisi());
    }

    public function test_nomor_faktur_berurutan(): void
    {
        $this->bayarLayananTunai();
        Carbon::setTestNow(now()->addHours(2));   // layanan kasir masuk Agenda; terapis yang sama tidak bisa dibayar dua kali di jam yang sama
        $this->bayarLayananTunai();
        $this->assertSame(['KE-AAA-261126-0001', 'KE-AAA-261126-0002'], DB::table('sales')->orderBy('id')->pluck('invoice_no')->all());
    }

    public function test_pembayaran_harus_pas(): void
    {
        $this->bayarLayananTunai(['payments' => [['method_id' => $this->metode('cash'), 'amount' => 200000, 'tendered' => 200000]]])->assertSessionHasErrors('problems');
        $this->bayarLayananTunai(['payments' => [['method_id' => $this->metode('cash'), 'amount' => 231001, 'tendered' => 300000]]])->assertSessionHasErrors('problems');
        $this->bayarLayananTunai(['payments' => [['method_id' => $this->metode('cash'), 'amount' => 231000, 'tendered' => 200000]]])->assertSessionHasErrors('problems');
        $this->assertSame(0, DB::table('sales')->count());
    }

    public function test_pembayaran_gabungan_tunai_dan_qris(): void
    {
        $this->bayarLayananTunai(['payments' => [
            ['method_id' => $this->metode('cash'), 'amount' => 100000, 'tendered' => 100000],
            ['method_id' => $this->metode('qris'), 'amount' => 131000, 'reference' => 'QR123'],
        ]])->assertRedirect()->assertSessionDoesntHaveErrors();
        $this->assertSame(2, DB::table('sale_payments')->count());
    }

    public function test_member_dapat_poin_dan_menukar_poin_sebagai_pembayaran(): void
    {
        // 200.000 -> 231.000 tanpa diskon; poin earn = 200
        $this->post('/kasir/bayar', ['customer_id' => $this->member, 'items' => [$this->layanan()], 'payments' => [['method_id' => $this->metode('cash'), 'amount' => 231000, 'tendered' => 231000]]]);
        $this->assertSame(200, Poin::saldo($this->member));

        // tukar 250 poin = Rp5.000 butuh saldo 250: saldo 200 kurang
        $this->postJson('/kasir/hitung', ['customer_id' => $this->member, 'items' => [$this->layanan()], 'payments' => [['method_id' => $this->metode('point'), 'points' => 250]]])
            ->assertOk()->assertJsonFragment(['problems' => ['Saldo poin tidak cukup, saldo 200.', 'Pembayaran masih kurang Rp 226.000.']]);

        Poin::ubah($this->member, 'adjust', 300, null, 'bonus');   // saldo 500
        Carbon::setTestNow(now()->addHours(2));   // terapis sudah terpakai oleh agenda pembayaran pertama
        $this->post('/kasir/bayar', ['customer_id' => $this->member, 'items' => [$this->layanan()], 'payments' => [
            ['method_id' => $this->metode('point'), 'points' => 500], ['method_id' => $this->metode('cash'), 'amount' => 221000, 'tendered' => 221000],
        ]])->assertRedirect()->assertSessionDoesntHaveErrors();
        // saldo 500, tukar -500, dapat +200 (earn_on_redeem aktif) = 200
        $this->assertSame(200, Poin::saldo($this->member));
        $this->assertSame(10000, (int) DB::table('sale_payments')->where('points_used', 500)->value('amount'));
    }

    public function test_poin_hanya_untuk_member_dan_kelipatan(): void
    {
        $this->postJson('/kasir/hitung', ['customer_id' => $this->cust, 'items' => [$this->layanan()], 'payments' => [['method_id' => $this->metode('point'), 'points' => 250]]])->assertStatus(422);
        $this->postJson('/kasir/hitung', ['customer_id' => $this->member, 'items' => [$this->layanan()], 'payments' => [['method_id' => $this->metode('point'), 'points' => 260]]])->assertStatus(422);
    }

    public function test_produk_mengurangi_stok_dan_boleh_minus(): void
    {
        $this->post('/kasir/bayar', ['items' => [['type' => 'product', 'product_id' => $this->produk, 'qty' => 12]], 'payments' => [['method_id' => $this->metode('cash'), 'amount' => 693000, 'tendered' => 700000]]])
            ->assertRedirect()->assertSessionDoesntHaveErrors();
        $this->assertSame(-2, (int) DB::table('product_stocks')->where(['product_id' => $this->produk, 'branch_id' => $this->a])->value('qty'));
        $this->assertNull(DB::table('sales')->value('customer_id'));
    }

    public function test_magic_card_menerbitkan_member_id_dan_komisi_cs_bertugas(): void
    {
        $dewi = DB::table('therapists')->insertGetId(['branch_id' => $this->a, 'category' => 'cs', 'name' => 'Dewi', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        // 100.000 + service 5.000 = 105.000, pajak 10.500 -> 115.500
        $this->post('/kasir/bayar', ['customer_id' => $this->cust, 'cs_id' => $dewi, 'items' => [['type' => 'membership', 'therapist_id' => $this->aya]], 'payments' => [['method_id' => $this->metode('cash'), 'amount' => 115500, 'tendered' => 115500]]])
            ->assertRedirect()->assertSessionDoesntHaveErrors();

        $c = DB::table('customers')->find($this->cust);
        $this->assertSame('MC-AAA-00002', $c->member_id);   // 00001 sudah dipakai Mira, dilewati
        $this->assertNotNull($c->member_since);
        $this->assertSame((int) DB::table('sales')->value('id'), (int) $c->member_sale_id);
        $this->assertSame([0, 20000, null], [(int) DB::table('sale_items')->value('commission_amount'), (int) DB::table('sale_items')->value('cs_commission_amount'), DB::table('sale_items')->value('therapist_id')]);   // komisi ke CS, terapis diabaikan
        $this->assertSame($dewi, (int) DB::table('sales')->value('cs_id'));
        $this->assertSame(0, Poin::saldo($this->cust));   // Magic Card bukan layanan: tanpa poin
    }

    public function test_beli_magic_card_bersama_layanan_langsung_dapat_poin(): void
    {
        $r = $this->hitung(['customer_id' => $this->cust, 'items' => [['type' => 'membership'], $this->layanan()]]);
        $this->assertSame(200, $r['points_earned']);   // layanan 200.000, kartu tidak dihitung
    }

    public function test_magic_card_bisa_diskon_manual_untuk_kol(): void
    {
        $kol = ['type' => 'membership', 'discount' => ['kind' => 'manual', 'mode' => 'percent', 'value' => 100, 'reason' => 'KOL']];
        $this->post('/kasir/bayar', ['customer_id' => $this->cust, 'items' => [$kol], 'payments' => []])->assertRedirect()->assertSessionDoesntHaveErrors();

        $i = DB::table('sale_items')->first();
        $this->assertSame([100000, 0, 'manual', 'KOL'], [(int) $i->discount, (int) $i->net_amount, $i->discount_kind, $i->discount_reason]);
        $this->assertSame(0, (int) DB::table('sales')->value('grand_total'));
        $this->assertNotNull(DB::table('customers')->where('id', $this->cust)->value('member_id'));   // tetap jadi member
    }

    public function test_member_tidak_bisa_beli_magic_card_lagi(): void
    {
        $this->postJson('/kasir/hitung', ['customer_id' => $this->member, 'items' => [['type' => 'membership']]])->assertStatus(422);
    }

    public function test_magic_card_butuh_hp_dan_tanggal_lahir(): void
    {
        DB::table('customers')->where('id', $this->cust)->update(['birth_date' => null]);
        $this->postJson('/kasir/hitung', ['customer_id' => $this->cust, 'items' => [['type' => 'membership']]])->assertStatus(422);
    }

    // ---------- ulang tahun

    public function test_benefit_ulang_tahun_gratis_satu_unit_sekali_setahun(): void
    {
        Setting::put('membership', [...Setting::get('membership'), 'birthday_variants' => [$this->a => $this->v]]);
        DB::table('customers')->where('id', $this->member)->update(['birth_date' => '1990-11-20']);   // jendela 20 Nov - 20 Des

        $item = $this->layanan(['discount' => ['kind' => 'birthday']]);
        $r = $this->hitung(['customer_id' => $this->member, 'items' => [$item]]);
        $this->assertSame(200000, $r['discount_total']);
        $this->assertSame(0, $r['grand_total']);

        $this->post('/kasir/bayar', ['customer_id' => $this->member, 'items' => [$item]])->assertRedirect()->assertSessionDoesntHaveErrors();
        $this->assertSame(1, DB::table('birthday_claims')->where(['customer_id' => $this->member, 'year' => 2026])->count());

        // klaim kedua tahun yang sama ditolak
        $this->postJson('/kasir/hitung', ['customer_id' => $this->member, 'items' => [$item]])->assertStatus(422);
    }

    public function test_benefit_ulang_tahun_ditolak_di_luar_jendela(): void
    {
        Setting::put('membership', [...Setting::get('membership'), 'birthday_variants' => [$this->a => $this->v]]);   // lahir 1 Jan: jendela tidak aktif
        $this->postJson('/kasir/hitung', ['customer_id' => $this->member, 'items' => [$this->layanan(['discount' => ['kind' => 'birthday']])]])->assertStatus(422);
    }

    // ---------- agenda

    protected function agendaHadir(string $status = 'arrived'): int
    {
        $mulai = Jadwal::utc('2026-11-26', '10:00');
        $id = DB::table('appointments')->insertGetId(['number' => 'T-1', 'branch_id' => $this->a, 'customer_id' => $this->cust, 'start_at' => $mulai, 'status' => $status, 'created_by' => $this->cs->id, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('appointment_items')->insert(['appointment_id' => $id, 'variant_id' => $this->v, 'therapist_id' => $this->aya, 'start_at' => $mulai, 'end_at' => Carbon::parse($mulai)->addHour()]);

        return $id;
    }

    public function test_membayar_agenda_mengubah_status_jadi_done_dan_tidak_bisa_dua_kali(): void
    {
        $id = $this->agendaHadir();
        $body = ['appointment_id' => $id, 'items' => [$this->layanan()], 'payments' => [['method_id' => $this->metode('cash'), 'amount' => 231000, 'tendered' => 231000]]];

        $this->post('/kasir/bayar', $body)->assertRedirect()->assertSessionDoesntHaveErrors();
        $this->assertSame('done', DB::table('appointments')->where('id', $id)->value('status'));
        $this->assertSame($id, (int) DB::table('sales')->value('appointment_id'));
        $this->assertSame(['in_progress', 'done'], DB::table('appointment_logs')->where('appointment_id', $id)->orderBy('id')->pluck('status')->all());   // dibayar saat Hadir: Dikerjakan tercatat otomatis

        $this->post('/kasir/bayar', $body)->assertSessionHasErrors('appointment_id');
        $this->assertSame(1, DB::table('sales')->count());
    }

    public function test_treatment_agenda_tidak_boleh_tertinggal_dari_faktur(): void
    {
        $id = $this->agendaHadir();
        $item = DB::table('appointment_items')->where('appointment_id', $id)->first();
        DB::table('appointment_items')->insert(['appointment_id' => $id, 'variant_id' => $this->v, 'therapist_id' => $this->aya, 'start_at' => $item->end_at, 'end_at' => Carbon::parse($item->end_at)->addHour()]);

        // agenda 2 treatment, keranjang 1: ditolak, agenda tetap Hadir
        $this->post('/kasir/bayar', ['appointment_id' => $id, 'items' => [$this->layanan()], 'payments' => [['method_id' => $this->metode('cash'), 'amount' => 231000, 'tendered' => 231000]]])->assertSessionHasErrors('items');
        $this->assertSame([0, 'arrived'], [DB::table('sales')->count(), DB::table('appointments')->where('id', $id)->value('status')]);

        $this->post('/kasir/bayar', ['appointment_id' => $id, 'items' => [$this->layanan(['qty' => 2])], 'payments' => [['method_id' => $this->metode('cash'), 'amount' => 462000, 'tendered' => 462000]]])->assertSessionDoesntHaveErrors();
        $this->assertSame('done', DB::table('appointments')->where('id', $id)->value('status'));
    }

    public function test_agenda_belum_hadir_atau_cabang_lain_tidak_bisa_dibayar(): void
    {
        $id = $this->agendaHadir('booked');
        $this->post('/kasir/bayar', ['appointment_id' => $id, 'items' => [$this->layanan()], 'payments' => [['method_id' => $this->metode('cash'), 'amount' => 231000, 'tendered' => 231000]]])->assertSessionHasErrors('appointment_id');

        DB::table('appointments')->where('id', $id)->update(['status' => 'arrived', 'branch_id' => $this->b]);
        $this->post('/kasir/bayar', ['appointment_id' => $id, 'items' => [$this->layanan()], 'payments' => [['method_id' => $this->metode('cash'), 'amount' => 231000, 'tendered' => 231000]]])->assertSessionHasErrors('appointment_id');
    }

    public function test_bayar_nanti_membuat_agenda_hadir_tanpa_faktur(): void
    {
        $this->post('/kasir/bayar-nanti', ['customer_id' => $this->cust, 'items' => [$this->layanan()]])->assertRedirect();

        $a = DB::table('appointments')->first();
        $this->assertSame('arrived', $a->status);
        $this->assertSame('walk_in', $a->source);
        $this->assertSame(0, DB::table('sales')->count());
        $this->assertSame(['booked', 'arrived'], DB::table('appointment_logs')->where('appointment_id', $a->id)->orderBy('id')->pluck('status')->all());
    }

    public function test_bayar_nanti_hanya_layanan_dan_wajib_customer(): void
    {
        $this->post('/kasir/bayar-nanti', ['items' => [$this->layanan()]])->assertSessionHasErrors('customer_id');
        $this->post('/kasir/bayar-nanti', ['customer_id' => $this->cust, 'items' => [$this->layanan(), ['type' => 'product', 'product_id' => $this->produk, 'qty' => 1]]])->assertSessionHasErrors('items');
        $this->assertSame(0, DB::table('appointments')->count());
    }

    // ---------- faktur

    public function test_pesan_validasi_berbahasa_indonesia_bukan_kunci_mentah(): void
    {
        $this->bayarLayananTunai(['jadwal' => '2026-11-25T10:00'])->assertSessionHasErrors(['jadwal' => 'Tanggal jadwal layanan tidak boleh sebelum hari ini (26 Nov 2026). Untuk transaksi hari sebelumnya, bayar dengan tanggal hari ini lalu ubah tanggal transaksi di halaman faktur.']);
        $this->bayarLayananTunai(['customer_id' => 'abc'])->assertSessionHasErrors(['customer_id' => 'Customer harus angka bulat.']);
    }

    public function test_faktur_ganti_terapis_dan_ubah_info_transaksi(): void
    {
        $id = $this->agendaHadir();
        $this->post('/kasir/bayar', ['appointment_id' => $id, 'items' => [$this->layanan()], 'payments' => [['method_id' => $this->metode('cash'), 'amount' => 231000, 'tendered' => 231000]]])->assertSessionDoesntHaveErrors();
        $sale = DB::table('sales')->first();
        $item = DB::table('sale_items')->where('sale_id', $sale->id)->first();
        $bimo = DB::table('therapists')->insertGetId(['branch_id' => $this->a, 'name' => 'Bimo', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);

        // CS boleh ganti terapis: faktur dan agenda ikut, nilai komisi tetap; terapis cabang lain ditolak
        $this->put("/customer/faktur/{$sale->id}/terapis/{$item->id}", ['therapist_id' => $this->cici, 'reason' => 'salah pilih'])->assertSessionHasErrors('therapist_id');
        $this->put("/customer/faktur/{$sale->id}/terapis/{$item->id}", ['therapist_id' => $bimo, 'reason' => 'salah pilih'])->assertSessionDoesntHaveErrors();
        $this->assertSame([$bimo, (int) $item->commission_amount], [(int) DB::table('sale_items')->where('id', $item->id)->value('therapist_id'), (int) DB::table('sale_items')->where('id', $item->id)->value('commission_amount')]);
        $this->assertSame($bimo, (int) DB::table('appointment_items')->where('appointment_id', $id)->value('therapist_id'));

        // CS bertugas, catatan, tanggal (WIB) berubah; masa depan dan tanggal yang sudah di-settle ditolak
        $dewi = DB::table('therapists')->insertGetId(['branch_id' => $this->a, 'category' => 'cs', 'name' => 'Dewi', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $info = fn (array $o) => $this->put("/customer/faktur/{$sale->id}/info", array_merge(['cs_id' => $dewi, 'note' => 'koreksi', 'tgl' => '2026-11-25', 'jam' => '10:00', 'reason' => 'salah input'], $o));
        $info(['tgl' => '2026-11-27'])->assertSessionHasErrors('tgl');
        DB::table('settlements')->insert(['branch_id' => $this->a, 'business_date' => '2026-11-24', 'settled_by' => $this->cs->id, 'settled_at' => now()]);
        $info(['tgl' => '2026-11-24'])->assertSessionHasErrors('tgl');
        $info([])->assertSessionDoesntHaveErrors();
        $baru = DB::table('sales')->find($sale->id);
        $this->assertSame([$dewi, 'koreksi', '2026-11-25 03:00:00'], [(int) $baru->cs_id, $baru->note, $baru->sold_at]);
        $info([])->assertSessionHasErrors('reason');   // tidak ada yang berubah
    }

    public function test_faktur_tampil_dan_cs_cabang_lain_mendapat_404(): void
    {
        $this->bayarLayananTunai();
        $id = DB::table('sales')->value('id');   // id autoincrement tidak selalu 1 saat seluruh suite berjalan

        $this->get("/customer/faktur/$id")->assertOk()->assertInertia(fn ($page) => $page->component('Faktur/Show')
            ->where('sale.invoice_no', 'KE-AAA-261126-0001')->has('items', 1)->has('payments', 1)->where('customer.name', 'Sari Test'));

        $this->actingAs(User::factory()->create(['role' => 'cs', 'branch_id' => $this->b]));
        $this->get("/customer/faktur/$id")->assertNotFound();
        $this->actingAs(User::factory()->create(['role' => 'owner']));
        $this->get("/customer/faktur/$id")->assertOk();
    }

    // ---------- void dan refund

    // Menyimpan satu faktur (layanan tunai) lalu mengembalikan id-nya
    protected function fakturTunai(?int $customer = null, array $o = []): int
    {
        $this->bayarLayananTunai($o, $customer)->assertRedirect()->assertSessionDoesntHaveErrors();

        return (int) DB::table('sales')->orderByDesc('id')->value('id');
    }

    protected function ajukan(int $sale, string $type = 'void', string $alasan = 'Salah input customer'): int
    {
        $this->post("/customer/faktur/$sale/ajukan", ['type' => $type, 'reason' => $alasan])->assertSessionDoesntHaveErrors();

        return (int) DB::table('sale_requests')->orderByDesc('id')->value('id');
    }

    public function test_ajukan_void_validasi_satu_pengajuan_dan_cabang(): void
    {
        $sale = $this->fakturTunai();
        $this->post("/customer/faktur/$sale/ajukan", ['type' => 'void', 'reason' => 'x'])->assertSessionHasErrors('reason');
        $this->post("/customer/faktur/$sale/ajukan", ['type' => 'tukar', 'reason' => 'alasan cukup'])->assertSessionHasErrors('type');

        $this->ajukan($sale);
        $this->post("/customer/faktur/$sale/ajukan", ['type' => 'refund', 'reason' => 'alasan cukup'])->assertSessionHasErrors('type');   // sudah ada yang menunggu
        $this->assertSame(1, DB::table('sale_requests')->count());
        $this->assertSame('completed', DB::table('sales')->where('id', $sale)->value('status'));   // belum berubah sebelum disetujui

        $this->actingAs(User::factory()->create(['role' => 'cs', 'branch_id' => $this->b]));
        $this->post("/customer/faktur/$sale/ajukan", ['type' => 'void', 'reason' => 'alasan cukup'])->assertNotFound();
        $this->actingAs(User::factory()->create(['role' => 'owner']));
        $this->post("/customer/faktur/$sale/ajukan", ['type' => 'void', 'reason' => 'alasan cukup'])->assertForbidden();
    }

    public function test_setujui_void_mengembalikan_stok_poin_dan_mencatat_audit(): void
    {
        $stok = fn () => (int) DB::table('product_stocks')->where(['product_id' => $this->bahan, 'branch_id' => $this->a])->value('qty');
        $sale = $this->fakturTunai($this->member);
        $this->assertSame(95, $stok());
        $this->assertSame(200, Poin::saldo($this->member));
        $req = $this->ajukan($sale);

        // CS tidak boleh memutuskan
        $this->post("/void/$req/putuskan", ['keputusan' => 'setuju'])->assertForbidden();

        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin);
        $this->post("/void/$req/putuskan", ['keputusan' => 'setuju', 'catatan' => 'ok'])->assertRedirect('/void?tab=disetujui');

        $this->assertSame('void', DB::table('sales')->where('id', $sale)->value('status'));
        $this->assertSame(100, $stok());                                   // bahan resep kembali
        $this->assertSame(0, Poin::saldo($this->member));                  // poin yang didapat ditarik
        $r = DB::table('sale_requests')->find($req);
        $this->assertSame(['approved', $admin->id], [$r->status, (int) $r->decided_by]);
        $this->assertSame('none', DB::table('sales')->where('id', $sale)->value('refund_status'));
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'penjualan.void')->count());
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'penjualan.setujui_void')->count());

        // tidak bisa diputuskan dua kali
        $this->post("/void/$req/putuskan", ['keputusan' => 'setuju'])->assertSessionHasErrors('keputusan');
        $this->assertSame(100, $stok());
    }

    public function test_tolak_wajib_catatan_dan_faktur_tetap_lunas(): void
    {
        $sale = $this->fakturTunai();
        $req = $this->ajukan($sale);
        $this->actingAs(User::factory()->create(['role' => 'owner']));
        $this->post("/void/$req/putuskan", ['keputusan' => 'tolak', 'catatan' => 'Coba'])->assertForbidden();   // Owner hanya memantau
        $this->actingAs(User::factory()->create(['role' => 'admin']));

        $this->post("/void/$req/putuskan", ['keputusan' => 'tolak'])->assertSessionHasErrors('catatan');
        $this->post("/void/$req/putuskan", ['keputusan' => 'tolak', 'catatan' => 'Tidak ada bukti'])->assertRedirect('/void?tab=ditolak');

        $this->assertSame('completed', DB::table('sales')->where('id', $sale)->value('status'));
        $this->assertSame('rejected', DB::table('sale_requests')->find($req)->status);
        $this->actingAs($this->cs);
        $this->ajukan($sale, 'void', 'Ajukan ulang dengan bukti');   // setelah ditolak boleh diajukan lagi
        $this->assertSame(2, DB::table('sale_requests')->count());
    }

    public function test_void_menarik_kembali_poin_dipakai_klaim_ulang_tahun_dan_status_member(): void
    {
        Setting::put('membership', [...Setting::get('membership'), 'birthday_variants' => [$this->a => $this->v]]);
        DB::table('customers')->where('id', $this->member)->update(['birth_date' => '1990-11-20']);

        // faktur 1: ulang tahun gratis (klaim tercatat)
        $this->post('/kasir/bayar', ['customer_id' => $this->member, 'items' => [$this->layanan(['discount' => ['kind' => 'birthday']])]])->assertRedirect();
        $ultah = (int) DB::table('sales')->value('id');
        $this->assertSame(1, DB::table('birthday_claims')->count());

        // faktur 2: Magic Card untuk customer non-member, nanti di-void -> status member dicabut
        $this->post('/kasir/bayar', ['customer_id' => $this->cust, 'items' => [['type' => 'membership']], 'payments' => [['method_id' => $this->metode('cash'), 'amount' => 115500, 'tendered' => 115500]]])->assertRedirect();
        $kartu = (int) DB::table('sales')->orderByDesc('id')->value('id');
        $this->assertNotNull(DB::table('customers')->where('id', $this->cust)->value('member_id'));

        $admin = User::factory()->create(['role' => 'admin']);
        foreach ([$ultah, $kartu] as $sale) {
            $this->actingAs($this->cs);
            $req = $this->ajukan($sale);
            $this->actingAs($admin);
            $this->post("/void/$req/putuskan", ['keputusan' => 'setuju'])->assertSessionDoesntHaveErrors();
        }
        $this->assertSame(0, DB::table('birthday_claims')->count());   // jendela ulang tahun bisa dipakai lagi
        $this->assertNull(DB::table('customers')->where('id', $this->cust)->value('member_id'));
        $this->assertNull(DB::table('customers')->where('id', $this->cust)->value('member_sale_id'));

        // poin dipakai kembali: member bayar sebagian dengan 500 poin lalu void
        Poin::ubah($this->member, 'adjust', 500, null, 'bonus');
        $this->actingAs($this->cs);
        Carbon::setTestNow(now()->addHours(3));   // lewat dari agenda pembayaran sebelumnya
        $this->post('/kasir/bayar', ['customer_id' => $this->member, 'items' => [$this->layanan()], 'payments' => [
            ['method_id' => $this->metode('point'), 'points' => 500], ['method_id' => $this->metode('cash'), 'amount' => 221000, 'tendered' => 221000]]])->assertRedirect();
        $this->assertSame(200, Poin::saldo($this->member));   // 500 - 500 + 200 dapat
        $sale = (int) DB::table('sales')->orderByDesc('id')->value('id');
        $req = $this->ajukan($sale);
        $this->actingAs($admin);
        $this->post("/void/$req/putuskan", ['keputusan' => 'setuju']);
        $this->assertSame(500, Poin::saldo($this->member));   // 200 ditarik, 500 kembali
    }

    public function test_void_faktur_agenda_mengembalikan_status_hadir_dan_bisa_dibayar_ulang(): void
    {
        $agenda = $this->agendaHadir();
        $bayar = ['appointment_id' => $agenda, 'items' => [$this->layanan()], 'payments' => [['method_id' => $this->metode('cash'), 'amount' => 231000, 'tendered' => 231000]]];
        $this->post('/kasir/bayar', $bayar)->assertRedirect();
        $this->assertSame('done', DB::table('appointments')->where('id', $agenda)->value('status'));

        $req = $this->ajukan((int) DB::table('sales')->value('id'));
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $this->post("/void/$req/putuskan", ['keputusan' => 'setuju']);
        $this->assertSame('arrived', DB::table('appointments')->where('id', $agenda)->value('status'));

        $this->actingAs($this->cs);
        $this->post('/kasir/bayar', $bayar)->assertSessionDoesntHaveErrors();
        $this->assertSame('done', DB::table('appointments')->where('id', $agenda)->value('status'));
    }

    public function test_refund_menunggu_lalu_ditandai_selesai_dengan_metode(): void
    {
        $sale = $this->fakturTunai();
        $req = $this->ajukan($sale, 'refund');
        $this->actingAs(User::factory()->create(['role' => 'admin']));

        $this->post("/void/$req/refund", ['method_id' => $this->metode('cash')])->assertSessionHasErrors('method_id');   // belum disetujui
        $this->post("/void/$req/putuskan", ['keputusan' => 'setuju']);
        $this->assertSame('pending', DB::table('sales')->where('id', $sale)->value('refund_status'));

        $this->post("/void/$req/refund", ['method_id' => $this->metode('cash')])->assertSessionDoesntHaveErrors();
        $this->assertSame('refunded', DB::table('sales')->where('id', $sale)->value('refund_status'));
        $this->assertSame($this->metode('cash'), (int) DB::table('sale_requests')->find($req)->refund_method_id);
        $this->post("/void/$req/refund", ['method_id' => $this->metode('cash')])->assertSessionHasErrors('method_id');   // tidak bisa dua kali
    }

    public function test_halaman_persetujuan_menampilkan_dampak(): void
    {
        $sale = $this->fakturTunai($this->member);
        $this->ajukan($sale);
        $this->actingAs(User::factory()->create(['role' => 'admin']));

        $this->get('/void')->assertOk()->assertInertia(fn ($p) => $p->component('Pengaturan/Persetujuan')->where('tab', 'menunggu')->where('jumlah.menunggu', 1)
            ->where('selected.invoice_no', 'KE-AAA-261126-0001')->where('selected.dampak.0', 'Faktur jadi Void, keluar dari laporan penjualan')
            ->where('selected.dampak', fn ($d) => collect($d)->contains(fn ($x) => str_starts_with($x, 'Komisi Aya')) && collect($d)->contains(fn ($x) => str_contains($x, '200 poin'))));
        $this->actingAs($this->cs);
        $this->get('/void')->assertForbidden();
    }

    // ---------- layanan kasir otomatis masuk Agenda

    public function test_layanan_dibayar_langsung_otomatis_masuk_agenda_selesai_dan_tertaut_faktur(): void
    {
        $this->bayarLayananTunai()->assertSessionDoesntHaveErrors();

        $sale = DB::table('sales')->first();
        $a = DB::table('appointments')->first();
        $this->assertSame((int) $a->id, (int) $sale->appointment_id);
        $this->assertSame('done', $a->status);
        $this->assertSame($this->cust, (int) $a->customer_id);
        $this->assertSame('2026-11-26 03:00:00', $a->start_at);
        $i = DB::table('appointment_items')->where('appointment_id', $a->id)->first();
        $this->assertSame($this->aya, (int) $i->therapist_id);
        $this->assertSame('2026-11-26 04:00:00', $i->end_at);
        $this->assertSame(['booked', 'arrived', 'in_progress', 'done'], DB::table('appointment_logs')->where('appointment_id', $a->id)->orderBy('id')->pluck('status')->all());

        $this->get("/agenda?buka={$a->id}&cabang={$this->a}")->assertInertia(fn ($p) => $p->where('selected.dibayar', true)->where('selected.bayar', false));

        // struk membawa jam dan terapis tiap layanan serta alamat cabang
        $this->get("/customer/faktur/{$sale->id}")->assertInertia(fn ($p) => $p->where('items.0.mulai', '2026-11-26 03:00:00')->where('items.0.selesai', '2026-11-26 04:00:00')->where('items.0.therapist', 'Aya')->has('sale.branch_address'));
    }

    public function test_jam_di_depan_jadi_agenda_dipesan_sudah_dibayar_dan_bisa_diselesaikan_tanpa_bayar_ulang(): void
    {
        $this->bayarLayananTunai(['jadwal' => '2026-11-27T14:30'])->assertSessionDoesntHaveErrors();

        $a = DB::table('appointments')->first();
        $this->assertSame('booked', $a->status);
        $this->assertSame('2026-11-27 07:30:00', $a->start_at);   // 14.30 WIB
        $this->assertSame((int) $a->id, (int) DB::table('sales')->value('appointment_id'));

        // tidak muncul sebagai "belum dibayar" dan tidak bisa dibatalkan selagi fakturnya lunas
        $this->get("/agenda?buka={$a->id}&cabang={$this->a}")->assertInertia(fn ($p) => $p->where('selected.dibayar', true)->where('selected.bayar', false));
        $this->post("/agenda/{$a->id}/batal")->assertStatus(422);

        $this->post("/agenda/{$a->id}/maju")->assertRedirect();
        $this->post("/agenda/{$a->id}/maju")->assertRedirect();
        $this->assertSame('in_progress', DB::table('appointments')->where('id', $a->id)->value('status'));
        $this->get("/agenda?buka={$a->id}&cabang={$this->a}")->assertInertia(fn ($p) => $p->where('selected.bayar', false));
        $this->post("/agenda/{$a->id}/maju")->assertRedirect();
        $this->assertSame('done', DB::table('appointments')->where('id', $a->id)->value('status'));
        $this->assertSame(1, DB::table('sales')->count());   // tidak ada pembayaran kedua
    }

    public function test_bentrok_terapis_menggagalkan_transaksi_tanpa_sisa_dan_jam_di_luar_rentang_ditolak(): void
    {
        $this->bayarLayananTunai()->assertSessionDoesntHaveErrors();      // Aya terpakai 10.00-11.00 WIB

        $this->bayarLayananTunai(['jadwal' => '2026-11-26T10:30'])->assertSessionHasErrors();
        $this->assertSame(1, DB::table('sales')->count());
        $this->assertSame(1, DB::table('appointments')->count());
        $this->assertSame(95, (int) DB::table('product_stocks')->where(['product_id' => $this->bahan, 'branch_id' => $this->a])->value('qty'));   // stok dari transaksi gagal dikembalikan

        $this->bayarLayananTunai(['jadwal' => '2026-12-31T10:00'])->assertSessionHasErrors('jadwal');   // lebih dari 30 hari
        $this->bayarLayananTunai(['jadwal' => '2026-11-25T23:59'])->assertSessionHasErrors('jadwal');   // kemarin WIB ditolak
        $this->bayarLayananTunai(['jadwal' => '2026-11-26 10:00'])->assertSessionHasErrors('jadwal');   // format salah
        $this->assertSame(1, DB::table('sales')->count());
        $this->bayarLayananTunai(['jadwal' => '2026-11-26T00:00'])->assertSessionDoesntHaveErrors();   // awal hari ini WIB diterima
        $this->assertSame(2, DB::table('sales')->count());
    }

    public function test_qty_dua_membuat_dua_layanan_berurutan_di_agenda(): void
    {
        $this->post('/kasir/bayar', ['customer_id' => $this->cust, 'items' => [$this->layanan(['qty' => 2])], 'payments' => [['method_id' => $this->metode('cash'), 'amount' => 462000, 'tendered' => 462000]]])->assertSessionDoesntHaveErrors();
        $this->assertSame(['2026-11-26 03:00:00', '2026-11-26 04:00:00'], DB::table('appointment_items')->orderBy('id')->pluck('start_at')->all());
    }

    public function test_jam_selesai_molor_memanjangkan_layanan_terakhir_dan_ikut_cek_bentrok(): void
    {
        $dua = ['items' => [$this->layanan(['qty' => 2])], 'payments' => [['method_id' => $this->metode('cash'), 'amount' => 462000, 'tendered' => 462000]], 'jadwal' => '2026-11-26T09:00'];
        // jam selesai sebelum layanan terakhir mulai (10.00 WIB) ditolak, tanpa faktur
        $this->bayarLayananTunai([...$dua, 'selesai' => '10:00'])->assertSessionHasErrors('selesai');
        $this->assertSame(0, DB::table('sales')->count());

        // molor 20 menit: hanya layanan terakhir yang memanjang
        $this->bayarLayananTunai([...$dua, 'selesai' => '11:20'])->assertSessionDoesntHaveErrors();
        $this->assertSame([['2026-11-26 02:00:00', '2026-11-26 03:00:00'], ['2026-11-26 03:00:00', '2026-11-26 04:20:00']],
            DB::table('appointment_items')->orderBy('id')->get()->map(fn ($i) => [$i->start_at, $i->end_at])->all());

        // Aya masih sibuk sampai 11.20 WIB: agenda 11.00 bentrok, padahal menurut durasi saja sudah kosong
        $this->bayarLayananTunai(['jadwal' => '2026-11-26T11:00'])->assertSessionHasErrors();
        $this->bayarLayananTunai(['jadwal' => '2026-11-26T11:20'])->assertSessionDoesntHaveErrors();
    }

    public function test_void_faktur_membatalkan_agenda_dari_kasir_dan_melepas_terapis(): void
    {
        $this->bayarLayananTunai()->assertSessionDoesntHaveErrors();
        $sale = (int) DB::table('sales')->value('id');
        $agenda = (int) DB::table('sales')->value('appointment_id');
        $this->assertSame('kasir', DB::table('appointments')->where('id', $agenda)->value('source'));
        $this->assertContains('Agenda dari kasir dibatalkan, jadwal terapis dilepas', Penjualan::dampakVoid($sale));

        Penjualan::batalkan($sale, $this->cs->id);
        $this->assertSame('cancelled', DB::table('appointments')->where('id', $agenda)->value('status'));
        $this->assertSame('cancelled', DB::table('appointment_logs')->where('appointment_id', $agenda)->orderByDesc('id')->value('status'));

        // jam dan terapis yang sama bebas lagi: input ulang di kasir tidak bentrok dengan agenda faktur yang di-void
        $this->bayarLayananTunai()->assertSessionDoesntHaveErrors();
        $this->assertSame(2, DB::table('sales')->count());
    }

    public function test_hapus_uji_membalik_stok_dan_poin_lalu_menghapus_faktur_dan_agenda_cabang_uji(): void
    {
        User::factory()->create(['role' => 'admin']);
        DB::table('customers')->where('id', $this->cust)->update(['branch_id' => $this->a]);
        $stokBahan = (int) DB::table('product_stocks')->where('product_id', $this->bahan)->value('qty');
        $this->bayarLayananTunai()->assertSessionDoesntHaveErrors();
        $this->assertLessThan($stokBahan, (int) DB::table('product_stocks')->where('product_id', $this->bahan)->value('qty'));

        $this->artisan('data:hapus-uji', ['--cabang' => 'AAA'])->assertFailed();           // tanpa --ya atau --dry-run: menolak
        $this->artisan('data:hapus-uji', ['--cabang' => 'AAA', '--dry-run' => true])->assertSuccessful();
        $this->assertSame(1, DB::table('sales')->count());                                  // dry-run tidak menyimpan

        $this->artisan('data:hapus-uji', ['--cabang' => 'AAA', '--ya' => true])->assertSuccessful();
        $this->assertSame(0, DB::table('sales')->count());
        $this->assertSame(0, DB::table('appointments')->count());
        $this->assertSame(0, DB::table('sale_items')->count() + DB::table('sale_payments')->count() + DB::table('point_ledger')->count());
        $this->assertSame($stokBahan, (int) DB::table('product_stocks')->where('product_id', $this->bahan)->value('qty'));   // stok balik
        $this->assertNull(DB::table('customers')->where('id', $this->cust)->value('branch_id'));                             // pelanggan tetap ada
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'data.hapus_uji')->count());
    }

    // ---------- paket layanan

    protected function paket(): array
    {
        $v90 = DB::table('service_variants')->insertGetId(['service_id' => $this->service, 'name' => 'Balinese 90', 'duration_min' => 90, 'base_price' => 300000, 'created_at' => now(), 'updated_at' => now()]);
        $p = DB::table('service_packages')->insertGetId(['branch_id' => $this->a, 'name' => 'Paket Santai', 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $i1 = DB::table('service_package_items')->insertGetId(['package_id' => $p, 'variant_id' => $this->v, 'price' => 150000]);
        $i2 = DB::table('service_package_items')->insertGetId(['package_id' => $p, 'variant_id' => $v90, 'price' => 200000]);

        return [$p, $this->layanan(['package_item_id' => $i1]), $this->layanan(['variant_id' => $v90, 'package_item_id' => $i2])];
    }

    public function test_paket_memakai_harga_bagian_harus_utuh_dan_tidak_bisa_didiskon_lagi(): void
    {
        [$p, $a, $b] = $this->paket();
        $r = $this->hitung(['customer_id' => $this->member, 'items' => [$a, $b]]);
        $this->assertSame([150000, 200000], array_column($r['lines'], 'gross'));
        $this->assertStringContainsString('(Paket Santai)', $r['lines'][0]['name']);
        $this->assertSame(350000, $r['subtotal']);

        // qty dipaksa 1 per isi; dua paket utuh boleh
        $this->assertSame(700000, $this->hitung(['customer_id' => $this->cust, 'items' => [$a, $b, $a, $b]])['subtotal']);
        $this->assertSame(150000, $this->hitung(['customer_id' => $this->cust, 'items' => [[...$a, 'qty' => 5], $b]])['lines'][0]['gross']);

        // isi tidak lengkap, diskon di baris paket, paket nonaktif: ditolak
        $this->postJson('/kasir/hitung', ['customer_id' => $this->cust, 'items' => [$a]])->assertStatus(422)->assertJsonValidationErrors('items');
        $this->postJson('/kasir/hitung', ['customer_id' => $this->cust, 'items' => [$a, $b, $a]])->assertStatus(422);
        $this->postJson('/kasir/hitung', ['customer_id' => $this->member, 'items' => [[...$a, 'discount' => ['kind' => 'member']], $b]])->assertStatus(422)->assertJsonValidationErrors('items.0.discount');
        DB::table('service_packages')->where('id', $p)->update(['is_active' => 0]);
        $this->postJson('/kasir/hitung', ['customer_id' => $this->cust, 'items' => [$a, $b]])->assertStatus(422)->assertJsonValidationErrors('items.0.package_item_id');
    }

    public function test_kasir_hanya_menampilkan_dan_menerima_layanan_serta_paket_cabangnya(): void
    {
        [$p] = $this->paket();
        $svcB = DB::table('services')->insertGetId(['branch_id' => $this->b, 'category_id' => DB::table('services')->where('id', $this->service)->value('category_id'), 'name' => 'Balinese Massage', 'created_at' => now(), 'updated_at' => now()]);
        $vB = DB::table('service_variants')->insertGetId(['service_id' => $svcB, 'name' => 'Balinese 60', 'duration_min' => 60, 'base_price' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $pB = DB::table('service_packages')->insertGetId(['branch_id' => $this->b, 'name' => 'Paket B', 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('service_package_items')->insert([['package_id' => $pB, 'variant_id' => $vB, 'price' => 1], ['package_id' => $pB, 'variant_id' => $vB, 'price' => 1]]);

        $this->get('/kasir')->assertInertia(fn ($pg) => $pg->has('layanan', 1)->where('layanan.0.id', $this->service)->has('paket', 1)->where('paket.0.id', $p));
        $this->postJson('/kasir/hitung', ['customer_id' => $this->cust, 'items' => [$this->layanan(['variant_id' => $vB])]])->assertStatus(422)->assertJsonValidationErrors('items.0.variant_id');
    }

    public function test_paket_bayar_nanti_membawa_harga_paket_sampai_kasir(): void
    {
        [, $a, $b] = $this->paket();
        $this->post('/kasir/bayar-nanti', ['customer_id' => $this->cust, 'items' => [$a, $b]])->assertRedirect();
        $ag = DB::table('appointments')->value('id');
        $this->assertSame([$a['package_item_id'], $b['package_item_id']], DB::table('appointment_items')->orderBy('start_at')->pluck('package_item_id')->map(fn ($x) => (int) $x)->all());
        $this->get("/kasir?agenda=$ag")->assertInertia(fn ($pg) => $pg->where('prefill.items.0.package_item_id', $a['package_item_id'])->where('prefill.items.1.package_item_id', $b['package_item_id'])->has('paket', 1));
    }

    public function test_admin_kelola_paket_minimal_dua_isi_dan_bahan_harus_pilihan_layanan(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $this->get('/layanan/paket')->assertOk();
        $this->post('/paket', ['branch_id' => $this->a, 'name' => 'Solo', 'items' => [['variant_id' => $this->v, 'discount_mode' => 'nominal', 'discount' => 0]]])->assertSessionHasErrors('items');
        $this->post('/paket', ['branch_id' => $this->a, 'name' => 'Salah', 'items' => [['variant_id' => $this->v, 'product_id' => $this->produk, 'discount_mode' => 'nominal', 'discount' => 0], ['variant_id' => $this->v, 'discount_mode' => 'nominal', 'discount' => 0]]])->assertSessionHasErrors('items.0.product_id');
        $this->post('/paket', ['branch_id' => $this->a, 'name' => 'Duo', 'items' => [['variant_id' => $this->v, 'discount_mode' => 'nominal', 'discount' => 0], ['variant_id' => $this->v, 'discount_mode' => 'nominal', 'discount' => 0]]])->assertSessionHasNoErrors();
        $id = DB::table('service_packages')->where('name', 'Duo')->value('id');
        $this->put("/paket/$id", ['name' => 'Duo', 'is_active' => false, 'items' => [['variant_id' => $this->v, 'discount_mode' => 'nominal', 'discount' => 0], ['variant_id' => $this->v, 'discount_mode' => 'nominal', 'discount' => 0], ['variant_id' => $this->v, 'discount_mode' => 'nominal', 'discount' => 0]]])->assertSessionHasNoErrors();
        $this->assertSame(3, DB::table('service_package_items')->where('package_id', $id)->count());
        $this->delete("/paket/$id")->assertRedirect();
        $this->assertSame(0, DB::table('service_package_items')->count());
        $this->actingAs($this->cs);
        // CS mengelola paket cabangnya sendiri (10 Des); paket cabang lain ditolak
        $this->post('/paket', ['branch_id' => $this->b, 'name' => 'X', 'items' => []])->assertForbidden();
    }
}
