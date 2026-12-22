import { Head, Link, useForm } from '@inertiajs/react';
import { CalendarBlank, Check, Envelope, Eye, EyeSlash, Lock, Phone, User } from '@phosphor-icons/react';
import { useState, type ReactNode } from 'react';
import { InputHp } from '@/Components/InputHp';
import EtalaseLayout, { useBase } from '../Layout';

type Props = { mode: 'masuk' | 'daftar' | 'lengkapi'; google: boolean; tamu: { id: string; email: string; name: string } | null; waCs: string | null };

const JUDUL = { masuk: 'Masuk member', daftar: 'Daftar akun member', lengkapi: 'Hubungkan akun Anda' };
const MANFAAT = ['Lihat saldo poin dan riwayatnya', 'Semua kode voucher tersimpan rapi', 'Unduh faktur kapan saja'];

// Kolom isian berbentuk pil dengan ikon di kiri (desain m01/m02): label di atas, pesan galat di bawah
function Kolom({ label, error, hint, ikon, children }: { label: string; error?: string; hint?: string; ikon: ReactNode; children: ReactNode }) {
    return (
        <label className="block">
            <span className="mb-2 block text-[14px] font-medium">{label}</span>
            <span className={`flex h-[52px] items-center gap-3 rounded-full bg-white px-4 ring-1 focus-within:ring-2 ${error ? 'ring-bad' : 'ring-garis focus-within:ring-pri'}`}>
                <span className="text-mute">{ikon}</span>{children}
            </span>
            {error ? <span className="mt-1.5 block px-2 text-[12px] text-bad">{error}</span> : hint && <span className="mt-1.5 block px-2 text-[12px] text-mute">{hint}</span>}
        </label>
    );
}
const input = 'min-w-0 flex-1 bg-transparent text-[15px] outline-none placeholder:text-mute';

const GoogleG = () => (
    <svg viewBox="0 0 24 24" className="size-5" aria-hidden>
        <path fill="#4285F4" d="M22.56 12.25c0-.78-.07-1.53-.2-2.25H12v4.26h5.92a5.06 5.06 0 0 1-2.2 3.32v2.77h3.57c2.08-1.92 3.27-4.74 3.27-8.1Z" />
        <path fill="#34A853" d="M12 23c2.97 0 5.46-.98 7.28-2.66l-3.57-2.77c-.98.66-2.23 1.06-3.71 1.06-2.86 0-5.29-1.93-6.16-4.53H2.18v2.84A11 11 0 0 0 12 23Z" />
        <path fill="#FBBC05" d="M5.84 14.1a6.6 6.6 0 0 1 0-4.2V7.06H2.18a11 11 0 0 0 0 9.88l3.66-2.84Z" />
        <path fill="#EA4335" d="M12 5.38c1.62 0 3.06.56 4.21 1.64l3.15-3.15C17.45 2.09 14.97 1 12 1A11 11 0 0 0 2.18 7.06l3.66 2.84C6.71 7.3 9.14 5.38 12 5.38Z" />
    </svg>
);

