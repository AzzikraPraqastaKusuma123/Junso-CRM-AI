import { Head, Link, router, usePage } from '@inertiajs/react';
import { show } from '@/actions/App/Http/Controllers/Admin/OrderController';
import { Pagination } from '@/components/pagination';
import { formatRupiah } from '@/lib/format';
import { dashboard } from '@/routes/admin';
import { index as ordersRoute } from '@/routes/admin/orders';
import type { AdminOrdersIndexProps } from '@/types/admin';

const statusTone: Record<string, string> = {
    menunggu_pembayaran: 'bg-amber-100 text-amber-800',
    menunggu_verifikasi: 'bg-blue-100 text-blue-800',
    diproses: 'bg-indigo-100 text-indigo-800',
    dikirim: 'bg-cyan-100 text-cyan-800',
    selesai: 'bg-green-100 text-green-800',
    dibatalkan: 'bg-red-100 text-red-700',
};

function StatusBadge({ status, label }: { status: string; label: string }) {
    return (
        <span
            className={`inline-block px-2 py-1 text-[10px] font-medium tracking-[0.08em] uppercase ${
                statusTone[status] ?? 'bg-neutral-100 text-neutral-700'
            }`}
        >
            {label}
        </span>
    );
}

export default function AdminOrdersIndex() {
    const { orders, filters, statuses } =
        usePage<AdminOrdersIndexProps>().props;

    const changeStatus = (status: string) => {
        router.get(ordersRoute().url, status ? { status } : {}, {
            preserveState: true,
            preserveScroll: true,
            replace: true,
        });
    };

    return (
        <>
            <Head title="Pesanan" />

            <div className="flex flex-1 flex-col gap-5 p-4 md:p-6">
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <h1 className="font-display text-2xl font-medium text-navy">
                        Pesanan
                    </h1>
                    <select
                        value={filters.status}
                        onChange={(event) => changeStatus(event.target.value)}
                        className="border border-border-subtle bg-surface px-3 py-2 text-sm outline-none focus:border-navy"
                    >
                        <option value="">Semua Status</option>
                        {statuses.map((status) => (
                            <option key={status.value} value={status.value}>
                                {status.label}
                            </option>
                        ))}
                    </select>
                </div>

                <div className="overflow-x-auto rounded-xl border border-border-subtle bg-surface">
                    <table className="w-full text-left text-sm">
                        <thead className="border-b border-border-subtle text-[11px] tracking-[0.1em] text-text-muted uppercase">
                            <tr>
                                <th className="px-4 py-3">No. Pesanan</th>
                                <th className="px-4 py-3">Pelanggan</th>
                                <th className="px-4 py-3">Status</th>
                                <th className="px-4 py-3 text-right">Total</th>
                                <th className="px-4 py-3" />
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-border-subtle">
                            {orders.data.length === 0 ? (
                                <tr>
                                    <td
                                        colSpan={5}
                                        className="px-4 py-10 text-center text-text-muted"
                                    >
                                        Tidak ada pesanan.
                                    </td>
                                </tr>
                            ) : (
                                orders.data.map((order) => (
                                    <tr
                                        key={order.id}
                                        className="hover:bg-surface-muted"
                                    >
                                        <td className="px-4 py-3 font-medium text-text-primary">
                                            {order.order_number}
                                        </td>
                                        <td className="px-4 py-3 text-text-muted">
                                            {order.customer ?? '—'}
                                        </td>
                                        <td className="px-4 py-3">
                                            <StatusBadge
                                                status={order.status}
                                                label={order.status_label}
                                            />
                                        </td>
                                        <td className="px-4 py-3 text-right text-text-primary">
                                            {formatRupiah(order.total)}
                                        </td>
                                        <td className="px-4 py-3 text-right">
                                            <Link
                                                href={show(order.id).url}
                                                className="text-[12px] font-medium tracking-[0.1em] text-navy uppercase hover:underline"
                                            >
                                                Detail
                                            </Link>
                                        </td>
                                    </tr>
                                ))
                            )}
                        </tbody>
                    </table>
                </div>

                <Pagination links={orders.links} lastPage={orders.last_page} />
            </div>
        </>
    );
}

AdminOrdersIndex.layout = {
    breadcrumbs: [
        { title: 'Dashboard', href: dashboard() },
        { title: 'Pesanan', href: ordersRoute() },
    ],
};
