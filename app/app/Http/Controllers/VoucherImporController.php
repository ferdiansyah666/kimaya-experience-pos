<?php

namespace App\Http\Controllers;

use App\Support\Audit;
use App\Support\Voucher;
use App\Support\VoucherSheet;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use PhpOffice\PhpSpreadsheet\Shared\Date;

// Impor/ekspor template voucher lewat Excel (Admin). Aturannya sama persis dengan form: tiap baris diubah menjadi isian form, lalu lewat validated().
class VoucherImporController extends VoucherController
{
    private const JENIS = ['dijual' => 'sold', 'tautan' => 'link', 'personal' => 'personal'];
    private const TIPE = ['gratis' => 'free_treatment', 'persen' => 'percent', 'potongan' => 'nominal', 'gift' => 'gift'];
    private const KANAL = ['keduanya' => 'both', 'online' => 'online', 'kasir' => 'pos'];
    // isian form => kolom Excel, untuk pesan salah
    private const NAMA_KOLOM = [
        'name' => 'nama', 'kind' => 'jenis', 'type' => 'tipe', 'value' => 'nilai', 'min_amount' => 'nilai', 'services' => 'treatment', 'sell_channel' => 'dijual_di',
        'sell_price' => 'harga_jual', 'normal_price' => 'harga_coret', 'quota' => 'kuota', 'sale_start_date' => 'mulai_jual', 'sale_end_date' => 'berhenti_jual',
        'validity_days' => 'hari_sejak_dibeli', 'valid_max' => 'bisa_dipakai_sampai', 'valid_until' => 'bisa_dipakai_sampai', 'max_uses' => 'dipakai_berapa_kali',
        'min_transaction' => 'min_transaksi', 'max_discount' => 'maks_potongan', 'category' => 'kategori', 'description' => 'deskripsi',
        'affiliate_discount_value' => 'diskon_kol', 'affiliate_commission_value' => 'komisi_kol', 'branch_ids' => 'cabang',
    ];

    public function halaman()
    {
        return Inertia::render('Voucher/Impor', ['baris' => null, 'gagal' => null]);
    }

    public function format()
    {
        return $this->unduh('format-impor-voucher.xlsx', []);
    }

    public function ekspor()
    {
        [$menu, $cabang] = $this->acuan();
        $kode = array_column($cabang, 'code', 'id');
        $durasi = array_unique(array_merge(...array_map(fn ($s) => array_keys($s->durasi), array_merge(...array_map('array_values', array_values($menu))))));
        sort($durasi);
        $isi = $lewat = [];
        foreach (DB::select('SELECT * FROM voucher_templates ORDER BY id') as $t) {
            $s = Voucher::syarat($t);
            $s['branch_ids'] ??= [];
            $treatment = $this->tulisTreatment($s, $menu, $cabang, $durasi);
            $alasan = match (true) {
                (bool) $t->is_compliment => 'E-Gift Compliment dibuat lewat form.',
                ! empty($s['products']) => 'Berlaku untuk produk tertentu.',
                $t->type === 'gift' && $t->min_amount !== $t->max_amount => 'Saldo gift berupa rentang.',
                $t->type === 'free_treatment' && ! $s['services'] => 'Voucher gratis tanpa treatment (data lama).',
                (bool) array_diff($s['branch_ids'], array_keys($kode)) => 'Cabangnya sudah tidak aktif.',
                $treatment === null => 'Pilihan treatment atau durasinya tidak bisa ditulis dalam satu baris.',
                default => null,
            };
            if ($alasan) {
                $lewat[] = [$t->name, $alasan];

                continue;
            }
            $kol = fn ($k) => $t->{"affiliate_{$k}_type"} === 'percent' ? $t->{"affiliate_{$k}_value"}.'%' : $t->{"affiliate_{$k}_value"};
            $tgl = fn ($v) => $v ? Date::PHPToExcel(substr($v, 0, 10)) : null;
            $ya = fn ($v) => $v ? 'ya' : 'tidak';
            $isi[] = [
                $t->name, array_search($t->kind, self::JENIS), array_search($t->type, self::TIPE), $t->type === 'gift' ? $t->min_amount : $t->value,
                $treatment[0], $treatment[1], implode('|', array_map(fn ($b) => $kode[$b], $s['branch_ids'])), array_search($t->sell_channel, self::KANAL),
                $t->sell_price, $t->normal_price, $t->quota, $tgl($t->sale_start_date), $tgl($t->sale_end_date), $t->validity_days, $tgl($t->valid_until ?? $t->valid_max),
                (int) $t->max_uses, $ya($t->once_per_month), $t->min_transaction, $t->max_discount, $t->category, $ya($t->cs_commission),
                $ya($t->affiliate_enabled), $kol('discount'), $kol('commission'), $ya($t->is_active), $t->description,
            ];
        }

        return $this->unduh('voucher-'.Voucher::hariIni().'.xlsx', $isi, $lewat);
    }

