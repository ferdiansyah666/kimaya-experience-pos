import { WaIcon } from '@/Components/Brand';
import { Link } from '@inertiajs/react';
import { CalendarBlank, CaretDown, Clock, MapPin, Ticket, User } from '@phosphor-icons/react';
import type { ReactNode } from 'react';
import { FormBooking, type DataBooking } from './Booking';
import { useBase, useKatalog } from './Layout';

// Bagian di atas (Hero) dan di bawah (Bawah) katalog pada halaman publik, sesuai Hi-Fi docs/member-app/hifi/landing.html.
const FOTO = '/images/treatment';
const JUDUL = 'text-[26px] font-semibold leading-tight text-balance lg:text-[32px]';
const KREM = 'inline-flex h-12 items-center justify-center gap-2 rounded-full bg-krem px-6 text-[15px] font-semibold text-pri-dk transition hover:brightness-105';

const POIN: [typeof User, string, string][] = [
    [User, 'Beli tanpa akun', 'Cukup isi nama dan nomor HP.'],
    [Ticket, 'Kode dan QR', 'Terbit setelah pembayaran dikonfirmasi.'],
    [CalendarBlank, 'Masa berlaku jelas', 'Tertulis di setiap voucher.'],
    [MapPin, 'Pilih cabang', 'Berlaku di cabang yang tertulis.'],
];
const TANYA = [
    ['Bagaimana cara membayar?', 'Transfer sesuai nominal yang tertera di halaman pembayaran, termasuk 3 digit terakhir. Kode voucher terbit setelah pembayaran dikonfirmasi.'],
    ['Berapa lama masa berlaku voucher?', 'Tertulis di tiap voucher. Ada yang berlaku sekian hari sejak dibayar, ada yang sampai tanggal tertentu. Cek di halaman detail sebelum membeli.'],
    ['Apakah voucher bisa di-refund?', 'Voucher yang sudah dibayar tidak dapat dikembalikan dananya, kecuali karena kesalahan dari pihak kami. Hubungi CS dengan nomor pesanan dan bukti transfer.'],
    ['Bagaimana cara memakai voucher?', 'Tunjukkan kode atau QR voucher ke kasir di cabang yang tertulis di voucher. Sebaiknya atur jadwal lebih dulu lewat WhatsApp cabang.'],
    ['Apakah harus daftar akun?', 'Tidak. Cukup isi nama dan nomor HP saat checkout. Dengan akun, kamu bisa melihat voucher, poin, dan riwayat pesanan di satu tempat.'],
];

export function Hero() {
    return (
        <div className="mx-auto max-w-[1200px] px-5 pt-4">
            <section className="relative isolate flex min-h-[480px] items-end overflow-hidden rounded-[32px] bg-pri-dk text-white lg:min-h-[600px]">
                <img src={`${FOTO}/hero.webp`} alt="" fetchPriority="high" className="absolute inset-0 -z-20 size-full object-cover object-[50%_55%]" />
                <span aria-hidden className="absolute inset-0 -z-10 bg-gradient-to-r from-pri-dk/90 via-pri-dk/70 to-pri-dk/20" />
                <div className="flex max-w-[640px] flex-col gap-5 p-6 lg:p-16">
                    <h1 className="text-[38px] font-bold leading-[1.08] tracking-[-0.02em] text-balance lg:text-[58px]">Voucher treatment Kimaya, cukup transfer.</h1>
                    <p className="text-[16px] leading-relaxed text-krem-tint lg:text-[18px]">Pilih treatment dan cabang, transfer sesuai nominal, lalu kode voucher terbit setelah pembayaran dikonfirmasi. Tidak perlu daftar akun.</p>
                    <div className="flex flex-wrap gap-3">
                        <a href="#voucher" className={KREM}>Lihat voucher</a>
                        <a href="#booking" className="inline-flex h-12 items-center justify-center gap-2 rounded-full border-[1.5px] border-white/55 px-6 text-[15px] font-semibold transition hover:border-white hover:bg-white/10"><WaIcon size={20} />Booking lewat WhatsApp</a>
                    </div>
                </div>
            </section>
            <ul className="mt-4 grid divide-y divide-garis rounded-3xl bg-white md:grid-cols-4 md:divide-x md:divide-y-0">
                {POIN.map(([Ikon, judul, isi]) => <li key={judul} className="flex gap-3.5 px-6 py-5"><Ikon size={22} className="mt-0.5 shrink-0" /><div><b className="text-[15px]">{judul}</b><p className="text-[14px] text-mute">{isi}</p></div></li>)}
            </ul>
        </div>
    );
}

