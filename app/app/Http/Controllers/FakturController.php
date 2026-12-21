<?php

namespace App\Http\Controllers;

use App\Support\Audit;
use App\Support\Cabang;
use App\Support\Jadwal;
use App\Support\Voucher;
use App\Support\Wa;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

// Detail faktur (06b) dan data struk. CS hanya melihat faktur cabangnya (404 selain itu); Admin dan Owner semua cabang.
class FakturController extends Controller
{
    public function show(Request $request, int $id)
    {
        $u = $request->user();
        $s = DB::selectOne('SELECT s.*, b.name AS branch, b.address AS branch_address, u.name AS cashier, cs.name AS cs FROM sales s JOIN branches b ON b.id = s.branch_id JOIN users u ON u.id = s.cashier_id LEFT JOIN therapists cs ON cs.id = s.cs_id WHERE s.id = ?', [$id]);
        abort_unless($s && (! Cabang::terkunci($u) || (int) $s->branch_id === (int) $u->branch_id), 404);

        $items = DB::select('SELECT i.*, t.name AS therapist FROM sale_items i LEFT JOIN therapists t ON t.id = i.therapist_id WHERE i.sale_id = ? ORDER BY i.id', [$id]);
        // terapis tambahan per baris (treatment 2+ terapis) beserta komisinya
        $tambahan = collect(DB::select('SELECT x.sale_item_id, x.commission_amount, x.commission_label, t.name AS therapist, i.item_name FROM sale_item_therapists x JOIN therapists t ON t.id = x.therapist_id JOIN sale_items i ON i.id = x.sale_item_id WHERE i.sale_id = ? ORDER BY t.name', [$id]));
        foreach ($items as $i) {
            $i->options = $i->options ? json_decode($i->options, true) : [];
            $i->mulai = $i->selesai = null;
            $i->tambahan = $tambahan->where('sale_item_id', $i->id)->pluck('therapist')->values()->all();
        }
        // jam tiap layanan untuk struk: dari agenda yang tertaut, dipasangkan berurutan (satu baris agenda per unit qty)
        if ($s->appointment_id) {
            $slot = DB::select('SELECT start_at, end_at FROM appointment_items WHERE appointment_id = ? ORDER BY start_at, id', [$s->appointment_id]);
            $layanan = array_values(array_filter($items, fn ($i) => $i->item_type === 'service'));
            if (array_sum(array_column($layanan, 'qty')) === count($slot)) {
                foreach ($layanan as $i) {
                    $pakai = array_splice($slot, 0, (int) $i->qty);
                    $i->mulai = $pakai[0]->start_at;
                    $i->selesai = end($pakai)->end_at;
                }
            }
        }
        $bayar = DB::select('SELECT p.id, p.amount, p.tendered, p.points_used, p.reference, p.payment_method_id, p.settlement_id, m.name, m.type, vc.name AS voucher_name, vc.balance AS voucher_balance FROM sale_payments p JOIN payment_methods m ON m.id = p.payment_method_id LEFT JOIN voucher_codes vc ON vc.id = p.voucher_code_id WHERE p.sale_id = ? ORDER BY m.type = \'voucher\' DESC, p.id', [$id]);
        $cust = $s->customer_id ? DB::selectOne('SELECT id, name, member_id, member_sale_id FROM customers WHERE id = ?', [$s->customer_id]) : null;
        // kode voucher yang terbit dari faktur ini (untuk struk, QR, dan Kirim WA ke pembeli)
        $hp = $s->customer_id ? DB::table('customers')->where('id', $s->customer_id)->value('phone') : null;
        $kodeJual = array_map(function ($c) use ($cust, $hp) {
            $t = json_decode($c->terms, true);

            return ['code' => $c->code, 'name' => $c->name, 'nominal' => $c->balance !== null ? (int) $t['value'] : null, 'syarat' => $t['description'] ?? null, 'berlaku' => Voucher::tgl($c->expires_on), 'cabang' => Voucher::cabangTeks($t), 'state' => Voucher::status($c)];
        }, DB::select('SELECT code, name, terms, status, balance, expires_on FROM voucher_codes WHERE sale_id = ? ORDER BY id', [$id]));
        // Satu tombol WA untuk semua kode yang masih aktif di faktur ini. Satu kode: pesan seperti biasa; 2+: satu kode per baris,
        // dan tanggal / cabang yang berbeda antar kode diganti "yang tertera" (tiap baris memuat masa berlakunya).
        $aktif = array_values(array_filter($kodeJual, fn ($v) => $v['state'] === 'active'));
        $sama = fn ($k) => count(array_unique(array_column($aktif, $k))) === 1;
        $waSemua = $aktif ? Wa::url($hp, Wa::pesan('voucher', [
            'nama' => $cust->name ?? 'Customer',
            'kode' => count($aktif) === 1 ? $aktif[0]['code'] : implode("\n", array_map(fn ($v) => "{$v['code']} ({$v['name']}, s/d {$v['berlaku']})", $aktif)),
            'berlaku' => $sama('berlaku') ? $aktif[0]['berlaku'] : 'tanggal yang tertera',
            'cabang' => $sama('cabang') ? $aktif[0]['cabang'] : 'cabang yang tertera',
        ])) : null;
        $ledger = DB::select('SELECT type, points, created_at FROM point_ledger WHERE sale_id = ? ORDER BY id', [$id]);

        // Riwayat: dibuat, poin masuk/keluar, member baru, agenda selesai (void dan refund menyusul di Persetujuan)
        $riwayat = [['at' => $s->sold_at, 'text' => "Faktur dibuat oleh {$s->cashier}"]];
        foreach ($ledger as $l) {
            $riwayat[] = ['at' => $l->created_at, 'text' => ($l->points > 0 ? '+' : '').number_format($l->points, 0, ',', '.').' poin '.($l->points > 0 ? 'masuk ke ' : 'dipakai oleh ').($cust->name ?? '')];
        }
        if ($cust && (int) $cust->member_sale_id === $id) {
            $riwayat[] = ['at' => $s->sold_at, 'text' => "{$cust->name} menjadi member ({$cust->member_id})"];
        }
        if ($s->appointment_id) {
            $ag = DB::table('appointments')->where('id', $s->appointment_id)->first(['number', 'status']);
            $riwayat[] = ['at' => $s->sold_at, 'text' => "Agenda {$ag->number} ".['booked' => 'dijadwalkan', 'arrived' => 'hadir', 'in_progress' => 'sedang dikerjakan', 'done' => 'selesai', 'cancelled' => 'dibatalkan', 'no_show' => 'tidak datang'][$ag->status]];
        }
        // pengajuan void/refund beserta keputusannya
        $pengajuan = DB::select('SELECT r.*, u.name AS requester, d.name AS decider, m.name AS refund_method FROM sale_requests r JOIN users u ON u.id = r.requested_by LEFT JOIN users d ON d.id = r.decided_by LEFT JOIN payment_methods m ON m.id = r.refund_method_id WHERE r.sale_id = ? ORDER BY r.id', [$id]);
        foreach ($pengajuan as $r) {
            $riwayat[] = ['at' => $r->requested_at, 'text' => "{$r->requester} mengajukan {$r->type}: {$r->reason}"];
            if ($r->decided_at) {
                $riwayat[] = ['at' => $r->decided_at, 'text' => "Pengajuan {$r->type} ".($r->status === 'approved' ? 'disetujui' : 'ditolak')." oleh {$r->decider}".($r->decision_note ? ": {$r->decision_note}" : '')];
            }
            if ($r->refunded_at) {
                $riwayat[] = ['at' => $r->refunded_at, 'text' => "Uang refund dikembalikan via {$r->refund_method}"];
            }
        }
        usort($riwayat, fn ($a, $b) => strcmp($a['at'], $b['at']));

        // CS tidak boleh melihat nilai, persen, atau aturan komisi (keputusan user 27 Nov): dibuang di server, bukan hanya disembunyikan di layar
        $cs = $request->user()->role === 'cs';
        if ($cs) {
            $items = array_map(function ($i) {
                unset($i->commission_amount, $i->commission_label, $i->commission_corrected);

                return $i;
            }, $items);
        }

        return Inertia::render('Faktur/Show', [
            'sale' => $s, 'items' => $items, 'payments' => $bayar, 'customer' => $cust,
            'poin' => $cust ? ['earned' => (int) array_sum(array_map(fn ($l) => $l->type === 'earn' ? $l->points : 0, $ledger)), 'balance' => (int) DB::selectOne('SELECT COALESCE(SUM(points), 0) AS s FROM point_ledger WHERE customer_id = ?', [$cust->id])->s] : null,
            'komisi' => $cs ? [] : array_values(array_filter($items, fn ($i) => $i->therapist && $i->commission_amount > 0)),
            // komisi terapis tambahan: hanya ditampilkan (koreksi lewat terapis utama belum mencakupnya)
            'komisiTambahan' => $cs ? [] : $tambahan->map(fn ($x) => ['therapist' => $x->therapist, 'item_name' => $x->item_name, 'commission_amount' => (int) $x->commission_amount, 'commission_label' => $x->commission_label])->values()->all(),
            // terapis cabang faktur untuk Ganti terapis (CS juga) dan Koreksi komisi (Admin); CS bertugas untuk Ubah info transaksi
            'terapisCabang' => DB::select("SELECT id, name FROM therapists WHERE branch_id = ? AND is_active = 1 AND category = 'terapis' ORDER BY name", [$s->branch_id]),
            'csCabang' => DB::select("SELECT id, name FROM therapists WHERE branch_id = ? AND is_active = 1 AND category = 'cs' ORDER BY name", [$s->branch_id]),
            'tips' => DB::select('SELECT t.name, x.amount FROM sale_tips x JOIN therapists t ON t.id = x.therapist_id WHERE x.sale_id = ? ORDER BY x.id', [$id]),
            // metode bayar buat koreksi baris pembayaran (voucher/poin tidak lewat sini, lihat ubahPembayaran)
            'metode' => DB::select("SELECT id, name, type FROM payment_methods WHERE is_active = 1 AND type NOT IN ('voucher', 'point') AND (NOT EXISTS (SELECT 1 FROM payment_method_branches x WHERE x.payment_method_id = payment_methods.id) OR EXISTS (SELECT 1 FROM payment_method_branches x WHERE x.payment_method_id = payment_methods.id AND x.branch_id = ?)) ORDER BY FIELD(type, 'cash', 'qris', 'edc', 'transfer'), name", [$s->branch_id]),
            'riwayat' => $riwayat, 'vouchers' => $kodeJual, 'waVoucher' => ['url' => $waSemua, 'jumlah' => count($aktif)],
            'pengajuan' => $pengajuan ? end($pengajuan) : null,   // pengajuan terakhir menentukan tombol di layar
        ]);
    }

