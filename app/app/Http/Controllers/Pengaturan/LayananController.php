<?php

namespace App\Http\Controllers\Pengaturan;

use App\Http\Controllers\Controller;
use App\Support\Cabang;
use App\Support\Page;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

// Layanan milik satu cabang: tiap cabang punya daftar layanan, durasi (harga), dan bahannya sendiri. Dropdown cabang = ?cabang=.
class LayananController extends Controller
{
    public function index(Request $request)
    {
        [$branches, $cabang] = Cabang::pilih($request);
        $q = trim((string) $request->query('q', ''));
        $kat = (int) $request->query('kategori');   // 0 = semua kategori
        $list = Page::of(
            's.id, s.name, s.is_active, c.name AS category, (SELECT COUNT(*) FROM service_variants v WHERE v.service_id = s.id) AS variants',
            'FROM services s JOIN service_categories c ON c.id = s.category_id WHERE s.branch_id = ?'.($q === '' ? '' : ' AND s.name LIKE ?').($kat ? ' AND s.category_id = ?' : ''),
            [$cabang, ...($q === '' ? [] : ["%$q%"]), ...($kat ? [$kat] : [])], 's.is_active DESC, s.name', (int) $request->query('page', 1),
        );

        // layanan terpilih: ?id= bila milik cabang ini, kalau tidak yang pertama di daftar
        $id = (int) $request->query('id');
        if (! DB::table('services')->where(['id' => $id, 'branch_id' => $cabang])->exists()) {
            $id = $list['rows'][0]->id ?? 0;
        }
        $service = DB::selectOne('SELECT s.id, s.name, s.is_active, c.name AS category FROM services s JOIN service_categories c ON c.id = s.category_id WHERE s.id = ?', [$id]);

        $variants = ['rows' => [], 'total' => 0, 'page' => 1, 'per' => 5];
        $materials = ['rows' => [], 'total' => 0, 'page' => 1, 'per' => 10];
        if ($service) {
            $variants = Page::of('v.id, v.name, v.duration_min, v.base_price, v.is_active', 'FROM service_variants v WHERE v.service_id = ?', [$id], 'v.duration_min, v.id', (int) $request->query('vpage', 1), null, 'vpage');
            $materials = Page::of(
                'm.id, m.product_id, p.name AS product, p.sku, p.unit, m.qty, m.is_choice, m.choice_group',
                'FROM service_materials m JOIN products p ON p.id = m.product_id WHERE m.service_id = ?',
                [$id], 'm.is_choice, m.choice_group, p.name', (int) $request->query('rpage', 1), null, 'rpage',
            );
        }

        return Inertia::render('Pengaturan/Layanan', [
            'services' => $list,
            'service' => $service,
            'variants' => $variants,
            'materials' => $materials,
            // semua angka kelompok bahan pilihan yang sudah dipakai layanan ini (tidak kena paginasi materials)
            // semua bahan layanan (tidak dipaging): form tambah menandai produk yang sudah dipakai + daftar kelompok
            'bahanAda' => $service ? DB::select('SELECT product_id, is_choice, choice_group FROM service_materials WHERE service_id = ?', [$id]) : [],
            'products' => DB::select('SELECT id, sku, name, unit FROM products WHERE is_active = 1 ORDER BY name'),
            'branches' => $branches,
            'cabang' => $cabang,
            // jumlah layanan per cabang, untuk pilihan sumber "Salin dari cabang lain"
            'jumlah' => (object) DB::table('services')->groupBy('branch_id')->pluck(DB::raw('COUNT(*)'), 'branch_id')->map(fn ($n) => (int) $n)->all(),
            'categories' => DB::select('SELECT id, name FROM service_categories ORDER BY sort_order, name'),
            // kategori yang dipakai layanan cabang ini + jumlahnya, untuk filter di daftar kiri
            'kategoriCabang' => DB::select('SELECT c.id, c.name, COUNT(*) AS n FROM service_categories c JOIN services s ON s.category_id = c.id WHERE s.branch_id = ? GROUP BY c.id, c.name, c.sort_order ORDER BY c.sort_order, c.name', [$cabang]),
            'filter' => ['q' => $q, 'kategori' => $kat ?: null],
        ]);
    }

