import { Head, useForm } from '@inertiajs/react';
import { useState } from 'react';
import { InputRp, Badge, Btn, Field, inputCls, Modal, Pager, Th, Toggle, zebra } from '@/Components/ui';
import { num, rp, tglLokal } from '@/lib/format';
import type { Paged } from '@/types';
import { TokoLayout } from './shared';

type Kupon = { id: number; code: string; type: 'percent' | 'nominal'; value: number; max_discount: number | null; min_order: number | null; max_uses: number | null; used_count: number; valid_until: string | null; is_active: number };

export default function KuponPage({ coupons }: { coupons: Paged<Kupon> }) {
    const [form, setForm] = useState<Kupon | 'baru' | null>(null);

    return (
        <TokoLayout tools={<Btn onClick={() => setForm('baru')} className="!h-11 shrink-0 !px-6">Tambah kupon</Btn>}>
            <Head title="Kupon Member App" />
            <section className="rounded-3xl bg-white p-6">
                <div className="overflow-x-auto"><table className="w-full border-separate border-spacing-0 text-[13px]">
                    <thead><tr><Th className="w-12">No</Th><Th>Kode</Th><Th>Potongan</Th><Th>Min. belanja</Th><Th>Dipakai</Th><Th>Berlaku sampai</Th><Th>Status</Th><Th>Aksi</Th></tr></thead>
                    <tbody>
                        {coupons.rows.length === 0 && <tr><td colSpan={8} className="px-4 py-10 text-center text-[#8C8C8C]">Belum ada kupon.</td></tr>}
                        {coupons.rows.map((c, i) => (
                            <tr key={c.id} className={zebra(i)}>
                                <td className="px-4 py-3 text-[#8C8C8C]">{(coupons.page - 1) * coupons.per + i + 1}</td>
                                <td className="px-4 py-3 font-mono font-semibold">{c.code}</td>
                                <td className="px-4 py-3">{c.type === 'percent' ? `${c.value}%${c.max_discount ? ` (maks ${rp(c.max_discount)})` : ''}` : rp(c.value)}</td>
                                <td className="whitespace-nowrap px-4 py-3">{c.min_order ? rp(c.min_order) : '-'}</td>
                                <td className="px-4 py-3">{num(c.used_count)}{c.max_uses ? ` / ${num(c.max_uses)}` : ''}</td>
                                <td className="px-4 py-3">{c.valid_until ? tglLokal(c.valid_until, true) : 'Tanpa batas'}</td>
                                <td className="px-4 py-3"><Badge tone={c.is_active ? 'green' : 'grey'}>{c.is_active ? 'Aktif' : 'Nonaktif'}</Badge></td>
                                <td className="px-4 py-3"><button onClick={() => setForm(c)} className="rounded-full border border-[#DADADA] px-3 py-1 text-[12px] font-semibold">Edit</button></td>
                            </tr>
                        ))}
                    </tbody>
                </table></div>
                <Pager total={coupons.total} page={coupons.page} per={coupons.per} noun="kupon" />
            </section>
            {form && <KuponForm kupon={form === 'baru' ? null : form} onClose={() => setForm(null)} />}
        </TokoLayout>
    );
}

function KuponForm({ kupon, onClose }: { kupon: Kupon | null; onClose: () => void }) {
    const f = useForm({
        code: kupon?.code ?? '', type: kupon?.type ?? 'percent', value: kupon?.value ?? '', max_discount: kupon?.max_discount ?? '', min_order: kupon?.min_order ?? '',
        max_uses: kupon?.max_uses ?? '', valid_until: kupon?.valid_until ?? '', is_active: kupon ? !!kupon.is_active : true,
    });
    const angka = (k: 'value' | 'max_discount' | 'min_order' | 'max_uses') => (e: React.ChangeEvent<HTMLInputElement>) => f.setData(k, e.target.value.replace(/\D/g, ''));

    return (
        <Modal title={kupon ? 'Edit kupon' : 'Tambah kupon'} sub="Kupon hanya berlaku untuk voucher, bukan Magic Card. Kuota dihitung saat pesanan dibuat dan dikembalikan bila pesanan kedaluwarsa." onClose={onClose}>
            <form onSubmit={(e) => { e.preventDefault(); const opt = { preserveScroll: true, onSuccess: onClose }; kupon ? f.put(`/toko/kupon/${kupon.id}`, opt) : f.post('/toko/kupon', opt); }} className="space-y-3">
                <Field label="Kode" error={f.errors.code} hint="Huruf, angka, strip. Otomatis huruf besar."><input className={inputCls} value={f.data.code} onChange={(e) => f.setData('code', e.target.value.toUpperCase())} /></Field>
                <div className="grid grid-cols-2 gap-3">
                    <Field label="Jenis"><select className={inputCls} value={f.data.type} onChange={(e) => f.setData('type', e.target.value as 'percent' | 'nominal')}><option value="percent">Persen</option><option value="nominal">Nominal (Rp)</option></select></Field>
                    <Field label={f.data.type === 'percent' ? 'Persen' : 'Nominal (Rp)'} error={f.errors.value}>{f.data.type === 'percent' ? <input className={inputCls} inputMode="numeric" value={f.data.value} onChange={angka('value')} /> : <InputRp prefix={false} value={f.data.value} onChange={(d) => f.setData('value', d)} />}</Field>
                    {f.data.type === 'percent' && <Field label="Maks. potongan (Rp)" error={f.errors.max_discount}><InputRp prefix={false} value={f.data.max_discount} onChange={(d) => f.setData('max_discount', d)} /></Field>}
                    <Field label="Min. belanja (Rp)" error={f.errors.min_order}><InputRp prefix={false} value={f.data.min_order} onChange={(d) => f.setData('min_order', d)} /></Field>
                    <Field label="Kuota pakai" error={f.errors.max_uses} hint="Kosong = tanpa batas."><input className={inputCls} inputMode="numeric" value={f.data.max_uses} onChange={angka('max_uses')} /></Field>
                    <Field label="Berlaku sampai" error={f.errors.valid_until}><input type="date" className={inputCls} value={f.data.valid_until} onChange={(e) => f.setData('valid_until', e.target.value)} /></Field>
                </div>
                <div className="flex items-center gap-3 border-t border-[#EEE] pt-4"><Toggle on={f.data.is_active} onChange={(x) => f.setData('is_active', x)} /><span className="text-[13px]">{f.data.is_active ? 'Aktif' : 'Nonaktif'}</span></div>
                <div className="grid grid-cols-2 gap-3 pt-2"><Btn type="button" tone="line" onClick={onClose}>Batal</Btn><Btn disabled={f.processing}>Simpan</Btn></div>
            </form>
        </Modal>
    );
}
