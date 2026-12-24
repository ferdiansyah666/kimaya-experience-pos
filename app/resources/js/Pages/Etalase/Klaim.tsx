import { Head, Link, useForm } from '@inertiajs/react';
import { InputHp } from '@/Components/InputHp';
import { Field, inputCls } from '@/Components/ui';
import { rp } from '@/lib/format';
import { KartuKode, Rincian } from './KartuVoucher';
import EtalaseLayout, { useBase } from './Layout';
import { IsiKode } from './Member/ui';

type Props = {
    t: { slug: string; name: string; image: string | null; description: string | null; isi: string; masa: string; sampai: string | null; harga: number | null; normal_price: number | null; rincian: [string, string][] };
    tutup: string | null;   // alasan tidak bisa diklaim atau dibeli; null = terbuka
    beli: { nama: string; url: string }[];   // voucher yang dijual online: cabang tempat membelinya
    kode: { code: string; berlaku: string; nama: string } | null;   // sudah diklaim di browser ini
};

// Halaman link voucher. Promo tautan: isi nama dan HP, kode dan QR langsung tampil, tanpa login. Dijual: pilih cabang lalu beli. Lainnya: penjelasan cara mendapatkannya.
export default function Klaim({ t, tutup, beli, kode }: Props) {
    const base = useBase();
    const f = useForm({ name: '', phone: '' });
    const err = f.errors as Record<string, string>;

    return (
        <EtalaseLayout>
            <Head title={t.name} />
            <div className="mx-auto grid items-start gap-8 lg:grid-cols-[minmax(0,5fr)_minmax(0,6fr)] lg:gap-14">
                <div>
                    <div className="h-[200px]"><KartuKode nama={t.name} image={t.image} isi={t.isi} info={t.masa} /></div>
                    <section className="mt-4 rounded-3xl bg-white p-6">
                        {kode && <div className="mb-4"><IsiKode kode={kode.code} berlaku={kode.berlaku} /></div>}
                        <Rincian isi={t.rincian} />
                        {!kode && !tutup && <p className="border-t border-garis pt-4 text-[13px] text-ink2">Kode dan QR tampil setelah {beli.length ? 'dibayar' : 'diklaim'}.</p>}
                    </section>
                </div>
                {/* di HP formulir didahulukan; setelah diklaim, QR yang di atas */}
                <div className={kode ? '' : 'order-first lg:order-none'}>
                    <h1 className="text-[26px] font-semibold leading-tight text-balance lg:text-[32px]">{t.name}</h1>
                    {t.harga !== null && <p className="mt-2 text-[20px] font-semibold">{rp(t.harga)}{t.normal_price && t.normal_price > t.harga ? <span className="ml-2 text-[15px] font-normal text-mute line-through">{rp(t.normal_price)}</span> : null}</p>}
                    {kode ? (
                        <section className="mt-5 rounded-3xl bg-white p-6">
                            <p className="text-[17px] font-semibold">Voucher untuk {kode.nama}</p>
                            <p className="mt-4 text-[14px] text-ink2">Simpan tangkapan layar halaman ini, lalu tunjukkan QR-nya ke CS untuk discan. Bila Anda member dengan nomor HP yang sama, voucher ini juga ada di akun Anda.</p>
                            <Link href={`${base}/member/voucher`} className="mt-4 inline-block text-[14px] font-medium underline underline-offset-4">Buka akun member</Link>
                        </section>
                    ) : tutup ? (
                        <p role="status" className="mt-5 rounded-2xl bg-warn-tint px-5 py-4 text-[15px]">{tutup}</p>
                    ) : beli.length ? (
                        <section className="mt-5 rounded-3xl bg-white p-6">
                            <h2 className="text-[15px] font-semibold">Beli di cabang mana?</h2>
                            <ul className="mt-2 divide-y divide-garis">
                                {beli.map((b) => <li key={b.url}><Link href={b.url} className="flex min-h-[52px] items-center justify-between gap-4 text-[15px] hover:text-pri">{b.nama}<span className="text-[14px] font-semibold text-pri">Beli</span></Link></li>)}
                            </ul>
                        </section>
                    ) : (
                        <form onSubmit={(e) => { e.preventDefault(); f.post(`${base}/klaim/${t.slug}`, { preserveScroll: true }); }} className="mt-5 space-y-4 rounded-3xl bg-white p-6">
                            <p className="text-[14px] text-mute">Gratis, bisa diklaim sampai {t.sampai}. Satu nomor HP satu voucher.</p>
                            <Field label="Nama" error={err.name}><input className={inputCls} value={f.data.name} onChange={(e) => f.setData('name', e.target.value)} autoComplete="name" maxLength={100} /></Field>
                            <Field label="Nomor HP (WhatsApp)" error={err.phone}><InputHp value={f.data.phone} onChange={(v) => f.setData('phone', v)} /></Field>
                            {err.klaim && <p className="rounded-xl bg-bad-tint px-4 py-2 text-[13px] text-bad">{err.klaim}</p>}
                            <button disabled={f.processing} className="h-12 w-full rounded-full bg-pri text-[15px] font-semibold text-white disabled:opacity-60">{f.processing ? 'Memproses...' : 'Klaim voucher'}</button>
                        </form>
                    )}
                    {t.description && <p className="mt-5 whitespace-pre-line border-t border-garis pt-5 text-[14px] leading-relaxed text-ink2">{t.description}</p>}
                </div>
            </div>
        </EtalaseLayout>
    );
}
