import { InstagramLogo, ThreadsLogo, TiktokLogo } from '@phosphor-icons/react';

export const SOSMED = [
    { k: 'instagram', label: 'Instagram', url: 'https://www.instagram.com/', Ikon: InstagramLogo },
    { k: 'tiktok', label: 'TikTok', url: 'https://www.tiktok.com/@', Ikon: TiktokLogo },
    { k: 'threads', label: 'Threads', url: 'https://www.threads.com/@', Ikon: ThreadsLogo },
] as const;

// logo bank bila file-nya ada di public/images/bank (baru BCA); bank lain tampil nama
const LOGO_BANK: Record<string, string> = { bca: '/images/bank/bca.svg' };
export const BankLogo = ({ bank }: { bank: string }) => {
    const src = LOGO_BANK[bank.trim().toLowerCase()];

    return src ? <img src={src} alt={bank} className="inline-block h-5 w-auto align-middle" /> : <span className="font-semibold">{bank || '-'}</span>;
};

export const GoogleG = ({ className = 'size-5' }: { className?: string }) => (
    <svg viewBox="0 0 24 24" className={className} aria-hidden>
        <path fill="#4285F4" d="M22.56 12.25c0-.78-.07-1.53-.2-2.25H12v4.26h5.92a5.06 5.06 0 0 1-2.2 3.32v2.77h3.57c2.08-1.92 3.27-4.74 3.27-8.1Z" />
        <path fill="#34A853" d="M12 23c2.97 0 5.46-.98 7.28-2.66l-3.57-2.77c-.98.66-2.23 1.06-3.71 1.06-2.86 0-5.29-1.93-6.16-4.53H2.18v2.84A11 11 0 0 0 12 23Z" />
        <path fill="#FBBC05" d="M5.84 14.1a6.6 6.6 0 0 1 0-4.2V7.06H2.18a11 11 0 0 0 0 9.88l3.66-2.84Z" />
        <path fill="#EA4335" d="M12 5.38c1.62 0 3.06.56 4.21 1.64l3.15-3.15C17.45 2.09 14.97 1 12 1A11 11 0 0 0 2.18 7.06l3.66 2.84C6.71 7.3 9.14 5.38 12 5.38Z" />
    </svg>
);

// gelembung penuh dengan gagang telepon bolong (versi "fill" Phosphor masih menyisakan garis di dalam gagang)
export const WaIcon = ({ size = 18 }: { size?: number }) => (
    <svg viewBox="0 0 256 256" width={size} height={size} fill="currentColor" aria-hidden>
        <path fillRule="evenodd" d="M232,128A104,104,0,0,1,79.12,219.82L45.07,231.17a16,16,0,0,1-20.24-20.24l11.35-34.05A104,104,0,1,1,232,128ZM179.2,147.2a6.4,6.4,0,0,0-3.54-5.73l-25.6-12.8a6.4,6.4,0,0,0-6.4.4l-11.75,7.84a32.44,32.44,0,0,1-12.8-12.8l7.84-11.75a6.4,6.4,0,0,0,.4-6.4l-12.8-25.6A6.4,6.4,0,0,0,108.8,76.8a32,32,0,0,0-32,32,70.48,70.48,0,0,0,70.4,70.4A32,32,0,0,0,179.2,147.2Z" />
    </svg>
);
