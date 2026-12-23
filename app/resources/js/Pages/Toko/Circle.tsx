import { Head, router, useForm } from '@inertiajs/react';
import { useState } from 'react';
import { Cari, Tabs } from '@/Components/Filter';
import { Badge, Btn, Field, inputCls, InputRp, Modal, Pager, Th, zebra } from '@/Components/ui';
import { hpTampil, num, rp, tglSaja } from '@/lib/format';
import type { Paged } from '@/types';
import { TokoLayout } from './shared';

type Anggota = { id: number; code: string | null; status: string; applied_at: string; decided_at: string | null; decision_note: string | null; bank_name: string | null; instagram: string | null; tiktok: string | null; threads: string | null; name: string; phone: string; saldo: number; komisi: number; pesanan: number };
const SOSMED = [['instagram', 'IG', 'https://www.instagram.com/'], ['tiktok', 'TikTok', 'https://www.tiktok.com/@'], ['threads', 'Threads', 'https://www.threads.com/@']] as const;
type Atur = { commission_type: 'percent' | 'nominal'; commission_value: number; discount_type: 'percent' | 'nominal'; discount_value: number; hold_days: number; min_payout: number; ref_days: number };
type Props = { anggota: Paged<Anggota>; status: string | null; q: string; counts: Record<string, number>; atur: Atur };
type Modalnya = { jenis: 'tolak' | 'tangguhkan' | 'koreksi'; a: Anggota } | 'atur' | null;

const NADA: Record<string, { label: string; tone: 'green' | 'gold' | 'red' | 'grey' }> = {
    diajukan: { label: 'Menunggu keputusan', tone: 'gold' }, aktif: { label: 'Aktif', tone: 'green' }, ditangguhkan: { label: 'Ditangguhkan', tone: 'red' }, ditolak: { label: 'Ditolak', tone: 'grey' },
};
const nilaiTeks = (t: string, v: number) => (t === 'percent' ? `${v}%` : rp(v));

