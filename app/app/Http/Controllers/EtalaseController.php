<?php

namespace App\Http\Controllers;

use App\Http\Middleware\CircleRef;
use App\Support\Circle;
use App\Support\Etalase;
use App\Support\Jadwal;
use App\Support\Phone;
use App\Support\Toko;
use App\Support\Voucher;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

// Halaman publik pembeli (tanpa login): katalog, produk, checkout, halaman bayar dan status pesanan.
// Satu-satunya "kunci" pembeli adalah token acak di alamat halaman status, jadi pesanan orang lain tidak bisa ditebak.
class EtalaseController extends Controller
{
    // Pembeli memilih cabang dulu (?c=KODE); produk, stok, dan pesanan mengikuti cabang itu. Bila hanya satu cabang yang berjualan, langsung dipakai.
    public function katalog(Request $request)
    {
        $cabangs = DB::select("SELECT b.id, b.code, b.name FROM branches b WHERE b.kind = 'outlet' AND b.is_active = 1
            AND EXISTS (SELECT 1 FROM shop_products p WHERE p.branch_id = b.id AND p.is_active = 1 AND EXISTS (SELECT 1 FROM shop_variants v WHERE v.product_id = p.id AND v.is_active = 1)) ORDER BY b.name");
        $kode = strtoupper(trim((string) $request->query('c', '')));
        $pilih = collect($cabangs)->firstWhere('code', $kode) ?? (count($cabangs) === 1 ? $cabangs[0] : null);
        $q = trim((string) $request->query('q', ''));   // kolom cari di header: nama produk mengandung kata ini
        $produk = $pilih ? DB::select('SELECT p.id, p.name, p.category, p.images, (SELECT MIN(v.price) FROM shop_variants v WHERE v.product_id = p.id AND v.is_active = 1) AS dari,
                (SELECT v.normal_price FROM shop_variants v WHERE v.product_id = p.id AND v.is_active = 1 ORDER BY v.price LIMIT 1) AS normal,
                (SELECT COUNT(*) FROM shop_variants v WHERE v.product_id = p.id AND v.is_active = 1) AS varian
                FROM shop_products p WHERE p.branch_id = ? AND p.is_active = 1 AND EXISTS (SELECT 1 FROM shop_variants v WHERE v.product_id = p.id AND v.is_active = 1)'.($q !== '' ? ' AND p.name LIKE ?' : '').' ORDER BY p.sort_order, p.id DESC', $q !== '' ? [$pilih->id, '%'.addcslashes($q, '%_\\').'%'] : [$pilih->id]) : [];

        return Inertia::render('Etalase/Katalog', ['cabangs' => $cabangs, 'cabang' => $pilih, 'products' => $this->diskonKatalog($request, $produk), 'q' => $q]);
    }

    // Kode Circle yang sedang terpasang dan sah (status aktif); null bila tidak ada. Sudah dinilai oleh middleware CircleRef.
    private function circleAktif(Request $request): ?string
    {
        $c = $request->attributes->get('circle');

        return $c && $c['status'] === 'aktif' ? $c['code'] : null;
    }

    // Tiap produk mendapat circle_diskon: potongan Circle (Rp per voucher) untuk varian TERMURAH-nya, yang harganya tampil sebagai "Mulai". 0 bila tidak ada kode atau voucher tidak ikut.
    private function diskonKatalog(Request $request, array $produk): array
    {
        if (! $produk || ! $this->circleAktif($request)) {
            return array_map(fn ($p) => [...(array) $p, 'circle_diskon' => 0], $produk);
        }
        $in = implode(',', array_fill(0, count($produk), '?'));
        $v = DB::select("SELECT v.product_id, v.price, t.affiliate_enabled, t.affiliate_discount_type, t.affiliate_discount_value FROM shop_variants v
            JOIN voucher_templates t ON t.id = v.voucher_template_id WHERE v.is_active = 1 AND v.kind = 'voucher' AND v.product_id IN ($in)", array_column($produk, 'id'));

        return array_map(function ($p) use ($v) {
            $d = array_map(fn ($x) => Circle::diskon($x, (int) $x->price), array_filter($v, fn ($x) => (int) $x->product_id === (int) $p->id && (int) $x->price === (int) $p->dari));

            return [...(array) $p, 'circle_diskon' => $d ? max($d) : 0];
        }, $produk);
    }

    public function produk(Request $request, int $id)
    {
        $p = DB::selectOne("SELECT p.id, p.name, p.category, p.description, p.terms, p.images, b.code AS cabang_code, b.name AS cabang_name FROM shop_products p JOIN branches b ON b.id = p.branch_id
            WHERE p.id = ? AND p.is_active = 1 AND b.kind = 'outlet' AND b.is_active = 1", [$id]);
        abort_unless($p, 404);
        $v = DB::select('SELECT v.id, v.kind, v.duration_min, v.price, v.normal_price, v.stock, t.validity_mode, t.validity_days, t.valid_until, t.affiliate_enabled, t.affiliate_discount_type, t.affiliate_discount_value FROM shop_variants v
            LEFT JOIN voucher_templates t ON t.id = v.voucher_template_id WHERE v.product_id = ? AND v.is_active = 1 ORDER BY v.duration_min, v.price', [$id]);

        $kode = $this->circleAktif($request);

        return Inertia::render('Etalase/Produk', ['p' => $p, 'variants' => array_map(fn ($x) => [
            'id' => $x->id, 'kind' => $x->kind, 'duration_min' => $x->duration_min, 'price' => $x->price, 'normal_price' => $x->normal_price,
            'masa' => $this->masa($x), 'habis' => $x->stock !== null && $x->stock < 1,
            'circle_diskon' => $kode && $x->kind === 'voucher' ? Circle::diskon($x, (int) $x->price) : 0,   // Rp per voucher; kolom template tidak ikut dikirim ke browser
        ], $v)]);
    }

    // "Berlaku sampai 31 Des 2026" / "Berlaku 90 hari sejak dibayar" / Magic Card seumur hidup
    private function masa(object $v): string
    {
        if ($v->kind === 'membership') {
            return 'Berlaku seumur hidup';
        }

        return $v->validity_mode === 'date' ? 'Berlaku sampai '.Voucher::tgl($v->valid_until) : "Berlaku {$v->validity_days} hari sejak dibayar";
    }

    // ?i=12:2,15:1 -> rincian keranjang dari harga di database (harga dari browser tidak pernah dipercaya).
    // Satu pesanan hanya untuk satu cabang: cabang barang pertama dipakai, barang cabang lain dibuang dan pembeli diberi tahu.
    public function checkout(Request $request)
    {
        $baris = [];
        $cabang = null;
        $dibuang = false;
        $kode = $this->circleAktif($request);
        foreach (explode(',', (string) $request->query('i', '')) as $pasang) {
            [$id, $qty] = array_pad(explode(':', $pasang), 2, 0);
            $v = DB::selectOne("SELECT v.id, v.kind, v.duration_min, v.price, p.name, b.id AS cab_id, b.code AS cab_code, b.name AS cab_name, t.affiliate_enabled, t.affiliate_discount_type, t.affiliate_discount_value
                FROM shop_variants v JOIN shop_products p ON p.id = v.product_id JOIN branches b ON b.id = p.branch_id LEFT JOIN voucher_templates t ON t.id = v.voucher_template_id
                WHERE v.id = ? AND v.is_active = 1 AND p.is_active = 1 AND b.kind = 'outlet' AND b.is_active = 1", [(int) $id]);
            if (! $v || (int) $qty < 1) {
                continue;
            }
            $cabang ??= ['id' => (int) $v->cab_id, 'code' => $v->cab_code, 'name' => $v->cab_name];
            if ((int) $v->cab_id !== $cabang['id']) {
                $dibuang = true;

                continue;
            }
            $baris[] = ['variant_id' => (int) $v->id, 'name' => $v->name.($v->duration_min ? " {$v->duration_min} menit" : ''), 'price' => (int) $v->price, 'qty' => min((int) $qty, 20), 'kind' => $v->kind,
                'circle_diskon' => $kode && $v->kind === 'voucher' ? Circle::diskon($v, (int) $v->price) : 0];   // Rp per voucher; total sebenarnya dihitung ulang di Toko::pesan
        }

        // member yang sedang masuk: nama, HP, tanggal lahir terisi otomatis (tetap bisa diubah)
        $id = $request->session()->get('member_customer_id');

        return Inertia::render('Etalase/Checkout', ['items' => $baris, 'cabang' => $cabang, 'dibuang' => $dibuang, 'adaMember' => (bool) array_filter($baris, fn ($b) => $b['kind'] === 'membership'),
            'isi' => $id ? DB::selectOne('SELECT name, phone, birth_date FROM customers WHERE id = ?', [$id]) : null]);
    }

    // Dipanggil dari halaman checkout saat nama dan HP sudah terisi: keranjang tertinggal untuk tab "Belum selesai"
    public function keranjang(Request $request)
    {
        $d = $request->validate(['name' => 'required|string|max:100', 'phone' => 'required|string|max:20', 'items' => 'required|array|min:1|max:20', 'items.*.name' => 'required|string|max:200', 'items.*.qty' => 'required|integer|min:1|max:20', 'items.*.price' => 'required|integer|min:0', 'branch_id' => ['required', 'integer', Rule::exists('branches', 'id')->where('kind', 'outlet')]]);
        $hp = Phone::normalize($d['phone']);
        if ($hp) {
            $total = array_sum(array_map(fn ($i) => $i['price'] * $i['qty'], $d['items']));
            DB::statement('INSERT INTO shop_carts (phone, branch_id, name, items, total, last_active_at) VALUES (?, ?, ?, ?, ?, NOW()) ON DUPLICATE KEY UPDATE branch_id = VALUES(branch_id), name = VALUES(name), items = VALUES(items), total = VALUES(total), last_active_at = NOW(), contacted_at = NULL, contacted_by = NULL',
                [$hp, $d['branch_id'], trim($d['name']), json_encode($d['items']), $total]);
        }

        return response()->noContent();
    }

    // Halaman statis (Tentang Kami, Syarat & Ketentuan, Kebijakan Privasi, Kontak). Teksnya ada di Pages/Etalase/Halaman.tsx;
    // data yang bisa berubah (cabang, WA CS, batas bayar) dikirim dari sini supaya tidak ditulis ganda.
    public function halaman(string $halaman)
    {
        $toko = Toko::atur();

        return Inertia::render('Etalase/Halaman', [
            'halaman' => $halaman,
            'cabangs' => DB::select("SELECT name, address, phone, opening_hours FROM branches WHERE kind = 'outlet' AND is_active = 1 ORDER BY name"),
            'waCs' => Phone::normalize($toko['wa_cs']),
            'jamBayar' => (int) $toko['expire_hours'],
        ]);
    }

    public function pesan(Request $request)
    {
        $d = $request->validate(['name' => 'required|string|max:100', 'phone' => 'required|string|max:20', 'birth_date' => 'nullable|date_format:Y-m-d', 'coupon' => 'nullable|string|max:32',
            'items' => 'required|array|min:1|max:20', 'items.*.variant_id' => 'required|integer', 'items.*.qty' => 'required|integer|min:1|max:20']);
        // kode Circle dari link dan member yang sedang masuk datang dari cookie dan sesi di server, tidak dari formulir
        $o = Toko::pesan([...$d, 'ref' => $this->circleAktif($request), 'member_customer_id' => $request->session()->get('member_customer_id')]);

        return redirect(Etalase::base()."/pesanan/{$o->token}");
    }

    // "Lepas kode" / "Tutup" di banner Circle: cookie dihapus, lalu kembali ke halaman asal tanpa ?ref= (kalau ?ref= ikut, kode terpasang lagi).
    public function lepasKode(Request $request)
    {
        Cookie::queue(Cookie::forget(CircleRef::COOKIE));
        $u = parse_url((string) $request->headers->get('referer'));
        parse_str($u['query'] ?? '', $q);
        unset($q['ref']);

        return redirect('/'.ltrim($u['path'] ?? '', '/').($q ? '?'.http_build_query($q) : ''));   // ltrim: path "//host" tidak boleh jadi alamat luar
    }

    // Unduh faktur + data voucher (PDF). Hanya untuk pesanan yang sudah selesai, dan hanya lewat token pesanan itu.
    public function faktur(string $token)
    {
        $o = DB::selectOne('SELECT id, order_no, buyer_name, buyer_phone, discount_total, unique_code, payable_total, status, sale_id, customer_id, branch_id FROM shop_orders WHERE token = ?', [$token]);
        abort_unless($o && $o->status === 'completed' && $o->sale_id, 404);
        $faktur = DB::selectOne('SELECT invoice_no, sold_at FROM sales WHERE id = ?', [$o->sale_id]);
        $kode = array_map(fn ($c) => (object) [...(array) $c, 'berlaku' => Voucher::tgl($c->expires_on)],
            DB::select("SELECT code, name, expires_on, status FROM voucher_codes WHERE sale_id = ? AND status IN ('active', 'used') ORDER BY id", [$o->sale_id]));

        return Pdf::loadView('pdf.faktur', [
            'o' => $o, 'faktur' => $faktur, 'kode' => $kode,
            'items' => DB::select('SELECT item_name, qty, price FROM shop_order_items WHERE order_id = ? ORDER BY id', [$o->id]),
            'cabang' => DB::table('branches')->where('id', $o->branch_id)->value('name'),
            'tgl' => Jadwal::wib($faktur->sold_at)->format('d/m/Y H.i').' WIB',
            'memberId' => $o->customer_id ? DB::table('customers')->where('id', $o->customer_id)->value('member_id') : null,
        ])->setPaper('a4')->download('faktur-'.$o->order_no.'.pdf');
    }

    // Pembeli membatalkan pesanannya sendiri dari halaman bayar; hanya selama belum dibayar. Stok dan kupon kembali.
    public function batal(string $token)
    {
        $o = DB::selectOne('SELECT id, status FROM shop_orders WHERE token = ?', [$token]);
        abort_unless($o, 404);
        if ($o->status === 'unpaid') {
            Toko::batal($o->id);
        }

        return redirect(Etalase::base()."/pesanan/$token");
    }

    public function pesanan(string $token)
    {
        $o = DB::selectOne('SELECT id, order_no, buyer_name, status, subtotal, discount_total, unique_code, payable_total, expires_at, sale_id, customer_id, (SELECT a.code FROM affiliates a WHERE a.id = shop_orders.affiliate_id) AS circle_code FROM shop_orders WHERE token = ?', [$token]);
        abort_unless($o, 404);
        $selesai = $o->status === 'completed';

        return Inertia::render('Etalase/Pesanan', [
            'o' => collect((array) $o)->except(['sale_id', 'customer_id', 'id'])->all(),
            'items' => DB::select('SELECT item_name, qty, price, discount, kind FROM shop_order_items WHERE order_id = ? ORDER BY id', [$o->id]),
            // kode voucher hanya tampil di halaman bertoken ini, setelah pesanan selesai
            'kode' => $selesai && $o->sale_id ? DB::select("SELECT code, name, expires_on FROM voucher_codes WHERE sale_id = ? AND status <> 'cancelled' ORDER BY id", [$o->sale_id]) : [],
            'memberId' => $selesai && $o->customer_id ? DB::table('customers')->where('id', $o->customer_id)->value('member_id') : null,
            'toko' => Toko::atur(),
            'sekarang' => now()->toDateTimeString(), 'token' => $token,
        ]);
    }
}
