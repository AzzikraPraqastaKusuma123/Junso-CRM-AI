import { Head, router, useForm, usePage } from "@inertiajs/react";
import {
    AlertTriangle,
    ArrowRightLeft,
    Download,
    Link2,
    Pencil,
    Plus,
    RefreshCw,
    Search,
    Upload,
} from "lucide-react";
import { useEffect, useState } from "react";
import {
    btn,
    InfoTip,
    PageHeader,
    SectionCard,
    Tabs,
    WorkflowStepsBar,
} from "@/components/ui";
import { useAccess } from "@/components/activity-feed";
import { RecordHistoryButton } from "@/components/record-history";
import { WarehouseStockPanel } from "@/components/warehouse/warehouse-stock-panel";
import type {
    ValuationReportData,
    WarehouseStockData,
} from "@/components/warehouse/warehouse-stock-panel";
import { StorefrontControlPanel } from "@/components/warehouse/storefront-control-panel";
import type { StorefrontOverviewData } from "@/components/warehouse/storefront-control-panel";
import { ShopeeStoreSuite } from "@/components/shopee-store-suite";
import { EventSalePanel } from "@/components/event-sale-panel";
import type { EventSkuOption } from "@/components/event-sale-panel";
import { SidePanel } from "@/components/side-panel";
import { StockOutflowSection } from "@/components/stock-outflow";
import type { StockOutflow } from "@/components/stock-outflow";
import { channelBadgeClass, formatDateTime, formatRupiah } from "@/lib/format";
import type { SharedProps } from "@/types";

type SkuRow = {
    id: number;
    sku: string;
    accurate_code?: string | null;
    name: string;
    category_name: string | null;
    item_type?: string;
    unit?: string;
    price: number | null;
    cost_price?: number | null;
    packaging_cost?: number | null;
    stock_on_hand: number;
    effective_stock: number;
    event_stock?: number;
    available_stock: number;
    safety_buffer: number;
    is_bundle: boolean;
    is_sellable?: boolean;
    is_active: boolean;
    is_low: boolean;
    accounting_codes?: {
        barang_terkirim: string;
        pembelian_belum_tertagih: string;
        penjualan: string;
        diskon_penjualan: string;
        retur_penjualan: string;
        retur_pembelian: string;
    } | null;
    forecast?: {
        sold_30d: number;
        avg_daily_sales: number;
        days_of_inventory: number | null;
        estimated_stockout_date: string | null;
        suggested_po_qty: number;
        urgency: "critical" | "warning" | "safe" | "idle";
    } | null;
    bundle_items: Array<{
        component_sku_id: number;
        component_sku: string | null;
        component_name: string | null;
        qty: number;
    }>;
    listings: Array<{
        id: number;
        channel_code: string | null;
        channel_name: string | null;
        external_product_id?: string | null;
        external_variant_id?: string | null;
        external_sku: string | null;
        external_name?: string | null;
        sync_stock: boolean;
        last_synced_stock: number | null;
        last_synced_at: string | null;
    }>;
};

type MovementRow = {
    id: number;
    sku: string | null;
    sku_name: string | null;
    delta: number;
    stock_after: number;
    source: string;
    reference_id: string | null;
    note: string | null;
    created_at: string | null;
};

type InventoryProps = SharedProps & {
    skus: SkuRow[];
    summaryCounts?: {
        all: number;
        sellable?: number;
        material?: number;
        low_stock: number;
        bundle: number;
        warehouse_sellable_stock?: number;
        web_stock_total?: number;
        web_listings_count?: number;
    };
    webOverview?: {
        source_url: string;
        connection_label?: string;
        connection_ok?: boolean;
        failed_logs_24h?: number;
        last_synced_at?: string | null;
        warehouse_sellable_stock: number;
        web_stock_total: number;
        listings_count: number;
    };
    componentOptions: Array<{
        id: number;
        sku: string;
        name: string;
        stock_on_hand: number;
    }>;
    allSkuOptions?: Array<{
        id: number;
        sku: string;
        name: string;
        is_bundle: boolean;
        stock_on_hand: number;
    }>;
    categoryOptions?: string[];
    channelOptions?: Array<{
        id: number;
        code: string;
        name: string;
    }>;
    movements: MovementRow[];
    filters: { search: string; filter: string };
    warehouseStock?: WarehouseStockData;
    valuationReport?: ValuationReportData;
    canManageStock?: boolean;
    canInputStock?: boolean;
    canEditProducts?: boolean;
    storefront?: StorefrontOverviewData;
    outflow?: StockOutflow;
    eventSkus?: EventSkuOption[];
};

