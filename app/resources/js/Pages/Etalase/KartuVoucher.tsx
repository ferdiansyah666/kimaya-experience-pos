// Gambar voucher: foto bila Admin mengunggahnya, selain itu kartu yang digambar dari data voucher (isi, nama, masa berlaku).
export default function KartuVoucher({ name, isi, masa, image }: { name: string; isi: string; masa: string; image?: string | null }) {
    if (image) return <img src={image} alt={name} loading="lazy" className="size-full object-cover" />;

    return (
        <div className="@container flex size-full flex-col justify-between bg-pri p-[8%] text-white">
            <span className="font-display text-[clamp(14px,7cqw,22px)]">Kimaya Experience</span>
            <div>
                <div className="font-display text-[clamp(22px,14cqw,52px)] font-medium leading-[1.05] text-balance">{isi}</div>
                <div className="mt-2 line-clamp-3 text-[clamp(12px,5cqw,17px)] leading-snug">{name}</div>
            </div>
            <span className="border-t border-white/30 pt-3 text-[clamp(11px,4cqw,14px)] leading-snug text-white/85">{masa}</span>
        </div>
    );
}
