import { Head, Link } from '@inertiajs/react';
import { type CabangOpt } from '@/Components/CabangScope';
import { Cari, visit } from '@/Components/Filter';
import { JENIS, ProdukTabs } from '@/Components/Stok';
import { Badge, Pager, Th, zebra } from '@/Components/ui';
import AppLayout from '@/Layouts/AppLayout';
import { num, tglPendek } from '@/lib/format';
import type { Paged } from '@/types';
import { CabangPill } from '@/Pages/Analitik/shared';

type Gerak = { id: number; type: keyof typeof JENIS; qty: number; balance: number; note: string | null; created_at: string; product_id: number; name: string; sku: string; unit: string; by_name: string };
type Props = { movements: Paged<Gerak>; branches: CabangOpt[]; cabang: number; filter: { q: string; jenis: keyof typeof JENIS | null } };

export default function Pergerakan({ movements, branches, cabang, filter }: Props) {
    return (
        <AppLayout
            title="Produk"
            subtitle="Produk jual dan bahan treatment, stok per cabang"
            action={<CabangPill branches={branches} cabang={cabang} semua={false} />}
        >
            <Head title="Pergerakan stok" />
            <ProdukTabs cabang={cabang} />
            <section className="rounded-3xl bg-white p-6">
                <div className="mb-4 flex flex-wrap items-center justify-between gap-3">
                    <h2 className="text-[17px] font-semibold">Pergerakan stok</h2>
                    <div className="flex flex-wrap items-center gap-3">
                        <Cari initial={filter.q} placeholder="Cari nama atau SKU" />
                        <select value={filter.jenis ?? ''} onChange={(e) => visit({ jenis: e.target.value || null })} className="h-10 rounded-full bg-[#F4F4F4] px-4 text-[13px] font-medium outline-none">
                            <option value="">Semua jenis</option>
                            {(Object.keys(JENIS) as (keyof typeof JENIS)[]).map((k) => <option key={k} value={k}>{JENIS[k][0]}</option>)}
                        </select>
                    </div>
                </div>
                <div className="overflow-x-auto">
                    <table className="w-full border-separate border-spacing-0 text-[13px]">
                        <thead><tr><Th className="!px-3">No</Th><Th className="!px-3">Tanggal</Th><Th className="!px-3">Produk</Th><Th className="!px-3">Jenis</Th><Th className="!px-3">Jumlah</Th><Th className="!px-3">Sisa</Th><Th className="!px-3">Oleh</Th><Th className="!px-3">Catatan</Th></tr></thead>
                        <tbody>
                            {movements.rows.length === 0 && <tr><td colSpan={8} className="px-3 py-10 text-center text-[#8C8C8C]">Belum ada pergerakan stok yang cocok.</td></tr>}
                            {movements.rows.map((m, i) => (
                                <tr key={m.id} className={zebra(i)}>
                                    <td className="px-3 py-3 text-[#8C8C8C]">{(movements.page - 1) * movements.per + i + 1}</td>
                                    <td className="whitespace-nowrap px-3 py-3 text-[#5F5F5F]">{tglPendek(m.created_at)}</td>
                                    <td className="px-3 py-3"><Link href={`/produk/${m.product_id}?cabang=${cabang}`} className="text-[14px] font-semibold hover:text-pri">{m.name}</Link><div className="text-[11px] text-[#8C8C8C]">{m.sku}</div></td>
                                    <td className="px-3 py-3"><Badge tone={JENIS[m.type][1]}>{JENIS[m.type][0]}</Badge></td>
                                    <td className={`whitespace-nowrap px-3 py-3 text-[14px] font-semibold ${m.qty > 0 ? 'text-[#2EAE74]' : 'text-[#E5483B]'}`}>{m.qty > 0 ? '+' : ''}{num(m.qty)} {m.unit}</td>
                                    <td className="whitespace-nowrap px-3 py-3 font-medium">{num(m.balance)} {m.unit}</td>
                                    <td className="px-3 py-3 text-[#5F5F5F]">{m.by_name}</td>
                                    <td className="px-3 py-3 text-[#8C8C8C]">{m.note ?? '-'}</td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
                <Pager total={movements.total} page={movements.page} per={movements.per} noun="pergerakan" />
            </section>
        </AppLayout>
    );
}