    // Tanpa simpan = pratinjau saja. Dengan simpan = semua baris tersimpan, atau tidak sama sekali bila ada yang salah.
    public function impor(Request $request)
    {
        $request->validate(['file' => 'required|file|extensions:xlsx|max:2048'], ['file.extensions' => 'File harus .xlsx. Pakai format dari tombol Unduh format.']);
        [$baris, $gagal] = $this->bacaFile($request->file('file')->getRealPath());
        $salah = $gagal || array_filter($baris, fn ($b) => $b['salah']);

        if ($request->boolean('simpan') && ! $salah) {
            DB::transaction(function () use ($baris, $request) {
                foreach ($baris as $b) {
                    $this->simpanBaru($this->validated(Request::create('/', 'POST', $b['data'])));   // diperiksa lagi satu per satu supaya slug link tidak kembar
                }
                Audit::catat($request->user()->id, 'voucher.impor', 'voucher_templates', null, null, ['jumlah' => count($baris), 'nama' => array_column($baris, 'nama')]);
            });

            return redirect('/voucher/template')->with('pesan', count($baris).' voucher berhasil diimpor.');
        }

        return Inertia::render('Voucher/Impor', [
            'baris' => array_map(fn ($b) => array_diff_key($b, ['data' => 1]), $baris), 'gagal' => $gagal,
            'pesan' => 'File selesai dicek. Belum ada yang disimpan.',
        ]);
    }

