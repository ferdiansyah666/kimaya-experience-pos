<?php

namespace App\Http\Middleware;

use App\Http\Controllers\EtalaseController;
use App\Support\Etalase;
use App\Support\Phone;
use App\Support\Toko;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $etalase = $request->is('home', 'home/*') || Etalase::host() === $request->getHost();

        return [
            ...parent::share($request),
            // awalan alamat etalase: '' di domain order, '/home' selain itu (lihat Support\Etalase)
            'etalaseBase' => Etalase::base($request),
            // kode Circle yang terpasang dari link ?ref= (lihat CircleRef): {code, status: aktif|nonaktif|sendiri}; null = tidak ada
            'circle' => fn () => $request->attributes->get('circle'),
            // nama member yang sedang masuk di etalase (untuk header); null = belum masuk
            'memberNama' => $request->session()->get('member_nama'),
            // nomor WA CS per cabang untuk tombol Hubungi CS di etalase; hanya dihitung untuk request etalase
            'cs' => fn () => $etalase ? Toko::cs() : null,
            // nomor WA admin: urusan akun dan login tidak lewat CS cabang
            'waAdmin' => fn () => $etalase ? Phone::normalize(Toko::atur()['wa_admin']) : null,
            // token pesanan browser ini yang masih menunggu dibayar, untuk tombol "Lanjutkan pembayaran"; null bila sudah dibayar, batal, atau lewat batas
            'belumBayar' => fn () => $etalase && ($t = $request->cookie(EtalaseController::BELUM_BAYAR))
                ? DB::table('shop_orders')->where('token', $t)->where('status', 'unpaid')->where('expires_at', '>', now())->value('token') : null,
            // teks notifikasi berhasil dari ->with('pesan', ...); null = teks bawaan (lihat Components/Toaster)
            'pesan' => fn () => $request->session()->get('pesan'),
            'auth' => ['user' => $request->user() ? [
                'name' => $request->user()->name,
                'role' => $request->user()->role,
                // nama cabang CS untuk sidebar
                'branch' => $request->user()->branch_id
                    ? DB::selectOne('SELECT name FROM branches WHERE id = ?', [$request->user()->branch_id])?->name
                    : null,
            ] : null],
            // menu yang boleh dilihat role ini, sumbernya sama dengan middleware `akses`
            'menu' => fn () => $request->user()
                ? collect(config('permissions.menus'))
                    ->reject(fn ($m, $key) => $key === 'toko' && ! config('app.toko_aktif'))
                    ->filter(fn ($m) => in_array($request->user()->role, $m['roles'], true))
                    ->map(fn ($m, $key) => ['key' => $key, 'label' => $m['label'], 'path' => $m['path']])
                    ->values()
                : [],
            // sub-menu Pengaturan untuk role ini + izin ubah (Owner hanya lihat)
            'pengaturanMenu' => fn () => $request->user()
                ? collect(config('permissions.pengaturan'))
                    ->filter(fn ($s) => in_array($request->user()->role, $s['roles'], true))
                    ->map(fn ($s, $key) => ['key' => $key, 'label' => $s['label'], 'icon' => $s['icon'], 'path' => "/pengaturan/$key"])
                    ->values()
                : [],
            'can' => collect(['pengaturanUbah' => 'pengaturan_ubah', 'layananUbah' => 'layanan_ubah', 'produkUbah' => 'produk_ubah', 'stafUbah' => 'staf_ubah', 'restock' => 'restock', 'opname' => 'opname', 'customerUbah' => 'customer_ubah', 'customerHapus' => 'customer_hapus', 'customerEkspor' => 'customer_ekspor', 'agendaUbah' => 'agenda_ubah', 'saleAjukan' => 'sale_ajukan', 'saleUbah' => 'sale_ubah', 'salePutuskan' => 'sale_putuskan', 'voucherLihat' => 'voucher_lihat', 'voucherKelola' => 'voucher_kelola', 'voucherCompliment' => 'voucher_compliment', 'komisiKelola' => 'komisi_kelola', 'komisiRinci' => 'komisi_rinci', 'settlementSimpan' => 'settlement_simpan', 'tokoAdmin' => 'toko_admin', 'komisiKoreksi' => 'komisi_koreksi'])
                ->map(fn ($kunci) => in_array($request->user()?->role, config("permissions.abilities.$kunci"), true)),
        ];
    }
}
