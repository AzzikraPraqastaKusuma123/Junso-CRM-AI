import { Head, Link, router, usePage } from "@inertiajs/react";
import {
    AlertTriangle,
    ArrowDownRight,
    ArrowUpRight,
    Banknote,
    CheckCircle2,
    ChevronRight,
    Download,
    MessageSquare,
    Printer,
    Receipt,
    RefreshCw,
    ShoppingBag,
    Wallet,
} from "lucide-react";
import { useState } from "react";
import { DualTrendAreaChart } from "@/components/charts";
import { DailyBriefingCard } from "@/components/daily-briefing-card";
import type { SalesSnapshot } from "@/components/sales-snapshot";
import { LiveMonitorCard } from "@/components/live-monitor";
import type { LiveMonitorData } from "@/components/live-monitor";
import { RoleOnboardingChecklist } from "@/components/ui";
import {
    channelColorHex,
    formatDateTime,
    formatGrowth,
    formatRupiah,
    formatRupiahCompact,
    statusBadgeClass,
} from "@/lib/format";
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

    const [granularity, setGranularity] =
        useState<ReportGranularity>("monthly");
    const [chartType, setChartType] = useState<"line" | "bar">("line");
    const [summary, setSummary] = useState<ExecutiveSummary>(initialSummary);
    const [loadingSummary, setLoadingSummary] = useState(false);
    const [syncing, setSyncing] = useState(false);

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

    const syncOrders = () => {
        router.post(
            "/orders/sync-all",
            {},
            {
                preserveScroll: true,
                onStart: () => setSyncing(true),
                onFinish: () => setSyncing(false),
            },
        );
    };

    const refreshSummary = async () => {
        setLoadingSummary(true);
        try {
            const token =
                document
                    .querySelector('meta[name="csrf-token"]')
                    ?.getAttribute("content") ?? "";
            const res = await fetch("/ai-summary", {
                method: "POST",
                headers: {
                    "Content-Type": "application/json",
                    Accept: "application/json",
                    "X-CSRF-TOKEN": token,
                    "X-Requested-With": "XMLHttpRequest",
                },
                body: JSON.stringify({ period }),
            });
            if (res.ok) {
                setSummary((await res.json()) as ExecutiveSummary);
            }
        } finally {
            setLoadingSummary(false);
        }
    };

    const firstName = (auth.user?.name ?? "").split(" ")[0];

    return (
        <>
            <Head title="Ringkasan" />

            <div className="space-y-5">
                <RoleOnboardingChecklist role="owner" />
                {/* Header */}
                <div className="flex flex-col gap-4 xl:flex-row xl:items-end xl:justify-between">
                    <div>
                        <h1 className="text-[22px] font-semibold tracking-tight text-text-primary">
                            Ringkasan
                        </h1>
                        <p className="mt-1 text-[13px] text-text-muted">
                            {firstName ? `Halo ${firstName}. ` : ""}
                            Performa penjualan semua toko,{" "}
                            {PERIOD_PHRASE[period]}.
                        </p>
                    </div>
                    <div className="flex flex-wrap items-center gap-2">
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
                                className={`${btnSecondary} justify-center`}
                            >
                                <Download className="h-4 w-4" />
                                Ekspor
                            </a>
                            <Link
                                href={`/reports/executive-print?period=${period}`}
                                className={`${btnSecondary} justify-center`}
                            >
                                <Printer className="h-4 w-4" />
                                Cetak PDF
                            </Link>
                            <button
                                type="button"
                                onClick={syncOrders}
                                disabled={syncing}
                                className={`${btnPrimary} col-span-2 justify-center sm:col-span-1`}
                            >
                                <RefreshCw
                                    className={`h-4 w-4 ${syncing ? "animate-spin" : ""}`}
                                />
                                {syncing ? "Menyinkronkan" : "Sinkron pesanan"}
                            </button>
                        </div>
                    </div>
                </div>

                {/* KPI utama */}
                <section
                    aria-label="Indikator utama"
                    className="grid grid-cols-2 gap-3 lg:grid-cols-4"
                >
                    <Kpi
                        label="Penjualan kotor"
                        value={formatRupiah(kpis.gross_revenue)}
                        growth={comparison?.growth_pct ?? null}
                        icon={Wallet}
                        accent="navy"
                        hint={
                            comparison
                                ? `vs ${formatRupiahCompact(comparison.prev_gross)} periode lalu`
                                : `${kpis.total_orders} pesanan dibayar`
                        }
                    />
                    <Kpi
                        label="Uang bersih"
                        value={formatRupiah(kpis.net_payout)}
                        icon={Banknote}
                        accent="emerald"
                        hint={`Biaya platform ${formatRupiahCompact(kpis.platform_fees)}`}
                    />
                    <Kpi
                        label="Pesanan"
                        value={kpis.total_orders.toLocaleString("id-ID")}
                        icon={ShoppingBag}
                        accent="indigo"
                        hint={`${kpis.total_units.toLocaleString("id-ID")} unit · ${kpis.cancelled_count} batal`}
                    />
                    <Kpi
                        label="Rata-rata per pesanan"
                        value={formatRupiah(kpis.avg_order_value)}
                        icon={Receipt}
                        accent="slate"
                        hint={`${kpis.total_customers.toLocaleString("id-ID")} pelanggan · ${kpis.active_vips} VIP`}
                    />
                </section>

                {/* Laporan dan Strategi AI Harian */}
                <DailyBriefingCard role="owner" />

                {/* Perlu tindakan */}
                <section
                    aria-label="Perlu tindakan"
                    className="grid grid-cols-2 gap-2.5 lg:grid-cols-4"
                >
                    <ActionCell
                        href="/orders?status=ready_to_ship"
                        label="Siap dikirim"
                        value={kpis.ready_to_ship}
                        unit="paket"
                    />
                    <ActionCell
                        href="/orders?status=unpaid"
                        label="Belum dibayar"
                        value={kpis.unpaid_count}
                        unit="pesanan"
                    />
                    <ActionCell
                        href="/inventory?filter=low_stock"
                        label="Stok minimum"
                        value={kpis.low_stock_count}
                        unit="item"
                        tone="danger"
                    />
                    <ActionCell
                        href="/tasks"
                        label="Laporan staf"
                        value={taskSummary.submitted}
                        unit="tugas"
                    />
                </section>

                {liveMonitor && <LiveMonitorCard initial={liveMonitor} />}

                {/* Tren + kanal */}
                <div className="grid grid-cols-1 items-start gap-5 xl:grid-cols-3">
                    <Panel
                        className="xl:col-span-2"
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
                        title="Penjualan per toko"
                        description={`Porsi penjualan kotor, ${PERIOD_PHRASE[period]}`}
                        action={<PanelLink href="/orders">Pesanan</PanelLink>}
                    >
                        <ul className="space-y-4">
                            {channelBreakdown.map((ch) => {
                                const share = Math.round(
                                    (ch.gross_amount / channelTotal) * 100,
                                );
                                const connected =
                                    ch.code === "web_junso" ||
                                    ch.is_api_configured;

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
                                                {!connected && (
                                                    <span className="shrink-0 text-[11px] text-text-muted">
                                                        · belum terhubung
                                                    </span>
                                                )}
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
                                <div className="flex flex-wrap items-center justify-between gap-2">
                                    <p
                                        title={webOverview.source_url}
                                        className="text-xs font-medium text-text-muted"
                                    >
                                        {webOverview.connection_label ||
                                            "Website junso.id"}
                                    </p>
                                    <span
                                        className={`rounded-full border px-2 py-0.5 text-[11px] font-semibold ${
                                            webOverview.connection_ok !==
                                                false &&
                                            (webOverview.failed_logs_24h ??
                                                0) === 0
                                                ? "border-emerald-200 bg-emerald-50 text-emerald-700"
                                                : "border-amber-200 bg-amber-50 text-amber-800"
                                        }`}
                                    >
                                        {webOverview.connection_ok !== false
                                            ? "Terhubung"
                                            : "Perlu Sinkron"}{" "}
                                        · {webOverview.failed_logs_24h ?? 0}{" "}
                                        Error
                                    </span>
                                </div>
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
                                <div className="mt-3 flex items-center justify-between gap-2 text-xs text-text-muted">
                                    <span>
                                        Sinkron terakhir{" "}
                                        {formatDateTime(
                                            webOverview.last_synced_at,
                                        )}
                                    </span>
                                    <button
                                        type="button"
                                        disabled={syncing}
                                        onClick={syncOrders}
                                        className="font-semibold text-navy hover:underline disabled:opacity-60"
                                    >
                                        {syncing
                                            ? "Menyinkronkan..."
                                            : "Perbarui"}
                                    </button>
                                </div>
                            </div>
                        )}
                    </Panel>
                </div>

                {/* Pesanan terbaru + stok */}
                <div className="grid grid-cols-1 items-start gap-5 xl:grid-cols-3">
                    <Panel
                        className="xl:col-span-2"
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
                                {/* HP: daftar ringkas, bukan tabel yang terpotong */}
                                <ul className="divide-y divide-border-subtle border-t border-border-subtle sm:hidden">
                                    {recentOrders.slice(0, 6).map((o) => (
                                        <li key={o.id}>
                                            <Link
                                                href={`/orders/${o.id}`}
                                                className="flex items-center gap-3 px-4 py-3 active:bg-surface-muted"
                                            >
                                                <span
                                                    className="h-8 w-1 shrink-0 rounded-full"
                                                    style={{
                                                        backgroundColor:
                                                            channelColorHex(
                                                                o.channel_code,
                                                            ),
                                                    }}
                                                />
                                                <div className="min-w-0 flex-1">
                                                    <div className="flex items-center justify-between gap-2">
                                                        <p className="truncate text-[13px] font-medium text-text-primary">
                                                            {o.buyer_name ||
                                                                o.order_number}
                                                        </p>
                                                        <p className="shrink-0 text-[13px] font-semibold text-text-primary tabular-nums">
                                                            {formatRupiah(
                                                                o.gross_amount,
                                                            )}
                                                        </p>
                                                    </div>
                                                    <div className="mt-0.5 flex items-center justify-between gap-2">
                                                        <p className="truncate text-xs text-text-muted tabular-nums">
                                                            {o.order_number} ·{" "}
                                                            {formatDateTime(
                                                                o.ordered_at,
                                                            )}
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
                                                        onClick={() =>
                                                            router.visit(
                                                                `/orders/${o.id}`,
                                                            )
                                                        }
                                                        className="cursor-pointer border-b border-border-subtle last:border-b-0 hover:bg-surface-muted/50"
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

                    <div className="space-y-5">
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
                                    <div className="mb-3 space-y-1 rounded-xl border border-amber-200 bg-amber-50/60 px-3 py-2">
                                        <p className="text-[11px] font-semibold text-amber-800">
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
                <div className="grid grid-cols-1 items-start gap-5 lg:grid-cols-3">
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
                                        <div className="mt-1.5 h-1 overflow-hidden rounded-full bg-surface-muted">
                                            <div
                                                className="h-full rounded-full bg-indigo-400"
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
                                            href="/tasks"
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
                <div className="grid grid-cols-1 items-start gap-5 xl:grid-cols-3">
                    <Panel
                        className="xl:col-span-2"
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
                            <div className="overflow-x-auto">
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
                                                    <Growth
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
                        )}
                    </Panel>

                    <Panel
                        title="Catatan analisis"
                        description={
                            summary.provider === "local"
                                ? "Dihitung otomatis dari data penjualan"
                                : `Dibuat dengan ${summary.provider}`
                        }
                        action={
                            <button
                                type="button"
                                onClick={refreshSummary}
                                disabled={loadingSummary}
                                className="inline-flex items-center gap-1 text-[13px] font-medium text-navy hover:underline disabled:opacity-50"
                            >
                                <RefreshCw
                                    className={`h-3.5 w-3.5 ${loadingSummary ? "animate-spin" : ""}`}
                                />
                                Perbarui
                            </button>
                        }
                    >
                        <p className="text-[13px] leading-relaxed font-medium text-text-primary">
                            {summary.headline}
                        </p>
                        {summary.highlights.length > 0 && (
                            <ul className="mt-3 space-y-2 text-[13px] leading-relaxed text-text-muted">
                                {summary.highlights.map((h, i) => (
                                    <li key={i} className="flex gap-2">
                                        <span className="mt-2 h-1 w-1 shrink-0 rounded-full bg-text-muted" />
                                        {h}
                                    </li>
                                ))}
                            </ul>
                        )}
                        {summary.action_items.length > 0 && (
                            <div className="mt-4 border-t border-border-subtle pt-3">
                                <p className="text-xs font-medium text-text-muted">
                                    Langkah yang disarankan
                                </p>
                                <ol className="mt-2 space-y-1.5 text-[13px] text-text-primary">
                                    {summary.action_items.map((a, i) => (
                                        <li key={i} className="flex gap-2">
                                            <span className="text-text-muted tabular-nums">
                                                {i + 1}.
                                            </span>
                                            {a}
                                        </li>
                                    ))}
                                </ol>
                            </div>
                        )}
                    </Panel>
                </div>
            </div>
        </>
    );
}

/* ------------------------------------------------------------------ */
/* Komponen kecil halaman ini                                          */
/* ------------------------------------------------------------------ */

const btnPrimary =
    "inline-flex h-9 items-center justify-center gap-1.5 rounded-xl bg-navy px-3.5 text-[13px] font-medium whitespace-nowrap text-white shadow-xs transition-all duration-150 hover:bg-navy-hover hover:shadow-sm active:scale-[0.98] disabled:opacity-60";
const btnSecondary =
    "inline-flex h-9 items-center justify-center gap-1.5 rounded-xl border border-border-subtle bg-surface px-3.5 text-[13px] font-medium whitespace-nowrap text-text-primary shadow-xs transition-all duration-150 hover:border-navy/30 hover:bg-surface-muted/60 active:scale-[0.98]";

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
    return (
        <div
            role="radiogroup"
            aria-label={label}
            className={`no-scrollbar max-w-full overflow-x-auto rounded-lg border border-border-subtle bg-surface-muted/70 p-0.5 ${
                size === "sm" ? "h-8" : "h-9"
            } ${stretch ? "flex w-full *:shrink-0 sm:inline-flex sm:w-auto sm:*:flex-none" : "inline-flex *:shrink-0"}`}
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
                        className={`rounded-md px-2.5 font-medium whitespace-nowrap transition-colors ${
                            size === "sm" ? "text-xs" : "text-[13px]"
                        } ${
                            active
                                ? "bg-surface text-text-primary shadow-xs ring-1 ring-border-subtle"
                                : "text-text-muted hover:text-text-primary"
                        }`}
                    >
                        {opt.label}
                    </button>
                );
            })}
        </div>
    );
}

