import { Head, router, useForm, usePage } from "@inertiajs/react";
import {
    AlertTriangle,
    CheckCircle2,
    ClipboardList,
    PackageCheck,
    Plus,
    RefreshCw,
    ShieldCheck,
    Trash2,
    TrendingDown,
    X,
} from "lucide-react";
import { useState } from "react";
import { useAccess } from "@/components/activity-feed";
import { useConfirmDialog } from "@/components/confirm-dialog";
import { PageHeader, SectionCard, Tabs } from "@/components/ui";
import { useModalBehavior } from "@/hooks/use-modal-behavior";
import { RecordHistoryButton } from "@/components/record-history";
import { WarehouseStockPanel } from "@/components/warehouse/warehouse-stock-panel";
import type {
    ValuationReportData,
    WarehouseStockData,
} from "@/components/warehouse/warehouse-stock-panel";
import { CheckoutPanel } from "@/components/warehouse/checkout-panel";
import { EventPanel } from "@/components/warehouse/event-panel";
import type { EventData } from "@/components/warehouse/event-panel";
import type { CheckoutData } from "@/components/warehouse/checkout-panel";
import { formatDateTime, formatRupiah } from "@/lib/format";
import type { SharedProps } from "@/types";

type PoItem = {
    id: number;
    master_sku_id: number;
    sku: string;
    name: string;
    qty_ordered: number;
    qty_received: number;
    unit_cost: number | null;
    batch_code: string | null;
    expired_at: string | null;
};

type PoRow = {
    id: number;
    po_number: string;
    supplier_name: string;
    status: string;
    expected_date: string | null;
    received_at: string | null;
    total_cost: number | null;
    note: string | null;
    creator_name: string;
    receiver_name: string | null;
    items: PoItem[];
};

type BatchRow = {
    id: number;
    sku: string;
    name: string;
    batch_code: string;
    expired_at: string | null;
    days_left: number | null;
    is_expired: boolean;
    is_expiring_soon: boolean;
    qty_initial: number;
    qty_remaining: number;
    received_at: string | null;
};

type OpnameItem = {
    id: number;
    master_sku_id: number;
    sku: string;
    name: string;
    system_qty: number;
    physical_qty: number | null;
    variance: number;
    variance_value: number | null;
    reason: string | null;
};

type OpnameRow = {
    id: number;
    opname_number: string;
    status: string;
    note: string | null;
    creator_name: string;
    submitter_name: string | null;
    approver_name: string | null;
    submitted_at: string | null;
    approved_at: string | null;
    created_at: string | null;
    items: OpnameItem[];
};

type SkuOpt = {
    id: number;
    sku: string;
    name: string;
    stock_on_hand: number;
    cost_price: number | null;
};

type RestockRow = {
    master_sku_id: number;
    sku: string;
    name: string;
    effective_stock: number;
    safety_buffer: number;
    sold_30d: number;
    avg_daily_sales: number;
    days_of_inventory: number | null;
    estimated_stockout_date: string | null;
    suggested_po_qty: number;
    urgency: "critical" | "warning" | "safe" | "idle";
    cost_price: number | null;
};

type WarehouseProps = SharedProps & {
    canManageErp: boolean;
    webOverview?: {
        source_url: string;
        connection_label?: string;
        connection_ok?: boolean;
        failed_logs_24h?: number;
        last_synced_at?: string | null;
        web_stock_total: number;
        warehouse_sellable_stock: number;
        listings_count: number;
    };
    purchaseOrders: PoRow[];
    stockBatches: BatchRow[];
    stockOpnames: OpnameRow[];
    skuOptions: SkuOpt[];
    restockRecommendations?: RestockRow[];
    warehouseStock?: WarehouseStockData;
    valuationReport?: ValuationReportData;
    canManageStock?: boolean;
    canInputStock?: boolean;
    checkoutData?: CheckoutData;
    canCheckout?: boolean;
    eventData?: EventData;
    canManageEvents?: boolean;
};

