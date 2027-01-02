import { Head, Link, router, useForm, usePage } from "@inertiajs/react";
import {
    AlertTriangle,
    Camera,
    CheckCircle2,
    Download,
    ExternalLink,
    Link2,
    Pencil,
    Plus,
    Printer,
    ScanBarcode,
    Search,
    Trash2,
    Truck,
    Upload,
    X,
    CalendarHeart,
    KeyRound,
} from "lucide-react";
import { useEffect, useRef, useState } from "react";
import { useAccess } from "@/components/activity-feed";
import { EventSalePanel } from "@/components/event-sale-panel";
import { PackingScanModal } from "@/components/order-packing-tools";
import { SidePanel } from "@/components/side-panel";
import { btn, PageHeader, Pagination, WorkflowStepsBar } from "@/components/ui";
import { RecordHistoryButton } from "@/components/record-history";
import { useModalBehavior } from "@/hooks/use-modal-behavior";
import {
    channelBadgeClass,
    channelColorHex,
    formatDateTime,
    formatRupiah,
    statusBadgeClass,
} from "@/lib/format";
import type { Paginated, SharedProps } from "@/types";

type OrderRow = {
    id: number;
    order_number: string;
    channel_code: string | null;
    channel_name: string | null;
    status_unified: string;
    status_label: string;
    status_raw: string;
    is_stuck?: boolean;
    shipped_days?: number | null;
    buyer_name: string;
    shipping_city: string | null;
    items_count: number;
    items?: Array<{
        id: number;
        sku: string;
        product_name: string;
        variant_name: string | null;
        qty: number;
    }>;
    gross_amount: number | null;
    platform_fee: number | null;
    net_payout: number | null;
    airwaybill_number: string | null;
    event_name?: string | null;
    payment_method?: string | null;
    can_edit?: boolean;
    web_order_url?: string | null;
    ordered_at: string;
};

type ChannelSummaryItem = {
    id: number;
    code: string;
    label: string;
    name: string;
    mode: string;
    listings_count: number;
    orders_count: number;
    paid_orders_count: number;
    ready_count: number;
    units_count: number;
    gross_amount: number | null;
};

type SellableSkuOption = {
    id: number;
    sku: string;
    accurate_code?: string | null;
    name: string;
    unit?: string;
    price: number;
    stock_on_hand: number;
    is_sellable?: boolean;
};

type OrdersProps = SharedProps & {
    orders: Paginated<OrderRow>;
    filters: { channel: string; status: string; search: string };
    channels: Array<{ value: string; label: string }>;
    channelSummary?: ChannelSummaryItem[];
    sellableSkus?: SellableSkuOption[];
    stuckShipmentsCount?: number;
    statuses: Array<{ value: string; label: string; count: number }>;
};

