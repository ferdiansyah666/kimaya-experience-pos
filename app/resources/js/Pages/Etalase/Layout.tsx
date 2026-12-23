import { Link, router, usePage } from '@inertiajs/react';
import { Handbag, House, Headset, MagnifyingGlass, Receipt, ShoppingCart, SignOut, Star, Ticket, User } from '@phosphor-icons/react';
import HubungiCs from './HubungiCs';
import { useEffect, useRef, useState, type FormEvent, type ReactNode } from 'react';

// Isi keranjang di browser: { t12: jumlah, v5: jumlah }. t = voucher (id template), v atau angka saja = Magic Card (id varian).
// Cabang terakhir yang dipilih ikut disimpan: satu pesanan satu cabang.
export const keranjang = {
    baca: (): Record<string, number> => { try { return JSON.parse(localStorage.getItem('keranjang') ?? '{}'); } catch { return {}; } },
    // simpan juga memberi tahu header supaya angka keranjang langsung berubah
    simpan: (k: Record<string, number>, cabang?: string) => { localStorage.setItem('keranjang', JSON.stringify(k)); if (cabang) localStorage.setItem('keranjang_cabang', cabang); window.dispatchEvent(new Event('keranjang')); },
    query: (k: Record<string, number>) => `c=${localStorage.getItem('keranjang_cabang') ?? ''}&i=${Object.entries(k).filter(([, q]) => q > 0).map(([id, q]) => `${id}:${q}`).join(',')}`,
};

// Awalan alamat etalase dari server: '' di domain order, '/etalase' di lokal
export const useBase = () => usePage<{ etalaseBase: string }>().props.etalaseBase;

export type TabKey = 'beranda' | 'toko' | 'voucher' | 'poin' | 'profil';

// Tab bawah di mobile (hanya untuk member yang sudah masuk): satu ketukan dari toko ke area member dan sebaliknya.
const TAB: { key: TabKey; label: string; path: string; Ikon: typeof House }[] = [
    { key: 'beranda', label: 'Beranda', path: '/member', Ikon: House },
    { key: 'toko', label: 'Katalog', path: '', Ikon: Handbag },
    { key: 'voucher', label: 'Voucher', path: '/member/voucher', Ikon: Ticket },
    { key: 'poin', label: 'Poin', path: '/member/poin', Ikon: Star },
    { key: 'profil', label: 'Profil', path: '/member/profil', Ikon: User },
];

// Menu akun di header desktop: pintasan ke halaman member dan Keluar
const MENU = [
    { label: 'Beranda', path: '/member', Ikon: House },
    { label: 'Voucher saya', path: '/member/voucher', Ikon: Ticket },
    { label: 'Riwayat poin', path: '/member/poin', Ikon: Star },
    { label: 'Pesanan', path: '/member/pesanan', Ikon: Receipt },
    { label: 'Profil', path: '/member/profil', Ikon: User },
];

export const inisial = (nama: string) => nama.trim().split(/\s+/).slice(0, 2).map((k) => k[0]?.toUpperCase() ?? '').join('');

function MenuAkun({ nama }: { nama: string }) {
    const base = useBase();
    const [buka, setBuka] = useState(false);
    const ref = useRef<HTMLDivElement>(null);
    useEffect(() => {
        const tutup = (e: MouseEvent) => { if (ref.current && !ref.current.contains(e.target as Node)) setBuka(false); };
        document.addEventListener('mousedown', tutup);
        return () => document.removeEventListener('mousedown', tutup);
    }, []);

    return (
        <div ref={ref} className="relative">
            <button onClick={() => setBuka(!buka)} aria-expanded={buka} className="flex h-12 items-center gap-2 rounded-full bg-pri-tint py-1 pl-1 pr-4 text-[15px] font-semibold text-pri">
                <span className="grid size-10 place-items-center rounded-full border-2 border-white bg-pri-tint text-[13px] font-bold">{inisial(nama)}</span>
                {nama.split(' ')[0]}
            </button>
            {buka && (
                <div className="absolute right-0 top-14 z-30 w-[230px] rounded-[20px] bg-white p-2 shadow-[0_12px_32px_rgba(20,20,20,0.12)]">
                    {MENU.map(({ label, path, Ikon }) => (
                        <Link key={path} href={base + path} className="flex h-[42px] items-center gap-3 rounded-full px-3.5 text-[14px] font-medium text-ink2 hover:bg-pri-tint hover:text-pri"><Ikon size={22} />{label}</Link>
                    ))}
                    <div className="mx-3 my-1.5 h-px bg-garis" />
                    <button onClick={() => router.post(`${base}/member/keluar`)} className="flex h-[42px] w-full items-center gap-3 rounded-full px-3.5 text-[14px] font-medium text-bad hover:bg-bad-tint"><SignOut size={22} />Keluar</button>
                </div>
            )}
        </div>
    );
}

