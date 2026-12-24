<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

// Laporan Analitik yang disamakan dengan daftar laporan Zenwel (judul dan kolom mengikuti ekspor CSV Zenwel). Dipakai class Laporan.
//
// Aturan hitung "Penjualan berdasarkan ..." (sama dengan Zenwel):
//   Penjualan kotor = harga x jumlah;  Diskon dan Refund ditampilkan minus;  Penjualan bersih = kotor - diskon - refund;
//   Total penjualan = bersih + pajak - penukaran voucher.
//   Refund = baris faktur yang di-void dengan refund (refund_status <> 'none'); faktur void tanpa refund tidak ikut.
//   Penukaran voucher dan pajak per baris = sale_items.voucher_amount (riwayat Zenwel), atau bagian proporsional dari faktur (POS).
trait LaporanZenwel
{
    private const ITEM_FROM = "FROM sale_items i JOIN sales s ON s.id = i.sale_id JOIN branches b ON b.id = s.branch_id
        LEFT JOIN (SELECT p.sale_id, SUM(p.amount) AS v FROM sale_payments p JOIN payment_methods m ON m.id = p.payment_method_id WHERE m.type = 'voucher' GROUP BY p.sale_id) vp ON vp.sale_id = s.id
        LEFT JOIN (SELECT sale_id, SUM(net_amount) AS t FROM sale_items GROUP BY sale_id) sn ON sn.sale_id = s.id";   // ponytail: dua subquery per faktur, cukup untuk puluhan ribu baris; tambah filter tanggal bila lambat

    private const KOT = 'CAST(i.price * i.qty AS SIGNED)';
    private const DSK = 'CAST(i.discount AS SIGNED)';
    private const NET = 'CAST(i.net_amount AS SIGNED)';
    private const REF = "(CASE WHEN s.status = 'void' THEN CAST(i.net_amount AS SIGNED) ELSE 0 END)";
    private const PJK = "(CASE WHEN s.status = 'void' THEN 0 ELSE COALESCE(ROUND((s.tax_total + s.service_total) * i.net_amount / NULLIF(sn.t, 0)), 0) END)";
    private const VCH = "(CASE WHEN s.status = 'void' THEN 0 ELSE COALESCE(i.voucher_amount, ROUND(COALESCE(vp.v, 0) * i.net_amount / NULLIF(sn.t, 0)), 0) END)";
    private const WIB = 'DATE_ADD(s.sold_at, INTERVAL 7 HOUR)';
    // Faktur kredit riwayat Zenwel (void + refund) bernilai minus di Zenwel: jumlah item dikurangi, bukan ditambah
    private const TANDA = "(CASE WHEN s.origin = 'zenwel' AND s.status = 'void' THEN -1 ELSE 1 END)";
    private const TIPE = "(CASE WHEN i.package_id IS NOT NULL THEN 'Paket' WHEN i.item_type = 'service' THEN 'Layanan' WHEN i.item_type = 'product' THEN 'Produk' WHEN i.item_type = 'voucher' THEN 'Voucher' ELSE 'Magic Card' END)";
    private const DIGIT = '(SELECT 0 AS d UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4 UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9)';

    // ---------------------------------------------------------------- bantuan

    // Faktur selesai + faktur yang di-refund (supaya kolom Refund terisi), pada rentang dan cabang laporan
    private static function dasar(LaporanCtx $c): array
    {
        [$cs, $cb] = $c->cab('s.branch_id');

        return ["WHERE (s.status = 'completed' OR (s.status = 'void' AND s.refund_status <> 'none')) AND s.sold_at >= ? AND s.sold_at < ?$cs", [$c->a, $c->b, ...$cb]];
    }

    // Kolom hitungan standar "Penjualan berdasarkan ..."
    private static function agg(): string
    {
        $bersih = self::NET.' - '.self::REF;

        return 'CAST(COALESCE(SUM(CAST(i.qty AS SIGNED) * '.self::TANDA.'), 0) AS SIGNED) AS n, CAST(COALESCE(SUM('.self::KOT.'), 0) AS SIGNED) AS kotor, -CAST(COALESCE(SUM('.self::DSK.'), 0) AS SIGNED) AS diskon, '
            .'-CAST(COALESCE(SUM('.self::REF.'), 0) AS SIGNED) AS refund, CAST(COALESCE(SUM('.$bersih.'), 0) AS SIGNED) AS bersih, CAST(COALESCE(SUM('.self::PJK.'), 0) AS SIGNED) AS pajak, '
            .'-CAST(COALESCE(SUM('.self::VCH.'), 0) AS SIGNED) AS voucher, CAST(COALESCE(SUM('.$bersih.' + '.self::PJK.' - '.self::VCH.'), 0) AS SIGNED) AS total';
    }

    private const KOLOM_REKAP = [['n', 'Item terjual', 'num'], ['kotor', 'Penjualan kotor', 'rp'], ['diskon', 'Diskon', 'rp'], ['refund', 'Refund', 'rp'], ['bersih', 'Penjualan bersih', 'rp'], ['pajak', 'Pajak', 'rp'], ['voucher', 'Penukaran voucher', 'rp'], ['total', 'Total penjualan', 'rpb']];

    // Laporan "Penjualan berdasarkan <pengelompokan>": satu baris per kelompok dengan kolom hitungan standar
    private static function rekap(LaporanCtx $c, string $judul, string $noun, array $awal, string $select, string $join, string $group, string $order, array $cari = [], string $tambah = ''): array
    {
        [$w, $b] = self::dasar($c);
        $w .= $tambah;
        $from = self::ITEM_FROM.' '.$join;
        $k = self::satu('SELECT '.self::agg()." $from $w", $b);

        return [
            'kpi' => [['Item terjual', $k->n, 'num', 'termasuk yang di-refund'], ['Penjualan bersih', $k->bersih, 'rp', 'setelah diskon dan refund'], ['Diskon', $k->diskon, 'rp', 'semua baris'], ['Total penjualan', $k->total, 'rp', 'setelah penukaran voucher']],
            'bagian' => [['judul' => $judul, 'noun' => $noun, 'kolom' => [...$awal, ...self::KOLOM_REKAP], 'cari' => $cari,
                'select' => $select.', '.self::agg(), 'from' => $from, 'where' => $w, 'bind' => $b, 'group' => $group, 'order' => $order, 'jumlah' => self::agg()]],
        ];
    }

