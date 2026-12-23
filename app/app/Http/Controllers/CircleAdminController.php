<?php

namespace App\Http\Controllers;

use App\Support\Audit;
use App\Support\Circle;
use App\Support\Page;
use App\Support\Phone;
use App\Support\Setting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

// Menu Member App, tab Circle dan Pencairan (hanya Admin, rute toko_admin). Aturan uang dan status ada di App\Support\Circle; di sini hanya daftar dan tombol.
class CircleAdminController extends Controller
{
    private const STATUS = ['diajukan', 'aktif', 'ditangguhkan', 'ditolak'];
    private const STATUS_CAIR = ['diajukan', 'disetujui', 'selesai', 'ditolak'];

    public function index(Request $request)
    {
        $status = in_array($request->query('status'), self::STATUS, true) ? $request->query('status') : null;
        $q = trim((string) $request->query('q', ''));
        $where = ['1=1'];
        $bind = [];
        if ($status) {
            $where[] = 'a.status = ?';
            $bind[] = $status;
        }
        if ($q !== '') {
            // pencarian berisi huruf (nama, kode) tidak ikut mencocokkan HP: '%%' cocok dengan semua nomor, dan angka di dalam kode bisa kebetulan ada di nomor orang lain
            $angka = preg_match('/\pL/u', $q) ? '' : Phone::cari($q);
            $where[] = '(c.name LIKE ? OR a.code LIKE ?'.($angka !== '' ? ' OR c.phone LIKE ?' : '').')';
            array_push($bind, "%$q%", '%'.strtoupper($q).'%', ...($angka !== '' ? ["%$angka%"] : []));
        }
        $hitung = collect(DB::select('SELECT status, COUNT(*) AS n FROM affiliates GROUP BY status'))->pluck('n', 'status');

        return Inertia::render('Toko/Circle', [
            'anggota' => Page::of(
                "a.id, a.code, a.status, a.applied_at, a.decided_at, a.decision_note, a.bank_name, a.instagram, a.tiktok, a.threads, c.name, c.phone,
                 CAST((SELECT COALESCE(SUM(l.amount), 0) FROM affiliate_ledger l WHERE l.affiliate_id = a.id) AS SIGNED) AS saldo,
                 CAST((SELECT COALESCE(SUM(l.amount), 0) FROM affiliate_ledger l WHERE l.affiliate_id = a.id AND l.type IN ('komisi', 'batal')) AS SIGNED) AS komisi,
                 (SELECT COUNT(*) FROM shop_orders o WHERE o.affiliate_id = a.id AND o.status IN ('paid', 'completed')) AS pesanan",
                'FROM affiliates a JOIN customers c ON c.id = a.customer_id WHERE '.implode(' AND ', $where), $bind,
                "FIELD(a.status, 'diajukan', 'aktif', 'ditangguhkan', 'ditolak'), a.id DESC", (int) $request->query('page', 1),
            ),
            'status' => $status, 'q' => $q, 'counts' => array_merge(['all' => $hitung->sum()], $hitung->all()),
            'atur' => Circle::atur(),
        ]);
    }

    // Satu pintu untuk empat keputusan keanggotaan; aturan statusnya dijaga Circle (kembali sebagai error validasi).
    public function putuskan(Request $request, int $id, string $aksi)
    {
        $d = $request->validate(['catatan' => 'nullable|string|max:255']);
        $uid = $request->user()->id;
        match ($aksi) {
            'setujui' => Circle::setujui($id, $uid),
            'tolak' => Circle::tolak($id, $uid, $d['catatan'] ?? null),
            'tangguhkan' => Circle::tangguhkan($id, $uid, $d['catatan'] ?? null),
            'pulihkan' => Circle::pulihkan($id, $uid),
        };

        return back();
    }

    // Penyesuaian saldo (mis. menutup saldo minus). Positif menambah, negatif mengurangi.
    public function koreksi(Request $request, int $id)
    {
        $d = $request->validate(['amount' => 'required|integer|not_in:0|between:-1000000000,1000000000', 'note' => 'required|string|min:3|max:255']);
        Circle::koreksi($id, (int) $d['amount'], $d['note'], $request->user()->id);

        return back();
    }

    public function pengaturan(Request $request)
    {
        $d = $request->validate([
            'commission_type' => 'required|in:percent,nominal', 'commission_value' => 'required|integer|min:0|max:1000000000',
            'discount_type' => 'required|in:percent,nominal', 'discount_value' => 'required|integer|min:0|max:1000000000',
            'hold_days' => 'required|integer|min:0|max:60', 'min_payout' => 'required|integer|min:1|max:1000000000', 'ref_days' => 'required|integer|min:1|max:365',
        ]);
        foreach (['commission', 'discount'] as $k) {
            if ($d["{$k}_type"] === 'percent' && $d["{$k}_value"] > 100) {
                throw ValidationException::withMessages(["{$k}_value" => 'Persen paling besar 100.']);
            }
        }
        $lama = Circle::atur();
        Setting::put('circle', $d);
        Audit::catat($request->user()->id, 'circle.pengaturan', 'settings', null, $lama, $d);

        return back();
    }

    // Komisi Circle pada satu pesanan dibatalkan tanpa mem-void fakturnya (mis. beli sendiri). Alasan wajib.
    public function batalKomisi(Request $request, int $id)
    {
        $d = $request->validate(['note' => 'required|string|min:3|max:200']);
        Circle::batalkanKomisiPesanan($id, $request->user()->id, $d['note']);

        return back();
    }

    // ---------------------------------------------------------------- pencairan

    public function pencairan(Request $request)
    {
        $status = in_array($request->query('status'), self::STATUS_CAIR, true) ? $request->query('status') : null;
        $hitung = collect(DB::select('SELECT status, COUNT(*) AS n FROM affiliate_payouts GROUP BY status'))->pluck('n', 'status');

        return Inertia::render('Toko/Pencairan', [
            'payouts' => Page::of(
                'p.id, p.amount, p.bank_name, p.account_number, p.account_name, p.status, p.requested_at, p.decided_at, p.decision_note, p.reference, p.done_at, a.code, c.name, c.phone',
                'FROM affiliate_payouts p JOIN affiliates a ON a.id = p.affiliate_id JOIN customers c ON c.id = a.customer_id'.($status ? ' WHERE p.status = ?' : ''), $status ? [$status] : [],
                "FIELD(p.status, 'diajukan', 'disetujui', 'selesai', 'ditolak'), p.id DESC", (int) $request->query('page', 1),
            ),
            'status' => $status, 'counts' => array_merge(['all' => $hitung->sum()], $hitung->all()),
        ]);
    }

    public function putuskanPencairan(Request $request, int $id, string $aksi)
    {
        $d = $request->validate(['catatan' => 'nullable|string|max:255']);
        $uid = $request->user()->id;
        match ($aksi) {
            'setujui' => Circle::setujuiPencairan($id, $uid),
            'tolak' => Circle::tolakPencairan($id, $uid, (string) ($d['catatan'] ?? '')),
            'selesai' => Circle::selesaiPencairan($id, $uid, $d['catatan'] ?? null),
        };

        return back();
    }
}
