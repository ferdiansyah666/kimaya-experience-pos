<?php

namespace App\Support;

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DataValidation;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

// File Excel impor/ekspor template voucher: satu baris = satu voucher. Format kosong dan hasil ekspor memakai bentuk yang sama.
class VoucherSheet
{
    public const MAKS = 500;

    // kolom => [wajib, lebar, petunjuk, contoh]
    public const KOLOM = [
        'nama' => ['ya', 46, 'Nama voucher, harus unik', 'Christmas Sale - Balinese Massage 90"'],
        'jenis' => ['tidak', 12, 'dijual / tautan / personal. Kosong = dijual', 'dijual'],
        'tipe' => ['ya', 12, 'gratis (treatment gratis) / persen / potongan / gift (saldo)', 'gratis'],
        'nilai' => ['selain gratis', 14, 'persen: angka persen. potongan: rupiah. gift: saldo voucher', ''],
        'treatment' => ['untuk gratis', 40, 'Nama sama dengan menu Layanan, lebih dari satu dipisah |. Kosong = semua layanan', 'Balinese Massage'],
        'durasi' => ['tidak', 10, 'Menit, berlaku untuk semua treatment di baris itu. Kosong = semua durasi', '90'],
        'cabang' => ['tidak', 30, 'Nama atau kode cabang, lebih dari satu dipisah |. Kosong = semua cabang', 'SBY|BTR'],
        'dijual_di' => ['tidak', 12, 'keduanya / online / kasir. Kosong = keduanya. Gift selalu di kasir', 'keduanya'],
        'harga_jual' => ['untuk dijual', 14, 'Harga beli voucher. Gift tidak perlu, harganya sama dengan saldo', '419000'],
        'harga_coret' => ['tidak', 14, 'Harga normal, harus lebih besar dari harga_jual', '599000'],
        'kuota' => ['untuk tautan', 10, 'Jumlah yang bisa dijual atau diklaim. Kosong = tanpa batas', '100'],
        'mulai_jual' => ['tidak', 14, 'Tanggal mulai dijual atau diklaim', '2026-12-25'],
        'berhenti_jual' => ['untuk tautan', 14, 'Tanggal terakhir dijual atau diklaim', '2026-12-31'],
        'hari_sejak_dibeli' => ['salah satu', 16, 'Masa pakai dalam hari sejak kode terbit. Isi ini atau bisa_dipakai_sampai', '90'],
        'bisa_dipakai_sampai' => ['salah satu', 18, 'Tanggal terakhir voucher bisa dipakai. Kalau dua-duanya diisi, berlaku yang lebih dulu habis', '2027-07-31'],
        'dipakai_berapa_kali' => ['tidak', 18, 'Berapa kali satu kode bisa dipakai. Kosong = 1', '1'],
        'sebulan_sekali' => ['tidak', 14, 'ya = paling banyak sekali per bulan (hanya untuk yang dipakai lebih dari 1 kali)', 'tidak'],
        'min_transaksi' => ['tidak', 14, 'Belanja minimal supaya voucher bisa dipakai', ''],
        'maks_potongan' => ['tidak', 14, 'Batas potongan rupiah, hanya untuk tipe persen', ''],
        'kategori' => ['tidak', 18, 'Kategori di katalog online', 'Massage'],
        'komisi_cs' => ['tidak', 11, 'ya = CS yang menjual dapat komisi sesuai menu Komisi', 'ya'],
        'ikut_kol' => ['tidak', 10, 'ya = berlaku untuk kode KOL', 'ya'],
        'diskon_kol' => ['tidak', 12, 'Contoh 10% atau 25000. Kosong = ikut Pengaturan KOL', '10%'],
        'komisi_kol' => ['tidak', 12, 'Contoh 5% atau 20000. Kosong = ikut Pengaturan KOL', '5%'],
        'aktif' => ['tidak', 8, 'tidak = disimpan nonaktif. Kosong = aktif', 'ya'],
        'deskripsi' => ['tidak', 44, 'Keterangan yang dibaca customer', ''],
    ];

    private const PILIHAN = [
        'jenis' => 'dijual,tautan,personal', 'tipe' => 'gratis,persen,potongan,gift', 'dijual_di' => 'keduanya,online,kasir',
        'sebulan_sekali' => 'ya,tidak', 'komisi_cs' => 'ya,tidak', 'ikut_kol' => 'ya,tidak', 'aktif' => 'ya,tidak',
    ];

