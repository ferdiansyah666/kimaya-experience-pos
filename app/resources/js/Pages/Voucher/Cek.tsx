import { Head, Link, router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import Qr from '@/Components/Qr';
import ScanKode from '@/Components/ScanKode';
import { Btn, Field, Icon, Modal, Th, zebra } from '@/Components/ui';
import { hpTampil, rp } from '@/lib/format';
import type { SharedProps } from '@/types';
import { StateBadge, VoucherLayout, type State } from './shared';

type Detail = {
    id: number; code: string; name: string; state: State; nilai: string; sekali: string; layanan: string; cabang: string; min: number | null; syarat: string | null;
    asal: { jenis: 'Dijual'; invoice: string; sale_id: number } | { jenis: 'Gratis'; oleh: string; alasan: string | null };
    terbit: string; issuer: string; berlaku: string; pembeli: { name: string | null; phone: string | null };
    dibatalkan: { at: string; alasan: string | null } | null;
    pakai: { id: number; tanggal: string; jam: string; branch: string; invoice: string; customer: string | null; phone: string | null; amount: number; void: boolean }[];
    bisaBatal: boolean;
};
type Props = { kode: string; detail: Detail | null; galat: string | null; terakhir: { code: string; name: string; state: State }[] };

const Info = ({ label, children }: { label: string; children: React.ReactNode }) => <div><div className="text-[12px] text-[#8C8C8C]">{label}</div><div className="text-[14px] font-semibold">{children}</div></div>;

export default function Cek({ kode, detail: d, galat, terakhir }: Props) {
    const { errors } = usePage<SharedProps>().props;
    const [input, setInput] = useState(kode);
    const [scan, setScan] = useState(false);
    const [batal, setBatal] = useState(false);
    const [alasan, setAlasan] = useState('');
    const cari = (k: string) => router.get('/voucher/cek', { kode: k }, { preserveState: true });

    return (
        <VoucherLayout sub="Cek status kode tanpa membuka kasir">
            <Head title="Cek voucher" />
            <div className="grid grid-cols-1 lg:grid-cols-[380px_minmax(0,1fr)] items-start gap-5">
                <section className="rounded-3xl bg-white p-6">
                    <h2 className="text-[17px] font-semibold">Kode voucher</h2>
                    <p className="text-[12px] text-[#8C8C8C]">Ketik kode atau scan QR (scanner USB / kamera)</p>
                    <form onSubmit={(e) => { e.preventDefault(); cari(input); }}>
                        <div className="relative mt-3">
                            <input autoFocus value={input} onChange={(e) => setInput(e.target.value)} placeholder="Kode voucher" className="h-14 w-full rounded-2xl border-2 border-pri bg-white pl-4 pr-16 font-mono text-[16px] font-semibold uppercase outline-none" />
                            <button type="button" onClick={() => setScan(true)} title="Scan QR" className="absolute right-2 top-2 grid size-10 place-items-center rounded-xl bg-pri-tint text-pri"><Icon name="scan" /></button>
                        </div>
                        <Btn className="mt-3 !h-12 w-full">Cek voucher</Btn>
                    </form>
                    {galat && <p className="mt-3 rounded-xl bg-[#FDE8E6] p-3 text-[13px] text-[#E5483B]">{galat}</p>}

                    {terakhir.length > 0 && (
                        <>
                            <div className="mt-6 text-[13px] font-semibold text-[#8C8C8C]">Baru dicek</div>
                            <div className="mt-2 space-y-1">
                                {terakhir.map((t) => (
                                    <button key={t.code} onClick={() => { setInput(t.code); cari(t.code); }} className={`flex w-full items-center justify-between rounded-xl px-3 py-2.5 text-left ${t.code === d?.code ? 'bg-pri-tint' : 'hover:bg-[#F7F7F7]'}`}>
                                        <span><span className="block font-mono text-[13px] font-semibold">{t.code}</span><span className="text-[11px] text-[#8C8C8C]">{t.name}</span></span>
                                        <StateBadge state={t.state} />
                                    </button>
                                ))}
                            </div>
                        </>
                    )}
                </section>

                <section className="rounded-3xl bg-white p-6">
                    {!d ? (
                        <div className="grid h-72 place-items-center text-center text-[14px] text-[#8C8C8C]">Masukkan atau scan kode voucher untuk melihat statusnya.</div>
                    ) : (
                        <>
                            <div className="flex items-start justify-between">
                                <div>
                                    <div className="flex items-center gap-3"><h2 className="font-mono text-[24px] font-semibold">{d.code}</h2><StateBadge state={d.state} /></div>
                                    <p className="text-[13px] text-[#8C8C8C]">{d.name} &middot; {d.sekali}</p>
                                </div>
                                <Qr value={d.code} size={88} />
                            </div>
                            <div className="mt-5 grid grid-cols-1 sm:grid-cols-2 gap-x-8 gap-y-4">
                                <Info label="Tipe & nilai">{d.nilai}</Info>
                                <Info label="Berlaku untuk">{d.layanan}</Info>
                                <Info label="Cabang berlaku">{d.cabang}</Info>
                                <Info label="Asal">{d.asal.jenis === 'Dijual' ? <>Dijual &middot; <Link href={`/customer/faktur/${d.asal.sale_id}`} className="text-pri">{d.asal.invoice}</Link></> : <>Gratis &middot; oleh {d.asal.oleh}{d.asal.alasan && <span className="block text-[12px] font-normal text-[#8C8C8C]">{d.asal.alasan}</span>}</>}</Info>
                                <Info label="Diterbitkan">{d.terbit} &middot; oleh {d.issuer}</Info>
                                <Info label="Berlaku sampai"><span className={d.state === 'expired' ? 'text-[#E5483B]' : ''}>{d.berlaku}</span></Info>
                                <Info label={d.asal.jenis === 'Dijual' ? 'Pembeli' : 'Penerima'}>{d.pembeli.name ?? '-'}{d.pembeli.phone && <> &middot; {hpTampil(d.pembeli.phone)}</>}</Info>
                                <Info label="Minimal transaksi">{d.min ? rp(d.min) : '-'}</Info>
                                {d.syarat && <div className="sm:col-span-2"><Info label="Syarat"><span className="whitespace-pre-line">{d.syarat}</span></Info></div>}
                            </div>
                            {d.dibatalkan && <p className="mt-4 rounded-xl bg-[#FDE8E6] p-3 text-[13px] text-[#E5483B]">Dibatalkan {d.dibatalkan.at}{d.dibatalkan.alasan && `: ${d.dibatalkan.alasan}`}</p>}

                            <h3 className="mt-6 text-[15px] font-semibold">Pemakaian</h3>
                            <div className="overflow-x-auto"><table className="mt-2 w-full border-separate border-spacing-0 text-[13px]">
                                <thead><tr><Th>No</Th><Th>Tanggal</Th><Th>Cabang</Th><Th>Invoice</Th><Th>Customer</Th><Th>Potongan</Th></tr></thead>
                                <tbody>
                                    {d.pakai.length === 0 && <tr><td colSpan={6} className="px-4 py-6 text-center text-[#8C8C8C]">Belum pernah dipakai.</td></tr>}
                                    {d.pakai.map((p, i) => (
                                        <tr key={p.id} className={zebra(i)}>
                                            <td className="px-4 py-3 text-[#8C8C8C]">{i + 1}</td>
                                            <td className="whitespace-nowrap px-4 py-3">{p.tanggal} {p.jam}</td>
                                            <td className="px-4 py-3">{p.branch}</td>
                                            <td className="px-4 py-3"><Link href={`/customer/faktur/${p.id}`} className="font-semibold text-pri">{p.invoice}</Link>{p.void && <span className="ml-2 text-[11px] text-[#E5483B]">void, kode dikembalikan</span>}</td>
                                            <td className="px-4 py-3">{p.customer ?? 'Umum'}{p.phone && <div className="whitespace-nowrap text-[11px] text-[#8C8C8C]">{hpTampil(p.phone)}</div>}</td>
                                            <td className="px-4 py-3 font-semibold">{rp(p.amount)}</td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table></div>

                            <div className="mt-5 flex items-center justify-between gap-6 border-t border-[#EEE] pt-4">
                                <p className="text-[12px] text-[#8C8C8C]">Kode yang sudah dipakai tidak bisa dibatalkan. Bila faktur pemakaian di-void, kode kembali aktif.</p>
                                {d.bisaBatal && <Btn tone="danger" className="shrink-0" onClick={() => setBatal(true)}>Batalkan kode</Btn>}
                            </div>
                        </>
                    )}
                </section>
            </div>

            {scan && <ScanKode onClose={() => setScan(false)} onKode={(k) => { setScan(false); setInput(k); cari(k); }} />}
            {batal && d && (
                <Modal title="Batalkan kode?" sub={`${d.code} · ${d.name}`} onClose={() => setBatal(false)}>
                    <Field label="Alasan (wajib)" error={errors.reason}><input value={alasan} onChange={(e) => setAlasan(e.target.value)} className="h-11 w-full rounded-xl border border-[#E4E4E4] px-4 text-[14px] outline-none focus:border-pri" /></Field>
                    <p className="mt-2 text-[12px] text-[#8C8C8C]">Kode yang dibatalkan tidak bisa dipakai lagi. Tindakan ini tercatat di audit log.</p>
                    <div className="mt-5 grid grid-cols-2 gap-3">
                        <Btn tone="line" onClick={() => setBatal(false)}>Kembali</Btn>
                        <Btn tone="danger" disabled={alasan.trim().length < 3} onClick={() => router.post(`/voucher/kode/${d.id}/batal`, { reason: alasan }, { preserveScroll: true, onSuccess: () => { setBatal(false); setAlasan(''); } })}>Batalkan kode</Btn>
                    </div>
                </Modal>
            )}
        </VoucherLayout>
    );
}
