<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\Toko;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

// Toko Online: pesan, lunas (idempoten), stok/kupon, kedaluwarsa, Lunas manual, aktivasi Magic Card, dan kunci unik di database.
class TokoTest extends TestCase
{
    use RefreshDatabase;

    protected int $v60;     // varian voucher Rp200.000, stok 5
    protected int $vMember; // varian Magic Card Rp100.000
    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-27 03:00:00');   // 10.00 WIB
        $this->admin = User::factory()->create(['role' => 'admin', 'is_active' => 1]);
        $tpl = DB::table('voucher_templates')->insertGetId(['name' => 'Free Balinese', 'type' => 'free_treatment', 'sell_price' => 200000, 'validity_mode' => 'days', 'validity_days' => 90, 'all_branches' => 1, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $this->v60 = $this->jualOnline($tpl, 5);
        $m = DB::table('shop_products')->insertGetId(['branch_id' => $this->outlet(), 'name' => 'Magic Card', 'created_at' => now(), 'updated_at' => now()]);
        $this->vMember = DB::table('shop_variants')->insertGetId(['product_id' => $m, 'kind' => 'membership', 'price' => 100000, 'created_at' => now(), 'updated_at' => now()]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    protected function pesan(array $o = []): object
    {
        return Toko::pesan(array_merge(['name' => 'Budi', 'phone' => '0812-3456-7890', 'branch_id' => $this->outlet(), 'items' => [['template_id' => $this->v60, 'qty' => 1]]], $o));
    }

    // Tombol di kartu katalog memasukkan id varian (v..) ke keranjang; id produk akan dibaca checkout sebagai barang lain
    public function test_magic_card_dari_kartu_katalog_sampai_checkout(): void
    {
        $kode = DB::table('branches')->where('id', $this->outlet())->value('code');
        $this->get("/home?c=$kode")->assertInertia(fn (Assert $p) => $p->where('products.0.name', 'Magic Card')->where('products.0.keranjang', "v{$this->vMember}"));
        $this->get("/home/checkout?c=$kode&i=v{$this->vMember}:1")->assertInertia(fn (Assert $p) => $p->has('items', 1)->where('items.0.name', 'Magic Card')->where('items.0.price', 100000));
    }

    public function test_pesan_menghitung_total_kode_unik_dan_menahan_stok(): void
    {
        $o = $this->pesan(['branch_id' => $this->outlet(), 'items' => [['template_id' => $this->v60, 'qty' => 2]]]);
        $this->assertSame('unpaid', $o->status);
        $this->assertSame('6281234567890', $o->buyer_phone);
        $this->assertSame(400000, (int) $o->subtotal);
        $this->assertGreaterThanOrEqual(1, $o->unique_code);
        $this->assertSame(400000 + $o->unique_code, (int) $o->payable_total);
        $this->assertSame(3, $this->sisaTpl($this->v60));
        $this->assertSame(1, DB::table('shop_order_items')->where('order_id', $o->id)->count());
    }

    public function test_stok_tidak_cukup_ditolak_dan_tidak_ada_pesanan(): void
    {
        $this->expectException(ValidationException::class);
        try {
            $this->pesan(['branch_id' => $this->outlet(), 'items' => [['template_id' => $this->v60, 'qty' => 6]]]);
        } finally {
            $this->assertSame(0, DB::table('shop_orders')->count());
            $this->assertSame(5, $this->sisaTpl($this->v60));
        }
    }

    public function test_dua_pesanan_terbuka_tidak_pernah_punya_total_bayar_sama(): void
    {
        $totals = [];
        foreach (range(1, 30) as $i) {
            $totals[] = (int) $this->pesan(['items' => [['variant_id' => $this->vMember, 'qty' => 1]], 'birth_date' => '1990-01-01', 'phone' => '08123'.str_pad((string) $i, 6, '0', STR_PAD_LEFT)])->payable_total;
        }
        $this->assertCount(30, array_unique($totals));
    }

    public function test_indeks_unik_open_payable_menolak_duplikat(): void
    {
        $o = $this->pesan();
        $this->expectException(QueryException::class);
        DB::insert("INSERT INTO shop_orders (order_no, token, buyer_name, buyer_phone, subtotal, unique_code, payable_total, status, expires_at, created_at, updated_at) VALUES ('X1', 'tokx', 'A', '62811', 1, 1, ?, 'unpaid', NOW(), NOW(), NOW())", [$o->payable_total]);
    }

    public function test_lunas_membuat_faktur_voucher_dan_pembayaran_sekali_saja(): void
    {
        $o = $this->pesan(['branch_id' => $this->outlet(), 'items' => [['template_id' => $this->v60, 'qty' => 2]]]);
        $sale = Toko::lunas($o->id, ['via' => 'moota', 'reference' => 'MT-1']);
        $sale2 = Toko::lunas($o->id, ['via' => 'moota', 'reference' => 'MT-1']);   // webhook ganda
        $this->assertSame($sale, $sale2);

        $s = DB::table('sales')->find($sale);
        $this->assertSame('online', $s->channel);
        $this->assertSame((int) $o->payable_total, (int) $s->grand_total);
        $this->assertSame((int) $o->unique_code, (int) $s->unique_code);
        $this->assertSame(1, DB::table('sales')->count());
        $this->assertSame((int) $o->payable_total, (int) DB::table('sale_payments')->where('sale_id', $sale)->sum('amount'));
        $this->assertSame(2, DB::table('voucher_codes')->where('sale_id', $sale)->count());
        $this->assertSame('completed', DB::table('shop_orders')->where('id', $o->id)->value('status'));
        $this->assertSame(0, (int) DB::table('sale_items')->where('sale_id', $sale)->sum('commission_amount'));
    }

    public function test_gift_voucher_dan_voucher_kasir_saja_tidak_bisa_dipesan_online(): void
    {
        $gift = DB::table('voucher_templates')->insertGetId(['name' => 'Gift Voucher', 'type' => 'gift', 'min_amount' => 100000, 'max_amount' => 100000, 'validity_mode' => 'days', 'validity_days' => 365, 'all_branches' => 1, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $this->jualOnline($gift);
        DB::table('voucher_templates')->where('id', $this->v60)->update(['sell_channel' => 'pos']);
        foreach ([$gift, $this->v60] as $t) {
            try {
                $this->pesan(['branch_id' => $this->outlet(), 'items' => [['template_id' => $t, 'qty' => 1]]]);
                $this->fail('seharusnya ditolak');
            } catch (ValidationException $e) {
                $this->assertStringContainsString('tidak dijual', $e->getMessage());
            }
        }
    }

    // Harga, isi, dan masa berlaku pesanan yang sudah dibuat tidak berubah saat Admin mengubah template
    public function test_perubahan_template_tidak_mengubah_pesanan_yang_sudah_ada(): void
    {
        $o = $this->pesan();
        DB::table('voucher_templates')->where('id', $this->v60)->update(['sell_price' => 999000, 'validity_days' => 5]);
        Toko::lunas($o->id, ['via' => 'moota']);
        $k = DB::table('voucher_codes')->first();
        $this->assertSame([200000, '2027-02-25'], [(int) $k->price, $k->expires_on]);
    }

    public function test_kode_voucher_tidak_bisa_terbit_dobel_untuk_baris_yang_sama(): void
    {
        $o = $this->pesan();
        $sale = Toko::lunas($o->id, ['via' => 'moota']);
        $item = DB::table('shop_order_items')->where('order_id', $o->id)->first();
        $this->expectException(QueryException::class);
        DB::insert("INSERT INTO voucher_codes (template_id, code, name, terms, price, expires_on, status, source, sale_id, shop_order_item_id, unit_no, issued_by, issued_at, created_at, updated_at) VALUES (?, 'KEV-DUPL-DUPL', 'x', '{}', 0, '2027-01-01', 'active', 'sold', ?, ?, 1, ?, NOW(), NOW(), NOW())", [$item->voucher_template_id, $sale, $item->id, Toko::sistem()]);
    }

    public function test_kedaluwarsa_mengembalikan_stok_tepat_sekali(): void
    {
        $o = $this->pesan(['branch_id' => $this->outlet(), 'items' => [['template_id' => $this->v60, 'qty' => 2]]]);
        Carbon::setTestNow(now()->addHours(3));
        $this->assertSame(1, Toko::kedaluwarsa());
        $this->assertSame(0, Toko::kedaluwarsa());   // jalan lagi: tidak ada yang berubah
        $this->assertSame(5, $this->sisaTpl($this->v60));
        $this->assertSame('expired', DB::table('shop_orders')->where('id', $o->id)->value('status'));
    }

    public function test_pembayaran_terlambat_pada_pesanan_expired_tetap_diterima_bila_stok_ada(): void
    {
        $o = $this->pesan();
        Carbon::setTestNow(now()->addHours(3));
        Toko::kedaluwarsa();
        $sale = Toko::lunas($o->id, ['via' => 'moota']);
        $this->assertNotNull($sale);
        $this->assertSame(4, $this->sisaTpl($this->v60));   // stok ditahan lagi
    }

    public function test_pembayaran_terlambat_ditolak_bila_stok_sudah_habis(): void
    {
        $o = $this->pesan();
        Carbon::setTestNow(now()->addHours(3));
        Toko::kedaluwarsa();
        $this->pesan(['phone' => '081200000099', 'items' => [['template_id' => $this->v60, 'qty' => 5]]]);   // pembeli lain mengambil sisa kuota
        $this->expectException(ValidationException::class);
        Toko::lunas($o->id, ['via' => 'moota']);
    }

    public function test_kupon_persen_dibagi_ke_baris_dan_kuota_dijaga(): void
    {
        DB::table('shop_coupons')->insert(['code' => 'HEMAT10', 'type' => 'percent', 'value' => 10, 'max_uses' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $o = $this->pesan(['coupon' => 'hemat10']);
        $this->assertSame(20000, (int) $o->discount_total);
        $this->assertSame(1, (int) DB::table('shop_coupons')->where('code', 'HEMAT10')->value('used_count'));
        try {
            $this->pesan(['coupon' => 'HEMAT10', 'phone' => '081200000002']);
            $this->fail('kuota habis harusnya ditolak');
        } catch (ValidationException) {
            $this->assertSame(1, DB::table('shop_orders')->count());   // pesanan kedua dibatalkan seluruhnya
            $this->assertSame(4, $this->sisaTpl($this->v60));
        }
        Toko::batal($o->id, $this->admin->id);
        $this->assertSame(0, (int) DB::table('shop_coupons')->where('code', 'HEMAT10')->value('used_count'));
        $this->assertSame(5, $this->sisaTpl($this->v60));
    }

    public function test_lunas_manual_wajib_catatan_dan_tercatat_di_audit(): void
    {
        $o = $this->pesan();
        try {
            Toko::lunas($o->id, ['via' => 'manual', 'user_id' => $this->admin->id, 'note' => '']);
            $this->fail('catatan wajib');
        } catch (ValidationException) {
        }
        Toko::lunas($o->id, ['via' => 'manual', 'user_id' => $this->admin->id, 'note' => 'mutasi BCA 27 Nov 10.05']);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'toko.lunas_manual')->count());
        $this->assertSame('manual', DB::table('shop_orders')->where('id', $o->id)->value('paid_via'));
    }

    public function test_magic_card_menunggu_aktivasi_lalu_member_terbit_sekali(): void
    {
        $o = $this->pesan(['items' => [['variant_id' => $this->vMember, 'qty' => 1]], 'birth_date' => '1990-05-05']);
        Toko::lunas($o->id, ['via' => 'moota']);
        $this->assertSame('paid', DB::table('shop_orders')->where('id', $o->id)->value('status'));

        [$mid, $cid] = Toko::aktifkan($o->id, $this->admin->id, ['new_phone' => '081299990000']);
        $this->assertStringStartsWith('MC-KE1', $mid);   // kode cabang pemilik pesanan
        $this->assertSame('completed', DB::table('shop_orders')->where('id', $o->id)->value('status'));
        $this->assertSame($cid, (int) DB::table('sales')->where('id', $o->sale_id ?? DB::table('shop_orders')->where('id', $o->id)->value('sale_id'))->value('customer_id'));

        $this->expectException(ValidationException::class);   // aktivasi kedua ditolak
        Toko::aktifkan($o->id, $this->admin->id, ['new_phone' => '081299990001']);
    }

    public function test_aktivasi_customer_baru_dengan_nomor_yang_sudah_dipakai_ditolak(): void
    {
        DB::table('customers')->insert(['name' => 'Lama', 'phone' => '6281299990000', 'created_at' => now(), 'updated_at' => now()]);
        $o = $this->pesan(['items' => [['variant_id' => $this->vMember, 'qty' => 1]], 'birth_date' => '1990-05-05']);
        Toko::lunas($o->id, ['via' => 'moota']);
        $this->expectException(ValidationException::class);
        Toko::aktifkan($o->id, $this->admin->id, ['new_phone' => '081299990000']);
    }

    public function test_voucher_kedaluwarsa_tidak_dijual(): void
    {
        DB::table('voucher_templates')->update(['validity_mode' => 'date', 'valid_until' => '2026-11-01', 'validity_days' => null]);
        $this->expectException(ValidationException::class);
        $this->pesan();
    }

    public function test_void_faktur_online_membatalkan_kode_menandai_refunded_(): void
    {
        $o = $this->pesan();
        $sale = Toko::lunas($o->id, ['via' => 'moota']);
        \App\Support\Penjualan::batalkan($sale, $this->admin->id);

        $this->assertSame('refunded', DB::table('shop_orders')->where('id', $o->id)->value('status'));
        $this->assertSame(['cancelled'], DB::table('voucher_codes')->where('sale_id', $sale)->pluck('status')->unique()->all());
        $this->assertSame('void', DB::table('sales')->where('id', $sale)->value('status'));
    }
}
