<?php

namespace App\Support;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

// Katalog dan isi semua laporan Analitik (PRD M11). Tiap laporan r_<kunci>() mengembalikan
//   kpi    : [[label, nilai, format, keterangan], ...]
//   bagian : tabel-tabel: judul, kolom [[kunci, judul, format, kunci baris kedua?]], select, from, where, group, order, cari, maks, per
//   filter : [judul semua, [nilai => label]] (opsional, dibaca dari ?filter=)
// Faktur void tidak dihitung kecuali di laporan "Penjualan di-void" dan "Daftar faktur".
class Laporan
{
    use LaporanZenwel;   // laporan yang disamakan dengan daftar laporan Zenwel

    private const SEMUA = ['cs', 'admin', 'owner'];
    private const AO = ['admin', 'owner'];


    private const HARI = ['Minggu', 'Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu'];

    // Keterangan di bawah judul tiap laporan (desain 07c-07f)
    public const KET = [
        'harian' => 'faktur void tidak dihitung', 'rentang' => 'faktur void tidak dihitung', 'keuangan' => 'penjualan bersih = setelah diskon, sebelum pajak & service charge',
        'pembayaran' => 'voucher dan poin = penggunaan, bukan uang', 'diskon' => 'semua jenis diskon pada baris faktur selesai',
        'performa' => 'omzet = setelah diskon, sebelum pajak & service charge', 'produk' => 'hanya produk yang dijual lewat kasir; stok = stok sekarang', 'percs' => 'akun yang membuat faktur',
        'perjam' => 'jam dalam waktu lokal (WIB)', 'void' => 'faktur yang dibatalkan beserta alasan dan status refund', 'faktur' => 'termasuk faktur void',
        'stok' => 'posisi stok sekarang per cabang', 'gerak' => 'semua mutasi stok, termasuk bahan treatment yang terpotong otomatis', 'konsumsi' => 'pemakaian bersih bahan dan produk',
        'vjual' => 'voucher yang dijual lewat kasir', 'vtukar' => 'voucher yang dipakai sebagai pembayaran', 'vsaldo' => 'kode yang masih aktif dan belum kedaluwarsa; Gift Voucher bernilai sisa saldonya',
        'batal' => 'agenda dibatalkan atau tidak datang', 'agenda' => 'semua agenda di periode ini', 'topbelanja' => 'berdasarkan faktur selesai atas nama customer',
        'retensi' => 'pelanggan baru dan pelanggan kembali', 'member' => 'customer yang menjadi member di periode ini', 'saldopoin' => 'saldo = jumlah semua mutasi di ledger, poin tidak kedaluwarsa',
        'ulangtahun' => 'treatment gratis ulang tahun yang diklaim', 'koreksi' => 'perubahan terapis atau komisi dari detail faktur',
    ];

    // kunci => [kategori, judul, role yang boleh, jenis tanggal (hari|rentang|tanpa), tautan luar]
    // Kategori dan judul mengikuti daftar laporan Zenwel (kategori Plan Kelas tidak ada: tidak dipakai).
    public const KATALOG = [
        'harian' => ['Keuangan', 'Laporan harian', self::SEMUA, 'hari'],
        'rentang' => ['Keuangan', 'Laporan rentang tanggal', self::AO, 'rentang'],
        'keuangan' => ['Keuangan', 'Ringkasan keuangan', self::SEMUA, 'rentang'],
        'pembayaran' => ['Keuangan', 'Ringkasan pembayaran', self::SEMUA, 'rentang'],
        'diskon' => ['Keuangan', 'Ringkasan diskon', self::SEMUA, 'rentang'],
        'paylog' => ['Keuangan', 'Log pembayaran', self::SEMUA, 'rentang'],
        'tips' => ['Keuangan', 'Tip dikumpulkan', self::SEMUA, 'rentang'],
        'belumlunas' => ['Keuangan', 'Faktur belum lunas', self::SEMUA, 'rentang'],
        'labarugi' => ['Keuangan', 'Laba rugi', self::AO, 'rentang'],
        'itemsales' => ['Penjualan', 'Penjualan item', self::SEMUA, 'rentang'],
        'saleslog' => ['Penjualan', 'Log penjualan', self::SEMUA, 'rentang'],
        'itembydate' => ['Penjualan', 'Item penjualan berdasarkan tanggal', self::SEMUA, 'rentang'],
        'byitem' => ['Penjualan', 'Penjualan berdasarkan item', self::SEMUA, 'rentang'],
        'detailitem' => ['Penjualan', 'Detail penjualan berdasarkan item', self::SEMUA, 'rentang'],
        'bytype' => ['Penjualan', 'Penjualan berdasarkan tipe', self::SEMUA, 'rentang'],
        'byservice' => ['Penjualan', 'Penjualan berdasarkan servis', self::SEMUA, 'rentang'],
        'byservicevariant' => ['Penjualan', 'Penjualan berdasarkan varian layanan', self::SEMUA, 'rentang'],
        'bypackage' => ['Penjualan', 'Penjualan berdasarkan paket layanan', self::SEMUA, 'rentang'],
        'bylocation' => ['Penjualan', 'Penjualan berdasarkan lokasi', self::AO, 'rentang'],
        'bychannel' => ['Penjualan', 'Penjualan berdasarkan channel', self::SEMUA, 'rentang'],
        'bycustomer' => ['Penjualan', 'Penjualan berdasarkan pelanggan', self::SEMUA, 'rentang'],
        'bystaff' => ['Penjualan', 'Penjualan berdasarkan staff', self::AO, 'rentang'],
        'staffdetail' => ['Penjualan', 'Penjualan berdasarkan staff terperinci', self::AO, 'rentang'],
        'byday' => ['Penjualan', 'Penjualan per hari', self::SEMUA, 'rentang'],
        'bymonth' => ['Penjualan', 'Penjualan per bulan', self::SEMUA, 'rentang'],
        'byquarter' => ['Penjualan', 'Penjualan per kuartal', self::SEMUA, 'rentang'],
        'byyear' => ['Penjualan', 'Penjualan per tahun', self::SEMUA, 'rentang'],
        'refund' => ['Penjualan', 'Penjualan refund', self::SEMUA, 'rentang'],
        'performa' => ['Penjualan', 'Performa treatment & terapis', self::SEMUA, 'rentang'],
        'percs' => ['Penjualan', 'Penjualan per CS', self::SEMUA, 'rentang'],
        'perjam' => ['Penjualan', 'Penjualan per jam', self::SEMUA, 'rentang'],
        'void' => ['Penjualan', 'Penjualan di-void', self::SEMUA, 'rentang'],
        'faktur' => ['Penjualan', 'Daftar faktur', self::SEMUA, 'rentang'],
        'produk' => ['Inventori', 'Performa penjualan produk', self::SEMUA, 'rentang'],
        'stok' => ['Inventori', 'Stok produk', self::SEMUA, 'tanpa'],
        'gerak' => ['Inventori', 'Log pergerakan stok', self::SEMUA, 'rentang'],
        'konsumsi' => ['Inventori', 'Konsumsi produk', self::SEMUA, 'rentang'],
        'kalstok' => ['Inventori', 'Kalkulasi pergerakan stok', self::SEMUA, 'rentang'],
        'vjual' => ['Voucher', 'Penjualan voucher', self::SEMUA, 'rentang'],
        'vtukar' => ['Voucher', 'Penukaran voucher', self::AO, 'rentang'],
        'vsaldo' => ['Voucher', 'Saldo voucher tersisa', self::AO, 'tanpa'],
        'batal' => ['Agenda', 'Pembatalan agenda', self::SEMUA, 'rentang'],
        'agenda' => ['Agenda', 'Detail agenda', self::SEMUA, 'rentang'],
        'kalagenda' => ['Agenda', 'Agenda berdasarkan staf', self::SEMUA, 'rentang'],
        'jamkerja' => ['Staf', 'Jam kerja staff', self::SEMUA, 'rentang'],
        'tipstaff' => ['Staf', 'Tip berdasarkan staff', self::AO, 'rentang'],
        'komisiringkas' => ['Staf', 'Ringkasan komisi staff', ['admin'], 'rentang'],
        'komisirinci' => ['Staf', 'Komisi staff terperinci', ['admin'], 'rentang'],
        'komisiitem' => ['Staf', 'Rincian komisi staf (grup berdasarkan item)', ['admin'], 'rentang'],
        'koreksi' => ['Staf', 'Koreksi komisi per faktur', ['admin'], 'rentang'],
        'komisi' => ['Staf', 'Laporan komisi', ['admin'], 'rentang', '/komisi'],   // /komisi bukan menu Owner (config/permissions.php), jadi tautannya hanya untuk Admin
        'pelanggan' => ['Pelanggan', 'Daftar pelanggan', self::SEMUA, 'tanpa'],
        'topbelanja' => ['Pelanggan', 'Pembelanja teratas', self::SEMUA, 'rentang'],
        'retensi' => ['Pelanggan', 'Retensi pelanggan', self::SEMUA, 'rentang'],
        'member' => ['Point Loyalitas', 'Member baru', self::SEMUA, 'rentang'],
        'saldopoin' => ['Point Loyalitas', 'Saldo poin', self::AO, 'rentang'],
        'poinbisa' => ['Point Loyalitas', 'Point yang bisa digunakan', self::SEMUA, 'rentang'],
        'poinpakai' => ['Point Loyalitas', 'Penggunaan point (diskon)', self::SEMUA, 'rentang'],
        'ulangtahun' => ['Point Loyalitas', 'Klaim ulang tahun', self::SEMUA, 'rentang'],
    ];

