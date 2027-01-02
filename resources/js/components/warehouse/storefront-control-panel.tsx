import { Link, router } from "@inertiajs/react";
import {
    Check,
    Clock,
    Globe,
    Layers,
    Percent,
    Plus,
    Power,
    RefreshCw,
    Search,
    Send,
    ShoppingBag,
    Store,
    Tag,
    Zap,
} from "lucide-react";
import { useMemo, useState } from "react";
import { useAccess } from "@/components/activity-feed";
import { SidePanel } from "@/components/side-panel";
import { formatDateTime, formatRupiah } from "@/lib/format";

export type StorefrontChannelCard = {
    id: number;
    code: "tiktok" | "shopee" | "web_junso" | string;
    name: string;
    shop_name: string | null;
    connected: boolean;
    external_shop_id: string | null;
    listings_count: number;
    synced_stock_total: number;
    active_promos_count: number;
    last_synced_at: string | null;
};

export type StorefrontListingRow = {
    id: number;
    channel_id: number;
    channel_code: string;
    channel_name: string;
    master_sku_id: number;
    sku: string;
    master_name: string;
    external_product_id: string | null;
    external_variant_id: string | null;
    external_sku: string | null;
    external_name: string | null;
    master_price: number;
    channel_price: number;
    promo_price: number | null;
    warehouse_available_stock: number;
    last_synced_stock: number | null;
    sync_stock: boolean;
    is_active: boolean;
    last_synced_at: string | null;
};

export type StorefrontPromoItem = {
    listing_id: number;
    master_sku_id: number;
    sku: string;
    name: string;
    original_price: number;
    promo_price: number;
    discount_percent: number | null;
    quantity_limit: number;
    purchase_limit: number;
};

export type StorefrontPromotionRow = {
    id: number;
    channel_id: number;
    channel_code: string;
    channel_name: string;
    title: string;
    promo_type: "percentage" | "fixed_price" | "flash_sale" | string;
    discount_percent: number | null;
    purchase_limit: number;
    starts_at: string | null;
    ends_at: string | null;
    status: "active" | "scheduled" | "ended" | "draft" | "sync_failed" | string;
    external_promo_id: string | null;
    items: StorefrontPromoItem[];
    last_sync_status: string | null;
    last_sync_message: string | null;
    last_synced_at: string | null;
    created_by_name: string | null;
    created_at: string | null;
};

export type StorefrontSellableSku = {
    id: number;
    sku: string;
    name: string;
    price: number;
    stock_on_hand: number;
};

export type StorefrontOverviewData = {
    channels: StorefrontChannelCard[];
    listings: StorefrontListingRow[];
    promotions: StorefrontPromotionRow[];
    sellable_skus: StorefrontSellableSku[];
};

const STORE_META: Record<
    string,
    { label: string; short: string; badge: string; accent: string }
> = {
    tiktok: {
        label: "TikTok Shop",
        short: "TikTok",
        badge: "bg-slate-900 text-white border-slate-900",
        accent: "text-slate-900",
    },
    shopee: {
        label: "Shopee",
        short: "Shopee",
        badge: "bg-orange-50 text-orange-700 border-orange-200",
        accent: "text-orange-700",
    },
    web_junso: {
        label: "Website junso.id",
        short: "Web junso.id",
        badge: "bg-indigo-50 text-navy border-indigo-200",
        accent: "text-navy",
    },
};

function storeIcon(code: string) {
    if (code === "web_junso") return Globe;
    if (code === "shopee") return ShoppingBag;
    return Store;
}

function promoStatusBadge(status: string): { label: string; cls: string } {
    switch (status) {
        case "active":
            return {
                label: "Aktif",
                cls: "border-emerald-200 bg-emerald-50 text-emerald-700",
            };
        case "scheduled":
            return {
                label: "Terjadwal",
                cls: "border-sky-200 bg-sky-50 text-sky-700",
            };
        case "sync_failed":
            return {
                label: "Gagal Kirim",
                cls: "border-rose-200 bg-rose-50 text-rose-700",
            };
        case "ended":
            return {
                label: "Berakhir",
                cls: "border-slate-200 bg-slate-100 text-slate-600",
            };
        default:
            return {
                label: "Draf",
                cls: "border-amber-200 bg-amber-50 text-amber-800",
            };
    }
}

function promoTypeLabel(type: string, pct: number | null): string {
    if (type === "flash_sale") return "Flash Sale";
    if (type === "percentage") return pct ? `Diskon ${pct}%` : "Diskon Persen";
    return "Harga Khusus";
}

