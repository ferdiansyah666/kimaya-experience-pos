<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

// Pengaturan global key -> JSON. Nilai tersimpan menimpa DEFAULTS, jadi kunci baru di kemudian hari otomatis punya nilai bawaan.
class Setting
{
    public const DEFAULTS = [
        // Magic Card: harga, persen diskon member, lama berlaku benefit ulang tahun; treatment gratis per cabang (branch_id => variant_id, baca lewat Member::hadiahUltah)
        'membership' => ['price' => 100000, 'discount_percent' => 15, 'birthday_variants' => [], 'birthday_months' => 1],
        // Loyalty point: dapat 1 poin per per_amount rupiah nilai layanan; tukar kelipatan redeem_step poin = redeem_value rupiah
        'poin' => ['enabled' => true, 'per_amount' => 1000, 'min_transaction' => 10000, 'redeem_step' => 250, 'redeem_value' => 5000, 'earn_on_redeem' => true],
        // Toko Online: batas bayar (jam), rekening tujuan per cabang (branch_id => {bank, account_no, account_name}, baca lewat Toko::rekening), nomor WA CS pusat,
        // dan nomor WA admin untuk urusan akun/login. bank dkk. di luar = rekening tunggal lama, hanya untuk pesanan sebelum rekening per cabang
        'toko' => ['expire_hours' => 2, 'bank' => '', 'account_no' => '', 'account_name' => '', 'rekening' => [], 'wa_cs' => '', 'wa_admin' => '081357550490'],
        // Kimaya Circle: nilai bawaan komisi dan diskon pembeli (dipakai voucher yang tidak punya nilai sendiri; type percent|nominal), masa tahan komisi (hari),
        // minimal pencairan (Rp), dan lama kode ?ref= diingat browser (hari). Komisi dan diskon bawaan 0: tidak ada uang keluar sebelum Admin mengisinya.
        'circle' => ['commission_type' => 'percent', 'commission_value' => 0, 'discount_type' => 'nominal', 'discount_value' => 0, 'hold_days' => 3, 'min_payout' => 100000, 'ref_days' => 40],
        // Template WhatsApp manual; updated_at (UTC) + updated_by untuk "Diubah terakhir"
        'wa' => [
            'konfirmasi' => "Halo {nama}, terima kasih sudah reservasi di {cabang}.

Jadwal: {tanggal}, {jam}
Layanan: {layanan}
Terapis: {terapis}

Mohon datang 10 menit lebih awal. Balas pesan ini bila ingin ubah jadwal.

Salam hangat,
Kimaya Experience",
            'pengingat' => "Halo {nama}, mengingatkan reservasi Anda besok di {cabang}.

Jadwal: {tanggal}, {jam}
Layanan: {layanan}
Terapis: {terapis}

Mohon datang 10 menit lebih awal. Balas pesan ini untuk konfirmasi atau ubah jadwal.

Salam hangat,
Kimaya Experience",
            'voucher' => "Halo {nama}, berikut kode voucher Kimaya Experience Anda:

{kode}

Berlaku sampai {berlaku} di {cabang}. Tunjukkan kode ini ke kasir saat datang.

Salam hangat,
Kimaya Experience",
            'ulang_tahun' => "Halo {nama}, selamat ulang tahun! Semoga tahun ini penuh hal baik, dan jangan lupa sisihkan waktu untuk dirimu sendiri.

Dari {cabang}, ada hadiah untukmu: {treatment} gratis khusus member Magic Card, berlaku sampai {berlaku}.

Mau kami jadwalkan? Balas pesan ini dengan hari dan jam yang kamu mau, nanti CS kami atur dan siapkan hadiahmu saat kamu datang.

Salam hangat,
{cabang}",
            'updated_at' => null, 'updated_by' => null,
        ],
    ];

    public static function get(string $key): array
    {
        $json = DB::table('settings')->where('key', $key)->value('value');

        return array_replace(self::DEFAULTS[$key] ?? [], $json ? json_decode($json, true) : []);
    }

    public static function put(string $key, array $value): void
    {
        DB::statement('INSERT INTO settings (`key`, `value`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)', [$key, json_encode($value)]);
    }
}
