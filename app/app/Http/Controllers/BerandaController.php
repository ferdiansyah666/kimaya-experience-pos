<?php

namespace App\Http\Controllers;

use App\Support\Cabang;
use App\Support\Jadwal;
use App\Support\Member;
use App\Support\Periode;
use App\Support\Voucher;
use App\Support\Wa;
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
            'branches' => $request->user()->role === 'cs' ? DB::select('SELECT id, name FROM branches WHERE id = ?', [$cabang]) : DB::select('SELECT id, name FROM branches ORDER BY name'),
            'cabang' => $cabang, 'hari' => $n, 'dari' => $dari, 'sampai' => $hari,
            'kartu' => ['penjualan' => array_sum($jual), 'agenda' => array_sum($nilai), 'akan' => $ok + $batal, 'ok' => $ok, 'batal' => $batal],
            'seri' => $seri, 'akan' => $akan, 'ultah' => $request->user()->role === 'owner' ? [] : $this->ultah($cabang),
            'aktivitas' => DB::select("SELECT a.id, a.status, a.start_at, c.name AS customer,
                    (SELECT v.name FROM appointment_items i JOIN service_variants v ON v.id = i.variant_id WHERE i.appointment_id = a.id ORDER BY i.start_at, i.id LIMIT 1) AS layanan,
                    (SELECT t.name FROM appointment_items i JOIN therapists t ON t.id = i.therapist_id WHERE i.appointment_id = a.id ORDER BY i.start_at, i.id LIMIT 1) AS terapis,
                    (SELECT COUNT(*) - 1 FROM appointment_items i WHERE i.appointment_id = a.id) AS tambahan,
                    (SELECT CAST(SUM(v.base_price) AS SIGNED) FROM appointment_items i JOIN service_variants v ON v.id = i.variant_id WHERE i.appointment_id = a.id) AS nilai
                FROM appointments a JOIN customers c ON c.id = a.customer_id
                WHERE a.start_at >= ? AND a.start_at < ?$ca ORDER BY a.updated_at DESC, a.id DESC LIMIT 5", [$a, $b, ...$cb]),
            'layanan' => $this->teratas('service', $a, $b, $pa, $pb, $cabang),
            'produk' => $this->teratas('product', $a, $b, $pa, $pb, $cabang),
        ]);
    }

    // Member yang ulang tahun hari ini (WIB), per cabang customer (cabang kosong = semua; customer tanpa cabang hanya muncul di semua cabang).
    // Tiap baris membawa tautan wa.me dari template "ulang_tahun" yang mengajak klaim benefit; terkirim = jam WA ditekan, klaim = benefit tahun ini sudah dipakai.
    // Lahir 29 Feb dirayakan 28 Feb pada tahun bukan kabisat (sama dengan Member::jendela).
    private function ultah(?int $cabang): array
    {
        $h = Member::hariIni();
        $hari = $h->month === 2 && $h->day === 28 && ! $h->isLeapYear() ? [28, 29] : [$h->day];
        $rows = DB::select('SELECT c.id, c.name, c.phone, c.birth_date, c.branch_id, b.name AS cabang, w.sent_at,
                (SELECT COUNT(*) FROM birthday_claims k WHERE k.customer_id = c.id AND k.year = ?) AS klaim
            FROM customers c LEFT JOIN branches b ON b.id = c.branch_id LEFT JOIN birthday_wa_sent w ON w.customer_id = c.id AND w.year = ?
            WHERE c.member_id IS NOT NULL AND c.phone IS NOT NULL AND MONTH(c.birth_date) = ? AND DAY(c.birth_date) IN ('.implode(',', array_fill(0, count($hari), '?')).')'
            .($cabang ? ' AND c.branch_id = ?' : '').' ORDER BY c.name LIMIT 100', [$h->year, $h->year, $h->month, ...$hari, ...($cabang ? [$cabang] : [])]);

        $treatment = [];   // per cabang: treatment gratis ulang tahun, atau tulisan umum bila cabang belum mengaturnya
        return array_map(function ($c) use (&$treatment) {
            $treatment[$c->branch_id] ??= ($v = Member::hadiahUltah($c->branch_id ? (int) $c->branch_id : null))
                ? (($r = DB::selectOne('SELECT s.name, v.duration_min FROM service_variants v JOIN services s ON s.id = v.service_id WHERE v.id = ?', [$v])) ? "{$r->name} {$r->duration_min} menit" : 'treatment ulang tahun')
                : 'treatment ulang tahun';

            return [
                'id' => $c->id, 'nama' => $c->name, 'hp' => $c->phone, 'cabang' => $c->cabang, 'klaim' => (int) $c->klaim > 0,
                'terkirim' => $c->sent_at ? Jadwal::wib($c->sent_at)->format('H.i') : null,
                'wa' => Wa::url($c->phone, Wa::pesan('ulang_tahun', [
                    'nama' => $c->name, 'cabang' => $c->cabang ?? 'Kimaya Experience', 'treatment' => $treatment[$c->branch_id],
                    'berlaku' => Voucher::tgl(Member::jendela($c->birth_date)['until'] ?? null),
                ])),
            ];
        }, $rows);
    }

    // Dipanggil saat CS menekan Kirim WA: menandai member ini sudah diberi ucapan tahun ini (CS hanya member cabangnya)
    public function ultahTerkirim(Request $request, int $id)
    {
        $u = $request->user();
        $c = DB::selectOne('SELECT branch_id FROM customers WHERE id = ? AND member_id IS NOT NULL', [$id]);
        abort_unless($c && ($u->role !== 'cs' || (int) $c->branch_id === (int) $u->branch_id), 404);
        DB::insert('INSERT IGNORE INTO birthday_wa_sent (customer_id, year, sent_at, sent_by) VALUES (?, ?, NOW(), ?)', [$id, Member::hariIni()->year, $u->id]);

        return back();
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
