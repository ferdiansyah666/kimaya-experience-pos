import { Link, router, usePage } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import { JamInput, Badge, Btn, Field, Icon, inputCls, Modal } from '@/Components/ui';
import { hpTampil, rp } from '@/lib/format';
import type { SharedProps } from '@/types';
import { CustomerForm } from '../Customer/Modals';
import PilihLayanan from './PilihLayanan';
import { bahanDi, bahanLengkap, durasiStr, jamStr, setBahanDi, ST, STATUS_TERAPIS, SUMBER, tglPanjang, type Detail, type FormData, type GrupBahan, type Paket, type Terapis, type Varian } from './shared';

// Satu dropdown per kelompok bahan pilihan (Bahan 1, Bahan 2, ...); kosong = "kosong" (pilih nanti / wajib dipilih)
function PilihBahan({ pilihan, value, onChange, kosong, className = inputCls }: { pilihan: GrupBahan[]; value: string[]; onChange: (v: string[]) => void; kosong: string; className?: string }) {
    return (
        <div className="space-y-2">
            {pilihan.map((g) => (
                <select key={g.group} className={className} value={bahanDi(value, g)} onChange={(e) => onChange(setBahanDi(value, g, e.target.value))} aria-label={`Bahan ${g.group}`}>
                    <option value="">{pilihan.length > 1 ? `Bahan ${g.group} (${kosong})` : `Bahan (${kosong})`}</option>
                    {g.items.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}
                </select>
            ))}
        </div>
    );
}

// Terapis tambahan untuk treatment yang dikerjakan 2+ terapis: satu dropdown per terapis. Terapis utama dan yang sudah dipilih
// tidak bisa dipilih lagi; "" = baris yang belum diisi (diabaikan saat dikirim). ujung = lebar kolom tombol hapus agar sejajar.
function TerapisTambahan({ terapis, utama, value, onChange, cls, ujung = 'shrink-0' }: { terapis: { id: number; name: string }[]; utama: string; value: string[]; onChange: (v: string[]) => void; cls: string; ujung?: string }) {
    const sisa = terapis.filter((t) => String(t.id) !== utama);
    return (
        <>
            {value.map((v, k) => (
                <div key={k} className="mt-2 flex items-center gap-3">
                    <select className={`${cls} flex-1`} value={v} aria-label={`Terapis tambahan ${k + 1}`} onChange={(e) => onChange(value.map((x, n) => (n === k ? e.target.value : x)))}>
                        <option value="">Pilih terapis</option>
                        {sisa.map((t) => <option key={t.id} value={t.id} disabled={value.includes(String(t.id)) && String(t.id) !== v}>{t.name}</option>)}
                    </select>
                    <div className={`flex justify-end ${ujung}`}><button type="button" onClick={() => onChange(value.filter((_, n) => n !== k))} title="Hapus terapis tambahan" aria-label="Hapus terapis tambahan" className="grid size-8 place-items-center rounded-full bg-[#F4F4F4] text-[#5F5F5F] hover:text-[#E5483B]"><Icon name="close" className="size-4" /></button></div>
                </div>
            ))}
            {utama && value.length < Math.min(5, sisa.length) && <button type="button" onClick={() => onChange([...value, ''])} className="mt-2 text-[12px] font-semibold text-pri">+ Terapis</button>}
        </>
    );
}

// Panel geser dari kanan (detail agenda dan agenda baru), klik latar untuk menutup
const Panel = ({ title, sub, onClose, children }: { title: string; sub?: string; onClose: () => void; children: React.ReactNode }) => (
    <div className="fixed inset-0 z-40 flex justify-end bg-[#1F1A1666]" onMouseDown={(e) => e.target === e.currentTarget && onClose()}>
        <div className="flex h-full w-[480px] max-w-full flex-col overflow-y-auto bg-white p-6 shadow-2xl">
            <div className="flex items-start justify-between">
                <div><h2 className="text-[22px] font-semibold">{title}</h2>{sub && <p className="text-[13px] text-[#8C8C8C]">{sub}</p>}</div>
                <button onClick={onClose} className="grid size-9 place-items-center rounded-full bg-[#F4F4F4] text-[#5F5F5F]" aria-label="Tutup"><Icon name="close" className="size-4" /></button>
            </div>
            {children}
        </div>
    </div>
);

// Tombol ikon kecil (aksi per layanan / jadwal); nama aksi lewat tooltip dan aria-label
const IconBtn = ({ icon, label, onClick, merah }: { icon: string; label: string; onClick: () => void; merah?: boolean }) => (
    <button type="button" onClick={onClick} title={label} aria-label={label} className={`grid size-8 place-items-center rounded-full ${merah ? 'bg-[#FDE8E6] text-[#E5483B]' : 'bg-[#F4F4F4] text-[#5F5F5F] hover:text-pri'}`}><Icon name={icon} className="size-4" /></button>
);

const sumberLabel = (s: string) => (s === 'kasir' ? 'Kasir' : SUMBER.find(([k]) => k === s)?.[1] ?? s);

// ------------------------------------------------------------------ detail agenda (desain 03b)

// Isi paket (package_id sama, berurutan karena ditambah sekaligus) digabung jadi satu kelompok: ditampilkan satu kartu, tidak bisa diedit/dihapus satuan.
const kelompokkanBundle = (items: Detail['items']): Detail['items'][number][][] =>
    items.reduce<Detail['items'][number][][]>((grp, i) => {
        const akhir = grp[grp.length - 1];
        if (i.package_id && akhir?.[0].package_id === i.package_id) akhir.push(i);
        else grp.push([i]);

        return grp;
    }, []);

