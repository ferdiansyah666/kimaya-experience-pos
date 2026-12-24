<?php

namespace App\Support;

use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

// Semua aturan Toko Online (PRD M15) di satu tempat: pesan (checkout), lunas, kedaluwarsa, aktivasi Magic Card.
// Setiap perubahan status memakai UPDATE bersyarat + baris dikunci (FOR UPDATE), jadi webhook ganda, "Lunas manual" bersamaan,
// atau tombol ditekan dua kali tidak pernah membuat dua faktur, dua kode voucher, atau stok yang dikembalikan dua kali.
class Toko
{
    // Data dasar Toko Online (aturan 1, 3, 4, 18). Idempoten: aman dipanggil berulang dan bersamaan (kunci unik + insertOrIgnore).
    // Dipanggil `php artisan toko:siapkan` saat deploy, dan otomatis oleh cabang()/sistem()/metode() bila belum ada.
    public static function siapkan(): void
    {
        if (! config('app.toko_aktif')) {
            return;   // Toko Online dimatikan: jangan membuat cabang Online
        }
        $now = now()->toDateTimeString();
        DB::table('branches')->insertOrIgnore(['code' => 'ONL', 'name' => 'Kimaya Experience Online', 'kind' => 'online', 'tax_enabled' => 0, 'service_enabled' => 0, 'price_mode' => 'inclusive', 'is_active' => 1, 'created_at' => $now, 'updated_at' => $now]);
        $cab = (int) DB::table('branches')->where('kind', 'online')->value('id');
        // pencatat faktur online: nonaktif jadi tidak bisa login; hanya mengisi kolom NOT NULL cashier_id dan issued_by
        DB::table('users')->insertOrIgnore(['name' => 'Sistem Online', 'email' => 'sistem-online@kimaya.local', 'password' => bcrypt(Str::random(40)), 'role' => 'cs', 'branch_id' => $cab, 'is_active' => 0, 'created_at' => $now, 'updated_at' => $now]);
        DB::table('payment_methods')->insertOrIgnore(['name' => 'Transfer (Moota)', 'type' => 'transfer', 'is_active' => 1, 'created_at' => $now, 'updated_at' => $now]);
        // metode ini hanya berlaku di cabang Online
        DB::table('payment_method_branches')->insertOrIgnore(['payment_method_id' => DB::table('payment_methods')->where('name', 'Transfer (Moota)')->value('id'), 'branch_id' => $cab]);
    }

    public static function cabang(): object
    {
        $q = "SELECT * FROM branches WHERE kind = 'online' LIMIT 1";
        if (! $c = DB::selectOne($q)) {
            self::siapkan();
            $c = DB::selectOne($q);
        }

        return $c;
    }

    // User sistem pencatat faktur online (tidak bisa login)
    public static function sistem(): int
    {
        self::cabang();

        return (int) DB::table('users')->where('email', 'sistem-online@kimaya.local')->value('id');
    }

    public static function metode(): int
    {
        self::cabang();

        return (int) DB::table('payment_methods')->where('name', 'Transfer (Moota)')->value('id');
    }

    // Batas bayar (jam), rekening per cabang, dan nomor WA; bisa diubah di Pengaturan Member App
    public static function atur(): array
    {
        return Setting::get('toko');
    }

    public const REKENING = ['bank' => '', 'account_no' => '', 'account_name' => ''];

    // Rekening tujuan transfer cabang ini; null = belum diisi Admin, jadi cabangnya belum bisa menerima pesanan online
    public static function rekening(int $cabang): ?array
    {
        return self::atur()['rekening'][$cabang] ?? null;
    }

    // Tanggal expired yang dilihat pembeli untuk satu template: "s/d 31 Des 2026" atau "90 hari sejak dibayar"; null = sudah tidak bisa dijual
    public static function masa(object $t): ?array
    {
        $sampai = Voucher::berlakuSampai($t, Voucher::hariIni());
        if ($sampai < Voucher::hariIni()) {
            return null;
        }

        return ['label' => $t->validity_mode === 'date' ? 'Berlaku sampai '.Voucher::tgl($t->valid_until)
            : "Berlaku {$t->validity_days} hari sejak dibayar".(($t->valid_max ?? null) ? ', paling lambat '.Voucher::tgl($t->valid_max) : ''), 'date' => $sampai];
    }

