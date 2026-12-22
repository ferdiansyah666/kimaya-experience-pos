import { Head, Link, usePage } from '@inertiajs/react';
import { rp } from '@/lib/format';
import EtalaseLayout, { useBase } from './Layout';

type P = { id: number; name: string; category: string | null; images: string | null; dari: number; normal: number | null; varian: number; circle_diskon: number };
type C = { id: number; code: string; name: string };

const LANGKAH = [
    ['Pilih voucher', 'Tentukan cabang, treatment, dan durasi.'],
    ['Bayar transfer', 'Transfer bank, pembayaran dikenali otomatis.'],
    ['Terima kode', 'Langsung tampil di halaman pesanan dan bisa diunduh PDF.'],
];

// Persen hemat dibulatkan ke bawah, hanya bila ada harga coret
const hemat = (normal: number | null, jual: number) => (normal && normal > jual ? Math.floor(((normal - jual) / normal) * 100) : 0);

// Tamu: hero (alur beli + foto berbingkai lengkung) lalu daftar voucher per cabang. Member yang masuk: langsung daftar voucher, seperti desain d07/m07.
export default function Katalog({ products, cabangs, cabang }: { products: P[]; cabangs: C[]; cabang: C | null }) {
    const base = useBase();
    const member = !!usePage<{ memberNama: string | null }>().props.memberNama;

    return (
        <EtalaseLayout penuh tab="toko">
            <Head title="Voucher Treatment Kimaya" />

            {!member && <section className="mx-auto grid max-w-6xl items-center gap-10 px-4 pb-16 pt-10 sm:px-6 md:grid-cols-[1.1fr_0.9fr] md:gap-14 md:pb-24 md:pt-16">
                <div>
                    <h1 className="font-display text-[2.6rem] font-medium leading-[1.05] tracking-[-0.01em] text-balance sm:text-6xl">Voucher treatment Kimaya</h1>
                    <p className="mt-5 max-w-md text-[16px] leading-relaxed text-ink2">Untuk diri sendiri atau sebagai hadiah. Bayar lewat transfer bank, kode voucher langsung muncul di halaman pesanan.</p>
                    <a href="#voucher" className="mt-8 inline-flex items-center gap-2 rounded-full bg-pri px-6 py-3 text-[14px] font-medium text-white transition hover:opacity-90">
                        Pilih voucher
                        <svg aria-hidden viewBox="0 0 20 20" className="size-4"><path d="M10 4v11m-4-4 4 4 4-4" fill="none" stroke="currentColor" strokeWidth="1.6" strokeLinecap="round" strokeLinejoin="round" /></svg>
                    </a>
                    <ol className="mt-12 grid gap-5 border-t border-garis pt-8 sm:grid-cols-3 sm:gap-6">
                        {LANGKAH.map(([judul, isi], i) => (
                            <li key={judul}>
                                <span className="font-display text-[24px] text-garis">{i + 1}</span>
                                <p className="mt-1 text-[14px] font-semibold">{judul}</p>
                                <p className="mt-1 text-[14px] leading-relaxed text-mute">{isi}</p>
                            </li>
                        ))}
                    </ol>
                </div>
                <div className="order-first md:order-none">
                    {/* bingkai lengkung mengikuti lengkung pintu interior Kimaya */}
                    <div className="mx-auto aspect-[4/3] w-full overflow-hidden rounded-[2rem] bg-lembut md:aspect-[4/5] md:max-w-md md:rounded-b-3xl md:rounded-t-full">
                        <img src="/images/Hero_Image_Kimaya.webp" alt="Interior Kimaya Experience" fetchPriority="high" className="size-full object-cover object-[50%_60%]" />
                    </div>
                </div>
            </section>}

            <section id="voucher" className={`scroll-mt-20 ${member ? '' : 'border-t border-garis'}`}>
                <div className={`mx-auto max-w-[1200px] px-5 ${member ? 'py-6 lg:py-10' : 'py-14 md:py-20'}`}>
                    <div className="flex flex-wrap items-end justify-between gap-3">
                        <div>
                            <h2 className="text-[26px] font-semibold leading-tight lg:text-[32px]">Pilih voucher</h2>
                            {products.length > 0 && <p className="mt-1 text-[14px] text-mute">{products.length} voucher tersedia{cabang ? ` di ${cabang.name}` : ''}</p>}
                        </div>
                    </div>

                    {cabangs.length > 1 && (
                        <div className="mt-6 flex flex-wrap gap-2">
                            {cabangs.map((c) => (
                                <Link key={c.id} href={`${base || '/'}?c=${c.code}#voucher`} preserveScroll className={`inline-flex h-[42px] items-center rounded-full px-5 text-[14px] ${cabang?.id === c.id ? 'bg-pri font-semibold text-white' : 'bg-white font-medium'}`}>{c.name}</Link>
                            ))}
                        </div>
                    )}

                    {cabangs.length === 0 || (cabang && products.length === 0)
                        ? <p className="mt-8 rounded-2xl bg-white px-4 py-16 text-center text-[14px] text-mute">Belum ada voucher yang tersedia. Cek lagi nanti, ya.</p>
                        : !cabang
                          ? <p className="mt-8 rounded-2xl bg-white px-4 py-16 text-center text-[14px] text-mute">Pilih cabang di atas untuk melihat vouchernya.</p>
                          : (
                              <div className="mt-8 grid grid-cols-2 gap-x-4 gap-y-9 lg:grid-cols-3 lg:gap-x-6 lg:gap-y-12">
                                  {products.map((p) => {
                                      const cover = p.images ? (JSON.parse(p.images) as string[])[0] : null;
                                      // Diskon Circle: harga "Mulai" turun sebesar potongan, harga lama jadi coret, lencana menunjukkan potongannya
                                      const cd = p.circle_diskon;
                                      const harga = p.dari - cd;
                                      const coret = cd > 0 ? p.dari : p.normal;
                                      const off = cd > 0 ? 0 : hemat(p.normal, p.dari);
                                      return (
                                          <Link key={p.id} href={`${base}/produk/${p.id}`} className="group block">
                                              <div className="relative aspect-[4/5] overflow-hidden rounded-3xl bg-pri-tint">
                                                  {cover
                                                      ? <img src={cover} alt={p.name} loading="lazy" className="size-full object-cover transition duration-700 ease-out group-hover:scale-[1.04]" />
                                                      : <div className="grid size-full place-items-center font-display text-[22px] text-pri">Kimaya</div>}
                                                  {(off > 0 || cd > 0) && <span className="absolute left-3 top-3 rounded-full bg-white px-3 py-1.5 text-[12px] font-semibold lg:left-4 lg:top-4 lg:text-[13px]">{cd > 0 ? `Diskon Circle ${rp(cd).replace('Rp ', 'Rp')}` : `Hemat ${off}%`}</span>}
                                              </div>
                                              <h3 className="mt-3 text-[17px] font-semibold leading-snug lg:mt-4 lg:text-[22px]">{p.name}</h3>
                                              {p.category && <p className="mt-0.5 text-[13px] text-mute lg:text-[15px]">{p.category}</p>}
                                              <p className="mt-1.5 flex flex-wrap items-baseline gap-x-2.5 text-[15px] font-semibold lg:text-[18px]">
                                                  <span>{p.varian > 1 && <span className="font-medium">Mulai </span>}{rp(harga).replace('Rp ', 'Rp')}</span>
                                                  {coret && coret > harga && <span className="text-[13px] font-normal text-mute line-through lg:text-[15px]">{rp(coret).replace('Rp ', 'Rp')}</span>}
                                              </p>
                                          </Link>
                                      );
                                  })}
                              </div>
                          )}
                </div>
            </section>
        </EtalaseLayout>
    );
}
