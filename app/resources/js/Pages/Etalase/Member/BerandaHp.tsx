import { Link, router } from '@inertiajs/react';
import { MagnifyingGlass } from '@phosphor-icons/react';
import { useState, type ReactNode } from 'react';
import { inputCls } from '@/Components/ui';
import type { DataKatalog } from '../DaftarVoucher';
import { fotoVoucher, GRID_VOUCHER, KartuProduk } from '../KartuVoucher';
import { FotoMember, useBase } from '../Layout';

const HERO = '/images/Hero_Image_Kimaya.webp';

// Titik penanda slide; menghitung dari posisi geser (scroll-snap bawaan browser, tanpa pustaka slider)
const useSlide = () => {
    const [i, setI] = useState(0);
    return [i, (e: React.UIEvent<HTMLDivElement>) => setI(Math.round(e.currentTarget.scrollLeft / e.currentTarget.clientWidth))] as const;
};
const Titik = ({ n, i, terang }: { n: number; i: number; terang?: boolean }) => (
    <div aria-hidden className="flex justify-center gap-1.5">
        {Array.from({ length: n }, (_, k) => <span key={k} className={`h-1.5 rounded-full ${k === i ? `w-5 ${terang ? 'bg-white' : 'bg-pri'}` : `w-1.5 ${terang ? 'bg-white/45' : 'bg-pri/25'}`}`} />)}
    </div>
);
const geser = 'flex snap-x snap-mandatory overflow-x-auto [scrollbar-width:none] [&::-webkit-scrollbar]:hidden';

const PEMBUKA = [
    ['Rawat diri di Kimaya', 'Pijat, wajah, kuku, dan rambut di cabang terdekatmu.', '/images/treatment/pijat.webp'],
    ['Beli voucher dari HP', 'Bayar lewat transfer, kode dan QR muncul di aplikasi ini.', '/images/treatment/wrap.webp'],
    ['Poin dan Kimaya KOL', 'Kumpulkan poin dari treatment, atau jual voucher dan dapat komisi.', HERO],
];

// Layar pembuka, sekali per akun, hanya di HP
export function Pembuka() {
    const base = useBase();
    const [i, onScroll] = useSlide();
    const [el, setEl] = useState<HTMLDivElement | null>(null);
    const selesai = () => router.post(`${base}/member/pembuka`, {}, { preserveScroll: true });
    const lanjut = () => (i >= PEMBUKA.length - 1 ? selesai() : el?.scrollTo({ left: (i + 1) * el.clientWidth, behavior: 'smooth' }));

    return (
        <div role="dialog" aria-modal="true" aria-label="Pengenalan aplikasi" className="fixed inset-0 z-50 bg-pri-dk text-white lg:hidden">
            <div ref={setEl} onScroll={onScroll} className={`${geser} h-full`}>
                {PEMBUKA.map(([judul, isi, foto]) => (
                    <section key={judul} className="relative h-full w-full shrink-0 snap-center">
                        <img src={foto} alt="" className="size-full object-cover" />
                        <div className="absolute inset-0 bg-gradient-to-t from-pri-dk via-pri-dk/55 to-transparent" />
                        <div className="absolute inset-x-0 bottom-40 px-7">
                            <h2 className="text-[32px] font-bold leading-tight text-balance">{judul}</h2>
                            <p className="mt-3 text-[15px] leading-relaxed text-white/85">{isi}</p>
                        </div>
                    </section>
                ))}
            </div>
            <button onClick={selesai} className="absolute right-4 top-4 min-h-11 rounded-full px-4 text-[14px] font-semibold">Lewati</button>
            <div className="absolute inset-x-0 bottom-0 space-y-5 px-7 pb-8">
                <Titik n={PEMBUKA.length} i={i} terang />
                <button onClick={lanjut} className="h-14 w-full rounded-full bg-krem text-[16px] font-semibold text-pri-dk">{i >= PEMBUKA.length - 1 ? 'Mulai' : 'Lanjut'}</button>
            </div>
        </div>
    );
}

