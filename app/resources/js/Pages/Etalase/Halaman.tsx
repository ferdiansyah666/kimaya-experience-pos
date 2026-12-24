import { InstagramLogo } from '@phosphor-icons/react';
import { Head } from '@inertiajs/react';
import HubungiCs from './HubungiCs';
import EtalaseLayout from './Layout';

type Cabang = { name: string; address: string | null; phone: string | null; opening_hours: string | null };
type Bagian = [string | null, string[]];

const NAMA = 'Kimaya Spa & Beauty Experience';
const EMAIL = 'office.kimaya@gmail.com';
const DIPERBARUI = '28 November 2026';

// Isi tiap halaman: judul + daftar [subjudul, [paragraf atau poin]]. Subjudul null = paragraf pembuka.
// Teks diambil dari web lama order.kimayaexperience.com, disesuaikan dengan alur baru (transfer bank, bukan Tripay).
const halaman = (jamBayar: number, jumlahCabang: number): Record<string, { judul: string; bagian: Bagian[] }> => ({
    'tentang-kami': {
        judul: 'Tentang Kami',
        bagian: [
            [null, [
                `${NAMA} adalah spa dan beauty treatment khusus wanita: tempat untuk rileks, merawat diri, dan tampil percaya diri.`,
                `Kimaya hadir di ${jumlahCabang} cabang. Situs ini adalah Member App resmi voucher Kimaya. Di sini kamu bisa membeli voucher treatment untuk diri sendiri atau sebagai hadiah, membayar lewat transfer bank, dan langsung menerima kode voucher.`,
            ]],
            ['Cara kerja', [
                'Pilih voucher treatment dan durasi yang diinginkan, lalu cabang Kimaya saat checkout.',
                'Isi nama dan nomor WhatsApp, lalu transfer ke rekening yang tertera sesuai nominal sampai 3 digit terakhir.',
                'Pembayaran dikenali otomatis. Setelah terkonfirmasi, kode voucher tampil di halaman pesanan dan bisa diunduh sebagai PDF.',
                'Tunjukkan kode voucher di cabang Kimaya saat datang untuk treatment.',
            ]],
        ],
    },
    'syarat-ketentuan': {
        judul: 'Syarat & Ketentuan',
        bagian: [
            [null, [`Dengan membeli voucher di situs ini, kamu menyetujui syarat dan ketentuan berikut yang berlaku antara pembeli dan ${NAMA}.`]],
            ['Pemesanan', [
                'Pembeli wajib mengisi nama dan nomor WhatsApp yang aktif dan benar. Nomor ini dipakai kami untuk menghubungi kamu bila ada kendala pada pesanan.',
                'Satu pesanan hanya untuk satu cabang. Voucher berlaku di cabang yang dipilih saat pembelian.',
                'Harga yang tertera dalam Rupiah. Kode unik 1 sampai 999 ditambahkan ke total pembayaran agar transfer kamu dapat dikenali otomatis.',
                `Pesanan yang tidak dibayar dalam ${jamBayar} jam dibatalkan otomatis.`,
            ]],
            ['Pembayaran', [
                'Pembayaran dilakukan lewat transfer bank ke rekening yang tertera di halaman pesanan.',
                'Nominal yang ditransfer harus sama persis dengan total pembayaran, termasuk 3 digit terakhir, agar pembayaran dikenali otomatis.',
                'Pesanan dianggap lunas setelah pembayaran terkonfirmasi oleh sistem atau oleh staf kami.',
                'Jika nominal yang ditransfer berbeda, pembayaran dicek manual oleh staf dan prosesnya bisa lebih lama. Hubungi kami lewat halaman Kontak dengan nomor pesanan dan bukti transfer.',
                'Jika kamu sudah terlanjur transfer setelah batas waktu bayar lewat, hubungi kami dengan bukti transfer agar pesananmu bisa kami proses.',
            ]],
            ['Kode voucher', [
                'Voucher berbentuk kode digital, tidak ada pengiriman fisik.',
                'Setelah pembayaran terkonfirmasi, kode voucher tampil di halaman pesanan dan bisa diunduh sebagai PDF bersama faktur. Simpan alamat halaman pesananmu, karena halaman itu hanya bisa dibuka lewat tautan tersebut.',
                'Magic Card diaktifkan oleh staf kami setelah pembayaran terkonfirmasi, lalu Member ID dikirim lewat WhatsApp.',
                'Jika kode belum kamu terima setelah pembayaran terkonfirmasi, hubungi kami lewat halaman Kontak.',
            ]],
            ['Penggunaan voucher', [
                'Voucher berlaku untuk treatment, durasi, dan cabang sesuai yang dipilih saat pembelian.',
                'Masa berlaku dan ketentuan khusus tiap voucher tercantum di halaman produk.',
                'Disarankan melakukan reservasi ke cabang terlebih dahulu sebelum datang.',
                'Satu kode voucher hanya dapat digunakan satu kali dan tidak dapat diuangkan.',
                'Kerahasiaan kode voucher menjadi tanggung jawab pembeli. Kami tidak bertanggung jawab atas kode yang dipakai pihak lain karena dibagikan oleh pembeli.',
            ]],
            ['Pembatalan dan pengembalian dana', [
                'Voucher yang sudah dibayar tidak dapat dibatalkan atau dikembalikan dananya, kecuali karena kesalahan dari pihak kami.',
                'Pengembalian dana dapat diajukan jika: pembayaran terkirim ganda, nominal yang dibayar tidak sesuai pesanan, atau kode voucher tidak dapat kami terbitkan (misalnya stok habis setelah pembayaran).',
                'Pengajuan dilakukan lewat halaman Kontak dengan menyertakan nomor pesanan dan bukti transfer. Dana dikembalikan ke rekening pembeli paling lambat 14 hari kerja setelah pengajuan disetujui.',
                'Pesanan yang belum dibayar dapat dibatalkan sendiri oleh pembeli lewat halaman pesanan.',
            ]],
            ['Perubahan', ['Syarat dan ketentuan ini dapat berubah sewaktu-waktu. Versi terbaru selalu tersedia di halaman ini.']],
        ],
    },
    'kebijakan-privasi': {
        judul: 'Kebijakan Privasi',
        bagian: [
            [null, [`${NAMA} menghargai privasi pembeli. Halaman ini menjelaskan data apa yang kami kumpulkan dan bagaimana kami menggunakannya.`]],
            ['Data yang kami kumpulkan', [
                'Nama dan nomor WhatsApp yang kamu isi saat checkout. Tanggal lahir hanya diminta bila kamu membeli Magic Card.',
                'Rincian pesanan: voucher yang dibeli, jumlah, nominal, dan status pembayaran.',
                'Catatan mutasi rekening bank kami (nominal, waktu, dan keterangan transfer) untuk mencocokkan pembayaran. Kami tidak menyimpan nomor rekening, kartu, atau PIN milikmu.',
            ]],
            ['Penggunaan data', [
                'Memproses pesanan dan menerbitkan kode voucher serta faktur.',
                'Menghubungi kamu terkait pesanan, termasuk bantuan bila pesanan belum selesai.',
                'Membantu kamu saat ada kendala atau pertanyaan.',
            ]],
            ['Berbagi data', [
                'Kami tidak menjual atau menyewakan data pribadi kepada pihak mana pun.',
                'Mutasi rekening bank kami dibaca lewat layanan Moota untuk mengenali pembayaran. Data kamu juga dipakai oleh cabang Kimaya untuk memvalidasi voucher saat digunakan.',
            ]],
            ['Penyimpanan data pesanan', [
                'Isi keranjang disimpan di browser kamu (local storage) dan bisa dihapus kapan saja dengan membersihkan data situs.',
                'Setelah kamu mengisi nama dan nomor WhatsApp di halaman checkout, isi keranjangmu juga kami simpan sementara agar staf bisa membantu bila pesanan tidak selesai. Data ini dihapus otomatis setelah 7 hari atau saat kamu menyelesaikan pesanan.',
            ]],
            ['Keamanan', ['Situs ini menggunakan koneksi terenkripsi (HTTPS). Akses ke data pesanan dibatasi hanya untuk staf yang berwenang, dan halaman pesananmu hanya bisa dibuka lewat tautan unik.']],
            ['Hak kamu', [`Kamu dapat meminta salinan, perbaikan, atau penghapusan data pribadimu dengan menghubungi kami di ${EMAIL}.`]],
        ],
    },
    kontak: { judul: 'Kontak', bagian: [] },   // isinya komponen Kontak
});

