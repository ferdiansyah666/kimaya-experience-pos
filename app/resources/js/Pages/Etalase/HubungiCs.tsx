import { usePage } from '@inertiajs/react';
import { useState, type ReactNode } from 'react';
import { Modal } from '@/Components/ui';

export type Cs = { nama: string; wa: string };
export const waUrl = (hp: string, teks?: string) => `https://wa.me/${hp}${teks ? `?text=${encodeURIComponent(teks)}` : ''}`;

// Urusan akun dan login (lupa sandi, nomor sudah punya akun, ubah data diri): langsung ke nomor admin, bukan CS cabang.
export function HubungiAdmin({ teks, className, children }: { teks: string; className?: string; children: ReactNode }) {
    const wa = usePage<{ waAdmin: string | null }>().props.waAdmin;
    return wa ? <a href={waUrl(wa, teks)} target="_blank" rel="noreferrer" className={className}>{children}</a> : null;
}

// Tombol hubungi CS: pembeli memilih cabang mana yang dihubungi. Hanya satu nomor: langsung ke WhatsApp. Tidak ada nomor: tombol tidak tampil.
// cabang = nama cabang pesanan: langsung ke CS cabang itu, tanpa memilih. Kalau cabang itu belum punya nomor, pembeli tetap bisa memilih cabang lain.
export default function HubungiCs({ teks, cabang, className, label, children }: { teks?: string; cabang?: string; className?: string; label?: string; children: ReactNode }) {
    const semua = usePage<{ cs: Cs[] | null }>().props.cs ?? [];
    const milik = semua.filter((c) => c.nama === cabang);
    const cs = milik.length ? milik : semua;
    const [buka, setBuka] = useState(false);
    if (!cs.length) return null;
    if (cs.length === 1) return <a href={waUrl(cs[0].wa, teks)} target="_blank" rel="noreferrer" aria-label={label} className={className}>{children}</a>;

    return (
        <>
            <button type="button" onClick={() => setBuka(true)} aria-label={label} className={className}>{children}</button>
            {buka && (
                <Modal title="Hubungi CS" sub="Pilih cabang yang ingin dihubungi lewat WhatsApp." onClose={() => setBuka(false)}>
                    <ul className="max-h-[60vh] divide-y divide-garis overflow-y-auto text-left">
                        {cs.map((c) => <li key={c.nama}><a href={waUrl(c.wa, teks)} target="_blank" rel="noreferrer" onClick={() => setBuka(false)} className="flex min-h-[52px] items-center text-[15px] font-medium text-ink hover:text-pri">{c.nama}</a></li>)}
                    </ul>
                </Modal>
            )}
        </>
    );
}