    // Katalog untuk satu role, dikelompokkan per kategori (urutan kategori mengikuti KATALOG)
    public static function katalog(string $role): array
    {
        $out = [];
        foreach (self::KATALOG as $key => $r) {
            if (in_array($role, $r[2], true)) {
                $out[$r[0]][] = ['key' => $key, 'judul' => $r[1], 'href' => $r[4] ?? "/analitik/$key"];
            }
        }

        return $out;
    }

    // Jalankan laporan. $halaman = nomor halaman per bagian (index bagian => halaman); $semua = semua baris tanpa paginasi (untuk CSV).
    public static function jalankan(string $key, LaporanCtx $c, array $halaman = [], bool $semua = false): array
    {
        $m = 'r_'.$key;
        $d = self::$m($c);
        foreach ($d['bagian'] as $i => &$b) {
            if (isset($b['rows'])) {   // bagian yang datanya sudah disiapkan laporan (riwayat per member), tanpa paginasi
                $b['data'] = ['rows' => $b['rows'], 'total' => count($b['rows']), 'page' => 1, 'per' => max(1, count($b['rows']))];
                unset($b['rows']);

                continue;
            }
            $dasar = $b['from'].' '.$b['where'];
            $bind = $b['bind'];
            if ($c->q !== '' && ! empty($b['cari'])) {
                $dasar .= ' AND ('.implode(' OR ', array_map(fn ($e) => "$e LIKE ?", $b['cari'])).')';
                $bind = [...$bind, ...array_fill(0, count($b['cari']), "%{$c->q}%")];
            }
            $from = $dasar.' '.($b['group'] ?? '');
            // baris Total di bawah tabel (mis. jumlah faktur dan nominal semua metode)
            $b['total_row'] = isset($b['jumlah']) && ! $semua ? DB::selectOne("SELECT {$b['jumlah']} $dasar", $bind) : null;
            $b['data'] = $semua
                ? ['rows' => DB::select("SELECT {$b['select']} $from ORDER BY {$b['order']} LIMIT ".($b['maks'] ?? 50000), $bind)]
                : Page::grup($b['select'], $from, $bind, $b['order'], (int) ($halaman[$i] ?? 1), $b['per'] ?? null, $b['maks'] ?? null, "p$i");
            $b['tetap'] = isset($b['per']);   // per diisi di definisi laporan = jumlah baris dikunci, pilihan 10/50/Semua disembunyikan
            unset($b['from'], $b['where'], $b['group'], $b['bind'], $b['select'], $b['order'], $b['jumlah']);
        }

        return $d;
    }

    // ---------------------------------------------------------------- bantuan

    // WHERE faktur pada rentang + cabang; $status = syarat status faktur
    private static function jual(LaporanCtx $c, string $status = "s.status = 'completed'"): array
    {
        [$cs, $cb] = $c->cab('s.branch_id');

        return ["WHERE $status AND s.sold_at >= ? AND s.sold_at < ?$cs", [$c->a, $c->b, ...$cb]];
    }

    private const METODE = "(SELECT GROUP_CONCAT(m.name ORDER BY p.id SEPARATOR ' + ') FROM sale_payments p JOIN payment_methods m ON m.id = p.payment_method_id WHERE p.sale_id = s.id)";
    private const URUT_METODE = "FIELD(m.type, 'cash', 'qris', 'edc', 'transfer', 'voucher', 'point'), m.name";

    private static function satu(string $sql, array $bind): ?object
    {
        return DB::selectOne($sql, $bind);
    }

    // Baris daftar faktur (dipakai harian, rentang, daftar faktur)
    private static function fakturBagian(string $judul, string $where, array $bind, bool $lengkap, bool $status = false, bool $aksi = false): array
    {
        $kolom = [['invoice_no', 'Faktur', 'faktur'], $lengkap ? ['sold_at', 'Tanggal', 'tgl'] : ['sold_at', 'Jam', 'jam'], ['customer', 'Customer'], ['phone', 'No HP', 'hp']];
        $lengkap && $kolom[] = ['cabang', 'Cabang'];
        $kolom[] = ['metode', 'Metode'];
        $kolom[] = ['grand_total', 'Total', 'rpb'];
        $status && $kolom[] = ['status', 'Status', 'status'];
        $aksi && $kolom[] = ['aksi', 'Aksi', 'struk'];

        return ['judul' => $judul, 'noun' => 'faktur', 'cariPh' => 'Cari faktur, nama, atau HP', 'cari' => ['s.invoice_no', 'c.name', 'c.phone'], 'kolom' => $kolom,
            'select' => "s.id AS sale_id, s.invoice_no, s.sold_at, COALESCE(c.name, 'Umum') AS customer, c.phone, b.name AS cabang, ".self::METODE.' AS metode, s.grand_total, s.status',
            'from' => 'FROM sales s JOIN branches b ON b.id = s.branch_id LEFT JOIN customers c ON c.id = s.customer_id', 'where' => $where, 'bind' => $bind, 'order' => 's.sold_at DESC, s.id DESC'];
    }

    // ---------------------------------------------------------------- Keuangan

    private static function r_harian(LaporanCtx $c): array
    {
        [$w, $b] = self::jual($c);
        $k = self::satu("SELECT COUNT(*) AS n, CAST(COALESCE(SUM(s.subtotal - s.discount_total), 0) AS SIGNED) AS bersih, CAST(COALESCE(SUM(s.discount_total), 0) AS SIGNED) AS diskon, CAST(COALESCE(SUM(s.grand_total), 0) AS SIGNED) AS total FROM sales s $w", $b);
        $baris = self::satu("SELECT COUNT(*) AS n FROM sale_items i JOIN sales s ON s.id = i.sale_id $w AND i.discount > 0", $b)->n;
        // pembanding: jumlah faktur hari sebelumnya
        $kemarin = Carbon::parse($c->dari)->subDay();
        [$pa, $pb] = Periode::utc($kemarin->toDateString(), $kemarin->toDateString());
        [$cs, $cb] = $c->cab('s.branch_id');
        $lalu = self::satu("SELECT COUNT(*) AS n FROM sales s WHERE s.status = 'completed' AND s.sold_at >= ? AND s.sold_at < ?$cs", [$pa, $pb, ...$cb])->n;
        $nama = self::HARI[$kemarin->dayOfWeek];
        $selisih = $k->n - $lalu;

        return [
            'kpi' => [
                ['Jumlah faktur', $k->n, 'num', $selisih === 0 ? "sama dengan $nama" : sprintf('%+d dari %s', $selisih, $nama), 'kasir', 'pri'],
                ['Penjualan bersih', $k->bersih, 'rp', 'setelah diskon', 'cash', 'green'],
                ['Diskon', $k->diskon, 'rp', "$baris baris", 'tag', 'gold'],
                ['Total diterima', $k->total, 'rp', 'termasuk pajak & SC', 'card', 'red'],
            ],
            'tata' => ['1fr', '2fr'],
            'bagian' => [
                ['judul' => 'Per metode bayar', 'ket' => 'Voucher dan poin (abu-abu) = penggunaan, bukan uang', 'noun' => 'metode', 'kolom' => [['name', 'Metode', 'b'], ['n', 'Faktur', 'num'], ['total', 'Total', 'rpr']],
                    'select' => "m.name, m.type IN ('voucher', 'point') AS redup, COUNT(*) AS n, CAST(SUM(p.amount) AS SIGNED) AS total",
                    'from' => 'FROM sale_payments p JOIN sales s ON s.id = p.sale_id JOIN payment_methods m ON m.id = p.payment_method_id', 'where' => $w, 'bind' => $b, 'group' => 'GROUP BY m.id, m.name, m.type', 'order' => self::URUT_METODE,
                    'jumlah' => 'COUNT(*) AS n, CAST(COALESCE(SUM(p.amount), 0) AS SIGNED) AS total'],
                self::fakturBagian('Daftar faktur', $w, $b, false, false, true),
            ],
        ];
    }

