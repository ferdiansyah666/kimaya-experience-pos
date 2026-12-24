import { router } from '@inertiajs/react';
import { useEffect, useState } from 'react';

// Animasi loading saat pindah halaman, untuk POS dan Member App sekaligus (dipasang di app.tsx). Bentuknya di app.css (.muat), sama dengan layar pembuka di app.blade.php.
// Filter, cari, dan simpan staf di halaman yang sama cukup memakai garis tipis di atas layar (progress di app.tsx), supaya layar tidak berkedip saat staf bekerja.
// Formulir (selain GET) berujung pindah halaman di sisi customer (buat pesanan, masuk, klaim) dan di beberapa aksi staf
const pindahHalaman = (method: string, path: string) => (method === 'get' ? path !== location.pathname
    : document.body.classList.contains('tema-kimaya') || /^\/(masuk|keluar|kasir\/bayar(-nanti)?)$/.test(path));

export default function Memuat() {
    const [pindah, setPindah] = useState(false);
    useEffect(() => {
        document.getElementById('muat-awal')?.remove();   // halaman pertama sudah tampil
        const lepas = [
            router.on('start', ({ detail: { visit: v } }) => { if (!v.async && !v.prefetch && pindahHalaman(v.method, v.url.pathname)) setPindah(true); }),
            router.on('finish', ({ detail: { visit: v } }) => { if (!v.async && !v.prefetch) setPindah(false); }),
        ];
        return () => lepas.forEach((f) => f());
    }, []);

    return pindah ? <div className="muat" role="status"><img src="/images/kimaya-mark.png" alt="" /><span className="sr-only">Memuat halaman</span></div> : null;
}
