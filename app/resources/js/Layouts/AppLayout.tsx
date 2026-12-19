import { Link, router, usePage } from '@inertiajs/react';
import { useEffect, useState, type ReactNode } from 'react';
import UlangTahunPopup from '@/Components/UlangTahunPopup';
import { icons } from '@/lib/icons';
import type { SharedProps } from '@/types';

const ROLE_LABEL = { cs: 'CS', admin: 'Admin', owner: 'Owner' };

// Sidebar: ikon saja (80px), tombol > melebarkan jadi ikon + nama menu (240px); pilihan diingat di localStorage. Isi menu dari props `menu` (sudah difilter per role di server).
// Di bawah lg (1024px) sidebar disembunyikan: bar atas dengan tombol menu membukanya sebagai laci (selalu lebar); laci tertutup sendiri saat pindah halaman karena layout dipasang ulang.
export default function AppLayout({ title, subtitle, action, back, children }: { title: string; subtitle?: ReactNode; action?: ReactNode; back?: { href: string; label: string }; children?: ReactNode }) {
    const { auth, menu, errors } = usePage<SharedProps>().props;
    const user = auth.user!;
    // pesan penolakan server (abort 422) dari klik tombol; hilang bila ditutup atau saat pindah/ulang permintaan
    const [aksiTutup, setAksiTutup] = useState('');
    useEffect(() => router.on('start', () => setAksiTutup('')), []);
    const path = usePage().url.split('?')[0];
    const [buka, setBuka] = useState(() => typeof localStorage !== 'undefined' && localStorage.getItem('sidebar') === 'lebar');
    const ubah = () => { localStorage.setItem('sidebar', buka ? 'ikon' : 'lebar'); setBuka(!buka); };
    const [laci, setLaci] = useState(false);
    const lebar = buka || laci;
    const initials = (user.name.match(/\p{L}+/gu) ?? []).map((w) => w[0]).slice(0, 2).join('').toUpperCase();

    const itemMenu = (m: (typeof menu)[number]) => {
        const on = m.path === '/' ? path === '/' : path.startsWith(m.path);
        return (
            <Link key={m.key} href={m.path} title={lebar ? undefined : m.label} className={`flex h-11 shrink-0 items-center rounded-2xl ${lebar ? 'gap-3 px-3 text-[14px]' : 'w-11 justify-center'} ${on ? 'bg-pri-tint font-semibold text-pri' : 'text-[#8C8C8C] hover:bg-[#F7F7F7]'}`}>
                <svg viewBox="0 0 24 24" className="size-6 shrink-0 fill-current"><path d={icons[m.key]} /></svg>
                {lebar && m.label}
            </Link>
        );
    };

    return (
        <div className="min-h-screen bg-[#F7F7F7] text-[#2B2B2B]">
            <div className="sticky top-0 z-20 flex items-center gap-3 bg-white px-4 py-2.5 shadow-sm lg:hidden">
                <button onClick={() => setLaci(true)} aria-label="Buka menu" className="grid size-10 place-items-center rounded-full text-[#5F5F5F] hover:bg-[#F7F7F7]">
                    <svg viewBox="0 0 24 24" className="size-6 fill-current"><path d="M3 6h18v2H3zm0 5h18v2H3zm0 5h18v2H3z" /></svg>
                </button>
                <img src="/images/kimaya-mark.png" alt="Kimaya" className="size-9" />
                <span className="text-[14px] font-semibold">Kimaya Experience</span>
            </div>
            {laci && <div className="fixed inset-0 z-30 bg-[#1F1A1699] lg:hidden" onClick={() => setLaci(false)} />}

            <aside className={`fixed inset-y-0 left-0 z-40 flex-col bg-white py-5 transition-[width] duration-200 lg:flex ${laci ? 'flex' : 'hidden'} ${lebar ? 'w-60 px-3' : 'w-20 items-center'}`}>
                <button onClick={ubah} aria-label={buka ? 'Ciutkan sidebar' : 'Lebarkan sidebar'} title={buka ? 'Ciutkan' : 'Lebarkan'} className="absolute -right-3 top-7 hidden size-6 place-items-center rounded-full border border-[#E5E5E5] bg-white text-[#8C8C8C] shadow-sm hover:text-pri lg:grid">
                    <svg viewBox="0 0 24 24" className={`size-4 fill-current transition-transform ${buka ? 'rotate-180' : ''}`}><path d="M8.6 5.6 10 4.2l7.8 7.8-7.8 7.8-1.4-1.4 6.4-6.4z" /></svg>
                </button>
                <Link href="/" title="Kimaya Experience" className={`flex items-center gap-3 ${lebar ? 'px-1' : ''}`}>
                    <img src="/images/kimaya-mark.png" alt="Kimaya" className="size-12 shrink-0" />
                    {lebar && <span className="text-[15px] font-semibold leading-tight">Kimaya<br />Experience</span>}
                </Link>
                <nav className="mt-4 flex min-h-0 flex-1 flex-col gap-0.5 overflow-y-auto [scrollbar-width:none]">
                    {menu.filter((m) => m.key !== 'toko').map(itemMenu)}
                </nav>
                {menu.some((m) => m.key === 'toko') && <div className={`mt-2 flex shrink-0 flex-col gap-0.5 border-t border-[#EEE] pt-2 ${lebar ? '' : 'items-center'}`}>{menu.filter((m) => m.key === 'toko').map(itemMenu)}</div>}
                <button onClick={() => router.post('/keluar')} title="Keluar" className={`mt-2 flex shrink-0 items-center gap-3 text-[#8C8C8C] hover:text-pri ${lebar ? 'px-1' : ''}`}>
                    <span className="grid size-11 shrink-0 place-items-center rounded-full bg-pri text-[15px] font-semibold text-white">{initials}</span>
                    {lebar && <span className="min-w-0 text-left text-[13px] leading-tight"><span className="block truncate font-medium text-[#2B2B2B]">{user.name}</span>{ROLE_LABEL[user.role]} &middot; Keluar</span>}
                </button>
            </aside>

            <main className={`p-4 transition-[margin] duration-200 sm:p-6 lg:p-8 ${buka ? 'lg:ml-60' : 'lg:ml-20'}`}>
                {back && <Link href={back.href} className="mb-1 inline-block text-[13px] font-semibold text-pri">&lsaquo; {back.label}</Link>}
                <div className="flex flex-wrap items-start justify-between gap-4">
                    <div>
                        <h1 className="text-[22px] font-semibold sm:text-[26px]">{title}</h1>
                        <div className="text-[13px] text-[#8C8C8C]">{subtitle ?? (user.branch ?? 'Semua cabang')}</div>
                    </div>
                    {action && <div className="flex flex-wrap items-center gap-3">{action}</div>}
                </div>
                <div className="mt-4 sm:mt-6">{children}</div>
            </main>
            <UlangTahunPopup />
            {errors.aksi && aksiTutup !== errors.aksi && (
                <div role="alert" className="fixed inset-x-4 top-4 z-[60] mx-auto flex max-w-md items-start gap-3 rounded-2xl border border-[#F3C9C5] bg-[#FDECEA] p-4 text-[13px] text-[#9B2C22] shadow-lg">
                    <span className="min-w-0 flex-1">{errors.aksi}</span>
                    <button onClick={() => setAksiTutup(errors.aksi)} className="shrink-0 font-semibold">Tutup</button>
                </div>
            )}
        </div>
    );
}
