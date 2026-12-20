<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Treatment dengan lebih dari 1 terapis (20 Des): therapist_id di appointment_items / sale_items tetap = terapis utama,
// terapis tambahan disimpan di sini. Komisi terapis tambahan dihitung penuh dengan aturannya sendiri (keputusan user).
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('appointment_item_therapists', function (Blueprint $t) {
            $t->foreignId('item_id')->constrained('appointment_items')->cascadeOnDelete();
            $t->foreignId('therapist_id')->constrained('therapists');
            $t->primary(['item_id', 'therapist_id']);
            $t->index('therapist_id');
        });
        Schema::create('sale_item_therapists', function (Blueprint $t) {
            $t->foreignId('sale_item_id')->constrained('sale_items')->cascadeOnDelete();
            $t->foreignId('therapist_id')->constrained('therapists');
            $t->unsignedBigInteger('commission_amount')->default(0);
            $t->string('commission_label')->nullable();
            $t->primary(['sale_item_id', 'therapist_id']);
            $t->index('therapist_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sale_item_therapists');
        Schema::dropIfExists('appointment_item_therapists');
    }
};
