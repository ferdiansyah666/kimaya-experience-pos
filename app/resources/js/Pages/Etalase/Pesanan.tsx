import { Head, Link, router, usePage } from '@inertiajs/react';
import { ChatCircleText, Clock, Wallet } from '@phosphor-icons/react';
import { useEffect, useState } from 'react';
import { num, rp, tgl, tglLokal } from '@/lib/format';
import EtalaseLayout, { useBase } from './Layout';
import { IkonTile, Kartu, Salin } from './Member/ui';

type Props = {
    o: { order_no: string; buyer_name: string; status: string; subtotal: number; discount_total: number; unique_code: number; payable_total: number; expires_at: string; circle_code: string | null };
    items: { item_name: string; qty: number; price: number; discount: number }[];
    kode: { code: string; name: string; expires_on: string }[];
    memberId: string | null;
    toko: { bank: string; account_no: string; account_name: string; wa_cs: string };
    sekarang: string; token: string;
};

const wa = (hp: string, teks: string) => `https://wa.me/${hp.replace(/\D/g, '').replace(/^0/, '62')}?text=${encodeURIComponent(teks)}`;
const utc = (s: string) => new Date(s.replace(' ', 'T') + 'Z').getTime();
const LANGKAH = [['Pembayaran dikenali otomatis', 'Biasanya dalam beberapa menit.'], ['Kode voucher terbit', 'Muncul di halaman ini dan di tab Voucher.'], ['Faktur siap diunduh', 'Ada di Profil, lalu Pesanan.']];

