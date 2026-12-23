<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\Poin;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as GoogleUser;
use Tests\TestCase;

// Akun member di etalase: masuk, daftar, Google, dan Beranda. Tanpa OTP, jadi pencocokan nomor HP + tanggal lahir adalah satu-satunya
// pengaman penghubung akun ke data customer lama; test ini menjaga celah itu tetap tertutup.
class MemberAkunTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-07 03:00:00');
        RateLimiter::clear('member-hubung:6281200000001');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function cust(array $o = []): int
    {
        return DB::table('customers')->insertGetId(array_merge(['name' => 'Sari', 'phone' => '6281200000001', 'birth_date' => '1995-03-10', 'created_at' => now(), 'updated_at' => now()], $o));
    }

    private function akun(int $cust, string $email = 'sari@mail.com', string $sandi = 'rahasia123'): void
    {
        DB::table('member_accounts')->insert(['customer_id' => $cust, 'email' => $email, 'password' => Hash::make($sandi), 'created_at' => now(), 'updated_at' => now()]);
    }

    private function daftar(array $o = [])
    {
        return $this->post('/home/member/daftar', array_merge(['name' => 'Sari', 'email' => 'sari@mail.com', 'phone' => '0812-0000-0001', 'birth_date' => '1995-03-10', 'password' => 'rahasia123'], $o));
    }

    public function test_daftar_dengan_nomor_baru_membuat_customer_dan_langsung_masuk(): void
    {
        $this->daftar()->assertRedirect('/home/member');

        $c = DB::table('customers')->where('phone', '6281200000001')->first();
        $this->assertSame('1995-03-10', $c->birth_date);
        $this->assertSame($c->id, (int) DB::table('member_accounts')->value('customer_id'));
        $this->get('/home/member')->assertOk()->assertInertia(fn (Assert $p) => $p->where('c.name', 'Sari')->where('c.memberId', null)->where('poin.aktif', false));
    }

    public function test_daftar_dengan_nomor_lama_terhubung_ke_customer_dan_poinnya_muncul(): void
    {
        $id = $this->cust(['member_id' => 'MC-KE1-00001', 'member_since' => now()]);
        Poin::ubah($id, 'earn', 300, null, 'INV-1');

        $this->daftar(['name' => 'Nama Lain'])->assertRedirect('/home/member');

        $this->assertSame(1, DB::table('customers')->count());   // tidak membuat customer ganda
        $this->assertSame('Sari', DB::table('customers')->value('name'));   // nama POS tidak ditimpa
        $this->assertSame('sari@mail.com', DB::table('customers')->value('email'));
        $this->get('/home/member')->assertInertia(fn (Assert $p) => $p->where('c.memberId', 'MC-KE1-00001')->where('poin.saldo', 300)->where('poin.bisaDitukar', 5000)->where('poin.kurang', 200)->has('riwayatPoin', 1));
    }

    public function test_tanggal_lahir_salah_ditolak_dan_dibatasi_lima_kali(): void
    {
        $this->cust();
        for ($i = 0; $i < 5; $i++) {
            $this->daftar(['birth_date' => '1990-01-01'])->assertSessionHasErrors('birth_date');
        }
        // percobaan ke-6 ditolak walau tanggal lahirnya benar
        $this->daftar()->assertSessionHasErrors('phone');
        $this->assertSame(0, DB::table('member_accounts')->count());
    }

    // Keputusan pemilik: data lama tanpa tanggal lahir diterima dari isian pendaftar dan disimpan; yang sudah punya akun tetap tidak bisa diambil alih
    public function test_customer_tanpa_tanggal_lahir_dilengkapi_dari_isian_dan_yang_sudah_punya_akun_tidak_bisa_diambil_alih(): void
    {
        $id = $this->cust(['birth_date' => null]);
        $this->daftar()->assertSessionHasNoErrors()->assertRedirect('/home/member');
        $this->assertSame('1995-03-10', DB::table('customers')->where('id', $id)->value('birth_date'));
        $this->assertSame($id, (int) DB::table('member_accounts')->value('customer_id'));

        DB::table('member_accounts')->delete();
        $this->akun($id, 'asli@mail.com');
        $this->daftar(['email' => 'penyusup@mail.com'])->assertSessionHasErrors('phone');
        $this->assertSame(1, DB::table('member_accounts')->count());
    }

    public function test_masuk_dengan_email_atau_hp_dan_sandi_salah_ditolak(): void
    {
        $this->akun($this->cust());

        $this->post('/home/member/masuk', ['login' => 'sari@mail.com', 'password' => 'salah'])->assertSessionHasErrors('login');
        $this->post('/home/member/masuk', ['login' => '081200000001', 'password' => 'salah'])->assertSessionHasErrors('login');
        $this->post('/home/member/masuk', ['login' => 'SARI@mail.com', 'password' => 'rahasia123'])->assertRedirect('/home/member');
        $this->post('/home/member/keluar');
        $this->post('/home/member/masuk', ['login' => '0812 0000 0001', 'password' => 'rahasia123'])->assertRedirect('/home/member');
    }

    public function test_beranda_wajib_masuk_dan_menampilkan_voucher_pesanan_serta_keluar(): void
    {
        $this->get('/home/member')->assertRedirect('/home/member/masuk');

        $id = $this->cust();
        $this->akun($id);
        $tpl = DB::table('voucher_templates')->insertGetId(['name' => 'Free Balinese', 'type' => 'free_treatment', 'validity_mode' => 'days', 'validity_days' => 90, 'all_branches' => 1, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $staf = User::factory()->create(['role' => 'admin'])->id;
        $v = fn ($kode, $exp, $status, $o = []) => DB::table('voucher_codes')->insert(array_merge(['template_id' => $tpl, 'code' => $kode, 'name' => 'Free Balinese', 'terms' => '{}', 'expires_on' => $exp, 'status' => $status, 'source' => 'sold', 'issued_by' => $staf, 'issued_at' => now(), 'created_at' => now(), 'updated_at' => now()], $o));
        $v('KEV-AAAA-AAAA', '2027-01-31', 'active', ['recipient_phone' => '6281200000001']);   // dibeli online dengan nomor ini
        $v('KEV-BBBB-BBBB', '2026-11-01', 'active', ['customer_id' => $id]);                   // lewat tanggal
        $v('KEV-CCCC-CCCC', '2027-01-31', 'active', ['recipient_phone' => '6289999999999']);   // milik orang lain
        $cab = $this->outlet();
        DB::table('shop_orders')->insert(['order_no' => 'KO-1', 'token' => str_repeat('a', 40), 'branch_id' => $cab, 'buyer_name' => 'Sari', 'buyer_phone' => '6281200000001', 'subtotal' => 1000, 'unique_code' => 5, 'payable_total' => 1005, 'expires_at' => now()->addHours(2), 'created_at' => now(), 'updated_at' => now()]);

        $this->post('/home/member/masuk', ['login' => 'sari@mail.com', 'password' => 'rahasia123']);
        $this->get('/home/member')->assertInertia(fn (Assert $p) => $p
            ->has('voucher', 2)->where('voucher.0.code', 'KEV-AAAA-AAAA')->where('voucher.0.state', 'aktif')->where('voucher.1.state', 'kedaluwarsa')
            ->has('pesanan', 1)->where('pesanan.0.order_no', 'KO-1'));

        $this->get('/home')->assertInertia(fn (Assert $p) => $p->where('memberNama', 'Sari'));
        $this->post('/home/member/keluar');
        $this->get('/home/member')->assertRedirect('/home/member/masuk');
    }

    public function test_benefit_ulang_tahun_member_dalam_jendelanya(): void
    {
        $this->akun($this->cust(['birth_date' => '1995-12-01', 'member_id' => 'MC-KE1-00001', 'member_since' => now()]));
        $this->post('/home/member/masuk', ['login' => 'sari@mail.com', 'password' => 'rahasia123']);

        $this->get('/home/member')->assertInertia(fn (Assert $p) => $p->where('ultah.berlaku', true)->where('ultah.diklaim', false)->where('ultah.sampai', '2027-01-01'));
    }

    public function test_checkout_terisi_otomatis_untuk_member_yang_masuk(): void
    {
        $this->akun($this->cust());
        $this->get('/home/checkout')->assertInertia(fn (Assert $p) => $p->where('isi', null));
        $this->post('/home/member/masuk', ['login' => 'sari@mail.com', 'password' => 'rahasia123']);

        $this->get('/home/checkout')->assertInertia(fn (Assert $p) => $p->where('isi.name', 'Sari')->where('isi.phone', '6281200000001')->where('isi.birth_date', '1995-03-10'));
    }

    // Tanpa mock Socialite: kunci 'redirect' di config/services.php wajib ada, kalau tidak jalur Google 500 begitu kredensial diisi di produksi
    public function test_tombol_google_mengarahkan_ke_google_dengan_alamat_callback_etalase(): void
    {
        config(['services.google.client_id' => 'x.apps.googleusercontent.com', 'services.google.client_secret' => 'GOCSPX-y']);
        $this->get('/home/member/google')->assertRedirectContains('accounts.google.com')->assertRedirectContains(urlencode('/home/member/google/callback'));
    }

    public function test_google_akun_baru_diminta_hp_dan_tanggal_lahir_lalu_terhubung(): void
    {
        config(['services.google.client_id' => 'x', 'services.google.client_secret' => 'y']);
        $id = $this->cust();
        $g = (new GoogleUser)->map(['id' => 'g-1', 'name' => 'Sari Google', 'email' => 'Sari@Gmail.com']);
        $g->user = ['email_verified' => true];
        Socialite::shouldReceive('driver')->with('google')->andReturnSelf();
        Socialite::shouldReceive('redirectUrl')->andReturnSelf();
        Socialite::shouldReceive('user')->andReturn($g);

        $this->get('/home/member/google/callback')->assertRedirect('/home/member/lengkapi');
        $this->get('/home/member')->assertRedirect('/home/member/masuk');   // belum terhubung = belum boleh masuk

        $this->post('/home/member/lengkapi', ['phone' => '081200000001', 'birth_date' => '1999-09-09'])->assertSessionHasErrors('birth_date');
        $this->post('/home/member/lengkapi', ['phone' => '081200000001', 'birth_date' => '1995-03-10'])->assertRedirect('/home/member');

        $a = DB::table('member_accounts')->first();
        $this->assertSame([$id, 'sari@gmail.com', 'g-1', null], [(int) $a->customer_id, $a->email, $a->google_id, $a->password]);
        $this->get('/home/member')->assertOk();

        // masuk Google berikutnya langsung ke Beranda
        $this->post('/home/member/keluar');
        $this->get('/home/member/google/callback')->assertRedirect('/home/member');
    }

    public function test_google_email_belum_terverifikasi_ditolak(): void
    {
        config(['services.google.client_id' => 'x']);
        $g = (new GoogleUser)->map(['id' => 'g-2', 'name' => 'Palsu', 'email' => 'palsu@gmail.com']);
        $g->user = ['email_verified' => false];
        Socialite::shouldReceive('driver')->with('google')->andReturnSelf();
        Socialite::shouldReceive('redirectUrl')->andReturnSelf();
        Socialite::shouldReceive('user')->andReturn($g);

        $this->get('/home/member/google/callback')->assertRedirect('/home/member/masuk');
        $this->assertNull(session('member_google'));
    }

    public function test_gabung_customer_membawa_atau_membuang_akun_tanpa_error(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $dup = $this->cust(['phone' => '6281200000009']);
        $target = $this->cust();
        $this->akun($dup, 'dup@mail.com');

        $this->post("/customer/$dup/gabung", ['target_id' => $target])->assertRedirect("/customer/$target");
        $this->assertSame($target, (int) DB::table('member_accounts')->value('customer_id'));   // akun pindah ke target

        $dup2 = $this->cust(['phone' => '6281200000008']);
        $this->akun($dup2, 'dup2@mail.com');
        $this->post("/customer/$dup2/gabung", ['target_id' => $target])->assertRedirect("/customer/$target");
        $this->assertSame(1, DB::table('member_accounts')->count());   // target sudah punya akun: akun duplikat ikut terhapus
    }
}
