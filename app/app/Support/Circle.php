<?php

namespace App\Support;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

// Kimaya Circle: anggota menjual voucher lewat kode referral dan mendapat komisi. Tabel memakai kata `affiliate` (istilah teknis).
//
// Siklus keanggotaan: diajukan -> aktif | ditolak (boleh ajukan ulang) ; aktif <-> ditangguhkan.
// Siklus komisi: dicatat saat pesanan lunas (tertahan sampai masa tahan lewat, lalu tersedia), batal bila faktur di-void atau refund,
// diajukan lewat pencairan, dan selesai setelah Admin mentransfer manual.
//
// Saldo adalah BUKU BESAR (affiliate_ledger), bukan kolom yang di-update. Nilai bertanda: komisi (+), batal (-), cairkan (-), koreksi (+/-).
//  total    = jumlah semua baris
//  pending  = komisi yang masa tahannya belum lewat (setelah dikurangi pembatalannya)
//  tersedia = total - pending. Bisa negatif bila komisi dibatalkan sesudah dicairkan; Admin mengoreksinya lewat penyesuaian.
// Setiap operasi yang mengubah saldo mengunci baris anggota (FOR UPDATE), jadi dua proses bersamaan tidak menghitung saldo yang sama dua kali.
class Circle
{
    // Tanpa I, O, 0, 1 supaya kode tidak salah dibaca. 32 karakter, 7 posisi = 34 miliar kemungkinan.
    private const HURUF = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    public static function atur(): array
    {
        return Setting::get('circle');
    }

    private static function gagal(string $kolom, string $pesan): ValidationException
    {
        return ValidationException::withMessages([$kolom => $pesan]);
    }

    private static function rp(int $n): string
    {
        return 'Rp '.number_format($n, 0, ',', '.');
    }

    private static function kunci(int $id): object
    {
        $a = DB::selectOne('SELECT * FROM affiliates WHERE id = ? FOR UPDATE', [$id]);
        if (! $a) {
            throw self::gagal('affiliate', 'Anggota KOL tidak ditemukan.');
        }

        return $a;
    }

    private static function baca(int $id): object
    {
        return DB::selectOne('SELECT * FROM affiliates WHERE id = ?', [$id]);
    }

    // ---------------------------------------------------------------- keanggotaan

    // Member mengajukan diri. Customer dikunci dulu supaya dua klik bersamaan tidak membuat dua baris.
    // Yang pernah ditolak boleh mengajukan ulang (catatan penolakan dihapus, tanggal ajukan diperbarui).
    // $sosmed = username instagram, tiktok, threads dari form pengajuan (kosong bila Admin yang menambahkan)
    public static function ajukan(int $customerId, array $sosmed = []): object
    {
        return DB::transaction(function () use ($customerId, $sosmed) {
            $isi = fn (int $id) => $sosmed ? DB::update('UPDATE affiliates SET instagram = ?, tiktok = ?, threads = ? WHERE id = ?', [$sosmed['instagram'], $sosmed['tiktok'], $sosmed['threads'], $id]) : null;
            $c = DB::selectOne('SELECT id, phone FROM customers WHERE id = ? FOR UPDATE', [$customerId]);
            if (! $c) {
                throw self::gagal('customer', 'Customer tidak ditemukan.');
            }
            if (! $c->phone) {
                throw self::gagal('customer', 'Lengkapi nomor HP dulu sebelum mengajukan.');   // nomor HP dipakai mendeteksi beli sendiri
            }
            $now = now()->toDateTimeString();
            $a = DB::selectOne('SELECT * FROM affiliates WHERE customer_id = ? FOR UPDATE', [$customerId]);
            if (! $a) {
                DB::insert("INSERT INTO affiliates (customer_id, status, applied_at, created_at, updated_at) VALUES (?, 'diajukan', ?, ?, ?)", [$customerId, $now, $now, $now]);

                $id = (int) DB::getPdo()->lastInsertId();
                $isi($id);

                return self::baca($id);
            }
            if ($a->status !== 'ditolak') {
                throw self::gagal('customer', match ($a->status) {
                    'diajukan' => 'Pengajuanmu sedang diperiksa.',
                    'aktif' => 'Kamu sudah menjadi anggota Kimaya KOL.',
                    default => 'Keanggotaanmu sedang ditangguhkan. Hubungi CS.',
                });
            }
            DB::update("UPDATE affiliates SET status = 'diajukan', applied_at = ?, decided_by = NULL, decided_at = NULL, decision_note = NULL, updated_at = ? WHERE id = ?", [$now, $now, $a->id]);
            $isi((int) $a->id);

            return self::baca((int) $a->id);
        });
    }