    // Satu baris per item faktur, dengan semua kolom yang mungkin dipakai laporan baris (kolom yang tampil dipilih tiap laporan)
    private static function barisItem(LaporanCtx $c, string $judul, array $kolom): array
    {
        [$w, $b] = self::dasar($c);
        $bersih = self::NET.' - '.self::REF;
        $from = self::ITEM_FROM.' LEFT JOIN customers cu ON cu.id = s.customer_id LEFT JOIN therapists tr ON tr.id = i.therapist_id LEFT JOIN therapists cs ON cs.id = s.cs_id
            LEFT JOIN users u ON u.id = s.cashier_id LEFT JOIN discount_types dt ON dt.id = i.discount_type_id';
        $k = self::satu('SELECT '.self::agg()." $from $w", $b);

        return [
            'kpi' => [['Item terjual', $k->n, 'num', 'baris faktur'], ['Penjualan kotor', $k->kotor, 'rp', 'sebelum diskon'], ['Penjualan bersih', $k->bersih, 'rp', 'setelah diskon dan refund'], ['Total penjualan', $k->total, 'rp', 'setelah penukaran voucher']],
            'bagian' => [['judul' => $judul, 'noun' => 'baris', 'cariPh' => 'Cari faktur, item, atau customer', 'kolom' => $kolom, 'cari' => ['s.invoice_no', 'i.item_name', 'cu.name'],
                'select' => "s.id AS sale_id, s.invoice_no, s.sold_at, b.name AS cabang, IF(s.channel = 'online', 'Online', 'Point of Sale') AS sumber, COALESCE(cu.name, 'Umum') AS customer, cu.phone, cu.id AS customer_id, ".self::TIPE.' AS tipe, i.item_name AS item, (CAST(i.qty AS SIGNED) * '.self::TANDA.') AS qty, '
                    .self::KOT.' AS kotor, -'.self::DSK.' AS diskon, -'.self::REF.' AS refund, ('.$bersih.') AS bersih, '.self::PJK.' AS pajak, -'.self::VCH.' AS voucher, ('.$bersih.' + '.self::PJK.' - '.self::VCH.") AS total, "
                    ."COALESCE(tr.name, '-') AS terapis, COALESCE(cs.name, '-') AS penjual, COALESCE(u.name, '-') AS kasir, IF(s.status = 'void', 'Refund', 'Lunas') AS status, "
                    ."CASE i.discount_kind WHEN 'none' THEN NULL WHEN 'member' THEN 'Diskon member' WHEN 'birthday' THEN 'Ulang tahun' WHEN 'manual' THEN 'Diskon manual' ELSE dt.name END AS nama_diskon, "
                    .'(SELECT GROUP_CONCAT(vc.code SEPARATOR \', \') FROM sale_payments p JOIN voucher_codes vc ON vc.id = p.voucher_code_id WHERE p.sale_id = s.id) AS kode_voucher, '.self::METODE.' AS metode',
                'from' => $from, 'where' => $w, 'bind' => $b, 'order' => 's.sold_at DESC, i.id DESC']],
        ];
    }

    // ---------------------------------------------------------------- Keuangan

    // Tabel "Ringkasan" di laporan Ringkasan keuangan (format Zenwel financesummary)
    private static function ringkasanKeuangan(LaporanCtx $c): array
    {
        [$w, $b] = self::dasar($c);
        $r = self::satu('SELECT '.self::agg().' '.self::ITEM_FROM." $w", $b);
        [$cs, $cb] = $c->cab('s.branch_id');
        $belum = (int) self::satu("SELECT COALESCE(SUM(s.grand_total), 0) AS v FROM sales s WHERE s.status = 'unpaid' AND s.sold_at >= ? AND s.sold_at < ?$cs", [$c->a, $c->b, ...$cb])->v;
        $baris = [['Penjualan kotor', $r->kotor], ['Diskon', $r->diskon], ['Refund', $r->refund], ['Penjualan bersih', $r->bersih], ['Pajak & service', $r->pajak], ['Penukaran voucher', $r->voucher], ['Total penjualan', $r->total], ['Faktur belum lunas', $belum]];

        return ['judul' => 'Ringkasan', 'ket' => 'Penjualan bersih = kotor - diskon - refund; total = bersih + pajak - penukaran voucher', 'kolom' => [['label', 'Keterangan'], ['nilai', 'Jumlah', 'rpr']],
            'rows' => array_map(fn ($x) => (object) ['label' => $x[0], 'nilai' => (int) $x[1]], $baris)];
    }

    private static function r_paylog(LaporanCtx $c): array
    {
        [$w, $b] = self::dasar($c);
        $from = 'FROM sale_payments p JOIN sales s ON s.id = p.sale_id JOIN payment_methods m ON m.id = p.payment_method_id JOIN branches b ON b.id = s.branch_id LEFT JOIN customers cu ON cu.id = s.customer_id LEFT JOIN users u ON u.id = s.cashier_id';
        $k = self::satu("SELECT COUNT(*) AS n, CAST(COALESCE(SUM(CASE WHEN m.type NOT IN ('voucher', 'point') THEN p.amount END), 0) AS SIGNED) AS uang, CAST(COALESCE(SUM(CASE WHEN s.status = 'void' THEN p.amount END), 0) AS SIGNED) AS refund $from $w", $b);

        return [
            'kpi' => [['Jumlah pembayaran', $k->n, 'num', 'semua metode'], ['Uang diterima', $k->uang, 'rp', 'tunai, QRIS, EDC, transfer'], ['Refund', $k->refund, 'rp', 'pembayaran dari faktur yang di-refund']],
            'bagian' => [['judul' => 'Log pembayaran', 'noun' => 'pembayaran', 'cariPh' => 'Cari faktur atau customer', 'cari' => ['s.invoice_no', 'cu.name'],
                'kolom' => [['invoice_no', 'Faktur', 'faktur'], ['transaksi', 'Transaksi'], ['amount', 'Jumlah', 'rp'], ['kembali', 'Kembalian', 'rp'], ['voucher', 'Penukaran voucher', 'rp'], ['tip', 'Tip', 'rp'], ['kasir', 'Diterima oleh'], ['metode', 'Metode'], ['referensi', 'No referensi'], ['sold_at', 'Tanggal', 'tgl'], ['cabang', 'Cabang'], ['customer', 'Customer']],
                'select' => "s.id AS sale_id, s.invoice_no, IF(s.status = 'void', 'Refund', 'Pembayaran') AS transaksi, p.amount, GREATEST(CAST(COALESCE(p.tendered, 0) AS SIGNED) - CAST(p.amount AS SIGNED), 0) AS kembali, IF(m.type = 'voucher', -CAST(p.amount AS SIGNED), 0) AS voucher, "
                    .'IF(p.id = (SELECT MIN(x.id) FROM sale_payments x WHERE x.sale_id = s.id), s.tip_total, 0) AS tip, COALESCE(u.name, \'-\') AS kasir, m.name AS metode, p.reference AS referensi, s.sold_at, b.name AS cabang, COALESCE(cu.name, \'Umum\') AS customer',
                'from' => $from, 'where' => $w, 'bind' => $b, 'order' => 's.sold_at DESC, p.id DESC']],
        ];
    }

    private static function r_tips(LaporanCtx $c): array
    {
        [$w, $b] = self::jual($c);
        $from = 'FROM sale_tips x JOIN sales s ON s.id = x.sale_id JOIN therapists t ON t.id = x.therapist_id JOIN branches b ON b.id = s.branch_id';
        $k = self::satu("SELECT COUNT(*) AS n, CAST(COALESCE(SUM(x.amount), 0) AS SIGNED) AS total, COUNT(DISTINCT x.therapist_id) AS staf $from $w", $b);

        return [
            'kpi' => [['Tip dikumpulkan', $k->total, 'rp', "{$k->n} tip"], ['Staf menerima tip', $k->staf, 'num', 'di periode ini']],
            'bagian' => [['judul' => 'Tip dikumpulkan', 'noun' => 'tip', 'cariPh' => 'Cari faktur atau staf', 'cari' => ['s.invoice_no', 't.name'],
                'kolom' => [['sold_at', 'Tanggal', 'tgl'], ['invoice_no', 'Faktur', 'faktur'], ['cabang', 'Cabang'], ['staf', 'Staf'], ['amount', 'Jumlah', 'rpb']],
                'select' => 's.id AS sale_id, s.sold_at, s.invoice_no, b.name AS cabang, t.name AS staf, x.amount', 'from' => $from, 'where' => $w, 'bind' => $b, 'order' => 's.sold_at DESC, x.id DESC',
                'jumlah' => 'CAST(COALESCE(SUM(x.amount), 0) AS SIGNED) AS amount']],
        ];
    }

