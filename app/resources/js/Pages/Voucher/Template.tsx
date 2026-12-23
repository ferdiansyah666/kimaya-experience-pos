import { Head, Link, router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { Cari, visit } from '@/Components/Filter';
import { Badge, Btn, Modal, Pager, Th, zebra } from '@/Components/ui';
import { toast } from '@/Components/Toaster';
import { num, rp, rpRingkas } from '@/lib/format';
import type { Paged, SharedProps } from '@/types';
import { JENIS, Kpi, nilaiTeks, TerbitGratis, TIPE, tipeBadge, VoucherLayout, type Aktif, type Jenis, type Tipe } from './shared';

type Row = { id: number; kind: Exclude<Jenis, 'compliment'>; channel: 'both' | 'online' | 'pos'; quota: number | null; terpakai: number; link: string | null; pakai: string; name: string; type: Tipe; value: number | null; max_discount: number | null; sell_price: number | null; min_amount: number | null; max_amount: number | null; compliment: boolean; masa: string; layanan: string; cabang: string; is_active: boolean };
type Props = {
    templates: Paged<Row>;
    filter: { q: string; tipe: Tipe | 'compliment' | null; jenis: string | null };
    stats: { aktif: number; semua: number; kodeAktif: number; pakaiBulan: number; potonganBulan: number; belumTerpakai: number };
    aktif: Aktif[];
};

const KANAL = { both: 'Kasir dan online', online: 'Online saja', pos: 'Kasir saja' };
const salinLink = (url: string) => navigator.clipboard.writeText(url).then(() => toast('Link klaim disalin.'), () => toast(`Browser menolak menyalin. Salin manual: ${url}`, 'gagal'));

export default function Template({ templates, filter, stats, aktif }: Props) {
    const { can, errors } = usePage<SharedProps>().props;
    const [hapus, setHapus] = useState<Row | null>(null);
    const sel = 'h-10 rounded-full bg-[#F4F4F4] px-4 text-[13px] font-medium outline-none';

    return (
        <VoucherLayout sub="Template voucher, kode terbit, dan cek kode" action={can.voucherKelola && <><TerbitGratis aktif={aktif} /><Link href="/voucher/template/baru" className="grid h-12 place-items-center rounded-full bg-pri px-7 text-[14px] font-semibold text-white">+ Tambah voucher</Link></>}>
            <Head title="Voucher" />
            <div className="grid grid-cols-2 lg:grid-cols-4 gap-3 sm:gap-5">
                <Kpi label="Template aktif" value={num(stats.aktif)} sub={`dari ${stats.semua} template`} tint="bg-pri">T</Kpi>
                <Kpi label="Kode aktif" value={num(stats.kodeAktif)} sub="belum dipakai, belum kedaluwarsa" tint="bg-[#2EAE74]">K</Kpi>
                <Kpi label="Terpakai bulan ini" value={num(stats.pakaiBulan)} sub={`${rpRingkas(stats.potonganBulan)} potongan`} tint="bg-[#F5B731]">P</Kpi>
                <Kpi label="Nilai belum terpakai" value={rpRingkas(stats.belumTerpakai)} sub="harga jual voucher yang dijual" tint="bg-[#E5483B]">Rp</Kpi>
            </div>

            <section className="mt-5 rounded-3xl bg-white p-6">
                <div className="mb-4 flex flex-wrap items-center justify-between gap-3">
                    <h2 className="text-[17px] font-semibold">Template voucher</h2>
                    <div className="flex flex-wrap items-center gap-3">
                        <Cari initial={filter.q} placeholder="Cari nama voucher" />
                        <select value={filter.jenis ?? ''} onChange={(e) => visit({ jenis: e.target.value || null })} aria-label="Saring jenis" className={sel}><option value="">Semua jenis</option>{(['sold', 'link', 'personal'] as const).map((j) => <option key={j} value={j}>{JENIS[j][0]}</option>)}</select>
                        <select aria-label="Saring tipe" value={filter.tipe ?? ''} onChange={(e) => visit({ tipe: e.target.value || null })} className={sel}><option value="">Semua tipe</option>{(Object.keys(TIPE) as Tipe[]).map((t) => <option key={t} value={t}>{TIPE[t][0]}</option>)}<option value="compliment">E-Gift Compliment</option></select>
                    </div>
                </div>
                <div className="overflow-x-auto">
                    <table className="w-full border-separate border-spacing-0 text-[13px]">
                        <thead><tr><Th className="!px-3">No</Th><Th className="!px-3">Nama voucher</Th><Th className="!px-3">Jenis</Th><Th className="!px-3">Tipe</Th><Th className="!px-3">Nilai</Th><Th className="!px-3">Berlaku untuk</Th><Th className="!px-3">Harga jual</Th><Th className="!px-3">Kuota</Th><Th className="!px-3">Masa berlaku</Th><Th className="!px-3">Cabang</Th><Th className="!px-3">Status</Th>{can.voucherKelola && <Th className="!px-3">Aksi</Th>}</tr></thead>
                        <tbody>
                            {templates.rows.length === 0 && <tr><td colSpan={12} className="px-3 py-10 text-center text-[#8C8C8C]">Belum ada template voucher.</td></tr>}
                            {templates.rows.map((t, i) => (
                                <tr key={t.id} className={zebra(i)}>
                                    <td className="px-3 py-3 text-[#8C8C8C]">{(templates.page - 1) * templates.per + i + 1}</td>
                                    <td className="px-3 py-3 text-[14px] font-semibold">{t.name}</td>
                                    <td className="whitespace-nowrap px-3 py-3">{t.compliment ? 'Compliment' : JENIS[t.kind][0]}{t.kind === 'sold' && <div className="text-[11px] text-[#8C8C8C]">{KANAL[t.channel]}</div>}</td>
                                    <td className="px-3 py-3">{tipeBadge(t.type, t.compliment)}</td>
                                    <td className="whitespace-nowrap px-3 py-3">{t.type === 'gift' ? (t.min_amount === t.max_amount ? rp(Number(t.min_amount)) : `${rp(Number(t.min_amount))} - ${rp(Number(t.max_amount))}`) : t.compliment ? '1x treatment' : nilaiTeks(t.type, t.value, t.max_discount)}{t.pakai && <div className="text-[11px] text-[#8C8C8C]">{t.pakai}</div>}</td>
                                    <td className="max-w-[200px] px-3 py-3 text-[#5F5F5F]">{t.layanan}</td>
                                    <td className="whitespace-nowrap px-3 py-3">{t.compliment ? <span className="text-[#8C8C8C]">Gratis (compliment)</span> : t.type === 'gift' ? (t.min_amount === t.max_amount ? rp(Number(t.min_amount)) : 'Sesuai nominal') : t.sell_price !== null ? rp(t.sell_price) : <span className="text-[#8C8C8C]">Gratis</span>}</td>
                                    <td className="whitespace-nowrap px-3 py-3 text-[#5F5F5F]">{t.quota !== null ? `${num(t.terpakai)} dari ${num(t.quota)}` : '-'}</td>
                                    <td className="whitespace-nowrap px-3 py-3 text-[#5F5F5F]">{t.masa}</td>
                                    <td className="max-w-[160px] px-3 py-3 text-[#5F5F5F]">{t.cabang}</td>
                                    <td className="px-3 py-3"><Badge tone={t.is_active ? 'green' : 'grey'}>{t.is_active ? 'Aktif' : 'Nonaktif'}</Badge></td>
                                    {can.voucherKelola && (
                                        <td className="px-3 py-3"><div className="flex gap-1.5">
                                            {t.compliment && <Link href={`/voucher/template/${t.id}/penerima`} className="rounded-full bg-pri px-3 py-1 text-[12px] font-semibold text-white">Penerima</Link>}
                                            {t.link && <button onClick={() => salinLink(t.link!)} className="whitespace-nowrap rounded-full bg-pri px-3 py-1 text-[12px] font-semibold text-white">Salin link</button>}
                                            <Link href={`/voucher/template/baru?salin=${t.id}`} className="rounded-full border border-[#DADADA] px-3 py-1 text-[12px] font-semibold">Salin</Link>
                                            <Link href={`/voucher/template/${t.id}`} className="rounded-full border border-[#DADADA] px-3 py-1 text-[12px] font-semibold">Edit</Link>
                                            <button onClick={() => setHapus(t)} className="rounded-full bg-[#FDE8E6] px-3 py-1 text-[12px] font-semibold text-[#E5483B]">Hapus</button>
                                        </div></td>
                                    )}
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
                <Pager total={templates.total} page={templates.page} per={templates.per} noun="template" />
            </section>

            {hapus && (
                <Modal title="Hapus template?" sub={hapus.name} onClose={() => setHapus(null)}>
                    {errors.hapus && <p className="mb-3 rounded-xl bg-[#FDE8E6] p-3 text-[13px] text-[#E5483B]">{errors.hapus}</p>}
                    <p className="text-[14px] text-[#5F5F5F]">Template yang sudah punya kode tidak bisa dihapus, nonaktifkan lewat Edit.</p>
                    <div className="mt-5 grid grid-cols-2 gap-3">
                        <Btn tone="line" onClick={() => setHapus(null)}>Batal</Btn>
                        <Btn tone="danger" onClick={() => router.delete(`/voucher/template/${hapus.id}`, { preserveScroll: true, onSuccess: () => setHapus(null) })}>Hapus</Btn>
                    </div>
                </Modal>
            )}
        </VoucherLayout>
    );
}