    // Admin menyetujui: status aktif dan kode referral dibuat (tidak diubah lagi setelah ini).
    public static function setujui(int $id, int $userId): object
    {
        return DB::transaction(function () use ($id, $userId) {
            $a = self::kunci($id);
            if ($a->status !== 'diajukan') {
                throw self::gagal('affiliate', 'Pengajuan ini sudah diputuskan.');
            }
            $kode = self::buatKode();
            $now = now()->toDateTimeString();
            DB::update("UPDATE affiliates SET status = 'aktif', code = ?, decided_by = ?, decided_at = ?, decision_note = NULL, updated_at = ? WHERE id = ?", [$kode, $userId, $now, $now, $id]);
            Audit::catat($userId, 'circle.setujui', 'affiliates', $id, ['status' => 'diajukan'], ['status' => 'aktif', 'kode' => $kode]);

            return self::baca($id);
        });
    }

    public static function tolak(int $id, int $userId, ?string $catatan = null): object
    {
        return DB::transaction(function () use ($id, $userId, $catatan) {
            $a = self::kunci($id);
            if ($a->status !== 'diajukan') {
                throw self::gagal('affiliate', 'Pengajuan ini sudah diputuskan.');
            }
            $now = now()->toDateTimeString();
            $cat = self::catatan($catatan);
            DB::update("UPDATE affiliates SET status = 'ditolak', decided_by = ?, decided_at = ?, decision_note = ?, updated_at = ? WHERE id = ?", [$userId, $now, $cat, $now, $id]);
            Audit::catat($userId, 'circle.tolak', 'affiliates', $id, ['status' => 'diajukan'], ['status' => 'ditolak', 'catatan' => $cat]);

            return self::baca($id);
        });
    }

    // Ditangguhkan: tidak bisa mencairkan dan tidak mendapat komisi baru. Saldo yang sudah tercatat tetap ada.
    public static function tangguhkan(int $id, int $userId, ?string $catatan = null): object
    {
        return DB::transaction(function () use ($id, $userId, $catatan) {
            $a = self::kunci($id);
            if ($a->status !== 'aktif') {
                throw self::gagal('affiliate', 'Hanya anggota aktif yang bisa ditangguhkan.');
            }
            $now = now()->toDateTimeString();
            $cat = self::catatan($catatan);
            DB::update("UPDATE affiliates SET status = 'ditangguhkan', decided_by = ?, decided_at = ?, decision_note = ?, updated_at = ? WHERE id = ?", [$userId, $now, $cat, $now, $id]);
            Audit::catat($userId, 'circle.tangguhkan', 'affiliates', $id, ['status' => 'aktif'], ['status' => 'ditangguhkan', 'catatan' => $cat]);

            return self::baca($id);
        });
    }

    public static function pulihkan(int $id, int $userId): object
    {
        return DB::transaction(function () use ($id, $userId) {
            $a = self::kunci($id);
            if ($a->status !== 'ditangguhkan') {
                throw self::gagal('affiliate', 'Anggota ini tidak sedang ditangguhkan.');
            }
            $now = now()->toDateTimeString();
            DB::update("UPDATE affiliates SET status = 'aktif', decided_by = ?, decided_at = ?, decision_note = NULL, updated_at = ? WHERE id = ?", [$userId, $now, $now, $id]);
            Audit::catat($userId, 'circle.pulihkan', 'affiliates', $id, ['status' => 'ditangguhkan'], ['status' => 'aktif']);

            return self::baca($id);
        });
    }

    // Admin menambahkan anggota langsung dari customer yang ada: diajukan lalu langsung disetujui (yang pernah ditolak diajukan ulang).
    public static function tambah(int $customerId, int $userId): object
    {
        return DB::transaction(function () use ($customerId, $userId) {
            DB::selectOne('SELECT id FROM customers WHERE id = ? FOR UPDATE', [$customerId]);   // urutan kunci sama dengan ajukan(): customer dulu
            $a = DB::selectOne('SELECT * FROM affiliates WHERE customer_id = ?', [$customerId]);
            if (! $a || $a->status === 'ditolak') {
                $a = self::ajukan($customerId);
            }
            if ($a->status !== 'diajukan') {
                throw self::gagal('customer', 'Customer ini sudah punya keanggotaan KOL.');
            }

            return self::setujui((int) $a->id, $userId);
        });
    }

