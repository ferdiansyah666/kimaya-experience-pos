# PRD — Member App Kimaya Experience

| | |
|---|---|
| Versi | 1.1 (jenis voucher dan jawaban pertanyaan) |
| Tanggal | 23 Desember 2026 |
| Status | Disepakati dengan product owner. Pertanyaan bagian 12 sudah terjawab |
| Melengkapi | `prd.md` di akar proyek (PRD Kimaya Experience POS v1.1) |
| Stack | Satu aplikasi dengan POS: Laravel + Inertia (React) + Tailwind, MySQL, raw SQL query |

---

## 1. Latar Belakang & Tujuan

PRD POS v1.1 mengecualikan member app dan login customer, tetapi Toko Online (M15) dan akun member sudah dibangun di kode. Dokumen ini menetapkan **member app sebagai satu produk**: halaman publik untuk membeli voucher, akun member, poin, booking lewat WhatsApp, dan satu fitur baru, **Kimaya Circle**.

**Tujuan:**
1. Pelanggan bisa membeli voucher kapan saja **tanpa login**.
2. Pelanggan yang membuat akun otomatis tercatat di data customer POS, sehingga poin dan voucher mereka terlihat di satu tempat.
3. Penjualan voucher diperluas lewat jaringan Kimaya Circle, dengan komisi yang terkontrol dan bisa diaudit.
4. Booking treatment dimudahkan lewat WhatsApp cabang, tanpa membangun sistem reservasi baru.

**Indikator sukses:**
- Setiap pesanan online yang lunas tercatat sebagai faktur dan muncul di laporan Analitik tanpa rekap manual.
- Anggota Circle bisa melihat saldo, mengajukan pencairan, dan Admin memprosesnya tanpa bantuan developer.
- Pembeli bisa menyelesaikan checkout dari ponsel tanpa membuat akun.

---

## 2. Scope

### 2.1 Masuk MVP
| No | Modul | Ringkasan | Status di kode |
|---|---|---|---|
| A1 | Landing dan Katalog | Halaman publik berisi katalog voucher dan halaman info | Ada (etalase) |
| A2 | Checkout dan Pembayaran | Beli tanpa login, transfer manual dengan nominal unik, konfirmasi staf | Ada, perlu pencabutan Moota dan penyesuaian |
| A3 | Akun Member | Daftar, masuk, Google, lengkapi data, profil | Ada, perlu aturan gabung HP |
| A4 | Poin | Lihat saldo, tukar jadi potongan di checkout online dan kasir | Lihat saldo ada, tukar online baru |
| A5 | Voucher Saya dan Pesanan | Daftar kode voucher, QR, status, riwayat pesanan | Ada |
| A6 | Booking via WhatsApp | Form permintaan jadwal (layanan, cabang, tanggal, jam pilihan), lalu dialihkan ke WA cabang | Baru |
| A7 | Kimaya Circle | Kode dan link referral, komisi, saldo, pencairan | Baru |
| A8 | Jenis Voucher | Satu halaman Voucher untuk semua: Dijual, Promo tautan, Untuk 1 customer, E-Gift Compliment | Sudah dikoding |

### 2.2 Tidak masuk (sengaja dibuang)
Tier member, booking yang tersimpan di sistem atau cek slot, payment gateway, Moota, unggah bukti transfer, tukar poin menjadi voucher, halaman cek poin tanpa login, perhitungan pajak komisi, refund otomatis.

---

## 3. Role & Hak Akses

| Role | Cakupan | Fungsi di member app |
|---|---|---|
| Pengunjung | Tanpa login | Melihat katalog, membeli, membuka halaman pesanan lewat token, booking via WA |
| Member | Akun login | Semua fitur pengunjung, plus poin, voucher saya, riwayat pesanan, profil |
| Anggota Circle | Member yang disetujui Admin | Semua fitur member, plus menu Kimaya Circle |
| CS | 1 cabang di POS | Menandai pesanan online lunas, mengirim kode voucher lewat WA. Tidak melihat nilai komisi |
| Admin | Semua cabang | Kelola katalog, anggota Circle, pencairan, pengaturan. Menandai lunas, koreksi saldo |
| Owner | Semua cabang | Hanya memantau di Analitik |

### 3.1 Matriks akses (bagian staf)

| Fitur | CS | Admin | Owner |
|---|:-:|:-:|:-:|
| Lihat pesanan online | ya | ya | - |
| Tandai pesanan online lunas (dengan referensi mutasi) | ya | ya | - |
| Kirim kode voucher lewat WA | ya | ya | - |
| Aktifkan Magic Card dari pesanan | ya | ya | - |
| Kelola produk, kupon, pengaturan toko | - | ya | - |
| Setujui atau tolak pengajuan anggota Circle | - | ya | - |
| Atur komisi dan diskon Circle, masa tahan, minimal cair | - | ya | - |
| Lihat nilai komisi Circle | - | ya | pantau di Analitik |
| Setujui pencairan, tandai selesai, koreksi saldo | - | ya | - |
| Settlement online (simpan) | - | ya | pantau |

CS terkunci ke cabangnya. Pesanan online dimiliki satu cabang outlet (`shop_orders.branch_id`), jadi CS cabang itu yang melihat dan menandai lunas. Tidak ada pelonggaran akses. Admin melihat semua cabang.

