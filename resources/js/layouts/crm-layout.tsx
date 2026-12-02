import { Link, router, usePage } from '@inertiajs/react';
import {
    Activity,
    Bell,
    Boxes,
    ClipboardCheck,
    Download,
    FileSpreadsheet,
    KeyRound,
    LayoutGrid,
    LogOut,
    Menu,
    Plus,
    Radio,
    RefreshCw,
    Search,
    Settings,
    ShieldCheck,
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
    const [quickSheetOpen, setQuickSheetOpen] = useState(false);
    const [notifOpen, setNotifOpen] = useState(false);
    const [searchTerm, setSearchTerm] = useState('');
    const [installPrompt, setInstallPrompt] =
        useState<InstallPromptEvent | null>(null);
    const [showInstallHelp, setShowInstallHelp] = useState(false);
    const [isStandalone, setIsStandalone] = useState(false);

    const user = props.auth.user;
    const canViewReports = Boolean(user?.can_view_reports);
    const canManageSettings = Boolean(user?.can_manage_settings);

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

    const handleSearchSubmit = (e: React.FormEvent) => {
        e.preventDefault();
        const q = searchTerm.trim();
        if (!q) {
            return;
        }
        if (q.toUpperCase().startsWith('JUNSO') && !q.includes('-202')) {
            router.get('/inventory', { search: q });
            return;
        }
        router.get('/orders', { search: q });
    };

    const primarySidebarItems: NavItem[] = [
        {
            label: canViewReports ? 'Dashboard' : 'Operasional',
            shortLabel: 'Dashboard',
            href: '/',
            icon: LayoutGrid,
        },
        ...(canViewReports
            ? [
                  {
                      label: 'Kanal Jualan',
                      shortLabel: 'Kanal',
                      href: '/channels',
                      icon: Radio,
                      badge: props.navStats?.connectedChannels,
                  } satisfies NavItem,
              ]
            : []),
    ];

    const reportSidebarItems: NavItem[] = [
        {
            label: 'Tugas Harian',
            shortLabel: 'Tugas',
            href: '/tasks',
            icon: ClipboardCheck,
            badge: props.navStats?.pendingTasks,
        },
        {
            label: 'Pesanan & Resi',
            shortLabel: 'Order',
            href: '/orders',
            icon: ShoppingBag,
            badge: props.navStats?.readyToShip,
        },
        {
            label: 'Pelanggan CRM',
            shortLabel: 'CRM',
            href: '/customers',
            icon: Users,
        },
        {
            label: 'Inventori & SKU',
            shortLabel: 'Stok',
            href: '/inventory',
            icon: Boxes,
            badge: props.navStats?.lowStock,
        },
        ...(canViewReports
            ? [
                  {
                      label: 'Log Sinkronisasi',
                      shortLabel: 'Log',
                      href: '/sync-logs',
                      icon: Activity,
                  } satisfies NavItem,
                  {
                      label: 'Akun & Audit Login',
                      shortLabel: 'Akun',
                      href: '/users',
                      icon: ShieldCheck,
                  } satisfies NavItem,
              ]
            : []),
        ...(canManageSettings
            ? [
                  {
                      label: 'Pengaturan Sistem',
                      shortLabel: 'Setelan',
                      href: '/settings',
                      icon: Settings,
                  } satisfies NavItem,
              ]
            : []),
        {
            label: 'Keamanan & Sandi',
            shortLabel: 'Sandi',
            href: '/account/security',
            icon: KeyRound,
        },
    ];

    const isActive = (href: string): boolean => {
        if (href === '/') {
            return url === '/' || url.startsWith('/?');
        }

        return url.startsWith(href);
    };

    const alertCount =
        (props.navStats?.readyToShip ?? 0) +
        (props.navStats?.lowStock ?? 0) +
        (props.navStats?.pendingTasks ?? 0) +
        (canViewReports ? (props.navStats?.pendingVips ?? 0) : 0);

    const initials = (user?.name ?? 'Admin Junso')
        .split(' ')
        .slice(0, 2)
        .map((part) => part[0]?.toUpperCase() ?? '')
        .join('');

    const sidebarLinkClass = (active: boolean): string =>
        `flex items-center justify-between rounded-xl px-3.5 py-2.5 text-[13px] font-semibold transition-all ${
            active
                ? 'bg-navy text-white shadow-[0_6px_16px_rgba(91,76,228,0.28)]'
                : 'text-text-muted hover:bg-surface-muted hover:text-text-primary'
        }`;

    const sidebarContent = (
        <div className="flex h-full flex-col justify-between bg-surface p-4">
            <div className="space-y-5 overflow-y-auto pr-0.5">
                <div className="flex items-center justify-between px-2 pt-1">
                    <Link
                        href="/"
                        onClick={() => setMobileOpen(false)}
                        className="flex items-center gap-2.5"
                    >
                        <img
                            src="/icons/junso-app-icon.svg"
                            alt="Junso CRM"
                            className="h-8 w-8 rounded-xl shadow-xs"
                        />
                        <span className="text-lg font-extrabold tracking-tight text-text-primary">
                            JUNSO<span className="text-navy">CRM</span>
                        </span>
                    </Link>
                </div>

                <nav className="space-y-1">
                    {primarySidebarItems.map((item) => {
                        const Icon = item.icon;
                        const active = isActive(item.href);

                        return (
                            <Link
                                key={item.href}
                                href={item.href}
                                onClick={() => setMobileOpen(false)}
                                className={sidebarLinkClass(active)}
                            >
                                <span className="flex items-center gap-3">
                                    <Icon className="h-4 w-4 shrink-0" />
                                    {item.label}
                                </span>
                                {typeof item.badge === 'number' &&
                                    item.badge > 0 && (
                                        <span
                                            className={`tabular-nums rounded-full px-2 py-0.5 text-[10px] font-bold ${
                                                active
                                                    ? 'bg-white/20 text-white'
                                                    : 'bg-surface-muted text-text-muted'
                                            }`}
                                        >
                                            {item.badge}
                                        </span>
                                    )}
                            </Link>
                        );
                    })}
                </nav>

                <div>
                    <p className="px-3.5 pb-2 text-[10px] font-bold tracking-[0.12em] text-text-muted uppercase">
                        {canViewReports
                            ? 'Laporan & Operasi'
                            : 'Menu Operasional'}
                    </p>
                    <nav className="space-y-1">
                        {reportSidebarItems.map((item) => {
                            const Icon = item.icon;
                            const active = isActive(item.href);

                            return (
                                <Link
                                    key={item.href}
                                    href={item.href}
                                    onClick={() => setMobileOpen(false)}
                                    className={sidebarLinkClass(active)}
                                >
                                    <span className="flex items-center gap-3">
                                        <Icon className="h-4 w-4 shrink-0" />
                                        {item.label}
                                    </span>
                                    {typeof item.badge === 'number' &&
                                        item.badge > 0 && (
                                            <span
                                                className={`tabular-nums rounded-full px-2 py-0.5 text-[10px] font-bold ${
                                                    active
                                                        ? 'bg-white/20 text-white'
                                                        : 'bg-rose-50 text-rose-600'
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
            </div>

            <div className="space-y-3 pt-4">
                {canViewReports ? (
                    <div className="rounded-2xl bg-gradient-to-br from-[#F45D96] via-[#D9468F] to-[#7C3AED] p-4 text-center text-white shadow-[0_8px_22px_rgba(236,72,153,0.22)]">
                        <p className="text-xs font-bold">
                            Ekspor Laporan Penjualan
                        </p>
                        <p className="mt-1 text-[11px] leading-snug text-white/90">
                            Rekap Harian, Bulanan &amp; Tahunan lintas Website,
                            Shopee &amp; TikTok.
                        </p>
                        <a
                            href="/reports/export?mode=monthly"
                            className="mt-3 inline-flex items-center justify-center gap-1.5 rounded-full bg-white px-4 py-1.5 text-[11px] font-bold text-[#BE185D] shadow-xs transition-transform hover:scale-[1.02]"
                        >
                            <Download className="h-3 w-3" />
                            Unduh CSV
                        </a>
                    </div>
                ) : (
                    <div className="rounded-2xl border border-border-subtle bg-surface-muted/70 p-3.5 text-center">
                        <p className="text-xs font-bold text-text-primary">
                            Mode Karyawan
                        </p>
                        <p className="mt-0.5 text-[11px] text-text-muted">
                            Fokus pengiriman pesanan, cek stok SKU &amp; layanan
                            pelanggan.
                        </p>
                    </div>
                )}

                <button
                    type="button"
                    onClick={() => router.post('/logout')}
                    className="flex w-full items-center justify-center gap-2 rounded-xl border border-border-subtle px-3 py-2 text-xs font-semibold text-text-muted transition-colors hover:border-rose-200 hover:bg-rose-50 hover:text-rose-700"
                >
                    <LogOut className="h-3.5 w-3.5" />
                    Keluar
                </button>
            </div>
        </div>
    );

    return (
        <div className="flex min-h-screen bg-surface-muted text-text-primary">
            <aside className="hidden w-60 shrink-0 border-r border-border-subtle bg-surface lg:block">
                <div className="sticky top-0 h-screen">{sidebarContent}</div>
            </aside>

            {mobileOpen && (
                <div className="fixed inset-0 z-50 flex lg:hidden">
                    <div
                        className="fixed inset-0 bg-slate-950/40 backdrop-blur-[2px]"
                        onClick={() => setMobileOpen(false)}
                    />
                    <aside className="relative z-10 w-72 max-w-[84vw] bg-surface shadow-2xl">
                        <button
                            type="button"
                            onClick={() => setMobileOpen(false)}
                            className="absolute top-4 right-4 z-20 rounded-xl p-1.5 text-text-muted hover:bg-surface-muted"
                            aria-label="Tutup menu"
                        >
                            <X className="h-5 w-5" />
                        </button>
                        {sidebarContent}
                    </aside>
                </div>
            )}

            <div className="flex min-w-0 flex-1 flex-col">
                <header className="sticky top-0 z-30 flex h-16 items-center justify-between gap-3 border-b border-border-subtle bg-surface/95 px-4 backdrop-blur-md lg:px-8">
                    <div className="flex min-w-0 flex-1 items-center gap-3">
                        <button
                            type="button"
                            onClick={() => setMobileOpen(true)}
                            className="rounded-xl p-2 text-text-primary hover:bg-surface-muted lg:hidden"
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
                                className="h-7 w-7 rounded-lg"
                            />
                            <span className="text-sm font-extrabold text-text-primary">
                                JUNSO<span className="text-navy">CRM</span>
                            </span>
                        </Link>

                        <form
                            onSubmit={handleSearchSubmit}
                            className="relative hidden max-w-md flex-1 lg:block"
                        >
                            <input
                                type="search"
                                value={searchTerm}
                                onChange={(e) => setSearchTerm(e.target.value)}
                                placeholder="Cari no. pesanan, SKU produk, atau nama pembeli..."
                                className="w-full rounded-xl border border-border-subtle bg-surface-muted/80 py-2 pr-10 pl-4 text-xs font-medium text-text-primary placeholder:text-text-muted focus:border-navy focus:bg-surface focus:outline-none"
                            />
                            <button
                                type="submit"
                                aria-label="Cari"
                                className="absolute top-1/2 right-3 -translate-y-1/2 text-text-muted hover:text-navy"
                            >
                                <Search className="h-4 w-4" />
                            </button>
                        </form>
                    </div>

                    <div className="relative flex items-center gap-2 sm:gap-3">
                        {!isStandalone && (
                            <button
                                type="button"
                                onClick={handleInstallClick}
                                className="hidden items-center gap-1.5 rounded-xl border border-border-subtle bg-surface px-3 py-1.5 text-xs font-semibold text-navy transition-colors hover:bg-navy/5 sm:inline-flex"
                            >
                                <Smartphone className="h-3.5 w-3.5" />
                                Pasang App
                            </button>
                        )}

                        <button
                            type="button"
                            onClick={() => setNotifOpen((prev) => !prev)}
                            className="relative rounded-xl border border-border-subtle bg-surface p-2 text-text-primary transition-colors hover:bg-surface-muted"
                            aria-label="Notifikasi"
                        >
                            <Bell className="h-4 w-4" />
                            {alertCount > 0 && (
                                <span className="tabular-nums absolute -top-1 -right-1 flex h-4 min-w-4 items-center justify-center rounded-full bg-navy px-1 text-[9px] font-bold text-white">
                                    {alertCount}
                                </span>
                            )}
                        </button>

                        {notifOpen && (
                            <div className="absolute top-12 right-0 z-50 w-72 rounded-2xl border border-border-subtle bg-surface p-3 shadow-xl">
                                <div className="mb-2 flex items-center justify-between px-1">
                                    <p className="text-xs font-bold text-text-primary">
                                        Notifikasi Operasional
                                    </p>
                                    <button
                                        type="button"
                                        onClick={() => setNotifOpen(false)}
                                        className="text-[11px] text-text-muted hover:text-text-primary"
                                    >
                                        Tutup
                                    </button>
                                </div>
                                <div className="space-y-1.5 text-xs">
                                    <Link
                                        href="/tasks"
                                        onClick={() => setNotifOpen(false)}
                                        className="flex items-center justify-between rounded-xl bg-surface-muted/70 px-3 py-2 hover:bg-navy/10"
                                    >
                                        <span>Tugas harian &amp; laporan</span>
                                        <span className="tabular-nums font-bold text-navy">
                                            {props.navStats?.pendingTasks ?? 0}
                                        </span>
                                    </Link>
                                    <Link
                                        href="/orders?status=ready_to_ship"
                                        onClick={() => setNotifOpen(false)}
                                        className="flex items-center justify-between rounded-xl bg-surface-muted/70 px-3 py-2 hover:bg-navy/10"
                                    >
                                        <span>Pesanan perlu dikirim</span>
                                        <span className="tabular-nums font-bold text-navy">
                                            {props.navStats?.readyToShip ?? 0}
                                        </span>
                                    </Link>
                                    <Link
                                        href="/inventory?filter=low_stock"
                                        onClick={() => setNotifOpen(false)}
                                        className="flex items-center justify-between rounded-xl bg-surface-muted/70 px-3 py-2 hover:bg-navy/10"
                                    >
                                        <span>SKU di batas buffer stok</span>
                                        <span className="tabular-nums font-bold text-rose-600">
                                            {props.navStats?.lowStock ?? 0}
                                        </span>
                                    </Link>
                                    {canViewReports && (
                                        <Link
                                            href="/customers"
                                            onClick={() => setNotifOpen(false)}
                                            className="flex items-center justify-between rounded-xl bg-surface-muted/70 px-3 py-2 hover:bg-navy/10"
                                        >
                                            <span>Member VIP pending</span>
                                            <span className="tabular-nums font-bold text-amber-600">
                                                {props.navStats?.pendingVips ??
                                                    0}
                                            </span>
                                        </Link>
                                    )}
                                </div>
                            </div>
                        )}

                        <Link
                            href="/account/security"
                            className="flex items-center gap-2.5 rounded-xl border border-transparent p-1 pr-2 transition-colors hover:border-border-subtle hover:bg-surface-muted/60"
                        >
                            <div className="flex h-8 w-8 items-center justify-center rounded-full bg-gradient-to-br from-[#5B4CE4] to-[#EC4899] text-xs font-bold text-white shadow-xs">
                                {initials || 'JN'}
                            </div>
                            <div className="hidden text-left sm:block">
                                <p className="text-xs font-bold leading-none text-text-primary">
                                    {user?.name ?? 'User'}
                                </p>
                                <p className="mt-0.5 text-[10px] font-semibold text-navy">
                                    {user?.role_label ?? 'Karyawan'}
                                </p>
                            </div>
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
                            <div className="rounded-xl border border-rose-200 bg-rose-50 px-4 py-3 text-xs font-medium text-rose-800">
                                {props.flash.error}
                            </div>
                        )}
                    </div>
                )}

                <main className="mx-auto w-full max-w-[1440px] flex-1 p-4 pb-28 lg:p-7 lg:pb-10">
                    {children}
                </main>
            </div>

            {/* Mobile Floating Bottom Navigation Bar dengan Center + FAB */}
            <nav
                aria-label="Navigasi Mobile"
                className="pb-safe fixed inset-x-0 bottom-0 z-40 grid grid-cols-5 items-end border-t border-border-subtle bg-surface/95 px-2 pt-1.5 shadow-[0_-6px_24px_rgba(23,26,47,0.08)] backdrop-blur-md lg:hidden"
            >
                <Link
                    href="/"
                    className={`flex flex-col items-center justify-center gap-1 py-1.5 text-[10px] font-semibold transition-colors ${
                        isActive('/')
                            ? 'text-navy'
                            : 'text-text-muted hover:text-text-primary'
                    }`}
                >
                    <LayoutGrid className="h-5 w-5" />
                    <span>Dashboard</span>
                </Link>

                <Link
                    href="/orders"
                    className={`relative flex flex-col items-center justify-center gap-1 py-1.5 text-[10px] font-semibold transition-colors ${
                        isActive('/orders')
                            ? 'text-navy'
                            : 'text-text-muted hover:text-text-primary'
                    }`}
                >
                    <div className="relative">
                        <ShoppingBag className="h-5 w-5" />
                        {(props.navStats?.readyToShip ?? 0) > 0 && (
                            <span className="tabular-nums absolute -top-1.5 -right-2.5 flex h-4 min-w-4 items-center justify-center rounded-full bg-accent px-1 text-[9px] font-bold text-white">
                                {props.navStats.readyToShip}
                            </span>
                        )}
                    </div>
                    <span>Pesanan</span>
                </Link>

                <div className="flex flex-col items-center justify-center">
                    <button
                        type="button"
                        onClick={() => setQuickSheetOpen(true)}
                        aria-label="Aksi Cepat"
                        className="-mt-6 mb-1.5 flex h-12 w-12 items-center justify-center rounded-full bg-gradient-to-br from-[#5B4CE4] to-[#4334C8] text-white ring-4 ring-surface shadow-[0_8px_20px_rgba(91,76,228,0.42)] transition-transform active:scale-95"
                    >
                        <Plus className="h-6 w-6" />
                    </button>
                </div>

                <Link
                    href="/inventory"
                    className={`relative flex flex-col items-center justify-center gap-1 py-1.5 text-[10px] font-semibold transition-colors ${
                        isActive('/inventory')
                            ? 'text-navy'
                            : 'text-text-muted hover:text-text-primary'
                    }`}
                >
                    <div className="relative">
                        <Boxes className="h-5 w-5" />
                        {(props.navStats?.lowStock ?? 0) > 0 && (
                            <span className="absolute -top-1 -right-1.5 h-2 w-2 rounded-full bg-rose-500" />
                        )}
                    </div>
                    <span>Stok</span>
                </Link>

                <Link
                    href="/customers"
                    className={`flex flex-col items-center justify-center gap-1 py-1.5 text-[10px] font-semibold transition-colors ${
                        isActive('/customers')
                            ? 'text-navy'
                            : 'text-text-muted hover:text-text-primary'
                    }`}
                >
                    <Users className="h-5 w-5" />
                    <span>CRM</span>
                </Link>
            </nav>

            {quickSheetOpen && (
                <div className="fixed inset-0 z-50 flex items-end justify-center bg-slate-950/45 lg:hidden">
                    <div
                        className="fixed inset-0"
                        onClick={() => setQuickSheetOpen(false)}
                    />
                    <div className="pb-safe relative z-10 w-full rounded-t-3xl bg-surface p-5 shadow-2xl">
                        <div className="mx-auto mb-4 h-1 w-10 rounded-full bg-slate-200" />
                        <div className="mb-3 flex items-center justify-between">
                            <h3 className="text-sm font-bold text-text-primary">
                                Aksi Cepat ({user?.role_label})
                            </h3>
                            <button
                                type="button"
                                onClick={() => setQuickSheetOpen(false)}
                                className="rounded-lg p-1 text-text-muted"
                            >
                                <X className="h-4 w-4" />
                            </button>
                        </div>

                        <div className="grid grid-cols-2 gap-2.5 text-xs font-semibold">
                            <button
                                type="button"
                                onClick={() => {
                                    setQuickSheetOpen(false);
                                    router.post('/orders/sync-all');
                                }}
                                className="flex items-center gap-2 rounded-xl bg-navy px-3.5 py-3 text-white"
                            >
                                <RefreshCw className="h-4 w-4 shrink-0" />
                                Sinkron Pesanan
                            </button>

                            <Link
                                href="/tasks"
                                onClick={() => setQuickSheetOpen(false)}
                                className="flex items-center gap-2 rounded-xl border border-navy/25 bg-navy/5 px-3.5 py-3 text-navy"
                            >
                                <ClipboardCheck className="h-4 w-4 shrink-0" />
                                {canViewReports
                                    ? 'Buat / Pantau Tugas'
                                    : 'Tugas & Feedback'}
                            </Link>

                            <Link
                                href="/account/security"
                                onClick={() => setQuickSheetOpen(false)}
                                className="flex items-center gap-2 rounded-xl border border-border-subtle bg-surface-muted/70 px-3.5 py-3 text-text-primary"
                            >
                                <KeyRound className="h-4 w-4 shrink-0 text-navy" />
                                Ganti Kata Sandi
                            </Link>

                            {canViewReports && (
                                <>
                                    <a
                                        href="/reports/export?mode=daily"
                                        onClick={() =>
                                            setQuickSheetOpen(false)
                                        }
                                        className="flex items-center gap-2 rounded-xl border border-border-subtle bg-surface-muted/70 px-3.5 py-3 text-text-primary"
                                    >
                                        <FileSpreadsheet className="h-4 w-4 shrink-0 text-emerald-600" />
                                        CSV Harian
                                    </a>
                                    <a
                                        href="/reports/export?mode=monthly"
                                        onClick={() =>
                                            setQuickSheetOpen(false)
                                        }
                                        className="flex items-center gap-2 rounded-xl border border-border-subtle bg-surface-muted/70 px-3.5 py-3 text-text-primary"
                                    >
                                        <FileSpreadsheet className="h-4 w-4 shrink-0 text-accent" />
                                        CSV Bulanan
                                    </a>
                                    <a
                                        href="/reports/export?mode=yearly"
                                        onClick={() =>
                                            setQuickSheetOpen(false)
                                        }
                                        className="flex items-center gap-2 rounded-xl border border-border-subtle bg-surface-muted/70 px-3.5 py-3 text-text-primary"
                                    >
                                        <Download className="h-4 w-4 shrink-0 text-navy" />
                                        CSV Tahunan
                                    </a>
                                </>
                            )}

                            <button
                                type="button"
                                onClick={() => {
                                    setQuickSheetOpen(false);
                                    handleInstallClick();
                                }}
                                className="flex items-center gap-2 rounded-xl border border-navy/25 bg-navy/5 px-3.5 py-3 text-navy"
                            >
                                <Smartphone className="h-4 w-4 shrink-0" />
                                Pasang App HP
                            </button>
                        </div>
                    </div>
                </div>
            )}

            {showInstallHelp && (
                <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/50 p-4">
                    <div className="w-full max-w-md rounded-2xl border border-border-subtle bg-surface p-6 shadow-xl">
                        <div className="flex items-start justify-between gap-3">
                            <div>
                                <h3 className="text-base font-bold text-text-primary">
                                    Pasang Junso CRM sebagai Aplikasi
                                </h3>
                                <p className="mt-1 text-xs text-text-muted">
                                    Buka langsung dari layar utama HP Android,
                                    iPhone, maupun Desktop.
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
                                <p className="font-bold">
                                    Android (Chrome / Edge):
                                </p>
                                <p className="text-text-muted">
                                    Ketuk menu <strong>⋮</strong> di kanan atas
                                    → pilih{' '}
                                    <strong>Tambahkan ke layar utama</strong> /{' '}
                                    <strong>Install app</strong>.
                                </p>
                            </div>
                            <div>
                                <p className="font-bold">
                                    iPhone / iPad (Safari):
                                </p>
                                <p className="text-text-muted">
                                    Ketuk tombol{' '}
                                    <strong>Share (Bagikan)</strong> →{' '}
                                    <strong>Add to Home Screen</strong>.
                                </p>
                            </div>
                            <div>
                                <p className="font-bold">Desktop Browser:</p>
                                <p className="text-text-muted">
                                    Klik ikon install di sebelah kanan address
                                    bar. (Aktif penuh di `localhost` atau
                                    domain ber-HTTPS).
                                </p>
                            </div>
                        </div>

                        <button
                            type="button"
                            onClick={() => setShowInstallHelp(false)}
                            className="mt-4 w-full rounded-xl bg-navy py-2.5 text-xs font-bold text-white hover:bg-navy-hover"
                        >
                            Mengerti
                        </button>
                    </div>
                </div>
            )}
        </div>
    );
}
