<?php

namespace App\Support;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

// Semua aturan voucher di satu tempat: menerbitkan kode, memeriksa kode di kasir, menghitung potongan, mengembalikan saat void.
// Kode menyimpan salinan syarat template saat terbit (voucher_codes.terms), jadi aturan yang dipakai selalu aturan saat kode dibuat.
class Voucher
{
    // Kode baru memakai format Zenwel: 8 karakter huruf besar + angka (mis. 61HGTPCI). Kode lama KEV-XXXX-XXXX tetap berlaku.
    private const HURUF = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';
    private const BULAN = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];

    // Masa berlaku & periode tawar belum lewat. Bind: [hariIni, hariIni, hariIni].
    private const MASIH = "COALESCE(IF(validity_mode = 'days', valid_max, valid_until), '9999-12-31') >= ?
        AND (sale_start_date IS NULL OR sale_start_date <= ?) AND (sale_end_date IS NULL OR sale_end_date >= ?)";

    private const DI_CABANG = "(all_branches = 1 OR EXISTS (SELECT 1 FROM voucher_template_branches b WHERE b.template_id = voucher_templates.id AND b.branch_id = ?))";

    // Template jenis Dijual yang boleh dijual di kasir pada cabang ?: aktif, berharga (gift: harga = nominal yang diketik) atau E-Gift Compliment (Rp0), masa berlaku & periode jual belum lewat, berlaku di cabang itu.
    // Bind: [hariIni, hariIni, hariIni, cabang]. Kuota dicek terpisah (TERJUAL) karena butuh jumlah yang dibeli.
    public const SYARAT_JUAL = "is_active = 1 AND (is_compliment = 1 OR (kind = 'sold' AND sell_channel <> 'online' AND (sell_price IS NOT NULL OR type = 'gift'))) AND ".self::MASIH.' AND '.self::DI_CABANG;

    // Template yang dijual online. Gift Voucher dan yang gratis tidak dijual online. SYARAT_ONLINE = di cabang ?, bind sama dengan SYARAT_JUAL.
    public const SYARAT_ONLINE = self::ONLINE_SEMUA_CABANG.' AND '.self::DI_CABANG;

    public const ONLINE_SEMUA_CABANG = "is_active = 1 AND is_compliment = 0 AND kind = 'sold' AND sell_channel <> 'pos' AND type <> 'gift' AND sell_price > 0 AND ".self::MASIH;

    // Kuota terpakai template ini, kasir dan online jadi satu: kode terjual (yang dibatalkan mengembalikan kuota) + pesanan online yang masih menunggu bayar.
    public const TERJUAL = "((SELECT COUNT(*) FROM voucher_codes c WHERE c.template_id = voucher_templates.id AND c.source = 'sold' AND c.status <> 'cancelled')
        + (SELECT COALESCE(SUM(i.qty), 0) FROM shop_order_items i JOIN shop_orders o ON o.id = i.order_id WHERE i.voucher_template_id = voucher_templates.id AND i.variant_id IS NULL AND o.stock_held = 1 AND o.sale_id IS NULL))";

    // Sisa kuota $t (NULL = tanpa batas). Panggil setelah baris template dikunci FOR UPDATE: FOR SHARE membaca data terbaru, bukan salinan awal transaksi,
    // jadi kasir dan pembeli online yang berebut voucher terakhir tidak bisa sama-sama lolos.
    public static function sisaKuota(object $t): ?int
    {
        if ($t->quota === null) {
            return null;
        }
        $kode = DB::selectOne("SELECT COUNT(*) AS n FROM voucher_codes WHERE template_id = ? AND source = 'sold' AND status <> 'cancelled' FOR SHARE", [$t->id])->n;
        $tahan = DB::selectOne('SELECT COALESCE(SUM(i.qty), 0) AS n FROM shop_order_items i JOIN shop_orders o ON o.id = i.order_id WHERE i.voucher_template_id = ? AND i.variant_id IS NULL AND o.stock_held = 1 AND o.sale_id IS NULL FOR SHARE', [$t->id])->n;

        return max(0, (int) $t->quota - (int) $kode - (int) $tahan);
    }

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
        // Voucher paket: per_treatment = jatah tiap treatment (= berapa paket); max_uses / uses_left menghitung treatment, bukan paket,
        // jadi paket 2 treatment punya 2 jatah yang boleh dipakai sekaligus atau terpisah
        $kali = (int) ($t->max_uses ?? 1);
        $paket = $t->type === 'free_treatment' && ($t->per_treatment ?? false) ? $kali : 0;
        if ($paket) {
            $kali *= count(self::namaPaket($svc));
        }

        return [
            'type' => $t->type, 'value' => $t->value === null ? null : (int) $t->value, 'max_discount' => $t->max_discount === null ? null : (int) $t->max_discount,
            'min_transaction' => $t->min_transaction === null ? null : (int) $t->min_transaction,
            'branch_ids' => $t->all_branches ? null : array_map('intval', array_column(DB::select('SELECT branch_id FROM voucher_template_branches WHERE template_id = ?', [$t->id]), 'branch_id')),
            'services' => $svc,
            'products' => array_map('intval', array_column(DB::select('SELECT product_id FROM voucher_template_products WHERE template_id = ? ORDER BY product_id', [$t->id]), 'product_id')) ?: null,
            'description' => $t->description,
            'compliment' => (bool) ($t->is_compliment ?? false),   // E-Gift Compliment: label saja, aturan pakai = tipe dasarnya
            // hanya ditulis bila bukan bawaan; kode lama tidak punya kunci ini = sekali pakai, tanpa batas bulanan
            ...($paket ? ['per_treatment' => $paket] : []),
            ...($kali > 1 && $t->type !== 'gift' ? ['max_uses' => $kali, 'once_per_month' => (bool) $t->once_per_month] : []),
        ];
    }

    // Treatment dalam paket: [service_id => nama]. Layanan milik cabang, jadi treatment yang sama di cabang lain dikenali dari namanya.
    private static function namaPaket(?array $services): array
    {
        return DB::table('services')->whereIn('id', array_column($services ?? [], 'service_id'))->orderBy('name')->pluck('name', 'id')->unique()->all();
    }

    // Voucher paket: sisa jatah tiap treatment, [nama => sisa]. Dihitung dari faktur yang tidak di-void. $bulanIni = pemakaian bulan ini saja yang dihitung.
    public static function sisaPaket(int $kodeId, array $t, bool $bulanIni = false): array
    {
        $sisa = array_fill_keys(self::namaPaket($t['services']), $bulanIni ? 1 : (int) $t['per_treatment']);
        $awal = $bulanIni ? now(Jadwal::TZ)->startOfMonth()->utc()->toDateTimeString() : '2000-01-01';
        foreach (DB::select("SELECT p.voucher_services FROM sale_payments p JOIN sales s ON s.id = p.sale_id WHERE p.voucher_code_id = ? AND p.voucher_services IS NOT NULL AND s.status = 'completed' AND s.sold_at >= ? FOR SHARE", [$kodeId, $awal]) as $p) {
            foreach (DB::table('services')->whereIn('id', json_decode($p->voucher_services, true))->pluck('name') as $nama) {
                $sisa[$nama] = max(0, ($sisa[$nama] ?? 0) - 1);
            }
        }

        return $sisa;
    }

    // "Body Wrap, Hair Mask 2x"; kosong bila habis
    public static function sisaPaketTeks(array $sisa): string
    {
        $sisa = array_filter($sisa);

        return implode(', ', array_map(fn ($nama, $n) => $nama.($n > 1 ? " {$n}x" : ''), array_keys($sisa), $sisa));
    }

    // Template diubah: layanan, produk, dan cabang yang ditambahkan ikut berlaku untuk kode yang sudah terbit. Hanya menambah, tidak pernah mencabut hak kode,
    // dan tidak pernah membuka kode terbatas jadi semua layanan (template penampung impor Zenwel tidak punya daftar layanan). Harga, nilai, dan masa berlaku tetap.
    // Mengembalikan jumlah kode yang berubah.
    public static function samakanKode(int $templateId): int
    {
        $t = self::syarat(DB::selectOne('SELECT * FROM voucher_templates WHERE id = ?', [$templateId]));
        $n = 0;
        foreach (DB::select("SELECT id, terms FROM voucher_codes WHERE template_id = ? AND status <> 'cancelled' FOR UPDATE", [$templateId]) as $c) {
            $lama = json_decode($c->terms, true);
            $baru = $lama;
            if ($lama['branch_ids'] !== null) {
                $baru['branch_ids'] = $t['branch_ids'] === null ? null : array_values(array_unique([...$lama['branch_ids'], ...$t['branch_ids']]));
            }
            $produk = $lama['products'] ?? null;
            $terbatas = fn (?array $svc, ?array $prd) => $svc !== null || $prd !== null;
            if ($terbatas($lama['services'], $produk) && $terbatas($t['services'], $t['products'])) {
                $svc = array_column($lama['services'] ?? [], null, 'service_id');
                foreach ($t['services'] ?? [] as $s) {
                    $ada = $svc[$s['service_id']] ?? null;
                    $svc[$s['service_id']] = ! $ada ? $s : ['service_id' => $s['service_id'], 'variant_ids' => $ada['variant_ids'] === null || $s['variant_ids'] === null
                        ? null : array_values(array_unique([...$ada['variant_ids'], ...$s['variant_ids']]))];
                }
                $baru['services'] = array_values($svc) ?: null;
                $gabung = array_values(array_unique([...($produk ?? []), ...($t['products'] ?? [])]));
                if ($gabung) {
                    $baru['products'] = $gabung;
                }
            }
            if ($baru != $lama) {
                DB::update('UPDATE voucher_codes SET terms = ?, updated_at = NOW() WHERE id = ?', [json_encode($baru), $c->id]);
                $n++;
            }
        }

        return $n;
    }

    // Tanggal terakhir kode bisa dipakai bila terbit pada $mulai (tanggal WIB). $t = template atau salinan syarat pesanan online.
    public static function berlakuSampai(object $t, string $mulai): string
    {
        if ($t->validity_mode === 'date') {
            return $t->valid_until;
        }
        $sampai = Carbon::parse($mulai)->addDays((int) $t->validity_days)->toDateString();

        return ($t->valid_max ?? null) ? min($sampai, $t->valid_max) : $sampai;
    }

    // Terbitkan $qty kode dari template. $o: source (sold|free), user_id, sale_id, customer_id, recipient_name, recipient_phone, reason,
    // claim_phone (klaim lewat link), amount (wajib untuk gift: nominal per kode, dalam batas min/max template). Dipanggil di dalam transaksi pemanggil. Mengembalikan daftar kode.
    public static function terbit(int $templateId, int $qty, array $o): array
    {
        $t = DB::selectOne('SELECT * FROM voucher_templates WHERE id = ? AND is_active = 1', [$templateId]);
        if (! $t) {
            throw ValidationException::withMessages(['template_id' => 'Template voucher tidak aktif.']);
        }
        $hari = self::hariIni();
        $berlaku = self::berlakuSampai($t, $hari);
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
            DB::insert('INSERT INTO voucher_codes (template_id, code, name, terms, price, balance, uses_left, expires_on, status, source, sale_id, customer_id, recipient_name, recipient_phone, claim_phone, reason, issued_by, issued_at, created_at, updated_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, \'active\', ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())', [
                $t->id, $kode, $t->name, $terms, $harga, $saldo, $syarat['max_uses'] ?? null, $berlaku, $o['source'], $o['sale_id'] ?? null, $o['customer_id'] ?? null,
                $o['recipient_name'] ?? null, $o['recipient_phone'] ?? null, $o['claim_phone'] ?? null, $o['reason'] ?? null, $o['user_id'], now()->toDateTimeString(),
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
        $syarat = array_intersect_key($terms, array_flip(['type', 'value', 'max_discount', 'min_transaction', 'branch_ids', 'services', 'products', 'description', 'max_uses', 'once_per_month', 'per_treatment']));
        $gift = $syarat['type'] === 'gift';
        if ($gift) {
            $syarat['value'] = (int) $item->price;   // nominal gift = harga varian toko
        }
        $kali = $syarat['max_uses'] ?? null;
        $syarat = json_encode($syarat);
        for ($n = 1; $n <= $item->qty; $n++) {
            do {
                $kode = self::acak(8);
            } while (DB::selectOne('SELECT 1 AS x FROM voucher_codes WHERE code = ?', [$kode]));
            DB::insert('INSERT INTO voucher_codes (template_id, code, name, terms, price, balance, uses_left, expires_on, status, source, sale_id, shop_order_item_id, unit_no, recipient_name, recipient_phone, issued_by, issued_at, created_at, updated_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, \'active\', \'sold\', ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())', [
                $item->voucher_template_id, $kode, $nama, $syarat, (int) $item->price, $gift ? (int) $item->price : null, $kali, $berlaku, $o['sale_id'], $item->id, $n, $o['name'], $o['phone'], $o['user_id'], now()->toDateTimeString(),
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
            return self::layananTeks($t['services']).(empty($t['per_treatment']) ? '' : " (masing-masing {$t['per_treatment']}x)");
        }
        $nama = implode(', ', DB::table('products')->whereIn('id', $produk)->orderBy('name')->pluck('name')->all());

        return $t['services'] === null ? $nama : self::layananTeks($t['services']).', '.$nama;
    }

    // "90 hari" atau "s/d 31 Des 2026"
    public static function masaTeks(object $t): string
    {
        return $t->validity_mode === 'days' ? "{$t->validity_days} hari".($t->valid_max ? ', maks '.self::tgl($t->valid_max) : '') : 's/d '.self::tgl($t->valid_until);
    }

    // Isi voucher untuk kartu etalase: "Rp 200.000", "Diskon 20%", "1x treatment"
    public static function isiTeks(object $t): string
    {
        return match ($t->type) {
            'nominal' => 'Rp '.number_format((int) $t->value, 0, ',', '.'),
            'percent' => "Diskon {$t->value}%",
            'gift' => 'Gift',
            default => ($t->max_uses ?? 1).(empty($t->per_treatment) ? 'x treatment' : 'x paket treatment'),
        };
    }

    // Rincian voucher untuk halaman publik (etalase dan klaim): [[label, isi], ...]
    public static function rincian(object $t): array
    {
        $s = self::syarat($t);

        return array_values(array_filter([
            ['Berlaku untuk', self::untukTeks($s)],
            ['Cabang', ucfirst(self::cabangTeks($s))],
            $s['max_discount'] ? ['Maksimal potongan', 'Rp '.number_format($s['max_discount'], 0, ',', '.')] : null,
            $s['min_transaction'] ? ['Minimal transaksi', 'Rp '.number_format($s['min_transaction'], 0, ',', '.')] : null,
            ['Pemakaian', self::pakaiTeks($s) ?: 'Sekali pakai'],
        ]));
    }

    // "12 kali pakai, maks 1x per bulan"; kosong bila sekali pakai. $t = syarat kode (terms) atau hasil syarat().
    public static function pakaiTeks(array $t): string
    {
        if (! empty($t['per_treatment'])) {
            return 'Boleh dipakai sekaligus atau satu per satu'.(! empty($t['once_per_month']) ? ', tiap treatment maks 1x per bulan' : '');
        }

        return ($t['max_uses'] ?? 1) > 1 ? "{$t['max_uses']} kali pakai".(! empty($t['once_per_month']) ? ', maks 1x per bulan' : '') : '';
    }

    // Voucher "maks 1x per bulan" yang sudah dipakai bulan kalender ini (WIB): tanggal boleh dipakai lagi. null = boleh sekarang.
    public static function bolehLagi(int $kodeId): ?string
    {
        $awal = now(Jadwal::TZ)->startOfMonth();
        $sudah = DB::selectOne("SELECT 1 AS x FROM sale_payments p JOIN sales s ON s.id = p.sale_id WHERE p.voucher_code_id = ? AND s.status = 'completed' AND s.sold_at >= ? LIMIT 1 FOR SHARE", [$kodeId, $awal->copy()->utc()->toDateTimeString()]);

        return $sudah ? $awal->addMonth()->toDateString() : null;
    }

    // ---------------------------------------------------------------- klaim lewat link (jenis Promo tautan)

    // Alamat link untuk voucher baru, dari namanya; bentrok = diberi angka
    public static function slug(string $nama): string
    {
        $dasar = Str::limit(Str::slug($nama), 70, '') ?: 'voucher';
        for ($slug = $dasar, $n = 2; DB::table('voucher_templates')->where('claim_slug', $slug)->exists(); $n++) {
            $slug = "$dasar-$n";
        }

        return $slug;
    }

    // Semua jenis punya link; halamannya menyesuaikan jenis (lihat EtalaseController::klaim)
    public static function linkKlaim(string $slug): string
    {
        return Etalase::url("/klaim/$slug");
    }

    // Alasan link klaim $t belum/tidak bisa dipakai, untuk ditampilkan ke customer; null = bisa diklaim
    public static function tutupKlaim(object $t): ?string
    {
        $hari = self::hariIni();

        return match (true) {
            ! $t->is_active => 'Promo ini sedang tidak aktif.',
            $t->sale_start_date && $t->sale_start_date > $hari => 'Promo ini baru bisa diklaim mulai '.self::tgl($t->sale_start_date).'.',
            $t->sale_end_date < $hari => 'Masa klaim promo ini sudah berakhir pada '.self::tgl($t->sale_end_date).'.',
            self::berlakuSampai($t, $hari) < $hari => 'Masa berlaku voucher ini sudah lewat.',
            self::diklaim($t->id) >= $t->quota => 'Voucher ini sudah habis diklaim.',
            default => null,
        };
    }

    // Kode yang dibatalkan tetap dihitung: pembatalan tidak membuka kuota klaim lagi
    public static function diklaim(int $templateId): int
    {
        return (int) DB::selectOne('SELECT COUNT(*) AS n FROM voucher_codes WHERE template_id = ? AND claim_phone IS NOT NULL FOR SHARE', [$templateId])->n;
    }

    // Customer mengklaim tanpa login. Baris template dikunci, jadi kuota terakhir tidak bisa diambil dua orang; satu nomor HP satu klaim dijaga indeks unik.
    public static function klaim(string $slug, string $nama, string $hpIsi): string
    {
        $hp = Phone::normalize($hpIsi) ?? throw ValidationException::withMessages(['phone' => 'Nomor HP tidak valid. Contoh: 0812 3456 7890.']);

        return DB::transaction(function () use ($slug, $nama, $hp) {
            $t = DB::selectOne("SELECT * FROM voucher_templates WHERE claim_slug = ? AND kind = 'link' FOR UPDATE", [$slug]);
            if (! $t) {
                throw ValidationException::withMessages(['klaim' => 'Link klaim ini tidak ditemukan.']);
            }
            if (DB::selectOne('SELECT 1 AS x FROM voucher_codes WHERE template_id = ? AND claim_phone = ? FOR SHARE', [$t->id, $hp])) {
                throw ValidationException::withMessages(['phone' => 'Nomor HP ini sudah pernah mengklaim voucher ini. Hubungi CS bila kodenya hilang.']);
            }
            if ($tutup = self::tutupKlaim($t)) {
                throw ValidationException::withMessages(['klaim' => $tutup]);
            }

            return self::terbit((int) $t->id, 1, ['source' => 'free', 'user_id' => Toko::sistem(), 'recipient_name' => $nama, 'recipient_phone' => $hp, 'claim_phone' => $hp, 'reason' => 'Klaim lewat link'])[0];
        });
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
        // pakai: [kunci baris => rupiah] bagian layanan yang dibayar voucher ini; units: baris yang 1 unitnya digratiskan (voucher berikutnya memakai sisanya)
        $info = ['id' => null, 'code' => $kode, 'name' => null, 'type' => null, 'value' => null, 'expires_on' => null, 'amount' => 0, 'hangus' => 0, 'balance' => null, 'uses_left' => null, 'max_uses' => null, 'error' => null, 'pakai' => [], 'units' => [], 'services' => null, 'paket' => null];
        if (! $c) {
            return [...$info, 'error' => 'Kode voucher tidak ditemukan.'];
        }
        $t = json_decode($c->terms, true);
        $info = [...$info, 'id' => (int) $c->id, 'max_uses' => $t['max_uses'] ?? null, 'name' => $c->name, 'type' => $t['type'], 'value' => $t['value'], 'expires_on' => $c->expires_on, 'balance' => $c->balance === null ? null : (int) $c->balance, 'uses_left' => $c->uses_left === null ? null : (int) $c->uses_left];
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
        if (! empty($t['once_per_month']) && empty($t['per_treatment']) && $lagi = self::bolehLagi((int) $c->id)) {
            return $tolak('Voucher ini sudah dipakai bulan ini. Bisa dipakai lagi mulai '.self::tgl($lagi).'.');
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
            // gratis treatment: harga 1 unit layanan berlaku (yang termahal bila ada beberapa).
            // Voucher paket: 1 unit dari tiap treatment yang jatahnya masih ada; treatment yang belum diambil tetap tersimpan di voucher.
            if (! $berlaku) {
                return $tolak('Voucher ini untuk layanan; keranjang belum punya layanan.');
            }
            $unit = fn (array $l) => (int) round($l['net'] / $l['qty']);
            $termahal = fn (array $ls) => array_reduce(array_keys($ls), fn ($a, $x) => $a === null || $unit($ls[$x]) > $unit($ls[$a]) ? $x : $a);
            $kelompok = [$berlaku];
            $paket = ! empty($t['per_treatment']);
            if ($paket) {
                $sisa = self::sisaPaket((int) $c->id, $t);
                $boleh = empty($t['once_per_month']) ? $sisa : array_intersect_key($sisa, array_filter(self::sisaPaket((int) $c->id, $t, true)));
                $nama = DB::table('services')->whereIn('id', array_column($berlaku, 'service_id'))->pluck('name', 'id');
                $kelompok = [];
                foreach ($berlaku as $k => $l) {
                    if (($boleh[$nama[$l['service_id']]] ?? 0) > 0) {
                        $kelompok[$nama[$l['service_id']]][$k] = $l;
                    }
                }
                $kelompok = array_slice($kelompok, 0, (int) $c->uses_left, true);
                if (! $kelompok) {
                    return $tolak('Jatah treatment ini '.(array_filter($sisa) == array_filter($boleh) ? 'sudah dipakai' : 'sudah dipakai bulan ini').'. Sisa voucher: '.(self::sisaPaketTeks($sisa) ?: '-').'.');
                }
            }
            $potong = 0;
            foreach ($kelompok as $n => $ls) {
                $k = $termahal($ls);
                $rp = min($batas - $potong, $unit($ls[$k]));
                if ($rp < 1) {
                    continue;   // tagihan sudah tertutup: jatah treatment ini jangan ikut terpakai
                }
                $info['pakai'][$k] = $rp;
                $potong += $rp;
                $info['units'][] = $k;
                if ($paket) {
                    $info['services'][] = (int) $ls[$k]['service_id'];
                    $sisa[$n]--;
                }
            }
            if ($paket) {
                $habis = self::sisaPaketTeks($sisa) === '';
                $info['paket'] = $habis ? 'Semua treatment terpakai, voucher habis sesudah transaksi ini.' : 'Sesudah transaksi ini voucher masih bisa dipakai untuk: '.self::sisaPaketTeks($sisa).'.';
            }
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

    // Voucher beberapa kali pakai yang jatahnya sudah berkurang: tidak ikut dibatalkan saat faktur penjualannya di-void (sama dengan gift yang saldonya terpakai)
    private const TERPAKAI_SEBAGIAN = "(uses_left IS NOT NULL AND uses_left < COALESCE(JSON_EXTRACT(terms, '$.max_uses'), 0))";

    // Void faktur: kode yang dipakai kembali aktif, kode yang dijual (belum dipakai) dibatalkan.
    public static function balikkan(int $saleId, int $userId, string $invoice): void
    {
        foreach (DB::select('SELECT p.voucher_code_id, p.amount FROM sale_payments p JOIN voucher_codes c ON c.id = p.voucher_code_id WHERE p.sale_id = ? AND c.balance IS NOT NULL', [$saleId]) as $p) {
            DB::update("UPDATE voucher_codes SET balance = balance + ?, status = IF(status = 'cancelled', status, 'active'), used_sale_id = NULL, used_at = NULL, updated_at = NOW() WHERE id = ?", [$p->amount, $p->voucher_code_id]);
        }
        // voucher paket: jatah kembali sebanyak treatment yang diambil di faktur ini
        foreach (DB::select('SELECT p.voucher_code_id, COALESCE(JSON_LENGTH(p.voucher_services), 1) AS n FROM sale_payments p JOIN voucher_codes c ON c.id = p.voucher_code_id WHERE p.sale_id = ? AND c.uses_left IS NOT NULL', [$saleId]) as $p) {
            DB::update("UPDATE voucher_codes SET uses_left = uses_left + ?, status = IF(status = 'cancelled', status, 'active'), used_sale_id = NULL, used_at = NULL, updated_at = NOW() WHERE id = ?", [$p->n, $p->voucher_code_id]);
        }
        DB::update("UPDATE voucher_codes SET status = 'active', used_sale_id = NULL, used_at = NULL, updated_at = NOW() WHERE used_sale_id = ? AND status = 'used' AND uses_left IS NULL", [$saleId]);
        DB::update("UPDATE voucher_codes SET status = 'cancelled', cancelled_by = ?, cancelled_at = NOW(), cancel_reason = ?, updated_at = NOW() WHERE sale_id = ? AND status = 'active' AND (balance IS NULL OR balance = price) AND NOT ".self::TERPAKAI_SEBAGIAN, [$userId, "Void $invoice", $saleId]);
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
        foreach (DB::select('SELECT code, status, balance, price, '.self::TERPAKAI_SEBAGIAN.' AS sebagian FROM voucher_codes WHERE sale_id = ? ORDER BY id', [$saleId]) as $c) {
            $out[] = $c->status === 'active' && ($c->sebagian || ($c->balance !== null && (int) $c->balance !== (int) $c->price)) ? "Voucher {$c->code} yang dijual sudah terpakai sebagian, tidak ikut dibatalkan" : ($c->status === 'active' ? "Voucher {$c->code} yang dijual dibatalkan" : "Voucher {$c->code} yang dijual sudah ".($c->status === 'used' ? 'dipakai' : 'dibatalkan').', tidak ikut berubah');
        }

        return $out;
    }
}
