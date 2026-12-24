<?php

namespace Tests\Feature;

use App\Http\Controllers\CustomerController;
use App\Models\User;
use App\Support\Member;
use App\Support\Phone;
use App\Support\Poin;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class CustomerTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function as(string $role): User
    {
        $u = User::factory()->create(['role' => $role]);
        $this->actingAs($u);

        return $u;
    }

    private function cust(array $o = []): int
    {
        static $n = 0;
        $n++;

        return DB::table('customers')->insertGetId(array_merge(['name' => "Customer $n", 'phone' => '628100000'.str_pad((string) $n, 3, '0', STR_PAD_LEFT), 'created_at' => now(), 'updated_at' => now()], $o));
    }

    private function form(array $o = []): array
    {
        return array_merge(['name' => 'Meilinda Kusuma', 'phone' => '812 6655 3301', 'gender' => 'F', 'birth_date' => '1994-05-14', 'email' => 'm@x.com', 'notes' => 'Alergi'], $o);
    }

    public function test_ekspor_member_ke_excel(): void
    {
        Carbon::setTestNow('2026-12-24 03:00:00');
        $w = ['created_at' => now(), 'updated_at' => now()];
        $b = DB::table('branches')->insertGetId(['code' => 'AAA', 'name' => 'Kimaya A'] + $w);
        $this->cust(['name' => 'Bukan Member']);
        $ani = $this->cust(['name' => 'Ani', 'phone' => '6281234567890', 'gender' => 'F', 'birth_date' => '1994-05-14', 'member_id' => 'KE-AAA-0001', 'member_since' => '2026-12-01 20:00:00', 'branch_id' => $b, 'zenwel_total_sales' => 750000]);
        $this->cust(['name' => '=1+1', 'phone' => null, 'member_id' => 'KE-AAA-0002']);
        DB::table('point_ledger')->insert(['customer_id' => $ani, 'points' => 75, 'type' => 'adjust', 'created_at' => now()]);
        $unduh = function (string $url) {
            $path = tempnam(sys_get_temp_dir(), 'm').'.xlsx';
            file_put_contents($path, $this->get($url)->assertOk()->streamedContent());

            return IOFactory::load($path)->getActiveSheet()->toArray();
        };

        $this->as('admin');
        $isi = $unduh('/customer/ekspor-member');
        $this->assertCount(3, $isi);   // judul + 2 member, yang bukan member tidak ikut
        $this->assertSame('=1+1', $isi[1][2]);   // nama tidak menjadi rumus
        $this->assertSame(['2', 'KE-AAA-0001', 'Ani', '081234567890', 'Perempuan', '14/05/1994', null, null, 'Kimaya A', '02/12/2026', '75', null, '750,000'], array_map(fn ($v) => $v === null ? null : (string) $v, $isi[2]));
        $this->assertCount(2, $unduh('/customer/ekspor-member?q=0812'));
        $this->assertSame(2, DB::table('audit_logs')->where('action', 'customer.ekspor_member')->count());

        $this->as('cs');
        $this->get('/customer/ekspor-member')->assertForbidden();
    }

    // "Terakhir Datang" tidak boleh di masa depan: tanggal Zenwel dari janji temu ke depan (atau salah tahun) diabaikan, yang sudah lewat dipakai
    public function test_terakhir_datang_mengabaikan_tanggal_zenwel_masa_depan(): void
    {
        $this->as('admin');
        $depan = $this->cust(['zenwel_last_visit_at' => now()->addYear()]);
        $lalu = $this->cust(['zenwel_last_visit_at' => now()->subDays(3)]);
        $rows = collect($this->get('/customer')->viewData('page')['props']['customers']['rows'])->keyBy('id');
        $this->assertNull(data_get($rows[$depan], 'last_visit'));
        $this->assertNotNull(data_get($rows[$lalu], 'last_visit'));
    }

    // Tambah dari Kasir: JSON, tidak pindah halaman, mengembalikan id customer baru
    public function test_tambah_customer_cepat_dari_kasir(): void
    {
        $this->as('cs');
        $res = $this->postJson('/customer/cepat', $this->form())->assertOk()->assertJson(['name' => 'Meilinda Kusuma', 'phone' => '6281266553301', 'member_id' => null]);
        $id = $res->json('id');
        $row = DB::table('customers')->find($id);
        $this->assertSame('Meilinda Kusuma', $row->name);
        $this->assertSame('628126655330' . '1', $row->phone);   // dinormalkan seperti form biasa

        $this->postJson('/customer/cepat', $this->form(['name' => 'Kembar']))->assertStatus(422)->assertJsonValidationErrors('phone');   // nomor sudah dipakai
        $this->postJson('/customer/cepat', $this->form(['phone' => '123']))->assertStatus(422)->assertJsonValidationErrors('phone');
        $this->postJson('/customer/cepat', ['phone' => '8129999999'])->assertStatus(422)->assertJsonValidationErrors('name');
        $this->assertSame(1, DB::table('customers')->count());

        $this->as('owner');
        $this->postJson('/customer/cepat', $this->form(['phone' => '8123456789']))->assertForbidden();   // Owner hanya melihat
    }

    // Cabang daftar: CS = cabangnya; Admin = kosong lalu terisi cabang transaksi/agenda pertama, tidak tertimpa transaksi berikutnya
    public function test_cabang_daftar_customer(): void
    {
        $sby = DB::table('branches')->insertGetId(['code' => 'SBY', 'name' => 'Kimaya Surabaya', 'created_at' => now(), 'updated_at' => now()]);
        $mlg = DB::table('branches')->insertGetId(['code' => 'MLG', 'name' => 'Kimaya Malang', 'created_at' => now(), 'updated_at' => now()]);

        $this->actingAs(User::factory()->create(['role' => 'cs', 'branch_id' => $mlg]));
        $cs = $this->postJson('/customer/cepat', $this->form())->json('id');
        $this->assertSame($mlg, (int) DB::table('customers')->where('id', $cs)->value('branch_id'));

        $this->as('admin');
        $adm = $this->postJson('/customer/cepat', $this->form(['phone' => '8123456789']))->json('id');
        $this->assertNull(DB::table('customers')->where('id', $adm)->value('branch_id'));

        \App\Support\Cabang::daftar($adm, $sby);
        \App\Support\Cabang::daftar($adm, $mlg);
        \App\Support\Cabang::daftar($cs, $sby);
        $this->assertSame($sby, (int) DB::table('customers')->where('id', $adm)->value('branch_id'));
        $this->assertSame($mlg, (int) DB::table('customers')->where('id', $cs)->value('branch_id'));
    }

    // ---------- Phone & Member (tanpa HTTP)

    public function test_normalisasi_hp(): void
    {
        $this->assertSame('628126655330' . '1', Phone::normalize('0812 6655 3301'));
        $this->assertSame('6281266553301', Phone::normalize('+62 812-6655-3301'));
        $this->assertSame('6281266553301', Phone::normalize('812 6655 3301'));
        $this->assertSame('6581234567', Phone::normalize('+65 8123 4567'));   // luar negeri dibiarkan
        $this->assertSame('84901234567', Phone::normalize('+84 901 234 567'));   // kode negara berawalan 8 tidak boleh dianggap Indonesia
        $this->assertSame('81312345678', Phone::normalize('+81 3 1234 5678'));
        $this->assertSame('6281266553301', Phone::normalize('+62 0812 6655 3301'));
        $this->assertNull(Phone::normalize('0812'));                          // terlalu pendek
        $this->assertNull(Phone::normalize('abc'));
        $this->assertNull(Phone::normalize(null));
    }

    public function test_jendela_ulang_tahun_termasuk_menyeberang_tahun_dan_29_februari(): void
    {
        $j = fn (string $lahir, string $hari) => Member::jendela($lahir, 1, Carbon::parse($hari, 'Asia/Jakarta')->startOfDay());

        $this->assertSame(['start' => '2026-12-02', 'until' => '2027-01-02', 'year' => 2026], $j('1990-12-02', '2026-12-20'));
        $this->assertSame(2026, $j('1990-12-02', '2027-01-02')['year']);      // hari terakhir masih berlaku, tahun klaim = tahun lahir di jendela
        $this->assertNull($j('1990-12-02', '2027-01-03'));
        $this->assertNull($j('1990-12-02', '2026-12-01'));
        $this->assertSame('2027-02-28', $j('1992-02-29', '2027-02-28')['start']); // 29 Feb di tahun non-kabisat = 28 Feb
        $this->assertNull(Member::jendela(null));
    }

    public function test_poin_ubah_saldo_tidak_boleh_minus_kecuali_void(): void
    {
        $c = $this->cust();
        $this->assertSame(100, Poin::ubah($c, 'earn', 100, null));
        $this->assertSame(60, Poin::ubah($c, 'redeem', -40, null));
        try {
            Poin::ubah($c, 'adjust', -100, null);
            $this->fail('harus ditolak');
        } catch (ValidationException) {
            $this->assertSame(60, Poin::saldo($c));
        }
        $this->assertSame(-10, Poin::ubah($c, 'void', -70, null, null, null, true));
    }

    // ---------- Tambah / ubah

    public function test_cs_menambah_customer_dan_hp_dinormalisasi(): void
    {
        $this->as('cs');
        $this->post('/customer', $this->form())->assertSessionHasNoErrors()->assertRedirect('/customer/'.DB::table('customers')->value('id'));   // setelah tambah, buka halaman rinciannya
        $c = DB::table('customers')->first();
        $this->assertSame('6281266553301', $c->phone);
        $this->assertSame('F', $c->gender);
        $this->assertNull($c->member_id);
    }

    public function test_hp_ganda_dan_tidak_valid_ditolak_dengan_nama_pemilik(): void
    {
        $this->as('cs');
        $this->cust(['name' => 'Pemilik Lama', 'phone' => '6281266553301']);
        $r = $this->post('/customer', $this->form())->assertSessionHasErrors('phone');
        $this->assertStringContainsString('Pemilik Lama', session('errors')->first('phone'));
        $this->post('/customer', $this->form(['phone' => '0812']))->assertSessionHasErrors('phone');
        $this->post('/customer', $this->form(['name' => '']))->assertSessionHasErrors('name');
        $this->post('/customer', $this->form(['phone' => '0899 1111 2222', 'birth_date' => '2999-01-01']))->assertSessionHasErrors('birth_date');
        $this->assertSame(1, DB::table('customers')->count());
    }

    public function test_cek_hp_menormalkan_dan_menunjukkan_pemilik(): void
    {
        $this->as('cs');
        $id = $this->cust(['name' => 'Ada Orang', 'phone' => '6281266553301']);
        $this->getJson('/customer/cek-hp?phone=0812-6655-3301')->assertJson(['phone' => '6281266553301', 'ada' => ['id' => $id, 'name' => 'Ada Orang']]);
        $this->getJson("/customer/cek-hp?phone=0812-6655-3301&except=$id")->assertJson(['ada' => null]);  // saat mengedit diri sendiri
        $this->getJson('/customer/cek-hp?phone=0813-0000-1111')->assertJson(['phone' => '6281300001111', 'ada' => null]);
    }

    public function test_tanggal_lahir_member_dikunci_untuk_cs_tapi_boleh_admin(): void
    {
        $id = $this->cust(['member_id' => 'MC-X-1', 'birth_date' => '1990-12-02', 'phone' => '6281200000001']);
        $payload = $this->form(['phone' => '6281200000001']);

        $this->as('cs');
        $this->put("/customer/$id", [...$payload, 'birth_date' => '1991-01-01'])->assertSessionHasErrors('birth_date');
        $this->put("/customer/$id", [...$payload, 'birth_date' => '1990-12-02', 'name' => 'Nama Baru'])->assertSessionHasNoErrors(); // tidak diubah = boleh
        $this->assertSame('Nama Baru', DB::table('customers')->where('id', $id)->value('name'));

        $this->as('admin');
        $this->put("/customer/$id", [...$payload, 'birth_date' => '1991-01-01'])->assertSessionHasNoErrors();
        $this->assertSame('1991-01-01', DB::table('customers')->where('id', $id)->value('birth_date'));
    }

    public function test_non_member_tanggal_lahirnya_bebas_dan_hp_sendiri_tidak_dianggap_ganda(): void
    {
        $this->as('cs');
        $id = $this->cust(['birth_date' => '1990-01-01', 'phone' => '6281200000009']);
        $this->put("/customer/$id", $this->form(['phone' => '0812 0000 0009', 'birth_date' => '1995-05-05']))->assertSessionHasNoErrors();
        $this->assertSame('1995-05-05', DB::table('customers')->where('id', $id)->value('birth_date'));
    }

    // ---------- Daftar, filter, profil

    public function test_daftar_cari_tab_member_dan_saldo(): void
    {
        $this->as('cs');
        $rina = $this->cust(['name' => 'Rina Wijaya', 'phone' => '6281234567890', 'member_id' => 'MC-1']);
        $this->cust(['name' => 'Andre Gunawan', 'phone' => '6285744102231']);
        Poin::ubah($rina, 'migration', 1240, null);

        $this->get('/customer')->assertInertia(fn (Assert $p) => $p->where('customers.total', 2)->where('total', 2));
        $this->get('/customer?q=rina')->assertInertia(fn (Assert $p) => $p->where('customers.total', 1)->where('customers.rows.0.points', 1240)->where('customers.rows.0.id', $rina)->missing('selected'));
        $this->get('/customer?q=0812-3456')->assertInertia(fn (Assert $p) => $p->where('customers.total', 1));  // cari lewat HP gaya 0xxx
        $this->get('/customer?tab=member')->assertInertia(fn (Assert $p) => $p->where('customers.total', 1));
        $this->get("/customer/$rina")->assertInertia(fn (Assert $p) => $p->component('Customer/Show')->where('c.points', 1240)->where('c.points_rp', 20000)->where('c.name', 'Rina Wijaya'));
        $this->get('/customer/999999')->assertNotFound();
    }

    public function test_tab_ulang_tahun_dan_kartu_benefit_belum_dan_sudah_diklaim(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-26 10:00:00', 'Asia/Jakarta'));
        $this->as('admin');   // Admin: tab ulang tahun CS dibatasi cabang (customer contoh ini tanpa cabang)
        $aktif = $this->cust(['name' => 'Ulang Tahun', 'member_id' => 'MC-2', 'birth_date' => '1992-11-10']);
        $this->cust(['name' => 'Bukan Jendela', 'member_id' => 'MC-3', 'birth_date' => '1990-12-02']);
        $this->cust(['name' => 'Non Member', 'birth_date' => '1992-11-10']);

        $this->get('/customer?tab=ulangtahun')->assertInertia(fn (Assert $p) => $p->where('customers.total', 1)->where('customers.rows.0.id', $aktif));
        $this->get("/customer/$aktif")->assertInertia(fn (Assert $p) => $p->where('c.birthday.claimed', false)->where('c.birthday.until', '2026-12-10'));

        DB::table('birthday_claims')->insert(['customer_id' => $aktif, 'year' => 2026]);
        $this->get("/customer/$aktif")->assertInertia(fn (Assert $p) => $p->where('c.birthday.claimed', true));
    }

    public function test_filter_sql_ulang_tahun_sama_dengan_hitungan_php_untuk_29_februari(): void
    {
        Carbon::setTestNow(Carbon::parse('2027-03-05 10:00:00', 'Asia/Jakarta'));
        $this->as('admin');   // Admin: tab ulang tahun CS dibatasi cabang (customer contoh ini tanpa cabang)
        $id = $this->cust(['member_id' => 'MC-4', 'birth_date' => '1992-02-29']);
        $this->assertNotNull(Member::jendela('1992-02-29'));
        $this->get('/customer?tab=ulangtahun')->assertInertia(fn (Assert $p) => $p->where('customers.rows.0.id', $id));
    }

    // ---------- Poin manual, hapus, gabung

    public function test_admin_menyesuaikan_poin_dengan_alasan_dan_tercatat_audit(): void
    {
        $admin = $this->as('admin');
        $c = $this->cust();
        Poin::ubah($c, 'migration', 100, null);

        $this->post("/customer/$c/poin", ['points' => 50, 'note' => 'Kompensasi keluhan'])->assertSessionHasNoErrors();
        $this->assertSame(150, Poin::saldo($c));
        $l = DB::table('point_ledger')->where('type', 'adjust')->first();
        $this->assertSame($admin->id, (int) $l->user_id);
        $this->assertSame('Kompensasi keluhan', $l->note);
        $this->assertSame('poin.adjust', DB::table('audit_logs')->value('action'));

        $this->post("/customer/$c/poin", ['points' => 10, 'note' => ''])->assertSessionHasErrors('note');
        $this->post("/customer/$c/poin", ['points' => 0, 'note' => 'x'])->assertSessionHasErrors('points');
        $this->post("/customer/$c/poin", ['points' => -999, 'note' => 'koreksi'])->assertSessionHasErrors('points'); // saldo tidak cukup
        $this->assertSame(150, Poin::saldo($c));
    }

    public function test_hapus_hanya_admin_dan_ditolak_bila_punya_riwayat(): void
    {
        $bersih = $this->cust();
        $berpoin = $this->cust();
        Poin::ubah($berpoin, 'migration', 10, null);

        $this->as('cs');
        $this->delete("/customer/$bersih")->assertForbidden();
        $this->as('owner');
        $this->delete("/customer/$bersih")->assertForbidden();

        $this->as('admin');
        $this->delete("/customer/$berpoin")->assertSessionHasErrors('hapus');
        $this->assertDatabaseHas('customers', ['id' => $berpoin]);
        $this->delete("/customer/$bersih")->assertRedirect('/customer');
        $this->assertDatabaseMissing('customers', ['id' => $bersih]);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'customer.hapus')->count());
    }

    public function test_gabung_memindahkan_riwayat_melengkapi_data_dan_memindahkan_member(): void
    {
        $this->as('admin');
        $target = $this->cust(['name' => 'Target', 'email' => null, 'notes' => 'Catatan T', 'zenwel_visits' => 3, 'zenwel_total_sales' => 100000]);
        $dup = $this->cust(['name' => 'Duplikat', 'member_id' => 'MC-DUP', 'email' => 'dup@x.com', 'birth_date' => '1990-01-01', 'notes' => 'Catatan D', 'zenwel_visits' => 2, 'zenwel_total_sales' => 50000]);
        Poin::ubah($target, 'migration', 100, null);
        Poin::ubah($dup, 'migration', 40, null);
        DB::table('birthday_claims')->insert([['customer_id' => $target, 'year' => 2025], ['customer_id' => $dup, 'year' => 2025], ['customer_id' => $dup, 'year' => 2026]]);

        $this->post("/customer/$dup/gabung", ['target_id' => $target])->assertRedirect("/customer/$target");

        $this->assertDatabaseMissing('customers', ['id' => $dup]);
        $t = DB::table('customers')->where('id', $target)->first();
        $this->assertSame('MC-DUP', $t->member_id);
        $this->assertSame('dup@x.com', $t->email);
        $this->assertSame('1990-01-01', $t->birth_date);
        $this->assertSame("Catatan T\nCatatan D", $t->notes);
        $this->assertSame(5, (int) $t->zenwel_visits);
        $this->assertSame(150000, (int) $t->zenwel_total_sales);
        $this->assertSame(140, Poin::saldo($target));
        $this->assertEqualsCanonicalizing([2025, 2026], DB::table('birthday_claims')->where('customer_id', $target)->pluck('year')->map(fn ($y) => (int) $y)->all());
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'customer.gabung')->count());
    }

    public function test_gabung_ditolak_untuk_dua_member_diri_sendiri_dan_non_admin(): void
    {
        $a = $this->cust(['member_id' => 'MC-A']);
        $b = $this->cust(['member_id' => 'MC-B']);
        $this->as('cs');
        $this->post("/customer/$a/gabung", ['target_id' => $b])->assertForbidden();

        $this->as('admin');
        $this->post("/customer/$a/gabung", ['target_id' => $b])->assertSessionHasErrors('target_id');
        $this->post("/customer/$a/gabung", ['target_id' => $a])->assertSessionHasErrors('target_id');
        $this->assertDatabaseHas('customers', ['id' => $a]);
    }

    public function test_semua_tabel_ber_customer_id_sudah_terdaftar_untuk_gabung_duplikat(): void
    {
        // raw_* = arsip teks CSV Zenwel, bukan referensi pelanggan; affiliates (Kimaya Circle) dipindah khusus di gabung() karena customer_id-nya unik
        $tabel = collect(DB::select("SELECT DISTINCT table_name AS t FROM information_schema.columns WHERE table_schema = DATABASE() AND column_name = 'customer_id' AND table_name NOT LIKE 'raw\\_%' AND table_name <> 'affiliates'"))->pluck('t')->all();
        $this->assertEqualsCanonicalizing(CustomerController::REFERENSI, $tabel, 'Tabel baru dengan customer_id harus ditambah ke CustomerController::REFERENSI.');
    }

    // ---------- Akses

    public function test_owner_tidak_punya_akses_customer_dan_pencarian_ringkas_berfungsi(): void
    {
        $this->cust(['name' => 'Dewi Anggraini']);
        $this->as('owner');
        $this->get('/customer')->assertForbidden();
        $this->post('/customer', $this->form())->assertForbidden();
        $this->getJson('/customer/cari?q=dewi')->assertForbidden();
        $this->getJson('/customer/cek-hp?phone=0812')->assertForbidden();
        $this->as('admin');
        $this->getJson('/customer/cari?q=dewi')->assertJsonCount(1)->assertJsonPath('0.name', 'Dewi Anggraini');
        $this->getJson('/customer/cari?q=d')->assertExactJson([]);
    }
}
