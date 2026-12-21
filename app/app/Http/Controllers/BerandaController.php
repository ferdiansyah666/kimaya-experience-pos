<?php

namespace App\Http\Controllers;

use App\Support\Cabang;
use App\Support\Jadwal;
use App\Support\Periode;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

// Beranda (PRD M11): ringkasan penjualan dan agenda satu cabang atau semua cabang, rentang 7/14/30 hari terakhir atau rentang tanggal bebas.
// Penjualan = penjualan bersih faktur selesai + faktur belum lunas (status unpaid, hanya riwayat Zenwel), sama dengan dashboard Zenwel
// yang menghitung faktur sejak dibuat; void tidak dihitung. Nilai agenda = harga layanan (harga cabang, kalau tidak ada harga dasar)
// semua agenda yang tidak batal/tidak datang. Hari = tanggal WIB.
class BerandaController extends Controller
{
    public function index(Request $request)
    {
        $cabang = Cabang::filter($request);
        $hariIni = Jadwal::hariIni();
        if ($request->filled('dari')) {
            // rentang bebas (?dari=&sampai=); hari = 0 menandai mode ini di UI. Maks 366 hari supaya grafik harian tetap ringan.
            [$dari, $hari] = Periode::baca($request);
            $dari = max($dari, Carbon::parse($hari)->subDays(365)->toDateString());
            $n = 0;
        } else {
            $n = in_array((int) $request->query('hari'), [7, 14, 30], true) ? (int) $request->query('hari') : 7;
            $hari = $hariIni;
            $dari = Carbon::parse($hari)->subDays($n - 1)->toDateString();
        }
        $panjang = (int) Carbon::parse($dari)->diffInDays(Carbon::parse($hari)) + 1;
        $pDari = Carbon::parse($dari)->subDays($panjang)->toDateString();
        [$a, $b] = Periode::utc($dari, $hari);
        [$pa, $pb] = Periode::utc($pDari, Carbon::parse($dari)->subDay()->toDateString());
        // 7 hari ke depan, mulai hari ini (tidak ikut rentang yang dipilih). Dihitung per pelanggan per hari (satu kunjungan, walau beberapa layanan/baris),
        // sama dengan dashboard Zenwel yang menghitung kunjungan, bukan baris layanan
        [$fa, $fb] = Periode::utc($hariIni, Carbon::parse($hariIni)->addDays(6)->toDateString());

        $cs = $cabang ? ' AND s.branch_id = ?' : '';
        $ca = $cabang ? ' AND a.branch_id = ?' : '';
        $cb = $cabang ? [$cabang] : [];
        $tgl = fn (string $kolom) => "DATE(DATE_ADD($kolom, INTERVAL 7 HOUR))";

        $jual = array_column(DB::select("SELECT {$tgl('s.sold_at')} AS d, CAST(SUM(s.subtotal - s.discount_total) AS SIGNED) AS v FROM sales s WHERE s.status IN ('completed', 'unpaid') AND s.sold_at >= ? AND s.sold_at < ?$cs GROUP BY d", [$a, $b, ...$cb]), 'v', 'd');
        $nilai = array_column(DB::select("SELECT {$tgl('a.start_at')} AS d, CAST(SUM(v.base_price) AS SIGNED) AS v FROM appointments a JOIN appointment_items i ON i.appointment_id = a.id JOIN service_variants v ON v.id = i.variant_id WHERE a.status NOT IN ('cancelled', 'no_show') AND a.start_at >= ? AND a.start_at < ?$ca GROUP BY d", [$a, $b, ...$cb]), 'v', 'd');
        $depan = array_column(DB::select("SELECT {$tgl('a.start_at')} AS d, COUNT(DISTINCT CASE WHEN a.status <> 'cancelled' THEN a.customer_id END) AS ok, COUNT(DISTINCT CASE WHEN a.status = 'cancelled' THEN a.customer_id END) AS batal FROM appointments a WHERE a.start_at >= ? AND a.start_at < ?$ca GROUP BY d", [$fa, $fb, ...$cb]), null, 'd');

        $seri = [];
        for ($t = Carbon::parse($dari); $t->toDateString() <= $hari; $t->addDay()) {
            $d = $t->toDateString();
            $seri[] = ['tgl' => $d, 'penjualan' => (int) ($jual[$d] ?? 0), 'agenda' => (int) ($nilai[$d] ?? 0)];
        }
        $akan = [];
        for ($t = Carbon::parse($hariIni), $i = 0; $i < 7; $i++, $t->addDay()) {
            $d = $t->toDateString();
            $akan[] = ['tgl' => $d, 'ok' => (int) ($depan[$d]->ok ?? 0), 'batal' => (int) ($depan[$d]->batal ?? 0)];
        }
        $ok = array_sum(array_column($akan, 'ok'));
        $batal = array_sum(array_column($akan, 'batal'));

        return Inertia::render('Beranda', [
            'branches' => Cabang::terkunci($request->user()) ? DB::select('SELECT id, name FROM branches WHERE id = ?', [$cabang]) : DB::select('SELECT id, name FROM branches ORDER BY name'),
            'cabang' => $cabang, 'hari' => $n, 'dari' => $dari, 'sampai' => $hari,
            'kartu' => ['penjualan' => array_sum($jual), 'agenda' => array_sum($nilai), 'akan' => $ok + $batal, 'ok' => $ok, 'batal' => $batal],
            'seri' => $seri, 'akan' => $akan,
            'aktivitas' => DB::select("SELECT a.id, a.status, a.start_at, c.name AS customer,
                    (SELECT v.name FROM appointment_items i JOIN service_variants v ON v.id = i.variant_id WHERE i.appointment_id = a.id ORDER BY i.start_at, i.id LIMIT 1) AS layanan,
                    (SELECT GROUP_CONCAT(t.name ORDER BY t.id = f.therapist_id DESC, t.name SEPARATOR ', ') FROM (SELECT id, therapist_id FROM appointment_items WHERE appointment_id = a.id ORDER BY start_at, id LIMIT 1) f
                        JOIN therapists t ON t.id = f.therapist_id OR t.id IN (SELECT x.therapist_id FROM appointment_item_therapists x WHERE x.item_id = f.id)) AS terapis,
                    (SELECT COUNT(*) - 1 FROM appointment_items i WHERE i.appointment_id = a.id) AS tambahan,
                    (SELECT CAST(SUM(v.base_price) AS SIGNED) FROM appointment_items i JOIN service_variants v ON v.id = i.variant_id WHERE i.appointment_id = a.id) AS nilai
                FROM appointments a JOIN customers c ON c.id = a.customer_id
                WHERE a.start_at >= ? AND a.start_at < ?$ca ORDER BY a.updated_at DESC, a.id DESC LIMIT 5", [$a, $b, ...$cb]),
            'layanan' => $this->teratas('service', $a, $b, $pa, $pb, $cabang),
            'produk' => $this->teratas('product', $a, $b, $pa, $pb, $cabang),
        ]);
    }

    // 5 item terlaris (jumlah terjual) + arah dibanding periode sebelumnya yang sama panjang: naik 1, turun -1, sama 0
    private function teratas(string $tipe, string $a, string $b, string $pa, string $pb, ?int $cabang): array
    {
        $cs = $cabang ? ' AND s.branch_id = ?' : '';
        $cb = $cabang ? [$cabang] : [];
        $sql = "SELECT i.item_name AS nama, CAST(SUM(i.qty) AS SIGNED) AS n FROM sale_items i JOIN sales s ON s.id = i.sale_id WHERE s.status = 'completed' AND i.item_type = ? AND s.sold_at >= ? AND s.sold_at < ?$cs GROUP BY i.item_name";
        $lalu = array_column(DB::select($sql, [$tipe, $pa, $pb, ...$cb]), 'n', 'nama');
        $rows = DB::select("$sql ORDER BY n DESC, nama LIMIT 5", [$tipe, $a, $b, ...$cb]);

        return array_map(fn ($r) => ['nama' => $r->nama, 'n' => $r->n, 'arah' => $r->n <=> ($lalu[$r->nama] ?? 0)], $rows);
    }
}
