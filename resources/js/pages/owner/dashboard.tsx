import { Head, Link, router, usePage } from "@inertiajs/react";
import {
    AlertTriangle,
    ChevronRight,
    Download,
    MessageSquare,
    Printer,
    RefreshCw,
} from "lucide-react";
import { useEffect, useState } from "react";
import { DualTrendAreaChart } from "@/components/charts";
import { openAssistantPanel } from "@/components/assistant-blocks";
import { DailyBriefingCard } from "@/components/daily-briefing-card";
import {
    DashboardActionStrip,
    DashboardKpiStrip,
    DashboardWorkspaceTabs,
    KpiDelta,
} from "@/components/dashboard-chrome";
import type { WorkspaceTabItem } from "@/components/dashboard-chrome";
import { DataReminders } from "@/components/data-reminders";
import type { SalesSnapshot } from "@/components/sales-snapshot";
import { LiveMonitorCard } from "@/components/live-monitor";
import type { LiveMonitorData } from "@/components/live-monitor";
import { TikTokAffiliateCard } from "@/components/tiktok-affiliate-card";
import type { TikTokAffiliateDashboardData } from "@/components/tiktok-affiliate-card";
import { MetaCommandCard } from "@/components/meta-command-card";
import type { MetaSuiteDashboardData } from "@/components/meta-command-card";
import { btn, RoleOnboardingChecklist } from "@/components/ui";
import {
    channelColorHex,
    formatDateTime,
    formatGrowth,
    formatRupiah,
    formatRupiahCompact,
    statusBadgeClass,
} from "@/lib/format";
import { csrfHeaders } from "@/lib/instant-chat";
import type {
    DailyTaskPreview,
    DashboardPeriod,
    ExecutiveSummary,
    PeriodComparison,
    PeriodReportRow,
    ReportGranularity,
    SharedProps,
} from "@/types";

type OwnerDashboardProps = SharedProps & {
    period: DashboardPeriod;
    kpis: {
        gross_revenue: number;
        net_payout: number;
        platform_fees: number;
        total_orders: number;
        total_units: number;
        avg_order_value: number;
        new_orders_today: number;
        unpaid_count: number;
        ready_to_ship: number;
        cancelled_count: number;
        revenue_this_month: number;
        orders_this_month: number;
        total_customers: number;
        active_vips: number;
        pending_vips: number;
        low_stock_count: number;
        total_skus: number;
    };
    periodComparison: PeriodComparison;
    channelBreakdown: Array<{
        id: number;
        code: string;
        name: string;
        mode: string;
        is_api_configured: boolean;
        is_active: boolean;
        listings_count: number;
        orders_count: number;
        all_orders_count: number;
        ready_count?: number;
        units_sold: number;
        gross_amount: number;
        platform_fee: number;
        net_payout: number;
        last_synced_at: string | null;
    }>;
    bestSellers: Array<{
        sku: string;
        product_name: string;
        qty: number;
        revenue: number;
    }>;
    reports: {
        daily: PeriodReportRow[];
        monthly: PeriodReportRow[];
        yearly: PeriodReportRow[];
    };
    rfmBreakdown: Array<{
        value: string;
        label: string;
        count: number;
    }>;
    recentOrders: Array<{
        id: number;
        order_number: string;
        channel_code: string | null;
        channel_name: string | null;
        buyer_name: string;
        status_unified: string;
        status_label: string;
        gross_amount: number | null;
        net_payout: number | null;
        ordered_at: string;
    }>;
    salesSnapshot?: SalesSnapshot;
    liveMonitor?: LiveMonitorData;
    tiktokAffiliate?: TikTokAffiliateDashboardData;
    metaSuite?: MetaSuiteDashboardData;
    lowStockItems: Array<{
        id: number;
        sku: string;
        accurate_code?: string;
        name: string;
        category_name?: string | null;
        unit?: string;
        is_sellable?: boolean;
        is_bundle: boolean;
        effective_stock: number;
        safety_buffer: number;
    }>;
    catalogSummary?: {
        total_items: number;
        sellable_items: number;
        material_items: number;
        low_stock_items: number;
    };
    webOverview?: {
        source_url: string;
        is_production_domain: boolean;
        connection_label?: string;
        connection_ok?: boolean;
        failed_logs_24h?: number;
        mode: string;
        last_synced_at: string | null;
        products: number;
        variants: number;
        listings_count: number;
        web_stock_total: number;
        synced_listing_stock_total: number;
        warehouse_sellable_stock: number;
        orders_total: number;
        orders_paid: number;
        orders_cancelled: number;
        units_total: number;
        units_sold: number;
        customers_count: number;
        synced_customers_count: number;
        active_members: number;
        points_total: number;
    };
    erpOverview?: {
        kpis: {
            gross_revenue: number;
            net_payout: number;
            cogs_total: number;
            packaging_total: number;
            expenses_total: number;
            net_profit: number;
            net_margin_pct: number;
            orders_count: number;
            unpaid_sales_amount: number;
            unpaid_sales_count: number;
            received_po_total: number;
            open_po_total: number;
            open_po_count: number;
            missing_cogs_skus: number;
        };
        expenseBreakdown: Array<{
            category: string;
            label: string;
            total: number;
        }>;
    };
    dailyTasks: DailyTaskPreview[];
    taskSummary: {
        total: number;
        pending: number;
        in_progress: number;
        submitted: number;
        completed: number;
        revision: number;
    };
    executiveSummary: ExecutiveSummary;
};

const PERIOD_PHRASE: Record<DashboardPeriod, string> = {
    today: "hari ini",
    "30d": "30 hari terakhir",
    this_month: "bulan ini",
    this_year: "tahun ini",
    all: "sepanjang waktu",
};

const PERIOD_OPTIONS: Array<{ key: DashboardPeriod; label: string }> = [
    { key: "today", label: "Hari ini" },
    { key: "30d", label: "30 hari" },
    { key: "this_month", label: "Bulan ini" },
    { key: "this_year", label: "Tahun ini" },
    { key: "all", label: "Semua" },
];

const GRANULARITY_OPTIONS: Array<{ key: ReportGranularity; label: string }> = [
    { key: "daily", label: "Harian" },
    { key: "monthly", label: "Bulanan" },
    { key: "yearly", label: "Tahunan" },
];

