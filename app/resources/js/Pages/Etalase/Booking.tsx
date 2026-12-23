import { Head } from '@inertiajs/react';
import { useState } from 'react';
import { Field, inputCls } from '@/Components/ui';
import { tglLokal } from '@/lib/format';
import { waUrl } from './HubungiCs';
import EtalaseLayout from './Layout';

type Cabang = { id: number; nama: string; wa: string; jam: string | null; layanan: string[] };

// Permintaan jadwal lewat WhatsApp cabang. Tidak disimpan di sistem dan tidak mengecek slot: CS yang memastikan jadwalnya.
export default function Booking({ cabangs, hariIni, nama }: { cabangs: Cabang[]; hariIni: string; nama: string }) {
    const [f, setF] = useState({ cabang: cabangs.length === 1 ? String(cabangs[0].id) : '', layanan: '', tanggal: hariIni, jam: '', nama, catatan: '' });
    const set = (k: keyof typeof f) => (e: React.ChangeEvent<HTMLInputElement | HTMLSelectElement | HTMLTextAreaElement>) => setF({ ...f, [k]: e.target.value });
    const c = cabangs.find((x) => String(x.id) === f.cabang);

    const kirim = (e: React.FormEvent) => {
        e.preventDefault();
        if (!c) return;
        const teks = [`Halo Kimaya ${c.nama.replace(/^Kimaya\s*/, '')}, saya ingin booking treatment.`, '', `Nama: ${f.nama.trim()}`, `Layanan: ${f.layanan}`, `Tanggal: ${tglLokal(f.tanggal, true)}`, `Jam: ${f.jam} WIB`, ...(f.catatan.trim() ? [`Catatan: ${f.catatan.trim()}`] : []), '', 'Apakah jadwal ini tersedia?'].join('\n');
        window.open(waUrl(c.wa, teks), '_blank', 'noopener');
    };

    return (
        <EtalaseLayout>
            <Head title="Booking treatment" />
            <div className="mx-auto max-w-xl">
                <h1 className="text-[26px] font-semibold leading-tight lg:text-[32px]">Booking treatment</h1>
                <p className="mt-2 text-[15px] leading-relaxed text-ink2">Isi jadwal yang Anda inginkan, lalu kirim ke WhatsApp cabang. Jadwal pasti setelah dikonfirmasi CS.</p>
                {cabangs.length === 0 ? <p className="mt-6 rounded-2xl bg-white px-5 py-12 text-center text-[14px] text-mute">Booking lewat WhatsApp belum tersedia. Silakan datang langsung ke cabang Kimaya.</p> : (
                    <form onSubmit={kirim} className="mt-6 space-y-4 rounded-3xl bg-white p-6">
                        <Field label="Cabang" hint={c?.jam ? `Jam buka ${c.jam}` : undefined}>
                            <select required className={inputCls} value={f.cabang} onChange={(e) => setF({ ...f, cabang: e.target.value, layanan: '' })}><option value="">Pilih cabang</option>{cabangs.map((x) => <option key={x.id} value={x.id}>{x.nama}</option>)}</select>
                        </Field>
                        <Field label="Layanan">
                            <select required disabled={!c} className={inputCls} value={f.layanan} onChange={set('layanan')}><option value="">{c ? 'Pilih layanan' : 'Pilih cabang dulu'}</option>{c?.layanan.map((l) => <option key={l}>{l}</option>)}<option>Belum tahu, minta saran CS</option></select>
                        </Field>
                        <div className="grid grid-cols-2 gap-3">
                            <Field label="Tanggal"><input required type="date" min={hariIni} className={inputCls} value={f.tanggal} onChange={set('tanggal')} /></Field>
                            <Field label="Jam"><input required type="time" className={inputCls} value={f.jam} onChange={set('jam')} /></Field>
                        </div>
                        <Field label="Nama"><input required maxLength={100} autoComplete="name" className={inputCls} value={f.nama} onChange={set('nama')} /></Field>
                        <Field label="Catatan (opsional)"><textarea maxLength={300} className={`${inputCls} h-20 py-2`} value={f.catatan} onChange={set('catatan')} placeholder="Misalnya untuk 2 orang, atau punya kode voucher" /></Field>
                        <button className="h-12 w-full rounded-full bg-pri text-[15px] font-semibold text-white">Kirim lewat WhatsApp</button>
                    </form>
                )}
            </div>
        </EtalaseLayout>
    );
}
