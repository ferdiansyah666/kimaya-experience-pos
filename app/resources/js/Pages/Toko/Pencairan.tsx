import { Head, router, useForm } from '@inertiajs/react';
import { useState } from 'react';
import { Tabs } from '@/Components/Filter';
import { Badge, Btn, Field, inputCls, Modal, Pager, Th, zebra } from '@/Components/ui';
import { hpTampil, rp, tglLokal } from '@/lib/format';
import type { Paged } from '@/types';
import { TokoLayout } from './shared';

type Payout = { id: number; amount: number; bank_name: string; account_number: string; account_name: string; status: string; requested_at: string; decided_at: string | null; decision_note: string | null; reference: string | null; done_at: string | null; code: string; name: string; phone: string };
type Props = { payouts: Paged<Payout>; status: string | null; counts: Record<string, number> };

const NADA: Record<string, { label: string; tone: 'green' | 'gold' | 'red' | 'grey' | 'blue' }> = {
    diajukan: { label: 'Menunggu keputusan', tone: 'gold' }, disetujui: { label: 'Disetujui, belum ditransfer', tone: 'blue' }, selesai: { label: 'Sudah ditransfer', tone: 'green' }, ditolak: { label: 'Ditolak', tone: 'red' },
};

// Alur: diajukan -> disetujui -> (Admin transfer manual) -> selesai. Ditolak mengembalikan saldo anggota.
export default function Pencairan({ payouts, status, counts }: Props) {
    const [modal, setModal] = useState<{ jenis: 'tolak' | 'selesai'; p: Payout } | null>(null);
    const [galat, setGalat] = useState<string | null>(null);
    const n = (k: string) => counts[k] ?? 0;
    const setujui = (p: Payout) => {
        if (confirm(`Setujui pencairan ${rp(p.amount)} untuk ${p.name}? Setelah itu transfer manual ke rekeningnya, lalu tandai selesai.`)) { setGalat(null); router.post(`/toko/pencairan/${p.id}/setujui`, {}, { preserveScroll: true, onError: (e) => setGalat(Object.values(e)[0] as string) }); }
    };

    return (
        <TokoLayout sub="Pengajuan pencairan komisi anggota Circle. Transfer dilakukan manual, lalu ditandai selesai di sini.">
            <Head title="Pencairan Circle" />
            {galat && <div className="mb-4 rounded-2xl bg-[#FDE8E6] px-5 py-3 text-[13px] text-[#E5483B]">{galat}</div>}
            <section className="rounded-3xl bg-white p-6">
                <Tabs param="status" value={status} items={[
                    { key: null, label: 'Semua', n: n('all') }, { key: 'diajukan', label: 'Menunggu keputusan', n: n('diajukan') }, { key: 'disetujui', label: 'Perlu ditransfer', n: n('disetujui') },
                    { key: 'selesai', label: 'Selesai', n: n('selesai') }, { key: 'ditolak', label: 'Ditolak', n: n('ditolak') },
                ]} />
                <div className="mt-4 overflow-x-auto"><table className="w-full border-separate border-spacing-0 text-[13px]">
                    <thead><tr><Th className="w-12">No</Th><Th>Anggota</Th><Th>Jumlah</Th><Th>Rekening tujuan</Th><Th>Status</Th><Th>Diajukan</Th><Th>Aksi</Th></tr></thead>
                    <tbody>
                        {payouts.rows.length === 0 && <tr><td colSpan={7} className="px-4 py-10 text-center text-[#8C8C8C]">{status ? 'Tidak ada pencairan dengan status ini.' : 'Belum ada pengajuan pencairan.'}</td></tr>}
                        {payouts.rows.map((p, i) => (
                            <tr key={p.id} className={zebra(i)}>
                                <td className="px-4 py-3 text-[#8C8C8C]">{(payouts.page - 1) * payouts.per + i + 1}</td>
                                <td className="px-4 py-3"><div className="font-semibold">{p.name}</div><div className="text-[12px] text-[#8C8C8C]">{p.code} &middot; {hpTampil(p.phone)}</div></td>
                                <td className="whitespace-nowrap px-4 py-3 font-semibold">{rp(p.amount)}</td>
                                <td className="px-4 py-3"><div className="font-semibold">{p.bank_name} {p.account_number}</div><div className="text-[12px] text-[#8C8C8C]">a/n {p.account_name}</div></td>
                                <td className="px-4 py-3"><Badge tone={NADA[p.status].tone}>{NADA[p.status].label}</Badge>
                                    {p.decision_note && <div className="mt-1 max-w-[220px] text-[12px] text-[#8C8C8C]">{p.decision_note}</div>}
                                    {p.reference && <div className="mt-1 max-w-[220px] text-[12px] text-[#8C8C8C]">Ref: {p.reference}</div>}</td>
                                <td className="whitespace-nowrap px-4 py-3">{tglLokal(p.requested_at, true)}</td>
                                <td className="px-4 py-3"><div className="flex flex-wrap gap-2">
                                    {p.status === 'diajukan' && <button onClick={() => setujui(p)} className="rounded-full border border-[#DADADA] px-3 py-1 text-[12px] font-semibold">Setujui</button>}
                                    {p.status === 'disetujui' && <button onClick={() => setModal({ jenis: 'selesai', p })} className="rounded-full border border-[#DADADA] px-3 py-1 text-[12px] font-semibold">Tandai sudah ditransfer</button>}
                                    {(p.status === 'diajukan' || p.status === 'disetujui') && <button onClick={() => setModal({ jenis: 'tolak', p })} className="rounded-full border border-[#DADADA] px-3 py-1 text-[12px] font-semibold">Tolak</button>}
                                </div></td>
                            </tr>
                        ))}
                    </tbody>
                </table></div>
                <Pager total={payouts.total} page={payouts.page} per={payouts.per} noun="pencairan" />
            </section>
            {modal && <Putusan jenis={modal.jenis} p={modal.p} onClose={() => setModal(null)} />}
        </TokoLayout>
    );
}

function Putusan({ jenis, p, onClose }: { jenis: 'tolak' | 'selesai'; p: Payout; onClose: () => void }) {
    const f = useForm({ catatan: '' });
    const tolak = jenis === 'tolak';
    const err = f.errors as Record<string, string>;

    return (
        <Modal title={tolak ? `Tolak pencairan ${p.name}` : 'Tandai sudah ditransfer'} sub={tolak ? `Saldo ${rp(p.amount)} dikembalikan ke anggota. Alasan tampil di aplikasi member.` : `Pastikan ${rp(p.amount)} sudah masuk ke ${p.bank_name} ${p.account_number} a/n ${p.account_name}.`} onClose={onClose}>
            <form onSubmit={(e) => { e.preventDefault(); f.post(`/toko/pencairan/${p.id}/${jenis}`, { preserveScroll: true, onSuccess: onClose }); }} className="space-y-3">
                <Field label={tolak ? 'Alasan' : 'Referensi transfer (opsional)'} error={f.errors.catatan ?? err.note} hint={tolak ? undefined : 'Contoh: BCA 23 Des 10.05.'}><input className={inputCls} value={f.data.catatan} onChange={(e) => f.setData('catatan', e.target.value)} /></Field>
                {err.payout && <div className="text-[12px] text-[#E5483B]">{err.payout}</div>}
                <div className="grid grid-cols-2 gap-3 pt-2"><Btn type="button" tone="line" onClick={onClose}>Batal</Btn><Btn disabled={f.processing || (tolak && f.data.catatan.trim().length < 3)}>{tolak ? 'Tolak pencairan' : 'Tandai selesai'}</Btn></div>
            </form>
        </Modal>
    );
}
