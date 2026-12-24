<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\Setting;
use App\Support\Settlement;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

// Satu alur dari ujung ke ujung lewat HTTP: KOL -> pembeli memakai kodenya -> lunas -> Magic Card -> voucher dipakai di kasir -> poin,
// ulang tahun, komisi, pencairan, void, settlement. Aturan rinci tiap bagian diuji di tesnya masing-masing.
class AlurLengkapTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function masuk(string $email): void
    {
        $this->post('/home/member/keluar');
        $this->post('/home/member/masuk', ['login' => $email, 'password' => 'rahasia123'])->assertRedirect('/home/member')->assertSessionHasNoErrors();
    }

    private function judul(User $u, array $k): array
    {
        return array_column($this->actingAs($u)->getJson('/toko/notif?'.http_build_query($k))->assertOk()->json('kejadian'), 'judul');
    }

    public function test_dari_daftar_member_sampai_settlement(): void
    {
        Storage::fake('local');
        Carbon::setTestNow('2026-12-24 03:00:00');   // 10.00 WIB
        $ab = $this->outlet();
        $w = ['created_at' => now(), 'updated_at' => now()];
        $aya = DB::table('therapists')->insertGetId(['branch_id' => $ab, 'name' => 'Aya', 'is_active' => 1, ...$w]);
        foreach (range(1, 7) as $h) {
            DB::table('therapist_schedules')->insert(['therapist_id' => $aya, 'weekday' => $h, 'start_time' => '00:00', 'end_time' => '23:59']);
        }
        $svc = DB::table('services')->insertGetId(['branch_id' => $ab, 'category_id' => DB::table('service_categories')->insertGetId(['name' => 'Massage', ...$w]), 'name' => 'Balinese Massage', ...$w]);
        $var = DB::table('service_variants')->insertGetId(['service_id' => $svc, 'name' => 'Balinese 60', 'duration_min' => 60, 'base_price' => 200000, ...$w]);
        $tpl = $this->jualOnline(DB::table('voucher_templates')->insertGetId(['name' => 'Balinese Massage 60"', 'type' => 'free_treatment', 'sell_price' => 200000, 'validity_mode' => 'days', 'validity_days' => 90, 'all_branches' => 1, 'is_active' => 1, 'affiliate_enabled' => 1, ...$w]), 10);
        DB::table('voucher_template_services')->insert(['template_id' => $tpl, 'service_id' => $svc]);
        $mc = DB::table('shop_variants')->insertGetId(['product_id' => DB::table('shop_products')->insertGetId(['branch_id' => $ab, 'name' => 'Magic Card', ...$w]), 'kind' => 'membership', 'price' => 100000, ...$w]);
        Setting::put('membership', [...Setting::get('membership'), 'birthday_variants' => [$ab => $var]]);
        $admin = User::factory()->create(['role' => 'admin']);
        $cs = User::factory()->create(['role' => 'cs', 'branch_id' => $ab]);
        $metode = fn (string $t) => (int) DB::table('payment_methods')->where('type', $t)->value('id');
        $awal = ['o' => 0, 's' => 0, 'm' => 0, 'b' => DB::selectOne('SELECT UNIX_TIMESTAMP() - 60 AS b')->b];

        // 1. Admin mengatur KOL; Sari daftar akun, mengajukan diri, lalu disetujui
        $this->actingAs($admin)->post('/toko/circle/pengaturan', ['commission_type' => 'percent', 'commission_value' => 50, 'discount_type' => 'percent', 'discount_value' => 10, 'hold_days' => 3, 'min_payout' => 50000, 'ref_days' => 30])->assertSessionHasNoErrors();
        $this->post('/home/member/daftar', ['name' => 'Sari', 'email' => 'sari@mail.com', 'phone' => '081200000001', 'birth_date' => '1995-03-10', 'password' => 'rahasia123'])->assertRedirect('/home/member');
        $this->post('/home/member/circle/ajukan', ['instagram' => 'sari.kol', 'tiktok' => 'sari.kol', 'threads' => 'sari.kol'])->assertSessionHasNoErrors();
        $kol = (int) DB::table('affiliates')->value('id');
        $this->post("/toko/circle/$kol/setujui")->assertSessionHasNoErrors();
        $kode = DB::table('affiliates')->value('code');

        // 2. Budi daftar, membeli 2 voucher + Magic Card memakai kode Sari, lalu mengirim bukti transfer
        $this->post('/home/member/keluar');
        $this->post('/home/member/daftar', ['name' => 'Budi', 'email' => 'budi@mail.com', 'phone' => '081299990000', 'birth_date' => '1995-12-20', 'password' => 'rahasia123'])->assertRedirect('/home/member');
        $budi = (int) DB::table('customers')->where('phone', '6281299990000')->value('id');
        $this->get('/home/member')->assertInertia(fn (Assert $p) => $p->where('c.memberId', null)->has('ultah.treatment', 1)->has('voucher', 0));
        $this->get("/home/checkout?c=KE1&i=t$tpl:2,v$mc:1&beli=1")->assertOk()->assertInertia(fn (Assert $p) => $p->has('items', 2));
        $this->post('/home/pesan', ['name' => 'Budi', 'phone' => '081299990000', 'birth_date' => '1995-12-20', 'branch_id' => $ab, 'coupon' => $kode, 'items' => [['template_id' => $tpl, 'qty' => 2], ['variant_id' => $mc, 'qty' => 1]]])->assertSessionHasNoErrors();
        $o = DB::table('shop_orders')->first();
        $this->assertSame([500000, 40000, 460000 + $o->unique_code], [(int) $o->subtotal, (int) $o->discount_total, (int) $o->payable_total]);
        $rp = 'Rp'.number_format($o->payable_total, 0, ',', '.');
        $this->post("/home/pesanan/{$o->token}/bukti", ['bukti' => UploadedFile::fake()->create('bukti.jpg', 100, 'image/jpeg')])->assertSessionHasNoErrors();
        $this->get("/home/pesanan/{$o->token}")->assertInertia(fn (Assert $p) => $p->where('o.status', 'unpaid')->has('kode', 0));

        // 3. CS mendapat notifikasi, melunasi, dan mengaktifkan Magic Card
        $this->assertContains("Pesanan baru: $rp", $this->judul($cs, $awal));
        $this->get("/toko/pesanan/{$o->id}")->assertOk();
        $this->get("/toko/pesanan/{$o->id}/bukti")->assertOk();
        $this->post("/toko/pesanan/{$o->id}/lunas", ['note' => 'Mutasi BCA 10.00', 'paid_at' => '2026-12-24T10:00'])->assertSessionHasNoErrors();
        $this->assertContains("Pesanan dibayar: $rp", $this->judul($admin, $awal));
        $this->actingAs($cs)->post("/toko/pesanan/{$o->id}/aktifkan", ['customer_id' => $budi])->assertSessionHasNoErrors();
        $mid = DB::table('customers')->where('id', $budi)->value('member_id');
        $this->assertNotNull($mid);
        $this->assertSame(['completed', 2], [DB::table('shop_orders')->value('status'), DB::table('voucher_codes')->count()]);
        [$v1, $v2] = DB::table('voucher_codes')->orderBy('id')->pluck('code')->all();

        // 4. Budi langsung melihat kode voucher, Member ID, dan benefit ulang tahun; faktur PDF bisa diunduh
        $this->get("/home/pesanan/{$o->token}")->assertInertia(fn (Assert $p) => $p->where('o.status', 'completed')->has('kode', 2)->where('memberId', $mid));
        $this->get("/home/pesanan/{$o->token}/faktur")->assertOk();
        $this->get('/home/member')->assertInertia(fn (Assert $p) => $p->where('c.memberId', $mid)->has('voucher', 2)->where('voucher.0.state', 'aktif')->where('ultah.berlaku', true)->where('ultah.diklaim', false));

        // 5. CS memindai voucher, melihatnya di panel customer, lalu memakainya di kasir; tidak bisa dipakai dua kali
        $this->get("/voucher/cek?kode=$v1")->assertInertia(fn (Assert $p) => $p->where('galat', null)->where('detail.code', $v1)->where('detail.pembeli.name', 'Budi'));
        $this->getJson("/kasir/customer/$budi")->assertOk()->assertJsonCount(2, 'vouchers')->assertJsonPath('memberId', $mid)->assertJsonPath('birthday.claimed', false);
        $layanan = ['type' => 'service', 'variant_id' => $var, 'therapist_id' => $aya, 'qty' => 1];
        $pakai = ['customer_id' => $budi, 'items' => [$layanan], 'payments' => [['method_id' => $metode('voucher'), 'code' => $v1]]];
        $this->post('/kasir/bayar', $pakai)->assertRedirect()->assertSessionHasNoErrors();
        $sale = (int) DB::table('sales')->max('id');
        $this->assertSame('used', DB::table('voucher_codes')->where('code', $v1)->value('status'));
        Carbon::setTestNow('2026-12-24 05:00:00');
        $this->post('/kasir/bayar', $pakai)->assertSessionHasErrors();
        $this->get('/home/member/voucher')->assertInertia(fn (Assert $p) => $p->has('voucher', 2)->where('voucher.0.state', 'aktif')->where('voucher.1.state', 'dipakai'));

        // 6. Treatment ulang tahun gratis, lalu transaksi tunai menambah poin; keduanya terlihat di Member App
        $this->post('/kasir/bayar', ['customer_id' => $budi, 'items' => [[...$layanan, 'discount' => ['kind' => 'birthday']]]])->assertSessionHasNoErrors();
        $this->get('/home/member')->assertInertia(fn (Assert $p) => $p->where('ultah.diklaim', true));
        Carbon::setTestNow('2026-12-24 07:00:00');
        $this->post('/kasir/bayar', ['customer_id' => $budi, 'items' => [$layanan], 'payments' => [['method_id' => $metode('cash'), 'amount' => 200000, 'tendered' => 200000]]])->assertSessionHasNoErrors();
        $poin = (int) DB::table('point_ledger')->where('customer_id', $budi)->sum('points');
        $this->assertGreaterThan(0, $poin);
        $this->get('/home/member/poin')->assertInertia(fn (Assert $p) => $p->where('poin.saldo', $poin));

        // 7. Faktur pemakaian voucher di-void: voucher kembali aktif dan bisa dipakai lagi
        $this->post("/customer/faktur/$sale/ajukan", ['type' => 'void', 'reason' => 'Salah input customer'])->assertSessionHasNoErrors();
        $this->actingAs($admin)->post('/void/'.DB::table('sale_requests')->max('id').'/putuskan', ['keputusan' => 'setuju'])->assertSessionHasNoErrors();
        $this->assertSame(['active', 'active'], DB::table('voucher_codes')->whereIn('code', [$v1, $v2])->pluck('status')->all());

        // 8. Setelah masa tahan, Sari mencairkan komisi (50% dari 360.000) dan Admin menyelesaikannya
        Carbon::setTestNow('2026-12-28 03:00:00');
        $this->masuk('sari@mail.com');
        $this->get('/home/member/circle')->assertOk();
        $this->get('/home/member/circle/pencairan')->assertInertia(fn (Assert $p) => $p->where('saldo.tersedia', 180000));
        $this->post('/home/member/circle/pencairan', ['bank_name' => 'BCA', 'account_number' => '1234567890', 'account_name' => 'Sari'])->assertSessionHasNoErrors();
        $cair = (int) DB::table('affiliate_payouts')->value('id');
        foreach (['setujui', 'selesai'] as $aksi) {
            $this->post("/toko/pencairan/$cair/$aksi", ['catatan' => 'BCA 28 Des'])->assertSessionHasNoErrors();
        }
        $this->get('/home/member/circle/pencairan')->assertInertia(fn (Assert $p) => $p->where('saldo.tersedia', 0)->where('riwayat.0.status', 'selesai'));

        // 9. Settlement hari itu: tunai kasir dan transfer pesanan online sama-sama terhitung
        $uang = collect(Settlement::rekap($ab, '2026-12-24')['uang']);
        $this->assertSame([200000, (int) $o->payable_total], [$uang->where('type', 'cash')->sum('total'), $uang->where('type', 'transfer')->sum('total')]);
        $lines = $uang->mapWithKeys(fn ($m) => [$m['id'] => ['actual' => $m['total'], 'note' => null]])->all();
        $this->actingAs($cs)->post('/analitik/settlement', ['tgl' => '2026-12-24', 'lines' => $lines])->assertSessionHasNoErrors();
        $this->assertSame(1, DB::table('settlements')->count());
    }
}
