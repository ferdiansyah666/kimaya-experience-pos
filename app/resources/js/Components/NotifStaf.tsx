import { router } from '@inertiajs/react';
import { useEffect, useState } from 'react';

// Notifikasi browser + nada untuk CS dan Admin, sama dengan Kimaya Reserve: bertanya ke /toko/notif tiap 25 detik (pesanan baru, bukti transfer, pesanan dibayar, transfer yang perlu dicek, pengajuan KOL, pencairan komisi).
// Hanya jalan selama halaman staf terbuka di browser, boleh di tab lain atau diperkecil.
const JEDA = 25000;
const KURSOR = 'notif-kursor';   // id terakhir yang dilihat; sessionStorage supaya pindah menu atau refresh tidak mengulang atau melewatkan kejadian

type Kejadian = { judul: string; isi: string; url: string };

// Satu per halaman: pindah menu (layout dipasang ulang) tidak mengunci suaranya lagi
let suara: HTMLAudioElement | null = null;
let terbuka = false;   // browser menahan suara sampai ada klik di halaman
const bunyi = () => { suara ??= new Audio('/sounds/notif.wav'); suara.currentTime = 0; return suara.play().then(() => { terbuka = true; }).catch(() => {}); };

const tampil = (k: Kejadian) => {
    try {
        const n = new Notification(k.judul, { body: k.isi, tag: k.judul + k.isi, icon: '/images/kimaya-mark.png' });   // tag sama = tab lain tidak menampilkan ganda
        n.onclick = () => { window.focus(); router.visit(k.url); n.close(); };
    } catch { /* browser HP menolak notifikasi dari halaman: nadanya tetap berbunyi */ }
};

export default function NotifStaf({ lebar }: { lebar: boolean }) {
    const [, segarkan] = useState(0);
    const ada = typeof Notification !== 'undefined';
    const izin = ada ? Notification.permission : 'denied';

    useEffect(() => {
        if (izin !== 'granted') return;
        let berhenti = false;
        const cek = async () => {
            try {
                const k = sessionStorage.getItem(KURSOR);
                const r = await fetch(`/toko/notif${k ? `?${k}` : ''}`, { headers: { Accept: 'application/json' } });
                if (!r.ok || berhenti) return;   // layout sudah dilepas: kursor jangan maju, kejadian ini ditampilkan oleh halaman berikutnya
                const d: { o: number; s: number; m: number; b: number; kejadian: Kejadian[] } = await r.json();
                if (berhenti) return;
                sessionStorage.setItem(KURSOR, `o=${d.o}&s=${d.s}&m=${d.m}&b=${d.b}`);
                d.kejadian.forEach(tampil);
                if (d.kejadian.length) bunyi();
            } catch { /* jaringan putus sebentar: dicoba lagi di putaran berikutnya */ }
        };
        cek();
        const t = setInterval(cek, JEDA);
        return () => { berhenti = true; clearInterval(t); };
    }, [izin]);

    if (!ada) return null;

    const klik = async () => {
        const uji = bunyi();   // dipanggil langsung dari klik, sekaligus bunyi uji
        if (Notification.permission === 'default') await Notification.requestPermission();
        await uji;
        segarkan((n) => n + 1);
    };
    const aktif = izin === 'granted' && terbuka;
    const label = izin === 'denied' ? 'Notifikasi diblokir' : aktif ? 'Notifikasi aktif' : izin === 'granted' ? 'Aktifkan suara' : 'Aktifkan notifikasi';
    const ket = izin === 'denied' ? 'Izinkan notifikasi untuk situs ini lewat ikon di kiri address bar, lalu muat ulang halaman.' : aktif ? 'Notifikasi aktif. Klik untuk mencoba nada.' : 'Klik sekali supaya pesanan dan pengajuan baru muncul dan berbunyi.';

    return (
        <button onClick={klik} disabled={izin === 'denied'} title={ket} aria-label={label} className={`mt-2 flex h-11 shrink-0 items-center rounded-2xl hover:bg-[#F7F7F7] disabled:opacity-60 ${lebar ? 'gap-3 px-3 text-[14px]' : 'w-11 justify-center'} ${aktif ? 'text-[#8C8C8C]' : 'font-semibold text-pri'}`}>
            <span className="relative shrink-0">
                <svg viewBox="0 0 24 24" className="size-6 fill-current"><path d="M12 22a2 2 0 0 0 2-2h-4a2 2 0 0 0 2 2zm6-6v-5c0-3.07-1.63-5.64-4.5-6.32V4a1.5 1.5 0 0 0-3 0v.68C7.64 5.36 6 7.92 6 11v5l-2 2v1h16v-1l-2-2z" /></svg>
                <span className={`absolute right-0 top-0 size-2.5 rounded-full border-2 border-white ${aktif ? 'bg-[#2EAE74]' : 'bg-[#E5483B]'}`} />
            </span>
            {lebar && label}
        </button>
    );
}
