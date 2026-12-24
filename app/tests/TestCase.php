<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;

abstract class TestCase extends BaseTestCase
{
    // Cabang outlet untuk data Toko Online (produk dan pesanan wajib punya cabang). Aman dipanggil berulang.
    protected function outlet(string $kode = 'KE1'): int
    {
        if ($id = DB::table('branches')->where('code', $kode)->value('id')) {
            return (int) $id;
        }
        $id = (int) DB::table('branches')->insertGetId(['code' => $kode, 'name' => "Kimaya $kode", 'created_at' => now(), 'updated_at' => now()]);
        $t = \App\Support\Toko::atur();
        \App\Support\Setting::put('toko', [...$t, 'rekening' => $t['rekening'] + [$id => ['bank' => 'BCA', 'account_no' => "100$id", 'account_name' => "PT $kode"]]]);

        return $id;
    }

    // Template voucher dijual online juga dengan kuota ini (NULL = tanpa batas). Mengembalikan id template untuk items.template_id.
    protected function jualOnline(int $tpl, ?int $kuota = null): int
    {
        DB::table('voucher_templates')->where('id', $tpl)->update(['kind' => 'sold', 'sell_channel' => 'both', 'quota' => $kuota]);

        return $tpl;
    }

    protected function sisaTpl(int $tpl): ?int
    {
        return \App\Support\Voucher::sisaKuota(DB::table('voucher_templates')->find($tpl));
    }

    // Setiap transaksi kasir wajib memilih CS bertugas. Test yang tidak membahas CS (tanpa kunci cs_id) memakai staf CS
    // cabang kasir, dibuat bila belum ada. Test CS mengirim cs_id sendiri (termasuk null) dan tidak disentuh.
    public function post($uri, array $data = [], array $headers = [])
    {
        if ($uri === '/kasir/bayar' && ! array_key_exists('cs_id', $data) && ($u = auth()->user())) {
            $cabang = (int) ($u->role === 'cs' ? $u->branch_id : session('kasir_cabang', 0));
            $data['cs_id'] = DB::table('therapists')->where(['branch_id' => $cabang, 'category' => 'cs', 'is_active' => 1])->orderBy('id')->value('id')
                ?? ($cabang ? DB::table('therapists')->insertGetId(['branch_id' => $cabang, 'category' => 'cs', 'name' => 'CS Uji', 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]) : null);
        }

        return parent::post($uri, $data, $headers);
    }
}
