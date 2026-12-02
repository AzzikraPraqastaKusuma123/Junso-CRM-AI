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

            <div className="space-y-5">
                {/* Desktop Header Bersih */}
                <div className="hidden lg:block">
                    <PageHeader
                        context={`Pemilik Toko · ${auth.user?.name}`}
                        title="Ringkasan Penjualan & Pantauan Tim"
                        description="Lihat total omzet toko, uang bersih yang masuk setelah biaya marketplace, serta laporan kerja staf hari ini."
                        actions={
                            <>
                                <a
                                    href={`/reports/export?mode=${granularity}&period=${period}`}
                                    className="inline-flex items-center gap-1.5 rounded-xl border border-border-subtle bg-surface px-3.5 py-2 text-xs font-semibold text-text-primary hover:border-navy hover:text-navy"
                                >
                                    <Download className="h-3.5 w-3.5" />
                                    Unduh CSV {granularityLabel}
                                </a>
                                <Link
                                    href="/tasks"
                                    className="inline-flex items-center gap-1.5 rounded-xl border border-indigo-200 bg-indigo-50/70 px-3.5 py-2 text-xs font-bold text-navy hover:bg-indigo-100/70"
                                >
                                    <ClipboardCheck className="h-3.5 w-3.5" />
                                    Tugas Tim ({taskSummary.submitted} laporan)
                                </Link>
                                <button
                                    type="button"
                                    onClick={() =>
                                        router.post('/orders/sync-all')
                                    }
                                    className="inline-flex items-center gap-1.5 rounded-xl bg-navy px-4 py-2 text-xs font-semibold text-white hover:bg-navy-hover"
                                >
                                    <RefreshCw className="h-3.5 w-3.5" />
                                    Perbarui Data Pesanan
                                </button>
                            </>
                        }
                    />
                </div>

                {/* Mobile Ringkas (< lg) */}
                <div className="space-y-4 lg:hidden">
                    <div className="flex items-center justify-between">
                        <div>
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

                {/* Panduan Alur Kerja Harian untuk Pemula */}
                <WorkflowStepsBar
                    heading="Alur pantauan harian pemilik toko:"
                    steps={[
                        {
                            step: 1,
                            title: 'Cek Pesanan Masuk',
                            hint: 'Lihat pesanan lunas yang perlu segera dikirim tim.',
                            count: kpis.ready_to_ship,
                            countLabel: 'siap dikirim',
                            href: '/orders?status=ready_to_ship',
                            tone: 'indigo',
                        },
                        {
                            step: 2,
                            title: 'Tinjau Tugas Staf',
                            hint: 'Cek laporan pekerjaan selesai atau kirim arahan baru.',
                            count: taskSummary.submitted,
                            countLabel: 'menunggu dicek',
                            href: '/tasks',
                            tone: 'teal',
                        },
                        {
                            step: 3,
                            title: 'Pantau Stok Menipis',
                            hint: 'Pastikan barang di bawah batas aman segera ditambah.',
                            count: kpis.low_stock_count,
                            countLabel: 'hampir habis',
                            href: '/inventory?filter=low_stock',
                            tone: 'amber',
                        },
                        {
                            step: 4,
                            title: 'Sapa Pelanggan',
                            hint: 'Lihat pelanggan rutin dan yang lama belum belanja.',
                            count: kpis.active_vips,
                            countLabel: 'member VIP',
                            href: '/customers',
                            tone: 'slate',
                        },
                    ]}
                />

                {/* Filter Rentang Waktu */}
                <div className="flex flex-wrap items-center justify-between gap-3 rounded-2xl border border-border-subtle bg-surface px-4 py-3 shadow-[0_1px_3px_rgba(17,24,39,0.03)]">
                    <div className="flex flex-wrap items-center gap-1.5">
                        <span className="mr-1 text-xs font-semibold text-text-muted">
                            Tampilkan data:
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

                {/* Row 1 Desktop: 4 Kartu Angka Utama + Porsi Per Toko */}
                <div className="hidden gap-4 lg:grid lg:grid-cols-12">
                    <div className="grid grid-cols-4 gap-4 lg:col-span-8">
                        <SparkKpiCard
                            title="Pembeli Terdaftar"
                            helper={`${kpis.active_vips} member VIP aktif`}
                            value={kpis.total_customers.toLocaleString('id-ID')}
                            badge={`${kpis.total_customers} orang`}
                            badgePositive
                            iconBg="bg-indigo-50 text-navy"
                            icon={<Users className="h-4 w-4" />}
                            sparkColor="#4338CA"
                            sparkVariant="line"
                            series={orderSeries}
                            href="/customers"
                        />
                        <SparkKpiCard
                            title="Penjualan Kotor (Omzet)"
                            helper="Total nilai pesanan lunas"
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
                            title="Uang Bersih Masuk"
                            helper="Setelah biaya admin marketplace"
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
                            title="Barang Terjual"
                            helper={
                                kpis.low_stock_count > 0
                                    ? `${kpis.low_stock_count} produk perlu restok`
                                    : 'Semua stok masih aman'
                            }
                            value={`${kpis.total_units} pcs`}
                            badge={
                                kpis.low_stock_count > 0
                                    ? `${kpis.low_stock_count} tipis`
                                    : 'Stok aman'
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
                            <div>
                                <h2 className="text-sm font-bold text-text-primary">
                                    Porsi Per Toko
                                </h2>
                                <p className="text-[11px] text-text-muted">
                                    Perbandingan omzet antar toko online
                                </p>
                            </div>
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

                {/* Row 2: Grafik Penjualan + Perbandingan + Catatan Ringkas */}
                <div className="grid gap-5 xl:grid-cols-12">
                    <SectionCard
                        title={`Grafik Penjualan ${granularityLabel}`}
                        subtitle="Arahkan kursor atau sentuh grafik untuk melihat rincian omzet per toko"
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
                                    Grafik Garis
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
                                    Grafik Batang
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
                        title="Perbandingan Waktu & Tipe Pembeli"
                        subtitle="Pilih Harian, Bulanan, atau Tahunan untuk ubah tampilan laporan"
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
                    <section className="flex flex-col justify-between rounded-2xl border border-border-subtle border-l-4 border-l-navy bg-surface p-5 shadow-[0_1px_3px_rgba(17,24,39,0.03)] xl:col-span-3">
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
                                    Cek Keamanan
                                </Link>
                            </div>
                            <h2 className="mt-3 text-sm font-bold leading-snug text-text-primary">
                                {summary?.headline ??
                                    'Ringkasan kondisi penjualan siap dibuat.'}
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
                                ? 'Sedang merangkum...'
                                : 'Perbarui Ringkasan'}
                        </button>
                    </section>
                </div>

                {/* Row 3: Laporan Tabel Penjualan + Pesanan Masuk Terbaru */}
                <div className="grid gap-5 xl:grid-cols-12">
                    <SectionCard
                        title={`Tabel Rekap Penjualan (${granularityLabel})`}
                        subtitle="Hanya menghitung pesanan yang sudah dibayar (lunas) di Website, Shopee & TikTok"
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
                        title="Pesanan Masuk Terbaru"
                        subtitle="Pembaruan dari Website, Shopee & TikTok"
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
                                                        className={`rounded border px-1.5 py-0.5 text-[9px] font-semibold uppercase ${channelBadgeClass(order.channel_code)}`}
                                                    >
                                                        {order.channel_name}
                                                    </span>
                                                    <span
                                                        className={`rounded border px-1.5 py-0.5 text-[9px] font-semibold uppercase ${statusBadgeClass(order.status_unified)}`}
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

                {/* Row 4: Tugas Tim & Produk Terlaris */}
                <div className="grid gap-5 xl:grid-cols-12">
                    <SectionCard
                        title="Pelaporan Tugas Harian Karyawan"
                        subtitle={`${taskSummary.submitted} menunggu dicek · ${taskSummary.in_progress + taskSummary.pending} sedang dikerjakan · ${taskSummary.completed} selesai`}
                        className="xl:col-span-6"
                        action={
                            <Link
                                href="/tasks"
                                className="inline-flex items-center gap-1.5 rounded-xl bg-navy px-3 py-1.5 text-xs font-bold text-white hover:bg-navy-hover"
                            >
                                <ClipboardCheck className="h-3.5 w-3.5" />
                                Kelola Tugas
                            </Link>
                        }
                    >
                        {dailyTasks.length === 0 ? (
                            <p className="py-6 text-center text-xs text-text-muted">
                                Belum ada tugas harian. Gunakan tombol Catatan &
                                Tugas di atas untuk memberi instruksi ke staf.
                            </p>
                        ) : (
                            <div className="space-y-2.5">
                                {dailyTasks.slice(0, 4).map((t) => (
                                    <Link
                                        key={t.id}
                                        href="/tasks"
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
                                        <span className="inline-flex shrink-0 items-center gap-1 text-xs font-semibold text-navy">
                                            <MessageSquare className="h-3.5 w-3.5" />
                                            {t.messages_count}
                                        </span>
                                    </Link>
                                ))}
                            </div>
                        )}
                    </SectionCard>

                    <SectionCard
                        title="Produk Paling Laku & Omzet Per Toko"
                        className="xl:col-span-6"
                        action={
                            <Link
                                href="/inventory"
                                className="text-xs font-semibold text-navy hover:underline"
                            >
                                Cek Semua Stok →
                            </Link>
                        }
                    >
                        <div className="grid gap-5 md:grid-cols-2">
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
