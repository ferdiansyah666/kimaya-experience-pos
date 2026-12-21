<?php

namespace App\Http\Controllers;

use App\Support\Audit;
use App\Support\Cabang;
use App\Support\Jadwal;
use App\Support\Settlement;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

// Analitik, tab Settlement: CS mencocokkan total sistem per metode dengan total aktual (mesin EDC, dashboard QRIS, mutasi, laci)
// per tanggal transaksi. Setelah disimpan pembayaran tanggal itu terkunci (sale_payments.settlement_id). Admin dan Owner hanya memantau. Pesanan Toko Online ikut cabang pemiliknya, jadi masuk settlement cabang itu.
class SettlementController extends Controller
{
    public function index(Request $request)
    {
        [$branches, $cabang] = Cabang::pilih($request);
        $belum = Settlement::belum($cabang);
        $tgl = collect($belum)->pluck('tgl')->contains($request->query('tgl')) ? $request->query('tgl') : ($belum[0]->tgl ?? null);

        return Inertia::render('Analitik/Settlement', [
            'branches' => $branches, 'cabang' => $cabang, 'belum' => $belum, 'tgl' => $tgl, 'bisaSimpan' => $request->user()->role === 'cs',
            // acuan saja (bukan total aktual): uang masuk rekening hari itu untuk pesanan online cabang ini menurut Moota; null bila tidak ada
            'moota' => $tgl ? $this->moota($cabang, $tgl) : null,
            'rekap' => $tgl ? Settlement::rekap($cabang, $tgl) : null,
            'sudah' => DB::select('SELECT id, business_date FROM settlements WHERE branch_id = ? ORDER BY business_date DESC LIMIT 10', [$cabang]),
        ]);
    }

    // Total sistem dihitung ulang di server; yang dipercaya dari browser hanya total aktual dan catatan.
    public function simpan(Request $request)
    {
        $d = $request->validate([
            'tgl' => 'required|date_format:Y-m-d', 'lines' => 'required|array', 'lines.*.actual' => 'required|integer|min:0|max:100000000000', 'lines.*.note' => 'nullable|string|max:255',
        ]);
        $u = $request->user();
        $cabang = (int) $u->branch_id;   // CS menyimpan cabangnya sendiri (rute settlement_simpan hanya untuk CS)

        DB::transaction(function () use ($d, $u, $cabang) {
            DB::selectOne('SELECT id FROM branches WHERE id = ? FOR UPDATE', [$cabang]);   // dua klik tidak membuat dua settlement
            if ($d['tgl'] > Jadwal::hariIni()) {
                throw ValidationException::withMessages(['tgl' => 'Tanggal ini belum terjadi.']);
            }
            if (DB::selectOne('SELECT 1 AS x FROM settlements WHERE branch_id = ? AND business_date = ?', [$cabang, $d['tgl']])) {
                throw ValidationException::withMessages(['tgl' => 'Tanggal ini sudah di-settle.']);
            }
            $r = Settlement::rekap($cabang, $d['tgl']);
            if (! $r['ringkasan']['faktur']) {
                throw ValidationException::withMessages(['tgl' => 'Tidak ada transaksi pada tanggal ini.']);
            }

            $baris = [];
            foreach ($r['uang'] as $m) {
                $in = $d['lines'][$m['id']] ?? null;
                if ($in === null) {
                    throw ValidationException::withMessages(['lines' => "Isi total aktual {$m['name']}."]);
                }
                $catatan = trim((string) ($in['note'] ?? ''));
                if ((int) $in['actual'] !== $m['total'] && mb_strlen($catatan) < 3) {
                    throw ValidationException::withMessages(["lines.{$m['id']}.note" => 'Ada selisih, isi catatan penyebabnya.']);
                }
                $baris[] = [$m['id'], $m['n'], $m['total'], (int) $in['actual'], $catatan ?: null];
            }
            foreach ($r['info'] as $m) {
                $baris[] = [$m['id'], $m['n'], $m['total'], null, null];
            }

            DB::insert('INSERT INTO settlements (branch_id, business_date, settled_by, settled_at) VALUES (?, ?, ?, ?)', [$cabang, $d['tgl'], $u->id, now()->toDateTimeString()]);
            $id = (int) DB::getPdo()->lastInsertId();
            foreach ($baris as $b) {
                DB::insert('INSERT INTO settlement_lines (settlement_id, payment_method_id, tx_count, system_total, actual_total, note) VALUES (?, ?, ?, ?, ?, ?)', [$id, ...$b]);
            }
            [$a, $z] = Jadwal::rentang($d['tgl']);
            DB::update("UPDATE sale_payments p JOIN sales s ON s.id = p.sale_id SET p.settlement_id = ? WHERE s.status = 'completed' AND s.origin = 'pos' AND s.branch_id = ? AND s.sold_at >= ? AND s.sold_at < ? AND p.settlement_id IS NULL", [$id, $cabang, $a, $z]);
            Audit::catat($u->id, 'settlement.simpan', 'settlements', $id, null, ['tanggal' => $d['tgl'], 'selisih' => array_sum(array_map(fn ($b) => $b[3] === null ? 0 : $b[3] - $b[2], $baris))]);
        });

        return redirect('/analitik/settlement');
    }