    private static function r_rentang(LaporanCtx $c): array
    {
        [$w, $b] = self::jual($c);
        $k = self::satu("SELECT COUNT(*) AS n, CAST(COALESCE(SUM(s.subtotal - s.discount_total), 0) AS SIGNED) AS bersih, CAST(COALESCE(SUM(s.discount_total), 0) AS SIGNED) AS diskon, CAST(COALESCE(SUM(s.grand_total), 0) AS SIGNED) AS total FROM sales s $w", $b);

        return [
            'kpi' => [['Jumlah faktur', $k->n, 'num', 'faktur selesai'], ['Penjualan bersih', $k->bersih, 'rp', 'setelah diskon'], ['Diskon', $k->diskon, 'rp', 'semua baris'], ['Total diterima', $k->total, 'rp', 'termasuk pajak & SC']],
            'bagian' => [self::fakturBagian('Daftar faktur', $w, $b, true)],
        ];
    }

    private static function r_keuangan(LaporanCtx $c): array
    {
        [$w, $b] = self::jual($c);
        $k = self::satu("SELECT COUNT(*) AS n, CAST(COALESCE(SUM(s.subtotal - s.discount_total), 0) AS SIGNED) AS bersih, CAST(COALESCE(SUM(s.discount_total), 0) AS SIGNED) AS diskon, CAST(COALESCE(SUM(s.tax_total + s.service_total), 0) AS SIGNED) AS pajak, CAST(COALESCE(SUM(s.grand_total), 0) AS SIGNED) AS total FROM sales s $w", $b);

        return [
            'kpi' => [['Penjualan bersih', $k->bersih, 'rp', "{$k->n} faktur"], ['Diskon', $k->diskon, 'rp', 'diberikan'], ['Pajak & service', $k->pajak, 'rp', 'dipungut'], ['Total diterima', $k->total, 'rp', 'penjualan bersih + pajak & SC']],
            'bagian' => [self::ringkasanKeuangan($c), ['judul' => 'Per hari', 'kolom' => [['tgl', 'Tanggal', 'tgld'], ['faktur', 'Faktur', 'num'], ['kotor', 'Penjualan kotor', 'rp'], ['diskon', 'Diskon', 'rp'], ['bersih', 'Penjualan bersih', 'rp'], ['sc', 'Service', 'rp'], ['pajak', 'Pajak', 'rp'], ['voucher', 'Voucher', 'rp'], ['poin', 'Poin', 'rp'], ['total', 'Total', 'rp']],
                'select' => 'DATE(DATE_ADD(s.sold_at, INTERVAL 7 HOUR)) AS tgl, COUNT(*) AS faktur, CAST(SUM(s.subtotal) AS SIGNED) AS kotor, CAST(SUM(s.discount_total) AS SIGNED) AS diskon, CAST(SUM(s.subtotal - s.discount_total) AS SIGNED) AS bersih, CAST(SUM(s.service_total) AS SIGNED) AS sc, CAST(SUM(s.tax_total) AS SIGNED) AS pajak, CAST(SUM(COALESCE(x.v, 0)) AS SIGNED) AS voucher, CAST(SUM(COALESCE(x.pt, 0)) AS SIGNED) AS poin, CAST(SUM(s.grand_total) AS SIGNED) AS total',
                'from' => "FROM sales s LEFT JOIN (SELECT p.sale_id, SUM(CASE WHEN m.type = 'voucher' THEN p.amount ELSE 0 END) AS v, SUM(CASE WHEN m.type = 'point' THEN p.amount ELSE 0 END) AS pt FROM sale_payments p JOIN payment_methods m ON m.id = p.payment_method_id GROUP BY p.sale_id) x ON x.sale_id = s.id",
                'where' => $w, 'bind' => $b, 'group' => 'GROUP BY DATE(DATE_ADD(s.sold_at, INTERVAL 7 HOUR))', 'order' => 'tgl DESC']],
        ];
    }

    private static function r_pembayaran(LaporanCtx $c): array
    {
        [$w, $b] = self::jual($c);
        $k = self::satu("SELECT CAST(COALESCE(SUM(CASE WHEN m.type NOT IN ('voucher', 'point') THEN p.amount END), 0) AS SIGNED) AS uang, CAST(COALESCE(SUM(CASE WHEN m.type = 'voucher' THEN p.amount END), 0) AS SIGNED) AS voucher, CAST(COALESCE(SUM(CASE WHEN m.type = 'point' THEN p.amount END), 0) AS SIGNED) AS poin, COUNT(*) AS n FROM sale_payments p JOIN sales s ON s.id = p.sale_id JOIN payment_methods m ON m.id = p.payment_method_id $w", $b);

        return [
            'kpi' => [['Uang diterima', $k->uang, 'rp', 'tunai, QRIS, EDC, transfer'], ['Pemakaian voucher', $k->voucher, 'rp', 'bukan uang'], ['Pemakaian poin', $k->poin, 'rp', 'bukan uang'], ['Jumlah pembayaran', $k->n, 'num', 'semua metode']],
            'bagian' => [['judul' => 'Per metode bayar', 'ket' => 'Voucher dan poin = penggunaan, bukan uang', 'kolom' => [['name', 'Metode', 'txt', 'ket'], ['jenis', 'Jenis'], ['n', 'Jumlah', 'num'], ['total', 'Total', 'rpbar']],
                'select' => "m.name, CASE m.type WHEN 'cash' THEN 'Tunai' WHEN 'qris' THEN 'QRIS' WHEN 'edc' THEN 'EDC' WHEN 'transfer' THEN 'Transfer' WHEN 'voucher' THEN 'Voucher' ELSE 'Poin' END AS jenis, CASE WHEN m.type IN ('voucher', 'point') THEN 'penggunaan' END AS ket, COUNT(*) AS n, CAST(SUM(p.amount) AS SIGNED) AS total",
                'from' => 'FROM sale_payments p JOIN sales s ON s.id = p.sale_id JOIN payment_methods m ON m.id = p.payment_method_id', 'where' => $w, 'bind' => $b, 'group' => 'GROUP BY m.id, m.name, m.type', 'order' => self::URUT_METODE]],
        ];
    }

    private static function r_diskon(LaporanCtx $c): array
    {
        [$w, $b] = self::jual($c);
        $k = self::satu("SELECT COUNT(*) AS n, CAST(COALESCE(SUM(i.discount), 0) AS SIGNED) AS total FROM sale_items i JOIN sales s ON s.id = i.sale_id $w AND i.discount > 0", $b);

        return [
            'kpi' => [['Total diskon', $k->total, 'rp', 'semua jenis'], ['Baris berdiskon', $k->n, 'num', 'item faktur']],
            'bagian' => [['judul' => 'Per jenis diskon', 'kolom' => [['jenis', 'Jenis diskon'], ['baris', 'Baris', 'num'], ['total', 'Total diskon', 'rpbar']],
                'select' => "CASE i.discount_kind WHEN 'member' THEN 'Diskon member' WHEN 'birthday' THEN 'Ulang tahun' WHEN 'manual' THEN 'Diskon manual' ELSE COALESCE(dt.name, 'Diskon preset') END AS jenis, COUNT(*) AS baris, CAST(SUM(i.discount) AS SIGNED) AS total",
                'from' => 'FROM sale_items i JOIN sales s ON s.id = i.sale_id LEFT JOIN discount_types dt ON dt.id = i.discount_type_id', 'where' => "$w AND i.discount > 0", 'bind' => $b, 'group' => 'GROUP BY i.discount_kind, i.discount_type_id, dt.name', 'order' => 'total DESC']],
        ];
    }

    // ---------------------------------------------------------------- Penjualan

