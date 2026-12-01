import { Head, Link, router, usePage } from '@inertiajs/react';
import { RefreshCw, Search, Truck } from 'lucide-react';
import { useState } from 'react';
import { Pagination } from '@/components/ui';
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

    const navigate = (patch: Partial<OrdersProps['filters']>) => {
        router.get(
            '/orders',
            { ...filters, ...patch },
            { preserveState: true, replace: true },
        );
    };

    return (
        <>
            <Head title="Pesanan Omnichannel" />

            <div className="space-y-5">
                <div className="flex flex-wrap items-end justify-between gap-4">
                    <div>
                        <p className="text-[11px] font-medium tracking-[0.2em] text-text-muted uppercase">
                            Fulfillment Terpusat
                        </p>
                        <h1 className="font-display text-3xl font-medium text-navy">
                            Pesanan Lintas Kanal
                        </h1>
                    </div>

                    <button
                        type="button"
                        onClick={() => router.post('/orders/sync-all')}
                        className="inline-flex items-center gap-2 bg-navy px-4 py-2.5 text-[11px] font-medium tracking-[0.14em] text-white uppercase hover:bg-navy-hover"
                    >
                        <RefreshCw className="h-3.5 w-3.5" />
                        Tarik Pesanan Semua Kanal
                    </button>
                </div>

                {/* Status Tabs */}
                <div className="flex flex-wrap gap-1.5 border border-border-subtle bg-surface p-3">
                    <button
                        type="button"
                        onClick={() => navigate({ status: 'all' })}
                        className={`border px-3 py-1.5 text-xs font-medium ${
                            filters.status === 'all'
                                ? 'border-navy bg-navy text-white'
                                : 'border-border-subtle text-text-muted hover:border-navy'
                        }`}
                    >
                        Semua Status
                    </button>
                    {statuses.map((st) => (
                        <button
                            key={st.value}
                            type="button"
                            onClick={() => navigate({ status: st.value })}
                            className={`border px-3 py-1.5 text-xs font-medium ${
                                filters.status === st.value
                                    ? 'border-navy bg-navy text-white'
                                    : 'border-border-subtle text-text-muted hover:border-navy'
                            }`}
                        >
                            {st.label} ({st.count})
                        </button>
                    ))}
                </div>

                {/* Channel & Search */}
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <div className="flex flex-wrap gap-1.5">
                        <button
                            type="button"
                            onClick={() => navigate({ channel: 'all' })}
                            className={`border px-3 py-1.5 text-xs ${
                                filters.channel === 'all'
                                    ? 'border-navy bg-navy text-white'
                                    : 'border-border-subtle bg-surface text-text-muted'
                            }`}
                        >
                            Semua Kanal
                        </button>
                        {channels.map((c) => (
                            <button
                                key={c.value}
                                type="button"
                                onClick={() => navigate({ channel: c.value })}
                                className={`border px-3 py-1.5 text-xs ${
                                    filters.channel === c.value
                                        ? 'border-navy bg-navy text-white'
                                        : 'border-border-subtle bg-surface text-text-muted'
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
                        className="flex gap-2"
                    >
                        <div className="relative">
                            <Search className="absolute top-2.5 left-2.5 h-3.5 w-3.5 text-text-muted" />
                            <input
                                value={search}
                                onChange={(e) => setSearch(e.target.value)}
                                placeholder="No. order, pembeli, resi..."
                                className="border border-border-subtle bg-surface py-1.5 pr-3 pl-8 text-xs outline-none focus:border-navy"
                            />
                        </div>
                        <button
                            type="submit"
                            className="border border-navy bg-surface px-3 py-1.5 text-xs font-medium text-navy uppercase hover:bg-navy hover:text-white"
                        >
                            Cari
                        </button>
                    </form>
                </div>

                <div className="overflow-x-auto border border-border-subtle bg-surface">
                    <table className="w-full text-left text-xs">
                        <thead className="border-b border-border-subtle bg-surface-muted text-[10px] tracking-[0.12em] text-text-muted uppercase">
                            <tr>
                                <th className="px-4 py-3">Order & Kanal</th>
                                <th className="px-4 py-3">Pembeli</th>
                                <th className="px-4 py-3">Status</th>
                                <th className="px-4 py-3 text-right">
                                    Gross / Net
                                </th>
                                <th className="px-4 py-3">Resi</th>
                                <th className="px-4 py-3 text-right">Aksi</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-border-subtle">
                            {orders.data.length === 0 ? (
                                <tr>
                                    <td
                                        colSpan={6}
                                        className="px-4 py-10 text-center text-text-muted"
                                    >
                                        Tidak ada pesanan pada filter ini.
                                    </td>
                                </tr>
                            ) : (
                                orders.data.map((order) => (
                                    <tr
                                        key={order.id}
                                        className="hover:bg-surface-muted/50"
                                    >
                                        <td className="px-4 py-3">
                                            <Link
                                                href={`/orders/${order.id}`}
                                                className="font-mono font-semibold text-navy hover:underline"
                                            >
                                                {order.order_number}
                                            </Link>
                                            <div className="mt-1 flex items-center gap-2">
                                                <span
                                                    className={`border px-1.5 py-0.5 text-[9px] font-medium uppercase ${channelBadgeClass(order.channel_code)}`}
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
                                            <p className="font-medium text-text-primary">
                                                {order.buyer_name}
                                            </p>
                                            <p className="text-[11px] text-text-muted">
                                                {order.shipping_city || '—'} ·{' '}
                                                {order.items_count} item
                                            </p>
                                        </td>
                                        <td className="px-4 py-3">
                                            <span
                                                className={`inline-block border px-2 py-0.5 text-[10px] font-medium uppercase ${statusBadgeClass(order.status_unified)}`}
                                            >
                                                {order.status_label}
                                            </span>
                                            <p className="mt-0.5 text-[10px] text-text-muted">
                                                {order.status_raw}
                                            </p>
                                        </td>
                                        <td className="px-4 py-3 text-right">
                                            {canViewReports &&
                                            order.gross_amount !== null ? (
                                                <>
                                                    <p className="font-semibold">
                                                        {formatRupiah(
                                                            order.gross_amount,
                                                        )}
                                                    </p>
                                                    <p className="text-[10px] text-text-muted">
                                                        Net{' '}
                                                        {formatRupiah(
                                                            order.net_payout,
                                                        )}
                                                    </p>
                                                </>
                                            ) : (
                                                <span className="text-[11px] text-text-muted">
                                                    Operasional
                                                </span>
                                            )}
                                        </td>
                                        <td className="px-4 py-3 font-mono text-[11px]">
                                            {order.airwaybill_number || '—'}
                                        </td>
                                        <td className="px-4 py-3 text-right">
                                            <div className="inline-flex gap-1.5">
                                                {order.status_unified ===
                                                    'ready_to_ship' && (
                                                    <button
                                                        type="button"
                                                        onClick={() =>
                                                            router.post(
                                                                `/orders/${order.id}/ship`,
                                                            )
                                                        }
                                                        className="inline-flex items-center gap-1 bg-navy px-2.5 py-1 text-[10px] font-medium text-white uppercase hover:bg-navy-hover"
                                                    >
                                                        <Truck className="h-3 w-3" />
                                                        Kirim
                                                    </button>
                                                )}
                                                <Link
                                                    href={`/orders/${order.id}`}
                                                    className="border border-border-subtle px-2.5 py-1 text-[10px] font-medium uppercase hover:border-navy"
                                                >
                                                    Detail
                                                </Link>
                                            </div>
                                        </td>
                                    </tr>
                                ))
                            )}
                        </tbody>
                    </table>
                </div>

                <Pagination
                    links={orders.links}
                    lastPage={orders.last_page}
                />
            </div>
        </>
    );
}
