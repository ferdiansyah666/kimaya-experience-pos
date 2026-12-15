import { router, useForm } from '@inertiajs/react';
import { useState } from 'react';
import { Badge, Btn, Field, Icon, inputCls, Modal, Pager, Th, Toggle, zebra } from '@/Components/ui';
import { num } from '@/lib/format';
import type { Paged } from '@/types';

export type Bahan = { id: number; product_id: number; product: string; sku: string; unit: string; qty: number; is_choice: boolean | number; choice_group: number };
export type ProdukOpt = { id: number; sku: string; name: string; unit: string };
export type BahanAda = { product_id: number; is_choice: boolean | number; choice_group: number };
const kelompokDari = (ada: BahanAda[]) => [...new Set(ada.filter((b) => b.is_choice).map((b) => Number(b.choice_group)))].sort((a, b) => a - b);
export const namaKelompok = (g: number) => (g === 0 ? 'Tetap' : `Bahan ${g}`);

const linkCls = 'whitespace-nowrap rounded-full border border-[#DADADA] bg-white px-4 py-1.5 text-[13px] font-semibold hover:bg-[#F7F7F7]';
const mini = 'rounded-full border border-[#DADADA] px-3 py-1 text-[12px] font-semibold';
const miniHapus = 'rounded-full bg-[#FDE8E6] px-3 py-1 text-[12px] font-semibold text-[#E5483B]';

function Konfirmasi({ title, sub, onYes, onClose }: { title: string; sub: string; onYes: () => void; onClose: () => void }) {
    return (
        <Modal title={title} sub={sub} onClose={onClose}>
            <div className="mt-1 grid grid-cols-2 gap-3"><Btn tone="line" onClick={onClose}>Batal</Btn><Btn tone="danger" onClick={onYes}>Hapus</Btn></div>
        </Modal>
    );
}

// Dropdown ke bawah dengan kolom cari (nama atau SKU); klik di luar menutup
export const SelectProduk = ({ products, value, onChange }: { products: ProdukOpt[]; value: string; onChange: (v: string) => void }) => {
    const [buka, setBuka] = useState(false);
    const [q, setQ] = useState('');
    const dipilih = products.find((p) => String(p.id) === value);
    const daftar = products.filter((p) => (p.name + ' ' + p.sku).toLowerCase().includes(q.trim().toLowerCase()));
    const tutup = () => { setBuka(false); setQ(''); };

    return (
        <div className="relative">
            <button type="button" onClick={() => setBuka(!buka)} className={`${inputCls} flex items-center justify-between gap-2 text-left`}>
                <span className={`truncate ${dipilih ? '' : 'text-[#8C8C8C]'}`}>{dipilih ? `${dipilih.name} (${dipilih.unit})` : 'Pilih produk'}</span>
                <svg viewBox="0 0 20 20" className="size-4 shrink-0 text-[#8C8C8C]" fill="none" stroke="currentColor" strokeWidth="2"><path d="m5 8 5 5 5-5" /></svg>
            </button>
            {buka && (
                <>
                    <div className="fixed inset-0 z-10" onClick={tutup} />
                    <div className="absolute left-0 right-0 top-full z-20 mt-1 rounded-2xl border border-[#E4E4E4] bg-white p-2 shadow-lg">
                        <label className="flex h-10 items-center gap-2 rounded-xl bg-[#F7F7F7] px-3">
                            <Icon name="search" className="size-4 shrink-0 text-[#8C8C8C]" />
                            <input autoFocus value={q} onChange={(e) => setQ(e.target.value)} placeholder="Cari nama atau SKU" className="w-full min-w-0 bg-transparent text-[13px] outline-none" />
                        </label>
                        <div className="mt-2 max-h-56 overflow-y-auto">
                            {daftar.map((p) => (
                                <button key={p.id} type="button" onClick={() => { onChange(String(p.id)); tutup(); }} className={`flex w-full items-center justify-between gap-3 rounded-xl px-3 py-2 text-left text-[13px] hover:bg-pri-tint ${String(p.id) === value ? 'bg-pri-tint font-semibold' : ''}`}>
                                    <span className="min-w-0 truncate">{p.name}</span>
                                    <span className="shrink-0 text-[11px] text-[#8C8C8C]">{p.sku} · {p.unit}</span>
                                </button>
                            ))}
                            {!daftar.length && <p className="py-4 text-center text-[12px] text-[#8C8C8C]">Tidak ada produk yang cocok.</p>}
                        </div>
                    </div>
                </>
            )}
        </div>
    );
};