    public function store(Request $request)
    {
        // Satu form: nama + kategori, durasi & harga, bahan (kelompok 0 = tetap, 1..N = Bahan N), lalu dibuat di tiap cabang yang dicentang.
        $d = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'category' => 'required|string|max:255',
            'cabang' => 'required|array|min:1',
            'cabang.*' => ['integer', 'distinct', Rule::exists('branches', 'id')->where('kind', 'outlet')],
            'varian' => 'required|array|min:1|max:20',
            'varian.*.duration_min' => ['required', 'integer', 'min:5', 'max:600', 'distinct'],
            'varian.*.base_price' => 'required|integer|min:0|max:100000000',
            'bahan' => 'array|max:50',
            'bahan.*.product_id' => ['required', 'distinct', Rule::exists('products', 'id')->where('is_active', 1)],
            'bahan.*.qty' => 'required|integer|min:1|max:10000000',
            'bahan.*.group' => 'required|integer|min:0|max:20',
        ], ['cabang.required' => 'Pilih minimal satu cabang.', 'varian.*.duration_min.distinct' => 'Durasi tidak boleh kembar.', 'bahan.*.product_id.distinct' => 'Bahan tidak boleh kembar.', 'bahan.*.qty.required' => 'Isi qty tiap bahan.']);
        $name = trim($d['name']);
        foreach ($d['cabang'] as $b) {
            Cabang::izinkan($request, (int) $b);
        }
        $kembar = DB::table('services')->join('branches', 'branches.id', '=', 'services.branch_id')->whereIn('branch_id', $d['cabang'])->where('services.name', $name)->pluck('branches.name');
        if ($kembar->isNotEmpty()) {
            throw ValidationException::withMessages(['name' => 'Nama layanan ini sudah ada di: '.$kembar->implode(', ').'.']);
        }

        $kategori = $this->kategori(trim($d['category']));
        $pertama = DB::transaction(function () use ($d, $name, $kategori) {
            $ids = [];
            foreach ($d['cabang'] as $b) {
                $id = DB::table('services')->insertGetId(['branch_id' => $b, 'category_id' => $kategori, 'name' => $name, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);
                foreach ($d['varian'] as $v) {
                    DB::insert('INSERT INTO service_variants (service_id, name, duration_min, base_price, is_active, created_at, updated_at) VALUES (?, ?, ?, ?, 1, NOW(), NOW())', [$id, "$name {$v['duration_min']} menit", $v['duration_min'], $v['base_price']]);
                }
                foreach ($d['bahan'] ?? [] as $m) {
                    DB::insert('INSERT INTO service_materials (service_id, product_id, qty, is_choice, choice_group) VALUES (?, ?, ?, ?, ?)', [$id, $m['product_id'], $m['qty'], (int) ($m['group'] > 0), max(1, (int) $m['group'])]);
                }
                $ids[$b] = $id;
            }

            return [array_key_first($ids), reset($ids)];
        });

        // cabang pertama di daftar = cabang yang sedang dibuka (diurutkan di form)
        return redirect("/layanan?cabang={$pertama[0]}&id={$pertama[1]}");
    }

    public function update(Request $request, int $id)
    {
        $cabang = DB::table('services')->where('id', $id)->value('branch_id');
        abort_unless($cabang, 404);
        Cabang::izinkan($request, (int) $cabang);
        $d = $this->validatedService($request, (int) $cabang, $id);
        DB::transaction(function () use ($d, $id) {
            DB::update('UPDATE services SET category_id=?, name=?, is_active=?, updated_at=NOW() WHERE id=?', [$this->kategori($d['category']), $d['name'], $d['is_active'], $id]);
            DB::update("UPDATE service_variants SET name = CONCAT(?, ' ', duration_min, ' menit') WHERE service_id = ?", [$d['name'], $id]);   // nama durasi ikut nama layanan
        });

        return back();
    }

    public function storeVarian(Request $request, int $serviceId)
    {
        Cabang::izinkanLayanan($request, $serviceId);
        $d = $this->validatedVarian($request, $serviceId);
        DB::insert('INSERT INTO service_variants (service_id, name, duration_min, base_price, is_active, created_at, updated_at) VALUES (?, ?, ?, ?, ?, NOW(), NOW())', [$serviceId, $d['name'], $d['duration_min'], $d['base_price'], $d['is_active']]);

        return back();
    }

    public function updateVarian(Request $request, int $id)
    {
        $serviceId = DB::table('service_variants')->where('id', $id)->value('service_id');
        abort_unless($serviceId, 404);
        Cabang::izinkanLayanan($request, (int) $serviceId);
        $d = $this->validatedVarian($request, $serviceId, $id);
        DB::update('UPDATE service_variants SET name=?, duration_min=?, base_price=?, is_active=?, updated_at=NOW() WHERE id=?', [$d['name'], $d['duration_min'], $d['base_price'], $d['is_active'], $id]);

        return back();
    }

    public function destroyVarian(Request $request, int $id)
    {
        Cabang::izinkanLayanan($request, (int) DB::table('service_variants')->where('id', $id)->value('service_id'));
        // Varian yang sudah dipakai agenda/transaksi/paket ditolak foreign key: sarankan nonaktifkan.
        try {
            DB::delete('DELETE FROM service_variants WHERE id = ?', [$id]);
        } catch (QueryException) {
            return back()->withErrors(['hapus' => 'Durasi ini sudah dipakai (agenda, transaksi, atau paket), nonaktifkan saja.']);
        }

        return back();
    }

    // Salin layanan (durasi, harga, bahan) + paket dari cabang lain. Nama yang sudah ada di cabang tujuan dilewati, tidak ditimpa.
    public function salin(Request $request)
    {
        $ke = $this->cabang($request);
        Cabang::izinkan($request, $ke);
        $dari = (int) $request->validate(['dari' => ['required', 'integer', Rule::exists('branches', 'id')->where('kind', 'outlet'), Rule::notIn([$ke])]], ['dari.not_in' => 'Pilih cabang lain sebagai sumber.'])['dari'];

        $n = DB::transaction(function () use ($dari, $ke) {
            $ada = DB::table('services')->where('branch_id', $ke)->pluck('name')->map(fn ($s) => mb_strtolower($s))->all();
            $n = 0;
            foreach (DB::select('SELECT id, category_id, name, is_active FROM services WHERE branch_id = ? ORDER BY id', [$dari]) as $s) {
                if (in_array(mb_strtolower($s->name), $ada, true)) {
                    continue;
                }
                $this->salinLayanan($s, $ke);
                $n++;
            }

            // isi paket dipetakan lewat nama layanan + menit; paket yang isinya tidak ada di cabang tujuan dilewati
            $peta = collect(DB::select('SELECT LOWER(s.name) AS nama, v.duration_min, v.id FROM service_variants v JOIN services s ON s.id = v.service_id WHERE s.branch_id = ?', [$ke]))
                ->mapWithKeys(fn ($v) => ["{$v->nama}|{$v->duration_min}" => $v->id]);
            $paketAda = DB::table('service_packages')->where('branch_id', $ke)->pluck('name')->map(fn ($s) => mb_strtolower($s))->all();
            foreach (DB::select('SELECT id, name, is_active FROM service_packages WHERE branch_id = ? ORDER BY id', [$dari]) as $p) {
                $isi = DB::select('SELECT LOWER(s.name) AS nama, v.duration_min, i.product_id, i.price FROM service_package_items i JOIN service_variants v ON v.id = i.variant_id JOIN services s ON s.id = v.service_id WHERE i.package_id = ? ORDER BY i.id', [$p->id]);
                if (in_array(mb_strtolower($p->name), $paketAda, true) || collect($isi)->contains(fn ($i) => ! isset($peta["{$i->nama}|{$i->duration_min}"]))) {
                    continue;
                }
                $baru = DB::table('service_packages')->insertGetId(['branch_id' => $ke, 'name' => $p->name, 'is_active' => $p->is_active, 'created_at' => now(), 'updated_at' => now()]);
                foreach ($isi as $i) {
                    DB::table('service_package_items')->insert(['package_id' => $baru, 'variant_id' => $peta["{$i->nama}|{$i->duration_min}"], 'product_id' => $i->product_id, 'price' => $i->price]);
                }
                $n++;
            }

            return $n;
        });
        if (! $n) {
            throw ValidationException::withMessages(['dari' => 'Tidak ada yang disalin: semua layanan dan paket cabang itu sudah ada di sini.']);
        }

        return redirect("/layanan?cabang=$ke");
    }

    // Kirim SATU layanan (durasi, harga, bahan) ke beberapa cabang sekaligus. Cabang yang sudah punya nama sama dilewati.
    public function kirim(Request $request, int $id)
    {
        Cabang::izinkanLayanan($request, $id);
        $tujuan = array_unique($request->validate(['ke' => 'required|array|min:1', 'ke.*' => ['integer', Rule::exists('branches', 'id')->where('kind', 'outlet')]], ['ke.required' => 'Pilih minimal satu cabang.'])['ke']);
        foreach ($tujuan as $b) {
            Cabang::izinkan($request, (int) $b);
        }
        $s = DB::selectOne('SELECT id, branch_id, category_id, name, is_active FROM services WHERE id = ?', [$id]);

        $n = DB::transaction(function () use ($s, $tujuan) {
            $n = 0;
            foreach ($tujuan as $b) {
                if ((int) $b === (int) $s->branch_id || DB::table('services')->where(['branch_id' => $b, 'name' => $s->name])->exists()) {
                    continue;
                }
                $this->salinLayanan($s, (int) $b);
                $n++;
            }

            return $n;
        });
        if (! $n) {
            throw ValidationException::withMessages(['ke' => 'Tidak ada yang dikirim: cabang yang dipilih sudah punya layanan ini.']);
        }

        return back();
    }

    // Salin satu layanan beserta durasi dan bahannya ke cabang $ke; mengembalikan id layanan baru
    private function salinLayanan(object $s, int $ke): int
    {
        $baru = DB::table('services')->insertGetId(['branch_id' => $ke, 'category_id' => $s->category_id, 'name' => $s->name, 'is_active' => $s->is_active, 'created_at' => now(), 'updated_at' => now()]);
        DB::insert('INSERT INTO service_variants (service_id, name, duration_min, base_price, is_active, created_at, updated_at)
            SELECT ?, name, duration_min, base_price, is_active, NOW(), NOW() FROM service_variants WHERE service_id = ?', [$baru, $s->id]);
        DB::insert('INSERT INTO service_materials (service_id, product_id, qty, is_choice, choice_group) SELECT ?, product_id, qty, is_choice, choice_group FROM service_materials WHERE service_id = ?', [$baru, $s->id]);

        return $baru;
    }

    // Cabang tujuan dari isian form (bukan ?cabang=): harus outlet
    private function cabang(Request $request): int
    {
        return (int) $request->validate(['branch_id' => ['required', 'integer', Rule::exists('branches', 'id')->where('kind', 'outlet')]])['branch_id'];
    }

    // Kategori diketik bebas: pakai yang sudah ada (nama sama), kalau belum ada dibuat di urutan terakhir.
    private function kategori(string $name): int
    {
        $id = DB::table('service_categories')->where('name', $name)->value('id');
        if ($id) {
            return $id;
        }
        DB::insert('INSERT INTO service_categories (name, sort_order, created_at, updated_at) VALUES (?, (SELECT COALESCE(MAX(o.sort_order), 0) + 1 FROM service_categories o), NOW(), NOW())', [$name]);

        return (int) DB::getPdo()->lastInsertId();
    }

    private function validatedService(Request $request, int $cabang, ?int $id = null): array
    {
        $d = $request->validate([
            'name' => ['required', 'string', 'max:255', Rule::unique('services', 'name')->where('branch_id', $cabang)->ignore($id)],
            'category' => 'required|string|max:255',
            'is_active' => 'boolean',
        ], ['name.unique' => 'Nama layanan ini sudah ada di cabang ini.']);

        return ['name' => trim($d['name']), 'category' => trim($d['category']), 'is_active' => (int) ($d['is_active'] ?? 1)];
    }

    private function validatedVarian(Request $request, int $serviceId, ?int $id = null): array
    {
        $d = $request->validate([
            'duration_min' => ['required', 'integer', 'min:5', 'max:600', Rule::unique('service_variants', 'duration_min')->where('service_id', $serviceId)->ignore($id)],
            'base_price' => 'required|integer|min:0|max:100000000',
            'is_active' => 'boolean',
        ], ['duration_min.unique' => 'Durasi ini sudah ada di layanan ini.']);

        return [
            // nama tidak diisi user: dibentuk dari nama layanan + menit
            'name' => DB::table('services')->where('id', $serviceId)->value('name').' '.(int) $d['duration_min'].' menit', 'duration_min' => (int) $d['duration_min'], 'base_price' => (int) $d['base_price'],
            'is_active' => (int) ($d['is_active'] ?? 1),
        ];
    }
}
