<?php

namespace App\Http\Controllers;

use App\Support\Audit;
use App\Support\Cabang;
use App\Support\Circle;
use App\Support\Etalase;
use App\Support\Jadwal;
use App\Support\Page;
use App\Support\Phone;
use App\Support\Setting;
use App\Support\Toko;
use App\Support\Voucher;
use App\Support\Wa;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

// Menu Toko Online per cabang: CS mengelola pesanan dan produk cabangnya sendiri, Admin semua cabang.
// Kupon, pengaturan toko (rekening), dan mutasi bank yang belum cocok hanya Admin. Settlement dan laporan ada di Analitik, bukan di sini.
class TokoController extends Controller
{
    private const STATUS = ['unpaid', 'paid', 'completed', 'expired', 'review', 'cancelled', 'refunded'];

    // CS hanya boleh menyentuh data cabangnya sendiri; data cabang lain dijawab 404 supaya tidak bisa ditebak.
    private function jaga(Request $request, ?object $baris): object
    {
        $u = $request->user();
        abort_unless($baris && ($u->role !== 'cs' || (int) $baris->branch_id === (int) $u->branch_id), 404);

        return $baris;
    }

    // Cabang terpilih diingat di sesi (Cabang::filter), sama dengan halaman admin lain; CS selalu cabangnya sendiri.
    private function cab(Request $request): ?int
    {
        return Cabang::filter($request);
    }

    // Pilihan cabang untuk dropdown: CS hanya cabangnya, Admin semua outlet
    private function cabangPilihan(Request $request): array
    {
        $u = $request->user();

        return $u->role === 'cs'
            ? DB::select('SELECT id, name FROM branches WHERE id = ?', [$u->branch_id])
            : DB::select("SELECT id, name FROM branches WHERE kind = 'outlet' ORDER BY name");
    }

    // ---------------------------------------------------------------- pesanan

    public function pesanan(Request $request)
    {
        $admin = $request->user()->role === 'admin';
        $cab = $this->cab($request);   // CS terkunci cabangnya, Admin ?cabang= atau semua
        $status = in_array($request->query('status'), self::STATUS, true) ? $request->query('status') : null;
        $q = trim((string) $request->query('q', ''));
        $where = ['1=1'];
        $bind = [];
        if ($cab) {
            $where[] = 'o.branch_id = ?';
            $bind[] = $cab;
        }
        if ($status) {
            $where[] = 'o.status = ?';
            $bind[] = $status;
        }
        if ($q !== '') {
            // pencarian tanpa angka tidak boleh ikut mencocokkan HP, karena '%%' cocok dengan semua nomor
            $angka = Phone::cari($q);
            $where[] = '(o.order_no LIKE ? OR o.buyer_name LIKE ?'.($angka !== '' ? ' OR o.buyer_phone LIKE ?' : '').')';
            array_push($bind, "%$q%", "%$q%", ...($angka !== '' ? ["%$angka%"] : []));
        }
        $hitung = collect(DB::select('SELECT status, COUNT(*) AS n FROM shop_orders'.($cab ? ' WHERE branch_id = ?' : '').' GROUP BY status', $cab ? [$cab] : []))->pluck('n', 'status');

        return Inertia::render('Toko/Pesanan', [
            'orders' => Page::of(
                "o.id, o.order_no, o.buyer_name, o.buyer_phone, o.payable_total, o.status, o.created_at, b.name AS branch, (SELECT GROUP_CONCAT(CONCAT(i.qty, 'x ', i.item_name) SEPARATOR ', ') FROM shop_order_items i WHERE i.order_id = o.id) AS items",
                'FROM shop_orders o JOIN branches b ON b.id = o.branch_id WHERE '.implode(' AND ', $where), $bind, 'o.id DESC', (int) $request->query('page', 1),
            ),
            'status' => $status, 'q' => $q, 'cabang' => $cab, 'branches' => $request->user()->role === 'cs' ? [] : $this->cabangPilihan($request),
            'counts' => array_merge(['all' => $hitung->sum()], $hitung->all()),
            // perlu dicek: pesanan review (semua role, cabangnya sendiri); uang masuk tanpa pesanan dan pesanan lunas tanpa pembayaran Transfer Moota
            // hanya Admin, karena mutasi yang belum cocok belum punya cabang.
            'cek' => [
                'mutasi' => $admin ? (int) DB::table('moota_mutations')->where('status', 'unmatched')->count() : 0,
                'review' => (int) ($hitung['review'] ?? 0),
                'tidakCocok' => $admin ? (int) DB::selectOne("SELECT COUNT(*) AS n FROM shop_orders o WHERE o.sale_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM sale_payments p WHERE p.sale_id = o.sale_id AND p.payment_method_id = ?)", [Toko::metode()])->n : 0,
            ],
            'mutasi' => $admin ? DB::select("SELECT id, amount, mutated_at, description FROM moota_mutations WHERE status = 'unmatched' ORDER BY id DESC LIMIT 20") : [],
        ]);
    }