    private static function buatKode(): string
    {
        for ($i = 0; $i < 20; $i++) {
            $k = '';
            for ($j = 0; $j < 7; $j++) {
                $k .= self::HURUF[random_int(0, strlen(self::HURUF) - 1)];
            }
            if (! DB::selectOne('SELECT 1 AS x FROM affiliates WHERE code = ?', [$k])) {
                return $k;   // indeks unik di database tetap jadi pengaman terakhir
            }
        }
        throw new RuntimeException('Gagal membuat kode KOL unik.');
    }

    private static function catatan(?string $t): ?string
    {
        $t = trim((string) $t);

        return $t === '' ? null : mb_substr($t, 0, 255);
    }

    // Kode dari kolom checkout atau link ?ref=: huruf besar, spasi dibuang. Hanya anggota aktif yang kodenya berlaku.
    public static function cari(?string $kode): ?object
    {
        $k = strtoupper(preg_replace('/\s+/', '', (string) $kode));
        if ($k === '') {
            return null;
        }

        return DB::selectOne("SELECT a.*, c.name AS customer_name, c.phone AS customer_phone FROM affiliates a JOIN customers c ON c.id = a.customer_id WHERE a.code = ? AND a.status = 'aktif'", [$k]);
    }

    // Menilai satu kode Circle untuk satu pembeli. Mengembalikan [anggota|null, alasan|null]:
    //  [null, 'tidak_berlaku']  kode tidak ada, atau anggotanya belum aktif atau sedang ditangguhkan
    //  [anggota, 'sendiri']     pembeli sedang masuk sebagai anggota pemilik kode ini (aturan PRD: ditolak di checkout)
    //  [anggota, null]          boleh dipakai
    // $memberCustomerId = customer member yang sedang masuk di etalase (null = tamu). Kecocokan nomor HP TIDAK ditolak di sini, hanya peringatan (beliSendiri).
    public static function untukPembeli(?string $kode, ?int $memberCustomerId): array
    {
        $a = self::cari($kode);
        if (! $a) {
            return [null, 'tidak_berlaku'];
        }

        return [$a, $memberCustomerId && (int) $a->customer_id === $memberCustomerId ? 'sendiri' : null];
    }

    // Memasang Diskon Circle ke baris pesanan (array dari Toko::pesan). Hanya baris voucher yang templatenya ikut Circle; diskon per voucher dikali qty.
    // Mengembalikan total diskon, atau null bila tidak ada satu pun baris yang ikut Circle (kode tidak berguna untuk keranjang ini).
    // Total 0 (nilai diskon belum diisi Admin) tetap dianggap berlaku: pesanan tetap tertaut ke anggota dan komisinya jalan.
    public static function terapkan(array &$baris): ?int
    {
        $total = 0;
        $ikut = false;
        foreach ($baris as &$b) {
            if ($b['kind'] !== 'voucher' || ! $b['tpl']) {
                continue;
            }
            $t = DB::selectOne('SELECT * FROM voucher_templates WHERE id = ?', [$b['tpl']]);
            if (! $t || ! $t->affiliate_enabled) {
                continue;
            }
            $ikut = true;
            $b['discount'] = self::diskon($t, $b['price']) * $b['qty'];
            $total += $b['discount'];
        }

        return $ikut ? $total : null;
    }

    // Pembeli memakai nomor HP yang sama dengan pemilik kode: kemungkinan beli sendiri. Hanya peringatan untuk staf (Q10), tidak menolak.
    public static function beliSendiri(object $order): ?object
    {
        if (! $order->affiliate_id) {
            return null;
        }

        return DB::selectOne('SELECT a.id, a.code, c.name FROM affiliates a JOIN customers c ON c.id = a.customer_id WHERE a.id = ? AND c.phone = ?', [$order->affiliate_id, $order->buyer_phone]);
    }

    // ---------------------------------------------------------------- diskon dan komisi per voucher

