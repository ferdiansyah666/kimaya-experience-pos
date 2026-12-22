import { parsePhoneNumberFromString } from 'libphonenumber-js/min';
// Waktu di DB disimpan UTC ("2026-11-25 02:01:00"); UI menampilkan WIB. ponytail: semua cabang pakai WIB, belum per zona (WITA/WIT).
export const tgl = (utc: string | null) =>
    utc
        ? new Date(utc.replace(' ', 'T') + 'Z').toLocaleString('id-ID', { timeZone: 'Asia/Jakarta', day: '2-digit', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' }).replace(', ', ' ')
        : 'Belum pernah';

// Sandi awal mudah diketik ulang: tanpa 0/O/1/I/L.
export const sandiAcak = () => {
    const abc = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';
    const r = crypto.getRandomValues(new Uint8Array(6));
    return 'Kimaya-' + [...r].map((b) => abc[b % abc.length]).join('');
};

// "20 Nov 2026" (WIB) dari waktu UTC DB
export const tglSaja = (utc: string) => new Date(utc.replace(' ', 'T') + 'Z').toLocaleDateString('id-ID', { timeZone: 'Asia/Jakarta', day: 'numeric', month: 'short', year: 'numeric' });
export const num = (n: number) => n.toLocaleString('id-ID');
export const rp = (n: number) => (n < 0 ? '-Rp ' : 'Rp ') + num(Math.abs(n));
// ringkas: Rp 23,4 jt
export const rpRingkas = (n: number) => (n >= 1_000_000 ? `Rp ${(n / 1_000_000).toLocaleString('id-ID', { maximumFractionDigits: 1 })} jt` : rp(n));
// tanggal tanpa jam (kolom DATE 'Y-m-d', tanpa konversi zona): "2 Des" atau "2 Des 1990"
export const tglLokal = (ymd: string, tahun = false) => {
    const [y, m, d] = ymd.split('-').map(Number);
    return new Date(y, m - 1, d).toLocaleDateString('id-ID', { day: 'numeric', month: 'short', ...(tahun ? { year: 'numeric' } : {}) });
};
// 6281234567890 -> 0812 3456 7890; nomor luar negeri -> format internasional negaranya (+65 9123 4567), atau +digit bila tak dikenali
export const hpTampil = (hp: string | null) => (!hp ? '-' : hp.startsWith('62') ? ('0' + hp.slice(2)).replace(/^(\d{4})(\d{4})(\d+)$/, '$1 $2 $3') : (parsePhoneNumberFromString('+' + hp)?.formatInternational() ?? '+' + hp));
// Nilai awal untuk InputHp dari nomor tersimpan: Indonesia ditulis 0812..., negara lain +kode nomor (supaya pemilih negaranya ikut terpasang)
export const hpInput = (hp: string | null) => (!hp ? '' : hp.startsWith('62') ? '0' + hp.slice(2) : '+' + hp);
// "24 Nov 14.32" (WIB), untuk daftar pergerakan
export const tglPendek = (utc: string) =>
    new Date(utc.replace(' ', 'T') + 'Z').toLocaleString('id-ID', { timeZone: 'Asia/Jakarta', day: '2-digit', month: 'short', hour: '2-digit', minute: '2-digit' }).replace(', ', ' ');
// "Selasa, 24 Nov 2026" dari kolom DATE 'Y-m-d'
export const tglHari = (ymd: string) => {
    const [y, m, d] = ymd.split('-').map(Number);
    return new Date(y, m - 1, d).toLocaleDateString('id-ID', { weekday: 'long', day: 'numeric', month: 'short', year: 'numeric' });
};