    private static function r_performa(LaporanCtx $c): array
    {
        [$w, $b] = self::jual($c);
        $k = self::satu("SELECT CAST(COALESCE(SUM(i.qty), 0) AS SIGNED) AS n, CAST(COALESCE(SUM(i.net_amount), 0) AS SIGNED) AS omzet, COUNT(DISTINCT i.therapist_id) AS terapis, COUNT(DISTINCT t.branch_id) AS cabang FROM sale_items i JOIN sales s ON s.id = i.sale_id LEFT JOIN therapists t ON t.id = i.therapist_id $w AND i.item_type = 'service'", $b);
        $bersih = (int) self::satu("SELECT COALESCE(SUM(s.subtotal - s.discount_total), 0) AS v FROM sales s $w", $b)->v;
        // pembanding: rentang sama panjang tepat sebelum rentang ini
        $hari = Carbon::parse($c->dari)->diffInDays(Carbon::parse($c->sampai)) + 1;
        [$pa, $pb] = Periode::utc(Carbon::parse($c->dari)->subDays($hari)->toDateString(), Carbon::parse($c->dari)->subDay()->toDateString());
        [$cs, $cb] = $c->cab('s.branch_id');
        $lalu = (int) self::satu("SELECT COALESCE(SUM(i.qty), 0) AS n FROM sale_items i JOIN sales s ON s.id = i.sale_id WHERE s.status = 'completed' AND i.item_type = 'service' AND s.sold_at >= ? AND s.sold_at < ?$cs", [$pa, $pb, ...$cb])->n;
        $pct = $lalu ? round(($k->n - $lalu) / $lalu * 100, 1) : null;
        $dasar = 'FROM sale_items i JOIN sales s ON s.id = i.sale_id';
        $hitung = 'CAST(SUM(i.qty) AS SIGNED) AS n, CAST(SUM(i.net_amount) AS SIGNED) AS omzet, CAST(SUM(i.net_amount) / SUM(i.qty) AS SIGNED) AS rata';

        return [
            'kpi' => [
                ['Treatment terjual', $k->n, 'num', $pct === null ? 'belum ada pembanding' : ($pct >= 0 ? '+' : '').number_format($pct, 1, ',', '.').'% dari periode lalu', 'leaf', 'pri'],
                ['Omzet treatment', $k->omzet, 'rpr', ($bersih ? round($k->omzet / $bersih * 100) : 0).'% dari penjualan', 'cash', 'green'],
                ['Rata-rata per treatment', $k->n ? intdiv($k->omzet, $k->n) : 0, 'rp', 'omzet / jumlah', 'tag', 'gold'],
                ['Terapis bertugas', $k->terapis, 'num', "di {$k->cabang} cabang", 'user', 'red'],
            ],
            'tata' => ['1fr', '1fr'],
            'bagian' => [
                ['judul' => 'Per treatment', 'tipe' => 'bar', 'toggle' => ['omzet' => 'Omzet', 'jumlah' => 'Jumlah'], 'noun' => 'layanan', 'per' => 8, 'kolom' => [['nama', 'Treatment'], ['n', 'Jumlah', 'num'], ['omzet', 'Omzet', 'rp'], ['rata', 'Rata-rata', 'rp']],
                    'select' => "COALESCE(sv.name, i.item_name) AS nama, $hitung", 'from' => "$dasar LEFT JOIN service_variants v ON v.id = i.item_id LEFT JOIN services sv ON sv.id = v.service_id",
                    'where' => "$w AND i.item_type = 'service'", 'bind' => $b, 'group' => 'GROUP BY COALESCE(sv.name, i.item_name)', 'order' => $c->filter === 'jumlah' ? 'n DESC, omzet DESC' : 'omzet DESC, n DESC'],
                ['judul' => 'Per terapis', 'noun' => 'terapis', 'kolom' => [['nama', 'Terapis', 'b', 'cabang'], ['n', 'Treatment', 'num'], ['omzet', 'Omzet', 'rpb'], ['rata', 'Rata-rata', 'rp']],
                    'select' => "t.name AS nama, REPLACE(b.name, 'Kimaya Experience ', '') AS cabang, $hitung", 'from' => "$dasar JOIN therapists t ON t.id = i.therapist_id JOIN branches b ON b.id = t.branch_id",
                    'where' => "$w AND i.item_type = 'service'", 'bind' => $b, 'group' => 'GROUP BY t.id, t.name, b.name', 'order' => 'omzet DESC'],
            ],
        ];
    }

    private static function r_percs(LaporanCtx $c): array
    {
        [$w, $b] = self::jual($c);
        $k = self::satu("SELECT COUNT(*) AS n, COUNT(DISTINCT s.cashier_id) AS akun, CAST(COALESCE(SUM(s.grand_total), 0) AS SIGNED) AS total FROM sales s $w", $b);

        return [
            'kpi' => [['Faktur', $k->n, 'num', 'faktur selesai'], ['Total penjualan', $k->total, 'rp', 'termasuk pajak & SC'], ['Akun pembuat faktur', $k->akun, 'num', 'CS dan Admin']],
            'bagian' => [['judul' => 'Per akun', 'kolom' => [['nama', 'Akun', 'txt', 'role'], ['cabang', 'Cabang'], ['faktur', 'Faktur', 'num'], ['total', 'Total', 'rpbar']],
                'select' => "u.name AS nama, UPPER(u.role) AS role, COALESCE(MIN(b.name), 'Semua cabang') AS cabang, COUNT(*) AS faktur, CAST(SUM(s.grand_total) AS SIGNED) AS total",
                'from' => 'FROM sales s JOIN users u ON u.id = s.cashier_id LEFT JOIN branches b ON b.id = s.branch_id', 'where' => $w, 'bind' => $b, 'group' => 'GROUP BY u.id, u.name, u.role', 'order' => 'total DESC']],
        ];
    }

    private static function perJamHari(LaporanCtx $c): array
    {
        [$w, $b] = self::jual($c);
        $k = self::satu("SELECT COUNT(*) AS n, CAST(COALESCE(SUM(s.grand_total), 0) AS SIGNED) AS total FROM sales s $w", $b);
        $jam = 'HOUR(DATE_ADD(s.sold_at, INTERVAL 7 HOUR))';
        $label = "CONCAT(LPAD($jam, 2, '0'), '.00 - ', LPAD($jam, 2, '0'), '.59')";   // GROUP BY memakai ekspresi yang sama dengan SELECT

        return [
            'kpi' => [['Faktur', $k->n, 'num', 'faktur selesai'], ['Total penjualan', $k->total, 'rp', 'jam dalam waktu lokal (WIB)']],
            'bagian' => [['judul' => 'Per jam', 'kolom' => [['jam', 'Jam'], ['faktur', 'Faktur', 'num'], ['total', 'Total', 'rpbar']], 'per' => 24,
                'select' => "$label AS jam, COUNT(*) AS faktur, CAST(SUM(s.grand_total) AS SIGNED) AS total",
                'from' => 'FROM sales s', 'where' => $w, 'bind' => $b, 'group' => "GROUP BY $label", 'order' => 'jam']],
        ];
    }

    private static function r_void(LaporanCtx $c): array
    {
        [$w, $b] = self::jual($c, "s.status = 'void'");
        $k = self::satu("SELECT COUNT(*) AS n, CAST(COALESCE(SUM(s.grand_total), 0) AS SIGNED) AS total, SUM(s.refund_status = 'pending') AS tunggu, SUM(s.refund_status = 'refunded') AS refund FROM sales s $w", $b);

        return [
            'kpi' => [['Faktur di-void', $k->n, 'num', 'periode ini'], ['Nilai di-void', $k->total, 'rp', 'total faktur'], ['Refund menunggu', (int) $k->tunggu, 'num', 'uang belum dikembalikan'], ['Sudah refund', (int) $k->refund, 'num', 'uang sudah dikembalikan']],
            'bagian' => [['judul' => 'Faktur di-void', 'kolom' => [['invoice_no', 'Faktur', 'faktur'], ['sold_at', 'Tanggal', 'tgl'], ['customer', 'Customer'], ['phone', 'No HP', 'hp'], ['cabang', 'Cabang'], ['grand_total', 'Total', 'rp'], ['alasan', 'Alasan'], ['refund', 'Refund'], ['oleh', 'Di-void oleh']], 'cari' => ['s.invoice_no', 'c.name', 'c.phone'],
                'select' => "s.id AS sale_id, s.invoice_no, s.sold_at, COALESCE(c.name, 'Umum') AS customer, c.phone, b.name AS cabang, s.grand_total, r.reason AS alasan, CASE s.refund_status WHEN 'none' THEN '-' WHEN 'pending' THEN 'Menunggu' ELSE 'Sudah refund' END AS refund, u.name AS oleh",
                'from' => "FROM sales s JOIN branches b ON b.id = s.branch_id LEFT JOIN customers c ON c.id = s.customer_id LEFT JOIN sale_requests r ON r.sale_id = s.id AND r.status = 'approved' LEFT JOIN users u ON u.id = r.decided_by",
                'where' => $w, 'bind' => $b, 'order' => 's.sold_at DESC']],
        ];
    }

