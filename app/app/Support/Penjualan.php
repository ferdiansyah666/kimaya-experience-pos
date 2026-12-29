<?php

namespace App\Support;

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

// Satu-satunya tempat aturan transaksi kasir: hitung() untuk pratinjau dan simpan() untuk menyimpan memakai hitungan yang SAMA.
// Browser hanya mengirim niat (item, diskon yang dipilih, pembayaran); harga, diskon, pajak, dan total selalu dihitung di sini.
//
// Dua jenis masalah:
//  - galat keras (ValidationException): data tidak masuk akal / dilarang aturan, mis. terapis cabang lain, diskon member untuk non-member.
//  - 'problems' (daftar kalimat): kekurangan yang wajar saat keranjang masih disusun (belum pilih terapis, pembayaran kurang).
//    Pratinjau menampilkannya sebagai "kenapa tombol Bayar belum aktif"; simpan() menolak selama daftar ini tidak kosong.
class Penjualan
{
    // $items[]: type (service|product|membership), variant_id / product_id, qty, therapist_id, options[], discount{kind,type_id,mode,value,reason}
    // $trx: diskon transaksi {kind: preset|manual, ...} atau null. $bayar[]: method_id, amount, tendered, reference, points
    // $bahanNanti = transaksi baru dari kasir: bahan pilihan boleh kosong, dipilih nanti di Agenda (stok dipotong saat itu)
    // $tips[]: therapist_id, amount. Tip di luar tagihan (tanpa pajak, poin, komisi), wajib dibayar dengan uang bersama tagihan.
    public static function hitung(int $cabang, ?int $customerId, array $items, ?array $trx = null, array $bayar = [], bool $bahanNanti = false, array $tips = []): array
    {
        $b = DB::selectOne('SELECT * FROM branches WHERE id = ?', [$cabang]);
        $cust = $customerId ? DB::selectOne('SELECT id, name, phone, birth_date, member_id FROM customers WHERE id = ?', [$customerId]) : null;
        if ($customerId && ! $cust) {
            throw ValidationException::withMessages(['customer_id' => 'Customer tidak ditemukan.']);
        }
        $member = (bool) ($cust->member_id ?? false);
        $mem = Setting::get('membership');
        $poin = Setting::get('poin');
        $masalah = [];

        $lines = [];
        foreach (array_values($items) as $i => $it) {
            $lines[] = self::baris($i, $it, $cabang, $cust, $masalah, $bahanNanti);
        }
        if (! $lines) {
            $masalah[] = 'Keranjang masih kosong.';
        }
        if (! $cust && array_filter($lines, fn ($l) => $l['type'] !== 'product')) {
            $masalah[] = 'Pilih customer dulu (wajib untuk layanan dan Magic Card).';
        }
        if (count(array_filter($lines, fn ($l) => $l['type'] === 'membership')) > 1) {
            throw ValidationException::withMessages(['items' => 'Magic Card hanya boleh satu per transaksi.']);
        }

        self::cekPaket($lines);
        self::diskonBaris($lines, $items, $cabang, $cust, $member, $mem);
        self::diskonTransaksi($lines, $trx, $cabang, $lines && array_filter($lines, fn ($l) => $l['kind'] === 'member'));

        // ---- total
        $subtotal = array_sum(array_column($lines, 'gross'));
        $diskon = array_sum(array_column($lines, 'discount'));
        $base = $subtotal - $diskon;
        // Penjualan voucher tidak kena service charge dan pajak (dikenakan saat voucher dipakai membayar layanan)
        $nilaiVoucher = array_sum(array_map(fn ($l) => $l['type'] === 'voucher' ? $l['net'] : 0, $lines));
        [$svc, $tax, $grand] = self::total($base - $nilaiVoucher, $b);
        $grand += $nilaiVoucher;

        // ---- poin yang akan didapat: member saja, dari nilai LAYANAN setelah diskon (bukan produk / Magic Card)
        $nilaiLayanan = array_sum(array_map(fn ($l) => $l['type'] === 'service' ? $l['net'] : 0, $lines));

        // ---- pembayaran
        $vouchers = [];
        $pay = self::pembayaran($bayar, $cabang, $member, $cust, $poin, $masalah, $lines, ['batas' => $grand - $nilaiVoucher, 'barang' => $base - $nilaiVoucher, 'kartu' => ($k = array_sum(array_map(fn ($l) => $l['type'] === 'membership' ? $l['net'] : 0, $lines))) ? self::total($k, $b)[2] : 0], $vouchers);
        $tip = self::tip($tips, $cabang);
        $tipTotal = array_sum(array_column($tip, 'amount'));
        $dibayar = array_sum(array_column($pay, 'amount'));
        $sisa = $grand + $tipTotal - $dibayar;
        $poinDipakai = array_sum(array_column($pay, 'points_used'));
        $pakaiGift = (bool) array_filter($vouchers, fn ($v) => ! $v['error'] && $v['type'] === 'gift');   // dibayar Gift Voucher: tanpa poin (keputusan pemilik)
        // beli Magic Card di keranjang yang sama = sudah member untuk poin transaksi ini
        $jadiMember = $member || array_filter($lines, fn ($l) => $l['type'] === 'membership');
        $dapat = ! $pakaiGift && $jadiMember && $poin['enabled'] && $nilaiLayanan >= $poin['min_transaction'] && ($poinDipakai === 0 || $poin['earn_on_redeem'])
            ? intdiv($nilaiLayanan, max(1, (int) $poin['per_amount'])) : 0;

        if ($lines && $sisa > 0) {
            $masalah[] = 'Pembayaran masih kurang Rp '.number_format($sisa, 0, ',', '.').'.';
        }
        if ($sisa < 0) {
            $masalah[] = 'Pembayaran lebih Rp '.number_format(-$sisa, 0, ',', '.').' dari tagihan.';
        }
        foreach ($vouchers as $v) {
            if ($v['error']) {
                $masalah[] = "Voucher {$v['code']} tidak bisa dipakai: ".explode("\n", $v['error'])[0];
            }
        }
        if ($tipTotal && array_sum(array_map(fn ($p) => in_array($p['type'], ['voucher', 'point'], true) ? $p['amount'] : 0, $pay)) > $grand) {
            $masalah[] = 'Tip harus dibayar dengan uang, bukan voucher atau poin.';
        }

        return [
            'lines' => $lines, 'subtotal' => $subtotal, 'discount_total' => $diskon,
            'service_percent' => $b->service_enabled ? (float) $b->service_percent : 0.0, 'service_total' => $svc,
            'tax_percent' => $b->tax_enabled ? (float) $b->tax_percent : 0.0, 'tax_total' => $tax,
            'price_mode' => $b->price_mode, 'grand_total' => $grand,
            'tips' => $tip, 'tip_total' => $tipTotal, 'payments' => $pay, 'paid' => $dibayar, 'remaining' => $sisa,
            'change' => array_sum(array_map(fn ($p) => max(0, ($p['tendered'] ?? 0) - $p['amount']), $pay)),
            'points_earned' => $dapat, 'points_used' => $poinDipakai, 'member' => $member, 'vouchers' => $vouchers, 'problems' => array_values(array_unique($masalah)),
        ];
    }