    private function unduh(string $nama, array $isi, array $lewat = [])
    {
        [$menu, $cabang] = $this->acuan();
        $kode = array_column($cabang, 'code', 'id');
        $daftar = [];
        foreach ($menu as $layanan) {
            $d = array_unique(array_merge(...array_map(fn ($s) => array_keys($s->durasi), array_values($layanan))));
            sort($d);
            $daftar[] = [reset($layanan)->name, implode(', ', $d), implode(', ', array_map(fn ($b) => $kode[$b], array_keys($layanan)))];
        }
        $xlsx = VoucherSheet::buat($isi, $daftar, $lewat);

        return response()->streamDownload(fn () => $xlsx->save('php://output'), $nama, ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
    }

    // [menu: nama huruf kecil => cabang => {id, name, durasi: menit => id varian[]}, cabang aktif]
    private function acuan(): array
    {
        $cabang = DB::select("SELECT id, code, name FROM branches WHERE kind = 'outlet' AND is_active = 1 ORDER BY name");
        $menu = [];
        foreach (DB::select("SELECT s.id, s.branch_id, s.name, v.id AS vid, v.duration_min FROM services s JOIN service_variants v ON v.service_id = s.id AND v.is_active = 1
            JOIN branches b ON b.id = s.branch_id AND b.kind = 'outlet' AND b.is_active = 1 WHERE s.is_active = 1 ORDER BY s.name, v.duration_min, v.id") as $r) {
            $s = $menu[mb_strtolower(trim($r->name))][$r->branch_id] ??= (object) ['id' => (int) $r->id, 'name' => $r->name, 'durasi' => []];
            $s->durasi[(int) $r->duration_min][] = (int) $r->vid;
        }

        return [$menu, $cabang];
    }

    // Nama treatment + durasi -> isian services[] form, untuk tiap cabang berlaku
    private function cariTreatment(array $nama, ?int $durasi, array $branchIds, array $menu, array $cabang, array &$salah): array
    {
        $hasil = [];
        foreach ($nama as $n) {
            $ada = $menu[mb_strtolower($n)] ?? [];
            $ketemu = false;
            foreach ($cabang as $b) {
                if ($branchIds && ! in_array((int) $b->id, $branchIds, true)) {
                    continue;
                }
                $s = $ada[$b->id] ?? null;
                $varian = ! $s ? [] : ($durasi === null ? array_merge(...array_values($s->durasi)) : ($s->durasi[$durasi] ?? []));
                if (! $varian) {
                    // cabang dipilih sendiri tapi tidak punya treatment itu = salah; "semua cabang" cukup di cabang yang punya
                    if ($branchIds && $ada) {
                        $salah[] = "treatment: \"$n\"".($durasi === null ? '' : " $durasi menit")." tidak ada di {$b->name}";
                    }

                    continue;
                }
                if ($durasi !== null && count($varian) > 1) {
                    $salah[] = "treatment: \"$n\" $durasi menit punya lebih dari satu varian di {$b->name}, buat lewat form";
                }
                $ketemu = true;
                $hasil[$s->id] = ['service_id' => $s->id, 'variants' => $varian];
            }
            if (! $ketemu && (! $branchIds || ! $ada)) {
                $salah[] = "treatment: \"$n\"".($durasi === null ? '' : " $durasi menit").' tidak ada di menu Layanan';
            }
        }

        return array_values($hasil);
    }

    // Kebalikan cariTreatment untuk ekspor: [treatment, durasi], atau null bila pilihannya tidak bisa ditulis dalam satu baris
    private function tulisTreatment(array $s, array $menu, array $cabang, array $durasi): ?array
    {
        if (! $s['services']) {
            return ['', null];
        }
        $rapi = function (array $peta) {   // service => varian, urut, supaya bisa dibandingkan
            array_walk($peta, fn (&$v) => sort($v));
            ksort($peta);

            return $peta;
        };
        $asli = array_column($s['services'], 'variant_ids', 'service_id');
        $nama = [];
        foreach ($menu as $layanan) {
            foreach ($layanan as $l) {
                if (array_key_exists($l->id, $asli)) {
                    $asli[$l->id] ??= array_merge(...array_values($l->durasi));   // null = semua varian
                    $nama[$l->name] = true;
                }
            }
        }
        if (in_array(null, $asli, true)) {
            return null;   // ada treatment yang sudah tidak dijual
        }
        $asli = $rapi($asli);
        foreach ([...$durasi, null] as $d) {
            $salah = [];
            if ($nama && $rapi(array_column($this->cariTreatment(array_keys($nama), $d, $s['branch_ids'], $menu, $cabang, $salah), 'variants', 'service_id')) === $asli && ! $salah) {
                return [implode('|', array_keys($nama)), $d];
            }
        }

        return null;
    }

    // [baris pratinjau + data siap simpan + daftar salah, pesan yang membatalkan seluruh file]
    private function bacaFile(string $path): array
    {
        try {
            $semua = VoucherSheet::baca($path);
        } catch (\Throwable) {
            return [[], 'File tidak bisa dibaca. Pakai format dari tombol Unduh format.'];
        }
        $judul = array_map(fn ($c) => strtolower(trim((string) $c)), array_shift($semua) ?? []);
        if ($kurang = array_diff(array_keys(VoucherSheet::KOLOM), $judul)) {
            return [[], 'Kolom tidak ada di baris judul: '.implode(', ', $kurang).'. Pakai format dari tombol Unduh format.'];
        }
        $kol = array_flip($judul);
        [$menu, $cabang] = $this->acuan();
        $baris = $terpakai = [];
        foreach ($semua as $i => $sel) {
            if (! array_filter($sel, fn ($c) => trim((string) $c) !== '')) {
                continue;
            }
            if (count($baris) >= VoucherSheet::MAKS) {
                return [[], 'Maksimal '.VoucherSheet::MAKS.' voucher per file. Pecah jadi beberapa file.'];
            }
            $b = $this->bacaBaris($i + 2, fn ($k) => is_string($v = $sel[$kol[$k]] ?? '') ? trim($v) : $v, $menu, $cabang);
            $kunci = mb_strtolower($b['nama']);
            if ($kunci !== '' && isset($terpakai[$kunci])) {
                $b['salah'][] = "nama: sama dengan baris {$terpakai[$kunci]}";
            }
            $terpakai[$kunci] ??= $b['baris'];
            $baris[] = $b;
        }

        return $baris ? [$baris, null] : [[], 'File belum berisi voucher, baru baris judul.'];
    }

    private function bacaBaris(int $no, \Closure $isi, array $menu, array $cabang): array
    {
        $salah = [];
        $angka = function (string $k) use ($isi, &$salah): ?int {
            $v = $isi($k);
            if ($v === '') {
                return null;
            }
            $n = is_string($v) ? preg_replace('/^rp\.?\s*|[.,]00?$|[.,\s](?=\d{3}(\D|$))/i', '', $v) : $v;   // "Rp 419.000" dan "419,000.00" -> 419000
            if (! is_numeric($n) || (float) $n != (int) $n) {
                $salah[] = "$k: \"$v\" bukan angka bulat";

                return null;
            }

            return (int) $n;
        };
        // 10% di Excel tersimpan sebagai 0,1
        $persen = fn (string $k) => is_float($v = $isi($k)) && $v > 0 && $v < 1 ? (int) round($v * 100) : (is_string($v) && preg_match('/^(\d+)\s*%$/', $v, $m) ? (int) $m[1] : null);
        $tanggal = function (string $k) use ($isi, &$salah): ?string {
            $v = $isi($k);
            if ($v === '') {
                return null;
            }
            if (! is_string($v) && $v > 0 && $v < 2958466) {
                return Date::excelToDateTimeObject($v)->format('Y-m-d');
            }
            if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})$/', $v, $m)) {
                [, $y, $b, $h] = $m;
            } elseif (preg_match('#^(\d{1,2})[/.-](\d{1,2})[/.-](\d{4})$#', $v, $m)) {
                [, $h, $b, $y] = $m;
            }
            if (! isset($y) || ! checkdate((int) $b, (int) $h, (int) $y)) {
                $salah[] = "$k: tanggal \"$v\" tidak dikenali, contoh 2026-12-31";

                return null;
            }

            return sprintf('%04d-%02d-%02d', $y, $b, $h);
        };
        $pilih = function (string $k, array $daftar, ?string $kosong) use ($isi, &$salah) {
            $v = strtolower((string) $isi($k));
            if ($v !== '' && ! array_key_exists($v, $daftar)) {
                $salah[] = "$k: isi dengan ".implode(', ', array_keys($daftar));
            }

            return $daftar[$v === '' ? $kosong : $v] ?? null;
        };
        $ya = fn (string $k, bool $kosong = false) => (bool) $pilih($k, ['ya' => 1, 'tidak' => 0], $kosong ? 'ya' : 'tidak');
        $pisah = fn (string $k) => array_values(array_unique(array_filter(array_map('trim', explode('|', (string) $isi($k))), fn ($x) => $x !== '')));

