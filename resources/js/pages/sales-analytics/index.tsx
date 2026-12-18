import { Head, Link, router } from "@inertiajs/react";
import {
    CalendarRange,
    AlertTriangle,
    ArrowDownRight,
    ArrowUpRight,
    CheckCircle2,
    ClipboardCheck,
    ExternalLink,
    FileSpreadsheet,
    Info,
    Pencil,
    Radio,
    RefreshCw,
    Search,
    Trash2,
    Video,
} from "lucide-react";
import { useEffect, useMemo, useState } from "react";
import {
    confirmDelete,
    ContentPostModal,
    CreateTaskModal,
    ImportModal,
    LiveSessionModal,
} from "@/components/sales-analytics-forms";
import type {
    ContentPostRow,
    LiveSessionRow,
    PillarOption,
    SkuOption,
} from "@/components/sales-analytics-forms";
import { btn, PageHeader, SectionCard, Segmented, Tabs } from "@/components/ui";
import {
    channelColorHex,
    formatGrowth,
    formatRupiah,
    formatRupiahCompact,
} from "@/lib/format";

type ChannelCode = "web_junso" | "shopee" | "tiktok" | "offline_event";

type ProductRow = {
    id: number;
    sku: string;
    name: string;
    is_bundle: boolean;
    is_active: boolean;
    units: number;
    via_bundle: number;
    total_out: number;
    prev_total_out: number;
    growth: number | null;
    channels: Record<ChannelCode, number>;
    orders: number;
    units_live: number;
    units_content: number;
    stock: number;
    safety_buffer: number;
    daily_rate: number;
    days_left: number | null;
    cost_missing: boolean;
    revenue: number | null;
    gross_profit: number | null;
    margin_pct: number | null;
};

type TrendRow = {
    date: string;
    label: string;
    web_junso: number;
    shopee: number;
    tiktok: number;
    offline_event: number;
    total: number;
};

type Insight = {
    tone: "positive" | "warning" | "danger" | "info";
    area: "produk" | "stok" | "live" | "konten";
    title: string;
    detail: string;
};

type LiveSlot = {
    slot: string;
    sessions: number;
    minutes: number;
    units: number;
    orders: number;
    avg_viewers: number;
    units_per_hour: number;
    gmv_per_hour: number | null;
};

type LiveHost = {
    host_name: string;
    sessions: number;
    minutes: number;
    units: number;
    orders: number;
    units_per_hour: number;
    conversion: number;
    avg_viewers: number;
    gmv: number | null;
    roas: number | null;
};

type PillarRow = {
    pillar: string;
    label: string;
    posts: number;
    views: number;
    orders: number;
    units: number;
    ctr: number;
    orders_per_1k_views: number;
};

type Props = {
    range: {
        start: string;
        end: string;
        days: number;
        prev_start: string;
        prev_end: string;
    };
    summary: {
        total_units: number;
        prev_units: number;
        units_growth: number | null;
        orders_count: number;
        prev_orders_count: number;
        orders_growth: number | null;
        products_sold: number;
        avg_units_per_day: number;
        channel_units: Record<ChannelCode, number>;
        revenue: number | null;
        prev_revenue: number | null;
        revenue_growth: number | null;
        gross_profit: number | null;
        item_revenue: number | null;
        cost_missing_count: number | null;
        unmapped_units: number;
    };
    products: ProductRow[];
    trend: TrendRow[];
    unmapped: Array<{
        sku: string;
        product_name: string;
        channel_code: ChannelCode;
        units: number;
    }>;
    slowMovers: ProductRow[];
    live: {
        summary: {
            sessions: number;
            minutes: number;
            units: number;
            orders: number;
            buyers: number;
            views_total: number;
            unique_viewers: number;
            viewers: number;
            peak_viewers: number;
            new_followers: number;
            likes: number;
            comments: number;
            shares: number;
            clicks: number;
            units_per_hour: number;
            conversion: number;
            gmv: number | null;
            gpm: number | null;
            ad_spend: number | null;
            roas: number | null;
        };
        sessions: LiveSessionRow[];
        slots: LiveSlot[];
        hosts: LiveHost[];
    };
    content: {
        summary: {
            posts: number;
            views: number;
            clicks: number;
            orders: number;
            units: number;
            ctr: number;
            conversion: number;
            gmv: number | null;
            ad_spend: number | null;
            roas: number | null;
        };
        posts: ContentPostRow[];
        pillars: PillarRow[];
    };
    insights: Insight[];
    realtimeStatus?: {
        web_connected?: boolean;
        web_source_url?: string;
        web_last_synced_at?: string | null;
        tiktok_connected: boolean;
        tiktok_mode: string;
        tiktok_last_synced_at: string | null;
        auto_sync_analytics: boolean;
        tiktok_content_connected?: boolean;
        tiktok_content_synced_at?: string | null;
        shopee_connected?: boolean;
        shopee_last_synced_at?: string | null;
        shopee_live_connected?: boolean;
        shopee_video_connected?: boolean;
        server_time: string;
    };
    filters: { period: string; from: string; to: string; tab: Tab };
    canViewFinancials: boolean;
    canCreateTask: boolean;
    skuOptions: SkuOption[];
    pillars: PillarOption[];
    assignees: Array<{ id: number; name: string }>;
    feeRatePct: number | null;
};

type Tab = "produk" | "live" | "konten" | "evaluasi";

const CHANNELS: Array<{ code: ChannelCode; label: string }> = [
    { code: "web_junso", label: "Web junso.id" },
    { code: "shopee", label: "Shopee" },
    { code: "tiktok", label: "TikTok Shop" },
    { code: "offline_event", label: "Event Offline" },
];

const PERIODS = [
    { key: "7d", label: "7 hari" },
    { key: "30d", label: "30 hari" },
    { key: "month", label: "Bulan ini" },
    { key: "90d", label: "90 hari" },
    { key: "all", label: "Semua" },
];

const nf = (n: number | null | undefined) =>
    Number(n ?? 0).toLocaleString("id-ID");

const fmtDate = (iso: string) =>
    `${new Date(iso).toLocaleString("id-ID", {
        timeZone: "Asia/Jakarta",
        day: "2-digit",
        month: "short",
        year: "numeric",
        hour: "2-digit",
        minute: "2-digit",
    })} WIB`;

const fmtDay = (ymd: string) =>
    new Date(`${ymd}T00:00:00`).toLocaleDateString("id-ID", {
        day: "numeric",
        month: "short",
        year: "numeric",
    });

const fmtMinutes = (m: number) =>
    m >= 60 ? `${Math.floor(m / 60)} j ${m % 60} m` : `${m} m`;

