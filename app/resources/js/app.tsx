import '../css/app.css';
import { createInertiaApp, type ResolvedComponent } from '@inertiajs/react';
import { createRoot } from 'react-dom/client';
import Memuat from './Components/Memuat';
import Toaster from './Components/Toaster';

createInertiaApp({
    title: (title) => (title ? `${title} - Kimaya POS` : 'Kimaya POS'),
    progress: { color: 'var(--color-pri)' },   // garis di atas layar ikut warna tema
    resolve: (name) => {
        const pages = import.meta.glob<{ default: ResolvedComponent }>('./Pages/**/*.tsx');
        return pages[`./Pages/${name}.tsx`]().then((m) => m.default);
    },
    setup({ el, App, props }) {
        createRoot(el).render(<><App {...props} /><Toaster /><Memuat /></>);
    },
});