const Bagian = ({ id, children }: { id?: string; children: ReactNode }) => <section id={id} className="mx-auto max-w-[1200px] scroll-mt-20 px-5 pt-12 lg:pt-20">{children}</section>;

export function Bawah({ booking }: { booking: DataBooking }) {
    const base = useBase();
    const semua = useKatalog();
    return (
        <>
            <Bagian id="booking">
                <div className="grid gap-8 rounded-3xl bg-white p-6 lg:grid-cols-[minmax(0,1fr)_460px] lg:gap-14 lg:p-12">
                    <div className="flex flex-col">
                        <h2 className={JUDUL}>Mau langsung atur jadwal?</h2>
                        <p className="mt-4 max-w-[56ch] leading-relaxed text-ink2 lg:text-[17px]">Isi permintaan jadwal, lalu kirim ke WhatsApp cabang. CS akan membalas untuk memastikan slot yang tersedia.</p>
                        <p className="mt-4 flex gap-3 rounded-2xl bg-warn-tint p-4 text-[14px] text-warn"><Clock size={20} className="mt-0.5 shrink-0" />Ini permintaan jadwal, belum booking pasti. Booking baru terjamin setelah CS membalas dan menyetujui.</p>
                        <div className="relative mt-6 h-[220px] overflow-hidden rounded-3xl lg:h-auto lg:flex-1"><img src={`${FOTO}/rambut.webp`} alt="Hair treatment di Kimaya" loading="lazy" className="absolute inset-0 size-full object-cover object-[50%_45%]" /></div>
                    </div>
                    <FormBooking {...booking} />
                </div>
            </Bagian>

            <Bagian>
                <div className="flex flex-col items-start gap-6 rounded-3xl bg-pri-dk p-6 text-white lg:flex-row lg:items-center lg:justify-between lg:gap-14 lg:p-14">
                    <div>
                        <p className="text-[13px] font-semibold text-krem">Kimaya KOL</p>
                        <h2 className={`mt-3 ${JUDUL}`}>Jual voucher Kimaya, dapat komisi.</h2>
                        <p className="mt-4 max-w-[56ch] leading-relaxed text-krem-tint lg:text-[17px]">Bagikan kode atau link kamu. Tiap pesanan lunas lewat kodemu menghasilkan komisi, dan pembelinya dapat diskon.</p>
                    </div>
                    <Link href={`${base}/member/circle`} className={`${KREM} shrink-0`}>Pelajari Kimaya KOL</Link>
                </div>
            </Bagian>

            <Bagian>
                <div className="grid gap-8 lg:grid-cols-2 lg:gap-14">
                    <div className="flex flex-col gap-6">
                        <div><h2 className={JUDUL}>Pertanyaan yang sering diajukan</h2><p className="mt-2 text-mute">Belum ketemu jawabannya? Chat CS lewat WhatsApp.</p></div>
                        <div className="relative h-[220px] overflow-hidden rounded-3xl lg:h-auto lg:min-h-[200px] lg:flex-1"><img src={`${FOTO}/wrap.webp`} alt="Body wrap di Kimaya" loading="lazy" className="absolute inset-0 size-full object-cover object-[50%_42%]" /></div>
                    </div>
                    <div className="space-y-3">
                        {TANYA.map(([t, j], i) => (
                            <details key={t} open={i === 0} className="group rounded-[20px] bg-white px-6">
                                <summary className="flex min-h-16 cursor-pointer list-none items-center justify-between gap-4 font-semibold [&::-webkit-details-marker]:hidden">{t}<CaretDown size={18} className="shrink-0 transition group-open:rotate-180" /></summary>
                                <p className="pb-5 leading-relaxed text-ink2">{j}</p>
                            </details>
                        ))}
                    </div>
                </div>
            </Bagian>

            <Bagian>
                <div className="rounded-3xl border border-garis bg-lembut px-6 py-10 text-center lg:py-16">
                    <h2 className={JUDUL}>Siap pilih treatment?</h2>
                    <p className="mx-auto mb-6 mt-2 max-w-[56ch] text-ink2">Pilih voucher, transfer, dan kode terbit setelah pembayaran dikonfirmasi.</p>
                    <Link href={semua()} className="inline-flex h-12 items-center rounded-full bg-pri px-6 text-[15px] font-semibold text-white hover:opacity-90">Lihat semua voucher</Link>
                </div>
            </Bagian>
            <div className="h-12 lg:h-24" />
        </>
    );
}
