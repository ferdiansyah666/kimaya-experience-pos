<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\Toko;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

// Webhook Moota: tanda tangan, kiriman ganda, pencocokan dengan kode unik, mutasi tanpa pesanan, dan pembayaran yang tak bisa dilunasi.
class MootaTest extends TestCase
{
    use RefreshDatabase;

    protected int $v;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-27 03:00:00');
        config(['services.moota.secret' => 'rahasia']);
        $tpl = DB::table('voucher_templates')->insertGetId(['name' => 'Free Balinese', 'type' => 'free_treatment', 'sell_price' => 200000, 'validity_mode' => 'days', 'validity_days' => 90, 'all_branches' => 1, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $this->v = $this->jualOnline($tpl, 1);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    protected function kirim(array $mutasi, ?string $tanda = null)
    {
        $badan = json_encode($mutasi);

        return $this->call('POST', '/moota/webhook', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_SIGNATURE' => $tanda ?? hash_hmac('sha256', $badan, 'rahasia')], $badan);
    }

    protected function mutasi(int $jumlah, string $id = 'M1', array $o = []): array
    {
        return array_merge(['mutation_id' => $id, 'bank_id' => 'BCA1', 'amount' => $jumlah, 'type' => 'CR', 'date' => '2026-11-27 10:05:00', 'description' => 'TRSF E-BANKING'], $o);
    }

    protected function pesan(): object
    {
        return Toko::pesan(['name' => 'Budi', 'phone' => '0812-3456-7890', 'branch_id' => $this->outlet(), 'items' => [['template_id' => $this->v, 'qty' => 1]]]);
    }

    public function test_tanda_tangan_salah_ditolak(): void
    {
        $this->kirim([$this->mutasi(1000)], 'salah')->assertStatus(401);
        $this->assertSame(0, DB::table('moota_mutations')->count());
    }

    public function test_mutasi_cocok_melunasi_pesanan_dan_kiriman_ganda_tidak_mengulang(): void
    {
        $o = $this->pesan();
        $this->kirim([$this->mutasi((int) $o->payable_total)])->assertOk()->assertJson(['baru' => 1, 'cocok' => 1]);
        $this->kirim([$this->mutasi((int) $o->payable_total)])->assertOk()->assertJson(['baru' => 0, 'cocok' => 0]);   // Moota mengirim ulang

        $this->assertSame(1, DB::table('sales')->count());
        $this->assertSame(1, DB::table('moota_mutations')->count());
        $m = DB::table('moota_mutations')->first();
        $this->assertSame('matched', $m->status);
        $this->assertNotNull($m->order_id);
        $this->assertNotNull($m->sale_payment_id);
        $this->assertSame('2026-11-27', $m->business_date);
        $this->assertSame('MT-M1', DB::table('sale_payments')->value('reference'));
        $this->assertSame('completed', DB::table('shop_orders')->value('status'));
    }

    public function test_mutasi_tanpa_pesanan_dan_uang_keluar(): void
    {
        $this->kirim([$this->mutasi(123456, 'M2'), $this->mutasi(50000, 'M3', ['type' => 'DB'])])->assertOk();
        $this->assertSame('unmatched', DB::table('moota_mutations')->where('moota_id', 'M2')->value('status'));
        $this->assertSame('ignored', DB::table('moota_mutations')->where('moota_id', 'M3')->value('status'));
        $this->assertSame(0, DB::table('sales')->count());
    }

    public function test_bayar_terlambat_saat_stok_habis_masuk_review_dan_stok_dilepas_sekali(): void
    {
        $o = $this->pesan();                                   // stok 1 -> 0
        Carbon::setTestNow(now()->addHours(3));
        Toko::kedaluwarsa();                                    // stok kembali 1
        Toko::pesan(['name' => 'Ani', 'phone' => '081200000009', 'branch_id' => $this->outlet(), 'items' => [['template_id' => $this->v, 'qty' => 1]]]);   // pembeli lain mengambil stok
        $this->kirim([$this->mutasi((int) $o->payable_total, 'M9')])->assertOk()->assertJson(['perlu_dicek' => 1]);

        $this->assertSame('review', DB::table('shop_orders')->where('id', $o->id)->value('status'));
        $this->assertSame('review', DB::table('moota_mutations')->value('status'));
        $this->assertSame(0, DB::table('sales')->count());
        $this->assertSame(0, $this->sisaTpl($this->v));   // tetap milik pembeli kedua
    }

    // BCA hanya mengirim tanggal (jam 00:00 WIB): jam faktur tidak boleh 00.00
    public function test_mutasi_bertanggal_saja_memakai_waktu_terima_bukan_tengah_malam(): void
    {
        $o = $this->pesan();
        $this->kirim([$this->mutasi((int) $o->payable_total, 'B1', ['date' => '2026-11-27 00:00:00'])])->assertOk();
        $this->assertSame('2026-11-27 03:00:00', DB::table('sales')->value('sold_at'));            // hari yang sama: waktu terima (10.00 WIB)
        $this->assertSame('2026-11-27', DB::table('moota_mutations')->value('business_date'));     // tanggal settlement tetap tanggal mutasi
    }

    public function test_mutasi_bertanggal_saja_yang_terlambat_jatuh_di_ujung_hari_mutasi(): void
    {
        $o = $this->pesan();
        Carbon::setTestNow('2026-11-28 03:00:00');   // webhook tiba keesokan harinya
        $this->kirim([$this->mutasi((int) $o->payable_total, 'B2', ['date' => '2026-11-27 00:00:00'])])->assertOk();
        $this->assertSame('2026-11-27 16:59:00', DB::table('sales')->value('sold_at'));            // 23.59 WIB tanggal mutasi
    }
}