export default function WarehouseErpIndex() {
    const {
        canManageErp,
        webOverview,
        purchaseOrders,
        stockBatches,
        stockOpnames,
        skuOptions,
        restockRecommendations = [],
        warehouseStock,
        valuationReport,
        canManageStock = false,
        canInputStock = false,
        checkoutData,
        canCheckout = false,
        eventData,
        canManageEvents = false,
    } = usePage<WarehouseProps>().props;

    const [activeTab, setActiveTab] = useState<
        "gudang" | "acara" | "checkout" | "po" | "batches" | "opname"
    >(warehouseStock ? "gudang" : "po");
    const [showCreatePo, setShowCreatePo] = useState(false);
    const [poPreset, setPoPreset] = useState<{
        master_sku_id: number;
        qty_ordered: number;
        unit_cost: number;
    } | null>(null);
    const [receivingPo, setReceivingPo] = useState<PoRow | null>(null);
    const [countingOpname, setCountingOpname] = useState<OpnameRow | null>(
        null,
    );
    const [busyId, setBusyId] = useState<string | null>(null);
    const { guard } = useAccess();
    const confirmDialog = useConfirmDialog();

    const runWebSync = (mode: "pull" | "push") => {
        const endpoint =
            mode === "pull" ? "/orders/sync-all" : "/inventory/push-all-web";
        router.post(
            endpoint,
            {},
            {
                preserveScroll: true,
                onStart: () => setBusyId(`web-${mode}`),
                onFinish: () => setBusyId(null),
            },
        );
    };

    const expiringCount = stockBatches.filter(
        (b) => b.is_expired || b.is_expiring_soon,
    ).length;

    const startOpname = () => {
        router.post(
            "/warehouse/opnames",
            {},
            {
                preserveScroll: true,
                onStart: () => setBusyId("create-opname"),
                onFinish: () => setBusyId(null),
            },
        );
    };

    const approveOpname = async (id: number, label: string) => {
        const ok = await confirmDialog.ask({
            title: "Setujui Stock Opname",
            message: `Setujui Stock Opname ${label}? Selisih stok akan langsung mengubah stok gudang dan tersinkron ke semua toko.`,
            confirmLabel: "Setujui Opname",
        });
        if (!ok) return;
        router.post(
            `/warehouse/opnames/${id}/approve`,
            {},
            {
                preserveScroll: true,
                onStart: () => setBusyId(`approve-${id}`),
                onFinish: () => setBusyId(null),
            },
        );
    };

    return (
        <>
            <Head title="Gudang Maklon" />
            {confirmDialog.dialog}

            <div className="space-y-4 sm:space-y-6">
                <PageHeader
                    title="Gudang Maklon"
                    description={
                        canManageErp
                            ? "Kelola Purchase Order ke maklon, pantau tanggal kedaluwarsa BPOM, dan setujui Stock Opname agar stok tersinkron ke semua toko."
                            : "Terima barang PO dari maklon beserta nomor batch dan tanggal kedaluwarsa, lalu laporkan hitung fisik Stock Opname."
                    }
                    actions={
                        canManageErp ? (
                            <>
                                <button
                                    type="button"
                                    disabled={busyId !== null}
                                    onClick={startOpname}
                                    className="inline-flex h-11 items-center justify-center gap-1.5 rounded-lg border border-border-subtle bg-surface px-3.5 text-[13.5px] font-medium text-text-primary transition-colors duration-150 hover:bg-surface-muted disabled:opacity-60 sm:h-9"
                                >
                                    <ClipboardList className="h-4 w-4" />
                                    {busyId === "create-opname"
                                        ? "Membuat..."
                                        : "Mulai Stock Opname"}
                                </button>
                                <button
                                    type="button"
                                    onClick={() => {
                                        setPoPreset(null);
                                        setShowCreatePo(true);
                                    }}
                                    className="inline-flex h-11 items-center justify-center gap-1.5 rounded-lg bg-navy px-3.5 text-[13.5px] font-medium text-white transition-colors duration-150 hover:bg-navy-hover sm:h-9"
                                >
                                    <Plus className="h-4 w-4" />
                                    Buat PO Maklon
                                </button>
                            </>
                        ) : undefined
                    }
                />

                {webOverview && (
                    <div className="flex flex-wrap items-center justify-between gap-3 rounded-[10px] border border-border-subtle bg-surface px-4 py-3.5 text-[13px] sm:px-5">
                        <div className="flex flex-wrap items-center gap-x-4 gap-y-1 text-text-muted">
                            <span className="font-semibold text-text-primary">
                                Website junso.id
                            </span>
                            <span className="tabular-nums text-text-primary">
                                Stok Web Aktif:{" "}
                                <strong>
                                    {webOverview.web_stock_total.toLocaleString(
                                        "id-ID",
                                    )}{" "}
                                    pcs
                                </strong>{" "}
                                ({webOverview.listings_count} SKU)
                            </span>
                            <span className="tabular-nums text-text-primary">
                                Stok Gudang Jual:{" "}
                                <strong className="text-navy">
                                    {webOverview.warehouse_sellable_stock.toLocaleString(
                                        "id-ID",
                                    )}{" "}
                                    pcs
                                </strong>
                            </span>
                        </div>

                        <div className="flex flex-wrap items-center gap-2">
                            {canManageErp && (
                                <button
                                    type="button"
                                    disabled={busyId !== null}
                                    onClick={() => runWebSync("push")}
                                    className="inline-flex min-h-[44px] items-center gap-1.5 rounded-lg bg-navy px-3.5 text-[13.5px] font-medium text-white transition-colors duration-150 hover:bg-navy-hover disabled:opacity-60 sm:min-h-0 sm:h-8 sm:px-3 sm:text-[12.5px]"
                                >
                                    <RefreshCw
                                        className={`h-3.5 w-3.5 ${busyId === "web-push" ? "animate-spin" : ""}`}
                                    />
                                    {busyId === "web-push"
                                        ? "Mengirim..."
                                        : "Kirim Stok Gudang ke Web"}
                                </button>
                            )}
                        </div>
                    </div>
                )}

                {expiringCount > 0 && (
                    <div className="flex flex-wrap items-center justify-between gap-2 rounded-[10px] border border-amber-200 bg-amber-50 px-4 py-3 text-xs text-amber-900">
                        <div className="flex items-center gap-2">
                            <AlertTriangle className="h-4 w-4 shrink-0 text-amber-600" />
                            <span>
                                Perhatian FEFO: Ada{" "}
                                <strong>{expiringCount} batch produk</strong>{" "}
                                yang sudah kedaluwarsa atau mendekati 90 hari
                                expired.
                            </span>
                        </div>
                        <button
                            type="button"
                            onClick={() => setActiveTab("batches")}
                            className="inline-flex min-h-[44px] items-center rounded-lg bg-amber-600 px-3.5 text-[13px] font-semibold text-white hover:bg-amber-700 sm:min-h-0 sm:h-8 sm:px-3 sm:text-[11.5px]"
                        >
                            Lihat Batch
                        </button>
                    </div>
                )}

                {restockRecommendations.length > 0 && (
                    <SectionCard
                        title="Prediksi Stok Habis dan Saran Restock"
                        subtitle="Sisa hari stok dari transaksi lunas 30 hari terakhir, target cadangan 45 hari."
                    >
                        <div className="grid grid-cols-1 gap-2.5 sm:grid-cols-2 xl:grid-cols-3">
                            {restockRecommendations.slice(0, 6).map((r) => {
                                const badgeCls =
                                    r.urgency === "critical"
                                        ? "border-rose-200 bg-rose-50 text-rose-700"
                                        : r.urgency === "warning"
                                          ? "border-amber-200 bg-amber-50 text-amber-800"
                                          : "border-emerald-200 bg-emerald-50 text-emerald-700";
                                return (
                                    <div
                                        key={r.master_sku_id}
                                        className="flex flex-col justify-between rounded-xl border border-border-subtle bg-surface-muted/35 p-3.5 text-xs"
                                    >
                                        <div>
                                            <div className="flex items-start justify-between gap-2">
                                                <span className="font-mono font-semibold text-navy">
                                                    {r.sku}
                                                </span>
                                                <span
                                                    className={`inline-flex shrink-0 items-center gap-1 rounded-full border px-2 py-0.5 text-[10px] font-semibold ${badgeCls}`}
                                                >
                                                    <TrendingDown className="h-3 w-3" />
                                                    {r.days_of_inventory !==
                                                    null
                                                        ? `Habis ±${r.days_of_inventory} hari`
                                                        : "Di bawah buffer"}
                                                </span>
                                            </div>
                                            <p className="mt-1 line-clamp-2 text-[14px] font-semibold text-text-primary sm:text-[13px]">
                                                {r.name}
                                            </p>
                                            <p className="mt-1 text-[12.5px] text-text-muted tabular-nums sm:text-[11.5px]">
                                                Stok:{" "}
                                                <strong className="text-text-primary">
                                                    {r.effective_stock} pcs
                                                </strong>{" "}
                                                · Terjual 30h: {r.sold_30d} pcs
                                                ({r.avg_daily_sales}/hr)
                                            </p>
                                        </div>
                                        <div className="mt-2.5 flex items-center justify-between gap-2 border-t border-border-subtle/70 pt-2">
                                            <span className="text-[11px] font-semibold text-navy tabular-nums">
                                                {r.suggested_po_qty > 0
                                                    ? `Saran PO: +${r.suggested_po_qty} pcs`
                                                    : "Stok masih cukup"}
                                            </span>
                                            {canManageErp &&
                                                r.suggested_po_qty > 0 && (
                                                    <button
                                                        type="button"
                                                        onClick={() => {
                                                            setPoPreset({
                                                                master_sku_id:
                                                                    r.master_sku_id,
                                                                qty_ordered:
                                                                    r.suggested_po_qty,
                                                                unit_cost:
                                                                    r.cost_price ??
                                                                    0,
                                                            });
                                                            setShowCreatePo(
                                                                true,
                                                            );
                                                        }}
                                                        className="inline-flex min-h-[40px] items-center rounded-lg bg-navy px-3 text-[12.5px] font-semibold text-white hover:bg-navy-hover sm:min-h-0 sm:h-8 sm:px-2.5 sm:text-[11.5px]"
                                                    >
                                                        Isi Form PO
                                                    </button>
                                                )}
                                        </div>
                                    </div>
                                );
                            })}
                        </div>
                    </SectionCard>
                )}

                <Tabs
                    label="Bagian gudang"
                    value={activeTab}
                    onChange={setActiveTab}
                    tabs={[
                        ...(warehouseStock
                            ? [
                                  {
                                      key: "gudang" as const,
                                      label: "Stok per gudang",
                                      count: warehouseStock.warehouses.length,
                                  },
                              ]
                            : []),
                        ...(eventData
                            ? [
                                  {
                                      key: "acara" as const,
                                      label: "Acara event",
                                      count: eventData.events.filter(
                                          (e) => e.status !== "selesai",
                                      ).length,
                                  },
                              ]
                            : []),
                        ...(checkoutData
                            ? [
                                  {
                                      key: "checkout" as const,
                                      label: "Checkout COD",
                                      count: checkoutData.counts.menunggu ?? 0,
                                  },
                              ]
                            : []),
                        {
                            key: "po",
                            label: "PO maklon",
                            count: purchaseOrders.length,
                        },
                        {
                            key: "batches",
                            label: "Batch BPOM",
                            count: stockBatches.length,
                        },
                        {
                            key: "opname",
                            label: "Stock opname",
                            count: stockOpnames.length,
                        },
                    ]}
                />

                {activeTab === "gudang" && warehouseStock && (
                    <WarehouseStockPanel
                        data={warehouseStock}
                        canManage={canManageStock}
                        canInput={canInputStock}
                        valuationReport={valuationReport}
                        valuationBasePath="/warehouse"
                    />
                )}

                {activeTab === "acara" && eventData && (
                    <EventPanel data={eventData} canManage={canManageEvents} />
                )}

                {activeTab === "checkout" && checkoutData && (
                    <CheckoutPanel
                        data={checkoutData}
                        events={eventData?.events ?? []}
                        canCheckout={canCheckout}
                    />
                )}

                {activeTab === "po" && (
                    <SectionCard title="Daftar Purchase Order">
                        {purchaseOrders.length === 0 ? (
                            <p className="py-8 text-center text-xs text-text-muted">
                                Belum ada Purchase Order.{" "}
                                {canManageErp
                                    ? "Klik “Buat PO Maklon” untuk memulai restock."
                                    : "PO baru dari Owner akan muncul di sini saat barang perlu diterima."}
                            </p>
                        ) : (
                            <div className="space-y-3">
                                {purchaseOrders.map((po) => (
                                    <div
                                        key={po.id}
                                        className="rounded-[10px] border border-border-subtle bg-surface-muted/40 p-4 text-xs"
                                    >
                                        <div className="flex flex-wrap items-start justify-between gap-2">
                                            <div>
                                                <div className="flex flex-wrap items-center gap-2">
                                                    <span className="font-mono font-semibold text-navy">
                                                        {po.po_number}
                                                    </span>
                                                    <span
                                                        className={`rounded-md border px-2 py-0.5 text-[11px] font-semibold ${
                                                            po.status ===
                                                            "received"
                                                                ? "border-emerald-200 bg-emerald-50 text-emerald-700"
                                                                : po.status ===
                                                                    "cancelled"
                                                                  ? "border-rose-200 bg-rose-50 text-rose-700"
                                                                  : "border-amber-200 bg-amber-50 text-amber-800"
                                                        }`}
                                                    >
                                                        {po.status ===
                                                        "received"
                                                            ? "Diterima"
                                                            : po.status ===
                                                                "cancelled"
                                                              ? "Dibatalkan"
                                                              : "Menunggu Datang"}
                                                    </span>
                                                </div>
                                                <p className="mt-1 font-semibold text-text-primary">
                                                    Supplier: {po.supplier_name}
                                                </p>
                                                <p className="text-[11px] text-text-muted">
                                                    Dibuat: {po.creator_name}
                                                    {po.expected_date
                                                        ? ` · Estimasi tiba ${po.expected_date}`
                                                        : ""}
                                                    {po.received_at
                                                        ? ` · Diterima ${formatDateTime(po.received_at)}`
                                                        : ""}
                                                </p>
                                            </div>

                                            <div className="flex flex-wrap items-center gap-2">
                                                {canManageErp &&
                                                    po.total_cost !== null && (
                                                        <span className="tabular-nums font-semibold text-navy">
                                                            {formatRupiah(
                                                                po.total_cost,
                                                            )}
                                                        </span>
                                                    )}
                                                {po.status === "ordered" && (
                                                    <>
                                                        <button
                                                            type="button"
                                                            onClick={() =>
                                                                guard(
                                                                    "warehouse.manage",
                                                                    () =>
                                                                        setReceivingPo(
                                                                            po,
                                                                        ),
                                                                )
                                                            }
                                                            className="inline-flex items-center gap-1 rounded-xl bg-teal-700 px-3 py-1.5 text-[11px] font-semibold text-white hover:bg-teal-800"
                                                        >
                                                            <PackageCheck className="h-3.5 w-3.5" />
                                                            Terima Barang
                                                        </button>
                                                        {canManageErp && (
                                                            <button
                                                                type="button"
                                                                disabled={busyId !== null}
                                                                onClick={async () => {
                                                                    const ok =
                                                                        await confirmDialog.ask({
                                                                            title: "Batalkan Purchase Order",
                                                                            message: `Batalkan Purchase Order ${po.po_number}? Tindakan ini tidak bisa dibatalkan.`,
                                                                            confirmLabel:
                                                                                "Batalkan PO",
                                                                            danger: true,
                                                                        });
                                                                    if (!ok) {
                                                                        return;
                                                                    }
                                                                    router.patch(
                                                                        `/warehouse/purchase-orders/${po.id}/cancel`,
                                                                        {},
                                                                        {
                                                                            preserveScroll: true,
                                                                            onStart: () =>
                                                                                setBusyId(
                                                                                    `cancel-po-${po.id}`,
                                                                                ),
                                                                            onFinish: () =>
                                                                                setBusyId(
                                                                                    null,
                                                                                ),
                                                                        },
                                                                    );
                                                                }}
                                                                className="rounded-xl border border-rose-200 px-2.5 py-1.5 text-[11px] font-semibold text-rose-700 hover:bg-rose-50 disabled:opacity-50"
                                                            >
                                                                {busyId === `cancel-po-${po.id}`
                                                                    ? "Membatalkan..."
                                                                    : "Batal"}
                                                            </button>
                                                        )}
                                                    </>
                                                )}
                                                <RecordHistoryButton
                                                    type="po"
                                                    id={po.id}
                                                />
                                            </div>
                                        </div>

                                        <div className="mt-3 grid gap-2 sm:grid-cols-2 lg:grid-cols-3">
                                            {po.items.map((item) => (
                                                <div
                                                    key={item.id}
                                                    className="rounded-xl border border-border-subtle bg-surface px-3 py-2 text-[11px]"
                                                >
                                                    <div className="flex items-center justify-between gap-2">
                                                        <span className="font-mono font-semibold text-navy">
                                                            {item.sku}
                                                        </span>
                                                        <span className="tabular-nums font-semibold">
                                                            Order:{" "}
                                                            {item.qty_ordered}{" "}
                                                            pcs
                                                            {po.status ===
                                                            "received"
                                                                ? ` · Masuk ${item.qty_received}`
                                                                : ""}
                                                        </span>
                                                    </div>
                                                    {item.batch_code && (
                                                        <p className="mt-0.5 text-[11px] text-text-muted">
                                                            Batch:{" "}
                                                            {item.batch_code}
                                                            {item.expired_at
                                                                ? ` · Exp ${item.expired_at}`
                                                                : ""}
                                                        </p>
                                                    )}
                                                </div>
                                            ))}
                                        </div>
                                    </div>
                                ))}
                            </div>
                        )}
                    </SectionCard>
                )}

                {activeTab === "batches" && (
                    <SectionCard title="Daftar Batch Kedaluwarsa BPOM">
                        {stockBatches.length === 0 ? (
                            <p className="py-8 text-center text-xs text-text-muted">
                                Belum ada batch stok tercatat. Batch otomatis
                                terbentuk saat menerima PO Maklon.
                            </p>
                        ) : (
                            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-3">
                                {stockBatches.map((b) => (
                                    <div
                                        key={b.id}
                                        className="rounded-[10px] border border-border-subtle bg-surface-muted/40 p-4 text-xs"
                                    >
                                        <div className="flex items-center justify-between gap-2">
                                            <span className="font-mono font-semibold text-navy">
                                                {b.sku}
                                            </span>
                                            <span
                                                className={`rounded-md border px-2 py-0.5 text-[11px] font-semibold ${
                                                    b.is_expired
                                                        ? "border-rose-200 bg-rose-50 text-rose-700"
                                                        : b.is_expiring_soon
                                                          ? "border-amber-200 bg-amber-50 text-amber-800"
                                                          : "border-emerald-200 bg-emerald-50 text-emerald-700"
                                                }`}
                                            >
                                                {b.is_expired
                                                    ? "Kedaluwarsa"
                                                    : b.is_expiring_soon
                                                      ? `Sisa ${b.days_left} hari`
                                                      : b.expired_at
                                                        ? `Exp ${b.expired_at}`
                                                        : "Tanpa Exp"}
                                            </span>
                                        </div>
                                        <p className="mt-1 font-semibold text-text-primary">
                                            {b.name}
                                        </p>
                                        <p className="mt-1 font-mono text-[11px] text-text-muted">
                                            Batch: {b.batch_code}
                                        </p>
                                        <p className="tabular-nums mt-1 text-[11px] font-semibold text-text-primary">
                                            Jumlah: {b.qty_remaining} /{" "}
                                            {b.qty_initial} pcs
                                        </p>
                                    </div>
                                ))}
                            </div>
                        )}
                    </SectionCard>
                )}

                {activeTab === "opname" && (
                    <SectionCard title="Sesi Stock Opname">
                        {stockOpnames.length === 0 ? (
                            <p className="py-8 text-center text-xs text-text-muted">
                                Belum ada sesi Stock Opname.
                            </p>
                        ) : (
                            <div className="space-y-3">
                                {stockOpnames.map((op) => (
                                    <div
                                        key={op.id}
                                        className="rounded-[10px] border border-border-subtle bg-surface-muted/40 p-4 text-xs"
                                    >
                                        <div className="flex flex-wrap items-center justify-between gap-2">
                                            <div>
                                                <div className="flex items-center gap-2">
                                                    <span className="font-mono font-semibold text-navy">
                                                        {op.opname_number}
                                                    </span>
                                                    <span
                                                        className={`rounded-md border px-2 py-0.5 text-[11px] font-semibold ${
                                                            op.status ===
                                                            "approved"
                                                                ? "border-emerald-200 bg-emerald-50 text-emerald-700"
                                                                : op.status ===
                                                                    "submitted"
                                                                  ? "border-indigo-200 bg-indigo-50 text-navy"
                                                                  : "border-amber-200 bg-amber-50 text-amber-800"
                                                        }`}
                                                    >
                                                        {op.status ===
                                                        "approved"
                                                            ? "Disetujui"
                                                            : op.status ===
                                                                "submitted"
                                                              ? "Menunggu Approval Owner"
                                                              : "Sedang Dihitung"}
                                                    </span>
                                                </div>
                                                <p className="mt-1 text-[11px] text-text-muted">
                                                    Dibuat: {op.creator_name}
                                                    {op.submitter_name
                                                        ? ` · Dihitung: ${op.submitter_name}`
                                                        : ""}
                                                    {op.approver_name
                                                        ? ` · Disetujui: ${op.approver_name}`
                                                        : ""}
                                                </p>
                                            </div>

                                            <div className="flex flex-wrap gap-2">
                                                {op.status !== "approved" && (
                                                    <button
                                                        type="button"
                                                        onClick={() =>
                                                            guard(
                                                                "warehouse.manage",
                                                                () =>
                                                                    setCountingOpname(
                                                                        op,
                                                                    ),
                                                            )
                                                        }
                                                        className="rounded-xl border border-border-subtle px-3 py-1.5 text-[11px] font-semibold bg-surface text-text-primary shadow-xs hover:bg-surface-muted"
                                                    >
                                                        {op.status === "open"
                                                            ? "Isi Hitung Fisik"
                                                            : "Ubah Hitung Fisik"}
                                                    </button>
                                                )}
                                                {canManageErp &&
                                                    op.status ===
                                                        "submitted" && (
                                                        <button
                                                            type="button"
                                                            disabled={
                                                                busyId !== null
                                                            }
                                                            onClick={() =>
                                                                approveOpname(
                                                                    op.id,
                                                                    op.opname_number,
                                                                )
                                                            }
                                                            className="inline-flex items-center gap-1 rounded-xl bg-emerald-700 px-3 py-1.5 text-[11px] font-semibold text-white hover:bg-emerald-800 disabled:opacity-60"
                                                        >
                                                            <ShieldCheck className="h-3.5 w-3.5" />
                                                            {busyId ===
                                                            `approve-${op.id}`
                                                                ? "Menerapkan..."
                                                                : "Setujui Stok"}
                                                        </button>
                                                    )}
                                            </div>
                                        </div>

                                        <div className="mt-3 flex flex-wrap gap-1.5">
                                            {op.items
                                                .filter(
                                                    (it) => it.variance !== 0,
                                                )
                                                .map((it) => (
                                                    <span
                                                        key={it.id}
                                                        className={`rounded-lg border px-2 py-0.5 text-[11px] font-semibold ${
                                                            it.variance > 0
                                                                ? "border-emerald-200 bg-emerald-50 text-emerald-700"
                                                                : "border-rose-200 bg-rose-50 text-rose-700"
                                                        }`}
                                                    >
                                                        {it.sku}:{" "}
                                                        {it.variance > 0
                                                            ? `+${it.variance}`
                                                            : it.variance}{" "}
                                                        pcs
                                                        {canManageErp &&
                                                        it.variance_value !==
                                                            null
                                                            ? ` (${formatRupiah(it.variance_value)})`
                                                            : ""}
                                                    </span>
                                                ))}
                                            {op.items.every(
                                                (it) => it.variance === 0,
                                            ) && (
                                                <span className="inline-flex items-center gap-1 text-[11px] text-emerald-700">
                                                    <CheckCircle2 className="h-3.5 w-3.5" />
                                                    Semua stok fisik cocok
                                                    dengan sistem.
                                                </span>
                                            )}
                                        </div>
                                    </div>
                                ))}
                            </div>
                        )}
                    </SectionCard>
                )}

                {showCreatePo && (
                    <CreatePoModal
                        skuOptions={skuOptions}
                        preset={poPreset}
                        onClose={() => {
                            setShowCreatePo(false);
                            setPoPreset(null);
                        }}
                    />
                )}

                {receivingPo && (
                    <ReceivePoModal
                        po={receivingPo}
                        onClose={() => setReceivingPo(null)}
                    />
                )}

                {countingOpname && (
                    <CountOpnameModal
                        opname={countingOpname}
                        onClose={() => setCountingOpname(null)}
                    />
                )}
            </div>
        </>
    );
}