---

## 4. Kebutuhan Fungsional

### A1. Landing dan Katalog
- Katalog dikelompokkan **per cabang** (sudah begitu di kode): pembeli memilih cabang dulu, hanya cabang outlet yang punya produk aktif. Satu pesanan hanya untuk satu cabang.
- Kartu voucher diambil langsung dari template voucher berjenis Dijual yang "Dijual di" Kasir + online atau Hanya online: kartu otomatis dari data template (atau foto bila diunggah), kategori, nama, harga, harga coret, dan badge hemat. Halaman Produk Toko Online hanya untuk Magic Card (`shop_products`).
- Pencarian nama produk ada di header. Filter kategori memakai `voucher_templates.category` (teks bebas, satu kategori per voucher).
- Hanya voucher aktif, dalam periode jual, dan berlaku di cabang yang dipilih yang tampil. Kuota habis tampil "Habis". Template hasil impor Zenwel tidak pernah tampil.
- Masa berlaku tampil per voucher: "Berlaku sampai 31 Jul 2027" (template mode tanggal), "Berlaku 90 hari sejak dibayar" (mode hari), "Berlaku seumur hidup" (Magic Card).
- Halaman detail = satu `voucher_templates`: nama, jenis (type + value), harga jual dan coret, minimal transaksi, masa berlaku, periode jual, sisa kuota, berlaku di cabang/layanan/produk, syarat (`description`). Gambar di kiri adalah kartu voucher otomatis dari data template, atau foto bila Admin mengunggahnya.
- Voucher unggulan belum ada di sistem. Usulan tanpa kolom baru: beberapa produk pertama menurut `sort_order`.
- Daftar cabang: nama, alamat, telepon, jam buka (teks bebas) dari tabel `branches`. Tidak ada foto cabang di database.
- Halaman info: Tentang Kami, Syarat dan Ketentuan, Kebijakan Privasi, Kontak.
- Tombol "Booking via WhatsApp" dari landing (lihat A6).
- Tidak ada kode produk dan tidak ada poin benefit di halaman produk (ketentuan PIC 27 Nov).

### A2. Checkout dan Pembayaran
**Alur pembeli:** katalog, pilih cabang dan voucher, keranjang, checkout, layar bayar, transfer, halaman status, kode voucher terbit setelah lunas.

**Checkout:**
- Pembeli mengisi nama dan nomor HP (wajib, dinormalisasi ke format 62...). Tanggal lahir wajib bila membeli Magic Card.
- Satu kolom kode untuk **kupon atau kode Circle**, satu kode per pesanan. Kolom yang sama menerima link referral (`?ref=KODE`) yang mengisinya otomatis.
- Bila pembeli login dan berstatus member, tersedia opsi **Pakai poin** (lihat A4).
- Sistem menghitung total di server: subtotal, diskon, poin, kode unik, total yang harus ditransfer.

**Layar bayar:** rekening tujuan, nominal persis (sudah termasuk kode unik), batas waktu, tombol salin, dan tombol "Saya sudah transfer, hubungi CS" yang membuka pilihan cabang, lalu WhatsApp CS cabang itu dengan pesan terisi (nomor pesanan, nominal, nama). Tidak ada unggah bukti transfer dan tidak ada gambar yang disimpan.

**Konfirmasi lunas (manual):**
- CS atau Admin mencocokkan nominal unik dengan mutasi rekening, lalu menandai pesanan lunas.
- Wajib mengisi **waktu transfer** sesuai mutasi bank (WIB, tidak boleh sebelum pesanan dibuat atau di masa depan). Waktu ini menjadi waktu penjualan. Bila tanggalnya sudah di-settle, penjualan jatuh ke waktu pelunasan.
- Wajib mengisi referensi mutasi bank (tanggal, nominal, nama pengirim). Tercatat di audit log: siapa dan kapan.
- Setelah lunas, sistem dalam satu transaksi database membuat faktur, pembayaran, dan menerbitkan kode voucher.
- Halaman status pesanan beralamat token acak panjang (40 karakter), berisi kode voucher, QR, masa berlaku, cabang berlaku, syarat, dan faktur.

**Status pesanan:** `unpaid`, `paid`, `completed`, `expired`, `cancelled`, `refunded`, `review` (nominal tidak cocok, stok habis, atau transfer terlambat; ditinjau staf).

**Refund:** tidak ada refund setelah lunas, kecuali kesalahan sistem atau transfer ganda. Kebijakan ini wajib ditulis di halaman produk dan checkout.

**Magic Card online:** pesanan masuk antrean. Staf mengaktifkan member dari pesanan (customer wajib punya HP dan tanggal lahir), lalu menekan "Kirim WA" berisi Member ID.

**Pencatatan:**
| Hal | Aturan |
|---|---|
| Faktur | `sales` di cabang outlet pemilik pesanan, `channel = online`, nomor `KE-<kode cabang>-yymmdd-NNNN` |
| Pembayaran | Metode transfer manual, `reference` berisi referensi mutasi yang diisi staf |
| Customer | Pembeli tanpa login tidak menjadi customer. Datanya hanya di pesanan dan kode voucher. `sales.customer_id` terisi bila pembeli login, atau saat Magic Card diaktifkan |
| Settlement | Settlement online per tanggal, disimpan Admin. Total aktual diketik manual dari mutasi rekening, selisih wajib catatan. Ada baris info Poin bertanda minus |

