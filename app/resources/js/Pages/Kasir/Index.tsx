import { router } from '@inertiajs/react';
import { toast } from '@/Components/Toaster';
import { useEffect, useRef, useState } from 'react';
import ScanKode from '@/Components/ScanKode';
import { JamInput, Badge, Btn, Icon, InputRp, inputCls } from '@/Components/ui';
import AppLayout from '@/Layouts/AppLayout';
import { hpTampil, num, rp, tglLokal } from '@/lib/format';
import { CustomerForm } from '../Customer/Modals';
import DaftarVoucher from '@/Components/VoucherMilik';
import { nilaiTeks, TIPE } from '../Voucher/shared';
import { PilihCabang, PilihLayanan } from './Modals';
import { digit, pesanPertama, postJson, uang, type Bayar, type Cust, type Disc, type Hasil, type Layanan, type Line, type Metode, type Paket, type Props, type Tip, type Varian } from './shared';

const key = () => Math.random().toString(36).slice(2);
const sel = 'h-10 w-full rounded-xl border border-[#E4E4E4] bg-white px-3 text-[13px] outline-none focus:border-pri';
const hariIni = () => new Date().toLocaleDateString('id-ID', { timeZone: 'Asia/Jakarta', weekday: 'long', day: 'numeric', month: 'short', year: 'numeric' });

