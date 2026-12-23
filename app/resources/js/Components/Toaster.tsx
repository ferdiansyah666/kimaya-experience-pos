import { router } from '@inertiajs/react';
import { useEffect, useState } from 'react';

type Jenis = 'ok' | 'gagal';
type Isi = { id: number; teks: string; jenis: Jenis };

let urut = 0;
let tampilkan: (t: Isi) => void = () => {};

// Notifikasi di pojok kanan atas, bisa dipanggil dari halaman mana pun: toast('Tersimpan') atau toast('Kode tidak ditemukan', 'gagal').
export const toast = (teks: string, jenis: Jenis = 'ok') => tampilkan({ id: ++urut, teks, jenis });

// Teks bawaan untuk aksi staf yang berhasil; server bisa mengganti lewat ->with('pesan', '...'). null = tanpa notifikasi.
const berhasil = (method: string, path: string): string | null => {
    if (/^\/etalase|^\/(masuk|keluar|member|pesan|pesanan|keranjang|circle)\b|\/(wa|follow-wa)$|^\/kasir\/cabang$/.test(path)) return null;
    if (path === '/kasir/bayar') return 'Pembayaran berhasil.';
    if (method === 'delete') return 'Berhasil dihapus.';
    return path.endsWith('/batal') ? 'Berhasil dibatalkan.' : 'Berhasil disimpan.';
};

const HTTP: Record<number, string> = {
    403: 'Akun Anda tidak punya akses untuk aksi ini.',
    404: 'Data tidak ditemukan, mungkin sudah dihapus. Muat ulang halaman.',
    413: 'File terlalu besar. Pilih file yang lebih kecil.',
    419: 'Sesi sudah habis. Muat ulang halaman, lalu coba lagi.',
    429: 'Terlalu banyak percobaan. Tunggu sebentar, lalu coba lagi.',
};

// Dipasang sekali di app.tsx. Mendengar semua permintaan Inertia: gagal validasi, ditolak server, koneksi putus, dan berhasil simpan.
export default function Toaster() {
    const [daftar, setDaftar] = useState<Isi[]>([]);
    const tutup = (id: number) => setDaftar((d) => d.filter((t) => t.id !== id));

    useEffect(() => {
        tampilkan = (t) => {
            setDaftar((d) => [...d.filter((x) => x.teks !== t.teks && !(t.jenis === 'ok' && x.jenis === 'gagal')), t].slice(-4));   // pesan yang sama tidak menumpuk; berhasil = pesan gagal sebelumnya hilang
            setTimeout(() => tutup(t.id), t.jenis === 'gagal' ? 8000 : 4000);
        };
        let aksi: { method: string; path: string } | null = null;   // permintaan ubah data yang sedang berjalan
        const lepas = [
            router.on('start', (e) => {
                const v = e.detail.visit;
                if (v.method !== 'get') aksi = { method: v.method, path: v.url.pathname };
            }),
            router.on('error', (e) => {
                aksi = null;
                const pesan = [...new Set(Object.values(e.detail.errors).map(String))];
                if (pesan.length) toast(pesan.length > 1 ? `${pesan[0]} (dan ${pesan.length - 1} isian lain perlu diperbaiki)` : pesan[0], 'gagal');
            }),
            router.on('success', (e) => {
                const a = aksi;
                aksi = null;
                const teks = (a && (e.detail.page.props.pesan as string | null)) || (a && berhasil(a.method, a.path));
                if (teks) toast(teks);
            }),
            router.on('httpException', (e) => {
                aksi = null;
                const kode = e.detail.response.status;
                toast(HTTP[kode] ?? `Server gagal memproses (kode ${kode}). Coba lagi, atau hubungi Admin bila terus terjadi.`, 'gagal');
                if (!import.meta.env.DEV) e.preventDefault();   // tanpa jendela error mentah; saat pengembangan tetap tampil
            }),
            router.on('networkError', () => {
                aksi = null;
                toast('Koneksi terputus. Periksa internet, lalu cek apakah data sudah tersimpan sebelum mengulang.', 'gagal');
            }),
        ];
        return () => { lepas.forEach((f) => f()); tampilkan = () => {}; };
    }, []);

    return (
        <div className="pointer-events-none fixed right-4 top-4 z-[100] flex w-[min(380px,calc(100vw-2rem))] flex-col gap-2">
            {daftar.map((t) => (
                <div key={t.id} role={t.jenis === 'gagal' ? 'alert' : 'status'} className={`toast-masuk pointer-events-auto flex items-start gap-3 rounded-2xl p-4 text-[14px] text-white shadow-lg ${t.jenis === 'gagal' ? 'bg-[#C0352A]' : 'bg-[#1F7A4F]'}`}>
                    <span className="min-w-0 flex-1 break-words">{t.teks}</span>
                    <button onClick={() => tutup(t.id)} className="shrink-0 text-[13px] font-semibold underline-offset-2 hover:underline">Tutup</button>
                </div>
            ))}
        </div>
    );
}
