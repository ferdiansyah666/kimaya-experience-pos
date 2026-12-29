<?php

namespace App\Http\Controllers;

use App\Support\Audit;
use App\Support\Cabang;
use App\Support\Jadwal;
use App\Support\Komisi;
use App\Support\Page;
use App\Support\Periode;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

// Menu Komisi, logika seperti Kimaya Reserve: satu laporan dua peran.
//  - Terapis: komisi layanan/produk (snapshot sale_items.commission_amount, terapis di baris).
//  - CS: komisi penjualan voucher, Magic Card, dan produk ber-aturan penerima CS (snapshot sale_items.cs_commission_amount, CS bertugas di sales.cs_id).
// Admin melihat semuanya + rincian, aturan, ekspor. CS hanya cabangnya dan hanya total komisi per orang (jumlah item dan omzet
// tidak dikirim supaya persen tidak bisa dihitung balik). Faktur void tidak dihitung. Mengubah aturan tidak mengubah transaksi lama.
// Koreksi komisi terapis per baris faktur ada di FakturController::koreksiKomisi.
class KomisiController extends Controller
{
    public function index(Request $request)
    {
        [$branches, $cabang] = Cabang::pilih($request);
        [$dari, $sampai] = $this->periode($request);
        $bind = $this->bind($cabang, $dari, $sampai);
        $peran = $this->peran($request);
        $rinci = $this->rinci($request);

        // satu baris per staf aktif peran ini di cabang + staf lain (mis. sudah nonaktif / pindah kategori) yang punya komisi di periode ini
        $semua = $peran === 'cs'
            ? DB::select("SELECT t.id, t.name, t.is_active, b.name AS branch,
                    CAST(COALESCE(x.voucher, 0) AS SIGNED) AS voucher, CAST(COALESCE(x.member, 0) AS SIGNED) AS member, CAST(COALESCE(x.omzet, 0) AS SIGNED) AS omzet, CAST(COALESCE(x.komisi, 0) AS SIGNED) AS komisi
                FROM therapists t JOIN branches b ON b.id = t.branch_id
                LEFT JOIN (SELECT s.cs_id, SUM(CASE WHEN i.item_type = 'voucher' THEN i.qty ELSE 0 END) AS voucher, SUM(CASE WHEN i.item_type = 'membership' THEN i.qty ELSE 0 END) AS member,
                        SUM(i.net_amount) AS omzet, SUM(i.cs_commission_amount) AS komisi {$this->dasarCs()} GROUP BY s.cs_id) x ON x.cs_id = t.id
                WHERE (t.branch_id = ? AND t.is_active = 1 AND t.category = 'cs') OR x.cs_id IS NOT NULL
                ORDER BY komisi DESC, t.name", [...$bind, $cabang])
            : DB::select("SELECT t.id, t.name, t.is_active, b.name AS branch,
                    CAST(COALESCE(x.treatment, 0) AS SIGNED) AS treatment, CAST(COALESCE(x.omzet, 0) AS SIGNED) AS omzet, CAST(COALESCE(x.komisi, 0) AS SIGNED) AS komisi
                FROM therapists t JOIN branches b ON b.id = t.branch_id
                LEFT JOIN (SELECT k.therapist_id, SUM(CASE WHEN i.item_type = 'service' THEN i.qty ELSE 0 END) AS treatment,
                        SUM(CASE WHEN k.commission_amount > 0 THEN i.net_amount ELSE 0 END) AS omzet, SUM(k.commission_amount) AS komisi {$this->dasar()} GROUP BY k.therapist_id) x ON x.therapist_id = t.id
                WHERE (t.branch_id = ? AND t.is_active = 1 AND t.category = 'terapis') OR x.therapist_id IS NOT NULL
                ORDER BY komisi DESC, t.name", [...$bind, $cabang]);

        $jumlah = fn (string $k) => (int) array_sum(array_column($semua, $k));
        $kpi = ['komisi' => $jumlah('komisi')];
        if ($rinci) {
            $kpi += $peran === 'cs'
                ? ['omzet' => $jumlah('omzet'), 'voucher' => $jumlah('voucher'), 'member' => $jumlah('member')]
                : ['omzet' => $jumlah('omzet'), 'treatment' => $jumlah('treatment'), 'aktif' => count(array_filter($semua, fn ($t) => $t->is_active))];
        } else {
            $semua = array_map(fn ($t) => (object) ['id' => $t->id, 'name' => $t->name, 'is_active' => $t->is_active, 'branch' => $t->branch, 'komisi' => $t->komisi], $semua);
        }

        $terpilih = $rinci ? (collect($semua)->firstWhere('id', (int) $request->query('staf')) ?? ($semua[0] ?? null)) : null;
        [$per, $halaman] = Page::ukuran(null, (int) $request->query('page', 1));
        $rincian = ['rows' => [], 'total' => 0, 'page' => 1, 'per' => 10];
        if ($terpilih) {
            $rincian = $peran === 'cs'
                ? Page::of('i.id, i.item_name, i.item_type, i.qty, i.net_amount, i.cs_commission_amount AS commission_amount, i.cs_commission_label AS commission_label, 0 AS commission_corrected, s.id AS sale_id, s.invoice_no, s.sold_at, c.name AS customer, c.phone',
                    $this->dasarCs().' AND s.cs_id = ?', [...$bind, $terpilih->id], 's.sold_at DESC, i.id DESC', (int) $request->query('dpage', 1), null, 'dpage')
                : Page::of('i.id, i.item_name, i.item_type, i.qty, i.net_amount, k.commission_amount, k.commission_label, k.commission_corrected, s.id AS sale_id, s.invoice_no, s.sold_at, c.name AS customer, c.phone',
                    $this->dasar().' AND k.therapist_id = ?', [...$bind, $terpilih->id], 's.sold_at DESC, i.id DESC', (int) $request->query('dpage', 1), null, 'dpage');
        }

        return Inertia::render('Komisi/Index', [
            'branches' => $branches, 'cabang' => $cabang, 'dari' => $dari, 'sampai' => $sampai, 'peran' => $peran, 'kpi' => $kpi,
            'staf' => ['rows' => array_slice($semua, ($halaman - 1) * $per, $per), 'total' => count($semua), 'page' => $halaman, 'per' => $per],
            'maks' => max([1, ...array_column($semua, 'komisi')]),   // panjang batang terpanjang = 100%
            'terpilih' => $terpilih, 'rincian' => $rincian,
        ]);
    }

    // CSV rincian per baris transaksi (pemisah titik koma + BOM supaya langsung terbaca di Excel Indonesia)
    public function ekspor(Request $request)
    {
        [, $cabang] = Cabang::pilih($request);
        [$dari, $sampai] = $this->periode($request);
        $peran = $this->peran($request);
        $baris = $peran === 'cs'
            ? DB::select("SELECT s.sold_at, s.invoice_no, t.name AS staf, i.item_name, i.item_type, i.qty, i.net_amount, i.cs_commission_label AS commission_label, i.cs_commission_amount AS commission_amount, 0 AS commission_corrected
                {$this->dasarCs()} AND i.cs_commission_amount > 0 ORDER BY t.name, s.sold_at, i.id", $this->bind($cabang, $dari, $sampai))
            : DB::select("SELECT s.sold_at, s.invoice_no, t.name AS staf, i.item_name, i.item_type, i.qty, i.net_amount, k.commission_label, k.commission_amount, k.commission_corrected
                {$this->dasar()} AND k.commission_amount > 0 ORDER BY t.name, s.sold_at, i.id", $this->bind($cabang, $dari, $sampai));
        $kode = DB::table('branches')->where('id', $cabang)->value('code');

        return response()->streamDownload(function () use ($baris, $peran) {
            $f = fopen('php://output', 'w');
            fwrite($f, "\xEF\xBB\xBF");
            fputcsv($f, ['Tanggal (WIB)', 'Invoice', $peran === 'cs' ? 'CS' : 'Terapis', 'Item', 'Jenis', 'Qty', 'Dasar', 'Aturan', 'Komisi', 'Dikoreksi'], ';');
            foreach ($baris as $r) {
                fputcsv($f, [Jadwal::wib($r->sold_at)->format('Y-m-d H:i'), $r->invoice_no, $r->staf, $r->item_name, $r->item_type, $r->qty, $r->net_amount, $r->commission_label ?? '', $r->commission_amount, $r->commission_corrected ? 'ya' : ''], ';');
            }
            fclose($f);
        }, "komisi-$peran-$kode-$dari-$sampai.csv", ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function aturan(Request $request)
    {
        $cari = trim((string) $request->query('q'));
        $q = "%$cari%";
        $dasar = "FROM (SELECT r.id, r.scope, r.recipient, r.therapist_id, r.item_id, r.type, r.value, r.note, r.is_active, t.name AS therapist,
                CASE r.scope WHEN 'service' THEN (SELECT CONCAT(v.name, ' - ', REPLACE(br.name, 'Kimaya Experience ', '')) FROM service_variants v JOIN services s ON s.id = v.service_id JOIN branches br ON br.id = s.branch_id WHERE v.id = r.item_id) WHEN 'product' THEN (SELECT p.name FROM products p WHERE p.id = r.item_id) END AS item_name
            FROM commission_rules r LEFT JOIN therapists t ON t.id = r.therapist_id) r WHERE (? = '' OR r.therapist LIKE ? OR r.item_name LIKE ? OR r.note LIKE ?)";

        $rules = Page::of('r.*', $dasar, [$cari, $q, $q, $q], 'r.is_active DESC, r.id', (int) $request->query('page', 1));
        foreach ($rules['rows'] as $r) {
            $r->skor = Komisi::skor($r);   // 3 terapis+item, 2 terapis, 1 item, 0 umum (badge Prioritas)
        }

        return Inertia::render('Komisi/Aturan', [
            'rules' => $rules, 'q' => (string) $request->query('q'),
            'total' => (int) DB::table('commission_rules')->count(),
            'terapis' => DB::select("SELECT t.id, t.name, b.name AS branch FROM therapists t JOIN branches b ON b.id = t.branch_id WHERE t.is_active = 1 AND t.category = 'terapis' ORDER BY b.name, t.name"),
            // layanan milik cabang: nama kelompok ikut nama cabang supaya layanan bernama sama tidak tercampur
            'varian' => DB::select("SELECT v.id, v.name, CONCAT(s.name, ' - ', REPLACE(b.name, 'Kimaya Experience ', '')) AS service FROM service_variants v JOIN services s ON s.id = v.service_id JOIN branches b ON b.id = s.branch_id ORDER BY b.name, s.name, v.duration_min"),
            'produk' => DB::select('SELECT id, name FROM products WHERE is_sellable = 1 ORDER BY name'),
        ]);
    }

    public function store(Request $request)
    {
        // produk: beberapa produk dicentang sekaligus (item_ids) = satu aturan per produk, semua atau tidak sama sekali
        $ids = $request->input('scope') === 'product' ? array_values(array_unique((array) $request->input('item_ids', []))) : [];
        DB::transaction(function () use ($request, $ids) {
            foreach ($ids ?: [$request->input('item_id')] as $item) {
                $d = $this->validated($request->merge(['item_id' => $item]));
                DB::insert('INSERT INTO commission_rules (scope, recipient, therapist_id, item_id, type, value, note, is_active, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, 1, NOW(), NOW())', [$d['scope'], $d['recipient'], $d['therapist_id'], $d['item_id'], $d['type'], $d['value'], $d['note']]);
                Audit::catat($request->user()->id, 'komisi.aturan_tambah', 'commission_rules', (int) DB::getPdo()->lastInsertId(), null, $d);
            }
        });

        return back();
    }

    // Aturan tidak dihapus (seperti Kimaya Reserve): dinonaktifkan supaya jejaknya tetap ada. Transaksi lama memakai snapshot.
    public function update(Request $request, int $id)
    {
        $lama = DB::table('commission_rules')->where('id', $id)->first();
        abort_unless($lama, 404);
        $d = $this->validated($request, $id);
        DB::update('UPDATE commission_rules SET scope = ?, recipient = ?, therapist_id = ?, item_id = ?, type = ?, value = ?, note = ?, is_active = ?, updated_at = NOW() WHERE id = ?', [$d['scope'], $d['recipient'], $d['therapist_id'], $d['item_id'], $d['type'], $d['value'], $d['note'], $d['is_active'], $id]);
        Audit::catat($request->user()->id, 'komisi.aturan_ubah', 'commission_rules', $id, (array) $lama, $d);

        return back();
    }

    // Komisi layanan per terapis di satu cabang. Isinya aturan berprioritas "terapis" di commission_rules, jadi sama dengan yang tampil di Aturan komisi.
    public function terapis(Request $request)
    {
        [$branches, $cabang] = Cabang::pilih($request);
        $umum = DB::selectOne("SELECT type, value FROM commission_rules WHERE scope = 'service' AND recipient = 'terapis' AND therapist_id IS NULL AND item_id IS NULL AND is_active = 1 ORDER BY id LIMIT 1");

        return Inertia::render('Komisi/Terapis', ['branches' => $branches, 'cabang' => $cabang, 'umum' => $umum, 'terapis' => $this->komisiTerapis($cabang)]);
    }

    // Simpan sekaligus: persen[id terapis] = angka, atau kosong = ikut aturan umum (aturan khususnya dinonaktifkan, tidak dihapus).
    // Hanya terapis aktif cabang itu yang diproses. Aturan nominal/unit tidak disentuh, diubah lewat Aturan komisi.
    public function simpanTerapis(Request $request)
    {
        $d = $request->validate(['cabang' => 'required|integer|exists:branches,id', 'persen' => 'required|array', 'persen.*' => 'nullable|integer|min:0|max:100']);
        DB::transaction(function () use ($request, $d) {
            DB::select('SELECT id FROM therapists WHERE branch_id = ? FOR UPDATE', [$d['cabang']]);   // klik ganda tidak membuat aturan dobel
            foreach ($this->komisiTerapis((int) $d['cabang']) as $t) {
                if (! array_key_exists($t->id, $d['persen']) || $t->type === 'fixed') {
                    continue;
                }
                $baru = $d['persen'][$t->id] === null ? null : (int) $d['persen'][$t->id];
                if ($baru === $t->value) {
                    continue;
                }
                if ($t->rule_id) {
                    DB::update('UPDATE commission_rules SET value = ?, is_active = ?, updated_at = NOW() WHERE id = ?', [$baru ?? $t->value, (int) ($baru !== null), $t->rule_id]);
                    Audit::catat($request->user()->id, 'komisi.aturan_ubah', 'commission_rules', $t->rule_id, ['value' => $t->value, 'is_active' => 1], ['value' => $baru ?? $t->value, 'is_active' => (int) ($baru !== null)]);
                } else {
                    $isi = ['scope' => 'service', 'recipient' => 'terapis', 'therapist_id' => $t->id, 'item_id' => null, 'type' => 'percent', 'value' => $baru];
                    $id = DB::table('commission_rules')->insertGetId($isi + ['is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);
                    Audit::catat($request->user()->id, 'komisi.aturan_tambah', 'commission_rules', $id, null, $isi);
                }
            }
        });

        return back();
    }

    // Terapis aktif satu cabang + aturan layanan khususnya (null = ikut umum). per_item = jumlah aturan terapis + item, yang menang atas persen ini.
    private function komisiTerapis(int $cabang): array
    {
        return DB::select("SELECT t.id, t.name, r.id AS rule_id, r.type, r.value,
                (SELECT COUNT(*) FROM commission_rules x WHERE x.therapist_id = t.id AND x.item_id IS NOT NULL AND x.scope = 'service' AND x.is_active = 1) AS per_item
            FROM therapists t LEFT JOIN commission_rules r ON r.therapist_id = t.id AND r.item_id IS NULL AND r.scope = 'service' AND r.recipient = 'terapis' AND r.is_active = 1
            WHERE t.branch_id = ? AND t.is_active = 1 AND t.category = 'terapis' ORDER BY t.name", [$cabang]);
    }

    private function validated(Request $request, ?int $id = null): array
    {
        $in = $request->validate([
            'scope' => 'required|in:service,product,membership,voucher',
            'recipient' => 'nullable|in:terapis,cs',
            'therapist_id' => 'nullable|integer|exists:therapists,id',
            'item_id' => 'nullable|integer',
            'type' => 'required|in:percent,fixed',
            'value' => 'required|integer|min:0|max:'.($request->input('type') === 'percent' ? 100 : 100000000),
            'note' => 'nullable|string|max:255',
            'is_active' => 'boolean',
        ]);
        // item_id = varian layanan atau produk. Voucher & Magic Card: satu aturan untuk CS bertugas, tanpa terapis/item
        $mc = in_array($in['scope'], ['membership', 'voucher'], true);
        $item = $mc ? null : ($in['item_id'] ?? null);
        if ($item && ! DB::table($in['scope'] === 'service' ? 'service_variants' : 'products')->where('id', $item)->exists()) {
            throw ValidationException::withMessages(['item_id' => 'Item tidak ditemukan.']);
        }
        // produk boleh dibayarkan ke CS bertugas (tanpa terapis); layanan selalu terapis
        $penerima = $mc || ($in['scope'] === 'product' && ($in['recipient'] ?? '') === 'cs') ? 'cs' : 'terapis';
        $terapis = $penerima === 'cs' ? null : ($in['therapist_id'] ?? null);
        $aktif = $id ? (int) ($in['is_active'] ?? 1) : 1;
        // dua aturan AKTIF dengan cakupan, (penerima produk), terapis, dan item sama akan rebutan, jadi ditolak
        if ($aktif && DB::selectOne("SELECT 1 AS x FROM commission_rules WHERE is_active = 1 AND scope = ? AND (scope <> 'product' OR recipient = ?) AND therapist_id <=> ? AND item_id <=> ? AND id <> ?", [$in['scope'], $penerima, $terapis, $item, (int) $id])) {
            $nama = $in['scope'] === 'product' && $item ? DB::table('products')->where('id', $item)->value('name').': ' : '';
            throw ValidationException::withMessages(['item_id' => ucfirst($nama.'sudah ada aturan aktif untuk kombinasi cakupan, penerima, terapis, dan item ini. Ubah atau nonaktifkan aturan yang lama.')]);
        }

        return ['scope' => $in['scope'], 'recipient' => $penerima, 'therapist_id' => $terapis, 'item_id' => $item, 'type' => $in['type'], 'value' => (int) $in['value'],
            'note' => trim((string) ($in['note'] ?? '')) ?: null, 'is_active' => $aktif];
    }

    private function peran(Request $request): string
    {
        return $request->query('peran') === 'cs' ? 'cs' : 'terapis';
    }

    private function rinci(Request $request): bool
    {
        return in_array($request->user()->role, config('permissions.abilities.komisi_rinci'), true);
    }

    private function periode(Request $request): array
    {
        return Periode::baca($request);
    }

    // [cabang, awal UTC, akhir UTC (eksklusif)]
    private function bind(int $cabang, string $dari, string $sampai): array
    {
        return [$cabang, Jadwal::rentang($dari)[0], Jadwal::rentang($sampai)[1]];
    }

    // Baris komisi terapis: faktur selesai (bukan void) di satu cabang dan periode, ada terapisnya, bukan penjualan voucher.
    // k = penerima komisi baris itu: terapis utama (kolom sale_items) + terapis tambahan (sale_item_therapists), satu baris per terapis.
    private function dasar(): string
    {
        return "FROM sale_items i JOIN sales s ON s.id = i.sale_id
            JOIN LATERAL (SELECT i.therapist_id, i.commission_amount, i.commission_label, i.commission_corrected
                UNION ALL SELECT x.therapist_id, x.commission_amount, x.commission_label, 0 FROM sale_item_therapists x WHERE x.sale_item_id = i.id) k ON TRUE
            JOIN therapists t ON t.id = k.therapist_id LEFT JOIN customers c ON c.id = s.customer_id
            WHERE s.status = 'completed' AND s.branch_id = ? AND s.sold_at >= ? AND s.sold_at < ? AND i.item_type <> 'voucher'";
    }

    // Baris komisi CS: penjualan voucher, Magic Card, dan produk yang komisinya ke CS, pada faktur selesai yang punya CS bertugas
    private function dasarCs(): string
    {
        return "FROM sale_items i JOIN sales s ON s.id = i.sale_id JOIN therapists t ON t.id = s.cs_id LEFT JOIN customers c ON c.id = s.customer_id
            WHERE s.status = 'completed' AND s.branch_id = ? AND s.sold_at >= ? AND s.sold_at < ? AND (i.item_type IN ('voucher', 'membership') OR i.cs_commission_amount > 0)";
    }
}
