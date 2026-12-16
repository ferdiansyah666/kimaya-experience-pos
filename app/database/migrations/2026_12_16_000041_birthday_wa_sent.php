<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Penanda "WA ucapan ulang tahun sudah dikirim" per member per tahun, supaya kartu Beranda memberi centang dan tidak mengirim dua kali.
// Ikut terhapus bila customer dihapus atau digabung (customer duplikat).
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('birthday_wa_sent', function (Blueprint $t) {
            $t->id();
            $t->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $t->unsignedSmallInteger('year');
            $t->timestamp('sent_at')->useCurrent();
            $t->foreignId('sent_by')->nullable()->constrained('users')->nullOnDelete();
            $t->unique(['customer_id', 'year']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('birthday_wa_sent');
    }
};
