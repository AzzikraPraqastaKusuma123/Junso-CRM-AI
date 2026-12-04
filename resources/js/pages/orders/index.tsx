import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import {
    Download,
    ExternalLink,
    Link2,
    Plus,
    RefreshCw,
    Search,
    Truck,
    Upload,
    X,
} from 'lucide-react';
import { useState } from 'react';
import { PageHeader, Pagination, WorkflowStepsBar } from '@/components/ui';
import {
    channelBadgeClass,
    formatDateTime,
    formatRupiah,
    statusBadgeClass,
} from '@/lib/format';
import type { Paginated, SharedProps } from '@/types';

type OrderRow = {
    id: number;
    order_number: string;
    channel_code: string | null;
    channel_name: string | null;
    status_unified: string;
    status_label: string;
    status_raw: string;
    buyer_name: string;
    shipping_city: string | null;
    items_count: number;
    gross_amount: number | null;
    platform_fee: number | null;
    net_payout: number | null;
    airwaybill_number: string | null;
    web_order_url?: string | null;
    ordered_at: string;
};

type ChannelSummaryItem = {
    id: number;
    code: string;
    label: string;
    name: string;
    mode: string;
    listings_count: number;
    orders_count: number;
    paid_orders_count: number;
    ready_count: number;
    units_count: number;
    gross_amount: number | null;
};

type SellableSkuOption = {
    id: number;
    sku: string;
    name: string;
    price: number;
    stock_on_hand: number;
};

type OrdersProps = SharedProps & {
    orders: Paginated<OrderRow>;
    filters: { channel: string; status: string; search: string };
    channels: Array<{ value: string; label: string }>;
    channelSummary?: ChannelSummaryItem[];
    sellableSkus?: SellableSkuOption[];
    statuses: Array<{ value: string; label: string; count: number }>;
};

