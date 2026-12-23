<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use App\Support\Setting;
use App\Support\Voucher;
use Illuminate\Support\Facades\DB;

// Data contoh untuk pengembangan lokal saja. Data asli diisi Admin lewat aplikasi.
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        abort_if(app()->isProduction(), 500, 'Seeder contoh tidak boleh jalan di produksi.');

        // kode, nama, alamat, pajak%, service% (null = nonaktif), inclusive?, aktif?
        foreach ([
            ['SBY', 'Surabaya', 'Jl. Raya Darmo 88', 10, 5, false, true],
            ['MLG', 'Malang', 'Jl. Ijen 21', 10, 5, false, true],
            ['DPS', 'Denpasar', 'Jl. Sunset Road 45', 10, 7, true, true],
            ['JKS', 'Jakarta Selatan', 'Jl. Kemang Raya 12', 11, 5, false, true],
            ['BDG', 'Bandung', 'Jl. Riau 30', 10, null, false, true],
            ['YGY', 'Yogyakarta', 'Jl. Prawirotaman 9', 10, 5, true, true],
            ['SMG', 'Semarang', 'Jl. Pandanaran 77', 10, 5, false, true],
            ['SDA', 'Sidoarjo', 'Jl. Pahlawan 5', null, null, false, true],
            ['GSK', 'Gresik', 'Jl. Dr. Wahidin 14', 10, 5, false, false],
        ] as [$code, $city, $address, $tax, $svc, $inclusive, $active]) {
            DB::table('branches')->updateOrInsert(['code' => $code], [
                'name' => "Kimaya Experience $city", 'address' => "$address, $city", 'opening_hours' => '10.00 - 21.00',
                'tax_enabled' => $tax !== null, 'tax_percent' => $tax ?? 0,
                'service_enabled' => $svc !== null, 'service_percent' => $svc ?? 0,
                'price_mode' => $inclusive ? 'inclusive' : 'exclusive', 'is_active' => $active,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        // metode contoh: [nama, tipe, aktif, kode cabang pembatas (kosong = semua cabang)]
        foreach ([['EDC BCA', 'edc', true, ['SBY', 'MLG', 'DPS', 'JKS', 'BDG', 'YGY']], ['EDC Mandiri', 'edc', true, ['SBY', 'JKS']], ['EDC BRI', 'edc', false, ['DPS']], ['Transfer BCA', 'transfer', true, []]] as [$name, $type, $active, $codes]) {
            DB::table('payment_methods')->updateOrInsert(['name' => $name], ['type' => $type, 'is_active' => $active, 'created_at' => now(), 'updated_at' => now()]);
            $mid = DB::table('payment_methods')->where('name', $name)->value('id');
            DB::table('payment_method_branches')->where('payment_method_id', $mid)->delete();
            foreach ($codes as $c) {
                DB::table('payment_method_branches')->insert(['payment_method_id' => $mid, 'branch_id' => DB::table('branches')->where('code', $c)->value('id')]);
            }
        }

        // tipe diskon contoh: [nama, jenis, nilai, aktif, kode cabang (kosong = semua cabang)]
        foreach ([
            ['Happy Hour Surabaya', 'percent', 10, true, ['SBY']], ['Happy Hour Malang', 'percent', 10, true, ['MLG']], ['Kompensasi', 'percent', 20, true, []],
            ['Diskon Staf', 'percent', 40, true, []], ['Kolaborasi Brand', 'nominal', 50000, true, ['SBY', 'JKS']], ['Promo Lebaran 2026', 'percent', 15, false, []],
        ] as [$name, $type, $value, $active, $codes]) {
            DB::table('discount_types')->updateOrInsert(['name' => $name], ['type' => $type, 'value' => $value, 'all_branches' => ! $codes, 'is_active' => $active, 'created_at' => now(), 'updated_at' => now()]);
            $did = DB::table('discount_types')->where('name', $name)->value('id');
            DB::table('discount_type_branches')->where('discount_type_id', $did)->delete();
            foreach ($codes as $c) {
                DB::table('discount_type_branches')->insert(['discount_type_id' => $did, 'branch_id' => DB::table('branches')->where('code', $c)->value('id')]);
            }
        }

        foreach (['Customer sakit', 'Customer ada acara mendadak', 'Tidak datang tanpa kabar', 'Terapis berhalangan', 'Salah input agenda', 'Hujan / kendala perjalanan', 'Cabang tutup mendadak'] as $i => $name) {
            DB::table('cancellation_reasons')->updateOrInsert(['name' => $name], ['is_active' => $i < 6, 'created_at' => now(), 'updated_at' => now()]);
        }

        // layanan contoh milik Surabaya: [nama, kategori, aktif, [[varian, menit, harga, aktif]]]; cabang lain kosong (isi lewat Salin dari cabang)
        $sbyId = DB::table('branches')->where('code', 'SBY')->value('id');
        foreach ([
            ['Balinese Massage', 'Massage', true, [['Balinese 60', 60, 250000, true], ['Balinese 90', 90, 375000, true], ['Balinese 120', 120, 450000, false]]],
            ['Traditional Massage', 'Massage', true, [['Traditional 60', 60, 220000, true], ['Traditional 90', 90, 310000, true], ['Traditional 120', 120, 400000, true]]],
            ['Lymphatic Massage', 'Massage', true, [['Lymphatic 60', 60, 300000, true], ['Lymphatic 90', 90, 420000, true]]],
            ['Hot Stone Therapy', 'Massage', true, [['Hot Stone 90', 90, 400000, true]]],
            ['Body Scrub', 'Body Care', true, [['Body Scrub 60', 60, 280000, true]]],
            ['Signature Body Wrap', 'Body Care', true, [['Body Wrap 75', 75, 350000, true]]],
            ['Hair Creambath', 'Hair', true, [['Creambath 45', 45, 150000, true]]],
            ['Couple Massage', 'Massage', false, [['Couple 60', 60, 480000, true], ['Couple 90', 90, 680000, true]]],
        ] as [$name, $cat, $active, $variants]) {
            DB::table('service_categories')->insertOrIgnore(['name' => $cat, 'sort_order' => DB::table('service_categories')->count() + 1, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('services')->updateOrInsert(['branch_id' => $sbyId, 'name' => $name], ['category_id' => DB::table('service_categories')->where('name', $cat)->value('id'), 'is_active' => $active, 'created_at' => now(), 'updated_at' => now()]);
            $sid = DB::table('services')->where(['branch_id' => $sbyId, 'name' => $name])->value('id');
            foreach ($variants as [$vname, $min, $price, $on]) {
                DB::table('service_variants')->updateOrInsert(['service_id' => $sid, 'name' => $vname], ['duration_min' => $min, 'base_price' => $price, 'is_active' => $on, 'created_at' => now(), 'updated_at' => now()]);
            }
        }

        $this->staf();

        $id = fn (string $code) => DB::table('branches')->where('code', $code)->value('id');

        foreach ([
            ['Admin Kimaya', 'admin@kimaya.test', 'admin', null, true],
            ['Owner Kimaya', 'owner@kimaya.test', 'owner', null, true],
            ['Yuni Kartika', 'yuni@kimaya.test', 'cs', $id('SBY'), false],
        ] as [$name, $email, $role, $branch, $active]) {
            User::updateOrCreate(['email' => $email], ['name' => $name, 'password' => 'password', 'role' => $role, 'branch_id' => $branch, 'is_active' => $active]);
        }

        // produk contoh: [sku, nama, satuan, harga jual (null = bahan), modal, minimum, stok Surabaya]
        foreach ([
            ['KE-AO-LAV30', 'Aromatherapy Oil Lavender 30 ml', 'botol', 120000, 48000, 12, 0],
            ['KE-MO-FRA1L', 'Massage Oil Frangipani 1 L', 'ml', null, 180, 2000, -200],
            ['KE-BS-COF200', 'Coffee Body Scrub 200 gr', 'pot', 95000, 38000, 10, 3],
            ['KE-EO-LEM10', 'Essential Oil Lemongrass 10 ml', 'botol', 85000, 32000, 10, 4],
            ['KE-BH-GAYO', 'Scrub Gayo Coffee', 'gr', null, 90, 1000, 4250],
            ['KE-NG-MAG', 'Nature Glow - Magnolia Blossom', 'botol', 165000, 70000, 6, 18],
            ['KE-BH-HDK', 'Handuk Sekali Pakai', 'pcs', null, 2500, 100, 140],
            ['KE-BH-AVO', 'Scrub Avocado', 'gr', null, 85, null, 3000],
        ] as [$sku, $name, $unit, $price, $cost, $min, $stokSby]) {
            DB::table('products')->updateOrInsert(['sku' => $sku], ['name' => $name, 'unit' => $unit, 'price' => $price, 'cost' => $cost, 'is_sellable' => $price !== null, 'min_stock' => $min, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
            $pid = DB::table('products')->where('sku', $sku)->value('id');
            DB::table('product_stocks')->updateOrInsert(['product_id' => $pid, 'branch_id' => $id('SBY')], ['qty' => $stokSby]);
        }

        // Coffee Body Scrub di tiap cabang + riwayat pergerakan di Surabaya (sesuai desain 05b)
        $scrub = DB::table('products')->where('sku', 'KE-BS-COF200')->value('id');
        foreach (['MLG' => 8, 'DPS' => 12, 'JKS' => 0, 'BDG' => 6, 'YGY' => 4, 'SMG' => 0] as $code => $qty) {
            DB::table('product_stocks')->updateOrInsert(['product_id' => $scrub, 'branch_id' => $id($code)], ['qty' => $qty]);
        }
        DB::table('stock_movements')->where('product_id', $scrub)->delete();
        $by = fn (string $email) => DB::table('users')->where('email', $email)->value('id');
        foreach ([ // [waktu UTC, jenis, qty, sisa, email (null = sistem)]
            ['2026-11-18 13:00:00', 'opname', -1, 1, 'admin@kimaya.test'], ['2026-11-20 02:30:00', 'restock', 6, 7, 'admin@kimaya.test'], ['2026-11-21 08:10:00', 'sale', -1, 6, 'cs@kimaya.test'],
            ['2026-11-21 12:40:00', 'void', 1, 7, 'admin@kimaya.test'], ['2026-11-22 04:20:00', 'usage', -1, 6, null], ['2026-11-23 09:05:00', 'sale', -2, 4, 'cs@kimaya.test'], ['2026-11-24 07:32:00', 'sale', -1, 3, 'cs@kimaya.test'],
        ] as [$at, $type, $qty, $sisa, $email]) {
            DB::table('stock_movements')->insert(['product_id' => $scrub, 'branch_id' => $id('SBY'), 'type' => $type, 'qty' => $qty, 'balance' => $sisa, 'user_id' => $email ? $by($email) : null, 'created_at' => $at]);
        }

        // bahan contoh: Balinese 1 bahan (otomatis terpotong), Body Scrub 2 aroma pilihan (dipilih CS di Agenda saat Mulai dikerjakan)
        $sku = fn (string $s) => DB::table('products')->where('sku', $s)->value('id');
        $layanan = fn (string $n) => DB::table('services')->where('name', $n)->value('id');
        $varian = fn (string $n) => DB::table('service_variants')->where('name', $n)->value('id');   // dipakai benefit member di bawah
        DB::table('service_materials')->delete();
        foreach ([['Balinese Massage', 'KE-MO-FRA1L', 30], ['Body Scrub', 'KE-BH-AVO', 50], ['Body Scrub', 'KE-BH-GAYO', 50]] as [$s, $p, $q]) {
            DB::table('service_materials')->insert(['service_id' => $layanan($s), 'product_id' => $sku($p), 'qty' => $q, 'is_choice' => $s === 'Body Scrub']);
        }
        // Magic Card: treatment harga member + benefit ulang tahun (Traditional 60), aturan poin bawaan PRD
        DB::table('member_benefit_services')->delete();
        foreach (['Traditional Massage' => null, 'Balinese Massage' => ['Balinese 60', 'Balinese 90'], 'Lymphatic Massage' => null, 'Body Scrub' => null] as $nama => $v) {
            $sid = DB::table('services')->where('name', $nama)->value('id');
            if ($v === null) {
                DB::table('member_benefit_services')->insert(['service_id' => $sid, 'variant_id' => null]);
            } else {
                foreach ($v as $vn) {
                    DB::table('member_benefit_services')->insert(['service_id' => $sid, 'variant_id' => $varian($vn)]);
                }
            }
        }
        Setting::put('membership', [...Setting::DEFAULTS['membership'], 'birthday_variants' => [DB::table('branches')->where('code', 'SBY')->value('id') => $varian('Traditional 60')]]);   // treatment ultah Surabaya
        Setting::put('poin', Setting::DEFAULTS['poin']);

        // customer contoh (desain 06): [nama, HP, member_id, saldo poin, kunjungan terakhir, total belanja, jumlah kunjungan, lahir]
        DB::table('point_ledger')->delete();
        DB::table('birthday_claims')->delete();
        DB::table('customers')->delete();
        $hariIni = now('Asia/Jakarta');
        foreach ([
            ['Rina Wijaya', '6281234567890', 'MC-SBY-00418', 1240, '2026-11-24', 8420000, 23, '1990-12-02', 'F', 'Alergi minyak kacang. Suka tekanan medium, ruangan tidak terlalu dingin.'],
            ['Maya Lestari', '6281322119087', 'MC-SBY-00301', 860, '2026-11-24', 5130000, 14, '1988-03-14', 'F', null],
            ['Andre Gunawan', '6285744102231', null, 0, '2026-11-24', 1260000, 4, null, 'M', null],
            ['Sari Dewi', '6281133007782', 'MC-MLG-00112', 2110, '2026-11-24', 12640000, 31, '1985-07-22', 'F', null],
            ['Clara Santoso', '6282177661203', null, 0, '2026-11-24', 700000, 2, null, 'F', null],
            ['Hendra Saputra', '6287812905531', 'MC-DPS-00077', 340, '2026-11-21', 2950000, 9, '1992-01-30', 'M', null],
            ['Wulan Sari', '6281290871122', null, 0, '2026-11-18', 495000, 2, null, 'F', null],
            // ulang tahun 10 hari lalu: jendela benefit sedang aktif
            ['Putri Ayu', '6283855210091', 'MC-SBY-00266', 1575, '2026-11-15', 7310000, 18, $hariIni->copy()->subDays(10)->setYear(1992)->toDateString(), 'F', null],
        ] as $i => [$nama, $hp, $mid, $poin, $kunj, $total, $n, $lahir, $jk, $cat]) {
            $cid = DB::table('customers')->insertGetId(['name' => $nama, 'phone' => $hp, 'gender' => $jk, 'birth_date' => $lahir, 'notes' => $cat, 'member_id' => $mid,
                'member_since' => $mid ? '2025-03-12 03:00:00' : null, 'zenwel_visits' => $n, 'zenwel_total_sales' => $total, 'zenwel_last_visit_at' => \Carbon\Carbon::parse("$kunj 07:00:00")->subMinutes($i * 5)->toDateTimeString(), 'created_at' => now(), 'updated_at' => now()]);
            if ($poin) {
                DB::table('point_ledger')->insert(['customer_id' => $cid, 'type' => 'migration', 'points' => $poin, 'note' => 'Saldo Loyalty Point Zenwel', 'created_at' => now()]);
            }
        }

        // agenda contoh Surabaya, relatif terhadap hari ini (WIB) supaya kalender selalu terisi
        $this->agendaContoh($varian);
        $this->voucherContoh();
    }

    // Template voucher contoh (sesuai desain 04) dan kode gratis untuk dicoba di Kasir dan Cek Voucher
    private function voucherContoh(): void
    {
        $sby = DB::table('branches')->where('code', 'SBY')->value('id');
        $mlg = DB::table('branches')->where('code', 'MLG')->value('id');
        $svc = fn (string $n) => DB::table('services')->where('name', $n)->value('id');
        $var = fn (string $n) => DB::table('service_variants')->where('name', $n)->value('id');
        $admin = User::where('email', 'admin@kimaya.test')->value('id');

        // nama, tipe, nilai, maks, harga jual, hari, [[layanan, varian|null]], [cabang]
        foreach ([
            ['Gift Voucher 200K', 'nominal', 200000, null, 200000, 90, [], []],
            ['Gift Voucher 500K', 'nominal', 500000, null, 475000, 180, [], []],
            ['Free Balinese 60', 'free_treatment', null, null, 225000, 60, [[$svc('Balinese Massage'), $var('Balinese 60')]], []],
            ['Disc 20% Body Care', 'percent', 20, 100000, 50000, 60, [[$svc('Body Scrub'), null], [$svc('Signature Body Wrap'), null]], [$sby, $mlg]],
            ['Kompensasi 100K', 'nominal', 100000, null, null, 30, [], []],
        ] as [$nama, $tipe, $nilai, $maks, $harga, $hari, $layanan, $cabang]) {
            $id = DB::table('voucher_templates')->insertGetId(['name' => $nama, 'claim_slug' => Voucher::slug($nama), 'kind' => $harga === null ? 'personal' : 'sold', 'type' => $tipe, 'value' => $nilai, 'max_discount' => $maks, 'sell_price' => $harga, 'validity_mode' => 'days', 'validity_days' => $hari,
                'all_branches' => ! $cabang, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
            foreach ($layanan as [$s, $v]) {
                DB::table('voucher_template_services')->insert(['template_id' => $id, 'service_id' => $s, 'variant_id' => $v]);
            }
            foreach ($cabang as $c) {
                DB::table('voucher_template_branches')->insert(['template_id' => $id, 'branch_id' => $c]);
            }
            if ($harga === null) {
                Voucher::terbit($id, 2, ['source' => 'free', 'user_id' => $admin, 'recipient_name' => 'Hendra Saputra', 'recipient_phone' => '6287812905531', 'reason' => 'Kompensasi keterlambatan']);
            }
        }
        // voucher yang dibeli Rina di kasir (satu sudah dipakai): tampil di profil Customer dan panel Kasir
        $rina = DB::table('customers')->where('name', 'Rina Wijaya')->value('id');
        foreach (['Gift Voucher 200K', 'Free Balinese 60'] as $i => $n) {
            $kode = Voucher::terbit(DB::table('voucher_templates')->where('name', $n)->value('id'), 1, ['source' => 'sold', 'user_id' => $admin, 'customer_id' => $rina])[0];
            if ($i) {
                DB::table('voucher_codes')->where('code', $kode)->update(['status' => 'used']);
            }
        }
    }

    // [hari (0 = hari ini, 1 = besok), jam, customer, status, sumber, [[varian, terapis]], pengingat terkirim (jam WIB atau null)]
    private function agendaContoh(\Closure $varian): void
    {
        DB::table('appointment_logs')->delete();
        DB::table('appointment_items')->delete();
        DB::table('appointments')->delete();
        DB::table('sequences')->delete();

        $sby = DB::table('branches')->where('code', 'SBY')->value('id');
        $cs = User::where('email', 'cs@kimaya.test')->value('id');
        $alasan = DB::table('cancellation_reasons')->where('name', 'Customer sakit')->value('id');
        $urut = ['booked' => 0, 'arrived' => 1, 'in_progress' => 2, 'done' => 3];

        foreach ([
            [0, '10:00', 'Andre Gunawan', 'done', 'walk_in', [['Traditional 90', 'Laila']], null],
            [0, '11:00', 'Maya Lestari', 'done', 'phone', [['Lymphatic 90', 'Dewi Ayu']], null],
            [0, '13:00', 'Rina Wijaya', 'arrived', 'walk_in', [['Traditional 90', 'Citra'], ['Body Scrub 60', 'Citra']], null],
            [0, '14:00', 'Hendra Saputra', 'in_progress', 'wa', [['Balinese 90', 'Laila']], null],
            [0, '15:00', 'Wulan Sari', 'booked', 'phone', [['Creambath 45', 'Wulan']], null],
            [0, '15:30', 'Clara Santoso', 'cancelled', 'wa', [['Hot Stone 90', 'Dewi Ayu']], null],
            [0, '16:30', 'Putri Ayu', 'booked', 'wa', [['Body Wrap 75', 'Maya']], null],
            [1, '10:00', 'Maya Lestari', 'booked', 'wa', [['Balinese 90', 'Laila']], '09.12'],
            [1, '11:30', 'Putri Ayu', 'booked', 'wa', [['Traditional 90', 'Dewi Ayu']], '09.15'],
            [1, '13:00', 'Clara Santoso', 'booked', 'phone', [['Creambath 45', 'Rika']], null],
            [1, '15:00', 'Hendra Saputra', 'booked', 'walk_in', [['Traditional 90', 'Sinta']], null],
        ] as [$hari, $jam, $nama, $status, $sumber, $layanan, $pengingat]) {
            $tgl = now('Asia/Jakarta')->addDays($hari)->toDateString();
            $t = \Carbon\Carbon::parse("$tgl $jam", 'Asia/Jakarta')->utc();
            $mulai = $t->toDateTimeString();

            $id = DB::table('appointments')->insertGetId([
                'number' => \App\Support\Nomor::buat('AG-SBY-'.now('Asia/Jakarta')->format('ymd')), 'branch_id' => $sby,
                'customer_id' => DB::table('customers')->where('name', $nama)->value('id'), 'start_at' => $mulai, 'status' => $status, 'source' => $sumber,
                'cancel_reason_id' => $status === 'cancelled' ? $alasan : null, 'cancelled_by' => $status === 'cancelled' ? $cs : null,
                'confirmation_sent_at' => $sumber === 'wa' ? now() : null,
                'reminder_sent_at' => $pengingat ? \Carbon\Carbon::parse("$tgl $pengingat", 'Asia/Jakarta')->subDay()->utc()->toDateTimeString() : null,
                'created_by' => $cs, 'created_at' => now(), 'updated_at' => now(),
            ]);
            foreach ($layanan as [$v, $terapis]) {
                $vid = $varian($v);
                $akhir = $t->copy()->addMinutes(DB::table('service_variants')->where('id', $vid)->value('duration_min'));
                // bahan pilihan diisi saat Mulai dikerjakan: agenda yang sudah dikerjakan/selesai membawa pilihan pertama, booked/hadir masih kosong
                $bahan = DB::table('service_materials as m')->join('service_variants as sv', 'sv.service_id', '=', 'm.service_id')->where('sv.id', $vid)->where('m.is_choice', 1)->orderBy('m.product_id')->pluck('m.product_id');
                DB::table('appointment_items')->insert([
                    'appointment_id' => $id, 'variant_id' => $vid, 'therapist_id' => DB::table('therapists')->where('name', $terapis)->value('id'),
                    'options' => $bahan->count() > 1 && ($urut[$status] ?? 0) >= 2 ? json_encode([['product_id' => $bahan[0]]]) : null, 'start_at' => $t->toDateTimeString(), 'end_at' => $akhir->toDateTimeString(),
                ]);
                $t = $akhir;
            }

            DB::table('appointment_logs')->insert(['appointment_id' => $id, 'status' => 'booked', 'user_id' => $cs, 'created_at' => \Carbon\Carbon::parse($mulai)->subHours(3)]);
            foreach (array_slice(array_keys($urut), 1, $urut[$status] ?? 0) as $k => $s) {
                DB::table('appointment_logs')->insert(['appointment_id' => $id, 'status' => $s, 'user_id' => $cs, 'created_at' => \Carbon\Carbon::parse($mulai)->subMinutes(10 - $k * 10)]);
            }
            if ($status === 'cancelled') {
                DB::table('appointment_logs')->insert(['appointment_id' => $id, 'status' => 'cancelled', 'user_id' => $cs, 'created_at' => \Carbon\Carbon::parse($mulai)->subHour()]);
            }
        }
    }

    // Terapis + staf CS + akun CS per cabang. Idempotent: aman dijalankan ulang tanpa reset DB (php artisan tinker: (new Database\Seeders\DatabaseSeeder)->staf()).
    public function staf(): void
    {
        // terapis contoh: [cabang, nama, HP, aktif, jam per hari Senin..Minggu (A = 10-18, B = 12-21, null = libur rutin)]
        $A = ['10:00', '18:00'];
        $B = ['12:00', '21:00'];
        foreach ([
            ['SBY', 'Laila', '0812 3001 1122', true, [$A, $A, $A, $A, $A, $B, null]],
            ['SBY', 'Rika', '0813 4455 2211', true, [$B, null, $B, $B, $B, $B, $A]],
            ['SBY', 'Sinta', '0857 2233 9900', true, [$A, $A, $A, $A, $A, null, $B]],
            ['SBY', 'Dewi Ayu', '0812 9988 1234', true, [null, $A, $A, $A, $A, $A, $B]],
            ['SBY', 'Wulan', '0878 6655 4433', true, [$B, $B, $B, $B, null, $B, $B]],
            ['SBY', 'Tari', '0821 3344 5566', false, [null, null, null, null, null, null, null]],
            ['SBY', 'Maya', '0812 1100 2233', true, [$A, $A, $A, $A, $A, null, null]],
            ['SBY', 'Citra', '0812 7788 9900', true, [$B, $B, $B, null, $B, $B, $B]],
            ['MLG', 'Putri', '0812 5566 7788', true, [$A, $A, $A, $A, $A, $B, null]],
            ['MLG', 'Anisa', '0812 5566 1201', true, [$B, $B, null, $B, $B, $A, $A]],
            ['MLG', 'Rani', '0813 5566 1202', true, [null, $A, $A, $A, $A, $B, $B]],
            ['DPS', 'Komang Sari', '0812 3601 1301', true, [$A, $A, $A, $A, $A, $B, null]],
            ['DPS', 'Ni Luh Ayu', '0813 3601 1302', true, [$B, $B, $B, null, $B, $B, $A]],
            ['DPS', 'Kadek Wati', '0857 3601 1303', true, [null, $A, $A, $A, $A, $A, $B]],
            ['JKS', 'Fitri', '0812 2101 1401', true, [$A, $A, $A, $A, $A, null, $B]],
            ['JKS', 'Melati', '0813 2101 1402', true, [$B, null, $B, $B, $B, $B, $A]],
            ['JKS', 'Indah', '0878 2101 1403', true, [$A, $A, null, $A, $A, $B, $B]],
            ['BDG', 'Euis', '0812 2201 1501', true, [$A, $A, $A, $A, $A, $B, null]],
            ['BDG', 'Lilis', '0813 2201 1502', true, [null, $B, $B, $B, $B, $B, $A]],
            ['BDG', 'Asih', '0857 2201 1503', true, [$B, $A, $A, null, $A, $A, $B]],
            ['YGY', 'Ratna', '0812 2741 1601', true, [$A, $A, $A, $A, null, $B, $B]],
            ['YGY', 'Sekar', '0813 2741 1602', true, [$B, $B, null, $B, $B, $A, $A]],
            ['YGY', 'Endah', '0857 2741 1603', true, [$A, null, $A, $A, $A, $B, $B]],
            ['SMG', 'Novi', '0812 2451 1701', true, [$A, $A, $A, $A, $A, null, $B]],
            ['SMG', 'Yanti', '0813 2451 1702', true, [$B, $B, $B, null, $B, $B, $A]],
            ['SMG', 'Rosa', '0857 2451 1703', true, [null, $A, $A, $A, $A, $B, $B]],
            ['SDA', 'Wati', '0812 3171 1801', true, [$A, $A, $A, $A, $A, $B, null]],
            ['SDA', 'Dina', '0813 3171 1802', true, [$B, null, $B, $B, $B, $A, $A]],
            ['SDA', 'Mega', '0857 3171 1803', true, [$A, $A, null, $A, $A, $B, $B]],
        ] as [$code, $name, $phone, $active, $week]) {
            DB::table('therapists')->updateOrInsert(['name' => $name], ['branch_id' => DB::table('branches')->where('code', $code)->value('id'), 'phone' => $phone, 'is_active' => $active, 'created_at' => now(), 'updated_at' => now()]);
            $tid = DB::table('therapists')->where('name', $name)->value('id');
            DB::table('therapist_schedules')->where('therapist_id', $tid)->delete();
            foreach ($week as $i => $jam) {
                if ($jam && $active) {
                    DB::table('therapist_schedules')->insert(['therapist_id' => $tid, 'weekday' => $i + 1, 'start_time' => $jam[0], 'end_time' => $jam[1]]);
                }
            }
        }
        // staf CS (wajib dipilih di Kasir sebagai CS bertugas) + akun login CS cabangnya (nama sama, sandi `password`), masuk tiap hari 09-21
        foreach ([
            ['SBY', 'Nadia Putri', '0812 4400 1100', 'cs@kimaya.test'], ['MLG', 'Fajar Ramadhan', '0812 4400 2200', 'fajar@kimaya.test'], ['DPS', 'Putu Ari', '0812 4400 3300', 'putu@kimaya.test'],
            ['JKS', 'Rizky Amelia', '0812 4400 4400', 'rizky@kimaya.test'], ['BDG', 'Dian Pratiwi', '0812 4400 5500', 'dian@kimaya.test'], ['YGY', 'Galih Saputro', '0812 4400 6600', 'galih@kimaya.test'],
            ['SMG', 'Hana Safitri', '0812 4400 7700', 'hana@kimaya.test'], ['SDA', 'Bayu Wicaksono', '0812 4400 8800', 'bayu@kimaya.test'],
        ] as [$code, $name, $phone, $email]) {
            User::updateOrCreate(['email' => $email], ['name' => $name, 'password' => 'password', 'role' => 'cs', 'branch_id' => DB::table('branches')->where('code', $code)->value('id'), 'is_active' => true]);
            DB::table('therapists')->updateOrInsert(['name' => $name], ['branch_id' => DB::table('branches')->where('code', $code)->value('id'), 'category' => 'cs', 'phone' => $phone, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
            $tid = DB::table('therapists')->where('name', $name)->value('id');
            DB::table('therapist_schedules')->where('therapist_id', $tid)->delete();
            foreach (range(1, 7) as $d) {
                DB::table('therapist_schedules')->insert(['therapist_id' => $tid, 'weekday' => $d, 'start_time' => '09:00', 'end_time' => '21:00']);
            }
        }
        foreach ([['Sinta', '2026-11-26', 'cuti', 'Acara keluarga'], ['Laila', '2026-12-04', 'cuti', 'Acara keluarga'], ['Rika', '2026-12-08', 'libur', 'Tukar shift dengan Laila']] as [$name, $date, $kind, $reason]) {
            DB::table('therapist_leaves')->updateOrInsert(['therapist_id' => DB::table('therapists')->where('name', $name)->value('id'), 'date' => $date], ['kind' => $kind, 'reason' => $reason]);
        }
    }
}
