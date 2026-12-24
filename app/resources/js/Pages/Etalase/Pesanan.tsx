import { BankLogo, WaIcon } from '@/Components/Brand';
import { CheckCircle, UploadSimple } from '@phosphor-icons/react';
import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import { rp, tgl, tglLokal } from '@/lib/format';
import { toast } from '@/Components/Toaster';
import HubungiCs from './HubungiCs';
import EtalaseLayout, { useBase } from './Layout';
import { fotoVoucher, KuponKecil } from './KartuVoucher';
import { Chip, KodeTerbuka, Salin } from './Member/ui';

type Props = {
    o: { order_no: string; buyer_name: string; status: string; subtotal: number; discount_total: number; unique_code: number; payable_total: number; expires_at: string; circle_code: string | null; cabang: string; ada_bukti: number };
    items: { item_name: string; qty: number; price: number; discount: number; image: string | null }[];
    kode: { code: string; name: string; expires_on: string }[];
    memberId: string | null;
    toko: { bank: string; account_no: string; account_name: string; };
    sekarang: string; token: string;
};

const utc = (s: string) => new Date(s.replace(' ', 'T') + 'Z').getTime();

// Unggah bukti transfer: terkirim begitu file dipilih. Pesanan tetap dicek staf, tidak otomatis lunas.
function Bukti({ url, ada }: { url: string; ada: boolean }) {
    const f = useForm<{ bukti: File | null }>({ bukti: null });
    const kirim = (file: File | undefined) => {
        if (!file) return;
        f.transform(() => ({ bukti: file }));
        f.post(url, { preserveScroll: true, forceFormData: true, onSuccess: () => toast('Bukti transfer terkirim.') });
    };

    return (
        <div className="mt-4">
            {ada && <p className="mb-2 flex items-center gap-2 text-[14px] font-medium"><CheckCircle size={20} weight="fill" className="shrink-0 text-ok" />Bukti transfer sudah kami terima, menunggu dicek.</p>}
            <label className="flex min-h-14 cursor-pointer items-center gap-3 rounded-2xl border border-garis px-4 py-2.5 transition-colors hover:border-pri focus-within:ring-2 focus-within:ring-pri/40">
                <UploadSimple size={22} className="shrink-0" aria-hidden />
                <span className="leading-snug"><span className="block text-[14px] font-semibold">{f.processing ? 'Mengunggah...' : ada ? 'Ganti bukti transfer' : 'Unggah bukti transfer'}</span><span className="block text-[12px] text-ink2">Foto atau PDF, maks. 5 MB</span></span>
                <input type="file" accept="image/jpeg,image/png,image/webp,application/pdf" className="sr-only" disabled={f.processing} onChange={(e) => { kirim(e.target.files?.[0]); e.target.value = ''; }} />
            </label>
            {f.errors.bukti && <p className="mt-1 text-[13px] text-bad">{f.errors.bukti}</p>}
        </div>
    );
}

