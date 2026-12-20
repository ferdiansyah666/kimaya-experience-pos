<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\Jadwal;
use App\Support\Nomor;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class AgendaTest extends TestCase
{
    use RefreshDatabase;

    // Kamis 26 Nov 2026 10.00 WIB. Hari uji agenda: Selasa 1 Des 2026 (weekday 2), jadwal Aya 10.00-18.00.
    private const HARI = '2026-12-01';

    private int $a;
    private int $b;
    private int $aya;      // cabang A, jadwal 10-18 setiap hari
    private int $bela;     // cabang A, tanpa jadwal (libur rutin)
    private int $cici;     // cabang B
    private int $v60;
    private int $v90;
    private int $service;
    private int $cust;
    private int $alasan;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-26 03:00:00');
        foreach (['a' => 'AAA', 'b' => 'BBB'] as $k => $code) {
            $this->$k = DB::table('branches')->insertGetId(['code' => $code, 'name' => "Kimaya $code", 'created_at' => now(), 'updated_at' => now()]);
        }
        foreach (['aya' => ['Aya', $this->a], 'bela' => ['Bela', $this->a], 'cici' => ['Cici', $this->b]] as $k => [$nama, $cabang]) {
            $this->$k = DB::table('therapists')->insertGetId(['branch_id' => $cabang, 'name' => $nama, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        }
        foreach (range(1, 7) as $w) {
            DB::table('therapist_schedules')->insert(['therapist_id' => $this->aya, 'weekday' => $w, 'start_time' => '10:00', 'end_time' => '18:00']);
            DB::table('therapist_schedules')->insert(['therapist_id' => $this->cici, 'weekday' => $w, 'start_time' => '10:00', 'end_time' => '18:00']);
        }
        $cat = DB::table('service_categories')->insertGetId(['name' => 'Massage', 'created_at' => now(), 'updated_at' => now()]);
        $this->service = DB::table('services')->insertGetId(['branch_id' => $this->a, 'category_id' => $cat, 'name' => 'Balinese Massage', 'created_at' => now(), 'updated_at' => now()]);
        foreach (['v60' => [60, 200000], 'v90' => [90, 300000]] as $k => [$min, $harga]) {
            $this->$k = DB::table('service_variants')->insertGetId(['service_id' => $this->service, 'name' => "Balinese $min", 'duration_min' => $min, 'base_price' => $harga, 'created_at' => now(), 'updated_at' => now()]);
        }
        $this->cust = DB::table('customers')->insertGetId(['name' => 'Sari Test', 'phone' => '6281234567890', 'zenwel_visits' => 3, 'created_at' => now(), 'updated_at' => now()]);
        $this->alasan = DB::table('cancellation_reasons')->insertGetId(['name' => 'Customer sakit', 'created_at' => now(), 'updated_at' => now()]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function as(string $role, ?int $cabang = null): User
    {
        $u = User::factory()->create(['role' => $role, 'branch_id' => $role === 'cs' ? ($cabang ?? $this->a) : null]);
        $this->actingAs($u);

        return $u;
    }

    private function payload(array $o = []): array
    {
        return array_merge(['customer_id' => $this->cust, 'tgl' => self::HARI, 'jam' => '10:00', 'source' => 'walk_in', 'items' => [['variant_id' => $this->v60, 'therapist_id' => $this->aya]]], $o);
    }

    // buat agenda langsung di DB (tanpa HTTP): jam WIB, durasi menit
    private function agenda(string $jam, int $menit = 60, string $status = 'booked', ?int $terapis = null, ?string $tgl = null, ?int $cabang = null): int
    {
        $mulai = Jadwal::utc($tgl ?? self::HARI, $jam);
        $id = DB::table('appointments')->insertGetId(['number' => 'T-'.uniqid(), 'branch_id' => $cabang ?? $this->a, 'customer_id' => $this->cust, 'start_at' => $mulai, 'status' => $status,
            'created_by' => User::factory()->create()->id, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('appointment_items')->insert(['appointment_id' => $id, 'variant_id' => $this->v60, 'therapist_id' => $terapis ?? $this->aya, 'start_at' => $mulai, 'end_at' => Carbon::parse($mulai)->addMinutes($menit)]);

        return $id;
    }

    // ---------- ketersediaan terapis (tanpa HTTP)

    public function test_status_terapis(): void
    {
        $u = fn (string $jam, string $sampai) => [Jadwal::utc(self::HARI, $jam), Jadwal::utc(self::HARI, $sampai)];

        $this->assertSame('tersedia', Jadwal::status($this->aya, ...$u('10:00', '11:00')));
        $this->assertSame('tersedia', Jadwal::status($this->aya, ...$u('17:00', '18:00')));   // pas jam tutup masih boleh
        $this->assertSame('luar_jam', Jadwal::status($this->aya, ...$u('09:30', '10:30')));
        $this->assertSame('luar_jam', Jadwal::status($this->aya, ...$u('17:30', '18:30')));
        $this->assertSame('libur', Jadwal::status($this->bela, ...$u('10:00', '11:00')));      // tanpa jadwal = libur rutin

        $id = $this->agenda('10:00', 60);
        $this->assertSame('sibuk', Jadwal::status($this->aya, ...$u('10:30', '11:30')));
        $this->assertSame('sibuk', Jadwal::status($this->aya, ...$u('09:30', '10:30')));
        $this->assertSame('tersedia', Jadwal::status($this->aya, ...$u('11:00', '12:00')));    // menyambung, tidak bentrok
        $this->assertSame('tersedia', Jadwal::status($this->aya, Jadwal::utc(self::HARI, '10:30'), Jadwal::utc(self::HARI, '11:30'), $id)); // agenda sendiri dikecualikan

        DB::table('appointments')->where('id', $id)->update(['status' => 'cancelled']);
        $this->assertSame('tersedia', Jadwal::status($this->aya, ...$u('10:30', '11:30')));    // batal tidak memblokir

        DB::table('therapist_leaves')->insert(['therapist_id' => $this->aya, 'date' => self::HARI, 'kind' => 'cuti']);
        $this->assertSame('cuti', Jadwal::status($this->aya, ...$u('10:00', '11:00')));
    }

    public function test_nomor_berurutan_per_awalan(): void
    {
        $this->assertSame('X-1-0001', Nomor::buat('X-1'));
        $this->assertSame('X-1-0002', Nomor::buat('X-1'));
        $this->assertSame('X-2-0001', Nomor::buat('X-2'));
    }

    // ---------- membuat agenda

    public function test_membuat_agenda_dengan_layanan_berurutan(): void
    {
        $this->as('cs');
        $this->post('/agenda', $this->payload(['items' => [
            ['variant_id' => $this->v60, 'therapist_id' => $this->aya],
            ['variant_id' => $this->v90, 'therapist_id' => $this->aya],
        ]]))->assertRedirectContains('/agenda?');

        $a = DB::table('appointments')->first();
        $this->assertSame('AG-AAA-261126-0001', $a->number);
        $this->assertSame('booked', $a->status);
        $this->assertSame($this->a, (int) $a->branch_id);
        $this->assertSame('2026-12-01 03:00:00', $a->start_at);                      // 10.00 WIB = 03.00 UTC

        $i = DB::table('appointment_items')->orderBy('id')->get();
        $this->assertSame(['2026-12-01 03:00:00', '2026-12-01 04:00:00'], [$i[0]->start_at, $i[0]->end_at]);
        $this->assertSame(['2026-12-01 04:00:00', '2026-12-01 05:30:00'], [$i[1]->start_at, $i[1]->end_at]);   // menyambung
        $this->assertSame(1, DB::table('appointment_logs')->where(['appointment_id' => $a->id, 'status' => 'booked'])->count());

        $this->post('/agenda', $this->payload(['jam' => '14:00']));
        $this->assertSame('AG-AAA-261126-0002', DB::table('appointments')->orderByDesc('id')->value('number'));
    }

    public function test_bentrok_diblokir_menyambung_boleh_dan_nomor_tidak_terlompat(): void
    {
        $this->as('cs');
        $this->post('/agenda', $this->payload())->assertSessionDoesntHaveErrors();

        $this->post('/agenda', $this->payload(['jam' => '10:30']))->assertSessionHasErrors('items.0.therapist_id');
        $this->assertSame(1, DB::table('appointments')->count());

        $this->post('/agenda', $this->payload(['jam' => '11:00']))->assertSessionDoesntHaveErrors();
        $this->assertSame('AG-AAA-261126-0002', DB::table('appointments')->orderByDesc('id')->value('number'));  // percobaan gagal tidak memakan nomor

        DB::table('appointments')->where('number', 'AG-AAA-261126-0001')->update(['status' => 'cancelled']);
        $this->post('/agenda', $this->payload(['jam' => '10:00']))->assertSessionDoesntHaveErrors();   // 10.00-11.00 kosong lagi setelah yang lama batal
    }

    public function test_agenda_baru_dengan_jam_selesai_memanjangkan_layanan_terakhir(): void
    {
        $this->as('cs');
        $this->agenda('11:15', 30);   // Aya sudah ada agenda 11.15
        $dua = ['items' => [['variant_id' => $this->v60, 'therapist_id' => $this->aya], ['variant_id' => $this->v60, 'therapist_id' => $this->bela]]];
        // pratinjau ikut jam selesai; jam selesai yang belum masuk akal diabaikan (pesannya saat simpan)
        $cek = fn ($selesai) => $this->getJson('/agenda/cek?'.http_build_query(['tgl' => self::HARI, 'jam' => '10:00', 'selesai' => $selesai, ...$dua]))->assertOk()->json();
        $this->assertSame(['11.00', '12.20'], [$cek('12:20')[1]['start'], $cek('12:20')[1]['end']]);
        $this->assertSame('12.00', $cek('10:30')[1]['end']);

        $this->post('/agenda', $this->payload([...$dua, 'selesai' => '10:30']))->assertSessionHasErrors('selesai');
        $this->post('/agenda', $this->payload([...$dua, 'selesai' => '12:20']))->assertSessionDoesntHaveErrors();
        $this->assertSame(['2026-12-01 04:00:00', '2026-12-01 05:20:00'], array_values((array) DB::table('appointment_items')->orderByDesc('id')->first(['start_at', 'end_at'])));

        // layanan terakhir dipanjangkan sampai menabrak agenda lain terapis yang sama: diblokir
        $this->post('/agenda', $this->payload(['jam' => '10:00', 'items' => [['variant_id' => $this->v60, 'therapist_id' => $this->aya]], 'selesai' => '11:30']))->assertSessionHasErrors('items.0.therapist_id');
    }

    public function test_libur_dan_luar_jam_hanya_peringatan(): void
    {
        $this->as('cs');
        $item = ['variant_id' => $this->v60, 'therapist_id' => $this->bela];       // Bela libur rutin
        $this->getJson('/agenda/cek?'.http_build_query(['tgl' => self::HARI, 'jam' => '10:00', 'items' => [$item, ['variant_id' => $this->v90, 'therapist_id' => $this->aya]]]))
            ->assertOk()->assertExactJson([
                ['status' => 'libur', 'nama' => 'Bela', 'start' => '10.00', 'end' => '11.00'],
                ['status' => 'tersedia', 'nama' => 'Aya', 'start' => '11.00', 'end' => '12.30'],
            ]);

        $this->post('/agenda', $this->payload(['items' => [$item]]))->assertSessionDoesntHaveErrors();     // tetap tersimpan
        $this->assertSame(1, DB::table('appointments')->count());
    }

    public function test_validasi_dan_batas_cabang(): void
    {
        $this->as('cs', $this->a);
        $this->post('/agenda', $this->payload(['items' => []]))->assertSessionHasErrors('items');
        $this->post('/agenda', $this->payload(['jam' => '25:00']))->assertSessionHasErrors('jam');
        $this->post('/agenda', $this->payload(['source' => 'merpati']))->assertSessionHasErrors('source');
        $this->post('/agenda', $this->payload(['items' => [['variant_id' => $this->v60, 'therapist_id' => $this->cici]]]))->assertSessionHasErrors('items.0.therapist_id');  // terapis cabang lain
        DB::table('services')->where('id', $this->service)->update(['is_active' => false]);
        $this->post('/agenda', $this->payload())->assertSessionHasErrors('items.0.variant_id');             // layanan nonaktif
        DB::table('services')->where('id', $this->service)->update(['is_active' => true]);
        $svcB = DB::table('services')->insertGetId(['branch_id' => $this->b, 'category_id' => DB::table('services')->where('id', $this->service)->value('category_id'), 'name' => 'Balinese Massage', 'created_at' => now(), 'updated_at' => now()]);
        $vB = DB::table('service_variants')->insertGetId(['service_id' => $svcB, 'name' => 'Balinese Massage 60 menit', 'duration_min' => 60, 'base_price' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $this->post('/agenda', $this->payload(['items' => [['variant_id' => $vB, 'therapist_id' => $this->aya]]]))->assertSessionHasErrors('items.0.variant_id');   // layanan milik cabang lain
        $this->assertSame(0, DB::table('appointments')->count());

        // CS: branch_id kiriman diabaikan, selalu cabangnya
        $this->post('/agenda', $this->payload(['branch_id' => $this->b]));
        $this->assertSame($this->a, (int) DB::table('appointments')->value('branch_id'));

        // Admin pusat (8 Des): wajib pilih cabang, agenda masuk ke cabang itu; nomor agenda tiap cabang berurutan sendiri
        $this->as('admin');
        $this->post('/agenda', $this->payload(['jam' => '14:00']))->assertSessionHasErrors('branch_id');
        $this->post('/agenda', $this->payload(['jam' => '14:00', 'branch_id' => $this->a]))->assertSessionDoesntHaveErrors();
        $this->assertSame(2, DB::table('appointments')->where('branch_id', $this->a)->count());
        $this->get('/kasir')->assertForbidden();   // tetap tidak bisa menutup transaksi
        $this->as('cs', $this->b);
        $this->post('/agenda', $this->payload(['items' => [['variant_id' => $vB, 'therapist_id' => $this->cici]]]))->assertSessionDoesntHaveErrors();
        $this->assertSame('AG-BBB-261126-0001', DB::table('appointments')->where('branch_id', $this->b)->value('number'));
    }

    public function test_pilihan_bahan_harus_salah_satu_bahan_layanan_itu(): void
    {
        $this->as('cs');
        $p1 = DB::table('products')->insertGetId(['sku' => 'P1', 'name' => 'Gayo Coffee', 'unit' => 'gr', 'created_at' => now(), 'updated_at' => now()]);
        $p2 = DB::table('products')->insertGetId(['sku' => 'P2', 'name' => 'Avocado', 'unit' => 'gr', 'created_at' => now(), 'updated_at' => now()]);
        $p3 = DB::table('products')->insertGetId(['sku' => 'P3', 'name' => 'Aloe', 'unit' => 'gr', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('service_materials')->insert([
            ['service_id' => $this->service, 'product_id' => $p1, 'qty' => 30, 'is_choice' => 1],
            ['service_id' => $this->service, 'product_id' => $p3, 'qty' => 30, 'is_choice' => 1],
        ]);

        $this->post('/agenda', $this->payload(['items' => [['variant_id' => $this->v60, 'therapist_id' => $this->aya, 'options' => [['product_id' => $p2]]]]]))
            ->assertSessionHasErrors('items.0.options');
        $this->post('/agenda', $this->payload(['items' => [['variant_id' => $this->v60, 'therapist_id' => $this->aya, 'options' => [['product_id' => $p1]]]]]))
            ->assertSessionDoesntHaveErrors();
        $this->assertSame([['product_id' => $p1]], json_decode(DB::table('appointment_items')->value('options'), true));
    }

    public function test_bahan_berkelompok_wajib_satu_per_kelompok_sebelum_mulai(): void
    {
        $this->as('cs');
        $p = fn (string $n) => DB::table('products')->insertGetId(['sku' => $n, 'name' => $n, 'unit' => 'ml', 'created_at' => now(), 'updated_at' => now()]);
        [$oilJ, $oilL, $scrubJ, $scrubL] = [$p('Oil Jasmine'), $p('Oil Lavender'), $p('Scrub Jasmine'), $p('Scrub Lavender')];
        DB::table('service_materials')->insert([
            ['service_id' => $this->service, 'product_id' => $oilJ, 'qty' => 10, 'is_choice' => 1, 'choice_group' => 1],
            ['service_id' => $this->service, 'product_id' => $oilL, 'qty' => 10, 'is_choice' => 1, 'choice_group' => 1],
            ['service_id' => $this->service, 'product_id' => $scrubJ, 'qty' => 20, 'is_choice' => 1, 'choice_group' => 2],
            ['service_id' => $this->service, 'product_id' => $scrubL, 'qty' => 20, 'is_choice' => 1, 'choice_group' => 2],
        ]);
        $opsi = fn (array $ids) => $this->payload(['items' => [['variant_id' => $this->v60, 'therapist_id' => $this->aya, 'options' => array_map(fn ($i) => ['product_id' => $i], $ids)]]]);

        $this->post('/agenda', $opsi([$oilJ, $oilL]))->assertSessionHasErrors('items.0.options');   // dua dari kelompok yang sama
        $this->post('/agenda', $opsi([$oilJ]))->assertSessionDoesntHaveErrors();                      // sebagian boleh, sisanya nanti
        $id = (int) DB::table('appointments')->value('id');
        $item = (int) DB::table('appointment_items')->value('id');
        DB::table('appointments')->where('id', $id)->update(['status' => 'arrived']);

        $this->post("/agenda/$id/maju")->assertStatus(422);                                            // Scrub belum dipilih
        $this->post("/agenda/$id/maju", ['bahan' => [$item => [$oilJ, $scrubL]]])->assertSessionDoesntHaveErrors();
        $this->assertSame('in_progress', DB::table('appointments')->where('id', $id)->value('status'));
        $this->assertEqualsCanonicalizing([['product_id' => $oilJ], ['product_id' => $scrubL]], json_decode(DB::table('appointment_items')->value('options'), true));
    }

    public function test_tiap_layanan_bisa_berjam_sendiri_dan_ikut_bergeser_saat_pindah_jadwal(): void
    {
        $this->as('cs');
        $dua = fn (array $kedua) => $this->payload(['items' => [['variant_id' => $this->v60, 'therapist_id' => $this->aya], ['variant_id' => $this->v90, 'therapist_id' => $this->bela, ...$kedua]]]);

        $this->post('/agenda', $dua(['mulai' => '10:30', 'selesai' => '10:00']))->assertSessionHasErrors('items.1.selesai');
        // dua treatment bersamaan dengan terapis berbeda, yang kedua selesai lebih cepat dari durasinya
        $this->post('/agenda', $dua(['mulai' => '10:00', 'selesai' => '11:00']))->assertSessionDoesntHaveErrors();
        $id = (int) DB::table('appointments')->value('id');
        $jam = fn () => DB::table('appointment_items')->orderBy('id')->get(['start_at', 'end_at'])->map(fn ($r) => [$r->start_at, $r->end_at])->all();
        $this->assertSame([['2026-12-01 03:00:00', '2026-12-01 04:00:00'], ['2026-12-01 03:00:00', '2026-12-01 04:00:00']], $jam());

        // terapis yang sama di jam bersamaan tetap ditolak
        $this->post('/agenda', $this->payload(['jam' => '14:00', 'items' => [['variant_id' => $this->v60, 'therapist_id' => $this->aya], ['variant_id' => $this->v60, 'therapist_id' => $this->aya, 'mulai' => '14:00']]]))
            ->assertSessionHasErrors();

        // pindah jadwal 3 jam: jam sendiri ikut bergeser sama banyak, durasi kustom tetap
        $this->post("/agenda/$id/jadwal", ['tgl' => self::HARI, 'jam' => '13:00'])->assertSessionDoesntHaveErrors();
        $this->assertSame([['2026-12-01 06:00:00', '2026-12-01 07:00:00'], ['2026-12-01 06:00:00', '2026-12-01 07:00:00']], $jam());
    }

    public function test_hapus_agenda_apa_pun_statusnya_faktur_tetap_ada(): void
    {
        $u = $this->as('cs');
        $selesai = $this->agenda('10:00', 60, 'done');
        $sale = DB::table('sales')->insertGetId(['invoice_no' => 'KE-T-1', 'branch_id' => $this->a, 'customer_id' => $this->cust, 'appointment_id' => $selesai, 'cashier_id' => $u->id,
            'subtotal' => 200000, 'discount_total' => 0, 'grand_total' => 200000, 'sold_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $batal = $this->agenda('12:00', 60, 'cancelled');
        $lain = $this->agenda('10:00', 60, 'booked', $this->cici, null, $this->b);

        $this->delete("/agenda/$selesai")->assertRedirect();
        $this->delete("/agenda/$batal")->assertRedirect();
        $this->delete("/agenda/$lain")->assertNotFound();                                  // CS cabang lain

        $this->assertSame([$lain], DB::table('appointments')->pluck('id')->map(fn ($i) => (int) $i)->all());
        $this->assertSame(1, DB::table('appointment_items')->count());
        $this->assertNull(DB::table('sales')->where('id', $sale)->value('appointment_id'));   // faktur tetap, tautannya lepas
        $this->assertSame(2, DB::table('audit_logs')->where('action', 'agenda.hapus')->count());
    }

    // ---------- status, batal, tambah layanan

    public function test_status_maju_satu_langkah_dan_tercatat(): void
    {
        $this->as('cs');
        $id = $this->agenda('10:00');
        foreach (['arrived', 'in_progress'] as $s) {
            $this->post("/agenda/$id/maju")->assertRedirect();
            $this->assertSame($s, DB::table('appointments')->where('id', $id)->value('status'));
        }
        // 'Selesai' hanya diset Kasir saat lunas, tidak bisa dimajukan manual
        $this->post("/agenda/$id/maju")->assertStatus(422);
        $this->assertSame('in_progress', DB::table('appointments')->where('id', $id)->value('status'));
        $this->assertSame(['arrived', 'in_progress'], DB::table('appointment_logs')->where('appointment_id', $id)->orderBy('id')->pluck('status')->all());
    }

    // Klik ke-2 (ketukan dobel) ditolak server; dari layar (Inertia) pesannya kembali sebagai errors.aksi, bukan halaman "Oops" 422 mentah
    public function test_penolakan_dari_layar_kembali_sebagai_pesan_bukan_halaman_error(): void
    {
        $this->as('cs');
        $id = $this->agenda('10:00', 60, 'in_progress');

        $this->post("/agenda/$id/maju")->assertStatus(422);   // permintaan biasa (bukan dari layar) tetap 422
        $this->withHeader('X-Inertia', 'true')->post("/agenda/$id/maju")   // header ini menempel ke permintaan berikutnya, jadi paling akhir
            ->assertRedirect()
            ->assertSessionHasErrors('aksi');
        $this->assertStringContainsString('F5', session('errors')->first('aksi'));
    }

    public function test_batal_cukup_konfirmasi_tanpa_alasan_dan_mengikuti_aturan_status(): void
    {
        $cs = $this->as('cs');

        $id = $this->agenda('10:00', 60, 'arrived');
        $this->post("/agenda/$id/batal")->assertRedirect();
        $a = DB::table('appointments')->find($id);
        $this->assertSame(['cancelled', null, $cs->id], [$a->status, $a->cancel_reason_id, (int) $a->cancelled_by]);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'agenda.cancelled')->count());
        $this->post("/agenda/$id/batal")->assertStatus(422);                                                   // sudah batal

        $jalan = $this->agenda('12:00', 60, 'in_progress');
        $this->post("/agenda/$jalan/batal")->assertStatus(422);                                                // sedang dikerjakan

        $booked = $this->agenda('14:00');
        $this->post("/agenda/$booked/batal", ['status' => 'no_show'])->assertRedirect();                        // kiriman status diabaikan, selalu Batal
        $this->assertSame('cancelled', DB::table('appointments')->where('id', $booked)->value('status'));
    }

    public function test_ubah_layanan_belum_dibayar_menggeser_jam_dan_mengecek_bentrok(): void
    {
        $this->as('cs');
        $id = $this->agenda('10:00', 60);
        $this->post("/agenda/$id/layanan", ['items' => [['variant_id' => $this->v60, 'therapist_id' => $this->aya]]])->assertSessionDoesntHaveErrors();   // 11.00-12.00
        [$satu, $dua] = DB::table('appointment_items')->where('appointment_id', $id)->orderBy('start_at')->pluck('id')->all();

        // layanan 1 jadi 90 menit: layanan 2 bergeser ke 11.30-12.30
        $this->post("/agenda/$id/layanan/$satu", ['variant_id' => $this->v90])->assertSessionDoesntHaveErrors();
        $rows = DB::table('appointment_items')->where('appointment_id', $id)->orderBy('start_at')->get();
        $this->assertSame([$this->v90, $this->v60], $rows->pluck('variant_id')->map(fn ($v) => (int) $v)->all());
        $this->assertSame(['2026-12-01 03:00:00', '2026-12-01 04:30:00', '2026-12-01 05:30:00'], [$rows[0]->start_at, $rows[1]->start_at, $rows[1]->end_at]);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'agenda.ubah_layanan')->count());

        // agenda lain Aya jam 13.00: layanan 2 yang bergeser ke 12.30-13.30 bentrok, perubahan ditolak utuh
        $this->agenda('13:00', 60);
        $baru = DB::table('appointment_items')->where('appointment_id', $id)->orderBy('start_at')->value('id');
        $this->post("/agenda/$id/layanan/$baru", ['variant_id' => $this->v60])->assertSessionDoesntHaveErrors();   // balik 60 menit, aman
        $baru = DB::table('appointment_items')->where('appointment_id', $id)->orderBy('start_at')->value('id');
        DB::table('service_variants')->where('id', $this->v90)->update(['duration_min' => 150]);
        $this->post("/agenda/$id/layanan/$baru", ['variant_id' => $this->v90])->assertSessionHasErrors('items.1.therapist_id');
        $this->assertSame(['2026-12-01 04:00:00'], DB::table('appointment_items')->where('appointment_id', $id)->orderBy('start_at')->skip(1)->take(1)->pluck('start_at')->all());

        // item agenda lain = 404, agenda selesai = 422
        $lain = $this->agenda('16:00');
        $this->post("/agenda/$lain/layanan/$baru", ['variant_id' => $this->v60])->assertNotFound();
        DB::table('appointments')->where('id', $id)->update(['status' => 'done']);
        $this->post("/agenda/$id/layanan/$baru", ['variant_id' => $this->v60])->assertStatus(422);
    }

    public function test_tambah_layanan_menyambung_dan_mengecek_bentrok(): void
    {
        $this->as('cs');
        $id = $this->agenda('10:00', 60);
        $this->agenda('11:30', 60, 'booked', $this->aya);                                                      // jam 11.30-12.30 sudah terisi

        $this->post("/agenda/$id/layanan", ['items' => [['variant_id' => $this->v90, 'therapist_id' => $this->aya]]])->assertSessionHasErrors('items.0.therapist_id');
        $this->post("/agenda/$id/layanan", ['items' => [['variant_id' => $this->v60, 'therapist_id' => $this->bela]]])->assertSessionDoesntHaveErrors();   // 11.00-12.00 oleh Bela (libur, hanya peringatan)

        $baru = DB::table('appointment_items')->where('appointment_id', $id)->orderByDesc('id')->first();
        $this->assertSame(['2026-12-01 04:00:00', '2026-12-01 05:00:00'], [$baru->start_at, $baru->end_at]);

        DB::table('appointments')->where('id', $id)->update(['status' => 'done']);
        $this->post("/agenda/$id/layanan", ['items' => [['variant_id' => $this->v60, 'therapist_id' => $this->bela]]])->assertStatus(422);
    }

    // [package_id, ...id baris paket (service_package_items) sesuai urutan $isi (variant_id, harga)]
    private function paket(array $isi): array
    {
        $p = DB::table('service_packages')->insertGetId(['branch_id' => $this->a, 'name' => 'Paket Duo', 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);

        return [$p, ...array_map(fn ($i) => DB::table('service_package_items')->insertGetId(['package_id' => $p, 'variant_id' => $i[0], 'price' => $i[1]]), $isi)];
    }

    public function test_agenda_baru_dengan_paket_membawa_package_item_id_dan_harga_terkunci(): void
    {
        $this->as('cs');
        [$pkg, $i1, $i2] = $this->paket([[$this->v60, 150000], [$this->v90, 250000]]);

        $this->post('/agenda', $this->payload(['items' => [
            ['variant_id' => $this->v60, 'therapist_id' => $this->aya, 'package_item_id' => $i1],
            ['variant_id' => $this->v90, 'therapist_id' => $this->aya, 'package_item_id' => $i2],
        ]]))->assertSessionHasNoErrors();

        $id = DB::table('appointments')->where('customer_id', $this->cust)->value('id');
        $this->assertSame([$i1, $i2], DB::table('appointment_items')->where('appointment_id', $id)->orderBy('id')->pluck('package_item_id')->all());

        $this->get('/agenda?tgl='.self::HARI."&buka=$id")->assertInertia(fn (Assert $p) => $p
            ->where('selected.items.0.package_id', $pkg)->where('selected.items.0.paket_nama', 'Paket Duo')->where('selected.items.0.price', 150000)
            ->where('selected.items.1.package_id', $pkg)->where('selected.items.1.price', 250000)
            ->where('selected.total', 400000));   // bukan harga normal (200000+300000)
    }

    public function test_tambah_layanan_bisa_sekaligus_satu_paket_dan_menolak_paket_variannya_tidak_cocok(): void
    {
        $this->as('cs');
        $id = $this->agenda('10:00', 60);   // v60 polos, 10.00-11.00
        [$pkg, $i1, $i2] = $this->paket([[$this->v60, 150000], [$this->v90, 250000]]);

        $this->post("/agenda/$id/layanan", ['items' => [
            ['variant_id' => $this->v60, 'therapist_id' => $this->aya, 'package_item_id' => $i1],
            ['variant_id' => $this->v90, 'therapist_id' => $this->aya, 'package_item_id' => $i2],
        ]])->assertSessionHasNoErrors();

        $rows = DB::table('appointment_items')->where('appointment_id', $id)->orderBy('id')->pluck('package_item_id');
        $this->assertSame([null, $i1, $i2], $rows->all());

        // $i1 terkunci ke v60, dipakai dengan variant_id v90 ditolak
        $this->post("/agenda/$id/layanan", ['items' => [['variant_id' => $this->v90, 'therapist_id' => $this->aya, 'package_item_id' => $i1]]])
            ->assertSessionHasErrors('items.0.package_item_id');

        // isi paket tidak bisa dihapus satuan: /layanan/{item} tetap ada tapi detail agenda cuma tampilkan tombol hapus seluruh paket
        $this->delete("/agenda/$id/paket/$pkg")->assertSessionDoesntHaveErrors();
        $this->assertSame([null], DB::table('appointment_items')->where('appointment_id', $id)->pluck('package_item_id')->all());   // isi paket terhapus bersamaan, layanan awal tetap

        // paket lain/sudah kosong: 404; satu-satunya layanan tersisa: ditolak (tidak boleh agenda kosong)
        $this->delete("/agenda/$id/paket/$pkg")->assertStatus(404);
    }

    public function test_hapus_paket_ditolak_bila_satu_satunya_layanan_di_agenda(): void
    {
        $this->as('cs');
        [$pkg, $i1, $i2] = $this->paket([[$this->v60, 150000], [$this->v90, 250000]]);
        $this->post('/agenda', $this->payload(['items' => [
            ['variant_id' => $this->v60, 'therapist_id' => $this->aya, 'package_item_id' => $i1],
            ['variant_id' => $this->v90, 'therapist_id' => $this->aya, 'package_item_id' => $i2],
        ]]))->assertSessionHasNoErrors();
        $id = DB::table('appointments')->where('customer_id', $this->cust)->value('id');

        $this->delete("/agenda/$id/paket/$pkg")->assertStatus(422);
        $this->assertSame(2, DB::table('appointment_items')->where('appointment_id', $id)->count());
    }

    public function test_ubah_jam_treatment_molor_menggeser_layanan_sesudahnya_dan_bentrok_hanya_peringatan(): void
    {
        $this->as('cs');
        $id = $this->agenda('10:00', 60, 'done');                                                                 // sudah selesai pun boleh dikoreksi
        DB::table('appointment_items')->insert(['appointment_id' => $id, 'variant_id' => $this->v90, 'therapist_id' => $this->bela, 'start_at' => '2026-12-01 04:00:00', 'end_at' => '2026-12-01 05:30:00']);   // 11.00-12.30
        $lain = $this->agenda('11:30', 60);                                                                       // agenda berikutnya Aya 11.30-12.30
        [$satu, $dua] = DB::table('appointment_items')->where('appointment_id', $id)->orderBy('start_at')->pluck('id')->all();

        // layanan 1 molor: 10.15-11.45, layanan 2 (90 menit) ikut bergeser ke 11.45-13.15; tetap tersimpan walau bentrok dengan agenda Aya 11.30
        $this->post("/agenda/$id/jam/$satu", ['mulai' => '10:15', 'selesai' => '11:45'])->assertSessionDoesntHaveErrors();
        $rows = DB::table('appointment_items')->where('appointment_id', $id)->orderBy('start_at')->get(['start_at', 'end_at']);
        $this->assertSame([['2026-12-01 03:15:00', '2026-12-01 04:45:00'], ['2026-12-01 04:45:00', '2026-12-01 06:15:00']], $rows->map(fn ($r) => [$r->start_at, $r->end_at])->all());
        $this->assertSame('2026-12-01 03:15:00', DB::table('appointments')->where('id', $id)->value('start_at'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'agenda.ubah_jam', 'record_id' => $satu]);

        $nomor = DB::table('appointments')->where('id', $lain)->value('number');
        $this->get("/agenda?tgl=".self::HARI."&buka=$id")->assertInertia(fn (Assert $p) => $p
            ->where('selected.items.0.mulai', '10:15')->where('selected.items.0.selesai', '11:45')->where('selected.items.0.bentrok', ["$nomor 11.30 - 12.30"])
            ->where('selected.items.1.bentrok', []));   // Bela tidak bentrok

        // layanan terakhir: hanya dirinya yang berubah
        $this->post("/agenda/$id/jam/$dua", ['mulai' => '12:00', 'selesai' => '13:00'])->assertSessionDoesntHaveErrors();
        $this->assertSame('2026-12-01 04:45:00', DB::table('appointment_items')->where('id', $satu)->value('end_at'));

        // validasi, item agenda lain, agenda batal
        $this->post("/agenda/$id/jam/$dua", ['mulai' => '13:00', 'selesai' => '12:00'])->assertSessionHasErrors('selesai');
        $this->post("/agenda/$id/jam/$dua", ['mulai' => '25:00', 'selesai' => '12:00'])->assertSessionHasErrors('mulai');
        $this->post("/agenda/$lain/jam/$dua", ['mulai' => '10:00', 'selesai' => '11:00'])->assertNotFound();
        DB::table('appointments')->where('id', $id)->update(['status' => 'cancelled']);
        $this->post("/agenda/$id/jam/$dua", ['mulai' => '10:00', 'selesai' => '11:00'])->assertStatus(422);
    }

    public function test_ganti_terapis_saat_berjalan_menolak_bentrok_dan_mengikuti_faktur(): void
    {
        $this->as('cs');
        $id = $this->agenda('10:00', 60, 'in_progress');
        $item = DB::table('appointment_items')->where('appointment_id', $id)->value('id');
        $this->agenda('10:30', 60, 'booked', $this->bela);                                                       // Bela sibuk 10.30-11.30

        $this->post("/agenda/$id/terapis/$item", ['therapist_id' => $this->bela])->assertSessionHasErrors('therapist_id');
        $this->post("/agenda/$id/terapis/$item", ['therapist_id' => $this->cici])->assertSessionHasErrors('therapist_id');   // cabang lain

        // pengganti kosong: bukan bentrok walau di luar jadwal (peringatan saja); faktur ikut berganti
        $kosong = DB::table('therapists')->insertGetId(['branch_id' => $this->a, 'name' => 'Dewi', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $sale = DB::table('sales')->insertGetId(['invoice_no' => 'INV-T', 'subtotal' => 200000, 'discount_total' => 0, 'grand_total' => 200000, 'branch_id' => $this->a, 'customer_id' => $this->cust, 'appointment_id' => $id, 'status' => 'completed', 'sold_at' => now(), 'cashier_id' => User::factory()->create()->id, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('sale_items')->insert(['sale_id' => $sale, 'item_type' => 'service', 'item_id' => $this->v60, 'item_name' => 'Balinese 60', 'therapist_id' => $this->aya, 'qty' => 1, 'price' => 200000, 'net_amount' => 200000, 'commission_amount' => 30000]);

        $this->post("/agenda/$id/terapis/$item", ['therapist_id' => $kosong])->assertSessionDoesntHaveErrors();
        $this->assertSame($kosong, (int) DB::table('appointment_items')->where('id', $item)->value('therapist_id'));
        $this->assertSame($kosong, (int) DB::table('sale_items')->where('sale_id', $sale)->value('therapist_id'));
        $this->assertSame(30000, (int) DB::table('sale_items')->where('sale_id', $sale)->value('commission_amount'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'agenda.ganti_terapis', 'record_id' => $item]);

        DB::table('appointments')->where('id', $id)->update(['status' => 'done']);
        $this->post("/agenda/$id/terapis/$item", ['therapist_id' => $this->aya])->assertStatus(422);
    }

    public function test_terapis_tambahan_ikut_dicek_bentrok_tampil_di_kalender_dan_bisa_diatur(): void
    {
        $this->as('cs');
        $dewi = DB::table('therapists')->insertGetId(['branch_id' => $this->a, 'name' => 'Dewi', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->agenda('10:00', 60, 'booked', $this->bela);                                                       // Bela sibuk 10.00-11.00
        $dua = fn (string $jam) => $this->payload(['jam' => $jam, 'items' => [['variant_id' => $this->v60, 'therapist_id' => $this->aya, 'tambahan' => [$this->bela]]]]);

        // pratinjau dan simpan menyebut terapis tambahan yang bentrok
        $this->getJson('/agenda/cek?'.http_build_query(['tgl' => self::HARI, 'jam' => '10:00', 'items' => [['variant_id' => $this->v60, 'therapist_id' => $this->aya, 'tambahan' => [$this->bela]]]]))
            ->assertOk()->assertJsonPath('0.status', 'sibuk')->assertJsonPath('0.nama', 'Bela');
        $this->post('/agenda', $dua('10:00'))->assertSessionHasErrors(['items.0.therapist_id' => 'Bela sudah punya agenda pada jam itu. Pilih terapis atau jam lain.']);
        $this->post('/agenda', $dua('11:00'))->assertSessionDoesntHaveErrors();
        $id = (int) DB::table('appointments')->max('id');
        $item = (int) DB::table('appointment_items')->where('appointment_id', $id)->value('id');
        $this->assertSame('sibuk', Jadwal::status($this->bela, Jadwal::utc(self::HARI, '11:30'), Jadwal::utc(self::HARI, '12:30')));   // jadi tambahan = memegang jam itu

        // kalender: blok muncul di kolom Aya dan Bela; detail dan panel menyebut keduanya
        $this->get('/agenda?tgl='.self::HARI.'&buka='.$id)->assertInertia(fn (Assert $p) => $p
            ->where('blok', fn ($b) => collect($b)->where('agenda', $id)->pluck('terapis')->sort()->values()->all() === collect([$this->aya, $this->bela])->sort()->values()->all())
            ->where('selected.items.0.terapis', 'Aya, Bela')->where('selected.items.0.tambahan', [$this->bela]));

        // pindah jadwal membawa terapis tambahan
        $this->post("/agenda/$id/jadwal", ['tgl' => self::HARI, 'jam' => '13:00'])->assertSessionDoesntHaveErrors();
        $item = (int) DB::table('appointment_items')->where('appointment_id', $id)->value('id');
        $this->assertSame([$this->bela], DB::table('appointment_item_therapists')->where('item_id', $item)->pluck('therapist_id')->map(fn ($x) => (int) $x)->all());

        // atur terapis: Bela diganti Dewi; tambahan yang bentrok ditolak
        $this->agenda('13:00', 60, 'booked', $this->cici, null, $this->b);
        $this->post("/agenda/$id/terapis/$item", ['therapist_id' => $this->aya, 'tambahan' => [$this->cici]])->assertSessionHasErrors('therapist_id');   // cabang lain
        $this->post("/agenda/$id/terapis/$item", ['therapist_id' => $this->aya, 'tambahan' => [$dewi]])->assertSessionDoesntHaveErrors();
        $this->assertSame([$dewi], DB::table('appointment_item_therapists')->where('item_id', $item)->pluck('therapist_id')->map(fn ($x) => (int) $x)->all());
        $this->post("/agenda/$id/terapis/$item", ['therapist_id' => $this->aya, 'tambahan' => []])->assertSessionDoesntHaveErrors();
        $this->assertSame(0, DB::table('appointment_item_therapists')->where('item_id', $item)->count());
    }

    public function test_ganti_customer_hanya_sebelum_dibayar_dan_mengosongkan_penanda_wa(): void
    {
        $this->as('cs');
        $id = $this->agenda('10:00', 60, 'arrived');
        DB::table('appointments')->where('id', $id)->update(['confirmation_sent_at' => '2026-11-26 02:00:00', 'reminder_sent_at' => '2026-11-26 02:30:00']);
        $baru = DB::table('customers')->insertGetId(['name' => 'Dewi Pengganti', 'phone' => '6281200000001', 'created_at' => now(), 'updated_at' => now()]);

        $this->post("/agenda/$id/customer", ['customer_id' => 999999])->assertSessionHasErrors('customer_id');   // customer tidak ada
        $this->post("/agenda/$id/customer", ['customer_id' => $baru])->assertSessionDoesntHaveErrors();
        $a = DB::table('appointments')->where('id', $id)->first();
        $this->assertSame($baru, (int) $a->customer_id);
        $this->assertNull($a->confirmation_sent_at);
        $this->assertNull($a->reminder_sent_at);
        $this->assertDatabaseHas('audit_logs', ['action' => 'agenda.ganti_customer', 'record_id' => $id]);
        $this->assertSame($this->a, (int) DB::table('customers')->where('id', $baru)->value('branch_id'));   // cabang pertama terdaftar

        // sudah dibayar: ditolak, customer tetap
        DB::table('sales')->insert(['invoice_no' => 'INV-GC', 'subtotal' => 200000, 'discount_total' => 0, 'grand_total' => 200000, 'branch_id' => $this->a, 'customer_id' => $baru, 'appointment_id' => $id, 'status' => 'completed', 'sold_at' => now(), 'cashier_id' => User::factory()->create()->id, 'created_at' => now(), 'updated_at' => now()]);
        $this->post("/agenda/$id/customer", ['customer_id' => $this->cust])->assertSessionHasErrors('customer_id');
        $this->assertSame($baru, (int) DB::table('appointments')->where('id', $id)->value('customer_id'));

        // agenda ditutup: ditolak
        $tutup = $this->agenda('13:00', 60, 'done');
        $this->post("/agenda/$tutup/customer", ['customer_id' => $baru])->assertStatus(422);
    }

    public function test_cs_tidak_bisa_ganti_customer_agenda_cabang_lain(): void
    {
        $this->as('cs');
        $id = $this->agenda('10:00', 60, 'booked', $this->cici, null, $this->b);
        $this->post("/agenda/$id/customer", ['customer_id' => $this->cust])->assertNotFound();
    }

    public function test_pindah_hari_dan_jam_menyusun_ulang_layanan_dan_mengosongkan_penanda_wa(): void
    {
        $this->as('cs');
        $id = $this->agenda('10:00', 60);
        DB::table('appointment_items')->insert(['appointment_id' => $id, 'variant_id' => $this->v90, 'therapist_id' => $this->aya, 'start_at' => '2026-12-01 04:00:00', 'end_at' => '2026-12-01 05:30:00']);
        DB::table('appointments')->where('id', $id)->update(['confirmation_sent_at' => '2026-11-26 02:00:00']);
        $this->agenda('14:00', 60, 'booked', $this->aya, '2026-12-02');                                          // Aya sibuk 2 Des 14.00-15.00

        $this->post("/agenda/$id/jadwal", ['tgl' => '2026-12-02', 'jam' => '13:30'])->assertSessionHasErrors('items.0.therapist_id');   // layanan 1 (13.30-14.30) bentrok dengan 14.00
        $this->post("/agenda/$id/jadwal", ['tgl' => '2026-11-25', 'jam' => '10:00'])->assertSessionHasErrors('tgl');                       // tanggal lampau

        $this->post("/agenda/$id/jadwal", ['tgl' => '2026-12-02', 'jam' => '15:00'])->assertSessionDoesntHaveErrors();
        $rows = DB::table('appointment_items')->where('appointment_id', $id)->orderBy('start_at')->get(['start_at', 'end_at']);
        $this->assertSame([['2026-12-02 08:00:00', '2026-12-02 09:00:00'], ['2026-12-02 09:00:00', '2026-12-02 10:30:00']], $rows->map(fn ($r) => [$r->start_at, $r->end_at])->all());
        $a = DB::table('appointments')->where('id', $id)->first();
        $this->assertSame('2026-12-02 08:00:00', $a->start_at);
        $this->assertNull($a->confirmation_sent_at);
        $this->assertDatabaseHas('audit_logs', ['action' => 'agenda.pindah_jadwal', 'record_id' => $id]);

        DB::table('appointments')->where('id', $id)->update(['status' => 'in_progress']);
        $this->post("/agenda/$id/jadwal", ['tgl' => '2026-12-03', 'jam' => '10:00'])->assertStatus(422);
    }

    // ---------- tampilan, WA, libur, hak akses

    public function test_index_menyajikan_kalender_panel_dan_detail(): void
    {
        $this->as('cs');
        $this->agenda('10:00', 90, 'done');
        $arrived = $this->agenda('13:00', 60, 'arrived', $this->aya);
        $this->agenda('14:00', 60, 'booked', $this->aya, '2026-12-02');                                        // besok
        DB::table('therapist_leaves')->insert(['therapist_id' => $this->bela, 'date' => self::HARI, 'kind' => 'cuti', 'reason' => 'Acara']);
        DB::table('therapists')->insert(['branch_id' => $this->a, 'name' => 'Zeta', 'is_active' => false, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('appointments')->where('id', $arrived)->update(['reminder_sent_at' => '2026-12-01 02:00:00']);

        $this->get('/agenda?tgl='.self::HARI.'&buka='.$arrived)->assertInertia(fn (Assert $p) => $p
            ->component('Agenda/Index')
            ->where('tgl', self::HARI)->where('jumlah', 2)
            ->has('terapis', 2)                                                                              // Aya + Bela; Zeta nonaktif tanpa agenda disembunyikan
            ->where('terapis.0.tipe', 'kerja')->where('terapis.0.mulai', 600)->where('terapis.0.selesai', 1080)
            ->where('terapis.1.tipe', 'cuti')->where('terapis.1.alasan', 'Acara')
            ->has('blok', 2)->where('blok.0.s', 600)->where('blok.0.e', 690)->where('blok.0.layanan', 'Balinese Massage 60')
            ->where('rentang', ['dari' => 600, 'sampai' => 1080])
            ->has('belumBayar', 1)->where('belumBayar.0.total', 200000)
            ->where('besok.tgl', '2026-12-02')->has('besok.rows', 1)
            ->where('besok.rows.0.jam', '14.00')->where('besok.rows.0.terkirim', null)
            ->where('besok.rows.0.wa', fn ($u) => str_starts_with($u, 'https://wa.me/6281234567890?text=') && str_contains($u, 'Sari%20Test'))
            ->where('selected.id', $arrived)->where('selected.customer.kunjungan', 3 + 1 + 1)               // 3 Zenwel + 1 agenda selesai + ini
            ->where('selected.total', 200000)->where('selected.waJenis', 'konfirmasi')
            ->has('form.variants', 2)->has('form.terapis', 2)->missing('form.alasan'));

        $this->get('/agenda?customer='.$this->cust)->assertInertia(fn (Assert $p) => $p->where('form.customer.name', 'Sari Test')->where('form.customer.zenwel_visits', 3));   // dari tombol Buat agenda di Customer
        $this->get('/agenda?tgl=ngawur')->assertInertia(fn (Assert $p) => $p->where('tgl', '2026-11-26'));   // tanggal rusak -> hari ini
    }

    public function test_reservasi_besok_satu_baris_per_pelanggan_dan_satu_tombol_wa_mencatat_semua_agendanya(): void
    {
        $this->as('cs');
        $x = $this->agenda('10:00', 60, 'booked', $this->aya, '2026-12-02');
        $y = $this->agenda('14:00', 60, 'booked', $this->bela, '2026-12-02');   // pelanggan yang sama, agenda terpisah

        $this->get('/agenda?tgl='.self::HARI)->assertInertia(fn (Assert $p) => $p
            ->has('besok.rows', 1)->where('besok.rows.0.ids', [$x, $y])->where('besok.rows.0.jam', '10.00')
            ->where('besok.rows.0.wa', fn ($u) => str_contains($u, '14.00')));

        $this->post("/agenda/$x/wa", ['jenis' => 'pengingat', 'ids' => [$x, $y]])->assertRedirect();
        $this->assertSame(2, DB::table('appointments')->whereIn('id', [$x, $y])->whereNotNull('reminder_sent_at')->count());
    }

    public function test_hapus_layanan_jam_lain_tidak_bergeser_layanan_terakhir_dan_yang_sudah_dibayar_ditolak(): void
    {
        $this->as('cs');
        $id = $this->agenda('10:00', 60);
        DB::table('appointment_items')->insert(['appointment_id' => $id, 'variant_id' => $this->v90, 'therapist_id' => $this->bela, 'start_at' => '2026-12-01 04:00:00', 'end_at' => '2026-12-01 05:30:00']);   // 11.00-12.30
        [$satu, $dua] = DB::table('appointment_items')->where('appointment_id', $id)->orderBy('start_at')->pluck('id')->all();

        // detail membawa tanggal agenda (dipakai Reschedule)
        $this->get('/agenda?tgl='.self::HARI.'&buka='.$id)->assertInertia(fn (Assert $p) => $p->where('selected.tgl', self::HARI));

        // layanan pertama dihapus: layanan kedua tetap 11.00 (tidak bergeser), jam mulai agenda ikut layanan yang tersisa
        $this->delete("/agenda/$id/layanan/$satu")->assertSessionDoesntHaveErrors();
        $this->assertSame(['2026-12-01 04:00:00'], DB::table('appointment_items')->where('appointment_id', $id)->pluck('start_at')->all());
        $this->assertSame('2026-12-01 04:00:00', DB::table('appointments')->where('id', $id)->value('start_at'));
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'agenda.hapus_layanan')->count());

        // layanan terakhir tidak bisa dihapus
        $this->delete("/agenda/$id/layanan/$dua")->assertStatus(422);
        $this->assertSame(1, DB::table('appointment_items')->where('appointment_id', $id)->count());

        // sudah dibayar: ditolak walau layanannya lebih dari satu
        DB::table('appointment_items')->insert(['appointment_id' => $id, 'variant_id' => $this->v60, 'therapist_id' => $this->aya, 'start_at' => '2026-12-01 05:30:00', 'end_at' => '2026-12-01 06:30:00']);
        DB::table('sales')->insert(['invoice_no' => 'INV-H', 'subtotal' => 200000, 'discount_total' => 0, 'grand_total' => 200000, 'branch_id' => $this->a, 'customer_id' => $this->cust, 'appointment_id' => $id, 'status' => 'completed', 'sold_at' => now(), 'cashier_id' => User::factory()->create()->id, 'created_at' => now(), 'updated_at' => now()]);
        $this->delete("/agenda/$id/layanan/$dua")->assertStatus(422);
        $this->assertSame(2, DB::table('appointment_items')->where('appointment_id', $id)->count());
    }

    public function test_terapis_nonaktif_yang_hanya_punya_agenda_batal_tidak_dapat_kolom(): void
    {
        $this->as('cs');
        $zeta = DB::table('therapists')->insertGetId(['branch_id' => $this->a, 'name' => 'Zeta', 'is_active' => false, 'created_at' => now(), 'updated_at' => now()]);
        $this->agenda('11:00', 60, 'cancelled', $zeta);
        $this->agenda('11:00', 60, 'no_show', $zeta);
        $this->agenda('12:00', 60, 'booked', $this->aya);

        // agenda batal dan tidak datang tidak ditampilkan di kalender (keputusan user 11 Des), dan Zeta tidak lagi punya kolom
        $this->get('/agenda?tgl='.self::HARI)->assertInertia(fn (Assert $p) => $p->has('terapis', 2)->has('blok', 1));

        // detail agenda batal tidak lagi memberi tanda bentrok dengan agenda aktif di jam yang sama; agenda aktif itu sendiri tetap diberi tanda
        $batal = $this->agenda('12:00', 60, 'cancelled', $this->aya);
        $this->get('/agenda?tgl='.self::HARI.'&buka='.$batal)->assertInertia(fn (Assert $p) => $p->where('selected.items.0.bentrok', []));

        // begitu Zeta punya agenda aktif di hari itu, kolomnya muncul
        $this->agenda('14:00', 60, 'booked', $zeta);
        $this->get('/agenda?tgl='.self::HARI)->assertInertia(fn (Assert $p) => $p->has('terapis', 3));
    }

    public function test_wa_tercatat_dan_jenis_berganti_setelah_konfirmasi(): void
    {
        $this->as('cs');
        $id = $this->agenda('10:00');
        $this->post("/agenda/$id/wa", ['jenis' => 'ngawur'])->assertSessionHasErrors('jenis');
        $this->post("/agenda/$id/wa", ['jenis' => 'konfirmasi'])->assertRedirect();
        $a = DB::table('appointments')->find($id);
        $this->assertNotNull($a->confirmation_sent_at);
        $this->assertNull($a->reminder_sent_at);

        $this->get("/agenda?tgl=".self::HARI."&buka=$id")->assertInertia(fn (Assert $p) => $p->where('selected.waJenis', 'pengingat'));
        $this->post("/agenda/$id/wa", ['jenis' => 'pengingat']);
        $this->assertNotNull(DB::table('appointments')->where('id', $id)->value('reminder_sent_at'));
    }

    public function test_cs_hanya_menyentuh_agenda_cabangnya(): void
    {
        $lain = $this->agenda('10:00', 60, 'booked', $this->cici, null, $this->b);
        $this->as('cs', $this->a);
        $this->post("/agenda/$lain/maju")->assertNotFound();
        $this->post("/agenda/$lain/batal")->assertNotFound();
        $this->post("/agenda/$lain/layanan", ['items' => [['variant_id' => $this->v60, 'therapist_id' => $this->cici]]])->assertNotFound();
        $this->post("/agenda/$lain/wa", ['jenis' => 'konfirmasi'])->assertNotFound();
        $this->get("/agenda?tgl=".self::HARI."&buka=$lain")->assertInertia(fn (Assert $p) => $p->where('selected', null));   // detail cabang lain tidak bocor
    }

    public function test_libur_terapis_diatur_cs_di_cabangnya(): void
    {
        $this->as('cs', $this->a);
        $this->post('/agenda/libur', ['therapist_id' => $this->aya, 'date' => self::HARI, 'kind' => 'cuti', 'reason' => 'Acara'])->assertRedirect();
        $this->assertSame('cuti', DB::table('therapist_leaves')->where(['therapist_id' => $this->aya, 'date' => self::HARI])->value('kind'));
        $this->post('/agenda/libur', ['therapist_id' => $this->aya, 'date' => self::HARI, 'kind' => 'libur'])->assertRedirect();      // menimpa, bukan duplikat
        $this->assertSame(['libur'], DB::table('therapist_leaves')->where('therapist_id', $this->aya)->pluck('kind')->all());
        $this->assertSame(2, DB::table('audit_logs')->where('action', 'terapis.libur')->count());

        $this->post('/agenda/libur', ['therapist_id' => $this->aya, 'date' => '2026-11-25', 'kind' => 'libur'])->assertSessionHasErrors('date');   // kemarin
        $this->post('/agenda/libur', ['therapist_id' => $this->cici, 'date' => self::HARI, 'kind' => 'libur'])->assertNotFound();               // cabang lain
        $this->delete('/agenda/libur', ['therapist_id' => $this->cici, 'date' => self::HARI])->assertNotFound();

        $this->delete('/agenda/libur', ['therapist_id' => $this->aya, 'date' => self::HARI])->assertRedirect();
        $this->assertSame(0, DB::table('therapist_leaves')->count());
    }

    public function test_owner_tidak_punya_akses_agenda(): void
    {
        $id = $this->agenda('10:00');
        $this->as('owner');
        $this->get('/agenda')->assertForbidden();
        $this->post('/agenda', $this->payload())->assertForbidden();
        $this->post("/agenda/$id/maju")->assertForbidden();
        $this->post('/agenda/libur', ['therapist_id' => $this->aya, 'date' => self::HARI, 'kind' => 'libur'])->assertForbidden();
        $this->getJson('/agenda/cek')->assertForbidden();
    }

    public function test_customer_beragenda_tidak_bisa_dihapus_dan_agenda_ikut_saat_digabung(): void
    {
        $id = $this->agenda('10:00');
        $dup = DB::table('customers')->insertGetId(['name' => 'Sari T.', 'phone' => '6281999000111', 'created_at' => now(), 'updated_at' => now()]);
        $this->as('admin');

        $this->delete("/customer/{$this->cust}")->assertSessionHasErrors('hapus');
        $this->post("/customer/$dup/gabung", ['target_id' => $this->cust]);
        $this->assertDatabaseMissing('customers', ['id' => $dup]);

        $dupAgenda = $this->agenda('14:00');
        DB::table('appointments')->where('id', $dupAgenda)->update(['customer_id' => DB::table('customers')->insertGetId(['name' => 'Dup', 'phone' => '6281999000222', 'created_at' => now(), 'updated_at' => now()])]);
        $d2 = (int) DB::table('appointments')->where('id', $dupAgenda)->value('customer_id');
        $this->post("/customer/$d2/gabung", ['target_id' => $this->cust]);
        $this->assertSame($this->cust, (int) DB::table('appointments')->where('id', $dupAgenda)->value('customer_id'));
        $this->assertNotNull($id);
    }
}
