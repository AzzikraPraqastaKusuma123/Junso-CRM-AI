import { Head, Link, router, useForm, usePage } from "@inertiajs/react";
import {
    AlertTriangle,
    BadgeCheck,
    Check,
    Copy,
    Download,
    Eye,
    ExternalLink,
    FileSpreadsheet,
    ImagePlus,
    Heart,
    Link2,
    MessageCircle,
    Pencil,
    PlayCircle,
    Radio,
    RefreshCw,
    Save,
    Search,
    ShieldCheck,
    ShoppingBag,
    Trash2,
    TrendingUp,
    UserPlus,
    Users,
    X,
} from "lucide-react";
import { useCallback, useEffect, useMemo, useRef, useState } from "react";
import { AffiliateTrackingLinksSection } from "@/components/affiliate-tracking-links";
import type { AffiliateTrackingLinksData } from "@/components/affiliate-tracking-links";
import { TikTokAffiliatePlatformHub } from "@/components/tiktok-affiliate-platform-hub";
import { btn, InfoTip, PageHeader, SectionCard } from "@/components/ui";
import { formatDateTime, formatRupiah } from "@/lib/format";
import type { Paginated, SharedProps } from "@/types";

type FormField = {
    key: string;
    label: string;
    type: "text" | "textarea" | "number" | "phone" | "select" | "checkbox";
    placeholder?: string;
    helper?: string;
    required?: boolean;
    options?: string[];
    system_map?: string | null;
};

type AffiliateFormItem = {
    id: number;
    slug: string;
    public_url: string;
    title: string;
    description: string | null;
    thank_you_message: string | null;
    is_active: boolean;
    require_access_code: boolean;
    access_code: string | null;
    fields: FormField[];
    submissions_count: number;
    updated_at: string | null;
};

type TikTokMemberPerf = {
    orders_count: number;
    units_sold: number;
    video_orders: number;
    live_orders: number;
    showcase_orders: number;
    last_order_at: string | null;
    gmv: number | null;
    commission: number | null;
    videos_count?: number;
    video_views?: number;
    video_likes?: number;
};

type AffiliateScreenshot = {
    id: string;
    name: string;
    url: string;
    uploaded_by: string | null;
    uploaded_at: string | null;
};

type AffiliateSubmissionRow = {
    id: number;
    reference_code: string | null;
    affiliate_form_id: number;
    form_title: string | null;
    form_slug: string | null;
    full_name: string;
    age: number | null;
    whatsapp: string | null;
    wa_url: string | null;
    tiktok_username: string | null;
    tiktok_url: string | null;
    tiktok_verify_status: string;
    tiktok_verify_label: string;
    tiktok_nickname: string | null;
    tiktok_avatar_url: string | null;
    tiktok_creator_level: number | null;
    tiktok_followers: number | null;
    tiktok_avg_video_views: number | null;
    tiktok_avg_live_views: number | null;
    tiktok_creator_gmv: number | null;
    tiktok_verify_note: string | null;
    tiktok_verified_at: string | null;
    tiktok_screenshots?: AffiliateScreenshot[];
    shopee_username: string | null;
    consent_agreed: boolean;
    answers: Record<string, string | number | boolean | null>;
    status: string;
    status_label: string;
    internal_notes: string | null;
    submitted_at: string | null;
    updated_at?: string | null;
    updated_by_name?: string | null;
    tiktok_perf: TikTokMemberPerf | null;
    tracking_links_count?: number;
    tracking_clicks?: number;
};

type TikTokStatus = {
    tiktok_connected: boolean;
    analytics_connected?: boolean;
    analytics_creators_count?: number;
    analytics_videos_count?: number;
    shop_name: string | null;
    sync_status: string;
    sync_message: string;
    scope_missing: boolean;
    marketplace_scope_missing: boolean;
    marketplace_granted?: boolean;
    marketplace_message: string;
    last_synced_at: string | null;
};

type AnalyticsAffiliateVideo = {
    id: number;
    title: string;
    url: string | null;
    posted_at: string | null;
    views: number;
    likes: number;
    comments: number;
    shares: number;
};

type AnalyticsAffiliateCreator = {
    handle: string;
    handle_normalized: string;
    profile_url: string;
    videos_count: number;
    lives_count?: number;
    views_total: number;
    likes_total: number;
    comments_total: number;
    shares_total: number;
    orders_count: number;
    units_sold: number;
    gmv: number | null;
    latest_posted_at: string | null;
    matched_submission_id: number | null;
    matched_affiliate_name: string | null;
    latest_videos: AnalyticsAffiliateVideo[];
};

type UnregisteredCreator = {
    handle: string;
    profile_url: string | null;
    orders_count: number;
    units_sold: number;
    last_order_at: string | null;
    gmv: number | null;
    commission: number | null;
};

type RecentAffiliateOrder = {
    id: number;
    external_order_id: string;
    creator_username: string;
    creator_profile_url: string | null;
    matched_affiliate_name: string | null;
    product_name: string;
    sku: string | null;
    content_type_label: string;
    collaboration_type: string | null;
    order_status: string;
    is_cancelled: boolean;
    quantity: number;
    commission_percent: number | null;
    gross_amount: number | null;
    commission_amount: number | null;
    ordered_at: string | null;
};

type TikTokPerformance = {
    totals: {
        orders_count: number;
        units_sold: number;
        matched_creators: number;
        unregistered_creators: number;
        video_orders: number;
        live_orders: number;
        showcase_orders: number;
        gmv: number | null;
        estimated_commission: number | null;
        actual_commission: number | null;
        analytics_creators_count?: number;
        analytics_videos_count?: number;
        analytics_views_total?: number;
        analytics_likes_total?: number;
    };
    unregistered_creators: UnregisteredCreator[];
    recent_orders: RecentAffiliateOrder[];
    analytics_creators?: AnalyticsAffiliateCreator[];
};

type LiveAffiliateData = {
    canManage: boolean;
    /** Owner, Admin, dan semua Karyawan boleh mengedit data affiliate. */
    canEdit?: boolean;
    canViewFinancials: boolean;
    forms: AffiliateFormItem[];
    submissions: Paginated<AffiliateSubmissionRow>;
    summary: {
        total_affiliates: number;
        baru: number;
        aktif: number;
        vip: number;
        nonaktif: number;
        verified_tiktok: number;
        unverified_tiktok: number;
        avg_age: number | null;
        active_forms: number;
    };
    statuses: Array<{ value: string; label: string; count: number }>;
    filters: {
        form_id: number | null;
        status: string;
        verify: string;
        search: string;
    };
    publicFormHostConfigured: boolean;
    tiktokStatus: TikTokStatus;
    tiktokPerformance: TikTokPerformance;
    trackingLinks?: AffiliateTrackingLinksData;
    serverTime: string;
};

type Props = SharedProps & LiveAffiliateData;

const STATUS_BADGE: Record<string, string> = {
    baru: "border-amber-200 bg-amber-50 text-amber-800",
    aktif: "border-emerald-200 bg-emerald-50 text-emerald-700",
    vip: "border-indigo-200 bg-indigo-50 text-navy",
    nonaktif: "border-slate-200 bg-slate-100 text-slate-600",
};

const VERIFY_BADGE: Record<string, string> = {
    verified: "border-emerald-200 bg-emerald-50 text-emerald-700",
    not_found: "border-amber-200 bg-amber-50 text-amber-800",
    scope_missing: "border-amber-200 bg-amber-50 text-amber-800",
    no_handle: "border-slate-200 bg-slate-100 text-slate-600",
    pending: "border-slate-200 bg-slate-50 text-slate-600",
    error: "border-rose-200 bg-rose-50 text-rose-700",
};

function formatCompactCount(val: number | null | undefined): string {
    if (val === null || val === undefined) return "—";
    if (val >= 1_000_000) {
        return `${(val / 1_000_000).toLocaleString("id-ID", { maximumFractionDigits: 1 })} jt`;
    }
    if (val >= 1_000) {
        return `${(val / 1_000).toLocaleString("id-ID", { maximumFractionDigits: 1 })} rb`;
    }
    return val.toLocaleString("id-ID");
}

const POLL_INTERVAL_MS = 10_000;