    private static function r_belumlunas(LaporanCtx $c): array
    {
        [$w, $b] = self::jual($c, "s.status = 'unpaid'");
        $from = 'FROM sales s JOIN branches b ON b.id = s.branch_id LEFT JOIN customers cu ON cu.id = s.customer_id';
        $k = self::satu("SELECT COUNT(*) AS n, CAST(COALESCE(SUM(s.grand_total), 0) AS SIGNED) AS total $from $w", $b);
        $jatuh = 'COALESCE(s.due_on, DATE(DATE_ADD(s.sold_at, INTERVAL 7 HOUR)))';

        return [
            'kpi' => [['Faktur belum lunas', $k->n, 'num', 'faktur yang belum diselesaikan'], ['Total tagihan', $k->total, 'rp', 'belum dibayar']],
            'bagian' => [['judul' => 'Faktur yang belum diselesaikan', 'noun' => 'faktur', 'cariPh' => 'Cari faktur atau customer', 'cari' => ['s.invoice_no', 'cu.name'],
                'kolom' => [['invoice_no', 'Faktur', 'faktur'], ['cabang', 'Cabang'], ['status', 'Status'], ['sold_at', 'Tanggal faktur', 'tgl'], ['jatuh', 'Jatuh tempo', 'tgld'], ['telat', 'Terlambat (hari)', 'num'], ['customer', 'Customer'], ['grand_total', 'Total faktur', 'rp'], ['sisa', 'Sisa tagihan', 'rpb']],
                'select' => "s.id AS sale_id, s.invoice_no, b.name AS cabang, 'Belum lunas' AS status, s.sold_at, $jatuh AS jatuh, GREATEST(DATEDIFF(DATE(DATE_ADD(NOW(), INTERVAL 7 HOUR)), $jatuh), 0) AS telat, COALESCE(cu.name, 'Umum') AS customer, s.grand_total, s.grand_total AS sisa",
                'from' => $from, 'where' => $w, 'bind' => $b, 'order' => 's.sold_at DESC', 'jumlah' => 'CAST(COALESCE(SUM(s.grand_total), 0) AS SIGNED) AS grand_total, CAST(COALESCE(SUM(s.grand_total), 0) AS SIGNED) AS sisa']],
        ];
    }

    private static function r_labarugi(LaporanCtx $c): array
    {
        [$w, $b] = self::dasar($c);
        $r = self::satu('SELECT '.self::agg().' '.self::ITEM_FROM." $w", $b);
        $kanal = array_column(DB::select('SELECT s.channel, CAST(SUM('.self::KOT.' - '.self::DSK.') AS SIGNED) AS v '.self::ITEM_FROM." $w GROUP BY s.channel", $b), 'v', 'channel');
        [$wj, $bj] = self::jual($c);
        $hpp = (int) self::satu('SELECT COALESCE(SUM(i.qty * p.cost), 0) AS v FROM sale_items i JOIN sales s ON s.id = i.sale_id JOIN products p ON p.id = i.item_id '."$wj AND i.item_type = 'product'", $bj)->v;
        $tip = (int) self::satu("SELECT COALESCE(SUM(s.tip_total), 0) AS v FROM sales s $wj", $bj)->v;
        $komisi = (int) self::satu('SELECT COALESCE(SUM(i.commission_amount + i.cs_commission_amount), 0) AS v FROM sale_items i JOIN sales s ON s.id = i.sale_id '.$wj, $bj)->v;

        $pos = (int) ($kanal['pos'] ?? 0);
        $online = (int) ($kanal['online'] ?? 0);
        $pendapatan = $pos + $online + $r->pajak + $r->refund;
        $kotor = $pendapatan - $hpp;
        $bersih = $kotor + $r->voucher - $tip - $komisi;
        $baris = [
            ['1. Pendapatan', $pendapatan], ['- Point of sale (setelah diskon)', $pos], ['- Online (setelah diskon)', $online], ['- Pajak & service', (int) $r->pajak], ['- Pengembalian', (int) $r->refund],
            ['2. Harga pokok penjualan', $hpp], ['- Harga modal produk terjual', $hpp],
            ['3. Laba kotor', $kotor],
            ['4. Penjualan dengan penukaran voucher', (int) $r->voucher], ['5. Total tip', -$tip], ['6. Total komisi', -$komisi],
            ['7. Laba bersih', $bersih],
        ];

        return [
            'kpi' => [['Pendapatan', $pendapatan, 'rp', 'setelah diskon dan refund'], ['Laba kotor', $kotor, 'rp', 'pendapatan - harga modal produk'], ['Laba bersih', $bersih, 'rp', 'setelah voucher, tip, dan komisi']],
            'bagian' => [['judul' => 'Laba rugi', 'ket' => 'Harga modal layanan tidak dicatat, hanya produk', 'kolom' => [['label', 'Keterangan'], ['nilai', 'Jumlah', 'rpr']],
                'rows' => array_map(fn ($x) => (object) ['label' => $x[0], 'nilai' => $x[1]], $baris)]],
        ];
    }

    // ---------------------------------------------------------------- Penjualan

    private static function r_itemsales(LaporanCtx $c): array
    {
        return self::barisItem($c, 'Penjualan item', [['invoice_no', 'Faktur', 'faktur'], ['sold_at', 'Tanggal', 'tgl'], ['penjual', 'Penjual'], ['terapis', 'Dilayani oleh'], ['sumber', 'Sumber'], ['tipe', 'Tipe'], ['customer', 'Customer'], ['item', 'Item'], ['cabang', 'Cabang'], ['kasir', 'Diterima oleh'], ['status', 'Status'], ['qty', 'Qty', 'num']]);
    }

    private static function r_saleslog(LaporanCtx $c): array
    {
        return self::barisItem($c, 'Log penjualan', [['sold_at', 'Tanggal faktur', 'tgl'], ['invoice_no', 'Faktur', 'faktur'], ['terapis', 'Staf'], ['tipe', 'Tipe'], ['item', 'Item'], ['qty', 'Qty', 'num'], ['kotor', 'Penjualan kotor', 'rp'], ['diskon', 'Diskon', 'rp'], ['refund', 'Refund', 'rp'], ['bersih', 'Penjualan bersih', 'rp'], ['pajak', 'Pajak', 'rp'], ['kode_voucher', 'Kode voucher'], ['voucher', 'Penukaran voucher', 'rp'], ['total', 'Total penjualan', 'rpb']]);
    }

    private static function r_itembydate(LaporanCtx $c): array
    {
        return self::barisItem($c, 'Item penjualan berdasarkan tanggal', [['sold_at', 'Tanggal & jam', 'tgl'], ['invoice_no', 'Faktur', 'faktur'], ['cabang', 'Cabang'], ['sumber', 'Sumber'], ['tipe', 'Tipe'], ['status', 'Status'], ['item', 'Item'], ['customer', 'Customer'], ['phone', 'No HP', 'hp'], ['qty', 'Qty', 'num'], ['kotor', 'Penjualan kotor', 'rp'], ['nama_diskon', 'Nama diskon'], ['diskon', 'Diskon', 'rp'], ['pajak', 'Pajak', 'rp'], ['kode_voucher', 'Kode voucher'], ['voucher', 'Penukaran voucher', 'rp'], ['total', 'Total penjualan', 'rpb'], ['metode', 'Metode bayar']]);
    }

    private static function r_byitem(LaporanCtx $c): array
    {
        return self::rekap($c, 'Penjualan berdasarkan item', 'item', [['nama', 'Item']], 'i.item_name AS nama', '', 'GROUP BY i.item_name', 'total DESC, nama', ['i.item_name']);
    }

