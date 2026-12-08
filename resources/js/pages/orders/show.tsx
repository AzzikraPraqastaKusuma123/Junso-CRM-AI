import { Head, Link, router, usePage } from "@inertiajs/react";
import { ExternalLink, Truck } from "lucide-react";
import { useState } from "react";
import { PageHeader, SectionCard } from "@/components/ui";
import {
    channelBadgeClass,
    formatDateTime,
    formatRupiah,
    statusBadgeClass,
} from "@/lib/format";
import type { SharedProps } from "@/types";

type OrderDetailProps = SharedProps & {
    order: {
        id: number;
        external_order_id: string;
        order_number: string;
        channel_code: string | null;
        channel_name: string | null;
        web_order_url?: string | null;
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
    const [shipping, setShipping] = useState(false);

    const handleShip = () => {
        router.post(
            `/orders/${order.id}/ship`,
            {},
            {
                preserveScroll: true,
                onStart: () => setShipping(true),
                onFinish: () => setShipping(false),
            },
        );
    };

    return (
        <>
            <Head title={`Pesanan ${order.order_number}`} />

            <div className="space-y-3.5">
                <PageHeader
                    backHref="/orders"
                    backLabel="Daftar Pesanan"
                    title={`Pesanan ${order.order_number}`}
                    description={`${order.channel_name || "Toko"} · ${formatDateTime(order.ordered_at)}`}
                    actions={
                        <>
                            <span
                                className={`rounded-lg border px-2.5 py-1 text-[11px] font-semibold ${channelBadgeClass(order.channel_code)}`}
                            >
                                {order.channel_name}
                            </span>
                            <span
                                className={`rounded-lg border px-2.5 py-1 text-[11px] font-semibold ${statusBadgeClass(order.status_unified)}`}
                            >
                                {order.status_label}
                            </span>
                            {order.status_unified === "ready_to_ship" && (
                                <button
                                    type="button"
                                    disabled={shipping}
                                    onClick={handleShip}
                                    className="inline-flex justify-center items-center gap-1.5 rounded-lg bg-navy px-3.5 h-9 text-[13px] font-medium text-white hover:bg-navy-hover disabled:opacity-60"
                                >
                                    <Truck className="h-4 w-4" />
                                    {shipping ? "Memproses..." : "Buat Resi"}
                                </button>
                            )}
                            {order.status_unified === "ready_to_ship" &&
                                order.channel_code === "web_junso" &&
                                order.web_order_url && (
                                    <a
                                        href={order.web_order_url}
                                        target="_blank"
                                        rel="noreferrer"
                                        className="inline-flex justify-center items-center gap-1.5 rounded-lg border border-indigo-200 bg-indigo-50 px-3.5 h-9 text-[13px] font-medium text-navy hover:bg-navy hover:text-white"
                                    >
                                        <ExternalLink className="h-4 w-4" />
                                        Buka di Web
                                    </a>
                                )}
                        </>
                    }
                />

                <div className="grid grid-cols-1 gap-3.5 lg:grid-cols-3">
                    <SectionCard
                        title="Barang yang Dipesan"
                        className="lg:col-span-2"
                    >
                        <div className="space-y-2.5 md:hidden">
                            {order.items.map((item) => (
                                <div
                                    key={item.id}
                                    className="rounded-xl border border-border-subtle bg-surface-muted/40 p-3 text-xs"
                                >
                                    <div className="flex items-start justify-between gap-2">
                                        <div className="min-w-0">
                                            <p className="font-mono text-[11px] font-semibold text-navy">
                                                {item.sku}
                                            </p>
                                            <p className="mt-0.5 font-semibold text-text-primary">
                                                {item.product_name}
                                                {item.variant_name && (
                                                    <span className="ml-1 font-normal text-text-muted">
                                                        ({item.variant_name})
                                                    </span>
                                                )}
                                            </p>
                                        </div>
                                        <span className="tabular-nums shrink-0 rounded-lg bg-surface px-2 py-0.5 font-semibold text-text-primary">
                                            {item.qty} pcs
                                        </span>
                                    </div>
                                    {canViewReports &&
                                        item.line_total !== null && (
                                            <div className="mt-2 flex items-center justify-between border-t border-border-subtle pt-1.5 text-[11px] tabular-nums text-text-muted">
                                                <span>
                                                    @{" "}
                                                    {item.unit_price !== null
                                                        ? formatRupiah(
                                                              item.unit_price,
                                                          )
                                                        : "—"}
                                                </span>
                                                <span className="font-semibold text-text-primary">
                                                    {formatRupiah(
                                                        item.line_total,
                                                    )}
                                                </span>
                                            </div>
                                        )}
                                </div>
                            ))}
                        </div>

                        <div className="hidden overflow-x-auto md:block">
                            <table className="w-full text-left text-xs">
                                <thead className="border-b border-border-subtle text-[11px] font-semibold text-text-muted">
                                    <tr>
                                        <th className="py-2 pr-2">Kode</th>
                                        <th className="py-2 pr-2">
                                            Nama Produk
                                        </th>
                                        <th className="py-2 text-right">
                                            Jumlah
                                        </th>
                                        <th className="py-2 text-right">
                                            Harga
                                        </th>
                                        <th className="py-2 text-right">
                                            Subtotal
                                        </th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-border-subtle tabular-nums">
                                    {order.items.map((item) => (
                                        <tr key={item.id}>
                                            <td className="py-2.5 pr-2 font-mono font-semibold text-navy">
                                                {item.sku}
                                            </td>
                                            <td className="py-2.5 pr-2 font-medium text-text-primary">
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
                                                    ? formatRupiah(
                                                          item.unit_price,
                                                      )
                                                    : "—"}
                                            </td>
                                            <td className="py-2.5 text-right font-semibold">
                                                {canViewReports &&
                                                item.line_total !== null
                                                    ? formatRupiah(
                                                          item.line_total,
                                                      )
                                                    : "—"}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>

                        {canViewReports && order.gross_amount !== null ? (
                            <div className="mt-4 space-y-1.5 border-t border-border-subtle pt-4 text-xs tabular-nums">
                                <Row
                                    label="Total Harga Barang"
                                    value={formatRupiah(order.subtotal)}
                                />
                                <Row
                                    label="Diskon / Voucher"
                                    value={`-${formatRupiah(order.discount_amount)}${order.voucher_code ? ` (${order.voucher_code})` : ""}`}
                                />
                                <Row
                                    label="Ongkos Kirim"
                                    value={formatRupiah(order.shipping_cost)}
                                />
                                <Row
                                    label="Total Dibayar Pembeli"
                                    value={formatRupiah(order.gross_amount)}
                                    bold
                                />
                                <Row
                                    label="Potongan Biaya Marketplace"
                                    value={`-${formatRupiah(order.platform_fee)}`}
                                />
                                <Row
                                    label="Uang Bersih Diterima Toko"
                                    value={formatRupiah(order.net_payout)}
                                    bold
                                />
                            </div>
                        ) : (
                            <p className="mt-4 rounded-xl border border-border-subtle bg-surface-muted px-3.5 py-2.5 text-xs text-text-muted">
                                Rincian nominal harga serta potongan biaya hanya
                                ditampilkan untuk akun Owner.
                            </p>
                        )}
                    </SectionCard>

                    <div className="space-y-3.5">
                        <SectionCard title="Pengiriman">
                            <dl className="space-y-3 text-xs">
                                <div>
                                    <dt className="text-text-muted">
                                        Nama Pembeli
                                    </dt>
                                    <dd className="font-semibold text-text-primary">
                                        {order.buyer_name}
                                    </dd>
                                </div>
                                {order.customer && (
                                    <div>
                                        <dt className="text-text-muted">
                                            Profil Pelanggan
                                        </dt>
                                        <dd>
                                            <Link
                                                href={`/customers/${order.customer.id}`}
                                                className="font-semibold text-navy hover:underline"
                                            >
                                                Buka riwayat{" "}
                                                {order.customer.name} →
                                            </Link>
                                        </dd>
                                    </div>
                                )}
                                <div>
                                    <dt className="text-text-muted">
                                        Kontak dan Kota
                                    </dt>
                                    <dd className="font-medium text-text-primary">
                                        {order.buyer_phone || "—"} ·{" "}
                                        {order.shipping_city || "—"}
                                    </dd>
                                </div>
                                <div>
                                    <dt className="text-text-muted">
                                        Ekspedisi dan Nomor Resi
                                    </dt>
                                    <dd className="font-mono text-text-primary">
                                        {order.shipping_provider || "—"}{" "}
                                        {order.shipping_service
                                            ? `(${order.shipping_service})`
                                            : ""}{" "}
                                        —{" "}
                                        {order.airwaybill_number ||
                                            "Belum ada resi"}
                                    </dd>
                                </div>
                                <div>
                                    <dt className="text-text-muted">
                                        Waktu Pesanan Masuk
                                    </dt>
                                    <dd>{formatDateTime(order.ordered_at)}</dd>
                                </div>
                            </dl>
                        </SectionCard>

                        {canViewReports && order.raw_payload !== null && (
                            <SectionCard
                                title="Catatan Data Teknis Toko"
                                subtitle="Data mentah yang dikirim dari sistem toko asal"
                            >
                                <pre className="max-h-56 overflow-auto rounded-xl bg-surface-muted p-3 font-mono text-[11px] text-text-muted">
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
            className={`flex justify-between ${bold ? "font-semibold text-text-primary" : "text-text-muted"}`}
        >
            <span>{label}</span>
            <span>{value}</span>
        </div>
    );
}