    // Koreksi komisi satu baris faktur: ganti terapis dan/atau nilai komisi bila salah input. Alasan wajib, tercatat di audit.
    // Hanya faktur selesai; CS hanya cabangnya. Hasilnya menjadi snapshot baru, bukan dihitung ulang dari aturan.
    public function koreksiKomisi(Request $request, int $id, int $item)
    {
        $d = $request->validate(['therapist_id' => 'nullable|integer', 'commission_amount' => 'required|integer|min:0|max:100000000', 'reason' => 'required|string|min:3|max:255']);
        $u = $request->user();

        DB::transaction(function () use ($id, $item, $d, $u) {
            $s = DB::selectOne('SELECT id, branch_id, status, origin, invoice_no FROM sales WHERE id = ? FOR UPDATE', [$id]);
            abort_unless($s && ($u->role !== 'cs' || (int) $s->branch_id === (int) $u->branch_id), 404);
            if ($s->origin === 'zenwel') {
                throw ValidationException::withMessages(['commission_amount' => 'Faktur riwayat Zenwel tidak bisa dikoreksi.']);
            }
            if ($s->status !== 'completed') {
                throw ValidationException::withMessages(['commission_amount' => 'Faktur void tidak bisa dikoreksi.']);
            }
            $i = DB::selectOne("SELECT id, item_name, therapist_id, commission_amount FROM sale_items WHERE id = ? AND sale_id = ? AND item_type <> 'voucher'", [$item, $id]);
            abort_unless($i, 404);

            $terapis = $d['therapist_id'] ?? null;
            if ($terapis && ! DB::selectOne("SELECT 1 AS x FROM therapists WHERE id = ? AND branch_id = ? AND category = 'terapis'", [$terapis, $s->branch_id])) {
                throw ValidationException::withMessages(['therapist_id' => 'Terapis harus dari cabang faktur ini.']);
            }
            if ($d['commission_amount'] > 0 && ! $terapis) {
                throw ValidationException::withMessages(['therapist_id' => 'Pilih terapis untuk baris yang berkomisi.']);
            }
            if ((int) $i->therapist_id === (int) $terapis && (int) $i->commission_amount === (int) $d['commission_amount']) {
                throw ValidationException::withMessages(['commission_amount' => 'Tidak ada yang berubah.']);
            }
            if ($terapis) {
                $this->bukanTambahan($item, (int) $terapis);
            }

            DB::update('UPDATE sale_items SET therapist_id = ?, commission_amount = ?, commission_corrected = 1 WHERE id = ?', [$terapis, $d['commission_amount'], $item]);
            Audit::catat($u->id, 'komisi.koreksi', 'sale_items', $item, ['terapis' => $i->therapist_id, 'komisi' => (int) $i->commission_amount], ['terapis' => $terapis, 'komisi' => (int) $d['commission_amount'], 'invoice' => $s->invoice_no, 'item' => $i->item_name, 'alasan' => trim($d['reason'])]);
        });

        return back();
    }