export default function InventoryIndex() {
    const page = usePage<InventoryProps>();
    const {
        auth,
        skus,
        summaryCounts,
        webOverview,
        componentOptions,
        allSkuOptions = [],
        categoryOptions = ["Skincare", "Bundling Package", "Umum"],
        channelOptions = [],
        movements,
        filters,
        warehouseStock,
        valuationReport,
        canManageStock = false,
        canInputStock = false,
        storefront,
        stockAlerts,
        outflow,
        eventSkus = [],
    } = page.props;
    // Stok per lokasi gudang sudah ada di halaman Gudang untuk Owner dan Karyawan.
    // Admin tidak bisa membuka halaman Gudang, jadi tabnya tetap tampil di sini untuk Admin.
    const showWarehouseTab =
        Boolean(warehouseStock) && auth.user?.role === "administrator";
    const [inventoryTab, setInventoryTab] = useState<
        "gudang" | "ecommerce" | "storefront" | "shopee"
    >(() => {
        if (typeof window !== "undefined") {
            const tabParam = new URLSearchParams(window.location.search).get(
                "tab",
            );
            if (tabParam === "shopee") {
                return "shopee";
            }
            if (tabParam === "toko" || tabParam === "storefront") {
                return "storefront";
            }
            if (tabParam === "ecommerce") {
                return "ecommerce";
            }
        }
        return filters.search !== "" ||
            filters.filter !== "all" ||
            !showWarehouseTab
            ? "ecommerce"
            : "gudang";
    });

    useEffect(() => {
        const query = page.url.includes("?") ? page.url.split("?")[1] : "";
        const tabParam = new URLSearchParams(query).get("tab");
        if (tabParam === "shopee") {
            setInventoryTab("shopee");
        } else if (tabParam === "toko" || tabParam === "storefront") {
            setInventoryTab("storefront");
        } else if (tabParam === "ecommerce") {
            setInventoryTab("ecommerce");
        } else if (
            tabParam === null &&
            filters.search === "" &&
            filters.filter === "all" &&
            showWarehouseTab
        ) {
            setInventoryTab("gudang");
        }
    }, [page.url, filters.search, filters.filter, showWarehouseTab]);
    const canViewReports = Boolean(auth.user?.can_view_reports);
    // Semua peran yang membuka halaman ini melihat tombol ubah; tanpa izin,
    // tombol membuka dialog "Minta akses" ke Administrator.
    const { can, guard } = useAccess();
    const showProductTools = Boolean(auth.user);
    const lockTitle = (p: Parameters<typeof can>[0]) =>
        can(p)
            ? undefined
            : "Perlu izin dari Administrator. Klik untuk minta akses.";
    const openEdit = (sku: SkuRow) =>
        guard("products.edit", () => setEditing(sku));
    const openLink = (sku: SkuRow) =>
        guard("products.edit", () => setLinking(sku));
    const openAdjust = (sku: SkuRow) =>
        guard("stock.manage", () => setAdjusting(sku));
    const [togglingListingId, setTogglingListingId] = useState<number | null>(
        null,
    );
    const toggleListing = (l: { id: number; sync_stock: boolean }) =>
        guard("products.edit", () => {
            if (togglingListingId === l.id) return;
            router.patch(
                `/inventory/listings/${l.id}`,
                { sync_stock: !l.sync_stock },
                {
                    preserveScroll: true,
                    onStart: () => setTogglingListingId(l.id),
                    onFinish: () => setTogglingListingId(null),
                },
            );
        });
    const [search, setSearch] = useState(filters.search);
    const [showCreate, setShowCreate] = useState(false);
    const [showImportCsv, setShowImportCsv] = useState(false);
    const [showEventPanel, setShowEventPanel] = useState(false);
    const [showAllStockAlerts, setShowAllStockAlerts] = useState(false);
    const role = auth.user?.role;
    const canOpenEvent = role === "owner" || role === "karyawan";
    const openEventPanel = () =>
        role === "owner"
            ? setShowEventPanel(true)
            : guard("orders.event_input", () => setShowEventPanel(true));
    const [editing, setEditing] = useState<SkuRow | null>(null);
    const [linking, setLinking] = useState<SkuRow | null>(null);
    const [remapping, setRemapping] = useState<{
        listing: SkuRow["listings"][number];
        currentSku: SkuRow;
    } | null>(null);
    const [adjusting, setAdjusting] = useState<SkuRow | null>(null);
    const [pushingSkuId, setPushingSkuId] = useState<number | null>(null);
    const [webSyncBusy, setWebSyncBusy] = useState<"pull" | "push" | null>(
        null,
    );

    useEffect(() => {
        if (typeof window === "undefined") return;
        const openParam = new URLSearchParams(window.location.search).get(
            "open",
        );
        if (openParam === "import") {
            guard("products.edit", () => setShowImportCsv(true));
        } else if (openParam === "create") {
            guard("products.edit", () => setShowCreate(true));
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    const runWebSync = (mode: "pull" | "push") =>
        guard(mode === "pull" ? "orders.manage" : "stock.manage", () =>
            runWebSyncNow(mode),
        );

    const runWebSyncNow = (mode: "pull" | "push") => {
        const endpoint =
            mode === "pull" ? "/orders/sync-all" : "/inventory/push-all-web";
        router.post(
            endpoint,
            {},
            {
                preserveScroll: true,
                onStart: () => setWebSyncBusy(mode),
                onFinish: () => setWebSyncBusy(null),
            },
        );
    };

    const handlePushStock = (skuId: number) =>
        guard("stock.manage", () => pushStockNow(skuId));

    const pushStockNow = (skuId: number) => {
        router.post(
            `/inventory/skus/${skuId}/push`,
            {},
            {
                preserveScroll: true,
                onStart: () => setPushingSkuId(skuId),
                onFinish: () => setPushingSkuId(null),
            },
        );
    };

    const applyFilter = (nextFilter: string, nextSearch = search) => {
        setInventoryTab("ecommerce");
        router.get(
            "/inventory",
            { filter: nextFilter, search: nextSearch },
            { preserveState: true, replace: true },
        );
    };

    const allCount = summaryCounts?.all ?? skus.length;
    const sellableCount =
        summaryCounts?.sellable ??
        skus.filter((s) => s.is_sellable !== false).length;
    const materialCount =
        summaryCounts?.material ??
        skus.filter((s) => s.is_sellable === false).length;
    const lowStockCount =
        summaryCounts?.low_stock ?? skus.filter((s) => s.is_low).length;
    const bundleCount =
        summaryCounts?.bundle ?? skus.filter((s) => s.is_bundle).length;

    return (
        <>
            <Head title="Stok Gudang" />

            <div className="space-y-3.5">
                <PageHeader
                    title="Stok Gudang"
                    description="Stok gudang, katalog SKU, serta stok, harga, dan diskon toko online."
                    actions={
                        showProductTools && inventoryTab === "ecommerce" ? (
                            <>
                                {canViewReports && (
                                    <a
                                        href="/inventory/export-accurate"
                                        className="inline-flex justify-center items-center gap-1.5 rounded-lg border border-border-subtle bg-surface px-3.5 h-9 text-[13px] font-medium text-text-primary hover:border-navy hover:text-navy"
                                    >
                                        <Download className="h-3.5 w-3.5" />
                                        Ekspor Excel
                                    </a>
                                )}
                                <button
                                    type="button"
                                    title={lockTitle("products.edit")}
                                    onClick={() =>
                                        guard("products.edit", () =>
                                            setShowImportCsv(true),
                                        )
                                    }
                                    className="inline-flex justify-center items-center gap-1.5 rounded-lg border border-border-subtle px-3.5 h-9 text-[13px] font-medium bg-surface text-text-primary shadow-xs hover:bg-surface-muted"
                                >
                                    <Upload className="h-3.5 w-3.5" />
                                    Impor Excel
                                </button>
                                <button
                                    type="button"
                                    title={lockTitle("products.edit")}
                                    onClick={() =>
                                        guard("products.edit", () =>
                                            setShowCreate(true),
                                        )
                                    }
                                    className="inline-flex justify-center items-center gap-1.5 rounded-lg bg-navy px-3.5 h-9 text-[13px] font-medium text-white hover:bg-navy-hover"
                                >
                                    <Plus className="h-3.5 w-3.5" />
                                    Tambah Produk
                                </button>
                            </>
                        ) : undefined
                    }
                />

                {stockAlerts && stockAlerts.total_count > 0 && (
                    <div
                        role="status"
                        className="rounded-xl border border-rose-200 bg-rose-50/75 px-4 py-3 text-xs text-rose-950"
                    >
                        <div className="flex flex-wrap items-center justify-between gap-2">
                            <div className="flex items-center gap-2 font-semibold">
                                <AlertTriangle className="h-4 w-4 shrink-0 text-rose-600" />
                                <span>
                                    Peringatan Stok:{" "}
                                    {stockAlerts.out_of_stock_count > 0
                                        ? `${stockAlerts.out_of_stock_count} produk habis`
                                        : ""}
                                    {stockAlerts.out_of_stock_count > 0 &&
                                    stockAlerts.low_stock_count > 0
                                        ? " · "
                                        : ""}
                                    {stockAlerts.low_stock_count > 0
                                        ? `${stockAlerts.low_stock_count} produk mau habis`
                                        : ""}
                                </span>
                            </div>
                            <button
                                type="button"
                                onClick={() => applyFilter("low_stock")}
                                className="rounded-lg bg-rose-600 px-2.5 py-1 text-[11px] font-semibold text-white hover:bg-rose-700"
                            >
                                Lihat Stok Menipis
                            </button>
                        </div>
                        <div className="mt-2 flex flex-wrap gap-1.5">
                            {(showAllStockAlerts
                                ? stockAlerts.items
                                : stockAlerts.items.slice(0, 5)
                            ).map((item) => (
                                <button
                                    key={item.id}
                                    type="button"
                                    onClick={() =>
                                        applyFilter("all", item.sku)
                                    }
                                    className={`inline-flex items-center gap-1.5 rounded-md border px-2 py-0.5 text-[11px] font-medium transition-colors ${
                                        item.status === "out_of_stock"
                                            ? "border-rose-300 bg-white text-rose-700 hover:bg-rose-100"
                                            : "border-amber-300 bg-white text-amber-800 hover:bg-amber-50"
                                    }`}
                                >
                                    <span className="font-mono font-semibold">
                                        {item.sku}
                                    </span>
                                    <span className="max-w-[160px] truncate">
                                        {item.name}
                                    </span>
                                    <span className="font-semibold tabular-nums">
                                        {item.stock <= 0
                                            ? "HABIS"
                                            : `${item.stock}/${item.threshold}`}
                                    </span>
                                </button>
                            ))}
                            {stockAlerts.items.length > 5 && (
                                <button
                                    type="button"
                                    onClick={() =>
                                        setShowAllStockAlerts((v) => !v)
                                    }
                                    className="inline-flex items-center rounded-md border border-rose-300/70 bg-rose-100/70 px-2.5 py-0.5 text-[11px] font-semibold text-rose-900 hover:bg-rose-100"
                                >
                                    {showAllStockAlerts
                                        ? "Tampilkan ringkas"
                                        : `+${stockAlerts.items.length - 5} SKU lainnya`}
                                </button>
                            )}
                        </div>
                    </div>
                )}

                {(showWarehouseTab || storefront) && (
                    <Tabs
                        label="Tampilan stok"
                        value={inventoryTab}
                        onChange={setInventoryTab}
                        tabs={[
                            ...(showWarehouseTab && warehouseStock
                                ? [
                                      {
                                          key: "gudang" as const,
                                          label: "Stok Gudang Internal",
                                          count: warehouseStock.warehouses
                                              .length,
                                      },
                                  ]
                                : []),
                            {
                                key: "ecommerce" as const,
                                label: "Master SKU dan Katalog",
                                count: allCount,
                            },
                            ...(storefront
                                ? [
                                      {
                                          key: "storefront" as const,
                                          label: "Toko Online dan Promo",
                                          count: storefront.listings.length,
                                      },
                                  ]
                                : []),
                            {
                                key: "shopee" as const,
                                label: "Shopee Suite",
                            },
                        ]}
                    />
                )}

                {inventoryTab === "gudang" && showWarehouseTab && warehouseStock ? (
                    <WarehouseStockPanel
                        data={warehouseStock}
                        canManage={canManageStock}
                        canInput={canInputStock}
                        valuationReport={valuationReport}
                        valuationBasePath="/inventory"
                    />
                ) : inventoryTab === "storefront" && storefront ? (
                    <StorefrontControlPanel
                        data={storefront}
                        userRole={auth.user?.role}
                        canInputStock={canInputStock}
                    />
                ) : inventoryTab === "shopee" ? (
                    <ShopeeStoreSuite
                        canEditShopee={
                            auth.user?.role === "owner" ||
                            auth.user?.role === "administrator"
                        }
                    />
                ) : (
                    <>

                <WorkflowStepsBar
                    steps={[
                        {
                            step: 1,
                            title: "Semua Item",
                            count: allCount,
                            countLabel: "item",
                            onClick: () => applyFilter("all"),
                            tone: "indigo",
                        },
                        {
                            step: 2,
                            title: "Produk Jual",
                            count: sellableCount,
                            countLabel: "SKU",
                            onClick: () => applyFilter("sellable"),
                            tone: "teal",
                        },
                        {
                            step: 3,
                            title: "Bahan Kemas",
                            count: materialCount,
                            countLabel: "item",
                            onClick: () => applyFilter("material"),
                            tone: "slate",
                        },
                        {
                            step: 4,
                            title: "Stok Minimum",
                            count: lowStockCount,
                            countLabel: "perlu cek",
                            onClick: () => applyFilter("low_stock"),
                            tone: "amber",
                        },
                    ]}
                />

                {outflow ? (
                    <StockOutflowSection
                        data={outflow}
                        onInputEvent={canOpenEvent ? openEventPanel : undefined}
                        eventLocked={
                            role !== "owner" && !can("orders.event_input")
                        }
                    />
                ) : null}

                {showEventPanel && (
                    <EventSalePanel
                        skus={eventSkus}
                        onClose={() => setShowEventPanel(false)}
                    />
                )}

                {webOverview && (
                    <div className="flex flex-wrap items-center justify-between gap-3 rounded-[10px] border border-border-subtle bg-surface px-4 py-3.5 text-[13px] sm:px-5">
                        <div className="space-y-1">
                            <div className="flex flex-wrap items-center gap-2">
                                <span
                                    className={`inline-flex items-center gap-1 rounded-md border px-2 py-0.5 text-[11px] font-medium ${
                                        webOverview.connection_ok !== false &&
                                        (webOverview.failed_logs_24h ?? 0) === 0
                                            ? "border-emerald-200 bg-emerald-50 text-success"
                                            : "border-amber-200 bg-[#FFFBEB] text-amber-800"
                                    }`}
                                >
                                    {webOverview.connection_ok !== false
                                        ? "Terhubung"
                                        : "Perlu Sinkron"}{" "}
                                    · {webOverview.failed_logs_24h ?? 0} Error
                                </span>
                                <span
                                    title={webOverview.source_url}
                                    className="font-semibold text-text-primary"
                                >
                                    Koneksi Stok Gudang ke{" "}
                                    {webOverview.connection_label ||
                                        "Website junso.id"}
                                </span>
                            </div>
                            <div className="flex flex-wrap items-center gap-x-4 gap-y-1 text-[12.5px] text-text-muted">
                                <span className="tabular-nums text-text-primary">
                                    Stok Web Terdaftar:{" "}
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
                                {webOverview.last_synced_at && (
                                    <span>
                                        Sinkron:{" "}
                                        {formatDateTime(
                                            webOverview.last_synced_at,
                                        )}
                                    </span>
                                )}
                            </div>
                        </div>

                        <div className="flex flex-wrap items-center gap-2">
                            {canViewReports && (
                                <button
                                    type="button"
                                    disabled={webSyncBusy !== null}
                                    onClick={() => runWebSync("push")}
                                    className="inline-flex h-10 items-center gap-1.5 rounded-lg bg-navy px-3.5 text-[13px] font-medium text-white transition-colors duration-150 hover:bg-navy-hover disabled:opacity-60 sm:h-9"
                                >
                                    <RefreshCw
                                        className={`h-3.5 w-3.5 ${webSyncBusy === "push" ? "animate-spin" : ""}`}
                                    />
                                    {webSyncBusy === "push"
                                        ? "Mengirim..."
                                        : "Kirim Stok Gudang ke Web"}
                                </button>
                            )}
                        </div>
                    </div>
                )}

                <div className="flex flex-col gap-3 rounded-[10px] border border-border-subtle bg-surface p-3.5 sm:flex-row sm:items-center sm:justify-between sm:p-4">
                    <div className="no-scrollbar scroll-fade -mx-1 flex flex-nowrap gap-1.5 overflow-x-auto px-1 sm:mx-0 sm:flex-wrap sm:overflow-visible sm:px-0 sm:[mask-image:none]">
                        {[
                            { key: "all", label: `Semua Item (${allCount})` },
                            {
                                key: "sellable",
                                label: `Produk Jual (${sellableCount})`,
                            },
                            {
                                key: "material",
                                label: `Bahan Kemas (${materialCount})`,
                            },
                            {
                                key: "low_stock",
                                label: `Stok Minimum (${lowStockCount})`,
                            },
                            {
                                key: "bundle",
                                label: `Paket Bundle (${bundleCount})`,
                            },
                        ].map((tab) => (
                            <button
                                key={tab.key}
                                type="button"
                                onClick={() => applyFilter(tab.key)}
                                className={`inline-flex h-9 shrink-0 items-center rounded-lg border px-3 text-[12.5px] font-medium tabular-nums transition-colors duration-150 sm:h-8 ${
                                    filters.filter === tab.key
                                        ? "border-navy bg-navy text-white"
                                        : "border-border-subtle bg-surface-muted/60 text-text-secondary hover:border-navy/40 hover:text-text-primary"
                                }`}
                            >
                                {tab.label}
                            </button>
                        ))}
                    </div>

                    <form
                        onSubmit={(e) => {
                            e.preventDefault();
                            applyFilter(filters.filter, search);
                        }}
                        className="flex w-full gap-2 sm:w-auto"
                    >
                        <div className="relative flex-1 sm:w-60">
                            <Search className="pointer-events-none absolute top-1/2 left-3 h-4 w-4 -translate-y-1/2 text-text-muted" />
                            <input
                                value={search}
                                onChange={(e) => setSearch(e.target.value)}
                                placeholder="Cari kode SKU atau nama..."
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

                {/* Tabel Desktop */}
                <div className="hidden overflow-x-auto rounded-[10px] border border-border-subtle bg-surface md:block">
                    <table className="w-full min-w-[780px] text-left text-[13px]">
                        <thead className="border-b border-border-subtle bg-surface-muted/70 text-[12px] font-medium text-text-muted">
                            <tr>
                                <th className="px-4 py-3">Produk</th>
                                <th className="px-4 py-3 text-right">
                                    Harga Jual
                                </th>
                                <th className="px-4 py-3 text-right">
                                    Stok Toko Online
                                    <InfoTip text="Stok gudang Toko Online, yang dipakai Shopee, TikTok dan website. Stok gudang Acara Event ditulis di bawahnya dan tidak dikirim ke marketplace." />
                                </th>
                                <th className="px-4 py-3 text-right">
                                    Siap Jual / Aman
                                    <InfoTip text="Stok Siap Jual = Stok Gudang dikurangi Cadangan Aman untuk mencegah oversell di marketplace. Label ±hr adalah perkiraan hari sebelum stok habis." />
                                </th>
                                <th className="px-4 py-3">
                                    Tersambung di Toko
                                </th>
                                <th className="px-4 py-3 text-right">Aksi</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-border-subtle">
                            {skus.length === 0 ? (
                                <tr>
                                    <td
                                        colSpan={6}
                                        className="px-4 py-8 text-center text-text-muted"
                                    >
                                        Belum ada data produk. Klik “Tambah
                                        Produk / Paket” di kanan atas untuk
                                        memulai.
                                    </td>
                                </tr>
                            ) : (
                                skus.map((sku) => (
                                    <tr
                                        key={sku.id}
                                        className="hover:bg-surface-muted/40"
                                    >
                                        <td className="px-4 py-3">
                                            <div className="flex flex-wrap items-center gap-1.5">
                                                <span className="font-mono font-semibold text-navy">
                                                    {sku.sku}
                                                </span>
                                                {sku.accurate_code &&
                                                    sku.accurate_code.toUpperCase() !==
                                                        sku.sku.toUpperCase() && (
                                                        <span className="rounded border border-slate-200 bg-slate-100 px-1.5 py-0.5 font-mono text-[11px] font-semibold text-slate-700">
                                                            Kode:{" "}
                                                            {sku.accurate_code}
                                                        </span>
                                                    )}
                                                {sku.is_bundle && (
                                                    <span className="rounded border border-indigo-200 bg-indigo-50 px-1.5 py-0.5 text-[11px] font-semibold text-navy">
                                                        Paket
                                                    </span>
                                                )}
                                                {sku.is_sellable === false && (
                                                    <span className="rounded border border-amber-200 bg-amber-50 px-1.5 py-0.5 text-[11px] font-semibold text-amber-800">
                                                        Gudang Internal
                                                    </span>
                                                )}
                                                {!sku.is_active && (
                                                    <span className="rounded border border-border-subtle bg-surface-muted px-1.5 py-0.5 text-[11px] font-semibold text-text-muted">
                                                        Nonaktif
                                                    </span>
                                                )}
                                            </div>
                                            <p className="mt-0.5 font-semibold text-text-primary">
                                                {sku.name}
                                            </p>
                                            {(sku.category_name ||
                                                sku.unit) && (
                                                <p className="mt-0.5 text-[11px] text-text-muted">
                                                    {sku.category_name ||
                                                        "Umum"}{" "}
                                                    · Satuan {sku.unit || "PCS"}
                                                </p>
                                            )}
                                            {sku.is_bundle &&
                                                sku.bundle_items.length > 0 && (
                                                    <p className="mt-0.5 text-[11px] text-text-muted">
                                                        Isi:{" "}
                                                        {sku.bundle_items
                                                            .map(
                                                                (b) =>
                                                                    `${b.component_sku} x${b.qty}`,
                                                            )
                                                            .join(" + ")}
                                                    </p>
                                                )}
                                        </td>
                                        <td className="tabular-nums px-4 py-2.5 text-right font-medium whitespace-nowrap">
                                            {sku.price !== null ? (
                                                formatRupiah(sku.price)
                                            ) : (
                                                <span className="text-[11px] font-normal text-text-muted">
                                                    Fokus Gudang
                                                </span>
                                            )}
                                        </td>
                                        <td className="tabular-nums px-4 py-3 text-right">
                                            <span
                                                className={`text-sm font-semibold ${
                                                    sku.is_low
                                                        ? "text-danger"
                                                        : "text-text-primary"
                                                }`}
                                            >
                                                {sku.effective_stock}
                                            </span>
                                            {(sku.event_stock ?? 0) > 0 && (
                                                <span className="block text-[11px] font-medium text-navy">
                                                    Acara Event:{" "}
                                                    {sku.event_stock}
                                                </span>
                                            )}
                                            {sku.is_bundle && (
                                                <span className="block text-[11px] text-text-muted">
                                                    Hitung otomatis
                                                </span>
                                            )}
                                        </td>
                                        <td className="tabular-nums px-4 py-3 text-right">
                                            <span className="font-semibold text-emerald-700">
                                                Jual: {sku.available_stock}
                                            </span>
                                            <span className="block text-[11px] text-text-muted">
                                                Cadangan: {sku.safety_buffer}
                                            </span>
                                            {sku.forecast &&
                                                (sku.forecast
                                                    .days_of_inventory !==
                                                    null ||
                                                    sku.forecast.urgency ===
                                                        "critical") && (
                                                    <span
                                                        title={`Terjual 30 hari: ${sku.forecast.sold_30d} pcs (${sku.forecast.avg_daily_sales}/hr)${sku.forecast.suggested_po_qty > 0 ? ` · Saran PO: +${sku.forecast.suggested_po_qty} pcs` : ""}`}
                                                        className={`mt-1 inline-block rounded-full border px-1.5 py-0.5 text-[10px] font-semibold ${
                                                            sku.forecast
                                                                .urgency ===
                                                            "critical"
                                                                ? "border-rose-200 bg-rose-50 text-rose-700"
                                                                : sku.forecast
                                                                        .urgency ===
                                                                    "warning"
                                                                  ? "border-amber-200 bg-amber-50 text-amber-800"
                                                                  : "border-emerald-200 bg-emerald-50 text-emerald-700"
                                                        }`}
                                                    >
                                                        {sku.forecast
                                                            .days_of_inventory !==
                                                        null
                                                            ? `±${sku.forecast.days_of_inventory} hr`
                                                            : "Perlu restock"}
                                                    </span>
                                                )}
                                        </td>
                                        <td className="px-4 py-3">
                                            <div className="flex flex-wrap gap-1">
                                                {sku.listings.length === 0 ? (
                                                    <span className="text-text-muted">
                                                        Belum ada
                                                    </span>
                                                ) : (
                                                    sku.listings.map((l) =>
                                                        showProductTools ? (
                                                            <div
                                                                key={l.id}
                                                                className="inline-flex items-center overflow-hidden rounded-lg border border-border-subtle"
                                                            >
                                                                <button
                                                                    type="button"
                                                                    onClick={() =>
                                                                        toggleListing(
                                                                            l,
                                                                        )
                                                                    }
                                                                    title="Klik untuk aktif/matikan kirim stok otomatis ke toko ini"
                                                                    className={`px-2 py-0.5 text-[11px] font-semibold ${
                                                                        l.sync_stock
                                                                            ? channelBadgeClass(
                                                                                  l.channel_code,
                                                                              )
                                                                            : "bg-surface-muted text-text-muted line-through"
                                                                    }`}
                                                                >
                                                                    {
                                                                        l.channel_name
                                                                    }{" "}
                                                                    (
                                                                    {l.last_synced_stock ??
                                                                        "-"}
                                                                    )
                                                                </button>
                                                                <button
                                                                    type="button"
                                                                    onClick={() =>
                                                                        guard(
                                                                            "products.edit",
                                                                            () =>
                                                                                setRemapping(
                                                                                    {
                                                                                        listing:
                                                                                            l,
                                                                                        currentSku:
                                                                                            sku,
                                                                                    },
                                                                                ),
                                                                        )
                                                                    }
                                                                    title={`Pindahkan listing ${l.external_sku || l.channel_name} ke Master SKU lain`}
                                                                    aria-label="Pindahkan SKU listing"
                                                                    className="border-l border-border-subtle bg-surface px-1.5 py-0.5 text-text-muted hover:bg-surface-muted hover:text-navy"
                                                                >
                                                                    <ArrowRightLeft className="h-3 w-3" />
                                                                </button>
                                                            </div>
                                                        ) : (
                                                            <span
                                                                key={l.id}
                                                                className={`rounded-lg border px-2 py-0.5 text-[11px] font-semibold ${
                                                                    l.sync_stock
                                                                        ? channelBadgeClass(
                                                                              l.channel_code,
                                                                          )
                                                                        : "border-border-subtle bg-surface-muted text-text-muted line-through"
                                                                }`}
                                                            >
                                                                {l.channel_name}{" "}
                                                                (
                                                                {l.last_synced_stock ??
                                                                    "-"}
                                                                )
                                                            </span>
                                                        ),
                                                    )
                                                )}
                                            </div>
                                        </td>
                                        <td className="px-4 py-2.5 text-right">
                                            <div className="inline-flex flex-wrap items-center justify-end gap-1">
                                                {showProductTools && (
                                                    <>
                                                        <button
                                                            type="button"
                                                            onClick={() =>
                                                                openEdit(sku)
                                                            }
                                                            className="inline-flex items-center gap-1 whitespace-nowrap rounded-lg border border-border-subtle px-2 py-1 text-[11px] font-semibold text-text-primary hover:border-navy hover:text-navy"
                                                        >
                                                            <Pencil className="h-3 w-3" />
                                                            Edit
                                                        </button>
                                                        <button
                                                            type="button"
                                                            onClick={() =>
                                                                openLink(sku)
                                                            }
                                                            className="inline-flex items-center gap-1 whitespace-nowrap rounded-lg border border-border-subtle px-2 py-1 text-[11px] font-semibold text-text-primary hover:border-navy hover:text-navy"
                                                            title="Tautkan SKU ini ke ID Shopee, TikTok, atau Website"
                                                        >
                                                            <Link2 className="h-3 w-3" />
                                                            Tautkan
                                                        </button>
                                                    </>
                                                )}
                                                {!sku.is_bundle && (
                                                    <button
                                                        type="button"
                                                        onClick={() =>
                                                            openAdjust(sku)
                                                        }
                                                        className="whitespace-nowrap rounded-lg border border-border-subtle px-2 py-1 text-[11px] font-semibold text-text-primary hover:border-navy hover:text-navy"
                                                    >
                                                        Stok
                                                    </button>
                                                )}
                                                <button
                                                    type="button"
                                                    disabled={
                                                        pushingSkuId === sku.id
                                                    }
                                                    onClick={() =>
                                                        handlePushStock(sku.id)
                                                    }
                                                    className="inline-flex items-center gap-1 whitespace-nowrap rounded-lg border border-indigo-200 bg-indigo-50/70 px-2 py-1 text-[11px] font-semibold text-navy hover:bg-navy hover:text-white disabled:opacity-60"
                                                >
                                                    <RefreshCw
                                                        className={`h-3 w-3 ${pushingSkuId === sku.id ? "animate-spin" : ""}`}
                                                    />
                                                    {pushingSkuId === sku.id
                                                        ? "Kirim..."
                                                        : "Push"}
                                                </button>
                                                <RecordHistoryButton
                                                    type="produk"
                                                    id={sku.id}
                                                />
                                            </div>
                                        </td>
                                    </tr>
                                ))
                            )}
                        </tbody>
                    </table>
                </div>

                {/* Daftar Mobile (< md): satu bidang putih, nama & SKU rata kiri, stok & status rata kanan */}
                <div className="overflow-hidden rounded-[10px] border border-border-subtle bg-surface md:hidden">
                    {skus.length === 0 ? (
                        <div className="p-8 text-center text-[14px] text-text-muted">
                            Belum ada data produk untuk filter ini.
                        </div>
                    ) : (
                        <div className="divide-y divide-border-subtle">
                        {skus.map((sku) => (
                            <div
                                key={sku.id}
                                className="p-4"
                            >
                                <div className="flex items-start justify-between gap-3">
                                    <div className="min-w-0 flex-1">
                                        <p className="break-words text-[15px] leading-snug font-semibold text-text-primary">
                                            {sku.name}
                                        </p>
                                        <div className="mt-1 flex flex-wrap items-center gap-1.5">
                                            <span className="break-all font-mono text-[13px] font-medium text-text-muted">
                                                {sku.sku}
                                            </span>
                                            {sku.accurate_code && (
                                                <span className="rounded border border-border-subtle bg-surface-muted px-1.5 py-0.5 font-mono text-[11px] text-text-muted">
                                                    Kode: {sku.accurate_code}
                                                </span>
                                            )}
                                            {sku.is_bundle && (
                                                <span className="rounded border border-indigo-200 bg-indigo-50 px-1.5 py-0.5 text-[11.5px] font-semibold text-navy">
                                                    Paket
                                                </span>
                                            )}
                                            {sku.is_sellable === false && (
                                                <span className="rounded border border-slate-200 bg-slate-100 px-1.5 py-0.5 text-[11px] font-semibold text-slate-700">
                                                    Gudang Internal
                                                </span>
                                            )}
                                            {!sku.is_active && (
                                                <span className="rounded border border-border-subtle bg-surface-muted px-1.5 py-0.5 text-[11.5px] font-semibold text-text-muted">
                                                    Nonaktif
                                                </span>
                                            )}
                                        </div>
                                        {(sku.category_name || sku.unit) && (
                                            <p className="mt-1 text-[12.5px] text-text-muted">
                                                {[
                                                    sku.category_name,
                                                    sku.unit,
                                                ]
                                                    .filter(Boolean)
                                                    .join(" · ")}
                                            </p>
                                        )}
                                        {sku.price !== null && (
                                            <p className="tabular-nums mt-0.5 text-[13.5px] font-medium text-text-secondary">
                                                {formatRupiah(sku.price)}
                                            </p>
                                        )}
                                        {sku.is_bundle &&
                                            sku.bundle_items.length > 0 && (
                                                <p className="mt-1 text-[12px] text-text-muted">
                                                    Isi:{" "}
                                                    {sku.bundle_items
                                                        .map(
                                                            (b) =>
                                                                `${b.component_sku} x${b.qty}`,
                                                        )
                                                        .join(" + ")}
                                                </p>
                                            )}
                                    </div>
                                    <div className="tabular-nums shrink-0 text-right">
                                        <p
                                            className={`text-[20px] leading-none font-semibold ${sku.is_low ? "text-danger" : "text-text-primary"}`}
                                        >
                                            {sku.effective_stock}
                                            <span className="ml-1 text-[12.5px] font-normal text-text-muted">
                                                pcs
                                            </span>
                                        </p>
                                        <p className="mt-1 text-[12px] text-text-muted">
                                            {sku.available_stock} bisa dijual
                                        </p>
                                        {(sku.event_stock ?? 0) > 0 && (
                                            <p className="text-[12px] font-medium text-navy">
                                                Acara Event: {sku.event_stock}
                                            </p>
                                        )}
                                        {sku.forecast &&
                                            (sku.forecast.days_of_inventory !==
                                                null ||
                                                sku.forecast.urgency ===
                                                    "critical") && (
                                                <span
                                                    className={`mt-1.5 inline-block rounded-md border px-2 py-0.5 text-[11px] font-semibold ${
                                                        sku.forecast.urgency ===
                                                        "critical"
                                                            ? "border-rose-200 bg-rose-50 text-danger"
                                                            : sku.forecast
                                                                    .urgency ===
                                                                "warning"
                                                              ? "border-amber-200 bg-[#FFFBEB] text-amber-800"
                                                              : "border-emerald-200 bg-emerald-50 text-success"
                                                    }`}
                                                >
                                                    {sku.forecast
                                                        .days_of_inventory !==
                                                    null
                                                        ? `Habis ±${sku.forecast.days_of_inventory}h`
                                                        : "Perlu restock"}
                                                </span>
                                            )}
                                    </div>
                                </div>
                                {sku.listings.length > 0 && (
                                    <div className="mt-2.5 flex flex-wrap gap-1.5">
                                        {sku.listings.map((l) =>
                                            showProductTools ? (
                                                <div
                                                    key={l.id}
                                                    className="inline-flex items-center overflow-hidden rounded-md border border-border-subtle"
                                                >
                                                    <button
                                                        type="button"
                                                        onClick={() =>
                                                            toggleListing(l)
                                                        }
                                                        className={`px-2 py-0.5 text-[11px] font-medium tabular-nums ${
                                                            l.sync_stock
                                                                ? channelBadgeClass(
                                                                      l.channel_code,
                                                                  )
                                                                : "bg-surface-muted text-text-muted line-through"
                                                        }`}
                                                    >
                                                        {l.channel_name} (
                                                        {l.last_synced_stock ??
                                                            "-"}
                                                        )
                                                    </button>
                                                    <button
                                                        type="button"
                                                        onClick={() =>
                                                            guard(
                                                                "products.edit",
                                                                () =>
                                                                    setRemapping(
                                                                        {
                                                                            listing:
                                                                                l,
                                                                            currentSku:
                                                                                sku,
                                                                        },
                                                                    ),
                                                            )
                                                        }
                                                        title="Pindahkan listing ke SKU lain"
                                                        aria-label="Pindahkan listing"
                                                        className="border-l border-border-subtle bg-surface px-1.5 py-0.5 text-text-muted hover:text-navy"
                                                    >
                                                        <ArrowRightLeft className="h-3 w-3" />
                                                    </button>
                                                </div>
                                            ) : (
                                                <span
                                                    key={l.id}
                                                    className={`rounded-md border px-1.5 py-0.5 text-[11px] font-medium tabular-nums ${
                                                        l.sync_stock
                                                            ? channelBadgeClass(
                                                                  l.channel_code,
                                                              )
                                                            : "border-border-subtle bg-surface-muted text-text-muted line-through"
                                                    }`}
                                                >
                                                    {l.channel_name} (
                                                    {l.last_synced_stock ?? "-"}
                                                    )
                                                </span>
                                            ),
                                        )}
                                    </div>
                                )}
                                <div className="mt-3.5 flex flex-wrap gap-2 border-t border-border-subtle pt-3">
                                    {showProductTools && (
                                        <>
                                            <button
                                                type="button"
                                                onClick={() => openEdit(sku)}
                                                aria-label={`Edit produk ${sku.sku}`}
                                                title="Edit produk"
                                                className="inline-flex h-12 w-12 shrink-0 items-center justify-center rounded-lg border border-border-subtle text-text-secondary hover:bg-surface-muted hover:text-navy"
                                            >
                                                <Pencil className="h-4 w-4" />
                                            </button>
                                            <button
                                                type="button"
                                                onClick={() => openLink(sku)}
                                                aria-label={`Tautan toko ${sku.sku}`}
                                                title="Tautan toko"
                                                className="inline-flex h-12 w-12 shrink-0 items-center justify-center rounded-lg border border-border-subtle text-text-secondary hover:bg-surface-muted hover:text-navy"
                                            >
                                                <Link2 className="h-4 w-4" />
                                            </button>
                                        </>
                                    )}
                                    {!sku.is_bundle && (
                                        <button
                                            type="button"
                                            onClick={() => openAdjust(sku)}
                                            className={`${btn.secondary} flex-1 px-2.5`}
                                        >
                                            Ubah stok
                                        </button>
                                    )}
                                    <button
                                        type="button"
                                        disabled={pushingSkuId === sku.id}
                                        onClick={() => handlePushStock(sku.id)}
                                        className={`${btn.primary} flex-1 px-2.5`}
                                    >
                                        <RefreshCw
                                            className={
                                                pushingSkuId === sku.id
                                                    ? "animate-spin"
                                                    : ""
                                            }
                                        />
                                        {pushingSkuId === sku.id
                                            ? "Mengirim…"
                                            : "Kirim ke toko"}
                                    </button>
                                </div>
                            </div>
                        ))}
                        </div>
                    )}
                </div>

                <SectionCard title="Riwayat Mutasi Stok">
                    {movements.length === 0 ? (
                        <p className="py-6 text-center text-xs text-text-muted">
                            Belum ada riwayat mutasi stok.
                        </p>
                    ) : (
                        <>
                            <div className="space-y-2 md:hidden">
                                {movements.map((m) => (
                                    <div
                                        key={m.id}
                                        className="rounded-xl border border-border-subtle bg-surface-muted/40 p-3 text-xs"
                                    >
                                        <div className="flex items-center justify-between gap-2">
                                            <span className="font-mono font-semibold text-navy">
                                                {m.sku}
                                            </span>
                                            <span
                                                className={`tabular-nums rounded-lg px-2 py-0.5 text-[11px] font-semibold ${
                                                    m.delta >= 0
                                                        ? "bg-emerald-50 text-emerald-700"
                                                        : "bg-rose-50 text-danger"
                                                }`}
                                            >
                                                {m.delta > 0
                                                    ? `+${m.delta}`
                                                    : m.delta}
                                                {" → "}Sisa {m.stock_after}
                                            </span>
                                        </div>
                                        <div className="mt-1.5 flex flex-wrap items-center justify-between gap-1 text-[11px] text-text-muted">
                                            <span>{m.source}</span>
                                            <span className="tabular-nums">
                                                {formatDateTime(m.created_at)}
                                            </span>
                                        </div>
                                        {(m.note ?? m.reference_id) && (
                                            <p className="mt-0.5 text-[11px] text-text-muted">
                                                {m.note ?? m.reference_id}
                                            </p>
                                        )}
                                    </div>
                                ))}
                            </div>

                            <div className="hidden overflow-x-auto md:block">
                                <table className="w-full text-left text-xs">
                                    <thead className="border-b border-border-subtle text-[11px] font-semibold text-text-muted">
                                        <tr>
                                            <th className="py-2 pr-3">Waktu</th>
                                            <th className="py-2 pr-3">
                                                Kode Produk
                                            </th>
                                            <th className="py-2 pr-3 text-right">
                                                Perubahan
                                            </th>
                                            <th className="py-2 pr-3 text-right">
                                                Sisa Akhir
                                            </th>
                                            <th className="py-2 pr-3">
                                                Asal Kejadian
                                            </th>
                                            <th className="py-2">Keterangan</th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-border-subtle tabular-nums">
                                        {movements.map((m) => (
                                            <tr key={m.id}>
                                                <td className="py-2 pr-3 text-text-muted">
                                                    {formatDateTime(
                                                        m.created_at,
                                                    )}
                                                </td>
                                                <td className="py-2 pr-3 font-mono font-semibold text-navy">
                                                    {m.sku}
                                                </td>
                                                <td
                                                    className={`py-2 pr-3 text-right font-semibold ${
                                                        m.delta >= 0
                                                            ? "text-emerald-700"
                                                            : "text-danger"
                                                    }`}
                                                >
                                                    {m.delta > 0
                                                        ? `+${m.delta}`
                                                        : m.delta}
                                                </td>
                                                <td className="py-2 pr-3 text-right font-semibold">
                                                    {m.stock_after}
                                                </td>
                                                <td className="py-2 pr-3 text-text-muted">
                                                    {m.source}
                                                </td>
                                                <td className="py-2 text-text-muted">
                                                    {m.note ??
                                                        m.reference_id ??
                                                        "—"}
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        </>
                    )}
                </SectionCard>
                    </>
                )}

                {showCreate && (
                    <AccurateSkuFormModal
                        mode="create"
                        componentOptions={componentOptions}
                        categoryOptions={categoryOptions}
                        warehouses={warehouseStock?.warehouses ?? []}
                        canViewReports={canViewReports}
                        onClose={() => setShowCreate(false)}
                    />
                )}

                {editing && (
                    <AccurateSkuFormModal
                        mode="edit"
                        sku={editing}
                        componentOptions={componentOptions}
                        categoryOptions={categoryOptions}
                        warehouses={warehouseStock?.warehouses ?? []}
                        warehouseStockRow={warehouseStock?.rows.find(
                            (r) => r.id === editing.id,
                        )}
                        canViewReports={canViewReports}
                        onClose={() => setEditing(null)}
                    />
                )}

                {linking && (
                    <LinkListingModal
                        sku={linking}
                        channels={channelOptions}
                        onClose={() => setLinking(null)}
                    />
                )}

                {remapping && (
                    <RemapListingModal
                        listing={remapping.listing}
                        currentSku={remapping.currentSku}
                        skuOptions={allSkuOptions}
                        onClose={() => setRemapping(null)}
                    />
                )}

                {adjusting && (
                    <AdjustStockModal
                        sku={adjusting}
                        onClose={() => setAdjusting(null)}
                    />
                )}

                {showImportCsv && (
                    <ImportAccurateCsvModal
                        canViewReports={canViewReports}
                        onClose={() => setShowImportCsv(false)}
                    />
                )}
            </div>
        </>
    );
}

function ImportAccurateCsvModal({
    canViewReports,
    onClose,
}: {
    canViewReports: boolean;
    onClose: () => void;
}) {
    const form = useForm<{ csv_file: File | null }>({
        csv_file: null,
    });

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        form.post("/inventory/import-accurate", {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: () => onClose(),
        });
    };

    return (
        <SidePanel
            title="Impor Excel Barang"
            description="Unggah Excel Accurate (Daftar Barang, Faktur, Penjualan, atau Bank) untuk sinkron SKU dan stok."
            onClose={onClose}
        >
            <form onSubmit={submit} className="space-y-4">
                <div>
                    <div className="mb-1.5 flex items-center justify-between gap-2">
                        <label className="block text-xs font-semibold text-text-primary">
                            Pilih File Excel atau CSV
                        </label>
                        {canViewReports && (
                            <a
                                href="/inventory/export-accurate"
                                className="inline-flex items-center gap-1 text-[11px] font-semibold text-navy hover:underline"
                            >
                                <Download className="h-3 w-3" />
                                Unduh Template Excel
                            </a>
                        )}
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
                        {form.processing ? "Mengimpor..." : "Mulai Impor"}
                    </button>
                </div>
            </form>
        </SidePanel>
    );
}

type AccurateAccounts = {
    barang_terkirim: string;
    pembelian_belum_tertagih: string;
    penjualan: string;
    diskon_penjualan: string;
    retur_penjualan: string;
    retur_pembelian: string;
};

const DEFAULT_ACCURATE_ACCOUNTS: AccurateAccounts = {
    barang_terkirim: "110402",
    pembelian_belum_tertagih: "210203",
    penjualan: "400001",
    diskon_penjualan: "400004",
    retur_penjualan: "400003",
    retur_pembelian: "110401",
};

function AccurateSkuFormModal({
    mode,
    sku,
    componentOptions,
    categoryOptions,
    warehouses,
    warehouseStockRow,
    canViewReports,
    onClose,
}: {
    mode: "create" | "edit";
    sku?: SkuRow;
    componentOptions: Array<{
        id: number;
        sku: string;
        name: string;
        stock_on_hand: number;
    }>;
    categoryOptions: string[];
    warehouses: WarehouseStockData["warehouses"];
    warehouseStockRow?: WarehouseStockData["rows"][number];
    canViewReports: boolean;
    onClose: () => void;
}) {
    const [tab, setTab] = useState<"umum" | "penjualan" | "akun">("umum");
    const [skuTouched, setSkuTouched] = useState(mode === "edit");

    const initialWarehouseStocks = warehouses.reduce<Record<number, number>>(
        (acc, w) => {
            acc[w.id] = warehouseStockRow?.qty[w.code] ?? 0;

            return acc;
        },
        {},
    );

    const form = useForm<{
        sku: string;
        accurate_code: string;
        name: string;
        category_name: string;
        item_type: string;
        unit: string;
        price: number;
        cost_price: number;
        packaging_cost: number;
        stock_on_hand: number;
        safety_buffer: number;
        is_active: boolean;
        is_sellable: boolean;
        is_bundle: boolean;
        accounting_codes: AccurateAccounts;
        bundle_items: Array<{ component_sku_id: number; qty: number }>;
        warehouse_stocks: Record<number, number>;
    }>({
        sku: sku?.sku ?? "",
        accurate_code: sku?.accurate_code ?? sku?.sku ?? "",
        name: sku?.name ?? "",
        category_name: sku?.category_name ?? "Skincare",
        item_type: sku?.item_type ?? "INV",
        unit: sku?.unit ?? (sku?.is_bundle ? "Paket" : "PCS"),
        price: sku?.price ?? 0,
        cost_price: sku?.cost_price ?? 0,
        packaging_cost: sku?.packaging_cost ?? 0,
        stock_on_hand: sku?.stock_on_hand ?? 0,
        safety_buffer: sku?.safety_buffer ?? 2,
        is_active: sku?.is_active ?? true,
        is_sellable: sku ? sku.is_sellable !== false : true,
        is_bundle: sku?.is_bundle ?? false,
        accounting_codes: {
            ...DEFAULT_ACCURATE_ACCOUNTS,
            ...(sku?.accounting_codes ?? {}),
        },
        bundle_items:
            sku?.bundle_items.map((b) => ({
                component_sku_id: b.component_sku_id,
                qty: b.qty,
            })) ?? [],
        warehouse_stocks: initialWarehouseStocks,
    });

    const totalWarehouseQty = Object.values(form.data.warehouse_stocks).reduce(
        (sum, q) => sum + Math.max(0, Number(q) || 0),
        0,
    );

    const setWarehouseQty = (warehouseId: number, qty: number) => {
        form.setData("warehouse_stocks", {
            ...form.data.warehouse_stocks,
            [warehouseId]: Math.max(0, Math.floor(qty || 0)),
        });
    };

    const addComponent = () => {
        const candidates = componentOptions.filter((c) => c.id !== sku?.id);
        if (candidates.length === 0) return;
        form.setData("bundle_items", [
            ...form.data.bundle_items,
            { component_sku_id: candidates[0].id, qty: 1 },
        ]);
    };

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        if (mode === "create") {
            form.post("/inventory/skus", {
                preserveScroll: true,
                onSuccess: () => onClose(),
            });
            return;
        }
        if (sku) {
            form.put(`/inventory/skus/${sku.id}`, {
                preserveScroll: true,
                onSuccess: () => onClose(),
            });
        }
    };

    const setAccount = (key: keyof AccurateAccounts, value: string) => {
        form.setData("accounting_codes", {
            ...form.data.accounting_codes,
            [key]: value,
        });
    };

    const firstError = Object.values(form.errors).filter(Boolean)[0];

    return (
        <SidePanel
            title={
                mode === "create"
                    ? "Tambah Barang"
                    : `Edit Barang (${sku?.sku})`
            }
            description="Lengkapi detail barang, harga jual, dan stok per gudang."
            onClose={onClose}
        >
            <form onSubmit={submit} className="space-y-4">
                {firstError && (
                    <div
                        role="alert"
                        className="rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-xs font-medium text-rose-800"
                    >
                        {firstError}
                    </div>
                )}
                <div className="no-scrollbar flex gap-1.5 overflow-x-auto rounded-xl border border-border-subtle bg-surface-muted/50 p-1 text-xs font-semibold">
                    {[
                        { id: "umum" as const, label: "1. Informasi Barang" },
                        {
                            id: "penjualan" as const,
                            label: "2. Harga dan Stok",
                        },
                        { id: "akun" as const, label: "3. Akun Perkiraan" },
                    ].map((t) => (
                        <button
                            key={t.id}
                            type="button"
                            onClick={() => setTab(t.id)}
                            className={`flex-1 whitespace-nowrap rounded-lg px-2.5 py-1.5 transition ${
                                tab === t.id
                                    ? "bg-navy text-white shadow-xs"
                                    : "text-text-muted hover:text-text-primary"
                            }`}
                        >
                            {t.label}
                        </button>
                    ))}
                </div>

                {tab === "umum" && (
                    <div className="space-y-3">
                        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                            <div>
                                <label className="mb-1 block text-xs font-semibold text-text-primary">
                                    Kategori Barang *
                                </label>
                                <input
                                    list="accurate-category-options"
                                    value={form.data.category_name}
                                    onChange={(e) => {
                                        const val = e.target.value;
                                        form.setData((prev) => ({
                                            ...prev,
                                            category_name: val,
                                            is_sellable:
                                                val.trim().toLowerCase() ===
                                                "umum"
                                                    ? false
                                                    : prev.is_sellable,
                                        }));
                                    }}
                                    placeholder="Skincare / Bundling Package / Umum"
                                    className="w-full rounded-xl border border-border-subtle px-3 py-2 text-xs outline-none focus:border-navy"
                                />
                                <datalist id="accurate-category-options">
                                    {categoryOptions.map((cat) => (
                                        <option key={cat} value={cat} />
                                    ))}
                                </datalist>
                            </div>
                            <div>
                                <label className="mb-1 block text-xs font-semibold text-text-primary">
                                    Jenis Barang
                                </label>
                                <select
                                    value={form.data.item_type}
                                    onChange={(e) =>
                                        form.setData(
                                            "item_type",
                                            e.target.value,
                                        )
                                    }
                                    className="w-full rounded-lg border border-border-subtle bg-surface px-3 py-2 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                                >
                                    <option value="INV">
                                        INV — Persediaan
                                    </option>
                                    <option value="NON">
                                        NON — Non Persediaan
                                    </option>
                                    <option value="SVC">SVC — Jasa</option>
                                    <option value="GRP">
                                        GRP — Grup / Paket
                                    </option>
                                </select>
                            </div>
                        </div>

                        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                            <div>
                                <label className="mb-1 block text-xs font-semibold text-text-primary">
                                    Kode Barang (SKU) *
                                </label>
                                <input
                                    required={mode === "create"}
                                    value={form.data.accurate_code}
                                    onChange={(e) => {
                                        const val = e.target.value;
                                        form.setData((prev) => ({
                                            ...prev,
                                            accurate_code: val,
                                            sku:
                                                mode === "create" && !skuTouched
                                                    ? val.toUpperCase()
                                                    : prev.sku,
                                        }));
                                    }}
                                    placeholder="Contoh: JUNSOFW atau 100039"
                                    className="w-full rounded-xl border border-border-subtle px-3 py-2 font-mono text-xs outline-none focus:border-navy"
                                />
                            </div>
                            <div>
                                <label className="mb-1 block text-xs font-semibold text-text-primary">
                                    SKU CRM Junso *
                                </label>
                                <input
                                    required
                                    disabled={mode === "edit"}
                                    value={form.data.sku}
                                    onChange={(e) => {
                                        setSkuTouched(true);
                                        form.setData(
                                            "sku",
                                            e.target.value.toUpperCase(),
                                        );
                                    }}
                                    placeholder="JUNSOFW"
                                    className="w-full rounded-lg border border-border-subtle px-3 py-2 font-mono text-[14px] sm:text-[13px] outline-none focus:border-navy disabled:bg-surface-muted"
                                />
                                {form.errors.sku && (
                                    <p className="mt-1 text-[11px] text-rose-600">
                                        {form.errors.sku}
                                    </p>
                                )}
                            </div>
                        </div>

                        <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
                            <div className="sm:col-span-2">
                                <label className="mb-1 block text-xs font-semibold text-text-primary">
                                    Nama Barang *
                                </label>
                                <input
                                    required
                                    value={form.data.name}
                                    onChange={(e) =>
                                        form.setData("name", e.target.value)
                                    }
                                    placeholder="Contoh: JUNSO SUN SCREEN SPRAY 2"
                                    className="w-full rounded-lg border border-border-subtle px-3.5 py-2 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                                />
                                {form.errors.name && (
                                    <p className="mt-1 text-[11px] text-rose-600">
                                        {form.errors.name}
                                    </p>
                                )}
                            </div>
                            <div>
                                <label className="mb-1 block text-xs font-semibold text-text-primary">
                                    Satuan
                                </label>
                                <input
                                    list="accurate-unit-options"
                                    value={form.data.unit}
                                    onChange={(e) =>
                                        form.setData("unit", e.target.value)
                                    }
                                    className="w-full rounded-lg border border-border-subtle px-3 py-2 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                                />
                                <datalist id="accurate-unit-options">
                                    <option value="PCS" />
                                    <option value="Paket" />
                                    <option value="Box" />
                                    <option value="Botol" />
                                </datalist>
                            </div>
                        </div>

                        <div className="space-y-2 pt-1">
                            <label className="flex items-center gap-2 rounded-xl border border-border-subtle bg-surface-muted/50 px-3 py-2 text-xs">
                                <input
                                    type="checkbox"
                                    checked={form.data.is_sellable}
                                    onChange={(e) =>
                                        form.setData(
                                            "is_sellable",
                                            e.target.checked,
                                        )
                                    }
                                    className="accent-navy"
                                />
                                Dapat dijual di toko / katalog jual (hapus
                                centang jika Bahan Kemas atau stok internal)
                            </label>

                            <label className="flex items-center gap-2 rounded-xl border border-border-subtle bg-surface-muted/50 px-3 py-2 text-xs">
                                <input
                                    type="checkbox"
                                    checked={form.data.is_bundle}
                                    onChange={(e) =>
                                        form.setData(
                                            "is_bundle",
                                            e.target.checked,
                                        )
                                    }
                                    className="accent-navy"
                                />
                                Bundling / Grup (stok otomatis dihitung dari SKU
                                penyusun)
                            </label>

                            <label className="flex items-center gap-2 rounded-xl border border-border-subtle bg-surface-muted/50 px-3 py-2 text-xs">
                                <input
                                    type="checkbox"
                                    checked={!form.data.is_active}
                                    onChange={(e) =>
                                        form.setData(
                                            "is_active",
                                            !e.target.checked,
                                        )
                                    }
                                    className="accent-navy"
                                />
                                Non Aktif (centang untuk menonaktifkan barang)
                            </label>
                        </div>

                        {!form.data.is_bundle && warehouses.length > 0 && (
                            <div className="space-y-2 rounded-xl border border-teal-200 bg-teal-50/40 p-3">
                                <div className="flex flex-wrap items-center justify-between gap-2">
                                    <div>
                                        <p className="text-xs font-semibold text-navy">
                                            Stok per Gudang ({warehouses.length}{" "}
                                            Gudang)
                                        </p>
                                        <p className="text-[11px] text-text-muted">
                                            Terpisah dari stok toko online
                                            (Website, TikTok Shop, dan Shopee).
                                        </p>
                                    </div>
                                    <span className="rounded-md bg-white px-2 py-0.5 text-[11px] font-semibold text-navy shadow-2xs tabular-nums">
                                        Total {totalWarehouseQty.toLocaleString("id-ID")} {form.data.unit || "PCS"}
                                    </span>
                                </div>
                                <div className="grid grid-cols-2 gap-2 sm:grid-cols-3">
                                    {warehouses.map((w) => (
                                        <label
                                            key={w.id}
                                            className="rounded-lg border border-border-subtle bg-surface px-2.5 py-2 text-[11px]"
                                        >
                                            <span className="block font-semibold text-text-primary">
                                                {w.name}
                                            </span>
                                            <input
                                                type="number"
                                                min={0}
                                                value={
                                                    form.data.warehouse_stocks[
                                                        w.id
                                                    ] ?? 0
                                                }
                                                onChange={(e) =>
                                                    setWarehouseQty(
                                                        w.id,
                                                        Number(e.target.value),
                                                    )
                                                }
                                                className="mt-1 h-8 w-full rounded-md border border-border-subtle px-2 text-right text-[14px] sm:text-[13px] font-semibold tabular-nums outline-none focus:border-navy"
                                            />
                                        </label>
                                    ))}
                                </div>
                            </div>
                        )}

                        {form.data.is_bundle && (
                            <div className="space-y-2 rounded-xl border border-border-subtle bg-surface-muted/40 p-3">
                                <div className="flex items-center justify-between">
                                    <span className="text-xs font-semibold text-text-primary">
                                        Rincian Komponen Bundling
                                    </span>
                                    <button
                                        type="button"
                                        onClick={addComponent}
                                        className="text-xs font-semibold text-navy hover:underline"
                                    >
                                        + Tambah Komponen
                                    </button>
                                </div>
                                {form.data.bundle_items.map((item, idx) => (
                                    <div key={idx} className="flex gap-2">
                                        <select
                                            value={item.component_sku_id}
                                            onChange={(e) => {
                                                const next = [
                                                    ...form.data.bundle_items,
                                                ];
                                                next[idx] = {
                                                    ...next[idx],
                                                    component_sku_id: Number(
                                                        e.target.value,
                                                    ),
                                                };
                                                form.setData(
                                                    "bundle_items",
                                                    next,
                                                );
                                            }}
                                            className="min-w-0 flex-1 rounded-lg border border-border-subtle bg-surface px-2.5 py-2 text-base sm:py-1.5 sm:text-xs"
                                        >
                                            {componentOptions
                                                .filter(
                                                    (opt) => opt.id !== sku?.id,
                                                )
                                                .map((opt) => (
                                                    <option
                                                        key={opt.id}
                                                        value={opt.id}
                                                    >
                                                        {opt.sku} — {opt.name}
                                                    </option>
                                                ))}
                                        </select>
                                        <input
                                            type="number"
                                            min={1}
                                            value={item.qty}
                                            onChange={(e) => {
                                                const next = [
                                                    ...form.data.bundle_items,
                                                ];
                                                next[idx] = {
                                                    ...next[idx],
                                                    qty: Number(e.target.value),
                                                };
                                                form.setData(
                                                    "bundle_items",
                                                    next,
                                                );
                                            }}
                                            className="w-16 shrink-0 rounded-lg border border-border-subtle bg-surface px-2 py-2 text-base sm:py-1.5 sm:text-xs"
                                        />
                                        <button
                                            type="button"
                                            onClick={() =>
                                                form.setData(
                                                    "bundle_items",
                                                    form.data.bundle_items.filter(
                                                        (_, i) => i !== idx,
                                                    ),
                                                )
                                            }
                                            className="shrink-0 rounded-lg border border-rose-200 px-2.5 text-xs text-rose-600"
                                        >
                                            ×
                                        </button>
                                    </div>
                                ))}
                            </div>
                        )}
                    </div>
                )}

                {tab === "penjualan" && (
                    <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                        <div>
                            <label className="mb-1 block text-xs font-semibold text-text-primary">
                                Def. Harga Jual Satuan #1 (Rp)
                            </label>
                            <input
                                type="number"
                                required
                                min={0}
                                value={form.data.price}
                                onChange={(e) =>
                                    form.setData(
                                        "price",
                                        Number(e.target.value),
                                    )
                                }
                                className="w-full rounded-lg border border-border-subtle px-3.5 py-2 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                            />
                        </div>

                        {mode === "create" && !form.data.is_bundle ? (
                            <div>
                                <label className="mb-1 block text-xs font-semibold text-text-primary">
                                    Stok E-Commerce (Website / TikTok / Shopee)
                                </label>
                                <input
                                    type="number"
                                    min={0}
                                    value={form.data.stock_on_hand}
                                    onChange={(e) =>
                                        form.setData(
                                            "stock_on_hand",
                                            Number(e.target.value),
                                        )
                                    }
                                    className="w-full rounded-lg border border-border-subtle px-3.5 py-2 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                                />
                                <p className="mt-1 text-[10px] text-text-muted">
                                    Biarkan 0 bila barang khusus stok gudang fisik di tab pertama.
                                </p>
                            </div>
                        ) : (
                            <div>
                                <label className="mb-1 block text-xs font-semibold text-text-primary">
                                    Stok E-Commerce Saat Ini (Web/TikTok/Shopee)
                                </label>
                                <input
                                    disabled
                                    value={`${sku?.effective_stock ?? 0} ${form.data.unit}`}
                                    className="w-full rounded-lg border border-border-subtle bg-surface-muted px-3.5 py-2 text-[14px] sm:text-[13px] text-text-muted"
                                />
                            </div>
                        )}

                        <div>
                            <label className="mb-1 block text-xs font-semibold text-text-primary">
                                Stok Minimum / Cadangan Aman
                            </label>
                            <input
                                type="number"
                                required
                                min={0}
                                value={form.data.safety_buffer}
                                onChange={(e) =>
                                    form.setData(
                                        "safety_buffer",
                                        Number(e.target.value),
                                    )
                                }
                                className="w-full rounded-lg border border-border-subtle px-3.5 py-2 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                            />
                        </div>

                        {canViewReports && (
                            <>
                                <div>
                                    <label className="mb-1 block text-xs font-semibold text-text-primary">
                                        HPP Modal / pcs (Rp)
                                    </label>
                                    <input
                                        type="number"
                                        min={0}
                                        disabled={form.data.is_bundle}
                                        value={form.data.cost_price}
                                        onChange={(e) =>
                                            form.setData(
                                                "cost_price",
                                                Number(e.target.value),
                                            )
                                        }
                                        className="w-full rounded-lg border border-border-subtle px-3.5 py-2 text-[14px] sm:text-[13px] outline-none focus:border-navy disabled:bg-surface-muted"
                                    />
                                </div>
                                <div>
                                    <label className="mb-1 block text-xs font-semibold text-text-primary">
                                        Biaya Kemasan (Rp)
                                    </label>
                                    <input
                                        type="number"
                                        min={0}
                                        value={form.data.packaging_cost}
                                        onChange={(e) =>
                                            form.setData(
                                                "packaging_cost",
                                                Number(e.target.value),
                                            )
                                        }
                                        className="w-full rounded-lg border border-border-subtle px-3.5 py-2 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                                    />
                                </div>
                            </>
                        )}
                    </div>
                )}

                {tab === "akun" && (
                    <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                        {[
                            {
                                key: "barang_terkirim" as const,
                                label: "Barang Terkirim",
                            },
                            {
                                key: "pembelian_belum_tertagih" as const,
                                label: "Pembelian Belum Tertagih",
                            },
                            { key: "penjualan" as const, label: "Penjualan" },
                            {
                                key: "diskon_penjualan" as const,
                                label: "Diskon Penjualan",
                            },
                            {
                                key: "retur_penjualan" as const,
                                label: "Retur Penjualan",
                            },
                            {
                                key: "retur_pembelian" as const,
                                label: "Retur Pembelian",
                            },
                        ].map((acc) => (
                            <div key={acc.key}>
                                <label className="mb-1 block text-xs font-semibold text-text-primary">
                                    {acc.label}
                                </label>
                                <input
                                    value={form.data.accounting_codes[acc.key]}
                                    onChange={(e) =>
                                        setAccount(acc.key, e.target.value)
                                    }
                                    className="w-full rounded-lg border border-border-subtle px-3 py-2 font-mono text-[14px] sm:text-[13px] outline-none focus:border-navy"
                                />
                            </div>
                        ))}
                    </div>
                )}

                <div className="flex justify-end gap-2 border-t border-border-subtle pt-3">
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
                        {form.processing
                            ? "Menyimpan..."
                            : mode === "create"
                              ? "Simpan Barang"
                              : "Simpan Perubahan"}
                    </button>
                </div>
            </form>
        </SidePanel>
    );
}

function LinkListingModal({
    sku,
    channels,
    onClose,
}: {
    sku: SkuRow;
    channels: Array<{ id: number; code: string; name: string }>;
    onClose: () => void;
}) {
    const defaultChannel =
        channels.find((c) => c.code !== "web_junso") ?? channels[0];
    const form = useForm({
        channel_id: defaultChannel?.id ?? 1,
        external_product_id: "",
        external_variant_id: "",
        external_sku: sku.sku,
        sync_stock: true,
    });

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        form.post(`/inventory/skus/${sku.id}/listings`, {
            preserveScroll: true,
            onSuccess: () => onClose(),
        });
    };

    const linkErr = Object.values(form.errors).filter(Boolean)[0];

    return (
        <SidePanel
            title={`Tautkan ${sku.sku} ke Toko / Marketplace`}
            description="Petakan ID produk dan varian marketplace agar stok otomatis tersinkron."
            onClose={onClose}
        >
            <form onSubmit={submit} className="space-y-4">
                {linkErr && (
                    <div
                        role="alert"
                        className="rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-xs font-medium text-rose-800"
                    >
                        {linkErr}
                    </div>
                )}
                <div>
                    <label className="mb-1 block text-xs font-semibold text-text-primary">
                        Pilih Kanal Toko
                    </label>
                    <select
                        value={form.data.channel_id}
                        onChange={(e) =>
                            form.setData("channel_id", Number(e.target.value))
                        }
                        className="w-full rounded-lg border border-border-subtle bg-surface px-3 py-2 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                    >
                        {channels.map((ch) => (
                            <option key={ch.id} value={ch.id}>
                                {ch.name}
                            </option>
                        ))}
                    </select>
                </div>

                <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                    <div>
                        <label className="mb-1 block text-xs font-semibold text-text-primary">
                            ID Produk Eksternal *
                        </label>
                        <input
                            required
                            value={form.data.external_product_id}
                            onChange={(e) =>
                                form.setData(
                                    "external_product_id",
                                    e.target.value,
                                )
                            }
                            placeholder="ID item Shopee/TikTok"
                            className="w-full rounded-lg border border-border-subtle px-3 py-2 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                        />
                    </div>
                    <div>
                        <label className="mb-1 block text-xs font-semibold text-text-primary">
                            ID Varian / Model
                        </label>
                        <input
                            value={form.data.external_variant_id}
                            onChange={(e) =>
                                form.setData(
                                    "external_variant_id",
                                    e.target.value,
                                )
                            }
                            placeholder="Opsional"
                            className="w-full rounded-lg border border-border-subtle px-3 py-2 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                        />
                    </div>
                </div>

                <div>
                    <label className="mb-1 block text-xs font-semibold text-text-primary">
                        Seller SKU di Marketplace
                    </label>
                    <input
                        value={form.data.external_sku}
                        onChange={(e) =>
                            form.setData("external_sku", e.target.value)
                        }
                        className="w-full rounded-lg border border-border-subtle px-3 py-2 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                    />
                </div>

                <label className="flex items-center gap-2 text-xs">
                    <input
                        type="checkbox"
                        checked={form.data.sync_stock}
                        onChange={(e) =>
                            form.setData("sync_stock", e.target.checked)
                        }
                        className="accent-navy"
                    />
                    Otomatis push stok gudang ke listing ini
                </label>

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
                        {form.processing ? "Menyimpan..." : "Simpan Tautan"}
                    </button>
                </div>
            </form>
        </SidePanel>
    );
}

function AdjustStockModal({
    sku,
    onClose,
}: {
    sku: SkuRow;
    onClose: () => void;
}) {
    const form = useForm({ delta: 0, note: "" });

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        form.post(`/inventory/skus/${sku.id}/adjust`, {
            onSuccess: () => onClose(),
        });
    };

    const adjustErr = Object.values(form.errors).filter(Boolean)[0];

    return (
        <SidePanel
            title={`Ubah Jumlah Stok (${sku.sku})`}
            description={`Stok gudang saat ini: ${sku.stock_on_hand}. Ketik angka positif (mis. 10) untuk menambah, atau minus (mis. -2) untuk mengurangi.`}
            onClose={onClose}
        >
            <form onSubmit={submit} className="space-y-4">
                {adjustErr && (
                    <div
                        role="alert"
                        className="rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-xs font-medium text-rose-800"
                    >
                        {adjustErr}
                    </div>
                )}
                <div>
                    <label className="mb-1 block text-xs font-semibold text-text-primary">
                        Tambah / Kurangi Sebanyak
                    </label>
                    <input
                        type="number"
                        required
                        value={form.data.delta}
                        onChange={(e) =>
                            form.setData("delta", Number(e.target.value))
                        }
                        className="w-full rounded-lg border border-border-subtle px-3.5 py-2 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                    />
                </div>
                <div>
                    <label className="mb-1 block text-xs font-semibold text-text-primary">
                        Alasan / Catatan
                    </label>
                    <input
                        value={form.data.note}
                        onChange={(e) => form.setData("note", e.target.value)}
                        placeholder="Contoh: Barang baru datang / cek fisik gudang"
                        className="w-full rounded-lg border border-border-subtle px-3.5 py-2 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                    />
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
                        className="rounded-xl bg-navy px-4 py-2 text-xs font-semibold text-white hover:bg-navy-hover"
                    >
                        Simpan
                    </button>
                </div>
            </form>
        </SidePanel>
    );
}

function RemapListingModal({
    listing,
    currentSku,
    skuOptions,
    onClose,
}: {
    listing: SkuRow["listings"][number];
    currentSku: SkuRow;
    skuOptions: Array<{
        id: number;
        sku: string;
        name: string;
        is_bundle: boolean;
        stock_on_hand: number;
    }>;
    onClose: () => void;
}) {
    const [filterText, setFilterText] = useState("");
    const form = useForm({
        master_sku_id: currentSku.id,
        relink_orders: true,
    });

    const filtered = skuOptions.filter((s) => {
        const q = filterText.trim().toLowerCase();
        if (!q) return true;
        return (
            s.sku.toLowerCase().includes(q) || s.name.toLowerCase().includes(q)
        );
    });

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        form.patch(`/inventory/listings/${listing.id}/remap`, {
            preserveScroll: true,
            onSuccess: () => onClose(),
        });
    };

    const remapErr = Object.values(form.errors).filter(Boolean)[0];

    return (
        <SidePanel
            title="Pindahkan / Gabungkan SKU Toko Online"
            description="Petakan listing marketplace ke Master SKU gudang agar stok dan laporan tersinkron."
            onClose={onClose}
        >
            <form onSubmit={submit} className="space-y-4">
                {remapErr && (
                    <div
                        role="alert"
                        className="rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-xs font-medium text-rose-800"
                    >
                        {remapErr}
                    </div>
                )}
                <div className="rounded-xl border border-border-subtle bg-surface-muted/50 p-3 text-xs">
                    <p className="font-semibold text-text-primary">
                        {listing.channel_name} ·{" "}
                        <span className="font-mono text-navy">
                            {listing.external_sku || "Tanpa Seller SKU"}
                        </span>
                    </p>
                    {listing.external_name && (
                        <p className="mt-0.5 text-[11px] text-text-muted">
                            Nama di Toko: {listing.external_name}
                        </p>
                    )}
                    <p className="mt-1 text-[11px] text-text-muted">
                        Saat ini tertaut ke:{" "}
                        <strong className="font-mono text-text-primary">
                            {currentSku.sku}
                        </strong>{" "}
                        ({currentSku.name})
                    </p>
                </div>

                <div>
                    <label className="mb-1 block text-xs font-semibold text-text-primary">
                        Cari Master SKU Tujuan
                    </label>
                    <input
                        value={filterText}
                        onChange={(e) => setFilterText(e.target.value)}
                        placeholder="Ketik kode SKU atau nama produk..."
                        className="mb-2 w-full rounded-lg border border-border-subtle px-3 py-2 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                    />
                    <select
                        value={form.data.master_sku_id}
                        onChange={(e) =>
                            form.setData(
                                "master_sku_id",
                                Number(e.target.value),
                            )
                        }
                        className="w-full rounded-lg border border-border-subtle bg-surface px-3 py-2 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                    >
                        {filtered.map((s) => (
                            <option key={s.id} value={s.id}>
                                {s.sku} — {s.name}{" "}
                                {s.is_bundle
                                    ? "(Paket)"
                                    : `(Stok ${s.stock_on_hand})`}
                            </option>
                        ))}
                    </select>
                </div>

                <label className="flex items-start gap-2 rounded-xl border border-border-subtle bg-surface-muted/40 px-3 py-2 text-[11px] text-text-primary">
                    <input
                        type="checkbox"
                        checked={form.data.relink_orders}
                        onChange={(e) =>
                            form.setData("relink_orders", e.target.checked)
                        }
                        className="mt-0.5 accent-navy"
                    />
                    <span>
                        Ikut tautkan riwayat item pesanan dengan SKU{" "}
                        <code className="font-mono">
                            {listing.external_sku || "-"}
                        </code>{" "}
                        ke Master SKU tujuan agar analitik dan HPP akurat.
                    </span>
                </label>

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
                        {form.processing
                            ? "Memindahkan..."
                            : "Simpan Pemetaan SKU"}
                    </button>
                </div>
            </form>
        </SidePanel>
    );
}
