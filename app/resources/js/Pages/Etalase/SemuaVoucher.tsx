import { Head } from '@inertiajs/react';
import DaftarVoucher, { type DataKatalog } from './DaftarVoucher';
import EtalaseLayout, { useBase } from './Layout';

// Katalog lengkap untuk tamu; halaman publik (Katalog.tsx) hanya menampilkan cuplikannya.
export default function SemuaVoucher(data: DataKatalog) {
    const base = useBase();
    return (
        <EtalaseLayout tab="toko">
            <Head title="Semua voucher" />
            <DaftarVoucher {...data} url={(c) => `${base}/katalog?c=${c}`} />
        </EtalaseLayout>
    );
}
