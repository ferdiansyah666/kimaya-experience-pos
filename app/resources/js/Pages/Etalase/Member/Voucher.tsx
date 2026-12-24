import { Head } from '@inertiajs/react';
import { useState } from 'react';
import { GRID_VOUCHER } from '../KartuVoucher';
import Rangka, { type Dasar } from './Rangka';
import { BukaVoucher, Chip, JudulHalaman, Kosong, TiketSaya, type Voucher as V } from './ui';

type Props = Dasar & { voucher: V[]; jumlah: { aktif: number; dipakai: number; kedaluwarsa: number } };

const TAB = [['aktif', 'Aktif'], ['dipakai', 'Terpakai'], ['kedaluwarsa', 'Kedaluwarsa']] as const;

// Voucher saya: seluruh voucher sudah dikirim server, jadi tab cukup menyaring di browser.
export default function Voucher(props: Props) {
    const { voucher, jumlah } = props;
    const [tab, setTab] = useState<(typeof TAB)[number][0]>('aktif');
    const [buka, setBuka] = useState<V | null>(() => voucher.find((v) => v.code === location.hash.slice(1)) ?? null);   // dari Beranda: /member/voucher#KODE
    const daftar = voucher.filter((v) => v.state === tab);

    return (
        <Rangka aktif="voucher" dasar={props}>
            <Head title="Voucher saya" />
            {buka && <BukaVoucher v={buka} tutup={() => setBuka(null)} />}
            <JudulHalaman judul="Voucher saya" sub="Klik voucher untuk membuka QR-nya, lalu tunjukkan ke CS untuk discan. Satu kode untuk satu kali pakai, kecuali Gift Voucher dan voucher paket." />
            <div className="flex gap-6 overflow-x-auto border-b border-garis [scrollbar-width:none] [&::-webkit-scrollbar]:hidden">
                {TAB.map(([k, label]) => <button key={k} aria-pressed={tab === k} onClick={() => setTab(k)} className={`-mb-px inline-flex h-12 items-center gap-2 whitespace-nowrap border-b-[3px] px-1 font-semibold ${tab === k ? 'border-pri text-pri' : 'border-transparent text-mute'}`}>{label}<Chip nada={tab === k ? 'pri' : 'abu'}>{jumlah[k]}</Chip></button>)}
            </div>
            <div className="mt-5">
                {daftar.length === 0 ? <Kosong>Belum ada voucher di tab ini.</Kosong> : <div className={GRID_VOUCHER}>{daftar.map((v) => <TiketSaya key={v.code} v={v} onClick={() => setBuka(v)} />)}</div>}
            </div>
        </Rangka>
    );
}