export default function Circle({ anggota, status, q, counts, atur }: Props) {
    const [modal, setModal] = useState<Modalnya>(null);
    const n = (k: string) => counts[k] ?? 0;
    // Setujui dan pulihkan langsung; alasan yang ditulis Admin hanya untuk tolak dan tangguhkan (modal).
    const langsung = (a: Anggota, aksi: 'setujui' | 'pulihkan') => {
        const tanya = aksi === 'setujui' ? `Setujui ${a.name} sebagai anggota KOL? Kode referral dibuat dan tidak bisa diubah lagi.` : `Pulihkan keanggotaan ${a.name}?`;
        if (confirm(tanya)) { router.post(`/toko/circle/${a.id}/${aksi}`, {}, { preserveScroll: true }); }
    };

    return (
        <TokoLayout tools={<><Cari initial={q} placeholder="Cari nama, HP, atau kode" className="min-w-0 flex-1 [&>span]:top-3 [&_input]:h-11 [&_input]:border [&_input]:border-[#E4E4E4] [&_input]:bg-white" /><Btn tone="line" onClick={() => setModal('atur')} className="!h-11 shrink-0 !px-6">Pengaturan KOL</Btn></>}>
            <Head title="KOL" />
            <section className="rounded-3xl bg-white p-6">
                <p className="text-[13px] text-[#5F5F5F]">
                    Bawaan: diskon pembeli {nilaiTeks(atur.discount_type, atur.discount_value)}, komisi anggota {nilaiTeks(atur.commission_type, atur.commission_value)}, tertahan {atur.hold_days} hari, minimal pencairan {rp(atur.min_payout)}. Voucher yang ikut KOL diatur di Template Voucher.
                </p>
                <div className="mt-4 flex flex-wrap items-center gap-3">
                    <Tabs param="status" value={status} items={[
                        { key: null, label: 'Semua', n: n('all') }, { key: 'diajukan', label: 'Menunggu keputusan', n: n('diajukan') }, { key: 'aktif', label: 'Aktif', n: n('aktif') },
                        { key: 'ditangguhkan', label: 'Ditangguhkan', n: n('ditangguhkan') }, { key: 'ditolak', label: 'Ditolak', n: n('ditolak') },
                    ]} />
                </div>
                <div className="mt-4 overflow-x-auto"><table className="w-full border-separate border-spacing-0 text-[13px]">
                    <thead><tr><Th className="w-12">No</Th><Th>Anggota</Th><Th>Sosmed</Th><Th>Kode</Th><Th>Status</Th><Th>Pesanan</Th><Th>Komisi</Th><Th>Saldo</Th><Th>Diajukan</Th><Th>Aksi</Th></tr></thead>
                    <tbody>
                        {anggota.rows.length === 0 && <tr><td colSpan={10} className="px-4 py-10 text-center text-[#8C8C8C]">{status || q ? 'Tidak ada anggota yang cocok dengan filter.' : 'Belum ada yang mengajukan. Pengajuan masuk dari halaman Kimaya KOL di aplikasi member.'}</td></tr>}
                        {anggota.rows.map((a, i) => (
                            <tr key={a.id} className={zebra(i)}>
                                <td className="px-4 py-3 text-[#8C8C8C]">{(anggota.page - 1) * anggota.per + i + 1}</td>
                                <td className="px-4 py-3"><div className="font-semibold">{a.name}</div><div className="whitespace-nowrap text-[12px] text-[#8C8C8C]">{hpTampil(a.phone)}</div></td>
                                <td className="whitespace-nowrap px-4 py-3">{SOSMED.some(([k]) => a[k]) ? SOSMED.map(([k, label, url]) => a[k] && <a key={k} href={url + a[k]} target="_blank" rel="noreferrer" className="block text-pri hover:underline">{label}: @{a[k]}</a>) : '-'}</td>
                                <td className="px-4 py-3 font-mono font-semibold">{a.code ?? '-'}</td>
                                <td className="px-4 py-3"><Badge tone={NADA[a.status].tone}>{NADA[a.status].label}</Badge>{a.decision_note && <div className="mt-1 max-w-[220px] text-[12px] text-[#8C8C8C]">{a.decision_note}</div>}</td>
                                <td className="px-4 py-3">{num(a.pesanan)}</td>
                                <td className="whitespace-nowrap px-4 py-3">{rp(a.komisi)}</td>
                                <td className={`whitespace-nowrap px-4 py-3 font-semibold ${a.saldo < 0 ? 'text-[#E5483B]' : ''}`}>{rp(a.saldo)}</td>
                                <td className="whitespace-nowrap px-4 py-3">{tglSaja(a.applied_at)}</td>
                                <td className="px-4 py-3"><div className="flex flex-wrap gap-2">
                                    {a.status === 'diajukan' && <><Aksi onClick={() => langsung(a, 'setujui')}>Setujui</Aksi><Aksi onClick={() => setModal({ jenis: 'tolak', a })}>Tolak</Aksi></>}
                                    {a.status === 'aktif' && <Aksi onClick={() => setModal({ jenis: 'tangguhkan', a })}>Tangguhkan</Aksi>}
                                    {a.status === 'ditangguhkan' && <Aksi onClick={() => langsung(a, 'pulihkan')}>Pulihkan</Aksi>}
                                    {(a.status === 'aktif' || a.status === 'ditangguhkan') && <Aksi onClick={() => setModal({ jenis: 'koreksi', a })}>Koreksi saldo</Aksi>}
                                </div></td>
                            </tr>
                        ))}
                    </tbody>
                </table></div>
                <Pager total={anggota.total} page={anggota.page} per={anggota.per} noun="anggota" />
            </section>
            {modal === 'atur' && <Pengaturan atur={atur} onClose={() => setModal(null)} />}
            {modal && modal !== 'atur' && (modal.jenis === 'koreksi' ? <Koreksi a={modal.a} onClose={() => setModal(null)} /> : <Catatan jenis={modal.jenis} a={modal.a} onClose={() => setModal(null)} />)}
        </TokoLayout>
    );
}

const Aksi = ({ onClick, children }: { onClick: () => void; children: string }) => <button onClick={onClick} className="rounded-full border border-[#DADADA] px-3 py-1 text-[12px] font-semibold">{children}</button>;

// Tolak dan tangguhkan: alasan tampil ke anggota di aplikasinya, jadi tulis dengan sopan dan jelas. Tolak wajib alasan.
function Catatan({ jenis, a, onClose }: { jenis: 'tolak' | 'tangguhkan'; a: Anggota; onClose: () => void }) {
    const f = useForm({ catatan: '' });
    const tolak = jenis === 'tolak';

    return (
        <Modal title={tolak ? `Tolak pengajuan ${a.name}` : `Tangguhkan ${a.name}`} sub={tolak ? 'Alasan tampil di aplikasi member. Anggota boleh mengajukan lagi.' : 'Anggota tidak bisa mencairkan dan tidak mendapat komisi baru. Saldo yang sudah ada tetap tercatat. Alasan tampil di aplikasi member.'} onClose={onClose}>
            <form onSubmit={(e) => { e.preventDefault(); f.post(`/toko/circle/${a.id}/${jenis}`, { preserveScroll: true, onSuccess: onClose }); }} className="space-y-3">
                <Field label="Alasan" error={f.errors.catatan}><textarea className={`${inputCls} !h-24 py-3`} value={f.data.catatan} onChange={(e) => f.setData('catatan', e.target.value)} /></Field>
                {(f.errors as Record<string, string>).affiliate && <div className="text-[12px] text-[#E5483B]">{(f.errors as Record<string, string>).affiliate}</div>}
                <div className="grid grid-cols-2 gap-3 pt-2"><Btn type="button" tone="line" onClick={onClose}>Batal</Btn><Btn disabled={f.processing || (tolak && f.data.catatan.trim().length < 3)}>{tolak ? 'Tolak' : 'Tangguhkan'}</Btn></div>
            </form>
        </Modal>
    );
}

