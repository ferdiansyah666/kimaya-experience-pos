<?php

namespace App\Http\Controllers;

use App\Support\Cabang;
use App\Support\Jadwal;
use App\Support\Laporan;
use App\Support\LaporanCtx;
use App\Support\Periode;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

// Analitik, tab Laporan: katalog laporan + kartu ringkasan (dibanding periode sebelumnya yang sama panjang), halaman laporan, dan ekspor CSV.
// CS selalu terkunci ke cabangnya; Admin dan Owner boleh memilih cabang atau semua cabang.
class AnalitikController extends Controller
{
    public function index(Request $request)
    {
        $ctx = $this->ctx($request, 'rentang');
        // periode pembanding: rentang yang sama panjang tepat sebelum rentang ini
        $hari = Carbon::parse($ctx->dari)->diffInDays(Carbon::parse($ctx->sampai)) + 1;
        $pDari = Carbon::parse($ctx->dari)->subDays($hari)->toDateString();
        $pSampai = Carbon::parse($ctx->dari)->subDay()->toDateString();
        $ini = $this->ringkas($ctx->cabang, ...Periode::utc($ctx->dari, $ctx->sampai));
        $lalu = $this->ringkas($ctx->cabang, ...Periode::utc($pDari, $pSampai));
        $pct = fn ($a, $b) => $b ? round(($a - $b) / $b * 100, 1) : null;

        return Inertia::render('Analitik/Index', [
            'branches' => $this->cabangPilihan($request), 'cabang' => $ctx->cabang, 'dari' => $ctx->dari, 'sampai' => $ctx->sampai,
            'kpi' => array_map(fn ($k) => ['nilai' => $ini[$k], 'pct' => $pct($ini[$k], $lalu[$k])], ['bersih' => 'bersih', 'faktur' => 'faktur', 'rata' => 'rata', 'agenda' => 'agenda', 'member' => 'member']),
            'katalog' => Laporan::katalog($request->user()->role),
        ]);
    }

    public function laporan(Request $request, string $key)
    {
        $r = $this->definisi($request, $key);
        $jenis = $r[3];
        $ctx = $this->ctx($request, $jenis);
        $halaman = [];
        foreach (range(0, 3) as $i) {
            $halaman[$i] = (int) $request->query("p$i", 1);
        }
        $d = Laporan::jalankan($key, $ctx, $halaman);

        return Inertia::render('Analitik/Laporan', [
            'kode' => $key, 'kategori' => $r[0], 'judul' => $r[1], 'jenis' => $jenis, 'ket' => Laporan::KET[$key] ?? '', 'tata' => $d['tata'] ?? null,
            'branches' => $this->cabangPilihan($request), 'cabang' => $ctx->cabang, 'dari' => $ctx->dari, 'sampai' => $ctx->sampai,
            'q' => $ctx->q, 'filter' => $ctx->filter, 'filterDef' => $d['filter'] ?? null,
            'kpi' => $d['kpi'], 'bagian' => $d['bagian'],
        ]);
    }