    // ---------------------------------------------------------------- pesan (checkout)

    // Nomor WhatsApp CS yang bisa dihubungi pembeli: [{nama, wa}] per cabang (branches.phone). Belum ada satu pun: nomor pusat di Pengaturan Member App.
    public static function cs(): array
    {
        $cs = [];
        foreach (DB::select("SELECT name, phone FROM branches WHERE kind = 'outlet' AND is_active = 1 ORDER BY name") as $b) {
            if ($wa = Phone::normalize($b->phone)) {
                $cs[] = ['nama' => $b->name, 'wa' => $wa];
            }
        }
        $pusat = $cs ? null : Phone::normalize(self::atur()['wa_cs']);

        return $pusat ? [['nama' => 'Kimaya Experience', 'wa' => $pusat]] : $cs;
    }

    // $in: name, phone, birth_date?, coupon?, branch_id (cabang pilihan pembeli; wajib untuk voucher), items[{template_id, qty} untuk voucher | {variant_id, qty} untuk Magic Card].
    // Mengembalikan baris shop_orders.
    // Satu transaksi DB: stok, kuota kupon, kode unik, dan pesanan jadi satu kesatuan.
    public static function pesan(array $in): object
    {
        $nama = trim((string) ($in['name'] ?? ''));
        $hp = Phone::normalize($in['phone'] ?? '');
        if ($nama === '' || mb_strlen($nama) > 100) {
            throw ValidationException::withMessages(['name' => 'Isi nama Anda.']);
        }
        if (! $hp) {
            throw ValidationException::withMessages(['phone' => 'Nomor HP tidak valid.']);
        }
        $items = [];
        foreach ($in['items'] ?? [] as $it) {
            $id = ! empty($it['template_id']) ? 't'.(int) $it['template_id'] : 'v'.(int) ($it['variant_id'] ?? 0);
            $items[$id] = ($items[$id] ?? 0) + (int) ($it['qty'] ?? 0);   // varian yang sama digabung
        }
        if (! $items || array_filter($items, fn ($q) => $q < 1 || $q > 20)) {
            throw ValidationException::withMessages(['items' => 'Keranjang kosong, atau jumlah tidak valid (1 sampai 20).']);
        }
        ksort($items);   // urutan kunci tetap: dua pembeli bersamaan tidak saling deadlock

        return DB::transaction(function () use ($in, $nama, $hp, $items) {   // $cabang diisi di dalam transaksi dari produk yang dipesan
            $baris = [];
            $adaMember = false;
            $cabang = (int) ($in['branch_id'] ?? 0) ?: null;
            foreach ($items as $kunci => $qty) {
                $vid = (int) substr($kunci, 1);
                if ($kunci[0] === 't') {
                    $baris[] = self::barisVoucher($vid, $qty, (int) $cabang);

                    continue;
                }
                $v = DB::selectOne('SELECT v.*, p.name AS pname, p.branch_id AS cab FROM shop_variants v JOIN shop_products p ON p.id = v.product_id
                    WHERE v.id = ? AND v.kind = \'membership\' AND v.is_active = 1 AND p.is_active = 1 FOR UPDATE', [$vid]);
                if (! $v) {
                    throw ValidationException::withMessages(['items' => 'Ada produk yang sudah tidak dijual. Muat ulang keranjang.']);
                }
                // satu pesanan = satu cabang: pendapatan, stok, dan settlement-nya ikut cabang produk
                $cabang ??= (int) $v->cab;
                if ((int) $v->cab !== $cabang) {
                    throw ValidationException::withMessages(['items' => 'Satu pesanan hanya untuk satu cabang. Pisahkan pesanan per cabang.']);
                }
                $nm = $v->pname;
                if ($adaMember || $qty !== 1) {
                    throw ValidationException::withMessages(['items' => 'Magic Card hanya boleh satu per pesanan.']);
                }
                $adaMember = true;
                if ($v->stock !== null && ! DB::update('UPDATE shop_variants SET stock = stock - ? WHERE id = ? AND stock >= ?', [$qty, $vid, $qty])) {
                    throw ValidationException::withMessages(['items' => "Stok $nm tidak cukup."]);
                }
                $baris[] = ['variant_id' => $vid, 'kind' => 'membership', 'tpl' => null, 'name' => $nm, 'duration' => null, 'price' => (int) $v->price, 'qty' => $qty, 'discount' => 0, 'terms' => null];
            }

            if (! DB::selectOne("SELECT 1 AS x FROM branches WHERE id = ? AND kind = 'outlet' AND is_active = 1", [$cabang])) {
                throw ValidationException::withMessages(['items' => 'Cabang produk ini sedang tidak melayani pesanan online.']);
            }
            if (! self::rekening($cabang)) {
                throw ValidationException::withMessages(['branch_id' => 'Cabang ini belum bisa menerima pesanan online. Pilih cabang lain.']);
            }

            $birth = null;
            if ($adaMember) {
                $birth = $in['birth_date'] ?? null;
                if (! $birth || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $birth) || $birth >= Voucher::hariIni()) {
                    throw ValidationException::withMessages(['birth_date' => 'Magic Card butuh tanggal lahir yang valid.']);
                }
                if (DB::selectOne('SELECT 1 AS x FROM customers WHERE phone = ? AND member_id IS NOT NULL', [$hp])) {
                    throw ValidationException::withMessages(['items' => 'Nomor HP ini sudah terdaftar sebagai member.']);
                }
            }

            $subtotal = array_sum(array_map(fn ($b) => $b['price'] * $b['qty'], $baris));
            [$couponId, $affiliateId, $diskon] = self::kode($in, $subtotal, $baris);
            $dasar = $subtotal - $diskon;
            if ($dasar < 1) {
                throw ValidationException::withMessages(['coupon' => 'Total setelah diskon harus lebih dari 0.']);
            }

            $jam = (int) self::atur()['expire_hours'];
            $now = now()->toDateTimeString();
            $orderNo = Nomor::buat('KO-'.now(Jadwal::TZ)->format('ymd'));
            $token = Str::random(40);
            $id = self::sisipPesanan($orderNo, $token, $cabang, $nama, $hp, $birth, $couponId, $affiliateId, $subtotal, $diskon, $dasar, now()->addHours($jam)->toDateTimeString(), $now);

            foreach ($baris as $b) {
                DB::insert('INSERT INTO shop_order_items (order_id, variant_id, kind, voucher_template_id, item_name, duration_min, price, qty, discount, terms) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                    [$id, $b['variant_id'], $b['kind'], $b['tpl'], $b['name'], $b['duration'], $b['price'], $b['qty'], $b['discount'], $b['terms'] ? json_encode($b['terms']) : null]);
            }
            DB::delete('DELETE FROM shop_carts WHERE phone = ?', [$hp]);   // checkout selesai: keranjang tertinggal hilang

            return DB::selectOne('SELECT * FROM shop_orders WHERE id = ?', [$id]);
        }, 3);   // 3 kali coba: pesanan dan pembayaran voucher berkuota yang bersamaan bisa saling kunci
    }