### A3. Akun Member
- Daftar dengan nama, nomor HP, email, dan sandi. Alternatif: masuk dengan Google, lalu melengkapi data (HP wajib).
- Masuk dengan email atau HP dan sandi. Sesi member terpisah dari login staf.
- Data akun masuk ke tabel customer POS. Nomor HP unik dan dinormalisasi.
- **Gabung dengan customer yang sudah ada:** bila HP sudah ada di customer POS, akun tersambung ke customer itu, bukan membuat duplikat. Verifikasinya memakai HP dan tanggal lahir yang cocok, tanpa OTP.
- Profil: data diri hanya ditampilkan (nama, email, HP, tanggal lahir, member sejak). Perubahan lewat CS karena HP + tanggal lahir menghubungkan akun ke data kasir (sesuai kode sekarang). Ganti sandi mandiri belum ada.
- Lupa sandi: tautan WhatsApp ke CS (pilih cabang), belum ada reset otomatis.
- Riwayat pesanan akun juga memuat pesanan yang HP pembelinya sama dengan HP akun, jadi pesanan lama tanpa login ikut tampil (sesuai kode sekarang).

### A4. Poin
- Halaman Poin menampilkan saldo dan riwayat mutasi.
- **Tukar di checkout online dan di kasir:** kelipatan 250 poin = potongan Rp5.000.
- Aturan online:
  1. Hanya untuk member yang login.
  2. Poin **dikunci** saat pesanan dibuat (mutasi ledger), dikembalikan bila pesanan `expired`, `cancelled`, atau di-void karena kesalahan sistem atau transfer ganda.
  3. Boleh bersama diskon Circle. Tidak ada batas persentase per pesanan.
  4. Total yang harus ditransfer tetap lebih dari Rp0. Sisa poin yang tidak terpakai tetap tersimpan.
  5. Poin diperlakukan sebagai metode bayar, bukan diskon, sehingga tidak mengurangi dasar komisi Circle.
- Pembelian online (voucher dan Magic Card) tidak menghasilkan poin.

### A5. Voucher Saya dan Pesanan
- **Voucher saya:** daftar kode voucher milik akun, dengan QR, status (aktif, terpakai, kedaluwarsa, dibatalkan), dan masa berlaku.
- **Pesanan:** riwayat pesanan akun dengan status dan tautan ke halaman pesanan.
- Pesanan lama tanpa login muncul di akun bila HP pembelinya sama.
- Voucher yang bisa dipakai beberapa kali menampilkan sisa, misalnya "Sisa 3 dari 5".

### A6. Booking via WhatsApp (form permintaan jadwal)
**Alur:** pilih cabang, pilih layanan dan durasi (layanan dimiliki tiap cabang), pilih **tanggal** dan **jam pilihan**, isi nama dan catatan opsional, tekan "Kirim Permintaan via WhatsApp", lalu dialihkan ke `wa.me/<nomor WA cabang>?text=<pesan terisi>`.
- Ini **permintaan jadwal, bukan booking pasti**. Layar dan pesan menyebut bahwa CS cabang akan mengonfirmasi atau menawarkan jam lain.
- Layanan tampil dengan durasinya dari `service_variants`. Ada pilihan "Belum tahu, minta saran CS". Nama layanan boleh sama di beberapa cabang.
- Tanggal tidak boleh di masa lalu. Paling cepat hari ini. Jam buka cabang (`branches.opening_hours`) berupa teks bebas, jadi ditampilkan sebagai petunjuk, pelanggan mengisi jam yang diinginkan, dan CS yang memastikan.
- Isian: layanan, durasi, cabang, tanggal, jam pilihan, nama (terisi otomatis bila login), catatan (alergi, preferensi terapis).
- Isi pesan tetap di kode dan memuat semua isian di atas. Bisa dipindah ke Pengaturan WA bila Admin perlu mengubahnya.
- Tidak wajib login.
- Sistem **tidak menyimpan booking dan tidak mengecek slot**. CS cabang membalas dan membuat agenda manual di POS (M4).
- Nomor WA cabang = kolom `phone` di data cabang. Cabang tanpa nomor memakai nomor pusat (`wa_cs`).

### A7. Kimaya Circle
**Status keanggotaan Circle:** `belum daftar` → `diajukan` → `aktif` (atau `ditolak`, `ditangguhkan`).

**Pendaftaran:**
- Semua member boleh mengajukan lewat menu Kimaya Circle, lalu Admin menyetujui atau menolak.
- Admin juga bisa menambahkan anggota Circle langsung dari customer yang ada.
- Setiap anggota Circle mendapat satu **kode referral** dan satu **link** (`?ref=KODE`). Kode pendek, tidak membedakan huruf besar dan kecil, tanpa karakter yang mirip (0/O, 1/I), dan tidak diubah setelah dibuat. Bila perlu diganti, kode lama dinonaktifkan dan dibuat baru supaya riwayat komisi tetap jelas.

**Voucher yang ikut:** hanya template voucher yang ditandai Admin ("Ikut Circle"). Voucher lain di pesanan yang sama dibeli normal dan tidak menghasilkan komisi.

**Diskon pembeli:** diatur Admin, global dan per voucher (nilai per voucher menimpa nilai global). Berlaku bila kode Circle dipakai di checkout.