// Banner kode Circle dari link ?ref= (datang dari server lewat props.circle). Aktif: kode terpasang; nonaktif/sendiri: harga tetap normal.
// "Lepas kode" dan "Tutup" sama-sama menghapus cookie kode lewat server, lalu kembali ke halaman ini tanpa ?ref=.
function BannerCircle() {
    const base = useBase();
    const c = usePage<{ circle: { code: string; status: 'aktif' | 'nonaktif' | 'sendiri' } | null }>().props.circle;
    if (!c) return null;
    const aktif = c.status === 'aktif';
    return (
        <div role="status" className={`border-b border-garis ${aktif ? 'bg-pri-tint' : 'bg-warn-tint'}`}>
            <div className="mx-auto flex max-w-[1200px] items-center justify-between gap-4 px-5 py-3 text-[14px] text-ink">
                <p>
                    {aktif && <><b>Kode Circle {c.code} terpasang.</b> Harga Diskon Circle tampil di voucher yang ikut, potongannya dihitung di checkout.</>}
                    {c.status === 'nonaktif' && <><b>Kode Circle {c.code} tidak aktif.</b> Kamu tetap bisa membeli dengan harga normal.</>}
                    {c.status === 'sendiri' && <><b>Ini kode Circle milikmu.</b> Kode sendiri tidak bisa dipakai di pesananmu, jadi harga tetap normal.</>}
                </p>
                <button type="button" onClick={() => router.post(`${base}/circle/lepas`)} className="shrink-0 font-medium underline underline-offset-4">{aktif ? 'Lepas kode' : 'Tutup'}</button>
            </div>
        </div>
    );
}