    private static function r_detailitem(LaporanCtx $c): array
    {
        return self::rekap($c, 'Detail penjualan berdasarkan item', 'baris', [['nama', 'Item'], ['staf', 'Staf']], "i.item_name AS nama, COALESCE(tr.name, '-') AS staf", 'LEFT JOIN therapists tr ON tr.id = COALESCE(i.therapist_id, s.cs_id)',
            'GROUP BY i.item_name, tr.id, tr.name', 'total DESC, nama', ['i.item_name', 'tr.name']);
    }

    private static function r_bytype(LaporanCtx $c): array
    {
        return self::rekap($c, 'Penjualan berdasarkan tipe', 'tipe', [['nama', 'Tipe']], self::TIPE.' AS nama', '', 'GROUP BY '.self::TIPE, 'total DESC');
    }

    private static function r_byservice(LaporanCtx $c): array
    {
        return self::rekap($c, 'Penjualan berdasarkan servis', 'layanan', [['nama', 'Layanan'], ['kategori', 'Grup item']], "COALESCE(sv.name, i.item_name) AS nama, COALESCE(sc.name, '-') AS kategori",
            'LEFT JOIN service_variants v ON v.id = i.item_id LEFT JOIN services sv ON sv.id = v.service_id LEFT JOIN service_categories sc ON sc.id = sv.category_id', 'GROUP BY COALESCE(sv.name, i.item_name), sc.name', 'total DESC, nama',
            ['COALESCE(sv.name, i.item_name)'], " AND i.item_type = 'service'");
    }

    private static function r_byservicevariant(LaporanCtx $c): array
    {
        return self::rekap($c, 'Penjualan berdasarkan varian layanan', 'varian', [['nama', 'Layanan'], ['varian', 'Varian']], "COALESCE(sv.name, '-') AS nama, COALESCE(v.name, MIN(i.item_name)) AS varian",
            'LEFT JOIN service_variants v ON v.id = i.item_id LEFT JOIN services sv ON sv.id = v.service_id', 'GROUP BY v.id, sv.name, v.name', 'total DESC, nama', ['sv.name', 'v.name'], " AND i.item_type = 'service'");
    }

    private static function r_bypackage(LaporanCtx $c): array
    {
        return self::rekap($c, 'Penjualan berdasarkan paket layanan', 'paket', [['nama', 'Paket']], 'pk.name AS nama', 'JOIN service_packages pk ON pk.id = i.package_id', 'GROUP BY pk.id, pk.name', 'total DESC, nama', ['pk.name']);
    }

    private static function r_bylocation(LaporanCtx $c): array
    {
        return self::rekap($c, 'Penjualan berdasarkan lokasi', 'cabang', [['nama', 'Cabang']], 'b.name AS nama', '', 'GROUP BY b.id, b.name', 'total DESC');
    }

    private static function r_bychannel(LaporanCtx $c): array
    {
        $kanal = "IF(s.channel = 'online', 'Online', 'Point of Sale')";

        return self::rekap($c, 'Penjualan berdasarkan channel', 'channel', [['nama', 'Channel']], "$kanal AS nama", '', "GROUP BY $kanal", 'total DESC');
    }

    private static function r_bycustomer(LaporanCtx $c): array
    {
        return self::rekap($c, 'Penjualan berdasarkan pelanggan', 'pelanggan', [['nama', 'Pelanggan'], ['phone', 'No HP', 'hp']], "COALESCE(cu.name, 'Umum') AS nama, cu.phone", 'LEFT JOIN customers cu ON cu.id = s.customer_id',
            'GROUP BY cu.id, cu.name, cu.phone', 'total DESC, nama', ['cu.name', 'cu.phone']);
    }

    private static function r_bystaff(LaporanCtx $c): array
    {
        return self::rekap($c, 'Penjualan berdasarkan staff', 'staf', [['nama', 'Staf']], "COALESCE(tr.name, 'Tanpa staf') AS nama", 'LEFT JOIN therapists tr ON tr.id = COALESCE(i.therapist_id, s.cs_id)',
            'GROUP BY tr.id, tr.name', 'total DESC, nama', ['tr.name']);
    }

    private static function r_staffdetail(LaporanCtx $c): array
    {
        [$w, $b] = self::dasar($c);
        $from = self::ITEM_FROM.' LEFT JOIN therapists tr ON tr.id = COALESCE(i.therapist_id, s.cs_id)';
        $tot = '('.self::NET.' - '.self::REF.' + '.self::PJK.' - '.self::VCH.')';
        $jenis = fn (string $kondisi, string $nilai) => "CAST(COALESCE(SUM(CASE WHEN $kondisi THEN $nilai ELSE 0 END), 0) AS SIGNED)";
        $lay = "i.item_type = 'service'";
        $prd = "i.item_type = 'product'";
        $vch = "i.item_type IN ('voucher', 'membership')";
        $k = self::satu('SELECT CAST(COALESCE(SUM(i.qty), 0) AS SIGNED) AS n, CAST(COALESCE(SUM('.$tot.'), 0) AS SIGNED) AS total, COUNT(DISTINCT tr.id) AS staf '."$from $w", $b);

        return [
            'kpi' => [['Staf', $k->staf, 'num', 'dengan penjualan'], ['Item terjual', $k->n, 'num', 'semua tipe'], ['Total penjualan', $k->total, 'rp', 'setelah penukaran voucher']],
            'bagian' => [['judul' => 'Penjualan berdasarkan staff terperinci', 'noun' => 'staf', 'cari' => ['tr.name'],
                'kolom' => [['nama', 'Staf'], ['layanan', 'Layanan', 'rp'], ['layanan_n', 'Layanan terjual', 'num'], ['produk', 'Produk', 'rp'], ['produk_n', 'Produk terjual', 'num'], ['voucher', 'Voucher & Magic Card', 'rp'], ['voucher_n', 'Voucher terjual', 'num'], ['total', 'Total', 'rpb'], ['persen', '% Total'], ['n', 'Item terjual', 'num'], ['rata', 'Rata-rata harga item', 'rp']],
                'select' => "COALESCE(tr.name, 'Tanpa staf') AS nama, ".$jenis($lay, $tot).' AS layanan, '.$jenis($lay, 'i.qty').' AS layanan_n, '.$jenis($prd, $tot).' AS produk, '.$jenis($prd, 'i.qty').' AS produk_n, '
                    .$jenis($vch, $tot).' AS voucher, '.$jenis($vch, 'i.qty')." AS voucher_n, CAST(COALESCE(SUM($tot), 0) AS SIGNED) AS total, CONCAT(ROUND(100 * SUM($tot) / NULLIF(SUM(SUM($tot)) OVER (), 0), 2), '%') AS persen, "
                    .'CAST(SUM(i.qty) AS SIGNED) AS n, CAST(SUM('.$tot.') / NULLIF(SUM(i.qty), 0) AS SIGNED) AS rata',
                'from' => $from, 'where' => $w, 'bind' => $b, 'group' => 'GROUP BY tr.id, tr.name', 'order' => 'total DESC, nama']],
        ];
    }

    private static function rekapWaktu(LaporanCtx $c, string $judul, string $label, string $ekspresi, string $format = 'txt'): array
    {
        return self::rekap($c, $judul, 'baris', [['nama', $label, $format]], "$ekspresi AS nama", '', "GROUP BY $ekspresi", 'nama DESC');
    }

    private static function r_byday(LaporanCtx $c): array
    {
        return self::rekapWaktu($c, 'Penjualan per hari', 'Tanggal', 'DATE('.self::WIB.')', 'tgld');
    }

    private static function r_bymonth(LaporanCtx $c): array
    {
        return self::rekapWaktu($c, 'Penjualan per bulan', 'Bulan', "DATE_FORMAT(".self::WIB.", '%Y-%m')");
    }