**Komisi:**
| Aspek | Aturan |
|---|---|
| Penerima | Anggota Circle. CS tidak mendapat komisi dari penjualan online |
| Tipe | Persen atau nominal tetap, diatur Admin global dan per voucher (spesifik menang) |
| Dasar hitung | Nilai baris setelah diskon pembeli. Nominal dikalikan jumlah. Poin tidak mengurangi dasar |
| Saat | Terbentuk saat pesanan ditandai lunas |
| Snapshot | Nilai disimpan per baris penjualan, perubahan aturan tidak mengubah transaksi lama |
| Batal | Komisi ikut batal bila pesanan di-void atau refund |
| Mesin | Memakai mesin aturan komisi yang sudah ada (`commission_rules`) dengan penerima baru `affiliate` |

**Larangan beli sendiri:** bila nomor HP pembeli sama dengan HP anggota Circle, sistem menampilkan peringatan saat staf menandai lunas, dan kode ditolak bila pembeli login sebagai anggota Circle yang sama. Admin bisa membatalkan komisi yang mencurigakan.

**Saldo dan status komisi:** saldo dicatat sebagai ledger (komisi masuk, komisi batal, pencairan, koreksi). Status per komisi:

`pending` → `tersedia` → `diajukan` → `dicairkan`, atau `dibatalkan`.

**Syarat cair:** komisi dianggap tersedia bila sudah lewat **N hari** sejak lunas (bawaan 3 hari) **dan** total yang tersedia mencapai **minimal nominal** pencairan. Keduanya pengaturan Admin.

**Pencairan:**
1. Anggota Circle mengajukan, mengisi bank, nomor rekening, dan nama pemilik rekening.
2. Admin menyetujui atau menolak. Bila ditolak, saldo kembali tersedia.
3. Admin mentransfer manual lalu menandai selesai. Jumlah yang ditransfer sama dengan saldo yang diajukan.
4. Bila komisi dibatalkan setelah dicairkan, saldo menjadi minus dan Admin mengoreksi lewat penyesuaian.

**Laporan:** tab Circle di menu Komisi dan Analitik (per anggota Circle, rincian per pesanan, ekspor CSV). CS tidak melihat nilai atau persen komisi. Pajak komisi tidak dihitung di sistem.

### A8. Jenis Voucher
Semua voucher diatur di satu halaman **Voucher**. Satu voucher hanya punya satu jenis, dan setiap jenis tetap menghasilkan kode.

| Jenis | Cara dapat | Tipe | Kuota |
|---|---|---|---|
| Dijual | Dibeli. "Dijual di": Kasir + online, Hanya online, atau Hanya kasir | Semua. Gift hanya di kasir | Opsional, satu kuota gabungan kasir dan online |
| Promo tautan | Klaim lewat link `/klaim/<slug>`: isi nama dan HP, tanpa login, kode dan QR langsung tampil | Nominal, Persen, Gratis treatment | Wajib, satu nomor HP satu kode |
| Untuk 1 customer | Admin menerbitkan lewat Terbitkan gratis, maksimal 100 kode | Semua | Tidak ada |
| E-Gift Compliment | CS atau Admin, alasan wajib | Gratis treatment, Gift | Tidak ada |

- **Link voucher:** semua voucher punya link `/klaim/<slug>`, dan halamannya mengikuti jenis. Promo tautan memberi kode. Dijual online menampilkan harga dan pilihan cabang untuk membeli. Hanya kasir, Untuk 1 customer, dan E-Gift Compliment hanya menjelaskan cara mendapatkannya. Link tidak berubah walau nama voucher diganti.
- **Salin voucher:** membuat voucher baru dari voucher yang ada, nama baru wajib. Untuk memakai isi yang sama dengan jenis lain.
- **Masa tawar:** Dijual opsional, Promo tautan wajib punya tanggal akhir klaim.
- **Masa pakai:** jumlah hari (dengan batas paling lambat opsional) atau sampai tanggal tertentu, tidak lebih awal dari akhir jual atau klaim. Hari terakhir masih berlaku, WIB. Perubahan template hanya untuk kode baru.
- **Pemakaian:** Admin menentukan berapa kali (bawaan 1, Gift memakai saldo), dengan pilihan maksimal 1x per bulan kalender. Satu transaksi memakai satu jatah per kode. Void mengembalikan jatah.
- **Kuota:** pesanan online yang belum dibayar menahan kuota, dilepas saat kedaluwarsa atau batal. Penjualan yang dibatalkan mengembalikan kuota. Kode klaim yang dibatalkan tidak mengembalikan kuota, dan nomor HP itu tidak bisa klaim lagi.
- **Link klaim:** percobaan klaim dibatasi. Menonaktifkan voucher menutup link, kode yang sudah diklaim tetap berlaku.
- **Harga:** satu harga untuk kasir dan online. Perubahan harga tidak mengubah pesanan yang sudah dibuat.
- **Data lama:** kode yang sudah terbit tidak berubah. Template dengan varian online menjadi Kasir + online, yang berharga menjadi Hanya kasir, yang tanpa harga menjadi Untuk 1 customer. Perbedaan harga kasir dan online dicek dulu dengan `php artisan voucher:cek-online`.
- **Notifikasi:** semua pesan berhasil dan gagal muncul dari pojok kanan atas, pesan gagal menyebut sebab dan apa yang harus dilakukan.