// Halaman bayar sekaligus halaman status. Diperbarui sendiri tiap 10 detik selama pesanan belum selesai.
export default function Pesanan({ o, items, kode, memberId, toko, sekarang, token }: Props) {
    const base = useBase();
    const memberNama = usePage<{ memberNama: string | null }>().props.memberNama;
    const selisihJam = utc(sekarang) - Date.now();   // jam server vs jam HP pembeli
    const [sisa, setSisa] = useState(() => utc(o.expires_at) - (Date.now() + selisihJam));
    const [buka, setBuka] = useState<Props['kode'][number] | null>(null);
    const [tanya, setTanya] = useState(false);
    const menunggu = ['unpaid', 'paid', 'review'].includes(o.status);

    useEffect(() => {
        const t = setInterval(() => setSisa(utc(o.expires_at) - (Date.now() + selisihJam)), 1000);
        return () => clearInterval(t);
    }, [o.expires_at, selisihJam]);
    useEffect(() => {
        if (!menunggu) return;
        const t = setInterval(() => router.reload({ only: ['o', 'kode', 'memberId'] }), 10000);
        return () => clearInterval(t);
    }, [menunggu]);

    const jam = Math.max(0, Math.floor(sisa / 3600000));
    const menit = Math.max(0, Math.floor((sisa % 3600000) / 60000));
    const detik = Math.max(0, Math.floor((sisa % 60000) / 1000));
    const unpaid = o.status === 'unpaid';
    const uang = (n: number) => rp(n).replace('Rp ', 'Rp');
    const KABAR: Record<string, [string, string]> = {
        paid: ['Pembayaran diterima', 'Magic Card Anda sedang diaktifkan staf kami. Member ID dikirim lewat WhatsApp dan tampil di halaman ini.'],
        review: ['Pembayaran sedang kami cek', 'Uang Anda sudah masuk, tapi pesanan belum bisa diproses (misalnya stok habis). CS akan menghubungi Anda, atau uang dikembalikan penuh.'],
        expired: ['Pesanan kedaluwarsa', 'Batas bayar terlewat. Bila sudah transfer, kirim bukti transfer ke CS. Bila belum, buat pesanan baru.'],
        cancelled: ['Pesanan dibatalkan', 'Hubungi CS bila ada pertanyaan.'],
        refunded: ['Pesanan di-refund', 'Hubungi CS bila ada pertanyaan.'],
        completed: ['Pembayaran berhasil', kode.length > 0 ? 'Tunjukkan kode ke kasir di cabang. Satu kode sekali pakai, kecuali Gift Voucher yang dipakai sampai saldo habis.' : ''],
    };
    const pesanCs = unpaid || o.status === 'expired'
        ? [`Halo ${o.cabang}, saya ${o.buyer_name}.`, `Saya sudah transfer ${rp(o.payable_total)} untuk pesanan ${o.order_no}:`, ...items.map((i) => `- ${i.item_name} x${i.qty}`), ...(o.ada_bukti ? ['Bukti transfer sudah saya unggah.'] : [])].join('\n')
        : `Halo ${o.cabang}, saya ${o.buyer_name}. Pesanan ${o.order_no}.`;

    // Satu nota berbentuk kupon (sama dengan bentuk voucher): atas = yang harus dilakukan, bawah = rincian
    return (
        <EtalaseLayout tab="profil">
            <Head title={`Pesanan ${o.order_no}`} />
            <div className="mx-auto max-w-[460px]">
                <div className="kupon-bingkai">
                    <div className="kupon-a bg-white px-5 pb-6 pt-6 min-[380px]:px-6">
                        <div className="flex items-center justify-between gap-4">
                            <img src="/images/kimaya-logo.png" alt="Kimaya" className="h-12 w-auto" />
                            <p className="text-right text-[13px] leading-snug text-ink2">{o.buyer_name}<span className="block font-semibold tabular-nums text-ink">{o.order_no}</span></p>
                        </div>
                        {unpaid ? (
                            <>
                                <h1 className="mt-7 text-[15px] font-semibold">Total transfer</h1>
                                <div className="mt-1 flex items-center justify-between gap-3">
                                    <p className="whitespace-nowrap text-[clamp(26px,8.2vw,34px)] font-bold leading-tight tracking-tight tabular-nums">{uang(o.payable_total)}</p>
                                    <Salin teks={String(o.payable_total)} bentuk="pil" />
                                </div>
                                <p className="mt-1 text-[13px] leading-snug text-ink2">Transfer persis sampai 3 angka terakhir, supaya pembayaran Anda langsung dikenali.</p>

                                <div className="mt-5 rounded-2xl bg-lembut p-4">
                                    <div className="flex items-center justify-between gap-3">
                                        <span className="grid h-10 min-w-16 place-items-center whitespace-nowrap rounded-lg bg-white px-3 text-[14px]"><BankLogo bank={toko.bank || ''} /></span>
                                        {toko.account_no && <Salin teks={toko.account_no} bentuk="pil" />}
                                    </div>
                                    <p className="mt-3 text-[22px] font-bold leading-tight tracking-wide tabular-nums">{toko.account_no || '-'}</p>
                                    <p className="mt-0.5 text-[14px] text-ink2">a.n. {toko.account_name || '-'}</p>
                                </div>

                                <p className="mt-4 flex items-baseline justify-between gap-3 text-[14px]">
                                    {sisa > 0
                                        ? <><span className="text-ink2">Bayar sebelum {tgl(o.expires_at)}</span><b className="whitespace-nowrap tabular-nums">{jam}:{String(menit).padStart(2, '0')}:{String(detik).padStart(2, '0')}</b></>
                                        : <b>Batas bayar terlewat</b>}
                                </p>
                                <Bukti url={`${base}/pesanan/${token}/bukti`} ada={!!o.ada_bukti} />
                            </>
                        ) : (
                            <>
                                <h1 className="mt-4 text-[22px] font-semibold leading-tight">{KABAR[o.status]?.[0]}</h1>
                                <p className="mt-2 text-[14px] text-ink2">{KABAR[o.status]?.[1]}</p>
                                {o.status === 'expired' && <Bukti url={`${base}/pesanan/${token}/bukti`} ada={!!o.ada_bukti} />}
                                {o.status === 'completed' && (
                                    <>
                                        {memberId && <p className="mt-4 text-[13px] text-ink2">Member ID Magic Card<span className="block text-[22px] font-semibold text-ink">{memberId}</span></p>}
                                        <div className="mt-4 grid gap-3">
                                            {buka
                                                ? <KodeTerbuka isi="Voucher" nama={buka.name} kode={buka.code} berlaku={tglLokal(buka.expires_on, true)} tutup={() => setBuka(null)} />
                                                : kode.map((c) => <KuponKecil key={c.code} besar={c.name} kode={c.code} info={`Berlaku s/d ${tglLokal(c.expires_on, true)}, klik untuk QR`} chip={<Chip nada="ok">BARU</Chip>} onClick={() => setBuka(c)} />)}
                                        </div>
                                        <a href={`${base}/pesanan/${token}/faktur`} className="mt-4 grid min-h-12 place-items-center rounded-xl bg-pri px-5 text-center text-[15px] font-semibold text-white">Unduh faktur (PDF)</a>
                                    </>
                                )}
                            </>
                        )}
                    </div>
                    <div className="kupon-b bg-white px-5 pb-6 min-[380px]:px-6">
                        <div className="space-y-2 border-t border-dashed border-garis pt-5 text-[14px] text-ink2">
                            {items.map((i, k) => (
                                <div key={k} className="flex items-center gap-3 pb-1 text-ink">
                                    <img src={fotoVoucher({ name: i.item_name, image: i.image })} alt="" className="size-12 shrink-0 rounded-xl object-cover" />
                                    <span className="min-w-0 flex-1 font-semibold leading-snug">{i.item_name}<span className="block text-[13px] font-normal text-ink2">Jumlah {i.qty}</span></span>
                                    <span className="whitespace-nowrap tabular-nums">{uang(i.price * i.qty)}</span>
                                </div>
                            ))}
                            {o.discount_total > 0 && <div className="flex justify-between gap-3"><span>{o.circle_code ? `Diskon KOL (${o.circle_code})` : 'Diskon kupon'}</span><span className="text-ink">-{uang(o.discount_total)}</span></div>}
                            <div className="flex justify-between gap-3"><span>Kode unik</span><span className="text-ink">{uang(o.unique_code)}</span></div>
                            <div className="flex justify-between gap-3 border-t border-garis pt-3 text-[16px] font-bold text-ink"><span>Total</span><span>{uang(o.payable_total)}</span></div>
                            <p className="pt-1 text-[13px]">Dibeli di {o.cabang}</p>
                        </div>
                    </div>
                </div>

                <div className="mt-5 text-center">
                    <HubungiCs cabang={o.cabang} teks={pesanCs} className="flex h-[52px] w-full items-center justify-center gap-2 rounded-full bg-pri text-[15px] font-semibold text-white"><WaIcon size={20} />Hubungi CS Kimaya</HubungiCs>
                    {unpaid && <p className="mt-2 text-[13px] text-ink2">Sudah transfer? Kabari CS agar pesanan cepat diproses.</p>}
                    {memberNama && <Link href={`${base}/member`} className="mt-3 inline-flex min-h-11 items-center text-[14px] font-medium text-pri">Kembali ke Beranda</Link>}
                    {unpaid && (!tanya
                        ? <button onClick={() => setTanya(true)} className="mx-auto mt-3 block min-h-11 text-[13px] text-ink2 underline underline-offset-4">Batalkan pesanan</button>
                        : (
                            <div className="mt-4 text-[13px]">
                                <p>Batalkan pesanan ini? Jangan transfer setelah dibatalkan.</p>
                                <div className="mt-2 flex justify-center gap-3">
                                    <button onClick={() => setTanya(false)} className="min-h-11 rounded-xl border border-garis bg-white px-5 font-semibold">Tidak</button>
                                    <button onClick={() => router.post(`${base}/pesanan/${token}/batal`)} className="min-h-11 rounded-xl bg-bad px-5 font-semibold text-white">Ya, batalkan</button>
                                </div>
                            </div>
                        ))}
                </div>
            </div>
        </EtalaseLayout>
    );
}
