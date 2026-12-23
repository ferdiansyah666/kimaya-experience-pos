import { Head, Link, router } from '@inertiajs/react';
import { Cake, CaretRight, Receipt, Star } from '@phosphor-icons/react';
import Qr from '@/Components/Qr';
import { num, rp, tglLokal, tglSaja } from '@/lib/format';
import { useBase } from '../Layout';
import Rangka, { type Dasar } from './Rangka';
import { Chip, IkonTile, Kartu, Tiket, type Voucher } from './ui';

type Props = Dasar & {
    poin: { aktif: boolean; saldo: number; step: number; nilai: number; bisaDitukar: number; kurang: number; perAmount: number; minTransaksi: number };
    riwayatPoin: { type: string; points: number; note: string | null; created_at: string }[];
    voucher: Voucher[];
    ultah: { berlaku: boolean; sampai: string | null; treatment: { cabang: string; nama: string }[]; diklaim: boolean; adaTanggalLahir: boolean } | null;
    pesanan: { order_no: string; status: string; payable_total: number; token: string; created_at: string }[];
};

export const TIPE: Record<string, string> = { earn: 'Poin dari transaksi', redeem: 'Penukaran poin', void: 'Pembatalan transaksi', adjust: 'Penyesuaian oleh CS', migration: 'Poin awal' };
export const STATUS: Record<string, [string, 'ok' | 'warn' | 'bad' | 'abu' | 'pri']> = {
    unpaid: ['Menunggu pembayaran', 'warn'], paid: ['Diproses', 'pri'], completed: ['Selesai', 'ok'], expired: ['Kedaluwarsa', 'abu'],
    review: ['Dicek CS', 'warn'], cancelled: ['Dibatalkan', 'bad'], refunded: ['Di-refund', 'abu'],
};

