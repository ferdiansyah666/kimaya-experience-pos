import { Link, router, usePage } from '@inertiajs/react';
import { Handbag, House, Headset, Receipt, ShoppingCart, SignOut, Star, Ticket, User } from '@phosphor-icons/react';
import HubungiCs from './HubungiCs';
import { useEffect, useRef, useState, type ReactNode } from 'react';

// Isi keranjang di browser: { t12: jumlah, v5: jumlah }. t = voucher (id template), v atau angka saja = Magic Card (id varian).
// Cabang tidak disimpan di sini: dipilih sekali di checkout.
export const keranjang = {
    baca: (): Record<string, number> => { try { return JSON.parse(localStorage.getItem('keranjang') ?? '{}'); } catch { return {}; } },
    // simpan juga memberi tahu header supaya angka keranjang langsung berubah
    simpan: (k: Record<string, number>) => { localStorage.setItem('keranjang', JSON.stringify(k)); window.dispatchEvent(new Event('keranjang')); },
    query: (k: Record<string, number>) => `i=${Object.entries(k).filter(([, q]) => q > 0).map(([id, q]) => `${id}:${q}`).join(',')}`,
    // beli langsung: checkout hanya berisi barang ini (beli=1). Barangnya juga masuk keranjang, jadi masih ada kalau pembeli pindah halaman; isi lain tetap.
    langsung: (k: Record<string, number>) => {
        const isi = { ...keranjang.baca() };
        for (const [id, q] of Object.entries(k)) if (q > 0) isi[id] = Math.max(q, isi[id] ?? 0);
        keranjang.simpan(isi);
        return `${keranjang.query(k)}&beli=1`;
    },
};

// Isian checkout yang belum jadi pesanan, disimpan di browser pembeli supaya tidak hilang saat pindah halaman. Lewat 7 hari dihapus.
// Barangnya sendiri ada di keranjang. Tanggal lahir sengaja tidak disimpan.
type Isian = { name?: string; phone?: string; coupon: string; branch_id: number | null };
export const isian = {
    baca: (): Isian | null => {
        try {
            const x = JSON.parse(localStorage.getItem('checkout') ?? 'null');
            if (x && Date.now() - x.t < 7 * 86400000) return x;
        } catch { /* rusak: dihapus di bawah */ }
        isian.hapus();
        return null;
    },
    simpan: (x: Isian) => localStorage.setItem('checkout', JSON.stringify({ ...x, t: Date.now() })),
    hapus: () => localStorage.removeItem('checkout'),
};

// Awalan alamat etalase dari server: '' di domain order, '/home' di lokal
export const useBase = () => usePage<{ etalaseBase: string }>().props.etalaseBase;

// Alamat katalog sesuai lapisan: member ke Katalog di areanya, tamu ke katalog lengkap
export function useKatalog() {
    const base = useBase();
    const member = !!usePage<{ memberNama: string | null }>().props.memberNama;
    return `${base}${member ? '/member' : ''}/katalog`;
}

export type TabKey = 'beranda' | 'toko' | 'voucher' | 'pesanan' | 'profil';

// Tab bawah di mobile (hanya untuk member yang sudah masuk): satu ketukan dari toko ke area member dan sebaliknya.
const TAB: { key: TabKey; label: string; path: string; Ikon: typeof House }[] = [
    { key: 'beranda', label: 'Beranda', path: '/member', Ikon: House },
    { key: 'toko', label: 'Katalog', path: '/member/katalog', Ikon: Handbag },
    { key: 'voucher', label: 'Voucher', path: '/member/voucher', Ikon: Ticket },
    { key: 'pesanan', label: 'Pesanan', path: '/member/pesanan', Ikon: Receipt },
    { key: 'profil', label: 'Profil', path: '/member/profil', Ikon: User },
];

