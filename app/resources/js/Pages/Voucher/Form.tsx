import { Head, Link, useForm } from '@inertiajs/react';
import { useState, type ReactNode } from 'react';
import { InputRp, Btn, CariLokal, cocok, Field, inputCls, Toggle } from '@/Components/ui';
import AppLayout from '@/Layouts/AppLayout';
import { num, rp, tglLokal } from '@/lib/format';
import { JENIS, nilaiTeks, TIPE, type Jenis, type Tipe } from './shared';

// Susunan ala form voucher Kimaya Reserve: bagian bernomor dari atas ke bawah, ringkasan kalimat biasa di kanan (menempel saat scroll).
type Kanal = 'both' | 'online' | 'pos';
type Varian = { id: number; name: string; duration_min: number };
type Props = {
    template: {
        id: number | null; name: string; description: string | null; type: Tipe; kind: Exclude<Jenis, 'compliment'>; sell_channel: Kanal; category: string | null; image: string | null; link: string | null;
        max_uses: number; once_per_month: boolean; per_treatment: boolean; valid_max: string | null; value: number | null; max_discount: number | null; min_transaction: number | null;
        sell_price: number | null; normal_price: number | null; min_amount: number | null; max_amount: number | null; quota: number | null; sale_start_date: string | null; sale_end_date: string | null;
        cs_commission: boolean; compliment: boolean;
        affiliate_enabled: boolean; affiliate_discount_type: 'percent' | 'nominal' | null; affiliate_discount_value: number | null; affiliate_commission_type: 'percent' | 'nominal' | null; affiliate_commission_value: number | null;
        validity_mode: 'days' | 'date'; validity_days: number | null; valid_until: string | null; is_active: boolean;
        branch_ids: number[] | null; services: { service_id: number; variant_ids: number[] | null }[] | null; products: number[];
    } | null;
    salinDari: number | null;   // form dibuka lewat tombol Salin: id voucher asal
    kategoris: string[];
    branches: { id: number; name: string }[];
    circleBawaan: { commission_type: 'percent' | 'nominal'; commission_value: number; discount_type: 'percent' | 'nominal'; discount_value: number };
    komisiVoucher: { type: 'percent' | 'fixed'; value: number } | null;   // aturan cakupan Voucher di menu Komisi
    // layanan milik cabang: per cabang -> kategori -> layanan
    layanan: { id: number; kategori: { name: string; services: { id: number; name: string; variants: Varian[] }[] }[] }[];
    produk: { id: number; name: string; price: number }[];   // produk yang dijual, berlaku di semua cabang
};

const Rupiah = InputRp;   // komponen bersama di Components/ui
const pendek = (nama: string) => nama.replace('Kimaya Experience ', '');
const str = (v: number | string | null | undefined) => (v === null || v === undefined ? '' : String(v));

// Pilihan berdampingan (pengganti dropdown untuk 2-3 opsi)
function Seg<T extends string>({ options, value, onChange }: { options: readonly (readonly [T, string])[]; value: T; onChange: (v: T) => void }) {
    return (
        <div className="flex flex-wrap rounded-xl bg-[#F4F4F4] p-1">
            {options.map(([k, l]) => <button type="button" key={k} onClick={() => onChange(k)} className={`min-h-9 flex-1 whitespace-nowrap rounded-lg px-3 text-[13px] ${value === k ? 'bg-white font-semibold text-pri shadow-sm' : 'text-[#5F5F5F]'}`}>{l}</button>)}
        </div>
    );
}

// Nilai Circle per voucher: Bawaan (ikut Pengaturan Circle), Persen, atau Rupiah per voucher
function NilaiCircle({ label, bawaan, tipe, nilai, error, onTipe, onNilai }: { label: string; bawaan: string; tipe: '' | 'percent' | 'nominal'; nilai: string; error?: string; onTipe: (v: '' | 'percent' | 'nominal') => void; onNilai: (v: string) => void }) {
    return (
        <Field label={label} error={error} hint={tipe ? undefined : `Memakai nilai bawaan KOL: ${bawaan}.`}>
            <div className="space-y-2">
                <Seg options={[['', 'Bawaan'], ['percent', 'Persen'], ['nominal', 'Rupiah']] as const} value={tipe} onChange={onTipe} />
                {tipe === 'percent' && <input inputMode="numeric" className={inputCls} value={nilai} onChange={(e) => onNilai(e.target.value.replace(/\D/g, ''))} />}
                {tipe === 'nominal' && <Rupiah value={nilai} onChange={onNilai} />}
            </div>
        </Field>
    );
}

function Bagian({ n, title, hint, children }: { n: number; title: string; hint: string; children: ReactNode }) {
    return (
        <section className="rounded-3xl bg-white p-6">
            <div className="flex gap-3">
                <span className="grid size-7 shrink-0 place-items-center rounded-full bg-pri text-[13px] font-bold text-white">{n}</span>
                <div><h2 className="text-[17px] font-semibold">{title}</h2><p className="text-[13px] text-[#8C8C8C]">{hint}</p></div>
            </div>
            <div className="mt-5 space-y-4">{children}</div>
        </section>
    );
}

// Judul isian untuk kontrol berupa tombol (Field = <label>, tidak cocok untuk tombol)
const Judul = ({ label, children, hint }: { label: string; children: ReactNode; hint?: string }) => (
    <div><div className="text-[13px] font-medium">{label}</div><div className="mt-1">{children}</div>{hint && <p className="mt-1 text-[12px] text-[#8C8C8C]">{hint}</p>}</div>
);

