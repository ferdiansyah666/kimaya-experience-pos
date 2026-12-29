<?php

use App\Http\Controllers\AgendaController;
use App\Http\Controllers\AnalitikController;
use App\Http\Controllers\BerandaController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\Pengaturan\AkunController;
use App\Http\Controllers\Pengaturan\AlasanController;
use App\Http\Controllers\Pengaturan\CabangController;
use App\Http\Controllers\Pengaturan\DiskonController;
use App\Http\Controllers\Pengaturan\LayananController;
use App\Http\Controllers\Pengaturan\MembershipController;
use App\Http\Controllers\Pengaturan\MetodeController;
use App\Http\Controllers\Pengaturan\PaketController;
use App\Http\Controllers\Pengaturan\PersetujuanController;
use App\Http\Controllers\Pengaturan\ResepController;
use App\Http\Controllers\Pengaturan\TerapisController;
use App\Http\Controllers\Pengaturan\WaController;
use App\Http\Controllers\CircleAdminController;
use App\Http\Controllers\CustomerController;
use App\Http\Controllers\EtalaseController;
use App\Http\Controllers\FakturController;
use App\Http\Controllers\KasirController;
use App\Http\Controllers\KomisiController;
use App\Http\Controllers\MemberCircleController;
use App\Http\Controllers\MemberController;
use App\Http\Controllers\MootaController;
use App\Http\Controllers\NotifController;
use App\Http\Controllers\ProdukController;
use App\Http\Controllers\SettlementController;
use App\Http\Controllers\TokoController;
use App\Http\Controllers\VoucherController;
use App\Http\Controllers\VoucherImporController;
use App\Http\Middleware\CircleRef;
use App\Http\Middleware\TokoAktif;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

Route::post('/moota/webhook', [MootaController::class, 'webhook'])->middleware(['throttle:120,1', TokoAktif::class]);

// Etalase publik (order.kimayaexperience.com): pembeli tanpa login. Pesan dibatasi laju supaya tidak bisa membanjiri stok.
// Didaftarkan dua kali: di akar domain ETALASE_HOST (bila diisi) dan di /home (lokal; di produksi middleware EtalaseHost mengalihkannya ke domain order).
// Grup domain harus paling atas supaya '/' dan 'produk/{id}' di domain order tidak tertimpa rute staf.
$etalase = function () {
    // Jual-beli (katalog sampai pesanan): mati bila TOKO_AKTIF=false. Area member di bawah tetap jalan.
    Route::middleware(TokoAktif::class)->group(function () {
        Route::get('/', [EtalaseController::class, 'katalog']);
        Route::get('katalog', [EtalaseController::class, 'katalogSemua']);
        Route::get('produk/{id}', [EtalaseController::class, 'produk'])->where('id', 't?[0-9]+');
        Route::get('checkout', [EtalaseController::class, 'checkout']);
        Route::get('{halaman}', [EtalaseController::class, 'halaman'])->whereIn('halaman', ['tentang-kami', 'syarat-ketentuan', 'kebijakan-privasi', 'kontak']);
        Route::post('keranjang', [EtalaseController::class, 'keranjang'])->middleware('throttle:30,1');
        Route::post('pesan', [EtalaseController::class, 'pesan'])->middleware('throttle:10,1');
        Route::get('pesanan/{token}', [EtalaseController::class, 'pesanan'])->where('token', '[A-Za-z0-9]{40}');
        Route::get('pesanan/{token}/faktur', [EtalaseController::class, 'faktur'])->where('token', '[A-Za-z0-9]{40}')->middleware('throttle:20,1');
        Route::post('pesanan/{token}/bukti', [EtalaseController::class, 'bukti'])->where('token', '[A-Za-z0-9]{40}')->middleware('throttle:10,1');
        Route::post('pesanan/{token}/batal', [EtalaseController::class, 'batal'])->where('token', '[A-Za-z0-9]{40}')->middleware('throttle:10,1');
        Route::post('circle/lepas', [EtalaseController::class, 'lepasKode'])->middleware('throttle:20,1');
    });

    Route::get('booking', [EtalaseController::class, 'booking']);
    // Klaim voucher Promo tautan: tanpa login, tidak ikut mati bersama Toko Online
    Route::get('klaim/{slug}', [EtalaseController::class, 'klaim'])->where('slug', '[a-z0-9-]+');
    Route::post('klaim/{slug}', [EtalaseController::class, 'klaimSimpan'])->where('slug', '[a-z0-9-]+')->middleware('throttle:20,1');

    // Akun member (sesi terpisah dari login staf): masuk email/HP + sandi atau Google, lalu Beranda member
    Route::prefix('member')->group(function () {
        Route::get('masuk', [MemberController::class, 'masuk']);
        Route::post('masuk', [MemberController::class, 'login'])->middleware('throttle:10,1');
        Route::get('daftar', [MemberController::class, 'daftarForm']);
        Route::post('daftar', [MemberController::class, 'daftar'])->middleware('throttle:10,1');
        Route::get('google', [MemberController::class, 'google']);
        Route::get('google/callback', [MemberController::class, 'googleCallback']);
        Route::get('lengkapi', [MemberController::class, 'lengkapiForm']);
        Route::post('lengkapi', [MemberController::class, 'lengkapi'])->middleware('throttle:10,1');
        Route::post('keluar', [MemberController::class, 'keluar']);
        Route::get('/', [MemberController::class, 'beranda'])->middleware('member');
        Route::middleware('member')->group(function () {
            Route::get('katalog', [EtalaseController::class, 'katalogMember'])->middleware(TokoAktif::class);
            Route::post('pembuka', [MemberController::class, 'pembuka']);
            Route::get('poin', [MemberController::class, 'poin']);
            Route::get('voucher', [MemberController::class, 'voucher']);
            Route::get('pesanan', [MemberController::class, 'pesanan']);
            Route::get('profil', [MemberController::class, 'profil']);
            // Kimaya Circle: ajukan, dashboard anggota, dan pencairan komisi
            Route::get('circle', [MemberCircleController::class, 'index']);
            Route::post('circle/ajukan', [MemberCircleController::class, 'ajukan'])->middleware('throttle:10,1');
            Route::get('circle/pencairan', [MemberCircleController::class, 'pencairan']);
            Route::post('circle/pencairan', [MemberCircleController::class, 'ajukanPencairan'])->middleware('throttle:10,1');
        });
    });
};
// CircleRef membaca ?ref=KODE dan cookie kode Circle untuk semua halaman etalase
if ($host = App\Support\Etalase::host()) {
    Route::domain($host)->middleware(CircleRef::class)->group($etalase);
}
Route::prefix('home')->middleware(CircleRef::class)->group($etalase);
// alamat lama /etalase/... tetap jalan
Route::get('etalase/{sisa?}', fn () => redirect('/home'.substr(request()->getRequestUri(), strlen('/etalase')), 301))->where('sisa', '.*');

