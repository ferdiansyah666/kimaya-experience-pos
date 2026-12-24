import { Head, Link, useForm } from '@inertiajs/react';
import { useState } from 'react';
import { Badge, Btn, inputCls, Th, zebra } from '@/Components/ui';
import { rp, tglLokal } from '@/lib/format';
import { JENIS, nilaiTeks, TIPE, VoucherLayout, type Tipe } from './shared';

type Baris = {
    baris: number; nama: string; jenis: 'sold' | 'link' | 'personal' | null; tipe: Tipe | null; nilai: number | null; treatment: string; cabang: string; harga: number | null;
    kuota: number | null; mulai: string | null; akhir: string | null; hari: number | null; sampai: string | null; aktif: boolean; salah: string[];
};

const PER = 25;
const tombol = 'grid h-11 place-items-center rounded-full border-[1.5px] border-pri bg-white px-6 text-[14px] font-semibold text-pri';

// Impor/ekspor voucher lewat Excel: Cek file = pratinjau tanpa menyimpan; Simpan baru bisa diklik kalau semua baris benar.
export default function Impor({ baris, gagal }: { baris: Baris[] | null; gagal: string | null }) {
    const { data, setData, post, processing, errors, transform } = useForm<{ file: File | null }>({ file: null });
    const [hal, setHal] = useState(1);
    const [dicek, setDicek] = useState<File | null>(null);   // file yang sedang tampil di pratinjau; ganti file = cek ulang dulu
    const salah = baris?.filter((b) => b.salah.length).length ?? 0;
    const kirim = (simpan: boolean) => {
        transform((d) => ({ ...d, simpan }));
        post('/voucher/impor', { forceFormData: true, preserveState: true, preserveScroll: true, onSuccess: () => { setDicek(data.file); setHal(1); } });
    };
    const tampil = dicek !== null && dicek === data.file;

    return (
        <VoucherLayout sub="Buat banyak voucher sekaligus dari file Excel" action={<Link href="/voucher/template" className={tombol}>Kembali</Link>}>
            <Head title="Impor voucher" />
            <section className="grid gap-8 rounded-3xl bg-white p-6 lg:grid-cols-2">
                <div>
                    <h2 className="text-[17px] font-semibold">Siapkan file</h2>
                    <ol className="mt-3 list-decimal space-y-1.5 pl-5 text-[14px] text-[#5F5F5F]">
                        <li>Unduh format kosong, atau ekspor voucher yang ada lalu ubah isinya.</li>
                        <li>Satu baris untuk satu voucher. Penjelasan tiap kolom ada di sheet Petunjuk.</li>
                        <li>Nama voucher harus baru. Impor tidak mengubah voucher yang sudah ada.</li>
                        <li>Foto voucher diunggah setelahnya lewat Edit.</li>
                    </ol>
                    <div className="mt-5 flex flex-wrap gap-3">
                        <a href="/voucher/impor/format" className={tombol}>Unduh format</a>
                        <a href="/voucher/ekspor" className={tombol}>Ekspor semua voucher</a>
                    </div>
                </div>
                <div>
                    <label htmlFor="file" className="text-[17px] font-semibold">Unggah file</label>
                    <input id="file" type="file" accept=".xlsx" onChange={(e) => setData('file', e.target.files?.[0] ?? null)}
                        className={`${inputCls} mt-3 !h-auto !px-2 py-2 file:mr-3 file:h-9 file:rounded-lg file:border-0 file:bg-[#ECECEC] file:px-4 file:text-[13px] file:font-semibold`} />
                    {errors.file && <p className="mt-2 text-[13px] text-[#E5483B]">{errors.file}</p>}
                    <p className="mt-2 text-[13px] text-[#8C8C8C]">File .xlsx, maksimal 500 voucher. Setelah dicek belum ada yang tersimpan.</p>
                    <Btn className="mt-4" disabled={!data.file || processing} onClick={() => kirim(false)}>Cek file</Btn>
                </div>
            </section>

            {tampil && gagal && <p role="alert" className="mt-5 rounded-2xl bg-[#FDE8E6] p-4 text-[14px] text-[#E5483B]">{gagal}</p>}

            {tampil && baris && baris.length > 0 && (
                <section className="mt-5 rounded-3xl bg-white p-6">
                    <div className="mb-4 flex flex-wrap items-center justify-between gap-3">
                        <div>
                            <h2 className="text-[17px] font-semibold">{baris.length} voucher terbaca</h2>
                            <p className={`text-[13px] ${salah ? 'text-[#E5483B]' : 'text-[#5F5F5F]'}`}>{salah ? `${salah} baris perlu diperbaiki di file, lalu unggah ulang.` : 'Semua baris benar. Periksa isinya, lalu simpan.'}</p>
                        </div>
                        <Btn disabled={!!salah || processing} onClick={() => kirim(true)}>Simpan {baris.length} voucher</Btn>
                    </div>
                    <div className="overflow-x-auto">
                        <table className="w-full border-separate border-spacing-0 text-[13px]">
                            <thead><tr>{['Baris', 'Nama', 'Jenis', 'Tipe', 'Nilai', 'Treatment', 'Cabang', 'Harga jual', 'Kuota', 'Masa jual', 'Masa pakai', 'Hasil cek'].map((h) => <Th key={h} className="!px-3">{h}</Th>)}</tr></thead>
                            <tbody>
                                {baris.slice((hal - 1) * PER, hal * PER).map((b, i) => (
                                    <tr key={b.baris} className={b.salah.length ? 'bg-[#FDE8E6]' : zebra(i)}>
                                        <td className="px-3 py-3 text-[#5F5F5F]">{b.baris}</td>
                                        <td className="min-w-52 px-3 py-3 text-[14px] font-semibold">{b.nama || '-'}{!b.aktif && <span className="font-normal text-[#5F5F5F]"> (nonaktif)</span>}</td>
                                        <td className="whitespace-nowrap px-3 py-3">{b.jenis ? JENIS[b.jenis][0] : '-'}</td>
                                        <td className="whitespace-nowrap px-3 py-3">{b.tipe ? TIPE[b.tipe][0] : '-'}</td>
                                        <td className="whitespace-nowrap px-3 py-3">{b.nilai === null || !b.tipe ? '-' : b.tipe === 'gift' ? rp(b.nilai) : nilaiTeks(b.tipe, b.nilai, null)}</td>
                                        <td className="min-w-44 px-3 py-3">{b.treatment || 'Semua layanan'}</td>
                                        <td className="px-3 py-3">{b.cabang}</td>
                                        <td className="whitespace-nowrap px-3 py-3">{b.harga === null ? '-' : rp(b.harga)}</td>
                                        <td className="px-3 py-3">{b.kuota ?? 'Tanpa batas'}</td>
                                        <td className="whitespace-nowrap px-3 py-3">{b.mulai || b.akhir ? `${b.mulai ? tglLokal(b.mulai, true) : 'Sekarang'} s.d. ${b.akhir ? tglLokal(b.akhir, true) : 'seterusnya'}` : 'Tanpa batas'}</td>
                                        <td className="whitespace-nowrap px-3 py-3">{[b.hari !== null && `${b.hari} hari`, b.sampai && `s.d. ${tglLokal(b.sampai, true)}`].filter(Boolean).join(', ') || '-'}</td>
                                        <td className="min-w-60 px-3 py-3">{b.salah.length ? <ul className="space-y-1 text-[#B3261E]">{b.salah.map((s) => <li key={s}>{s}</li>)}</ul> : <Badge tone="green">Siap</Badge>}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                    {baris.length > PER && (
                        <div className="mt-4 flex items-center justify-end gap-3 text-[13px]">
                            <Btn tone="line" disabled={hal === 1} onClick={() => setHal(hal - 1)}>Sebelumnya</Btn>
                            <span>Halaman {hal} dari {Math.ceil(baris.length / PER)}</span>
                            <Btn tone="line" disabled={hal * PER >= baris.length} onClick={() => setHal(hal + 1)}>Berikutnya</Btn>
                        </div>
                    )}
                </section>
            )}
        </VoucherLayout>
    );
}