    // Satu terapis tidak boleh jadi utama sekaligus tambahan di baris yang sama (komisinya terhitung dua kali)
    private function bukanTambahan(int $item, int $terapis): void
    {
        if (DB::selectOne('SELECT 1 AS x FROM sale_item_therapists WHERE sale_item_id = ? AND therapist_id = ?', [$item, $terapis])) {
            throw ValidationException::withMessages(['therapist_id' => 'Terapis ini sudah tercatat sebagai terapis tambahan di treatment ini.']);
        }
    }

    // Faktur selesai yang boleh dikoreksi: cabang sendiri untuk CS, bukan Zenwel, bukan void. Dikunci FOR UPDATE.
    private function bisaDikoreksi(Request $request, int $id, string $kolom): object
    {
        $u = $request->user();
        $s = DB::selectOne('SELECT * FROM sales WHERE id = ? FOR UPDATE', [$id]);
        abort_unless($s && ($u->role !== 'cs' || (int) $s->branch_id === (int) $u->branch_id), 404);
        if ($s->origin === 'zenwel') {
            throw ValidationException::withMessages([$kolom => 'Faktur riwayat Zenwel tidak bisa dikoreksi.']);
        }
        if ($s->status !== 'completed') {
            throw ValidationException::withMessages([$kolom => 'Faktur void tidak bisa dikoreksi.']);
        }

        return $s;
    }