    private static function r_faktur(LaporanCtx $c): array
    {
        [$w, $b] = self::jual($c, "s.status IN ('completed', 'void')");
        $k = self::satu("SELECT COUNT(*) AS n, SUM(s.status = 'void') AS void, CAST(COALESCE(SUM(CASE WHEN s.status = 'completed' THEN s.grand_total END), 0) AS SIGNED) AS total FROM sales s $w", $b);

        return [
            'kpi' => [['Faktur', $k->n, 'num', 'termasuk void'], ['Di-void', (int) $k->void, 'num', 'tidak dihitung di total'], ['Total faktur selesai', $k->total, 'rp', 'tanpa void']],
            'bagian' => [self::fakturBagian('Daftar faktur', $w, $b, true, true)],
        ];
    }

    // ---------------------------------------------------------------- Inventori

    private static function r_stok(LaporanCtx $c): array
    {
        [$cs, $cb] = $c->cab('b.id');
        $from = "FROM products p CROSS JOIN (SELECT * FROM branches WHERE kind = 'outlet') b LEFT JOIN product_stocks ps ON ps.product_id = p.id AND ps.branch_id = b.id";
        $where = "WHERE p.is_active = 1$cs";
        $n = array_column(DB::select('SELECT '.Stok::STATUS." AS status, COUNT(*) AS n $from $where GROUP BY status", $cb), 'n', 'status');
        $filter = in_array($c->filter, ['aman', 'menipis', 'habis', 'minus'], true) ? ' AND '.Stok::STATUS.' = ?' : '';

        return [
            'kpi' => [['Baris stok', array_sum($n), 'num', 'produk x cabang'], ['Menipis', $n['menipis'] ?? 0, 'num', 'di bawah minimum'], ['Habis', $n['habis'] ?? 0, 'num', 'stok 0'], ['Minus', $n['minus'] ?? 0, 'num', 'perlu opname']],
            'filter' => ['Semua status', ['aman' => 'Aman', 'menipis' => 'Menipis', 'habis' => 'Habis', 'minus' => 'Minus']],
            'bagian' => [['judul' => 'Stok per cabang', 'kolom' => [['nama', 'Produk', 'txt', 'sku'], ['cabang', 'Cabang'], ['qty', 'Stok', 'num'], ['unit', 'Satuan'], ['min_stock', 'Minimum', 'num'], ['status', 'Status', 'status']], 'cari' => ['p.name', 'p.sku'],
                'select' => 'p.name AS nama, p.sku, b.name AS cabang, COALESCE(ps.qty, 0) AS qty, p.unit, p.min_stock, '.Stok::STATUS.' AS status',
                'from' => $from, 'where' => $where.$filter, 'bind' => [...$cb, ...($filter ? [$c->filter] : [])], 'order' => 'p.name, b.name']],
        ];
    }

    private static function r_gerak(LaporanCtx $c): array
    {
        [$cs, $cb] = $c->cab('m.branch_id');
        $w = "WHERE m.created_at >= ? AND m.created_at < ?$cs";
        $b = [$c->a, $c->b, ...$cb];
        $jenis = ['restock' => 'Restock', 'sale' => 'Terjual', 'usage' => 'Terpakai', 'void' => 'Void', 'adjust' => 'Koreksi', 'opname' => 'Opname'];
        $n = array_column(DB::select("SELECT m.type, COUNT(*) AS n, CAST(SUM(m.qty) AS SIGNED) AS qty FROM stock_movements m $w GROUP BY m.type", $b), null, 'type');
        $filter = isset($jenis[$c->filter]) ? ' AND m.type = ?' : '';
        $faktur = self::satu("SELECT COUNT(DISTINCT m.sale_id) AS n FROM stock_movements m $w AND m.type = 'usage'", $b)->n;
        $koreksi = self::satu("SELECT COUNT(DISTINCT p.unit) AS u, MIN(p.unit) AS unit FROM stock_movements m JOIN products p ON p.id = m.product_id $w AND m.type IN ('adjust', 'opname')", $b);
        $selisih = ($n['adjust']->qty ?? 0) + ($n['opname']->qty ?? 0);

        return [
            'kpi' => [
                ['Restock', $n['restock']->qty ?? 0, 'item', ($n['restock']->n ?? 0).' kali restock', 'produk', 'green'],
                ['Terjual', $n['sale']->qty ?? 0, 'item', 'produk jual di kasir', 'kasir', 'pri'],
                ['Bahan terpakai', $n['usage']->qty ?? 0, 'item', "dari $faktur faktur", 'leaf', 'purple'],
                ['Koreksi & opname', ($n['adjust']->n ?? 0) + ($n['opname']->n ?? 0), 'kali', 'selisih '.($selisih > 0 ? '+' : '').$selisih.($koreksi->u == 1 ? " {$koreksi->unit}" : ''), 'tag', 'gold'],
            ],
            'filter' => ['Semua', $jenis],
            'bagian' => [['judul' => 'Mutasi stok', 'noun' => 'mutasi', 'cariPh' => 'Cari produk atau SKU', 'kolom' => [['created_at', 'Waktu', 'tglp'], ['nama', 'Produk', 'b', 'sku'], ['jenis', 'Jenis', 'jenis'], ['jumlah', 'Jumlah', 'tanda'], ['sisa', 'Stok setelah', 'sisa'], ['ref', 'Referensi', 'ref'], ['oleh', 'Oleh']], 'cari' => ['p.name', 'p.sku'],
                'select' => "m.sale_id, m.created_at, p.name AS nama, p.sku, b.name AS cabang, CASE m.type WHEN 'restock' THEN 'Restock' WHEN 'sale' THEN 'Terjual' WHEN 'usage' THEN 'Terpakai' WHEN 'void' THEN 'Void' WHEN 'adjust' THEN 'Koreksi' ELSE 'Opname' END AS jenis, CONCAT(IF(m.qty > 0, '+', ''), m.qty, ' ', p.unit) AS jumlah, CONCAT(m.balance, ' ', p.unit) AS sisa, COALESCE(sl.invoice_no, m.note) AS ref, COALESCE(u.name, '-') AS oleh",
                'from' => 'FROM stock_movements m JOIN products p ON p.id = m.product_id JOIN branches b ON b.id = m.branch_id LEFT JOIN sales sl ON sl.id = m.sale_id LEFT JOIN users u ON u.id = m.user_id',
                'where' => $w.$filter, 'bind' => [...$b, ...($filter ? [$c->filter] : [])], 'order' => 'm.created_at DESC, m.id DESC']],
        ];
    }

    private static function r_konsumsi(LaporanCtx $c): array
    {
        [$cs, $cb] = $c->cab('m.branch_id');
        $w = "WHERE m.type IN ('usage', 'sale', 'void') AND m.created_at >= ? AND m.created_at < ?$cs";
        $b = [$c->a, $c->b, ...$cb];
        $k = self::satu("SELECT COUNT(DISTINCT m.product_id) AS produk, COUNT(DISTINCT m.sale_id) AS faktur FROM stock_movements m $w", $b);

        return [
            'kpi' => [['Produk terpakai', $k->produk, 'num', 'jenis produk'], ['Faktur', $k->faktur, 'num', 'yang memotong stok']],
            'bagian' => [['judul' => 'Pemakaian bersih', 'ket' => 'Bahan treatment, pilihan produk, dan produk terjual; void mengembalikan', 'kolom' => [['nama', 'Produk', 'txt', 'sku'], ['cabang', 'Cabang'], ['terpakai', 'Terpakai', 'num'], ['unit', 'Satuan'], ['faktur', 'Faktur', 'num'], ['stok', 'Stok sekarang', 'num']], 'cari' => ['p.name', 'p.sku'],
                'select' => 'p.name AS nama, p.sku, b.name AS cabang, CAST(-SUM(m.qty) AS SIGNED) AS terpakai, p.unit, COUNT(DISTINCT m.sale_id) AS faktur, COALESCE(ps.qty, 0) AS stok',
                'from' => 'FROM stock_movements m JOIN products p ON p.id = m.product_id JOIN branches b ON b.id = m.branch_id LEFT JOIN product_stocks ps ON ps.product_id = m.product_id AND ps.branch_id = m.branch_id',
                'where' => $w, 'bind' => $b, 'group' => 'GROUP BY m.product_id, m.branch_id, p.name, p.sku, p.unit, b.name, ps.qty', 'order' => 'terpakai DESC']],
        ];
    }

    // ---------------------------------------------------------------- Voucher