export default function AffiliatesIndex() {
    const initialProps = usePage<Props>().props;

    // State live yang otomatis diperbarui setiap 10 detik dan saat kembali ke tab (tanpa refresh manual).
    const [live, setLive] = useState<LiveAffiliateData>({
        canManage: initialProps.canManage,
        canEdit: initialProps.canEdit,
        canViewFinancials: initialProps.canViewFinancials,
        forms: initialProps.forms,
        submissions: initialProps.submissions,
        summary: initialProps.summary,
        statuses: initialProps.statuses,
        filters: initialProps.filters,
        publicFormHostConfigured: initialProps.publicFormHostConfigured,
        tiktokStatus: initialProps.tiktokStatus,
        tiktokPerformance: initialProps.tiktokPerformance,
        trackingLinks: initialProps.trackingLinks,
        serverTime: initialProps.serverTime,
    });

    useEffect(() => {
        setLive({
            canManage: initialProps.canManage,
            canEdit: initialProps.canEdit,
            canViewFinancials: initialProps.canViewFinancials,
            forms: initialProps.forms,
            submissions: initialProps.submissions,
            summary: initialProps.summary,
            statuses: initialProps.statuses,
            filters: initialProps.filters,
            publicFormHostConfigured: initialProps.publicFormHostConfigured,
            tiktokStatus: initialProps.tiktokStatus,
            tiktokPerformance: initialProps.tiktokPerformance,
            trackingLinks: initialProps.trackingLinks,
            serverTime: initialProps.serverTime,
        });
    }, [initialProps]);

    const [search, setSearch] = useState(initialProps.filters.search);
    const [copiedSlug, setCopiedSlug] = useState<string | null>(null);
    const [editingSubmission, setEditingSubmission] =
        useState<AffiliateSubmissionRow | null>(null);
    const [syncingTikTok, setSyncingTikTok] = useState(false);
    const [verifyingAll, setVerifyingAll] = useState(false);
    const [verifyingId, setVerifyingId] = useState<number | null>(null);
    const [importingHandle, setImportingHandle] = useState<string | null>(null);
    const [importingAll, setImportingAll] = useState(false);
    const [lookupQuery, setLookupQuery] = useState("");
    const [lookupBusy, setLookupBusy] = useState(false);
    const [lookupResult, setLookupResult] = useState<{
        ok: boolean;
        found: boolean;
        status: string;
        message: string;
        creator: {
            username: string;
            profile_url: string;
            nickname: string | null;
            avatar_url: string | null;
            creator_level: number | null;
            followers: number | null;
            avg_video_views: number | null;
            avg_live_views: number | null;
            creator_gmv: number | null;
            matched_member_name: string | null;
            matched_member_status: string | null;
            local_orders_count: number;
            local_units_sold: number;
            local_clicks: number;
            local_videos_count?: number;
            local_video_views?: number;
            local_video_likes?: number;
            local_gmv: number | null;
            local_commission: number | null;
        } | null;
    } | null>(null);

    const runLookupCreator = async (rawUsername: string) => {
        const q = rawUsername.trim();
        if (!q || lookupBusy) return;
        setLookupQuery(q);
        setLookupBusy(true);
        try {
            const xsrf = decodeURIComponent(
                document.cookie
                    .split("; ")
                    .find((c) => c.startsWith("XSRF-TOKEN="))
                    ?.split("=")[1] ?? "",
            );
            const res = await fetch("/affiliates/lookup-creator", {
                method: "POST",
                credentials: "same-origin",
                headers: {
                    "Content-Type": "application/json",
                    Accept: "application/json",
                    "X-XSRF-TOKEN": xsrf,
                },
                body: JSON.stringify({ username: q }),
            });
            const json = await res.json();
            setLookupResult(json);
        } catch {
            setLookupResult({
                ok: false,
                found: false,
                status: "error",
                message: "Gagal menghubungi server untuk cek akun TikTok.",
                creator: null,
            });
        } finally {
            setLookupBusy(false);
        }
    };

    const handleLookupCreator = async (e: React.FormEvent) => {
        e.preventDefault();
        await runLookupCreator(lookupQuery);
    };

    const handleImportCreator = (handle: string) => {
        setImportingHandle(handle);
        router.post(
            "/affiliates/import-creator",
            { handle },
            {
                preserveScroll: true,
                onFinish: () => {
                    setImportingHandle(null);
                    void fetchLiveSnapshot();
                },
            },
        );
    };

    const handleImportAllDetected = () => {
        setImportingAll(true);
        router.post(
            "/affiliates/import-all-detected",
            {},
            {
                preserveScroll: true,
                onFinish: () => {
                    setImportingAll(false);
                    void fetchLiveSnapshot();
                },
            },
        );
    };

    useEffect(() => {
        setSearch(initialProps.filters.search);
    }, [initialProps.filters.search]);

    const fetchLiveSnapshot = useCallback(async () => {
        if (
            typeof document !== "undefined" &&
            document.visibilityState !== "visible"
        ) {
            return;
        }
        try {
            const params = new URLSearchParams();
            if (initialProps.filters.form_id) {
                params.set("form_id", String(initialProps.filters.form_id));
            }
            if (initialProps.filters.status) {
                params.set("status", initialProps.filters.status);
            }
            if (
                initialProps.filters.verify &&
                initialProps.filters.verify !== "all"
            ) {
                params.set("verify", initialProps.filters.verify);
            }
            if (initialProps.filters.search) {
                params.set("search", initialProps.filters.search);
            }
            const currentPage = initialProps.submissions.current_page ?? 1;
            if (currentPage > 1) {
                params.set("page", String(currentPage));
            }

            const res = await fetch(`/affiliates/live?${params.toString()}`, {
                headers: { Accept: "application/json" },
                credentials: "same-origin",
            });
            if (!res.ok) {
                return;
            }
            const data = (await res.json()) as LiveAffiliateData;
            if (data && data.summary) {
                setLive(data);
            }
        } catch {
            // Abaikan gangguan jaringan sesaat; polling berikutnya tetap berjalan.
        }
    }, [
        initialProps.filters.form_id,
        initialProps.filters.status,
        initialProps.filters.verify,
        initialProps.filters.search,
        initialProps.submissions.current_page,
    ]);

    // Auto-update real-time setiap 10 detik + langsung saat tab browser kembali aktif.
    useEffect(() => {
        const timer = window.setInterval(fetchLiveSnapshot, POLL_INTERVAL_MS);
        const onVisible = () => {
            if (document.visibilityState === "visible") {
                void fetchLiveSnapshot();
            }
        };
        const onFocus = () => {
            void fetchLiveSnapshot();
        };
        document.addEventListener("visibilitychange", onVisible);
        window.addEventListener("focus", onFocus);

        return () => {
            window.clearInterval(timer);
            document.removeEventListener("visibilitychange", onVisible);
            window.removeEventListener("focus", onFocus);
        };
    }, [fetchLiveSnapshot]);

    const {
        canManage,
        canEdit: canEditRaw,
        canViewFinancials,
        forms,
        submissions,
        summary,
        statuses,
        filters,
        tiktokStatus,
        tiktokPerformance,
        serverTime,
    } = live;
    const canEdit = canEditRaw ?? canManage;

    const primaryForm = forms[0] ?? null;
    const isAdministrator = initialProps.auth?.user?.role === "administrator";
    const analyticsCreators = tiktokPerformance.analytics_creators ?? [];
    const analyticsCreatorsCount =
        tiktokPerformance.totals.analytics_creators_count ??
        analyticsCreators.length;
    const analyticsVideosCount =
        tiktokPerformance.totals.analytics_videos_count ?? 0;
    const analyticsViewsTotal =
        tiktokPerformance.totals.analytics_views_total ?? 0;
    const analyticsLikesTotal =
        tiktokPerformance.totals.analytics_likes_total ?? 0;
    const unimportedCreatorsCount = analyticsCreators.filter(
        (c) => c.matched_submission_id === null,
    ).length;

    const navigate = (patch: Partial<typeof filters>) => {
        const next = { ...filters, ...patch };
        router.get(
            "/affiliates",
            {
                ...(next.form_id ? { form_id: next.form_id } : {}),
                status: next.status,
                ...(next.verify && next.verify !== "all"
                    ? { verify: next.verify }
                    : {}),
                ...(next.search ? { search: next.search } : {}),
            },
            { preserveState: true, replace: true },
        );
    };

    const copyLink = async (form: AffiliateFormItem) => {
        try {
            await navigator.clipboard.writeText(form.public_url);
            setCopiedSlug(form.slug);
            window.setTimeout(() => setCopiedSlug(null), 2200);
        } catch {
            window.prompt("Salin link formulir affiliate:", form.public_url);
        }
    };

    const handleSyncTikTok = () => {
        setSyncingTikTok(true);
        router.post(
            "/affiliates/sync-tiktok",
            {},
            {
                preserveScroll: true,
                onFinish: () => {
                    setSyncingTikTok(false);
                    void fetchLiveSnapshot();
                },
            },
        );
    };

    const handleVerifyAll = () => {
        setVerifyingAll(true);
        router.post(
            "/affiliates/verify-tiktok-all",
            {},
            {
                preserveScroll: true,
                onFinish: () => {
                    setVerifyingAll(false);
                    void fetchLiveSnapshot();
                },
            },
        );
    };

    const handleVerifyOne = (sub: AffiliateSubmissionRow) => {
        setVerifyingId(sub.id);
        router.post(
            `/affiliates/submissions/${sub.id}/verify-tiktok`,
            {},
            {
                preserveScroll: true,
                onFinish: () => {
                    setVerifyingId(null);
                    void fetchLiveSnapshot();
                },
            },
        );
    };

    const deleteSubmission = (sub: AffiliateSubmissionRow) => {
        if (
            window.confirm(
                `Hapus data affiliate "${sub.full_name}" dari daftar?`,
            )
        ) {
            router.delete(`/affiliates/submissions/${sub.id}`, {
                preserveScroll: true,
            });
        }
    };

    const lastLiveClock = serverTime
        ? new Date(serverTime).toLocaleTimeString("id-ID", {
              hour: "2-digit",
              minute: "2-digit",
              second: "2-digit",
          })
        : "—";

    return (
        <>
            <Head title="Data dan Performa Affiliate Live" />

            <div className="space-y-4">
                <PageHeader
                    title="Data dan Performa Affiliate"
                    description={
                        canViewFinancials
                            ? "Terhubung otomatis ke Form Publik dan TikTok Shop Affiliate API — data pendaftar, order, GMV, dan komisi memperbarui sendiri secara live tanpa refresh."
                            : "Data anggota affiliate dan performa penjualan TikTok Shop otomatis memperbarui sendiri secara live tanpa perlu refresh manual."
                    }
                    actions={
                        <>
                            <span className="inline-flex items-center gap-1.5 rounded-xl border border-emerald-200 bg-emerald-50 px-3 py-1.5 text-[11px] font-semibold text-emerald-800">
                                <span className="h-2 w-2 animate-pulse rounded-full bg-emerald-500" />
                                Live · {lastLiveClock}
                            </span>
                            {primaryForm && (
                                <button
                                    type="button"
                                    onClick={() => copyLink(primaryForm)}
                                    className={btn.secondary}
                                >
                                    {copiedSlug === primaryForm.slug ? (
                                        <Check className="text-emerald-600" />
                                    ) : (
                                        <Copy />
                                    )}
                                    {copiedSlug === primaryForm.slug
                                        ? "Link Tersalin!"
                                        : "Salin Link Form"}
                                </button>
                            )}
                            <a
                                href="#tracking-links-section"
                                className={btn.secondary}
                            >
                                <Link2 />
                                Tracking Links
                                {(live.trackingLinks?.summary.total_links ??
                                    0) > 0 && (
                                    <span className="rounded-full bg-teal-100 px-1.5 py-0.5 text-[10px] font-bold text-teal-800 tabular-nums">
                                        {live.trackingLinks?.summary
                                            .total_links ?? 0}
                                    </span>
                                )}
                            </a>
                            <a
                                href={`/affiliates/export${filters.form_id ? `?form_id=${filters.form_id}` : ""}`}
                                className={btn.secondary}
                            >
                                <Download />
                                Ekspor Excel
                            </a>
                            <Link
                                href="/affiliates/forms"
                                className={btn.primary}
                            >
                                <FileSpreadsheet />
                                {canManage
                                    ? "Kelola Form dan Pertanyaan"
                                    : "Lihat Link dan Pertanyaan"}
                            </Link>
                        </>
                    }
                />

                {/* Status Koneksi TikTok Shop Affiliate API */}
                <div
                    className={`flex flex-col gap-3 rounded-2xl border px-4 py-3 text-xs ${
                        tiktokStatus.analytics_connected &&
                        !tiktokStatus.scope_missing
                            ? "border-teal-200 bg-teal-50/60 text-teal-950"
                            : tiktokStatus.analytics_connected
                              ? "border-teal-200/80 bg-gradient-to-r from-teal-50/60 via-surface to-amber-50/50 text-text-primary"
                              : tiktokStatus.scope_missing
                                ? "border-amber-200 bg-amber-50/80 text-amber-950"
                                : "border-border-subtle bg-surface text-text-muted"
                    }`}
                >
                    <div className="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                        <div className="flex items-start gap-2.5">
                            {tiktokStatus.analytics_connected ? (
                                <Radio className="mt-0.5 h-4 w-4 shrink-0 text-teal-700" />
                            ) : tiktokStatus.scope_missing ? (
                                <AlertTriangle className="mt-0.5 h-4 w-4 shrink-0 text-amber-700" />
                            ) : (
                                <Radio className="mt-0.5 h-4 w-4 shrink-0 text-slate-500" />
                            )}
                            <div className="min-w-0 space-y-1.5">
                                <p className="font-semibold text-text-primary">
                                    {tiktokStatus.tiktok_connected
                                        ? `Koneksi TikTok Shop Affiliate (${tiktokStatus.shop_name ?? "JUNSO STORE"})`
                                        : "TikTok Shop Belum Tersambung"}
                                    <InfoTip text="CRM menarik 3 lapis data asli dari TikTok Shop: (1) Video dan kreator affiliate dari Shop Analytics API, (2) Order dan komisi affiliate dari Scope 733764, dan (3) Followers dan GMV kreator dari Creator Marketplace API." />
                                </p>

                                {/* Status Transparan per Lapisan TikTok API */}
                                <div className="flex flex-wrap items-center gap-1.5 text-[11px]">
                                    <span
                                        className={`inline-flex items-center gap-1 rounded-full border px-2 py-0.5 font-semibold ${
                                            tiktokStatus.analytics_connected
                                                ? "border-emerald-200 bg-emerald-50 text-emerald-800"
                                                : "border-slate-200 bg-slate-100 text-slate-600"
                                        }`}
                                    >
                                        <span
                                            className={`h-1.5 w-1.5 rounded-full ${
                                                tiktokStatus.analytics_connected
                                                    ? "bg-emerald-500"
                                                    : "bg-slate-400"
                                            }`}
                                        />
                                        Video Kreator Affiliate:{" "}
                                        {tiktokStatus.analytics_connected
                                            ? `Terhubung Live (${analyticsCreatorsCount} kreator · ${analyticsVideosCount} video)`
                                            : "Belum ada video kreator"}
                                    </span>

                                    <span
                                        className={`inline-flex items-center gap-1 rounded-full border px-2 py-0.5 font-semibold ${
                                            tiktokStatus.sync_status === "ok" &&
                                            !tiktokStatus.scope_missing &&
                                            tiktokStatus.tiktok_connected
                                                ? "border-emerald-200 bg-emerald-50 text-emerald-800"
                                                : "border-amber-300 bg-amber-50 text-amber-900"
                                        }`}
                                    >
                                        <span
                                            className={`h-1.5 w-1.5 rounded-full ${
                                                tiktokStatus.sync_status ===
                                                    "ok" &&
                                                !tiktokStatus.scope_missing &&
                                                tiktokStatus.tiktok_connected
                                                    ? "bg-emerald-500"
                                                    : "bg-amber-500"
                                            }`}
                                        />
                                        Order dan Komisi:{" "}
                                        {tiktokStatus.scope_missing
                                            ? "Butuh OAuth Ulang"
                                            : !tiktokStatus.tiktok_connected
                                              ? "Terputus"
                                              : tiktokStatus.sync_status ===
                                                  "ok"
                                                ? "Terhubung Live"
                                                : tiktokStatus.sync_status ===
                                                    "error"
                                                  ? "Gagal / Cek Koneksi"
                                                  : "Menunggu Sinkron"}
                                    </span>

                                    <span
                                        className={`inline-flex items-center gap-1 rounded-full border px-2 py-0.5 font-semibold ${
                                            tiktokStatus.marketplace_scope_missing
                                                ? "border-amber-300 bg-amber-50 text-amber-900"
                                                : !tiktokStatus.tiktok_connected
                                                  ? "border-slate-200 bg-slate-100 text-slate-600"
                                                  : tiktokStatus.marketplace_message ||
                                                      tiktokStatus.marketplace_granted
                                                    ? "border-emerald-200 bg-emerald-50 text-emerald-800"
                                                    : "border-slate-200 bg-slate-50 text-slate-700"
                                        }`}
                                    >
                                        <span
                                            className={`h-1.5 w-1.5 rounded-full ${
                                                tiktokStatus.marketplace_scope_missing
                                                    ? "bg-amber-500"
                                                    : tiktokStatus.marketplace_message ||
                                                        tiktokStatus.marketplace_granted
                                                      ? "bg-emerald-500"
                                                      : "bg-slate-400"
                                            }`}
                                        />
                                        Followers dan GMV (Creator Marketplace):{" "}
                                        {tiktokStatus.marketplace_scope_missing
                                            ? "Butuh OAuth Ulang"
                                            : !tiktokStatus.tiktok_connected
                                              ? "Terputus"
                                              : tiktokStatus.marketplace_message ||
                                                  tiktokStatus.marketplace_granted
                                                ? "Aktif"
                                                : "Belum Diuji"}
                                    </span>
                                </div>

                                {(tiktokStatus.scope_missing ||
                                    tiktokStatus.marketplace_scope_missing) && (
                                    <p className="text-[11px] text-amber-900">
                                        <strong>
                                            Cara aktifkan Order/Komisi dan
                                            Followers/GMV:
                                        </strong>{" "}
                                        (1) Klik{" "}
                                        <strong>Publish changes</strong> di
                                        TikTok Shop Partner Center agar izin
                                        Scope <code>733764</code> dan{" "}
                                        <code>
                                            seller.creator_marketplace.read
                                        </code>{" "}
                                        aktif, lalu (2) masuk sebagai{" "}
                                        <strong>Administrator</strong> → menu{" "}
                                        <strong>Toko Online (/channels)</strong>{" "}
                                        → klik{" "}
                                        <strong>
                                            Sambungkan Ulang Akun TikTok Shop
                                        </strong>
                                        .
                                        {tiktokStatus.last_synced_at
                                            ? ` · Sinkron terakhir: ${formatDateTime(tiktokStatus.last_synced_at)}`
                                            : ""}
                                    </p>
                                )}

                                {!tiktokStatus.scope_missing &&
                                    !tiktokStatus.marketplace_scope_missing && (
                                        <p className="text-[11px] opacity-85">
                                            {tiktokStatus.sync_message}
                                            {tiktokStatus.last_synced_at
                                                ? ` · Sinkron TikTok terakhir: ${formatDateTime(tiktokStatus.last_synced_at)}`
                                                : ""}
                                        </p>
                                    )}
                            </div>
                        </div>

                        <div className="flex shrink-0 flex-wrap items-center gap-2">
                            {isAdministrator &&
                                (tiktokStatus.scope_missing ||
                                    tiktokStatus.marketplace_scope_missing) && (
                                    <Link
                                        href="/channels"
                                        className="inline-flex items-center gap-1.5 rounded-lg bg-amber-600 px-3 py-1.5 text-[11px] font-semibold text-white hover:bg-amber-700"
                                    >
                                        <RefreshCw className="h-3.5 w-3.5" />
                                        Sambungkan Ulang di Toko Online
                                    </Link>
                                )}
                            {primaryForm && (
                                <a
                                    href={primaryForm.public_url}
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    className="inline-flex items-center gap-1 rounded-lg border border-border-subtle bg-white px-3 py-1.5 text-[11px] font-semibold text-navy hover:bg-surface-muted"
                                >
                                    <ExternalLink className="h-3.5 w-3.5" />
                                    Buka Form Publik
                                </a>
                            )}
                            {canManage && tiktokStatus.tiktok_connected && (
                                <>
                                    <button
                                        type="button"
                                        onClick={handleVerifyAll}
                                        disabled={verifyingAll}
                                        className="inline-flex items-center gap-1.5 rounded-lg border border-navy/25 bg-white px-3 py-1.5 text-[11px] font-semibold text-navy hover:bg-indigo-50 disabled:opacity-60"
                                    >
                                        <ShieldCheck
                                            className={`h-3.5 w-3.5 ${verifyingAll ? "animate-pulse" : ""}`}
                                        />
                                        {verifyingAll
                                            ? "Memverifikasi..."
                                            : "Cek Followers dan Viewers"}
                                    </button>
                                    <button
                                        type="button"
                                        onClick={handleSyncTikTok}
                                        disabled={syncingTikTok}
                                        className="inline-flex items-center gap-1.5 rounded-lg bg-navy px-3 py-1.5 text-[11px] font-semibold text-white hover:bg-navy-hover disabled:opacity-60"
                                    >
                                        <RefreshCw
                                            className={`h-3.5 w-3.5 ${syncingTikTok ? "animate-spin" : ""}`}
                                        />
                                        {syncingTikTok
                                            ? "Menarik TikTok..."
                                            : "Tarik Data TikTok"}
                                    </button>
                                </>
                            )}
                        </div>
                    </div>
                </div>

                {/* Pusat Kendali Platform TikTok Affiliate (5 Tab: Open Collab, Target Collab, Sampel, Cari Kreator, Inbox DM) */}
                <TikTokAffiliatePlatformHub
                    canManage={canManage}
                    canViewFinancials={canViewFinancials}
                    tiktokConnected={tiktokStatus.tiktok_connected}
                    shopName={tiktokStatus.shop_name}
                    onCreatorImported={() =>
                        router.reload({
                            only: ["submissions", "summary", "tiktokPerformance"],
                        })
                    }
                />

                {/* Cek Cepat @username TikTok Affiliate (Followers, Viewers dan GMV) */}
                {canManage && (
                    <div className="rounded-2xl border border-border-subtle bg-surface p-3.5 shadow-xs">
                        <form
                            onSubmit={handleLookupCreator}
                            className="flex flex-col gap-2 sm:flex-row sm:items-center"
                        >
                            <div className="flex min-w-0 flex-1 items-center gap-2">
                                <ShieldCheck className="h-4 w-4 shrink-0 text-navy" />
                                <input
                                    type="text"
                                    value={lookupQuery}
                                    onChange={(e) =>
                                        setLookupQuery(e.target.value)
                                    }
                                    placeholder="Cek cepat @username TikTok, misalnya @junsoofficial"
                                    className="h-9 w-full rounded-xl border border-border-subtle bg-surface-muted/40 px-3 text-xs outline-none focus:border-navy focus:bg-surface"
                                />
                            </div>
                            <button
                                type="submit"
                                disabled={lookupBusy || !lookupQuery.trim()}
                                className="inline-flex h-9 shrink-0 items-center justify-center gap-1.5 rounded-xl bg-navy px-4 text-xs font-semibold text-white hover:bg-navy-hover disabled:opacity-60"
                            >
                                <Search className="h-3.5 w-3.5" />
                                {lookupBusy
                                    ? "Mengecek TikTok..."
                                    : "Cek Akun TikTok"}
                            </button>
                        </form>

                        {lookupResult && (
                            <div className="mt-3 rounded-xl border border-border-subtle bg-surface-muted/40 p-3 text-xs">
                                <div className="flex flex-wrap items-start justify-between gap-2">
                                    <div className="flex items-center gap-2.5">
                                        {lookupResult.creator?.avatar_url ? (
                                            <img
                                                src={
                                                    lookupResult.creator
                                                        .avatar_url
                                                }
                                                alt={
                                                    lookupResult.creator
                                                        .username
                                                }
                                                className="h-10 w-10 rounded-full border border-border-subtle object-cover"
                                            />
                                        ) : (
                                            <span className="flex h-10 w-10 items-center justify-center rounded-full bg-indigo-100 text-xs font-bold text-navy">
                                                @
                                            </span>
                                        )}
                                        <div>
                                            <div className="flex flex-wrap items-center gap-1.5">
                                                <a
                                                    href={
                                                        lookupResult.creator
                                                            ?.profile_url
                                                    }
                                                    target="_blank"
                                                    rel="noreferrer noopener"
                                                    className="font-semibold text-navy hover:underline"
                                                >
                                                    {lookupResult.creator
                                                        ?.username ??
                                                        lookupQuery}
                                                </a>
                                                {lookupResult.creator
                                                    ?.nickname && (
                                                    <span className="text-text-muted">
                                                        (
                                                        {
                                                            lookupResult.creator
                                                                .nickname
                                                        }
                                                        )
                                                    </span>
                                                )}
                                                {lookupResult.found ? (
                                                    <span className="rounded-full bg-emerald-100 px-2 py-0.5 text-[10px] font-semibold text-emerald-800">
                                                        Valid TikTok Creator
                                                        {lookupResult.creator
                                                            ?.creator_level
                                                            ? ` · Lv.${lookupResult.creator.creator_level}`
                                                            : ""}
                                                    </span>
                                                ) : (
                                                    <span className="rounded-full bg-amber-100 px-2 py-0.5 text-[10px] font-semibold text-amber-900">
                                                        {lookupResult.status ===
                                                        "scope_missing"
                                                            ? "Butuh Scope Creator Marketplace"
                                                            : "Belum Terverifikasi API"}
                                                    </span>
                                                )}
                                            </div>
                                            <p className="mt-0.5 text-[11px] text-text-muted">
                                                {lookupResult.message}
                                            </p>
                                        </div>
                                    </div>
                                    <button
                                        type="button"
                                        onClick={() => setLookupResult(null)}
                                        aria-label="Tutup hasil cek"
                                        className="rounded-lg p-1 text-text-muted hover:bg-surface hover:text-text-primary"
                                    >
                                        <X className="h-3.5 w-3.5" />
                                    </button>
                                </div>

                                {lookupResult.creator && (
                                    <div className="mt-2.5 grid grid-cols-2 gap-2 sm:grid-cols-3 lg:grid-cols-6">
                                        <div className="rounded-lg border border-border-subtle bg-surface px-2.5 py-1.5">
                                            <p className="text-[10px] text-text-muted">
                                                Followers TikTok
                                            </p>
                                            <p className="font-bold text-text-primary tabular-nums">
                                                {formatCompactCount(
                                                    lookupResult.creator
                                                        .followers,
                                                )}
                                            </p>
                                        </div>
                                        <div className="rounded-lg border border-border-subtle bg-surface px-2.5 py-1.5">
                                            <p className="text-[10px] text-text-muted">
                                                Avg View Video
                                            </p>
                                            <p className="font-bold text-text-primary tabular-nums">
                                                {formatCompactCount(
                                                    lookupResult.creator
                                                        .avg_video_views,
                                                )}
                                            </p>
                                        </div>
                                        <div className="rounded-lg border border-border-subtle bg-surface px-2.5 py-1.5">
                                            <p className="text-[10px] text-text-muted">
                                                Avg View LIVE
                                            </p>
                                            <p className="font-bold text-text-primary tabular-nums">
                                                {formatCompactCount(
                                                    lookupResult.creator
                                                        .avg_live_views,
                                                )}
                                            </p>
                                        </div>
                                        <div className="rounded-lg border border-border-subtle bg-surface px-2.5 py-1.5">
                                            <p className="text-[10px] text-text-muted">
                                                Video di JUNSO (API)
                                            </p>
                                            <p className="font-bold text-teal-700 tabular-nums">
                                                {(
                                                    lookupResult.creator
                                                        .local_videos_count ?? 0
                                                ).toLocaleString("id-ID")}{" "}
                                                video ·{" "}
                                                {formatCompactCount(
                                                    lookupResult.creator
                                                        .local_video_views ?? 0,
                                                )}{" "}
                                                view
                                            </p>
                                        </div>
                                        <div className="rounded-lg border border-border-subtle bg-surface px-2.5 py-1.5">
                                            <p className="text-[10px] text-text-muted">
                                                Order / Klik di JUNSO
                                            </p>
                                            <p className="font-bold text-navy tabular-nums">
                                                {
                                                    lookupResult.creator
                                                        .local_orders_count
                                                }{" "}
                                                order ·{" "}
                                                {lookupResult.creator.local_clicks.toLocaleString(
                                                    "id-ID",
                                                )}{" "}
                                                klik
                                            </p>
                                        </div>
                                        {canViewFinancials && (
                                            <div className="rounded-lg border border-indigo-200 bg-indigo-50/50 px-2.5 py-1.5">
                                                <p className="text-[10px] text-navy">
                                                    GMV Kreator / JUNSO
                                                </p>
                                                <p className="font-bold text-navy tabular-nums">
                                                    {lookupResult.creator
                                                        .creator_gmv !== null
                                                        ? formatRupiah(
                                                              lookupResult
                                                                  .creator
                                                                  .creator_gmv,
                                                          )
                                                        : formatRupiah(
                                                              lookupResult
                                                                  .creator
                                                                  .local_gmv ??
                                                                  0,
                                                          )}
                                                </p>
                                            </div>
                                        )}
                                    </div>
                                )}
                            </div>
                        )}
                    </div>
                )}

                {/* Kartu KPI Live */}
                <div
                    className={`grid grid-cols-2 gap-2.5 ${canViewFinancials ? "lg:grid-cols-5" : "lg:grid-cols-4"}`}
                >
                    <div className="rounded-2xl border border-teal-200/80 bg-teal-50/40 p-3.5 shadow-xs">
                        <p className="text-[11px] font-semibold text-teal-900">
                            Kreator Terdeteksi TikTok API
                        </p>
                        <p className="mt-1 text-xl font-bold text-teal-700 tabular-nums">
                            {analyticsCreatorsCount.toLocaleString("id-ID")}{" "}
                            kreator
                        </p>
                        <p className="mt-0.5 text-[11px] text-teal-900/80">
                            {analyticsVideosCount.toLocaleString("id-ID")} video
                            · {formatCompactCount(analyticsViewsTotal)} view ·{" "}
                            {formatCompactCount(analyticsLikesTotal)} like
                        </p>
                    </div>

                    <div className="rounded-2xl border border-border-subtle bg-surface p-3.5 shadow-xs">
                        <p className="text-[11px] font-semibold text-text-muted">
                            Anggota Affiliate Terdaftar
                        </p>
                        <p className="mt-1 text-xl font-bold text-navy tabular-nums">
                            {summary.total_affiliates.toLocaleString("id-ID")}{" "}
                            akun
                        </p>
                        <p className="mt-0.5 text-[11px] text-text-muted">
                            {summary.verified_tiktok} valid TikTok ·{" "}
                            {summary.baru} baru
                        </p>
                    </div>

                    <div className="rounded-2xl border border-border-subtle bg-surface p-3.5 shadow-xs">
                        <p className="text-[11px] font-semibold text-text-muted">
                            Order Affiliate TikTok
                        </p>
                        <p className="mt-1 text-xl font-bold text-teal-700 tabular-nums">
                            {tiktokPerformance.totals.orders_count.toLocaleString(
                                "id-ID",
                            )}{" "}
                            order
                        </p>
                        <p className="mt-0.5 text-[11px] text-text-muted">
                            {tiktokPerformance.totals.units_sold.toLocaleString(
                                "id-ID",
                            )}{" "}
                            pcs · {tiktokPerformance.totals.video_orders} video
                            · {tiktokPerformance.totals.live_orders} LIVE
                        </p>
                    </div>

                    {canViewFinancials ? (
                        <>
                            <div className="rounded-2xl border border-border-subtle bg-surface p-3.5 shadow-xs">
                                <p className="text-[11px] font-semibold text-text-muted">
                                    GMV Affiliate TikTok
                                </p>
                                <p className="mt-1 text-xl font-bold text-navy tabular-nums">
                                    {formatRupiah(
                                        tiktokPerformance.totals.gmv ?? 0,
                                    )}
                                </p>
                                <p className="mt-0.5 text-[11px] text-text-muted">
                                    Penjualan sah dari kreator
                                </p>
                            </div>
                            <div className="col-span-2 rounded-2xl border border-border-subtle bg-surface p-3.5 shadow-xs lg:col-span-1">
                                <p className="text-[11px] font-semibold text-text-muted">
                                    Komisi Affiliate
                                </p>
                                <p className="mt-1 text-xl font-bold text-indigo-700 tabular-nums">
                                    {formatRupiah(
                                        (tiktokPerformance.totals
                                            .actual_commission ?? 0) > 0
                                            ? tiktokPerformance.totals
                                                  .actual_commission
                                            : (tiktokPerformance.totals
                                                  .estimated_commission ?? 0),
                                    )}
                                </p>
                                <p className="mt-0.5 text-[11px] text-text-muted">
                                    {tiktokPerformance.totals.matched_creators}{" "}
                                    cocok ·{" "}
                                    {
                                        tiktokPerformance.totals
                                            .unregistered_creators
                                    }{" "}
                                    belum form
                                </p>
                            </div>
                        </>
                    ) : (
                        <div className="rounded-2xl border border-border-subtle bg-surface p-3.5 shadow-xs">
                            <p className="text-[11px] font-semibold text-text-muted">
                                Tercocokkan dan Form Aktif
                            </p>
                            <p className="mt-1 text-xl font-bold text-emerald-700 tabular-nums">
                                {tiktokPerformance.totals.matched_creators}{" "}
                                cocok
                            </p>
                            <p className="mt-0.5 text-[11px] text-text-muted">
                                {summary.active_forms} link form ·{" "}
                                {summary.avg_age !== null
                                    ? `rata ${summary.avg_age} thn`
                                    : "belum isi umur"}
                            </p>
                        </div>
                    )}
                </div>

                {/* Panel Kreator Affiliate Asli yang Terdeteksi dari TikTok Shop Analytics API */}
                {analyticsCreators.length > 0 && (
                    <SectionCard
                        title="Kreator Affiliate Terdeteksi dari TikTok Shop API"
                        subtitle="Kreator non-toko resmi yang aktif membuat video produk JUNSO, dari TikTok Shop Analytics."
                        action={
                            <div className="flex flex-wrap items-center gap-2">
                                <span className="inline-flex items-center gap-1 rounded-full border border-emerald-200 bg-emerald-50 px-2.5 py-0.5 text-[11px] font-semibold text-emerald-800">
                                    <span className="h-1.5 w-1.5 rounded-full bg-emerald-500" />
                                    {analyticsCreatorsCount} kreator ·{" "}
                                    {analyticsVideosCount} video ·{" "}
                                    {analyticsViewsTotal.toLocaleString(
                                        "id-ID",
                                    )}{" "}
                                    view
                                </span>
                                {canManage && unimportedCreatorsCount > 0 && (
                                    <button
                                        type="button"
                                        onClick={handleImportAllDetected}
                                        disabled={importingAll}
                                        className="inline-flex items-center gap-1.5 rounded-xl bg-navy px-3 py-1.5 text-[11px] font-semibold text-white hover:bg-navy-hover disabled:opacity-60"
                                    >
                                        <UserPlus className="h-3.5 w-3.5" />
                                        {importingAll
                                            ? "Mengimpor..."
                                            : `Impor Semua (${unimportedCreatorsCount}) ke Anggota`}
                                    </button>
                                )}
                            </div>
                        }
                    >
                        <div className="grid grid-cols-1 gap-3 lg:grid-cols-2">
                            {analyticsCreators.map((creator) => {
                                const isImported =
                                    creator.matched_submission_id !== null;
                                const isBusy =
                                    importingHandle === creator.handle;

                                return (
                                    <div
                                        key={creator.handle_normalized}
                                        className="flex flex-col justify-between gap-2.5 rounded-xl border border-border-subtle bg-surface-muted/35 p-3.5 text-xs"
                                    >
                                        <div className="space-y-2">
                                            <div className="flex flex-wrap items-start justify-between gap-2">
                                                <div className="min-w-0">
                                                    <div className="flex flex-wrap items-center gap-1.5">
                                                        <a
                                                            href={
                                                                creator.profile_url
                                                            }
                                                            target="_blank"
                                                            rel="noreferrer noopener"
                                                            className="inline-flex items-center gap-1 text-sm font-bold text-navy hover:underline"
                                                        >
                                                            {creator.handle}
                                                            <ExternalLink className="h-3 w-3" />
                                                        </a>
                                                        {isImported ? (
                                                            <span className="inline-flex items-center gap-1 rounded-full border border-emerald-200 bg-emerald-50 px-2 py-0.5 text-[10px] font-semibold text-emerald-800">
                                                                <BadgeCheck className="h-3 w-3" />
                                                                Anggota:{" "}
                                                                {creator.matched_affiliate_name ??
                                                                    "Terdaftar"}
                                                            </span>
                                                        ) : (
                                                            <span className="inline-flex items-center gap-1 rounded-full border border-teal-200 bg-teal-50 px-2 py-0.5 text-[10px] font-semibold text-teal-800">
                                                                Terdeteksi
                                                                TikTok API
                                                            </span>
                                                        )}
                                                    </div>
                                                    <p className="mt-0.5 text-[11px] text-text-muted">
                                                        Upload terakhir:{" "}
                                                        {formatDateTime(
                                                            creator.latest_posted_at,
                                                        )}
                                                    </p>
                                                </div>

                                                <div className="flex shrink-0 flex-wrap items-center gap-1.5">
                                                    {canManage && (
                                                        <button
                                                            type="button"
                                                            onClick={() =>
                                                                void runLookupCreator(
                                                                    creator.handle,
                                                                )
                                                            }
                                                            disabled={
                                                                lookupBusy
                                                            }
                                                            className="inline-flex items-center gap-1 rounded-lg border border-border-subtle bg-surface px-2.5 py-1 text-[11px] font-semibold text-navy hover:bg-indigo-50 disabled:opacity-50"
                                                            title="Cek Followers dan GMV kreator ini via Creator Marketplace API"
                                                        >
                                                            <ShieldCheck className="h-3 w-3" />
                                                            Cek Followers
                                                        </button>
                                                    )}
                                                    {canManage &&
                                                        !isImported && (
                                                            <button
                                                                type="button"
                                                                onClick={() =>
                                                                    handleImportCreator(
                                                                        creator.handle,
                                                                    )
                                                                }
                                                                disabled={
                                                                    isBusy
                                                                }
                                                                className="inline-flex items-center gap-1 rounded-lg bg-teal-700 px-2.5 py-1 text-[11px] font-semibold text-white hover:bg-teal-800 disabled:opacity-60"
                                                            >
                                                                <UserPlus className="h-3 w-3" />
                                                                {isBusy
                                                                    ? "Memasukkan..."
                                                                    : "+ Jadikan Anggota"}
                                                            </button>
                                                        )}
                                                </div>
                                            </div>

                                            {/* Metrik Video Asli Kreator */}
                                            <div className="flex flex-wrap items-center gap-2 rounded-lg border border-border-subtle bg-surface px-2.5 py-1.5 text-[11px]">
                                                <span className="inline-flex items-center gap-1 font-semibold text-navy tabular-nums">
                                                    <PlayCircle className="h-3.5 w-3.5 text-teal-700" />
                                                    {creator.videos_count} video
                                                    {(creator.lives_count ??
                                                        0) > 0
                                                        ? ` · ${creator.lives_count} LIVE`
                                                        : ""}
                                                </span>
                                                <span className="text-border-subtle">
                                                    ·
                                                </span>
                                                <span className="inline-flex items-center gap-1 font-semibold text-text-primary tabular-nums">
                                                    <Eye className="h-3.5 w-3.5 text-navy" />
                                                    {creator.views_total.toLocaleString(
                                                        "id-ID",
                                                    )}{" "}
                                                    view
                                                </span>
                                                <span className="text-border-subtle">
                                                    ·
                                                </span>
                                                <span className="inline-flex items-center gap-1 text-text-muted tabular-nums">
                                                    <Heart className="h-3 w-3 text-rose-500" />
                                                    {creator.likes_total.toLocaleString(
                                                        "id-ID",
                                                    )}{" "}
                                                    like
                                                </span>
                                                <span className="text-border-subtle">
                                                    ·
                                                </span>
                                                <span className="text-text-muted tabular-nums">
                                                    {creator.comments_total}{" "}
                                                    komen ·{" "}
                                                    {creator.shares_total} share
                                                </span>
                                                {canViewFinancials &&
                                                    creator.gmv !== null &&
                                                    creator.gmv > 0 && (
                                                        <>
                                                            <span className="text-border-subtle">
                                                                ·
                                                            </span>
                                                            <span className="font-semibold text-emerald-700 tabular-nums">
                                                                GMV{" "}
                                                                {formatRupiah(
                                                                    creator.gmv,
                                                                )}
                                                            </span>
                                                        </>
                                                    )}
                                            </div>

                                            {/* Daftar Video Asli Kreator */}
                                            {creator.latest_videos.length >
                                                0 && (
                                                <div className="space-y-1">
                                                    {creator.latest_videos.map(
                                                        (vid) => (
                                                            <div
                                                                key={vid.id}
                                                                className="flex items-center justify-between gap-2 rounded-lg bg-surface/80 px-2.5 py-1.5 text-[11px]"
                                                            >
                                                                <div className="min-w-0 flex-1">
                                                                    {vid.url ? (
                                                                        <a
                                                                            href={
                                                                                vid.url
                                                                            }
                                                                            target="_blank"
                                                                            rel="noreferrer noopener"
                                                                            className="block truncate font-medium text-text-primary hover:text-navy hover:underline"
                                                                            title={
                                                                                vid.title
                                                                            }
                                                                        >
                                                                            {
                                                                                vid.title
                                                                            }
                                                                        </a>
                                                                    ) : (
                                                                        <p className="truncate font-medium text-text-primary">
                                                                            {
                                                                                vid.title
                                                                            }
                                                                        </p>
                                                                    )}
                                                                    <p className="text-[10px] text-text-muted">
                                                                        {formatDateTime(
                                                                            vid.posted_at,
                                                                        )}
                                                                    </p>
                                                                </div>
                                                                <span className="shrink-0 text-[10px] font-semibold text-teal-800 tabular-nums">
                                                                    {vid.views.toLocaleString(
                                                                        "id-ID",
                                                                    )}{" "}
                                                                    view ·{" "}
                                                                    {vid.likes}{" "}
                                                                    like
                                                                </span>
                                                            </div>
                                                        ),
                                                    )}
                                                </div>
                                            )}
                                        </div>
                                    </div>
                                );
                            })}
                        </div>
                    </SectionCard>
                )}

                {/* Filter Bar */}
                <div className="flex flex-col gap-2.5 rounded-2xl border border-border-subtle bg-surface p-3 shadow-xs lg:flex-row lg:items-center lg:justify-between">
                    <div className="no-scrollbar scroll-fade -mx-1 flex flex-nowrap items-center gap-1.5 overflow-x-auto px-1 sm:mx-0 sm:flex-wrap sm:overflow-visible sm:px-0 sm:[mask-image:none]">
                        <button
                            type="button"
                            onClick={() => navigate({ status: "all" })}
                            className={`shrink-0 rounded-xl border px-3 py-1.5 text-xs font-semibold ${
                                filters.status === "all"
                                    ? "border-navy bg-navy text-white"
                                    : "border-border-subtle bg-surface-muted/50 text-text-muted hover:text-text-primary"
                            }`}
                        >
                            Semua ({summary.total_affiliates})
                        </button>
                        {statuses.map((st) => (
                            <button
                                key={st.value}
                                type="button"
                                onClick={() => navigate({ status: st.value })}
                                className={`shrink-0 rounded-xl border px-3 py-1.5 text-xs font-semibold ${
                                    filters.status === st.value
                                        ? "border-navy bg-navy text-white"
                                        : "border-border-subtle bg-surface-muted/50 text-text-muted hover:text-text-primary"
                                }`}
                            >
                                {st.label} ({st.count})
                            </button>
                        ))}
                    </div>

                    <div className="flex flex-col gap-2 sm:flex-row sm:items-center">
                        <select
                            value={filters.verify ?? "all"}
                            onChange={(e) =>
                                navigate({ verify: e.target.value })
                            }
                            className="rounded-xl border border-border-subtle bg-surface px-3 py-1.5 text-xs outline-none focus:border-navy"
                        >
                            <option value="all">Semua Verifikasi Akun</option>
                            <option value="verified">
                                Akun TikTok Valid ({summary.verified_tiktok})
                            </option>
                            <option value="unverified">
                                Belum Valid / Cek Manual (
                                {summary.unverified_tiktok})
                            </option>
                        </select>

                        {forms.length > 1 && (
                            <select
                                value={filters.form_id ?? ""}
                                onChange={(e) =>
                                    navigate({
                                        form_id: e.target.value
                                            ? Number(e.target.value)
                                            : null,
                                    })
                                }
                                className="rounded-xl border border-border-subtle bg-surface px-3 py-1.5 text-xs outline-none focus:border-navy"
                            >
                                <option value="">Semua Formulir</option>
                                {forms.map((f) => (
                                    <option key={f.id} value={f.id}>
                                        {f.title}
                                    </option>
                                ))}
                            </select>
                        )}

                        <form
                            onSubmit={(e) => {
                                e.preventDefault();
                                navigate({ search });
                            }}
                            className="flex w-full gap-2 sm:w-auto"
                        >
                            <div className="relative flex-1 sm:w-56">
                                <Search className="absolute top-2.5 left-3 h-3.5 w-3.5 text-text-muted" />
                                <input
                                    value={search}
                                    onChange={(e) => setSearch(e.target.value)}
                                    placeholder="Cari nama, No. Pendaftaran (AFF-…), WA, TikTok..."
                                    className="w-full rounded-xl border border-border-subtle py-1.5 pr-3 pl-8 text-xs outline-none focus:border-navy"
                                />
                            </div>
                            <button
                                type="submit"
                                className="rounded-xl border border-border-subtle bg-surface px-3.5 py-1.5 text-xs font-semibold text-text-primary hover:bg-surface-muted"
                            >
                                Cari
                            </button>
                        </form>
                    </div>
                </div>

                {/* Tabel Anggota Affiliate Terhubung TikTok (Desktop) */}
                <div className="hidden overflow-x-auto rounded-2xl border border-border-subtle bg-surface shadow-xs md:block">
                    <table className="w-full text-left text-xs">
                        <thead className="border-b border-border-subtle bg-surface-muted/70 text-[11px] font-semibold text-text-muted">
                            <tr>
                                <th className="px-4 py-3">Anggota dan Umur</th>
                                <th className="px-4 py-3">WhatsApp</th>
                                <th className="px-4 py-3">
                                    Akun TikTok, Followers dan Viewers
                                </th>
                                <th className="px-4 py-3">
                                    Order Affiliate (Auto)
                                </th>
                                <th className="px-4 py-3">Status</th>
                                <th className="px-4 py-3">
                                    Catatan / Jawaban Lain
                                </th>
                                <th className="px-4 py-3 text-right">Aksi</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-border-subtle">
                            {submissions.data.length === 0 ? (
                                <tr>
                                    <td
                                        colSpan={7}
                                        className="px-4 py-10 text-center text-text-muted"
                                    >
                                        <UserPlus className="mx-auto mb-2 h-7 w-7 opacity-40" />
                                        <p className="font-semibold text-text-primary">
                                            Belum ada data akun affiliate masuk
                                        </p>
                                        <p className="mt-0.5 text-[11px]">
                                            Bagikan link formulir publik — data
                                            pendaftar baru otomatis muncul di
                                            sini secara live tanpa perlu
                                            refresh.
                                        </p>
                                    </td>
                                </tr>
                            ) : (
                                submissions.data.map((sub) => {
                                    const extraEntries = Object.entries(
                                        sub.answers ?? {},
                                    ).filter(
                                        ([k]) =>
                                            ![
                                                "full_name",
                                                "age",
                                                "whatsapp",
                                                "tiktok_username",
                                                "shopee_username",
                                                "consent",
                                            ].includes(k),
                                    );
                                    const perf = sub.tiktok_perf;

                                    return (
                                        <tr
                                            key={sub.id}
                                            className="hover:bg-surface-muted/40"
                                        >
                                            <td className="px-4 py-3">
                                                <p className="font-semibold text-text-primary">
                                                    {sub.full_name}
                                                </p>
                                                {sub.reference_code && (
                                                    <p
                                                        className="mt-0.5 font-mono text-[10.5px] font-semibold tracking-wider text-navy"
                                                        title="Nomor Pendaftaran, bisa dicari"
                                                    >
                                                        {sub.reference_code}
                                                    </p>
                                                )}
                                                <p className="mt-0.5 text-[11px] text-text-muted">
                                                    {sub.age !== null
                                                        ? `Umur ${sub.age} thn`
                                                        : "Umur —"}{" "}
                                                    ·{" "}
                                                    {formatDateTime(
                                                        sub.submitted_at,
                                                    )}
                                                </p>
                                                {sub.form_title && (
                                                    <span className="mt-1 inline-block rounded bg-slate-100 px-1.5 py-0.5 text-[10px] font-medium text-slate-600">
                                                        {sub.form_title}
                                                    </span>
                                                )}
                                            </td>
                                            <td className="px-4 py-3">
                                                <p className="font-mono text-[11px] font-medium text-text-primary">
                                                    {sub.whatsapp || "—"}
                                                </p>
                                                {sub.wa_url && (
                                                    <a
                                                        href={sub.wa_url}
                                                        target="_blank"
                                                        rel="noreferrer"
                                                        className="mt-1 inline-flex items-center gap-1 rounded-lg bg-emerald-50 px-2 py-0.5 text-[11px] font-semibold text-emerald-700 hover:bg-emerald-100"
                                                    >
                                                        <MessageCircle className="h-3 w-3" />
                                                        Chat WA
                                                    </a>
                                                )}
                                            </td>
                                            <td className="px-4 py-3">
                                                <div className="space-y-1.5">
                                                    <div className="flex items-center gap-2">
                                                        {sub.tiktok_avatar_url && (
                                                            <img
                                                                src={
                                                                    sub.tiktok_avatar_url
                                                                }
                                                                alt=""
                                                                className="h-7 w-7 shrink-0 rounded-full border border-border-subtle object-cover"
                                                            />
                                                        )}
                                                        <div className="min-w-0">
                                                            <div className="flex flex-wrap items-center gap-1.5">
                                                                <span className="rounded bg-teal-50 px-1.5 py-0.5 text-[10px] font-semibold text-teal-800">
                                                                    TikTok
                                                                </span>
                                                                {sub.tiktok_url ? (
                                                                    <a
                                                                        href={
                                                                            sub.tiktok_url
                                                                        }
                                                                        target="_blank"
                                                                        rel="noreferrer"
                                                                        className="inline-flex items-center gap-0.5 font-medium text-navy hover:underline"
                                                                    >
                                                                        {
                                                                            sub.tiktok_username
                                                                        }
                                                                        <ExternalLink className="h-2.5 w-2.5" />
                                                                    </a>
                                                                ) : (
                                                                    <span className="text-text-muted">
                                                                        {sub.tiktok_username ||
                                                                            "—"}
                                                                    </span>
                                                                )}
                                                            </div>
                                                            <div className="mt-1 flex flex-wrap items-center gap-1">
                                                                <span
                                                                    title={
                                                                        sub.tiktok_verify_note ??
                                                                        undefined
                                                                    }
                                                                    className={`inline-flex items-center gap-1 rounded-full border px-1.5 py-0.5 text-[10px] font-semibold ${
                                                                        VERIFY_BADGE[
                                                                            sub
                                                                                .tiktok_verify_status
                                                                        ] ??
                                                                        VERIFY_BADGE.pending
                                                                    }`}
                                                                >
                                                                    {sub.tiktok_verify_status ===
                                                                        "verified" && (
                                                                        <BadgeCheck className="h-3 w-3" />
                                                                    )}
                                                                    {
                                                                        sub.tiktok_verify_label
                                                                    }
                                                                </span>
                                                                {sub.tiktok_creator_level !==
                                                                    null && (
                                                                    <span className="rounded bg-indigo-50 px-1.5 py-0.5 text-[10px] font-semibold text-navy">
                                                                        Lv.
                                                                        {
                                                                            sub.tiktok_creator_level
                                                                        }
                                                                    </span>
                                                                )}
                                                            </div>
                                                        </div>
                                                    </div>

                                                    {sub.tiktok_verify_status ===
                                                        "verified" && (
                                                        <div className="flex flex-wrap items-center gap-2 rounded-lg bg-emerald-50/60 px-2 py-1 text-[10px] font-medium text-emerald-950">
                                                            <span className="inline-flex items-center gap-1">
                                                                <Users className="h-3 w-3 text-emerald-700" />
                                                                <strong>
                                                                    {formatCompactCount(
                                                                        sub.tiktok_followers,
                                                                    )}
                                                                </strong>{" "}
                                                                followers
                                                            </span>
                                                            <span className="inline-flex items-center gap-1">
                                                                <Eye className="h-3 w-3 text-teal-700" />
                                                                <strong>
                                                                    {formatCompactCount(
                                                                        sub.tiktok_avg_video_views,
                                                                    )}
                                                                </strong>{" "}
                                                                video ·{" "}
                                                                <strong>
                                                                    {formatCompactCount(
                                                                        sub.tiktok_avg_live_views,
                                                                    )}
                                                                </strong>{" "}
                                                                LIVE
                                                            </span>
                                                            {canViewFinancials &&
                                                                sub.tiktok_creator_gmv !==
                                                                    null &&
                                                                sub.tiktok_creator_gmv >
                                                                    0 && (
                                                                    <span className="font-semibold text-navy">
                                                                        GMV 30h:{" "}
                                                                        {formatRupiah(
                                                                            sub.tiktok_creator_gmv,
                                                                        )}
                                                                    </span>
                                                                )}
                                                        </div>
                                                    )}

                                                    <div className="flex items-center gap-1.5">
                                                        <span className="rounded bg-orange-50 px-1.5 py-0.5 text-[10px] font-semibold text-orange-800">
                                                            Shopee
                                                        </span>
                                                        <span className="text-text-primary">
                                                            {sub.shopee_username ||
                                                                "—"}
                                                        </span>
                                                    </div>
                                                    <ScreenshotStrip
                                                        shots={
                                                            sub.tiktok_screenshots ??
                                                            []
                                                        }
                                                    />
                                                </div>
                                            </td>
                                            <td className="px-4 py-3">
                                                {perf ? (
                                                    <div className="space-y-0.5">
                                                        {(perf.videos_count ??
                                                            0) > 0 && (
                                                            <p className="font-semibold text-navy tabular-nums">
                                                                {
                                                                    perf.videos_count
                                                                }{" "}
                                                                video ·{" "}
                                                                {(
                                                                    perf.video_views ??
                                                                    0
                                                                ).toLocaleString(
                                                                    "id-ID",
                                                                )}{" "}
                                                                view
                                                            </p>
                                                        )}
                                                        <p className="font-semibold text-teal-800 tabular-nums">
                                                            {perf.orders_count}{" "}
                                                            order ·{" "}
                                                            {perf.units_sold}{" "}
                                                            pcs
                                                        </p>
                                                        <p className="text-[10px] text-text-muted">
                                                            {perf.video_orders}{" "}
                                                            Video ·{" "}
                                                            {perf.live_orders}{" "}
                                                            LIVE ·{" "}
                                                            {
                                                                perf.showcase_orders
                                                            }{" "}
                                                            Etalase
                                                        </p>
                                                        {canViewFinancials &&
                                                            perf.gmv !== null &&
                                                            perf.gmv > 0 && (
                                                                <p className="text-[11px] font-semibold text-navy tabular-nums">
                                                                    GMV{" "}
                                                                    {formatRupiah(
                                                                        perf.gmv,
                                                                    )}{" "}
                                                                    · Kom.{" "}
                                                                    {formatRupiah(
                                                                        perf.commission ??
                                                                            0,
                                                                    )}
                                                                </p>
                                                            )}
                                                    </div>
                                                ) : (
                                                    <span className="text-[11px] text-text-muted">
                                                        0 order tercatat
                                                    </span>
                                                )}
                                            </td>
                                            <td className="px-4 py-3">
                                                <span
                                                    className={`inline-flex rounded-full border px-2 py-0.5 text-[11px] font-semibold ${
                                                        STATUS_BADGE[
                                                            sub.status
                                                        ] ??
                                                        "border-border-subtle bg-surface-muted text-text-muted"
                                                    }`}
                                                >
                                                    {sub.status_label}
                                                </span>
                                            </td>
                                            <td className="max-w-xs px-4 py-3">
                                                {sub.internal_notes && (
                                                    <p className="text-[11px] text-text-primary">
                                                        {sub.internal_notes}
                                                    </p>
                                                )}
                                                {extraEntries.length > 0 && (
                                                    <div className="mt-1 space-y-0.5">
                                                        {extraEntries.map(
                                                            ([k, v]) => (
                                                                <p
                                                                    key={k}
                                                                    className="truncate text-[10px] text-text-muted"
                                                                >
                                                                    <span className="font-semibold">
                                                                        {k}:
                                                                    </span>{" "}
                                                                    {typeof v ===
                                                                    "boolean"
                                                                        ? v
                                                                            ? "Ya"
                                                                            : "Tidak"
                                                                        : String(
                                                                              v ??
                                                                                  "—",
                                                                          )}
                                                                </p>
                                                            ),
                                                        )}
                                                    </div>
                                                )}
                                                {!sub.internal_notes &&
                                                    extraEntries.length ===
                                                        0 && (
                                                        <span className="text-text-muted">
                                                            —
                                                        </span>
                                                    )}
                                            </td>
                                            <td className="px-4 py-3 text-right">
                                                {canEdit ? (
                                                    <div className="inline-flex items-center gap-1">
                                                        {canManage &&
                                                            sub.tiktok_username && (
                                                                <button
                                                                    type="button"
                                                                    onClick={() =>
                                                                        handleVerifyOne(
                                                                            sub,
                                                                        )
                                                                    }
                                                                    disabled={
                                                                        verifyingId ===
                                                                        sub.id
                                                                    }
                                                                    className="rounded-lg border border-border-subtle p-1.5 text-teal-700 hover:border-teal-400 hover:bg-teal-50 disabled:opacity-50"
                                                                    title="Cek ulang akun, followers dan viewers TikTok"
                                                                >
                                                                    <ShieldCheck
                                                                        className={`h-3.5 w-3.5 ${verifyingId === sub.id ? "animate-pulse" : ""}`}
                                                                    />
                                                                </button>
                                                            )}
                                                        <button
                                                            type="button"
                                                            onClick={() =>
                                                                setEditingSubmission(
                                                                    sub,
                                                                )
                                                            }
                                                            className="rounded-lg border border-border-subtle p-1.5 text-text-muted hover:border-navy hover:text-navy"
                                                            title="Edit data affiliate"
                                                        >
                                                            <Pencil className="h-3.5 w-3.5" />
                                                        </button>
                                                        {canManage && (
                                                            <button
                                                                type="button"
                                                                onClick={() =>
                                                                    deleteSubmission(
                                                                        sub,
                                                                    )
                                                                }
                                                                className="rounded-lg border border-border-subtle p-1.5 text-text-muted hover:border-rose-300 hover:text-rose-600"
                                                                title="Hapus data affiliate"
                                                            >
                                                                <Trash2 className="h-3.5 w-3.5" />
                                                            </button>
                                                        )}
                                                    </div>
                                                ) : (
                                                    <span className="text-[11px] text-text-muted">
                                                        Baca saja
                                                    </span>
                                                )}
                                            </td>
                                        </tr>
                                    );
                                })
                            )}
                        </tbody>
                    </table>
                </div>

                {/* Kartu Responsif Mobile */}
                <div className="space-y-2.5 md:hidden">
                    {submissions.data.length === 0 ? (
                        <div className="rounded-2xl border border-border-subtle bg-surface p-6 text-center text-xs text-text-muted">
                            <UserPlus className="mx-auto mb-2 h-7 w-7 opacity-40" />
                            <p className="font-semibold text-text-primary">
                                Belum ada data akun affiliate masuk
                            </p>
                            <p className="mt-1">
                                Data baru otomatis muncul secara live di sini
                                tanpa perlu refresh.
                            </p>
                        </div>
                    ) : (
                        submissions.data.map((sub) => (
                            <div
                                key={sub.id}
                                className="rounded-2xl border border-border-subtle bg-surface p-3.5 shadow-xs"
                            >
                                <div className="flex items-start justify-between gap-2">
                                    <div>
                                        <p className="text-sm font-semibold text-text-primary">
                                            {sub.full_name}
                                        </p>
                                        {sub.reference_code && (
                                            <p className="font-mono text-[10.5px] font-semibold tracking-wider text-navy">
                                                {sub.reference_code}
                                            </p>
                                        )}
                                        <p className="text-[11px] text-text-muted">
                                            {sub.age !== null
                                                ? `Umur ${sub.age} thn`
                                                : "Umur —"}{" "}
                                            · {formatDateTime(sub.submitted_at)}
                                        </p>
                                    </div>
                                    <span
                                        className={`shrink-0 rounded-full border px-2 py-0.5 text-[10px] font-semibold ${
                                            STATUS_BADGE[sub.status] ??
                                            "border-border-subtle bg-surface-muted"
                                        }`}
                                    >
                                        {sub.status_label}
                                    </span>
                                </div>

                                <div className="mt-2.5 space-y-1 rounded-xl bg-surface-muted/60 p-2.5 text-xs">
                                    <p>
                                        <span className="text-text-muted">
                                            WA:
                                        </span>{" "}
                                        <span className="font-mono font-medium">
                                            {sub.whatsapp || "—"}
                                        </span>
                                    </p>
                                    <p>
                                        <span className="text-text-muted">
                                            TikTok:
                                        </span>{" "}
                                        <span className="font-medium text-navy">
                                            {sub.tiktok_username || "—"}
                                        </span>{" "}
                                        <span
                                            className={`ml-1 inline-flex items-center gap-0.5 rounded-full border px-1.5 py-0.5 text-[10px] font-semibold ${
                                                VERIFY_BADGE[
                                                    sub.tiktok_verify_status
                                                ] ?? VERIFY_BADGE.pending
                                            }`}
                                        >
                                            {sub.tiktok_verify_label}
                                        </span>
                                    </p>
                                    {sub.tiktok_verify_status ===
                                        "verified" && (
                                        <p className="text-[11px] font-medium text-emerald-900">
                                            Followers:{" "}
                                            <strong>
                                                {formatCompactCount(
                                                    sub.tiktok_followers,
                                                )}
                                            </strong>{" "}
                                            · Video:{" "}
                                            <strong>
                                                {formatCompactCount(
                                                    sub.tiktok_avg_video_views,
                                                )}
                                            </strong>{" "}
                                            · LIVE:{" "}
                                            <strong>
                                                {formatCompactCount(
                                                    sub.tiktok_avg_live_views,
                                                )}
                                            </strong>
                                        </p>
                                    )}
                                    <p>
                                        <span className="text-text-muted">
                                            Shopee:
                                        </span>{" "}
                                        <span className="font-medium">
                                            {sub.shopee_username || "—"}
                                        </span>
                                    </p>
                                    <ScreenshotStrip
                                        shots={sub.tiktok_screenshots ?? []}
                                    />
                                    {sub.tiktok_perf && (
                                        <div className="mt-1.5 border-t border-border-subtle pt-1.5 text-[11px]">
                                            {(sub.tiktok_perf.videos_count ??
                                                0) > 0 && (
                                                <p className="font-semibold text-navy">
                                                    Video TikTok:{" "}
                                                    {
                                                        sub.tiktok_perf
                                                            .videos_count
                                                    }{" "}
                                                    video ·{" "}
                                                    {(
                                                        sub.tiktok_perf
                                                            .video_views ?? 0
                                                    ).toLocaleString(
                                                        "id-ID",
                                                    )}{" "}
                                                    view
                                                </p>
                                            )}
                                            <p className="font-semibold text-teal-800">
                                                Order Affiliate:{" "}
                                                {sub.tiktok_perf.orders_count}{" "}
                                                order ·{" "}
                                                {sub.tiktok_perf.units_sold} pcs
                                            </p>
                                            {canViewFinancials &&
                                                sub.tiktok_perf.gmv !== null &&
                                                sub.tiktok_perf.gmv > 0 && (
                                                    <p className="font-semibold text-navy">
                                                        GMV{" "}
                                                        {formatRupiah(
                                                            sub.tiktok_perf.gmv,
                                                        )}{" "}
                                                        · Komisi{" "}
                                                        {formatRupiah(
                                                            sub.tiktok_perf
                                                                .commission ??
                                                                0,
                                                        )}
                                                    </p>
                                                )}
                                        </div>
                                    )}
                                </div>

                                <div className="mt-2.5 flex flex-wrap items-center gap-2">
                                    {sub.wa_url && (
                                        <a
                                            href={sub.wa_url}
                                            target="_blank"
                                            rel="noreferrer"
                                            className="inline-flex items-center gap-1 rounded-lg bg-emerald-600 px-3 py-1.5 text-[11px] font-semibold text-white"
                                        >
                                            <MessageCircle className="h-3.5 w-3.5" />
                                            Chat WA
                                        </a>
                                    )}
                                    {sub.tiktok_url && (
                                        <a
                                            href={sub.tiktok_url}
                                            target="_blank"
                                            rel="noreferrer"
                                            className="inline-flex items-center gap-1 rounded-lg border border-border-subtle px-2.5 py-1.5 text-[11px] font-semibold text-navy"
                                        >
                                            <ExternalLink className="h-3 w-3" />
                                            TikTok
                                        </a>
                                    )}
                                    {canEdit && (
                                        <div className="ml-auto flex items-center gap-1.5">
                                            {canManage &&
                                                sub.tiktok_username && (
                                                    <button
                                                        type="button"
                                                        onClick={() =>
                                                            handleVerifyOne(sub)
                                                        }
                                                        disabled={
                                                            verifyingId ===
                                                            sub.id
                                                        }
                                                        className="inline-flex items-center gap-1 rounded-lg border border-border-subtle px-2.5 py-1.5 text-[11px] font-semibold text-teal-700 hover:border-teal-400 hover:bg-teal-50 disabled:opacity-50"
                                                        title="Cek ulang akun, followers dan viewers TikTok"
                                                        aria-label="Verifikasi TikTok"
                                                    >
                                                        <ShieldCheck
                                                            className={`h-3.5 w-3.5 ${verifyingId === sub.id ? "animate-pulse" : ""}`}
                                                        />
                                                        Cek TikTok
                                                    </button>
                                                )}
                                            <button
                                                type="button"
                                                onClick={() =>
                                                    setEditingSubmission(sub)
                                                }
                                                className="inline-flex items-center gap-1 rounded-lg border border-border-subtle px-2.5 py-1.5 text-[11px] font-semibold text-text-primary"
                                            >
                                                <Pencil className="h-3 w-3" />
                                                Edit
                                            </button>
                                            {canManage && (
                                                <button
                                                    type="button"
                                                    onClick={() =>
                                                        deleteSubmission(sub)
                                                    }
                                                    className="inline-flex items-center justify-center rounded-lg border border-border-subtle p-1.5 text-text-muted hover:border-rose-300 hover:text-rose-600"
                                                    title="Hapus data affiliate"
                                                    aria-label="Hapus data affiliate"
                                                >
                                                    <Trash2 className="h-3.5 w-3.5" />
                                                </button>
                                            )}
                                        </div>
                                    )}
                                </div>
                            </div>
                        ))
                    )}
                </div>

                {/* Pagination */}
                {submissions.last_page > 1 && (
                    <div className="flex flex-col gap-2 text-xs text-text-muted sm:flex-row sm:items-center sm:justify-between">
                        <span>
                            Halaman {submissions.current_page} dari{" "}
                            {submissions.last_page} ({submissions.total} akun)
                        </span>
                        <div className="flex flex-wrap gap-1.5">
                            {submissions.links
                                .filter((l) => l.url)
                                .map((l, idx) => (
                                    <button
                                        key={idx}
                                        type="button"
                                        onClick={() =>
                                            l.url && router.visit(l.url)
                                        }
                                        className={`rounded-lg border px-2.5 py-1 text-xs ${
                                            l.active
                                                ? "border-navy bg-navy text-white"
                                                : "border-border-subtle bg-surface hover:bg-surface-muted"
                                        }`}
                                        dangerouslySetInnerHTML={{
                                            __html: l.label,
                                        }}
                                    />
                                ))}
                        </div>
                    </div>
                )}

                {/* Panel Kreator Aktif TikTok yang Belum Mengisi Form */}
                {tiktokPerformance.unregistered_creators.length > 0 && (
                    <SectionCard
                        title="Kreator TikTok Aktif yang Belum Daftar"
                        subtitle="Sudah menghasilkan penjualan di TikTok Shop tetapi belum terdaftar di formulir JUNSO. Ajak isi form."
                    >
                        <div className="grid grid-cols-1 gap-2.5 sm:grid-cols-2 lg:grid-cols-3">
                            {tiktokPerformance.unregistered_creators.map(
                                (c) => (
                                    <div
                                        key={c.handle}
                                        className="flex items-center justify-between gap-2 rounded-xl border border-amber-200/80 bg-amber-50/40 p-3 text-xs"
                                    >
                                        <div className="min-w-0">
                                            {c.profile_url ? (
                                                <a
                                                    href={c.profile_url}
                                                    target="_blank"
                                                    rel="noreferrer"
                                                    className="inline-flex items-center gap-1 font-semibold text-navy hover:underline"
                                                >
                                                    {c.handle}
                                                    <ExternalLink className="h-3 w-3" />
                                                </a>
                                            ) : (
                                                <p className="font-semibold text-navy">
                                                    {c.handle}
                                                </p>
                                            )}
                                            <p className="mt-0.5 text-[11px] text-text-muted">
                                                {c.orders_count} order ·{" "}
                                                {c.units_sold} pcs
                                                {canViewFinancials &&
                                                c.gmv !== null
                                                    ? ` · ${formatRupiah(c.gmv)}`
                                                    : ""}
                                            </p>
                                        </div>
                                        {primaryForm && (
                                            <button
                                                type="button"
                                                onClick={() =>
                                                    copyLink(primaryForm)
                                                }
                                                className="shrink-0 rounded-lg border border-amber-300 bg-white px-2.5 py-1 text-[11px] font-semibold text-amber-900 hover:bg-amber-100"
                                            >
                                                Salin Link Form
                                            </button>
                                        )}
                                    </div>
                                ),
                            )}
                        </div>
                    </SectionCard>
                )}

                {/* Panel Transaksi Order Affiliate TikTok Terbaru */}
                <SectionCard
                    title="Transaksi Affiliate TikTok Terbaru"
                    subtitle="Pesanan dari video, LIVE, atau etalase kreator affiliate. Tersinkron otomatis."
                    action={
                        <span className="inline-flex items-center gap-1 text-[11px] font-medium text-text-muted">
                            <TrendingUp className="h-3.5 w-3.5 text-teal-600" />
                            {tiktokPerformance.recent_orders.length} transaksi
                            terbaru
                        </span>
                    }
                >
                    {tiktokPerformance.recent_orders.length === 0 ? (
                        <div className="py-6 text-center text-xs text-text-muted">
                            <ShoppingBag className="mx-auto mb-2 h-6 w-6 opacity-40" />
                            <p className="font-semibold text-text-primary">
                                Belum ada transaksi affiliate TikTok yang
                                tercatat
                            </p>
                            <p className="mt-0.5 text-[11px]">
                                {tiktokStatus.scope_missing
                                    ? "Aktifkan scope Read Seller Affiliate Collaboration, ID 733764, di TikTok Shop Partner Center, klik Publish changes, lalu sambungkan ulang TikTok Shop di menu Toko Online."
                                    : "Begitu ada pembelian melalui kreator affiliate TikTok Shop, transaksinya otomatis muncul dan terhubung ke akun anggota di sini."}
                            </p>
                        </div>
                    ) : (
                        <>
                            <ul className="divide-y divide-border-subtle md:hidden">
                                {tiktokPerformance.recent_orders.map((ord) => (
                                    <li
                                        key={ord.id}
                                        className={`space-y-1 py-2.5 text-xs ${
                                            ord.is_cancelled ? "opacity-60" : ""
                                        }`}
                                    >
                                        <div className="flex items-start justify-between gap-2">
                                            <div className="min-w-0">
                                                <p className="font-mono text-[11px] font-semibold break-all text-text-primary">
                                                    {ord.external_order_id}
                                                </p>
                                                <p className="text-[11px] font-semibold text-navy">
                                                    {ord.creator_username}{" "}
                                                    <span className="font-normal text-text-muted">
                                                        ·{" "}
                                                        {ord.matched_affiliate_name ||
                                                            "Belum isi form"}
                                                    </span>
                                                </p>
                                            </div>
                                            <span className="shrink-0 rounded-full border border-teal-200 bg-teal-50 px-2 py-0.5 text-[10px] font-semibold text-teal-800">
                                                {ord.content_type_label}
                                            </span>
                                        </div>
                                        <p className="font-medium text-text-primary">
                                            {ord.product_name}
                                            {ord.sku ? (
                                                <span className="ml-1 font-mono text-[10px] text-text-muted">
                                                    ({ord.sku})
                                                </span>
                                            ) : null}
                                        </p>
                                        <div className="flex flex-wrap items-center justify-between gap-2 text-[11px] tabular-nums">
                                            <span className="text-text-muted">
                                                {formatDateTime(ord.ordered_at)}{" "}
                                                · {ord.order_status} ·{" "}
                                                <strong className="text-text-primary">
                                                    {ord.quantity} pcs
                                                </strong>
                                            </span>
                                            {canViewFinancials && (
                                                <span className="font-semibold text-navy">
                                                    {formatRupiah(
                                                        ord.gross_amount ?? 0,
                                                    )}
                                                    <span className="text-indigo-700">
                                                        {" "}
                                                        · Komisi{" "}
                                                        {formatRupiah(
                                                            ord.commission_amount ??
                                                                0,
                                                        )}
                                                    </span>
                                                </span>
                                            )}
                                        </div>
                                    </li>
                                ))}
                            </ul>

                            <div className="hidden overflow-x-auto md:block">
                                <table className="w-full min-w-[680px] text-left text-xs">
                                <thead className="border-b border-border-subtle text-[11px] font-semibold text-text-muted">
                                    <tr>
                                        <th className="py-2 pr-3">
                                            Waktu dan Order
                                        </th>
                                        <th className="px-3 py-2">Kreator</th>
                                        <th className="px-3 py-2">Produk</th>
                                        <th className="px-3 py-2">Sumber</th>
                                        <th className="px-3 py-2 text-right">
                                            Qty
                                        </th>
                                        {canViewFinancials && (
                                            <>
                                                <th className="px-3 py-2 text-right">
                                                    GMV
                                                </th>
                                                <th className="py-2 pl-3 text-right">
                                                    Komisi
                                                </th>
                                            </>
                                        )}
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-border-subtle">
                                    {tiktokPerformance.recent_orders.map(
                                        (ord) => (
                                            <tr
                                                key={ord.id}
                                                className={
                                                    ord.is_cancelled
                                                        ? "opacity-60"
                                                        : ""
                                                }
                                            >
                                                <td className="py-2.5 pr-3">
                                                    <p className="font-mono text-[11px] font-semibold text-text-primary">
                                                        {ord.external_order_id}
                                                    </p>
                                                    <p className="text-[10px] text-text-muted">
                                                        {formatDateTime(
                                                            ord.ordered_at,
                                                        )}{" "}
                                                        · {ord.order_status}
                                                    </p>
                                                </td>
                                                <td className="px-3 py-2.5">
                                                    <p className="font-semibold text-navy">
                                                        {ord.creator_username}
                                                    </p>
                                                    {ord.matched_affiliate_name ? (
                                                        <span className="inline-block rounded bg-emerald-50 px-1.5 py-0.5 text-[10px] font-semibold text-emerald-700">
                                                            {
                                                                ord.matched_affiliate_name
                                                            }
                                                        </span>
                                                    ) : (
                                                        <span className="inline-block rounded bg-amber-50 px-1.5 py-0.5 text-[10px] font-medium text-amber-800">
                                                            Belum isi form
                                                        </span>
                                                    )}
                                                </td>
                                                <td className="px-3 py-2.5">
                                                    <p className="font-medium text-text-primary">
                                                        {ord.product_name}
                                                    </p>
                                                    {ord.sku && (
                                                        <p className="font-mono text-[10px] text-text-muted">
                                                            {ord.sku}
                                                        </p>
                                                    )}
                                                </td>
                                                <td className="px-3 py-2.5">
                                                    <span className="rounded-full border border-teal-200 bg-teal-50 px-2 py-0.5 text-[10px] font-semibold text-teal-800">
                                                        {ord.content_type_label}
                                                    </span>
                                                </td>
                                                <td className="px-3 py-2.5 text-right font-semibold tabular-nums">
                                                    {ord.quantity} pcs
                                                </td>
                                                {canViewFinancials && (
                                                    <>
                                                        <td className="px-3 py-2.5 text-right font-semibold text-navy tabular-nums">
                                                            {formatRupiah(
                                                                ord.gross_amount ??
                                                                    0,
                                                            )}
                                                        </td>
                                                        <td className="py-2.5 pl-3 text-right tabular-nums">
                                                            <p className="font-semibold text-indigo-700">
                                                                {formatRupiah(
                                                                    ord.commission_amount ??
                                                                        0,
                                                                )}
                                                            </p>
                                                            {ord.commission_percent !==
                                                                null &&
                                                                ord.commission_percent >
                                                                    0 && (
                                                                    <p className="text-[10px] text-text-muted">
                                                                        {
                                                                            ord.commission_percent
                                                                        }
                                                                        %
                                                                    </p>
                                                                )}
                                                        </td>
                                                    </>
                                                )}
                                            </tr>
                                        ),
                                    )}
                                </tbody>
                            </table>
                            </div>
                        </>
                    )}
                </SectionCard>

                {live.trackingLinks && (
                    <AffiliateTrackingLinksSection
                        data={live.trackingLinks}
                        canManage={canManage}
                        tiktokConnected={tiktokStatus.tiktok_connected}
                        onChanged={() => void fetchLiveSnapshot()}
                    />
                )}

                {editingSubmission && canEdit && (
                    <EditAffiliateModal
                        submission={editingSubmission}
                        onClose={() => setEditingSubmission(null)}
                        onSaved={() => void fetchLiveSnapshot()}
                    />
                )}
            </div>
        </>
    );
}

