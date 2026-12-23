import { Head, Link, router } from '@inertiajs/react';
import { useState } from 'react';
import { rp } from '@/lib/format';
import KartuVoucher from './KartuVoucher';
import EtalaseLayout, { keranjang, useBase } from './Layout';

type V = { id: string; kind: 'voucher' | 'membership'; isi: string; price: number; normal_price: number | null; masa: string; habis: boolean; circle_diskon: number };
type Props = { p: { name: string; category: string | null; description: string | null; terms: string | null; image: string | null; rincian: [string, string][]; cabang_code: string; cabang_name: string }; variants: V[] };

const CENTANG = 'm4.5 10.5 3.5 3.5 7.5-8';
const Centang = () => <svg aria-hidden viewBox="0 0 20 20" className="mt-0.5 size-4 shrink-0 text-pri"><path d={CENTANG} fill="none" stroke="currentColor" strokeWidth="1.8" strokeLinecap="round" strokeLinejoin="round" /></svg>;

// Tampilan meniru halaman produk order.kimayaexperience.com: foto kiri, info dan pilihan kanan (menempel saat di-scroll), bar beli di bawah layar HP.
export default function Produk({ p, variants }: Props) {
    const base = useBase();
    // jumlah awal = isi keranjang untuk produk ini, jadi pembeli melihat yang sudah dipilih sebelumnya
    const [qty, setQty] = useState<Record<string, number>>(() => { const k = keranjang.baca(); return Object.fromEntries(variants.filter((v) => k[v.id]).map((v) => [v.id, k[v.id]])); });
    const [masuk, setMasuk] = useState(false);
    // harga yang dibayar per voucher setelah Diskon Circle (0 bila tidak ada kode atau voucher tidak ikut); harga resmi tetap dihitung ulang server saat checkout
    const bayar = (v: V) => v.price - v.circle_diskon;
    const total = variants.reduce((s, v) => s + (qty[v.id] ?? 0) * bayar(v), 0);
    const jumlah = Object.values(qty).reduce((a, b) => a + b, 0);
    const termurah = variants.reduce<V | null>((m, v) => (!m || bayar(v) < bayar(m) ? v : m), null);
    const cd = termurah?.circle_diskon ?? 0;
    const off = !cd && termurah?.normal_price && termurah.normal_price > termurah.price ? Math.floor(((termurah.normal_price - termurah.price) / termurah.normal_price) * 100) : 0;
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
            <nav aria-label="Breadcrumb" className="flex items-center gap-1.5 text-[14px] text-mute">
                <Link href={`${base || '/'}?c=${p.cabang_code}#voucher`} className="hover:text-pri hover:underline">Voucher</Link>
                <span>/</span>
                <span className="truncate text-ink">{p.name}</span>
            </nav>

            <div className="mt-6 grid gap-8 pb-24 md:grid-cols-2 md:gap-14 md:pb-0">
                <div className="aspect-[4/5] overflow-hidden rounded-2xl bg-pri-tint">
                    <KartuVoucher name={p.name} isi={variants[0].isi} masa={variants[0].masa} image={p.image} />
                </div>

                <div className="md:sticky md:top-24 md:self-start">
                    {p.category && <p className="text-[14px] text-mute">{p.category}</p>}
                    <h1 className="mt-1 font-display text-[36px] font-medium leading-tight text-balance">{p.name}</h1>
                    <p className="mt-1 text-[14px] text-mute">Cabang {p.cabang_name}</p>
                    {termurah && (
                        <div className="mt-4 flex flex-wrap items-baseline gap-x-3 gap-y-1">
                            {variants.length > 1 && <span className="text-mute">Mulai</span>}
                            <span className="text-[24px] font-semibold">{rp(bayar(termurah))}</span>
                            {cd > 0 && <><span className="text-mute line-through">{rp(termurah.price)}</span><span className="rounded-full bg-pri px-2.5 py-0.5 text-[12px] font-semibold text-white">Diskon Circle {rp(cd)}</span></>}
                            {off > 0 && <><span className="text-mute line-through">{rp(termurah.normal_price!)}</span><span className="rounded-full bg-pri px-2.5 py-0.5 text-[12px] font-semibold text-white">Hemat {off}%</span></>}
                        </div>
                    )}

                    <div className="mt-8 space-y-3 border-t border-garis pt-6">
                        {variants.map((v) => (
                            <div key={v.id} className={`flex items-center justify-between gap-3 rounded-2xl p-4 ${v.habis ? 'opacity-50' : ''}`}>
                                <div className="min-w-0">
                                    <div className="text-[15px] font-semibold">{v.kind === 'membership' ? 'Magic Card' : 'Jumlah voucher'}</div>
                                    <div className="text-[14px]"><b>{rp(bayar(v))}</b>{v.circle_diskon > 0 ? <span className="ms-2 text-mute line-through">{rp(v.price)}</span> : v.normal_price && v.normal_price > v.price && <span className="ms-2 text-mute line-through">{rp(v.normal_price)}</span>}</div>
                                    <div className="text-[12px] text-mute">{v.masa}</div>
                                </div>
                                {v.habis ? <span className="text-[13px] font-semibold text-bad">Habis</span> : (
                                    <div className="flex shrink-0 items-center gap-3">
                                        <button onClick={() => ubah(v, -1)} aria-label="Kurangi" className="size-9 rounded-full border border-garis text-[18px]">-</button>
                                        <span className="w-5 text-center text-[15px] font-semibold">{qty[v.id] ?? 0}</span>
                                        <button onClick={() => ubah(v, 1)} aria-label="Tambah" className="size-9 rounded-full bg-pri text-[18px] text-white">+</button>
                                    </div>
                                )}
                            </div>
                        ))}
                    </div>

                    {masuk && (
                        <p role="status" className="mt-5 flex flex-wrap items-center justify-between gap-2 rounded-xl bg-pri-tint px-4 py-3 text-[14px]">
                            Ditambahkan ke keranjang.
                            <Link href={`${base}/checkout?${keranjang.query(keranjang.baca())}`} className="font-medium underline underline-offset-4">Lihat keranjang</Link>
                        </p>
                    )}

                    <div className="mt-6 hidden gap-3 md:flex">
                        <button disabled={jumlah === 0} onClick={tambah} className="flex-1 rounded-full border border-pri py-3.5 text-[14px] font-medium transition hover:bg-pri-tint disabled:border-garis disabled:text-mute">Tambah ke keranjang</button>
                        <button disabled={jumlah === 0} onClick={beli} className="flex-1 rounded-full bg-pri py-3.5 text-[14px] font-medium text-white transition hover:opacity-90 disabled:bg-garis">{total ? `Beli sekarang ${rp(total)}` : 'Pilih jumlah dulu'}</button>
                    </div>

                    <ul className="mt-6 space-y-2.5 rounded-2xl bg-lembut/60 p-4 text-[14px] text-ink2">
                        <li className="flex gap-2.5"><Centang />Kode voucher langsung tampil di halaman pesanan setelah pembayaran masuk, dan bisa diunduh PDF.</li>
                        <li className="flex gap-2.5"><Centang />Bayar lewat transfer bank, pembayaran dikenali otomatis.</li>
                    </ul>

                    {p.rincian.length > 0 && (
                        <dl className="mt-8 space-y-3 border-t border-garis pt-6 text-[14px]">
                            {p.rincian.map(([k, v]) => <div key={k} className="grid grid-cols-[130px_1fr] gap-3"><dt className="text-mute">{k}</dt><dd>{v}</dd></div>)}
                        </dl>
                    )}
                    {p.description && (
                        <section className="mt-8 border-t border-garis pt-6">
                            <h2 className="font-semibold">Detail</h2>
                            <div className="mt-3 whitespace-pre-line text-[14px] leading-relaxed text-ink2">{p.description}</div>
                        </section>
                    )}
                    {p.terms && (
                        <section className="mt-8 border-t border-garis pt-6">
                            <h2 className="font-semibold">Syarat dan ketentuan</h2>
                            <div className="mt-3 whitespace-pre-line text-[14px] leading-relaxed text-ink2">{p.terms}</div>
                        </section>
                    )}
                </div>
            </div>

            {/* bar beli menempel di bawah layar HP */}
            <div className="fixed inset-x-0 bottom-0 z-20 border-t border-garis bg-white/95 px-4 py-3 backdrop-blur md:hidden">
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
