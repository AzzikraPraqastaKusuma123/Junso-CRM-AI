import { createInertiaApp } from '@inertiajs/react';
import CrmLayout from '@/layouts/crm-layout';

createInertiaApp({
    title: (title) => (title ? `${title} — Junso CRM AI` : 'Junso CRM AI'),
    layout: (name) => (name.startsWith('auth/') ? undefined : CrmLayout),
    progress: {
        color: '#09103A',
    },
});
