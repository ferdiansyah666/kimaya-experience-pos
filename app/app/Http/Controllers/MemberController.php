<?php

namespace App\Http\Controllers;

use App\Support\Etalase;
use App\Support\Member;
use App\Support\Phone;
use App\Support\Poin;
use App\Support\Setting;
use App\Support\Toko;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Laravel\Socialite\Facades\Socialite;

// Akun member di etalase: masuk (email atau HP + sandi, atau Google) dan halaman Beranda member.
// Akun hanya kunci masuk; semua datanya dibaca dari customer yang sama dengan POS (poin, voucher, pesanan).
// Tanpa OTP: akun baru atau Google dihubungkan ke customer lama hanya bila nomor HP DAN tanggal lahir cocok dengan data POS.
class MemberController extends Controller
{
    private const PER_HALAMAN = 10;

    private const SEGERA_HARI = 14;   // voucher aktif yang berakhir dalam sekian hari diberi tanda "segera berakhir"

    private function halaman(string $mode)
    {
        return Inertia::render('Etalase/Member/Akses', [
            'mode' => $mode,
            'google' => (bool) config('services.google.client_id'),
            'tamu' => session('member_google'),
        ]);
    }

    public function masuk()
    {
        return session()->has('member_customer_id') ? redirect(Etalase::base().'/member') : $this->halaman('masuk');
    }

    public function daftarForm()
    {
        return $this->halaman('daftar');
    }

    // Isian "login" boleh email atau nomor HP. Pesan salah dibuat satu untuk semua sebab supaya tidak membocorkan akun mana yang ada.
    public function login(Request $request)
    {
        $d = $request->validate(['login' => 'required|string|max:100', 'password' => 'required|string|max:200']);
        $a = str_contains($d['login'], '@')
            ? DB::selectOne('SELECT * FROM member_accounts WHERE email = ?', [trim($d['login'])])
            : DB::selectOne('SELECT a.* FROM member_accounts a JOIN customers c ON c.id = a.customer_id WHERE c.phone = ?', [Phone::normalize($d['login'])]);
        if (! $a || ! $a->password || ! Hash::check($d['password'], $a->password)) {
            return back()->withErrors(['login' => 'Email/nomor HP atau sandi salah. Bila dulu mendaftar lewat Google, masuklah dengan tombol Google.'])->onlyInput('login');
        }

        return $this->masukkan($request, (int) $a->customer_id);
    }

    public function daftar(Request $request)
    {
        $request->merge(['email' => strtolower(trim((string) $request->input('email')))]);
        $d = $request->validate([
            'name' => 'required|string|max:100', 'email' => 'required|email|max:190|unique:member_accounts,email', 'phone' => 'required|string|max:20',
            'birth_date' => 'required|date_format:Y-m-d|before:today', 'password' => 'required|string|min:8|max:100',
        ]);

        return $this->masukkan($request, $this->hubungkan(trim($d['name']), $d['phone'], $d['birth_date'], $d['email'], Hash::make($d['password']), null));
    }

    // ---- Google

    public function google()
    {
        abort_unless(config('services.google.client_id'), 404);

        return Socialite::driver('google')->redirectUrl(Etalase::url('/member/google/callback'))->with(['prompt' => 'select_account'])->redirect();
    }

    public function googleCallback(Request $request)
    {
        abort_unless(config('services.google.client_id'), 404);
        $gagal = fn () => redirect(Etalase::base().'/member/masuk')->withErrors(['login' => 'Masuk dengan Google gagal atau dibatalkan. Silakan coba lagi.']);
        if ($request->has('error')) {
            return $gagal();
        }
        try {
            $g = Socialite::driver('google')->redirectUrl(Etalase::url('/member/google/callback'))->user();
        } catch (\Throwable) {
            return $gagal();
        }
        $email = strtolower((string) $g->getEmail());
        if (! $email || ! ($g->user['email_verified'] ?? false)) {
            return $gagal();   // email Google yang belum terverifikasi tidak boleh dipakai mencocokkan akun
        }

        $a = DB::selectOne('SELECT * FROM member_accounts WHERE google_id = ? OR email = ?', [$g->getId(), $email]);
        if ($a) {
            $a->google_id ?: DB::update('UPDATE member_accounts SET google_id = ?, updated_at = NOW() WHERE id = ?', [$g->getId(), $a->id]);

            return $this->masukkan($request, (int) $a->customer_id);
        }
        // belum punya akun: minta nomor HP + tanggal lahir untuk dihubungkan ke data customer
        session(['member_google' => ['id' => $g->getId(), 'email' => $email, 'name' => (string) $g->getName()]]);

        return redirect(Etalase::base().'/member/lengkapi');
    }

