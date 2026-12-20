import { router, useForm } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import { InputHp } from '@/Components/InputHp';
import type { VoucherMilik } from '@/Components/VoucherMilik';
import { Btn, Field, inputCls, Modal } from '@/Components/ui';
import { hpTampil, num } from '@/lib/format';
import { postJson } from '../Kasir/shared';

export type Cust = { id?: number; name: string; phone: string | null; gender: 'F' | 'M' | null; birth_date: string | null; email: string | null; address: string | null; notes: string | null; member_id: string | null };

// Cek nomor saat mengetik: hasil normalisasi dari server + siapa yang sudah memakainya
function useCekHp(phone: string, except?: number) {
    const [hasil, setHasil] = useState<{ phone: string | null; ada: { id: number; name: string } | null } | null>(null);
    useEffect(() => {
        if (!phone.trim()) { setHasil(null); return; }
        const t = setTimeout(() => {
            fetch(`/customer/cek-hp?phone=${encodeURIComponent(phone)}${except ? `&except=${except}` : ''}`, { headers: { Accept: 'application/json' } }).then((r) => r.json()).then(setHasil).catch(() => setHasil(null));
        }, 350);
        return () => clearTimeout(t);
    }, [phone]);
    return hasil;
}

// `onSaved` dipakai Kasir: simpan lewat JSON supaya halaman dan keranjang tidak berganti, lalu kabari customer barunya (bentuk sama dengan /customer/cari).
export function CustomerForm({ cust, onClose, onSaved }: { cust: Cust | null; onClose: () => void; onSaved?: (c: { id: number; name: string; phone: string | null; member_id: string | null }) => void }) {
    const { data, setData, post, put, processing, errors, setError, clearErrors } = useForm({
        name: cust?.name ?? '', phone: cust ? hpTampil(cust.phone).replace(/^0/, '') : '', gender: cust?.gender ?? '', birth_date: cust?.birth_date ?? '', email: cust?.email ?? '', notes: cust?.notes ?? '',
    });
    const [kirim, setKirim] = useState(false);
    const hp = useCekHp(data.phone, cust?.id);
    const kunci = !!cust?.member_id && !!cust.birth_date; // tanggal lahir member dikunci untuk CS (server yang memutuskan)

    // Indonesia: server menormalkan 0812 / 812 / 62812 jadi 62812...; negara lain dikirim "+kode nomor" oleh InputHp
    const simpan = (e: React.FormEvent) => {
        e.preventDefault();
        if (onSaved) {
            setKirim(true); clearErrors();
            postJson('/customer/cepat', data).then(async (r) => {
                const j = await r.json();
                if (r.ok) onSaved(j);
                else setError(Object.fromEntries(Object.entries(j.errors ?? { name: j.message }).map(([k, v]) => [k, [v].flat()[0] as string])));
            }).catch(() => setError('name', 'Gagal menyimpan, coba lagi.')).finally(() => setKirim(false));
            return;
        }
        const opt = { preserveScroll: true, onSuccess: onClose };
        cust ? put(`/customer/${cust.id}`, opt) : post('/customer', opt);
    };
    const pesan = !hp ? null : !hp.phone ? { t: 'Nomor belum lengkap (9 sampai 15 digit).', cls: 'bg-[#FDE8E6] text-[#E5483B]' }
        : hp.ada ? { t: `Nomor sudah terdaftar atas nama ${hp.ada.name}.`, cls: 'bg-[#FFF4DB] text-[#9A6A00]' }
        : { t: `Nomor belum terdaftar. Disimpan sebagai ${hp.phone}.`, cls: 'bg-[#E3F6EC] text-[#2EAE74]' };

    return (
        <Modal title={cust ? 'Edit customer' : 'Customer baru'} sub="Berlaku di semua cabang" onClose={onClose}>
            <form onSubmit={simpan} className="space-y-3">
                <Field label="Nama lengkap *" error={errors.name}><input autoFocus className={inputCls} value={data.name} onChange={(e) => setData('name', e.target.value)} /></Field>
                <Field label="Nomor HP *" error={errors.phone}>
                    <InputHp value={data.phone} onChange={(v) => setData('phone', v)} />
                </Field>
                {pesan && !errors.phone && <div className={`rounded-xl px-4 py-2.5 text-[13px] ${pesan.cls}`}>{pesan.t}</div>}
                <div className="grid grid-cols-2 gap-3">
                    <Field label="Jenis kelamin">
                        <div className="flex rounded-xl bg-[#F4F4F4] p-1">
                            {([['F', 'Perempuan'], ['M', 'Laki-laki']] as const).map(([k, l]) => (
                                <button type="button" key={k} onClick={() => setData('gender', data.gender === k ? '' : k)} className={`h-9 flex-1 rounded-lg text-[13px] ${data.gender === k ? 'bg-white font-semibold text-pri shadow-sm' : 'text-[#5F5F5F]'}`}>{l}</button>
                            ))}
                        </div>
                    </Field>
                    <Field label="Tanggal lahir" error={errors.birth_date} hint={kunci ? 'Member: hanya Admin yang bisa mengubah.' : undefined}>
                        <input type="date" className={inputCls} value={data.birth_date} onChange={(e) => setData('birth_date', e.target.value)} />
                    </Field>
                </div>
                <Field label="Email" error={errors.email}><input type="email" className={inputCls} value={data.email} onChange={(e) => setData('email', e.target.value)} /></Field>
                <Field label="Catatan" error={errors.notes}><textarea rows={3} placeholder="Alergi, preferensi tekanan, dsb." className="w-full resize-none rounded-xl border border-[#E4E4E4] p-3 text-[14px] outline-none focus:border-pri focus:ring-2 focus:ring-pri/20" value={data.notes} onChange={(e) => setData('notes', e.target.value)} /></Field>
                <div className="grid grid-cols-2 gap-3 pt-1"><Btn type="button" tone="line" onClick={onClose}>Batal</Btn><Btn disabled={processing || kirim}>Simpan customer</Btn></div>
            </form>
        </Modal>
    );
}

