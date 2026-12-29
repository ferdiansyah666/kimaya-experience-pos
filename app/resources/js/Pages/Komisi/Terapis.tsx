import { Head, useForm, usePage } from '@inertiajs/react';
import { shortName, type CabangOpt } from '@/Components/CabangScope';
import { Badge, Btn, inputCls, Th, zebra } from '@/Components/ui';
import AppLayout from '@/Layouts/AppLayout';
import { rp } from '@/lib/format';
import { CabangPill } from '@/Pages/Analitik/shared';
import type { SharedProps } from '@/types';

type Nilai = { type: 'percent' | 'fixed'; value: number };
type Terapis = { id: number; name: string; type: Nilai['type'] | null; value: number | null; per_item: number };
type Props = { branches: CabangOpt[]; cabang: number; umum: Nilai | null; terapis: Terapis[] };

const teks = (r: Nilai) => (r.type === 'percent' ? `${r.value}%` : `${rp(r.value)}/unit`);

export default function KomisiTerapis(props: Props) {
    return (
        <AppLayout title="Komisi per terapis" subtitle="Komisi layanan tiap terapis di satu cabang. Yang dikosongkan ikut aturan umum." back={{ href: '/komisi', label: 'Komisi' }}
            action={<CabangPill branches={props.branches} cabang={props.cabang} semua={false} />}>
            <Head title="Komisi per terapis" />
            <Daftar key={props.cabang} {...props} />
        </AppLayout>
    );
}

// key = cabang: ganti cabang membuat form baru dengan isi cabang itu
function Daftar({ branches, cabang, umum, terapis }: Props) {
    const { can } = usePage<SharedProps>().props;
    const { data, setData, put, processing, errors, isDirty, setDefaults, recentlySuccessful } = useForm({
        cabang, persen: Object.fromEntries(terapis.filter((t) => t.type !== 'fixed').map((t) => [t.id, t.value === null ? '' : String(t.value)])) as Record<string, string>,
    });
    const salah = errors as Record<string, string>;
    const labelUmum = umum ? teks(umum) : 'tanpa komisi';
    const simpan = (e: React.FormEvent) => { e.preventDefault(); put('/komisi/terapis', { preserveScroll: true, onSuccess: () => setDefaults() }); };

    return (
        <form onSubmit={simpan} className="rounded-3xl bg-white p-6 lg:max-w-[760px]">
            <h2 className="text-[17px] font-semibold">{shortName(branches.find((b) => b.id === cabang)?.name ?? '')}</h2>
            <p className="mb-4 text-[12px] text-[#8C8C8C]">Aturan umum: {labelUmum}. Berlaku untuk transaksi baru, transaksi lama tidak berubah.</p>
            <div className="overflow-x-auto"><table className="w-full border-separate border-spacing-0 text-[13px]">
                <thead><tr><Th className="w-14">No</Th><Th>Terapis</Th><Th className="w-[160px]">Komisi</Th><Th>Keterangan</Th></tr></thead>
                <tbody>
                    {terapis.length === 0 && <tr><td colSpan={4} className="px-4 py-10 text-center text-[#8C8C8C]">Belum ada terapis aktif di cabang ini.</td></tr>}
                    {terapis.map((t, i) => (
                        <tr key={t.id} className={zebra(i)}>
                            <td className="px-4 py-3 text-[#8C8C8C]">{i + 1}</td>
                            <td className="px-4 py-3 font-bold">{t.name}</td>
                            <td className="px-4 py-3">
                                {t.type === 'fixed' ? <b>{teks(t as Nilai)}</b> : (
                                    <div className="relative">
                                        <input type="number" min={0} max={100} step={1} disabled={!can.komisiKelola} aria-label={`Komisi ${t.name} (persen)`} placeholder={umum?.type === 'percent' ? String(umum.value) : ''} value={data.persen[t.id]} onChange={(e) => setData('persen', { ...data.persen, [t.id]: e.target.value })} className={`${inputCls} pr-10`} />
                                        <span className="absolute right-4 top-3 text-[#8C8C8C]">%</span>
                                    </div>
                                )}
                                {salah[`persen.${t.id}`] && <div className="mt-1 text-[12px] text-[#E5483B]">{salah[`persen.${t.id}`]}</div>}
                            </td>
                            <td className="px-4 py-3">
                                {t.type === 'fixed' ? <span className="text-[#8C8C8C]">Nominal, ubah di Aturan komisi</span> : data.persen[t.id] === '' ? <span className="text-[#8C8C8C]">Ikut umum ({labelUmum})</span> : <Badge tone="blue">Khusus</Badge>}
                                {t.per_item > 0 && <div className="mt-1 text-[11px] text-[#8C8C8C]">{t.per_item} layanan punya aturan sendiri</div>}
                            </td>
                        </tr>
                    ))}
                </tbody>
            </table></div>
            {can.komisiKelola && terapis.length > 0 && (
                <div className="mt-5 flex items-center justify-end gap-4">
                    {recentlySuccessful && <span role="status" className="text-[13px] font-semibold text-[#2EAE74]">Tersimpan</span>}
                    <Btn disabled={processing || !isDirty}>Simpan komisi</Btn>
                </div>
            )}
        </form>
    );
}