function CreatePoModal({
    skuOptions,
    preset,
    onClose,
}: {
    skuOptions: SkuOpt[];
    preset?: {
        master_sku_id: number;
        qty_ordered: number;
        unit_cost: number;
    } | null;
    onClose: () => void;
}) {
    const form = useForm({
        supplier_name: "PT Maklon Skincare Indonesia",
        expected_date: "",
        note: preset ? "Dibuat dari rekomendasi prediksi restock 45 hari" : "",
        items: preset
            ? [
                  {
                      master_sku_id: preset.master_sku_id,
                      qty_ordered: preset.qty_ordered,
                      unit_cost: preset.unit_cost,
                  },
              ]
            : skuOptions.length > 0
              ? [
                    {
                        master_sku_id: skuOptions[0].id,
                        qty_ordered: 100,
                        unit_cost: skuOptions[0].cost_price ?? 0,
                    },
                ]
              : [],
    });

    useModalBehavior(true, onClose);
    const errorMsg = Object.values(form.errors).filter(Boolean)[0];

    const addRow = () => {
        if (skuOptions.length === 0) return;
        form.setData("items", [
            ...form.data.items,
            {
                master_sku_id: skuOptions[0].id,
                qty_ordered: 50,
                unit_cost: skuOptions[0].cost_price ?? 0,
            },
        ]);
    };

    const removeRow = (idx: number) => {
        form.setData(
            "items",
            form.data.items.filter((_, i) => i !== idx),
        );
    };

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        if (form.data.items.length === 0) return;
        form.post("/warehouse/purchase-orders", {
            preserveScroll: true,
            onSuccess: () => onClose(),
        });
    };

    return (
        <div
            role="dialog"
            aria-modal="true"
            aria-label="Buat Purchase Order"
            onClick={(e) => {
                if (e.target === e.currentTarget) onClose();
            }}
            className="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/50 p-4"
        >
            <form
                onSubmit={submit}
                className="max-h-[90dvh] w-full max-w-lg space-y-4 overflow-y-auto rounded-[12px] border border-border-subtle bg-surface p-5 shadow-lg sm:p-6"
            >
                <div className="flex items-center justify-between gap-2 border-b border-border-subtle pb-3">
                    <h2 className="text-base font-semibold text-text-primary">
                        Buat Purchase Order
                    </h2>
                    <button
                        type="button"
                        onClick={onClose}
                        aria-label="Tutup"
                        className="rounded-lg p-1 text-text-muted hover:bg-surface-muted hover:text-text-primary"
                    >
                        <X className="h-4 w-4" />
                    </button>
                </div>

                {errorMsg && (
                    <div
                        role="alert"
                        className="rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-xs font-medium text-rose-800"
                    >
                        {errorMsg}
                    </div>
                )}

                <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                    <div>
                        <label className="mb-1 block text-xs font-semibold text-text-primary">
                            Nama Supplier / Maklon *
                        </label>
                        <input
                            required
                            value={form.data.supplier_name}
                            onChange={(e) =>
                                form.setData("supplier_name", e.target.value)
                            }
                            className="w-full rounded-lg border border-border-subtle px-3 py-2 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                        />
                    </div>
                    <div>
                        <label className="mb-1 block text-xs font-semibold text-text-primary">
                            Estimasi Tiba
                        </label>
                        <input
                            type="date"
                            value={form.data.expected_date}
                            onChange={(e) =>
                                form.setData("expected_date", e.target.value)
                            }
                            className="w-full rounded-lg border border-border-subtle px-3 py-2 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                        />
                    </div>
                </div>

                <div className="space-y-2 rounded-xl border border-border-subtle bg-surface-muted/40 p-3">
                    <div className="flex items-center justify-between">
                        <span className="text-xs font-semibold text-text-primary">
                            Daftar Barang Dipesan
                        </span>
                        <button
                            type="button"
                            onClick={addRow}
                            className="text-xs font-semibold text-navy hover:underline"
                        >
                            + Tambah SKU
                        </button>
                    </div>
                    {form.data.items.length === 0 && (
                        <p className="text-xs text-amber-800">
                            Tambahkan minimal 1 SKU untuk membuat PO.
                        </p>
                    )}
                    {form.data.items.map((item, idx) => (
                        <div key={idx} className="grid grid-cols-12 items-center gap-2">
                            <select
                                value={item.master_sku_id}
                                onChange={(e) => {
                                    const skuId = Number(e.target.value);
                                    const found = skuOptions.find(
                                        (s) => s.id === skuId,
                                    );
                                    const next = [...form.data.items];
                                    next[idx] = {
                                        ...next[idx],
                                        master_sku_id: skuId,
                                        unit_cost: found?.cost_price ?? 0,
                                    };
                                    form.setData("items", next);
                                }}
                                className="col-span-12 rounded-lg border border-border-subtle bg-surface px-2 py-1.5 text-[14px] sm:text-[13px] sm:col-span-5"
                            >
                                {skuOptions.map((opt) => (
                                    <option key={opt.id} value={opt.id}>
                                        {opt.sku} — {opt.name}
                                    </option>
                                ))}
                            </select>
                            <input
                                type="number"
                                min={1}
                                value={item.qty_ordered}
                                onChange={(e) => {
                                    const next = [...form.data.items];
                                    next[idx] = {
                                        ...next[idx],
                                        qty_ordered: Number(e.target.value),
                                    };
                                    form.setData("items", next);
                                }}
                                placeholder="Qty"
                                className="col-span-4 rounded-lg border border-border-subtle bg-surface px-2 py-1.5 text-[14px] sm:text-[13px] sm:col-span-3"
                            />
                            <input
                                type="number"
                                min={0}
                                value={item.unit_cost}
                                onChange={(e) => {
                                    const next = [...form.data.items];
                                    next[idx] = {
                                        ...next[idx],
                                        unit_cost: Number(e.target.value),
                                    };
                                    form.setData("items", next);
                                }}
                                placeholder="HPP/pcs"
                                className="col-span-6 rounded-lg border border-border-subtle bg-surface px-2 py-1.5 text-[14px] sm:text-[13px] sm:col-span-3"
                            />
                            <button
                                type="button"
                                onClick={() => removeRow(idx)}
                                disabled={form.data.items.length <= 1}
                                aria-label="Hapus baris SKU"
                                className="col-span-2 inline-flex h-8 items-center justify-center rounded-lg border border-border-subtle text-text-muted hover:border-rose-200 hover:bg-rose-50 hover:text-rose-700 disabled:opacity-40 sm:col-span-1"
                            >
                                <Trash2 className="h-3.5 w-3.5" />
                            </button>
                        </div>
                    ))}
                </div>

                <div>
                    <label className="mb-1 block text-xs font-semibold text-text-primary">
                        Catatan PO
                    </label>
                    <input
                        value={form.data.note}
                        onChange={(e) => form.setData("note", e.target.value)}
                        placeholder="Catatan batch / QC untuk gudang"
                        className="w-full rounded-lg border border-border-subtle px-3 py-2 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                    />
                </div>

                <div className="flex justify-end gap-2">
                    <button
                        type="button"
                        onClick={onClose}
                        className="rounded-xl border border-border-subtle px-4 py-2 text-xs font-semibold text-text-muted"
                    >
                        Batal
                    </button>
                    <button
                        type="submit"
                        disabled={form.processing || form.data.items.length === 0}
                        className="rounded-xl bg-navy px-4 py-2 text-xs font-semibold text-white hover:bg-navy-hover disabled:opacity-60"
                    >
                        {form.processing ? "Menyimpan..." : "Buat PO"}
                    </button>
                </div>
            </form>
        </div>
    );
}

