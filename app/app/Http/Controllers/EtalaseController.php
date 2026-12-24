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
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

// Halaman publik pembeli (tanpa login): katalog, produk, checkout, halaman bayar dan status pesanan.
// Satu-satunya "kunci" pembeli adalah token acak di alamat halaman status, jadi pesanan orang lain tidak bisa ditebak.
class EtalaseController extends Controller
{
    // Pembeli memilih cabang dulu (?c=KODE); voucher, Magic Card, dan pesanan mengikuti cabang itu. Bila hanya satu cabang yang berjualan, langsung dipakai.
    public function katalog(Request $request)
    {
        return Inertia::render('Etalase/Katalog', [...$this->dataKatalog($request), 'booking' => $this->dataBooking($request)]);
    }

    // Katalog lengkap (halaman publik hanya menampilkan cuplikannya)
    public function katalogSemua(Request $request)
    {
        return Inertia::render('Etalase/SemuaVoucher', $this->dataKatalog($request));
    }

    // Katalog di dalam area member (tanpa bagian landing)
    public function katalogMember(Request $request)
    {
        return Inertia::render('Etalase/Member/Katalog', [...MemberController::dasar($request->attributes->get('customer')), ...$this->dataKatalog($request)]);
    }

    public function dataKatalog(Request $request): array   // dipakai juga beranda member
    {
        // satu query kecil per cabang outlet (kini 8 cabang)
        $cabangs = array_values(array_filter(
            DB::select("SELECT id, code, name FROM branches WHERE kind = 'outlet' AND is_active = 1 ORDER BY name"),
            fn ($b) => $this->voucherDijual($b->id, ' LIMIT 1') || $this->magicCard($b->id)));
        $kode = strtoupper(trim((string) $request->query('c', '')));
        // tanpa ?c= : cabang yang terakhir dipilih di browser ini, lalu cabang member yang sedang masuk
        $member = $request->session()->get('member_customer_id');
        $ingat = $request->session()->get('etalase_cabang') ?? ($member ? DB::table('customers')->where('id', $member)->value('branch_id') : null);
        $pilih = collect($cabangs)->firstWhere('code', $kode) ?? collect($cabangs)->firstWhere('id', $ingat) ?? (count($cabangs) === 1 ? $cabangs[0] : null);
        if ($kode && $pilih?->code === $kode) {
            $request->session()->put('etalase_cabang', $pilih->id);
        }
        $circle = $this->circleAktif($request);
        $produk = [];
        if ($pilih) {
            foreach ($this->magicCard($pilih->id) as $p) {
                $produk[] = ['id' => (string) $p->id, 'keranjang' => "v{$p->variant_id}", 'name' => $p->name, 'category' => $p->category, 'image' => json_decode($p->images ?? '[]', true)[0] ?? null,
                    'harga' => (int) $p->price, 'normal' => $p->normal_price, 'isi' => 'Member', 'masa' => 'Berlaku seumur hidup', 'habis' => $p->stock !== null && $p->stock < 1, 'circle_diskon' => 0];
            }
            foreach ($this->voucherDijual($pilih->id) as $t) {
                $produk[] = $this->kartuProduk($t, $circle);
            }
        }

        return ['cabangs' => $cabangs, 'cabang' => $pilih, 'products' => $produk];
    }

    // Voucher yang sedang dijual online di cabang ini, langsung dari template (syarat, harga, dan kuota sama dengan yang dipakai saat memesan)
    private function voucherDijual(int $cabang, string $ekor = ' ORDER BY category IS NULL, category, name'): array
    {
        $h = Voucher::hariIni();

        return DB::select('SELECT *, '.Voucher::TERJUAL.' AS terjual FROM voucher_templates WHERE '.Voucher::SYARAT_ONLINE.$ekor, [$h, $h, $h, $cabang]);
    }

