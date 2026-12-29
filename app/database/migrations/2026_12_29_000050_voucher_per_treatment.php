<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Voucher paket: 1 voucher gratis treatment menggratiskan 1 dari TIAP treatment yang dipilih, dalam 1 transaksi.
// Bawaan false = perilaku lama (gratis 1 treatment, pilih salah satu).
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('voucher_templates', fn (Blueprint $t) => $t->boolean('per_treatment')->default(false)->after('once_per_month'));
    }

    public function down(): void
    {
        Schema::table('voucher_templates', fn (Blueprint $t) => $t->dropColumn('per_treatment'));
    }
};
