import { router, usePage } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import Qr from '@/Components/Qr';
import Struk from '@/Components/Struk';
import { InputRp, Badge, Btn, Field, inputCls, Modal, Th, zebra } from '@/Components/ui';
import AppLayout from '@/Layouts/AppLayout';
import { jamWib } from '@/Pages/Kasir/shared';
import { StateBadge, type State } from '@/Pages/Voucher/shared';
import { num, rp, tgl, tglPendek } from '@/lib/format';
import type { SharedProps } from '@/types';

type Item = { id: number; item_type: string; item_name: string; options: { group: string; product: string }[]; therapist: string | null; tambahan: string[]; mulai: string | null; selesai: string | null; qty: number; price: number; discount: number; discount_kind: string; discount_reason: string | null; net_amount: number; therapist_id: number | null; commission_amount: number; commission_label: string | null; commission_corrected: number };
type Payment = { id: number; name: string; type: string; amount: number; tendered: number | null; points_used: number; reference: string | null; payment_method_id: number; settlement_id: number | null; voucher_name: string | null; voucher_balance: number | null };
type Props = {
    sale: { id: number; unique_code: number; invoice_no: string; sold_at: string; branch: string; branch_address: string | null; cashier: string; cs: string | null; cs_id: number | null; status: 'completed' | 'void'; refund_status: string; note: string | null; subtotal: number; discount_total: number; service_percent: string; service_total: number; tax_percent: string; tax_total: number; price_mode: string; grand_total: number; tip_total: number; origin: 'pos' | 'zenwel' };
    items: Item[]; customer: { id: number; name: string; member_id: string | null } | null;
    payments: Payment[];
    poin: { earned: number; balance: number } | null; komisi: Item[]; komisiTambahan: { therapist: string; item_name: string; commission_amount: number; commission_label: string | null }[]; riwayat: { at: string; text: string }[];
    pengajuan: { type: 'void' | 'refund'; status: 'pending' | 'approved' | 'rejected' } | null;
    terapisCabang: { id: number; name: string }[];
    csCabang: { id: number; name: string }[];
    tips: { name: string; amount: number }[];
    vouchers: { code: string; name: string; nominal: number | null; syarat: string | null; berlaku: string; cabang: string; state: State }[];
    waVoucher: { url: string | null; jumlah: number };
    metode: { id: number; name: string; type: string }[];
};

const JENIS: Record<string, string> = { service: 'Layanan', product: 'Produk', voucher: 'Voucher', membership: 'Magic Card' };
const LABEL_DISKON: Record<string, string> = { member: 'Diskon member', birthday: 'Ulang tahun', preset: 'Diskon', manual: 'Diskon manual' };

// Koreksi komisi satu baris: ganti terapis atau nilai komisi bila salah input. Alasan wajib dan tercatat di audit.
function KoreksiKomisi({ saleId, item, terapis, onClose }: { saleId: number; item: Item; terapis: { id: number; name: string }[]; onClose: () => void }) {
    const [t, setT] = useState(item.therapist_id ? String(item.therapist_id) : '');
    const [nilai, setNilai] = useState(String(item.commission_amount));
    const [reason, setReason] = useState('');
    const [err, setErr] = useState<Record<string, string>>({});

    return (
        <Modal title="Koreksi komisi" sub={`${item.item_name} - dasar ${rp(item.net_amount)}${item.commission_label ? `, aturan ${item.commission_label}` : ''}`} onClose={onClose}>
            <div className="space-y-3">
                <Field label="Terapis" error={err.therapist_id}>
                    <select value={t} onChange={(e) => setT(e.target.value)} className={inputCls}>
                        <option value="">Tanpa terapis</option>
                        {terapis.map((x) => <option key={x.id} value={x.id}>{x.name}</option>)}
                    </select>
                </Field>
                <Field label="Komisi (Rp)" error={err.commission_amount} hint="Isi 0 bila baris ini tidak berkomisi">
                    <InputRp prefix={false} value={nilai} onChange={setNilai} />
                </Field>
                <Field label="Alasan (wajib)" error={err.reason}>
                    <input value={reason} onChange={(e) => setReason(e.target.value)} placeholder="Contoh: Salah pilih terapis saat kasir" className={inputCls} />
                </Field>
            </div>
            <div className="mt-5 grid grid-cols-2 gap-3">
                <Btn tone="line" onClick={onClose}>Batal</Btn>
                <Btn disabled={reason.trim().length < 3 || nilai === ''} onClick={() => router.put(`/customer/faktur/${saleId}/komisi/${item.id}`, { therapist_id: t || null, commission_amount: Number(nilai), reason }, { preserveScroll: true, onError: setErr, onSuccess: onClose })}>Simpan koreksi</Btn>
            </div>
        </Modal>
    );
}