    // Menyimpan transaksi di $cabang. Semua dalam satu transaksi DB; customer dikunci supaya dua kasir tidak saling menimpa.
    // $in: customer_id, appointment_id, items, trx, payments, note. Mengembalikan id penjualan.
    public static function simpan(User $user, int $cabang, array $in): int
    {
        return DB::transaction(function () use ($user, $cabang, $in) {
            $custId = $in['customer_id'] ?? null;
            if ($custId) {
                DB::selectOne('SELECT id FROM customers WHERE id = ? FOR UPDATE', [$custId]);
            }
            Voucher::kunci($in['payments'] ?? []);

            $agenda = null;
            if ($aid = $in['appointment_id'] ?? null) {
                $agenda = DB::selectOne('SELECT * FROM appointments WHERE id = ? AND branch_id = ? FOR UPDATE', [$aid, $cabang]);
                if (! $agenda || ! in_array($agenda->status, ['arrived', 'in_progress'], true)) {
                    throw ValidationException::withMessages(['appointment_id' => 'Agenda ini tidak bisa dibayar (belum hadir, sudah selesai, atau dibatalkan).']);
                }
                if (DB::selectOne("SELECT 1 AS x FROM sales WHERE appointment_id = ? AND status = 'completed'", [$aid])) {
                    throw ValidationException::withMessages(['appointment_id' => 'Agenda ini sudah dibayar.']);
                }
                $custId = (int) $agenda->customer_id;   // pelanggan agenda yang menentukan, bukan kiriman browser
            }

            $r = self::hitung($cabang, $custId, $in['items'] ?? [], $in['trx'] ?? null, $in['payments'] ?? [], self::bahanNanti($in), $in['tips'] ?? []);
            if ($r['problems']) {
                throw ValidationException::withMessages(['problems' => $r['problems'][0]]);
            }
            // agenda dibayar = ditandai Selesai lengkap: treatment-nya tidak boleh tertinggal di luar faktur (kasus Solo 14 Des).
            // Dihitung per unit, bukan per varian, supaya ganti durasi/treatment di kasir tetap boleh.
            if ($agenda) {
                $isi = DB::select('SELECT s.name FROM appointment_items i JOIN service_variants v ON v.id = i.variant_id JOIN services s ON s.id = v.service_id WHERE i.appointment_id = ? ORDER BY i.start_at, i.id', [$agenda->id]);
                $unit = array_sum(array_map(fn ($l) => $l['type'] === 'service' ? $l['qty'] : 0, $r['lines']));
                if ($unit < count($isi)) {
                    throw ValidationException::withMessages(['items' => 'Agenda ini berisi '.count($isi).' treatment ('.implode(', ', array_column($isi, 'name'))."), keranjang baru $unit. Masukkan semua treatment agenda, atau hapus treatment yang batal dari Agenda dulu."]);
                }
            }

            $cs = self::csBertugas($cabang, $in['cs_id'] ?? null);
            $b = DB::selectOne('SELECT code FROM branches WHERE id = ?', [$cabang]);
            $invoice = Nomor::buat('KE-'.$b->code.'-'.now(Jadwal::TZ)->format('ymd'));
            DB::insert('INSERT INTO sales (invoice_no, branch_id, customer_id, appointment_id, cashier_id, cs_id, subtotal, discount_total, service_percent, service_total, tax_percent, tax_total, price_mode, grand_total, tip_total, status, refund_status, note, sold_at, created_at, updated_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, \'completed\', \'none\', ?, ?, NOW(), NOW())', [
                $invoice, $cabang, $custId, $agenda->id ?? null, $user->id, $cs, $r['subtotal'], $r['discount_total'], $r['service_percent'], $r['service_total'],
                $r['tax_percent'], $r['tax_total'], $r['price_mode'], $r['grand_total'], $r['tip_total'], trim((string) ($in['note'] ?? '')) ?: null, now()->toDateTimeString(),
            ]);
            $sale = (int) DB::getPdo()->lastInsertId();
            foreach ($r['tips'] as $t) {
                DB::insert('INSERT INTO sale_tips (sale_id, therapist_id, amount) VALUES (?, ?, ?)', [$sale, $t['therapist_id'], $t['amount']]);
            }
            Cabang::daftar($custId, $cabang);

            foreach ($r['lines'] as $l) {
                // voucher dan Magic Card: komisi untuk CS bertugas; layanan dan produk: komisi terapis
                $jualan = in_array($l['type'], ['voucher', 'membership'], true);
                // produk dengan aturan penerima CS: komisi ke CS bertugas saja, terapis tidak dapat
                $produkCs = $l['type'] === 'product' && $cs ? Komisi::produkCs((int) $l['item_id'], $l['qty'], $l['net']) : null;
                $bagi = 1 + count($l['tambahan'] ?? []);   // jumlah terapis yang berbagi komisi baris ini
                [$komisi, $label] = $jualan || $produkCs ? [0, null] : Komisi::hitung($l['type'], $l['item_id'], $l['therapist_id'], $l['qty'], $l['net'], $bagi);
                [$kCs, $lCs] = $produkCs ?? ($jualan && $cs && empty($l['compliment']) ? Komisi::cs($l['type'], $l['item_id'], $l['qty'], $l['net']) : [0, null]);
                DB::insert('INSERT INTO sale_items (sale_id, item_type, item_id, package_id, item_name, options, therapist_id, qty, price, discount, discount_kind, discount_type_id, discount_reason, net_amount, commission_amount, commission_label, cs_commission_amount, cs_commission_label) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)', [
                    $sale, $l['type'], $l['item_id'], $l['package_id'] ?? null, $l['name'], $l['options'] ? json_encode($l['options']) : null, $jualan ? null : $l['therapist_id'], $l['qty'], $l['price'],
                    $l['discount'], $l['kind'], $l['type_id'], $l['reason'], $l['net'], $komisi, $label, $kCs, $lCs,
                ]);
                $baris = (int) DB::getPdo()->lastInsertId();
                foreach ($l['tambahan'] ?? [] as $t) {
                    [$k, $lb] = Komisi::hitung('service', $l['item_id'], $t, $l['qty'], $l['net'], $bagi);
                    DB::insert('INSERT INTO sale_item_therapists (sale_item_id, therapist_id, commission_amount, commission_label) VALUES (?, ?, ?, ?)', [$baris, $t, $k, $lb]);
                }
                self::potongStok($l, $cabang, $user->id, $sale, $invoice);
                if ($l['type'] === 'voucher' && ! empty($l['compliment'])) {
                    $c = DB::selectOne('SELECT name, phone FROM customers WHERE id = ?', [$custId]);
                    $kode = Voucher::terbit($l['item_id'], $l['qty'], ['source' => 'free', 'user_id' => $user->id, 'sale_id' => $sale, 'customer_id' => $custId, 'recipient_name' => $c->name, 'recipient_phone' => $c->phone, 'reason' => $l['alasan'], 'amount' => $l['saldo']]);
                    Audit::catat($user->id, 'voucher.compliment', 'customers', $custId, null, ['kode' => implode(', ', $kode), 'template' => $l['name'], 'alasan' => $l['alasan'], 'faktur' => $invoice]);
                } elseif ($l['type'] === 'voucher') {
                    Voucher::terbit($l['item_id'], $l['qty'], ['source' => 'sold', 'user_id' => $user->id, 'sale_id' => $sale, 'customer_id' => $custId, 'amount' => $l['price']]);
                }
            }
            foreach ($r['payments'] as $p) {
                DB::insert('INSERT INTO sale_payments (sale_id, payment_method_id, voucher_code_id, voucher_services, points_used, amount, tendered, reference) VALUES (?, ?, ?, ?, ?, ?, ?, ?)', [$sale, $p['method_id'], $p['voucher_code_id'], $p['services'] ? json_encode($p['services']) : null, $p['points_used'], $p['amount'], $p['tendered'], $p['reference']]);
                // gift: potong saldo (kolom dievaluasi kiri ke kanan, jadi status memakai saldo baru); habis = used dengan faktur terakhir
                if ($p['voucher_code_id'] && $p['gift'] && ! DB::update("UPDATE voucher_codes SET balance = balance - ?, status = IF(balance = 0, 'used', 'active'), used_sale_id = IF(balance = 0, ?, NULL), used_at = IF(balance = 0, ?, NULL), updated_at = NOW() WHERE id = ? AND status = 'active' AND balance >= ?",
                    [$p['amount'], $sale, now()->toDateTimeString(), $p['voucher_code_id'], $p['amount']])) {
                    throw ValidationException::withMessages(['payments' => 'Saldo voucher sudah berubah, periksa ulang.']);
                }
                if ($p['voucher_code_id'] && ! $p['gift'] && ! DB::update("UPDATE voucher_codes SET uses_left = IF(uses_left IS NULL, NULL, uses_left - ?), status = IF(uses_left IS NULL OR uses_left = 0, 'used', 'active'), used_sale_id = IF(uses_left IS NULL OR uses_left = 0, ?, used_sale_id), used_at = IF(uses_left IS NULL OR uses_left = 0, ?, used_at), updated_at = NOW() WHERE id = ? AND status = 'active'", [count($p['services'] ?? [1]), $sale, now()->toDateTimeString(), $p['voucher_code_id']])) {
                    throw ValidationException::withMessages(['payments' => 'Kode voucher sudah tidak aktif.']);
                }
            }

            if ($custId) {
                if ($r['points_used'] > 0) {
                    Poin::ubah($custId, 'redeem', -$r['points_used'], $user->id, $invoice, $sale);
                }
                if ($r['points_earned'] > 0) {
                    Poin::ubah($custId, 'earn', $r['points_earned'], $user->id, $invoice, $sale);
                }
            }
            foreach ($r['lines'] as $l) {
                if ($l['type'] === 'membership') {
                    // lewati ID yang sudah dipakai (mis. member hasil migrasi) supaya UNIQUE tidak pecah
                    do {
                        $mid = Nomor::buat('MC-'.$b->code, 5);
                    } while (DB::selectOne('SELECT 1 AS x FROM customers WHERE member_id = ?', [$mid]));
                    DB::update('UPDATE customers SET member_id = ?, member_since = NOW(), member_sale_id = ?, updated_at = NOW() WHERE id = ?', [$mid, $sale, $custId]);
                }
                if ($l['kind'] === 'birthday') {
                    DB::insert('INSERT INTO birthday_claims (customer_id, year, sale_id) VALUES (?, ?, ?)', [$custId, $l['birthday_year'], $sale]);
                }
            }
            if (! $agenda && $custId) {
                self::agendaDariKasir($user, $cabang, (int) $custId, $sale, $in);
            }
            if ($agenda) {
                DB::update("UPDATE appointments SET status = 'done', updated_at = NOW() WHERE id = ?", [$agenda->id]);
                // dibayar saat masih Hadir = Dikerjakan dicatat otomatis; kalau sudah Dikerjakan, jam aslinya tetap
                foreach ($agenda->status === 'arrived' ? ['in_progress', 'done'] : ['done'] as $st) {
                    Agenda::catat($agenda->id, $st, $user->id);
                }
            }
            if ($r['discount_total'] > 0) {
                Audit::catat($user->id, 'penjualan.diskon', 'sales', $sale, null, ['invoice' => $invoice, 'discount_total' => $r['discount_total'],
                    'lines' => array_values(array_map(fn ($l) => ['name' => $l['name'], 'kind' => $l['kind'], 'discount' => $l['discount'], 'reason' => $l['reason']], array_filter($r['lines'], fn ($l) => $l['discount'] > 0)))]);
            }

            return $sale;
        }, 3);   // dicoba ulang bila saling kunci dengan penjualan voucher berkuota yang bersamaan
    }

