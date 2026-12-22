import { Head, useForm } from '@inertiajs/react';
import { Btn, Field, inputCls } from '@/Components/ui';
import { TokoLayout } from './shared';

type S = { expire_hours: number; bank: string; account_no: string; account_name: string; wa_cs: string };

// Rekening ini yang tampil di halaman pembayaran pembeli. Pastikan sama dengan rekening yang dipantau Moota.
export default function Pengaturan({ s }: { s: S }) {
    const f = useForm({ expire_hours: s.expire_hours, bank: s.bank, account_no: s.account_no, account_name: s.account_name, wa_cs: s.wa_cs });

    return (
        <TokoLayout sub="Rekening tujuan transfer, batas waktu bayar, dan nomor WhatsApp CS.">
            <Head title="Pengaturan Member App" />
            <form onSubmit={(e) => { e.preventDefault(); f.post('/toko/pengaturan', { preserveScroll: true }); }} className="max-w-[640px] space-y-4 rounded-3xl bg-white p-6">
                <div className="grid grid-cols-2 gap-3">
                    <Field label="Bank" error={f.errors.bank}><input className={inputCls} placeholder="BCA" value={f.data.bank} onChange={(e) => f.setData('bank', e.target.value)} /></Field>
                    <Field label="Nomor rekening" error={f.errors.account_no}><input className={inputCls} inputMode="numeric" value={f.data.account_no} onChange={(e) => f.setData('account_no', e.target.value)} /></Field>
                </div>
                <Field label="Atas nama" error={f.errors.account_name}><input className={inputCls} value={f.data.account_name} onChange={(e) => f.setData('account_name', e.target.value)} /></Field>
                <div className="grid grid-cols-2 gap-3">
                    <Field label="Batas waktu bayar (jam)" error={f.errors.expire_hours} hint="Pesanan yang belum dibayar lewat batas ini kedaluwarsa dan stok kembali."><input className={inputCls} inputMode="numeric" value={f.data.expire_hours} onChange={(e) => f.setData('expire_hours', Number(e.target.value.replace(/\D/g, '')))} /></Field>
                    <Field label="WhatsApp CS" error={f.errors.wa_cs} hint="Dipakai tombol bantuan di halaman pembeli, mis. kode hilang."><input className={inputCls} placeholder="0812..." value={f.data.wa_cs} onChange={(e) => f.setData('wa_cs', e.target.value)} /></Field>
                </div>
                <Btn disabled={f.processing} className="!w-48">Simpan</Btn>
            </form>
        </TokoLayout>
    );
}
