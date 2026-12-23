import { Head, Link, usePage } from '@inertiajs/react';
import { Cari } from '@/Components/Filter';
import { Badge, Btn, Pager, Th, zebra } from '@/Components/ui';
import { hpTampil, num, rp } from '@/lib/format';
import type { Paged, SharedProps } from '@/types';
import { JENIS, Kpi, nilaiTeks, StateBadge, TIPE, VoucherLayout, type State } from './shared';
import { JENIS_WARNA, salinLink, STATUS, type Row } from './Template';

type Kode = { id: number; code: string; balance: number | null; uses_left: number | null; source: 'sold' | 'free'; state: State; who: string | null; phone: string | null; sale_id: number | null; invoice_no: string | null; issuer: string; terbit: string; berlaku: string; dipakai: string | null };
type Pakai = { id: number; code: string; amount: number; waktu: string; cabang: string; who: string | null; sale_id: number; invoice_no: string };
type Props = {
    voucher: Row & { description: string | null; image: string | null; normal_price: number | null; min_transaction: number | null; dibuat: string; jual: string | null };
    codes: Paged<Kode>;
    pakai: Paged<Pakai>;
    q: string;
    ringkas: { kode: number; pemilik: number; aktif: number; terpakai: number };
};

const KANAL = { both: 'Kasir dan online', online: 'Online saja', pos: 'Kasir saja' };
const td = 'px-3 py-3';