// Menu akun di header desktop: pintasan ke halaman member dan Keluar
const MENU = [
    { label: 'Beranda', path: '/member', Ikon: House },
    { label: 'Beli voucher', path: '/member/katalog', Ikon: Handbag },
    { label: 'Voucher saya', path: '/member/voucher', Ikon: Ticket },
    { label: 'Riwayat poin', path: '/member/poin', Ikon: Star },
    { label: 'Pesanan', path: '/member/pesanan', Ikon: Receipt },
    { label: 'Profil', path: '/member/profil', Ikon: User },
];

// Masuk dan Daftar dibuka di tab baru supaya halaman belanja tidak hilang. Saat kembali ke tab ini, header dimuat ulang (sudah masuk atau belum).
function TautanAkun({ path, className, children }: { path: string; className: string; children: ReactNode }) {
    return <a href={useBase() + path} target="_blank" rel="noopener" onClick={() => window.addEventListener('focus', () => router.reload(), { once: true })} className={className}>{children}</a>;
}

// ilustrasi buatan sendiri di public/; dipakai semua akun member
export const FotoMember = ({ ukuran }: { ukuran: number }) => <img src="/avatar-member.svg" alt="" width={ukuran} height={ukuran} className="shrink-0 rounded-full border-2 border-white" />;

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
                <FotoMember ukuran={40} />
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
                    {aktif && <><b>Kode KOL {c.code} terpasang.</b> Harga Diskon KOL tampil di voucher yang ikut, potongannya dihitung di checkout.</>}
                    {c.status === 'nonaktif' && <><b>Kode KOL {c.code} tidak aktif.</b> Kamu tetap bisa membeli dengan harga normal.</>}
                    {c.status === 'sendiri' && <><b>Ini kode KOL milikmu.</b> Kode sendiri tidak bisa dipakai di pesananmu, jadi harga tetap normal.</>}
                </p>
                <button type="button" onClick={() => router.post(`${base}/circle/lepas`)} className="shrink-0 font-medium underline underline-offset-4">{aktif ? 'Lepas kode' : 'Tutup'}</button>
            </div>
        </div>
    );
}

// Pengingat di bawah header: pesanan yang menunggu dibayar (dari server, hilang sendiri setelah dibayar, batal, atau lewat batas).
// Tampil juga di keranjang; hanya halaman pesanan itu sendiri yang tidak.
function BannerLanjut() {
    const base = useBase();
    const { url, props } = usePage<{ belumBayar: string | null }>();
    if (!props.belumBayar || url.includes('/pesanan/')) return null;
    return (
        <div role="status" className="border-b border-garis bg-pri-tint">
            <div className="mx-auto flex max-w-[1200px] flex-wrap items-center justify-between gap-x-4 gap-y-2 px-5 py-2.5 text-[14px] text-ink">
                <p>Pesananmu menunggu pembayaran.</p>
                <Link href={`${base}/pesanan/${props.belumBayar}`} className="inline-flex min-h-10 items-center rounded-full bg-pri px-4 font-semibold text-white">Lanjutkan pembayaran</Link>
            </div>
        </div>
    );
}