function toLocalDateTimeInput(date: Date): string {
    const pad = (n: number) => String(n).padStart(2, "0");
    return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}T${pad(date.getHours())}:${pad(date.getMinutes())}`;
}

export function StorefrontControlPanel({
    data,
    userRole,
    canInputStock,
}: {
    data: StorefrontOverviewData;
    userRole?: string;
    canInputStock: boolean;
}) {
    const { can, guard } = useAccess();
    const isAdmin = userRole === "administrator";
    const canManageStoreStock =
        canInputStock || isAdmin || can("stock.manage");

    const [selectedChannel, setSelectedChannel] = useState<string>("all");
    const [searchQuery, setSearchQuery] = useState("");
    const [stockTarget, setStockTarget] = useState<StorefrontListingRow | null>(
        null,
    );
    const [priceTarget, setPriceTarget] = useState<StorefrontListingRow | null>(
        null,
    );
    const [showPromoModal, setShowPromoModal] = useState(false);
    const [busyPromoId, setBusyPromoId] = useState<number | null>(null);

    const filteredListings = useMemo(() => {
        const q = searchQuery.trim().toLowerCase();
        return data.listings.filter((row) => {
            if (selectedChannel !== "all" && row.channel_code !== selectedChannel) {
                return false;
            }
            if (q === "") return true;
            return (
                row.sku.toLowerCase().includes(q) ||
                row.master_name.toLowerCase().includes(q) ||
                (row.external_sku ?? "").toLowerCase().includes(q) ||
                (row.external_name ?? "").toLowerCase().includes(q)
            );
        });
    }, [data.listings, selectedChannel, searchQuery]);

    const filteredPromotions = useMemo(() => {
        if (selectedChannel === "all") return data.promotions;
        return data.promotions.filter((p) => p.channel_code === selectedChannel);
    }, [data.promotions, selectedChannel]);

    const openStockEditor = (row: StorefrontListingRow) => {
        if (canManageStoreStock) {
            setStockTarget(row);
            return;
        }
        guard("stock.manage", () => setStockTarget(row));
    };

    const openPriceEditor = (row: StorefrontListingRow) => {
        guard("products.edit", () => setPriceTarget(row));
    };

    const openPromoCreator = () => {
        guard("products.edit", () => setShowPromoModal(true));
    };

    const handlePushPromo = (promo: StorefrontPromotionRow) => {
        guard("products.edit", () => {
            router.post(
                `/inventory/storefront/promotions/${promo.id}/push`,
                {},
                {
                    preserveScroll: true,
                    onStart: () => setBusyPromoId(promo.id),
                    onFinish: () => setBusyPromoId(null),
                },
            );
        });
    };

    const handleEndPromo = (promo: StorefrontPromotionRow) => {
        guard("products.edit", () => {
            if (
                !window.confirm(
                    `Akhiri promo "${promo.title}" di ${promo.channel_name} dan kembalikan harga normal?`,
                )
            ) {
                return;
            }
            router.post(
                `/inventory/storefront/promotions/${promo.id}/end`,
                {},
                {
                    preserveScroll: true,
                    onStart: () => setBusyPromoId(promo.id),
                    onFinish: () => setBusyPromoId(null),
                },
            );
        });
    };

    return (
        <div className="space-y-4">
            {/* Ringkasan 3 Toko Online */}
            <div className="grid gap-3 md:grid-cols-3">
                {data.channels.map((ch) => {
                    const Icon = storeIcon(ch.code);
                    const active = selectedChannel === ch.code;
                    const meta = STORE_META[ch.code] ?? {
                        label: ch.name,
                        short: ch.name,
                        badge: "bg-slate-100 text-slate-700 border-slate-200",
                        accent: "text-navy",
                    };

                    return (
                        <div
                            key={ch.id}
                            onClick={() =>
                                setSelectedChannel(active ? "all" : ch.code)
                            }
                            role="button"
                            tabIndex={0}
                            onKeyDown={(e) => {
                                if (e.key === "Enter" || e.key === " ") {
                                    e.preventDefault();
                                    setSelectedChannel(active ? "all" : ch.code);
                                }
                            }}
                            className={`cursor-pointer rounded-[10px] border p-4 transition-colors duration-150 ${
                                active
                                    ? "border-navy bg-navy/[0.03] ring-1 ring-navy/20"
                                    : "border-border-subtle bg-surface hover:border-navy/35"
                            }`}
                        >
                            <div className="flex items-start justify-between gap-2">
                                <div className="flex items-center gap-2.5 min-w-0">
                                    <div className="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg border border-border-subtle bg-surface-muted/70">
                                        <Icon
                                            className={`h-4 w-4 ${meta.accent}`}
                                        />
                                    </div>
                                    <div className="min-w-0">
                                        <p className="truncate text-[13px] font-semibold text-text-primary">
                                            {meta.label}
                                        </p>
                                        <p className="truncate text-[11px] text-text-muted">
                                            {ch.shop_name || "Toko Utama"}
                                        </p>
                                    </div>
                                </div>
                            </div>

                            <div className="mt-3.5 grid grid-cols-3 gap-2 border-t border-border-subtle pt-3 text-center">
                                <div>
                                    <p className="text-[10px] text-text-muted">
                                        Produk
                                    </p>
                                    <p className="mt-0.5 text-sm font-semibold tabular-nums text-text-primary">
                                        {ch.listings_count}
                                    </p>
                                </div>
                                <div>
                                    <p className="text-[10px] text-text-muted">
                                        Stok Toko
                                    </p>
                                    <p className="mt-0.5 text-sm font-semibold tabular-nums text-text-primary">
                                        {ch.synced_stock_total.toLocaleString(
                                            "id-ID",
                                        )}
                                    </p>
                                </div>
                                <div>
                                    <p className="text-[10px] text-text-muted">
                                        Promo Aktif
                                    </p>
                                    <p className="mt-0.5 text-sm font-semibold tabular-nums text-navy">
                                        {ch.active_promos_count}
                                    </p>
                                </div>
                            </div>

                            {!ch.connected && isAdmin && (
                                <div
                                    className="mt-2.5 flex justify-end"
                                    onClick={(e) => e.stopPropagation()}
                                >
                                    <Link
                                        href="/settings"
                                        className="text-[11px] font-medium text-navy hover:underline"
                                    >
                                        Sambungkan API di Setelan →
                                    </Link>
                                </div>
                            )}
                        </div>
                    );
                })}
            </div>

            {/* Panel 1: Stok dan Harga per Toko Online */}
            <div className="rounded-[10px] border border-border-subtle bg-surface">
                <div className="flex flex-col gap-3 border-b border-border-subtle px-5 py-4 sm:flex-row sm:items-center sm:justify-between">
                    <div>
                        <h2 className="text-[16px] font-semibold tracking-[-0.015em] text-text-primary">
                            Stok dan Harga Produk per Toko
                        </h2>
                        <p className="mt-0.5 text-[13px] text-text-muted">
                            Ubah stok, harga jual, dan status sinkron langsung
                            ke TikTok Shop, Shopee, dan Website junso.id.
                        </p>
                    </div>

                    <div className="flex flex-wrap items-center gap-2">
                        <div className="relative flex-1 sm:w-56">
                            <Search className="pointer-events-none absolute top-2.5 left-3 h-3.5 w-3.5 text-text-muted" />
                            <input
                                value={searchQuery}
                                onChange={(e) => setSearchQuery(e.target.value)}
                                placeholder="Cari SKU atau produk..."
                                className="h-8 w-full rounded-lg border border-border-subtle bg-surface pr-3 pl-8 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                            />
                        </div>
                        <button
                            type="button"
                            onClick={openPromoCreator}
                            className="inline-flex h-8 items-center gap-1.5 rounded-lg bg-navy px-3 text-xs font-medium text-white hover:bg-navy-hover"
                        >
                            <Percent className="h-3.5 w-3.5" />
                            Buat Diskon / Promo
                        </button>
                    </div>
                </div>

                {/* Filter bar toko */}
                <div className="flex flex-wrap items-center gap-1.5 border-b border-border-subtle bg-surface-muted/40 px-4 py-2">
                    {[
                        { key: "all", label: `Semua Toko (${data.listings.length})` },
                        ...data.channels.map((c) => ({
                            key: c.code,
                            label: `${STORE_META[c.code]?.short ?? c.name} (${c.listings_count})`,
                        })),
                    ].map((opt) => (
                        <button
                            key={opt.key}
                            type="button"
                            onClick={() => setSelectedChannel(opt.key)}
                            className={`rounded-lg px-2.5 py-1 text-[11px] font-medium transition-colors ${
                                selectedChannel === opt.key
                                    ? "bg-navy text-white"
                                    : "bg-surface text-text-muted border border-border-subtle hover:text-text-primary"
                            }`}
                        >
                            {opt.label}
                        </button>
                    ))}
                </div>

                {/* Tabel Desktop */}
                <div className="hidden overflow-x-auto md:block">
                    <table className="w-full min-w-[780px] text-left text-xs">
                        <thead className="border-b border-border-subtle bg-surface-muted/60 text-[11px] font-semibold text-text-muted">
                            <tr>
                                <th className="px-4 py-2.5">Toko</th>
                                <th className="px-4 py-2.5">Produk dan SKU</th>
                                <th className="px-4 py-2.5 text-right">
                                    Harga Jual Toko
                                </th>
                                <th className="px-4 py-2.5 text-right">
                                    Stok Toko
                                </th>
                                <th className="px-4 py-2.5 text-right">
                                    Siap Jual Gudang
                                </th>
                                <th className="px-4 py-2.5">Status</th>
                                <th className="px-4 py-2.5 text-right">Aksi</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-border-subtle">
                            {filteredListings.length === 0 ? (
                                <tr>
                                    <td
                                        colSpan={7}
                                        className="px-4 py-10 text-center text-xs text-text-muted"
                                    >
                                        Belum ada produk yang tertaut pada toko
                                        ini. Tautkan produk di tab{" "}
                                        <span className="font-medium text-text-primary">
                                            Stok Toko Online
                                        </span>{" "}
                                        atau tarik katalog dari menu{" "}
                                        <span className="font-medium text-text-primary">
                                            Kanal dan Toko
                                        </span>
                                        .
                                    </td>
                                </tr>
                            ) : (
                                filteredListings.map((row) => {
                                    const meta = STORE_META[row.channel_code];
                                    const hasPromo =
                                        row.promo_price !== null &&
                                        row.promo_price > 0 &&
                                        row.promo_price < row.channel_price;

                                    return (
                                        <tr
                                            key={row.id}
                                            className="hover:bg-surface-muted/40"
                                        >
                                            <td className="px-4 py-3 align-top">
                                                <span
                                                    className={`inline-flex items-center rounded-md border px-2 py-0.5 text-[11px] font-medium ${
                                                        meta?.badge ??
                                                        "border-slate-200 bg-slate-100 text-slate-700"
                                                    }`}
                                                >
                                                    {meta?.short ??
                                                        row.channel_name}
                                                </span>
                                            </td>
                                            <td className="px-4 py-3 align-top">
                                                <p className="font-semibold text-text-primary">
                                                    {row.master_name}
                                                </p>
                                                <div className="mt-0.5 flex flex-wrap items-center gap-1.5 text-[11px] text-text-muted">
                                                    <span className="font-mono text-navy">
                                                        {row.sku}
                                                    </span>
                                                    {row.external_product_id && (
                                                        <span>
                                                            · ID{" "}
                                                            {
                                                                row.external_product_id
                                                            }
                                                        </span>
                                                    )}
                                                </div>
                                            </td>
                                            <td className="px-4 py-3 text-right align-top tabular-nums">
                                                {hasPromo ? (
                                                    <div>
                                                        <p className="text-[11px] text-text-muted line-through">
                                                            {formatRupiah(
                                                                row.channel_price,
                                                            )}
                                                        </p>
                                                        <p className="font-semibold text-rose-600">
                                                            {formatRupiah(
                                                                row.promo_price!,
                                                            )}
                                                        </p>
                                                    </div>
                                                ) : (
                                                    <p className="font-semibold text-text-primary">
                                                        {formatRupiah(
                                                            row.channel_price,
                                                        )}
                                                    </p>
                                                )}
                                            </td>
                                            <td className="px-4 py-3 text-right align-top tabular-nums">
                                                <p className="font-semibold text-text-primary">
                                                    {row.last_synced_stock !==
                                                    null
                                                        ? `${row.last_synced_stock.toLocaleString("id-ID")} pcs`
                                                        : "-"}
                                                </p>
                                                {row.last_synced_at && (
                                                    <p className="mt-0.5 text-[10px] text-text-muted">
                                                        {formatDateTime(
                                                            row.last_synced_at,
                                                        )}
                                                    </p>
                                                )}
                                            </td>
                                            <td className="px-4 py-3 text-right align-top tabular-nums">
                                                <span className="font-medium text-text-primary">
                                                    {row.warehouse_available_stock.toLocaleString(
                                                        "id-ID",
                                                    )}{" "}
                                                    pcs
                                                </span>
                                            </td>
                                            <td className="px-4 py-3 align-top">
                                                <div className="flex flex-col gap-1">
                                                    <span
                                                        className={`inline-flex w-fit items-center rounded-md border px-1.5 py-0.5 text-[10px] font-medium ${
                                                            row.is_active
                                                                ? "border-emerald-200 bg-emerald-50 text-emerald-700"
                                                                : "border-slate-200 bg-slate-100 text-slate-600"
                                                        }`}
                                                    >
                                                        {row.is_active
                                                            ? "Aktif"
                                                            : "Nonaktif"}
                                                    </span>
                                                    <span className="text-[10px] text-text-muted">
                                                        {row.sync_stock
                                                            ? "Sinkron stok: ON"
                                                            : "Sinkron stok: Manual"}
                                                    </span>
                                                </div>
                                            </td>
                                            <td className="px-4 py-3 text-right align-top">
                                                <div className="inline-flex items-center gap-1.5">
                                                    <button
                                                        type="button"
                                                        onClick={() =>
                                                            openStockEditor(row)
                                                        }
                                                        className="inline-flex h-7 items-center gap-1 rounded-lg border border-border-subtle bg-surface px-2.5 text-[11px] font-medium text-text-primary hover:border-navy hover:text-navy"
                                                    >
                                                        <Layers className="h-3 w-3" />
                                                        Stok
                                                    </button>
                                                    <button
                                                        type="button"
                                                        onClick={() =>
                                                            openPriceEditor(row)
                                                        }
                                                        className="inline-flex h-7 items-center gap-1 rounded-lg border border-border-subtle bg-surface px-2.5 text-[11px] font-medium text-text-primary hover:border-navy hover:text-navy"
                                                    >
                                                        <Tag className="h-3 w-3" />
                                                        Harga
                                                    </button>
                                                </div>
                                            </td>
                                        </tr>
                                    );
                                })
                            )}
                        </tbody>
                    </table>
                </div>

                {/* Daftar Mobile */}
                <div className="divide-y divide-border-subtle md:hidden">
                    {filteredListings.length === 0 ? (
                        <p className="px-4 py-8 text-center text-xs text-text-muted">
                            Belum ada produk tertaut pada filter toko ini.
                        </p>
                    ) : (
                        filteredListings.map((row) => {
                            const meta = STORE_META[row.channel_code];
                            const hasPromo =
                                row.promo_price !== null &&
                                row.promo_price > 0 &&
                                row.promo_price < row.channel_price;

                            return (
                                <div key={row.id} className="space-y-2.5 p-4">
                                    <div className="flex items-start justify-between gap-2">
                                        <div className="min-w-0">
                                            <span
                                                className={`inline-flex rounded-md border px-2 py-0.5 text-[10px] font-medium ${
                                                    meta?.badge ??
                                                    "border-slate-200 bg-slate-100 text-slate-700"
                                                }`}
                                            >
                                                {meta?.short ?? row.channel_name}
                                            </span>
                                            <p className="mt-1 text-xs font-semibold text-text-primary">
                                                {row.master_name}
                                            </p>
                                            <p className="font-mono text-[11px] text-text-muted">
                                                {row.sku}
                                            </p>
                                        </div>
                                        <div className="text-right tabular-nums">
                                            {hasPromo ? (
                                                <>
                                                    <p className="text-[10px] text-text-muted line-through">
                                                        {formatRupiah(
                                                            row.channel_price,
                                                        )}
                                                    </p>
                                                    <p className="text-xs font-semibold text-rose-600">
                                                        {formatRupiah(
                                                            row.promo_price!,
                                                        )}
                                                    </p>
                                                </>
                                            ) : (
                                                <p className="text-xs font-semibold text-text-primary">
                                                    {formatRupiah(
                                                        row.channel_price,
                                                    )}
                                                </p>
                                            )}
                                            <p className="mt-0.5 text-[10px] text-text-muted">
                                                Stok toko:{" "}
                                                {row.last_synced_stock ?? "-"} /
                                                Gudang:{" "}
                                                {row.warehouse_available_stock}
                                            </p>
                                        </div>
                                    </div>
                                    <div className="flex items-center gap-2">
                                        <button
                                            type="button"
                                            onClick={() => openStockEditor(row)}
                                            className="flex-1 rounded-lg border border-border-subtle bg-surface py-1.5 text-[11px] font-medium text-text-primary hover:border-navy"
                                        >
                                            Ubah Stok
                                        </button>
                                        <button
                                            type="button"
                                            onClick={() => openPriceEditor(row)}
                                            className="flex-1 rounded-lg border border-border-subtle bg-surface py-1.5 text-[11px] font-medium text-text-primary hover:border-navy"
                                        >
                                            Ubah Harga
                                        </button>
                                    </div>
                                </div>
                            );
                        })
                    )}
                </div>
            </div>

            {/* Panel 2: Diskon dan Promo Lintas Toko */}
            <div className="rounded-xl border border-border-subtle bg-surface shadow-xs">
                <div className="flex flex-wrap items-center justify-between gap-3 border-b border-border-subtle px-4 py-3.5">
                    <div>
                        <h2 className="text-sm font-semibold text-text-primary">
                            Diskon dan Promo Toko Online
                        </h2>
                        <p className="mt-0.5 text-xs text-text-muted">
                            Jadwalkan diskon persen, harga khusus, atau flash
                            sale serentak ke TikTok Shop, Shopee, dan Website
                            junso.id.
                        </p>
                    </div>
                    <button
                        type="button"
                        onClick={openPromoCreator}
                        className="inline-flex h-8 items-center gap-1.5 rounded-lg border border-navy bg-surface px-3 text-xs font-medium text-navy hover:bg-navy hover:text-white transition-colors"
                    >
                        <Plus className="h-3.5 w-3.5" />
                        Promo Baru
                    </button>
                </div>

                {filteredPromotions.length === 0 ? (
                    <div className="px-4 py-10 text-center">
                        <p className="text-xs font-medium text-text-primary">
                            Belum ada promo yang dibuat
                        </p>
                        <p className="mt-1 text-xs text-text-muted">
                            Klik tombol{" "}
                            <span className="font-medium text-text-primary">
                                Buat Diskon / Promo
                            </span>{" "}
                            untuk mengatur potongan harga atau flash sale dari
                            satu tempat.
                        </p>
                    </div>
                ) : (
                    <div className="divide-y divide-border-subtle">
                        {filteredPromotions.map((promo) => {
                            const meta = STORE_META[promo.channel_code];
                            const badge = promoStatusBadge(promo.status);
                            const isBusy = busyPromoId === promo.id;
                            const canPush =
                                promo.status === "draft" ||
                                promo.status === "sync_failed";
                            const canEnd =
                                promo.status === "active" ||
                                promo.status === "scheduled" ||
                                promo.status === "draft";

                            return (
                                <div
                                    key={promo.id}
                                    className="flex flex-col gap-3 p-4 lg:flex-row lg:items-center lg:justify-between"
                                >
                                    <div className="min-w-0 space-y-1.5">
                                        <div className="flex flex-wrap items-center gap-1.5">
                                            <span
                                                className={`inline-flex rounded-md border px-2 py-0.5 text-[10px] font-medium ${
                                                    meta?.badge ??
                                                    "border-slate-200 bg-slate-100 text-slate-700"
                                                }`}
                                            >
                                                {meta?.short ??
                                                    promo.channel_name}
                                            </span>
                                            <span
                                                className={`inline-flex rounded-md border px-2 py-0.5 text-[10px] font-semibold ${badge.cls}`}
                                            >
                                                {badge.label}
                                            </span>
                                            <span className="inline-flex items-center gap-1 rounded-md border border-border-subtle bg-surface-muted/70 px-2 py-0.5 text-[10px] font-medium text-text-primary">
                                                {promo.promo_type ===
                                                    "flash_sale" && (
                                                    <Zap className="h-3 w-3 text-amber-600" />
                                                )}
                                                {promoTypeLabel(
                                                    promo.promo_type,
                                                    promo.discount_percent,
                                                )}
                                            </span>
                                            {promo.purchase_limit > 0 && (
                                                <span className="text-[10px] text-text-muted">
                                                    Maks {promo.purchase_limit}
                                                    /pembeli
                                                </span>
                                            )}
                                        </div>

                                        <p className="text-[13px] font-semibold text-text-primary">
                                            {promo.title}
                                        </p>

                                        <div className="flex flex-wrap items-center gap-x-3 gap-y-1 text-[11px] text-text-muted">
                                            <span className="inline-flex items-center gap-1">
                                                <Clock className="h-3 w-3" />
                                                {promo.starts_at
                                                    ? formatDateTime(
                                                          promo.starts_at,
                                                      )
                                                    : "-"}{" "}
                                                s/d{" "}
                                                {promo.ends_at
                                                    ? formatDateTime(
                                                          promo.ends_at,
                                                      )
                                                    : "-"}
                                            </span>
                                            <span>
                                                {promo.items.length} produk
                                            </span>
                                            {promo.external_promo_id && (
                                                <span className="font-mono text-[10px]">
                                                    ID: {promo.external_promo_id}
                                                </span>
                                            )}
                                        </div>

                                        {promo.items.length > 0 && (
                                            <div className="flex flex-wrap gap-1.5 pt-1">
                                                {promo.items
                                                    .slice(0, 6)
                                                    .map((it) => (
                                                        <span
                                                            key={`${promo.id}-${it.listing_id}`}
                                                            className="inline-flex items-center gap-1 rounded-md border border-border-subtle bg-surface-muted/50 px-2 py-0.5 text-[10px] tabular-nums"
                                                        >
                                                            <span className="font-mono font-semibold text-navy">
                                                                {it.sku}
                                                            </span>
                                                            <span className="text-text-muted line-through">
                                                                {formatRupiah(
                                                                    it.original_price,
                                                                )}
                                                            </span>
                                                            <span className="font-semibold text-rose-600">
                                                                {formatRupiah(
                                                                    it.promo_price,
                                                                )}
                                                            </span>
                                                        </span>
                                                    ))}
                                                {promo.items.length > 6 && (
                                                    <span className="text-[10px] text-text-muted self-center">
                                                        +
                                                        {promo.items.length - 6}{" "}
                                                        SKU lainnya
                                                    </span>
                                                )}
                                            </div>
                                        )}

                                        {promo.last_sync_message && (
                                            <p
                                                className={`text-[11px] ${
                                                    promo.last_sync_status ===
                                                    "failed"
                                                        ? "text-rose-600"
                                                        : "text-text-muted"
                                                }`}
                                            >
                                                {promo.last_sync_message}
                                            </p>
                                        )}
                                    </div>

                                    <div className="flex shrink-0 flex-wrap items-center gap-2">
                                        {canPush && (
                                            <button
                                                type="button"
                                                disabled={isBusy}
                                                onClick={() =>
                                                    handlePushPromo(promo)
                                                }
                                                className="inline-flex h-8 items-center gap-1.5 rounded-lg bg-navy px-3 text-xs font-medium text-white hover:bg-navy-hover disabled:opacity-60"
                                            >
                                                {isBusy ? (
                                                    <RefreshCw className="h-3.5 w-3.5 animate-spin" />
                                                ) : (
                                                    <Send className="h-3.5 w-3.5" />
                                                )}
                                                Dorong ke Toko
                                            </button>
                                        )}
                                        {canEnd && (
                                            <button
                                                type="button"
                                                disabled={isBusy}
                                                onClick={() =>
                                                    handleEndPromo(promo)
                                                }
                                                className="inline-flex h-8 items-center gap-1.5 rounded-lg border border-rose-200 bg-rose-50 px-3 text-xs font-medium text-rose-700 hover:bg-rose-100 disabled:opacity-60"
                                            >
                                                <Power className="h-3.5 w-3.5" />
                                                Akhiri Promo
                                            </button>
                                        )}
                                    </div>
                                </div>
                            );
                        })}
                    </div>
                )}
            </div>

            {/* Modal Ubah Stok per Toko */}
            {stockTarget && (
                <ListingStockModal
                    listing={stockTarget}
                    onClose={() => setStockTarget(null)}
                />
            )}

            {/* Modal Ubah Harga per Toko */}
            {priceTarget && (
                <ListingPriceModal
                    listing={priceTarget}
                    onClose={() => setPriceTarget(null)}
                />
            )}

            {/* Modal Buat Diskon / Promo Lintas Toko */}
            {showPromoModal && (
                <CreatePromotionModal
                    data={data}
                    defaultChannel={
                        selectedChannel === "all" ? null : selectedChannel
                    }
                    onClose={() => setShowPromoModal(false)}
                />
            )}
        </div>
    );
}

function ListingStockModal({
    listing,
    onClose,
}: {
    listing: StorefrontListingRow;
    onClose: () => void;
}) {
    const [stock, setStock] = useState<number>(
        listing.last_synced_stock ?? listing.warehouse_available_stock,
    );
    const [syncStock, setSyncStock] = useState<boolean>(listing.sync_stock);
    const [submitting, setSubmitting] = useState(false);
    const [errorMsg, setErrorMsg] = useState<string | null>(null);

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        setErrorMsg(null);
        router.post(
            `/inventory/storefront/listings/${listing.id}/stock`,
            { stock, sync_stock: syncStock },
            {
                preserveScroll: true,
                onStart: () => setSubmitting(true),
                onFinish: () => setSubmitting(false),
                onError: (errs) => {
                    const first = Object.values(errs)[0];
                    setErrorMsg(first || "Gagal mengirim pembaruan stok ke toko.");
                },
                onSuccess: () => onClose(),
            },
        );
    };

    return (
        <SidePanel
            onClose={onClose}
            title={`Ubah Stok ${listing.channel_name}`}
            description={`${listing.sku} · ${listing.master_name}`}
        >
            <form onSubmit={submit} className="space-y-4">
                {errorMsg && (
                    <div
                        role="alert"
                        className="rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-xs font-medium text-rose-800"
                    >
                        {errorMsg}
                    </div>
                )}
                <div className="grid grid-cols-2 gap-3 rounded-xl border border-border-subtle bg-surface-muted/50 p-3 text-xs">
                    <div>
                        <p className="text-[11px] text-text-muted">
                            Stok Toko Terakhir
                        </p>
                        <p className="mt-0.5 font-semibold tabular-nums text-text-primary">
                            {listing.last_synced_stock ?? "-"} pcs
                        </p>
                    </div>
                    <div>
                        <p className="text-[11px] text-text-muted">
                            Siap Jual Gudang
                        </p>
                        <p className="mt-0.5 font-semibold tabular-nums text-navy">
                            {listing.warehouse_available_stock} pcs
                        </p>
                    </div>
                </div>

                <div>
                    <div className="mb-1 flex items-center justify-between">
                        <label className="text-xs font-semibold text-text-primary">
                            Stok Baru untuk {listing.channel_name}
                        </label>
                        <button
                            type="button"
                            onClick={() =>
                                setStock(listing.warehouse_available_stock)
                            }
                            className="text-[11px] font-medium text-navy hover:underline"
                        >
                            Samakan dengan Gudang (
                            {listing.warehouse_available_stock})
                        </button>
                    </div>
                    <input
                        type="number"
                        min={0}
                        max={999999}
                        required
                        value={stock}
                        onChange={(e) =>
                            setStock(Math.max(0, Number(e.target.value) || 0))
                        }
                        className="w-full rounded-lg border border-border-subtle px-3 py-2 text-sm font-semibold tabular-nums outline-none focus:border-navy"
                    />
                </div>

                <label className="flex items-center gap-2 rounded-lg border border-border-subtle bg-surface-muted/40 px-3 py-2.5 text-xs">
                    <input
                        type="checkbox"
                        checked={syncStock}
                        onChange={(e) => setSyncStock(e.target.checked)}
                        className="h-4 w-4 rounded border-slate-300 text-navy"
                    />
                    <span>
                        Ikutkan produk ini dalam sinkronisasi stok otomatis dari
                        gudang
                    </span>
                </label>

                <div className="flex justify-end gap-2 border-t border-border-subtle pt-4">
                    <button
                        type="button"
                        onClick={onClose}
                        className="h-9 rounded-lg border border-border-subtle px-4 text-xs font-medium text-text-primary hover:bg-surface-muted"
                    >
                        Batal
                    </button>
                    <button
                        type="submit"
                        disabled={submitting}
                        className="inline-flex h-9 items-center gap-1.5 rounded-lg bg-navy px-4 text-xs font-medium text-white hover:bg-navy-hover disabled:opacity-60"
                    >
                        {submitting ? "Mengirim..." : "Kirim Stok ke Toko"}
                    </button>
                </div>
            </form>
        </SidePanel>
    );
}

function ListingPriceModal({
    listing,
    onClose,
}: {
    listing: StorefrontListingRow;
    onClose: () => void;
}) {
    const [price, setPrice] = useState<number>(listing.channel_price || 0);
    const [isActive, setIsActive] = useState<boolean>(listing.is_active);
    const [syncStock, setSyncStock] = useState<boolean>(listing.sync_stock);
    const [submitting, setSubmitting] = useState(false);
    const [errorMsg, setErrorMsg] = useState<string | null>(null);

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        setErrorMsg(null);
        router.post(
            `/inventory/storefront/listings/${listing.id}/price`,
            {
                price,
                is_active: isActive,
                sync_stock: syncStock,
            },
            {
                preserveScroll: true,
                onStart: () => setSubmitting(true),
                onFinish: () => setSubmitting(false),
                onError: (errs) => {
                    const first = Object.values(errs)[0];
                    setErrorMsg(first || "Gagal memperbarui harga ke toko.");
                },
                onSuccess: () => onClose(),
            },
        );
    };

    return (
        <SidePanel
            onClose={onClose}
            title={`Ubah Harga ${listing.channel_name}`}
            description={`${listing.sku} · ${listing.master_name}`}
        >
            <form onSubmit={submit} className="space-y-4">
                {errorMsg && (
                    <div
                        role="alert"
                        className="rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-xs font-medium text-rose-800"
                    >
                        {errorMsg}
                    </div>
                )}
                <div className="grid grid-cols-2 gap-3 rounded-xl border border-border-subtle bg-surface-muted/50 p-3 text-xs">
                    <div>
                        <p className="text-[11px] text-text-muted">
                            Harga Master SKU
                        </p>
                        <p className="mt-0.5 font-semibold tabular-nums text-text-primary">
                            {formatRupiah(listing.master_price)}
                        </p>
                    </div>
                    <div>
                        <p className="text-[11px] text-text-muted">
                            Harga Toko Saat Ini
                        </p>
                        <p className="mt-0.5 font-semibold tabular-nums text-navy">
                            {formatRupiah(listing.channel_price)}
                        </p>
                    </div>
                </div>

                <div>
                    <div className="mb-1 flex items-center justify-between">
                        <label className="text-xs font-semibold text-text-primary">
                            Harga Jual Baru (Rp)
                        </label>
                        {listing.master_price > 0 && (
                            <button
                                type="button"
                                onClick={() => setPrice(listing.master_price)}
                                className="text-[11px] font-medium text-navy hover:underline"
                            >
                                Samakan dengan Harga Master
                            </button>
                        )}
                    </div>
                    <input
                        type="number"
                        min={100}
                        step={100}
                        required
                        value={price}
                        onChange={(e) =>
                            setPrice(Math.max(0, Number(e.target.value) || 0))
                        }
                        className="w-full rounded-lg border border-border-subtle px-3 py-2 text-sm font-semibold tabular-nums outline-none focus:border-navy"
                    />
                </div>

                <div className="space-y-2">
                    <label className="flex items-center gap-2 rounded-lg border border-border-subtle bg-surface-muted/40 px-3 py-2.5 text-xs">
                        <input
                            type="checkbox"
                            checked={isActive}
                            onChange={(e) => setIsActive(e.target.checked)}
                            className="h-4 w-4 rounded border-slate-300 text-navy"
                        />
                        <span>Produk aktif dijual di {listing.channel_name}</span>
                    </label>

                    <label className="flex items-center gap-2 rounded-lg border border-border-subtle bg-surface-muted/40 px-3 py-2.5 text-xs">
                        <input
                            type="checkbox"
                            checked={syncStock}
                            onChange={(e) => setSyncStock(e.target.checked)}
                            className="h-4 w-4 rounded border-slate-300 text-navy"
                        />
                        <span>Sinkron stok otomatis dari gudang</span>
                    </label>
                </div>

                <div className="flex justify-end gap-2 border-t border-border-subtle pt-4">
                    <button
                        type="button"
                        onClick={onClose}
                        className="h-9 rounded-lg border border-border-subtle px-4 text-xs font-medium text-text-primary hover:bg-surface-muted"
                    >
                        Batal
                    </button>
                    <button
                        type="submit"
                        disabled={submitting}
                        className="inline-flex h-9 items-center gap-1.5 rounded-lg bg-navy px-4 text-xs font-medium text-white hover:bg-navy-hover disabled:opacity-60"
                    >
                        {submitting ? "Menyimpan..." : "Simpan dan Kirim Harga"}
                    </button>
                </div>
            </form>
        </SidePanel>
    );
}

function CreatePromotionModal({
    data,
    defaultChannel,
    onClose,
}: {
    data: StorefrontOverviewData;
    defaultChannel: string | null;
    onClose: () => void;
}) {
    const defaultStart = useMemo(() => {
        const d = new Date(Date.now() + 70 * 60 * 1000);
        d.setSeconds(0, 0);
        return toLocalDateTimeInput(d);
    }, []);
    const defaultEnd = useMemo(() => {
        const d = new Date(Date.now() + 7 * 24 * 60 * 60 * 1000);
        d.setSeconds(0, 0);
        return toLocalDateTimeInput(d);
    }, []);

    const [title, setTitle] = useState("");
    const [channelCodes, setChannelCodes] = useState<string[]>(() => {
        if (defaultChannel) return [defaultChannel];
        const withListings = data.channels
            .filter((c) => c.listings_count > 0)
            .map((c) => c.code);
        return withListings.length > 0
            ? withListings
            : data.channels.map((c) => c.code);
    });
    const [promoType, setPromoType] = useState<
        "percentage" | "fixed_price" | "flash_sale"
    >("percentage");
    const [discountPercent, setDiscountPercent] = useState<number>(15);
    const [purchaseLimit, setPurchaseLimit] = useState<number>(0);
    const [startsAt, setStartsAt] = useState(defaultStart);
    const [endsAt, setEndsAt] = useState(defaultEnd);
    const [pushNow, setPushNow] = useState(true);
    const [selectedSkus, setSelectedSkus] = useState<
        Record<number, { promo_price: number; quantity_limit: number }>
    >({});
    const [submitting, setSubmitting] = useState(false);
    const [errorText, setErrorText] = useState<string | null>(null);

    const skuChannelsMap = useMemo(() => {
        const map = new Map<number, string[]>();
        for (const l of data.listings) {
            const arr = map.get(l.master_sku_id) ?? [];
            if (!arr.includes(l.channel_code)) arr.push(l.channel_code);
            map.set(l.master_sku_id, arr);
        }
        return map;
    }, [data.listings]);

    const toggleChannel = (code: string) => {
        setChannelCodes((prev) =>
            prev.includes(code)
                ? prev.filter((c) => c !== code)
                : [...prev, code],
        );
    };

    const toggleSku = (sku: StorefrontSellableSku) => {
        setSelectedSkus((prev) => {
            if (prev[sku.id]) {
                const next = { ...prev };
                delete next[sku.id];
                return next;
            }
            const defaultPromoPrice = Math.max(
                100,
                Math.round((sku.price || 1000) * (1 - discountPercent / 100)),
            );
            return {
                ...prev,
                [sku.id]: {
                    promo_price: defaultPromoPrice,
                    quantity_limit: 0,
                },
            };
        });
    };

    const selectAllMatching = () => {
        const next: Record<
            number,
            { promo_price: number; quantity_limit: number }
        > = {};
        for (const sku of data.sellable_skus) {
            const channels = skuChannelsMap.get(sku.id) ?? [];
            if (channels.some((c) => channelCodes.includes(c))) {
                next[sku.id] = {
                    promo_price: Math.max(
                        100,
                        Math.round(
                            (sku.price || 1000) * (1 - discountPercent / 100),
                        ),
                    ),
                    quantity_limit: 0,
                };
            }
        }
        setSelectedSkus(next);
    };

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        setErrorText(null);
        const items = Object.entries(selectedSkus).map(([id, cfg]) => ({
            master_sku_id: Number(id),
            promo_price: promoType === "percentage" ? null : cfg.promo_price,
            quantity_limit: cfg.quantity_limit,
        }));

        if (channelCodes.length === 0) {
            setErrorText("Pilih minimal satu toko online.");
            return;
        }
        if (items.length === 0) {
            setErrorText("Pilih minimal satu produk untuk promo ini.");
            return;
        }

        router.post(
            "/inventory/storefront/promotions",
            {
                title: title.trim(),
                channel_codes: channelCodes,
                promo_type: promoType,
                discount_percent:
                    promoType === "percentage" ? discountPercent : null,
                purchase_limit: purchaseLimit,
                starts_at: startsAt,
                ends_at: endsAt,
                push_now: pushNow,
                items,
            },
            {
                preserveScroll: true,
                onStart: () => setSubmitting(true),
                onFinish: () => setSubmitting(false),
                onError: (errors) => {
                    const first = Object.values(errors)[0];
                    setErrorText(
                        typeof first === "string"
                            ? first
                            : "Periksa kembali isian promo.",
                    );
                },
                onSuccess: () => onClose(),
            },
        );
    };

    return (
        <SidePanel
            onClose={onClose}
            title="Buat Diskon dan Promo Toko"
            description="Terapkan promo secara serentak ke TikTok Shop, Shopee, dan Website junso.id"
        >
            <form onSubmit={submit} className="space-y-4">
                {errorText && (
                    <div className="rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-xs text-rose-700">
                        {errorText}
                    </div>
                )}

                <div>
                    <label className="mb-1 block text-xs font-semibold text-text-primary">
                        Nama Campaign Promo
                    </label>
                    <input
                        type="text"
                        required
                        maxLength={100}
                        placeholder="Contoh: Promo Gajian Desember"
                        value={title}
                        onChange={(e) => setTitle(e.target.value)}
                        className="w-full rounded-lg border border-border-subtle px-3 py-2 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                    />
                </div>

                <div>
                    <label className="mb-1.5 block text-xs font-semibold text-text-primary">
                        Toko Tujuan
                    </label>
                    <div className="grid grid-cols-1 gap-2 sm:grid-cols-3">
                        {data.channels.map((ch) => {
                            const checked = channelCodes.includes(ch.code);
                            const meta = STORE_META[ch.code];
                            return (
                                <button
                                    key={ch.id}
                                    type="button"
                                    onClick={() => toggleChannel(ch.code)}
                                    className={`flex items-center justify-between rounded-lg border px-3 py-2 text-left text-xs transition-colors ${
                                        checked
                                            ? "border-navy bg-navy/[0.04] text-text-primary"
                                            : "border-border-subtle bg-surface text-text-muted hover:border-slate-300"
                                    }`}
                                >
                                    <div className="min-w-0">
                                        <p className="truncate font-semibold">
                                            {meta?.short ?? ch.name}
                                        </p>
                                        <p className="text-[10px] text-text-muted">
                                            {ch.listings_count} SKU
                                        </p>
                                    </div>
                                    <span
                                        className={`flex h-4 w-4 shrink-0 items-center justify-center rounded border ${
                                            checked
                                                ? "border-navy bg-navy text-white"
                                                : "border-slate-300 bg-white"
                                        }`}
                                    >
                                        {checked && (
                                            <Check className="h-3 w-3" />
                                        )}
                                    </span>
                                </button>
                            );
                        })}
                    </div>
                </div>

                <div>
                    <label className="mb-1.5 block text-xs font-semibold text-text-primary">
                        Tipe Potongan Harga
                    </label>
                    <div className="grid grid-cols-1 gap-2 sm:grid-cols-3">
                        {[
                            { key: "percentage", label: "Diskon Persen (%)" },
                            { key: "fixed_price", label: "Harga Khusus (Rp)" },
                            { key: "flash_sale", label: "Flash Sale" },
                        ].map((opt) => (
                            <button
                                key={opt.key}
                                type="button"
                                onClick={() =>
                                    setPromoType(
                                        opt.key as
                                            | "percentage"
                                            | "fixed_price"
                                            | "flash_sale",
                                    )
                                }
                                className={`rounded-lg border px-2.5 py-2 text-[11px] font-medium transition-colors ${
                                    promoType === opt.key
                                        ? "border-navy bg-navy text-white"
                                        : "border-border-subtle bg-surface text-text-primary hover:bg-surface-muted"
                                }`}
                            >
                                {opt.label}
                            </button>
                        ))}
                    </div>
                </div>

                {promoType === "percentage" && (
                    <div>
                        <div className="mb-1 flex flex-wrap items-center justify-between gap-2">
                            <label className="text-xs font-semibold text-text-primary">
                                Persentase Diskon (%)
                            </label>
                            <div className="flex flex-wrap gap-1">
                                {[5, 10, 15, 20, 30].map((pct) => (
                                    <button
                                        key={pct}
                                        type="button"
                                        onClick={() => setDiscountPercent(pct)}
                                        className={`rounded border px-1.5 py-0.5 text-[10px] font-semibold ${
                                            discountPercent === pct
                                                ? "border-navy bg-navy text-white"
                                                : "border-border-subtle bg-surface-muted text-text-muted"
                                        }`}
                                    >
                                        {pct}%
                                    </button>
                                ))}
                            </div>
                        </div>
                        <input
                            type="number"
                            min={1}
                            max={90}
                            required
                            value={discountPercent}
                            onChange={(e) =>
                                setDiscountPercent(
                                    Math.min(
                                        90,
                                        Math.max(1, Number(e.target.value) || 1),
                                    ),
                                )
                            }
                            className="w-full rounded-lg border border-border-subtle px-3 py-2 text-[14px] sm:text-[13px] font-semibold tabular-nums outline-none focus:border-navy"
                        />
                    </div>
                )}

                <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                    <div>
                        <label className="mb-1 block text-xs font-semibold text-text-primary">
                            Mulai Promo (WIB)
                        </label>
                        <input
                            type="datetime-local"
                            required
                            value={startsAt}
                            onChange={(e) => setStartsAt(e.target.value)}
                            className="w-full rounded-lg border border-border-subtle px-3 py-2 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                        />
                    </div>
                    <div>
                        <label className="mb-1 block text-xs font-semibold text-text-primary">
                            Berakhir Promo (WIB)
                        </label>
                        <input
                            type="datetime-local"
                            required
                            value={endsAt}
                            onChange={(e) => setEndsAt(e.target.value)}
                            className="w-full rounded-lg border border-border-subtle px-3 py-2 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                        />
                    </div>
                </div>

                <div>
                    <label className="mb-1 block text-xs font-semibold text-text-primary">
                        Batas Beli per Pembeli (0 = Tanpa Batas)
                    </label>
                    <input
                        type="number"
                        min={0}
                        max={999}
                        value={purchaseLimit}
                        onChange={(e) =>
                            setPurchaseLimit(
                                Math.max(0, Number(e.target.value) || 0),
                            )
                        }
                        className="w-full rounded-lg border border-border-subtle px-3 py-2 text-[14px] sm:text-[13px] tabular-nums outline-none focus:border-navy"
                    />
                </div>

                {/* Pilih Produk */}
                <div>
                    <div className="mb-1.5 flex items-center justify-between">
                        <label className="text-xs font-semibold text-text-primary">
                            Pilih Produk ({Object.keys(selectedSkus).length}{" "}
                            dipilih)
                        </label>
                        <button
                            type="button"
                            onClick={selectAllMatching}
                            className="text-[11px] font-medium text-navy hover:underline"
                        >
                            Pilih semua yang tertaut
                        </button>
                    </div>

                    <div className="max-h-60 divide-y divide-border-subtle overflow-y-auto rounded-lg border border-border-subtle">
                        {data.sellable_skus.map((sku) => {
                            const cfg = selectedSkus[sku.id];
                            const checked = Boolean(cfg);
                            const linkedCodes = skuChannelsMap.get(sku.id) ?? [];
                            const previewPromo =
                                promoType === "percentage"
                                    ? Math.max(
                                          100,
                                          Math.round(
                                              (sku.price || 0) *
                                                  (1 - discountPercent / 100),
                                          ),
                                      )
                                    : cfg?.promo_price ?? sku.price;

                            return (
                                <div key={sku.id} className="p-2.5 text-xs">
                                    <div className="flex items-start gap-2.5">
                                        <input
                                            type="checkbox"
                                            checked={checked}
                                            onChange={() => toggleSku(sku)}
                                            className="mt-0.5 h-4 w-4 rounded border-slate-300 text-navy"
                                        />
                                        <div className="min-w-0 flex-1">
                                            <div className="flex items-center justify-between gap-2">
                                                <p className="truncate font-medium text-text-primary">
                                                    {sku.name}
                                                </p>
                                                <span className="shrink-0 text-[11px] tabular-nums text-text-muted">
                                                    {formatRupiah(sku.price)}
                                                </span>
                                            </div>
                                            <div className="mt-0.5 flex flex-wrap items-center gap-1.5 text-[10px] text-text-muted">
                                                <span className="font-mono text-navy">
                                                    {sku.sku}
                                                </span>
                                                {linkedCodes.length > 0 ? (
                                                    linkedCodes.map((c) => (
                                                        <span
                                                            key={c}
                                                            className="rounded bg-surface-muted px-1.5 py-0.5 text-[10px]"
                                                        >
                                                            {STORE_META[c]
                                                                ?.short ?? c}
                                                        </span>
                                                    ))
                                                ) : (
                                                    <span className="text-amber-700">
                                                        Belum tertaut ke toko
                                                    </span>
                                                )}
                                            </div>

                                            {checked && (
                                                <div className="mt-2 flex flex-wrap items-center gap-2 rounded-md bg-surface-muted/60 p-2">
                                                    {promoType ===
                                                    "percentage" ? (
                                                        <span className="text-[11px] tabular-nums">
                                                            Harga promo:{" "}
                                                            <strong className="text-rose-600">
                                                                {formatRupiah(
                                                                    previewPromo,
                                                                )}
                                                            </strong>{" "}
                                                            (-{discountPercent}
                                                            %)
                                                        </span>
                                                    ) : (
                                                        <div className="flex items-center gap-1.5">
                                                            <span className="text-[10px] text-text-muted">
                                                                Harga Promo:
                                                            </span>
                                                            <input
                                                                type="number"
                                                                min={100}
                                                                step={100}
                                                                value={
                                                                    cfg.promo_price
                                                                }
                                                                onChange={(e) =>
                                                                    setSelectedSkus(
                                                                        (
                                                                            prev,
                                                                        ) => ({
                                                                            ...prev,
                                                                            [sku.id]:
                                                                                {
                                                                                    ...prev[
                                                                                        sku
                                                                                            .id
                                                                                    ],
                                                                                    promo_price:
                                                                                        Math.max(
                                                                                            100,
                                                                                            Number(
                                                                                                e
                                                                                                    .target
                                                                                                    .value,
                                                                                            ) ||
                                                                                                100,
                                                                                        ),
                                                                                },
                                                                        }),
                                                                    )
                                                                }
                                                                className="w-28 rounded border border-border-subtle bg-white px-2 py-1 text-[11px] font-semibold tabular-nums outline-none focus:border-navy"
                                                            />
                                                        </div>
                                                    )}

                                                    <div className="ml-auto flex items-center gap-1.5">
                                                        <span className="text-[10px] text-text-muted">
                                                            Kuota:
                                                        </span>
                                                        <input
                                                            type="number"
                                                            min={0}
                                                            value={
                                                                cfg.quantity_limit
                                                            }
                                                            onChange={(e) =>
                                                                setSelectedSkus(
                                                                    (prev) => ({
                                                                        ...prev,
                                                                        [sku.id]:
                                                                            {
                                                                                ...prev[
                                                                                    sku
                                                                                        .id
                                                                                ],
                                                                                quantity_limit:
                                                                                    Math.max(
                                                                                        0,
                                                                                        Number(
                                                                                            e
                                                                                                .target
                                                                                                .value,
                                                                                        ) ||
                                                                                            0,
                                                                                    ),
                                                                            },
                                                                    }),
                                                                )
                                                            }
                                                            placeholder="0"
                                                            className="w-16 rounded border border-border-subtle bg-white px-2 py-1 text-[11px] tabular-nums outline-none focus:border-navy"
                                                        />
                                                    </div>
                                                </div>
                                            )}
                                        </div>
                                    </div>
                                </div>
                            );
                        })}
                    </div>
                </div>

                <label className="flex items-center gap-2 rounded-lg border border-border-subtle bg-surface-muted/40 px-3 py-2.5 text-xs">
                    <input
                        type="checkbox"
                        checked={pushNow}
                        onChange={(e) => setPushNow(e.target.checked)}
                        className="h-4 w-4 rounded border-slate-300 text-navy"
                    />
                    <span>
                        Langsung kirim ke toko online yang sudah terhubung
                    </span>
                </label>

                <div className="flex justify-end gap-2 border-t border-border-subtle pt-4">
                    <button
                        type="button"
                        onClick={onClose}
                        className="h-9 rounded-lg border border-border-subtle px-4 text-xs font-medium text-text-primary hover:bg-surface-muted"
                    >
                        Batal
                    </button>
                    <button
                        type="submit"
                        disabled={submitting}
                        className="inline-flex h-9 items-center gap-1.5 rounded-lg bg-navy px-4 text-xs font-medium text-white hover:bg-navy-hover disabled:opacity-60"
                    >
                        {submitting
                            ? "Memproses..."
                            : pushNow
                              ? "Simpan dan Kirim Promo"
                              : "Simpan Draf Promo"}
                    </button>
                </div>
            </form>
        </SidePanel>
    );
}
