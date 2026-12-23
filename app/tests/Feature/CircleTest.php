<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\Circle;
use App\Support\Penjualan;
use App\Support\Setting;
use App\Support\Toko;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

// Kimaya Circle (logika inti): keanggotaan, komisi saat lunas, pembatalan saat void, saldo, dan pencairan.
// Pesanan memakai Toko::pesan apa adanya, lalu affiliate_id dipasang langsung (halaman etalase untuk kode Circle belum ada).
class CircleTest extends TestCase
{
    use RefreshDatabase;

    protected int $v;        // varian voucher Rp200.000 yang ikut Circle
    protected int $vBiasa;   // varian voucher Rp200.000 yang TIDAK ikut Circle
    protected int $tpl;
    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-22 03:00:00');
        $this->admin = User::factory()->create(['role' => 'admin', 'is_active' => 1]);
        $this->outlet();
        $this->tpl = $this->template(['affiliate_enabled' => 1]);
        $this->v = $this->varian($this->tpl);
        $this->vBiasa = $this->varian($this->template(['name' => 'Voucher Biasa']));
        Setting::put('circle', array_merge(Circle::atur(), ['commission_type' => 'percent', 'commission_value' => 10, 'hold_days' => 3, 'min_payout' => 100000]));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function template(array $o = []): int
    {
        return DB::table('voucher_templates')->insertGetId(array_merge(['name' => 'Free Balinese', 'type' => 'free_treatment', 'sell_price' => 200000, 'validity_mode' => 'days', 'validity_days' => 90, 'all_branches' => 1, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()], $o));
    }

    private function varian(int $tpl): int
    {
        return $this->jualOnline($tpl, 50);
    }

    private function customer(string $phone = '628111000111'): int
    {
        static $n = 0;
        $n++;

        return DB::table('customers')->insertGetId(['name' => "Anggota $n", 'phone' => $phone === '628111000111' ? '6281110'.str_pad((string) $n, 5, '0', STR_PAD_LEFT) : $phone, 'created_at' => now(), 'updated_at' => now()]);
    }

    // anggota aktif lengkap dengan kode
    private function anggota(?string $phone = null): object
    {
        $c = $this->customer($phone ?? '628111000111');

        return Circle::tambah($c, $this->admin->id);
    }

    // pesanan lunas lewat kode Circle; diskon (per baris) dipasang lebih dulu bila diminta
    private function lunas(object $a, int $qty = 1, int $diskon = 0, ?int $variant = null, string $phone = '0812-3456-7890'): array
    {
        $o = Toko::pesan(['name' => 'Budi', 'phone' => $phone, 'branch_id' => $this->outlet(), 'items' => [['template_id' => $variant ?? $this->v, 'qty' => $qty]]]);
        DB::table('shop_orders')->where('id', $o->id)->update(['affiliate_id' => $a->id]);
        if ($diskon) {
            DB::table('shop_order_items')->where('order_id', $o->id)->update(['discount' => $diskon]);
        }
        $sale = Toko::lunas($o->id, ['via' => 'moota', 'reference' => 'MT-'.$o->id]);

        return [$o->id, $sale];
    }

    private function sisa(object $a, int $hari = 0): array
    {
        if ($hari) {
            Carbon::setTestNow(now()->addDays($hari));
        }

        return Circle::saldo($a->id);
    }

    // ---------------------------------------------------------------- keanggotaan

    public function test_ajukan_setujui_membuat_kode_unik_dan_ditolak_boleh_ajukan_ulang(): void
    {
        $c = $this->customer();
        $a = Circle::ajukan($c);
        $this->assertSame('diajukan', $a->status);
        $this->assertNull($a->code);
        try {
            Circle::ajukan($c);
            $this->fail('pengajuan ganda harus ditolak');
        } catch (ValidationException) {
        }

        $a = Circle::tolak($a->id, $this->admin->id, 'Data belum lengkap');
        $this->assertSame('ditolak', $a->status);
        $this->assertSame('Data belum lengkap', $a->decision_note);

        $a = Circle::ajukan($c);                                   // ajukan ulang: catatan lama hilang
        $this->assertSame('diajukan', $a->status);
        $this->assertNull($a->decision_note);

        $a = Circle::setujui($a->id, $this->admin->id);
        $this->assertSame('aktif', $a->status);
        $this->assertMatchesRegularExpression('/^[A-HJ-NP-Z2-9]{7}$/', $a->code);
        $kode = $a->code;
        $this->assertSame($kode, Circle::cari(' '.strtolower($kode).' ')->code);   // huruf kecil dan spasi tetap cocok

        $this->expectException(ValidationException::class);        // sudah diputuskan, tidak bisa disetujui dua kali
        Circle::setujui($a->id, $this->admin->id);
    }

