import { Head, Link, usePage } from '@inertiajs/react';
import { shortName, type CabangOpt } from '@/Components/CabangScope';
import { visit } from '@/Components/Filter';
import { Badge, Pager, Th, zebra } from '@/Components/ui';
import AppLayout from '@/Layouts/AppLayout';
import { hpTampil, num, rp, rpRingkas, tglPendek } from '@/lib/format';
import type { Paged, SharedProps } from '@/types';
import { Kpi } from '../Voucher/shared';
import { BulanPills, CabangPill } from '@/Pages/Analitik/shared';

type Peran = 'terapis' | 'cs';
// CS (tanpa izin rinci) hanya menerima nama + total komisi; kolom lain tidak dikirim server
type Staf = { id: number; name: string; is_active: number; branch: string; komisi: number; treatment?: number; voucher?: number; member?: number; omzet?: number };
type Baris = { phone?: string | null; id: number; item_name: string; item_type: 'service' | 'product' | 'membership' | 'voucher'; qty: number; net_amount: number; commission_amount: number; commission_label: string | null; commission_corrected: number; sale_id: number; invoice_no: string; sold_at: string; customer: string | null };
type Props = {
    branches: CabangOpt[]; cabang: number; dari: string; sampai: string; peran: Peran;
    kpi: { komisi: number; omzet?: number; treatment?: number; aktif?: number; voucher?: number; member?: number };
    staf: Paged<Staf>; maks: number; terpilih: Staf | null; rincian: Paged<Baris>;
};

const LABEL: Record<Peran, string> = { terapis: 'Terapis', cs: 'CS' };

