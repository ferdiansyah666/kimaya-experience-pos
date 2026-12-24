import { useState } from 'react';
import { WaIcon } from '@/Components/Brand';
import { Modal } from '@/Components/ui';
import { Head, Link, router } from '@inertiajs/react';
import { CaretRight, Receipt } from '@phosphor-icons/react';
import Qr from '@/Components/Qr';
import { num, rp, tglLokal, tglSaja } from '@/lib/format';
import HubungiCs, { HubungiAdmin } from '../HubungiCs';
import { GRID_VOUCHER } from '../KartuVoucher';
import { useBase } from '../Layout';
import type { DataKatalog } from '../DaftarVoucher';
import BerandaHp, { Pembuka } from './BerandaHp';
import Rangka, { type Dasar } from './Rangka';
import { Chip, IkonTile, Kartu, TiketSaya, type Voucher } from './ui';

type Props = Dasar & {
    pembuka: boolean;
    katalog: DataKatalog | null;
    poin: { aktif: boolean; saldo: number; step: number; nilai: number; bisaDitukar: number; kurang: number; perAmount: number; minTransaksi: number };
    magic: { harga: number; diskon: number; ultah: boolean; poin: boolean } | null;
    riwayatPoin: { type: string; points: number; note: string | null; created_at: string }[];
    voucher: Voucher[];
    ultah: { berlaku: boolean; sampai: string | null; treatment: { cabang: string; nama: string }[]; outlet: number; diklaim: boolean; adaTanggalLahir: boolean };
    pesanan: { order_no: string; status: string; payable_total: number; token: string; created_at: string }[];
};

export const TIPE: Record<string, string> = { earn: 'Poin dari transaksi', redeem: 'Penukaran poin', void: 'Pembatalan transaksi', adjust: 'Penyesuaian oleh CS', migration: 'Poin awal' };
export const STATUS: Record<string, [string, 'ok' | 'warn' | 'bad' | 'abu' | 'pri']> = {
    unpaid: ['Menunggu pembayaran', 'warn'], paid: ['Diproses', 'pri'], completed: ['Selesai', 'ok'], expired: ['Kedaluwarsa', 'abu'],
    review: ['Dicek CS', 'warn'], cancelled: ['Dibatalkan', 'bad'], refunded: ['Di-refund', 'abu'],
};

