<?php

// Satu-satunya peta izin: sidebar dan middleware `akses:<kunci>` membaca file ini.
// Urutan = urutan sidebar (keputusan user 24 Nov). Mengubah akses cukup di sini.
// Owner (keputusan user 27 Nov): hanya memantau, yaitu Beranda dan Analitik. Tidak ada menu lain dan tidak ada aksi tulis.
// Kasir khusus CS (keputusan user 27 Nov): Admin tidak menutup transaksi. Agenda: CS (cabangnya) + Admin pusat (semua cabang, keputusan user 8 Des); tombol Bayar tetap hanya CS.
return [
    'menus' => [
        'beranda'    => ['label' => 'Beranda',    'path' => '/',           'roles' => ['cs', 'admin', 'owner']],
        'kasir'      => ['label' => 'Kasir',      'path' => '/kasir',      'roles' => ['cs']],
        'agenda'     => ['label' => 'Agenda',     'path' => '/agenda',     'roles' => ['cs', 'admin']],
        'voucher'    => ['label' => 'Voucher',    'path' => '/voucher',    'roles' => ['cs', 'admin']],
        'toko'       => ['label' => 'Member App',   'path' => '/toko',      'roles' => ['cs', 'admin']],   // CS hanya cabangnya, Admin semua cabang
        'produk'     => ['label' => 'Produk',     'path' => '/produk',     'roles' => ['cs', 'admin']],
        'layanan'    => ['label' => 'Layanan',    'path' => '/layanan',    'roles' => ['cs', 'admin']],   // CS: layanan cabangnya sendiri
        'terapis'    => ['label' => 'Staff',      'path' => '/terapis',    'roles' => ['cs', 'admin']],   // CS: staf cabangnya sendiri (5 Des)
        'customer'   => ['label' => 'Customer',   'path' => '/customer',   'roles' => ['cs', 'admin']],
        'analitik'   => ['label' => 'Analitik',   'path' => '/analitik',   'roles' => ['cs', 'admin', 'owner']],
        'komisi'     => ['label' => 'Komisi',     'path' => '/komisi',     'roles' => ['cs', 'admin']],   // CS: cabangnya sendiri, total komisi per orang saja
        'void'       => ['label' => 'Void',       'path' => '/void',       'roles' => ['admin']],
        'pengaturan' => ['label' => 'Pengaturan', 'path' => '/pengaturan', 'roles' => ['admin']],
    ],

    // Sub-menu Pengaturan = pengaturan umum saja (Layanan, Terapis, Void sudah jadi menu utama). Kunci = bagian URL: /pengaturan/<kunci>. Hanya Admin.
    'pengaturan' => [
        'cabang'     => ['label' => 'Cabang & pajak',     'icon' => 'store',  'roles' => ['admin']],
        'metode'     => ['label' => 'Metode bayar',       'icon' => 'card',   'roles' => ['admin']],
        'akun'       => ['label' => 'Akun staf',          'icon' => 'user',   'roles' => ['admin']],
        'membership' => ['label' => 'Membership & poin',  'icon' => 'star',   'roles' => ['admin']],
        'diskon'     => ['label' => 'Tipe diskon',        'icon' => 'tag',    'roles' => ['admin']],
        'alasan'     => ['label' => 'Alasan pembatalan',  'icon' => 'close',  'roles' => ['admin']],
        'wa'         => ['label' => 'Template WhatsApp',  'icon' => 'agenda', 'roles' => ['admin']],
    ],

    // Izin aksi di luar menu. Dipakai middleware `akses:<kunci>` dan dikirim ke UI sebagai `can`.
    'abilities' => [
        'pengaturan_ubah' => ['admin'],
        'layanan_ubah' => ['admin'],            // tambah/ubah layanan, durasi (harga), bahan, salin/kirim ke cabang lain, dan paket; CS hanya melihat (keputusan user 15 Des)
        'produk_ubah' => ['admin'],
        'staf_ubah' => ['cs', 'admin'],  // tambah/ubah terapis & CS, jam kerja, libur; CS hanya cabangnya, tanpa pindah cabang (5 Des)     // tambah/ubah/hapus produk; CS hanya lihat
        'restock' => ['admin'],   // CS hanya melihat produk dan pergerakan stok (keputusan user 15 Des)
        'opname' => ['admin'],    // idem
        'customer_ubah' => ['cs', 'admin'],  // tambah/ubah customer
        'customer_ekspor' => ['admin'],      // unduh data member (Excel)
        'customer_hapus' => ['admin'],       // hapus, gabung duplikat, sesuaikan poin
        'agenda_ubah' => ['cs', 'admin'],    // buat/ubah agenda, ganti status, atur libur terapis (CS hanya cabangnya)
        'sale_ajukan' => ['cs', 'admin'],    // ajukan void/refund dari detail faktur (CS hanya di cabangnya)
        'sale_ubah' => ['cs', 'admin'],      // ganti customer, terapis per treatment, CS bertugas, catatan, tanggal & koreksi metode/nominal pembayaran di faktur selesai; alasan wajib, tercatat audit (CS hanya cabangnya)
        'sale_putuskan' => ['admin'],          // setujui/tolak void & refund, tandai refund selesai (Owner hanya memantau, 27 Nov)
        'voucher_lihat' => ['admin'],           // tab Template dan Kode voucher; CS hanya Cek Voucher
        'voucher_kelola' => ['admin'],          // template, terbit gratis, batalkan kode
        'voucher_compliment' => ['cs', 'admin'], // beri E-Gift Compliment ke customer dari halaman Customer (CS hanya template yang berlaku di cabangnya), alasan wajib
        'settlement_simpan' => ['cs'],          // CS menyimpan settlement cabangnya (termasuk pesanan online cabang itu); Admin dan Owner memantau
        'toko_admin' => ['admin'],              // Toko Online: kupon, pengaturan toko (rekening), dan mutasi bank yang belum cocok; CS tidak punya
        'faktur_lihat' => ['cs', 'admin', 'owner'], // buka struk faktur (dari Customer dan dari laporan Analitik); hanya baca
        'komisi_rinci' => ['admin'],            // jumlah item, omzet, rincian per faktur, aturan, ekspor. CS hanya melihat total komisi per orang (seperti Kimaya Reserve)
        'komisi_kelola' => ['admin'],           // tambah/ubah/nonaktifkan aturan komisi
        'komisi_koreksi' => ['admin'],          // ganti terapis / nilai komisi per baris faktur. CS tidak boleh melihat nilai/persen komisi (keputusan user 27 Nov)
    ],
];