---

## 5. Aturan Bisnis Utama

1. Pembeli tanpa login tidak menjadi customer. Datanya hanya di pesanan.
2. Satu pesanan hanya boleh satu kode (kupon atau Circle).
3. Total yang ditransfer harus lebih dari Rp0.
4. Pesanan lunas hanya ditandai staf (CS atau Admin) dengan referensi mutasi, tercatat di audit log.
5. Tidak ada refund setelah lunas, kecuali kesalahan sistem atau transfer ganda.
6. Poin dikunci saat pesanan dibuat dan dikembalikan bila pesanan batal atau kedaluwarsa. Poin bukan pengurang dasar komisi.
7. Komisi anggota Circle hanya dari voucher yang ditandai, dihitung dari nilai setelah diskon, disimpan sebagai snapshot, dan batal bila pesanan di-void.
8. Komisi baru bisa dicairkan setelah masa tahan dan saldo tersedia mencapai minimal nominal.
9. Transaksi tidak pernah dihapus, hanya di-void. Waktu disimpan UTC, tampil Asia/Jakarta. Uang disimpan sebagai rupiah bulat.

---

## 6. Data (usulan)

Catatan penamaan: fitur ini bernama **Kimaya Circle** dan penggunanya disebut **anggota Circle** di semua teks yang tampil. Nama tabel dan kolom di bawah tetap memakai kata `affiliate` sebagai istilah teknis di kode. PIC dan developer boleh mengganti ke `circle` bila ingin seragam.

| Tabel | Isi |
|---|---|
| `affiliates` | customer_id, kode, status, rekening (bank, nomor, nama), disetujui oleh dan kapan |
| `affiliate_ledger` | affiliate_id, jenis (komisi, batal, cairkan, koreksi), jumlah, sale_item_id, keterangan |
| `affiliate_payouts` | affiliate_id, jumlah, rekening, status (diajukan, disetujui, ditolak, selesai), diproses oleh |
| `sale_items` (kolom baru) | affiliate_id, affiliate_commission_amount, affiliate_commission_label |
| `voucher_templates` (kolom baru) | ikut_affiliate, diskon pembeli (tipe dan nilai, opsional per voucher) |
| `commission_rules` | penerima baru `affiliate`, cakupan voucher |
| `shop_orders` (kolom baru) | affiliate_id, poin yang dipakai |
| `point_ledger` | dipakai ulang (mutasi kunci dan kembalikan) |
| `branches` | tidak berubah, `phone` dipakai sebagai nomor WA cabang |
| `voucher_templates` (kolom baru, A8) | kind, sell_channel, claim_slug, category, image, max_uses, once_per_month, valid_max |
| `voucher_codes` (kolom baru, A8) | claim_phone (unik per template) |
| `shop_order_items` | variant_id boleh kosong; baris voucher memakai voucher_template_id |
| Pengaturan | masa tahan komisi, minimal pencairan, diskon dan komisi global Circle |

---

## 7. Menu & Peta Layar

**Member app (publik dan akun):** Landing, Produk, Keranjang, Checkout, Bayar, Status Pesanan, Booking via WA, Masuk, Daftar, Beranda akun, Poin, Voucher Saya, Pesanan, Profil, Kimaya Circle (Ajukan, Kode dan Link, Saldo dan Riwayat, Ajukan Pencairan).

**Admin (tambahan):** Member App > Circle (daftar, persetujuan), Member App > Pencairan, Pengaturan > Circle (komisi, diskon, masa tahan, minimal cair), template pesan booking di Pengaturan > WA, centang Ikut Circle di template voucher.

---

## 8. Kebutuhan Non-Fungsional

| Aspek | Kebutuhan |
|---|---|
| Perangkat | Mobile-first (pembeli dan anggota Circle memakai ponsel), desktop tetap didukung |
| Keamanan | Halaman pesanan lewat token acak panjang, throttle di checkout dan login, total dihitung ulang di server, tanpa data pribadi lain di halaman pesanan |
| Integritas | Lunas, faktur, kode voucher, komisi, dan poin dikerjakan dalam satu transaksi database, dengan penguncian baris |
| Audit | Tandai lunas, koreksi saldo, persetujuan pencairan, dan perubahan pengaturan Circle tercatat di audit log |
| Privasi | Etalase tidak menampilkan data member lain. Nomor rekening anggota Circle hanya terlihat Admin |
| Koneksi | Online only |

---

## 9. Diagram

| No | Diagram | Jenis |
|---|---|---|
| 9.1 | Alur pembeli tanpa login, dari katalog sampai kode voucher terbit | Activity |
| 9.2 | Status pesanan online | State |
| 9.3 | Alur pendaftaran dan persetujuan Kimaya Circle | Activity |
| 9.4 | Siklus komisi, dari pending sampai dicairkan | State |
| 9.5 | Alur pencairan komisi | Sequence |
| 9.6 | Peta layar member app | Flowchart |
| 9.7 | Use case Pengunjung, Member, Anggota Circle, CS, Admin | Use case |
| 9.8 | ERD Kimaya Circle dan poin | ERD |

