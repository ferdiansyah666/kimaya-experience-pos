<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Jenis voucher (23 Des): Dijual (sold), Promo tautan (link), Untuk 1 customer (personal). E-Gift Compliment tetap ditandai is_compliment.
// Voucher online kini dibaca langsung dari voucher_templates (harga, periode, kuota satu tempat); shop_products/shop_variants tinggal untuk Magic Card.
// Kode yang sudah terbit (termasuk Zenwel) tidak disentuh: syaratnya tersimpan di voucher_codes.terms.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('voucher_templates', function (Blueprint $t) {
            $t->enum('kind', ['sold', 'link', 'personal'])->default('sold')->after('type');
            $t->enum('sell_channel', ['both', 'online', 'pos'])->default('pos')->after('kind');   // hanya dipakai kind = sold
            $t->string('category', 60)->nullable()->after('description');
            $t->string('image')->nullable()->after('category');                                   // NULL = kartu voucher digambar dari data template
            $t->unsignedSmallInteger('max_uses')->default(1)->after('min_transaction');           // berapa kali satu kode bisa dipakai (gift: saldo)
            $t->boolean('once_per_month')->default(false)->after('max_uses');
            $t->date('valid_max')->nullable()->after('validity_days');                            // batas akhir opsional untuk masa berlaku jumlah hari
            $t->string('claim_slug', 80)->nullable()->unique()->after('sell_channel');            // alamat link klaim, hanya kind = link
        });
        Schema::table('voucher_codes', function (Blueprint $t) {
            $t->string('claim_phone', 20)->nullable()->after('recipient_phone');                  // diisi hanya untuk klaim lewat link
            $t->unique(['template_id', 'claim_phone']);                                           // satu nomor HP satu klaim per voucher, dijaga database
        });
        // baris pesanan voucher kini menunjuk template; variant_id tinggal untuk Magic Card dan pesanan lama
        DB::statement('ALTER TABLE shop_order_items MODIFY variant_id BIGINT UNSIGNED NULL');
        // hitungan sisa kuota mengunci baris yang dibacanya; tanpa indeks seluruh tabel ikut terkunci
        Schema::table('shop_order_items', fn (Blueprint $t) => $t->index('voucher_template_id'));

        DB::update("UPDATE voucher_templates SET kind = 'personal' WHERE is_compliment = 1 OR (sell_price IS NULL AND type <> 'gift') OR name LIKE 'Zenwel: %'");
        $this->pindahkanOnline();
        DB::update("UPDATE shop_variants SET is_active = 0 WHERE kind = 'voucher'");
    }

    // Template yang sudah punya produk online: jadi dijual online juga, kategori dan gambar diambil dari produknya. Harga template yang berlaku;
    // hanya template tanpa harga yang memakai harga online. Daftar bedanya bisa dilihat sebelum migrasi lewat `php artisan voucher:cek-online`.
    private function pindahkanOnline(): void
    {
        $rows = DB::select("SELECT v.voucher_template_id AS tpl, MIN(v.price) AS price, MAX(v.normal_price) AS normal, SUM(v.stock IS NULL) AS bebas, SUM(v.stock) AS stok,
                MAX(p.category) AS category, MAX(p.images) AS images FROM shop_variants v JOIN shop_products p ON p.id = v.product_id
            WHERE v.kind = 'voucher' AND v.is_active = 1 AND p.is_active = 1 GROUP BY v.voucher_template_id");
        foreach ($rows as $r) {
            $t = DB::selectOne('SELECT * FROM voucher_templates WHERE id = ?', [$r->tpl]);
            if ($t->type === 'gift' || $t->is_compliment || $t->sell_price === 0) {
                continue;   // Gift Voucher hanya dijual di kasir
            }
            $terjual = (int) DB::selectOne("SELECT COUNT(*) AS n FROM voucher_codes WHERE template_id = ? AND source = 'sold' AND status <> 'cancelled'", [$t->id])->n;
            $kasir = (int) DB::selectOne("SELECT COUNT(*) AS n FROM voucher_codes WHERE template_id = ? AND source = 'sold' AND status <> 'cancelled' AND shop_order_item_id IS NULL", [$t->id])->n;
            $hanyaOnline = $t->sell_price === null;
            // kuota gabungan = yang sudah terjual + sisa kasir + sisa stok online; salah satu tanpa batas = tanpa batas
            $kuota = $r->bebas > 0 || (! $hanyaOnline && $t->quota === null) ? null : $terjual + (int) $r->stok + ($hanyaOnline ? 0 : max(0, $t->quota - $kasir));
            $harga = $hanyaOnline ? (int) $r->price : (int) $t->sell_price;
            DB::update("UPDATE voucher_templates SET kind = 'sold', sell_channel = ?, sell_price = ?, normal_price = ?, quota = ?, category = ?, image = ? WHERE id = ?", [
                $hanyaOnline ? 'online' : 'both', $harga, $t->normal_price ?? ($r->normal > $harga ? $r->normal : null), $kuota === 0 ? 1 : $kuota, $r->category, json_decode($r->images ?? '[]', true)[0] ?? null, $t->id,
            ]);
        }
    }

    public function down(): void
    {
        Schema::table('voucher_codes', function (Blueprint $t) {
            $t->index('template_id');   // pengganti untuk FK sebelum indeks unik dibuang
            $t->dropUnique(['template_id', 'claim_phone']);
            $t->dropColumn('claim_phone');
        });
        Schema::table('voucher_templates', function (Blueprint $t) {
            $t->dropUnique(['claim_slug']);
            $t->dropColumn(['kind', 'sell_channel', 'category', 'image', 'max_uses', 'once_per_month', 'valid_max', 'claim_slug']);
        });
        Schema::table('shop_order_items', fn (Blueprint $t) => $t->dropIndex(['voucher_template_id']));
        // shop_order_items.variant_id dibiarkan boleh NULL: pesanan voucher baru tidak punya varian
    }
};