export default function SalesAnalyticsIndex(props: Props) {
    const {
        range,
        summary,
        products,
        trend,
        unmapped,
        slowMovers,
        live,
        content,
        insights,
        realtimeStatus,
        filters,
        canViewFinancials,
        canCreateTask,
        skuOptions,
        pillars,
        assignees,
        feeRatePct,
    } = props;

    const [tab, setTab] = useState<Tab>(filters.tab);
    const [customFrom, setCustomFrom] = useState(filters.from);
    const [customTo, setCustomTo] = useState(filters.to);
    const [liveModal, setLiveModal] = useState<LiveSessionRow | "new" | null>(
        null,
    );
    const [contentModal, setContentModal] = useState<
        ContentPostRow | "new" | null
    >(null);
    const [importOpen, setImportOpen] = useState(false);
    const [autoRefresh, setAutoRefresh] = useState(true);
    const [syncingRealtime, setSyncingRealtime] = useState(false);
    const [taskDraft, setTaskDraft] = useState<{
        title: string;
        description: string;
        area: string;
    } | null>(null);

    // Auto-refresh data real-time tiap 30 detik (saat tab aktif dan tidak ada modal terbuka).
    useEffect(() => {
        if (!autoRefresh || typeof window === "undefined") {
            return;
        }

        const timer = window.setInterval(() => {
            if (
                document.visibilityState !== "visible" ||
                liveModal !== null ||
                contentModal !== null ||
                importOpen ||
                taskDraft !== null
            ) {
                return;
            }
            router.reload({
                only: [
                    "summary",
                    "products",
                    "trend",
                    "unmapped",
                    "slowMovers",
                    "live",
                    "content",
                    "insights",
                    "realtimeStatus",
                ],
            });
        }, 30_000);

        return () => window.clearInterval(timer);
    }, [autoRefresh, liveModal, contentModal, importOpen, taskDraft]);

    const handleSyncRealtime = () => {
        router.post(
            "/sales-analytics/sync-live",
            {},
            {
                preserveScroll: true,
                onStart: () => setSyncingRealtime(true),
                onFinish: () => setSyncingRealtime(false),
            },
        );
    };

    const go = (params: Record<string, string>) =>
        router.get(
            "/sales-analytics",
            { period: filters.period, tab, ...params },
            { preserveState: true, preserveScroll: true },
        );

    const switchTab = (t: Tab) => {
        setTab(t);
        window.history.replaceState(
            null,
            "",
            `/sales-analytics?period=${filters.period}${filters.period === "custom" ? `&from=${filters.from}&to=${filters.to}` : ""}&tab=${t}`,
        );
    };

    return (
        <>
            <Head title="Analisis Penjualan" />

            <div className="space-y-3.5 pb-16">
                <PageHeader
                    title="Analisis Penjualan"
                    description={
                        canViewFinancials
                            ? "Pcs terjual per produk dan kanal, omzet, laba, proyeksi stok, serta performa Live dan konten dalam satu tempat."
                            : "Pcs terjual per produk dan kanal, proyeksi stok, serta performa Live dan konten. Nilai rupiah hanya terlihat oleh Owner."
                    }
                    actions={
                        <>
                            <button
                                type="button"
                                disabled={syncingRealtime}
                                onClick={handleSyncRealtime}
                                className={btn.primary}
                            >
                                <RefreshCw
                                    className={
                                        syncingRealtime ? "animate-spin" : ""
                                    }
                                />
                                {syncingRealtime
                                    ? "Menyinkronkan…"
                                    : "Sinkron Real-Time"}
                            </button>
                            <button
                                type="button"
                                onClick={() => setLiveModal("new")}
                                className={btn.secondary}
                            >
                                <Radio />
                                Catat Live
                            </button>
                            <button
                                type="button"
                                onClick={() => setContentModal("new")}
                                className={btn.secondary}
                            >
                                <Video />
                                Catat konten
                            </button>
                            <button
                                type="button"
                                onClick={() => setImportOpen(true)}
                                className={btn.secondary}
                            >
                                <FileSpreadsheet />
                                Impor Excel
                            </button>
                        </>
                    }
                />

                {realtimeStatus && (
                    <div
                        className={`flex flex-wrap items-center justify-between gap-2 rounded-xl border px-3.5 py-2 text-xs ${
                            realtimeStatus.tiktok_connected ||
                            realtimeStatus.web_connected ||
                            realtimeStatus.shopee_connected
                                ? "border-emerald-200 bg-emerald-50/70 text-emerald-950"
                                : "border-border-subtle bg-surface text-text-muted"
                        }`}
                    >
                        <div className="flex flex-wrap items-center gap-x-3 gap-y-1">
                            <span className="inline-flex items-center gap-1.5">
                                <span
                                    className={`h-2 w-2 rounded-full ${
                                        realtimeStatus.web_connected
                                            ? "animate-pulse bg-emerald-500"
                                            : "bg-amber-400"
                                    }`}
                                />
                                <span className="font-semibold text-text-primary">
                                    {realtimeStatus.web_connected
                                        ? "Website junso.id Live"
                                        : "Website junso.id belum sinkron"}
                                </span>
                                {realtimeStatus.web_last_synced_at && (
                                    <span className="text-[11px] opacity-80">
                                        ·{" "}
                                        {fmtDate(
                                            realtimeStatus.web_last_synced_at,
                                        )}
                                    </span>
                                )}
                            </span>
                            <span className="hidden text-emerald-300 sm:inline">
                                |
                            </span>
                            <span className="inline-flex items-center gap-1.5">
                                <span
                                    className={`h-2 w-2 rounded-full ${
                                        realtimeStatus.tiktok_connected
                                            ? "animate-pulse bg-emerald-500"
                                            : "bg-amber-400"
                                    }`}
                                />
                                <span className="font-semibold text-text-primary">
                                    {realtimeStatus.tiktok_connected
                                        ? "TikTok Shop API Live"
                                        : "TikTok Shop API belum terhubung"}
                                </span>
                                {realtimeStatus.tiktok_last_synced_at && (
                                    <span className="text-[11px] opacity-80">
                                        ·{" "}
                                        {fmtDate(
                                            realtimeStatus.tiktok_last_synced_at,
                                        )}
                                    </span>
                                )}
                            </span>
                            <span className="hidden text-emerald-300 sm:inline">
                                |
                            </span>
                            <span className="inline-flex items-center gap-1.5">
                                <span
                                    className={`h-2 w-2 rounded-full ${
                                        realtimeStatus.tiktok_content_connected
                                            ? "bg-emerald-500"
                                            : "bg-slate-300"
                                    }`}
                                />
                                <span className="font-semibold text-text-primary">
                                    {realtimeStatus.tiktok_content_connected
                                        ? "TikTok Organik Aktif"
                                        : "TikTok Organik belum aktif"}
                                </span>
                            </span>
                            <span className="hidden text-emerald-300 sm:inline">
                                |
                            </span>
                            <span className="inline-flex items-center gap-1.5">
                                <span
                                    className={`h-2 w-2 rounded-full ${
                                        realtimeStatus.shopee_connected
                                            ? "animate-pulse bg-emerald-500"
                                            : "bg-slate-300"
                                    }`}
                                />
                                <span className="font-semibold text-text-primary">
                                    {realtimeStatus.shopee_connected
                                        ? "Shopee API Live"
                                        : "Shopee belum terhubung"}
                                </span>
                                {realtimeStatus.shopee_last_synced_at &&
                                    realtimeStatus.shopee_connected && (
                                        <span className="text-[11px] opacity-80">
                                            ·{" "}
                                            {fmtDate(
                                                realtimeStatus.shopee_last_synced_at,
                                            )}
                                        </span>
                                    )}
                            </span>
                        </div>
                        <label className="inline-flex cursor-pointer items-center gap-1.5 text-[11px] font-medium text-text-primary">
                            <input
                                type="checkbox"
                                checked={autoRefresh}
                                onChange={(e) =>
                                    setAutoRefresh(e.target.checked)
                                }
                                className="accent-navy"
                            />
                            Auto-refresh layar 30 dtk
                        </label>
                    </div>
                )}

                {/* Periode: preset + rentang tanggal sendiri */}
                <div className="flex flex-col gap-2 sm:flex-row sm:flex-wrap sm:items-center">
                    <Segmented
                        label="Periode"
                        value={
                            filters.period === "custom"
                                ? ("" as string)
                                : filters.period
                        }
                        onChange={(key) => go({ period: key })}
                        options={PERIODS}
                        stretch
                    />
                    <div
                        className={`flex flex-wrap items-center gap-1 rounded-lg border bg-surface p-1 shadow-xs sm:h-9 sm:flex-nowrap sm:py-0 sm:pr-0.5 sm:pl-2 ${
                            filters.period === "custom"
                                ? "border-navy ring-1 ring-navy"
                                : "border-border-subtle"
                        }`}
                    >
                        <CalendarRange className="hidden h-4 w-4 shrink-0 text-text-muted sm:block" />
                        <input
                            type="date"
                            value={customFrom}
                            onChange={(e) => setCustomFrom(e.target.value)}
                            className="h-8 min-w-[7.5rem] flex-1 bg-transparent px-1 text-[13px] text-text-primary outline-none sm:w-[8.5rem] sm:flex-none"
                            aria-label="Dari tanggal"
                        />
                        <span className="text-xs text-text-muted">–</span>
                        <input
                            type="date"
                            value={customTo}
                            onChange={(e) => setCustomTo(e.target.value)}
                            className="h-8 min-w-[7.5rem] flex-1 bg-transparent px-1 text-[13px] text-text-primary outline-none sm:w-[8.5rem] sm:flex-none"
                            aria-label="Sampai tanggal"
                        />
                        <button
                            type="button"
                            onClick={() =>
                                go({
                                    period: "custom",
                                    from: customFrom,
                                    to: customTo,
                                })
                            }
                            className="h-8 w-full shrink-0 rounded-md bg-surface-muted px-2.5 text-xs font-medium text-text-primary hover:bg-border-subtle sm:w-auto"
                        >
                            Terapkan
                        </button>
                    </div>
                </div>

                <Tabs
                    label="Bagian analisis"
                    value={tab}
                    onChange={switchTab}
                    tabs={[
                        { key: "produk", label: "Penjualan produk" },
                        {
                            key: "live",
                            label: "Live",
                            count: live.summary.sessions,
                        },
                        {
                            key: "konten",
                            label: "Konten",
                            count: content.summary.posts,
                        },
                        {
                            key: "evaluasi",
                            label: "Evaluasi",
                            count: insights.length,
                        },
                    ]}
                />

                <p className="text-xs text-text-muted">
                    {fmtDay(range.start)} – {fmtDay(range.end)} ({range.days}{" "}
                    hari), dibanding {fmtDay(range.prev_start)} –{" "}
                    {fmtDay(range.prev_end)}. Hanya pesanan lunas yang dihitung.
                </p>

                {tab === "produk" && (
                    <ProductTab
                        summary={summary}
                        products={products}
                        trend={trend}
                        unmapped={unmapped}
                        slowMovers={slowMovers}
                        canViewFinancials={canViewFinancials}
                    />
                )}

                {tab === "live" && (
                    <LiveTab
                        live={live}
                        canViewFinancials={canViewFinancials}
                        feeRatePct={feeRatePct}
                        onEdit={(s) => setLiveModal(s)}
                    />
                )}

                {tab === "konten" && (
                    <ContentTab
                        content={content}
                        canViewFinancials={canViewFinancials}
                        organicConnected={
                            realtimeStatus?.tiktok_content_connected ?? false
                        }
                        onEdit={(p) => setContentModal(p)}
                    />
                )}

                {tab === "evaluasi" && (
                    <InsightsTab
                        insights={insights}
                        canCreateTask={canCreateTask}
                        onCreateTask={(i) =>
                            setTaskDraft({
                                title: i.title,
                                description: i.detail,
                                area: i.area,
                            })
                        }
                    />
                )}
            </div>

            {liveModal !== null && (
                <LiveSessionModal
                    session={liveModal === "new" ? null : liveModal}
                    skuOptions={skuOptions}
                    canViewFinancials={canViewFinancials}
                    onClose={() => setLiveModal(null)}
                />
            )}
            {contentModal !== null && (
                <ContentPostModal
                    post={contentModal === "new" ? null : contentModal}
                    skuOptions={skuOptions}
                    pillars={pillars}
                    canViewFinancials={canViewFinancials}
                    onClose={() => setContentModal(null)}
                />
            )}
            {importOpen && (
                <ImportModal
                    canViewFinancials={canViewFinancials}
                    onClose={() => setImportOpen(false)}
                />
            )}
            {taskDraft !== null && (
                <CreateTaskModal
                    initial={taskDraft}
                    assignees={assignees}
                    onClose={() => setTaskDraft(null)}
                />
            )}
        </>
    );
}