Route::middleware('guest')->group(function () {
    Route::get('/masuk', [AuthController::class, 'form'])->name('login');
    Route::post('/masuk', [AuthController::class, 'login'])->middleware('throttle:10,1');
});

Route::middleware('auth')->group(function () {
    Route::post('/keluar', [AuthController::class, 'logout']);

    // ---- Pengaturan: baca = Admin + Owner (menu), ubah = Admin saja (ability pengaturan_ubah)
    Route::middleware('akses:pengaturan')->prefix('pengaturan')->group(function () {
        Route::redirect('/', '/pengaturan/cabang');
        Route::get('cabang', [CabangController::class, 'index']);
        Route::get('metode', [MetodeController::class, 'index']);
        Route::get('diskon', [DiskonController::class, 'index']);
        Route::get('alasan', [AlasanController::class, 'index']);
        Route::get('membership', [MembershipController::class, 'index']);
        Route::get('wa', [WaController::class, 'index']);
        Route::middleware('akses:pengaturan_ubah')->group(function () {
            Route::post('cabang', [CabangController::class, 'store']);
            Route::put('cabang/{id}', [CabangController::class, 'update'])->whereNumber('id');
            Route::delete('cabang/{id}', [CabangController::class, 'destroy'])->whereNumber('id');
            Route::post('metode', [MetodeController::class, 'store']);
            Route::put('metode/{id}', [MetodeController::class, 'update'])->whereNumber('id');
            Route::post('diskon', [DiskonController::class, 'store']);
            Route::put('diskon/{id}', [DiskonController::class, 'update'])->whereNumber('id');
            Route::post('alasan', [AlasanController::class, 'store']);
            Route::put('alasan/{id}', [AlasanController::class, 'update'])->whereNumber('id');
            Route::put('membership', [MembershipController::class, 'update']);
            Route::put('wa', [WaController::class, 'update']);
        });

        // Akun staf: Admin saja (Owner tidak melihat sama sekali)
        Route::middleware('akses:pengaturan.akun')->prefix('akun')->group(function () {
            Route::get('/', [AkunController::class, 'index']);
            Route::post('/', [AkunController::class, 'store']);
            Route::put('{id}', [AkunController::class, 'update'])->whereNumber('id');
            Route::post('{id}/reset', [AkunController::class, 'reset'])->whereNumber('id');
        });

    });

    // ---- Layanan, Terapis, Void: dulu sub-menu Pengaturan, kini menu utama. Baca = Admin + Owner, ubah = Admin (pengaturan_ubah)
    Route::get('layanan', [LayananController::class, 'index'])->middleware('akses:layanan');
    Route::get('layanan/paket', [PaketController::class, 'index'])->middleware('akses:layanan');
    Route::get('terapis', [TerapisController::class, 'index'])->middleware('akses:terapis');
    Route::get('void', [PersetujuanController::class, 'index'])->middleware('akses:void');
    Route::middleware('akses:sale_putuskan')->group(function () {
        Route::post('void/{id}/putuskan', [PersetujuanController::class, 'putuskan'])->whereNumber('id');
        Route::post('void/{id}/refund', [PersetujuanController::class, 'refund'])->whereNumber('id');
    });
    Route::middleware('akses:layanan_ubah')->group(function () {
        Route::post('layanan', [LayananController::class, 'store']);
        Route::put('layanan/{id}', [LayananController::class, 'update'])->whereNumber('id');
        Route::post('layanan/{id}/varian', [LayananController::class, 'storeVarian'])->whereNumber('id');
        Route::put('varian/{id}', [LayananController::class, 'updateVarian'])->whereNumber('id');
        Route::delete('varian/{id}', [LayananController::class, 'destroyVarian'])->whereNumber('id');
        Route::post('layanan/{id}/bahan', [ResepController::class, 'storeBahan'])->whereNumber('id');
        Route::put('bahan/{id}', [ResepController::class, 'updateBahan'])->whereNumber('id');
        Route::delete('bahan/{id}', [ResepController::class, 'destroyBahan'])->whereNumber('id');
    });
    Route::middleware('akses:layanan_ubah')->group(function () {
        Route::post('layanan/salin', [LayananController::class, 'salin']);
        Route::post('layanan/{id}/kirim', [LayananController::class, 'kirim'])->whereNumber('id');
        Route::post('paket', [PaketController::class, 'store']);
        Route::put('paket/{id}', [PaketController::class, 'update'])->whereNumber('id');
        Route::delete('paket/{id}', [PaketController::class, 'destroy'])->whereNumber('id');
    });
    Route::middleware('akses:staf_ubah')->group(function () {
        Route::post('terapis', [TerapisController::class, 'store']);
        Route::put('terapis/{id}', [TerapisController::class, 'update'])->whereNumber('id');
        Route::put('terapis/{id}/jadwal-tanggal', [TerapisController::class, 'jadwalTanggal'])->whereNumber('id');
        Route::delete('terapis/{id}/jadwal-tanggal', [TerapisController::class, 'hapusJadwalTanggal'])->whereNumber('id');
    });

    // ---- Customer: lihat = CS + Admin + Owner; tambah/ubah = CS + Admin; hapus, gabung, poin manual = Admin
    // Struk faktur dibuka dari Customer dan dari laporan Analitik (Owner hanya punya Analitik), jadi izinnya terpisah dari menu Customer
    Route::get('customer/faktur/{id}', [FakturController::class, 'show'])->whereNumber('id')->middleware('akses:faktur_lihat');
    Route::middleware('akses:customer')->prefix('customer')->group(function () {
        Route::get('/', [CustomerController::class, 'index'])->name('customer');
        Route::get('cari', [CustomerController::class, 'cari']);
        Route::get('ulang-tahun-hari-ini', [CustomerController::class, 'ulangTahunHariIni']);
        Route::get('{id}', [CustomerController::class, 'show'])->whereNumber('id');
        Route::post('{id}/kol', [CustomerController::class, 'jadikanKol'])->whereNumber('id')->middleware('akses:toko_admin');
        Route::post('{id}/compliment', [CustomerController::class, 'compliment'])->whereNumber('id')->middleware('akses:voucher_compliment');
        Route::post('faktur/{id}/ajukan', [FakturController::class, 'ajukan'])->whereNumber('id')->middleware('akses:sale_ajukan');
        Route::put('faktur/{id}/komisi/{item}', [FakturController::class, 'koreksiKomisi'])->whereNumber(['id', 'item'])->middleware('akses:komisi_koreksi');
        Route::put('faktur/{id}/customer', [FakturController::class, 'ubahCustomer'])->whereNumber('id')->middleware('akses:sale_ubah');
        Route::put('faktur/{id}/info', [FakturController::class, 'ubahInfo'])->whereNumber('id')->middleware('akses:sale_ubah');
        Route::put('faktur/{id}/terapis/{item}', [FakturController::class, 'gantiTerapis'])->whereNumber(['id', 'item'])->middleware('akses:sale_ubah');
        Route::put('faktur/{id}/pembayaran/{payment}', [FakturController::class, 'ubahPembayaran'])->whereNumber(['id', 'payment'])->middleware('akses:sale_ubah');
        Route::middleware('akses:customer_ubah')->group(function () {
            Route::get('cek-hp', [CustomerController::class, 'cekHp']);
            Route::post('/', [CustomerController::class, 'store']);
            Route::post('cepat', [CustomerController::class, 'storeCepat']);
            Route::put('{id}', [CustomerController::class, 'update'])->whereNumber('id');
            Route::post('{id}/follow-wa', [CustomerController::class, 'followWa'])->whereNumber('id');
        });
        Route::get('ekspor-member', [CustomerController::class, 'eksporMember'])->middleware('akses:customer_ekspor');
        Route::middleware('akses:customer_hapus')->group(function () {
            Route::delete('{id}', [CustomerController::class, 'destroy'])->whereNumber('id');
            Route::post('{id}/gabung', [CustomerController::class, 'gabung'])->whereNumber('id');
            Route::post('{id}/poin', [CustomerController::class, 'poin'])->whereNumber('id');
        });
    });

    // ---- Agenda: lihat = CS + Admin + Owner; buat, ubah status, batal, WA, libur terapis = CS (cabangnya) + Admin
    Route::middleware('akses:agenda')->prefix('agenda')->group(function () {
        Route::get('/', [AgendaController::class, 'index'])->name('agenda');
        Route::middleware('akses:agenda_ubah')->group(function () {
            Route::get('cek', [AgendaController::class, 'cek']);
            Route::post('/', [AgendaController::class, 'store']);
            Route::post('libur', [AgendaController::class, 'libur']);
            Route::delete('libur', [AgendaController::class, 'hapusLibur']);
            Route::post('{id}/maju', [AgendaController::class, 'maju'])->whereNumber('id');
            Route::post('{id}/batal', [AgendaController::class, 'batal'])->whereNumber('id');
            Route::delete('{id}', [AgendaController::class, 'hapus'])->whereNumber('id');
            Route::post('{id}/layanan', [AgendaController::class, 'layanan'])->whereNumber('id');
            Route::post('{id}/layanan/{item}', [AgendaController::class, 'ubahLayanan'])->whereNumber(['id', 'item']);
            Route::post('{id}/jam/{item}', [AgendaController::class, 'ubahJam'])->whereNumber(['id', 'item']);
            Route::delete('{id}/layanan/{item}', [AgendaController::class, 'hapusLayanan'])->whereNumber(['id', 'item']);
            Route::delete('{id}/paket/{paket}', [AgendaController::class, 'hapusPaket'])->whereNumber(['id', 'paket']);
            Route::post('{id}/terapis/{item}', [AgendaController::class, 'gantiTerapis'])->whereNumber(['id', 'item']);
            Route::post('{id}/jadwal', [AgendaController::class, 'jadwal'])->whereNumber('id');
            Route::post('{id}/customer', [AgendaController::class, 'gantiCustomer'])->whereNumber('id');
            Route::post('{id}/wa', [AgendaController::class, 'wa'])->whereNumber('id');
        });
    });

    // ---- Kasir: hanya CS (cabangnya). Semua angka dihitung ulang server (Support\Penjualan).
    Route::middleware('akses:kasir')->prefix('kasir')->group(function () {
        Route::get('/', [KasirController::class, 'index'])->name('kasir');
        Route::post('hitung', [KasirController::class, 'hitung']);
        Route::post('bayar', [KasirController::class, 'bayar']);
        Route::post('bayar-nanti', [KasirController::class, 'bayarNanti']);
        Route::get('customer/{id}', [KasirController::class, 'customer'])->whereNumber('id');
        Route::post('cabang', [KasirController::class, 'pilihCabang']);
    });

    // ---- Voucher: Cek Voucher semua role; Template dan Kode = Admin (kelola) + Owner (lihat)
    Route::middleware('akses:voucher')->prefix('voucher')->group(function () {
        Route::get('/', [VoucherController::class, 'index'])->name('voucher');
        Route::get('cek', [VoucherController::class, 'cek']);
        Route::middleware('akses:voucher_lihat')->group(function () {
            Route::get('template', [VoucherController::class, 'template']);
            Route::get('kode', [VoucherController::class, 'kode']);
            Route::get('template/{id}/detail', [VoucherController::class, 'detailTemplate'])->whereNumber('id');
            Route::get('template/{id}/penerima', [VoucherController::class, 'penerima'])->whereNumber('id');
        });
        Route::middleware('akses:voucher_kelola')->group(function () {
            Route::get('impor', [VoucherImporController::class, 'halaman']);
            Route::post('impor', [VoucherImporController::class, 'impor']);
            Route::get('impor/format', [VoucherImporController::class, 'format']);
            Route::get('ekspor', [VoucherImporController::class, 'ekspor']);
            Route::get('template/baru', [VoucherController::class, 'form']);
            Route::get('template/{id}', [VoucherController::class, 'form'])->whereNumber('id');
            Route::post('template', [VoucherController::class, 'store']);
            Route::put('template/{id}', [VoucherController::class, 'update'])->whereNumber('id');
            Route::delete('template/{id}', [VoucherController::class, 'destroy'])->whereNumber('id');
            Route::post('terbitkan', [VoucherController::class, 'terbitkan']);
            Route::post('kode/{id}/batal', [VoucherController::class, 'batal'])->whereNumber('id');
            Route::put('kode/{id}/perpanjang', [VoucherController::class, 'perpanjang'])->whereNumber('id');
        });
    });

    // ---- Produk: lihat = CS + Admin + Owner; restock = CS (cabangnya) + Admin; kelola produk = Admin
    Route::middleware('akses:produk')->prefix('produk')->group(function () {
        Route::get('/', [ProdukController::class, 'index'])->name('produk');
        Route::middleware('akses:restock')->group(function () {
            Route::get('restock', [ProdukController::class, 'restockForm']);
            Route::post('restock', [ProdukController::class, 'restockStore']);
        });
        Route::get('pergerakan', [ProdukController::class, 'pergerakan']);
        Route::middleware('akses:opname')->group(function () {
            Route::get('opname', [ProdukController::class, 'opnameForm']);
            Route::post('opname', [ProdukController::class, 'opnameStore']);
        });
        Route::get('{id}', [ProdukController::class, 'show'])->whereNumber('id');
        Route::middleware('akses:produk_ubah')->group(function () {
            Route::post('/', [ProdukController::class, 'store']);
            Route::put('{id}', [ProdukController::class, 'update'])->whereNumber('id');
            Route::delete('{id}', [ProdukController::class, 'destroy'])->whereNumber('id');
        });
    });

    // ---- Toko Online: CS mengelola pesanan dan produk cabangnya sendiri, Admin semua cabang. Kupon, pengaturan toko, dan mutasi bank hanya Admin (toko_admin)
    Route::middleware(['akses:toko', TokoAktif::class])->prefix('toko')->group(function () {
        Route::redirect('/', '/toko/pesanan');
        Route::get('notif', [NotifController::class, 'cek'])->middleware('throttle:60,1');   // dicek berkala dari layout staf
        Route::get('pesanan', [TokoController::class, 'pesanan']);
        Route::get('pesanan/{id}', [TokoController::class, 'pesananShow'])->whereNumber('id');
        Route::get('pesanan/{id}/bukti', [TokoController::class, 'bukti'])->whereNumber('id');
        Route::post('pesanan/{id}/lunas', [TokoController::class, 'lunas'])->whereNumber('id');
        Route::post('pesanan/{id}/aktifkan', [TokoController::class, 'aktifkan'])->whereNumber('id');
        Route::post('pesanan/{id}/batal', [TokoController::class, 'batal'])->whereNumber('id');
        Route::post('mutasi/{id}/abaikan', [TokoController::class, 'abaikan'])->whereNumber('id')->middleware('akses:toko_admin');
        Route::get('produk', [TokoController::class, 'produk']);
        Route::get('produk/baru', [TokoController::class, 'produkForm']);
        Route::get('produk/{id}', [TokoController::class, 'produkForm'])->whereNumber('id');
        Route::post('produk', [TokoController::class, 'produkSimpan']);
        Route::post('produk/{id}', [TokoController::class, 'produkSimpan'])->whereNumber('id');   // POST (bukan PUT) karena ada unggah gambar
        Route::middleware('akses:toko_admin')->group(function () {
            Route::get('kupon', [TokoController::class, 'kupon']);
            Route::post('kupon', [TokoController::class, 'kuponSimpan']);
            Route::put('kupon/{id}', [TokoController::class, 'kuponSimpan'])->whereNumber('id');
            Route::get('pengaturan', [TokoController::class, 'pengaturan']);
            Route::post('pengaturan', [TokoController::class, 'pengaturanSimpan']);
            // Kimaya Circle: keanggotaan, pencairan komisi, pengaturan, dan pembatalan komisi per pesanan
            Route::get('circle', [CircleAdminController::class, 'index']);
            Route::post('circle/pengaturan', [CircleAdminController::class, 'pengaturan']);
            Route::post('circle/{id}/koreksi', [CircleAdminController::class, 'koreksi'])->whereNumber('id');
            Route::post('circle/{id}/{aksi}', [CircleAdminController::class, 'putuskan'])->whereNumber('id')->whereIn('aksi', ['setujui', 'tolak', 'tangguhkan', 'pulihkan']);
            Route::get('pencairan', [CircleAdminController::class, 'pencairan']);
            Route::post('pencairan/{id}/{aksi}', [CircleAdminController::class, 'putuskanPencairan'])->whereNumber('id')->whereIn('aksi', ['setujui', 'tolak', 'selesai']);
            Route::post('pesanan/{id}/batal-komisi', [CircleAdminController::class, 'batalKomisi'])->whereNumber('id');
        });
        Route::get('belum-selesai', [TokoController::class, 'belum']);
        Route::post('belum-selesai/{id}/dihubungi', [TokoController::class, 'dihubungi'])->whereNumber('id');
    });

    // ---- Analitik: katalog laporan dan settlement
    Route::middleware('akses:analitik')->prefix('analitik')->group(function () {
        Route::get('settlement', [SettlementController::class, 'index']);
        Route::get('settlement/ekspor', [SettlementController::class, 'eksporSemua']);
        Route::get('settlement/{id}', [SettlementController::class, 'show'])->whereNumber('id');
        Route::get('settlement/{id}/ekspor', [SettlementController::class, 'ekspor'])->whereNumber('id');
        Route::post('settlement', [SettlementController::class, 'simpan'])->middleware('akses:settlement_simpan');
        Route::get('/', [AnalitikController::class, 'index'])->name('analitik');
        Route::get('{key}', [AnalitikController::class, 'laporan'])->where('key', '[a-z]+');
        Route::get('{key}/ekspor', [AnalitikController::class, 'ekspor'])->where('key', '[a-z]+');
    });

    // ---- Komisi: laporan terapis dan CS (CS hanya total cabangnya), aturan dan ekspor hanya Admin
    Route::middleware('akses:komisi')->prefix('komisi')->group(function () {
        Route::get('/', [KomisiController::class, 'index'])->name('komisi');
        Route::middleware('akses:komisi_rinci')->group(function () {
            Route::get('ekspor', [KomisiController::class, 'ekspor']);
            Route::get('aturan', [KomisiController::class, 'aturan']);
            Route::get('terapis', [KomisiController::class, 'terapis']);
        });
        Route::middleware('akses:komisi_kelola')->group(function () {
            Route::post('aturan', [KomisiController::class, 'store']);
            Route::put('terapis', [KomisiController::class, 'simpanTerapis']);
            Route::put('aturan/{id}', [KomisiController::class, 'update'])->whereNumber('id');
        });
    });

    Route::get('/', [BerandaController::class, 'index'])->middleware('akses:beranda')->name('beranda');

    // ---- Menu utama yang belum dibangun: halaman 'Segera'
    foreach (config('permissions.menus') as $key => $menu) {
        if (! in_array($key, ['pengaturan', 'produk', 'layanan', 'terapis', 'void', 'customer', 'agenda', 'kasir', 'voucher', 'komisi', 'analitik', 'beranda', 'toko'], true)) {
            Route::get($menu['path'], fn () => Inertia::render('Segera', ['title' => $menu['label']]))
                ->middleware("akses:$key")->name($key);
        }
    }
});
