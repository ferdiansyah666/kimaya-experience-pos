import { Head } from '@inertiajs/react';
import DaftarVoucher, { type DataKatalog } from '../DaftarVoucher';
import { useBase } from '../Layout';
import Rangka, { type Dasar } from './Rangka';

// Katalog di dalam area member: daftar voucher yang sama dengan landing, tanpa hero dan menu publik.
export default function Katalog({ c, voucherAktif, ...data }: Dasar & DataKatalog) {
    const base = useBase();
    return (
        <Rangka aktif="katalog" dasar={{ c, voucherAktif }}>
            <Head title="Katalog voucher" />
            <DaftarVoucher {...data} url={(kode) => `${base}/member/katalog?c=${kode}`} kolom="" />
        </Rangka>
    );
}