export function DetailPanel({ s, form, onClose }: { s: Detail; form: FormData | null; onClose: () => void }) {
    const { can, auth } = usePage<SharedProps>().props;
    const [modal, setModal] = useState<'batal' | 'hapus' | 'layanan' | 'mulai' | 'jadwal' | 'editCust' | 'gantiCust' | null>(null);
    const [hapus, setHapus] = useState<Detail['items'][number] | null>(null);
    const [hapusBundle, setHapusBundle] = useState<Detail['items'] | null>(null);
    const [ubah, setUbah] = useState<Detail['items'][number] | null>(null);
    const [ubahJam, setUbahJam] = useState<Detail['items'][number] | null>(null);
    const [gantiTerapis, setGantiTerapis] = useState<Detail['items'][number] | null>(null);
    const buka = s.status === 'booked' || s.status === 'arrived' || s.status === 'in_progress';
    const tutup = s.status === 'cancelled' || s.status === 'no_show';
    const maju = s.status === 'booked' ? 'Tandai hadir' : s.status === 'arrived' ? 'Mulai dikerjakan' : s.status === 'in_progress' && s.dibayar ? 'Tandai selesai' : null;
    const kurang = s.items.filter((i) => !bahanLengkap(i.bahan.map(String), i.pilihan));   // layanan yang bahannya belum dipilih: wajib diisi sebelum Mulai dikerjakan
    const langkah = tutup ? s.logs.map((l) => l.status) : (['booked', 'arrived', 'in_progress', 'done'] as const);
    const catatWa = () => router.post(`/agenda/${s.id}/wa`, { jenis: s.waJenis }, { preserveScroll: true, preserveState: true });
    const [proses, setProses] = useState(false);   // tombol maju dikunci selama permintaan jalan: ketukan dobel tidak terkirim dua kali
    const kirimMaju = () => router.post(`/agenda/${s.id}/maju`, {}, { preserveScroll: true, onStart: () => setProses(true), onFinish: () => setProses(false) });

    return (
        <Panel title="Detail agenda" sub={`${s.number} · ${sumberLabel(s.source)}`} onClose={onClose}>
            <div className="mt-2 flex items-center justify-between gap-2">
                <div className="flex gap-2"><Badge tone={ST[s.status].tone}>{ST[s.status].label}</Badge>{s.bayar && <Badge tone="red">Belum dibayar</Badge>}{s.dibayar && <Badge tone="green">Sudah dibayar</Badge>}{s.faktur && <Link href={`/customer/faktur/${s.faktur.id}`} className="self-center text-[12px] font-semibold text-pri underline">{s.faktur.invoice_no}</Link>}</div>
                <div className="flex gap-2">
                    {can.agendaUbah && buka && s.status !== 'in_progress' && !s.dibayar && <IconBtn icon="batal" label="Batalkan agenda" merah onClick={() => setModal('batal')} />}
                    {can.agendaUbah && <IconBtn icon="trash" label="Hapus agenda" merah onClick={() => setModal('hapus')} />}
                </div>
            </div>

            <div className="mt-4 flex items-start justify-between gap-3 rounded-2xl bg-[#F8F8F8] p-4">
                <div className="min-w-0">
                    <div className="flex items-center gap-2"><span className="text-[17px] font-semibold">{s.customer.name}</span>{s.customer.member && <Badge tone="gold">Member</Badge>}</div>
                    <div className="text-[13px] text-[#5F5F5F]">{hpTampil(s.customer.phone)} · kunjungan ke-{s.customer.kunjungan}</div>
                    {s.customer.notes && <div className="mt-1 text-[13px] text-[#E5483B]">Catatan: {s.customer.notes}</div>}
                </div>
                <div className="flex shrink-0 gap-2">
                    {can.customerUbah && <IconBtn icon="edit" label="Edit data customer" onClick={() => setModal('editCust')} />}
                    {can.agendaUbah && buka && !s.dibayar && <IconBtn icon="user" label="Ganti customer" onClick={() => setModal('gantiCust')} />}
                </div>
            </div>

            <div className="mt-4 flex items-center justify-between gap-3 rounded-2xl border border-[#E4E4E4] px-4 py-3">
                <div className="flex min-w-0 items-center gap-3">
                    <span className="grid size-9 shrink-0 place-items-center rounded-full bg-pri-tint text-pri"><Icon name="agenda" className="size-4" /></span>
                    <div className="min-w-0">
                        <div className="truncate text-[14px] font-semibold">{tglPanjang(s.tgl)}</div>
                        <div className="text-[12px] text-[#8C8C8C]">{s.items.length ? `${s.items[0].jam.split(' - ')[0]} - ${s.items[s.items.length - 1].jam.split(' - ')[1]}` : ''}</div>
                    </div>
                </div>
                {can.agendaUbah && (s.status === 'booked' || s.status === 'arrived') && <IconBtn icon="agenda" label="Reschedule: ubah hari dan jam" onClick={() => setModal('jadwal')} />}
            </div>

            <div className="mt-4 text-[14px] font-semibold">Layanan</div>
            <div className="mt-2 space-y-2">
                {kelompokkanBundle(s.items).map((grp) => grp.length > 1 ? (
                    // isi paket: satu kartu, tidak ada tombol ubah/hapus per layanan (lihat kelompokkanBundle)
                    <div key={grp[0].id} className="rounded-2xl border border-[#E4E4E4] px-4 py-3">
                        <div className="flex items-center gap-2 text-[12px] font-semibold text-pri"><span className="rounded-full bg-pri-tint px-2 py-0.5">Bundle</span><span className="text-[#8C8C8C]">{grp[0].paket_nama} · diubah/dihapus bersama</span></div>
                        <div className="mt-2 divide-y divide-[#F0F0F0]">
                            {grp.map((i) => (
                                <div key={i.id} className="flex items-start justify-between gap-3 py-2 first:pt-0 last:pb-0">
                                    <div className="min-w-0">
                                        <div className="text-[15px] font-semibold">{i.service} {i.durasi} menit{i.opsi.length > 0 && ` · ${i.opsi.join(', ')}`}</div>
                                        <div className="text-[12px] text-[#8C8C8C]">{tutup ? 'Terapis dilepas' : i.terapis} · {i.jam}</div>
                                        {i.bentrok.length > 0 && <div className="mt-1 text-[12px] text-[#B7791F]">Bentrok dengan {i.bentrok.join(', ')}</div>}
                                    </div>
                                    {can.agendaUbah && !tutup && (
                                        <div className="flex shrink-0 gap-2">
                                            <IconBtn icon="clock" label="Ubah jam" onClick={() => setUbahJam(i)} />
                                            {buka && form && <IconBtn icon="user" label="Atur terapis" onClick={() => setGantiTerapis(i)} />}
                                        </div>
                                    )}
                                </div>
                            ))}
                        </div>
                        <div className="mt-2 flex items-center justify-between border-t border-[#F0F0F0] pt-3">
                            <span className="text-[15px] font-semibold">{rp(grp.reduce((n, i) => n + i.price, 0))}</span>
                            {can.agendaUbah && buka && !s.dibayar && s.items.length > grp.length && <IconBtn icon="trash" label="Hapus bundle" merah onClick={() => setHapusBundle(grp)} />}
                        </div>
                    </div>
                ) : (() => {
                    const i = grp[0];
                    const bisaUbah = can.agendaUbah && buka && form && (!s.dibayar || (form.variants.find((v) => v.id === i.variant_id)?.pilihan.length ?? 0) > 0);   // sudah dibayar: hanya bahan, jadi tombol hanya bila ada pilihan bahan
                    const aksi = (can.agendaUbah && !tutup) || bisaUbah || (can.agendaUbah && buka && form);
                    return (
                        <div key={i.id} className="rounded-2xl border border-[#E4E4E4] px-4 py-3">
                            <div className="flex items-start justify-between gap-3">
                                <div className="min-w-0">
                                    <div className="text-[15px] font-semibold">{i.service} {i.durasi} menit{i.opsi.length > 0 && ` · ${i.opsi.join(', ')}`}</div>
                                    <div className="text-[12px] text-[#8C8C8C]">{tutup ? 'Terapis dilepas' : i.terapis} · {i.jam}</div>
                                </div>
                                <span className="shrink-0 text-[15px] font-semibold">{rp(i.price)}</span>
                            </div>
                            {i.bentrok.length > 0 && <div className="mt-1 text-[12px] text-[#B7791F]">Bentrok dengan {i.bentrok.join(', ')}</div>}
                            {aksi && (
                                <div className="mt-3 flex justify-end gap-2 border-t border-[#F0F0F0] pt-3">
                                    {bisaUbah && <IconBtn icon="edit" label={s.dibayar ? (i.bahan.length ? 'Ganti bahan' : 'Pilih bahan') : 'Ubah layanan'} onClick={() => setUbah(i)} />}
                                    {can.agendaUbah && !tutup && <IconBtn icon="clock" label="Ubah jam" onClick={() => setUbahJam(i)} />}
                                    {can.agendaUbah && buka && form && <IconBtn icon="user" label="Atur terapis" onClick={() => setGantiTerapis(i)} />}
                                    {can.agendaUbah && buka && !s.dibayar && s.items.length > 1 && <IconBtn icon="trash" label="Hapus layanan" merah onClick={() => setHapus(i)} />}
                                </div>
                            )}
                        </div>
                    );
                })())}
                {can.agendaUbah && buka && form && !s.dibayar && (
                    <button type="button" onClick={() => setModal('layanan')} className="flex h-11 w-full items-center justify-center gap-2 rounded-2xl border border-dashed border-[#C9C9C9] text-[13px] font-semibold text-[#5F5F5F] hover:border-pri hover:text-pri"><Icon name="plus" className="size-4" />Tambah layanan</button>
                )}
            </div>
            <div className="mt-3 flex items-center justify-between"><span className="text-[14px]">Total layanan</span><span className="text-[18px] font-semibold">{rp(s.total)}</span></div>
            <div className="text-[11px] text-[#8C8C8C]">belum termasuk diskon member, service charge, dan pajak</div>
            {s.notes && <div className="mt-3 rounded-2xl bg-[#F8F8F8] px-4 py-3 text-[13px]">{s.notes}</div>}

            <div className="mt-5 text-[14px] font-semibold">Riwayat status</div>
            <ol className="mt-2 space-y-3">
                {langkah.map((st) => {
                    const l = s.logs.find((x) => x.status === st);
                    return (
                        <li key={st} className="flex items-center gap-3 text-[13px]">
                            <span className={`grid size-5 shrink-0 place-items-center rounded-full ${l ? (tutup && st === s.status ? 'bg-[#E5483B]' : 'bg-pri') : 'bg-[#DADADA]'} text-white`}>{l && <Icon name="check" className="size-3.5" />}</span>
                            <span className={`w-24 ${l ? 'font-semibold' : 'text-[#8C8C8C]'}`}>{ST[st].label}</span>
                            <span className="text-[#8C8C8C]">{l ? `${l.jam}${l.oleh ? ` · oleh ${l.oleh}` : ''}` : 'belum'}</span>
                        </li>
                    );
                })}
            </ol>
            {tutup && s.alasan && <div className="mt-2 text-[13px] text-[#E5483B]">Alasan: {s.alasan}</div>}

            {can.agendaUbah && (
                <div className="mt-6 space-y-3">
                    {s.wa && <a href={s.wa} target="_blank" rel="noreferrer" onClick={catatWa} className="grid h-12 place-items-center rounded-2xl bg-[#E3F6EC] text-[14px] font-semibold text-[#2EAE74]">{s.waJenis === 'konfirmasi' ? 'Kirim WA konfirmasi' : 'Kirim WA pengingat'}</a>}
                    <div className="grid grid-cols-2 gap-3">
                        {maju && <button disabled={proses} onClick={() => (s.status === 'arrived' && kurang.length > 0 ? setModal('mulai') : kirimMaju())} className="h-12 rounded-full border border-pri text-[14px] font-semibold text-pri disabled:opacity-60">{maju}</button>}
                        {s.bayar && auth.user?.role === 'cs' && <a href={`/kasir?agenda=${s.id}`} className="grid h-12 place-items-center rounded-full bg-pri text-[14px] font-semibold text-white">Bayar</a>}
                    </div>
                </div>
            )}

            {modal === 'batal' && <BatalModal s={s} onClose={() => setModal(null)} />}
            {modal === 'hapus' && <HapusAgendaModal s={s} onClose={() => setModal(null)} />}
            {hapus && <HapusLayananModal s={s} item={hapus} onClose={() => setHapus(null)} />}
            {hapusBundle && <HapusBundleModal s={s} grp={hapusBundle} onClose={() => setHapusBundle(null)} />}
            {modal === 'mulai' && <MulaiModal s={s} items={kurang} onClose={() => setModal(null)} />}
            {ubah && form && <UbahLayanan s={s} item={ubah} form={form} onClose={() => setUbah(null)} />}
            {ubahJam && <UbahJam s={s} item={ubahJam} onClose={() => setUbahJam(null)} />}
            {gantiTerapis && form && <GantiTerapis s={s} item={gantiTerapis} terapis={form.terapis} onClose={() => setGantiTerapis(null)} />}
            {modal === 'jadwal' && <UbahJadwal s={s} onClose={() => setModal(null)} />}
            {modal === 'editCust' && <CustomerForm cust={s.customer} onClose={() => setModal(null)} />}
            {modal === 'gantiCust' && <GantiCustomer s={s} onClose={() => setModal(null)} />}
            {modal === 'layanan' && form && <TambahLayanan s={s} form={form} onClose={() => setModal(null)} />}
        </Panel>
    );
}

