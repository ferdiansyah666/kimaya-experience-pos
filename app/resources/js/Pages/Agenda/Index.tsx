import { Head, router, usePage } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import { Btn, Icon } from '@/Components/ui';
import AppLayout from '@/Layouts/AppLayout';
import { rp } from '@/lib/format';
import type { SharedProps } from '@/types';
import { DetailPanel, FormPanel, LiburModal } from './Panels';
import { jamStr, nav, ST, tglPanjang, type Baris, type Blok, type Props, type Terapis } from './shared';
import { CabangPill } from '@/Pages/Analitik/shared';

const H = 60;   // tinggi satu jam di kalender (px)
const inisial = (n: string) => (n.match(/\p{L}+/gu) ?? []).map((w) => w[0]).slice(0, 2).join('').toUpperCase();
const geser = (ymd: string, hari: number) => new Date(new Date(`${ymd}T00:00:00Z`).getTime() + hari * 864e5).toISOString().slice(0, 10);

// menit sejak tengah malam WIB sekarang
const wibMenit = () => {
    const p = new Intl.DateTimeFormat('en-GB', { timeZone: 'Asia/Jakarta', hour: '2-digit', minute: '2-digit', hour12: false }).formatToParts(new Date());
    return (Number(p.find((x) => x.type === 'hour')!.value) % 24) * 60 + Number(p.find((x) => x.type === 'minute')!.value);
};

// Layanan berurutan satu agenda pada terapis yang sama digabung jadi satu blok (seperti desain)
const gabung = (rows: Blok[]) => rows.reduce<Blok[]>((acc, b) => {
    const i = acc.findIndex((x) => x.agenda === b.agenda && x.terapis === b.terapis && x.e === b.s);
    if (i >= 0) acc[i] = { ...acc[i], e: b.e, layanan: `${acc[i].layanan} + ${b.layanan}` };
    else acc.push(b);
    return acc;
}, []);