export default function Form({ salinDari, kategoris, template: t, branches, layanan, produk, komisiVoucher: kv, circleBawaan }: Props) {
    const [q, setQ] = useState('');
    const [pilihBuka, setPilihBuka] = useState(false);
    const [qp, setQp] = useState('');
    const [produkBuka, setProdukBuka] = useState(false);
    const semua = layanan.flatMap((b) => b.kategori.flatMap((k) => k.services.map((sv) => ({ ...sv, branch_id: b.id }))));
    const semuaVarian = (id: number) => semua.find((sv) => sv.id === id)?.variants.map((v) => v.id) ?? [];
    const awalLayanan: Record<number, number[]> = {};
    for (const s of t?.services ?? []) awalLayanan[s.service_id] = s.variant_ids ?? semuaVarian(s.service_id);

    const { data, setData, post, transform, processing, errors } = useForm({
        jenis: (t ? (t.compliment ? 'compliment' : t.kind) : 'sold') as Jenis, sell_channel: (t?.sell_channel ?? 'both') as Kanal, category: t?.category ?? '', image: null as File | null, hapus_foto: false,
        max_uses: String(t?.max_uses ?? 1), once_per_month: t?.once_per_month ?? false, per_treatment: t?.per_treatment ?? false, valid_max: t?.valid_max ?? '',
        name: t?.name ?? '', description: t?.description ?? '', type: (t?.type ?? 'nominal') as Tipe, value: str(t?.value), max_discount: str(t?.max_discount), min_transaction: str(t?.min_transaction),
        sell_price: str(t?.sell_price), normal_price: str(t?.normal_price), min_amount: str(t?.min_amount), max_amount: str(t?.max_amount), quota: str(t?.quota), sale_start_date: t?.sale_start_date ?? '', sale_end_date: t?.sale_end_date ?? '',
        validity_mode: t?.validity_mode ?? 'days', validity_days: String(t?.validity_days ?? 90), valid_until: t?.valid_until ?? '',
        branch_ids: t?.branch_ids ?? ([] as number[]),   // kosong = semua cabang
        selected: awalLayanan, is_active: t?.is_active ?? true,   // tanpa layanan terpilih = semua layanan
        products: t?.products ?? ([] as number[]),   // produk berlaku; hanya produk terpilih (tanpa treatment) = voucher khusus produk itu
        cs_commission: t?.cs_commission ?? false,
        // Kimaya Circle: jenis '' = pakai nilai bawaan Pengaturan Circle
        affiliate_enabled: t?.affiliate_enabled ?? false,
        affiliate_discount_type: (t?.affiliate_discount_type ?? '') as '' | 'percent' | 'nominal', affiliate_discount_value: str(t?.affiliate_discount_value),
        affiliate_commission_type: (t?.affiliate_commission_type ?? '') as '' | 'percent' | 'nominal', affiliate_commission_value: str(t?.affiliate_commission_value),
    });
    const err = (k: string) => (errors as Record<string, string>)[k];
    const free = data.type === 'free_treatment';
    const gift = data.type === 'gift';   // saldo bertahap: nominal diketik saat jual/terbit, selalu bisa dijual, semua layanan & produk
    const comp = data.jenis === 'compliment';   // E-Gift Compliment: type tetap gift (saldo) / free_treatment (treatment), selalu gratis
    const dijual = data.jenis === 'sold';
    const link = data.jenis === 'link';
    const online = dijual && !gift && data.sell_channel !== 'pos';   // Gift Voucher hanya dijual di kasir
    const kali = gift ? 1 : Number(data.max_uses) || 1;
    const foto = !data.hapus_foto && !data.image ? t?.image : null;
    // ganti jenis: tipe yang tidak boleh di jenis baru digeser ke Gratis treatment
    const ubahJenis = (j: Jenis) => setData((d) => ({ ...d, jenis: j, type: (j === 'link' && d.type === 'gift') || (j === 'compliment' && d.type !== 'gift') ? 'free_treatment' : d.type }));
    const tipeBoleh = (Object.keys(TIPE) as Tipe[]).filter((k) => (comp ? k === 'gift' || k === 'free_treatment' : !(link && k === 'gift')));
    const ke = (v: string) => (v === '' ? null : Number(v));

    // hanya cabang tempat voucher berlaku yang daftar layanannya ditampilkan dan dikirim
    const berlakuDi = (d: typeof data) => (d.branch_ids.length ? d.branch_ids : branches.map((b) => b.id));
    const milik = (id: number) => semua.find((sv) => sv.id === id)?.branch_id ?? 0;
    const adaPilihan = (d: typeof data) => Object.values(d.selected).some((v) => v.length);

    transform((d) => ({
        // berkas foto dikirim sebagai POST biasa; edit ditandai _method supaya tetap masuk ke rute PUT
        ...(t?.id ? { _method: 'put' } : {}), ...(salinDari ? { salin_foto: salinDari } : {}), kind: comp ? 'personal' : d.jenis, sell_channel: online ? d.sell_channel : 'pos', category: d.category, image: d.image, hapus_foto: d.hapus_foto,
        max_uses: kali, once_per_month: kali > 1 && d.once_per_month, per_treatment: free && d.per_treatment, valid_max: d.validity_mode === 'days' ? d.valid_max || null : null,
        name: d.name, description: d.description, type: d.type, value: free || gift ? null : ke(d.value), max_discount: d.type === 'percent' ? ke(d.max_discount) : null, min_transaction: gift ? null : ke(d.min_transaction),
        min_amount: gift ? ke(d.min_amount) : null, max_amount: gift ? ke(d.min_amount) : null,
        is_compliment: comp,
        sell_price: gift || !dijual ? null : ke(d.sell_price), normal_price: dijual && !gift ? ke(d.normal_price) : null, quota: dijual || link ? ke(d.quota) : null,
        sale_start_date: dijual || link ? d.sale_start_date || null : null, sale_end_date: dijual || link ? d.sale_end_date || null : null,
        cs_commission: dijual && d.cs_commission,
        affiliate_enabled: dijual && d.affiliate_enabled,
        affiliate_discount_type: d.affiliate_discount_type || null, affiliate_discount_value: d.affiliate_discount_type ? ke(d.affiliate_discount_value) : null,
        affiliate_commission_type: d.affiliate_commission_type || null, affiliate_commission_value: d.affiliate_commission_type ? ke(d.affiliate_commission_value) : null,
        validity_mode: d.validity_mode, validity_days: d.validity_mode === 'days' ? ke(d.validity_days) : null, valid_until: d.validity_mode === 'date' ? d.valid_until || null : null,
        branch_scope: d.branch_ids.length ? 'some' : 'all', branch_ids: d.branch_ids,
        // ada centang (walau di cabang yang kini tidak berlaku) tetap "pilih layanan": server menolak bila kosong, tidak diam-diam jadi semua layanan
        // gratis tanpa treatment boleh asal ada produk
        service_scope: !gift && (adaPilihan(d) || (free && !d.products.length)) ? 'some' : 'all',
        services: gift ? [] : Object.entries(d.selected).filter(([id, v]) => v.length && berlakuDi(d).includes(milik(Number(id)))).map(([id, variants]) => ({ service_id: Number(id), variants })), is_active: d.is_active,
        products: gift ? [] : d.products,
    }));

    const setLayanan = (id: number, ids: number[]) => setData('selected', { ...data.selected, [id]: ids });
    const ids = (id: number) => data.selected[id] ?? [];
    const toggleCabang = (id: number) => setData('branch_ids', data.branch_ids.includes(id) ? data.branch_ids.filter((x) => x !== id) : [...data.branch_ids, id]);

    // chip treatment terpilih, dikelompokkan per nama layanan (satu layanan bisa ada di beberapa cabang)
    const cabangBerlaku = branches.filter((b) => berlakuDi(data).includes(b.id));
    const terpilih = semua.filter((sv) => ids(sv.id).length && berlakuDi(data).includes(sv.branch_id));
    const chip = [...new Set(terpilih.map((sv) => sv.name))].map((nama) => {
        const rows = terpilih.filter((sv) => sv.name === nama);
        const durasi = rows.length === 1 && ids(rows[0].id).length < rows[0].variants.length ? rows[0].variants.filter((v) => ids(rows[0].id).includes(v.id)).map((v) => v.duration_min).join(', ') + ' menit' : 'semua durasi';
        return { nama, rows, ket: cabangBerlaku.length > 1 ? `${rows.length} cabang` : durasi };
    });
    const toggleProduk = (id: number) => setData('products', data.products.includes(id) ? data.products.filter((x) => x !== id) : [...data.products, id]);
    const produkDipilih = produk.filter((p) => data.products.includes(p.id));
    const hapusChip = (rows: typeof terpilih) => setData('selected', { ...data.selected, ...Object.fromEntries(rows.map((r) => [r.id, []])) });

    // ---------- ringkasan
    const jual = dijual && !gift ? Number(data.sell_price) || 0 : 0;
    const coret = Number(data.normal_price) || 0;
    const hemat = jual && coret > jual ? Math.round((1 - jual / coret) * 100) : 0;
    const potongan = gift ? `Saldo ${rp(Number(data.min_amount) || 0)}, dipakai bertahap` : free ? (data.per_treatment ? `Gratis ${chip.length} treatment (masing-masing 1x, boleh terpisah)` : terpilih.length || !produkDipilih.length ? 'Gratis 1 treatment' : 'Gratis 1 produk') : `Potongan ${nilaiTeks(data.type, Number(data.value) || 0, Number(data.max_discount) || null)}`;
    // ringkasan cukup 3 nama; daftar lengkapnya sudah terlihat sebagai chip di form
    const ringkas = (n: string[]) => (n.length > 3 ? `${n.slice(0, 3).join(', ')}, dan ${n.length - 3} lainnya` : n.join(', '));
    // tanpa treatment terpilih: semua layanan, kecuali bila ada produk terpilih (voucher khusus produk)
    const untuk = gift ? 'Semua layanan & produk'
        : ringkas([...(terpilih.length ? chip.map((c) => c.nama) : !free && !produkDipilih.length ? ['Semua layanan'] : []), ...produkDipilih.map((p) => p.name)]) || 'Pilih treatment atau produk';
    const cabangTeks = data.branch_ids.length ? branches.filter((b) => data.branch_ids.includes(b.id)).map((b) => pendek(b.name)).join(', ') : 'Semua cabang';
    const berlaku = data.validity_mode === 'days' ? `${data.validity_days || 0} hari sejak terbit${data.valid_max ? `, maks ${tglLokal(data.valid_max, true)}` : ''}` : data.valid_until ? `s/d ${tglLokal(data.valid_until, true)}` : '-';
    const periode = data.sale_start_date || data.sale_end_date
        ? `${data.sale_start_date ? tglLokal(data.sale_start_date, true) : 'Sekarang'} - ${data.sale_end_date ? tglLokal(data.sale_end_date, true) : link ? 'wajib diisi' : 'tanpa batas'}` : link ? 'Wajib diisi' : 'Selama aktif';
    const kvTeks = kv ? (kv.type === 'percent' ? `${kv.value}% dari harga jual` : rp(kv.value)) : '';
    const baris: [string, string][] = [
        ['Cara dapat', comp ? 'Gratis, diberikan lewat halaman Penerima atau halaman Customer' : link ? 'Klaim gratis lewat link' : !dijual ? 'Diterbitkan gratis oleh Admin' : gift ? 'Dibeli di kasir, harga = nominal' : { both: 'Dibeli di kasir dan online', online: 'Dibeli online saja', pos: 'Dibeli di kasir saja' }[data.sell_channel]],
        ...(dijual || link ? [[link ? 'Masa klaim' : 'Periode jual', periode] as [string, string]] : []),
        ['Customer dapat', potongan],
        ...(data.min_transaction && !gift ? [['Min. transaksi', rp(Number(data.min_transaction))] as [string, string]] : []),
        ['Untuk', untuk],
        ...(kali > 1 ? [['Pemakaian', `${kali} kali${data.once_per_month ? ', maks 1x per bulan' : ''}`] as [string, string]] : []),
        ['Berlaku', berlaku],
        ['Cabang', cabangTeks],
        ...(dijual || link ? [['Kuota', data.quota ? `${num(Number(data.quota))} ${link ? 'klaim' : 'voucher'}` : link ? 'Wajib diisi' : 'Tanpa batas'] as [string, string]] : []),
        ...(dijual ? [['Komisi CS', data.cs_commission && kv ? kvTeks : 'Tidak ada'] as [string, string]] : []),
        ...(dijual ? [['Kimaya KOL', data.affiliate_enabled ? 'Ikut' : 'Tidak ikut'] as [string, string]] : []),
        ['Status', data.is_active ? 'Aktif' : 'Nonaktif'],
    ];

    const simpan = (e: React.FormEvent) => { e.preventDefault(); post(t?.id ? `/voucher/template/${t.id}` : '/voucher/template'); };
    let n = 0;

    return (
        <AppLayout title={t?.id ? 'Edit template voucher' : salinDari ? 'Salin voucher' : 'Template voucher baru'} subtitle={t?.id ? 'Treatment, produk, dan cabang yang ditambahkan juga berlaku untuk kode yang sudah terbit. Harga, nilai, dan masa berlaku hanya untuk kode baru' : 'Isi dari atas ke bawah. Ringkasan di kanan menjelaskan hasilnya.'} back={{ href: '/voucher/template', label: 'Voucher' }}>
            <Head title="Template voucher" />
            <form onSubmit={simpan} className="grid grid-cols-1 items-start gap-5 lg:grid-cols-[minmax(0,1fr)_380px]">
                <div className="space-y-5">
                    <Bagian n={++n} title="Voucher" hint="Nama dan syarat yang dilihat customer di struk.">
                        <Field label="Nama voucher" error={err('name')}><input value={data.name} onChange={(e) => setData('name', e.target.value)} className={inputCls} placeholder="Contoh: Voucher Relax 250rb" /></Field>
                        <Field label="Deskripsi / syarat (opsional)" error={err('description')} hint="Tampil di struk dan halaman Cek voucher.">
                            <textarea rows={2} maxLength={1000} value={data.description} onChange={(e) => setData('description', e.target.value)} className={`${inputCls} h-auto py-3`} placeholder="Syarat atau keterangan singkat" />
                        </Field>
                        <Judul label="Status">
                            <div className="flex items-center gap-3 pt-1"><Toggle on={data.is_active} onChange={(v) => setData('is_active', v)} /><span className="text-[14px]">{data.is_active ? 'Aktif' : 'Nonaktif'}</span></div>
                        </Judul>
                    </Bagian>

                    <Bagian n={++n} title="Jenis" hint="Bagaimana customer mendapat voucher ini. Satu voucher hanya satu jenis.">
                        <Seg options={(Object.keys(JENIS) as Jenis[]).map((k) => [k, JENIS[k][0]] as const)} value={data.jenis} onChange={ubahJenis} />
                        <p className="text-[13px] text-[#5F5F5F]">{JENIS[data.jenis][2]}</p>
                        {err('kind') && <p className="text-[12px] text-[#E5483B]">{err('kind')}</p>}
                        {t?.link && <Field label="Link voucher" hint="Alamat ini tidak berubah walau nama voucher diganti."><input readOnly className={inputCls} value={t.link} onFocus={(e) => e.target.select()} /></Field>}
                    </Bagian>

                    <Bagian n={++n} title="Isi voucher" hint="Apa yang didapat customer saat voucher dipakai.">
                        <Judul label="Tipe">
                            <Seg options={tipeBoleh.map((k) => [k, comp && k === 'gift' ? 'Saldo' : TIPE[k][0]] as const)} value={data.type} onChange={(v) => setData('type', v)} />
                        </Judul>
                        {err('type') && <p className="text-[12px] text-[#E5483B]">{err('type')}</p>}
                        {gift && (
                            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                                <Field label="Nominal (Rp)" error={err('min_amount')} hint={comp ? undefined : 'Sekaligus harga jual'}><Rupiah value={data.min_amount} onChange={(v) => setData('min_amount', v)} /></Field>
                                <p className="text-[12px] text-[#8C8C8C] sm:col-span-2">Nominal tetap, tidak bisa diubah saat {comp ? 'diberikan' : 'dijual atau diterbitkan'}. Saldo bisa dipakai bertahap untuk layanan dan produk sampai habis atau kedaluwarsa.</p>
                            </div>
                        )}
                        {!gift && (<>
                        <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
                            {!free && (
                                <Field label="Nilai potongan" error={err('value')}>
                                    {data.type === 'percent'
                                        ? <div className="relative"><input inputMode="numeric" className={`${inputCls} pr-10`} value={data.value} onChange={(e) => setData('value', e.target.value.replace(/\D/g, ''))} /><span className="absolute right-4 top-3 text-[#8C8C8C]">%</span></div>
                                        : <Rupiah value={data.value} onChange={(v) => setData('value', v)} />}
                                </Field>
                            )}
                            {data.type === 'percent' && <Field label="Maks potongan" error={err('max_discount')} hint="Kosong = tanpa batas"><Rupiah value={data.max_discount} onChange={(v) => setData('max_discount', v)} /></Field>}
                            <Field label="Minimal transaksi" error={err('min_transaction')} hint="Kosong = tanpa minimal"><Rupiah value={data.min_transaction} onChange={(v) => setData('min_transaction', v)} /></Field>
                        </div>

                        <div className="grid grid-cols-1 items-start gap-4 md:grid-cols-2">
                            <div className={pilihBuka ? 'md:col-span-2' : ''}>
                                <div className="text-[13px] font-medium">Treatment</div>
                                <div className="mt-1 flex max-h-40 flex-wrap gap-2 overflow-y-auto">
                                    <button type="button" onClick={() => setPilihBuka(!pilihBuka)} className="h-9 rounded-xl border border-[#DADADA] px-3 text-[13px] font-medium hover:border-pri hover:text-pri">{pilihBuka ? 'Tutup daftar' : '+ Pilih treatment'}</button>
                                    {chip.map((c) => (
                                        <span key={c.nama} className="inline-flex items-center gap-2 rounded-xl bg-[#F4F4F4] px-3 py-2 text-[13px]">
                                            <b className="font-semibold">{c.nama}</b><span className="text-[#8C8C8C]">{c.ket}</span>
                                            <button type="button" onClick={() => hapusChip(c.rows)} className="text-[#8C8C8C] hover:text-[#E5483B]" aria-label={`Hapus ${c.nama}`}>x</button>
                                        </span>
                                    ))}
                                </div>
                                {err('services') && <p className="mt-2 text-[12px] text-[#E5483B]">{err('services')}</p>}
                                {pilihBuka && (
                                    <div className="mt-3 rounded-2xl border border-[#EEE] p-4">
                                        <CariLokal value={q} onChange={setQ} />
                                        <div className="mt-3 max-h-[480px] space-y-3 overflow-y-auto">
                                            {cabangBerlaku.map((b) => {
                                                const kategori = (layanan.find((x) => x.id === b.id)?.kategori ?? []).map((k) => ({ ...k, services: k.services.filter((s) => cocok(s.name, q)) })).filter((k) => k.services.length);
                                                const jml = semua.filter((sv) => sv.branch_id === b.id && ids(sv.id).length).length;
                                                if (q.trim() && !kategori.length) return null;   // saat mencari, cabang tanpa hasil disembunyikan
                                                return (
                                                    <details key={b.id} open={cabangBerlaku.length === 1 || jml > 0 || q.trim() !== ''} className="rounded-2xl bg-[#F8F8F8] p-4">
                                                        <summary className="cursor-pointer text-[15px] font-semibold">{pendek(b.name)} <span className="ml-1 text-[13px] font-normal text-[#8C8C8C]">{jml} layanan dipilih</span></summary>
                                                        {kategori.length === 0 && <p className="mt-2 text-[13px] text-[#8C8C8C]">Cabang ini belum punya layanan aktif.</p>}
                                                        {kategori.map((k) => (
                                                            <div key={k.name} className="mt-3">
                                                                <div className="text-[12px] font-semibold uppercase tracking-wide text-[#8C8C8C]">{k.name}</div>
                                                                {k.services.map((s) => {
                                                                    const on = ids(s.id).length > 0;
                                                                    return (
                                                                        <div key={s.id} className="mt-2">
                                                                            <label className="flex items-center gap-3 text-[14px] font-medium"><input type="checkbox" className="size-5 accent-[#2563EB]" checked={on} onChange={() => setLayanan(s.id, on ? [] : s.variants.map((v) => v.id))} />{s.name}</label>
                                                                            {on && s.variants.length > 1 && (
                                                                                <div className="ml-8 mt-1 flex flex-wrap gap-x-5 gap-y-1">
                                                                                    {s.variants.map((v) => (
                                                                                        <label key={v.id} className="flex items-center gap-2 text-[13px] text-[#5F5F5F]"><input type="checkbox" className="size-4 accent-[#2563EB]" checked={ids(s.id).includes(v.id)} onChange={() => setLayanan(s.id, ids(s.id).includes(v.id) ? ids(s.id).filter((x) => x !== v.id) : [...ids(s.id), v.id])} />{v.duration_min} menit</label>
                                                                                    ))}
                                                                                </div>
                                                                            )}
                                                                        </div>
                                                                    );
                                                                })}
                                                            </div>
                                                        ))}
                                                    </details>
                                                );
                                            })}
                                        </div>
                                    </div>
                                )}
                                <p className="mt-2 text-[12px] text-[#8C8C8C]">
                                    {free ? 'Voucher gratis wajib memilih treatment atau produk yang berlaku.' : 'Treatment dan produk kosong = berlaku untuk semua layanan.'} Varian yang tidak dicentang tidak bisa dipakai (tidak ada upgrade durasi).
                                </p>
                            {free && (
                                <div className="mt-3">
                                    <label className="flex items-center gap-3 text-[14px] font-medium"><input type="checkbox" className="size-5 accent-[#2563EB]" checked={data.per_treatment} onChange={(e) => setData('per_treatment', e.target.checked)} />Voucher paket: 1 voucher untuk beberapa treatment sekaligus</label>
                                    <p className="ml-8 mt-1 text-[12px] text-[#8C8C8C]">Contoh: Body Wrap 120 + Hair Mask, masing-masing gratis 1x. Dipakai dua-duanya dalam 1 transaksi: voucher habis. Dipakai salah satu dulu: sisanya masih bisa dipakai nanti.</p>
                                    {err('per_treatment') && <p className="ml-8 mt-1 text-[12px] text-[#E5483B]">{err('per_treatment')}</p>}
                                </div>
                            )}
                            </div>

                            <div className={produkBuka ? 'md:col-span-2' : ''}>
                                <div className="text-[13px] font-medium">Produk</div>
                                <div className="mt-1 flex flex-wrap gap-2">
                                    {produkDipilih.map((p) => (
                                        <span key={p.id} className="inline-flex items-center gap-2 rounded-xl bg-[#F4F4F4] px-3 py-2 text-[13px]">
                                            <b className="font-semibold">{p.name}</b><span className="text-[#8C8C8C]">{rp(p.price)}</span>
                                            <button type="button" onClick={() => toggleProduk(p.id)} className="text-[#8C8C8C] hover:text-[#E5483B]" aria-label={`Hapus ${p.name}`}>x</button>
                                        </span>
                                    ))}
                                    <button type="button" onClick={() => setProdukBuka(!produkBuka)} className="h-9 rounded-xl border border-[#DADADA] px-3 text-[13px] font-medium hover:border-pri hover:text-pri">{produkBuka ? 'Tutup daftar' : '+ Pilih produk'}</button>
                                </div>
                                {err('products') && <p className="mt-2 text-[12px] text-[#E5483B]">{err('products')}</p>}
                                {produkBuka && (
                                    <div className="mt-3 rounded-2xl border border-[#EEE] p-4">
                                        <CariLokal value={qp} onChange={setQp} placeholder="Cari produk" />
                                        <div className="mt-3 max-h-[360px] space-y-2 overflow-y-auto rounded-2xl bg-[#F8F8F8] p-4">
                                            {produk.length === 0 && <p className="text-[13px] text-[#8C8C8C]">Belum ada produk yang dijual.</p>}
                                            {produk.filter((p) => cocok(p.name, qp)).map((p) => (
                                                <label key={p.id} className="flex items-center gap-3 text-[14px] font-medium">
                                                    <input type="checkbox" className="size-5 accent-[#2563EB]" checked={data.products.includes(p.id)} onChange={() => toggleProduk(p.id)} />
                                                    <span className="flex-1">{p.name}</span><span className="text-[13px] font-normal text-[#8C8C8C]">{rp(p.price)}</span>
                                                </label>
                                            ))}
                                        </div>
                                    </div>
                                )}
                                <p className="mt-2 text-[12px] text-[#8C8C8C]">Pilih bila voucher berlaku untuk produk tertentu. Hanya produk yang dipilih (tanpa treatment) = voucher khusus produk itu.</p>
                            </div>
                        </div>

                        <div className="grid grid-cols-1 items-start gap-3 sm:grid-cols-2">
                            <Field label="Bisa dipakai berapa kali" error={err('max_uses')} hint="Per kode. Satu transaksi hanya memakai satu jatah."><div className="relative"><input inputMode="numeric" className={`${inputCls} pr-14`} value={data.max_uses} onChange={(e) => setData('max_uses', e.target.value.replace(/\D/g, ''))} /><span className="absolute right-4 top-3 text-[13px] text-[#8C8C8C]">kali</span></div></Field>
                            {kali > 1 && (
                                <div className="sm:pt-8">
                                    <label className="flex items-center gap-3 text-[14px] font-medium"><input type="checkbox" className="size-5 accent-[#2563EB]" checked={data.once_per_month} onChange={(e) => setData('once_per_month', e.target.checked)} />Maksimal 1x per bulan</label>
                                    <p className="ml-8 mt-1 text-[12px] text-[#8C8C8C]">Jatah berikutnya terbuka tanggal 1 bulan depan. Contoh gratis treatment 1 tahun: 12 kali, berlaku 365 hari.</p>
                                </div>
                            )}
                        </div>
                        </>)}
                    </Bagian>

                    {link && <Bagian n={++n} title="Klaim" hint="Customer membuka link, mengisi nama dan nomor HP, lalu langsung mendapat kode. Tanpa login.">
                        <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
                            <Field label="Mulai diklaim" error={err('sale_start_date')} hint="Kosong = mulai sekarang"><input type="date" className={inputCls} value={data.sale_start_date} onChange={(e) => setData('sale_start_date', e.target.value)} /></Field>
                            <Field label="Terakhir diklaim" error={err('sale_end_date')} hint="Wajib. Tanggal ini masih bisa klaim"><input type="date" className={inputCls} value={data.sale_end_date} onChange={(e) => setData('sale_end_date', e.target.value)} /></Field>
                            <Field label="Jumlah klaim" error={err('quota')} hint="Wajib. Satu nomor HP hanya bisa klaim sekali"><input inputMode="numeric" className={inputCls} value={data.quota} onChange={(e) => setData('quota', e.target.value.replace(/\D/g, ''))} /></Field>
                        </div>
                        {!t?.link && <p className="text-[12px] text-[#8C8C8C]">Link dibuat otomatis dari nama voucher setelah disimpan. Salin dari daftar voucher.</p>}
                    </Bagian>}

                    {dijual && <Bagian n={++n} title="Penjualan" hint="Harga, tempat jual, komisi CS, dan periode penjualan.">
                        {gift ? <p className="text-[13px] text-[#5F5F5F]">Harga jual sama dengan nominal di atas. Gift Voucher hanya dijual di kasir.</p> : (<>
                        <Judul label="Dijual di"><Seg options={[['both', 'Kasir dan online'], ['online', 'Hanya online'], ['pos', 'Hanya kasir']] as const} value={data.sell_channel} onChange={(v) => setData('sell_channel', v)} /></Judul>
                        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                            <Field label="Harga jual" error={err('sell_price')} hint={online ? 'Berlaku sama di kasir dan online.' : 'Isi 0 untuk dijual gratis di kasir.'}><Rupiah value={data.sell_price} onChange={(v) => setData('sell_price', v)} /></Field>
                            <Field label="Harga coret (normal)" error={err('normal_price')} hint={hemat ? `Tampil dicoret. Hemat ${hemat}%.` : 'Opsional, tampil dicoret.'}><Rupiah value={data.normal_price} onChange={(v) => setData('normal_price', v)} /></Field>
                        </div>
                        {online && (
                            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                                <Field label="Kategori di katalog (opsional)" error={err('category')} hint="Dipakai untuk saringan di katalog online."><input list="kategori-voucher" maxLength={60} className={inputCls} value={data.category} onChange={(e) => setData('category', e.target.value)} /></Field>
                                <datalist id="kategori-voucher">{kategoris.map((k) => <option key={k} value={k} />)}</datalist>
                                <div>
                                    <Field label="Foto (opsional)" error={err('image')} hint="JPG atau PNG, maksimal 3 MB. Tanpa foto, kartu voucher digambar otomatis."><input type="file" accept="image/*" onChange={(e) => setData((d) => ({ ...d, image: e.target.files?.[0] ?? null, hapus_foto: false }))} className="pt-2 text-[12px]" /></Field>
                                    {foto && <div className="mt-2 flex items-center gap-3"><img src={foto} alt="Foto voucher" className="h-20 rounded-xl object-cover" /><button type="button" onClick={() => setData('hapus_foto', true)} className="text-[12px] font-semibold text-[#E5483B]">Hapus foto</button></div>}
                                </div>
                            </div>
                        )}
                        </>)}
                                <div>
                                    <label className="flex items-center gap-3 text-[14px] font-medium"><input type="checkbox" className="size-5 accent-[#2563EB]" checked={data.cs_commission} onChange={(e) => setData('cs_commission', e.target.checked)} />Beri komisi CS untuk voucher ini</label>
                                    {err('cs_commission') && <p className="ml-8 mt-1 text-[12px] text-[#E5483B]">{err('cs_commission')}</p>}
                                    <p className="ml-8 mt-1 text-[12px] text-[#8C8C8C]">
                                        {kv ? `${kvTeks} per voucher terjual untuk CS bertugas, sesuai aturan komisi Voucher.` : 'Aturan komisi Voucher belum ada, centang belum menghasilkan komisi.'}{' '}
                                        <Link href="/komisi/aturan" className="font-medium text-pri">Atur di menu Komisi</Link>
                                    </p>
                                </div>
                                <div>
                                    <label className="flex items-center gap-3 text-[14px] font-medium"><input type="checkbox" className="size-5 accent-[#2563EB]" checked={data.affiliate_enabled} onChange={(e) => setData('affiliate_enabled', e.target.checked)} />Ikut Kimaya KOL</label>
                                    <p className="ml-8 mt-1 text-[12px] text-[#8C8C8C]">Anggota KOL bisa menjual voucher ini lewat kodenya. Pembeli dapat diskon, anggota dapat komisi.</p>
                                    {data.affiliate_enabled && (
                                        <div className="ml-8 mt-3 grid grid-cols-1 gap-4 sm:grid-cols-2">
                                            <NilaiCircle label="Diskon pembeli" bawaan={circleBawaan.discount_type === 'percent' ? `${circleBawaan.discount_value}%` : rp(circleBawaan.discount_value)}
                                                tipe={data.affiliate_discount_type} nilai={data.affiliate_discount_value} error={err('affiliate_discount_value')}
                                                onTipe={(v) => setData('affiliate_discount_type', v)} onNilai={(v) => setData('affiliate_discount_value', v)} />
                                            <NilaiCircle label="Komisi anggota" bawaan={circleBawaan.commission_type === 'percent' ? `${circleBawaan.commission_value}%` : rp(circleBawaan.commission_value)}
                                                tipe={data.affiliate_commission_type} nilai={data.affiliate_commission_value} error={err('affiliate_commission_value')}
                                                onTipe={(v) => setData('affiliate_commission_type', v)} onNilai={(v) => setData('affiliate_commission_value', v)} />
                                        </div>
                                    )}
                                </div>
                                <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
                                    <Field label="Mulai dijual" error={err('sale_start_date')} hint="Kosong = mulai sekarang"><input type="date" className={inputCls} value={data.sale_start_date} onChange={(e) => setData('sale_start_date', e.target.value)} /></Field>
                                    <Field label="Berhenti dijual" error={err('sale_end_date')} hint="Kosong = selama voucher aktif"><input type="date" className={inputCls} value={data.sale_end_date} onChange={(e) => setData('sale_end_date', e.target.value)} /></Field>
                                    <Field label="Kuota" error={err('quota')} hint="Kasir dan online dihitung jadi satu. Kosong = tanpa batas"><input inputMode="numeric" className={inputCls} value={data.quota} onChange={(e) => setData('quota', e.target.value.replace(/\D/g, ''))} /></Field>
                                </div>
                    </Bagian>}

                    <Bagian n={++n} title="Masa pakai & cabang" hint="Kapan dan di cabang mana kode voucher bisa dipakai.">
                        <Judul label="Masa berlaku"><Seg options={[['days', 'Jumlah hari'], ['date', 'Sampai tanggal']] as const} value={data.validity_mode} onChange={(v) => setData('validity_mode', v)} /></Judul>
                        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                            {data.validity_mode === 'days'
                                ? <Field label="Berlaku selama" error={err('validity_days')} hint="Dihitung sejak kode diterbitkan"><div className="relative"><input inputMode="numeric" className={`${inputCls} pr-14`} value={data.validity_days} onChange={(e) => setData('validity_days', e.target.value.replace(/\D/g, ''))} /><span className="absolute right-4 top-3 text-[13px] text-[#8C8C8C]">hari</span></div></Field>
                                : <Field label="Berlaku sampai" error={err('valid_until')}><input type="date" className={inputCls} value={data.valid_until} onChange={(e) => setData('valid_until', e.target.value)} /></Field>}
                            {data.validity_mode === 'days' && <Field label="Paling lambat (opsional)" error={err('valid_max')} hint="Batas akhir walau jumlah harinya belum habis"><input type="date" className={inputCls} value={data.valid_max} onChange={(e) => setData('valid_max', e.target.value)} /></Field>}
                        </div>
                        <Judul label="Cabang berlaku" hint="Voucher hanya dijual dan dipakai di cabang tempat voucher berlaku.">
                            <div className="flex flex-wrap gap-2">
                                {[{ id: 0, name: 'Semua cabang' }, ...branches].map((b) => {
                                    const on = b.id === 0 ? !data.branch_ids.length : data.branch_ids.includes(b.id);
                                    return <button type="button" key={b.id} onClick={() => (b.id === 0 ? setData('branch_ids', []) : toggleCabang(b.id))} className={`h-9 rounded-full px-4 text-[13px] font-medium ${on ? 'bg-pri text-white' : 'border border-[#DADADA] bg-white text-[#5F5F5F] hover:border-pri'}`}>{pendek(b.name)}</button>;
                                })}
                            </div>
                            {err('branch_ids') && <p className="mt-2 text-[12px] text-[#E5483B]">{err('branch_ids')}</p>}
                        </Judul>
                    </Bagian>
                </div>

                <aside className="lg:sticky lg:top-6">
                    <div className="space-y-4 rounded-3xl bg-white p-6">
                        <div className="text-[12px] font-semibold tracking-wide text-[#8C8C8C]">RINGKASAN</div>
                        <div className="rounded-2xl bg-pri-tint p-4 text-[13px]">
                            <div className="font-semibold text-pri">Pratinjau di struk</div>
                            <div className="mt-1 text-[16px] font-semibold">{data.name || 'Nama voucher'}</div>
                            <div className="mt-1 leading-5 text-[#5F5F5F]">{potongan} · {untuk} · {cabangTeks} · {berlaku}</div>
                            {data.description.trim() && <div className="mt-1 whitespace-pre-line leading-5 text-[#5F5F5F]">{data.description.trim()}</div>}
                        </div>
                        {jual > 0 && (
                            <div className="flex flex-wrap items-center gap-2.5">
                                <b className="text-[22px]">{rp(jual)}</b>
                                {coret > jual && <s className="text-[14px] text-[#ABABAB]">{rp(coret)}</s>}
                                {hemat > 0 && <span className="rounded-full bg-[#E3F6EC] px-2 py-0.5 text-[12px] font-semibold text-[#2EAE74]">Hemat {hemat}%</span>}
                            </div>
                        )}
                        <dl className="space-y-2.5 border-y border-[#EEE] py-4">
                            {baris.map(([k, v]) => <div key={k} className="flex justify-between gap-4 text-[13px]"><dt className="shrink-0 text-[#8C8C8C]">{k}</dt><dd className="text-right font-medium">{v}</dd></div>)}
                        </dl>
                        <Btn disabled={processing} className="!h-12 w-full">{processing ? 'Menyimpan...' : t?.id ? 'Simpan perubahan' : 'Simpan template'}</Btn>
                        <Link href="/voucher/template" className="grid h-12 place-items-center rounded-full border border-[#DADADA] bg-white text-[14px] font-semibold">Batal</Link>
                        {Object.keys(errors).length > 0 && <p className="text-[12px] text-[#E5483B]">Ada isian yang belum benar, cek tanda merah di form.</p>}
                    </div>
                </aside>
            </form>
        </AppLayout>
    );
}
