import HubungiCs from '../HubungiCs';
import { Link, router, usePage } from '@inertiajs/react';
import { Handbag, Headset, House, Receipt, SignOut, Star, Ticket, User, Users } from '@phosphor-icons/react';
import type { ReactNode } from 'react';
import EtalaseLayout, { useBase, type TabKey } from '../Layout';
import { Avatar, Chip } from './ui';

export type Aktif = 'beranda' | 'katalog' | 'voucher' | 'poin' | 'pesanan' | 'circle' | 'profil';
export type Dasar = { c: { name: string; phone: string | null; memberId: string | null; since: string | null }; voucherAktif: number };

const MENU: { key: Aktif; label: string; path: string; Ikon: typeof House }[] = [
    { key: 'beranda', label: 'Beranda', path: '/member', Ikon: House },
    { key: 'katalog', label: 'Beli voucher', path: '/member/katalog', Ikon: Handbag },
    { key: 'voucher', label: 'Voucher saya', path: '/member/voucher', Ikon: Ticket },
    { key: 'poin', label: 'Riwayat poin', path: '/member/poin', Ikon: Star },
    { key: 'pesanan', label: 'Pesanan', path: '/member/pesanan', Ikon: Receipt },
    { key: 'circle', label: 'Kimaya KOL', path: '/member/circle', Ikon: Users },
    { key: 'profil', label: 'Profil', path: '/member/profil', Ikon: User },
];

// Rangka semua halaman member. Desktop: panel menu di kiri. Mobile: tab bawah dari EtalaseLayout (Pesanan dan Kimaya Circle ada di bawah tab Profil).
export default function Rangka({ aktif, dasar, children }: { aktif: Aktif; dasar: Dasar; children: ReactNode }) {
    const base = useBase();
    const { c, voucherAktif } = dasar;
    const tab: TabKey = aktif === 'circle' ? 'profil' : aktif === 'poin' ? 'beranda' : aktif === 'katalog' ? 'toko' : aktif;
    const item = 'flex h-12 items-center gap-3 rounded-full px-[18px] text-[15px]';

    return (
        <EtalaseLayout penuh tanpaBanner tab={tab}>
            <div className="mx-auto grid max-w-[1200px] gap-7 px-5 pb-6 pt-5 lg:grid-cols-[272px_minmax(0,1fr)] lg:pb-14 lg:pt-8">
                <aside className="hidden lg:block">
                    <div className="sticky top-[108px] rounded-3xl bg-white p-3">
                        <div className="flex items-center gap-3.5 p-3">
                            <Avatar nama={c.name} ukuran={56} />
                            <div className="min-w-0">
                                <div className="truncate text-[16px] font-semibold">{c.name}</div>
                                <Chip nada="pri" className="mt-1">{c.memberId ?? 'BELUM MEMBER'}</Chip>
                            </div>
                        </div>
                        <div className="mx-3 my-2 h-px bg-garis" />
                        <nav>
                            {MENU.map(({ key, label, path, Ikon }) => {
                                const on = key === aktif;
                                return (
                                    <Link key={key} href={base + path} aria-current={on ? 'page' : undefined} className={`${item} ${on ? 'bg-pri font-semibold text-white' : 'font-medium text-ink2 hover:bg-pri-tint'}`}>
                                        <Ikon size={22} weight={on ? 'fill' : 'regular'} />{label}
                                        {key === 'voucher' && voucherAktif > 0 && <Chip nada="krem" className="ml-auto h-[22px] min-w-7 justify-center">{voucherAktif}</Chip>}
                                    </Link>
                                );
                            })}
                        </nav>
                        <div className="mx-3 my-2 h-px bg-garis" />
                        <HubungiCs teks={`Halo Kimaya, saya ${c.name}.`} className={`${item} h-11 font-medium text-ink2 hover:bg-pri-tint`}><Headset size={22} />Bantuan CS</HubungiCs>
                        <button onClick={() => router.post(`${base}/member/keluar`)} className={`${item} h-11 w-full font-medium text-bad hover:bg-bad-tint`}><SignOut size={22} />Keluar</button>
                    </div>
                </aside>
                <div className="min-w-0">{children}</div>
            </div>
        </EtalaseLayout>
    );
}
