<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

// Komisi satu baris transaksi, dihitung saat transaksi disimpan lalu di-snapshot di sale_items.commission_amount.
// Prioritas (paling spesifik menang): terapis + item > terapis > item > umum. Persen dihitung dari nilai baris setelah diskon;
// nominal tetap dikali qty. Tanpa terapis hanya aturan item/umum yang berlaku.
// Treatment dengan 2+ terapis: komisi tiap orang (dari aturannya sendiri) dibagi jumlah terapis ($bagi).
// Komisi CS (seperti Kimaya Reserve): penjualan voucher dan Magic Card untuk CS bertugas, lihat cs().
class Komisi
{
    // $scope: service | product. $item = variant_id / product_id.
    // Hasil [komisi, label aturan] mis. [12500, '5%'] atau [10000, 'Rp 10.000/unit']; tanpa aturan [0, null].
    public static function hitung(string $scope, ?int $item, ?int $terapis, int $qty, int $net, int $bagi = 1): array
    {
        $aturan = DB::select("SELECT id, therapist_id, item_id, type, value FROM commission_rules WHERE scope = ? AND recipient = 'terapis' AND is_active = 1 AND (therapist_id IS NULL OR therapist_id = ?) AND (item_id IS NULL OR item_id = ?)",
            [$scope, (int) $terapis, (int) $item]);

        // aturan yang paling spesifik di depan; skor sama = aturan terlama (id kecil) agar hasilnya selalu tetap
        usort($aturan, fn ($a, $b) => [self::skor($b), $a->id] <=> [self::skor($a), $b->id]);
        $r = $aturan[0] ?? null;
        if (! $r) {
            return [0, null];
        }

        [$komisi, $label] = self::nilai($r->type, (int) $r->value, $qty, $net);

        return $bagi > 1 ? [(int) round($komisi / $bagi), "$label / $bagi"] : [$komisi, $label];
    }

    // Komisi CS untuk satu baris voucher atau Magic Card: aturan cakupan Voucher / Magic Card di menu Komisi.
    // Voucher hanya bila templatenya dicentang "Beri komisi CS". Hasil [komisi, label]; nilai 0 / tanpa aturan = [0, null].
    public static function cs(string $kind, ?int $voucherId, int $qty, int $net): array
    {
        $r = $kind === 'voucher' && ! DB::selectOne('SELECT 1 AS x FROM voucher_templates WHERE id = ? AND cs_commission = 1', [$voucherId]) ? null
            : self::aturanCs($kind);

        return $r && $r->value > 0 ? self::nilai($r->type, (int) $r->value, $qty, $net) : [0, null];
    }

    // Komisi CS untuk satu baris produk: aturan produk ber-penerima CS (produk itu > semua produk). Ada aturan = hanya CS yang dapat
    // (terapis 0, juga bila nilainya 0). Tanpa aturan CS = null, komisi terapis berjalan seperti biasa.
    public static function produkCs(int $produk, int $qty, int $net): ?array
    {
        $r = DB::selectOne("SELECT type, value FROM commission_rules WHERE scope = 'product' AND recipient = 'cs' AND is_active = 1 AND (item_id IS NULL OR item_id = ?) ORDER BY item_id IS NULL, id LIMIT 1", [$produk]);

        return $r ? ($r->value > 0 ? self::nilai($r->type, (int) $r->value, $qty, $net) : [0, null]) : null;
    }

    // Satu aturan aktif cakupan voucher / membership (tanpa terapis dan item)
    public static function aturanCs(string $scope): ?object
    {
        return DB::selectOne('SELECT type, value FROM commission_rules WHERE scope = ? AND therapist_id IS NULL AND item_id IS NULL AND is_active = 1 ORDER BY id LIMIT 1', [$scope]);
    }

    private static function nilai(string $type, int $value, int $qty, int $net): array
    {
        return $type === 'percent'
            ? [(int) round($net * $value / 100), $value.'%']
            : [$value * $qty, 'Rp '.number_format($value, 0, ',', '.').'/unit'];
    }

    // terapis+item (3) > terapis (2) > item (1) > umum (0)
    public static function skor(object $r): int
    {
        return ($r->therapist_id ? 2 : 0) + ($r->item_id ? 1 : 0);
    }
}
