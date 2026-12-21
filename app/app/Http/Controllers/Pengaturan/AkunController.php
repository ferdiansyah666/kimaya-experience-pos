<?php

namespace App\Http\Controllers\Pengaturan;

use App\Http\Controllers\Controller;
use App\Support\Page;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

// Akun staf: hanya Admin. Akun tidak dihapus, hanya dinonaktifkan (jejak transaksi).
class AkunController extends Controller
{
    public function index(Request $request)
    {
        $role = in_array($request->query('role'), ['cs', 'admin', 'owner'], true) ? $request->query('role') : null;
        $q = trim((string) $request->query('q', ''));

        $where = ['1=1'];
        $bind = [];
        if ($role) { $where[] = 'u.role = ?'; $bind[] = $role; }
        if ($q !== '') { $where[] = '(u.name LIKE ? OR u.email LIKE ?)'; $bind[] = $bind[] = "%$q%"; }
        $cabang = (int) $request->query('cabang');   // 0 = semua cabang; Admin dan Owner tidak punya cabang jadi hanya CS yang tersaring
        if ($cabang > 0) { $where[] = 'u.branch_id = ?'; $bind[] = $cabang; }

        $counts = collect(DB::select('SELECT role, COUNT(*) AS n FROM users GROUP BY role'))->pluck('n', 'role');

        return Inertia::render('Pengaturan/Akun', [
            'users' => Page::of(
                'u.id, u.name, u.email, u.role, u.branch_id, b.name AS branch_name, u.last_login_at, u.is_active',
                'FROM users u LEFT JOIN branches b ON b.id = u.branch_id WHERE '.implode(' AND ', $where),
                $bind, 'u.id', (int) $request->query('page', 1),
            ),
            'counts' => ['semua' => $counts->sum(), 'cs' => $counts['cs'] ?? 0, 'admin' => $counts['admin'] ?? 0, 'owner' => $counts['owner'] ?? 0],
            'filter' => ['role' => $role, 'q' => $q, 'cabang' => $cabang ?: null],
            'branches' => DB::select('SELECT id, name FROM branches WHERE is_active = 1 AND kind = \'outlet\' ORDER BY name'),
        ]);
    }

    public function store(Request $request)
    {
        $d = $this->validated($request, null, ['password' => 'required|string|min:8|max:72']);
        DB::insert('INSERT INTO users (name, email, password, role, branch_id, is_active, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, NOW(), NOW())',
            [$d['name'], $d['email'], Hash::make($d['password']), $d['role'], $d['branch_id'], $d['is_active']]);

        return back();
    }

    public function update(Request $request, int $id)
    {
        // jangan kunci diri sendiri: akun yang sedang dipakai tidak boleh dinonaktifkan atau turun role
        $d = $this->validated($request, $id);
        if ($id === $request->user()->id && ($d['role'] !== $request->user()->role || ! $d['is_active'])) {
            return back()->withErrors(['role' => 'Akun yang sedang dipakai tidak boleh diubah role-nya atau dinonaktifkan.']);
        }
        DB::update('UPDATE users SET name=?, email=?, role=?, branch_id=?, is_active=?, updated_at=NOW() WHERE id=?',
            [$d['name'], $d['email'], $d['role'], $d['branch_id'], $d['is_active'], $id]);

        return back();
    }

    public function reset(Request $request, int $id)
    {
        $d = $request->validate(['password' => 'required|string|min:8|max:72']);
        abort_unless(DB::update('UPDATE users SET password = ?, updated_at = NOW() WHERE id = ?', [Hash::make($d['password']), $id]), 404);
        DB::delete('DELETE FROM sessions WHERE user_id = ?', [$id]); // sandi lama tidak boleh tetap login

        return back();
    }

    private function validated(Request $request, ?int $id, array $extra = []): array
    {
        $d = $request->validate([
            'name' => 'required|string|max:255',
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($id)],
            'role' => 'required|in:cs,admin,owner',
            'branch_id' => ['nullable', 'required_if:role,cs', 'exists:branches,id'],
            'is_active' => 'boolean',
        ] + $extra);
        $d['email'] = strtolower($d['email']);
        $d['branch_id'] = in_array($d['role'], ['cs', 'owner'], true) ? $d['branch_id'] : null; // CS wajib terikat cabang, Owner boleh (kosong = pusat, semua cabang)
        $d['is_active'] = (int) ($d['is_active'] ?? 0);

        return $d;
    }
}