// Form pengajuan void/refund (CS). Keputusan ada di Pengaturan > Persetujuan void.
function Ajukan({ saleId, onClose }: { saleId: number; onClose: () => void }) {
    const [type, setType] = useState<'void' | 'refund'>('void');
    const [reason, setReason] = useState('');
    const [err, setErr] = useState<Record<string, string>>({});

    return (
        <Modal title="Ajukan void atau refund" sub="Admin atau Owner yang memutuskan. Void tidak bisa dibatalkan." onClose={onClose}>
            <div className="grid grid-cols-2 gap-3">
                {([['void', 'Void', 'Faktur dibatalkan, tanpa pengembalian uang'], ['refund', 'Refund', 'Dibatalkan dan uang dikembalikan ke customer']] as const).map(([k, t, d]) => (
                    <button key={k} onClick={() => setType(k)} className={`rounded-2xl border px-4 py-3 text-left ${type === k ? 'border-pri bg-pri-tint' : 'border-[#E4E4E4]'}`}><div className="text-[14px] font-semibold">{t}</div><div className="text-[12px] text-[#8C8C8C]">{d}</div></button>
                ))}
            </div>
            <Field label="Alasan (wajib)" error={err.reason ?? err.type} className="mt-4">
                <textarea value={reason} onChange={(e) => setReason(e.target.value)} rows={3} className={`${inputCls} !h-auto py-3`} placeholder="Contoh: Salah pilih customer, akan diinput ulang." />
            </Field>
            <div className="mt-4 grid grid-cols-2 gap-3">
                <Btn tone="line" onClick={onClose}>Batal</Btn>
                <Btn disabled={reason.trim().length < 5} onClick={() => router.post(`/customer/faktur/${saleId}/ajukan`, { type, reason }, { preserveScroll: true, onError: setErr, onSuccess: onClose })}>Kirim pengajuan</Btn>
            </div>
        </Modal>
    );
}

// Ganti customer yang tertaut ke faktur ini (mis. salah pilih saat transaksi). Cari minimal 2 huruf, sama seperti pencarian customer di Agenda/Kasir.
function UbahCustomer({ saleId, nama, onClose }: { saleId: number; nama: string; onClose: () => void }) {
    const [q, setQ] = useState('');
    const [hasil, setHasil] = useState<{ id: number; name: string; phone: string | null }[]>([]);
    const [pilih, setPilih] = useState<{ id: number; name: string } | null>(null);
    const [reason, setReason] = useState('');
    const [err, setErr] = useState<Record<string, string>>({});

    useEffect(() => {
        if (pilih || q.trim().length < 2) { setHasil([]); return; }
        const t = setTimeout(() => fetch(`/customer/cari?q=${encodeURIComponent(q)}`, { headers: { Accept: 'application/json' } }).then((r) => r.json()).then(setHasil), 300);
        return () => clearTimeout(t);
    }, [q, pilih]);

    return (
        <Modal title="Ganti customer" sub={`Faktur ini atas nama ${nama}`} onClose={onClose}>
            <div className="space-y-3">
                {pilih ? (
                    <div className="flex items-center justify-between rounded-xl bg-pri-tint px-4 py-3"><b className="text-[14px]">{pilih.name}</b><button onClick={() => setPilih(null)} className="text-[13px] font-semibold text-pri">Ganti</button></div>
                ) : (
                    <Field label="Cari customer baru" error={err.customer_id}>
                        <input autoFocus value={q} onChange={(e) => setQ(e.target.value)} placeholder="Nama atau nomor HP" className={inputCls} />
                        {hasil.length > 0 && (
                            <div className="mt-1 space-y-1">
                                {hasil.map((c) => <button key={c.id} type="button" onClick={() => { setPilih(c); setQ(''); }} className="flex w-full items-center justify-between rounded-xl bg-[#F8F8F8] px-4 py-2 text-left text-[13px]"><b>{c.name}</b><span className="text-[#8C8C8C]">{c.phone ?? ''}</span></button>)}
                            </div>
                        )}
                    </Field>
                )}
                <Field label="Alasan (wajib)" error={err.reason}>
                    <input value={reason} onChange={(e) => setReason(e.target.value)} placeholder="Contoh: Salah pilih customer saat kasir" className={inputCls} />
                </Field>
            </div>
            <div className="mt-5 grid grid-cols-2 gap-3">
                <Btn tone="line" onClick={onClose}>Batal</Btn>
                <Btn disabled={!pilih || reason.trim().length < 3} onClick={() => router.put(`/customer/faktur/${saleId}/customer`, { customer_id: pilih!.id, reason }, { preserveScroll: true, onError: setErr, onSuccess: onClose })}>Simpan</Btn>
            </div>
        </Modal>
    );
}

