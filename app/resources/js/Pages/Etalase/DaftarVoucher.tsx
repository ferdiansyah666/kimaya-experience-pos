import { Link } from '@inertiajs/react';
import { useState } from 'react';
import { GRID_VOUCHER, KartuProduk, type Produk } from './KartuVoucher';

export type DataKatalog = { products: Produk[] };

// Cuplikan: satu per kategori bergiliran, supaya tidak terisi satu kategori saja
function campur(list: Produk[]) {
    const urutan = new Map<string | null, number>();
    return list.map((p) => { const n = urutan.get(p.category) ?? 0; urutan.set(p.category, n + 1); return { p, n }; }).sort((a, b) => a.n - b.n).map((x) => x.p);
}

// Kategori dan kartu voucher semua cabang (cabang dipilih di checkout). Dipakai halaman publik, katalog lengkap, dan Katalog di area member.
// batas = hanya cuplikan sebanyak itu, dengan tombol ke katalog lengkap (selengkapnya).
export default function DaftarVoucher({ products, batas, selengkapnya }: DataKatalog & { batas?: number; selengkapnya?: string }) {
    const Judul = batas ? 'h2' : 'h1';
    const kategori = [...new Set(products.map((p) => p.category).filter((k): k is string => !!k))];
    const [kat, setKat] = useState('');
    const cocok = products.filter((p) => !kat || p.category === kat);
    const tampil = batas ? campur(cocok).slice(0, batas) : cocok;

    return (
        <>
            <div>
                <Judul className="text-[26px] font-semibold leading-tight lg:text-[32px]">Pilih voucher</Judul>
                {products.length > 0 && <p className="mt-1 text-[14px] text-mute">{cocok.length} voucher tersedia</p>}
            </div>

        {kategori.length > 1 && (
            <div role="group" aria-label="Kategori" className="mt-5 flex gap-6 overflow-x-auto border-b border-garis [scrollbar-width:none]">
                {['', ...kategori].map((k) => <button key={k} type="button" aria-pressed={kat === k} onClick={() => setKat(k)} className={`h-11 shrink-0 border-b-2 text-[15px] transition ${kat === k ? 'border-pri font-semibold text-pri' : 'border-transparent text-mute hover:text-ink'}`}>{k || 'Semua'}</button>)}
            </div>
        )}

        {products.length === 0
            ? <p className="mt-8 rounded-2xl bg-white px-4 py-16 text-center text-[14px] text-mute">Belum ada voucher yang tersedia. Cek lagi nanti, ya.</p>
            : <div className={`mt-6 ${GRID_VOUCHER}`}>{tampil.map((p) => <KartuProduk key={p.id} p={p} />)}</div>}

        {selengkapnya && products.length > 0 && (
            <div className="mt-8 text-center">
                <Link href={selengkapnya} className="inline-flex h-12 items-center rounded-xl border border-pri px-6 text-[15px] font-semibold text-pri transition hover:bg-pri-tint">Lihat semua voucher</Link>
            </div>
        )}
        </>
    );
}
