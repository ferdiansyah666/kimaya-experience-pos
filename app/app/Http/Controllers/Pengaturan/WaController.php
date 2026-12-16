<?php

namespace App\Http\Controllers\Pengaturan;

use App\Http\Controllers\Controller;
use App\Support\Setting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

// Teks pesan WhatsApp manual (tombol "Kirim WA" membuka wa.me dengan pesan ini). Placeholder per template = daftar `vars`.
class WaController extends Controller
{
    public const TEMPLATES = [
        'konfirmasi' => ['label' => 'Konfirmasi reservasi', 'sub' => 'Setelah agenda disimpan', 'vars' => ['nama', 'cabang', 'tanggal', 'jam', 'layanan', 'terapis']],
        'pengingat' => ['label' => 'Pengingat H-1', 'sub' => 'Daftar "Reservasi besok"', 'vars' => ['nama', 'cabang', 'tanggal', 'jam', 'layanan', 'terapis']],
        'voucher' => ['label' => 'Kode voucher', 'sub' => 'Dari struk penjualan voucher', 'vars' => ['nama', 'kode', 'berlaku', 'cabang']],
        'ulang_tahun' => ['label' => 'Ulang tahun member', 'sub' => 'Kartu "Ulang tahun hari ini" di Beranda', 'vars' => ['nama', 'cabang', 'treatment', 'berlaku']],
    ];

    // Contoh isian untuk pratinjau; nanti diganti data agenda terakhir bila sudah ada.
    private const SAMPLE = ['nama' => 'Rina Wijaya', 'tanggal' => 'Kam, 26 Nov 2026', 'jam' => '14.00', 'layanan' => 'Balinese Massage 90 menit', 'terapis' => 'Laila', 'kode' => 'KEV-7H2K-9PQM', 'berlaku' => '18 Feb 2027', 'treatment' => 'Balinese Massage 60 menit'];

    public function index()
    {
        $wa = Setting::get('wa');
        $templates = [];
        foreach (self::TEMPLATES as $key => $t) {
            $templates[] = ['key' => $key, ...$t, 'text' => $wa[$key]];
        }

        return Inertia::render('Pengaturan/Wa', [
            'templates' => $templates,
            'sample' => [...self::SAMPLE, 'cabang' => DB::table('branches')->orderBy('name')->value('name') ?? 'Kimaya Experience'],
            'updated' => ['at' => $wa['updated_at'], 'by' => $wa['updated_by']],
        ]);
    }

    public function update(Request $request)
    {
        $d = $request->validate(array_fill_keys(array_keys(self::TEMPLATES), 'required|string|min:10|max:1000'));

        // placeholder salah ketik (mis. {Nama}) ditolak, supaya tidak terkirim mentah ke customer
        foreach (self::TEMPLATES as $key => $t) {
            preg_match_all('/\{([^{}]*)\}/', $d[$key], $m);
            if ($salah = array_diff(array_unique($m[1]), $t['vars'])) {
                throw ValidationException::withMessages([$key => 'Placeholder tidak dikenal: {'.implode('}, {', $salah).'}']);
            }
        }

        Setting::put('wa', [...$d, 'updated_at' => gmdate('Y-m-d H:i:s'), 'updated_by' => $request->user()->name]);

        return back();
    }
}