        $nama = (string) $isi('nama');
        $jenis = $pilih('jenis', self::JENIS, 'dijual');
        $tipe = $isi('tipe') === '' ? null : $pilih('tipe', self::TIPE, null);
        $nilai = $tipe === 'free_treatment' ? null : ($tipe === 'percent' ? $persen('nilai') : null) ?? $angka('nilai');

        $branchIds = [];
        foreach ($pisah('cabang') as $c) {
            $b = collect($cabang)->first(fn ($x) => in_array(mb_strtolower($c), [mb_strtolower($x->code), mb_strtolower($x->name)], true));
            $b ? $branchIds[] = (int) $b->id : $salah[] = "cabang: \"$c\" tidak ditemukan";
        }
        $treatment = $pisah('treatment');
        $durasi = $angka('durasi');
        if (! $treatment && $durasi !== null) {
            $salah[] = 'durasi: isi juga kolom treatment';
        }
        if ($treatment && $tipe === 'gift') {
            $salah[] = 'treatment: gift berlaku untuk semua layanan, kosongkan kolom ini';
        }
        $layanan = $treatment ? $this->cariTreatment($treatment, $durasi, $branchIds, $menu, $cabang, $salah) : [];

        $hari = $angka('hari_sejak_dibeli');
        $sampai = $tanggal('bisa_dipakai_sampai');
        if ($hari === null && $sampai === null) {
            $salah[] = 'masa pakai: isi hari_sejak_dibeli atau bisa_dipakai_sampai';
        }
        $kol = fn (string $k) => $isi($k) === '' ? [null, null] : (($p = $persen($k)) !== null ? ['percent', $p] : ['nominal', $angka($k)]);
        [$dTipe, $dNilai] = $kol('diskon_kol');
        [$kTipe, $kNilai] = $kol('komisi_kol');