    // Layanan yang dibayar langsung di kasir otomatis tercatat di Agenda dan tertaut ke faktur. Syarat: ada customer (agenda wajib punya customer)
    // dan semua layanan sudah ada terapisnya; selain itu faktur tetap jadi tanpa agenda. Jam mulai = isian kasir (kosong = sekarang), layanan berurutan.
    // Jam sudah lewat atau sekarang = Selesai; jam di depan = Dipesan (sudah dibayar, ditandai dari faktur lunas). Bentrok terapis menggagalkan transaksi.
    // CS bertugas wajib dipilih di setiap transaksi kasir (staf CS aktif cabang ini). Mengembalikan id CS yang sah.
    private static function csBertugas(int $cabang, $id): int
    {
        $ids = array_map(fn ($r) => (int) $r->id, DB::select("SELECT id FROM therapists WHERE branch_id = ? AND is_active = 1 AND category = 'cs'", [$cabang]));
        if (! $ids) {
            throw ValidationException::withMessages(['cs_id' => 'Belum ada staf CS aktif di cabang ini. Tambahkan di menu Terapis & CS, tab CS.']);
        }
        if (! in_array((int) $id, $ids, true)) {
            throw ValidationException::withMessages(['cs_id' => 'Pilih CS yang bertugas.']);
        }

        return (int) $id;
    }