export default function Detail({ voucher: v, codes, pakai, q, ringkas }: Props) {
    const { can } = usePage<SharedProps>().props;
    const dijual = !v.compliment && v.kind === 'sold';
    const info: [string, string][] = [
        ['Nilai', v.type === 'gift' ? (v.min_amount === v.max_amount ? rp(Number(v.min_amount)) : `${rp(Number(v.min_amount))} - ${rp(Number(v.max_amount))}`) : v.type === 'free_treatment' ? 'Gratis treatment' : nilaiTeks(v.type, v.value, v.max_discount)],
        ['Harga jual', !dijual ? 'Gratis' : v.type === 'gift' ? 'Sesuai nominal' : rp(Number(v.sell_price))],
        ...(v.normal_price ? [['Harga coret', rp(Number(v.normal_price))] as [string, string]] : []),
        ...(dijual ? [['Dijual lewat', KANAL[v.channel]] as [string, string], ['Kuota', v.quota === null ? 'Tanpa batas' : `${num(v.terpakai)} dari ${num(v.quota)}`] as [string, string]] : []),
        ...(v.jual ? [['Masa jual / klaim', v.jual] as [string, string]] : []),
        ['Masa berlaku', v.masa],
        ['Pemakaian', v.type === 'gift' ? 'Sampai saldo habis' : v.pakai || 'Sekali pakai'],
        ...(v.min_transaction ? [['Minimal transaksi', rp(Number(v.min_transaction))] as [string, string]] : []),
        ['Berlaku untuk', v.layanan], ['Cabang', v.cabang], ['Kategori', v.category ?? '-'], ['Dibuat', v.dibuat],
    ];

    return (
        <VoucherLayout sub={v.name} action={<div className="flex flex-wrap gap-3">
            <Link href="/voucher/template" className="grid h-12 place-items-center rounded-full border border-[#DADADA] bg-white px-7 text-[14px] font-semibold">Kembali</Link>
            {can.voucherKelola && <Link href={`/voucher/template/${v.id}`} className="grid h-12 place-items-center rounded-full bg-pri px-7 text-[14px] font-semibold text-white">Edit voucher</Link>}
        </div>}>
            <Head title={v.name} />

            <section className="rounded-3xl bg-white p-6">
                <div className="flex flex-wrap items-center gap-2">
                    <h2 className="mr-2 text-[20px] font-semibold">{v.name}</h2>
                    {v.compliment ? <Badge tone="gold">Compliment</Badge> : <Badge tone={JENIS_WARNA[v.kind]}>{JENIS[v.kind][0]}</Badge>}
                    <Badge tone={TIPE[v.type][1]}>{TIPE[v.type][0]}</Badge>
                    <Badge tone={STATUS[v.status][1]}>{STATUS[v.status][0]}</Badge>
                </div>
                {v.description && <p className="mt-2 max-w-3xl whitespace-pre-line text-[14px] text-[#5F5F5F]">{v.description}</p>}
                <div className="mt-5 flex flex-col gap-6 md:flex-row">
                    {v.image && <img src={v.image} alt="" className="h-48 w-48 shrink-0 rounded-2xl object-cover" />}
                    <dl className="grid flex-1 content-start gap-x-8 gap-y-4 text-[14px] sm:grid-cols-2 xl:grid-cols-3">
                        {info.map(([k, x]) => <div key={k}><dt className="text-[12px] text-[#8C8C8C]">{k}</dt><dd className="mt-0.5 font-medium">{x}</dd></div>)}
                    </dl>
                </div>
                {v.link && <div className="mt-6 flex flex-wrap items-center gap-3">
                    <input readOnly value={v.link} aria-label="Link voucher" onFocus={(e) => e.target.select()} className="h-12 min-w-0 flex-1 rounded-full border border-[#DADADA] px-5 text-[13px] text-[#5F5F5F] outline-none sm:max-w-md" />
                    <Btn tone="line" onClick={() => salinLink(v.link!)}>Salin link</Btn>
                    <a href={v.link} target="_blank" rel="noreferrer" className="grid h-12 place-items-center rounded-full border border-[#DADADA] px-6 text-[14px] font-semibold">Buka halaman voucher</a>
                </div>}
            </section>

            <div className="mt-5 grid grid-cols-2 gap-3 sm:gap-5 lg:grid-cols-4">
                <Kpi label="Kode terbit" value={num(ringkas.kode)} sub="semua kode voucher ini" tint="bg-pri">K</Kpi>
                <Kpi label="Pemilik" value={num(ringkas.pemilik)} sub="nomor HP berbeda" tint="bg-[#8B5CF6]">P</Kpi>
                <Kpi label="Belum dipakai" value={num(ringkas.aktif)} sub="masih berlaku" tint="bg-[#2EAE74]">A</Kpi>
                <Kpi label="Sudah habis dipakai" value={num(ringkas.terpakai)} sub="tidak bisa dipakai lagi" tint="bg-[#F5B731]">T</Kpi>
            </div>

            <section className="mt-5 rounded-3xl bg-white p-6">
                <div className="mb-4 flex flex-wrap items-center justify-between gap-3">
                    <h2 className="text-[17px] font-semibold">Pemilik voucher</h2>
                    <Cari initial={q} placeholder="Cari kode, nama, atau no HP" className="w-full sm:w-[280px]" />
                </div>
                <div className="overflow-x-auto">
                    <table className="w-full border-separate border-spacing-0 text-[13px]">
                        <thead><tr>{['No', 'Pemilik', 'Kode', 'Asal', 'Terbit', 'Berlaku s.d.', 'Sisa', 'Status', 'Aksi'].map((h) => <Th key={h} className="!px-3">{h}</Th>)}</tr></thead>
                        <tbody>
                            {codes.rows.length === 0 && <tr><td colSpan={9} className="px-3 py-10 text-center text-[#8C8C8C]">{q ? 'Tidak ada kode yang cocok.' : 'Belum ada yang memiliki voucher ini.'}</td></tr>}
                            {codes.rows.map((c, i) => (
                                <tr key={c.id} className={zebra(i)}>
                                    <td className={`${td} text-[#8C8C8C]`}>{(codes.page - 1) * codes.per + i + 1}</td>
                                    <td className={td}><div className="font-semibold">{c.who ?? '-'}</div><div className="text-[11px] text-[#8C8C8C]">{hpTampil(c.phone)}</div></td>
                                    <td className={`${td} whitespace-nowrap font-mono font-semibold`}>{c.code}</td>
                                    <td className={td}>{c.source === 'sold' && c.sale_id ? <Link href={`/customer/faktur/${c.sale_id}`} className="text-pri">{c.invoice_no}</Link> : c.source === 'sold' ? 'Dibeli' : <span className="text-[#5F5F5F]">Gratis, oleh {c.issuer}</span>}</td>
                                    <td className={`${td} whitespace-nowrap text-[#5F5F5F]`}>{c.terbit}</td>
                                    <td className={`${td} whitespace-nowrap ${c.state === 'expired' ? 'text-[#E5483B]' : 'text-[#5F5F5F]'}`}>{c.berlaku}</td>
                                    <td className={`${td} whitespace-nowrap`}>{c.balance !== null ? rp(c.balance) : c.uses_left !== null ? `${c.uses_left}x` : '-'}</td>
                                    <td className={td}><StateBadge state={c.state} />{c.dipakai && <div className="mt-0.5 text-[11px] text-[#8C8C8C]">{c.dipakai}</div>}</td>
                                    <td className={td}><Link href={`/voucher/cek?kode=${c.code}`} className="rounded-full border border-[#DADADA] px-3 py-1 text-[12px] font-semibold">Detail</Link></td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
                <Pager total={codes.total} page={codes.page} per={codes.per} noun="kode" />
            </section>

            <section className="mt-5 rounded-3xl bg-white p-6">
                <h2 className="mb-4 text-[17px] font-semibold">Riwayat pemakaian</h2>
                <div className="overflow-x-auto">
                    <table className="w-full border-separate border-spacing-0 text-[13px]">
                        <thead><tr>{['No', 'Waktu', 'Dipakai oleh', 'Kode', 'Cabang', 'Faktur', 'Potongan'].map((h) => <Th key={h} className="!px-3">{h}</Th>)}</tr></thead>
                        <tbody>
                            {pakai.rows.length === 0 && <tr><td colSpan={7} className="px-3 py-10 text-center text-[#8C8C8C]">Belum pernah dipakai di kasir.</td></tr>}
                            {pakai.rows.map((r, i) => (
                                <tr key={r.id} className={zebra(i)}>
                                    <td className={`${td} text-[#8C8C8C]`}>{(pakai.page - 1) * pakai.per + i + 1}</td>
                                    <td className={`${td} whitespace-nowrap`}>{r.waktu}</td>
                                    <td className={`${td} font-semibold`}>{r.who ?? '-'}</td>
                                    <td className={`${td} whitespace-nowrap font-mono`}>{r.code}</td>
                                    <td className={td}>{r.cabang}</td>
                                    <td className={td}><Link href={`/customer/faktur/${r.sale_id}`} className="text-pri">{r.invoice_no}</Link></td>
                                    <td className={`${td} whitespace-nowrap`}>{rp(r.amount)}</td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
                <Pager total={pakai.total} page={pakai.page} per={pakai.per} noun="pemakaian" param="hal" />
            </section>
        </VoucherLayout>
    );
}