function Kpi({
    label,
    value,
    hint,
    growth = null,
    icon: Icon,
    accent = "navy",
}: {
    label: string;
    value: string;
    hint?: string;
    growth?: number | null;
    icon?: React.ComponentType<{ className?: string }>;
    accent?: "navy" | "emerald" | "indigo" | "slate";
}) {
    const accentCls: Record<string, string> = {
        navy: "bg-navy/[0.08] text-navy ring-navy/10",
        emerald: "bg-emerald-50 text-emerald-700 ring-emerald-200/70",
        indigo: "bg-indigo-50 text-indigo-700 ring-indigo-200/70",
        slate: "bg-surface-muted text-text-muted ring-border-subtle",
    };

    return (
        <div className="group min-w-0 rounded-2xl border border-border-subtle/90 bg-surface p-3.5 shadow-xs transition-all duration-150 hover:border-navy/25 hover:shadow-sm sm:p-5">
            <div className="flex items-center justify-between gap-2">
                <p className="truncate text-[12px] font-medium text-text-muted sm:text-[12.5px]">
                    {label}
                </p>
                {Icon && (
                    <span
                        className={`inline-flex h-6.5 w-6.5 shrink-0 items-center justify-center rounded-lg ring-1 transition-transform duration-150 group-hover:scale-105 sm:h-7 sm:w-7 ${accentCls[accent]}`}
                    >
                        <Icon className="h-3.5 w-3.5" />
                    </span>
                )}
            </div>
            <div className="mt-1.5 flex flex-wrap items-baseline gap-x-2 gap-y-1 sm:mt-2">
                <p className="break-words text-[17px] leading-snug font-bold tracking-tight text-text-primary tabular-nums sm:text-[23px]">
                    {value}
                </p>
                {growth !== null && <Growth value={growth} />}
            </div>
            {hint && (
                <p className="mt-1 truncate text-[11px] text-text-muted sm:mt-1.5 sm:text-[11.5px]">
                    {hint}
                </p>
            )}
        </div>
    );
}