export default function AgendaIndex(props: Props) {
    const { branches, cabang, cabangNama, tgl, today, terapis, rentang, jumlah, belumBayar, besok, selected, form } = props;
    const { can, auth } = usePage<SharedProps>().props;
    const blok = gabung(props.blok);
    const [baru, setBaru] = useState(!!form?.customer);   // datang dari "Buat agenda" di Customer
    const [libur, setLibur] = useState<Terapis | null>(null);
    const [now, setNow] = useState(wibMenit());
    useEffect(() => { const t = setInterval(() => setNow(wibMenit()), 30000); return () => clearInterval(t); }, []);

    const tinggi = ((rentang.sampai - rentang.dari) / 60) * H;
    const y = (m: number) => ((m - rentang.dari) / 60) * H;
    const jamList = Array.from({ length: (rentang.sampai - rentang.dari) / 60 + 1 }, (_, i) => rentang.dari + i * 60);
    const garis = { backgroundImage: `repeating-linear-gradient(to bottom, transparent 0, transparent ${H - 1}px, #EEEEEE ${H - 1}px, #EEEEEE ${H}px)` };
    const kolom = `56px repeat(${Math.max(1, terapis.length)}, minmax(120px, 1fr))`;

    return (
        <AppLayout
            title="Agenda"
            subtitle={`${cabangNama} · ${terapis.filter((t) => t.aktif).length} terapis · ${jumlah} agenda ${tgl === today ? 'hari ini' : 'pada tanggal ini'}`}
            action={(
                <div className="flex items-center gap-3">
                    <CabangPill branches={branches} cabang={cabang} semua={false} onChange={(v) => nav({ cabang: v, buka: null })} />
                    {tgl !== today && <button onClick={() => nav({ tgl: null, buka: null })} className="text-[13px] font-semibold text-pri">Hari ini</button>}
                    <div className="flex items-center gap-1 rounded-full bg-white px-2 py-1.5 shadow-sm">
                        <button onClick={() => nav({ tgl: geser(tgl, -1), buka: null })} className="grid size-8 place-items-center rounded-full text-[#5F5F5F] hover:bg-[#F4F4F4]" aria-label="Hari sebelumnya"><Icon name="arrow" className="size-4 rotate-180" /></button>
                        <label className="relative cursor-pointer px-3 text-[14px] font-medium">
                            {tglPanjang(tgl)}
                            <input type="date" value={tgl} onChange={(e) => e.target.value && nav({ tgl: e.target.value, buka: null })} className="absolute inset-0 cursor-pointer opacity-0" aria-label="Pilih tanggal" />
                        </label>
                        <button onClick={() => nav({ tgl: geser(tgl, 1), buka: null })} className="grid size-8 place-items-center rounded-full text-[#5F5F5F] hover:bg-[#F4F4F4]" aria-label="Hari berikutnya"><Icon name="arrow" className="size-4" /></button>
                    </div>
                    {can.agendaUbah && <Btn onClick={() => setBaru(true)} className="flex items-center gap-2"><Icon name="plus" className="size-4" /> Agenda baru</Btn>}
                </div>
            )}
        >
            <Head title="Agenda" />
            <div className="grid grid-cols-1 lg:grid-cols-[1fr_340px] items-start gap-5">
                <section className="min-w-0 overflow-x-auto rounded-3xl bg-white p-4">
                    {terapis.length === 0 ? <p className="py-16 text-center text-[#8C8C8C]">Belum ada terapis aktif di cabang ini.</p> : (
                        <div style={{ display: 'grid', gridTemplateColumns: kolom }}>
                            <div />
                            {terapis.map((t) => (
                                <button key={t.id} disabled={!can.agendaUbah} onClick={() => setLibur(t)} title={can.agendaUbah ? 'Atur libur' : undefined} className="flex items-center gap-2 px-1.5 pb-3 text-left">
                                    <span className={`grid size-8 shrink-0 place-items-center rounded-full text-[11px] font-semibold ${t.tipe === 'kerja' ? 'bg-pri-tint text-pri' : 'bg-[#ECECEC] text-[#8C8C8C]'}`}>{inisial(t.name)}</span>
                                    <span className="min-w-0">
                                        <span className={`block truncate text-[14px] font-semibold ${t.tipe === 'kerja' ? '' : 'text-[#8C8C8C]'}`}>{t.name}</span>
                                        {t.tipe === 'kerja'
                                            ? <span className="block whitespace-nowrap text-[11px] text-[#8C8C8C]">{jamStr(t.mulai!)}-{jamStr(t.selesai!)}</span>
                                            : <span className="block text-[12px] font-medium text-[#E5483B]">{t.tipe === 'cuti' ? 'Cuti' : 'Libur'}</span>}
                                    </span>
                                </button>
                            ))}

                            <div className="relative" style={{ height: tinggi }}>
                                {jamList.map((m) => <span key={m} className="absolute right-2 -translate-y-1/2 text-[12px] text-[#8C8C8C]" style={{ top: y(m) }}>{jamStr(m)}</span>)}
                            </div>
                            {terapis.map((t) => (
                                <div key={t.id} className={`relative border-l border-[#EEEEEE] ${t.tipe === 'kerja' ? '' : 'bg-[#F1F1F1]'}`} style={{ height: tinggi, ...garis }}>
                                    {t.tipe !== 'kerja' && !blok.some((b) => b.terapis === t.id) && <span className="absolute inset-x-0 top-1/2 text-center text-[13px] text-[#8C8C8C]">{t.tipe === 'cuti' ? 'Cuti' : 'Libur'} {tgl === today ? 'hari ini' : 'hari itu'}</span>}
                                    {blok.filter((b) => b.terapis === t.id).map((b) => {
                                        const c = ST[b.status];
                                        const sel = selected?.id === b.agenda;
                                        return (
                                            <button key={b.id} onClick={() => nav({ buka: String(b.agenda) })} className={`absolute inset-x-1 overflow-hidden rounded-lg px-2.5 py-1.5 text-left ${sel ? 'ring-2 ring-pri' : ''}`}
                                                style={{ top: y(b.s) + 2, height: Math.max(28, ((b.e - b.s) / 60) * H - 4), background: c.bg, borderLeft: `4px solid ${c.bar}` }}>
                                                <span className="block text-[11px]" style={{ color: c.fg }}>{jamStr(b.s)} - {jamStr(b.e)}</span>
                                                <span className={`block truncate text-[13px] font-bold ${b.status === 'cancelled' || b.status === 'no_show' ? 'text-[#8C8C8C] line-through' : ''}`}>{b.customer}</span>
                                                <span className="block truncate text-[11px] text-[#5F5F5F]">{b.layanan}</span>
                                                {b.bayar && <span className="mt-1 inline-block whitespace-nowrap rounded-full bg-white px-2 text-[10px] font-semibold text-[#E5483B]">Belum bayar</span>}
                                                {b.dibayar && <span className="mt-1 inline-block whitespace-nowrap rounded-full bg-white px-2 text-[10px] font-semibold text-[#2EAE74]">Sudah dibayar</span>}
                                            </button>
                                        );
                                    })}
                                </div>
                            ))}
                            {tgl === today && now >= rentang.dari && now <= rentang.sampai && (
                                <div className="pointer-events-none relative" style={{ gridColumn: '1 / -1', gridRow: 2, height: 0, top: y(now) }}>
                                    <span className="absolute -top-3 left-0 rounded-full bg-[#E5483B] px-2 py-0.5 text-[12px] font-semibold text-white">{jamStr(now)}</span>
                                    <div className="absolute inset-x-0 top-0 border-t border-[#E5483B]" />
                                </div>
                            )}
                        </div>
                    )}
                </section>

                <aside className="space-y-5">
                    <Kartu judul="Belum dibayar" sub="Sudah hadir, tagihan belum dilunasi" n={belumBayar.length} tone="red">
                        {belumBayar.length === 0 && <p className="text-[13px] text-[#8C8C8C]">Tidak ada.</p>}
                        {belumBayar.map((a) => (
                            <div key={a.id} className="mb-2 rounded-2xl bg-[#F8F8F8] p-3">
                                <button onClick={() => nav({ buka: String(a.id) })} className="block w-full text-left">
                                    <div className="flex justify-between"><span className="text-[15px] font-semibold">{a.customer}</span><span className="text-[12px] text-[#8C8C8C]">{a.terapis} · {a.jam}</span></div>
                                    <div className="truncate text-[12px] text-[#5F5F5F]">{a.layanan}</div>
                                </button>
                                <div className="mt-1 flex items-center justify-between">
                                    <span className="text-[16px] font-semibold">{rp(a.total)}</span>
                                    {auth.user?.role === 'cs' && <a href={`/kasir?agenda=${a.id}`} className="rounded-full bg-pri px-5 py-1.5 text-[13px] font-semibold text-white">Bayar</a>}
                                </div>
                            </div>
                        ))}
                    </Kartu>

                    <Kartu judul="Reservasi besok" sub={`${tglPanjang(besok.tgl)} · kirim pengingat H-1`} n={besok.rows.length} tone="gold">
                        {besok.rows.length === 0 && <p className="text-[13px] text-[#8C8C8C]">Belum ada reservasi.</p>}
                        <div className="max-h-[320px] overflow-y-auto pr-1">
                            {besok.rows.map((a) => <Pengingat key={a.id} a={a} bisa={can.agendaUbah} />)}
                        </div>
                    </Kartu>

                    <div className="grid grid-cols-2 sm:grid-cols-3 gap-x-3 gap-y-2 rounded-3xl bg-white p-5 text-[13px]">
                        {(['booked', 'arrived', 'in_progress', 'done'] as const).map((s) => (
                            <span key={s} className="flex items-center gap-2"><i className="h-4 w-1 rounded-full" style={{ background: ST[s].bar }} />{ST[s].label}</span>
                        ))}
                    </div>
                </aside>
            </div>

            {selected && <DetailPanel s={selected} form={form} onClose={() => nav({ buka: null })} />}
            {baru && form && <FormPanel form={form} cabang={cabang} cabangNama={cabangNama} tgl={tgl} today={today} rentang={rentang} onClose={() => { setBaru(false); if (form.customer) nav({ customer: null }); }} onSaved={() => setBaru(false)} />}
            {libur && <LiburModal t={libur} tgl={tgl} onClose={() => setLibur(null)} />}
        </AppLayout>
    );
}

