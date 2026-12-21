<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AkunTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private int $branch;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['role' => 'admin']);
        $this->branch = DB::table('branches')->insertGetId(['code' => 'SBY', 'name' => 'Kimaya Experience Surabaya', 'created_at' => now(), 'updated_at' => now()]);
    }

    private function baru(array $o = []): array
    {
        return array_merge(['name' => 'Rani Oktavia', 'email' => 'Rani@Kimaya.id', 'role' => 'cs', 'branch_id' => $this->branch, 'password' => 'Kimaya-7Q4M2X', 'is_active' => true], $o);
    }

    public function test_admin_membuat_cs_dengan_sandi_ter_hash_dan_bisa_login(): void
    {
        $this->actingAs($this->admin)->post('/pengaturan/akun', $this->baru())->assertSessionHasNoErrors();
        $u = DB::selectOne("SELECT * FROM users WHERE email = 'rani@kimaya.id'"); // email disimpan huruf kecil
        $this->assertNotSame('Kimaya-7Q4M2X', $u->password);
        $this->assertTrue(Hash::check('Kimaya-7Q4M2X', $u->password));
        $this->assertSame($this->branch, (int) $u->branch_id);

        auth()->logout();
        $this->post('/masuk', ['email' => 'rani@kimaya.id', 'password' => 'Kimaya-7Q4M2X'])->assertRedirect('/');
        $this->assertNotNull(DB::table('users')->where('email', 'rani@kimaya.id')->value('last_login_at'));
    }

    // CS wajib cabang; Admin selalu semua cabang; Owner boleh terikat cabang (Owner cabang) atau kosong (Owner pusat)
    public function test_cs_wajib_cabang_admin_dikosongkan_owner_boleh_keduanya(): void
    {
        $this->actingAs($this->admin)->post('/pengaturan/akun', $this->baru(['branch_id' => null]))->assertSessionHasErrors('branch_id');
        $this->post('/pengaturan/akun', $this->baru(['role' => 'admin']))->assertSessionHasNoErrors();
        $this->assertNull(DB::table('users')->where('email', 'rani@kimaya.id')->value('branch_id'));
        $this->post('/pengaturan/akun', $this->baru(['role' => 'owner', 'email' => 'o1@kimaya.id']))->assertSessionHasNoErrors();
        $this->assertSame($this->branch, (int) DB::table('users')->where('email', 'o1@kimaya.id')->value('branch_id'));
        $this->post('/pengaturan/akun', $this->baru(['role' => 'owner', 'email' => 'o2@kimaya.id', 'branch_id' => null]))->assertSessionHasNoErrors();
        $this->assertNull(DB::table('users')->where('email', 'o2@kimaya.id')->value('branch_id'));
    }

    public function test_email_unik_dan_sandi_minimal_8(): void
    {
        $this->actingAs($this->admin)->post('/pengaturan/akun', $this->baru());
        $this->post('/pengaturan/akun', $this->baru(['name' => 'Lain']))->assertSessionHasErrors('email');
        $this->post('/pengaturan/akun', $this->baru(['email' => 'b@kimaya.id', 'password' => 'pendek']))->assertSessionHasErrors('password');
    }

    public function test_owner_dan_cs_tidak_boleh_menyentuh_akun_staf(): void
    {
        foreach (['owner', 'cs'] as $role) {
            $this->actingAs(User::factory()->create(['role' => $role]));
            $this->get('/pengaturan/akun')->assertForbidden();
            $this->post('/pengaturan/akun', $this->baru())->assertForbidden();
            $this->post("/pengaturan/akun/{$this->admin->id}/reset", ['password' => 'Baru-12345'])->assertForbidden();
        }
        $this->assertSame(1, DB::table('users')->where('role', 'admin')->count());
        $this->assertFalse(Hash::check('Baru-12345', DB::table('users')->where('id', $this->admin->id)->value('password')));
    }

    public function test_menonaktifkan_akun_dan_tidak_bisa_kunci_diri_sendiri(): void
    {
        $cs = User::factory()->create(['role' => 'cs', 'branch_id' => $this->branch]);
        $this->actingAs($this->admin)->put("/pengaturan/akun/{$cs->id}", $this->baru(['email' => $cs->email, 'is_active' => false]))->assertSessionHasNoErrors();
        $this->assertSame(0, (int) DB::table('users')->where('id', $cs->id)->value('is_active'));

        $self = ['name' => 'Admin', 'email' => $this->admin->email, 'role' => 'admin', 'branch_id' => null];
        $this->put("/pengaturan/akun/{$this->admin->id}", $self + ['is_active' => false])->assertSessionHasErrors('role');
        $this->put("/pengaturan/akun/{$this->admin->id}", array_merge($self, ['role' => 'owner', 'is_active' => true]))->assertSessionHasErrors('role');
        $this->assertSame('admin', DB::table('users')->where('id', $this->admin->id)->value('role'));
    }

    public function test_reset_sandi_mengganti_sandi_dan_mengeluarkan_sesi_lama(): void
    {
        $cs = User::factory()->create(['role' => 'cs', 'branch_id' => $this->branch]);
        DB::table('sessions')->insert(['id' => 'abc', 'user_id' => $cs->id, 'payload' => '', 'last_activity' => time()]);

        $this->actingAs($this->admin)->post("/pengaturan/akun/{$cs->id}/reset", ['password' => 'Baru-12345'])->assertSessionHasNoErrors();
        $this->assertTrue(Hash::check('Baru-12345', DB::table('users')->where('id', $cs->id)->value('password')));
        $this->assertSame(0, DB::table('sessions')->where('user_id', $cs->id)->count());
        $this->post('/pengaturan/akun/99999/reset', ['password' => 'Baru-12345'])->assertNotFound();
    }

    public function test_filter_role_dan_cari_nama_atau_email(): void
    {
        User::factory()->create(['role' => 'cs', 'branch_id' => $this->branch, 'name' => 'Fajar Ramadhan', 'email' => 'fajar@kimaya.id']);
        User::factory()->create(['role' => 'owner', 'name' => 'Budi', 'email' => 'budi@kimaya.id']);

        $this->actingAs($this->admin)->get('/pengaturan/akun')->assertInertia(fn ($p) => $p->where('counts', ['semua' => 3, 'cs' => 1, 'admin' => 1, 'owner' => 1]));
        $this->get('/pengaturan/akun?role=owner')->assertInertia(fn ($p) => $p->where('users.total', 1)->where('users.rows.0.name', 'Budi'));
        $this->get('/pengaturan/akun?q=fajar')->assertInertia(fn ($p) => $p->where('users.total', 1)->where('users.rows.0.branch_name', 'Kimaya Experience Surabaya'));
        $this->get('/pengaturan/akun?q=kimaya.id')->assertInertia(fn ($p) => $p->where('users.total', 2));
    }

    public function test_filter_cabang_hanya_menampilkan_cs_cabang_itu(): void
    {
        $lain = DB::table('branches')->insertGetId(['code' => 'JKT', 'name' => 'Kimaya Experience Jakarta', 'created_at' => now(), 'updated_at' => now()]);
        User::factory()->create(['role' => 'cs', 'branch_id' => $this->branch, 'name' => 'CS Surabaya', 'email' => 'sby@kimaya.id']);
        User::factory()->create(['role' => 'cs', 'branch_id' => $lain, 'name' => 'CS Jakarta', 'email' => 'jkt@kimaya.id']);

        $this->actingAs($this->admin)->get('/pengaturan/akun?cabang='.$lain)
            ->assertInertia(fn ($p) => $p->where('users.total', 1)->where('users.rows.0.name', 'CS Jakarta')->where('filter.cabang', $lain));
        $this->get('/pengaturan/akun')->assertInertia(fn ($p) => $p->where('users.total', 3)->where('filter.cabang', null));
        $this->get('/pengaturan/akun?cabang='.$this->branch.'&q=jakarta')->assertInertia(fn ($p) => $p->where('users.total', 0));
    }
}
