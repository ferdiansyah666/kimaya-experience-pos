import { Head, Link, useForm } from '@inertiajs/react';
import { InputHp } from '@/Components/InputHp';
import Qr from '@/Components/Qr';
import { Field, inputCls } from '@/Components/ui';
import KartuVoucher from './KartuVoucher';
import EtalaseLayout, { useBase } from './Layout';

type Props = {
    t: { slug: string; name: string; description: string | null; isi: string; masa: string; sampai: string; rincian: [string, string][] };
    tutup: string | null;   // alasan tidak bisa diklaim; null = terbuka
    kode: { code: string; berlaku: string; nama: string } | null;   // sudah diklaim di browser ini
};

// Halaman link klaim (jenis Promo tautan): isi nama dan HP, kode dan QR langsung tampil. Tanpa login.
export default function Klaim({ t, tutup, kode }: Props) {
    const base = useBase();
    const f = useForm({ name: '', phone: '' });
    const err = f.errors as Record<string, string>;

    return (
        <EtalaseLayout>
            <Head title={`Klaim ${t.name}`} />
            <div className="mx-auto grid max-w-4xl items-start gap-8 md:grid-cols-[340px_1fr] md:gap-12">
                <div className="mx-auto aspect-[4/5] w-full max-w-[260px] overflow-hidden rounded-3xl md:max-w-none"><KartuVoucher name={t.name} isi={t.isi} masa={t.masa} /></div>
                <div>
                    <h1 className="text-[26px] font-semibold leading-tight text-balance lg:text-[32px]">{t.name}</h1>
                    {kode ? (
                        <section className="mt-5 rounded-3xl bg-white p-6 text-center">
                            <p className="text-[15px]">Voucher untuk {kode.nama}</p>
                            <Qr value={kode.code} size={180} className="mx-auto mt-4" />
                            <div className="mt-4 break-all font-mono text-[24px] font-bold tracking-wider">{kode.code}</div>
                            <p className="mt-1 text-[14px] text-mute">Berlaku sampai {kode.berlaku}</p>
                            <p className="mt-4 text-[14px] text-ink2">Simpan tangkapan layar halaman ini, lalu tunjukkan kodenya ke kasir. Bila Anda member dengan nomor HP yang sama, voucher ini juga ada di akun Anda.</p>
                            <Link href={`${base}/member/voucher`} className="mt-4 inline-block text-[14px] font-medium underline underline-offset-4">Buka akun member</Link>
                        </section>
                    ) : tutup ? (
                        <p role="status" className="mt-5 rounded-2xl bg-warn-tint px-5 py-4 text-[15px]">{tutup}</p>
                    ) : (
                        <form onSubmit={(e) => { e.preventDefault(); f.post(`${base}/klaim/${t.slug}`, { preserveScroll: true }); }} className="mt-5 space-y-4 rounded-3xl bg-white p-6">
                            <p className="text-[14px] text-mute">Gratis, bisa diklaim sampai {t.sampai}. Satu nomor HP satu voucher.</p>
                            <Field label="Nama" error={err.name}><input className={inputCls} value={f.data.name} onChange={(e) => f.setData('name', e.target.value)} autoComplete="name" maxLength={100} /></Field>
                            <Field label="Nomor HP (WhatsApp)" error={err.phone}><InputHp value={f.data.phone} onChange={(v) => f.setData('phone', v)} /></Field>
                            {err.klaim && <p className="rounded-xl bg-bad-tint px-4 py-2 text-[13px] text-bad">{err.klaim}</p>}
                            <button disabled={f.processing} className="h-12 w-full rounded-full bg-pri text-[15px] font-semibold text-white disabled:opacity-60">{f.processing ? 'Memproses...' : 'Klaim voucher'}</button>
                        </form>
                    )}
                    <dl className="mt-6 space-y-3 text-[14px]">
                        {[...t.rincian, ['Masa berlaku', t.masa]].map(([k, v]) => <div key={k} className="grid grid-cols-[130px_1fr] gap-3"><dt className="text-mute">{k}</dt><dd>{v}</dd></div>)}
                    </dl>
                    {t.description && <p className="mt-5 whitespace-pre-line border-t border-garis pt-5 text-[14px] leading-relaxed text-ink2">{t.description}</p>}
                </div>
            </div>
        </EtalaseLayout>
    );
}
