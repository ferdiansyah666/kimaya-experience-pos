import { Head, useForm } from '@inertiajs/react';
import { Btn, Field, inputCls, Th, zebra } from '@/Components/ui';
import { TokoLayout } from './shared';

const KOLOM = ['bank', 'account_no', 'account_name'] as const;
type Rekening = Record<(typeof KOLOM)[number], string>;
type Props = { s: { expire_hours: number; wa_cs: string; wa_admin: string }; cabangs: { id: number; name: string; rekening: Rekening }[] };

// Rekening cabang tampil di halaman pembayaran pembeli yang memilih cabang itu. Rekening yang tidak dipantau Moota harus dilunasi manual.
export default function Pengaturan({ s, cabangs }: Props) {
    const f = useForm({ expire_hours: s.expire_hours, wa_cs: s.wa_cs ?? '', wa_admin: s.wa_admin, rekening: cabangs.map((c) => ({ id: c.id, ...c.rekening })) });
    const err = f.errors as Record<string, string>;
    const ubah = (i: number, k: keyof Rekening, v: string) => f.setData('rekening', f.data.rekening.map((r, n) => (n === i ? { ...r, [k]: v } : r)));

    return (
        <TokoLayout sub="Rekening transfer tiap cabang, batas waktu bayar, dan nomor WhatsApp.">
            <Head title="Pengaturan Member App" />
            <form onSubmit={(e) => { e.preventDefault(); f.post('/toko/pengaturan', { preserveScroll: true }); }} className="space-y-6 rounded-3xl bg-white p-6">
                <div className="grid max-w-[960px] gap-3 md:grid-cols-3">
                    <Field label="Batas waktu bayar (jam)" error={f.errors.expire_hours} hint="Lewat batas ini pesanan kedaluwarsa dan stok kembali."><input className={inputCls} inputMode="numeric" value={f.data.expire_hours} onChange={(e) => f.setData('expire_hours', Number(e.target.value.replace(/\D/g, '')))} /></Field>
                    <Field label="WhatsApp admin" error={f.errors.wa_admin} hint="Untuk pembeli yang lupa sandi atau terkendala akun."><input className={inputCls} placeholder="0812..." value={f.data.wa_admin} onChange={(e) => f.setData('wa_admin', e.target.value)} /></Field>
                    <Field label="WhatsApp CS pusat" error={f.errors.wa_cs} hint="Dipakai bila cabang belum punya nomor."><input className={inputCls} placeholder="0812..." value={f.data.wa_cs} onChange={(e) => f.setData('wa_cs', e.target.value)} /></Field>
                </div>
                <div>
                    <h2 className="text-[16px] font-semibold">Rekening per cabang</h2>
                    <p className="mb-3 mt-1 text-[13px] text-mute">Cabang yang rekeningnya kosong tidak bisa dipilih pembeli di checkout.</p>
                    <div className="overflow-x-auto">
                        <table className="w-full min-w-[760px] text-[14px]">
                            <thead><tr><Th className="w-12">No</Th><Th>Cabang</Th><Th>Bank</Th><Th>Nomor rekening</Th><Th>Atas nama</Th></tr></thead>
                            <tbody>
                                {cabangs.map((c, i) => (
                                    <tr key={c.id} className={zebra(i)}>
                                        <td className="px-4 py-2">{i + 1}</td>
                                        <td className="px-4 py-2 font-medium">{c.name}</td>
                                        {KOLOM.map((k) => (
                                            <td key={k} className="px-2 py-2 align-top">
                                                <input aria-label={`${{ bank: 'Bank', account_no: 'Nomor rekening', account_name: 'Atas nama' }[k]} ${c.name}`} className={inputCls} placeholder={k === 'bank' ? 'BCA' : ''} inputMode={k === 'account_no' ? 'numeric' : undefined} value={f.data.rekening[i][k] ?? ''} onChange={(e) => ubah(i, k, e.target.value)} />
                                                {err[`rekening.${i}.${k}`] && <p className="mt-1 text-[12px] text-bad">{err[`rekening.${i}.${k}`]}</p>}
                                            </td>
                                        ))}
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                </div>
                <Btn disabled={f.processing} className="!w-48">Simpan</Btn>
            </form>
        </TokoLayout>
    );
}