    private static function agendaDariKasir(User $user, int $cabang, int $customer, int $sale, array $in): void
    {
        $items = [];
        foreach ($in['items'] ?? [] as $it) {
            if (($it['type'] ?? '') !== 'service') {
                continue;
            }
            if (empty($it['therapist_id'])) {
                return;
            }
            for ($n = 0; $n < max(1, (int) ($it['qty'] ?? 1)); $n++) {
                $items[] = ['variant_id' => $it['variant_id'], 'therapist_id' => $it['therapist_id'], 'tambahan' => $it['tambahan'] ?? [], 'options' => $it['options'] ?? [], 'package_item_id' => $it['package_item_id'] ?? null];
            }
        }
        if (! $items) {
            return;
        }

        $mulai = ($j = $in['jadwal'] ?? null) ? Carbon::createFromFormat('Y-m-d\TH:i', $j, Jadwal::TZ)->utc() : now()->startOfMinute();
        Jadwal::kunci(Agenda::terapisSemua($items));
        $rows = Agenda::selesai(Agenda::susun($cabang, $mulai->toDateTimeString(), $items), $in['selesai'] ?? null);
        Agenda::tolakSibuk($rows);

        // jam sekarang/lewat: Selesai, kecuali ada layanan yang bahannya belum dipilih -> Hadir, menunggu Mulai dikerjakan di Agenda (isi bahan di situ)
        $lewat = $mulai->lte(now());
        $perluBahan = (bool) array_filter($rows, fn ($r) => Agenda::bahanKurang((int) $r['variant_id'], $r['options']));
        $langkah = ! $lewat ? ['booked'] : ($perluBahan ? ['booked', 'arrived'] : ['booked', 'arrived', 'in_progress', 'done']);
        $kode = DB::selectOne('SELECT code FROM branches WHERE id = ?', [$cabang])->code;
        DB::insert('INSERT INTO appointments (number, branch_id, customer_id, start_at, status, source, created_by, created_at, updated_at) VALUES (?, ?, ?, ?, ?, \'kasir\', ?, NOW(), NOW())', [
            Nomor::buat('AG-'.$kode.'-'.now(Jadwal::TZ)->format('ymd')), $cabang, $customer, $rows[0]['start'], end($langkah), $user->id,
        ]);
        $id = (int) DB::getPdo()->lastInsertId();
        Agenda::simpanItems($id, $rows);
        foreach ($langkah as $st) {
            Agenda::catat($id, $st, $user->id);
        }
        DB::update('UPDATE sales SET appointment_id = ? WHERE id = ?', [$id, $sale]);
    }

    // Kasir tidak menanyakan bahan: transaksi baru selalu boleh tanpa bahan, bahan diisi di Agenda saat Mulai dikerjakan.
    // Membayar agenda yang sudah ada menutupnya jadi Selesai, jadi bahan tetap wajib di sana (sudah diisi saat Mulai dikerjakan).
    public static function bahanNanti(array $in): bool
    {
        return ! ($in['appointment_id'] ?? null);
    }

    // ---------------------------------------------------------------- void

    // Daftar dampak void untuk ditampilkan ke yang memutuskan ("Bila disetujui, sistem otomatis: ...").
    // Hanya membaca; batalkan() yang benar-benar menjalankannya dengan aturan yang sama.
    public static function dampakVoid(int $id): array
    {
        $s = DB::selectOne('SELECT customer_id, appointment_id FROM sales WHERE id = ?', [$id]);
        $out = ['Faktur jadi Void, keluar dari laporan penjualan'];

        $stok = DB::select("SELECT p.name FROM stock_movements m JOIN products p ON p.id = m.product_id WHERE m.sale_id = ? AND m.type IN ('sale', 'usage') GROUP BY p.id, p.name ORDER BY p.name", [$id]);
        if ($stok) {
            $out[] = 'Stok dikembalikan ('.implode(', ', array_column($stok, 'name')).')';
        }
        foreach (DB::select('SELECT t.name, CAST(SUM(k.amount) AS SIGNED) AS total FROM (SELECT therapist_id, commission_amount AS amount FROM sale_items WHERE sale_id = ?
                UNION ALL SELECT x.therapist_id, x.commission_amount FROM sale_item_therapists x JOIN sale_items i ON i.id = x.sale_item_id WHERE i.sale_id = ?) k
            JOIN therapists t ON t.id = k.therapist_id WHERE k.amount > 0 GROUP BY t.id, t.name', [$id, $id]) as $k) {
            $out[] = "Komisi {$k->name} Rp ".number_format($k->total, 0, ',', '.').' dibatalkan';
        }
        $kcs = DB::selectOne('SELECT t.name, CAST(SUM(i.cs_commission_amount) AS SIGNED) AS total FROM sale_items i JOIN sales s ON s.id = i.sale_id JOIN therapists t ON t.id = s.cs_id WHERE i.sale_id = ? GROUP BY t.id, t.name HAVING total > 0', [$id]);
        if ($kcs) {
            $out[] = "Komisi CS {$kcs->name} Rp ".number_format($kcs->total, 0, ',', '.').' dibatalkan';
        }
        $poin = DB::selectOne("SELECT CAST(COALESCE(SUM(CASE WHEN type = 'earn' THEN points END), 0) AS SIGNED) AS dapat, CAST(COALESCE(SUM(CASE WHEN type = 'redeem' THEN -points END), 0) AS SIGNED) AS pakai FROM point_ledger WHERE sale_id = ?", [$id]);
        if ($poin->dapat > 0) {
            $out[] = number_format($poin->dapat, 0, ',', '.').' poin yang didapat ditarik kembali';
        }
        if ($poin->pakai > 0) {
            $out[] = number_format($poin->pakai, 0, ',', '.').' poin yang dipakai dikembalikan';
        }
        if (DB::selectOne('SELECT 1 AS x FROM birthday_claims WHERE sale_id = ?', [$id])) {
            $out[] = 'Klaim benefit ulang tahun dibuka lagi';
        }
        if ($s->customer_id && DB::selectOne('SELECT 1 AS x FROM customers WHERE id = ? AND member_sale_id = ?', [$s->customer_id, $id])) {
            $out[] = 'Status member (Magic Card) dicabut';
        }
        if ($s->appointment_id) {
            $out[] = DB::selectOne("SELECT 1 AS x FROM appointments WHERE id = ? AND source = 'kasir'", [$s->appointment_id])
                ? 'Agenda dari kasir dibatalkan, jadwal terapis dilepas'
                : 'Agenda kembali ke status Hadir, bisa dibayar ulang';
        }

        return [...$out, ...Circle::dampak($id), ...Voucher::dampak($id)];
    }

