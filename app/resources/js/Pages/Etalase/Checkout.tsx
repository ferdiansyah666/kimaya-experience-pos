import { Head, router, useForm, usePage } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import { Field, inputCls } from '@/Components/ui';
import { InputHp } from '@/Components/InputHp';
import { hpInput, hpTampil, rp } from '@/lib/format';
import EtalaseLayout, { isian, keranjang, useBase, useKatalog } from './Layout';

type Item = { key: string; template_id?: number; variant_id?: number; name: string; price: number; qty: number; kind: string; circle_diskon: number };
// jual = cabang ini menjual semua isi pesanan; bisa = jual dan rekeningnya sudah diisi Admin
type Cabang = { id: number; name: string; jual: boolean; bisa: boolean };

// Cabang wajib dipilih: menentukan rekening transfer dan CS yang dihubungi. Pembeli tanpa akun: cukup nama dan HP (member yang masuk: terisi otomatis dari datanya). Tanggal lahir hanya diminta bila ada Magic Card.
export default function Checkout({ items, adaMember, cabangs, dibuang, isi }: { items: Item[]; adaMember: boolean; cabangs: Cabang[]; dibuang: boolean; isi: { name: string; phone: string | null; birth_date: string | null } | null }) {
    const base = useBase();
    const katalog = useKatalog();
    const circle = usePage<{ circle: { code: string; status: string } | null }>().props.circle;
    const hpAkun = hpInput(isi?.phone ?? null);
    const [lama] = useState(isian.baca);   // isian yang tersimpan dari kunjungan sebelumnya
    const f = useForm({ branch_id: lama?.branch_id ?? null, name: isi?.name ?? lama?.name ?? '', phone: isi ? hpAkun : lama?.phone ?? '', birth_date: isi?.birth_date ?? '', coupon: lama?.coupon ?? '' });
    const cabang = cabangs.find((c) => c.id === f.data.branch_id && c.bisa);   // pilihan yang tidak lagi bisa dipakai dianggap belum memilih
    const langsung = usePage().url.includes('beli=1');   // dari Buy now: halaman ini hanya berisi barang itu, bukan seluruh keranjang
    const { name, phone, coupon, branch_id } = f.data;
    useEffect(() => {
        // nama dan HP member selalu dari akunnya, jadi hanya milik tamu yang disimpan
        if (items.length) isian.simpan({ ...(isi ? {} : { name, phone }), coupon, branch_id });
    }, [name, phone, coupon, branch_id]);
    // Member yang masuk: nama dan HP terkunci ke akunnya supaya pesanan masuk ke dashboard-nya. Toggle membuka kolom untuk membeli atas nama orang lain.
    const [lain, setLain] = useState(false);
    const kunci = !!isi && !lain;
    const ubahLain = (on: boolean) => { setLain(on); f.setData((d) => ({ ...d, name: on ? '' : (isi?.name ?? ''), phone: on ? '' : hpAkun })); };
    // isi pesanan selalu diambil dari daftar terbaru (bukan disimpan di form), karena jumlah bisa diubah di halaman ini
    f.transform((d) => ({ ...d, branch_id: cabang?.id ?? null, items: items.map((i) => ({ template_id: i.template_id, variant_id: i.variant_id, qty: i.qty })) }));
    // ubah jumlah atau hapus (q = 0): simpan ke keranjang browser lalu muat ulang rincian dari server; isian pembeli tetap
    const ubahJumlah = (i: Item, q: number) => {
        const baru = Object.fromEntries(items.map((x) => [x.key, x.key === i.key ? Math.min(q, x.kind === 'membership' ? 1 : 20) : x.qty]));
        const k = { ...keranjang.baca(), ...baru };
        if (q < 1) delete k[i.key];
        keranjang.simpan(k);
        router.get(`${base}/checkout?${langsung ? keranjang.langsung(baru) : keranjang.query(k)}`, {}, { preserveState: true, preserveScroll: true, replace: true });
    };
    // pesanan berhasil dibuat: isian tersimpan dihapus dan barang yang dipesan keluar dari keranjang
    const pesan = () => f.post(`${base}/pesan`, { onSuccess: () => { isian.hapus(); const k = { ...keranjang.baca() }; for (const x of items) delete k[x.key]; keranjang.simpan(k); } });
    const err = f.errors as Record<string, string>;
    // Diskon Circle hanya bila kodenya sah DAN kolom kupon kosong: mengisi kupon menggantikan kode Circle (satu pesanan satu kode).
    const pakaiCircle = circle?.status === 'aktif' && f.data.coupon.trim() === '';
    const diskon = pakaiCircle ? items.reduce((s, i) => s + i.circle_diskon * i.qty, 0) : 0;
    const total = items.reduce((s, i) => s + i.price * i.qty, 0) - diskon;

    // Setelah cabang, nama, dan HP terisi, simpan keranjang di server supaya CS bisa menghubungi bila pembeli berhenti di sini
    const simpanKeranjang = (cab = cabang?.id) => {
        if (!cab || f.data.name.trim().length < 2 || f.data.phone.replace(/\D/g, '').length < 9) return;
        const token = decodeURIComponent(document.cookie.split('; ').find((c) => c.startsWith('XSRF-TOKEN='))?.split('=')[1] ?? '');
        fetch(`${base}/keranjang`, {
            method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-XSRF-TOKEN': token },
            body: JSON.stringify({ name: f.data.name, phone: f.data.phone, branch_id: cab, items: items.map((i) => ({ name: i.name, qty: i.qty, price: i.price })) }),
        }).catch(() => undefined);
    };

    if (items.length === 0) {
        return <EtalaseLayout tab="toko" back={{ href: katalog, label: 'Semua produk' }}><Head title="Checkout" /><div className="rounded-3xl bg-white p-10 text-center text-mute">Keranjang kosong. Pilih produk dulu.</div></EtalaseLayout>;
    }

    return (
        <EtalaseLayout tab="toko" cabang={cabang?.name} back={{ href: katalog, label: 'Tambah produk' }}>
            <Head title="Checkout" />
            <form onSubmit={(e) => { e.preventDefault(); pesan(); }} className="grid gap-5 md:grid-cols-[1fr_340px]">
                <section className="space-y-4 rounded-3xl bg-white p-5">
                    <fieldset>
                        <legend className="text-[22px] font-semibold">Pilih cabang</legend>
                        <p className="mt-1 text-[13px] text-ink2">Rekening transfer dan CS mengikuti cabang ini.</p>
                        {!cabangs.some((c) => c.bisa) && (
                            <p role="alert" className="mt-3 rounded-xl bg-warn-tint px-4 py-3 text-[13px] text-warn">
                                {cabangs.some((c) => c.jual) ? 'Cabang yang menjual pesanan ini belum bisa menerima pembayaran online. Hubungi CS untuk membeli.' : 'Tidak ada cabang yang menjual semua isi pesanan ini. Hapus salah satu, lalu beli dalam pesanan terpisah.'}
                            </p>
                        )}
                        <div className="mt-3 grid gap-2 sm:grid-cols-2">
                            {cabangs.map((c) => (
                                <label key={c.id} className={`flex min-h-12 items-center gap-3 rounded-2xl border px-4 py-2.5 text-[14px] leading-snug ${!c.bisa ? 'cursor-not-allowed border-garis bg-kanvas text-mute' : cabang?.id === c.id ? 'cursor-pointer border-pri bg-pri-tint font-semibold' : 'cursor-pointer border-garis hover:border-pri'}`}>
                                    <input type="radio" name="cabang" required checked={cabang?.id === c.id} disabled={!c.bisa} onChange={() => { f.setData('branch_id', c.id); f.clearErrors('branch_id'); simpanKeranjang(c.id); }} className="size-4 shrink-0 accent-pri" />
                                    <span>{c.name}{!c.bisa && <span className="block text-[12px]">{c.jual ? 'Belum tersedia' : 'Voucher tidak dijual di sini'}</span>}</span>
                                </label>
                            ))}
                        </div>
                        {f.errors.branch_id && <p className="mt-2 text-[13px] text-bad">{f.errors.branch_id}</p>}
                    </fieldset>
                    <h1 className="border-t border-garis pt-5 text-[22px] font-semibold">Data pembeli</h1>
                    {isi && (
                        <label className="flex cursor-pointer items-center justify-between gap-3 rounded-2xl bg-lembut px-4 py-3 text-[14px] font-medium">
                            Beli untuk orang lain?
                            <input type="checkbox" role="switch" checked={lain} onChange={(e) => ubahLain(e.target.checked)} className="size-5 accent-pri" />
                        </label>
                    )}
                    <Field label="Nama" error={f.errors.name}><input className={kunci ? `${inputCls} bg-lembut text-ink2` : inputCls} readOnly={kunci} value={f.data.name} onChange={(e) => f.setData('name', e.target.value)} onBlur={() => simpanKeranjang()} autoComplete="name" /></Field>
                    <Field label="Nomor HP (WhatsApp)" error={f.errors.phone} hint={kunci ? undefined : lain ? 'Voucher dan poin masuk ke akun pemilik nomor ini, bukan ke akun Anda.' : 'Dipakai CS bila ada kendala, dan untuk mengirim Member ID.'}>{kunci
                        ? <input className={`${inputCls} bg-lembut text-ink2`} readOnly inputMode="tel" value={hpTampil(isi!.phone)} />
                        : <InputHp key={String(lain)} value={f.data.phone} onChange={(v) => f.setData('phone', v)} onBlur={() => simpanKeranjang()} />}</Field>
                    {adaMember && <Field label="Tanggal lahir" error={f.errors.birth_date} hint="Untuk bonus ulang tahun member."><input type="date" className={inputCls} value={f.data.birth_date} onChange={(e) => f.setData('birth_date', e.target.value)} /></Field>}
                    <Field label="Kode kupon (opsional)" error={f.errors.coupon} hint={circle?.status === 'aktif' ? `Kode KOL ${circle.code} terpasang dari link. Satu pesanan hanya boleh satu kode: mengisi kupon di sini menggantikannya.` : undefined}><input className={inputCls} value={f.data.coupon} onChange={(e) => f.setData('coupon', e.target.value.toUpperCase())} /></Field>
                    {err.items && <div className="rounded-xl bg-bad-tint px-4 py-2 text-[13px] text-bad">{err.items}</div>}
                </section>
                <aside className="h-fit rounded-3xl bg-white p-5">
                    <h2 className="text-[16px] font-semibold">Ringkasan</h2>
                    {cabang && <div className="text-[12px] text-mute">Cabang {cabang.name}</div>}
                    {dibuang && <div className="mt-2 rounded-xl bg-warn-tint px-3 py-2 text-[12px] text-warn">Sebagian isi keranjang sudah tidak dijual, jadi tidak ikut dihitung.</div>}
                    <div className="mt-3 space-y-2 text-[13px]">
                        {items.map((i) => (
                            <div key={i.key} className="border-b border-garis pb-2 last:border-0">
                                <div className="flex justify-between gap-3"><span>{i.name}</span><b className="whitespace-nowrap">{rp(i.price * i.qty)}</b></div>
                                <div className="mt-1.5 flex items-center justify-between">
                                    <div className="flex items-center gap-2">
                                        <button type="button" onClick={() => ubahJumlah(i, i.qty - 1)} aria-label="Kurangi" className="size-7 rounded-full border border-garis">-</button>
                                        <span className="w-5 text-center font-semibold">{i.qty}</span>
                                        <button type="button" onClick={() => ubahJumlah(i, i.qty + 1)} aria-label="Tambah" disabled={i.qty >= (i.kind === 'membership' ? 1 : 20)} className="size-7 rounded-full border border-garis disabled:opacity-40">+</button>
                                    </div>
                                    <button type="button" onClick={() => ubahJumlah(i, 0)} className="text-[12px] text-bad">Hapus</button>
                                </div>
                            </div>
                        ))}
                    </div>
                    {diskon > 0 && <div className="mt-3 flex justify-between border-t border-garis pt-3 text-[13px]"><span>Diskon KOL ({circle?.code})</span><span>-{rp(diskon)}</span></div>}
                    <div className={`flex justify-between ${diskon > 0 ? 'mt-2' : 'mt-3 border-t border-garis pt-3'} text-[15px]`}><b>Total</b><b>{rp(total)}</b></div>
                    <p className="mt-1 text-[11px] text-mute">Kode unik 1-999 ditambahkan agar transfer Anda dikenali otomatis. Diskon kupon dihitung saat pesanan dibuat.</p>
                    <button disabled={f.processing || !cabangs.some((c) => c.bisa)} className="mt-4 h-12 w-full rounded-full bg-pri text-[15px] font-semibold text-white disabled:opacity-60">Buat pesanan</button>
                    <p className="mt-3 text-center text-[12px] text-mute">Dengan memesan, kamu menyetujui <a href={`${base}/syarat-ketentuan`} target="_blank" className="underline underline-offset-2">Syarat dan ketentuan</a> serta <a href={`${base}/kebijakan-privasi`} target="_blank" className="underline underline-offset-2">Kebijakan privasi</a>.</p>
                </aside>
            </form>
        </EtalaseLayout>
    );
}
