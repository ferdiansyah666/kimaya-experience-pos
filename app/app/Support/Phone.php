<?php

namespace App\Support;

use libphonenumber\NumberParseException;
use libphonenumber\PhoneNumberUtil;

// Nomor HP disimpan sebagai E.164 tanpa "+" (mis. 6281266553301, 6591234567), maksimal 15 digit.
// Tanpa "+": 0812 / 812 dianggap Indonesia. Diawali "+" (atau diawali kode negara selain 0/8) dibiarkan apa adanya, jadi nomor luar negeri
// harus datang dengan "+" (InputHp di layar mengirimnya). Panjang nomor diperiksa per negara oleh libphonenumber.
class Phone
{
    // Mengembalikan null bila bukan nomor yang masuk akal untuk negaranya.
    public static function normalize(?string $input): ?string
    {
        $plus = str_starts_with(ltrim((string) $input), '+');   // "+kode negara" = sudah internasional, jangan ditebak
        $d = preg_replace('/\D+/', '', (string) $input);
        if ($d === '') {
            return null;
        }
        if ($plus) {
            $d = preg_replace('/^620/', '62', $d);   // "+62 0812..." -> 62812...
        } elseif (str_starts_with($d, '0')) {
            $d = '62'.substr($d, 1);          // 0812... -> 62812...
        } elseif (str_starts_with($d, '8')) {
            $d = '62'.$d;                     // 812... (setelah +62 dipisah) -> 62812...
        }

        return strlen($d) >= 9 && strlen($d) <= 15 && self::mungkin($d) ? $d : null;
    }

    // "Mungkin": panjangnya cocok dengan aturan negaranya. Sengaja bukan isValidNumber (cek prefiks operator) karena metadata bisa tertinggal
    // dari nomor baru, dan menolak nomor asli pelanggan lebih mahal daripada menerima nomor yang salah ketik tapi panjangnya pas.
    private static function mungkin(string $digits): bool
    {
        $u = PhoneNumberUtil::getInstance();
        try {
            return $u->isPossibleNumber($u->parse('+'.$digits));
        } catch (NumberParseException) {
            return false;
        }
    }

    // Kata kunci pencarian HP -> potongan digit untuk LIKE. "0812 66" -> "62812 66" -> "6281266" (awalan 0 = Indonesia, sama seperti normalize).
    // Kosong bila tidak ada angka, supaya pemanggil melewatkan kolom HP (LIKE '%%' cocok dengan semua baris).
    public static function cari(string $q): string
    {
        $d = preg_replace('/\D+/', '', $q);

        return str_starts_with($d, '0') ? '62'.substr($d, 1) : $d;
    }
}