const tautan = 'font-medium underline underline-offset-4';

function Kontak({ cabangs }: { cabangs: Cabang[] }) {
    return (
        <>
            <p className="mt-6 leading-relaxed text-ink2">Ada pertanyaan soal pesanan atau voucher? Hubungi kami lewat salah satu kontak di bawah. Sertakan nomor pesanan agar kami bisa membantu lebih cepat.</p>
            <dl className="mt-8 grid gap-6 sm:grid-cols-3">
                <div><dt className="text-[14px] text-mute">WhatsApp</dt><dd className="mt-1"><HubungiCs teks="Halo Kimaya, saya mau tanya tentang pesanan voucher" className={tautan}>Hubungi CS cabang</HubungiCs></dd></div>
                <div><dt className="text-[14px] text-mute">Email</dt><dd className="mt-1"><a href={`mailto:${EMAIL}`} className={tautan}>{EMAIL}</a></dd></div>
                <div><dt className="text-[14px] text-mute">Instagram</dt><dd className="mt-1"><a href="https://www.instagram.com/kimaya_experience/" target="_blank" rel="noreferrer" className={tautan}><InstagramLogo size={18} className="mr-1.5 inline align-[-3px]" aria-hidden />@kimaya_experience</a></dd></div>
            </dl>

            {cabangs.length > 0 && (
                <>
                    <h2 className="mt-14 font-display text-[24px]">Cabang Kimaya</h2>
                    <ul className="mt-6 grid gap-6 sm:grid-cols-2">
                        {cabangs.map((c) => (
                            <li key={c.name}>
                                <p className="font-semibold">{c.name}</p>
                                {c.address && <p className="mt-1 text-[14px] leading-relaxed text-ink2">{c.address}</p>}
                                {(c.phone || c.opening_hours) && <p className="mt-1 text-[14px] text-mute">{[c.phone, c.opening_hours].filter(Boolean).join(' · ')}</p>}
                            </li>
                        ))}
                    </ul>
                </>
            )}
        </>
    );
}

