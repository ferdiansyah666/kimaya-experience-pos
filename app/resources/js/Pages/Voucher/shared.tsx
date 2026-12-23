import { Link, router, usePage } from '@inertiajs/react';
import { useEffect, useState, type ReactNode } from 'react';
import { InputHp } from '@/Components/InputHp';
import Qr from '@/Components/Qr';
import { Badge, Btn, Field, InputRp, inputCls, Modal } from '@/Components/ui';
import AppLayout from '@/Layouts/AppLayout';
import { rp } from '@/lib/format';
import type { SharedProps } from '@/types';

export type State = 'active' | 'used' | 'expired' | 'cancelled';
export const STATE: Record<State, [string, 'green' | 'blue' | 'grey' | 'red']> = { active: ['Aktif', 'green'], used: ['Terpakai', 'blue'], expired: ['Kedaluwarsa', 'grey'], cancelled: ['Dibatalkan', 'red'] };
export const TIPE = { nominal: ['Nominal', 'blue'], percent: ['Persen', 'gold'], free_treatment: ['Gratis treatment', 'green'], gift: ['Gift', 'purple'] } as const;
export type Tipe = keyof typeof TIPE;
// Cara customer mendapat voucher: [label, warna, penjelasan di form]
export const JENIS = {
    sold: ['Dijual', 'blue', 'Customer membeli di kasir, online, atau keduanya. Kode terbit setelah dibayar.'],
    link: ['Promo tautan', 'purple', 'Dibagikan gratis lewat link. Siapa pun yang punya link bisa klaim, satu nomor HP satu kode.'],
    personal: ['Untuk 1 customer', 'green', 'Admin menerbitkan kode gratis lewat tombol Terbitkan gratis, misalnya untuk kompensasi atau hadiah.'],
    compliment: ['E-Gift Compliment', 'gold', 'CS atau Admin memberikannya dari halaman Penerima atau halaman Customer. Alasan wajib diisi.'],
} as const;
export type Jenis = keyof typeof JENIS;
export type Aktif = { id: number; name: string; type: Tipe; min_amount: number | null; max_amount: number | null };
// E-Gift Compliment: voucher gratis untuk customer, isinya saldo (gift) atau 1x treatment; label menggantikan tipe dasarnya
export const tipeBadge = (type: Tipe, compliment?: boolean) => <Badge tone={compliment ? 'gold' : TIPE[type][1]}>{compliment ? 'E-Gift Compliment' : TIPE[type][0]}</Badge>;

// "Rp 200.000", "20%, maks Rp 100.000" atau "-" untuk gratis treatment
export const nilaiTeks = (type: Tipe, value: number | null, maks: number | null) => (type === 'nominal' ? rp(Number(value)) : type === 'percent' ? `${value}%${maks ? `, maks ${rp(Number(maks))}` : ''}` : '-');

// Judul + tab Template / Kode voucher / Cek voucher. CS hanya melihat Cek voucher.
export function VoucherLayout({ sub, action, children }: { sub: string; action?: ReactNode; children: ReactNode }) {
    const { can } = usePage<SharedProps>().props;
    const path = usePage().url.split('?')[0];
    const tabs = [...(can.voucherLihat ? [['/voucher/template', 'Template'], ['/voucher/kode', 'Kode voucher']] : []), ['/voucher/cek', 'Cek voucher']];

    return (
        <AppLayout title="Voucher" subtitle={sub} action={action}>
            <div className="mb-5 inline-flex rounded-full bg-white p-1 max-w-full overflow-x-auto *:shrink-0 *:whitespace-nowrap">
                {tabs.map(([href, label]) => <Link key={href} href={href} className={`rounded-full px-6 py-2 text-[14px] ${path === href ? 'bg-pri font-semibold text-white' : 'font-medium text-[#5F5F5F]'}`}>{label}</Link>)}
            </div>
            {children}
        </AppLayout>
    );
}

