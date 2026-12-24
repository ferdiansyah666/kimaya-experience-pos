import { SOSMED } from '@/Components/Brand';
import { Head, Link, useForm, usePage } from '@inertiajs/react';
import { ArrowDown, ArrowUp, Check, Clock, WhatsappLogo, Wallet } from '@phosphor-icons/react';
import { Field, inputCls } from '@/Components/ui';
import { rp, tglSaja } from '@/lib/format';
import { useBase } from '../Layout';
import Rangka, { type Dasar } from './Rangka';
import { Chip, IkonTile, JudulHalaman, Kartu, Kosong, labelMutasi, Paginasi, Pil, Salin, type Halaman } from './ui';

type Status = 'diajukan' | 'aktif' | 'ditolak' | 'ditangguhkan';
type Saldo = { total: number; pending: number; tersedia: number; komisi: number; diajukan: number; dicairkan: number };
type Baris = { id: number; type: 'komisi' | 'batal' | 'cairkan' | 'koreksi'; amount: number; note: string | null; created_at: string; order_no: string | null; item_name: string | null; qty: number | null; payout_status: string | null; bank_name: string | null; norek: string | null; state: string };
type Props = Dasar & {
    min: number; tahan: number;
    anggota: { status: Status; applied_at: string; decision_note: string | null; code: string | null; link: string | null } | null;
    saldo?: Saldo; pesanan?: number; filter?: string; halaman?: Halaman; riwayat?: Baris[];
    voucher?: { name: string; cabang: string; harga: number; diskon: number; komisi: number }[];
};

const LANGKAH = [
    ['Ajukan', 'Isi akun sosial media, lalu tekan Ajukan. Admin memeriksa pengajuanmu.'],
    ['Dapat kode dan link', 'Setelah disetujui, kamu mendapat satu kode referral dan satu link.'],
    ['Bagikan', 'Tiap pesanan lunas lewat kodemu menghasilkan komisi, dan pembelinya dapat diskon.'],
];

const FILTER: [string, string][] = [['semua', 'Semua'], ['pending', 'Pending'], ['tersedia', 'Tersedia'], ['dicairkan', 'Dicairkan'], ['dibatalkan', 'Dibatalkan']];