export default function Halaman({ halaman: kunci, cabangs, jamBayar }: { halaman: string; cabangs: Cabang[]; jamBayar: number }) {
    const h = halaman(jamBayar, cabangs.length)[kunci];

    return (
        <EtalaseLayout penuh>
            <Head title={h.judul} />
            <article className="mx-auto max-w-3xl px-4 py-14 sm:px-6 md:py-20">
                <h1 className="font-display text-[36px] font-medium sm:text-[48px]">{h.judul}</h1>
                {kunci === 'kontak' ? <Kontak cabangs={cabangs} /> : (
                    <>
                        <p className="mt-3 text-[14px] text-mute">Terakhir diperbarui {DIPERBARUI}</p>
                        {h.bagian.map(([judul, isi], i) => (
                            <section key={i} className="mt-10">
                                {judul ? (
                                    <>
                                        <h2 className="font-display text-[24px]">{judul}</h2>
                                        <ul className="mt-4 list-disc space-y-2 ps-5 leading-relaxed text-ink2 marker:text-mute">{isi.map((t) => <li key={t}>{t}</li>)}</ul>
                                    </>
                                ) : isi.map((t) => <p key={t} className="mt-4 leading-relaxed text-ink2">{t}</p>)}
                            </section>
                        ))}
                    </>
                )}
            </article>
        </EtalaseLayout>
    );
}
