import { Head, Link, router, useForm, usePage } from "@inertiajs/react";
import {
    ExternalLink,
    Loader2,
    MessageSquare,
    Pencil,
    Plus,
    Trash2,
    Truck,
    X,
} from "lucide-react";
import { useEffect, useState } from "react";
import { useAccess } from "@/components/activity-feed";
import { PageHeader, SectionCard } from "@/components/ui";
import { useModalBehavior } from "@/hooks/use-modal-behavior";
import {
    channelBadgeClass,
    formatDateTime,
    formatRupiah,
    statusBadgeClass,
} from "@/lib/format";
import { csrfHeaders } from "@/lib/instant-chat";
import type { SharedProps } from "@/types";

type OrderDetailProps = SharedProps & {
    order: {
        id: number;
        external_order_id: string;
        order_number: string;
        channel_code: string | null;
        channel_name: string | null;
        can_edit?: boolean;
        event_name?: string | null;
        payment_method?: string | null;
        notes?: string | null;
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
        tiktok_buyer_user_id?: string | null;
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
            master_sku_id?: number | null;
            sku: string;
            product_name: string;
            variant_name: string | null;
            qty: number;
            unit_price: number | null;
            item_discount?: number | null;
            line_total: number | null;
        }>;
        raw_payload: unknown;
    };
    sellableSkus?: Array<{
        id: number;
        sku: string;
        accurate_code?: string | null;
        name: string;
        price: number;
        stock_on_hand: number;
    }>;
};

