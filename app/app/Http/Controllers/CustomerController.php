<?php

namespace App\Http\Controllers;

use App\Support\Circle;
use App\Support\Audit;
use App\Support\Jadwal;
use App\Support\Member;
use App\Support\Page;
use App\Support\Phone;
use App\Support\Poin;
use App\Support\Setting;
use App\Support\Voucher;
use App\Support\VoucherSheet;
use App\Support\Wa;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

// Customer: satu database lintas cabang. CS lihat/tambah/ubah, Admin juga hapus, gabung duplikat, dan sesuaikan poin, Owner lihat.
class CustomerController extends Controller
{
    // Tabel yang menyimpan customer_id; gabung duplikat memindahkan semuanya. Tabel baru (agenda, penjualan) WAJIB ditambah di sini
    // (CustomerTest memeriksa otomatis dari skema).
    // Riwayat belanja = ringkasan Zenwel (transaksi lama tidak dimigrasi) + faktur lunas di aplikasi ini.
    private const TOTAL = "CAST(c.zenwel_total_sales + COALESCE((SELECT SUM(s.grand_total) FROM sales s WHERE s.customer_id = c.id AND s.status = 'completed' AND s.origin = 'pos'), 0) AS SIGNED)";
    // Tanggal Zenwel dari janji temu terakhir (bisa jadwal ke depan atau salah ketik tahun): yang melewati sekarang diabaikan, bukan kunjungan.
    private const KUNJUNGAN_AKHIR = "NULLIF(GREATEST(COALESCE(IF(c.zenwel_last_visit_at > NOW(), NULL, c.zenwel_last_visit_at), '1970-01-01'), COALESCE((SELECT MAX(s.sold_at) FROM sales s WHERE s.customer_id = c.id AND s.status = 'completed' AND s.origin = 'pos'), '1970-01-01')), '1970-01-01')";

    public const REFERENSI = ['point_ledger', 'birthday_claims', 'birthday_wa_sent', 'appointments', 'sales', 'voucher_codes', 'shop_orders', 'member_accounts', 'zenwel_points'];

    private const SALDO = '(SELECT CAST(COALESCE(SUM(l.points), 0) AS SIGNED) FROM point_ledger l WHERE l.customer_id = c.id)';

    // Admin menjadikan customer anggota Kimaya KOL tanpa menunggu pengajuan dari Member App
    public function jadikanKol(Request $request, int $id)
    {
        abort_unless(DB::table('customers')->where('id', $id)->exists(), 404);
        Circle::tambah($id, $request->user()->id);

        return back();
    }

