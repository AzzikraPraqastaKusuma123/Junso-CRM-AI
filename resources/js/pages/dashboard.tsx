import { Head, Link, router, usePage } from '@inertiajs/react';
import {
    Download,
    FlaskConical,
    RefreshCw,
    Sparkles,
} from 'lucide-react';
import { useState } from 'react';
import { SectionCard } from '@/components/ui';
import {
    channelBadgeClass,
    formatDateTime,
    formatRupiah,
    rfmBadgeClass,
    statusBadgeClass,
} from '@/lib/format';
import type { ExecutiveSummary, SharedProps } from '@/types';

type DashboardProps = SharedProps & {
    period: 'all' | 'this_month' | '30d' | 'today';
    kpis: {
        gross_revenue: number;
        net_payout: number;
        platform_fees: number;
        total_orders: number;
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
    salesTrend: Array<{
        period: string;
        orders_count: number;
        gross_amount: number;
        net_payout: number;
    }>;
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
        channelBreakdown,
        bestSellers,
        salesTrend,
        rfmBreakdown,
        recentOrders,
        lowStockItems,
        recentLogs,
        executiveSummary: initialSummary,
    } = usePage<DashboardProps>().props;

    const [summary, setSummary] = useState<ExecutiveSummary>(initialSummary);
    const [loadingSummary, setLoadingSummary] = useState(false);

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

    const setPeriod = (next: DashboardProps['period']) => {
        router.get('/', { period: next }, { preserveState: true, replace: true });
    };

    const maxRfm = Math.max(1, ...rfmBreakdown.map((r) => r.count));
    const maxTrend = Math.max(1, ...salesTrend.map((t) => t.gross_amount));
    const maxChannelGross = Math.max(
        1,
        channelBreakdown.reduce((acc, c) => acc + c.gross_amount, 0),
    );

    return (
        <>
            <Head title="Ringkasan Omnichannel" />

            <div className="space-y-6">
                <div className="flex flex-wrap items-end justify-between gap-4">
                    <div>
                        <p className="text-[11px] font-medium tracking-[0.2em] text-text-muted uppercase">
                            Pusat Kendali Penjualan Lintas Kanal
                        </p>
                        <h1 className="font-display text-3xl font-medium text-navy">
                            Dashboard Website, Shopee & TikTok Shop
                        </h1>
                    </div>

                    <div className="flex flex-wrap items-center gap-2">
                        <a
                            href={`/reports/export?period=${period}`}
                            className="inline-flex items-center gap-1.5 border border-navy bg-surface px-3.5 py-2.5 text-[11px] font-medium tracking-[0.12em] text-navy uppercase transition-colors hover:bg-navy hover:text-white"
                        >
                            <Download className="h-3.5 w-3.5" />
                            Export CSV
                        </a>
                        <button
                            type="button"
                            onClick={() => router.post('/orders/sync-all')}
                            className="inline-flex items-center gap-2 bg-navy px-4 py-2.5 text-[11px] font-medium tracking-[0.14em] text-white uppercase transition-colors hover:bg-navy-hover"
                        >
                            <RefreshCw className="h-3.5 w-3.5" />
                            Sinkron Semua Kanal
                        </button>
                    </div>
                </div>

                {/* Filter Periode */}
                <div className="flex flex-wrap items-center justify-between gap-3 border border-border-subtle bg-surface px-4 py-3">
                    <div className="flex flex-wrap items-center gap-1.5">
                        <span className="mr-2 text-[11px] font-medium tracking-[0.12em] text-text-muted uppercase">
                            Periode Omzet:
                        </span>
                        {(
                            [
                                { key: 'all', label: 'Semua Waktu' },
                                { key: 'this_month', label: 'Bulan Ini' },
                                { key: '30d', label: '30 Hari Terakhir' },
                                { key: 'today', label: 'Hari Ini' },
                            ] as const
                        ).map((opt) => (
                            <button
                                key={opt.key}
                                type="button"
                                onClick={() => setPeriod(opt.key)}
                                className={`border px-3 py-1.5 text-xs font-medium transition-colors ${
                                    period === opt.key
                                        ? 'border-navy bg-navy text-white'
                                        : 'border-border-subtle text-text-muted hover:border-navy'
                                }`}
                            >
                                {opt.label}
                            </button>
                        ))}
                    </div>
                    <p className="text-[11px] text-text-muted">
                        Hanya menghitung pesanan berstatus lunas ke atas (batal
                        &amp; belum bayar tidak dihitung ke omzet)
                    </p>
                </div>

                {kpis.pending_vips > 0 && (
                    <Link
                        href="/customers"
                        className="flex items-center justify-between gap-3 border border-navy bg-navy/5 px-5 py-3.5 text-xs text-navy transition-colors hover:bg-navy/10"
                    >
                        <span>
                            <strong>{kpis.pending_vips}</strong> pendaftar Junso
                            Skin Club menunggu verifikasi pembayaran.
                        </span>
                        <span className="font-semibold tracking-[0.12em] uppercase">
                            Lihat CRM →
                        </span>
                    </Link>
                )}

                {/* KPI Grid */}
                <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                    <KpiCard
                        label="Omzet Penjualan (Gross)"
                        value={formatRupiah(kpis.gross_revenue)}
                        hint={`${kpis.total_orders} pesanan lunas · ${kpis.cancelled_count} dibatalkan`}
                    />
                    <KpiCard
                        label="Net Payout Diterima"
                        value={formatRupiah(kpis.net_payout)}
                        hint={`Fee marketplace ${formatRupiah(kpis.platform_fees)} · Bulan ini ${formatRupiah(kpis.revenue_this_month)}`}
                    />
                    <KpiCard
                        label="Perlu Dikirim & Harian"
                        value={`${kpis.ready_to_ship} Siap Kirim`}
                        hint={`${kpis.new_orders_today} order baru hari ini · ${kpis.unpaid_count} belum bayar`}
                        href="/orders?status=ready_to_ship"
                    />
                    <KpiCard
                        label="Skin Club VIP & Stok"
                        value={`${kpis.active_vips} VIP Aktif`}
                        hint={`${kpis.total_customers} pelanggan CRM · ${kpis.low_stock_count}/${kpis.total_skus} SKU buffer menipis`}
                        href="/customers"
                    />
                </div>

                {/* Performa 3 Kanal (Website, Shopee, TikTok) */}
                <SectionCard
                    title="Performa Penjualan Per Kanal (Website · Shopee · TikTok Shop)"
                    subtitle="Website junso.id menarik data live dari database e-commerce; Shopee & TikTok berjalan live bila API Key diisi atau mode Sandbox"
                    action={
                        <Link
                            href="/channels"
                            className="text-[11px] font-medium tracking-[0.12em] text-navy uppercase hover:underline"
                        >
                            Pengaturan Kanal →
                        </Link>
                    }
                >
                    <div className="grid gap-4 lg:grid-cols-3">
                        {channelBreakdown.map((ch) => {
                            const share = Math.round(
                                (ch.gross_amount / maxChannelGross) * 100,
                            );

                            return (
                                <div
                                    key={ch.id}
                                    className="flex flex-col justify-between border border-border-subtle p-4"
                                >
                                    <div>
                                        <div className="flex items-center justify-between gap-2">
                                            <span
                                                className={`border px-2 py-0.5 text-[10px] font-semibold uppercase ${channelBadgeClass(ch.code)}`}
                                            >
                                                {ch.name}
                                            </span>
                                            <span
                                                className={`border px-2 py-0.5 text-[10px] font-semibold uppercase ${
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

                                        <div className="mt-3">
                                            <p className="font-display text-2xl font-semibold text-navy">
                                                {formatRupiah(ch.gross_amount)}
                                            </p>
                                            <p className="text-[11px] text-text-muted">
                                                Net Payout:{' '}
                                                <strong className="text-text-primary">
                                                    {formatRupiah(ch.net_payout)}
                                                </strong>{' '}
                                                · Fee:{' '}
                                                {formatRupiah(ch.platform_fee)}
                                            </p>
                                        </div>

                                        <div className="mt-3 h-1.5 w-full bg-surface-muted">
                                            <div
                                                className="h-full bg-navy"
                                                style={{
                                                    width: `${ch.gross_amount > 0 ? Math.max(4, share) : 0}%`,
                                                }}
                                            />
                                        </div>

                                        <div className="mt-3 grid grid-cols-3 gap-2 border-t border-border-subtle pt-3 text-[11px]">
                                            <div>
                                                <p className="text-text-muted">
                                                    Lunas
                                                </p>
                                                <p className="font-semibold text-navy">
                                                    {ch.orders_count} order
                                                </p>
                                            </div>
                                            <div>
                                                <p className="text-text-muted">
                                                    Terjual
                                                </p>
                                                <p className="font-semibold text-navy">
                                                    {ch.units_sold} pcs
                                                </p>
                                            </div>
                                            <div>
                                                <p className="text-text-muted">
                                                    Listing
                                                </p>
                                                <p className="font-semibold text-navy">
                                                    {ch.listings_count} SKU
                                                </p>
                                            </div>
                                        </div>
                                        <p className="mt-2 text-[10px] text-text-muted">
                                            Sinkron terakhir:{' '}
                                            {formatDateTime(ch.last_synced_at)}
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
                                                className="flex-1 border border-navy px-3 py-1.5 text-[10px] font-medium text-navy uppercase hover:bg-navy hover:text-white"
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
                                                    className="inline-flex flex-1 items-center justify-center gap-1 border border-dashed border-navy/50 px-2.5 py-1.5 text-[10px] font-medium text-navy uppercase hover:bg-surface-muted"
                                                >
                                                    <FlaskConical className="h-3 w-3" />
                                                    Simulasi Order
                                                </button>
                                                <Link
                                                    href="/settings"
                                                    className="border border-border-subtle px-2.5 py-1.5 text-[10px] font-medium text-text-muted uppercase hover:border-navy hover:text-navy"
                                                >
                                                    API Key
                                                </Link>
                                            </>
                                        )}
                                    </div>
                                </div>
                            );
                        })}
                    </div>
                </SectionCard>

                {/* Produk Terlaris & Tren Penjualan */}
                <div className="grid gap-6 lg:grid-cols-2">
                    <SectionCard
                        title="Produk / SKU Terlaris"
                        subtitle="Berdasarkan unit terjual dari pesanan lunas lintas kanal"
                        action={
                            <Link
                                href="/inventory"
                                className="text-[11px] font-medium tracking-[0.12em] text-navy uppercase hover:underline"
                            >
                                Lihat SKU
                            </Link>
                        }
                    >
                        {bestSellers.length === 0 ? (
                            <p className="py-6 text-center text-xs text-text-muted">
                                Belum ada penjualan lunas pada periode ini.
                            </p>
                        ) : (
                            <div className="divide-y divide-border-subtle">
                                {bestSellers.map((item, idx) => (
                                    <div
                                        key={item.sku}
                                        className="flex items-center justify-between py-2.5 text-xs"
                                    >
                                        <div className="min-w-0 pr-3">
                                            <div className="flex items-center gap-2">
                                                <span className="font-mono text-[10px] font-semibold text-text-muted">
                                                    #{idx + 1}
                                                </span>
                                                <span className="font-mono font-semibold text-navy">
                                                    {item.sku}
                                                </span>
                                            </div>
                                            <p className="truncate font-medium text-text-primary">
                                                {item.product_name}
                                            </p>
                                        </div>
                                        <div className="shrink-0 text-right">
                                            <p className="font-semibold text-navy">
                                                {item.qty} pcs terjual
                                            </p>
                                            <p className="text-[11px] text-text-muted">
                                                {formatRupiah(item.revenue)}
                                            </p>
                                        </div>
                                    </div>
                                ))}
                            </div>
                        )}
                    </SectionCard>

                    <SectionCard
                        title="Tren Omzet Penjualan Bulanan"
                        subtitle="Akumulasi gross & net payout pesanan terbayar per bulan"
                    >
                        {salesTrend.length === 0 ? (
                            <p className="py-6 text-center text-xs text-text-muted">
                                Belum ada data penjualan pada periode ini.
                            </p>
                        ) : (
                            <div className="space-y-3">
                                {salesTrend.map((row) => (
                                    <div key={row.period} className="space-y-1">
                                        <div className="flex items-center justify-between text-xs">
                                            <span className="font-medium text-navy">
                                                {row.period}{' '}
                                                <span className="font-normal text-text-muted">
                                                    ({row.orders_count} order)
                                                </span>
                                            </span>
                                            <span className="font-semibold text-text-primary">
                                                {formatRupiah(row.gross_amount)}
                                            </span>
                                        </div>
                                        <div className="h-2 w-full bg-surface-muted">
                                            <div
                                                className="h-full bg-navy"
                                                style={{
                                                    width: `${Math.max(4, Math.round((row.gross_amount / maxTrend) * 100))}%`,
                                                }}
                                            />
                                        </div>
                                    </div>
                                ))}
                            </div>
                        )}
                    </SectionCard>
                </div>

                {/* AI Executive Briefing */}
                <section className="border border-navy/25 bg-navy p-5 text-white">
                    <div className="mb-3 flex flex-wrap items-center justify-between gap-3">
                        <div className="flex items-center gap-2">
                            <Sparkles className="h-4 w-4 text-white/90" />
                            <h2 className="text-[11px] font-semibold tracking-[0.18em] uppercase">
                                AI Briefing ({summary.provider})
                            </h2>
                        </div>
                        <button
                            type="button"
                            onClick={refreshAiSummary}
                            disabled={loadingSummary}
                            className="border border-white/25 px-3 py-1.5 text-[10px] font-medium tracking-[0.14em] uppercase transition-colors hover:bg-white/10 disabled:opacity-50"
                        >
                            {loadingSummary
                                ? 'Menganalisis...'
                                : 'Perbarui Analisis'}
                        </button>
                    </div>
                    <p className="font-display text-xl font-medium">
                        {summary.headline}
                    </p>
                    <div className="mt-4 grid gap-4 md:grid-cols-2">
                        <div>
                            <p className="mb-1.5 text-[10px] tracking-[0.15em] text-white/60 uppercase">
                                Sorotan Utama
                            </p>
                            <ul className="space-y-1.5 text-xs text-white/90">
                                {summary.highlights.map((item, i) => (
                                    <li key={i}>• {item}</li>
                                ))}
                            </ul>
                        </div>
                        <div>
                            <p className="mb-1.5 text-[10px] tracking-[0.15em] text-white/60 uppercase">
                                Rekomendasi Aksi
                            </p>
                            <ul className="space-y-1.5 text-xs text-white/90">
                                {summary.action_items.map((item, i) => (
                                    <li key={i}>• {item}</li>
                                ))}
                            </ul>
                        </div>
                    </div>
                </section>

                <div className="grid gap-6 lg:grid-cols-2">
                    <SectionCard
                        title="Distribusi Segmen RFM Pelanggan"
                        action={
                            <Link
                                href="/customers"
                                className="text-[11px] font-medium tracking-[0.12em] text-navy uppercase hover:underline"
                            >
                                Buka CRM
                            </Link>
                        }
                    >
                        <div className="space-y-2.5">
                            {rfmBreakdown.map((seg) => (
                                <Link
                                    key={seg.value}
                                    href={`/customers?segment=${seg.value}`}
                                    className="block space-y-1 hover:opacity-85"
                                >
                                    <div className="flex items-center justify-between text-xs">
                                        <span
                                            className={`border px-2 py-0.5 text-[10px] font-medium uppercase ${rfmBadgeClass(seg.value)}`}
                                        >
                                            {seg.label}
                                        </span>
                                        <span className="font-medium text-text-primary">
                                            {seg.count} pelanggan
                                        </span>
                                    </div>
                                    <div className="h-1.5 w-full bg-surface-muted">
                                        <div
                                            className="h-full bg-navy"
                                            style={{
                                                width: `${Math.round((seg.count / maxRfm) * 100)}%`,
                                            }}
                                        />
                                    </div>
                                </Link>
                            ))}
                        </div>
                    </SectionCard>

                    <SectionCard
                        title="Pesanan Terbaru Lintas Kanal"
                        action={
                            <Link
                                href="/orders"
                                className="text-[11px] font-medium tracking-[0.12em] text-navy uppercase hover:underline"
                            >
                                Lihat Semua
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
                                        className="flex items-center justify-between py-2.5 hover:bg-surface-muted/60"
                                    >
                                        <div className="min-w-0 pr-3">
                                            <div className="flex items-center gap-2">
                                                <span className="text-xs font-semibold text-navy">
                                                    {order.order_number}
                                                </span>
                                                <span
                                                    className={`border px-1.5 py-0.5 text-[9px] font-medium uppercase ${channelBadgeClass(order.channel_code)}`}
                                                >
                                                    {order.channel_name}
                                                </span>
                                            </div>
                                            <p className="truncate text-xs text-text-muted">
                                                {order.buyer_name} ·{' '}
                                                {formatDateTime(order.ordered_at)}
                                            </p>
                                        </div>
                                        <div className="shrink-0 text-right">
                                            <p className="text-xs font-semibold">
                                                {formatRupiah(order.gross_amount)}
                                            </p>
                                            <span
                                                className={`inline-block border px-1.5 py-0.5 text-[9px] font-medium uppercase ${statusBadgeClass(order.status_unified)}`}
                                            >
                                                {order.status_label}
                                            </span>
                                        </div>
                                    </Link>
                                ))
                            )}
                        </div>
                    </SectionCard>
                </div>

                <SectionCard
                    title="Stok Terendah & Aktivitas Sinkronisasi"
                    action={
                        <Link
                            href="/inventory"
                            className="text-[11px] font-medium tracking-[0.12em] text-navy uppercase hover:underline"
                        >
                            Kelola Stok
                        </Link>
                    }
                >
                    <div className="grid gap-6 lg:grid-cols-2">
                        <div>
                            <p className="mb-2 text-[10px] font-semibold tracking-[0.14em] text-text-muted uppercase">
                                SKU Mendekati Safety Buffer
                            </p>
                            {lowStockItems.length === 0 ? (
                                <p className="text-xs text-text-muted">
                                    Semua stok SKU berada pada level aman.
                                </p>
                            ) : (
                                <div className="space-y-1.5">
                                    {lowStockItems.map((item) => (
                                        <div
                                            key={item.id}
                                            className="flex items-center justify-between border border-border-subtle px-3 py-2 text-xs"
                                        >
                                            <span className="truncate pr-2 font-medium">
                                                {item.sku} — {item.name}
                                            </span>
                                            <span
                                                className={`shrink-0 font-semibold ${
                                                    item.effective_stock <=
                                                    item.safety_buffer
                                                        ? 'text-danger'
                                                        : 'text-navy'
                                                }`}
                                            >
                                                Stok: {item.effective_stock}{' '}
                                                (Buf {item.safety_buffer})
                                            </span>
                                        </div>
                                    ))}
                                </div>
                            )}
                        </div>

                        <div>
                            <p className="mb-2 text-[10px] font-semibold tracking-[0.14em] text-text-muted uppercase">
                                Log Sinkronisasi Terbaru
                            </p>
                            <div className="space-y-1.5">
                                {recentLogs.map((log) => (
                                    <div
                                        key={log.id}
                                        className="flex items-center justify-between text-xs"
                                    >
                                        <span className="truncate pr-2 text-text-muted">
                                            [{log.channel_name}] {log.topic}
                                            {log.message
                                                ? ` — ${log.message}`
                                                : ''}
                                        </span>
                                        <span
                                            className={`shrink-0 border px-1.5 py-0.5 text-[9px] uppercase ${statusBadgeClass(log.status)}`}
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
        <div className="border border-border-subtle bg-surface p-5 transition-colors hover:border-navy/40">
            <p className="text-[10px] font-semibold tracking-[0.16em] text-text-muted uppercase">
                {label}
            </p>
            <p className="mt-2 font-display text-2xl font-semibold text-navy">
                {value}
            </p>
            <p className="mt-1 text-xs text-text-muted">{hint}</p>
        </div>
    );

    return href ? <Link href={href}>{inner}</Link> : inner;
}