function ReceivePoModal({ po, onClose }: { po: PoRow; onClose: () => void }) {
    const form = useForm({
        items: po.items.map((it) => ({
            id: it.id,
            sku: it.sku,
            name: it.name,
            qty_ordered: it.qty_ordered,
            qty_received: it.qty_ordered,
            batch_code: "",
            expired_at: "",
        })),
    });

    useModalBehavior(true, onClose);
    const errorMsg = Object.values(form.errors).filter(Boolean)[0];

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        form.post(`/warehouse/purchase-orders/${po.id}/receive`, {
            preserveScroll: true,
            onSuccess: () => onClose(),
        });
    };

    return (
        <div
            role="dialog"
            aria-modal="true"
            aria-label="Terima Purchase Order"
            onClick={(e) => {
                if (e.target === e.currentTarget) onClose();
            }}
            className="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/50 p-4"
        >
            <form
                onSubmit={submit}
                className="max-h-[90dvh] w-full max-w-lg space-y-4 overflow-y-auto rounded-[12px] border border-border-subtle bg-surface p-5 shadow-lg sm:p-6"
            >
                <div className="flex items-start justify-between gap-2 border-b border-border-subtle pb-3">
                    <div>
                        <h2 className="text-base font-semibold text-text-primary">
                            Terima PO {po.po_number}
                        </h2>
                        <p className="mt-0.5 text-xs text-text-muted">
                            Stok masuk akan otomatis dicatat ke batch BPOM dan
                            disinkronkan ke Website, Shopee, serta TikTok Shop.
                        </p>
                    </div>
                    <button
                        type="button"
                        onClick={onClose}
                        aria-label="Tutup"
                        className="shrink-0 rounded-lg p-1 text-text-muted hover:bg-surface-muted hover:text-text-primary"
                    >
                        <X className="h-4 w-4" />
                    </button>
                </div>

                {errorMsg && (
                    <div
                        role="alert"
                        className="rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-xs font-medium text-rose-800"
                    >
                        {errorMsg}
                    </div>
                )}

                <div className="space-y-3">
                    {form.data.items.map((it, idx) => (
                        <div
                            key={it.id}
                            className="space-y-2 rounded-xl border border-border-subtle bg-surface-muted/40 p-3 text-xs"
                        >
                            <p className="font-semibold text-text-primary">
                                <span className="font-mono text-navy">
                                    {it.sku}
                                </span>{" "}
                                — Order {it.qty_ordered} pcs
                            </p>
                            <div className="grid grid-cols-1 gap-2 sm:grid-cols-3">
                                <div>
                                    <label className="mb-1 block text-[11px] font-semibold text-text-muted">
                                        Qty Diterima
                                    </label>
                                    <input
                                        type="number"
                                        min={0}
                                        value={it.qty_received}
                                        onChange={(e) => {
                                            const next = [...form.data.items];
                                            next[idx] = {
                                                ...next[idx],
                                                qty_received: Number(
                                                    e.target.value,
                                                ),
                                            };
                                            form.setData("items", next);
                                        }}
                                        className="w-full rounded-lg border border-border-subtle bg-surface px-2.5 py-1.5 text-[14px] sm:text-[13px]"
                                    />
                                </div>
                                <div>
                                    <label className="mb-1 block text-[11px] font-semibold text-text-muted">
                                        Kode Batch BPOM
                                    </label>
                                    <input
                                        value={it.batch_code}
                                        onChange={(e) => {
                                            const next = [...form.data.items];
                                            next[idx] = {
                                                ...next[idx],
                                                batch_code: e.target.value,
                                            };
                                            form.setData("items", next);
                                        }}
                                        placeholder="Opsional (otomatis)"
                                        className="w-full rounded-lg border border-border-subtle bg-surface px-2.5 py-1.5 text-[14px] sm:text-[13px]"
                                    />
                                </div>
                                <div>
                                    <label className="mb-1 block text-[11px] font-semibold text-text-muted">
                                        Tanggal Expired
                                    </label>
                                    <input
                                        type="date"
                                        value={it.expired_at}
                                        onChange={(e) => {
                                            const next = [...form.data.items];
                                            next[idx] = {
                                                ...next[idx],
                                                expired_at: e.target.value,
                                            };
                                            form.setData("items", next);
                                        }}
                                        className="w-full rounded-lg border border-border-subtle bg-surface px-2.5 py-1.5 text-[14px] sm:text-[13px]"
                                    />
                                </div>
                            </div>
                        </div>
                    ))}
                </div>

                <div className="flex justify-end gap-2">
                    <button
                        type="button"
                        onClick={onClose}
                        className="rounded-xl border border-border-subtle px-4 py-2 text-xs font-semibold text-text-muted"
                    >
                        Batal
                    </button>
                    <button
                        type="submit"
                        disabled={form.processing}
                        className="rounded-xl bg-teal-700 px-4 py-2 text-xs font-semibold text-white hover:bg-teal-800 disabled:opacity-60"
                    >
                        {form.processing
                            ? "Memproses..."
                            : "Konfirmasi Terima Barang"}
                    </button>
                </div>
            </form>
        </div>
    );
}

