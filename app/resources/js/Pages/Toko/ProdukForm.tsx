import { Head, Link, useForm } from '@inertiajs/react';
import { InputRp, Btn, Field, inputCls, Toggle } from '@/Components/ui';
import { tglLokal } from '@/lib/format';
import { TokoLayout } from './shared';

type Tpl = { id: number; name: string; type: string; sell_price: number | null; validity_mode: 'days' | 'date'; validity_days: number | null; valid_until: string | null; all_branches: number; branch_ids: number[] };
type Varian = { id?: number; kind: 'voucher' | 'membership'; voucher_template_id: number | null; duration_min: number | null; price: number | ''; normal_price: number | null; stock: number | null; is_active: boolean; terjual?: number };
type Props = {
    p: { id: number; name: string; category: string | null; description: string | null; terms: string | null; is_active: number; images: string | null } | null;
    variants: (Omit<Varian, 'is_active'> & { is_active: number })[]; templates: Tpl[]; branches: { id: number; name: string }[]; cabangAwal: number;
};

const masa = (t: Tpl) => (t.validity_mode === 'date' ? `sampai ${tglLokal(t.valid_until!, true)}` : `${t.validity_days} hari sejak dibayar`);
const kosong = (): Varian => ({ kind: 'voucher', voucher_template_id: null, duration_min: null, price: '', normal_price: null, stock: null, is_active: true });

// Satu produk = banyak varian. Varian = durasi (voucher) atau Magic Card. Tanggal expired ikut template voucher, bukan diisi di sini.
export default function ProdukForm({ p, variants, templates: semuaTemplate, branches, cabangAwal }: Props) {
    const f = useForm<{ branch_id: number; name: string; category: string; description: string; terms: string; is_active: boolean; image: File | null; variants: Varian[] }>({
        branch_id: cabangAwal, name: p?.name ?? '', category: p?.category ?? '', description: p?.description ?? '', terms: p?.terms ?? '', is_active: p ? !!p.is_active : true, image: null,
        variants: variants.length ? variants.map((v) => ({ ...v, is_active: !!v.is_active })) : [kosong()],
    });
    const ubah = (i: number, patch: Partial<Varian>) => f.setData('variants', f.data.variants.map((v, k) => (k === i ? { ...v, ...patch } : v)));
    const err = (k: string) => (f.errors as Record<string, string>)[k];
    const cover = p?.images ? (JSON.parse(p.images) as string[])[0] : null;
    // voucher yang dijual di suatu cabang harus berlaku di cabang itu
    const templates = semuaTemplate.filter((t) => t.all_branches || t.branch_ids.includes(f.data.branch_id));
    const num = (s: string) => (s === '' ? null : Number(s));

    return (
        <TokoLayout sub={p ? `Edit ${p.name}` : 'Produk baru'}>
            <Head title="Produk Member App" />
            <form onSubmit={(e) => { e.preventDefault(); f.post(p ? `/toko/produk/${p.id}` : '/toko/produk', { forceFormData: true, preserveScroll: true }); }} className="grid grid-cols-1 lg:grid-cols-[minmax(0,1fr)_340px] items-start gap-5">
                <section className="rounded-3xl bg-white p-6">
                    <h2 className="text-[16px] font-semibold">Varian</h2>
                    <p className="text-[12px] text-[#8C8C8C]">Tiap varian punya harga sendiri. Tidak ada pilihan tanpa harga. Stok kosong = tanpa batas.</p>
                    <div className="mt-3 space-y-3">
                        {f.data.variants.map((v, i) => {
                            const t = templates.find((x) => x.id === v.voucher_template_id);
                            return (
                                <div key={i} className="rounded-2xl border border-[#E4E4E4] p-4">
                                    <div className="grid grid-cols-[150px_1fr] gap-3">
                                        <Field label="Jenis">
                                            <select className={inputCls} value={v.kind} onChange={(e) => ubah(i, { kind: e.target.value as Varian['kind'], voucher_template_id: null })}>
                                                <option value="voucher">Voucher</option><option value="membership">Magic Card</option>
                                            </select>
                                        </Field>
                                        {v.kind === 'voucher' ? (
                                            <Field label="Template voucher" error={err(`variants.${i}.voucher_template_id`)} hint={t ? `Berlaku ${masa(t)}` : 'Aturan pakai dan tanggal expired mengikuti template.'}>
                                                <select className={inputCls} value={v.voucher_template_id ?? ''} onChange={(e) => { const tp = templates.find((x) => x.id === Number(e.target.value)); ubah(i, { voucher_template_id: tp?.id ?? null, price: v.price === '' && tp?.sell_price ? tp.sell_price : v.price }); }}>
                                                    <option value="">Pilih template</option>
                                                    {templates.map((x) => <option key={x.id} value={x.id}>{x.name}</option>)}
                                                </select>
                                            </Field>
                                        ) : <div className="self-end pb-3 text-[12px] text-[#8C8C8C]">Magic Card online diaktifkan staf setelah pembayaran masuk. Berlaku seumur hidup.</div>}
                                    </div>
                                    <div className="mt-3 grid grid-cols-2 sm:grid-cols-4 gap-3">
                                        <Field label="Durasi (menit)" error={err(`variants.${i}.duration_min`)}><input className={inputCls} inputMode="numeric" disabled={v.kind === 'membership'} value={v.duration_min ?? ''} onChange={(e) => ubah(i, { duration_min: num(e.target.value.replace(/\D/g, '')) })} /></Field>
                                        <Field label="Harga (Rp)" error={err(`variants.${i}.price`)}><InputRp prefix={false} value={v.price} onChange={(d) => ubah(i, { price: d === '' ? '' : Number(d) })} /></Field>
                                        <Field label="Harga coret (Rp)"><InputRp prefix={false} value={v.normal_price} onChange={(d) => ubah(i, { normal_price: num(d) })} /></Field>
                                        <Field label="Stok" error={err(`variants.${i}.stock`)}><input className={inputCls} inputMode="numeric" placeholder="Tanpa batas" value={v.stock ?? ''} onChange={(e) => ubah(i, { stock: num(e.target.value.replace(/\D/g, '')) })} /></Field>
                                    </div>
                                    <div className="mt-3 flex items-center justify-between">
                                        <span className="flex items-center gap-2 text-[13px]"><Toggle on={v.is_active} onChange={(x) => ubah(i, { is_active: x })} />{v.is_active ? 'Dijual' : 'Disembunyikan'}{v.terjual ? <span className="text-[#8C8C8C]">&middot; sudah terjual {v.terjual}x, hanya bisa disembunyikan</span> : null}</span>
                                        {f.data.variants.length > 1 && <button type="button" onClick={() => f.setData('variants', f.data.variants.filter((_, k) => k !== i))} className="text-[12px] font-semibold text-[#E5483B]">Hapus varian</button>}
                                    </div>
                                </div>
                            );
                        })}
                    </div>
                    {err('variants') && <div className="mt-2 text-[12px] text-[#E5483B]">{err('variants')}</div>}
                    <Btn type="button" tone="line" className="mt-3" onClick={() => f.setData('variants', [...f.data.variants, kosong()])}>Tambah varian</Btn>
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