Gambar siap pakai (PNG) ada di `docs/member-app/diagram/`, sumber yang bisa diedit di `design/member/diagram/kimaya-member-diagram.figcraft`. Blok Mermaid di bawah adalah versi teks dari diagram yang sama.

### 9.1 Alur Pembeli Tanpa Login

```mermaid
flowchart TD
    A(["Pembeli buka landing"]) --> B["Pilih voucher dan varian"]
    B --> C["Keranjang"]
    C --> D["Checkout: isi nama dan HP"]
    D --> E{"Punya kode kupon atau Circle?"}
    E -- "Ya" --> F["Isi kolom kode, diskon dihitung"]
    E -- "Tidak" --> G{"Login sebagai member?"}
    F --> G
    G -- "Ya" --> H["Opsi pakai poin, poin dikunci"]
    G -- "Tidak" --> I["Pesanan dibuat: total + kode unik"]
    H --> I
    I --> J["Layar bayar: rekening, nominal, batas waktu"]
    J --> K["Pembeli transfer"]
    K --> L{"Staf cocokkan dengan mutasi bank"}
    L -- "Cocok" --> M["CS atau Admin tandai lunas + referensi mutasi"]
    L -- "Tidak cocok atau terlambat" --> N["Status review"]
    L -- "Lewat batas waktu" --> O["Pesanan expired, poin dikembalikan"]
    M --> P["Faktur dibuat, kode voucher + QR terbit, komisi Circle dicatat"]
    P --> Q(["Halaman status pesanan"])
```

### 9.2 Status Pesanan Online

```mermaid
stateDiagram-v2
    [*] --> unpaid
    unpaid --> paid : staf tandai lunas
    unpaid --> expired : lewat batas waktu
    unpaid --> cancelled : pembeli membatalkan
    unpaid --> review : nominal tidak cocok atau transfer terlambat
    review --> paid : lunas manual oleh staf
    review --> cancelled : ditolak
    paid --> completed : selesai diproses
    paid --> refunded : kesalahan sistem atau transfer ganda
    expired --> [*]
    cancelled --> [*]
    completed --> [*]
    refunded --> [*]
```

### 9.3 Pendaftaran dan Persetujuan Kimaya Circle

```mermaid
flowchart TD
    A(["Member buka menu Kimaya Circle"]) --> B["Tekan Ajukan"]
    B --> C["Status diajukan"]
    C --> D{"Admin memeriksa"}
    D -- "Setuju" --> E["Status aktif: kode dan link dibuat"]
    D -- "Tolak" --> F["Status ditolak"]
    G(["Admin menambah langsung dari customer"]) --> E
    E --> H["Anggota Circle membagikan kode atau link"]
    H --> I(["Pembeli memakai kode di checkout"])
    E -- "Admin menangguhkan" --> J["Status ditangguhkan"]
```

### 9.4 Siklus Komisi

```mermaid
stateDiagram-v2
    [*] --> pending : pesanan lunas
    pending --> dibatalkan : void atau refund
    pending --> tersedia : lewat N hari
    tersedia --> dibatalkan : void atau refund
    tersedia --> diajukan : anggota Circle ajukan pencairan, saldo mencapai minimal
    diajukan --> tersedia : Admin menolak
    diajukan --> dicairkan : Admin transfer dan tandai selesai
    dicairkan --> [*]
    dibatalkan --> [*]
    note right of dicairkan
        Bila komisi dibatalkan setelah dicairkan,
        saldo menjadi minus dan Admin mengoreksi
    end note
```

### 9.5 Alur Pencairan Komisi

```mermaid
sequenceDiagram
    actor AF as Anggota Circle
    participant APP as Member App
    actor AD as Admin
    AF->>APP: Buka Saldo
    APP-->>AF: Pending, tersedia, sudah dicairkan
    AF->>APP: Ajukan pencairan dan isi rekening
    APP->>APP: Cek lewat N hari dan minimal nominal
    APP-->>AF: Pengajuan tercatat, saldo dikunci
    AD->>APP: Buka daftar Pencairan
    alt Setuju
        AD->>AD: Transfer manual ke rekening anggota Circle
        AD->>APP: Tandai selesai
        APP-->>AF: Status dicairkan
    else Tolak
        AD->>APP: Tolak dengan catatan
        APP-->>AF: Saldo kembali tersedia
    end
```

### 9.6 Peta Layar Member App

```mermaid
flowchart LR
    subgraph PUB["Publik tanpa login"]
        L["Landing"] --> PR["Produk"]
        PR --> KR["Keranjang"]
        KR --> CO["Checkout"]
        CO --> BY["Bayar"]
        BY --> ST["Status Pesanan"]
        L --> BK["Booking via WA"]
        BK --> WA(["WhatsApp cabang"])
        L --> IN["Halaman info"]
    end
    subgraph AKUN["Akun member"]
        MS["Masuk atau Daftar"] --> BR["Beranda akun"]
        BR --> PO["Poin"]
        BR --> VS["Voucher Saya"]
        BR --> PS["Pesanan"]
        BR --> PF["Profil"]
        BR --> AF["Kimaya Circle"]
        AF --> AF1["Ajukan"]
        AF --> AF2["Kode dan Link"]
        AF --> AF3["Saldo dan Riwayat"]
        AF --> AF4["Ajukan Pencairan"]
    end
    L --> MS
    CO -. "login untuk pakai poin" .-> MS
```

