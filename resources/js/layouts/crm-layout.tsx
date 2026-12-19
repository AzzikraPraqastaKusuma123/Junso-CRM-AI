import { Link, router, usePage } from "@inertiajs/react";
import {
    Activity,
    AlertTriangle,
    BarChart3,
    Bell,
    Bot,
    ChevronsUpDown,
    Boxes,
    Calculator,
    CalendarDays,
    ClipboardCheck,
    ClipboardList,
    Download,
    FileSpreadsheet,
    KeyRound,
    DatabaseBackup,
    LayoutGrid,
    LogOut,
    Menu,
    MessageSquare,
    PanelLeftClose,
    PanelLeftOpen,
    Plus,
    Radio,
    RefreshCw,
    Search,
    Settings,
    ShieldCheck,
    ShoppingBag,
    Smartphone,
    StickyNote,
    UserPlus,
    Users,
    Video,
    Volume2,
    VolumeX,
    X,
    LifeBuoy,
    ChevronDown,
    Sparkles,
} from "lucide-react";
import { useEffect, useRef, useState } from "react";
import {
    OwnerQuickNoteModal,
    PinnedNotesBanner,
    RolePersonAvatar,
} from "@/components/owner-note-widgets";
import {
    AccessRequestDialog,
    ActivityFeedList,
    ActivityToast,
    useActivityFeed,
} from "@/components/activity-feed";
import { AssistantWidget } from "@/components/assistant-widget";
import { CommandPalette } from "@/components/command-palette";
import { SearchResults, useGlobalSearch } from "@/components/global-search";
import { useLiveSync } from "@/hooks/use-live-sync";
import type { AdminAlertsSummary, SharedProps } from "@/types";

type NavItem = {
    label: string;
    shortLabel: string;
    href: string;
    icon: React.ComponentType<{ className?: string }>;
    badge?: number;
    /** Badge merah: butuh perhatian (stok minimum, sync/login gagal). */
    alert?: boolean;
};

type NavGroup = { title?: string; items: NavItem[] };

const COLLAPSE_KEY = "junso.sidebar.collapsed";
/** Grup menu yang dilipat pengguna, disimpan per perangkat. */
const NAV_CLOSED_KEY = "junso.nav.closed.v1";
const SOUND_KEY = "junso.sound.enabled";

function playAlertChime() {
    try {
        const AudioCtx =
            window.AudioContext ||
            (window as unknown as { webkitAudioContext?: typeof AudioContext })
                .webkitAudioContext;
        if (!AudioCtx) return;
        const ctx = new AudioCtx();
        const now = ctx.currentTime;
        [587.33, 880].forEach((freq, i) => {
            const osc = ctx.createOscillator();
            const gain = ctx.createGain();
            osc.type = "sine";
            osc.frequency.value = freq;
            gain.gain.setValueAtTime(0.05, now + i * 0.09);
            gain.gain.exponentialRampToValueAtTime(
                0.001,
                now + i * 0.09 + 0.14,
            );
            osc.connect(gain);
            gain.connect(ctx.destination);
            osc.start(now + i * 0.09);
            osc.stop(now + i * 0.09 + 0.15);
        });
    } catch {
        // Browser menahan audio sebelum interaksi pengguna.
    }
}

