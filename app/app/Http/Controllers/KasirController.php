<?php

namespace App\Http\Controllers;

use App\Support\Agenda;
use App\Support\Jadwal;
use App\Support\Member;
use App\Support\Penjualan;
use App\Support\Poin;
use App\Support\Setting;
use App\Support\Voucher;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

// Kasir (hanya CS, selalu di cabangnya). Semua angka dihitung ulang oleh App\Support\Penjualan; controller ini hanya
// memvalidasi bentuk kiriman, memanggil mesin, dan menyajikan katalog.
class KasirController extends Controller
{
    public function index(Request $request)
    {
        $u = $request->user();
        $cabang = $this->cabang($u);
        $b = DB::selectOne('SELECT id, code, name, tax_enabled, tax_percent, service_enabled, service_percent, price_mode FROM branches WHERE id = ?', [$cabang]);

        // layanan dengan 2+ bahan pilihan = CS memilih satu di Agenda saat Mulai dikerjakan; bahan tetap terpotong otomatis
        $pilihan = collect(DB::select('SELECT m.service_id, p.id, p.name, p.unit, COALESCE(ps.qty, 0) AS stok FROM service_materials m JOIN products p ON p.id = m.product_id LEFT JOIN product_stocks ps ON ps.product_id = p.id AND ps.branch_id = ? WHERE m.is_choice = 1 ORDER BY p.name', [$cabang]))->groupBy('service_id')->filter(fn ($g) => $g->count() > 1);
        $layanan = collect(DB::select('SELECT s.id, s.name, k.name AS kategori, v.id AS vid, v.duration_min, v.base_price AS price
            FROM services s JOIN service_categories k ON k.id = s.category_id JOIN service_variants v ON v.service_id = s.id
            WHERE s.branch_id = ? AND s.is_active = 1 AND v.is_active = 1 ORDER BY k.sort_order, s.name, v.duration_min', [$cabang]))
            ->groupBy('id')->map(fn ($rows) => [
                'id' => $rows[0]->id, 'name' => $rows[0]->name, 'kategori' => $rows[0]->kategori,
                'variants' => $rows->map(fn ($v) => ['id' => $v->vid, 'durasi' => (int) $v->duration_min, 'price' => (int) $v->price,
                    'pilihan' => ($pilihan[$rows[0]->id] ?? collect())->map(fn ($p) => ['id' => $p->id, 'name' => $p->name, 'stok' => (int) $p->stok, 'unit' => $p->unit])->values()])->values(),
            ])->values();

        // paket aktif cabang ini yang semua isinya masih aktif
        $isi = collect(DB::select('SELECT i.id, i.package_id, i.variant_id, i.product_id, i.price FROM service_package_items i JOIN service_packages p ON p.id = i.package_id WHERE p.is_active = 1 AND p.branch_id = ? ORDER BY i.id', [$cabang]))->groupBy('package_id');
        $vid = $layanan->flatMap(fn ($s) => collect($s['variants'])->pluck('id'))->all();
        $paket = collect(DB::select('SELECT id, name FROM service_packages WHERE is_active = 1 AND branch_id = ? ORDER BY name', [$cabang]))
            ->map(fn ($p) => ['id' => $p->id, 'name' => $p->name, 'items' => ($isi[$p->id] ?? collect())->map(fn ($i) => ['id' => $i->id, 'variant_id' => $i->variant_id, 'product_id' => $i->product_id, 'price' => (int) $i->price])->values()])
            ->filter(fn ($p) => $p['items']->isNotEmpty() && $p['items']->every(fn ($i) => in_array($i['variant_id'], $vid)))->values();

        $membership = Setting::get('membership');
        $prefill = $this->prefill($request, $cabang);

        return Inertia::render('Kasir/Index', [
            'cabang' => $b,
            'branches' => $u->role === 'cs' ? [] : DB::select('SELECT id, name FROM branches WHERE is_active = 1 AND kind = \'outlet\' ORDER BY name'),
            'layanan' => $layanan,
            'paket' => $paket,
            'produk' => DB::select('SELECT p.id, p.name, p.sku, p.price, p.unit, COALESCE(ps.qty, 0) AS stok FROM products p LEFT JOIN product_stocks ps ON ps.product_id = p.id AND ps.branch_id = ? WHERE p.is_active = 1 AND p.is_sellable = 1 AND p.price IS NOT NULL ORDER BY p.name', [$cabang]),
            'terapis' => DB::select("SELECT id, name FROM therapists WHERE branch_id = ? AND is_active = 1 AND category = 'terapis' ORDER BY name", [$cabang]),
            'cs' => $this->csCabang($cabang),
            'metode' => DB::select("SELECT id, name, type FROM payment_methods WHERE is_active = 1 AND type <> 'voucher' AND (NOT EXISTS (SELECT 1 FROM payment_method_branches x WHERE x.payment_method_id = payment_methods.id) OR EXISTS (SELECT 1 FROM payment_method_branches x WHERE x.payment_method_id = payment_methods.id AND x.branch_id = ?)) ORDER BY FIELD(type, 'cash', 'qris', 'edc', 'transfer', 'point'), name", [$cabang]),
            'diskon' => DB::select('SELECT id, name, type, value FROM discount_types WHERE is_active = 1 AND (all_branches = 1 OR EXISTS (SELECT 1 FROM discount_type_branches x WHERE x.discount_type_id = discount_types.id AND x.branch_id = ?)) ORDER BY name', [$cabang]),
            'member' => [
                'price' => (int) $membership['price'], 'percent' => (int) $membership['discount_percent'], 'birthdayVariant' => Member::hadiahUltah($cabang),
                'varian' => array_column(DB::select('SELECT v.id FROM service_variants v JOIN services s ON s.id = v.service_id WHERE s.branch_id = ? AND EXISTS (SELECT 1 FROM member_benefit_services m WHERE m.service_id = v.service_id AND (m.variant_id IS NULL OR m.variant_id = v.id))', [$cabang]), 'id'),
            ],
            'poin' => Setting::get('poin'),
            'voucher' => $this->voucherDijual($cabang),
            'metodeVoucher' => DB::table('payment_methods')->where(['type' => 'voucher', 'is_active' => 1])
                ->whereRaw('(NOT EXISTS (SELECT 1 FROM payment_method_branches x WHERE x.payment_method_id = payment_methods.id) OR EXISTS (SELECT 1 FROM payment_method_branches x WHERE x.payment_method_id = payment_methods.id AND x.branch_id = ?))', [$cabang])->value('id'),
            'prefill' => $prefill,
        ]);
    }

    // Pratinjau: browser mengirim keranjang, server membalas baris, total, poin, dan daftar "kenapa belum bisa bayar".
    public function hitung(Request $request)
    {
        $d = $this->bentuk($request);

        return $this->hasil(Penjualan::hitung($this->cabang($request->user()), $d['customer_id'], $d['items'], $d['trx'], $d['payments'], Penjualan::bahanNanti($d), $d['tips']));
    }

    public function bayar(Request $request)
    {
        $d = $this->bentuk($request, true);
        $id = Penjualan::simpan($request->user(), $this->cabang($request->user()), $d);

        return redirect("/customer/faktur/$id");
    }

    // Walk-in bayar nanti: hanya layanan, customer wajib, masuk Agenda berstatus Hadir
    public function bayarNanti(Request $request)
    {
        $d = $this->bentuk($request);
        if (! $d['customer_id']) {
            throw ValidationException::withMessages(['customer_id' => 'Pilih customer dulu.']);
        }
        $items = array_values(array_filter($d['items'], fn ($i) => $i['type'] === 'service'));
        if (! $items || count($items) !== count($d['items'])) {
            throw ValidationException::withMessages(['items' => 'Bayar nanti hanya untuk layanan; produk ditambahkan saat checkout.']);
        }
        foreach ($items as $n => $i) {
            if (empty($i['therapist_id'])) {
                throw ValidationException::withMessages(["items.$n.therapist_id" => 'Pilih terapis untuk setiap layanan.']);
            }
        }
        $id = Agenda::walkIn($request->user(), $this->cabang($request->user()), $d['customer_id'], $items);

        return redirect("/agenda?buka=$id");
    }

    // JSON ringkas untuk panel customer di kasir: poin, benefit ulang tahun, kelengkapan data Magic Card
    public function customer(Request $request, int $id)
    {
        $c = DB::selectOne('SELECT id, name, phone, birth_date, member_id FROM customers WHERE id = ?', [$id]);
        abort_unless($c, 404);
        $bday = null;
        if ($c->member_id && ($j = Member::jendela($c->birth_date))) {
            $hadiah = Member::hadiahUltah($this->cabang($request->user()));
            $v = DB::selectOne('SELECT s.name AS service, v.duration_min FROM service_variants v JOIN services s ON s.id = v.service_id WHERE v.id = ?', [$hadiah]);
            $bday = ['variantId' => $hadiah, 'treatment' => $v ? "{$v->service} {$v->duration_min} menit" : null, 'until' => $j['until'],
                'claimed' => DB::table('birthday_claims')->where(['customer_id' => $id, 'year' => $j['year']])->exists()];
        }

        return response()->json([
            'id' => $c->id, 'name' => $c->name, 'phone' => $c->phone, 'memberId' => $c->member_id, 'points' => $c->member_id ? Poin::saldo($id) : 0,
            'lengkap' => (bool) ($c->phone && $c->birth_date), 'birthday' => $bday, 'vouchers' => Voucher::milik($id, $c->phone, true),
        ]);
    }

    // ---------------------------------------------------------------- bagian dalam

    // Cabang kerja: CS selalu cabangnya; Admin memilih sendiri (tersimpan di sesi), 0 = belum memilih
    private function cabang(object $u): int
    {
        return (int) ($u->role === 'cs' ? $u->branch_id : session('kasir_cabang', 0));
    }

    // Admin memilih atau berganti cabang kerja Kasir
    public function pilihCabang(Request $request)
    {
        $d = $request->validate(['branch_id' => 'required|integer|exists:branches,id']);
        abort_if($request->user()->role === 'cs', 403);
        session(['kasir_cabang' => (int) $d['branch_id']]);

        return back();
    }

    // CS aktif di cabang + bertugas (jam sekarang masuk jam kerja hari ini). Jadwal per tanggal menimpa mingguan: libur/cuti = tidak bertugas, kerja = pakai jam tanggal itu.
    private function csCabang(int $cabang): array
    {
        $now = now(Jadwal::TZ);
        $jam = $now->format('H:i:s');

        return array_map(fn ($r) => ['id' => (int) $r->id, 'name' => $r->name, 'bertugas' => (bool) $r->bertugas], DB::select("SELECT t.id, t.name,
                IF(l.kind IS NULL,
                    EXISTS (SELECT 1 FROM therapist_schedules s WHERE s.therapist_id = t.id AND s.weekday = ? AND s.start_time <= ? AND s.end_time >= ?),
                    l.kind = 'kerja' AND l.start_time <= ? AND l.end_time >= ?) AS bertugas
            FROM therapists t LEFT JOIN therapist_leaves l ON l.therapist_id = t.id AND l.date = ?
            WHERE t.branch_id = ? AND t.is_active = 1 AND t.category = 'cs' ORDER BY t.name", [$now->isoWeekday(), $jam, $jam, $jam, $jam, $now->toDateString(), $cabang]));
    }

    // Template voucher yang bisa dijual di cabang ini (katalog tab Voucher)
    private function voucherDijual(int $cabang): array
    {
        $h = Voucher::hariIni();
        $rows = DB::select('SELECT *, '.Voucher::TERJUAL.' AS terjual FROM voucher_templates WHERE '.Voucher::SYARAT_JUAL.' HAVING quota IS NULL OR terjual < quota ORDER BY name', [$h, $h, $h, $cabang]);

        return array_map(fn ($t) => [
            'id' => (int) $t->id, 'name' => $t->name, 'type' => $t->type, 'value' => $t->value === null ? null : (int) $t->value, 'max_discount' => $t->max_discount === null ? null : (int) $t->max_discount,
            'compliment' => (bool) $t->is_compliment, 'price' => (int) $t->sell_price, 'min' => $t->min_amount === null ? null : (int) $t->min_amount, 'max' => $t->max_amount === null ? null : (int) $t->max_amount, 'normal' => $t->normal_price > $t->sell_price ? (int) $t->normal_price : null, 'sisa' => $t->quota === null ? null : (int) $t->quota - (int) $t->terjual, 'layanan' => Voucher::untukTeks($s = Voucher::syarat($t)), 'pakai' => Voucher::pakaiTeks($s), 'masa' => Voucher::masaTeks($t),
        ], $rows);
    }

    // Bentuk kiriman keranjang. Isi dan aturan bisnis diperiksa Penjualan; di sini hanya tipe datanya.
    private function bentuk(Request $request, bool $simpan = false): array
    {
        $d = $request->validate([
            'customer_id' => 'nullable|integer', 'appointment_id' => 'nullable|integer', 'cs_id' => 'nullable|integer', 'note' => 'nullable|string|max:500',
            'jadwal' => 'nullable|date_format:Y-m-d\TH:i|after_or_equal:'.($awal = now(Jadwal::TZ)->format('Y-m-d')).' 00:00|before_or_equal:+30 days',   // jam mulai layanan (WIB); kosong = sekarang; mundur paling jauh awal hari ini WIB
            'selesai' => 'nullable|date_format:H:i',   // jam selesai sebenarnya (WIB) bila molor; kosong = dari durasi
            'items' => 'nullable|array|max:40', 'items.*.type' => 'required|in:service,product,membership,voucher',
            'items.*.variant_id' => 'nullable|integer', 'items.*.product_id' => 'nullable|integer', 'items.*.voucher_id' => 'nullable|integer', 'items.*.qty' => 'nullable|integer', 'items.*.reason' => 'nullable|string|max:255', 'items.*.amount' => 'nullable|integer|min:0|max:1000000000',
            'items.*.therapist_id' => 'nullable|integer', 'items.*.tambahan' => 'nullable|array|max:5', 'items.*.tambahan.*' => 'integer', 'items.*.package_item_id' => 'nullable|integer', 'items.*.options' => 'nullable|array', 'items.*.options.*.product_id' => 'required|integer',
            'items.*.discount' => 'nullable|array', 'items.*.discount.kind' => 'nullable|in:none,member,birthday,preset,manual',
            'items.*.discount.type_id' => 'nullable|integer', 'items.*.discount.mode' => 'nullable|in:percent,nominal', 'items.*.discount.value' => 'nullable|integer|min:0|max:1000000000', 'items.*.discount.reason' => 'nullable|string|max:255',
            'trx' => 'nullable|array', 'trx.kind' => 'nullable|in:none,preset,manual', 'trx.type_id' => 'nullable|integer', 'trx.mode' => 'nullable|in:percent,nominal', 'trx.value' => 'nullable|integer|min:0|max:1000000000', 'trx.reason' => 'nullable|string|max:255',
            'payments' => 'nullable|array|max:10', 'payments.*.method_id' => 'required|integer', 'payments.*.amount' => 'nullable|integer|min:0|max:1000000000',
            'payments.*.tendered' => 'nullable|integer|min:0|max:1000000000', 'payments.*.points' => 'nullable|integer|min:0|max:10000000', 'payments.*.reference' => 'nullable|string|max:100', 'payments.*.code' => 'nullable|string|max:40',
            'tips' => 'nullable|array|max:10', 'tips.*.therapist_id' => 'nullable|integer', 'tips.*.amount' => 'nullable|integer|min:0|max:100000000',
        ], [
            'jadwal.after_or_equal' => 'Tanggal jadwal layanan tidak boleh sebelum hari ini ('.Carbon::parse($awal)->translatedFormat('j M Y').'). Untuk transaksi hari sebelumnya, bayar dengan tanggal hari ini lalu ubah tanggal transaksi di halaman faktur.',
            'jadwal.before_or_equal' => 'Jadwal layanan paling jauh 30 hari ke depan.',
        ]);
        $d['tips'] = $d['tips'] ?? [];
        $d['items'] = $d['items'] ?? [];
        $d['payments'] = $d['payments'] ?? [];
        $d['trx'] = $d['trx'] ?? null;
        $d['customer_id'] = $d['customer_id'] ?? null;

        return $d;
    }

    // Hasil pratinjau tanpa field internal; baris cukup yang dibutuhkan layar
    private function hasil(array $r): array
    {
        $r['lines'] = array_map(fn ($l) => [
            'type' => $l['type'], 'name' => $l['name'], 'qty' => $l['qty'], 'price' => $l['price'], 'gross' => $l['gross'],
            'discount' => $l['discount'], 'kind' => $l['kind'], 'net' => $l['net'],
        ], $r['lines']);

        return $r;
    }

    // Agenda yang dibayar (?agenda=) atau customer terpilih (?customer=) mengisi keranjang saat Kasir dibuka
    private function prefill(Request $request, int $cabang): ?array
    {
        if ($aid = (int) $request->query('agenda')) {
            $a = DB::selectOne("SELECT id, customer_id FROM appointments WHERE id = ? AND branch_id = ? AND status IN ('arrived', 'in_progress')", [$aid, $cabang]);
            abort_unless($a, 404);
            $rows = DB::select('SELECT id, variant_id, package_item_id, therapist_id, options FROM appointment_items WHERE appointment_id = ? ORDER BY start_at, id', [$aid]);
            $tb = Agenda::tambahan(array_column($rows, 'id'));
            $items = array_map(fn ($i) => ['type' => 'service', 'variant_id' => (int) $i->variant_id, 'package_item_id' => $i->package_item_id ? (int) $i->package_item_id : null, 'therapist_id' => (int) $i->therapist_id, 'tambahan' => $tb[$i->id] ?? [], 'qty' => 1, 'options' => json_decode($i->options ?? '[]', true)], $rows);

            return ['customer_id' => (int) $a->customer_id, 'appointment_id' => (int) $a->id, 'items' => $items];
        }

        return ($cid = (int) $request->query('customer')) ? ['customer_id' => $cid, 'appointment_id' => null, 'items' => []] : null;
    }
}
