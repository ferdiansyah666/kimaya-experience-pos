import { Head, Link, router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import type { CabangOpt } from '@/Components/CabangScope';
import { visit } from '@/Components/Filter';
import { Badge, Icon } from '@/Components/ui';
import AppLayout from '@/Layouts/AppLayout';
import { hpTampil, num, rp, rpRingkas, tglHari, tglLokal } from '@/lib/format';
import { BulanPills, CabangPill, KpiCard, SelectPill, type Tone } from '@/Pages/Analitik/shared';
import type { SharedProps } from '@/types';

type Seri = { tgl: string; penjualan: number; agenda: number };
type Akan = { tgl: string; ok: number; batal: number };
type Aktivitas = { id: number; status: string; customer: string; layanan: string | null; terapis: string | null; tambahan: number; nilai: number | null };
type Top = { nama: string; n: number; arah: number };
type Ultah = { id: number; nama: string; hp: string; cabang: string | null; klaim: boolean; terkirim: string | null; wa: string | null };
type Props = {
    branches: CabangOpt[]; cabang: number | null; hari: number; dari: string; sampai: string;
    kartu: { penjualan: number; agenda: number; akan: number; ok: number; batal: number };
    seri: Seri[]; akan: Akan[]; ultah: Ultah[]; aktivitas: Aktivitas[]; layanan: Top[]; produk: Top[];
};

const STATUS: Record<string, [string, 'green' | 'gold' | 'red' | 'blue' | 'grey']> = {
    booked: ['Terkonfirmasi', 'gold'], arrived: ['Hadir', 'blue'], in_progress: ['Dilayani', 'blue'], done: ['Selesai', 'green'], cancelled: ['Dibatalkan', 'red'], no_show: ['Tidak datang', 'grey'],
};
const HIJAU = '#2EAE74';
const BIRU = '#2563EB';
const MERAH = '#E5483B';

// Batas atas sumbu Y = 4 x langkah rapi (1, 2, 2.5, 5 x 10^n) supaya 4 garis bantu jatuh di angka bulat; bulat=true untuk hitungan (tanpa 2,5)
const batas = (maks: number, bulat = false) => {
    if (maks <= 0) return 4;
    const p = 10 ** Math.floor(Math.log10(maks / 4));
    return 4 * ([1, 2, 2.5, 5, 10].filter((k) => !bulat || k !== 2.5).map((k) => k * p).find((v) => v >= maks / 4) ?? maks / 4);
};

// Garis melengkung halus lewat semua titik
const halus = (p: [number, number][], bawah: number, atas: number) => {
    const y = (v: number) => Math.min(bawah, Math.max(atas, v));
    return p.map((c, k) => {
        if (!k) return `M${c[0].toFixed(1)},${c[1].toFixed(1)}`;
        const [p0, p1, p3] = [p[k - 2] ?? p[k - 1], p[k - 1], p[k + 1] ?? c];
        return `C${(p1[0] + (c[0] - p0[0]) / 6).toFixed(1)},${y(p1[1] + (c[1] - p0[1]) / 6).toFixed(1)} ${(c[0] - (p3[0] - p1[0]) / 6).toFixed(1)},${y(c[1] - (p3[1] - p1[1]) / 6).toFixed(1)} ${c[0].toFixed(1)},${c[1].toFixed(1)}`;
    }).join(' ');
};

function GrafikGaris({ seri }: { seri: Seri[] }) {
    const [i, setI] = useState<number | null>(null);
    const W = 640, H = 250, L = 46, R = 12, T = 12, B = 28;
    const maks = batas(Math.max(...seri.flatMap((s) => [s.penjualan, s.agenda])));
    const x = (k: number) => L + (seri.length === 1 ? (W - L - R) / 2 : (k * (W - L - R)) / (seri.length - 1));
    const y = (v: number) => T + (1 - v / maks) * (H - T - B);
    const garis = (f: (s: Seri) => number) => halus(seri.map((s, k) => [x(k), y(f(s))]), y(0), T);
    const langkah = Math.ceil(seri.length / 7);

    return (
        <div className="relative">
            <svg viewBox={`0 0 ${W} ${H}`} className="w-full" onMouseLeave={() => setI(null)}>
                {[0, 0.25, 0.5, 0.75, 1].map((f) => (
                    <g key={f}>
                        <line x1={L} x2={W - R} y1={y(maks * f)} y2={y(maks * f)} stroke="#E4E4E4" strokeDasharray="3 4" />
                        <text x={L - 8} y={y(maks * f) + 4} textAnchor="end" fontSize="11" fill="#8C8C8C">{maks * f >= 1_000_000 ? `${(maks * f) / 1_000_000} jt`.replace('.', ',') : maks * f}</text>
                    </g>
                ))}
                <path d={`${garis((s) => s.penjualan)} L${x(seri.length - 1)},${y(0)} L${x(0)},${y(0)} Z`} fill={BIRU} opacity="0.08" />
                <path d={garis((s) => s.agenda)} fill="none" stroke={HIJAU} strokeWidth="2.5" strokeLinejoin="round" />
                <path d={garis((s) => s.penjualan)} fill="none" stroke={BIRU} strokeWidth="2.5" strokeLinejoin="round" />
                {seri.map((s, k) => (
                    <g key={s.tgl}>
                        {k % langkah === 0 && <text x={x(k)} y={H - 8} textAnchor={k === seri.length - 1 ? 'end' : 'middle'} fontSize="11" fill="#8C8C8C">{tglLokal(s.tgl)}</text>}
                        <circle cx={x(k)} cy={y(s.agenda)} r={i === k ? 5 : 3.5} fill="#fff" stroke={HIJAU} strokeWidth="2" />
                        <circle cx={x(k)} cy={y(s.penjualan)} r={i === k ? 5 : 3.5} fill="#fff" stroke={BIRU} strokeWidth="2" />
                        <rect x={x(k) - (W - L - R) / seri.length / 2} y={T} width={(W - L - R) / seri.length} height={H - T - B} fill="transparent" onMouseEnter={() => setI(k)} />
                    </g>
                ))}
            </svg>
            {i !== null && (
                <div className="pointer-events-none absolute top-2 rounded-xl bg-[#323131] px-3 py-2 text-[12px] text-white" style={{ left: `${Math.min(Math.max((x(i) / W) * 100, 12), 78)}%` }}>
                    <div className="text-[#C8C8C8]">{tglLokal(seri[i].tgl)}</div>
                    <div className="font-semibold">Penjualan {rpRingkas(seri[i].penjualan)}</div>
                    <div className="font-semibold">Nilai agenda {rpRingkas(seri[i].agenda)}</div>
                </div>
            )}
        </div>
    );
}

function GrafikBatang({ data }: { data: Akan[] }) {
    const W = 360, H = 250, L = 30, B = 40, T = 12;
    const maks = batas(Math.max(...data.map((d) => d.ok + d.batal)), true);
    const y = (v: number) => T + (1 - v / maks) * (H - T - B);
    const lebar = (W - L) / data.length;
    return (
        <svg viewBox={`0 0 ${W} ${H}`} className="w-full">
            {[0, 0.25, 0.5, 0.75, 1].map((f) => (
                <g key={f}>
                    <line x1={L} x2={W} y1={y(maks * f)} y2={y(maks * f)} stroke="#E4E4E4" strokeDasharray="3 4" />
                    <text x={L - 6} y={y(maks * f) + 4} textAnchor="end" fontSize="11" fill="#8C8C8C">{Math.round(maks * f)}</text>
                </g>
            ))}
            {data.map((d, k) => {
                const cx = L + lebar * k + lebar / 2;
                const [, , tg] = d.tgl.split('-');
                const hr = new Date(d.tgl + 'T00:00:00').toLocaleDateString('id-ID', { weekday: 'short' });
                return (
                    <g key={d.tgl}>
                        <title>{`${tglLokal(d.tgl)}: ${d.ok} terkonfirmasi, ${d.batal} dibatalkan`}</title>
                        <rect x={cx - 14} y={y(d.ok)} width="28" height={y(0) - y(d.ok)} fill={HIJAU} rx="3" />
                        {d.batal > 0 && <rect x={cx - 14} y={y(d.ok + d.batal)} width="28" height={y(d.ok) - y(d.ok + d.batal)} fill={MERAH} rx="3" />}
                        <text x={cx} y={H - 22} textAnchor="middle" fontSize="11" fill="#5F5F5F">{hr}</text>
                        <text x={cx} y={H - 8} textAnchor="middle" fontSize="11" fontWeight="600">{Number(tg)}</text>
                    </g>
                );
            })}
        </svg>
    );
}

function Teratas({ judul, data }: { judul: string; data: Top[] }) {
    return (
        <section className="rounded-3xl bg-white p-6">
            <h2 className="text-[18px] font-semibold">{judul}</h2>
            <p className="mb-2 text-[12px] text-[#8C8C8C]">Panah: dibanding periode sebelumnya</p>
            {data.length === 0 && <div className="py-8 text-center text-[13px] text-[#8C8C8C]">Belum ada penjualan.</div>}
            {data.map((d, k) => (
                <div key={d.nama} className="flex items-center gap-3 border-b border-[#EEE] py-2.5 text-[14px] last:border-0">
                    <span className="w-4 text-[#8C8C8C]">{k + 1}</span>
                    <span className="min-w-0 flex-1 truncate">{d.nama}</span>
                    <span className={`flex items-center gap-1 font-semibold ${d.arah > 0 ? 'text-[#2EAE74]' : d.arah < 0 ? 'text-[#E5483B]' : ''}`}>{num(d.n)}{d.arah !== 0 && <span className="text-[10px]">{d.arah > 0 ? '▲' : '▼'}</span>}</span>
                </div>
            ))}
        </section>
    );
}

// Kartu "Ulang tahun hari ini": member yang berulang tahun. Tombol Kirim WA membuka wa.me berisi ajakan klaim benefit, lalu menandai baris (centang + jam)
function UlangTahun({ ultah, semuaCabang, bisa }: { ultah: Ultah[]; semuaCabang: boolean; bisa: boolean }) {
    return (
        <section className="mt-5 rounded-3xl bg-white p-6">
            <h2 className="text-[18px] font-semibold">Ulang tahun hari ini <span className="text-[14px] font-medium text-[#8C8C8C]">({ultah.length} member)</span></h2>
            <p className="mb-2 text-[12px] text-[#8C8C8C]">Kirim ucapan lewat WA dan ajak klaim benefit ulang tahun.</p>
            <div className="grid grid-cols-1 gap-x-8 md:grid-cols-2">
                {ultah.map((u) => (
                    <div key={u.id} className="flex items-center justify-between gap-3 border-b border-[#F0F0F0] py-2.5">
                        <div className="min-w-0">
                            <div className="truncate text-[14px] font-semibold">{u.nama}</div>
                            <div className="truncate text-[12px] text-[#8C8C8C]">{hpTampil(u.hp)}{semuaCabang && u.cabang ? ` · ${u.cabang}` : ''}</div>
                        </div>
                        {u.terkirim
                            ? <span className="flex shrink-0 items-center gap-1 text-[12px] font-medium text-[#2EAE74]"><Icon name="check" className="size-4" /> Terkirim {u.terkirim}</span>
                            : u.klaim
                                ? <span className="shrink-0 text-[12px] text-[#8C8C8C]">Sudah klaim</span>
                                : u.wa && bisa
                                    ? <a href={u.wa} target="_blank" rel="noreferrer" onClick={() => router.post(`/ultah/${u.id}`, {}, { preserveScroll: true, preserveState: true })} className="shrink-0 rounded-full bg-[#25B866] px-4 py-1.5 text-[13px] font-semibold text-white">Kirim WA</a>
                                    : null}
                    </div>
                ))}
            </div>
        </section>
    );
}

export default function Beranda({ branches, cabang, hari, dari, sampai, kartu, seri, akan, ultah, aktivitas, layanan, produk }: Props) {
    const bisaAgenda = usePage<SharedProps>().props.menu.some((m) => m.key === 'agenda'); // Owner hanya punya Beranda dan Analitik
    const periode = `${tglLokal(dari)} - ${tglLokal(sampai, true)}`;
    const cards: [string, string, string, string, Tone][] = [
        ['Total penjualan', rp(kartu.penjualan), periode, 'cash', 'pri'],
        ['Nilai agenda', rp(kartu.agenda), periode, 'kasir', 'green'],
        ['Agenda akan datang', `${num(kartu.akan)} agenda`, `${num(kartu.ok)} terkonfirmasi`, 'clock', 'gold'],
        ['Dibatalkan', `${num(kartu.batal)} agenda`, '7 hari ke depan', 'batal', 'red'],
    ];

    return (
        <AppLayout
            title="Beranda"
            subtitle={`${cabang ? branches.find((b) => b.id === cabang)?.name : 'Semua cabang'} · ${tglHari(sampai)}`}
            action={
                <>
                    <CabangPill branches={branches} cabang={cabang} />
                    <BulanPills dari={dari} sampai={sampai} />
                    {/* hari 0 = rentang bebas: "Pilih tanggal" memulai dari rentang yang sedang tampil, lalu dua isian tanggal muncul */}
                    <SelectPill icon="agenda" value={hari || 'pilih'} onChange={(v) => visit(v === 'pilih' ? { hari: null, dari, sampai } : { hari: v, dari: null, sampai: null })}>
                        {[7, 14, 30].map((n) => <option key={n} value={n}>{n} hari terakhir</option>)}
                        <option value="pilih">Pilih tanggal</option>
                    </SelectPill>
                    {!hari && (
                        <div className="flex items-center gap-2">
                            <input type="date" value={dari} max={sampai} onChange={(e) => e.target.value && visit({ dari: e.target.value })} className="h-10 rounded-xl border border-[#E4E4E4] bg-white px-3 text-[13px] outline-none" />
                            <span className="text-[13px] text-[#8C8C8C]">s.d.</span>
                            <input type="date" value={sampai} min={dari} onChange={(e) => e.target.value && visit({ sampai: e.target.value })} className="h-10 rounded-xl border border-[#E4E4E4] bg-white px-3 text-[13px] outline-none" />
                        </div>
                    )}
                </>
            }
        >
            <Head title="Beranda" />
            <div className="grid grid-cols-2 xl:grid-cols-4 gap-3 sm:gap-5">
                {cards.map(([label, nilai, ket, ikon, tone]) => <KpiCard key={label} label={label} value={nilai} sub={ket} icon={ikon} tone={tone} />)}
            </div>

            {ultah.length > 0 && <UlangTahun ultah={ultah} semuaCabang={!cabang} bisa={bisaAgenda} />}

            <div className="mt-5 grid grid-cols-1 lg:grid-cols-[minmax(0,5fr)_minmax(0,3fr)] gap-5">
                <section className="rounded-3xl bg-white p-6">
                    <div className="mb-2 flex items-center justify-between">
                        <div className="flex items-center gap-4"><h2 className="text-[18px] font-semibold">Penjualan terakhir</h2><span className="flex items-center gap-1.5 text-[12px]"><i className="h-0.5 w-4 bg-[#2563EB]" />Penjualan</span><span className="flex items-center gap-1.5 text-[12px]"><i className="h-0.5 w-4 bg-[#2EAE74]" />Nilai agenda</span></div>
                        <Link href="/analitik/harian" className="text-[13px] font-medium text-pri">Laporan harian &rarr;</Link>
                    </div>
                    <GrafikGaris seri={seri} />
                </section>
                <section className="rounded-3xl bg-white p-6">
                    <div className="flex items-start justify-between"><div><h2 className="text-[18px] font-semibold">Agenda akan datang</h2><p className="text-[12px] text-[#8C8C8C]">7 hari ke depan</p></div><div className="text-[12px]"><span className="mr-3 inline-flex items-center gap-1.5"><i className="size-2 rounded-full bg-[#2EAE74]" />Terkonfirmasi</span><span className="inline-flex items-center gap-1.5"><i className="size-2 rounded-full bg-[#E5483B]" />Dibatalkan</span></div></div>
                    <GrafikBatang data={akan} />
                </section>
            </div>

            <div className="mt-5 grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-[minmax(0,2fr)_minmax(0,1fr)_minmax(0,1fr)] gap-5">
                <section className="rounded-3xl bg-white p-6">
                    <div className="flex items-center justify-between"><div><h2 className="text-[18px] font-semibold">Aktivitas agenda</h2><p className="text-[12px] text-[#8C8C8C]">{hari ? `${hari} hari terakhir` : periode}</p></div>{bisaAgenda && <Link href="/agenda" className="text-[13px] font-medium text-pri">Buka agenda &rarr;</Link>}</div>
                    <div className="mt-3 space-y-2">
                        {aktivitas.length === 0 && <div className="py-8 text-center text-[13px] text-[#8C8C8C]">Belum ada agenda di periode ini.</div>}
                        {aktivitas.map((a) => {
                            const [label, tone] = STATUS[a.status] ?? [a.status, 'grey' as const];
                            return (
                                <div key={a.id} className="flex items-center gap-3 rounded-2xl bg-[#F6F6F6] px-4 py-3">
                                    <span className="grid size-10 shrink-0 place-items-center rounded-full bg-pri-tint text-pri"><Icon name="leaf" /></span>
                                    <div className="min-w-0 flex-1"><div className="truncate text-[14px] font-medium">{a.layanan ?? '-'}</div><div className="truncate text-[12px] text-[#8C8C8C]">{a.customer}{a.terapis && ` · dengan ${a.terapis}`}{a.tambahan > 0 && ` · +${a.tambahan} layanan`}</div></div>
                                    <span className="w-32 text-center"><Badge tone={tone}>{label}</Badge></span>
                                    <span className="w-24 text-right text-[14px] font-semibold">{rp(a.nilai ?? 0)}</span>
                                </div>
                            );
                        })}
                    </div>
                </section>
                <Teratas judul="Layanan teratas" data={layanan} />
                <Teratas judul="Produk teratas" data={produk} />
            </div>
        </AppLayout>
    );
}
