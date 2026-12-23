import { Head, Link, router } from '@inertiajs/react';
import { Cari, Tabs } from '@/Components/Filter';
import { Btn, Pager, Th, zebra } from '@/Components/ui';
import { hpTampil, num, rp, tgl } from '@/lib/format';
import type { Paged } from '@/types';
import { CabangFilter, StatusBadge, TokoLayout } from './shared';

type Order = { id: number; branch: string; order_no: string; buyer_name: string; buyer_phone: string; payable_total: number; status: string; created_at: string; items: string; ada_bukti: number };
type Props = {
    orders: Paged<Order>; status: string | null; q: string; cabang: number | null; branches: { id: number; name: string }[]; counts: Record<string, number>;
    cek: { mutasi: number; review: number; tidakCocok: number };
    mutasi: { id: number; amount: number; mutated_at: string; description: string | null }[];
};

export default function Pesanan({ orders, status, q, cabang, branches, counts, cek, mutasi }: Props) {
    const n = (k: string) => counts[k] ?? 0;
    const perluCek = cek.mutasi + cek.review + cek.tidakCocok;

    return (
        <TokoLayout tools={<><Cari initial={q} placeholder="Cari no. pesanan, nama, atau HP" className="min-w-0 flex-1 [&>span]:top-3 [&_input]:h-11 [&_input]:border [&_input]:border-[#E4E4E4] [&_input]:bg-white" /><CabangFilter branches={branches} value={cabang} /></>}>
            <Head title="Pesanan Member App" />
            {perluCek > 0 && (
                <div className="mb-4 rounded-2xl bg-[#FFF4D6] px-5 py-3 text-[13px] text-[#B7791F]">
                    <b>Perlu dicek:</b>{' '}
                    {cek.mutasi > 0 && <span>{num(cek.mutasi)} uang masuk belum cocok dengan pesanan. </span>}
                    {cek.review > 0 && <span>{num(cek.review)} pesanan sudah dibayar tapi tidak bisa diproses (biasanya stok habis). </span>}
                    {cek.tidakCocok > 0 && <span>{num(cek.tidakCocok)} pesanan lunas tanpa pembayaran Transfer Moota.</span>}
                </div>
            )}

            <section className="rounded-3xl bg-white p-6">
                <div className="flex flex-wrap items-center gap-3">
                    <Tabs param="status" value={status} items={[
                        { key: null, label: 'Semua', n: n('all') }, { key: 'unpaid', label: 'Belum dibayar', n: n('unpaid') }, { key: 'paid', label: 'Menunggu aktivasi', n: n('paid') },
                        { key: 'completed', label: 'Selesai', n: n('completed') }, { key: 'review', label: 'Perlu dicek', n: n('review') }, { key: 'expired', label: 'Kedaluwarsa', n: n('expired') },
                    ]} />
                </div>

                <div className="-mx-6 mt-4 overflow-x-auto">
                    <table className="w-full border-separate border-spacing-0 text-[13px] [&_td:first-child]:pl-6 [&_td:last-child]:pr-6 [&_th]:!rounded-none [&_th:first-child]:pl-6 [&_th:last-child]:pr-6">
                        <thead><tr><Th className="w-12">No</Th><Th>No. pesanan</Th>{branches.length > 0 && <Th>Cabang</Th>}<Th>Pembeli</Th><Th>Item</Th><Th>Total bayar</Th><Th>Status</Th><Th>Dibuat</Th><Th>Aksi</Th></tr></thead>
                        <tbody>
                            {orders.rows.length === 0 && <tr><td colSpan={9} className="px-4 py-10 text-center text-[#8C8C8C]">Belum ada pesanan.</td></tr>}
                            {orders.rows.map((o, i) => (
                                <tr key={o.id} className={zebra(i)}>
                                    <td className="px-4 py-3 text-[#8C8C8C]">{(orders.page - 1) * orders.per + i + 1}</td>
                                    <td className="px-4 py-3 font-semibold">{o.order_no}</td>
                                    {branches.length > 0 && <td className="px-4 py-3">{o.branch}</td>}
                                    <td className="px-4 py-3">{o.buyer_name}<div className="text-[12px] text-[#8C8C8C]">{hpTampil(o.buyer_phone)}</div></td>
                                    <td className="max-w-[260px] px-4 py-3 text-[#5F5F5F]">{o.items}</td>
                                    <td className="whitespace-nowrap px-4 py-3 font-semibold">{rp(o.payable_total)}</td>
                                    <td className="px-4 py-3"><StatusBadge status={o.status} />{!!o.ada_bukti && ['unpaid', 'expired'].includes(o.status) && <div className="mt-1 whitespace-nowrap text-[12px] font-semibold text-pri">Bukti transfer masuk</div>}</td>
                                    <td className="whitespace-nowrap px-4 py-3 text-[#5F5F5F]">{tgl(o.created_at)}</td>
                                    <td className="px-4 py-3"><Link href={`/toko/pesanan/${o.id}`} className="rounded-full border border-[#DADADA] px-3 py-1 text-[12px] font-semibold">Detail</Link></td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
                <Pager total={orders.total} page={orders.page} per={orders.per} noun="pesanan" />
            </section>

            {mutasi.length > 0 && (
                <section className="mt-5 rounded-3xl bg-white p-6">
                    <h2 className="text-[16px] font-semibold">Uang masuk belum cocok dengan pesanan</h2>
                    <p className="text-[12px] text-[#8C8C8C]">Dari Moota. Bila pembeli transfer dengan nominal salah, cocokkan lewat Lunas manual di detail pesanan. Bila bukan pembayaran toko, abaikan.</p>
                    <div className="overflow-x-auto"><table className="mt-3 w-full border-separate border-spacing-0 text-[13px]">
                        <thead><tr><Th>Waktu</Th><Th>Jumlah</Th><Th>Keterangan bank</Th><Th>Aksi</Th></tr></thead>
                        <tbody>
                            {mutasi.map((m, i) => (
                                <tr key={m.id} className={zebra(i)}>
                                    <td className="whitespace-nowrap px-4 py-3">{tgl(m.mutated_at)}</td>
                                    <td className="whitespace-nowrap px-4 py-3 font-semibold">{rp(m.amount)}</td>
                                    <td className="px-4 py-3 text-[#5F5F5F]">{m.description ?? '-'}</td>
                                    <td className="px-4 py-3"><Btn tone="line" className="!h-8 !px-4 !text-[12px]" onClick={() => router.post(`/toko/mutasi/${m.id}/abaikan`, {}, { preserveScroll: true })}>Abaikan</Btn></td>
                                </tr>
                            ))}
                        </tbody>
                    </table></div>
                </section>
            )}
        </TokoLayout>
    );
}