    // Satu baris pesanan voucher langsung dari templatenya: harga, periode jual, dan kuota sama dengan kasir. Template dikunci sampai transaksi selesai.
    private static function barisVoucher(int $id, int $qty, int $cabang): array
    {
        $h = Voucher::hariIni();
        $t = DB::selectOne('SELECT * FROM voucher_templates WHERE id = ? AND '.Voucher::SYARAT_ONLINE.' FOR UPDATE', [$id, $h, $h, $h, $cabang]);
        if (! $t) {
            $nama = DB::table('voucher_templates')->where('id', $id)->value('name');
            throw ValidationException::withMessages(['items' => $nama ? "$nama sudah tidak dijual di cabang ini. Hapus dari keranjang untuk melanjutkan." : 'Ada voucher yang sudah tidak dijual. Muat ulang keranjang.']);
        }
        $sisa = Voucher::sisaKuota($t);
        if ($sisa !== null && $qty > $sisa) {
            throw ValidationException::withMessages(['items' => $sisa ? "{$t->name} tinggal $sisa. Kurangi jumlahnya untuk melanjutkan." : "{$t->name} sudah habis."]);
        }

        // salinan syarat dan masa berlaku saat dipesan: yang dilihat pembeli = yang diterima (aturan 10)
        return ['variant_id' => null, 'kind' => 'voucher', 'tpl' => (int) $t->id, 'name' => $t->name, 'duration' => null, 'price' => (int) $t->sell_price, 'qty' => $qty, 'discount' => 0,
            'terms' => [...Voucher::syarat($t), 'validity_mode' => $t->validity_mode, 'validity_days' => $t->validity_days, 'valid_until' => $t->valid_until, 'valid_max' => $t->valid_max, 'name' => $t->name]];
    }

