import { createInertiaApp, router } from '@inertiajs/react';
import { Toaster } from '@/components/ui/sonner';
import { TooltipProvider } from '@/components/ui/tooltip';
import { initializeTheme } from '@/hooks/use-appearance';
import AdminLayout from '@/layouts/admin-layout';
import AppLayout from '@/layouts/app-layout';
import AuthLayout from '@/layouts/auth-layout';
import StoreLayout from '@/layouts/store-layout';

// Nama brand untuk sufiks judul tab. Diisi Blade (setting admin) saat muat
// pertama, lalu disinkronkan dari shared props tiap navigasi SPA agar tetap
// ikut perubahan di Pengaturan → Branding tanpa env build-time.
const initialBrand =
    (window as { __BRAND_NAME__?: string }).__BRAND_NAME__ ||
    import.meta.env.VITE_APP_NAME ||
    'Junso';

let appName = initialBrand;

router.on('navigate', (event) => {
    const name = (event.detail.page.props as { store?: { name?: string } })
        .store?.name;

    if (typeof name === 'string' && name !== '') {
        appName = name;
    }
});

createInertiaApp({
    title: (title) => (title ? `${title} - ${appName}` : appName),
    layout: (name) => {
        switch (true) {
            case name.startsWith('shop/'):
            case name.startsWith('account/'):
            case name.startsWith('club/'):
            case name.startsWith('static/'):
                return StoreLayout;
            case name.startsWith('admin/'):
                return AdminLayout;
            case name.startsWith('auth/'):
                return AuthLayout;
            default:
                return AppLayout;
        }
    },
    strictMode: true,
    withApp(app) {
        return (
            <TooltipProvider delayDuration={0}>
                {app}
                <Toaster />
            </TooltipProvider>
        );
    },
    progress: {
        color: '#09103A',
    },
});

// This will set light / dark mode on load...
initializeTheme();