// Halaman bayar sekaligus halaman status. Diperbarui sendiri tiap 10 detik selama pesanan belum selesai.
export default function Pesanan({ o, items, kode, memberId, toko, sekarang, token }: Props) {
    const base = useBase();
    const memberNama = usePage<{ memberNama: string | null }>().props.memberNama;
    const selisihJam = utc(sekarang) - Date.now();   // jam server vs jam HP pembeli
    const [sisa, setSisa] = useState(() => utc(o.expires_at) - (Date.now() + selisihJam));
    const [salin, setSalin] = useState('');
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
    const salinTeks = (k: string, v: string) => { navigator.clipboard?.writeText(v); setSalin(k); setTimeout(() => setSalin(''), 1500); };
    const bantuan = toko.wa_cs ? wa(toko.wa_cs, `Halo Kimaya, saya ${o.buyer_name}. Pesanan ${o.order_no}.`) : null;
    const unpaid = o.status === 'unpaid';
    const kembali = <Link href={memberNama ? `${base}/member` : base || '/'} className="grid h-[52px] place-items-center rounded-full bg-pri-tint text-[15px] font-semibold text-pri">{memberNama ? 'Kembali ke Beranda' : 'Kembali ke Member App'}</Link>;

    return (
        <EtalaseLayout>
            <Head title={`Pesanan ${o.order_no}`} />
            <div className="mb-5 lg:mb-6">
                <div className="text-[13px] text-mute">Pesanan {o.order_no}</div>
                <h1 className="text-[24px] font-semibold leading-tight lg:text-[32px]">Halo {o.buyer_name}{unpaid ? ', tinggal satu langkah lagi' : ''}</h1>
            </div>

            <div className="grid grid-cols-[minmax(0,1fr)] items-start gap-4 lg:grid-cols-[minmax(0,1.25fr)_minmax(0,1fr)] lg:gap-7">
                <div className="space-y-4">
                    {unpaid && (
                        <>
                            <div className="flex items-center gap-3.5 rounded-3xl bg-warn-tint px-5 py-4 text-warn">
                                <Clock size={28} className="shrink-0" />
                                <div>
                                    <div className="text-[16px] font-semibold">{sisa > 0 ? `Bayar sebelum ${tgl(o.expires_at)}` : 'Batas bayar terlewat'}</div>
                                    {sisa > 0 && <div className="text-[14px]">Sisa waktu {jam}:{String(menit).padStart(2, '0')}:{String(detik).padStart(2, '0')}</div>}
                                </div>
                            </div>

                            <Kartu className="p-5 lg:p-6">
                                <div className="text-[12px] font-semibold tracking-[0.08em] text-mute">JUMLAH TRANSFER</div>
                                <div className="mt-2 flex items-center justify-between gap-3">
                                    <div className="flex items-center whitespace-nowrap text-[34px] font-bold leading-none lg:text-[40px]">Rp{angkaAwal}<mark className="ml-1 rounded-xl bg-krem px-2.5 py-1 text-pri-dk">{angkaAkhir}</mark></div>
                                    <Salin teks={String(o.payable_total)} bentuk="pil" />
                                </div>
                                <p className="mt-3 text-[14px] text-ink2">Transfer tepat sampai 3 digit terakhir supaya pembayaran dikenali otomatis.</p>
                            </Kartu>

                            <Kartu className="p-5 lg:p-6">
                                <div className="text-[12px] font-semibold tracking-[0.08em] text-mute">REKENING TUJUAN</div>
                                <div className="mt-3 flex items-center gap-3.5">
                                    <IkonTile ukuran={52}><Wallet size={24} /></IkonTile>
                                    <div className="min-w-0 flex-1">
                                        <div className="text-[17px] font-semibold lg:text-[18px]">{toko.bank || '-'} · {toko.account_no || '-'}</div>
                                        <div className="truncate text-[14px] text-ink2">a.n. {toko.account_name || '-'}</div>
                                    </div>
                                    {toko.account_no && <><span className="lg:hidden"><Salin teks={toko.account_no} bentuk="ikon" /></span><span className="hidden lg:block"><Salin teks={toko.account_no} bentuk="pil" /></span></>}
                                </div>
                            </Kartu>
                            <div className="hidden lg:block">{kembali}</div>
                        </>
                    )}

                    {o.status === 'paid' && <Info judul="Pembayaran diterima" teks="Magic Card Anda sedang diaktifkan oleh staf kami. Member ID akan dikirim lewat WhatsApp dan tampil di halaman ini." />}
                    {o.status === 'review' && <Info nada="gold" judul="Pembayaran sedang kami cek" teks="Uang Anda sudah masuk, tapi ada kendala memproses pesanan (mis. stok habis). CS akan menghubungi Anda, atau uang dikembalikan penuh." />}
                    {o.status === 'expired' && <Info nada="grey" judul="Pesanan kedaluwarsa" teks="Batas bayar terlewat. Bila Anda sudah transfer, hubungi CS dengan bukti transfer. Bila belum, silakan buat pesanan baru." />}
                    {(o.status === 'cancelled' || o.status === 'refunded') && <Info nada="grey" judul={o.status === 'refunded' ? 'Pesanan di-refund' : 'Pesanan dibatalkan'} teks="Hubungi CS bila ada pertanyaan." />}

                    {o.status === 'completed' && (
                        <Kartu className="p-5 lg:p-6">
                            <div className="text-center text-[18px] font-semibold text-ok">Pembayaran berhasil</div>
                            {memberId && <div className="mt-3 rounded-2xl bg-pri-tint p-4 text-center"><div className="text-[12px] text-ink2">Member ID Magic Card Anda</div><div className="text-[22px] font-bold text-pri">{memberId}</div></div>}
                            {kode.length > 0 && <div className="mt-3 text-[13px] text-ink2">Tunjukkan kode ini ke kasir di cabang Kimaya. Satu kode untuk satu kali pakai, kecuali Gift Voucher yang dipakai bertahap sampai saldo habis.</div>}
                            <div className="mt-2 space-y-2">
                                {kode.map((c) => (
                                    <div key={c.code} className="rounded-2xl border border-garis p-4">
                                        <div className="text-[13px] font-semibold">{c.name}</div>
                                        <button onClick={() => salinTeks(c.code, c.code)} className="mt-1 font-mono text-[22px] font-bold tracking-wider">{c.code}</button>
                                        <div className="text-[12px] text-mute">Berlaku sampai {tglLokal(c.expires_on, true)} &middot; {salin === c.code ? 'Tersalin' : 'ketuk untuk menyalin'}</div>
                                    </div>
                                ))}
                            </div>
                            <a href={`${base}/pesanan/${token}/faktur`} className="mt-4 grid h-12 place-items-center rounded-full bg-pri text-[15px] font-semibold text-white">Unduh faktur dan data voucher (PDF)</a>
                            {bantuan && <a href={bantuan} target="_blank" rel="noreferrer" className="mt-3 block text-center text-[12px] text-mute">Kode hilang atau ada kendala? Hubungi CS lewat WhatsApp</a>}
                        </Kartu>
                    )}
                </div>

                <div className="space-y-4">
                    {unpaid && (
                        <Kartu className="p-5 lg:p-6">
                            <h2 className="text-[18px] font-semibold">Setelah transfer</h2>
                            <ol className="mt-3 space-y-3">
                                {LANGKAH.map(([judul, sub], i) => (
                                    <li key={judul} className="flex items-start gap-3.5">
                                        <span className="grid size-[30px] shrink-0 place-items-center rounded-full bg-pri-tint text-[13px] font-bold text-pri">{i + 1}</span>
                                        <div><div className="text-[15px] font-medium leading-tight">{judul}</div><div className="text-[13px] text-mute">{sub}</div></div>
                                    </li>
                                ))}
                            </ol>
                        </Kartu>
                    )}

                    <Kartu className="p-5 lg:p-6">
                        <div className="flex items-baseline justify-between gap-3"><h2 className="text-[18px] font-semibold">Rincian pesanan</h2><span className="text-[13px] text-mute">{o.order_no}</span></div>
                        <div className="mt-4 space-y-2.5 text-[14px] text-ink2">
                            {items.map((i, k) => <div key={k} className="flex justify-between gap-3"><span>{i.item_name} x {i.qty}</span><span className="whitespace-nowrap text-ink">{rp(i.price * i.qty).replace('Rp ', 'Rp')}</span></div>)}
                            {o.discount_total > 0 && <div className="flex justify-between"><span>{o.circle_code ? `Diskon Circle (${o.circle_code})` : 'Diskon kupon'}</span><span className="text-ink">-{rp(o.discount_total).replace('Rp ', 'Rp')}</span></div>}
                            <div className="flex justify-between"><span>Kode unik</span><span className="text-ink">{rp(o.unique_code).replace('Rp ', 'Rp')}</span></div>
                        </div>
                        <div className="mt-4 flex items-center justify-between border-t border-garis pt-4"><b className="text-[16px]">Total</b><b className="text-[20px]">{rp(o.payable_total).replace('Rp ', 'Rp')}</b></div>
                        {memberNama && <p className="mt-3 text-[13px] text-mute">Tersimpan di akun Anda: Profil, lalu Pesanan.</p>}
                    </Kartu>

                    {unpaid && (
                        <>
                            {bantuan && <a href={wa(toko.wa_cs, `Halo Kimaya, saya ${o.buyer_name}. Saya sudah transfer ${rp(o.payable_total)} untuk pesanan ${o.order_no}.`)} target="_blank" rel="noreferrer" className="flex h-[52px] items-center justify-center gap-2.5 rounded-full bg-white text-[15px] font-semibold ring-1 ring-garis"><ChatCircleText size={22} />Sudah transfer? Hubungi CS</a>}
                            {!tanya
                                ? <button onClick={() => setTanya(true)} className="w-full text-center text-[15px] font-semibold text-bad">Batalkan pesanan</button>
                                : (
                                    <div className="rounded-2xl bg-bad-tint p-4 text-center text-[13px]">
                                        <div>Batalkan pesanan ini? Jangan transfer setelah dibatalkan.</div>
                                        <div className="mt-2 flex justify-center gap-3">
                                            <button onClick={() => setTanya(false)} className="rounded-full bg-white px-4 py-1.5 font-semibold ring-1 ring-garis">Tidak</button>
                                            <button onClick={() => router.post(`${base}/pesanan/${token}/batal`)} className="rounded-full bg-bad px-4 py-1.5 font-semibold text-white">Ya, batalkan</button>
                                        </div>
                                    </div>
                                )}
                            <div className="lg:hidden">{kembali}</div>
                        </>
                    )}
                </div>
            </div>
        </EtalaseLayout>
    );
}

function Info({ judul, teks, nada = 'blue' }: { judul: string; teks: string; nada?: 'blue' | 'gold' | 'grey' }) {
    const warna = { blue: 'bg-pri-tint', gold: 'bg-warn-tint', grey: 'bg-white' }[nada];

    return <section className={`rounded-3xl p-5 text-center ${warna}`}><div className="text-[17px] font-semibold">{judul}</div><p className="mt-1 text-[13px] text-ink2">{teks}</p></section>;
}
