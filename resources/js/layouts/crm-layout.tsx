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
                    label: 'Profil & Sandi',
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
                    label: 'PO & Opname',
                    shortLabel: 'Gudang',
                    href: '/warehouse',
                    icon: ClipboardList,
                },
                {
                    label: 'Keuangan ERP',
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
                    label: 'Profil & Sandi',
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
                label: 'PO & Opname',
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
                label: 'Kata Sandi',
                shortLabel: 'Sandi',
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

    const activePillColor =
        role === 'karyawan'
            ? 'bg-teal-700 text-white'
            : role === 'administrator'
              ? 'bg-slate-800 text-white'
              : 'bg-navy text-white';

    const sidebarLinkClass = (active: boolean): string =>
        `flex items-center justify-between rounded-xl px-3.5 py-2.5 text-[13px] font-semibold transition-all ${
            active
                ? activePillColor
                : 'text-text-muted hover:bg-surface-muted hover:text-text-primary'
        }`;

    const rolePillClass =
        role === 'administrator'
            ? 'text-slate-700'
            : role === 'karyawan'
              ? 'text-teal-700'
              : 'text-navy';

    const sidebarContent = (
        <div className="flex h-full flex-col justify-between bg-surface p-4">
            <div className="space-y-5 overflow-y-auto pr-0.5">
                <div className="flex items-center justify-between px-2 pt-1">
                    <Link
                        href={homePath}
                        onClick={() => setMobileOpen(false)}
                        className="flex items-center gap-2.5"
                    >
                        <img
                            src="/icons/junso-app-icon.svg"
                            alt="Junso CRM"
                            className="h-8 w-8 rounded-xl shadow-xs"
                        />
                        <div>
                            <span className="block text-base font-extrabold tracking-tight text-text-primary">
                                JUNSO<span className="text-navy">CRM</span>
                            </span>
                            <span
                                className={`block text-[10px] font-bold uppercase ${rolePillClass}`}
                            >
                                Ruang {user?.role_label}
                            </span>
                        </div>
                    </Link>
                </div>

                <nav className="space-y-1">
                    {primaryItems.map((item) => {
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
                        {groupTitle}
                    </p>
                    <nav className="space-y-1">
                        {groupItems.map((item) => {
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
                {role === 'owner' && (
                    <a
                        href="/reports/export?mode=monthly"
                        className="flex w-full items-center justify-center gap-1.5 rounded-xl border border-indigo-200 bg-indigo-50/60 px-3 py-2 text-xs font-bold text-navy hover:bg-indigo-100/60"
                    >
                        <Download className="h-3.5 w-3.5" />
                        Unduh CSV Bulanan
                    </a>
                )}

                {role === 'administrator' && (
                    <Link
                        href="/settings"
                        onClick={() => setMobileOpen(false)}
                        className="flex w-full items-center justify-center gap-1.5 rounded-xl border border-border-subtle bg-surface-muted/70 px-3 py-2 text-xs font-bold text-text-primary hover:border-slate-400"
                    >
                        <Settings className="h-3.5 w-3.5" />
                        Setelan API
                    </Link>
                )}

                {role === 'karyawan' && (
                    <Link
                        href="/tasks"
                        onClick={() => setMobileOpen(false)}
                        className="flex w-full items-center justify-center gap-1.5 rounded-xl bg-teal-700 px-3 py-2 text-xs font-bold text-white hover:bg-teal-800"
                    >
                        <ClipboardCheck className="h-3.5 w-3.5" />
                        Buka NOT
                    </Link>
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
        <div className="flex min-h-screen overflow-x-clip bg-surface-muted text-text-primary">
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
                <header className="sticky top-0 z-30 border-b border-border-subtle bg-surface/95 backdrop-blur-md">
                    <div className="flex h-16 items-center justify-between gap-2 px-3 sm:gap-3 sm:px-4 lg:px-8">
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
                            <span className="text-sm font-extrabold text-text-primary">
                                JUNSO
                                <span className="hidden text-navy sm:inline">
                                    CRM
                                </span>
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
                                placeholder={
                                    role === 'administrator'
                                        ? 'Cari catatan sinkronisasi toko...'
                                        : 'Cari no. pesanan, nama pembeli, atau kode produk...'
                                }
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

                    <div className="relative flex shrink-0 items-center gap-1.5 sm:gap-3">
                        <button
                            type="button"
                            onClick={() => setMobileSearchOpen((prev) => !prev)}
                            className="rounded-xl border border-border-subtle bg-surface p-2 text-text-primary transition-colors hover:bg-surface-muted lg:hidden"
                            aria-label="Cari cepat"
                        >
                            <Search className="h-4 w-4" />
                        </button>

                        {role === 'owner' && (
                            <button
                                type="button"
                                onClick={() => setQuickNoteModalOpen(true)}
                                className="inline-flex items-center gap-1 rounded-xl bg-navy px-2.5 py-1.5 text-[11px] font-bold text-white transition-colors hover:bg-navy-hover sm:gap-1.5 sm:px-3 sm:text-xs"
                            >
                                <StickyNote className="h-3.5 w-3.5" />
                                <span>Buat Note</span>
                            </button>
                        )}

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
                            <div className="fixed inset-x-3 top-[4.25rem] z-50 rounded-2xl border border-border-subtle bg-surface p-3 shadow-xl sm:absolute sm:inset-x-auto sm:top-12 sm:right-0 sm:w-80">
                                <div className="mb-2 flex items-center justify-between px-1">
                                    <p className="text-xs font-bold text-text-primary">
                                        Notifikasi ({user?.role_label})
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
                                    {role === 'administrator' ? (
                                        <>
                                            <Link
                                                href="/sync-logs?status=failed"
                                                onClick={() =>
                                                    setNotifOpen(false)
                                                }
                                                className="flex items-center justify-between rounded-xl bg-surface-muted/70 px-3 py-2 hover:bg-navy/10"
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
                                                className="flex items-center justify-between rounded-xl bg-surface-muted/70 px-3 py-2 hover:bg-navy/10"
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
                                                className="flex items-center justify-between rounded-xl bg-surface-muted/70 px-3 py-2 hover:bg-navy/10"
                                            >
                                                <span>
                                                    Chat &amp; tugas masuk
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
                                                className="flex items-center justify-between rounded-xl bg-surface-muted/70 px-3 py-2 hover:bg-navy/10"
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
                                                className="flex items-center justify-between rounded-xl bg-surface-muted/70 px-3 py-2 hover:bg-navy/10"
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
                            title="Edit Profil & Kata Sandi"
                            className="flex items-center gap-2.5 rounded-xl border border-transparent p-1 pr-2 transition-colors hover:border-border-subtle hover:bg-surface-muted/60"
                        >
                            <RolePersonAvatar
                                variant={role === 'owner' ? 'owner' : 'karyawan'}
                                avatarUrl={user?.avatar_url}
                                preset={
                                    user?.avatar_preset ??
                                    (role === 'owner'
                                        ? 'owner_female'
                                        : role === 'administrator'
                                          ? 'admin_ops'
                                          : 'staff_casual')
                                }
                                size="sm"
                            />
                            <div className="hidden text-left sm:block">
                                <p className="text-xs font-bold leading-none text-text-primary">
                                    {user?.name ?? 'User'}
                                </p>
                                <p
                                    className={`mt-0.5 text-[10px] font-bold uppercase ${rolePillClass}`}
                                >
                                    {user?.role_label}
                                </p>
                            </div>
                        </Link>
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
                                className={`flex items-start justify-between gap-3 rounded-2xl border px-4 py-3 text-xs font-medium shadow-xl backdrop-blur-md ${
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

                <main className="mx-auto w-full max-w-[1440px] flex-1 p-3 pb-24 sm:p-4 sm:pb-28 lg:p-7 lg:pb-10">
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
                            className={`relative flex flex-col items-center justify-center gap-1 py-1.5 text-[10px] font-semibold transition-colors ${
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

                <div className="flex flex-col items-center justify-center">
                    <button
                        type="button"
                        onClick={() => setQuickSheetOpen(true)}
                        aria-label="Aksi Cepat"
                        className={`-mt-6 mb-1.5 flex h-12 w-12 items-center justify-center rounded-full text-white ring-4 ring-surface shadow-lg transition-transform active:scale-95 ${
                            role === 'karyawan'
                                ? 'bg-teal-700'
                                : role === 'administrator'
                                  ? 'bg-slate-800'
                                  : 'bg-gradient-to-br from-[#5B4CE4] to-[#4334C8]'
                        }`}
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
                            className={`relative flex flex-col items-center justify-center gap-1 py-1.5 text-[10px] font-semibold transition-colors ${
                                active
                                    ? 'text-navy'
                                    : 'text-text-muted hover:text-text-primary'
                            }`}
                        >
                            <div className="relative">
                                <Icon className="h-5 w-5" />
                                {typeof item.badge === 'number' &&
                                    item.badge > 0 && (
                                        <span className="tabular-nums absolute -top-1.5 -right-2.5 flex h-4 min-w-4 items-center justify-center rounded-full bg-rose-500 px-1 text-[9px] font-bold text-white">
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
                                        className="flex items-center gap-2 rounded-xl bg-slate-800 px-3.5 py-3 text-white"
                                    >
                                        <Users className="h-4 w-4 shrink-0" />
                                        Kelola Akun User
                                    </Link>
                                    <Link
                                        href="/settings"
                                        onClick={() => setQuickSheetOpen(false)}
                                        className="flex items-center gap-2 rounded-xl border border-border-subtle bg-surface-muted/70 px-3.5 py-3 text-text-primary"
                                    >
                                        <Settings className="h-4 w-4 shrink-0 text-navy" />
                                        API &amp; Webhook
                                    </Link>
                                    <Link
                                        href="/channels"
                                        onClick={() => setQuickSheetOpen(false)}
                                        className="flex items-center gap-2 rounded-xl border border-border-subtle bg-surface-muted/70 px-3.5 py-3 text-text-primary"
                                    >
                                        <Radio className="h-4 w-4 shrink-0 text-navy" />
                                        Kanal Jualan
                                    </Link>
                                    <Link
                                        href="/sync-logs"
                                        onClick={() => setQuickSheetOpen(false)}
                                        className="flex items-center gap-2 rounded-xl border border-border-subtle bg-surface-muted/70 px-3.5 py-3 text-text-primary"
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
                                        className="flex items-center gap-2 rounded-xl bg-navy px-3.5 py-3 text-white"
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
                                        className="flex items-center gap-2 rounded-xl border border-border-subtle bg-surface-muted/70 px-3.5 py-3 text-text-primary"
                                    >
                                        <RefreshCw className="h-4 w-4 shrink-0 text-navy" />
                                        Sync Order
                                    </button>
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
                                    <Link
                                        href="/owner/audit"
                                        onClick={() => setQuickSheetOpen(false)}
                                        className="flex items-center gap-2 rounded-xl border border-border-subtle bg-surface-muted/70 px-3.5 py-3 text-text-primary"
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
                                        className="flex items-center gap-2 rounded-xl bg-teal-700 px-3.5 py-3 text-white"
                                    >
                                        <ClipboardCheck className="h-4 w-4 shrink-0" />
                                        Tugas &amp; Feedback
                                    </Link>
                                    <button
                                        type="button"
                                        onClick={() => {
                                            setQuickSheetOpen(false);
                                            router.post('/orders/sync-all');
                                        }}
                                        className="flex items-center gap-2 rounded-xl border border-border-subtle bg-surface-muted/70 px-3.5 py-3 text-text-primary"
                                    >
                                        <RefreshCw className="h-4 w-4 shrink-0 text-teal-700" />
                                        Sinkron Order
                                    </button>
                                    <Link
                                        href="/orders?status=ready_to_ship"
                                        onClick={() => setQuickSheetOpen(false)}
                                        className="flex items-center gap-2 rounded-xl border border-border-subtle bg-surface-muted/70 px-3.5 py-3 text-text-primary"
                                    >
                                        <ShoppingBag className="h-4 w-4 shrink-0 text-teal-700" />
                                        Packing Siap Kirim
                                    </Link>
                                    <Link
                                        href="/inventory"
                                        onClick={() => setQuickSheetOpen(false)}
                                        className="flex items-center gap-2 rounded-xl border border-border-subtle bg-surface-muted/70 px-3.5 py-3 text-text-primary"
                                    >
                                        <Boxes className="h-4 w-4 shrink-0 text-teal-700" />
                                        Cek Stok Gudang
                                    </Link>
                                </>
                            )}

                            <Link
                                href="/account/security"
                                onClick={() => setQuickSheetOpen(false)}
                                className="flex items-center gap-2 rounded-xl border border-border-subtle bg-surface-muted/70 px-3.5 py-3 text-text-primary"
                            >
                                <KeyRound className="h-4 w-4 shrink-0 text-navy" />
                                Profil &amp; Sandi
                            </Link>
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
