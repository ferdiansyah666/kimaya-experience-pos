import { Link, usePage } from '@inertiajs/react';
import { useState, type ReactNode } from 'react';
import type { CabangOpt } from '@/Components/CabangScope';
import { shortName } from '@/Components/CabangScope';
import { visit } from '@/Components/Filter';
import { Icon } from '@/Components/ui';
import AppLayout from '@/Layouts/AppLayout';
import { tglHari, tglLokal } from '@/lib/format';

// Judul Analitik + tab Laporan / Settlement (desain 07 dan 07b)
export function AnalitikLayout({ sub, action, children }: { sub: ReactNode; action?: ReactNode; children: ReactNode }) {
    const path = usePage().url.split('?')[0];
    const tabs = [['/analitik', 'Laporan'], ['/analitik/settlement', 'Settlement']];

    return (
        <AppLayout title="Analitik" subtitle={sub} action={action}>
            <div className="mb-5 inline-flex rounded-full bg-white p-1 max-w-full overflow-x-auto *:shrink-0 *:whitespace-nowrap">
                {tabs.map(([href, label]) => {
                    const on = href === '/analitik' ? !path.startsWith('/analitik/settlement') : path.startsWith(href);
                    return <Link key={href} href={href} className={`rounded-full px-8 py-2 text-[14px] ${on ? 'bg-pri font-semibold text-white' : 'font-medium text-[#5F5F5F]'}`}>{label}</Link>;
                })}
            </div>
            {children}
        </AppLayout>
    );
}

// ---- Komponen header & kartu yang sama di Beranda, Analitik, dan semua laporan (desain 01, 07)

export const TONE = { pri: 'bg-pri', green: 'bg-[#2EAE74]', gold: 'bg-[#F5B731]', red: 'bg-[#E5483B]', purple: 'bg-[#7C5CDB]' } as const;
export type Tone = keyof typeof TONE;

// Kartu ringkasan: lingkaran ikon berwarna di kiri, label, nilai besar, keterangan kecil
export function KpiCard({ label, value, sub, icon, tone }: { label: string; value: string; sub?: ReactNode; icon: string; tone: Tone }) {
    return (
        <div className="flex items-center gap-4 rounded-3xl bg-white p-5">
            <span className={`grid size-12 shrink-0 place-items-center rounded-full text-white ${TONE[tone]}`}><Icon name={icon} className="size-6" /></span>
            <div className="min-w-0"><div className="text-[13px] text-[#5F5F5F]">{label}</div><div className="truncate text-[22px] font-semibold leading-tight">{value}</div><div className="truncate text-[11px] text-[#8C8C8C]">{sub}</div></div>
        </div>
    );
}

const pill = 'relative flex h-12 items-center gap-3 rounded-full bg-white pl-4 pr-3 text-[14px] font-medium';

// Pilihan cabang berbentuk pill dengan ikon toko; tidak tampil kalau hanya ada satu cabang (CS)
export function SelectPill({ icon, value, onChange, children, className = '' }: { icon: string; value: string | number; onChange: (v: string) => void; children: ReactNode; className?: string }) {
    return (
        <label className={`${pill} ${className}`}>
            <span className="text-pri"><Icon name={icon} /></span>
            <select value={value} onChange={(e) => onChange(e.target.value)} className="cursor-pointer appearance-none bg-transparent pr-1 outline-none">{children}</select>
            <span className="pointer-events-none text-[#5F5F5F]"><Icon name="caret" /></span>
        </label>
    );
}

export function CabangPill({ branches, cabang, semua = true, onChange, className }: { branches: CabangOpt[]; cabang: number | null; semua?: boolean; onChange?: (v: string) => void; className?: string }) {
    if (branches.length < 2) return null;
    return (
        <SelectPill icon="store" className={className} value={cabang ?? ''} onChange={onChange ?? ((v) => visit({ cabang: v || '0' }))}>
            {semua && <option value="">Semua cabang</option>}{branches.map((b) => <option key={b.id} value={b.id}>{shortName(b.name)}</option>)}
        </SelectPill>
    );
}

// "1 - 24 Nov 2026", "28 Okt - 24 Nov 2026", atau "24 Nov 2026"
export const rentangLabel = (dari: string, sampai: string) => {
    if (dari === sampai) return tglLokal(sampai, true);
    const sama = dari.slice(0, 7) === sampai.slice(0, 7);
    return `${sama ? Number(dari.slice(8)) : tglLokal(dari, dari.slice(0, 4) !== sampai.slice(0, 4))} - ${tglLokal(sampai, true)}`;
};

