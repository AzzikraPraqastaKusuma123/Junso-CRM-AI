import { Head, Link, router, usePage } from '@inertiajs/react';
import { FileText } from 'lucide-react';
import { useState } from 'react';
import { cancel } from '@/actions/App/Http/Controllers/Account/OrderController';
import { confirmation } from '@/actions/App/Http/Controllers/Shop/CheckoutController';
import OrderStatusBadge from '@/components/store/order-status-badge';
import PriceTag from '@/components/store/price-tag';
import { StoreButtonLink } from '@/components/store/store-button';
import { formatRupiah } from '@/lib/format';
import { orders } from '@/routes/account';
import type { AccountOrderDetailProps } from '@/types/account';

const container = 'mx-auto w-full max-w-4xl px-4 md:px-6';

function formatDate(value: string | null): string {
    return value
        ? new Date(value).toLocaleString('id-ID', {
              dateStyle: 'medium',
              timeStyle: 'short',
          })
        : '—';
}

export default function AccountOrderDetail() {
    const { order, tracking } = usePage<AccountOrderDetailProps>().props;
    const proofUrl = order.proof_url;
    const [lightbox, setLightbox] = useState<string | null>(null);

    const handleCancel = () => {
        if (
            window.confirm(
                'Batalkan pesanan ini? Stok produk akan dikembalikan dan tindakan ini tidak bisa dibatalkan.',
            )
        ) {
            router.post(cancel(order.id).url, {}, { preserveScroll: true });
        }
    };

    const timeline = [
        { label: 'Pesanan dibuat', at: order.created_at },
        { label: 'Dikirim', at: order.shipped_at },
        { label: 'Selesai', at: order.completed_at },
        { label: 'Dibatalkan', at: order.cancelled_at },
    ].filter((step) => step.at !== null);

    return (
        <>
            <Head title={`Pesanan ${order.order_number}`} />

            <section className={`${container} py-12 md:py-16`}>
                <Link
                    href={orders().url}
                    className="text-[12px] font-medium tracking-[0.14em] text-text-muted uppercase hover:text-navy"
                >
                    ← Pesanan Saya
                </Link>

                <div className="mt-4 flex flex-wrap items-center justify-between gap-3">
                    <h1 className="font-display text-3xl font-medium text-navy">
                        {order.order_number}
                    </h1>
                    <OrderStatusBadge
                        status={order.status}
                        label={order.status_label}
                    />
                </div>

                {/* CTA bayar */}
                {order.can_pay && (
                    <div className="mt-6 flex flex-wrap items-center justify-between gap-3 border border-navy bg-navy/5 px-5 py-4">
                        <p className="text-sm text-navy">
                            Pesanan ini menunggu pembayaran. Selesaikan
                            pembayaran dan unggah bukti.
                        </p>
                        <div className="flex flex-wrap items-center gap-3">
                            <StoreButtonLink href={confirmation(order.id).url}>
                                Bayar Sekarang
                            </StoreButtonLink>
                            {order.can_cancel && (
                                <button
                                    type="button"
                                    onClick={handleCancel}
                                    className="text-sm font-medium text-red-600 underline-offset-4 hover:underline"
                                >
                                    Batalkan Pesanan
                                </button>
                            )}
                        </div>
                    </div>
                )}

                {order.status === 'menunggu_verifikasi' && (
                    <p className="mt-6 border border-border-subtle bg-surface-muted px-5 py-4 text-sm text-text-muted">
                        Bukti pembayaran Anda sedang diverifikasi admin.
                    </p>
                )}

                {/* Foto bukti pembayaran yang sudah diunggah pelanggan */}
                {proofUrl && (
                    <div className="mt-6 border border-border-subtle p-5">
                        <div className="flex items-center justify-between gap-3">
                            <p className="text-[12px] font-medium tracking-[0.18em] text-navy uppercase">
                                Bukti Pembayaran
                            </p>
                            {order.proof_status_label && (
                                <span className="text-xs text-text-muted">
                                    {order.proof_status_label}
                                </span>
                            )}
                        </div>

                        {order.proof_is_image ? (
                            <>
                                <button
                                    type="button"
                                    onClick={() => setLightbox(proofUrl)}
                                    className="mt-3 block"
                                >
                                    <img
                                        src={proofUrl}
                                        alt="Bukti pembayaran"
                                        className="max-h-64 w-auto rounded border border-border-subtle transition hover:opacity-90"
                                    />
                                </button>
                                <p className="mt-2 text-xs text-text-muted">
                                    Klik gambar untuk memperbesar.
                                </p>
                            </>
                        ) : (
                            <a
                                href={proofUrl}
                                target="_blank"
                                rel="noreferrer"
                                className="mt-3 inline-flex items-center gap-2 border border-border-subtle px-3 py-2 text-sm text-navy hover:bg-surface-muted"
                            >
                                <FileText className="size-4" />
                                {order.proof_original_name ??
                                    'Lihat bukti pembayaran'}
                            </a>
                        )}
                    </div>
                )}

                {order.cancel_reason && (
                    <p className="mt-6 border border-border-subtle px-5 py-4 text-sm text-red-600">
                        Dibatalkan: {order.cancel_reason}
                    </p>
                )}

                <div className="mt-8 grid gap-8 lg:grid-cols-3">
                    <div className="space-y-8 lg:col-span-2">
                        {/* Item */}
                        <div>
                            <p className="text-[12px] font-medium tracking-[0.18em] text-navy uppercase">
                                Item
                            </p>
                            <div className="mt-3 divide-y divide-border-subtle border-y border-border-subtle">
                                {order.items.map((item, index) => (
                                    <div
                                        key={index}
                                        className="flex justify-between gap-3 py-3 text-sm"
                                    >
                                        <span className="text-text-primary">
                                            {item.product_name}
                                            <span className="text-text-muted">
                                                {' '}
                                                × {item.qty}
                                            </span>
                                        </span>
                                        <span className="text-text-primary">
                                            {formatRupiah(item.line_total)}
                                        </span>
                                    </div>
                                ))}
                            </div>
                            <div className="mt-4 space-y-1 text-sm">
                                <Row
                                    label="Subtotal"
                                    value={formatRupiah(order.subtotal)}
                                />
                                {order.member_discount > 0 && (
                                    <Row
                                        label="Diskon Member"
                                        value={`− ${formatRupiah(order.member_discount)}`}
                                    />
                                )}
                                {order.voucher_discount > 0 && (
                                    <Row
                                        label={`Voucher ${order.voucher_code}`}
                                        value={`− ${formatRupiah(order.voucher_discount)}`}
                                    />
                                )}
                                <Row
                                    label="Ongkos Kirim"
                                    value={
                                        order.is_first_order_free_shipping
                                            ? 'Gratis'
                                            : formatRupiah(order.shipping_cost)
                                    }
                                />
                                <div className="flex justify-between border-t border-border-subtle pt-2">
                                    <span className="text-[12px] font-medium tracking-[0.14em] text-navy uppercase">
                                        Total
                                    </span>
                                    <PriceTag price={order.total} />
                                </div>
                            </div>
                        </div>

                        {/* Tracking */}
                        {order.airwaybill_number && (
                            <div>
                                <p className="text-[12px] font-medium tracking-[0.18em] text-navy uppercase">
                                    Lacak Pengiriman
                                </p>
                                <p className="mt-2 text-sm text-text-muted">
                                    No. Resi:{' '}
                                    <span className="font-medium text-text-primary">
                                        {order.airwaybill_number}
                                    </span>{' '}
                                    ({order.shipping_service})
                                </p>
                                {tracking.length > 0 ? (
                                    <ul className="mt-3 space-y-3 border-l border-border-subtle pl-4">
                                        {tracking.map((event, index) => (
                                            <li key={index} className="text-sm">
                                                <p className="font-medium text-text-primary">
                                                    {event.status}
                                                </p>
                                                {event.description && (
                                                    <p className="text-text-muted">
                                                        {event.description}
                                                    </p>
                                                )}
                                                <p className="text-xs text-text-muted">
                                                    {formatDate(
                                                        event.timestamp,
                                                    )}
                                                </p>
                                            </li>
                                        ))}
                                    </ul>
                                ) : (
                                    <p className="mt-3 text-sm text-text-muted">
                                        Informasi pelacakan belum tersedia.
                                    </p>
                                )}
                            </div>
                        )}
                    </div>

                    {/* Alamat + riwayat status */}
                    <div className="space-y-8">
                        <div>
                            <p className="text-[12px] font-medium tracking-[0.18em] text-navy uppercase">
                                Alamat Pengiriman
                            </p>
                            <div className="mt-3 text-sm text-text-muted">
                                <p className="text-text-primary">
                                    {order.shipping_address.recipient_name}
                                </p>
                                <p>{order.shipping_address.phone}</p>
                                <p className="mt-1">
                                    {order.shipping_address.address_line},{' '}
                                    {order.shipping_address.district},{' '}
                                    {order.shipping_address.city},{' '}
                                    {order.shipping_address.province}{' '}
                                    {order.shipping_address.postal_code}
                                </p>
                            </div>
                        </div>

                        <div>
                            <p className="text-[12px] font-medium tracking-[0.18em] text-navy uppercase">
                                Riwayat
                            </p>
                            <ul className="mt-3 space-y-2 text-sm">
                                {timeline.map((step) => (
                                    <li
                                        key={step.label}
                                        className="flex justify-between gap-3"
                                    >
                                        <span className="text-text-primary">
                                            {step.label}
                                        </span>
                                        <span className="text-text-muted">
                                            {formatDate(step.at)}
                                        </span>
                                    </li>
                                ))}
                            </ul>
                        </div>
                    </div>
                </div>
            </section>

            {/* Lightbox bukti pembayaran — klik di mana saja untuk menutup */}
            {lightbox && (
                <div
                    role="dialog"
                    aria-modal="true"
                    onClick={() => setLightbox(null)}
                    className="fixed inset-0 z-50 flex items-center justify-center bg-black/80 p-4"
                >
                    <button
                        type="button"
                        onClick={() => setLightbox(null)}
                        aria-label="Tutup"
                        className="absolute top-4 right-4 text-3xl leading-none text-white/80 hover:text-white"
                    >
                        ×
                    </button>
                    <img
                        src={lightbox}
                        alt="Bukti pembayaran"
                        onClick={(e) => e.stopPropagation()}
                        className="max-h-[90vh] max-w-[90vw] object-contain shadow-2xl"
                    />
                </div>
            )}
        </>
    );
}

function Row({ label, value }: { label: string; value: string }) {
    return (
        <div className="flex justify-between">
            <span className="text-text-muted">{label}</span>
            <span className="text-text-primary">{value}</span>
        </div>
    );
}