/** Periode filter mana yang punya pembanding resmi dari server. */
const COMPARISON_FOR_PERIOD: Partial<
    Record<DashboardPeriod, ReportGranularity>
> = {
    today: "daily",
    this_month: "monthly",
    this_year: "yearly",
};

export default function OwnerDashboard() {
    const {
        auth,
        period,
        kpis,
        periodComparison,
        channelBreakdown,
        bestSellers,
        reports,
        rfmBreakdown,
        recentOrders,
        lowStockItems,
        salesSnapshot,
        liveMonitor,
        tiktokAffiliate,
        metaSuite,
        webOverview,
        erpOverview,
        dailyTasks = [],
        taskSummary = {
            total: 0,
            pending: 0,
            in_progress: 0,
            submitted: 0,
            completed: 0,
            revision: 0,
        },
        executiveSummary: initialSummary,
    } = usePage<OwnerDashboardProps>().props;

    const [workspaceTab, setWorkspaceTab] = useState<
        "overview" | "live" | "tiktok" | "meta"
    >("overview");
    const [granularity, setGranularity] =
        useState<ReportGranularity>("monthly");
    const [chartType, setChartType] = useState<"line" | "bar">("line");
    const [summary, setSummary] = useState<ExecutiveSummary>(initialSummary);
    const [loadingSummary, setLoadingSummary] = useState(false);

    useEffect(() => {
        setSummary(initialSummary);
    }, [initialSummary]);

    const workspaceTabs: WorkspaceTabItem<
        "overview" | "live" | "tiktok" | "meta"
    >[] = [
        { key: "overview", label: "Ringkasan Bisnis" },
        ...(liveMonitor
            ? [
                  {
                      key: "live" as const,
                      label: "LIVE dan Konten",
                      statusDot:
                          liveMonitor.now.length > 0
                              ? ("live" as const)
                              : undefined,
                      badge:
                          liveMonitor.now.length > 0
                              ? "LIVE"
                              : liveMonitor.today.lives > 0
                                ? liveMonitor.today.lives
                                : null,
                  },
              ]
            : []),
        ...(tiktokAffiliate
            ? [
                  {
                      key: "tiktok" as const,
                      label: "TikTok Shop",
                      statusDot: tiktokAffiliate.connected
                          ? ("connected" as const)
                          : undefined,
                      badge:
                          tiktokAffiliate.kpis.orders_30d > 0
                              ? `${tiktokAffiliate.kpis.orders_30d} order`
                              : null,
                  },
              ]
            : []),
        ...(metaSuite
            ? [
                  {
                      key: "meta" as const,
                      label: "Meta dan Ads",
                      statusDot: metaSuite.connected
                          ? ("connected" as const)
                          : undefined,
                      badge:
                          metaSuite.kpis.posts_count > 0
                              ? metaSuite.kpis.posts_count
                              : null,
                  },
              ]
            : []),
    ];

    const comparisonKey = COMPARISON_FOR_PERIOD[period];
    const comparison = comparisonKey ? periodComparison?.[comparisonKey] : null;

    const activeRows = reports[granularity] ?? [];
    const recapRows = [...activeRows].reverse().slice(0, 12);
    const recapTotals = activeRows.reduce(
        (acc, row) => ({
            orders: acc.orders + row.orders_count,
            units: acc.units + row.units_sold,
            fee: acc.fee + row.platform_fee,
            gross: acc.gross + row.gross_amount,
            net: acc.net + row.net_payout,
        }),
        { orders: 0, units: 0, fee: 0, gross: 0, net: 0 },
    );

    const channelTotal = Math.max(
        1,
        channelBreakdown.reduce((sum, ch) => sum + ch.gross_amount, 0),
    );
    const maxBestSellerQty = Math.max(1, ...bestSellers.map((b) => b.qty));
    const rfmTotal = Math.max(
        1,
        rfmBreakdown.reduce((sum, r) => sum + r.count, 0),
    );

    const setPeriod = (next: DashboardPeriod) => {
        router.get(
            "/owner",
            { period: next },
            { preserveState: true, preserveScroll: true, replace: true },
        );
    };

    const [summaryError, setSummaryError] = useState<string | null>(null);

    const refreshSummary = async () => {
        setLoadingSummary(true);
        setSummaryError(null);
        try {
            const res = await fetch("/ai-summary", {
                method: "POST",
                credentials: "same-origin",
                headers: {
                    "Content-Type": "application/json",
                    Accept: "application/json",
                    "X-Requested-With": "XMLHttpRequest",
                    ...csrfHeaders(),
                },
                body: JSON.stringify({ period }),
            });
            const data = (await res.json().catch(() => null)) as
                | (ExecutiveSummary & { message?: string })
                | null;
            if (!res.ok || !data) {
                setSummaryError(
                    data?.message ||
                        (res.status === 419
                            ? "Sesi kedaluwarsa. Muat ulang halaman lalu coba lagi."
                            : "Gagal memperbarui ringkasan eksekutif. Silakan coba beberapa saat lagi."),
                );
                return;
            }
            setSummary({
                ...data,
                highlights: Array.isArray(data.highlights)
                    ? data.highlights
                    : [],
                action_items: Array.isArray(data.action_items)
                    ? data.action_items
                    : [],
            });
        } catch {
            setSummaryError(
                "Tidak dapat terhubung ke server saat memperbarui ringkasan.",
            );
        } finally {
            setLoadingSummary(false);
        }
    };

    return (
        <>
            <Head title="Ringkasan" />

            <div className="space-y-4 sm:space-y-6">
                <RoleOnboardingChecklist role="owner" />
                {/* Header */}
                <div className="junso-page-header flex flex-col gap-3 pb-1 xl:flex-row xl:items-end xl:justify-between">
                    <div>
                        <h1 className="text-[18px] leading-[1.25] font-semibold tracking-[-0.02em] text-text-primary sm:text-[21px]">
                            Ringkasan
                        </h1>
                    </div>
                    <div className="junso-page-actions flex flex-col gap-2 sm:flex-row sm:flex-wrap sm:items-center">
                        <Segmented
                            options={PERIOD_OPTIONS}
                            value={period}
                            onChange={setPeriod}
                            label="Periode"
                            stretch
                        />
                        <div className="grid w-full grid-cols-2 gap-2 sm:flex sm:w-auto sm:flex-wrap sm:items-center">
                            <a
                                href={`/reports/export?mode=${granularity}&period=${period}`}
                                className={btn.secondary}
                            >
                                <Download className="h-4 w-4" />
                                Ekspor
                            </a>
                            <Link
                                href={`/reports/executive-print?period=${period}`}
                                className={btn.secondary}
                            >
                                <Printer className="h-4 w-4" />
                                Cetak PDF
                            </Link>
                        </div>
                    </div>
                </div>

                {/* 4 KPI Utama — Strip Monokrom Presisi */}
                <DashboardKpiStrip
                    items={[
                        {
                            key: "gross",
                            label: "Penjualan kotor",
                            value: formatRupiah(kpis.gross_revenue),
                            growth: comparison?.growth_pct ?? null,
                            hint: comparison
                                ? `vs ${formatRupiahCompact(comparison.prev_gross)} periode lalu`
                                : `${kpis.total_orders} pesanan dibayar`,
                        },
                        {
                            key: "net",
                            label: "Uang bersih",
                            value: formatRupiah(kpis.net_payout),
                            hint: `Biaya platform ${formatRupiahCompact(kpis.platform_fees)}`,
                        },
                        {
                            key: "orders",
                            label: "Pesanan",
                            value: kpis.total_orders.toLocaleString("id-ID"),
                            hint: `${kpis.total_units.toLocaleString("id-ID")} unit · ${kpis.cancelled_count} batal`,
                        },
                        {
                            key: "aov",
                            label: "Rata-rata per pesanan",
                            value: formatRupiah(kpis.avg_order_value),
                            hint: `${kpis.total_customers.toLocaleString("id-ID")} pelanggan · ${kpis.active_vips} VIP`,
                        },
                    ]}
                />

                {/* Strip Tindakan Cepat Khusus Owner */}
                <DashboardActionStrip
                    ariaLabel="Prioritas keputusan Owner"
                    items={[
                        {
                            href: "/orders?status=ready_to_ship",
                            label: "Siap dikirim",
                            value: kpis.ready_to_ship,
                            unit: "paket",
                        },
                        {
                            href: "/customers?membership=pending",
                            label: "Persetujuan VIP",
                            value: kpis.pending_vips,
                            unit: "akun",
                            tone: kpis.pending_vips > 0 ? "danger" : "default",
                        },
                        {
                            href: "/inventory?filter=low_stock",
                            label: "Stok minimum",
                            value: kpis.low_stock_count,
                            unit: "item",
                            tone: "danger",
                        },
                        {
                            href: "/tasks",
                            label: "Laporan staf",
                            value: taskSummary.submitted,
                            unit: "tugas",
                        },
                    ]}
                />

                {/* Pintasan Eksekutif Owner: Absensi Tim, Keuangan, Website, dan Acara */}
                <div
                    aria-label="Pintasan kontrol Owner"
                    className="grid grid-cols-2 gap-2 sm:grid-cols-4"
                >
                    <Link
                        href="/absensi?tab=tim"
                        className="flex items-center justify-between gap-2 rounded-[10px] border border-border-subtle bg-surface px-3.5 py-2.5 text-[12.5px] font-medium text-text-primary transition-colors hover:border-navy/35 hover:bg-surface-muted/50"
                    >
                        <span className="truncate">Absensi Tim</span>
                        <ChevronRight className="h-3.5 w-3.5 shrink-0 text-text-muted" />
                    </Link>
                    <Link
                        href="/finance"
                        className="flex items-center justify-between gap-2 rounded-[10px] border border-border-subtle bg-surface px-3.5 py-2.5 text-[12.5px] font-medium text-text-primary transition-colors hover:border-navy/35 hover:bg-surface-muted/50"
                    >
                        <span className="truncate">Keuangan dan Laba</span>
                        <ChevronRight className="h-3.5 w-3.5 shrink-0 text-text-muted" />
                    </Link>
                    <Link
                        href="/website-admin"
                        className="flex items-center justify-between gap-2 rounded-[10px] border border-border-subtle bg-surface px-3.5 py-2.5 text-[12.5px] font-medium text-text-primary transition-colors hover:border-navy/35 hover:bg-surface-muted/50"
                    >
                        <span className="truncate">Admin Website</span>
                        <ChevronRight className="h-3.5 w-3.5 shrink-0 text-text-muted" />
                    </Link>
                    <Link
                        href="/orders?status=unpaid"
                        className="flex items-center justify-between gap-2 rounded-[10px] border border-border-subtle bg-surface px-3.5 py-2.5 text-[12.5px] font-medium text-text-primary transition-colors hover:border-navy/35 hover:bg-surface-muted/50"
                    >
                        <span className="truncate">
                            Belum Dibayar ({kpis.unpaid_count})
                        </span>
                        <ChevronRight className="h-3.5 w-3.5 shrink-0 text-text-muted" />
                    </Link>
                </div>

                {/* Navigasi Ruang Kerja Beranda */}
                <DashboardWorkspaceTabs
                    tabs={workspaceTabs}
                    value={workspaceTab}
                    onChange={setWorkspaceTab}
                    ariaLabel="Ruang kerja Beranda Owner"
                />

                {workspaceTab === "live" && liveMonitor && (
                    <LiveMonitorCard initial={liveMonitor} />
                )}

                {workspaceTab === "tiktok" && tiktokAffiliate && (
                    <TikTokAffiliateCard
                        data={tiktokAffiliate}
                        canManage={true}
                        showNotShortcut={true}
                        showChannelsShortcut={false}
                        defaultExpanded={true}
                    />
                )}

                {workspaceTab === "meta" && metaSuite && (
                    <MetaCommandCard
                        data={metaSuite}
                        canManageSettings={false}
                        canManageCapi={true}
                        canToggleCampaign={true}
                        defaultExpanded={true}
                    />
                )}

                {workspaceTab === "overview" && (
                    <div className="space-y-4 sm:space-y-6">
                        {/* Tren + kanal langsung terbaca di atas pada layar HP maupun desktop */}
                <div className="junso-fold-book grid grid-cols-1 items-start gap-4 sm:gap-5 lg:grid-cols-12 lg:gap-6">
                    <Panel
                        className="lg:col-span-8"
                        title="Tren penjualan"
                        description={
                            chartType === "line"
                                ? "Penjualan kotor dan uang bersih per periode"
                                : "Penjualan kotor per toko per periode"
                        }
                        action={
                            <div className="flex flex-wrap gap-2">
                                <Segmented
                                    options={GRANULARITY_OPTIONS}
                                    value={granularity}
                                    onChange={setGranularity}
                                    label="Rentang grafik"
                                    size="sm"
                                />
                                <Segmented
                                    options={[
                                        { key: "line", label: "Garis" },
                                        { key: "bar", label: "Per toko" },
                                    ]}
                                    value={chartType}
                                    onChange={setChartType}
                                    label="Jenis grafik"
                                    size="sm"
                                />
                            </div>
                        }
                    >
                        <DualTrendAreaChart
                            rows={activeRows}
                            chartType={chartType}
                        />
                    </Panel>

                    <Panel
                        className="lg:col-span-4"
                        title="Penjualan per toko"
                        description={`Porsi penjualan kotor, ${PERIOD_PHRASE[period]}`}
                        action={<PanelLink href="/orders">Pesanan</PanelLink>}
                    >
                        <ul className="space-y-4">
                            {channelBreakdown.map((ch) => {
                                const share = Math.round(
                                    (ch.gross_amount / channelTotal) * 100,
                                );

                                return (
                                    <li key={ch.id}>
                                        <div className="flex items-baseline justify-between gap-3">
                                            <div className="flex min-w-0 items-center gap-2">
                                                <span
                                                    className="h-2 w-2 shrink-0 rounded-full"
                                                    style={{
                                                        backgroundColor:
                                                            channelColorHex(
                                                                ch.code,
                                                            ),
                                                    }}
                                                />
                                                <span className="truncate text-[13px] font-medium text-text-primary">
                                                    {ch.name}
                                                </span>
                                            </div>
                                            <span className="shrink-0 text-[13px] font-semibold text-text-primary tabular-nums">
                                                {formatRupiahCompact(
                                                    ch.gross_amount,
                                                )}
                                            </span>
                                        </div>
                                        <div className="mt-2 h-1.5 overflow-hidden rounded-full bg-surface-muted">
                                            <div
                                                className="h-full rounded-full"
                                                style={{
                                                    width: `${share}%`,
                                                    backgroundColor:
                                                        channelColorHex(
                                                            ch.code,
                                                        ),
                                                }}
                                            />
                                        </div>
                                        <p className="mt-1.5 flex justify-between text-xs text-text-muted tabular-nums">
                                            <span>
                                                {ch.orders_count} pesanan ·{" "}
                                                {ch.units_sold} unit
                                            </span>
                                            <span>{share}%</span>
                                        </p>
                                    </li>
                                );
                            })}
                        </ul>

                        {webOverview && (
                            <div className="mt-5 border-t border-border-subtle pt-4">
                                <p className="text-xs font-medium text-text-muted">
                                    Website junso.id
                                </p>
                                <dl className="mt-2 grid grid-cols-2 gap-x-4 gap-y-2 text-[13px]">
                                    <Stat
                                        label="Produk"
                                        value={`${webOverview.products} · ${webOverview.variants} varian`}
                                    />
                                    <Stat
                                        label="Pelanggan dan VIP"
                                        value={`${webOverview.customers_count} · ${webOverview.active_members} VIP`}
                                    />
                                    <Stat
                                        label="Stok web"
                                        value={`${webOverview.web_stock_total.toLocaleString("id-ID")} pcs`}
                                    />
                                    <Stat
                                        label="Stok gudang"
                                        value={`${webOverview.warehouse_sellable_stock.toLocaleString("id-ID")} pcs`}
                                    />
                                </dl>
                            </div>
                        )}
                    </Panel>
                </div>

                {/* Pesanan terbaru + stok */}
                <div className="grid grid-cols-1 items-start gap-4 sm:gap-5 lg:grid-cols-12 lg:gap-6">
                    <Panel
                        className="lg:col-span-8"
                        title="Pesanan terbaru"
                        action={
                            <PanelLink href="/orders">Semua pesanan</PanelLink>
                        }
                        flush
                    >
                        {recentOrders.length === 0 ? (
                            <Empty>Belum ada pesanan.</Empty>
                        ) : (
                            <>
                                {/* HP: daftar ringkas 3 baris (Nomor & Status -> Pembeli & Kanal -> Total & Waktu) */}
                                <ul className="divide-y divide-border-subtle border-t border-border-subtle sm:hidden">
                                    {recentOrders.slice(0, 6).map((o) => (
                                        <li key={o.id}>
                                            <Link
                                                href={`/orders/${o.id}`}
                                                className="flex items-start gap-3 px-4 py-3.5 active:bg-surface-muted"
                                            >
                                                <span
                                                    className="mt-1 h-10 w-1 shrink-0 rounded-full"
                                                    style={{
                                                        backgroundColor:
                                                            channelColorHex(
                                                                o.channel_code,
                                                            ),
                                                    }}
                                                />
                                                <div className="min-w-0 flex-1 space-y-1">
                                                    <div className="flex items-center justify-between gap-2">
                                                        <p className="truncate font-mono text-[13.5px] font-semibold text-navy">
                                                            {o.order_number}
                                                        </p>
                                                        <StatusPill
                                                            status={
                                                                o.status_unified
                                                            }
                                                            label={
                                                                o.status_label
                                                            }
                                                        />
                                                    </div>
                                                    <p className="truncate text-[14px] font-medium text-text-primary">
                                                        {o.buyer_name || "Pelanggan"}
                                                    </p>
                                                    <div className="flex items-baseline justify-between gap-2 pt-0.5 tabular-nums">
                                                        <p className="text-[12.5px] text-text-muted">
                                                            {formatDateTime(
                                                                o.ordered_at,
                                                            )}
                                                        </p>
                                                        <p className="shrink-0 text-[14.5px] font-semibold text-text-primary">
                                                            {formatRupiah(
                                                                o.gross_amount,
                                                            )}
                                                        </p>
                                                    </div>
                                                </div>
                                            </Link>
                                        </li>
                                    ))}
                                </ul>
                                <div className="hidden overflow-x-auto sm:block">
                                    <table className="w-full text-[13px]">
                                        <thead>
                                            <tr className="border-y border-border-subtle bg-surface-muted/60 text-left text-xs text-text-muted">
                                                <Th>Pesanan</Th>
                                                <Th className="hidden md:table-cell">
                                                    Pembeli
                                                </Th>
                                                <Th>Status</Th>
                                                <Th className="text-right">
                                                    Total
                                                </Th>
                                                <Th className="hidden text-right sm:table-cell">
                                                    Waktu
                                                </Th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            {recentOrders
                                                .slice(0, 7)
                                                .map((o) => (
                                                    <tr
                                                        key={o.id}
                                                        tabIndex={0}
                                                        onClick={() =>
                                                            router.visit(
                                                                `/orders/${o.id}`,
                                                            )
                                                        }
                                                        onKeyDown={(e) => {
                                                            if (
                                                                e.key ===
                                                                    "Enter" ||
                                                                e.key === " "
                                                            ) {
                                                                e.preventDefault();
                                                                router.visit(
                                                                    `/orders/${o.id}`,
                                                                );
                                                            }
                                                        }}
                                                        className="cursor-pointer border-b border-border-subtle last:border-b-0 hover:bg-surface-muted/50 focus-visible:bg-surface-muted/60 focus-visible:outline-none"
                                                    >
                                                        <td className="px-5 py-3">
                                                            <Link
                                                                href={`/orders/${o.id}`}
                                                                className="font-medium text-text-primary hover:text-navy"
                                                                onClick={(e) =>
                                                                    e.stopPropagation()
                                                                }
                                                            >
                                                                {o.order_number}
                                                            </Link>
                                                            <p className="mt-0.5 flex items-center gap-1.5 text-xs text-text-muted">
                                                                <span
                                                                    className="h-1.5 w-1.5 rounded-full"
                                                                    style={{
                                                                        backgroundColor:
                                                                            channelColorHex(
                                                                                o.channel_code,
                                                                            ),
                                                                    }}
                                                                />
                                                                {o.channel_name}
                                                            </p>
                                                        </td>
                                                        <td className="hidden px-5 py-3 text-text-primary md:table-cell">
                                                            {o.buyer_name}
                                                        </td>
                                                        <td className="px-5 py-3">
                                                            <StatusPill
                                                                status={
                                                                    o.status_unified
                                                                }
                                                                label={
                                                                    o.status_label
                                                                }
                                                            />
                                                        </td>
                                                        <td className="px-5 py-3 text-right font-medium text-text-primary tabular-nums">
                                                            {formatRupiah(
                                                                o.gross_amount,
                                                            )}
                                                        </td>
                                                        <td className="hidden px-5 py-3 text-right text-xs text-text-muted tabular-nums sm:table-cell">
                                                            {formatDateTime(
                                                                o.ordered_at,
                                                            )}
                                                        </td>
                                                    </tr>
                                                ))}
                                        </tbody>
                                    </table>
                                </div>
                            </>
                        )}
                    </Panel>

                    <div className="space-y-4 sm:space-y-5 lg:col-span-4 lg:space-y-6">
                        <Panel
                            title="Stok di bawah minimum"
                            action={
                                <PanelLink href="/inventory?filter=low_stock">
                                    Stok
                                </PanelLink>
                            }
                        >
                            {lowStockItems.length === 0 ? (
                                <Empty>Semua stok di atas batas minimum.</Empty>
                            ) : (
                                <ul className="divide-y divide-border-subtle">
                                    {lowStockItems.slice(0, 5).map((item) => (
                                        <li
                                            key={item.id}
                                            className="flex items-center justify-between gap-3 py-2.5 first:pt-0 last:pb-0"
                                        >
                                            <div className="min-w-0">
                                                <p className="truncate text-[13px] font-medium text-text-primary">
                                                    {item.name}
                                                </p>
                                                <p className="text-xs text-text-muted">
                                                    {item.accurate_code ||
                                                        item.sku}
                                                    {item.is_sellable === false
                                                        ? " · bahan kemas"
                                                        : ""}
                                                </p>
                                            </div>
                                            <div className="shrink-0 text-right tabular-nums">
                                                <p
                                                    className={`text-[13px] font-semibold ${
                                                        item.effective_stock <=
                                                        0
                                                            ? "text-danger"
                                                            : "text-text-primary"
                                                    }`}
                                                >
                                                    {item.effective_stock}{" "}
                                                    {(
                                                        item.unit ?? "pcs"
                                                    ).toLowerCase()}
                                                </p>
                                                <p className="text-xs text-text-muted">
                                                    min {item.safety_buffer}
                                                </p>
                                            </div>
                                        </li>
                                    ))}
                                </ul>
                            )}
                        </Panel>

                        <Panel
                            title="Produk terlaris"
                            action={
                                <PanelLink href="/sales-analytics">
                                    Analisis
                                </PanelLink>
                            }
                        >
                            {salesSnapshot &&
                                salesSnapshot.stock_risks.length > 0 && (
                                    <div className="mb-3.5 space-y-1.5 rounded-lg border border-amber-200 bg-[#FFFBEB] px-3.5 py-2.5">
                                        <p className="text-[12px] font-medium text-amber-900">
                                            Perkiraan stok habis menurut laju 7
                                            hari
                                        </p>
                                        {salesSnapshot.stock_risks.map((p) => (
                                            <div
                                                key={p.id}
                                                className="flex items-center justify-between gap-2 text-xs"
                                            >
                                                <span className="truncate text-text-primary">
                                                    {p.name}
                                                </span>
                                                <span
                                                    className={`shrink-0 font-semibold tabular-nums ${
                                                        (p.days_left ?? 99) <= 7
                                                            ? "text-danger"
                                                            : "text-amber-800"
                                                    }`}
                                                >
                                                    ±{p.days_left} hari
                                                </span>
                                            </div>
                                        ))}
                                    </div>
                                )}
                            {bestSellers.length === 0 ? (
                                <Empty>Belum ada produk terjual.</Empty>
                            ) : (
                                <ul className="space-y-3">
                                    {bestSellers.slice(0, 5).map((b) => (
                                        <li key={b.sku}>
                                            <div className="flex items-baseline justify-between gap-3 text-[13px]">
                                                <span className="truncate font-medium text-text-primary">
                                                    {b.product_name}
                                                </span>
                                                <span className="shrink-0 text-text-muted tabular-nums">
                                                    {b.qty} unit
                                                </span>
                                            </div>
                                            <div className="mt-1.5 h-1 overflow-hidden rounded-full bg-surface-muted">
                                                <div
                                                    className="h-full rounded-full bg-navy"
                                                    style={{
                                                        width: `${Math.round((b.qty / maxBestSellerQty) * 100)}%`,
                                                    }}
                                                />
                                            </div>
                                        </li>
                                    ))}
                                </ul>
                            )}
                        </Panel>
                    </div>
                </div>

                {/* Keuangan, pelanggan, tim */}
                <div className="grid grid-cols-1 items-start gap-4 sm:gap-5 lg:grid-cols-3 lg:gap-6">
                    {erpOverview && (
                        <Panel
                            title="Laba rugi"
                            description={PERIOD_PHRASE[period]}
                            action={
                                <PanelLink href="/finance">Keuangan</PanelLink>
                            }
                        >
                            <dl className="space-y-2.5 text-[13px]">
                                <Line
                                    label="Pendapatan bersih"
                                    value={formatRupiah(
                                        erpOverview.kpis.net_payout,
                                    )}
                                />
                                <Line
                                    label="HPP dan kemasan"
                                    value={`− ${formatRupiah(
                                        erpOverview.kpis.cogs_total +
                                            erpOverview.kpis.packaging_total,
                                    )}`}
                                    muted
                                />
                                <Line
                                    label="Beban operasional"
                                    value={`− ${formatRupiah(
                                        erpOverview.kpis.expenses_total,
                                    )}`}
                                    muted
                                />
                            </dl>
                            <div className="mt-3 flex items-baseline justify-between border-t border-border-subtle pt-3">
                                <span className="text-[13px] font-medium text-text-primary">
                                    Laba bersih
                                </span>
                                <span className="text-right">
                                    <span
                                        className={`block text-lg font-semibold tabular-nums ${
                                            erpOverview.kpis.net_profit < 0
                                                ? "text-danger"
                                                : "text-text-primary"
                                        }`}
                                    >
                                        {formatRupiah(
                                            erpOverview.kpis.net_profit,
                                        )}
                                    </span>
                                    <span className="text-xs text-text-muted tabular-nums">
                                        Margin{" "}
                                        {formatGrowth(
                                            erpOverview.kpis.net_margin_pct,
                                        ).replace("+", "")}
                                    </span>
                                </span>
                            </div>
                            <dl className="mt-4 space-y-2 border-t border-border-subtle pt-3 text-xs">
                                <Line
                                    label={`Penjualan belum lunas (${erpOverview.kpis.unpaid_sales_count})`}
                                    value={formatRupiah(
                                        erpOverview.kpis.unpaid_sales_amount,
                                    )}
                                    muted
                                />
                                <Line
                                    label={`PO maklon terbuka (${erpOverview.kpis.open_po_count})`}
                                    value={formatRupiah(
                                        erpOverview.kpis.open_po_total,
                                    )}
                                    muted
                                />
                            </dl>
                            {erpOverview.kpis.missing_cogs_skus > 0 && (
                                <p className="mt-3 flex items-start gap-1.5 rounded-lg bg-amber-50 px-2.5 py-2 text-xs text-amber-800">
                                    <AlertTriangle className="mt-px h-3.5 w-3.5 shrink-0" />
                                    HPP belum diisi untuk{" "}
                                    {erpOverview.kpis.missing_cogs_skus} produk,
                                    laba bisa terlihat lebih tinggi.
                                </p>
                            )}
                        </Panel>
                    )}

                    <Panel
                        title="Pelanggan"
                        description={`${kpis.total_customers.toLocaleString("id-ID")} total · ${kpis.active_vips} member VIP`}
                        action={
                            <PanelLink href="/customers">Pelanggan</PanelLink>
                        }
                    >
                        {rfmBreakdown.length === 0 ? (
                            <Empty>Belum ada data pelanggan.</Empty>
                        ) : (
                            <ul className="space-y-3">
                                {rfmBreakdown.map((seg) => (
                                    <li key={seg.value}>
                                        <div className="flex items-baseline justify-between text-[13px]">
                                            <span className="text-text-primary">
                                                {seg.label}
                                            </span>
                                            <span className="text-text-muted tabular-nums">
                                                {seg.count}
                                            </span>
                                        </div>
                                        <div className="mt-1.5 h-1.5 overflow-hidden rounded-full bg-surface-muted">
                                            <div
                                                className="h-full rounded-full bg-navy/80"
                                                style={{
                                                    width: `${Math.round((seg.count / rfmTotal) * 100)}%`,
                                                }}
                                            />
                                        </div>
                                    </li>
                                ))}
                            </ul>
                        )}
                        {kpis.pending_vips > 0 && (
                            <p className="mt-4 text-xs text-text-muted">
                                {kpis.pending_vips} pendaftaran member menunggu
                                verifikasi.
                            </p>
                        )}
                    </Panel>

                    <Panel
                        title="Tugas tim"
                        description={`${taskSummary.submitted} menunggu cek · ${taskSummary.in_progress} dikerjakan · ${taskSummary.revision} revisi`}
                        action={<PanelLink href="/tasks">Buka NOT</PanelLink>}
                    >
                        {dailyTasks.length === 0 ? (
                            <Empty>Belum ada tugas hari ini.</Empty>
                        ) : (
                            <ul className="divide-y divide-border-subtle">
                                {dailyTasks.slice(0, 5).map((t) => (
                                    <li key={t.id}>
                                        <Link
                                            href={`/tasks?task=${t.id}`}
                                            className="flex items-start justify-between gap-3 py-2.5 hover:text-navy"
                                        >
                                            <div className="min-w-0">
                                                <p className="truncate text-[13px] font-medium text-text-primary">
                                                    {t.title}
                                                </p>
                                                <p className="mt-0.5 text-xs text-text-muted">
                                                    {t.assignee_name} ·{" "}
                                                    {t.status_label}
                                                </p>
                                            </div>
                                            {t.messages_count > 0 && (
                                                <span className="inline-flex shrink-0 items-center gap-1 text-xs text-text-muted tabular-nums">
                                                    <MessageSquare className="h-3.5 w-3.5" />
                                                    {t.messages_count}
                                                </span>
                                            )}
                                        </Link>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </Panel>
                </div>

                {/* Rekap + catatan analisis */}
                <div className="grid grid-cols-1 items-start gap-4 sm:gap-5 lg:grid-cols-12 lg:gap-6">
                    <Panel
                        className="lg:col-span-8"
                        title="Rekap penjualan"
                        description={`Per periode ${GRANULARITY_OPTIONS.find((g) => g.key === granularity)?.label.toLowerCase()}, terbaru di atas`}
                        action={
                            <Segmented
                                options={GRANULARITY_OPTIONS}
                                value={granularity}
                                onChange={setGranularity}
                                label="Rentang rekap"
                                size="sm"
                            />
                        }
                        flush
                    >
                        {recapRows.length === 0 ? (
                            <Empty>Belum ada penjualan pada periode ini.</Empty>
                        ) : (
                            <>
                                <ul className="divide-y divide-border-subtle md:hidden">
                                    {recapRows.map((row) => (
                                        <li
                                            key={row.key}
                                            className="space-y-1.5 px-4 py-3 text-[13px] tabular-nums"
                                        >
                                            <div className="flex items-center justify-between gap-2">
                                                <span className="font-semibold text-text-primary">
                                                    {row.label}
                                                </span>
                                                <KpiDelta
                                                    value={row.growth_pct}
                                                />
                                            </div>
                                            <div className="flex items-center justify-between gap-2 text-[12px] text-text-muted">
                                                <span>
                                                    {row.orders_count} pesanan (
                                                    {row.units_sold} unit)
                                                </span>
                                                <span>
                                                    Kotor:{" "}
                                                    {formatRupiah(
                                                        row.gross_amount,
                                                    )}
                                                </span>
                                            </div>
                                            <div className="flex items-center justify-between gap-2 text-[12.5px]">
                                                <span className="text-text-muted">
                                                    Uang bersih
                                                </span>
                                                <span className="font-semibold text-text-primary">
                                                    {formatRupiah(
                                                        row.net_payout,
                                                    )}
                                                </span>
                                            </div>
                                        </li>
                                    ))}
                                    <li className="flex items-center justify-between gap-2 bg-surface-muted/60 px-4 py-3 text-[13px] font-semibold text-text-primary tabular-nums">
                                        <span>
                                            Total ({recapTotals.orders} order)
                                        </span>
                                        <span>
                                            {formatRupiah(recapTotals.net)}
                                        </span>
                                    </li>
                                </ul>
                                <div className="hidden overflow-x-auto md:block">
                                    <table className="w-full min-w-[560px] text-[13px] tabular-nums">
                                    <thead>
                                        <tr className="border-y border-border-subtle bg-surface-muted/60 text-xs text-text-muted">
                                            <Th className="text-left">
                                                Periode
                                            </Th>
                                            <Th className="text-right">
                                                Pesanan
                                            </Th>
                                            <Th className="text-right">Unit</Th>
                                            <Th className="text-right">
                                                Penjualan kotor
                                            </Th>
                                            <Th className="text-right">
                                                Uang bersih
                                            </Th>
                                            <Th className="text-right">
                                                Pertumbuhan
                                            </Th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {recapRows.map((row) => (
                                            <tr
                                                key={row.key}
                                                className="border-b border-border-subtle"
                                            >
                                                <td className="px-5 py-2.5 font-medium text-text-primary">
                                                    {row.label}
                                                </td>
                                                <td className="px-5 py-2.5 text-right">
                                                    {row.orders_count}
                                                </td>
                                                <td className="px-5 py-2.5 text-right">
                                                    {row.units_sold}
                                                </td>
                                                <td className="px-5 py-2.5 text-right text-text-primary">
                                                    {formatRupiah(
                                                        row.gross_amount,
                                                    )}
                                                </td>
                                                <td className="px-5 py-2.5 text-right text-text-primary">
                                                    {formatRupiah(
                                                        row.net_payout,
                                                    )}
                                                </td>
                                                <td className="px-5 py-2.5 text-right">
                                                    <KpiDelta
                                                        value={row.growth_pct}
                                                    />
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                    <tfoot>
                                        <tr className="font-semibold text-text-primary">
                                            <td className="px-5 py-3">Total</td>
                                            <td className="px-5 py-3 text-right">
                                                {recapTotals.orders}
                                            </td>
                                            <td className="px-5 py-3 text-right">
                                                {recapTotals.units}
                                            </td>
                                            <td className="px-5 py-3 text-right">
                                                {formatRupiah(
                                                    recapTotals.gross,
                                                )}
                                            </td>
                                            <td className="px-5 py-3 text-right">
                                                {formatRupiah(recapTotals.net)}
                                            </td>
                                            <td />
                                        </tr>
                                    </tfoot>
                                </table>
                                </div>
                            </>
                        )}
                    </Panel>

                    <Panel
                        className="lg:col-span-4"
                        title="Catatan analisis"
                        description={
                            summary.provider === "local"
                                ? "Dihitung otomatis dari data penjualan"
                                : `Dibuat dengan ${summary.provider}`
                        }
                        action={
                            <div className="flex flex-wrap items-center gap-3">
                                <button
                                    type="button"
                                    onClick={() =>
                                        openAssistantPanel({
                                            expand: true,
                                            prompt: "Bandingkan seluruh platform (Website, TikTok, Shopee, Meta) beserta diagram dan 3 prioritas keputusan minggu ini",
                                        })
                                    }
                                    className="inline-flex items-center gap-1 text-[13px] font-medium text-navy transition-colors duration-150 hover:underline"
                                >
                                    Bedah di Asisten AI
                                </button>
                                <button
                                    type="button"
                                    onClick={refreshSummary}
                                    disabled={loadingSummary}
                                    className="inline-flex items-center gap-1.5 text-[13px] font-medium text-text-secondary transition-colors duration-150 hover:text-navy hover:underline disabled:opacity-50"
                                >
                                    <RefreshCw
                                        className={`h-3.5 w-3.5 ${loadingSummary ? "animate-spin" : ""}`}
                                    />
                                    Perbarui
                                </button>
                            </div>
                        }
                    >
                        <div className="junso-prose">
                            {summaryError && (
                                <p
                                    role="alert"
                                    className="mb-3 rounded-lg border border-danger/30 bg-rose-50 px-3 py-2 text-[12.5px] font-medium text-danger"
                                >
                                    {summaryError}
                                </p>
                            )}
                            <p className="text-[14px] leading-relaxed font-medium text-text-primary">
                                {summary.headline}
                            </p>
                            {Array.isArray(summary.highlights) &&
                                summary.highlights.length > 0 && (
                                    <ul className="mt-3 space-y-2 text-[13.5px] leading-relaxed text-text-secondary">
                                        {summary.highlights.map((h, i) => (
                                            <li key={i} className="flex gap-2.5">
                                                <span className="mt-2 h-1.5 w-1.5 shrink-0 rounded-full bg-navy/50" />
                                                <span>{h}</span>
                                            </li>
                                        ))}
                                    </ul>
                                )}
                            {Array.isArray(summary.action_items) &&
                                summary.action_items.length > 0 && (
                                    <div className="mt-4 border-t border-border-subtle pt-3.5">
                                        <p className="text-[12px] font-medium text-text-muted">
                                            Langkah yang disarankan
                                        </p>
                                        <ol className="mt-2 space-y-1.5 text-[13.5px] leading-relaxed text-text-primary">
                                            {summary.action_items.map((a, i) => (
                                                <li key={i} className="flex gap-2">
                                                    <span className="font-medium text-text-muted tabular-nums">
                                                        {i + 1}.
                                                    </span>
                                                    <span>{a}</span>
                                                </li>
                                            ))}
                                        </ol>
                                    </div>
                                )}
                        </div>
                    </Panel>
                </div>

                        <DailyBriefingCard role="owner" />
                        <DataReminders />
                    </div>
                )}
            </div>
        </>
    );
}

/* ------------------------------------------------------------------ */
/* Komponen kecil halaman ini                                          */
/* ------------------------------------------------------------------ */

function Segmented<T extends string>({
    options,
    value,
    onChange,
    label,
    size = "md",
    stretch = false,
}: {
    options: Array<{ key: T; label: string }>;
    value: T;
    onChange: (next: T) => void;
    label: string;
    size?: "sm" | "md";
    /** Penuh selebar layar di HP, tiap pilihan sama lebar. */
    stretch?: boolean;
}) {
    const dense = options.length >= 4;
    return (
        <div
            role="radiogroup"
            aria-label={label}
            className={`no-scrollbar max-w-full overflow-x-auto rounded-lg border border-border-subtle bg-surface-muted p-0.5 ${
                size === "sm" ? "h-9 sm:h-8" : "h-10 sm:h-9"
            } ${
                stretch && !dense
                    ? "flex w-full *:flex-1 *:shrink-0 sm:inline-flex sm:w-auto sm:*:flex-none"
                    : dense
                      ? "flex w-full *:shrink-0 sm:inline-flex sm:w-auto"
                      : "inline-flex *:shrink-0"
            }`}
        >
            {options.map((opt) => {
                const active = opt.key === value;
                return (
                    <button
                        key={opt.key}
                        type="button"
                        role="radio"
                        aria-checked={active}
                        onClick={() => onChange(opt.key)}
                        className={`rounded-[6px] font-medium whitespace-nowrap transition-colors duration-150 ${
                            size === "sm"
                                ? "px-2 text-[12px] sm:px-2.5"
                                : dense
                                  ? "px-2 text-[12px] sm:px-2.5 sm:text-[13px]"
                                  : "px-2.5 text-[13px]"
                        } ${
                            active
                                ? "border border-border-subtle bg-surface text-text-primary"
                                : "border border-transparent text-text-muted hover:text-text-primary"
                        }`}
                    >
                        {opt.label}
                    </button>
                );
            })}
        </div>
    );
}

function Panel({
    title,
    description,
    action,
    children,
    className = "",
    flush = false,
}: {
    title: string;
    description?: string;
    action?: React.ReactNode;
    children: React.ReactNode;
    className?: string;
    flush?: boolean;
}) {
    return (
        <section
            className={`min-w-0 rounded-[10px] border border-border-subtle bg-surface ${className}`}
        >
            <header className="flex flex-wrap items-start justify-between gap-3 px-4 pt-4 pb-3 sm:px-5 sm:pt-5 sm:pb-3.5 lg:px-6">
                <div className="min-w-0">
                    <h2 className="text-[16px] leading-snug font-semibold tracking-[-0.015em] text-text-primary">
                        {title}
                    </h2>
                    {description && (
                        <p className="mt-0.5 text-[12.5px] text-text-muted">
                            {description}
                        </p>
                    )}
                </div>
                {action && <div className="min-w-0 max-w-full shrink-0">{action}</div>}
            </header>
            <div className={flush ? "pb-1" : "px-4 pb-4 sm:px-5 sm:pb-5 lg:px-6 lg:pb-6"}>
                {children}
            </div>
        </section>
    );
}

function PanelLink({
    href,
    children,
}: {
    href: string;
    children: React.ReactNode;
}) {
    return (
        <Link
            href={href}
            className="inline-flex items-center gap-0.5 text-[13px] font-medium text-navy hover:underline"
        >
            {children}
            <ChevronRight className="h-3.5 w-3.5" />
        </Link>
    );
}

function Th({
    children,
    className = "",
}: {
    children?: React.ReactNode;
    className?: string;
}) {
    return (
        <th
            className={`px-5 py-2.5 font-medium whitespace-nowrap ${className}`}
        >
            {children}
        </th>
    );
}

function StatusPill({ status, label }: { status: string; label: string }) {
    return (
        <span
            className={`inline-flex items-center rounded-md border px-2 py-0.5 text-xs font-medium whitespace-nowrap ${statusBadgeClass(status)}`}
        >
            {label}
        </span>
    );
}

function Stat({ label, value }: { label: string; value: string }) {
    return (
        <div>
            <dt className="text-xs text-text-muted">{label}</dt>
            <dd className="font-medium text-text-primary tabular-nums">
                {value}
            </dd>
        </div>
    );
}

function Line({
    label,
    value,
    muted = false,
}: {
    label: string;
    value: string;
    muted?: boolean;
}) {
    return (
        <div className="flex items-baseline justify-between gap-3">
            <dt className="text-text-muted">{label}</dt>
            <dd
                className={`tabular-nums ${muted ? "text-text-muted" : "font-medium text-text-primary"}`}
            >
                {value}
            </dd>
        </div>
    );
}

function Empty({ children }: { children: React.ReactNode }) {
    return (
        <p className="px-5 py-6 text-center text-[13px] text-text-muted">
            {children}
        </p>
    );
}
