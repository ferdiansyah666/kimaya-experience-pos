import { Head, Link, useForm } from '@inertiajs/react';
import { InputRp, Btn, Field, inputCls, Toggle } from '@/Components/ui';
import { TokoLayout } from './shared';

type Varian = { id?: number; price: number | ''; normal_price: number | null; stock: number | null; is_active: boolean; terjual?: number };
type Props = {
    p: { id: number; name: string; category: string | null; description: string | null; terms: string | null; is_active: number; images: string | null } | null;
    variants: (Omit<Varian, 'is_active'> & { is_active: number })[]; branches: { id: number; name: string }[]; cabangAwal: number;
};

const kosong: Varian = { price: '', normal_price: null, stock: null, is_active: true };

// Magic Card yang dijual online, per cabang.
export default function ProdukForm({ p, variants, branches, cabangAwal }: Props) {
    const f = useForm<{ branch_id: number; name: string; category: string; description: string; terms: string; is_active: boolean; image: File | null; variants: Varian[] }>({
        branch_id: cabangAwal, name: p?.name ?? '', category: p?.category ?? '', description: p?.description ?? '', terms: p?.terms ?? '', is_active: p ? !!p.is_active : true, image: null,
        variants: variants.length ? variants.map((v) => ({ ...v, is_active: !!v.is_active })) : [kosong],
    });
    const v = f.data.variants[0];
    const ubah = (patch: Partial<Varian>) => f.setData('variants', [{ ...v, ...patch }]);
    const err = (k: string) => (f.errors as Record<string, string>)[k];
    const cover = p?.images ? (JSON.parse(p.images) as string[])[0] : null;
    const num = (s: string) => (s === '' ? null : Number(s));

    return (
        <TokoLayout sub={p ? `Edit ${p.name}` : 'Produk baru'}>
            <Head title="Produk Member App" />
            <form onSubmit={(e) => { e.preventDefault(); f.post(p ? `/toko/produk/${p.id}` : '/toko/produk', { forceFormData: true, preserveScroll: true }); }} className="grid grid-cols-1 lg:grid-cols-[minmax(0,1fr)_340px] items-start gap-5">
                <section className="rounded-3xl bg-white p-6">
                    <h2 className="text-[16px] font-semibold">Harga Magic Card</h2>
                    <p className="text-[12px] text-[#8C8C8C]">Diaktifkan staf setelah pembayaran masuk, berlaku seumur hidup. Voucher treatment tidak diatur di sini: buka menu Voucher, lalu pilih Dijual di online.</p>
                    <div className="mt-4 grid grid-cols-1 gap-3 sm:grid-cols-3">
                        <Field label="Harga (Rp)" error={err('variants.0.price')}><InputRp prefix={false} value={v.price} onChange={(d) => ubah({ price: d === '' ? '' : Number(d) })} /></Field>
                        <Field label="Harga coret (Rp)" error={err('variants.0.normal_price')}><InputRp prefix={false} value={v.normal_price} onChange={(d) => ubah({ normal_price: num(d) })} /></Field>
                        <Field label="Stok" error={err('variants.0.stock')}><input className={inputCls} inputMode="numeric" placeholder="Tanpa batas" value={v.stock ?? ''} onChange={(e) => ubah({ stock: num(e.target.value.replace(/\D/g, '')) })} /></Field>
                    </div>
                    <span className="mt-4 flex items-center gap-2 text-[13px]"><Toggle on={v.is_active} onChange={(x) => ubah({ is_active: x })} />{v.is_active ? 'Dijual' : 'Disembunyikan'}{v.terjual ? <span className="text-[#8C8C8C]">&middot; {v.terjual} terjual</span> : null}</span>
                    {err('variants') && <div className="mt-2 text-[12px] text-[#E5483B]">{err('variants')}</div>}
                </section>

                <aside className="space-y-4 rounded-3xl bg-white p-6">
                    <Field label="Cabang" error={f.errors.branch_id} hint="Pembeli memilih cabang ini di etalase. Pesanan dan settlement masuk ke cabang ini.">
                        <select className={inputCls} value={f.data.branch_id} disabled={branches.length === 1} onChange={(e) => f.setData('branch_id', Number(e.target.value))}>
                            {branches.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}
                        </select>
                    </Field>
                    <Field label="Nama produk" error={f.errors.name}><input className={inputCls} value={f.data.name} onChange={(e) => f.setData('name', e.target.value)} /></Field>
                    <Field label="Kategori" error={f.errors.category}><input className={inputCls} value={f.data.category} onChange={(e) => f.setData('category', e.target.value)} /></Field>
                    <Field label="Deskripsi" error={f.errors.description}><textarea className={`${inputCls} h-24 py-2`} value={f.data.description} onChange={(e) => f.setData('description', e.target.value)} /></Field>
                    <Field label="Syarat dan ketentuan" error={f.errors.terms}><textarea className={`${inputCls} h-24 py-2`} value={f.data.terms} onChange={(e) => f.setData('terms', e.target.value)} /></Field>
                    <Field label="Gambar sampul" error={f.errors.image} hint="JPG atau PNG, maksimal 3 MB.">
                        {cover && !f.data.image && <img src={cover} alt="" className="mb-2 h-28 w-full rounded-xl object-cover" />}
                        <input type="file" accept="image/*" onChange={(e) => f.setData('image', e.target.files?.[0] ?? null)} className="text-[12px]" />
                    </Field>
                    <div className="flex items-center gap-3 border-t border-[#EEE] pt-4"><Toggle on={f.data.is_active} onChange={(x) => f.setData('is_active', x)} /><span className="text-[13px]">{f.data.is_active ? 'Tampil di etalase' : 'Disembunyikan'}</span></div>
                    <div className="grid grid-cols-2 gap-3"><Link href="/toko/produk" className="grid h-11 place-items-center rounded-full border border-[#DADADA] text-[14px] font-semibold">Batal</Link><Btn disabled={f.processing}>Simpan</Btn></div>
                </aside>
            </form>
        </TokoLayout>
    );
}