    public function index(Request $request)
    {
        $q = trim((string) $request->query('q', ''));
        $tab = in_array($request->query('tab'), ['member', 'kol', 'ulangtahun'], true) ? $request->query('tab') : null;

        [$where, $bind] = $this->saringCari($q);
        $u = $request->user();
        $select = 'c.id, c.name, c.phone, c.gender, c.birth_date, c.email, c.address, c.notes, c.member_id, (SELECT 1 FROM affiliates a WHERE a.customer_id = c.id AND a.status = \'aktif\') AS kol, b.name AS branch, '.self::SALDO.' AS points, '.self::KUNJUNGAN_AKHIR.' AS last_visit, '.self::TOTAL.' AS total_sales';
        $from = 'FROM customers c LEFT JOIN branches b ON b.id = c.branch_id';
        $order = 'last_visit DESC, c.id DESC';
        if ($tab === 'member') {
            $where[] = 'c.member_id IS NOT NULL';
        } elseif ($tab === 'kol') {
            $where[] = "EXISTS (SELECT 1 FROM affiliates a WHERE a.customer_id = c.id AND a.status = 'aktif')";
        } elseif ($tab === 'ulangtahun') {
            // member yang masa benefit ulang tahunnya masih berlaku; CS hanya member cabangnya (cabang cadangan: lihat Member::SQL_CABANG).
            // Yang belum di-follow WA dan belum klaim di atas, lalu ulang tahun terbaru.
            [$sql, $b] = Member::sqlJendela('c.birth_date');
            $where[] = "c.member_id IS NOT NULL AND c.birth_date IS NOT NULL AND $sql";
            array_push($bind, ...$b);
            if ($u->role === 'cs') {
                $where[] = Member::SQL_CABANG.' = ?';
                $bind[] = (int) $u->branch_id;
            }
            [$tahun, $mulai] = Member::sqlUlangTahun('c.birth_date');
            $klaim = "EXISTS (SELECT 1 FROM birthday_claims k WHERE k.customer_id = c.id AND k.year = $tahun)";
            $select .= ", w.sent_at AS wa_at, $klaim AS klaim, $mulai AS lahir_mulai, ".Member::SQL_CABANG.' AS cabang_id';
            $from .= " LEFT JOIN birthday_wa_sent w ON w.customer_id = c.id AND w.year = $tahun";
            $order = "(w.customer_id IS NOT NULL OR $klaim), lahir_mulai DESC, c.name";
        }

        $list = Page::of($select, $from.' WHERE '.implode(' AND ', $where), $bind, $order, (int) $request->query('page', 1));
        if ($tab === 'ulangtahun') {
            $cabang = DB::table('branches')->pluck('name', 'id');
            $treatment = [];
            $list['rows'] = array_map(fn ($r) => $this->barisUlangTahun($r, $cabang, $treatment), $list['rows']);
        }

        return Inertia::render('Customer/Index', [
            'customers' => $list,
            'total' => (int) DB::selectOne('SELECT COUNT(*) AS n FROM customers')->n,
            'filter' => ['q' => $q, 'tab' => $tab],
        ]);
    }

    // [potongan WHERE, bind] untuk pencarian nama atau nomor HP
    private function saringCari(string $q): array
    {
        if ($q === '') {
            return [['1=1'], []];
        }
        $digit = preg_replace('/\D/', '', $q);
        $hp = str_starts_with($digit, '0') ? '62'.substr($digit, 1) : $digit;

        return strlen($digit) >= 3 ? [['(c.name LIKE ? OR c.phone LIKE ?)'], ["%$q%", "%$hp%"]] : [['c.name LIKE ?'], ["%$q%"]];
    }

