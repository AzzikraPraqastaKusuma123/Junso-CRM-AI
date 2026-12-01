import { Head, Link, usePage } from '@inertiajs/react';
import { formatRupiah } from '@/lib/format';
import { dashboard } from '@/routes/admin';
import { index as membershipsRoute } from '@/routes/admin/memberships';
import type { AdminDashboardProps } from '@/types/admin';

export default function AdminDashboard() {
    const { stats, best_sellers } = usePage<AdminDashboardProps>().props;

    const cards = [
        { label: 'Pesanan Baru Hari Ini', value: stats.new_orders_today },
        { label: 'Menunggu Verifikasi', value: stats.awaiting_verification },
        {
            label: 'Omzet Bulan Ini',
            value: formatRupiah(stats.revenue_this_month),
        },
        { label: 'Pesanan Bulan Ini', value: stats.orders_this_month },
        { label: 'Member Skin Club Aktif', value: stats.memberships_active },
    ];

    return (
        <>
            <Head title="Dashboard Admin" />

            <div className="flex flex-1 flex-col gap-6 p-4 md:p-6">
                {/* Peringatan pendaftar Skin Club menunggu verifikasi */}
                {stats.memberships_pending > 0 && (
                    <Link
                        href={membershipsRoute({
                            query: { status: 'pending' },
                        })}
                        className="flex items-center justify-between gap-3 border border-navy bg-navy/5 px-5 py-4 transition-colors hover:bg-navy/10"
                    >
                        <span className="text-sm text-navy">
                            <strong>{stats.memberships_pending}</strong>{' '}
                            pendaftar Junso Skin Club menunggu verifikasi
                            pembayaran.
                        </span>
                        <span className="text-[12px] font-medium tracking-[0.12em] text-navy uppercase">
                            Lihat →
                        </span>
                    </Link>
                )}

                <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                    {cards.map((card) => (
                        <div
                            key={card.label}
                            className="rounded-xl border border-border-subtle bg-surface p-5"
                        >
                            <p className="text-[11px] font-medium tracking-[0.14em] text-text-muted uppercase">
                                {card.label}
                            </p>
                            <p className="mt-2 text-2xl font-semibold text-navy">
                                {card.value}
                            </p>
                        </div>
                    ))}
                </div>

                <div className="rounded-xl border border-border-subtle bg-surface p-5">
                    <p className="text-[11px] font-medium tracking-[0.14em] text-text-muted uppercase">
                        Produk Terlaris (30 hari)
                    </p>
                    {best_sellers.length === 0 ? (
                        <p className="mt-4 text-sm text-text-muted">
                            Belum ada penjualan dalam 30 hari terakhir.
                        </p>
                    ) : (
                        <ul className="mt-4 divide-y divide-border-subtle">
                            {best_sellers.map((product) => (
                                <li
                                    key={product.product_name}
                                    className="flex items-center justify-between py-3 text-sm"
                                >
                                    <span className="text-text-primary">
                                        {product.product_name}
                                    </span>
                                    <span className="font-medium text-navy">
                                        {product.total_qty} terjual
                                    </span>
                                </li>
                            ))}
                        </ul>
                    )}
                </div>
            </div>
        </>
    );
}

AdminDashboard.layout = {
    breadcrumbs: [{ title: 'Dashboard', href: dashboard() }],
};