    public function test_kode_hanya_berlaku_untuk_anggota_aktif_dan_tanggal_kode_tidak_berubah(): void
    {
        $a = $this->anggota();
        Circle::tangguhkan($a->id, $this->admin->id, 'Curiga');
        $this->assertNull(Circle::cari($a->code));
        Circle::pulihkan($a->id, $this->admin->id);
        $this->assertSame($a->code, Circle::cari($a->code)->code);    // kode sama setelah pulih
        $this->assertNull(Circle::cari('ZZZZZZZ'));
        $this->assertNull(Circle::cari(''));
    }

    public function test_daftar_customer_menandai_anggota_kol_yang_aktif(): void
    {
        $this->anggota();
        $this->actingAs($this->admin)->get('/customer')->assertInertia(fn ($p) => $p->where('customers.rows.0.kol', 1));
        $this->customer('628111000888');   // bukan KOL, tidak ikut di saringan
        $this->get('/customer?tab=kol')->assertInertia(fn ($p) => $p->where('customers.total', 1)->where('customers.rows.0.kol', 1));
        DB::table('affiliates')->update(['status' => 'ditangguhkan']);
        $this->get('/customer')->assertInertia(fn ($p) => $p->where('customers.rows.0.kol', null));
    }

    public function test_admin_menjadikan_kol_dari_daftar_customer_dan_lewat_nama(): void
    {
        $id = $this->customer('628111000999');
        $this->actingAs($this->admin)->post("/customer/$id/kol")->assertSessionHasNoErrors();
        $this->assertSame('aktif', DB::table('affiliates')->where('customer_id', $id)->value('status'));
        $this->post("/customer/$id/kol")->assertSessionHasErrors('customer');   // sudah KOL

        $santi = $this->customer('628111000998');
        $bukan = $this->customer('628111000997');
        DB::table('customers')->where('id', $santi)->update(['name' => 'Santi (KOL)']);
        DB::table('customers')->where('id', $bukan)->update(['name' => 'Kolifah']);
        $this->artisan('kol:tandai-nama')->assertSuccessful();
        $this->assertSame(1, DB::table('affiliates')->count());   // tanpa --jalankan tidak mengubah apa pun
        $this->artisan('kol:tandai-nama', ['--jalankan' => true])->assertSuccessful();
        $this->assertSame([$id, $santi], DB::table('affiliates')->orderBy('customer_id')->pluck('customer_id')->map(fn ($x) => (int) $x)->all());
    }

    public function test_aktif_tanpa_kode_ditolak_database(): void
    {
        $c = $this->customer();
        $this->expectException(QueryException::class);
        DB::insert("INSERT INTO affiliates (customer_id, status, applied_at, created_at, updated_at) VALUES (?, 'aktif', NOW(), NOW(), NOW())", [$c]);
    }

    public function test_ajukan_wajib_punya_nomor_hp(): void
    {
        $c = DB::table('customers')->insertGetId(['name' => 'Tanpa HP', 'created_at' => now(), 'updated_at' => now()]);
        $this->expectException(ValidationException::class);
        Circle::ajukan($c);
    }

    // ---------------------------------------------------------------- komisi

    public function test_komisi_dihitung_dari_nilai_setelah_diskon_dan_tertahan_sesuai_masa_tahan(): void
    {
        $a = $this->anggota();
        [, $sale] = $this->lunas($a, 1, 20000);          // 200.000 - 20.000 = 180.000 x 10% = 18.000

        $it = DB::table('sale_items')->where('sale_id', $sale)->first();
        $this->assertSame(18000, (int) $it->affiliate_commission_amount);
        $this->assertSame('10%', $it->affiliate_commission_label);
        $this->assertSame($a->id, (int) $it->affiliate_id);

        $l = DB::table('affiliate_ledger')->where('affiliate_id', $a->id)->first();
        $this->assertSame('komisi', $l->type);
        $this->assertSame('2026-12-25 03:00:00', $l->available_at);     // paid_at + 3 hari

        $s = Circle::saldo($a->id);
        $this->assertSame(18000, $s['total']);
        $this->assertSame(18000, $s['pending']);
        $this->assertSame(0, $s['tersedia']);

        Carbon::setTestNow('2026-12-25 03:00:01');
        $s = Circle::saldo($a->id);
        $this->assertSame(0, $s['pending']);
        $this->assertSame(18000, $s['tersedia']);
    }

