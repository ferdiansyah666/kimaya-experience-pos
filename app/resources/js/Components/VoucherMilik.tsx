import { Badge } from '@/Components/ui';
import { rp } from '@/lib/format';

// Voucher milik customer (Support\Voucher::milik): dipakai di profil Customer (semua status, + tombol Perpanjang untuk Admin) dan Kasir (aktif saja + tombol Pakai)
export type VoucherMilik = { id: number; code: string; name: string; status: 'active' | 'used' | 'expired'; source: 'sold' | 'free'; expires: string; expires_on: string; value: number | null; type: string | null; balance: number | null; uses_left: number | null; compliment?: boolean };

const STATUS = { active: ['Aktif', 'green'], used: ['Terpakai', 'grey'], expired: ['Kedaluwarsa', 'grey'] } as const;

export default function DaftarVoucher({ items, onPakai, pakaiOff, onPerpanjang }: { items: VoucherMilik[]; onPakai?: (code: string) => void; pakaiOff?: boolean; onPerpanjang?: (v: VoucherMilik) => void }) {
    return (
        <div className="space-y-2">
            {items.map((v) => (
                <div key={v.code} className="flex items-center gap-3 rounded-2xl bg-[#F8F8F8] px-4 py-2.5">
                    <div className={`min-w-0 flex-1 ${v.status === 'active' ? '' : 'opacity-60'}`}>
                        <div className="flex items-center gap-2"><span className="truncate text-[13px] font-semibold">{v.name}</span>{v.compliment && <Badge tone="gold">E-Gift Compliment</Badge>}{!onPakai && <Badge tone={STATUS[v.status][1]}>{STATUS[v.status][0]}</Badge>}</div>
                        <div className="text-[12px] text-[#8C8C8C]">
                            <span className="font-mono font-semibold text-[#5F5F5F]">{v.code}</span> · s/d {v.expires}
                            {v.balance !== null && ` · Saldo ${rp(v.balance)}${v.value ? ` dari ${rp(v.value)}` : ''}`}
                            {v.uses_left !== null && ` · Sisa ${v.uses_left}x`}
                        </div>
                    </div>
                    {onPerpanjang && v.status !== 'used' && <button type="button" onClick={() => onPerpanjang(v)} className="shrink-0 rounded-full border border-pri px-3 py-1 text-[12px] font-semibold text-pri">Perpanjang</button>}
                    {onPakai && <button type="button" disabled={pakaiOff} onClick={() => onPakai(v.code)} className="shrink-0 rounded-full border border-pri px-3 py-1 text-[12px] font-semibold text-pri disabled:border-[#DADADA] disabled:text-[#B5B5B5]">Pakai</button>}
                </div>
            ))}
        </div>
    );
}