const MAX_AFFILIATE_SCREENSHOTS = 6;
const SCREENSHOT_MAX_MB = 10;

/** Deretan kecil SS profil TikTok di daftar affiliate. Klik untuk membuka gambar penuh. */
function ScreenshotStrip({ shots }: { shots: AffiliateScreenshot[] }) {
    if (shots.length === 0) {
        return null;
    }
    const shown = shots.slice(0, 3);
    return (
        <div className="flex items-center gap-1.5">
            <span className="rounded bg-slate-100 px-1.5 py-0.5 text-[10px] font-semibold text-slate-700">
                SS
            </span>
            <div className="flex items-center gap-1">
                {shown.map((shot) => (
                    <a
                        key={shot.id}
                        href={shot.url}
                        target="_blank"
                        rel="noreferrer"
                        title={
                            shot.uploaded_by
                                ? `${shot.name}, diunggah ${shot.uploaded_by}`
                                : shot.name
                        }
                        className="block h-9 w-7 overflow-hidden rounded border border-border-subtle bg-surface-muted hover:border-navy"
                    >
                        <img
                            src={shot.url}
                            alt="SS profil TikTok"
                            loading="lazy"
                            className="h-full w-full object-cover"
                        />
                    </a>
                ))}
                {shots.length > shown.length && (
                    <span className="text-[10px] font-semibold text-text-muted">
                        +{shots.length - shown.length}
                    </span>
                )}
            </div>
        </div>
    );
}