type Orang = { id: number; name: string };

// Ganti terapis satu treatment (CS juga). Nilai komisi tetap, penerimanya pindah. Alasan wajib, tercatat di audit.
function GantiTerapis({ saleId, item, terapis, onClose }: { saleId: number; item: Item; terapis: Orang[]; onClose: () => void }) {
    const [t, setT] = useState('');
    const [reason, setReason] = useState('');
    const [err, setErr] = useState<Record<string, string>>({});

    return (
        <Modal title="Ganti terapis" sub={`${item.item_name} - sekarang ${item.therapist ?? 'tanpa terapis'}`} onClose={onClose}>
            <div className="space-y-3">
                <Field label="Terapis baru" error={err.therapist_id}>
                    <select value={t} onChange={(e) => setT(e.target.value)} className={inputCls}>
                        <option value="">Pilih terapis</option>
                        {terapis.map((x) => <option key={x.id} value={x.id}>{x.name}</option>)}
                    </select>
                </Field>
                <Field label="Alasan (wajib)" error={err.reason}>
                    <input value={reason} onChange={(e) => setReason(e.target.value)} placeholder="Contoh: Salah pilih terapis saat kasir" className={inputCls} />
                </Field>
            </div>
            <div className="mt-5 grid grid-cols-2 gap-3">
                <Btn tone="line" onClick={onClose}>Batal</Btn>
                <Btn disabled={!t || reason.trim().length < 3} onClick={() => router.put(`/customer/faktur/${saleId}/terapis/${item.id}`, { therapist_id: Number(t), reason }, { preserveScroll: true, onError: setErr, onSuccess: onClose })}>Simpan</Btn>
            </div>
        </Modal>
    );
}

// Ubah CS bertugas, catatan, dan tanggal/jam transaksi (WIB). Tanggal ditolak server kalau sudah masuk settlement.
function UbahInfo({ sale, cs, onClose }: { sale: Props['sale']; cs: Orang[]; onClose: () => void }) {
    const wib = new Date(sale.sold_at.replace(' ', 'T') + 'Z').toLocaleString('sv-SE', { timeZone: 'Asia/Jakarta' });
    const [f, setF] = useState({ cs_id: String(sale.cs_id ?? ''), note: sale.note ?? '', tgl: wib.slice(0, 10), jam: wib.slice(11, 16), reason: '' });
    const [err, setErr] = useState<Record<string, string>>({});
    const ubah = (k: keyof typeof f) => (e: { target: { value: string } }) => setF({ ...f, [k]: e.target.value });

    return (
        <Modal title="Ubah info transaksi" sub={sale.invoice_no} onClose={onClose}>
            <div className="space-y-3">
                <Field label="CS bertugas" error={err.cs_id}>
                    <select value={f.cs_id} onChange={ubah('cs_id')} className={inputCls}>
                        <option value="">Pilih CS</option>
                        {cs.map((x) => <option key={x.id} value={x.id}>{x.name}</option>)}
                    </select>
                </Field>
                <div className="grid grid-cols-2 gap-3">
                    <Field label="Tanggal" error={err.tgl}><input type="date" value={f.tgl} onChange={ubah('tgl')} className={inputCls} /></Field>
                    <Field label="Jam" error={err.jam}><input type="time" value={f.jam} onChange={ubah('jam')} className={inputCls} /></Field>
                </div>
                <Field label="Catatan" error={err.note}><textarea value={f.note} onChange={ubah('note')} rows={3} className={`${inputCls} h-auto py-3`} /></Field>
                <Field label="Alasan (wajib)" error={err.reason}>
                    <input value={f.reason} onChange={ubah('reason')} placeholder="Contoh: Salah pilih CS saat kasir" className={inputCls} />
                </Field>
            </div>
            <div className="mt-5 grid grid-cols-2 gap-3">
                <Btn tone="line" onClick={onClose}>Batal</Btn>
                <Btn disabled={!f.cs_id || !f.tgl || !f.jam || f.reason.trim().length < 3} onClick={() => router.put(`/customer/faktur/${sale.id}/info`, { ...f, cs_id: Number(f.cs_id) }, { preserveScroll: true, onError: setErr, onSuccess: onClose })}>Simpan</Btn>
            </div>
        </Modal>
    );
}