    // Uang masuk rekening untuk pesanan online cabang ini pada tanggal itu (mutasi yang sudah dicocokkan ke pesanan)
    private function moota(int $cabang, string $tgl): ?int
    {
        $n = DB::selectOne("SELECT COUNT(*) AS n, COALESCE(SUM(m.amount), 0) AS total FROM moota_mutations m JOIN shop_orders o ON o.id = m.order_id
            WHERE o.branch_id = ? AND m.business_date = ? AND m.status != 'ignored'", [$cabang, $tgl]);

        return $n->n ? (int) $n->total : null;
    }

    // Detail settlement yang sudah disimpan (juga untuk dicetak)
    public function show(Request $request, int $id)
    {
        $s = $this->ambil($request, $id);
        $lines = DB::select('SELECT l.*, m.name, m.type FROM settlement_lines l JOIN payment_methods m ON m.id = l.payment_method_id WHERE l.settlement_id = ? ORDER BY FIELD(m.type, \'cash\', \'qris\', \'edc\', \'transfer\', \'voucher\', \'point\'), m.name', [$id]);
        [$a, $z] = Jadwal::rentang($s->business_date);

        return Inertia::render('Analitik/SettlementShow', [
            's' => $s, 'lines' => $lines, 'ringkasan' => Settlement::rekap((int) $s->branch_id, $s->business_date)['ringkasan'],
            'cetak' => now(Jadwal::TZ)->format('Y-m-d H:i:s'),
            // pembayaran yang masuk setelah settlement disimpan tidak ikut terkunci
            'susulan' => DB::selectOne("SELECT COUNT(*) AS n, CAST(COALESCE(SUM(p.amount), 0) AS SIGNED) AS total FROM sale_payments p JOIN sales s ON s.id = p.sale_id
                WHERE s.status = 'completed' AND s.origin = 'pos' AND s.branch_id = ? AND s.sold_at >= ? AND s.sold_at < ? AND p.settlement_id IS NULL", [$s->branch_id, $a, $z]),
        ]);
    }

    public function ekspor(Request $request, int $id)
    {
        $s = $this->ambil($request, $id);
        $lines = DB::select("SELECT m.name, l.tx_count, l.system_total, l.actual_total, l.note FROM settlement_lines l JOIN payment_methods m ON m.id = l.payment_method_id WHERE l.settlement_id = ? ORDER BY l.id", [$id]);

        return response()->streamDownload(function () use ($lines) {
            $f = fopen('php://output', 'w');
            fwrite($f, "\xEF\xBB\xBF");
            fputcsv($f, ['Metode', 'Transaksi', 'Total sistem', 'Total aktual', 'Selisih', 'Catatan'], ';');
            foreach ($lines as $l) {
                fputcsv($f, [$l->name, $l->tx_count, $l->system_total, $l->actual_total ?? '', $l->actual_total === null ? '' : $l->actual_total - $l->system_total, $l->note ?? ''], ';');
            }
            fclose($f);
        }, "settlement-{$s->code}-{$s->business_date}.csv", ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    // Semua riwayat settlement satu cabang dalam satu CSV, satu baris per metode (seperti Unduh CSV Kimaya Reserve). CS terkunci cabangnya lewat Cabang::pilih.
    public function eksporSemua(Request $request)
    {
        [, $cabang] = Cabang::pilih($request);
        $rows = DB::select("SELECT s.settled_at, u.name AS cs, b.name AS cabang, s.business_date, m.name AS metode, m.type, l.tx_count, l.system_total, l.actual_total, COALESCE(l.note, s.note) AS note
            FROM settlement_lines l JOIN settlements s ON s.id = l.settlement_id JOIN payment_methods m ON m.id = l.payment_method_id JOIN branches b ON b.id = s.branch_id JOIN users u ON u.id = s.settled_by
            WHERE s.branch_id = ? ORDER BY s.business_date DESC, l.id", [$cabang]);
        $kode = DB::table('branches')->where('id', $cabang)->value('code');

        return response()->streamDownload(function () use ($rows) {
            $f = fopen('php://output', 'w');
            fwrite($f, "\xEF\xBB\xBF");
            fputcsv($f, ['Disimpan', 'CS', 'Cabang', 'Tanggal transaksi', 'Metode', 'Jumlah transaksi', 'Total sistem', 'Total aktual', 'Selisih', 'Catatan'], ';');
            foreach ($rows as $r) {
                fputcsv($f, [Jadwal::wib($r->settled_at)->format('Y-m-d H:i'), $r->cs, $r->cabang, $r->business_date, $r->type === 'voucher' ? 'Voucher Redemption' : $r->metode, $r->tx_count,
                    $r->system_total, $r->actual_total ?? '', $r->actual_total === null ? '' : $r->actual_total - $r->system_total, $r->note ?? ''], ';');
            }
            fclose($f);
        }, "settlement-$kode-".Jadwal::hariIni().'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    // CS hanya settlement cabangnya (404 selain itu)
    private function ambil(Request $request, int $id): object
    {
        $u = $request->user();
        $s = DB::selectOne('SELECT s.*, b.name AS branch, b.code, u.name AS by_name FROM settlements s JOIN branches b ON b.id = s.branch_id JOIN users u ON u.id = s.settled_by WHERE s.id = ?', [$id]);
        abort_unless($s && (! Cabang::terkunci($u) || (int) $s->branch_id === (int) $u->branch_id), 404);

        return $s;
    }
}
