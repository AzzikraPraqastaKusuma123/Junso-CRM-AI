import { Head, Link, router, usePage } from '@inertiajs/react';
import {
    Activity,
    ArrowDownRight,
    ArrowUpRight,
    BarChart3,
    Boxes,
    ClipboardCheck,
    Download,
    FlaskConical,
    MessageSquare,
    RefreshCw,
    ShoppingBag,
    TrendingUp,
    Users,
} from 'lucide-react';
import { useState } from 'react';
import {
    ChannelShareDonut,
    DualTrendAreaChart,
    MiniSparkline,
} from '@/components/charts';
import { SectionCard } from '@/components/ui';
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

type DashboardProps = SharedProps & {
    period: DashboardPeriod;
    financialsRestricted?: boolean;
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
    periodComparison: PeriodComparison | null;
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
        name: string;
        is_bundle: boolean;
        effective_stock: number;
        safety_buffer: number;
    }>;
    recentLogs: Array<{
        id: number;
        channel_name: string;
        direction: string;
        topic: string;
        status: string;
        message: string | null;
        created_at: string | null;
    }>;
    dailyTasks: DailyTaskPreview[];
    taskSummary: {
        total: number;
        pending: number;
        in_progress: number;
        submitted: number;
        completed: number;
        revision: number;
    };
    executiveSummary: ExecutiveSummary | null;
};