// Koreksi metode/nominal satu baris pembayaran (voucher/poin tidak lewat sini). Total semua baris tetap harus sama dengan total faktur.
function UbahPembayaran({ saleId, payment, metode, onClose }: { saleId: number; payment: Payment; metode: { id: number; name: string; type: string }[]; onClose: () => void }) {
    const [m, setM] = useState(String(payment.payment_method_id));
    const [nilai, setNilai] = useState(String(payment.amount));
    const [reason, setReason] = useState('');
    const [err, setErr] = useState<Record<string, string>>({});

    return (
        <Modal title="Koreksi pembayaran" sub={`${payment.name} - ${rp(payment.amount)}`} onClose={onClose}>
            <div className="space-y-3">
                <Field label="Metode bayar" error={err.payment_method_id}>
                    <select value={m} onChange={(e) => setM(e.target.value)} className={inputCls}>
                        {metode.map((x) => <option key={x.id} value={x.id}>{x.name}</option>)}
                    </select>
                </Field>
                <Field label="Nominal" error={err.amount}><InputRp value={nilai} onChange={setNilai} /></Field>
                <Field label="Alasan (wajib)" error={err.reason}>
                    <input value={reason} onChange={(e) => setReason(e.target.value)} placeholder="Contoh: Salah pilih metode bayar saat kasir" className={inputCls} />
                </Field>
            </div>
            <div className="mt-5 grid grid-cols-2 gap-3">
                <Btn tone="line" onClick={onClose}>Batal</Btn>
                <Btn disabled={nilai === '' || reason.trim().length < 3} onClick={() => router.put(`/customer/faktur/${saleId}/pembayaran/${payment.id}`, { payment_method_id: Number(m), amount: Number(nilai), reason }, { preserveScroll: true, onError: setErr, onSuccess: onClose })}>Simpan koreksi</Btn>
            </div>
        </Modal>
    );
}

