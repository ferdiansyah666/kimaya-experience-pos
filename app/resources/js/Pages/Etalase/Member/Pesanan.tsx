import { Head, Link } from '@inertiajs/react';
import { DownloadSimple, Receipt } from '@phosphor-icons/react';
import { rp, tglSaja } from '@/lib/format';
import { useBase } from '../Layout';
import { STATUS } from './Beranda';
import Rangka, { type Dasar } from './Rangka';
import { Chip, IkonTile, JudulHalaman, Kartu, Kosong, Paginasi, type Halaman } from './ui';

type Props = Dasar & {
    pesanan: { order_no: string; status: string; payable_total: number; token: string; created_at: string; faktur: boolean; items: { name: string; qty: number }[] }[];
    halaman: Halaman;
};

// Riwayat pesanan online: tiap kartu menampilkan isi pesanan, status, tautan detail, dan faktur bila sudah selesai.
export default function Pesanan(props: Props) {
    const { pesanan, halaman } = props;
    const base = useBase();

    return (
        <Rangka aktif="pesanan" dasar={props}>
            <Head title="Pesanan" />
            <JudulHalaman judul="Pesanan" sub="Pembelian voucher dan produk lewat Member App." />
            {pesanan.length === 0 ? <Kosong>Belum ada pesanan online.</Kosong> : (
                <>
                    <div className="space-y-3">
                        {pesanan.map((p) => {
                            const [label, nada] = STATUS[p.status] ?? [p.status, 'abu' as const];
                            return (
                                <Kartu key={p.order_no} className="p-5">
                                    <div className="flex items-start gap-3.5">
                                        <IkonTile><Receipt size={22} /></IkonTile>
                                        <div className="min-w-0 flex-1">
                                            <div className="flex flex-wrap items-center gap-x-3 gap-y-1"><span className="text-[15px] font-semibold">{p.order_no}</span><Chip nada={nada}>{label}</Chip></div>
                                            <div className="mt-0.5 text-[12px] text-mute">{tglSaja(p.created_at)}</div>
                                        </div>
                                        <b className="whitespace-nowrap text-[15px]">{rp(p.payable_total).replace('Rp ', 'Rp')}</b>
                                    </div>
                                    {p.items.length > 0 && <ul className="mt-3 space-y-0.5 border-t border-garis pt-3 text-[13px] text-ink2">{p.items.map((i, k) => <li key={k}>{i.qty} x {i.name}</li>)}</ul>}
                                    <div className="mt-3 flex gap-5 text-[13px] font-semibold text-pri">
                                        <Link href={`${base}/pesanan/${p.token}`}>{p.status === 'unpaid' ? 'Bayar sekarang' : 'Lihat pesanan'}</Link>
                                        {p.faktur && <a href={`${base}/pesanan/${p.token}/faktur`} className="flex items-center gap-1"><DownloadSimple size={16} />Unduh faktur</a>}
                                    </div>
                                </Kartu>
                            );
                        })}
                    </div>
                    <Kartu className="mt-3"><Paginasi h={halaman} satuan="pesanan" /></Kartu>
                </>
            )}
        </Rangka>
    );
}
