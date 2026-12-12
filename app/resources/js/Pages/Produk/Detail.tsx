import { Head, Link, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { shortName, type CabangOpt } from '@/Components/CabangScope';
import { JENIS, modal, ProdukForm, STATUS, stokCls, type ProdukRow, type StatusStok } from '@/Components/Stok';
import { Badge, Btn, Pager, Th, zebra } from '@/Components/ui';
import AppLayout from '@/Layouts/AppLayout';
import { num, rp, tglPendek } from '@/lib/format';
import type { Paged, SharedProps } from '@/types';
import { CabangPill } from '@/Pages/Analitik/shared';

type StokCabang = { id: number; name: string; qty: number; status: StatusStok };
type Gerak = { id: number; type: keyof typeof JENIS; qty: number; balance: number; created_at: string; by_name: string };
type Props = { product: ProdukRow; stock: Paged<StokCabang>; movements: Paged<Gerak>; total_stok: number; status: StatusStok; branches: CabangOpt[]; cabang: number; units: string[] };

export default function ProdukDetail({ product: p, stock, movements, total_stok, status, branches, cabang, units }: Props) {
    const { can } = usePage<SharedProps>().props;
    const [edit, setEdit] = useState(false);
    const card = 'rounded-3xl bg-white p-5';

    return (
        <AppLayout
            title={p.name}
            back={{ href: '/produk', label: 'Produk' }}
            subtitle={<span className="flex items-center gap-2">
                <Badge tone={p.is_sellable ? 'green' : 'blue'}>{p.is_sellable ? 'Jual' : 'Bahan'}</Badge>
                <Badge tone={STATUS[status][1]}>{STATUS[status][0]}</Badge>
                {!p.is_active && <Badge tone="grey">Nonaktif</Badge>}
                <span>{p.sku} · satuan {p.unit}</span>
            </span>}
            action={<>
                {can.produkUbah && <Btn tone="line" onClick={() => setEdit(true)}>Edit produk</Btn>}
                {can.restock && <Link href={`/produk/restock?cabang=${cabang}`} className="grid h-11 place-items-center rounded-full bg-pri px-8 text-[14px] font-semibold text-white">Restock</Link>}
            </>}
        >
            <Head title={p.name} />
            <div className="grid grid-cols-2 lg:grid-cols-4 gap-3 sm:gap-5">
                <div className={card}><div className="text-[13px] font-medium text-[#5F5F5F]">Harga jual</div><div className="text-[20px] font-semibold">{p.price != null ? rp(p.price) : '-'}</div></div>
                <div className={card}><div className="text-[13px] font-medium text-[#5F5F5F]">Harga modal</div><div className="text-[20px] font-semibold">{modal(p.cost, p.unit)}</div></div>
                {branches.length > 1 && <div className={card}><div className="text-[13px] font-medium text-[#5F5F5F]">Stok semua cabang</div><div className="text-[20px] font-semibold">{num(total_stok)} {p.unit}</div></div>}
                <div className={card}><div className="text-[13px] font-medium text-[#5F5F5F]">Minimum per cabang</div><div className="text-[20px] font-semibold">{p.min_stock != null ? `${num(p.min_stock)} ${p.unit}` : 'Tidak dipantau'}</div></div>
            </div>

            <div className="mt-5 grid grid-cols-1 lg:grid-cols-2 gap-5">
                <section className="min-w-0 rounded-3xl bg-white p-6">
                    <h2 className="mb-4 text-[17px] font-semibold">Stok per cabang</h2>
                    <div className="overflow-x-auto"><table className="w-full border-separate border-spacing-0 text-[13px]">
                        <thead><tr><Th className="!px-3">No</Th><Th className="!px-3">Cabang</Th><Th className="!px-3">Stok</Th><Th className="!px-3">Minimum</Th><Th className="!px-3">Status</Th></tr></thead>
                        <tbody>
                            {stock.rows.map((s, i) => (
                                <tr key={s.id} className={zebra(i)}>
                                    <td className="px-3 py-3.5 text-[#8C8C8C]">{(stock.page - 1) * stock.per + i + 1}</td>
                                    <td className="px-3 py-3.5 text-[14px] font-semibold">{shortName(s.name)}</td>
                                    <td className={`whitespace-nowrap px-3 py-3.5 text-[14px] font-semibold ${stokCls(s.status)}`}>{num(s.qty)} {p.unit}</td>
                                    <td className="whitespace-nowrap px-3 py-3.5 text-[#5F5F5F]">{p.min_stock != null ? `${num(p.min_stock)} ${p.unit}` : '-'}</td>
                                    <td className="px-3 py-3.5"><Badge tone={STATUS[s.status][1]}>{STATUS[s.status][0]}</Badge></td>
                                </tr>
                            ))}
                        </tbody>
                    </table></div>
                    <Pager total={stock.total} page={stock.page} per={stock.per} noun="cabang" />
                </section>

                <section className="min-w-0 rounded-3xl bg-white p-6">
                    <div className="mb-4 flex flex-wrap items-center justify-between gap-3">
                        <h2 className="text-[17px] font-semibold">Pergerakan stok</h2>
                        <CabangPill branches={branches} cabang={cabang} semua={false} className="!bg-[#F4F4F4]" />
                    </div>
                    <div className="overflow-x-auto"><table className="w-full border-separate border-spacing-0 text-[13px]">
                        <thead><tr><Th className="!px-3">No</Th><Th className="!px-3">Tanggal</Th><Th className="!px-3">Jenis</Th><Th className="!px-3">Jumlah</Th><Th className="!px-3">Sisa</Th><Th className="!px-3">Oleh</Th></tr></thead>
                        <tbody>
                            {movements.rows.length === 0 && <tr><td colSpan={6} className="px-3 py-10 text-center text-[#8C8C8C]">Belum ada pergerakan stok di cabang ini.</td></tr>}
                            {movements.rows.map((m, i) => (
                                <tr key={m.id} className={zebra(i)}>
                                    <td className="px-3 py-3.5 text-[#8C8C8C]">{(movements.page - 1) * movements.per + i + 1}</td>
                                    <td className="whitespace-nowrap px-3 py-3.5 text-[#5F5F5F]">{tglPendek(m.created_at)}</td>
                                    <td className="px-3 py-3.5"><Badge tone={JENIS[m.type][1]}>{JENIS[m.type][0]}</Badge></td>
                                    <td className={`px-3 py-3.5 text-[14px] font-semibold ${m.qty > 0 ? 'text-[#2EAE74]' : 'text-[#E5483B]'}`}>{m.qty > 0 ? '+' : ''}{num(m.qty)}</td>
                                    <td className="whitespace-nowrap px-3 py-3.5 font-medium">{num(m.balance)} {p.unit}</td>
                                    <td className="px-3 py-3.5 text-[#5F5F5F]">{m.by_name}</td>
                                </tr>
                            ))}
                        </tbody>
                    </table></div>
                    <Pager total={movements.total} page={movements.page} per={movements.per} noun="pergerakan" param="mpage" />
                </section>
            </div>

            {edit && <ProdukForm produk={p} units={units} onClose={() => setEdit(false)} />}
        </AppLayout>
    );
}