export default function CrmLayout({ children }: { children: React.ReactNode }) {
    const { url, props } = usePage<SharedProps>();
    const [mobileOpen, setMobileOpen] = useState(false);
    const [mobileSearchOpen, setMobileSearchOpen] = useState(false);
    const [paletteOpen, setPaletteOpen] = useState(false);
    const [soundEnabled, setSoundEnabled] = useState(true);
    const [quickSheetOpen, setQuickSheetOpen] = useState(false);
    const [quickNoteModalOpen, setQuickNoteModalOpen] = useState(false);
    const [notifOpen, setNotifOpen] = useState(false);
    const [syncingAllApis, setSyncingAllApis] = useState(false);
    useLiveSync(url);
    const activity = useActivityFeed(props.activity);
    const { markRead: markActivityRead } = activity;
    // Membuka lonceng = perubahan dianggap sudah dibaca (sorotan tetap tampil sampai ditutup).
    useEffect(() => {
        if (notifOpen) {
            const id = window.setTimeout(markActivityRead, 1500);
            return () => window.clearTimeout(id);
        }
    }, [notifOpen, markActivityRead]);
    const [userMenuOpen, setUserMenuOpen] = useState(false);
    const [collapsed, setCollapsed] = useState(false);
    const [isDesktop, setIsDesktop] = useState(true);
    const [tabletExpanded, setTabletExpanded] = useState(false);
    const [closedGroups, setClosedGroups] = useState<string[]>([]);

    useEffect(() => {
        try {
            const raw = window.localStorage.getItem(NAV_CLOSED_KEY);
            const parsed: unknown = raw ? JSON.parse(raw) : [];
            if (Array.isArray(parsed)) {
                setClosedGroups(parsed.filter((v) => typeof v === "string"));
            }
        } catch {
            // Data rusak diabaikan, semua grup terbuka.
        }
    }, []);

    const toggleGroup = (title: string) =>
        setClosedGroups((prev) => {
            const next = prev.includes(title)
                ? prev.filter((t) => t !== title)
                : [...prev, title];
            window.localStorage.setItem(NAV_CLOSED_KEY, JSON.stringify(next));
            return next;
        });

    // Dibaca setelah mount agar markup awal sama dengan server (tanpa hydration mismatch).
    useEffect(() => {
        setCollapsed(window.localStorage.getItem(COLLAPSE_KEY) === "1");
        setSoundEnabled(window.localStorage.getItem(SOUND_KEY) !== "0");

        const mq = window.matchMedia("(min-width: 1024px)");
        const syncBreakpoint = () => {
            setIsDesktop(mq.matches);
            if (mq.matches) {
                setTabletExpanded(false);
            }
        };
        syncBreakpoint();
        mq.addEventListener("change", syncBreakpoint);
        return () => mq.removeEventListener("change", syncBreakpoint);
    }, []);

    const isSidebarCompact = isDesktop ? collapsed : !tabletExpanded;

    const toggleSidebar = () => {
        if (!isDesktop) {
            setTabletExpanded((prev) => !prev);
            return;
        }
        setCollapsed((prev) => {
            window.localStorage.setItem(COLLAPSE_KEY, prev ? "0" : "1");
            return !prev;
        });
    };
    const toggleSound = () =>
        setSoundEnabled((prev) => {
            const next = !prev;
            window.localStorage.setItem(SOUND_KEY, next ? "1" : "0");
            if (next) playAlertChime();
            return next;
        });

    // Pintasan keyboard global Ctrl+K / Cmd+K untuk Command Palette.
    useEffect(() => {
        const onKey = (e: KeyboardEvent) => {
            if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === "k") {
                e.preventDefault();
                setPaletteOpen((v) => !v);
            }
        };
        window.addEventListener("keydown", onKey);
        return () => window.removeEventListener("keydown", onKey);
    }, []);
    const [dismissedFlashKey, setDismissedFlashKey] = useState<string | null>(
        null,
    );
    const [searchTerm, setSearchTerm] = useState("");
    // Pencarian gabungan: hasil muncul saat mengetik (NOT, chat, pesanan, pelanggan, produk).
    const [searchFocused, setSearchFocused] = useState(false);
    const globalSearch = useGlobalSearch(searchFocused ? searchTerm : "");
    const closeSearch = () => {
        setSearchFocused(false);
        setSearchTerm("");
        setMobileSearchOpen(false);
    };
    const [isOnline, setIsOnline] = useState(
        typeof window === "undefined" ? true : window.navigator.onLine,
    );
    const [swWaitingReg, setSwWaitingReg] =
        useState<ServiceWorkerRegistration | null>(null);
    const [installPrompt, setInstallPrompt] = useState<
        (Event & { prompt: () => Promise<void>; userChoice: Promise<{ outcome: string }> }) | null
    >(null);

    const user = props.auth.user;
    const role = user?.role ?? "karyawan";
    const homePath = user?.home_path ?? "/karyawan";
    const [liveAdminAlerts, setLiveAdminAlerts] =
        useState<AdminAlertsSummary | null>(props.adminAlerts ?? null);

    useEffect(() => {
        setLiveAdminAlerts(props.adminAlerts ?? null);
    }, [props.adminAlerts]);

    // Polling real-time untuk Administrator dan Owner setiap 30 detik (saat tab aktif)
    // agar gangguan API, Webhook, atau Token langsung muncul tanpa perlu refresh halaman.
    useEffect(() => {
        if (
            (role !== "administrator" && role !== "owner") ||
            typeof window === "undefined"
        ) {
            return;
        }

        let cancelled = false;
        const poll = async () => {
            if (document.visibilityState !== "visible") {
                return;
            }
            try {
                const endpoint =
                    role === "administrator"
                        ? "/admin/alerts/live"
                        : "/alerts/live";
                const res = await fetch(endpoint, {
                    headers: { Accept: "application/json" },
                    credentials: "same-origin",
                });
                if (!res.ok || cancelled) {
                    return;
                }
                const data = (await res.json()) as AdminAlertsSummary;
                if (!cancelled && typeof data?.open_count === "number") {
                    setLiveAdminAlerts(data);
                }
            } catch {
                // Abaikan error jaringan sesaat; polling berikutnya akan mencoba lagi.
            }
        };

        const timer = window.setInterval(poll, 30_000);
        return () => {
            cancelled = true;
            window.clearInterval(timer);
        };
    }, [role]);

    const openSystemAlertsCount =
        liveAdminAlerts?.open_count ?? props.navStats?.openSystemAlerts ?? 0;

    // Bunyikan nada halus saat jumlah notifikasi baru / alert sistem bertambah secara real-time.
    const prevSignalRef = useRef<{ unread: number; sysAlerts: number } | null>(
        null,
    );
    useEffect(() => {
        const current = {
            unread: activity.feed.unread,
            sysAlerts: openSystemAlertsCount,
        };
        if (prevSignalRef.current !== null && soundEnabled) {
            if (
                current.unread > prevSignalRef.current.unread ||
                current.sysAlerts > prevSignalRef.current.sysAlerts
            ) {
                playAlertChime();
            }
        }
        prevSignalRef.current = current;
    }, [activity.feed.unread, openSystemAlertsCount, soundEnabled]);

    useEffect(() => {
        if (!props.flash.error && !props.flash.success) {
            setDismissedFlashKey(null);
        }
    }, [props.flash.error, props.flash.success]);

    useEffect(() => {
        if (typeof window === "undefined") {
            return;
        }

        setIsOnline(window.navigator.onLine);

        const onOnline = () => setIsOnline(true);
        const onOffline = () => setIsOnline(false);
        const onSwWaiting = (e: Event) => {
            const detail = (e as CustomEvent<ServiceWorkerRegistration>).detail;
            if (detail) {
                setSwWaitingReg(detail);
            }
        };
        const onBeforeInstall = (e: Event) => {
            e.preventDefault();
            setInstallPrompt(
                e as Event & {
                    prompt: () => Promise<void>;
                    userChoice: Promise<{ outcome: string }>;
                },
            );
        };

        window.addEventListener("online", onOnline);
        window.addEventListener("offline", onOffline);
        window.addEventListener("junso:sw-waiting", onSwWaiting);
        window.addEventListener("beforeinstallprompt", onBeforeInstall);
        return () => {
            window.removeEventListener("online", onOnline);
            window.removeEventListener("offline", onOffline);
            window.removeEventListener("junso:sw-waiting", onSwWaiting);
            window.removeEventListener("beforeinstallprompt", onBeforeInstall);
        };
    }, []);

    const handleInstallApp = async () => {
        if (!installPrompt) return;
        await installPrompt.prompt();
        await installPrompt.userChoice.catch(() => undefined);
        setInstallPrompt(null);
    };

    const handleApplySwUpdate = () => {
        swWaitingReg?.waiting?.postMessage({ type: "SKIP_WAITING" });
        window.location.reload();
    };

    const handleSearchSubmit = (e: React.FormEvent) => {
        e.preventDefault();
        const q = searchTerm.trim();
        if (!q) {
            return;
        }
        if (role === "administrator") {
            router.get("/sync-logs", { search: q });
            return;
        }
        if (/^(\+?62|08)[0-9\-\s]{5,}$/.test(q) || q.includes("@")) {
            router.get("/customers", { search: q });
            return;
        }
        if (q.toUpperCase().startsWith("JUNSO") && !q.includes("-202")) {
            router.get("/inventory", { search: q });
            return;
        }
        router.get("/orders", { search: q });
    };

    const { groups, mobileSlots } = ((): {
        groups: NavGroup[];
        mobileSlots: NavItem[];
    } => {
        const stats = props.navStats;
        const beranda = (href: string): NavItem => ({
            label: "Beranda",
            shortLabel: "Beranda",
            href,
            icon: LayoutGrid,
        });
        const not: NavItem = {
            label: "NOT",
            shortLabel: "NOT",
            href: "/tasks",
            icon: ClipboardCheck,
            badge: stats?.pendingTasks,
        };
        const pesanan: NavItem = {
            label: "Pesanan",
            shortLabel: "Pesanan",
            href: "/orders",
            icon: ShoppingBag,
            badge: stats?.readyToShip,
        };
        const acaraOffline: NavItem = {
            label: "Acara Offline",
            shortLabel: "Acara",
            href: "/orders?channel=offline_event",
            icon: CalendarDays,
        };
        const analisis: NavItem = {
            label: "Analisis Penjualan",
            shortLabel: "Analisis",
            href: "/sales-analytics",
            icon: BarChart3,
        };
        const live: NavItem = {
            label: "LIVE dan Konten",
            shortLabel: "LIVE",
            href: "/live",
            icon: Video,
        };
        const timAi: NavItem = {
            label: "Tim AI Marketing",
            shortLabel: "Tim AI",
            href: "/ai-marketing",
            icon: Bot,
            badge: stats?.aiAttention,
        };
        const pelanggan: NavItem = {
            label: "Pelanggan",
            shortLabel: "Pembeli",
            href: "/customers",
            icon: Users,
        };
        const affiliate: NavItem = {
            label: "Affiliate",
            shortLabel: "Affiliate",
            href: "/affiliates",
            icon: UserPlus,
        };
        const affiliateForms: NavItem = {
            label: "Form Affiliate",
            shortLabel: "Form",
            href: "/affiliates/forms",
            icon: FileSpreadsheet,
        };
        const stok: NavItem = {
            label: "Stok Gudang",
            shortLabel: "Stok",
            href: "/inventory",
            icon: Boxes,
            badge: stats?.lowStock,
            alert: true,
        };
        const gudang: NavItem = {
            label: "Gudang dan Acara",
            shortLabel: "Gudang",
            href: "/warehouse",
            icon: ClipboardList,
        };

        if (role === "administrator") {
            const alertsItem: NavItem = {
                label: "Alert Sistem",
                shortLabel: "Alert",
                href: "/admin/alerts",
                icon: AlertTriangle,
                badge: openSystemAlertsCount,
                alert: true,
            };
            const tokensItem: NavItem = {
                label: "Monitor Token dan AI",
                shortLabel: "Token",
                href: "/admin/tokens",
                icon: KeyRound,
            };
            const backupItem: NavItem = {
                label: "Backup Data",
                shortLabel: "Backup",
                href: "/admin/backups",
                icon: DatabaseBackup,
            };
            const updateTim: NavItem = {
                label: "Update Tim",
                shortLabel: "Update",
                href: "/update-tim",
                icon: MessageSquare,
                badge: stats?.unreadTeamUpdates,
            };
            const toko: NavItem = {
                label: "Toko Online",
                shortLabel: "Toko",
                href: "/channels",
                icon: Radio,
            };
            const akun: NavItem = {
                label: "Akun Tim",
                shortLabel: "Akun",
                href: "/users",
                icon: Users,
                badge:
                    (stats?.failedLogins24h ?? 0) +
                    (stats?.accessRequests ?? 0) +
                    (stats?.passwordHelp ?? 0),
                alert: true,
            };
            const produkAdmin: NavItem = {
                label: "Produk dan Stok",
                shortLabel: "Produk",
                href: "/inventory",
                icon: Boxes,
            };
            const log: NavItem = {
                label: "Log Sinkron",
                shortLabel: "Log",
                href: "/sync-logs",
                icon: Activity,
                badge: stats?.failedSyncs24h,
                alert: true,
            };
            const laporanAi: NavItem = {
                label: "Laporan Asisten",
                shortLabel: "Laporan",
                href: "/admin/assistant-reports",
                icon: LifeBuoy,
                badge: stats?.assistantReports,
                alert: true,
            };
            const setelan: NavItem = {
                label: "Setelan API",
                shortLabel: "Setelan",
                href: "/settings",
                icon: Settings,
            };

            return {
                groups: [
                    { items: [beranda("/admin"), updateTim, alertsItem, laporanAi] },
                    {
                        title: "Koneksi dan Sinkron",
                        items: [toko, tokensItem, log],
                    },
                    {
                        title: "Akun dan Keamanan",
                        items: [akun, setelan, backupItem],
                    },
                    {
                        title: "Data Toko",
                        items: [
                            produkAdmin,
                            affiliate,
                            affiliateForms,
                            live,
                            timAi,
                        ],
                    },
                ],
                mobileSlots: [beranda("/admin"), updateTim, alertsItem, tokensItem],
            };
        }

        if (role === "owner") {
            return {
                groups: [
                    { items: [beranda("/owner"), not] },
                    {
                        title: "Penjualan",
                        items: [pesanan, acaraOffline, pelanggan, analisis],
                    },
                    {
                        title: "Marketing",
                        items: [timAi, live, affiliate, affiliateForms],
                    },
                    { title: "Gudang", items: [stok, gudang] },
                    {
                        title: "Keuangan dan Kontrol",
                        items: [
                            {
                                label: "Keuangan",
                                shortLabel: "Profit",
                                href: "/finance",
                                icon: Calculator,
                            },
                            {
                                label: "Accurate dan AI",
                                shortLabel: "Accurate",
                                href: "/accurate",
                                icon: Sparkles,
                            },
                            {
                                label: "Audit Login",
                                shortLabel: "Audit",
                                href: "/owner/audit",
                                icon: ShieldCheck,
                            },
                        ],
                    },
                ],
                mobileSlots: [beranda("/owner"), not, pesanan, stok],
            };
        }

        return {
            groups: [
                { items: [beranda("/karyawan"), not] },
                {
                    title: "Kerja Harian",
                    items: [pesanan, acaraOffline, stok, gudang],
                },
                {
                    title: "Konten dan Affiliate",
                    items: [timAi, live, affiliate, affiliateForms],
                },
                {
                    title: "Data Lainnya",
                    items: [pelanggan, analisis],
                },
            ],
            mobileSlots: [beranda("/karyawan"), not, pesanan, stok],
        };
    })();

    const isActive = (href: string): boolean => {
        if (href === "/orders?channel=offline_event") {
            return (
                url.startsWith("/orders") &&
                url.includes("channel=offline_event")
            );
        }

        if (href === "/orders") {
            return (
                url.startsWith("/orders") &&
                !url.includes("channel=offline_event")
            );
        }

        if (
            href === "/admin" ||
            href === "/owner" ||
            href === "/karyawan" ||
            href === "/affiliates"
        ) {
            return url === href || url.startsWith(`${href}?`);
        }

        return url.startsWith(href);
    };

    const alertCount =
        activity.feed.unread +
        (role === "administrator"
            ? openSystemAlertsCount +
              (props.navStats?.unreadTeamUpdates ?? 0) +
              (props.navStats?.failedSyncs24h ?? 0) +
              (props.navStats?.failedLogins24h ?? 0) +
              (props.navStats?.assistantReports ?? 0) +
              (props.navStats?.accessRequests ?? 0) +
              (props.navStats?.passwordHelp ?? 0)
            : role === "owner"
              ? openSystemAlertsCount +
                (props.navStats?.pendingTasks ?? 0) +
                (props.navStats?.readyToShip ?? 0) +
                (props.navStats?.pendingVips ?? 0)
              : (props.navStats?.pendingTasks ?? 0) +
                (props.navStats?.readyToShip ?? 0) +
                (props.navStats?.lowStock ?? 0));

    const initials = (user?.name ?? "User")
        .split(" ")
        .slice(0, 2)
        .map((part) => part[0]?.toUpperCase() ?? "")
        .join("");

    const avatarPreset =
        user?.avatar_preset ??
        (role === "owner"
            ? "owner_female"
            : role === "administrator"
              ? "admin_ops"
              : "staff_casual");

    const renderNavItem = (item: NavItem) => {
        const Icon = item.icon;
        const active = isActive(item.href);
        const hasBadge = typeof item.badge === "number" && item.badge > 0;

        return (
            <Link
                key={item.href}
                href={item.href}
                onClick={() => setMobileOpen(false)}
                aria-current={active ? "page" : undefined}
                title={item.label}
                className={`group relative flex h-9.5 items-center gap-3 rounded-xl px-3 text-[13px] transition-all duration-150 rail:mx-auto rail:h-10 rail:w-10 rail:justify-center rail:px-0 ${
                    active
                        ? "bg-white/[0.13] font-semibold text-white shadow-[inset_0_1px_0_rgb(255_255_255/0.12),0_2px_8px_rgb(0_0_0/0.16)]"
                        : "text-white/68 hover:bg-white/[0.07] hover:text-white"
                }`}
            >
                {active && (
                    <span
                        aria-hidden
                        className="absolute top-1/2 left-0 h-5 w-[3px] -translate-y-1/2 rounded-r-full bg-accent shadow-[0_0_8px_rgb(200_16_46/0.7)] rail:hidden"
                    />
                )}
                <Icon
                    className={`h-[17px] w-[17px] shrink-0 transition-colors ${
                        active
                            ? "text-white"
                            : "text-white/55 group-hover:text-white/90"
                    }`}
                />
                <span className="flex-1 truncate rail:sr-only">
                    {item.label}
                </span>
                {hasBadge && (
                    <span
                        className={`inline-flex h-[18px] min-w-[18px] items-center justify-center rounded-full px-1.5 text-[10.5px] font-semibold tabular-nums rail:absolute rail:top-1 rail:right-1 rail:h-4 rail:min-w-4 rail:px-1 rail:text-[10px] ${
                            item.alert
                                ? "bg-accent text-white shadow-xs"
                                : "bg-white/[0.15] text-white/90"
                        }`}
                    >
                        {item.badge}
                    </span>
                )}
            </Link>
        );
    };

    /** mode: full = drawer HP / tablet terbuka, auto = ikon di tablet dan penuh di desktop, rail = diciutkan */
    const renderSidebar = (
        mode: "full" | "auto" | "rail",
        showCollapseToggle = false,
    ) => (
        <div
            data-sidebar={mode}
            className="flex h-full flex-col bg-gradient-to-b from-[#09103a] via-[#0c164b] to-[#070d2e] text-white shadow-[inset_-1px_0_0_rgb(255_255_255/0.06)]"
        >
            <div className="relative flex h-15 shrink-0 items-center gap-2.5 border-b border-white/[0.07] px-4 rail:justify-center rail:px-0">
                <Link
                    href={homePath}
                    onClick={() => setMobileOpen(false)}
                    className="flex min-w-0 items-center gap-2.5"
                    title="Junso CRM"
                >
                    <img
                        src="/icons/junso-app-icon.svg"
                        alt=""
                        className="h-8.5 w-8.5 shrink-0 rounded-xl ring-1 ring-white/20 shadow-sm"
                    />
                    <span className="min-w-0 leading-tight rail:hidden">
                        <span className="flex items-center gap-1.5 text-[14px] font-semibold tracking-tight text-white">
                            Junso
                            <span className="rounded bg-white/12 px-1.5 py-px text-[9.5px] font-semibold tracking-wider text-white/85 uppercase">
                                CRM
                            </span>
                        </span>
                        <span className="block truncate text-[11px] text-white/50">
                            Omnichannel AI Suite
                        </span>
                    </span>
                </Link>
                {showCollapseToggle && (
                    <button
                        type="button"
                        onClick={toggleSidebar}
                        title={
                            isSidebarCompact ? "Lebarkan menu" : "Ciutkan menu"
                        }
                        aria-label={
                            isSidebarCompact ? "Lebarkan menu" : "Ciutkan menu"
                        }
                        aria-expanded={!isSidebarCompact}
                        className="absolute top-1/2 -right-[15px] z-40 hidden h-[30px] w-[30px] -translate-y-1/2 cursor-pointer items-center justify-center rounded-full border border-border-subtle bg-surface text-navy shadow-[0_2px_8px_rgb(9_16_58/0.16)] transition-all duration-200 hover:scale-105 hover:border-navy hover:bg-navy hover:text-white active:scale-95 md:inline-flex"
                    >
                        <PanelLeftClose className="h-4 w-4 rail:hidden" />
                        <PanelLeftOpen className="hidden h-4 w-4 rail:block" />
                    </button>
                )}
            </div>

            <nav
                aria-label="Menu utama"
                className="no-scrollbar flex-1 overflow-y-auto px-3 pt-2 pb-4 rail:px-2"
            >
                {groups.map((group, i) => {
                    const title = group.title;
                    // Grup dengan halaman aktif selalu terbuka.
                    const isClosed =
                        title !== undefined &&
                        closedGroups.includes(title) &&
                        !group.items.some((item) => isActive(item.href));
                    const hiddenBadges = isClosed
                        ? group.items.reduce(
                              (sum, item) => sum + (item.badge ?? 0),
                              0,
                          )
                        : 0;

                    return (
                        <div
                            key={title ?? `g${i}`}
                            className={
                                i > 0
                                    ? "mt-4 rail:mt-3 rail:border-t rail:border-white/10 rail:pt-3"
                                    : ""
                            }
                        >
                            {title && (
                                <button
                                    type="button"
                                    onClick={() => toggleGroup(title)}
                                    aria-expanded={!isClosed}
                                    className="mb-1 flex w-full items-center gap-1.5 rounded-md px-3 py-1 text-left text-[10px] font-semibold tracking-[0.1em] text-white/45 uppercase transition-colors hover:text-white/80 rail:sr-only"
                                >
                                    <span className="flex-1 truncate">
                                        {title}
                                    </span>
                                    {hiddenBadges > 0 && (
                                        <span className="rounded-full bg-white/15 px-1.5 text-[10px] tracking-normal text-white/90 tabular-nums">
                                            {hiddenBadges}
                                        </span>
                                    )}
                                    <ChevronDown
                                        className={`h-3 w-3 shrink-0 transition-transform ${isClosed ? "-rotate-90" : ""}`}
                                    />
                                </button>
                            )}
                            <div
                                className={`space-y-0.5 ${isClosed ? "hidden rail:block" : ""}`}
                            >
                                {group.items.map((item) => renderNavItem(item))}
                            </div>
                        </div>
                    );
                })}
            </nav>

            <div className="relative shrink-0 border-t border-white/10 p-2.5">
                {userMenuOpen && (
                    <>
                        <button
                            type="button"
                            aria-hidden
                            tabIndex={-1}
                            className="fixed inset-0 z-10 cursor-default"
                            onClick={() => setUserMenuOpen(false)}
                        />
                        <div
                            role="menu"
                            className="absolute bottom-full left-2.5 z-20 mb-2 w-56 rounded-lg border border-border-subtle bg-surface p-1 text-text-primary shadow-xl"
                        >
                            <div className="border-b border-border-subtle px-2.5 pt-1.5 pb-2">
                                <p className="truncate text-[13px] font-medium">
                                    {user?.name ?? "User"}
                                </p>
                                <p className="truncate text-xs text-text-muted">
                                    {user?.email}
                                </p>
                            </div>
                            <div className="py-1">
                                <Link
                                    href="/account/security"
                                    role="menuitem"
                                    onClick={() => {
                                        setUserMenuOpen(false);
                                        setMobileOpen(false);
                                    }}
                                    className="flex h-8 items-center gap-2.5 rounded-md px-2.5 text-[13px] hover:bg-surface-muted"
                                >
                                    <KeyRound className="h-4 w-4 text-text-muted" />
                                    Profil dan keamanan
                                </Link>
                                {(role === "owner" || role === "karyawan") && (
                                    <a
                                        href="/not-app"
                                        role="menuitem"
                                        onClick={() => {
                                            setUserMenuOpen(false);
                                            setMobileOpen(false);
                                        }}
                                        className="flex h-8 items-center gap-2.5 rounded-md px-2.5 text-[13px] hover:bg-surface-muted"
                                    >
                                        <Smartphone className="h-4 w-4 text-text-muted" />
                                        Aplikasi HP NOT
                                    </a>
                                )}
                                {installPrompt && (
                                    <button
                                        type="button"
                                        role="menuitem"
                                        onClick={() => {
                                            setUserMenuOpen(false);
                                            void handleInstallApp();
                                        }}
                                        className="flex h-8 w-full items-center gap-2.5 rounded-md px-2.5 text-left text-[13px] font-medium text-navy hover:bg-surface-muted"
                                    >
                                        <Download className="h-4 w-4" />
                                        Pasang Aplikasi HP
                                    </button>
                                )}
                                {role === "owner" && (
                                    <a
                                        href="/reports/export?mode=monthly"
                                        role="menuitem"
                                        onClick={() => setUserMenuOpen(false)}
                                        className="flex h-8 items-center gap-2.5 rounded-md px-2.5 text-[13px] hover:bg-surface-muted"
                                    >
                                        <Download className="h-4 w-4 text-text-muted" />
                                        Unduh laporan bulanan
                                    </a>
                                )}
                            </div>
                            <div className="border-t border-border-subtle pt-1">
                                <button
                                    type="button"
                                    role="menuitem"
                                    onClick={() => router.post("/logout")}
                                    className="flex h-8 w-full items-center gap-2.5 rounded-md px-2.5 text-[13px] text-red-700 hover:bg-red-50"
                                >
                                    <LogOut className="h-4 w-4" />
                                    Keluar
                                </button>
                            </div>
                        </div>
                    </>
                )}
                <button
                    type="button"
                    onClick={() => setUserMenuOpen((v) => !v)}
                    aria-haspopup="menu"
                    aria-expanded={userMenuOpen}
                    title={user?.name ?? "Akun"}
                    className="flex w-full items-center gap-2.5 rounded-md p-1.5 text-left transition-colors hover:bg-white/[0.06] rail:justify-center"
                >
                    <RolePersonAvatar
                        variant={role === "owner" ? "owner" : "karyawan"}
                        avatarUrl={user?.avatar_url}
                        preset={avatarPreset}
                        size="sm"
                    />
                    <span className="min-w-0 flex-1 rail:hidden">
                        <span className="block truncate text-[13px] font-medium text-white">
                            {user?.name ?? "User"}
                        </span>
                        <span className="block truncate text-[11px] text-white/50">
                            {user?.role_label}
                        </span>
                    </span>
                    <ChevronsUpDown className="h-4 w-4 shrink-0 text-white/40 rail:hidden" />
                </button>
            </div>
        </div>
    );

    return (
        <div className="flex min-h-screen overflow-x-clip bg-surface-muted text-text-primary">
            {tabletExpanded && (
                <div
                    aria-hidden
                    onClick={() => setTabletExpanded(false)}
                    className="fixed inset-0 z-40 hidden bg-slate-950/35 backdrop-blur-[1px] md:block lg:hidden"
                />
            )}
            <aside
                className={`z-40 hidden shrink-0 bg-navy transition-[width] duration-200 md:block ${
                    tabletExpanded
                        ? "md:fixed md:inset-y-0 md:left-0 md:z-50 md:w-[248px] md:shadow-2xl lg:relative lg:z-40 lg:shadow-none"
                        : collapsed
                          ? "relative md:w-[72px]"
                          : "relative md:w-[72px] lg:w-[248px]"
                }`}
            >
                <div className="sticky top-0 h-screen">
                    {renderSidebar(
                        tabletExpanded ? "full" : collapsed ? "rail" : "auto",
                        true,
                    )}
                </div>
            </aside>

            {mobileOpen && (
                <div className="fixed inset-0 z-50 flex md:hidden">
                    <div
                        className="fixed inset-0 bg-slate-950/40 backdrop-blur-[2px]"
                        onClick={() => setMobileOpen(false)}
                    />
                    <aside className="relative z-10 w-72 max-w-[84vw] bg-navy shadow-2xl">
                        <button
                            type="button"
                            onClick={() => setMobileOpen(false)}
                            className="absolute top-3.5 right-3 z-20 rounded-md p-1.5 text-white/55 hover:bg-white/10 hover:text-white"
                            aria-label="Tutup menu"
                        >
                            <X className="h-5 w-5" />
                        </button>
                        {renderSidebar("full")}
                    </aside>
                </div>
            )}

            <div className="flex min-w-0 flex-1 flex-col">
                <header className="sticky top-0 z-30 border-b border-border-subtle/80 bg-surface/85 shadow-[0_1px_2px_rgb(9_16_58/0.03)] backdrop-blur-xl">
                    <div className="flex h-15 items-center justify-between gap-2 px-3 sm:gap-3 sm:px-5 md:pl-7 lg:px-6 lg:pl-7">
                        <div className="flex min-w-0 flex-1 items-center gap-2 sm:gap-3">
                            <button
                                type="button"
                                onClick={() => setMobileOpen(true)}
                                className="-ml-1 rounded-lg p-2 text-text-primary hover:bg-surface-muted md:hidden"
                                aria-label="Buka menu"
                            >
                                <Menu className="h-5 w-5" />
                            </button>

                            <Link
                                href={homePath}
                                className="flex shrink-0 items-center gap-1.5 md:hidden"
                            >
                                <img
                                    src="/icons/junso-app-icon.svg"
                                    alt="Junso"
                                    className="h-7 w-7 shrink-0 rounded-lg"
                                />
                                <span className="text-[13px] font-semibold tracking-[0.16em] text-navy">
                                    JUNSO
                                </span>
                            </Link>

                            <form
                                onSubmit={handleSearchSubmit}
                                role="search"
                                className="relative hidden max-w-md flex-1 md:block"
                            >
                                <Search className="pointer-events-none absolute top-1/2 left-3 h-4 w-4 -translate-y-1/2 text-text-muted" />
                                <input
                                    type="search"
                                    value={searchTerm}
                                    onChange={(e) =>
                                        setSearchTerm(e.target.value)
                                    }
                                    aria-label="Cari"
                                    onFocus={() => setSearchFocused(true)}
                                    onBlur={() => setSearchFocused(false)}
                                    onKeyDown={(e) => {
                                        if (e.key === "Escape") {
                                            closeSearch();
                                            e.currentTarget.blur();
                                        }
                                    }}
                                    placeholder={
                                        role === "administrator"
                                            ? "Cari produk atau catatan sinkronisasi"
                                            : "Cari NOT, chat, pesanan, pelanggan, produk…"
                                    }
                                    className="h-9 w-full rounded-lg border border-border-subtle bg-surface-muted/60 pr-16 pl-9 text-[13px] text-text-primary transition-colors placeholder:text-text-muted/80 focus:border-navy/40 focus:bg-surface"
                                />
                                <button
                                    type="button"
                                    onClick={() => setPaletteOpen(true)}
                                    title="Buka Navigasi dan Pencarian Cepat (Ctrl+K)"
                                    className="absolute top-1/2 right-2 -translate-y-1/2 rounded border border-border-subtle bg-surface px-1.5 py-0.5 font-mono text-[10px] font-semibold text-text-muted hover:border-navy hover:text-navy"
                                >
                                    Ctrl+K
                                </button>
                                {searchFocused && (
                                    <SearchResults
                                        term={searchTerm}
                                        {...globalSearch}
                                        onPick={closeSearch}
                                    />
                                )}
                            </form>
                        </div>

                        <div className="relative flex shrink-0 items-center gap-0.5 sm:gap-2">
                            <button
                                type="button"
                                onClick={() => setPaletteOpen(true)}
                                className="rounded-lg p-1.5 text-text-muted transition-colors hover:bg-surface-muted hover:text-text-primary sm:p-2 md:hidden"
                                aria-label="Cari dan loncat menu cepat"
                            >
                                <Search className="h-[18px] w-[18px]" />
                            </button>

                            {(role === "administrator" || role === "owner") && (
                                <button
                                    type="button"
                                    disabled={syncingAllApis}
                                    onClick={() =>
                                        router.post(
                                            "/sync-all-apis",
                                            {},
                                            {
                                                preserveScroll: true,
                                                onStart: () =>
                                                    setSyncingAllApis(true),
                                                onFinish: () =>
                                                    setSyncingAllApis(false),
                                            },
                                        )
                                    }
                                    title="Refresh manual semua API terhubung (Website junso.id, TikTok Shop, Affiliate dan Konten)"
                                    className="inline-flex h-9 items-center gap-1.5 rounded-lg border border-border-subtle bg-surface px-2.5 text-[12px] font-semibold text-text-primary shadow-xs transition-colors hover:border-navy hover:bg-surface-muted disabled:opacity-60 sm:px-3"
                                >
                                    <RefreshCw
                                        className={`h-3.5 w-3.5 text-navy ${syncingAllApis ? "animate-spin" : ""}`}
                                    />
                                    <span className="hidden sm:inline">
                                        {syncingAllApis
                                            ? "Menyinkronkan..."
                                            : "Refresh API"}
                                    </span>
                                </button>
                            )}

                            <button
                                type="button"
                                onClick={toggleSound}
                                title={
                                    soundEnabled
                                        ? "Suara notifikasi aktif. Klik untuk membisukan"
                                        : "Suara notifikasi dibisukan. Klik untuk mengaktifkan"
                                }
                                aria-label={
                                    soundEnabled
                                        ? "Bisukan suara notifikasi"
                                        : "Aktifkan suara notifikasi"
                                }
                                className="rounded-lg p-1.5 text-text-muted transition-colors hover:bg-surface-muted hover:text-text-primary sm:p-2"
                            >
                                {soundEnabled ? (
                                    <Volume2 className="h-[18px] w-[18px]" />
                                ) : (
                                    <VolumeX className="h-[18px] w-[18px] opacity-60" />
                                )}
                            </button>

                            {(role === "owner" || role === "karyawan") && (
                                <button
                                    type="button"
                                    onClick={() => setQuickNoteModalOpen(true)}
                                    aria-label="Buat Note"
                                    className="inline-flex h-9 items-center gap-1.5 rounded-lg bg-navy px-2.5 text-[13px] font-semibold text-white shadow-xs transition-colors hover:bg-navy-hover sm:px-3"
                                >
                                    <StickyNote className="h-4 w-4" />
                                    <span className="hidden sm:inline">
                                        Buat Note
                                    </span>
                                </button>
                            )}

                            <button
                                type="button"
                                onClick={() => setNotifOpen((prev) => !prev)}
                                className="relative rounded-lg p-2 text-text-muted transition-colors hover:bg-surface-muted hover:text-text-primary"
                                aria-label={`Notifikasi${alertCount > 0 ? ` (${alertCount})` : ""}`}
                                aria-expanded={notifOpen}
                            >
                                <Bell className="h-[18px] w-[18px]" />
                                {alertCount > 0 && (
                                    <span className="absolute top-0.5 right-0.5 flex h-4 min-w-4 items-center justify-center rounded-full bg-accent px-1 text-[11px] font-semibold text-white ring-2 ring-surface tabular-nums">
                                        {alertCount > 99 ? "99+" : alertCount}
                                    </span>
                                )}
                            </button>

                            {notifOpen && (
                                <>
                                    <div
                                        aria-hidden
                                        onClick={() => setNotifOpen(false)}
                                        className="fixed inset-0 z-40"
                                    />
                                    <div className="fixed inset-x-3 top-[4.25rem] z-50 max-h-[calc(100dvh-6.25rem)] overflow-y-auto rounded-xl border border-border-subtle bg-surface p-2 shadow-xl sm:absolute sm:inset-x-auto sm:top-12 sm:right-0 sm:max-h-[80vh] sm:w-80">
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
                                        {role === "administrator" ? (
                                            <>
                                                <Link
                                                    href="/admin/alerts"
                                                    onClick={() =>
                                                        setNotifOpen(false)
                                                    }
                                                    className="flex items-center justify-between rounded-lg bg-rose-50/70 px-2.5 py-2 text-[13px] font-semibold text-rose-900 transition-colors hover:bg-rose-100/80"
                                                >
                                                    <span>
                                                        Alert gangguan API /
                                                        Webhook
                                                    </span>
                                                    <span className="tabular-nums font-bold text-rose-600">
                                                        {openSystemAlertsCount}
                                                    </span>
                                                </Link>
                                                {(liveAdminAlerts?.alerts ?? [])
                                                    .slice(0, 2)
                                                    .map((item) => (
                                                        <Link
                                                            key={item.id}
                                                            href="/admin/alerts"
                                                            onClick={() =>
                                                                setNotifOpen(
                                                                    false,
                                                                )
                                                            }
                                                            className="block rounded-lg border border-rose-200/70 bg-surface-muted/40 px-2.5 py-1.5 text-[11px] hover:bg-surface-muted"
                                                        >
                                                            <p className="truncate font-semibold text-text-primary">
                                                                {item.title}
                                                            </p>
                                                            <p className="truncate text-text-muted">
                                                                {
                                                                    item.channel_name
                                                                }{" "}
                                                                · {item.message}
                                                            </p>
                                                        </Link>
                                                    ))}
                                                <Link
                                                    href="/update-tim"
                                                    onClick={() =>
                                                        setNotifOpen(false)
                                                    }
                                                    className="flex items-center justify-between rounded-lg bg-indigo-50/70 px-2.5 py-2 text-[13px] font-semibold text-navy transition-colors hover:bg-indigo-100/80"
                                                >
                                                    <span>
                                                        Update Tim (Chat Semua
                                                        Orang)
                                                    </span>
                                                    <span className="tabular-nums font-bold text-navy">
                                                        {props.navStats
                                                            ?.unreadTeamUpdates ??
                                                            0}
                                                    </span>
                                                </Link>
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
                                                    <span className="tabular-nums font-semibold text-rose-600">
                                                        {props.navStats
                                                            ?.failedSyncs24h ??
                                                            0}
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
                                                    <span className="tabular-nums font-semibold text-amber-600">
                                                        {props.navStats
                                                            ?.failedLogins24h ??
                                                            0}
                                                    </span>
                                                </Link>
                                                <Link
                                                    href="/admin/assistant-reports"
                                                    onClick={() =>
                                                        setNotifOpen(false)
                                                    }
                                                    className="flex items-center justify-between rounded-lg px-2.5 py-2 text-[13px] text-text-primary transition-colors hover:bg-surface-muted"
                                                >
                                                    <span>
                                                        Laporan masalah asisten
                                                    </span>
                                                    <span className="tabular-nums font-semibold text-rose-600">
                                                        {props.navStats
                                                            ?.assistantReports ??
                                                            0}
                                                    </span>
                                                </Link>
                                            </>
                                        ) : (
                                            <>
                                                {role === "owner" &&
                                                    openSystemAlertsCount >
                                                        0 && (
                                                        <div className="mb-1 space-y-1 rounded-lg border border-rose-200 bg-rose-50/70 p-2">
                                                            <div className="flex items-center justify-between text-[12px] font-semibold text-rose-900">
                                                                <span>
                                                                    Gangguan
                                                                    Koneksi API
                                                                </span>
                                                                <span className="tabular-nums font-bold text-rose-600">
                                                                    {
                                                                        openSystemAlertsCount
                                                                    }
                                                                </span>
                                                            </div>
                                                            {(
                                                                liveAdminAlerts?.alerts ??
                                                                []
                                                            )
                                                                .slice(0, 2)
                                                                .map((item) => (
                                                                    <div
                                                                        key={
                                                                            item.id
                                                                        }
                                                                        className="text-[11px] text-rose-900/90"
                                                                    >
                                                                        <p className="truncate font-semibold">
                                                                            {
                                                                                item.title
                                                                            }
                                                                        </p>
                                                                        <p className="truncate text-rose-800/80">
                                                                            {
                                                                                item.channel_name
                                                                            }{" "}
                                                                            ·{" "}
                                                                            {
                                                                                item.message
                                                                            }
                                                                        </p>
                                                                    </div>
                                                                ))}
                                                            <p className="text-[10px] text-rose-700">
                                                                Infokan
                                                                Administrator
                                                                untuk perbaikan.
                                                            </p>
                                                        </div>
                                                    )}
                                                <Link
                                                    href="/tasks"
                                                    onClick={() =>
                                                        setNotifOpen(false)
                                                    }
                                                    className="flex items-center justify-between rounded-lg px-2.5 py-2 text-[13px] text-text-primary transition-colors hover:bg-surface-muted"
                                                >
                                                    <span>Pesan masuk</span>
                                                    <span className="tabular-nums font-semibold text-navy">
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
                                                    <span>
                                                        Pesanan siap kirim
                                                    </span>
                                                    <span className="tabular-nums font-semibold text-navy">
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
                                                    <span>
                                                        SKU di batas buffer
                                                    </span>
                                                    <span className="tabular-nums font-semibold text-rose-600">
                                                        {props.navStats
                                                            ?.lowStock ?? 0}
                                                    </span>
                                                </Link>
                                            </>
                                        )}
                                    </div>
                                    <ActivityFeedList
                                        feed={activity.feed}
                                        onNavigate={() => setNotifOpen(false)}
                                    />
                                    </div>
                                </>
                            )}

                            <Link
                                href="/account/security"
                                title="Profil saya"
                                className="flex items-center gap-2 rounded-lg p-1 transition-colors hover:bg-surface-muted md:hidden"
                            >
                                <RolePersonAvatar
                                    variant={
                                        role === "owner" ? "owner" : "karyawan"
                                    }
                                    avatarUrl={user?.avatar_url}
                                    preset={avatarPreset}
                                    size="sm"
                                />
                            </Link>
                        </div>
                    </div>

                    {mobileSearchOpen && (
                        <form
                            onSubmit={(e) => {
                                setMobileSearchOpen(false);
                                handleSearchSubmit(e);
                            }}
                            className="border-t border-border-subtle px-3 py-2.5 md:hidden"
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
                                        onFocus={() => setSearchFocused(true)}
                                        onBlur={() => setSearchFocused(false)}
                                        placeholder={
                                            role === "administrator"
                                                ? "Cari produk / log sinkron..."
                                                : "Cari NOT, pesanan, pelanggan..."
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
                                    {searchFocused && (
                                        <SearchResults
                                            term={searchTerm}
                                            {...globalSearch}
                                            onPick={closeSearch}
                                        />
                                    )}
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
                    const flashKind = props.flash.error ? "error" : "success";
                    const flashKey = flashText
                        ? `${flashKind}:${flashText}`
                        : null;

                    if (!flashText || flashKey === dismissedFlashKey) {
                        return null;
                    }

                    return (
                        <div className="fixed inset-x-3 top-[4.25rem] z-50 sm:inset-x-auto sm:top-20 sm:right-6 sm:w-full sm:max-w-md">
                            <div
                                role="status"
                                className={`flex items-start justify-between gap-3 rounded-xl border px-4 py-3 text-[13px] font-medium shadow-xl backdrop-blur-md ${
                                    flashKind === "error"
                                        ? "border-rose-200 bg-rose-50/95 text-rose-900"
                                        : "border-emerald-200 bg-emerald-50/95 text-emerald-900"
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

                <main className="mx-auto w-full max-w-[1440px] flex-1 px-3 pt-3 pb-24 sm:px-5 sm:pt-4 md:px-6 md:pt-5 md:pb-10 lg:px-8 lg:pt-6">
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
                                className="rounded-lg bg-amber-600 px-2.5 py-1 text-[11px] font-semibold text-white hover:bg-amber-700"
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
                                className="inline-flex items-center gap-1 rounded-lg bg-navy px-2.5 py-1 text-[11px] font-semibold text-white hover:bg-navy-hover"
                            >
                                <RefreshCw className="h-3 w-3" />
                                Perbarui Sekarang
                            </button>
                        </div>
                    )}
                    {(role === "administrator" || role === "owner") &&
                        openSystemAlertsCount > 0 &&
                        !url.startsWith("/admin/alerts") &&
                        liveAdminAlerts?.alerts[0] && (
                            <div
                                role="alert"
                                className={`mb-3 flex flex-wrap items-center justify-between gap-2.5 rounded-xl border px-3.5 py-2.5 text-xs ${
                                    liveAdminAlerts.critical_count > 0
                                        ? "border-rose-300 bg-rose-50 text-rose-950"
                                        : "border-amber-300 bg-amber-50 text-amber-950"
                                }`}
                            >
                                <div className="flex min-w-0 flex-1 items-start gap-2">
                                    <AlertTriangle
                                        className={`mt-0.5 h-4 w-4 shrink-0 ${
                                            liveAdminAlerts.critical_count > 0
                                                ? "text-rose-600"
                                                : "text-amber-600"
                                        }`}
                                    />
                                    <div className="min-w-0">
                                        <p className="font-semibold">
                                            {openSystemAlertsCount} gangguan API
                                            aktif —{" "}
                                            {liveAdminAlerts.alerts[0].title}
                                        </p>
                                        <p className="truncate text-[11px] opacity-90">
                                            {
                                                liveAdminAlerts.alerts[0]
                                                    .channel_name
                                            }
                                            :{" "}
                                            {liveAdminAlerts.alerts[0].message}
                                        </p>
                                    </div>
                                </div>
                                {role === "administrator" ? (
                                    <div className="flex shrink-0 items-center gap-1.5">
                                        {liveAdminAlerts.alerts[0]
                                            .action_url && (
                                            <Link
                                                href={
                                                    liveAdminAlerts.alerts[0]
                                                        .action_url
                                                }
                                                className="rounded-lg border border-current/20 bg-white/80 px-2.5 py-1 text-[11px] font-semibold hover:bg-white"
                                            >
                                                Perbaiki
                                            </Link>
                                        )}
                                        <Link
                                            href="/admin/alerts"
                                            className={`rounded-lg px-2.5 py-1 text-[11px] font-semibold text-white ${
                                                liveAdminAlerts.critical_count >
                                                0
                                                    ? "bg-rose-600 hover:bg-rose-700"
                                                    : "bg-amber-600 hover:bg-amber-700"
                                            }`}
                                        >
                                            Lihat Semua Alert
                                        </Link>
                                    </div>
                                ) : (
                                    <span className="shrink-0 rounded-lg border border-current/20 bg-white/75 px-2.5 py-1 text-[11px] font-semibold">
                                        Minta Administrator perbaiki
                                    </span>
                                )}
                            </div>
                        )}
                    <PinnedNotesBanner
                        role={role}
                        pinnedNotes={props.pinnedNotes ?? []}
                        currentUrl={url}
                        onOpenQuickNote={
                            role === "owner"
                                ? () => setQuickNoteModalOpen(true)
                                : undefined
                        }
                    />
                    {children}
                </main>
            </div>

            {user && (
                <>
                    <AccessRequestDialog />
                    <ActivityToast
                        item={notifOpen ? null : activity.toast}
                        onClose={activity.dismissToast}
                    />
                </>
            )}
            {user && (
                <AssistantWidget
                    userId={user.id}
                    firstName={(user.name ?? "").split(" ")[0]}
                    currentUrl={url}
                    assistantName={props.assistant?.name}
                    avatarUrl={props.assistant?.avatar_url ?? null}
                    aiEnabled={props.assistant?.ai ?? false}
                />
            )}

            {/* Mobile Floating Bottom Navigation Bar disesuaikan per Role */}
            <nav
                aria-label="Navigasi Mobile"
                className="pb-safe fixed inset-x-0 bottom-0 z-40 grid grid-cols-5 items-end border-t border-border-subtle bg-surface/95 px-2 pt-1.5 shadow-[0_-6px_24px_rgba(23,26,47,0.08)] backdrop-blur-md md:hidden"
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
                                    ? "text-navy"
                                    : "text-text-muted hover:text-text-primary"
                            }`}
                        >
                            <div className="relative">
                                <Icon className="h-5 w-5" />
                                {typeof item.badge === "number" &&
                                    item.badge > 0 && (
                                        <span className="tabular-nums absolute -top-1.5 -right-2.5 flex h-4 min-w-4 items-center justify-center rounded-full bg-rose-500 px-1 text-[11px] font-semibold text-white">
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
                                    ? "text-navy"
                                    : "text-text-muted hover:text-text-primary"
                            }`}
                        >
                            <div className="relative">
                                <Icon className="h-5 w-5" />
                                {typeof item.badge === "number" &&
                                    item.badge > 0 && (
                                        <span className="tabular-nums absolute -top-1.5 -right-2.5 flex h-4 min-w-4 items-center justify-center rounded-full bg-rose-500 px-1 text-[11px] font-semibold text-white">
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
                <div className="fixed inset-0 z-50 flex items-end justify-center bg-slate-950/45 md:hidden">
                    <div
                        className="fixed inset-0"
                        onClick={() => setQuickSheetOpen(false)}
                    />
                    <div className="pb-safe relative z-10 max-h-[85dvh] w-full overflow-y-auto rounded-t-3xl bg-surface p-5 shadow-2xl">
                        <div className="mx-auto mb-4 h-1 w-10 rounded-full bg-slate-200" />
                        <div className="mb-3 flex items-center justify-between">
                            <h3 className="text-sm font-semibold text-text-primary">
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

                        <div className="grid grid-cols-2 gap-2.5 text-xs font-semibold [&_a]:min-w-0 [&_a]:truncate [&_button]:min-w-0 [&_button]:truncate">
                            {role === "administrator" ? (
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
                            ) : role === "owner" ? (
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
                                            router.post("/orders/sync-all");
                                        }}
                                        className="flex items-center gap-2 rounded-lg border border-border-subtle bg-surface px-3.5 py-3 text-text-primary hover:bg-surface-muted"
                                    >
                                        <RefreshCw className="h-4 w-4 shrink-0 text-navy" />
                                        Sync Order
                                    </button>
                                    <a
                                        href="/reports/export?mode=daily"
                                        onClick={() => setQuickSheetOpen(false)}
                                        className="flex items-center gap-2 rounded-lg border border-border-subtle bg-surface px-3.5 py-3 text-text-primary hover:bg-surface-muted"
                                    >
                                        <FileSpreadsheet className="h-4 w-4 shrink-0 text-emerald-600" />
                                        Excel Harian
                                    </a>
                                    <a
                                        href="/reports/export?mode=monthly"
                                        onClick={() => setQuickSheetOpen(false)}
                                        className="flex items-center gap-2 rounded-lg border border-border-subtle bg-surface px-3.5 py-3 text-text-primary hover:bg-surface-muted"
                                    >
                                        <FileSpreadsheet className="h-4 w-4 shrink-0 text-accent" />
                                        Excel Bulanan
                                    </a>
                                    <a
                                        href="/reports/export?mode=yearly"
                                        onClick={() => setQuickSheetOpen(false)}
                                        className="flex items-center gap-2 rounded-lg border border-border-subtle bg-surface px-3.5 py-3 text-text-primary hover:bg-surface-muted"
                                    >
                                        <Download className="h-4 w-4 shrink-0 text-navy" />
                                        Excel Tahunan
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
                                    <Link
                                        href="/tasks"
                                        onClick={() => setQuickSheetOpen(false)}
                                        className="flex items-center gap-2 rounded-lg border border-border-subtle bg-surface px-3.5 py-3 text-text-primary hover:bg-surface-muted"
                                    >
                                        <ClipboardCheck className="h-4 w-4 shrink-0 text-navy" />
                                        Catatan Tim
                                    </Link>
                                    <button
                                        type="button"
                                        onClick={() => {
                                            setQuickSheetOpen(false);
                                            router.post("/orders/sync-all");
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
                            {(role === "owner" || role === "karyawan") && (
                                <a
                                    href="/not-app"
                                    onClick={() => setQuickSheetOpen(false)}
                                    className="flex items-center gap-2 rounded-lg border border-indigo-200 bg-indigo-50/70 px-3.5 py-3 text-navy hover:bg-indigo-100/70"
                                >
                                    <Smartphone className="h-4 w-4 shrink-0 text-navy" />
                                    Aplikasi HP NOT
                                </a>
                            )}
                            {installPrompt && (
                                <button
                                    type="button"
                                    onClick={() => {
                                        setQuickSheetOpen(false);
                                        void handleInstallApp();
                                    }}
                                    className="col-span-2 flex items-center justify-center gap-2 rounded-lg border border-border-subtle bg-surface px-3.5 py-3 text-navy hover:bg-surface-muted"
                                >
                                    <Download className="h-4 w-4 shrink-0" />
                                    Pasang Aplikasi HP Junso
                                </button>
                            )}
                        </div>
                    </div>
                </div>
            )}

            {(role === "owner" || role === "karyawan") && (
                <OwnerQuickNoteModal
                    open={quickNoteModalOpen}
                    onClose={() => setQuickNoteModalOpen(false)}
                    currentUrl={url}
                    assignees={props.quickTaskAssignees ?? []}
                    currentUserId={user?.id ?? null}
                    canPin={role === "owner"}
                />
            )}

            <CommandPalette
                open={paletteOpen}
                role={role}
                onClose={() => setPaletteOpen(false)}
            />
        </div>
    );
}