export default function Dashboard() {
    const {
        auth,
        period,
        financialsRestricted = false,
        kpis,
        periodComparison,
        channelBreakdown,
        bestSellers,
        reports,
        rfmBreakdown,
        recentOrders,
        lowStockItems,
        recentLogs,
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
    } = usePage<DashboardProps>().props;

    const [granularity, setGranularity] =
        useState<ReportGranularity>('monthly');
    const [chartType, setChartType] = useState<'line' | 'bar'>('line');
    const [summary, setSummary] = useState<ExecutiveSummary | null>(
        initialSummary,
    );
    const [loadingSummary, setLoadingSummary] = useState(false);

    const activeRows = reports[granularity] ?? [];
    const maxRowGross = Math.max(1, ...activeRows.map((r) => r.gross_amount));
    const totalCustomersRfm = Math.max(
        1,
        rfmBreakdown.reduce((acc, r) => acc + r.count, 0),
    );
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
        router.get('/', { period: next }, { preserveState: true, replace: true });
    };

    const granularityLabel =
        granularity === 'daily'
            ? 'Harian'
            : granularity === 'yearly'
              ? 'Tahunan'
              : 'Bulanan';

    const mobileHeroGrowth =
        periodComparison?.[granularity]?.growth_pct ?? null;

    if (financialsRestricted || !auth.user?.can_view_reports) {
        return (
            <>
                <Head title="Dashboard Operasional Karyawan" />
                <div className="space-y-5">
                    <div className="flex flex-wrap items-center justify-between gap-3 rounded-2xl bg-gradient-to-br from-[#6355EB] via-[#5344DC] to-[#3B2DC2] p-5 text-white shadow-[0_12px_28px_rgba(91,76,228,0.25)]">
                        <div>
                            <span className="inline-block rounded-full bg-white/20 px-2.5 py-0.5 text-[10px] font-bold uppercase">
                                Mode Operasional · {auth.user?.role_label}
                            </span>
                            <h1 className="mt-2 text-xl font-extrabold sm:text-2xl">
                                Halo, {auth.user?.name}
                            </h1>
                            <p className="mt-0.5 text-xs text-white/85">
                                Fokus pemenuhan pesanan, resi pengiriman, dan
                                stok gudang. Laporan omzet &amp; profit dibatasi
                                untuk Owner &amp; Administrator.
                            </p>
                        </div>
                        <button
                            type="button"
                            onClick={() => router.post('/orders/sync-all')}
                            className="inline-flex items-center gap-1.5 rounded-xl bg-white px-4 py-2.5 text-xs font-bold text-navy shadow-sm hover:bg-white/95"
                        >
                            <RefreshCw className="h-3.5 w-3.5" />
                            Sinkron Pesanan
                        </button>
                    </div>

                    <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
                        <Link
                            href="/orders?status=ready_to_ship"
                            className="rounded-2xl border border-border-subtle bg-surface p-4 shadow-xs hover:border-navy/40"
                        >
                            <p className="text-xs font-medium text-text-muted">
                                Perlu Dikirim
                            </p>
                            <p className="tabular-nums mt-1 text-2xl font-extrabold text-navy">
                                {kpis.ready_to_ship}
                            </p>
                            <p className="mt-0.5 text-[11px] text-text-muted">
                                Antrean cetak resi &amp; packing
                            </p>
                        </Link>
                        <Link
                            href="/orders"
                            className="rounded-2xl border border-border-subtle bg-surface p-4 shadow-xs hover:border-navy/40"
                        >
                            <p className="text-xs font-medium text-text-muted">
                                Order Masuk Hari Ini
                            </p>
                            <p className="tabular-nums mt-1 text-2xl font-extrabold text-text-primary">
                                {kpis.new_orders_today}
                            </p>
                            <p className="mt-0.5 text-[11px] text-text-muted">
                                Total {kpis.total_orders} pesanan terbayar
                            </p>
                        </Link>
                        <Link
                            href="/inventory"
                            className="rounded-2xl border border-border-subtle bg-surface p-4 shadow-xs hover:border-navy/40"
                        >
                            <p className="text-xs font-medium text-text-muted">
                                Unit Keluar
                            </p>
                            <p className="tabular-nums mt-1 text-2xl font-extrabold text-text-primary">
                                {kpis.total_units} pcs
                            </p>
                            <p className="mt-0.5 text-[11px] text-text-muted">
                                {kpis.low_stock_count}/{kpis.total_skus} SKU
                                batas buffer
                            </p>
                        </Link>
                        <Link
                            href="/customers"
                            className="rounded-2xl border border-border-subtle bg-surface p-4 shadow-xs hover:border-navy/40"
                        >
                            <p className="text-xs font-medium text-text-muted">
                                Pelanggan CRM
                            </p>
                            <p className="tabular-nums mt-1 text-2xl font-extrabold text-text-primary">
                                {kpis.total_customers}
                            </p>
                            <p className="mt-0.5 text-[11px] text-text-muted">
                                {kpis.active_vips} member VIP aktif
                            </p>
                        </Link>
                    </div>

                    <div className="grid gap-5 lg:grid-cols-2">
                        <SectionCard
                            title="Antrean Pesanan Terbaru"
                            action={
                                <Link
                                    href="/orders"
                                    className="text-xs font-semibold text-navy hover:underline"
                                >
                                    Kelola Order →
                                </Link>
                            }
                        >
                            <div className="divide-y divide-border-subtle">
                                {recentOrders.length === 0 ? (
                                    <p className="py-6 text-center text-xs text-text-muted">
                                        Belum ada pesanan masuk.
                                    </p>
                                ) : (
                                    recentOrders.map((order) => (
                                        <Link
                                            key={order.id}
                                            href={`/orders/${order.id}`}
                                            className="flex items-center justify-between py-2.5 hover:bg-surface-muted/50"
                                        >
                                            <div className="min-w-0 pr-2">
                                                <div className="flex items-center gap-1.5">
                                                    <span className="font-mono text-xs font-bold text-navy">
                                                        {order.order_number}
                                                    </span>
                                                    <span
                                                        className={`rounded-md border px-1.5 py-0.5 text-[9px] font-semibold uppercase ${channelBadgeClass(order.channel_code)}`}
                                                    >
                                                        {order.channel_name}
                                                    </span>
                                                </div>
                                                <p className="truncate text-xs text-text-muted">
                                                    {order.buyer_name} ·{' '}
                                                    {formatDateTime(
                                                        order.ordered_at,
                                                    )}
                                                </p>
                                            </div>
                                            <span
                                                className={`shrink-0 rounded-md border px-2 py-0.5 text-[10px] font-semibold uppercase ${statusBadgeClass(order.status_unified)}`}
                                            >
                                                {order.status_label}
                                            </span>
                                        </Link>
                                    ))
                                )}
                            </div>
                        </SectionCard>

                        <SectionCard
                            title="Stok Mendekati Buffer & Produk Keluar"
                            action={
                                <Link
                                    href="/inventory"
                                    className="text-xs font-semibold text-navy hover:underline"
                                >
                                    Kelola Stok →
                                </Link>
                            }
                        >
                            <div className="space-y-4">
                                <div>
                                    <p className="mb-2 text-xs font-bold text-text-muted">
                                        Perlu Restock / Cek Fisik
                                    </p>
                                    {lowStockItems.length === 0 ? (
                                        <p className="rounded-xl bg-surface-muted px-3 py-2 text-xs text-text-muted">
                                            Semua stok berada pada level aman.
                                        </p>
                                    ) : (
                                        <div className="space-y-1.5">
                                            {lowStockItems.map((item) => (
                                                <div
                                                    key={item.id}
                                                    className="flex items-center justify-between rounded-xl border border-border-subtle px-3 py-2 text-xs"
                                                >
                                                    <span className="truncate pr-2 font-semibold">
                                                        {item.sku} — {item.name}
                                                    </span>
                                                    <span className="tabular-nums font-bold text-rose-600">
                                                        {item.effective_stock}{' '}
                                                        pcs
                                                    </span>
                                                </div>
                                            ))}
                                        </div>
                                    )}
                                </div>

                                <div>
                                    <p className="mb-2 text-xs font-bold text-text-muted">
                                        Unit Produk Keluar Terbanyak
                                    </p>
                                    <div className="space-y-2">
                                        {bestSellers.slice(0, 4).map((b) => (
                                            <div
                                                key={b.sku}
                                                className="flex items-center justify-between text-xs"
                                            >
                                                <span className="truncate pr-2 font-medium">
                                                    {b.product_name} ({b.sku})
                                                </span>
                                                <span className="tabular-nums font-bold text-navy">
                                                    {b.qty} pcs
                                                </span>
                                            </div>
                                        ))}
                                    </div>
                                </div>
                            </div>
                        </SectionCard>
                    </div>

                    <SectionCard
                        title="Tugas Harian & Feedback"
                        subtitle={`Total ${taskSummary.total} tugas · ${taskSummary.pending + taskSummary.in_progress + taskSummary.revision} aktif`}
                        action={
                            <Link
                                href="/tasks"
                                className="inline-flex items-center gap-1 rounded-xl bg-navy px-3 py-1.5 text-xs font-bold text-white hover:bg-navy-hover"
                            >
                                <ClipboardCheck className="h-3.5 w-3.5" />
                                Buka Tugas &amp; Balas Pesan
                            </Link>
                        }
                    >
                        {dailyTasks.length === 0 ? (
                            <p className="py-6 text-center text-xs text-text-muted">
                                Belum ada tugas harian yang diberikan Owner.
                            </p>
                        ) : (
                            <div className="space-y-2.5">
                                {dailyTasks.map((t) => (
                                    <div
                                        key={t.id}
                                        className="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-border-subtle bg-surface-muted/40 p-3.5"
                                    >
                                        <div className="min-w-0">
                                            <div className="flex flex-wrap items-center gap-1.5">
                                                <span className="rounded-md border border-navy/25 bg-navy/10 px-2 py-0.5 text-[10px] font-bold text-navy uppercase">
                                                    {t.status_label}
                                                </span>
                                                <span className="text-[11px] text-text-muted">
                                                    {t.task_date}
                                                    {t.due_time
                                                        ? ` · ${t.due_time} WIB`
                                                        : ''}
                                                </span>
                                                <span className="inline-flex items-center gap-1 text-[11px] font-semibold text-navy">
                                                    <MessageSquare className="h-3 w-3" />
                                                    {t.messages_count} balasan
                                                </span>
                                            </div>
                                            <p className="mt-1 text-xs font-bold text-text-primary">
                                                {t.title}
                                            </p>
                                            <p className="text-[11px] text-text-muted">
                                                Dari {t.creator_name} · Untuk{' '}
                                                {t.assignee_name}
                                            </p>
                                        </div>

                                        <div className="flex shrink-0 items-center gap-1.5">
                                            {t.status !== 'in_progress' &&
                                                t.status !== 'completed' && (
                                                    <button
                                                        type="button"
                                                        onClick={() =>
                                                            router.patch(
                                                                `/tasks/${t.id}/status`,
                                                                {
                                                                    status: 'in_progress',
                                                                },
                                                            )
                                                        }
                                                        className="rounded-lg border border-sky-200 bg-sky-50 px-2.5 py-1 text-[11px] font-bold text-sky-700"
                                                    >
                                                        Kerjakan
                                                    </button>
                                                )}
                                            <Link
                                                href="/tasks"
                                                className="rounded-lg bg-navy px-3 py-1 text-[11px] font-bold text-white"
                                            >
                                                Feedback / Balas
                                            </Link>
                                        </div>
                                    </div>
                                ))}
                            </div>
                        )}
                    </SectionCard>
                </div>
            </>
        );
    }

    return (
        <>
            <Head title="Dashboard Omnichannel" />

            <div className="space-y-5">
                {/* Mobile Hero App View (< lg) mengikuti gaya mobile UI di referensi */}
                <div className="space-y-4 lg:hidden">
                    <div className="flex items-center justify-between">
                        <div>
                            <p className="text-xs font-medium text-text-muted">
                                Halo, {auth.user?.name ?? 'Admin Junso'}
                            </p>
                            <h1 className="text-xl font-extrabold tracking-tight text-text-primary">
                                Ringkasan Bisnis
                            </h1>
                        </div>
                        <button
                            type="button"
                            onClick={() => router.post('/orders/sync-all')}
                            className="inline-flex items-center gap-1.5 rounded-xl bg-surface px-3 py-2 text-xs font-semibold text-navy shadow-xs border border-border-subtle"
                        >
                            <RefreshCw className="h-3.5 w-3.5" />
                            Sinkron
                        </button>
                    </div>

                    {/* Kartu Hero Gradient Ungu-Indigo + Sparkline Putih */}
                    <div className="rounded-2xl bg-gradient-to-br from-[#6355EB] via-[#5344DC] to-[#3B2DC2] p-5 text-white shadow-[0_12px_28px_rgba(91,76,228,0.28)]">
                        <div className="flex items-center justify-between gap-2">
                            <span className="text-xs font-medium text-white/80">
                                Total Omzet ({granularityLabel})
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

                        <div className="tabular-nums mt-2 flex items-center justify-between text-[11px] text-white/80">
                            <span>
                                Net {formatRupiahCompact(kpis.net_payout)}
                            </span>
                            <span>
                                {kpis.total_orders} lunas · {kpis.total_units}{' '}
                                pcs
                            </span>
                        </div>
                    </div>

                    {/* Quick Overview 2x2 Grid */}
                    <div>
                        <div className="mb-2.5 flex items-center justify-between">
                            <h2 className="text-sm font-bold text-text-primary">
                                Ringkasan Cepat
                            </h2>
                            <a
                                href={`/reports/export?mode=${granularity}&period=${period}`}
                                className="text-xs font-semibold text-navy"
                            >
                                Unduh CSV →
                            </a>
                        </div>
                        <div className="grid grid-cols-2 gap-3">
                            <Link
                                href="/orders"
                                className="rounded-2xl border border-border-subtle bg-surface p-3.5 shadow-xs"
                            >
                                <div className="flex items-center gap-2.5">
                                    <span className="flex h-9 w-9 items-center justify-center rounded-xl bg-indigo-50 text-navy">
                                        <ShoppingBag className="h-4 w-4" />
                                    </span>
                                    <div>
                                        <p className="text-[11px] text-text-muted">
                                            Order Lunas
                                        </p>
                                        <p className="tabular-nums text-base font-extrabold text-text-primary">
                                            {kpis.total_orders}
                                        </p>
                                    </div>
                                </div>
                            </Link>

                            <Link
                                href="/orders?status=ready_to_ship"
                                className="rounded-2xl border border-border-subtle bg-surface p-3.5 shadow-xs"
                            >
                                <div className="flex items-center gap-2.5">
                                    <span className="flex h-9 w-9 items-center justify-center rounded-xl bg-emerald-50 text-emerald-600">
                                        <TrendingUp className="h-4 w-4" />
                                    </span>
                                    <div>
                                        <p className="text-[11px] text-text-muted">
                                            Siap Kirim
                                        </p>
                                        <p className="tabular-nums text-base font-extrabold text-text-primary">
                                            {kpis.ready_to_ship}
                                        </p>
                                    </div>
                                </div>
                            </Link>

                            <Link
                                href="/customers"
                                className="rounded-2xl border border-border-subtle bg-surface p-3.5 shadow-xs"
                            >
                                <div className="flex items-center gap-2.5">
                                    <span className="flex h-9 w-9 items-center justify-center rounded-xl bg-pink-50 text-accent">
                                        <Users className="h-4 w-4" />
                                    </span>
                                    <div>
                                        <p className="text-[11px] text-text-muted">
                                            Pelanggan
                                        </p>
                                        <p className="tabular-nums text-base font-extrabold text-text-primary">
                                            {kpis.total_customers}
                                        </p>
                                    </div>
                                </div>
                            </Link>

                            <Link
                                href="/inventory"
                                className="rounded-2xl border border-border-subtle bg-surface p-3.5 shadow-xs"
                            >
                                <div className="flex items-center gap-2.5">
                                    <span className="flex h-9 w-9 items-center justify-center rounded-xl bg-amber-50 text-amber-600">
                                        <Boxes className="h-4 w-4" />
                                    </span>
                                    <div>
                                        <p className="text-[11px] text-text-muted">
                                            Unit Terjual
                                        </p>
                                        <p className="tabular-nums text-base font-extrabold text-text-primary">
                                            {kpis.total_units} pcs
                                        </p>
                                    </div>
                                </div>
                            </Link>
                        </div>
                    </div>
                </div>

                {/* Desktop Toolbar Filter Periode & Aksi */}
                <div className="flex flex-wrap items-center justify-between gap-3 rounded-2xl border border-border-subtle bg-surface px-4 py-3 shadow-[0_4px_16px_rgba(23,26,47,0.03)]">
                    <div className="flex flex-wrap items-center gap-1.5">
                        <span className="mr-1 text-xs font-semibold text-text-muted">
                            Rentang:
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
                                        ? 'bg-navy text-white shadow-xs'
                                        : 'bg-surface-muted text-text-muted hover:text-text-primary'
                                }`}
                            >
                                {opt.label}
                            </button>
                        ))}
                    </div>

                    <div className="hidden items-center gap-2 lg:flex">
                        <a
                            href={`/reports/export?mode=${granularity}&period=${period}`}
                            className="inline-flex items-center gap-1.5 rounded-xl border border-border-subtle bg-surface px-3.5 py-2 text-xs font-semibold text-text-primary transition-colors hover:border-navy hover:text-navy"
                        >
                            <Download className="h-3.5 w-3.5" />
                            Export CSV {granularityLabel}
                        </a>
                        <button
                            type="button"
                            onClick={() => router.post('/orders/sync-all')}
                            className="inline-flex items-center gap-1.5 rounded-xl bg-navy px-4 py-2 text-xs font-semibold text-white shadow-[0_6px_16px_rgba(91,76,228,0.24)] transition-colors hover:bg-navy-hover"
                        >
                            <RefreshCw className="h-3.5 w-3.5" />
                            Sinkron Semua Kanal
                        </button>
                    </div>
                </div>

                {/* Desktop Row 1: 4 Mini Sparkline Cards + Pipeline/Channel Breakdown (CRMX Style) */}
                <div className="hidden gap-4 lg:grid lg:grid-cols-12">
                    <div className="grid grid-cols-4 gap-4 lg:col-span-8">
                        <SparkKpiCard
                            title="Pelanggan CRM"
                            value={kpis.total_customers.toLocaleString('id-ID')}
                            badge={`${kpis.active_vips} VIP`}
                            badgePositive
                            iconBg="bg-[#F0EEFF] text-[#5B4CE4]"
                            icon={<Users className="h-4 w-4" />}
                            sparkColor="#5B4CE4"
                            sparkVariant="line"
                            series={orderSeries}
                            href="/customers"
                        />
                        <SparkKpiCard
                            title="Omzet Bruto"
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
                            iconBg="bg-[#FDF2F8] text-[#EC4899]"
                            icon={<BarChart3 className="h-4 w-4" />}
                            sparkColor="#EC4899"
                            sparkVariant="bars"
                            series={grossSeries}
                        />
                        <SparkKpiCard
                            title="Pesanan Lunas"
                            value={`${kpis.total_orders} Order`}
                            badge={`${kpis.ready_to_ship} siap`}
                            badgePositive={kpis.ready_to_ship >= 0}
                            iconBg="bg-lime-50 text-lime-700"
                            icon={<ShoppingBag className="h-4 w-4" />}
                            sparkColor="#A3B82B"
                            sparkVariant="line"
                            series={netSeries}
                            href="/orders"
                        />
                        <SparkKpiCard
                            title="Unit Terjual"
                            value={`${kpis.total_units} pcs`}
                            badge={`${kpis.low_stock_count} low`}
                            badgePositive={kpis.low_stock_count === 0}
                            iconBg="bg-slate-100 text-slate-700"
                            icon={<Boxes className="h-4 w-4" />}
                            sparkColor="#334155"
                            sparkVariant="area"
                            series={unitSeries}
                            href="/inventory"
                        />
                    </div>

                    <div className="rounded-2xl border border-border-subtle bg-surface p-5 shadow-[0_6px_24px_rgba(23,26,47,0.04)] lg:col-span-4">
                        <div className="mb-3 flex items-center justify-between">
                            <h2 className="text-sm font-bold text-text-primary">
                                Komposisi Kanal
                            </h2>
                            <Link
                                href="/channels"
                                className="text-[11px] font-semibold text-navy hover:underline"
                            >
                                Kanal →
                            </Link>
                        </div>
                        <ChannelShareDonut channels={channelBreakdown} />
                    </div>
                </div>

                {/* Row 2: Laporan Harian/Bulanan/Tahunan Table (8 cols) + Pesanan Terbaru Inbox (4 cols) */}
                <div className="grid gap-5 xl:grid-cols-12">
                    <SectionCard
                        title={`Laporan Hasil Penjualan (${granularityLabel})`}
                        subtitle="Rekap terbayar lintas Website junso.id, Shopee & TikTok Shop"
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
                                                    ? 'bg-navy text-white shadow-xs'
                                                    : 'text-text-muted hover:text-text-primary'
                                            }`}
                                        >
                                            {tab.label}
                                        </button>
                                    ))}
                                </div>
                                <a
                                    href={`/reports/export?mode=${granularity}&period=${period}`}
                                    className="rounded-xl border border-border-subtle bg-surface px-3 py-1.5 text-xs font-semibold text-text-muted transition-colors hover:border-navy hover:text-navy"
                                >
                                    CSV
                                </a>
                            </div>
                        }
                    >
                        {activeRows.length === 0 ? (
                            <p className="py-10 text-center text-xs text-text-muted">
                                Belum ada transaksi terbayar pada rentang
                                periode ini.
                            </p>
                        ) : (
                            <>
                                {/* Desktop Table (CRMX Deals Analytics style) */}
                                <div className="hidden overflow-x-auto md:block">
                                    <table className="w-full text-left text-xs">
                                        <thead className="border-b border-border-subtle text-[11px] font-semibold text-text-muted">
                                            <tr>
                                                <th className="py-2.5 pr-3">
                                                    Periode
                                                </th>
                                                <th className="px-2 py-2.5 text-right">
                                                    Total Omzet
                                                </th>
                                                <th className="px-2 py-2.5 text-right">
                                                    Order
                                                </th>
                                                <th className="px-2 py-2.5 text-right">
                                                    Unit
                                                </th>
                                                <th className="px-3 py-2.5">
                                                    Kontribusi
                                                </th>
                                                <th className="py-2.5 pl-2 text-right">
                                                    Net Payout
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
                                                            ? '#EC4899'
                                                            : '#5B4CE4';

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
                                                    AOV{' '}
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

                                {/* Mobile Stacked Cards */}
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
                                                <span className="tabular-nums text-xs font-extrabold text-navy">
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
                                                    Net{' '}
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

                    {/* Pesanan Terbaru Inbox (CRMX Support Inbox style) */}
                    <SectionCard
                        title="Pesanan Masuk Terbaru"
                        subtitle="Pembaruan real-time dari Website, Shopee & TikTok"
                        className="xl:col-span-4"
                        action={
                            <Link
                                href="/orders"
                                className="rounded-xl border border-border-subtle px-3 py-1 text-xs font-semibold text-text-muted hover:border-navy hover:text-navy"
                            >
                                Lihat Semua
                            </Link>
                        }
                    >
                        <div className="divide-y divide-border-subtle">
                            {recentOrders.length === 0 ? (
                                <p className="py-8 text-center text-xs text-text-muted">
                                    Belum ada pesanan masuk pada rentang ini.
                                </p>
                            ) : (
                                recentOrders.map((order, idx) => (
                                    <div
                                        key={order.id}
                                        className="flex items-center justify-between gap-2.5 py-3"
                                    >
                                        <div className="flex min-w-0 items-center gap-2.5">
                                            <span
                                                className={`flex h-9 w-9 shrink-0 items-center justify-center rounded-full text-xs font-bold text-white ${
                                                    idx % 2 === 0
                                                        ? 'bg-navy'
                                                        : 'bg-accent'
                                                }`}
                                            >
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
                                                <div className="mt-0.5 flex items-center gap-1">
                                                    <span
                                                        className={`rounded-md border px-1.5 py-0.5 text-[9px] font-semibold uppercase ${channelBadgeClass(order.channel_code)}`}
                                                    >
                                                        {order.channel_name}
                                                    </span>
                                                    <span
                                                        className={`rounded-md border px-1.5 py-0.5 text-[9px] font-semibold uppercase ${statusBadgeClass(order.status_unified)}`}
                                                    >
                                                        {order.status_label}
                                                    </span>
                                                </div>
                                            </div>
                                        </div>

                                        <Link
                                            href={`/orders/${order.id}`}
                                            className="shrink-0 rounded-xl bg-rose-50 px-3 py-1.5 text-[11px] font-bold text-accent transition-colors hover:bg-accent hover:text-white"
                                        >
                                            Detail
                                        </Link>
                                    </div>
                                ))
                            )}
                        </div>
                    </SectionCard>
                </div>

                {/* Row 3: Dual Line/Bar Diagram (6 cols) + Periode & RFM (3 cols) + Violet AI Insight Card (3 cols) */}
                <div className="grid gap-5 xl:grid-cols-12">
                    <SectionCard
                        title={`Diagram Penjualan ${granularityLabel}`}
                        subtitle="Sentuh atau arahkan kursor pada grafik untuk melihat rincian per kanal"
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
                                    Garis Tren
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
                                    Batang Kanal
                                </button>
                            </div>
                        }
                    >
                        <DualTrendAreaChart
                            rows={activeRows}
                            chartType={chartType}
                        />
                    </SectionCard>

                    {/* Perbandingan Harian/Bulanan/Tahunan + Top Segmen RFM */}
                    <SectionCard
                        title="Perbandingan & RFM"
                        subtitle="Hari ini, Bulan ini & Tahun ini"
                        className="xl:col-span-3"
                    >
                        <div className="space-y-3">
                            {periodComparison &&
                                (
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
                                                ? 'border-navy bg-navy/5'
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
                                                        box.data.growth_pct >=
                                                        0
                                                            ? 'text-success'
                                                            : 'text-danger'
                                                    }`}
                                                >
                                                    {box.data.growth_pct >=
                                                    0 ? (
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
                                        <p className="tabular-nums mt-1 text-sm font-extrabold text-text-primary">
                                            {formatRupiah(box.data.gross)}
                                        </p>
                                    </button>
                                ))}

                            <div className="border-t border-border-subtle pt-3">
                                <p className="mb-2 text-[11px] font-bold text-text-muted">
                                    Segmen Pelanggan
                                </p>
                                <div className="flex flex-wrap gap-1.5">
                                    {rfmBreakdown
                                        .filter((r) => r.count > 0)
                                        .slice(0, 4)
                                        .map((seg) => (
                                            <Link
                                                key={seg.value}
                                                href={`/customers?segment=${seg.value}`}
                                                className={`rounded-lg border px-2 py-1 text-[10px] font-bold ${rfmBadgeClass(seg.value)}`}
                                            >
                                                {seg.label} ({seg.count})
                                            </Link>
                                        ))}
                                </div>
                            </div>
                        </div>
                    </SectionCard>

                    {/* Kartu Analisis AI Gradient Ungu-Violet (CRMX Bottom-Right style) */}
                    <section className="flex flex-col justify-between rounded-2xl bg-gradient-to-br from-[#6D5CEB] via-[#5B4CE4] to-[#8B5CF6] p-5 text-white shadow-[0_12px_30px_rgba(91,76,228,0.28)] xl:col-span-3">
                        <div>
                            <span className="inline-block rounded-full bg-white/20 px-2.5 py-0.5 text-[10px] font-bold uppercase">
                                Analisis {summary?.provider ?? 'Hub'}
                            </span>
                            <h2 className="mt-3 text-base font-extrabold leading-snug">
                                {summary?.headline ??
                                    'Ringkasan operasional siap dianalisis.'}
                            </h2>
                            <ul className="mt-3 space-y-1.5 text-xs text-white/90">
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
                                            className="font-semibold"
                                        >
                                            → {a}
                                        </li>
                                    ))}
                            </ul>
                        </div>

                        <div className="mt-5 flex flex-wrap gap-2">
                            <button
                                type="button"
                                onClick={refreshAiSummary}
                                disabled={loadingSummary}
                                className="flex-1 rounded-full bg-white px-4 py-2 text-xs font-bold text-navy shadow-sm transition-transform hover:scale-[1.01] disabled:opacity-60"
                            >
                                {loadingSummary
                                    ? 'Menganalisis...'
                                    : 'Perbarui Analisis'}
                            </button>
                            <Link
                                href="/customers"
                                className="rounded-full border border-white/35 px-3.5 py-2 text-xs font-semibold text-white hover:bg-white/10"
                            >
                                CRM
                            </Link>
                        </div>
                    </section>
                </div>

                {/* Kanal Live/Sandbox + Produk Terlaris & Monitoring Stok */}
                <div className="grid gap-5 xl:grid-cols-12">
                    <SectionCard
                        title="Status Kanal & Simulasi Marketplace"
                        subtitle="Website junso.id menarik data live; Shopee & TikTok siap Live API atau Simulasi Sandbox"
                        className="xl:col-span-6"
                        action={
                            <Link
                                href="/channels"
                                className="text-xs font-semibold text-navy hover:underline"
                            >
                                Kelola Kanal →
                            </Link>
                        }
                    >
                        <div className="grid gap-3 sm:grid-cols-3">
                            {channelBreakdown.map((ch) => (
                                <div
                                    key={ch.id}
                                    className="flex flex-col justify-between rounded-xl border border-border-subtle bg-surface-muted/40 p-3.5"
                                >
                                    <div>
                                        <div className="flex items-center justify-between gap-1">
                                            <span
                                                className={`rounded-md border px-1.5 py-0.5 text-[9px] font-bold uppercase ${channelBadgeClass(ch.code)}`}
                                            >
                                                {ch.name === 'Website junso.id'
                                                    ? 'Website'
                                                    : ch.name}
                                            </span>
                                            <span
                                                className={`rounded-full border px-1.5 py-0.5 text-[9px] font-bold uppercase ${
                                                    ch.is_api_configured
                                                        ? 'border-emerald-200 bg-emerald-50 text-emerald-700'
                                                        : 'border-amber-200 bg-amber-50 text-amber-700'
                                                }`}
                                            >
                                                {ch.is_api_configured
                                                    ? 'LIVE'
                                                    : 'SANDBOX'}
                                            </span>
                                        </div>
                                        <p className="tabular-nums mt-2.5 text-sm font-extrabold text-text-primary">
                                            {formatRupiahCompact(
                                                ch.gross_amount,
                                            )}
                                        </p>
                                        <p className="tabular-nums text-[10px] text-text-muted">
                                            {ch.orders_count} order ·{' '}
                                            {ch.units_sold} pcs
                                        </p>
                                        <p className="mt-1 text-[10px] text-text-muted">
                                            {formatDateTime(ch.last_synced_at)}
                                        </p>
                                    </div>

                                    <div className="mt-3 flex gap-1.5">
                                        {ch.code === 'web_junso' ||
                                        ch.is_api_configured ? (
                                            <button
                                                type="button"
                                                onClick={() =>
                                                    router.post(
                                                        `/channels/${ch.id}/sync-orders`,
                                                    )
                                                }
                                                className="w-full rounded-lg bg-navy px-2.5 py-1.5 text-[10px] font-bold text-white hover:bg-navy-hover"
                                            >
                                                Tarik Live
                                            </button>
                                        ) : (
                                            <>
                                                <button
                                                    type="button"
                                                    onClick={() =>
                                                        router.post(
                                                            `/channels/${ch.id}/simulate-order`,
                                                        )
                                                    }
                                                    className="inline-flex flex-1 items-center justify-center gap-1 rounded-lg border border-navy/40 bg-surface px-2 py-1.5 text-[10px] font-bold text-navy hover:bg-navy hover:text-white"
                                                >
                                                    <FlaskConical className="h-3 w-3" />
                                                    Simulasi
                                                </button>
                                                <Link
                                                    href="/settings"
                                                    className="rounded-lg border border-border-subtle bg-surface px-2 py-1.5 text-[10px] font-semibold text-text-muted"
                                                >
                                                    Key
                                                </Link>
                                            </>
                                        )}
                                    </div>
                                </div>
                            ))}
                        </div>
                    </SectionCard>

                    <SectionCard
                        title="Produk Terlaris & Monitoring Stok"
                        className="xl:col-span-6"
                        action={
                            <Link
                                href="/inventory"
                                className="text-xs font-semibold text-navy hover:underline"
                            >
                                Semua SKU →
                            </Link>
                        }
                    >
                        <div className="grid gap-5 md:grid-cols-2">
                            <div>
                                <p className="mb-2.5 text-xs font-bold text-text-muted">
                                    SKU Terlaris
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

                            <div>
                                <p className="mb-2.5 flex items-center gap-1.5 text-xs font-bold text-text-muted">
                                    <Activity className="h-3.5 w-3.5 text-navy" />
                                    Stok &amp; Log Terbaru ({totalCustomersRfm}{' '}
                                    CRM)
                                </p>
                                {lowStockItems.length > 0 ? (
                                    <div className="mb-2.5 space-y-1.5">
                                        {lowStockItems
                                            .slice(0, 2)
                                            .map((item) => (
                                                <div
                                                    key={item.id}
                                                    className="flex items-center justify-between rounded-xl border border-rose-200 bg-rose-50/70 px-3 py-1.5 text-xs"
                                                >
                                                    <span className="truncate pr-2 font-semibold text-rose-900">
                                                        {item.sku}
                                                    </span>
                                                    <span className="tabular-nums font-bold text-rose-700">
                                                        {item.effective_stock}{' '}
                                                        pcs
                                                    </span>
                                                </div>
                                            ))}
                                    </div>
                                ) : null}
                                <div className="space-y-1.5">
                                    {recentLogs.slice(0, 3).map((log) => (
                                        <div
                                            key={log.id}
                                            className="flex items-center justify-between gap-2 text-[11px]"
                                        >
                                            <span className="truncate text-text-muted">
                                                [{log.channel_name}] {log.topic}
                                            </span>
                                            <span
                                                className={`shrink-0 rounded-md border px-1.5 py-0.5 text-[9px] font-bold uppercase ${statusBadgeClass(log.status)}`}
                                            >
                                                {log.status}
                                            </span>
                                        </div>
                                    ))}
                                </div>
                            </div>
                        </div>
                    </SectionCard>
                </div>

                {/* Pelaporan Tugas Harian Tim (Owner & Administrator) */}
                <SectionCard
                    title="Pelaporan Tugas Harian & Feedback Karyawan"
                    subtitle={`${taskSummary.submitted} menunggu review · ${taskSummary.in_progress + taskSummary.pending} aktif · ${taskSummary.completed} disetujui selesai`}
                    action={
                        <Link
                            href="/tasks"
                            className="inline-flex items-center gap-1.5 rounded-xl bg-navy px-3.5 py-2 text-xs font-bold text-white hover:bg-navy-hover"
                        >
                            <ClipboardCheck className="h-3.5 w-3.5" />
                            Kelola &amp; Buat Tugas
                        </Link>
                    }
                >
                    {dailyTasks.length === 0 ? (
                        <p className="py-4 text-center text-xs text-text-muted">
                            Belum ada tugas harian dibuat. Klik &ldquo;Kelola &amp; Buat Tugas&rdquo; untuk menugaskan karyawan.
                        </p>
                    ) : (
                        <div className="grid gap-3 md:grid-cols-2 lg:grid-cols-3">
                            {dailyTasks.slice(0, 3).map((t) => (
                                <Link
                                    key={t.id}
                                    href="/tasks"
                                    className="rounded-xl border border-border-subtle bg-surface-muted/40 p-3.5 transition-colors hover:border-navy/40"
                                >
                                    <div className="flex items-center justify-between gap-2">
                                        <span className="rounded-md border border-navy/25 bg-navy/10 px-2 py-0.5 text-[10px] font-bold text-navy uppercase">
                                            {t.status_label}
                                        </span>
                                        <span className="inline-flex items-center gap-1 text-[11px] font-semibold text-text-muted">
                                            <MessageSquare className="h-3 w-3 text-navy" />
                                            {t.messages_count} pesan
                                        </span>
                                    </div>
                                    <p className="mt-2 line-clamp-2 text-xs font-bold text-text-primary">
                                        {t.title}
                                    </p>
                                    <p className="mt-1 text-[11px] text-text-muted">
                                        Untuk: {t.assignee_name} · {t.task_date}
                                    </p>
                                </Link>
                            ))}
                        </div>
                    )}
                </SectionCard>
            </div>
        </>
    );
}

function SparkKpiCard({
    title,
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
        <div className="flex h-full flex-col justify-between rounded-2xl border border-border-subtle bg-surface p-4 shadow-[0_6px_24px_rgba(23,26,47,0.04)] transition-all hover:-translate-y-0.5 hover:border-navy/35">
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

                <p className="mt-3 text-xs font-medium text-text-muted">
                    {title}
                </p>
                <p
                    title={titleAttr}
                    className="tabular-nums mt-0.5 text-lg font-extrabold tracking-tight text-text-primary"
                >
                    {value}
                </p>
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
