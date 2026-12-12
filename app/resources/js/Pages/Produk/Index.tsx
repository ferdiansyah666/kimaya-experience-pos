import { Head, Link, router, usePage } from '@inertiajs/react';
import { useState, type ReactNode } from 'react';
import { shortName, type CabangOpt } from '@/Components/CabangScope';
import { Cari, visit } from '@/Components/Filter';
import { modal, ProdukForm, ProdukTabs, STATUS, stokCls, type ProdukRow, type StatusStok } from '@/Components/Stok';
import { Badge, Btn, Modal, Pager, Th, zebra } from '@/Components/ui';
import AppLayout from '@/Layouts/AppLayout';
import { num, rp, rpRingkas } from '@/lib/format';
import type { Paged, SharedProps } from '@/types';
import { CabangPill } from '@/Pages/Analitik/shared';

type Row = ProdukRow & { qty: number; status: StatusStok };
type Props = {
    products: Paged<Row>;
    stats: { total: number; jual: number; bahan: number; menipis: number; habis: number; nilai: number };
    branches: CabangOpt[];
    cabang: number;
    filter: { q: string; jenis: string | null; status: StatusStok | null };
    units: string[];
};

const sel = 'h-10 rounded-full bg-[#F4F4F4] px-4 text-[13px] font-medium outline-none';

function Kpi({ label, value, sub, tint, children }: { label: string; value: string; sub: string; tint: string; children: ReactNode }) {
    return (
        <div className="flex items-center gap-4 rounded-3xl bg-white p-5">
            <span className={`grid size-12 shrink-0 place-items-center rounded-full text-[18px] font-semibold text-white ${tint}`}>{children}</span>
            <div><div className="text-[13px] text-[#5F5F5F]">{label}</div><div className="text-[22px] font-semibold leading-tight">{value}</div><div className="text-[11px] text-[#8C8C8C]">{sub}</div></div>
        </div>
    );
}