export default function OrdersIndex() {
    const {
        auth,
        orders,
        filters,
        channels,
        channelSummary = [],
        sellableSkus = [],
        statuses,
    } = usePage<OrdersProps>().props;
    const canViewReports = Boolean(auth.user?.can_view_reports);
    const [search, setSearch] = useState(filters.search);
    const [syncingAll, setSyncingAll] = useState(false);
    const [shippingId, setShippingId] = useState<number | null>(null);
    const [showManualModal, setShowManualModal] = useState(false);
    const [showImportModal, setShowImportModal] = useState(false);
    const [linkingChannelId, setLinkingChannelId] = useState<number | null>(
        null,
    );

    const handleSyncAll = () => {
        router.post(
            '/orders/sync-all',
            {},
            {
                preserveScroll: true,
                onStart: () => setSyncingAll(true),
                onFinish: () => setSyncingAll(false),
            },
        );
    };

    const handleShip = (orderId: number) => {
        router.post(
            `/orders/${orderId}/ship`,
            {},
            {
                preserveScroll: true,
                onStart: () => setShippingId(orderId),
                onFinish: () => setShippingId(null),
            },
        );
    };

    const navigate = (patch: Partial<OrdersProps['filters']>) => {
        router.get(
            '/orders',
            { ...filters, ...patch },
            { preserveState: true, replace: true },
        );
    };

    const countByStatus = (code: string) =>
        statuses.find((s) => s.value === code)?.count ?? 0;

    const totalOrdersAll = channelSummary.reduce(
        (acc, ch) => acc + ch.orders_count,
        0,
    );
    const totalUnitsAll = channelSummary.reduce(
        (acc, ch) => acc + ch.units_count,
        0,
    );
    const totalReadyAll = channelSummary.reduce(
        (acc, ch) => acc + ch.ready_count,
        0,
    );
    const totalGrossAll = channelSummary.reduce(
        (acc, ch) => acc + (ch.gross_amount ?? 0),
        0,
    );

    const handleLinkChannelSkus = (channelId: number) => {
        router.post(
            `/orders/channels/${channelId}/link-skus`,
            {},
            {
                preserveScroll: true,
                onStart: () => setLinkingChannelId(channelId),
                onFinish: () => setLinkingChannelId(null),
            },
        );
    };

    return (
        <>
            <Head title="Pesanan Masuk" />

            <div className="space-y-3.5">
                <PageHeader
                    title="Pesanan Masuk"
                    actions={
                        <div className="flex flex-wrap items-center gap-2">
                            {canViewReports && channelSummary.length > 0 && (
                                <>
                                    <button
                                        type="button"
                                        onClick={() => setShowImportModal(true)}
                                        className="inline-flex items-center gap-1.5 rounded-xl border border-border-subtle bg-surface px-3.5 py-2 text-xs font-semibold text-text-primary hover:border-navy hover:text-navy"
                                    >
                                        <Upload className="h-3.5 w-3.5" />
                                        Impor CSV Shopee / TikTok
                                    </button>
                                    <button
                                        type="button"
                                        onClick={() => setShowManualModal(true)}
                                        className="inline-flex items-center gap-1.5 rounded-xl border border-navy bg-surface px-3.5 py-2 text-xs font-bold text-navy hover:bg-navy hover:text-white"
                                    >
                                        <Plus className="h-3.5 w-3.5" />
                                        Catat Order Toko
                                    </button>
                                </>
                            )}
                            <button
                                type="button"
                                disabled={syncingAll}
                                onClick={handleSyncAll}
                                className="inline-flex items-center gap-2 rounded-xl bg-navy px-4 py-2 text-xs font-bold text-white hover:bg-navy-hover disabled:opacity-60"
                            >
                                <RefreshCw
                                    className={`h-3.5 w-3.5 ${syncingAll ? 'animate-spin' : ''}`}
                                />
                                {syncingAll ? 'Menyinkronkan...' : 'Sync Order'}
                            </button>
                        </div>
                    }
                />

                {/* 4 Kartu Ringkasan Jumlah Per Toko (mempermudah melihat total order, unit, dan omzet) */}
                {channelSummary.length > 0 && (
                    <div className="grid grid-cols-2 gap-2.5 lg:grid-cols-4">
                        <button
                            type="button"
                            onClick={() => navigate({ channel: 'all' })}
                            className={`rounded-2xl border p-3 text-left transition-colors ${
                                filters.channel === 'all'
                                    ? 'border-navy bg-indigo-50/40'
                                    : 'border-border-subtle bg-surface hover:border-navy/40'
                            }`}
                        >
                            <div className="flex items-center justify-between gap-2">
                                <span className="text-[11px] font-bold text-navy uppercase">
                                    Semua Toko
                                </span>
                                <span className="tabular-nums rounded bg-indigo-100 px-1.5 py-0.5 text-[10px] font-bold text-navy">
                                    {totalReadyAll} siap kemas
                                </span>
                            </div>
                            <p className="tabular-nums mt-1.5 text-lg font-extrabold text-text-primary">
                                {totalOrdersAll} order · {totalUnitsAll} pcs
                            </p>
                            {canViewReports && (
                                <p className="tabular-nums mt-0.5 text-xs font-bold text-navy">
                                    {formatRupiah(totalGrossAll)}
                                </p>
                            )}
                        </button>

                        {channelSummary.map((ch) => (
                            <div
                                key={ch.id}
                                className={`flex flex-col justify-between rounded-2xl border p-3 transition-colors ${
                                    filters.channel === ch.code
                                        ? 'border-navy bg-indigo-50/40'
                                        : 'border-border-subtle bg-surface hover:border-navy/40'
                                }`}
                            >
                                <button
                                    type="button"
                                    onClick={() =>
                                        navigate({ channel: ch.code })
                                    }
                                    className="text-left"
                                >
                                    <div className="flex items-center justify-between gap-1.5">
                                        <span
                                            className={`rounded border px-1.5 py-0.5 text-[10px] font-bold uppercase ${channelBadgeClass(ch.code)}`}
                                        >
                                            {ch.label}
                                        </span>
                                        <span className="tabular-nums text-[11px] font-semibold text-text-muted">
                                            {ch.ready_count} siap kemas
                                        </span>
                                    </div>
                                    <p className="tabular-nums mt-1.5 text-lg font-extrabold text-text-primary">
                                        {ch.orders_count} order ·{' '}
                                        {ch.units_count} pcs
                                    </p>
                                    {canViewReports &&
                                        ch.gross_amount !== null && (
                                            <p className="tabular-nums mt-0.5 text-xs font-bold text-text-primary">
                                                {formatRupiah(ch.gross_amount)}
                                            </p>
                                        )}
                                </button>

                                {canViewReports &&
                                    ch.code !== 'web_junso' &&
                                    ch.listings_count === 0 && (
                                        <button
                                            type="button"
                                            disabled={
                                                linkingChannelId === ch.id
                                            }
                                            onClick={() =>
                                                handleLinkChannelSkus(ch.id)
                                            }
                                            className="mt-2 inline-flex items-center justify-center gap-1 rounded-lg border border-indigo-200 bg-indigo-50/70 px-2.5 py-1 text-[11px] font-bold text-navy hover:bg-navy hover:text-white disabled:opacity-60"
                                        >
                                            <Link2 className="h-3 w-3" />
                                            {linkingChannelId === ch.id
                                                ? 'Menautkan...'
                                                : 'Tautkan Produk Jual'}
                                        </button>
                                    )}
                            </div>
                        ))}
                    </div>
                )}

                <WorkflowStepsBar
                    steps={[
                        {
                            step: 1,
                            title: 'Belum Bayar',
                            count: countByStatus('unpaid'),
                            countLabel: 'order',
                            onClick: () => navigate({ status: 'unpaid' }),
                            tone: 'slate',
                        },
                        {
                            step: 2,
                            title: 'Siap Dikemas',
                            count: countByStatus('ready_to_ship'),
                            countLabel: 'order',
                            onClick: () =>
                                navigate({ status: 'ready_to_ship' }),
                            tone: 'amber',
                        },
                        {
                            step: 3,
                            title: 'Dikirim',
                            count: countByStatus('shipped'),
                            countLabel: 'order',
                            onClick: () => navigate({ status: 'shipped' }),
                            tone: 'indigo',
                        },
                        {
                            step: 4,
                            title: 'Selesai',
                            count: countByStatus('completed'),
                            countLabel: 'order',
                            onClick: () => navigate({ status: 'completed' }),
                            tone: 'teal',
                        },
                    ]}
                />

                {/* Filter Status, Toko, dan Pencarian dalam satu panel kompak */}
                <div className="space-y-2.5 rounded-2xl border border-border-subtle bg-surface p-3 shadow-[0_1px_3px_rgba(17,24,39,0.03)]">
                    <div className="flex flex-nowrap gap-1.5 overflow-x-auto pb-1 sm:flex-wrap sm:overflow-visible sm:pb-0">
                        <button
                            type="button"
                            onClick={() => navigate({ status: 'all' })}
                            className={`shrink-0 rounded-xl border px-3 py-1.5 text-xs font-semibold transition-colors ${
                                filters.status === 'all'
                                    ? 'border-navy bg-navy text-white'
                                    : 'border-border-subtle bg-surface-muted/50 text-text-muted hover:border-navy hover:text-text-primary'
                            }`}
                        >
                            Semua Status
                        </button>
                        {statuses.map((st) => (
                            <button
                                key={st.value}
                                type="button"
                                onClick={() => navigate({ status: st.value })}
                                className={`shrink-0 rounded-xl border px-3 py-1.5 text-xs font-semibold transition-colors ${
                                    filters.status === st.value
                                        ? 'border-navy bg-navy text-white'
                                        : 'border-border-subtle bg-surface-muted/50 text-text-muted hover:border-navy hover:text-text-primary'
                                }`}
                            >
                                {st.label} ({st.count})
                            </button>
                        ))}
                    </div>

                    <div className="flex flex-col gap-2 border-t border-border-subtle pt-2.5 sm:flex-row sm:items-center sm:justify-between">
                        <div className="flex flex-nowrap gap-1.5 overflow-x-auto pb-1 sm:flex-wrap sm:overflow-visible sm:pb-0">
                            <button
                                type="button"
                                onClick={() => navigate({ channel: 'all' })}
                                className={`shrink-0 rounded-xl border px-3 py-1.5 text-xs font-semibold transition-colors ${
                                    filters.channel === 'all'
                                        ? 'border-navy bg-navy text-white'
                                        : 'border-border-subtle bg-surface-muted/50 text-text-muted hover:text-text-primary'
                                }`}
                            >
                                Semua Toko
                            </button>
                            {channels.map((c) => (
                                <button
                                    key={c.value}
                                    type="button"
                                    onClick={() => navigate({ channel: c.value })}
                                    className={`shrink-0 rounded-xl border px-3 py-1.5 text-xs font-semibold transition-colors ${
                                        filters.channel === c.value
                                            ? 'border-navy bg-navy text-white'
                                            : 'border-border-subtle bg-surface-muted/50 text-text-muted hover:text-text-primary'
                                    }`}
                                >
                                    {c.label}
                                </button>
                            ))}
                        </div>

                        <form
                            onSubmit={(e) => {
                                e.preventDefault();
                                navigate({ search });
                            }}
                            className="flex w-full gap-2 sm:w-auto"
                        >
                            <div className="relative flex-1 sm:w-60">
                                <Search className="absolute top-2.5 left-3 h-3.5 w-3.5 text-text-muted" />
                                <input
                                    value={search}
                                    onChange={(e) => setSearch(e.target.value)}
                                    placeholder="No. pesanan, nama pembeli, resi..."
                                    className="w-full rounded-xl border border-border-subtle bg-surface py-1.5 pr-3 pl-8 text-xs outline-none focus:border-navy"
                                />
                            </div>
                            <button
                                type="submit"
                                className="rounded-xl border border-navy bg-surface px-3.5 py-1.5 text-xs font-bold text-navy hover:bg-navy hover:text-white"
                            >
                                Cari
                            </button>
                        </form>
                    </div>
                </div>

                {/* Tabel Desktop */}
                <div className="hidden overflow-x-auto rounded-2xl border border-border-subtle bg-surface shadow-[0_1px_3px_rgba(17,24,39,0.03)] md:block">
                    <table className="w-full text-left text-xs">
                        <thead className="border-b border-border-subtle bg-surface-muted/70 text-[11px] font-semibold text-text-muted">
                            <tr>
                                <th className="px-4 py-3">Pesanan</th>
                                <th className="px-4 py-3">Pembeli</th>
                                <th className="px-4 py-3">Status</th>
                                <th className="px-4 py-3 text-right">
                                    {canViewReports
                                        ? 'Total / Uang Bersih'
                                        : 'Mode Tampilan'}
                                </th>
                                <th className="px-4 py-3">No. Resi</th>
                                <th className="px-4 py-3 text-right">
                                    Langkah Berikutnya
                                </th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-border-subtle">
                            {orders.data.length === 0 ? (
                                <tr>
                                    <td
                                        colSpan={6}
                                        className="px-4 py-8 text-center text-text-muted"
                                    >
                                        Belum ada pesanan yang cocok dengan
                                        pilihan di atas.
                                    </td>
                                </tr>
                            ) : (
                                orders.data.map((order) => (
                                    <tr
                                        key={order.id}
                                        className="hover:bg-surface-muted/40"
                                    >
                                        <td className="px-4 py-3">
                                            <Link
                                                href={`/orders/${order.id}`}
                                                className="font-mono font-bold text-navy hover:underline"
                                            >
                                                {order.order_number}
                                            </Link>
                                            <div className="mt-1 flex items-center gap-2">
                                                <span
                                                    className={`rounded border px-1.5 py-0.5 text-[11px] font-semibold uppercase ${channelBadgeClass(order.channel_code)}`}
                                                >
                                                    {order.channel_name}
                                                </span>
                                                <span className="text-[11px] text-text-muted">
                                                    {formatDateTime(
                                                        order.ordered_at,
                                                    )}
                                                </span>
                                            </div>
                                        </td>
                                        <td className="px-4 py-3">
                                            <p className="font-semibold text-text-primary">
                                                {order.buyer_name}
                                            </p>
                                            <p className="text-[11px] text-text-muted">
                                                {order.shipping_city || '—'} ·{' '}
                                                {order.items_count} barang
                                            </p>
                                        </td>
                                        <td className="px-4 py-3">
                                            <span
                                                className={`inline-block rounded-md border px-2 py-0.5 text-[10px] font-bold uppercase ${statusBadgeClass(order.status_unified)}`}
                                            >
                                                {order.status_label}
                                            </span>
                                            <p className="mt-0.5 text-[10px] text-text-muted">
                                                Asal: {order.status_raw}
                                            </p>
                                        </td>
                                        <td className="tabular-nums px-4 py-3 text-right">
                                            {canViewReports &&
                                            order.gross_amount !== null ? (
                                                <>
                                                    <p className="font-bold text-text-primary">
                                                        {formatRupiah(
                                                            order.gross_amount,
                                                        )}
                                                    </p>
                                                    <p className="text-[10px] text-text-muted">
                                                        Bersih{' '}
                                                        {formatRupiah(
                                                            order.net_payout,
                                                        )}
                                                    </p>
                                                </>
                                            ) : (
                                                <span className="text-[11px] text-text-muted">
                                                    Fokus Packing
                                                </span>
                                            )}
                                        </td>
                                        <td className="px-4 py-3 font-mono text-[11px]">
                                            {order.airwaybill_number || '—'}
                                        </td>
                                        <td className="px-4 py-3 text-right">
                                            <div className="inline-flex gap-1.5">
                                                {order.status_unified ===
                                                    'ready_to_ship' &&
                                                    (order.channel_code ===
                                                    'web_junso' ? (
                                                        order.web_order_url ? (
                                                            <a
                                                                href={
                                                                    order.web_order_url
                                                                }
                                                                target="_blank"
                                                                rel="noreferrer"
                                                                className="inline-flex items-center gap-1 rounded-lg border border-indigo-200 bg-indigo-50/70 px-2.5 py-1 text-[11px] font-bold text-navy hover:bg-navy hover:text-white"
                                                            >
                                                                <ExternalLink className="h-3 w-3" />
                                                                Kirim di Web
                                                            </a>
                                                        ) : null
                                                    ) : (
                                                        <button
                                                            type="button"
                                                            disabled={
                                                                shippingId ===
                                                                order.id
                                                            }
                                                            onClick={() =>
                                                                handleShip(
                                                                    order.id,
                                                                )
                                                            }
                                                            className="inline-flex items-center gap-1 rounded-lg bg-navy px-2.5 py-1 text-[11px] font-bold text-white hover:bg-navy-hover disabled:opacity-60"
                                                        >
                                                            <Truck className="h-3 w-3" />
                                                            {shippingId ===
                                                            order.id
                                                                ? 'Memproses...'
                                                                : 'Buat Resi'}
                                                        </button>
                                                    ))}
                                                <Link
                                                    href={`/orders/${order.id}`}
                                                    className="rounded-lg border border-border-subtle px-2.5 py-1 text-[11px] font-semibold text-text-primary hover:border-navy hover:text-navy"
                                                >
                                                    Rincian
                                                </Link>
                                            </div>
                                        </td>
                                    </tr>
                                ))
                            )}
                        </tbody>
                    </table>
                </div>

                {/* Kartu Mobile (< md) */}
                <div className="space-y-3 md:hidden">
                    {orders.data.length === 0 ? (
                        <div className="rounded-2xl border border-dashed border-border-subtle bg-surface p-8 text-center text-xs text-text-muted">
                            Belum ada pesanan pada filter ini.
                        </div>
                    ) : (
                        orders.data.map((order) => (
                            <div
                                key={order.id}
                                className="rounded-2xl border border-border-subtle bg-surface p-4"
                            >
                                <div className="flex items-start justify-between gap-2">
                                    <div>
                                        <Link
                                            href={`/orders/${order.id}`}
                                            className="font-mono text-xs font-bold text-navy hover:underline"
                                        >
                                            {order.order_number}
                                        </Link>
                                        <p className="mt-0.5 text-xs font-bold text-text-primary">
                                            {order.buyer_name} ·{' '}
                                            {order.items_count} barang
                                        </p>
                                    </div>
                                    <span
                                        className={`rounded-md border px-2 py-0.5 text-[10px] font-bold uppercase ${statusBadgeClass(order.status_unified)}`}
                                    >
                                        {order.status_label}
                                    </span>
                                </div>
                                <div className="mt-2 flex flex-wrap items-center justify-between gap-2 text-[11px] text-text-muted">
                                    <span>
                                        {order.channel_name} ·{' '}
                                        {order.shipping_city || '—'}
                                    </span>
                                    {canViewReports &&
                                        order.gross_amount !== null && (
                                            <span className="tabular-nums font-bold text-text-primary">
                                                {formatRupiah(
                                                    order.gross_amount,
                                                )}
                                            </span>
                                        )}
                                </div>
                                <div className="mt-3 flex flex-wrap gap-2">
                                    {order.status_unified === 'ready_to_ship' &&
                                        (order.channel_code === 'web_junso' ? (
                                            order.web_order_url ? (
                                                <a
                                                    href={order.web_order_url}
                                                    target="_blank"
                                                    rel="noreferrer"
                                                    className="inline-flex flex-1 items-center justify-center gap-1 rounded-xl border border-indigo-200 bg-indigo-50/70 px-3 py-1.5 text-xs font-bold text-navy"
                                                >
                                                    <ExternalLink className="h-3.5 w-3.5" />
                                                    Kirim di Web
                                                </a>
                                            ) : null
                                        ) : (
                                            <button
                                                type="button"
                                                disabled={
                                                    shippingId === order.id
                                                }
                                                onClick={() =>
                                                    handleShip(order.id)
                                                }
                                                className="inline-flex flex-1 items-center justify-center gap-1 rounded-xl bg-navy px-3 py-1.5 text-xs font-bold text-white disabled:opacity-60"
                                            >
                                                <Truck className="h-3.5 w-3.5" />
                                                {shippingId === order.id
                                                    ? 'Memproses...'
                                                    : 'Buat Resi'}
                                            </button>
                                        ))}
                                    <Link
                                        href={`/orders/${order.id}`}
                                        className="inline-flex flex-1 items-center justify-center rounded-xl border border-border-subtle px-3 py-1.5 text-xs font-semibold text-text-primary"
                                    >
                                        Lihat Rincian
                                    </Link>
                                </div>
                            </div>
                        ))
                    )}
                </div>

                <Pagination
                    links={orders.links}
                    lastPage={orders.last_page}
                />

                {showManualModal && canViewReports && (
                    <ManualOrderModal
                        channels={channelSummary}
                        skus={sellableSkus}
                        onClose={() => setShowManualModal(false)}
                    />
                )}

                {showImportModal && canViewReports && (
                    <ImportMarketplaceCsvModal
                        channels={channelSummary}
                        onClose={() => setShowImportModal(false)}
                    />
                )}
            </div>
        </>
    );
}