    private static function r_byquarter(LaporanCtx $c): array
    {
        return self::rekapWaktu($c, 'Penjualan per kuartal', 'Kuartal', "CONCAT(YEAR(".self::WIB."), ' Q', QUARTER(".self::WIB.'))');
    }

    private static function r_byyear(LaporanCtx $c): array
    {
        return self::rekapWaktu($c, 'Penjualan per tahun', 'Tahun', 'YEAR('.self::WIB.')');
    }

    private static function r_perjam(LaporanCtx $c): array
    {
        $d = self::perJamHari($c);
        $jam = "DATE_FORMAT(".self::WIB.", '%Y-%m-%d %H:00')";
        $d['bagian'][] = self::rekap($c, 'Per tanggal dan jam', 'jam', [['nama', 'Tanggal & jam']], "$jam AS nama", '', "GROUP BY $jam", 'nama DESC')['bagian'][0];

        return $d;
    }

    private static function r_refund(LaporanCtx $c): array
    {
        [$w, $b] = self::jual($c, "s.status = 'void' AND s.refund_status <> 'none'");
        $from = "FROM sales s JOIN branches b ON b.id = s.branch_id LEFT JOIN customers cu ON cu.id = s.customer_id LEFT JOIN sale_requests r ON r.sale_id = s.id AND r.type = 'refund' AND r.status = 'approved' LEFT JOIN users u ON u.id = r.decided_by";
        $k = self::satu("SELECT COUNT(*) AS n, CAST(COALESCE(SUM(s.grand_total), 0) AS SIGNED) AS total, SUM(s.refund_status = 'pending') AS tunggu FROM sales s $w", $b);

        return [
            'kpi' => [['Faktur refund', $k->n, 'num', 'periode ini'], ['Nilai refund', $k->total, 'rp', 'total faktur'], ['Menunggu uang kembali', (int) $k->tunggu, 'num', 'belum dikembalikan']],
            'bagian' => [['judul' => 'Penjualan refund', 'noun' => 'faktur', 'cariPh' => 'Cari faktur atau customer', 'cari' => ['s.invoice_no', 'cu.name'],
                'kolom' => [['invoice_no', 'Faktur', 'faktur'], ['sold_at', 'Tanggal faktur', 'tgl'], ['sumber', 'Sumber'], ['cabang', 'Cabang'], ['customer', 'Customer'], ['diubah', 'Waktu refund', 'tgl'], ['oleh', 'Disetujui oleh'], ['catatan', 'Catatan'], ['amount', 'Jumlah', 'rpb']],
                'select' => "s.id AS sale_id, s.invoice_no, s.sold_at, IF(s.channel = 'online', 'Online', 'Point of Sale') AS sumber, b.name AS cabang, COALESCE(cu.name, 'Umum') AS customer, r.decided_at AS diubah, u.name AS oleh, r.reason AS catatan, s.grand_total AS amount",
                'from' => $from, 'where' => $w, 'bind' => $b, 'order' => 's.sold_at DESC', 'jumlah' => 'CAST(COALESCE(SUM(s.grand_total), 0) AS SIGNED) AS amount']],
        ];
    }

    // ---------------------------------------------------------------- Inventori

    private static function r_produk(LaporanCtx $c): array
    {
        [$w, $b] = self::jual($c);
        $cab = $c->cabang ? ' AND ps.branch_id = '.(int) $c->cabang : '';   // bilangan bulat, aman ditulis langsung di SELECT (bind hanya untuk FROM/WHERE)
        $k = self::satu("SELECT CAST(COALESCE(SUM(i.qty), 0) AS SIGNED) AS n, CAST(COALESCE(SUM(i.net_amount), 0) AS SIGNED) AS omzet FROM sale_items i JOIN sales s ON s.id = i.sale_id $w AND i.item_type = 'product'", $b);

        return [
            'kpi' => [['Produk terjual', $k->n, 'num', 'total unit'], ['Penjualan bersih', $k->omzet, 'rp', 'setelah diskon']],
            'bagian' => [['judul' => 'Performa penjualan produk', 'noun' => 'produk', 'cari' => ['COALESCE(p.name, i.item_name)', 'p.sku'],
                'kolom' => [['nama', 'Produk', 'b', 'sku'], ['stok', 'Stok saat ini', 'num'], ['n', 'Jumlah terjual', 'num'], ['hpp', 'Harga pokok penjualan', 'rp'], ['bersih', 'Penjualan bersih', 'rpb'], ['rata', 'Rata-rata harga bersih', 'rp']],
                'select' => "COALESCE(p.name, i.item_name) AS nama, p.sku, (SELECT CAST(COALESCE(SUM(ps.qty), 0) AS SIGNED) FROM product_stocks ps WHERE ps.product_id = p.id$cab) AS stok, CAST(SUM(i.qty) AS SIGNED) AS n, CAST(SUM(i.qty * COALESCE(p.cost, 0)) AS SIGNED) AS hpp, "
                    .'CAST(SUM(i.net_amount) AS SIGNED) AS bersih, CAST(SUM(i.net_amount) / SUM(i.qty) AS SIGNED) AS rata',
                'from' => 'FROM sale_items i JOIN sales s ON s.id = i.sale_id LEFT JOIN products p ON p.id = i.item_id', 'where' => "$w AND i.item_type = 'product'", 'bind' => $b,
                'group' => 'GROUP BY COALESCE(p.name, i.item_name), p.id, p.sku', 'order' => 'bersih DESC, nama']],
        ];
    }

    private static function r_kalstok(LaporanCtx $c): array
    {
        [$cs, $cb] = $c->cab('m.branch_id');
        $w = "WHERE m.created_at >= ? AND m.created_at < ?$cs";
        $b = [$c->a, $c->b, ...$cb];
        $from = 'FROM stock_movements m JOIN products p ON p.id = m.product_id JOIN branches b ON b.id = m.branch_id';
        $k = self::satu("SELECT COUNT(DISTINCT m.product_id) AS produk, COUNT(*) AS n $from $w", $b);
        $akhir = "(SELECT m2.balance FROM stock_movements m2 WHERE m2.product_id = m.product_id AND m2.branch_id = m.branch_id AND m2.created_at < '{$c->b}' ORDER BY m2.created_at DESC, m2.id DESC LIMIT 1)";   // $c->b dibuat server (Periode::utc)
        $jenis = fn (string $t) => "CAST(COALESCE(SUM(CASE WHEN m.type IN ($t) THEN m.qty END), 0) AS SIGNED)";

        return [
            'kpi' => [['Produk bergerak', $k->produk, 'num', 'jenis produk'], ['Mutasi stok', $k->n, 'num', 'di periode ini']],
            'bagian' => [['judul' => 'Kalkulasi pergerakan stok', 'ket' => 'Stok awal = stok akhir dikurangi total mutasi periode', 'noun' => 'produk', 'cariPh' => 'Cari produk atau SKU', 'cari' => ['p.name', 'p.sku'],
                'kolom' => [['nama', 'Produk', 'b', 'sku'], ['cabang', 'Cabang'], ['awal', 'Stok awal', 'num'], ['diterima', 'Diterima', 'num'], ['terjual', 'Terjual', 'num'], ['void', 'Void / refund', 'num'], ['terpakai', 'Terpakai', 'num'], ['koreksi', 'Koreksi & opname', 'num'], ['akhir', 'Stok akhir', 'num'], ['nilai', 'Nilai akhir', 'rp']],
                'select' => "p.name AS nama, p.sku, b.name AS cabang, CAST(COALESCE($akhir, 0) - SUM(m.qty) AS SIGNED) AS awal, ".$jenis("'restock'").' AS diterima, '.$jenis("'sale'").' AS terjual, '.$jenis("'void'").' AS void, '.$jenis("'usage'").' AS terpakai, '
                    .$jenis("'adjust', 'opname'")." AS koreksi, CAST(COALESCE($akhir, 0) AS SIGNED) AS akhir, CAST(COALESCE($akhir, 0) AS SIGNED) * CAST(p.cost AS SIGNED) AS nilai",
                'from' => $from, 'where' => $w, 'bind' => $b, 'group' => 'GROUP BY m.product_id, m.branch_id, p.name, p.sku, p.cost, b.name', 'order' => 'p.name, b.name']],
        ];
    }