    public function test_komisi_nominal_per_voucher_dan_nilai_template_menimpa_bawaan(): void
    {
        $a = $this->anggota();
        DB::table('voucher_templates')->where('id', $this->tpl)->update(['affiliate_commission_type' => 'nominal', 'affiliate_commission_value' => 15000]);
        [, $sale] = $this->lunas($a, 3);                  // 3 x 15.000
        $it = DB::table('sale_items')->where('sale_id', $sale)->first();
        $this->assertSame(45000, (int) $it->affiliate_commission_amount);
        $this->assertSame('Rp 15.000/unit', $it->affiliate_commission_label);
    }

    public function test_komisi_tidak_pernah_melebihi_nilai_baris(): void
    {
        $a = $this->anggota();
        DB::table('voucher_templates')->where('id', $this->tpl)->update(['affiliate_commission_type' => 'nominal', 'affiliate_commission_value' => 500000]);
        [, $sale] = $this->lunas($a);
        $this->assertSame(200000, (int) DB::table('sale_items')->where('sale_id', $sale)->value('affiliate_commission_amount'));
    }

    public function test_tanpa_kode_voucher_tidak_ikut_circle_dan_komisi_nol_tidak_tercatat(): void
    {
        $a = $this->anggota();
        // pesanan biasa tanpa kode Circle
        $o = Toko::pesan(['name' => 'Budi', 'phone' => '0812-3456-7890', 'branch_id' => $this->outlet(), 'items' => [['template_id' => $this->v, 'qty' => 1]]]);
        Toko::lunas($o->id, ['via' => 'moota', 'reference' => 'MT-A']);
        // voucher yang tidak ikut Circle
        [, $sale] = $this->lunas($a, 1, 0, $this->vBiasa);
        // bawaan komisi 0
        Setting::put('circle', array_merge(Circle::atur(), ['commission_value' => 0]));
        $this->lunas($a);

        $this->assertSame(0, DB::table('affiliate_ledger')->count());
        $this->assertSame(0, (int) DB::table('sale_items')->where('sale_id', $sale)->value('affiliate_commission_amount'));
    }

    public function test_anggota_ditangguhkan_tidak_mendapat_komisi_baru_tapi_saldo_lama_tetap(): void
    {
        $a = $this->anggota();
        $this->lunas($a);
        Circle::tangguhkan($a->id, $this->admin->id);
        $this->lunas($a);
        $this->assertSame(1, DB::table('affiliate_ledger')->count());
        $this->assertSame(20000, Circle::saldo($a->id)['total']);
    }

    // ---------------------------------------------------------------- void dan batal

    public function test_void_membatalkan_komisi_sekali_saja_dan_dampakvoid_menyebutnya(): void
    {
        $a = $this->anggota();
        [, $sale] = $this->lunas($a);                       // komisi 20.000
        $this->assertContains("Komisi KOL {$a->code} Rp 20.000 dibatalkan", Penjualan::dampakVoid($sale));

        Penjualan::batalkan($sale, $this->admin->id);
        $this->assertSame(0, Circle::saldo($a->id)['total']);
        $this->assertSame(0, Circle::saldo($a->id)['pending']);   // yang dibatalkan tidak lagi dihitung tertahan
        $this->assertSame(1, DB::table('affiliate_ledger')->where('type', 'batal')->count());
        $this->assertSame(-20000, (int) DB::table('affiliate_ledger')->where('type', 'batal')->value('amount'));
        $this->assertNotContains("Komisi KOL {$a->code} Rp 20.000 dibatalkan", Penjualan::dampakVoid($sale));

        $this->assertSame(0, DB::transaction(fn () => Circle::batalkanSale($sale, $this->admin->id)));   // panggilan ulang = tidak melakukan apa-apa
        $this->assertSame(1, DB::table('affiliate_ledger')->where('type', 'batal')->count());
    }

