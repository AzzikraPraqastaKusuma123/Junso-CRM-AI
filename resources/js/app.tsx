import { createInertiaApp } from '@inertiajs/react';
import CrmLayout from '@/layouts/crm-layout';

if (typeof window !== 'undefined' && 'serviceWorker' in navigator) {
    window.addEventListener('load', () => {
        navigator.serviceWorker.register('/sw.js').catch(() => undefined);
    });
}

createInertiaApp({
    title: (title) => (title ? `${title} — Junso CRM` : 'Junso CRM'),
    layout: (name) => (name.startsWith('auth/') ? undefined : CrmLayout),
    progress: {
        color: '#133A2E',
    },
});