    // Ganti terapis satu treatment di faktur selesai (CS juga). Nilai komisi tetap, penerimanya pindah ke terapis baru;
    // terapis di agenda yang tertaut ikut berganti. Nilai komisi hanya diubah Admin lewat Koreksi komisi.
    public function gantiTerapis(Request $request, int $id, int $item)
    {
        $d = $request->validate(['therapist_id' => 'required|integer', 'reason' => 'required|string|min:3|max:255']);

        DB::transaction(function () use ($request, $id, $item, $d) {
            $s = $this->bisaDikoreksi($request, $id, 'therapist_id');
            $i = DB::selectOne("SELECT i.id, i.item_id, i.item_name, i.therapist_id, t.name AS terapis FROM sale_items i LEFT JOIN therapists t ON t.id = i.therapist_id WHERE i.id = ? AND i.sale_id = ? AND i.item_type = 'service'", [$item, $id]);
            abort_unless($i, 404);
            $baru = DB::selectOne("SELECT id, name FROM therapists WHERE id = ? AND branch_id = ? AND is_active = 1 AND category = 'terapis'", [$d['therapist_id'], $s->branch_id]);
            if (! $baru) {
                throw ValidationException::withMessages(['therapist_id' => 'Terapis harus dari cabang faktur ini.']);
            }
            if ((int) $i->therapist_id === (int) $baru->id) {
                throw ValidationException::withMessages(['therapist_id' => 'Terapis tidak berubah.']);
            }
            $this->bukanTambahan($item, (int) $baru->id);
            DB::update('UPDATE sale_items SET therapist_id = ? WHERE id = ?', [$baru->id, $item]);
            if ($s->appointment_id) {
                DB::update('UPDATE appointment_items SET therapist_id = ? WHERE appointment_id = ? AND variant_id = ? AND therapist_id <=> ? ORDER BY start_at, id LIMIT 1', [$baru->id, $s->appointment_id, $i->item_id, $i->therapist_id]);
            }
            Audit::catat($request->user()->id, 'penjualan.ganti_terapis', 'sale_items', $item, ['terapis' => $i->terapis], ['terapis' => $baru->name, 'invoice' => $s->invoice_no, 'item' => $i->item_name, 'alasan' => trim($d['reason'])]);
        });

        return back();
    }