// Rangka semua halaman etalase, publik dan member. Navbar: logo, bantuan CS, keranjang, akun. Tanpa menu dan footer.
// tab = tab bawah mobile yang menyala (hanya tampil untuk member yang sudah masuk); masuk = halaman login/daftar (navbar hanya logo dan tautan kembali);
// tanpaBanner = banner kode KOL tidak tampil; cabang = cabang yang sudah dipilih di checkout: Bantuan CS langsung ke cabang itu.
// penuh = halaman mengatur lebar sendiri (katalog dengan hero); selain itu isi dibungkus wadah standar.
export default function EtalaseLayout({ children, back, penuh, tab, tanpaBanner, masuk, cabang }: { cabang?: string; masuk?: boolean; children: ReactNode; back?: { href: string; label: string }; penuh?: boolean; tab?: TabKey; tanpaBanner?: boolean }) {
    const base = useBase();
    const { memberNama } = usePage<{ memberNama: string | null }>().props;
    const [isi, setIsi] = useState(0);
    useEffect(() => {
        const hitung = () => setIsi(Object.values(keranjang.baca()).reduce((a, b) => a + b, 0));
        hitung();
        window.addEventListener('keranjang', hitung);
        window.addEventListener('storage', hitung);   // tab lain mengubah keranjang
        return () => { window.removeEventListener('keranjang', hitung); window.removeEventListener('storage', hitung); };
    }, []);

    const tombol = 'relative grid size-11 place-items-center rounded-full text-ink hover:bg-kanvas';
    const tabBawah = !!memberNama && !!tab;

    return (
        <div className="tema-kimaya flex min-h-screen flex-col bg-kanvas text-ink">
            <header className="sticky top-0 z-20 border-b border-garis bg-white">
                <div className="mx-auto flex h-[68px] max-w-[1200px] items-center gap-3 px-5 lg:h-[84px] lg:gap-8">
                    <Link href={base || '/'} className="shrink-0"><img src="/images/kimaya-logo.png" alt="Kimaya Experience" className="h-11 w-auto lg:h-14" /></Link>
                    {masuk ? <Link href={base || '/'} className="ml-auto inline-flex min-h-11 items-center text-[14px] font-medium text-ink2 hover:text-pri">&larr; Kembali ke halaman depan</Link> : <div className="ml-auto flex items-center gap-1 lg:gap-2">
                        {back && <Link href={back.href} className="mr-2 hidden text-[14px] text-mute hover:text-pri xl:block">&larr; {back.label}</Link>}
                        <HubungiCs label="Bantuan CS" cabang={cabang} className={tombol}><Headset size={24} /></HubungiCs>
                        <Link href={`${base}/checkout?${keranjang.query(keranjang.baca())}`} aria-label={`Keranjang, ${isi} voucher`} className={tombol}>
                            <ShoppingCart size={24} />
                            {isi > 0 && <span className="absolute right-0 top-0 grid h-5 min-w-5 place-items-center rounded-full bg-pri px-1 text-[11px] font-semibold text-white">{isi}</span>}
                        </Link>
                        {memberNama
                            ? <>
                                <div className="hidden lg:block"><MenuAkun nama={memberNama} /></div>
                                {!tabBawah && <Link href={`${base}/member`} aria-label="Buka area member" className="lg:hidden"><FotoMember ukuran={40} /></Link>}
                            </>
                            : <>
                                <TautanAkun path="/member/masuk" className="ml-1 grid h-10 place-items-center rounded-full px-3 text-[14px] font-semibold text-ink lg:h-12 lg:border-[1.5px] lg:border-garis lg:px-6 lg:text-[15px]">Masuk</TautanAkun>
                                <TautanAkun path="/member/daftar" className="hidden h-10 place-items-center rounded-full bg-pri px-4 text-[14px] font-semibold text-white min-[350px]:grid lg:h-12 lg:px-6 lg:text-[15px]">Daftar</TautanAkun>
                            </>}
                    </div>}
                </div>
            </header>

            {!tanpaBanner && <BannerCircle />}
            {!masuk && <BannerLanjut />}

            <main className={`flex-1 ${tabBawah ? 'pb-24 lg:pb-0' : ''}`}>{penuh ? children : <div className="mx-auto max-w-[1200px] px-5 py-8">{children}</div>}</main>

            {tabBawah && (
                <nav aria-label="Menu member" className="fixed inset-x-0 bottom-0 z-20 grid grid-cols-5 bg-white pb-[env(safe-area-inset-bottom)] shadow-[0_-2px_12px_rgba(20,20,20,0.06)] lg:hidden">
                    {TAB.map(({ key, label, path, Ikon }) => {
                        const on = key === tab;
                        return (
                            <Link key={key} href={base + path} aria-current={on ? 'page' : undefined} className={`flex flex-col items-center gap-1 pb-2.5 pt-3 text-[12px] ${on ? 'font-semibold text-pri' : 'font-medium text-mute'}`}>
                                <Ikon size={24} weight={on ? 'fill' : 'regular'} />{label}
                            </Link>
                        );
                    })}
                </nav>
            )}
        </div>
    );
}