### 9.7 Use Case

Member mewarisi semua hak Pengunjung, dan Anggota Circle mewarisi semua hak Member.

```mermaid
flowchart LR
    PG(["Pengunjung"])
    MB(["Member"])
    AF(["Anggota Circle"])
    CS(["CS"])
    AD(["Admin"])
    subgraph S["Member App Kimaya Experience"]
        direction TB
        u1(["Lihat katalog voucher"])
        u2(["Beli voucher tanpa login"])
        u3(["Booking via WhatsApp"])
        u4(["Daftar dan masuk akun"])
        u5(["Lihat poin dan voucher saya"])
        u6(["Pakai poin di checkout"])
        u7(["Ajukan jadi anggota Circle"])
        u8(["Bagikan kode dan link"])
        u9(["Lihat saldo komisi"])
        u10(["Ajukan pencairan"])
        s1(["Tandai pesanan lunas"])
        s2(["Kirim kode voucher lewat WA"])
        s3(["Aktifkan Magic Card"])
        s4(["Setujui atau tolak anggota Circle"])
        s5(["Atur komisi, diskon, masa tahan"])
        s6(["Proses pencairan"])
        s7(["Koreksi saldo"])
        s8(["Kelola produk dan kupon"])
    end
    PG --- u1 & u2 & u3 & u4
    MB --- u5 & u6 & u7
    AF --- u8 & u9 & u10
    CS --- s1 & s2 & s3
    AD --- s1 & s3 & s4 & s5 & s6 & s7 & s8
```

### 9.8 ERD Kimaya Circle dan Poin

Tabel `affiliates`, `affiliate_ledger`, dan `affiliate_payouts` baru. Kolom lain pada tabel yang sudah ada hanya ditampilkan bila relevan, nama kolom masih usulan.

```mermaid
erDiagram
    customers ||--o| affiliates : "menjadi"
    customers ||--o{ point_ledger : "punya"
    affiliates ||--o{ affiliate_ledger : "mencatat"
    affiliates ||--o{ affiliate_payouts : "mengajukan"
    affiliates ||--o{ shop_orders : "kodenya dipakai di"
    shop_orders ||--o| sales : "lunas menjadi"
    shop_orders ||--o{ point_ledger : "poin dipakai"
    sales ||--o{ sale_items : "berisi"
    sale_items }o--|| voucher_templates : "menjual"
    sale_items ||--o| affiliate_ledger : "sumber komisi"
    commission_rules }o--o| voucher_templates : "berlaku untuk"

    affiliates {
        bigint id PK
        bigint customer_id FK
        string code UK
        string status
        string bank_name
        string account_no
        string account_holder
    }
    affiliate_ledger {
        bigint id PK
        bigint affiliate_id FK
        bigint sale_item_id FK
        string type
        bigint amount
        datetime created_at
    }
    affiliate_payouts {
        bigint id PK
        bigint affiliate_id FK
        bigint amount
        string status
        bigint processed_by FK
    }
    shop_orders {
        bigint id PK
        bigint affiliate_id FK
        bigint points_used
        string status
    }
    sale_items {
        bigint id PK
        bigint affiliate_id FK
        bigint affiliate_commission_amount
        string affiliate_commission_label
    }
    voucher_templates {
        bigint id PK
        boolean affiliate_enabled
    }
```

---

## 10. Perubahan terhadap PRD POS v1.1

1. **Scope:** "member app / login customer" dipindahkan dari daftar "Tidak masuk" ke Masuk.
2. **M15, pembayaran:** Moota dihapus. Pesanan dicocokkan manual lewat nominal unik dan ditandai lunas oleh CS atau Admin dengan referensi mutasi.
3. **Hak akses:** CS dan Admin menandai lunas pesanan, CS hanya untuk cabangnya (sesuai kode sekarang).
4. **Settlement online:** ditambah baris info Poin. Total aktual tetap diketik manual tanpa petunjuk dari mutasi Moota.
5. **M14, poin:** penukaran juga bisa di checkout online.
6. **Kolom kode:** satu kolom untuk kupon atau kode Circle.
7. **Booking online:** tetap tidak ada sebagai sistem, tetapi ada jalur WhatsApp di member app.
8. **M10, komisi:** penerima baru `affiliate`.

---

## 11. Roadmap

| Fase | Isi | Hasil |
|---|---|---|
| 0 | PRD ini disetujui, pertanyaan terbuka dijawab | PRD final |
| 1 | Desain layar member app dan Kimaya Circle di FigCraft | Prototipe teruji |
| 2 | Pencabutan Moota, konfirmasi lunas manual CS dan Admin, perbaikan checkout | Penjualan online jalan tanpa Moota |
| 3 | Akun member: aturan gabung HP, pesanan dan voucher saya | Akun tersambung ke customer POS |
| 4 | Poin di checkout online, baris Poin di settlement online | Potongan poin online |
| 5 | Booking via WhatsApp | Booking lewat WA cabang |
| 6 | Kimaya Circle: pendaftaran, kode dan link, komisi, saldo | Komisi tercatat |
| 7 | Pencairan dan laporan Circle | Anggota Circle bisa mencairkan |
| 8 | UAT dan pilot terbatas | Siap diluncurkan |

---

## 12. Keputusan & Pertanyaan Terbuka

