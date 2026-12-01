import { Head, Link, usePage } from '@inertiajs/react';
import { ChevronRight } from 'lucide-react';
import AccountNav from '@/components/account/account-nav';
import { Pagination } from '@/components/pagination';
import OrderStatusBadge from '@/components/store/order-status-badge';
import SectionHeader from '@/components/store/section-header';
import { StoreButtonLink } from '@/components/store/store-button';
import { formatRupiah } from '@/lib/format';
import { shop } from '@/routes';
import { show } from '@/routes/account/orders';
import type { AccountOrdersProps } from '@/types/account';

const container = 'mx-auto w-full max-w-5xl px-4 md:px-6 lg:px-8';

function formatDate(value: string | null): string {
    return value
        ? new Date(value).toLocaleDateString('id-ID', { dateStyle: 'medium' })
        : '—';
}

export default function AccountOrders() {
    const { orders } = usePage<AccountOrdersProps>().props;

    return (
        <>
            <Head title="Pesanan Saya" />

            <section className={`${container} py-12 md:py-16`}>
                <SectionHeader eyebrow="Akun" title="Pesanan Saya" />
                <div className="mt-8">
                    <AccountNav />
                </div>

                {orders.data.length === 0 ? (
                    <div className="mt-12 border border-border-subtle py-16 text-center">
                        <p className="text-sm text-text-muted">
                            Anda belum memiliki pesanan.
                        </p>
                        <div className="mt-6">
                            <StoreButtonLink href={shop()}>
                                Mulai Belanja
                            </StoreButtonLink>
                        </div>
                    </div>
                ) : (
                    <div className="mt-8 divide-y divide-border-subtle border-y border-border-subtle">
                        {orders.data.map((order) => (
                            <Link
                                key={order.id}
                                href={show(order.id).url}
                                aria-label={`Lihat detail pesanan ${order.order_number}`}
                                className="group -mx-2 flex flex-wrap items-center justify-between gap-3 rounded px-2 py-4 transition-colors hover:bg-surface-muted"
                            >
                                <div>
                                    <p className="font-medium text-text-primary transition-colors group-hover:text-navy">
                                        {order.order_number}
                                    </p>
                                    <p className="text-xs text-text-muted">
                                        {formatDate(order.created_at)}
                                    </p>
                                </div>
                                <div className="flex items-center gap-4">
                                    <OrderStatusBadge
                                        status={order.status}
                                        label={order.status_label}
                                    />
                                    <span className="text-sm font-medium text-text-primary">
                                        {formatRupiah(order.total)}
                                    </span>
                                    <span className="flex items-center gap-1 text-[11px] font-medium tracking-[0.1em] text-text-muted uppercase transition-colors group-hover:text-navy">
                                        <span className="hidden sm:inline">
                                            Detail
                                        </span>
                                        <ChevronRight className="size-4 transition-transform group-hover:translate-x-0.5" />
                                    </span>
                                </div>
                            </Link>
                        ))}
                    </div>
                )}

                <Pagination
                    links={orders.links}
                    lastPage={orders.last_page}
                    className="mt-6"
                />
            </section>
        </>
    );
}