function EditAffiliateModal({
    submission,
    onClose,
    onSaved,
}: {
    submission: AffiliateSubmissionRow;
    onClose: () => void;
    onSaved: () => void;
}) {
    const form = useForm({
        full_name: submission.full_name,
        age: submission.age !== null ? String(submission.age) : "",
        whatsapp: submission.whatsapp ?? "",
        tiktok_username: submission.tiktok_username ?? "",
        shopee_username: submission.shopee_username ?? "",
        status: submission.status,
        internal_notes: submission.internal_notes ?? "",
        screenshots: [] as File[],
        remove_screenshots: [] as string[],
    });
    const existingShots = submission.tiktok_screenshots ?? [];
    const keptShots = existingShots.filter(
        (shot) => !form.data.remove_screenshots.includes(shot.id),
    );
    const shotRoom = Math.max(
        0,
        MAX_AFFILIATE_SCREENSHOTS -
            keptShots.length -
            form.data.screenshots.length,
    );
    const [shotNotice, setShotNotice] = useState<string | null>(null);
    const [dragOver, setDragOver] = useState(false);
    const shotInputRef = useRef<HTMLInputElement | null>(null);

    const previews = useMemo(
        () => form.data.screenshots.map((file) => URL.createObjectURL(file)),
        [form.data.screenshots],
    );
    useEffect(
        () => () => previews.forEach((url) => URL.revokeObjectURL(url)),
        [previews],
    );

    /** Tambah SS baru: hanya gambar, maksimal 10 MB, dan total 6 SS per affiliate. */
    const addShots = (picked: File[]) => {
        const problems: string[] = [];
        const ok = picked.filter((file) => {
            const isImage =
                file.type.startsWith("image/") ||
                /\.(heic|heif)$/i.test(file.name);
            if (!isImage) {
                problems.push(`${file.name} bukan gambar.`);
                return false;
            }
            if (file.size > SCREENSHOT_MAX_MB * 1024 * 1024) {
                problems.push(
                    `${file.name} lebih dari ${SCREENSHOT_MAX_MB} MB.`,
                );
                return false;
            }
            return true;
        });
        if (ok.length > shotRoom) {
            problems.push(
                `Maksimal ${MAX_AFFILIATE_SCREENSHOTS} SS per affiliate. ${ok.length - shotRoom} gambar tidak ditambahkan.`,
            );
        }
        setShotNotice(problems.length > 0 ? problems.join(" ") : null);
        if (ok.length > 0 && shotRoom > 0) {
            form.setData("screenshots", [
                ...form.data.screenshots,
                ...ok.slice(0, shotRoom),
            ]);
        }
    };

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        const withFiles = form.data.screenshots.length > 0;
        form.transform((d) => ({
            ...d,
            age: d.age !== "" ? Number(d.age) : null,
            ...(withFiles ? { _method: "put" } : {}),
        }));
        const options = {
            preserveScroll: true,
            onSuccess: () => {
                onSaved();
                onClose();
            },
        };
        if (withFiles) {
            form.post(`/affiliates/submissions/${submission.id}`, {
                ...options,
                forceFormData: true,
            });
        } else {
            form.put(`/affiliates/submissions/${submission.id}`, options);
        }
    };

    const allErrors = form.errors as Record<string, string | undefined>;
    const shotError =
        allErrors.screenshots ??
        Object.entries(allErrors).find(([k]) =>
            k.startsWith("screenshots."),
        )?.[1];

    return (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/55 p-3 sm:p-4">
            <div className="max-h-[90vh] w-full max-w-lg overflow-y-auto rounded-2xl border border-border-subtle bg-surface p-5 shadow-2xl">
                <div className="flex items-start justify-between gap-2 border-b border-border-subtle pb-3">
                    <div>
                        <h2 className="text-base font-bold text-text-primary">
                            Edit Data Akun Affiliate
                        </h2>
                        <p className="text-xs text-text-muted">
                            Mengubah username TikTok akan otomatis mencocokkan
                            ulang performa order TikTok affiliate ini.
                        </p>
                        {submission.updated_by_name && (
                            <p className="mt-1 text-[11px] text-text-muted">
                                Terakhir diubah oleh{" "}
                                <strong className="text-text-primary">
                                    {submission.updated_by_name}
                                </strong>
                                {submission.updated_at
                                    ? `, ${formatDateTime(submission.updated_at)}`
                                    : ""}
                            </p>
                        )}
                    </div>
                    <button
                        type="button"
                        onClick={onClose}
                        className="rounded-lg p-1 text-text-muted hover:bg-surface-muted"
                    >
                        <X className="h-4 w-4" />
                    </button>
                </div>

                <form onSubmit={submit} className="mt-4 space-y-3 text-xs">
                    <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
                        <div className="sm:col-span-2">
                            <label className="font-semibold text-text-primary">
                                Nama Lengkap
                            </label>
                            <input
                                value={form.data.full_name}
                                onChange={(e) =>
                                    form.setData("full_name", e.target.value)
                                }
                                required
                                className="mt-1 w-full rounded-xl border border-border-subtle px-3 py-2 text-xs outline-none focus:border-navy"
                            />
                        </div>
                        <div>
                            <label className="font-semibold text-text-primary">
                                Umur (thn)
                            </label>
                            <input
                                type="number"
                                min={10}
                                max={120}
                                value={form.data.age}
                                onChange={(e) =>
                                    form.setData("age", e.target.value)
                                }
                                className="mt-1 w-full rounded-xl border border-border-subtle px-3 py-2 text-xs outline-none focus:border-navy"
                            />
                        </div>
                    </div>

                    <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                        <div>
                            <label className="font-semibold text-text-primary">
                                Nomor WhatsApp
                            </label>
                            <input
                                value={form.data.whatsapp}
                                onChange={(e) =>
                                    form.setData("whatsapp", e.target.value)
                                }
                                className="mt-1 w-full rounded-xl border border-border-subtle px-3 py-2 text-xs outline-none focus:border-navy"
                            />
                        </div>
                        <div>
                            <label className="font-semibold text-text-primary">
                                Status Anggota
                            </label>
                            <select
                                value={form.data.status}
                                onChange={(e) =>
                                    form.setData("status", e.target.value)
                                }
                                className="mt-1 w-full rounded-xl border border-border-subtle bg-surface px-3 py-2 text-xs outline-none focus:border-navy"
                            >
                                <option value="baru">Baru Masuk</option>
                                <option value="aktif">Aktif</option>
                                <option value="vip">Affiliate VIP</option>
                                <option value="nonaktif">Nonaktif</option>
                            </select>
                        </div>
                    </div>

                    <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                        <div>
                            <label className="font-semibold text-text-primary">
                                Username TikTok
                            </label>
                            <input
                                value={form.data.tiktok_username}
                                onChange={(e) =>
                                    form.setData(
                                        "tiktok_username",
                                        e.target.value,
                                    )
                                }
                                className="mt-1 w-full rounded-xl border border-border-subtle px-3 py-2 text-xs outline-none focus:border-navy"
                            />
                        </div>
                        <div>
                            <label className="font-semibold text-text-primary">
                                Username Shopee
                            </label>
                            <input
                                value={form.data.shopee_username}
                                onChange={(e) =>
                                    form.setData(
                                        "shopee_username",
                                        e.target.value,
                                    )
                                }
                                className="mt-1 w-full rounded-xl border border-border-subtle px-3 py-2 text-xs outline-none focus:border-navy"
                            />
                        </div>
                    </div>

                    <div
                        onDragOver={(e) => {
                            if (
                                Array.from(e.dataTransfer.types).includes(
                                    "Files",
                                )
                            ) {
                                e.preventDefault();
                                setDragOver(true);
                            }
                        }}
                        onDragLeave={(e) => {
                            if (
                                !e.currentTarget.contains(
                                    e.relatedTarget as Node | null,
                                )
                            ) {
                                setDragOver(false);
                            }
                        }}
                        onDrop={(e) => {
                            if (e.dataTransfer.files.length > 0) {
                                e.preventDefault();
                                setDragOver(false);
                                addShots(Array.from(e.dataTransfer.files));
                            }
                        }}
                        onPaste={(e) => {
                            const pasted = Array.from(e.clipboardData.files);
                            if (pasted.length > 0) {
                                e.preventDefault();
                                addShots(pasted);
                            }
                        }}
                        className={`rounded-xl border p-3 transition-colors ${
                            dragOver
                                ? "border-dashed border-navy bg-indigo-50/60"
                                : "border-border-subtle bg-surface-muted/30"
                        }`}
                    >
                        <div className="flex items-center justify-between gap-2">
                            <label className="font-semibold text-text-primary">
                                SS Profil TikTok
                            </label>
                            <span className="text-[11px] text-text-muted tabular-nums">
                                {keptShots.length +
                                    form.data.screenshots.length}{" "}
                                dari {MAX_AFFILIATE_SCREENSHOTS}
                            </span>
                        </div>
                        <p className="mt-0.5 text-[11px] text-text-muted">
                            Foto layar halaman profil TikTok affiliate: foto
                            profil, username, followers, dan likes. SS yang
                            diunggah pendaftar lewat formulir juga muncul di
                            sini. Bisa pilih, tarik, atau tempel gambar.
                        </p>

                        {(keptShots.length > 0 ||
                            form.data.screenshots.length > 0) && (
                            <div className="mt-2.5 grid grid-cols-3 gap-2 sm:grid-cols-4">
                                {keptShots.map((shot) => (
                                    <div
                                        key={shot.id}
                                        className="group relative aspect-[3/4] overflow-hidden rounded-lg border border-border-subtle bg-surface"
                                    >
                                        <a
                                            href={shot.url}
                                            target="_blank"
                                            rel="noreferrer"
                                            title={shot.name}
                                        >
                                            <img
                                                src={shot.url}
                                                alt={`SS profil TikTok ${submission.full_name}`}
                                                loading="lazy"
                                                className="h-full w-full object-cover"
                                            />
                                        </a>
                                        <button
                                            type="button"
                                            onClick={() =>
                                                form.setData(
                                                    "remove_screenshots",
                                                    [
                                                        ...form.data
                                                            .remove_screenshots,
                                                        shot.id,
                                                    ],
                                                )
                                            }
                                            aria-label={`Hapus ${shot.name}`}
                                            className="absolute right-1 top-1 rounded-full bg-slate-950/70 p-1 text-white hover:bg-rose-600"
                                        >
                                            <X className="h-3 w-3" />
                                        </button>
                                        {shot.uploaded_by && (
                                            <span className="absolute inset-x-0 bottom-0 truncate bg-slate-950/60 px-1.5 py-0.5 text-[9px] text-white">
                                                {shot.uploaded_by}
                                            </span>
                                        )}
                                    </div>
                                ))}
                                {form.data.screenshots.map((file, i) => (
                                    <div
                                        key={`${file.name}-${file.size}-${i}`}
                                        className="relative aspect-[3/4] overflow-hidden rounded-lg border-2 border-navy/40 bg-surface"
                                    >
                                        <img
                                            src={previews[i]}
                                            alt={file.name}
                                            className="h-full w-full object-cover"
                                        />
                                        <button
                                            type="button"
                                            onClick={() =>
                                                form.setData(
                                                    "screenshots",
                                                    form.data.screenshots.filter(
                                                        (_, j) => j !== i,
                                                    ),
                                                )
                                            }
                                            aria-label={`Batal tambah ${file.name}`}
                                            className="absolute right-1 top-1 rounded-full bg-slate-950/70 p-1 text-white hover:bg-rose-600"
                                        >
                                            <X className="h-3 w-3" />
                                        </button>
                                        <span className="absolute inset-x-0 bottom-0 bg-navy/85 px-1.5 py-0.5 text-[9px] font-semibold text-white">
                                            Baru
                                        </span>
                                    </div>
                                ))}
                            </div>
                        )}

                        {form.data.remove_screenshots.length > 0 && (
                            <p className="mt-2 text-[11px] text-amber-800">
                                {form.data.remove_screenshots.length} SS akan
                                dihapus saat disimpan.{" "}
                                <button
                                    type="button"
                                    onClick={() =>
                                        form.setData("remove_screenshots", [])
                                    }
                                    className="font-semibold underline"
                                >
                                    Batalkan
                                </button>
                            </p>
                        )}

                        <input
                            ref={shotInputRef}
                            type="file"
                            accept="image/*,.heic,.heif"
                            multiple
                            onChange={(e) => {
                                addShots(Array.from(e.target.files ?? []));
                                e.target.value = "";
                            }}
                            className="hidden"
                        />
                        {shotRoom > 0 && (
                            <button
                                type="button"
                                onClick={() => shotInputRef.current?.click()}
                                className="mt-2.5 flex w-full items-center justify-center gap-1.5 rounded-lg border border-dashed border-border-subtle bg-surface px-3 py-2.5 text-xs font-semibold text-navy hover:border-navy"
                            >
                                <ImagePlus className="h-4 w-4" />
                                {keptShots.length +
                                    form.data.screenshots.length >
                                0
                                    ? "Tambah SS lagi"
                                    : "Pilih SS profil TikTok"}
                            </button>
                        )}
                        {(shotNotice || shotError) && (
                            <p className="mt-1.5 text-[11px] text-rose-600">
                                {shotNotice || shotError}
                            </p>
                        )}
                    </div>

                    <div>
                        <label className="font-semibold text-text-primary">
                            Catatan Tim Internal
                        </label>
                        <textarea
                            rows={3}
                            value={form.data.internal_notes}
                            onChange={(e) =>
                                form.setData("internal_notes", e.target.value)
                            }
                            placeholder="Catatan bahan konten, performa, atau reward affiliate..."
                            className="mt-1 w-full rounded-xl border border-border-subtle px-3 py-2 text-xs outline-none focus:border-navy"
                        />
                    </div>

                    <div className="flex justify-end gap-2 border-t border-border-subtle pt-3">
                        <button
                            type="button"
                            onClick={onClose}
                            className={btn.secondary}
                        >
                            Batal
                        </button>
                        <button
                            type="submit"
                            disabled={form.processing}
                            className={btn.primary}
                        >
                            <Save />
                            {form.processing
                                ? form.progress
                                    ? `Mengunggah ${Math.round(form.progress.percentage ?? 0)}%`
                                    : "Menyimpan..."
                                : "Simpan Perubahan"}
                        </button>
                    </div>
                </form>
            </div>
        </div>
    );
}
