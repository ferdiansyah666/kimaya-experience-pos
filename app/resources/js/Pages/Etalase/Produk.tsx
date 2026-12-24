import { Head, Link, router, usePage } from '@inertiajs/react';
import { Minus, Plus } from '@phosphor-icons/react';
import { useState } from 'react';
import { rp } from '@/lib/format';
import { fotoVoucher, GRID_VOUCHER, hemat, KartuProduk, Kupon, Terkunci, type Produk as P } from './KartuVoucher';
import EtalaseLayout, { keranjang, useBase, useKatalog } from './Layout';

type V = { id: string; kind: 'voucher' | 'membership'; isi: string; price: number; normal_price: number | null; masa: string; habis: boolean; circle_diskon: number };
type Props = { p: { name: string; category: string | null; description: string | null; terms: string | null; image: string | null; rincian: [string, string][]; cabang_code: string; cabang_name: string }; variants: V[]; lain: P[] };

const SYARAT = [
    'Tunjukkan kode atau QR ke kasir sebelum treatment dimulai.',
    'Jadwal sebaiknya dibuat lebih dulu lewat WhatsApp cabang.',
    'Voucher yang sudah dibayar tidak dapat dikembalikan dananya, kecuali karena kesalahan dari pihak kami.',
];

// Halaman beli voucher sesuai Hi-Fi: kupon di kiri (QR masih terkunci), harga, jumlah, dan syarat di kanan, bar beli di bawah layar HP.
export default function Produk({ p, variants, lain }: Props) {
    const base = useBase();
    const katalog = useKatalog();
    const hp = !!usePage<{ memberNama: string | null }>().props.memberNama;   // tampilan foto besar hanya untuk member di HP
    const rincian: [string, string][] = [...(p.category ? [['Kategori', p.category] as [string, string]] : []), ...p.rincian, ['Masa berlaku', variants[0].masa.replace(/^Berlaku /, '')]];
    // jumlah awal = isi keranjang untuk produk ini, atau 1 bila belum ada di keranjang
    const [qty, setQty] = useState<Record<string, number>>(() => { const k = keranjang.baca(); const ada = variants.filter((v) => k[v.id]).map((v) => [v.id, k[v.id]]); return ada.length || variants.length > 1 || variants[0].habis ? Object.fromEntries(ada) : { [variants[0].id]: 1 }; });
    const [masuk, setMasuk] = useState(false);
    // harga yang dibayar per voucher setelah Diskon Circle (0 bila tidak ada kode atau voucher tidak ikut); harga resmi tetap dihitung ulang server saat checkout
    const bayar = (v: V) => v.price - v.circle_diskon;
    const total = variants.reduce((s, v) => s + (qty[v.id] ?? 0) * bayar(v), 0);
    const jumlah = Object.values(qty).reduce((a, b) => a + b, 0);
    const termurah = variants.reduce<V | null>((m, v) => (!m || bayar(v) < bayar(m) ? v : m), null);
    const cd = termurah?.circle_diskon ?? 0;
    const off = !cd && termurah ? hemat(termurah.normal_price, termurah.price) : 0;
    const ubah = (v: V, d: number) => setQty({ ...qty, [v.id]: Math.min(v.kind === 'membership' ? 1 : 20, Math.max(0, (qty[v.id] ?? 0) + d)) });

    // keranjang di browser hanya menyimpan id dan jumlah; harga selalu dihitung ulang server di halaman checkout
    const simpan = () => {
        const k = { ...keranjang.baca() };
        for (const v of variants) delete k[v.id];
        for (const [id, q] of Object.entries(qty)) if (q > 0) k[id] = q;
        keranjang.simpan(k, p.cabang_code);
        return k;
    };
    const tambah = () => { simpan(); setMasuk(true); };
    const beli = () => router.visit(`${base}/checkout?${keranjang.query(simpan())}`);

    return (
        <EtalaseLayout>
            <Head title={p.name} />
            {hp && <img src={fotoVoucher(p)} alt="" className="-mx-5 -mt-8 mb-6 aspect-[4/3] w-[calc(100%+40px)] max-w-none object-cover lg:hidden" />}
            <nav aria-label="Breadcrumb" className="flex items-center gap-1.5 text-[14px] text-mute">
                <Link href={katalog(p.cabang_code)} className="hover:text-pri hover:underline">Voucher</Link>
                <span>/</span>
                <span className="truncate text-ink">{p.name}</span>
            </nav>

            <div className="mt-6 grid gap-8 lg:grid-cols-[minmax(0,5fr)_minmax(0,6fr)] lg:gap-14">
                <Kupon isi={variants[0].isi} judul={p.name} image={p.image} rincian={rincian} className={hp ? 'hidden lg:flex' : ''}>
                    {variants[0].kind === 'membership'
                        ? <Terkunci judul="Member ID terbit setelah dibayar" sub="Diaktifkan staf kami, lalu tampil di halaman pesanan." />
                        : <Terkunci judul="Kode dan QR terbit setelah dibayar" sub="Muncul di halaman pesanan dan bisa diunduh PDF." />}
                </Kupon>

                <div className="flex flex-col gap-4">
                    <section className="flex flex-col gap-6 rounded-3xl bg-white p-6 lg:p-8">
                    <div>
                        <span className="inline-flex h-6 items-center rounded-full bg-pri-tint px-2.5 text-[12px] font-semibold text-pri">{variants[0].isi}</span>
                        <h1 className="mt-3 text-[30px] font-semibold leading-tight text-balance lg:text-[40px]">{p.name}</h1>
                        <p className="mt-2 text-mute">Dijual di {p.cabang_name}</p>
                        {termurah && (
                            <div className="mt-4 flex flex-wrap items-baseline gap-x-3 gap-y-1">
                                {variants.length > 1 && <span className="text-mute">Mulai</span>}
                                <b className="text-[28px] lg:text-[30px]">{rp(bayar(termurah))}</b>
                                {(cd > 0 || off > 0) && <s className="text-mute">{rp(cd > 0 ? termurah.price : termurah.normal_price!)}</s>}
                                {(cd > 0 || off > 0) && <span className="rounded-full bg-ok-tint px-2.5 py-0.5 text-[12px] font-semibold text-ok">{cd > 0 ? `Diskon KOL ${rp(cd)}` : `Hemat ${off}%`}</span>}
                            </div>
                        )}
                    </div>

                    <div className="space-y-4 border-t border-garis pt-6">
                        {variants.map((v) => (
                            <div key={v.id} className="flex flex-wrap items-center justify-between gap-3">
                                <div>
                                    <div className="font-semibold">{v.kind === 'membership' ? `Magic Card${variants.length > 1 ? ` ${rp(bayar(v))}` : ''}` : 'Jumlah'}</div>
                                    <div className="text-[14px] text-mute">Maksimal {v.kind === 'membership' ? 1 : 20} per pembelian</div>
                                </div>
                                {v.habis ? <span className="font-semibold text-bad">Habis</span> : (
                                    <div role="group" aria-label="Jumlah" className="flex items-center gap-1 rounded-full bg-white p-1 ring-1 ring-garis">
                                        <button onClick={() => ubah(v, -1)} disabled={!qty[v.id]} aria-label="Kurangi" className="grid size-11 place-items-center rounded-full bg-lembut disabled:text-mute"><Minus size={18} /></button>
                                        <output className="min-w-8 text-center font-bold tabular-nums">{qty[v.id] ?? 0}</output>
                                        <button onClick={() => ubah(v, 1)} aria-label="Tambah" className="grid size-11 place-items-center rounded-full bg-lembut"><Plus size={18} /></button>
                                    </div>
                                )}
                            </div>
                        ))}
                        <div className="flex items-baseline justify-between"><span className="text-mute">Total</span><b className="text-[26px] tabular-nums lg:text-[28px]">{rp(total)}</b></div>
                    </div>

                    {masuk && (
                        <p role="status" className="flex flex-wrap items-center justify-between gap-2 rounded-xl bg-pri-tint px-4 py-3 text-[14px]">
                            Ditambahkan ke keranjang.
                            <Link href={`${base}/checkout?${keranjang.query(keranjang.baca())}`} className="font-medium underline underline-offset-4">Lihat keranjang</Link>
                        </p>
                    )}

                    <div className="hidden gap-3 lg:flex">
                        <button disabled={jumlah === 0} onClick={tambah} className="h-12 flex-1 rounded-full border-[1.5px] border-garis bg-white text-[15px] font-semibold transition hover:border-pri disabled:text-mute">Tambah ke keranjang</button>
                        <button disabled={jumlah === 0} onClick={beli} className="h-12 flex-1 rounded-full bg-pri text-[15px] font-semibold text-white transition hover:opacity-90 disabled:bg-garis disabled:text-mute">Beli sekarang</button>
                    </div>

                    </section>

                    {hp && (
                        <section className="rounded-3xl bg-white p-6 lg:hidden">
                            <h2 className="text-[17px] font-semibold">Isi voucher</h2>
                            <dl className="mt-2 text-[14px]">{rincian.map(([k, v]) => <div key={k} className="flex justify-between gap-4 border-t border-garis py-3 first:border-0"><dt className="shrink-0 text-mute">{k}</dt><dd className="text-right font-semibold">{v}</dd></div>)}</dl>
                        </section>
                    )}

                    <section className="rounded-3xl bg-white p-6 lg:p-8">
                        <h2 className="text-[17px] font-semibold">Syarat dan ketentuan</h2>
                        {p.terms || variants[0].kind === 'membership'
                            ? <p className="mt-3 whitespace-pre-line text-[14px] leading-relaxed text-ink2">{p.terms || 'Magic Card berlaku untuk satu nama dan diaktifkan setelah pembayaran diterima.'}</p>
                            : <ul className="mt-3 list-disc space-y-2 pl-5 text-[14px] text-ink2">{SYARAT.map((x) => <li key={x}>{x}</li>)}</ul>}
                    </section>
                    {p.description && <section className="rounded-3xl bg-white p-6 lg:p-8"><h2 className="text-[17px] font-semibold">Detail</h2><p className="mt-2 whitespace-pre-line text-[14px] leading-relaxed text-ink2">{p.description}</p></section>}
                </div>
            </div>

            {lain.length > 0 && (
                <section className="mt-14 lg:mt-20">
                    <div className="mb-6 flex items-end justify-between gap-4"><h2 className="text-[24px] font-semibold lg:text-[32px]">Voucher lainnya</h2><Link href={katalog(p.cabang_code)} className="text-[15px] font-semibold text-pri hover:underline">Lihat semua</Link></div>
                    <div className={GRID_VOUCHER}>{lain.map((x) => <KartuProduk key={x.id} p={x} cabang={{ code: p.cabang_code, name: p.cabang_name }} />)}</div>
                </section>
            )}
            <div className="h-20 lg:hidden" />

            {/* bar beli menempel di bawah layar HP */}
            <div className="fixed inset-x-0 bottom-0 z-20 border-t border-garis bg-white/95 px-4 py-3 backdrop-blur lg:hidden">
                <div className="flex items-center gap-3">
                    <div className="min-w-0 flex-1">
                        <div className="text-[12px] text-mute">{jumlah ? `Total ${jumlah} voucher` : 'Mulai'}</div>
                        <div className="font-semibold">{rp(jumlah ? total : termurah ? bayar(termurah) : 0)}</div>
                    </div>
                    <button disabled={jumlah === 0} onClick={tambah} className="rounded-full border border-pri px-4 py-3 text-[14px] font-medium disabled:border-garis disabled:text-mute">+ Keranjang</button>
                    <button disabled={jumlah === 0} onClick={beli} className="rounded-full bg-pri px-5 py-3 text-[14px] font-medium text-white disabled:bg-garis">Beli</button>
                </div>
            </div>
        </EtalaseLayout>
    );
}