// Penyesuaian poin manual (Admin): positif menambah, negatif mengurangi, alasan wajib
export function AdjustPoin({ id, name, saldo, onClose }: { id: number; name: string; saldo: number; onClose: () => void }) {
    const { data, setData, post, processing, errors } = useForm({ points: '', note: '' });
    return (
        <Modal title="Sesuaikan poin" sub={`${name} · saldo ${num(saldo)} poin`} onClose={onClose}>
            <form onSubmit={(e) => { e.preventDefault(); post(`/customer/${id}/poin`, { preserveScroll: true, onSuccess: onClose }); }} className="space-y-3">
                <Field label="Jumlah poin" error={errors.points} hint="Positif menambah, negatif mengurangi (mis. -50)."><input type="number" className={inputCls} value={data.points} onChange={(e) => setData('points', e.target.value)} /></Field>
                <Field label="Alasan *" error={errors.note}><input className={inputCls} placeholder="mis. Kompensasi keluhan" value={data.note} onChange={(e) => setData('note', e.target.value)} /></Field>
                <p className="text-[12px] text-[#8C8C8C]">Tercatat di riwayat poin dan audit log.</p>
                <div className="grid grid-cols-2 gap-3"><Btn type="button" tone="line" onClick={onClose}>Batal</Btn><Btn disabled={processing || !data.points || !data.note.trim()}>Simpan penyesuaian</Btn></div>
            </form>
        </Modal>
    );
}