    // Magic Card yang dijual di cabang ini (dikelola di Member App > Produk)
    private function magicCard(int $cabang): array
    {
        return DB::select("SELECT p.id, p.name, p.category, p.images, v.id AS variant_id, v.price, v.normal_price, v.stock FROM shop_products p JOIN shop_variants v ON v.product_id = p.id
            WHERE p.branch_id = ? AND p.is_active = 1 AND v.is_active = 1 AND v.kind = 'membership' ORDER BY p.sort_order, p.id DESC", [$cabang]);
    }

    // Bagian kartu voucher yang sama di katalog dan halaman produk. circle_diskon = potongan Circle (Rp per voucher), 0 bila tidak ada kode atau voucher tidak ikut.
    private function kartu(object $t, ?string $circle): array
    {
        return ['isi' => Voucher::isiTeks($t), 'masa' => Toko::masa($t)['label'], 'habis' => $t->quota !== null && $t->terjual >= $t->quota,
            'circle_diskon' => $circle ? Circle::diskon($t, (int) $t->sell_price) : 0];
    }

    private function kartuProduk(object $t, ?string $circle): array
    {
        return ['id' => "t{$t->id}", 'name' => $t->name, 'category' => $t->category, 'image' => $t->image,
            'harga' => (int) $t->sell_price, 'normal' => $t->normal_price, ...$this->kartu($t, $circle)];
    }

    // Kode Circle yang sedang terpasang dan sah (status aktif); null bila tidak ada. Sudah dinilai oleh middleware CircleRef.
    private function circleAktif(Request $request): ?string
    {
        $c = $request->attributes->get('circle');

        return $c && $c['status'] === 'aktif' ? $c['code'] : null;
    }

    // /produk/t12?c=SBY = voucher (template 12) di cabang SBY; /produk/5 = Magic Card
    public function produk(Request $request, string $id)
    {
        if ($id[0] === 't') {
            $b = DB::selectOne("SELECT id, code, name FROM branches WHERE code = ? AND kind = 'outlet' AND is_active = 1", [strtoupper((string) $request->query('c', ''))]);
            if (! $b) {
                return redirect(Etalase::base() ?: '/');   // tautan tanpa cabang: pilih cabang dulu di katalog
            }
            $dijual = collect($this->voucherDijual($b->id));
            $t = $dijual->firstWhere('id', (int) substr($id, 1));
            abort_unless($t, 404);
            $circle = $this->circleAktif($request);

            return Inertia::render('Etalase/Produk', [
                'p' => ['name' => $t->name, 'category' => $t->category, 'description' => $t->description, 'terms' => null, 'image' => $t->image, 'cabang_code' => $b->code, 'cabang_name' => $b->name, 'rincian' => Voucher::rincian($t)],
                'variants' => [['id' => $id, 'kind' => 'voucher', 'price' => (int) $t->sell_price, 'normal_price' => $t->normal_price, ...$this->kartu($t, $circle)]],
                'lain' => $dijual->where('id', '!=', $t->id)->take(4)->map(fn ($x) => $this->kartuProduk($x, $circle))->values(),
            ]);
        }
        $p = DB::selectOne("SELECT p.id, p.name, p.category, p.description, p.terms, p.images, p.branch_id, b.code AS cabang_code, b.name AS cabang_name FROM shop_products p JOIN branches b ON b.id = p.branch_id
            WHERE p.id = ? AND p.is_active = 1 AND b.kind = 'outlet' AND b.is_active = 1", [(int) $id]);
        $v = $p ? array_filter($this->magicCard($p->branch_id), fn ($x) => $x->id === $p->id) : [];
        abort_unless($v, 404);

        return Inertia::render('Etalase/Produk', [
            'p' => ['name' => $p->name, 'category' => $p->category, 'description' => $p->description, 'terms' => $p->terms, 'image' => json_decode($p->images ?? '[]', true)[0] ?? null, 'cabang_code' => $p->cabang_code, 'cabang_name' => $p->cabang_name, 'rincian' => []],
            'variants' => array_map(fn ($x) => ['id' => "v{$x->variant_id}", 'kind' => 'membership', 'price' => (int) $x->price, 'normal_price' => $x->normal_price, 'isi' => 'Member', 'masa' => 'Berlaku seumur hidup',
                'habis' => $x->stock !== null && $x->stock < 1, 'circle_diskon' => 0], array_values($v)),
            'lain' => [],
        ]);
    }

    // ?c=SBY&i=t12:2,v5:1 -> rincian keranjang dari harga di database (harga dari browser tidak pernah dipercaya). t = voucher, v (atau tanpa huruf) = Magic Card.
    // Satu pesanan hanya untuk satu cabang: barang yang tidak dijual di cabang itu dibuang dan pembeli diberi tahu.
    public function checkout(Request $request)
    {
        $baris = [];
        $dibuang = false;
        $kode = $this->circleAktif($request);
        $cabang = DB::selectOne("SELECT id, code, name FROM branches WHERE code = ? AND kind = 'outlet' AND is_active = 1", [strtoupper((string) $request->query('c', ''))]);
        $voucher = $cabang ? collect($this->voucherDijual($cabang->id))->keyBy('id') : collect();
        $kartu = $cabang ? collect($this->magicCard($cabang->id))->keyBy('variant_id') : collect();
        preg_match_all('/([tv]?)(\d+):(\d+)/', (string) $request->query('i', ''), $isi, PREG_SET_ORDER);
        foreach ($isi as [, $huruf, $id, $qty]) {
            if ((int) $qty < 1) {
                continue;
            }
            $x = $huruf === 't' ? $voucher->get((int) $id) : $kartu->get((int) $id);
            if (! $x) {
                $dibuang = true;

                continue;
            }
            $baris[] = $huruf === 't'
                ? ['key' => "t$id", 'template_id' => (int) $id, 'name' => $x->name, 'price' => (int) $x->sell_price, 'qty' => min((int) $qty, 20), 'kind' => 'voucher',
                    'circle_diskon' => $kode ? Circle::diskon($x, (int) $x->sell_price) : 0]   // Rp per voucher; total sebenarnya dihitung ulang di Toko::pesan
                : ['key' => "v$id", 'variant_id' => (int) $id, 'name' => $x->name, 'price' => (int) $x->price, 'qty' => 1, 'kind' => 'membership', 'circle_diskon' => 0];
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
            'jamBayar' => (int) $toko['expire_hours'],
        ]);
    }

    public function pesan(Request $request)
    {
        $d = $request->validate(['name' => 'required|string|max:100', 'phone' => 'required|string|max:20', 'birth_date' => 'nullable|date_format:Y-m-d', 'coupon' => 'nullable|string|max:32', 'branch_id' => 'required|integer',
            'items' => 'required|array|min:1|max:20', 'items.*.template_id' => 'nullable|integer', 'items.*.variant_id' => 'required_without:items.*.template_id|nullable|integer', 'items.*.qty' => 'required|integer|min:1|max:20']);
        // kode Circle dari link dan member yang sedang masuk datang dari cookie dan sesi di server, tidak dari formulir
        $o = Toko::pesan([...$d, 'ref' => $this->circleAktif($request), 'member_customer_id' => $request->session()->get('member_customer_id')]);

        return redirect(Etalase::base()."/pesanan/{$o->token}");
    }

    // Form permintaan jadwal: isiannya hanya dirangkai jadi pesan WhatsApp ke cabang, tidak disimpan dan tidak mengecek slot
    public function booking(Request $request)
    {
        return Inertia::render('Etalase/Booking', $this->dataBooking($request));
    }

    private function dataBooking(Request $request): array
    {
        $layanan = collect(DB::select('SELECT s.branch_id, s.name, v.duration_min FROM services s JOIN service_variants v ON v.service_id = s.id AND v.is_active = 1 ORDER BY s.name, v.duration_min'))->groupBy('branch_id');
        $pusat = Phone::normalize(Toko::atur()['wa_cs']);
        $cabangs = [];
        foreach (DB::select("SELECT id, name, phone, opening_hours FROM branches WHERE kind = 'outlet' AND is_active = 1 ORDER BY name") as $b) {
            if ($wa = Phone::normalize($b->phone) ?? $pusat) {   // cabang tanpa nomor WA memakai nomor pusat
                $cabangs[] = ['id' => $b->id, 'nama' => $b->name, 'wa' => $wa, 'jam' => $b->opening_hours,
                    'layanan' => ($layanan[$b->id] ?? collect())->map(fn ($l) => "{$l->name} {$l->duration_min}\"")->unique()->values()];
            }
        }

        return ['cabangs' => $cabangs, 'hariIni' => Voucher::hariIni(), 'nama' => $request->session()->get('member_nama') ?? ''];
    }

    // ---- klaim voucher lewat link (jenis Promo tautan), tanpa login. Tetap jalan walau Toko Online dimatikan.

    public function klaim(Request $request, string $slug)
    {
        $t = DB::selectOne('SELECT * FROM voucher_templates WHERE claim_slug = ?', [$slug]);
        abort_unless($t, 404);
        $link = $t->kind === 'link';
        [$beli, $info] = $link ? [[], null] : $this->caraDapat($t);
        // kode hanya tampil di browser yang mengklaim (sesi), jadi halaman boleh dimuat ulang tanpa kodenya hilang
        $kode = $request->session()->get("klaim.{$t->id}");
        $k = $kode ? DB::selectOne("SELECT code, expires_on, recipient_name FROM voucher_codes WHERE code = ? AND template_id = ? AND status <> 'cancelled'", [$kode, $t->id]) : null;

        return Inertia::render('Etalase/Klaim', [
            't' => ['slug' => $slug, 'name' => $t->name, 'image' => $t->image, 'description' => $t->description, 'isi' => Voucher::isiTeks($t), 'rincian' => Voucher::rincian($t),
                'masa' => $t->validity_mode === 'date' ? 'Berlaku sampai '.Voucher::tgl($t->valid_until) : "Berlaku {$t->validity_days} hari sejak ".(['link' => 'diklaim', 'sold' => 'dibayar'][$t->is_compliment ? '' : $t->kind] ?? 'diterbitkan').($t->valid_max ? ', paling lambat '.Voucher::tgl($t->valid_max) : ''),
                'harga' => $t->kind === 'sold' && $t->type !== 'gift' && ! $t->is_compliment ? $t->sell_price : null, 'normal_price' => $t->normal_price,
                'sampai' => $link ? Voucher::tgl($t->sale_end_date) : null],
            'tutup' => $link ? Voucher::tutupKlaim($t) : $info,
            'beli' => $beli,
            'kode' => $k ? ['code' => $k->code, 'berlaku' => Voucher::tgl($k->expires_on), 'nama' => $k->recipient_name] : null,
        ]);
    }

    // Link voucher yang bukan Promo tautan tidak pernah memberi kode gratis: [cabang tempat membelinya online, penjelasan bila tidak bisa dibeli di sini]
    private function caraDapat(object $t): array
    {
        if (! $t->is_active) {
            return [[], 'Voucher ini sedang tidak aktif.'];
        }
        if ($t->is_compliment || $t->kind === 'personal') {
            return [[], 'Voucher ini diberikan langsung oleh Kimaya, tidak bisa diklaim lewat link. Bila Anda sudah menerima kodenya, tunjukkan ke kasir.'];
        }
        if ($t->sell_channel === 'pos') {
            return [[], 'Voucher ini hanya dijual di kasir cabang Kimaya. Hubungi CS bila ingin bertanya.'];
        }
        $h = Voucher::hariIni();
        $dijual = config('app.toko_aktif') && DB::selectOne('SELECT 1 AS x FROM voucher_templates WHERE id = ? AND '.Voucher::ONLINE_SEMUA_CABANG, [$t->id, $h, $h, $h]);
        $cabang = $dijual ? DB::select("SELECT code, name FROM branches b WHERE kind = 'outlet' AND is_active = 1
            AND (? = 1 OR EXISTS (SELECT 1 FROM voucher_template_branches v WHERE v.template_id = ? AND v.branch_id = b.id)) ORDER BY name", [(int) $t->all_branches, $t->id]) : [];

        return [array_map(fn ($b) => ['nama' => $b->name, 'url' => Etalase::base()."/produk/t{$t->id}?c={$b->code}"], $cabang), $cabang ? null : 'Voucher ini sedang tidak dijual.'];
    }

    public function klaimSimpan(Request $request, string $slug)
    {
        $d = $request->validate(['name' => 'required|string|min:2|max:100', 'phone' => 'required|string|max:20'], ['name.required' => 'Isi nama Anda.', 'name.min' => 'Nama terlalu pendek.', 'phone.required' => 'Isi nomor HP Anda.']);
        $kode = Voucher::klaim($slug, trim($d['name']), $d['phone']);
        $request->session()->put('klaim.'.DB::table('voucher_templates')->where('claim_slug', $slug)->value('id'), $kode);

        return redirect(Etalase::base()."/klaim/$slug");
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

    // Bukti transfer dari pembeli. Hanya bahan cek staf: pesanan TIDAK otomatis lunas. Unggah lagi = mengganti yang lama.
    public function bukti(Request $request, string $token)
    {
        $o = DB::selectOne('SELECT id, status, payment_proof FROM shop_orders WHERE token = ?', [$token]);
        abort_unless($o && in_array($o->status, ['unpaid', 'expired'], true), 404);
        $request->validate(['bukti' => 'required|file|mimes:jpg,jpeg,png,webp,pdf|max:5120'], [], ['bukti' => 'Bukti transfer']);
        $path = $request->file('bukti')->store('bukti-transfer', 'local');
        DB::update('UPDATE shop_orders SET payment_proof = ?, proof_uploaded_at = NOW(), updated_at = NOW() WHERE id = ?', [$path, $o->id]);
        if ($o->payment_proof) {
            Storage::disk('local')->delete($o->payment_proof);
        }

        return back();
    }

    public function pesanan(string $token)
    {
        $o = DB::selectOne('SELECT id, order_no, buyer_name, status, subtotal, discount_total, unique_code, payable_total, expires_at, sale_id, customer_id, payment_proof IS NOT NULL AS ada_bukti, (SELECT a.code FROM affiliates a WHERE a.id = shop_orders.affiliate_id) AS circle_code,
            (SELECT b.name FROM branches b WHERE b.id = shop_orders.branch_id) AS cabang FROM shop_orders WHERE token = ?', [$token]);
        abort_unless($o, 404);
        $selesai = $o->status === 'completed';

        return Inertia::render('Etalase/Pesanan', [
            'o' => collect((array) $o)->except(['sale_id', 'customer_id', 'id'])->all(),
            'items' => DB::select('SELECT i.item_name, i.qty, i.price, i.discount, i.kind, t.image FROM shop_order_items i LEFT JOIN voucher_templates t ON t.id = i.voucher_template_id WHERE i.order_id = ? ORDER BY i.id', [$o->id]),
            // kode voucher hanya tampil di halaman bertoken ini, setelah pesanan selesai
            'kode' => $selesai && $o->sale_id ? DB::select("SELECT c.code, c.name, c.expires_on, t.image FROM voucher_codes c LEFT JOIN voucher_templates t ON t.id = c.template_id WHERE c.sale_id = ? AND c.status <> 'cancelled' ORDER BY c.id", [$o->sale_id]) : [],
            'memberId' => $selesai && $o->customer_id ? DB::table('customers')->where('id', $o->customer_id)->value('member_id') : null,
            'toko' => Toko::atur(),
            'sekarang' => now()->toDateTimeString(), 'token' => $token,
        ]);
    }
}
