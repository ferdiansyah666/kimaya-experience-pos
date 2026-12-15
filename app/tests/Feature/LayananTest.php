<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class LayananTest extends TestCase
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

    private function as(string $role): static
    {
        return $this->actingAs(User::factory()->create(['role' => $role]));
    }

    // isian form Layanan baru yang sah (satu durasi, tanpa bahan) untuk satu cabang
    private function form(string $name, string $cat, int $cabang, array $o = []): array
    {
        return array_merge(['name' => $name, 'category' => $cat, 'cabang' => [$cabang], 'varian' => [['duration_min' => 30, 'base_price' => 100000]]], $o);
    }

    // Form baru selalu membuat satu durasi; dibuang di sini supaya tes durasi/paket mulai dari layanan kosong
    private function buat(string $name = 'Balinese Massage', string $cat = 'Massage', ?int $cabang = null): int
    {
        $cabang ??= $this->a;
        $this->post('/layanan', $this->form($name, $cat, $cabang))->assertSessionHasNoErrors();
        $id = (int) DB::table('services')->where(['branch_id' => $cabang, 'name' => $name])->value('id');
        DB::table('service_variants')->where('service_id', $id)->delete();

        return $id;
    }

    private function varian(array $o = []): array
    {
        return array_merge(['duration_min' => 60, 'base_price' => 250000, 'is_active' => true], $o);
    }

    public function test_layanan_baru_membuat_kategori_sekali_dan_memakai_ulang_yang_ada(): void
    {
        $this->as('admin');
        $id = $this->buat();
        $this->buat('Traditional Massage', 'Massage');
        $this->buat('Hair Creambath', 'Hair');
        $this->assertSame(['Massage', 'Hair'], DB::table('service_categories')->orderBy('sort_order')->pluck('name')->all());
        $this->post('/layanan', $this->form('balinese massage', 'Massage', $this->a))->assertSessionHasErrors('name'); // nama unik dalam cabang
        $this->put("/layanan/$id", ['name' => 'Balinese Massage', 'category' => 'Hair', 'is_active' => false])->assertSessionHasNoErrors();
        $svc = DB::table('services')->find($id);
        $this->assertSame([0, 'Hair'], [(int) $svc->is_active, DB::table('service_categories')->where('id', $svc->category_id)->value('name')]);
    }

    public function test_tiap_cabang_punya_daftar_layanan_sendiri(): void
    {
        $this->as('admin');
        $a = $this->buat('Balinese Massage');
        $b = $this->buat('Balinese Massage', 'Massage', $this->b);   // nama sama di cabang lain boleh
        $this->buat('Hot Stone', 'Massage', $this->b);
        $this->post("/layanan/$a/varian", $this->varian(['base_price' => 250000]))->assertSessionHasNoErrors();
        $this->post("/layanan/$b/varian", $this->varian(['base_price' => 300000]))->assertSessionHasNoErrors();   // harga beda per cabang

        $this->get("/layanan?cabang={$this->a}")->assertInertia(fn ($p) => $p->where('cabang', $this->a)->where('services.total', 1)->where('service.id', $a)->where('variants.rows.0.base_price', 250000));
        $this->get("/layanan?cabang={$this->b}")->assertInertia(fn ($p) => $p->where('services.total', 2)->where('variants.rows.0.base_price', 300000)->where("jumlah.{$this->a}", 1)->where("jumlah.{$this->b}", 2));
        // id layanan cabang lain tidak dibuka di cabang ini
        $this->get("/layanan?cabang={$this->b}&id=$a")->assertInertia(fn ($p) => $p->where('service.id', $b));

        // ganti nama di A tidak menyentuh B
        $this->put("/layanan/$a", ['name' => 'Balinese Signature', 'category' => 'Massage'])->assertSessionHasNoErrors();
        $this->assertSame('Balinese Massage', DB::table('services')->where('id', $b)->value('name'));
        $this->assertSame('Balinese Massage 60 menit', DB::table('service_variants')->where('service_id', $b)->value('name'));

        $this->post('/layanan', $this->form('Tanpa cabang', 'Massage', $this->a, ['cabang' => []]))->assertSessionHasErrors('cabang');
        $online = DB::table('branches')->insertGetId(['code' => 'ONL', 'name' => 'Online', 'kind' => 'online', 'created_at' => now(), 'updated_at' => now()]);
        $this->post('/layanan', $this->form('X', 'Massage', $online))->assertSessionHasErrors('cabang.0');
    }

    public function test_validasi_varian_menit_unik_per_layanan_durasi_harga(): void
    {
        $this->as('admin');
        $s1 = $this->buat();
        $s2 = $this->buat('Traditional Massage');
        $this->post("/layanan/$s1/varian", $this->varian())->assertSessionHasNoErrors();
        $this->post("/layanan/$s1/varian", $this->varian())->assertSessionHasErrors('duration_min');   // menit sama di layanan sama ditolak
        $this->assertSame('Balinese Massage 60 menit', DB::table('service_variants')->where('service_id', $s1)->value('name'));   // nama dibentuk otomatis
        $this->post("/layanan/$s2/varian", $this->varian())->assertSessionHasNoErrors(); // menit sama di layanan lain boleh
        $this->post("/layanan/$s1/varian", $this->varian(['duration_min' => 0]))->assertSessionHasErrors('duration_min');
        $this->post("/layanan/$s1/varian", $this->varian(['duration_min' => 90, 'base_price' => -1]))->assertSessionHasErrors('base_price');
        $this->post('/layanan/9999/varian', $this->varian())->assertNotFound();
        $this->assertSame(2, DB::table('service_variants')->count());

        $vid = DB::table('service_variants')->where('service_id', $s1)->value('id');
        $this->put("/varian/$vid", $this->varian(['base_price' => 275000, 'is_active' => false]))->assertSessionHasNoErrors();
        $v = DB::table('service_variants')->find($vid);
        $this->assertSame([275000, 0], [(int) $v->base_price, (int) $v->is_active]);
    }

    public function test_hapus_varian_ditolak_bila_dipakai_paket(): void
    {
        $this->as('admin');
        $sid = $this->buat();
        $this->post("/layanan/$sid/varian", $this->varian());
        $this->post("/layanan/$sid/varian", $this->varian(['duration_min' => 90]));
        [$v60, $v90] = DB::table('service_variants')->orderBy('duration_min')->pluck('id')->all();
        $this->post('/paket', ['branch_id' => $this->a, 'name' => 'Duo', 'items' => [['variant_id' => $v60, 'discount_mode' => 'nominal', 'discount' => 0], ['variant_id' => $v60, 'discount_mode' => 'nominal', 'discount' => 0]]])->assertSessionHasNoErrors();
        $this->delete("/varian/$v60")->assertSessionHasErrors('hapus');
        $this->delete("/varian/$v90")->assertSessionHasNoErrors();
        $this->assertSame([$v60], DB::table('service_variants')->pluck('id')->all());
    }

    public function test_salin_dari_cabang_lain_menyalin_layanan_durasi_bahan_dan_paket(): void
    {
        $this->as('admin');
        $minyak = DB::table('products')->insertGetId(['sku' => 'B-1', 'name' => 'Minyak', 'unit' => 'ml', 'created_at' => now(), 'updated_at' => now()]);
        $bal = $this->buat('Balinese Massage');
        $scrub = $this->buat('Body Scrub', 'Body Care');
        $this->post("/layanan/$bal/varian", $this->varian(['base_price' => 250000]));
        $this->post("/layanan/$bal/varian", $this->varian(['duration_min' => 90, 'base_price' => 350000, 'is_active' => false]));
        $this->post("/layanan/$scrub/varian", $this->varian(['base_price' => 200000]));
        $this->post("/layanan/$bal/bahan", ['product_id' => $minyak, 'qty' => 30])->assertSessionHasNoErrors();
        $v = fn (int $s, int $m) => DB::table('service_variants')->where(['service_id' => $s, 'duration_min' => $m])->value('id');
        $this->post('/paket', ['branch_id' => $this->a, 'name' => 'Relax', 'items' => [['variant_id' => $v($bal, 60), 'discount_mode' => 'nominal', 'discount' => 50000], ['variant_id' => $v($scrub, 60), 'discount_mode' => 'nominal', 'discount' => 50000]]])->assertSessionHasNoErrors();

        // B sudah punya Body Scrub sendiri (harga beda): tidak ditimpa
        $scrubB = $this->buat('Body Scrub', 'Body Care', $this->b);
        $this->post("/layanan/$scrubB/varian", $this->varian(['base_price' => 180000]));

        $this->post('/layanan/salin', ['branch_id' => $this->b, 'dari' => $this->a])->assertRedirect("/layanan?cabang={$this->b}");
        $balB = DB::table('services')->where(['branch_id' => $this->b, 'name' => 'Balinese Massage'])->value('id');
        $this->assertNotEquals($bal, $balB);
        $this->assertSame([[60, 250000, 1], [90, 350000, 0]], DB::table('service_variants')->where('service_id', $balB)->orderBy('duration_min')->get()->map(fn ($r) => [(int) $r->duration_min, (int) $r->base_price, (int) $r->is_active])->all());
        $this->assertSame([[$minyak, 30]], DB::table('service_materials')->where('service_id', $balB)->get()->map(fn ($r) => [(int) $r->product_id, (int) $r->qty])->all());
        $this->assertSame(180000, (int) DB::table('service_variants')->where('service_id', $scrubB)->value('base_price'));
        $this->assertSame(2, DB::table('services')->where('branch_id', $this->b)->count());

        // paket B memakai durasi milik B (Body Scrub B yang sudah ada, bukan milik A)
        $pB = DB::table('service_packages')->where(['branch_id' => $this->b, 'name' => 'Relax'])->value('id');
        $this->assertEqualsCanonicalizing([$v($balB, 60), $v($scrubB, 60)], DB::table('service_package_items')->where('package_id', $pB)->pluck('variant_id')->all());

        // ubah B tidak mengubah A
        $this->put('/varian/'.$v($balB, 60), $this->varian(['base_price' => 1]))->assertSessionHasNoErrors();
        $this->assertSame(250000, (int) DB::table('service_variants')->where('id', $v($bal, 60))->value('base_price'));

        // salin ulang: semuanya sudah ada
        $this->post('/layanan/salin', ['branch_id' => $this->b, 'dari' => $this->a])->assertSessionHasErrors('dari');
        $this->post('/layanan/salin', ['branch_id' => $this->a, 'dari' => $this->a])->assertSessionHasErrors('dari');
        $this->as('owner')->post('/layanan/salin', ['branch_id' => $this->b, 'dari' => $this->a])->assertForbidden();
    }

    // Admin input diskon per isi (bukan harga final langsung); harga final tiap isi = harga normal - diskon, harga paket cuma jumlahnya
    public function test_tiap_isi_paket_didiskon_dari_harga_normalnya_sendiri(): void
    {
        $this->as('admin');
        $mahal = $this->buat('Balinese Massage');
        $murah = $this->buat('Reflexology');
        $this->post("/layanan/$mahal/varian", $this->varian(['base_price' => 200000]));
        $this->post("/layanan/$murah/varian", $this->varian(['base_price' => 100000]));
        $vMahal = DB::table('service_variants')->where('service_id', $mahal)->value('id');
        $vMurah = DB::table('service_variants')->where('service_id', $murah)->value('id');

        // diskon tidak boleh melebihi harga normal isi itu
        $this->post('/paket', ['branch_id' => $this->a, 'name' => 'Duo Hemat', 'items' => [['variant_id' => $vMahal, 'discount_mode' => 'nominal', 'discount' => 80000], ['variant_id' => $vMurah, 'discount_mode' => 'nominal', 'discount' => 150000]]])->assertSessionHasErrors('items.1.discount');

        $this->post('/paket', ['branch_id' => $this->a, 'name' => 'Duo Hemat', 'items' => [['variant_id' => $vMahal, 'discount_mode' => 'nominal', 'discount' => 80000], ['variant_id' => $vMurah, 'discount_mode' => 'nominal', 'discount' => 40000]]])->assertSessionHasNoErrors();
        $id = (int) DB::table('service_packages')->where('name', 'Duo Hemat')->value('id');
        $harga = DB::table('service_package_items')->where('package_id', $id)->orderBy('id')->pluck('price')->all();
        $this->assertSame([120000, 60000], $harga);   // 200.000-80.000 dan 100.000-40.000, bukan hasil bagi proporsional

        $this->get("/layanan/paket?cabang={$this->a}")->assertInertia(fn ($p) => $p->where('packages.rows.0.items.0.price', 120000)->where('packages.rows.0.items.0.base_price', 200000));
    }

    public function test_paket_milik_cabang_dan_isinya_harus_layanan_cabang_itu(): void
    {
        $this->as('admin');
        $a = $this->buat();
        $b = $this->buat('Balinese Massage', 'Massage', $this->b);
        $this->post("/layanan/$a/varian", $this->varian());
        $this->post("/layanan/$b/varian", $this->varian());
        $va = DB::table('service_variants')->where('service_id', $a)->value('id');
        $vb = DB::table('service_variants')->where('service_id', $b)->value('id');

        $this->post('/paket', ['branch_id' => $this->a, 'name' => 'Duo', 'items' => [['variant_id' => $va, 'discount_mode' => 'nominal', 'discount' => 0], ['variant_id' => $vb, 'discount_mode' => 'nominal', 'discount' => 0]]])->assertSessionHasErrors('items.1.variant_id');
        $this->post('/paket', ['branch_id' => $this->a, 'name' => 'Duo', 'items' => [['variant_id' => $va, 'discount_mode' => 'nominal', 'discount' => 0], ['variant_id' => $va, 'discount_mode' => 'nominal', 'discount' => 0]]])->assertSessionHasNoErrors();
        $this->post('/paket', ['branch_id' => $this->b, 'name' => 'Duo', 'items' => [['variant_id' => $vb, 'discount_mode' => 'nominal', 'discount' => 0], ['variant_id' => $vb, 'discount_mode' => 'nominal', 'discount' => 0]]])->assertSessionHasNoErrors();   // nama sama di cabang lain boleh
        $this->post('/paket', ['branch_id' => $this->a, 'name' => 'duo', 'items' => [['variant_id' => $va, 'discount_mode' => 'nominal', 'discount' => 0], ['variant_id' => $va, 'discount_mode' => 'nominal', 'discount' => 0]]])->assertSessionHasErrors('name');

        $this->get("/layanan/paket?cabang={$this->a}")->assertInertia(fn ($p) => $p->where('packages.total', 1)->where('varian.0.id', $va)->count('varian', 1));
        $pB = DB::table('service_packages')->where('branch_id', $this->b)->value('id');
        $this->put("/paket/$pB", ['name' => 'Duo', 'items' => [['variant_id' => $va, 'discount_mode' => 'nominal', 'discount' => 0], ['variant_id' => $vb, 'discount_mode' => 'nominal', 'discount' => 0]]])->assertSessionHasErrors('items.0.variant_id');
    }

    public function test_daftar_cari_halaman_dan_pilihan_layanan(): void
    {
        $this->as('admin');
        foreach (range(1, 10) as $i) {
            $this->buat("Layanan $i", 'Massage');
        }
        // urut nama: "Layanan 1" lalu "Layanan 10", dst.
        $this->get('/layanan')->assertInertia(fn ($p) => $p->where('services.total', 10)->where('services.per', 10)->where('service.name', 'Layanan 1'));
        $this->get('/layanan?q=Layanan 10')->assertInertia(fn ($p) => $p->where('services.total', 1)->where('service.name', 'Layanan 10'));
        $id = DB::table('services')->where('name', 'Layanan 5')->value('id');
        $this->get("/layanan?id=$id")->assertInertia(fn ($p) => $p->where('service.name', 'Layanan 5'));
        $this->get('/layanan?id=9999')->assertInertia(fn ($p) => $p->where('service.name', 'Layanan 1')); // id tak valid: kembali ke yang pertama
        $this->get("/layanan?cabang={$this->b}")->assertInertia(fn ($p) => $p->where('services.total', 0)->where('service', null));
    }

    public function test_filter_kategori_menyaring_daftar_dan_hitungan_hanya_dari_cabang_itu(): void
    {
        $this->as('admin');
        foreach (range(1, 12) as $i) {
            $this->buat("Pijat $i", 'Massage');
        }
        $this->buat('Facial 1', 'Facial');
        $this->buat('Facial B', 'Facial', $this->b);   // cabang lain: tidak ikut hitungan cabang A
        $this->buat('Scrub B', 'Scrub', $this->b);
        $massage = DB::table('service_categories')->where('name', 'Massage')->value('id');
        $facial = DB::table('service_categories')->where('name', 'Facial')->value('id');

        $this->get('/layanan')->assertInertia(fn ($p) => $p->where('services.total', 13)->where('filter.kategori', null)
            ->where('kategoriCabang', fn ($k) => collect($k)->pluck('n', 'name')->all() === ['Massage' => 12, 'Facial' => 1]));
        // 12 layanan Massage = 2 halaman (per 10); halaman terakhir 2 baris; ?per=50 muat semuanya
        $this->get("/layanan?kategori=$massage")->assertInertia(fn ($p) => $p->where('services.total', 12)->where('filter.kategori', $massage)->has('services.rows', 10));
        $this->get("/layanan?kategori=$massage&page=2")->assertInertia(fn ($p) => $p->has('services.rows', 2));
        $this->get("/layanan?kategori=$massage&per=50")->assertInertia(fn ($p) => $p->where('services.per', 50)->has('services.rows', 12));
        // digabung dengan pencarian; kategori tanpa layanan cabang ini = kosong
        $this->get("/layanan?kategori=$facial&q=Facial")->assertInertia(fn ($p) => $p->where('services.total', 1)->where('services.rows.0.name', 'Facial 1'));
        $this->get("/layanan?kategori=$facial&q=Pijat")->assertInertia(fn ($p) => $p->where('services.total', 0));
        $scrub = DB::table('service_categories')->where('name', 'Scrub')->value('id');
        $this->get("/layanan?kategori=$scrub")->assertInertia(fn ($p) => $p->where('services.total', 0));
    }

    public function test_tanpa_layanan_halaman_tetap_terbuka_dan_owner_ditolak(): void
    {
        $this->as('admin')->get('/layanan')->assertOk()->assertInertia(fn ($p) => $p->where('service', null));
        $this->as('owner')->get('/layanan')->assertForbidden();
        $this->post('/layanan', ['branch_id' => $this->a, 'name' => 'X', 'category' => 'Y'])->assertForbidden();
        $this->put('/varian/1', $this->varian())->assertForbidden();
        $this->delete('/varian/1')->assertForbidden();
        $this->assertSame(0, DB::table('services')->count());
    }

    // CS mengelola layanan, durasi, dan bahan cabangnya sendiri; cabang lain ditolak di server (bukan hanya disembunyikan di UI)
    public function test_cs_kelola_layanan_hanya_cabangnya_sendiri(): void
    {
        $this->as('admin');
        $milikB = $this->buat('Hot Stone', 'Massage', $this->b);
        $this->post("/layanan/$milikB/varian", $this->varian())->assertSessionHasNoErrors();
        $varianB = (int) DB::table('service_variants')->where('service_id', $milikB)->value('id');
        $produk = DB::table('products')->insertGetId(['sku' => 'P1', 'name' => 'Minyak', 'unit' => 'ml', 'created_at' => now(), 'updated_at' => now()]);
        $this->post("/layanan/$milikB/bahan", ['product_id' => $produk, 'qty' => 5])->assertSessionHasNoErrors();
        $bahanB = (int) DB::table('service_materials')->where('service_id', $milikB)->value('id');

        $this->actingAs(User::factory()->create(['role' => 'cs', 'branch_id' => $this->a]));
        $this->get('/layanan')->assertOk()->assertInertia(fn ($p) => $p->where('cabang', $this->a)->where('can.layananUbah', true)->where('can.pengaturanUbah', false)->has('branches', 1));

        // tambah, ubah, tambah durasi, tambah dan hapus bahan di cabang sendiri
        $id = $this->buat('Balinese Massage', 'Massage', $this->a);
        $this->put("/layanan/$id", ['name' => 'Balinese Signature', 'category' => 'Massage', 'is_active' => true])->assertSessionHasNoErrors();
        $this->post("/layanan/$id/varian", $this->varian())->assertSessionHasNoErrors();
        $v = (int) DB::table('service_variants')->where('service_id', $id)->value('id');
        $this->put("/varian/$v", $this->varian(['base_price' => 275000]))->assertSessionHasNoErrors();
        $this->post("/layanan/$id/bahan", ['product_id' => $produk, 'qty' => 3])->assertSessionHasNoErrors();
        $this->delete('/bahan/'.DB::table('service_materials')->where('service_id', $id)->value('id'))->assertSessionHasNoErrors();
        $this->delete("/varian/$v")->assertSessionHasNoErrors();
        $this->assertSame(0, DB::table('service_variants')->where('service_id', $id)->count());

        // cabang lain: semua ditolak dan data tidak berubah
        $this->post('/layanan', $this->form('Curang', 'Massage', $this->b))->assertForbidden();
        $this->post('/layanan', $this->form('Curang', 'Massage', $this->a, ['cabang' => [$this->a, $this->b]]))->assertForbidden();   // satu cabang lain di daftar sudah cukup menolak seluruhnya
        $this->put("/layanan/$milikB", ['name' => 'Ganti', 'category' => 'Massage', 'is_active' => false])->assertForbidden();
        $this->post("/layanan/$milikB/varian", $this->varian(['duration_min' => 90]))->assertForbidden();
        $this->put("/varian/$varianB", $this->varian(['base_price' => 1]))->assertForbidden();
        $this->delete("/varian/$varianB")->assertForbidden();
        $this->post("/layanan/$milikB/bahan", ['product_id' => $produk, 'qty' => 9])->assertForbidden();
        $this->put("/bahan/$bahanB", ['product_id' => $produk, 'qty' => 9])->assertForbidden();
        $this->delete("/bahan/$bahanB")->assertForbidden();
        $this->assertSame(['Hot Stone', 250000, 5], [DB::table('services')->where('id', $milikB)->value('name'), (int) DB::table('service_variants')->where('id', $varianB)->value('base_price'), (int) DB::table('service_materials')->where('id', $bahanB)->value('qty')]);
        $this->assertSame(0, DB::table('services')->where('name', 'Curang')->count());

        // nonaktifkan lalu aktifkan lagi layanan dan durasi cabang sendiri
        $this->post("/layanan/$id/varian", $this->varian(['duration_min' => 90, 'is_active' => false]))->assertSessionHasNoErrors();
        $v90 = (int) DB::table('service_variants')->where(['service_id' => $id, 'duration_min' => 90])->value('id');
        $this->put("/layanan/$id", ['name' => 'Balinese Signature', 'category' => 'Massage', 'is_active' => false])->assertSessionHasNoErrors();
        $this->assertSame(0, (int) DB::table('services')->where('id', $id)->value('is_active'));
        $this->put("/layanan/$id", ['name' => 'Balinese Signature', 'category' => 'Massage', 'is_active' => true])->assertSessionHasNoErrors();
        $this->put("/varian/$v90", $this->varian(['duration_min' => 90, 'is_active' => true]))->assertSessionHasNoErrors();
        $this->assertSame([1, 1], [(int) DB::table('services')->where('id', $id)->value('is_active'), (int) DB::table('service_variants')->where('id', $v90)->value('is_active')]);

        // salin dari cabang lain KE cabang sendiri boleh; ke cabang lain ditolak
        $this->post('/layanan/salin', ['branch_id' => $this->a, 'dari' => $this->b])->assertSessionHasNoErrors();
        $this->assertSame(1, DB::table('services')->where(['branch_id' => $this->a, 'name' => 'Hot Stone'])->count());
        $this->post('/layanan/salin', ['branch_id' => $this->b, 'dari' => $this->a])->assertForbidden();

        // paket: buat, ubah, hapus di cabang sendiri; paket cabang lain ditolak
        $v2 = (int) DB::table('service_variants')->where(['service_id' => DB::table('services')->where(['branch_id' => $this->a, 'name' => 'Hot Stone'])->value('id')])->value('id');
        $item = [['variant_id' => $v90, 'discount_mode' => 'nominal', 'discount' => 0], ['variant_id' => $v2, 'discount_mode' => 'nominal', 'discount' => 0]];
        $this->post('/paket', ['branch_id' => $this->a, 'name' => 'Duo', 'items' => $item])->assertSessionHasNoErrors();
        $paket = (int) DB::table('service_packages')->where('name', 'Duo')->value('id');
        $this->put("/paket/$paket", ['name' => 'Duo Plus', 'items' => $item, 'is_active' => true])->assertSessionHasNoErrors();
        $this->delete("/paket/$paket")->assertSessionHasNoErrors();
        $this->assertSame(0, DB::table('service_packages')->count());
        $this->post('/paket', ['branch_id' => $this->b, 'name' => 'Curang', 'items' => $item])->assertForbidden();
    }
}
