import { useEffect, useRef, useState } from 'react';
import { Modal } from './ui';

// Scan QR lewat kamera. Gambar kamera dibaca jsQR (diunduh hanya saat popup ini dibuka), jadi jalan di semua browser termasuk Chrome Windows.
// Scanner USB tidak perlu ini: ia mengetik kode ke kolom input seperti keyboard. Kamera hanya diizinkan browser di https atau localhost.
export default function ScanKode({ onKode, onClose }: { onKode: (kode: string) => void; onClose: () => void }) {
    const video = useRef<HTMLVideoElement>(null);
    const [pesan, setPesan] = useState('Arahkan kamera ke QR di HP customer atau di struk voucher.');

    useEffect(() => {
        if (!navigator.mediaDevices?.getUserMedia) {
            setPesan('Kamera hanya bisa dipakai di alamat https. Ketik kodenya atau pakai scanner USB.');
            return;
        }
        let stream: MediaStream | undefined;
        let timer: number | undefined;
        let tutup = false;   // popup ditutup sebelum kamera sempat menyala
        const matikan = () => { tutup = true; window.clearInterval(timer); stream?.getTracks().forEach((t) => t.stop()); };

        (async () => {
            const [{ default: jsQR }, s] = await Promise.all([import('jsqr'), navigator.mediaDevices.getUserMedia({ video: { facingMode: 'environment', width: { ideal: 1280 } } })]);
            stream = s;
            const v = video.current;
            if (tutup || !v) return matikan();
            v.srcObject = s;
            await v.play();
            const g = document.createElement('canvas').getContext('2d', { willReadFrequently: true })!;
            timer = window.setInterval(() => {
                if (!v.videoWidth) return;
                // dikecilkan ke 800px supaya ringan di laptop kasir
                const skala = Math.min(1, 800 / v.videoWidth);
                const w = (g.canvas.width = Math.round(v.videoWidth * skala)), h = (g.canvas.height = Math.round(v.videoHeight * skala));
                g.drawImage(v, 0, 0, w, h);
                const kode = jsQR(g.getImageData(0, 0, w, h).data, w, h)?.data.trim();
                if (kode) { matikan(); onKode(kode); }
            }, 200);
        })().catch(() => { if (!tutup) setPesan('Kamera tidak bisa dibuka. Izinkan akses kamera di browser, atau ketik kodenya.'); });

        return matikan;
    }, []);

    return (
        <Modal title="Scan QR voucher" sub={pesan} onClose={onClose}>
            <video ref={video} muted playsInline className="aspect-video w-full rounded-2xl bg-[#1F1A16]" />
        </Modal>
    );
}
