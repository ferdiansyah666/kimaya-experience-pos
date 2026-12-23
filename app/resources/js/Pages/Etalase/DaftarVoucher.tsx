import { Link, router } from '@inertiajs/react';
import { CaretRight } from '@phosphor-icons/react';
import { useState } from 'react';
import { inputCls } from '@/Components/ui';
import { KartuProduk, type Produk } from './KartuVoucher';

export type Cabang = { id: number; code: string; name: string };
export type DataKatalog = { products: Produk[]; cabangs: Cabang[]; cabang: Cabang | null };

// Cuplikan: satu per kategori bergiliran, supaya tidak terisi satu kategori saja
function campur(list: Produk[]) {
    const urutan = new Map<string | null, number>();
    return list.map((p) => { const n = urutan.get(p.category) ?? 0; urutan.set(p.category, n + 1); return { p, n }; }).sort((a, b) => a.n - b.n).map((x) => x.p);
}

// Pilihan cabang, kategori, dan kartu voucher. Dipakai halaman publik, katalog lengkap, dan Katalog di area member; url = alamat halaman pemakainya untuk satu cabang.
// batas = hanya cuplikan sebanyak itu, dengan tombol ke katalog lengkap (selengkapnya).
export default function DaftarVoucher({ products, cabangs, cabang, url, kolom = 'lg:grid-cols-4', batas, selengkapnya }: DataKatalog & { url: (kode: string) => string; kolom?: string; batas?: number; selengkapnya?: string }) {
    const Judul = batas ? 'h2' : 'h1';
    // saringan kategori; kategori yang tidak ada di cabang terpilih dianggap Semua
    const kategori = [...new Set(products.map((p) => p.category).filter((k): k is string => !!k))];
    const [pilihKat, setKat] = useState('');
    const kat = kategori.includes(pilihKat) ? pilihKat : '';
    const cocok = products.filter((p) => !kat || p.category === kat);
    const tampil = batas ? campur(cocok).slice(0, batas) : cocok;

    return (
        <>
        <div className="flex flex-wrap items-end justify-between gap-4">
            <div>
                <Judul className="text-[26px] font-semibold leading-tight lg:text-[32px]">Pilih voucher</Judul>
                {products.length > 0 && <p className="mt-1 text-[14px] text-mute">{cocok.length} voucher tersedia{cabang ? ` di ${cabang.name}` : ''}</p>}
            </div>
            {cabang && cabangs.length > 1 && (
                <select aria-label="Cabang" value={cabang.code} onChange={(e) => router.visit(url(e.target.value), { preserveScroll: true })} className={`${inputCls} font-medium sm:max-w-[280px]`}>
                    {cabangs.map((c) => <option key={c.id} value={c.code}>{c.name}</option>)}
                </select>
            )}
        </div>

        {kategori.length > 1 && (
            <div role="group" aria-label="Kategori" className="mt-5 flex gap-6 overflow-x-auto border-b border-garis [scrollbar-width:none]">
                {['', ...kategori].map((k) => <button key={k} type="button" aria-pressed={kat === k} onClick={() => setKat(k)} className={`h-11 shrink-0 border-b-2 text-[15px] transition ${kat === k ? 'border-pri font-semibold text-pri' : 'border-transparent text-mute hover:text-ink'}`}>{k || 'Semua'}</button>)}
            </div>
        )}

        {cabangs.length === 0 || (cabang && products.length === 0)
            ? <p className="mt-8 rounded-2xl bg-white px-4 py-16 text-center text-[14px] text-mute">Belum ada voucher yang tersedia. Cek lagi nanti, ya.</p>
            : !cabang
              ? (
                  <nav aria-label="Pilih cabang" className="mt-6 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                      <p className="text-mute sm:col-span-full">Pilih cabang dulu untuk melihat vouchernya.</p>
                      {cabangs.map((c) => <Link key={c.id} href={url(c.code)} preserveScroll className="flex min-h-14 items-center justify-between gap-3 rounded-2xl bg-white px-5 font-semibold transition hover:bg-pri-tint">{c.name}<CaretRight size={18} className="shrink-0 text-mute" /></Link>)}
                  </nav>
              )
              : (
                  <div className={`mt-6 grid grid-cols-2 gap-x-3.5 gap-y-6 md:grid-cols-3 md:gap-x-5 md:gap-y-8 ${kolom}`}>
                      {tampil.map((p) => <KartuProduk key={p.id} p={p} cabang={cabang.code} />)}
                  </div>
              )}

        {selengkapnya && cabang && products.length > 0 && (
            <div className="mt-8 text-center">
                <Link href={selengkapnya} className="inline-flex h-12 items-center rounded-xl border border-pri px-6 text-[15px] font-semibold text-pri transition hover:bg-pri-tint">Lihat semua voucher</Link>
            </div>
        )}
        </>
    );
}
