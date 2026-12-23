<?php

namespace App\Support\Zenwel;

use App\Support\Voucher;
use Illuminate\Support\Facades\DB;

// Semua voucher Zenwel (penjualan voucher + kode yang hanya muncul di penukaran) -> voucher_codes, kode Zenwel dipakai apa adanya.
// Valid/Expired -> active (kedaluwarsa dihitung dari tanggal), sisa 0 -> used, Refunded -> cancelled. Service Voucher = free_treatment dengan
// uses_left = sisa "Nx"; Gift Voucher = gift dengan balance = sisa saldo. Pembayaran voucher di faktur Zenwel ditautkan ke kodenya (riwayat pemakaian).
// Idempotent per kode; kode yang sudah dipakai/dibatalkan di POS tidak pernah dihidupkan lagi dan sisa hanya boleh turun.
class VoucherImpor
{
    public array $stat = [];

    private array $layanan = [];   // kunci nama layanan POS => id
    private array $aktif = [];
    private const TANPA_EXPIRY = '2030-12-31';

    public function __construct(private string $cab, private int $cabangId, private int $sistem) {}

    private function tambah(string $k, mixed $n = 1): void
    {
        is_array($n) ? ($this->stat[$k][] = $n[0]) : ($this->stat[$k] = ($this->stat[$k] ?? 0) + $n);
    }

