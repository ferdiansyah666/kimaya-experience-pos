<?php

namespace App\Support;

use Carbon\Carbon;

// Jendela benefit ulang tahun member: dari tanggal ulang tahun sampai +N bulan (Setting membership.birthday_months).
// Tanggal 29 Feb di tahun non-kabisat dianggap 28 Feb. Klaim dicatat per "tahun ulang tahun" (tahun tanggal mulai jendela).
class Member
{
    public static function hariIni(): Carbon
    {
        return now('Asia/Jakarta')->startOfDay();
    }

    // Treatment gratis ulang tahun cabang ini (id durasi layanan cabang itu); null = cabang belum mengatur
    public static function hadiahUltah(?int $cabang): ?int
    {
        $v = $cabang ? (Setting::get('membership')['birthday_variants'][$cabang] ?? null) : null;

        return $v ? (int) $v : null;
    }

    // ['start', 'until', 'year'] bila hari ini masih di dalam jendela, selain itu null. Jendela bisa menyeberang tahun (lahir 2 Des).
    public static function jendela(?string $lahir, ?int $bulan = null, ?Carbon $hariIni = null): ?array
    {
        if (! $lahir) {
            return null;
        }
        $bulan ??= (int) Setting::get('membership')['birthday_months'];
        $hariIni ??= self::hariIni();
        [, $m, $d] = array_map('intval', explode('-', $lahir));

        foreach ([$hariIni->year, $hariIni->year - 1] as $y) {
            $start = Carbon::create($y, $m, 1, 0, 0, 0, 'Asia/Jakarta'); // zona sama dengan $hariIni, kalau tidak hari pertama jendela meleset
            $start->day(min($d, $start->daysInMonth));
            $until = $start->copy()->addMonthsNoOverflow($bulan);
            if ($hariIni->betweenIncluded($start, $until)) {
                return ['start' => $start->toDateString(), 'until' => $until->toDateString(), 'year' => $y];
            }
        }

        return null;
    }

    // Tanggal ulang tahun tahun $tahun dalam SQL (awal jendela benefit); 29 Feb di tahun non-kabisat = 28 Feb
    public static function sqlMulai(string $kolomLahir, int $tahun): string
    {
        $bln = "LPAD(MONTH($kolomLahir), 2, '0')";

        return "DATE(CONCAT($tahun, '-', $bln, '-', LPAD(LEAST(DAY($kolomLahir), DAY(LAST_DAY(CONCAT($tahun, '-', $bln, '-01')))), 2, '0')))";
    }

    // Versi SQL untuk filter daftar: member yang jendelanya aktif hari ini. Mengembalikan [potongan SQL, binding].
    public static function sqlJendela(string $kolomLahir, ?int $bulan = null): array
    {
        $bulan ??= (int) Setting::get('membership')['birthday_months'];
        $hari = self::hariIni()->toDateString();
        $atau = [];
        $bind = [];
        foreach ([self::hariIni()->year, self::hariIni()->year - 1] as $y) {
            $mulai = self::sqlMulai($kolomLahir, $y);
            $atau[] = "(? BETWEEN $mulai AND DATE_ADD($mulai, INTERVAL $bulan MONTH))";
            $bind[] = $hari;
        }

        return ['('.implode(' OR ', $atau).')', $bind];
    }

    // Untuk member yang jendelanya sedang berlaku (lihat sqlJendela): [tahun ulang tahun (kunci klaim dan penanda WA), tanggal ulang tahunnya]
    public static function sqlUlangTahun(string $kolomLahir): array
    {
        $y = self::hariIni()->year;
        $hari = self::hariIni()->toDateString();
        $ini = self::sqlMulai($kolomLahir, $y);

        return ["IF($ini <= '$hari', $y, $y - 1)", "IF($ini <= '$hari', $ini, ".self::sqlMulai($kolomLahir, $y - 1).')'];
    }

    // Cabang member (alias customers = c): cabang terdaftar; bila kosong (kebanyakan member impor Zenwel) cabang agenda terakhir, lalu cabang penjualan terakhir. Kosong semua = tanpa cabang.
    public const SQL_CABANG = "COALESCE(c.branch_id,
        (SELECT a.branch_id FROM appointments a WHERE a.customer_id = c.id AND a.status <> 'cancelled' ORDER BY a.start_at DESC, a.id DESC LIMIT 1),
        (SELECT s.branch_id FROM sales s WHERE s.customer_id = c.id AND s.status = 'completed' ORDER BY s.sold_at DESC, s.id DESC LIMIT 1))";
}