export default function ProdukIndex({ products, stats, branches, cabang, filter, units }: Props) {
    const { can, errors } = usePage<SharedProps>().props;
    const [form, setForm] = useState<ProdukRow | 'baru' | null>(null);
    const [hapus, setHapus] = useState<ProdukRow | null>(null);
    const namaCabang = shortName(branches.find((b) => b.id === cabang)?.name ?? '');

    return (
        <AppLayout
            title="Produk"
            subtitle="Produk jual dan bahan treatment, stok per cabang"
            action={<>
                <CabangPill branches={branches} cabang={cabang} semua={false} />
                {can.restock && <Link href={`/produk/restock?cabang=${cabang}`} className="grid h-11 place-items-center rounded-full border-[1.5px] border-pri bg-white px-7 text-[14px] font-semibold text-pri">Restock</Link>}
                {can.produkUbah && <Btn onClick={() => setForm('baru')}>+ Produk baru</Btn>}
            </>}
        >
            <Head title="Produk" />
            <ProdukTabs cabang={cabang} />
            <div className="grid grid-cols-2 lg:grid-cols-4 gap-3 sm:gap-5">
                <Kpi label="Total produk" value={num(stats.total)} sub={`${stats.jual} jual · ${stats.bahan} bahan treatment`} tint="bg-pri">P</Kpi>
                <Kpi label="Stok menipis" value={num(stats.menipis)} sub="di bawah batas minimum" tint="bg-[#F5B731]">!</Kpi>
                <Kpi label="Habis / minus" value={num(stats.habis)} sub="perlu restock segera" tint="bg-[#E5483B]">&times;</Kpi>
                <Kpi label="Nilai stok" value={rpRingkas(stats.nilai)} sub={`harga modal, cabang ${namaCabang}`} tint="bg-[#2EAE74]">Rp</Kpi>
            </div>

            <section className="mt-5 rounded-3xl bg-white p-6">
                <div className="mb-4 flex flex-wrap items-center justify-between gap-3">
                    <h2 className="text-[17px] font-semibold">Daftar produk</h2>
                    <div className="flex flex-wrap items-center gap-3">
                        <Cari initial={filter.q} placeholder="Cari nama atau SKU" />
                        <select value={filter.jenis ?? ''} onChange={(e) => visit({ jenis: e.target.value || null })} className={sel}><option value="">Semua jenis</option><option value="jual">Jual</option><option value="bahan">Bahan</option></select>
                        <select value={filter.status ?? ''} onChange={(e) => visit({ status: e.target.value || null })} className={sel}><option value="">Semua status</option>{(Object.keys(STATUS) as StatusStok[]).map((s) => <option key={s} value={s}>{STATUS[s][0]}</option>)}</select>
                    </div>
                </div>

                <div className="overflow-x-auto">
                    <table className="w-full border-separate border-spacing-0 text-[13px]">
                        <thead><tr><Th className="!px-3">No</Th><Th className="!px-3">Produk</Th><Th className="!px-3">Jenis</Th><Th className="!px-3">Satuan</Th><Th className="!px-3">Harga jual</Th><Th className="!px-3">Harga modal</Th><Th className="!px-3">Stok</Th><Th className="!px-3">Minimum</Th><Th className="!px-3">Status</Th>{can.produkUbah && <Th className="!px-3">Aksi</Th>}</tr></thead>
                        <tbody>
                            {products.rows.length === 0 && <tr><td colSpan={10} className="px-3 py-10 text-center text-[#8C8C8C]">Tidak ada produk yang cocok.</td></tr>}
                            {products.rows.map((p, i) => (
                                <tr key={p.id} className={zebra(i)}>
                                    <td className="px-3 py-3 text-[#8C8C8C]">{(products.page - 1) * products.per + i + 1}</td>
                                    <td className="px-3 py-3">
                                        <Link href={`/produk/${p.id}?cabang=${cabang}`} className={`text-[14px] font-semibold hover:text-pri ${p.is_active ? '' : 'text-[#8C8C8C]'}`}>{p.name}</Link>
                                        {!p.is_active && <span className="ml-2"><Badge tone="grey">Nonaktif</Badge></span>}
                                        <div className="text-[11px] text-[#8C8C8C]">{p.sku}</div>
                                    </td>
                                    <td className="px-3 py-3"><Badge tone={p.is_sellable ? 'green' : 'blue'}>{p.is_sellable ? 'Jual' : 'Bahan'}</Badge></td>
                                    <td className="px-3 py-3 text-[#5F5F5F]">{p.unit}</td>
                                    <td className="whitespace-nowrap px-3 py-3">{p.price != null ? <span className="font-medium">{rp(p.price)}</span> : <span className="text-[#8C8C8C]">-</span>}</td>
                                    <td className="whitespace-nowrap px-3 py-3 text-[#5F5F5F]">{modal(p.cost, p.unit)}</td>
                                    <td className={`whitespace-nowrap px-3 py-3 text-[14px] font-semibold ${stokCls(p.status)}`}>{num(p.qty)} {p.unit}</td>
                                    <td className="whitespace-nowrap px-3 py-3 text-[#5F5F5F]">{p.min_stock != null ? `${num(p.min_stock)} ${p.unit}` : '-'}</td>
                                    <td className="px-3 py-3"><Badge tone={STATUS[p.status][1]}>{STATUS[p.status][0]}</Badge></td>
                                    {can.produkUbah && (
                                        <td className="px-3 py-3"><div className="flex gap-1.5">
                                            <button onClick={() => setForm(p)} className="rounded-full border border-[#DADADA] px-3 py-1 text-[12px] font-semibold">Edit</button>
                                            <button onClick={() => setHapus(p)} className="rounded-full bg-[#FDE8E6] px-3 py-1 text-[12px] font-semibold text-[#E5483B]">Hapus</button>
                                        </div></td>
                                    )}
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
                <Pager total={products.total} page={products.page} per={products.per} noun="produk" />
            </section>

            {form && <ProdukForm produk={form === 'baru' ? null : form} units={units} onClose={() => setForm(null)} />}
            {hapus && (
                <Modal title="Hapus produk?" sub={hapus.name} onClose={() => setHapus(null)}>
                    {errors.hapus && <p className="mb-3 rounded-xl bg-[#FDE8E6] p-3 text-[13px] text-[#E5483B]">{errors.hapus}</p>}
                    <p className="text-[14px] text-[#5F5F5F]">Produk yang sudah punya riwayat stok atau dipakai resep tidak bisa dihapus, nonaktifkan lewat Edit.</p>
                    <div className="mt-5 grid grid-cols-2 gap-3">
                        <Btn tone="line" onClick={() => setHapus(null)}>Batal</Btn>
                        <Btn tone="danger" onClick={() => router.delete(`/produk/${hapus.id}`, { preserveScroll: true, onSuccess: () => setHapus(null) })}>Hapus</Btn>
                    </div>
                </Modal>
            )}
        </AppLayout>
    );
}
