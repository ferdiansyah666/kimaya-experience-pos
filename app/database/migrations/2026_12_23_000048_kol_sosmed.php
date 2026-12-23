<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Username sosmed yang diisi saat mengajukan KOL. Kosong untuk anggota yang ditambahkan Admin.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('affiliates', function (Blueprint $t) {
            $t->string('instagram', 30)->nullable();
            $t->string('tiktok', 30)->nullable();
            $t->string('threads', 30)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('affiliates', fn (Blueprint $t) => $t->dropColumn(['instagram', 'tiktok', 'threads']));
    }
};
