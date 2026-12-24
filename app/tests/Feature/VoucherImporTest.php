<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\VoucherSheet;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

// Impor/ekspor template voucher lewat Excel. Balinese (60/90 menit) ada di cabang A dan B, Scrub (60) hanya di A.
class VoucherImporTest extends TestCase
{
    use RefreshDatabase;

    private int $a;
    private int $b;
    private array $varian = [];

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-24 03:00:00');
        $w = ['created_at' => now(), 'updated_at' => now()];
        $this->a = DB::table('branches')->insertGetId(['code' => 'AAA', 'name' => 'Kimaya A'] + $w);
        $this->b = DB::table('branches')->insertGetId(['code' => 'BBB', 'name' => 'Kimaya B'] + $w);
        $kat = DB::table('service_categories')->insertGetId(['name' => 'Massage'] + $w);
        foreach ([['Balinese', $this->a, [60, 90]], ['Balinese', $this->b, [60, 90]], ['Scrub', $this->a, [60]]] as [$nama, $cabang, $menit]) {
            $s = DB::table('services')->insertGetId(['branch_id' => $cabang, 'category_id' => $kat, 'name' => $nama] + $w);
            foreach ($menit as $m) {
                $this->varian["$nama$cabang-$m"] = DB::table('service_variants')->insertGetId(['service_id' => $s, 'name' => "$m menit", 'duration_min' => $m, 'base_price' => 200000] + $w);
            }
        }
        $this->actingAs(User::factory()->create(['role' => 'admin']));
    }

    private function berkas(array ...$baris): UploadedFile
    {
        $kosong = array_fill_keys(array_keys(VoucherSheet::KOLOM), null);
        $path = tempnam(sys_get_temp_dir(), 'v').'.xlsx';
        VoucherSheet::buat(array_map(fn ($b) => array_values(array_replace($kosong, $b)), $baris), [])->save($path);

        return new UploadedFile($path, 'voucher.xlsx', null, null, true);
    }

    private function salah(array ...$baris): array
    {
        $r = $this->post('/voucher/impor', ['file' => $this->berkas(...$baris)])->assertOk();

        return array_column($r->viewData('page')['props']['baris'], 'salah');
    }

    private const GRATIS = ['nama' => 'Natal Balinese', 'tipe' => 'gratis', 'treatment' => 'balinese', 'durasi' => 90, 'harga_jual' => 'Rp 419.000', 'harga_coret' => 599000,
        'mulai_jual' => '25/12/2026', 'berhenti_jual' => '2026-12-31', 'bisa_dipakai_sampai' => 46599, 'ikut_kol' => 'ya', 'diskon_kol' => '10%', 'komisi_kol' => 0.05, 'kategori' => 'Massage'];

    public function test_cek_tidak_menyimpan_lalu_simpan_membuat_semua(): void
    {
        $semua = [
            self::GRATIS,
            ['nama' => 'Persen Tautan', 'jenis' => 'tautan', 'tipe' => 'persen', 'nilai' => 20, 'maks_potongan' => '100,000.00', 'kuota' => 50, 'berhenti_jual' => '2026-12-31', 'hari_sejak_dibeli' => 30, 'cabang' => 'aaa|Kimaya B'],
            ['nama' => 'Persen-Tautan', 'tipe' => 'gift', 'nilai' => 500000, 'hari_sejak_dibeli' => 365, 'aktif' => 'tidak'],
        ];
        $this->assertSame([[], [], []], $this->salah(...$semua));
        $this->assertSame(0, DB::table('voucher_templates')->count());

        $this->post('/voucher/impor', ['file' => $this->berkas(...$semua), 'simpan' => true])->assertRedirect('/voucher/template')->assertSessionHas('pesan', '3 voucher berhasil diimpor.');
        [$natal, $tautan, $gift] = DB::table('voucher_templates')->orderBy('id')->get()->all();
        $this->assertSame(['sold', 'both', 419000, 599000, '2026-12-25', '2027-07-31', 'percent', 10, 'percent', 5, 1],
            [$natal->kind, $natal->sell_channel, $natal->sell_price, $natal->normal_price, $natal->sale_start_date, $natal->valid_until, $natal->affiliate_discount_type,
                $natal->affiliate_discount_value, $natal->affiliate_commission_type, $natal->affiliate_commission_value, $natal->is_active]);
        $this->assertEqualsCanonicalizing([$this->varian["Balinese{$this->a}-90"], $this->varian["Balinese{$this->b}-90"]],
            DB::table('voucher_template_services')->where('template_id', $natal->id)->pluck('variant_id')->all());
        $this->assertSame(['link', 20, 100000, 50, 30, 0], [$tautan->kind, $tautan->value, $tautan->max_discount, $tautan->quota, $tautan->validity_days, $tautan->all_branches]);
        $this->assertSame(['gift', 500000, 500000, 0], [$gift->type, $gift->min_amount, $gift->max_amount, $gift->is_active]);
        $this->assertNotSame($tautan->claim_slug, $gift->claim_slug);   // nama beda tapi slug sama
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'voucher.impor')->count());
    }

    public function test_satu_baris_salah_tidak_ada_yang_tersimpan(): void
    {
        $this->post('/voucher/impor', ['file' => $this->berkas(self::GRATIS, ['nama' => 'natal balinese'] + self::GRATIS), 'simpan' => true])
            ->assertOk()->assertInertia(fn (Assert $p) => $p->component('Voucher/Impor')->where('baris.0.salah', [])->where('baris.1.salah.0', 'nama: sama dengan baris 2'));
        $this->assertSame(0, DB::table('voucher_templates')->count());

        $h = $this->salah(
            ['treatment' => 'Refleksi'] + self::GRATIS,
            ['nama' => 'b', 'treatment' => 'Scrub', 'durasi' => 60, 'cabang' => 'AAA|BBB'] + self::GRATIS,
            ['nama' => 'c', 'harga_jual' => 419.5, 'cabang' => 'Mars', 'mulai_jual' => '31/02/2026', 'tipe' => 'diskon'] + self::GRATIS,
            ['nama' => 'd', 'harga_coret' => 100, 'bisa_dipakai_sampai' => null] + self::GRATIS,
        );
        $this->assertSame(['treatment: "Refleksi" 90 menit tidak ada di menu Layanan'], $h[0]);
        $this->assertSame(['treatment: "Scrub" 60 menit tidak ada di Kimaya B'], $h[1]);
        $teks = implode("\n", $h[2]);
        foreach (['harga_jual: "419.5" bukan angka bulat', 'cabang: "Mars" tidak ditemukan', 'mulai_jual: tanggal "31/02/2026"', 'tipe: isi dengan gratis'] as $s) {
            $this->assertStringContainsString($s, $teks);
        }
        $this->assertSame('masa pakai: isi hari_sejak_dibeli atau bisa_dipakai_sampai', $h[3][0]);
        $this->assertStringStartsWith('harga_coret: ', $h[3][1]);
        $this->assertCount(2, $h[3]);
    }

    public function test_hasil_ekspor_bisa_diimpor_lagi_dengan_isi_sama(): void
    {
        $this->post('/voucher/impor', ['simpan' => true, 'file' => $this->berkas(self::GRATIS,
            ['nama' => '=Paket', 'tipe' => 'gratis', 'treatment' => 'Balinese|Scrub', 'dijual_di' => 'kasir', 'harga_jual' => 900000, 'dipakai_berapa_kali' => 3, 'sebulan_sekali' => 'ya', 'hari_sejak_dibeli' => 90, 'bisa_dipakai_sampai' => '2027-07-31', 'cabang' => 'AAA'],
            ['nama' => 'Gift 500', 'tipe' => 'gift', 'nilai' => 500000, 'hari_sejak_dibeli' => 365],
        )])->assertRedirect();
        DB::table('voucher_templates')->insert(['name' => 'Kompensasi', 'type' => 'gift', 'kind' => 'personal', 'is_compliment' => 1, 'min_amount' => 1, 'max_amount' => 9, 'claim_slug' => 'k', 'validity_mode' => 'days', 'validity_days' => 30, 'all_branches' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $potret = fn () => [
            DB::table('voucher_templates')->where('is_compliment', 0)->orderBy('name')->get()->map(fn ($t) => array_diff_key((array) $t, array_flip(['id', 'claim_slug', 'created_at', 'updated_at'])))->all(),
            DB::select('SELECT t.name, s.service_id, s.variant_id FROM voucher_template_services s JOIN voucher_templates t ON t.id = s.template_id ORDER BY 1, 2, 3'),
            DB::select('SELECT t.name, b.branch_id FROM voucher_template_branches b JOIN voucher_templates t ON t.id = b.template_id ORDER BY 1, 2'),
        ];
        $awal = $potret();

        $path = tempnam(sys_get_temp_dir(), 'e').'.xlsx';
        file_put_contents($path, $this->get('/voucher/ekspor')->assertOk()->streamedContent());
        $this->assertCount(4, array_filter(VoucherSheet::baca($path), 'array_filter'));   // judul + 3; compliment tercatat di sheet Tidak diekspor
        DB::table('voucher_templates')->delete();
        $this->post('/voucher/impor', ['simpan' => true, 'file' => new UploadedFile($path, 'voucher.xlsx', null, null, true)])->assertRedirect('/voucher/template');
        $this->assertEquals($awal, $potret());
    }

    public function test_file_rusak_dan_akses(): void
    {
        $this->get('/voucher/impor')->assertOk();
        $this->get('/voucher/impor/format')->assertOk()->streamedContent();
        $this->post('/voucher/impor', ['file' => UploadedFile::fake()->createWithContent('x.xlsx', 'bukan excel')])->assertInertia(fn (Assert $p) => $p->where('gagal', 'File tidak bisa dibaca. Pakai format dari tombol Unduh format.'));
        $this->post('/voucher/impor', ['file' => UploadedFile::fake()->create('x.pdf', 5)])->assertSessionHasErrors('file');
        $this->actingAs(User::factory()->create(['role' => 'cs', 'branch_id' => $this->a]));
        foreach (['impor', 'impor/format', 'ekspor'] as $u) {
            $this->get("/voucher/$u")->assertForbidden();
        }
        $this->post('/voucher/impor')->assertForbidden();
    }
}
