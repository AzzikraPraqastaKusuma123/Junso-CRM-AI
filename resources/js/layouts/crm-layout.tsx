import { Link, router, usePage } from "@inertiajs/react";
import {
    CalendarClock,
    Activity,
    Globe,
    AlertTriangle,
    BarChart3,
    Bell,
    ChevronsUpDown,
    Boxes,
    Calculator,
    Clapperboard,
    CalendarDays,
    ClipboardCheck,
    ClipboardList,
    Clock,
    Download,
    FileSpreadsheet,
    Fingerprint,
    KeyRound,
    DatabaseBackup,
    LayoutGrid,
    LogOut,
    Menu,
    MessageSquare,
    Plus,
    Radio,
    RefreshCw,
    Search,
    Settings,
    ShieldCheck,
    ShoppingBag,
    SlidersHorizontal,
    Star,
    StickyNote,
    Store,
    Terminal,
    UserPlus,
    Users,
    Video,
    Volume2,
    VolumeX,
    X,
    LifeBuoy,
    ChevronDown,
    Sparkles,
    LibraryBig,
    Handshake,
    PackageCheck,
    PenSquare,
    TrendingUp,
} from "lucide-react";
import { useEffect, useRef, useState } from "react";
import { PetFaceIcon } from "@/components/attendance/pet-face-icon";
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
import { OPEN_ASSISTANT_EVENT } from "@/components/assistant-blocks";
import { AssistantWidget } from "@/components/assistant-widget";
import { CommandPalette } from "@/components/command-palette";
import { PageTourButton } from "@/components/page-tour";
import { AppNotifMute } from "@/components/app-notif-mute";
import { WebPushNotificationControl } from "@/components/web-push-control";
import { ErrorBoundary } from "@/components/error-boundary";
import { SearchResults, useGlobalSearch } from "@/components/global-search";
import { useLiveSync } from "@/hooks/use-live-sync";
import { useModalBehavior } from "@/hooks/use-modal-behavior";
import {
    PULSE_ALERT_EVENT,
    PULSE_NOT_EVENT,
    useRealtimePulse,
} from "@/hooks/use-realtime-pulse";
import { stopAndroidLive } from "@/lib/attendance-live";
import { safeLocalGet, safeLocalSet } from "@/lib/safe-storage";
import type { AdminAlertsSummary, SharedProps } from "@/types";
import {
    AttendanceLiveTracker,
    attendanceBadge,
    useAttendanceStatus,
} from "@/components/attendance/live-tracker";

type NavItem = {
    label: string;
    shortLabel: string;
    href: string;
    icon: React.ComponentType<{ className?: string }>;
    badge?: number;
    /** Badge merah: butuh perhatian (stok minimum, sync/login gagal). */
    alert?: boolean;
    /** Badge merah menyala berdenyut, misalnya lewat jam peringatan absen. */
    pulse?: boolean;
    /** Sub-menu dari item di atasnya, ditampilkan menjorok. */
    sub?: boolean;
};

type NavGroup = { title?: string; items: NavItem[] };

