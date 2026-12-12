<?php

namespace App\Http\Controllers;

use App\Support\Cabang;
use App\Support\Page;
use App\Support\Stok;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

// Menu Produk: daftar + stok per cabang, detail, restock. Admin mengelola produk; CS hanya restock di cabangnya; Owner melihat.
class ProdukController extends Controller
{
    private const SATUAN = ['pcs', 'lembar', 'pasang', 'sachet', 'botol', 'tube', 'pot', 'pack', 'box', 'ml', 'liter', 'gr', 'kg'];

    public function index(Request $request)
    {
        [$branches, $cabang] = $this->cabang($request);
        $status = in_array($request->query('status'), ['aman', 'menipis', 'habis', 'minus'], true) ? $request->query('status') : null;
        $jenis = in_array($request->query('jenis'), ['jual', 'bahan'], true) ? $request->query('jenis') : null;
        $q = trim((string) $request->query('q', ''));

        $where = ['1=1'];
        $bind = [$cabang];
        if ($q !== '') { $where[] = '(p.name LIKE ? OR p.sku LIKE ?)'; array_push($bind, "%$q%", "%$q%"); }
        if ($jenis) { $where[] = 'p.is_sellable = ?'; $bind[] = $jenis === 'jual' ? 1 : 0; }
        if ($status) { $where[] = Stok::STATUS.' = ?'; $bind[] = $status; }

        $from = 'FROM products p LEFT JOIN product_stocks ps ON ps.product_id = p.id AND ps.branch_id = ? WHERE '.implode(' AND ', $where);
        $produk = Page::of(
            'p.id, p.sku, p.name, p.unit, p.price, p.cost, p.min_stock, p.is_sellable, p.is_active, COALESCE(ps.qty, 0) AS qty, '.Stok::STATUS.' AS status',
            $from, $bind, "p.is_active DESC, FIELD(".Stok::STATUS.", 'minus', 'habis', 'menipis', 'aman'), p.name", (int) $request->query('page', 1),
        );

        // kartu ringkasan: produk aktif di cabang ini; nilai stok = stok positif x harga modal
        $k = DB::selectOne(
            "SELECT COUNT(*) AS total, COALESCE(SUM(is_sellable), 0) AS jual, COALESCE(SUM(status = 'menipis'), 0) AS menipis, COALESCE(SUM(status IN ('habis', 'minus')), 0) AS habis, COALESCE(SUM(GREATEST(qty, 0) * cost), 0) AS nilai
             FROM (SELECT p.is_sellable, p.cost, COALESCE(ps.qty, 0) AS qty, ".Stok::STATUS." AS status FROM products p LEFT JOIN product_stocks ps ON ps.product_id = p.id AND ps.branch_id = ? WHERE p.is_active = 1) t", [$cabang]);

        return Inertia::render('Produk/Index', [
            'products' => $produk,
            'stats' => ['total' => (int) $k->total, 'jual' => (int) $k->jual, 'bahan' => (int) $k->total - (int) $k->jual, 'menipis' => (int) $k->menipis, 'habis' => (int) $k->habis, 'nilai' => (int) $k->nilai],
            'branches' => $branches,
            'cabang' => $cabang,
            'filter' => ['q' => $q, 'jenis' => $jenis, 'status' => $status],
            'units' => self::SATUAN,
        ]);
    }

    public function show(Request $request, int $id)
    {
        [$branches, $cabang] = $this->cabang($request);
        $p = DB::selectOne('SELECT id, sku, name, unit, price, cost, min_stock, is_sellable, is_active FROM products WHERE id = ?', [$id]);
        abort_unless($p, 404);

        $ids = implode(',', array_map(fn ($b) => (int) $b->id, $branches)) ?: '0'; // CS hanya melihat cabangnya
        $stok = Page::of(
            'b.id, b.name, COALESCE(ps.qty, 0) AS qty, '.Stok::STATUS.' AS status',
            "FROM branches b JOIN products p ON p.id = ? LEFT JOIN product_stocks ps ON ps.branch_id = b.id AND ps.product_id = p.id WHERE b.id IN ($ids)",
            [$id], 'b.name', (int) $request->query('page', 1),
        );
        $gerak = Page::of(
            "m.id, m.type, m.qty, m.balance, m.created_at, COALESCE(u.name, 'Sistem') AS by_name",
            'FROM stock_movements m LEFT JOIN users u ON u.id = m.user_id WHERE m.product_id = ? AND m.branch_id = ?',
            [$id, $cabang], 'm.id DESC', (int) $request->query('mpage', 1), null, 'mpage',
        );

        return Inertia::render('Produk/Detail', [
            'product' => $p,
            'stock' => $stok,
            'movements' => $gerak,
            'total_stok' => (int) DB::selectOne("SELECT COALESCE(SUM(qty), 0) AS n FROM product_stocks WHERE product_id = ? AND branch_id IN ($ids)", [$id])->n,
            'status' => DB::selectOne('SELECT '.Stok::STATUS.' AS s FROM products p LEFT JOIN product_stocks ps ON ps.product_id = p.id AND ps.branch_id = ? WHERE p.id = ?', [$cabang, $id])->s,
            'branches' => $branches,
            'cabang' => $cabang,
            'units' => self::SATUAN,
        ]);
    }

    public function store(Request $request)
    {
        $d = $this->validated($request);
        DB::insert('INSERT INTO products (sku, name, unit, price, cost, is_sellable, min_stock, is_active, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())',
            [$d['sku'], $d['name'], $d['unit'], $d['price'], $d['cost'], $d['is_sellable'], $d['min_stock'], $d['is_active']]);

        return back();
    }

    public function update(Request $request, int $id)
    {
        $d = $this->validated($request, $id);
        abort_unless(DB::table('products')->where('id', $id)->exists(), 404);
        DB::update('UPDATE products SET sku=?, name=?, unit=?, price=?, cost=?, is_sellable=?, min_stock=?, is_active=?, updated_at=NOW() WHERE id=?',
            [$d['sku'], $d['name'], $d['unit'], $d['price'], $d['cost'], $d['is_sellable'], $d['min_stock'], $d['is_active'], $id]);

        return back();
    }

    public function destroy(int $id)
    {
        // Produk yang sudah punya riwayat stok / dipakai resep ditolak foreign key: sarankan nonaktifkan.
        try {
            DB::delete('DELETE FROM products WHERE id = ?', [$id]);
        } catch (QueryException) {
            return back()->withErrors(['hapus' => 'Produk ini sudah punya riwayat stok atau dipakai, nonaktifkan saja.']);
        }

        return redirect('/produk');
    }

    public function restockForm(Request $request)
    {
        [$branches, $cabang] = $this->cabang($request);

        return Inertia::render('Produk/Restock', [
            // semua produk aktif + stok di cabang terpilih; dicari di sisi browser (jumlahnya kecil)
            'products' => $this->produkAktif($cabang),
            'branches' => $branches,
            'cabang' => $cabang,
            'today' => CarbonImmutable::now('Asia/Jakarta')->toDateString(),
        ]);
    }

    public function restockStore(Request $request)
    {
        $hariIni = CarbonImmutable::now('Asia/Jakarta');
        $d = $request->validate([
            'tanggal' => 'required|date_format:Y-m-d|before_or_equal:'.$hariIni->toDateString(),
            'note' => 'nullable|string|max:255',
            'items' => 'required|array|min:1',
            'items.*.product_id' => ['required', 'distinct', Rule::exists('products', 'id')->where('is_active', 1)],
            'items.*.qty' => 'required|integer|min:1|max:10000000',
        ]);
        $cabang = $this->cabangTujuan($request);
        // tanggal pilihan + jam saat ini (WIB), disimpan UTC
        $when = CarbonImmutable::createFromFormat('Y-m-d', $d['tanggal'], 'Asia/Jakarta')->setTimeFrom($hariIni)->utc()->toDateTimeString();

        DB::transaction(function () use ($d, $cabang, $request, $when) {
            foreach ($d['items'] as $i) {
                Stok::ubah((int) $i['product_id'], $cabang, 'restock', (int) $i['qty'], $request->user()->id, trim((string) ($d['note'] ?? '')) ?: null, $when);
            }
        });

        return redirect("/produk?cabang=$cabang");
    }

    public function opnameForm(Request $request)
    {
        [$branches, $cabang] = $this->cabang($request);

        return Inertia::render('Produk/Opname', ['products' => $this->produkAktif($cabang), 'branches' => $branches, 'cabang' => $cabang]);
    }

    // Stok fisik hasil hitung menjadi stok baru; selisih terhadap stok SAAT INI dicatat sebagai pergerakan "opname".
    public function opnameStore(Request $request)
    {
        $d = $request->validate([
            'note' => 'nullable|string|max:255',
            'items' => 'required|array|min:1',
            'items.*.product_id' => ['required', 'distinct', Rule::exists('products', 'id')->where('is_active', 1)],
            'items.*.qty' => 'required|integer|min:0|max:100000000',
        ]);
        $cabang = $this->cabangTujuan($request);   // CS selalu cabangnya sendiri, isian branch_id diabaikan
        $note = trim((string) ($d['note'] ?? '')) ?: null;

        DB::transaction(function () use ($d, $cabang, $note, $request) {
            foreach ($d['items'] as $i) {
                $sekarang = (int) (DB::selectOne('SELECT qty FROM product_stocks WHERE product_id = ? AND branch_id = ? FOR UPDATE', [$i['product_id'], $cabang])?->qty ?? 0);
                $selisih = (int) $i['qty'] - $sekarang;
                if ($selisih !== 0) {
                    Stok::ubah((int) $i['product_id'], $cabang, 'opname', $selisih, $request->user()->id, $note);
                }
            }
        });

        return redirect("/produk/pergerakan?cabang=$cabang&jenis=opname");
    }

    // Log pergerakan stok semua produk di satu cabang.
    public function pergerakan(Request $request)
    {
        [$branches, $cabang] = $this->cabang($request);
        $jenis = in_array($request->query('jenis'), ['restock', 'sale', 'usage', 'void', 'adjust', 'opname'], true) ? $request->query('jenis') : null;
        $q = trim((string) $request->query('q', ''));

        $where = ['m.branch_id = ?'];
        $bind = [$cabang];
        if ($jenis) { $where[] = 'm.type = ?'; $bind[] = $jenis; }
        if ($q !== '') { $where[] = '(p.name LIKE ? OR p.sku LIKE ?)'; array_push($bind, "%$q%", "%$q%"); }

        return Inertia::render('Produk/Pergerakan', [
            'movements' => Page::of(
                "m.id, m.type, m.qty, m.balance, m.note, m.created_at, p.id AS product_id, p.name, p.sku, p.unit, COALESCE(u.name, 'Sistem') AS by_name",
                'FROM stock_movements m JOIN products p ON p.id = m.product_id LEFT JOIN users u ON u.id = m.user_id WHERE '.implode(' AND ', $where),
                $bind, 'm.id DESC', (int) $request->query('page', 1),
            ),
            'branches' => $branches,
            'cabang' => $cabang,
            'filter' => ['q' => $q, 'jenis' => $jenis],
        ]);
    }

    // Produk aktif + stok di cabang (untuk restock dan opname; dicari di sisi browser karena jumlahnya kecil)
    private function produkAktif(int $cabang): array
    {
        return DB::select('SELECT p.id, p.sku, p.name, p.unit, p.cost, COALESCE(ps.qty, 0) AS qty FROM products p LEFT JOIN product_stocks ps ON ps.product_id = p.id AND ps.branch_id = ? WHERE p.is_active = 1 ORDER BY p.name', [$cabang]);
    }

    // Daftar cabang yang boleh dilihat + cabang terpilih. CS terkunci ke cabangnya sendiri.
    private function cabang(Request $request): array
    {
        return Cabang::pilih($request);
    }

    // Cabang tujuan restock: CS selalu cabangnya sendiri (isian form diabaikan), Admin memilih.
    private function cabangTujuan(Request $request): int
    {
        if ($request->user()->role === 'cs') {
            return (int) $request->user()->branch_id;
        }
        $request->validate(['branch_id' => 'required|exists:branches,id']);

        return (int) $request->input('branch_id');
    }

    private function validated(Request $request, ?int $id = null): array
    {
        $d = $request->validate([
            'sku' => ['required', 'string', 'max:50', Rule::unique('products', 'sku')->ignore($id)],
            'name' => 'required|string|max:255',
            'unit' => ['required', Rule::in(self::SATUAN)],
            'is_sellable' => 'boolean',
            'price' => 'nullable|integer|min:0|max:100000000',
            'cost' => 'nullable|integer|min:0|max:100000000',   // kosong = 0 (mis. bahan gratisan)
            'min_stock' => 'nullable|integer|min:0|max:10000000',
            'is_active' => 'boolean',
        ]);
        $jual = (int) ($d['is_sellable'] ?? 1);
        if ($jual && ($d['price'] ?? '') === '') {
            throw ValidationException::withMessages(['price' => 'Harga jual wajib untuk produk jual.']);
        }

        return [
            'sku' => trim($d['sku']), 'name' => trim($d['name']), 'unit' => $d['unit'], 'is_sellable' => $jual,
            'price' => $jual ? (int) $d['price'] : null, // bahan treatment tidak punya harga jual
            'cost' => (int) ($d['cost'] ?? 0), 'min_stock' => ($d['min_stock'] ?? '') === '' ? null : (int) $d['min_stock'], // kosong = tidak dipantau
            'is_active' => (int) ($d['is_active'] ?? 1),
        ];
    }
}
