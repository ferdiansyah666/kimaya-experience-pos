import { Head, router, useForm, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { shortName, type CabangOpt } from '@/Components/CabangScope';
import { visit } from '@/Components/Filter';
import { JamInput, Badge, Btn, Field, Icon, inputCls, Modal, Pager, Th, Toggle, zebra } from '@/Components/ui';
import KartuLayout from '@/Layouts/KartuLayout';
import type { Paged, SharedProps } from '@/types';
import { CabangPill } from '@/Pages/Analitik/shared';

type Sel = { tipe: 'kerja' | 'libur' | 'cuti'; jam: string | null };
type Jadwal = { weekday: number; start: string; end: string };
type Status = 'kerja' | 'libur' | 'cuti';
type Tanggal = { date: string; kind: Status; start: string | null; end: string | null; reason: string | null };
type Kategori = 'terapis' | 'cs';
type Terapis = { id: number; name: string; phone: string | null; is_active: number; branch_id: number; category: Kategori; cells: Sel[]; alasan: (string | null)[]; jadwal: Jadwal[]; tanggal: Tanggal[] };
type Props = { therapists: Paged<Terapis>; branches: CabangOpt[]; cabang: number; kategori: Kategori; jumlah: Partial<Record<Kategori, number>>; days: string[]; today: string; prev: string; next: string; tab: 'jam' | 'staf'; tampilan: 'minggu' | 'bulan'; bulan: string };

const HARI = ['Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu', 'Minggu'];
const SINGKAT = ['Sen', 'Sel', 'Rab', 'Kam', 'Jum', 'Sab', 'Min'];
const BULAN = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];
const BULAN_PANJANG = ['Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];
// 'YYYY-MM-DD' dibaca sebagai UTC supaya tidak bergeser oleh zona waktu browser
const tgl = (s: string) => new Date(s + 'T00:00:00Z');
const geser = (s: string, n: number) => new Date(tgl(s).getTime() + n * 864e5).toISOString().slice(0, 10);
const isoHari = (s: string) => ((tgl(s).getUTCDay() + 6) % 7) + 1;   // 1 = Senin ... 7 = Minggu
const hariTgl = (s: string) => `${SINGKAT[isoHari(s) - 1]}, ${tgl(s).getUTCDate()} ${BULAN[tgl(s).getUTCMonth()]}`;
const geserBulan = (ym: string, n: number) => new Date(Date.UTC(+ym.slice(0, 4), +ym.slice(5, 7) - 1 + n, 1)).toISOString().slice(0, 7);
const rentang = (days: string[]) => {
    const a = tgl(days[0]), b = tgl(days[6]);
    return `${a.getUTCDate()}${a.getUTCMonth() !== b.getUTCMonth() ? ' ' + BULAN[a.getUTCMonth()] : ''} - ${b.getUTCDate()} ${BULAN[b.getUTCMonth()]} ${b.getUTCFullYear()}`;
};
const LABEL: Record<Kategori, string> = { terapis: 'Terapis', cs: 'CS' };
const CHIP = { kerja: 'bg-pri-tint text-pri', libur: 'bg-[#EFEFEF] text-[#8C8C8C]', cuti: 'bg-[#FDE8E6] text-[#E5483B]' };

// Tombol status di samping jam: Kerja | Libur | Cuti (sekali klik, warna sama dengan tabel jadwal)
const PILIH: Record<Status, [string, string]> = { kerja: ['Kerja', 'bg-pri text-white'], libur: ['Libur', 'bg-[#5F5F5F] text-white'], cuti: ['Cuti', 'bg-[#E5483B] text-white'] };
function StatusPilih({ nilai, opsi, onChange }: { nilai: Status; opsi: Status[]; onChange: (s: Status) => void }) {
    return (
        <div role="radiogroup" className="inline-flex rounded-full bg-[#EFEFEF] p-0.5">
            {opsi.map((s) => (
                <button type="button" role="radio" aria-checked={nilai === s} key={s} onClick={() => onChange(s)} className={`min-w-[58px] rounded-full px-3 py-1.5 text-[12px] font-semibold transition ${nilai === s ? PILIH[s][1] : 'text-[#5F5F5F] hover:text-[#1F1A16]'}`}>{PILIH[s][0]}</button>
            ))}
        </div>
    );
}

export default function TerapisPage({ therapists, branches, cabang, kategori, jumlah, days, today, prev, next, tab, tampilan, bulan }: Props) {
    const { can } = usePage<SharedProps>().props;
    const [form, setForm] = useState<Terapis | 'baru' | null>(null);
    const [sel, setSel] = useState<{ t: Terapis; i: number } | null>(null);   // sel jadwal yang sedang diubah (grid Jam Kerja)
    const jamTab = tab === 'jam';
    const bulanan = jamTab && tampilan === 'bulan';
    const namaCabang = shortName(branches.find((b) => b.id === cabang)?.name ?? '');
    const nav = 'grid size-8 place-items-center rounded-full text-[16px] hover:bg-white';

    return (
        <KartuLayout
            title="Terapis & CS"
            sub="Jam kerja mingguan, ditimpa jadwal per tanggal (tukar shift, libur, cuti). CS dipilih sebagai CS bertugas di kasir dan mendapat komisi penjualan voucher dan Magic Card."
            action={<><CabangPill branches={branches} cabang={cabang} semua={false} />{can.stafUbah && <Btn onClick={() => setForm('baru')} className="flex items-center gap-2"><Icon name="plus" className="size-4" /> {LABEL[kategori]} baru</Btn>}</>}
        >
            <Head title="Terapis & CS" />
            <div className="mb-4 flex gap-6 border-b border-[#EEE]">
                {([['jam', 'Jam Kerja'], ['staf', 'Anggota Staf']] as const).map(([k, l]) => <button key={k} onClick={() => visit({ tab: k === 'jam' ? null : k })} className={`-mb-px border-b-2 px-1 pb-2 text-[14px] ${tab === k ? 'border-pri font-semibold text-pri' : 'border-transparent text-[#5F5F5F]'}`}>{l}</button>)}
            </div>
            <div className="mb-4 inline-flex rounded-full bg-[#F4F4F4] p-1">
                {(['terapis', 'cs'] as const).map((k) => <button key={k} onClick={() => visit({ kategori: k === 'terapis' ? null : k })} className={`rounded-full px-5 py-1.5 text-[13px] ${kategori === k ? 'bg-white font-semibold text-pri shadow-sm' : 'text-[#5F5F5F]'}`}>{LABEL[k]} ({jumlah[k] ?? 0})</button>)}
            </div>
            <div className="mb-4 flex items-center gap-3">
                {jamTab && (
                    <>
                        <div className="inline-flex rounded-full bg-[#F4F4F4] p-1">
                            {([['minggu', 'Minggu'], ['bulan', 'Bulan']] as const).map(([k, l]) => <button key={k} onClick={() => visit({ tampilan: k === 'bulan' ? 'bulan' : null })} className={`rounded-full px-4 py-1.5 text-[13px] ${tampilan === k ? 'bg-white font-semibold text-pri shadow-sm' : 'text-[#5F5F5F]'}`}>{l}</button>)}
                        </div>
                        <div className="flex items-center rounded-full bg-[#F4F4F4] px-1.5">
                            <button aria-label="Sebelumnya" className={nav} onClick={() => visit({ [bulanan ? 'bulan' : 'minggu']: prev })}>&lsaquo;</button>
                            <span className="w-44 text-center text-[13px] font-semibold">{bulanan ? `${BULAN_PANJANG[+bulan.slice(5, 7) - 1]} ${bulan.slice(0, 4)}` : rentang(days)}</span>
                            <button aria-label="Berikutnya" className={nav} onClick={() => visit({ [bulanan ? 'bulan' : 'minggu']: next })}>&rsaquo;</button>
                        </div>
                        <div className="ml-auto flex gap-4 text-[12px] font-medium text-[#5F5F5F]">
                            {([['kerja', 'Kerja'], ['libur', 'Libur'], ['cuti', 'Cuti']] as const).map(([k, l]) => <span key={k} className="flex items-center gap-1.5"><i className={`size-3 rounded-[3px] border ${k === 'kerja' ? (bulanan ? 'border-pri bg-pri' : 'border-pri bg-pri-tint') : k === 'libur' ? 'border-[#8C8C8C] bg-[#EFEFEF]' : 'border-[#E5483B] bg-[#FDE8E6]'}`} />{l}</span>)}
                        </div>
                    </>
                )}
            </div>

            <div className="overflow-x-auto">
            <table className="w-full border-separate border-spacing-0 text-[13px]">
                <thead>
                    <tr>
                        <Th className="!px-3">No</Th><Th className="!px-3">{LABEL[kategori]}</Th>
                        {jamTab && days.map((d, i) => <Th key={d} className={`!px-1 text-center ${d === today ? '!bg-[#1D4ED8]' : ''}`}>{bulanan ? tgl(d).getUTCDate() : `${SINGKAT[i]} ${tgl(d).getUTCDate()}`}</Th>)}
                        {!jamTab && <Th className="!px-3">No HP</Th>}
                        {!jamTab && can.stafUbah && <Th className="!px-3">Aksi</Th>}
                    </tr>
                </thead>
                <tbody>
                    {therapists.rows.length === 0 && <tr><td colSpan={jamTab ? days.length + 2 : 4} className="px-3 py-10 text-center text-[#8C8C8C]">Belum ada {kategori === 'cs' ? 'CS' : 'terapis'} di cabang ini.</td></tr>}
                    {therapists.rows.map((t, i) => (
                        <tr key={t.id} className={zebra(i)}>
                            <td className="px-3 py-3 text-[#8C8C8C]">{(therapists.page - 1) * therapists.per + i + 1}</td>
                            <td className="whitespace-nowrap px-3 py-3">
                                <div className={`font-semibold ${t.is_active ? '' : 'text-[#8C8C8C]'}`}>{t.name}{!t.is_active && <span className="ml-2 align-middle"><Badge tone="grey">Nonaktif</Badge></span>}</div>
                            </td>
                            {jamTab && (t.is_active ? t.cells.map((c, d) => {
                                const bisa = can.stafUbah && days[d] >= today;   // tanggal lampau hanya dilihat
                                const label = c.jam?.replace(/:/g, '.') ?? (c.tipe === 'cuti' ? 'Cuti' : 'Libur');
                                return (
                                    <td key={d} className={bulanan ? 'px-[2px] py-1.5 text-center' : 'px-[3px] py-2'}>
                                        {bulanan
                                            ? <button type="button" title={`${hariTgl(days[d])}: ${label}`} disabled={!bisa} onClick={() => setSel({ t, i: d })} className={`size-6 rounded-[5px] border ${c.tipe === 'kerja' ? 'border-pri bg-pri' : c.tipe === 'cuti' ? 'border-[#E5483B] bg-[#FDE8E6]' : 'border-[#DADADA] bg-[#EFEFEF]'} ${bisa ? 'hover:ring-2 hover:ring-pri/40' : 'cursor-default'}`} />
                                            : <button type="button" disabled={!bisa} onClick={() => setSel({ t, i: d })} className={`block w-full rounded-[10px] py-2 text-center text-[11px] font-semibold ${CHIP[c.tipe]} ${bisa ? 'hover:ring-2 hover:ring-pri/40' : 'cursor-default'}`}>{label}</button>}
                                    </td>
                                );
                            }) : <td colSpan={days.length} className="px-3 py-3 text-[12px] text-[#8C8C8C]">Tidak dijadwalkan, nonaktif</td>)}
                            {!jamTab && <td className="px-3 py-3 text-[#5F5F5F]">{t.phone ?? '-'}</td>}
                            {!jamTab && can.stafUbah && <td className="px-3 py-3"><button onClick={() => setForm(t)} className="rounded-full border border-[#DADADA] px-3 py-1 text-[12px] font-semibold">Edit</button></td>}
                        </tr>
                    ))}
                </tbody>
            </table>
            </div>
            <Pager total={therapists.total} page={therapists.page} per={therapists.per} noun={`${kategori === 'cs' ? 'CS' : 'terapis'} ${namaCabang}`} />
            <p className="mt-4 rounded-xl bg-pri-tint px-4 py-3 text-[13px] text-pri">Agenda dan kasir memberi peringatan bila terapis dipilih di luar jam kerja, saat libur, atau sedang cuti. Terapis dan CS tidak punya akun login; komisi tetap tercatat atas namanya. CS tidak muncul di pilihan terapis.</p>

            {sel && <SelModal key={`${sel.t.id}-${sel.i}`} t={sel.t} tanggal={days[sel.i]} i={sel.i} onClose={() => setSel(null)} />}
            {form && <TerapisForm key={form === 'baru' ? 'baru' : form.id} terapis={form === 'baru' ? null : form} branches={branches} cabang={cabang} kategori={kategori} today={today} onClose={() => setForm(null)} />}
        </KartuLayout>
    );
}

// Ubah satu sel grid Jam Kerja: Kerja (berjam) / Libur / Cuti pada satu tanggal, atau kembalikan ke pola mingguan
function SelModal({ t, tanggal, i, onClose }: { t: Terapis; tanggal: string; i: number; onClose: () => void }) {
    const c = t.cells[i];
    const [mulai, selesai] = c.jam ? c.jam.split('-') : ['10:00', '18:00'];
    const [kind, setKind] = useState<Status>(c.tipe);
    const [start, setStart] = useState(mulai);
    const [end, setEnd] = useState(selesai);
    const [reason, setReason] = useState(t.alasan[i] ?? '');
    const [galat, setGalat] = useState<string | null>(null);
    const url = `/terapis/${t.id}/jadwal-tanggal`;
    const opt = { preserveScroll: true, onSuccess: onClose, onError: (e: Record<string, string>) => setGalat(e.end ?? e.date ?? 'Gagal menyimpan.') };
    const jam = 'h-9 !w-[72px] rounded-lg border border-[#E4E4E4] px-2 text-center text-[13px] outline-none focus:border-pri';

    return (
        <Modal title={t.name} sub={`${HARI[isoHari(tanggal) - 1]}, ${tgl(tanggal).getUTCDate()} ${BULAN_PANJANG[tgl(tanggal).getUTCMonth()]} ${tgl(tanggal).getUTCFullYear()}`} onClose={onClose}>
            <form onSubmit={(e) => { e.preventDefault(); router.put(url, { date: tanggal, kind, start, end, reason }, opt); }} className="space-y-4">
                <StatusPilih nilai={kind} opsi={['kerja', 'libur', 'cuti']} onChange={setKind} />
                {kind === 'kerja'
                    ? <div className="flex items-center gap-2"><JamInput className={jam} value={start} onChange={setStart} /><span className="text-[#8C8C8C]">-</span><JamInput className={jam} value={end} onChange={setEnd} /></div>
                    : <input placeholder={kind === 'cuti' ? 'Alasan cuti (opsional)' : 'Alasan libur (opsional)'} value={reason} onChange={(e) => setReason(e.target.value)} className="h-9 w-full rounded-lg border border-[#E4E4E4] px-3 text-[13px] outline-none focus:border-pri" />}
                {galat && <p className="text-[12px] text-[#E5483B]">{galat}</p>}
                <button type="button" onClick={() => router.delete(url, { data: { date: tanggal }, ...opt })} className="text-[12px] font-semibold text-pri">Kembalikan ke pola mingguan</button>
                <div className="grid grid-cols-2 gap-3">
                    <Btn type="button" tone="line" onClick={onClose}>Batal</Btn>
                    <Btn>Simpan</Btn>
                </div>
            </form>
        </Modal>
    );
}

function TerapisForm({ terapis, branches, cabang, kategori, today, onClose }: { terapis: Terapis | null; branches: CabangOpt[]; cabang: number; kategori: Kategori; today: string; onClose: () => void }) {
    const { data, setData, post, put, processing, errors } = useForm({
        name: terapis?.name ?? '', phone: terapis?.phone ?? '', branch_id: String(terapis?.branch_id ?? cabang), category: terapis?.category ?? kategori, is_active: terapis ? !!terapis.is_active : true,
        // baris Senin..Minggu (bisa dihapus/ditambah); terapis baru: Senin-Sabtu 10.00-18.00, Minggu libur
        jadwal: HARI.map((_, i) => {
            const j = terapis?.jadwal.find((x) => x.weekday === i + 1);
            return { weekday: i + 1, aktif: terapis ? !!j : i < 6, start: j?.start ?? '10:00', end: j?.end ?? '18:00' };
        }),
        // jadwal per tanggal (mendatang), menimpa mingguan
        tanggal: (terapis?.tanggal ?? []).map((l) => ({ date: l.date, kind: l.kind, start: l.start ?? '10:00', end: l.end ?? '18:00', reason: l.reason ?? '' })),
    });
    const [mode, setMode] = useState<'mingguan' | 'bulanan' | 'rentang'>('mingguan');
    const [bulan, setBulan] = useState(today.slice(0, 7));
    const [dari, setDari] = useState(today);
    const [sampai, setSampai] = useState(geser(today, 6));

    // ---- mingguan
    const hari = (i: number, patch: Partial<(typeof data.jadwal)[number]>) => setData('jadwal', data.jadwal.map((h, j) => (j === i ? { ...h, ...patch } : h)));
    const salin = () => setData('jadwal', data.jadwal.map((h) => (h.aktif ? { ...h, start: data.jadwal[0].start, end: data.jadwal[0].end } : h)));
    // hari berikut yang belum ada: setelah baris terakhir, kalau tidak ada lagi ambil yang paling awal
    const kosong = [1, 2, 3, 4, 5, 6, 7].filter((w) => !data.jadwal.some((h) => h.weekday === w));
    const hariBaru = kosong.find((w) => w > (data.jadwal[data.jadwal.length - 1]?.weekday ?? 0)) ?? kosong[0];
    const tambahHari = () => setData('jadwal', [...data.jadwal, { weekday: hariBaru, aktif: true, start: data.jadwal[0]?.start ?? '10:00', end: data.jadwal[0]?.end ?? '18:00' }].sort((a, b) => a.weekday - b.weekday));

    // ---- per tanggal: Bulanan dan Rentang memakai data yang sama, hanya beda jendela tampilan
    const [awal, akhir] = mode === 'bulanan' ? [`${bulan}-01`, geser(`${geserBulan(bulan, 1)}-01`, -1)] : [dari, sampai];
    const terlihat = data.tanggal.map((t, i) => ({ ...t, i })).filter((t) => t.date >= awal && t.date <= akhir);
    let tglBaru = terlihat.length ? geser(terlihat[terlihat.length - 1].date, 1) : awal < today ? today : awal;
    while (data.tanggal.some((t) => t.date === tglBaru)) tglBaru = geser(tglBaru, 1);
    const bisaTambahTgl = mode === 'rentang' || tglBaru <= akhir;   // Bulanan berhenti di akhir bulan; Rentang memperpanjang "s/d"
    const tambahTanggal = () => {
        const w = data.jadwal.find((h) => h.weekday === isoHari(tglBaru) && h.aktif);   // jam awal ikut jadwal mingguan hari itu
        setData('tanggal', [...data.tanggal, { date: tglBaru, kind: 'kerja' as Status, start: w?.start ?? '10:00', end: w?.end ?? '18:00', reason: '' }].sort((a, b) => a.date.localeCompare(b.date)));
        if (mode === 'rentang' && tglBaru > sampai) setSampai(tglBaru);
    };
    const ubahTgl = (i: number, patch: Partial<(typeof data.tanggal)[number]>) => setData('tanggal', data.tanggal.map((t, j) => (j === i ? { ...t, ...patch } : t)));
    const simpan = (e: React.FormEvent) => {
        e.preventDefault();
        const opt = { preserveScroll: true, onSuccess: onClose };
        terapis ? put(`/terapis/${terapis.id}`, opt) : post('/terapis', opt);
    };
    const jam = 'h-9 w-28 rounded-lg border border-[#E4E4E4] px-2 text-center text-[13px] outline-none focus:border-pri disabled:bg-[#F7F7F7]';
    const err = (k: string) => errors[k as keyof typeof errors];
    const jamDua = (start: string, end: string, set: (p: { start?: string; end?: string }) => void) => (
        <div className="flex items-center gap-2">
            <JamInput className={`${jam} !w-[62px]`} value={start} onChange={(v) => set({ start: v })} />
            <span className="text-[#8C8C8C]">-</span>
            <JamInput className={`${jam} !w-[62px]`} value={end} onChange={(v) => set({ end: v })} />
        </div>
    );
    const baris = 'grid grid-cols-[96px_minmax(0,1fr)_auto_28px] items-center gap-3 rounded-xl px-3 py-2 odd:bg-[#F9F9F9]';
    const hapus = (onClick: () => void) => <button type="button" aria-label="Hapus baris" onClick={onClick} className="grid size-7 place-items-center rounded-full text-[#8C8C8C] hover:bg-[#EEE] hover:text-[#E5483B]"><Icon name="close" className="size-4" /></button>;
    const tambah = (label: string, onClick: () => void, disabled = false) => (
        <button type="button" onClick={onClick} disabled={disabled} className="mt-2 flex w-full items-center justify-center gap-2 rounded-xl border-[1.5px] border-dashed border-[#C9D3F5] py-2.5 text-[13px] font-semibold text-pri hover:bg-pri-tint disabled:border-[#E4E4E4] disabled:text-[#B0B0B0] disabled:hover:bg-transparent">
            <Icon name="plus" className="size-4" /> {label}
        </button>
    );
    const navBtn = 'grid size-8 place-items-center rounded-full text-[16px] hover:bg-white disabled:opacity-30';

    return (
        <Modal lebar title={terapis ? `Edit ${LABEL[terapis.category]}` : `${LABEL[kategori]} baru`} sub={terapis ? `${terapis.name} · ${branches.find((b) => b.id === terapis.branch_id)?.name ?? ''}` : 'Jam kerja dan libur bisa diubah kapan saja'} onClose={onClose}>
            <form onSubmit={simpan} className="space-y-3">
                <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                    <Field label="Nama" error={errors.name}><input className={inputCls} value={data.name} onChange={(e) => setData('name', e.target.value)} /></Field>
                    <Field label="No HP" error={errors.phone}><input className={inputCls} value={data.phone} onChange={(e) => setData('phone', e.target.value)} /></Field>
                    <Field label="Cabang" error={errors.branch_id}>
                        <select className={inputCls} value={data.branch_id} onChange={(e) => setData('branch_id', e.target.value)}>{branches.map((b) => <option key={b.id} value={b.id}>{shortName(b.name)}</option>)}</select>
                    </Field>
                    <Field label="Kategori" error={errors.category}>
                        <div className="flex rounded-xl bg-[#F4F4F4] p-1">
                            {(['terapis', 'cs'] as const).map((k) => <button type="button" key={k} onClick={() => setData('category', k)} className={`flex-1 rounded-lg py-2 text-[13px] ${data.category === k ? 'bg-white font-semibold text-pri shadow-sm' : 'text-[#5F5F5F]'}`}>{LABEL[k]}</button>)}
                        </div>
                    </Field>
                    <div>
                        <span className="text-[13px] font-medium">Status</span>
                        <div className="mt-3.5 flex items-center gap-3"><Toggle on={data.is_active} onChange={(v) => setData('is_active', v)} /><span className="text-[13px]">{data.is_active ? 'Aktif, bisa dipilih di kasir' : 'Nonaktif, tidak bisa dipilih'}</span></div>
                    </div>
                </div>

                <div className="border-t border-[#EEE] pt-4">
                    <div className="mb-3 flex flex-wrap items-center justify-between gap-3">
                        <span className="text-[15px] font-semibold">Jadwal kerja</span>
                        <div className="inline-flex rounded-full bg-[#F4F4F4] p-1">
                            {([['mingguan', 'Mingguan'], ['bulanan', 'Bulanan'], ['rentang', 'Rentang tanggal']] as const).map(([k, l]) => (
                                <button type="button" key={k} onClick={() => setMode(k)} className={`rounded-full px-4 py-1.5 text-[13px] ${mode === k ? 'bg-white font-semibold text-pri shadow-sm' : 'text-[#5F5F5F]'}`}>{l}</button>
                            ))}
                        </div>
                    </div>

                    {mode === 'mingguan' ? (
                        <>
                            <div className="mb-2 flex items-center justify-between text-[12px] text-[#8C8C8C]">
                                <span>Pola dasar tiap minggu. Hari yang tidak ada di daftar dianggap libur rutin.</span>
                                {data.jadwal.length > 1 && <button type="button" onClick={salin} className="font-semibold text-pri">Salin jam baris pertama ke semua</button>}
                            </div>
                            <div className="space-y-1">
                                {data.jadwal.map((h, i) => (
                                    <div key={h.weekday}>
                                        <div className={baris}>
                                            <span className={`text-[13px] font-semibold ${h.aktif ? '' : 'text-[#8C8C8C]'}`}>{HARI[h.weekday - 1]}</span>
                                            {h.aktif ? jamDua(h.start, h.end, (p) => hari(i, p)) : <span className="text-[13px] text-[#8C8C8C]">Libur rutin</span>}
                                            <StatusPilih nilai={h.aktif ? 'kerja' : 'libur'} opsi={['kerja', 'libur']} onChange={(s) => hari(i, { aktif: s === 'kerja' })} />
                                            {hapus(() => setData('jadwal', data.jadwal.filter((_, j) => j !== i)))}
                                        </div>
                                        {err(`jadwal.${i}.end`) && <p className="ml-[108px] text-[12px] text-[#E5483B]">{err(`jadwal.${i}.end`)}</p>}
                                    </div>
                                ))}
                                {data.jadwal.length === 0 && <p className="rounded-xl bg-[#F9F9F9] px-3 py-4 text-center text-[13px] text-[#8C8C8C]">Belum ada hari kerja. Semua hari dianggap libur.</p>}
                            </div>
                            {hariBaru && tambah(`Tambah hari ${HARI[hariBaru - 1]}`, tambahHari)}
                        </>
                    ) : (
                        <>
                            <div className="mb-2 flex flex-wrap items-center justify-between gap-2">
                                {mode === 'bulanan' ? (
                                    <div className="flex items-center rounded-full bg-[#F4F4F4] px-1.5">
                                        <button type="button" aria-label="Bulan sebelumnya" className={navBtn} disabled={bulan <= today.slice(0, 7)} onClick={() => setBulan(geserBulan(bulan, -1))}>&lsaquo;</button>
                                        <span className="w-36 text-center text-[13px] font-semibold">{BULAN_PANJANG[+bulan.slice(5, 7) - 1]} {bulan.slice(0, 4)}</span>
                                        <button type="button" aria-label="Bulan berikutnya" className={navBtn} onClick={() => setBulan(geserBulan(bulan, 1))}>&rsaquo;</button>
                                    </div>
                                ) : (
                                    <div className="flex items-center gap-2 text-[13px]">
                                        <span className="text-[#8C8C8C]">Dari</span>
                                        <input type="date" min={today} value={dari} onChange={(e) => { setDari(e.target.value); if (e.target.value > sampai) setSampai(e.target.value); }} className="h-9 rounded-lg border border-[#E4E4E4] px-2 outline-none focus:border-pri" />
                                        <span className="text-[#8C8C8C]">s/d</span>
                                        <input type="date" min={dari} value={sampai} onChange={(e) => setSampai(e.target.value)} className="h-9 rounded-lg border border-[#E4E4E4] px-2 outline-none focus:border-pri" />
                                    </div>
                                )}
                                <span className="text-[12px] text-[#8C8C8C]">Tanggal di sini menimpa jadwal mingguan. Yang tidak diisi ikut mingguan.</span>
                            </div>
                            <div className="max-h-[340px] space-y-1 overflow-y-auto">
                                {terlihat.map((t) => (
                                    <div key={t.date}>
                                        <div className={baris}>
                                            <span className="text-[13px] font-semibold">{hariTgl(t.date)}</span>
                                            {t.kind === 'kerja'
                                                ? jamDua(t.start, t.end, (p) => ubahTgl(t.i, p))
                                                : <input placeholder={t.kind === 'cuti' ? 'Alasan cuti (opsional)' : 'Alasan libur (opsional)'} value={t.reason} onChange={(e) => ubahTgl(t.i, { reason: e.target.value })} className="h-9 w-full rounded-lg border border-[#E4E4E4] px-3 text-[13px] outline-none focus:border-pri" />}
                                            <StatusPilih nilai={t.kind} opsi={['kerja', 'libur', 'cuti']} onChange={(s) => ubahTgl(t.i, { kind: s })} />
                                            {hapus(() => setData('tanggal', data.tanggal.filter((_, j) => j !== t.i)))}
                                        </div>
                                        {(err(`tanggal.${t.i}.end`) || err(`tanggal.${t.i}.date`)) && <p className="ml-[108px] text-[12px] text-[#E5483B]">{err(`tanggal.${t.i}.end`) ?? 'Tanggal harus hari ini atau setelahnya dan tidak boleh ganda.'}</p>}
                                    </div>
                                ))}
                                {terlihat.length === 0 && <p className="rounded-xl bg-[#F9F9F9] px-3 py-4 text-center text-[13px] text-[#8C8C8C]">Belum ada jadwal khusus {mode === 'bulanan' ? 'di bulan ini' : 'di rentang ini'}. Semua tanggal ikut jadwal mingguan.</p>}
                            </div>
                            {tambah(bisaTambahTgl ? `Tambah tanggal ${hariTgl(tglBaru)}` : 'Bulan ini sudah terisi sampai akhir', tambahTanggal, !bisaTambahTgl)}
                        </>
                    )}
                </div>

                <div className="grid grid-cols-2 gap-3 pt-2">
                    <Btn type="button" tone="line" onClick={onClose}>Batal</Btn>
                    <Btn disabled={processing}>{terapis ? 'Simpan perubahan' : 'Simpan terapis'}</Btn>
                </div>
            </form>
        </Modal>
    );
}