    // Satu pesanan satu kode. Kolom coupon yang diketik pembeli bisa berisi kupon ATAU kode Circle (kupon dicek lebih dulu).
    // Kolom kosong: bila browser membawa kode Circle dari link ?ref= ($in['ref']), kode itu dipakai diam-diam; kalau ternyata tidak bisa dipakai
    // (anggota ditangguhkan, milik sendiri, tidak ada voucher yang ikut) pesanan jalan dengan harga normal, tanpa galat, karena pembeli tidak mengetik apa pun.
    // $in['member_customer_id'] = customer member yang sedang masuk (dari sesi, bukan dari formulir). Mengembalikan [coupon_id|null, affiliate_id|null, total diskon].
    private static function kode(array $in, int $subtotal, array &$baris): array
    {
        $ketik = trim((string) ($in['coupon'] ?? ''));
        if ($ketik !== '' && DB::selectOne('SELECT 1 AS x FROM shop_coupons WHERE code = ?', [strtoupper($ketik)])) {
            [$c, $d] = self::kupon($ketik, $subtotal, $baris);

            return [$c, null, $d];
        }
        $kode = $ketik !== '' ? $ketik : trim((string) ($in['ref'] ?? ''));
        if ($kode === '') {
            return [null, null, 0];
        }
        [$a, $alasan] = Circle::untukPembeli($kode, $in['member_customer_id'] ?? null);
        $diskon = $a && ! $alasan ? Circle::terapkan($baris) : null;
        if ($diskon !== null) {
            return [null, (int) $a->id, $diskon];
        }
        if ($ketik === '') {
            return [null, null, 0];   // kode dari link tidak terpakai: harga normal
        }
        throw ValidationException::withMessages(['coupon' => match (true) {
            ! $a => 'Kode kupon tidak berlaku.',
            $alasan === 'sendiri' => 'Kode KOL milikmu sendiri tidak bisa dipakai di pesananmu.',
            default => 'Kode KOL ini tidak berlaku untuk voucher di keranjang.',
        }]);
    }

    // Kupon: dikunci, divalidasi, kuota dinaikkan lewat UPDATE bersyarat. Diskon dibagi proporsional ke baris voucher (bukan Magic Card);
    // sisa pembulatan jatuh ke baris terakhir. Mengembalikan [coupon_id|null, total diskon].
    private static function kupon(string $kode, int $subtotal, array &$baris): array
    {
        if ($kode === '') {
            return [null, 0];
        }
        $e = fn (string $m) => ValidationException::withMessages(['coupon' => $m]);
        $c = DB::selectOne('SELECT * FROM shop_coupons WHERE code = ? FOR UPDATE', [strtoupper($kode)]);
        if (! $c || ! $c->is_active || ($c->valid_until && $c->valid_until < Voucher::hariIni())) {
            throw $e('Kode kupon tidak berlaku.');
        }
        if ($c->min_order && $subtotal < $c->min_order) {
            throw $e('Minimal belanja Rp '.number_format($c->min_order, 0, ',', '.').' untuk kupon ini.');
        }
        if (! DB::update('UPDATE shop_coupons SET used_count = used_count + 1 WHERE id = ? AND (max_uses IS NULL OR used_count < max_uses)', [$c->id])) {
            throw $e('Kuota kupon ini sudah habis.');
        }
        $idx = array_keys(array_filter($baris, fn ($b) => $b['kind'] === 'voucher'));
        $dasar = array_sum(array_map(fn ($i) => $baris[$i]['price'] * $baris[$i]['qty'], $idx));
        if (! $dasar) {
            throw $e('Kupon ini tidak berlaku untuk Magic Card.');
        }
        $total = $c->type === 'percent' ? (int) round($dasar * $c->value / 100) : (int) min($c->value, $dasar);
        if ($c->type === 'percent' && $c->max_discount) {
            $total = min($total, (int) $c->max_discount);
        }
        $sisa = $total;
        foreach ($idx as $n => $i) {
            $gross = $baris[$i]['price'] * $baris[$i]['qty'];
            $bagian = $n === array_key_last($idx) ? $sisa : (int) floor($total * $gross / $dasar);
            $sisa -= $bagian;
            $baris[$i]['discount'] = $bagian;
        }

        return [(int) $c->id, $total];
    }