    // Ubah CS bertugas, catatan, dan tanggal/jam transaksi (WIB) faktur selesai. Komisi CS mengikuti sales.cs_id, jadi ikut pindah.
    // Tanggal dikunci kalau pembayaran faktur ini sudah masuk settlement, atau tanggal tujuan sudah di-settle (laporan per tanggal).
    public function ubahInfo(Request $request, int $id)
    {
        $d = $request->validate(['cs_id' => 'required|integer', 'note' => 'nullable|string|max:1000', 'tgl' => 'required|date_format:Y-m-d', 'jam' => 'required|date_format:H:i', 'reason' => 'required|string|min:3|max:255']);

        DB::transaction(function () use ($request, $id, $d) {
            $s = $this->bisaDikoreksi($request, $id, 'reason');
            $cs = DB::selectOne("SELECT id, name FROM therapists WHERE id = ? AND branch_id = ? AND is_active = 1 AND category = 'cs'", [$d['cs_id'], $s->branch_id]);
            if (! $cs) {
                throw ValidationException::withMessages(['cs_id' => 'Pilih CS dari cabang faktur ini.']);
            }
            $note = trim((string) ($d['note'] ?? '')) ?: null;
            $baru = Jadwal::utc($d['tgl'], $d['jam']);
            $lamaJam = Jadwal::wib($s->sold_at)->format('Y-m-d H:i');
            $pindah = "{$d['tgl']} {$d['jam']}" !== $lamaJam;
            if ($pindah) {
                if ($baru > now()->utc()->toDateTimeString()) {
                    throw ValidationException::withMessages(['tgl' => 'Tanggal transaksi tidak boleh di masa depan.']);
                }
                if (DB::selectOne('SELECT 1 AS x FROM sale_payments WHERE sale_id = ? AND settlement_id IS NOT NULL', [$id])) {
                    throw ValidationException::withMessages(['tgl' => 'Pembayaran faktur ini sudah masuk settlement, tanggal tidak bisa diubah.']);
                }
                if (DB::selectOne('SELECT 1 AS x FROM settlements WHERE branch_id = ? AND business_date = ?', [$s->branch_id, $d['tgl']])) {
                    throw ValidationException::withMessages(['tgl' => 'Tanggal '.$d['tgl'].' sudah di-settle, faktur tidak bisa dipindah ke tanggal itu.']);
                }
            }
            if ((int) $s->cs_id === (int) $cs->id && $note === $s->note && ! $pindah) {
                throw ValidationException::withMessages(['reason' => 'Tidak ada yang berubah.']);
            }
            DB::update('UPDATE sales SET cs_id = ?, note = ?, sold_at = ? WHERE id = ?', [$cs->id, $note, $pindah ? $baru : $s->sold_at, $id]);
            Audit::catat($request->user()->id, 'penjualan.ubah_info', 'sales', $id,
                ['cs' => DB::table('therapists')->where('id', $s->cs_id)->value('name'), 'catatan' => $s->note, 'tanggal' => $lamaJam],
                ['cs' => $cs->name, 'catatan' => $note, 'tanggal' => "{$d['tgl']} {$d['jam']}", 'invoice' => $s->invoice_no, 'alasan' => trim($d['reason'])]);
        });

        return back();
    }

