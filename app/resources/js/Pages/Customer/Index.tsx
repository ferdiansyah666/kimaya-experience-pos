import { Head, Link, router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { Cari } from '@/Components/Filter';
import { Badge, Btn, Icon, Modal, Pager, Th, zebra } from '@/Components/ui';
import AppLayout from '@/Layouts/AppLayout';
import { hpTampil, num, rp, tglLokal, tglSaja } from '@/lib/format';
import type { Paged, SharedProps } from '@/types';
import { CustomerForm, type Cust } from './Modals';

// Tab Ulang tahun menambah: wa_at (jam Follow WA, UTC), klaim (benefit tahun ini sudah dipakai), lahir_mulai (tanggal ulang tahun tahun ini), cabang_nama (cabang member), wa (tautan wa.me)
type Row = Cust & { id: number; kol?: number | null; branch: string | null; points: number; last_visit: string | null; total_sales: number; wa_at?: string | null; klaim?: boolean; lahir_mulai?: string; cabang_nama?: string | null; wa?: string | null };
type Props = { customers: Paged<Row>; total: number; filter: { q: string; tab: string | null } };

const TABS = [[null, 'Semua'], ['member', 'Member'], ['kol', 'KOL'], ['ulangtahun', 'Ulang tahun']] as const;

const tab = (key: string | null) => {
    const q = Object.fromEntries(new URLSearchParams(window.location.search)) as Record<string, string>;
    delete q.page;
    key ? (q.tab = key) : delete q.tab;
    router.get(window.location.pathname, q, { preserveState: true, replace: true });
};

export default function CustomerIndex({ customers, total, filter }: Props) {
    const { can, errors } = usePage<SharedProps>().props;
    const [form, setForm] = useState<Cust | 'baru' | null>(null);
    const [hapus, setHapus] = useState<Row | null>(null);
    const ut = filter.tab === 'ulangtahun';
    const follow = (id: number) => router.post(`/customer/${id}/follow-wa`, {}, { preserveScroll: true, preserveState: true });

    return (
        <AppLayout title="Customer" subtitle={`Satu database untuk semua cabang · ${num(total)} customer`} action={can.customerUbah && <Btn onClick={() => setForm('baru')} className="flex items-center gap-2"><Icon name="plus" className="size-4" /> Customer baru</Btn>}>
            <Head title="Customer" />
            <section className="min-w-0 rounded-3xl bg-white p-6">
                <div className="mb-4 flex flex-wrap items-center gap-3">
                    <Cari initial={filter.q} placeholder="Cari nama atau nomor HP" className="flex-1" />
                    <div className="flex rounded-full bg-[#F4F4F4] p-1 max-w-full overflow-x-auto *:shrink-0 *:whitespace-nowrap">
                        {TABS.map(([k, label]) => <button key={label} onClick={() => tab(k)} className={`rounded-full px-5 py-2 text-[13px] ${filter.tab === k ? 'bg-white font-semibold text-pri shadow-sm' : 'text-[#5F5F5F]'}`}>{label}</button>)}
                    </div>
                    {filter.tab === 'member' && can.customerEkspor && <a href={`/customer/ekspor-member${filter.q ? `?q=${encodeURIComponent(filter.q)}` : ''}`} className="grid h-10 place-items-center rounded-full border-[1.5px] border-pri bg-white px-5 text-[13px] font-semibold text-pri">Unduh Excel</a>}
                </div>
                <div className="overflow-x-auto"><table className="w-full border-separate border-spacing-0 text-[13px]">
                    <thead><tr><Th className="!px-3">No</Th><Th className="!px-3">Customer</Th><Th className="!px-3">{ut ? 'Cabang' : 'Cabang daftar'}</Th>{ut ? <><Th className="!px-3">Ulang tahun</Th><Th className="!px-3">Status WA</Th></> : <><Th className="!px-3">Role</Th><Th className="!px-3">Poin</Th><Th className="!px-3">Kunjungan terakhir</Th><Th className="!px-3">Total belanja</Th></>}<Th className="!px-3">Aksi</Th></tr></thead>
                    <tbody>
                        {customers.rows.length === 0 && <tr><td colSpan={ut ? 6 : 8} className="px-4 py-10 text-center text-[#8C8C8C]">{ut ? 'Tidak ada member yang sedang dalam masa benefit ulang tahun.' : 'Tidak ada customer yang cocok.'}</td></tr>}
                        {customers.rows.map((c, i) => {
                            return (
                                <tr key={c.id} onClick={() => router.visit(`/customer/${c.id}`)} className={`cursor-pointer ${zebra(i)}`}>
                                    <td className="px-3 py-3 text-[#8C8C8C]">{(customers.page - 1) * customers.per + i + 1}</td>
                                    <td className="whitespace-nowrap px-3 py-3"><div className="text-[14px] font-semibold">{c.name}</div><div className="text-[12px] text-[#8C8C8C]">{hpTampil(c.phone)}</div></td>
                                    <td className="min-w-[110px] px-3 py-3 text-[#5F5F5F]">{(ut ? c.cabang_nama : c.branch) ?? '-'}</td>
                                    {ut ? (
                                        <>
                                            <td className="whitespace-nowrap px-3 py-3 text-[#5F5F5F]">{c.lahir_mulai ? tglLokal(c.lahir_mulai) : '-'}</td>
                                            <td className="whitespace-nowrap px-3 py-3">{c.klaim ? <span className="text-[#8C8C8C]">Sudah klaim</span> : c.wa_at ? <span className="font-medium text-[#2EAE74]">Sudah di-follow {tglSaja(c.wa_at)}</span> : <Badge tone="gold">Belum di-follow</Badge>}</td>
                                        </>
                                    ) : (
                                        <>
                                            <td className="px-3 py-3">{c.kol ? <Badge tone="purple">KOL</Badge> : c.member_id ? <Badge tone="gold">Member</Badge> : <span className="text-[#8C8C8C]">-</span>}</td>
                                            <td className="px-3 py-3">{c.member_id ? num(c.points) : <span className="text-[#8C8C8C]">-</span>}</td>
                                            <td className="whitespace-nowrap px-3 py-3 text-[#5F5F5F]">{c.last_visit ? tglSaja(c.last_visit) : '-'}</td>
                                            <td className="whitespace-nowrap px-3 py-3 text-right text-[14px] font-semibold">{rp(Number(c.total_sales))}</td>
                                        </>
                                    )}
                                    <td className="px-3 py-3" onClick={(e) => e.stopPropagation()}>
                                        <div className="flex gap-1.5">
                                            {ut && !c.klaim && !c.wa_at && can.customerUbah && (c.wa
                                                ? <a href={c.wa} target="_blank" rel="noreferrer" onClick={() => follow(c.id)} className="rounded-full bg-[#25B866] px-3 py-1 text-[12px] font-semibold text-white">Follow WA</a>
                                                : <span className="px-1 py-1 text-[12px] text-[#8C8C8C]">Tanpa HP</span>)}
                                            <Link href={`/customer/${c.id}`} className="rounded-full border border-pri px-3 py-1 text-[12px] font-semibold text-pri">Detail</Link>
                                            {can.customerUbah && <button onClick={() => setForm(c)} className="rounded-full border border-[#DADADA] px-3 py-1 text-[12px] font-semibold">Edit</button>}
                                            {can.customerHapus && <button onClick={() => setHapus(c)} className="rounded-full bg-[#FDE8E6] px-3 py-1 text-[12px] font-semibold text-[#E5483B]">Hapus</button>}
                                        </div>
                                    </td>
                                </tr>
                            );
                        })}
                    </tbody>
                </table></div>
                <Pager total={customers.total} page={customers.page} per={customers.per} noun="customer" />
            </section>


            {form && <CustomerForm key={form === 'baru' ? 'baru' : form.id} cust={form === 'baru' ? null : form} onClose={() => setForm(null)} />}
            {hapus && (
                <Modal title="Hapus customer?" sub={`${hapus.name} · ${hpTampil(hapus.phone)}`} onClose={() => setHapus(null)}>
                    {errors.hapus && <p className="mb-3 rounded-xl bg-[#FDE8E6] px-4 py-3 text-[13px] text-[#E5483B]">{errors.hapus}</p>}
                    <div className="grid grid-cols-2 gap-3"><Btn tone="line" onClick={() => setHapus(null)}>Batal</Btn><Btn tone="danger" onClick={() => router.delete(`/customer/${hapus.id}`, { onSuccess: () => setHapus(null) })}>Hapus</Btn></div>
                </Modal>
            )}
        </AppLayout>
    );
}