    // Cari kode unik 1-999 yang membuat total bayar belum dipakai pesanan terbuka lain. Indeks unik open_payable adalah pengaman terakhir.
    private static function sisipPesanan(string $no, string $token, int $cabang, string $nama, string $hp, ?string $birth, ?int $coupon, ?int $affiliate, int $subtotal, int $diskon, int $dasar, string $expires, string $now): int
    {
        for ($coba = 0; $coba < 8; $coba++) {
            $dipakai = array_map('intval', array_column(DB::select('SELECT open_payable FROM shop_orders WHERE open_payable BETWEEN ? AND ?', [$dasar + 1, $dasar + 999]), 'open_payable'));
            $bebas = array_values(array_diff(range(1, 999), array_map(fn ($p) => $p - $dasar, $dipakai)));
            if (! $bebas) {
                throw ValidationException::withMessages(['items' => 'Sedang ramai, coba lagi sebentar.']);
            }
            $kode = $bebas[array_rand($bebas)];
            try {
                DB::insert('INSERT INTO shop_orders (order_no, token, branch_id, buyer_name, buyer_phone, buyer_birth_date, coupon_id, affiliate_id, subtotal, discount_total, unique_code, payable_total, status, expires_at, created_at, updated_at)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, \'unpaid\', ?, ?, ?)', [$no, $token, $cabang, $nama, $hp, $birth, $coupon, $affiliate, $subtotal, $diskon, $kode, $dasar + $kode, $expires, $now, $now]);

                return (int) DB::getPdo()->lastInsertId();
            } catch (QueryException $e) {
                if (! str_contains($e->getMessage(), 'open_payable')) {
                    throw $e;   // hanya bentrok kode unik yang dicoba ulang
                }
            }
        }
        throw ValidationException::withMessages(['items' => 'Sedang ramai, coba lagi sebentar.']);
    }

    // ---------------------------------------------------------------- lunas

