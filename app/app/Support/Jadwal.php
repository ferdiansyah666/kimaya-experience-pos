<?php

namespace App\Support;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

// Ketersediaan terapis dan konversi waktu WIB <-> UTC untuk agenda dan kasir.
// Waktu di DB = UTC; semua input/tampilan jam = WIB (ponytail: semua cabang WIB, belum per zona).
class Jadwal
{
    public const TZ = 'Asia/Jakarta';

    // Layanan agenda i dipegang terapis ? (utama atau tambahan). Bind terapis dua kali.
    public const PEGANG = '(i.therapist_id = ? OR EXISTS (SELECT 1 FROM appointment_item_therapists x WHERE x.item_id = i.id AND x.therapist_id = ?))';

    // 'Y-m-d' + 'H:i' WIB -> 'Y-m-d H:i:s' UTC
    public static function utc(string $ymd, string $hm): string
    {
        return Carbon::parse("$ymd $hm", self::TZ)->utc()->toDateTimeString();
    }

    public static function wib(string $utc): Carbon
    {
        return Carbon::parse($utc, 'UTC')->setTimezone(self::TZ);
    }

    // Awal dan akhir (UTC) satu hari WIB
    public static function rentang(string $ymd): array
    {
        $a = Carbon::parse($ymd, self::TZ)->startOfDay();

        return [$a->copy()->utc()->toDateTimeString(), $a->copy()->addDay()->utc()->toDateTimeString()];
    }

    public static function hariIni(): string
    {
        return now(self::TZ)->toDateString();
    }

    // Kunci baris terapis supaya dua CS yang memesan terapis sama pada saat bersamaan diproses bergantian.
    // Panggil di dalam transaksi sebelum status().
    public static function kunci(array $therapistIds): void
    {
        $ids = array_unique(array_map('intval', $therapistIds));
        sort($ids);   // urutan tetap supaya dua transaksi tidak saling menunggu (deadlock)
        foreach ($ids as $id) {
            DB::selectOne('SELECT id FROM therapists WHERE id = ? FOR UPDATE', [$id]);
        }
    }

    // Status terapis untuk rentang waktu (UTC): 'sibuk' (bentrok, MEMBLOKIR), 'libur' / 'cuti' / 'luar_jam' (peringatan saja),
    // atau 'tersedia'. $kecualiAgenda = agenda yang sedang diubah, tidak dihitung sebagai bentrok.
    public static function status(int $therapist, string $startUtc, string $endUtc, ?int $kecualiAgenda = null): string
    {
        $bentrok = DB::selectOne("SELECT 1 AS x FROM appointment_items i JOIN appointments a ON a.id = i.appointment_id
            WHERE ".self::PEGANG." AND a.status NOT IN ('cancelled', 'no_show') AND i.start_at < ? AND i.end_at > ? AND a.id <> ? LIMIT 1",
            [$therapist, $therapist, $endUtc, $startUtc, (int) $kecualiAgenda]);
        if ($bentrok) {
            return 'sibuk';
        }

        $mulai = self::wib($startUtc);
        $selesai = self::wib($endUtc);
        // jadwal per tanggal menimpa mingguan: libur/cuti, atau kerja dengan jam tanggal itu
        $tanggal = DB::selectOne('SELECT kind, start_time, end_time FROM therapist_leaves WHERE therapist_id = ? AND date = ?', [$therapist, $mulai->toDateString()]);
        if ($tanggal && $tanggal->kind !== 'kerja') {
            return $tanggal->kind;
        }
        $jam = $tanggal ?: DB::selectOne('SELECT start_time, end_time FROM therapist_schedules WHERE therapist_id = ? AND weekday = ?', [$therapist, $mulai->isoWeekday()]);
        if (! $jam) {
            return 'libur';
        }

        return $mulai->format('H:i:s') < $jam->start_time || $selesai->format('H:i:s') > $jam->end_time ? 'luar_jam' : 'tersedia';
    }
}
