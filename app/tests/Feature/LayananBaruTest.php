<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

// Layanan baru: satu form (durasi+harga, bahan tetap/pilihan) dibuat sekaligus di tiap cabang yang dicentang.
class LayananBaruTest extends TestCase
{
    use RefreshDatabase;

    public function test_buat_layanan_di_beberapa_cabang_sekaligus(): void
    {
        $a = DB::table('branches')->insertGetId(['code' => 'AAA', 'name' => 'Kimaya AAA', 'created_at' => now(), 'updated_at' => now()]);
        $b = DB::table('branches')->insertGetId(['code' => 'BBB', 'name' => 'Kimaya BBB', 'created_at' => now(), 'updated_at' => now()]);
        $p1 = DB::table('products')->insertGetId(['sku' => 'P1', 'name' => 'Oil A', 'unit' => 'ml', 'created_at' => now(), 'updated_at' => now()]);
        $p2 = DB::table('products')->insertGetId(['sku' => 'P2', 'name' => 'Oil B', 'unit' => 'ml', 'created_at' => now(), 'updated_at' => now()]);
        $p3 = DB::table('products')->insertGetId(['sku' => 'P3', 'name' => 'Handuk', 'unit' => 'pcs', 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs(User::factory()->create(['role' => 'admin', 'branch_id' => null]));

        $form = [
            'name' => 'Aroma Massage', 'category' => 'Massage', 'cabang' => [$a, $b],
            'varian' => [['duration_min' => 60, 'base_price' => 200000], ['duration_min' => 90, 'base_price' => 300000]],
            'bahan' => [['group' => 0, 'product_id' => $p3, 'qty' => 1], ['group' => 1, 'product_id' => $p1, 'qty' => 20], ['group' => 1, 'product_id' => $p2, 'qty' => 20]],
        ];
        $this->post('/layanan', $form)->assertSessionDoesntHaveErrors();

        foreach ([$a, $b] as $cabang) {
            $id = DB::table('services')->where(['branch_id' => $cabang, 'name' => 'Aroma Massage'])->value('id');
            $this->assertNotNull($id);
            $this->assertSame([60, 90], DB::table('service_variants')->where('service_id', $id)->orderBy('duration_min')->pluck('duration_min')->map(fn ($m) => (int) $m)->all());
            $this->assertSame(1, DB::table('service_materials')->where(['service_id' => $id, 'is_choice' => 0])->count());
            $this->assertSame(2, DB::table('service_materials')->where(['service_id' => $id, 'is_choice' => 1, 'choice_group' => 1])->count());
        }

        // nama sudah ada di salah satu cabang: seluruhnya ditolak, tidak ada yang setengah jadi
        $this->post('/layanan', [...$form, 'cabang' => [$a]])->assertSessionHasErrors('name');
        $this->assertSame(2, DB::table('services')->count());
    }
}
