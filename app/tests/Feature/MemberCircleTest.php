<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\Circle;
use App\Support\Penjualan;
use App\Support\Setting;
use App\Support\Toko;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

// Kimaya Circle di sisi member: ajukan, dashboard, riwayat komisi, dan pencairan. Aturan uang diuji di CircleTest; di sini bentuk data dan akses halamannya.
class MemberCircleTest extends TestCase
{
    use RefreshDatabase;

    private int $cust;
    private int $v;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-22 03:00:00');
        $this->admin = User::factory()->create(['role' => 'admin', 'is_active' => 1]);
        $this->cust = DB::table('customers')->insertGetId(['name' => 'Sari Wulandari', 'phone' => '6281200000001', 'email' => 'sari@mail.com', 'birth_date' => '1995-03-10', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('member_accounts')->insert(['customer_id' => $this->cust, 'email' => 'sari@mail.com', 'password' => Hash::make('rahasia123'), 'created_at' => now(), 'updated_at' => now()]);
        $this->v = $this->varian(['affiliate_enabled' => 1, 'affiliate_discount_type' => 'nominal', 'affiliate_discount_value' => 15000], 'Balinese Massage');
        Setting::put('circle', array_merge(Circle::atur(), ['commission_type' => 'percent', 'commission_value' => 10, 'hold_days' => 3, 'min_payout' => 100000]));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function varian(array $tpl, string $nama, int $stok = 50): int
    {
        $t = DB::table('voucher_templates')->insertGetId(array_merge(['name' => $nama, 'type' => 'free_treatment', 'sell_price' => 200000, 'validity_mode' => 'days', 'validity_days' => 90, 'all_branches' => 1, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()], $tpl));
        $p = DB::table('shop_products')->insertGetId(['branch_id' => $this->outlet(), 'name' => $nama, 'created_at' => now(), 'updated_at' => now()]);

        return DB::table('shop_variants')->insertGetId(['product_id' => $p, 'kind' => 'voucher', 'voucher_template_id' => $t, 'duration_min' => 60, 'price' => 200000, 'stock' => $stok, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function masuk(): void
    {
        $this->post('/etalase/member/masuk', ['login' => 'sari@mail.com', 'password' => 'rahasia123']);
    }

    // anggota aktif; $qty voucher dibeli lewat kodenya (komisi 10% dari 185.000 per voucher setelah diskon 15.000 = 18.500)
    private function aktifDenganPenjualan(int $qty = 0): object
    {
        $a = Circle::tambah($this->cust, $this->admin->id);
        if ($qty) {
            $b = DB::table('customers')->insertGetId(['name' => 'Pembeli', 'phone' => '6281299990000', 'created_at' => now(), 'updated_at' => now()]);   // pembeli bukan anggota
            $o = Toko::pesan(['name' => 'Budi Pembeli', 'phone' => '081299990000', 'coupon' => $a->code, 'items' => [['variant_id' => $this->v, 'qty' => $qty]]]);
            Toko::lunas($o->id, ['via' => 'moota', 'reference' => 'MT-'.$o->id]);
        }

        return $a;
    }

    public function test_semua_halaman_circle_wajib_masuk(): void
    {
        foreach (['circle', 'circle/pencairan'] as $h) {
            $this->get("/etalase/member/$h")->assertRedirect('/etalase/member/masuk');
        }
        $this->post('/etalase/member/circle/ajukan')->assertRedirect('/etalase/member/masuk');
        $this->post('/etalase/member/circle/pencairan', [])->assertRedirect('/etalase/member/masuk');
    }

    public function test_alur_ajukan_status_diajukan_dan_tidak_bisa_ajukan_dua_kali(): void
    {
        $this->masuk();
        $this->get('/etalase/member/circle')->assertInertia(fn (Assert $p) => $p->where('anggota', null)->where('min', 100000)->where('tahan', 3)->missing('saldo'));

        $this->post('/etalase/member/circle/ajukan')->assertRedirect('/etalase/member/circle');
        $this->assertSame('diajukan', DB::table('affiliates')->where('customer_id', $this->cust)->value('status'));
        $this->get('/etalase/member/circle')->assertInertia(fn (Assert $p) => $p->where('anggota.status', 'diajukan')->where('anggota.code', null)->missing('saldo'));

        $this->post('/etalase/member/circle/ajukan')->assertSessionHasErrors('customer');
        $this->assertSame(1, DB::table('affiliates')->count());
    }

    public function test_ditolak_menampilkan_catatan_dan_boleh_ajukan_ulang(): void
    {
        $a = Circle::ajukan($this->cust);
        Circle::tolak($a->id, $this->admin->id, 'Data belum lengkap');
        $this->masuk();
        $this->get('/etalase/member/circle')->assertInertia(fn (Assert $p) => $p->where('anggota.status', 'ditolak')->where('anggota.decision_note', 'Data belum lengkap'));

        $this->post('/etalase/member/circle/ajukan')->assertRedirect('/etalase/member/circle');
        $this->assertSame('diajukan', DB::table('affiliates')->value('status'));
    }

    public function test_dashboard_aktif_membawa_kode_link_saldo_voucher_dan_riwayat_tanpa_data_pembeli(): void
    {
        $a = $this->aktifDenganPenjualan(2);                          // komisi 2 x 18.500 = 37.000, masih tertahan
        $this->varian(['name' => 'Tidak ikut Circle'], 'Tidak Ikut');   // template tanpa Circle: tidak boleh tampil di daftar jual
        $this->varian(['affiliate_enabled' => 1], 'Habis Stok', 0);      // ikut Circle tapi stok habis: tidak tampil
        $this->masuk();

        $this->get('/etalase/member/circle')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->where('anggota.status', 'aktif')->where('anggota.code', $a->code)->where('anggota.link', url('/etalase?ref='.$a->code))
            ->where('saldo.total', 37000)->where('saldo.pending', 37000)->where('saldo.tersedia', 0)->where('saldo.komisi', 37000)
            ->where('pesanan', 1)->where('min', 100000)
            ->has('voucher', 1)->where('voucher.0.name', 'Balinese Massage 60 menit')->where('voucher.0.harga', 200000)->where('voucher.0.diskon', 15000)->where('voucher.0.komisi', 18500)
            ->has('riwayat', 1)->where('riwayat.0.type', 'komisi')->where('riwayat.0.state', 'pending')->where('riwayat.0.qty', 2)->where('riwayat.0.item_name', 'Balinese Massage 60 menit')
            ->where('halaman.total', 1)->missing('riwayat.0.buyer_name')->missing('riwayat.0.buyer_phone'));
        $isi = $this->get('/etalase/member/circle')->getContent();
        $this->assertStringNotContainsString('Budi Pembeli', $isi);
        $this->assertStringNotContainsString('6281299990000', $isi);
    }

    public function test_filter_riwayat_dan_status_berubah_sesuai_waktu_dan_pembatalan(): void
    {
        $a = $this->aktifDenganPenjualan(1);                          // komisi 1 (18.500), tertahan
        $this->masuk();
        $this->get('/etalase/member/circle?f=pending')->assertInertia(fn (Assert $p) => $p->has('riwayat', 1)->where('filter', 'pending'));
        $this->get('/etalase/member/circle?f=tersedia')->assertInertia(fn (Assert $p) => $p->has('riwayat', 0));

        Carbon::setTestNow('2026-12-26 03:00:00');                    // masa tahan 3 hari lewat
        $this->get('/etalase/member/circle?f=tersedia')->assertInertia(fn (Assert $p) => $p->has('riwayat', 1)->where('saldo.tersedia', 18500));
        $this->get('/etalase/member/circle?f=pending')->assertInertia(fn (Assert $p) => $p->has('riwayat', 0));

        Penjualan::batalkan((int) DB::table('sales')->value('id'), $this->admin->id);
        $this->get('/etalase/member/circle?f=dibatalkan')->assertInertia(fn (Assert $p) => $p->has('riwayat', 2)->where('riwayat.0.type', 'batal'));   // baris batal + komisi yang dibatalkan
        $this->get('/etalase/member/circle?f=tersedia')->assertInertia(fn (Assert $p) => $p->has('riwayat', 0)->where('saldo.tersedia', 0));
        $this->get('/etalase/member/circle?f=ngawur')->assertInertia(fn (Assert $p) => $p->where('filter', 'semua')->has('riwayat', 2));   // filter tak dikenal = semua
    }

    public function test_riwayat_dipaginasi_sepuluh_per_halaman(): void
    {
        $a = Circle::tambah($this->cust, $this->admin->id);
        for ($i = 1; $i <= 12; $i++) {
            Circle::koreksi($a->id, 1000, "Koreksi $i", $this->admin->id);
        }
        $this->masuk();
        $this->get('/etalase/member/circle')->assertInertia(fn (Assert $p) => $p->has('riwayat', 10)->where('halaman.total', 12)->where('halaman.lastPage', 2));
        $this->get('/etalase/member/circle?page=2')->assertInertia(fn (Assert $p) => $p->has('riwayat', 2));
    }

    public function test_anggota_ditangguhkan_melihat_saldo_tapi_tidak_bisa_membuka_atau_mengajukan_pencairan(): void
    {
        $a = $this->aktifDenganPenjualan(5);
        Circle::tangguhkan($a->id, $this->admin->id, 'Curiga beli sendiri');
        Carbon::setTestNow('2026-12-26 03:00:00');
        $this->masuk();

        $this->get('/etalase/member/circle')->assertInertia(fn (Assert $p) => $p->where('anggota.status', 'ditangguhkan')->where('anggota.decision_note', 'Curiga beli sendiri')->where('saldo.tersedia', 92500)->has('voucher', 0));
        $this->get('/etalase/member/circle/pencairan')->assertRedirect('/etalase/member/circle');
        $this->post('/etalase/member/circle/pencairan', ['bank_name' => 'BCA', 'account_number' => '1234567890', 'account_name' => 'Sari'])->assertSessionHasErrors('payout');
        $this->assertSame(0, DB::table('affiliate_payouts')->count());
    }

    public function test_halaman_pencairan_hanya_untuk_anggota_aktif(): void
    {
        $this->masuk();
        $this->get('/etalase/member/circle/pencairan')->assertRedirect('/etalase/member/circle');   // belum mengajukan
        $this->post('/etalase/member/circle/pencairan', [])->assertNotFound();
        Circle::ajukan($this->cust);
        $this->get('/etalase/member/circle/pencairan')->assertRedirect('/etalase/member/circle');   // masih diajukan
    }

    public function test_ajukan_pencairan_seluruh_saldo_menyimpan_rekening_dan_menampilkan_riwayat(): void
    {
        $a = $this->aktifDenganPenjualan(6);                          // 6 x 18.500 = 111.000
        Carbon::setTestNow('2026-12-26 03:00:00');
        $this->masuk();
        $this->get('/etalase/member/circle/pencairan')->assertInertia(fn (Assert $p) => $p->where('saldo.tersedia', 111000)->where('terbuka', false)->where('rekening.bank_name', null)->has('riwayat', 0));

        $this->post('/etalase/member/circle/pencairan', ['bank_name' => 'BCA', 'account_number' => '1234 567890', 'account_name' => 'Sari Wulandari'])->assertRedirect('/etalase/member/circle/pencairan')->assertSessionHasNoErrors();
        $p = DB::table('affiliate_payouts')->first();
        $this->assertSame(111000, (int) $p->amount);
        $this->assertSame('diajukan', $p->status);

        $this->get('/etalase/member/circle/pencairan')->assertInertia(fn (Assert $p) => $p->where('terbuka', true)->where('saldo.tersedia', 0)->where('saldo.diajukan', 111000)
            ->where('rekening.account_number', '1234567890')->has('riwayat', 1)->where('riwayat.0.norek', '7890')->where('riwayat.0.status', 'diajukan')->missing('riwayat.0.account_number'));
        $this->post('/etalase/member/circle/pencairan', ['bank_name' => 'BCA', 'account_number' => '1234567890', 'account_name' => 'Sari'])->assertSessionHasErrors('payout');   // sudah ada yang diproses

        // ditolak: alasan tampil, saldo kembali
        Circle::tolakPencairan((int) $p->id, $this->admin->id, 'Nama rekening tidak cocok');
        $this->get('/etalase/member/circle/pencairan')->assertInertia(fn (Assert $p) => $p->where('terbuka', false)->where('riwayat.0.decision_note', 'Nama rekening tidak cocok')->where('saldo.tersedia', 111000));
    }

    public function test_pencairan_di_bawah_minimal_atau_rekening_salah_ditolak(): void
    {
        $this->aktifDenganPenjualan(2);                               // 37.000, di bawah minimal
        Carbon::setTestNow('2026-12-26 03:00:00');
        $this->masuk();
        $this->post('/etalase/member/circle/pencairan', ['bank_name' => 'BCA', 'account_number' => '1234567890', 'account_name' => 'Sari'])->assertSessionHasErrors('payout');
        $this->post('/etalase/member/circle/pencairan', ['bank_name' => '', 'account_number' => 'abc', 'account_name' => ''])->assertSessionHasErrors(['bank_name']);
        $this->assertSame(0, DB::table('affiliate_payouts')->count());
    }
}
