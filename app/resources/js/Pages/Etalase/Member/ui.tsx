import { Link, usePage } from '@inertiajs/react';
import { CalendarBlank, CaretLeft, CaretRight, Check, Copy, MapPin, Ticket } from '@phosphor-icons/react';
import { useState, type ReactNode } from 'react';
import { inisial } from '../Layout';
import { rp, tglLokal } from '@/lib/format';

export type Voucher = {
    code: string; name: string; expires_on: string; status: string; state: 'aktif' | 'dipakai' | 'kedaluwarsa';
    segera: boolean; cabang: string[] | null; jenis: string | null; nilai: number | null; durasi: number | null;
    saldo: number | null;   // Gift Voucher: sisa saldo (dipakai bertahap)
    total_pakai: number | null; bulanan: boolean;
    sisa_pakai: number | null;   // voucher layanan multi-pakai: sisa kali pakai
    compliment?: boolean;   // E-Gift Compliment: voucher gratis dari Kimaya
};
export type Halaman = { page: number; perPage: number; total: number; lastPage: number };

export const Avatar = ({ nama, ukuran = 48 }: { nama: string; ukuran?: number }) => (
    <span style={{ width: ukuran, height: ukuran, fontSize: ukuran * 0.34 }} className="grid shrink-0 place-items-center rounded-full border-2 border-white bg-pri-tint font-bold text-pri">{inisial(nama)}</span>
);

const NADA = { pri: 'bg-pri-tint text-pri', krem: 'bg-krem text-pri-dk', ok: 'bg-ok-tint text-ok', bad: 'bg-bad-tint text-bad', warn: 'bg-warn-tint text-warn', abu: 'bg-lembut text-mute ring-1 ring-inset ring-garis' };
export const Chip = ({ nada = 'pri', children, className = '' }: { nada?: keyof typeof NADA; children: ReactNode; className?: string }) => (
    <span className={`inline-flex h-[22px] items-center whitespace-nowrap rounded-full px-2.5 text-[10.5px] font-semibold tracking-[0.02em] ${NADA[nada]} ${className}`}>{children}</span>
);

export const Kartu = ({ children, className = '' }: { children: ReactNode; className?: string }) => <section className={`rounded-3xl bg-white ${className}`}>{children}</section>;

// Pil filter berupa tautan (filter jalan di server) atau tombol (filter di browser)
export function Pil({ aktif, href, onClick, children }: { aktif: boolean; href?: string; onClick?: () => void; children: ReactNode }) {
    const cls = `inline-flex h-[42px] items-center whitespace-nowrap rounded-full px-4 text-[14px] lg:px-5 ${aktif ? 'bg-pri font-semibold text-white' : 'bg-white font-medium text-ink'}`;
    return href ? <Link href={href} preserveScroll className={cls}>{children}</Link> : <button onClick={onClick} className={cls}>{children}</button>;
}

export const IkonTile = ({ children, className = 'bg-pri-tint text-pri', ukuran = 44 }: { children: ReactNode; className?: string; ukuran?: number }) => (
    <span style={{ width: ukuran, height: ukuran }} className={`grid shrink-0 place-items-center rounded-full ${className}`}>{children}</span>
);

// Tombol salin dengan umpan balik "Tersalin" sebentar
export function Salin({ teks, bentuk }: { teks: string; bentuk: 'ikon' | 'pil' }) {
    const [ok, setOk] = useState(false);
    const klik = () => { navigator.clipboard?.writeText(teks); setOk(true); setTimeout(() => setOk(false), 1500); };
    return bentuk === 'ikon'
        ? <button onClick={klik} aria-label={`Salin ${teks}`} className="grid size-8 place-items-center rounded-full bg-lembut text-ink2">{ok ? <Check size={16} /> : <Copy size={16} />}</button>
        : <button onClick={klik} className="inline-flex h-10 items-center gap-2 rounded-full bg-pri-tint px-4 text-[13px] font-semibold text-pri">{ok ? <Check size={18} /> : <Copy size={18} />}{ok ? 'Tersalin' : 'Salin'}</button>;
}

const ringkasRp = (n: number) => (n >= 1_000_000 ? `${+(n / 1_000_000).toFixed(1)}jt` : n >= 1000 ? `${Math.round(n / 1000)}rb` : String(n));
export const labelCabang = (c: string[] | null) => (!c ? 'Semua cabang' : c.length === 1 ? c[0] : `${c.length} cabang`);

