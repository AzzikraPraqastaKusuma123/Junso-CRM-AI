import { Link, router, usePage } from '@inertiajs/react';
import {
    Activity,
    Boxes,
    Download,
    LayoutDashboard,
    LogOut,
    Menu,
    Radio,
    Settings,
    ShoppingBag,
    Smartphone,
    Users,
    X,
} from 'lucide-react';
import { useEffect, useState } from 'react';
import type { SharedProps } from '@/types';

type NavItem = {
    label: string;
    shortLabel: string;
    href: string;
    icon: React.ComponentType<{ className?: string }>;
    badge?: number;
};

type InstallPromptEvent = Event & {
    prompt: () => Promise<void>;
    userChoice: Promise<{ outcome: 'accepted' | 'dismissed' }>;
};

export default function CrmLayout({
    children,
}: {
    children: React.ReactNode;
}) {
    const { url, props } = usePage<SharedProps>();
    const [mobileOpen, setMobileOpen] = useState(false);
    const [installPrompt, setInstallPrompt] =
        useState<InstallPromptEvent | null>(null);
    const [showInstallHelp, setShowInstallHelp] = useState(false);
    const [isStandalone, setIsStandalone] = useState(false);

    useEffect(() => {
        if (typeof window === 'undefined') {
            return;
        }

        const standalone =
            window.matchMedia('(display-mode: standalone)').matches ||
            Boolean(
                (window.navigator as Navigator & { standalone?: boolean })
                    .standalone,
            );
        setIsStandalone(standalone);

        const onBeforeInstall = (e: Event) => {
            e.preventDefault();
            setInstallPrompt(e as InstallPromptEvent);
        };

        window.addEventListener('beforeinstallprompt', onBeforeInstall);
        return () =>
            window.removeEventListener('beforeinstallprompt', onBeforeInstall);
    }, []);

    const handleInstallClick = async () => {
        if (installPrompt) {
            await installPrompt.prompt();
            const choice = await installPrompt.userChoice;
            if (choice.outcome === 'accepted') {
                setInstallPrompt(null);
            }
            return;
        }
        setShowInstallHelp(true);
    };

    const navItems: NavItem[] = [
        {
            label: 'Ringkasan & Laporan',
            shortLabel: 'Laporan',
            href: '/',
            icon: LayoutDashboard,
        },
        {
            label: 'Kanal Jualan',
            shortLabel: 'Kanal',
            href: '/channels',
            icon: Radio,
            badge: props.navStats?.connectedChannels,
        },
        {
            label: 'Inventori & SKU',
            shortLabel: 'Stok',
            href: '/inventory',
            icon: Boxes,
        },
        {
            label: 'Pesanan Lintas Kanal',
            shortLabel: 'Order',
            href: '/orders',
            icon: ShoppingBag,
            badge: props.navStats?.readyToShip,
        },
        {
            label: 'Pelanggan & CRM',
            shortLabel: 'CRM',
            href: '/customers',
            icon: Users,
        },
        {
            label: 'Log Sinkronisasi',
            shortLabel: 'Log',
            href: '/sync-logs',
            icon: Activity,
        },
        {
            label: 'Pengaturan',
            shortLabel: 'Setelan',
            href: '/settings',
            icon: Settings,
        },
    ];

    const mobilePrimaryTabs: NavItem[] = [
        navItems[0],
        navItems[3],
        navItems[2],
        navItems[4],
    ];

    const isActive = (href: string): boolean => {
        if (href === '/') {
            return url === '/' || url.startsWith('/?');
        }

        return url.startsWith(href);
    };

    const navContent = (
        <div className="flex h-full flex-col justify-between">
            <div>
                <div className="border-b border-white/10 px-5 py-5">
                    <Link
                        href="/"
                        onClick={() => setMobileOpen(false)}
                        className="flex items-center gap-3"
                    >
                        <img
                            src="/icons/junso-app-icon.svg"
                            alt="Junso"
                            className="h-9 w-9 shrink-0 rounded-lg border border-white/15"
                        />
                        <div>
                            <p className="text-base font-bold tracking-tight text-white">
                                Junso Hub
                            </p>
                            <p className="text-[11px] font-medium text-white/60">
                                Omnichannel & CRM
                            </p>
                        </div>
                    </Link>
                </div>

                <nav className="space-y-1 p-3">
                    {navItems.map((item) => {
                        const Icon = item.icon;
                        const active = isActive(item.href);

                        return (
                            <Link
                                key={item.href}
                                href={item.href}
                                onClick={() => setMobileOpen(false)}
                                className={`flex items-center justify-between rounded-lg px-3 py-2.5 text-[13px] font-medium transition-colors ${
                                    active
                                        ? 'bg-white text-navy shadow-sm'
                                        : 'text-white/75 hover:bg-white/10 hover:text-white'
                                }`}
                            >
                                <span className="flex items-center gap-3">
                                    <Icon className="h-4 w-4 shrink-0" />
                                    {item.label}
                                </span>
                                {typeof item.badge === 'number' &&
                                    item.badge > 0 && (
                                        <span
                                            className={`tabular-nums rounded-full px-2 py-0.5 text-[10px] font-semibold ${
                                                active
                                                    ? 'bg-navy text-white'
                                                    : 'bg-white/15 text-white'
                                            }`}
                                        >
                                            {item.badge}
                                        </span>
                                    )}
                            </Link>
                        );
                    })}
                </nav>
            </div>

            <div className="space-y-2.5 border-t border-white/10 p-4">
                {!isStandalone && (
                    <button
                        type="button"
                        onClick={() => {
                            setMobileOpen(false);
                            handleInstallClick();
                        }}
                        className="flex w-full items-center justify-center gap-2 rounded-lg bg-white/10 px-3 py-2 text-xs font-medium text-white transition-colors hover:bg-white/20"
                    >
                        <Smartphone className="h-3.5 w-3.5" />
                        Pasang Aplikasi HP / Desktop
                    </button>
                )}

                {props.auth.user && (
                    <div className="rounded-lg bg-black/15 px-3 py-2">
                        <p className="truncate text-xs font-semibold text-white">
                            {props.auth.user.name}
                        </p>
                        <p className="truncate text-[11px] text-white/60">
                            {props.auth.user.email}
                        </p>
                    </div>
                )}

                <button
                    type="button"
                    onClick={() => router.post('/logout')}
                    className="flex w-full items-center justify-center gap-2 rounded-lg border border-white/15 px-3 py-2 text-xs font-medium text-white/90 transition-colors hover:bg-white/10"
                >
                    <LogOut className="h-3.5 w-3.5" />
                    Keluar
                </button>
            </div>
        </div>
    );

    return (
        <div className="flex min-h-screen bg-surface-muted text-text-primary">
            <aside className="hidden w-64 shrink-0 bg-[#122B23] lg:block">
                <div className="sticky top-0 h-screen">{navContent}</div>
            </aside>

            {mobileOpen && (
                <div className="fixed inset-0 z-50 flex lg:hidden">
                    <div
                        className="fixed inset-0 bg-black/50 backdrop-blur-[1px]"
                        onClick={() => setMobileOpen(false)}
                    />
                    <aside className="relative z-10 w-72 max-w-[82vw] bg-[#122B23] shadow-2xl">
                        <button
                            type="button"
                            onClick={() => setMobileOpen(false)}
                            className="absolute top-4 right-4 rounded-lg p-1.5 text-white/80 hover:bg-white/10 hover:text-white"
                            aria-label="Tutup menu"
                        >
                            <X className="h-5 w-5" />
                        </button>
                        {navContent}
                    </aside>
                </div>
            )}

            <div className="flex min-w-0 flex-1 flex-col">
                <header className="sticky top-0 z-30 flex h-14 items-center justify-between border-b border-border-subtle bg-surface/95 px-4 backdrop-blur-md lg:px-8">
                    <div className="flex min-w-0 items-center gap-2.5">
                        <button
                            type="button"
                            onClick={() => setMobileOpen(true)}
                            className="rounded-lg p-1.5 text-navy hover:bg-surface-muted lg:hidden"
                            aria-label="Buka menu"
                        >
                            <Menu className="h-5 w-5" />
                        </button>
                        <Link
                            href="/"
                            className="flex items-center gap-2 lg:hidden"
                        >
                            <img
                                src="/icons/junso-app-icon.svg"
                                alt="Junso"
                                className="h-6 w-6 rounded-md"
                            />
                            <span className="truncate text-sm font-bold text-navy">
                                Junso Hub
                            </span>
                        </Link>
                        <span className="hidden truncate text-xs font-medium text-text-muted lg:inline">
                            {props.appName} · Pusat Kendali Omnichannel
                        </span>
                    </div>

                    <div className="flex items-center gap-2 sm:gap-3">
                        {!isStandalone && (
                            <button
                                type="button"
                                onClick={handleInstallClick}
                                className="hidden items-center gap-1.5 rounded-lg border border-border-subtle bg-surface px-2.5 py-1.5 text-xs font-medium text-text-primary transition-colors hover:border-navy hover:text-navy sm:inline-flex"
                            >
                                <Download className="h-3.5 w-3.5" />
                                Install App
                            </button>
                        )}
                        <Link
                            href="/orders?status=ready_to_ship"
                            className="tabular-nums inline-flex items-center gap-1.5 rounded-lg bg-navy px-3 py-1.5 text-xs font-medium text-white transition-colors hover:bg-navy-hover"
                        >
                            <span className="hidden sm:inline">
                                Siap Kirim:
                            </span>
                            <span>
                                {props.navStats?.readyToShip ?? 0} Order
                            </span>
                        </Link>
                    </div>
                </header>

                {(props.flash.success || props.flash.error) && (
                    <div className="px-4 pt-4 lg:px-8">
                        {props.flash.success && (
                            <div className="rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-xs font-medium text-emerald-900">
                                {props.flash.success}
                            </div>
                        )}
                        {props.flash.error && (
                            <div className="rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-xs font-medium text-red-800">
                                {props.flash.error}
                            </div>
                        )}
                    </div>
                )}

                <main className="mx-auto w-full max-w-[1380px] flex-1 p-4 pb-24 lg:p-8 lg:pb-10">
                    {children}
                </main>
            </div>

            {/* Bottom Navigation Bar untuk pengalaman aplikasi mobile */}
            <nav
                aria-label="Navigasi Mobile"
                className="pb-safe fixed inset-x-0 bottom-0 z-40 grid grid-cols-5 border-t border-border-subtle bg-surface/95 backdrop-blur-md lg:hidden"
            >
                {mobilePrimaryTabs.map((item) => {
                    const Icon = item.icon;
                    const active = isActive(item.href);

                    return (
                        <Link
                            key={item.href}
                            href={item.href}
                            className={`relative flex flex-col items-center justify-center gap-0.5 py-2 text-[10px] font-medium transition-colors ${
                                active
                                    ? 'text-navy'
                                    : 'text-text-muted hover:text-text-primary'
                            }`}
                        >
                            <div className="relative">
                                <Icon className="h-5 w-5" />
                                {typeof item.badge === 'number' &&
                                    item.badge > 0 && (
                                        <span className="tabular-nums absolute -top-1.5 -right-2.5 flex h-4 min-w-4 items-center justify-center rounded-full bg-accent px-1 text-[9px] font-bold text-white">
                                            {item.badge}
                                        </span>
                                    )}
                            </div>
                            <span>{item.shortLabel}</span>
                        </Link>
                    );
                })}

                <button
                    type="button"
                    onClick={() => setMobileOpen(true)}
                    className="flex flex-col items-center justify-center gap-0.5 py-2 text-[10px] font-medium text-text-muted hover:text-text-primary"
                >
                    <Menu className="h-5 w-5" />
                    <span>Menu</span>
                </button>
            </nav>

            {showInstallHelp && (
                <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4">
                    <div className="w-full max-w-md rounded-2xl border border-border-subtle bg-surface p-6 shadow-xl">
                        <div className="flex items-start justify-between gap-3">
                            <div>
                                <h3 className="text-base font-semibold text-text-primary">
                                    Pasang Junso CRM sebagai Aplikasi
                                </h3>
                                <p className="mt-1 text-xs text-text-muted">
                                    Akses cepat layar penuh langsung dari HP
                                    atau Desktop Anda.
                                </p>
                            </div>
                            <button
                                type="button"
                                onClick={() => setShowInstallHelp(false)}
                                className="rounded-lg p-1 text-text-muted hover:bg-surface-muted"
                            >
                                <X className="h-4 w-4" />
                            </button>
                        </div>

                        <div className="mt-4 space-y-3 rounded-xl bg-surface-muted p-4 text-xs text-text-primary">
                            <div>
                                <p className="font-semibold">
                                    Android (Chrome / Edge):
                                </p>
                                <p className="text-text-muted">
                                    Ketuk menu <strong>⋮</strong> di kanan atas
                                    browser → pilih{' '}
                                    <strong>Tambahkan ke layar utama</strong>{' '}
                                    atau <strong>Install app</strong>.
                                </p>
                            </div>
                            <div>
                                <p className="font-semibold">iPhone / iPad (Safari):</p>
                                <p className="text-text-muted">
                                    Ketuk ikon <strong>Bagikan (Share)</strong>{' '}
                                    → pilih <strong>Add to Home Screen</strong>.
                                </p>
                            </div>
                            <div>
                                <p className="font-semibold">
                                    Windows / Mac (Chrome / Edge):
                                </p>
                                <p className="text-text-muted">
                                    Klik ikon install di sisi kanan address bar
                                    browser. *(Memerlukan HTTPS saat online atau
                                    `localhost` di perangkat lokal.)*
                                </p>
                            </div>
                        </div>

                        <button
                            type="button"
                            onClick={() => setShowInstallHelp(false)}
                            className="mt-4 w-full rounded-lg bg-navy py-2.5 text-xs font-semibold text-white hover:bg-navy-hover"
                        >
                            Mengerti
                        </button>
                    </div>
                </div>
            )}
        </div>
    );
}