    // CSV semua baris; laporan dengan beberapa tabel ditulis berurutan dengan judul tiap tabel
    public function ekspor(Request $request, string $key)
    {
        $r = $this->definisi($request, $key);
        $ctx = $this->ctx($request, $r[3]);
        $d = Laporan::jalankan($key, $ctx, [], true);

        return response()->streamDownload(function () use ($d, $r) {
            $f = fopen('php://output', 'w');
            fwrite($f, "\xEF\xBB\xBF");
            $tulis = 0;
            foreach ($d['bagian'] as $b) {
                if (($b['tipe'] ?? '') === 'riwayat') {
                    continue;   // panel riwayat per member bukan bagian ekspor
                }
                $kolom = array_values(array_filter($b['kolom'], fn ($k) => ($k[2] ?? '') !== 'struk'));   // kolom tombol tidak ikut
                $tulis++ && fputcsv($f, [], ';');
                fputcsv($f, [$r[1].' - '.$b['judul']], ';');
                fputcsv($f, array_column($kolom, 1), ';');
                foreach ($b['data']['rows'] as $row) {
                    fputcsv($f, array_map(fn ($k) => $this->sel($row->{$k[0]} ?? '', $k[2] ?? 'txt'), $kolom), ';');
                }
            }
            fclose($f);
        }, "$key-{$ctx->dari}-{$ctx->sampai}.csv", ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    // Nilai sel untuk CSV: waktu UTC -> WIB, angka tanpa pemisah ribuan
    private function sel(mixed $v, string $fmt): mixed
    {
        if ($v === null) {
            return '';
        }

        return match ($fmt) {
            'tgl', 'tglp' => Jadwal::wib($v)->format('Y-m-d H:i'),
            'jam' => Jadwal::wib($v)->format('H:i'),
            // sama dengan hpTampil di layar; berspasi supaya Excel membacanya sebagai teks, bukan angka 6,28E+12
            'hp' => str_starts_with($v, '62') ? preg_replace('/^(\d{4})(\d{4})(\d+)$/', '$1 $2 $3', '0'.substr($v, 2)) : '+'.$v,
            default => $v,
        };
    }

    private function definisi(Request $request, string $key): array
    {
        $r = Laporan::KATALOG[$key] ?? null;
        abort_unless($r && ! isset($r[4]), 404);
        abort_unless(in_array($request->user()->role, $r[2], true), 403);

        return $r;
    }

    private function ctx(Request $request, string $jenis): LaporanCtx
    {
        $cabang = Cabang::filter($request);
        $hari = Jadwal::hariIni();
        [$dari, $sampai] = match ($jenis) {
            'hari' => [Periode::hari($request), Periode::hari($request)],
            'tanpa' => [$hari, $hari],
            default => Periode::baca($request),
        };
        [$a, $b] = Periode::utc($dari, $sampai);

        return new LaporanCtx($cabang, $dari, $sampai, $a, $b, trim((string) $request->query('q')), (string) $request->query('filter'), (int) $request->query('member'));
    }

    // Cabang yang boleh dipilih di layar (CS hanya cabangnya)
    private function cabangPilihan(Request $request): array
    {
        $u = $request->user();

        return Cabang::terkunci($u) ? DB::select('SELECT id, name FROM branches WHERE id = ?', [$u->branch_id]) : DB::select('SELECT id, name FROM branches ORDER BY name');
    }

    // Lima angka di kartu ringkasan katalog
    private function ringkas(?int $cabang, string $a, string $b): array
    {
        $cs = $cabang ? ' AND branch_id = ?' : '';
        $cb = $cabang ? [$cabang] : [];
        $s = DB::selectOne("SELECT COUNT(*) AS n, CAST(COALESCE(SUM(subtotal - discount_total), 0) AS SIGNED) AS bersih FROM sales WHERE status = 'completed' AND sold_at >= ? AND sold_at < ?$cs", [$a, $b, ...$cb]);
        $ag = DB::selectOne("SELECT COUNT(*) AS n FROM appointments WHERE status = 'done' AND start_at >= ? AND start_at < ?$cs", [$a, $b, ...$cb])->n;
        // member baru per cabang = cabang faktur Magic Card-nya
        $m = DB::selectOne('SELECT COUNT(*) AS n FROM customers c LEFT JOIN sales ms ON ms.id = c.member_sale_id WHERE c.member_since >= ? AND c.member_since < ?'.($cabang ? ' AND ms.branch_id = ?' : ''), [$a, $b, ...$cb])->n;

        return ['bersih' => (int) $s->bersih, 'faktur' => (int) $s->n, 'rata' => $s->n ? intdiv($s->bersih, $s->n) : 0, 'agenda' => (int) $ag, 'member' => (int) $m];
    }
}