// Angka besar di kartu voucher: durasi treatment gratis, atau nilai potongan
function Besar({ v }: { v: Voucher }) {
    if (v.saldo !== null) return <><span className="text-[40px] font-bold leading-none text-pri">{ringkasRp(v.saldo)}</span><span className="ml-1.5 text-[15px] font-semibold text-pri">saldo</span></>;
    if (v.durasi) return <><span className="text-[44px] font-bold leading-none text-pri">{v.durasi}</span><span className="ml-1.5 text-[15px] font-semibold text-pri">menit</span></>;
    if (v.nilai) return <><span className="text-[40px] font-bold leading-none text-pri">{v.jenis === 'percent' ? `${v.nilai}%` : ringkasRp(v.nilai)}</span><span className="ml-1.5 text-[15px] font-semibold text-pri">{v.jenis === 'percent' ? 'diskon' : 'potongan'}</span></>;
    return <Ticket size={44} className="text-pri" />;
}

// Kartu voucher bervisual (Beranda): blok angka, chip berlaku, nama, kode + salin
export function KartuVoucher({ v, className = '' }: { v: Voucher; className?: string }) {
    return (
        <div className={`rounded-[22px] bg-white p-2.5 ${className}`}>
            <div className="relative h-[120px] overflow-hidden rounded-2xl bg-pri-tint p-[18px]">
                <span className="absolute -right-10 -top-10 size-[140px] rounded-full bg-krem/50" />
                <span className="absolute -bottom-12 right-0 size-[90px] rounded-full bg-pri/10" />
                <div className="relative flex items-baseline pt-1"><Besar v={v} /></div>
                <div className="relative mt-3 text-[13px] font-medium text-ink2">{v.compliment ? 'E-Gift Compliment' : v.saldo !== null ? 'Gift Voucher' : v.durasi ? 'Free treatment' : 'Voucher'}</div>
                <Chip nada={v.segera ? 'warn' : 'krem'} className="absolute right-3.5 top-3.5">{v.segera ? 'SEGERA BERAKHIR' : 'AKTIF'}</Chip>
            </div>
            <div className="px-1.5 pb-1 pt-3.5">
                <Chip nada="abu" className="uppercase">Berlaku s/d {tglLokal(v.expires_on, true)}</Chip>
                <div className="mt-3 truncate text-[16px] font-semibold">{v.name}</div>
                <div className="mt-2.5 flex items-center justify-between gap-2 text-[13px] font-medium text-ink2">
                    <span className="flex min-w-0 items-center gap-2"><Ticket size={16} className="shrink-0 text-mute" /><span className="truncate">{v.code}</span></span>
                    <Salin teks={v.code} bentuk="ikon" />
                </div>
            </div>
        </div>
    );
}

const STATUS_TIKET = { aktif: ['AKTIF', 'krem'], dipakai: ['SUDAH DIPAKAI', 'abu'], kedaluwarsa: ['KEDALUWARSA', 'abu'] } as const;

// Kartu tiket (halaman Voucher): sobekan di tengah, kode besar + salin
export function Tiket({ v }: { v: Voucher }) {
    const [label, nada] = v.segera ? (['SEGERA BERAKHIR', 'warn'] as const) : STATUS_TIKET[v.state];
    return (
        <div className={`relative overflow-hidden rounded-3xl bg-white ${v.state !== 'aktif' ? 'opacity-70' : ''}`}>
            <div className="px-[18px] pb-4 pt-[18px]">
                <div className="flex flex-wrap gap-1.5"><Chip nada={nada}>{label}</Chip>{v.compliment && <Chip>E-GIFT COMPLIMENT</Chip>}</div>
                <div className="mt-3 text-[17px] font-semibold">{v.name}</div>
                {v.saldo !== null && <div className="mt-1 text-[14px] font-semibold text-pri">Saldo {rp(v.saldo)}{v.nilai ? ` dari ${rp(v.nilai)}` : ''}</div>}
                {v.sisa_pakai !== null && <div className="mt-1 text-[14px] font-semibold text-pri">Sisa {v.sisa_pakai}{v.total_pakai ? ` dari ${v.total_pakai}` : ''}x pakai{v.bulanan && ', maks 1x per bulan'}</div>}
                <div className="mt-2.5 flex flex-wrap gap-x-5 gap-y-1.5 text-[13px] text-ink2">
                    <span className="flex items-center gap-1.5"><CalendarBlank size={16} className="text-mute" />Berlaku s/d {tglLokal(v.expires_on, true)}</span>
                    <span className="flex items-center gap-1.5"><MapPin size={16} className="text-mute" />{labelCabang(v.cabang)}</span>
                </div>
            </div>
            <div className="relative h-px">
                <span className="absolute -left-3 -top-3 size-6 rounded-full bg-kanvas" /><span className="absolute -right-3 -top-3 size-6 rounded-full bg-kanvas" />
                <div className="mx-[22px] border-t-[1.5px] border-dashed border-garis" />
            </div>
            <div className="flex items-center justify-between gap-3 px-[18px] pb-[18px] pt-4">
                <div className="min-w-0">
                    <div className="text-[10.5px] font-semibold tracking-[0.08em] text-mute">KODE VOUCHER</div>
                    <div className="mt-0.5 truncate text-[20px] font-bold tracking-[0.04em]">{v.code}</div>
                </div>
                {v.state === 'aktif' && <Salin teks={v.code} bentuk="pil" />}
            </div>
        </div>
    );
}