    // Excel semua member (ikut kata pencarian yang sedang aktif), untuk Admin. Setiap unduhan tercatat di audit karena isinya data pribadi.
    public function eksporMember(Request $request)
    {
        $q = trim((string) $request->query('q', ''));
        [$where, $bind] = $this->saringCari($q);
        $rows = DB::select('SELECT c.member_id, c.name, c.phone, c.gender, c.birth_date, c.email, c.address, b.name AS cabang, c.member_since, '.self::SALDO.' AS poin, '
            .self::KUNJUNGAN_AKHIR.' AS kunjungan, '.self::TOTAL.' AS belanja FROM customers c LEFT JOIN branches b ON b.id = '.Member::SQL_CABANG.'
            WHERE c.member_id IS NOT NULL AND '.implode(' AND ', $where).' ORDER BY c.name, c.id', $bind);
        Audit::catat($request->user()->id, 'customer.ekspor_member', 'customers', null, null, ['jumlah' => count($rows), 'cari' => $q]);

        $wib = fn (?string $utc) => $utc ? Date::PHPToExcel(Jadwal::wib($utc)->toDateString()) : null;
        $isi = [];
        foreach ($rows as $i => $r) {
            $isi[] = [$i + 1, $r->member_id, $r->name, $r->phone === null ? null : (str_starts_with($r->phone, '62') ? '0'.substr($r->phone, 2) : "+$r->phone"),
                ['F' => 'Perempuan', 'M' => 'Laki-laki'][$r->gender] ?? null, $r->birth_date ? Date::PHPToExcel($r->birth_date) : null, $r->email, $r->address, $r->cabang,
                $wib($r->member_since), (int) $r->poin, $wib($r->kunjungan), (int) $r->belanja];
        }
        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet()->setTitle('Member');
        VoucherSheet::tulis($sheet, [['No', 'No. member', 'Nama', 'No. HP', 'Jenis kelamin', 'Tanggal lahir', 'Email', 'Alamat', 'Cabang', 'Member sejak', 'Poin', 'Kunjungan terakhir', 'Total belanja'], ...$isi]);
        VoucherSheet::rapikan($sheet, [7, 18, 32, 18, 14, 14, 32, 40, 30, 14, 10, 18, 16]);
        $akhir = count($isi) + 1;
        foreach (['F', 'J', 'L'] as $k) {
            $sheet->getStyle("{$k}2:$k$akhir")->getNumberFormat()->setFormatCode('dd/mm/yyyy');
        }
        foreach (['K', 'M'] as $k) {
            $sheet->getStyle("{$k}2:$k$akhir")->getNumberFormat()->setFormatCode('#,##0');
        }
        $sheet->setAutoFilter("A1:M$akhir");
        $sheet->freezePane('D2');

        return response()->streamDownload(fn () => (new Xlsx($book))->save('php://output'), 'member-'.Voucher::hariIni().'.xlsx',
            ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
    }

    // Baris tab Ulang tahun: nama cabang member + tautan wa.me berisi ajakan klaim benefit (null bila tanpa HP). $treatment = cache per cabang.
    private function barisUlangTahun(object $r, $cabang, array &$treatment): object
    {
        $id = $r->cabang_id ? (int) $r->cabang_id : null;
        $treatment[$id] ??= ($v = Member::hadiahUltah($id))
            ? (($t = DB::selectOne('SELECT s.name, v.duration_min FROM service_variants v JOIN services s ON s.id = v.service_id WHERE v.id = ?', [$v])) ? "{$t->name} {$t->duration_min} menit" : 'treatment ulang tahun')
            : 'treatment ulang tahun';
        $r->cabang_nama = $cabang[$r->cabang_id] ?? null;
        $r->klaim = (bool) $r->klaim;
        $r->wa = Wa::url($r->phone, Wa::pesan('ulang_tahun', [
            'nama' => $r->name, 'cabang' => $r->cabang_nama ?? 'Kimaya Experience', 'treatment' => $treatment[$id],
            'berlaku' => Voucher::tgl(Member::jendela($r->birth_date)['until'] ?? null),
        ]));

        return $r;
    }

    // JSON untuk pop-up harian: member ber-HP yang berulang tahun HARI INI (CS hanya cabangnya). belum = belum di-follow WA dan belum klaim.
    public function ulangTahunHariIni(Request $request)
    {
        $u = $request->user();
        $y = Member::hariIni()->year;
        $rows = DB::select('SELECT c.name, bc.name AS cabang, (w.customer_id IS NOT NULL OR EXISTS (SELECT 1 FROM birthday_claims k WHERE k.customer_id = c.id AND k.year = ?)) AS selesai
            FROM customers c LEFT JOIN branches bc ON bc.id = '.Member::SQL_CABANG.' LEFT JOIN birthday_wa_sent w ON w.customer_id = c.id AND w.year = ?
            WHERE c.member_id IS NOT NULL AND c.phone IS NOT NULL AND c.birth_date IS NOT NULL AND '.Member::sqlMulai('c.birth_date', $y).' = ?'
            .($u->role === 'cs' ? ' AND '.Member::SQL_CABANG.' = ?' : '').' ORDER BY c.name',
            [$y, $y, Member::hariIni()->toDateString(), ...($u->role === 'cs' ? [(int) $u->branch_id] : [])]);
        $belum = array_values(array_filter($rows, fn ($r) => ! $r->selesai));

        return response()->json(['total' => count($rows), 'belum' => count($belum), 'contoh' => array_map(fn ($r) => ['nama' => $r->name, 'cabang' => $r->cabang], array_slice($belum, 0, 5))]);
    }

    // CS menekan Follow WA: tandai member sudah di-follow pada masa benefit ulang tahun ini (CS hanya member cabangnya)
    public function followWa(Request $request, int $id)
    {
        $u = $request->user();
        $c = DB::selectOne('SELECT c.birth_date, '.Member::SQL_CABANG.' AS cabang FROM customers c WHERE c.id = ? AND c.member_id IS NOT NULL', [$id]);
        abort_unless($c && ($u->role !== 'cs' || (int) $c->cabang === (int) $u->branch_id), 404);
        $j = Member::jendela($c->birth_date);
        abort_unless($j, 422, 'Masa benefit ulang tahun member ini sudah lewat.');
        DB::insert('INSERT IGNORE INTO birthday_wa_sent (customer_id, year, sent_at, sent_by) VALUES (?, ?, NOW(), ?)', [$id, $j['year'], $u->id]);

        return back();
    }

    // Halaman rincian satu customer (profil, poin, voucher, benefit ulang tahun).
    public function show(Request $request, int $id)
    {
        abort_unless(DB::table('customers')->where('id', $id)->exists(), 404);
        $boleh = in_array($request->user()->role, config('permissions.abilities.voucher_compliment'), true);

        return Inertia::render('Customer/Show', ['c' => $this->profil($id), 'kol' => DB::table('affiliates')->where('customer_id', $id)->value('status'), 'compliment' => $boleh ? $this->templateCompliment($request) : [], 'complimentBaru' => session('compliment')]);
    }

    // E-Gift Compliment yang boleh diberikan: aktif, masa berlaku belum lewat; CS hanya yang berlaku di cabangnya
    private function templateCompliment(Request $request): array
    {
        $u = $request->user();
        $cabang = $u->role === 'cs' ? ' AND (all_branches = 1 OR EXISTS (SELECT 1 FROM voucher_template_branches b WHERE b.template_id = voucher_templates.id AND b.branch_id = '.(int) $u->branch_id.'))' : '';

        return DB::select("SELECT id, name, type, min_amount, max_amount FROM voucher_templates WHERE is_compliment = 1 AND is_active = 1 AND (validity_mode = 'days' OR valid_until >= ?)$cabang ORDER BY name", [Voucher::hariIni()]);
    }

    // Beri satu E-Gift Compliment ke customer ini (CS/Admin). Alasan wajib, tercatat audit; kode tertaut ke customer
    // (muncul di aplikasi member) lalu ditampilkan dengan QR + Kirim WA.
    public function compliment(Request $request, int $id)
    {
        $c = DB::selectOne('SELECT id, name, phone FROM customers WHERE id = ?', [$id]);
        abort_unless($c, 404);
        $d = $request->validate(['template_id' => 'required|integer', 'amount' => 'nullable|integer|min:1|max:1000000000', 'reason' => 'required|string|min:3|max:255']);
        $t = collect($this->templateCompliment($request))->firstWhere('id', (int) $d['template_id']);
        if (! $t) {
            throw ValidationException::withMessages(['template_id' => 'Template compliment tidak tersedia untuk cabang ini.']);
        }
        if ($t->type === 'gift' && (int) $t->min_amount !== (int) $t->max_amount && empty($d['amount'])) {
            throw ValidationException::withMessages(['amount' => 'Isi nominal compliment.']);
        }

        $kode = DB::transaction(function () use ($request, $c, $t, $d) {
            $kode = Voucher::terbit((int) $t->id, 1, ['source' => 'free', 'user_id' => $request->user()->id, 'customer_id' => $c->id, 'recipient_name' => $c->name, 'recipient_phone' => $c->phone, 'reason' => trim($d['reason']), 'amount' => $d['amount'] ?? null])[0];
            Audit::catat($request->user()->id, 'voucher.compliment', 'customers', $c->id, null, ['kode' => $kode, 'template' => $t->name, 'alasan' => trim($d['reason']), 'nominal' => $d['amount'] ?? null]);

            return $kode;
        });
        $v = DB::selectOne('SELECT code, name, terms, balance, expires_on FROM voucher_codes WHERE code = ?', [$kode]);
        $terms = json_decode($v->terms, true);

        return back()->with('compliment', [
            'code' => $v->code, 'name' => $v->name, 'berlaku' => Voucher::tgl($v->expires_on), 'nominal' => $v->balance === null ? null : (int) $v->balance,
            'wa' => Wa::url($c->phone, Wa::pesan('voucher', ['nama' => $c->name, 'kode' => $v->code, 'berlaku' => Voucher::tgl($v->expires_on), 'cabang' => Voucher::cabangTeks($terms)])),
        ]);
    }

    // Profil + saldo + benefit ulang tahun untuk panel kanan.
    private function profil(int $id): object
    {
        $c = DB::selectOne('SELECT c.*, b.name AS branch, '.self::SALDO.' AS points, '.self::TOTAL.' AS total_sales FROM customers c LEFT JOIN branches b ON b.id = c.branch_id WHERE c.id = ?', [$id]);
        $poin = Setting::get('poin');
        $c->vouchers = Voucher::milik($id, $c->phone);   // termasuk yang sudah dipakai / kedaluwarsa, aktif di atas
        $c->points_rp = intdiv((int) $c->points, max(1, (int) $poin['redeem_step'])) * (int) $poin['redeem_value'];

        $c->birthday = null;
        if ($c->member_id && ($j = Member::jendela($c->birth_date))) {
            // treatment gratis tergantung cabang: CS melihat milik cabangnya; Admin/Owner melihat teks umum
            $u = auth()->user();
            $v = DB::selectOne('SELECT s.name AS service, v.duration_min FROM service_variants v JOIN services s ON s.id = v.service_id WHERE v.id = ?', [Member::hadiahUltah($u->role === 'cs' ? (int) $u->branch_id : null)]);
            $c->birthday = [...$j, 'treatment' => $v ? "{$v->service} {$v->duration_min} menit" : null,
                'claimed' => DB::table('birthday_claims')->where(['customer_id' => $id, 'year' => $j['year']])->exists()];
        }

        return $c;
    }

    // Cek nomor saat mengetik di form: hasil normalisasi + siapa yang sudah memakainya.
    public function cekHp(Request $request)
    {
        $hp = Phone::normalize($request->query('phone'));
        $ada = $hp ? DB::selectOne('SELECT id, name FROM customers WHERE phone = ? AND id <> ?', [$hp, (int) $request->query('except')]) : null;

        return response()->json(['phone' => $hp, 'ada' => $ada]);
    }

    // Pencarian ringkas (pemilih customer: gabung duplikat, nanti agenda dan kasir).
    public function cari(Request $request)
    {
        $q = trim((string) $request->query('q', ''));
        if (mb_strlen($q) < 2) {
            return response()->json([]);
        }
        $digit = preg_replace('/\D/', '', $q);
        $hp = str_starts_with($digit, '0') ? '62'.substr($digit, 1) : $digit;

        return response()->json(DB::select('SELECT id, name, phone, member_id FROM customers WHERE name LIKE ?'.(strlen($digit) >= 3 ? ' OR phone LIKE ?' : '').' ORDER BY name LIMIT 8',
            strlen($digit) >= 3 ? ["%$q%", "%$hp%"] : ["%$q%"]));
    }

    public function store(Request $request)
    {
        return redirect('/customer/'.$this->simpan($this->validated($request)));
    }

    // Tambah dari Kasir / Agenda baru: tidak pindah halaman supaya keranjang/form tidak hilang. Bentuk balasan sama dengan hasil /customer/cari.
    public function storeCepat(Request $request)
    {
        $d = $this->validated($request);

        return response()->json(['id' => $this->simpan($d), 'name' => $d['name'], 'phone' => $d['phone'], 'member_id' => null]);
    }

    private function simpan(array $d): int
    {
        // cabang daftar: CS = cabangnya; Admin (pusat) dibiarkan kosong, terisi cabang transaksi pertama (Support\Penjualan/Agenda)
        $u = auth()->user();
        DB::insert('INSERT INTO customers (name, phone, gender, birth_date, email, address, notes, branch_id, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())',
            [$d['name'], $d['phone'], $d['gender'], $d['birth_date'], $d['email'], $d['address'], $d['notes'], $u->role === 'cs' ? $u->branch_id : null]);

        return (int) DB::getPdo()->lastInsertId();
    }

    public function update(Request $request, int $id)
    {
        $c = DB::selectOne('SELECT id, member_id, birth_date FROM customers WHERE id = ?', [$id]);
        abort_unless($c, 404);
        $d = $this->validated($request, $id);

        // tanggal lahir member dikunci (cegah penyalahgunaan benefit ulang tahun): hanya Admin yang boleh mengubah
        if ($c->member_id && $c->birth_date && $d['birth_date'] !== $c->birth_date && $request->user()->role !== 'admin') {
            throw ValidationException::withMessages(['birth_date' => 'Tanggal lahir member dikunci, hanya Admin yang bisa mengubah.']);
        }

        DB::update('UPDATE customers SET name=?, phone=?, gender=?, birth_date=?, email=?, address=?, notes=?, updated_at=NOW() WHERE id=?',
            [$d['name'], $d['phone'], $d['gender'], $d['birth_date'], $d['email'], $d['address'], $d['notes'], $id]);

        return back();
    }

    public function destroy(Request $request, int $id)
    {
        $c = DB::selectOne('SELECT * FROM customers WHERE id = ?', [$id]);
        abort_unless($c, 404);
        // punya riwayat (poin, klaim, nanti agenda/transaksi) ditolak foreign key: customer tidak dihapus demi jejak
        try {
            DB::delete('DELETE FROM customers WHERE id = ?', [$id]);
        } catch (QueryException) {
            return back()->withErrors(['hapus' => 'Customer ini punya riwayat (poin atau transaksi), tidak bisa dihapus.']);
        }
        Audit::catat($request->user()->id, 'customer.hapus', 'customers', $id, (array) $c);

        return redirect('/customer');
    }

    // Gabungkan $id (duplikat) ke target_id: semua riwayat pindah, data kosong di target dilengkapi, duplikat dihapus.
    public function gabung(Request $request, int $id)
    {
        $d = $request->validate(['target_id' => 'required|integer|exists:customers,id']);
        $target = (int) $d['target_id'];
        if ($target === $id) {
            throw ValidationException::withMessages(['target_id' => 'Pilih customer lain sebagai tujuan gabung.']);
        }

        DB::transaction(function () use ($id, $target, $request) {
            $s = DB::selectOne('SELECT * FROM customers WHERE id = ? FOR UPDATE', [$id]);
            $t = DB::selectOne('SELECT * FROM customers WHERE id = ? FOR UPDATE', [$target]);
            abort_unless($s, 404);
            if ($s->member_id && $t->member_id) {
                throw ValidationException::withMessages(['target_id' => 'Kedua customer sudah member, tidak bisa digabung otomatis.']);
            }

            // keanggotaan Kimaya Circle ikut pindah ke target; bila keduanya anggota, riwayat komisinya tidak bisa dicampur otomatis
            if ($aff = DB::selectOne('SELECT id FROM affiliates WHERE customer_id = ?', [$id])) {
                if (DB::selectOne('SELECT 1 AS x FROM affiliates WHERE customer_id = ?', [$target])) {
                    throw ValidationException::withMessages(['target_id' => 'Kedua customer anggota Kimaya KOL, tidak bisa digabung otomatis.']);
                }
                DB::update('UPDATE affiliates SET customer_id = ?, updated_at = NOW() WHERE id = ?', [$target, $aff->id]);
            }

            // member_id unik: lepas dari duplikat dulu, baru dipindah ke target
            DB::update('UPDATE customers SET member_id = NULL WHERE id = ?', [$id]);
            foreach (self::REFERENSI as $tabel) {
                DB::update("UPDATE IGNORE $tabel SET customer_id = ? WHERE customer_id = ?", [$target, $id]);
            }
            DB::delete('DELETE FROM birthday_claims WHERE customer_id = ?', [$id]); // klaim tahun yang sama sudah ada di target

            $catatan = trim(($t->notes ?? '').($t->notes && $s->notes ? "\n" : '').($s->notes ?? '')) ?: null;
            DB::update('UPDATE customers SET gender = COALESCE(gender, ?), birth_date = COALESCE(birth_date, ?), email = COALESCE(email, ?), address = COALESCE(address, ?), notes = ?,
                member_id = COALESCE(member_id, ?), branch_id = COALESCE(branch_id, ?), member_since = COALESCE(member_since, ?), member_sale_id = COALESCE(member_sale_id, ?),
                zenwel_visits = zenwel_visits + ?, zenwel_no_shows = zenwel_no_shows + ?, zenwel_total_sales = zenwel_total_sales + ?,
                zenwel_last_visit_at = GREATEST(COALESCE(zenwel_last_visit_at, ?), COALESCE(?, zenwel_last_visit_at)), updated_at = NOW() WHERE id = ?',
                [$s->gender, $s->birth_date, $s->email, $s->address, $catatan, $s->member_id, $s->branch_id, $s->member_since, $s->member_sale_id,
                    $s->zenwel_visits, $s->zenwel_no_shows, $s->zenwel_total_sales, $s->zenwel_last_visit_at, $s->zenwel_last_visit_at, $target]);
            DB::delete('DELETE FROM customers WHERE id = ?', [$id]);
            Audit::catat($request->user()->id, 'customer.gabung', 'customers', $target, (array) $s, ['merged_from' => $id]);
        });

        return redirect("/customer/$target");
    }

    // Penyesuaian poin manual (Admin): wajib alasan, tercatat di ledger dan audit log.
    public function poin(Request $request, int $id)
    {
        abort_unless(DB::table('customers')->where('id', $id)->exists(), 404);
        $d = $request->validate(['points' => 'required|integer|not_in:0|between:-1000000,1000000', 'note' => 'required|string|max:255']);
        $saldo = Poin::ubah($id, 'adjust', (int) $d['points'], $request->user()->id, trim($d['note']));
        Audit::catat($request->user()->id, 'poin.adjust', 'customers', $id, null, ['points' => (int) $d['points'], 'saldo' => $saldo, 'note' => trim($d['note'])]);

        return back();
    }

    private function validated(Request $request, ?int $id = null): array
    {
        $d = $request->validate([
            'name' => 'required|string|max:255',
            'phone' => 'required|string|max:30',
            'gender' => 'nullable|in:F,M',
            'birth_date' => 'nullable|date_format:Y-m-d|before:today',
            'email' => 'nullable|email|max:255',
            'address' => 'nullable|string|max:255',
            'notes' => 'nullable|string|max:1000',
        ]);

        $hp = Phone::normalize($d['phone']);
        if (! $hp) {
            throw ValidationException::withMessages(['phone' => 'Nomor HP tidak valid (9 sampai 15 digit).']);
        }
        if ($ada = DB::selectOne('SELECT name FROM customers WHERE phone = ? AND id <> ?', [$hp, (int) $id])) {
            throw ValidationException::withMessages(['phone' => "Nomor sudah terdaftar atas nama {$ada->name}."]);
        }

        return [
            'name' => trim($d['name']), 'phone' => $hp, 'gender' => $d['gender'] ?? null, 'birth_date' => $d['birth_date'] ?? null,
            'email' => ($d['email'] ?? null) ?: null, 'address' => ($d['address'] ?? null) ?: null, 'notes' => ($d['notes'] ?? null) ?: null,
        ];
    }
}