    public function test_batalkan_komisi_pesanan_manual_wajib_alasan_dan_tidak_bisa_dua_kali(): void
    {
        $a = $this->anggota();
        [$order] = $this->lunas($a);
        try {
            Circle::batalkanKomisiPesanan($order, $this->admin->id, ' ');
            $this->fail('alasan wajib');
        } catch (ValidationException) {
        }
        $this->assertSame(1, Circle::batalkanKomisiPesanan($order, $this->admin->id, 'Beli sendiri'));
        $this->assertSame(0, Circle::saldo($a->id)['total']);
        $this->expectException(ValidationException::class);
        Circle::batalkanKomisiPesanan($order, $this->admin->id, 'Beli sendiri');
    }

    public function test_indeks_unik_menolak_komisi_ganda_pada_satu_baris_faktur(): void
    {
        $a = $this->anggota();
        [, $sale] = $this->lunas($a);
        $item = (int) DB::table('sale_items')->where('sale_id', $sale)->value('id');
        $this->expectException(QueryException::class);
        DB::insert("INSERT INTO affiliate_ledger (affiliate_id, type, amount, sale_item_id, available_at, created_at) VALUES (?, 'komisi', 100, ?, NOW(), NOW())", [$a->id, $item]);
    }

    public function test_beli_sendiri_terdeteksi_dari_nomor_hp_sama(): void
    {
        $a = $this->anggota('628123450001');
        [$sama] = $this->lunas($a, 1, 0, null, '0812-3450-001');
        [$lain] = $this->lunas($a, 1, 0, null, '0899-0000-111');
        $this->assertNotNull(Circle::beliSendiri(DB::table('shop_orders')->find($sama)));
        $this->assertNull(Circle::beliSendiri(DB::table('shop_orders')->find($lain)));
        $this->assertSame(2, DB::table('affiliate_ledger')->where('type', 'komisi')->count());   // hanya peringatan: komisi tetap tercatat
    }

    // ---------------------------------------------------------------- pencairan

    private function rek(): array
    {
        return ['bank_name' => 'BCA', 'account_number' => '123 456-7890', 'account_name' => 'Budi Santoso'];
    }

    // komisi 100.000 yang sudah lewat masa tahan: 5 voucher x 10% x 200.000
    private function saldoSiap(): object
    {
        $a = $this->anggota();
        $this->lunas($a, 5);
        Carbon::setTestNow('2026-12-26 03:00:00');

        return $a;
    }

    public function test_pencairan_mengambil_seluruh_saldo_tersedia_dan_menyalin_rekening(): void
    {
        $a = $this->saldoSiap();
        $p = Circle::ajukanPencairan($a->id, $this->rek());
        $this->assertSame(100000, (int) $p->amount);
        $this->assertSame('1234567890', $p->account_number);
        $this->assertSame(0, Circle::saldo($a->id)['tersedia']);                         // langsung dikurangi
        $this->assertSame(100000, Circle::saldo($a->id)['diajukan']);
        $this->assertSame('1234567890', DB::table('affiliates')->where('id', $a->id)->value('account_number'));   // diingat untuk pengajuan berikutnya
    }

    public function test_pencairan_ditolak_bila_di_bawah_minimal_atau_masih_tertahan_atau_sedang_diproses(): void
    {
        $a = $this->anggota();
        $this->lunas($a, 2);                                                              // 40.000: di bawah minimal
        Carbon::setTestNow('2026-12-26 03:00:00');
        try {
            Circle::ajukanPencairan($a->id, $this->rek());
            $this->fail('di bawah minimal');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('minimal pencairan', $e->errors()['payout'][0]);
        }

        Setting::put('circle', array_merge(Circle::atur(), ['min_payout' => 30000]));    // minimal diatur Admin
        Circle::ajukanPencairan($a->id, $this->rek());
        try {
            Circle::ajukanPencairan($a->id, $this->rek());
            $this->fail('ganda');
        } catch (ValidationException) {
        }

        $b = $this->anggota();
        $this->lunas($b, 5);                                                              // masih tertahan
        $this->expectException(ValidationException::class);
        Circle::ajukanPencairan($b->id, $this->rek());
    }

