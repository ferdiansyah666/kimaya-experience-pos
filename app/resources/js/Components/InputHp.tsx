import { useState } from 'react';
import { Icon, inputCls } from '@/Components/ui';
import { NEGARA, pisahHp, rakitHp } from '@/lib/negara';

// Nomor HP dengan pemilih kode negara (semua negara, bisa dicari). Nilai yang dikirim: Indonesia apa adanya, negara lain "+kode nomor".
// polos = di dalam kolom yang sudah punya bingkai sendiri (halaman member): tanpa border, kelas input dari pemanggil.
export function InputHp({ value, onChange, placeholder, polos, inputClass, onBlur }: { value: string; onChange: (v: string) => void; placeholder?: string; polos?: boolean; inputClass?: string; onBlur?: () => void }) {
    const awal = pisahHp(value);
    const [iso, setIso] = useState(awal.iso);
    const [lokal, setLokal] = useState(awal.lokal);
    const [buka, setBuka] = useState(false);
    const [q, setQ] = useState('');
    const n = NEGARA.find((x) => x.iso === iso)!;
    const cari = q.trim().toLowerCase().replace(/^\+/, '');
    const daftar = NEGARA.filter((x) => !cari || x.nama.toLowerCase().includes(cari) || x.iso.toLowerCase() === cari || x.dial.startsWith(cari));
    const tutup = () => { setBuka(false); setQ(''); };
    // nomor yang diawali "+" (ditempel atau diketik) membawa kodenya sendiri: pemilih pindah ke negaranya, kode dipotong dari kolom nomor
    const ubah = (t: string) => {
        const p = t.trim().startsWith('+') ? pisahHp(t) : { iso, lokal: t };
        setIso(p.iso); setLokal(p.lokal); onChange(rakitHp(p.iso, p.lokal));
    };

    return (
        <div className={`relative flex ${polos ? 'min-w-0 flex-1 items-center gap-2' : ''}`}>
            <button type="button" onClick={() => setBuka(!buka)} className={polos ? 'flex shrink-0 items-center gap-1.5 text-[15px] font-semibold' : 'flex h-11 shrink-0 items-center gap-1.5 rounded-l-xl border border-r-0 border-[#E4E4E4] bg-[#F4F4F4] px-3 text-[14px] font-semibold'}>
                <span className="text-[11px] text-[#8C8C8C]">{n.iso}</span>+{n.dial}
                <svg viewBox="0 0 20 20" className="size-4 text-[#8C8C8C]" fill="none" stroke="currentColor" strokeWidth="2"><path d="m5 8 5 5 5-5" /></svg>
            </button>
            <input inputMode="tel" autoComplete="tel-national" onBlur={onBlur} className={polos ? inputClass : `${inputCls} rounded-l-none`} placeholder={placeholder ?? (iso === 'ID' ? '812 6655 3301' : 'Nomor telepon')} value={lokal} onChange={(e) => ubah(e.target.value)} />
            {buka && (
                <>
                    <div className="fixed inset-0 z-10" onClick={tutup} />
                    <div className="absolute left-0 top-full z-20 mt-1 w-72 rounded-2xl border border-[#E4E4E4] bg-white p-2 shadow-lg">
                        <label className="flex h-10 items-center gap-2 rounded-xl bg-[#F7F7F7] px-3">
                            <Icon name="search" className="size-4 shrink-0 text-[#8C8C8C]" />
                            <input autoFocus value={q} onChange={(e) => setQ(e.target.value)} placeholder="Cari negara atau kode" className="w-full min-w-0 bg-transparent text-[13px] outline-none" />
                        </label>
                        <div className="mt-2 max-h-56 overflow-y-auto">
                            {daftar.map((x) => (
                                <button key={x.iso} type="button" onClick={() => { setIso(x.iso); onChange(rakitHp(x.iso, lokal)); tutup(); }} className={`flex w-full items-center justify-between gap-3 rounded-xl px-3 py-2 text-left text-[13px] hover:bg-pri-tint ${x.iso === iso ? 'bg-pri-tint font-semibold' : ''}`}>
                                    <span className="min-w-0 truncate">{x.nama}</span>
                                    <span className="shrink-0 text-[12px] text-[#8C8C8C]">+{x.dial}</span>
                                </button>
                            ))}
                            {!daftar.length && <p className="py-4 text-center text-[12px] text-[#8C8C8C]">Negara tidak ditemukan.</p>}
                        </div>
                    </div>
                </>
            )}
        </div>
    );
}