    // $o: via (moota|manual), mutation_id?, user_id? (wajib untuk manual), note?, paid_at? (UTC; default sekarang).
    // Mengembalikan id faktur. Memanggil ulang untuk pesanan yang sudah lunas mengembalikan faktur yang sama (idempoten).
    public static function lunas(int $orderId, array $o): int
    {
        return DB::transaction(function () use ($orderId, $o) {
            $p = DB::selectOne('SELECT * FROM shop_orders WHERE id = ? FOR UPDATE', [$orderId]);
            if (! $p) {
                throw ValidationException::withMessages(['order' => 'Pesanan tidak ditemukan.']);
            }
            if ($p->sale_id) {
                return (int) $p->sale_id;
            }
            if (! in_array($p->status, ['unpaid', 'review', 'expired'], true)) {
                throw ValidationException::withMessages(['order' => 'Pesanan ini tidak bisa dilunasi (status '.$p->status.').']);
            }
            if (($o['via'] ?? '') === 'manual' && (empty($o['user_id']) || mb_strlen(trim((string) ($o['note'] ?? ''))) < 3)) {
                throw ValidationException::withMessages(['note' => 'Lunas manual wajib berisi referensi mutasi bank sebagai catatan.']);
            }
            $items = DB::select('SELECT * FROM shop_order_items WHERE order_id = ? ORDER BY id', [$orderId]);

            // stok sudah dilepas (pesanan expired/review): ambil lagi; habis = tolak, uang dikembalikan lewat refund
            if (! $p->stock_held) {
                foreach ($items as $i) {
                    if (! $i->variant_id) {
                        $sisa = Voucher::sisaKuota(DB::selectOne('SELECT id, quota FROM voucher_templates WHERE id = ? FOR UPDATE', [$i->voucher_template_id]));
                        if ($sisa !== null && $i->qty > $sisa) {
                            throw ValidationException::withMessages(['order' => "Kuota {$i->item_name} sudah habis. Kembalikan uang pembeli (refund)."]);
                        }

                        continue;
                    }
                    $s = DB::selectOne('SELECT stock FROM shop_variants WHERE id = ? FOR UPDATE', [$i->variant_id]);
                    if ($s->stock !== null && ! DB::update('UPDATE shop_variants SET stock = stock - ? WHERE id = ? AND stock >= ?', [$i->qty, $i->variant_id, $i->qty])) {
                        throw ValidationException::withMessages(['order' => "Stok {$i->item_name} sudah habis. Kembalikan uang pembeli (refund)."]);
                    }
                }
            }

            $paidAt = $o['paid_at'] ?? now()->toDateTimeString();
            $via = $o['via'] ?? 'moota';
            // Pembayaran jatuh ke tanggal yang sudah di-settle? Pakai waktu pelunasan supaya tidak ada pembayaran di tanggal terkunci (aturan 15)
            $cab = DB::selectOne('SELECT * FROM branches WHERE id = ?', [$p->branch_id]);   // faktur online jatuh ke cabang pemilik pesanan
            $tglWib = Jadwal::wib($paidAt)->toDateString();
            $soldAt = DB::selectOne('SELECT 1 AS x FROM settlements WHERE branch_id = ? AND business_date = ?', [$cab->id, $tglWib]) ? now()->toDateTimeString() : $paidAt;

            if (! DB::update("UPDATE shop_orders SET status = 'paid', paid_at = ?, paid_via = ?, paid_by = ?, paid_note = ?, stock_held = 1, updated_at = NOW() WHERE id = ? AND status IN ('unpaid', 'review', 'expired') AND sale_id IS NULL",
                [$paidAt, $via, $o['user_id'] ?? null, $o['note'] ?? null, $orderId])) {
                throw ValidationException::withMessages(['order' => 'Pesanan sudah diproses.']);
            }

            $sis = self::sistem();
            $invoice = Nomor::buat('KE-'.$cab->code.'-'.Jadwal::wib($soldAt)->format('ymd'));
            DB::insert("INSERT INTO sales (invoice_no, branch_id, channel, customer_id, cashier_id, subtotal, discount_total, service_percent, service_total, tax_percent, tax_total, unique_code, price_mode, grand_total, status, refund_status, note, sold_at, created_at, updated_at)
                VALUES (?, ?, 'online', NULL, ?, ?, ?, 0, 0, 0, 0, ?, 'inclusive', ?, 'completed', 'none', ?, ?, NOW(), NOW())",
                [$invoice, $cab->id, $sis, $p->subtotal, $p->discount_total, $p->unique_code, $p->payable_total, "Pesanan online {$p->order_no}", $soldAt]);
            $sale = (int) DB::getPdo()->lastInsertId();

            $dibayar = Jadwal::wib($paidAt)->toDateString();
            foreach ($items as $i) {
                // item_id = template voucher; NULL untuk Magic Card. Komisi 0: pesanan online tidak punya penjual (aturan 17).
                DB::insert('INSERT INTO sale_items (sale_id, item_type, item_id, item_name, qty, price, discount, discount_kind, net_amount, commission_amount) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 0)',
                    [$sale, $i->kind, $i->voucher_template_id, $i->item_name, $i->qty, $i->price, $i->discount, $i->discount > 0 ? 'coupon' : 'none', $i->price * $i->qty - $i->discount]);
                $saleItem = (int) DB::getPdo()->lastInsertId();   // dibaca sebelum insert lain; dipakai mencatat komisi Circle
                if ($i->kind === 'voucher') {
                    $t = json_decode($i->terms, true);
                    $berlaku = Voucher::berlakuSampai((object) $t, $dibayar);
                    if ($berlaku < Voucher::hariIni()) {
                        throw ValidationException::withMessages(['order' => "Masa berlaku {$i->item_name} sudah lewat. Kembalikan uang pembeli (refund)."]);
                    }
                    Voucher::terbitOnline($i, $t, $berlaku, ['user_id' => $sis, 'sale_id' => $sale, 'name' => $p->buyer_name, 'phone' => $p->buyer_phone]);
                    Circle::catatKomisi($p, $i, $saleItem, $paidAt);   // pesanan dengan kode Circle: komisi masuk buku besar anggota; tanpa kode = tidak melakukan apa-apa
                }
            }
            DB::insert('INSERT INTO sale_payments (sale_id, payment_method_id, amount, reference) VALUES (?, ?, ?, ?)', [$sale, self::metode(), $p->payable_total, $o['reference'] ?? ($via === 'manual' ? 'Lunas manual: '.trim((string) $o['note']) : null)]);
            $pay = (int) DB::getPdo()->lastInsertId();

            $member = (bool) array_filter($items, fn ($i) => $i->kind === 'membership');
            DB::update('UPDATE shop_orders SET sale_id = ?, status = ?, updated_at = NOW() WHERE id = ?', [$sale, $member ? 'paid' : 'completed', $orderId]);   // Magic Card menunggu aktivasi staf
            if ($mid = $o['mutation_id'] ?? null) {
                // mutasi harus masih bebas (atau sudah ditandai review untuk pesanan ini), supaya satu mutasi tidak melunasi dua pesanan
                if (! DB::update("UPDATE moota_mutations SET status = 'matched', order_id = ?, sale_payment_id = ?, updated_at = NOW() WHERE id = ? AND (status = 'unmatched' OR (status = 'review' AND order_id = ?))", [$orderId, $pay, $mid, $orderId])) {
                    throw ValidationException::withMessages(['mutation_id' => 'Mutasi ini sudah terpakai atau tidak ditemukan.']);
                }
            }
            if ($via === 'manual') {
                $mAmt = ($o['mutation_id'] ?? null) ? (int) DB::table('moota_mutations')->where('id', $o['mutation_id'])->value('amount') : null;
                Audit::catat($o['user_id'], 'toko.lunas_manual', 'shop_orders', $orderId, null, ['order' => $p->order_no, 'invoice' => $invoice, 'total' => (int) $p->payable_total, 'catatan' => $o['note'],
                    'mutasi' => $mAmt, 'selisih' => $mAmt === null ? null : $mAmt - (int) $p->payable_total]);
            }

            return $sale;
        }, 3);   // dicoba ulang bila saling kunci dengan penjualan voucher berkuota yang bersamaan
    }