// ---------- Bahan layanan: berlaku di semua cabang. 1 bahan = terpotong otomatis. Bahan pilihan dikelompokkan (Bahan 1, Bahan 2, ...):
// tiap kelompok dengan 2+ produk wajib dipilih satu CS di Agenda saat Mulai dikerjakan (mis. kelompok Oil dan kelompok Scrub sekaligus).
export function ResepSection({ serviceId, materials, bahanAda, products, canEdit }: { serviceId: number; materials: Paged<Bahan>; bahanAda: BahanAda[]; products: ProdukOpt[]; canEdit: boolean }) {
    const bahanKelompok = kelompokDari(bahanAda);
    const [form, setForm] = useState<Bahan | 'baru' | null>(null);
    const [hapus, setHapus] = useState<Bahan | null>(null);

    return (
        <div className="mt-6 border-t border-[#EEE] pt-5">
            <div className="flex items-center justify-between">
                <div><div className="text-[14px] font-semibold">Bahan</div><div className="text-[11px] text-[#8C8C8C]">Dipotong dari stok cabang saat dibayar. Bahan tetap selalu terpotong; bahan pilihan dikelompokkan, CS memilih satu per kelompok di Agenda saat Mulai dikerjakan.</div></div>
                {canEdit && <button onClick={() => setForm('baru')} className={linkCls}>+ Bahan</button>}
            </div>

            <div className="mt-3 overflow-x-auto">
                <table className="w-full border-separate border-spacing-0 text-[13px]">
                    <thead><tr><Th className="!px-3">No</Th><Th className="!px-3">Bahan</Th><Th className="!px-3">Qty</Th><Th className="!px-3">Dipilih di agenda</Th>{canEdit && <Th className="!px-3">Aksi</Th>}</tr></thead>
                    <tbody>
                        {materials.rows.length === 0 && <tr><td colSpan={5} className="px-3 py-8 text-center text-[#8C8C8C]">Belum ada bahan untuk layanan ini.</td></tr>}
                        {materials.rows.map((m, i) => (
                            <tr key={m.id} className={zebra(i)}>
                                <td className="px-3 py-3 text-[#8C8C8C]">{(materials.page - 1) * materials.per + i + 1}</td>
                                <td className="px-3 py-3 font-semibold">{m.product}</td>
                                <td className="whitespace-nowrap px-3 py-3 font-semibold">{num(m.qty)} {m.unit}</td>
                                <td className="px-3 py-3">{m.is_choice ? <Badge tone="blue">Pilihan &middot; Bahan {m.choice_group}</Badge> : <span className="text-[#8C8C8C]">Tetap</span>}</td>
                                {canEdit && <td className="px-3 py-3"><div className="flex gap-1.5"><button onClick={() => setForm(m)} className={mini}>Edit</button><button onClick={() => setHapus(m)} className={miniHapus}>Hapus</button></div></td>}
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
            <Pager total={materials.total} page={materials.page} per={materials.per} noun="bahan" param="rpage" />

            {form === 'baru' && <BahanBaru serviceId={serviceId} bahanAda={bahanAda} products={products} onClose={() => setForm(null)} />}
            {form && form !== 'baru' && <BahanForm key={form.id} serviceId={serviceId} bahan={form} bahanKelompok={bahanKelompok} products={products} onClose={() => setForm(null)} />}
            {hapus && <Konfirmasi title="Hapus bahan?" sub={hapus.product} onClose={() => setHapus(null)} onYes={() => router.delete(`/bahan/${hapus.id}`, { preserveScroll: true, onSuccess: () => setHapus(null) })} />}
        </div>
    );
}

// Tambah bahan: tab Tetap / Bahan 1 / Bahan 2 / + di samping judul; centang banyak produk sekaligus (qty masing-masing) ke kelompok tab itu.
// Produk yang sudah dipakai layanan ini tampil terkunci (di kelompok mana). Pindah tab mengosongkan centangan.
function BahanBaru({ serviceId, bahanAda, products, onClose }: { serviceId: number; bahanAda: BahanAda[]; products: ProdukOpt[]; onClose: () => void }) {
    const ada = kelompokDari(bahanAda);
    const [tabs, setTabs] = useState(() => [0, ...new Set([...ada, 1, 2])].sort((a, b) => a - b));
    const [tab, setTab] = useState(1);
    const [pilih, setPilih] = useState<Record<number, string>>({});
    const [q, setQ] = useState('');
    const [proses, setProses] = useState(false);
    const [galat, setGalat] = useState('');
    const dipakai = new Map(bahanAda.map((b) => [b.product_id, b.is_choice ? Number(b.choice_group) : 0]));
    const daftar = products
        .filter((p) => (p.name + ' ' + p.sku).toLowerCase().includes(q.trim().toLowerCase()))
        .sort((a, b) => Number(dipakai.get(b.id) === tab) - Number(dipakai.get(a.id) === tab));   // isi kelompok ini di atas
    const ids = Object.keys(pilih).map(Number);
    const isi = bahanAda.filter((b) => (b.is_choice ? Number(b.choice_group) : 0) === tab).length;
    const ganti = (t: number) => { setTab(t); setPilih({}); setGalat(''); };
    const simpan = () => {
        setProses(true);
        router.post(`/layanan/${serviceId}/bahan`, { is_choice: tab > 0, choice_group: tab || null, items: ids.map((id) => ({ product_id: id, qty: pilih[id] })) }, {
            preserveScroll: true, onSuccess: onClose, onError: (e) => setGalat(Object.values(e)[0] ?? ''), onFinish: () => setProses(false),
        });
    };
    const tabCls = (on: boolean) => `h-8 rounded-full px-3 text-[13px] font-semibold ${on ? 'bg-pri text-white' : 'bg-[#F4F4F4] text-[#5F5F5F]'}`;

    return (
        <Modal onClose={onClose} sub="Berlaku di semua cabang" title={
            <span className="flex flex-wrap items-center gap-x-4 gap-y-2">
                Bahan baru
                <span className="flex flex-wrap gap-1.5">
                    {tabs.map((t) => <button key={t} type="button" onClick={() => ganti(t)} className={tabCls(t === tab)}>{namaKelompok(t)}</button>)}
                    <button type="button" title="Tambah kelompok bahan" onClick={() => { const n = Math.max(...tabs) + 1; setTabs([...tabs, n]); ganti(n); }} className={tabCls(false)}>+</button>
                </span>
            </span>
        }>
            <p className="text-[12px] text-[#8C8C8C]">
                {tab === 0 ? 'Bahan tetap selalu terpotong otomatis tiap treatment.' : `CS memilih satu bahan dari ${namaKelompok(tab)} di Agenda saat Mulai dikerjakan. Isi minimal 2 bahan supaya jadi pilihan.`}
                {' '}Sudah ada {isi} bahan di {namaKelompok(tab)}.
            </p>
            <label className="mt-3 flex h-10 items-center gap-2 rounded-xl bg-[#F7F7F7] px-3">
                <Icon name="search" className="size-4 shrink-0 text-[#8C8C8C]" />
                <input value={q} onChange={(e) => setQ(e.target.value)} placeholder="Cari nama atau SKU" className="w-full min-w-0 bg-transparent text-[13px] outline-none" />
            </label>
            <div className="mt-2 max-h-[45vh] divide-y divide-[#F0F0F0] overflow-y-auto">
                {daftar.map((p) => {
                    const di = dipakai.get(p.id);
                    const on = p.id in pilih;
                    return (
                        <div key={p.id} className={`flex items-center gap-3 px-1 py-2 ${di !== undefined ? 'opacity-60' : ''}`}>
                            <input type="checkbox" className="size-4 shrink-0 accent-pri" disabled={di !== undefined} checked={di === tab || on}
                                onChange={(e) => setPilih((cur) => { const n = { ...cur }; if (e.target.checked) n[p.id] = ''; else delete n[p.id]; return n; })} />
                            <div className="min-w-0 flex-1">
                                <div className="truncate text-[13px] font-semibold">{p.name}</div>
                                <div className="text-[11px] text-[#8C8C8C]">{p.sku} · {p.unit}{di !== undefined && ` · sudah di ${namaKelompok(di)}`}</div>
                            </div>
                            {on && <label className="flex shrink-0 items-center gap-1 text-[12px] text-[#8C8C8C]"><input autoFocus type="number" min="1" placeholder="Qty" value={pilih[p.id]} onChange={(e) => setPilih({ ...pilih, [p.id]: e.target.value })} className="h-9 w-20 rounded-lg border border-[#E4E4E4] px-2 text-[13px] text-[#1A1A1A] outline-none focus:border-pri" />{p.unit}</label>}
                        </div>
                    );
                })}
                {!daftar.length && <p className="py-6 text-center text-[12px] text-[#8C8C8C]">Tidak ada produk yang cocok.</p>}
            </div>
            {galat && <p className="mt-2 text-[12px] text-[#E5483B]">{galat}</p>}
            <div className="mt-4 grid grid-cols-2 gap-3">
                <Btn type="button" tone="line" onClick={onClose}>Batal</Btn>
                <Btn disabled={!ids.length || ids.some((id) => !pilih[id]) || proses} onClick={simpan}>{ids.length ? `Simpan ${ids.length} ke ${namaKelompok(tab)}` : 'Centang bahan'}</Btn>
            </div>
        </Modal>
    );
}

function BahanForm({ serviceId, bahan, bahanKelompok, products, onClose }: { serviceId: number; bahan: Bahan | null; bahanKelompok: number[]; products: ProdukOpt[]; onClose: () => void }) {
    const berikutnya = (bahanKelompok.length ? Math.max(...bahanKelompok) : 0) + 1;
    const { data, setData, post, put, processing, errors } = useForm({ product_id: bahan ? String(bahan.product_id) : '', qty: bahan ? String(bahan.qty) : '', is_choice: !!bahan?.is_choice, choice_group: String(bahan?.choice_group ?? bahanKelompok[0] ?? 1) });
    const unit = products.find((p) => String(p.id) === data.product_id)?.unit;
    const simpan = (e: React.FormEvent) => {
        e.preventDefault();
        const opt = { preserveScroll: true, onSuccess: onClose };
        bahan ? put(`/bahan/${bahan.id}`, opt) : post(`/layanan/${serviceId}/bahan`, opt);
    };

    return (
        <Modal title={bahan ? 'Edit bahan' : 'Bahan baru'} sub="Berlaku di semua cabang" onClose={onClose}>
            <form onSubmit={simpan} className="space-y-3">
                <Field label="Bahan" error={errors.product_id}><SelectProduk products={products} value={data.product_id} onChange={(v) => setData('product_id', v)} /></Field>
                <Field label={`Qty per treatment${unit ? ` (${unit})` : ''}`} error={errors.qty} hint="Dalam satuan produk, mis. 100 untuk 100 ml.">
                    <input type="number" min="1" className={inputCls} value={data.qty} onChange={(e) => setData('qty', e.target.value)} />
                </Field>
                <label className="flex items-center justify-between gap-4 rounded-xl bg-[#F7F7F7] px-4 py-3">
                    <span><span className="block text-[14px] font-semibold">Dipilih di agenda</span><span className="block text-[12px] text-[#8C8C8C]">Mati = bahan tetap, selalu terpotong. Nyala = ikut satu kelompok pilihan (mis. jenis oil); treatment bisa punya beberapa kelompok sekaligus, CS pilih satu per kelompok.</span></span>
                    <Toggle on={data.is_choice} onChange={(v) => setData('is_choice', v)} />
                </label>
                {data.is_choice && (
                    <Field label="Kelompok" error={errors.choice_group} hint="Bahan di kelompok yang sama = pilih salah satu (mis. jenis oil). Kelompok beda = wajib pilih satu dari tiap kelompok (mis. Oil dan Scrub).">
                        <select className={inputCls} value={data.choice_group} onChange={(e) => setData('choice_group', e.target.value)}>
                            {bahanKelompok.map((g) => <option key={g} value={g}>Bahan {g}</option>)}
                            <option value={berikutnya}>+ Bahan {berikutnya} (kelompok baru)</option>
                        </select>
                    </Field>
                )}
                <div className="grid grid-cols-2 gap-3 pt-2"><Btn type="button" tone="line" onClick={onClose}>Batal</Btn><Btn disabled={processing}>{bahan ? 'Simpan perubahan' : 'Simpan bahan'}</Btn></div>
            </form>
        </Modal>
    );
}
