<?php

namespace App\Http\Controllers;

use App\Support\Circle;
use App\Support\Etalase;
use App\Support\Toko;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

// Kimaya Circle di sisi member: ajukan, dashboard anggota (kode, saldo, voucher yang bisa dijual, riwayat komisi), dan pencairan.
// Semua angka dihitung di server (Support\Circle); controller hanya merangkai data per halaman. Data anggota lain tidak pernah dibaca di sini.
class MemberCircleController extends Controller
{
    private const FILTER = ['pending', 'tersedia', 'dicairkan', 'dibatalkan'];

    private function anggota(object $c): ?object
    {
        return DB::selectOne('SELECT * FROM affiliates WHERE customer_id = ?', [$c->id]);
    }

    // Satu halaman untuk semua status keanggotaan; yang tampil ditentukan props `anggota.status` (null = belum pernah mengajukan).
    public function index(Request $request)
    {
        $c = $request->attributes->get('customer');
        $a = $this->anggota($c);
        $atur = Circle::atur();
        $props = [...MemberController::dasar($c), 'min' => (int) $atur['min_payout'], 'tahan' => (int) $atur['hold_days'], 'anggota' => $a ? [
            'status' => $a->status, 'applied_at' => $a->applied_at, 'decision_note' => $a->decision_note,
            'code' => $a->code, 'link' => $a->code ? Etalase::url('?ref='.$a->code) : null,
        ] : null];
        if (! $a || ! in_array($a->status, ['aktif', 'ditangguhkan'], true)) {
            return Inertia::render('Etalase/Member/Circle', $props);
        }

        $f = in_array($request->query('f'), self::FILTER, true) ? $request->query('f') : 'semua';
        $saldo = Circle::saldo((int) $a->id);
        [$hal, $limit] = MemberController::paginasi($request, DB::selectOne('SELECT COUNT(*) AS n FROM ('.self::RIWAYAT.') x'.($f === 'semua' ? '' : ' WHERE x.state = ?'), $this->param($a, $f))->n);

        return Inertia::render('Etalase/Member/Circle', [...$props,
            'saldo' => $saldo,
            // pesanan yang sudah dibayar lewat kode ini (yang di-refund tidak dihitung); total komisi = komisi dikurangi pembatalan
            'pesanan' => (int) DB::selectOne("SELECT COUNT(*) AS n FROM shop_orders WHERE affiliate_id = ? AND status IN ('paid', 'completed')", [$a->id])->n,
            'voucher' => $a->status === 'aktif' ? $this->voucherDijual() : [],   // yang ditangguhkan tidak berjualan, daftar tidak dikirim
            'filter' => $f,
            'riwayat' => DB::select('SELECT * FROM ('.self::RIWAYAT.') x'.($f === 'semua' ? '' : ' WHERE x.state = ?').' ORDER BY x.id DESC '.$limit, $this->param($a, $f)),
            'halaman' => $hal,
        ]);
    }

    // Satu baris per mutasi buku besar. state: pending | tersedia | dibatalkan (komisi), dicairkan, koreksi. Komisi yang sudah dibatalkan berstatus dibatalkan.
    // Nomor pesanan, nama voucher, dan rekening (4 digit terakhir) saja; tidak ada nama atau nomor HP pembeli.
    private const RIWAYAT = "SELECT l.id, l.type, l.amount, l.note, l.created_at, o.order_no, i.item_name, i.qty, p.status AS payout_status, p.bank_name, RIGHT(p.account_number, 4) AS norek,
        CASE WHEN l.type = 'komisi' AND b.id IS NOT NULL THEN 'dibatalkan' WHEN l.type = 'komisi' AND l.available_at > ? THEN 'pending' WHEN l.type = 'komisi' THEN 'tersedia'
            WHEN l.type = 'batal' THEN 'dibatalkan' WHEN l.type = 'cairkan' THEN 'dicairkan' ELSE 'koreksi' END AS state
        FROM affiliate_ledger l
        LEFT JOIN affiliate_ledger b ON b.sale_item_id = l.sale_item_id AND b.type = 'batal' AND l.type = 'komisi'
        LEFT JOIN sale_items i ON i.id = l.sale_item_id
        LEFT JOIN shop_orders o ON o.sale_id = i.sale_id
        LEFT JOIN affiliate_payouts p ON p.id = l.payout_id
        WHERE l.affiliate_id = ?";

