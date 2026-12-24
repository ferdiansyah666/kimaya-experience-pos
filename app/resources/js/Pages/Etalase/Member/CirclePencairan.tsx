import { BankLogo } from '@/Components/Brand';
import { Head, Link, useForm } from '@inertiajs/react';
import { Check, Wallet } from '@phosphor-icons/react';
import { Field, inputCls } from '@/Components/ui';
import { rp, tglSaja } from '@/lib/format';
import { useBase } from '../Layout';
import Rangka, { type Dasar } from './Rangka';
import { Chip, IkonTile, JudulHalaman, Kartu, labelMutasi } from './ui';

type Props = Dasar & {
    min: number; tahan: number;
    saldo: { tersedia: number; pending: number; diajukan: number; dicairkan: number };
    rekening: { bank_name: string | null; account_number: string | null; account_name: string | null };
    terbuka: boolean;
    riwayat: { amount: number; status: string; requested_at: string; bank_name: string; norek: string; decision_note: string | null; reference: string | null }[];
};

// Bank yang umum dipakai; kolom tetap bisa diisi bebas.
const BANK = ['BCA', 'BRI', 'BNI', 'Mandiri', 'BSI', 'CIMB Niaga', 'Permata', 'Danamon', 'BTN', 'Jago', 'SeaBank', 'Jenius (BTPN)'];

// Pencairan: seluruh saldo tersedia diajukan sekaligus; Admin mentransfer manual. Syarat dicek lagi di server (Support\Circle::ajukanPencairan).
export default function CirclePencairan(props: Props) {
    const { saldo, min, tahan, rekening, terbuka, riwayat } = props;
    const base = useBase();
    const f = useForm({ bank_name: rekening.bank_name ?? '', account_number: rekening.account_number ?? '', account_name: rekening.account_name ?? '' });
    const cukup = saldo.tersedia >= min;
    const bisa = cukup && !terbuka;
    const syarat: [boolean, string][] = [[cukup, `Saldo tersedia mencapai minimal ${rp(min)}`], [!terbuka, 'Tidak ada pencairan lain yang sedang diproses']];
    const err = f.errors as Record<string, string>;

    return (
        <Rangka aktif="circle" dasar={props}>
            <Head title="Ajukan pencairan" />
            <Link href={`${base}/member/circle`} className="mb-2 inline-block text-[13px] text-mute hover:text-pri">&larr; Kimaya KOL</Link>
            <JudulHalaman judul="Ajukan pencairan" sub="Admin mentransfer manual ke rekeningmu, jumlahnya sama dengan saldo yang diajukan." />
            <div className="grid items-start gap-4 lg:grid-cols-[minmax(0,1fr)_minmax(0,1.2fr)] lg:gap-5">
                <Kartu className="space-y-4 p-6">
                    <p className="text-[13px] text-mute">Saldo tersedia</p>
                    <p className="-mt-3 text-[36px] font-bold leading-tight">{rp(saldo.tersedia)}</p>
                    <ul className="space-y-3">
                        {syarat.map(([ok, t]) => (
                            <li key={t} className="flex items-center gap-3 text-[14px]"><IkonTile ukuran={28} className={ok ? 'bg-ok-tint text-ok' : 'bg-lembut text-mute'}><Check size={16} /></IkonTile>{t}</li>
                        ))}
                    </ul>
                    <p className="text-[12px] text-mute">{tahan ? `Komisi tersedia ${tahan} hari setelah pesanan lunas.` : 'Komisi tersedia begitu pesanan lunas.'} Pajak komisi tidak dihitung di sistem.</p>
                </Kartu>

                <form onSubmit={(e) => { e.preventDefault(); f.post(`${base}/member/circle/pencairan`); }} className="space-y-4 rounded-3xl bg-white p-6">
                    <h2 className="text-[16px] font-semibold">Rekening tujuan</h2>
                    <Field label="Bank" error={err.bank_name}><input className={inputCls} list="bank-umum" value={f.data.bank_name} onChange={(e) => f.setData('bank_name', e.target.value)} autoComplete="off" /></Field>
                    <datalist id="bank-umum">{BANK.map((b) => <option key={b} value={b} />)}</datalist>
                    {f.data.bank_name && <BankLogo bank={f.data.bank_name} />}
                    <Field label="Nomor rekening" error={err.account_number}><input className={inputCls} inputMode="numeric" placeholder="1234567890" value={f.data.account_number} onChange={(e) => f.setData('account_number', e.target.value)} autoComplete="off" /></Field>
                    <Field label="Nama pemilik rekening" error={err.account_name}><input className={inputCls} placeholder="Sesuai buku tabungan" value={f.data.account_name} onChange={(e) => f.setData('account_name', e.target.value)} autoComplete="off" /></Field>
                    {err.payout && <div role="alert" className="rounded-xl bg-bad-tint px-4 py-2 text-[13px] text-bad">{err.payout}</div>}
                    <p className="text-[12px] text-mute">Jumlah yang diajukan adalah seluruh saldo tersedia{bisa ? `, ${rp(saldo.tersedia)}` : ''}.</p>
                    <button disabled={!bisa || f.processing} className="h-12 w-full rounded-full bg-pri text-[15px] font-semibold text-white disabled:bg-garis disabled:text-mute">Ajukan pencairan</button>
                </form>
            </div>

            <Kartu className="mt-4 p-5 lg:p-6">
                <h2 className="text-[16px] font-semibold">Riwayat pencairan</h2>
                {riwayat.length === 0 ? <p className="py-8 text-center text-[14px] text-mute">Belum ada pencairan.</p> : (
                    <ul className="mt-2 divide-y divide-garis">
                        {riwayat.map((r, i) => {
                            const [label, nada] = labelMutasi({ type: 'cairkan', state: 'dicairkan', payout_status: r.status });
                            return (
                                <li key={i} className="flex items-start gap-3.5 py-4">
                                    <IkonTile ukuran={40}><Wallet size={20} /></IkonTile>
                                    <div className="min-w-0 flex-1">
                                        <p className="text-[15px] font-semibold">{rp(r.amount)}</p>
                                        <p className="text-[12px] text-mute">{tglSaja(r.requested_at)} | <BankLogo bank={r.bank_name} /> ****{r.norek}</p>
                                        {r.decision_note && <p className="mt-1 text-[13px] text-bad">Alasan: {r.decision_note}</p>}
                                        {r.reference && <p className="mt-1 text-[12px] text-mute">Referensi transfer: {r.reference}</p>}
                                    </div>
                                    <Chip nada={nada}>{label}</Chip>
                                </li>
                            );
                        })}
                    </ul>
                )}
            </Kartu>
        </Rangka>
    );
}
