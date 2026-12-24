import { BankLogo } from '@/Components/Brand';
import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import { num, rp, tgl, tglLokal } from '@/lib/format';
import { toast } from '@/Components/Toaster';
import HubungiCs from './HubungiCs';
import EtalaseLayout, { useBase } from './Layout';
import { KuponKecil } from './KartuVoucher';
import { Chip, KodeTerbuka, Salin } from './Member/ui';

type Props = {
    o: { order_no: string; buyer_name: string; status: string; subtotal: number; discount_total: number; unique_code: number; payable_total: number; expires_at: string; circle_code: string | null; cabang: string; ada_bukti: number };
    items: { item_name: string; qty: number; price: number; discount: number }[];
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
        <div className="mt-5 border-t border-garis pt-4">
            <p className="text-[13px] text-mute">{ada ? 'Bukti transfer sudah kami terima, menunggu dicek.' : 'Sudah transfer? Unggah buktinya.'}</p>
            <label className="mt-2 flex min-h-12 cursor-pointer items-center justify-center rounded-xl border border-pri px-5 text-[14px] font-semibold text-pri focus-within:ring-2 focus-within:ring-pri/40">
                {f.processing ? 'Mengunggah...' : ada ? 'Ganti bukti transfer' : 'Unggah bukti transfer'}
                <input type="file" accept="image/jpeg,image/png,image/webp,application/pdf" className="sr-only" disabled={f.processing} onChange={(e) => { kirim(e.target.files?.[0]); e.target.value = ''; }} />
            </label>
            <p className="mt-1 text-[12px] text-mute">Foto atau PDF, maksimal 5 MB.</p>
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
    // 3 digit terakhir total diberi highlight krem, seperti desain: Rp400.[512]
    const teksTotal = num(o.payable_total);
    const titik = teksTotal.lastIndexOf('.');
    const angkaAwal = titik < 0 ? '' : teksTotal.slice(0, titik + 1);
    const angkaAkhir = titik < 0 ? teksTotal : teksTotal.slice(titik + 1);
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
                    <div className="kupon-a bg-white px-6 pb-6 pt-7">
                        <p className="text-[13px] text-mute">{o.order_no} · {o.buyer_name}</p>
                        {unpaid ? (
                            <>
                                <h1 className="mt-5 text-[14px] text-ink2">Transfer tepat sebesar</h1>
                                <div className="mt-1 flex flex-wrap items-center justify-between gap-3">
                                    <div className="whitespace-nowrap text-[36px] font-semibold leading-none tabular-nums">Rp{angkaAwal}<mark className="bg-krem px-1 text-pri-dk">{angkaAkhir}</mark></div>
                                    <Salin teks={String(o.payable_total)} bentuk="pil" />
                                </div>
                                <p className="mt-3 text-[13px] text-warn">{sisa > 0 ? `Sebelum ${tgl(o.expires_at)}, sisa ${jam}:${String(menit).padStart(2, '0')}:${String(detik).padStart(2, '0')}` : 'Batas bayar terlewat'}</p>
                                <div className="mt-6 flex items-center justify-between gap-3 border-t border-garis pt-4">
                                    <div className="min-w-0">
                                        <p className="flex items-center gap-2 text-[13px] text-mute"><BankLogo bank={toko.bank || ''} />a.n. {toko.account_name || '-'}</p>
                                        <p className="text-[20px] font-semibold tabular-nums">{toko.account_no || '-'}</p>
                                    </div>
                                    {toko.account_no && <Salin teks={toko.account_no} bentuk="pil" />}
                                </div>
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
                    <div className="kupon-b bg-white px-6 pb-6">
                        <div className="space-y-2 border-t border-dashed border-garis pt-5 text-[14px] text-ink2">
                            {items.map((i, k) => <div key={k} className="flex justify-between gap-3"><span>{i.item_name} x {i.qty}</span><span className="whitespace-nowrap text-ink">{uang(i.price * i.qty)}</span></div>)}
                            {o.discount_total > 0 && <div className="flex justify-between gap-3"><span>{o.circle_code ? `Diskon KOL (${o.circle_code})` : 'Diskon kupon'}</span><span className="text-ink">-{uang(o.discount_total)}</span></div>}
                            <div className="flex justify-between gap-3"><span>Kode unik</span><span className="text-ink">{uang(o.unique_code)}</span></div>
                            <div className="flex justify-between gap-3 border-t border-garis pt-3 font-semibold text-ink"><span>Total</span><span>{uang(o.payable_total)}</span></div>
                            <p className="pt-1 text-[13px] text-mute">{o.cabang}{memberNama ? '. Tersimpan di Profil, lalu Pesanan.' : ''}</p>
                        </div>
                    </div>
                </div>

                <div className="mt-6 text-center">
                    {unpaid && <p className="mb-2 text-[13px] text-mute">Sudah bayar?</p>}
                    <HubungiCs cabang={o.cabang} teks={pesanCs} className="flex h-[52px] w-full items-center justify-center rounded-xl bg-pri text-[15px] font-semibold text-white">Hubungi CS Kimaya</HubungiCs>
                    {memberNama && <Link href={`${base}/member`} className="mt-3 inline-flex min-h-11 items-center text-[14px] font-medium text-pri">Kembali ke Beranda</Link>}
                    {unpaid && (!tanya
                        ? <button onClick={() => setTanya(true)} className="mx-auto mt-3 block min-h-11 text-[13px] text-mute underline underline-offset-4">Batalkan pesanan</button>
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