    private static function r_vjual(LaporanCtx $c): array
    {
        [$w, $b] = self::jual($c);
        $w .= " AND vc.source = 'sold'";
        $k = self::satu("SELECT COUNT(*) AS n, CAST(COALESCE(SUM(vc.price), 0) AS SIGNED) AS total FROM voucher_codes vc JOIN sales s ON s.id = vc.sale_id $w", $b);

        return [
            'kpi' => [['Kode terjual', $k->n, 'num', 'faktur selesai'], ['Nilai penjualan', $k->total, 'rp', 'harga jual voucher']],
            'bagian' => [['judul' => 'Voucher terjual', 'kolom' => [['invoice_no', 'Faktur', 'faktur'], ['sold_at', 'Tanggal', 'tgl'], ['customer', 'Customer'], ['phone', 'No HP', 'hp'], ['voucher', 'Voucher', 'txt', 'code'], ['cabang', 'Cabang'], ['price', 'Nilai', 'rp']], 'cari' => ['s.invoice_no', 'c.name', 'c.phone', 'vc.name', 'vc.code'],
                'select' => "s.id AS sale_id, s.invoice_no, s.sold_at, COALESCE(c.name, 'Umum') AS customer, c.phone, vc.name AS voucher, vc.code, b.name AS cabang, vc.price",
                'from' => 'FROM voucher_codes vc JOIN sales s ON s.id = vc.sale_id JOIN branches b ON b.id = s.branch_id LEFT JOIN customers c ON c.id = s.customer_id', 'where' => $w, 'bind' => $b, 'order' => 's.sold_at DESC, vc.id']],
        ];
    }

    private static function r_vtukar(LaporanCtx $c): array
    {
        [$cs, $cb] = $c->cab('s.branch_id');
        // satu baris per pembayaran voucher: Gift Voucher bisa dipakai di beberapa faktur (used_sale_id hanya faktur terakhir)
        $w = "WHERE s.status = 'completed' AND s.sold_at >= ? AND s.sold_at < ?$cs";
        $b = [$c->a, $c->b, ...$cb];
        $from = 'FROM sale_payments p JOIN voucher_codes vc ON vc.id = p.voucher_code_id JOIN sales s ON s.id = p.sale_id JOIN branches b ON b.id = s.branch_id';
        $k = self::satu("SELECT COUNT(DISTINCT vc.id) AS n, CAST(COALESCE(SUM(p.amount), 0) AS SIGNED) AS total $from $w", $b);

        return [
            'kpi' => [['Kode dipakai', $k->n, 'num', 'faktur selesai'], ['Nilai potongan', $k->total, 'rp', 'yang menjadi pembayaran']],
            'bagian' => [['judul' => 'Penukaran voucher', 'kolom' => [['code', 'Kode', 'txt', 'voucher'], ['sold_at', 'Tanggal pakai', 'tgl'], ['cabang', 'Cabang'], ['invoice_no', 'Faktur', 'faktur'], ['amount', 'Nilai potongan', 'rp']], 'cari' => ['vc.code', 'vc.name', 's.invoice_no'],
                'select' => 'vc.code, vc.name AS voucher, s.sold_at, b.name AS cabang, s.id AS sale_id, s.invoice_no, p.amount',
                'from' => $from, 'where' => $w, 'bind' => $b, 'order' => 's.sold_at DESC, p.id DESC']],
        ];
    }

    private static function r_vsaldo(LaporanCtx $c): array
    {
        $cabang = $c->cabang ? ' AND (vc.sale_id IS NULL OR s.branch_id = ?)' : '';   // kode gratis tidak terikat cabang
        $w = "WHERE vc.status = 'active' AND vc.expires_on >= ?$cabang";
        $b = [Jadwal::hariIni(), ...($c->cabang ? [$c->cabang] : [])];
        $from = 'FROM voucher_codes vc LEFT JOIN sales s ON s.id = vc.sale_id LEFT JOIN customers cu ON cu.id = vc.customer_id';
        $k = self::satu("SELECT COUNT(*) AS n, CAST(COALESCE(SUM(COALESCE(vc.balance, vc.price)), 0) AS SIGNED) AS total, CAST(COALESCE(SUM(vc.balance), 0) AS SIGNED) AS gift $from $w", $b);

        return [
            'kpi' => [['Kode aktif', $k->n, 'num', 'belum dipakai, belum kedaluwarsa'], ['Nilai belum terpakai', $k->total, 'rp', 'harga jual kode yang dijual + sisa saldo Gift'], ['Saldo Gift beredar', $k->gift, 'rp', 'sisa saldo Gift Voucher, dijual dan gratis']],
            'bagian' => [['judul' => 'Kode aktif', 'kolom' => [['code', 'Kode'], ['voucher', 'Voucher'], ['expires_on', 'Berlaku sampai', 'tgld'], ['asal', 'Asal'], ['pemilik', 'Pemilik'], ['phone', 'No HP', 'hp'], ['price', 'Nilai', 'rp']], 'cari' => ['vc.code', 'vc.name', 'vc.recipient_name', 'cu.name', 'vc.recipient_phone', 'cu.phone'],
                'select' => "vc.code, vc.name AS voucher, vc.expires_on, IF(vc.source = 'sold', 'Dijual', 'Gratis') AS asal, COALESCE(vc.recipient_name, cu.name, '-') AS pemilik, COALESCE(vc.recipient_phone, cu.phone) AS phone, COALESCE(vc.balance, vc.price) AS price",
                'from' => $from, 'where' => $w, 'bind' => $b, 'order' => 'vc.expires_on, vc.id']],
        ];
    }

    // ---------------------------------------------------------------- Agenda

    private const LAYANAN = "(SELECT GROUP_CONCAT(v.name ORDER BY i.start_at, i.id SEPARATOR ', ') FROM appointment_items i JOIN service_variants v ON v.id = i.variant_id WHERE i.appointment_id = a.id)";
    private const STATUS_AGENDA = "CASE a.status WHEN 'booked' THEN 'Terkonfirmasi' WHEN 'arrived' THEN 'Hadir' WHEN 'in_progress' THEN 'Dilayani' WHEN 'done' THEN 'Selesai' WHEN 'cancelled' THEN 'Dibatalkan' ELSE 'Tidak datang' END";

    private static function r_batal(LaporanCtx $c): array
    {
        [$cs, $cb] = $c->cab('a.branch_id');
        $w = "WHERE a.status IN ('cancelled', 'no_show') AND a.start_at >= ? AND a.start_at < ?$cs";
        $b = [$c->a, $c->b, ...$cb];
        $k = self::satu("SELECT COUNT(*) AS n, SUM(a.status = 'cancelled') AS batal, SUM(a.status = 'no_show') AS noshow FROM appointments a $w", $b);

        return [
            'kpi' => [['Agenda gagal', $k->n, 'num', 'batal + tidak datang'], ['Dibatalkan', (int) $k->batal, 'num', 'oleh CS'], ['Tidak datang', (int) $k->noshow, 'num', 'no-show']],
            'bagian' => [
                ['judul' => 'Alasan terbanyak', 'kolom' => [['alasan', 'Alasan'], ['n', 'Agenda', 'numbar']],
                    'select' => "COALESCE(r.name, '(tanpa alasan)') AS alasan, COUNT(*) AS n", 'from' => 'FROM appointments a LEFT JOIN cancellation_reasons r ON r.id = a.cancel_reason_id', 'where' => $w, 'bind' => $b, 'group' => 'GROUP BY r.id, r.name', 'order' => 'n DESC'],
                ['judul' => 'Daftar agenda', 'kolom' => [['number', 'No agenda'], ['start_at', 'Tanggal', 'tgl'], ['customer', 'Customer'], ['phone', 'No HP', 'hp'], ['layanan', 'Layanan'], ['cabang', 'Cabang'], ['status', 'Status'], ['alasan', 'Alasan'], ['oleh', 'Dibatalkan oleh']], 'cari' => ['a.number', 'c.name', 'c.phone'],
                    'select' => 'a.number, a.start_at, c.name AS customer, c.phone, '.self::LAYANAN.' AS layanan, b.name AS cabang, '.self::STATUS_AGENDA." AS status, COALESCE(r.name, '-') AS alasan, COALESCE(u.name, '-') AS oleh",
                    'from' => 'FROM appointments a JOIN branches b ON b.id = a.branch_id JOIN customers c ON c.id = a.customer_id LEFT JOIN cancellation_reasons r ON r.id = a.cancel_reason_id LEFT JOIN users u ON u.id = a.cancelled_by', 'where' => $w, 'bind' => $b, 'order' => 'a.start_at DESC'],
            ],
        ];
    }