// Ganti customer agenda yang salah pilih (sebelum dibayar): cari seperti di Agenda baru atau + Baru, pilih, lalu Simpan.
function GantiCustomer({ s, onClose }: { s: Detail; onClose: () => void }) {
    const { errors } = usePage<SharedProps>().props;
    type C = { id: number; name: string; phone: string | null; member_id: string | null };
    const [q, setQ] = useState('');
    const [hasil, setHasil] = useState<C[]>([]);
    const [pil, setPil] = useState<C | null>(null);
    const [baru, setBaru] = useState(false);

    useEffect(() => {
        if (pil || q.trim().length < 2) { setHasil([]); return; }
        const t = setTimeout(() => fetch(`/customer/cari?q=${encodeURIComponent(q)}`, { headers: { Accept: 'application/json' } }).then((r) => r.json()).then((r: C[]) => setHasil(r.filter((c) => c.id !== s.customer.id))), 300);
        return () => clearTimeout(t);
    }, [q, pil]);

    return (
        <Modal title="Ganti customer" sub={`${s.number} · sekarang ${s.customer.name}`} onClose={onClose}>
            {pil ? (
                <div className="flex items-center justify-between rounded-2xl bg-[#F8F8F8] p-4">
                    <div><div className="text-[16px] font-semibold">{pil.name}{pil.member_id && <span className="ml-2 text-[12px] font-semibold text-[#B7791F]">Member</span>}</div><div className="text-[13px] text-[#5F5F5F]">{hpTampil(pil.phone)}</div></div>
                    <button type="button" onClick={() => setPil(null)} className="text-[13px] font-semibold text-pri">Ubah</button>
                </div>
            ) : (
                <>
                    <div className="flex gap-2">
                        <input autoFocus className={inputCls} placeholder="Cari nama atau nomor HP" value={q} onChange={(e) => setQ(e.target.value)} />
                        <button type="button" onClick={() => setBaru(true)} title="Tambah customer baru" className="flex h-11 shrink-0 items-center gap-1 rounded-xl bg-pri-tint px-4 text-[13px] font-semibold text-pri"><Icon name="plus" className="size-4" /> Baru</button>
                    </div>
                    <div className="mt-1 space-y-1">
                        {hasil.map((c) => <button key={c.id} type="button" onClick={() => setPil(c)} className="flex w-full items-center justify-between rounded-xl bg-[#F8F8F8] px-4 py-2.5 text-left text-[13px]"><span><b>{c.name}</b> <span className="text-[#8C8C8C]">{hpTampil(c.phone)}</span></span>{c.member_id && <span className="text-[12px] font-semibold text-[#B7791F]">Member</span>}</button>)}
                        {q.trim().length >= 2 && hasil.length === 0 && <p className="px-1 text-[12px] text-[#8C8C8C]">Tidak ada. Klik + Baru untuk menambahkan.</p>}
                    </div>
                </>
            )}
            {errors.customer_id && <p className="mt-2 text-[12px] text-[#E5483B]">{errors.customer_id}</p>}
            <p className="mt-2 text-[12px] text-[#8C8C8C]">WA konfirmasi dan pengingat dianggap belum terkirim lagi karena nomor tujuannya berganti.</p>
            <div className="mt-5 grid grid-cols-2 gap-3">
                <Btn tone="line" onClick={onClose}>Batal</Btn>
                <Btn disabled={!pil} onClick={() => router.post(`/agenda/${s.id}/customer`, { customer_id: pil!.id }, { preserveScroll: true, onSuccess: onClose })}>Simpan</Btn>
            </div>
            {baru && <CustomerForm cust={null} onClose={() => setBaru(false)} onSaved={(c) => { setBaru(false); setPil(c); }} />}
        </Modal>
    );
}