const COLLAPSE_KEY = "junso.sidebar.collapsed";
/** Grup menu yang dilipat pengguna, disimpan per perangkat. */
const NAV_CLOSED_KEY = "junso.nav.closed.v2";
const ADMIN_DEFAULT_CLOSED_GROUPS = [
    "Operasional Toko",
    "Marketing dan Studio",
    "Agen AI SOP",
];
const KARYAWAN_DEFAULT_CLOSED_GROUPS = ["Agen AI SOP"];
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
    const [paletteOpen, setPaletteOpen] = useState(false);
    const [soundEnabled, setSoundEnabled] = useState(true);
    const [quickSheetOpen, setQuickSheetOpen] = useState(false);
    const [quickNoteModalOpen, setQuickNoteModalOpen] = useState(false);
    const [notifOpen, setNotifOpen] = useState(false);
    const notifRef = useRef<HTMLDivElement | null>(null);
    useModalBehavior(mobileOpen, () => setMobileOpen(false));
    useModalBehavior(quickSheetOpen, () => setQuickSheetOpen(false));
    useLiveSync(url);
    const activity = useActivityFeed(props.activity);
    const { markRead: markActivityRead } = activity;
    // Membuka lonceng = perubahan dianggap sudah dibaca (sorotan tetap tampil sampai ditutup).
    useEffect(() => {
        if (!notifOpen) return;
        const id = window.setTimeout(markActivityRead, 1500);
        const onDocClick = (e: MouseEvent) => {
            if (notifRef.current && !notifRef.current.contains(e.target as Node)) {
                setNotifOpen(false);
            }
        };
        const onKey = (e: KeyboardEvent) => {
            if (e.key === "Escape") setNotifOpen(false);
        };
        document.addEventListener("mousedown", onDocClick);
        document.addEventListener("keydown", onKey);
        return () => {
            window.clearTimeout(id);
            document.removeEventListener("mousedown", onDocClick);
            document.removeEventListener("keydown", onKey);
        };
    }, [notifOpen, markActivityRead]);
    const [userMenuOpen, setUserMenuOpen] = useState(false);
    useModalBehavior(userMenuOpen, () => setUserMenuOpen(false), {
        lockScroll: false,
    });
    const [collapsed, setCollapsed] = useState(false);
    const [compactDensity, setCompactDensity] = useState(false);
    const [isDesktop, setIsDesktop] = useState(true);
    const [tabletExpanded, setTabletExpanded] = useState(false);
    const [closedGroups, setClosedGroups] = useState<string[]>(() =>
        props.auth.user?.role === "administrator"
            ? ADMIN_DEFAULT_CLOSED_GROUPS
            : props.auth.user?.role === "karyawan"
              ? KARYAWAN_DEFAULT_CLOSED_GROUPS
              : [],
    );

    useEffect(() => {
        try {
            const raw = safeLocalGet(NAV_CLOSED_KEY);
            if (raw === null) {
                if (props.auth.user?.role === "administrator") {
                    setClosedGroups(ADMIN_DEFAULT_CLOSED_GROUPS);
                } else if (props.auth.user?.role === "karyawan") {
                    setClosedGroups(KARYAWAN_DEFAULT_CLOSED_GROUPS);
                }
                return;
            }
            const parsed: unknown = JSON.parse(raw);
            if (Array.isArray(parsed)) {
                setClosedGroups(parsed.filter((v) => typeof v === "string"));
            }
        } catch {
            // Data rusak diabaikan, pakai bawaan peran.
        }
    }, [props.auth.user?.role]);

    const toggleGroup = (title: string) =>
        setClosedGroups((prev) => {
            const next = prev.includes(title)
                ? prev.filter((t) => t !== title)
                : [...prev, title];
            safeLocalSet(NAV_CLOSED_KEY, JSON.stringify(next));
            return next;
        });

    // Dibaca setelah mount agar markup awal sama dengan server (tanpa hydration mismatch).
    useEffect(() => {
        setCollapsed(safeLocalGet(COLLAPSE_KEY) === "1");
        setSoundEnabled(safeLocalGet(SOUND_KEY) !== "0");
        const isCompact = safeLocalGet("junso_table_density") === "compact";
        setCompactDensity(isCompact);
        document.documentElement.dataset.density = isCompact
            ? "compact"
            : "comfortable";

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
            safeLocalSet(COLLAPSE_KEY, prev ? "0" : "1");
            return !prev;
        });
    };
    const toggleDensity = () =>
        setCompactDensity((prev) => {
            const next = !prev;
            safeLocalSet(
                "junso_table_density",
                next ? "compact" : "comfortable",
            );
            document.documentElement.dataset.density = next
                ? "compact"
                : "comfortable";
            return next;
        });

    const toggleSound = () =>
        setSoundEnabled((prev) => {
            const next = !prev;
            safeLocalSet(SOUND_KEY, next ? "1" : "0");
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
    };
    const [isOnline, setIsOnline] = useState(
        typeof window === "undefined" ? true : window.navigator.onLine,
    );
    const [mobileImeOpen, setMobileImeOpen] = useState(false);

    // Tinggi jendela asli untuk layar komputer. Firefox kadang tidak menghitung ulang 100dvh
    // setelah zoom diubah, sehingga halaman terpotong dan bagian bawah kosong.
    useEffect(() => {
        if (typeof window === "undefined") {
            return;
        }
        const root = document.documentElement;
        const sync = () =>
            root.style.setProperty("--app-h", `${window.innerHeight}px`);
        sync();
        window.addEventListener("resize", sync);
        return () => {
            window.removeEventListener("resize", sync);
            root.style.removeProperty("--app-h");
        };
    }, []);

    // Deteksi virtual keyboard pada Android WebView (junso:android-ime) dan browser HP (visualViewport)
    // agar bottom navigation tidak naik menutupi input atau tombol simpan.
    useEffect(() => {
        if (typeof window === "undefined") {
            return;
        }
        // Tandai WebView Android agar CSS tidak menggandakan padding inset yang sudah ditangani MainActivity.
        if ((window as unknown as { JunsoAndroid?: unknown }).JunsoAndroid) {
            document.body.dataset.androidApp = "1";
        }
        let maxHeight = window.innerHeight;
        const onAndroidIme = (ev: Event) => {
            const detail = (ev as CustomEvent<{ open?: boolean }>).detail;
            setMobileImeOpen(Boolean(detail?.open));
        };
        window.addEventListener("junso:android-ime", onAndroidIme);

        const vv = window.visualViewport;
        const isEditableFocused = () => {
            const active = document.activeElement;
            if (!active) return false;
            const tag = active.tagName;
            return (
                tag === "INPUT" ||
                tag === "TEXTAREA" ||
                tag === "SELECT" ||
                (active as HTMLElement).isContentEditable
            );
        };
        const onViewportResize = () => {
            if (!vv || window.innerWidth >= 768) {
                setMobileImeOpen(false);
                return;
            }
            const h = Math.round(vv.height * vv.scale);
            if (window.innerHeight > maxHeight) maxHeight = window.innerHeight;
            if (h > maxHeight) maxHeight = h;
            setMobileImeOpen(isEditableFocused() && maxHeight - h > 140);
        };
        const onOrientationChange = () => {
            maxHeight = window.innerHeight;
            setMobileImeOpen(false);
        };
        let focusScrollTimer = 0;
        const onFocusIn = (ev: FocusEvent) => {
            if (window.innerWidth >= 768) {
                return;
            }
            const target = ev.target;
            if (
                target instanceof HTMLInputElement ||
                target instanceof HTMLTextAreaElement ||
                target instanceof HTMLSelectElement
            ) {
                window.clearTimeout(focusScrollTimer);
                focusScrollTimer = window.setTimeout(() => {
                    target.scrollIntoView({
                        behavior: "smooth",
                        block: "nearest",
                    });
                }, 220);
            }
        };
        vv?.addEventListener("resize", onViewportResize);
        window.addEventListener("orientationchange", onOrientationChange);
        document.addEventListener("focusin", onFocusIn);

        return () => {
            window.clearTimeout(focusScrollTimer);
            window.removeEventListener("junso:android-ime", onAndroidIme);
            vv?.removeEventListener("resize", onViewportResize);
            window.removeEventListener("orientationchange", onOrientationChange);
            document.removeEventListener("focusin", onFocusIn);
        };
    }, []);

    const user = props.auth.user;
    const role = user?.role ?? "karyawan";
    const homePath = user?.home_path ?? "/karyawan";
    // Absensi: tanda merah menyala di menu dan titik kerja real time selama jam kerja.
    const attendanceStatus = useAttendanceStatus(
        Boolean(user) && (role === "karyawan" || role === "owner"),
    );
    const attendanceAlert = attendanceBadge(attendanceStatus);
    const {
        checkingUpdate,
        updateCheckNote,
        checkForUpdatesNow,
    } = useRealtimePulse(Boolean(user));
    const [notToast, setNotToast] = useState<{
        id: string;
        title: string;
        body: string;
        url: string;
        section: string;
    } | null>(null);
    const notCursorRef = useRef<{ afterMsg: number; afterTask: number } | null>(
        null,
    );
    const [liveAdminAlerts, setLiveAdminAlerts] =
        useState<AdminAlertsSummary | null>(props.adminAlerts ?? null);

    // Popup banner real-time di browser saat pesan NOT / Asisten Junso baru masuk di luar halaman NOT.
    useEffect(() => {
        if (!user || typeof window === "undefined") {
            return;
        }
        const isAndroidApk = Boolean(
            (window as unknown as { JunsoAndroid?: unknown }).JunsoAndroid ||
                navigator.userAgent.includes("JunsoNotAndroid"),
        );
        if (isAndroidApk) {
            return;
        }

        let cancelled = false;
        const syncNotFeed = async (notify: boolean) => {
            try {
                const cursor = notCursorRef.current;
                const query = cursor
                    ? `?after_msg=${cursor.afterMsg}&after_task=${cursor.afterTask}`
                    : "";
                const res = await fetch(`/not-app/notifications${query}`, {
                    headers: { Accept: "application/json" },
                    credentials: "same-origin",
                });
                if (!res.ok || cancelled) return;
                const data = (await res.json()) as {
                    after_msg?: number;
                    after_task?: number;
                    items?: Array<{
                        id?: string;
                        title?: string;
                        body?: string;
                        url?: string;
                        section?: string;
                    }>;
                };
                if (
                    typeof data.after_msg === "number" &&
                    typeof data.after_task === "number"
                ) {
                    notCursorRef.current = {
                        afterMsg: data.after_msg,
                        afterTask: data.after_task,
                    };
                }
                const onNotPage =
                    url.startsWith("/tasks") || url.startsWith("/update-tim");
                if (
                    notify &&
                    !onNotPage &&
                    Array.isArray(data.items) &&
                    data.items.length > 0
                ) {
                    const last = data.items[data.items.length - 1];
                    const cleanUrl = (last.url || "/tasks").replace(
                        /[?&]app=not\b/,
                        "",
                    );
                    setNotToast({
                        id: String(last.id ?? Date.now()),
                        title: String(last.title ?? "NOT Junso"),
                        body: String(last.body ?? "Ada pesan baru."),
                        url: cleanUrl || "/tasks",
                        section: String(last.section ?? "NOT"),
                    });
                    if (soundEnabled) playAlertChime();
                    window.setTimeout(() => setNotToast(null), 7000);
                }
            } catch {
                // Abaikan error jaringan sesaat.
            }
        };

        if (notCursorRef.current === null) {
            void syncNotFeed(false);
        }
        const onNotPulse = () => void syncNotFeed(true);
        window.addEventListener(PULSE_NOT_EVENT, onNotPulse);
        return () => {
            cancelled = true;
            window.removeEventListener(PULSE_NOT_EVENT, onNotPulse);
        };
    }, [user, url, soundEnabled]);

    useEffect(() => {
        setLiveAdminAlerts(props.adminAlerts ?? null);
    }, [props.adminAlerts]);

    // Polling real-time khusus Administrator setiap 30 detik (saat tab aktif)
    // agar gangguan API, Webhook, atau Token langsung muncul tanpa perlu refresh halaman.
    useEffect(() => {
        if (role !== "administrator" || typeof window === "undefined") {
            return;
        }

        let cancelled = false;
        const poll = async () => {
            if (document.visibilityState !== "visible") {
                return;
            }
            try {
                const res = await fetch("/admin/alerts/live", {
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

        const onAlertPulse = () => void poll();
        window.addEventListener(PULSE_ALERT_EVENT, onAlertPulse);
        const timer = window.setInterval(poll, 30_000);
        return () => {
            cancelled = true;
            window.removeEventListener(PULSE_ALERT_EVENT, onAlertPulse);
            window.clearInterval(timer);
        };
    }, [role]);

    const openSystemAlertsCount =
        role === "administrator"
            ? (liveAdminAlerts?.open_count ??
              props.navStats?.openSystemAlerts ??
              0)
            : 0;
    const stockAlerts =
        role === "administrator" ? null : (props.stockAlerts ?? null);
    const apiStatus =
        role === "administrator" ? (props.apiConnectionStatus ?? null) : null;
    const stockAlertTotal =
        role === "administrator"
            ? 0
            : (stockAlerts?.total_count ?? props.navStats?.lowStock ?? 0);
    const apiDisconnectedCount =
        role === "administrator" ? (apiStatus?.disconnected_count ?? 0) : 0;

    // Bunyikan nada halus saat jumlah notifikasi baru / alert sistem / stok menipis bertambah secara real-time.
    const prevSignalRef = useRef<{
        unread: number;
        sysAlerts: number;
        lowStock: number;
    } | null>(null);
    useEffect(() => {
        const current = {
            unread: activity.feed.unread,
            sysAlerts: openSystemAlertsCount,
            lowStock: stockAlertTotal,
        };
        if (prevSignalRef.current !== null && soundEnabled) {
            if (
                current.unread > prevSignalRef.current.unread ||
                current.sysAlerts > prevSignalRef.current.sysAlerts ||
                current.lowStock > prevSignalRef.current.lowStock
            ) {
                playAlertChime();
            }
        }
        prevSignalRef.current = current;
    }, [activity.feed.unread, openSystemAlertsCount, stockAlertTotal, soundEnabled]);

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

        window.addEventListener("online", onOnline);
        window.addEventListener("offline", onOffline);
        return () => {
            window.removeEventListener("online", onOnline);
            window.removeEventListener("offline", onOffline);
        };
    }, []);

    const handleSearchSubmit = (e: React.FormEvent) => {
        e.preventDefault();
        const q = searchTerm.trim();
        if (!q) {
            return;
        }
        if (role === "administrator") {
            const firstHit = globalSearch.groups?.[0]?.items?.[0];
            if (firstHit?.href) {
                closeSearch();
                router.visit(firstHit.href);
                return;
            }
            if (q.toUpperCase().startsWith("JUNSO") && !q.includes("-202")) {
                router.get("/inventory", { search: q });
                return;
            }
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
        const absensi: NavItem = {
            label: "Absensi",
            shortLabel: "Absensi",
            href: "/absensi",
            icon: Fingerprint,
            badge: attendanceAlert.count > 0 ? attendanceAlert.count : undefined,
            alert: true,
            pulse: attendanceAlert.pulse,
        };
        const riwayat: NavItem = {
            label: "Riwayat Aktivitas",
            shortLabel: "Riwayat",
            href: "/riwayat-aktivitas",
            icon: Activity,
        };
        const websiteAdmin: NavItem = {
            label: "Admin Website",
            shortLabel: "Website",
            href: "/website-admin",
            icon: Globe,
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
        // Studio Editor AI di /studio, hanya untuk komputer. Di HP tombol ini memunculkan pemberitahuan.
        const studioEditor: NavItem = {
            label: "Studio Editor AI",
            shortLabel: "Editor",
            href: "/editor/buka",
            icon: Clapperboard,
        };
        // Pusat ide dan analisis konten: Tim AI Marketing.
        const timAi: NavItem = {
            label: "AI Marketing Konten",
            shortLabel: "AI Konten",
            href: "/ai-marketing",
            icon: Sparkles,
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
        const affiliateAutoChat: NavItem = {
            label: "Auto-Chat Kreator",
            shortLabel: "Auto-Chat",
            href: "/affiliates/auto-chat",
            icon: Sparkles,
        };
        const stok: NavItem = {
            label: "Stok Gudang",
            shortLabel: "Stok",
            href: "/inventory",
            icon: Boxes,
            badge: stats?.lowStock,
            alert: true,
        };
        const tokoPromo: NavItem = {
            label: "Toko dan Promo",
            shortLabel: "Toko",
            href: "/inventory?tab=toko",
            icon: Store,
        };
        const gudang: NavItem = {
            label: "Gudang dan Acara",
            shortLabel: "Gudang",
            href: "/warehouse",
            icon: ClipboardList,
        };
        // SOP Zikra: tiga agen AI dan QC Pesanan, terbuka untuk semua peran.
        const agenSop: NavGroup = {
            title: "Agen AI SOP",
            items: [
                { label: "Analisis Marketplace", shortLabel: "Marketplace", href: "/agen/marketplace", icon: TrendingUp },
                { label: "Operasional dan Affiliate", shortLabel: "Operasional", href: "/agen/operasional", icon: Handshake },
                { label: "QC dan Komplain", shortLabel: "QC", href: "/agen/qc", icon: PackageCheck },
                { label: "Asisten Konten", shortLabel: "Konten", href: "/agen/konten", icon: PenSquare },
                { label: "Jadwal AI", shortLabel: "Jadwal", href: "/agen/jadwal", icon: CalendarClock },
            ],
        };
        const webChat: NavItem = {
            label: "Chat Website",
            shortLabel: "Chat Web",
            href: "/web-chat",
            icon: MessageSquare,
            badge: stats?.webChatWaiting,
            alert: (stats?.webChatWaiting ?? 0) > 0,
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
            const runLogs: NavItem = {
                label: "Log Run Aplikasi",
                shortLabel: "Run Log",
                href: "/admin/run-logs",
                icon: Terminal,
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
            const waGroups: NavItem = {
                label: "Bot Grup WA",
                shortLabel: "Grup WA",
                href: "/admin/wa-groups",
                icon: MessageSquare,
            };

            return {
                groups: [
                    {
                        items: [
                            beranda("/admin"),
                            alertsItem,
                            setelan,
                            akun,
                        ],
                    },
                    {
                        title: "Sistem dan Koneksi",
                        items: [
                            toko,
                            tokensItem,
                            log,
                            runLogs,
                            backupItem,
                            riwayat,
                        ],
                    },
                    {
                        title: "Komunikasi dan SDM",
                        items: [
                            absensi,
                            updateTim,
                            laporanAi,
                            webChat,
                            waGroups,
                            {
                                label: "Pusat Pengetahuan",
                                shortLabel: "Pengetahuan",
                                href: "/pengetahuan",
                                icon: LibraryBig,
                            },
                        ],
                    },
                    {
                        title: "Operasional Toko",
                        items: [
                            produkAdmin,
                            tokoPromo,
                            websiteAdmin,
                            live,
                        ],
                    },
                    {
                        title: "Marketing dan Studio",
                        items: [
                            affiliate,
                            affiliateForms,
                            affiliateAutoChat,
                            timAi,
                            studioEditor,
                        ],
                    },
                    agenSop,
                ],
                mobileSlots: [beranda("/admin"), alertsItem, setelan, tokensItem],
            };
        }

        if (role === "owner") {
            return {
                groups: [
                    { items: [beranda("/owner"), not, absensi] },
                    {
                        title: "Penjualan",
                        items: [
                            pesanan,
                            acaraOffline,
                            pelanggan,
                            analisis,
                            websiteAdmin,
                        ],
                    },
                    {
                        title: "Komunikasi dan Pengetahuan",
                        items: [
                            webChat,
                            {
                                label: "Bot Grup WA",
                                shortLabel: "Grup WA",
                                href: "/admin/wa-groups",
                                icon: MessageSquare,
                            },
                            {
                                label: "Pusat Pengetahuan",
                                shortLabel: "Pengetahuan",
                                href: "/pengetahuan",
                                icon: LibraryBig,
                            },
                        ],
                    },
                    {
                        title: "Marketing",
                        items: [timAi, studioEditor, live, affiliate, affiliateForms, affiliateAutoChat],
                    },
                    agenSop,
                    { title: "Gudang dan Toko", items: [stok, tokoPromo, gudang] },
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
                                label: "Laporan Akuntansi",
                                shortLabel: "Akuntansi",
                                href: "/accurate",
                                icon: FileSpreadsheet,
                            },
                            {
                                label: "Audit Login",
                                shortLabel: "Audit",
                                href: "/owner/audit",
                                icon: ShieldCheck,
                            },
                            riwayat,
                        ],
                    },
                ],
                mobileSlots: [beranda("/owner"), not, pesanan, absensi],
            };
        }

        return {
            groups: [
                { items: [beranda("/karyawan"), not, absensi] },
                {
                    title: "Operasional",
                    items: [
                        pesanan,
                        webChat,
                        ...(props.auth.user?.wa_group_cs
                            ? [{ label: "Bot Grup WA", shortLabel: "Grup WA", href: "/admin/wa-groups", icon: MessageSquare }]
                            : []),
                        { ...stok, label: "Stok dan Toko", shortLabel: "Stok" },
                        { ...gudang, label: "Gudang", shortLabel: "Gudang" },
                    ],
                },
                {
                    title: "Konten dan Affiliate",
                    items: [timAi, studioEditor, live, affiliate, affiliateForms, affiliateAutoChat],
                },
                agenSop,
                {
                    title: "Pelanggan dan Laporan",
                    items: [pelanggan, analisis, riwayat],
                },
            ],
            mobileSlots: [beranda("/karyawan"), absensi, not, pesanan],
        };
    })();

    const isActive = (href: string): boolean => {
        if (href === "/inventory?tab=toko") {
            return url.startsWith("/inventory") && url.includes("tab=toko");
        }

        if (href === "/inventory") {
            return url.startsWith("/inventory") && !url.includes("tab=toko");
        }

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

    // Hitung hanya notifikasi dan alert mendesak agar lonceng tidak selalu penuh 99+
    // oleh antrean operasional harian (stok, pesanan, tugas sudah punya badge sendiri di menu).
    const alertCount =
        activity.feed.unread +
        (props.navStats?.webChatWaiting ?? 0) +
        (role === "administrator"
            ? openSystemAlertsCount +
              (apiDisconnectedCount > 0 ? 1 : 0) +
              (props.navStats?.unreadTeamUpdates ?? 0) +
              (props.navStats?.failedSyncs24h ?? 0) +
              (props.navStats?.failedLogins24h ?? 0) +
              (props.navStats?.assistantReports ?? 0) +
              (props.navStats?.accessRequests ?? 0) +
              (props.navStats?.passwordHelp ?? 0)
            : role === "owner"
              ? props.navStats?.pendingVips ?? 0
              : 0);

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

    const workspaceSubtitle =
        role === "administrator"
            ? "Administrator"
            : role === "owner"
              ? "Owner"
              : "Operasional";

    // Menu Favorit (Pin) dan Riwayat "Baru Dibuka" tersimpan per akun dan peran,
    // selalu disaring ketat hanya terhadap daftar menu yang boleh dibuka peran ini.
    const allNavItems = groups.flatMap((g) => g.items);
    const navByHref = new Map(allNavItems.map((it) => [it.href, it]));
    const pinStorageKey = user ? `junso_pin_nav_${user.id}_${role}` : null;
    const recentStorageKey = user
        ? `junso_recent_nav_${user.id}_${role}`
        : null;
    const [pinnedHrefs, setPinnedHrefs] = useState<string[]>([]);
    const [recentHrefs, setRecentHrefs] = useState<string[]>([]);
    const [recentOpen, setRecentOpen] = useState(false);

    useEffect(() => {
        setRecentOpen(safeLocalGet("junso_recent_nav_open") === "1");
    }, []);

    const toggleRecentOpen = () =>
        setRecentOpen((prev) => {
            const next = !prev;
            safeLocalSet("junso_recent_nav_open", next ? "1" : "0");
            return next;
        });

    const clearRecentNav = () => {
        if (!recentStorageKey) return;
        setRecentHrefs([]);
        safeLocalSet(recentStorageKey, "[]");
        setRecentOpen(false);
    };

    useEffect(() => {
        if (!pinStorageKey || !recentStorageKey) {
            setPinnedHrefs([]);
            setRecentHrefs([]);
            return;
        }
        try {
            const rawPins = safeLocalGet(pinStorageKey);
            const parsedPins: unknown = rawPins ? JSON.parse(rawPins) : [];
            setPinnedHrefs(
                Array.isArray(parsedPins)
                    ? parsedPins
                          .filter((v): v is string => typeof v === "string")
                          .slice(0, 6)
                    : [],
            );
        } catch {
            setPinnedHrefs([]);
        }
        try {
            const rawRec = safeLocalGet(recentStorageKey);
            const parsedRec: unknown = rawRec ? JSON.parse(rawRec) : [];
            setRecentHrefs(
                Array.isArray(parsedRec)
                    ? parsedRec
                          .filter((v): v is string => typeof v === "string")
                          .slice(0, 4)
                    : [],
            );
        } catch {
            setRecentHrefs([]);
        }
    }, [pinStorageKey, recentStorageKey]);

    useEffect(() => {
        if (!recentStorageKey) return;
        const matched = allNavItems.find(
            (it) => it.href !== homePath && isActive(it.href),
        );
        if (!matched) return;
        setRecentHrefs((prev) => {
            if (prev[0] === matched.href) return prev;
            const next = [
                matched.href,
                ...prev.filter((h) => h !== matched.href),
            ].slice(0, 4);
            safeLocalSet(recentStorageKey, JSON.stringify(next));
            return next;
        });
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [url, recentStorageKey]);

    const togglePinNav = (href: string) => {
        if (!pinStorageKey) return;
        setPinnedHrefs((prev) => {
            const next = prev.includes(href)
                ? prev.filter((h) => h !== href)
                : [href, ...prev].slice(0, 6);
            safeLocalSet(pinStorageKey, JSON.stringify(next));
            return next;
        });
    };

    const pinnedItems = pinnedHrefs
        .map((href) => navByHref.get(href))
        .filter((it): it is NavItem => Boolean(it));
    const recentItems = recentHrefs
        .filter((href) => !pinnedHrefs.includes(href))
        .map((href) => navByHref.get(href))
        .filter((it): it is NavItem => Boolean(it))
        .slice(0, 3);

    const renderNavItem = (
        item: NavItem,
        opts?: { showPin?: boolean; keyPrefix?: string },
    ) => {
        const Icon = item.icon;
        const active = isActive(item.href);
        const hasBadge = typeof item.badge === "number" && item.badge > 0;
        const isPinned = pinnedHrefs.includes(item.href);
        const canPin =
            opts?.showPin !== false &&
            item.href !== homePath &&
            Boolean(pinStorageKey);

        return (
            <div
                key={`${opts?.keyPrefix ?? "nav"}-${item.href}`}
                className="group/row relative flex items-center"
            >
                <Link
                    href={item.href}
                    onClick={() => setMobileOpen(false)}
                    aria-current={active ? "page" : undefined}
                    title={item.label}
                    className={`group relative flex h-10 min-w-0 flex-1 items-center gap-3 rounded-lg px-3 text-[13.5px] transition-colors duration-150 md:h-9 md:text-[13px] rail:mx-auto rail:h-8 rail:w-9 rail:flex-none rail:justify-center rail:px-0 ${
                        canPin ? "pr-8 rail:pr-0" : ""
                    } ${
                        active
                            ? "bg-navy-hover font-medium text-white"
                            : "font-normal text-slate-300/90 hover:bg-navy-hover/75 hover:text-white"
                    }`}
                >
                    {active && (
                        <span
                            aria-hidden="true"
                            className="absolute top-2 bottom-2 left-0 w-[2px] rounded-r bg-white rail:hidden"
                        />
                    )}
                    <Icon
                        className={`h-[17px] w-[17px] shrink-0 transition-colors duration-150 rail:h-[16px] rail:w-[16px] ${
                            active
                                ? "text-white"
                                : "text-slate-400 group-hover:text-white"
                        }`}
                    />
                    <span className="flex-1 truncate rail:sr-only">
                        {item.label}
                    </span>
                    {hasBadge && (
                        <span
                            className={`inline-flex h-5 min-w-5 items-center justify-center rounded px-1.5 text-[11px] font-medium tabular-nums rail:absolute rail:-top-0.5 rail:-right-0.5 rail:h-4 rail:min-w-4 rail:rounded-full rail:px-1 rail:text-[9.5px] rail:leading-none rail:font-semibold rail:ring-2 rail:ring-navy ${
                                item.pulse
                                    ? "animate-pulse bg-rose-600 text-white motion-reduce:animate-none"
                                    : item.alert
                                      ? "bg-accent text-white"
                                      : "bg-white/15 text-slate-100"
                            }`}
                        >
                            {item.badge}
                        </span>
                    )}
                </Link>
                {canPin && (
                    <button
                        type="button"
                        onClick={(e) => {
                            e.preventDefault();
                            e.stopPropagation();
                            togglePinNav(item.href);
                        }}
                        aria-label={
                            isPinned
                                ? `Lepas ${item.label} dari favorit`
                                : `Sematkan ${item.label} ke favorit`
                        }
                        title={
                            isPinned
                                ? "Lepas dari favorit"
                                : "Sematkan ke favorit"
                        }
                        className={`absolute right-1 inline-flex h-7 w-7 items-center justify-center rounded-md transition-opacity duration-150 rail:hidden ${
                            isPinned
                                ? "text-amber-300 opacity-100 hover:bg-white/10"
                                : "text-slate-400/75 opacity-60 hover:bg-white/10 hover:text-amber-200 [@media(hover:hover)]:opacity-0 [@media(hover:hover)]:group-hover/row:opacity-100 focus-visible:opacity-100"
                        }`}
                    >
                        <Star
                            className={`h-3.5 w-3.5 ${isPinned ? "fill-amber-300" : ""}`}
                        />
                    </button>
                )}
            </div>
        );
    };

    /** mode: full = drawer HP / tablet terbuka, auto = ikon di tablet dan penuh di desktop, rail = diciutkan */
    const renderSidebar = (
        mode: "full" | "auto" | "rail",
        showCollapseToggle = false,
    ) => (
        <div
            data-sidebar={mode}
            className="flex h-full flex-col border-r border-white/[0.08] bg-navy text-slate-100"
        >
            <div className="flex h-[60px] shrink-0 items-center justify-between gap-2 border-b border-white/[0.08] px-3.5 rail:h-[60px] rail:flex-col rail:justify-center rail:gap-1 rail:px-2 rail:py-1">
                <Link
                    href={homePath}
                    onClick={() => setMobileOpen(false)}
                    className="flex min-w-0 items-center gap-2.5 px-0.5 rail:px-0"
                    title="JUNSO"
                >
                    <img
                        src="/icons/junso-app-icon.svg"
                        alt=""
                        className="h-7 w-7 shrink-0 rounded-md ring-1 ring-white/15 rail:h-6 rail:w-6"
                    />
                    <span className="min-w-0 leading-tight rail:hidden">
                        <span className="block truncate text-[14px] font-semibold tracking-[0.06em] text-white">
                            JUNSO
                        </span>
                        <span className="block truncate text-[11.5px] text-slate-400">
                            {workspaceSubtitle}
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
                        className="hidden h-7 w-7 shrink-0 cursor-pointer items-center justify-center rounded-md border border-white/[0.12] bg-white/[0.06] text-slate-300 transition-colors duration-150 hover:border-white/[0.24] hover:bg-navy-hover hover:text-white md:inline-flex rail:h-5 rail:w-7"
                    >
                        <svg
                            viewBox="0 0 16 16"
                            fill="none"
                            aria-hidden="true"
                            className="h-3.5 w-3.5 rail:hidden"
                        >
                            <path
                                d="M9.5 4L5.5 8l4 4"
                                stroke="currentColor"
                                strokeWidth="1.75"
                                strokeLinecap="round"
                                strokeLinejoin="round"
                            />
                            <path
                                d="M12.5 4L8.5 8l4 4"
                                stroke="currentColor"
                                strokeWidth="1.75"
                                strokeLinecap="round"
                                strokeLinejoin="round"
                                opacity="0.55"
                            />
                        </svg>
                        <svg
                            viewBox="0 0 16 16"
                            fill="none"
                            aria-hidden="true"
                            className="hidden h-3.5 w-3.5 rail:block"
                        >
                            <path
                                d="M6.5 4l4 4-4 4"
                                stroke="currentColor"
                                strokeWidth="1.75"
                                strokeLinecap="round"
                                strokeLinejoin="round"
                            />
                            <path
                                d="M3.5 4l4 4-4 4"
                                stroke="currentColor"
                                strokeWidth="1.75"
                                strokeLinecap="round"
                                strokeLinejoin="round"
                                opacity="0.55"
                            />
                        </svg>
                    </button>
                )}
            </div>

            <nav
                aria-label="Menu utama"
                className="junso-sidebar-scroll min-h-0 flex-1 overflow-y-auto px-3 py-3 rail:px-2 rail:py-2"
            >
                {pinnedItems.length > 0 && (
                    <div className="mb-3 border-b border-white/[0.06] pb-3 rail:hidden">
                        <p className="mb-1 flex items-center gap-1.5 px-2.5 py-0.5 text-[10.5px] font-semibold tracking-[0.06em] text-amber-300/90 uppercase">
                            <Star className="h-3 w-3 fill-amber-300" />
                            Favorit
                        </p>
                        <div className="space-y-0.5">
                            {pinnedItems.map((item) =>
                                renderNavItem(item, {
                                    keyPrefix: "fav",
                                    showPin: true,
                                }),
                            )}
                        </div>
                    </div>
                )}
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
                    const hiddenHasAlert =
                        isClosed &&
                        group.items.some(
                            (item) => (item.badge ?? 0) > 0 && item.alert,
                        );

                    return (
                        <div
                            key={title ?? `g${i}`}
                            className={
                                i > 0
                                    ? "mt-3 border-t border-white/[0.06] pt-3 rail:mt-1.5 rail:pt-1.5"
                                    : ""
                            }
                        >
                            {title && (
                                <button
                                    type="button"
                                    onClick={() => toggleGroup(title)}
                                    aria-expanded={!isClosed}
                                    className="mb-1 flex w-full items-center gap-1.5 rounded-md px-2.5 py-1 text-left text-[10.5px] font-semibold tracking-[0.06em] text-slate-400/80 uppercase transition-colors hover:text-slate-200 rail:sr-only"
                                >
                                    <span className="flex-1 truncate">
                                        {title}
                                    </span>
                                    {hiddenBadges > 0 && (
                                        <span
                                            className={`rounded px-1.5 text-[10px] font-medium tabular-nums ${
                                                hiddenHasAlert
                                                    ? "bg-accent text-white"
                                                    : "bg-white/[0.08] text-slate-300"
                                            }`}
                                        >
                                            {hiddenBadges}
                                        </span>
                                    )}
                                    <ChevronDown
                                        className={`h-3 w-3 shrink-0 opacity-60 transition-transform ${isClosed ? "-rotate-90" : ""}`}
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
                {recentItems.length > 0 && (
                    <div className="mt-4 border-t border-white/[0.08] pt-3 rail:hidden">
                        <button
                            type="button"
                            onClick={toggleRecentOpen}
                            aria-expanded={recentOpen}
                            className={`flex w-full items-center gap-2 rounded-lg border px-2.5 py-2 text-left transition-colors duration-150 ${
                                recentOpen
                                    ? "border-white/[0.14] bg-white/[0.08] text-white"
                                    : "border-white/[0.08] bg-white/[0.04] text-slate-300 hover:border-white/[0.14] hover:bg-white/[0.07] hover:text-white"
                            }`}
                        >
                            <Clock className="h-3.5 w-3.5 shrink-0 text-slate-300" />
                            <span className="flex-1 truncate text-[12px] font-medium">
                                Baru Dibuka
                            </span>
                            <span className="inline-flex h-4 min-w-4 items-center justify-center rounded bg-white/12 px-1 text-[10px] font-semibold text-slate-100 tabular-nums">
                                {recentItems.length}
                            </span>
                            <ChevronDown
                                className={`h-3.5 w-3.5 shrink-0 text-slate-400 transition-transform duration-150 ${
                                    recentOpen ? "rotate-180 text-white" : ""
                                }`}
                            />
                        </button>
                        {recentOpen && (
                            <div className="mt-1.5 rounded-lg border border-white/[0.06] bg-black/15 p-1.5">
                                <div className="space-y-0.5">
                                    {recentItems.map((item) =>
                                        renderNavItem(item, {
                                            keyPrefix: "rec",
                                            showPin: true,
                                        }),
                                    )}
                                </div>
                                <div className="mt-1.5 flex justify-end border-t border-white/[0.06] pt-1">
                                    <button
                                        type="button"
                                        onClick={clearRecentNav}
                                        className="rounded px-2 py-0.5 text-[11px] font-medium text-slate-400 transition-colors hover:bg-white/[0.06] hover:text-slate-200"
                                    >
                                        Bersihkan riwayat
                                    </button>
                                </div>
                            </div>
                        )}
                    </div>
                )}
            </nav>

            <div className="relative shrink-0 border-t border-white/[0.06] px-3 py-2.5 rail:px-2">
                {userMenuOpen && (
                    <>
                        <button
                            type="button"
                            aria-hidden
                            tabIndex={-1}
                            className="fixed inset-0 z-40 cursor-default"
                            onClick={() => setUserMenuOpen(false)}
                        />
                        <div
                            role="menu"
                            className="absolute bottom-full left-2.5 z-50 mb-2 w-56 rounded-lg border border-border-subtle bg-surface p-1 text-text-primary shadow-xl rail:bottom-2 rail:left-full rail:mb-0 rail:ml-2"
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
                                <a
                                    href="/unduh-aplikasi"
                                    role="menuitem"
                                    className="flex h-8 items-center gap-2.5 rounded-md px-2.5 text-[13px] hover:bg-surface-muted"
                                >
                                    <Download className="h-4 w-4 text-text-muted" />
                                    Unduh aplikasi HP
                                </a>
                                <button
                                    type="button"
                                    role="menuitem"
                                    onClick={toggleDensity}
                                    className="flex h-8 w-full items-center justify-between gap-2 rounded-md px-2.5 text-left text-[13px] hover:bg-surface-muted"
                                >
                                    <span className="inline-flex items-center gap-2.5">
                                        <SlidersHorizontal className="h-4 w-4 text-text-muted" />
                                        Tampilan tabel
                                    </span>
                                    <span className="rounded bg-surface-muted px-1.5 py-0.5 text-[11px] font-medium text-navy">
                                        {compactDensity ? "Ringkas" : "Nyaman"}
                                    </span>
                                </button>
                                <button
                                    type="button"
                                    role="menuitem"
                                    disabled={checkingUpdate}
                                    onClick={() => void checkForUpdatesNow()}
                                    className="flex h-8 w-full items-center gap-2.5 rounded-md px-2.5 text-left text-[13px] hover:bg-surface-muted disabled:opacity-60"
                                >
                                    <RefreshCw
                                        className={`h-4 w-4 text-text-muted ${checkingUpdate ? "animate-spin" : ""}`}
                                    />
                                    {checkingUpdate
                                        ? "Memeriksa pembaruan..."
                                        : "Cek pembaruan"}
                                </button>
                                {updateCheckNote && (
                                    <p className="px-2.5 py-1 text-[11px] text-text-muted">
                                        {updateCheckNote}
                                    </p>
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
                                    onClick={() => {
                                        // Pelacak lokasi HP milik akun ini berhenti sebelum keluar.
                                        stopAndroidLive();
                                        router.post("/logout");
                                    }}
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
                    className="flex w-full items-center gap-2.5 rounded-lg px-2 py-1.5 text-left transition-colors hover:bg-white/[0.06] rail:justify-center rail:px-0"
                >
                    <span className="relative inline-flex shrink-0">
                        <RolePersonAvatar
                            variant={
                                role === "owner"
                                    ? "owner"
                                    : role === "administrator"
                                      ? "admin"
                                      : "karyawan"
                            }
                            avatarUrl={user?.avatar_url}
                            preset={avatarPreset}
                            size="sm"
                        />
                        {user?.pet_badge && (
                            <PetFaceIcon
                                species={user.pet_badge.species}
                                accessory={user.pet_badge.accessory}
                                size={17}
                                title={`Teman Kerja: ${user.pet_badge.pet_name} (${user.pet_badge.species_label})`}
                                className="absolute -right-1.5 -bottom-1 ring-2 ring-[#09103A]"
                            />
                        )}
                    </span>
                    <span className="min-w-0 flex-1 rail:hidden">
                        <span className="block truncate text-[12.5px] font-medium text-slate-100">
                            {user?.name ?? "User"}
                        </span>
                        <span className="block truncate text-[11px] text-slate-400">
                            {user?.role_label}
                        </span>
                    </span>
                    <ChevronsUpDown className="h-3.5 w-3.5 shrink-0 text-slate-500 rail:hidden" />
                </button>
            </div>
        </div>
    );

    const isNotWorkspace =
        url.startsWith("/tasks") || url.startsWith("/update-tim");

    return (
        <div
            data-ime-open={mobileImeOpen ? "1" : "0"}
            className={`flex overflow-x-clip bg-surface-muted text-text-primary ${
                isNotWorkspace
                    ? "h-dvh overflow-hidden md:h-[var(--app-h,100dvh)]"
                    : "min-h-dvh md:min-h-[var(--app-h,100dvh)]"
            }`}
        >
            <AttendanceLiveTracker status={attendanceStatus} />
            {tabletExpanded && (
                <div
                    aria-hidden
                    onClick={() => setTabletExpanded(false)}
                    className="fixed inset-0 z-40 hidden bg-slate-950/35 md:block lg:hidden"
                />
            )}
            <aside
                className={`fixed inset-y-0 left-0 hidden shrink-0 bg-navy transition-[width] duration-150 md:block ${
                    tabletExpanded
                        ? "z-50 w-[240px] shadow-lg lg:z-40 lg:shadow-none"
                        : collapsed
                          ? `${userMenuOpen ? "z-50" : "z-40"} md:w-[68px]`
                          : `${userMenuOpen ? "z-50" : "z-40"} md:w-[68px] lg:w-[240px]`
                }`}
            >
                <div className="h-full w-full">
                    {renderSidebar(
                        tabletExpanded ? "full" : collapsed ? "rail" : "auto",
                        true,
                    )}
                </div>
            </aside>

            {mobileOpen && (
                <div
                    role="dialog"
                    aria-modal="true"
                    aria-label="Menu navigasi"
                    className="fixed inset-0 z-50 flex md:hidden"
                >
                    <div
                        className="fixed inset-0 bg-slate-950/45"
                        onClick={() => setMobileOpen(false)}
                    />
                    <aside className="relative z-10 w-[280px] max-w-[85vw] bg-navy shadow-lg">
                        <button
                            type="button"
                            onClick={() => setMobileOpen(false)}
                            className="absolute top-3 right-3 z-20 inline-flex h-10 w-10 items-center justify-center rounded-lg text-slate-300 hover:bg-navy-hover hover:text-white"
                            aria-label="Tutup menu"
                        >
                            <X className="h-5 w-5" />
                        </button>
                        {/* HP: tombol suara notifikasi pindah ke sini agar header tidak padat. */}
                        <button
                            type="button"
                            onClick={toggleSound}
                            className="absolute top-3 right-14 z-20 inline-flex h-10 w-10 items-center justify-center rounded-lg text-slate-300 hover:bg-navy-hover hover:text-white"
                            aria-label={
                                soundEnabled
                                    ? "Bisukan suara notifikasi"
                                    : "Aktifkan suara notifikasi"
                            }
                            title={
                                soundEnabled
                                    ? "Suara notifikasi aktif"
                                    : "Suara notifikasi dibisukan"
                            }
                        >
                            {soundEnabled ? (
                                <Volume2 className="h-5 w-5" />
                            ) : (
                                <VolumeX className="h-5 w-5 opacity-60" />
                            )}
                        </button>
                        {renderSidebar("full")}
                    </aside>
                </div>
            )}

            <div
                className={`flex min-w-0 flex-1 flex-col transition-[padding-left] duration-150 ${
                    collapsed ? "md:pl-[68px]" : "md:pl-[68px] lg:pl-[240px]"
                } ${
                    isNotWorkspace
                        ? "h-dvh overflow-hidden md:h-[var(--app-h,100dvh)]"
                        : ""
                }`}
            >
                <header className="pt-safe sticky top-0 z-40 border-b border-border-subtle bg-surface">
                    <div className="flex h-14 items-center justify-between gap-1.5 px-2.5 sm:gap-3 sm:px-5 md:h-[60px] lg:px-6 xl:px-8">
                        <div className="flex min-w-0 flex-1 items-center gap-1.5 sm:gap-3">
                            <button
                                type="button"
                                onClick={() => setMobileOpen(true)}
                                className="relative -ml-1 inline-flex h-10 w-10 items-center justify-center rounded-lg text-text-primary transition-colors duration-150 hover:bg-surface-muted md:hidden"
                                aria-label="Buka menu"
                            >
                                <Menu className="h-5 w-5" />
                                {attendanceAlert.pulse && (
                                    <span
                                        aria-hidden
                                        className="absolute top-1.5 right-1.5 h-2.5 w-2.5 animate-pulse rounded-full bg-rose-600 ring-2 ring-surface motion-reduce:animate-none"
                                    />
                                )}
                            </button>

                            <Link
                                href={homePath}
                                className="flex shrink-0 items-center gap-1.5 md:hidden"
                            >
                                <img
                                    src="/icons/junso-app-icon.svg"
                                    alt="Junso"
                                    className="h-7 w-7 shrink-0 rounded-md"
                                />
                                <span className="hidden text-[13px] font-semibold tracking-[0.12em] text-navy min-[400px]:inline">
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
                                            ? "Cari menu, produk, atau log sinkron..."
                                            : "Cari NOT, chat, pesanan, pelanggan, produk…"
                                    }
                                    className="h-9 w-full rounded-lg border border-border-subtle bg-surface-muted/70 pr-16 pl-9 text-[13.5px] text-text-primary transition-colors duration-150 placeholder:text-text-muted focus:border-navy focus:bg-surface"
                                />
                                <button
                                    type="button"
                                    onClick={() => setPaletteOpen(true)}
                                    title="Buka Navigasi dan Pencarian Cepat (Ctrl+K)"
                                    className="absolute top-1/2 right-2 -translate-y-1/2 rounded border border-border-subtle bg-surface px-1.5 py-0.5 font-mono text-[10.5px] font-medium text-text-muted transition-colors duration-150 hover:border-navy hover:text-navy"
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
                                className="inline-flex h-10 w-10 items-center justify-center rounded-lg text-text-secondary transition-colors duration-150 hover:bg-surface-muted hover:text-text-primary md:hidden"
                                aria-label="Cari dan loncat menu cepat"
                            >
                                <Search className="h-[18px] w-[18px]" />
                            </button>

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
                                className="inline-flex h-9 w-9 items-center justify-center rounded-lg text-text-muted transition-colors duration-150 hover:bg-surface-muted hover:text-text-primary max-md:hidden"
                            >
                                {soundEnabled ? (
                                    <Volume2 className="h-[18px] w-[18px]" />
                                ) : (
                                    <VolumeX className="h-[18px] w-[18px] opacity-60" />
                                )}
                            </button>

                            {role === "administrator" && (
                                <div className="hidden items-center gap-1.5 sm:flex">
                                    <Link
                                        href={
                                            openSystemAlertsCount > 0
                                                ? "/admin/alerts"
                                                : "/admin/tokens"
                                        }
                                        className={`inline-flex h-8 items-center gap-1.5 rounded-lg border px-2.5 text-[12px] font-medium transition-colors duration-150 ${
                                            openSystemAlertsCount > 0
                                                ? "border-rose-200 bg-rose-50 text-rose-800 hover:bg-rose-100"
                                                : "border-emerald-200 bg-emerald-50 text-emerald-800 hover:bg-emerald-100"
                                        }`}
                                    >
                                        <span
                                            aria-hidden="true"
                                            className={`h-1.5 w-1.5 rounded-full ${
                                                openSystemAlertsCount > 0
                                                    ? "bg-danger"
                                                    : "bg-success"
                                            }`}
                                        />
                                        <span className="tabular-nums">
                                            {openSystemAlertsCount > 0
                                                ? `${openSystemAlertsCount} Alert`
                                                : "Sistem Sehat"}
                                        </span>
                                    </Link>
                                    {url.startsWith("/settings") ? (
                                        <Link
                                            href="/admin/tokens"
                                            className="hidden h-8 items-center gap-1.5 rounded-lg border border-border-subtle bg-surface px-2.5 text-[12.5px] font-medium text-text-primary transition-colors duration-150 hover:bg-surface-muted lg:inline-flex"
                                        >
                                            <KeyRound className="h-3.5 w-3.5 text-navy" />
                                            <span>Monitor Token</span>
                                        </Link>
                                    ) : (
                                        <Link
                                            href="/settings"
                                            className="hidden h-8 items-center gap-1.5 rounded-lg bg-navy px-3 text-[12.5px] font-medium text-white transition-colors duration-150 hover:bg-navy-hover lg:inline-flex"
                                        >
                                            <Settings className="h-3.5 w-3.5" />
                                            <span>Setelan API</span>
                                        </Link>
                                    )}
                                </div>
                            )}

                            {(role === "owner" || role === "karyawan") && (
                                <button
                                    type="button"
                                    onClick={() => setQuickNoteModalOpen(true)}
                                    aria-label="Buat Note"
                                    className="hidden h-9 items-center gap-1.5 rounded-lg bg-navy px-3.5 text-[13.5px] font-medium text-white transition-colors duration-150 hover:bg-navy-hover sm:inline-flex"
                                >
                                    <StickyNote className="h-4 w-4" />
                                    <span>Buat Note</span>
                                </button>
                            )}

                            <PageTourButton />
                            <AppNotifMute />
                            <div className="relative" ref={notifRef}>
                            <button
                                type="button"
                                onClick={() => setNotifOpen((prev) => !prev)}
                                className="relative inline-flex h-10 w-10 items-center justify-center rounded-lg text-text-secondary transition-colors duration-150 hover:bg-surface-muted hover:text-text-primary sm:h-9 sm:w-9"
                                aria-label={`Notifikasi${alertCount > 0 ? ` (${alertCount})` : ""}`}
                                aria-expanded={notifOpen}
                            >
                                <Bell className="h-[18px] w-[18px]" />
                                {alertCount > 0 && (
                                    <span className="absolute top-1 right-1 flex h-4 min-w-4 items-center justify-center rounded-full bg-[#F43F5E] px-1 text-[10.5px] font-semibold text-white ring-2 ring-surface tabular-nums sm:top-0.5 sm:right-0.5">
                                        {alertCount > 99 ? "99+" : alertCount}
                                    </span>
                                )}
                            </button>

                            {notifOpen && (
                                    <div className="top-header-safe fixed inset-x-3 z-50 max-h-[calc(100dvh-6.5rem-env(safe-area-inset-top))] overflow-y-auto rounded-xl border border-border-subtle bg-surface p-2 shadow-xl sm:absolute sm:inset-x-auto sm:top-12 sm:right-0 sm:max-h-[80vh] sm:w-80">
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
                                        <WebPushNotificationControl role={role} />
                                        {role === "administrator" &&
                                            apiStatus &&
                                            !apiStatus.all_connected && (
                                                <div className="rounded-lg border border-amber-200 bg-amber-50/80 p-2.5">
                                                    <div className="flex items-center justify-between gap-2 text-[12px] font-semibold text-amber-950">
                                                        <span>
                                                            API Belum Terhubung
                                                            Semua
                                                        </span>
                                                        <span className="tabular-nums rounded bg-amber-200/70 px-1.5 py-0.5 text-[10px] font-bold text-amber-900">
                                                            {
                                                                apiStatus.connected_count
                                                            }
                                                            /{apiStatus.total}
                                                        </span>
                                                    </div>
                                                    <p className="mt-1 text-[11px] leading-snug text-amber-900/90">
                                                        Belum aktif:{" "}
                                                        {apiStatus.disconnected_names.join(
                                                            ", ",
                                                        )}
                                                        .
                                                    </p>
                                                    <Link
                                                        href="/settings"
                                                        onClick={() =>
                                                            setNotifOpen(false)
                                                        }
                                                        className="mt-1.5 inline-flex items-center text-[11px] font-semibold text-navy hover:underline"
                                                    >
                                                        Sambungkan di Setelan
                                                        API →
                                                    </Link>
                                                </div>
                                            )}

                                        {(props.navStats?.webChatWaiting ?? 0) >
                                            0 && (
                                            <Link
                                                href="/web-chat?filter=admin"
                                                onClick={() =>
                                                    setNotifOpen(false)
                                                }
                                                className="flex items-center justify-between rounded-lg border border-sky-200 bg-sky-50/80 px-2.5 py-2 text-[12px] font-semibold text-sky-950 transition-colors hover:bg-sky-100/80"
                                            >
                                                <span>
                                                    Chat Website butuh balasan
                                                </span>
                                                <span className="tabular-nums rounded bg-sky-200/70 px-1.5 py-0.5 text-[10px] font-bold text-sky-900">
                                                    {
                                                        props.navStats
                                                            ?.webChatWaiting
                                                    }
                                                </span>
                                            </Link>
                                        )}

                                        {role !== "administrator" &&
                                            stockAlerts &&
                                            stockAlerts.total_count > 0 && (
                                                <Link
                                                    href="/inventory?filter=low_stock"
                                                    onClick={() =>
                                                        setNotifOpen(false)
                                                    }
                                                    className="block rounded-lg border border-rose-200 bg-rose-50/75 p-2.5 transition-colors hover:bg-rose-100/70"
                                                >
                                                    <div className="flex items-center justify-between gap-2 text-[12px] font-semibold text-rose-950">
                                                        <span>
                                                            Stok Mau Habis /
                                                            Habis
                                                        </span>
                                                        <span className="tabular-nums rounded bg-rose-200/70 px-1.5 py-0.5 text-[10px] font-bold text-rose-800">
                                                            {
                                                                stockAlerts.total_count
                                                            }{" "}
                                                            SKU
                                                        </span>
                                                    </div>
                                                    <div className="mt-1 max-h-48 space-y-0.5 overflow-y-auto text-[11px] text-rose-900/90">
                                                        {stockAlerts.items.map(
                                                            (item) => (
                                                                <p
                                                                    key={
                                                                        item.id
                                                                    }
                                                                    className="flex items-center justify-between gap-2"
                                                                >
                                                                    <span className="min-w-0 truncate">
                                                                        <span className="font-semibold">
                                                                            {
                                                                                item.sku
                                                                            }
                                                                        </span>{" "}
                                                                        {
                                                                            item.name
                                                                        }
                                                                    </span>
                                                                    <span className="shrink-0 font-semibold tabular-nums">
                                                                        {item.stock <=
                                                                        0
                                                                            ? "HABIS (0)"
                                                                            : `${item.stock}/${item.threshold}`}
                                                                    </span>
                                                                </p>
                                                            ),
                                                        )}
                                                    </div>
                                                </Link>
                                            )}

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
                                                {((props.navStats
                                                    ?.accessRequests ?? 0) >
                                                    0 ||
                                                    (props.navStats
                                                        ?.passwordHelp ?? 0) >
                                                        0) && (
                                                    <Link
                                                        href="/users#akses"
                                                        onClick={() =>
                                                            setNotifOpen(false)
                                                        }
                                                        className="flex items-center justify-between rounded-lg border border-amber-200 bg-amber-50/75 px-2.5 py-2 text-[12.5px] font-semibold text-amber-950 transition-colors hover:bg-amber-100/70"
                                                    >
                                                        <span>
                                                            Permintaan akses dan
                                                            reset sandi
                                                        </span>
                                                        <span className="tabular-nums font-bold text-amber-800">
                                                            {(props.navStats
                                                                ?.accessRequests ??
                                                                0) +
                                                                (props.navStats
                                                                    ?.passwordHelp ??
                                                                    0)}
                                                        </span>
                                                    </Link>
                                                )}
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
                                        ) : role === "owner" ? (
                                            <>
                                                {(props.navStats?.pendingVips ??
                                                    0) > 0 && (
                                                    <Link
                                                        href="/customers?membership=pending"
                                                        onClick={() =>
                                                            setNotifOpen(false)
                                                        }
                                                        className="flex items-center justify-between rounded-lg border border-amber-200 bg-amber-50/75 px-2.5 py-2 text-[12.5px] font-semibold text-amber-950 transition-colors hover:bg-amber-100/70"
                                                    >
                                                        <span>
                                                            Persetujuan Member
                                                            VIP
                                                        </span>
                                                        <span className="tabular-nums font-bold text-amber-800">
                                                            {
                                                                props.navStats
                                                                    ?.pendingVips
                                                            }
                                                        </span>
                                                    </Link>
                                                )}
                                                <Link
                                                    href="/absensi"
                                                    onClick={() =>
                                                        setNotifOpen(false)
                                                    }
                                                    className="flex items-center justify-between rounded-lg px-2.5 py-2 text-[13px] text-text-primary transition-colors hover:bg-surface-muted"
                                                >
                                                    <span>
                                                        Absensi dan pengajuan
                                                        tim
                                                    </span>
                                                    <span className="tabular-nums font-semibold text-navy">
                                                        {attendanceAlert.count}
                                                    </span>
                                                </Link>
                                                <Link
                                                    href="/tasks"
                                                    onClick={() =>
                                                        setNotifOpen(false)
                                                    }
                                                    className="flex items-center justify-between rounded-lg px-2.5 py-2 text-[13px] text-text-primary transition-colors hover:bg-surface-muted"
                                                >
                                                    <span>
                                                        Laporan dan pesan NOT
                                                    </span>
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
                                            </>
                                        ) : (
                                            <>
                                                <Link
                                                    href="/absensi"
                                                    onClick={() =>
                                                        setNotifOpen(false)
                                                    }
                                                    className="flex items-center justify-between rounded-lg px-2.5 py-2 text-[13px] text-text-primary transition-colors hover:bg-surface-muted"
                                                >
                                                    <span>
                                                        Status absensi saya
                                                    </span>
                                                    <span className="tabular-nums font-semibold text-navy">
                                                        {attendanceAlert.count >
                                                        0
                                                            ? "Belum"
                                                            : "Aman"}
                                                    </span>
                                                </Link>
                                                <Link
                                                    href="/tasks"
                                                    onClick={() =>
                                                        setNotifOpen(false)
                                                    }
                                                    className="flex items-center justify-between rounded-lg px-2.5 py-2 text-[13px] text-text-primary transition-colors hover:bg-surface-muted"
                                                >
                                                    <span>
                                                        Tugas dan pesan NOT
                                                    </span>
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
                                                        Pesanan siap dikemas
                                                    </span>
                                                    <span className="tabular-nums font-semibold text-navy">
                                                        {props.navStats
                                                            ?.readyToShip ?? 0}
                                                    </span>
                                                </Link>
                                            </>
                                        )}
                                    </div>
                                    <ActivityFeedList
                                        feed={activity.feed}
                                        onNavigate={() => setNotifOpen(false)}
                                    />
                                    <Link
                                        href="/riwayat-aktivitas"
                                        onClick={() => setNotifOpen(false)}
                                        className="mt-1 block rounded-lg bg-surface-muted px-2.5 py-2 text-center text-[12px] font-semibold text-text-secondary transition-colors hover:bg-surface-muted/70"
                                    >
                                        Lihat semua riwayat
                                    </Link>
                                    </div>
                            )}
                            </div>

                            <Link
                                href="/account/security"
                                title="Profil saya"
                                aria-label="Profil saya"
                                className="inline-flex h-10 w-10 items-center justify-center rounded-lg transition-colors hover:bg-surface-muted md:hidden"
                            >
                                <span className="relative inline-flex shrink-0">
                                    <RolePersonAvatar
                                        variant={
                                            role === "owner"
                                                ? "owner"
                                                : role === "administrator"
                                                  ? "admin"
                                                  : "karyawan"
                                        }
                                        avatarUrl={user?.avatar_url}
                                        preset={avatarPreset}
                                        size="sm"
                                    />
                                    {user?.pet_badge && (
                                        <PetFaceIcon
                                            species={user.pet_badge.species}
                                            accessory={user.pet_badge.accessory}
                                            size={16}
                                            title={`Teman Kerja: ${user.pet_badge.pet_name}`}
                                            className="absolute -right-1 -bottom-1 ring-2 ring-surface"
                                        />
                                    )}
                                </span>
                            </Link>
                        </div>
                    </div>
                </header>

                {(() => {
                    const flashText = props.flash.error ?? props.flash.success;
                    const flashKind = props.flash.error ? "error" : "success";
                    const flashKey = flashText
                        ? `${flashKind}:${flashText}`
                        : null;
                    const showFlash = Boolean(
                        flashText && flashKey !== dismissedFlashKey,
                    );
                    const activeToast =
                        user && !notifOpen ? activity.toast : null;

                    if (!showFlash && !activeToast && !notToast) {
                        return null;
                    }

                    return (
                        <div className="top-header-safe pointer-events-none fixed inset-x-3 z-[65] flex flex-col gap-2 sm:inset-x-auto sm:top-[4.25rem] sm:right-5 sm:w-full sm:max-w-[390px]">
                            {notToast && (
                                <div className="pointer-events-auto flex items-start gap-2.5 rounded-xl border border-navy/20 bg-surface p-3 shadow-lg">
                                    <Bell className="mt-0.5 h-4 w-4 shrink-0 text-navy" />
                                    <Link
                                        href={notToast.url}
                                        onClick={() => setNotToast(null)}
                                        className="min-w-0 flex-1"
                                    >
                                        <p className="text-[11px] font-semibold text-navy">
                                            {notToast.section} · {notToast.title}
                                        </p>
                                        <p className="mt-0.5 line-clamp-2 text-[12.5px] text-text-primary">
                                            {notToast.body}
                                        </p>
                                    </Link>
                                    <button
                                        type="button"
                                        onClick={() => setNotToast(null)}
                                        aria-label="Tutup notifikasi"
                                        className="rounded-md p-1 text-text-muted hover:bg-surface-muted hover:text-text-primary"
                                    >
                                        <X className="h-3.5 w-3.5" />
                                    </button>
                                </div>
                            )}
                            {showFlash && flashText && (
                                <div
                                    role="status"
                                    className={`pointer-events-auto flex items-start justify-between gap-3 rounded-lg border px-4 py-3 text-[13.5px] font-medium shadow-lg ${
                                        flashKind === "error"
                                            ? "border-rose-200 bg-rose-50 text-rose-900"
                                            : "border-emerald-200 bg-emerald-50 text-emerald-900"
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
                            )}
                            {activeToast && (
                                <div className="pointer-events-auto">
                                    <ActivityToast
                                        item={activeToast}
                                        onClose={activity.dismissToast}
                                        stacked
                                    />
                                </div>
                            )}
                        </div>
                    );
                })()}

                <main
                    data-not-workspace={isNotWorkspace ? "1" : "0"}
                    className={
                        isNotWorkspace
                            ? "flex min-h-0 w-full flex-1 flex-col overflow-hidden p-0 pb-[calc(4.15rem+env(safe-area-inset-bottom))] md:pb-0"
                            : "mx-auto w-full max-w-[1480px] flex-1 px-3.5 pt-3.5 pb-24 sm:px-5 sm:pt-4 md:px-6 md:pt-4 md:pb-10 lg:px-6 xl:px-7"
                    }
                >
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
                    <ErrorBoundary resetKey={url} sectionName="Halaman ini">
                        {children}
                    </ErrorBoundary>
                </main>
            </div>

            {user && <AccessRequestDialog />}
            {user && (
                <ErrorBoundary compact sectionName="Asisten AI">
                    <AssistantWidget
                        userId={user.id}
                        firstName={(user.name ?? "").split(" ")[0]}
                        userRole={user.role}
                        currentUrl={url}
                        assistantName={props.assistant?.name}
                        avatarUrl={props.assistant?.avatar_url ?? null}
                        aiEnabled={props.assistant?.ai ?? false}
                    />
                </ErrorBoundary>
            )}

            {/* Mobile Bottom Navigation Bar disesuaikan per Role */}
            <nav
                aria-label="Navigasi Mobile"
                className="pb-safe fixed inset-x-0 bottom-0 z-40 grid grid-cols-5 items-center border-t border-border-subtle bg-surface px-1.5 pt-1 md:hidden"
            >
                {mobileSlots.slice(0, 2).map((item) => {
                    const Icon = item.icon;
                    const active = isActive(item.href);

                    return (
                        <Link
                            key={item.href}
                            href={item.href}
                            aria-current={active ? "page" : undefined}
                            className={`relative flex min-h-[52px] min-w-0 flex-col items-center justify-center gap-1 px-1 py-1.5 text-[10.5px] transition-colors duration-150 min-[360px]:text-[11.5px] ${
                                active
                                    ? "font-semibold text-navy"
                                    : "font-medium text-text-muted hover:text-text-primary"
                            }`}
                        >
                            {active && (
                                <span
                                    aria-hidden
                                    className="absolute top-0 h-[2.5px] w-8 rounded-full bg-navy"
                                />
                            )}
                            <div className="relative">
                                <Icon className="h-5 w-5" />
                                {typeof item.badge === "number" &&
                                    item.badge > 0 && (
                                        <span className="tabular-nums absolute -top-1.5 -right-2.5 flex h-4 min-w-4 items-center justify-center rounded-full bg-[#F43F5E] px-1 text-[10px] font-semibold text-white">
                                            {item.badge > 99 ? "99+" : item.badge}
                                        </span>
                                    )}
                            </div>
                            <span className="max-w-full truncate leading-tight">
                                {item.shortLabel}
                            </span>
                        </Link>
                    );
                })}

                <div className="flex flex-col items-center justify-center py-1">
                    <button
                        type="button"
                        onClick={() => setQuickSheetOpen(true)}
                        aria-label="Aksi Cepat"
                        aria-expanded={quickSheetOpen}
                        className="flex h-12 w-12 items-center justify-center rounded-full bg-navy text-white transition-colors duration-150 hover:bg-navy-hover active:scale-95"
                    >
                        <Plus className="h-5 w-5" />
                    </button>
                </div>

                {mobileSlots.slice(2, 4).map((item) => {
                    const Icon = item.icon;
                    const active = isActive(item.href);

                    return (
                        <Link
                            key={item.href}
                            href={item.href}
                            aria-current={active ? "page" : undefined}
                            className={`relative flex min-h-[52px] min-w-0 flex-col items-center justify-center gap-1 px-1 py-1.5 text-[10.5px] transition-colors duration-150 min-[360px]:text-[11.5px] ${
                                active
                                    ? "font-semibold text-navy"
                                    : "font-medium text-text-muted hover:text-text-primary"
                            }`}
                        >
                            {active && (
                                <span
                                    aria-hidden
                                    className="absolute top-0 h-[2.5px] w-8 rounded-full bg-navy"
                                />
                            )}
                            <div className="relative">
                                <Icon className="h-5 w-5" />
                                {typeof item.badge === "number" &&
                                    item.badge > 0 && (
                                        <span className="tabular-nums absolute -top-1.5 -right-2.5 flex h-4 min-w-4 items-center justify-center rounded-full bg-[#F43F5E] px-1 text-[10px] font-semibold text-white">
                                            {item.badge > 99 ? "99+" : item.badge}
                                        </span>
                                    )}
                            </div>
                            <span className="max-w-full truncate leading-tight">
                                {item.shortLabel}
                            </span>
                        </Link>
                    );
                })}
            </nav>

            {quickSheetOpen && (
                <div
                    role="dialog"
                    aria-modal="true"
                    aria-label="Menu Cepat"
                    className="fixed inset-0 z-50 flex items-end justify-center bg-slate-950/45 md:hidden"
                >
                    <div
                        className="fixed inset-0"
                        onClick={() => setQuickSheetOpen(false)}
                    />
                    <div className="pb-safe relative z-10 max-h-[85dvh] w-full overflow-y-auto rounded-t-[12px] border-t border-border-subtle bg-surface p-4 shadow-lg sm:p-5">
                        <div className="mx-auto mb-3.5 h-1 w-10 rounded-full bg-border-subtle" />
                        <div className="mb-3.5 flex items-center justify-between">
                            <h3 className="text-[16px] font-semibold text-text-primary">
                                Menu Cepat ({user?.role_label})
                            </h3>
                            <button
                                type="button"
                                onClick={() => setQuickSheetOpen(false)}
                                aria-label="Tutup menu cepat"
                                className="inline-flex h-12 w-12 items-center justify-center rounded-lg text-text-muted hover:bg-surface-muted"
                            >
                                <X className="h-5 w-5" />
                            </button>
                        </div>

                        <div className="grid grid-cols-1 gap-2.5 text-[14px] font-medium min-[360px]:grid-cols-2 [&_a]:min-h-[48px] [&_a]:min-w-0 [&_button]:min-h-[48px] [&_button]:min-w-0">
                            {role === "administrator" ? (
                                <>
                                    <Link
                                        href="/absensi"
                                        onClick={() => setQuickSheetOpen(false)}
                                        className="flex items-center gap-2 rounded-lg border border-border-subtle bg-surface px-3.5 py-3 text-text-primary hover:bg-surface-muted"
                                    >
                                        <Fingerprint className="h-4 w-4 shrink-0 text-navy" />
                                        Absensi
                                    </Link>
                                    <Link
                                        href="/users"
                                        onClick={() => setQuickSheetOpen(false)}
                                        className="flex items-center gap-2 rounded-lg bg-navy px-3.5 py-3 text-white"
                                    >
                                        <Users className="h-4 w-4 shrink-0" />
                                        Akun Tim
                                    </Link>
                                    <Link
                                        href="/settings"
                                        onClick={() => setQuickSheetOpen(false)}
                                        className="flex items-center gap-2 rounded-lg border border-border-subtle bg-surface px-3.5 py-3 text-text-primary hover:bg-surface-muted"
                                    >
                                        <Settings className="h-4 w-4 shrink-0 text-navy" />
                                        Setelan API
                                    </Link>
                                    <Link
                                        href="/channels"
                                        onClick={() => setQuickSheetOpen(false)}
                                        className="flex items-center gap-2 rounded-lg border border-border-subtle bg-surface px-3.5 py-3 text-text-primary hover:bg-surface-muted"
                                    >
                                        <Radio className="h-4 w-4 shrink-0 text-navy" />
                                        Toko Online
                                    </Link>
                                    <Link
                                        href="/update-tim"
                                        onClick={() => setQuickSheetOpen(false)}
                                        className="flex items-center gap-2 rounded-lg border border-border-subtle bg-surface px-3.5 py-3 text-text-primary hover:bg-surface-muted"
                                    >
                                        <MessageSquare className="h-4 w-4 shrink-0 text-navy" />
                                        Update Tim
                                    </Link>
                                    <Link
                                        href="/sync-logs"
                                        onClick={() => setQuickSheetOpen(false)}
                                        className="flex items-center gap-2 rounded-lg border border-border-subtle bg-surface px-3.5 py-3 text-text-primary hover:bg-surface-muted"
                                    >
                                        <Activity className="h-4 w-4 shrink-0 text-navy" />
                                        Log Sinkron
                                    </Link>
                                    <Link
                                        href="/admin/backups"
                                        onClick={() => setQuickSheetOpen(false)}
                                        className="flex items-center gap-2 rounded-lg border border-border-subtle bg-surface px-3.5 py-3 text-text-primary hover:bg-surface-muted"
                                    >
                                        <DatabaseBackup className="h-4 w-4 shrink-0 text-navy" />
                                        Backup Data
                                    </Link>
                                </>
                            ) : role === "owner" ? (
                                <>
                                    <Link
                                        href="/absensi"
                                        onClick={() => setQuickSheetOpen(false)}
                                        className="flex items-center gap-2 rounded-lg bg-navy px-3.5 py-3 text-white"
                                    >
                                        <Fingerprint className="h-4 w-4 shrink-0" />
                                        Absensi Tim
                                    </Link>
                                    <button
                                        type="button"
                                        onClick={() => {
                                            setQuickSheetOpen(false);
                                            setQuickNoteModalOpen(true);
                                        }}
                                        className="flex items-center gap-2 rounded-lg border border-border-subtle bg-surface px-3.5 py-3 text-text-primary hover:bg-surface-muted"
                                    >
                                        <StickyNote className="h-4 w-4 shrink-0 text-navy" />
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
                                        Sinkron Order
                                    </button>
                                    <a
                                        href="/reports/export?mode=daily"
                                        onClick={() => setQuickSheetOpen(false)}
                                        className="flex items-center gap-2 rounded-lg border border-border-subtle bg-surface px-3.5 py-3 text-text-primary hover:bg-surface-muted"
                                    >
                                        <FileSpreadsheet className="h-4 w-4 shrink-0 text-navy" />
                                        Excel Harian
                                    </a>
                                    <a
                                        href="/reports/export?mode=monthly"
                                        onClick={() => setQuickSheetOpen(false)}
                                        className="flex items-center gap-2 rounded-lg border border-border-subtle bg-surface px-3.5 py-3 text-text-primary hover:bg-surface-muted"
                                    >
                                        <FileSpreadsheet className="h-4 w-4 shrink-0 text-navy" />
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
                                    <Link
                                        href="/absensi"
                                        onClick={() => setQuickSheetOpen(false)}
                                        className="flex items-center gap-2 rounded-lg bg-navy px-3.5 py-3 text-white"
                                    >
                                        <Fingerprint className="h-4 w-4 shrink-0" />
                                        Absen Sekarang
                                    </Link>
                                    <button
                                        type="button"
                                        onClick={() => {
                                            setQuickSheetOpen(false);
                                            setQuickNoteModalOpen(true);
                                        }}
                                        className="flex items-center gap-2 rounded-lg border border-border-subtle bg-surface px-3.5 py-3 text-text-primary hover:bg-surface-muted"
                                    >
                                        <StickyNote className="h-4 w-4 shrink-0 text-navy" />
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

                            <button
                                type="button"
                                onClick={() => {
                                    setQuickSheetOpen(false);
                                    window.dispatchEvent(
                                        new CustomEvent(OPEN_ASSISTANT_EVENT, {
                                            detail: {},
                                        }),
                                    );
                                }}
                                className="flex items-center gap-2 rounded-lg border border-border-subtle bg-surface px-3.5 py-3 text-text-primary hover:bg-surface-muted"
                            >
                                <Sparkles className="h-4 w-4 shrink-0 text-navy" />
                                Asisten AI
                            </button>
                            <Link
                                href="/account/security"
                                onClick={() => setQuickSheetOpen(false)}
                                className="flex items-center gap-2 rounded-lg border border-border-subtle bg-surface px-3.5 py-3 text-text-primary hover:bg-surface-muted"
                            >
                                <KeyRound className="h-4 w-4 shrink-0 text-navy" />
                                Profil Akun
                            </Link>
                            <a
                                href="/unduh-aplikasi"
                                className="flex items-center gap-2 rounded-lg border border-border-subtle bg-surface px-3.5 py-3 text-text-primary hover:bg-surface-muted"
                            >
                                <Download className="h-4 w-4 shrink-0 text-navy" />
                                Unduh Aplikasi HP
                            </a>
                            <button
                                type="button"
                                disabled={checkingUpdate}
                                onClick={() => void checkForUpdatesNow()}
                                className="flex items-center gap-2 rounded-lg border border-border-subtle bg-surface px-3.5 py-3 text-left text-text-primary hover:bg-surface-muted disabled:opacity-60"
                            >
                                <RefreshCw
                                    className={`h-4 w-4 shrink-0 text-navy ${checkingUpdate ? "animate-spin" : ""}`}
                                />
                                {checkingUpdate
                                    ? "Memeriksa..."
                                    : "Cek Pembaruan"}
                            </button>
                            {updateCheckNote && (
                                <p className="col-span-full rounded-lg bg-surface-muted px-3 py-2 text-[12px] font-normal text-text-secondary">
                                    {updateCheckNote}
                                </p>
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