// Jalan pintas "Bulan ini" (tgl 1 s.d. hari ini) dan "Bulan lalu" (tgl 1 s.d. akhir bulan lalu), tanggal WIB.
// Tombol menyala bila rentang yang sedang tampil sama persis.
export function BulanPills({ dari, sampai }: { dari: string; sampai: string }) {
    const hari = new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Jakarta' }).format(new Date());
    const [y, m] = hari.split('-').map(Number);
    const tgl = (t: number) => new Date(t).toISOString().slice(0, 10);
    const pilihan: [string, string, string][] = [
        ['Bulan ini', `${hari.slice(0, 8)}01`, hari],
        ['Bulan lalu', tgl(Date.UTC(y, m - 2, 1)), tgl(Date.UTC(y, m - 1, 0))],
    ];
    return (
        <>
            {pilihan.map(([label, d, s]) => (
                <button key={label} type="button" onClick={() => visit({ hari: null, dari: d, sampai: s })} className={`h-12 whitespace-nowrap rounded-full px-5 text-[14px] font-medium ${dari === d && sampai === s ? 'bg-pri text-white' : 'bg-white'}`}>{label}</button>
            ))}
        </>
    );
}

// Pill rentang tanggal: klik membuka dua isian tanggal
export function RentangPill({ dari, sampai }: { dari: string; sampai: string }) {
    const [buka, setBuka] = useState(false);
    return (
        <>
        <BulanPills dari={dari} sampai={sampai} />
        <div className="relative">
            <button type="button" onClick={() => setBuka(!buka)} className={`${pill} min-w-[210px]`}>
                <span className="text-pri"><Icon name="agenda" /></span><span className="flex-1 text-left">{rentangLabel(dari, sampai)}</span><span className="text-[#5F5F5F]"><Icon name="caret" /></span>
            </button>
            {buka && (
                <div className="absolute right-0 top-14 z-20 flex items-center gap-2 rounded-2xl bg-white p-3 shadow-lg ring-1 ring-black/5">
                    <input type="date" value={dari} max={sampai} onChange={(e) => e.target.value && visit({ dari: e.target.value })} className="h-10 rounded-xl border border-[#E4E4E4] px-3 text-[13px] outline-none" />
                    <span className="text-[#8C8C8C]">s.d.</span>
                    <input type="date" value={sampai} min={dari} onChange={(e) => e.target.value && visit({ sampai: e.target.value })} className="h-10 rounded-xl border border-[#E4E4E4] px-3 text-[13px] outline-none" />
                </div>
            )}
        </div>
        </>
    );
}

// Pill satu tanggal ("Selasa, 24 Nov 2026"); input tanggal asli transparan di atasnya
export function HariPill({ tgl }: { tgl: string }) {
    return (
        <label className={`${pill} min-w-[250px] cursor-pointer`}>
            <span className="text-pri"><Icon name="agenda" /></span><span className="flex-1">{tglHari(tgl)}</span><span className="text-[#5F5F5F]"><Icon name="caret" /></span>
            <input type="date" value={tgl} onChange={(e) => e.target.value && visit({ tgl: e.target.value })} onClick={(e) => e.currentTarget.showPicker?.()} className="absolute inset-0 cursor-pointer opacity-0" />
        </label>
    );
}

export const EksporBtn = ({ href }: { href: string }) => (
    <a href={href} className="flex h-12 items-center gap-2 rounded-full border-[1.5px] border-pri bg-white px-6 text-[14px] font-semibold text-pri"><Icon name="download" />Ekspor CSV</a>
);

// Metode tipe voucher di settlement tampil sebagai "Voucher Redemption" (sama dengan struk Kimaya Reserve)
export const namaMetode = (m: { name: string; type: string }) => (m.type === 'voucher' ? 'Voucher Redemption' : m.name);
// "+Rp 1.000", "-Rp 10.000", atau "Pas" bila nol
export const selisihTeks = (n: number, rpFn: (v: number) => string) => (n === 0 ? 'Pas' : `${n < 0 ? '-' : '+'}${rpFn(Math.abs(n))}`);