    public function test_pencairan_ditangguhkan_ditolak_dan_rekening_tidak_valid_ditolak(): void
    {
        $a = $this->saldoSiap();
        try {
            Circle::ajukanPencairan($a->id, array_merge($this->rek(), ['account_number' => 'abc']));
            $this->fail('rekening tidak valid');
        } catch (ValidationException) {
        }
        Circle::tangguhkan($a->id, $this->admin->id);
        $this->expectException(ValidationException::class);
        Circle::ajukanPencairan($a->id, $this->rek());
    }

    public function test_setujui_lalu_selesai_tidak_mengubah_saldo_lagi(): void
    {
        $a = $this->saldoSiap();
        $p = Circle::ajukanPencairan($a->id, $this->rek());
        try {
            Circle::selesaiPencairan($p->id, $this->admin->id, 'TRF-1');   // belum disetujui
            $this->fail('harus disetujui dulu');
        } catch (ValidationException) {
        }
        Circle::setujuiPencairan($p->id, $this->admin->id);
        $p = Circle::selesaiPencairan($p->id, $this->admin->id, 'TRF-1');
        $this->assertSame('selesai', $p->status);
        $this->assertSame('TRF-1', $p->reference);
        $s = Circle::saldo($a->id);
        $this->assertSame(0, $s['total']);
        $this->assertSame(100000, $s['dicairkan']);
        $this->assertSame(0, $s['diajukan']);
        $this->assertSame(0, DB::table('affiliate_ledger')->where('type', 'koreksi')->count());
    }

    public function test_tolak_pencairan_mengembalikan_saldo_wajib_catatan_dan_membuka_pengajuan_baru(): void
    {
        $a = $this->saldoSiap();
        $p = Circle::ajukanPencairan($a->id, $this->rek());
        try {
            Circle::tolakPencairan($p->id, $this->admin->id, '');
            $this->fail('catatan wajib');
        } catch (ValidationException) {
        }
        $p = Circle::tolakPencairan($p->id, $this->admin->id, 'Nama rekening tidak cocok');
        $this->assertSame('ditolak', $p->status);
        $this->assertSame(100000, Circle::saldo($a->id)['tersedia']);                     // saldo kembali
        $p2 = Circle::ajukanPencairan($a->id, $this->rek());                              // boleh ajukan lagi
        $this->assertSame('diajukan', $p2->status);

        $this->expectException(ValidationException::class);                              // yang sudah ditolak tidak bisa ditolak lagi (saldo tidak kembali dua kali)
        Circle::tolakPencairan($p->id, $this->admin->id, 'Ulang');
    }