    private static function r_agenda(LaporanCtx $c): array
    {
        [$cs, $cb] = $c->cab('a.branch_id');
        $status = ['booked' => 'Terkonfirmasi', 'arrived' => 'Hadir', 'in_progress' => 'Dilayani', 'done' => 'Selesai', 'cancelled' => 'Dibatalkan', 'no_show' => 'Tidak datang'];
        $w = "WHERE a.start_at >= ? AND a.start_at < ?$cs";
        $b = [$c->a, $c->b, ...$cb];
        $n = array_column(DB::select("SELECT a.status, COUNT(*) AS n FROM appointments a $w GROUP BY a.status", $b), 'n', 'status');
        $filter = isset($status[$c->filter]) ? ' AND a.status = ?' : '';

        return [
            'kpi' => [['Total agenda', array_sum($n), 'num', 'semua status'], ['Selesai', $n['done'] ?? 0, 'num', 'sudah dibayar'], ['Terkonfirmasi', ($n['booked'] ?? 0) + ($n['arrived'] ?? 0) + ($n['in_progress'] ?? 0), 'num', 'belum selesai'], ['Batal / tidak datang', ($n['cancelled'] ?? 0) + ($n['no_show'] ?? 0), 'num', 'tidak jadi']],
            'filter' => ['Semua status', $status],
            'bagian' => [['judul' => 'Daftar agenda', 'kolom' => [['number', 'No agenda'], ['start_at', 'Tanggal & jam', 'tgl'], ['customer', 'Customer'], ['phone', 'No HP', 'hp'], ['layanan', 'Layanan'], ['terapis', 'Terapis'], ['cabang', 'Cabang'], ['sumber', 'Sumber'], ['status', 'Status'], ['nilai', 'Nilai', 'rp']], 'cari' => ['a.number', 'c.name', 'c.phone'],
                'select' => 'a.number, a.start_at, c.name AS customer, c.phone, '.self::LAYANAN." AS layanan, (SELECT GROUP_CONCAT(t.name ORDER BY t.name SEPARATOR ', ') FROM therapists t WHERE t.id IN (SELECT therapist_id FROM appointment_items WHERE appointment_id = a.id UNION SELECT x.therapist_id FROM appointment_item_therapists x JOIN appointment_items i2 ON i2.id = x.item_id WHERE i2.appointment_id = a.id)) AS terapis, b.name AS cabang, CASE a.source WHEN 'walk_in' THEN 'Walk-in' WHEN 'phone' THEN 'Telepon' WHEN 'wa' THEN 'WhatsApp' ELSE 'Lainnya' END AS sumber, ".self::STATUS_AGENDA.' AS status, (SELECT CAST(SUM(v.base_price) AS SIGNED) FROM appointment_items i JOIN service_variants v ON v.id = i.variant_id WHERE i.appointment_id = a.id) AS nilai',
                'from' => 'FROM appointments a JOIN branches b ON b.id = a.branch_id JOIN customers c ON c.id = a.customer_id', 'where' => $w.$filter, 'bind' => [...$b, ...($filter ? [$c->filter] : [])], 'order' => 'a.start_at DESC']],
        ];
    }

    // ---------------------------------------------------------------- Pelanggan

    private static function r_topbelanja(LaporanCtx $c): array
    {
        [$w, $b] = self::jual($c);
        $w .= ' AND s.customer_id IS NOT NULL';
        $k = self::satu("SELECT COUNT(DISTINCT s.customer_id) AS n, CAST(COALESCE(SUM(s.grand_total), 0) AS SIGNED) AS total FROM sales s $w", $b);

        return [
            'kpi' => [['Pelanggan berbelanja', $k->n, 'num', 'di periode ini'], ['Total belanja', $k->total, 'rp', 'faktur selesai']],
            'bagian' => [['judul' => 'Pembelanja teratas', 'ket' => 'Maksimal 200 pelanggan', 'maks' => 200, 'kolom' => [['nama', 'Pelanggan'], ['phone', 'No HP', 'hp'], ['faktur', 'Faktur', 'num'], ['total', 'Total belanja', 'rp'], ['terakhir', 'Kunjungan terakhir', 'tgl']], 'cari' => ['c.name', 'c.phone'],
                'select' => 'c.name AS nama, c.phone, COUNT(*) AS faktur, CAST(SUM(s.grand_total) AS SIGNED) AS total, MAX(s.sold_at) AS terakhir',
                'from' => 'FROM sales s JOIN customers c ON c.id = s.customer_id', 'where' => $w, 'bind' => $b, 'group' => 'GROUP BY c.id, c.name, c.phone', 'order' => 'total DESC, c.id']],
        ];
    }

    private static function r_retensi(LaporanCtx $c): array
    {
        [$w, $b] = self::jual($c);
        $w .= ' AND s.customer_id IS NOT NULL';
        $from = "FROM sales s JOIN customers c ON c.id = s.customer_id JOIN (SELECT customer_id, MIN(sold_at) AS pertama FROM sales WHERE status = 'completed' GROUP BY customer_id) f ON f.customer_id = s.customer_id";
        $k = self::satu("SELECT COUNT(DISTINCT s.customer_id) AS n, COUNT(DISTINCT CASE WHEN f.pertama >= ? THEN s.customer_id END) AS baru $from $w", [$c->a, ...$b]);

        return [
            'kpi' => [['Pelanggan aktif', $k->n, 'num', 'berbelanja di periode ini'], ['Baru', $k->baru, 'num', 'belanja pertama di periode ini'], ['Kembali', $k->n - $k->baru, 'num', 'sudah pernah belanja sebelumnya']],
            'bagian' => [['judul' => 'Retensi pelanggan', 'kolom' => [['nama', 'Pelanggan'], ['phone', 'No HP', 'hp'], ['pertama', 'Belanja pertama', 'tgl'], ['status', 'Status'], ['faktur', 'Faktur', 'num'], ['total', 'Total', 'rp']], 'cari' => ['c.name', 'c.phone'],
                'select' => "c.name AS nama, c.phone, f.pertama, IF(f.pertama >= '{$c->a}', 'Baru', 'Kembali') AS status, COUNT(*) AS faktur, CAST(SUM(s.grand_total) AS SIGNED) AS total",
                'from' => $from, 'where' => $w, 'bind' => $b, 'group' => 'GROUP BY c.id, c.name, c.phone, f.pertama', 'order' => 'total DESC, c.id']],
        ];
    }

    // ---------------------------------------------------------------- Member & Poin

    private static function r_member(LaporanCtx $c): array
    {
        [$cs, $cb] = $c->cab('ms.branch_id');
        $w = "WHERE c.member_since >= ? AND c.member_since < ?$cs";
        $b = [$c->a, $c->b, ...$cb];
        $from = "FROM customers c LEFT JOIN sales ms ON ms.id = c.member_sale_id LEFT JOIN branches b ON b.id = ms.branch_id LEFT JOIN sale_items mi ON mi.sale_id = ms.id AND mi.item_type = 'membership' LEFT JOIN therapists t ON t.id = COALESCE(ms.cs_id, mi.therapist_id)";
        $n = self::satu("SELECT COUNT(*) AS n FROM customers c LEFT JOIN sales ms ON ms.id = c.member_sale_id $w", $b)->n;

        return [
            'kpi' => [['Member baru', $n, 'num', 'jadi member di periode ini']],
            'bagian' => [['judul' => 'Member baru', 'kolom' => [['member_id', 'Member ID'], ['nama', 'Nama'], ['phone', 'No HP', 'hp'], ['member_since', 'Jadi member', 'tgl'], ['cabang', 'Cabang'], ['penjual', 'Penjual']], 'cari' => ['c.name', 'c.member_id', 'c.phone'],
                'select' => "c.member_id, c.name AS nama, c.phone, c.member_since, COALESCE(b.name, '-') AS cabang, COALESCE(t.name, '-') AS penjual",
                'from' => $from, 'where' => $w, 'bind' => $b, 'order' => 'c.member_since DESC, c.id DESC']],
        ];
    }

