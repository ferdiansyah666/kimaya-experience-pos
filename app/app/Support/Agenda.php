<?php

namespace App\Support;

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

// Penyusunan dan penyimpanan layanan agenda. Dipakai Agenda (buat, tambah layanan) dan Kasir ("Bayar nanti" membuat agenda walk-in).
// Layanan dalam satu agenda berurutan: mulai layanan berikutnya = selesai sebelumnya.
class Agenda
{
    // Menyusun layanan mulai $startUtc: validasi varian/terapis/pilihan, hitung jam, dan status ketersediaan terapis.
    // Default berurutan (mulai = selesai layanan sebelumnya). Tiap layanan boleh punya jam sendiri: mulai/selesai 'H:i' WIB
    // pada tanggal $startUtc (mis. 2 treatment bersamaan dengan 2 terapis); selesai kosong = dari durasi.
    public static function susun(int $cabang, string $startUtc, array $items, ?int $kecuali = null): array
    {
        $t = Carbon::parse($startUtc, 'UTC');
        $tgl = Jadwal::wib($startUtc)->toDateString();
        $out = [];
        foreach (array_values($items) as $i => $it) {
            $v = DB::selectOne('SELECT v.id, v.duration_min, v.service_id FROM service_variants v JOIN services s ON s.id = v.service_id
                WHERE s.branch_id = ? AND v.id = ? AND v.is_active = 1 AND s.is_active = 1', [$cabang, $it['variant_id']]);
            if (! $v) {
                throw ValidationException::withMessages(["items.$i.variant_id" => 'Layanan tidak tersedia di cabang ini.']);
            }
            if (! self::terapisCabang((int) $it['therapist_id'], $cabang)) {
                throw ValidationException::withMessages(["items.$i.therapist_id" => 'Terapis tidak ditemukan di cabang ini.']);
            }
            // terapis tambahan (treatment yang dikerjakan 2+ terapis): ganda / sama dengan terapis utama dibuang
            $tambahan = array_values(array_diff(array_unique(array_map('intval', $it['tambahan'] ?? [])), [(int) $it['therapist_id']]));
            foreach ($tambahan as $tid) {
                if (! self::terapisCabang($tid, $cabang)) {
                    throw ValidationException::withMessages(["items.$i.tambahan" => 'Terapis tambahan tidak ditemukan di cabang ini.']);
                }
            }
            $semua = [(int) $it['therapist_id'], ...$tambahan];

            // isi paket (dari kasir) dibawa supaya saat dibayar harganya tetap harga paket
            $pk = (int) ($it['package_item_id'] ?? 0) ?: null;
            if ($pk && ! DB::table('service_package_items')->where(['id' => $pk, 'variant_id' => $v->id])->exists()) {
                throw ValidationException::withMessages(["items.$i.package_item_id" => 'Paket ini sudah tidak tersedia.']);
            }
            if (! empty($it['mulai'])) {
                $t = Carbon::parse(Jadwal::utc($tgl, $it['mulai']), 'UTC');
            }
            $mulai = $t->toDateTimeString();
            $t = ! empty($it['selesai']) ? Carbon::parse(Jadwal::utc($tgl, $it['selesai']), 'UTC') : $t->copy()->addMinutes($v->duration_min);
            if ($t->toDateTimeString() <= $mulai) {
                throw ValidationException::withMessages(["items.$i.selesai" => 'Jam selesai harus setelah jam mulai.']);
            }
            [$status, $siapa] = self::statusSemua($semua, $mulai, $t->toDateTimeString(), $kecuali);
            $out[] = [
                'variant_id' => (int) $it['variant_id'], 'package_item_id' => $pk, 'therapist_id' => (int) $it['therapist_id'], 'tambahan' => $tambahan, 'options' => self::opsi((int) $v->service_id, $it['options'] ?? [], $i),
                'start' => $mulai, 'end' => $t->toDateTimeString(), 'status' => $status, 'siapa' => $siapa,
            ];
            // jam sendiri bisa bertumpuk: terapis yang sama tidak boleh menangani dua layanan agenda ini sekaligus
            foreach (array_slice($out, 0, -1) as $o) {
                $sama = array_intersect([$o['therapist_id'], ...$o['tambahan']], $semua);
                if ($sama && $o['start'] < $t->toDateTimeString() && $mulai < $o['end']) {
                    [$out[$i]['status'], $out[$i]['siapa']] = ['sibuk', reset($sama)];
                }
            }
        }

        return $out;
    }

    private static function terapisCabang(int $id, int $cabang): bool
    {
        return (bool) DB::selectOne("SELECT id FROM therapists WHERE id = ? AND branch_id = ? AND is_active = 1 AND category = 'terapis'", [$id, $cabang]);
    }

    // Status gabungan semua terapis satu layanan: bentrok siapa pun menang, lalu libur/cuti/luar jam, lalu tersedia.
    // Hasil [status, id terapis penyebabnya] supaya pesan menyebut nama yang tepat.
    private static function statusSemua(array $ids, string $mulai, string $selesai, ?int $kecuali): array
    {
        $hasil = ['tersedia', $ids[0]];
        foreach ($ids as $id) {
            $st = Jadwal::status($id, $mulai, $selesai, $kecuali);
            if ($st === 'sibuk') {
                return [$st, $id];
            }
            if ($hasil[0] === 'tersedia' && $st !== 'tersedia') {
                $hasil = [$st, $id];
            }
        }

        return $hasil;
    }

    // Terapis tambahan per layanan agenda tersimpan: [item_id => [therapist_id, ...]]
    public static function tambahan(array $itemIds): array
    {
        $out = [];
        foreach ($itemIds ? DB::table('appointment_item_therapists')->whereIn('item_id', $itemIds)->orderBy('therapist_id')->get() : [] as $r) {
            $out[$r->item_id][] = (int) $r->therapist_id;
        }

        return $out;
    }

    // Semua terapis (utama + tambahan) dari daftar items, untuk Jadwal::kunci
    public static function terapisSemua(array $items): array
    {
        return array_merge(array_column($items, 'therapist_id'), ...array_map(fn ($i) => $i['tambahan'] ?? [], array_values($items)));
    }

    // Baris agenda tersimpan -> items untuk susun() lagi tanpa merusak jam kustom: layanan yang menyambung layanan sebelumnya
    // tetap menyambung (ikut bergeser), yang punya jam sendiri dipertahankan; selesai yang beda dari durasi juga dipertahankan.
    // $geser (menit) dipakai saat pindah jadwal: semua jam ikut bergeser sama banyak. $rows urut start_at, berisi duration_min.
    public static function itemsDariBaris(array $rows, int $geser = 0): array
    {
        $hm = fn ($utc) => Jadwal::wib($utc)->addMinutes($geser)->format('H:i');
        $tb = self::tambahan(array_column($rows, 'id'));

        return array_map(function ($r, $n) use ($rows, $hm, $tb) {
            $sambung = $n > 0 && $r->start_at === $rows[$n - 1]->end_at;
            $kustom = Carbon::parse($r->start_at)->diffInMinutes(Carbon::parse($r->end_at)) != $r->duration_min;

            return ['variant_id' => (int) $r->variant_id, 'therapist_id' => (int) $r->therapist_id, 'tambahan' => $tb[$r->id] ?? [], 'options' => json_decode($r->options ?? '[]', true), 'package_item_id' => $r->package_item_id,
                'mulai' => $sambung ? null : $hm($r->start_at), 'selesai' => $kustom ? $hm($r->end_at) : null];
        }, $rows, array_keys($rows));
    }

    // Jam selesai sebenarnya (WIB H:i) bila treatment molor / lebih cepat: hanya layanan terakhir yang berubah, statusnya (bentrok) dihitung ulang.
    // ponytail: tanggalnya = tanggal mulai layanan terakhir; treatment lewat tengah malam belum didukung.
    public static function selesai(array $rows, ?string $hm, ?int $kecuali = null): array
    {
        if (! $hm || ! $rows) {
            return $rows;
        }
        $n = count($rows) - 1;
        $awal = Jadwal::wib($rows[$n]['start']);
        $akhir = Jadwal::utc($awal->toDateString(), $hm);
        if ($akhir <= $rows[$n]['start']) {
            throw ValidationException::withMessages(['selesai' => 'Jam selesai harus setelah layanan terakhir mulai ('.$awal->format('H.i').').']);
        }
        $rows[$n]['end'] = $akhir;
        [$rows[$n]['status'], $rows[$n]['siapa']] = self::statusSemua([$rows[$n]['therapist_id'], ...$rows[$n]['tambahan']], $rows[$n]['start'], $akhir, $kecuali);

        return $rows;
    }

    // Layanan bisa punya beberapa KELOMPOK bahan pilihan sekaligus (mis. kelompok Oil dan kelompok Scrub): tiap kelompok
    // dengan 2+ produk wajib dipilih satu di Agenda sebelum Mulai dikerjakan. Kelompok dengan cuma 1 produk otomatis
    // terpotong, bukan pilihan sungguhan (lihat Penjualan::potongStok).
    public static function perluBahan(int $variantId): bool
    {
        return self::kelompokButuhPilihan(self::serviceDariVariant($variantId)) > 0;
    }

    // Masih ada kelompok bahan pilihan yang belum diisi di $options (hasil opsi(): satu entri per kelompok terpilih)
    public static function bahanKurang(int $variantId, array $options): bool
    {
        return count($options) < self::kelompokButuhPilihan(self::serviceDariVariant($variantId));
    }

    // Jumlah kelompok bahan pilihan nyata (2+ produk) untuk sebuah layanan; dipakai memastikan SEMUA kelompok sudah dipilih.
    public static function kelompokButuhPilihan(int $service): int
    {
        return (int) (DB::selectOne('SELECT COUNT(*) AS n FROM (SELECT choice_group FROM service_materials WHERE service_id = ? AND is_choice = 1 GROUP BY choice_group HAVING COUNT(*) > 1) t', [$service])->n ?? 0);
    }

    private static function serviceDariVariant(int $variantId): int
    {
        return (int) (DB::selectOne('SELECT service_id FROM service_variants WHERE id = ?', [$variantId])->service_id ?? 0);
    }

    // Pilihan bahan (tidak wajib saat simpan; wajib sebelum Mulai dikerjakan): satu produk per kelompok yang punya 2+ produk.
    // $pilihan = daftar product_id yang dikirim (bisa sebagian kelompok saja, atau kosong = belum dipilih sama sekali).
    public static function opsi(int $service, array $pilihan, int $i): array
    {
        $sisa = array_filter(array_map('intval', array_column($pilihan, 'product_id')));
        if (! $sisa) {
            return [];
        }
        $kelompok = collect(DB::select('SELECT product_id, choice_group FROM service_materials WHERE service_id = ? AND is_choice = 1', [$service]))
            ->groupBy('choice_group')->filter(fn ($g) => $g->count() > 1);
        $out = [];
        foreach ($kelompok as $items) {
            $valid = array_map('intval', $items->pluck('product_id')->all());
            $cocok = array_values(array_intersect($sisa, $valid));
            if (count($cocok) > 1) {
                throw ValidationException::withMessages(["items.$i.options" => 'Pilihan bahan tidak valid untuk layanan ini.']);
            }
            if ($cocok) {
                $out[] = ['product_id' => $cocok[0]];
                $sisa = array_diff($sisa, $valid);
            }
        }
        if ($sisa) {
            throw ValidationException::withMessages(["items.$i.options" => 'Pilihan bahan tidak valid untuk layanan ini.']);
        }

        return $out;
    }

    // Bentrok jam = memblokir. Libur / cuti / luar jam hanya peringatan di form (CS boleh tetap simpan).
    public static function tolakSibuk(array $rows): void
    {
        foreach ($rows as $i => $r) {
            if ($r['status'] === 'sibuk') {
                $nama = DB::selectOne('SELECT name FROM therapists WHERE id = ?', [$r['siapa'] ?? $r['therapist_id']])->name;
                throw ValidationException::withMessages(["items.$i.therapist_id" => "$nama sudah punya agenda pada jam itu. Pilih terapis atau jam lain."]);
            }
        }
    }

    public static function simpanItems(int $id, array $rows): void
    {
        foreach ($rows as $r) {
            DB::insert('INSERT INTO appointment_items (appointment_id, variant_id, package_item_id, therapist_id, options, start_at, end_at) VALUES (?, ?, ?, ?, ?, ?, ?)', [
                $id, $r['variant_id'], $r['package_item_id'] ?? null, $r['therapist_id'], $r['options'] ? json_encode($r['options']) : null, $r['start'], $r['end'],
            ]);
            $item = (int) DB::getPdo()->lastInsertId();
            foreach ($r['tambahan'] ?? [] as $tid) {
                DB::insert('INSERT INTO appointment_item_therapists (item_id, therapist_id) VALUES (?, ?)', [$item, $tid]);
            }
        }
    }

    public static function catat(int $id, string $status, int $user): void
    {
        DB::insert('INSERT INTO appointment_logs (appointment_id, status, user_id, created_at) VALUES (?, ?, ?, NOW())', [$id, $status, $user]);
    }

    // "Bayar nanti" di kasir: walk-in yang langsung hadir, layanan dicatat sebagai agenda berstatus arrived TANPA faktur.
    // Mulai = sekarang (dibulatkan ke menit); bentrok terapis tetap memblokir. $items: variant_id, therapist_id, options[]. Mengembalikan id agenda.
    public static function walkIn(User $user, int $cabang, int $customer, array $items): int
    {
        return DB::transaction(function () use ($user, $cabang, $customer, $items) {
            Jadwal::kunci(self::terapisSemua($items));
            $rows = self::susun($cabang, now()->startOfMinute()->toDateTimeString(), $items);
            self::tolakSibuk($rows);

            $kode = DB::selectOne('SELECT code FROM branches WHERE id = ?', [$cabang])->code;
            DB::insert("INSERT INTO appointments (number, branch_id, customer_id, start_at, status, source, created_by, created_at, updated_at) VALUES (?, ?, ?, ?, 'arrived', 'walk_in', ?, NOW(), NOW())", [
                Nomor::buat('AG-'.$kode.'-'.now(Jadwal::TZ)->format('ymd')), $cabang, $customer, $rows[0]['start'], $user->id,
            ]);
            $id = (int) DB::getPdo()->lastInsertId();
            Cabang::daftar($customer, $cabang);
            self::simpanItems($id, $rows);
            self::catat($id, 'booked', $user->id);
            self::catat($id, 'arrived', $user->id);

            return $id;
        });
    }
}