// Rangka halaman publik pembeli dan area member. Header: logo, menu, cari, bantuan CS, keranjang, akun.
// tab = tab bawah mobile yang menyala (hanya tampil untuk member yang sudah masuk); tanpaFooter untuk halaman member.
// penuh = halaman mengatur lebar sendiri (katalog dengan hero); selain itu isi dibungkus wadah standar.
export default function EtalaseLayout({ children, back, penuh, tab, tanpaFooter }: { children: ReactNode; back?: { href: string; label: string }; penuh?: boolean; tab?: TabKey; tanpaFooter?: boolean }) {
    const base = useBase();
    const { memberNama, q: qAwal } = usePage<{ memberNama: string | null; q?: string }>().props;
    const [isi, setIsi] = useState(0);
    const [q, setQ] = useState(qAwal ?? '');
    useEffect(() => {
        const hitung = () => setIsi(Object.values(keranjang.baca()).reduce((a, b) => a + b, 0));
        hitung();
        window.addEventListener('keranjang', hitung);
        window.addEventListener('storage', hitung);   // tab lain mengubah keranjang
        return () => { window.removeEventListener('keranjang', hitung); window.removeEventListener('storage', hitung); };
    }, []);

    const cari = (e: FormEvent) => {
        e.preventDefault();
        const c = new URLSearchParams(window.location.search).get('c');
        router.get(base || '/', { ...(c ? { c } : {}), ...(q.trim() ? { q: q.trim() } : {}) });
    };
    const tombol = 'relative grid size-11 place-items-center rounded-full text-ink hover:bg-kanvas';
    const tabBawah = !!memberNama && !!tab;

    return (
        <div className="tema-kimaya flex min-h-screen flex-col bg-kanvas text-ink">
            <header className="sticky top-0 z-20 border-b border-garis bg-white">
                <div className="mx-auto flex h-[68px] max-w-[1200px] items-center gap-3 px-5 lg:h-[84px] lg:gap-8">
                    <Link href={base || '/'} className="shrink-0"><img src="/images/kimaya-logo.png" alt="Kimaya Experience" className="h-11 w-auto lg:h-14" /></Link>
                    <nav className="hidden items-center gap-8 text-[15px] font-medium text-ink2 lg:flex">
                        <Link href={base || '/'} className="hover:text-pri">Produk</Link>
                        <Link href={`${base}/booking`} className="hover:text-pri">Booking</Link>
                        <Link href={`${base}/tentang-kami`} className="hover:text-pri">Tentang Kami</Link>
                        <Link href={`${base}/kontak`} className="hover:text-pri">Kontak</Link>
                    </nav>
                    <form onSubmit={cari} className="ml-auto hidden h-12 w-[380px] items-center gap-3 rounded-full bg-kanvas px-[18px] lg:flex">
                        <MagnifyingGlass size={22} className="text-mute" />
                        <input value={q} onChange={(e) => setQ(e.target.value)} placeholder="Cari voucher atau treatment..." className="min-w-0 flex-1 bg-transparent text-[14px] outline-none placeholder:text-mute" />
                    </form>
                    <div className="ml-auto flex items-center gap-1 lg:ml-0 lg:gap-2">
                        {back && <Link href={back.href} className="mr-2 hidden text-[14px] text-mute hover:text-pri xl:block">&larr; {back.label}</Link>}
                        <HubungiCs label="Bantuan CS" className={tombol}><Headset size={24} /></HubungiCs>
                        <Link href={`${base}/checkout?${keranjang.query(keranjang.baca())}`} aria-label={`Keranjang, ${isi} voucher`} className={tombol}>
                            <ShoppingCart size={24} />
                            {isi > 0 && <span className="absolute right-0 top-0 grid h-5 min-w-5 place-items-center rounded-full bg-pri px-1 text-[11px] font-semibold text-white">{isi}</span>}
                        </Link>
                        {memberNama
                            ? <div className="hidden lg:block"><MenuAkun nama={memberNama} /></div>
                            : <Link href={`${base}/member/masuk`} className="ml-1 grid h-10 place-items-center rounded-full bg-pri px-5 text-[14px] font-semibold text-white lg:h-12 lg:px-6 lg:text-[15px]">Masuk</Link>}
                    </div>
                </div>
            </header>

            {!tanpaFooter && <BannerCircle />}

            <main className={`flex-1 ${tabBawah ? 'pb-24 lg:pb-0' : ''}`}>{penuh ? children : <div className="mx-auto max-w-[1200px] px-5 py-8">{children}</div>}</main>

            {!tanpaFooter && (
                <footer className="border-t border-garis bg-white">
                    <div className="mx-auto flex max-w-[1200px] flex-col gap-4 px-5 py-10 text-[14px] text-mute sm:flex-row sm:items-end sm:justify-between">
                        <div>
                            <img src="/images/kimaya-logo.png" alt="Kimaya" className="h-14 w-auto" />
                            <p className="mt-2">Voucher spa dan treatment Kimaya Experience</p>
                        </div>
                        <nav className="flex flex-wrap gap-x-5 gap-y-2">
                            {[['Produk', base || '/'], ['Booking', `${base}/booking`], ['Tentang Kami', `${base}/tentang-kami`], ['Syarat & Ketentuan', `${base}/syarat-ketentuan`], ['Kebijakan Privasi', `${base}/kebijakan-privasi`], ['Kontak', `${base}/kontak`]].map(([label, href]) => (
                                <Link key={href} href={href} className="hover:text-pri">{label}</Link>
                            ))}
                        </nav>
                    </div>
                </footer>
            )}

            {tabBawah && (
                <nav aria-label="Menu member" className="fixed inset-x-0 bottom-0 z-20 grid grid-cols-5 bg-white pb-[env(safe-area-inset-bottom)] shadow-[0_-2px_12px_rgba(20,20,20,0.06)] lg:hidden">
                    {TAB.map(({ key, label, path, Ikon }) => {
                        const on = key === tab;
                        return (
                            <Link key={key} href={base + path || '/'} aria-current={on ? 'page' : undefined} className={`flex flex-col items-center gap-1 pb-2.5 pt-3 text-[12px] ${on ? 'font-semibold text-pri' : 'font-medium text-mute'}`}>
                                <Ikon size={24} weight={on ? 'fill' : 'regular'} />{label}
                            </Link>
                        );
                    })}
                </nav>
            )}
        </div>
    );
}