export default function Komisi({ branches, cabang, dari, sampai, peran, kpi, staf, maks, terpilih, rincian }: Props) {
    const { can } = usePage<SharedProps>().props;
    const rinci = can.komisiRinci;
    const cs = peran === 'cs';
    const ekspor = `/komisi/ekspor?cabang=${cabang}&dari=${dari}&sampai=${sampai}&peran=${peran}`;
    const kolom = rinci ? 5 : 3;

    return (
        <AppLayout
            title="Komisi"
            subtitle={cs ? 'Komisi CS dari penjualan voucher dan Magic Card, untuk CS bertugas di kasir' : 'Komisi terapis dihitung otomatis saat transaksi disimpan'}
            action={
                <>
                    <CabangPill branches={branches} cabang={cabang} semua={false} onChange={(v) => visit({ cabang: v, staf: null })} />
                    <BulanPills dari={dari} sampai={sampai} />
                    <div className="flex h-12 items-center gap-2 rounded-full bg-white px-5 text-[14px] font-medium">
                        <input type="date" value={dari} max={sampai} onChange={(e) => e.target.value && visit({ dari: e.target.value, dpage: null })} className="bg-transparent outline-none" />
                        <span className="text-[#8C8C8C]">s.d.</span>
                        <input type="date" value={sampai} min={dari} onChange={(e) => e.target.value && visit({ sampai: e.target.value, dpage: null })} className="bg-transparent outline-none" />
                    </div>
                    {rinci && <a href={ekspor} className="grid h-12 place-items-center rounded-full border-[1.5px] border-pri bg-white px-7 text-[14px] font-semibold text-pri">Ekspor CSV</a>}
                </>
            }
        >
            <Head title="Komisi" />
            <div className="mb-5 flex flex-wrap items-center gap-3">
                <div className="inline-flex max-w-full overflow-x-auto rounded-full bg-white p-1 *:shrink-0 *:whitespace-nowrap">
                    {(['terapis', 'cs'] as const).map((p) => <button key={p} onClick={() => visit({ peran: p === 'terapis' ? null : p, staf: null })} className={`rounded-full px-6 py-2 text-[14px] ${peran === p ? 'bg-pri font-semibold text-white' : 'font-medium text-[#5F5F5F]'}`}>{LABEL[p]}</button>)}
                </div>
                {rinci && <Link href="/komisi/terapis" className="rounded-full bg-white px-6 py-3 text-[14px] font-medium text-[#5F5F5F]">Komisi per terapis</Link>}
                {rinci && <Link href="/komisi/aturan" className="rounded-full bg-white px-6 py-3 text-[14px] font-medium text-[#5F5F5F]">Aturan komisi</Link>}
            </div>

            {rinci ? (
                <div className="grid grid-cols-2 lg:grid-cols-4 gap-3 sm:gap-5">
                    <Kpi label={`Total komisi ${LABEL[peran]}`} value={rp(kpi.komisi)} sub="faktur selesai, tanpa void" tint="bg-pri">%</Kpi>
                    <Kpi label={cs ? 'Penjualan' : 'Omzet berkomisi'} value={rpRingkas(kpi.omzet ?? 0)} sub={cs ? 'voucher dan Magic Card' : 'nilai baris setelah diskon'} tint="bg-[#2EAE74]">Rp</Kpi>
                    {cs ? <Kpi label="Voucher terjual" value={num(kpi.voucher ?? 0)} sub="lewat kasir" tint="bg-[#F5B731]">V</Kpi> : <Kpi label="Treatment dikerjakan" value={num(kpi.treatment ?? 0)} sub="jumlah layanan" tint="bg-[#F5B731]">T</Kpi>}
                    {cs ? <Kpi label="Magic Card terjual" value={num(kpi.member ?? 0)} sub="member baru" tint="bg-[#E5483B]">M</Kpi> : <Kpi label="Terapis aktif" value={num(kpi.aktif ?? 0)} sub="di cabang ini" tint="bg-[#E5483B]">A</Kpi>}
                </div>
            ) : (
                <div className="grid grid-cols-1 sm:grid-cols-2 gap-3 sm:gap-5 lg:max-w-[50%]">
                    <Kpi label={`Total komisi ${LABEL[peran]}`} value={rp(kpi.komisi)} sub="faktur selesai, tanpa void" tint="bg-pri">%</Kpi>
                </div>
            )}

            <div className={`mt-5 grid grid-cols-1 items-start gap-5 ${rinci ? 'lg:grid-cols-[1fr_400px]' : ''}`}>
                <section className="rounded-3xl bg-white p-6">
                    <h2 className="mb-4 text-[17px] font-semibold">Komisi per {cs ? 'CS' : 'terapis'}</h2>
                    <div className="overflow-x-auto"><table className="w-full border-separate border-spacing-0 text-[13px]">
                        <thead><tr><Th className="w-14">No</Th><Th>{LABEL[peran]}</Th>{rinci && (cs ? <Th>Voucher / Magic Card</Th> : <Th>Treatment</Th>)}{rinci && <Th>{cs ? 'Penjualan' : 'Omzet'}</Th>}<Th className="w-[220px]">Komisi</Th></tr></thead>
                        <tbody>
                            {staf.rows.length === 0 && <tr><td colSpan={kolom} className="px-4 py-10 text-center text-[#8C8C8C]">{cs ? 'Belum ada CS di cabang ini. Tambahkan di menu Terapis, tab CS.' : 'Belum ada terapis di cabang ini.'}</td></tr>}
                            {staf.rows.map((t, i) => (
                                <tr key={t.id} onClick={rinci ? () => visit({ staf: String(t.id), dpage: null }) : undefined} className={`${rinci ? 'cursor-pointer' : ''} ${terpilih?.id === t.id ? 'bg-pri-tint' : zebra(i)}`}>
                                    <td className="px-4 py-3 text-[#8C8C8C]">{(staf.page - 1) * staf.per + i + 1}</td>
                                    <td className="px-4 py-3"><div className="text-[14px] font-semibold">{t.name}{!t.is_active && <span className="ml-2 align-middle"><Badge tone="grey">Nonaktif</Badge></span>}</div><div className="text-[11px] text-[#8C8C8C]">{LABEL[peran]} &middot; {shortName(t.branch)}</div></td>
                                    {rinci && <td className="px-4 py-3">{cs ? `${num(t.voucher ?? 0)} / ${num(t.member ?? 0)}` : num(t.treatment ?? 0)}</td>}
                                    {rinci && <td className="whitespace-nowrap px-4 py-3">{rp(t.omzet ?? 0)}</td>}
                                    <td className="px-4 py-3">
                                        <div className="text-[14px] font-bold">{rp(t.komisi)}</div>
                                        <div className="mt-1 h-1.5 rounded-full bg-[#E4E4E4]"><div className="h-full rounded-full bg-pri" style={{ width: `${Math.round((t.komisi / maks) * 100)}%` }} /></div>
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table></div>
                    <Pager total={staf.total} page={staf.page} per={staf.per} noun={cs ? 'CS' : 'terapis'} />
                </section>

                {rinci && (
                    <section className="rounded-3xl bg-white p-6">
                        {!terpilih && <div className="py-10 text-center text-[13px] text-[#8C8C8C]">Pilih {cs ? 'CS' : 'terapis'} untuk melihat rincian.</div>}
                        {terpilih && (
                            <>
                                <h2 className="text-[17px] font-semibold">Rincian: {terpilih.name}</h2>
                                <div className="text-[12px] text-[#8C8C8C]">{cs ? `${num(terpilih.voucher ?? 0)} voucher · ${num(terpilih.member ?? 0)} Magic Card` : `${num(terpilih.treatment ?? 0)} treatment`} &middot; komisi {rp(terpilih.komisi)}</div>
                                <div className="mt-3">
                                    {rincian.rows.length === 0 && <div className="py-8 text-center text-[13px] text-[#8C8C8C]">Belum ada transaksi di periode ini.</div>}
                                    {rincian.rows.map((r, i) => (
                                        <div key={r.id} className={`py-3 ${i ? 'border-t border-[#EEE]' : ''}`}>
                                            <div className="flex items-start justify-between gap-3">
                                                <div className="text-[14px] font-semibold">{r.qty > 1 ? `${r.qty}x ` : ''}{r.item_name}{r.item_type === 'product' ? ' (produk)' : ''}</div>
                                                <b className="shrink-0 text-[14px]">{rp(r.commission_amount)}</b>
                                            </div>
                                            <div className="text-[11px] text-[#8C8C8C]"><Link href={`/customer/faktur/${r.sale_id}`} className="hover:text-pri">{r.invoice_no}</Link> &middot; {tglPendek(r.sold_at)}{r.customer ? ` · ${r.customer}${r.phone ? ` · ${hpTampil(r.phone)}` : ''}` : ''}</div>
                                            <div className="mt-1 flex items-center justify-between text-[12px]">
                                                <span>Dasar {rp(r.net_amount)}{r.commission_label ? ` · ${r.commission_label}` : ''}</span>
                                                <span className="flex gap-1">
                                                    {r.item_type === 'product' && <Badge tone="green">Produk</Badge>}
                                                    {r.item_type === 'voucher' && <Badge tone="blue">Voucher</Badge>}
                                                    {r.item_type === 'membership' && <Badge tone="gold">Magic Card</Badge>}
                                                    {r.commission_corrected ? <Badge tone="purple">Dikoreksi</Badge> : null}
                                                </span>
                                            </div>
                                        </div>
                                    ))}
                                </div>
                                <Pager total={rincian.total} page={rincian.page} per={rincian.per} noun="baris" param="dpage" compact />
                            </>
                        )}
                    </section>
                )}
            </div>
        </AppLayout>
    );
}