export default function OrderShow() {
    const {
        auth,
        order,
        sellableSkus = [],
    } = usePage<OrderDetailProps>().props;
    const canViewReports = Boolean(auth.user?.can_view_reports);
    const { can, guard } = useAccess();
    const [shipping, setShipping] = useState(false);
    const [showEditModal, setShowEditModal] = useState(false);
    const [startingChat, setStartingChat] = useState(false);
    const [trackingOpen, setTrackingOpen] = useState(false);
    const [trackingLoading, setTrackingLoading] = useState(false);
    const [trackingEvents, setTrackingEvents] = useState<
        Array<{ timestamp: string | null; description: string; status: string }>
    >([]);
    const [trackingMsg, setTrackingMsg] = useState<string | null>(null);

    const handleStartTikTokChat = async () => {
        if (startingChat) return;
        setStartingChat(true);
        try {
            const res = await fetch("/cs/tiktok/conversations/start", {
                method: "POST",
                credentials: "same-origin",
                headers: {
                    "Content-Type": "application/json",
                    Accept: "application/json",
                    ...csrfHeaders(),
                },
                body: JSON.stringify({
                    order_id: order.id,
                    buyer_user_id: order.tiktok_buyer_user_id ?? undefined,
                }),
            });
            const data = (await res.json().catch(() => ({}))) as {
                ok?: boolean;
                conversation_id?: string | number;
            };
            if (res.ok && data.ok && data.conversation_id) {
                router.visit(
                    `/web-chat?channel=tiktok&conversation=${encodeURIComponent(String(data.conversation_id))}`,
                );
                return;
            }
            router.visit(
                `/web-chat?channel=tiktok&buyer=${encodeURIComponent(order.buyer_name || "")}`,
            );
        } catch {
            router.visit(
                `/web-chat?channel=tiktok&buyer=${encodeURIComponent(order.buyer_name || "")}`,
            );
        } finally {
            setStartingChat(false);
        }
    };

    const handleLoadTikTokTracking = async () => {
        setTrackingOpen(true);
        setTrackingLoading(true);
        setTrackingMsg(null);
        try {
            const res = await fetch(`/cs/tiktok/orders/${order.id}/tracking`, {
                headers: { Accept: "application/json" },
                credentials: "same-origin",
            });
            const data = (await res.json().catch(() => ({}))) as {
                tracking?: typeof trackingEvents;
                message?: string;
            };
            if (!res.ok) {
                setTrackingEvents([]);
                setTrackingMsg(
                    String(
                        data.message ||
                            `Gagal memuat pelacakan paket (HTTP ${res.status}).`,
                    ),
                );
                return;
            }
            setTrackingEvents(Array.isArray(data.tracking) ? data.tracking : []);
            setTrackingMsg(String(data.message || ""));
        } catch {
            setTrackingMsg("Gagal mengambil pelacakan paket dari TikTok Shop.");
        } finally {
            setTrackingLoading(false);
        }
    };

    useEffect(() => {
        if (typeof window === "undefined" || !order.can_edit) return;
        if (new URLSearchParams(window.location.search).get("edit") === "1") {
            guard("orders.manage", () => setShowEditModal(true));
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    const handleShip = () => {
        guard("orders.manage", () => {
            router.post(
                `/orders/${order.id}/ship`,
                {},
                {
                    preserveScroll: true,
                    onStart: () => setShipping(true),
                    onFinish: () => setShipping(false),
                },
            );
        });
    };

    return (
        <>
            <Head title={`Pesanan ${order.order_number}`} />

            <div className="space-y-4 sm:space-y-6">
                <PageHeader
                    backHref="/orders"
                    backLabel="Daftar Pesanan"
                    title={`Pesanan ${order.order_number}`}
                    description={`${order.channel_name || "Toko"} · ${formatDateTime(order.ordered_at)}`}
                    actions={
                        <>
                            <span
                                className={`inline-flex h-9 items-center rounded-lg border px-2.5 text-[12px] font-medium ${channelBadgeClass(order.channel_code)}`}
                            >
                                {order.channel_name}
                            </span>
                            <span
                                className={`inline-flex h-9 items-center rounded-lg border px-2.5 text-[12px] font-medium ${statusBadgeClass(order.status_unified)}`}
                            >
                                {order.status_label}
                            </span>
                            {order.can_edit && (
                                <button
                                    type="button"
                                    title={
                                        can("orders.manage")
                                            ? undefined
                                            : "Perlu izin Proses pesanan. Klik untuk minta akses."
                                    }
                                    onClick={() =>
                                        guard("orders.manage", () =>
                                            setShowEditModal(true),
                                        )
                                    }
                                    className="inline-flex h-11 items-center justify-center gap-1.5 rounded-lg border border-border-subtle bg-surface px-3.5 text-[13.5px] font-medium text-text-primary transition-colors duration-150 hover:border-navy/40 hover:bg-surface-muted sm:h-9"
                                >
                                    <Pencil className="h-4 w-4" />
                                    Edit Data
                                </button>
                            )}
                            {order.channel_code === "tiktok" && (
                                <button
                                    type="button"
                                    disabled={startingChat}
                                    onClick={() => void handleStartTikTokChat()}
                                    className="inline-flex h-11 items-center justify-center gap-1.5 rounded-lg border border-indigo-200 bg-indigo-50/70 px-3.5 text-[13.5px] font-medium text-navy transition-colors hover:bg-navy hover:text-white disabled:opacity-60 sm:h-9 sm:text-[13px]"
                                >
                                    {startingChat ? (
                                        <Loader2 className="h-4 w-4 animate-spin" />
                                    ) : (
                                        <MessageSquare className="h-4 w-4" />
                                    )}
                                    Chat Pembeli TikTok
                                </button>
                            )}
                            {order.status_unified === "ready_to_ship" && (
                                <button
                                    type="button"
                                    disabled={shipping}
                                    onClick={handleShip}
                                    className="inline-flex h-11 items-center justify-center gap-1.5 rounded-lg bg-navy px-3.5 text-[13.5px] font-medium text-white transition-colors duration-150 hover:bg-navy-hover disabled:opacity-60 sm:h-9"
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
                                        className="inline-flex h-11 items-center justify-center gap-1.5 rounded-lg border border-indigo-200 bg-indigo-50 px-3.5 text-[13.5px] font-medium text-navy hover:bg-navy hover:text-white sm:h-9 sm:text-[13px]"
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
                        <div className="divide-y divide-border-subtle md:hidden">
                            {order.items.map((item) => (
                                <div
                                    key={item.id}
                                    className="py-3 text-[14px] first:pt-0 last:pb-0"
                                >
                                    <div className="flex items-start justify-between gap-2.5">
                                        <div className="min-w-0">
                                            <p className="font-mono text-[12px] font-semibold text-navy">
                                                {item.sku}
                                            </p>
                                            <p className="mt-0.5 break-words font-semibold text-text-primary">
                                                {item.product_name}
                                                {item.variant_name && (
                                                    <span className="ml-1 font-normal text-text-muted">
                                                        ({item.variant_name})
                                                    </span>
                                                )}
                                            </p>
                                        </div>
                                        <span className="tabular-nums shrink-0 rounded-md border border-border-subtle bg-surface-muted/60 px-2.5 py-0.5 text-[13px] font-semibold text-text-primary">
                                            {item.qty} pcs
                                        </span>
                                    </div>
                                    {canViewReports &&
                                        item.line_total !== null && (
                                            <div className="mt-2 flex items-center justify-between text-[13px] tabular-nums text-text-muted">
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
                            <dl className="space-y-3 text-[14px] sm:text-xs">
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
                                    <dd className="break-all font-mono text-text-primary">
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
                            {order.channel_code === "tiktok" && (
                                <div className="mt-4 border-t border-border-subtle pt-3.5">
                                    <button
                                        type="button"
                                        disabled={trackingLoading}
                                        onClick={() =>
                                            void handleLoadTikTokTracking()
                                        }
                                        className="inline-flex h-9 w-full items-center justify-center gap-1.5 rounded-lg border border-border-subtle bg-surface-muted/50 px-3 text-xs font-semibold text-navy transition-colors hover:bg-surface-muted disabled:opacity-60"
                                    >
                                        {trackingLoading ? (
                                            <Loader2 className="h-3.5 w-3.5 animate-spin" />
                                        ) : (
                                            <Truck className="h-3.5 w-3.5" />
                                        )}
                                        Lacak Paket TikTok Real-Time
                                    </button>
                                    {trackingOpen && (
                                        <div className="mt-2.5 rounded-lg border border-border-subtle bg-surface-muted/40 p-3 text-xs">
                                            {trackingLoading ? (
                                                <p className="text-text-muted">
                                                    Mengambil riwayat kurir...
                                                </p>
                                            ) : trackingEvents.length === 0 ? (
                                                <p className="text-text-muted">
                                                    {trackingMsg ||
                                                        "Belum ada titik pelacakan dari kurir TikTok Shop."}
                                                </p>
                                            ) : (
                                                <ol className="space-y-2 border-l-2 border-navy/25 pl-3">
                                                    {trackingEvents.map(
                                                        (ev, idx) => (
                                                            <li key={idx}>
                                                                <p className="font-medium text-text-primary">
                                                                    {
                                                                        ev.description
                                                                    }
                                                                </p>
                                                                {ev.timestamp && (
                                                                    <p className="text-[10.5px] text-text-muted">
                                                                        {formatDateTime(
                                                                            ev.timestamp,
                                                                        )}
                                                                    </p>
                                                                )}
                                                            </li>
                                                        ),
                                                    )}
                                                </ol>
                                            )}
                                        </div>
                                    )}
                                </div>
                            )}
                        </SectionCard>

                        {canViewReports && order.raw_payload !== null && (
                            <SectionCard
                                title="Catatan Data Teknis Toko"
                                subtitle="Data mentah yang dikirim dari sistem toko asal"
                            >
                                <details className="group">
                                    <summary className="cursor-pointer select-none text-[12.5px] font-medium text-navy hover:underline">
                                        Lihat rincian data mentah toko
                                    </summary>
                                    <pre className="mt-2.5 max-h-56 overflow-auto rounded-xl bg-surface-muted p-3 font-mono text-[11px] text-text-muted">
                                        {JSON.stringify(order.raw_payload, null, 2)}
                                    </pre>
                                </details>
                            </SectionCard>
                        )}
                    </div>
                </div>

                {showEditModal && order.can_edit && (
                    <EditOfflineOrderModal
                        order={order}
                        skus={sellableSkus}
                        onClose={() => setShowEditModal(false)}
                    />
                )}
            </div>
        </>
    );
}

function EditOfflineOrderModal({
    order,
    skus,
    onClose,
}: {
    order: OrderDetailProps["order"];
    skus: NonNullable<OrderDetailProps["sellableSkus"]>;
    onClose: () => void;
}) {
    const isOfflineEvent = order.channel_code === "offline_event";
    const initialDate = (() => {
        try {
            return new Date(order.ordered_at).toISOString().slice(0, 10);
        } catch {
            return new Date().toISOString().slice(0, 10);
        }
    })();

    const initialItems = order.items
        .map((it) => {
            const matched =
                skus.find((s) => s.id === it.master_sku_id) ??
                skus.find(
                    (s) =>
                        s.sku.toUpperCase() === it.sku.toUpperCase() ||
                        (s.accurate_code ?? "").toUpperCase() ===
                            it.sku.toUpperCase(),
                );
            return matched
                ? {
                      master_sku_id: matched.id,
                      qty: Math.max(1, it.qty),
                      unit_price: Math.max(0, it.unit_price ?? matched.price),
                      discount_amount: Math.max(0, it.item_discount ?? 0),
                  }
                : null;
        })
        .filter((x): x is NonNullable<typeof x> => x !== null);

    const form = useForm({
        status: order.status_unified,
        buyer_name: order.buyer_name,
        buyer_phone: order.buyer_phone ?? "",
        shipping_city: order.shipping_city ?? "",
        event_name: order.event_name ?? "",
        payment_method: order.payment_method ?? "C.O.D",
        shipping_provider: order.shipping_provider ?? "",
        airwaybill_number: order.airwaybill_number ?? "",
        ordered_at: initialDate,
        discount_amount: order.discount_amount ?? 0,
        notes: order.notes ?? "",
        items:
            initialItems.length > 0
                ? initialItems
                : skus.length > 0
                  ? [
                        {
                            master_sku_id: skus[0].id,
                            qty: 1,
                            unit_price: skus[0].price,
                            discount_amount: 0,
                        },
                    ]
                  : [],
    });

    const addItem = () => {
        if (skus.length === 0) return;
        form.setData("items", [
            ...form.data.items,
            {
                master_sku_id: skus[0].id,
                qty: 1,
                unit_price: skus[0].price,
                discount_amount: 0,
            },
        ]);
    };

    const updateItem = (
        index: number,
        patch: Partial<(typeof form.data.items)[number]>,
    ) => {
        form.setData(
            "items",
            form.data.items.map((row, idx) =>
                idx === index ? { ...row, ...patch } : row,
            ),
        );
    };

    useModalBehavior(true, onClose);
    const errorList = Object.values(form.errors).filter(Boolean);

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        form.put(`/orders/${order.id}`, {
            preserveScroll: true,
            onSuccess: () => onClose(),
        });
    };

    return (
        <div
            role="dialog"
            aria-modal="true"
            aria-label="Update Data Pesanan"
            onClick={(e) => {
                if (e.target === e.currentTarget) onClose();
            }}
            className="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/55 p-3 sm:p-4"
        >
            <div className="max-h-[92dvh] w-full max-w-xl space-y-4 overflow-y-auto rounded-[12px] border border-border-subtle bg-surface p-5 shadow-lg sm:p-6">
                <div className="flex items-start justify-between gap-2 border-b border-border-subtle pb-3">
                    <div>
                        <h2 className="text-base font-semibold text-text-primary">
                            Update Data {isOfflineEvent ? "Acara Offline" : "Pesanan"} (
                            {order.order_number})
                        </h2>
                        <p className="mt-0.5 text-xs text-text-muted">
                            Ubah status, nama acara, pelanggan, pembayaran, item,
                            maupun stok gudang akan ikut tersinkron otomatis.
                        </p>
                    </div>
                    <button
                        type="button"
                        onClick={onClose}
                        aria-label="Tutup form update pesanan"
                        className="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-lg text-text-muted hover:bg-surface-muted sm:h-8 sm:w-8"
                    >
                        <X className="h-4 w-4" />
                    </button>
                </div>

                <form onSubmit={submit} className="space-y-3.5">
                    {errorList.length > 0 && (
                        <div
                            role="alert"
                            className="rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-xs font-medium text-rose-800"
                        >
                            {errorList[0]}
                        </div>
                    )}
                    <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
                        <div>
                            <label className="mb-1 block text-xs font-semibold text-text-primary">
                                Status Pesanan
                            </label>
                            <select
                                value={form.data.status}
                                onChange={(e) =>
                                    form.setData("status", e.target.value)
                                }
                                className="w-full rounded-lg border border-border-subtle bg-surface px-3 py-2 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                            >
                                <option value="completed">Selesai</option>
                                <option value="ready_to_ship">Siap Dikemas</option>
                                <option value="processing">Diproses</option>
                                <option value="shipped">Dikirim</option>
                                <option value="unpaid">Belum Bayar</option>
                                <option value="cancelled">
                                    Dibatalkan (Kembalikan Stok)
                                </option>
                            </select>
                        </div>
                        <div>
                            <label className="mb-1 block text-xs font-semibold text-text-primary">
                                Tgl. Transaksi / Acara
                            </label>
                            <input
                                type="date"
                                value={form.data.ordered_at}
                                onChange={(e) =>
                                    form.setData("ordered_at", e.target.value)
                                }
                                className="w-full rounded-lg border border-border-subtle px-3 py-2 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                            />
                        </div>
                        <div>
                            <label className="mb-1 block text-xs font-semibold text-text-primary">
                                Metode Pembayaran
                            </label>
                            <select
                                value={form.data.payment_method}
                                onChange={(e) =>
                                    form.setData(
                                        "payment_method",
                                        e.target.value,
                                    )
                                }
                                className="w-full rounded-lg border border-border-subtle bg-surface px-3 py-2 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                            >
                                <option value="C.O.D">C.O.D</option>
                                <option value="QRIS">QRIS</option>
                                <option value="Cash">Tunai / Cash</option>
                                <option value="Transfer">Transfer Bank</option>
                                <option value="EDC">Kartu / EDC</option>
                                <option value="Tempo">Tempo</option>
                            </select>
                        </div>
                    </div>

                    <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                        <div>
                            <label className="mb-1 block text-xs font-semibold text-text-primary">
                                Nama Pembeli / Pengunjung *
                            </label>
                            <input
                                required
                                value={form.data.buyer_name}
                                onChange={(e) =>
                                    form.setData("buyer_name", e.target.value)
                                }
                                className="w-full rounded-lg border border-border-subtle px-3 py-2 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                            />
                        </div>
                        <div>
                            <label className="mb-1 block text-xs font-semibold text-text-primary">
                                No. WA / Telepon
                            </label>
                            <input
                                type="tel"
                                inputMode="tel"
                                autoComplete="tel"
                                value={form.data.buyer_phone}
                                onChange={(e) =>
                                    form.setData("buyer_phone", e.target.value)
                                }
                                className="w-full rounded-lg border border-border-subtle px-3 py-2 text-[16px] outline-none focus:border-navy sm:text-[13px]"
                            />
                        </div>
                        <div>
                            <label className="mb-1 block text-xs font-semibold text-text-primary">
                                Nama Acara / Keterangan
                            </label>
                            <input
                                value={form.data.event_name}
                                onChange={(e) =>
                                    form.setData("event_name", e.target.value)
                                }
                                placeholder="mis. Jakarta X Beauty / Booth"
                                className="w-full rounded-lg border border-border-subtle px-3 py-2 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                            />
                        </div>
                        <div>
                            <label className="mb-1 block text-xs font-semibold text-text-primary">
                                Lokasi Acara / Alamat Kota
                            </label>
                            <input
                                value={form.data.shipping_city}
                                onChange={(e) =>
                                    form.setData(
                                        "shipping_city",
                                        e.target.value,
                                    )
                                }
                                className="w-full rounded-lg border border-border-subtle px-3 py-2 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                            />
                        </div>
                        <div>
                            <label className="mb-1 block text-xs font-semibold text-text-primary">
                                Jasa Pengiriman (Opsional)
                            </label>
                            <input
                                value={form.data.shipping_provider}
                                onChange={(e) =>
                                    form.setData(
                                        "shipping_provider",
                                        e.target.value,
                                    )
                                }
                                className="w-full rounded-lg border border-border-subtle px-3 py-2 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                            />
                        </div>
                        <div>
                            <label className="mb-1 block text-xs font-semibold text-text-primary">
                                No. Resi / Catatan SPG
                            </label>
                            <input
                                value={form.data.airwaybill_number}
                                onChange={(e) =>
                                    form.setData(
                                        "airwaybill_number",
                                        e.target.value,
                                    )
                                }
                                className="w-full rounded-lg border border-border-subtle px-3 py-2 font-mono text-[14px] sm:text-[13px] outline-none focus:border-navy"
                            />
                        </div>
                    </div>

                    {form.data.items.length > 0 && (
                        <div className="space-y-2 rounded-xl border border-border-subtle bg-surface-muted/40 p-3">
                            <div className="flex items-center justify-between">
                                <span className="text-xs font-semibold text-text-primary">
                                    Rincian Produk ({form.data.items.length}{" "}
                                    baris)
                                </span>
                                <button
                                    type="button"
                                    onClick={addItem}
                                    className="inline-flex items-center gap-1 rounded-lg border border-navy/20 bg-surface px-2.5 py-1 text-[11px] font-semibold text-navy hover:bg-navy hover:text-white"
                                >
                                    <Plus className="h-3 w-3" />
                                    Tambah Barang
                                </button>
                            </div>
                            {form.data.items.map((row, idx) => (
                                <div
                                    key={idx}
                                    className="grid grid-cols-12 items-end gap-2 rounded-xl border border-border-subtle bg-surface p-2"
                                >
                                    <div className="col-span-12 sm:col-span-5">
                                        <label className="mb-1 block text-[10px] font-semibold text-text-muted">
                                            Produk (SKU)
                                        </label>
                                        <select
                                            value={row.master_sku_id}
                                            onChange={(e) => {
                                                const id = Number(
                                                    e.target.value,
                                                );
                                                const found = skus.find(
                                                    (s) => s.id === id,
                                                );
                                                updateItem(idx, {
                                                    master_sku_id: id,
                                                    unit_price:
                                                        found?.price ?? 0,
                                                });
                                            }}
                                            className="w-full rounded-lg border border-border-subtle bg-surface px-2 py-1.5 text-xs"
                                        >
                                            {skus.map((s) => (
                                                <option key={s.id} value={s.id}>
                                                    {s.sku} — {s.name}
                                                </option>
                                            ))}
                                        </select>
                                    </div>
                                    <div className="col-span-4 sm:col-span-2">
                                        <label className="mb-1 block text-[10px] font-semibold text-text-muted">
                                            Kts.
                                        </label>
                                        <input
                                            type="number"
                                            min={1}
                                            value={row.qty}
                                            onChange={(e) =>
                                                updateItem(idx, {
                                                    qty: Math.max(
                                                        1,
                                                        Number(
                                                            e.target.value,
                                                        ) || 1,
                                                    ),
                                                })
                                            }
                                            className="w-full rounded-lg border border-border-subtle px-2 py-1.5 text-[14px] sm:text-[13px]"
                                        />
                                    </div>
                                    <div className="col-span-8 sm:col-span-2">
                                        <label className="mb-1 block text-[10px] font-semibold text-text-muted">
                                            @Harga
                                        </label>
                                        <input
                                            type="number"
                                            min={0}
                                            value={row.unit_price}
                                            onChange={(e) =>
                                                updateItem(idx, {
                                                    unit_price: Math.max(
                                                        0,
                                                        Number(
                                                            e.target.value,
                                                        ) || 0,
                                                    ),
                                                })
                                            }
                                            className="w-full rounded-lg border border-border-subtle px-2 py-1.5 text-[14px] sm:text-[13px]"
                                        />
                                    </div>
                                    <div className="col-span-9 sm:col-span-2">
                                        <label className="mb-1 block text-[10px] font-semibold text-text-muted">
                                            Diskon
                                        </label>
                                        <input
                                            type="number"
                                            min={0}
                                            value={row.discount_amount}
                                            onChange={(e) =>
                                                updateItem(idx, {
                                                    discount_amount: Math.max(
                                                        0,
                                                        Number(
                                                            e.target.value,
                                                        ) || 0,
                                                    ),
                                                })
                                            }
                                            className="w-full rounded-lg border border-border-subtle px-2 py-1.5 text-[14px] sm:text-[13px]"
                                        />
                                    </div>
                                    <div className="col-span-3 flex justify-end sm:col-span-1">
                                        <button
                                            type="button"
                                            disabled={
                                                form.data.items.length <= 1
                                            }
                                            onClick={() =>
                                                form.setData(
                                                    "items",
                                                    form.data.items.filter(
                                                        (_, i) => i !== idx,
                                                    ),
                                                )
                                            }
                                            className="inline-flex h-11 w-11 items-center justify-center rounded-lg border border-border-subtle text-text-muted hover:border-rose-200 hover:bg-rose-50 hover:text-rose-700 disabled:opacity-35 sm:h-8 sm:w-8"
                                        >
                                            <Trash2 className="h-4 w-4 sm:h-3.5 sm:w-3.5" />
                                        </button>
                                    </div>
                                </div>
                            ))}
                        </div>
                    )}

                    <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                        <div>
                            <label className="mb-1 block text-xs font-semibold text-text-primary">
                                Diskon Faktur / Acara (Rp)
                            </label>
                            <input
                                type="number"
                                min={0}
                                value={form.data.discount_amount}
                                onChange={(e) =>
                                    form.setData(
                                        "discount_amount",
                                        Math.max(
                                            0,
                                            Number(e.target.value) || 0,
                                        ),
                                    )
                                }
                                className="w-full rounded-lg border border-border-subtle px-3 py-2 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                            />
                        </div>
                        <div>
                            <label className="mb-1 block text-xs font-semibold text-text-primary">
                                Catatan Tambahan
                            </label>
                            <input
                                value={form.data.notes}
                                onChange={(e) =>
                                    form.setData("notes", e.target.value)
                                }
                                className="w-full rounded-lg border border-border-subtle px-3 py-2 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                            />
                        </div>
                    </div>

                    <div className="flex flex-col-reverse gap-2 border-t border-border-subtle pt-3 sm:flex-row sm:justify-end">
                        <button
                            type="button"
                            onClick={onClose}
                            className="inline-flex min-h-[48px] items-center justify-center rounded-lg border border-border-subtle px-4 text-[14px] font-medium text-text-secondary hover:bg-surface-muted hover:text-text-primary sm:min-h-0 sm:h-9 sm:text-[13px]"
                        >
                            Batal
                        </button>
                        <button
                            type="submit"
                            disabled={form.processing}
                            className="inline-flex min-h-[48px] items-center justify-center rounded-lg bg-navy px-4 text-[14px] font-medium text-white hover:bg-navy-hover disabled:opacity-60 sm:min-h-0 sm:h-9 sm:text-[13px]"
                        >
                            {form.processing
                                ? "Menyimpan..."
                                : "Simpan Perubahan"}
                        </button>
                    </div>
                </form>
            </div>
        </div>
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
