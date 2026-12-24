import { Head, Link, router, usePage } from '@inertiajs/react';
import { Copy, CopyPlus, Eye, Pencil, Trash2, Users } from 'lucide-react';
import { useState } from 'react';
import { Cari, visit } from '@/Components/Filter';
import { Badge, Btn, Modal, Pager, Th, zebra } from '@/Components/ui';
import { toast } from '@/Components/Toaster';
import { num, rpRingkas } from '@/lib/format';
import type { Paged, SharedProps } from '@/types';
import { JENIS, Kpi, TerbitGratis, TIPE, VoucherLayout, type Aktif, type Jenis, type Tipe } from './shared';

export type Row = { id: number; kind: Exclude<Jenis, 'compliment'>; channel: 'both' | 'online' | 'pos'; quota: number | null; terpakai: number; link: string | null; pakai: string; name: string; type: Tipe; value: number | null; max_discount: number | null; sell_price: number | null; min_amount: number | null; max_amount: number | null; compliment: boolean; masa: string; layanan: string; cabang: string; category: string | null; status: keyof typeof STATUS };
type Props = {
    templates: Paged<Row>;
    filter: { q: string; tipe: Tipe | 'compliment' | null; jenis: string | null; kategori: string; status: string | null };
    kategoris: string[];
    stats: { aktif: number; semua: number; kodeAktif: number; pakaiBulan: number; potonganBulan: number; belumTerpakai: number };
    aktif: Aktif[];
};

export const STATUS = { aktif: ['Aktif', 'green'], nonaktif: ['Nonaktif', 'grey'], kedaluwarsa: ['Kedaluwarsa', 'red'] } as const;
export const JENIS_WARNA = { sold: 'green', link: 'blue', personal: 'purple' } as const;
export const salinLink = (url: string) => navigator.clipboard.writeText(url).then(() => toast('Link voucher disalin.'), () => toast(`Browser menolak menyalin. Salin manual: ${url}`, 'gagal'));

const ikon = 'grid size-9 shrink-0 place-items-center rounded-lg text-[#5F5F5F] hover:bg-[#ECECEC]';

