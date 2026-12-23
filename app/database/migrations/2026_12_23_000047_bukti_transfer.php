<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Bukti transfer yang diunggah pembeli di halaman pesanan. File-nya di disk privat (storage/app/private).
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shop_orders', function (Blueprint $t) {
            $t->string('payment_proof')->nullable();
            $t->timestamp('proof_uploaded_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('shop_orders', fn (Blueprint $t) => $t->dropColumn(['payment_proof', 'proof_uploaded_at']));
    }
};