    // CS (atau Admin) mengajukan void/refund. Satu pengajuan menunggu per faktur; faktur dikunci supaya dua klik tidak membuat dua pengajuan.
    public function ajukan(Request $request, int $id)
    {
        $d = $request->validate(['type' => 'required|in:void,refund', 'reason' => 'required|string|min:5|max:500']);
        $u = $request->user();

        DB::transaction(function () use ($id, $d, $u) {
            $s = DB::selectOne('SELECT id, branch_id, status, origin, invoice_no FROM sales WHERE id = ? FOR UPDATE', [$id]);
            abort_unless($s && ($u->role !== 'cs' || (int) $s->branch_id === (int) $u->branch_id), 404);
            if ($s->origin === 'zenwel') {
                throw ValidationException::withMessages(['type' => 'Faktur riwayat Zenwel tidak bisa di-void atau di-refund.']);
            }
            if ($s->status !== 'completed') {
                throw ValidationException::withMessages(['type' => 'Faktur ini sudah void.']);
            }
            if (DB::selectOne("SELECT 1 AS x FROM sale_requests WHERE sale_id = ? AND status = 'pending'", [$id])) {
                throw ValidationException::withMessages(['type' => 'Sudah ada pengajuan untuk faktur ini yang menunggu persetujuan.']);
            }
            DB::insert('INSERT INTO sale_requests (sale_id, type, reason, requested_by, requested_at) VALUES (?, ?, ?, ?, ?)', [$id, $d['type'], trim($d['reason']), $u->id, now()->toDateTimeString()]);
            Audit::catat($u->id, 'penjualan.ajukan_'.$d['type'], 'sales', $id, null, ['invoice' => $s->invoice_no, 'alasan' => trim($d['reason'])]);
        });

        return back();
    }

    // Ganti customer yang tertaut ke faktur selesai (mis. salah pilih saat transaksi). Poin dan kode voucher yang terbit dari
    // faktur ini ikut pindah ke customer baru; kalau faktur ini yang membuat customer lama jadi member, status member ikut
    // pindah (kecuali customer baru sudah member sendiri). Wajib alasan, tercatat audit. Voucher MILIK ORANG LAIN yang dipakai
    // (bukan diterbitkan) di faktur ini tidak ikut pindah karena tidak terkait identitas pembeli faktur.
    public function ubahCustomer(Request $request, int $id)
    {
        $d = $request->validate(['customer_id' => 'required|integer|exists:customers,id', 'reason' => 'required|string|min:3|max:255']);
        $u = $request->user();

        DB::transaction(function () use ($id, $d, $u) {
            $s = DB::selectOne('SELECT id, branch_id, customer_id, status, origin, invoice_no FROM sales WHERE id = ? FOR UPDATE', [$id]);
            abort_unless($s && ($u->role !== 'cs' || (int) $s->branch_id === (int) $u->branch_id), 404);
            if ($s->origin === 'zenwel') {
                throw ValidationException::withMessages(['customer_id' => 'Faktur riwayat Zenwel tidak bisa dikoreksi.']);
            }
            if ($s->status !== 'completed') {
                throw ValidationException::withMessages(['customer_id' => 'Faktur void tidak bisa dikoreksi.']);
            }
            if ((int) $s->customer_id === (int) $d['customer_id']) {
                throw ValidationException::withMessages(['customer_id' => 'Customer tidak berubah.']);
            }
            $lama = $s->customer_id ? DB::selectOne('SELECT id, name, member_id, member_since, member_sale_id FROM customers WHERE id = ?', [$s->customer_id]) : null;
            $baru = DB::selectOne('SELECT id, name, member_id FROM customers WHERE id = ?', [$d['customer_id']]);

            DB::update('UPDATE sales SET customer_id = ? WHERE id = ?', [$d['customer_id'], $id]);
            DB::update('UPDATE point_ledger SET customer_id = ? WHERE sale_id = ?', [$d['customer_id'], $id]);
            DB::update('UPDATE voucher_codes SET customer_id = ? WHERE sale_id = ?', [$d['customer_id'], $id]);

            if ($lama && (int) $lama->member_sale_id === $id && ! $baru->member_id) {
                DB::update('UPDATE customers SET member_id = NULL, member_since = NULL, member_sale_id = NULL WHERE id = ?', [$lama->id]);
                DB::update('UPDATE customers SET member_id = ?, member_since = ?, member_sale_id = ? WHERE id = ?', [$lama->member_id, $lama->member_since, $id, $d['customer_id']]);
            }

            Audit::catat($u->id, 'penjualan.ubah_customer', 'sales', $id,
                ['customer' => $lama->name ?? 'Umum'],
                ['customer' => $baru->name, 'invoice' => $s->invoice_no, 'alasan' => trim($d['reason'])]);
        });

        return back();
    }