// Beranda member: semua datanya dibaca dari customer yang sama dengan POS, jadi poin dan voucher dari kasir langsung muncul di sini.
export default function Beranda(props: Props) {
    const { c, poin, riwayatPoin, voucher, ultah, pesanan } = props;
    const base = useBase();
    const aktif = voucher.filter((v) => v.state === 'aktif');
    const persen = poin.aktif && poin.step ? Math.round(((poin.step - poin.kurang) / poin.step) * 100) : 0;

    return (
        <Rangka aktif="beranda" dasar={props}>
            <Head title="Member" />
            <div className="mb-5 lg:mb-6">
                <div className="text-[13px] text-mute">Selamat datang kembali</div>
                <h1 className="text-[24px] font-semibold leading-tight lg:text-[28px]">{c.name}</h1>
            </div>

            <div className="grid grid-cols-[minmax(0,1fr)] gap-4 lg:grid-cols-[minmax(0,1.3fr)_minmax(0,1fr)] lg:gap-5">
                {/* Kartu saldo poin: coklat dengan bulatan krem, seperti desain */}
                {c.memberId ? (
                    <section className="relative overflow-hidden rounded-3xl bg-pri-dk p-6 text-white">
                        <span className="absolute -right-12 -top-16 size-[220px] rounded-full bg-pri/50" />
                        <span className="absolute -bottom-20 right-16 size-[160px] rounded-full bg-krem/10" />
                        <div className="relative">
                            <div className="flex items-center gap-2 text-[13px] text-white/70"><Star size={18} weight="fill" className="text-krem" />Poin Anda</div>
                            <div className="mt-1 text-[44px] font-bold leading-none">{num(poin.saldo)}</div>
                            {poin.aktif ? (
                                <>
                                    <div className="mt-5 h-2 overflow-hidden rounded-full bg-white/15"><div className="h-full rounded-full bg-krem" style={{ width: `${persen}%` }} /></div>
                                    <p className="mt-3 max-w-[420px] text-[13px] leading-relaxed text-white/80">
                                        {poin.bisaDitukar > 0 && <>Bisa ditukar sekarang jadi potongan <b className="text-white">{rp(poin.bisaDitukar)}</b>. </>}
                                        {poin.kurang} poin lagi untuk tambahan potongan {rp(poin.nilai)}.
                                    </p>
                                </>
                            ) : <p className="mt-3 text-[13px] text-white/70">Program poin sedang tidak aktif.</p>}
                            <Link href={`${base}/member/poin`} className="mt-5 inline-flex h-10 items-center gap-1.5 rounded-full bg-krem px-5 text-[14px] font-semibold text-pri-dk">Lihat riwayat<CaretRight size={16} weight="bold" /></Link>
                        </div>
                    </section>
                ) : (
                    <Kartu className="p-6 text-center">
                        <div className="text-[17px] font-semibold">Anda belum menjadi member</div>
                        <p className="mx-auto mt-1 max-w-[380px] text-[13px] text-mute">Dengan Magic Card Anda mendapat poin di setiap treatment, diskon member, dan treatment gratis di bulan ulang tahun.</p>
                        <Link href={`${base}/member/katalog`} className="mt-4 inline-grid h-11 place-items-center rounded-full bg-pri px-6 text-[14px] font-semibold text-white">Lihat produk</Link>
                    </Kartu>
                )}

                {/* Kartu member + QR untuk kasir */}
                {c.memberId && (
                    <Kartu className="flex items-center justify-between gap-4 p-5">
                        <div className="min-w-0">
                            <div className="text-[12px] font-medium text-mute">Magic Card</div>
                            <div className="mt-1 whitespace-nowrap text-[17px] font-bold">{c.memberId}</div>
                            {c.since && <div className="mt-1 text-[12px] text-mute">Member sejak {tglSaja(c.since)}</div>}
                            <div className="mt-3 text-[12px] text-ink2">Tunjukkan QR ini ke kasir.</div>
                        </div>
                        <div className="shrink-0 rounded-2xl bg-kanvas p-2"><Qr value={c.memberId} size={96} /></div>
                    </Kartu>
                )}
            </div>

            {/* Voucher aktif */}
            <div className="mb-3 mt-7 flex items-center justify-between">
                <h2 className="text-[18px] font-semibold">Voucher aktif</h2>
                <Link href={`${base}/member/voucher`} className="flex items-center gap-1 text-[13px] font-semibold text-pri">Semua<CaretRight size={14} weight="bold" /></Link>
            </div>
            {aktif.length === 0
                ? <Kartu className="px-5 py-8 text-center text-[14px] text-mute">Belum ada voucher aktif.</Kartu>
                : <div className="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
                    {aktif.slice(0, 3).map((v) => <Tiket key={v.code} v={v} onClick={() => router.visit(`${base}/member/voucher#${v.code}`)} />)}
                </div>}

            {ultah && (
                <Kartu className="mt-5 flex gap-4 p-5">
                    <IkonTile className="bg-krem text-pri-dk"><Cake size={24} /></IkonTile>
                    <div className="min-w-0">
                        <div className="text-[16px] font-semibold">Benefit ulang tahun</div>
                        <div className="mt-1 text-[13px] leading-relaxed text-ink2">
                            {!ultah.adaTanggalLahir ? 'Tanggal lahir Anda belum tercatat. Hubungi CS untuk melengkapinya.'
                                : ultah.diklaim ? 'Benefit ulang tahun tahun ini sudah Anda pakai. Sampai jumpa di ulang tahun berikutnya.'
                                    : ultah.berlaku && ultah.sampai ? <>Treatment gratis ulang tahun bisa Anda pakai sampai <b>{tglLokal(ultah.sampai, true)}</b>. Sebutkan ke kasir saat datang.</>
                                        : 'Benefit aktif di bulan ulang tahun Anda.'}
                        </div>
                        {ultah.treatment.length > 0 && <ul className="mt-2 space-y-0.5 text-[13px] text-mute">{ultah.treatment.map((t) => <li key={t.cabang}>{t.cabang}: {t.nama}</li>)}</ul>}
                    </div>
                </Kartu>
            )}

            <div className="mt-5 grid grid-cols-[minmax(0,1fr)] gap-4 lg:grid-cols-2 lg:gap-5">
                <Kartu className="p-5">
                    <div className="mb-1 flex items-center justify-between"><h2 className="text-[16px] font-semibold">Poin terbaru</h2><Link href={`${base}/member/poin`} className="text-[13px] font-semibold text-pri">Semua</Link></div>
                    {riwayatPoin.length === 0 ? <p className="py-6 text-center text-[13px] text-mute">Belum ada riwayat poin.</p> : (
                        <ul className="divide-y divide-garis">
                            {riwayatPoin.slice(0, 4).map((r, i) => (
                                <li key={i} className="flex items-center justify-between gap-3 py-3 text-[14px]">
                                    <div className="min-w-0"><div className="font-medium">{TIPE[r.type] ?? r.type}</div><div className="truncate text-[12px] text-mute">{tglSaja(r.created_at)}</div></div>
                                    <b className={r.points < 0 ? 'text-bad' : 'text-ok'}>{r.points > 0 ? '+' : ''}{num(r.points)}</b>
                                </li>
                            ))}
                        </ul>
                    )}
                </Kartu>

                <Kartu className="p-5">
                    <div className="mb-1 flex items-center justify-between"><h2 className="text-[16px] font-semibold">Pesanan terakhir</h2><Link href={`${base}/member/pesanan`} className="text-[13px] font-semibold text-pri">Semua</Link></div>
                    {pesanan.length === 0 ? <p className="py-6 text-center text-[13px] text-mute">Belum ada pesanan online.</p> : (
                        <ul className="divide-y divide-garis">
                            {pesanan.slice(0, 3).map((p) => (
                                <li key={p.order_no}>
                                    <Link href={`${base}/pesanan/${p.token}`} className="flex items-center gap-3 py-3">
                                        <IkonTile ukuran={40}><Receipt size={20} /></IkonTile>
                                        <div className="min-w-0 flex-1"><div className="truncate text-[14px] font-semibold">{p.order_no}</div><div className="text-[12px] text-mute">{tglSaja(p.created_at)}</div></div>
                                        <div className="text-right"><div className="text-[14px] font-semibold">{rp(p.payable_total).replace('Rp ', 'Rp')}</div><Chip nada={(STATUS[p.status] ?? ['', 'abu'])[1]} className="mt-0.5">{(STATUS[p.status] ?? [p.status])[0]}</Chip></div>
                                    </Link>
                                </li>
                            ))}
                        </ul>
                    )}
                </Kartu>
            </div>
        </Rangka>
    );
}