function ManualOrderModal({
    channels,
    skus,
    onClose,
}: {
    channels: ChannelSummaryItem[];
    skus: SellableSkuOption[];
    onClose: () => void;
}) {
    const defaultChannel =
        channels.find((c) => c.code === 'shopee') ?? channels[0];
    const [simulatingId, setSimulatingId] = useState<number | null>(null);

    const form = useForm({
        channel_id: defaultChannel?.id ?? 1,
        master_sku_id: skus[0]?.id ?? 1,
        qty: 1,
        status: 'ready_to_ship',
        buyer_name: '',
        buyer_phone: '',
        shipping_city: '',
        order_number: '',
        airwaybill_number: '',
    });

    const selectedSku = skus.find((s) => s.id === Number(form.data.master_sku_id));

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        form.post('/orders/manual', {
            preserveScroll: true,
            onSuccess: () => onClose(),
        });
    };

    const runQuickSim = (channelId: number) => {
        router.post(
            `/orders/channels/${channelId}/simulate`,
            {},
            {
                preserveScroll: true,
                onStart: () => setSimulatingId(channelId),
                onFinish: () => setSimulatingId(null),
                onSuccess: () => onClose(),
            },
        );
    };

    return (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/50 p-4">
            <div className="max-h-[90dvh] w-full max-w-lg space-y-4 overflow-y-auto rounded-2xl border border-border-subtle bg-surface p-5 shadow-xl sm:p-6">
                <div className="flex items-start justify-between gap-2 border-b border-border-subtle pb-3">
                    <div>
                        <h2 className="text-base font-bold text-text-primary">
                            Catat Pesanan Toko
                        </h2>
                        <p className="mt-0.5 text-xs text-text-muted">
                            Masukkan pesanan Shopee, TikTok Shop, atau Website agar stok gudang dan laporan omzet langsung terhitung.
                        </p>
                    </div>
                    <button
                        type="button"
                        onClick={onClose}
                        className="rounded-lg p-1 text-text-muted hover:bg-surface-muted"
                    >
                        <X className="h-4 w-4" />
                    </button>
                </div>

                {/* Tombol Uji Simulasi Cepat Shopee & TikTok */}
                <div className="rounded-xl border border-border-subtle bg-surface-muted/40 p-3">
                    <p className="mb-2 text-[11px] font-bold text-text-primary">
                        Buat 1 Order Simulasi Cepat (Mode Sandbox):
                    </p>
                    <div className="flex flex-wrap gap-2">
                        {channels
                            .filter((c) => c.code !== 'web_junso')
                            .map((ch) => (
                                <button
                                    key={ch.id}
                                    type="button"
                                    disabled={simulatingId !== null}
                                    onClick={() => runQuickSim(ch.id)}
                                    className="rounded-lg border border-navy/30 bg-surface px-3 py-1.5 text-xs font-bold text-navy hover:bg-navy hover:text-white disabled:opacity-60"
                                >
                                    {simulatingId === ch.id
                                        ? 'Membuat...'
                                        : `+ Test Order ${ch.label}`}
                                </button>
                            ))}
                    </div>
                </div>

                <form onSubmit={submit} className="space-y-3">
                    <div className="grid grid-cols-2 gap-3">
                        <div>
                            <label className="mb-1 block text-xs font-semibold text-text-primary">
                                Pilih Toko
                            </label>
                            <select
                                value={form.data.channel_id}
                                onChange={(e) =>
                                    form.setData(
                                        'channel_id',
                                        Number(e.target.value),
                                    )
                                }
                                className="w-full rounded-xl border border-border-subtle bg-surface px-3 py-2 text-xs outline-none focus:border-navy"
                            >
                                {channels.map((c) => (
                                    <option key={c.id} value={c.id}>
                                        {c.label}
                                    </option>
                                ))}
                            </select>
                        </div>

                        <div>
                            <label className="mb-1 block text-xs font-semibold text-text-primary">
                                Status Pesanan
                            </label>
                            <select
                                value={form.data.status}
                                onChange={(e) =>
                                    form.setData('status', e.target.value)
                                }
                                className="w-full rounded-xl border border-border-subtle bg-surface px-3 py-2 text-xs outline-none focus:border-navy"
                            >
                                <option value="ready_to_ship">
                                    Siap Dikemas
                                </option>
                                <option value="shipped">Dikirim</option>
                                <option value="completed">Selesai</option>
                                <option value="unpaid">Belum Bayar</option>
                            </select>
                        </div>
                    </div>

                    <div className="grid grid-cols-3 gap-2.5">
                        <div className="col-span-2">
                            <label className="mb-1 block text-xs font-semibold text-text-primary">
                                Produk (SKU)
                            </label>
                            <select
                                value={form.data.master_sku_id}
                                onChange={(e) =>
                                    form.setData(
                                        'master_sku_id',
                                        Number(e.target.value),
                                    )
                                }
                                className="w-full rounded-xl border border-border-subtle bg-surface px-3 py-2 text-xs outline-none focus:border-navy"
                            >
                                {skus.map((s) => (
                                    <option key={s.id} value={s.id}>
                                        {s.sku} — {s.name} ({s.stock_on_hand} pcs)
                                    </option>
                                ))}
                            </select>
                        </div>
                        <div>
                            <label className="mb-1 block text-xs font-semibold text-text-primary">
                                Jumlah (Qty)
                            </label>
                            <input
                                type="number"
                                min={1}
                                max={999}
                                required
                                value={form.data.qty}
                                onChange={(e) =>
                                    form.setData('qty', Number(e.target.value))
                                }
                                className="w-full rounded-xl border border-border-subtle px-3 py-2 text-xs outline-none focus:border-navy"
                            />
                        </div>
                    </div>

                    {selectedSku && (
                        <p className="rounded-lg bg-surface-muted px-3 py-1.5 text-xs font-semibold text-navy">
                            Estimasi Total: {formatRupiah(selectedSku.price * form.data.qty)} ({form.data.qty} pcs)
                        </p>
                    )}

                    <div className="grid grid-cols-2 gap-3">
                        <div>
                            <label className="mb-1 block text-xs font-semibold text-text-primary">
                                Nama Pembeli
                            </label>
                            <input
                                required
                                value={form.data.buyer_name}
                                onChange={(e) =>
                                    form.setData('buyer_name', e.target.value)
                                }
                                placeholder="Nama pembeli"
                                className="w-full rounded-xl border border-border-subtle px-3 py-2 text-xs outline-none focus:border-navy"
                            />
                        </div>
                        <div>
                            <label className="mb-1 block text-xs font-semibold text-text-primary">
                                No. WA (Opsional)
                            </label>
                            <input
                                value={form.data.buyer_phone}
                                onChange={(e) =>
                                    form.setData('buyer_phone', e.target.value)
                                }
                                placeholder="0812..."
                                className="w-full rounded-xl border border-border-subtle px-3 py-2 text-xs outline-none focus:border-navy"
                            />
                        </div>
                    </div>

                    <div className="grid grid-cols-2 gap-3">
                        <div>
                            <label className="mb-1 block text-xs font-semibold text-text-primary">
                                Kota Tujuan
                            </label>
                            <input
                                value={form.data.shipping_city}
                                onChange={(e) =>
                                    form.setData(
                                        'shipping_city',
                                        e.target.value,
                                    )
                                }
                                placeholder="Jakarta Barat"
                                className="w-full rounded-xl border border-border-subtle px-3 py-2 text-xs outline-none focus:border-navy"
                            />
                        </div>
                        <div>
                            <label className="mb-1 block text-xs font-semibold text-text-primary">
                                No. Resi (Opsional)
                            </label>
                            <input
                                value={form.data.airwaybill_number}
                                onChange={(e) =>
                                    form.setData(
                                        'airwaybill_number',
                                        e.target.value,
                                    )
                                }
                                placeholder="SPX / J&T / Resi"
                                className="w-full rounded-xl border border-border-subtle px-3 py-2 font-mono text-xs outline-none focus:border-navy"
                            />
                        </div>
                    </div>

                    <div className="flex justify-end gap-2 pt-2">
                        <button
                            type="button"
                            onClick={onClose}
                            className="rounded-xl border border-border-subtle px-4 py-2 text-xs font-semibold text-text-muted hover:text-text-primary"
                        >
                            Batal
                        </button>
                        <button
                            type="submit"
                            disabled={form.processing}
                            className="rounded-xl bg-navy px-4 py-2 text-xs font-bold text-white hover:bg-navy-hover disabled:opacity-60"
                        >
                            {form.processing ? 'Menyimpan...' : 'Simpan Order'}
                        </button>
                    </div>
                </form>
            </div>
        </div>
    );
}