export default function FakturShow({ sale, items, customer, payments, poin, komisi, komisiTambahan, riwayat, pengajuan, vouchers, waVoucher, terapisCabang, csCabang, tips, metode }: Props) {
    const { can, auth } = usePage<SharedProps>().props;
    const role = auth.user?.role;
    const [ajukan, setAjukan] = useState(false);
    const [koreksi, setKoreksi] = useState<Item | null>(null);
    const [ubahCust, setUbahCust] = useState(false);
    const [ubahBayar, setUbahBayar] = useState<Payment | null>(null);
    const [gantiT, setGantiT] = useState<Item | null>(null);
    const [ubahInfo, setUbahInfo] = useState(false);
    const lunas = sale.status === 'completed';
    const menunggu = pengajuan?.status === 'pending';
    const pctSvc = Number(sale.service_percent), pctTax = Number(sale.tax_percent);
    const adaMember = items.some((i) => i.discount_kind === 'member');
    // Koreksi komisi: semua baris selain voucher (termasuk yang belum punya terapis); tanpa izin: hanya yang berkomisi
    const zenwel = sale.origin === 'zenwel';   // riwayat impor Zenwel: hanya dibaca
    const bisaKoreksi = can.komisiKoreksi && lunas && !zenwel;
    const bisaUbah = can.saleUbah && lunas && !zenwel;
    const barisKomisi = bisaKoreksi ? items.filter((i) => i.item_type !== 'voucher') : komisi;
    // voucher yang dipakai memotong tagihan: tampil sebagai "Dikurangi voucher", sisanya dibayar dengan metode lain
    const potong = payments.filter((p) => p.type === 'voucher');
    const sisa = sale.grand_total - potong.reduce((t, p) => t + p.amount, 0);
    const keterangan = (i: Item) => (i.options.length ? i.options.map((o) => `${o.group}: ${o.product}`).join(' · ') : JENIS[i.item_type]);

    return (
        <AppLayout
            title={`Faktur ${sale.invoice_no}`}
            back={customer && role !== 'owner' ? { href: `/customer/${customer.id}`, label: customer.name } : role === 'cs' ? { href: '/kasir', label: 'Kasir' } : { href: '/analitik', label: 'Analitik' }}
            subtitle={<span className="flex items-center gap-2"><Badge tone={lunas ? 'green' : 'red'}>{lunas ? 'Lunas' : 'Void'}</Badge>{zenwel && <Badge tone="grey">Riwayat Zenwel</Badge>}{menunggu && <Badge tone="gold">Menunggu persetujuan {pengajuan!.type}</Badge>}{sale.refund_status === 'pending' && <Badge tone="gold">Refund menunggu uang kembali</Badge>}{sale.refund_status === 'refunded' && <Badge tone="green">Refund selesai</Badge>}{tgl(sale.sold_at)} &middot; {sale.branch} &middot; dibuat oleh {sale.cashier}{sale.cs ? ` · CS bertugas ${sale.cs}` : ''}</span>}
            action={<>{lunas && can.saleAjukan && !menunggu && !zenwel && <Btn tone="line" className="!border-0 !bg-[#FDE8E6] !text-[#E5483B]" onClick={() => setAjukan(true)}>Ajukan void</Btn>}<Btn onClick={() => window.print()}>Cetak struk</Btn></>}
        >

            <div className="grid grid-cols-1 lg:grid-cols-[minmax(0,1fr)_440px] items-start gap-6">
                <section className="rounded-3xl bg-white p-6">
                    <h2 className="text-[18px] font-semibold">Item</h2>
                    <div className="overflow-x-auto"><table className="mt-4 w-full overflow-hidden rounded-t-2xl text-[13px]">
                        <thead><tr className="bg-pri text-left text-white"><Th className="w-12">No</Th><Th>Item</Th><Th>Terapis</Th><Th>Qty</Th><Th>Harga</Th><Th>Diskon</Th><Th className="text-right">Subtotal</Th></tr></thead>
                        <tbody>
                            {items.map((i, n) => (
                                <tr key={i.id} className={zebra(n)}>
                                    <td className="px-3 py-3 text-[#8C8C8C]">{n + 1}</td>
                                    <td className="px-3 py-3"><b className="text-[14px]">{i.item_name}</b><div className="text-[11px] text-[#8C8C8C]">{keterangan(i)}</div></td>
                                    <td className="px-3 py-3 text-[#5F5F5F]"><div className="flex items-center gap-2">{[i.therapist, ...i.tambahan].filter(Boolean).join(', ') || '-'}{bisaUbah && i.item_type === 'service' && <button onClick={() => setGantiT(i)} className="rounded-full border border-[#DADADA] bg-white px-2 py-0.5 text-[11px] font-semibold text-[#1F1F1F]">Ganti</button>}</div></td>
                                    <td className="px-3 py-3">{i.qty}</td>
                                    <td className="px-3 py-3 text-[#5F5F5F]">{rp(i.price)}</td>
                                    <td className="px-3 py-3 text-[#2EAE74]">{i.discount > 0 ? `-${rp(i.discount)}` : <span className="text-[#8C8C8C]">-</span>}</td>
                                    <td className="px-3 py-3 text-right font-semibold">{rp(i.net_amount)}</td>
                                </tr>
                            ))}
                        </tbody>
                    </table></div>
                    <div className="mt-3 text-[12px] text-[#8C8C8C]">Menampilkan 1-{items.length} dari {items.length} item</div>

                    <div className="mt-6 grid grid-cols-1 sm:grid-cols-2 gap-6">
                        <div>
                            <div className="text-[14px] font-semibold">Catatan</div>
                            <div className="mt-2 min-h-[72px] rounded-2xl bg-[#F7F7F7] px-4 py-3 text-[13px] text-[#5F5F5F]">{sale.note ?? '-'}</div>
                        </div>
                        <div className="space-y-2 rounded-2xl bg-[#F7F7F7] p-5 text-[13px]">
                            <div className="flex justify-between"><span>Subtotal</span><span>{rp(sale.subtotal)}</span></div>
                            {sale.discount_total > 0 && <div className="flex justify-between text-[#2EAE74]"><span>{adaMember ? 'Diskon member' : 'Diskon'}</span><span>-{rp(sale.discount_total)}</span></div>}
                            {pctSvc > 0 && <div className="flex justify-between"><span>Service charge {pctSvc}%{sale.price_mode === 'inclusive' && ' (termasuk)'}</span><span>{rp(sale.service_total)}</span></div>}
                            {pctTax > 0 && <div className="flex justify-between"><span>Pajak {pctTax}%{sale.price_mode === 'inclusive' && ' (termasuk)'}</span><span>{rp(sale.tax_total)}</span></div>}
                            {sale.unique_code > 0 && <div className="flex justify-between"><span>Kode unik</span><span>{rp(sale.unique_code)}</span></div>}
                            <div className="flex items-center justify-between border-t border-[#E4E4E4] pt-3"><b className="text-[15px]">Total</b><b className="text-[24px]">{rp(sale.grand_total)}</b></div>
                            {sale.tip_total > 0 && (
                                <div className="border-t border-[#E4E4E4] pt-2">
                                    {tips.map((t, i) => <div key={i} className="flex justify-between text-[#5F5F5F]"><span>Tip {t.name}</span><span>{rp(t.amount)}</span></div>)}
                                    <div className="mt-1 flex justify-between font-semibold"><span>Dibayar (total + tip)</span><span>{rp(sale.grand_total + sale.tip_total)}</span></div>
                                </div>
                            )}
                        </div>
                    </div>
                </section>

                <aside className="space-y-5 rounded-3xl bg-white p-6">
                    <div>
                        <div className="flex items-center justify-between"><h2 className="text-[16px] font-semibold">Transaksi</h2>{bisaUbah && <button onClick={() => setUbahInfo(true)} className="rounded-full border border-[#DADADA] px-3 py-1 text-[12px] font-semibold">Ubah</button>}</div>
                        <div className="mt-2 space-y-1 rounded-2xl bg-[#F7F7F7] px-4 py-3 text-[13px]">
                            <div className="flex justify-between gap-3"><span className="text-[#8C8C8C]">Tanggal</span><span>{tgl(sale.sold_at)}</span></div>
                            <div className="flex justify-between gap-3"><span className="text-[#8C8C8C]">CS bertugas</span><span>{sale.cs ?? '-'}</span></div>
                            <div className="flex justify-between gap-3"><span className="text-[#8C8C8C]">Kasir</span><span>{sale.cashier}</span></div>
                        </div>
                    </div>
                    <div>
                        <div className="flex items-center justify-between"><h2 className="text-[16px] font-semibold">Customer</h2>{bisaUbah && <button onClick={() => setUbahCust(true)} className="rounded-full border border-[#DADADA] px-3 py-1 text-[12px] font-semibold">Ubah</button>}</div>
                        <div className="mt-2 rounded-2xl bg-[#F7F7F7] px-4 py-3">
                            <div className="flex items-center gap-2 text-[15px] font-semibold">{customer?.name ?? 'Umum'}{customer?.member_id && <Badge tone="gold">Member</Badge>}</div>
                            {poin && customer?.member_id && <div className="text-[12px] text-[#2EAE74]">Poin didapat +{num(poin.earned)} &middot; saldo sekarang {num(poin.balance)}</div>}
                        </div>
                    </div>
                    <div>
                        <h2 className="text-[16px] font-semibold">Pembayaran</h2>
                        {payments.length === 0 && <p className="mt-2 rounded-2xl bg-[#F8F8F8] px-4 py-3 text-[13px] text-[#5F5F5F]">Tanpa pembayaran (compliment)</p>}
                        <div className="mt-2 space-y-2">
                            {payments.map((p, i) => (
                                <div key={i}>
                                {i === potong.length && potong.length > 0 && <div className="mb-2 flex justify-between px-1 text-[13px]"><span>Sisa dibayar</span><b>{rp(sisa)}</b></div>}
                                <div className="flex items-center justify-between rounded-2xl border border-[#E4E4E4] px-4 py-3">
                                    {p.type === 'voucher'
                                        ? <div><div className="text-[14px] font-semibold">Dikurangi voucher</div><div className="text-[11px] text-[#8C8C8C]">{p.voucher_name} &middot; {p.reference}{p.voucher_balance !== null && <> &middot; sisa saldo {rp(p.voucher_balance)}</>}</div></div>
                                        : <div><div className="text-[14px] font-semibold">{p.name}</div>
                                        <div className="text-[11px] text-[#8C8C8C]">{p.type === 'point' ? `${num(p.points_used)} poin` : p.type === 'cash' && p.tendered && p.tendered > p.amount ? `diterima ${rp(p.tendered)} · kembali ${rp(p.tendered - p.amount)}` : p.reference ?? ''}</div></div>}
                                    <div className="flex shrink-0 items-center gap-3">
                                        <b className="text-[15px]">{p.type === 'voucher' ? '-' : ''}{rp(p.amount)}</b>
                                        {bisaUbah && p.type !== 'voucher' && p.type !== 'point' && !p.settlement_id && <button onClick={() => setUbahBayar(p)} className="rounded-full border border-[#DADADA] bg-white px-3 py-1 text-[12px] font-semibold">Ubah</button>}
                                    </div>
                                </div>
                                </div>
                            ))}
                            {potong.length > 0 && potong.length === payments.length && <div className="flex justify-between px-1 text-[13px]"><span>Sisa dibayar</span><b>{rp(sisa)}</b></div>}
                        </div>
                    </div>
                    {vouchers.length > 0 && (
                        <div>
                            <h2 className="text-[16px] font-semibold">Kode voucher</h2>
                            <div className="mt-2 space-y-2">
                                {vouchers.map((v) => (
                                    <div key={v.code} className="flex items-center gap-3 rounded-2xl border border-[#E4E4E4] px-4 py-3">
                                        <Qr value={v.code} size={56} />
                                        <div className="min-w-0 flex-1"><div className="font-mono text-[14px] font-semibold">{v.code}</div><div className="text-[11px] text-[#8C8C8C]">{v.name}{v.nominal !== null && ` ${rp(v.nominal)}`} &middot; s/d {v.berlaku}</div></div>
                                        <StateBadge state={v.state} />
                                    </div>
                                ))}
                            </div>
                            {waVoucher.url && <a href={waVoucher.url} target="_blank" rel="noreferrer" className="mt-3 grid h-12 place-items-center rounded-2xl bg-[#E3F6EC] text-[14px] font-semibold text-[#2EAE74]">{waVoucher.jumlah > 1 ? `Kirim ${waVoucher.jumlah} voucher via WA` : 'Kirim voucher via WA'}</a>}
                        </div>
                    )}
                    {(barisKomisi.length > 0 || komisiTambahan.length > 0) && (
                        <div>
                            <h2 className="text-[16px] font-semibold">Komisi terapis</h2>
                            <div className="mt-2 space-y-2">
                                {barisKomisi.map((k) => (
                                    <div key={k.id} className="flex items-center justify-between gap-3 rounded-2xl bg-[#F7F7F7] px-4 py-3">
                                        <div className="min-w-0">
                                            <div className={`text-[14px] font-semibold ${k.therapist ? '' : 'text-[#8C8C8C]'}`}>{k.therapist ?? 'Tanpa terapis'}{k.commission_corrected ? <span className="ml-2 align-middle"><Badge tone="purple">Dikoreksi</Badge></span> : null}</div>
                                            <div className="truncate text-[11px] text-[#8C8C8C]">{k.item_name}{k.commission_label && !k.commission_corrected ? ` - ${k.commission_label}` : ''}</div>
                                        </div>
                                        <div className="flex shrink-0 items-center gap-3">
                                            <b className="text-[15px]">{rp(k.commission_amount)}</b>
                                            {bisaKoreksi && <button onClick={() => setKoreksi(k)} className="rounded-full border border-[#DADADA] bg-white px-3 py-1 text-[12px] font-semibold">Koreksi</button>}
                                        </div>
                                    </div>
                                ))}
                                {/* terapis tambahan (treatment 2+ terapis): komisi penuh dari aturannya sendiri, tanpa tombol koreksi */}
                                {komisiTambahan.map((k, n) => (
                                    <div key={`t${n}`} className="flex items-center justify-between gap-3 rounded-2xl bg-[#F7F7F7] px-4 py-3">
                                        <div className="min-w-0">
                                            <div className="text-[14px] font-semibold">{k.therapist}<span className="ml-2 align-middle"><Badge tone="blue">Tambahan</Badge></span></div>
                                            <div className="truncate text-[11px] text-[#8C8C8C]">{k.item_name}{k.commission_label ? ` - ${k.commission_label}` : ''}</div>
                                        </div>
                                        <b className="shrink-0 text-[15px]">{rp(k.commission_amount)}</b>
                                    </div>
                                ))}
                            </div>
                        </div>
                    )}
                    <div>
                        <h2 className="text-[16px] font-semibold">Riwayat</h2>
                        <div className="mt-2 space-y-2 text-[13px]">{riwayat.map((r, i) => <div key={i} className="flex gap-4"><span className="w-10 text-[#8C8C8C]">{jamWib(r.at)}</span><span>{r.text}</span></div>)}</div>
                    </div>
                </aside>
            </div>

            {ajukan && <Ajukan saleId={sale.id} onClose={() => setAjukan(false)} />}
            {koreksi && <KoreksiKomisi saleId={sale.id} item={koreksi} terapis={terapisCabang} onClose={() => setKoreksi(null)} />}
            {ubahCust && <UbahCustomer saleId={sale.id} nama={customer?.name ?? 'Umum'} onClose={() => setUbahCust(false)} />}
            {gantiT && <GantiTerapis saleId={sale.id} item={gantiT} terapis={terapisCabang} onClose={() => setGantiT(null)} />}
            {ubahInfo && <UbahInfo sale={sale} cs={csCabang} onClose={() => setUbahInfo(false)} />}
            {ubahBayar && <UbahPembayaran saleId={sale.id} payment={ubahBayar} metode={metode} onClose={() => setUbahBayar(null)} />}

            {/* Struk thermal (lihat Components/Struk), susunan sama dengan Kimaya Reserve: kop, nomor faktur, layanan + jam + terapis, total, bayar, poin */}
            <Struk>
                <div className="text-center">
                    <img src="/images/kimaya-logo.png" alt="Kimaya Experience" className="mx-auto mb-1 h-12 w-auto brightness-0" />
                    <b className="text-[12px]">{sale.branch}</b>
                    {sale.branch_address && <div>{sale.branch_address}</div>}
                </div>
                {sale.status === 'void' && <div className="my-2 border border-black py-1 text-center font-bold">VOID</div>}
                <div className="my-2 border-y border-dashed border-black py-2 text-center"><b className="text-[12px]">{sale.invoice_no}</b><div>{tgl(sale.sold_at)}</div></div>
                <div className="mb-2">Customer : <b>{customer?.name ?? 'Umum'}</b></div>
                {items.map((i) => (
                    <div key={i.id} className="mb-2">
                        <div className="flex justify-between gap-2"><span>{i.qty} {i.item_name}{i.options.length > 0 && ` (${i.options.map((o) => o.product).join(', ')})`}</span><span className="whitespace-nowrap">{num(i.price * i.qty)}</span></div>
                        {i.mulai && i.selesai && <div>{tglPendek(i.mulai)} - {jamWib(i.selesai)}</div>}
                        {i.therapist && <div>with {[i.therapist, ...i.tambahan].join(', ')}</div>}
                        {i.discount > 0 && <div className="flex justify-between"><span>{LABEL_DISKON[i.discount_kind]}</span><span>-{num(i.discount)}</span></div>}
                    </div>
                ))}
                <div className="space-y-0.5 border-t border-black pt-2">
                    <div className="flex justify-between"><span>Subtotal</span><span>{num(sale.subtotal)}</span></div>
                    {sale.discount_total > 0 && <div className="flex justify-between"><span>Diskon</span><span>-{num(sale.discount_total)}</span></div>}
                    {pctSvc > 0 && <div className="flex justify-between"><span>Service {pctSvc}%</span><span>{num(sale.service_total)}</span></div>}
                    {pctTax > 0 && <div className="flex justify-between"><span>Pajak {pctTax}%</span><span>{num(sale.tax_total)}</span></div>}
                    {sale.unique_code > 0 && <div className="flex justify-between"><span>Kode unik</span><span>{num(sale.unique_code)}</span></div>}
                    <div className="flex justify-between text-[13px] font-bold"><span>Total</span><span>{num(sale.grand_total)}</span></div>
                    {tips.map((t, i) => <div key={i} className="flex justify-between"><span>Tip {t.name}</span><span>{num(t.amount)}</span></div>)}
                    {sale.tip_total > 0 && <div className="flex justify-between font-bold"><span>Total + tip</span><span>{num(sale.grand_total + sale.tip_total)}</span></div>}
                </div>
                <div className="mt-2 space-y-1 border-t border-dashed border-black pt-2">
                    {potong.map((p, i) => <div key={`v${i}`}><div className="flex justify-between"><span>Dikurangi voucher</span><span>-{num(p.amount)}</span></div><div>{p.voucher_name} ({p.reference})</div>{p.voucher_balance !== null && <div>Sisa saldo {num(p.voucher_balance)}</div>}</div>)}
                    {potong.length > 0 && <div className="flex justify-between font-bold"><span>Sisa dibayar</span><span>{num(sisa)}</span></div>}
                    {payments.filter((p) => p.type !== 'voucher').map((p, i) => <div key={i}><div className="flex justify-between"><span>{p.name}{p.type === 'point' && ` (${num(p.points_used)} poin)`}</span><span>{num(p.amount)}</span></div>{p.type === 'cash' && p.tendered && p.tendered > p.amount && <div className="flex justify-between"><span>Kembali</span><span>{num(p.tendered - p.amount)}</span></div>}</div>)}
                </div>
                {vouchers.map((v) => (
                    <div key={v.code} className="mt-3 text-center">
                        <div className="my-2 border-t border-dashed border-black" />
                        <b>KODE VOUCHER</b><div>{v.name}</div>{v.nominal !== null && <div>Saldo {num(v.nominal)}</div>}
                        <div className="my-1 flex justify-center"><Qr value={v.code} size={110} /></div>
                        <b className="text-[13px]">{v.code}</b><div>Berlaku s/d {v.berlaku} di {v.cabang}</div>{v.syarat && <div className="whitespace-pre-line">{v.syarat}</div>}<div>Sekali pakai. Tunjukkan kode atau QR ke kasir.</div>
                    </div>
                ))}
                {poin && customer?.member_id && (
                    <div className="mt-2 space-y-0.5 border-t border-dashed border-black pt-2">
                        <div className="flex justify-between"><span>Poin didapat</span><span>+{num(poin.earned)}</span></div>
                        <div className="flex justify-between"><span>Saldo poin</span><span>{num(poin.balance)}</span></div>
                    </div>
                )}
                {sale.note && <div className="mt-2">Catatan: {sale.note}</div>}
                <div className="mt-3 border-t border-dashed border-black pt-2 text-center">
                    <div>Dilayani oleh {sale.cs ?? sale.cashier}</div>
                    <b>Terima kasih telah memilih Kimaya Experience</b>
                </div>
            </Struk>
        </AppLayout>
    );
}
