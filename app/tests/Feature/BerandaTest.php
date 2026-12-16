<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\Setting;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

// Beranda: kartu, seri harian, agenda 7 hari ke depan, top layanan/produk. Hari ini 26 Nov 2026 10.00 WIB.
class BerandaTest extends TestCase
{
    use RefreshDatabase;

    protected int $a;
    protected int $b;
    protected int $v;
    protected int $vB;
    protected int $cust;
    protected int $ter;
    protected User $cs;
    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-26 03:00:00');
        $this->a = DB::table('branches')->insertGetId(['code' => 'AAA', 'name' => 'Kimaya A', 'created_at' => now(), 'updated_at' => now()]);
        $this->b = DB::table('branches')->insertGetId(['code' => 'BBB', 'name' => 'Kimaya B', 'created_at' => now(), 'updated_at' => now()]);
        $cat = DB::table('service_categories')->insertGetId(['name' => 'Massage', 'created_at' => now(), 'updated_at' => now()]);
        $svc = DB::table('services')->insertGetId(['branch_id' => $this->a, 'category_id' => $cat, 'name' => 'Balinese Massage', 'created_at' => now(), 'updated_at' => now()]);
        $this->v = DB::table('service_variants')->insertGetId(['service_id' => $svc, 'name' => 'Balinese 60', 'duration_min' => 60, 'base_price' => 200000, 'created_at' => now(), 'updated_at' => now()]);
        // cabang B punya layanan sendiri dengan harga lebih mahal
        $svcB = DB::table('services')->insertGetId(['branch_id' => $this->b, 'category_id' => $cat, 'name' => 'Balinese Massage', 'created_at' => now(), 'updated_at' => now()]);
        $this->vB = DB::table('service_variants')->insertGetId(['service_id' => $svcB, 'name' => 'Balinese 60', 'duration_min' => 60, 'base_price' => 300000, 'created_at' => now(), 'updated_at' => now()]);
        $this->ter = DB::table('therapists')->insertGetId(['branch_id' => $this->a, 'name' => 'Aya', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->cust = DB::table('customers')->insertGetId(['name' => 'Sari Test', 'phone' => '6281234567890', 'created_at' => now(), 'updated_at' => now()]);
        $this->cs = User::factory()->create(['role' => 'cs', 'branch_id' => $this->a]);
        $this->admin = User::factory()->create(['role' => 'admin']);
    }

    // Admin memilih cabang sekali: halaman lain tanpa ?cabang= ikut cabang itu; ?cabang=0 = semua cabang (halaman per cabang jatuh ke cabang pertama)
    public function test_pilihan_cabang_admin_diingat_saat_pindah_halaman(): void
    {
        $this->actingAs($this->admin);
        $this->get("/?cabang={$this->b}")->assertInertia(fn (Assert $p) => $p->where('cabang', $this->b));
        $this->get('/komisi')->assertInertia(fn (Assert $p) => $p->where('cabang', $this->b));
        $this->get('/produk')->assertInertia(fn (Assert $p) => $p->where('cabang', $this->b));
        $this->get('/agenda')->assertInertia(fn (Assert $p) => $p->where('cabang', $this->b));
        $this->get('/')->assertInertia(fn (Assert $p) => $p->where('cabang', $this->b));

        $this->get('/?cabang=0')->assertInertia(fn (Assert $p) => $p->where('cabang', null));
        $this->get('/komisi')->assertInertia(fn (Assert $p) => $p->where('cabang', $this->a));

        // CS tetap terkunci ke cabangnya walau sesi admin lain berbeda
        $this->actingAs($this->cs);
        $this->get("/agenda?cabang={$this->b}")->assertInertia(fn (Assert $p) => $p->where('cabang', $this->a));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    protected function agenda(int $cabang, string $status, string $waktuUtc): int
    {
        $id = DB::table('appointments')->insertGetId(['number' => 'AG-'.uniqid(), 'branch_id' => $cabang, 'customer_id' => $this->cust, 'start_at' => $waktuUtc, 'status' => $status, 'created_by' => $this->cs->id, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('appointment_items')->insert(['appointment_id' => $id, 'variant_id' => $cabang === $this->b ? $this->vB : $this->v, 'therapist_id' => $this->ter, 'start_at' => $waktuUtc, 'end_at' => Carbon::parse($waktuUtc)->addHour()]);

        return $id;
    }

    protected function faktur(int $cabang, string $waktuUtc, int $qty = 1, string $tipe = 'service'): void
    {
        $sale = DB::table('sales')->insertGetId(['invoice_no' => 'INV-'.uniqid(), 'branch_id' => $cabang, 'customer_id' => $this->cust, 'cashier_id' => $this->cs->id, 'status' => 'completed', 'sold_at' => $waktuUtc, 'subtotal' => 200000 * $qty, 'discount_total' => 0, 'tax_total' => 0, 'service_total' => 0, 'grand_total' => 200000 * $qty, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('sale_items')->insert(['sale_id' => $sale, 'item_type' => $tipe, 'item_id' => $this->v, 'item_name' => 'Balinese 60', 'qty' => $qty, 'price' => 200000, 'discount' => 0, 'net_amount' => 200000 * $qty]);
    }

    public function test_semua_role_boleh_dan_cs_terkunci_cabangnya(): void
    {
        $this->actingAs($this->cs)->get('/')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Beranda')->where('cabang', $this->a)->has('branches', 1));
        $this->get("/?cabang={$this->b}")->assertInertia(fn (Assert $p) => $p->where('cabang', $this->a));
        $this->actingAs($this->admin)->get('/')->assertInertia(fn (Assert $p) => $p->where('cabang', null)->has('branches', 2));
        $this->get("/?cabang={$this->b}&hari=30")->assertInertia(fn (Assert $p) => $p->where('cabang', $this->b)->where('hari', 30)->has('seri', 30));
        $this->get('/?hari=99')->assertInertia(fn (Assert $p) => $p->where('hari', 7)->has('seri', 7));   // nilai di luar 7/14/30 jadi 7
        // rentang bebas: hari 0, seri sepanjang rentang, tanggal terbalik ditukar, agenda akan datang tetap mulai hari ini
        $this->get('/?dari=2026-11-20&sampai=2026-10-01')->assertInertia(fn (Assert $p) => $p->where('hari', 0)->where('dari', '2026-10-01')->where('sampai', '2026-11-20')->has('seri', 51)->where('akan.0.tgl', '2026-11-26'));
        $this->get('/?dari=2024-01-01&sampai=2026-11-26')->assertInertia(fn (Assert $p) => $p->where('dari', '2025-11-26')->has('seri', 366));   // maks 366 hari
    }

    public function test_kartu_dan_seri_penjualan_serta_nilai_agenda(): void
    {
        $this->faktur($this->a, '2026-11-26 03:00:00');                                   // hari ini 10.00 WIB, 200rb
        $this->faktur($this->a, '2026-11-24 20:00:00');                                   // 25 Nov 03.00 WIB (batas hari WIB)
        $this->faktur($this->a, '2026-11-10 03:00:00');                                   // di luar 7 hari
        $void = DB::table('sales')->insertGetId(['invoice_no' => 'V', 'branch_id' => $this->a, 'cashier_id' => $this->cs->id, 'status' => 'void', 'sold_at' => '2026-11-26 03:00:00', 'subtotal' => 999000, 'discount_total' => 0, 'tax_total' => 0, 'service_total' => 0, 'grand_total' => 999000, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('sales')->insert(['invoice_no' => 'U', 'branch_id' => $this->a, 'cashier_id' => $this->cs->id, 'status' => 'unpaid', 'origin' => 'zenwel', 'sold_at' => '2026-11-26 03:00:00', 'subtotal' => 150000, 'discount_total' => 0, 'tax_total' => 0, 'service_total' => 0, 'grand_total' => 150000, 'created_at' => now(), 'updated_at' => now()]);   // belum lunas ikut (seperti Zenwel)
        $this->agenda($this->a, 'done', '2026-11-25 03:00:00');                           // 200rb (harga dasar)
        $this->agenda($this->b, 'booked', '2026-11-25 03:00:00');                         // 300rb (harga cabang B)
        $this->agenda($this->a, 'cancelled', '2026-11-25 03:00:00');                      // tidak dihitung

        $this->actingAs($this->admin)->get('/')->assertInertia(fn (Assert $p) => $p
            ->where('kartu.penjualan', 550000)->where('kartu.agenda', 500000)
            ->where('seri', fn ($s) => collect($s)->firstWhere('tgl', '2026-11-25')['penjualan'] === 200000 && collect($s)->firstWhere('tgl', '2026-11-26')['penjualan'] === 350000 && collect($s)->firstWhere('tgl', '2026-11-25')['agenda'] === 500000));
        $this->get("/?cabang={$this->b}")->assertInertia(fn (Assert $p) => $p->where('kartu.penjualan', 0)->where('kartu.agenda', 300000));
    }

    public function test_agenda_akan_datang_dan_dibatalkan(): void
    {
        $this->agenda($this->a, 'booked', '2026-11-26 07:00:00');                         // hari ini
        $this->agenda($this->a, 'booked', '2026-11-28 03:00:00');
        $this->agenda($this->a, 'cancelled', '2026-11-28 05:00:00');
        $this->agenda($this->a, 'booked', '2026-12-03 03:00:00');                         // hari ke-8, di luar jendela
        $this->agenda($this->b, 'booked', '2026-11-27 03:00:00');                         // cabang lain

        $this->actingAs($this->cs)->get('/')->assertInertia(fn (Assert $p) => $p
            ->where('kartu.akan', 3)->where('kartu.ok', 2)->where('kartu.batal', 1)->has('akan', 7)
            ->where('akan.0', ['tgl' => '2026-11-26', 'ok' => 1, 'batal' => 0])->where('akan.2', ['tgl' => '2026-11-28', 'ok' => 1, 'batal' => 1]));
    }

    public function test_teratas_dengan_arah_dan_aktivitas(): void
    {
        $this->faktur($this->a, '2026-11-26 03:00:00', 3);                                // periode ini 3
        $this->faktur($this->a, '2026-11-18 03:00:00', 1);                                // periode lalu 1 -> naik
        $this->faktur($this->a, '2026-11-25 03:00:00', 2, 'product');
        $this->faktur($this->a, '2026-11-17 03:00:00', 2, 'product');                     // sama -> arah 0
        $ag = $this->agenda($this->a, 'arrived', '2026-11-26 04:00:00');

        $this->actingAs($this->cs)->get('/')->assertInertia(fn (Assert $p) => $p
            ->where('layanan.0', ['nama' => 'Balinese 60', 'n' => 3, 'arah' => 1])
            ->where('produk.0', ['nama' => 'Balinese 60', 'n' => 2, 'arah' => 0])
            ->where('aktivitas.0.id', $ag)->where('aktivitas.0.layanan', 'Balinese 60')->where('aktivitas.0.nilai', 200000)->where('aktivitas.0.tambahan', 0));
    }

    // ---------- ulang tahun hari ini (26 Nov WIB)

    private function member(string $nama, string $hp, ?string $lahir, ?int $cabang, ?string $kartu = 'MC-'): int
    {
        return DB::table('customers')->insertGetId(['name' => $nama, 'phone' => $hp, 'birth_date' => $lahir, 'branch_id' => $cabang, 'member_id' => $kartu ? $kartu.$hp : null, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_ulang_tahun_hanya_member_ber_hp_per_cabang_dengan_ajakan_klaim(): void
    {
        Setting::put('membership', [...Setting::get('membership'), 'birthday_variants' => [$this->a => $this->v]]);
        $ina = $this->member('Ina Ultah', '6281100000001', '1990-11-26', $this->a);
        $this->member('Bukan Member', '6281100000002', '1990-11-26', $this->a, null);                 // tanpa Magic Card
        $this->member('Lain Hari', '6281100000003', '1990-11-27', $this->a);                          // lahir besok
        $this->member('Cabang B', '6281100000004', '1985-11-26', $this->b);
        $this->member('Tanpa Cabang', '6281100000005', '1985-11-26', null);

        $this->actingAs($this->cs)->get('/')->assertInertia(fn (Assert $p) => $p
            ->has('ultah', 1)->where('ultah.0.id', $ina)->where('ultah.0.terkirim', null)->where('ultah.0.klaim', false)
            ->where('ultah.0.wa', fn ($u) => str_contains(rawurldecode($u), 'Ina Ultah') && str_contains(rawurldecode($u), 'Balinese Massage 60 menit') && str_contains(rawurldecode($u), '26 Des 2026') && str_contains(rawurldecode($u), 'Kimaya A')));

        // Admin semua cabang melihat semuanya (termasuk yang tanpa cabang); cabang B belum mengatur treatment -> tulisan umum
        $this->actingAs($this->admin)->get('/?cabang=0')->assertInertia(fn (Assert $p) => $p->has('ultah', 3)
            ->where('ultah.0.wa', fn ($u) => str_contains(rawurldecode($u), 'treatment ulang tahun') && str_contains(rawurldecode($u), 'Kimaya B')));
        $this->actingAs($this->admin)->get("/?cabang={$this->b}")->assertInertia(fn (Assert $p) => $p->has('ultah', 1));
    }

    public function test_ulang_tahun_ditandai_terkirim_dan_klaim_dan_owner_tidak_melihat(): void
    {
        $ina = $this->member('Ina Ultah', '6281100000001', '1990-11-26', $this->a);
        $ani = $this->member('Ani Klaim', '6281100000002', '1991-11-26', $this->a);
        DB::table('birthday_claims')->insert(['customer_id' => $ani, 'year' => 2026]);

        $this->actingAs($this->cs)->post("/ultah/$ina")->assertRedirect();
        $this->actingAs($this->cs)->post("/ultah/$ina")->assertRedirect();                          // dua kali tetap satu catatan
        $this->assertSame(1, DB::table('birthday_wa_sent')->where('customer_id', $ina)->count());
        $this->actingAs($this->cs)->get('/')->assertInertia(fn (Assert $p) => $p->where('ultah.0.nama', 'Ani Klaim')->where('ultah.0.klaim', true)
            ->where('ultah.1.nama', 'Ina Ultah')->where('ultah.1.terkirim', fn ($t) => (bool) preg_match('/^\\d{2}\\.\\d{2}$/', (string) $t)));

        // CS tidak bisa menandai member cabang lain
        $b = $this->member('Cabang B', '6281100000004', '1985-11-26', $this->b);
        $this->actingAs($this->cs)->post("/ultah/$b")->assertNotFound();
        // Owner hanya memantau: tanpa kartu, tanpa aksi
        $owner = User::factory()->create(['role' => 'owner']);
        $this->actingAs($owner)->get('/')->assertInertia(fn (Assert $p) => $p->has('ultah', 0));
        $this->actingAs($owner)->post("/ultah/$ina")->assertForbidden();
    }

    public function test_lahir_29_februari_dirayakan_28_februari_tahun_bukan_kabisat(): void
    {
        Carbon::setTestNow('2027-02-28 03:00:00');                                                   // 2027 bukan kabisat
        $this->member('Kabisat', '6281100000009', '1992-02-29', $this->a);
        $this->actingAs($this->cs)->get('/')->assertInertia(fn (Assert $p) => $p->has('ultah', 1)->where('ultah.0.nama', 'Kabisat'));
        Carbon::setTestNow('2028-02-28 03:00:00');                                                   // 2028 kabisat: tunggu tanggal 29
        $this->actingAs($this->cs)->get('/')->assertInertia(fn (Assert $p) => $p->has('ultah', 0));
    }
}
