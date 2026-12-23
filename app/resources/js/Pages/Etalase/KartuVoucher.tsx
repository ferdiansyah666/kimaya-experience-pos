import { Link } from '@inertiajs/react';
import { Lock } from '@phosphor-icons/react';
import type { ReactNode } from 'react';
import Qr from '@/Components/Qr';
import { rp } from '@/lib/format';
import { useBase } from './Layout';

// Bentuk voucher sesuai Hi-Fi (docs/member-app/hifi). Takik kupon ada di app.css (.kupon-*).
const rpRapat = (n: number) => rp(n).replace('Rp ', 'Rp');

// Kupon besar: detail voucher, halaman klaim, kode milik member. children = bagian bawah garis sobek.
export function Kupon({ isi, judul, rincian = [], image, children, className = '' }: { isi: string; judul: string; rincian?: [string, string][]; image?: string | null; children: ReactNode; className?: string }) {
    return (
        <article className={`flex w-full flex-col text-ink drop-shadow-[0_8px_24px_rgba(0,0,0,0.16)] ${className}`}>
            <div className="kupon-a bg-white p-6 lg:p-7">
                {image && <img src={image} alt="" className="mb-6 aspect-[16/9] w-full rounded-2xl object-cover" />}
                <div className="flex items-start justify-between gap-4">
                    <img src="/images/kimaya-logo.png" alt="Kimaya Experience" className="h-10 w-auto" />
                    <div className="text-right"><p className="text-[24px] font-bold leading-tight">{isi}</p><p className="text-[13px] text-mute">Kimaya Experience</p></div>
                </div>
                <h2 className="mt-6 text-[18px] font-semibold leading-snug">{judul}</h2>
                <dl className="mt-4 text-[14px]">
                    {rincian.map(([k, v]) => <div key={k} className="flex justify-between gap-4 border-t border-garis py-3"><dt className="shrink-0 text-mute">{k}</dt><dd className="text-right font-semibold">{v}</dd></div>)}
                </dl>
            </div>
            <div className="kupon-b relative flex flex-1 flex-col justify-center bg-white p-6 lg:p-7">
                <span aria-hidden className="absolute inset-x-[26px] -top-px border-t-2 border-dashed border-garis" />
                {children}
            </div>
        </article>
    );
}

// QR samar bergembok: kodenya belum ada
export const Terkunci = ({ judul, sub }: { judul: string; sub?: string }) => (
    <div className="flex flex-col items-center gap-3 text-center">
        <div aria-hidden className="relative">
            <Qr value="kimayaexperience" size={160} className="opacity-10" />
            <span className="absolute inset-0 m-auto grid size-11 place-items-center rounded-full bg-white text-pri ring-1 ring-garis"><Lock size={20} /></span>
        </div>
        <p className="text-[15px] font-semibold">{judul}</p>
        {sub && <p className="text-[13px] text-mute">{sub}</p>}
    </div>
);

// Kupon daftar: logo di kiri, isi di kanan
export function KuponKecil({ besar, nama, info, kode, chip, saldo, redup, onClick }: { besar: string; nama?: string; info: string; kode: string; chip?: ReactNode; saldo?: number; redup?: boolean; onClick: () => void }) {
    return (
        <div className="kupon-bingkai h-full">
            <button onClick={onClick} aria-label={`Buka kode ${nama ?? besar}`} className={`kupon-kecil grid h-full min-h-[116px] w-full grid-cols-[84px_minmax(0,1fr)] bg-white text-left transition hover:bg-lembut ${redup ? 'opacity-70' : ''}`}>
                <img src="/images/kimaya-mark.png" alt="" className="m-auto size-[52px] rounded-full object-cover" />
                <span className="my-3.5 flex min-w-0 flex-col justify-center gap-0.5 border-l-2 border-dashed border-garis pl-4 pr-5">
                    <span className="flex flex-wrap items-start justify-between gap-x-2 gap-y-1"><span className="text-[20px] font-bold leading-tight tracking-[-0.01em]">{besar}</span>{chip}</span>
                    {nama && <span className="text-[14px] font-medium leading-snug text-ink2">{nama}</span>}
                    {saldo !== undefined && <span className="my-1 block h-1.5 overflow-hidden rounded-full bg-garis"><span className="block h-full rounded-full bg-pri" style={{ width: `${saldo}%` }} /></span>}
                    <span className="mt-1.5 text-[12px] text-mute">{info}</span>
                    <span className="break-all text-[12px] font-bold tracking-[0.04em] text-pri">{kode}</span>
                </span>
            </button>
        </div>
    );
}

export type Produk = { id: string; name: string; category: string | null; image: string | null; harga: number; normal: number | null; isi: string; masa: string; habis: boolean; circle_diskon: number };

// Persen hemat dibulatkan ke bawah, hanya bila ada harga coret
export const hemat = (normal: number | null, jual: number) => (normal && normal > jual ? Math.floor(((normal - jual) / normal) * 100) : 0);

// Kartu katalog. Tanpa foto dari Admin: foto interior Kimaya (sudut berbeda per voucher) dengan isi vouchernya.
export function KartuProduk({ p, cabang }: { p: Produk; cabang: string }) {
    const base = useBase();
    // Diskon Circle: harga turun sebesar potongan, harga lama jadi coret, lencana menunjukkan potongannya
    const cd = p.circle_diskon;
    const harga = p.harga - cd;
    const coret = cd > 0 ? p.harga : p.normal;
    const off = hemat(p.normal, p.harga);
    const lencana = p.habis ? 'Habis' : cd > 0 ? `Diskon KOL ${rpRapat(cd)}` : off > 0 ? `Hemat ${off}%` : '';
    return (
        <Link href={`${base}/produk/${p.id}?c=${cabang}`} className={`group flex flex-col ${p.habis ? 'opacity-60' : ''}`}>
            <div className="relative aspect-[4/5] overflow-hidden rounded-3xl bg-krem">
                <img src={p.image ?? '/images/Hero_Image_Kimaya.webp'} alt="" loading="lazy" style={p.image ? undefined : { objectPosition: `50% ${(Number(p.id.slice(1)) * 37) % 100}%` }} className="size-full object-cover transition duration-300 group-hover:scale-[1.04]" />
                {!p.image && <span className="absolute inset-x-0 bottom-0 bg-gradient-to-t from-pri-dk via-pri-dk/60 to-transparent px-4 pb-4 pt-16 text-[20px] font-bold leading-tight text-white lg:text-[24px]">{p.isi}</span>}
                {lencana && <span className={`absolute left-3 top-3 inline-flex min-h-8 items-center rounded-full bg-white px-3.5 text-[13px] font-bold ${p.habis ? 'text-bad' : ''}`}>{lencana}</span>}
            </div>
            <h3 className="mt-3 text-[16px] font-semibold leading-snug lg:text-[17px]">{p.name}</h3>
            {p.category && <p className="mt-0.5 text-[14px] text-mute">{p.category}</p>}
            <p className="mt-auto flex flex-wrap items-baseline gap-x-2 pt-2"><b className="text-[17px]">{rpRapat(harga)}</b>{coret && coret > harga ? <s className="text-[14px] text-mute">{rpRapat(coret)}</s> : null}</p>
        </Link>
    );
}
