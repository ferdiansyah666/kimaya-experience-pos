<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Kapan akun member melewati layar pembuka. NULL = belum pernah, jadi ditampilkan sekali.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('member_accounts', fn (Blueprint $t) => $t->dateTime('onboarded_at')->nullable());
    }

    public function down(): void
    {
        Schema::table('member_accounts', fn (Blueprint $t) => $t->dropColumn('onboarded_at'));
    }
};