    public function pesananShow(Request $request, int $id)
    {
        $o = $this->jaga($request, DB::selectOne('SELECT o.*, c.code AS coupon_code, b.name AS branch FROM shop_orders o LEFT JOIN shop_coupons c ON c.id = o.coupon_id JOIN branches b ON b.id = o.branch_id WHERE o.id = ?', [$id]));
        $kode = $o->sale_id ? DB::select('SELECT code, expires_on, status, name FROM voucher_codes WHERE sale_id = ? ORDER BY id', [$o->sale_id]) : [];
        $punyaMember = (bool) DB::selectOne("SELECT 1 AS x FROM shop_order_items WHERE order_id = ? AND kind = 'membership'", [$id]);
        $cocok = $o->buyer_phone ? DB::selectOne('SELECT id, name, member_id FROM customers WHERE phone = ?', [$o->buyer_phone]) : null;
        $pesanWa = fn ($c) => Wa::url($o->buyer_phone, Wa::pesan('voucher', ['nama' => $o->buyer_name, 'kode' => $c->code, 'berlaku' => Voucher::tgl($c->expires_on), 'cabang' => 'semua cabang Kimaya']));

        $items = DB::select('SELECT item_name, qty, price, discount, kind FROM shop_order_items WHERE order_id = ? ORDER BY id', [$id]);
        // Pesanan lewat kode Circle: anggota, komisi pada faktur (0 bila dibatalkan), dan tanda kemungkinan beli sendiri (HP pembeli = HP pemilik kode)
        $circle = null;
        if ($o->affiliate_id) {
            $circle = DB::selectOne("SELECT a.code, c.name,
                CAST(COALESCE((SELECT SUM(i.affiliate_commission_amount) FROM sale_items i WHERE i.sale_id = ? AND NOT EXISTS (SELECT 1 FROM affiliate_ledger l WHERE l.sale_item_id = i.id AND l.type = 'batal')), 0) AS SIGNED) AS komisi
                FROM affiliates a JOIN customers c ON c.id = a.customer_id WHERE a.id = ?", [$o->sale_id ?? 0, $o->affiliate_id]);
            $circle->sendiri = (bool) Circle::beliSendiri($o);
        }

        return Inertia::render('Toko/PesananShow', [
            'o' => $o,
            'items' => $items,
            'circle' => $circle,
            'waPembeli' => Wa::url($o->buyer_phone, self::waPesanan($o, $items, $kode)),
            'kode' => array_map(fn ($c) => [...(array) $c, 'wa' => $pesanWa($c)], $kode),
            'mutasi' => DB::selectOne('SELECT bank_id, moota_id, amount, mutated_at, description FROM moota_mutations WHERE order_id = ?', [$id]),
            'menungguAktivasi' => $punyaMember && $o->status === 'paid',
            'customerCocok' => $cocok,
            // mutasi yang bisa dipasangkan lewat Lunas manual (CS dan Admin): semua yang belum cocok, nominal sama di urutan atas
            'mutasiBebas' => DB::select("SELECT id, amount, mutated_at, description FROM moota_mutations WHERE status = 'unmatched' ORDER BY amount = ? DESC, id DESC LIMIT 30", [$o->payable_total]),
            'waMember' => $o->status === 'completed' && $punyaMember && $o->customer_id
                ? Wa::url($o->buyer_phone, 'Halo '.$o->buyer_name.', Magic Card Kimaya Experience Anda sudah aktif. Member ID: '.DB::table('customers')->where('id', $o->customer_id)->value('member_id').'. Terima kasih.') : null,
        ]);
    }

    private static function rp(int|string $n): string
    {
        return 'Rp'.number_format((int) $n, 0, ',', '.');
    }

    // Pesan follow-up WA ke pembeli: rincian item, harga, total, lalu langkah sesuai status pesanan dan tautan halaman pesanan.
    private static function waPesanan(object $o, array $items, array $kode): string
    {
        $t = Toko::atur();
        $baris = array_map(fn ($i) => '- '.$i->qty.'x '.$i->item_name.' @ '.self::rp($i->price).' = '.self::rp($i->price * $i->qty - $i->discount), $items);
        $batas = Jadwal::wib($o->expires_at)->format('d/m/Y H.i').' WIB';
        $s = "Halo {$o->buyer_name}, kami dari Kimaya Experience {$o->branch}.\n\nPesanan {$o->order_no}:\n".implode("\n", $baris)
            ."\n\nSubtotal: ".self::rp($o->subtotal)
            .($o->discount_total > 0 ? "\nDiskon".($o->coupon_code ? " ({$o->coupon_code})" : '').': -'.self::rp($o->discount_total) : '')
            ."\nKode unik: ".self::rp($o->unique_code)
            ."\nTotal bayar: ".self::rp($o->payable_total)."\n\n";
        $s .= match ($o->status) {
            'unpaid' => 'Mohon transfer tepat '.self::rp($o->payable_total)." (sampai 3 digit terakhir) ke {$t['bank']} {$t['account_no']} a/n {$t['account_name']} sebelum {$batas}. Pembayaran dikenali otomatis.",
            'expired' => "Batas bayar sudah lewat ({$batas}). Kalau Anda sudah transfer, balas pesan ini dengan bukti transfer, kami bantu cek.",
            'review' => 'Pembayaran sudah kami terima, tapi pesanan perlu dicek staf. Kami segera mengabari Anda.',
            'paid' => 'Pembayaran sudah kami terima. Magic Card Anda sedang kami aktifkan.',
            'completed' => "Pembayaran sudah kami terima. Kode voucher Anda:\n".implode("\n", array_map(fn ($c) => "- {$c->code} ({$c->name}, berlaku s/d ".Voucher::tgl($c->expires_on).')', $kode)),
            default => 'Pesanan ini sudah dibatalkan.',
        };

        return $s."\n\nDetail pesanan: ".Etalase::url('/pesanan/'.$o->token);
    }

    // Pesan follow-up WA keranjang tertinggal: isi keranjang + harga + total + tautan etalase cabangnya
    private static function waKeranjang(object $c): string
    {
        $baris = array_map(fn ($i) => '- '.$i['qty'].'x '.$i['name'].' @ '.self::rp($i['price']).' = '.self::rp($i['price'] * $i['qty']), json_decode($c->items, true) ?: []);

        return "Halo {$c->name}, kami dari Kimaya Experience {$c->branch}.\n\nKami lihat pesanan voucher Anda belum selesai:\n".implode("\n", $baris)
            ."\n\nTotal: ".self::rp($c->total)
            ."\n\nAda kendala saat memesan? Kami siap bantu. Lanjutkan pesanan di: ".Etalase::url('/').'?c='.$c->branch_code;
    }

    public function lunas(Request $request, int $id)
    {
        $o = $this->jaga($request, DB::selectOne('SELECT id, branch_id, payable_total FROM shop_orders WHERE id = ?', [$id]));
        $d = $request->validate(['note' => 'required|string|min:3|max:255', 'mutation_id' => 'nullable|integer']);
        // CS dan Admin boleh memasangkan mutasi yang nominalnya beda dari total bayar (keputusan 28 Nov), asal alasannya ditulis jelas.
        // Nominal mutasi dan selisihnya ikut tercatat di audit (Toko::lunas).
        $m = ! empty($d['mutation_id']) ? DB::selectOne('SELECT amount FROM moota_mutations WHERE id = ?', [$d['mutation_id']]) : null;
        if ($m && (int) $m->amount !== (int) $o->payable_total && mb_strlen(trim($d['note'])) < 10) {
            throw ValidationException::withMessages(['note' => 'Nominal mutasi beda dari total bayar. Tulis alasannya dengan jelas (minimal 10 huruf).']);
        }
        Toko::lunas($id, ['via' => 'manual', 'user_id' => $request->user()->id, 'note' => $d['note'], 'mutation_id' => $d['mutation_id'] ?? null, 'reference' => 'Lunas manual: '.$d['note']]);

        return back();
    }

    public function aktifkan(Request $request, int $id)
    {
        $this->jaga($request, DB::selectOne('SELECT id, branch_id FROM shop_orders WHERE id = ?', [$id]));
        $d = $request->validate(['customer_id' => 'nullable|integer', 'new_phone' => 'nullable|string|max:20']);
        Toko::aktifkan($id, $request->user()->id, $d);

        return back();
    }

    public function batal(Request $request, int $id)
    {
        $this->jaga($request, DB::selectOne('SELECT id, branch_id FROM shop_orders WHERE id = ?', [$id]));
        Toko::batal($id, $request->user()->id);

        return back();
    }

    // Mutasi yang memang bukan pembayaran pesanan (mis. setoran lain): ditandai diabaikan supaya tidak terus muncul. Hanya Admin (rute toko_admin).
    public function abaikan(Request $request, int $id)
    {
        DB::update("UPDATE moota_mutations SET status = 'ignored', decided_by = ?, decision_note = 'Bukan pembayaran pesanan', updated_at = NOW() WHERE id = ? AND status = 'unmatched'", [$request->user()->id, $id]);

        return back();
    }

    // ---------------------------------------------------------------- produk

    public function produk(Request $request)
    {
        $cab = $this->cab($request);
        $q = trim((string) $request->query('q', ''));

        return Inertia::render('Toko/Produk', [
            'products' => Page::of(
                "p.id, p.name, p.category, p.is_active, b.name AS branch, (SELECT COUNT(*) FROM shop_variants v WHERE v.product_id = p.id) AS variants, (SELECT MIN(v.price) FROM shop_variants v WHERE v.product_id = p.id AND v.is_active = 1) AS dari",
                'FROM shop_products p JOIN branches b ON b.id = p.branch_id WHERE p.name LIKE ?'.($cab ? ' AND p.branch_id = ?' : ''), $cab ? ["%$q%", $cab] : ["%$q%"], 'p.sort_order, p.id DESC', (int) $request->query('page', 1),
            ),
            'q' => $q, 'cabang' => $cab, 'branches' => $request->user()->role === 'cs' ? [] : $this->cabangPilihan($request),
        ]);
    }

    public function produkForm(Request $request, ?int $id = null)
    {
        $p = $id ? DB::selectOne('SELECT * FROM shop_products WHERE id = ?', [$id]) : null;
        abort_if($id && ! $p, 404);
        if ($p) {
            $this->jaga($request, $p);
        }
        $items = $id ? DB::select('SELECT v.*, (SELECT COUNT(*) FROM shop_order_items i WHERE i.variant_id = v.id) AS terjual FROM shop_variants v WHERE v.product_id = ? ORDER BY v.id', [$id]) : [];
        $pilihan = $this->cabangPilihan($request);

        return Inertia::render('Toko/ProdukForm', [
            'p' => $p, 'variants' => $items, 'branches' => $pilihan,
            // produk baru: CS cabangnya, Admin cabang yang sedang dipilih di daftar (atau cabang pertama)
            'cabangAwal' => $p ? (int) $p->branch_id : ($this->cab($request) ?? (int) ($pilihan[0]->id ?? 0)),
            // template beserta cabang berlakunya; browser menyaringnya mengikuti cabang yang dipilih, server memeriksa lagi saat simpan
            'templates' => array_map(fn ($t) => [...(array) $t, 'branch_ids' => $t->branch_ids ? array_map('intval', explode(',', $t->branch_ids)) : []],
                DB::select("SELECT t.id, t.name, t.type, t.sell_price, t.validity_mode, t.validity_days, t.valid_until, t.all_branches, (SELECT GROUP_CONCAT(b.branch_id) FROM voucher_template_branches b WHERE b.template_id = t.id) AS branch_ids FROM voucher_templates t WHERE t.is_active = 1 AND t.is_compliment = 0 ORDER BY t.name")),
        ]);
    }

    public function produkSimpan(Request $request, ?int $id = null)
    {
        $u = $request->user();
        $lama = $id ? $this->jaga($request, DB::selectOne('SELECT id, branch_id FROM shop_products WHERE id = ?', [$id])) : null;
        $d = $request->validate([
            'name' => 'required|string|max:255', 'category' => 'nullable|string|max:60', 'description' => 'nullable|string|max:5000', 'terms' => 'nullable|string|max:5000',
            'is_active' => 'boolean', 'image' => 'nullable|image|max:3072',
            'branch_id' => ['nullable', 'integer', Rule::exists('branches', 'id')->where('kind', 'outlet')],
            'variants' => 'required|array|min:1|max:20',
            'variants.*.id' => 'nullable|integer',
            'variants.*.kind' => ['required', Rule::in(['voucher', 'membership'])],
            'variants.*.voucher_template_id' => 'nullable|integer|exists:voucher_templates,id',
            'variants.*.duration_min' => 'nullable|integer|min:1|max:1440',
            'variants.*.price' => 'required|integer|min:1|max:100000000',          // tanpa pilihan tanpa harga (keputusan PIC)
            'variants.*.normal_price' => 'nullable|integer|min:1|max:100000000',
            'variants.*.stock' => 'nullable|integer|min:0|max:100000',
            'variants.*.is_active' => 'boolean',
        ]);
        // cabang produk: CS selalu cabangnya (isian browser diabaikan), Admin memilih
        $cabang = $u->role === 'cs' ? (int) $u->branch_id : (int) ($d['branch_id'] ?? $lama->branch_id ?? 0);
        if (! $cabang) {
            throw ValidationException::withMessages(['branch_id' => 'Pilih cabang produk ini.']);
        }
        foreach ($d['variants'] as $i => $v) {
            if ($v['kind'] === 'voucher' && empty($v['voucher_template_id'])) {
                throw ValidationException::withMessages(["variants.$i.voucher_template_id" => 'Pilih template voucher.']);
            }
            if ($v['kind'] === 'voucher') {
                $t = DB::selectOne('SELECT type, all_branches, min_amount, max_amount FROM voucher_templates WHERE id = ? AND is_active = 1 AND is_compliment = 0', [$v['voucher_template_id']]);
                if (! $t) {
                    throw ValidationException::withMessages(["variants.$i.voucher_template_id" => 'Template voucher tidak aktif.']);
                }
                // gift: harga varian = nominal saldo yang terbit, jadi harus dalam batas template
                if ($t->type === 'gift' && ($v['price'] < $t->min_amount || $v['price'] > $t->max_amount)) {
                    throw ValidationException::withMessages(["variants.$i.price" => 'Harga Gift Voucher = nominal saldo, harus antara Rp '.number_format($t->min_amount, 0, ',', '.').' dan Rp '.number_format($t->max_amount, 0, ',', '.').'.']);
                }
                // voucher yang dijual di cabang ini harus bisa dipakai di cabang ini
                if (! $t->all_branches && ! DB::selectOne('SELECT 1 AS x FROM voucher_template_branches WHERE template_id = ? AND branch_id = ?', [$v['voucher_template_id'], $cabang])) {
                    throw ValidationException::withMessages(["variants.$i.voucher_template_id" => 'Template ini tidak berlaku di cabang produk.']);
                }
            }
        }

        DB::transaction(function () use ($request, $d, $cabang, &$id) {
            $gambar = $id ? DB::table('shop_products')->where('id', $id)->value('images') : null;
            if ($f = $request->file('image')) {
                $nama = uniqid('p').'.'.$f->extension();
                $f->move(public_path('uploads/toko'), $nama);
                $gambar = json_encode(["/uploads/toko/$nama"]);
            }
            $kolom = [$cabang, $d['name'], $d['category'] ?? null, $d['description'] ?? null, $d['terms'] ?? null, $gambar, (int) ($d['is_active'] ?? 1)];
            if ($id) {
                DB::update('UPDATE shop_products SET branch_id = ?, name = ?, category = ?, description = ?, terms = ?, images = ?, is_active = ?, updated_at = NOW() WHERE id = ?', [...$kolom, $id]);
            } else {
                DB::insert('INSERT INTO shop_products (branch_id, name, category, description, terms, images, is_active, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, NOW(), NOW())', $kolom);
                $id = (int) DB::getPdo()->lastInsertId();
            }

            $ada = array_column(DB::select('SELECT id FROM shop_variants WHERE product_id = ? FOR UPDATE', [$id]), 'id');
            $dikirim = [];
            foreach ($d['variants'] as $v) {
                $baris = [$v['kind'], $v['kind'] === 'voucher' ? $v['voucher_template_id'] : null, $v['duration_min'] ?? null, $v['price'], $v['normal_price'] ?? null, $v['stock'] ?? null, (int) ($v['is_active'] ?? 1)];
                if (! empty($v['id']) && in_array((int) $v['id'], $ada, true)) {
                    DB::update('UPDATE shop_variants SET kind = ?, voucher_template_id = ?, duration_min = ?, price = ?, normal_price = ?, stock = ?, is_active = ?, updated_at = NOW() WHERE id = ?', [...$baris, $v['id']]);
                    $dikirim[] = (int) $v['id'];
                } else {
                    DB::insert('INSERT INTO shop_variants (product_id, kind, voucher_template_id, duration_min, price, normal_price, stock, is_active, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())', [$id, ...$baris]);
                }
            }
            // varian yang dihapus dari form: hapus bila belum pernah terjual, bila sudah pernah jadi nonaktif (FK RESTRICT menjaga riwayat)
            foreach (array_diff($ada, $dikirim) as $vid) {
                DB::selectOne('SELECT 1 AS x FROM shop_order_items WHERE variant_id = ? LIMIT 1', [$vid])
                    ? DB::update('UPDATE shop_variants SET is_active = 0, updated_at = NOW() WHERE id = ?', [$vid])
                    : DB::delete('DELETE FROM shop_variants WHERE id = ?', [$vid]);
            }
        });

        return redirect('/toko/produk');
    }

    // ---------------------------------------------------------------- kupon

    public function kupon(Request $request)
    {
        return Inertia::render('Toko/Kupon', [
            'coupons' => Page::of('id, code, type, value, max_discount, min_order, max_uses, used_count, valid_until, is_active', 'FROM shop_coupons', [], 'id DESC', (int) $request->query('page', 1)),
        ]);
    }

    public function kuponSimpan(Request $request, ?int $id = null)
    {
        $d = $request->validate([
            'code' => ['required', 'string', 'max:32', 'regex:/^[A-Za-z0-9_-]+$/', Rule::unique('shop_coupons', 'code')->ignore($id)],
            'type' => ['required', Rule::in(['percent', 'nominal'])],
            'value' => 'required|integer|min:1|max:100000000',
            'max_discount' => 'nullable|integer|min:1', 'min_order' => 'nullable|integer|min:1', 'max_uses' => 'nullable|integer|min:1',
            'valid_until' => 'nullable|date_format:Y-m-d', 'is_active' => 'boolean',
        ]);
        if ($d['type'] === 'percent' && $d['value'] > 100) {
            throw ValidationException::withMessages(['value' => 'Persen maksimal 100.']);
        }
        $kolom = [strtoupper($d['code']), $d['type'], $d['value'], $d['type'] === 'percent' ? ($d['max_discount'] ?? null) : null, $d['min_order'] ?? null, $d['max_uses'] ?? null, $d['valid_until'] ?? null, (int) ($d['is_active'] ?? 1)];
        if ($id) {
            abort_unless(DB::table('shop_coupons')->where('id', $id)->exists(), 404);
            DB::update('UPDATE shop_coupons SET code = ?, type = ?, value = ?, max_discount = ?, min_order = ?, max_uses = ?, valid_until = ?, is_active = ?, updated_at = NOW() WHERE id = ?', [...$kolom, $id]);
        } else {
            DB::insert('INSERT INTO shop_coupons (code, type, value, max_discount, min_order, max_uses, valid_until, is_active, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())', $kolom);
        }

        return back();
    }

    // ---------------------------------------------------------------- belum selesai (keranjang tertinggal)

    public function belum(Request $request)
    {
        $cab = $this->cab($request);
        $carts = Page::of('c.id, c.name, c.phone, c.items, c.total, c.last_active_at, c.contacted_at, b.name AS branch, b.code AS branch_code', 'FROM shop_carts c JOIN branches b ON b.id = c.branch_id'.($cab ? ' WHERE c.branch_id = ?' : ''), $cab ? [$cab] : [], 'c.last_active_at DESC', (int) $request->query('page', 1));
        $carts['rows'] = array_map(fn ($c) => (object) [...(array) $c, 'wa' => Wa::url($c->phone, self::waKeranjang($c))], $carts['rows']);

        return Inertia::render('Toko/Belum', [
            'carts' => $carts,
            'wa' => Setting::get('toko')['wa_cs'], 'cabang' => $cab, 'branches' => $request->user()->role === 'cs' ? [] : $this->cabangPilihan($request),
        ]);
    }

    public function dihubungi(Request $request, int $id)
    {
        $this->jaga($request, DB::selectOne('SELECT id, branch_id FROM shop_carts WHERE id = ?', [$id]));
        DB::update('UPDATE shop_carts SET contacted_at = NOW(), contacted_by = ? WHERE id = ?', [$request->user()->id, $id]);

        return back();
    }

    // ---------------------------------------------------------------- pengaturan toko

    public function pengaturan()
    {
        return Inertia::render('Toko/Pengaturan', ['s' => Toko::atur()]);
    }

    public function pengaturanSimpan(Request $request)
    {
        $d = $request->validate([
            'expire_hours' => 'required|integer|min:1|max:72', 'bank' => 'required|string|max:60', 'account_no' => 'required|string|max:40',
            'account_name' => 'required|string|max:100', 'wa_cs' => 'nullable|string|max:20',
        ]);
        Setting::put('toko', $d);
        Audit::catat($request->user()->id, 'toko.pengaturan', 'settings', null, null, $d);

        return back();
    }
}
