import { Head, Link } from '@inertiajs/react';
import { Cari } from '@/Components/Filter';
import { Badge, Pager, Th, zebra } from '@/Components/ui';
import { num, rp } from '@/lib/format';
import type { Paged } from '@/types';
import { CabangFilter, TokoLayout } from './shared';

type Produk = { id: number; branch: string; name: string; category: string | null; is_active: number; variants: number; dari: number | null };

export default function ProdukToko({ products, q, cabang, branches }: { products: Paged<Produk>; q: string; cabang: number | null; branches: { id: number; name: string }[] }) {
    return (
        <TokoLayout tools={<>
            <Cari initial={q} placeholder="Cari produk" className="min-w-0 flex-1 [&>span]:top-3 [&_input]:h-11 [&_input]:border [&_input]:border-[#E4E4E4] [&_input]:bg-white" />
            <CabangFilter branches={branches} value={cabang} />
            <Link href="/toko/produk/baru" className="grid h-11 shrink-0 place-items-center rounded-full bg-pri px-6 text-[14px] font-semibold text-white">Tambah produk</Link>
        </>}>
            <Head title="Produk Member App" />
            <section className="rounded-3xl bg-white p-6">
                <div className="overflow-x-auto"><table className="w-full border-separate border-spacing-0 text-[13px]">
                    <thead><tr><Th className="w-12">No</Th><Th>Produk</Th>{branches.length > 0 && <Th>Cabang</Th>}<Th>Kategori</Th><Th>Varian</Th><Th>Harga mulai</Th><Th>Status</Th><Th>Aksi</Th></tr></thead>
                    <tbody>
                        {products.rows.length === 0 && <tr><td colSpan={8} className="px-4 py-10 text-center text-[#8C8C8C]">Belum ada produk. Tambahkan produk pertama.</td></tr>}
                        {products.rows.map((p, i) => (
                            <tr key={p.id} className={zebra(i)}>
                                <td className="px-4 py-3 text-[#8C8C8C]">{(products.page - 1) * products.per + i + 1}</td>
                                <td className="px-4 py-3 font-semibold">{p.name}</td>
                                {branches.length > 0 && <td className="px-4 py-3">{p.branch}</td>}
                                <td className="px-4 py-3">{p.category ?? '-'}</td>
                                <td className="px-4 py-3">{num(p.variants)}</td>
                                <td className="whitespace-nowrap px-4 py-3">{p.dari === null ? '-' : rp(p.dari)}</td>
                                <td className="px-4 py-3"><Badge tone={p.is_active ? 'green' : 'grey'}>{p.is_active ? 'Aktif' : 'Nonaktif'}</Badge></td>
                                <td className="px-4 py-3"><Link href={`/toko/produk/${p.id}`} className="rounded-full border border-[#DADADA] px-3 py-1 text-[12px] font-semibold">Edit</Link></td>
                            </tr>
                        ))}
                    </tbody>
                </table></div>
                <Pager total={products.total} page={products.page} per={products.per} noun="produk" />
            </section>
        </TokoLayout>
    );
}
