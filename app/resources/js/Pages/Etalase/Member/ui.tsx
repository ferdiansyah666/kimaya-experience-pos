import { Link, usePage } from '@inertiajs/react';
import { CaretLeft, CaretRight, Check, Copy } from '@phosphor-icons/react';
import { useState, type ReactNode } from 'react';
import Qr from '@/Components/Qr';
import { Modal } from '@/Components/ui';
import { KartuKode, Rincian } from '../KartuVoucher';
import { FotoMember } from '../Layout';
import { rp, tglLokal } from '@/lib/format';

export type Voucher = {
    code: string; name: string; image: string | null; expires_on: string; status: string; state: 'aktif' | 'dipakai' | 'kedaluwarsa';
    segera: boolean; cabang: string[] | null; jenis: string | null; nilai: number | null; durasi: number | null;
    saldo: number | null;   // Gift Voucher: sisa saldo (dipakai bertahap)
    total_pakai: number | null; bulanan: boolean;
    sisa_pakai: number | null;   // voucher layanan multi-pakai: sisa kali pakai
    compliment?: boolean;   // E-Gift Compliment: voucher gratis dari Kimaya
};
export type Halaman = { page: number; perPage: number; total: number; lastPage: number };

export const Avatar = ({ ukuran = 48 }: { nama?: string; ukuran?: number }) => <FotoMember ukuran={ukuran} />;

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

export const labelCabang = (c: string[] | null) => (!c ? 'Semua cabang' : c.length === 1 ? c[0] : `${c.length} cabang`);

// Voucher di daftar member; diklik untuk memperbesar QR-nya. Tulisan besar hanya untuk yang dipakai bertahap: sisa saldo atau sisa kali pakai.
export function TiketSaya({ v, onClick }: { v: Voucher; onClick: () => void }) {
    const status = v.state === 'dipakai' ? (['TERPAKAI', 'abu'] as const) : v.state === 'kedaluwarsa' ? (['KEDALUWARSA', 'abu'] as const)
        : v.segera ? (['SEGERA BERAKHIR', 'warn'] as const) : v.compliment ? (['COMPLIMENT', 'krem'] as const) : null;
    return <KartuKode nama={v.name} image={v.image} cabang={labelCabang(v.cabang)} kode={v.code} abu={v.state !== 'aktif'} chip={status && <Chip nada={status[1]}>{status[0]}</Chip>} onClick={onClick}
        isi={v.saldo !== null ? rp(v.saldo).replace('Rp ', 'Rp') : v.sisa_pakai !== null ? `${v.sisa_pakai}x sisa` : undefined}
        saldo={v.saldo !== null && v.nilai ? (v.saldo / v.nilai) * 100 : undefined} info={`Berlaku s/d ${tglLokal(v.expires_on, true)}`} />;
}

// QR besar untuk discan CS, kode untuk diketik, dan masa berlaku
export const IsiKode = ({ kode, berlaku }: { kode: string; berlaku: string }) => (
    <div className="flex flex-col items-center gap-3 text-center">
        <Qr value={kode} size={220} />
        <div className="flex items-center gap-2"><b className="break-all text-[20px] tracking-[0.04em]">{kode}</b><Salin teks={kode} bentuk="ikon" /></div>
        <p className="text-[13px] text-ink2">Berlaku s/d {berlaku}</p>
    </div>
);

// Popup QR voucher, sama dengan popup QR Member
export const PopupKode = ({ nama, kode, berlaku, aktif = true, rincian, tutup }: { nama: string; kode: string; berlaku: string; aktif?: boolean; rincian?: [string, string][]; tutup: () => void }) => (
    <Modal title={nama} sub={aktif ? 'Tunjukkan QR ini ke CS untuk discan.' : undefined} onClose={tutup}>
        {aktif ? <IsiKode kode={kode} berlaku={berlaku} /> : <p className="text-[14px] text-ink2">Kode {kode} sudah tidak bisa dipakai.</p>}
        {rincian && <div className="mt-3"><Rincian isi={rincian} /></div>}
    </Modal>
);

export const BukaVoucher = ({ v, tutup }: { v: Voucher; tutup: () => void }) => (
    <PopupKode nama={v.name} kode={v.code} berlaku={tglLokal(v.expires_on, true)} aktif={v.state === 'aktif'} tutup={tutup}
        rincian={[['Cabang', v.cabang?.join(', ') ?? 'Semua cabang'], ['Pemakaian', v.saldo !== null ? 'Bertahap sampai saldo habis' : v.sisa_pakai !== null ? `Sisa ${v.sisa_pakai}${v.total_pakai ? ` dari ${v.total_pakai}` : ''}x${v.bulanan ? ', maks 1x per bulan' : ''}` : 'Sekali pakai']]} />
);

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
