import { Head } from '@inertiajs/react';
import DaftarVoucher, { type DataKatalog } from './DaftarVoucher';
import EtalaseLayout from './Layout';

// Katalog lengkap untuk tamu; halaman publik (Katalog.tsx) hanya menampilkan cuplikannya.
export default function SemuaVoucher(data: DataKatalog) {
    return (
        <EtalaseLayout tab="toko">
            <Head title="Semua voucher" />
            <DaftarVoucher {...data} />
        </EtalaseLayout>
    );
}