    // Membatalkan transaksi dalam satu transaksi DB. Void tidak bisa diurungkan: bila perlu, kasir menginput ulang.
    // Voucher: yang dipakai kembali aktif, yang dijual (belum dipakai) dibatalkan. Settlement QRIS menyusul bersama modulnya.
    public static function batalkan(int $id, int $userId): void
    {
        DB::transaction(function () use ($id, $userId) {
            $s = DB::selectOne('SELECT * FROM sales WHERE id = ? FOR UPDATE', [$id]);
            if (! $s || $s->status !== 'completed') {
                throw ValidationException::withMessages(['sale' => 'Faktur ini sudah void atau tidak ditemukan.']);
            }
            if ($s->origin === 'zenwel') {   // riwayat impor: stok, poin, dan voucher-nya tidak pernah dibukukan POS, jadi tidak bisa dibalik
                throw ValidationException::withMessages(['sale' => 'Faktur riwayat Zenwel tidak bisa di-void.']);
            }
            DB::update("UPDATE sales SET status = 'void', updated_at = NOW() WHERE id = ?", [$id]);

            // stok: bahan resep dan produk jual kembali ke cabang faktur
            $invoice = $s->invoice_no;
            foreach (DB::select("SELECT product_id, CAST(SUM(qty) AS SIGNED) AS qty FROM stock_movements WHERE sale_id = ? AND type IN ('sale', 'usage') GROUP BY product_id", [$id]) as $m) {
                Stok::ubah($m->product_id, $s->branch_id, 'void', -$m->qty, $userId, "Void $invoice", null, $id);
            }

            if ($s->customer_id) {
                DB::selectOne('SELECT id FROM customers WHERE id = ? FOR UPDATE', [$s->customer_id]);
                $poin = DB::selectOne("SELECT CAST(COALESCE(SUM(CASE WHEN type = 'earn' THEN points END), 0) AS SIGNED) AS dapat, CAST(COALESCE(SUM(CASE WHEN type = 'redeem' THEN -points END), 0) AS SIGNED) AS pakai FROM point_ledger WHERE sale_id = ?", [$id]);
                // poin yang didapat boleh membuat saldo minus bila sudah terpakai di faktur lain
                if ($poin->dapat > 0) {
                    Poin::ubah($s->customer_id, 'void', -$poin->dapat, $userId, "Void $invoice", $id, true);
                }
                if ($poin->pakai > 0) {
                    Poin::ubah($s->customer_id, 'void', $poin->pakai, $userId, "Void $invoice", $id);
                }
                DB::delete('DELETE FROM birthday_claims WHERE sale_id = ?', [$id]);
                DB::update('UPDATE customers SET member_id = NULL, member_since = NULL, member_sale_id = NULL, updated_at = NOW() WHERE id = ? AND member_sale_id = ?', [$s->customer_id, $id]);
            }

            if ($s->appointment_id && DB::selectOne("SELECT 1 AS x FROM appointments WHERE id = ? AND source = 'kasir' AND status NOT IN ('cancelled', 'no_show')", [$s->appointment_id])) {
                DB::update("UPDATE appointments SET status = 'cancelled', cancelled_by = ?, updated_at = NOW() WHERE id = ?", [$userId, $s->appointment_id]);
                DB::insert("INSERT INTO appointment_logs (appointment_id, status, user_id, created_at) VALUES (?, 'cancelled', ?, NOW())", [$s->appointment_id, $userId]);
            } elseif ($s->appointment_id && DB::selectOne("SELECT 1 AS x FROM appointments WHERE id = ? AND status = 'done'", [$s->appointment_id])) {
                DB::update("UPDATE appointments SET status = 'arrived', updated_at = NOW() WHERE id = ?", [$s->appointment_id]);
                DB::insert("INSERT INTO appointment_logs (appointment_id, status, user_id, created_at) VALUES (?, 'arrived', ?, NOW())", [$s->appointment_id, $userId]);
            }
            Voucher::balikkan($id, $userId, $invoice);
            Circle::batalkanSale($id, $userId);   // komisi Circle faktur ini ikut dibatalkan (void maupun refund)
            DB::update("UPDATE shop_orders SET status = 'refunded', updated_at = NOW() WHERE sale_id = ?", [$id]);   // pesanan Toko Online: uang dikembalikan lewat alur refund
            Audit::catat($userId, 'penjualan.void', 'sales', $id, ['status' => 'completed'], ['status' => 'void', 'invoice' => $invoice, 'grand_total' => (int) $s->grand_total]);
        });
    }

    // ---------------------------------------------------------------- baris item