    // ---------------------------------------------------------------- lepas stok / kedaluwarsa / batal

    // Mengembalikan stok dan kuota kupon pesanan, TEPAT SEKALI (dijaga stock_held). Dipanggil dalam transaksi pemanggil, baris pesanan sudah dikunci.
    public static function lepas(object $p): void
    {
        if (! DB::update('UPDATE shop_orders SET stock_held = 0 WHERE id = ? AND stock_held = 1', [$p->id])) {
            return;
        }
        foreach (DB::select('SELECT variant_id, qty FROM shop_order_items WHERE order_id = ? ORDER BY variant_id', [$p->id]) as $i) {
            DB::update('UPDATE shop_variants SET stock = stock + ? WHERE id = ? AND stock IS NOT NULL', [$i->qty, $i->variant_id]);
        }
        if ($p->coupon_id) {
            DB::update('UPDATE shop_coupons SET used_count = used_count - 1 WHERE id = ? AND used_count > 0', [$p->coupon_id]);
        }
    }

    // Pesanan belum dibayar yang lewat batas bayar jadi expired. Dijalankan tiap menit oleh scheduler. Mengembalikan jumlahnya.
    public static function kedaluwarsa(): int
    {
        $n = 0;
        foreach (DB::select("SELECT id FROM shop_orders WHERE status = 'unpaid' AND expires_at < ? ORDER BY id LIMIT 200", [now()->toDateTimeString()]) as $r) {
            DB::transaction(function () use ($r, &$n) {
                $p = DB::selectOne('SELECT * FROM shop_orders WHERE id = ? FOR UPDATE', [$r->id]);
                if ($p->status === 'unpaid' && DB::update("UPDATE shop_orders SET status = 'expired', updated_at = NOW() WHERE id = ? AND status = 'unpaid'", [$r->id])) {
                    self::lepas($p);
                    $n++;
                }
            });
        }
        // keranjang tertinggal hilang setelah 7 hari
        DB::delete('DELETE FROM shop_carts WHERE last_active_at < ?', [now()->subDays(7)->toDateTimeString()]);

        return $n;
    }