export default function OrdersIndex() {
    const {
        auth,
        orders,
        filters,
        channels,
        channelSummary = [],
        sellableSkus = [],
        stuckShipmentsCount = 0,
        statuses,
    } = usePage<OrdersProps>().props;
    const canViewReports = Boolean(auth.user?.can_view_reports);
    const { can, guard } = useAccess();
    const lockOrdersTitle = can("orders.manage")
        ? undefined
        : "Perlu izin dari Administrator. Klik untuk minta akses.";
    const [search, setSearch] = useState(filters.search);
    const [shippingId, setShippingId] = useState<number | null>(null);
    const [showManualModal, setShowManualModal] = useState(false);
    const [showImportModal, setShowImportModal] = useState(false);
    const [showEventPanel, setShowEventPanel] = useState(false);
    const isOwner = auth.user?.role === "owner";
    const canEventInput = isOwner || can("orders.event_input");
    const openEventPanel = () =>
        isOwner
            ? setShowEventPanel(true)
            : guard("orders.event_input", () => setShowEventPanel(true));

    useEffect(() => {
        if (typeof window === "undefined") return;
        const openParam = new URLSearchParams(window.location.search).get(
            "open",
        );
        if (openParam === "manual") {
            guard("orders.manage", () => setShowManualModal(true));
        } else if (openParam === "event") {
            openEventPanel();
        } else if (openParam === "import") {
            guard("orders.manage", () => setShowImportModal(true));
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);
    const [verifyingOrder, setVerifyingOrder] = useState<OrderRow | null>(null);
    const [showPackingScan, setShowPackingScan] = useState(false);
    const [selectedOrderIds, setSelectedOrderIds] = useState<number[]>([]);
    const [bulkShipping, setBulkShipping] = useState(false);
    const [linkingChannelId, setLinkingChannelId] = useState<number | null>(
        null,
    );

    const toggleSelectOrder = (orderId: number) => {
        setSelectedOrderIds((prev) =>
            prev.includes(orderId)
                ? prev.filter((id) => id !== orderId)
                : [...prev, orderId],
        );
    };
    const allVisibleSelected =
        orders.data.length > 0 &&
        orders.data.every((o) => selectedOrderIds.includes(o.id));
    const toggleSelectAllVisible = () => {
        if (allVisibleSelected) {
            setSelectedOrderIds([]);
        } else {
            setSelectedOrderIds(orders.data.map((o) => o.id));
        }
    };
    const batchLabelsHref =
        selectedOrderIds.length > 0
            ? `/orders/shipping-labels?ids=${selectedOrderIds.join(",")}`
            : "/orders/shipping-labels";

    const selectedShippableIds = orders.data
        .filter(
            (o) =>
                selectedOrderIds.includes(o.id) &&
                (o.status_unified === "ready_to_ship" ||
                    o.status_unified === "processing"),
        )
        .map((o) => o.id);

    const handleBulkShip = () => {
        if (selectedShippableIds.length === 0) return;
        guard("orders.manage", () => {
            router.post(
                "/orders/bulk-ship",
                { order_ids: selectedShippableIds },
                {
                    preserveScroll: true,
                    onStart: () => setBulkShipping(true),
                    onSuccess: () => setSelectedOrderIds([]),
                    onFinish: () => setBulkShipping(false),
                },
            );
        });
    };

    const handleShip = (orderId: number) => {
        guard("orders.manage", () => {
            router.post(
                `/orders/${orderId}/ship`,
                {},
                {
                    preserveScroll: true,
                    onStart: () => setShippingId(orderId),
                    onFinish: () => setShippingId(null),
                },
            );
        });
    };

    const navigate = (patch: Partial<OrdersProps["filters"]>) => {
        router.get(
            "/orders",
            { ...filters, ...patch },
            { preserveState: true, replace: true },
        );
    };

    const countByStatus = (code: string) =>
        statuses.find((s) => s.value === code)?.count ?? 0;

    const totalOrdersAll = channelSummary.reduce(
        (acc, ch) => acc + ch.orders_count,
        0,
    );
    const totalUnitsAll = channelSummary.reduce(
        (acc, ch) => acc + ch.units_count,
        0,
    );
    const totalReadyAll = channelSummary.reduce(
        (acc, ch) => acc + ch.ready_count,
        0,
    );
    const totalGrossAll = channelSummary.reduce(
        (acc, ch) => acc + (ch.gross_amount ?? 0),
        0,
    );

    const handleLinkChannelSkus = (channelId: number) => {
        guard("orders.manage", () => {
            router.post(
                `/orders/channels/${channelId}/link-skus`,
                {},
                {
                    preserveScroll: true,
                    onStart: () => setLinkingChannelId(channelId),
                    onFinish: () => setLinkingChannelId(null),
                },
            );
        });
    };

    return (
        <>
            <Head title="Pesanan Masuk" />

            <div className="space-y-3.5">
                <PageHeader
                    title="Pesanan Masuk"
                    description="Semua pesanan dari website, Shopee, dan TikTok Shop dalam satu antrean."
                    actions={
                        <>
                            {auth.user?.role === "karyawan" || isOwner ? (
                                <button
                                    type="button"
                                    onClick={openEventPanel}
                                    title={
                                        canEventInput
                                            ? "Catat penjualan di booth atau acara"
                                            : "Perlu izin Input penjualan event. Klik untuk minta akses."
                                    }
                                    className={btn.secondary}
                                >
                                    {canEventInput ? (
                                        <CalendarHeart />
                                    ) : (
                                        <KeyRound />
                                    )}
                                    {canEventInput
                                        ? "Input Penjualan Event"
                                        : "Minta akses Input Event"}
                                </button>
                            ) : null}
                            <Link
                                href="/orders/packing-slip?status=ready_to_ship"
                                className={btn.secondary}
                            >
                                <Printer />
                                Cetak Packing Slip
                            </Link>
                            <Link
                                href={batchLabelsHref}
                                className={btn.secondary}
                            >
                                <Printer />
                                {selectedOrderIds.length > 0
                                    ? `Cetak Label (${selectedOrderIds.length})`
                                    : "Cetak Label Massal"}
                            </Link>
                            <button
                                type="button"
                                onClick={() => setShowPackingScan(true)}
                                className={btn.primary}
                            >
                                <ScanBarcode />
                                Scan Packing
                            </button>
                            {channelSummary.length > 0 && (
                                <>
                                    <button
                                        type="button"
                                        title={lockOrdersTitle}
                                        onClick={() =>
                                            guard("orders.manage", () =>
                                                setShowManualModal(true),
                                            )
                                        }
                                        className={btn.secondary}
                                    >
                                        <Plus />
                                        {filters.channel === "offline_event"
                                            ? "Catat Acara Offline"
                                            : "Catat Pesanan Manual"}
                                    </button>
                                    <button
                                        type="button"
                                        title={lockOrdersTitle}
                                        onClick={() =>
                                            guard("orders.manage", () =>
                                                setShowImportModal(true),
                                            )
                                        }
                                        className={btn.secondary}
                                    >
                                        <Upload />
                                        Impor Excel
                                    </button>
                                </>
                            )}
                        </>
                    }
                />

                {/* Kartu Ringkasan Jumlah Per Toko dan Event Offline */}
                {channelSummary.length > 0 && (
                    <div className="junso-channel-grid grid grid-cols-2 gap-2.5 sm:grid-cols-3 lg:grid-cols-5">
                        <button
                            type="button"
                            onClick={() => navigate({ channel: "all" })}
                            aria-pressed={filters.channel === "all"}
                            className={`rounded-xl border bg-surface p-3.5 text-left shadow-xs transition-colors ${
                                filters.channel === "all"
                                    ? "border-navy ring-1 ring-navy"
                                    : "border-border-subtle hover:border-navy/30"
                            }`}
                        >
                            <ChannelCardBody
                                label="Semua toko"
                                color="#09103a"
                                orders={totalOrdersAll}
                                units={totalUnitsAll}
                                ready={totalReadyAll}
                                gross={canViewReports ? totalGrossAll : null}
                            />
                        </button>

                        {channelSummary.map((ch) => (
                            <div
                                key={ch.id}
                                className={`flex flex-col justify-between rounded-[10px] border bg-surface p-4 transition-colors duration-150 ${
                                    filters.channel === ch.code
                                        ? "border-navy ring-1 ring-navy"
                                        : "border-border-subtle hover:border-navy/35"
                                }`}
                            >
                                <button
                                    type="button"
                                    onClick={() =>
                                        navigate({ channel: ch.code })
                                    }
                                    aria-pressed={filters.channel === ch.code}
                                    className="text-left"
                                >
                                    <ChannelCardBody
                                        label={ch.label}
                                        color={channelColorHex(ch.code)}
                                        orders={ch.orders_count}
                                        units={ch.units_count}
                                        ready={ch.ready_count}
                                        gross={
                                            canViewReports
                                                ? ch.gross_amount
                                                : null
                                        }
                                    />
                                </button>

                                {canViewReports &&
                                    ch.code !== "web_junso" &&
                                    ch.code !== "offline_event" &&
                                    ch.listings_count === 0 && (
                                        <button
                                            type="button"
                                            disabled={
                                                linkingChannelId === ch.id
                                            }
                                            onClick={() =>
                                                handleLinkChannelSkus(ch.id)
                                            }
                                            className="mt-3 inline-flex h-8 items-center justify-center gap-1 rounded-lg border border-border-subtle px-2.5 text-xs font-medium text-navy hover:bg-surface-muted disabled:opacity-60"
                                        >
                                            <Link2 className="h-3 w-3" />
                                            {linkingChannelId === ch.id
                                                ? "Menautkan..."
                                                : "Tautkan Produk Jual"}
                                        </button>
                                    )}
                            </div>
                        ))}
                    </div>
                )}

                <WorkflowStepsBar
                    steps={[
                        {
                            step: 1,
                            title: "Belum Bayar",
                            count: countByStatus("unpaid"),
                            countLabel: "order",
                            onClick: () => navigate({ status: "unpaid" }),
                            tone: "slate",
                        },
                        {
                            step: 2,
                            title: "Siap Dikemas",
                            count: countByStatus("ready_to_ship"),
                            countLabel: "order",
                            onClick: () =>
                                navigate({ status: "ready_to_ship" }),
                            tone: "amber",
                        },
                        {
                            step: 3,
                            title: "Dikirim",
                            count: countByStatus("shipped"),
                            countLabel: "order",
                            onClick: () => navigate({ status: "shipped" }),
                            tone: "indigo",
                        },
                        {
                            step: 4,
                            title: "Selesai",
                            count: countByStatus("completed"),
                            countLabel: "order",
                            onClick: () => navigate({ status: "completed" }),
                            tone: "teal",
                        },
                    ]}
                />

                {/* Filter Status, Toko, dan Pencarian dalam satu panel kompak */}
                <div className="space-y-3 rounded-[10px] border border-border-subtle bg-surface p-3.5 sm:p-4">
                    <div className="no-scrollbar scroll-fade -mx-1 flex flex-nowrap gap-1.5 overflow-x-auto px-1 sm:mx-0 sm:flex-wrap sm:overflow-visible sm:px-0 sm:[mask-image:none]">
                        <button
                            type="button"
                            onClick={() => navigate({ status: "all" })}
                            className={`inline-flex h-9 shrink-0 items-center rounded-lg border px-3 text-[12.5px] font-medium transition-colors duration-150 sm:h-8 ${
                                filters.status === "all"
                                    ? "border-navy bg-navy text-white"
                                    : "border-border-subtle bg-surface-muted/60 text-text-secondary hover:border-navy/40 hover:text-text-primary"
                            }`}
                        >
                            Semua Status
                        </button>
                        {statuses.map((st) => (
                            <button
                                key={st.value}
                                type="button"
                                onClick={() => navigate({ status: st.value })}
                                className={`inline-flex h-9 shrink-0 items-center rounded-lg border px-3 text-[12.5px] font-medium tabular-nums transition-colors duration-150 sm:h-8 ${
                                    filters.status === st.value
                                        ? "border-navy bg-navy text-white"
                                        : "border-border-subtle bg-surface-muted/60 text-text-secondary hover:border-navy/40 hover:text-text-primary"
                                }`}
                            >
                                {st.label} ({st.count})
                            </button>
                        ))}
                        {(stuckShipmentsCount > 0 ||
                            filters.status === "stuck_shipped") && (
                            <button
                                type="button"
                                onClick={() =>
                                    navigate({ status: "stuck_shipped" })
                                }
                                className={`inline-flex h-9 shrink-0 items-center gap-1.5 rounded-lg border px-3 text-[12.5px] font-medium tabular-nums transition-colors duration-150 sm:h-8 ${
                                    filters.status === "stuck_shipped"
                                        ? "border-danger bg-danger text-white"
                                        : "border-rose-200 bg-rose-50 text-danger hover:bg-rose-100"
                                }`}
                            >
                                <AlertTriangle className="h-3.5 w-3.5" />
                                Paket Macet &gt; 3h ({stuckShipmentsCount})
                            </button>
                        )}
                    </div>

                    <div className="flex flex-col gap-2.5 border-t border-border-subtle pt-3 sm:flex-row sm:items-center sm:justify-between">
                        <div className="no-scrollbar scroll-fade -mx-1 flex flex-nowrap gap-1.5 overflow-x-auto px-1 sm:mx-0 sm:flex-wrap sm:overflow-visible sm:px-0 sm:[mask-image:none]">
                            <button
                                type="button"
                                onClick={() => navigate({ channel: "all" })}
                                className={`inline-flex h-9 shrink-0 items-center rounded-lg border px-3 text-[12.5px] font-medium transition-colors duration-150 sm:h-8 ${
                                    filters.channel === "all"
                                        ? "border-navy bg-navy text-white"
                                        : "border-border-subtle bg-surface-muted/60 text-text-secondary hover:text-text-primary"
                                }`}
                            >
                                Semua Toko
                            </button>
                            {channels.map((c) => (
                                <button
                                    key={c.value}
                                    type="button"
                                    onClick={() =>
                                        navigate({ channel: c.value })
                                    }
                                    className={`inline-flex h-9 shrink-0 items-center rounded-lg border px-3 text-[12.5px] font-medium transition-colors duration-150 sm:h-8 ${
                                        filters.channel === c.value
                                            ? "border-navy bg-navy text-white"
                                            : "border-border-subtle bg-surface-muted/60 text-text-secondary hover:text-text-primary"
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
                            <div className="relative flex-1 sm:w-64">
                                <Search className="pointer-events-none absolute top-1/2 left-3 h-4 w-4 -translate-y-1/2 text-text-muted" />
                                <input
                                    value={search}
                                    onChange={(e) => setSearch(e.target.value)}
                                    placeholder="No. pesanan, nama pembeli, resi..."
                                    className="h-10 w-full rounded-lg border border-border-subtle bg-surface pr-3 pl-9 text-[13.5px] text-text-primary outline-none transition-colors duration-150 focus:border-navy focus:ring-2 focus:ring-navy/10 sm:h-9 sm:text-[13px]"
                                />
                            </div>
                            <button
                                type="submit"
                                className="inline-flex h-10 items-center justify-center rounded-lg border border-border-subtle bg-surface px-3.5 text-[13px] font-medium text-text-primary transition-colors duration-150 hover:bg-surface-muted sm:h-9"
                            >
                                Cari
                            </button>
                        </form>
                    </div>
                </div>

                {/* Bilah Aksi Massal Saat Pesanan Dicentang */}
                {selectedOrderIds.length > 0 && (
                    <div className="flex flex-wrap items-center justify-between gap-2.5 rounded-[10px] border border-navy/25 bg-navy/[0.04] px-4 py-2.5">
                        <p className="text-[13px] font-medium text-text-primary tabular-nums">
                            <strong>{selectedOrderIds.length}</strong> pesanan
                            dipilih
                            {selectedShippableIds.length > 0 && (
                                <span className="ml-1.5 text-text-muted">
                                    ({selectedShippableIds.length} siap diproses
                                    kirim)
                                </span>
                            )}
                        </p>
                        <div className="flex flex-wrap items-center gap-2">
                            {selectedShippableIds.length > 0 && (
                                <button
                                    type="button"
                                    disabled={bulkShipping}
                                    onClick={handleBulkShip}
                                    className="inline-flex h-9 items-center gap-1.5 rounded-lg bg-navy px-3.5 text-[12.5px] font-medium text-white transition-colors duration-150 hover:bg-navy-hover disabled:opacity-60 sm:h-8"
                                >
                                    <Truck className="h-3.5 w-3.5" />
                                    {bulkShipping
                                        ? "Memproses..."
                                        : `Proses Kirim Massal (${selectedShippableIds.length})`}
                                </button>
                            )}
                            <Link
                                href={batchLabelsHref}
                                className="inline-flex h-9 items-center gap-1.5 rounded-lg border border-border-subtle bg-surface px-3 text-[12.5px] font-medium text-text-primary transition-colors duration-150 hover:bg-surface-muted sm:h-8"
                            >
                                <Printer className="h-3.5 w-3.5" />
                                Cetak Label ({selectedOrderIds.length})
                            </Link>
                            <button
                                type="button"
                                onClick={() => setSelectedOrderIds([])}
                                className="inline-flex h-9 items-center rounded-lg px-2.5 text-[12.5px] font-medium text-text-muted transition-colors duration-150 hover:text-text-primary sm:h-8"
                            >
                                Batal Pilih
                            </button>
                        </div>
                    </div>
                )}

                {/* Tabel Desktop */}
                <div className="hidden overflow-x-auto rounded-[10px] border border-border-subtle bg-surface md:block">
                    <table className="w-full min-w-[760px] text-left text-[13px]">
                        <thead className="border-b border-border-subtle bg-surface-muted/70 text-[12px] font-medium text-text-muted">
                            <tr>
                                <th className="w-9 px-3 py-3">
                                    <input
                                        type="checkbox"
                                        checked={allVisibleSelected}
                                        onChange={toggleSelectAllVisible}
                                        aria-label="Pilih semua pesanan untuk cetak label"
                                        className="h-3.5 w-3.5 rounded accent-navy"
                                    />
                                </th>
                                <th className="px-4 py-3">Pesanan</th>
                                <th className="px-4 py-3">Pembeli</th>
                                <th className="px-4 py-3">Status</th>
                                <th className="px-4 py-3 text-right">
                                    {canViewReports
                                        ? "Total / Uang Bersih"
                                        : "Mode Tampilan"}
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
                                        colSpan={7}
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
                                        <td className="px-3 py-3">
                                            <input
                                                type="checkbox"
                                                checked={selectedOrderIds.includes(
                                                    order.id,
                                                )}
                                                onChange={() =>
                                                    toggleSelectOrder(order.id)
                                                }
                                                aria-label={`Pilih pesanan ${order.order_number}`}
                                                className="h-3.5 w-3.5 rounded accent-navy"
                                            />
                                        </td>
                                        <td className="px-4 py-3">
                                            <Link
                                                href={`/orders/${order.id}`}
                                                className="font-mono font-semibold text-navy hover:underline"
                                            >
                                                {order.order_number}
                                            </Link>
                                            <div className="mt-1 flex items-center gap-2">
                                                <span
                                                    className={`rounded border px-1.5 py-0.5 text-[11px] font-semibold ${channelBadgeClass(order.channel_code)}`}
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
                                                {order.event_name
                                                    ? `Event: ${order.event_name}`
                                                    : order.shipping_city ||
                                                      "—"}{" "}
                                                · {order.items_count} barang
                                                {order.payment_method
                                                    ? ` · ${order.payment_method}`
                                                    : ""}
                                            </p>
                                        </td>
                                        <td className="px-4 py-3">
                                            <div className="flex flex-wrap items-center gap-1.5">
                                                <span
                                                    className={`inline-block rounded-md border px-2 py-0.5 text-[11px] font-semibold ${statusBadgeClass(order.status_unified)}`}
                                                >
                                                    {order.status_label}
                                                </span>
                                                {order.is_stuck && (
                                                    <span className="inline-flex items-center gap-1 rounded-md border border-rose-200 bg-rose-50 px-1.5 py-0.5 text-[10.5px] font-semibold text-danger tabular-nums">
                                                        <AlertTriangle className="h-3 w-3" />
                                                        Macet{" "}
                                                        {order.shipped_days}h
                                                    </span>
                                                )}
                                            </div>
                                            <p className="mt-0.5 text-[11px] text-text-muted">
                                                Asal: {order.status_raw}
                                            </p>
                                        </td>
                                        <td className="tabular-nums px-4 py-3 text-right">
                                            {canViewReports &&
                                            order.gross_amount !== null ? (
                                                <>
                                                    <p className="font-semibold text-text-primary">
                                                        {formatRupiah(
                                                            order.gross_amount,
                                                        )}
                                                    </p>
                                                    <p className="text-[11px] text-text-muted">
                                                        Bersih{" "}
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
                                            {order.airwaybill_number || "—"}
                                        </td>
                                        <td className="px-4 py-3 text-right">
                                            <div className="inline-flex flex-wrap justify-end gap-1.5">
                                                {order.status_unified ===
                                                    "ready_to_ship" && (
                                                    <>
                                                        <button
                                                            type="button"
                                                            onClick={() =>
                                                                setVerifyingOrder(
                                                                    order,
                                                                )
                                                            }
                                                            title="Scan Barcode / SKU sebelum kemas agar anti salah kirim"
                                                            className="inline-flex items-center gap-1 rounded-lg border border-teal-200 bg-teal-50 px-2.5 py-1 text-[11px] font-semibold text-teal-800 hover:bg-teal-100"
                                                        >
                                                            <ScanBarcode className="h-3 w-3" />
                                                            Cek Packing
                                                        </button>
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
                                                            className="inline-flex items-center gap-1 rounded-lg bg-navy px-2.5 py-1 text-[11px] font-semibold text-white hover:bg-navy-hover disabled:opacity-60"
                                                        >
                                                            <Truck className="h-3 w-3" />
                                                            {shippingId ===
                                                            order.id
                                                                ? "Memproses..."
                                                                : "Buat Resi"}
                                                        </button>
                                                    </>
                                                )}
                                                {order.status_unified ===
                                                    "ready_to_ship" &&
                                                    order.channel_code ===
                                                        "web_junso" &&
                                                    order.web_order_url && (
                                                        <a
                                                            href={
                                                                order.web_order_url
                                                            }
                                                            target="_blank"
                                                            rel="noreferrer"
                                                            className="inline-flex items-center gap-1 rounded-lg border border-indigo-200 bg-indigo-50/70 px-2.5 py-1 text-[11px] font-semibold text-navy hover:bg-navy hover:text-white"
                                                        >
                                                            <ExternalLink className="h-3 w-3" />
                                                            Buka di Web
                                                        </a>
                                                    )}
                                                {order.can_edit && (
                                                    <Link
                                                        href={`/orders/${order.id}?edit=1`}
                                                        className="inline-flex items-center gap-1 rounded-lg border border-border-subtle bg-surface px-2.5 py-1 text-[11px] font-semibold text-text-secondary hover:border-navy/35 hover:text-navy"
                                                    >
                                                        <Pencil className="h-3 w-3" />
                                                        Edit Data
                                                    </Link>
                                                )}
                                                <Link
                                                    href={`/orders/${order.id}`}
                                                    className="rounded-lg border border-border-subtle px-2.5 py-1 text-[11px] font-semibold text-text-primary hover:border-navy hover:text-navy"
                                                >
                                                    Rincian
                                                </Link>
                                                <RecordHistoryButton
                                                    type="pesanan"
                                                    id={order.id}
                                                />
                                            </div>
                                        </td>
                                    </tr>
                                ))
                            )}
                        </tbody>
                    </table>
                </div>

                {/* Daftar Mobile (< md): satu bidang putih dengan pemisah halus (Nomor & Status -> Detail -> Total & Waktu) */}
                <div className="overflow-hidden rounded-[10px] border border-border-subtle bg-surface md:hidden">
                    {orders.data.length === 0 ? (
                        <div className="p-8 text-center text-[14px] text-text-muted">
                            Belum ada pesanan pada filter ini.
                        </div>
                    ) : (
                        <div className="divide-y divide-border-subtle">
                        {orders.data.map((order) => (
                            <div
                                key={order.id}
                                className="p-4"
                            >
                                {/* Baris 1: Nomor pesanan + Status */}
                                <div className="flex items-start justify-between gap-2.5">
                                    <Link
                                        href={`/orders/${order.id}`}
                                        className="min-w-0 flex-1 break-all font-mono text-[14px] font-semibold text-navy hover:underline"
                                    >
                                        {order.order_number}
                                    </Link>
                                    <span
                                        className={`shrink-0 rounded-md border px-2 py-0.5 text-[12px] font-semibold ${statusBadgeClass(order.status_unified)}`}
                                    >
                                        {order.status_label}
                                    </span>
                                </div>

                                {/* Baris 2: Pembeli, jumlah item, kanal, kota, event, dan resi */}
                                <div className="mt-2 space-y-0.5">
                                    <p className="text-[14.5px] font-medium text-text-primary">
                                        {order.buyer_name} ·{" "}
                                        <span className="tabular-nums text-text-secondary">
                                            {order.items_count} barang
                                        </span>
                                    </p>
                                    <p className="text-[13px] text-text-muted">
                                        {order.channel_name} ·{" "}
                                        {order.shipping_city || "—"}
                                    </p>
                                    {order.event_name && (
                                        <p className="text-[12.5px] font-medium text-navy">
                                            Acara: {order.event_name}
                                        </p>
                                    )}
                                    {order.airwaybill_number && (
                                        <p className="break-all font-mono text-[12px] text-text-muted">
                                            Resi: {order.airwaybill_number}
                                        </p>
                                    )}
                                </div>

                                {/* Baris 3: Waktu dan Total */}
                                <div className="mt-2.5 flex flex-wrap items-baseline justify-between gap-2 text-[13px] tabular-nums">
                                    <span className="text-text-muted">
                                        {order.ordered_at
                                            ? formatDateTime(order.ordered_at)
                                            : "—"}
                                    </span>
                                    {canViewReports &&
                                        order.gross_amount !== null && (
                                            <span className="text-[15px] font-semibold text-text-primary">
                                                {formatRupiah(
                                                    order.gross_amount,
                                                )}
                                            </span>
                                        )}
                                </div>

                                {/* Aksi sentuh nyaman >= 44px */}
                                <div className="mt-3.5 flex flex-wrap gap-2">
                                    {order.status_unified ===
                                        "ready_to_ship" && (
                                        <>
                                            <button
                                                type="button"
                                                onClick={() =>
                                                    setVerifyingOrder(order)
                                                }
                                                className="inline-flex min-h-[44px] flex-1 items-center justify-center gap-1.5 rounded-lg border border-border-subtle bg-surface px-3 text-[13.5px] font-medium text-navy transition-colors hover:bg-surface-muted"
                                            >
                                                <ScanBarcode className="h-4 w-4 shrink-0" />
                                                Cek Packing
                                            </button>
                                            <button
                                                type="button"
                                                disabled={
                                                    shippingId === order.id
                                                }
                                                onClick={() =>
                                                    handleShip(order.id)
                                                }
                                                className="inline-flex min-h-[44px] flex-1 items-center justify-center gap-1.5 rounded-lg bg-navy px-3 text-[13.5px] font-medium text-white transition-colors hover:bg-navy-hover disabled:opacity-60"
                                            >
                                                <Truck className="h-4 w-4 shrink-0" />
                                                {shippingId === order.id
                                                    ? "Memproses..."
                                                    : "Buat Resi"}
                                            </button>
                                        </>
                                    )}
                                    {order.status_unified === "ready_to_ship" &&
                                        order.channel_code === "web_junso" &&
                                        order.web_order_url && (
                                            <a
                                                href={order.web_order_url}
                                                target="_blank"
                                                rel="noreferrer"
                                                className="inline-flex min-h-[44px] flex-1 items-center justify-center gap-1.5 rounded-lg border border-border-subtle bg-surface px-3 text-[13.5px] font-medium text-navy transition-colors hover:bg-surface-muted"
                                            >
                                                <ExternalLink className="h-4 w-4 shrink-0" />
                                                Buka di Web
                                            </a>
                                        )}
                                    {order.can_edit && (
                                        <Link
                                            href={`/orders/${order.id}?edit=1`}
                                            className="inline-flex min-h-[44px] flex-1 items-center justify-center gap-1.5 rounded-lg border border-border-subtle bg-surface px-3 text-[13.5px] font-medium text-text-primary transition-colors hover:bg-surface-muted"
                                        >
                                            <Pencil className="h-4 w-4 shrink-0" />
                                            Edit Data
                                        </Link>
                                    )}
                                    <Link
                                        href={`/orders/${order.id}`}
                                        className="inline-flex min-h-[44px] flex-1 items-center justify-center rounded-lg border border-border-subtle bg-surface px-3 text-[13.5px] font-medium text-text-primary transition-colors hover:bg-surface-muted"
                                    >
                                        Lihat Rincian
                                    </Link>
                                </div>
                            </div>
                        ))}
                        </div>
                    )}
                </div>

                <Pagination links={orders.links} lastPage={orders.last_page} />

                {showManualModal && (
                    <ManualOrderModal
                        channels={channelSummary}
                        skus={sellableSkus}
                        defaultChannelCode={
                            filters.channel === "offline_event"
                                ? "offline_event"
                                : undefined
                        }
                        onClose={() => setShowManualModal(false)}
                    />
                )}

                {showEventPanel && (
                    <EventSalePanel
                        skus={sellableSkus}
                        onClose={() => setShowEventPanel(false)}
                    />
                )}

                {showImportModal && (
                    <ImportMarketplaceCsvModal
                        channels={channelSummary}
                        onClose={() => setShowImportModal(false)}
                    />
                )}

                {verifyingOrder && (
                    <PackingVerifyModal
                        order={verifyingOrder}
                        shipping={shippingId === verifyingOrder.id}
                        onShip={() => {
                            const id = verifyingOrder.id;
                            setVerifyingOrder(null);
                            handleShip(id);
                        }}
                        onClose={() => setVerifyingOrder(null)}
                    />
                )}

                <PackingScanModal
                    open={showPackingScan}
                    onClose={() => setShowPackingScan(false)}
                    onVerified={() =>
                        router.reload({ only: ["orders", "statuses"] })
                    }
                />
            </div>
        </>
    );
}

function ManualOrderModal({
    channels,
    skus,
    defaultChannelCode,
    onClose,
}: {
    channels: ChannelSummaryItem[];
    skus: SellableSkuOption[];
    defaultChannelCode?: string;
    onClose: () => void;
}) {
    const defaultChannel =
        (defaultChannelCode
            ? channels.find((c) => c.code === defaultChannelCode)
            : undefined) ??
        channels.find((c) => c.code === "offline_event") ??
        channels.find((c) => c.code === "shopee") ??
        channels[0];

    const form = useForm({
        channel_id: defaultChannel?.id ?? 1,
        status:
            defaultChannel?.code === "offline_event"
                ? "completed"
                : "ready_to_ship",
        event_name: "",
        payment_method: "C.O.D",
        shipping_provider: "",
        ordered_at: new Date().toISOString().slice(0, 10),
        discount_amount: 0,
        buyer_name: "",
        buyer_phone: "",
        shipping_city: "",
        order_number: "",
        airwaybill_number: "",
        notes: "",
        items:
            skus.length > 0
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

    const selectedChannel = channels.find(
        (c) => c.id === Number(form.data.channel_id),
    );
    const isOfflineEvent = selectedChannel?.code === "offline_event";

    const subtotal = form.data.items.reduce(
        (sum, row) =>
            sum +
            Math.max(
                0,
                Math.max(0, row.unit_price) * Math.max(1, row.qty) -
                    Math.max(0, row.discount_amount || 0),
            ),
        0,
    );
    const totalUnits = form.data.items.reduce(
        (sum, row) => sum + Math.max(1, row.qty),
        0,
    );
    const grandTotal = Math.max(
        0,
        subtotal - Math.max(0, Number(form.data.discount_amount) || 0),
    );

    const addItemRow = () => {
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

    const removeItemRow = (index: number) => {
        if (form.data.items.length <= 1) return;
        form.setData(
            "items",
            form.data.items.filter((_, idx) => idx !== index),
        );
    };

    const updateItemRow = (
        index: number,
        patch: Partial<{
            master_sku_id: number;
            qty: number;
            unit_price: number;
            discount_amount: number;
        }>,
    ) => {
        const next = form.data.items.map((row, idx) =>
            idx === index ? { ...row, ...patch } : row,
        );
        form.setData("items", next);
    };

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        if (form.data.items.length === 0) return;
        form.post("/orders/manual", {
            preserveScroll: true,
            onSuccess: () => onClose(),
        });
    };

    const manualErr = Object.values(form.errors).filter(Boolean)[0];

    return (
        <SidePanel
            title="Catat Pesanan Toko / Event Acara"
            description="Catat pesanan Event/Acara, Shopee, TikTok Shop, atau Website agar stok dan omzet otomatis terhitung."
            onClose={onClose}
        >
            <div className="space-y-4">
                <form onSubmit={submit} className="space-y-3.5">
                    {manualErr && (
                        <div
                            role="alert"
                            className="rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-xs font-medium text-rose-800"
                        >
                            {manualErr}
                        </div>
                    )}
                    <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                        <div>
                            <label className="mb-1 block text-xs font-semibold text-text-primary">
                                Pilih Sumber / Toko
                            </label>
                            <select
                                value={form.data.channel_id}
                                onChange={(e) => {
                                    const nextId = Number(e.target.value);
                                    const ch = channels.find(
                                        (c) => c.id === nextId,
                                    );
                                    form.setData((prev) => ({
                                        ...prev,
                                        channel_id: nextId,
                                        status:
                                            ch?.code === "offline_event"
                                                ? "completed"
                                                : "ready_to_ship",
                                    }));
                                }}
                                className="w-full rounded-xl border border-border-subtle bg-surface px-3 py-2 text-xs outline-none focus:border-navy"
                            >
                                {channels.map((c) => (
                                    <option key={c.id} value={c.id}>
                                        {c.label}
                                    </option>
                                ))}
                            </select>
                        </div>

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
                                <option value="completed">
                                    Selesai, Langsung Terjual
                                </option>
                                <option value="ready_to_ship">
                                    Siap Dikemas
                                </option>
                                <option value="shipped">Dikirim</option>
                                <option value="unpaid">Belum Bayar</option>
                            </select>
                        </div>
                    </div>

                    <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
                        <div>
                            <label className="mb-1 block text-xs font-semibold text-text-primary">
                                No. Faktur # (Opsional)
                            </label>
                            <input
                                value={form.data.order_number}
                                onChange={(e) =>
                                    form.setData("order_number", e.target.value)
                                }
                                placeholder="Otomatis / SI.2026.12.00009"
                                className="w-full rounded-lg border border-border-subtle px-3 py-2 font-mono text-[14px] sm:text-[13px] outline-none focus:border-navy"
                            />
                        </div>
                        <div>
                            <label className="mb-1 block text-xs font-semibold text-text-primary">
                                Tgl. Faktur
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
                                Syarat Pembayaran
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
                                <option value="Transfer">Transfer Bank</option>
                                <option value="QRIS">QRIS</option>
                                <option value="Cash">Tunai / Cash</option>
                                <option value="EDC">Kartu / EDC</option>
                                <option value="Tempo">Tempo</option>
                            </select>
                        </div>
                    </div>

                    <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                        <div>
                            <label className="mb-1 block text-xs font-semibold text-text-primary">
                                Jasa Pengiriman (Kurir)
                            </label>
                            <input
                                list="accurate-courier-options"
                                value={form.data.shipping_provider}
                                onChange={(e) =>
                                    form.setData(
                                        "shipping_provider",
                                        e.target.value,
                                    )
                                }
                                placeholder="SPX / JNT / AnterAja Sameday / Lion Parcel"
                                className="w-full rounded-lg border border-border-subtle px-3 py-2 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                            />
                            <datalist id="accurate-courier-options">
                                <option value="SPX" />
                                <option value="JNT" />
                                <option value="AnterAja Sameday" />
                                <option value="Lion Parcel" />
                                <option value="SiCepat" />
                                <option value="GoSend" />
                            </datalist>
                        </div>
                        <div>
                            <label className="mb-1 block text-xs font-semibold text-text-primary">
                                Nama Event / Keterangan (Opsional)
                            </label>
                            <input
                                value={form.data.event_name}
                                onChange={(e) =>
                                    form.setData("event_name", e.target.value)
                                }
                                placeholder={
                                    isOfflineEvent
                                        ? "mis. Jakarta X Beauty / Booth"
                                        : "Catatan faktur pesanan"
                                }
                                className="w-full rounded-lg border border-border-subtle px-3 py-2 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                            />
                        </div>
                    </div>

                    {/* Daftar Produk Multi-Item */}
                    <div className="space-y-2 rounded-xl border border-border-subtle bg-surface-muted/40 p-3">
                        <div className="flex items-center justify-between gap-2">
                            <span className="text-xs font-semibold text-text-primary">
                                Produk Terjual ({form.data.items.length} jenis ·{" "}
                                {totalUnits} pcs)
                            </span>
                            <button
                                type="button"
                                onClick={addItemRow}
                                className="inline-flex items-center gap-1 rounded-lg border border-navy/20 bg-surface px-2.5 py-1 text-[11px] font-semibold text-navy hover:bg-navy hover:text-white"
                            >
                                <Plus className="h-3 w-3" />
                                Tambah Produk
                            </button>
                        </div>

                        <div className="space-y-2">
                            {form.data.items.map((item, idx) => (
                                <div
                                    key={idx}
                                    className="grid grid-cols-12 items-end gap-2 rounded-xl border border-border-subtle bg-surface p-2.5"
                                >
                                    <div className="col-span-12 sm:col-span-5">
                                        <label className="mb-1 block text-[10px] font-semibold text-text-muted">
                                            Kode dan Nama Barang
                                        </label>
                                        <select
                                            value={item.master_sku_id}
                                            onChange={(e) => {
                                                const id = Number(
                                                    e.target.value,
                                                );
                                                const found = skus.find(
                                                    (s) => s.id === id,
                                                );
                                                updateItemRow(idx, {
                                                    master_sku_id: id,
                                                    unit_price:
                                                        found?.price ?? 0,
                                                });
                                            }}
                                            className="w-full rounded-lg border border-border-subtle bg-surface px-2.5 py-1.5 text-xs outline-none focus:border-navy"
                                        >
                                            {skus.map((s) => (
                                                <option key={s.id} value={s.id}>
                                                    {s.accurate_code &&
                                                    s.accurate_code !== s.sku
                                                        ? `${s.accurate_code} (${s.sku})`
                                                        : s.sku}{" "}
                                                    — {s.name} (Stok{" "}
                                                    {s.stock_on_hand})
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
                                            max={999}
                                            required
                                            value={item.qty}
                                            onChange={(e) =>
                                                updateItemRow(idx, {
                                                    qty: Math.max(
                                                        1,
                                                        Number(
                                                            e.target.value,
                                                        ) || 1,
                                                    ),
                                                })
                                            }
                                            className="w-full rounded-lg border border-border-subtle px-2 py-1.5 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                                        />
                                    </div>
                                    <div className="col-span-8 sm:col-span-2">
                                        <label className="mb-1 block text-[10px] font-semibold text-text-muted">
                                            @Harga
                                        </label>
                                        <input
                                            type="number"
                                            min={0}
                                            value={item.unit_price}
                                            onChange={(e) =>
                                                updateItemRow(idx, {
                                                    unit_price: Math.max(
                                                        0,
                                                        Number(
                                                            e.target.value,
                                                        ) || 0,
                                                    ),
                                                })
                                            }
                                            className="w-full rounded-lg border border-border-subtle px-2 py-1.5 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                                        />
                                    </div>
                                    <div className="col-span-9 sm:col-span-2">
                                        <label className="mb-1 block text-[10px] font-semibold text-text-muted">
                                            Diskon
                                        </label>
                                        <input
                                            type="number"
                                            min={0}
                                            value={item.discount_amount}
                                            onChange={(e) =>
                                                updateItemRow(idx, {
                                                    discount_amount: Math.max(
                                                        0,
                                                        Number(
                                                            e.target.value,
                                                        ) || 0,
                                                    ),
                                                })
                                            }
                                            className="w-full rounded-lg border border-border-subtle px-2 py-1.5 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                                        />
                                    </div>
                                    <div className="col-span-3 flex justify-end sm:col-span-1">
                                        <button
                                            type="button"
                                            disabled={
                                                form.data.items.length <= 1
                                            }
                                            onClick={() => removeItemRow(idx)}
                                            aria-label="Hapus baris produk"
                                            className="inline-flex h-8 w-8 items-center justify-center rounded-lg border border-border-subtle text-text-muted hover:border-rose-200 hover:bg-rose-50 hover:text-rose-700 disabled:opacity-35"
                                        >
                                            <Trash2 className="h-3.5 w-3.5" />
                                        </button>
                                    </div>
                                </div>
                            ))}
                        </div>

                        <div className="flex flex-wrap items-center justify-between gap-2 pt-1 text-xs">
                            <div className="flex items-center gap-2">
                                <label className="text-[11px] font-semibold text-text-muted">
                                    Diskon Event (Rp):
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
                                    className="w-28 rounded-lg border border-border-subtle bg-surface px-2 py-1 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                                />
                            </div>
                            <p className="font-bold text-navy tabular-nums">
                                Total Bayar: {formatRupiah(grandTotal)} (
                                {totalUnits} pcs)
                            </p>
                        </div>
                    </div>

                    <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                        <div>
                            <label className="mb-1 block text-xs font-semibold text-text-primary">
                                Nama Pembeli *
                            </label>
                            <input
                                required
                                value={form.data.buyer_name}
                                onChange={(e) =>
                                    form.setData("buyer_name", e.target.value)
                                }
                                placeholder={
                                    isOfflineEvent
                                        ? "Nama pengunjung / Walk-in"
                                        : "Nama pembeli"
                                }
                                className="w-full rounded-lg border border-border-subtle px-3 py-2 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                            />
                        </div>
                        <div>
                            <label className="mb-1 block text-xs font-semibold text-text-primary">
                                No. WA (Opsional)
                            </label>
                            <input
                                value={form.data.buyer_phone}
                                onChange={(e) =>
                                    form.setData("buyer_phone", e.target.value)
                                }
                                placeholder="0812..."
                                inputMode="tel"
                                autoComplete="tel"
                                className="min-h-[44px] w-full rounded-lg border border-border-subtle px-3 py-2 text-[16px] sm:min-h-0 sm:text-[13px] outline-none focus:border-navy"
                            />
                        </div>
                    </div>

                    <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                        <div>
                            <label className="mb-1 block text-[13.5px] font-medium text-text-primary sm:text-xs sm:font-semibold">
                                {isOfflineEvent
                                    ? "Lokasi / Kota Event"
                                    : "Kota Tujuan"}
                            </label>
                            <input
                                value={form.data.shipping_city}
                                onChange={(e) =>
                                    form.setData(
                                        "shipping_city",
                                        e.target.value,
                                    )
                                }
                                placeholder="Jakarta Selatan"
                                className="min-h-[44px] w-full rounded-lg border border-border-subtle px-3 py-2 text-[16px] sm:min-h-0 sm:text-[13px] outline-none focus:border-navy"
                            />
                        </div>
                        <div>
                            <label className="mb-1 block text-[13.5px] font-medium text-text-primary sm:text-xs sm:font-semibold">
                                {isOfflineEvent
                                    ? "Catatan / Nama SPG (Opsional)"
                                    : "No. Resi (Opsional)"}
                            </label>
                            {isOfflineEvent ? (
                                <input
                                    value={form.data.notes}
                                    onChange={(e) =>
                                        form.setData("notes", e.target.value)
                                    }
                                    placeholder="Booth A12 / Promo bundle"
                                    className="min-h-[44px] w-full rounded-lg border border-border-subtle px-3 py-2 text-[16px] sm:min-h-0 sm:text-[13px] outline-none focus:border-navy"
                                />
                            ) : (
                                <input
                                    value={form.data.airwaybill_number}
                                    onChange={(e) =>
                                        form.setData(
                                            "airwaybill_number",
                                            e.target.value,
                                        )
                                    }
                                    placeholder="SPX / J&T / Resi"
                                    className="min-h-[44px] w-full rounded-lg border border-border-subtle px-3 py-2 font-mono text-[16px] sm:min-h-0 sm:text-[13px] outline-none focus:border-navy"
                                />
                            )}
                        </div>
                    </div>

                    <div className="flex flex-wrap justify-end gap-2 pt-3">
                        <button
                            type="button"
                            onClick={onClose}
                            className="inline-flex min-h-[48px] flex-1 items-center justify-center rounded-lg border border-border-subtle px-4 text-[14.5px] font-medium text-text-secondary hover:bg-surface-muted hover:text-text-primary sm:min-h-0 sm:h-10 sm:flex-none sm:text-[13.5px]"
                        >
                            Batal
                        </button>
                        <button
                            type="submit"
                            disabled={form.processing || form.data.items.length === 0}
                            className="inline-flex min-h-[48px] flex-1 items-center justify-center rounded-lg bg-navy px-5 text-[14.5px] font-medium text-white hover:bg-navy-hover disabled:opacity-60 sm:min-h-0 sm:h-10 sm:flex-none sm:text-[13.5px]"
                        >
                            {form.processing ? "Menyimpan..." : "Simpan Order"}
                        </button>
                    </div>
                </form>
            </div>
        </SidePanel>
    );
}

function ImportMarketplaceCsvModal({
    channels,
    onClose,
}: {
    channels: ChannelSummaryItem[];
    onClose: () => void;
}) {
    const defaultChannel =
        channels.find((c) => c.code === "shopee") ?? channels[0];
    const form = useForm<{ channel_id: number; csv_file: File | null }>({
        channel_id: defaultChannel?.id ?? 1,
        csv_file: null,
    });

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        form.post("/orders/import-csv", {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: () => onClose(),
        });
    };

    const importErr = Object.values(form.errors).filter(Boolean)[0];

    return (
        <SidePanel
            title="Impor Pesanan Shopee, TikTok, atau Excel"
            description="Mendukung ekspor Excel/CSV dari Shopee, TikTok Shop, dan Faktur Penjualan (.xlsx)."
            onClose={onClose}
        >
            <form onSubmit={submit} className="space-y-4">
                {importErr && (
                    <div
                        role="alert"
                        className="rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-xs font-medium text-rose-800"
                    >
                        {importErr}
                    </div>
                )}
                <div>
                    <label className="mb-1 block text-xs font-semibold text-text-primary">
                        Pilih Kanal Asal Order
                    </label>
                    <select
                        value={form.data.channel_id}
                        onChange={(e) =>
                            form.setData("channel_id", Number(e.target.value))
                        }
                        className="w-full rounded-lg border border-border-subtle bg-surface px-3 py-2 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                    >
                        {channels.map((c) => (
                            <option key={c.id} value={c.id}>
                                {c.label}
                            </option>
                        ))}
                    </select>
                </div>

                <div>
                    <div className="mb-1.5 flex items-center justify-between">
                        <label className="text-xs font-semibold text-text-primary">
                            Unggah File Excel atau CSV
                        </label>
                        <a
                            href="/orders/template-csv"
                            className="inline-flex items-center gap-1 text-[11px] font-semibold text-navy hover:underline"
                        >
                            <Download className="h-3 w-3" />
                            Unduh Contoh Excel
                        </a>
                    </div>
                    <input
                        type="file"
                        accept=".xlsx,.csv,.txt"
                        required
                        onChange={(e) =>
                            form.setData(
                                "csv_file",
                                e.target.files?.[0] ?? null,
                            )
                        }
                        className="w-full rounded-lg border border-border-subtle bg-surface-muted/40 px-3 py-2 text-[14px] sm:text-[13px]"
                    />
                    {form.errors.csv_file && (
                        <p className="mt-1 text-xs font-medium text-danger">
                            {form.errors.csv_file}
                        </p>
                    )}
                </div>

                <div className="flex justify-end gap-2 pt-1">
                    <button
                        type="button"
                        onClick={onClose}
                        className="rounded-xl border border-border-subtle px-4 py-2 text-xs font-semibold text-text-muted hover:text-text-primary"
                    >
                        Batal
                    </button>
                    <button
                        type="submit"
                        disabled={form.processing}
                        className="rounded-xl bg-navy px-4 py-2 text-xs font-semibold text-white hover:bg-navy-hover disabled:opacity-60"
                    >
                        {form.processing ? "Mengimpor..." : "Impor Pesanan"}
                    </button>
                </div>
            </form>
        </SidePanel>
    );
}

function ChannelCardBody({
    label,
    color,
    orders,
    units,
    ready,
    gross,
}: {
    label: string;
    color: string;
    orders: number;
    units: number;
    ready: number;
    gross: number | null;
}) {
    return (
        <>
            <div className="flex flex-wrap items-center justify-between gap-1.5">
                <span className="flex min-w-0 items-center gap-2 text-[13px] font-medium text-text-primary">
                    <span
                        className="h-2 w-2 shrink-0 rounded-full"
                        style={{ backgroundColor: color }}
                    />
                    <span className="truncate">{label}</span>
                </span>
                {ready > 0 && (
                    <span className="shrink-0 rounded-md bg-amber-50 px-1.5 py-0.5 text-[11px] font-medium text-amber-800 tabular-nums ring-1 ring-amber-200/70">
                        {ready} siap kemas
                    </span>
                )}
            </div>
            <p className="mt-2 text-[17px] font-semibold tracking-tight text-text-primary tabular-nums sm:mt-2.5 sm:text-xl">
                {orders.toLocaleString("id-ID")}
                <span className="ml-1 text-xs font-normal text-text-muted">
                    pesanan · {units.toLocaleString("id-ID")} pcs
                </span>
            </p>
            {gross !== null && (
                <p className="mt-0.5 text-xs text-text-muted tabular-nums">
                    {formatRupiah(gross)}
                </p>
            )}
        </>
    );
}

function playScanBeep(ok: boolean) {
    try {
        const AudioCtx =
            window.AudioContext ||
            (window as unknown as { webkitAudioContext?: typeof AudioContext })
                .webkitAudioContext;
        if (!AudioCtx) return;
        const ctx = new AudioCtx();
        const osc = ctx.createOscillator();
        const gain = ctx.createGain();
        osc.type = ok ? "sine" : "sawtooth";
        osc.frequency.value = ok ? 880 : 240;
        gain.gain.value = 0.08;
        osc.connect(gain);
        gain.connect(ctx.destination);
        osc.start();
        osc.stop(ctx.currentTime + (ok ? 0.1 : 0.22));
    } catch {
        // Browser memblokir Web Audio sebelum interaksi — abaikan aman.
    }
}

function PackingVerifyModal({
    order,
    shipping,
    onShip,
    onClose,
}: {
    order: OrderRow;
    shipping: boolean;
    onShip: () => void;
    onClose: () => void;
}) {
    const items = order.items ?? [];
    const [counts, setCounts] = useState<Record<number, number>>(() =>
        Object.fromEntries(items.map((it) => [it.id, 0])),
    );
    const [scanInput, setScanInput] = useState("");
    const [feedback, setFeedback] = useState<{
        ok: boolean;
        text: string;
    } | null>(null);
    const [cameraOn, setCameraOn] = useState(false);
    const [cameraError, setCameraError] = useState<string | null>(null);
    const videoRef = useRef<HTMLVideoElement | null>(null);
    const inputRef = useRef<HTMLInputElement | null>(null);
    const countsRef = useRef(counts);
    countsRef.current = counts;

    const totalRequired = items.reduce((s, it) => s + it.qty, 0);
    const totalScanned = items.reduce((s, it) => s + (counts[it.id] ?? 0), 0);
    const allVerified = totalRequired > 0 && totalScanned >= totalRequired;

    const handleCode = (raw: string) => {
        const code = raw.trim().toUpperCase();
        if (!code) return;
        const latestCounts = countsRef.current;
        const match = items.find(
            (it) =>
                (it.sku.trim().toUpperCase() === code ||
                    it.sku.trim().toUpperCase().includes(code)) &&
                (latestCounts[it.id] ?? 0) < it.qty,
        );
        if (!match) {
            const alreadyFull = items.find(
                (it) => it.sku.trim().toUpperCase() === code,
            );
            playScanBeep(false);
            setFeedback({
                ok: false,
                text: alreadyFull
                    ? `SKU ${alreadyFull.sku} sudah lengkap (${alreadyFull.qty}/${alreadyFull.qty}).`
                    : `SKU "${code}" tidak cocok dengan isi pesanan ini!`,
            });
            return;
        }
        playScanBeep(true);
        const nextCount = (latestCounts[match.id] ?? 0) + 1;
        countsRef.current = { ...latestCounts, [match.id]: nextCount };
        setCounts((prev) => ({ ...prev, [match.id]: (prev[match.id] ?? 0) + 1 }));
        setFeedback({
            ok: true,
            text: `Cocok: ${match.sku} (${nextCount}/${match.qty})`,
        });
    };
    const handleCodeRef = useRef(handleCode);
    handleCodeRef.current = handleCode;

    useEffect(() => {
        if (!cameraOn) return;
        let stream: MediaStream | null = null;
        let timer: number | null = null;
        let stopped = false;

        const startCamera = async () => {
            setCameraError(null);
            const DetectorCtor = (
                window as unknown as {
                    BarcodeDetector?: new (opts: { formats: string[] }) => {
                        detect: (
                            src: HTMLVideoElement,
                        ) => Promise<Array<{ rawValue: string }>>;
                    };
                }
            ).BarcodeDetector;
            if (!navigator.mediaDevices?.getUserMedia) {
                setCameraError(
                    "Browser tidak mengizinkan akses kamera. Gunakan scanner USB atau ketik kode SKU.",
                );
                setCameraOn(false);
                return;
            }
            if (!DetectorCtor) {
                setCameraError(
                    "Browser ini belum mendukung BarcodeDetector kamera. Gunakan scanner USB / ketik SKU manual di kolom atas.",
                );
                setCameraOn(false);
                return;
            }
            try {
                stream = await navigator.mediaDevices.getUserMedia({
                    video: { facingMode: "environment" },
                });
                if (stopped) {
                    stream.getTracks().forEach((t) => t.stop());
                    return;
                }
                if (videoRef.current) {
                    videoRef.current.srcObject = stream;
                    await videoRef.current.play();
                }
                const detector = new DetectorCtor({
                    formats: [
                        "code_128",
                        "ean_13",
                        "ean_8",
                        "qr_code",
                        "code_39",
                    ],
                });
                let lastCode = "";
                let lastAt = 0;
                timer = window.setInterval(async () => {
                    if (!videoRef.current || stopped) return;
                    try {
                        const found = await detector.detect(videoRef.current);
                        const val = found[0]?.rawValue?.trim();
                        if (
                            val &&
                            (val !== lastCode || Date.now() - lastAt > 1800)
                        ) {
                            lastCode = val;
                            lastAt = Date.now();
                            handleCodeRef.current(val);
                        }
                    } catch {
                        // Frame belum siap.
                    }
                }, 450);
            } catch {
                setCameraError(
                    "Tidak dapat membuka kamera. Pastikan izin kamera aktif atau gunakan scanner USB.",
                );
                setCameraOn(false);
            }
        };

        void startCamera();
        return () => {
            stopped = true;
            if (timer !== null) window.clearInterval(timer);
            if (stream) stream.getTracks().forEach((t) => t.stop());
        };
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [cameraOn]);

    useModalBehavior(true, onClose);

    return (
        <div
            role="dialog"
            aria-modal="true"
            aria-label="Verifikasi Packing"
            onClick={(e) => {
                if (e.target === e.currentTarget) onClose();
            }}
            className="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/55 p-3 sm:p-4"
        >
            <div className="max-h-[92dvh] w-full max-w-lg space-y-4 overflow-y-auto rounded-[12px] border border-border-subtle bg-surface p-5 shadow-lg">
                <div className="flex items-start justify-between gap-3 border-b border-border-subtle pb-3">
                    <div>
                        <p className="inline-flex items-center gap-1.5 text-[11px] font-semibold text-teal-700 uppercase">
                            <ScanBarcode className="h-3.5 w-3.5" />
                            Verifikasi Packing Anti Salah Kirim
                        </p>
                        <h2 className="mt-0.5 font-mono text-base font-bold text-navy">
                            {order.order_number}
                        </h2>
                        <p className="text-xs text-text-muted">
                            {order.buyer_name} · {order.channel_name}
                        </p>
                    </div>
                    <button
                        type="button"
                        onClick={onClose}
                        aria-label="Tutup verifikasi packing"
                        className="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-lg text-text-muted hover:bg-surface-muted hover:text-text-primary sm:h-8 sm:w-8"
                    >
                        <X className="h-4 w-4" />
                    </button>
                </div>

                {/* Input Scan USB / Manual + Tombol Kamera */}
                <form
                    onSubmit={(e) => {
                        e.preventDefault();
                        handleCode(scanInput);
                        setScanInput("");
                        inputRef.current?.focus();
                    }}
                    className="flex flex-wrap gap-2"
                >
                    <input
                        ref={inputRef}
                        value={scanInput}
                        onChange={(e) => setScanInput(e.target.value)}
                        placeholder="Scan barcode USB atau ketik kode SKU lalu Enter..."
                        className="min-w-0 flex-1 rounded-lg border border-border-subtle bg-surface px-3 py-2 font-mono text-[14px] sm:text-[13px] outline-none focus:border-navy"
                    />
                    <button
                        type="submit"
                        className="rounded-xl bg-navy px-3.5 py-2 text-xs font-semibold text-white hover:bg-navy-hover"
                    >
                        Cek
                    </button>
                    <button
                        type="button"
                        onClick={() => setCameraOn((v) => !v)}
                        className={`inline-flex items-center gap-1 rounded-xl border px-3 py-2 text-xs font-semibold ${
                            cameraOn
                                ? "border-rose-200 bg-rose-50 text-rose-700"
                                : "border-border-subtle bg-surface text-text-primary hover:bg-surface-muted"
                        }`}
                    >
                        <Camera className="h-3.5 w-3.5" />
                        {cameraOn ? "Tutup Kamera" : "Kamera"}
                    </button>
                </form>

                {cameraOn && (
                    <div className="overflow-hidden rounded-xl border border-border-subtle bg-black">
                        <video
                            ref={videoRef}
                            playsInline
                            muted
                            className="h-44 w-full object-cover"
                        />
                    </div>
                )}

                {cameraError && (
                    <p className="rounded-xl border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-900">
                        {cameraError}
                    </p>
                )}

                {feedback && (
                    <p
                        className={`rounded-xl border px-3 py-2 text-xs font-semibold ${
                            feedback.ok
                                ? "border-emerald-200 bg-emerald-50 text-emerald-800"
                                : "border-rose-200 bg-rose-50 text-rose-700"
                        }`}
                    >
                        {feedback.text}
                    </p>
                )}

                {/* Progress Bar dan Daftar Item */}
                <div className="space-y-2">
                    <div className="flex items-center justify-between text-xs font-semibold">
                        <span>Progress Verifikasi</span>
                        <span className="tabular-nums text-navy">
                            {totalScanned} / {totalRequired} pcs
                        </span>
                    </div>
                    <div className="h-2 w-full overflow-hidden rounded-full bg-surface-muted">
                        <div
                            className={`h-full transition-all ${allVerified ? "bg-emerald-600" : "bg-navy"}`}
                            style={{
                                width: `${totalRequired > 0 ? Math.min(100, Math.round((totalScanned / totalRequired) * 100)) : 0}%`,
                            }}
                        />
                    </div>

                    <div className="divide-y divide-border-subtle rounded-xl border border-border-subtle">
                        {items.map((it) => {
                            const done = counts[it.id] ?? 0;
                            const complete = done >= it.qty;
                            return (
                                <div
                                    key={it.id}
                                    className={`flex items-center justify-between gap-2 px-3 py-2.5 text-xs ${complete ? "bg-emerald-50/60" : ""}`}
                                >
                                    <div className="min-w-0">
                                        <p className="font-mono font-semibold text-navy">
                                            {it.sku}
                                        </p>
                                        <p className="truncate text-[11px] text-text-muted">
                                            {it.product_name}
                                        </p>
                                    </div>
                                    <div className="flex shrink-0 items-center gap-2">
                                        <span
                                            className={`tabular-nums rounded-full border px-2 py-0.5 text-[11px] font-bold ${
                                                complete
                                                    ? "border-emerald-200 bg-emerald-100 text-emerald-800"
                                                    : "border-border-subtle bg-surface-muted text-text-primary"
                                            }`}
                                        >
                                            {done} / {it.qty}
                                        </span>
                                        {!complete && (
                                            <button
                                                type="button"
                                                onClick={() =>
                                                    handleCode(it.sku)
                                                }
                                                className="rounded-lg border border-border-subtle bg-surface px-2 py-1 text-[11px] font-semibold text-navy hover:border-navy"
                                            >
                                                +1
                                            </button>
                                        )}
                                    </div>
                                </div>
                            );
                        })}
                    </div>
                </div>

                {allVerified && (
                    <div className="flex items-center gap-2 rounded-xl border border-emerald-200 bg-emerald-50 px-3 py-2.5 text-xs font-semibold text-emerald-800">
                        <CheckCircle2 className="h-4 w-4 shrink-0" />
                        Semua barang sudah cocok 100%! Paket siap dicetak
                        resinya.
                    </div>
                )}

                <div className="flex flex-wrap justify-end gap-2 pt-1">
                    <Link
                        href={`/orders/packing-slip?ids=${order.id}`}
                        className="inline-flex h-9 items-center gap-1.5 rounded-xl border border-border-subtle px-3 text-xs font-semibold text-text-primary hover:bg-surface-muted"
                    >
                        <Printer className="h-3.5 w-3.5" />
                        Cetak Slip
                    </Link>
                    <button
                        type="button"
                        onClick={onClose}
                        className="h-9 rounded-xl border border-border-subtle px-3.5 text-xs font-semibold text-text-muted hover:text-text-primary"
                    >
                        Tutup
                    </button>
                    <button
                        type="button"
                        disabled={!allVerified || shipping}
                        onClick={onShip}
                        className="inline-flex h-9 items-center gap-1.5 rounded-xl bg-emerald-700 px-4 text-xs font-semibold text-white hover:bg-emerald-800 disabled:opacity-50"
                    >
                        <Truck className="h-3.5 w-3.5" />
                        {shipping ? "Memproses..." : "Buat Resi Sekarang"}
                    </button>
                </div>
            </div>
        </div>
    );
}
