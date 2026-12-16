import { router, usePage } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import { Btn, Modal } from '@/Components/ui';
import type { SharedProps } from '@/types';

type Data = { total: number; belum: number; contoh: { nama: string; cabang: string | null }[] };

// Pop-up pengingat ulang tahun member: sekali per hari per browser, pada halaman pertama yang dibuka setelah login (CS dan Admin).
// Datanya diambil lewat satu permintaan JSON, lalu tanda "sudah tampil hari ini" disimpan di localStorage supaya halaman lain tidak meminta lagi.
// Hanya muncul bila masih ada member berulang tahun hari ini yang belum di-follow WA; Lihat Semua membuka tab Ulang tahun di Customer.
export default function UlangTahunPopup() {
    const { auth, menu } = usePage<SharedProps>().props;
    const [d, setD] = useState<Data | null>(null);
    const hari = new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Jakarta' }).format(new Date());
    const kunci = `ultah-popup:${auth.user?.name}:${hari}`;

    useEffect(() => {
        if (!menu.some((m) => m.key === 'customer') || localStorage.getItem(kunci)) return;
        if (window.location.pathname === '/customer' && window.location.search.includes('tab=ulangtahun')) { localStorage.setItem(kunci, '1'); return; }   // sudah di daftarnya
        fetch('/customer/ulang-tahun-hari-ini', { headers: { Accept: 'application/json' } })
            .then((r) => (r.ok ? (r.json() as Promise<Data>) : null))
            .then((j) => {
                if (!j) return;
                localStorage.setItem(kunci, '1');
                if (j.belum > 0) setD(j);
            })
            .catch(() => {});
    }, []);

    if (!d) return null;
    return (
        <Modal title="Ulang tahun hari ini" sub={`${d.belum} member belum di-follow WA${d.total > d.belum ? ` (dari ${d.total} yang berulang tahun hari ini)` : ''}`} onClose={() => setD(null)}>
            <p className="text-[14px] text-[#5F5F5F]">Kirim ucapan lewat WA dan ajak mereka klaim benefit ulang tahun.</p>
            <ul className="mt-3 divide-y divide-[#F0F0F0] rounded-2xl bg-[#F8F8F8] px-4">
                {d.contoh.map((c) => <li key={c.nama} className="flex items-center justify-between gap-3 py-2.5 text-[14px]"><span className="truncate font-semibold">{c.nama}</span><span className="shrink-0 text-[12px] text-[#8C8C8C]">{c.cabang}</span></li>)}
                {d.belum > d.contoh.length && <li className="py-2.5 text-[13px] text-[#8C8C8C]">dan {d.belum - d.contoh.length} member lainnya</li>}
            </ul>
            <div className="mt-5 grid grid-cols-2 gap-3">
                <Btn tone="line" onClick={() => setD(null)}>Tutup</Btn>
                <Btn onClick={() => router.visit('/customer?tab=ulangtahun')}>Lihat Semua</Btn>
            </div>
        </Modal>
    );
}
