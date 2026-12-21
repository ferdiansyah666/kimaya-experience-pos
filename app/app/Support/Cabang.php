<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

// Cabang yang boleh dilihat user + cabang terpilih (?cabang=). CS selalu hanya cabangnya sendiri, ditentukan server.
// Admin/Owner: pilihan terakhir disimpan di sesi, jadi berpindah halaman tetap di cabang yang sama (?cabang=0 = semua cabang).
class Cabang
{
    private static function ingat(Request $request): int
    {
        if ($request->has('cabang')) {
            session(['cabang' => (int) $request->query('cabang')]);
        }

        return (int) session('cabang', 0);
    }

    // Terkunci ke satu cabang: CS (wajib punya cabang) dan Owner cabang. Admin dan Owner pusat (branch_id kosong) melihat semua cabang.
    public static function terkunci($u): bool
    {
        return in_array($u->role, ['cs', 'owner'], true) && $u->branch_id !== null;
    }

    // $online true hanya untuk Analitik/Settlement: cabang Online bukan tempat operasional (kasir, agenda, komisi, pengaturan).
    public static function pilih(Request $request, bool $online = false): array
    {
        $u = $request->user();
        $kunci = self::terkunci($u);
        $branches = $kunci
            ? DB::select('SELECT id, name FROM branches WHERE id = ?', [$u->branch_id])
            : DB::select('SELECT id, name FROM branches'.($online ? '' : " WHERE kind = 'outlet'").' ORDER BY name');
        $dipilih = collect($branches)->firstWhere('id', $kunci ? 0 : self::ingat($request))->id ?? ($branches[0]->id ?? 0);

        return [$branches, (int) $dipilih];
    }

    // Aksi tulis pada data milik satu cabang: akun terkunci hanya boleh di cabangnya sendiri (Admin bebas)
    public static function izinkan(Request $request, int $branchId): void
    {
        $u = $request->user();
        abort_if(self::terkunci($u) && (int) $u->branch_id !== $branchId, 403, 'Hanya untuk cabang Anda sendiri.');
    }

    // Layanan harus ada dan (untuk CS) milik cabangnya
    public static function izinkanLayanan(Request $request, int $serviceId): void
    {
        $b = DB::table('services')->where('id', $serviceId)->value('branch_id');
        abort_unless($b, 404);
        self::izinkan($request, (int) $b);
    }

    // Cabang untuk laporan/beranda: CS terkunci ke cabangnya; Admin/Owner boleh ?cabang=id, kosong = semua cabang (null)
    public static function filter(Request $request): ?int
    {
        $u = $request->user();
        if (self::terkunci($u)) {
            return (int) $u->branch_id;
        }
        $id = self::ingat($request);

        return $id && DB::table('branches')->where('id', $id)->exists() ? $id : null;
    }

    // Cabang daftar customer yang belum punya (dibuat Admin / app member) = cabang transaksi atau agenda pertamanya
    public static function daftar(?int $customer, int $cabang): void
    {
        if ($customer) {
            DB::update('UPDATE customers SET branch_id = ? WHERE id = ? AND branch_id IS NULL', [$cabang, $customer]);
        }
    }
}