// Satu halaman untuk tiga layar: masuk, daftar, dan melengkapi data setelah masuk dengan Google.
// Nomor HP + tanggal lahir dicocokkan dengan data pelanggan di Kimaya supaya poin dan voucher lama langsung terhubung.
export default function Akses({ mode, google, tamu, waCs }: Props) {
    const base = useBase();
    const f = useForm({ login: '', password: '', name: '', email: '', phone: '', birth_date: '' });
    const [lihat, setLihat] = useState(false);
    const err = f.errors as Record<string, string>;
    const set = (k: keyof typeof f.data) => (e: React.ChangeEvent<HTMLInputElement>) => f.setData(k, e.target.value);
    const kirim = (e: React.FormEvent) => {
        e.preventDefault();
        f.transform((d) => (mode === 'masuk' ? { login: d.login, password: d.password } : mode === 'daftar' ? { name: d.name, email: d.email, phone: d.phone, birth_date: d.birth_date, password: d.password } : { phone: d.phone, birth_date: d.birth_date }));
        f.post(`${base}/member/${mode === 'masuk' ? 'masuk' : mode === 'daftar' ? 'daftar' : 'lengkapi'}`);
    };
    const sandi = (
        <Kolom label="Sandi" error={err.password} hint={mode === 'daftar' ? 'Minimal 8 karakter.' : undefined} ikon={<Lock size={22} />}>
            <input type={lihat ? 'text' : 'password'} className={input} value={f.data.password} onChange={set('password')} autoComplete={mode === 'masuk' ? 'current-password' : 'new-password'} />
            <button type="button" onClick={() => setLihat(!lihat)} aria-label={lihat ? 'Sembunyikan sandi' : 'Tampilkan sandi'} className="text-mute">{lihat ? <EyeSlash size={22} /> : <Eye size={22} />}</button>
        </Kolom>
    );

    return (
        <EtalaseLayout penuh tanpaFooter>
            <Head title={JUDUL[mode]} />
            <div className="mx-auto max-w-[1200px] px-5 py-6 lg:py-10">
                <div className="grid overflow-hidden rounded-[32px] lg:min-h-[640px] lg:grid-cols-2 lg:bg-white">
                    {/* Foto + manfaat: banner di mobile, panel kiri di desktop */}
                    <div className="relative h-[200px] overflow-hidden rounded-[28px] lg:h-auto lg:rounded-none">
                        <img src="/images/Hero_Image_Kimaya.webp" alt="" className="absolute inset-0 size-full object-cover object-[50%_60%]" />
                        <div className="absolute inset-0 bg-gradient-to-t from-pri-dk via-pri-dk/55 to-pri-dk/10" />
                        <div className="absolute inset-x-0 bottom-0 p-6 text-white lg:p-10">
                            <div className="text-[12px] font-medium tracking-[0.12em] text-krem">MEMBER AREA</div>
                            <div className="mt-2 text-[20px] font-semibold leading-snug lg:text-[30px]"><span className="lg:hidden">Poin, voucher, dan pesanan</span><span className="hidden lg:inline">Poin, voucher, dan pesanan Anda dalam satu akun.</span></div>
                            <ul className="mt-6 hidden space-y-3.5 lg:block">
                                {MANFAAT.map((m) => <li key={m} className="flex items-center gap-3 text-[15px]"><span className="grid size-6 place-items-center rounded-full bg-krem text-pri-dk"><Check size={14} weight="bold" /></span>{m}</li>)}
                            </ul>
                        </div>
                    </div>

                    <div className="px-1 pb-4 pt-8 lg:flex lg:flex-col lg:justify-center lg:px-16 lg:py-12">
                        <h1 className="text-[28px] font-semibold leading-tight lg:text-[36px]">{JUDUL[mode]}</h1>
                        <p className="mt-1.5 text-[15px] text-mute">
                            {mode === 'lengkapi' ? <>Masuk sebagai <b className="text-ink2">{tamu?.email}</b>. Isi nomor HP dan tanggal lahir agar akun ini terhubung dengan data Anda di Kimaya.</>
                                : mode === 'masuk' ? 'Pakai email atau nomor HP yang terdaftar.' : 'Isi data Anda. Nomor HP yang sudah pernah dipakai di Kimaya akan terhubung ke poin dan voucher lama.'}
                        </p>

                        <form onSubmit={kirim} className="mt-7 space-y-4">
                            {mode === 'masuk' && <Kolom label="Email atau nomor HP" error={err.login} ikon={<User size={22} />}><input className={input} value={f.data.login} onChange={set('login')} autoComplete="username" /></Kolom>}
                            {mode === 'daftar' && (
                                <>
                                    <Kolom label="Nama" error={err.name} ikon={<User size={22} />}><input className={input} value={f.data.name} onChange={set('name')} autoComplete="name" /></Kolom>
                                    <Kolom label="Email" error={err.email} ikon={<Envelope size={22} />}><input type="email" className={input} value={f.data.email} onChange={set('email')} autoComplete="email" /></Kolom>
                                </>
                            )}
                            {mode !== 'masuk' && (
                                <>
                                    <Kolom label="Nomor HP (WhatsApp)" error={err.phone} ikon={<Phone size={22} />}><InputHp polos inputClass={input} value={f.data.phone} onChange={(v) => f.setData('phone', v)} /></Kolom>
                                    <Kolom label="Tanggal lahir" error={err.birth_date} hint="Bila nomor ini sudah pernah dipakai di Kimaya, tanggal lahir harus sama dengan data kami." ikon={<CalendarBlank size={22} />}><input type="date" className={input} value={f.data.birth_date} onChange={set('birth_date')} /></Kolom>
                                </>
                            )}
                            {mode !== 'lengkapi' && sandi}
                            {mode === 'masuk' && waCs && <div className="-mt-1 text-right"><a href={`https://wa.me/${waCs}?text=${encodeURIComponent('Halo Kimaya, saya lupa sandi akun member saya.')}`} target="_blank" rel="noreferrer" className="text-[14px] font-semibold text-pri">Lupa sandi? Hubungi CS</a></div>}

                            <button disabled={f.processing} className="h-[56px] w-full rounded-full bg-pri text-[16px] font-semibold text-white disabled:opacity-60">{mode === 'masuk' ? 'Masuk' : mode === 'daftar' ? 'Daftar' : 'Hubungkan'}</button>

                            {mode !== 'lengkapi' && google && (
                                <>
                                    <div className="flex items-center gap-4 text-[14px] text-mute"><span className="h-px flex-1 bg-garis" />atau<span className="h-px flex-1 bg-garis" /></div>
                                    <a href={`${base}/member/google`} className="flex h-[56px] items-center justify-center gap-3 rounded-full bg-white text-[16px] font-semibold ring-1 ring-garis"><GoogleG />Lanjutkan dengan Google</a>
                                </>
                            )}
                        </form>

                        {mode !== 'lengkapi' && (
                            <p className="mt-6 text-center text-[15px] text-ink2">
                                {mode === 'masuk' ? <>Belum punya akun? <Link href={`${base}/member/daftar`} className="font-semibold text-pri">Daftar</Link></> : <>Sudah punya akun? <Link href={`${base}/member/masuk`} className="font-semibold text-pri">Masuk</Link></>}
                            </p>
                        )}
                        {waCs && (err.phone || err.birth_date) && (
                            <a href={`https://wa.me/${waCs}?text=${encodeURIComponent('Halo Kimaya, saya butuh bantuan untuk menghubungkan akun member saya.')}`} target="_blank" rel="noreferrer" className="mt-3 block text-center text-[13px] text-ink2 underline">Butuh bantuan? Hubungi CS lewat WhatsApp</a>
                        )}
                    </div>
                </div>
            </div>
        </EtalaseLayout>
    );
}
