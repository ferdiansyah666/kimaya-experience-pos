import { Link, router } from '@inertiajs/react';
import { useState, type ReactNode } from 'react';
import Qr from '@/Components/Qr';
import { rp } from '@/lib/format';
import { keranjang, useBase } from './Layout';

// Semua voucher di sisi customer memakai satu bentuk: Tiket di bawah. Takiknya ada di app.css (.tiket).
const rpRapat = (n: number) => rp(n).replace('Rp ', 'Rp');

// Kerangka satu-satunya untuk semua voucher: tiket mendatar, sobekan tegak dengan takik atas dan bawah. Kiri = children, kanan = foto penuh dengan isi "kanan" di atasnya.
export const Tiket = ({ foto, abu, kanan, children }: { foto: string; abu?: boolean; kanan?: ReactNode; children: ReactNode }) => (
    <article className="kupon-bingkai h-full">
        <div className="tiket relative grid h-full min-h-[148px] grid-cols-[68fr_32fr] bg-white text-left text-ink">
            <div className="flex min-w-0 flex-col p-3.5 pr-3">{children}</div>
            <div className="relative border-l-2 border-dashed border-white">
                <img src={foto} alt="" loading="lazy" className={`absolute inset-0 size-full object-cover ${abu ? 'grayscale' : ''}`} />
                <span className="absolute inset-0 bg-gradient-to-t from-black/35 to-transparent" />
                {kanan}
            </div>
        </div>
    </article>
);

// Voucher tanpa tombol beli: milik customer (ada kode dan QR, diketuk untuk memperbesar) atau contoh di halaman detail dan klaim (tanpa kode).
export function KartuKode({ nama, image, cabang, isi, info, kode, chip, saldo, abu, onClick }: { nama: string; image: string | null; cabang?: string; isi?: string; info: string; kode?: string; chip?: ReactNode; saldo?: number; abu?: boolean; onClick?: () => void }) {
    return (
        <Tiket foto={fotoVoucher({ name: nama, image })} abu={abu} kanan={kode && !abu && <span className="absolute inset-x-1.5 top-1/2 grid -translate-y-1/2 place-items-center"><Qr value={kode} size={96} className="!size-full max-w-[112px] rounded-lg bg-white p-2" /></span>}>
            <h3 className="text-[15px] font-bold leading-snug text-balance">{onClick ? <button onClick={onClick} aria-label={`Buka QR ${nama}`} className="text-left after:absolute after:inset-0 after:z-10">{nama}</button> : nama}</h3>
            {cabang && <p className="mt-0.5 text-[13px] leading-snug text-ink2">{cabang}</p>}
            {chip && <p className="mt-1.5">{chip}</p>}
            <div className="mt-auto pt-2.5">
                {isi && <b className="block text-[19px] leading-tight tabular-nums">{isi}</b>}
                {saldo !== undefined && <span className="my-1.5 block h-1.5 overflow-hidden rounded-full bg-garis"><span className="block h-full rounded-full bg-pri" style={{ width: `${saldo}%` }} /></span>}
                {kode && <b className="block break-all text-[15px] tracking-[0.04em]">{kode}</b>}
                <p className="mt-0.5 text-[12px] leading-snug text-ink2">{info}</p>
            </div>
        </Tiket>
    );
}

// Daftar rincian di bawah tiket: berlaku untuk, cabang, pemakaian, masa berlaku
export const Rincian = ({ isi }: { isi: [string, string][] }) => (
    <dl className="text-[14px]">{isi.map(([k, v]) => <div key={k} className="flex justify-between gap-4 border-t border-garis py-3 first:border-0"><dt className="shrink-0 text-mute">{k}</dt><dd className="text-right font-semibold">{v}</dd></div>)}</dl>
);

export type Produk = { id: string; keranjang?: string; name: string; category: string | null; image: string | null; harga: number; normal: number | null; isi: string; masa: string; habis: boolean; circle_diskon: number };

// Persen hemat dibulatkan ke bawah, hanya bila ada harga coret
export const hemat = (normal: number | null, jual: number) => (normal && normal > jual ? Math.floor(((normal - jual) / normal) * 100) : 0);

// Foto voucher: gambar dari Admin, atau foto treatment Kimaya yang cocok dengan namanya. Urutan penting: "hair mask" harus kena rambut dulu, bukan mask.
const FOTO: [RegExp, string][] = [
    [/hair|rambut|creambath/i, 'rambut'], [/ratus/i, 'ratus'], [/steam/i, 'steam'], [/lymph?ath?ic/i, 'lymphatic'], [/scrub/i, 'scrub'],
    [/wrap|facial|face|wajah|totok/i, 'wrap'], [/manicure|pedicure|nail|kuku/i, 'kuku'], [/reflex|foot/i, 'refleksi'], [/mask|body care|badan/i, 'mask'],
    [/divine|stone/i, 'divine'], [/massage|pijat|shiatsu|balinese|shoulder/i, 'pijat'],
    [/gift/i, 'scrub'], [/magic card|member/i, 'divine'], [/diskon|disc/i, 'lymphatic'],
];
export const fotoVoucher = (p: { name: string; image: string | null }) => {
    const k = FOTO.find(([pola]) => pola.test(p.name))?.[1] ?? 'pijat';
    return p.image ?? `/images/treatment/${k}.webp`;
};

// Kartu katalog. Kiri nama, cabang, harga, dan dua tombol; kanan foto penuh dan label hemat.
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
    const id = p.keranjang ?? p.id;   // Magic Card masuk keranjang memakai id varian, bukan id produk
    const tambah = () => {
        const pindah = localStorage.getItem('keranjang_cabang') !== cabang.code;
        const k = pindah ? {} : { ...keranjang.baca() };
        k[id] = Math.min(p.keranjang ? 1 : 20, (k[id] ?? 0) + 1);
        keranjang.simpan(k, cabang.code);
        setMasuk(true);
        setTimeout(() => setMasuk(false), 1500);
    };
    const beli = () => router.visit(`${base}/checkout?${keranjang.langsung({ [id]: 1 }, cabang.code)}`);
    const tombol = 'relative z-10 h-[30px] flex-auto whitespace-nowrap rounded-full px-1.5 text-[12px] font-medium transition-colors before:absolute before:-inset-y-[7px] before:inset-x-0';

    return (
        <Tiket foto={fotoVoucher(p)} abu={p.habis} kanan={lencana && <span className="absolute right-2 top-2 max-w-[calc(100%-1rem)] rounded-full bg-white px-2 py-1 text-center text-[12px] font-bold leading-tight text-ink">{lencana}</span>}>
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
        </Tiket>
    );
}

// Susunan kartu voucher: kolom sebanyak yang muat, tiap kartu minimal 320px supaya dua tombolnya tidak sempit
export const GRID_VOUCHER = 'grid grid-cols-[repeat(auto-fill,minmax(min(100%,320px),1fr))] gap-4';