// Bagian atas beranda di HP: sapaan, cari, kategori, banner, katalog voucher
export default function BerandaHp({ nama, kartu, products, cabangs, cabang }: DataKatalog & { nama: string; kartu: ReactNode }) {
    const base = useBase();
    const [cari, setCari] = useState('');
    const [kat, setKat] = useState('');
    const [slide, onScroll] = useSlide();
    const kategori = [...new Set(products.map((p) => p.category).filter((k): k is string => !!k))];
    const q = cari.trim().toLowerCase();
    const cocok = products.filter((p) => (!kat || p.category === kat) && p.name.toLowerCase().includes(q));
    const tampil = q || kat ? cocok : cocok.slice(0, 6);
    // banner: voucher yang fotonya berbeda-beda, paling banyak 5
    const banner = products.filter((p, i) => !p.habis && fotoVoucher(p) !== HERO && products.findIndex((x) => fotoVoucher(x) === fotoVoucher(p)) === i).slice(0, 5);
    const semua = `${base}/member/katalog${cabang ? `?c=${cabang.code}` : ''}`;
    const slides = banner.length
        ? banner.map((p) => ({ key: p.id, href: `${base}/produk/${p.id}?c=${cabang?.code}`, gambar: fotoVoucher(p), judul: p.name, ajakan: 'Beli sekarang' }))
        : [{ key: 'hero', href: semua, gambar: HERO, judul: 'Voucher treatment Kimaya', ajakan: 'Lihat voucher' }];

    return (
        <div className="space-y-5 lg:hidden">
            <div className="flex items-center gap-3">
                <FotoMember ukuran={48} />
                <div className="min-w-0"><div className="text-[13px] text-mute">Selamat datang,</div><h1 className="truncate text-[20px] font-semibold leading-tight">{nama}</h1></div>
            </div>

            {kartu}

            <label className="relative block">
                <span className="sr-only">Cari voucher</span>
                <MagnifyingGlass size={20} className="absolute left-4 top-3 text-mute" aria-hidden />
                <input type="search" value={cari} onChange={(e) => setCari(e.target.value)} placeholder="Cari voucher" className={`${inputCls} rounded-full pl-12`} />
            </label>

            {cabangs.length > 1 && (
                <select aria-label="Cabang" className={`${inputCls} rounded-full`} value={cabang?.code ?? ''} onChange={(e) => router.get(`${base}/member`, { c: e.target.value }, { preserveScroll: true })}>
                    {!cabang && <option value="">Pilih cabang</option>}
                    {cabangs.map((c) => <option key={c.id} value={c.code}>{c.name}</option>)}
                </select>
            )}

            {kategori.length > 0 && (
                <div role="group" aria-label="Kategori" className={`${geser} -mx-5 gap-2 px-5`}>
                    {['', ...kategori].map((k) => (
                        <button key={k} aria-pressed={kat === k} onClick={() => setKat(k)} className={`min-h-11 shrink-0 rounded-full px-5 text-[14px] font-medium ${kat === k ? 'bg-pri text-white' : 'bg-white text-ink2'}`}>{k || 'Semua'}</button>
                    ))}
                </div>
            )}

            {!q && !kat && (
                <div className="space-y-3">
                    <div onScroll={onScroll} className={`${geser} rounded-3xl`}>
                        {slides.map((s) => (
                            <Link key={s.key} href={s.href} className="relative block aspect-[16/10] w-full shrink-0 snap-center">
                                <img src={s.gambar} alt="" className="size-full object-cover" />
                                <span className="absolute inset-0 bg-gradient-to-r from-pri-dk/90 via-pri-dk/45 to-transparent" />
                                <span className="absolute inset-y-0 left-0 flex w-3/5 flex-col justify-center gap-4 p-5 text-white">
                                    <span className="text-[22px] font-bold leading-tight">{s.judul}</span>
                                    <span className="w-fit rounded-full bg-krem px-4 py-2 text-[13px] font-semibold text-pri-dk">{s.ajakan}</span>
                                </span>
                            </Link>
                        ))}
                    </div>
                    {slides.length > 1 && <Titik n={slides.length} i={slide} />}
                </div>
            )}

            <section>
                <div className="mb-3 flex items-center justify-between">
                    <h2 className="text-[18px] font-semibold">{q || kat ? 'Hasil' : 'Katalog voucher'}</h2>
                    <Link href={semua} className="inline-flex min-h-11 items-center text-[13px] font-semibold text-pri">Lihat semua</Link>
                </div>
                {tampil.length === 0
                    ? <p className="rounded-3xl bg-white px-5 py-8 text-center text-[14px] text-mute">{products.length ? 'Tidak ada voucher yang cocok.' : 'Belum ada voucher yang dijual di cabang ini.'}</p>
                    : <div className={GRID_VOUCHER}>{tampil.map((p) => <KartuProduk key={p.id} p={p} cabang={cabang!} />)}</div>}
            </section>
        </div>
    );
}