    public function lengkapiForm()
    {
        return session()->has('member_google') ? $this->halaman('lengkapi') : redirect(Etalase::base().'/member/masuk');
    }

    public function lengkapi(Request $request)
    {
        $g = session('member_google');
        abort_unless($g, 404);
        $d = $request->validate(['phone' => 'required|string|max:20', 'birth_date' => 'required|date_format:Y-m-d|before:today']);
        $id = $this->hubungkan($g['name'] ?: $g['email'], $d['phone'], $d['birth_date'], $g['email'], null, $g['id']);
        session()->forget('member_google');

        return $this->masukkan($request, $id);
    }

    public function keluar(Request $request)
    {
        $request->session()->forget(['member_customer_id', 'member_nama', 'member_google']);   // hanya sesi member; login staf (kalau ada) tidak ikut keluar

        return redirect(Etalase::base() ?: '/');
    }

    // ---- Beranda member

    // Data dasar semua halaman member: identitas, jumlah voucher aktif (lencana di menu), dan nomor CS
    public static function dasar(object $c): array
    {
        return [
            'c' => ['name' => $c->name, 'phone' => $c->phone, 'memberId' => $c->member_id, 'since' => $c->member_since],
            'voucherAktif' => (int) DB::selectOne("SELECT COUNT(*) AS n FROM voucher_codes WHERE (customer_id = ? OR recipient_phone = ?) AND status = 'active' AND expires_on >= ?", [$c->id, $c->phone, Member::hariIni()->toDateString()])->n,
        ];
    }

    private function ringkasPoin(object $c): array
    {
        $poin = Setting::get('poin');
        $saldo = $c->member_id ? Poin::saldo($c->id) : 0;
        $step = max(1, (int) $poin['redeem_step']);

        return [
            'aktif' => (bool) $c->member_id && $poin['enabled'], 'saldo' => $saldo, 'step' => $step, 'nilai' => (int) $poin['redeem_value'],
            'bisaDitukar' => intdiv($saldo, $step) * (int) $poin['redeem_value'], 'kurang' => $step - $saldo % $step,
            'perAmount' => (int) $poin['per_amount'], 'minTransaksi' => (int) $poin['min_transaction'],
        ];
    }