// Koreksi jam treatment yang molor. Layanan sesudahnya ikut bergeser (server), bentrok hanya jadi peringatan di detail.
function UbahJam({ s, item, onClose }: { s: Detail; item: Detail['items'][number]; onClose: () => void }) {
    const { errors } = usePage<SharedProps>().props;
    const [mulai, setMulai] = useState(item.mulai);
    const [selesai, setSelesai] = useState(item.selesai);
    // hanya layanan yang menyambung (mulai = selesai sebelumnya) ikut bergeser; yang berjam sendiri tetap (sama dengan server)
    let lanjut = 0;
    for (let k = s.items.findIndex((x) => x.id === item.id), u = item.selesai; k + 1 < s.items.length; k++) {
        if (s.items[k + 1].mulai !== u) continue;
        u = s.items[k + 1].selesai;
        lanjut++;
    }
    return (
        <Modal title="Ubah jam treatment" sub={`${item.service} ${item.durasi} menit · ${item.terapis}`} onClose={onClose}>
            <div className="grid grid-cols-2 gap-3">
                <Field label="Jam mulai" error={errors.mulai}><JamInput className={`${inputCls} min-w-0 flex-1`} value={mulai} onChange={setMulai} /></Field>
                <Field label="Jam selesai" error={errors.selesai}><JamInput className={`${inputCls} min-w-0 flex-1`} value={selesai} onChange={setSelesai} /></Field>
            </div>
            {lanjut > 0 && <p className="mt-2 text-[12px] text-[#8C8C8C]">{lanjut} layanan sesudahnya ikut bergeser, durasinya tetap.</p>}
            <div className="mt-5 grid grid-cols-2 gap-3">
                <Btn tone="line" onClick={onClose}>Batal</Btn>
                <Btn onClick={() => router.post(`/agenda/${s.id}/jam/${item.id}`, { mulai, selesai }, { preserveScroll: true, onSuccess: onClose })}>Simpan</Btn>
            </div>
        </Modal>
    );
}

// Atur terapis satu layanan: ganti terapis utama dan/atau terapis tambahan (juga yang sedang dikerjakan atau sudah dibayar).
// Bentrok jam ditolak server dan pesannya tampil di sini.
function GantiTerapis({ s, item, terapis, onClose }: { s: Detail; item: Detail['items'][number]; terapis: { id: number; name: string }[]; onClose: () => void }) {
    const { errors } = usePage<SharedProps>().props;
    const [utama, setUtama] = useState(String(item.therapist_id));
    const [tambahan, setTambahan] = useState(item.tambahan.map(String));
    const kirim = tambahan.filter(Boolean).map(Number);
    const sama = utama === String(item.therapist_id) && [...kirim].sort().join() === [...item.tambahan].sort().join();
    return (
        <Modal title="Atur terapis" sub={`${item.service} ${item.durasi} menit · ${item.jam} · sekarang ${item.terapis}`} onClose={onClose}>
            <Field label="Terapis utama" error={errors.therapist_id}>
                <select className={inputCls} value={utama} onChange={(e) => { setUtama(e.target.value); setTambahan(tambahan.filter((x) => x !== e.target.value)); }}>
                    {terapis.map((t) => <option key={t.id} value={t.id}>{t.name}</option>)}
                </select>
            </Field>
            <div className="mt-4 text-[13px] font-medium">Terapis tambahan</div>
            <p className="text-[12px] text-[#8C8C8C]">Untuk treatment yang dikerjakan lebih dari 1 terapis. Jadwal semua terapis ikut terisi.</p>
            <TerapisTambahan terapis={terapis} utama={utama} value={tambahan} onChange={setTambahan} cls={inputCls} />
            {s.dibayar && <p className="mt-3 text-[12px] text-[#8C8C8C]">Agenda sudah dibayar: terapis di faktur ikut berganti. Komisi terapis utama tetap; terapis tambahan yang baru dihitung dari aturan komisinya.</p>}
            <div className="mt-5 grid grid-cols-2 gap-3">
                <Btn tone="line" onClick={onClose}>Batal</Btn>
                <Btn disabled={!utama || sama} onClick={() => router.post(`/agenda/${s.id}/terapis/${item.id}`, { therapist_id: Number(utama), tambahan: kirim }, { preserveScroll: true, onSuccess: onClose })}>Simpan</Btn>
            </div>
        </Modal>
    );
}

// Pindah hari dan jam mulai seluruh agenda; layanan disusun ulang berurutan dari jam baru (server), halaman berpindah ke tanggal baru.
function UbahJadwal({ s, onClose }: { s: Detail; onClose: () => void }) {
    const { errors } = usePage<SharedProps>().props;
    const awal = s.items[0];
    const [tgl, setTgl] = useState(s.tgl);
    const [jam, setJam] = useState(awal?.mulai ?? '10:00');
    return (
        <Modal title="Ubah hari & jam" sub={`${s.customer.name} · sekarang ${awal?.jam.split(' - ')[0]}`} onClose={onClose}>
            <Field label="Tanggal baru" error={errors.tgl}><input type="date" className={inputCls} value={tgl} onChange={(e) => setTgl(e.target.value)} /></Field>
            <div className="mt-1 text-[11px] text-[#8C8C8C]">{tglPanjang(tgl)}</div>
            <div className="mt-3"><Field label="Jam mulai" error={errors.jam}><JamInput className={`${inputCls} min-w-0 flex-1`} value={jam} onChange={setJam} /></Field></div>
            <p className="mt-2 text-[12px] text-[#8C8C8C]">{s.items.length > 1 ? `${s.items.length} layanan disusun berurutan dari jam ini, durasi tetap. ` : ''}Terapis yang sama harus kosong pada jam baru. WA konfirmasi bisa dikirim lagi.</p>
            <div className="mt-5 grid grid-cols-2 gap-3">
                <Btn tone="line" onClick={onClose}>Batal</Btn>
                <Btn disabled={!tgl || !jam} onClick={() => router.post(`/agenda/${s.id}/jadwal`, { tgl, jam }, { onSuccess: onClose })}>Simpan</Btn>
            </div>
        </Modal>
    );
}

