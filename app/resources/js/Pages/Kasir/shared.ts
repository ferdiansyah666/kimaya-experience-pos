import type { VoucherMilik } from '@/Components/VoucherMilik';
import { num } from '@/lib/format';

export type Varian = { id: number; durasi: number; price: number; pilihan: { id: number; name: string; stok: number; unit: string }[] };   // pilihan = bahan pilihan layanan ini (dipilih di Agenda, bukan di kasir)
export type Layanan = { id: number; name: string; kategori: string; variants: Varian[] };
export type Produk = { id: number; name: string; sku: string; price: number; unit: string; stok: number };
export type Metode = { id: number; name: string; type: 'cash' | 'qris' | 'edc' | 'transfer' | 'point' };
export type Diskon = { id: number; name: string; type: 'percent' | 'nominal'; value: number };
export type Cust = { id: number; name: string; phone: string | null; memberId: string | null; points: number; lengkap: boolean; birthday: { variantId: number; treatment: string | null; until: string; claimed: boolean } | null; vouchers: VoucherMilik[] };

// Diskon satu baris (atau transaksi) persis seperti yang dikirim ke server
export type Disc = { kind: 'none' | 'member' | 'birthday' | 'preset' | 'manual'; type_id?: number; mode?: 'percent' | 'nominal'; value?: number; reason?: string };
export type Line = {
    key: string; type: 'service' | 'product' | 'membership' | 'voucher'; service?: Layanan; variant_id?: number; product_id?: number; voucher_id?: number; name: string;
    qty: number; therapist_id: number | null; options: { product_id: number; label: string }[]; discount: Disc;
    amount?: string;   // nominal Gift Voucher yang diketik kasir
    reason?: string;   // alasan E-Gift Compliment (wajib)
    package_item_id?: number; paket?: { key: string; name: string };   // isi paket: harga dari paket, durasi & diskon terkunci, dihapus sepaket
    tambahan?: number[];   // terapis tambahan (treatment 2+ terapis), 0 = baris yang belum dipilih
};
export type Paket = { id: number; name: string; items: { id: number; variant_id: number; product_id: number | null; price: number }[] };
export type VoucherJual = { id: number; pakai: string; name: string; type: 'nominal' | 'percent' | 'free_treatment' | 'gift'; value: number | null; max_discount: number | null; compliment: boolean; price: number; min: number | null; max: number | null; normal: number | null; sisa: number | null; layanan: string; masa: string };
export type VoucherInfo = { id: number | null; max_uses: number | null; code: string; name: string | null; type: VoucherJual['type'] | null; value: number | null; expires_on: string | null; amount: number; hangus: number; balance: number | null; uses_left: number | null; paket: string | null; error: string | null };
export type Tip = { key: string; therapist_id: string; amount: string };
export type Bayar = { key: string; method_id: number; type: Metode['type']; name: string; amount: string; tendered: string };

export type Hasil = {
    lines: { type: string; name: string; qty: number; price: number; gross: number; discount: number; kind: string; net: number }[];
    subtotal: number; discount_total: number; service_percent: number; service_total: number; tax_percent: number; tax_total: number; price_mode: 'exclusive' | 'inclusive';
    grand_total: number; tips: { therapist_id: number; name: string; amount: number }[]; tip_total: number; paid: number; remaining: number; change: number; points_earned: number; points_used: number; member: boolean; vouchers: VoucherInfo[]; problems: string[];
};

export type Props = {
    cabang: { id: number; code: string; name: string } | null;   // null = Admin belum memilih cabang
    branches: { id: number; name: string }[];   // pilihan cabang untuk Admin; kosong untuk CS
    layanan: Layanan[]; paket: Paket[]; produk: Produk[]; terapis: { id: number; name: string }[]; cs: { id: number; name: string; bertugas: boolean }[]; metode: Metode[]; diskon: Diskon[];
    member: { price: number; percent: number; birthdayVariant: number | null; varian: number[] };
    poin: { enabled: boolean; redeem_step: number; redeem_value: number };
    voucher: VoucherJual[]; metodeVoucher: number | null;
    prefill: { customer_id: number; appointment_id: number | null; items: { variant_id: number; package_item_id: number | null; therapist_id: number; tambahan: number[]; options: { product_id: number }[] }[] } | null;
};

export const digit = (s: string) => s.replace(/\D/g, '').replace(/^0+(?=\d)/, '');
export const uang = (s: string) => (s ? num(Number(s)) : '');

// "09.02" (WIB) dari waktu UTC DB
export const jamWib = (utc: string) => new Date(utc.replace(' ', 'T') + 'Z').toLocaleTimeString('id-ID', { timeZone: 'Asia/Jakarta', hour: '2-digit', minute: '2-digit', hour12: false }).replace(':', '.');

// POST JSON (pratinjau hitung) dengan token CSRF dari cookie XSRF-TOKEN
export const postJson = (url: string, body: unknown) => {
    const t = document.cookie.split('; ').find((c) => c.startsWith('XSRF-TOKEN='))?.slice(11) ?? '';
    return fetch(url, { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-XSRF-TOKEN': decodeURIComponent(t) }, body: JSON.stringify(body) });
};

export const pesanPertama = (errors: Record<string, string | string[]>) => {
    const v = Object.values(errors)[0];

    return Array.isArray(v) ? v[0] : v;
};
