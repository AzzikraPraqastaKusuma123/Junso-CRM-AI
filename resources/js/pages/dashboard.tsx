import { Head, Link, router, usePage } from '@inertiajs/react';
import {
    ArrowDownRight,
    ArrowUpRight,
    Calendar,
    Download,
    FlaskConical,
    RefreshCw,
} from 'lucide-react';
import { useState } from 'react';
import { ChannelShareDonut, SalesReportChart } from '@/components/charts';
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
    DashboardPeriod,
    ExecutiveSummary,
    PeriodComparison,
    PeriodReportRow,
    ReportGranularity,
    SharedProps,
} from '@/types';

type DashboardProps = SharedProps & {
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
        gross_amount: number;
        net_payout: number;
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
    executiveSummary: ExecutiveSummary;
};

export default function Dashboard() {
    const {
        period,
        kpis,
        periodComparison,
        channelBreakdown,
        bestSellers,
        reports,
        rfmBreakdown,
        recentOrders,
        lowStockItems,
        recentLogs,
        executiveSummary: initialSummary,
    } = usePage<DashboardProps>().props;

    const [granularity, setGranularity] =
        useState<ReportGranularity>('monthly');
    const [chartMetric, setChartMetric] = useState<'gross' | 'net'>('gross');
    const [summary, setSummary] = useState<ExecutiveSummary>(initialSummary);
    const [loadingSummary, setLoadingSummary] = useState(false);

    const activeReportRows = reports[granularity] ?? [];
    const totalBestSellerQty = Math.max(
        1,
        ...bestSellers.map((item) => item.qty),
    );
    const totalCustomersRfm = Math.max(
        1,
        rfmBreakdown.reduce((acc, r) => acc + r.count, 0),
    );

    const totals = activeReportRows.reduce(
        (acc, row) => ({
            orders: acc.orders + row.orders_count,
            units: acc.units + row.units_sold,
            web: acc.web + row.channels.web_junso.gross,
            shopee: acc.shopee + row.channels.shopee.gross,
            tiktok: acc.tiktok + row.channels.tiktok.gross,
            gross: acc.gross + row.gross_amount,
            fee: acc.fee + row.platform_fee,
            net: acc.net + row.net_payout,
        }),
        {
            orders: 0,
            units: 0,
            web: 0,
            shopee: 0,
            tiktok: 0,
            gross: 0,
            fee: 0,
            net: 0,
        },
    );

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

    return (
        <>
            <Head title="Dasbor & Laporan Penjualan" />

            <div className="space-y-6">
                {/* Header Halaman */}
                <div className="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
                    <div>
                        <h1 className="text-xl font-bold tracking-tight text-text-primary sm:text-2xl">
                            Ringkasan & Laporan Penjualan
                        </h1>
                        <p className="mt-0.5 text-xs text-text-muted sm:text-sm">
                            Konsolidasi omzet, laporan harian–tahunan, dan stok
                            dari Website junso.id, Shopee & TikTok Shop.
                        </p>
                    </div>

                    <div className="flex flex-wrap items-center gap-2">
                        <a
                            href={`/reports/export?period=${period}`}
                            className="inline-flex items-center gap-1.5 rounded-lg border border-border-subtle bg-surface px-3.5 py-2 text-xs font-semibold text-text-primary transition-colors hover:border-navy hover:text-navy"
                        >
                            <Download className="h-3.5 w-3.5" />
                            Unduh CSV Order
                        </a>
                        <button
                            type="button"
                            onClick={() => router.post('/orders/sync-all')}
                            className="inline-flex items-center gap-1.5 rounded-lg bg-navy px-4 py-2 text-xs font-semibold text-white transition-colors hover:bg-navy-hover"
                        >
                            <RefreshCw className="h-3.5 w-3.5" />
                            Sinkron Semua Kanal
                        </button>
                    </div>
                </div>

                {/* Strip Perbandingan Cepat Harian · Bulanan · Tahunan */}
                <div className="grid gap-3 md:grid-cols-3">
                    {(
                        [
                            {
                                key: 'daily',
                                title: 'Penjualan Harian',
                                data: periodComparison.daily,
                                prevText: 'vs kemarin',
                            },
                            {
                                key: 'monthly',
                                title: 'Penjualan Bulanan',
                                data: periodComparison.monthly,
                                prevText: 'vs bulan lalu',
                            },
                            {
                                key: 'yearly',
                                title: 'Penjualan Tahunan',
                                data: periodComparison.yearly,
                                prevText: 'vs tahun lalu',
                            },
                        ] as const
                    ).map((item) => (
                        <button
                            key={item.key}
                            type="button"
                            onClick={() => setGranularity(item.key)}
                            className={`rounded-xl border p-4 text-left transition-all ${
                                granularity === item.key
                                    ? 'border-navy bg-surface ring-1 ring-navy/20'
                                    : 'border-border-subtle bg-surface hover:border-navy/40'
                            }`}
                        >
                            <div className="flex items-center justify-between gap-2">
                                <span className="inline-flex items-center gap-1.5 text-xs font-medium text-text-muted">
                                    <Calendar className="h-3.5 w-3.5 text-navy" />
                                    {item.data.label}
                                </span>
                                {item.data.growth_pct !== null && (
                                    <span
                                        className={`tabular-nums inline-flex items-center gap-0.5 rounded-full px-2 py-0.5 text-[11px] font-semibold ${
                                            item.data.growth_pct >= 0
                                                ? 'bg-emerald-50 text-emerald-800'
                                                : 'bg-red-50 text-red-700'
                                        }`}
                                    >
                                        {item.data.growth_pct >= 0 ? (
                                            <ArrowUpRight className="h-3 w-3" />
                                        ) : (
                                            <ArrowDownRight className="h-3 w-3" />
                                        )}
                                        {formatGrowth(item.data.growth_pct)}
                                    </span>
                                )}
                            </div>
                            <p className="tabular-nums mt-2 text-lg font-bold text-text-primary sm:text-xl">
                                {formatRupiah(item.data.gross)}
                            </p>
                            <p className="tabular-nums mt-0.5 text-[11px] text-text-muted">
                                {item.data.orders} order lunas ·{' '}
                                {item.prevText}{' '}
                                {formatRupiahCompact(item.data.prev_gross)}
                            </p>
                        </button>
                    ))}
                </div>

                {/* Filter Rentang Periode */}
                <div className="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-border-subtle bg-surface px-4 py-3">
                    <div className="flex flex-wrap items-center gap-1.5">
                        <span className="mr-1 text-xs font-medium text-text-muted">
                            Rentang Data:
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
                                className={`rounded-lg px-3 py-1.5 text-xs font-medium transition-colors ${
                                    period === opt.key
                                        ? 'bg-navy text-white'
                                        : 'bg-surface-muted text-text-muted hover:text-text-primary'
                                }`}
                            >
                                {opt.label}
                            </button>
                        ))}
                    </div>
                    <p className="text-[11px] text-text-muted">
                        Perhitungan omzet hanya memakai pesanan berstatus lunas
                        (batal &amp; unpaid dikecualikan).
                    </p>
                </div>

                {kpis.pending_vips > 0 && (
                    <Link
                        href="/customers"
                        className="flex items-center justify-between gap-3 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-xs text-amber-900 transition-colors hover:bg-amber-100/70"
                    >
                        <span>
                            <strong>{kpis.pending_vips}</strong> pendaftar Junso
                            Skin Club menunggu verifikasi.
                        </span>
                        <span className="font-semibold">Lihat CRM →</span>
                    </Link>
                )}

                {/* 4 KPI Utama */}
                <div className="grid grid-cols-2 gap-3 lg:grid-cols-4 lg:gap-4">
                    <KpiCard
                        label="Total Omzet (Gross)"
                        value={formatRupiah(kpis.gross_revenue)}
                        hint={`${kpis.total_orders} order lunas · ${kpis.total_units} pcs`}
                    />
                    <KpiCard
                        label="Net Payout Masuk"
                        value={formatRupiah(kpis.net_payout)}
                        hint={`Fee ${formatRupiahCompact(kpis.platform_fees)} · Rata-rata ${formatRupiahCompact(kpis.avg_order_value)}/order`}
                    />
                    <KpiCard
                        label="Perlu Dikirim"
                        value={`${kpis.ready_to_ship} Order`}
                        hint={`${kpis.unpaid_count} belum bayar · ${kpis.cancelled_count} batal`}
                        href="/orders?status=ready_to_ship"
                    />
                    <KpiCard
                        label="Pelanggan & Stok"
                        value={`${kpis.total_customers} Pelanggan`}
                        hint={`${kpis.active_vips} VIP Aktif · ${kpis.low_stock_count}/${kpis.total_skus} SKU menipis`}
                        href="/inventory"
                    />
                </div>

                {/* Diagram & Rekap Laporan Penjualan Harian · Bulanan · Tahunan */}
                <SectionCard
                    title={`Laporan & Diagram Penjualan ${granularityLabel}`}
                    subtitle="Pilih tampilan Harian, Bulanan, atau Tahunan lalu sentuh atau arahkan kursor ke batang grafik untuk melihat detail per kanal"
                    action={
                        <div className="flex flex-wrap items-center gap-2">
                            <div className="inline-flex rounded-lg border border-border-subtle bg-surface-muted p-0.5">
                                {(
                                    [
                                        { key: 'daily', label: 'Harian' },
                                        { key: 'monthly', label: 'Bulanan' },
                                        { key: 'yearly', label: 'Tahunan' },
                                    ] as const
                                ).map((tab) => (
                                    <button
                                        key={tab.key}
                                        type="button"
                                        onClick={() => setGranularity(tab.key)}
                                        className={`rounded-md px-3 py-1 text-xs font-semibold transition-colors ${
                                            granularity === tab.key
                                                ? 'bg-surface text-navy shadow-xs'
                                                : 'text-text-muted hover:text-text-primary'
                                        }`}
                                    >
                                        {tab.label}
                                    </button>
                                ))}
                            </div>

                            <div className="inline-flex rounded-lg border border-border-subtle bg-surface-muted p-0.5">
                                <button
                                    type="button"
                                    onClick={() => setChartMetric('gross')}
                                    className={`rounded-md px-2.5 py-1 text-[11px] font-medium ${
                                        chartMetric === 'gross'
                                            ? 'bg-surface text-text-primary shadow-xs'
                                            : 'text-text-muted'
                                    }`}
                                >
                                    Omzet
                                </button>
                                <button
                                    type="button"
                                    onClick={() => setChartMetric('net')}
                                    className={`rounded-md px-2.5 py-1 text-[11px] font-medium ${
                                        chartMetric === 'net'
                                            ? 'bg-surface text-text-primary shadow-xs'
                                            : 'text-text-muted'
                                    }`}
                                >
                                    Net Payout
                                </button>
                            </div>

                            <a
                                href={`/reports/export?mode=${granularity}&period=${period}`}
                                className="inline-flex items-center gap-1 rounded-lg border border-border-subtle bg-surface px-2.5 py-1.5 text-[11px] font-semibold text-navy hover:border-navy"
                            >
                                <Download className="h-3 w-3" />
                                CSV {granularityLabel}
                            </a>
                        </div>
                    }
                >
                    <SalesReportChart
                        rows={activeReportRows}
                        metric={chartMetric}
                    />

                    {activeReportRows.length > 0 && (
                        <div className="mt-6">
                            {/* Tabel Desktop */}
                            <div className="hidden overflow-x-auto rounded-lg border border-border-subtle md:block">
                                <table className="w-full text-left text-xs">
                                    <thead className="border-b border-border-subtle bg-surface-muted/70 text-[11px] font-semibold text-text-muted">
                                        <tr>
                                            <th className="px-3.5 py-2.5">
                                                Periode
                                            </th>
                                            <th className="px-3 py-2.5 text-right">
                                                Order
                                            </th>
                                            <th className="px-3 py-2.5 text-right">
                                                Unit
                                            </th>
                                            <th className="px-3 py-2.5 text-right">
                                                Website
                                            </th>
                                            <th className="px-3 py-2.5 text-right">
                                                Shopee
                                            </th>
                                            <th className="px-3 py-2.5 text-right">
                                                TikTok
                                            </th>
                                            <th className="px-3 py-2.5 text-right">
                                                Omzet Bruto
                                            </th>
                                            <th className="px-3 py-2.5 text-right">
                                                Net Payout
                                            </th>
                                            <th className="px-3.5 py-2.5 text-right">
                                                Tren
                                            </th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-border-subtle tabular-nums">
                                        {[...activeReportRows]
                                            .reverse()
                                            .map((row) => (
                                                <tr
                                                    key={row.key}
                                                    className="hover:bg-surface-muted/40"
                                                >
                                                    <td className="px-3.5 py-2.5 font-semibold text-text-primary">
                                                        {row.label}
                                                    </td>
                                                    <td className="px-3 py-2.5 text-right">
                                                        {row.orders_count}
                                                    </td>
                                                    <td className="px-3 py-2.5 text-right text-text-muted">
                                                        {row.units_sold} pcs
                                                    </td>
                                                    <td className="px-3 py-2.5 text-right">
                                                        {formatRupiahCompact(
                                                            row.channels
                                                                .web_junso
                                                                .gross,
                                                        )}
                                                    </td>
                                                    <td className="px-3 py-2.5 text-right">
                                                        {formatRupiahCompact(
                                                            row.channels.shopee
                                                                .gross,
                                                        )}
                                                    </td>
                                                    <td className="px-3 py-2.5 text-right">
                                                        {formatRupiahCompact(
                                                            row.channels.tiktok
                                                                .gross,
                                                        )}
                                                    </td>
                                                    <td className="px-3 py-2.5 text-right font-semibold text-navy">
                                                        {formatRupiah(
                                                            row.gross_amount,
                                                        )}
                                                    </td>
                                                    <td className="px-3 py-2.5 text-right font-medium text-text-primary">
                                                        {formatRupiah(
                                                            row.net_payout,
                                                        )}
                                                    </td>
                                                    <td
                                                        className={`px-3.5 py-2.5 text-right font-semibold ${
                                                            row.growth_pct ===
                                                            null
                                                                ? 'text-text-muted'
                                                                : row.growth_pct >=
                                                                    0
                                                                  ? 'text-success'
                                                                  : 'text-danger'
                                                        }`}
                                                    >
                                                        {formatGrowth(
                                                            row.growth_pct,
                                                        )}
                                                    </td>
                                                </tr>
                                            ))}
                                    </tbody>
                                    <tfoot className="border-t-2 border-border-subtle bg-surface-muted/60 font-bold text-text-primary tabular-nums">
                                        <tr>
                                            <td className="px-3.5 py-2.5">
                                                Total ({activeReportRows.length}{' '}
                                                periode)
                                            </td>
                                            <td className="px-3 py-2.5 text-right">
                                                {totals.orders}
                                            </td>
                                            <td className="px-3 py-2.5 text-right">
                                                {totals.units} pcs
                                            </td>
                                            <td className="px-3 py-2.5 text-right">
                                                {formatRupiahCompact(totals.web)}
                                            </td>
                                            <td className="px-3 py-2.5 text-right">
                                                {formatRupiahCompact(
                                                    totals.shopee,
                                                )}
                                            </td>
                                            <td className="px-3 py-2.5 text-right">
                                                {formatRupiahCompact(
                                                    totals.tiktok,
                                                )}
                                            </td>
                                            <td className="px-3 py-2.5 text-right text-navy">
                                                {formatRupiah(totals.gross)}
                                            </td>
                                            <td className="px-3 py-2.5 text-right">
                                                {formatRupiah(totals.net)}
                                            </td>
                                            <td className="px-3.5 py-2.5 text-right text-text-muted">
                                                —
                                            </td>
                                        </tr>
                                    </tfoot>
                                </table>
                            </div>

                            {/* Kartu Rekap Mobile (< md) */}
                            <div className="space-y-2.5 md:hidden">
                                {[...activeReportRows]
                                    .reverse()
                                    .map((row) => (
                                        <div
                                            key={row.key}
                                            className="rounded-xl border border-border-subtle bg-surface-muted/35 p-3.5"
                                        >
                                            <div className="flex items-center justify-between gap-2">
                                                <span className="text-xs font-bold text-text-primary">
                                                    {row.label}
                                                </span>
                                                <span className="tabular-nums text-xs font-bold text-navy">
                                                    {formatRupiah(
                                                        row.gross_amount,
                                                    )}
                                                </span>
                                            </div>
                                            <div className="tabular-nums mt-1.5 flex items-center justify-between text-[11px] text-text-muted">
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
                        </div>
                    )}
                </SectionCard>

                {/* Diagram Kontribusi Kanal + Status Kanal Live/Sandbox */}
                <div className="grid gap-6 xl:grid-cols-12">
                    <SectionCard
                        title="Komposisi Omzet Per Kanal"
                        subtitle="Perbandingan kontribusi penjualan Website, Shopee, dan TikTok Shop"
                        className="xl:col-span-5"
                        action={
                            <Link
                                href="/channels"
                                className="text-xs font-semibold text-navy hover:underline"
                            >
                                Atur Kanal →
                            </Link>
                        }
                    >
                        <ChannelShareDonut channels={channelBreakdown} />
                    </SectionCard>

                    <div className="grid gap-4 sm:grid-cols-3 xl:col-span-7">
                        {channelBreakdown.map((ch) => (
                            <div
                                key={ch.id}
                                className="flex flex-col justify-between rounded-xl border border-border-subtle bg-surface p-4 shadow-[0_1px_2px_rgba(19,58,46,0.04)]"
                            >
                                <div>
                                    <div className="flex items-center justify-between gap-2">
                                        <span
                                            className={`rounded-md border px-2 py-0.5 text-[10px] font-semibold uppercase ${channelBadgeClass(ch.code)}`}
                                        >
                                            {ch.name}
                                        </span>
                                        <span
                                            className={`rounded-full border px-2 py-0.5 text-[10px] font-semibold uppercase ${
                                                ch.is_api_configured
                                                    ? 'border-emerald-200 bg-emerald-50 text-emerald-800'
                                                    : 'border-amber-200 bg-amber-50 text-amber-800'
                                            }`}
                                        >
                                            {ch.is_api_configured
                                                ? 'LIVE'
                                                : 'SANDBOX'}
                                        </span>
                                    </div>

                                    <p className="tabular-nums mt-3 text-lg font-bold text-text-primary">
                                        {formatRupiah(ch.gross_amount)}
                                    </p>
                                    <p className="tabular-nums text-[11px] text-text-muted">
                                        Net{' '}
                                        <strong className="text-text-primary">
                                            {formatRupiahCompact(ch.net_payout)}
                                        </strong>{' '}
                                        · {ch.orders_count} order ({ch.units_sold}{' '}
                                        pcs)
                                    </p>
                                    <p className="mt-2 text-[10px] text-text-muted">
                                        Sync: {formatDateTime(ch.last_synced_at)}
                                    </p>
                                </div>

                                <div className="mt-4 flex flex-wrap gap-2">
                                    {ch.code === 'web_junso' ||
                                    ch.is_api_configured ? (
                                        <button
                                            type="button"
                                            onClick={() =>
                                                router.post(
                                                    `/channels/${ch.id}/sync-orders`,
                                                )
                                            }
                                            className="w-full rounded-lg border border-navy px-3 py-1.5 text-[11px] font-semibold text-navy transition-colors hover:bg-navy hover:text-white"
                                        >
                                            Tarik Order Live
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
                                                className="inline-flex flex-1 items-center justify-center gap-1 rounded-lg border border-dashed border-navy/50 px-2.5 py-1.5 text-[11px] font-semibold text-navy hover:bg-surface-muted"
                                            >
                                                <FlaskConical className="h-3 w-3" />
                                                Simulasi
                                            </button>
                                            <Link
                                                href="/settings"
                                                className="rounded-lg border border-border-subtle px-2.5 py-1.5 text-[11px] font-medium text-text-muted hover:border-navy hover:text-navy"
                                            >
                                                API Key
                                            </Link>
                                        </>
                                    )}
                                </div>
                            </div>
                        ))}
                    </div>
                </div>

                {/* Diagram Produk Terlaris & Distribusi Pelanggan RFM */}
                <div className="grid gap-6 lg:grid-cols-2">
                    <SectionCard
                        title="Peringkat Produk Terlaris"
                        subtitle="Urutan SKU berdasarkan jumlah unit terjual dari pesanan lunas"
                        action={
                            <Link
                                href="/inventory"
                                className="text-xs font-semibold text-navy hover:underline"
                            >
                                Lihat Stok →
                            </Link>
                        }
                    >
                        {bestSellers.length === 0 ? (
                            <p className="py-6 text-center text-xs text-text-muted">
                                Belum ada produk terjual pada rentang periode
                                ini.
                            </p>
                        ) : (
                            <div className="space-y-3.5">
                                {bestSellers.map((item, idx) => {
                                    const widthPct = Math.max(
                                        8,
                                        Math.round(
                                            (item.qty / totalBestSellerQty) *
                                                100,
                                        ),
                                    );

                                    return (
                                        <div
                                            key={item.sku}
                                            className="space-y-1.5"
                                        >
                                            <div className="flex items-baseline justify-between gap-3 text-xs">
                                                <div className="flex min-w-0 items-center gap-2">
                                                    <span className="tabular-nums flex h-5 w-5 shrink-0 items-center justify-center rounded-md bg-surface-muted font-mono text-[10px] font-bold text-navy">
                                                        {idx + 1}
                                                    </span>
                                                    <span className="truncate font-semibold text-text-primary">
                                                        {item.product_name}
                                                    </span>
                                                    <span className="hidden shrink-0 font-mono text-[10px] text-text-muted sm:inline">
                                                        {item.sku}
                                                    </span>
                                                </div>
                                                <span className="tabular-nums shrink-0 font-semibold text-navy">
                                                    {item.qty} pcs ·{' '}
                                                    {formatRupiahCompact(
                                                        item.revenue,
                                                    )}
                                                </span>
                                            </div>
                                            <div className="h-2 w-full overflow-hidden rounded-full bg-surface-muted">
                                                <div
                                                    className="h-full rounded-full bg-navy"
                                                    style={{
                                                        width: `${widthPct}%`,
                                                    }}
                                                />
                                            </div>
                                        </div>
                                    );
                                })}
                            </div>
                        )}
                    </SectionCard>

                    <SectionCard
                        title="Distribusi Segmen Pelanggan (RFM)"
                        subtitle="Pengelompokan otomatis berdasarkan frekuensi belanja & total nominal"
                        action={
                            <Link
                                href="/customers"
                                className="text-xs font-semibold text-navy hover:underline"
                            >
                                Buka CRM →
                            </Link>
                        }
                    >
                        <div className="space-y-3">
                            {rfmBreakdown.map((seg) => {
                                const share = Math.round(
                                    (seg.count / totalCustomersRfm) * 100,
                                );

                                return (
                                    <Link
                                        key={seg.value}
                                        href={`/customers?segment=${seg.value}`}
                                        className="block space-y-1.5 rounded-lg p-1 transition-colors hover:bg-surface-muted/60"
                                    >
                                        <div className="flex items-center justify-between text-xs">
                                            <span
                                                className={`rounded-md border px-2 py-0.5 text-[10px] font-semibold uppercase ${rfmBadgeClass(seg.value)}`}
                                            >
                                                {seg.label}
                                            </span>
                                            <span className="tabular-nums font-semibold text-text-primary">
                                                {seg.count} pelanggan ({share}
                                                %)
                                            </span>
                                        </div>
                                        <div className="h-2 w-full overflow-hidden rounded-full bg-surface-muted">
                                            <div
                                                className="h-full rounded-full bg-navy/85"
                                                style={{
                                                    width: `${seg.count > 0 ? Math.max(4, share) : 0}%`,
                                                }}
                                            />
                                        </div>
                                    </Link>
                                );
                            })}
                        </div>
                    </SectionCard>
                </div>

                {/* Catatan Operasional & Tindak Lanjut */}
                <SectionCard
                    title={`Catatan Operasional & Saran (${summary.provider})`}
                    subtitle="Rangkuman kondisi bisnis berdasarkan metrik penjualan, stok menipis, dan retensi pelanggan"
                    action={
                        <button
                            type="button"
                            onClick={refreshAiSummary}
                            disabled={loadingSummary}
                            className="rounded-lg border border-border-subtle bg-surface px-3 py-1.5 text-xs font-semibold text-text-primary transition-colors hover:border-navy hover:text-navy disabled:opacity-50"
                        >
                            {loadingSummary
                                ? 'Memperbarui...'
                                : 'Perbarui Ringkasan'}
                        </button>
                    }
                >
                    <p className="text-sm font-semibold text-text-primary sm:text-base">
                        {summary.headline}
                    </p>
                    <div className="mt-4 grid gap-4 md:grid-cols-2">
                        <div className="rounded-xl border border-border-subtle bg-surface-muted/45 p-4">
                            <p className="mb-2 text-xs font-semibold text-navy">
                                Kondisi Utama Saat Ini
                            </p>
                            <ul className="space-y-1.5 text-xs leading-relaxed text-text-primary">
                                {summary.highlights.map((item, i) => (
                                    <li key={i}>• {item}</li>
                                ))}
                            </ul>
                        </div>
                        <div className="rounded-xl border border-border-subtle bg-surface-muted/45 p-4">
                            <p className="mb-2 text-xs font-semibold text-accent">
                                Langkah Disarankan
                            </p>
                            <ul className="space-y-1.5 text-xs leading-relaxed text-text-primary">
                                {summary.action_items.map((item, i) => (
                                    <li key={i}>• {item}</li>
                                ))}
                            </ul>
                        </div>
                    </div>
                </SectionCard>

                {/* Pesanan Terbaru, Stok Menipis & Log Sinkronisasi */}
                <div className="grid gap-6 lg:grid-cols-2">
                    <SectionCard
                        title="Pesanan Terbaru Lintas Kanal"
                        action={
                            <Link
                                href="/orders"
                                className="text-xs font-semibold text-navy hover:underline"
                            >
                                Semua Pesanan →
                            </Link>
                        }
                    >
                        <div className="divide-y divide-border-subtle">
                            {recentOrders.length === 0 ? (
                                <p className="py-6 text-center text-xs text-text-muted">
                                    Belum ada pesanan masuk pada periode ini.
                                </p>
                            ) : (
                                recentOrders.map((order) => (
                                    <Link
                                        key={order.id}
                                        href={`/orders/${order.id}`}
                                        className="flex items-center justify-between gap-3 py-2.5 transition-colors hover:bg-surface-muted/50"
                                    >
                                        <div className="min-w-0">
                                            <div className="flex flex-wrap items-center gap-1.5">
                                                <span className="font-mono text-xs font-semibold text-navy">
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
                                        <div className="shrink-0 text-right">
                                            <p className="tabular-nums text-xs font-semibold text-text-primary">
                                                {formatRupiah(
                                                    order.gross_amount,
                                                )}
                                            </p>
                                            <span
                                                className={`mt-0.5 inline-block rounded-md border px-1.5 py-0.5 text-[9px] font-semibold uppercase ${statusBadgeClass(order.status_unified)}`}
                                            >
                                                {order.status_label}
                                            </span>
                                        </div>
                                    </Link>
                                ))
                            )}
                        </div>
                    </SectionCard>

                    <SectionCard
                        title="Monitoring Stok & Log Sinkronisasi"
                        action={
                            <Link
                                href="/sync-logs"
                                className="text-xs font-semibold text-navy hover:underline"
                            >
                                Log Lengkap →
                            </Link>
                        }
                    >
                        <div className="space-y-4">
                            <div>
                                <p className="mb-2 text-xs font-semibold text-text-muted">
                                    SKU Mendekati Safety Buffer
                                </p>
                                {lowStockItems.length === 0 ? (
                                    <p className="rounded-lg bg-surface-muted/60 px-3 py-2 text-xs text-text-muted">
                                        Semua stok SKU berada pada level aman.
                                    </p>
                                ) : (
                                    <div className="space-y-1.5">
                                        {lowStockItems.map((item) => (
                                            <div
                                                key={item.id}
                                                className="flex items-center justify-between rounded-lg border border-border-subtle px-3 py-2 text-xs"
                                            >
                                                <span className="truncate pr-2 font-medium">
                                                    {item.sku} — {item.name}
                                                </span>
                                                <span
                                                    className={`tabular-nums shrink-0 font-semibold ${
                                                        item.effective_stock <=
                                                        item.safety_buffer
                                                            ? 'text-danger'
                                                            : 'text-navy'
                                                    }`}
                                                >
                                                    {item.effective_stock} pcs
                                                    (Min {item.safety_buffer})
                                                </span>
                                            </div>
                                        ))}
                                    </div>
                                )}
                            </div>

                            <div>
                                <p className="mb-2 text-xs font-semibold text-text-muted">
                                    Aktivitas Sinkronisasi Terbaru
                                </p>
                                <div className="space-y-1.5">
                                    {recentLogs.map((log) => (
                                        <div
                                            key={log.id}
                                            className="flex items-center justify-between gap-2 text-xs"
                                        >
                                            <span className="truncate text-text-muted">
                                                [{log.channel_name}] {log.topic}
                                                {log.message
                                                    ? ` — ${log.message}`
                                                    : ''}
                                            </span>
                                            <span
                                                className={`shrink-0 rounded-md border px-1.5 py-0.5 text-[9px] font-semibold uppercase ${statusBadgeClass(log.status)}`}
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
            </div>
        </>
    );
}

function KpiCard({
    label,
    value,
    hint,
    href,
}: {
    label: string;
    value: string;
    hint: string;
    href?: string;
}) {
    const inner = (
        <div className="h-full rounded-xl border border-border-subtle bg-surface p-4 shadow-[0_1px_2px_rgba(19,58,46,0.04)] transition-colors hover:border-navy/40 sm:p-5">
            <p className="text-xs font-medium text-text-muted">{label}</p>
            <p className="tabular-nums mt-1.5 text-xl font-bold tracking-tight text-text-primary sm:text-2xl">
                {value}
            </p>
            <p className="tabular-nums mt-1 text-[11px] text-text-muted">
                {hint}
            </p>
        </div>
    );

    return href ? <Link href={href}>{inner}</Link> : inner;
}
