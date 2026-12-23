<?php

namespace App\Http\Controllers;

use App\Support\Agenda;
use App\Support\Audit;
use App\Support\Cabang;
use App\Support\Jadwal;
use App\Support\Komisi;
use App\Support\Nomor;
use App\Support\Stok;
use App\Support\Wa;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

// Agenda (reservasi) per cabang. Waktu di DB UTC; layar dan input WIB (lihat App\Support\Jadwal).
// Layanan dalam satu agenda berurutan (mulai berikutnya = selesai sebelumnya), terapis per layanan.
// Jam selesai awalnya dari durasi; treatment yang molor dikoreksi CS lewat Ubah jam (ubahJam). Pindah hari tetap = batalkan lalu buat ulang.
class AgendaController extends Controller
{
    // Status berikutnya pada tombol maju (Dipesan -> Hadir -> Dikerjakan). "Selesai" TIDAK bisa dimajukan di sini: hanya Kasir yang
    // mengubahnya, saat agenda dibayar (PRD M4: agenda hanya bisa done setelah dibayar).
    private const LANJUT = ['booked' => 'arrived', 'arrived' => 'in_progress'];

    // Agenda dianggap dibayar bila ada faktur lunas yang tertaut (dari kasir langsung maupun dari tombol Bayar di agenda).
    private const DIBAYAR = "EXISTS (SELECT 1 FROM sales sl WHERE sl.appointment_id = a.id AND sl.status = 'completed')";

    // Agenda yang sudah hadir tetapi belum dibayar
    private const BELUM_BAYAR = "a.status IN ('arrived','in_progress') AND NOT EXISTS (SELECT 1 FROM sales sl WHERE sl.appointment_id = a.id AND sl.status = 'completed')";