    // $isi = baris voucher urut KOLOM; $menu = [nama treatment, durasi, cabang]; $lewat = [nama voucher, alasan] yang tidak muat di format ini
    public static function buat(array $isi, array $menu, array $lewat = []): Xlsx
    {
        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet()->setTitle('Voucher');
        $kol = array_keys(self::KOLOM);
        self::tulis($sheet, [$kol, ...$isi]);
        $akhir = self::MAKS + 1;
        foreach ($kol as $i => $k) {
            $L = Coordinate::stringFromColumnIndex($i + 1);
            [$wajib, $lebar] = self::KOLOM[$k];
            $sheet->getStyle("{$L}1")->applyFromArray([
                'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => $wajib === 'ya' ? '000000' : '808080']],
            ]);
            $sheet->getColumnDimension($L)->setWidth($lebar);
            $format = match ($k) {
                'mulai_jual', 'berhenti_jual', 'bisa_dipakai_sampai' => 'yyyy-mm-dd',
                'nilai', 'harga_jual', 'harga_coret', 'min_transaksi', 'maks_potongan' => '#,##0',
                'diskon_kol', 'komisi_kol' => '@',   // teks, supaya "10%" tidak diubah Excel menjadi 0,1
                default => null,
            };
            if ($format) {
                $sheet->getStyle("{$L}2:{$L}{$akhir}")->getNumberFormat()->setFormatCode($format);
            }
            if ($pilihan = self::PILIHAN[$k] ?? null) {
                self::dropdown($sheet, "{$L}2:{$L}{$akhir}", "\"$pilihan\"", true);
            }
        }
        $sheet->freezePane('B2');

        $daftar = $book->createSheet()->setTitle('Daftar Treatment');
        self::tulis($daftar, [['Treatment', 'Durasi (menit)', 'Ada di cabang'], ...$menu]);
        self::rapikan($daftar, [48, 24, 90]);
        // tidak ketat: beberapa treatment boleh diketik dipisah |
        $T = Coordinate::stringFromColumnIndex(array_search('treatment', $kol) + 1);
        self::dropdown($sheet, "{$T}2:{$T}{$akhir}", "'Daftar Treatment'!\$A\$2:\$A\$".max(2, count($menu) + 1), false);

        $bantu = $book->createSheet()->setTitle('Petunjuk');
        self::tulis($bantu, [
            ['Kolom', 'Wajib', 'Isi', 'Contoh'],
            ...array_map(fn ($k, $v) => [$k, $v[0], $v[2], $v[3]], $kol, self::KOLOM),
            [''],
            ['Satu baris = satu voucher, mulai baris 2 di sheet Voucher. Jangan ubah baris judul.'],
            ['Tanggal: 2026-12-31 atau 31/12/2026. Impor hanya membuat voucher baru, tidak mengubah yang sudah ada. Foto diunggah lewat Edit voucher.'],
            ['Maksimal '.self::MAKS.' baris per file.'],
        ]);
        self::rapikan($bantu, [24, 14, 90, 40]);

        if ($lewat) {
            $sisa = $book->createSheet()->setTitle('Tidak diekspor');
            self::tulis($sisa, [['Voucher', 'Alasan'], ...$lewat]);
            self::rapikan($sisa, [60, 80]);
        }
        $book->setActiveSheetIndex(0);

        return new Xlsx($book);
    }

    // Nilai asli sel (bukan tampilannya): 419000 tetap 419000 apa pun format angkanya, tanggal berupa nomor seri Excel
    public static function baca(string $path): array
    {
        $reader = IOFactory::createReader('Xlsx')->setReadDataOnly(true);
        $book = $reader->load($path);

        return ($book->getSheetByName('Voucher') ?? $book->getSheet(0))->toArray(null, true, false, false);
    }

    public static function tulis($sheet, array $baris): void
    {
        foreach ($baris as $r => $sel) {
            foreach (array_values($sel) as $c => $v) {
                if ($v !== null && $v !== '') {
                    // teks ditulis sebagai teks, supaya nama berawalan "=" tidak menjadi rumus
                    $sheet->setCellValueExplicit([$c + 1, $r + 1], $v, is_string($v) ? DataType::TYPE_STRING : DataType::TYPE_NUMERIC);
                }
            }
        }
    }

    public static function rapikan($sheet, array $lebar): void
    {
        $sheet->getStyle('1:1')->getFont()->setBold(true);
        foreach ($lebar as $i => $w) {
            $sheet->getColumnDimension(Coordinate::stringFromColumnIndex($i + 1))->setWidth($w);
        }
    }

    private static function dropdown($sheet, string $range, string $sumber, bool $ketat): void
    {
        $sheet->getDataValidation($range)->setType(DataValidation::TYPE_LIST)->setFormula1($sumber)->setAllowBlank(true)->setShowDropDown(true)
            ->setShowErrorMessage($ketat)->setErrorTitle('Isian tidak dikenal')->setError('Pilih dari daftar.');
    }
}
