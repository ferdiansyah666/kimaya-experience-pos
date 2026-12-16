<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\Setting;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

// Tab Ulang tahun di Customer (masa benefit sebulan sejak tanggal lahir, tombol Follow WA) dan pop-up harian. Hari ini 26 Nov 2026 10.00 WIB.
class CustomerUlangTahunTest extends TestCase
{
    use RefreshDatabase;

    private int $a;
    private int $b;
    private User $cs;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-26 03:00:00');
        $this->a = DB::table('branches')->insertGetId(['code' => 'AAA', 'name' => 'Kimaya A', 'created_at' => now(), 'updated_at' => now()]);
        $this->b = DB::table('branches')->insertGetId(['code' => 'BBB', 'name' => 'Kimaya B', 'created_at' => now(), 'updated_at' => now()]);
        $this->cs = User::factory()->create(['role' => 'cs', 'branch_id' => $this->a]);
        $this->admin = User::factory()->create(['role' => 'admin']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function member(string $nama, string $hp, ?string $lahir, ?int $cabang, ?string $kartu = 'MC-'): int
    {
        return DB::table('customers')->insertGetId(['name' => $nama, 'phone' => $hp, 'birth_date' => $lahir, 'branch_id' => $cabang, 'member_id' => $kartu ? $kartu.$hp : null, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function agenda(int $customer, int $cabang, string $status = 'booked'): void
    {
        DB::table('appointments')->insert(['number' => 'T-'.uniqid(), 'branch_id' => $cabang, 'customer_id' => $customer, 'start_at' => '2026-11-20 03:00:00', 'status' => $status,
            'created_by' => $this->cs->id, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_tab_berisi_member_masa_benefit_per_cabang_belum_di_follow_di_atas_dengan_ajakan_klaim(): void
    {
        $baru = $this->member('Ina Baru', '6281100000001', '1990-11-26', $this->a);                   // lahir hari ini
        $lama = $this->member('Lia Lama', '6281100000002', '1990-11-10', $this->a);                   // masa benefit s.d. 10 Des
        $this->member('Lewat', '6281100000003', '1990-10-20', $this->a);                              // masa benefit berakhir 20 Nov
        $this->member('Bukan Member', '6281100000004', '1990-11-26', $this->a, null);
        $this->member('Cabang B', '6281100000005', '1990-11-26', $this->b);
        $dariAgenda = $this->member('Agenda A', '6281100000006', '1990-11-15', null);                 // tanpa cabang: ikut cabang agenda terakhir
        $this->agenda($dariAgenda, $this->a);
        $this->member('Tanpa Cabang', '6281100000007', '1990-11-15', null);
        DB::table('birthday_wa_sent')->insert(['customer_id' => $lama, 'year' => 2026]);               // sudah di-follow: turun ke bawah

        $this->actingAs($this->cs)->get('/customer?tab=ulangtahun')->assertInertia(fn (Assert $p) => $p
            ->where('customers.total', 3)->where('customers.rows.0.id', $baru)->where('customers.rows.1.name', 'Agenda A')->where('customers.rows.2.id', $lama)
            ->where('customers.rows.0.wa_at', null)->where('customers.rows.0.klaim', false)->where('customers.rows.0.cabang_nama', 'Kimaya A')
            ->where('customers.rows.0.lahir_mulai', '2026-11-26')->where('customers.rows.2.wa_at', fn ($t) => $t !== null)
            ->where('customers.rows.0.wa', fn ($u) => str_contains(rawurldecode($u), 'Halo Ina Baru') && str_contains(rawurldecode($u), 'treatment ulang tahun') && str_contains(rawurldecode($u), '26 Des 2026')));

        // Admin melihat semua cabang, termasuk member tanpa cabang sama sekali; tab lain tidak dibatasi cabang untuk CS
        $this->actingAs($this->admin)->get('/customer?tab=ulangtahun')->assertInertia(fn (Assert $p) => $p->where('customers.total', 5));
        $this->actingAs($this->cs)->get('/customer?tab=member')->assertInertia(fn (Assert $p) => $p->where('customers.total', 6)->missing('customers.rows.0.wa'));
    }

    public function test_pesan_memakai_treatment_gratis_cabang_dan_klaim_ditandai(): void
    {
        $cat = DB::table('service_categories')->insertGetId(['name' => 'Massage', 'created_at' => now(), 'updated_at' => now()]);
        $svc = DB::table('services')->insertGetId(['branch_id' => $this->a, 'category_id' => $cat, 'name' => 'Balinese Massage', 'created_at' => now(), 'updated_at' => now()]);
        $v = DB::table('service_variants')->insertGetId(['service_id' => $svc, 'name' => 'Balinese 60', 'duration_min' => 60, 'base_price' => 200000, 'created_at' => now(), 'updated_at' => now()]);
        Setting::put('membership', [...Setting::get('membership'), 'birthday_variants' => [$this->a => $v]]);
        $m = $this->member('Ina Baru', '6281100000001', '1990-11-26', $this->a);
        $k = $this->member('Ani Klaim', '6281100000002', '1990-11-20', $this->a);
        DB::table('birthday_claims')->insert(['customer_id' => $k, 'year' => 2026]);

        $this->actingAs($this->cs)->get('/customer?tab=ulangtahun')->assertInertia(fn (Assert $p) => $p
            ->where('customers.rows.0.id', $m)->where('customers.rows.0.wa', fn ($u) => str_contains(rawurldecode($u), 'Balinese Massage 60 menit'))
            ->where('customers.rows.1.id', $k)->where('customers.rows.1.klaim', true));
    }

    public function test_follow_wa_menandai_sekali_dan_dibatasi_cabang_dan_masa_benefit(): void
    {
        $m = $this->member('Ina Baru', '6281100000001', '1990-11-26', $this->a);
        $this->actingAs($this->cs)->post("/customer/$m/follow-wa")->assertRedirect();
        $this->actingAs($this->cs)->post("/customer/$m/follow-wa")->assertRedirect();                 // dua kali tetap satu catatan
        $this->assertSame(1, DB::table('birthday_wa_sent')->where(['customer_id' => $m, 'year' => 2026, 'sent_by' => $this->cs->id])->count());

        $lain = $this->member('Cabang B', '6281100000005', '1990-11-26', $this->b);
        $this->actingAs($this->cs)->post("/customer/$lain/follow-wa")->assertNotFound();               // CS cabang lain
        $this->actingAs($this->admin)->post("/customer/$lain/follow-wa")->assertRedirect();            // Admin boleh

        $lewat = $this->member('Lewat', '6281100000003', '1990-10-20', $this->a);
        $this->actingAs($this->cs)->post("/customer/$lewat/follow-wa")->assertStatus(422);              // masa benefit sudah berakhir
        $bukan = $this->member('Bukan Member', '6281100000004', '1990-11-26', $this->a, null);
        $this->actingAs($this->cs)->post("/customer/$bukan/follow-wa")->assertNotFound();

        $owner = User::factory()->create(['role' => 'owner']);
        $this->actingAs($owner)->post("/customer/$m/follow-wa")->assertForbidden();
        $this->actingAs($owner)->getJson('/customer/ulang-tahun-hari-ini')->assertForbidden();
    }

    public function test_penanda_follow_berlaku_per_masa_benefit_melewati_pergantian_tahun(): void
    {
        $m = $this->member('Des Lahir', '6281100000008', '1990-12-20', $this->a);
        DB::table('birthday_wa_sent')->insert(['customer_id' => $m, 'year' => 2026]);                 // di-follow Desember 2026
        Carbon::setTestNow('2027-01-05 03:00:00');                                                      // masa benefit 20 Des s.d. 20 Jan masih berlaku

        $this->actingAs($this->cs)->get('/customer?tab=ulangtahun')->assertInertia(fn (Assert $p) => $p
            ->where('customers.total', 1)->where('customers.rows.0.wa_at', fn ($t) => $t !== null)->where('customers.rows.0.lahir_mulai', '2026-12-20'));
        $this->actingAs($this->cs)->post("/customer/$m/follow-wa")->assertRedirect();
        $this->assertSame(1, DB::table('birthday_wa_sent')->where('customer_id', $m)->count());       // tetap tahun 2026, bukan baris 2027
    }

    public function test_popup_harian_menghitung_yang_lahir_hari_ini_belum_di_follow_per_cabang(): void
    {
        $ina = $this->member('Ina Baru', '6281100000001', '1990-11-26', $this->a);
        $this->member('Besok', '6281100000002', '1990-11-27', $this->a);                               // bukan hari ini
        $this->member('Cabang B', '6281100000005', '1985-11-26', $this->b);
        $this->member('Tanpa HP', '6281100000006', '1991-11-26', $this->a);
        DB::table('customers')->where('name', 'Tanpa HP')->update(['phone' => null]);
        $sudah = $this->member('Sudah Follow', '6281100000009', '1992-11-26', $this->a);
        DB::table('birthday_wa_sent')->insert(['customer_id' => $sudah, 'year' => 2026]);
        $klaim = $this->member('Sudah Klaim', '6281100000010', '1993-11-26', $this->a);
        DB::table('birthday_claims')->insert(['customer_id' => $klaim, 'year' => 2026]);

        $this->actingAs($this->cs)->getJson('/customer/ulang-tahun-hari-ini')->assertOk()->assertExactJson(['total' => 3, 'belum' => 1, 'contoh' => [['nama' => 'Ina Baru', 'cabang' => 'Kimaya A']]]);
        $this->actingAs($this->admin)->getJson('/customer/ulang-tahun-hari-ini')->assertOk()->assertJsonPath('belum', 2)->assertJsonPath('total', 4);

        // mengikuti: setelah di-follow, tidak lagi dihitung "belum"
        $this->actingAs($this->cs)->post("/customer/$ina/follow-wa");
        $this->actingAs($this->cs)->getJson('/customer/ulang-tahun-hari-ini')->assertJsonPath('belum', 0)->assertJsonPath('total', 3);
    }

    public function test_popup_lahir_29_februari_dirayakan_28_februari_tahun_bukan_kabisat(): void
    {
        $this->member('Kabisat', '6281100000009', '1992-02-29', $this->a);
        Carbon::setTestNow('2027-02-28 03:00:00');                                                      // 2027 bukan kabisat
        $this->actingAs($this->cs)->getJson('/customer/ulang-tahun-hari-ini')->assertJsonPath('belum', 1);
        Carbon::setTestNow('2028-02-28 03:00:00');                                                      // 2028 kabisat: tunggu tanggal 29
        $this->actingAs($this->cs)->getJson('/customer/ulang-tahun-hari-ini')->assertJsonPath('belum', 0);
    }
}