// tanggal & jam sekarang di WIB (jam dibulatkan ke bawah per 5 menit), untuk melengkapi jadwal yang baru diisi separuh
const wib = () => {
    const d = new Date();
    const jm = new Intl.DateTimeFormat('en-GB', { timeZone: 'Asia/Jakarta', hour: '2-digit', minute: '2-digit', hour12: false }).format(d);
    return { tgl: new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Jakarta' }).format(d), jam: `${jm.slice(0, 3)}${String(Math.floor(Number(jm.slice(3, 5)) / 5) * 5).padStart(2, '0')}` };
};

export default function Kasir(props: Props) {
    const { cabang, branches, layanan, paket, produk, terapis, cs, metode, diskon, member, poin, voucher, metodeVoucher, prefill } = props;

    const [tab, setTab] = useState<'layanan' | 'paket' | 'produk' | 'voucher' | 'magic'>('layanan');
    // baris kode voucher di pembayaran (boleh beberapa, dihitung berurutan oleh server); jumlah = bagian saldo gift yang dipakai
    const [vchs, setVchs] = useState<{ key: number; code: string; jumlah?: string }[]>([]);
    const isiKode = (c: string) => /[A-Za-z0-9]/.test(c);
    const nomorVch = useRef(0);
    const tambahVch = (code = '') => {
        const key = ++nomorVch.current;   // kunci dibuat di luar updater: updater harus murni
        setVchs((vs) => (code && vs.some((v) => v.code === code) ? vs : [...vs, { key, code }]));
    };
    const ubahVch = (key: number, p: { code?: string; jumlah?: string }) => setVchs((vs) => vs.map((v) => (v.key === key ? { ...v, ...p } : v)));
    const [scan, setScan] = useState(false);
    const kotakVoucher = useRef<HTMLDivElement>(null);
    const [kat, setKat] = useState('');
    const [q, setQ] = useState('');
    const [lines, setLines] = useState<Line[]>([]);
    const [cust, setCust] = useState<Cust | null>(null);
    const [trx, setTrx] = useState<Disc>({ kind: 'none' });
    const [bayar, setBayar] = useState<Bayar[]>([]);
    const [tips, setTips] = useState<Tip[]>([]);   // tip per terapis, dibayar bersama tagihan
    const [note, setNote] = useState('');
    // CS bertugas (komisi penjualan voucher dan Magic Card): awalnya CS yang sedang jam kerja; satu-satunya CS langsung terpilih
    const [csId, setCsId] = useState(() => String((cs.find((c) => c.bertugas) ?? (cs.length === 1 ? cs[0] : null))?.id ?? ''));
    const [jadwal, setJadwal] = useState('');   // jam mulai layanan (WIB, 'YYYY-MM-DDTHH:mm'); kosong = sekarang
    const [selesai, setSelesai] = useState('');   // jam selesai sebenarnya (WIB, 'HH:mm'); kosong = dari durasi
    const [hasil, setHasil] = useState<Hasil | null>(null);
    // hasil cek kode muncul di bawah area gulir: gulirkan supaya kasir langsung melihatnya
    useEffect(() => { kotakVoucher.current?.scrollIntoView({ block: 'nearest', behavior: 'smooth' }); }, [vchs.length, hasil?.vouchers.length]);
    const [galat, setGalat] = useState('');
    const [proses, setProses] = useState(false);
    const [pilih, setPilih] = useState<Layanan | null>(null);
    const [cari, setCari] = useState('');
    const [custBaru, setCustBaru] = useState(false);
    const [hasilCari, setHasilCari] = useState<{ id: number; name: string; phone: string | null; member_id: string | null }[]>([]);

    const eligible = (id?: number) => !!id && member.varian.includes(id);
    const adaMember = lines.some((l) => l.discount.kind === 'member');
    const kategori = [...new Set(layanan.map((s) => s.kategori))];

    // ---- diskon member/ulang tahun dipilih manual oleh kasir (dropdown), tidak otomatis; tapi tetap dicabut otomatis
    // bila jadi tidak berhak lagi (customer diganti, bukan member, treatment tidak eligible, dsb)
    const nilai = (l: Line, c: Cust | null): Line => {
        const d = l.discount;
        if (l.type !== 'service' || l.package_item_id) return l;
        if (d.kind === 'birthday' && !(c?.birthday && !c.birthday.claimed && l.variant_id === c.birthday.variantId)) return { ...l, discount: { kind: 'none' } };
        if (d.kind === 'member' && !(c?.memberId && eligible(l.variant_id))) return { ...l, discount: { kind: 'none' } };

        return l;
    };
    const pasangCust = (c: Cust | null) => {
        setCust(c);
        setLines((ls) => ls.filter((l) => !(l.type === 'membership' && c?.memberId)).map((l) => nilai(l, c)));
        if (!c?.memberId) setBayar((b) => b.filter((x) => x.type !== 'point'));
    };
    const ambilCust = (id: number) => fetch(`/kasir/customer/${id}`, { headers: { Accept: 'application/json' } }).then((r) => r.json() as Promise<Cust>);

    const tambahLayanan = (s: Layanan, v: Varian, options: Line['options'], terapisId: number | null = null) => {
        setLines((ls) => [...ls, nilai({ key: key(), type: 'service', service: s, variant_id: v.id, name: s.name, qty: 1, therapist_id: terapisId, options, discount: { kind: 'none' } }, cust)]);
        toast(`${s.name} (${v.durasi} menit) ditambahkan ke keranjang.`);
    };
    const cariVarian = (id: number) => { const s = layanan.find((x) => x.variants.some((v) => v.id === id)); return s ? { s, v: s.variants.find((v) => v.id === id)! } : null; };
    const barisPaket = (p: Paket, i: Paket['items'][number], grup: string, therapist: number | null = null, opsi?: { product_id: number }[]): Line[] => {
        const f = cariVarian(i.variant_id);
        if (!f) return [];
        const pilih = opsi ?? (i.product_id ? [{ product_id: i.product_id }] : []);
        return [{ key: key(), type: 'service', service: f.s, variant_id: f.v.id, name: f.s.name, qty: 1, therapist_id: therapist, discount: { kind: 'none' }, package_item_id: i.id, paket: { key: grup, name: p.name },
            options: pilih.map((o) => ({ product_id: o.product_id, label: f.v.pilihan.find((x) => x.id === o.product_id)?.name ?? '' })) }];
    };
    const tambahPaket = (p: Paket) => {
        const grup = key();
        setLines((ls) => [...ls, ...p.items.flatMap((i) => barisPaket(p, i, grup))]);
        toast(`${p.name} ditambahkan ke keranjang.`);
    };
    const klikLayanan = (s: Layanan) => (s.variants.length === 1 ? tambahLayanan(s, s.variants[0], []) : setPilih(s));
    const tambahProduk = (id: number) => {
        const p = produk.find((x) => x.id === id)!;
        setLines((ls) => (ls.some((l) => l.product_id === id) ? ls.map((l) => (l.product_id === id ? { ...l, qty: Math.min(99, l.qty + 1) } : l)) : [...ls, { key: key(), type: 'product', product_id: id, name: p.name, qty: 1, therapist_id: null, options: [], discount: { kind: 'none' } }]));
        toast(`${p.name} ditambahkan ke keranjang.`);
    };
    const tambahVoucher = (id: number) => {
        const v = voucher.find((x) => x.id === id)!;
        // gift: tiap baris punya nominal sendiri, jadi selalu baris baru
        setLines((ls) => ((v.type !== 'gift' || v.min === v.max) && ls.some((l) => l.voucher_id === id) ? ls.map((l) => (l.voucher_id === id ? { ...l, qty: Math.min(99, l.qty + 1) } : l)) : [...ls, { key: key(), type: 'voucher', voucher_id: id, name: v.name, qty: 1, therapist_id: null, options: [], discount: { kind: 'none' }, ...(v.type === 'gift' && v.min !== v.max ? { amount: '' } : {}), ...(v.compliment ? { reason: '' } : {}) }]));
        toast(`${v.name} ditambahkan ke keranjang.`);
    };
    const ubah = (k: string, patch: Partial<Line>) => setLines((ls) => ls.map((l) => (l.key === k ? nilai({ ...l, ...patch }, cust) : l)));

    // ---- prefill dari Agenda (Bayar) atau Customer
    useEffect(() => {
        if (!prefill) return;
        ambilCust(prefill.customer_id).then((c) => {
            setCust(c);
            setLines(prefill.items.flatMap((i) => {
                const p = i.package_item_id ? paket.find((x) => x.items.some((y) => y.id === i.package_item_id)) : undefined;
                if (p) return barisPaket(p, p.items.find((y) => y.id === i.package_item_id)!, `pf-${p.id}`, i.therapist_id, i.options).map((l) => ({ ...l, tambahan: i.tambahan }));
                const s = layanan.find((x) => x.variants.some((v) => v.id === i.variant_id));
                if (!s) return [];
                const opsi = i.options.map((o) => ({ ...o, label: s.variants.find((v) => v.id === i.variant_id)?.pilihan.find((p) => p.id === o.product_id)?.name ?? '' }));

                return [nilai({ key: key(), type: 'service', service: s, variant_id: i.variant_id, name: s.name, qty: 1, therapist_id: i.therapist_id, tambahan: i.tambahan, options: opsi, discount: { kind: 'none' } }, c)];
            }));
        });
    }, []);

    // ---- cari customer
    useEffect(() => {
        if (cari.trim().length < 2) { setHasilCari([]); return; }
        const t = setTimeout(() => fetch(`/customer/cari?q=${encodeURIComponent(cari)}`, { headers: { Accept: 'application/json' } }).then((r) => r.json()).then(setHasilCari), 300);

        return () => clearTimeout(t);
    }, [cari]);

    // ---- kiriman ke server (pratinjau dan simpan memakai bentuk yang sama)
    const itemsBody = lines.map((l) => ({ type: l.type, variant_id: l.variant_id, package_item_id: l.package_item_id, product_id: l.product_id, voucher_id: l.voucher_id, amount: l.amount ? Number(l.amount) : undefined, reason: l.reason, qty: l.qty, therapist_id: l.therapist_id, tambahan: l.tambahan?.filter(Boolean), options: l.options.map((o) => ({ product_id: o.product_id })), discount: l.discount }));
    const body = () => ({
        customer_id: cust?.id ?? null, appointment_id: prefill?.appointment_id ?? null, cs_id: csId ? Number(csId) : null, note, jadwal: jadwal || null, selesai: selesai || null, items: itemsBody, trx: trx.kind === 'none' ? null : trx,
        payments: [...(metodeVoucher ? vchs.filter((v) => isiKode(v.code)).map((v) => ({ method_id: metodeVoucher, code: v.code, amount: v.jumlah ? Number(v.jumlah) : undefined })) : []), ...bayar.filter((b) => Number(b.amount) > 0).map((b) => ({
            method_id: b.method_id, amount: Number(b.amount), tendered: b.type === 'cash' && b.tendered ? Number(b.tendered) : undefined,
            points: b.type === 'point' ? Math.round((Number(b.amount) / poin.redeem_value) * poin.redeem_step) : undefined,
        }))],
        tips: tips.filter((t) => t.therapist_id || Number(t.amount) > 0).map((t) => ({ therapist_id: Number(t.therapist_id) || null, amount: Number(t.amount) || 0 })),
    });
    const sidik = JSON.stringify(body());
    const sudahTolak = useRef<string[]>([]);
    useEffect(() => {
        if (!lines.length) { setHasil(null); setGalat(''); return; }
        let batal = false;
        const t = setTimeout(async () => {
            const r = await postJson('/kasir/hitung', body());
            const j = await r.json();
            if (batal) return;
            if (r.ok) {
                setHasil(j); setGalat('');
                // kode yang ditolak juga muncul di pojok kanan atas, sekali per kode dan alasan
                const tolak: string[] = (j.vouchers ?? []).filter((v: { error?: string }) => v.error).map((v: { code: string; error: string }) => `${v.code}: ${v.error}`);
                tolak.filter((x) => !sudahTolak.current.includes(x)).forEach((x) => toast(x, 'gagal'));
                sudahTolak.current = tolak;
            } else setGalat(pesanPertama(j.errors ?? { x: j.message }));
        }, 250);

        return () => { batal = true; clearTimeout(t); };
    }, [sidik]);

    const tambahBayar = (m: Metode) => {
        const sisa = Math.max(0, hasil?.remaining ?? 0);
        const maks = m.type === 'point' ? Math.floor(Math.min(sisa, Math.floor((cust?.points ?? 0) / poin.redeem_step) * poin.redeem_value) / poin.redeem_value) * poin.redeem_value : sisa;
        setBayar((b) => [...b, { key: key(), method_id: m.id, type: m.type, name: m.name, amount: String(maks), tendered: '' }]);
    };
    const ubahBayar = (k: string, patch: Partial<Bayar>) => setBayar((b) => b.map((x) => (x.key === k ? { ...x, ...patch } : x)));

    const kirim = () => {
        setProses(true);
        router.post('/kasir/bayar', body(), { onError: (e) => setGalat(pesanPertama(e)), onFinish: () => setProses(false) });
    };
    const bayarNanti = () => {
        setProses(true);
        router.post('/kasir/bayar-nanti', { customer_id: cust?.id ?? null, items: itemsBody }, { onError: (e) => setGalat(pesanPertama(e)), onFinish: () => setProses(false) });
    };

    // ---- pilihan dropdown diskon per baris
    const opsiDiskon = (l: Line) => {
        const lain = lines.some((x) => x.key !== l.key && x.discount.kind === 'member');
        const ultah = cust?.birthday && !cust.birthday.claimed && l.type === 'service' && l.variant_id === cust.birthday.variantId && !lines.some((x) => x.key !== l.key && x.discount.kind === 'birthday');
        const bebas = !lain;

        return [
            { v: 'none', t: 'Tanpa diskon', off: false },
            ...(cust?.memberId && l.type === 'service' && eligible(l.variant_id) ? [{ v: 'member', t: `Member ${member.percent}%`, off: false }] : []),
            ...(ultah ? [{ v: 'birthday', t: 'Ulang tahun (gratis)', off: false }] : []),
            ...diskon.map((d) => ({ v: `preset:${d.id}`, t: `${d.name} (${d.type === 'percent' ? `${d.value}%` : rp(d.value)})`, off: !bebas })),
            { v: 'manual', t: 'Manual...', off: !bebas },
        ];
    };
    const nilaiDiskon = (d: Disc) => (d.kind === 'preset' ? `preset:${d.type_id}` : d.kind);
    const pilihDiskon = (v: string): Disc => (v.startsWith('preset:') ? { kind: 'preset', type_id: Number(v.slice(7)) } : v === 'manual' ? { kind: 'manual', mode: 'nominal', value: 0, reason: '' } : { kind: v as Disc['kind'] });
    const diskonManual = (d: Disc, set: (d: Disc) => void) => (
        <div className="mt-2 grid grid-cols-[88px_1fr] gap-2">
            <select value={d.mode} onChange={(e) => set({ ...d, mode: e.target.value as 'percent' | 'nominal' })} className={sel}><option value="nominal">Rp</option><option value="percent">%</option></select>
            <input inputMode="numeric" placeholder={d.mode === 'percent' ? 'Persen' : 'Nominal'} value={d.value ? num(d.value) : ''} onChange={(e) => set({ ...d, value: Number(digit(e.target.value)) })} className={sel} />
            <input placeholder="Alasan diskon (wajib)" value={d.reason ?? ''} onChange={(e) => set({ ...d, reason: e.target.value })} className={`${sel} col-span-2`} />
        </div>
    );

    // ---- katalog
    const cocok = (n: string) => n.toLowerCase().includes(q.toLowerCase());
    const jmlTerapisLengkap = lines.every((l) => l.type !== 'service' || l.therapist_id);
    const adaLayanan = lines.some((l) => l.type === 'service');
    // jam selesai otomatis = mulai + total durasi layanan yang masuk Agenda (yang punya terapis), untuk pembanding isian Jam selesai
    const durasi = lines.reduce((s, l) => s + (l.type === 'service' && l.therapist_id ? (l.service!.variants.find((v) => v.id === l.variant_id)?.durasi ?? 0) * l.qty : 0), 0);
    const [jm, mm] = (jadwal.slice(11) || wib().jam).split(':').map(Number);
    const otomatis = durasi ? `${String(Math.floor((jm * 60 + mm + durasi) / 60) % 24).padStart(2, '0')}.${String((mm + durasi) % 60).padStart(2, '0')}` : '';
    const bolehNanti = !!cust && lines.length > 0 && lines.every((l) => l.type === 'service') && jmlTerapisLengkap && !proses;
    const kurangCs = !csId;   // CS bertugas wajib di setiap transaksi
    const bolehBayar = !!hasil && lines.length > 0 && hasil.problems.length === 0 && !galat && !proses && !kurangCs;
    const card = 'rounded-[20px] bg-white p-5 text-left shadow-[0_1px_2px_#0000000A] transition hover:ring-2 hover:ring-pri/40';

    return (
        <AppLayout
            title="Kasir"
            subtitle={`${cabang?.name ?? 'Pilih cabang'} · ${hariIni()}`}
            action={branches.length > 0 && cabang && <select value={cabang.id} onChange={(e) => router.post('/kasir/cabang', { branch_id: Number(e.target.value) }, { onSuccess: () => window.location.reload() })} className="h-12 rounded-full bg-white px-5 text-[14px] outline-none">{branches.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}</select>}
        >
            <div className="grid grid-cols-1 lg:grid-cols-[minmax(0,1fr)_440px] items-start gap-6">
                {/* ---------- katalog */}
                <div>
                    <div className="flex flex-wrap items-center gap-3">
                        <div className="flex max-w-full overflow-x-auto rounded-full bg-white p-1">
                            {([['layanan', 'Layanan'], ['paket', 'Paket'], ['produk', 'Produk'], ['voucher', 'Voucher'], ['magic', 'Magic Card']] as const).map(([k, t]) => (
                                <button key={k} onClick={() => setTab(k)} className={`h-10 shrink-0 whitespace-nowrap rounded-full px-4 text-[14px] sm:px-5 ${tab === k ? 'bg-pri font-semibold text-white' : 'text-[#2B2B2B]'}`}>{t}</button>
                            ))}
                        </div>
                        {tab === 'layanan' && <select value={kat} onChange={(e) => setKat(e.target.value)} className="h-12 rounded-full bg-white px-5 text-[14px] outline-none"><option value="">Semua kategori</option>{kategori.map((k) => <option key={k}>{k}</option>)}</select>}
                        {(tab === 'layanan' || tab === 'produk') && <label className="flex h-12 flex-1 items-center gap-2 rounded-full bg-white px-5"><Icon name="search" className="size-5 text-[#8C8C8C]" /><input value={q} onChange={(e) => setQ(e.target.value)} placeholder="Cari..." className="w-full bg-transparent text-[14px] outline-none" /></label>}
                    </div>

                    <div className="mt-4 grid grid-cols-2 sm:grid-cols-3 gap-3 sm:gap-4">
                        {tab === 'layanan' && layanan.filter((s) => (!kat || s.kategori === kat) && cocok(s.name)).map((s) => (
                            <button key={s.id} onClick={() => klikLayanan(s)} className={card}>
                                <div className="text-[17px] font-semibold">{s.name}</div>
                                <span className="mt-1 inline-block rounded-full bg-[#F1F1F1] px-3 py-0.5 text-[12px] font-medium text-[#5F5F5F]">{s.kategori}</span>
                                <div className="mt-4 text-[13px] text-[#5F5F5F]">{s.variants.length > 1 ? `${s.variants.length} varian · mulai ${rp(Math.min(...s.variants.map((v) => v.price)))}` : `${s.variants[0].durasi} menit · ${rp(s.variants[0].price)}`}</div>
                            </button>
                        ))}
                        {tab === 'paket' && paket.map((p) => {
                            const isi = p.items.map((i) => ({ i, f: cariVarian(i.variant_id) }));
                            const normal = isi.reduce((n, x) => n + (x.f?.v.price ?? 0), 0);
                            const harga = p.items.reduce((n, i) => n + i.price, 0);
                            return (
                                <button key={p.id} onClick={() => tambahPaket(p)} className={card}>
                                    <div className="text-[17px] font-semibold">{p.name}</div>
                                    <ul className="mt-2 space-y-0.5 text-[12px] text-[#5F5F5F]">{isi.map(({ i, f }) => <li key={i.id}>{f?.s.name} {f?.v.durasi} mnt{i.product_id && f ? ` - ${f.v.pilihan.find((x) => x.id === i.product_id)?.name ?? ''}` : ''}</li>)}</ul>
                                    <div className="mt-3 flex items-baseline gap-2"><b className="text-[15px]">{rp(harga)}</b>{normal > harga && <s className="text-[12px] text-[#8C8C8C]">{rp(normal)}</s>}</div>
                                </button>
                            );
                        })}
                        {tab === 'paket' && !paket.length && <div className="col-span-full grid h-40 place-items-center text-[13px] text-[#8C8C8C]">Belum ada paket aktif. Buat di menu Layanan &gt; Paket.</div>}
                        {tab === 'produk' && produk.filter((p) => cocok(p.name)).map((p) => (
                            <button key={p.id} onClick={() => tambahProduk(p.id)} className={card}>
                                <div className="text-[17px] font-semibold">{p.name}</div>
                                <div className="mt-1 text-[12px] text-[#8C8C8C]">{p.sku}</div>
                                <div className="mt-4 flex items-end justify-between text-[13px]"><b className="text-[15px]">{rp(p.price)}</b><span className={p.stok <= 0 ? 'text-[#E5483B]' : 'text-[#8C8C8C]'}>stok {num(p.stok)} {p.unit}</span></div>
                            </button>
                        ))}
                        {tab === 'voucher' && voucher.map((v) => (
                            <button key={v.id} onClick={() => tambahVoucher(v.id)} className={card}>
                                <div className="text-[17px] font-semibold">{v.name}</div>
                                <span className={`mt-1 inline-block rounded-full px-3 py-0.5 text-[12px] font-medium ${v.compliment ? 'bg-[#FFF4D6] text-[#B7791F]' : v.type === 'nominal' ? 'bg-pri-tint text-pri' : v.type === 'percent' ? 'bg-[#FFF4D6] text-[#B7791F]' : v.type === 'gift' ? 'bg-[#EFEAFB] text-[#7C5CDB]' : 'bg-[#E3F6EC] text-[#2EAE74]'}`}>{v.compliment ? 'E-Gift Compliment' : TIPE[v.type][0]}{!v.compliment && v.type !== 'free_treatment' && v.type !== 'gift' && ` ${nilaiTeks(v.type, v.value, v.max_discount)}`}</span>
                                <div className="mt-3 text-[13px] text-[#5F5F5F]">{v.layanan}{v.pakai && <> &middot; {v.pakai}</>} &middot; berlaku {v.masa}</div>
                                <div className="mt-2 flex items-baseline gap-2"><b className="text-[15px]">{v.compliment ? 'Gratis' : v.type === 'gift' ? (v.min === v.max ? rp(v.min ?? 0) : `${rp(v.min ?? 0)} - ${rp(v.max ?? 0)}`) : rp(v.price)}</b>{v.normal && !v.compliment && <s className="text-[13px] text-[#ABABAB]">{rp(v.normal)}</s>}{v.sisa !== null && <span className="ms-auto text-[12px] text-[#8C8C8C]">sisa {num(v.sisa)}</span>}</div>
                            </button>
                        ))}
                        {tab === 'voucher' && !voucher.length && <div className="col-span-full grid h-40 place-items-center text-[13px] text-[#8C8C8C]">Belum ada voucher yang dijual di cabang ini.</div>}
                        {tab === 'magic' && (
                            <div className={`${card} col-span-full sm:col-span-2 hover:ring-0`}>
                                <div className="text-[17px] font-semibold">Magic Card</div>
                                <div className="mt-1 text-[13px] text-[#5F5F5F]">Diskon member {member.percent}% untuk layanan pilihan, kumpulkan poin, dan treatment gratis di bulan ulang tahun.</div>
                                <div className="mt-4 flex items-center justify-between">
                                    <b className="text-[18px]">{rp(member.price)}</b>
                                    <Btn disabled={!cust || !!cust.memberId || !cust.lengkap || lines.some((l) => l.type === 'membership')} onClick={() => { setLines((ls) => [...ls, { key: key(), type: 'membership', name: 'Magic Card', qty: 1, therapist_id: null, options: [], discount: { kind: 'none' } }]); toast('Magic Card ditambahkan ke keranjang.'); }}>Tambah ke keranjang</Btn>
                                </div>
                                <div className="mt-2 text-[12px] text-[#E5483B]">{!cust ? 'Pilih customer dulu di keranjang.' : cust.memberId ? `${cust.name} sudah menjadi member.` : !cust.lengkap ? 'Lengkapi nomor HP dan tanggal lahir di menu Customer dulu.' : ''}</div>
                            </div>
                        )}
                    </div>
                </div>

                {/* ---------- keranjang */}
                <aside className="flex flex-col rounded-3xl bg-white p-4 lg:sticky lg:top-8 lg:h-[calc(100vh-8rem)]">
                    {/* satu area gulir (customer, keranjang, total, pembayaran); tombol aksi tetap di bawah */}
                    <div className="min-h-0 flex-1 overflow-auto">
                    {cust ? (
                        <div className="flex items-center justify-between rounded-2xl bg-[#F7F7F7] px-4 py-3">
                            <div>
                                <div className="flex items-center gap-2 text-[16px] font-semibold">{cust.name}{cust.memberId && <Badge tone="gold">Member</Badge>}</div>
                                <div className="text-[12px] text-[#8C8C8C]">{hpTampil(cust.phone)}{cust.memberId && ` · ${cust.memberId} · ${num(cust.points)} poin`}</div>
                            </div>
                            <button onClick={() => pasangCust(null)} className="text-[#8C8C8C]"><Icon name="close" className="size-5" /></button>
                        </div>
                    ) : (
                        <div className="relative">
                            <div className="flex gap-2">
                                <label className="flex h-12 min-w-0 flex-1 items-center gap-2 rounded-2xl bg-[#F7F7F7] px-4"><Icon name="search" className="size-5 shrink-0 text-[#8C8C8C]" /><input value={cari} onChange={(e) => setCari(e.target.value)} placeholder="Cari customer (nama / HP), kosong = Umum" className="w-full min-w-0 bg-transparent text-[13px] outline-none" /></label>
                                <button onClick={() => setCustBaru(true)} title="Tambah customer baru" className="flex h-12 shrink-0 items-center gap-1 rounded-2xl bg-pri-tint px-4 text-[13px] font-semibold text-pri"><Icon name="plus" className="size-4" /> Baru</button>
                            </div>
                            {hasilCari.length > 0 && (
                                <div className="absolute z-10 mt-1 w-full overflow-hidden rounded-2xl border border-[#E4E4E4] bg-white shadow-lg">
                                    {hasilCari.map((c) => (
                                        <button key={c.id} onClick={() => { ambilCust(c.id).then(pasangCust); setCari(''); setHasilCari([]); }} className="flex w-full items-center justify-between px-4 py-2.5 text-left text-[13px] hover:bg-[#F7F7F7]">
                                            <span><b>{c.name}</b> <span className="text-[#8C8C8C]">{hpTampil(c.phone)}</span></span>{c.member_id && <Badge tone="gold">Member</Badge>}
                                        </button>
                                    ))}
                                </div>
                            )}
                        </div>
                    )}
                    {cust?.birthday && !cust.birthday.claimed && <div className="mt-2 rounded-xl bg-[#FFF4D6] px-3 py-2 text-[12px] text-[#B7791F]">Benefit ulang tahun: {cust.birthday.treatment} gratis, berlaku s/d {tglLokal(cust.birthday.until)}.</div>}
                    {/* voucher aktif milik customer; Pakai = isi kode ke baris Voucher di pembayaran (aturan sama dengan tombol + Voucher) */}
                    {cust && cust.vouchers.length > 0 && (
                        <div className="mt-2">
                            <div className="mb-1 text-[12px] font-semibold text-[#5F5F5F]">Voucher aktif ({cust.vouchers.length})</div>
                            <DaftarVoucher items={cust.vouchers} onPakai={metodeVoucher ? (code) => tambahVch(code) : undefined} pakaiOff={!lines.length} />
                        </div>
                    )}

                    <div className="mt-3 space-y-3">
                        {!lines.length && <div className="grid h-40 place-items-center text-center text-[13px] text-[#8C8C8C]">Keranjang kosong. Pilih layanan atau produk di kiri.</div>}
                        {lines.map((l, i) => {
                            const row = (label: string, el: React.ReactNode) => <div className="mt-2 grid grid-cols-[64px_1fr] items-center gap-2 text-[13px]"><span className="text-[#8C8C8C]">{label}</span>{el}</div>;
                            const hr = hasil?.lines[i];

                            return (
                                <div key={l.key} className="rounded-2xl border border-[#E4E4E4] p-4">
                                    <div className="flex items-start justify-between">
                                        <div><div className="text-[15px] font-semibold"><span className="mr-2 text-[#8C8C8C]">{i + 1}.</span>{l.name}</div>{l.options.length > 0 && <div className="ml-6 text-[12px] text-[#8C8C8C]">{l.options.map((o) => o.label).join(', ')}</div>}{l.paket && <div className="ml-6 mt-1"><Badge tone="blue">Paket: {l.paket.name}</Badge></div>}</div>
                                        <button onClick={() => setLines((ls) => ls.filter((x) => (l.paket ? x.paket?.key !== l.paket.key : x.key !== l.key)))} title={l.paket ? 'Hapus seluruh paket' : 'Hapus'} className="text-[#E5483B]"><Icon name="trash" className="size-5" /></button>
                                    </div>
                                    {l.paket && row('Durasi', <span className="font-semibold">{l.service!.variants.find((v) => v.id === l.variant_id)?.durasi} menit</span>)}
                                    {l.type === 'service' && !l.paket && row('Durasi', <select value={l.variant_id} onChange={(e) => ubah(l.key, { variant_id: Number(e.target.value) })} className={sel}>{l.service!.variants.map((v) => <option key={v.id} value={v.id}>{v.durasi} menit - {rp(v.price)}</option>)}</select>)}
                                    {l.type === 'service' && row('Terapis', <select value={l.therapist_id ?? ''} onChange={(e) => { const id = e.target.value ? Number(e.target.value) : null; ubah(l.key, { therapist_id: id, tambahan: l.tambahan?.filter((x) => x !== id) }); }} className={sel}><option value="">Pilih terapis</option>{terapis.map((t) => <option key={t.id} value={t.id}>{t.name}</option>)}</select>)}
                                    {/* terapis tambahan: treatment yang dikerjakan 2+ terapis, komisinya dibagi rata */}
                                    {l.type === 'service' && (l.tambahan ?? []).map((t, k) => row('', (
                                        <div className="flex items-center gap-2">
                                            <select value={t || ''} aria-label={`Terapis tambahan ${k + 1}`} onChange={(e) => ubah(l.key, { tambahan: l.tambahan!.map((x, n) => (n === k ? Number(e.target.value) : x)) })} className={`${sel} min-w-0 flex-1`}>
                                                <option value="">Pilih terapis</option>
                                                {terapis.filter((x) => x.id !== l.therapist_id).map((x) => <option key={x.id} value={x.id} disabled={l.tambahan!.includes(x.id) && x.id !== t}>{x.name}</option>)}
                                            </select>
                                            <button type="button" aria-label="Hapus terapis tambahan" onClick={() => ubah(l.key, { tambahan: l.tambahan!.filter((_, n) => n !== k) })} className="text-[#8C8C8C]"><Icon name="close" className="size-4" /></button>
                                        </div>
                                    )))}
                                    {l.type === 'service' && !!l.therapist_id && (l.tambahan?.length ?? 0) < Math.min(5, terapis.length - 1) && row('', <button type="button" onClick={() => ubah(l.key, { tambahan: [...(l.tambahan ?? []), 0] })} className="justify-self-start text-[12px] font-semibold text-pri">+ Terapis</button>)}
                                    {l.paket && row('Harga', <b className="text-right text-[15px]">{hr ? rp(hr.gross) : ''}</b>)}
                                    {l.type !== 'membership' && !l.paket && row('Jumlah', (
                                        <div className="flex items-center justify-between">
                                            <div className="flex h-10 items-center gap-4 rounded-xl border border-[#E4E4E4] px-3 text-[15px]">
                                                <button onClick={() => ubah(l.key, { qty: Math.max(1, l.qty - 1) })} className="text-[18px]">&minus;</button><b>{l.qty}</b><button onClick={() => ubah(l.key, { qty: Math.min(99, l.qty + 1) })} className="text-[18px] text-pri">+</button>
                                            </div>
                                            <b className="text-[15px]">{hr ? rp(hr.gross) : ''}</b>
                                        </div>
                                    ))}
                                    {l.amount !== undefined && row('Nominal', <InputRp className={sel} value={l.amount} onChange={(v) => ubah(l.key, { amount: v })} placeholder={(() => { const g = voucher.find((x) => x.id === l.voucher_id); return g ? `${num(g.min ?? 0)} - ${num(g.max ?? 0)}` : ''; })()} />)}
                                    {l.reason !== undefined && row('Alasan', <input value={l.reason} onChange={(e) => ubah(l.key, { reason: e.target.value })} placeholder="Alasan compliment (wajib)" className={sel} />)}
                                    {l.type === 'membership' && row('Harga', <b className="text-right text-[15px]">{rp(member.price)}</b>)}
                                    {(l.type === 'service' || l.type === 'product' || l.type === 'membership') && !l.paket && row('Diskon', (
                                        <div>
                                            <select value={nilaiDiskon(l.discount)} onChange={(e) => ubah(l.key, { discount: pilihDiskon(e.target.value) })} className={`${sel} ${l.discount.kind === 'member' || l.discount.kind === 'birthday' ? 'text-[#2EAE74]' : ''}`}>
                                                {opsiDiskon(l).map((o) => <option key={o.v} value={o.v} disabled={o.off}>{o.t}</option>)}
                                            </select>
                                            {l.discount.kind === 'manual' && diskonManual(l.discount, (d) => ubah(l.key, { discount: d }))}
                                        </div>
                                    ))}
                                </div>
                            );
                        })}
                    </div>

                    {/* ---------- total dan pembayaran */}
                    <div className="mt-3 space-y-1 border-t border-[#EEE] pt-3 text-[13px]">
                        {hasil && (
                            <>
                                <div className="flex justify-between"><span>Subtotal</span><span>{rp(hasil.subtotal)}</span></div>
                                {hasil.discount_total > 0 && <div className="flex justify-between text-[#2EAE74]"><span>{adaMember ? 'Diskon member' : 'Diskon'}</span><span>-{rp(hasil.discount_total)}</span></div>}
                                {hasil.service_percent > 0 && <div className="flex justify-between"><span>Service charge {Number(hasil.service_percent)}%{hasil.price_mode === 'inclusive' && ' (termasuk)'}</span><span>{rp(hasil.service_total)}</span></div>}
                                {hasil.tax_percent > 0 && <div className="flex justify-between"><span>Pajak {Number(hasil.tax_percent)}%{hasil.price_mode === 'inclusive' && ' (termasuk)'}</span><span>{rp(hasil.tax_total)}</span></div>}
                            </>
                        )}
                        <div className="flex items-center justify-between pt-1"><b className="text-[16px]">Total</b><b className="text-[24px]">{rp(hasil?.grand_total ?? 0)}</b></div>
                        {!!hasil?.points_earned && <div className="text-right text-[12px] text-[#2EAE74]">Poin didapat +{num(hasil.points_earned)}</div>}

                        {/* tip terapis: opsional, di luar tagihan (tanpa pajak, poin, komisi), ikut dibayar */}
                        {lines.length > 0 && (
                            <div className="mt-2 rounded-xl bg-[#F8F8F8] p-3">
                                <div className="flex items-center justify-between">
                                    <span className="text-[12px] font-semibold">Tip terapis <span className="font-normal text-[#8C8C8C]">(opsional)</span></span>
                                    <button type="button" disabled={tips.length >= terapis.length} onClick={() => {
                                        const dipakai = tips.map((t) => t.therapist_id);
                                        const usul = lines.find((l) => l.therapist_id && !dipakai.includes(String(l.therapist_id)))?.therapist_id;
                                        setTips((x) => [...x, { key: key(), therapist_id: usul ? String(usul) : '', amount: '' }]);
                                    }} className="text-[12px] font-semibold text-pri disabled:text-[#B5B5B5]">+ Tambah tip</button>
                                </div>
                                {tips.map((t) => (
                                    <div key={t.key} className="mt-2 flex items-center gap-2">
                                        <select value={t.therapist_id} onChange={(e) => setTips((x) => x.map((y) => (y.key === t.key ? { ...y, therapist_id: e.target.value } : y)))} className={`${sel} min-w-0 flex-1`}>
                                            <option value="">Pilih terapis</option>
                                            {terapis.map((tr) => <option key={tr.id} value={tr.id} disabled={tips.some((y) => y.key !== t.key && y.therapist_id === String(tr.id))}>{tr.name}</option>)}
                                        </select>
                                        <div className="w-32 shrink-0"><InputRp className={sel} value={t.amount} onChange={(v) => setTips((x) => x.map((y) => (y.key === t.key ? { ...y, amount: v } : y)))} placeholder="Nominal" /></div>
                                        <button type="button" aria-label="Hapus tip" onClick={() => setTips((x) => x.filter((y) => y.key !== t.key))} className="text-[#8C8C8C]"><Icon name="close" className="size-4" /></button>
                                    </div>
                                ))}
                                {!!hasil?.tip_total && <div className="mt-2 flex justify-between border-t border-[#E4E4E4] pt-2 text-[13px]"><span>Tagihan + tip</span><b>{rp(hasil.grand_total + hasil.tip_total)}</b></div>}
                            </div>
                        )}

                        {lines.length > 0 && (
                            <div className="flex items-center gap-2 pt-2">
                                <span className="w-24 shrink-0 text-[#8C8C8C]">Diskon transaksi</span>
                                {adaMember
                                    ? <div className="h-10 flex-1 rounded-xl bg-[#F1F1F1] px-3 py-2.5 text-[12px] text-[#8C8C8C]">Tidak bisa digabung diskon member</div>
                                    : <select value={nilaiDiskon(trx)} onChange={(e) => setTrx(pilihDiskon(e.target.value))} className={sel}><option value="none">Tanpa diskon</option>{diskon.map((d) => <option key={d.id} value={`preset:${d.id}`}>{d.name} ({d.type === 'percent' ? `${d.value}%` : rp(d.value)})</option>)}<option value="manual">Manual...</option></select>}
                            </div>
                        )}
                        {trx.kind === 'manual' && !adaMember && diskonManual(trx, setTrx)}

                        <div className="flex flex-wrap gap-2 pt-2">
                            {metode.map((m) => (
                                <button key={m.id} disabled={bayar.some((b) => b.method_id === m.id) || (m.type === 'point' && !cust?.memberId) || !lines.length} onClick={() => tambahBayar(m)} className="h-9 rounded-full border border-[#DADADA] px-4 text-[13px] disabled:text-[#B5B5B5]">+ {m.name}</button>
                            ))}
                            {metodeVoucher && <button disabled={!lines.length} onClick={() => tambahVch()} className="h-9 rounded-full border border-[#DADADA] px-4 text-[13px] disabled:text-[#B5B5B5]">+ Voucher</button>}
                        </div>

                        {vchs.length > 0 && (
                            <div ref={kotakVoucher} className="space-y-3 pt-1">
                                {vchs.map((vch) => {
                                    // hasil server urut sesuai baris yang kodenya terisi
                                    const info = isiKode(vch.code) ? hasil?.vouchers[vchs.filter((v) => isiKode(v.code)).indexOf(vch)] : undefined;
                                    return (
                                        <div key={vch.key}>
                                            <div className="flex items-center gap-2">
                                                <span className="w-14 shrink-0">Voucher</span>
                                                <input autoFocus={!vch.code} value={vch.code} onChange={(e) => ubahVch(vch.key, { code: e.target.value.toUpperCase(), jumlah: undefined })} placeholder="Kode voucher" className={`${sel} flex-1 font-mono font-semibold ${info?.error ? '!border-[#E5483B]' : ''}`} />
                                                <button onClick={() => setScan(true)} className="flex h-10 items-center gap-1.5 rounded-xl bg-pri-tint px-3 text-[13px] font-semibold text-pri"><Icon name="scan" className="size-4" />Scan</button>
                                                <button onClick={() => setVchs((vs) => vs.filter((v) => v.key !== vch.key))} className="text-[#8C8C8C]"><Icon name="close" className="size-4" /></button>
                                            </div>
                                            {info?.error && <div className="mt-2 whitespace-pre-line rounded-xl bg-[#FDE8E6] px-3 py-2 text-[12px] text-[#E5483B]"><b className="block text-[13px]">Voucher tidak bisa dipakai</b>{info.error}</div>}
                                            {info && !info.error && (
                                                <>
                                                    <div className="mt-2 flex items-center justify-between rounded-xl bg-[#E3F6EC] px-3 py-2 text-[#2EAE74]">
                                                        <div><b className="block text-[13px]">{info.name} &middot; {info.type && TIPE[info.type][0]}</b><span className="text-[11px]">Berlaku s/d {info.expires_on && tglLokal(info.expires_on, true)}</span></div>
                                                        <b className="text-[15px]">-{rp(info.amount)}</b>
                                                    </div>
                                                    {info.paket && <div className="mt-2 rounded-xl bg-[#EFEAFB] px-3 py-2 text-[12px] text-[#7C5CDB]">{info.paket}</div>}
                                                    {!info.paket && info.uses_left !== null && <div className="mt-2 rounded-xl bg-[#EFEAFB] px-3 py-2 text-[12px] text-[#7C5CDB]">Sisa <b>{info.uses_left}{info.max_uses ? ` dari ${info.max_uses}` : ''}x</b> pakai, sesudah transaksi ini sisa <b>{Math.max(0, info.uses_left - 1)}x</b>.</div>}
                                                    {info.balance !== null && (
                                                        <div className="mt-2 rounded-xl bg-[#EFEAFB] px-3 py-2 text-[12px] text-[#7C5CDB]">
                                                            <div className="flex items-center gap-2"><span className="shrink-0">Pakai</span><div className="flex-1"><InputRp className={sel} value={vch.jumlah ?? ''} onChange={(v) => ubahVch(vch.key, { jumlah: v })} placeholder={num(info.amount)} /></div></div>
                                                            <div className="mt-1">Saldo {rp(info.balance)}, sisa sesudah transaksi {rp(info.balance - info.amount)}. Kosongkan untuk memakai sebanyak mungkin. Transaksi ini tidak mendapat poin.</div>
                                                        </div>
                                                    )}
                                                    {info.hangus > 0 && <div className="mt-2 rounded-xl bg-[#FFF4D6] px-3 py-2 text-[12px] text-[#B7791F]">Nilai voucher {rp(info.value ?? 0)}, terpakai {rp(info.amount)}. Sisa {rp(info.hangus)} hangus karena voucher sekali pakai. Informasikan ke customer sebelum simpan.</div>}
                                                </>
                                            )}
                                        </div>
                                    );
                                })}
                            </div>
                        )}

                        {bayar.map((b) => (
                            <div key={b.key} className="pt-1">
                                <div className="flex items-center gap-2">
                                    <span className="w-14 shrink-0">{b.name}</span>
                                    <input inputMode="numeric" value={uang(b.amount) && `Rp ${uang(b.amount)}`} onChange={(e) => ubahBayar(b.key, { amount: digit(e.target.value) })} className={`${sel} flex-1`} />
                                    {b.type === 'cash' && <input inputMode="numeric" placeholder="Uang diterima" value={b.tendered && `Rp ${uang(b.tendered)}`} onChange={(e) => ubahBayar(b.key, { tendered: digit(e.target.value) })} className={`${sel} flex-1`} />}
                                    {b.type === 'point' && <span className="w-20 text-[12px] text-[#8C8C8C]">{num(Math.round((Number(b.amount) / poin.redeem_value) * poin.redeem_step))} poin</span>}
                                    <button onClick={() => setBayar((x) => x.filter((y) => y.key !== b.key))} className="text-[#8C8C8C]"><Icon name="close" className="size-4" /></button>
                                </div>
                                {b.type === 'cash' && Number(b.tendered) > Number(b.amount) && <div className="text-right text-[12px] text-[#2EAE74]">kembali {rp(Number(b.tendered) - Number(b.amount))}</div>}
                            </div>
                        ))}

                        <div className="flex items-center gap-2 pt-2">
                            <span className="w-24 shrink-0 text-[#8C8C8C]">CS bertugas</span>
                            <select value={csId} onChange={(e) => setCsId(e.target.value)} className={sel}><option value="">{cs.length ? 'Pilih CS' : 'Belum ada staf CS'}</option>{cs.map((c) => <option key={c.id} value={c.id}>{c.name}{c.bertugas ? '' : ' (di luar jam kerja)'}</option>)}</select>
                        </div>
                        {lines.length > 0 && (galat || hasil?.problems[0] || kurangCs
                            ? <div className="pt-1 text-[12px] text-[#B7791F]">&bull; {galat || hasil?.problems[0] || (cs.length ? 'Pilih CS yang bertugas.' : 'Belum ada staf CS aktif di cabang ini. Tambahkan di menu Terapis & CS, tab CS.')}</div>
                            : <div className="pt-1 text-[13px] font-semibold text-[#2EAE74]">Pembayaran pas.</div>)}
                        {adaLayanan && !prefill?.appointment_id && (
                            <div className="mt-2 rounded-xl bg-[#F8F8F8] p-3">
                                <div className="flex items-center justify-between"><span className="text-[12px] font-semibold">Jadwal layanan (masuk Agenda)</span>{(jadwal || selesai) && <button type="button" onClick={() => { setJadwal(''); setSelesai(''); }} className="text-[12px] font-semibold text-pri">Sekarang</button>}</div>
                                {/* bertumpuk berlabel: Tanggal, Mulai, Selesai */}
                                {([
                                    ['Tanggal', <input type="date" min={wib().tgl} value={jadwal.slice(0, 10)} onChange={(e) => setJadwal(e.target.value ? `${e.target.value}T${jadwal.slice(11) || wib().jam}` : '')} className={`${inputCls} !h-10 text-[13px]`} />],
                                    ['Mulai', <JamInput kosong="Sekarang" value={jadwal.slice(11)} onChange={(v) => setJadwal(v ? `${jadwal.slice(0, 10) || wib().tgl}T${v}` : '')} className={`${inputCls} !h-10 min-w-0 flex-1 px-2 text-[13px]`} />],
                                    ['Selesai', <JamInput kosong="Otomatis" value={selesai} onChange={setSelesai} className={`${inputCls} !h-10 min-w-0 flex-1 px-2 text-[13px]`} />],
                                ] as const).map(([label, isi]) => (
                                    <div key={label} className="mt-2 flex items-center gap-2">
                                        <span className="w-[56px] shrink-0 text-[12px] text-[#5C5C5C]">{label}</span>
                                        <div className="min-w-0 flex-1">{isi}</div>
                                    </div>
                                ))}
                                {otomatis && <div className="mt-1.5 text-[11px] text-[#8C8C8C]">Otomatis selesai {otomatis} dari durasi.</div>}
                            </div>
                        )}
                        <input value={note} onChange={(e) => setNote(e.target.value)} placeholder="Catatan (opsional)" className={`${inputCls} mt-2 !h-10 text-[13px]`} />
                    </div>
                    </div>
                    {/* tombol aksi di luar area gulir supaya selalu terlihat */}
                    <div className="mt-3 grid shrink-0 grid-cols-2 gap-3">
                        <button disabled={!bolehNanti} onClick={bayarNanti} className="h-12 rounded-full border border-pri text-[14px] font-semibold leading-tight text-pri disabled:border-[#DADADA] disabled:text-[#B5B5B5]">Bayar nanti<div className="text-[10px] font-normal">(masuk Agenda)</div></button>
                        <Btn disabled={!bolehBayar} onClick={kirim} className="!h-12">Bayar &amp; Simpan</Btn>
                    </div>
                </aside>
            </div>

            {pilih && <PilihLayanan layanan={pilih} onClose={() => setPilih(null)} onTambah={(v, o) => { tambahLayanan(pilih, v, o); setPilih(null); }} />}
            {!cabang && <PilihCabang branches={branches} />}
            {custBaru && <CustomerForm cust={null} onClose={() => setCustBaru(false)} onSaved={(c) => { setCustBaru(false); ambilCust(c.id).then(pasangCust); }} />}
            {scan && <ScanKode onClose={() => setScan(false)} onKode={(k) => { setScan(false); const kosong = vchs.find((v) => !isiKode(v.code)); if (kosong) ubahVch(kosong.key, { code: k.toUpperCase() }); else tambahVch(k.toUpperCase()); }} />}
        </AppLayout>
    );
}
