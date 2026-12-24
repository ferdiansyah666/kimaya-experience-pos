import { Head } from '@inertiajs/react';
import type { DataBooking } from './Booking';
import DaftarVoucher, { type DataKatalog } from './DaftarVoucher';
import { Bawah, Hero } from './Landing';
import EtalaseLayout, { useKatalog } from './Layout';

// Halaman publik: hero, cuplikan voucher (order tanpa login), booking, KOL, dan pertanyaan umum.
export default function Katalog({ booking, ...data }: DataKatalog & { booking: DataBooking }) {
    const semua = useKatalog();
    return (
        <EtalaseLayout penuh>
            <Head title="Voucher Treatment Kimaya" />
            <Hero />
            <section id="voucher" className="mx-auto max-w-[1200px] scroll-mt-10 px-5 pt-12 lg:pt-20">
                <DaftarVoucher {...data} batas={8} selengkapnya={semua} />
            </section>
            <Bawah booking={booking} />
        </EtalaseLayout>
    );
}