    public function test_komisi_dibatalkan_setelah_dicairkan_membuat_saldo_tersedia_minus_dan_koreksi_menutupnya(): void
    {
        $a = $this->anggota();
        [, $sale] = $this->lunas($a, 5);                                                  // 100.000
        Carbon::setTestNow('2026-12-26 03:00:00');
        Circle::ajukanPencairan($a->id, $this->rek());
        Penjualan::batalkan($sale, $this->admin->id);                                     // void sesudah dicairkan
        $this->assertSame(-100000, Circle::saldo($a->id)['tersedia']);

        Circle::koreksi($a->id, 100000, 'Dipotong dari komisi berikutnya', $this->admin->id);
        $this->assertSame(0, Circle::saldo($a->id)['tersedia']);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'circle.koreksi')->count());
    }

    public function test_setujui_pencairan_anggota_ditangguhkan_ditolak(): void
    {
        $a = $this->saldoSiap();
        $p = Circle::ajukanPencairan($a->id, $this->rek());
        Circle::tangguhkan($a->id, $this->admin->id);
        $this->expectException(ValidationException::class);
        Circle::setujuiPencairan($p->id, $this->admin->id);
    }

    // ---------------------------------------------------------------- integrasi lain

    public function test_satu_pesanan_tidak_boleh_punya_kupon_dan_kode_circle_sekaligus(): void
    {
        $a = $this->anggota();
        $k = DB::table('shop_coupons')->insertGetId(['code' => 'HEMAT', 'type' => 'nominal', 'value' => 1000, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $o = Toko::pesan(['name' => 'Budi', 'phone' => '0812-3456-7890', 'branch_id' => $this->outlet(), 'items' => [['template_id' => $this->v, 'qty' => 1]]]);
        $this->expectException(QueryException::class);
        DB::table('shop_orders')->where('id', $o->id)->update(['coupon_id' => $k, 'affiliate_id' => $a->id]);
    }

    public function test_customer_anggota_tidak_bisa_dihapus_dan_gabung_memindahkan_keanggotaan(): void
    {
        $a = $this->anggota();
        $dup = $a->customer_id;
        $target = $this->customer();
        $this->actingAs($this->admin)->post("/customer/$dup/gabung", ['target_id' => $target])->assertRedirect("/customer/$target");
        $this->assertSame($target, (int) DB::table('affiliates')->where('id', $a->id)->value('customer_id'));

        $this->actingAs($this->admin)->delete("/customer/$target")->assertSessionHasErrors('hapus');   // punya keanggotaan = ditolak foreign key
        $this->assertDatabaseHas('customers', ['id' => $target]);
    }

    // ---------------------------------------------------------------- Tahap 3: etalase dan checkout

    // potongan Circle Rp15.000 per voucher untuk template yang ikut
    private function diskon15(): void
    {
        DB::table('voucher_templates')->where('id', $this->tpl)->update(['affiliate_discount_type' => 'nominal', 'affiliate_discount_value' => 15000]);
    }

    private function pesanKode(?string $coupon, array $o = []): object
    {
        return Toko::pesan(array_merge(['name' => 'Budi', 'phone' => '0812-3456-7890', 'coupon' => $coupon, 'branch_id' => $this->outlet(), 'items' => [['template_id' => $this->v, 'qty' => 2]]], $o));
    }

    public function test_kode_circle_di_kolom_kupon_memberi_diskon_menautkan_pesanan_dan_komisi_dari_nilai_setelah_diskon(): void
    {
        $this->diskon15();
        $a = $this->anggota();
        $o = $this->pesanKode(strtolower($a->code));                 // huruf kecil tetap cocok
        $this->assertSame(30000, (int) $o->discount_total);
        $this->assertSame($a->id, (int) $o->affiliate_id);
        $this->assertNull($o->coupon_id);
        $this->assertSame(30000, (int) DB::table('shop_order_items')->where('order_id', $o->id)->value('discount'));
        $this->assertSame(370000 + (int) $o->unique_code, (int) $o->payable_total);

        $sale = Toko::lunas($o->id, ['via' => 'moota', 'reference' => 'MT-1']);
        $it = DB::table('sale_items')->where('sale_id', $sale)->first();
        $this->assertSame('coupon', $it->discount_kind);
        $this->assertSame(37000, (int) $it->affiliate_commission_amount);   // (400.000 - 30.000) x 10%
    }

    public function test_kupon_didahulukan_dan_satu_pesanan_satu_kode(): void
    {
        $this->diskon15();
        $a = $this->anggota();
        DB::table('shop_coupons')->insert(['code' => 'HEMAT', 'type' => 'nominal', 'value' => 10000, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $o = $this->pesanKode('HEMAT', ['ref' => $a->code]);          // kupon diketik, kode link diabaikan
        $this->assertNull($o->affiliate_id);
        $this->assertNotNull($o->coupon_id);
        $this->assertSame(10000, (int) $o->discount_total);
    }

    public function test_kode_diketik_yang_tidak_bisa_dipakai_ditolak_dan_tidak_menyisakan_pesanan_atau_stok_tertahan(): void
    {
        $this->diskon15();
        $a = $this->anggota();
        $stok = $this->sisaTpl($this->v);
        $kasus = [
            'tidak ada' => ['ZZZZZZZ', [], 'tidak berlaku'],
            'milik sendiri' => [$a->code, ['member_customer_id' => $a->customer_id], 'milikmu sendiri'],
            'voucher tidak ikut Circle' => [$a->code, ['branch_id' => $this->outlet(), 'items' => [['template_id' => $this->vBiasa, 'qty' => 1]]], 'tidak berlaku untuk voucher'],
        ];
        foreach ($kasus as $nama => [$kode, $tambah, $isi]) {
            try {
                $this->pesanKode($kode, $tambah);
                $this->fail("$nama harus ditolak");
            } catch (ValidationException $e) {
                $this->assertStringContainsString($isi, $e->errors()['coupon'][0], $nama);
            }
        }
        Circle::tangguhkan($a->id, $this->admin->id);
        try {
            $this->pesanKode($a->code);                              // anggota ditangguhkan
            $this->fail('ditangguhkan harus ditolak');
        } catch (ValidationException) {
        }
        $this->assertSame(0, DB::table('shop_orders')->count());
        $this->assertSame($stok, $this->sisaTpl($this->v));
    }

    public function test_kode_dari_link_dipakai_diam_diam_dan_bila_tak_bisa_dipakai_harga_normal_tanpa_galat(): void
    {
        $this->diskon15();
        $a = $this->anggota();
        $o = $this->pesanKode(null, ['ref' => $a->code]);
        $this->assertSame($a->id, (int) $o->affiliate_id);
        $this->assertSame(30000, (int) $o->discount_total);

        $normal = [
            'milik sendiri' => ['ref' => $a->code, 'member_customer_id' => $a->customer_id],
            'voucher tidak ikut' => ['ref' => $a->code, 'branch_id' => $this->outlet(), 'items' => [['template_id' => $this->vBiasa, 'qty' => 1]]],
            'kode palsu' => ['ref' => 'ZZZZZZZ'],
        ];
        foreach ($normal as $nama => $in) {
            $o = $this->pesanKode(null, $in);
            $this->assertNull($o->affiliate_id, $nama);
            $this->assertSame(0, (int) $o->discount_total, $nama);
        }
        Circle::tangguhkan($a->id, $this->admin->id);
        $this->assertNull($this->pesanKode(null, ['ref' => $a->code])->affiliate_id);
    }

    public function test_link_ref_memasang_cookie_katalog_menampilkan_harga_diskon_dan_cookie_mengingat_tanpa_ref(): void
    {
        $this->diskon15();
        $a = $this->anggota();
        $this->get('/home?ref='.strtolower($a->code))->assertOk()
            ->assertCookie('circle_ref', $a->code)
            ->assertInertia(fn (Assert $p) => $p->where('circle.status', 'aktif')->where('circle.code', $a->code)
                ->where('products.0.circle_diskon', 15000)->where('products.0.harga', 200000)->where('products.1.circle_diskon', 0));   // urut nama: products.0 = Free Balinese (ikut Circle), products.1 = Voucher Biasa

        // kunjungan berikutnya tanpa ?ref=: cookie yang mengingat
        $this->withCookie('circle_ref', $a->code)->get('/home')
            ->assertInertia(fn (Assert $p) => $p->where('circle.status', 'aktif')->where('products.0.circle_diskon', 15000));
        $this->withCookie('circle_ref', $a->code)->get("/home/produk/t{$this->v}?c=KE1")
            ->assertInertia(fn (Assert $p) => $p->where('variants.0.circle_diskon', 15000)->where('variants.0.price', 200000)->missing('variants.0.affiliate_enabled'));

        // tanpa kode: tidak ada banner dan tidak ada potongan (cookie tes bertahan antar-request, jadi dikosongkan)
        $this->defaultCookies = [];
        $this->get('/home')->assertInertia(fn (Assert $p) => $p->where('circle', null)->where('products.0.circle_diskon', 0));
    }

    public function test_masa_cookie_mengikuti_pengaturan_ref_days(): void
    {
        $a = $this->anggota();
        Setting::put('circle', array_merge(Circle::atur(), ['ref_days' => 40]));
        $r = $this->get('/home?ref='.$a->code);
        $c = collect($r->headers->getCookies())->firstWhere(fn ($k) => $k->getName() === 'circle_ref');
        $this->assertNotNull($c);
        $this->assertEqualsWithDelta(now()->addDays(40)->getTimestamp(), $c->getExpiresTime(), 5);
    }

    public function test_link_dengan_kode_tidak_aktif_tidak_memasang_cookie_dan_tidak_menghapus_kode_lama(): void
    {
        $this->diskon15();
        $a = $this->anggota();
        $this->get('/home?ref=ZZZZZZZ')->assertCookieMissing('circle_ref')
            ->assertInertia(fn (Assert $p) => $p->where('circle.status', 'nonaktif')->where('circle.code', 'ZZZZZZZ')->where('products.0.circle_diskon', 0));

        // kode lama di browser tetap sah walau link terakhir salah
        $this->withCookie('circle_ref', $a->code)->get('/home?ref=ZZZZZZZ')
            ->assertInertia(fn (Assert $p) => $p->where('circle.status', 'nonaktif'));
    }

    public function test_cookie_basi_dilupakan_tanpa_banner_dan_link_baru_menggantikan_kode_lama(): void
    {
        $a = $this->anggota();
        $b = $this->anggota();
        Circle::tangguhkan($a->id, $this->admin->id);
        $this->withCookie('circle_ref', $a->code)->get('/home')
            ->assertInertia(fn (Assert $p) => $p->where('circle', null))
            ->assertCookieExpired('circle_ref');

        Cookie::flushQueuedCookies();   // jar cookie dipakai ulang antar-request dalam satu tes; di produksi tiap request proses baru
        $this->withCookie('circle_ref', $b->code)->get('/home?ref='.$a->code)->assertCookieMissing('circle_ref');   // a ditangguhkan: bukan "terbaru yang sah"
        $c = $this->anggota();
        Cookie::flushQueuedCookies();
        $this->withCookie('circle_ref', $b->code)->get('/home?ref='.$c->code)->assertCookie('circle_ref', $c->code);
    }

    public function test_member_membuka_link_miliknya_sendiri_tidak_dapat_diskon_dan_cookie_tidak_dipasang(): void
    {
        $this->diskon15();
        $a = $this->anggota();
        $this->withSession(['member_customer_id' => $a->customer_id])->get('/home?ref='.$a->code)
            ->assertCookieMissing('circle_ref')
            ->assertInertia(fn (Assert $p) => $p->where('circle.status', 'sendiri')->where('products.0.circle_diskon', 0));
    }

    public function test_checkout_menunjukkan_potongan_per_voucher_dan_pesan_memakai_kode_dari_cookie(): void
    {
        $this->diskon15();
        $a = $this->anggota();
        $this->withCookie('circle_ref', $a->code)->get("/home/checkout?c=KE1&i=t{$this->v}:2")
            ->assertInertia(fn (Assert $p) => $p->where('items.0.price', 200000)->where('items.0.circle_diskon', 15000)->where('circle.status', 'aktif'));
        $this->withCookie('circle_ref', $a->code)->get("/home/checkout?c=KE1&i=t{$this->vBiasa}:1")
            ->assertInertia(fn (Assert $p) => $p->where('items.0.circle_diskon', 0));

        $this->withCookie('circle_ref', $a->code)->post('/home/pesan', ['name' => 'Budi', 'phone' => '081234567890', 'branch_id' => $this->outlet(), 'items' => [['template_id' => $this->v, 'qty' => 2]]])->assertSessionHasNoErrors();
        $o = DB::table('shop_orders')->first();
        $this->assertSame($a->id, (int) $o->affiliate_id);
        $this->assertSame(30000, (int) $o->discount_total);

        $this->get("/home/pesanan/{$o->token}")->assertInertia(fn (Assert $p) => $p->where('o.circle_code', $a->code)->where('o.discount_total', 30000));
    }

    public function test_pesan_lewat_http_member_yang_sama_dengan_pemilik_kode_ditolak_bila_diketik_dan_diam_bila_dari_link(): void
    {
        $this->diskon15();
        $a = $this->anggota();
        $sesi = ['member_customer_id' => $a->customer_id];
        $isi = ['name' => 'Budi', 'phone' => '081234567890', 'branch_id' => $this->outlet(), 'items' => [['template_id' => $this->v, 'qty' => 1]]];
        $this->withSession($sesi)->post('/home/pesan', $isi + ['coupon' => $a->code])->assertSessionHasErrors('coupon');
        $this->assertSame(0, DB::table('shop_orders')->count());

        $this->withSession($sesi)->withCookie('circle_ref', $a->code)->post('/home/pesan', $isi)->assertSessionHasNoErrors();
        $this->assertNull(DB::table('shop_orders')->value('affiliate_id'));
    }

    public function test_lepas_kode_menghapus_cookie_dan_kembali_ke_halaman_asal_tanpa_ref(): void
    {
        $r = $this->withHeader('referer', 'http://localhost/home/produk/3?ref=ABCDEFG&c=KE1')->post('/home/circle/lepas');
        $r->assertRedirect('/home/produk/3?c=KE1')->assertCookieExpired('circle_ref');

        // referer luar tidak boleh jadi alamat tujuan luar (//host)
        $this->withHeader('referer', 'https://x.test//evil.example/a')->post('/home/circle/lepas')->assertRedirect('/evil.example/a');
        $this->flushHeaders()->post('/home/circle/lepas')->assertRedirect('/');   // tanpa referer: ke beranda
    }
}
