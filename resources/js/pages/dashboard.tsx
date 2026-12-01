import { Head, Link, router, usePage } from '@inertiajs/react';
import { RefreshCw, Sparkles } from 'lucide-react';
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
    kpis: {
        gross_revenue: number;
        net_payout: number;
        platform_fees: number;
        total_orders: number;
        ready_to_ship: number;
        total_customers: number;
        active_vips: number;
        low_stock_count: number;
    };
    channelBreakdown: Array<{
        id: number;
        code: string;
        name: string;
        mode: string;
        is_active: boolean;
        orders_count: number;
        gross_amount: number;
        net_payout: number;
        last_synced_at: string | null;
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
        kpis,
        channelBreakdown,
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
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': token,
                    'X-Requested-With': 'XMLHttpRequest',
                },
            });
            if (res.ok) {
                setSummary((await res.json()) as ExecutiveSummary);
            }
        } finally {
            setLoadingSummary(false);
        }
    };

    const maxRfm = Math.max(1, ...rfmBreakdown.map((r) => r.count));

    return (
        <>
            <Head title="Ringkasan Omnichannel" />

            <div className="space-y-6">
                <div className="flex flex-wrap items-end justify-between gap-4">
                    <div>
                        <p className="text-[11px] font-medium tracking-[0.2em] text-text-muted uppercase">
                            Pusat Kendali Junso
                        </p>
                        <h1 className="font-display text-3xl font-medium text-navy">
                            Ringkasan Omnichannel & CRM
                        </h1>
                    </div>

                    <button
                        type="button"
                        onClick={() => router.post('/orders/sync-all')}
                        className="inline-flex items-center gap-2 bg-navy px-4 py-2.5 text-[11px] font-medium tracking-[0.14em] text-white uppercase transition-colors hover:bg-navy-hover"
                    >
                        <RefreshCw className="h-3.5 w-3.5" />
                        Sinkron Semua Kanal
                    </button>
                </div>

                {/* KPI Grid */}
                <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                    <KpiCard
                        label="Pendapatan Kotor"
                        value={formatRupiah(kpis.gross_revenue)}
                        hint={`${kpis.total_orders} pesanan non-batal`}
                    />
                    <KpiCard
                        label="Net Payout"
                        value={formatRupiah(kpis.net_payout)}
                        hint={`Potongan fee ${formatRupiah(kpis.platform_fees)}`}
                    />
                    <KpiCard
                        label="Perlu Dikirim"
                        value={`${kpis.ready_to_ship} Order`}
                        hint="Siap proses pickup / resi"
                        href="/orders?status=ready_to_ship"
                    />
                    <KpiCard
                        label="Pelanggan CRM & Buffer"
                        value={`${kpis.total_customers} Profil`}
                        hint={`${kpis.active_vips} VIP · ${kpis.low_stock_count} SKU stok menipis`}
                        href="/customers"
                    />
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
                            {loadingSummary ? 'Menganalisis...' : 'Perbarui Analisis'}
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
                        title="Performa Per Kanal"
                        action={
                            <Link
                                href="/channels"
                                className="text-[11px] font-medium tracking-[0.12em] text-navy uppercase hover:underline"
                            >
                                Kelola Kanal
                            </Link>
                        }
                    >
                        <div className="space-y-3">
                            {channelBreakdown.map((ch) => (
                                <div
                                    key={ch.id}
                                    className="flex items-center justify-between border border-border-subtle p-3"
                                >
                                    <div>
                                        <div className="flex items-center gap-2">
                                            <span
                                                className={`border px-2 py-0.5 text-[10px] font-medium uppercase ${channelBadgeClass(ch.code)}`}
                                            >
                                                {ch.name}
                                            </span>
                                            <span className="text-[10px] text-text-muted uppercase">
                                                {ch.mode}
                                            </span>
                                        </div>
                                        <p className="mt-1 text-xs text-text-muted">
                                            {ch.orders_count} pesanan · Sinkron{' '}
                                            {formatDateTime(ch.last_synced_at)}
                                        </p>
                                    </div>
                                    <div className="text-right">
                                        <p className="text-sm font-semibold text-navy">
                                            {formatRupiah(ch.gross_amount)}
                                        </p>
                                        <p className="text-[11px] text-text-muted">
                                            Net {formatRupiah(ch.net_payout)}
                                        </p>
                                    </div>
                                </div>
                            ))}
                        </div>
                    </SectionCard>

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
                </div>

                <div className="grid gap-6 lg:grid-cols-2">
                    <SectionCard
                        title="Pesanan Terbaru"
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

                    <SectionCard
                        title="Peringatan Stok & Log Terbaru"
                        action={
                            <Link
                                href="/inventory"
                                className="text-[11px] font-medium tracking-[0.12em] text-navy uppercase hover:underline"
                            >
                                Kelola Stok
                            </Link>
                        }
                    >
                        <div className="space-y-4">
                            <div>
                                <p className="mb-2 text-[10px] font-semibold tracking-[0.14em] text-text-muted uppercase">
                                    Stok Terendah
                                </p>
                                {lowStockItems.length === 0 ? (
                                    <p className="text-xs text-text-muted">
                                        Belum ada data SKU.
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
                                    Aktivitas Sinkronisasi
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