// Mulai dikerjakan: isi bahan untuk tiap layanan yang belum punya, lalu status langsung maju (satu permintaan, server mengecek ulang)
function MulaiModal({ s, items, onClose }: { s: Detail; items: Detail['items']; onClose: () => void }) {
    const [bahan, setBahan] = useState<Record<number, string[]>>(() => Object.fromEntries(items.map((i) => [i.id, i.bahan.map(String)])));
    const lengkap = items.every((i) => bahanLengkap(bahan[i.id] ?? [], i.pilihan));
    const kirim = Object.fromEntries(Object.entries(bahan).map(([k, v]) => [k, v.map(Number)]));
    const [proses, setProses] = useState(false);   // kunci tombol selama permintaan jalan (ketukan dobel di layar sentuh)
    return (
        <Modal title="Pilih bahan treatment" sub={`${s.customer.name} · wajib diisi sebelum mulai dikerjakan`} onClose={onClose}>
            <div className="space-y-3">
                {items.map((i) => (
                    <Field key={i.id} label={`${i.service} ${i.durasi} menit · ${i.terapis}`}>
                        <PilihBahan pilihan={i.pilihan} value={bahan[i.id] ?? []} onChange={(v) => setBahan({ ...bahan, [i.id]: v })} kosong="wajib dipilih" />
                    </Field>
                ))}
            </div>
            <div className="mt-5 grid grid-cols-2 gap-3">
                <Btn tone="line" onClick={onClose}>Batal</Btn>
                <Btn disabled={!lengkap || proses} onClick={() => router.post(`/agenda/${s.id}/maju`, { bahan: kirim }, { preserveScroll: true, onStart: () => setProses(true), onSuccess: onClose, onFinish: () => setProses(false) })}>Mulai dikerjakan</Btn>
            </div>
        </Modal>
    );
}

function HapusLayananModal({ s, item, onClose }: { s: Detail; item: Detail['items'][number]; onClose: () => void }) {
    return (
        <Modal title="Hapus layanan?" sub={`${item.service} ${item.durasi} menit · ${item.jam}`} onClose={onClose}>
            <p className="text-[13px] text-[#5F5F5F]">Jam layanan lain di agenda ini tidak berubah. Bila ada celah jam, rapatkan lewat tombol jam di layanan sesudahnya.</p>
            <div className="mt-4 grid grid-cols-2 gap-3">
                <Btn tone="line" onClick={onClose}>Tidak</Btn>
                <Btn tone="danger" onClick={() => router.delete(`/agenda/${s.id}/layanan/${item.id}`, { preserveScroll: true, onSuccess: onClose })}>Ya, hapus</Btn>
            </div>
        </Modal>
    );
}

// Isi paket tidak bisa dihapus satu-satu: konfirmasi ini menghapus seluruh isi paketnya sekaligus.
function HapusBundleModal({ s, grp, onClose }: { s: Detail; grp: Detail['items']; onClose: () => void }) {
    return (
        <Modal title="Hapus bundle?" sub={grp[0].paket_nama ?? undefined} onClose={onClose}>
            <p className="text-[13px] text-[#5F5F5F]">Semua isi bundle ini dihapus sekaligus, tidak bisa satu per satu: {grp.map((i) => `${i.service} ${i.durasi} menit`).join(', ')}.</p>
            <div className="mt-4 grid grid-cols-2 gap-3">
                <Btn tone="line" onClick={onClose}>Tidak</Btn>
                <Btn tone="danger" onClick={() => router.delete(`/agenda/${s.id}/paket/${grp[0].package_id}`, { preserveScroll: true, onSuccess: onClose })}>Ya, hapus</Btn>
            </div>
        </Modal>
    );
}

// Hapus permanen apa pun statusnya. Faktur yang tertaut tetap ada (tautannya saja yang dilepas server).
function HapusAgendaModal({ s, onClose }: { s: Detail; onClose: () => void }) {
    return (
        <Modal title="Hapus agenda?" sub={`${s.customer.name} · ${s.number}`} onClose={onClose}>
            <p className="text-[13px] text-[#5F5F5F]">Agenda dan riwayat statusnya dihapus permanen dan tidak bisa dikembalikan.{s.dibayar && ' Faktur pembayarannya tetap tersimpan di menu Faktur.'}</p>
            <div className="mt-4 grid grid-cols-2 gap-3">
                <Btn tone="line" onClick={onClose}>Tidak</Btn>
                <Btn tone="danger" onClick={() => router.delete(`/agenda/${s.id}`, { onSuccess: onClose })}>Ya, hapus</Btn>
            </div>
        </Modal>
    );
}

function BatalModal({ s, onClose }: { s: Detail; onClose: () => void }) {
    return (
        <Modal title="Batalkan agenda?" sub={`${s.customer.name} · ${s.number}`} onClose={onClose}>
            <div className="mt-2 grid grid-cols-2 gap-3">
                <Btn tone="line" onClick={onClose}>Tidak</Btn>
                <Btn tone="danger" onClick={() => router.post(`/agenda/${s.id}/batal`, {}, { preserveScroll: true, onSuccess: onClose })}>Ya, batalkan</Btn>
            </div>
        </Modal>
    );
}

// Ubah satu layanan. Belum dibayar: treatment, durasi, bahan. Sudah dibayar: hanya bahan (server menolak ganti treatment).
function UbahLayanan({ s, item, form, onClose }: { s: Detail; item: Detail['items'][number]; form: FormData; onClose: () => void }) {
    const { errors } = usePage<SharedProps>().props;
    const [variant, setVariant] = useState(item.variant_id);
    const [bahan, setBahan] = useState<string[]>(item.bahan.map(String));
    const [pilih, setPilih] = useState(false);
    const v = form.variants.find((x) => x.id === variant);
    // server menyusun ulang semua layanan agenda, jadi galat bisa datang dari baris mana pun (items.N.*)
    const galat = Object.entries(errors).find(([k]) => k.startsWith('items.') || k === 'variant_id' || k === 'options')?.[1];
    const simpan = () => router.post(`/agenda/${s.id}/layanan/${item.id}`, { variant_id: variant, options: bahan.map((id) => ({ product_id: Number(id) })) }, { preserveScroll: true, onSuccess: onClose });
    return (
        <Modal title={s.dibayar ? 'Bahan layanan' : 'Ubah layanan'} sub={`${s.customer.name} · ${item.terapis}`} onClose={onClose}>
            {s.dibayar ? (
                <div className="text-[15px] font-semibold">{item.service} {item.durasi} menit</div>
            ) : (
                <Field label="Layanan">
                    <button type="button" onClick={() => setPilih(true)} className={`${inputCls} flex items-center justify-between gap-2 text-left`}>
                        <span className="truncate">{v ? `${v.service} · ${v.durasi} menit · ${rp(v.harga)}` : 'Pilih layanan'}</span>
                        <Icon name="caret" className="size-5 shrink-0 text-[#5F5F5F]" />
                    </button>
                </Field>
            )}
            {pilih && <PilihLayanan variants={form.variants} onClose={() => setPilih(false)} onPilih={(id) => { setVariant(id); setBahan([]); setPilih(false); }} />}
            {v && v.pilihan.length > 0 && (
                <div className="mt-3">
                    <Field label="Bahan"><PilihBahan pilihan={v.pilihan} value={bahan} onChange={setBahan} kosong="pilih nanti" /></Field>
                </div>
            )}
            {!s.dibayar && v && v.durasi !== item.durasi && <p className="mt-2 text-[12px] text-[#8C8C8C]">Durasi berubah, jam layanan sesudahnya ikut bergeser.</p>}
            {galat && <p className="mt-2 text-[12px] text-[#E5483B]">{galat}</p>}
            <div className="mt-4 grid grid-cols-2 gap-3">
                <Btn tone="line" onClick={onClose}>Batal</Btn>
                <Btn disabled={!v} onClick={simpan}>Simpan</Btn>
            </div>
        </Modal>
    );
}

