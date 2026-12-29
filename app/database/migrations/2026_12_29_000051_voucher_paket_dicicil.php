<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Voucher paket bisa dicicil: sale_payments.voucher_services = id layanan yang diambil dari paket di faktur itu.
// Kode paket yang sudah terbit (terms.per_treatment = true, jatah per paket) diubah ke jatah per treatment.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sale_payments', fn (Blueprint $t) => $t->json('voucher_services')->nullable()->after('voucher_code_id'));

        foreach (DB::select("SELECT id, terms, uses_left FROM voucher_codes WHERE status = 'active' AND JSON_EXTRACT(terms, '$.per_treatment') = true") as $c) {
            $t = json_decode($c->terms, true);
            $paket = (int) ($c->uses_left ?? 1);
            $jatah = $paket * DB::table('services')->whereIn('id', array_column($t['services'], 'service_id'))->distinct()->count('name');
            DB::update('UPDATE voucher_codes SET terms = ?, uses_left = ?, updated_at = NOW() WHERE id = ?', [json_encode([...$t, 'per_treatment' => $paket, 'max_uses' => $jatah]), $jatah, $c->id]);
        }
    }

    public function down(): void
    {
        Schema::table('sale_payments', fn (Blueprint $t) => $t->dropColumn('voucher_services'));
    }
};
