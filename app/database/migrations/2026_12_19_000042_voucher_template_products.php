<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // Produk berlaku untuk voucher (pendamping voucher_template_services). Tanpa baris = voucher tidak dibatasi produk.
    public function up(): void
    {
        Schema::create('voucher_template_products', function (Blueprint $t) {
            $t->foreignId('template_id')->constrained('voucher_templates')->cascadeOnDelete();
            $t->foreignId('product_id')->constrained('products');
            $t->primary(['template_id', 'product_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('voucher_template_products');
    }
};