function TambahLayanan({ s, form, onClose }: { s: Detail; form: FormData; onClose: () => void }) {
    const { errors } = usePage<SharedProps>().props;
    const [items, setItems] = useState<Item[]>([kosong()]);
    const lengkap = items.every((i) => i.variant_id && i.therapist_id);
    const set = (n: number, i: Item) => setItems(items.map((x, k) => (k === n ? i : x)));
    // dipanggil dari "Pilih layanan" tiap baris (daftarnya ikut menampilkan paket, label "Bundle"): tambah semua isi paket sekaligus
    const pilihPaket = (p: Paket) => setItems((cur) => [...cur.filter((i) => i.variant_id || i.therapist_id), ...p.items.map((i) => itemDariPaket(p, i))]);
    return (
        <Modal title="Tambah layanan" sub={`${s.customer.name} · jam kosong = menyambung setelah layanan terakhir`} onClose={onClose}>
            <div className="space-y-3">
                {items.map((it, n) => (
                    <LayananRow key={n} idx={n} it={it} variants={form.variants} terapis={form.terapis} paket={form.paket} onPilihPaket={pilihPaket} jam
                        error={errors[`items.${n}.variant_id`] ?? errors[`items.${n}.therapist_id`] ?? errors[`items.${n}.options`] ?? errors[`items.${n}.package_item_id`] ?? errors[`items.${n}.selesai`]}
                        onChange={(i) => set(n, i)} onRemove={items.length > 1 ? () => setItems(items.filter((_, k) => k !== n)) : undefined} />
                ))}
            </div>
            {items.length < 8 && <button type="button" onClick={() => setItems([...items, kosong()])} className="mt-2 text-[13px] font-semibold text-pri">+ Tambah layanan</button>}
            {errors.items && <p className="mt-2 text-[12px] text-[#E5483B]">{errors.items}</p>}
            <div className="mt-4 grid grid-cols-2 gap-3">
                <Btn tone="line" onClick={onClose}>Batal</Btn>
                <Btn disabled={!lengkap} onClick={() => router.post(`/agenda/${s.id}/layanan`, { items: items.map(payloadItem) }, { preserveScroll: true, onSuccess: onClose })}>Tambahkan</Btn>
            </div>
        </Modal>
    );
}

// ------------------------------------------------------------------ baris layanan (dipakai form baru dan tambah layanan)

// bahan = pilihan bahan (diisi di Agenda, wajib sebelum Mulai dikerjakan); package_item_id+harga = isi paket, harga terkunci beda dari harga normal variannya
const jamCls = 'h-10 min-w-0 flex-1 rounded-xl border border-[#E4E4E4] bg-white px-2 text-[13px] text-[#1A1A1A] outline-none focus:border-pri';
// mulai/selesai 'HH:mm' = jam sendiri per layanan (mis. 2 treatment bersamaan); kosong = menyambung layanan sebelumnya / dari durasi
// tambahan = terapis tambahan (id string, "" = belum dipilih) untuk treatment yang dikerjakan 2+ terapis
type Item = { variant_id: string; therapist_id: string; tambahan: string[]; bahan: string[]; mulai: string; selesai: string; package_item_id?: number; harga?: number };
const kosong = (): Item => ({ variant_id: '', therapist_id: '', tambahan: [], bahan: [], mulai: '', selesai: '' });
const itemDariPaket = (p: Paket, i: Paket['items'][number]): Item => ({ ...kosong(), variant_id: String(i.variant_id), bahan: i.product_id ? [String(i.product_id)] : [], package_item_id: i.id, harga: i.price });
const payloadItem = (i: Item) => ({
    variant_id: Number(i.variant_id), therapist_id: Number(i.therapist_id), tambahan: i.tambahan.filter(Boolean).map(Number),
    options: i.bahan.map((id) => ({ product_id: Number(id) })), package_item_id: i.package_item_id ?? null,
    mulai: i.mulai || null, selesai: i.selesai || null,
});

// penyebab = nama terapis yang membuat status bentrok/libur (bisa terapis tambahan), dari /agenda/cek
function LayananRow({ idx, it, variants, terapis, paket, onPilihPaket, status, penyebab, waktu, error, jam, onChange, onRemove }: {
    idx: number; it: Item; variants: Varian[]; terapis: { id: number; name: string }[]; paket?: Paket[]; onPilihPaket?: (p: Paket) => void; status?: string; penyebab?: string | null; waktu?: string; error?: string;
    jam?: boolean; onChange: (i: Item) => void; onRemove?: () => void;
}) {
    const [pilih, setPilih] = useState(false);
    const v = variants.find((x) => String(x.id) === it.variant_id);
    const peringatan = status && !['tersedia', 'sibuk'].includes(status);
    const salah = status === 'sibuk' || !!error;
    const utama = terapis.find((t) => String(t.id) === it.therapist_id)?.name;
    const nama = penyebab ?? utama;
    return (
        <div className={`rounded-2xl border p-3 ${salah || peringatan ? 'border-[#E5483B]' : 'border-[#E4E4E4]'}`}>
            <div className="flex items-center justify-between"><span className="text-[12px] font-semibold text-[#8C8C8C]">Layanan {idx + 1}</span>{onRemove && <button type="button" onClick={onRemove} className="text-[12px] font-semibold text-[#E5483B]">Hapus</button>}</div>
            <button type="button" onClick={() => setPilih(true)} className={`${inputCls} mt-1 flex h-10 items-center justify-between gap-2 text-left ${v ? '' : 'text-[#8C8C8C]'}`}>
                <span className="truncate">{v ? `${v.service} · ${v.durasi} menit · ${rp(it.harga ?? v.harga)}` : 'Pilih layanan'}{it.package_item_id && ' · Bundle'}</span>
                <Icon name="caret" className="size-5 shrink-0 text-[#5F5F5F]" />
            </button>
            {pilih && (
                <PilihLayanan variants={variants} paket={paket} onClose={() => setPilih(false)}
                    onPilih={(id) => { onChange({ ...it, variant_id: String(id), bahan: [], package_item_id: undefined, harga: undefined }); setPilih(false); }}
                    onPilihPaket={onPilihPaket && ((p) => { onPilihPaket(p); setPilih(false); })} />
            )}
            {v && v.pilihan.length > 0 && <div className="mt-2"><PilihBahan pilihan={v.pilihan} value={it.bahan} onChange={(b) => onChange({ ...it, bahan: b })} kosong="pilih nanti" className={`${inputCls} h-10`} /></div>}
            {jam && (
                <div className="mt-2 grid grid-cols-2 gap-2">
                    <div className="min-w-0 text-[11px] text-[#8C8C8C]">Mulai<JamInput kosong="Otomatis" className={jamCls} value={it.mulai} onChange={(m) => onChange({ ...it, mulai: m })} /></div>
                    <div className="min-w-0 text-[11px] text-[#8C8C8C]">Selesai<JamInput kosong="Otomatis" className={jamCls} value={it.selesai} onChange={(m) => onChange({ ...it, selesai: m })} /></div>
                </div>
            )}
            <div className="mt-2 flex items-center gap-3">
                <select className={`${inputCls} h-10 flex-1 ${salah || peringatan ? 'border-[#E5483B] text-[#E5483B]' : ''}`} value={it.therapist_id} onChange={(e) => onChange({ ...it, therapist_id: e.target.value, tambahan: it.tambahan.filter((x) => x !== e.target.value) })}>
                    <option value="">Pilih terapis</option>
                    {terapis.map((t) => <option key={t.id} value={t.id}>{t.name}{String(t.id) === it.therapist_id && status && nama === utama ? ` (${STATUS_TERAPIS[status]})` : ''}</option>)}
                </select>
                <span className="w-24 shrink-0 text-right text-[13px] font-semibold">{waktu}</span>
            </div>
            <TerapisTambahan terapis={terapis} utama={it.therapist_id} value={it.tambahan} onChange={(t) => onChange({ ...it, tambahan: t })} cls={`${inputCls} h-10`} ujung="w-24 shrink-0" />
            {status === 'sibuk' && <p className="mt-1 text-[12px] text-[#E5483B]">{nama} sudah punya agenda pada jam itu. Pilih terapis atau jam lain.</p>}
            {peringatan && <p className="mt-1 text-[12px] text-[#E5483B]">{nama} {status === 'luar_jam' ? 'di luar jam kerja' : status} pada waktu ini. Pilih terapis lain atau tetap simpan.</p>}
            {error && status !== 'sibuk' && <p className="mt-1 text-[12px] text-[#E5483B]">{error}</p>}
        </div>
    );
}

