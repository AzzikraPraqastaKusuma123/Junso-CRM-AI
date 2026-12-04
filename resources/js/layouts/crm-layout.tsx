import { Link, router, usePage } from '@inertiajs/react';
import {
    Activity,
    Bell,
    Boxes,
    Calculator,
    ClipboardCheck,
    ClipboardList,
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
    StickyNote,
    Users,
    X,
} from 'lucide-react';
import { useEffect, useState } from 'react';
import {
    OwnerQuickNoteModal,
    PinnedNotesBanner,
    RolePersonAvatar,
} from '@/components/owner-note-widgets';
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
    const [mobileSearchOpen, setMobileSearchOpen] = useState(false);
    const [quickSheetOpen, setQuickSheetOpen] = useState(false);
    const [quickNoteModalOpen, setQuickNoteModalOpen] = useState(false);
    const [notifOpen, setNotifOpen] = useState(false);
    const [dismissedFlashKey, setDismissedFlashKey] = useState<string | null>(
        null,
    );
    const [searchTerm, setSearchTerm] = useState('');
    const [installPrompt, setInstallPrompt] =
        useState<InstallPromptEvent | null>(null);
    const [showInstallHelp, setShowInstallHelp] = useState(false);
    const [isStandalone, setIsStandalone] = useState(false);
    const [isOnline, setIsOnline] = useState(
        typeof window === 'undefined' ? true : window.navigator.onLine,
    );
    const [swWaitingReg, setSwWaitingReg] =
        useState<ServiceWorkerRegistration | null>(null);
    const [isLoopbackIp, setIsLoopbackIp] = useState(false);
    const [localhostUrl, setLocalhostUrl] = useState<string | null>(null);

    const user = props.auth.user;
    const role = user?.role ?? 'karyawan';
    const homePath = user?.home_path ?? '/karyawan';

    useEffect(() => {
        if (!props.flash.error && !props.flash.success) {
            setDismissedFlashKey(null);
        }
    }, [props.flash.error, props.flash.success]);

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
        setIsOnline(window.navigator.onLine);
        if (window.location.hostname === '127.0.0.1') {
            setIsLoopbackIp(true);
            const portPart = window.location.port
                ? `:${window.location.port}`
                : '';
            setLocalhostUrl(
                `${window.location.protocol}//localhost${portPart}${window.location.pathname}`,
            );
        }

        const onBeforeInstall = (e: Event) => {
            e.preventDefault();
            setInstallPrompt(e as InstallPromptEvent);
        };
        const onAppInstalled = () => {
            setIsStandalone(true);
            setInstallPrompt(null);
            setShowInstallHelp(false);
        };
        const onOnline = () => setIsOnline(true);
        const onOffline = () => setIsOnline(false);
        const onSwWaiting = (e: Event) => {
            const detail = (e as CustomEvent<ServiceWorkerRegistration>).detail;
            if (detail) {
                setSwWaitingReg(detail);
            }
        };

        window.addEventListener('beforeinstallprompt', onBeforeInstall);
        window.addEventListener('appinstalled', onAppInstalled);
        window.addEventListener('online', onOnline);
        window.addEventListener('offline', onOffline);
        window.addEventListener('junso:sw-waiting', onSwWaiting);
        return () => {
            window.removeEventListener('beforeinstallprompt', onBeforeInstall);
            window.removeEventListener('appinstalled', onAppInstalled);
            window.removeEventListener('online', onOnline);
            window.removeEventListener('offline', onOffline);
            window.removeEventListener('junso:sw-waiting', onSwWaiting);
        };
    }, []);

    const handleApplySwUpdate = () => {
        swWaitingReg?.waiting?.postMessage({ type: 'SKIP_WAITING' });
        window.location.reload();
    };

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
        if (role === 'administrator') {
            router.get('/sync-logs', { search: q });
            return;
        }
        if (/^(\+?62|08)[0-9\-\s]{5,}$/.test(q) || q.includes('@')) {
            router.get('/customers', { search: q });
            return;
        }
        if (q.toUpperCase().startsWith('JUNSO') && !q.includes('-202')) {
            router.get('/inventory', { search: q });
            return;
        }
        router.get('/orders', { search: q });
    };

    const { primaryItems, groupTitle, groupItems, mobileSlots } = (() => {
        if (role === 'administrator') {
            const adminPrimary: NavItem[] = [
                {
                    label: 'Beranda',
                    shortLabel: 'Beranda',
                    href: '/admin',
                    icon: LayoutGrid,
                },
                {
                    label: 'Toko Online',
                    shortLabel: 'Toko',
                    href: '/channels',
                    icon: Radio,
                    badge: props.navStats?.connectedChannels,
                },
            ];
            const adminGroup: NavItem[] = [
                {
                    label: 'Akun Tim',
                    shortLabel: 'Akun',
                    href: '/users',
                    icon: Users,
                    badge: props.navStats?.failedLogins24h,
                },
                {
                    label: 'Log Sinkron',
                    shortLabel: 'Log',
                    href: '/sync-logs',
                    icon: Activity,
                    badge: props.navStats?.failedSyncs24h,
                },
                {
                    label: 'Setelan API',
                    shortLabel: 'Setelan',
                    href: '/settings',
                    icon: Settings,
                },
                {
                    label: 'Profil',
                    shortLabel: 'Profil',
                    href: '/account/security',
                    icon: KeyRound,
                },
            ];

            return {
                primaryItems: adminPrimary,
                groupTitle: 'Sistem',
                groupItems: adminGroup,
                mobileSlots: [
                    adminPrimary[0],
                    adminPrimary[1],
                    adminGroup[0],
                    adminGroup[2],
                ],
            };
        }

        if (role === 'owner') {
            const ownerPrimary: NavItem[] = [
                {
                    label: 'Beranda',
                    shortLabel: 'Beranda',
                    href: '/owner',
                    icon: LayoutGrid,
                },
                {
                    label: 'NOT',
                    shortLabel: 'NOT',
                    href: '/tasks',
                    icon: ClipboardCheck,
                    badge: props.navStats?.pendingTasks,
                },
            ];
            const ownerGroup: NavItem[] = [
                {
                    label: 'Pesanan',
                    shortLabel: 'Pesanan',
                    href: '/orders',
                    icon: ShoppingBag,
                    badge: props.navStats?.readyToShip,
                },
                {
                    label: 'Stok Gudang',
                    shortLabel: 'Stok',
                    href: '/inventory',
                    icon: Boxes,
                    badge: props.navStats?.lowStock,
                },
                {
                    label: 'Gudang',
                    shortLabel: 'Gudang',
                    href: '/warehouse',
                    icon: ClipboardList,
                },
                {
                    label: 'Keuangan',
                    shortLabel: 'Profit',
                    href: '/finance',
                    icon: Calculator,
                },
                {
                    label: 'Pelanggan',
                    shortLabel: 'Pembeli',
                    href: '/customers',
                    icon: Users,
                },
                {
                    label: 'Audit Login',
                    shortLabel: 'Audit',
                    href: '/owner/audit',
                    icon: ShieldCheck,
                },
                {
                    label: 'Profil',
                    shortLabel: 'Profil',
                    href: '/account/security',
                    icon: KeyRound,
                },
            ];

            return {
                primaryItems: ownerPrimary,
                groupTitle: 'Toko',
                groupItems: ownerGroup,
                mobileSlots: [
                    ownerPrimary[0],
                    ownerPrimary[1],
                    ownerGroup[0],
                    ownerGroup[2],
                ],
            };
        }

        const staffPrimary: NavItem[] = [
            {
                label: 'Beranda',
                shortLabel: 'Beranda',
                href: '/karyawan',
                icon: LayoutGrid,
            },
            {
                label: 'NOT',
                shortLabel: 'NOT',
                href: '/tasks',
                icon: ClipboardCheck,
                badge: props.navStats?.pendingTasks,
            },
        ];
        const staffGroup: NavItem[] = [
            {
                label: 'Pesanan',
                shortLabel: 'Pesanan',
                href: '/orders',
                icon: ShoppingBag,
                badge: props.navStats?.readyToShip,
            },
            {
                label: 'Stok Gudang',
                shortLabel: 'Stok',
                href: '/inventory',
                icon: Boxes,
                badge: props.navStats?.lowStock,
            },
            {
                label: 'Gudang',
                shortLabel: 'Gudang',
                href: '/warehouse',
                icon: ClipboardList,
            },
            {
                label: 'Pelanggan',
                shortLabel: 'Pembeli',
                href: '/customers',
                icon: Users,
            },
            {
                label: 'Profil',
                shortLabel: 'Profil',
                href: '/account/security',
                icon: KeyRound,
            },
        ];

        return {
            primaryItems: staffPrimary,
            groupTitle: 'Kerja',
            groupItems: staffGroup,
            mobileSlots: [
                staffPrimary[0],
                staffPrimary[1],
                staffGroup[0],
                staffGroup[1],
            ],
        };
    })();

    const isActive = (href: string): boolean => {
        if (href === '/admin' || href === '/owner' || href === '/karyawan') {
            return url === href || url.startsWith(`${href}?`);
        }

        return url.startsWith(href);
    };

    const alertCount =
        role === 'administrator'
            ? (props.navStats?.failedSyncs24h ?? 0) +
              (props.navStats?.failedLogins24h ?? 0)
            : role === 'owner'
              ? (props.navStats?.pendingTasks ?? 0) +
                (props.navStats?.readyToShip ?? 0) +
                (props.navStats?.pendingVips ?? 0)
              : (props.navStats?.pendingTasks ?? 0) +
                (props.navStats?.readyToShip ?? 0) +
                (props.navStats?.lowStock ?? 0);

    const initials = (user?.name ?? 'User')
        .split(' ')
        .slice(0, 2)
        .map((part) => part[0]?.toUpperCase() ?? '')
        .join('');

    const avatarPreset =
        user?.avatar_preset ??
        (role === 'owner'
            ? 'owner_female'
            : role === 'administrator'
              ? 'admin_ops'
              : 'staff_casual');

    const renderNavItem = (item: NavItem, alertBadge: boolean) => {
        const Icon = item.icon;
        const active = isActive(item.href);

        return (
            <Link
                key={item.href}
                href={item.href}
                onClick={() => setMobileOpen(false)}
                aria-current={active ? 'page' : undefined}
                className={`group relative flex h-9 items-center justify-between rounded-lg px-3 text-[13px] transition-colors ${
                    active
                        ? 'bg-navy/[0.06] font-semibold text-navy'
                        : 'font-medium text-text-muted hover:bg-surface-muted hover:text-text-primary'
                }`}
            >
                {active && (
                    <span className="absolute top-2 bottom-2 -left-3 w-[3px] rounded-r-full bg-navy" />
                )}
                <span className="flex items-center gap-2.5">
                    <Icon
                        className={`h-[17px] w-[17px] shrink-0 ${
                            active
                                ? 'text-navy'
                                : 'text-text-muted/80 group-hover:text-text-primary'
                        }`}
                    />
                    {item.label}
                </span>
                {typeof item.badge === 'number' && item.badge > 0 && (
                    <span
                        className={`inline-flex h-5 min-w-5 items-center justify-center rounded-md px-1.5 text-[11px] font-semibold tabular-nums ${
                            alertBadge
                                ? 'bg-red-50 text-red-700 ring-1 ring-red-100'
                                : 'bg-surface-muted text-text-muted ring-1 ring-border-subtle'
                        }`}
                    >
                        {item.badge}
                    </span>
                )}
            </Link>
        );
    };

    const sidebarContent = (
        <div className="flex h-full flex-col bg-surface">
            <div className="flex h-14 shrink-0 items-center border-b border-border-subtle px-4">
                <Link
                    href={homePath}
                    onClick={() => setMobileOpen(false)}
                    className="flex items-center gap-2.5"
                >
                    <img
                        src="/icons/junso-app-icon.svg"
                        alt=""
                        className="h-8 w-8 rounded-lg"
                    />
                    <div className="leading-tight">
                        <span className="block text-[13px] font-bold tracking-[0.16em] text-navy">
                            JUNSO
                        </span>
                        <span className="block text-[11px] font-medium text-text-muted">
                            Omnichannel CRM
                        </span>
                    </div>
                </Link>
            </div>

            <div className="flex-1 space-y-5 overflow-y-auto px-3 py-4">
                <nav aria-label="Menu utama" className="space-y-0.5">
                    {primaryItems.map((item) => renderNavItem(item, false))}
                </nav>

                <div>
                    <p className="px-3 pb-1.5 text-[11px] font-semibold tracking-[0.08em] text-text-muted/80 uppercase">
                        {groupTitle}
                    </p>
                    <nav aria-label={groupTitle} className="space-y-0.5">
                        {groupItems.map((item) => renderNavItem(item, true))}
                    </nav>
                </div>
            </div>

            <div className="shrink-0 space-y-2 border-t border-border-subtle p-3">
                {role === 'owner' && (
                    <a
                        href="/reports/export?mode=monthly"
                        className="flex h-9 w-full items-center gap-2 rounded-lg px-3 text-[13px] font-medium text-text-muted transition-colors hover:bg-surface-muted hover:text-text-primary"
                    >
                        <Download className="h-4 w-4" />
                        Unduh Laporan Bulanan
                    </a>
                )}

                {role === 'karyawan' && (
                    <Link
                        href="/tasks"
                        onClick={() => setMobileOpen(false)}
                        className="flex h-9 w-full items-center justify-center gap-1.5 rounded-lg bg-navy px-3 text-[13px] font-semibold text-white transition-colors hover:bg-navy-hover"
                    >
                        <ClipboardCheck className="h-4 w-4" />
                        Buka NOT
                    </Link>
                )}

                {!isStandalone && (
                    <button
                        type="button"
                        onClick={handleInstallClick}
                        className="flex h-9 w-full items-center justify-between gap-2 rounded-lg px-3 text-[13px] font-medium text-text-muted transition-colors hover:bg-surface-muted hover:text-text-primary"
                    >
                        <span className="flex items-center gap-2">
                            <Smartphone className="h-4 w-4" />
                            Pasang sebagai Aplikasi
                        </span>
                        {installPrompt && (
                            <span className="rounded bg-indigo-50 px-1.5 py-0.5 text-[10px] font-bold text-navy">
                                Siap
                            </span>
                        )}
                    </button>
                )}

                <div className="flex items-center gap-2.5 rounded-lg border border-border-subtle p-2">
                    <Link
                        href="/account/security"
                        onClick={() => setMobileOpen(false)}
                        className="flex min-w-0 flex-1 items-center gap-2.5"
                        title="Profil saya"
                    >
                        <RolePersonAvatar
                            variant={role === 'owner' ? 'owner' : 'karyawan'}
                            avatarUrl={user?.avatar_url}
                            preset={avatarPreset}
                            size="sm"
                        />
                        <div className="min-w-0">
                            <p className="truncate text-[13px] font-semibold text-text-primary">
                                {user?.name ?? 'User'}
                            </p>
                            <p className="truncate text-[11px] text-text-muted">
                                {user?.role_label}
                            </p>
                        </div>
                    </Link>
                    <button
                        type="button"
                        onClick={() => router.post('/logout')}
                        title="Keluar"
                        aria-label="Keluar"
                        className="shrink-0 rounded-md p-1.5 text-text-muted transition-colors hover:bg-red-50 hover:text-red-700"
                    >
                        <LogOut className="h-4 w-4" />
                    </button>
                </div>
            </div>
        </div>
    );

    return (
        <div className="flex min-h-screen overflow-x-clip bg-surface-muted text-text-primary">
            <aside className="hidden w-64 shrink-0 border-r border-border-subtle bg-surface lg:block">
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
                <header className="sticky top-0 z-30 border-b border-border-subtle bg-surface/90 backdrop-blur-md">
                    <div className="flex h-14 items-center justify-between gap-2 px-3 sm:gap-3 sm:px-5 lg:px-6">
                    <div className="flex min-w-0 flex-1 items-center gap-2 sm:gap-3">
                        <button
                            type="button"
                            onClick={() => setMobileOpen(true)}
                            className="rounded-xl p-2 text-text-primary hover:bg-surface-muted lg:hidden"
                            aria-label="Buka menu"
                        >
                            <Menu className="h-5 w-5" />
                        </button>

                        <Link
                            href={homePath}
                            className="flex shrink-0 items-center gap-1.5 lg:hidden"
                        >
                            <img
                                src="/icons/junso-app-icon.svg"
                                alt="Junso"
                                className="h-7 w-7 shrink-0 rounded-lg"
                            />
                            <span className="text-[13px] font-bold tracking-[0.16em] text-navy">
                                JUNSO
                            </span>
                        </Link>

                        <form
                            onSubmit={handleSearchSubmit}
                            role="search"
                            className="relative hidden max-w-md flex-1 lg:block"
                        >
                            <Search className="pointer-events-none absolute top-1/2 left-3 h-4 w-4 -translate-y-1/2 text-text-muted" />
                            <input
                                type="search"
                                value={searchTerm}
                                onChange={(e) => setSearchTerm(e.target.value)}
                                aria-label="Cari"
                                placeholder={
                                    role === 'administrator'
                                        ? 'Cari catatan sinkronisasi toko'
                                        : 'Cari no. pesanan, pembeli, atau kode produk'
                                }
                                className="h-9 w-full rounded-lg border border-border-subtle bg-surface-muted/60 pr-3 pl-9 text-[13px] text-text-primary transition-colors placeholder:text-text-muted/80 focus:border-navy/40 focus:bg-surface"
                            />
                        </form>
                    </div>

                    <div className="relative flex shrink-0 items-center gap-1.5 sm:gap-2">
                        <button
                            type="button"
                            onClick={() => setMobileSearchOpen((prev) => !prev)}
                            className="rounded-lg p-2 text-text-muted transition-colors hover:bg-surface-muted hover:text-text-primary lg:hidden"
                            aria-label="Cari cepat"
                        >
                            <Search className="h-[18px] w-[18px]" />
                        </button>

                        {role === 'owner' && (
                            <button
                                type="button"
                                onClick={() => setQuickNoteModalOpen(true)}
                                className="inline-flex h-9 items-center gap-1.5 rounded-lg bg-navy px-3 text-[13px] font-semibold text-white shadow-xs transition-colors hover:bg-navy-hover"
                            >
                                <StickyNote className="h-4 w-4" />
                                <span>Buat Note</span>
                            </button>
                        )}

                        <button
                            type="button"
                            onClick={() => setNotifOpen((prev) => !prev)}
                            className="relative rounded-lg p-2 text-text-muted transition-colors hover:bg-surface-muted hover:text-text-primary"
                            aria-label={`Notifikasi${alertCount > 0 ? ` (${alertCount})` : ''}`}
                            aria-expanded={notifOpen}
                        >
                            <Bell className="h-[18px] w-[18px]" />
                            {alertCount > 0 && (
                                <span className="absolute top-0.5 right-0.5 flex h-4 min-w-4 items-center justify-center rounded-full bg-accent px-1 text-[10px] font-semibold text-white ring-2 ring-surface tabular-nums">
                                    {alertCount > 99 ? '99+' : alertCount}
                                </span>
                            )}
                        </button>

                        {notifOpen && (
                            <div className="fixed inset-x-3 top-[4.25rem] z-50 rounded-xl border border-border-subtle bg-surface p-2 shadow-xl sm:absolute sm:inset-x-auto sm:top-12 sm:right-0 sm:w-80">
                                <div className="mb-1 flex items-center justify-between px-2 py-1.5">
                                    <p className="text-[13px] font-semibold text-text-primary">
                                        Notifikasi
                                    </p>
                                    <button
                                        type="button"
                                        onClick={() => setNotifOpen(false)}
                                        className="rounded-md px-1.5 py-0.5 text-xs text-text-muted hover:bg-surface-muted hover:text-text-primary"
                                    >
                                        Tutup
                                    </button>
                                </div>
                                <div className="space-y-1.5 text-xs">
                                    {role === 'administrator' ? (
                                        <>
                                            <Link
                                                href="/sync-logs?status=failed"
                                                onClick={() =>
                                                    setNotifOpen(false)
                                                }
                                                className="flex items-center justify-between rounded-lg px-2.5 py-2 text-[13px] text-text-primary transition-colors hover:bg-surface-muted"
                                            >
                                                <span>
                                                    Sync gagal (24 jam)
                                                </span>
                                                <span className="tabular-nums font-bold text-rose-600">
                                                    {props.navStats
                                                        ?.failedSyncs24h ?? 0}
                                                </span>
                                            </Link>
                                            <Link
                                                href="/users"
                                                onClick={() =>
                                                    setNotifOpen(false)
                                                }
                                                className="flex items-center justify-between rounded-lg px-2.5 py-2 text-[13px] text-text-primary transition-colors hover:bg-surface-muted"
                                            >
                                                <span>
                                                    Login gagal / terblokir
                                                </span>
                                                <span className="tabular-nums font-bold text-amber-600">
                                                    {props.navStats
                                                        ?.failedLogins24h ?? 0}
                                                </span>
                                            </Link>
                                        </>
                                    ) : (
                                        <>
                                            <Link
                                                href="/tasks"
                                                onClick={() =>
                                                    setNotifOpen(false)
                                                }
                                                className="flex items-center justify-between rounded-lg px-2.5 py-2 text-[13px] text-text-primary transition-colors hover:bg-surface-muted"
                                            >
                                                <span>
                                                    Pesan masuk
                                                </span>
                                                <span className="tabular-nums font-bold text-navy">
                                                    {props.navStats
                                                        ?.pendingTasks ?? 0}
                                                </span>
                                            </Link>
                                            <Link
                                                href="/orders?status=ready_to_ship"
                                                onClick={() =>
                                                    setNotifOpen(false)
                                                }
                                                className="flex items-center justify-between rounded-lg px-2.5 py-2 text-[13px] text-text-primary transition-colors hover:bg-surface-muted"
                                            >
                                                <span>Pesanan siap kirim</span>
                                                <span className="tabular-nums font-bold text-navy">
                                                    {props.navStats
                                                        ?.readyToShip ?? 0}
                                                </span>
                                            </Link>
                                            <Link
                                                href="/inventory?filter=low_stock"
                                                onClick={() =>
                                                    setNotifOpen(false)
                                                }
                                                className="flex items-center justify-between rounded-lg px-2.5 py-2 text-[13px] text-text-primary transition-colors hover:bg-surface-muted"
                                            >
                                                <span>SKU di batas buffer</span>
                                                <span className="tabular-nums font-bold text-rose-600">
                                                    {props.navStats?.lowStock ??
                                                        0}
                                                </span>
                                            </Link>
                                        </>
                                    )}
                                </div>
                            </div>
                        )}

                        <Link
                            href="/account/security"
                            title="Profil saya"
                            className="flex items-center gap-2 rounded-lg p-1 transition-colors hover:bg-surface-muted lg:hidden"
                        >
                            <RolePersonAvatar
                                variant={role === 'owner' ? 'owner' : 'karyawan'}
                                avatarUrl={user?.avatar_url}
                                preset={avatarPreset}
                                size="sm"
                            />
                        </Link>
                        <span className="hidden items-center rounded-md border border-border-subtle bg-surface-muted/60 px-2 py-1 text-[11px] font-medium text-text-muted lg:inline-flex">
                            {user?.role_label}
                        </span>
                    </div>
                    </div>

                    {mobileSearchOpen && (
                        <form
                            onSubmit={(e) => {
                                setMobileSearchOpen(false);
                                handleSearchSubmit(e);
                            }}
                            className="border-t border-border-subtle px-3 py-2.5 lg:hidden"
                        >
                            <div className="relative flex items-center gap-2">
                                <div className="relative flex-1">
                                    <input
                                        type="search"
                                        autoFocus
                                        value={searchTerm}
                                        onChange={(e) =>
                                            setSearchTerm(e.target.value)
                                        }
                                        placeholder={
                                            role === 'administrator'
                                                ? 'Cari catatan sinkronisasi...'
                                                : 'Cari no. pesanan, pembeli, atau SKU...'
                                        }
                                        className="w-full rounded-xl border border-border-subtle bg-surface-muted/80 py-2 pr-9 pl-3.5 text-xs font-medium text-text-primary placeholder:text-text-muted focus:border-navy focus:bg-surface focus:outline-none"
                                    />
                                    <button
                                        type="submit"
                                        aria-label="Cari sekarang"
                                        className="absolute top-1/2 right-2.5 -translate-y-1/2 text-navy"
                                    >
                                        <Search className="h-4 w-4" />
                                    </button>
                                </div>
                                <button
                                    type="button"
                                    onClick={() => setMobileSearchOpen(false)}
                                    className="rounded-xl border border-border-subtle px-2.5 py-2 text-xs font-semibold text-text-muted"
                                >
                                    Tutup
                                </button>
                            </div>
                        </form>
                    )}
                </header>

                {(() => {
                    const flashText = props.flash.error ?? props.flash.success;
                    const flashKind = props.flash.error ? 'error' : 'success';
                    const flashKey = flashText
                        ? `${flashKind}:${flashText}`
                        : null;

                    if (!flashText || flashKey === dismissedFlashKey) {
                        return null;
                    }

                    return (
                        <div className="fixed inset-x-3 bottom-20 z-50 sm:inset-x-auto sm:top-20 sm:right-6 sm:bottom-auto sm:w-full sm:max-w-md">
                            <div
                                role="status"
                                className={`flex items-start justify-between gap-3 rounded-xl border px-4 py-3 text-[13px] font-medium shadow-xl backdrop-blur-md ${
                                    flashKind === 'error'
                                        ? 'border-rose-200 bg-rose-50/95 text-rose-900'
                                        : 'border-emerald-200 bg-emerald-50/95 text-emerald-900'
                                }`}
                            >
                                <span className="leading-relaxed">
                                    {flashText}
                                </span>
                                <button
                                    type="button"
                                    onClick={() =>
                                        setDismissedFlashKey(flashKey)
                                    }
                                    aria-label="Tutup pemberitahuan"
                                    className="shrink-0 rounded-lg p-1 opacity-70 hover:bg-black/5 hover:opacity-100"
                                >
                                    <X className="h-3.5 w-3.5" />
                                </button>
                            </div>
                        </div>
                    );
                })()}

                <main className="mx-auto w-full max-w-[1440px] flex-1 p-3 pb-22 sm:p-5 sm:pb-24 lg:px-8 lg:py-6 lg:pb-10">
                    {!isOnline && (
                        <div
                            role="alert"
                            className="mb-3 flex flex-wrap items-center justify-between gap-2 rounded-xl border border-amber-300 bg-amber-50 px-3.5 py-2.5 text-xs font-semibold text-amber-950"
                        >
                            <span>
                                Perangkat sedang offline. Data terbaru akan
                                otomatis dimuat ulang setelah koneksi kembali.
                            </span>
                            <button
                                type="button"
                                onClick={() => window.location.reload()}
                                className="rounded-lg bg-amber-600 px-2.5 py-1 text-[11px] font-bold text-white hover:bg-amber-700"
                            >
                                Muat Ulang
                            </button>
                        </div>
                    )}
                    {swWaitingReg && (
                        <div
                            role="status"
                            className="mb-3 flex flex-wrap items-center justify-between gap-2 rounded-xl border border-indigo-200 bg-indigo-50 px-3.5 py-2.5 text-xs font-semibold text-navy"
                        >
                            <span>
                                Pembaruan aplikasi Junso CRM tersedia. Muat
                                ulang agar tampilan terbaru aktif.
                            </span>
                            <button
                                type="button"
                                onClick={handleApplySwUpdate}
                                className="inline-flex items-center gap-1 rounded-lg bg-navy px-2.5 py-1 text-[11px] font-bold text-white hover:bg-navy-hover"
                            >
                                <RefreshCw className="h-3 w-3" />
                                Perbarui Sekarang
                            </button>
                        </div>
                    )}
                    <PinnedNotesBanner
                        role={role}
                        pinnedNotes={props.pinnedNotes ?? []}
                        currentUrl={url}
                        onOpenQuickNote={
                            role === 'owner'
                                ? () => setQuickNoteModalOpen(true)
                                : undefined
                        }
                    />
                    {children}
                </main>
            </div>

            {/* Mobile Floating Bottom Navigation Bar disesuaikan per Role */}
            <nav
                aria-label="Navigasi Mobile"
                className="pb-safe fixed inset-x-0 bottom-0 z-40 grid grid-cols-5 items-end border-t border-border-subtle bg-surface/95 px-2 pt-1.5 shadow-[0_-6px_24px_rgba(23,26,47,0.08)] backdrop-blur-md lg:hidden"
            >
                {mobileSlots.slice(0, 2).map((item) => {
                    const Icon = item.icon;
                    const active = isActive(item.href);

                    return (
                        <Link
                            key={item.href}
                            href={item.href}
                            className={`relative flex flex-col items-center justify-center gap-1 py-1.5 text-[11px] font-semibold transition-colors ${
                                active
                                    ? 'text-navy'
                                    : 'text-text-muted hover:text-text-primary'
                            }`}
                        >
                            <div className="relative">
                                <Icon className="h-5 w-5" />
                                {typeof item.badge === 'number' &&
                                    item.badge > 0 && (
                                        <span className="tabular-nums absolute -top-1.5 -right-2.5 flex h-4 min-w-4 items-center justify-center rounded-full bg-accent px-1 text-[10px] font-bold text-white">
                                            {item.badge}
                                        </span>
                                    )}
                            </div>
                            <span>{item.shortLabel}</span>
                        </Link>
                    );
                })}

                <div className="flex flex-col items-center justify-center">
                    <button
                        type="button"
                        onClick={() => setQuickSheetOpen(true)}
                        aria-label="Aksi Cepat"
                        className={`-mt-6 mb-1.5 flex h-12 w-12 items-center justify-center rounded-full text-white ring-4 ring-surface shadow-lg transition-transform active:scale-95 bg-navy hover:bg-navy-hover`}
                    >
                        <Plus className="h-6 w-6" />
                    </button>
                </div>

                {mobileSlots.slice(2, 4).map((item) => {
                    const Icon = item.icon;
                    const active = isActive(item.href);

                    return (
                        <Link
                            key={item.href}
                            href={item.href}
                            className={`relative flex flex-col items-center justify-center gap-1 py-1.5 text-[11px] font-semibold transition-colors ${
                                active
                                    ? 'text-navy'
                                    : 'text-text-muted hover:text-text-primary'
                            }`}
                        >
                            <div className="relative">
                                <Icon className="h-5 w-5" />
                                {typeof item.badge === 'number' &&
                                    item.badge > 0 && (
                                        <span className="tabular-nums absolute -top-1.5 -right-2.5 flex h-4 min-w-4 items-center justify-center rounded-full bg-rose-500 px-1 text-[10px] font-bold text-white">
                                            {item.badge}
                                        </span>
                                    )}
                            </div>
                            <span>{item.shortLabel}</span>
                        </Link>
                    );
                })}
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
                                Menu Cepat ({user?.role_label})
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
                            {role === 'administrator' ? (
                                <>
                                    <Link
                                        href="/users"
                                        onClick={() => setQuickSheetOpen(false)}
                                        className="flex items-center gap-2 rounded-lg bg-navy px-3.5 py-3 text-white"
                                    >
                                        <Users className="h-4 w-4 shrink-0" />
                                        Kelola Akun User
                                    </Link>
                                    <Link
                                        href="/settings"
                                        onClick={() => setQuickSheetOpen(false)}
                                        className="flex items-center gap-2 rounded-lg border border-border-subtle bg-surface px-3.5 py-3 text-text-primary hover:bg-surface-muted"
                                    >
                                        <Settings className="h-4 w-4 shrink-0 text-navy" />
                                        Pengaturan API
                                    </Link>
                                    <Link
                                        href="/channels"
                                        onClick={() => setQuickSheetOpen(false)}
                                        className="flex items-center gap-2 rounded-lg border border-border-subtle bg-surface px-3.5 py-3 text-text-primary hover:bg-surface-muted"
                                    >
                                        <Radio className="h-4 w-4 shrink-0 text-navy" />
                                        Kanal Jualan
                                    </Link>
                                    <Link
                                        href="/sync-logs"
                                        onClick={() => setQuickSheetOpen(false)}
                                        className="flex items-center gap-2 rounded-lg border border-border-subtle bg-surface px-3.5 py-3 text-text-primary hover:bg-surface-muted"
                                    >
                                        <Activity className="h-4 w-4 shrink-0 text-navy" />
                                        Log Sinkronisasi
                                    </Link>
                                </>
                            ) : role === 'owner' ? (
                                <>
                                    <button
                                        type="button"
                                        onClick={() => {
                                            setQuickSheetOpen(false);
                                            setQuickNoteModalOpen(true);
                                        }}
                                        className="flex items-center gap-2 rounded-lg bg-navy px-3.5 py-3 text-white"
                                    >
                                        <StickyNote className="h-4 w-4 shrink-0" />
                                        Buat Note
                                    </button>
                                    <button
                                        type="button"
                                        onClick={() => {
                                            setQuickSheetOpen(false);
                                            router.post('/orders/sync-all');
                                        }}
                                        className="flex items-center gap-2 rounded-lg border border-border-subtle bg-surface px-3.5 py-3 text-text-primary hover:bg-surface-muted"
                                    >
                                        <RefreshCw className="h-4 w-4 shrink-0 text-navy" />
                                        Sync Order
                                    </button>
                                    <a
                                        href="/reports/export?mode=daily"
                                        onClick={() =>
                                            setQuickSheetOpen(false)
                                        }
                                        className="flex items-center gap-2 rounded-lg border border-border-subtle bg-surface px-3.5 py-3 text-text-primary hover:bg-surface-muted"
                                    >
                                        <FileSpreadsheet className="h-4 w-4 shrink-0 text-emerald-600" />
                                        CSV Harian
                                    </a>
                                    <a
                                        href="/reports/export?mode=monthly"
                                        onClick={() =>
                                            setQuickSheetOpen(false)
                                        }
                                        className="flex items-center gap-2 rounded-lg border border-border-subtle bg-surface px-3.5 py-3 text-text-primary hover:bg-surface-muted"
                                    >
                                        <FileSpreadsheet className="h-4 w-4 shrink-0 text-accent" />
                                        CSV Bulanan
                                    </a>
                                    <a
                                        href="/reports/export?mode=yearly"
                                        onClick={() =>
                                            setQuickSheetOpen(false)
                                        }
                                        className="flex items-center gap-2 rounded-lg border border-border-subtle bg-surface px-3.5 py-3 text-text-primary hover:bg-surface-muted"
                                    >
                                        <Download className="h-4 w-4 shrink-0 text-navy" />
                                        CSV Tahunan
                                    </a>
                                    <Link
                                        href="/owner/audit"
                                        onClick={() => setQuickSheetOpen(false)}
                                        className="flex items-center gap-2 rounded-lg border border-border-subtle bg-surface px-3.5 py-3 text-text-primary hover:bg-surface-muted"
                                    >
                                        <ShieldCheck className="h-4 w-4 shrink-0 text-navy" />
                                        Audit Login
                                    </Link>
                                </>
                            ) : (
                                <>
                                    <Link
                                        href="/tasks"
                                        onClick={() => setQuickSheetOpen(false)}
                                        className="flex items-center gap-2 rounded-lg bg-navy px-3.5 py-3 text-white"
                                    >
                                        <ClipboardCheck className="h-4 w-4 shrink-0" />
                                        Catatan Tim
                                    </Link>
                                    <button
                                        type="button"
                                        onClick={() => {
                                            setQuickSheetOpen(false);
                                            router.post('/orders/sync-all');
                                        }}
                                        className="flex items-center gap-2 rounded-lg border border-border-subtle bg-surface px-3.5 py-3 text-text-primary hover:bg-surface-muted"
                                    >
                                        <RefreshCw className="h-4 w-4 shrink-0 text-navy" />
                                        Sinkron Order
                                    </button>
                                    <Link
                                        href="/orders?status=ready_to_ship"
                                        onClick={() => setQuickSheetOpen(false)}
                                        className="flex items-center gap-2 rounded-lg border border-border-subtle bg-surface px-3.5 py-3 text-text-primary hover:bg-surface-muted"
                                    >
                                        <ShoppingBag className="h-4 w-4 shrink-0 text-navy" />
                                        Packing Siap Kirim
                                    </Link>
                                    <Link
                                        href="/inventory"
                                        onClick={() => setQuickSheetOpen(false)}
                                        className="flex items-center gap-2 rounded-lg border border-border-subtle bg-surface px-3.5 py-3 text-text-primary hover:bg-surface-muted"
                                    >
                                        <Boxes className="h-4 w-4 shrink-0 text-navy" />
                                        Cek Stok Gudang
                                    </Link>
                                </>
                            )}

                            <Link
                                href="/account/security"
                                onClick={() => setQuickSheetOpen(false)}
                                className="flex items-center gap-2 rounded-lg border border-border-subtle bg-surface px-3.5 py-3 text-text-primary hover:bg-surface-muted"
                            >
                                <KeyRound className="h-4 w-4 shrink-0 text-navy" />
                                Profil Akun
                            </Link>
                            <button
                                type="button"
                                onClick={() => {
                                    setQuickSheetOpen(false);
                                    handleInstallClick();
                                }}
                                className="flex items-center gap-2 rounded-lg border border-border-subtle bg-surface px-3.5 py-3 text-navy hover:bg-surface-muted"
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
                    <div className="max-h-[90dvh] w-full max-w-md overflow-y-auto rounded-2xl border border-border-subtle bg-surface p-5 shadow-xl sm:p-6">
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

                        <div className="mt-4 space-y-2 rounded-xl border border-indigo-200 bg-indigo-50/60 p-3.5 text-xs text-text-primary">
                            <p className="font-bold text-navy">
                                Fungsi dan Manfaat Aplikasi:
                            </p>
                            <ul className="list-disc space-y-1 pl-4 text-text-muted">
                                <li>
                                    Buka Junso CRM langsung dari layar utama
                                    layar penuh tanpa address bar browser.
                                </li>
                                <li>
                                    Pintasan cepat (klik kanan / tekan lama
                                    ikon) langsung ke Dashboard, Order, Stok, dan
                                    Tugas Tim.
                                </li>
                                <li>
                                    Aset antarmuka tersimpan di cache lokal
                                    sehingga lebih ringan dan punya halaman
                                    siaga saat koneksi melemah.
                                </li>
                            </ul>
                        </div>

                        {isLoopbackIp && localhostUrl && !installPrompt && (
                            <div className="mt-3 flex flex-wrap items-center justify-between gap-2 rounded-xl border border-amber-200 bg-amber-50 p-3 text-xs text-amber-950">
                                <span>
                                    Anda membuka via{' '}
                                    <code className="font-mono font-bold">
                                        127.0.0.1
                                    </code>
                                    . Agar tombol pasang 1-klik aktif penuh di
                                    browser lokal, buka lewat{' '}
                                    <code className="font-mono font-bold">
                                        localhost
                                    </code>
                                    .
                                </span>
                                <a
                                    href={localhostUrl}
                                    className="rounded-lg bg-navy px-3 py-1.5 text-[11px] font-bold text-white hover:bg-navy-hover"
                                >
                                    Buka lewat localhost
                                </a>
                            </div>
                        )}

                        <div className="mt-3 space-y-3 rounded-xl bg-surface-muted p-4 text-xs text-text-primary">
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
                                    bar. (Aktif penuh di{' '}
                                    <code className="rounded bg-surface px-1 py-0.5 font-mono text-[11px] font-semibold text-navy">
                                        localhost
                                    </code>{' '}
                                    atau domain ber-HTTPS).
                                </p>
                            </div>
                        </div>

                        <div className="mt-4 flex flex-col gap-2 sm:flex-row">
                            {installPrompt && (
                                <button
                                    type="button"
                                    onClick={handleInstallClick}
                                    className="inline-flex flex-1 items-center justify-center gap-1.5 rounded-xl bg-emerald-600 py-2.5 text-xs font-bold text-white hover:bg-emerald-700"
                                >
                                    <Download className="h-3.5 w-3.5" />
                                    Pasang Sekarang (1 Klik)
                                </button>
                            )}
                            <button
                                type="button"
                                onClick={() => setShowInstallHelp(false)}
                                className="flex-1 rounded-xl bg-navy py-2.5 text-xs font-bold text-white hover:bg-navy-hover"
                            >
                                Mengerti
                            </button>
                        </div>
                    </div>
                </div>
            )}

            {role === 'owner' && (
                <OwnerQuickNoteModal
                    open={quickNoteModalOpen}
                    onClose={() => setQuickNoteModalOpen(false)}
                    currentUrl={url}
                    assignees={props.quickTaskAssignees ?? []}
                />
            )}
        </div>
    );
}
