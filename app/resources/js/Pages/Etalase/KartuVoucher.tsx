import { Link, router } from '@inertiajs/react';
import { Lock } from '@phosphor-icons/react';
import { useState, type ReactNode } from 'react';
import Qr from '@/Components/Qr';
import { rp } from '@/lib/format';
import { keranjang, useBase } from './Layout';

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

export type Produk = { id: string; keranjang?: string; name: string; category: string | null; image: string | null; harga: number; normal: number | null; isi: string; masa: string; habis: boolean; circle_diskon: number };

// Persen hemat dibulatkan ke bawah, hanya bila ada harga coret
export const hemat = (normal: number | null, jual: number) => (normal && normal > jual ? Math.floor(((normal - jual) / normal) * 100) : 0);

// Foto voucher: gambar dari Admin, atau foto treatment Kimaya yang cocok dengan namanya. Urutan penting: "hair mask" harus kena rambut dulu, bukan mask.
const FOTO: [RegExp, string][] = [
    [/hair|rambut|creambath/i, 'rambut'], [/ratus/i, 'ratus'], [/steam/i, 'steam'], [/lymph?ath?ic/i, 'lymphatic'], [/scrub/i, 'scrub'],
    [/wrap|facial|face|wajah|totok/i, 'wrap'], [/manicure|pedicure|nail|kuku/i, 'kuku'], [/reflex|foot/i, 'refleksi'], [/mask|body care|badan/i, 'mask'],
    [/divine|stone/i, 'divine'], [/massage|pijat|shiatsu|balinese|shoulder/i, 'pijat'],
];
export const fotoVoucher = (p: { name: string; image: string | null }) => {
    const k = FOTO.find(([pola]) => pola.test(p.name))?.[1];
    return p.image ?? (k ? `/images/treatment/${k}.webp` : '/images/Hero_Image_Kimaya.webp');
};

// Kartu katalog berbentuk tiket: garis sobek tegak dengan takik di atas dan bawah. Kiri nama, cabang, harga, dan dua tombol; kanan foto penuh dan label hemat.
// Seluruh kartu bisa diketuk ke halaman detail (tautan nama melebar menutupi kartu); tombol berada di atasnya.
export function KartuProduk({ p, cabang }: { p: Produk; cabang: { code: string; name: string } }) {
    const base = useBase();
    // Diskon Circle: harga turun sebesar potongan, harga lama jadi coret, lencana menunjukkan potongannya
    const cd = p.circle_diskon;
    const harga = p.harga - cd;
    const coret = cd > 0 ? p.harga : p.normal;
    const off = hemat(p.normal, p.harga);
    const lencana = p.habis ? 'Habis' : cd > 0 ? `Diskon KOL ${rpRapat(cd)}` : off > 0 ? `Hemat ${off}%` : '';
    const [masuk, setMasuk] = useState(false);
    // keranjang hanya menyimpan id dan jumlah; satu pesanan satu cabang, jadi pindah cabang mengosongkan isinya
    const isiKeranjang = (tambah: boolean) => {
        const pindah = localStorage.getItem('keranjang_cabang') !== cabang.code;
        const k = pindah ? {} : { ...keranjang.baca() };
        const id = p.keranjang ?? p.id;   // Magic Card masuk keranjang memakai id varian, bukan id produk
        k[id] = Math.min(p.keranjang ? 1 : 20, tambah ? (k[id] ?? 0) + 1 : k[id] || 1);
        keranjang.simpan(k, cabang.code);
        return k;
    };
    const tambah = () => { isiKeranjang(true); setMasuk(true); setTimeout(() => setMasuk(false), 1500); };
    const beli = () => router.visit(`${base}/checkout?${keranjang.query(isiKeranjang(false))}`);
    const tombol = 'relative z-10 h-[30px] flex-auto whitespace-nowrap rounded-full px-1.5 text-[12px] font-medium transition-colors before:absolute before:-inset-y-[7px] before:inset-x-0';

    return (
        <article className="kupon-bingkai h-full">
            <div className="tiket relative grid h-full min-h-[148px] grid-cols-[68fr_32fr] bg-white">
                <div className="flex min-w-0 flex-col p-3.5 pr-3">
                    <h3 className="text-[15px] font-bold leading-snug text-balance"><Link href={`${base}/produk/${p.id}?c=${cabang.code}`} className="after:absolute after:inset-0">{p.name}</Link></h3>
                    <p className="mt-0.5 text-[13px] leading-snug text-ink2">{cabang.name}</p>
                    <p className="mb-2.5 mt-auto flex flex-wrap items-baseline gap-x-2 pt-2.5">
                        <b className="text-[19px] leading-tight tabular-nums">{rpRapat(harga)}</b>
                        {coret && coret > harga ? <s className="text-[13px] text-mute">{rpRapat(coret)}</s> : null}
                    </p>
                    <div className="flex gap-1.5">
                        <button onClick={tambah} disabled={p.habis} aria-label={`Add to cart: ${p.name}`} className={`${tombol} border border-pri text-pri hover:bg-pri-tint disabled:border-garis disabled:text-mute`}>
                            {masuk ? 'Added' : 'Add to cart'}
                        </button>
                        <button onClick={beli} disabled={p.habis} aria-label={`Buy now: ${p.name}`} className={`${tombol} bg-pri text-white hover:bg-pri-dk disabled:bg-garis disabled:text-mute`}>{p.habis ? 'Habis' : 'Buy now'}</button>
                    </div>
                    <span role="status" className="sr-only">{masuk ? `${p.name} ditambahkan ke keranjang` : ''}</span>
                </div>
                <div className="relative border-l-2 border-dashed border-white">
                    <img src={fotoVoucher(p)} alt="" loading="lazy" className={`absolute inset-0 size-full object-cover ${p.habis ? 'grayscale' : ''}`} />
                    <span className="absolute inset-0 bg-gradient-to-t from-black/35 to-transparent" />
                    {lencana && <span className="absolute right-2 top-2 max-w-[calc(100%-1rem)] rounded-full bg-white px-2 py-1 text-center text-[12px] font-bold leading-tight text-ink">{lencana}</span>}
                </div>
            </div>
        </article>
    );
}

// Susunan kartu voucher: kolom sebanyak yang muat, tiap kartu minimal 320px supaya dua tombolnya tidak sempit
export const GRID_VOUCHER = 'grid grid-cols-[repeat(auto-fill,minmax(min(100%,320px),1fr))] gap-4';