// ------------------------------------------------------------------ agenda baru (desain 03c)

type Cust = { id: number; name: string; phone: string | null; member: boolean; visits?: number };

export function FormPanel({ form, cabang, cabangNama, tgl, today, rentang, onClose, onSaved }: {
    form: FormData; cabang: number; cabangNama: string; tgl: string; today: string; rentang: { dari: number; sampai: number }; onClose: () => void; onSaved: () => void;
}) {
    const { errors, auth } = usePage<SharedProps>().props;
    const [cust, setCust] = useState<Cust | null>(form.customer ? { id: form.customer.id, name: form.customer.name, phone: form.customer.phone, member: !!form.customer.member, visits: form.customer.zenwel_visits } : null);
    const [q, setQ] = useState('');
    const [hasil, setHasil] = useState<Cust[]>([]);
    const [tanggal, setTanggal] = useState(tgl);
    const [jam, setJam] = useState(() => {
        if (tanggal !== today) return jamStr(rentang.dari).replace('.', ':');
        const d = new Intl.DateTimeFormat('en-GB', { timeZone: 'Asia/Jakarta', hour: '2-digit', minute: '2-digit', hour12: false }).format(new Date());
        const m = Math.ceil((Number(d.slice(0, 2)) * 60 + Number(d.slice(3, 5))) / 30) * 30;
        return jamStr(m % 1440).replace('.', ':');
    });
    const [selesai, setSelesai] = useState('');   // jam selesai sebenarnya 'HH:mm'; kosong = dari durasi
    const [sumber, setSumber] = useState<(typeof SUMBER)[number][0]>('walk_in');
    const [items, setItems] = useState<Item[]>([kosong()]);
    const [notes, setNotes] = useState('');
    const [cek, setCek] = useState<{ status: string; nama: string | null; start: string; end: string }[]>([]);
    const [proses, setProses] = useState(false);
    const [custBaru, setCustBaru] = useState(false);

    // cari customer (JSON dari halaman Customer), minimal 2 huruf
    useEffect(() => {
        if (cust || q.trim().length < 2) { setHasil([]); return; }
        const t = setTimeout(() => fetch(`/customer/cari?q=${encodeURIComponent(q)}`, { headers: { Accept: 'application/json' } }).then((r) => r.json())
            .then((r: { id: number; name: string; phone: string | null; member_id: string | null }[]) => setHasil(r.map((c) => ({ id: c.id, name: c.name, phone: c.phone, member: !!c.member_id })))), 300);
        return () => clearTimeout(t);
    }, [q, cust]);

    // status terapis + jam tiap layanan dihitung server (jadwal, libur, bentrok); hanya untuk layanan yang sudah lengkap berurutan dari atas
    const lengkap = items.findIndex((i) => !i.variant_id || !i.therapist_id);
    const siap = lengkap === -1 ? items : items.slice(0, lengkap);
    const akhir = lengkap === -1 ? selesai : '';   // jam selesai hanya untuk layanan terakhir, jadi dipakai setelah semua baris lengkap
    const kunci = JSON.stringify([tanggal, jam, akhir, cabang, siap.map((i) => [i.variant_id, i.therapist_id, i.tambahan, i.mulai, i.selesai])]);
    useEffect(() => {
        if (!siap.length || !tanggal || !jam) { setCek([]); return; }
        const p = new URLSearchParams({ cabang: String(cabang), tgl: tanggal, jam });
        if (akhir) p.set('selesai', akhir);
        siap.forEach((i, n) => {
            p.set(`items[${n}][variant_id]`, i.variant_id); p.set(`items[${n}][therapist_id]`, i.therapist_id);
            i.tambahan.filter(Boolean).forEach((t, k) => p.set(`items[${n}][tambahan][${k}]`, t));
            if (i.mulai) p.set(`items[${n}][mulai]`, i.mulai);
            if (i.selesai) p.set(`items[${n}][selesai]`, i.selesai);
        });
        const t = setTimeout(() => fetch(`/agenda/cek?${p}`, { headers: { Accept: 'application/json' } }).then((r) => (r.ok ? r.json() : [])).then(setCek).catch(() => setCek([])), 300);
        return () => clearTimeout(t);
    }, [kunci]);

    const pilih = items.map((i) => form.variants.find((v) => String(v.id) === i.variant_id)).filter(Boolean) as Varian[];
    const total = items.reduce((a, i) => { const v = form.variants.find((x) => String(x.id) === i.variant_id); return v ? a + (i.harga ?? v.harga) : a; }, 0);
    const menit = pilih.reduce((a, v) => a + v.durasi, 0);
    const boleh = !!cust && lengkap === -1 && !cek.some((c) => c.status === 'sibuk') && !proses;
    const tambahPaket = (p: Paket) => setItems((cur) => [...cur.filter((i) => i.variant_id || i.therapist_id), ...p.items.map((i) => itemDariPaket(p, i))]);

    const simpan = () => {
        setProses(true);
        router.post('/agenda', { customer_id: cust!.id, branch_id: cabang, tgl: tanggal, jam, selesai: selesai || null, source: sumber, notes, items: items.map(payloadItem) }, { preserveScroll: true, onSuccess: onSaved, onFinish: () => setProses(false) });
    };
    const set = (n: number, i: Item) => setItems(items.map((x, k) => (k === n ? i : x)));

    return (
        <Panel title="Agenda baru" sub={`${cabangNama} · dibuat oleh ${auth.user?.name.split(' ')[0]}`} onClose={onClose}>
            <div className="mt-4 text-[13px] font-medium">Customer</div>
            {cust ? (
                <div className="mt-1 flex items-center justify-between rounded-2xl bg-[#F8F8F8] p-4">
                    <div>
                        <div className="flex items-center gap-2"><span className="text-[16px] font-semibold">{cust.name}</span>{cust.member && <Badge tone="gold">Member</Badge>}</div>
                        <div className="text-[13px] text-[#5F5F5F]">{hpTampil(cust.phone)}{cust.visits !== undefined && ` · ${cust.visits} kunjungan`}</div>
                    </div>
                    <button onClick={() => setCust(null)} className="text-[13px] font-semibold text-pri">Ganti</button>
                </div>
            ) : (
                <div className="mt-1">
                    <div className="flex gap-2">
                        <input autoFocus className={inputCls} placeholder="Cari nama atau nomor HP" value={q} onChange={(e) => setQ(e.target.value)} />
                        <button type="button" onClick={() => setCustBaru(true)} title="Tambah customer baru" className="flex h-11 shrink-0 items-center gap-1 rounded-xl bg-pri-tint px-4 text-[13px] font-semibold text-pri"><Icon name="plus" className="size-4" /> Baru</button>
                    </div>
                    {errors.customer_id && <span className="text-[12px] text-[#E5483B]">{errors.customer_id}</span>}
                    <div className="mt-1 space-y-1">
                        {hasil.map((c) => <button key={c.id} type="button" onClick={() => setCust(c)} className="flex w-full items-center justify-between rounded-xl bg-[#F8F8F8] px-4 py-2.5 text-left text-[13px]"><span><b>{c.name}</b> <span className="text-[#8C8C8C]">{hpTampil(c.phone)}</span></span>{c.member && <span className="text-[12px] font-semibold text-[#B7791F]">Member</span>}</button>)}
                        {q.trim().length >= 2 && hasil.length === 0 && <p className="px-1 text-[12px] text-[#8C8C8C]">Tidak ada. Klik + Baru untuk menambahkan.</p>}
                    </div>
                </div>
            )}

            <div className="mt-4"><Field label="Tanggal" error={errors.tgl}><input type="date" className={inputCls} value={tanggal} onChange={(e) => setTanggal(e.target.value)} /></Field></div>
            <div className="mt-1 text-[11px] text-[#8C8C8C]">{tglPanjang(tanggal)}</div>
            <div className="mt-3 grid gap-3">
                <Field label="Jam mulai" error={errors.jam}><JamInput className={`${inputCls} min-w-0 flex-1`} value={jam} onChange={setJam} /></Field>
                <Field label="Jam selesai" error={errors.selesai}><JamInput kosong="Otomatis" className={`${inputCls} min-w-0 flex-1`} value={selesai} onChange={setSelesai} /></Field>
            </div>
            {menit > 0 && jam && <div className="mt-1 text-[11px] text-[#8C8C8C]">Otomatis selesai {jamStr((Number(jam.slice(0, 2)) * 60 + Number(jam.slice(3, 5)) + menit) % 1440)} dari durasi.</div>}

            <div className="mt-3 text-[13px] font-medium">Sumber</div>
            <div className="mt-1 flex rounded-xl bg-[#F4F4F4] p-1">
                {SUMBER.map(([k, l]) => <button type="button" key={k} onClick={() => setSumber(k)} className={`h-9 flex-1 rounded-lg text-[13px] ${sumber === k ? 'bg-white font-semibold text-pri shadow-sm' : 'text-[#5F5F5F]'}`}>{l}</button>)}
            </div>

            <div className="mt-3 text-[13px] font-medium">Layanan</div>
            <div className="mt-1 space-y-3">
                {items.map((it, n) => (
                    <LayananRow key={n} idx={n} it={it} variants={form.variants} terapis={form.terapis} paket={form.paket} onPilihPaket={tambahPaket} status={cek[n]?.status} penyebab={cek[n]?.nama} waktu={cek[n] ? `${cek[n].start} - ${cek[n].end}` : ''} jam={items.length > 1}
                        error={errors[`items.${n}.variant_id`] ?? errors[`items.${n}.therapist_id`] ?? errors[`items.${n}.options`] ?? errors[`items.${n}.selesai`]} onChange={(i) => set(n, i)} onRemove={items.length > 1 ? () => setItems(items.filter((_, k) => k !== n)) : undefined} />
                ))}
            </div>
            <div className="mt-2 flex gap-4">
                {items.length < 8 && <button type="button" onClick={() => setItems([...items, kosong()])} className="text-[13px] font-semibold text-pri">+ Tambah layanan</button>}
            </div>
            {errors.items && <p className="text-[12px] text-[#E5483B]">{errors.items}</p>}

            <input className={`${inputCls} mt-3`} placeholder="Catatan (opsional)" value={notes} onChange={(e) => setNotes(e.target.value)} />

            <div className="mt-auto pt-5">
                <div className="mb-2 flex items-center justify-between"><span className="text-[13px] text-[#5F5F5F]">{pilih.length} layanan · {durasiStr(menit)}</span><span className="text-[20px] font-semibold">{rp(total)}</span></div>
                <div className="grid grid-cols-[1fr_1.6fr] gap-3"><Btn tone="line" onClick={onClose}>Batal</Btn><Btn disabled={!boleh} onClick={simpan}>Simpan agenda</Btn></div>
            </div>
            {custBaru && <CustomerForm cust={null} onClose={() => setCustBaru(false)} onSaved={(c) => { setCustBaru(false); setCust({ id: c.id, name: c.name, phone: c.phone, member: !!c.member_id }); }} />}
        </Panel>
    );
}

