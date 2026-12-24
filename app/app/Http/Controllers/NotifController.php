<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

// Notifikasi Member App (pesanan, dan khusus Admin: pengajuan KOL serta pencairan komisi) untuk CS dan Admin, dicek berkala oleh Components/NotifStaf. CS hanya cabangnya, Admin semua.
// Kursor = id terbesar yang sudah dilihat browser (o: pesanan, s: penjualan online, m: mutasi Moota), jadi tiap kejadian muncul sekali.
// Bukti transfer bisa diunggah ulang dan pengajuan KOL bisa dikirim ulang setelah ditolak, jadi kursornya waktu kejadian (b, detik unix). Berhenti 1 detik sebelum sekarang supaya unggahan di detik yang sama tidak terlewat.
// Panggilan pertama (tanpa kursor) hanya mengembalikan kursor awal, supaya riwayat lama tidak ikut berbunyi.
class NotifController extends Controller
{
    public function cek(Request $request)
    {
        $u = $request->user();
        $k = DB::selectOne("SELECT (SELECT COALESCE(MAX(id), 0) FROM shop_orders) AS o, (SELECT COALESCE(MAX(id), 0) FROM sales WHERE channel = 'online') AS s, (SELECT COALESCE(MAX(id), 0) FROM moota_mutations) AS m, UNIX_TIMESTAMP() - 1 AS b");
        $jawab = fn (array $kejadian) => response()->json(['o' => (int) $k->o, 's' => (int) $k->s, 'm' => (int) $k->m, 'b' => (int) $k->b, 'kejadian' => $kejadian]);
        if (! $request->has(['o', 's', 'm', 'b'])) {
            return $jawab([]);
        }
        $cab = $u->role === 'cs' ? ' AND o.branch_id = '.(int) $u->branch_id : '';
        $isi = "SELECT o.id, o.buyer_name, o.payable_total, b.name AS cabang, (SELECT GROUP_CONCAT(i.item_name, ' x', i.qty SEPARATOR ', ') FROM shop_order_items i WHERE i.order_id = o.id) AS item";
        $dari = fn (string $x) => (int) $request->query($x);
        $buat = fn (string $judul, array $rows) => array_map(fn ($r) => [
            'judul' => "$judul: ".self::rp($r->payable_total), 'isi' => mb_strimwidth("{$r->item} - {$r->buyer_name} ({$r->cabang})", 0, 150, '...'), 'url' => "/toko/pesanan/{$r->id}",
        ], $rows);

        return $jawab([
            ...$buat('Pesanan baru', DB::select("$isi FROM shop_orders o JOIN branches b ON b.id = o.branch_id
                WHERE o.status = 'unpaid' AND o.id > ? AND o.id <= ?$cab ORDER BY o.id LIMIT 5", [$dari('o'), $k->o])),
            ...$buat('Bukti transfer masuk', DB::select("$isi FROM shop_orders o JOIN branches b ON b.id = o.branch_id
                WHERE o.status IN ('unpaid', 'expired') AND o.proof_uploaded_at > FROM_UNIXTIME(?) AND o.proof_uploaded_at <= FROM_UNIXTIME(?)$cab ORDER BY o.proof_uploaded_at LIMIT 5", [$dari('b'), $k->b])),
            // yang dilunasi manual oleh orang ini sendiri tidak perlu diberitahukan lagi
            ...$buat('Pesanan dibayar', DB::select("$isi FROM sales s JOIN shop_orders o ON o.sale_id = s.id JOIN branches b ON b.id = o.branch_id
                WHERE s.id > ? AND s.id <= ? AND (o.paid_by IS NULL OR o.paid_by <> ?)$cab ORDER BY s.id LIMIT 5", [$dari('s'), $k->s, $u->id])),
            // uang masuk tapi pesanannya belum bisa diproses (mis. stok habis)
            ...$buat('Pembayaran perlu dicek', DB::select("$isi FROM moota_mutations m JOIN shop_orders o ON o.id = m.order_id JOIN branches b ON b.id = o.branch_id
                WHERE m.status = 'review' AND m.id > ? AND m.id <= ?$cab ORDER BY m.id LIMIT 5", [$dari('m'), $k->m])),
            // transfer tanpa pesanan belum punya cabang, dan menu KOL serta Pencairan hanya untuk Admin
            ...($u->role !== 'admin' ? [] : [...array_map(fn ($r) => ['judul' => 'Transfer tidak dikenal: '.self::rp($r->amount), 'isi' => mb_strimwidth((string) $r->description, 0, 150, '...'), 'url' => '/toko/pesanan'],
                DB::select("SELECT amount, description FROM moota_mutations WHERE status = 'unmatched' AND id > ? AND id <= ? ORDER BY id LIMIT 5", [$dari('m'), $k->m])),
                ...array_map(fn ($r) => ['judul' => "Pengajuan KOL baru: {$r->name}", 'isi' => implode(', ', array_filter([$r->instagram ? "Instagram @{$r->instagram}" : null, $r->tiktok ? "TikTok @{$r->tiktok}" : null, $r->threads ? "Threads @{$r->threads}" : null])), 'url' => '/toko/circle?status=diajukan'],
                    DB::select("SELECT c.name, a.instagram, a.tiktok, a.threads FROM affiliates a JOIN customers c ON c.id = a.customer_id
                        WHERE a.status = 'diajukan' AND a.applied_at > FROM_UNIXTIME(?) AND a.applied_at <= FROM_UNIXTIME(?) ORDER BY a.applied_at LIMIT 5", [$dari('b'), $k->b])),
                ...array_map(fn ($r) => ['judul' => 'Pengajuan pencairan: '.self::rp($r->amount), 'isi' => "{$r->name}, {$r->bank_name}", 'url' => '/toko/pencairan?status=diajukan'],
                    DB::select("SELECT c.name, p.amount, p.bank_name FROM affiliate_payouts p JOIN affiliates a ON a.id = p.affiliate_id JOIN customers c ON c.id = a.customer_id
                        WHERE p.status = 'diajukan' AND p.requested_at > FROM_UNIXTIME(?) AND p.requested_at <= FROM_UNIXTIME(?) ORDER BY p.requested_at LIMIT 5", [$dari('b'), $k->b])),
            ]),
        ]);
    }

    private static function rp(int|string $n): string
    {
        return 'Rp'.number_format((int) $n, 0, ',', '.');
    }
}
