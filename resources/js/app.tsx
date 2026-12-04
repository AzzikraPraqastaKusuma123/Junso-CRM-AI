import { createInertiaApp } from '@inertiajs/react';
import CrmLayout from '@/layouts/crm-layout';

if (typeof window !== 'undefined' && 'serviceWorker' in navigator) {
    window.addEventListener('load', () => {
        navigator.serviceWorker
            .register('/sw.js')
            .then((reg) => {
                if (reg.waiting) {
                    window.dispatchEvent(
                        new CustomEvent('junso:sw-waiting', { detail: reg }),
                    );
                }
                reg.addEventListener('updatefound', () => {
                    const installing = reg.installing;
                    if (!installing) {
                        return;
                    }
                    installing.addEventListener('statechange', () => {
                        if (
                            installing.state === 'installed' &&
                            navigator.serviceWorker.controller
                        ) {
                            window.dispatchEvent(
                                new CustomEvent('junso:sw-waiting', {
                                    detail: reg,
                                }),
                            );
                        }
                    });
                });
            })
            .catch(() => undefined);
    });
}

createInertiaApp({
    title: (title) => (title ? `${title} — Junso CRM` : 'Junso CRM'),
    layout: (name) => (name.startsWith('auth/') ? undefined : CrmLayout),
    progress: {
        color: '#2C3B7E',
    },
});
