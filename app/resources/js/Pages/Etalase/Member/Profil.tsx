import { GoogleG } from '@/Components/Brand';
import HubungiCs, { HubungiAdmin } from '../HubungiCs';
import { Head, Link, router, usePage } from '@inertiajs/react';
import { CaretRight, Headset, Receipt, SignOut, Users } from '@phosphor-icons/react';
import { hpTampil, tglLokal, tglSaja } from '@/lib/format';
import { useBase } from '../Layout';
import Rangka, { type Dasar } from './Rangka';
import { Avatar, Chip, IkonTile, JudulHalaman, Kartu } from './ui';

type Props = Dasar & { profil: { email: string | null; phone: string | null; birthDate: string | null; sandi: boolean; google: boolean } };

// Profil: data diri hanya ditampilkan. Perubahan lewat admin karena nomor HP + tanggal lahir menghubungkan akun ke data kasir.
export default function Profil(props: Props) {
    const { c, profil } = props;
    const base = useBase();
    const baris: [string, string][] = [
        ['Nama', c.name], ['Email', profil.email ?? '-'], ['Nomor HP', hpTampil(profil.phone)],
        ['Tanggal lahir', profil.birthDate ? tglLokal(profil.birthDate, true) : '-'], ['Member sejak', c.since ? tglSaja(c.since) : '-'],
    ];
    const menu = 'flex items-center gap-3.5 px-5 py-4 text-[15px] font-medium';

    return (
        <Rangka aktif="profil" dasar={props}>
            <Head title="Profil" />
            <JudulHalaman judul="Profil" />
            <div className="grid gap-4 lg:grid-cols-[minmax(0,1.4fr)_minmax(0,1fr)] lg:gap-5">
                <div className="space-y-4">
                    <Kartu className="flex items-center gap-4 p-5">
                        <Avatar nama={c.name} ukuran={64} />
                        <div className="min-w-0"><div className="truncate text-[18px] font-semibold">{c.name}</div><Chip nada="pri" className="mt-1">{c.memberId ?? 'BELUM MEMBER'}</Chip></div>
                    </Kartu>

                    <Kartu className="px-5 py-2">
                        <h2 className="pb-1 pt-3 text-[16px] font-semibold">Data diri</h2>
                        <dl className="divide-y divide-garis">
                            {baris.map(([k, v]) => <div key={k} className="flex items-center justify-between gap-4 py-3.5 text-[14px]"><dt className="text-mute">{k}</dt><dd className="min-w-0 truncate text-right font-medium">{v}</dd></div>)}
                        </dl>
                        <p className="pb-3 pt-2 text-[12px] leading-relaxed text-mute">Ingin mengubah data? <HubungiAdmin teks={`Halo Kimaya, saya ${c.name}, mau mengubah data akun member saya.`} className="font-semibold text-pri underline underline-offset-2">Hubungi admin</HubungiAdmin>, supaya poin dan vouchermu tetap terhubung.</p>
                    </Kartu>
                </div>

                <div className="space-y-4">
                    <Kartu className="p-5">
                        <h2 className="text-[16px] font-semibold">Cara masuk</h2>
                        <div className="mt-3 flex flex-wrap gap-2">
                            <Chip nada={profil.sandi ? 'ok' : 'abu'}>Email / HP + sandi</Chip>
                            {profil.google && <Chip nada="ok"><GoogleG className="mr-1 inline size-3.5 align-[-2px]" />Google</Chip>}
                        </div>
                    </Kartu>

                    <Kartu className="divide-y divide-garis overflow-hidden">
                        <Link href={`${base}/member/pesanan`} className={menu}><IkonTile ukuran={40}><Receipt size={20} /></IkonTile>Pesanan<CaretRight size={18} className="ml-auto text-mute" /></Link>
                        <Link href={`${base}/member/circle`} className={menu}><IkonTile ukuran={40}><Users size={20} /></IkonTile>Kimaya KOL<CaretRight size={18} className="ml-auto text-mute" /></Link>
                        <HubungiCs teks={`Halo Kimaya, saya ${c.name}.`} className={menu}><IkonTile ukuran={40}><Headset size={20} /></IkonTile>Bantuan CS<CaretRight size={18} className="ml-auto text-mute" /></HubungiCs>
                        <button onClick={() => router.post(`${base}/member/keluar`)} className={`${menu} w-full text-bad`}><IkonTile ukuran={40} className="bg-bad-tint text-bad"><SignOut size={20} /></IkonTile>Keluar</button>
                    </Kartu>
                </div>
            </div>
        </Rangka>
    );
}