    // ---------------------------------------------------------------- Agenda

    private static function r_kalagenda(LaporanCtx $c): array
    {
        [$cs, $cb] = $c->cab('a.branch_id');
        $w = "WHERE a.status = 'done' AND a.start_at >= ? AND a.start_at < ?$cs";
        $b = [$c->a, $c->b, ...$cb];
        $from = 'FROM appointment_items i JOIN appointments a ON a.id = i.appointment_id JOIN therapists t ON t.id = i.therapist_id JOIN service_variants v ON v.id = i.variant_id';
        $k = self::satu("SELECT COUNT(DISTINCT a.id) AS n, CAST(COALESCE(SUM(v.base_price), 0) AS SIGNED) AS nilai $from $w", $b);

        return [
            'kpi' => [['Agenda selesai', $k->n, 'num', 'di periode ini'], ['Nilai agenda', $k->nilai, 'rp', 'harga dasar layanan']],
            'bagian' => [['judul' => 'Agenda berdasarkan staf', 'ket' => 'Agenda selesai per terapis; nilai = harga dasar layanan', 'noun' => 'staf', 'cari' => ['t.name'],
                'kolom' => [['nama', 'Staf'], ['agenda', 'Agenda', 'num'], ['nilai', 'Total nilai', 'rpb']],
                'select' => 't.name AS nama, COUNT(DISTINCT a.id) AS agenda, CAST(SUM(v.base_price) AS SIGNED) AS nilai', 'from' => $from, 'where' => $w, 'bind' => $b, 'group' => 'GROUP BY t.id, t.name', 'order' => 'nilai DESC, nama',
                'jumlah' => 'COUNT(DISTINCT a.id) AS agenda, CAST(COALESCE(SUM(v.base_price), 0) AS SIGNED) AS nilai']],
        ];
    }

    // ---------------------------------------------------------------- Staf

    private static function r_jamkerja(LaporanCtx $c): array
    {
        [$cs, $cb] = $c->cab('t.branch_id');
        $hari = '(SELECT CAST(DATE_ADD(?, INTERVAL (a.d + b.d * 10 + c.d * 100) DAY) AS DATE) AS tgl FROM '.self::DIGIT.' a CROSS JOIN '.self::DIGIT.' b CROSS JOIN '.self::DIGIT.' c) d';
        $from = "FROM therapists t JOIN branches br ON br.id = t.branch_id JOIN $hari ON d.tgl <= ?
            LEFT JOIN therapist_schedules s ON s.therapist_id = t.id AND s.weekday = WEEKDAY(d.tgl) + 1 LEFT JOIN therapist_leaves l ON l.therapist_id = t.id AND l.date = d.tgl";
        $mulai = "(CASE WHEN l.kind = 'kerja' THEN l.start_time ELSE s.start_time END)";
        $selesai = "(CASE WHEN l.kind = 'kerja' THEN l.end_time ELSE s.end_time END)";
        // jadwal per tanggal ('kerja') menimpa jadwal mingguan; libur/cuti = tidak bekerja
        $w = "WHERE t.is_active = 1$cs AND (l.kind = 'kerja' OR (l.kind IS NULL AND s.start_time IS NOT NULL))";
        $b = [$c->dari, $c->sampai, ...$cb];
        $menit = "((TIME_TO_SEC($selesai) - TIME_TO_SEC($mulai)) DIV 60)";
        $k = self::satu("SELECT COUNT(*) AS n, COUNT(DISTINCT t.id) AS staf, CAST(COALESCE(SUM($menit), 0) DIV 60 AS SIGNED) AS jam $from $w", $b);

        return [
            'kpi' => [['Jadwal kerja', $k->n, 'num', 'staf x hari'], ['Staf bekerja', $k->staf, 'num', 'di periode ini'], ['Total jam kerja', $k->jam, 'num', 'jam']],
            'bagian' => [['judul' => 'Jam kerja staff', 'ket' => 'Dari jadwal mingguan; jadwal per tanggal menimpa, libur dan cuti tidak tampil', 'noun' => 'jadwal', 'cariPh' => 'Cari staf', 'cari' => ['t.name'],
                'kolom' => [['nama', 'Staf', 'b', 'kategori'], ['cabang', 'Cabang'], ['tgl', 'Tanggal', 'tgld'], ['mulai', 'Mulai'], ['selesai', 'Selesai'], ['durasi', 'Durasi']],
                'select' => "t.name AS nama, IF(t.category = 'cs', 'CS', 'Terapis') AS kategori, br.name AS cabang, d.tgl, TIME_FORMAT($mulai, '%H.%i') AS mulai, TIME_FORMAT($selesai, '%H.%i') AS selesai, CONCAT($menit DIV 60, ' jam ', MOD($menit, 60), ' mnt') AS durasi",
                'from' => $from, 'where' => $w, 'bind' => $b, 'order' => 'd.tgl DESC, br.name, t.name']],
        ];
    }

    private static function r_tipstaff(LaporanCtx $c): array
    {
        [$w, $b] = self::dasar($c);
        $from = 'FROM sale_tips x JOIN sales s ON s.id = x.sale_id JOIN therapists t ON t.id = x.therapist_id JOIN branches b ON b.id = s.branch_id';
        $ok = "SUM(CASE WHEN s.status = 'completed' THEN x.amount ELSE 0 END)";
        $kembali = "SUM(CASE WHEN s.status = 'void' THEN x.amount ELSE 0 END)";
        $k = self::satu("SELECT CAST(COALESCE($ok - $kembali, 0) AS SIGNED) AS total, COUNT(DISTINCT x.therapist_id) AS staf $from $w", $b);

        return [
            'kpi' => [['Total tip', $k->total, 'rp', 'setelah refund'], ['Staf menerima tip', $k->staf, 'num', 'di periode ini']],
            'bagian' => [['judul' => 'Tip berdasarkan staff', 'noun' => 'staf', 'cari' => ['t.name'],
                'kolom' => [['nama', 'Staf'], ['cabang', 'Cabang'], ['terkumpul', 'Tip terkumpul', 'rp'], ['refund', 'Tip di-refund', 'rp'], ['total', 'Total tip', 'rpb'], ['rata', 'Rata-rata per tip', 'rp']],
                'select' => "t.name AS nama, b.name AS cabang, CAST($ok AS SIGNED) AS terkumpul, -CAST($kembali AS SIGNED) AS refund, CAST($ok - $kembali AS SIGNED) AS total, CAST(AVG(x.amount) AS SIGNED) AS rata",
                'from' => $from, 'where' => $w, 'bind' => $b, 'group' => 'GROUP BY t.id, t.name, b.id, b.name', 'order' => 'total DESC, nama']],
        ];
    }