/* ------------------------------------------------------------------ */
/* Komponen umum                                                        */
/* ------------------------------------------------------------------ */

function KpiGrid({ children }: { children: React.ReactNode }) {
    return (
        <div className="grid grid-cols-2 gap-px overflow-hidden rounded-2xl border border-border-subtle bg-border-subtle shadow-xs lg:grid-cols-4">
            {children}
        </div>
    );
}

function Kpi({
    label,
    value,
    hint,
    growth,
}: {
    label: string;
    value: string;
    hint?: string;
    growth?: number | null;
}) {
    return (
        <div className="bg-surface p-4">
            <p className="text-[13px] text-text-muted">{label}</p>
            <div className="mt-1 flex flex-wrap items-baseline gap-x-2">
                <p className="text-lg font-semibold tracking-tight text-text-primary tabular-nums sm:text-xl">
                    {value}
                </p>
                {/* "baru" hanya bermakna bila periode ini memang ada isinya */}
                {growth !== undefined &&
                    !(growth === null && /^(Rps?)?0(s|$)/.test(value)) && (
                        <Growth value={growth} />
                    )}
            </div>
            {hint && (
                <p className="mt-0.5 truncate text-[11px] text-text-muted">
                    {hint}
                </p>
            )}
        </div>
    );
}

function Growth({ value }: { value: number | null }) {
    if (value === null) {
        return <span className="text-[11px] text-text-muted">baru</span>;
    }
    const up = value >= 0;
    const Icon = up ? ArrowUpRight : ArrowDownRight;
    return (
        <span
            className={`inline-flex items-center gap-0.5 text-xs font-medium tabular-nums ${
                up ? "text-emerald-700" : "text-danger"
            }`}
        >
            <Icon className="h-3.5 w-3.5" />
            {formatGrowth(value).replace("+", "")}
        </span>
    );
}

function Empty({ children }: { children: React.ReactNode }) {
    return (
        <div className="rounded-xl border border-dashed border-border-subtle bg-surface-muted/40 px-4 py-8 text-center text-xs text-text-muted">
            {children}
        </div>
    );
}

function RowActions({
    canEdit,
    onEdit,
    deleteUrl,
    label,
}: {
    canEdit: boolean;
    onEdit: () => void;
    deleteUrl: string;
    label: string;
}) {
    if (!canEdit) {
        return null;
    }
    return (
        <div className="flex gap-1">
            <button
                type="button"
                onClick={onEdit}
                className="rounded-lg p-1.5 text-text-muted hover:bg-surface-muted hover:text-navy"
                aria-label={`Ubah ${label}`}
            >
                <Pencil className="h-3.5 w-3.5" />
            </button>
            <button
                type="button"
                onClick={() => confirmDelete(deleteUrl, label)}
                className="rounded-lg p-1.5 text-text-muted hover:bg-red-50 hover:text-danger"
                aria-label={`Hapus ${label}`}
            >
                <Trash2 className="h-3.5 w-3.5" />
            </button>
        </div>
    );
}

function DaysLeftBadge({ days }: { days: number | null; rate?: number }) {
    if (days === null) {
        return <span className="text-text-muted">—</span>;
    }
    const cls =
        days <= 7
            ? "bg-red-50 text-danger border-red-200"
            : days <= 30
              ? "bg-amber-50 text-amber-800 border-amber-200"
              : "bg-emerald-50 text-emerald-800 border-emerald-200";
    return (
        <span
            className={`inline-flex rounded-md border px-1.5 py-0.5 text-[11px] font-semibold tabular-nums ${cls}`}
        >
            {days > 365 ? "> 1 thn" : `${nf(days)} hr`}
        </span>
    );
}

/* ------------------------------------------------------------------ */
/* Tab Penjualan Produk                                                 */
/* ------------------------------------------------------------------ */

