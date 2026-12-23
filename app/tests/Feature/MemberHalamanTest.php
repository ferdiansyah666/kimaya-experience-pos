<?php

namespace Tests\Feature;

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

// Halaman member terpisah (poin, voucher, pesanan, profil): data yang dibutuhkan desain datang dari server, bukan dihitung di browser.
class MemberHalamanTest extends TestCase
{
    use RefreshDatabase;

    private int $cust;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-07 03:00:00');
        $this->cust = DB::table('customers')->insertGetId(['name' => 'Sari', 'phone' => '6281200000001', 'email' => 'sari@mail.com', 'birth_date' => '1995-03-10', 'member_id' => 'MC-KE1-00001', 'member_since' => now(), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('member_accounts')->insert(['customer_id' => $this->cust, 'email' => 'sari@mail.com', 'password' => Hash::make('rahasia123'), 'created_at' => now(), 'updated_at' => now()]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function masuk(): void
    {
        $this->post('/home/member/masuk', ['login' => 'sari@mail.com', 'password' => 'rahasia123']);
    }

    public function test_halaman_baru_wajib_masuk(): void
    {
        foreach (['katalog', 'poin', 'voucher', 'pesanan', 'profil'] as $h) {
            $this->get("/home/member/$h")->assertRedirect('/home/member/masuk');
        }
    }

    public function test_voucher_membawa_cabang_durasi_tanda_segera_dan_jumlah(): void
    {
        $cab = $this->outlet();
        $tpl = DB::table('voucher_templates')->insertGetId(['name' => 'Free', 'type' => 'free_treatment', 'validity_mode' => 'days', 'validity_days' => 90, 'all_branches' => 1, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $staf = User::factory()->create(['role' => 'admin'])->id;
        $v = fn ($kode, $nama, $exp, $status, $terms = []) => DB::table('voucher_codes')->insert(['template_id' => $tpl, 'code' => $kode, 'name' => $nama, 'terms' => json_encode($terms), 'expires_on' => $exp, 'status' => $status, 'source' => 'sold', 'issued_by' => $staf, 'issued_at' => now(), 'customer_id' => $this->cust, 'created_at' => now(), 'updated_at' => now()]);
        $v('KEV-FAR0-0000', 'Free Balinese Massage 60 menit', '2027-01-31', 'active');                               // semua cabang, masih lama
        $v('KEV-SOON-0000', 'Potongan Rp50.000', '2026-12-12', 'active', ['type' => 'amount', 'value' => 50000, 'branch_ids' => [$cab]]);   // 5 hari lagi, satu cabang
        $v('KEV-USED-0000', 'Free Body Scrub 90 menit', '2027-01-31', 'used');
        $v('KEV-OLD0-0000', 'Free Facial 45 menit', '2026-11-01', 'active');
        $v('KEV-CANC-0000', 'Dibatalkan', '2027-01-31', 'cancelled');                                                // tidak tampil

        $this->masuk();
        $this->get('/home/member/voucher')->assertInertia(fn (Assert $p) => $p
            ->has('voucher', 4)->where('voucherAktif', 2)
            ->where('jumlah', ['aktif' => 2, 'dipakai' => 1, 'kedaluwarsa' => 1])
            ->where('voucher.0.code', 'KEV-FAR0-0000')->where('voucher.0.cabang', null)->where('voucher.0.durasi', 60)->where('voucher.0.segera', false)
            ->where('voucher.1.code', 'KEV-SOON-0000')->where('voucher.1.cabang', ['Kimaya KE1'])->where('voucher.1.segera', true)->where('voucher.1.jenis', 'amount')->where('voucher.1.durasi', null)
            ->where('voucher.2.state', 'dipakai')->where('voucher.2.segera', false)
            ->where('voucher.3.state', 'kedaluwarsa'));
    }

    public function test_voucher_layanan_multi_pakai_menampilkan_sisa_kali_pakai(): void
    {
        $tpl = DB::table('voucher_templates')->insertGetId(['name' => 'Paket', 'type' => 'free_treatment', 'validity_mode' => 'days', 'validity_days' => 90, 'all_branches' => 1, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $staf = User::factory()->create(['role' => 'admin'])->id;
        DB::table('voucher_codes')->insert(['template_id' => $tpl, 'code' => 'PAKET0001', 'name' => 'Hair Creambath 75 menit', 'terms' => json_encode([]), 'expires_on' => '2027-01-31', 'status' => 'active', 'uses_left' => 4, 'source' => 'sold', 'issued_by' => $staf, 'issued_at' => now(), 'customer_id' => $this->cust, 'created_at' => now(), 'updated_at' => now()]);
        $this->masuk();
        $this->get('/home/member/voucher')->assertInertia(fn (Assert $p) => $p->where('voucher.0.sisa_pakai', 4)->where('voucher.0.saldo', null));
    }

    public function test_gift_voucher_menampilkan_sisa_saldo(): void
    {
        $tpl = DB::table('voucher_templates')->insertGetId(['name' => 'Gift', 'type' => 'gift', 'min_amount' => 100000, 'max_amount' => 1000000, 'validity_mode' => 'days', 'validity_days' => 365, 'all_branches' => 1, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('voucher_codes')->insert(['template_id' => $tpl, 'code' => 'KEV-GIFT-0000', 'name' => 'Gift Voucher 60 menit', 'terms' => json_encode(['type' => 'gift', 'value' => 500000, 'branch_ids' => null]),
            'price' => 500000, 'balance' => 150000, 'expires_on' => '2027-06-30', 'status' => 'active', 'source' => 'sold', 'issued_by' => User::factory()->create(['role' => 'admin'])->id, 'issued_at' => now(), 'customer_id' => $this->cust, 'created_at' => now(), 'updated_at' => now()]);

        $this->masuk();
        // nama berisi "60 menit" tidak membuatnya terbaca sebagai free treatment
        $this->get('/home/member/voucher')->assertInertia(fn (Assert $p) => $p->where('voucher.0.saldo', 150000)->where('voucher.0.nilai', 500000)->where('voucher.0.jenis', 'gift')->where('voucher.0.durasi', null));
    }

    public function test_riwayat_poin_dipaginasi_difilter_dan_bernomor_faktur(): void
    {
        $cab = $this->outlet();
        $cs = User::factory()->create(['role' => 'admin'])->id;
        $sale = DB::table('sales')->insertGetId(['invoice_no' => 'INV-2612-0041', 'branch_id' => $cab, 'customer_id' => $this->cust, 'cashier_id' => $cs, 'status' => 'completed', 'sold_at' => now(), 'subtotal' => 1000, 'discount_total' => 0, 'tax_total' => 0, 'service_total' => 0, 'grand_total' => 1000, 'created_at' => now(), 'updated_at' => now()]);
        $l = fn ($tipe, $poin, $sale = null) => DB::table('point_ledger')->insert(['customer_id' => $this->cust, 'type' => $tipe, 'points' => $poin, 'sale_id' => $sale, 'note' => null, 'created_at' => now()]);
        foreach (range(1, 11) as $i) {
            $l('earn', 100 + $i);
        }
        $l('redeem', -250, $sale);   // baris terbaru: id terbesar

        $this->masuk();
        $this->get('/home/member/poin')->assertInertia(fn (Assert $p) => $p
            ->has('riwayat', 10)->where('halaman', ['page' => 1, 'perPage' => 10, 'total' => 12, 'lastPage' => 2])->where('filter', 'semua')
            ->where('riwayat.0.type', 'redeem')->where('riwayat.0.invoice_no', 'INV-2612-0041')->where('riwayat.1.invoice_no', null)
            ->has('poin.saldo'));
        $this->get('/home/member/poin?page=2')->assertInertia(fn (Assert $p) => $p->has('riwayat', 2)->where('halaman.page', 2));
        $this->get('/home/member/poin?page=99')->assertInertia(fn (Assert $p) => $p->where('halaman.page', 2));   // di luar jangkauan dirapikan
        $this->get('/home/member/poin?f=tukar')->assertInertia(fn (Assert $p) => $p->has('riwayat', 1)->where('halaman.total', 1)->where('filter', 'tukar'));
        $this->get('/home/member/poin?f=dapat')->assertInertia(fn (Assert $p) => $p->has('riwayat', 10)->where('halaman.total', 11));
        $this->get('/home/member/poin?f=sembarang')->assertInertia(fn (Assert $p) => $p->where('filter', 'semua'));   // filter asing = semua
    }

    public function test_pesanan_dipaginasi_dengan_isi_faktur_dan_hanya_milik_sendiri(): void
    {
        $cab = $this->outlet();
        $cs = User::factory()->create(['role' => 'admin'])->id;
        $sale = DB::table('sales')->insertGetId(['invoice_no' => 'INV-1', 'branch_id' => $cab, 'customer_id' => $this->cust, 'cashier_id' => $cs, 'status' => 'completed', 'sold_at' => now(), 'subtotal' => 1000, 'discount_total' => 0, 'tax_total' => 0, 'service_total' => 0, 'grand_total' => 1000, 'created_at' => now(), 'updated_at' => now()]);
        $o = fn ($no, $hp, $o = []) => DB::table('shop_orders')->insertGetId(array_merge(['order_no' => $no, 'token' => str_pad($no, 40, 'x'), 'branch_id' => $cab, 'buyer_name' => 'X', 'buyer_phone' => $hp, 'subtotal' => 1000, 'unique_code' => 5, 'payable_total' => 1005, 'expires_at' => now()->addHours(2), 'created_at' => now(), 'updated_at' => now()], $o));
        foreach (range(1, 11) as $i) {
            $o('KO-'.$i, '6281200000001', ['status' => 'expired']);
        }
        $selesai = $o('KO-SELESAI', '6281200000001', ['status' => 'completed', 'sale_id' => $sale]);
        $o('KO-ORANGLAIN', '6289999999999');
        Schema::disableForeignKeyConstraints();   // isi pesanan cukup baris item; produk dan varian tokonya tidak dibahas di sini
        foreach ([['Balinese Massage 60 menit', 1], ['Body Scrub 90 menit', 2]] as [$nama, $qty]) {
            DB::table('shop_order_items')->insert(['order_id' => $selesai, 'variant_id' => 1, 'kind' => 'voucher', 'item_name' => $nama, 'price' => 500, 'qty' => $qty]);
        }
        Schema::enableForeignKeyConstraints();

        $this->masuk();
        $this->get('/home/member/pesanan')->assertInertia(fn (Assert $p) => $p
            ->has('pesanan', 10)->where('halaman', ['page' => 1, 'perPage' => 10, 'total' => 12, 'lastPage' => 2])
            ->where('pesanan.0.order_no', 'KO-SELESAI')->where('pesanan.0.faktur', true)
            ->where('pesanan.0.items', [['name' => 'Balinese Massage 60 menit', 'qty' => 1], ['name' => 'Body Scrub 90 menit', 'qty' => 2]])
            ->where('pesanan.1.faktur', false)->where('pesanan.1.items', []));
        $this->get('/home/member/pesanan?page=2')->assertInertia(fn (Assert $p) => $p->has('pesanan', 2));
    }

    public function test_profil_hanya_baca_dengan_cara_masuk(): void
    {
        $this->masuk();
        $this->get('/home/member/profil')->assertInertia(fn (Assert $p) => $p
            ->where('profil', ['email' => 'sari@mail.com', 'phone' => '6281200000001', 'birthDate' => '1995-03-10', 'sandi' => true, 'google' => false])
            ->where('c.memberId', 'MC-KE1-00001'));

        DB::table('member_accounts')->where('customer_id', $this->cust)->update(['password' => null, 'google_id' => 'g-123']);
        $this->get('/home/member/profil')->assertInertia(fn (Assert $p) => $p->where('profil.sandi', false)->where('profil.google', true));
    }
}
