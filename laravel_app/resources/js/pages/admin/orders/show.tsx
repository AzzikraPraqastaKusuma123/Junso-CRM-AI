import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { useState } from 'react';
import {
    acceptPayment,
    cancel as cancelOrder,
    complete,
    label as shippingLabel,
    rejectPayment,
    ship,
} from '@/actions/App/Http/Controllers/Admin/OrderController';
import { OrderStatusStepper } from '@/components/order-status-stepper';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { formatRupiah } from '@/lib/format';
import { dashboard } from '@/routes/admin';
import { index as ordersRoute } from '@/routes/admin/orders';
import type { AdminOrderShowProps, SharedFlash } from '@/types/admin';

function formatDate(value: string | null): string {
    if (!value) {
        return '—';
    }

    return new Date(value).toLocaleString('id-ID', {
        dateStyle: 'medium',
        timeStyle: 'short',
    });
}

export default function AdminOrderShow() {
    const { order, tracking, flash } = usePage<
        AdminOrderShowProps & SharedFlash
    >().props;
    const [showReject, setShowReject] = useState(false);
    const [showCancel, setShowCancel] = useState(false);
    const [lightbox, setLightbox] = useState<string | null>(null);
    const rejectForm = useForm({ reason: '' });
    const cancelForm = useForm({ reason: '' });

    // Batal hanya sebelum paket berangkat; pesanan "dikirim" dibatalkan lewat
    // dashboard Biteship (booking kurir di luar kendali panel).
    const cancellable = [
        'menunggu_pembayaran',
        'menunggu_verifikasi',
        'diproses',
    ].includes(order.status);

    const submitCancel = (event: React.FormEvent) => {
        event.preventDefault();
        cancelForm.post(cancelOrder(order.id).url, {
            preserveScroll: true,
            onSuccess: () => {
                cancelForm.reset();
                setShowCancel(false);
            },
        });
    };

    // URL aksi yang sedang diproses — tombol aksi dikunci selama request agar
    // tidak terkirim ganda (mis. "Buat Resi" diklik berulang membuat reference
    // Biteship terbakar; panggilan ke API kurir juga bisa makan belasan detik).
    const [busyUrl, setBusyUrl] = useState<string | null>(null);
    const busy = busyUrl !== null;

    const post = (url: string) =>
        router.post(
            url,
            {},
            {
                preserveScroll: true,
                onStart: () => setBusyUrl(url),
                onFinish: () => setBusyUrl(null),
            },
        );

    const submitReject = (event: React.FormEvent) => {
        event.preventDefault();
        rejectForm.post(rejectPayment(order.id).url, {
            preserveScroll: true,
            onSuccess: () => {
                rejectForm.reset();
                setShowReject(false);
            },
        });
    };

    const totals = [
        { label: 'Subtotal', value: formatRupiah(order.subtotal) },
        ...(order.member_discount > 0
            ? [
                  {
                      label: 'Diskon Member',
                      value: `− ${formatRupiah(order.member_discount)}`,
                  },
              ]
            : []),
        ...(order.voucher_discount > 0
            ? [
                  {
                      label: `Voucher ${order.voucher_code}`,
                      value: `− ${formatRupiah(order.voucher_discount)}`,
                  },
              ]
            : []),
        {
            label: 'Ongkos Kirim',
            value: order.is_first_order_free_shipping
                ? 'Gratis'
                : formatRupiah(order.shipping_cost),
        },
    ];

    return (
        <>
            <Head title={`Pesanan ${order.order_number}`} />

            <div className="flex flex-1 flex-col gap-6 p-4 md:p-6">
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <div>
                        <Link
                            href={ordersRoute().url}
                            className="text-[11px] font-medium tracking-[0.12em] text-text-muted uppercase hover:text-navy"
                        >
                            ← Semua Pesanan
                        </Link>
                        <h1 className="mt-1 font-display text-2xl font-medium text-navy">
                            {order.order_number}
                        </h1>
                        <p className="mt-1 text-sm text-text-muted">
                            {order.status_label} · dibuat{' '}
                            {formatDate(order.created_at)}
                        </p>
                    </div>
                </div>

                {flash?.success && (
                    <p className="border border-navy bg-navy/5 px-4 py-2 text-sm text-navy">
                        {flash.success}
                    </p>
                )}
                {flash?.error && (
                    <p className="border border-red-200 bg-red-50 px-4 py-2 text-sm text-red-700">
                        {flash.error}
                    </p>
                )}

                <section className="rounded-xl border border-border-subtle bg-surface p-5">
                    <OrderStatusStepper
                        status={order.status}
                        cancelReason={order.cancel_reason}
                    />
                </section>

                <div className="grid gap-6 lg:grid-cols-3">
                    {/* Kiri: item + bukti */}
                    <div className="space-y-6 lg:col-span-2">
                        <section className="rounded-xl border border-border-subtle bg-surface p-5">
                            <p className="text-[11px] font-medium tracking-[0.14em] text-text-muted uppercase">
                                Item Pesanan
                            </p>
                            <table className="mt-4 w-full text-left text-sm">
                                <tbody className="divide-y divide-border-subtle">
                                    {order.items.map((item, index) => (
                                        <tr key={index}>
                                            <td className="py-3">
                                                <span className="text-text-primary">
                                                    {item.product_name}
                                                </span>
                                                <span className="block text-xs text-text-muted">
                                                    {item.sku} · {item.qty} ×{' '}
                                                    {formatRupiah(item.price)}
                                                </span>
                                            </td>
                                            <td className="py-3 text-right text-text-primary">
                                                {formatRupiah(item.line_total)}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                            <div className="mt-4 space-y-1 border-t border-border-subtle pt-4 text-sm">
                                {totals.map((row) => (
                                    <div
                                        key={row.label}
                                        className="flex justify-between"
                                    >
                                        <span className="text-text-muted">
                                            {row.label}
                                        </span>
                                        <span className="text-text-primary">
                                            {row.value}
                                        </span>
                                    </div>
                                ))}
                                <div className="flex justify-between border-t border-border-subtle pt-2 font-medium">
                                    <span className="text-navy">Total</span>
                                    <span className="text-navy">
                                        {formatRupiah(order.total)}
                                    </span>
                                </div>
                            </div>
                        </section>

                        <section className="rounded-xl border border-border-subtle bg-surface p-5">
                            <p className="text-[11px] font-medium tracking-[0.14em] text-text-muted uppercase">
                                Bukti Pembayaran
                            </p>
                            {order.payment_proofs.length === 0 ? (
                                <p className="mt-4 text-sm text-text-muted">
                                    Pelanggan belum mengunggah bukti.
                                </p>
                            ) : (
                                <ul className="mt-4 space-y-3">
                                    {order.payment_proofs.map((p) => (
                                        <li
                                            key={p.id}
                                            className="flex flex-wrap items-start gap-4 border border-border-subtle px-4 py-3 text-sm"
                                        >
                                            {p.is_image ? (
                                                <button
                                                    type="button"
                                                    onClick={() =>
                                                        setLightbox(p.url)
                                                    }
                                                    className="group relative h-24 w-24 shrink-0 overflow-hidden border border-border-subtle bg-surface-muted"
                                                    title="Klik untuk perbesar"
                                                >
                                                    <img
                                                        src={p.url}
                                                        alt={
                                                            p.original_name ??
                                                            'Bukti pembayaran'
                                                        }
                                                        className="h-full w-full object-cover transition group-hover:scale-105"
                                                    />
                                                    <span className="absolute inset-0 flex items-center justify-center bg-navy/0 text-[10px] font-medium tracking-wide text-white opacity-0 transition group-hover:bg-navy/50 group-hover:opacity-100">
                                                        Perbesar
                                                    </span>
                                                </button>
                                            ) : (
                                                <a
                                                    href={p.url}
                                                    target="_blank"
                                                    rel="noreferrer"
                                                    className="flex h-24 w-24 shrink-0 items-center justify-center border border-border-subtle bg-surface-muted text-[11px] font-medium text-navy uppercase"
                                                    title="Buka berkas"
                                                >
                                                    Buka PDF
                                                </a>
                                            )}

                                            <div className="min-w-0 flex-1">
                                                <a
                                                    href={p.url}
                                                    target="_blank"
                                                    rel="noreferrer"
                                                    className="font-medium break-all text-navy hover:underline"
                                                >
                                                    {p.original_name ??
                                                        'Lihat bukti'}
                                                </a>
                                                <span className="block text-xs text-text-muted">
                                                    {p.status_label} ·{' '}
                                                    {formatDate(p.uploaded_at)}
                                                </span>
                                                {p.rejection_reason && (
                                                    <span className="block text-xs text-red-600">
                                                        Alasan tolak:{' '}
                                                        {p.rejection_reason}
                                                    </span>
                                                )}
                                            </div>
                                        </li>
                                    ))}
                                </ul>
                            )}

                            {/* Aksi verifikasi saat menunggu_verifikasi */}
                            {order.status === 'menunggu_verifikasi' && (
                                <div className="mt-5 border-t border-border-subtle pt-5">
                                    {!showReject ? (
                                        <div className="flex gap-3">
                                            <Button
                                                onClick={() =>
                                                    post(
                                                        acceptPayment(order.id)
                                                            .url,
                                                    )
                                                }
                                                disabled={busy}
                                            >
                                                {busyUrl ===
                                                    acceptPayment(order.id)
                                                        .url && <Spinner />}
                                                Terima Pembayaran
                                            </Button>
                                            <Button
                                                variant="outline"
                                                onClick={() =>
                                                    setShowReject(true)
                                                }
                                            >
                                                Tolak
                                            </Button>
                                        </div>
                                    ) : (
                                        <form
                                            onSubmit={submitReject}
                                            className="space-y-3"
                                        >
                                            <textarea
                                                value={rejectForm.data.reason}
                                                onChange={(event) =>
                                                    rejectForm.setData(
                                                        'reason',
                                                        event.target.value,
                                                    )
                                                }
                                                placeholder="Alasan penolakan (mis. nominal tidak sesuai)"
                                                rows={2}
                                                className="w-full border border-border-subtle bg-surface px-3 py-2 text-sm outline-none focus:border-navy"
                                            />
                                            {rejectForm.errors.reason && (
                                                <p className="text-sm text-red-600">
                                                    {rejectForm.errors.reason}
                                                </p>
                                            )}
                                            <div className="flex gap-3">
                                                <Button
                                                    type="submit"
                                                    variant="destructive"
                                                    disabled={
                                                        rejectForm.processing
                                                    }
                                                >
                                                    Konfirmasi Tolak
                                                </Button>
                                                <Button
                                                    type="button"
                                                    variant="ghost"
                                                    onClick={() =>
                                                        setShowReject(false)
                                                    }
                                                >
                                                    Batal
                                                </Button>
                                            </div>
                                        </form>
                                    )}
                                </div>
                            )}

                            {/* Aksi pengiriman */}
                            {order.status === 'diproses' && (
                                <div className="mt-5 border-t border-border-subtle pt-5">
                                    <Button
                                        onClick={() => post(ship(order.id).url)}
                                        disabled={busy}
                                    >
                                        {busyUrl === ship(order.id).url ? (
                                            <>
                                                <Spinner />
                                                Membuat Resi…
                                            </>
                                        ) : (
                                            'Buat Resi'
                                        )}
                                    </Button>
                                    {busyUrl === ship(order.id).url && (
                                        <p className="mt-2 text-xs text-text-muted">
                                            Menghubungi kurir, bisa memakan
                                            beberapa detik. Jangan tutup
                                            halaman.
                                        </p>
                                    )}
                                </div>
                            )}

                            {order.status === 'dikirim' && (
                                <div className="mt-5 border-t border-border-subtle pt-5">
                                    {order.airwaybill_number && (
                                        <p className="mb-3 text-sm text-text-muted">
                                            Nomor resi:{' '}
                                            <span className="font-medium text-text-primary">
                                                {order.airwaybill_number}
                                            </span>
                                        </p>
                                    )}
                                    <div className="flex flex-wrap gap-3">
                                        <Button
                                            onClick={() =>
                                                post(complete(order.id).url)
                                            }
                                            disabled={busy}
                                        >
                                            {busyUrl ===
                                                complete(order.id).url && (
                                                <Spinner />
                                            )}
                                            Tandai Selesai
                                        </Button>
                                        <Button variant="outline" asChild>
                                            <a
                                                href={
                                                    shippingLabel(order.id).url
                                                }
                                                target="_blank"
                                                rel="noreferrer"
                                            >
                                                Print Resi
                                            </a>
                                        </Button>
                                    </div>
                                </div>
                            )}

                            {order.status === 'selesai' &&
                                order.airwaybill_number && (
                                    <div className="mt-5 border-t border-border-subtle pt-5">
                                        <p className="mb-3 text-sm text-text-muted">
                                            Nomor resi:{' '}
                                            <span className="font-medium text-text-primary">
                                                {order.airwaybill_number}
                                            </span>
                                        </p>
                                        <Button variant="outline" asChild>
                                            <a
                                                href={
                                                    shippingLabel(order.id).url
                                                }
                                                target="_blank"
                                                rel="noreferrer"
                                            >
                                                Print Resi
                                            </a>
                                        </Button>
                                    </div>
                                )}

                            {/* Pembatalan — merusak alur, sengaja dipisah di bawah */}
                            {cancellable && (
                                <div className="mt-5 border-t border-border-subtle pt-5">
                                    {!showCancel ? (
                                        <button
                                            type="button"
                                            onClick={() => setShowCancel(true)}
                                            className="text-xs font-medium tracking-[0.1em] text-red-600 uppercase hover:underline"
                                        >
                                            Batalkan Pesanan
                                        </button>
                                    ) : (
                                        <form
                                            onSubmit={submitCancel}
                                            className="space-y-3"
                                        >
                                            <p className="text-sm text-text-muted">
                                                Stok produk akan dikembalikan.
                                                {order.status === 'diproses' &&
                                                    ' Pembayaran sudah diterima, pengembalian dana diurus manual di luar sistem.'}
                                            </p>
                                            <textarea
                                                value={cancelForm.data.reason}
                                                onChange={(event) =>
                                                    cancelForm.setData(
                                                        'reason',
                                                        event.target.value,
                                                    )
                                                }
                                                placeholder="Alasan pembatalan (opsional, terlihat oleh pelanggan)"
                                                rows={2}
                                                className="w-full border border-border-subtle bg-surface px-3 py-2 text-sm outline-none focus:border-navy"
                                            />
                                            <div className="flex gap-3">
                                                <Button
                                                    type="submit"
                                                    variant="destructive"
                                                    disabled={
                                                        cancelForm.processing
                                                    }
                                                >
                                                    {cancelForm.processing && (
                                                        <Spinner />
                                                    )}
                                                    Konfirmasi Batalkan
                                                </Button>
                                                <Button
                                                    type="button"
                                                    variant="ghost"
                                                    onClick={() =>
                                                        setShowCancel(false)
                                                    }
                                                >
                                                    Urungkan
                                                </Button>
                                            </div>
                                        </form>
                                    )}
                                </div>
                            )}
                        </section>
                    </div>

                    {/* Kanan: pelanggan + pengiriman */}
                    <div className="space-y-6">
                        <section className="rounded-xl border border-border-subtle bg-surface p-5 text-sm">
                            <p className="text-[11px] font-medium tracking-[0.14em] text-text-muted uppercase">
                                Pelanggan
                            </p>
                            <p className="mt-3 text-text-primary">
                                {order.customer.name}
                            </p>
                            <p className="text-text-muted">
                                {order.customer.email}
                            </p>
                        </section>

                        <section className="rounded-xl border border-border-subtle bg-surface p-5 text-sm">
                            <p className="text-[11px] font-medium tracking-[0.14em] text-text-muted uppercase">
                                Alamat Pengiriman
                            </p>
                            <p className="mt-3 text-text-primary">
                                {order.shipping_address.recipient_name}
                            </p>
                            <p className="text-text-muted">
                                {order.shipping_address.phone}
                            </p>
                            <p className="mt-1 text-text-muted">
                                {order.shipping_address.address_line},{' '}
                                {order.shipping_address.district},{' '}
                                {order.shipping_address.city},{' '}
                                {order.shipping_address.province}{' '}
                                {order.shipping_address.postal_code}
                            </p>
                            <p className="mt-3 text-text-muted">
                                Layanan:{' '}
                                <span className="text-text-primary">
                                    {order.shipping_service ?? '—'}
                                </span>
                            </p>
                            {order.shipping_status && (
                                <p className="mt-1 text-text-muted">
                                    Status kurir:{' '}
                                    <span className="text-text-primary uppercase">
                                        {order.shipping_status}
                                    </span>
                                    {order.shipping_status_updated_at && (
                                        <span className="text-text-muted">
                                            {' '}
                                            (
                                            {formatDate(
                                                order.shipping_status_updated_at,
                                            )}
                                            )
                                        </span>
                                    )}
                                </p>
                            )}
                        </section>

                        {/* Pelacakan kurir — timeline sama seperti sisi pelanggan */}
                        {order.airwaybill_number && (
                            <section className="rounded-xl border border-border-subtle bg-surface p-5 text-sm">
                                <p className="text-[11px] font-medium tracking-[0.14em] text-text-muted uppercase">
                                    Lacak Pengiriman
                                </p>
                                <p className="mt-3 text-text-muted">
                                    No. Resi:{' '}
                                    <span className="font-medium text-text-primary">
                                        {order.airwaybill_number}
                                    </span>
                                </p>
                                {tracking.length > 0 ? (
                                    <ul className="mt-3 space-y-3 border-l border-border-subtle pl-4">
                                        {tracking.map((event, index) => (
                                            <li key={index}>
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
                                    <p className="mt-3 text-text-muted">
                                        Informasi pelacakan belum tersedia.
                                    </p>
                                )}
                            </section>
                        )}
                    </div>
                </div>
            </div>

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

AdminOrderShow.layout = {
    breadcrumbs: [
        { title: 'Dashboard', href: dashboard() },
        { title: 'Pesanan', href: ordersRoute() },
    ],
};