// Paginasi server: tautan ke halaman lain dengan query yang sama (filter ikut terbawa)
export function Paginasi({ h, satuan }: { h: Halaman; satuan: string }) {
    const url = usePage().url;
    const [path, qs = ''] = url.split('?');
    const href = (p: number) => { const q = new URLSearchParams(qs); if (p > 1) q.set('page', String(p)); else q.delete('page'); const s = q.toString(); return s ? `${path}?${s}` : path; };
    if (h.total === 0) return null;
    const dari = (h.page - 1) * h.perPage + 1, sampai = Math.min(h.total, h.page * h.perPage);
    // semua nomor bila sedikit; selain itu halaman pertama, terakhir, dan tetangga halaman aktif
    const nomor = Array.from({ length: h.lastPage }, (_, i) => i + 1).filter((n) => h.lastPage <= 7 || n === 1 || n === h.lastPage || Math.abs(n - h.page) <= 1);
    const tombol = 'grid size-9 place-items-center rounded-full text-[14px] font-medium';
    return (
        <div className="flex flex-col items-center justify-between gap-3 px-2 py-4 sm:flex-row sm:px-6">
            <span className="text-[13px] text-mute">Menampilkan {dari}-{sampai} dari {h.total} {satuan}</span>
            {h.lastPage > 1 && (
                <nav className="flex items-center gap-1" aria-label="Halaman">
                    {h.page > 1 ? <Link href={href(h.page - 1)} preserveScroll aria-label="Sebelumnya" className={`${tombol} border border-garis text-ink2`}><CaretLeft size={20} /></Link> : <span className={`${tombol} border border-garis text-garis`}><CaretLeft size={20} /></span>}
                    {nomor.map((n, i) => (
                        <span key={n} className="flex items-center gap-1">
                            {i > 0 && n - nomor[i - 1] > 1 && <span className="px-1 text-mute">…</span>}
                            <Link href={href(n)} preserveScroll aria-current={n === h.page ? 'page' : undefined} className={`${tombol} ${n === h.page ? 'bg-pri text-white' : 'border border-garis text-ink2'}`}>{n}</Link>
                        </span>
                    ))}
                    {h.page < h.lastPage ? <Link href={href(h.page + 1)} preserveScroll aria-label="Berikutnya" className={`${tombol} border border-garis text-ink2`}><CaretRight size={20} /></Link> : <span className={`${tombol} border border-garis text-garis`}><CaretRight size={20} /></span>}
                </nav>
            )}
        </div>
    );
}

export const Kosong = ({ children }: { children: ReactNode }) => <div className="rounded-3xl bg-white px-5 py-12 text-center text-[14px] text-mute">{children}</div>;

export const JudulHalaman = ({ judul, sub }: { judul: string; sub?: string }) => (
    <div className="mb-5 lg:mb-6"><h1 className="text-[24px] font-semibold leading-tight lg:text-[28px]">{judul}</h1>{sub && <p className="mt-1 text-[13px] text-mute lg:text-[14px]">{sub}</p>}</div>
);

// Label dan warna satu mutasi komisi Circle. Pencairan memakai status pencairannya (diajukan, disetujui, selesai, ditolak), bukan status buku besar.
const LABEL_CAIR: Record<string, [string, keyof typeof NADA]> = { diajukan: ['Diajukan', 'warn'], disetujui: ['Disetujui', 'warn'], selesai: ['Dicairkan', 'abu'], ditolak: ['Ditolak', 'bad'] };
const LABEL_KOMISI: Record<string, [string, keyof typeof NADA]> = { pending: ['Pending', 'warn'], tersedia: ['Tersedia', 'ok'], dibatalkan: ['Dibatalkan', 'bad'] };
export function labelMutasi(r: { type: string; state: string; payout_status: string | null }): [string, keyof typeof NADA] {
    if (r.type === 'cairkan') return LABEL_CAIR[r.payout_status ?? 'diajukan'] ?? LABEL_CAIR.diajukan;
    if (r.type === 'koreksi') return ['Koreksi', 'abu'];
    return LABEL_KOMISI[r.state] ?? LABEL_KOMISI.tersedia;
}