function ProductTab({
    summary,
    products,
    trend,
    unmapped,
    slowMovers,
    canViewFinancials,
}: {
    summary: Props["summary"];
    products: ProductRow[];
    trend: TrendRow[];
    unmapped: Props["unmapped"];
    slowMovers: ProductRow[];
    canViewFinancials: boolean;
}) {
    const [search, setSearch] = useState("");
    const [onlySold, setOnlySold] = useState(false);

    const rows = useMemo(() => {
        const q = search.trim().toLowerCase();
        return products.filter(
            (p) =>
                (!onlySold || p.total_out > 0) &&
                (q === "" ||
                    p.sku.toLowerCase().includes(q) ||
                    p.name.toLowerCase().includes(q)),
        );
    }, [products, search, onlySold]);

    const channelTotal = Math.max(
        1,
        CHANNELS.reduce((s, c) => s + (summary.channel_units[c.code] ?? 0), 0),
    );

    return (
        <div className="space-y-3.5">
            <KpiGrid>
                <Kpi
                    label="Total pcs terjual"
                    value={`${nf(summary.total_units)} pcs`}
                    growth={summary.units_growth}
                    hint={`Sebelumnya ${nf(summary.prev_units)} pcs`}
                />
                <Kpi
                    label="Pesanan lunas"
                    value={nf(summary.orders_count)}
                    growth={summary.orders_growth}
                    hint={`Sebelumnya ${nf(summary.prev_orders_count)}`}
                />
                <Kpi
                    label="Produk terjual"
                    value={`${nf(summary.products_sold)} produk`}
                    hint={`Rata-rata ${summary.avg_units_per_day.toLocaleString("id-ID")} pcs/hari`}
                />
                {canViewFinancials ? (
                    <Kpi
                        label="Omzet pesanan"
                        value={formatRupiahCompact(summary.revenue)}
                        growth={summary.revenue_growth}
                        hint={
                            summary.cost_missing_count
                                ? `Laba kotor produk: HPP ${summary.cost_missing_count} produk belum diisi`
                                : `Laba kotor produk ${formatRupiahCompact(summary.gross_profit)}`
                        }
                    />
                ) : (
                    <Kpi
                        label="Belum tertaut SKU"
                        value={`${nf(summary.unmapped_units)} pcs`}
                        hint="Item marketplace tanpa SKU gudang"
                    />
                )}
            </KpiGrid>

            <div className="grid grid-cols-1 gap-3.5 lg:grid-cols-3">
                <SectionCard
                    title="Tren pcs terjual per hari"
                    subtitle="Ditumpuk per kanal penjualan"
                    className="lg:col-span-2"
                >
                    <TrendBars rows={trend} />
                </SectionCard>

                <SectionCard
                    title="Pcs per kanal"
                    subtitle="Porsi penjualan periode ini"
                >
                    <div className="space-y-3">
                        {CHANNELS.map((c) => {
                            const v = summary.channel_units[c.code] ?? 0;
                            const pct = Math.round((v / channelTotal) * 100);
                            return (
                                <div key={c.code}>
                                    <div className="mb-1 flex items-center justify-between text-xs">
                                        <span className="font-medium text-text-primary">
                                            {c.label}
                                        </span>
                                        <span className="text-text-muted tabular-nums">
                                            {nf(v)} pcs ·{" "}
                                            {summary.total_units > 0 ? pct : 0}%
                                        </span>
                                    </div>
                                    <div className="h-2 overflow-hidden rounded-full bg-surface-muted">
                                        <div
                                            className="h-full rounded-full"
                                            style={{
                                                width: `${summary.total_units > 0 ? pct : 0}%`,
                                                backgroundColor:
                                                    channelColorHex(c.code),
                                            }}
                                        />
                                    </div>
                                </div>
                            );
                        })}
                    </div>
                </SectionCard>
            </div>

            <SectionCard
                title="Penjualan per produk"
                subtitle="Pcs per kanal, dibandingkan periode sebelumnya. Penjualan paket ikut dihitung ke produk isinya."
                action={
                    <div className="flex flex-wrap items-center gap-2">
                        <label className="flex items-center gap-1.5 text-xs text-text-muted">
                            <input
                                type="checkbox"
                                checked={onlySold}
                                onChange={(e) => setOnlySold(e.target.checked)}
                            />
                            Hanya yang terjual
                        </label>
                        <div className="relative">
                            <Search className="pointer-events-none absolute top-1/2 left-2.5 h-3.5 w-3.5 -translate-y-1/2 text-text-muted" />
                            <input
                                value={search}
                                onChange={(e) => setSearch(e.target.value)}
                                placeholder="Cari SKU / produk"
                                className="w-44 rounded-xl border border-border-subtle py-1.5 pr-3 pl-8 text-xs outline-none focus:border-navy"
                            />
                        </div>
                    </div>
                }
            >
                {rows.length === 0 ? (
                    <Empty>Tidak ada produk yang cocok.</Empty>
                ) : (
                    <>
                        {/* Desktop */}
                        <div className="hidden overflow-x-auto md:block">
                            <table className="w-full min-w-[860px] text-xs">
                                <thead>
                                    <tr className="border-b border-border-subtle text-left text-[11px] text-text-muted">
                                        <th className="py-2 pr-3 font-semibold">
                                            Produk
                                        </th>
                                        {CHANNELS.map((c) => (
                                            <th
                                                key={c.code}
                                                className="px-2 py-2 text-right font-semibold"
                                            >
                                                {c.code === "web_junso"
                                                    ? "Web"
                                                    : c.code === "offline_event"
                                                      ? "Event"
                                                      : c.label}
                                            </th>
                                        ))}
                                        <th className="px-2 py-2 text-right font-semibold">
                                            Total pcs
                                        </th>
                                        <th className="px-2 py-2 text-right font-semibold">
                                            vs lalu
                                        </th>
                                        <th className="px-2 py-2 text-right font-semibold">
                                            Live / Konten
                                        </th>
                                        <th className="px-2 py-2 text-right font-semibold">
                                            Stok
                                        </th>
                                        <th className="px-2 py-2 text-right font-semibold">
                                            Habis dlm
                                        </th>
                                        {canViewFinancials && (
                                            <>
                                                <th className="px-2 py-2 text-right font-semibold">
                                                    Penjualan
                                                </th>
                                                <th className="py-2 pl-2 text-right font-semibold">
                                                    Laba kotor
                                                </th>
                                            </>
                                        )}
                                    </tr>
                                </thead>
                                <tbody>
                                    {rows.map((p) => (
                                        <tr
                                            key={p.id}
                                            className="border-b border-border-subtle/70 last:border-0 hover:bg-surface-muted/40"
                                        >
                                            <td className="py-2.5 pr-3">
                                                <p className="max-w-[260px] truncate font-semibold text-text-primary">
                                                    {p.name}
                                                </p>
                                                <p className="text-[11px] text-text-muted">
                                                    {p.sku}
                                                    {p.is_bundle && (
                                                        <span className="ml-1.5 rounded bg-indigo-50 px-1 text-[11px] font-semibold text-navy">
                                                            Paket
                                                        </span>
                                                    )}
                                                </p>
                                            </td>
                                            {CHANNELS.map((c) => (
                                                <td
                                                    key={c.code}
                                                    className="px-2 py-2.5 text-right tabular-nums text-text-primary"
                                                >
                                                    {p.channels[c.code] > 0 ? (
                                                        nf(p.channels[c.code])
                                                    ) : (
                                                        <span className="text-text-muted">
                                                            0
                                                        </span>
                                                    )}
                                                </td>
                                            ))}
                                            <td className="px-2 py-2.5 text-right tabular-nums">
                                                <span className="font-semibold text-text-primary">
                                                    {nf(p.total_out)}
                                                </span>
                                                {p.via_bundle > 0 && (
                                                    <p className="text-[11px] text-text-muted">
                                                        +{nf(p.via_bundle)} dari
                                                        paket
                                                    </p>
                                                )}
                                            </td>
                                            <td className="px-2 py-2.5 text-right">
                                                {p.total_out === 0 &&
                                                p.prev_total_out === 0 ? (
                                                    <span className="text-text-muted">
                                                        —
                                                    </span>
                                                ) : (
                                                    <Growth value={p.growth} />
                                                )}
                                            </td>
                                            <td className="px-2 py-2.5 text-right tabular-nums text-text-muted">
                                                {p.units_live || p.units_content
                                                    ? `${nf(p.units_live)} / ${nf(p.units_content)}`
                                                    : "—"}
                                            </td>
                                            <td className="px-2 py-2.5 text-right tabular-nums text-text-primary">
                                                {nf(p.stock)}
                                            </td>
                                            <td className="px-2 py-2.5 text-right">
                                                <DaysLeftBadge
                                                    days={p.days_left}
                                                    rate={p.daily_rate}
                                                />
                                            </td>
                                            {canViewFinancials && (
                                                <>
                                                    <td className="px-2 py-2.5 text-right tabular-nums text-text-primary">
                                                        {p.revenue
                                                            ? formatRupiahCompact(
                                                                  p.revenue,
                                                              )
                                                            : "—"}
                                                    </td>
                                                    <td className="py-2.5 pl-2 text-right tabular-nums">
                                                        {p.cost_missing &&
                                                        p.units > 0 ? (
                                                            <span className="text-[11px] text-amber-700">
                                                                HPP belum diisi
                                                            </span>
                                                        ) : p.gross_profit !==
                                                              null &&
                                                          p.units > 0 ? (
                                                            <>
                                                                <span className="text-text-primary">
                                                                    {formatRupiahCompact(
                                                                        p.gross_profit,
                                                                    )}
                                                                </span>
                                                                {p.margin_pct !==
                                                                    null && (
                                                                    <p className="text-[11px] text-text-muted">
                                                                        {
                                                                            p.margin_pct
                                                                        }
                                                                        %
                                                                    </p>
                                                                )}
                                                            </>
                                                        ) : (
                                                            "—"
                                                        )}
                                                    </td>
                                                </>
                                            )}
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>

                        {/* Mobile */}
                        <div className="space-y-2 md:hidden">
                            {rows.map((p) => (
                                <div
                                    key={p.id}
                                    className="rounded-xl border border-border-subtle p-3 text-xs"
                                >
                                    <div className="flex items-start justify-between gap-2">
                                        <div className="min-w-0">
                                            <p className="truncate font-semibold text-text-primary">
                                                {p.name}
                                            </p>
                                            <p className="text-[11px] text-text-muted">
                                                {p.sku}
                                                {p.is_bundle ? " · Paket" : ""}
                                            </p>
                                        </div>
                                        <div className="text-right">
                                            <p className="font-semibold text-text-primary tabular-nums">
                                                {nf(p.total_out)} pcs
                                            </p>
                                            {(p.total_out > 0 ||
                                                p.prev_total_out > 0) && (
                                                <Growth value={p.growth} />
                                            )}
                                        </div>
                                    </div>
                                    <div className="mt-2 grid grid-cols-2 gap-1.5 text-center sm:grid-cols-4">
                                        {CHANNELS.map((c) => (
                                            <div
                                                key={c.code}
                                                className="rounded-lg bg-surface-muted/60 py-1"
                                            >
                                                <p className="text-[11px] text-text-muted">
                                                    {c.code === "web_junso"
                                                        ? "Web"
                                                        : c.code ===
                                                            "offline_event"
                                                          ? "Event"
                                                          : c.label}
                                                </p>
                                                <p className="font-semibold tabular-nums">
                                                    {nf(p.channels[c.code])}
                                                </p>
                                            </div>
                                        ))}
                                    </div>
                                    <div className="mt-2 flex items-center justify-between text-[11px] text-text-muted">
                                        <span>Stok {nf(p.stock)}</span>
                                        <span className="flex items-center gap-1">
                                            Habis dlm{" "}
                                            <DaysLeftBadge
                                                days={p.days_left}
                                                rate={p.daily_rate}
                                            />
                                        </span>
                                    </div>
                                    {canViewFinancials && p.units > 0 && (
                                        <p className="mt-1.5 text-[11px] text-text-muted">
                                            Penjualan {formatRupiah(p.revenue)}{" "}
                                            ·{" "}
                                            {p.cost_missing
                                                ? "HPP belum diisi"
                                                : `laba ${formatRupiahCompact(p.gross_profit)}`}
                                        </p>
                                    )}
                                </div>
                            ))}
                        </div>
                    </>
                )}
            </SectionCard>

            <div className="grid grid-cols-1 gap-3.5 lg:grid-cols-2">
                <SectionCard
                    title="Belum terjual di periode ini"
                    subtitle="Produk aktif yang punya stok tapi belum keluar"
                >
                    {slowMovers.length === 0 ? (
                        <Empty>
                            Semua produk yang punya stok sudah terjual. Bagus!
                        </Empty>
                    ) : (
                        <ul className="divide-y divide-border-subtle text-xs">
                            {slowMovers.map((p) => (
                                <li
                                    key={p.id}
                                    className="flex items-center justify-between gap-2 py-2"
                                >
                                    <div className="min-w-0">
                                        <p className="truncate font-medium text-text-primary">
                                            {p.name}
                                        </p>
                                        <p className="text-[11px] text-text-muted">
                                            {p.sku}
                                        </p>
                                    </div>
                                    <span className="shrink-0 text-text-muted tabular-nums">
                                        stok {nf(p.stock)}
                                    </span>
                                </li>
                            ))}
                        </ul>
                    )}
                </SectionCard>

                <SectionCard
                    title="Item belum tertaut ke SKU gudang"
                    subtitle="Tidak masuk hitungan per produk sampai ditautkan"
                    action={
                        unmapped.length > 0 ? (
                            <Link
                                href="/orders"
                                className="text-xs font-semibold text-navy hover:underline"
                            >
                                Tautkan di Pesanan
                            </Link>
                        ) : undefined
                    }
                >
                    {unmapped.length === 0 ? (
                        <Empty>
                            Semua item pesanan sudah tertaut ke SKU gudang.
                        </Empty>
                    ) : (
                        <ul className="divide-y divide-border-subtle text-xs">
                            {unmapped.map((u) => (
                                <li
                                    key={`${u.channel_code}-${u.sku}`}
                                    className="flex items-center justify-between gap-2 py-2"
                                >
                                    <div className="min-w-0">
                                        <p className="truncate font-medium text-text-primary">
                                            {u.product_name || u.sku}
                                        </p>
                                        <p className="text-[11px] text-text-muted">
                                            {u.sku || "tanpa SKU"} ·{" "}
                                            {
                                                CHANNELS.find(
                                                    (c) =>
                                                        c.code ===
                                                        u.channel_code,
                                                )?.label
                                            }
                                        </p>
                                    </div>
                                    <span className="shrink-0 font-semibold text-amber-700 tabular-nums">
                                        {nf(u.units)} pcs
                                    </span>
                                </li>
                            ))}
                        </ul>
                    )}
                </SectionCard>
            </div>
        </div>
    );
}

function TrendBars({ rows }: { rows: TrendRow[] }) {
    // Lebih dari 45 hari → dikelompokkan per minggu agar tetap terbaca.
    const data = useMemo(() => {
        if (rows.length <= 45) {
            return rows;
        }
        const out: TrendRow[] = [];
        for (let i = 0; i < rows.length; i += 7) {
            const chunk = rows.slice(i, i + 7);
            out.push({
                date: chunk[0].date,
                label: chunk[0].label,
                web_junso: chunk.reduce((s, r) => s + r.web_junso, 0),
                shopee: chunk.reduce((s, r) => s + r.shopee, 0),
                tiktok: chunk.reduce((s, r) => s + r.tiktok, 0),
                offline_event: chunk.reduce(
                    (s, r) => s + (r.offline_event ?? 0),
                    0,
                ),
                total: chunk.reduce((s, r) => s + r.total, 0),
            });
        }
        return out;
    }, [rows]);

    const max = Math.max(1, ...data.map((r) => r.total));
    const total = data.reduce((s, r) => s + r.total, 0);
    const labelEvery = Math.ceil(data.length / 8);

    if (total === 0) {
        return <Empty>Belum ada pcs terjual pada periode ini.</Empty>;
    }

    return (
        <div>
            <div className="flex h-48 items-end gap-[3px]">
                {data.map((r) => (
                    <div
                        key={r.date}
                        className="group relative flex h-full min-w-0 flex-1 flex-col justify-end"
                        title={`${r.label}: ${r.total} pcs (Web ${r.web_junso}, Shopee ${r.shopee}, TikTok ${r.tiktok}, Event ${r.offline_event ?? 0})`}
                    >
                        <div
                            className="flex w-full flex-col-reverse overflow-hidden rounded-t-[3px] bg-surface-muted"
                            style={{
                                height: `${Math.max(r.total > 0 ? 3 : 1, (r.total / max) * 100)}%`,
                            }}
                        >
                            {CHANNELS.map((c) =>
                                r[c.code] > 0 ? (
                                    <div
                                        key={c.code}
                                        style={{
                                            height: `${(r[c.code] / Math.max(1, r.total)) * 100}%`,
                                            backgroundColor: channelColorHex(
                                                c.code,
                                            ),
                                        }}
                                    />
                                ) : null,
                            )}
                        </div>
                    </div>
                ))}
            </div>
            <div className="mt-1.5 flex gap-[3px]">
                {data.map((r, i) => (
                    <div
                        key={r.date}
                        className="min-w-0 flex-1 text-center text-[10px] whitespace-nowrap text-text-muted sm:text-[11px]"
                    >
                        {i % labelEvery === 0 ? r.label : ""}
                    </div>
                ))}
            </div>
            <div className="mt-3 flex flex-wrap gap-3 text-[11px] text-text-muted">
                {CHANNELS.map((c) => (
                    <span
                        key={c.code}
                        className="inline-flex items-center gap-1.5"
                    >
                        <span
                            className="h-2 w-2 rounded-sm"
                            style={{ backgroundColor: channelColorHex(c.code) }}
                        />
                        {c.label}
                    </span>
                ))}
                {rows.length > 45 && <span>· per minggu</span>}
            </div>
        </div>
    );
}

/* ------------------------------------------------------------------ */
/* Tab Live                                                             */
/* ------------------------------------------------------------------ */

function LiveTab({
    live,
    canViewFinancials,
    feeRatePct,
    onEdit,
}: {
    live: Props["live"];
    canViewFinancials: boolean;
    feeRatePct: number | null;
    onEdit: (s: LiveSessionRow) => void;
}) {
    const s = live.summary;

    if (s.sessions === 0) {
        return (
            <SectionCard title="Belum ada sesi Live di periode ini">
                <Empty>
                    Klik <b>Catat Live</b> setelah sesi selesai (cukup ±30
                    detik), atau <b>Impor Excel</b> dari ekspor TikTok Seller
                    Center. Data ini akan dihubungkan ke penjualan produk dan
                    stok.
                </Empty>
            </SectionCard>
        );
    }

    return (
        <div className="space-y-3.5">
            <KpiGrid>
                <Kpi
                    label="Views Live dan Penonton"
                    value={nf(s.views_total)}
                    hint={`${nf(s.unique_viewers)} unik (UV)${s.peak_viewers > 0 ? ` · puncak ${nf(s.peak_viewers)}` : ""}`}
                />
                <Kpi
                    label="Pcs terjual dari Live"
                    value={`${nf(s.units)} pcs`}
                    hint={`${nf(s.orders)} order${s.buyers > 0 ? ` · ${nf(s.buyers)} pembeli` : ""} · ${s.units_per_hour.toLocaleString("id-ID")} pcs/jam`}
                />
                <Kpi
                    label="Sesi dan Interaksi Live"
                    value={`${nf(s.sessions)} sesi`}
                    hint={`${fmtMinutes(s.minutes)} · ${nf(s.likes)} likes · +${nf(s.new_followers)} follower`}
                />
                {canViewFinancials ? (
                    <Kpi
                        label="GMV Live"
                        value={formatRupiahCompact(s.gmv)}
                        hint={`${s.gpm !== null ? `GPM ${formatRupiahCompact(s.gpm)}/1rb views · ` : ""}Iklan ${formatRupiahCompact(s.ad_spend)}${s.roas !== null ? ` · ROAS ${s.roas}x` : ""}`}
                    />
                ) : (
                    <Kpi
                        label="Konversi klik → order"
                        value={`${s.conversion}%`}
                        hint={`${nf(s.clicks)} klik produk`}
                    />
                )}
            </KpiGrid>

            <div className="grid grid-cols-1 gap-3.5 lg:grid-cols-2">
                <SectionCard
                    title="Jam Live terbaik"
                    subtitle="Diurutkan dari pcs per jam tertinggi"
                >
                    <SimpleTable
                        head={[
                            "Jam (WIB)",
                            "Sesi",
                            "Rata penonton",
                            "Pcs",
                            "Pcs/jam",
                            ...(canViewFinancials ? ["GMV/jam"] : []),
                        ]}
                        rows={live.slots.map((r, i) => [
                            <span
                                key="s"
                                className="font-semibold text-text-primary"
                            >
                                {i === 0 && (
                                    <CheckCircle2 className="mr-1 inline h-3.5 w-3.5 text-emerald-600" />
                                )}
                                {r.slot}
                            </span>,
                            nf(r.sessions),
                            nf(r.avg_viewers),
                            nf(r.units),
                            <b key="u">
                                {r.units_per_hour.toLocaleString("id-ID")}
                            </b>,
                            ...(canViewFinancials
                                ? [formatRupiahCompact(r.gmv_per_hour)]
                                : []),
                        ])}
                    />
                </SectionCard>
                <SectionCard
                    title="Performa host"
                    subtitle="Produktivitas per host Live"
                >
                    <SimpleTable
                        head={[
                            "Host",
                            "Sesi",
                            "Durasi",
                            "Pcs",
                            "Pcs/jam",
                            "Konversi",
                            ...(canViewFinancials ? ["GMV", "ROAS"] : []),
                        ]}
                        rows={live.hosts.map((h) => [
                            <span
                                key="h"
                                className="font-semibold text-text-primary"
                            >
                                {h.host_name}
                            </span>,
                            nf(h.sessions),
                            fmtMinutes(h.minutes),
                            nf(h.units),
                            <b key="u">
                                {h.units_per_hour.toLocaleString("id-ID")}
                            </b>,
                            `${h.conversion}%`,
                            ...(canViewFinancials
                                ? [
                                      formatRupiahCompact(h.gmv),
                                      h.roas !== null ? `${h.roas}x` : "—",
                                  ]
                                : []),
                        ])}
                    />
                </SectionCard>
            </div>

            <SectionCard
                title="Riwayat sesi Live"
                subtitle={
                    canViewFinancials
                        ? feeRatePct !== null
                            ? `Estimasi laba = GMV − potongan TikTok ${feeRatePct}% rata-rata pesanan yang sudah cair − HPP produk − iklan.`
                            : "Estimasi laba muncul setelah TikTok mencairkan pesanan, memakai potongan resmi, bukan tebakan persen."
                        : "Anda dapat mengubah sesi yang Anda catat sendiri."
                }
            >
                <div className="space-y-2">
                    {live.sessions.map((r) => (
                        <div
                            key={r.id}
                            className="rounded-xl border border-border-subtle p-3 text-xs"
                        >
                            <div className="flex flex-wrap items-start justify-between gap-2">
                                <div className="min-w-0">
                                    <p className="font-semibold text-text-primary">
                                        {r.host_name}
                                        {r.title && (
                                            <span className="font-normal text-text-muted">
                                                {" "}
                                                · {r.title}
                                            </span>
                                        )}
                                    </p>
                                    <p className="text-[11px] text-text-muted">
                                        {fmtDate(r.started_at)} ·{" "}
                                        {fmtMinutes(r.duration_minutes)} ·{" "}
                                        {r.platform}
                                        {r.source === "api" && (
                                            <span className="ml-1.5 rounded bg-emerald-50 px-1.5 py-0.5 font-semibold text-emerald-700">
                                                Sinkron API
                                            </span>
                                        )}
                                        {r.source === "csv" && " · impor file"}
                                        {r.creator_name &&
                                            ` · dicatat ${r.creator_name}`}
                                    </p>
                                </div>
                                <RowActions
                                    canEdit={r.can_edit}
                                    onEdit={() => onEdit(r)}
                                    deleteUrl={`/sales-analytics/live/${r.id}`}
                                    label="sesi Live ini"
                                />
                            </div>
                            <div className="mt-2 grid grid-cols-2 gap-1.5 sm:grid-cols-4 lg:grid-cols-8">
                                <Stat
                                    label="Views Live"
                                    value={nf(r.views_total)}
                                />
                                <Stat
                                    label="Penonton (UV)"
                                    value={nf(r.unique_viewers)}
                                />
                                <Stat
                                    label="Puncak"
                                    value={nf(r.peak_viewers)}
                                />
                                <Stat
                                    label="Rata tonton"
                                    value={`${nf(r.avg_watch_seconds)} dtk`}
                                />
                                <Stat
                                    label="Klik produk"
                                    value={`${nf(r.product_clicks)} (${r.ctr}%)`}
                                />
                                <Stat
                                    label="Pesanan"
                                    value={`${nf(r.orders_count)} (${r.conversion}%)`}
                                />
                                <Stat
                                    label="Pembeli"
                                    value={nf(r.buyers_count)}
                                />
                                <Stat
                                    label="Pcs (pcs/jam)"
                                    value={`${nf(r.units_sold)} (${r.units_per_hour.toLocaleString("id-ID")})`}
                                />
                            </div>
                            {(r.likes_count > 0 ||
                                r.comments_count > 0 ||
                                r.shares_count > 0 ||
                                r.new_followers > 0) && (
                                <p className="mt-1.5 text-[11px] text-text-muted">
                                    Interaksi: {nf(r.likes_count)} likes ·{" "}
                                    {nf(r.comments_count)} komentar ·{" "}
                                    {nf(r.shares_count)} share · +
                                    {nf(r.new_followers)} follower baru
                                </p>
                            )}
                            {canViewFinancials && (
                                <p className="mt-2 text-[11px] text-text-muted">
                                    GMV {formatRupiah(r.gmv)}
                                    {r.gpm !== null &&
                                        ` · GPM ${formatRupiah(r.gpm)}/1rb views`}{" "}
                                    · Iklan {formatRupiah(r.ad_spend)}
                                    {r.roas !== null && ` · ROAS ${r.roas}x`}
                                    {" · "}
                                    {r.est_profit !== null ? (
                                        <span
                                            className={
                                                r.est_profit >= 0
                                                    ? "text-emerald-700"
                                                    : "text-danger"
                                            }
                                        >
                                            estimasi laba{" "}
                                            {formatRupiah(r.est_profit)}
                                        </span>
                                    ) : (
                                        "isi pcs per produk untuk estimasi laba"
                                    )}
                                </p>
                            )}
                            {r.products.length > 0 && (
                                <div className="mt-2 flex flex-wrap gap-1">
                                    {r.products.map((p) => (
                                        <span
                                            key={p.id}
                                            className="rounded-md border border-border-subtle bg-surface-muted/50 px-1.5 py-0.5 text-[11px] text-text-primary"
                                        >
                                            {p.sku} · {nf(p.units)} pcs
                                        </span>
                                    ))}
                                </div>
                            )}
                            {r.notes && (
                                <p className="mt-1.5 text-[11px] text-text-muted italic">
                                    “{r.notes}”
                                </p>
                            )}
                        </div>
                    ))}
                </div>
            </SectionCard>
        </div>
    );
}

function Stat({ label, value }: { label: string; value: string }) {
    return (
        <div className="rounded-lg bg-surface-muted/60 px-2 py-1">
            <p className="text-[11px] text-text-muted">{label}</p>
            <p className="font-semibold text-text-primary tabular-nums">
                {value}
            </p>
        </div>
    );
}

function SimpleTable({
    head,
    rows,
}: {
    head: string[];
    rows: React.ReactNode[][];
}) {
    if (rows.length === 0) {
        return <Empty>Belum ada data.</Empty>;
    }
    return (
        <div className="overflow-x-auto">
            <table className="w-full min-w-[420px] text-xs">
                <thead>
                    <tr className="border-b border-border-subtle text-[11px] text-text-muted">
                        {head.map((h, i) => (
                            <th
                                key={h}
                                className={`py-2 font-semibold ${i === 0 ? "pr-2 text-left" : "px-2 text-right"}`}
                            >
                                {h}
                            </th>
                        ))}
                    </tr>
                </thead>
                <tbody>
                    {rows.map((cells, ri) => (
                        <tr
                            key={ri}
                            className="border-b border-border-subtle/70 last:border-0"
                        >
                            {cells.map((c, ci) => (
                                <td
                                    key={ci}
                                    className={`py-2 tabular-nums ${ci === 0 ? "pr-2 text-left" : "px-2 text-right text-text-primary"}`}
                                >
                                    {c}
                                </td>
                            ))}
                        </tr>
                    ))}
                </tbody>
            </table>
        </div>
    );
}

/* ------------------------------------------------------------------ */
/* Tab Konten                                                           */
/* ------------------------------------------------------------------ */

const CLASS_BADGE: Record<string, { label: string; cls: string }> = {
    bintang: {
        label: "Bintang",
        cls: "border-emerald-200 bg-emerald-50 text-emerald-800",
    },
    konversi_tinggi: {
        label: "Konversi tinggi",
        cls: "border-sky-200 bg-sky-50 text-sky-800",
    },
    ramai_sepi: {
        label: "Ramai tapi sepi beli",
        cls: "border-amber-200 bg-amber-50 text-amber-800",
    },
    biasa: {
        label: "Biasa",
        cls: "border-border-subtle bg-surface-muted text-text-muted",
    },
};

function ContentTab({
    content,
    canViewFinancials,
    organicConnected,
    onEdit,
}: {
    content: Props["content"];
    canViewFinancials: boolean;
    organicConnected: boolean;
    onEdit: (p: ContentPostRow) => void;
}) {
    const s = content.summary;
    const organicBanner = organicConnected ? null : (
        <div className="rounded-xl border border-sky-200 bg-sky-50 px-3 py-2 text-xs text-sky-800">
            Video yang tampil baru dari <b>TikTok Shop</b>. Agar semua video
            akun TikTok, termasuk yang tanpa keranjang, ikut masuk tabel,
            sambungkan akun di{" "}
            <a href="/settings" className="font-semibold underline">
                Pengaturan → Konten TikTok
            </a>
            .
        </div>
    );

    if (s.posts === 0) {
        return (
            <SectionCard title="Belum ada konten di periode ini">
                {organicBanner}
                <Empty>
                    Klik <b>Catat Konten</b> untuk mencatat video beserta views,
                    klik keranjang, dan produk yang ditautkan, atau{" "}
                    <b>Impor Excel</b> dari ekspor analitik video.
                </Empty>
            </SectionCard>
        );
    }

    return (
        <div className="space-y-3.5">
            {organicBanner}
            <KpiGrid>
                <Kpi
                    label="Konten tayang"
                    value={nf(s.posts)}
                    hint={`${nf(s.views)} views`}
                />
                <Kpi
                    label="Klik produk (CTR)"
                    value={`${s.ctr}%`}
                    hint={`${nf(s.clicks)} klik`}
                />
                <Kpi
                    label="Pcs terjual dari konten"
                    value={`${nf(s.units)} pcs`}
                    hint={`${nf(s.orders)} pesanan · konversi ${s.conversion}%`}
                />
                {canViewFinancials ? (
                    <Kpi
                        label="GMV konten"
                        value={formatRupiahCompact(s.gmv)}
                        hint={`Boost ${formatRupiahCompact(s.ad_spend)}${s.roas !== null ? ` · ROAS ${s.roas}x` : ""}`}
                    />
                ) : (
                    <Kpi
                        label="Order per 1.000 views"
                        value={
                            s.views > 0
                                ? ((s.orders / s.views) * 1000).toLocaleString(
                                      "id-ID",
                                      { maximumFractionDigits: 2 },
                                  )
                                : "0"
                        }
                    />
                )}
            </KpiGrid>

            <SectionCard
                title="Pilar konten paling menjual"
                subtitle="Diurutkan dari order per 1.000 views"
            >
                <SimpleTable
                    head={[
                        "Pilar",
                        "Konten",
                        "Views",
                        "CTR",
                        "Pesanan",
                        "Pcs",
                        "Order/1rb views",
                    ]}
                    rows={content.pillars.map((p) => [
                        <span
                            key="p"
                            className="font-semibold text-text-primary"
                        >
                            {p.label}
                        </span>,
                        nf(p.posts),
                        nf(p.views),
                        `${p.ctr}%`,
                        nf(p.orders),
                        nf(p.units),
                        <b key="o">
                            {p.orders_per_1k_views.toLocaleString("id-ID")}
                        </b>,
                    ])}
                />
            </SectionCard>

            <ContentTable
                posts={content.posts}
                canViewFinancials={canViewFinancials}
                onEdit={onEdit}
            />
        </div>
    );
}

type SourceFilter = "semua" | "shop" | "organik";

function sourceBadge(p: ContentPostRow): { label: string; cls: string } {
    if (p.source === "api" && p.from_tiktok_content) {
        return {
            label: "TikTok Shop + Akun",
            cls: "border-emerald-200 bg-emerald-50 text-emerald-700",
        };
    }
    if (p.source === "api") {
        return {
            label: "TikTok Shop",
            cls: "border-emerald-200 bg-emerald-50 text-emerald-700",
        };
    }
    if (p.source === "tiktok" || p.from_tiktok_content) {
        return {
            label: "TikTok (organik)",
            cls: "border-sky-200 bg-sky-50 text-sky-700",
        };
    }
    if (p.source === "csv") {
        return {
            label: "Impor File",
            cls: "border-border-subtle bg-surface-muted text-text-muted",
        };
    }
    return {
        label: "Manual",
        cls: "border-border-subtle bg-surface-muted text-text-muted",
    };
}

function ContentTable({
    posts,
    canViewFinancials,
    onEdit,
}: {
    posts: ContentPostRow[];
    canViewFinancials: boolean;
    onEdit: (p: ContentPostRow) => void;
}) {
    const [filter, setFilter] = useState<SourceFilter>("semua");
    const [query, setQuery] = useState("");

    const q = query.trim().toLowerCase();
    const rows = posts.filter((p) => {
        if (filter === "shop" && p.source !== "api") {
            return false;
        }
        if (filter === "organik" && p.source === "api") {
            return false;
        }
        return q === "" || p.title.toLowerCase().includes(q);
    });

    const shopCount = posts.filter((p) => p.source === "api").length;
    const head = [
        "Video",
        "Sumber",
        "Views",
        "Like",
        "Komentar",
        "Share",
        "Engagement",
        "Klik produk",
        "Pesanan",
        "Pcs",
        ...(canViewFinancials ? ["GMV"] : []),
        "Label",
        "",
    ];

    return (
        <SectionCard
            title="Daftar konten"
            subtitle={
                posts.length >= 3
                    ? "Semua video TikTok Shop dan akun TikTok digabung dalam satu tabel. Label dihitung dari median views dan order per 1.000 views periode ini."
                    : "Semua video TikTok Shop dan akun TikTok digabung dalam satu tabel. Label performa muncul setelah ada minimal 3 konten."
            }
        >
            <div className="mb-3 flex flex-wrap items-center gap-2">
                <Segmented<SourceFilter>
                    label="Filter sumber konten"
                    value={filter}
                    onChange={setFilter}
                    options={[
                        { key: "semua", label: `Semua (${posts.length})` },
                        { key: "shop", label: `TikTok Shop (${shopCount})` },
                        {
                            key: "organik",
                            label: `Organik dan lainnya (${posts.length - shopCount})`,
                        },
                    ]}
                />
                <input
                    type="search"
                    value={query}
                    onChange={(e) => setQuery(e.target.value)}
                    placeholder="Cari judul video…"
                    className="w-full rounded-xl border border-border-subtle bg-surface px-3 py-1.5 text-xs outline-none focus:border-navy sm:w-56"
                />
            </div>

            {rows.length === 0 ? (
                <Empty>Tidak ada konten yang cocok dengan filter ini.</Empty>
            ) : (
                <>
                    <div className="space-y-2.5 md:hidden">
                        {rows.map((p) => {
                            const cls = p.classification
                                ? CLASS_BADGE[p.classification]
                                : null;
                            const src = sourceBadge(p);
                            return (
                                <div
                                    key={p.id}
                                    className="rounded-xl border border-border-subtle bg-surface p-3 text-xs"
                                >
                                    <div className="flex items-start gap-2.5">
                                        {p.cover_url ? (
                                            <img
                                                src={p.cover_url}
                                                alt=""
                                                loading="lazy"
                                                referrerPolicy="no-referrer"
                                                className="h-14 w-10 shrink-0 rounded-md bg-surface-muted object-cover"
                                            />
                                        ) : null}
                                        <div className="min-w-0 flex-1">
                                            <div className="flex flex-wrap items-center gap-1.5">
                                                <span
                                                    className={`rounded-md border px-1.5 py-0.5 text-[10px] font-semibold ${src.cls}`}
                                                >
                                                    {src.label}
                                                </span>
                                                {cls ? (
                                                    <span
                                                        className={`rounded-md border px-1.5 py-0.5 text-[10px] font-semibold ${cls.cls}`}
                                                    >
                                                        {cls.label}
                                                    </span>
                                                ) : null}
                                            </div>
                                            <p className="mt-1 line-clamp-2 font-semibold text-text-primary">
                                                {p.title}
                                                {p.url && (
                                                    <a
                                                        href={p.url}
                                                        target="_blank"
                                                        rel="noreferrer"
                                                        className="ml-1 inline-flex align-middle text-navy"
                                                        aria-label="Buka video"
                                                    >
                                                        <ExternalLink className="h-3 w-3" />
                                                    </a>
                                                )}
                                            </p>
                                            <p className="mt-0.5 text-[11px] text-text-muted">
                                                {fmtDate(p.posted_at)} ·{" "}
                                                {p.pillar_label}
                                            </p>
                                        </div>
                                    </div>
                                    <div className="mt-2.5 grid grid-cols-3 gap-1.5 rounded-lg bg-surface-muted/50 px-2.5 py-2 text-[11px] tabular-nums">
                                        <div>
                                            <span className="block text-[10px] text-text-muted">
                                                Views
                                            </span>
                                            <span className="font-semibold text-text-primary">
                                                {nf(p.views)}
                                            </span>
                                        </div>
                                        <div>
                                            <span className="block text-[10px] text-text-muted">
                                                Eng.
                                            </span>
                                            <span className="font-semibold text-text-primary">
                                                {p.engagement_rate}%
                                            </span>
                                        </div>
                                        <div>
                                            <span className="block text-[10px] text-text-muted">
                                                Order / Pcs
                                            </span>
                                            <span className="font-semibold text-text-primary">
                                                {nf(p.orders_count)} /{" "}
                                                {nf(p.units_sold)}
                                            </span>
                                        </div>
                                    </div>
                                    <div className="mt-2 flex items-center justify-between gap-2 text-[11px]">
                                        <span className="text-text-muted tabular-nums">
                                            Klik {nf(p.product_clicks)} (
                                            {p.ctr}%)
                                            {canViewFinancials && p.gmv
                                                ? ` · ${formatRupiah(p.gmv)}`
                                                : ""}
                                        </span>
                                        <RowActions
                                            canEdit={p.can_edit}
                                            onEdit={() => onEdit(p)}
                                            deleteUrl={`/sales-analytics/content/${p.id}`}
                                            label="konten ini"
                                        />
                                    </div>
                                </div>
                            );
                        })}
                    </div>
                    <div className="-mx-1 hidden overflow-x-auto md:block">
                    <table className="w-full min-w-[1100px] text-left text-xs">
                        <thead>
                            <tr className="border-b border-border-subtle text-[11px] uppercase tracking-wide text-text-muted">
                                {head.map((h, i) => (
                                    <th
                                        key={i}
                                        className={`px-2 py-2 font-semibold ${i >= 2 && i < head.length - 2 ? "text-right" : ""}`}
                                    >
                                        {h}
                                    </th>
                                ))}
                            </tr>
                        </thead>
                        <tbody>
                            {rows.map((p) => {
                                const cls = p.classification
                                    ? CLASS_BADGE[p.classification]
                                    : null;
                                const src = sourceBadge(p);
                                return (
                                    <tr
                                        key={p.id}
                                        className="border-b border-border-subtle/60 align-top last:border-0 hover:bg-surface-muted/40"
                                    >
                                        <td className="max-w-[320px] px-2 py-2">
                                            <div className="flex gap-2">
                                                {p.cover_url ? (
                                                    <img
                                                        src={p.cover_url}
                                                        alt=""
                                                        loading="lazy"
                                                        referrerPolicy="no-referrer"
                                                        className="h-12 w-9 shrink-0 rounded-md bg-surface-muted object-cover"
                                                    />
                                                ) : null}
                                                <div className="min-w-0">
                                                    <p className="line-clamp-2 font-semibold text-text-primary">
                                                        {p.title}
                                                        {p.url && (
                                                            <a
                                                                href={p.url}
                                                                target="_blank"
                                                                rel="noreferrer"
                                                                className="ml-1 inline-flex align-middle text-navy"
                                                                aria-label="Buka video"
                                                            >
                                                                <ExternalLink className="h-3 w-3" />
                                                            </a>
                                                        )}
                                                    </p>
                                                    <p className="text-[11px] text-text-muted">
                                                        {fmtDate(p.posted_at)} ·{" "}
                                                        {p.pillar_label}
                                                    </p>
                                                    {p.products.length > 0 && (
                                                        <p className="mt-0.5 truncate text-[11px] text-text-muted">
                                                            {p.products
                                                                .map(
                                                                    (m) =>
                                                                        `${m.sku}${m.units > 0 ? ` (${nf(m.units)})` : ""}`,
                                                                )
                                                                .join(", ")}
                                                        </p>
                                                    )}
                                                </div>
                                            </div>
                                        </td>
                                        <td className="px-2 py-2">
                                            <span
                                                className={`whitespace-nowrap rounded-md border px-1.5 py-0.5 text-[11px] font-semibold ${src.cls}`}
                                            >
                                                {src.label}
                                            </span>
                                        </td>
                                        <td className="px-2 py-2 text-right font-semibold tabular-nums">
                                            {nf(p.views)}
                                        </td>
                                        <td className="px-2 py-2 text-right tabular-nums">
                                            {nf(p.likes)}
                                        </td>
                                        <td className="px-2 py-2 text-right tabular-nums">
                                            {nf(p.comments)}
                                        </td>
                                        <td className="px-2 py-2 text-right tabular-nums">
                                            {nf(p.shares)}
                                        </td>
                                        <td className="px-2 py-2 text-right tabular-nums">
                                            {p.engagement_rate}%
                                        </td>
                                        <td className="whitespace-nowrap px-2 py-2 text-right tabular-nums">
                                            {nf(p.product_clicks)}{" "}
                                            <span className="text-text-muted">
                                                ({p.ctr}%)
                                            </span>
                                        </td>
                                        <td className="whitespace-nowrap px-2 py-2 text-right tabular-nums">
                                            {nf(p.orders_count)}
                                        </td>
                                        <td className="px-2 py-2 text-right tabular-nums">
                                            {nf(p.units_sold)}
                                        </td>
                                        {canViewFinancials && (
                                            <td className="whitespace-nowrap px-2 py-2 text-right tabular-nums">
                                                {p.gmv
                                                    ? formatRupiah(p.gmv)
                                                    : "–"}
                                            </td>
                                        )}
                                        <td className="px-2 py-2">
                                            {cls ? (
                                                <span
                                                    className={`whitespace-nowrap rounded-md border px-1.5 py-0.5 text-[11px] font-semibold ${cls.cls}`}
                                                >
                                                    {cls.label}
                                                </span>
                                            ) : (
                                                <span className="text-text-muted">
                                                    –
                                                </span>
                                            )}
                                        </td>
                                        <td className="px-2 py-2">
                                            <RowActions
                                                canEdit={p.can_edit}
                                                onEdit={() => onEdit(p)}
                                                deleteUrl={`/sales-analytics/content/${p.id}`}
                                                label="konten ini"
                                            />
                                        </td>
                                    </tr>
                                );
                            })}
                        </tbody>
                    </table>
                    </div>
                </>
            )}
        </SectionCard>
    );
}

/* ------------------------------------------------------------------ */
/* Tab Evaluasi                                                         */
/* ------------------------------------------------------------------ */

const TONE: Record<
    Insight["tone"],
    { icon: React.ComponentType<{ className?: string }>; cls: string }
> = {
    positive: { icon: CheckCircle2, cls: "text-emerald-600 bg-emerald-50" },
    warning: { icon: AlertTriangle, cls: "text-amber-600 bg-amber-50" },
    danger: { icon: AlertTriangle, cls: "text-danger bg-red-50" },
    info: { icon: Info, cls: "text-navy bg-indigo-50" },
};

const AREA_LABEL: Record<Insight["area"], string> = {
    produk: "Produk",
    stok: "Stok",
    live: "Live",
    konten: "Konten",
};

function InsightsTab({
    insights,
    canCreateTask,
    onCreateTask,
}: {
    insights: Insight[];
    canCreateTask: boolean;
    onCreateTask: (i: Insight) => void;
}) {
    return (
        <SectionCard
            title="Evaluasi otomatis"
            subtitle={
                canCreateTask
                    ? 'Dihitung dari data periode ini. Klik "Jadikan Tugas" untuk mengirim arahan ke tim lewat menu NOT.'
                    : "Dihitung dari data periode ini sebagai bahan evaluasi tim."
            }
        >
            {insights.length === 0 ? (
                <Empty>
                    Belum cukup data untuk dievaluasi pada periode ini.
                </Empty>
            ) : (
                <ul className="space-y-2">
                    {insights.map((i, idx) => {
                        const tone = TONE[i.tone];
                        const Icon = tone.icon;
                        return (
                            <li
                                key={idx}
                                className="flex flex-col gap-3 rounded-xl border border-border-subtle p-3 sm:flex-row sm:items-start"
                            >
                                <div className="flex min-w-0 flex-1 items-start gap-3">
                                    <span
                                        className={`mt-0.5 flex h-7 w-7 shrink-0 items-center justify-center rounded-lg ${tone.cls}`}
                                    >
                                        <Icon className="h-4 w-4" />
                                    </span>
                                    <div className="min-w-0 flex-1">
                                        <p className="text-[13px] font-semibold text-text-primary">
                                            {i.title}
                                            <span className="ml-2 inline-block rounded bg-surface-muted px-1.5 py-0.5 text-[11px] font-semibold text-text-muted">
                                                {AREA_LABEL[i.area]}
                                            </span>
                                        </p>
                                        <p className="mt-0.5 text-xs text-text-muted">
                                            {i.detail}
                                        </p>
                                    </div>
                                </div>
                                {canCreateTask && (
                                    <button
                                        type="button"
                                        onClick={() => onCreateTask(i)}
                                        className="inline-flex shrink-0 items-center justify-center gap-1 self-start rounded-lg border border-border-subtle px-2.5 py-1.5 text-[11px] font-semibold text-text-primary hover:border-navy hover:text-navy sm:py-1"
                                    >
                                        <ClipboardCheck className="h-3.5 w-3.5" />
                                        Jadikan Tugas
                                    </button>
                                )}
                            </li>
                        );
                    })}
                </ul>
            )}
        </SectionCard>
    );
}