function Growth({ value }: { value: number | null }) {
    if (value === null || value === undefined) {
        return <span className="text-xs text-text-muted">—</span>;
    }
    const up = value >= 0;
    const Icon = up ? ArrowUpRight : ArrowDownRight;
    return (
        <span
            className={`inline-flex items-center gap-0.5 rounded-full px-2 py-0.5 text-[11px] font-semibold tabular-nums ring-1 ${
                up
                    ? "bg-emerald-50 text-emerald-700 ring-emerald-200/70"
                    : "bg-rose-50 text-rose-700 ring-rose-200/70"
            }`}
        >
            <Icon className="h-3 w-3" />
            {formatGrowth(value).replace("+", "")}
        </span>
    );
}

function ActionCell({
    href,
    label,
    value,
    unit,
    tone = "default",
}: {
    href: string;
    label: string;
    value: number;
    unit: string;
    tone?: "default" | "danger";
}) {
    const attention = value > 0;
    const isDanger = attention && tone === "danger";
    const isWarn = attention && tone !== "danger";

    return (
        <Link
            href={href}
            className={`group flex items-center justify-between gap-3 rounded-2xl border px-4 py-3.5 shadow-2xs transition-all duration-150 hover:shadow-xs sm:px-5 ${
                isDanger
                    ? "border-rose-200/90 bg-rose-50/45 hover:border-rose-300 hover:bg-rose-50/80"
                    : isWarn
                      ? "border-amber-200/90 bg-amber-50/35 hover:border-amber-300 hover:bg-amber-50/70"
                      : "border-border-subtle/90 bg-surface hover:border-navy/25 hover:bg-surface-muted/40"
            }`}
        >
            <div className="min-w-0">
                <p className="truncate text-[11.5px] font-medium text-text-muted">
                    {label}
                </p>
                <p className="mt-1 flex items-center gap-2 text-[16px] font-bold text-text-primary tabular-nums">
                    {attention ? (
                        <span
                            className={`h-2 w-2 shrink-0 rounded-full ${
                                isDanger ? "bg-rose-500" : "bg-amber-500"
                            }`}
                        />
                    ) : (
                        <CheckCircle2 className="h-3.5 w-3.5 shrink-0 text-emerald-500" />
                    )}
                    <span className={isDanger ? "text-rose-700" : ""}>
                        {value}
                    </span>{" "}
                    <span className="text-xs font-normal text-text-muted">
                        {unit}
                    </span>
                </p>
            </div>
            <ChevronRight className="h-4 w-4 shrink-0 text-text-muted transition-transform group-hover:translate-x-0.5 group-hover:text-navy" />
        </Link>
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
            className={`min-w-0 rounded-2xl border border-border-subtle/90 bg-surface shadow-xs transition-shadow duration-200 hover:shadow-sm ${className}`}
        >
            <header className="flex flex-wrap items-start justify-between gap-3 px-5 pt-4.5 pb-3.5">
                <div className="min-w-0">
                    <h2 className="text-[15px] font-semibold tracking-tight text-text-primary">
                        {title}
                    </h2>
                    {description && (
                        <p className="mt-0.5 text-xs text-text-muted">
                            {description}
                        </p>
                    )}
                </div>
                {action && <div className="shrink-0">{action}</div>}
            </header>
            <div className={flush ? "pb-1" : "px-5 pb-5"}>{children}</div>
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