    private static function r_saldopoin(LaporanCtx $c): array
    {
        [$cs, $cb] = $c->cab('ms.branch_id');
        $poin = Setting::get('poin');
        $step = max(1, (int) $poin['redeem_step']);
        $nilai = (int) $poin['redeem_value'];
        $rupiah = fn (int $p) => 'Rp '.number_format(intdiv(max($p, 0), $step) * $nilai, 0, ',', '.');
        $from = 'FROM customers c JOIN point_ledger l ON l.customer_id = c.id LEFT JOIN sales ms ON ms.id = c.member_sale_id';
        $w = "WHERE c.member_id IS NOT NULL$cs";
        $k = self::satu("SELECT CAST(COALESCE(SUM(l.points), 0) AS SIGNED) AS saldo, CAST(COALESCE(SUM(CASE WHEN l.type = 'earn' AND l.created_at >= ? AND l.created_at < ? THEN l.points END), 0) AS SIGNED) AS dapat, CAST(COALESCE(SUM(CASE WHEN l.type = 'redeem' AND l.created_at >= ? AND l.created_at < ? THEN -l.points END), 0) AS SIGNED) AS tukar $from $w", [$c->a, $c->b, $c->a, $c->b, ...$cb]);
        $punya = self::satu("SELECT COUNT(*) AS n FROM (SELECT c.id $from $w GROUP BY c.id HAVING SUM(l.points) > 0) t", $cb)->n;
        $semua = self::satu("SELECT COUNT(*) AS n FROM customers c LEFT JOIN sales ms ON ms.id = c.member_sale_id WHERE c.member_id IS NOT NULL$cs", $cb)->n;

        // member yang riwayatnya ditampilkan di kanan: ?member= (harus lolos filter cabang), bawaan saldo terbesar
        $id = $c->pilih ?: (int) (self::satu("SELECT c.id $from $w GROUP BY c.id ORDER BY SUM(l.points) DESC, c.id LIMIT 1", $cb)->id ?? 0);
        $m = $id ? self::satu("SELECT c.id, c.name, c.member_id, CAST(SUM(l.points) AS SIGNED) AS saldo $from $w AND c.id = ? GROUP BY c.id, c.name, c.member_id", [...$cb, $id]) : null;
        $riwayat = $m ? DB::select('SELECT l.type, l.points, l.note, l.created_at, s.id AS sale_id, s.invoice_no,
                (SELECT CAST(SUM(x.points) AS SIGNED) FROM point_ledger x WHERE x.customer_id = l.customer_id AND (x.created_at < l.created_at OR (x.created_at = l.created_at AND x.id <= l.id))) AS saldo
            FROM point_ledger l LEFT JOIN sales s ON s.id = l.sale_id WHERE l.customer_id = ? ORDER BY l.created_at DESC, l.id DESC LIMIT 30', [$m->id]) : [];

        return [
            'kpi' => [
                ['Total saldo poin', $k->saldo, 'num', 'senilai '.$rupiah($k->saldo), 'star', 'gold'],
                ['Poin didapat', $k->dapat, 'snum', 'periode ini', 'plus', 'green'],
                ['Poin ditukar', -$k->tukar, 'snum', 'senilai '.$rupiah($k->tukar), 'cash', 'pri'],
                ['Member punya poin', $punya, 'num', 'dari '.number_format($semua, 0, ',', '.').' member', 'user', 'red'],
            ],
            'tata' => ['3fr', '2fr'],
            'bagian' => [
                ['judul' => 'Saldo per member', 'noun' => 'member', 'pilih' => 'member', 'terpilih' => $id, 'cariPh' => 'Cari nama, Member ID, atau HP',
                    'kolom' => [['nama', 'Member', 'b', 'member_id'], ['phone', 'No HP', 'hp'], ['saldo', 'Saldo', 'bnum'], ['dapat', 'Didapat', 'plus'], ['tukar', 'Ditukar', 'minus'], ['rupiah', 'Nilai', 'rp']], 'cari' => ['c.name', 'c.member_id', 'c.phone'],
                    'select' => "c.id, c.name AS nama, c.member_id, c.phone, CAST(SUM(l.points) AS SIGNED) AS saldo, CAST(SUM(CASE WHEN l.type = 'earn' AND l.created_at >= '{$c->a}' AND l.created_at < '{$c->b}' THEN l.points ELSE 0 END) AS SIGNED) AS dapat, CAST(SUM(CASE WHEN l.type = 'redeem' AND l.created_at >= '{$c->a}' AND l.created_at < '{$c->b}' THEN -l.points ELSE 0 END) AS SIGNED) AS tukar, CAST(FLOOR(GREATEST(SUM(l.points), 0) / $step) * $nilai AS SIGNED) AS rupiah",
                    'from' => $from, 'where' => $w, 'bind' => $cb, 'group' => 'GROUP BY c.id, c.name, c.member_id, c.phone', 'order' => 'saldo DESC, c.id'],
                ['judul' => 'Riwayat poin', 'tipe' => 'riwayat', 'ket' => $m ? "{$m->name} · {$m->member_id} · saldo ".number_format($m->saldo, 0, ',', '.').' poin' : 'Belum ada member', 'rows' => $riwayat,
                    'catatan' => "Tukar kelipatan $step poin = Rp ".number_format($nilai, 0, ',', '.').'. Penyesuaian manual wajib alasan dan tercatat di audit log.', 'kolom' => []],
            ],
        ];
    }

    private static function r_ulangtahun(LaporanCtx $c): array
    {
        [$w, $b] = self::jual($c);
        $n = self::satu("SELECT COUNT(*) AS n FROM birthday_claims bc JOIN sales s ON s.id = bc.sale_id $w", $b)->n;

        return [
            'kpi' => [['Klaim ulang tahun', $n, 'num', 'treatment gratis, faktur selesai']],
            'bagian' => [['judul' => 'Klaim', 'kolom' => [['member_id', 'Member ID'], ['nama', 'Member'], ['phone', 'No HP', 'hp'], ['sold_at', 'Tanggal klaim', 'tgl'], ['cabang', 'Cabang'], ['invoice_no', 'Faktur', 'faktur']], 'cari' => ['c.name', 'c.member_id', 'c.phone', 's.invoice_no'],
                'select' => 'c.member_id, c.name AS nama, c.phone, s.sold_at, b.name AS cabang, s.id AS sale_id, s.invoice_no',
                'from' => 'FROM birthday_claims bc JOIN customers c ON c.id = bc.customer_id JOIN sales s ON s.id = bc.sale_id JOIN branches b ON b.id = s.branch_id', 'where' => $w, 'bind' => $b, 'order' => 's.sold_at DESC']],
        ];
    }

    // ---------------------------------------------------------------- Staf

    private static function r_koreksi(LaporanCtx $c): array
    {
        [$cs, $cb] = $c->cab('s.branch_id');
        $w = "WHERE a.action = 'komisi.koreksi' AND a.created_at >= ? AND a.created_at < ?$cs";
        $b = [$c->a, $c->b, ...$cb];
        $from = 'FROM audit_logs a JOIN users u ON u.id = a.user_id LEFT JOIN sale_items i ON i.id = a.record_id LEFT JOIN sales s ON s.id = i.sale_id';
        $n = self::satu("SELECT COUNT(*) AS n $from $w", $b)->n;
        $ter = fn (string $kolom, string $path) => "(SELECT t.name FROM therapists t WHERE t.id = CAST(JSON_UNQUOTE(JSON_EXTRACT($kolom, '$.terapis')) AS UNSIGNED))";

        return [
            'kpi' => [['Koreksi komisi', $n, 'num', 'baris faktur diubah']],
            'bagian' => [['judul' => 'Riwayat koreksi', 'ket' => 'Dilakukan dari detail faktur, selalu dengan alasan', 'kolom' => [['created_at', 'Waktu', 'tgl'], ['invoice_no', 'Faktur', 'faktur'], ['item', 'Item'], ['lama', 'Sebelum'], ['baru', 'Sesudah'], ['alasan', 'Alasan'], ['oleh', 'Oleh']], 'cari' => ['s.invoice_no', 'u.name'],
                'select' => "a.created_at, s.id AS sale_id, s.invoice_no, JSON_UNQUOTE(JSON_EXTRACT(a.new_values, '$.item')) AS item,
                    CONCAT(COALESCE({$ter('a.old_values', 'terapis')}, 'Tanpa terapis'), ' - Rp ', FORMAT(CAST(JSON_UNQUOTE(JSON_EXTRACT(a.old_values, '$.komisi')) AS UNSIGNED), 0, 'id_ID')) AS lama,
                    CONCAT(COALESCE({$ter('a.new_values', 'terapis')}, 'Tanpa terapis'), ' - Rp ', FORMAT(CAST(JSON_UNQUOTE(JSON_EXTRACT(a.new_values, '$.komisi')) AS UNSIGNED), 0, 'id_ID')) AS baru,
                    JSON_UNQUOTE(JSON_EXTRACT(a.new_values, '$.alasan')) AS alasan, u.name AS oleh",
                'from' => $from, 'where' => $w, 'bind' => $b, 'order' => 'a.created_at DESC, a.id DESC']],
        ];
    }
}