// Tombol "Terbitkan gratis" + modalnya (dipakai di tab Template dan Kode voucher)
export function TerbitGratis({ aktif }: { aktif: Aktif[] }) {
    const { errors } = usePage<SharedProps>().props;
    const [buka, setBuka] = useState(false);
    const [f, setF] = useState({ template_id: '', qty: '1', recipient_name: '', recipient_phone: '', reason: '', amount: '' });
    const gift = aktif.find((t) => String(t.id) === f.template_id && t.type === 'gift');
    const tetap = !!gift && gift.min_amount === gift.max_amount;   // nominal tetap: tanpa isian nominal   // gift: isi nominal, tanpa alasan
    const set = (k: keyof typeof f) => (e: React.ChangeEvent<HTMLInputElement | HTMLSelectElement | HTMLTextAreaElement>) => setF({ ...f, [k]: e.target.value });

    return (
        <>
            <button onClick={() => setBuka(true)} className="h-12 rounded-full border-[1.5px] border-pri bg-white px-7 text-[14px] font-semibold text-pri">Terbitkan gratis</button>
            {buka && (
                <Modal title="Terbitkan voucher gratis" sub="Untuk promo, kompensasi, atau kolaborasi. Satu atau banyak kode sekaligus." onClose={() => setBuka(false)}>
                    <div className="space-y-3">
                        <Field label="Template voucher" error={errors.template_id}>
                            <select value={f.template_id} onChange={set('template_id')} className={inputCls}><option value="">Pilih template</option>{aktif.map((t) => <option key={t.id} value={t.id}>{t.name}</option>)}</select>
                        </Field>
                        <div className="grid grid-cols-[120px_1fr] gap-3">
                            <Field label="Jumlah kode" error={errors.qty}><input type="number" min={1} max={100} value={f.qty} onChange={set('qty')} className={inputCls} /></Field>
                            {gift && tetap
                                ? <Field label="Nominal per kode"><div className="flex h-11 items-center text-[14px] font-semibold">{rp(Number(gift.min_amount))}</div></Field>
                                : gift
                                ? <Field label="Nominal per kode" error={errors.amount} hint={`${rp(Number(gift.min_amount))} - ${rp(Number(gift.max_amount))}`}><InputRp value={f.amount} onChange={(v) => setF({ ...f, amount: v })} /></Field>
                                : <Field label="Alasan (wajib)" error={errors.reason}><input value={f.reason} onChange={set('reason')} placeholder="mis. Kompensasi keterlambatan" className={inputCls} /></Field>}
                        </div>
                        <div className="grid grid-cols-2 gap-3">
                            <Field label="Nama penerima (opsional)" error={errors.recipient_name}><input value={f.recipient_name} onChange={set('recipient_name')} className={inputCls} /></Field>
                            <Field label="No. HP penerima (opsional)" error={errors.recipient_phone} hint="untuk Kirim WA"><InputHp value={f.recipient_phone} onChange={(v) => setF({ ...f, recipient_phone: v })} /></Field>
                        </div>
                    </div>
                    <div className="mt-5 grid grid-cols-2 gap-3">
                        <Btn tone="line" onClick={() => setBuka(false)}>Batal</Btn>
                        <Btn disabled={!f.template_id || (gift ? !tetap && !f.amount : !f.reason.trim())} onClick={() => router.post('/voucher/terbitkan', gift ? { ...f, reason: '', ...(tetap ? { amount: '' } : {}) } : { ...f, amount: '' })}>Terbitkan</Btn>
                    </div>
                </Modal>
            )}
        </>
    );
}

export const Kpi = ({ label, value, sub, tint, children }: { label: string; value: string; sub: string; tint: string; children: ReactNode }) => (
    <div className="flex items-center gap-4 rounded-3xl bg-white p-5">
        <span className={`grid size-12 shrink-0 place-items-center rounded-full text-[16px] font-semibold text-white ${tint}`}>{children}</span>
        <div><div className="text-[13px] text-[#5F5F5F]">{label}</div><div className="text-[22px] font-semibold leading-tight">{value}</div><div className="text-[11px] text-[#8C8C8C]">{sub}</div></div>
    </div>
);

export const StateBadge = ({ state }: { state: State }) => <Badge tone={STATE[state][1]}>{STATE[state][0]}</Badge>;

// Hasil memberi E-Gift Compliment (flash dari POST /customer/{id}/compliment): kode, QR, Kirim WA.
// Dipakai halaman Customer dan halaman Penerima template.
export type HasilBaru = { code: string; name: string; berlaku: string; nominal: number | null; wa: string | null };
export function HasilCompliment({ hasil, untuk }: { hasil: HasilBaru | null; untuk?: string }) {
    const [baru, setBaru] = useState(hasil);
    useEffect(() => setBaru(hasil), [hasil]);
    if (!baru) return null;

    return (
        <Modal title="Compliment diberikan" sub={untuk ? `${baru.name} untuk ${untuk}` : baru.name} onClose={() => setBaru(null)}>
            <div className="flex flex-col items-center gap-2 rounded-2xl bg-[#F8F8F8] p-5 text-center">
                <Qr value={baru.code} size={140} />
                <div className="mt-1 font-mono text-[22px] font-bold tracking-wider">{baru.code}</div>
                <div className="text-[13px] text-[#5F5F5F]">{baru.nominal !== null && `Saldo ${rp(baru.nominal)} · `}berlaku s/d {baru.berlaku}</div>
            </div>
            <p className="mt-3 text-[12px] text-[#8C8C8C]">Voucher sudah masuk ke daftar voucher customer dan aplikasi member.</p>
            <div className="mt-4 grid grid-cols-2 gap-3">
                <Btn tone="line" onClick={() => setBaru(null)}>Tutup</Btn>
                {baru.wa ? <a href={baru.wa} target="_blank" rel="noreferrer" className="grid h-11 place-items-center rounded-full bg-[#2EAE74] text-[14px] font-semibold text-white">Kirim WA</a> : <Btn disabled>Nomor HP kosong</Btn>}
            </div>
        </Modal>
    );
}