**Sudah diputuskan (22 Des):**
- Landing berisi katalog voucher. Beli dan checkout tanpa login. Pembeli tanpa login tidak masuk data customer.
- Customer boleh membuat akun, datanya masuk ke data customer POS, dan HP yang sudah ada digabung.
- Tanpa tier member.
- Booking online hanya lewat WhatsApp berupa form permintaan jadwal: layanan, cabang, tanggal, jam pilihan, lalu dialihkan ke WA tiap cabang. Bukan booking pasti, tanpa cek slot.
- Poin ditukar sebagai potongan di checkout online dan kasir, 250 poin = Rp5.000, boleh bersama diskon Circle, tanpa batas persentase.
- Tanpa Moota dan payment gateway. Transfer manual dengan nominal unik, dikonfirmasi CS atau Admin.
- Kimaya Circle: semua member boleh mengajukan dan disetujui Admin, atau ditambahkan Admin. Kode dan link referral. Satu kode per pesanan, satu kolom dengan kupon.
- Komisi: global dan per voucher, persen atau nominal, hanya voucher yang ditandai, hanya untuk anggota Circle (CS tidak), batal bila pesanan di-void, saldo minus dikoreksi Admin.
- Syarat cair: lewat N hari (bawaan 3) dan mencapai minimal nominal.
- Pencairan diajukan anggota Circle dan disetujui Admin, transfer manual.
- Tidak ada refund setelah lunas, kecuali kesalahan sistem atau transfer ganda.
- Pajak komisi tidak dibuat di sistem.

**Terjawab (23 Des):**
| No | Hal | Keputusan |
|---|---|---|
| Q1 | Minimal pencairan, komisi, diskon bawaan | Diatur Admin di Pengaturan Circle. Bawaan minimal cair Rp100.000 dan masa tahan 3 hari |
| Q2 | Verifikasi HP saat gabung akun | Tetap seperti sekarang: HP dan tanggal lahir harus cocok, tanpa OTP |
| Q3 | Pesanan lama tanpa login | Otomatis muncul di akun dengan HP yang sama |
| Q4 | Tanggal dan jam booking | Mulai hari ini, jam diisi pelanggan, dipastikan CS |
| Q5 | Nomor WA cabang | Memakai kolom `phone` cabang |
| Q6 | Waktu penjualan faktur online | Waktu transfer di mutasi bank, diisi staf |
| Q7 | Batas bayar dan transfer terlambat | Seperti sekarang: bawaan 2 jam, pesanan terlambat masih bisa dilunasi bila kuota ada |
| Q8 | Rekening penampung | Satu rekening pusat |
| Q10 | HP anggota Circle sama dengan pembeli | Hanya peringatan ke staf |
| Q11 | Kategori dan harga voucher | Keduanya di template voucher |
| Q12 | WhatsApp CS | Pembeli memilih cabang yang dihubungi |
| Q13 | Penukaran poin | Bebas kelipatan 250 poin |
| Q14 | Pengajuan Circle ditolak | Boleh mengajukan lagi |
| Q15 | Anggota ditangguhkan | Tidak bisa mencairkan saldo sampai aktif lagi |
| Q16 | Lama kode referral diingat | 40 hari |

---

## 13. Lampiran Wireframe

Low-fi, di `docs/member-app/wireframe/` (sumber `design/member/wireframe/kimaya-member-wireframe.figcraft`). Tiap file berisi mobile 390, desktop 1440, dan kartu catatan yang menandai data dari database, kode yang sudah ada, dan usulan.

| No | File | Isi |
|---|---|---|
| 01-02 | landing-mobile, landing-desktop | Landing dan katalog per cabang |
| 03 | detail-voucher | 1 template voucher, kartu dari data template |
| 04-06 | keranjang, checkout, bayar-dan-status | Alur beli tanpa login |
| 07-10 | akun-masuk-daftar, akun-beranda, akun-voucher-poin, akun-pesanan-profil | Akun member (mengikuti kode yang sudah ada) |
| 11 | circle-gabung | Ajukan dan status keanggotaan Circle |
| 12 | circle-dashboard | Kode dan link, saldo, voucher yang bisa dijual, riwayat komisi |
| 13 | circle-pencairan | Ajukan pencairan, status, riwayat, saldo minus |
| 14 | circle-alur-beli | Link referral, harga Diskon Circle di katalog, detail, dan checkout |
| 15 | circle-admin | Persetujuan anggota, pencairan, pengaturan, peringatan beli sendiri |

### 13.1 Hi-Fi

Hi-Fi bisa dibuka langsung di `docs/member-app/hifi/index.html` (papan semua layar, mobile 390 dan desktop 1440). Satu halaman per layar, `kimaya.css` memuat token dan komponen, `build.mjs` membangun ulang semua halaman (`node build.mjs`). Identitas visual meneruskan desain member yang sudah ada (`design/member`, tema `.tema-kimaya`): hijau #5E6840, coklat #362117, krem, kartu putih bersudut 24, font Plus Jakarta Sans. Semua data pada Hi-Fi adalah contoh.

Layar staf Circle (tema biru POS, desktop) ada di folder yang sama: `admin-circle.html` (anggota dan persetujuan), `admin-pencairan.html`, `admin-circle-pengaturan.html`, `admin-pesanan.html` (peringatan beli sendiri). Gaya di `admin.css`.