function CountOpnameModal({
    opname,
    onClose,
}: {
    opname: OpnameRow;
    onClose: () => void;
}) {
    const form = useForm({
        items: opname.items.map((it) => ({
            id: it.id,
            sku: it.sku,
            name: it.name,
            system_qty: it.system_qty,
            physical_qty: it.physical_qty ?? it.system_qty,
            reason: it.reason ?? "",
        })),
    });

    useModalBehavior(true, onClose);
    const errorMsg = Object.values(form.errors).filter(Boolean)[0];

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        form.post(`/warehouse/opnames/${opname.id}/submit`, {
            preserveScroll: true,
            onSuccess: () => onClose(),
        });
    };

    return (
        <div
            role="dialog"
            aria-modal="true"
            aria-label="Hitung Fisik Stok Opname"
            onClick={(e) => {
                if (e.target === e.currentTarget) onClose();
            }}
            className="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/50 p-4"
        >
            <form
                onSubmit={submit}
                className="max-h-[90dvh] w-full max-w-2xl space-y-4 overflow-y-auto rounded-[12px] border border-border-subtle bg-surface p-5 shadow-lg sm:p-6"
            >
                <div className="flex items-start justify-between gap-2 border-b border-border-subtle pb-3">
                    <div>
                        <h2 className="text-base font-semibold text-text-primary">
                            Hitung Fisik {opname.opname_number}
                        </h2>
                        <p className="mt-0.5 text-[11px] text-text-muted">
                            Masukkan jumlah botol/pcs riil di rak gudang. Owner akan
                            meninjau selisih sebelum diterapkan ke semua toko.
                        </p>
                    </div>
                    <button
                        type="button"
                        onClick={onClose}
                        aria-label="Tutup"
                        className="shrink-0 rounded-lg p-1 text-text-muted hover:bg-surface-muted hover:text-text-primary"
                    >
                        <X className="h-4 w-4" />
                    </button>
                </div>

                {errorMsg && (
                    <div
                        role="alert"
                        className="rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-xs font-medium text-rose-800"
                    >
                        {errorMsg}
                    </div>
                )}

                <div className="space-y-2.5">
                    {form.data.items.map((it, idx) => {
                        const variance = it.physical_qty - it.system_qty;
                        return (
                            <div
                                key={it.id}
                                className="grid grid-cols-1 gap-2 rounded-xl border border-border-subtle bg-surface-muted/40 p-3 text-xs sm:grid-cols-12 sm:items-center"
                            >
                                <div className="sm:col-span-5">
                                    <span className="font-mono font-semibold text-navy">
                                        {it.sku}
                                    </span>
                                    <p className="truncate text-[11px] text-text-muted">
                                        Sistem: {it.system_qty} pcs ·{" "}
                                        <span
                                            className={
                                                variance === 0
                                                    ? "text-emerald-700"
                                                    : "font-semibold text-rose-700"
                                            }
                                        >
                                            Selisih:{" "}
                                            {variance > 0
                                                ? `+${variance}`
                                                : variance}
                                        </span>
                                    </p>
                                </div>
                                <div className="sm:col-span-3">
                                    <input
                                        type="number"
                                        min={0}
                                        value={it.physical_qty}
                                        onChange={(e) => {
                                            const next = [...form.data.items];
                                            next[idx] = {
                                                ...next[idx],
                                                physical_qty: Number(
                                                    e.target.value,
                                                ),
                                            };
                                            form.setData("items", next);
                                        }}
                                        className="w-full rounded-lg border border-border-subtle bg-surface px-2.5 py-1.5 text-[14px] sm:text-[13px]"
                                    />
                                </div>
                                <div className="sm:col-span-4">
                                    <input
                                        value={it.reason}
                                        onChange={(e) => {
                                            const next = [...form.data.items];
                                            next[idx] = {
                                                ...next[idx],
                                                reason: e.target.value,
                                            };
                                            form.setData("items", next);
                                        }}
                                        placeholder="Alasan selisih, bila ada"
                                        className="w-full rounded-lg border border-border-subtle bg-surface px-2.5 py-1.5 text-[14px] sm:text-[13px]"
                                    />
                                </div>
                            </div>
                        );
                    })}
                </div>

                <div className="flex justify-end gap-2">
                    <button
                        type="button"
                        onClick={onClose}
                        className="rounded-xl border border-border-subtle px-4 py-2 text-xs font-semibold text-text-muted"
                    >
                        Batal
                    </button>
                    <button
                        type="submit"
                        disabled={form.processing}
                        className="rounded-xl bg-navy px-4 py-2 text-xs font-semibold text-white hover:bg-navy-hover disabled:opacity-60"
                    >
                        {form.processing ? "Mengirim..." : "Kirim Hasil Opname"}
                    </button>
                </div>
            </form>
        </div>
    );
}
