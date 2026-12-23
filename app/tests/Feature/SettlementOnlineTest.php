<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\Moota;
use App\Support\Settlement;
use App\Support\Toko;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

// Pesanan Toko Online masuk settlement cabang pemiliknya, disimpan CS cabang itu: kode unik ikut total, rincian per metode, dan pembayaran terlambat tidak mengisi tanggal yang sudah terkunci.
class SettlementOnlineTest extends TestCase
{
    use RefreshDatabase;

    protected int $v;
    protected int $online;
    protected User $admin;
    protected User $cs;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-27 03:00:00');   // 10.00 WIB
        $this->admin = User::factory()->create(['role' => 'admin']);
        $tpl = DB::table('voucher_templates')->insertGetId(['name' => 'Free Balinese', 'type' => 'free_treatment', 'sell_price' => 200000, 'validity_mode' => 'days', 'validity_days' => 90, 'all_branches' => 1, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $this->v = $this->jualOnline($tpl);
        $this->online = $this->outlet();   // cabang pemilik produk, jadi pemilik pesanan dan fakturnya
        $this->cs = User::factory()->create(['role' => 'cs', 'branch_id' => $this->online]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    protected function bayar(string $hp, int $qty = 1): int
    {
        $o = Toko::pesan(['name' => 'Budi', 'phone' => $hp, 'branch_id' => $this->outlet(), 'items' => [['template_id' => $this->v, 'qty' => $qty]]]);
        Toko::lunas($o->id, ['via' => 'moota', 'reference' => 'MT-'.$o->id]);

        return (int) $o->payable_total;
    }

    public function test_rekap_online_memuat_kode_unik_dan_rincian_transaksi(): void
    {
        $a = $this->bayar('081200000001');
        $b = $this->bayar('081200000002', 2);
        $r = Settlement::rekap($this->online, '2026-11-27');

        $this->assertSame(2, $r['ringkasan']['faktur']);
        $this->assertSame($a + $b, $r['ringkasan']['total']);
        $this->assertSame($a + $b - 600000, $r['ringkasan']['kode_unik']);
        $transfer = collect($r['uang'])->firstWhere('name', 'Transfer (Moota)');
        $this->assertSame($a + $b, $transfer['total']);
        $this->assertCount(2, $r['rincian']->{$transfer['id']});
        $this->assertSame('MT-'.DB::table('shop_orders')->min('id'), $r['rincian']->{$transfer['id']}[0]['ref']);
        $this->assertSame('10.00', $r['rincian']->{$transfer['id']}[0]['jam']);
    }

    public function test_cs_menyimpan_settlement_cabang_lalu_pembayaran_terlambat_tidak_masuk_tanggal_terkunci(): void
    {
        $total = $this->bayar('081200000001');
        $m = (int) DB::table('payment_methods')->where('name', 'Transfer (Moota)')->value('id');
        // di cabang outlet, metode lain (Tunai, QRIS, ...) juga ikut diisi; yang kosong cukup 0
        $lines = collect(Settlement::rekap($this->online, '2026-11-27')['uang'])->mapWithKeys(fn ($u) => [$u['id'] => ['actual' => 0]])->all();
        $lines[$m] = ['actual' => $total - 1000, 'note' => 'ada biaya admin bank'];
        $this->actingAs($this->cs)->post('/analitik/settlement', ['tgl' => '2026-11-27', 'lines' => $lines])->assertSessionHasNoErrors();
        $this->assertSame(1, DB::table('settlements')->where('branch_id', $this->online)->count());
        $this->assertSame(0, DB::table('sale_payments')->whereNull('settlement_id')->count());

        // pesanan dibuat sebelum settlement (WIB 27 Nov), tapi lunas sesudahnya: faktur dicatat pada waktu pelunasan, bukan tanggal terkunci
        $o = Toko::pesan(['name' => 'Ani', 'phone' => '081200000009', 'branch_id' => $this->outlet(), 'items' => [['template_id' => $this->v, 'qty' => 1]]]);
        Carbon::setTestNow('2026-11-28 02:00:00');   // 09.00 WIB esok harinya
        Moota::terima(['mutation_id' => 'LATE', 'bank_id' => 'BCA1', 'amount' => $o->payable_total, 'type' => 'CR', 'date' => '2026-11-27 23:30:00']);
        $this->assertSame('2026-11-28', Carbon::parse(DB::table('sales')->orderByDesc('id')->value('sold_at'), 'UTC')->setTimezone('Asia/Jakarta')->toDateString());
        $belum = Settlement::belum($this->online);
        $this->assertSame(['2026-11-28'], array_column($belum, 'tgl'));
    }

    public function test_admin_hanya_memantau_cs_cabang_lain_tidak_melihat_dan_cabang_online_tidak_ada_di_pemilih(): void
    {
        $total = $this->bayar('081200000001');
        $m = (int) DB::table('payment_methods')->where('name', 'Transfer (Moota)')->value('id');
        $o = DB::table('shop_orders')->first();
        DB::table('moota_mutations')->insert(['bank_id' => 'BCA1', 'moota_id' => 'X1', 'amount' => $total, 'mutated_at' => now(), 'business_date' => '2026-11-27', 'raw_payload' => '{}', 'status' => 'matched', 'order_id' => $o->id, 'created_at' => now(), 'updated_at' => now()]);

        // Admin memantau (tidak bisa menyimpan), dan cabang Online (teknis) tidak muncul di pemilih
        $this->actingAs($this->admin)->get("/analitik/settlement?cabang={$this->online}")->assertInertia(fn (Assert $p) => $p->where('bisaSimpan', false)->where('moota', $total)->has('branches', 1));
        $this->post('/analitik/settlement', ['tgl' => '2026-11-27', 'lines' => [$m => ['actual' => $total]]])->assertForbidden();

        // CS cabang yang sama menyimpan; CS cabang lain terkunci ke cabangnya dan tidak melihat uang masuk cabang ini
        $this->actingAs($this->cs)->get('/analitik/settlement')->assertInertia(fn (Assert $p) => $p->where('bisaSimpan', true)->where('cabang', $this->online));
        $lain = $this->outlet('KE2');
        $csLain = User::factory()->create(['role' => 'cs', 'branch_id' => $lain]);
        $this->actingAs($csLain)->get("/analitik/settlement?cabang={$this->online}")->assertInertia(fn (Assert $p) => $p->where('cabang', $lain)->where('moota', null)->where('belum', []));
    }
}
