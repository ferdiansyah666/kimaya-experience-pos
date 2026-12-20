<?php

namespace App\Support;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

// Semua aturan voucher di satu tempat: menerbitkan kode, memeriksa kode di kasir, menghitung potongan, mengembalikan saat void.
// Kode menyimpan salinan syarat template saat terbit (voucher_codes.terms), jadi aturan yang dipakai selalu aturan saat kode dibuat.
class Voucher
{
    // Kode baru memakai format Zenwel: 8 karakter huruf besar + angka (mis. 61HGTPCI). Kode lama KEV-XXXX-XXXX tetap berlaku.
    private const HURUF = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';
    private const BULAN = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];

    // Template yang boleh dijual di kasir pada cabang ?: aktif, berharga (gift: harga = nominal yang diketik) atau E-Gift Compliment (Rp0), masa berlaku & periode jual belum lewat, berlaku di cabang itu.
    // Bind: [hariIni, hariIni, hariIni, cabang]. Kuota dicek terpisah (TERJUAL) karena butuh jumlah yang dibeli.
    public const SYARAT_JUAL = "is_active = 1 AND (is_compliment = 1 OR sell_price IS NOT NULL OR type = 'gift') AND (validity_mode = 'days' OR valid_until >= ?)
        AND (sale_start_date IS NULL OR sale_start_date <= ?) AND (sale_end_date IS NULL OR sale_end_date >= ?)
        AND (all_branches = 1 OR EXISTS (SELECT 1 FROM voucher_template_branches b WHERE b.template_id = voucher_templates.id AND b.branch_id = ?))";

    // Kode yang sudah terjual di kasir untuk template ini (pembatalan mengembalikan kuota; Toko Online punya stok sendiri)
    public const TERJUAL = "(SELECT COUNT(*) FROM voucher_codes c WHERE c.template_id = voucher_templates.id AND c.source = 'sold' AND c.shop_order_item_id IS NULL AND c.status <> 'cancelled')";

    public static function hariIni(): string
    {
        return now(Jadwal::TZ)->toDateString();
    }

    // "2026-11-24" atau datetime UTC -> "24 Nov 2026"; $utc true bila nilai berupa waktu UTC dari DB
    public static function tgl(?string $v, bool $utc = false): string
    {
        if (! $v) {
            return '-';
        }
        $c = $utc ? Carbon::parse($v, 'UTC')->setTimezone(Jadwal::TZ) : Carbon::parse($v);

        return $c->format('j').' '.self::BULAN[$c->month - 1].' '.$c->year;
    }

    // Kode dari scanner/ketikan bisa tanpa strip atau huruf kecil: huruf besar tanpa simbol; kode lama KEV-XXXX-XXXX dikembalikan ke bentuk berstripnya
    public static function normal(?string $kode): string
    {
        $k = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) $kode));

        return strlen($k) === 11 && str_starts_with($k, 'KEV') ? 'KEV-'.substr($k, 3, 4).'-'.substr($k, 7, 4) : $k;
    }

    public static function status(object $c): string
    {
        return $c->status === 'active' && $c->expires_on < self::hariIni() ? 'expired' : $c->status;
    }

    // Voucher milik customer, aturan sama dengan app member: dibeli di kasir atas namanya (customer_id) atau dikirim ke nomornya
    // (gratis / toko online). Kode batal disembunyikan. $aktifSaja = hanya yang masih bisa dipakai (untuk Kasir). Yang aktif di atas.
    public static function milik(int $customer, ?string $hp, bool $aktifSaja = false): array
    {
        $hari = self::hariIni();
        $rows = DB::select("SELECT id, code, name, terms, price, balance, uses_left, expires_on, status, source FROM voucher_codes WHERE (customer_id = ? OR recipient_phone = ?) AND status <> 'cancelled'"
            .($aktifSaja ? " AND status = 'active' AND expires_on >= ?" : '').' ORDER BY (status = \'active\' AND expires_on >= ?) DESC, expires_on, id',
            [$customer, $hp, ...($aktifSaja ? [$hari] : []), $hari]);

        return array_map(fn ($v) => [
            'id' => (int) $v->id, 'code' => $v->code, 'name' => $v->name, 'status' => self::status($v), 'source' => $v->source, 'expires' => self::tgl($v->expires_on), 'expires_on' => $v->expires_on,
            'value' => json_decode($v->terms, true)['value'] ?? null, 'type' => json_decode($v->terms, true)['type'] ?? null,
            'compliment' => ! empty(json_decode($v->terms, true)['compliment']),
            'balance' => $v->balance === null ? null : (int) $v->balance, 'uses_left' => $v->uses_left === null ? null : (int) $v->uses_left,
        ], $rows);
    }

    // Kunci baris kode yang akan dipakai (FOR UPDATE) sebelum dihitung, supaya satu kode tidak dipakai dua kasir sekaligus
    public static function kunci(array $payments): void
    {
        $kode = array_values(array_filter(array_map(fn ($p) => self::normal($p['code'] ?? ''), $payments)));
        if ($kode) {
            DB::select('SELECT id FROM voucher_codes WHERE code IN ('.implode(',', array_fill(0, count($kode), '?')).') FOR UPDATE', $kode);
        }
    }

    // ---------------------------------------------------------------- template dan penerbitan

    // Salinan syarat template: type, value, max_discount, min_transaction, branch_ids (null = semua), services (null = semua),
    // products (null = tidak dibatasi produk; berisi id produk = voucher hanya untuk layanan/produk yang dipilih)
    public static function syarat(object $t): array
    {
        $svc = null;
        if ($rows = DB::select('SELECT service_id, variant_id FROM voucher_template_services WHERE template_id = ?', [$t->id])) {
            $svc = [];
            foreach ($rows as $r) {
                $svc[$r->service_id] ??= ['service_id' => (int) $r->service_id, 'variant_ids' => []];
                if ($r->variant_id === null || $svc[$r->service_id]['variant_ids'] === null) {
                    $svc[$r->service_id]['variant_ids'] = null;   // semua varian
                } else {
                    $svc[$r->service_id]['variant_ids'][] = (int) $r->variant_id;
                }
            }
            $svc = array_values($svc);
        }

        return [
            'type' => $t->type, 'value' => $t->value === null ? null : (int) $t->value, 'max_discount' => $t->max_discount === null ? null : (int) $t->max_discount,
            'min_transaction' => $t->min_transaction === null ? null : (int) $t->min_transaction,
            'branch_ids' => $t->all_branches ? null : array_map('intval', array_column(DB::select('SELECT branch_id FROM voucher_template_branches WHERE template_id = ?', [$t->id]), 'branch_id')),
            'services' => $svc,
            'products' => array_map('intval', array_column(DB::select('SELECT product_id FROM voucher_template_products WHERE template_id = ? ORDER BY product_id', [$t->id]), 'product_id')) ?: null,
            'description' => $t->description,
            'compliment' => (bool) ($t->is_compliment ?? false),   // E-Gift Compliment: label saja, aturan pakai = tipe dasarnya
        ];
    }

    // Terbitkan $qty kode dari template. $o: source (sold|free), user_id, sale_id, customer_id, recipient_name, recipient_phone, reason,
    // amount (wajib untuk gift: nominal per kode, dalam batas min/max template). Dipanggil di dalam transaksi pemanggil. Mengembalikan daftar kode.
    public static function terbit(int $templateId, int $qty, array $o): array
    {
        $t = DB::selectOne('SELECT * FROM voucher_templates WHERE id = ? AND is_active = 1', [$templateId]);
        if (! $t) {
            throw ValidationException::withMessages(['template_id' => 'Template voucher tidak aktif.']);
        }
        $hari = self::hariIni();
        $berlaku = $t->validity_mode === 'days' ? Carbon::parse($hari)->addDays((int) $t->validity_days)->toDateString() : $t->valid_until;
        if ($berlaku < $hari) {
            throw ValidationException::withMessages(['template_id' => 'Masa berlaku template ini sudah lewat.']);
        }
        $syarat = self::syarat($t);
        $harga = $o['source'] === 'sold' ? (int) $t->sell_price : 0;
        $saldo = null;
        if ($t->type === 'gift') {
            $saldo = (int) $t->min_amount === (int) $t->max_amount ? (int) $t->min_amount : (int) ($o['amount'] ?? 0);   // nominal tetap: isian diabaikan
            if ($saldo < (int) $t->min_amount || $saldo > (int) $t->max_amount) {
                throw ValidationException::withMessages(['amount' => 'Nominal harus antara '.self::rp((int) $t->min_amount).' dan '.self::rp((int) $t->max_amount).'.']);
            }
            $syarat['value'] = $saldo;   // nominal awal kode ini; sisa saldo di kolom balance
            $harga = $o['source'] === 'sold' ? $saldo : 0;
        }
        $terms = json_encode($syarat);
        $out = [];
        for ($i = 0; $i < $qty; $i++) {
            do {
                $kode = self::acak(8);
            } while (DB::selectOne('SELECT 1 AS x FROM voucher_codes WHERE code = ?', [$kode]));
            DB::insert('INSERT INTO voucher_codes (template_id, code, name, terms, price, balance, expires_on, status, source, sale_id, customer_id, recipient_name, recipient_phone, reason, issued_by, issued_at, created_at, updated_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, \'active\', ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())', [
                $t->id, $kode, $t->name, $terms, $harga, $saldo, $berlaku, $o['source'], $o['sale_id'] ?? null, $o['customer_id'] ?? null,
                $o['recipient_name'] ?? null, $o['recipient_phone'] ?? null, $o['reason'] ?? null, $o['user_id'], now()->toDateTimeString(),
            ]);
            $out[] = $kode;
        }

        return $out;
    }

    // Terbitkan kode dari satu baris pesanan online memakai salinan syarat saat dipesan ($terms), bukan template terkini.
    // unit_no 1..qty + kunci unik (shop_order_item_id, unit_no) membuat kode tidak bisa terbit dobel untuk baris yang sama.
    // $o: user_id, sale_id, name, phone.
    public static function terbitOnline(object $item, array $terms, string $berlaku, array $o): void
    {
        $nama = $terms['name'];
        $syarat = array_intersect_key($terms, array_flip(['type', 'value', 'max_discount', 'min_transaction', 'branch_ids', 'services', 'products', 'description']));
        $gift = $syarat['type'] === 'gift';
        if ($gift) {
            $syarat['value'] = (int) $item->price;   // nominal gift = harga varian toko
        }
        $syarat = json_encode($syarat);
        for ($n = 1; $n <= $item->qty; $n++) {
            do {
                $kode = self::acak(8);
            } while (DB::selectOne('SELECT 1 AS x FROM voucher_codes WHERE code = ?', [$kode]));
            DB::insert('INSERT INTO voucher_codes (template_id, code, name, terms, price, balance, expires_on, status, source, sale_id, shop_order_item_id, unit_no, recipient_name, recipient_phone, issued_by, issued_at, created_at, updated_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, \'active\', \'sold\', ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())', [
                $item->voucher_template_id, $kode, $nama, $syarat, (int) $item->price, $gift ? (int) $item->price : null, $berlaku, $o['sale_id'], $item->id, $n, $o['name'], $o['phone'], $o['user_id'], now()->toDateTimeString(),
            ]);
        }
    }

    private static function rp(int $n): string
    {
        return 'Rp '.number_format($n, 0, ',', '.');
    }

    private static function acak(int $n): string
    {
        $s = '';
        for ($i = 0; $i < $n; $i++) {
            $s .= self::HURUF[random_int(0, strlen(self::HURUF) - 1)];
        }

        return $s;
    }

    // "Semua layanan" atau "Balinese Massage 60, Body Scrub" (durasi hanya bila varian dibatasi)
    public static function layananTeks(?array $services): string
    {
        if ($services === null) {
            return 'Semua layanan';
        }

        // layanan bernama sama di beberapa cabang cukup ditulis sekali
        return implode(', ', array_unique(array_map(function ($s) {
            $nama = DB::table('services')->where('id', $s['service_id'])->value('name');
            if ($s['variant_ids'] === null) {
                return $nama;
            }
            $durasi = DB::table('service_variants')->whereIn('id', $s['variant_ids'])->orderBy('duration_min')->pluck('duration_min')->all();

            return $nama.' '.implode('/', $durasi);
        }, $services)));
    }

    // Teks "berlaku untuk" dari syarat: layanan, ditambah nama produk bila voucher dibatasi produk
    public static function untukTeks(array $t): string
    {
        $produk = $t['products'] ?? null;   // kode lama tidak punya kunci ini
        if ($produk === null) {
            return self::layananTeks($t['services']);
        }
        $nama = implode(', ', DB::table('products')->whereIn('id', $produk)->orderBy('name')->pluck('name')->all());

        return $t['services'] === null ? $nama : self::layananTeks($t['services']).', '.$nama;
    }

    // "90 hari" atau "s/d 31 Des 2026"
    public static function masaTeks(object $t): string
    {
        return $t->validity_mode === 'days' ? "{$t->validity_days} hari" : 's/d '.self::tgl($t->valid_until);
    }

    // "Semua cabang" atau nama-nama cabang; untuk pesan WA dan tampilan
    public static function cabangTeks(array $terms): string
    {
        if ($terms['branch_ids'] === null) {
            return 'semua cabang';
        }

        return $terms['branch_ids'] ? implode(', ', array_column(DB::select('SELECT name FROM branches WHERE id IN ('.implode(',', array_map('intval', $terms['branch_ids'])).') ORDER BY name'), 'name')) : '-';
    }

    // ---------------------------------------------------------------- pemakaian di kasir

    // Memeriksa $kode untuk transaksi di $cabang dengan baris $lines (hasil Penjualan::baris, sudah berdiskon).
    // $batas = sisa tagihan yang boleh dibayar voucher; $nilaiBarang = total baris selain penjualan voucher (untuk minimal transaksi).
    // $minta = jumlah yang ingin dipakai dari saldo gift (kosong = sebanyak mungkin); $kartu = bagian $batas untuk Magic Card (termasuk service & pajak),
    // tidak boleh dibayar gift. Keduanya diabaikan tipe lain.
    // Mengembalikan info untuk layar; 'error' terisi bila ditolak, 'amount' = potongan, 'id' = voucher_codes.id, 'balance' = saldo gift sebelum dipakai.
    public static function cek(string $kode, int $cabang, array $lines, int $batas, int $nilaiBarang, ?int $minta = null, int $kartu = 0): array
    {
        $c = DB::selectOne('SELECT * FROM voucher_codes WHERE code = ?', [$kode]);
        // pakai: [kunci baris => rupiah] bagian layanan yang dibayar voucher ini; unit: baris yang 1 unitnya digratiskan (voucher berikutnya memakai sisanya)
        $info = ['id' => null, 'code' => $kode, 'name' => null, 'type' => null, 'value' => null, 'expires_on' => null, 'amount' => 0, 'hangus' => 0, 'balance' => null, 'uses_left' => null, 'error' => null, 'pakai' => [], 'unit' => null];
        if (! $c) {
            return [...$info, 'error' => 'Kode voucher tidak ditemukan.'];
        }
        $t = json_decode($c->terms, true);
        $info = [...$info, 'id' => (int) $c->id, 'name' => $c->name, 'type' => $t['type'], 'value' => $t['value'], 'expires_on' => $c->expires_on, 'balance' => $c->balance === null ? null : (int) $c->balance, 'uses_left' => $c->uses_left === null ? null : (int) $c->uses_left];
        $tolak = fn (string $e) => [...$info, 'error' => $e];

        if ($c->status === 'used') {
            $s = DB::selectOne('SELECT s.invoice_no, b.name AS branch FROM sales s JOIN branches b ON b.id = s.branch_id WHERE s.id = ?', [$c->used_sale_id]);

            return $tolak(($c->balance !== null ? 'Saldo sudah habis, terakhir dipakai ' : 'Sudah dipakai ').self::tgl($c->used_at, true).($s ? " di {$s->branch}\nInvoice {$s->invoice_no}" : '').'.');
        }
        if ($c->status === 'cancelled') {
            return $tolak('Kode ini sudah dibatalkan'.($c->cancel_reason ? ": {$c->cancel_reason}" : '').'.');
        }
        if ($c->expires_on < self::hariIni()) {
            return $tolak('Sudah kedaluwarsa pada '.self::tgl($c->expires_on).'.');
        }
        if ($t['branch_ids'] !== null && ! in_array($cabang, $t['branch_ids'], true)) {
            return $tolak('Voucher ini tidak berlaku di cabang ini. Berlaku di: '.self::cabangTeks($t).'.');
        }
        if ($t['min_transaction'] && $nilaiBarang < $t['min_transaction']) {
            return $tolak('Minimal transaksi Rp '.number_format($t['min_transaction'], 0, ',', '.').'.');
        }

        // baris berlaku: tanpa batasan = semua layanan; dibatasi = layanan dan/atau produk yang dipilih di template
        $produk = $t['products'] ?? null;   // kode lama tidak punya kunci ini = tidak dibatasi produk
        $dibatasi = $t['services'] !== null || $produk !== null;
        $berlaku = array_filter($lines, fn ($l) => match ($l['type']) {
            'service' => $t['services'] === null ? $produk === null : self::cocok($t['services'], $l),
            'product' => $produk !== null && in_array((int) $l['item_id'], $produk, true),
            default => false,
        });
        if ($dibatasi && ! $berlaku) {
            return $tolak('Tidak ada '.($produk === null ? 'layanan' : ($t['services'] === null ? 'produk' : 'layanan atau produk')).' di keranjang yang berlaku untuk voucher ini.');
        }
        $net = fn (array $ls) => array_sum(array_column($ls, 'net'));
        // potongan dibagi berurutan ke layanan berlaku, supaya voucher berikutnya hanya memotong sisanya
        $bagi = function (int $potong) use ($berlaku) {
            $out = [];
            foreach ($berlaku as $k => $l) {
                if ($potong < 1) {
                    break;
                }
                $out[$k] = min($potong, (int) $l['net']);
                $potong -= $out[$k];
            }

            return $out;
        };

        if ($t['type'] === 'gift') {
            // saldo bertahap, tanpa hangus; tidak membayar Magic Card (penjualan voucher sudah di luar $batas)
            $potong = min((int) $c->balance, $batas - $kartu);
            if ($minta) {
                $potong = min($potong, $minta);
            }
        } elseif ($t['type'] === 'nominal') {
            // dibatasi total baris berlaku bila voucher dibatasi treatment/produk
            $potong = min($t['value'], $dibatasi ? min($batas, $net($berlaku)) : $batas);
            $info['hangus'] = max(0, $t['value'] - $potong);
            $info['pakai'] = $dibatasi ? $bagi($potong) : [];
        } elseif ($t['type'] === 'percent') {
            if (! $berlaku) {
                return $tolak('Voucher persen hanya untuk layanan; keranjang belum punya layanan.');
            }
            $potong = (int) round($net($berlaku) * $t['value'] / 100);
            if ($t['max_discount']) {
                $potong = min($potong, $t['max_discount']);
            }
            $potong = min($potong, $batas);
            $info['pakai'] = $bagi($potong);
        } else {
            // gratis treatment: harga 1 unit layanan berlaku (yang termahal bila ada beberapa)
            if (! $berlaku) {
                return $tolak('Voucher ini untuk layanan; keranjang belum punya layanan.');
            }
            $unit = fn (array $l) => (int) round($l['net'] / $l['qty']);
            $k = array_reduce(array_keys($berlaku), fn ($a, $x) => $a === null || $unit($berlaku[$x]) > $unit($berlaku[$a]) ? $x : $a);
            $potong = min($batas, $unit($berlaku[$k]));
            [$info['pakai'], $info['unit']] = [[$k => $potong], $k];
        }
        $info['amount'] = max(0, (int) $potong);
        if ($info['amount'] < 1) {
            return $tolak('Voucher ini tidak memberi potongan untuk keranjang saat ini.');
        }

        return $info;
    }

    // Baris layanan $l masuk daftar layanan/varian berlaku?
    private static function cocok(array $services, array $l): bool
    {
        foreach ($services as $s) {
            if ($s['service_id'] === (int) $l['service_id'] && ($s['variant_ids'] === null || in_array((int) $l['item_id'], $s['variant_ids'], true))) {
                return true;
            }
        }

        return false;
    }

    // ---------------------------------------------------------------- void

    // Void faktur: kode yang dipakai kembali aktif, kode yang dijual (belum dipakai) dibatalkan.
    public static function balikkan(int $saleId, int $userId, string $invoice): void
    {
        foreach (DB::select('SELECT p.voucher_code_id, p.amount FROM sale_payments p JOIN voucher_codes c ON c.id = p.voucher_code_id WHERE p.sale_id = ? AND c.balance IS NOT NULL', [$saleId]) as $p) {
            DB::update("UPDATE voucher_codes SET balance = balance + ?, status = IF(status = 'cancelled', status, 'active'), used_sale_id = NULL, used_at = NULL, updated_at = NOW() WHERE id = ?", [$p->amount, $p->voucher_code_id]);
        }
        foreach (DB::select('SELECT p.voucher_code_id FROM sale_payments p JOIN voucher_codes c ON c.id = p.voucher_code_id WHERE p.sale_id = ? AND c.uses_left IS NOT NULL', [$saleId]) as $p) {
            DB::update("UPDATE voucher_codes SET uses_left = uses_left + 1, status = IF(status = 'cancelled', status, 'active'), used_sale_id = NULL, used_at = NULL, updated_at = NOW() WHERE id = ?", [$p->voucher_code_id]);
        }
        DB::update("UPDATE voucher_codes SET status = 'active', used_sale_id = NULL, used_at = NULL, updated_at = NOW() WHERE used_sale_id = ? AND status = 'used' AND uses_left IS NULL", [$saleId]);
        DB::update("UPDATE voucher_codes SET status = 'cancelled', cancelled_by = ?, cancelled_at = NOW(), cancel_reason = ?, updated_at = NOW() WHERE sale_id = ? AND status = 'active' AND (balance IS NULL OR balance = price)", [$userId, "Void $invoice", $saleId]);
    }

    // Kalimat dampak void untuk layar persetujuan
    public static function dampak(int $saleId): array
    {
        $out = [];
        foreach (DB::select('SELECT c.code, c.expires_on, p.amount FROM sale_payments p JOIN voucher_codes c ON c.id = p.voucher_code_id WHERE p.sale_id = ? AND c.balance IS NOT NULL', [$saleId]) as $c) {
            $out[] = "Saldo voucher {$c->code} dikembalikan ".self::rp((int) $c->amount).($c->expires_on < self::hariIni() ? ', tapi sudah kedaluwarsa sehingga tidak bisa dipakai lagi' : '');
        }
        foreach (DB::select('SELECT DISTINCT c.code, c.expires_on FROM sale_payments p JOIN voucher_codes c ON c.id = p.voucher_code_id WHERE p.sale_id = ? AND c.balance IS NULL', [$saleId]) as $c) {
            $out[] = $c->expires_on < self::hariIni() ? "Voucher {$c->code} dikembalikan, tapi sudah kedaluwarsa sehingga tidak bisa dipakai lagi" : "Voucher {$c->code} yang dipakai kembali aktif";
        }
        foreach (DB::select('SELECT code, status, balance, price FROM voucher_codes WHERE sale_id = ? ORDER BY id', [$saleId]) as $c) {
            $out[] = $c->status === 'active' && $c->balance !== null && (int) $c->balance !== (int) $c->price ? "Voucher {$c->code} yang dijual sudah terpakai sebagian, tidak ikut dibatalkan" : ($c->status === 'active' ? "Voucher {$c->code} yang dijual dibatalkan" : "Voucher {$c->code} yang dijual sudah ".($c->status === 'used' ? 'dipakai' : 'dibatalkan').', tidak ikut berubah');
        }

        return $out;
    }
}