    private function param(object $a, string $f): array
    {
        return [now()->toDateTimeString(), $a->id, ...($f === 'semua' ? [] : [$f])];
    }

    // Voucher yang sedang dijual dan ikut Circle, dengan diskon pembeli dan komisi anggota pada harga jualnya. Habis stok atau masa jual lewat tidak ditampilkan.
    private function voucherDijual(): array
    {
        $rows = DB::select("SELECT v.price, v.duration_min, v.stock, p.name AS produk, b.name AS cabang, t.*
            FROM shop_variants v JOIN shop_products p ON p.id = v.product_id JOIN voucher_templates t ON t.id = v.voucher_template_id JOIN branches b ON b.id = p.branch_id
            WHERE v.is_active = 1 AND v.kind = 'voucher' AND p.is_active = 1 AND t.is_active = 1 AND t.affiliate_enabled = 1 AND b.kind = 'outlet' AND b.is_active = 1
            ORDER BY p.name, v.duration_min, b.name");
        $out = [];
        foreach ($rows as $r) {
            if (($r->stock !== null && $r->stock < 1) || ! Toko::masa($r)) {
                continue;
            }
            $diskon = Circle::diskon($r, (int) $r->price);
            $out[] = ['name' => $r->produk.($r->duration_min ? " {$r->duration_min} menit" : ''), 'cabang' => $r->cabang, 'harga' => (int) $r->price, 'diskon' => $diskon,
                'komisi' => Circle::komisiNilai($r, (int) $r->price - $diskon, 1)[0]];
        }

        return $out;
    }

    public function ajukan(Request $request)
    {
        Circle::ajukan((int) $request->attributes->get('customer')->id);

        return redirect(Etalase::base().'/member/circle');
    }

    // Formulir pencairan hanya untuk anggota aktif; yang lain kembali ke dashboard, tempat alasannya dijelaskan.
    public function pencairan(Request $request)
    {
        $c = $request->attributes->get('customer');
        $a = $this->anggota($c);
        if (! $a || $a->status !== 'aktif') {
            return redirect(Etalase::base().'/member/circle');
        }
        $atur = Circle::atur();

        return Inertia::render('Etalase/Member/CirclePencairan', [...MemberController::dasar($c),
            'saldo' => Circle::saldo((int) $a->id), 'min' => (int) $atur['min_payout'], 'tahan' => (int) $atur['hold_days'],
            'rekening' => ['bank_name' => $a->bank_name, 'account_number' => $a->account_number, 'account_name' => $a->account_name],
            'terbuka' => (bool) DB::selectOne("SELECT 1 AS x FROM affiliate_payouts WHERE affiliate_id = ? AND status IN ('diajukan', 'disetujui')", [$a->id]),
            'riwayat' => DB::select("SELECT amount, status, requested_at, bank_name, RIGHT(account_number, 4) AS norek, IF(status = 'ditolak', decision_note, NULL) AS decision_note, IF(status = 'selesai', reference, NULL) AS reference
                FROM affiliate_payouts WHERE affiliate_id = ? ORDER BY id DESC LIMIT 20", [$a->id]),
        ]);
    }

    public function ajukanPencairan(Request $request)
    {
        $a = $this->anggota($request->attributes->get('customer'));
        abort_unless($a, 404);
        Circle::ajukanPencairan((int) $a->id, $request->only(['bank_name', 'account_number', 'account_name']));

        return redirect(Etalase::base().'/member/circle/pencairan');
    }
}