export default function Circle(props: Props) {
    const { anggota, min, tahan } = props;
    const base = useBase();
    const galat = usePage<{ errors: Record<string, string> }>().props.errors;
    const f = useForm({ instagram: '', tiktok: '', threads: '' });
    const ajukan = (e: React.FormEvent) => { e.preventDefault(); f.post(`${base}/member/circle/ajukan`, { preserveScroll: true }); };
    const tombol = 'inline-flex h-12 items-center justify-center gap-2 rounded-full bg-pri px-7 text-[15px] font-semibold text-white';

    // ---- belum mengajukan, atau pengajuan ditolak
    if (!anggota || anggota.status === 'ditolak') {
        return (
            <Rangka aktif="circle" dasar={props}>
                <Head title="Kimaya KOL" />
                <JudulHalaman judul="Kimaya KOL" sub="Jual voucher Kimaya, dapat komisi." />
                {anggota && (
                    <div role="status" className="mb-4 rounded-3xl bg-warn-tint p-5 text-[14px]">
                        <b>Pengajuan sebelumnya ditolak.</b>
                        {anggota.decision_note && <p className="mt-1">Catatan Admin: {anggota.decision_note}</p>}
                        <p className="mt-1 text-ink2">Kamu boleh mengajukan lagi.</p>
                    </div>
                )}
                <div className="grid grid-cols-1 gap-4 lg:grid-cols-[minmax(0,1.2fr)_minmax(0,1fr)] lg:gap-5">
                    <Kartu className="p-6">
                        <p className="text-[15px] leading-relaxed text-ink2">Bagikan kode atau link kamu. Tiap pesanan lunas lewat kodemu menghasilkan komisi, dan pembeli yang memakai kodemu dapat diskon.</p>
                        <ol className="mt-6 space-y-5">
                            {LANGKAH.map(([a, b], i) => (
                                <li key={a} className="flex gap-4"><span className="grid size-9 shrink-0 place-items-center rounded-full bg-pri-tint text-[15px] font-semibold text-pri">{i + 1}</span><div><h3 className="text-[15px] font-semibold">{a}</h3><p className="mt-0.5 text-[13px] text-mute">{b}</p></div></li>
                            ))}
                        </ol>
                        <form onSubmit={ajukan} className="mt-7 space-y-3 border-t border-garis pt-6">
                            <p className="text-[14px] font-semibold">Akun sosial media kamu</p>
                            <p className="text-[13px] text-mute">Isi username seperti di halaman profil, contoh: sari.kimaya (bukan nama tampilan, tanpa spasi).</p>
                            {SOSMED.map(({ k, label, Ikon }) => (
                                <Field key={k} label={`Username ${label}`} error={f.errors[k]}><div className="relative"><Ikon size={20} className="absolute left-3.5 top-3 text-mute" aria-hidden /><input className={`${inputCls} pl-11`} required autoCapitalize="none" autoComplete="off" placeholder="username" value={f.data[k]} onChange={(e) => f.setData(k, e.target.value)} /></div></Field>
                            ))}
                            <button disabled={f.processing} className={`${tombol} mt-2 disabled:opacity-60`}>{anggota ? 'Ajukan lagi' : 'Ajukan jadi anggota KOL'}</button>
                        </form>
                        {galat.customer && <p role="alert" className="mt-3 text-[13px] text-bad">{galat.customer}</p>}
                    </Kartu>
                    <Kartu className="p-6">
                        <h2 className="text-[16px] font-semibold">Yang perlu kamu tahu</h2>
                        <ul className="mt-4 space-y-3.5">
                            {[tahan ? `Komisi baru bisa dicairkan ${tahan} hari setelah pesanan lunas.` : 'Komisi bisa dicairkan begitu pesanan lunas.', `Minimal pencairan ${rp(min)}. Seluruh saldo tersedia diajukan sekaligus.`, 'Pesanan yang dibatalkan atau di-refund membatalkan komisinya.', 'Kode milikmu sendiri tidak bisa dipakai untuk membeli, saat kamu masuk dengan akunmu.'].map((t) => (
                                <li key={t} className="flex gap-3 text-[14px]"><IkonTile ukuran={28} className="bg-ok-tint text-ok"><Check size={16} /></IkonTile><span>{t}</span></li>
                            ))}
                        </ul>
                    </Kartu>
                </div>
            </Rangka>
        );
    }

    // ---- diajukan: menunggu Admin
    if (anggota.status === 'diajukan') {
        return (
            <Rangka aktif="circle" dasar={props}>
                <Head title="Kimaya KOL" />
                <JudulHalaman judul="Kimaya KOL" />
                <Kartu className="p-6">
                    <Chip nada="warn"><Clock size={14} className="mr-1" />DIAJUKAN</Chip>
                    <h2 className="mt-3 text-[22px] font-semibold">Pengajuan kamu sedang diperiksa</h2>
                    <p className="mt-2 text-[14px] text-mute">Diajukan {tglSaja(anggota.applied_at)}. Setelah Admin menyetujui, kode referral dan link kamu muncul di halaman ini.</p>
                </Kartu>
            </Rangka>
        );
    }

    // ---- aktif dan ditangguhkan: dashboard
    const { saldo, voucher = [], riwayat = [], halaman, filter = 'semua', pesanan = 0 } = props;
    if (!saldo || !halaman) return null;
    const aktif = anggota.status === 'aktif';
    const cukup = saldo.tersedia >= min;
    const persen = Math.max(0, Math.min(100, Math.round((saldo.tersedia / min) * 100)));
    const wa = anggota.code && anggota.link ? `https://wa.me/?text=${encodeURIComponent(`Beli voucher treatment Kimaya pakai kodeku ${anggota.code} dan dapat diskon: ${anggota.link}`)}` : null;

    return (
        <Rangka aktif="circle" dasar={props}>
            <Head title="Kimaya KOL" />
            <div className="flex flex-wrap items-start justify-between gap-3">
                <JudulHalaman judul="Kimaya KOL" sub="Kode, saldo komisi, dan riwayat penjualanmu." />
                <Chip nada={aktif ? 'ok' : 'warn'}>{aktif ? 'AKTIF' : 'DITANGGUHKAN'}</Chip>
            </div>

            {!aktif && (
                <div role="status" className="mb-4 rounded-3xl bg-warn-tint p-5 text-[14px]">
                    <b>Keanggotaanmu sedang ditangguhkan.</b>
                    {anggota.decision_note && <p className="mt-1">Catatan Admin: {anggota.decision_note}</p>}
                    <p className="mt-1 text-ink2">Kodemu tidak berlaku, tidak ada komisi baru, dan pencairan tidak bisa diajukan. Saldo yang sudah tercatat tetap tersimpan. Hubungi CS untuk bertanya.</p>
                </div>
            )}

            <div className="grid grid-cols-1 gap-4 lg:grid-cols-[minmax(0,1.2fr)_minmax(0,1fr)] lg:gap-5">
                {aktif && anggota.code && (
                    <Kartu className="space-y-5 p-6">
                        <h2 className="text-[16px] font-semibold">Kode dan link kamu</h2>
                        <div>
                            <p className="mb-1.5 text-[13px] font-medium">Kode referral</p>
                            <div className="flex items-center justify-between gap-3 rounded-2xl bg-lembut px-4 py-3"><code className="text-[20px] font-bold tracking-[0.06em]">{anggota.code}</code><Salin teks={anggota.code} bentuk="pil" /></div>
                        </div>
                        <div>
                            <p className="mb-1.5 text-[13px] font-medium">Link</p>
                            <div className="flex items-center justify-between gap-3 rounded-2xl bg-lembut px-4 py-3"><code className="min-w-0 truncate text-[13px]">{anggota.link}</code><Salin teks={anggota.link ?? ''} bentuk="ikon" /></div>
                        </div>
                        {wa && <a href={wa} target="_blank" rel="noreferrer" className={`${tombol} w-full`}><WhatsappLogo size={22} weight="fill" />Bagikan lewat WhatsApp</a>}
                    </Kartu>
                )}

                <section className="relative overflow-hidden rounded-3xl bg-pri-dk p-6 text-white">
                    <span className="absolute -right-12 -top-12 size-[170px] rounded-full bg-white/5" />
                    <div className="relative">
                        <p className="text-[13px] text-white/70">Saldo komisi tersedia</p>
                        <p className="mt-1 text-[38px] font-bold leading-none">{rp(saldo.tersedia)}</p>
                        <dl className="mt-5 grid grid-cols-3 gap-3 text-[12px]">
                            {[['Pending', saldo.pending], ['Diajukan', saldo.diajukan], ['Sudah dicairkan', saldo.dicairkan]].map(([k, v]) => <div key={k as string}><dt className="text-white/70">{k}</dt><dd className="mt-0.5 text-[14px] font-semibold">{rp(v as number)}</dd></div>)}
                        </dl>
                        <div className="mt-5 h-2 overflow-hidden rounded-full bg-white/15" role="img" aria-label={`${persen}% dari minimal pencairan`}><div className="h-full rounded-full bg-krem" style={{ width: `${persen}%` }} /></div>
                        <p className="mt-3 text-[13px] text-white/80">
                            {saldo.tersedia < 0 ? `Saldo minus karena komisi dibatalkan setelah dicairkan. Otomatis terpotong dari komisi berikutnya.`
                                : cukup ? `Minimal pencairan ${rp(min)} tercapai.` : `Kurang ${rp(min - saldo.tersedia)} lagi untuk mencapai minimal pencairan ${rp(min)}.`}
                            {' '}{tahan ? `Komisi tersedia ${tahan} hari setelah pesanan lunas.` : 'Komisi tersedia begitu pesanan lunas.'}
                        </p>
                        {aktif && (cukup && saldo.diajukan === 0
                            ? <Link href={`${base}/member/circle/pencairan`} className="mt-5 inline-flex h-11 items-center rounded-full bg-krem px-6 text-[14px] font-semibold text-pri-dk">Ajukan pencairan</Link>
                            : saldo.diajukan > 0 ? <Link href={`${base}/member/circle/pencairan`} className="mt-5 inline-flex h-11 items-center rounded-full bg-krem px-6 text-[14px] font-semibold text-pri-dk">Lihat pencairan yang diproses</Link>
                                : <span className="mt-5 inline-flex h-11 items-center rounded-full bg-white/15 px-6 text-[14px] font-semibold text-white/60">Ajukan pencairan</span>)}
                    </div>
                </section>
            </div>

            <div className="mt-4 grid grid-cols-2 gap-4 lg:gap-5">
                <Kartu className="p-5"><p className="text-[13px] text-mute">Pesanan lewat kodemu</p><p className="mt-1 whitespace-nowrap text-[20px] font-semibold sm:text-[26px]">{pesanan}</p></Kartu>
                <Kartu className="p-5"><p className="text-[13px] text-mute">Total komisi</p><p className="mt-1 whitespace-nowrap text-[20px] font-semibold sm:text-[26px]">{rp(saldo.komisi)}</p></Kartu>
            </div>

            {aktif && (
                <Kartu className="mt-4 p-5 lg:p-6">
                    <h2 className="text-[16px] font-semibold">Voucher yang bisa kamu jual</h2>
                    <p className="mt-0.5 text-[13px] text-mute">Diskon pembeli berlaku saat kodemu dipakai. Komisi dihitung dari harga setelah diskon.</p>
                    {voucher.length === 0 ? <p className="py-8 text-center text-[14px] text-mute">Belum ada voucher yang ikut KOL.</p> : (
                        <ul className="mt-3 divide-y divide-garis">
                            {voucher.map((v, i) => (
                                <li key={i} className="grid grid-cols-2 gap-x-4 gap-y-1 py-3.5 text-[14px] lg:grid-cols-[minmax(0,2fr)_1fr_1fr_1fr] lg:items-center">
                                    <div className="col-span-2 min-w-0 lg:col-span-1"><b className="block truncate">{v.name}</b><span className="text-[12px] text-mute">{v.cabang}</span></div>
                                    <span><span className="block text-[11px] text-mute lg:hidden">Harga</span>{rp(v.harga)}</span>
                                    <span><span className="block text-[11px] text-mute lg:hidden">Diskon pembeli</span>{rp(v.diskon)}</span>
                                    <span className="font-semibold text-pri"><span className="block text-[11px] font-normal text-mute lg:hidden">Komisi kamu</span>{rp(v.komisi)}</span>
                                </li>
                            ))}
                        </ul>
                    )}
                </Kartu>
            )}

            <h2 className="mb-3 mt-6 text-[18px] font-semibold">Riwayat komisi</h2>
            <div className="mb-3 flex gap-2 overflow-x-auto pb-1">
                {FILTER.map(([k, l]) => <Pil key={k} aktif={filter === k} href={`${base}/member/circle${k === 'semua' ? '' : `?f=${k}`}`}>{l}</Pil>)}
            </div>
            {riwayat.length === 0 ? <Kosong>Belum ada riwayat{filter !== 'semua' ? ' untuk filter ini' : ''}.</Kosong> : (
                <Kartu>
                    <ul className="divide-y divide-garis">
                        {riwayat.map((r) => {
                            const [label, nada] = labelMutasi(r);
                            const masuk = r.amount > 0;
                            const judul = r.type === 'komisi' ? `Komisi ${r.order_no ?? ''}` : r.type === 'batal' ? `Batal ${r.order_no ?? ''}` : r.type === 'cairkan' ? 'Pencairan' : 'Koreksi';
                            const sub = r.type === 'komisi' ? `${r.qty} x ${r.item_name}` : r.type === 'batal' ? (r.note ?? 'Pesanan dibatalkan') : r.type === 'cairkan' ? `${r.bank_name} ****${r.norek}` : (r.note ?? 'Penyesuaian saldo');
                            return (
                                <li key={r.id} className="flex items-center gap-3.5 px-5 py-4">
                                    <IkonTile ukuran={40} className={masuk ? 'bg-ok-tint text-ok' : 'bg-bad-tint text-bad'}>{r.type === 'cairkan' ? <Wallet size={20} /> : masuk ? <ArrowUp size={20} /> : <ArrowDown size={20} />}</IkonTile>
                                    <div className="min-w-0 flex-1"><p className="break-words text-[14px] font-semibold">{judul}</p><p className="truncate text-[12px] text-mute">{sub} | {tglSaja(r.created_at)}</p></div>
                                    <div className="flex flex-col items-end gap-1"><b className={`text-[14px] ${masuk ? 'text-ok' : 'text-bad'}`}>{masuk ? '+' : ''}{rp(r.amount)}</b><Chip nada={nada}>{label}</Chip></div>
                                </li>
                            );
                        })}
                    </ul>
                    <Paginasi h={halaman} satuan="riwayat" />
                </Kartu>
            )}
        </Rangka>
    );
}