    private static function baris(int $i, array $it, int $cabang, ?object $cust, array &$masalah, bool $bahanNanti = false): array
    {
        $qty = (int) ($it['qty'] ?? 1);
        if ($qty < 1 || $qty > 99) {
            throw ValidationException::withMessages(["items.$i.qty" => 'Jumlah harus 1 sampai 99.']);
        }
        $l = ['type' => $it['type'], 'item_id' => null, 'name' => '', 'options' => null, 'therapist_id' => null, 'qty' => $qty, 'price' => 0,
            'discount' => 0, 'kind' => 'none', 'type_id' => null, 'reason' => null];

        if ($it['type'] === 'service') {
            $v = DB::selectOne('SELECT v.id, v.service_id, v.duration_min, s.name AS service, v.base_price AS price FROM service_variants v JOIN services s ON s.id = v.service_id
                WHERE s.branch_id = ? AND v.id = ? AND v.is_active = 1 AND s.is_active = 1', [$cabang, $it['variant_id'] ?? 0]);
            if (! $v) {
                throw ValidationException::withMessages(["items.$i.variant_id" => 'Layanan tidak tersedia di cabang ini.']);
            }
            $pk = null;
            if ($pid = (int) ($it['package_item_id'] ?? 0)) {
                $pk = DB::selectOne('SELECT i.id, i.package_id, i.price, p.name FROM service_package_items i JOIN service_packages p ON p.id = i.package_id WHERE i.id = ? AND i.variant_id = ? AND p.is_active = 1 AND p.branch_id = ?', [$pid, $v->id, $cabang]);
                if (! $pk) {
                    throw ValidationException::withMessages(["items.$i.package_item_id" => 'Paket ini sudah tidak tersedia. Hapus lalu tambahkan lagi.']);
                }
            }
            $l = [...$l, 'item_id' => (int) $v->id, 'name' => "{$v->service} {$v->duration_min} menit".($pk ? " ({$pk->name})" : ''), 'price' => $pk ? (int) $pk->price : (int) $v->price,
                'service_id' => (int) $v->service_id, 'package_item_id' => $pk ? (int) $pk->id : null, 'package_id' => $pk ? (int) $pk->package_id : null, 'qty' => $pk ? 1 : $qty];

            if ($tid = (int) ($it['therapist_id'] ?? 0)) {
                if (! DB::selectOne('SELECT id FROM therapists WHERE id = ? AND branch_id = ? AND is_active = 1 AND category = \'terapis\'', [$tid, $cabang])) {
                    throw ValidationException::withMessages(["items.$i.therapist_id" => 'Terapis tidak ditemukan di cabang ini.']);
                }
                $l['therapist_id'] = $tid;
            } else {
                $masalah[] = "Pilih terapis untuk {$l['name']}.";
            }
            // terapis tambahan (treatment 2+ terapis): komisinya dibagi rata jumlah terapis
            $l['tambahan'] = array_values(array_diff(array_unique(array_map('intval', $it['tambahan'] ?? [])), [(int) $l['therapist_id']]));
            foreach ($l['tambahan'] as $t) {
                if (! DB::selectOne('SELECT id FROM therapists WHERE id = ? AND branch_id = ? AND is_active = 1 AND category = \'terapis\'', [$t, $cabang])) {
                    throw ValidationException::withMessages(["items.$i.tambahan" => 'Terapis tambahan tidak ditemukan di cabang ini.']);
                }
            }
            $l['options'] = self::opsi($i, $l, $cabang, $it['options'] ?? [], $masalah, $bahanNanti);
        } elseif ($it['type'] === 'product') {
            $p = DB::selectOne('SELECT id, name, price FROM products WHERE id = ? AND is_active = 1 AND is_sellable = 1 AND price IS NOT NULL', [$it['product_id'] ?? 0]);
            if (! $p) {
                throw ValidationException::withMessages(["items.$i.product_id" => 'Produk tidak bisa dijual.']);
            }
            $l = [...$l, 'item_id' => (int) $p->id, 'name' => $p->name, 'price' => (int) $p->price];
            if ($tid = (int) ($it['therapist_id'] ?? 0)) {
                if (! DB::selectOne('SELECT id FROM therapists WHERE id = ? AND branch_id = ? AND is_active = 1 AND category = \'terapis\'', [$tid, $cabang])) {
                    throw ValidationException::withMessages(["items.$i.therapist_id" => 'Terapis tidak ditemukan di cabang ini.']);
                }
                $l['therapist_id'] = $tid;
            }
        } elseif ($it['type'] === 'membership') {
            if ($cust && $cust->member_id) {
                throw ValidationException::withMessages(["items.$i.type" => "{$cust->name} sudah menjadi member."]);
            }
            if ($cust && (! $cust->phone || ! $cust->birth_date)) {
                throw ValidationException::withMessages(["items.$i.type" => 'Magic Card butuh nomor HP dan tanggal lahir customer. Lengkapi dulu di menu Customer.']);
            }
            $l = [...$l, 'name' => 'Magic Card', 'price' => (int) Setting::get('membership')['price'], 'qty' => 1];   // komisi penjual = CS bertugas
        } elseif ($it['type'] === 'voucher') {
            // dijual hanya di cabang tempat voucher berlaku, selama template aktif, masa berlaku & periode jual belum lewat, dan kuota masih ada.
            // FOR UPDATE: dua kasir yang menjual sisa kuota terakhir bersamaan tidak bisa sama-sama lolos.
            $h = Voucher::hariIni();
            $v = DB::selectOne('SELECT id, name, type, sell_price, min_amount, max_amount, quota, is_compliment FROM voucher_templates WHERE id = ? AND '.Voucher::SYARAT_JUAL.' FOR UPDATE', [$it['voucher_id'] ?? 0, $h, $h, $h, $cabang]);
            if (! $v) {
                throw ValidationException::withMessages(["items.$i.voucher_id" => 'Voucher ini tidak bisa dijual di cabang ini (nonaktif atau di luar periode jual).']);
            }
            $sisa = Voucher::sisaKuota($v);
            if ($sisa !== null && $qty > $sisa) {
                throw ValidationException::withMessages(["items.$i.qty" => $sisa ? "Kuota {$v->name} tinggal $sisa, termasuk yang sedang dipesan online." : "Kuota {$v->name} sudah habis."]);
            }
            $harga = (int) $v->sell_price;
            if ($v->type === 'gift') {
                // nominal diketik kasir; di luar batas jadi masalah (bukan galat) supaya pratinjau tetap jalan saat masih diketik
                $harga = (int) $v->min_amount === (int) $v->max_amount ? (int) $v->min_amount : (int) ($it['amount'] ?? 0);   // nominal tetap: harga = nominal
                if ($harga < max(1, $v->min_amount) || $harga > $v->max_amount) {
                    $masalah[] = "Nominal {$v->name} harus antara Rp ".number_format($v->min_amount, 0, ',', '.').' dan Rp '.number_format($v->max_amount, 0, ',', '.').'.';
                }
            }
            if ($v->is_compliment) {
                // E-Gift Compliment: gratis (Rp0), kode terbit untuk customer transaksi ini, alasan wajib (tercatat di kode & audit)
                $alasan = trim((string) ($it['reason'] ?? ''));
                if (mb_strlen($alasan) < 3) {
                    $masalah[] = "Isi alasan compliment {$v->name}.";
                }
                $l = [...$l, 'compliment' => true, 'alasan' => $alasan, 'saldo' => $v->type === 'gift' ? $harga : null];
                $harga = 0;
            }
            $l = [...$l, 'item_id' => (int) $v->id, 'name' => $v->name, 'price' => $harga];
        } else {
            throw ValidationException::withMessages(["items.$i.type" => 'Jenis item belum didukung.']);
        }
        $l['gross'] = $l['price'] * $l['qty'];

        return $l;
    }

    // Bahan pilihan per kelompok (kelompok dengan 2+ produk wajib satu): kurang lengkap hanya boleh bila $bahanNanti.
    // Bahan tetap dan kelompok 1 produk tidak dipilih (otomatis terpotong). Hasil disnapshot dengan nama: "Bahan N: produk".
    private static function opsi(int $i, array $l, int $cabang, array $pilihan, array &$masalah, bool $bahanNanti = false): ?array
    {
        $butuh = Agenda::kelompokButuhPilihan($l['service_id']);
        if (! $butuh) {
            return null;
        }
        $pilih = Agenda::opsi($l['service_id'], $pilihan, $i);   // validasi: tiap product_id milik kelompok yang benar, maks satu per kelompok
        if (count($pilih) < $butuh) {
            if (! $bahanNanti) {
                $masalah[] = "Bahan {$l['name']} belum dipilih lengkap. Buka Agenda, tekan Mulai dikerjakan, dan pilih bahannya dulu.";
            }
            if (! $pilih) {
                return null;
            }
        }
        $info = collect(DB::select('SELECT m.product_id, m.choice_group, p.name FROM service_materials m JOIN products p ON p.id = m.product_id WHERE m.service_id = ? AND m.is_choice = 1', [$l['service_id']]))->keyBy('product_id');

        return array_map(fn ($o) => ['product_id' => $o['product_id'], 'group' => 'Bahan '.$info[$o['product_id']]->choice_group, 'product' => $info[$o['product_id']]->name], $pilih);
    }

    // Paket harus utuh: tiap isi paket muncul sama banyak (2 paket yang sama = tiap isi 2 kali), supaya harga paket tidak dipakai sebagian
    private static function cekPaket(array $lines): void
    {
        $ada = [];
        foreach ($lines as $l) {
            if (! empty($l['package_item_id'])) {
                $ada[$l['package_id']][$l['package_item_id']] = ($ada[$l['package_id']][$l['package_item_id']] ?? 0) + 1;
            }
        }
        foreach ($ada as $pid => $n) {
            $jml = array_map(fn ($x) => $n[(int) $x->id] ?? 0, DB::select('SELECT id FROM service_package_items WHERE package_id = ?', [$pid]));
            if (count(array_unique($jml)) !== 1) {
                throw ValidationException::withMessages(['items' => 'Isi paket tidak lengkap. Hapus paketnya lalu tambahkan lagi.']);
            }
        }
    }

    // ---------------------------------------------------------------- diskon

    private static function diskonBaris(array &$lines, array $items, int $cabang, ?object $cust, bool $member, array $mem): void
    {
        $adaBirthday = false;
        $adaMember = false;
        foreach ($lines as $i => &$l) {
            $d = $items[$i]['discount'] ?? [];
            $kind = $d['kind'] ?? 'none';
            $e = fn (string $pesan) => ValidationException::withMessages(["items.$i.discount" => $pesan]);

            if ($kind === 'none') {
                continue;
            }
            // Magic Card boleh diskon preset/manual per baris (mis. KOL); voucher tidak
            if ($l['type'] === 'voucher') {
                throw $e('Voucher tidak bisa didiskon.');
            }
            if (! empty($l['package_item_id'])) {
                throw $e('Harga paket sudah termasuk potongan, tidak bisa didiskon lagi.');
            }

            if ($kind === 'member') {
                if (! $member) {
                    throw $e('Diskon member hanya untuk member.');
                }
                if ($l['type'] !== 'service' || ! self::berhakDiskonMember($l)) {
                    throw $e('Layanan ini tidak berhak diskon member.');
                }
                $l['discount'] = (int) round($l['gross'] * $mem['discount_percent'] / 100);
                $adaMember = true;
            } elseif ($kind === 'birthday') {
                $j = $member ? Member::jendela($cust->birth_date) : null;
                if (! $j) {
                    throw $e('Benefit ulang tahun hanya untuk member dalam masa ulang tahunnya.');
                }
                if ($adaBirthday) {
                    throw $e('Benefit ulang tahun hanya boleh dipakai satu kali.');
                }
                if ($l['type'] !== 'service' || (int) $l['item_id'] !== Member::hadiahUltah($cabang)) {
                    throw $e('Benefit ulang tahun hanya untuk treatment gratis ulang tahun.');
                }
                if (DB::selectOne('SELECT 1 AS x FROM birthday_claims WHERE customer_id = ? AND year = ?', [$cust->id, $j['year']])) {
                    throw $e('Benefit ulang tahun tahun ini sudah diklaim.');
                }
                $l['discount'] = $l['price'];   // satu unit gratis
                $l['birthday_year'] = $j['year'];
                $adaBirthday = true;
            } elseif ($kind === 'preset' || $kind === 'manual') {
                [$l['discount'], $l['type_id'], $l['reason']] = self::nilaiDiskon($d, $kind, $l['gross'], $cabang, $e);
            } else {
                throw $e('Jenis diskon tidak dikenal.');
            }
            $l['kind'] = $kind;
        }
        unset($l);

        // Diskon member tidak bisa digabung dengan preset/manual di transaksi yang sama (benefit ulang tahun tetap boleh)
        if ($adaMember) {
            foreach ($lines as $i => $l) {
                if (in_array($l['kind'], ['preset', 'manual'], true)) {
                    throw ValidationException::withMessages(["items.$i.discount" => 'Diskon member tidak bisa digabung dengan diskon lain.']);
                }
            }
        }
        foreach ($lines as &$l) {
            $l['net'] = $l['gross'] - $l['discount'];
        }
    }

    // Diskon transaksi dibagi rata-proporsional ke baris yang belum punya diskon (kecuali Magic Card)
    private static function diskonTransaksi(array &$lines, ?array $trx, int $cabang, $adaMember): void
    {
        if (! $trx || ($trx['kind'] ?? 'none') === 'none') {
            return;
        }
        $e = fn (string $pesan) => ValidationException::withMessages(['trx' => $pesan]);
        if ($adaMember) {
            throw $e('Diskon member tidak bisa digabung dengan diskon transaksi.');
        }
        if (! in_array($trx['kind'], ['preset', 'manual'], true)) {
            throw $e('Jenis diskon tidak dikenal.');
        }
        $idx = array_keys(array_filter($lines, fn ($l) => $l['kind'] === 'none' && ! in_array($l['type'], ['membership', 'voucher'], true)));
        $dasar = array_sum(array_map(fn ($i) => $lines[$i]['gross'], $idx));
        if (! $idx || $dasar <= 0) {
            throw $e('Tidak ada baris yang bisa didiskon.');
        }

        [$total, $typeId, $alasan] = self::nilaiDiskon($trx, $trx['kind'], $dasar, $cabang, $e);
        $sisa = $total;
        foreach ($idx as $n => $i) {
            $bagian = $n === array_key_last($idx) ? $sisa : (int) floor($total * $lines[$i]['gross'] / $dasar);
            $sisa -= $bagian;
            [$lines[$i]['discount'], $lines[$i]['kind'], $lines[$i]['type_id'], $lines[$i]['reason']] = [$bagian, $trx['kind'], $typeId, $alasan];
            $lines[$i]['net'] = $lines[$i]['gross'] - $bagian;
        }
    }

    // Nilai rupiah diskon preset/manual atas $dasar. Mengembalikan [rupiah, discount_type_id, alasan]
    private static function nilaiDiskon(array $d, string $kind, int $dasar, int $cabang, \Closure $e): array
    {
        if ($kind === 'preset') {
            $t = DB::selectOne('SELECT id, type, value FROM discount_types WHERE id = ? AND is_active = 1 AND (all_branches = 1 OR EXISTS (SELECT 1 FROM discount_type_branches b WHERE b.discount_type_id = discount_types.id AND b.branch_id = ?))', [$d['type_id'] ?? 0, $cabang]);
            if (! $t) {
                throw $e('Tipe diskon tidak berlaku di cabang ini.');
            }

            return [$t->type === 'percent' ? (int) round($dasar * $t->value / 100) : min((int) $t->value, $dasar), (int) $t->id, null];
        }

        $alasan = trim((string) ($d['reason'] ?? ''));
        $nilai = (int) ($d['value'] ?? 0);
        if ($alasan === '') {
            throw $e('Diskon manual wajib diisi alasannya.');
        }
        $persen = ($d['mode'] ?? 'nominal') === 'percent';
        if ($nilai < 1 || ($persen && $nilai > 100)) {
            throw $e($persen ? 'Persen diskon 1 sampai 100.' : 'Nominal diskon harus lebih dari 0.');
        }

        return [$persen ? (int) round($dasar * $nilai / 100) : min($nilai, $dasar), null, $alasan];
    }

    // Layanan berhak diskon member bila dicentang Admin: seluruh varian layanan (variant_id NULL) atau varian itu saja
    private static function berhakDiskonMember(array $l): bool
    {
        return (bool) DB::selectOne('SELECT 1 AS x FROM member_benefit_services WHERE service_id = ? AND (variant_id IS NULL OR variant_id = ?) LIMIT 1', [$l['service_id'], $l['item_id']]);
    }

    // ---------------------------------------------------------------- total dan pembayaran

    // Tip per terapis: terapis aktif cabang ini, satu baris per terapis, nominal > 0
    private static function tip(array $tips, int $cabang): array
    {
        $out = [];
        foreach (array_values($tips) as $j => $t) {
            $id = (int) ($t['therapist_id'] ?? 0);
            $amount = (int) ($t['amount'] ?? 0);
            $nama = DB::selectOne("SELECT name FROM therapists WHERE id = ? AND branch_id = ? AND is_active = 1 AND category = 'terapis'", [$id, $cabang])?->name;
            if (! $nama) {
                throw ValidationException::withMessages(["tips.$j.therapist_id" => 'Pilih terapis penerima tip dari cabang ini.']);
            }
            if ($amount < 1) {
                throw ValidationException::withMessages(["tips.$j.amount" => "Isi nominal tip untuk $nama."]);
            }
            if (isset($out[$id])) {
                throw ValidationException::withMessages(["tips.$j.therapist_id" => "$nama sudah ada di daftar tip."]);
            }
            $out[$id] = ['therapist_id' => $id, 'name' => $nama, 'amount' => $amount];
        }

        return array_values($out);
    }

    // Service charge dan pajak per cabang. exclusive: ditambahkan di atas; inclusive: dipecah dari harga tanpa mengubah total.
    // Pajak dihitung dari (dasar + service). Hasil [service, pajak, grand total].
    public static function total(int $base, object $b): array
    {
        $s = $b->service_enabled ? (float) $b->service_percent / 100 : 0.0;
        $t = $b->tax_enabled ? (float) $b->tax_percent / 100 : 0.0;

        if ($b->price_mode === 'inclusive') {
            $dpp = (int) round($base / ((1 + $s) * (1 + $t)));
            $svc = (int) round($dpp * $s);
            if ($t > 0) {
                return [$svc, $base - $dpp - $svc, $base];
            }

            return [$base - $dpp, 0, $base];
        }
        $svc = (int) round($base * $s);

        return [$svc, (int) round(($base + $svc) * $t), $base + $svc + (int) round(($base + $svc) * $t)];
    }

    // $ctx: batas = sisa tagihan yang boleh dibayar voucher (tanpa penjualan voucher), barang = nilai baris selain penjualan voucher.
    // $vouchers (keluar): info tiap kode voucher yang dimasukkan, termasuk alasan bila ditolak. Beberapa voucher boleh dalam satu
    // transaksi: dihitung berurutan, tiap voucher hanya memotong sisa tagihan dan sisa layanan setelah voucher sebelumnya.
    private static function pembayaran(array $bayar, int $cabang, bool $member, ?object $cust, array $poin, array &$masalah, array $lines, array $ctx, array &$vouchers): array
    {
        $out = [];
        [$sisa, $batas] = [$lines, $ctx['batas']];
        foreach (array_values($bayar) as $j => $p) {
            $e = fn (string $pesan) => ValidationException::withMessages(["payments.$j.amount" => $pesan]);
            $m = DB::selectOne('SELECT id, name, type FROM payment_methods WHERE id = ? AND is_active = 1 AND (NOT EXISTS (SELECT 1 FROM payment_method_branches x WHERE x.payment_method_id = payment_methods.id) OR EXISTS (SELECT 1 FROM payment_method_branches x WHERE x.payment_method_id = payment_methods.id AND x.branch_id = ?))', [$p['method_id'] ?? 0, $cabang]);
            if (! $m) {
                throw ValidationException::withMessages(["payments.$j.method_id" => 'Metode bayar tidak tersedia di cabang ini.']);
            }
            $row = ['method_id' => (int) $m->id, 'type' => $m->type, 'name' => $m->name, 'amount' => 0, 'points_used' => 0, 'tendered' => null, 'reference' => trim((string) ($p['reference'] ?? '')) ?: null, 'voucher_code_id' => null, 'services' => null, 'gift' => false];

            if ($m->type === 'voucher') {
                $kode = Voucher::normal($p['code'] ?? '');
                if ($kode === '') {
                    $masalah[] = 'Isi kode voucher atau hapus baris voucher.';
                    continue;
                }
                $v = in_array($kode, array_column($vouchers, 'code'), true)
                    ? ['id' => null, 'code' => $kode, 'name' => null, 'type' => null, 'value' => null, 'expires_on' => null, 'amount' => 0, 'hangus' => 0, 'balance' => null, 'uses_left' => null, 'max_uses' => null, 'error' => 'Kode ini sudah dimasukkan di transaksi ini. Satu transaksi hanya bisa 1 pemakaian, buat transaksi baru untuk jatah berikutnya.', 'pakai' => [], 'units' => [], 'services' => null, 'paket' => null]
                    : Voucher::cek($kode, $cabang, $sisa, $batas, $ctx['barang'], ((int) ($p['amount'] ?? 0)) ?: null, $ctx['kartu']);
                $vouchers[] = $v;
                if (! $v['error']) {
                    $out[] = [...$row, 'amount' => $v['amount'], 'voucher_code_id' => $v['id'], 'services' => $v['services'], 'reference' => $kode, 'gift' => $v['type'] === 'gift'];
                    $batas -= $v['amount'];
                    foreach ($v['pakai'] as $k => $rp) {
                        $sisa[$k]['net'] -= $rp;
                    }
                    foreach ($v['units'] as $k) {
                        if (--$sisa[$k]['qty'] < 1) {
                            unset($sisa[$k]);   // semua unit baris ini sudah digratiskan
                        }
                    }
                }
                continue;
            }
            if ($m->type === 'point') {
                $pts = (int) ($p['points'] ?? 0);
                if (! $member || ! $poin['enabled']) {
                    throw $e('Poin hanya untuk member.');
                }
                if ($pts < $poin['redeem_step'] || $pts % $poin['redeem_step'] !== 0) {
                    throw $e("Poin ditukar dalam kelipatan {$poin['redeem_step']}.");
                }
                $row['points_used'] = $pts;
                $row['amount'] = intdiv($pts, $poin['redeem_step']) * (int) $poin['redeem_value'];
                if ($pts > Poin::saldo($cust->id)) {
                    $masalah[] = 'Saldo poin tidak cukup, saldo '.Poin::saldo($cust->id).'.';
                }
            } else {
                $row['amount'] = (int) ($p['amount'] ?? 0);
                if ($row['amount'] < 1) {
                    throw $e('Jumlah pembayaran harus lebih dari 0.');
                }
                if ($m->type === 'cash') {
                    $row['tendered'] = (int) ($p['tendered'] ?? $row['amount']);
                    if ($row['tendered'] < $row['amount']) {
                        $masalah[] = 'Uang tunai yang diterima kurang dari jumlah tunai.';
                    }
                }
            }
            $out[] = $row;
        }

        return $out;
    }

    // ---------------------------------------------------------------- stok

    // Produk jual: potong qty. Layanan: resep cabang x qty, ditambah takaran pilihan produk x qty. Stok boleh minus, tidak pernah memblokir.
    private static function potongStok(array $l, int $cabang, int $user, int $sale, string $invoice): void
    {
        if ($l['type'] === 'product') {
            Stok::ubah($l['item_id'], $cabang, 'sale', -$l['qty'], $user, $invoice, null, $sale);

            return;
        }
        if ($l['type'] !== 'service') {
            return;
        }
        // bahan tetap selalu terpotong; bahan pilihan per kelompok: kalau kelompoknya 2+ produk hanya yang dipilih CS, kalau cuma 1 dianggap tetap
        $pilih = array_map('intval', array_column($l['options'] ?? [], 'product_id'));
        $resep = DB::select('SELECT product_id, qty, is_choice, choice_group FROM service_materials WHERE service_id = ?', [$l['service_id']]);
        $isiKelompok = array_count_values(array_map(fn ($m) => (int) $m->choice_group, array_filter($resep, fn ($m) => $m->is_choice)));
        foreach ($resep as $m) {
            if ($m->is_choice && ($isiKelompok[(int) $m->choice_group] ?? 0) > 1 && ! in_array((int) $m->product_id, $pilih, true)) {
                continue;
            }
            Stok::ubah($m->product_id, $cabang, 'usage', -$m->qty * $l['qty'], $user, "$invoice: {$l['name']}", null, $sale);
        }
    }
}