    // Nilai per voucher menimpa nilai bawaan (NULL = pakai bawaan). Template yang tidak ikut Circle: tanpa diskon, tanpa komisi.
    private static function nilai(object $t, string $jenis): array
    {
        $g = self::atur();

        return [$t->{"affiliate_{$jenis}_type"} ?? $g["{$jenis}_type"], (int) ($t->{"affiliate_{$jenis}_value"} ?? $g["{$jenis}_value"])];
    }

    // Diskon pembeli per satu voucher, dihitung dari harga jual varian. Tidak pernah melebihi harga.
    public static function diskon(object $t, int $harga): int
    {
        if (! $t->affiliate_enabled) {
            return 0;
        }
        [$tipe, $nilai] = self::nilai($t, 'discount');
        $d = $tipe === 'percent' ? (int) round($harga * $nilai / 100) : $nilai;

        return max(0, min($d, $harga));
    }

    // Komisi satu baris: persen dari nilai SETELAH diskon, atau nominal per voucher. Tidak pernah melebihi nilai barisnya. Mengembalikan [komisi, label].
    public static function komisiNilai(object $t, int $net, int $qty): array
    {
        if (! $t->affiliate_enabled) {
            return [0, null];
        }
        [$tipe, $nilai] = self::nilai($t, 'commission');
        if ($nilai <= 0) {
            return [0, null];
        }
        [$jml, $label] = $tipe === 'percent' ? [(int) round($net * $nilai / 100), $nilai.'%'] : [$nilai * $qty, self::rp($nilai).'/unit'];

        return [max(0, min($jml, $net)), $label];
    }

    // ---------------------------------------------------------------- komisi: dicatat saat lunas, dibatalkan saat void

    // Dipanggil Toko::lunas di dalam transaksinya, sesudah baris faktur dibuat. $p = pesanan, $i = baris pesanan, $paidAt = waktu lunas (UTC).
    // Hanya voucher yang ikut Circle dan hanya bila anggotanya masih aktif; ditangguhkan = tidak mendapat komisi baru.
    public static function catatKomisi(object $p, object $i, int $saleItemId, string $paidAt): void
    {
        if (! $p->affiliate_id || $i->kind !== 'voucher' || ! $i->voucher_template_id) {
            return;
        }
        $a = DB::selectOne('SELECT id, status FROM affiliates WHERE id = ? FOR UPDATE', [$p->affiliate_id]);
        $t = DB::selectOne('SELECT * FROM voucher_templates WHERE id = ?', [$i->voucher_template_id]);
        if (! $a || $a->status !== 'aktif' || ! $t) {
            return;
        }
        [$jml, $label] = self::komisiNilai($t, (int) $i->price * (int) $i->qty - (int) $i->discount, (int) $i->qty);
        if ($jml <= 0) {
            return;
        }
        DB::update('UPDATE sale_items SET affiliate_id = ?, affiliate_commission_amount = ?, affiliate_commission_label = ? WHERE id = ?', [$a->id, $jml, $label, $saleItemId]);
        DB::insert("INSERT INTO affiliate_ledger (affiliate_id, type, amount, sale_item_id, available_at, note, created_at) VALUES (?, 'komisi', ?, ?, ?, ?, ?)",
            [$a->id, $jml, $saleItemId, Carbon::parse($paidAt)->addDays((int) self::atur()['hold_days'])->toDateTimeString(), "Pesanan {$p->order_no}", now()->toDateTimeString()]);
    }

    // Membalik komisi semua baris sebuah faktur (void atau refund). Aman dipanggil berulang: satu baris hanya dibatalkan sekali.
    // Dipanggil di dalam transaksi pemanggil. Mengembalikan jumlah baris yang dibatalkan.
    public static function batalkanSale(int $saleId, int $userId, ?string $catatan = null): int
    {
        $n = 0;
        foreach (DB::select('SELECT id, affiliate_id, affiliate_commission_amount AS jml FROM sale_items WHERE sale_id = ? AND affiliate_id IS NOT NULL AND affiliate_commission_amount > 0 ORDER BY id', [$saleId]) as $r) {
            DB::selectOne('SELECT id FROM affiliates WHERE id = ? FOR UPDATE', [$r->affiliate_id]);
            $ada = DB::selectOne("SELECT SUM(type = 'komisi') AS k, SUM(type = 'batal') AS b FROM affiliate_ledger WHERE sale_item_id = ?", [$r->id]);
            if ((int) $ada->k !== 1 || (int) $ada->b > 0) {
                continue;   // belum pernah tercatat di buku besar, atau sudah dibatalkan
            }
            DB::insert("INSERT INTO affiliate_ledger (affiliate_id, type, amount, sale_item_id, note, created_by, created_at) VALUES (?, 'batal', ?, ?, ?, ?, ?)",
                [$r->affiliate_id, -(int) $r->jml, $r->id, $catatan ?? 'Faktur dibatalkan', $userId, now()->toDateTimeString()]);
            Audit::catat($userId, 'circle.batal_komisi', 'sale_items', (int) $r->id, null, ['jumlah' => (int) $r->jml, 'catatan' => $catatan ?? 'Faktur dibatalkan']);
            $n++;
        }

        return $n;
    }