const Kartu = ({ judul, sub, n, tone, children }: { judul: string; sub: string; n: number; tone: 'red' | 'gold'; children: React.ReactNode }) => (
    <div className="rounded-3xl bg-white p-5">
        <div className="mb-3 flex items-start justify-between">
            <div><div className="text-[18px] font-semibold">{judul}</div><div className="text-[12px] text-[#8C8C8C]">{sub}</div></div>
            <span className={`grid size-7 place-items-center rounded-full text-[12px] font-semibold ${tone === 'red' ? 'bg-[#FDE8E6] text-[#E5483B]' : 'bg-[#FFF4D6] text-[#B7791F]'}`}>{n}</span>
        </div>
        {children}
    </div>
);

// Satu baris "Reservasi besok" = satu pelanggan (semua agendanya besok): sudah terkirim = centang + jam; belum = tombol hijau Kirim WA (wa.me, CS tinggal tekan kirim)
function Pengingat({ a, bisa }: { a: Baris; bisa: boolean }) {
    const catat = () => router.post(`/agenda/${a.id}/wa`, { jenis: 'pengingat', ids: a.ids }, { preserveScroll: true, preserveState: true });
    return (
        <div className="flex items-center justify-between border-b border-[#F0F0F0] py-2.5 last:border-0">
            <button onClick={() => nav({ buka: String(a.id) })} className="min-w-0 text-left">
                <div className="truncate text-[14px] font-semibold">{a.customer}</div>
                <div className="truncate text-[12px] text-[#8C8C8C]">{a.jam} · {a.layanan}</div>
            </button>
            {a.terkirim
                ? <span className="flex shrink-0 items-center gap-1 text-[12px] font-medium text-[#2EAE74]"><Icon name="check" className="size-4" /> Terkirim {a.terkirim}</span>
                : a.wa && bisa
                    ? <a href={a.wa} target="_blank" rel="noreferrer" onClick={catat} className="shrink-0 rounded-full bg-[#25B866] px-4 py-1.5 text-[13px] font-semibold text-white">Kirim WA</a>
                    : <span className="shrink-0 text-[12px] text-[#8C8C8C]">{a.wa ? '' : 'Tanpa HP'}</span>}
        </div>
    );
}
