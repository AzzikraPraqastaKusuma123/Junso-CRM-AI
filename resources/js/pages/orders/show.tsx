import { Head, Link, router, usePage } from '@inertiajs/react';
import { ArrowLeft, Truck } from 'lucide-react';
import { SectionCard } from '@/components/ui';
import {
    channelBadgeClass,
    formatDateTime,
    formatRupiah,
    statusBadgeClass,
} from '@/lib/format';
import type { SharedProps } from '@/types';

type OrderDetailProps = SharedProps & {
    order: {
        id: number;
        external_order_id: string;
        order_number: string;
        channel_code: string | null;
        channel_name: string | null;
        status_unified: string;
        status_label: string;
        status_raw: string;
        subtotal: number | null;
        discount_amount: number | null;
        platform_fee: number | null;
        shipping_cost: number | null;
        gross_amount: number | null;
        net_payout: number | null;
        voucher_code: string | null;
        shipping_provider: string | null;
        shipping_service: string | null;
        airwaybill_number: string | null;
        buyer_name: string;
        buyer_phone: string | null;
        shipping_city: string | null;
        ordered_at: string;
        shipped_at: string | null;
        completed_at: string | null;
        cancelled_at: string | null;
        customer: {
            id: number;
            name: string;
            rfm_segment: string;
        } | null;
        items: Array<{
            id: number;
            sku: string;
            product_name: string;
            variant_name: string | null;
            qty: number;
            unit_price: number | null;
            line_total: number | null;
        }>;
        raw_payload: unknown;
    };
};