export default function Template({ templates, filter, kategoris, stats, aktif }: Props) {
    const { can, errors } = usePage<SharedProps>().props;
    const [hapus, setHapus] = useState<Row | null>(null);
    const saring = filter.q || filter.jenis || filter.tipe || filter.kategori || filter.status;
    const sel = 'h-10 rounded-full bg-[#F4F4F4] px-4 text-[13px] font-medium outline-none';

    return (
        <VoucherLayout sub="Template voucher, kode terbit, dan cek kode" action={can.voucherKelola && <><Link href="/voucher/impor" className="grid h-12 place-items-center rounded-full border-[1.5px] border-pri bg-white px-7 text-[14px] font-semibold text-pri">Impor / ekspor</Link><TerbitGratis aktif={aktif} /><Link href="/voucher/template/baru" className="grid h-12 place-items-center rounded-full bg-pri px-7 text-[14px] font-semibold text-white">+ Tambah voucher</Link></>}>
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
                        <select value={filter.kategori} onChange={(e) => visit({ kategori: e.target.value || null })} aria-label="Saring kategori" className={sel}><option value="">Semua kategori</option>{kategoris.map((k) => <option key={k} value={k}>{k}</option>)}</select>
                        <select value={filter.jenis ?? ''} onChange={(e) => visit({ jenis: e.target.value || null })} aria-label="Saring jenis" className={sel}><option value="">Semua jenis</option>{(['sold', 'link', 'personal'] as const).map((j) => <option key={j} value={j}>{JENIS[j][0]}</option>)}</select>
                        <select aria-label="Saring tipe" value={filter.tipe ?? ''} onChange={(e) => visit({ tipe: e.target.value || null })} className={sel}><option value="">Semua tipe</option>{(Object.keys(TIPE) as Tipe[]).map((t) => <option key={t} value={t}>{TIPE[t][0]}</option>)}<option value="compliment">E-Gift Compliment</option></select>
                        <select value={filter.status ?? ''} onChange={(e) => visit({ status: e.target.value || null })} aria-label="Saring status" className={sel}><option value="">Semua status</option>{Object.entries(STATUS).map(([k, v]) => <option key={k} value={k}>{v[0]}</option>)}</select>
                        {saring && <Link href="/voucher/template" className="text-[13px] text-[#5F5F5F] underline">Atur ulang</Link>}
                    </div>
                </div>
                <div className="overflow-x-auto">
                    <table className="w-full border-separate border-spacing-0 text-[13px]">
                        <thead><tr><Th className="!px-3">No</Th><Th className="!px-3">Nama</Th><Th className="!px-3">Kategori</Th><Th className="!px-3">Jenis</Th><Th className="!px-3">Tipe</Th><Th className="!px-3">Terbit</Th><Th className="!px-3">Status</Th><Th className="!px-3">Link</Th><Th className="!px-3">Aksi</Th></tr></thead>
                        <tbody>
                            {templates.rows.length === 0 && <tr><td colSpan={9} className="px-3 py-10 text-center text-[#8C8C8C]">Tidak ada voucher ditemukan.</td></tr>}
                            {templates.rows.map((t, i) => (
                                <tr key={t.id} className={zebra(i)}>
                                    <td className="px-3 py-3 text-[#8C8C8C]">{(templates.page - 1) * templates.per + i + 1}</td>
                                    <td className="px-3 py-3 text-[14px] font-semibold">{t.name}</td>
                                    <td className="px-3 py-3">{t.category ? <Badge tone="grey">{t.category}</Badge> : <span className="text-[#8C8C8C]">-</span>}</td>
                                    <td className="px-3 py-3">{t.compliment ? <Badge tone="gold">Compliment</Badge> : <Badge tone={JENIS_WARNA[t.kind]}>{JENIS[t.kind][0]}</Badge>}</td>
                                    <td className="whitespace-nowrap px-3 py-3">{TIPE[t.type][0]}</td>
                                    <td className="whitespace-nowrap px-3 py-3">{num(t.terpakai)}{t.quota !== null && `/${num(t.quota)}`}</td>
                                    <td className="px-3 py-3"><Badge tone={STATUS[t.status][1]}>{STATUS[t.status][0]}</Badge></td>
                                    <td className="px-3 py-3">{t.link ? (
                                        <div className="flex items-center gap-1">
                                            <input readOnly value={t.link} aria-label={`Link ${t.name}`} onFocus={(e) => e.target.select()} className="h-9 w-44 rounded-lg border border-[#DADADA] bg-white px-3 text-[12px] text-[#5F5F5F] outline-none" />
                                            <button onClick={() => salinLink(t.link!)} aria-label={`Salin link ${t.name}`} title="Salin link" className={ikon}><Copy size={16} /></button>
                                        </div>
                                    ) : '-'}</td>
                                    <td className="px-3 py-3"><div className="flex gap-0.5">
                                        <Link href={`/voucher/template/${t.id}/detail`} aria-label={`Detail ${t.name}`} title="Detail" className={ikon}><Eye size={18} /></Link>
                                        {can.voucherKelola && <>
                                            {t.compliment && <Link href={`/voucher/template/${t.id}/penerima`} aria-label={`Penerima ${t.name}`} title="Penerima" className={ikon}><Users size={18} /></Link>}
                                            <Link href={`/voucher/template/${t.id}`} aria-label={`Edit ${t.name}`} title="Edit" className={ikon}><Pencil size={18} /></Link>
                                            <Link href={`/voucher/template/baru?salin=${t.id}`} aria-label={`Salin voucher ${t.name}`} title="Salin voucher" className={ikon}><CopyPlus size={18} /></Link>
                                            <button onClick={() => setHapus(t)} aria-label={`Hapus ${t.name}`} title="Hapus" className="grid size-9 place-items-center rounded-lg text-[#E5483B] hover:bg-[#FDE8E6]"><Trash2 size={18} /></button>
                                        </>}
                                    </div></td>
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