    // Staf membatalkan pesanan yang belum dibayar (pembeli minta batal). Pembeli sendiri membatalkan lewat halaman bayar: $userId kosong = pengguna Sistem Online.
    public static function batal(int $orderId, ?int $userId = null): void
    {
        $userId ??= self::sistem();
        DB::transaction(function () use ($orderId, $userId) {
            $p = DB::selectOne('SELECT * FROM shop_orders WHERE id = ? FOR UPDATE', [$orderId]);
            if (! $p || ! DB::update("UPDATE shop_orders SET status = 'cancelled', updated_at = NOW() WHERE id = ? AND status IN ('unpaid', 'review', 'expired') AND sale_id IS NULL", [$orderId])) {
                throw ValidationException::withMessages(['order' => 'Pesanan ini tidak bisa dibatalkan.']);
            }
            self::lepas($p);
            Audit::catat($userId, 'toko.batal', 'shop_orders', $orderId, ['status' => $p->status], ['status' => 'cancelled', 'order' => $p->order_no]);
        });
    }

    // ---------------------------------------------------------------- Magic Card

    // Staf mengaktifkan member dari pesanan yang sudah lunas. $o: customer_id (pakai customer lama) atau new_phone (customer baru dengan nomor lain).
    // Mengembalikan [member_id, customer_id].
    public static function aktifkan(int $orderId, int $userId, array $o): array
    {
        return DB::transaction(function () use ($orderId, $userId, $o) {
            $p = DB::selectOne('SELECT * FROM shop_orders WHERE id = ? FOR UPDATE', [$orderId]);
            $item = $p ? DB::selectOne("SELECT 1 AS x FROM shop_order_items WHERE order_id = ? AND kind = 'membership'", [$orderId]) : null;
            if (! $p || ! $item || $p->status !== 'paid' || ! $p->sale_id || $p->customer_id) {
                throw ValidationException::withMessages(['order' => 'Pesanan ini tidak menunggu aktivasi member.']);
            }

            if ($cid = (int) ($o['customer_id'] ?? 0)) {
                $c = DB::selectOne('SELECT * FROM customers WHERE id = ? FOR UPDATE', [$cid]);
                if (! $c) {
                    throw ValidationException::withMessages(['customer_id' => 'Customer tidak ditemukan.']);
                }
            } else {
                // customer baru: nomor HP unik, jadi nomor yang sudah dipakai customer lain tidak boleh diulang (aturan 6)
                $hp = Phone::normalize($o['new_phone'] ?? '');
                if (! $hp) {
                    throw ValidationException::withMessages(['new_phone' => 'Isi nomor HP yang valid.']);
                }
                if (DB::selectOne('SELECT 1 AS x FROM customers WHERE phone = ?', [$hp])) {
                    throw ValidationException::withMessages(['new_phone' => 'Nomor HP ini sudah dipakai customer lain.']);
                }
                DB::insert('INSERT INTO customers (name, phone, birth_date, created_at, updated_at) VALUES (?, ?, ?, NOW(), NOW())', [$p->buyer_name, $hp, $p->buyer_birth_date]);
                $c = DB::selectOne('SELECT * FROM customers WHERE id = ? FOR UPDATE', [DB::getPdo()->lastInsertId()]);
            }
            Cabang::daftar((int) $c->id, (int) $p->branch_id);
            if ($c->member_id) {
                throw ValidationException::withMessages(['customer_id' => "{$c->name} sudah menjadi member."]);
            }
            if (! $c->birth_date) {
                if (! $p->buyer_birth_date) {
                    throw ValidationException::withMessages(['customer_id' => 'Customer belum punya tanggal lahir.']);
                }
                DB::update('UPDATE customers SET birth_date = ? WHERE id = ?', [$p->buyer_birth_date, $c->id]);
            }

            $kode = DB::table('branches')->where('id', $p->branch_id)->value('code');   // Member ID memakai kode cabang pemilik pesanan
            do {
                $mid = Nomor::buat('MC-'.$kode, 5);
            } while (DB::selectOne('SELECT 1 AS x FROM customers WHERE member_id = ?', [$mid]));
            DB::update('UPDATE customers SET member_id = ?, member_since = NOW(), member_sale_id = ?, updated_at = NOW() WHERE id = ?', [$mid, $p->sale_id, $c->id]);
            DB::update('UPDATE sales SET customer_id = ?, updated_at = NOW() WHERE id = ?', [$c->id, $p->sale_id]);
            DB::update("UPDATE shop_orders SET customer_id = ?, status = 'completed', updated_at = NOW() WHERE id = ?", [$c->id, $orderId]);
            Audit::catat($userId, 'toko.aktifkan_member', 'customers', (int) $c->id, null, ['member_id' => $mid, 'order' => $p->order_no]);

            return [$mid, (int) $c->id];
        });
    }
}
