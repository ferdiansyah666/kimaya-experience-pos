<?php

namespace App\Http\Controllers;

use App\Support\Audit;
use App\Support\Jadwal;
use App\Support\Page;
use App\Support\Phone;
use App\Support\Circle;
use App\Support\Komisi;
use App\Support\Voucher;
use App\Support\Wa;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

// Menu Voucher: template (Admin kelola, Owner lihat), daftar kode, Cek Voucher (semua role). Aturan pakai di kasir ada di Support\Voucher.
class VoucherController extends Controller
{
    public function index(Request $request)
    {
        return redirect(in_array($request->user()->role, config('permissions.abilities.voucher_lihat'), true) ? '/voucher/template' : '/voucher/cek');
    }

    // ---------------------------------------------------------------- tab Template

    public function template(Request $request)
    {
        $tipe = in_array($request->query('tipe'), ['nominal', 'percent', 'free_treatment', 'gift', 'compliment'], true) ? $request->query('tipe') : null;
        $q = trim((string) $request->query('q', ''));
        $where = ['1=1'];
        $bind = [];
        if ($tipe === 'compliment') { $where[] = 'is_compliment = 1'; } elseif ($tipe) { $where[] = 'type = ? AND is_compliment = 0'; $bind[] = $tipe; }
        $jenis = in_array($request->query('jenis'), ['sold', 'link', 'personal'], true) ? $request->query('jenis') : null;
        if ($jenis) { $where[] = 'kind = ? AND is_compliment = 0'; $bind[] = $jenis; }
        if ($q !== '') { $where[] = 'name LIKE ?'; $bind[] = "%$q%"; }
        $kategori = trim((string) $request->query('kategori', ''));
        if ($kategori !== '') { $where[] = 'category = ?'; $bind[] = $kategori; }
        // status: nonaktif dimatikan Admin; kedaluwarsa = masih aktif tapi masa pakai atau masa jual/klaimnya sudah lewat
        $hari = Voucher::hariIni();
        $status = in_array($request->query('status'), ['aktif', 'nonaktif', 'kedaluwarsa'], true) ? $request->query('status') : null;
        $lewat = "(COALESCE(valid_until, '9999-12-31') < '$hari' OR COALESCE(sale_end_date, '9999-12-31') < '$hari')";
        if ($status) { $where[] = ['aktif' => "is_active = 1 AND NOT $lewat", 'nonaktif' => 'is_active = 0', 'kedaluwarsa' => "is_active = 1 AND $lewat"][$status]; }

        $data = Page::of($this->kolomTemplate(), 'FROM voucher_templates WHERE '.implode(' AND ', $where), $bind, 'id', (int) $request->query('page', 1));
        $data['rows'] = array_map(fn ($t) => $this->barisTemplate($t), $data['rows']);

        $bulan = now(Jadwal::TZ)->startOfMonth()->utc()->toDateTimeString();
        $n = DB::selectOne('SELECT COUNT(*) AS semua, COALESCE(SUM(is_active), 0) AS aktif FROM voucher_templates');
        $pakai = DB::selectOne("SELECT COUNT(*) AS n, CAST(COALESCE(SUM(p.amount), 0) AS SIGNED) AS potongan FROM sale_payments p JOIN sales s ON s.id = p.sale_id WHERE p.voucher_code_id IS NOT NULL AND s.status = 'completed' AND s.sold_at >= ?", [$bulan]);

        return Inertia::render('Voucher/Template', [
            'templates' => $data, 'filter' => ['q' => $q, 'tipe' => $tipe, 'jenis' => $jenis, 'kategori' => $kategori, 'status' => $status],
            'kategoris' => $this->kategoris(),
            'stats' => [
                'aktif' => (int) $n->aktif, 'semua' => (int) $n->semua,
                'kodeAktif' => (int) DB::selectOne("SELECT COUNT(*) AS n FROM voucher_codes WHERE status = 'active' AND expires_on >= ?", [$hari])->n,
                'pakaiBulan' => (int) $pakai->n, 'potonganBulan' => (int) $pakai->potongan,
                'belumTerpakai' => (int) DB::selectOne("SELECT COALESCE(SUM(COALESCE(balance, price)), 0) AS s FROM voucher_codes WHERE source = 'sold' AND status = 'active' AND expires_on >= ?", [$hari])->s,
            ],
            'aktif' => $this->templateAktif(),
        ]);
    }

