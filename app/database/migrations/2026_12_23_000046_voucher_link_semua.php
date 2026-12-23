<?php

use App\Support\Voucher;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Semua voucher punya link, bukan hanya Promo tautan. claim_slug template lama diisi dari namanya.
return new class extends Migration
{
    public function up(): void
    {
        foreach (DB::select('SELECT id, name FROM voucher_templates WHERE claim_slug IS NULL ORDER BY id') as $t) {
            DB::update('UPDATE voucher_templates SET claim_slug = ? WHERE id = ?', [Voucher::slug($t->name), $t->id]);
        }
    }

    public function down(): void
    {
        DB::update("UPDATE voucher_templates SET claim_slug = NULL WHERE kind <> 'link'");
    }
};
