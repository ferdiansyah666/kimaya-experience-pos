<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\Stok;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ResepOpnameTest extends TestCase
{
    use RefreshDatabase;

    private int $a;
    private int $b;
    private int $svc;
    private int $var;
    private int $minyak;
    private int $handuk;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['a' => 'AAA', 'b' => 'BBB'] as $k => $code) {
            $this->$k = DB::table('branches')->insertGetId(['code' => $code, 'name' => "Kimaya Experience $code", 'created_at' => now(), 'updated_at' => now()]);
        }
        $cat = DB::table('service_categories')->insertGetId(['name' => 'Body', 'sort_order' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $this->svc = DB::table('services')->insertGetId(['branch_id' => $this->a, 'category_id' => $cat, 'name' => 'Body Scrub', 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $this->var = DB::table('service_variants')->insertGetId(['service_id' => $this->svc, 'name' => 'Body Scrub 60', 'duration_min' => 60, 'base_price' => 300000, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $this->minyak = $this->produk('MINYAK', 'Minyak Pijat', 'ml');
        $this->handuk = $this->produk('HANDUK', 'Handuk Sekali Pakai', 'pcs');
    }

    private function produk(string $sku, string $name, string $unit, int $aktif = 1): int
    {
        return DB::table('products')->insertGetId(['sku' => $sku, 'name' => $name, 'unit' => $unit, 'is_sellable' => 0, 'cost' => 100, 'is_active' => $aktif, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function as(string $role, ?int $branch = null): User
    {
        $u = User::factory()->create(['role' => $role, 'branch_id' => $branch]);
        $this->actingAs($u);

        return $u;
    }

    private function bahan(int $product, int $qty = 30)
    {
        return $this->post("/layanan/{$this->svc}/bahan", ['product_id' => $product, 'qty' => $qty]);
    }

    public function test_bahan_layanan_tambah_ubah_hapus_dan_ikut_cabang_layanan(): void
    {
        $this->as('admin');
        $this->bahan($this->minyak)->assertSessionHasNoErrors();
        $this->bahan($this->handuk, 1)->assertSessionHasNoErrors();

        // bahan menempel ke layanan, layanan milik cabang A: di cabang B layanan ini (dan bahannya) tidak tampil
        $this->get("/layanan?id={$this->svc}&cabang={$this->a}")->assertInertia(fn (Assert $p) => $p->where('materials.total', 2));
        $this->get("/layanan?id={$this->svc}&cabang={$this->b}")->assertInertia(fn (Assert $p) => $p->where('service', null)->where('materials.total', 0));

        $id = DB::table('service_materials')->where('product_id', $this->minyak)->value('id');
        $this->put("/bahan/$id", ['product_id' => $this->minyak, 'qty' => 45])->assertSessionHasNoErrors();
        $this->assertSame(45, (int) DB::table('service_materials')->where('id', $id)->value('qty'));

        $this->delete("/bahan/$id");
        $this->assertDatabaseMissing('service_materials', ['id' => $id]);
    }

    public function test_bahan_layanan_validasi_ganda_nonaktif_dan_qty(): void
    {
        $this->as('admin');
        $this->bahan($this->minyak)->assertSessionHasNoErrors();
        $this->bahan($this->minyak)->assertSessionHasErrors('product_id');          // bahan sama di layanan sama
        $this->bahan($this->handuk, 0)->assertSessionHasErrors('qty');
        $mati = $this->produk('MATI', 'Produk Mati', 'pcs', 0);
        $this->bahan($mati)->assertSessionHasErrors('product_id');
        $this->assertSame(1, DB::table('service_materials')->count());
    }

    public function test_tambah_banyak_bahan_sekaligus_ke_satu_kelompok(): void
    {
        $this->as('admin');
        $oil2 = $this->produk('OIL2', 'Oil Lavender', 'ml', 1);
        $kirim = fn (array $items, ?int $grup) => $this->post("/layanan/{$this->svc}/bahan", ['is_choice' => (bool) $grup, 'choice_group' => $grup, 'items' => $items]);

        $kirim([['product_id' => $this->minyak, 'qty' => 10], ['product_id' => $oil2, 'qty' => 10]], 2)->assertSessionHasNoErrors();
        $kirim([['product_id' => $this->handuk, 'qty' => 1]], null)->assertSessionHasNoErrors();
        $this->assertEqualsCanonicalizing([[$this->minyak, 1, 2], [$oil2, 1, 2], [$this->handuk, 0, 1]],
            DB::table('service_materials')->get()->map(fn ($m) => [(int) $m->product_id, (int) $m->is_choice, (int) $m->choice_group])->all());

        // satu yang sudah dipakai atau qty kosong: semua ditolak, tidak ada yang tersimpan sebagian
        $baru = $this->produk('SCRUB', 'Scrub', 'gr', 1);
        $kirim([['product_id' => $baru, 'qty' => 5], ['product_id' => $oil2, 'qty' => 5]], 3)->assertSessionHasErrors('items.1.product_id');
        $kirim([['product_id' => $baru, 'qty' => '']], 3)->assertSessionHasErrors('items.0.qty');
        $this->assertSame(3, DB::table('service_materials')->count());
        $this->get("/layanan?id={$this->svc}&cabang={$this->a}")->assertInertia(fn (Assert $p) => $p->has('bahanAda', 3));
    }

    public function test_produk_yang_dipakai_resep_tidak_bisa_dihapus(): void
    {
        $this->as('admin');
        $this->bahan($this->minyak);
        $this->delete("/produk/{$this->minyak}")->assertSessionHasErrors('hapus');
        $this->assertDatabaseHas('products', ['id' => $this->minyak]);
    }

    public function test_opname_mencatat_selisih_dan_stok_mengikuti_hasil_hitung(): void
    {
        $admin = $this->as('admin');
        Stok::ubah($this->minyak, $this->a, 'restock', 1000, $admin->id, null, now());
        Stok::ubah($this->handuk, $this->a, 'restock', 50, $admin->id, null, now());

        $this->post('/produk/opname', ['branch_id' => $this->a, 'note' => 'Akhir bulan', 'items' => [
            ['product_id' => $this->minyak, 'qty' => 940],   // selisih -60
            ['product_id' => $this->handuk, 'qty' => 50],    // cocok, tidak dicatat
        ]])->assertRedirect("/produk/pergerakan?cabang={$this->a}&jenis=opname");

        $this->assertSame(940, (int) DB::table('product_stocks')->where(['product_id' => $this->minyak, 'branch_id' => $this->a])->value('qty'));
        $m = DB::table('stock_movements')->where('type', 'opname')->get();
        $this->assertCount(1, $m);
        $this->assertSame(-60, (int) $m[0]->qty);
        $this->assertSame(940, (int) $m[0]->balance);
        $this->assertSame('Akhir bulan', $m[0]->note);

        // produk yang belum punya baris stok dihitung 5: selisih +5 dari 0
        $baru = $this->produk('BARU', 'Produk Baru', 'pcs');
        $this->post('/produk/opname', ['branch_id' => $this->a, 'items' => [['product_id' => $baru, 'qty' => 5]]]);
        $this->assertSame(5, (int) DB::table('product_stocks')->where('product_id', $baru)->value('qty'));
    }

    public function test_opname_validasi_dan_owner_ditolak(): void
    {
        $this->as('admin');
        $this->post('/produk/opname', ['branch_id' => $this->a, 'items' => [['product_id' => $this->minyak, 'qty' => -1]]])->assertSessionHasErrors('items.0.qty');
        $this->post('/produk/opname', ['branch_id' => $this->a, 'items' => [['product_id' => $this->minyak, 'qty' => 1], ['product_id' => $this->minyak, 'qty' => 2]]])->assertSessionHasErrors('items.0.product_id');
        $this->post('/produk/opname', ['branch_id' => $this->a, 'items' => []])->assertSessionHasErrors('items');
        $this->post('/produk/opname', ['items' => [['product_id' => $this->minyak, 'qty' => 1]]])->assertSessionHasErrors('branch_id');   // Admin wajib memilih cabang
        $this->assertSame(0, DB::table('stock_movements')->count());

        $this->as('owner');
        $this->get('/produk/opname')->assertForbidden();
        $this->post('/produk/opname', ['branch_id' => $this->a, 'items' => [['product_id' => $this->minyak, 'qty' => 1]]])->assertForbidden();
    }

    // Opname admin saja (keputusan user 15 Des): CS ditolak di server dan stok tidak berubah
    public function test_cs_tidak_bisa_opname(): void
    {
        $admin = $this->as('admin');
        Stok::ubah($this->minyak, $this->a, 'restock', 100, $admin->id, null, now());
        Stok::ubah($this->minyak, $this->b, 'restock', 100, $admin->id, null, now());

        $this->as('cs', $this->a);
        $this->get('/produk/opname')->assertForbidden();
        $this->post('/produk/opname', ['branch_id' => $this->a, 'items' => [['product_id' => $this->minyak, 'qty' => 70]]])->assertForbidden();
        $this->assertSame(100, (int) DB::table('product_stocks')->where(['product_id' => $this->minyak, 'branch_id' => $this->a])->value('qty'));
        $this->assertSame(100, (int) DB::table('product_stocks')->where(['product_id' => $this->minyak, 'branch_id' => $this->b])->value('qty'));
        // CS tetap tidak boleh mengubah produk atau harga
        $this->put("/produk/{$this->minyak}", ['sku' => 'X', 'name' => 'X', 'unit' => 'ml', 'cost' => 1])->assertForbidden();
    }

    public function test_pergerakan_global_filter_jenis_cari_dan_batas_cabang_cs(): void
    {
        $admin = $this->as('admin');
        Stok::ubah($this->minyak, $this->a, 'restock', 100, $admin->id, null, now());
        Stok::ubah($this->minyak, $this->a, 'usage', -30, null, null, now());
        Stok::ubah($this->handuk, $this->a, 'restock', 10, $admin->id, null, now());
        Stok::ubah($this->handuk, $this->b, 'restock', 7, $admin->id, null, now());

        $this->get("/produk/pergerakan?cabang={$this->a}")->assertInertia(fn (Assert $p) => $p->where('movements.total', 3));
        $this->get("/produk/pergerakan?cabang={$this->a}&jenis=usage")->assertInertia(fn (Assert $p) => $p->where('movements.total', 1)->where('movements.rows.0.by_name', 'Sistem'));
        $this->get("/produk/pergerakan?cabang={$this->a}&q=Handuk")->assertInertia(fn (Assert $p) => $p->where('movements.total', 1));

        $this->as('cs', $this->b);
        $this->get("/produk/pergerakan?cabang={$this->a}")->assertInertia(fn (Assert $p) => $p->where('cabang', $this->b)->where('movements.total', 1));
    }
}