function ImportMarketplaceCsvModal({
    channels,
    onClose,
}: {
    channels: ChannelSummaryItem[];
    onClose: () => void;
}) {
    const defaultChannel =
        channels.find((c) => c.code === 'shopee') ?? channels[0];
    const form = useForm<{ channel_id: number; csv_file: File | null }>({
        channel_id: defaultChannel?.id ?? 1,
        csv_file: null,
    });

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        form.post('/orders/import-csv', {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: () => onClose(),
        });
    };

    return (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/50 p-4">
            <form
                onSubmit={submit}
                className="w-full max-w-md space-y-4 rounded-2xl border border-border-subtle bg-surface p-5 shadow-xl sm:p-6"
            >
                <div className="flex items-start justify-between gap-2 border-b border-border-subtle pb-3">
                    <div>
                        <h2 className="text-base font-bold text-text-primary">
                            Impor CSV Pesanan Shopee atau TikTok
                        </h2>
                        <p className="mt-1 text-xs text-text-muted">
                            Mendukung CSV ekspor Shopee Seller Centre (No. Pesanan, Nomor Referensi SKU, Jumlah) dan TikTok Shop Seller Center (Order ID, Seller SKU, Quantity).
                        </p>
                    </div>
                    <button
                        type="button"
                        onClick={onClose}
                        className="rounded-lg p-1 text-text-muted hover:bg-surface-muted"
                    >
                        <X className="h-4 w-4" />
                    </button>
                </div>

                <div>
                    <label className="mb-1 block text-xs font-semibold text-text-primary">
                        Pilih Kanal Asal Order
                    </label>
                    <select
                        value={form.data.channel_id}
                        onChange={(e) =>
                            form.setData('channel_id', Number(e.target.value))
                        }
                        className="w-full rounded-xl border border-border-subtle bg-surface px-3 py-2 text-xs outline-none focus:border-navy"
                    >
                        {channels.map((c) => (
                            <option key={c.id} value={c.id}>
                                {c.label}
                            </option>
                        ))}
                    </select>
                </div>

                <div>
                    <div className="mb-1.5 flex items-center justify-between">
                        <label className="text-xs font-semibold text-text-primary">
                            Upload File CSV (.csv)
                        </label>
                        <a
                            href="/orders/template-csv"
                            className="inline-flex items-center gap-1 text-[11px] font-bold text-navy hover:underline"
                        >
                            <Download className="h-3 w-3" />
                            Unduh Contoh CSV
                        </a>
                    </div>
                    <input
                        type="file"
                        accept=".csv,.txt"
                        required
                        onChange={(e) =>
                            form.setData(
                                'csv_file',
                                e.target.files?.[0] ?? null,
                            )
                        }
                        className="w-full rounded-xl border border-border-subtle bg-surface-muted/40 px-3 py-2 text-xs"
                    />
                    {form.errors.csv_file && (
                        <p className="mt-1 text-xs font-medium text-danger">
                            {form.errors.csv_file}
                        </p>
                    )}
                </div>

                <div className="flex justify-end gap-2 pt-1">
                    <button
                        type="button"
                        onClick={onClose}
                        className="rounded-xl border border-border-subtle px-4 py-2 text-xs font-semibold text-text-muted hover:text-text-primary"
                    >
                        Batal
                    </button>
                    <button
                        type="submit"
                        disabled={form.processing}
                        className="rounded-xl bg-navy px-4 py-2 text-xs font-bold text-white hover:bg-navy-hover disabled:opacity-60"
                    >
                        {form.processing ? 'Mengimpor...' : 'Impor Pesanan'}
                    </button>
                </div>
            </form>
        </div>
    );
}