// ------------------------------------------------------------------ libur / cuti terapis

export function LiburModal({ t, tgl, onClose }: { t: Terapis; tgl: string; onClose: () => void }) {
    const { errors } = usePage<SharedProps>().props;
    const [date, setDate] = useState(tgl);
    const [kind, setKind] = useState<'libur' | 'cuti'>(t.tipe === 'cuti' ? 'cuti' : 'libur');
    const [reason, setReason] = useState(t.alasan ?? '');
    const ada = date === tgl && t.tipe !== 'kerja';   // baris libur pada tanggal yang sedang ditampilkan
    return (
        <Modal title={`Libur ${t.name}`} sub="Menimpa jadwal mingguan pada tanggal itu. Agenda yang sudah ada tidak berubah." onClose={onClose}>
            <div className="space-y-3">
                <Field label="Tanggal" error={errors.date}><input type="date" className={inputCls} value={date} onChange={(e) => setDate(e.target.value)} /></Field>
                <div className="flex w-fit rounded-xl bg-[#F4F4F4] p-1">
                    {([['libur', 'Libur'], ['cuti', 'Cuti']] as const).map(([k, l]) => <button type="button" key={k} onClick={() => setKind(k)} className={`rounded-lg px-5 py-2 text-[13px] font-semibold ${kind === k ? 'bg-white text-pri shadow-sm' : 'text-[#5F5F5F]'}`}>{l}</button>)}
                </div>
                <Field label="Alasan (opsional)"><input className={inputCls} value={reason} onChange={(e) => setReason(e.target.value)} /></Field>
            </div>
            <div className="mt-4 grid grid-cols-2 gap-3">
                {ada
                    ? <Btn tone="danger" onClick={() => router.delete('/agenda/libur', { data: { therapist_id: t.id, date }, preserveScroll: true, onSuccess: onClose })}>Hapus libur</Btn>
                    : <Btn tone="line" onClick={onClose}>Batal</Btn>}
                <Btn onClick={() => router.post('/agenda/libur', { therapist_id: t.id, date, kind, reason }, { preserveScroll: true, onSuccess: onClose })}>Simpan</Btn>
            </div>
        </Modal>
    );
}

