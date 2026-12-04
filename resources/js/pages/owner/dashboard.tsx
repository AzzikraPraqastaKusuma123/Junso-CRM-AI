import { Head, Link, router, usePage } from '@inertiajs/react';
import {
    ArrowDownRight,
    ArrowUpRight,
    BarChart3,
    Boxes,
    ClipboardCheck,
    Download,
    MessageSquare,
    RefreshCw,
    ShieldCheck,
    ShoppingBag,
    Users,
} from 'lucide-react';
import { useState } from 'react';
import {
    ChannelShareDonut,
    DualTrendAreaChart,
    MiniSparkline,
} from '@/components/charts';
import { PageHeader, SectionCard, WorkflowStepsBar } from '@/components/ui';
import {
    channelBadgeClass,
    formatDateTime,
    formatGrowth,
    formatRupiah,
    formatRupiahCompact,
    rfmBadgeClass,
    statusBadgeClass,
} from '@/lib/format';
import type {
    DailyTaskPreview,
    DashboardPeriod,
    ExecutiveSummary,
    PeriodComparison,
    PeriodReportRow,
    ReportGranularity,
    SharedProps,
} from '@/types';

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
        products_breakdown?: Array<{
            id: number;
            master_sku_id: number;
            sku: string;
            accurate_code: string | null;
            name: string;
            variant_name: string | null;
            price: number;
            web_stock: number;
            warehouse_stock: number;
            is_bundle: boolean;
            sync_stock: boolean;
        }>;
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
        catalogSummary,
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
        useState<ReportGranularity>('monthly');
    const [chartType, setChartType] = useState<'line' | 'bar'>('line');
    const [summary, setSummary] = useState<ExecutiveSummary>(initialSummary);
    const [loadingSummary, setLoadingSummary] = useState(false);
    const [syncingWeb, setSyncingWeb] = useState(false);

    const handleSyncWeb = () => {
        router.post(
            '/orders/sync-all',
            {},
            {
                preserveScroll: true,
                onStart: () => setSyncingWeb(true),
                onFinish: () => setSyncingWeb(false),
            },
        );
    };

    const activeRows = reports[granularity] ?? [];
    const maxRowGross = Math.max(1, ...activeRows.map((r) => r.gross_amount));
    const maxBestSellerQty = Math.max(1, ...bestSellers.map((b) => b.qty));

    const totals = activeRows.reduce(
        (acc, row) => ({
            orders: acc.orders + row.orders_count,
            units: acc.units + row.units_sold,
            web: acc.web + row.channels.web_junso.gross,
            shopee: acc.shopee + row.channels.shopee.gross,
            tiktok: acc.tiktok + row.channels.tiktok.gross,
            gross: acc.gross + row.gross_amount,
            net: acc.net + row.net_payout,
        }),
        { orders: 0, units: 0, web: 0, shopee: 0, tiktok: 0, gross: 0, net: 0 },
    );

    const grossSeries =
        activeRows.length > 0
            ? activeRows.map((r) => r.gross_amount)
            : [0, kpis.gross_revenue];
    const orderSeries =
        activeRows.length > 0
            ? activeRows.map((r) => r.orders_count)
            : [0, kpis.total_orders];
    const unitSeries =
        activeRows.length > 0
            ? activeRows.map((r) => r.units_sold)
            : [0, kpis.total_units];
    const netSeries =
        activeRows.length > 0
            ? activeRows.map((r) => r.net_payout)
            : [0, kpis.net_payout];

    const refreshAiSummary = async () => {
        setLoadingSummary(true);
        try {
            const token =
                document
                    .querySelector('meta[name="csrf-token"]')
                    ?.getAttribute('content') ?? '';
            const res = await fetch('/ai-summary', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': token,
                    'X-Requested-With': 'XMLHttpRequest',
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

    const setPeriodFilter = (next: DashboardPeriod) => {
        router.get(
            '/owner',
            { period: next },
            { preserveState: true, replace: true },
        );
    };

    const granularityLabel =
        granularity === 'daily'
            ? 'Harian'
            : granularity === 'yearly'
              ? 'Tahunan'
              : 'Bulanan';

    const mobileHeroGrowth =
        periodComparison?.[granularity]?.growth_pct ?? null;

    return (
        <>
            <Head title="Beranda Owner" />

            <div className="space-y-3.5">
                {/* Desktop Header */}
                <div className="hidden lg:block">
                    <PageHeader
                        title="Beranda Penjualan"
                        actions={
                            <>
                                <a
                                    href={`/reports/export?mode=${granularity}&period=${period}`}
                                    className="inline-flex items-center gap-1.5 rounded-xl border border-border-subtle bg-surface px-3.5 py-2 text-xs font-semibold text-text-primary hover:border-navy hover:text-navy"
                                >
                                    <Download className="h-3.5 w-3.5" />
                                    CSV {granularityLabel}
                                </a>
                                <Link
                                    href="/tasks"
                                    className="inline-flex items-center gap-1.5 rounded-xl border border-indigo-200 bg-indigo-50/70 px-3.5 py-2 text-xs font-bold text-navy hover:bg-indigo-100/70"
                                >
                                    <ClipboardCheck className="h-3.5 w-3.5" />
                                    Tugas ({taskSummary.submitted})
                                </Link>
                                <button
                                    type="button"
                                    onClick={() =>
                                        router.post('/orders/sync-all')
                                    }
                                    className="inline-flex items-center gap-1.5 rounded-xl bg-navy px-4 py-2 text-xs font-semibold text-white hover:bg-navy-hover"
                                >
                                    <RefreshCw className="h-3.5 w-3.5" />
                                    Sync Order
                                </button>
                            </>
                        }
                    />
                </div>

                {/* Mobile Ringkas (< lg) */}
                <div className="min-w-0 space-y-4 lg:hidden">
                    <div className="flex flex-wrap items-center justify-between gap-2">
                        <div className="min-w-0">
                            <p className="text-xs font-medium text-text-muted">
                                Pemilik Toko · {auth.user?.name}
                            </p>
                            <h1 className="text-xl font-bold tracking-tight text-text-primary">
                                Ringkasan Toko
                            </h1>
                        </div>
                        <button
                            type="button"
                            onClick={() => router.post('/orders/sync-all')}
                            className="inline-flex items-center gap-1.5 rounded-xl border border-border-subtle bg-surface px-3 py-2 text-xs font-semibold text-navy"
                        >
                            <RefreshCw className="h-3.5 w-3.5" />
                            Perbarui
                        </button>
                    </div>

                    <div className="rounded-2xl border border-indigo-900/15 bg-navy p-5 text-white">
                        <div className="flex items-center justify-between gap-2">
                            <span className="text-xs font-medium text-white/85">
                                Penjualan Kotor ({granularityLabel})
                            </span>
                            <div className="inline-flex rounded-full bg-white/15 p-0.5 text-[10px] font-semibold">
                                {(
                                    [
                                        { key: 'daily', label: 'Hari' },
                                        { key: 'monthly', label: 'Bulan' },
                                        { key: 'yearly', label: 'Tahun' },
                                    ] as const
                                ).map((opt) => (
                                    <button
                                        key={opt.key}
                                        type="button"
                                        onClick={() => setGranularity(opt.key)}
                                        className={`rounded-full px-2.5 py-0.5 transition-colors ${
                                            granularity === opt.key
                                                ? 'bg-white text-navy'
                                                : 'text-white/85'
                                        }`}
                                    >
                                        {opt.label}
                                    </button>
                                ))}
                            </div>
                        </div>

                        <div className="mt-2 flex flex-wrap items-center gap-2.5">
                            <p className="tabular-nums text-2xl font-extrabold tracking-tight">
                                {formatRupiah(kpis.gross_revenue)}
                            </p>
                            {mobileHeroGrowth !== null && (
                                <span className="tabular-nums inline-flex items-center gap-0.5 rounded-full bg-white/20 px-2 py-0.5 text-[11px] font-bold">
                                    {mobileHeroGrowth >= 0 ? '↑' : '↓'}{' '}
                                    {formatGrowth(mobileHeroGrowth)}
                                </span>
                            )}
                        </div>

                        <div className="mt-3">
                            <MiniSparkline
                                values={grossSeries}
                                color="#FFFFFF"
                                variant="area"
                            />
                        </div>

                        <div className="tabular-nums mt-2 flex items-center justify-between text-[11px] text-white/85">
                            <span>
                                Uang bersih {formatRupiahCompact(kpis.net_payout)}
                            </span>
                            <span>
                                {kpis.total_orders} pesanan · {kpis.total_units}{' '}
                                barang
                            </span>
                        </div>
                    </div>

                    <div className="grid grid-cols-2 gap-2.5">
                        <Link
                            href="/orders?status=ready_to_ship"
                            className="rounded-xl border border-border-subtle bg-surface p-3.5"
                        >
                            <p className="text-[11px] text-text-muted">
                                Siap Dikemas
                            </p>
                            <p className="tabular-nums mt-0.5 text-base font-bold text-text-primary">
                                {kpis.ready_to_ship} paket
                            </p>
                        </Link>
                        <Link
                            href="/tasks"
                            className="rounded-xl border border-border-subtle bg-surface p-3.5"
                        >
                            <p className="text-[11px] text-text-muted">
                                Laporan Staf Baru
                            </p>
                            <p className="tabular-nums mt-0.5 text-base font-bold text-text-primary">
                                {taskSummary.submitted} tugas
                            </p>
                        </Link>
                    </div>
                </div>

                {/* Langkah Cepat */}
                <WorkflowStepsBar
                    steps={[
                        {
                            step: 1,
                            title: 'Pesanan Siap Kirim',
                            count: kpis.ready_to_ship,
                            countLabel: 'paket',
                            href: '/orders?status=ready_to_ship',
                            tone: 'indigo',
                        },
                        {
                            step: 2,
                            title: 'Laporan Tugas',
                            count: taskSummary.submitted,
                            countLabel: 'menunggu cek',
                            href: '/tasks',
                            tone: 'teal',
                        },
                        {
                            step: 3,
                            title: 'Stok Menipis',
                            count: kpis.low_stock_count,
                            countLabel: 'produk',
                            href: '/inventory?filter=low_stock',
                            tone: 'amber',
                        },
                        {
                            step: 4,
                            title: 'Member VIP',
                            count: kpis.active_vips,
                            countLabel: 'orang',
                            href: '/customers',
                            tone: 'slate',
                        },
                    ]}
                />

                {/* Filter Periode */}
                <div className="flex flex-wrap items-center justify-between gap-3 rounded-2xl border border-border-subtle bg-surface px-4 py-3 shadow-[0_1px_3px_rgba(17,24,39,0.03)]">
                    <div className="flex flex-wrap items-center gap-1.5">
                        <span className="mr-1 text-xs font-semibold text-text-muted">
                            Periode:
                        </span>
                        {(
                            [
                                { key: 'all', label: 'Semua Waktu' },
                                { key: 'this_year', label: 'Tahun Ini' },
                                { key: 'this_month', label: 'Bulan Ini' },
                                { key: '30d', label: '30 Hari' },
                                { key: 'today', label: 'Hari Ini' },
                            ] as const
                        ).map((opt) => (
                            <button
                                key={opt.key}
                                type="button"
                                onClick={() => setPeriodFilter(opt.key)}
                                className={`rounded-xl px-3 py-1.5 text-xs font-semibold transition-colors ${
                                    period === opt.key
                                        ? 'bg-navy text-white'
                                        : 'bg-surface-muted text-text-muted hover:text-text-primary'
                                }`}
                            >
                                {opt.label}
                            </button>
                        ))}
                    </div>

                    <a
                        href={`/reports/export?mode=${granularity}&period=${period}`}
                        className="inline-flex items-center gap-1.5 text-xs font-semibold text-navy hover:underline lg:hidden"
                    >
                        <Download className="h-3.5 w-3.5" />
                        Unduh CSV
                    </a>
                </div>

                {/* Ringkasan Jumlah Per Toko (Website, Shopee, TikTok Shop + Total) */}
                <div className="grid grid-cols-2 gap-2.5 lg:grid-cols-4">
                    <Link
                        href="/orders"
                        className="rounded-2xl border border-navy/25 bg-surface p-3.5 shadow-[0_1px_3px_rgba(17,24,39,0.03)] transition-colors hover:border-navy"
                    >
                        <div className="flex items-center justify-between gap-2">
                            <span className="text-[11px] font-bold text-navy uppercase">
                                Total 3 Toko
                            </span>
                            <span className="tabular-nums rounded-md bg-indigo-50 px-1.5 py-0.5 text-[11px] font-bold text-navy">
                                {kpis.ready_to_ship} siap kirim
                            </span>
                        </div>
                        <p className="tabular-nums mt-1.5 text-lg font-extrabold text-text-primary sm:text-xl">
                            {kpis.total_orders}{' '}
                            <span className="text-xs font-semibold text-text-muted">
                                order
                            </span>{' '}
                            · {kpis.total_units}{' '}
                            <span className="text-xs font-semibold text-text-muted">
                                pcs
                            </span>
                        </p>
                        <p className="tabular-nums mt-0.5 text-xs font-bold text-navy">
                            {formatRupiah(kpis.gross_revenue)}
                        </p>
                    </Link>

                    {channelBreakdown.map((ch) => (
                        <Link
                            key={ch.id}
                            href={`/orders?channel=${ch.code}`}
                            className="rounded-2xl border border-border-subtle bg-surface p-3.5 shadow-[0_1px_3px_rgba(17,24,39,0.03)] transition-colors hover:border-navy/40"
                        >
                            <div className="flex items-center justify-between gap-1.5">
                                <span
                                    className={`rounded border px-1.5 py-0.5 text-[10px] font-bold uppercase ${channelBadgeClass(ch.code)}`}
                                >
                                    {ch.name}
                                </span>
                                <span
                                    className={`rounded px-1.5 py-0.5 text-[10px] font-semibold ${
                                        ch.is_api_configured
                                            ? 'bg-emerald-50 text-emerald-700'
                                            : 'bg-amber-50 text-amber-800'
                                    }`}
                                >
                                    {ch.is_api_configured
                                        ? 'Live'
                                        : ch.listings_count > 0
                                          ? `${ch.listings_count} SKU`
                                          : 'Sandbox'}
                                </span>
                            </div>
                            <p className="tabular-nums mt-1.5 text-lg font-extrabold text-text-primary sm:text-xl">
                                {ch.orders_count}{' '}
                                <span className="text-xs font-semibold text-text-muted">
                                    order
                                </span>{' '}
                                · {ch.units_sold}{' '}
                                <span className="text-xs font-semibold text-text-muted">
                                    pcs
                                </span>
                            </p>
                            <div className="mt-0.5 flex items-center justify-between gap-2 text-xs">
                                <span className="tabular-nums font-bold text-text-primary">
                                    {formatRupiahCompact(ch.gross_amount)}
                                </span>
                                <span className="text-[11px] text-text-muted">
                                    {ch.ready_count ?? 0} siap kemas
                                </span>
                            </div>
                        </Link>
                    ))}
                </div>

                {/* Row 1 Desktop: 4 Kartu Angka Utama + Porsi Per Toko */}
                <div className="hidden gap-4 lg:grid lg:grid-cols-12">
                    <div className="grid grid-cols-4 gap-4 lg:col-span-8">
                        <SparkKpiCard
                            title="Pelanggan"
                            helper={`${kpis.active_vips} member VIP`}
                            value={kpis.total_customers.toLocaleString('id-ID')}
                            badge={`${kpis.total_customers}`}
                            badgePositive
                            iconBg="bg-indigo-50 text-navy"
                            icon={<Users className="h-4 w-4" />}
                            sparkColor="#4338CA"
                            sparkVariant="line"
                            series={orderSeries}
                            href="/customers"
                        />
                        <SparkKpiCard
                            title="Omzet Kotor"
                            helper="Sebelum potongan admin"
                            value={formatRupiahCompact(kpis.gross_revenue)}
                            titleAttr={formatRupiah(kpis.gross_revenue)}
                            badge={
                                periodComparison?.monthly.growth_pct !== null &&
                                periodComparison?.monthly.growth_pct !==
                                    undefined
                                    ? formatGrowth(
                                          periodComparison.monthly.growth_pct,
                                      )
                                    : `${kpis.total_orders} lunas`
                            }
                            badgePositive={
                                (periodComparison?.monthly.growth_pct ?? 1) >= 0
                            }
                            iconBg="bg-rose-50 text-rose-700"
                            icon={<BarChart3 className="h-4 w-4" />}
                            sparkColor="#E11D48"
                            sparkVariant="bars"
                            series={grossSeries}
                        />
                        <SparkKpiCard
                            title="Uang Bersih"
                            helper="Setelah biaya platform"
                            value={formatRupiahCompact(kpis.net_payout)}
                            titleAttr={formatRupiah(kpis.net_payout)}
                            badge={`${kpis.total_orders} order`}
                            badgePositive
                            iconBg="bg-emerald-50 text-emerald-700"
                            icon={<ShoppingBag className="h-4 w-4" />}
                            sparkColor="#15803D"
                            sparkVariant="line"
                            series={netSeries}
                            href="/orders"
                        />
                        <SparkKpiCard
                            title="Unit Terjual"
                            helper={
                                kpis.low_stock_count > 0
                                    ? `${kpis.low_stock_count} stok tipis`
                                    : 'Stok aman'
                            }
                            value={`${kpis.total_units} pcs`}
                            badge={
                                kpis.low_stock_count > 0
                                    ? `${kpis.low_stock_count} tipis`
                                    : 'Aman'
                            }
                            badgePositive={kpis.low_stock_count === 0}
                            iconBg="bg-slate-100 text-slate-700"
                            icon={<Boxes className="h-4 w-4" />}
                            sparkColor="#334155"
                            sparkVariant="area"
                            series={unitSeries}
                            href="/inventory"
                        />
                    </div>

                    <div className="rounded-2xl border border-border-subtle bg-surface p-5 shadow-[0_1px_3px_rgba(17,24,39,0.03)] lg:col-span-4">
                        <div className="mb-3 flex items-center justify-between">
                            <h2 className="text-sm font-bold text-text-primary">
                                Porsi Toko
                            </h2>
                            <Link
                                href="/orders"
                                className="text-[11px] font-semibold text-navy hover:underline"
                            >
                                Rincian →
                            </Link>
                        </div>
                        <ChannelShareDonut channels={channelBreakdown} />
                    </div>
                </div>

                {/* Data Terhubung Website junso.id (tampil langsung di Dashboard) */}
                {webOverview && (
                    <SectionCard
                        title="Data Terhubung Website junso.id"
                        subtitle={`Sumber Bridge: ${webOverview.source_url}${webOverview.last_synced_at ? ` · Sinkron ${formatDateTime(webOverview.last_synced_at)}` : ''}`}
                        action={
                            <div className="flex flex-wrap items-center gap-2">
                                <button
                                    type="button"
                                    disabled={syncingWeb}
                                    onClick={handleSyncWeb}
                                    className="inline-flex items-center gap-1.5 rounded-xl border border-navy bg-surface px-3 py-1.5 text-xs font-bold text-navy hover:bg-navy hover:text-white disabled:opacity-60"
                                >
                                    <RefreshCw
                                        className={`h-3.5 w-3.5 ${syncingWeb ? 'animate-spin' : ''}`}
                                    />
                                    {syncingWeb
                                        ? 'Menyinkronkan...'
                                        : 'Sinkron Data Web'}
                                </button>
                                <Link
                                    href="/inventory"
                                    className="text-xs font-semibold text-navy hover:underline"
                                >
                                    Kelola Stok →
                                </Link>
                            </div>
                        }
                    >
                        <div className="grid grid-cols-2 gap-2.5 lg:grid-cols-5">
                            <Link
                                href="/inventory"
                                className="rounded-xl border border-border-subtle bg-surface-muted/40 p-3 transition-colors hover:border-navy/40"
                            >
                                <p className="text-[11px] font-semibold text-text-muted">
                                    Produk Web junso.id
                                </p>
                                <p className="tabular-nums mt-1 text-base font-extrabold text-text-primary">
                                    {webOverview.products} produk ·{' '}
                                    {webOverview.variants} varian
                                </p>
                                <p className="mt-0.5 text-[11px] text-text-muted">
                                    {webOverview.listings_count} SKU tertaut
                                </p>
                            </Link>
                            <Link
                                href="/inventory"
                                className="rounded-xl border border-border-subtle bg-surface-muted/40 p-3 transition-colors hover:border-navy/40"
                            >
                                <p className="text-[11px] font-semibold text-text-muted">
                                    Stok Web vs Gudang CRM
                                </p>
                                <p className="tabular-nums mt-1 text-base font-extrabold text-navy">
                                    {webOverview.web_stock_total.toLocaleString(
                                        'id-ID',
                                    )}{' '}
                                    <span className="text-xs font-semibold text-text-muted">
                                        web
                                    </span>{' '}
                                    /{' '}
                                    {webOverview.warehouse_sellable_stock.toLocaleString(
                                        'id-ID',
                                    )}{' '}
                                    <span className="text-xs font-semibold text-text-muted">
                                        gudang
                                    </span>
                                </p>
                                <p className="mt-0.5 text-[11px] text-text-muted">
                                    Stok web vs stok jual Accurate
                                </p>
                            </Link>
                            <Link
                                href="/orders?channel=web_junso"
                                className="rounded-xl border border-border-subtle bg-surface-muted/40 p-3 transition-colors hover:border-navy/40"
                            >
                                <p className="text-[11px] font-semibold text-text-muted">
                                    Pesanan Web junso.id
                                </p>
                                <p className="tabular-nums mt-1 text-base font-extrabold text-text-primary">
                                    {webOverview.orders_total} order
                                </p>
                                <p className="mt-0.5 text-[11px] text-text-muted">
                                    {webOverview.orders_paid} selesai ·{' '}
                                    {webOverview.orders_cancelled} batal
                                </p>
                            </Link>
                            <Link
                                href="/orders?channel=web_junso"
                                className="rounded-xl border border-border-subtle bg-surface-muted/40 p-3 transition-colors hover:border-navy/40"
                            >
                                <p className="text-[11px] font-semibold text-text-muted">
                                    Unit Pesanan Web
                                </p>
                                <p className="tabular-nums mt-1 text-base font-extrabold text-emerald-700">
                                    {webOverview.units_sold} pcs terjual
                                </p>
                                <p className="mt-0.5 text-[11px] text-text-muted">
                                    Total dipesan {webOverview.units_total} pcs
                                </p>
                            </Link>
                            <Link
                                href="/customers"
                                className="col-span-2 rounded-xl border border-border-subtle bg-surface-muted/40 p-3 transition-colors hover:border-navy/40 lg:col-span-1"
                            >
                                <p className="text-[11px] font-semibold text-text-muted">
                                    Pelanggan dan Skin Club
                                </p>
                                <p className="tabular-nums mt-1 text-base font-extrabold text-text-primary">
                                    {webOverview.customers_count} akun
                                </p>
                                <p className="mt-0.5 text-[11px] text-text-muted">
                                    {webOverview.active_members} member aktif ·{' '}
                                    {webOverview.points_total} poin
                                </p>
                            </Link>
                        </div>

                        {webOverview.products_breakdown &&
                            webOverview.products_breakdown.length > 0 && (
                                <div className="mt-3.5 border-t border-border-subtle pt-3">
                                    <div className="mb-2 flex items-center justify-between gap-2 text-xs">
                                        <span className="font-bold text-text-primary">
                                            Rincian{' '}
                                            {
                                                webOverview.products_breakdown
                                                    .length
                                            }{' '}
                                            Produk dan Stok Website junso.id
                                        </span>
                                        <span className="text-[11px] text-text-muted">
                                            Stok Website vs Stok Gudang CRM
                                        </span>
                                    </div>
                                    <div className="grid grid-cols-1 gap-2 sm:grid-cols-2 xl:grid-cols-4">
                                        {webOverview.products_breakdown.map(
                                            (item) => (
                                                <Link
                                                    key={item.id}
                                                    href={`/inventory?search=${encodeURIComponent(item.sku)}`}
                                                    className="flex flex-col justify-between rounded-xl border border-border-subtle bg-surface p-2.5 transition-colors hover:border-navy/40"
                                                >
                                                    <div className="flex items-center justify-between gap-1.5">
                                                        <span className="font-mono text-[11px] font-bold text-navy">
                                                            {item.sku}
                                                        </span>
                                                        {item.accurate_code &&
                                                            item.accurate_code.toUpperCase() !==
                                                                item.sku.toUpperCase() && (
                                                                <span className="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-[10px] font-semibold text-slate-700">
                                                                    Acc:{' '}
                                                                    {
                                                                        item.accurate_code
                                                                    }
                                                                </span>
                                                            )}
                                                    </div>
                                                    <p className="mt-1 truncate text-xs font-semibold text-text-primary">
                                                        {item.name}
                                                    </p>
                                                    <div className="mt-1.5 flex items-center justify-between gap-2 text-[11px]">
                                                        <span className="tabular-nums font-bold text-text-primary">
                                                            {formatRupiah(
                                                                item.price,
                                                            )}
                                                        </span>
                                                        <span className="tabular-nums rounded bg-indigo-50 px-1.5 py-0.5 font-semibold text-navy">
                                                            Web:{' '}
                                                            {item.web_stock} ·
                                                            Gudang:{' '}
                                                            {
                                                                item.warehouse_stock
                                                            }
                                                        </span>
                                                    </div>
                                                </Link>
                                            ),
                                        )}
                                    </div>
                                </div>
                            )}
                    </SectionCard>
                )}

                {/* Row 2: Grafik + Perbandingan + Ringkasan */}
                <div className="grid gap-3.5 xl:grid-cols-12">
                    <SectionCard
                        title={`Grafik Penjualan ${granularityLabel}`}
                        className="xl:col-span-6"
                        action={
                            <div className="inline-flex rounded-xl border border-border-subtle bg-surface-muted p-0.5">
                                <button
                                    type="button"
                                    onClick={() => setChartType('line')}
                                    className={`rounded-lg px-2.5 py-1 text-[11px] font-semibold ${
                                        chartType === 'line'
                                            ? 'bg-surface text-navy shadow-xs'
                                            : 'text-text-muted'
                                    }`}
                                >
                                    Garis
                                </button>
                                <button
                                    type="button"
                                    onClick={() => setChartType('bar')}
                                    className={`rounded-lg px-2.5 py-1 text-[11px] font-semibold ${
                                        chartType === 'bar'
                                            ? 'bg-surface text-navy shadow-xs'
                                            : 'text-text-muted'
                                    }`}
                                >
                                    Batang
                                </button>
                            </div>
                        }
                    >
                        <DualTrendAreaChart
                            rows={activeRows}
                            chartType={chartType}
                        />
                    </SectionCard>

                    <SectionCard
                        title="Perbandingan Periode"
                        className="xl:col-span-3"
                    >
                        <div className="space-y-2.5">
                            {(
                                [
                                    {
                                        key: 'daily',
                                        data: periodComparison.daily,
                                    },
                                    {
                                        key: 'monthly',
                                        data: periodComparison.monthly,
                                    },
                                    {
                                        key: 'yearly',
                                        data: periodComparison.yearly,
                                    },
                                ] as const
                            ).map((box) => (
                                <button
                                    key={box.key}
                                    type="button"
                                    onClick={() => setGranularity(box.key)}
                                    className={`w-full rounded-xl border p-3 text-left transition-all ${
                                        granularity === box.key
                                            ? 'border-navy bg-indigo-50/60'
                                            : 'border-border-subtle bg-surface-muted/40 hover:border-navy/40'
                                    }`}
                                >
                                    <div className="flex items-center justify-between gap-2 text-[11px]">
                                        <span className="font-semibold text-text-muted">
                                            {box.data.label}
                                        </span>
                                        {box.data.growth_pct !== null && (
                                            <span
                                                className={`tabular-nums inline-flex items-center font-bold ${
                                                    box.data.growth_pct >= 0
                                                        ? 'text-success'
                                                        : 'text-danger'
                                                }`}
                                            >
                                                {box.data.growth_pct >= 0 ? (
                                                    <ArrowUpRight className="h-3 w-3" />
                                                ) : (
                                                    <ArrowDownRight className="h-3 w-3" />
                                                )}
                                                {formatGrowth(
                                                    box.data.growth_pct,
                                                )}
                                            </span>
                                        )}
                                    </div>
                                    <p className="tabular-nums mt-1 text-sm font-bold text-text-primary">
                                        {formatRupiah(box.data.gross)}
                                    </p>
                                </button>
                            ))}

                            <div className="border-t border-border-subtle pt-3">
                                <p className="mb-1.5 text-[11px] font-bold text-text-primary">
                                    Kelompok Pembeli
                                </p>
                                <div className="flex flex-wrap gap-1.5">
                                    {rfmBreakdown
                                        .filter((r) => r.count > 0)
                                        .slice(0, 4)
                                        .map((seg) => (
                                            <Link
                                                key={seg.value}
                                                href={`/customers?segment=${seg.value}`}
                                                className={`rounded-lg border px-2 py-1 text-[10px] font-semibold ${rfmBadgeClass(seg.value)}`}
                                            >
                                                {seg.label} ({seg.count})
                                            </Link>
                                        ))}
                                </div>
                            </div>
                        </div>
                    </SectionCard>

                    {/* Catatan Ringkas Kondisi Toko — tenang & mudah dibaca, tanpa gradien AI slop */}
                    <section className="flex min-w-0 flex-col justify-between rounded-2xl border border-border-subtle border-l-4 border-l-navy bg-surface p-5 shadow-[0_1px_3px_rgba(17,24,39,0.03)] xl:col-span-3">
                        <div>
                            <div className="flex items-center justify-between gap-2">
                                <span className="rounded-md bg-indigo-50 px-2 py-0.5 text-[10px] font-bold text-navy">
                                    Ringkasan {summary?.provider ?? 'Toko'}
                                </span>
                                <Link
                                    href="/owner/audit"
                                    className="inline-flex items-center gap-1 text-[11px] font-semibold text-text-muted hover:text-navy"
                                >
                                    <ShieldCheck className="h-3.5 w-3.5" />
                                    Audit
                                </Link>
                            </div>
                            <h2 className="mt-3 text-sm font-bold leading-snug text-text-primary">
                                {summary?.headline ??
                                    'Ringkasan siap diperbarui.'}
                            </h2>
                            <ul className="mt-3 space-y-2 text-xs leading-relaxed text-text-muted">
                                {(summary?.highlights ?? [])
                                    .slice(0, 2)
                                    .map((h, i) => (
                                        <li key={i}>• {h}</li>
                                    ))}
                                {(summary?.action_items ?? [])
                                    .slice(0, 1)
                                    .map((a, i) => (
                                        <li
                                            key={`a-${i}`}
                                            className="rounded-lg bg-surface-muted px-2.5 py-1.5 font-semibold text-text-primary"
                                        >
                                            Saran: {a}
                                        </li>
                                    ))}
                            </ul>
                        </div>

                        <button
                            type="button"
                            onClick={refreshAiSummary}
                            disabled={loadingSummary}
                            className="mt-5 w-full rounded-xl border border-indigo-200 bg-indigo-50/70 px-4 py-2 text-xs font-bold text-navy hover:bg-indigo-100/70 disabled:opacity-60"
                        >
                            {loadingSummary
                                ? 'Memproses...'
                                : 'Update Ringkasan'}
                        </button>
                    </section>
                </div>

                {/* Row 3: Laporan Tabel Penjualan + Pesanan Masuk Terbaru */}
                <div className="grid gap-3.5 xl:grid-cols-12">
                    <SectionCard
                        title={`Rekap Penjualan (${granularityLabel})`}
                        className="xl:col-span-8"
                        action={
                            <div className="flex flex-wrap items-center gap-2">
                                <div className="inline-flex rounded-xl border border-border-subtle bg-surface-muted p-0.5">
                                    {(
                                        [
                                            { key: 'daily', label: 'Harian' },
                                            {
                                                key: 'monthly',
                                                label: 'Bulanan',
                                            },
                                            { key: 'yearly', label: 'Tahunan' },
                                        ] as const
                                    ).map((tab) => (
                                        <button
                                            key={tab.key}
                                            type="button"
                                            onClick={() =>
                                                setGranularity(tab.key)
                                            }
                                            className={`rounded-lg px-3 py-1 text-xs font-semibold transition-colors ${
                                                granularity === tab.key
                                                    ? 'bg-navy text-white'
                                                    : 'text-text-muted hover:text-text-primary'
                                            }`}
                                        >
                                            {tab.label}
                                        </button>
                                    ))}
                                </div>
                                <a
                                    href={`/reports/export?mode=${granularity}&period=${period}`}
                                    className="rounded-xl border border-border-subtle bg-surface px-3 py-1.5 text-xs font-semibold text-text-muted hover:border-navy hover:text-navy"
                                >
                                    Unduh CSV
                                </a>
                            </div>
                        }
                    >
                        {activeRows.length === 0 ? (
                            <p className="py-10 text-center text-xs text-text-muted">
                                Belum ada transaksi terbayar pada rentang waktu
                                ini.
                            </p>
                        ) : (
                            <>
                                <div className="hidden overflow-x-auto md:block">
                                    <table className="w-full text-left text-xs">
                                        <thead className="border-b border-border-subtle text-[11px] font-semibold text-text-muted">
                                            <tr>
                                                <th className="py-2.5 pr-3">
                                                    Periode
                                                </th>
                                                <th className="px-2 py-2.5 text-right">
                                                    Penjualan Kotor
                                                </th>
                                                <th className="px-2 py-2.5 text-right">
                                                    Pesanan
                                                </th>
                                                <th className="px-2 py-2.5 text-right">
                                                    Barang
                                                </th>
                                                <th className="px-3 py-2.5">
                                                    Porsi
                                                </th>
                                                <th className="py-2.5 pl-2 text-right">
                                                    Uang Bersih
                                                </th>
                                            </tr>
                                        </thead>
                                        <tbody className="divide-y divide-border-subtle tabular-nums">
                                            {[...activeRows]
                                                .reverse()
                                                .map((row, idx) => {
                                                    const barPct = Math.max(
                                                        8,
                                                        Math.round(
                                                            (row.gross_amount /
                                                                maxRowGross) *
                                                                100,
                                                        ),
                                                    );
                                                    const barColor =
                                                        idx % 2 === 0
                                                            ? '#4338CA'
                                                            : '#0F766E';

                                                    return (
                                                        <tr
                                                            key={row.key}
                                                            className="hover:bg-surface-muted/40"
                                                        >
                                                            <td className="py-3 pr-3">
                                                                <p className="font-bold text-text-primary">
                                                                    {row.label}
                                                                </p>
                                                                <p className="text-[10px] text-text-muted">
                                                                    Web{' '}
                                                                    {formatRupiahCompact(
                                                                        row
                                                                            .channels
                                                                            .web_junso
                                                                            .gross,
                                                                    )}{' '}
                                                                    · Shopee{' '}
                                                                    {formatRupiahCompact(
                                                                        row
                                                                            .channels
                                                                            .shopee
                                                                            .gross,
                                                                    )}{' '}
                                                                    · TikTok{' '}
                                                                    {formatRupiahCompact(
                                                                        row
                                                                            .channels
                                                                            .tiktok
                                                                            .gross,
                                                                    )}
                                                                </p>
                                                            </td>
                                                            <td className="px-2 py-3 text-right font-bold text-text-primary">
                                                                {formatRupiah(
                                                                    row.gross_amount,
                                                                )}
                                                            </td>
                                                            <td className="px-2 py-3 text-right">
                                                                {
                                                                    row.orders_count
                                                                }
                                                            </td>
                                                            <td className="px-2 py-3 text-right text-text-muted">
                                                                {row.units_sold}
                                                            </td>
                                                            <td className="px-3 py-3">
                                                                <div className="flex items-center gap-2">
                                                                    <span className="w-10 text-right text-[11px] font-semibold">
                                                                        {Math.round(
                                                                            (row.gross_amount /
                                                                                Math.max(
                                                                                    1,
                                                                                    totals.gross,
                                                                                )) *
                                                                                100,
                                                                        )}
                                                                        %
                                                                    </span>
                                                                    <div className="h-1.5 w-20 overflow-hidden rounded-full bg-surface-muted">
                                                                        <div
                                                                            className="h-full rounded-full"
                                                                            style={{
                                                                                width: `${barPct}%`,
                                                                                backgroundColor:
                                                                                    barColor,
                                                                            }}
                                                                        />
                                                                    </div>
                                                                </div>
                                                            </td>
                                                            <td className="py-3 pl-2 text-right font-semibold text-navy">
                                                                {formatRupiah(
                                                                    row.net_payout,
                                                                )}
                                                            </td>
                                                        </tr>
                                                    );
                                                })}
                                        </tbody>
                                        <tfoot className="border-t-2 border-border-subtle bg-surface-muted/50 font-bold text-text-primary tabular-nums">
                                            <tr>
                                                <td className="py-2.5 pr-3">
                                                    Total ({activeRows.length}{' '}
                                                    periode)
                                                </td>
                                                <td className="px-2 py-2.5 text-right text-navy">
                                                    {formatRupiah(totals.gross)}
                                                </td>
                                                <td className="px-2 py-2.5 text-right">
                                                    {totals.orders}
                                                </td>
                                                <td className="px-2 py-2.5 text-right">
                                                    {totals.units}
                                                </td>
                                                <td className="px-3 py-2.5 text-[11px] text-text-muted">
                                                    Rata-rata{' '}
                                                    {formatRupiahCompact(
                                                        totals.orders > 0
                                                            ? Math.round(
                                                                  totals.gross /
                                                                      totals.orders,
                                                              )
                                                            : 0,
                                                    )}
                                                </td>
                                                <td className="py-2.5 pl-2 text-right">
                                                    {formatRupiah(totals.net)}
                                                </td>
                                            </tr>
                                        </tfoot>
                                    </table>
                                </div>

                                <div className="space-y-2.5 md:hidden">
                                    {[...activeRows].reverse().map((row) => (
                                        <div
                                            key={row.key}
                                            className="rounded-xl border border-border-subtle bg-surface-muted/40 p-3.5"
                                        >
                                            <div className="flex items-center justify-between">
                                                <span className="text-xs font-bold text-text-primary">
                                                    {row.label}
                                                </span>
                                                <span className="tabular-nums text-xs font-bold text-navy">
                                                    {formatRupiah(
                                                        row.gross_amount,
                                                    )}
                                                </span>
                                            </div>
                                            <div className="tabular-nums mt-1 flex items-center justify-between text-[11px] text-text-muted">
                                                <span>
                                                    {row.orders_count} order ·{' '}
                                                    {row.units_sold} pcs
                                                </span>
                                                <span>
                                                    Bersih{' '}
                                                    {formatRupiahCompact(
                                                        row.net_payout,
                                                    )}
                                                </span>
                                            </div>
                                        </div>
                                    ))}
                                </div>
                            </>
                        )}
                    </SectionCard>

                    <SectionCard
                        title="Pesanan Terbaru"
                        className="xl:col-span-4"
                        action={
                            <Link
                                href="/orders"
                                className="text-xs font-semibold text-navy hover:underline"
                            >
                                Lihat Semua →
                            </Link>
                        }
                    >
                        <div className="divide-y divide-border-subtle">
                            {recentOrders.length === 0 ? (
                                <p className="py-8 text-center text-xs text-text-muted">
                                    Belum ada pesanan masuk pada rentang ini.
                                </p>
                            ) : (
                                recentOrders.map((order) => (
                                    <div
                                        key={order.id}
                                        className="flex items-center justify-between gap-2.5 py-3"
                                    >
                                        <div className="flex min-w-0 items-center gap-2.5">
                                            <span className="flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-surface-muted text-xs font-bold text-text-primary">
                                                {order.buyer_name
                                                    .slice(0, 2)
                                                    .toUpperCase()}
                                            </span>
                                            <div className="min-w-0">
                                                <p className="truncate text-xs font-bold text-text-primary">
                                                    {order.buyer_name}
                                                </p>
                                                <p className="truncate text-[11px] text-text-muted">
                                                    {order.order_number} ·{' '}
                                                    {formatRupiahCompact(
                                                        order.gross_amount,
                                                    )}
                                                </p>
                                                <div className="mt-1 flex items-center gap-1">
                                                    <span
                                                        className={`rounded border px-1.5 py-0.5 text-[11px] font-semibold uppercase ${channelBadgeClass(order.channel_code)}`}
                                                    >
                                                        {order.channel_name}
                                                    </span>
                                                    <span
                                                        className={`rounded border px-1.5 py-0.5 text-[11px] font-semibold uppercase ${statusBadgeClass(order.status_unified)}`}
                                                    >
                                                        {order.status_label}
                                                    </span>
                                                </div>
                                            </div>
                                        </div>

                                        <Link
                                            href={`/orders/${order.id}`}
                                            className="shrink-0 rounded-lg border border-border-subtle px-2.5 py-1 text-[11px] font-semibold text-text-primary hover:border-navy hover:text-navy"
                                        >
                                            Buka
                                        </Link>
                                    </div>
                                ))
                            )}
                        </div>
                    </SectionCard>
                </div>

                {/* Row 4: Ringkasan Keuangan & Gudang (selaras Dashboard Accurate) */}
                {erpOverview && (
                    <div className="grid gap-3.5 xl:grid-cols-12">
                        <SectionCard
                            title="Laba Rugi Usaha"
                            subtitle="Pendapatan bersih dikurangi modal HPP, kemasan, dan beban operasional"
                            className="xl:col-span-4"
                            action={
                                <Link
                                    href="/finance"
                                    className="text-xs font-semibold text-navy hover:underline"
                                >
                                    Detail Keuangan →
                                </Link>
                            }
                        >
                            <div className="space-y-2.5 text-xs">
                                <div className="flex items-center justify-between">
                                    <span className="text-text-muted">
                                        Pendapatan Net Kanal
                                    </span>
                                    <span className="tabular-nums font-bold text-text-primary">
                                        {formatRupiah(
                                            erpOverview.kpis.net_payout,
                                        )}
                                    </span>
                                </div>
                                <div className="flex items-center justify-between">
                                    <span className="text-text-muted">
                                        Nilai HPP dan Kemasan
                                    </span>
                                    <span className="tabular-nums font-semibold text-rose-700">
                                        {formatRupiah(
                                            erpOverview.kpis.cogs_total +
                                                erpOverview.kpis
                                                    .packaging_total,
                                        )}
                                    </span>
                                </div>
                                <div className="flex items-center justify-between">
                                    <span className="text-text-muted">
                                        Beban Operasional
                                    </span>
                                    <span className="tabular-nums font-semibold text-amber-700">
                                        {formatRupiah(
                                            erpOverview.kpis.expenses_total,
                                        )}
                                    </span>
                                </div>
                                <div className="flex items-center justify-between border-t border-border-subtle pt-2.5">
                                    <span className="font-bold text-text-primary">
                                        {erpOverview.kpis.net_profit >= 0
                                            ? 'Laba Bersih'
                                            : 'Rugi Bersih'}{' '}
                                        ({erpOverview.kpis.net_margin_pct}%)
                                    </span>
                                    <span
                                        className={`tabular-nums text-base font-extrabold ${
                                            erpOverview.kpis.net_profit >= 0
                                                ? 'text-emerald-700'
                                                : 'text-rose-700'
                                        }`}
                                    >
                                        {formatRupiah(
                                            erpOverview.kpis.net_profit,
                                        )}
                                    </span>
                                </div>
                            </div>

                            <div className="mt-4 space-y-2 border-t border-border-subtle pt-3">
                                <p className="text-xs font-bold text-text-primary">
                                    Beban Perusahaan
                                </p>
                                {erpOverview.expenseBreakdown.length === 0 ? (
                                    <p className="text-[11px] text-text-muted">
                                        Belum ada catatan beban iklan atau operasional di rentang ini.
                                    </p>
                                ) : (
                                    erpOverview.expenseBreakdown.map((exp) => (
                                        <div
                                            key={exp.category}
                                            className="flex items-center justify-between text-xs"
                                        >
                                            <span className="truncate pr-2 text-text-muted">
                                                {exp.label}
                                            </span>
                                            <span className="tabular-nums shrink-0 font-semibold text-text-primary">
                                                {formatRupiah(exp.total)}
                                            </span>
                                        </div>
                                    ))
                                )}
                            </div>
                        </SectionCard>

                        <SectionCard
                            title="Penjualan dan Pembelian PO"
                            subtitle="Perbandingan faktur lunas dengan tagihan menunggu dan PO maklon"
                            className="xl:col-span-4"
                            action={
                                <Link
                                    href="/warehouse"
                                    className="text-xs font-semibold text-navy hover:underline"
                                >
                                    Gudang Maklon →
                                </Link>
                            }
                        >
                            <div className="space-y-4">
                                <div className="rounded-xl border border-border-subtle bg-surface-muted/40 p-3">
                                    <div className="flex items-center justify-between text-xs font-bold text-text-primary">
                                        <span>Penjualan</span>
                                        <span className="text-[11px] font-medium text-text-muted">
                                            {erpOverview.kpis.orders_count} lunas · {erpOverview.kpis.unpaid_sales_count} belum lunas
                                        </span>
                                    </div>
                                    <div className="mt-2 grid grid-cols-2 gap-2 text-xs">
                                        <div>
                                            <p className="text-[11px] text-text-muted">
                                                Lunas
                                            </p>
                                            <p className="tabular-nums font-bold text-emerald-700">
                                                {formatRupiah(
                                                    erpOverview.kpis
                                                        .gross_revenue,
                                                )}
                                            </p>
                                        </div>
                                        <div className="text-right">
                                            <p className="text-[11px] text-text-muted">
                                                Belum Lunas
                                            </p>
                                            <p className="tabular-nums font-bold text-rose-700">
                                                {formatRupiah(
                                                    erpOverview.kpis
                                                        .unpaid_sales_amount,
                                                )}
                                            </p>
                                        </div>
                                    </div>
                                    <div className="mt-2 flex h-2 w-full overflow-hidden rounded-full bg-surface-muted">
                                        {erpOverview.kpis.gross_revenue +
                                            erpOverview.kpis
                                                .unpaid_sales_amount >
                                        0 ? (
                                            <>
                                                <div
                                                    className="h-full bg-emerald-600"
                                                    style={{
                                                        width: `${Math.round((erpOverview.kpis.gross_revenue / (erpOverview.kpis.gross_revenue + erpOverview.kpis.unpaid_sales_amount)) * 100)}%`,
                                                    }}
                                                />
                                                <div
                                                    className="h-full bg-rose-500"
                                                    style={{
                                                        width: `${100 - Math.round((erpOverview.kpis.gross_revenue / (erpOverview.kpis.gross_revenue + erpOverview.kpis.unpaid_sales_amount)) * 100)}%`,
                                                    }}
                                                />
                                            </>
                                        ) : (
                                            <div className="h-full w-full bg-slate-200" />
                                        )}
                                    </div>
                                </div>

                                <div className="rounded-xl border border-border-subtle bg-surface-muted/40 p-3">
                                    <div className="flex items-center justify-between text-xs font-bold text-text-primary">
                                        <span>Pembelian PO Maklon</span>
                                        <span className="text-[11px] font-medium text-text-muted">
                                            {erpOverview.kpis.open_po_count} menunggu kirim
                                        </span>
                                    </div>
                                    <div className="mt-2 grid grid-cols-2 gap-2 text-xs">
                                        <div>
                                            <p className="text-[11px] text-text-muted">
                                                Diterima
                                            </p>
                                            <p className="tabular-nums font-bold text-emerald-700">
                                                {formatRupiah(
                                                    erpOverview.kpis
                                                        .received_po_total,
                                                )}
                                            </p>
                                        </div>
                                        <div className="text-right">
                                            <p className="text-[11px] text-text-muted">
                                                Belum Diterima
                                            </p>
                                            <p className="tabular-nums font-bold text-amber-700">
                                                {formatRupiah(
                                                    erpOverview.kpis
                                                        .open_po_total,
                                                )}
                                            </p>
                                        </div>
                                    </div>
                                    <div className="mt-2 flex h-2 w-full overflow-hidden rounded-full bg-surface-muted">
                                        {erpOverview.kpis.received_po_total +
                                            erpOverview.kpis.open_po_total >
                                        0 ? (
                                            <>
                                                <div
                                                    className="h-full bg-emerald-600"
                                                    style={{
                                                        width: `${Math.round((erpOverview.kpis.received_po_total / (erpOverview.kpis.received_po_total + erpOverview.kpis.open_po_total)) * 100)}%`,
                                                    }}
                                                />
                                                <div
                                                    className="h-full bg-amber-500"
                                                    style={{
                                                        width: `${100 - Math.round((erpOverview.kpis.received_po_total / (erpOverview.kpis.received_po_total + erpOverview.kpis.open_po_total)) * 100)}%`,
                                                    }}
                                                />
                                            </>
                                        ) : (
                                            <div className="h-full w-full bg-slate-200" />
                                        )}
                                    </div>
                                </div>
                            </div>
                        </SectionCard>

                        <SectionCard
                            title="Barang Stok Minimum"
                            subtitle={
                                catalogSummary
                                    ? `${catalogSummary.total_items} item gudang (${catalogSummary.sellable_items} jual, ${catalogSummary.material_items} bahan kemas)`
                                    : 'Produk atau kemasan di bawah batas aman'
                            }
                            className="xl:col-span-4"
                            action={
                                <Link
                                    href="/inventory?filter=low_stock"
                                    className="text-xs font-semibold text-navy hover:underline"
                                >
                                    Stok Gudang →
                                </Link>
                            }
                        >
                            {lowStockItems.length === 0 ? (
                                <p className="py-6 text-center text-xs text-text-muted">
                                    Semua produk dan bahan kemas berada di atas batas aman.
                                </p>
                            ) : (
                                <div className="space-y-2">
                                    {lowStockItems.slice(0, 5).map((item) => (
                                        <Link
                                            key={item.id}
                                            href={`/inventory?search=${encodeURIComponent(item.sku)}`}
                                            className="flex items-center justify-between gap-2 rounded-xl border border-rose-200/70 bg-rose-50/40 px-3 py-2 text-xs transition-colors hover:border-navy/40"
                                        >
                                            <div className="min-w-0">
                                                <div className="flex items-center gap-1.5">
                                                    <span className="font-mono font-bold text-navy">
                                                        {item.accurate_code ||
                                                            item.sku}
                                                    </span>
                                                    {item.is_sellable ===
                                                        false && (
                                                        <span className="rounded bg-amber-100 px-1.5 py-0.5 text-[10px] font-bold text-amber-800 uppercase">
                                                            Kemasan
                                                        </span>
                                                    )}
                                                </div>
                                                <p className="truncate font-semibold text-text-primary">
                                                    {item.name}
                                                </p>
                                            </div>
                                            <div className="shrink-0 text-right">
                                                <span className="tabular-nums font-extrabold text-rose-700">
                                                    {item.effective_stock}{' '}
                                                    {item.unit || 'PCS'}
                                                </span>
                                                <p className="text-[10px] text-text-muted">
                                                    Min {item.safety_buffer}
                                                </p>
                                            </div>
                                        </Link>
                                    ))}
                                </div>
                            )}

                            <div className="mt-3 flex flex-wrap gap-2 border-t border-border-subtle pt-3">
                                <a
                                    href="/inventory/export-accurate"
                                    className="inline-flex flex-1 items-center justify-center gap-1.5 rounded-xl border border-border-subtle bg-surface px-3 py-2 text-xs font-semibold text-text-primary hover:border-navy hover:text-navy"
                                >
                                    <Download className="h-3.5 w-3.5" />
                                    CSV Accurate
                                </a>
                                <Link
                                    href="/inventory"
                                    className="inline-flex flex-1 items-center justify-center gap-1.5 rounded-xl bg-navy px-3 py-2 text-xs font-bold text-white hover:bg-navy-hover"
                                >
                                    <Boxes className="h-3.5 w-3.5" />
                                    Kelola Stok
                                </Link>
                            </div>
                        </SectionCard>
                    </div>
                )}

                {/* Row 5: Tugas Tim + Produk Terlaris */}
                <div className="grid gap-3.5 xl:grid-cols-12">
                    <SectionCard
                        title="Catatan Tim (NOT)"
                        subtitle={`${taskSummary.submitted} menunggu cek · ${taskSummary.in_progress + taskSummary.pending} aktif`}
                        className="xl:col-span-6"
                        action={
                            <Link
                                href="/tasks"
                                className="inline-flex items-center gap-1.5 rounded-xl bg-navy px-3 py-1.5 text-xs font-bold text-white hover:bg-navy-hover"
                            >
                                <ClipboardCheck className="h-3.5 w-3.5" />
                                Buka Chat
                            </Link>
                        }
                    >
                        {dailyTasks.length === 0 ? (
                            <p className="py-6 text-center text-xs text-text-muted">
                                Belum ada chat atau tugas.
                            </p>
                        ) : (
                            <div className="space-y-2.5">
                                {dailyTasks.slice(0, 4).map((t) => (
                                    <Link
                                        key={t.id}
                                        href={`/tasks?task=${t.id}`}
                                        className="flex items-center justify-between gap-3 rounded-xl border border-border-subtle bg-surface-muted/40 p-3 transition-colors hover:border-navy/40"
                                    >
                                        <div className="min-w-0">
                                            <div className="flex flex-wrap items-center gap-1.5">
                                                <span className="rounded border border-indigo-200 bg-indigo-50 px-2 py-0.5 text-[10px] font-bold text-navy uppercase">
                                                    {t.status_label}
                                                </span>
                                                <span className="text-[11px] text-text-muted">
                                                    {t.assignee_name} ·{' '}
                                                    {t.task_date}
                                                </span>
                                            </div>
                                            <p className="mt-1 truncate text-xs font-bold text-text-primary">
                                                {t.title}
                                            </p>
                                        </div>
                                        <div className="flex shrink-0 items-center gap-2">
                                            {typeof t.proof_count === 'number' &&
                                                t.proof_count > 0 && (
                                                    <span className="tabular-nums rounded-md border border-emerald-200 bg-emerald-50 px-1.5 py-0.5 text-[10px] font-bold text-emerald-700">
                                                        {t.proof_count} bukti
                                                    </span>
                                                )}
                                            <span className="inline-flex items-center gap-1 text-xs font-semibold text-navy">
                                                <MessageSquare className="h-3.5 w-3.5" />
                                                {t.messages_count}
                                            </span>
                                        </div>
                                    </Link>
                                ))}
                            </div>
                        )}
                    </SectionCard>

                    <SectionCard
                        title="Produk Terlaris"
                        className="xl:col-span-6"
                        action={
                            <Link
                                href="/inventory"
                                className="text-xs font-semibold text-navy hover:underline"
                            >
                                Semua Stok →
                            </Link>
                        }
                    >
                        <div className="grid gap-3.5 md:grid-cols-2">
                            <div>
                                <p className="mb-2.5 text-xs font-bold text-text-muted">
                                    Produk Terlaris
                                </p>
                                {bestSellers.length === 0 ? (
                                    <p className="text-xs text-text-muted">
                                        Belum ada penjualan lunas.
                                    </p>
                                ) : (
                                    <div className="space-y-2.5">
                                        {bestSellers.slice(0, 4).map((item) => (
                                            <div
                                                key={item.sku}
                                                className="space-y-1"
                                            >
                                                <div className="flex items-center justify-between text-xs">
                                                    <span className="truncate pr-2 font-semibold text-text-primary">
                                                        {item.product_name}
                                                    </span>
                                                    <span className="tabular-nums shrink-0 font-bold text-navy">
                                                        {item.qty} pcs
                                                    </span>
                                                </div>
                                                <div className="h-1.5 w-full overflow-hidden rounded-full bg-surface-muted">
                                                    <div
                                                        className="h-full rounded-full bg-navy"
                                                        style={{
                                                            width: `${Math.max(8, Math.round((item.qty / maxBestSellerQty) * 100))}%`,
                                                        }}
                                                    />
                                                </div>
                                            </div>
                                        ))}
                                    </div>
                                )}
                            </div>

                            <div className="space-y-2">
                                <p className="mb-2 text-xs font-bold text-text-muted">
                                    Omzet Per Toko
                                </p>
                                {channelBreakdown.map((ch) => (
                                    <div
                                        key={ch.id}
                                        className="flex items-center justify-between rounded-xl border border-border-subtle bg-surface-muted/40 px-3 py-2 text-xs"
                                    >
                                        <div>
                                            <p className="font-bold text-text-primary">
                                                {ch.name}
                                            </p>
                                            <p className="text-[10px] text-text-muted">
                                                {ch.orders_count} order ·{' '}
                                                {formatDateTime(
                                                    ch.last_synced_at,
                                                )}
                                            </p>
                                        </div>
                                        <span className="tabular-nums font-bold text-navy">
                                            {formatRupiahCompact(
                                                ch.gross_amount,
                                            )}
                                        </span>
                                    </div>
                                ))}
                                {lowStockItems.length > 0 && (
                                    <p className="text-[11px] font-semibold text-rose-700">
                                        Perhatian: {lowStockItems.length} produk
                                        hampir menyentuh batas stok aman.
                                    </p>
                                )}
                            </div>
                        </div>
                    </SectionCard>
                </div>
            </div>
        </>
    );
}

function SparkKpiCard({
    title,
    helper,
    value,
    titleAttr,
    badge,
    badgePositive,
    iconBg,
    icon,
    sparkColor,
    sparkVariant,
    series,
    href,
}: {
    title: string;
    helper: string;
    value: string;
    titleAttr?: string;
    badge: string;
    badgePositive: boolean;
    iconBg: string;
    icon: React.ReactNode;
    sparkColor: string;
    sparkVariant: 'line' | 'bars' | 'area';
    series: number[];
    href?: string;
}) {
    const content = (
        <div className="flex h-full flex-col justify-between rounded-2xl border border-border-subtle bg-surface p-4 shadow-[0_1px_3px_rgba(17,24,39,0.03)] transition-colors hover:border-navy/40">
            <div>
                <div className="flex items-center justify-between gap-2">
                    <span
                        className={`flex h-9 w-9 items-center justify-center rounded-xl ${iconBg}`}
                    >
                        {icon}
                    </span>
                    <span
                        className={`tabular-nums rounded-full px-2 py-0.5 text-[10px] font-bold ${
                            badgePositive
                                ? 'bg-emerald-50 text-emerald-700'
                                : 'bg-rose-50 text-rose-700'
                        }`}
                    >
                        {badge}
                    </span>
                </div>

                <p className="mt-3 text-xs font-semibold text-text-primary">
                    {title}
                </p>
                <p
                    title={titleAttr}
                    className="tabular-nums mt-0.5 text-lg font-extrabold tracking-tight text-text-primary"
                >
                    {value}
                </p>
                <p className="mt-0.5 text-[10px] text-text-muted">{helper}</p>
            </div>

            <div className="mt-3">
                <MiniSparkline
                    values={series}
                    color={sparkColor}
                    variant={sparkVariant}
                />
            </div>
        </div>
    );

    return href ? <Link href={href}>{content}</Link> : content;
}