export default function OrderShow() {
    const { auth, order } = usePage<OrderDetailProps>().props;
    const canViewReports = Boolean(auth.user?.can_view_reports);

    return (
        <>
            <Head title={`Order ${order.order_number}`} />

            <div className="space-y-6">
                <div className="flex flex-wrap items-center justify-between gap-4">
                    <div>
                        <Link
                            href="/orders"
                            className="inline-flex items-center gap-1.5 text-xs text-text-muted hover:text-navy"
                        >
                            <ArrowLeft className="h-3.5 w-3.5" />
                            Kembali ke daftar pesanan
                        </Link>
                        <div className="mt-2 flex flex-wrap items-center gap-2.5">
                            <h1 className="font-display text-3xl font-medium text-navy">
                                {order.order_number}
                            </h1>
                            <span
                                className={`border px-2 py-0.5 text-[10px] font-semibold uppercase ${channelBadgeClass(order.channel_code)}`}
                            >
                                {order.channel_name}
                            </span>
                            <span
                                className={`border px-2 py-0.5 text-[10px] font-semibold uppercase ${statusBadgeClass(order.status_unified)}`}
                            >
                                {order.status_label} ({order.status_raw})
                            </span>
                        </div>
                    </div>

                    {order.status_unified === 'ready_to_ship' && (
                        <button
                            type="button"
                            onClick={() =>
                                router.post(`/orders/${order.id}/ship`)
                            }
                            className="inline-flex items-center gap-2 bg-navy px-4 py-2.5 text-xs font-medium tracking-[0.12em] text-white uppercase hover:bg-navy-hover"
                        >
                            <Truck className="h-4 w-4" />
                            Proses Kirim / Terbitkan Resi
                        </button>
                    )}
                </div>

                <div className="grid gap-6 lg:grid-cols-3">
                    <SectionCard title="Item Pesanan" className="lg:col-span-2">
                        <table className="w-full text-left text-xs">
                            <thead className="border-b border-border-subtle text-[10px] tracking-[0.1em] text-text-muted uppercase">
                                <tr>
                                    <th className="py-2">SKU</th>
                                    <th className="py-2">Produk</th>
                                    <th className="py-2 text-right">Qty</th>
                                    <th className="py-2 text-right">Harga</th>
                                    <th className="py-2 text-right">Total</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-border-subtle">
                                {order.items.map((item) => (
                                    <tr key={item.id}>
                                        <td className="py-2.5 font-mono text-navy">
                                            {item.sku}
                                        </td>
                                        <td className="py-2.5">
                                            {item.product_name}
                                            {item.variant_name && (
                                                <span className="ml-1 text-text-muted">
                                                    ({item.variant_name})
                                                </span>
                                            )}
                                        </td>
                                        <td className="py-2.5 text-right">
                                            {item.qty}
                                        </td>
                                        <td className="py-2.5 text-right">
                                            {canViewReports &&
                                            item.unit_price !== null
                                                ? formatRupiah(item.unit_price)
                                                : '—'}
                                        </td>
                                        <td className="py-2.5 text-right font-semibold">
                                            {canViewReports &&
                                            item.line_total !== null
                                                ? formatRupiah(item.line_total)
                                                : '—'}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>

                        {canViewReports && order.gross_amount !== null ? (
                            <div className="mt-4 space-y-1.5 border-t border-border-subtle pt-4 text-xs">
                                <Row
                                    label="Subtotal"
                                    value={formatRupiah(order.subtotal)}
                                />
                                <Row
                                    label="Diskon / Voucher"
                                    value={`-${formatRupiah(order.discount_amount)}${order.voucher_code ? ` (${order.voucher_code})` : ''}`}
                                />
                                <Row
                                    label="Ongkos Kirim"
                                    value={formatRupiah(order.shipping_cost)}
                                />
                                <Row
                                    label="Gross Pembeli"
                                    value={formatRupiah(order.gross_amount)}
                                    bold
                                />
                                <Row
                                    label="Biaya Platform / Komisi"
                                    value={`-${formatRupiah(order.platform_fee)}`}
                                />
                                <Row
                                    label="Net Payout Diterima"
                                    value={formatRupiah(order.net_payout)}
                                    bold
                                />
                            </div>
                        ) : (
                            <p className="mt-4 rounded-xl bg-surface-muted px-3 py-2 text-xs text-text-muted">
                                Rincian nominal keuangan &amp; fee marketplace
                                hanya ditampilkan untuk role Owner dan
                                Administrator.
                            </p>
                        )}
                    </SectionCard>

                    <div className="space-y-6">
                        <SectionCard title="Pembeli & Pengiriman">
                            <dl className="space-y-2.5 text-xs">
                                <div>
                                    <dt className="text-text-muted">Nama Pembeli</dt>
                                    <dd className="font-medium">
                                        {order.buyer_name}
                                    </dd>
                                </div>
                                {order.customer && (
                                    <div>
                                        <dt className="text-text-muted">
                                            Profil CRM
                                        </dt>
                                        <dd>
                                            <Link
                                                href={`/customers/${order.customer.id}`}
                                                className="font-medium text-navy hover:underline"
                                            >
                                                {order.customer.name} (
                                                {order.customer.rfm_segment})
                                            </Link>
                                        </dd>
                                    </div>
                                )}
                                <div>
                                    <dt className="text-text-muted">Telepon / Kota</dt>
                                    <dd>
                                        {order.buyer_phone || '—'} ·{' '}
                                        {order.shipping_city || '—'}
                                    </dd>
                                </div>
                                <div>
                                    <dt className="text-text-muted">Kurir / Resi</dt>
                                    <dd className="font-mono">
                                        {order.shipping_provider || '—'}{' '}
                                        {order.shipping_service
                                            ? `(${order.shipping_service})`
                                            : ''}{' '}
                                        — {order.airwaybill_number || 'Belum ada resi'}
                                    </dd>
                                </div>
                                <div>
                                    <dt className="text-text-muted">Dipesan</dt>
                                    <dd>{formatDateTime(order.ordered_at)}</dd>
                                </div>
                            </dl>
                        </SectionCard>

                        {canViewReports && order.raw_payload !== null && (
                            <SectionCard title="Payload Mentah Kanal">
                                <pre className="max-h-60 overflow-auto bg-surface-muted p-3 font-mono text-[11px] text-text-muted">
                                    {JSON.stringify(order.raw_payload, null, 2)}
                                </pre>
                            </SectionCard>
                        )}
                    </div>
                </div>
            </div>
        </>
    );
}

function Row({
    label,
    value,
    bold = false,
}: {
    label: string;
    value: string;
    bold?: boolean;
}) {
    return (
        <div
            className={`flex justify-between ${bold ? 'font-semibold text-navy' : 'text-text-muted'}`}
        >
            <span>{label}</span>
            <span>{value}</span>
        </div>
    );
}