// Nilai boleh minus (mengurangi). Contoh: saldo minus Rp 20.000 karena komisi dibatalkan sesudah dicairkan, koreksi +20000 menutupnya.
function Koreksi({ a, onClose }: { a: Anggota; onClose: () => void }) {
    const f = useForm({ amount: '', note: '' });
    const ok = /^-?[1-9]\d*$/.test(f.data.amount) && f.data.note.trim().length >= 3;

    return (
        <Modal title={`Koreksi saldo ${a.name}`} sub={`Saldo saat ini ${rp(a.saldo)}. Tercatat di buku besar dan audit.`} onClose={onClose}>
            <form onSubmit={(e) => { e.preventDefault(); f.post(`/toko/circle/${a.id}/koreksi`, { preserveScroll: true, onSuccess: onClose }); }} className="space-y-3">
                <Field label="Jumlah (Rp)" error={f.errors.amount} hint="Angka positif menambah saldo, diawali minus mengurangi. Contoh: 20000 atau -20000."><input className={inputCls} inputMode="text" value={f.data.amount} onChange={(e) => f.setData('amount', e.target.value.replace(/[^\d-]/g, ''))} /></Field>
                <Field label="Alasan" error={f.errors.note}><input className={inputCls} value={f.data.note} onChange={(e) => f.setData('note', e.target.value)} /></Field>
                <div className="grid grid-cols-2 gap-3 pt-2"><Btn type="button" tone="line" onClick={onClose}>Batal</Btn><Btn disabled={f.processing || !ok}>Simpan koreksi</Btn></div>
            </form>
        </Modal>
    );
}

// Nilai bawaan dipakai voucher yang ikut Circle tapi tidak punya nilai sendiri. Perubahan tidak mengubah komisi yang sudah tercatat.
function Pengaturan({ atur, onClose }: { atur: Atur; onClose: () => void }) {
    const f = useForm({ ...atur });
    const angka = (k: 'commission_value' | 'discount_value' | 'hold_days' | 'min_payout' | 'ref_days') => (e: React.ChangeEvent<HTMLInputElement>) => f.setData(k, Number(e.target.value.replace(/\D/g, '')));
    const jenis = (k: 'commission' | 'discount', label: string) => (
        <div className="grid grid-cols-2 gap-3">
            <Field label={`${label} (jenis)`}><select className={inputCls} value={f.data[`${k}_type`]} onChange={(e) => f.setData(`${k}_type`, e.target.value as 'percent' | 'nominal')}><option value="percent">Persen</option><option value="nominal">Rupiah per voucher</option></select></Field>
            <Field label={`${label} (nilai)`} error={f.errors[`${k}_value`]}>{f.data[`${k}_type`] === 'percent' ? <input className={inputCls} inputMode="numeric" value={f.data[`${k}_value`]} onChange={angka(`${k}_value`)} /> : <InputRp prefix={false} value={String(f.data[`${k}_value`])} onChange={(d) => f.setData(`${k}_value`, Number(d))} />}</Field>
        </div>
    );

    return (
        <Modal title="Pengaturan KOL" sub="Nilai bawaan. Voucher bisa punya nilai sendiri di Template Voucher. Komisi yang sudah tercatat tidak berubah." onClose={onClose}>
            <form onSubmit={(e) => { e.preventDefault(); f.post('/toko/circle/pengaturan', { preserveScroll: true, onSuccess: onClose }); }} className="space-y-3">
                {jenis('discount', 'Diskon pembeli')}
                {jenis('commission', 'Komisi anggota')}
                <div className="grid grid-cols-2 gap-3">
                    <Field label="Komisi tertahan (hari)" error={f.errors.hold_days} hint="Sejak pesanan lunas, sebelum bisa dicairkan."><input className={inputCls} inputMode="numeric" value={f.data.hold_days} onChange={angka('hold_days')} /></Field>
                    <Field label="Minimal pencairan (Rp)" error={f.errors.min_payout}><InputRp prefix={false} value={String(f.data.min_payout)} onChange={(d) => f.setData('min_payout', Number(d))} /></Field>
                    <Field label="Link diingat (hari)" error={f.errors.ref_days} hint="Berapa lama kode dari link tersimpan di HP pembeli."><input className={inputCls} inputMode="numeric" value={f.data.ref_days} onChange={angka('ref_days')} /></Field>
                </div>
                <div className="grid grid-cols-2 gap-3 pt-2"><Btn type="button" tone="line" onClick={onClose}>Batal</Btn><Btn disabled={f.processing}>Simpan</Btn></div>
            </form>
        </Modal>
    );
}
