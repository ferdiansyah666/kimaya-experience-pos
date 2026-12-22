<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Kimaya Circle (22 Des): anggota yang menjual voucher lewat kode referral dan mendapat komisi.
// Nama tabel memakai kata `affiliate` sebagai istilah teknis; yang tampil ke pengguna tetap "Kimaya Circle" dan "anggota Circle".
// Komisi dan diskon Circle SENGAJA tidak ditaruh di commission_rules: Komisi::aturanCs() membaca aturan voucher tanpa menyaring penerima,
// jadi satu baris penerima baru di sana akan ikut terbaca sebagai aturan CS. Nilai per voucher ada di voucher_templates, nilai bawaan di Setting 'circle'.
// Semua FK RESTRICT: anggota, komisi, dan pencairan yang sudah punya riwayat tidak bisa terhapus.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('affiliates', function (Blueprint $t) {
            $t->id();
            $t->foreignId('customer_id')->unique()->constrained('customers');   // satu customer satu keanggotaan
            $t->string('code', 12)->nullable()->unique();                        // dibuat saat disetujui; huruf besar, tanpa 0/O/1/I
            $t->enum('status', ['diajukan', 'aktif', 'ditolak', 'ditangguhkan'])->default('diajukan');
            $t->string('bank_name', 40)->nullable();                             // rekening terakhir dipakai, untuk mengisi otomatis formulir pencairan
            $t->string('account_number', 30)->nullable();
            $t->string('account_name', 100)->nullable();
            $t->dateTime('applied_at');
            $t->foreignId('decided_by')->nullable()->constrained('users');
            $t->dateTime('decided_at')->nullable();
            $t->string('decision_note')->nullable();                             // catatan penolakan atau penangguhan
            $t->timestamps();
            $t->index('status');
        });
        DB::statement("ALTER TABLE affiliates ADD CONSTRAINT affiliates_kode_chk CHECK (status <> 'aktif' OR code IS NOT NULL)");

        Schema::create('affiliate_payouts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('affiliate_id')->constrained('affiliates');
            $t->unsignedBigInteger('amount');
            // salinan rekening saat diajukan: mengubah rekening di kemudian hari tidak mengubah pencairan yang sedang berjalan
            $t->string('bank_name', 40);
            $t->string('account_number', 30);
            $t->string('account_name', 100);
            $t->enum('status', ['diajukan', 'disetujui', 'ditolak', 'selesai'])->default('diajukan');
            $t->dateTime('requested_at');
            $t->foreignId('decided_by')->nullable()->constrained('users');
            $t->dateTime('decided_at')->nullable();
            $t->string('decision_note')->nullable();
            $t->string('reference', 100)->nullable();                            // referensi transfer bank, diisi saat ditandai selesai
            $t->foreignId('done_by')->nullable()->constrained('users');
            $t->dateTime('done_at')->nullable();
            $t->timestamps();
            // hanya pencairan yang masih berjalan yang punya nilai; indeks unik ini membuat satu anggota paling banyak punya satu pencairan terbuka
            $t->unsignedBigInteger('open_affiliate')->nullable()->virtualAs("IF(status IN ('diajukan', 'disetujui'), affiliate_id, NULL)")->unique();
            $t->index(['affiliate_id', 'status']);
        });
        DB::statement('ALTER TABLE affiliate_payouts ADD CONSTRAINT affiliate_payouts_jumlah_chk CHECK (amount > 0)');

        // Buku besar saldo komisi. amount bertanda: komisi (+), batal (-), cairkan (-), koreksi (+/-). Saldo = jumlah semua baris.
        Schema::create('affiliate_ledger', function (Blueprint $t) {
            $t->id();
            $t->foreignId('affiliate_id')->constrained('affiliates');
            $t->enum('type', ['komisi', 'batal', 'cairkan', 'koreksi']);
            $t->bigInteger('amount');
            $t->foreignId('sale_item_id')->nullable()->constrained('sale_items');
            $t->foreignId('payout_id')->nullable()->constrained('affiliate_payouts');
            $t->dateTime('available_at')->nullable();                            // khusus komisi: baru bisa dicairkan sesudah masa tahan
            $t->string('note')->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users');
            $t->dateTime('created_at');
            $t->unique(['sale_item_id', 'type']);                                // satu komisi dan satu pembatalan per baris faktur
            $t->index(['affiliate_id', 'created_at']);
        });
        DB::statement("ALTER TABLE affiliate_ledger ADD CONSTRAINT affiliate_ledger_jenis_chk CHECK (
            (type = 'komisi' AND amount > 0 AND sale_item_id IS NOT NULL AND available_at IS NOT NULL)
            OR (type = 'batal' AND amount < 0 AND sale_item_id IS NOT NULL)
            OR (type = 'cairkan' AND amount < 0 AND payout_id IS NOT NULL)
            OR (type = 'koreksi' AND amount <> 0))");

        // ---- kolom baru di tabel yang sudah ada
        // Per voucher: ikut Circle atau tidak, dan nilai diskon pembeli serta komisi. NULL = pakai nilai bawaan di Setting 'circle'.
        Schema::table('voucher_templates', function (Blueprint $t) {
            $t->boolean('affiliate_enabled')->default(false)->after('cs_commission');
            $t->enum('affiliate_discount_type', ['percent', 'nominal'])->nullable()->after('affiliate_enabled');
            $t->unsignedBigInteger('affiliate_discount_value')->nullable()->after('affiliate_discount_type');
            $t->enum('affiliate_commission_type', ['percent', 'nominal'])->nullable()->after('affiliate_discount_value');
            $t->unsignedBigInteger('affiliate_commission_value')->nullable()->after('affiliate_commission_type');
        });
        DB::statement('ALTER TABLE voucher_templates ADD CONSTRAINT voucher_templates_circle_chk CHECK (
            ((affiliate_discount_type IS NULL) = (affiliate_discount_value IS NULL))
            AND ((affiliate_commission_type IS NULL) = (affiliate_commission_value IS NULL))
            AND (affiliate_discount_type IS NULL OR affiliate_discount_type = \'nominal\' OR affiliate_discount_value <= 100)
            AND (affiliate_commission_type IS NULL OR affiliate_commission_type = \'nominal\' OR affiliate_commission_value <= 100))');

        // Satu pesanan satu kode: kupon atau kode Circle, tidak keduanya.
        Schema::table('shop_orders', function (Blueprint $t) {
            $t->foreignId('affiliate_id')->nullable()->after('coupon_id')->constrained('affiliates');
        });
        DB::statement('ALTER TABLE shop_orders ADD CONSTRAINT shop_orders_satu_kode_chk CHECK (coupon_id IS NULL OR affiliate_id IS NULL)');

        // Snapshot komisi Circle per baris faktur, dihitung saat pesanan lunas. Mengubah aturan tidak mengubah faktur lama.
        Schema::table('sale_items', function (Blueprint $t) {
            $t->foreignId('affiliate_id')->nullable()->after('cs_commission_label')->constrained('affiliates');
            $t->unsignedBigInteger('affiliate_commission_amount')->default(0)->after('affiliate_id');
            $t->string('affiliate_commission_label', 40)->nullable()->after('affiliate_commission_amount');
        });
    }

    public function down(): void
    {
        Schema::table('sale_items', function (Blueprint $t) {
            $t->dropConstrainedForeignId('affiliate_id');
            $t->dropColumn(['affiliate_commission_amount', 'affiliate_commission_label']);
        });
        DB::statement('ALTER TABLE shop_orders DROP CHECK shop_orders_satu_kode_chk');
        Schema::table('shop_orders', fn (Blueprint $t) => $t->dropConstrainedForeignId('affiliate_id'));
        DB::statement('ALTER TABLE voucher_templates DROP CHECK voucher_templates_circle_chk');
        Schema::table('voucher_templates', fn (Blueprint $t) => $t->dropColumn(['affiliate_enabled', 'affiliate_discount_type', 'affiliate_discount_value', 'affiliate_commission_type', 'affiliate_commission_value']));
        Schema::dropIfExists('affiliate_ledger');
        Schema::dropIfExists('affiliate_payouts');
        Schema::dropIfExists('affiliates');
    }
};