    public function jalankan(): array
    {
        foreach (DB::select('SELECT id, name FROM services WHERE branch_id = ?', [$this->cabangId]) as $s) {
            $this->layanan[Norm::kunci($s->name)] ??= (int) $s->id;
        }
        // katalog aktif: "nama induk|durasi" => [service_id, [id varian berdurasi itu]]
        foreach (DB::select("SELECT s.id, s.name, v.id AS vid, v.duration_min FROM services s JOIN service_variants v ON v.service_id = s.id JOIN service_categories k ON k.id = s.category_id
            WHERE s.branch_id = ? AND s.is_active = 1 AND v.is_active = 1 AND k.name <> 'Riwayat Zenwel'", [$this->cabangId]) as $s) {
            $k = str_replace(['"', '“', '”'], '', Norm::kunci($s->name)).'|'.$s->duration_min;
            $this->aktif[$k] ??= [(int) $s->id, []];
            $this->aktif[$k][0] === (int) $s->id && $this->aktif[$k][1][] = (int) $s->vid;
        }
        $harga = DB::table('raw_vouchersales')->where('branch', $this->cab)->where('date', '<>', 'Total Amount')->pluck('total_sales', 'code')->all();
        $akhir = $this->pemakaianTerakhir();   // kode => baris penukaran terakhir

        $rows = [];
        foreach (DB::table('raw_vouchersales')->where('branch', $this->cab)->where('date', '<>', 'Total Amount')->orderBy('row_no')->get() as $r) {
            $rows[] = ['code' => $r->code, 'type' => $r->type, 'display' => $r->display_name, 'expiry' => $r->expiry, 'total' => $r->total, 'remaining' => $r->remaining, 'z' => $r->status,
                'invoice' => $r->invoice_no, 'customer' => $r->customer, 'date' => $r->date, 'price' => Norm::uang($harga[$r->code] ?? null)];
        }
        // kode yang dibeli sebelum rentang ekspor penjualan tapi ditukar di dalamnya: hanya muncul di penukaran, datanya dari baris penukaran terakhir
        $adaDiPenjualan = array_flip(array_column($rows, 'code'));
        foreach ($akhir as $code => $r) {
            if (! isset($adaDiPenjualan[$code])) {
                $rows[] = ['code' => $code, 'type' => $r->type, 'display' => $r->display_name, 'expiry' => $r->expiry, 'total' => $r->total, 'remaining' => $r->remaining, 'z' => $r->status,
                    'invoice' => null, 'customer' => $r->customer, 'date' => $r->date, 'price' => 0];
                $this->tambah('voucher_dari_penukaran');
                // sisa kode yang hanya ada di penukaran (Rekon menambahkannya ke angka acuan file penjualan)
                $gift = $r->type === 'Gift Voucher';
                $sisa = $gift ? max(0, Norm::uang($r->remaining)) : (int) preg_replace('/\D/', '', (string) $r->remaining);
                if ($sisa > 0 && $r->status !== 'Refunded') {
                    $this->tambah('voucher_penukaran_aktif');
                    $this->tambah($gift ? 'voucher_penukaran_saldo' : 'voucher_penukaran_pakai', $sisa);
                }
            }
        }
        DB::transaction(function () use ($rows, $akhir) {
            foreach ($rows as $r) {
                $this->satu($r, $akhir[strtoupper(trim($r['code']))] ?? null);
            }
            $this->tautkanPemakaian();
            $this->cocokkanNama();
        });

        return $this->stat;
    }

    private function pemakaianTerakhir(): array
    {
        $out = [];
        foreach (DB::table('raw_voucherredemption')->where('branch', $this->cab)->orderBy('redeemtion_time')->orderBy('row_no')->get() as $r) {
            $out[$r->code] = $r;   // urut waktu naik: yang terakhir menimpa
        }

        return $out;
    }

    // "Service Voucher (Flash Sale TM 60")" -> "Flash Sale TM 60""
    private function nama(string $display): string
    {
        $t = Norm::teks($display);

        return preg_match('/^[^(]*\((.*)\)$/u', $t, $m) ? trim($m[1]) : $t;
    }

    // Satu layanan POS yang jelas, atau null bila nama voucher paket/campuran atau tak ada padanan (voucher diimpor tanpa batas layanan, dilaporkan)
    private function layananDari(string $nama): ?array
    {
        $n = mb_strtolower($nama);
        if (preg_match('/\+|\bpjb\b|\d+x$|manicure-pedicure|package/u', $n)) {
            return null;
        }
        $n = preg_replace('/\s*-\s*\d+k$/u', '', $n);
        $n = preg_replace('/^\((new customer|olympia)\)\s*/u', '', $n);
        do {
            $n = preg_replace('/^(voucher|flash sale|kimaya spa free|free|sr|birthday treat|black friday)\s+/u', '', $n, 1, $ganti);
        } while ($ganti);
        $n = preg_replace('/\btm\b/u', 'traditional massage', $n);
        // layanan AKTIF di katalog cabang (nama induk + durasi) didahulukan: hanya itu yang bisa dipilih di Kasir. Layanan riwayat (nonaktif) cuma cadangan.
        if (preg_match('/^(.*?)\s*(\d+)\s*(?:"|menit)?$/u', $n, $m) && ($aktif = $this->aktif[str_replace(['"', '“', '”'], '', trim($m[1])).'|'.$m[2]] ?? null)) {
            return [['service_id' => $aktif[0], 'variant_ids' => $aktif[1]]];
        }
        $id = $this->layanan[Norm::kunci($n)] ?? null;

        return $id ? [['service_id' => $id, 'variant_ids' => null]] : null;
    }

    private function template(string $nama, string $tipe, ?int $total, string $berlaku): int
    {
        $nama = mb_substr('Zenwel: '.$nama, 0, 255);   // nama template unik di POS; awalan mencegah bentrok dengan template asli
        $ada = DB::table('voucher_templates')->where('name', $nama)->value('id');

        return (int) ($ada ?? DB::table('voucher_templates')->insertGetId([
            'name' => $nama, 'claim_slug' => Voucher::slug($nama), 'description' => 'Riwayat Zenwel (nonaktif, hanya penampung kode lama)', 'type' => $tipe, 'kind' => 'personal', 'value' => null,
            'min_amount' => $tipe === 'gift' ? 0 : null, 'max_amount' => $tipe === 'gift' ? ($total ?? 0) : null, 'cs_commission' => 0, 'validity_mode' => 'date', 'valid_until' => $berlaku,
            'all_branches' => 1, 'is_active' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]));
    }

    private function kodeCabang(): string
    {
        return (string) DB::table('branches')->where('id', $this->cabangId)->value('code');
    }

    private function satu(array $r, ?object $akhir): void
    {
        $kode = strtoupper(trim($r['code']));
        $gift = $r['type'] === 'Gift Voucher';
        $nama = $this->nama($r['display']);
        $berlaku = Norm::tanggal($r['expiry']) ?? self::TANPA_EXPIRY;
        $total = $gift ? Norm::uang($r['total']) : null;
        $sisa = $gift ? max(0, Norm::uang($r['remaining'])) : (int) preg_replace('/\D/', '', (string) $r['remaining']);
        $refund = $r['z'] === 'Refunded';
        $status = $refund ? 'cancelled' : ($sisa === 0 ? 'used' : 'active');

        $syarat = null;
        if (! $gift) {
            $syarat = $this->layananDari($nama);
            $syarat === null && $status === 'active' && $this->tambah('voucher_tanpa_layanan', [$nama]);   // hanya yang masih bisa dipakai perlu dibatasi CS
        }
        $terms = json_encode(['type' => $gift ? 'gift' : 'free_treatment', 'value' => $gift ? $total : null, 'max_discount' => null, 'min_transaction' => null, 'branch_ids' => null,
            'services' => $syarat, 'description' => 'Riwayat Zenwel: '.Norm::teks($r['display'])]);
        $sale = $r['invoice'] ? DB::table('sales')->where('invoice_no', 'ZW-'.$this->kodeCabang().'-'.$r['invoice'])->first(['id', 'customer_id']) : null;
        $hp = $sale?->customer_id ? DB::table('customers')->where('id', $sale->customer_id)->value('phone') : null;
        $pakaiSale = $akhir && $akhir->invoice_no ? DB::table('sales')->where('invoice_no', 'ZW-'.$this->kodeCabang().'-'.$akhir->invoice_no)->value('id') : null;
        $pakaiAt = $akhir ? Norm::utc(substr((string) $akhir->redeemtion_time, 0, 10), Norm::jam($akhir->redeemtion_time)) : null;

        $ada = DB::table('voucher_codes')->where('code', $kode)->first(['id', 'status', 'balance', 'uses_left']);
        if ($ada) {
            if ($ada->status !== 'active') {
                $this->tambah('voucher_dilewati');   // sudah dipakai/dibatalkan di POS: jangan dihidupkan lagi

                return;
            }
            $baru = $gift ? min((int) $ada->balance, $sisa) : min((int) $ada->uses_left, $sisa);   // sisa hanya boleh turun
            $st = $refund ? 'cancelled' : ($baru === 0 ? 'used' : 'active');
            DB::table('voucher_codes')->where('id', $ada->id)->update([
                'terms' => $terms, 'expires_on' => $berlaku, 'balance' => $gift ? $baru : null, 'uses_left' => $gift ? null : $baru, 'status' => $st,
                'used_sale_id' => $st === 'used' ? $pakaiSale : null, 'used_at' => $st === 'used' ? $pakaiAt : null, 'updated_at' => now(),
            ]);
            $this->tambah('voucher_diperbarui');

            return;
        }
        $tpl = $this->template($nama, $gift ? 'gift' : 'free_treatment', $total, $berlaku);
        DB::table('voucher_codes')->insert([
            'template_id' => $tpl, 'code' => $kode, 'name' => mb_substr($nama, 0, 255), 'terms' => $terms, 'price' => $r['price'] > 0 ? $r['price'] : ($gift ? (int) $total : 0),
            'balance' => $gift ? $sisa : null, 'uses_left' => $gift ? null : $sisa, 'expires_on' => $berlaku, 'status' => $status, 'source' => $r['price'] > 0 || $gift ? 'sold' : 'free',
            'sale_id' => $sale?->id, 'customer_id' => $sale?->customer_id, 'recipient_name' => mb_substr(Norm::teks($r['customer']), 0, 255) ?: null, 'recipient_phone' => $hp,
            'reason' => 'Riwayat Zenwel: '.$this->cab, 'issued_by' => $this->sistem, 'issued_at' => Norm::utc($r['date']) ?? now(),
            'used_sale_id' => $status === 'used' ? $pakaiSale : null, 'used_at' => $status === 'used' ? $pakaiAt : null,
            'cancelled_by' => $refund ? $this->sistem : null, 'cancelled_at' => $refund ? now() : null, 'cancel_reason' => $refund ? 'Refund di Zenwel' : null,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->tambah('voucher_'.$status);
        $status === 'active' && $this->tambah($gift ? 'voucher_gift_saldo' : 'voucher_sisa_pakai', $sisa);
    }

    // Voucher yang faktur penjualannya tanpa telepon belum punya pemilik: cocokkan lewat nama persis. Pemilik harus jelas:
    // satu pelanggan bernama itu, atau hanya satu yang berasal dari daftar pelanggan Zenwel, atau semuanya pelanggan "dari agenda" tanpa telepon (identik, ambil yang tertua).
    // Nama yang cocok ke beberapa pelanggan berbeda tidak ditebak.
    private function cocokkanNama(): void
    {
        $indeks = [];
        foreach (DB::table('customers')->orderBy('id')->get(['id', 'name', 'phone', 'zenwel_id']) as $c) {
            $indeks[Norm::kunci($c->name)][] = $c;
        }
        $rows = DB::table('voucher_codes')->where('reason', 'Riwayat Zenwel: '.$this->cab)->whereNull('customer_id')->get(['id', 'recipient_name', 'status']);
        foreach ($rows as $v) {
            $m = $indeks[Norm::kunci($v->recipient_name)] ?? [];
            $asli = array_values(array_filter($m, fn ($c) => $c->zenwel_id !== null));
            $pilih = count($m) === 1 ? $m[0] : (count($asli) === 1 ? $asli[0] : (count($m) > 1 && ! $asli && ! array_filter($m, fn ($c) => $c->phone !== null) ? $m[0] : null));
            if ($pilih) {
                DB::table('voucher_codes')->where('id', $v->id)->update(['customer_id' => $pilih->id, 'recipient_phone' => $pilih->phone, 'updated_at' => now()]);
                $this->tambah('voucher_cocok_nama');
            } elseif ($m) {
                $v->status === 'active' && $this->tambah('voucher_nama_ambigu');
            } elseif ($v->status === 'active' && ($nama = Norm::teks($v->recipient_name)) !== '') {
                // pemilik voucher aktif yang tidak ada sebagai pelanggan di mana pun: pelanggan tanpa telepon dari nama (sama dengan agenda/poin), satu per nama
                $id = (int) DB::table('customers')->insertGetId(['name' => $nama, 'branch_id' => $this->cabangId, 'notes' => 'Dibuat dari agenda riwayat Zenwel (tanpa telepon)', 'created_at' => now(), 'updated_at' => now()]);
                $indeks[Norm::kunci($nama)][] = (object) ['id' => $id, 'name' => $nama, 'phone' => null, 'zenwel_id' => null];
                DB::table('voucher_codes')->where('id', $v->id)->update(['customer_id' => $id, 'updated_at' => now()]);
                $this->tambah('voucher_pemilik_dibuat');
            }
        }
        $this->stat['voucher_tanpa_pelanggan'] = DB::table('voucher_codes')->where('reason', 'Riwayat Zenwel: '.$this->cab)->whereNull('customer_id')->where('status', 'active')->count();
    }

    // Pembayaran voucher di faktur Zenwel ditautkan ke kodenya supaya muncul di riwayat pemakaian (Cek voucher, laporan penukaran).
    // Hanya bila faktur itu memakai tepat satu kode dan punya tepat satu pembayaran voucher; selain itu tak bisa dipastikan pasangannya.
    private function tautkanPemakaian(): void
    {
        $kode = DB::table('voucher_codes')->where('reason', 'Riwayat Zenwel: '.$this->cab)->pluck('id', 'code')->all();
        $perFaktur = [];
        foreach (DB::table('raw_voucherredemption')->where('branch', $this->cab)->get(['invoice_no', 'code']) as $r) {
            $perFaktur[$r->invoice_no][strtoupper(trim($r->code))] = true;
        }
        foreach ($perFaktur as $inv => $codes) {
            $sale = DB::table('sales')->where('invoice_no', 'ZW-'.$this->kodeCabang()."-$inv")->value('id');
            $pay = $sale ? DB::table('sale_payments as p')->join('payment_methods as m', 'm.id', '=', 'p.payment_method_id')->where('p.sale_id', $sale)->where('m.type', 'voucher')->pluck('p.id')->all() : [];
            $id = count($codes) === 1 ? ($kode[array_key_first($codes)] ?? null) : null;
            if ($id && count($pay) === 1) {
                DB::table('sale_payments')->where('id', $pay[0])->update(['voucher_code_id' => $id]);
                $this->tambah('voucher_pakai_tertaut');
            } else {
                $this->tambah('voucher_pakai_tak_tertaut');
            }
        }
    }
}
