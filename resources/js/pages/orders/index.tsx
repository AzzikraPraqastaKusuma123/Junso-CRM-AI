import { Head, Link, router, usePage } from '@inertiajs/react';
import { ExternalLink, RefreshCw, Search, Truck } from 'lucide-react';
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

type OrdersProps = SharedProps & {
    orders: Paginated<OrderRow>;
    filters: { channel: string; status: string; search: string };
    channels: Array<{ value: string; label: string }>;
    statuses: Array<{ value: string; label: string; count: number }>;
};

export default function OrdersIndex() {
    const { auth, orders, filters, channels, statuses } =
        usePage<OrdersProps>().props;
    const canViewReports = Boolean(auth.user?.can_view_reports);
    const [search, setSearch] = useState(filters.search);
    const [syncingAll, setSyncingAll] = useState(false);
    const [shippingId, setShippingId] = useState<number | null>(null);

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

    return (
        <>
            <Head title="Pesanan Masuk" />

            <div className="space-y-3.5">
                <PageHeader
                    title="Pesanan Masuk"
                    actions={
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
                    }
                />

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
            </div>
        </>
    );
}