    // Baris komisi: komisi terapis (dari baris layanan/produk) digabung komisi CS (voucher, Magic Card, produk) dari faktur selesai
    private static function komisiDari(LaporanCtx $c): array
    {
        // faktur kredit riwayat Zenwel (void + refund) ikut dan MENGURANGI komisi, sama dengan komisi minus di Zenwel
        [$w, $b] = self::jual($c, "(s.status = 'completed' OR (s.origin = 'zenwel' AND s.status = 'void' AND s.refund_status <> 'none'))");
        $kolom = "s.id AS sale_id, s.sold_at, s.invoice_no, b.name AS cabang, COALESCE(cu.name, 'Umum') AS customer, i.item_type, i.item_name, CAST(i.qty AS SIGNED) * ".self::TANDA." AS qty, CAST(i.net_amount AS SIGNED) * ".self::TANDA." AS nilai";
        $dari = 'FROM sale_items i JOIN sales s ON s.id = i.sale_id JOIN branches b ON b.id = s.branch_id LEFT JOIN customers cu ON cu.id = s.customer_id';
        $a = "SELECT t.name AS staf, $kolom, i.commission_label AS label, CAST(i.commission_amount AS SIGNED) * ".self::TANDA." AS komisi $dari JOIN therapists t ON t.id = i.therapist_id $w AND i.commission_amount > 0";
        $d = "SELECT t.name AS staf, $kolom, i.cs_commission_label AS label, CAST(i.cs_commission_amount AS SIGNED) * ".self::TANDA." AS komisi $dari JOIN therapists t ON t.id = s.cs_id $w AND i.cs_commission_amount > 0";
        // terapis tambahan (treatment 2+ terapis): satu baris komisi per terapis, sama dengan menu Komisi
        $x = "SELECT t.name AS staf, $kolom, x.commission_label AS label, CAST(x.commission_amount AS SIGNED) * ".self::TANDA." AS komisi $dari JOIN sale_item_therapists x ON x.sale_item_id = i.id JOIN therapists t ON t.id = x.therapist_id $w AND x.commission_amount > 0";

        return ["FROM ($a UNION ALL $d UNION ALL $x) k", [...$b, ...$b, ...$b]];
    }

    private static function r_komisiringkas(LaporanCtx $c): array
    {
        [$from, $b] = self::komisiDari($c);
        $s = fn (string $kondisi, string $kolom) => "CAST(COALESCE(SUM(CASE WHEN $kondisi THEN k.$kolom ELSE 0 END), 0) AS SIGNED)";
        $lay = "k.item_type = 'service'";
        $prd = "k.item_type = 'product'";
        $vch = "k.item_type IN ('voucher', 'membership')";
        $hitung = $s($lay, 'nilai').' AS nilai_layanan, '.$s($lay, 'komisi').' AS komisi_layanan, '.$s($prd, 'nilai').' AS nilai_produk, '.$s($prd, 'komisi').' AS komisi_produk, '.$s($vch, 'nilai').' AS nilai_voucher, '.$s($vch, 'komisi').' AS komisi_voucher, CAST(COALESCE(SUM(k.komisi), 0) AS SIGNED) AS total';
        $k = self::satu("SELECT COUNT(DISTINCT k.staf) AS staf, CAST(COALESCE(SUM(k.komisi), 0) AS SIGNED) AS total $from", $b);

        return [
            'kpi' => [['Staf berkomisi', $k->staf, 'num', 'di periode ini'], ['Total komisi', $k->total, 'rp', 'terapis + CS']],
            'bagian' => [['judul' => 'Ringkasan komisi staff', 'noun' => 'staf', 'cari' => ['k.staf'],
                'kolom' => [['nama', 'Staf', 'b', 'cabang'], ['nilai_layanan', 'Penjualan layanan', 'rp'], ['komisi_layanan', 'Komisi layanan', 'rp'], ['nilai_produk', 'Penjualan produk', 'rp'], ['komisi_produk', 'Komisi produk', 'rp'], ['nilai_voucher', 'Penjualan voucher & Magic Card', 'rp'], ['komisi_voucher', 'Komisi voucher & Magic Card', 'rp'], ['total', 'Total komisi', 'rpb']],
                'select' => 'k.staf AS nama, MIN(k.cabang) AS cabang, '.$hitung, 'from' => $from, 'where' => 'WHERE 1 = 1', 'bind' => $b, 'group' => 'GROUP BY k.staf', 'order' => 'total DESC, nama', 'jumlah' => $hitung]],
        ];
    }

    private static function r_komisirinci(LaporanCtx $c): array
    {
        [$from, $b] = self::komisiDari($c);
        $k = self::satu("SELECT COUNT(*) AS n, CAST(COALESCE(SUM(k.komisi), 0) AS SIGNED) AS total $from", $b);

        return [
            'kpi' => [['Baris komisi', $k->n, 'num', 'baris faktur'], ['Total komisi', $k->total, 'rp', 'terapis + CS']],
            'bagian' => [['judul' => 'Komisi staff terperinci', 'noun' => 'baris', 'cariPh' => 'Cari staf, faktur, atau item', 'cari' => ['k.staf', 'k.invoice_no', 'k.item_name', 'k.customer'],
                'kolom' => [['tipe', 'Tipe'], ['sold_at', 'Tanggal faktur', 'tgl'], ['invoice_no', 'Faktur', 'faktur'], ['customer', 'Customer'], ['staf', 'Staf'], ['item_name', 'Item'], ['qty', 'Qty', 'num'], ['nilai', 'Nilai penjualan', 'rp'], ['label', 'Aturan komisi'], ['komisi', 'Komisi', 'rpb']],
                'select' => "k.sale_id, CASE k.item_type WHEN 'service' THEN 'Layanan' WHEN 'product' THEN 'Produk' WHEN 'voucher' THEN 'Voucher' ELSE 'Magic Card' END AS tipe, k.sold_at, k.invoice_no, k.customer, k.staf, k.item_name, k.qty, k.nilai, k.label, k.komisi",
                'from' => $from, 'where' => 'WHERE 1 = 1', 'bind' => $b, 'order' => 'k.sold_at DESC, k.invoice_no', 'jumlah' => 'CAST(COALESCE(SUM(k.komisi), 0) AS SIGNED) AS komisi']],
        ];
    }

    private static function r_komisiitem(LaporanCtx $c): array
    {
        [$from, $b] = self::komisiDari($c);
        $k = self::satu("SELECT COUNT(DISTINCT k.staf) AS staf, CAST(COALESCE(SUM(k.komisi), 0) AS SIGNED) AS total $from", $b);

        return [
            'kpi' => [['Staf berkomisi', $k->staf, 'num', 'di periode ini'], ['Total komisi', $k->total, 'rp', 'terapis + CS']],
            'bagian' => [['judul' => 'Rincian komisi staf (grup berdasarkan item)', 'noun' => 'baris', 'cariPh' => 'Cari staf atau item', 'cari' => ['k.staf', 'k.item_name'],
                'kolom' => [['staf', 'Staf'], ['item_name', 'Item'], ['qty', 'Qty', 'num'], ['nilai', 'Nilai penjualan', 'rp'], ['komisi', 'Komisi', 'rpb']],
                'select' => 'k.staf, k.item_name, CAST(SUM(k.qty) AS SIGNED) AS qty, CAST(SUM(k.nilai) AS SIGNED) AS nilai, CAST(SUM(k.komisi) AS SIGNED) AS komisi', 'from' => $from, 'where' => 'WHERE 1 = 1', 'bind' => $b,
                'group' => 'GROUP BY k.staf, k.item_name', 'order' => 'k.staf, komisi DESC', 'jumlah' => 'CAST(COALESCE(SUM(k.qty), 0) AS SIGNED) AS qty, CAST(COALESCE(SUM(k.nilai), 0) AS SIGNED) AS nilai, CAST(COALESCE(SUM(k.komisi), 0) AS SIGNED) AS komisi']],
        ];
    }

    // ---------------------------------------------------------------- Pelanggan

