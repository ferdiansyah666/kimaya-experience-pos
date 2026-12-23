<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

// Hanya membaca. Dijalankan SEBELUM migrasi 2026_12_23_000045 supaya Admin tahu voucher online mana yang harganya, kuotanya, atau cabangnya akan berubah.
class VoucherCekOnline extends Command
{
    protected $signature = 'voucher:cek-online';

    protected $description = 'Bandingkan harga dan cabang voucher di Toko Online dengan template vouchernya (tidak mengubah data)';

    public function handle(): int
    {
        $rows = DB::select("SELECT t.name, t.type, t.sell_price, t.quota, t.all_branches, v.price, v.stock, v.duration_min, p.name AS produk, b.name AS cabang FROM shop_variants v
            JOIN shop_products p ON p.id = v.product_id JOIN branches b ON b.id = p.branch_id JOIN voucher_templates t ON t.id = v.voucher_template_id
            WHERE v.kind = 'voucher' AND v.is_active = 1 AND p.is_active = 1 ORDER BY t.name, b.name");
        if (! $rows) {
            $this->info('Tidak ada voucher aktif di Toko Online.');

            return self::SUCCESS;
        }
        $this->table(['Template', 'Produk online', 'Cabang', 'Harga kasir', 'Harga online', 'Catatan'], array_map(fn ($r) => [
            $r->name, $r->produk.($r->duration_min ? " {$r->duration_min} menit" : ''), $r->cabang, $r->sell_price ?? '-', $r->price,
            implode('; ', array_filter([
                $r->type === 'gift' ? 'Gift Voucher: tidak dijual online lagi' : null,
                $r->type !== 'gift' && $r->sell_price !== null && (int) $r->sell_price !== (int) $r->price ? 'HARGA BEDA, harga kasir yang dipakai' : null,
                $r->all_branches ? 'akan dijual online di semua cabang' : null,
                ($r->stock === null) !== ($r->quota === null) ? 'salah satu tanpa batas: kuota jadi tanpa batas' : null,
            ])) ?: 'sama',
        ], $rows));

        return self::SUCCESS;
    }
}
