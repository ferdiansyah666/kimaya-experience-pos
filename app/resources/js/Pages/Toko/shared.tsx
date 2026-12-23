import { Link, usePage } from '@inertiajs/react';
import type { ReactNode } from 'react';
import { Badge } from '@/Components/ui';
import AppLayout from '@/Layouts/AppLayout';
import type { SharedProps } from '@/types';
import { CabangPill } from '@/Pages/Analitik/shared';

// Tab Produk (Magic Card online) disembunyikan atas permintaan; halamannya masih ada di /toko/produk.
// Judul Member App + tab: Pesanan, Kupon, Belum selesai, Circle, Pencairan, Pengaturan Member App. Laporan dan settlement ada di Analitik.
const TABS = [['/toko/pesanan', 'Pesanan'], ['/toko/kupon', 'Kupon'], ['/toko/belum-selesai', 'Belum selesai'], ['/toko/circle', 'KOL'], ['/toko/pencairan', 'Pencairan'], ['/toko/pengaturan', 'Pengaturan Member App']];
const TABS_ADMIN = ['/toko/kupon', '/toko/circle', '/toko/pencairan', '/toko/pengaturan'];   // CS tidak punya Kupon, Circle, Pencairan, dan Pengaturan Member App

// Filter cabang untuk Admin (CS hanya punya satu cabang, jadi pilihannya tidak ditampilkan).
// Pilihan diingat server di sesi, jadi cukup sekali untuk semua tab Member App; 0 = semua cabang.
export function CabangFilter({ branches, value }: { branches: { id: number; name: string }[]; value: number | null }) {
    return <CabangPill branches={branches} cabang={value} />;
}

// tools = kotak cari (melebar mengisi sisa baris), dropdown cabang, tombol aksi; sebaris dengan tab
export function TokoLayout({ sub, action, tools, children }: { sub?: ReactNode; action?: ReactNode; tools?: ReactNode; children: ReactNode }) {
    const page = usePage<SharedProps>();
    const path = page.url.split('?')[0];
    const admin = page.props.can.tokoAdmin;

    return (
        <AppLayout title="Member App" subtitle={sub ?? 'Kelola etalase, pesanan masuk, dan Kimaya KOL. Laporan dan settlement ada di Analitik.'} action={action}>
            <div className="mb-5 flex flex-wrap items-center justify-between gap-3">
                <div className="inline-flex rounded-full bg-white p-1 max-w-full overflow-x-auto *:shrink-0 *:whitespace-nowrap">
                    {TABS.filter(([href]) => admin || !TABS_ADMIN.includes(href)).map(([href, label]) => (
                        <Link key={href} href={href} className={`rounded-full px-6 py-2 text-[14px] ${path.startsWith(href) ? 'bg-pri font-semibold text-white' : 'font-medium text-[#5F5F5F]'}`}>{label}</Link>
                    ))}
                </div>
                {tools && <div className="flex min-w-0 flex-1 flex-wrap items-center justify-end gap-2">{tools}</div>}
            </div>
            {children}
        </AppLayout>
    );
}

export const STATUS: Record<string, { label: string; tone: 'green' | 'gold' | 'red' | 'blue' | 'grey' }> = {
    unpaid: { label: 'Belum dibayar', tone: 'gold' },
    paid: { label: 'Lunas, menunggu aktivasi', tone: 'blue' },
    completed: { label: 'Selesai', tone: 'green' },
    expired: { label: 'Kedaluwarsa', tone: 'grey' },
    review: { label: 'Perlu dicek', tone: 'red' },
    cancelled: { label: 'Dibatalkan', tone: 'grey' },
    refunded: { label: 'Refund', tone: 'grey' },
};

export const StatusBadge = ({ status }: { status: string }) => <Badge tone={STATUS[status]?.tone ?? 'grey'}>{STATUS[status]?.label ?? status}</Badge>;