    // Koreksi metode/nominal satu baris pembayaran faktur selesai (mis. salah pilih metode bayar). Baris voucher/poin tidak
    // bisa diedit di sini (efeknya ke saldo/ledger terlalu kompleks untuk koreksi sederhana; void & ulang faktur untuk itu),
    // begitu juga baris yang sudah masuk batch settlement. Total semua baris pembayaran wajib tetap sama dengan total faktur.
    public function ubahPembayaran(Request $request, int $id, int $payment)
    {
        $d = $request->validate(['payment_method_id' => 'required|integer', 'amount' => 'required|integer|min:1|max:999999999', 'reason' => 'required|string|min:3|max:255']);
        $u = $request->user();

        DB::transaction(function () use ($id, $payment, $d, $u) {
            $s = DB::selectOne('SELECT id, branch_id, status, origin, invoice_no, grand_total FROM sales WHERE id = ? FOR UPDATE', [$id]);
            abort_unless($s && ($u->role !== 'cs' || (int) $s->branch_id === (int) $u->branch_id), 404);
            if ($s->origin === 'zenwel') {
                throw ValidationException::withMessages(['amount' => 'Faktur riwayat Zenwel tidak bisa dikoreksi.']);
            }
            if ($s->status !== 'completed') {
                throw ValidationException::withMessages(['amount' => 'Faktur void tidak bisa dikoreksi.']);
            }
            $p = DB::selectOne('SELECT p.*, m.type, m.name FROM sale_payments p JOIN payment_methods m ON m.id = p.payment_method_id WHERE p.id = ? AND p.sale_id = ?', [$payment, $id]);
            abort_unless($p, 404);
            if (in_array($p->type, ['voucher', 'point'], true)) {
                throw ValidationException::withMessages(['amount' => 'Baris voucher/poin tidak bisa diedit di sini.']);
            }
            if ($p->settlement_id) {
                throw ValidationException::withMessages(['amount' => 'Baris ini sudah masuk batch settlement, tidak bisa diedit.']);
            }
            $metodeBaru = DB::selectOne("SELECT id, name, type FROM payment_methods WHERE id = ? AND is_active = 1 AND type NOT IN ('voucher', 'point')", [$d['payment_method_id']]);
            if (! $metodeBaru) {
                throw ValidationException::withMessages(['payment_method_id' => 'Metode bayar tidak valid untuk koreksi ini.']);
            }
            $totalLain = (int) DB::selectOne('SELECT COALESCE(SUM(amount), 0) AS s FROM sale_payments WHERE sale_id = ? AND id <> ?', [$id, $payment])->s;
            if ($totalLain + $d['amount'] !== (int) $s->grand_total) {
                throw ValidationException::withMessages(['amount' => 'Total semua pembayaran harus tetap sama dengan total faktur ('.number_format((float) $s->grand_total, 0, ',', '.').').']);
            }
            if ((int) $p->payment_method_id === (int) $d['payment_method_id'] && (int) $p->amount === (int) $d['amount']) {
                throw ValidationException::withMessages(['amount' => 'Tidak ada yang berubah.']);
            }

            DB::update('UPDATE sale_payments SET payment_method_id = ?, amount = ?, tendered = ? WHERE id = ?',
                [$d['payment_method_id'], $d['amount'], $metodeBaru->type === 'cash' ? $p->tendered : null, $payment]);
            Audit::catat($u->id, 'penjualan.ubah_pembayaran', 'sale_payments', $payment,
                ['metode' => $p->name, 'nominal' => (int) $p->amount],
                ['metode' => $metodeBaru->name, 'nominal' => $d['amount'], 'invoice' => $s->invoice_no, 'alasan' => trim($d['reason'])]);
        });

        return back();
    }
}
