<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\Stok;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ProdukTest extends TestCase
{
    use RefreshDatabase;

    private int $a;
    private int $b;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['a' => 'AAA', 'b' => 'BBB'] as $k => $code) {
            $this->$k = DB::table('branches')->insertGetId(['code' => $code, 'name' => "Kimaya Experience $code", 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    private function as(string $role, ?int $branch = null): User
    {
        $u = User::factory()->create(['role' => $role, 'branch_id' => $branch]);
        $this->actingAs($u);

        return $u;
    }

    private function produk(array $o = []): int
    {
        $d = array_merge(['sku' => 'SKU-1', 'name' => 'Produk Satu', 'unit' => 'botol', 'is_sellable' => true, 'price' => 100000, 'cost' => 40000, 'min_stock' => 5, 'is_active' => true], $o);
        $this->post('/produk', $d)->assertSessionHasNoErrors();

        return (int) DB::table('products')->where('sku', $d['sku'])->value('id');
    }

    public function test_admin_membuat_produk_jual_dan_bahan_bahan_tanpa_harga_jual(): void
    {
        $this->as('admin');
        $jual = $this->produk();
        $bahan = $this->produk(['sku' => 'BHN-1', 'name' => 'Minyak', 'unit' => 'ml', 'is_sellable' => false, 'price' => 999, 'cost' => 180, 'min_stock' => '']);
        $this->assertSame(100000, (int) DB::table('products')->find($jual)->price);
        $b = DB::table('products')->find($bahan);
        $this->assertSame([null, null, 0], [$b->price, $b->min_stock, (int) $b->is_sellable]); // harga jual dibuang, minimum kosong = tidak dipantau
    }

    public function test_validasi_produk_sku_unik_harga_jual_wajib_satuan_dan_angka(): void
    {
        $this->as('admin');
        $this->produk();
        $base = ['sku' => 'X', 'name' => 'X', 'unit' => 'botol', 'is_sellable' => true, 'price' => 1, 'cost' => 1];
        $this->post('/produk', array_merge($base, ['sku' => 'sku-1']))->assertSessionHasErrors('sku');
        $this->post('/produk', array_merge($base, ['price' => '']))->assertSessionHasErrors('price');
        $this->post('/produk', array_merge($base, ['unit' => 'galon']))->assertSessionHasErrors('unit');
        $this->post('/produk', array_merge($base, ['cost' => -1]))->assertSessionHasErrors('cost');
        $this->post('/produk', array_merge($base, ['is_sellable' => false, 'price' => '']))->assertSessionHasNoErrors(); // bahan boleh tanpa harga jual
        $this->assertSame(2, DB::table('products')->count());
    }

    public function test_stok_ubah_mencatat_saldo_boleh_minus_dan_berurutan(): void
    {
        $this->as('admin');
        $p = $this->produk();
        $this->assertSame(-3, Stok::ubah($p, $this->a, 'sale', -3, null));
        $this->assertSame(7, Stok::ubah($p, $this->a, 'restock', 10, null));
        $this->assertSame(5, Stok::ubah($p, $this->b, 'restock', 5, null)); // cabang lain terpisah
        $this->assertSame([-3, 7], DB::table('stock_movements')->where('branch_id', $this->a)->orderBy('id')->pluck('balance')->map(fn ($x) => (int) $x)->all());
        $this->assertSame(7, (int) DB::table('product_stocks')->where(['product_id' => $p, 'branch_id' => $this->a])->value('qty'));
    }

    public function test_restock_admin_menambah_stok_mencatat_pergerakan_dan_tanggal(): void
    {
        $u = $this->as('admin');
        $p1 = $this->produk();
        $p2 = $this->produk(['sku' => 'S2', 'name' => 'Dua']);
        Stok::ubah($p1, $this->a, 'sale', -200, null); // minus tertutup oleh restock

        $this->post('/produk/restock', ['branch_id' => $this->a, 'tanggal' => '2026-11-20', 'note' => 'PO-1', 'items' => [['product_id' => $p1, 'qty' => 250], ['product_id' => $p2, 'qty' => 4]]])->assertSessionHasNoErrors()->assertRedirect("/produk?cabang={$this->a}");

        $this->assertSame(50, (int) DB::table('product_stocks')->where(['product_id' => $p1, 'branch_id' => $this->a])->value('qty'));
        $m = DB::table('stock_movements')->where(['product_id' => $p2, 'type' => 'restock'])->first();
        $this->assertSame([4, 4, $u->id, 'PO-1'], [(int) $m->qty, (int) $m->balance, (int) $m->user_id, $m->note]);
        $this->assertContains(substr($m->created_at, 0, 10), ['2026-11-19', '2026-11-20']); // tanggal pilihan; konversi WIB ke UTC bisa bergeser 1 hari
    }

    public function test_restock_validasi_kosong_ganda_qty_produk_nonaktif_dan_tanggal_depan(): void
    {
        $this->as('admin');
        $p = $this->produk();
        $off = $this->produk(['sku' => 'OFF', 'name' => 'Mati', 'is_active' => false]);
        $ok = ['branch_id' => $this->a, 'tanggal' => '2026-11-20', 'items' => [['product_id' => $p, 'qty' => 1]]];
        $this->post('/produk/restock', array_merge($ok, ['items' => []]))->assertSessionHasErrors('items');
        $this->post('/produk/restock', array_merge($ok, ['items' => [['product_id' => $p, 'qty' => 1], ['product_id' => $p, 'qty' => 2]]]))->assertSessionHasErrors('items.0.product_id');
        $this->post('/produk/restock', array_merge($ok, ['items' => [['product_id' => $p, 'qty' => 0]]]))->assertSessionHasErrors('items.0.qty');
        $this->post('/produk/restock', array_merge($ok, ['items' => [['product_id' => $off, 'qty' => 1]]]))->assertSessionHasErrors('items.0.product_id');
        $this->post('/produk/restock', array_merge($ok, ['tanggal' => '2999-01-01']))->assertSessionHasErrors('tanggal');
        $this->post('/produk/restock', array_merge($ok, ['branch_id' => 9999]))->assertSessionHasErrors('branch_id');
        $this->assertSame(0, DB::table('stock_movements')->count()); // semua ditolak: stok tidak tersentuh
    }

    // CS hanya melihat produk dan stok cabangnya; restock admin saja (keputusan user 15 Des)
    public function test_cs_tidak_bisa_restock_dan_hanya_melihat_cabangnya(): void
    {
        $this->as('admin');
        $p = $this->produk();
        Stok::ubah($p, $this->a, 'restock', 3, null);
        Stok::ubah($p, $this->b, 'restock', 9, null);
        $this->as('cs', $this->a);

        $this->post('/produk/restock', ['branch_id' => $this->a, 'tanggal' => '2026-11-20', 'items' => [['product_id' => $p, 'qty' => 5]]])->assertForbidden();
        $this->assertSame(3, (int) DB::table('product_stocks')->where(['product_id' => $p, 'branch_id' => $this->a])->value('qty'));
        $this->assertSame(9, (int) DB::table('product_stocks')->where(['product_id' => $p, 'branch_id' => $this->b])->value('qty'));

        $this->get("/produk?cabang={$this->b}")->assertInertia(fn ($pg) => $pg->where('cabang', $this->a)->has('branches', 1)->where('products.rows.0.qty', 3)); // dikunci ke cabang sendiri
        $this->get("/produk/$p?cabang={$this->b}")->assertInertia(fn ($pg) => $pg->where('stock.total', 1)->where('total_stok', 3)->where('movements.total', 1));
    }

    public function test_status_stok_minus_habis_menipis_aman_dan_minimum_kosong_tidak_pernah_menipis(): void
    {
        $this->as('admin');
        $cases = [['MINUS', -2, 5, 'minus'], ['HABIS', 0, 5, 'habis'], ['TIPIS', 5, 5, 'menipis'], ['AMAN', 6, 5, 'aman'], ['NOMIN', 1, '', 'aman'], ['NOMIN0', 0, '', 'habis']];
        foreach ($cases as [$sku, $qty, $min, $status]) {
            $id = $this->produk(['sku' => $sku, 'name' => $sku, 'min_stock' => $min]);
            $qty && Stok::ubah($id, $this->a, 'adjust', $qty, null);
        }
        $res = [];
        $this->get("/produk?cabang={$this->a}")->assertInertia(function ($pg) use (&$res) { $res = $pg->toArray()['props']['products']['rows']; });
        foreach ($cases as [$sku, , , $status]) {
            $this->assertSame($status, collect($res)->firstWhere('sku', $sku)['status'], $sku);
        }
        $this->get("/produk?cabang={$this->a}&status=menipis")->assertInertia(fn ($p) => $p->where('products.total', 1)->where('products.rows.0.sku', 'TIPIS'));
        $this->get("/produk?cabang={$this->a}")->assertInertia(fn ($p) => $p->where('stats.total', 6)->where('stats.menipis', 1)->where('stats.habis', 3)->where('stats.nilai', (5 + 6 + 1) * 40000));
    }

    public function test_filter_jenis_cari_dan_urutan_paling_kritis_dulu(): void
    {
        $this->as('admin');
        $aman = $this->produk(['sku' => 'A', 'name' => 'Aman', 'min_stock' => 1]);
        Stok::ubah($aman, $this->a, 'adjust', 50, null);
        $this->produk(['sku' => 'KE-HBS-1', 'name' => 'Habis']);
        $this->produk(['sku' => 'B', 'name' => 'Bahan Cair', 'unit' => 'ml', 'is_sellable' => false]);
        $this->get("/produk?cabang={$this->a}")->assertInertia(fn ($p) => $p->where('products.rows.2.sku', 'A')); // yang aman paling bawah
        $this->get("/produk?cabang={$this->a}&jenis=bahan")->assertInertia(fn ($p) => $p->where('products.total', 1)->where('products.rows.0.sku', 'B'));
        $this->get("/produk?cabang={$this->a}&q=hbs")->assertInertia(fn ($p) => $p->where('products.total', 1)); // cari lewat SKU
    }

    public function test_hapus_produk_bersih_ditolak_bila_punya_riwayat_stok(): void
    {
        $this->as('admin');
        $bersih = $this->produk(['sku' => 'C1', 'name' => 'Bersih']);
        $this->delete("/produk/$bersih")->assertSessionHasNoErrors();
        $this->assertNull(DB::table('products')->find($bersih));

        $pakai = $this->produk(['sku' => 'C2', 'name' => 'Terpakai']);
        Stok::ubah($pakai, $this->a, 'restock', 1, null);
        $this->delete("/produk/$pakai")->assertSessionHasErrors('hapus');
        $this->assertNotNull(DB::table('products')->find($pakai));
    }

    public function test_detail_pergerakan_per_cabang_urut_terbaru_dan_oleh_sistem(): void
    {
        $u = $this->as('admin');
        $p = $this->produk();
        Stok::ubah($p, $this->a, 'restock', 10, $u->id);
        Stok::ubah($p, $this->a, 'usage', -2, null);
        Stok::ubah($p, $this->b, 'restock', 1, $u->id);
        $this->get("/produk/$p?cabang={$this->a}")->assertInertia(fn ($pg) => $pg->where('movements.total', 2)->where('movements.rows.0.type', 'usage')->where('movements.rows.0.by_name', 'Sistem')->where('movements.rows.0.balance', 8)->where('total_stok', 9)->where('status', 'aman'));
        $this->get('/produk/9999')->assertNotFound();
    }

    public function test_hak_akses_owner_tanpa_produk_cs_tanpa_kelola_produk(): void
    {
        $this->as('admin');
        $p = $this->produk();
        $item = ['branch_id' => $this->a, 'tanggal' => '2026-11-20', 'items' => [['product_id' => $p, 'qty' => 1]]];

        $this->as('owner');
        $this->get('/produk')->assertForbidden();
        $this->get("/produk/$p")->assertForbidden();
        $this->get('/produk/restock')->assertForbidden();
        $this->post('/produk/restock', $item)->assertForbidden();
        $this->post('/produk', ['sku' => 'Z'])->assertForbidden();

        $this->as('cs', $this->a);
        $this->get('/produk/restock')->assertForbidden();
        $this->post('/produk/restock', $item)->assertForbidden();
        $this->post('/produk', ['sku' => 'Z'])->assertForbidden();
        $this->put("/produk/$p", ['sku' => 'Z'])->assertForbidden();
        $this->delete("/produk/$p")->assertForbidden();
        $this->assertSame(0, DB::table('stock_movements')->count());
    }
}
