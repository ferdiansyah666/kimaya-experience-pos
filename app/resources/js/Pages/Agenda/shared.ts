import { router } from '@inertiajs/react';
import type { CabangOpt } from '@/Components/CabangScope';

export type Terapis = { id: number; name: string; aktif: boolean; tipe: 'kerja' | 'libur' | 'cuti'; alasan: string | null; mulai: number | null; selesai: number | null };
export type Blok = { id: number; agenda: number; terapis: number; status: Status; customer: string; layanan: string; bayar: boolean; dibayar: boolean; s: number; e: number };
export type Baris = { id: number; ids: number[]; customer: string; jam: string; layanan: string; terapis: string; total: number; wa?: string | null; jenis?: 'konfirmasi' | 'pengingat'; terkirim?: string | null };
export type Status = 'booked' | 'arrived' | 'in_progress' | 'done' | 'cancelled' | 'no_show';
export type Detail = {
    id: number; number: string; tgl: string; status: Status; source: string; notes: string | null; total: number; bayar: boolean; dibayar: boolean; faktur: { id: number; invoice_no: string } | null; alasan: string | null;
    customer: { id: number; name: string; phone: string | null; member: boolean; member_id: string | null; gender: 'F' | 'M' | null; birth_date: string | null; email: string | null; address: string | null; notes: string | null; kunjungan: number };
    // package_id: isi paket ini (tidak bisa diedit/dihapus satuan, hanya bersama seluruh isi paketnya); null = layanan biasa
    // tambahan = id terapis tambahan (treatment 2+ terapis); terapis = nama semua terapis, utama dulu
    items: { id: number; variant_id: number; therapist_id: number; tambahan: number[]; bahan: number[]; pilihan: GrupBahan[]; service: string; durasi: number; terapis: string; price: number; package_id: number | null; paket_nama: string | null; jam: string; mulai: string; selesai: string; bentrok: string[]; opsi: string[] }[];
    logs: { status: Status; jam: string; oleh: string | null }[];
    wa: string | null; waJenis: 'konfirmasi' | 'pengingat';
};
// Kelompok bahan pilihan (Bahan 1, Bahan 2, ...): hanya kelompok 2+ produk, wajib dipilih satu per kelompok sebelum Mulai dikerjakan
export type GrupBahan = { group: number; items: { id: number; name: string }[] };
export type Varian = { id: number; service: string; variant: string; durasi: number; harga: number; pilihan: GrupBahan[] };
// bahan terpilih disimpan sebagai daftar product_id (string); nilai satu kelompok = id di daftar yang termasuk kelompok itu
export const bahanDi = (bahan: string[], g: GrupBahan) => bahan.find((id) => g.items.some((p) => String(p.id) === id)) ?? '';
export const setBahanDi = (bahan: string[], g: GrupBahan, v: string) => [...bahan.filter((id) => !g.items.some((p) => String(p.id) === id)), ...(v ? [v] : [])];
export const bahanLengkap = (bahan: string[], pilihan: GrupBahan[]) => pilihan.every((g) => bahanDi(bahan, g));
export type Paket = { id: number; name: string; items: { id: number; variant_id: number; product_id: number | null; price: number }[] };
export type FormData = {
    variants: Varian[]; terapis: { id: number; name: string }[]; paket: Paket[];
    customer: { id: number; name: string; phone: string | null; member: number | boolean; zenwel_visits: number } | null;
};
export type Props = {
    branches: CabangOpt[]; cabang: number; cabangNama: string; tgl: string; today: string;
    terapis: Terapis[]; blok: Blok[]; rentang: { dari: number; sampai: number }; jumlah: number;
    belumBayar: Baris[]; besok: { tgl: string; rows: Baris[] }; selected: Detail | null; form: FormData | null;
};

// Warna per status: latar blok, garis kiri, teks jam, dan nada Badge
export const ST: Record<Status, { label: string; bg: string; bar: string; fg: string; tone: 'gold' | 'blue' | 'purple' | 'green' | 'red' }> = {
    booked: { label: 'Dipesan', bg: '#FFF4D6', bar: '#F5B731', fg: '#B7791F', tone: 'gold' },
    arrived: { label: 'Hadir', bg: '#E6EEFD', bar: '#2563EB', fg: '#2563EB', tone: 'blue' },
    in_progress: { label: 'Dikerjakan', bg: '#EFEAFB', bar: '#7C5CDB', fg: '#7C5CDB', tone: 'purple' },
    done: { label: 'Selesai', bg: '#E3F6EC', bar: '#2EAE74', fg: '#2EAE74', tone: 'green' },
    cancelled: { label: 'Batal', bg: '#FDE8E6', bar: '#E5483B', fg: '#E5483B', tone: 'red' },
    no_show: { label: 'Tidak datang', bg: '#FDE8E6', bar: '#E5483B', fg: '#E5483B', tone: 'red' },
};

export const SUMBER = [['walk_in', 'Walk-in'], ['phone', 'Telepon'], ['wa', 'WhatsApp'], ['other', 'Lainnya']] as const;
export const STATUS_TERAPIS: Record<string, string> = { tersedia: 'tersedia', sibuk: 'bentrok', libur: 'libur', cuti: 'cuti', luar_jam: 'di luar jam kerja' };

// 615 -> "10.15"
export const jamStr = (m: number) => `${String(Math.floor(m / 60)).padStart(2, '0')}.${String(m % 60).padStart(2, '0')}`;

// "Selasa, 24 Nov 2026" dari 'Y-m-d' (WIB)
export const tglPanjang = (ymd: string) => new Date(`${ymd}T00:00:00+07:00`).toLocaleDateString('id-ID', { timeZone: 'Asia/Jakarta', weekday: 'long', day: 'numeric', month: 'short', year: 'numeric' });

export const durasiStr = (menit: number) => {
    const h = Math.floor(menit / 60), m = menit % 60;
    return [h ? `${h} jam` : '', m ? `${m} menit` : ''].filter(Boolean).join(' ') || '0 menit';
};

// Ubah query halaman (tanggal, cabang, buka detail) tanpa memuat ulang seluruh halaman; null = hapus kunci
export const nav = (patch: Record<string, string | null>) => {
    const q: Record<string, string> = Object.fromEntries(new URLSearchParams(window.location.search));
    for (const [k, v] of Object.entries(patch)) v === null ? delete q[k] : (q[k] = v);
    router.get(window.location.pathname, q, { preserveState: true, preserveScroll: true, replace: true });
};