// Perpanjang masa berlaku voucher (Admin), juga yang sudah kedaluwarsa. Saldo dan sisa pemakaian tetap; tercatat di audit dengan alasannya.
export function Perpanjang({ v, onClose }: { v: VoucherMilik; onClose: () => void }) {
    const form = useForm({ expires_on: '', reason: '' });
    const hariIni = new Date().toLocaleDateString('en-CA', { timeZone: 'Asia/Jakarta' });   // en-CA = format YYYY-MM-DD
    return (
        <Modal title="Perpanjang voucher" sub={`${v.name} · ${v.code} · sekarang berlaku s/d ${v.expires}`} onClose={onClose}>
            <Field label="Berlaku sampai" error={form.errors.expires_on}>
                <input type="date" className={inputCls} min={hariIni} value={form.data.expires_on} onChange={(e) => form.setData('expires_on', e.target.value)} />
            </Field>
            <div className="mt-3">
                <Field label="Alasan" error={form.errors.reason}>
                    <input className={inputCls} placeholder="Contoh: permintaan customer, sedang sakit" value={form.data.reason} onChange={(e) => form.setData('reason', e.target.value)} />
                </Field>
            </div>
            <p className="mt-2 text-[12px] text-[#8C8C8C]">Saldo dan sisa pemakaian voucher tetap. Voucher yang sudah kedaluwarsa langsung bisa dipakai lagi.</p>
            <div className="mt-5 grid grid-cols-2 gap-3">
                <Btn type="button" tone="line" onClick={onClose}>Batal</Btn>
                <Btn disabled={!form.data.expires_on || form.data.reason.trim().length < 3 || form.processing} onClick={() => form.put(`/voucher/kode/${v.id}/perpanjang`, { preserveScroll: true, onSuccess: onClose })}>Simpan</Btn>
            </div>
        </Modal>
    );
}

// Gabungkan duplikat: pilih customer tujuan; riwayat dan poin pindah ke tujuan, duplikat dihapus
export function Gabung({ id, name, onClose }: { id: number; name: string; onClose: () => void }) {
    const [q, setQ] = useState('');
    const [hasil, setHasil] = useState<{ id: number; name: string; phone: string | null; member_id: string | null }[]>([]);
    const [tujuan, setTujuan] = useState<{ id: number; name: string } | null>(null);
    const [galat, setGalat] = useState<string | null>(null);

    useEffect(() => {
        const t = setTimeout(() => fetch(`/customer/cari?q=${encodeURIComponent(q)}`, { headers: { Accept: 'application/json' } }).then((r) => r.json()).then((r) => setHasil(r.filter((x: { id: number }) => x.id !== id))), 300);
        return () => clearTimeout(t);
    }, [q]);

    return (
        <Modal title="Gabung duplikat" sub={`${name} akan digabung ke customer tujuan, lalu dihapus`} onClose={onClose}>
            <Field label="Customer tujuan (yang dipertahankan)"><input autoFocus className={inputCls} placeholder="Cari nama atau nomor HP" value={q} onChange={(e) => { setQ(e.target.value); setTujuan(null); }} /></Field>
            <div className="mt-2 max-h-48 space-y-1 overflow-y-auto">
                {hasil.map((r) => (
                    <button key={r.id} type="button" onClick={() => setTujuan(r)} className={`flex w-full items-center justify-between rounded-xl px-4 py-2.5 text-left text-[13px] ${tujuan?.id === r.id ? 'bg-pri-tint' : 'bg-[#F8F8F8]'}`}>
                        <span><b>{r.name}</b> <span className="text-[#8C8C8C]">{hpTampil(r.phone)}</span></span>{r.member_id && <span className="text-[12px] font-semibold text-[#B7791F]">Member</span>}
                    </button>
                ))}
            </div>
            {tujuan && <p className="mt-3 rounded-xl bg-[#FFF4DB] px-4 py-3 text-[13px] text-[#9A6A00]">Poin dan riwayat {name} pindah ke {tujuan.name}, data kosong dilengkapi, lalu {name} dihapus. Tidak bisa dibatalkan.</p>}
            {galat && <p className="mt-2 text-[12px] text-[#E5483B]">{galat}</p>}
            <div className="mt-4 grid grid-cols-2 gap-3">
                <Btn type="button" tone="line" onClick={onClose}>Batal</Btn>
                <Btn disabled={!tujuan} onClick={() => router.post(`/customer/${id}/gabung`, { target_id: tujuan!.id }, { onError: (e) => setGalat(e.target_id ?? 'Gagal menggabung.'), onSuccess: onClose })}>Gabungkan</Btn>
            </div>
        </Modal>
    );
}