    private static function r_pelanggan(LaporanCtx $c): array
    {
        [$cs, $cb] = $c->cab('cu.branch_id');
        $w = "WHERE 1 = 1$cs";
        // belanja dan kunjungan = angka Zenwel yang sudah tersimpan di customers + transaksi POS sesudahnya (origin 'pos')
        $from = "FROM customers cu
            LEFT JOIN (SELECT customer_id, COUNT(*) AS n, SUM(grand_total) AS total, MAX(sold_at) AS terakhir FROM sales WHERE status = 'completed' AND origin = 'pos' GROUP BY customer_id) sl ON sl.customer_id = cu.id
            LEFT JOIN (SELECT customer_id, COUNT(*) AS n FROM appointments WHERE status = 'done' AND origin = 'pos' GROUP BY customer_id) ag ON ag.customer_id = cu.id
            LEFT JOIN (SELECT customer_id, SUM(points) AS poin FROM point_ledger GROUP BY customer_id) pt ON pt.customer_id = cu.id";
        // Tanggal Zenwel dari janji temu terakhir (bisa jadwal ke depan atau salah ketik tahun): yang melewati sekarang diabaikan, bukan kunjungan.
        $zl = 'IF(cu.zenwel_last_visit_at > NOW(), NULL, cu.zenwel_last_visit_at)';
        $k = self::satu("SELECT COUNT(*) AS n, SUM(cu.member_id IS NOT NULL) AS member FROM customers cu $w", $cb);

        return [
            'kpi' => [['Pelanggan', $k->n, 'num', 'tercatat'], ['Member', (int) $k->member, 'num', 'punya Member ID']],
            'bagian' => [['judul' => 'Daftar pelanggan', 'noun' => 'pelanggan', 'cariPh' => 'Cari nama, HP, atau email', 'cari' => ['cu.name', 'cu.phone', 'cu.email', 'cu.member_id'],
                'kolom' => [['nama', 'Nama', 'b', 'member_id'], ['phone', 'No HP', 'hp'], ['email', 'Email'], ['gender', 'Gender'], ['birth_date', 'Tanggal lahir', 'tgld'], ['kunjungan', 'Kunjungan', 'num'], ['noshow', 'Tidak datang', 'num'], ['belanja', 'Total belanja', 'rp'], ['poin', 'Poin', 'num'], ['terakhir', 'Terakhir belanja', 'tgl']],
                'select' => "cu.name AS nama, cu.member_id, cu.phone, cu.email, CASE cu.gender WHEN 'F' THEN 'Perempuan' WHEN 'M' THEN 'Laki-laki' END AS gender, cu.birth_date, (cu.zenwel_visits + COALESCE(ag.n, 0)) AS kunjungan, cu.zenwel_no_shows AS noshow, "
                    .'CAST(cu.zenwel_total_sales + COALESCE(sl.total, 0) AS SIGNED) AS belanja, CAST(COALESCE(pt.poin, 0) AS SIGNED) AS poin, '
                    ."(CASE WHEN sl.terakhir IS NULL THEN $zl WHEN $zl IS NULL THEN sl.terakhir ELSE GREATEST(sl.terakhir, $zl) END) AS terakhir",
                'from' => $from, 'where' => $w, 'bind' => $cb, 'order' => 'cu.name, cu.id']],
        ];
    }

    // ---------------------------------------------------------------- Point Loyalitas

    private static function r_poinbisa(LaporanCtx $c): array
    {
        [$cs, $cb] = $c->cab('k.branch_id');
        $from = "FROM (SELECT l.created_at AS waktu, s.id AS sale_id, s.invoice_no, cu.name AS customer, IF(l.type = 'earn', 'Didapat', 'Refund') AS status, l.points AS poin, COALESCE(s.branch_id, cu.branch_id) AS branch_id
                FROM point_ledger l JOIN customers cu ON cu.id = l.customer_id LEFT JOIN sales s ON s.id = l.sale_id WHERE l.type IN ('earn', 'void') AND l.created_at >= ? AND l.created_at < ?
            UNION ALL SELECT z.occurred_at, s.id, s.invoice_no, cu.name, IF(z.status = 'earned', 'Didapat', 'Refund'), z.points, COALESCE(s.branch_id, cu.branch_id)
                FROM zenwel_points z JOIN customers cu ON cu.id = z.customer_id LEFT JOIN sales s ON s.id = z.sale_id WHERE z.occurred_at >= ? AND z.occurred_at < ?) k";
        $w = "WHERE 1 = 1$cs";
        $b = [$c->a, $c->b, $c->a, $c->b, ...$cb];
        $k = self::satu("SELECT COUNT(*) AS n, CAST(COALESCE(SUM(k.poin), 0) AS SIGNED) AS poin $from $w", $b);

        return [
            'kpi' => [['Poin bersih', $k->poin, 'snum', 'didapat dikurangi refund'], ['Mutasi poin', $k->n, 'num', 'di periode ini']],
            'bagian' => [['judul' => 'Point yang bisa digunakan', 'ket' => 'Poin tidak kedaluwarsa. Penukaran poin ada di Penggunaan point (diskon)', 'noun' => 'mutasi', 'cariPh' => 'Cari faktur atau customer', 'cari' => ['k.invoice_no', 'k.customer'],
                'kolom' => [['waktu', 'Tanggal', 'tgl'], ['invoice_no', 'Faktur', 'faktur'], ['customer', 'Customer'], ['kedaluwarsa', 'Kedaluwarsa'], ['status', 'Status'], ['poin', 'Poin', 'snum']],
                'select' => "k.waktu, k.sale_id, k.invoice_no, k.customer, 'Tanpa kedaluwarsa' AS kedaluwarsa, k.status, k.poin", 'from' => $from, 'where' => $w, 'bind' => $b, 'order' => 'k.waktu DESC',
                'jumlah' => 'CAST(COALESCE(SUM(k.poin), 0) AS SIGNED) AS poin']],
        ];
    }

    private static function r_poinpakai(LaporanCtx $c): array
    {
        [$w, $b] = self::jual($c);
        $from = "FROM sale_payments p JOIN sales s ON s.id = p.sale_id JOIN payment_methods m ON m.id = p.payment_method_id AND m.type = 'point' LEFT JOIN customers cu ON cu.id = s.customer_id";
        $k = self::satu("SELECT COUNT(*) AS n, CAST(COALESCE(SUM(p.points_used), 0) AS SIGNED) AS poin, CAST(COALESCE(SUM(p.amount), 0) AS SIGNED) AS nilai $from $w", $b);

        return [
            'kpi' => [['Penukaran poin', $k->n, 'num', 'faktur selesai'], ['Poin ditukar', $k->poin, 'num', 'poin'], ['Nilai diskon', $k->nilai, 'rp', 'menjadi pembayaran']],
            'bagian' => [['judul' => 'Penggunaan point (diskon)', 'noun' => 'penukaran', 'cariPh' => 'Cari faktur atau customer', 'cari' => ['s.invoice_no', 'cu.name'],
                'kolom' => [['sold_at', 'Tanggal', 'tgl'], ['invoice_no', 'Faktur', 'faktur'], ['customer', 'Customer'], ['poin', 'Poin ditukar', 'num'], ['nilai', 'Nilai diskon', 'rpb']],
                'select' => "s.id AS sale_id, s.sold_at, s.invoice_no, COALESCE(cu.name, 'Umum') AS customer, p.points_used AS poin, p.amount AS nilai", 'from' => $from, 'where' => $w, 'bind' => $b, 'order' => 's.sold_at DESC, p.id DESC',
                'jumlah' => 'CAST(COALESCE(SUM(p.points_used), 0) AS SIGNED) AS poin, CAST(COALESCE(SUM(p.amount), 0) AS SIGNED) AS nilai']],
        ];
    }
}