    // Kode voucher milik customer: dibeli kasir/online (recipient_phone = nomor pembeli) atau diberi gratis; kedaluwarsa dihitung dari tanggal.
    // Cabang dan jenis dibaca dari salinan syarat (terms) di kode; durasi dari nama ("... 60 menit" atau 60"). cabang null = semua cabang.
    private function daftarVoucher(object $c, int $batas): array
    {
        $hari = Member::hariIni()->toDateString();
        $segera = Member::hariIni()->addDays(self::SEGERA_HARI)->toDateString();
        $rows = DB::select("SELECT code, name, expires_on, status, terms, balance, uses_left, (SELECT t.image FROM voucher_templates t WHERE t.id = voucher_codes.template_id) AS image FROM voucher_codes WHERE (customer_id = ? OR recipient_phone = ?) AND status <> 'cancelled'
            ORDER BY (status = 'active' AND expires_on >= ?) DESC, expires_on DESC LIMIT ".$batas, [$c->id, $c->phone, $hari]);
        $terms = array_map(fn ($v) => json_decode($v->terms, true) ?: [], $rows);
        $ids = array_values(array_unique(array_merge(...array_map(fn ($t) => $t['branch_ids'] ?? [], $terms) ?: [[]])));
        $cabang = $ids ? DB::table('branches')->whereIn('id', $ids)->pluck('name', 'id')->all() : [];

        return array_map(function ($v, $t) use ($hari, $segera, $cabang) {
            $state = $v->status === 'used' ? 'dipakai' : ($v->expires_on < $hari ? 'kedaluwarsa' : 'aktif');

            return [
                'code' => $v->code, 'name' => $v->name, 'image' => $v->image, 'expires_on' => $v->expires_on, 'status' => $v->status, 'state' => $state,
                'segera' => $state === 'aktif' && $v->expires_on <= $segera,
                'cabang' => ! empty($t['branch_ids']) ? array_values(array_map(fn ($i) => $cabang[$i] ?? '', $t['branch_ids'])) : null,
                'jenis' => $t['type'] ?? null, 'nilai' => $t['value'] ?? null, 'compliment' => ! empty($t['compliment']),
                'durasi' => $v->balance === null && preg_match('/(\d+)\s*(?:menit|"|”)/iu', $v->name, $m) ? (int) $m[1] : null,
                'saldo' => $v->balance === null ? null : (int) $v->balance,   // Gift Voucher: sisa saldo; nilai = nominal awal
                'sisa_pakai' => $v->uses_left === null ? null : (int) $v->uses_left,   // voucher beberapa kali pakai: sisa kali pakai
                'total_pakai' => $t['max_uses'] ?? null, 'bulanan' => ! empty($t['once_per_month']),   // total kosong untuk kode impor Zenwel
            ];
        }, $rows, $terms);
    }

    // Halaman beranda lama masih memakai semua props ini; dipangkas saat halaman baru dipasang
    public function beranda(Request $request)
    {
        $c = $request->attributes->get('customer');
        $member = (bool) $c->member_id;

        return Inertia::render('Etalase/Member/Beranda', [
            ...$this->dasar($c),
            'pembuka' => DB::table('member_accounts')->where('customer_id', $c->id)->whereNull('onboarded_at')->exists(),
            'katalog' => config('app.toko_aktif') ? $this->katalogBeranda($request) : null,
            'poin' => $this->ringkasPoin($c),
            // isi popup Join Member, hanya untuk yang belum member
            'magic' => $member ? null : ['harga' => (int) ($m = Setting::get('membership'))['price'], 'diskon' => (int) $m['discount_percent'], 'ultah' => (bool) $m['birthday_variants'], 'poin' => (bool) Setting::get('poin')['enabled']],
            'riwayatPoin' => $member ? DB::select('SELECT type, points, note, created_at FROM point_ledger WHERE customer_id = ? ORDER BY id DESC LIMIT 50', [$c->id]) : [],
            'voucher' => $this->daftarVoucher($c, 50),
            'ultah' => $this->ultah($c),   // belum member juga dapat: bannernya tampil sebagai ajakan
            // pesanan online: lewat customer (setelah Magic Card aktif) atau nomor HP pembeli; tombol faktur memakai token pesanan
            'pesanan' => DB::select('SELECT order_no, status, payable_total, token, created_at FROM shop_orders WHERE customer_id = ? OR buyer_phone = ? ORDER BY id DESC LIMIT 20', [$c->id, $c->phone]),
        ]);
    }

    // Katalog di beranda HP. Member yang belum punya cabang langsung dipilihkan cabang pertama, supaya berandanya tidak kosong.
    private function katalogBeranda(Request $request): array
    {
        $e = app(EtalaseController::class);
        $k = $e->dataKatalog($request);

        return $k['cabang'] || ! $k['cabangs'] ? $k : $e->dataKatalog($request->duplicate(['c' => $k['cabangs'][0]->code]));
    }

    // Layar pembuka sudah dilihat atau dilewati: tidak muncul lagi untuk akun ini
    public function pembuka(Request $request)
    {
        DB::update('UPDATE member_accounts SET onboarded_at = ? WHERE customer_id = ? AND onboarded_at IS NULL', [now()->toDateTimeString(), $request->attributes->get('customer')->id]);

        return back();
    }

    // Riwayat poin: dipaginasi di server (10 per halaman). Filter: dapat = poin bertambah, tukar = penukaran. Nomor faktur dari penjualan terkait.
    public function poin(Request $request)
    {
        $c = $request->attributes->get('customer');
        $f = in_array($request->query('f'), ['dapat', 'tukar'], true) ? $request->query('f') : 'semua';
        $syarat = ['semua' => '', 'dapat' => ' AND l.points > 0', 'tukar' => " AND l.type = 'redeem'"][$f];
        [$hal, $baris] = $c->member_id
            ? $this->paginasi($request, DB::selectOne('SELECT COUNT(*) AS n FROM point_ledger l WHERE l.customer_id = ?'.$syarat, [$c->id])->n)
            : [['page' => 1, 'perPage' => self::PER_HALAMAN, 'total' => 0, 'lastPage' => 1], null];

        return Inertia::render('Etalase/Member/Poin', [
            ...$this->dasar($c),
            'poin' => $this->ringkasPoin($c),
            'filter' => $f,
            'riwayat' => $baris === null ? [] : DB::select('SELECT l.type, l.points, l.note, l.created_at, s.invoice_no FROM point_ledger l LEFT JOIN sales s ON s.id = l.sale_id
                WHERE l.customer_id = ?'.$syarat.' ORDER BY l.id DESC '.$baris, [$c->id]),
            'halaman' => $hal,
        ]);
    }

    public function voucher(Request $request)
    {
        $c = $request->attributes->get('customer');
        $v = $this->daftarVoucher($c, 200);

        return Inertia::render('Etalase/Member/Voucher', [
            ...$this->dasar($c),
            'voucher' => $v,
            'jumlah' => ['aktif' => count(array_filter($v, fn ($x) => $x['state'] === 'aktif')), 'dipakai' => count(array_filter($v, fn ($x) => $x['state'] === 'dipakai')), 'kedaluwarsa' => count(array_filter($v, fn ($x) => $x['state'] === 'kedaluwarsa'))],
        ]);
    }

    // Pesanan online, dipaginasi di server. items = isi tiap pesanan (satu query untuk satu halaman); faktur = PDF sudah bisa diunduh lewat token
    public function pesanan(Request $request)
    {
        $c = $request->attributes->get('customer');
        [$hal, $baris] = $this->paginasi($request, DB::selectOne('SELECT COUNT(*) AS n FROM shop_orders WHERE customer_id = ? OR buyer_phone = ?', [$c->id, $c->phone])->n);
        $rows = DB::select('SELECT id, order_no, status, payable_total, token, sale_id, created_at FROM shop_orders WHERE customer_id = ? OR buyer_phone = ? ORDER BY id DESC '.$baris, [$c->id, $c->phone]);
        $isi = $rows ? collect(DB::select('SELECT order_id, item_name, qty FROM shop_order_items WHERE order_id IN ('.implode(',', array_fill(0, count($rows), '?')).') ORDER BY id', array_column($rows, 'id')))->groupBy('order_id') : collect();

        return Inertia::render('Etalase/Member/Pesanan', [
            ...$this->dasar($c),
            'pesanan' => array_map(fn ($o) => [
                'order_no' => $o->order_no, 'status' => $o->status, 'payable_total' => (int) $o->payable_total, 'token' => $o->token, 'created_at' => $o->created_at,
                'faktur' => $o->status === 'completed' && $o->sale_id !== null,
                'items' => ($isi[$o->id] ?? collect())->map(fn ($i) => ['name' => $i->item_name, 'qty' => (int) $i->qty])->values()->all(),
            ], $rows),
            'halaman' => $hal,
        ]);
    }

    // Data diri hanya-baca: nomor HP dan tanggal lahir adalah kunci penautan akun, jadi perubahannya lewat CS
    public function profil(Request $request)
    {
        $c = $request->attributes->get('customer');
        $a = DB::selectOne('SELECT email, password IS NOT NULL AS sandi, google_id IS NOT NULL AS google FROM member_accounts WHERE customer_id = ?', [$c->id]);

        return Inertia::render('Etalase/Member/Profil', [
            ...$this->dasar($c),
            'profil' => ['email' => $a->email, 'phone' => $c->phone, 'birthDate' => $c->birth_date, 'sandi' => (bool) $a->sandi, 'google' => (bool) $a->google],
        ]);
    }

    // [info halaman, potongan "LIMIT n OFFSET m" untuk query]; nomor halaman di luar jangkauan dirapikan ke halaman terdekat
    public static function paginasi(Request $request, int|string $total): array
    {
        $total = (int) $total;
        $akhir = max(1, (int) ceil($total / self::PER_HALAMAN));
        $page = min($akhir, max(1, (int) $request->query('page', 1)));

        return [['page' => $page, 'perPage' => self::PER_HALAMAN, 'total' => $total, 'lastPage' => $akhir], 'LIMIT '.self::PER_HALAMAN.' OFFSET '.(($page - 1) * self::PER_HALAMAN)];
    }

    // Status benefit ulang tahun: sedang berlaku / sudah diklaim / belum waktunya, plus treatment gratisnya per cabang
    private function ultah(object $c): array
    {
        $j = Member::jendela($c->birth_date);
        $pilihan = Setting::get('membership')['birthday_variants'];
        $treatment = $pilihan ? DB::select("SELECT b.name AS cabang, CONCAT(s.name, ' ', v.duration_min, '\"') AS nama FROM service_variants v JOIN services s ON s.id = v.service_id JOIN branches b ON b.id = s.branch_id
            WHERE v.id IN (".implode(',', array_fill(0, count($pilihan), '?')).') AND v.is_active = 1 AND b.is_active = 1 ORDER BY b.name', array_values($pilihan)) : [];

        return [
            'berlaku' => $j !== null, 'sampai' => $j['until'] ?? null, 'treatment' => $treatment,
            'outlet' => (int) DB::selectOne("SELECT COUNT(*) AS n FROM branches WHERE is_active = 1 AND kind = 'outlet'")->n,   // pembanding untuk tulisan "Semua cabang"
            'diklaim' => $j !== null && DB::table('birthday_claims')->where(['customer_id' => $c->id, 'year' => $j['year']])->exists(),
            'adaTanggalLahir' => $c->birth_date !== null,
        ];
    }

    // ---- bersama

    private function masukkan(Request $request, int $customer)
    {
        $request->session()->regenerate();   // sesi baru setelah login, mencegah session fixation
        $request->session()->put(['member_customer_id' => $customer, 'member_nama' => DB::table('customers')->where('id', $customer)->value('name')]);

        return redirect(Etalase::base().'/member');
    }

    // Membuat akun dan menghubungkannya ke customer. Nomor HP sudah ada di POS: wajib tanggal lahir cocok (tanpa OTP, inilah satu-satunya
    // bukti kepemilikan nomor), dan satu customer hanya satu akun. Nomor belum ada: customer baru dibuat. Salah tanggal lahir dibatasi
    // 5x per nomor per 15 menit supaya tanggal lahir tidak bisa ditebak berulang.
    private function hubungkan(string $nama, string $hpIsi, string $lahir, string $email, ?string $sandi, ?string $googleId): int
    {
        $hp = Phone::normalize($hpIsi) ?? throw ValidationException::withMessages(['phone' => 'Nomor HP tidak valid.']);
        $kunci = 'member-hubung:'.$hp;
        if (RateLimiter::tooManyAttempts($kunci, 5)) {
            throw ValidationException::withMessages(['phone' => 'Terlalu banyak percobaan untuk nomor ini. Coba lagi beberapa menit lagi atau hubungi CS.']);
        }

        $c = DB::selectOne('SELECT id, birth_date FROM customers WHERE phone = ?', [$hp]);
        if ($c) {
            if (DB::table('member_accounts')->where('customer_id', $c->id)->exists()) {
                throw ValidationException::withMessages(['phone' => 'Nomor HP ini sudah punya akun. Silakan masuk, atau hubungi CS bila lupa sandi.']);
            }
            // Tanggal lahir di data kami kosong (mis. impor lama): tidak ada yang bisa dicocokkan, jadi isian pendaftar dipakai dan disimpan.
            // Keputusan pemilik: diterima untuk semua; risikonya siapa pun yang tahu nomor HP-nya bisa mengklaim akun itu.
            if ($c->birth_date && $c->birth_date !== $lahir) {
                RateLimiter::hit($kunci, 900);   // di luar transaksi: cache bisa berupa tabel database
                throw ValidationException::withMessages(['birth_date' => 'Nomor HP dan tanggal lahir tidak cocok dengan data kami.']);
            }
        }

        try {
            return DB::transaction(function () use ($c, $nama, $hp, $lahir, $email, $sandi, $googleId) {
                $id = $c->id ?? DB::table('customers')->insertGetId(['name' => $nama, 'phone' => $hp, 'birth_date' => $lahir, 'created_at' => now(), 'updated_at' => now()]);
                // bersyarat IS NULL: kalau CS sempat mengisinya lebih dulu, nilai CS tidak tertimpa dan pendaftar harus cocok dengannya
                if ($c && ! $c->birth_date && ! DB::update('UPDATE customers SET birth_date = ? WHERE id = ? AND birth_date IS NULL', [$lahir, $id])) {
                    throw ValidationException::withMessages(['birth_date' => 'Nomor HP dan tanggal lahir tidak cocok dengan data kami.']);
                }
                DB::update('UPDATE customers SET email = COALESCE(email, ?) WHERE id = ?', [$email, $id]);   // melengkapi data CS, tidak menimpa
                DB::insert('INSERT INTO member_accounts (customer_id, email, password, google_id, created_at, updated_at) VALUES (?, ?, ?, ?, NOW(), NOW())', [$id, $email, $sandi, $googleId]);

                return (int) $id;
            });
        } catch (QueryException) {
            throw ValidationException::withMessages(['phone' => 'Nomor HP atau email ini sudah terdaftar. Silakan masuk.']);
        }
    }
}