    // Admin membatalkan komisi pesanan yang mencurigakan (mis. beli sendiri) tanpa mem-void fakturnya. Wajib catatan.
    public static function batalkanKomisiPesanan(int $orderId, int $userId, string $catatan): int
    {
        $catatan = trim($catatan);
        if (mb_strlen($catatan) < 3) {
            throw self::gagal('note', 'Isi alasan pembatalan komisi.');
        }

        return DB::transaction(function () use ($orderId, $userId, $catatan) {
            $o = DB::selectOne('SELECT sale_id FROM shop_orders WHERE id = ? FOR UPDATE', [$orderId]);
            $n = $o && $o->sale_id ? self::batalkanSale((int) $o->sale_id, $userId, mb_substr($catatan, 0, 200)) : 0;
            if ($n === 0) {
                throw self::gagal('order', 'Tidak ada komisi KOL yang masih berlaku pada pesanan ini.');
            }

            return $n;
        });
    }

    // Baris "Bila disetujui, sistem otomatis: ..." untuk Penjualan::dampakVoid. Hanya membaca.
    public static function dampak(int $saleId): array
    {
        $out = [];
        foreach (DB::select("SELECT a.code, CAST(SUM(i.affiliate_commission_amount) AS SIGNED) AS total FROM sale_items i JOIN affiliates a ON a.id = i.affiliate_id
            WHERE i.sale_id = ? AND i.affiliate_commission_amount > 0 AND NOT EXISTS (SELECT 1 FROM affiliate_ledger l WHERE l.sale_item_id = i.id AND l.type = 'batal')
            GROUP BY a.id, a.code", [$saleId]) as $r) {
            $out[] = "Komisi KOL {$r->code} ".self::rp((int) $r->total).' dibatalkan';
        }

        return $out;
    }

    // ---------------------------------------------------------------- saldo

    public static function saldo(int $affiliateId): array
    {
        $now = now()->toDateTimeString();
        $total = (int) DB::selectOne('SELECT CAST(COALESCE(SUM(amount), 0) AS SIGNED) AS v FROM affiliate_ledger WHERE affiliate_id = ?', [$affiliateId])->v;
        // komisi yang masih tertahan, sudah dikurangi pembatalannya (komisi yang dibatalkan jadi 0)
        $pending = (int) DB::selectOne("SELECT CAST(COALESCE(SUM(k.amount + COALESCE(b.amount, 0)), 0) AS SIGNED) AS v FROM affiliate_ledger k
            LEFT JOIN affiliate_ledger b ON b.sale_item_id = k.sale_item_id AND b.type = 'batal'
            WHERE k.affiliate_id = ? AND k.type = 'komisi' AND k.available_at > ?", [$affiliateId, $now])->v;
        $komisi = (int) DB::selectOne("SELECT CAST(COALESCE(SUM(amount), 0) AS SIGNED) AS v FROM affiliate_ledger WHERE affiliate_id = ? AND type IN ('komisi', 'batal')", [$affiliateId])->v;
        $p = DB::selectOne("SELECT CAST(COALESCE(SUM(CASE WHEN status IN ('diajukan', 'disetujui') THEN amount END), 0) AS SIGNED) AS diajukan,
            CAST(COALESCE(SUM(CASE WHEN status = 'selesai' THEN amount END), 0) AS SIGNED) AS selesai FROM affiliate_payouts WHERE affiliate_id = ?", [$affiliateId]);

        return ['total' => $total, 'pending' => $pending, 'tersedia' => $total - $pending, 'komisi' => $komisi, 'diajukan' => (int) $p->diajukan, 'dicairkan' => (int) $p->selesai];
    }

    // ---------------------------------------------------------------- pencairan

    // Anggota mengajukan pencairan SELURUH saldo tersedia. Saldo langsung dikurangi (baris cairkan) supaya tidak bisa diajukan dua kali.
    // $rek: bank_name, account_number, account_name.
    public static function ajukanPencairan(int $affiliateId, array $rek): object
    {
        $bank = trim((string) ($rek['bank_name'] ?? ''));
        $no = preg_replace('/[\s-]+/', '', (string) ($rek['account_number'] ?? ''));
        $nama = trim((string) ($rek['account_name'] ?? ''));
        if (mb_strlen($bank) < 2 || mb_strlen($bank) > 40) {
            throw self::gagal('bank_name', 'Isi nama bank.');
        }
        if (! preg_match('/^\d{5,30}$/', $no)) {
            throw self::gagal('account_number', 'Nomor rekening hanya angka, 5 sampai 30 digit.');
        }
        if (mb_strlen($nama) < 2 || mb_strlen($nama) > 100) {
            throw self::gagal('account_name', 'Isi nama pemilik rekening.');
        }

        return DB::transaction(function () use ($affiliateId, $bank, $no, $nama) {
            $a = self::kunci($affiliateId);
            if ($a->status !== 'aktif') {
                throw self::gagal('payout', $a->status === 'ditangguhkan' ? 'Keanggotaanmu sedang ditangguhkan, pencairan tidak bisa diajukan. Hubungi CS.' : 'Hanya anggota KOL yang aktif yang bisa mencairkan komisi.');
            }
            if (DB::selectOne("SELECT 1 AS x FROM affiliate_payouts WHERE affiliate_id = ? AND status IN ('diajukan', 'disetujui')", [$affiliateId])) {
                throw self::gagal('payout', 'Masih ada pencairan yang sedang diproses.');
            }
            $tersedia = self::saldo($affiliateId)['tersedia'];
            $min = max(1, (int) self::atur()['min_payout']);
            if ($tersedia < $min) {
                throw self::gagal('payout', 'Saldo tersedia '.self::rp($tersedia).' belum mencapai minimal pencairan '.self::rp($min).'.');
            }
            $now = now()->toDateTimeString();
            DB::insert("INSERT INTO affiliate_payouts (affiliate_id, amount, bank_name, account_number, account_name, status, requested_at, created_at, updated_at) VALUES (?, ?, ?, ?, ?, 'diajukan', ?, ?, ?)",
                [$affiliateId, $tersedia, $bank, $no, $nama, $now, $now, $now]);
            $id = (int) DB::getPdo()->lastInsertId();
            DB::insert("INSERT INTO affiliate_ledger (affiliate_id, type, amount, payout_id, note, created_at) VALUES (?, 'cairkan', ?, ?, 'Pengajuan pencairan', ?)", [$affiliateId, -$tersedia, $id, $now]);
            DB::update('UPDATE affiliates SET bank_name = ?, account_number = ?, account_name = ?, updated_at = ? WHERE id = ?', [$bank, $no, $nama, $now, $affiliateId]);
            Audit::catat(null, 'circle.ajukan_cair', 'affiliate_payouts', $id, null, ['affiliate' => $affiliateId, 'jumlah' => $tersedia]);

            return DB::selectOne('SELECT * FROM affiliate_payouts WHERE id = ?', [$id]);
        });
    }

    private static function kunciPencairan(int $id): object
    {
        $p = DB::selectOne('SELECT * FROM affiliate_payouts WHERE id = ? FOR UPDATE', [$id]);
        if (! $p) {
            throw self::gagal('payout', 'Pencairan tidak ditemukan.');
        }

        return $p;
    }

    public static function setujuiPencairan(int $id, int $userId): object
    {
        return DB::transaction(function () use ($id, $userId) {
            $p = self::kunciPencairan($id);
            $a = self::kunci((int) $p->affiliate_id);
            if ($p->status !== 'diajukan') {
                throw self::gagal('payout', 'Pencairan ini sudah diputuskan.');
            }
            if ($a->status !== 'aktif') {
                throw self::gagal('payout', 'Anggota ini sedang ditangguhkan. Tolak pencairannya, atau pulihkan anggotanya dulu.');
            }
            $now = now()->toDateTimeString();
            DB::update("UPDATE affiliate_payouts SET status = 'disetujui', decided_by = ?, decided_at = ?, updated_at = ? WHERE id = ?", [$userId, $now, $now, $id]);
            Audit::catat($userId, 'circle.setujui_cair', 'affiliate_payouts', $id, ['status' => 'diajukan'], ['status' => 'disetujui', 'jumlah' => (int) $p->amount]);

            return DB::selectOne('SELECT * FROM affiliate_payouts WHERE id = ?', [$id]);
        });
    }

    // Ditolak (dari diajukan atau disetujui): saldo dikembalikan lewat baris koreksi. Catatan wajib, tampil ke anggota.
    public static function tolakPencairan(int $id, int $userId, string $catatan): object
    {
        $catatan = trim($catatan);
        if (mb_strlen($catatan) < 3) {
            throw self::gagal('note', 'Isi alasan penolakan.');
        }

        return DB::transaction(function () use ($id, $userId, $catatan) {
            $p = self::kunciPencairan($id);
            self::kunci((int) $p->affiliate_id);
            if (! in_array($p->status, ['diajukan', 'disetujui'], true)) {
                throw self::gagal('payout', 'Pencairan ini sudah selesai atau sudah ditolak.');
            }
            $now = now()->toDateTimeString();
            DB::update("UPDATE affiliate_payouts SET status = 'ditolak', decided_by = ?, decided_at = ?, decision_note = ?, updated_at = ? WHERE id = ?", [$userId, $now, mb_substr($catatan, 0, 255), $now, $id]);
            DB::insert("INSERT INTO affiliate_ledger (affiliate_id, type, amount, payout_id, note, created_by, created_at) VALUES (?, 'koreksi', ?, ?, 'Pencairan ditolak, saldo dikembalikan', ?, ?)", [$p->affiliate_id, (int) $p->amount, $id, $userId, $now]);
            Audit::catat($userId, 'circle.tolak_cair', 'affiliate_payouts', $id, ['status' => $p->status], ['status' => 'ditolak', 'jumlah' => (int) $p->amount, 'catatan' => $catatan]);

            return DB::selectOne('SELECT * FROM affiliate_payouts WHERE id = ?', [$id]);
        });
    }

    // Admin sudah mentransfer manual: tandai selesai. Saldo tidak berubah lagi (sudah dikurangi saat diajukan).
    public static function selesaiPencairan(int $id, int $userId, ?string $referensi = null): object
    {
        return DB::transaction(function () use ($id, $userId, $referensi) {
            $p = self::kunciPencairan($id);
            if ($p->status !== 'disetujui') {
                throw self::gagal('payout', 'Setujui pencairan dulu sebelum menandainya selesai.');
            }
            $now = now()->toDateTimeString();
            $ref = self::catatan($referensi);
            DB::update("UPDATE affiliate_payouts SET status = 'selesai', reference = ?, done_by = ?, done_at = ?, updated_at = ? WHERE id = ?", [$ref ? mb_substr($ref, 0, 100) : null, $userId, $now, $now, $id]);
            Audit::catat($userId, 'circle.selesai_cair', 'affiliate_payouts', $id, ['status' => 'disetujui'], ['status' => 'selesai', 'jumlah' => (int) $p->amount, 'referensi' => $ref]);

            return DB::selectOne('SELECT * FROM affiliate_payouts WHERE id = ?', [$id]);
        });
    }

    // Penyesuaian saldo oleh Admin (mis. menutup saldo minus). Positif menambah, negatif mengurangi. Catatan wajib.
    public static function koreksi(int $affiliateId, int $jumlah, string $catatan, int $userId): void
    {
        $catatan = trim($catatan);
        if ($jumlah === 0 || abs($jumlah) > 1_000_000_000) {
            throw self::gagal('amount', 'Jumlah koreksi tidak valid.');
        }
        if (mb_strlen($catatan) < 3) {
            throw self::gagal('note', 'Isi alasan koreksi.');
        }
        DB::transaction(function () use ($affiliateId, $jumlah, $catatan, $userId) {
            self::kunci($affiliateId);
            DB::insert("INSERT INTO affiliate_ledger (affiliate_id, type, amount, note, created_by, created_at) VALUES (?, 'koreksi', ?, ?, ?, ?)", [$affiliateId, $jumlah, mb_substr($catatan, 0, 255), $userId, now()->toDateTimeString()]);
            Audit::catat($userId, 'circle.koreksi', 'affiliates', $affiliateId, null, ['jumlah' => $jumlah, 'catatan' => $catatan]);
        });
    }
}