        $data = [
            'name' => $nama, 'kind' => $jenis, 'type' => $tipe, 'description' => (string) $isi('deskripsi') ?: null, 'category' => (string) $isi('kategori') ?: null,
            'value' => $tipe === 'gift' ? null : $nilai, 'min_amount' => $tipe === 'gift' ? $nilai : null,
            'sell_channel' => $pilih('dijual_di', self::KANAL, 'keduanya'), 'sell_price' => $jenis === 'sold' && $tipe !== 'gift' ? $angka('harga_jual') : null,
            'normal_price' => $jenis === 'sold' && $tipe !== 'gift' ? $angka('harga_coret') : null,
            'quota' => $angka('kuota'), 'sale_start_date' => $tanggal('mulai_jual'), 'sale_end_date' => $tanggal('berhenti_jual'),
            'validity_mode' => $hari !== null ? 'days' : 'date', 'validity_days' => $hari, 'valid_max' => $hari !== null ? $sampai : null, 'valid_until' => $hari !== null ? null : $sampai,
            'max_uses' => $angka('dipakai_berapa_kali'), 'once_per_month' => $ya('sebulan_sekali'), 'min_transaction' => $angka('min_transaksi'), 'max_discount' => $angka('maks_potongan'),
            'cs_commission' => $ya('komisi_cs'), 'affiliate_enabled' => $ya('ikut_kol'), 'affiliate_discount_type' => $dTipe, 'affiliate_discount_value' => $dNilai,
            'affiliate_commission_type' => $kTipe, 'affiliate_commission_value' => $kNilai, 'is_active' => $ya('aktif', true),
            'branch_scope' => $branchIds ? 'some' : 'all', 'branch_ids' => $branchIds, 'service_scope' => $treatment ? 'some' : 'all', 'services' => $layanan,
        ];
        try {
            $this->validated(Request::create('/', 'POST', $data));
        } catch (ValidationException $e) {
            $sudah = array_map(fn ($s) => strstr($s, ':', true), $salah);   // kolom yang sudah punya pesan lebih jelas tidak diulang
            foreach ($e->errors() as $k => $pesan) {
                $kolom = self::NAMA_KOLOM[explode('.', $k)[0]] ?? $k;
                if (! in_array($kolom, $sudah, true) && ! ($kolom === 'bisa_dipakai_sampai' && in_array('masa pakai', $sudah, true))) {
                    $salah[] = "$kolom: $pesan[0]";
                }
            }
        }

        return [
            'baris' => $no, 'nama' => $nama, 'jenis' => $jenis, 'tipe' => $tipe, 'nilai' => $nilai, 'treatment' => implode(', ', $treatment).($treatment && $durasi !== null ? " $durasi\"" : ''),
            'cabang' => $branchIds ? implode(', ', array_map(fn ($c) => $c->code, array_filter($cabang, fn ($c) => in_array((int) $c->id, $branchIds, true)))) : 'Semua',
            'harga' => $tipe === 'gift' ? $nilai : $data['sell_price'], 'kuota' => $data['quota'], 'mulai' => $data['sale_start_date'], 'akhir' => $data['sale_end_date'],
            'hari' => $hari, 'sampai' => $sampai, 'aktif' => $data['is_active'], 'salah' => array_values(array_unique($salah)), 'data' => $data,
        ];
    }
}