// Beranda member: semua datanya dibaca dari customer yang sama dengan POS, jadi poin dan voucher dari kasir langsung muncul di sini.
export default function Beranda(props: Props) {
    const { c, poin, magic, riwayatPoin, voucher, ultah, pesanan } = props;
    const base = useBase();
    const [qr, setQr] = useState(false);
    const [join, setJoin] = useState(false);
    const [kado, setKado] = useState(false);
    const aktif = voucher.filter((v) => v.state === 'aktif');

    // Kartu paling atas: bagian coklat berisi poin, strip putih di bawahnya berisi Member ID dan QR (diketuk membuka popup). Belum member: ajakan singkat, tombolnya membuka popup benefit.
    // Koin 3D di public/images/3d dirender sendiri memakai warna dan logo Kimaya.
    const kartu = (
        <section className="overflow-hidden rounded-[20px] bg-white">
            <div className="relative flex min-h-[176px] flex-col overflow-hidden rounded-[20px] bg-[linear-gradient(105deg,#21140E_10%,#3A2419_50%,#7A5640)] p-6 text-white lg:min-h-[220px] lg:p-8">
                <img src="/images/3d/koin.webp" alt="" width={271} height={288} className="absolute -right-6 top-5 w-[140px] max-w-none drop-shadow-[0_12px_14px_rgb(0_0_0/.35)] lg:right-8 lg:w-[190px]" />
                {c.memberId ? (
                    <>
                        <p className="relative text-[14px]">Poin Anda</p>
                        <p className="relative text-[40px] font-semibold leading-tight tabular-nums lg:text-[52px]">{num(poin.saldo)}</p>
                        <Link href={`${base}/member/poin`} className="relative -mb-2 mt-auto inline-flex h-10 w-fit items-center gap-1 text-[14px] font-medium text-krem">Lihat riwayat<CaretRight size={16} weight="bold" aria-hidden /></Link>
                    </>
                ) : (
                    <>
                        <h2 className="relative mb-6 w-[62%] text-[20px] font-semibold leading-[1.3] lg:w-1/2 lg:text-[30px]">Jadi member, lebih hemat tiap treatment</h2>
                        <button type="button" onClick={() => setJoin(true)} className="relative mt-auto inline-flex h-10 w-fit items-center rounded-full bg-krem px-5 text-[14px] font-semibold text-pri-dk">Join Member</button>
                    </>
                )}
            </div>
            {c.memberId && (
                <button type="button" onClick={() => setQr(true)} aria-label={`Tampilkan QR Member ID ${c.memberId}`} className="flex w-full items-center justify-between gap-3 px-6 py-3.5 text-left lg:px-8">
                    <span className="min-w-0"><span className="block text-[12px] text-ink2">Member ID</span><span className="block whitespace-nowrap text-[17px] font-semibold">{c.memberId}</span></span>
                    <Qr value={c.memberId} size={44} className="shrink-0" />
                </button>
            )}
        </section>
    );

    // Banner ulang tahun: tepat di bawah kartu member saat berlaku, atau sebagai ajakan bagi yang belum member; selain itu di bawah voucher.
    // Belum member dan tidak ada cabang yang mengatur hadiahnya: tidak ditampilkan.
    const ajakan = !c.memberId;
    const ultahAktif = ajakan || (ultah.berlaku && !ultah.diklaim);
    const ulangTahun = (!ajakan || ultah.treatment.length > 0) && (
        <button type="button" onClick={() => setKado(true)} className="relative mt-4 flex min-h-[132px] w-full flex-col overflow-hidden rounded-[20px] bg-[linear-gradient(105deg,#F3E4D2_20%,#DDBB97)] p-5 text-left text-pri-dk lg:min-h-[150px] lg:px-8 lg:py-6">
            <img src="/images/3d/kado.webp" alt="" className="absolute -right-1 top-1/2 w-[112px] max-w-none -translate-y-1/2 lg:right-10 lg:w-[124px]" />
            <span className="relative mb-4 block w-[64%] text-[18px] font-semibold leading-[1.3] lg:text-[24px]">{ultahAktif ? 'Ada treatment gratis untuk ulang tahunmu' : 'Benefit ulang tahun'}</span>
            <span className="relative mt-auto inline-flex h-9 items-center self-start rounded-full bg-pri-dk px-4 text-[13px] font-semibold text-white">{ultahAktif ? 'Lihat hadiah' : 'Lihat detail'}</span>
        </button>
    );
    const atas = <div>{kartu}{ultahAktif && ulangTahun}</div>;

    return (
        <Rangka aktif="beranda" dasar={props}>
            <Head title="Member" />
            {props.pembuka && <Pembuka />}
            {kado && (
                <Modal title="Benefit ulang tahun" onClose={() => setKado(false)}>
                    <p className="text-[15px] leading-relaxed text-ink2">
                        {ajakan ? <><b className="text-ink">Berlaku untuk member Kimaya Experience.</b> Jadi member dan dapatkan treatment gratis di ulang tahunmu.</>
                            : !ultah.adaTanggalLahir ? <>Tanggal lahirmu belum tercatat. <HubungiAdmin teks={`Halo Kimaya, saya ${c.name}, mau melengkapi tanggal lahir di akun member saya.`} className="font-semibold text-pri underline underline-offset-2">Hubungi admin</HubungiAdmin> untuk melengkapinya.</>
                            : ultah.diklaim ? 'Benefit ulang tahun tahun ini sudah kamu pakai. Sampai jumpa di ulang tahun berikutnya.'
                                : ultah.berlaku && ultah.sampai ? <>Treatment gratis ulang tahun bisa kamu pakai sampai <b className="text-ink">{tglLokal(ultah.sampai, true)}</b>. Sebutkan ke kasir saat datang.</>
                                    : 'Benefit aktif di bulan ulang tahunmu.'}
                    </p>
                    {ultah.treatment.length > 0 && (
                        <ul className="mt-4 divide-y divide-garis border-t border-garis">
                            {[...new Set(ultah.treatment.map((t) => t.nama))].map((nama) => {
                                const cabang = ultah.treatment.filter((t) => t.nama === nama).map((t) => t.cabang);
                                return <li key={nama} className="py-3"><div className="text-[15px] font-semibold">{nama}</div><div className="mt-0.5 text-[13px] leading-relaxed text-ink2">{cabang.length >= ultah.outlet ? 'Berlaku di semua cabang Kimaya' : `Berlaku di ${cabang.join(', ')}`}</div></li>;
                            })}
                        </ul>
                    )}
                    {ajakan && <button type="button" onClick={() => { setKado(false); setJoin(true); }} className="mt-4 flex h-12 w-full items-center justify-center rounded-full bg-pri text-[15px] font-semibold text-white">Join Member</button>}
                </Modal>
            )}
            {join && magic && (
                <Modal title="Benefit Magic Card" sub={magic.harga > 0 ? `Cukup ${rp(magic.harga).replace('Rp ', 'Rp')} untuk jadi member.` : undefined} onClose={() => setJoin(false)}>
                    <ul className="space-y-4">
                        {([
                            magic.diskon > 0 && ['diskon', `Diskon ${magic.diskon}%`, 'Untuk treatment pilihan di cabang Kimaya.'],
                            magic.ultah && ['kado', 'Treatment gratis', 'Hadiah di bulan ulang tahun Anda.'],
                            magic.poin && ['koin', 'Poin tiap treatment', `Dapat 1 poin per ${rp(poin.perAmount).replace('Rp ', 'Rp')}. Tukar ${poin.step} poin jadi potongan ${rp(poin.nilai).replace('Rp ', 'Rp')}.`],
                        ].filter(Boolean) as string[][]).map(([ikon, judul, isi]) => (
                            <li key={ikon} className="flex items-center gap-4">
                                <img src={`/images/3d/${ikon}.webp`} alt="" className="size-14 shrink-0 object-contain" />
                                <span><b className="block text-[16px] font-semibold">{judul}</b><span className="block text-[14px] leading-snug text-ink2">{isi}</span></span>
                            </li>
                        ))}
                    </ul>
                    <HubungiCs teks={`Halo Kimaya, saya ${c.name}, mau daftar Magic Card.`} className="mt-6 flex h-12 w-full items-center justify-center gap-2 rounded-full bg-pri text-[15px] font-semibold text-white"><WaIcon size={20} />Hubungi CS</HubungiCs>
                </Modal>
            )}
            {qr && c.memberId && (
                <Modal title="QR Member" sub="Tunjukkan QR ini ke kasir." onClose={() => setQr(false)}>
                    <div className="flex flex-col items-center gap-4 pb-2 text-center">
                        <Qr value={c.memberId} size={220} />
                        <div><b className="block text-[20px]">{c.memberId}</b>{c.since && <span className="text-[13px] text-ink2">Member sejak {tglSaja(c.since)}</span>}</div>
                    </div>
                </Modal>
            )}
            {props.katalog && <div className="mb-7 lg:hidden"><BerandaHp nama={c.name} kartu={atas} {...props.katalog} /></div>}
            <div className={`mb-5 lg:mb-6 ${props.katalog ? 'hidden lg:block' : ''}`}>
                <div className="text-[13px] text-mute">Selamat datang kembali</div>
                <h1 className="text-[24px] font-semibold leading-tight lg:text-[28px]">{c.name}</h1>
            </div>

            <div className={props.katalog ? 'hidden lg:block' : ''}>{atas}</div>

            {/* Voucher aktif */}
            <div className="mb-3 mt-7 flex items-center justify-between">
                <h2 className="text-[18px] font-semibold">Voucher aktif</h2>
                <Link href={`${base}/member/voucher`} className="flex items-center gap-1 text-[13px] font-semibold text-pri">Semua<CaretRight size={14} weight="bold" /></Link>
            </div>
            {aktif.length === 0
                ? <Kartu className="px-5 py-8 text-center text-[14px] text-mute">Belum ada voucher aktif.</Kartu>
                : <div className={GRID_VOUCHER}>
                    {aktif.slice(0, 3).map((v) => <TiketSaya key={v.code} v={v} onClick={() => router.visit(`${base}/member/voucher#${v.code}`)} />)}
                </div>}

            {!ultahAktif && ulangTahun}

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
