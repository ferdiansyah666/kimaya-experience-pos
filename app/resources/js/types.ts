export type Role = 'cs' | 'admin' | 'owner';
export type MenuItem = { key: string; label: string; path: string };
export type SubMenuItem = MenuItem & { icon: string };
export type SharedProps = {
    auth: { user: { name: string; role: Role; branch: string | null } | null };
    etalaseBase: string;
    menu: MenuItem[];
    pengaturanMenu: SubMenuItem[];
    can: { pengaturanUbah: boolean; layananUbah: boolean; produkUbah: boolean; stafUbah: boolean; restock: boolean; opname: boolean; customerUbah: boolean; customerHapus: boolean; customerEkspor: boolean; agendaUbah: boolean; saleAjukan: boolean; saleUbah: boolean; salePutuskan: boolean; voucherLihat: boolean; voucherKelola: boolean; voucherCompliment: boolean; komisiKelola: boolean; komisiRinci: boolean; settlementSimpan: boolean; tokoAdmin: boolean; komisiKoreksi: boolean };
    errors: Record<string, string>;
};
export type Paged<T> = { rows: T[]; total: number; page: number; per: number };