    // Detail satu voucher: seluruh isinya, semua pemilik kode, dan riwayat pemakaiannya
    public function detailTemplate(Request $request, int $id)
    {
        $t = DB::selectOne('SELECT '.$this->kolomTemplate().' FROM voucher_templates WHERE id = ?', [$id]);
        abort_unless($t, 404);
        $q = trim((string) $request->query('q', ''));
        $where = ['c.template_id = ?'];
        $bind = [$id];
        if ($q !== '') { $where[] = '(c.code LIKE ? OR cu.name LIKE ? OR c.recipient_name LIKE ? OR cu.phone LIKE ? OR c.recipient_phone LIKE ?)'; array_push($bind, "%$q%", "%$q%", "%$q%", "%$q%", "%$q%"); }

        // pemakaian = pembayaran dengan kode voucher ini pada transaksi yang tidak dibatalkan
        $pakai = Page::of('p.id, p.amount, s.sold_at, s.id AS sale_id, s.invoice_no, b.name AS cabang, c.code, cu.name AS who',
            "FROM sale_payments p JOIN voucher_codes c ON c.id = p.voucher_code_id JOIN sales s ON s.id = p.sale_id JOIN branches b ON b.id = s.branch_id LEFT JOIN customers cu ON cu.id = s.customer_id WHERE c.template_id = ? AND s.status = 'completed'",
            [$id], 's.sold_at DESC, p.id DESC', (int) $request->query('hal', 1), null, 'hal');
        $pakai['rows'] = array_map(fn ($r) => [...(array) $r, 'waktu' => Voucher::tgl($r->sold_at, true)], $pakai['rows']);

        $hari = Voucher::hariIni();
        $n = DB::selectOne("SELECT COUNT(*) AS kode, COUNT(DISTINCT COALESCE(cu.phone, c.recipient_phone, c.claim_phone)) AS pemilik,
            COALESCE(SUM(c.status = 'active' AND c.expires_on >= ?), 0) AS aktif, COALESCE(SUM(c.status = 'used'), 0) AS terpakai
            FROM voucher_codes c LEFT JOIN customers cu ON cu.id = c.customer_id WHERE c.template_id = ?", [$hari, $id]);

        return Inertia::render('Voucher/Detail', [
            'voucher' => [...$this->barisTemplate($t), 'description' => $t->description, 'image' => $t->image ? '/storage/'.$t->image : null,
                'normal_price' => $t->normal_price, 'min_transaction' => $t->min_transaction, 'dibuat' => Voucher::tgl($t->created_at, true),
                'jual' => $t->sale_start_date || $t->sale_end_date ? ($t->sale_start_date ? Voucher::tgl($t->sale_start_date) : 'sekarang').' s.d. '.($t->sale_end_date ? Voucher::tgl($t->sale_end_date) : 'seterusnya') : null],
            'codes' => $this->daftarKode($where, $bind, (int) $request->query('page', 1)),
            'pakai' => $pakai, 'q' => $q, 'ringkas' => array_map('intval', (array) $n),
        ]);
    }

    private function kolomTemplate(): string
    {
        $hari = Voucher::hariIni();
        $lewat = "(COALESCE(valid_until, '9999-12-31') < '$hari' OR COALESCE(sale_end_date, '9999-12-31') < '$hari')";

        return '*, '.Voucher::TERJUAL." AS terjual, (SELECT COUNT(*) FROM voucher_codes k WHERE k.template_id = voucher_templates.id AND (voucher_templates.kind <> 'link' OR k.claim_phone IS NOT NULL)) AS terbit, $lewat AS lewat";
    }

    private function barisTemplate(object $t): array
    {
        $s = Voucher::syarat($t);

        return ['id' => (int) $t->id, 'name' => $t->name, 'type' => $t->type, 'value' => $t->value, 'max_discount' => $t->max_discount, 'sell_price' => $t->sell_price,
            'min_amount' => $t->min_amount, 'max_amount' => $t->max_amount, 'compliment' => (bool) $t->is_compliment,
            'kind' => $t->kind, 'channel' => $t->sell_channel, 'quota' => $t->quota, 'terpakai' => (int) ($t->kind === 'sold' && ! $t->is_compliment ? $t->terjual : $t->terbit),
            'link' => $t->claim_slug ? Voucher::linkKlaim($t->claim_slug) : null, 'category' => $t->category, 'status' => ! $t->is_active ? 'nonaktif' : ($t->lewat ? 'kedaluwarsa' : 'aktif'), 'pakai' => Voucher::pakaiTeks($s),
            'masa' => Voucher::masaTeks($t), 'layanan' => Voucher::untukTeks($s), 'cabang' => ucfirst(Voucher::cabangTeks($s))];
    }

    private function kategoris(): array
    {
        return array_column(DB::select('SELECT DISTINCT category FROM voucher_templates WHERE category IS NOT NULL ORDER BY category'), 'category');
    }

    private function templateAktif(): array
    {
        // hanya jenis Untuk 1 customer. E-Gift Compliment diberikan dari halaman penerima template / halaman Customer
        return DB::select('SELECT id, name, type, min_amount, max_amount FROM voucher_templates WHERE is_active = 1 AND kind = \'personal\' AND is_compliment = 0 ORDER BY name');
    }

    public function form(Request $request, ?int $id = null)
    {
        $t = null;
        // ?salin=ID: form baru yang sudah terisi dari voucher lain (nama harus unik, jadi diberi awalan "Salinan")
        $salin = $id ? 0 : (int) $request->query('salin');
        if ($id || $salin) {
            $t = DB::selectOne('SELECT * FROM voucher_templates WHERE id = ?', [$id ?: $salin]);
            abort_unless($t, 404);
            $s = Voucher::syarat($t);
            $t = [
                'id' => $id, 'name' => ($salin ? 'Salinan ' : '').$t->name, 'description' => $t->description, 'kind' => $t->kind, 'sell_channel' => $t->sell_channel, 'category' => $t->category, 'image' => $t->image,
                'max_uses' => (int) $t->max_uses, 'once_per_month' => (bool) $t->once_per_month, 'per_treatment' => (bool) $t->per_treatment, 'valid_max' => $t->valid_max, 'link' => $id && $t->claim_slug ? Voucher::linkKlaim($t->claim_slug) : null,
                'normal_price' => $t->normal_price, 'quota' => $t->quota,
                'sale_start_date' => $t->sale_start_date, 'sale_end_date' => $t->sale_end_date, 'type' => $t->type, 'value' => $t->value, 'max_discount' => $t->max_discount, 'min_transaction' => $t->min_transaction, 'sell_price' => $t->sell_price,
                'min_amount' => $t->min_amount, 'max_amount' => $t->max_amount, 'cs_commission' => (bool) $t->cs_commission, 'compliment' => (bool) $t->is_compliment,
                'affiliate_enabled' => (bool) $t->affiliate_enabled, 'affiliate_discount_type' => $t->affiliate_discount_type, 'affiliate_discount_value' => $t->affiliate_discount_value,
                'affiliate_commission_type' => $t->affiliate_commission_type, 'affiliate_commission_value' => $t->affiliate_commission_value,
                'validity_mode' => $t->validity_mode, 'validity_days' => $t->validity_days, 'valid_until' => $t->valid_until, 'is_active' => (bool) $t->is_active,
                'branch_ids' => $s['branch_ids'], 'services' => $s['services'], 'products' => $s['products'] ?? [],
            ];
        }
        $varian = collect(DB::select('SELECT id, service_id, name, duration_min FROM service_variants WHERE is_active = 1 ORDER BY duration_min, id'))->groupBy('service_id');

        $branches = DB::select('SELECT id, name FROM branches WHERE kind = \'outlet\' ORDER BY name');
        // layanan milik cabang: cabang -> kategori -> layanan + varian aktif
        $svc = collect(DB::select('SELECT s.id, s.branch_id, s.name, k.name AS kategori FROM services s JOIN service_categories k ON k.id = s.category_id ORDER BY k.sort_order, s.name'))
            // layanan tanpa varian aktif tidak dijual di cabang itu dan tidak bisa dicentang; yang sudah tersimpan di voucher ini tetap tampil
            ->filter(fn ($s) => isset($varian[$s->id]) || in_array((int) $s->id, array_column($t['services'] ?? [], 'service_id'), true))
            ->groupBy('branch_id');

        return Inertia::render('Voucher/Form', [
            'template' => $t, 'salinDari' => $salin ?: null,
            'kategoris' => $this->kategoris(),
            'circleBawaan' => Circle::atur(),   // nilai bawaan Circle (Pengaturan Circle); dipakai bila voucher tidak punya nilai sendiri
            'komisiVoucher' => ($r = Komisi::aturanCs('voucher')) ? ['type' => $r->type, 'value' => (int) $r->value] : null,   // nilai dari menu Komisi, cakupan Voucher
            'branches' => $branches,
            'layanan' => array_map(fn ($b) => ['id' => $b->id, 'kategori' => ($svc[$b->id] ?? collect())->groupBy('kategori')
                ->map(fn ($rows, $k) => ['name' => $k, 'services' => $rows->map(fn ($s) => ['id' => $s->id, 'name' => $s->name, 'variants' => ($varian[$s->id] ?? collect())->values()])->values()])->values()], $branches),
            // produk yang dijual (sama dengan daftar produk di Kasir); berlaku di semua cabang karena produk tidak per cabang
            'produk' => DB::select('SELECT id, name, price FROM products WHERE is_active = 1 AND is_sellable = 1 AND price IS NOT NULL ORDER BY name'),
        ]);
    }

    public function store(Request $request)
    {
        $d = $this->validated($request);
        DB::transaction(fn () => $this->simpanBaru($d));

        return redirect('/voucher/template');
    }

    // Dipakai form dan impor Excel (VoucherImporController)
    protected function simpanBaru(array $d): void
    {
        $k = $this->kolom($d);
        DB::insert('INSERT INTO voucher_templates ('.implode(', ', array_keys($k)).', created_at, updated_at) VALUES ('.rtrim(str_repeat('?, ', count($k)), ', ').', NOW(), NOW())', array_values($k));
        $this->simpanRelasi((int) DB::getPdo()->lastInsertId(), $d);
    }

    public function update(Request $request, int $id)
    {
        abort_unless(DB::table('voucher_templates')->where('id', $id)->exists(), 404);
        $d = $this->validated($request, $id);
        DB::transaction(function () use ($d, $id) {
            $k = $this->kolom($d);
            DB::update('UPDATE voucher_templates SET '.implode(' = ?, ', array_keys($k)).' = ?, updated_at = NOW() WHERE id = ?', [...array_values($k), $id]);
            $this->simpanRelasi($id, $d);
            Voucher::samakanKode($id);
        });

        return redirect('/voucher/template');
    }

    // Kolom voucher_templates dari hasil validated() (nama kolom ditentukan kode di sana, bukan isian browser); relasi disimpan terpisah di simpanRelasi()
    private function kolom(array $d): array
    {
        return array_diff_key($d, array_flip(['branch_ids', 'service_rows', 'product_ids']));
    }

    // Template yang sudah punya kode tidak dihapus (riwayat kode merujuk ke sana): nonaktifkan lewat Edit
    public function destroy(int $id)
    {
        abort_unless(DB::table('voucher_templates')->where('id', $id)->exists(), 404);
        $n = DB::table('voucher_codes')->where('template_id', $id)->count();
        if ($n) {
            throw ValidationException::withMessages(['hapus' => "Template ini sudah punya $n kode. Nonaktifkan lewat Edit supaya tidak bisa dijual atau diterbitkan lagi."]);
        }
        DB::delete('DELETE FROM voucher_templates WHERE id = ?', [$id]);

        return back();
    }

    private function simpanRelasi(int $id, array $d): void
    {
        DB::delete('DELETE FROM voucher_template_branches WHERE template_id = ?', [$id]);
        foreach ($d['branch_ids'] as $b) {
            DB::insert('INSERT INTO voucher_template_branches (template_id, branch_id) VALUES (?, ?)', [$id, $b]);
        }
        DB::delete('DELETE FROM voucher_template_services WHERE template_id = ?', [$id]);
        foreach ($d['service_rows'] as [$s, $v]) {
            DB::insert('INSERT INTO voucher_template_services (template_id, service_id, variant_id) VALUES (?, ?, ?)', [$id, $s, $v]);
        }
        DB::delete('DELETE FROM voucher_template_products WHERE template_id = ?', [$id]);
        foreach ($d['product_ids'] as $p) {
            DB::insert('INSERT INTO voucher_template_products (template_id, product_id) VALUES (?, ?)', [$id, $p]);
        }
    }

    protected function validated(Request $request, ?int $id = null): array
    {
        $free = $request->input('type') === 'free_treatment';
        // gift: nominal tetap (min_amount = max_amount), harga jual = nominal, saldo dipakai bertahap; template lama masih boleh berentang. Berlaku untuk semua layanan & produk
        $gift = $request->input('type') === 'gift';
        // E-Gift Compliment: isinya saldo (gift) atau 1x treatment (free_treatment), selalu gratis, saldo boleh berentang (nominal diisi saat terbit)
        $compliment = $request->boolean('is_compliment');
        // jenis: satu voucher satu cara dapat. Tanpa isian jenis, ditebak dari harga jual seperti sebelum ada pilihan jenis.
        $jenis = $compliment ? 'personal' : ($request->input('kind') ?? ($gift || $request->filled('sell_price') ? 'sold' : 'personal'));
        $link = $jenis === 'link';
        $online = $jenis === 'sold' && ! $gift && in_array($request->input('sell_channel'), ['both', 'online'], true);
        $d = $request->validate([
            'is_compliment' => 'boolean',
            'kind' => 'nullable|in:sold,link,personal',
            'sell_channel' => 'nullable|in:both,online,pos',
            'category' => 'nullable|string|max:60', 'image' => 'nullable|image|max:3072', 'hapus_foto' => 'boolean',
            'max_uses' => 'nullable|integer|min:1|max:1000', 'once_per_month' => 'boolean', 'per_treatment' => 'boolean',
            'valid_max' => 'nullable|date',
            'min_amount' => [$gift ? 'required' : 'nullable', 'integer', 'min:1', 'max:1000000000'],
            'max_amount' => ['nullable', 'integer', 'max:1000000000', $gift ? 'gte:min_amount' : 'min:1'],   // gift baru: nominal tetap (max kosong = min); rentang hanya sisa template lama
            'name' => ['required', 'string', 'max:255', Rule::unique('voucher_templates', 'name')->ignore($id)],
            'type' => $compliment ? 'required|in:free_treatment,gift' : ($link ? 'required|in:nominal,percent,free_treatment' : 'required|in:nominal,percent,free_treatment,gift'),
            'value' => [$free || $gift ? 'nullable' : 'required', 'integer', 'min:1', $request->input('type') === 'percent' ? 'max:100' : 'max:1000000000'],
            'max_discount' => 'nullable|integer|min:1|max:1000000000',
            'min_transaction' => 'nullable|integer|min:1|max:1000000000',
            'sell_price' => [$jenis === 'sold' && ! $gift ? 'required' : 'nullable', 'integer', $online ? 'min:1' : 'min:0', 'max:1000000000'],   // 0 = dijual gratis, hanya di kasir
            'description' => 'nullable|string|max:1000',
            // harga coret (Dijual); kuota dan periode dipakai Dijual (kasir + online jadi satu) dan Promo tautan (jumlah & masa klaim, wajib)
            'normal_price' => ['nullable', 'integer', 'max:1000000000', $request->filled('sell_price') ? 'gt:sell_price' : 'min:1'],
            'quota' => [$link ? 'required' : 'nullable', 'integer', 'min:1', 'max:1000000'],
            'sale_start_date' => 'nullable|date',
            'sale_end_date' => [$link ? 'required' : 'nullable', 'date', 'after_or_equal:sale_start_date'],
            // Kimaya Circle: ikut atau tidak, dan nilai sendiri (tipe + nilai harus berpasangan; kosong = nilai bawaan Pengaturan Circle)
            'affiliate_enabled' => 'boolean',
            'affiliate_discount_type' => 'nullable|in:percent,nominal', 'affiliate_discount_value' => 'nullable|integer|min:0|max:1000000000',
            'affiliate_commission_type' => 'nullable|in:percent,nominal', 'affiliate_commission_value' => 'nullable|integer|min:0|max:1000000000',
            'cs_commission' => 'boolean',   // centang "Beri komisi CS": nilai dari aturan cakupan Voucher di menu Komisi
            'validity_mode' => 'required|in:days,date',
            'validity_days' => 'required_if:validity_mode,days|nullable|integer|min:1|max:3650',
            'valid_until' => 'required_if:validity_mode,date|nullable|date',
            'branch_scope' => 'required|in:all,some', 'branch_ids' => 'required_if:branch_scope,some|array', 'branch_ids.*' => 'exists:branches,id',
            'service_scope' => 'required|in:all,some', 'services' => 'required_if:service_scope,some|array',
            'services.*.service_id' => 'required|exists:services,id|distinct', 'services.*.variants' => 'nullable|array', 'services.*.variants.*' => 'integer',
            'products' => 'nullable|array', 'products.*' => ['integer', 'distinct', Rule::exists('products', 'id')->where('is_sellable', 1)],
            'is_active' => 'boolean',
        ], [
            'type.in' => $link ? 'Gift tidak bisa dibagikan lewat link. Pilih Nominal, Persen, atau Gratis treatment.' : 'Tipe voucher tidak sesuai jenisnya.',
            'sell_price.required' => 'Harga jual wajib diisi untuk voucher yang dijual.',
            'sell_price.min' => 'Voucher Rp 0 hanya bisa dijual di kasir. Untuk membagikan gratis, pakai jenis Promo tautan.',
            'quota.required' => 'Jumlah klaim wajib diisi untuk Promo tautan.',
            'sale_end_date.required' => 'Tanggal akhir klaim wajib diisi untuk Promo tautan.',
            'sale_end_date.after_or_equal' => 'Tanggal akhir tidak boleh lebih awal dari tanggal mulai.',
        ]);
        // voucher tidak boleh sudah hangus saat masih ditawarkan
        $batas = $d['validity_mode'] === 'date' ? 'valid_until' : 'valid_max';
        if ($jenis !== 'personal' && ! empty($d['sale_end_date']) && ! empty($d[$batas]) && $d[$batas] < $d['sale_end_date']) {
            throw ValidationException::withMessages([$batas => 'Tidak boleh lebih awal dari tanggal terakhir '.($link ? 'klaim' : 'dijual').' ('.Voucher::tgl($d['sale_end_date']).').']);
        }
        $produk = $gift ? [] : array_map('intval', $d['products'] ?? []);   // gift selalu untuk semua layanan & produk

        // layanan berlaku -> baris (service, variant|NULL): semua varian aktif terpilih = satu baris NULL
        $rows = [];
        if ($d['service_scope'] === 'some' && ! $gift) {
            foreach ($d['services'] as $i => $s) {
                $pilih = array_values(array_unique($s['variants'] ?? []));
                if (! $pilih) {
                    continue;
                }
                $sah = DB::table('service_variants')->where('service_id', $s['service_id'])->whereIn('id', $pilih)->count();
                if ($sah !== count($pilih)) {
                    throw ValidationException::withMessages(["services.$i.variants" => 'Varian tidak sesuai layanannya.']);
                }
                $total = DB::table('service_variants')->where('service_id', $s['service_id'])->where('is_active', 1)->count();
                if (count($pilih) >= $total) {
                    $rows[] = [(int) $s['service_id'], null];
                } else {
                    foreach ($pilih as $v) {
                        $rows[] = [(int) $s['service_id'], (int) $v];
                    }
                }
            }
            if (! $rows) {
                throw ValidationException::withMessages(['services' => 'Pilih minimal satu layanan.']);
            }
            // tiap cabang berlaku harus punya treatment terpilih, kalau tidak kasir cabang itu menolak vouchernya. Cabang tanpa layanan sama sekali dilewati.
            $kosong = DB::table('branches')->where('kind', 'outlet')
                ->when($d['branch_scope'] === 'some', fn ($q) => $q->whereIn('id', $d['branch_ids']))
                ->whereIn('id', DB::table('services')->select('branch_id'))
                ->whereNotIn('id', DB::table('services')->whereIn('id', array_column($rows, 0))->select('branch_id'))
                ->orderBy('name')->pluck('name');
            if ($kosong->isNotEmpty()) {
                throw ValidationException::withMessages(['services' => 'Belum ada treatment yang dicentang untuk: '.$kosong->implode(', ').'. Centang treatmentnya atau hapus cabang itu.']);
            }
            // layanan milik cabang: harus dari cabang tempat voucher berlaku
            if ($d['branch_scope'] === 'some') {
                $luar = DB::table('services')->whereIn('id', array_column($rows, 0))->whereNotIn('branch_id', $d['branch_ids'])->value('name');
                if ($luar) {
                    throw ValidationException::withMessages(['services' => "$luar dipilih dari cabang yang tidak termasuk cabang berlaku voucher."]);
                }
            }
        } elseif ($free && ! $produk) {
            throw ValidationException::withMessages(['services' => 'Voucher gratis wajib memilih treatment atau produk yang berlaku.']);
        }

        $paket = $free && ($d['per_treatment'] ?? false);
        if ($paket && ($produk || DB::table('services')->whereIn('id', array_column($rows, 0))->distinct()->count('name') < 2)) {
            throw ValidationException::withMessages(['per_treatment' => 'Voucher paket butuh minimal 2 treatment berbeda, tanpa produk.']);
        }

        foreach (['discount' => 'diskon pembeli', 'commission' => 'komisi'] as $k => $nama) {
            $tipe = $d["affiliate_{$k}_type"] ?? null;
            $nilai = $d["affiliate_{$k}_value"] ?? null;
            if (($tipe === null) !== ($nilai === null)) {
                throw ValidationException::withMessages(["affiliate_{$k}_value" => "Isi jenis dan nilai $nama, atau kosongkan keduanya."]);
            }
            if ($tipe === 'percent' && $nilai > 100) {
                throw ValidationException::withMessages(["affiliate_{$k}_value" => 'Persen paling besar 100.']);
            }
        }
        if ($gift) {
            $d['sell_price'] = $d['normal_price'] = $d['min_transaction'] = null;
        }
        if ($gift) {
            $d['max_amount'] ??= $d['min_amount'];
        }
        $dijual = $jenis === 'sold';
        if (! $dijual) {
            $d['sell_price'] = $d['normal_price'] = null;
        }
        $kali = $gift ? 1 : (int) ($d['max_uses'] ?? 1);
        $foto = $id && ! $request->boolean('hapus_foto') ? DB::table('voucher_templates')->where('id', $id)->value('image') : null;
        if (! $id && $request->filled('salin_foto') && ! $request->boolean('hapus_foto')) {
            $foto = DB::table('voucher_templates')->where('id', (int) $request->input('salin_foto'))->value('image');   // Salin voucher: foto ikut dari voucher asal
        }
        if ($f = $request->file('image')) {
            $f->move(public_path('uploads/toko'), $berkas = uniqid('v').'.'.$f->extension());
            $foto = "/uploads/toko/$berkas";
        }

        return [
            'name' => trim($d['name']), 'description' => trim($d['description'] ?? '') ?: null, 'type' => $d['type'], 'is_compliment' => (int) $compliment,
            'kind' => $jenis, 'sell_channel' => $online ? $d['sell_channel'] : 'pos', 'claim_slug' => ($id ? DB::table('voucher_templates')->where('id', $id)->value('claim_slug') : null) ?? Voucher::slug($d['name']),   // link tidak berubah walau nama diganti
            
            'category' => $online ? (trim($d['category'] ?? '') ?: null) : null, 'image' => $online ? $foto : null,
            'max_uses' => $kali, 'once_per_month' => (int) ($kali > 1 && ($d['once_per_month'] ?? false)), 'per_treatment' => (int) $paket,
            'min_amount' => $gift ? (int) $d['min_amount'] : null, 'max_amount' => $gift ? (int) $d['max_amount'] : null,
            'normal_price' => ($d['sell_price'] ?? null) !== null ? ($d['normal_price'] ?? null) : null, 'quota' => $dijual || $link ? ($d['quota'] ?? null) : null,
            'sale_start_date' => $dijual || $link ? ($d['sale_start_date'] ?? null) : null, 'sale_end_date' => $dijual || $link ? ($d['sale_end_date'] ?? null) : null, 'value' => $free || $gift ? null : (int) $d['value'],
            'max_discount' => $d['type'] === 'percent' ? ($d['max_discount'] ?? null) : null,
            'min_transaction' => $d['min_transaction'] ?? null, 'sell_price' => $d['sell_price'] ?? null,
            // voucher yang tidak dijual tidak punya komisi penjualan
            'cs_commission' => (int) ($dijual && ($d['cs_commission'] ?? false)),
            // Circle hanya untuk voucher yang dijual; tidak ikut = nilai sendiri dikosongkan supaya tidak menggantung
            'affiliate_enabled' => $ikutCircle = (int) ($dijual && ($d['affiliate_enabled'] ?? false)),
            'affiliate_discount_type' => $ikutCircle ? ($d['affiliate_discount_type'] ?? null) : null, 'affiliate_discount_value' => $ikutCircle ? ($d['affiliate_discount_value'] ?? null) : null,
            'affiliate_commission_type' => $ikutCircle ? ($d['affiliate_commission_type'] ?? null) : null, 'affiliate_commission_value' => $ikutCircle ? ($d['affiliate_commission_value'] ?? null) : null,
            'validity_mode' => $d['validity_mode'], 'validity_days' => $d['validity_mode'] === 'days' ? (int) $d['validity_days'] : null,
            'valid_max' => $d['validity_mode'] === 'days' ? ($d['valid_max'] ?? null) : null,
            'valid_until' => $d['validity_mode'] === 'date' ? $d['valid_until'] : null,
            'all_branches' => (int) ($d['branch_scope'] === 'all'), 'branch_ids' => $d['branch_scope'] === 'some' ? array_values(array_unique($d['branch_ids'])) : [],
            'service_rows' => $rows, 'product_ids' => $produk, 'is_active' => (int) ($d['is_active'] ?? 0),
        ];
    }

    // ---------------------------------------------------------------- terbit gratis

    public function terbitkan(Request $request)
    {
        $d = $request->validate([
            'template_id' => 'required|integer|exists:voucher_templates,id', 'qty' => 'required|integer|min:1|max:100',
            'recipient_name' => 'nullable|string|max:255', 'recipient_phone' => 'nullable|string|max:30',
        ]);
        // gift: nominal wajib, alasan tidak perlu (keputusan pemilik); tipe lain: alasan wajib
        $t = DB::table('voucher_templates')->where('id', $d['template_id'])->first(['type', 'is_compliment', 'kind']);
        if ($t->is_compliment) {
            throw ValidationException::withMessages(['template_id' => 'E-Gift Compliment diberikan lewat halaman Penerima di template, bukan Terbitkan gratis.']);
        }
        if ($t->kind !== 'personal') {
            throw ValidationException::withMessages(['template_id' => 'Hanya voucher jenis Untuk 1 customer yang bisa diterbitkan gratis. Salin voucher ini lalu ganti jenisnya.']);
        }
        $gift = $t->type === 'gift';
        $d += $request->validate([
            'amount' => $gift ? 'required|integer|min:1|max:1000000000' : 'nullable',
            'reason' => $gift ? 'nullable|string|max:255' : 'required|string|min:3|max:255',
        ]);
        $alasan = trim((string) ($d['reason'] ?? '')) ?: null;
        $hp = Phone::normalize($d['recipient_phone'] ?? null);
        if (($d['recipient_phone'] ?? '') !== '' && ! $hp) {
            throw ValidationException::withMessages(['recipient_phone' => 'Nomor HP tidak valid.']);
        }

        $kode = DB::transaction(function () use ($d, $hp, $alasan, $request) {
            $kode = Voucher::terbit((int) $d['template_id'], (int) $d['qty'], ['source' => 'free', 'user_id' => $request->user()->id, 'recipient_name' => trim((string) ($d['recipient_name'] ?? '')) ?: null, 'recipient_phone' => $hp, 'reason' => $alasan, 'amount' => $d['amount'] ?? null]);
            Audit::catat($request->user()->id, 'voucher.terbit_gratis', 'voucher_templates', (int) $d['template_id'], null, ['jumlah' => count($kode), 'alasan' => $alasan, 'nominal' => $d['amount'] ?? null, 'kode' => $kode]);

            return $kode;
        });

        return redirect('/voucher/kode?asal=free')->with('terbit', $kode);
    }

    // ---------------------------------------------------------------- tab Kode

    public function kode(Request $request)
    {
        $hari = Voucher::hariIni();
        $turunan = "CASE WHEN c.status = 'active' AND c.expires_on < '$hari' THEN 'expired' ELSE c.status END";
        $status = in_array($request->query('status'), ['active', 'used', 'expired', 'cancelled'], true) ? $request->query('status') : null;
        $asal = in_array($request->query('asal'), ['sold', 'free', 'compliment'], true) ? $request->query('asal') : null;
        $q = trim((string) $request->query('q', ''));

        $where = ['1=1'];
        $bind = [];
        if ($status) { $where[] = "$turunan = ?"; $bind[] = $status; }
        if ($asal === 'compliment') { $where[] = "JSON_EXTRACT(c.terms, '$.compliment') = CAST('true' AS JSON)"; } elseif ($asal) { $where[] = 'c.source = ?'; $bind[] = $asal; }
        if ($q !== '') { $where[] = '(c.code LIKE ? OR cu.name LIKE ? OR c.recipient_name LIKE ? OR cu.phone LIKE ? OR c.recipient_phone LIKE ?)'; array_push($bind, "%$q%", "%$q%", "%$q%", "%$q%", "%$q%"); }

        $data = $this->daftarKode($where, $bind, (int) $request->query('page', 1));

        $n = collect(DB::select("SELECT $turunan AS state, COUNT(*) AS n FROM voucher_codes c GROUP BY state"))->pluck('n', 'state');

        return Inertia::render('Voucher/Kode', [
            'codes' => $data, 'filter' => ['q' => $q, 'status' => $status, 'asal' => $asal],
            'counts' => ['semua' => (int) $n->sum(), 'active' => (int) ($n['active'] ?? 0), 'used' => (int) ($n['used'] ?? 0), 'expired' => (int) ($n['expired'] ?? 0), 'cancelled' => (int) ($n['cancelled'] ?? 0)],
            'terbit' => session('terbit'), 'aktif' => $this->templateAktif(),
        ]);
    }

    private function daftarKode(array $where, array $bind, int $page): array
    {
        $hari = Voucher::hariIni();
        $data = Page::of("c.id, c.code, c.name, c.source, c.balance, c.uses_left, c.terms, c.expires_on, c.issued_at, c.used_at, c.reason, CASE WHEN c.status = 'active' AND c.expires_on < '$hari' THEN 'expired' ELSE c.status END AS state, COALESCE(cu.name, c.recipient_name) AS who, COALESCE(cu.phone, c.recipient_phone, c.claim_phone) AS phone, c.sale_id, s.invoice_no, u.name AS issuer",
            'FROM voucher_codes c LEFT JOIN customers cu ON cu.id = c.customer_id LEFT JOIN sales s ON s.id = c.sale_id JOIN users u ON u.id = c.issued_by WHERE '.implode(' AND ', $where), $bind, 'c.id DESC', $page);
        $data['rows'] = array_map(fn ($c) => $this->barisKode($c), $data['rows']);

        return $data;
    }

    // Satu baris daftar kode: tautan Kirim WA (kode aktif), tanggal terbit & berlaku
    private function barisKode(object $c): array
    {
        $t = json_decode($c->terms, true);
        $wa = $c->state === 'active' ? Wa::url($c->phone, Wa::pesan('voucher', ['nama' => $c->who ?: 'Customer', 'kode' => $c->code, 'berlaku' => Voucher::tgl($c->expires_on), 'cabang' => Voucher::cabangTeks($t)])) : null;
        unset($c->terms);

        return [...(array) $c, 'compliment' => ! empty($t['compliment']), 'wa' => $wa, 'terbit' => Voucher::tgl($c->issued_at, true), 'berlaku' => Voucher::tgl($c->expires_on), 'dipakai' => empty($c->used_at) ? null : Voucher::tgl($c->used_at, true)];
    }

    // Halaman Penerima template E-Gift Compliment: daftar customer yang sudah diberi + tambah penerima
    // (cari customer / buat baru, lalu POST /customer/{id}/compliment)
    public function penerima(Request $request, int $id)
    {
        $t = DB::selectOne('SELECT id, name, type, min_amount, max_amount, validity_mode, validity_days, valid_max, valid_until, is_active FROM voucher_templates WHERE id = ? AND is_compliment = 1', [$id]);
        abort_unless($t, 404);
        $hari = Voucher::hariIni();
        $turunan = "CASE WHEN c.status = 'active' AND c.expires_on < '$hari' THEN 'expired' ELSE c.status END";
        $data = Page::of("c.id, c.code, c.balance, c.terms, c.expires_on, c.issued_at, c.reason, $turunan AS state, c.customer_id, COALESCE(cu.name, c.recipient_name) AS who, COALESCE(cu.phone, c.recipient_phone) AS phone, u.name AS issuer",
            'FROM voucher_codes c LEFT JOIN customers cu ON cu.id = c.customer_id JOIN users u ON u.id = c.issued_by WHERE c.template_id = ?', [$id], 'c.id DESC', (int) $request->query('page', 1));
        $data['rows'] = array_map(fn ($c) => $this->barisKode($c), $data['rows']);

        return Inertia::render('Voucher/Penerima', [
            'template' => [...(array) $t, 'masa' => $t->validity_mode === 'days' ? "{$t->validity_days} hari sejak diberikan".($t->valid_max ? ', paling lambat '.Voucher::tgl($t->valid_max) : '') : 's/d '.Voucher::tgl($t->valid_until)],
            'codes' => $data, 'complimentBaru' => session('compliment'),
        ]);
    }

    // ---------------------------------------------------------------- tab Cek voucher

    public function cek(Request $request)
    {
        $kode = Voucher::normal($request->query('kode'));
        $detail = null;
        $galat = null;
        if ($kode !== '') {
            $c = DB::selectOne('SELECT c.*, cu.name AS cust_name, cu.phone AS cust_phone, u.name AS issuer, s.invoice_no AS sale_invoice, sb.name AS sale_branch FROM voucher_codes c JOIN users u ON u.id = c.issued_by LEFT JOIN customers cu ON cu.id = c.customer_id LEFT JOIN sales s ON s.id = c.sale_id LEFT JOIN branches sb ON sb.id = s.branch_id WHERE c.code = ?', [$kode]);
            if (! $c) {
                $galat = "Kode $kode tidak ditemukan. Periksa penulisannya.";
            } else {
                $detail = $this->detail($c, $request->user()->role === 'admin');
                $riwayat = array_values(array_unique([$kode, ...session('voucher_cek', [])]));
                session(['voucher_cek' => array_slice($riwayat, 0, 6)]);
            }
        }
        $terakhir = [];
        foreach (session('voucher_cek', []) as $k) {
            if ($r = DB::selectOne('SELECT code, name, status, expires_on FROM voucher_codes WHERE code = ?', [$k])) {
                $terakhir[] = ['code' => $r->code, 'name' => $r->name, 'state' => Voucher::status($r)];
            }
        }

        return Inertia::render('Voucher/Cek', ['kode' => $kode, 'detail' => $detail, 'galat' => $galat, 'terakhir' => $terakhir]);
    }

    private function detail(object $c, bool $bisaBatal): array
    {
        $t = json_decode($c->terms, true);
        $pakai = DB::select('SELECT s.id, s.invoice_no, s.sold_at, s.status, b.name AS branch, cu.name AS customer, cu.phone, p.amount FROM sale_payments p JOIN sales s ON s.id = p.sale_id JOIN branches b ON b.id = s.branch_id LEFT JOIN customers cu ON cu.id = s.customer_id WHERE p.voucher_code_id = ? ORDER BY s.sold_at DESC, s.id DESC', [$c->id]);
        $state = Voucher::status($c);
        $nilai = match ($t['type']) {
            'nominal' => 'Nominal  ·  Rp '.number_format($t['value'], 0, ',', '.'),
            'percent' => "Persen  ·  {$t['value']}%".($t['max_discount'] ? ', maks Rp '.number_format($t['max_discount'], 0, ',', '.') : ''),
            'gift' => 'Gift  ·  saldo Rp '.number_format((int) $c->balance, 0, ',', '.').' dari Rp '.number_format($t['value'], 0, ',', '.'),
            default => 'Gratis treatment',
        };

        return [
            'id' => (int) $c->id, 'code' => $c->code, 'name' => $c->name, 'state' => $state, 'nilai' => (! empty($t['compliment']) ? 'E-Gift Compliment  ·  ' : '').$nilai,
            'sekali' => ! empty($t['per_treatment']) && $state !== 'used' ? 'voucher paket, sisa: '.(Voucher::sisaPaketTeks(Voucher::sisaPaket((int) $c->id, $t)) ?: '-') : ($c->uses_left !== null ? ($state === 'used' || $c->uses_left === 0 ? 'voucher multi-pakai, sudah habis dipakai' : "voucher multi-pakai, sisa {$c->uses_left}x") : match ($t['type']) { 'nominal' => 'sekali pakai, sisa nilai hangus', 'gift' => 'bisa dipakai bertahap sampai saldo habis', default => 'sekali pakai' }),
            'layanan' => Voucher::untukTeks($t), 'cabang' => ucfirst(Voucher::cabangTeks($t)),
            'min' => $t['min_transaction'] ? (int) $t['min_transaction'] : null, 'syarat' => $t['description'] ?? null,
            'asal' => $c->source === 'sold' ? ['jenis' => 'Dijual', 'invoice' => $c->sale_invoice, 'sale_id' => $c->sale_id] : ['jenis' => ! empty($t['compliment']) ? 'E-Gift Compliment' : 'Gratis', 'oleh' => $c->issuer, 'alasan' => $c->reason],
            'terbit' => Voucher::tgl($c->issued_at, true), 'issuer' => $c->issuer, 'berlaku' => Voucher::tgl($c->expires_on),
            'pembeli' => ($c->source === 'sold' && $c->cust_name) || ! $c->recipient_name ? ['name' => $c->cust_name, 'phone' => $c->cust_phone] : ['name' => $c->recipient_name, 'phone' => $c->recipient_phone],
            'dibatalkan' => $c->status === 'cancelled' ? ['at' => Voucher::tgl($c->cancelled_at, true), 'alasan' => $c->cancel_reason] : null,
            'pakai' => array_map(fn ($p) => ['id' => $p->id, 'tanggal' => Voucher::tgl($p->sold_at, true), 'jam' => Carbon::parse($p->sold_at, 'UTC')->setTimezone(Jadwal::TZ)->format('H.i'), 'branch' => $p->branch, 'invoice' => $p->invoice_no, 'customer' => $p->customer, 'phone' => $p->phone, 'amount' => (int) $p->amount, 'void' => $p->status === 'void'], $pakai),
            'bisaBatal' => $bisaBatal && $c->status === 'active',
        ];
    }

    // Admin membatalkan kode yang belum dipakai
    public function batal(Request $request, int $id)
    {
        $d = $request->validate(['reason' => 'required|string|min:3|max:255']);
        DB::transaction(function () use ($id, $d, $request) {
            $c = DB::selectOne('SELECT id, code, status FROM voucher_codes WHERE id = ? FOR UPDATE', [$id]);
            abort_unless($c, 404);
            if ($c->status !== 'active') {
                throw ValidationException::withMessages(['reason' => 'Hanya kode yang masih aktif yang bisa dibatalkan.']);
            }
            DB::update("UPDATE voucher_codes SET status = 'cancelled', cancelled_by = ?, cancelled_at = ?, cancel_reason = ?, updated_at = NOW() WHERE id = ?", [$request->user()->id, now()->toDateTimeString(), trim($d['reason']), $id]);
            Audit::catat($request->user()->id, 'voucher.batal', 'voucher_codes', $id, ['status' => 'active'], ['status' => 'cancelled', 'kode' => $c->code, 'alasan' => trim($d['reason'])]);
        });

        return back();
    }

    // Perpanjang masa berlaku satu kode, juga yang sudah kedaluwarsa. Status kedaluwarsa dihitung dari expires_on (Voucher::status),
    // jadi cukup ganti tanggalnya; saldo dan sisa pemakaian tetap. Kode terpakai habis atau dibatalkan tidak bisa.
    public function perpanjang(Request $request, int $id)
    {
        $d = $request->validate(
            ['expires_on' => 'required|date_format:Y-m-d|after_or_equal:'.Voucher::hariIni(), 'reason' => 'required|string|min:3|max:255'],
            ['expires_on.after_or_equal' => 'Tanggal berlaku baru minimal hari ini.'],
        );
        DB::transaction(function () use ($id, $d, $request) {
            $c = DB::selectOne('SELECT id, code, status, expires_on FROM voucher_codes WHERE id = ? FOR UPDATE', [$id]);
            abort_unless($c, 404);
            if ($c->status !== 'active') {
                throw ValidationException::withMessages(['expires_on' => 'Voucher yang sudah terpakai habis atau dibatalkan tidak bisa diperpanjang.']);
            }
            DB::update('UPDATE voucher_codes SET expires_on = ?, updated_at = NOW() WHERE id = ?', [$d['expires_on'], $id]);
            Audit::catat($request->user()->id, 'voucher.perpanjang', 'voucher_codes', $id, ['expires_on' => $c->expires_on], ['expires_on' => $d['expires_on'], 'kode' => $c->code, 'alasan' => trim($d['reason'])]);
        });

        return back();
    }
}