    public function index(Request $request)
    {
        [$branches, $cabang] = Cabang::pilih($request);
        $tgl = $this->tanggal((string) $request->query('tgl'));
        [$dari, $sampai] = Jadwal::rentang($tgl);
        $besok = Carbon::parse($tgl)->addDay()->toDateString();
        $hari = Carbon::parse($tgl, Jadwal::TZ);
        $namaCabang = collect($branches)->firstWhere('id', $cabang)->name ?? '';

        // jam hari itu: jadwal per tanggal (kerja/libur/cuti) menimpa jadwal mingguan
        $terapis = array_map(fn ($t) => [
            'id' => $t->id, 'name' => $t->name, 'aktif' => (bool) $t->is_active,
            'tipe' => $t->kind ?? ($t->start_time ? 'kerja' : 'libur'), 'alasan' => $t->reason,
            'mulai' => ($m = $t->kind ? $t->l_mulai : $t->start_time) ? $this->menit($m) : null, 'selesai' => ($s = $t->kind ? $t->l_selesai : $t->end_time) ? $this->menit($s) : null,
        ], DB::select('SELECT t.id, t.name, t.is_active, s.start_time, s.end_time, l.kind, l.reason, l.start_time AS l_mulai, l.end_time AS l_selesai FROM therapists t
            LEFT JOIN therapist_schedules s ON s.therapist_id = t.id AND s.weekday = ?
            LEFT JOIN therapist_leaves l ON l.therapist_id = t.id AND l.date = ?
            WHERE t.branch_id = ? AND t.category = \'terapis\' AND (t.is_active = 1 OR EXISTS (SELECT 1 FROM appointment_items i JOIN appointments ap ON ap.id = i.appointment_id WHERE (i.therapist_id = t.id OR EXISTS (SELECT 1 FROM appointment_item_therapists x WHERE x.item_id = i.id AND x.therapist_id = t.id)) AND ap.status NOT IN (\'cancelled\', \'no_show\') AND i.start_at >= ? AND i.start_at < ?))
            ORDER BY t.name', [$hari->isoWeekday(), $tgl, $cabang, $dari, $sampai]));

        $blok = array_map(fn ($i) => [
            'id' => $i->id, 'agenda' => $i->appointment_id, 'terapis' => $i->therapist_id, 'status' => $i->status, 'customer' => $i->customer,
            'layanan' => $i->service.' '.$i->duration_min, 'bayar' => $this->belumBayar($i->status) && ! $i->dibayar, 'dibayar' => (bool) $i->dibayar,
            's' => $this->menitUtc($i->start_at), 'e' => $this->menitUtc($i->end_at),
        ], DB::select('SELECT i.id, i.appointment_id, p.therapist_id, i.start_at, i.end_at, a.status, c.name AS customer, s.name AS service, v.duration_min, '.self::DIBAYAR.' AS dibayar
            FROM appointment_items i JOIN appointments a ON a.id = i.appointment_id JOIN customers c ON c.id = a.customer_id
            JOIN LATERAL (SELECT i.therapist_id UNION ALL SELECT x.therapist_id FROM appointment_item_therapists x WHERE x.item_id = i.id) p ON TRUE
            JOIN service_variants v ON v.id = i.variant_id JOIN services s ON s.id = v.service_id
            WHERE a.branch_id = ? AND a.status NOT IN (\'cancelled\', \'no_show\') AND i.start_at >= ? AND i.start_at < ? ORDER BY i.start_at', [$cabang, $dari, $sampai]));

        $awal = array_filter([...array_column($terapis, 'mulai'), ...array_column($blok, 's')], 'is_int');
        $akhir = array_filter([...array_column($terapis, 'selesai'), ...array_column($blok, 'e')], 'is_int');

        [$bDari, $bSampai] = Jadwal::rentang($besok);

        $selected = ($id = (int) $request->query('buka')) ? $this->detail($id, $cabang, $namaCabang) : null;
        $ubah = in_array($request->user()->role, config('permissions.abilities.agenda_ubah'), true);

        return Inertia::render('Agenda/Index', [
            'branches' => $branches, 'cabang' => $cabang, 'cabangNama' => $namaCabang, 'tgl' => $tgl, 'today' => Jadwal::hariIni(),
            'terapis' => $terapis, 'blok' => $blok,
            'rentang' => ['dari' => $awal ? intdiv(min($awal), 60) * 60 : 9 * 60, 'sampai' => $akhir ? (int) ceil(max($akhir) / 60) * 60 : 18 * 60],
            'jumlah' => (int) DB::selectOne("SELECT COUNT(*) AS n FROM appointments WHERE branch_id = ? AND start_at >= ? AND start_at < ? AND status NOT IN ('cancelled','no_show')", [$cabang, $dari, $sampai])->n,
            'belumBayar' => array_map(fn ($a) => $this->baris($a), $this->ringkas('a.branch_id = ? AND a.start_at >= ? AND a.start_at < ? AND '.self::BELUM_BAYAR, [$cabang, $dari, $sampai])),
            'besok' => ['tgl' => $besok, 'rows' => array_map(fn ($a) => $this->baris($a, 'pengingat', $namaCabang), $this->gabungPelanggan($this->ringkas("a.branch_id = ? AND a.start_at >= ? AND a.start_at < ? AND a.status = 'booked'", [$cabang, $bDari, $bSampai])))],
            'selected' => $selected,
            'form' => $ubah ? $this->formData($cabang, $request) : null,
        ]);
    }

    // JSON: status tiap layanan (tersedia / sibuk / libur / cuti / luar_jam) + jam hasil susunan, dipakai form agenda baru.
    public function cek(Request $request)
    {
        [, $cabang] = Cabang::pilih($request);
        $d = $request->validate([
            'tgl' => 'required|date_format:Y-m-d', 'jam' => 'required|date_format:H:i', 'selesai' => 'nullable|date_format:H:i', 'kecuali' => 'nullable|integer',
            'items' => 'required|array|max:8', 'items.*.variant_id' => 'required|integer', 'items.*.therapist_id' => 'required|integer',
            'items.*.mulai' => 'nullable|date_format:H:i', 'items.*.selesai' => 'nullable|date_format:H:i',
            'items.*.tambahan' => 'nullable|array|max:5', 'items.*.tambahan.*' => 'integer',
        ]);
        $rows = Agenda::susun($cabang, Jadwal::utc($d['tgl'], $d['jam']), $d['items'], $d['kecuali'] ?? null);
        try {
            $rows = Agenda::selesai($rows, $d['selesai'] ?? null, $d['kecuali'] ?? null);
        } catch (ValidationException) {
            // jam selesai belum masuk akal (masih diisi): pratinjau tetap dari durasi, pesannya muncul saat simpan
        }
        $nama = DB::table('therapists')->whereIn('id', array_column($rows, 'siapa'))->pluck('name', 'id');

        // nama = terapis penyebab status (bisa terapis tambahan), dipakai pesan di form
        return array_map(fn ($r) => ['status' => $r['status'], 'nama' => $nama[$r['siapa']] ?? null, 'start' => $this->jam($r['start']), 'end' => $this->jam($r['end'])], $rows);
    }

    public function store(Request $request)
    {
        $cs = $request->user()->role === 'cs';
        $d = $request->validate([
            'customer_id' => 'required|exists:customers,id',
            'branch_id' => $cs ? 'nullable' : 'required|exists:branches,id',
            'tgl' => 'required|date_format:Y-m-d', 'jam' => 'required|date_format:H:i', 'selesai' => 'nullable|date_format:H:i',   // selesai kosong = dari durasi
            'source' => 'required|in:walk_in,phone,wa,other', 'notes' => 'nullable|string|max:500',
            ...$this->aturanItems(),
        ]);
        $cabang = $cs ? (int) $request->user()->branch_id : (int) $d['branch_id'];

        $id = DB::transaction(function () use ($d, $cabang, $request) {
            Jadwal::kunci(Agenda::terapisSemua($d['items']));
            $rows = Agenda::selesai(Agenda::susun($cabang, Jadwal::utc($d['tgl'], $d['jam']), $d['items']), $d['selesai'] ?? null);
            Agenda::tolakSibuk($rows);

            $kode = DB::selectOne('SELECT code FROM branches WHERE id = ?', [$cabang])->code;
            DB::insert('INSERT INTO appointments (number, branch_id, customer_id, start_at, status, source, notes, created_by, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())', [
                Nomor::buat('AG-'.$kode.'-'.now(Jadwal::TZ)->format('ymd')), $cabang, $d['customer_id'], min(array_column($rows, 'start')), 'booked', $d['source'], trim((string) ($d['notes'] ?? '')) ?: null, $request->user()->id,
            ]);
            $id = (int) DB::getPdo()->lastInsertId();
            Cabang::daftar((int) $d['customer_id'], $cabang);
            Agenda::simpanItems($id, $rows);
            Agenda::catat($id, 'booked', $request->user()->id);

            return $id;
        });

        return redirect("/agenda?cabang=$cabang&tgl={$d['tgl']}&buka=$id");
    }

    // Tombol maju: Dipesan -> Hadir -> Dikerjakan
    public function maju(Request $request, int $id)
    {
        $a = $this->milik($request, $id);
        $next = self::LANJUT[$a->status] ?? null;
        if ($a->status === 'in_progress' && $this->dibayar($id)) {
            $next = 'done';   // sudah dibayar dari kasir: tidak ada pembayaran lagi yang menutupnya
        }
        abort_unless($next, 422, 'Status agenda ini sudah berubah (mungkin sudah diproses). Tekan F5 untuk melihat status terbaru.');
        // bahan[itemId] = daftar product_id (satu per kelompok bahan pilihan), diisi dari pop-up Mulai dikerjakan
        $d = $request->validate(['bahan' => 'nullable|array', 'bahan.*' => 'nullable', 'bahan.*.*' => 'nullable|integer']);
        // per layanan: daftar product_id (satu per kelompok bahan); satu angka = format lama, tetap diterima
        $d['bahan'] = array_map(fn ($v) => array_values(array_filter(array_map('intval', (array) $v))), $d['bahan'] ?? []);

        DB::transaction(function () use ($request, $a, $id, $next, $d) {
            // Mulai dikerjakan: tiap kelompok bahan pilihan (2+ produk) wajib sudah punya bahan (dikirim bersama klik ini atau sudah diisi sebelumnya)
            if ($next === 'in_progress') {
                $sale = DB::selectOne("SELECT id, invoice_no, branch_id FROM sales WHERE appointment_id = ? AND status = 'completed'", [$id]);
                foreach (DB::select('SELECT i.id, i.variant_id, i.options, v.service_id FROM appointment_items i JOIN service_variants v ON v.id = i.variant_id WHERE i.appointment_id = ? FOR UPDATE', [$id]) as $r) {
                    $ada = array_column(json_decode($r->options ?? '[]', true), 'product_id');
                    if (isset($d['bahan'][$r->id])) {
                        $baru = Agenda::opsi((int) $r->service_id, array_map(fn ($p) => ['product_id' => $p], $d['bahan'][$r->id]), 0);
                        $this->gantiBahan($request->user()->id, $sale, (int) $r->service_id, (int) $r->variant_id, (int) $r->id, $ada, array_column($baru, 'product_id'));
                        $ada = array_column($baru, 'product_id');
                    }
                    abort_if(count($ada) < Agenda::kelompokButuhPilihan((int) $r->service_id), 422, 'Pilih bahan treatment dulu sebelum mulai dikerjakan.');
                }
            }

            // WHERE status = lama: klik ganda atau dua CS sekaligus tidak melompati status
            if (DB::update('UPDATE appointments SET status = ?, updated_at = NOW() WHERE id = ? AND status = ?', [$next, $id, $a->status])) {
                Agenda::catat($id, $next, $request->user()->id);
            }
        });

        return back();
    }

    // Ganti bahan satu layanan (bisa beberapa kelompok sekaligus). Sudah dibayar ($sale terisi): stok bahan yang dilepas
    // kembali, bahan baru terpotong, tercatat ke faktur yang sama. Belum dibayar: cukup simpan, stoknya terpotong saat
    // dibayar. Mengembalikan false bila bahannya persis sama (tidak peduli urutan).
    private function gantiBahan(int $user, ?object $sale, int $service, int $variant, int $item, array $dari, array $ke): bool
    {
        sort($dari);
        sort($ke);
        if ($dari === $ke) {
            return false;
        }
        if ($sale) {
            $nama = DB::selectOne('SELECT s.name, v.duration_min FROM service_variants v JOIN services s ON s.id = v.service_id WHERE v.id = ?', [$variant]);
            $ket = "{$sale->invoice_no}: {$nama->name} {$nama->duration_min} menit (bahan diubah di agenda)";
            $pindah = [...array_map(fn ($p) => [$p, 1], array_diff($dari, $ke)), ...array_map(fn ($p) => [$p, -1], array_diff($ke, $dari))];
            foreach ($pindah as [$pid, $arah]) {
                if ($m = DB::selectOne('SELECT qty FROM service_materials WHERE service_id = ? AND product_id = ? AND is_choice = 1', [$service, $pid])) {
                    Stok::ubah($pid, (int) $sale->branch_id, 'usage', $arah * $m->qty, $user, $ket, null, (int) $sale->id);
                }
            }
        }
        DB::update('UPDATE appointment_items SET options = ? WHERE id = ?', [$ke ? json_encode(array_map(fn ($p) => ['product_id' => $p], $ke)) : null, $item]);
        Audit::catat($user, 'agenda.bahan', 'appointment_items', $item, ['product_id' => $dari ?: null], ['product_id' => $ke ?: null]);

        return true;
    }

    // Hapus agenda permanen, apa pun statusnya / riwayatnya. Faktur yang tertaut TIDAK ikut terhapus: tautannya dilepas,
    // jadi omzet, stok, dan komisi tetap. Isi agenda lama disimpan di audit.
    public function hapus(Request $request, int $id)
    {
        $a = $this->milik($request, $id);

        DB::transaction(function () use ($request, $a, $id) {
            $items = DB::select('SELECT variant_id, therapist_id, start_at, end_at, options FROM appointment_items WHERE appointment_id = ?', [$id]);
            DB::update('UPDATE sales SET appointment_id = NULL WHERE appointment_id = ?', [$id]);
            DB::delete('DELETE FROM appointments WHERE id = ?', [$id]);   // baris layanan & log ikut terhapus (cascade)
            Audit::catat($request->user()->id, 'agenda.hapus', 'appointments', $id, ['number' => $a->number, 'status' => $a->status, 'customer_id' => (int) $a->customer_id, 'start_at' => $a->start_at, 'items' => $items], null);
        });

        return redirect("/agenda?cabang={$a->branch_id}&tgl=".Jadwal::wib($a->start_at)->toDateString());
    }

    // Batal (booked/arrived): cukup konfirmasi Ya/Tidak, tanpa alasan
    public function batal(Request $request, int $id)
    {
        $a = $this->milik($request, $id);
        abort_unless(in_array($a->status, ['booked', 'arrived'], true), 422, 'Agenda dengan status ini tidak bisa dibatalkan.');
        abort_if($this->dibayar($id), 422, 'Agenda ini sudah dibayar. Void fakturnya dulu bila memang dibatalkan.');

        DB::transaction(function () use ($a, $id, $request) {
            if (DB::update("UPDATE appointments SET status = 'cancelled', cancelled_by = ?, updated_at = NOW() WHERE id = ? AND status = ?", [$request->user()->id, $id, $a->status])) {
                Agenda::catat($id, 'cancelled', $request->user()->id);
                Audit::catat($request->user()->id, 'agenda.cancelled', 'appointments', $id, ['status' => $a->status], ['status' => 'cancelled']);
            }
        });

        return back();
    }

    // Ubah satu layanan. Belum dibayar: treatment/durasi/bahan, jam layanan berikutnya ikut bergeser.
    // Sudah dibayar (booking lunas dari kasir): hanya bahan; stok bahan lama dikembalikan, bahan baru dipotong, tercatat ke faktur yang sama.
    public function ubahLayanan(Request $request, int $id, int $item)
    {
        $a = $this->milik($request, $id);
        abort_unless(in_array($a->status, ['booked', 'arrived', 'in_progress'], true), 422, 'Agenda ini sudah ditutup.');
        $d = $request->validate(['variant_id' => 'required|integer', 'options' => 'nullable|array', 'options.*.product_id' => 'required|integer']);

        DB::transaction(function () use ($request, $a, $id, $item, $d) {
            $rows = DB::select('SELECT i.id, i.variant_id, i.package_item_id, i.therapist_id, i.options, i.start_at, i.end_at, v.duration_min FROM appointment_items i JOIN service_variants v ON v.id = i.variant_id WHERE i.appointment_id = ? ORDER BY i.start_at, i.id FOR UPDATE', [$id]);
            $lama = collect($rows)->firstWhere('id', $item);
            abort_unless($lama, 404);
            $sale = DB::selectOne("SELECT id, invoice_no, branch_id FROM sales WHERE appointment_id = ? AND status = 'completed'", [$id]);

            if ($sale) {
                abort_if((int) $d['variant_id'] !== (int) $lama->variant_id, 422, 'Agenda ini sudah dibayar, treatment tidak bisa diganti. Yang bisa diubah hanya bahan.');
                $service = (int) DB::selectOne('SELECT service_id FROM service_variants WHERE id = ?', [$lama->variant_id])->service_id;
                $baru = Agenda::opsi($service, $d['options'] ?? [], 0);
                $this->gantiBahan($request->user()->id, $sale, $service, (int) $lama->variant_id, $item, array_column(json_decode($lama->options ?? '[]', true), 'product_id'), array_column($baru, 'product_id'));

                return;
            }

            // belum dibayar: susun ulang dari jam mulai agenda; layanan yang menyambung ikut bergeser, jam kustom tetap
            $items = Agenda::itemsDariBaris($rows);
            foreach ($rows as $n => $r) {
                if ((int) $r->id === $item) {
                    $ganti = (int) $d['variant_id'] !== (int) $r->variant_id;
                    $items[$n] = [...$items[$n], 'variant_id' => (int) $d['variant_id'], 'options' => $d['options'] ?? [], 'package_item_id' => $ganti ? null : $r->package_item_id, 'selesai' => $ganti ? null : $items[$n]['selesai']];
                }
            }
            Jadwal::kunci(Agenda::terapisSemua($items));
            $susun = Agenda::susun((int) $a->branch_id, $rows[0]->start_at, $items, $id);
            Agenda::tolakSibuk($susun);
            DB::delete('DELETE FROM appointment_items WHERE appointment_id = ?', [$id]);
            Agenda::simpanItems($id, $susun);
            Audit::catat($request->user()->id, 'agenda.ubah_layanan', 'appointments', $id, ['variant_id' => (int) $lama->variant_id, 'options' => $lama->options], ['variant_id' => (int) $d['variant_id'], 'options' => $d['options'] ?? []]);
        });

        return back();
    }

    // Hapus satu layanan dari agenda yang belum dibayar. Layanan terakhir tidak bisa dihapus (batalkan agendanya).
    // Jam layanan lain TIDAK bergeser: jadwal terapis tidak berubah diam-diam, celahnya dirapatkan CS lewat Ubah jam.
    public function hapusLayanan(Request $request, int $id, int $item)
    {
        $a = $this->milik($request, $id);
        abort_unless(in_array($a->status, ['booked', 'arrived', 'in_progress'], true), 422, 'Agenda ini sudah ditutup.');
        abort_if($this->dibayar($id), 422, 'Agenda ini sudah dibayar, layanan tidak bisa dihapus.');

        DB::transaction(function () use ($request, $id, $item) {
            $rows = DB::select('SELECT id, variant_id, therapist_id, start_at, end_at FROM appointment_items WHERE appointment_id = ? FOR UPDATE', [$id]);
            $lama = collect($rows)->firstWhere('id', $item);
            abort_unless($lama, 404);
            abort_if(count($rows) < 2, 422, 'Ini layanan terakhir. Batalkan agendanya bila memang tidak jadi.');
            DB::delete('DELETE FROM appointment_items WHERE id = ?', [$item]);
            DB::update('UPDATE appointments SET start_at = (SELECT MIN(start_at) FROM appointment_items WHERE appointment_id = ?), updated_at = NOW() WHERE id = ?', [$id, $id]);
            Audit::catat($request->user()->id, 'agenda.hapus_layanan', 'appointment_items', $item, ['variant_id' => (int) $lama->variant_id, 'therapist_id' => (int) $lama->therapist_id, 'start_at' => $lama->start_at, 'end_at' => $lama->end_at], null);
        });

        return back();
    }

    // Isi paket tidak bisa diedit/dihapus satu per satu (harganya saling terkait): hapus selalu seluruh isi paket ini sekaligus.
    public function hapusPaket(Request $request, int $id, int $paket)
    {
        $a = $this->milik($request, $id);
        abort_unless(in_array($a->status, ['booked', 'arrived', 'in_progress'], true), 422, 'Agenda ini sudah ditutup.');
        abort_if($this->dibayar($id), 422, 'Agenda ini sudah dibayar, layanan tidak bisa dihapus.');

        DB::transaction(function () use ($request, $id, $paket) {
            $rows = DB::select('SELECT i.id, i.variant_id, i.therapist_id, i.start_at, i.end_at FROM appointment_items i
                JOIN service_package_items pk ON pk.id = i.package_item_id WHERE i.appointment_id = ? AND pk.package_id = ? FOR UPDATE', [$id, $paket]);
            abort_unless($rows, 404);
            $total = (int) DB::selectOne('SELECT COUNT(*) AS n FROM appointment_items WHERE appointment_id = ?', [$id])->n;
            abort_if($total <= count($rows), 422, 'Ini satu-satunya layanan. Batalkan agendanya bila memang tidak jadi.');
            DB::delete('DELETE FROM appointment_items WHERE id IN ('.implode(',', array_fill(0, count($rows), '?')).')', array_column($rows, 'id'));
            DB::update('UPDATE appointments SET start_at = (SELECT MIN(start_at) FROM appointment_items WHERE appointment_id = ?), updated_at = NOW() WHERE id = ?', [$id, $id]);
            foreach ($rows as $r) {
                Audit::catat($request->user()->id, 'agenda.hapus_layanan', 'appointment_items', $r->id, ['variant_id' => (int) $r->variant_id, 'therapist_id' => (int) $r->therapist_id, 'start_at' => $r->start_at, 'end_at' => $r->end_at], null);
            }
        });

        return back();
    }

    // Ubah jam mulai/selesai satu layanan (treatment molor dari durasi). Layanan sesudahnya di agenda ini ikut bergeser dengan
    // lamanya masing-masing tetap. Bentrok terapis TIDAK memblokir (molor sudah terjadi): ditampilkan sebagai peringatan di detail.
    // Boleh selama agenda tidak batal, termasuk sesudah dibayar/selesai; harga, komisi, dan stok tidak berubah.
    public function ubahJam(Request $request, int $id, int $item)
    {
        $a = $this->milik($request, $id);
        abort_if(in_array($a->status, ['cancelled', 'no_show'], true), 422, 'Agenda ini sudah dibatalkan.');
        abort_if($a->origin === 'zenwel' && $a->status === 'done', 422, 'Agenda riwayat Zenwel yang sudah selesai tidak bisa diubah.');
        $d = $request->validate(['mulai' => 'required|date_format:H:i', 'selesai' => 'required|date_format:H:i|after:mulai'], ['selesai.after' => 'Jam selesai harus sesudah jam mulai.']);

        DB::transaction(function () use ($request, $id, $item, $d) {
            $rows = DB::select('SELECT id, therapist_id, start_at, end_at FROM appointment_items WHERE appointment_id = ? ORDER BY start_at, id FOR UPDATE', [$id]);
            $k = collect($rows)->search(fn ($r) => (int) $r->id === $item);
            abort_if($k === false, 404);
            $tgl = Jadwal::wib($rows[$k]->start_at)->toDateString();
            $t = Carbon::parse(Jadwal::utc($tgl, $d['selesai']), 'UTC');
            $baru = [$item => [Jadwal::utc($tgl, $d['mulai']), $t->toDateTimeString()]];
            // hanya layanan yang menyambung (mulai = selesai sebelumnya) ikut bergeser; yang berjam sendiri (mis. paralel) tetap
            $ujung = $rows[$k]->end_at;
            foreach (array_slice($rows, $k + 1) as $r) {
                if ($r->start_at !== $ujung) {
                    continue;
                }
                $ujung = $r->end_at;
                $mulai = $t->toDateTimeString();
                $t = $t->copy()->addSeconds((int) Carbon::parse($r->start_at)->diffInSeconds(Carbon::parse($r->end_at)));
                $baru[$r->id] = [$mulai, $t->toDateTimeString()];
            }
            foreach ($baru as $iid => [$s, $e]) {
                DB::update('UPDATE appointment_items SET start_at = ?, end_at = ? WHERE id = ?', [$s, $e, $iid]);
            }
            DB::update('UPDATE appointments SET start_at = (SELECT MIN(start_at) FROM appointment_items WHERE appointment_id = ?), updated_at = NOW() WHERE id = ?', [$id, $id]);
            Audit::catat($request->user()->id, 'agenda.ubah_jam', 'appointment_items', $item, ['start_at' => $rows[$k]->start_at, 'end_at' => $rows[$k]->end_at], ['start_at' => $baru[$item][0], 'end_at' => $baru[$item][1], 'ikut_geser' => count($baru) - 1]);
        });

        return back();
    }

    // Ganti terapis satu layanan selama agenda belum ditutup (termasuk yang sedang dikerjakan atau sudah dibayar).
    // Bentrok jam terapis baru memblokir; libur / luar jam hanya peringatan, sama seperti agenda baru.
    // Sudah dibayar: terapis di baris faktur ikut berganti. Tukar orang dengan jumlah sama: nilai komisi terapis utama tetap.
    // Jumlah terapis berubah: komisi semua dibagi ulang, kecuali komisi utama yang sudah dikoreksi Admin.
    public function gantiTerapis(Request $request, int $id, int $item)
    {
        $a = $this->milik($request, $id);
        abort_unless(in_array($a->status, ['booked', 'arrived', 'in_progress'], true), 422, 'Agenda ini sudah ditutup.');
        $d = $request->validate(['therapist_id' => 'required|integer', 'tambahan' => 'nullable|array|max:5', 'tambahan.*' => 'integer']);
        $baru = (int) $d['therapist_id'];
        $tambah = array_values(array_diff(array_unique(array_map('intval', $d['tambahan'] ?? [])), [$baru]));
        sort($tambah);

        DB::transaction(function () use ($request, $a, $id, $item, $baru, $tambah) {
            Jadwal::kunci([$baru, ...$tambah]);
            $i = DB::selectOne('SELECT id, variant_id, therapist_id, start_at, end_at FROM appointment_items WHERE id = ? AND appointment_id = ? FOR UPDATE', [$item, $id]);
            abort_unless($i, 404);
            $lamaTb = Agenda::tambahan([$item])[$item] ?? [];
            if ((int) $i->therapist_id === $baru && $lamaTb === $tambah) {
                return;
            }
            // hanya terapis yang baru masuk layanan ini yang dicek; yang sudah memegangnya tidak dihitung bentrok dengan dirinya
            foreach (array_diff([$baru, ...$tambah], [(int) $i->therapist_id, ...$lamaTb]) as $tid) {
                $t = DB::selectOne("SELECT name FROM therapists WHERE id = ? AND branch_id = ? AND is_active = 1 AND category = 'terapis'", [$tid, $a->branch_id]);
                if (! $t) {
                    throw ValidationException::withMessages(['therapist_id' => 'Terapis tidak ditemukan di cabang ini.']);
                }
                if (Jadwal::status($tid, $i->start_at, $i->end_at, $id) === 'sibuk') {
                    throw ValidationException::withMessages(['therapist_id' => "{$t->name} sudah punya agenda pada jam itu. Pilih terapis lain."]);
                }
            }
            DB::update('UPDATE appointment_items SET therapist_id = ? WHERE id = ?', [$baru, $item]);
            DB::delete('DELETE FROM appointment_item_therapists WHERE item_id = ?', [$item]);
            foreach ($tambah as $tid) {
                DB::insert('INSERT INTO appointment_item_therapists (item_id, therapist_id) VALUES (?, ?)', [$item, $tid]);
            }
            $si = DB::selectOne("SELECT i.id, i.qty, i.net_amount FROM sale_items i JOIN sales s ON s.id = i.sale_id WHERE s.appointment_id = ? AND s.status = 'completed' AND i.item_type = 'service' AND i.item_id = ? AND i.therapist_id <=> ? ORDER BY i.id LIMIT 1", [$id, $i->variant_id, $i->therapist_id]);
            if ($si) {
                $hitung = fn (int $tid) => Komisi::hitung('service', (int) $i->variant_id, $tid, (int) $si->qty, (int) $si->net_amount, 1 + count($tambah));
                DB::update('UPDATE sale_items SET therapist_id = ? WHERE id = ?', [$baru, $si->id]);
                $bagiBerubah = count($tambah) !== count($lamaTb);
                if ($bagiBerubah) {
                    [$k, $l] = $hitung($baru);
                    DB::update('UPDATE sale_items SET commission_amount = ?, commission_label = ? WHERE id = ? AND commission_corrected = 0', [$k, $l, $si->id]);
                }
                // jumlah berubah: semua terapis tambahan dihitung ulang; jumlah sama: hanya yang dilepas dibuang, yang baru dihitung
                DB::table('sale_item_therapists')->where('sale_item_id', $si->id)->when(! $bagiBerubah, fn ($q) => $q->whereNotIn('therapist_id', $tambah))->delete();
                $ada = DB::table('sale_item_therapists')->where('sale_item_id', $si->id)->pluck('therapist_id')->map(fn ($x) => (int) $x)->all();
                foreach (array_diff($tambah, $ada) as $tid) {
                    [$k, $l] = $hitung($tid);
                    DB::insert('INSERT INTO sale_item_therapists (sale_item_id, therapist_id, commission_amount, commission_label) VALUES (?, ?, ?, ?)', [$si->id, $tid, $k, $l]);
                }
            }
            Audit::catat($request->user()->id, 'agenda.ganti_terapis', 'appointment_items', $item, ['therapist_id' => (int) $i->therapist_id, 'tambahan' => $lamaTb], ['therapist_id' => $baru, 'tambahan' => $tambah]);
        });

        return back();
    }

    // Ganti customer agenda yang salah pilih. Hanya selama masih terbuka dan BELUM dibayar (setelah dibayar customer ada di faktur, ubah lewat faktur).
    // WA konfirmasi/pengingat dianggap belum terkirim karena nomor tujuannya berganti.
    public function gantiCustomer(Request $request, int $id)
    {
        $a = $this->milik($request, $id);
        abort_unless(in_array($a->status, ['booked', 'arrived', 'in_progress'], true), 422, 'Agenda ini sudah ditutup.');
        $baru = (int) $request->validate(['customer_id' => 'required|integer|exists:customers,id'])['customer_id'];

        DB::transaction(function () use ($request, $a, $id, $baru) {
            DB::selectOne('SELECT id FROM appointments WHERE id = ? FOR UPDATE', [$id]);
            if (DB::selectOne("SELECT 1 AS x FROM sales WHERE appointment_id = ? AND status = 'completed'", [$id])) {
                throw ValidationException::withMessages(['customer_id' => 'Agenda sudah dibayar, customer diubah lewat faktur.']);
            }
            if ((int) $a->customer_id === $baru) {
                return;
            }
            DB::update('UPDATE appointments SET customer_id = ?, confirmation_sent_at = NULL, reminder_sent_at = NULL, updated_at = NOW() WHERE id = ?', [$baru, $id]);
            Cabang::daftar($baru, (int) $a->branch_id);
            Audit::catat($request->user()->id, 'agenda.ganti_customer', 'appointments', $id, ['customer_id' => (int) $a->customer_id], ['customer_id' => $baru]);
        });

        return back();
    }

    // Pindah hari dan jam mulai seluruh agenda (Dipesan / Hadir, termasuk yang sudah dibayar dari kasir). Layanan disusun ulang berurutan
    // dari jam baru dengan durasi masing-masing; bentrok terapis memblokir. Harga, bahan, dan faktur tidak berubah.
    // WA konfirmasi/pengingat dianggap belum terkirim lagi karena waktunya berubah.
    public function jadwal(Request $request, int $id)
    {
        $a = $this->milik($request, $id);
        abort_unless(in_array($a->status, ['booked', 'arrived'], true), 422, 'Hari dan jam hanya bisa dipindah untuk agenda Dipesan atau Hadir. Untuk yang sedang dikerjakan, pakai Ubah jam.');
        $d = $request->validate(['tgl' => 'required|date_format:Y-m-d|after_or_equal:'.Jadwal::hariIni(), 'jam' => 'required|date_format:H:i']);

        DB::transaction(function () use ($request, $a, $id, $d) {
            $rows = DB::select('SELECT i.id, i.variant_id, i.package_item_id, i.therapist_id, i.options, i.start_at, i.end_at, v.duration_min FROM appointment_items i JOIN service_variants v ON v.id = i.variant_id WHERE i.appointment_id = ? ORDER BY i.start_at, i.id FOR UPDATE', [$id]);
            abort_unless($rows, 404);
            $baru = Jadwal::utc($d['tgl'], $d['jam']);
            // jam kustom tiap layanan ikut bergeser sama banyak dengan jam mulai agenda
            $items = Agenda::itemsDariBaris($rows, (int) round(Carbon::parse($rows[0]->start_at, 'UTC')->diffInMinutes(Carbon::parse($baru, 'UTC'), false)));
            Jadwal::kunci(Agenda::terapisSemua($items));
            $susun = Agenda::susun((int) $a->branch_id, $baru, $items, $id);
            Agenda::tolakSibuk($susun);
            DB::delete('DELETE FROM appointment_items WHERE appointment_id = ?', [$id]);
            Agenda::simpanItems($id, $susun);
            DB::update('UPDATE appointments SET start_at = ?, confirmation_sent_at = NULL, reminder_sent_at = NULL, updated_at = NOW() WHERE id = ?', [min(array_column($susun, 'start')), $id]);
            Audit::catat($request->user()->id, 'agenda.pindah_jadwal', 'appointments', $id, ['start_at' => $rows[0]->start_at], ['start_at' => min(array_column($susun, 'start'))]);
        });

        return redirect("/agenda?cabang={$a->branch_id}&tgl={$d['tgl']}&buka=$id");
    }

    // Tambah satu layanan di ujung agenda (menyambung selesai layanan terakhir)
    public function layanan(Request $request, int $id)
    {
        $a = $this->milik($request, $id);
        abort_unless(in_array($a->status, ['booked', 'arrived', 'in_progress'], true), 422, 'Agenda ini sudah ditutup.');
        abort_if($this->dibayar($id), 422, 'Agenda ini sudah dibayar, layanan tambahan dibuat sebagai transaksi baru.');
        $d = $request->validate($this->aturanItems());   // 1-8 sekaligus: satu layanan atau satu paket (beberapa isi sekaligus)

        DB::transaction(function () use ($d, $a, $id) {
            Jadwal::kunci(Agenda::terapisSemua($d['items']));
            $akhir = DB::selectOne('SELECT MAX(end_at) AS t FROM appointment_items WHERE appointment_id = ?', [$id])->t;
            $rows = Agenda::susun((int) $a->branch_id, $akhir, $d['items'], $id);
            Agenda::tolakSibuk($rows);
            Agenda::simpanItems($id, $rows);
        });

        return back();
    }

    // Dipanggil saat CS menekan tombol WA: mencatat pesan terkirim. Isi pesan sudah ada di tautan wa.me pada props.
    public function wa(Request $request, int $id)
    {
        $this->milik($request, $id);
        $d = $request->validate(['jenis' => 'required|in:konfirmasi,pengingat', 'ids' => 'array|max:20', 'ids.*' => 'integer']);
        $kolom = $d['jenis'] === 'konfirmasi' ? 'confirmation_sent_at' : 'reminder_sent_at';
        // satu tombol WA bisa mewakili beberapa agenda pelanggan yang sama (Reservasi besok)
        $ids = array_values(array_unique([$id, ...($d['ids'] ?? [])]));
        foreach ($ids as $i) {
            $this->milik($request, (int) $i);
        }
        DB::update("UPDATE appointments SET $kolom = NOW() WHERE id IN (".implode(',', array_fill(0, count($ids), '?')).')', $ids);

        return back();
    }

    // CS/Admin mengatur libur atau cuti terapis pada satu tanggal (menimpa jadwal mingguan)
    public function libur(Request $request)
    {
        $d = $request->validate([
            'therapist_id' => 'required|integer', 'date' => 'required|date_format:Y-m-d|after_or_equal:'.Jadwal::hariIni(),
            'kind' => 'required|in:libur,cuti', 'reason' => 'nullable|string|max:255',
        ]);
        $this->terapisCabang($request, (int) $d['therapist_id']);

        DB::insert('INSERT INTO therapist_leaves (therapist_id, date, kind, reason) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE kind = VALUES(kind), reason = VALUES(reason), start_time = NULL, end_time = NULL', [$d['therapist_id'], $d['date'], $d['kind'], trim((string) ($d['reason'] ?? '')) ?: null]);
        Audit::catat($request->user()->id, 'terapis.libur', 'therapist_leaves', (int) $d['therapist_id'], null, $d);

        return back();
    }

    public function hapusLibur(Request $request)
    {
        $d = $request->validate(['therapist_id' => 'required|integer', 'date' => 'required|date_format:Y-m-d|after_or_equal:'.Jadwal::hariIni()]);
        $this->terapisCabang($request, (int) $d['therapist_id']);

        DB::delete('DELETE FROM therapist_leaves WHERE therapist_id = ? AND date = ?', [$d['therapist_id'], $d['date']]);
        Audit::catat($request->user()->id, 'terapis.libur_hapus', 'therapist_leaves', (int) $d['therapist_id'], $d, null);

        return back();
    }

    // ---------------------------------------------------------------- bagian dalam

    private function aturanItems(): array
    {
        return [
            'items' => 'required|array|min:1|max:8',
            'items.*.variant_id' => 'required|integer', 'items.*.therapist_id' => 'required|integer', 'items.*.package_item_id' => 'nullable|integer',
            'items.*.options' => 'nullable|array', 'items.*.options.*.product_id' => 'required|integer',
            'items.*.mulai' => 'nullable|date_format:H:i', 'items.*.selesai' => 'nullable|date_format:H:i',   // jam sendiri per layanan; kosong = menyambung / dari durasi
            'items.*.tambahan' => 'nullable|array|max:5', 'items.*.tambahan.*' => 'integer',   // terapis tambahan (treatment 2+ terapis)
        ];
    }

    // CS hanya boleh menyentuh agenda cabangnya sendiri
    private function milik(Request $request, int $id): object
    {
        $a = DB::selectOne('SELECT * FROM appointments WHERE id = ?', [$id]);
        abort_unless($a && ($request->user()->role !== 'cs' || (int) $a->branch_id === (int) $request->user()->branch_id), 404);

        return $a;
    }

    private function terapisCabang(Request $request, int $id): void
    {
        $t = DB::selectOne('SELECT branch_id FROM therapists WHERE id = ?', [$id]);
        abort_unless($t && ($request->user()->role !== 'cs' || (int) $t->branch_id === (int) $request->user()->branch_id), 404);
    }

    // Satu query ringkasan agenda (layanan digabung, terapis digabung, total harga cabang saat ini)
    private function ringkas(string $where, array $bind): array
    {
        return DB::select("SELECT a.id, a.number, a.start_at, a.status, a.source, a.notes, a.branch_id, a.confirmation_sent_at, a.reminder_sent_at,
                c.id AS customer_id, c.name AS customer, c.phone, ".self::DIBAYAR." AS dibayar,
                GROUP_CONCAT(CONCAT(s.name, ' ', v.duration_min, ' menit') ORDER BY i.start_at, i.id SEPARATOR ' + ') AS layanan,
                (SELECT GROUP_CONCAT(t.name ORDER BY t.name SEPARATOR ', ') FROM therapists t WHERE t.id IN (SELECT therapist_id FROM appointment_items WHERE appointment_id = a.id
                    UNION SELECT x.therapist_id FROM appointment_item_therapists x JOIN appointment_items i2 ON i2.id = x.item_id WHERE i2.appointment_id = a.id)) AS terapis,
                CAST(SUM(COALESCE(pk.price, v.base_price)) AS SIGNED) AS total
            FROM appointments a JOIN customers c ON c.id = a.customer_id
            JOIN appointment_items i ON i.appointment_id = a.id JOIN service_variants v ON v.id = i.variant_id
            JOIN services s ON s.id = v.service_id
            LEFT JOIN service_package_items pk ON pk.id = i.package_item_id
            WHERE $where GROUP BY a.id ORDER BY a.start_at", $bind);
    }

    // Reservasi besok: satu baris per pelanggan (agenda-agendanya digabung) supaya satu tombol WA mencakup semuanya
    private function gabungPelanggan(array $rows): array
    {
        $out = [];
        foreach ($rows as $a) {
            if (! isset($out[$a->customer_id])) {
                $a->ids = [$a->id];
                $out[$a->customer_id] = $a;

                continue;
            }
            $o = $out[$a->customer_id];
            if (count($o->ids) === 1) {
                $o->layanan = $this->jam($o->start_at).' '.$o->layanan;
            }
            $o->layanan .= '; '.$this->jam($a->start_at).' '.$a->layanan;
            $o->terapis = implode(', ', array_unique([...explode(', ', $o->terapis), ...explode(', ', $a->terapis)]));
            $o->total += $a->total;
            $o->ids[] = $a->id;
            if (! $a->reminder_sent_at) {
                $o->reminder_sent_at = null;   // masih ada agenda yang belum diingatkan
            }
        }

        return array_values($out);
    }

    // Baris panel samping (Belum dibayar / Reservasi besok); $jenisWa terisi = sertakan tautan WhatsApp
    private function baris(object $a, ?string $jenisWa = null, string $cabang = ''): array
    {
        $r = ['id' => $a->id, 'customer' => $a->customer, 'jam' => $this->jam($a->start_at), 'layanan' => $a->layanan, 'terapis' => $a->terapis, 'total' => (int) $a->total, 'ids' => $a->ids ?? [(int) $a->id]];
        if ($jenisWa) {
            $kirim = $jenisWa === 'konfirmasi' ? $a->confirmation_sent_at : $a->reminder_sent_at;
            $r += ['wa' => $this->urlWa($a, $jenisWa, $cabang), 'jenis' => $jenisWa, 'terkirim' => $kirim ? $this->jam($kirim) : null];
        }

        return $r;
    }

    private function urlWa(object $a, string $jenis, string $cabang): ?string
    {
        $w = Jadwal::wib($a->start_at);

        return Wa::url($a->phone, Wa::pesan($jenis, [
            'nama' => $a->customer, 'cabang' => $cabang, 'tanggal' => $w->locale('id')->translatedFormat('D, j M Y'),
            'jam' => $w->format('H.i'), 'layanan' => $a->layanan, 'terapis' => $a->terapis,
        ]));
    }

    private function detail(int $id, int $cabang, string $namaCabang): ?array
    {
        $a = $this->ringkas('a.id = ? AND a.branch_id = ?', [$id, $cabang])[0] ?? null;
        if (! $a) {
            return null;
        }
        $c = DB::selectOne('SELECT notes, member_id, zenwel_visits, gender, birth_date, email, address FROM customers WHERE id = ?', [$a->customer_id]);
        $selesai = (int) DB::selectOne("SELECT COUNT(*) AS n FROM appointments WHERE customer_id = ? AND status = 'done' AND origin = 'pos' AND id <> ?", [$a->customer_id, $id])->n;

        // pilihan bahan per layanan, dikelompokkan (hanya kelompok 2+), dipakai pop-up Mulai dikerjakan
        $pilihan = $this->pilihanBahan();
        // isi paket: harga terkunci dari service_package_items, bukan harga normal variannya; package_id dipakai mengelompokkan isi paket
        // jadi satu kartu di layar (tidak bisa diedit/dihapus satuan, hanya bersama seluruh paketnya)
        $items = DB::select('SELECT i.id, i.variant_id, i.therapist_id, i.options, i.start_at, i.end_at, s.id AS service_id, s.name AS service, v.duration_min, t.name AS terapis,
                COALESCE(pk.price, v.base_price) AS price, pk.package_id, sp.name AS paket_nama
            FROM appointment_items i JOIN service_variants v ON v.id = i.variant_id JOIN services s ON s.id = v.service_id JOIN therapists t ON t.id = i.therapist_id
            LEFT JOIN service_package_items pk ON pk.id = i.package_item_id LEFT JOIN service_packages sp ON sp.id = pk.package_id
            WHERE i.appointment_id = ? ORDER BY i.start_at, i.id', [$id]);
        $produk = DB::table('products')->whereIn('id', collect($items)->flatMap(fn ($i) => array_column(json_decode($i->options ?? '[]', true), 'product_id'))->all())->pluck('name', 'id');
        $tb = Agenda::tambahan(array_column($items, 'id'));
        $namaTb = DB::table('therapists')->whereIn('id', array_merge([], ...array_values($tb)))->pluck('name', 'id');

        $konfirmasi = ! $a->confirmation_sent_at;
        $alasan = DB::table('appointments as a')->join('cancellation_reasons as r', 'r.id', '=', 'a.cancel_reason_id')->where('a.id', $id)->value('r.name');

        return [
            'id' => $a->id, 'number' => $a->number, 'tgl' => Jadwal::wib($a->start_at)->toDateString(), 'status' => $a->status, 'source' => $a->source, 'notes' => $a->notes, 'total' => (int) $a->total,
            'bayar' => $this->belumBayar($a->status) && ! $a->dibayar, 'dibayar' => (bool) $a->dibayar, 'alasan' => $alasan, 'faktur' => $a->dibayar ? DB::selectOne("SELECT id, invoice_no FROM sales WHERE appointment_id = ? AND status = 'completed' ORDER BY id DESC LIMIT 1", [$id]) : null,
            'customer' => ['id' => $a->customer_id, 'name' => $a->customer, 'phone' => $a->phone, 'member' => (bool) $c->member_id, 'member_id' => $c->member_id, 'gender' => $c->gender, 'birth_date' => $c->birth_date, 'email' => $c->email, 'address' => $c->address, 'notes' => $c->notes, 'kunjungan' => (int) $c->zenwel_visits + $selesai + 1],
            'items' => array_map(fn ($i) => [
                'id' => $i->id, 'variant_id' => (int) $i->variant_id, 'therapist_id' => (int) $i->therapist_id, 'tambahan' => $tb[$i->id] ?? [], 'bahan' => array_map('intval', array_column(json_decode($i->options ?? '[]', true), 'product_id')), 'pilihan' => $pilihan[$i->service_id] ?? [], 'service' => $i->service, 'durasi' => (int) $i->duration_min,
                'terapis' => implode(', ', [$i->terapis, ...array_map(fn ($t) => $namaTb[$t] ?? '?', $tb[$i->id] ?? [])]), 'price' => (int) $i->price,
                'jam' => $this->jam($i->start_at).' - '.$this->jam($i->end_at), 'mulai' => Jadwal::wib($i->start_at)->format('H:i'), 'selesai' => Jadwal::wib($i->end_at)->format('H:i'),
                // agenda lain terapis-terapis ini yang jamnya bertabrakan (mis. setelah treatment molor); hanya peringatan
                'bentrok' => in_array($a->status, ['cancelled', 'no_show'], true) ? [] : $this->bentrok([(int) $i->therapist_id, ...($tb[$i->id] ?? [])], $i, $id),
                'opsi' => array_map(fn ($o) => $produk[$o['product_id']] ?? '?', json_decode($i->options ?? '[]', true)),
                'package_id' => $i->package_id ? (int) $i->package_id : null, 'paket_nama' => $i->paket_nama,
            ], $items),
            'logs' => array_map(fn ($l) => ['status' => $l->status, 'jam' => $this->jam($l->created_at), 'oleh' => $l->oleh],
                DB::select('SELECT l.status, l.created_at, u.name AS oleh FROM appointment_logs l LEFT JOIN users u ON u.id = l.user_id WHERE l.appointment_id = ? ORDER BY l.id', [$id])),
            'wa' => $a->status === 'booked' || $a->status === 'arrived' ? $this->urlWa($a, $konfirmasi ? 'konfirmasi' : 'pengingat', $namaCabang) : null,
            'waJenis' => $konfirmasi ? 'konfirmasi' : 'pengingat',
        ];
    }

    // Agenda lain yang jamnya bertabrakan dengan layanan $i untuk salah satu terapisnya: ["AG-... 10.00 - 11.00", ...]
    private function bentrok(array $terapis, object $i, int $id): array
    {
        $out = [];
        foreach ($terapis as $tid) {
            foreach (DB::select("SELECT a.number, i.start_at, i.end_at FROM appointment_items i JOIN appointments a ON a.id = i.appointment_id
                WHERE ".Jadwal::PEGANG." AND a.status NOT IN ('cancelled', 'no_show') AND i.start_at < ? AND i.end_at > ? AND a.id <> ? ORDER BY i.start_at", [$tid, $tid, $i->end_at, $i->start_at, $id]) as $b) {
                $out[] = "{$b->number} ".$this->jam($b->start_at).' - '.$this->jam($b->end_at);
            }
        }

        return array_values(array_unique($out));
    }

    // Bahan pilihan per layanan: [service_id => [{group, items:[{id,name}]}]], hanya kelompok dengan 2+ produk (1 produk = otomatis terpotong)
    private function pilihanBahan(): array
    {
        $out = [];
        foreach (DB::select('SELECT m.service_id, m.choice_group, p.id, p.name FROM service_materials m JOIN products p ON p.id = m.product_id WHERE m.is_choice = 1 ORDER BY m.choice_group, p.name') as $r) {
            $out[$r->service_id][(int) $r->choice_group][] = ['id' => (int) $r->id, 'name' => $r->name];
        }

        return array_map(fn ($grup) => array_values(array_filter(array_map(fn ($items, $g) => count($items) > 1 ? ['group' => $g, 'items' => $items] : null, $grup, array_keys($grup)))), $out);
    }

    // Data form agenda baru: layanan yang dijual di cabang (harga cabang) + pilihan bahan per durasi, terapis aktif
    private function formData(int $cabang, Request $request): array
    {
        $pilihan = $this->pilihanBahan();

        $variants = array_map(fn ($v) => [
            'id' => $v->id, 'service' => $v->service, 'variant' => $v->variant, 'durasi' => (int) $v->duration_min, 'harga' => (int) $v->price,
            'pilihan' => $pilihan[$v->service_id] ?? [],
        ], DB::select('SELECT v.id, v.service_id, s.name AS service, v.name AS variant, v.duration_min, v.base_price AS price
            FROM service_variants v JOIN services s ON s.id = v.service_id JOIN service_categories k ON k.id = s.category_id
            WHERE s.branch_id = ? AND v.is_active = 1 AND s.is_active = 1 ORDER BY k.sort_order, s.name, v.duration_min', [$cabang]));

        return [
            'variants' => $variants,
            'terapis' => DB::select("SELECT id, name FROM therapists WHERE branch_id = ? AND is_active = 1 AND category = 'terapis' ORDER BY name", [$cabang]),
            'customer' => ($id = (int) $request->query('customer')) ? DB::selectOne('SELECT id, name, phone, member_id IS NOT NULL AS member, zenwel_visits FROM customers WHERE id = ?', [$id]) : null,
            'paket' => $this->paket($cabang, array_column($variants, 'id')),
        ];
    }

    // Paket aktif cabang ini (sama seperti pilihan Paket di Kasir): harga per isi terkunci, dibawa ke appointment_items.package_item_id.
    private function paket(int $cabang, array $variantIds): array
    {
        $isi = collect(DB::select('SELECT i.id, i.package_id, i.variant_id, i.product_id, i.price FROM service_package_items i JOIN service_packages p ON p.id = i.package_id WHERE p.is_active = 1 AND p.branch_id = ? ORDER BY i.id', [$cabang]))->groupBy('package_id');

        return collect(DB::select('SELECT id, name FROM service_packages WHERE is_active = 1 AND branch_id = ? ORDER BY name', [$cabang]))
            ->map(fn ($p) => ['id' => $p->id, 'name' => $p->name, 'items' => ($isi[$p->id] ?? collect())->map(fn ($i) => ['id' => $i->id, 'variant_id' => $i->variant_id, 'product_id' => $i->product_id, 'price' => (int) $i->price])->values()])
            ->filter(fn ($p) => $p['items']->isNotEmpty() && $p['items']->every(fn ($i) => in_array($i['variant_id'], $variantIds)))->values()->all();
    }

    private function dibayar(int $id): bool
    {
        return (bool) DB::selectOne("SELECT 1 AS x FROM sales WHERE appointment_id = ? AND status = 'completed'", [$id]);
    }

    private function belumBayar(string $status): bool
    {
        return in_array($status, ['arrived', 'in_progress'], true);
    }

    private function tanggal(string $s): string
    {
        try {
            $d = Carbon::createFromFormat('Y-m-d', $s, Jadwal::TZ);

            return $d && $d->format('Y-m-d') === $s ? $s : Jadwal::hariIni();
        } catch (\Throwable) {
            return Jadwal::hariIni();
        }
    }

    private function jam(string $utc): string
    {
        return Jadwal::wib($utc)->format('H.i');
    }

    private function menit(string $hms): int
    {
        return (int) substr($hms, 0, 2) * 60 + (int) substr($hms, 3, 2);
    }

    private function menitUtc(string $utc): int
    {
        $w = Jadwal::wib($utc);

        return $w->hour * 60 + $w->minute;
    }
}
