import { Head, router, useForm, usePage } from '@inertiajs/react';
import { Download, Link2, Pencil, Plus, RefreshCw, Search, Upload } from 'lucide-react';
import { useState } from 'react';
import { PageHeader, SectionCard, WorkflowStepsBar } from '@/components/ui';
import {
    channelBadgeClass,
    formatDateTime,
    formatRupiah,
} from '@/lib/format';
import type { SharedProps } from '@/types';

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
    available_stock: number;
    safety_buffer: number;
    is_bundle: boolean;
    is_sellable?: boolean;
    is_active: boolean;
    is_low: boolean;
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
        external_sku: string | null;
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
    channelOptions?: Array<{
        id: number;
        code: string;
        name: string;
    }>;
    movements: MovementRow[];
    filters: { search: string; filter: string };
};

export default function InventoryIndex() {
    const {
        auth,
        skus,
        summaryCounts,
        webOverview,
        componentOptions,
        channelOptions = [],
        movements,
        filters,
    } = usePage<InventoryProps>().props;
    const canViewReports = Boolean(auth.user?.can_view_reports);
    const [search, setSearch] = useState(filters.search);
    const [showCreate, setShowCreate] = useState(false);
    const [showImportCsv, setShowImportCsv] = useState(false);
    const [editing, setEditing] = useState<SkuRow | null>(null);
    const [linking, setLinking] = useState<SkuRow | null>(null);
    const [adjusting, setAdjusting] = useState<SkuRow | null>(null);
    const [pushingSkuId, setPushingSkuId] = useState<number | null>(null);
    const [webSyncBusy, setWebSyncBusy] = useState<'pull' | 'push' | null>(null);

    const runWebSync = (mode: 'pull' | 'push') => {
        const endpoint =
            mode === 'pull' ? '/orders/sync-all' : '/inventory/push-all-web';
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

    const handlePushStock = (skuId: number) => {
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
        router.get(
            '/inventory',
            { filter: nextFilter, search: nextSearch },
            { preserveState: true, replace: true },
        );
    };

    const allCount = summaryCounts?.all ?? skus.length;
    const sellableCount =
        summaryCounts?.sellable ?? skus.filter((s) => s.is_sellable !== false).length;
    const materialCount =
        summaryCounts?.material ?? skus.filter((s) => s.is_sellable === false).length;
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
                    actions={
                        canViewReports ? (
                            <div className="flex flex-wrap items-center gap-2">
                                <a
                                    href="/inventory/export-accurate"
                                    className="inline-flex items-center gap-1.5 rounded-xl border border-border-subtle bg-surface px-3.5 py-2 text-xs font-semibold text-text-primary hover:border-navy hover:text-navy"
                                >
                                    <Download className="h-3.5 w-3.5" />
                                    Ekspor CSV Accurate
                                </a>
                                <button
                                    type="button"
                                    onClick={() => setShowImportCsv(true)}
                                    className="inline-flex items-center gap-1.5 rounded-xl border border-navy bg-surface px-3.5 py-2 text-xs font-bold text-navy hover:bg-navy hover:text-white"
                                >
                                    <Upload className="h-3.5 w-3.5" />
                                    Impor CSV Accurate
                                </button>
                                <button
                                    type="button"
                                    onClick={() => setShowCreate(true)}
                                    className="inline-flex items-center gap-1.5 rounded-xl bg-navy px-4 py-2 text-xs font-bold text-white hover:bg-navy-hover"
                                >
                                    <Plus className="h-3.5 w-3.5" />
                                    Tambah Produk
                                </button>
                            </div>
                        ) : undefined
                    }
                />

                <WorkflowStepsBar
                    steps={[
                        {
                            step: 1,
                            title: 'Semua Item',
                            count: allCount,
                            countLabel: 'item',
                            onClick: () => applyFilter('all'),
                            tone: 'indigo',
                        },
                        {
                            step: 2,
                            title: 'Produk Jual',
                            count: sellableCount,
                            countLabel: 'SKU',
                            onClick: () => applyFilter('sellable'),
                            tone: 'teal',
                        },
                        {
                            step: 3,
                            title: 'Bahan Kemas',
                            count: materialCount,
                            countLabel: 'item',
                            onClick: () => applyFilter('material'),
                            tone: 'slate',
                        },
                        {
                            step: 4,
                            title: 'Stok Minimum',
                            count: lowStockCount,
                            countLabel: 'perlu cek',
                            onClick: () => applyFilter('low_stock'),
                            tone: 'amber',
                        },
                    ]}
                />

                {webOverview && (
                    <div className="flex flex-wrap items-center justify-between gap-3 rounded-2xl border border-indigo-200 bg-indigo-50/50 px-4 py-3 text-xs">
                        <div className="space-y-1">
                            <div className="flex flex-wrap items-center gap-2">
                                <span
                                    className={`inline-flex items-center gap-1 rounded-full border px-2 py-0.5 text-[10px] font-bold ${
                                        webOverview.connection_ok !== false &&
                                        (webOverview.failed_logs_24h ?? 0) === 0
                                            ? 'border-emerald-200 bg-emerald-50 text-emerald-700'
                                            : 'border-amber-200 bg-amber-50 text-amber-800'
                                    }`}
                                >
                                    {webOverview.connection_ok !== false
                                        ? 'Terhubung'
                                        : 'Perlu Sinkron'}{' '}
                                    · {webOverview.failed_logs_24h ?? 0} Error
                                </span>
                                <span
                                    title={webOverview.source_url}
                                    className="font-bold text-navy"
                                >
                                    Koneksi Stok Gudang ke{' '}
                                    {webOverview.connection_label ||
                                        'Website junso.id'}
                                </span>
                            </div>
                            <div className="flex flex-wrap items-center gap-x-4 gap-y-1 text-text-muted">
                                <span className="tabular-nums text-text-primary">
                                    Stok Web Terdaftar:{' '}
                                    <strong>
                                        {webOverview.web_stock_total.toLocaleString(
                                            'id-ID',
                                        )}{' '}
                                        pcs
                                    </strong>{' '}
                                    ({webOverview.listings_count} SKU)
                                </span>
                                <span className="tabular-nums text-text-primary">
                                    Stok Gudang Jual CRM / Accurate:{' '}
                                    <strong className="text-navy">
                                        {webOverview.warehouse_sellable_stock.toLocaleString(
                                            'id-ID',
                                        )}{' '}
                                        pcs
                                    </strong>
                                </span>
                                {webOverview.last_synced_at && (
                                    <span>
                                        Sinkron:{' '}
                                        {formatDateTime(
                                            webOverview.last_synced_at,
                                        )}
                                    </span>
                                )}
                            </div>
                        </div>

                        <div className="flex flex-wrap items-center gap-2">
                            <button
                                type="button"
                                disabled={webSyncBusy !== null}
                                onClick={() => runWebSync('pull')}
                                className="inline-flex items-center gap-1.5 rounded-xl border border-navy bg-surface px-3 py-1.5 text-[11px] font-bold text-navy hover:bg-navy hover:text-white disabled:opacity-60"
                            >
                                <RefreshCw
                                    className={`h-3.5 w-3.5 ${webSyncBusy === 'pull' ? 'animate-spin' : ''}`}
                                />
                                {webSyncBusy === 'pull'
                                    ? 'Menarik...'
                                    : 'Tarik Data Web'}
                            </button>
                            {canViewReports && (
                                <button
                                    type="button"
                                    disabled={webSyncBusy !== null}
                                    onClick={() => runWebSync('push')}
                                    className="inline-flex items-center gap-1.5 rounded-xl bg-navy px-3 py-1.5 text-[11px] font-bold text-white hover:bg-navy-hover disabled:opacity-60"
                                >
                                    <RefreshCw
                                        className={`h-3.5 w-3.5 ${webSyncBusy === 'push' ? 'animate-spin' : ''}`}
                                    />
                                    {webSyncBusy === 'push'
                                        ? 'Mengirim...'
                                        : 'Kirim Stok Gudang ke Web'}
                                </button>
                            )}
                        </div>
                    </div>
                )}

                <div className="flex flex-col gap-2.5 rounded-2xl border border-border-subtle bg-surface p-3 shadow-[0_1px_3px_rgba(17,24,39,0.03)] sm:flex-row sm:items-center sm:justify-between">
                    <div className="no-scrollbar scroll-fade -mx-1 flex flex-nowrap gap-1.5 overflow-x-auto px-1 sm:mx-0 sm:flex-wrap sm:overflow-visible sm:px-0 sm:[mask-image:none]">
                        {[
                            { key: 'all', label: `Semua Item (${allCount})` },
                            { key: 'sellable', label: `Produk Jual (${sellableCount})` },
                            { key: 'material', label: `Bahan Kemas (${materialCount})` },
                            { key: 'low_stock', label: `Stok Minimum (${lowStockCount})` },
                            { key: 'bundle', label: `Paket Bundle (${bundleCount})` },
                        ].map((tab) => (
                            <button
                                key={tab.key}
                                type="button"
                                onClick={() => applyFilter(tab.key)}
                                className={`shrink-0 rounded-xl border px-3 py-1.5 text-xs font-semibold transition-colors ${
                                    filters.filter === tab.key
                                        ? 'border-navy bg-navy text-white'
                                        : 'border-border-subtle bg-surface-muted/50 text-text-muted hover:border-navy hover:text-text-primary'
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
                        <div className="relative flex-1 sm:w-56">
                            <Search className="absolute top-2.5 left-3 h-3.5 w-3.5 text-text-muted" />
                            <input
                                value={search}
                                onChange={(e) => setSearch(e.target.value)}
                                placeholder="Cari kode SKU atau nama..."
                                className="w-full rounded-xl border border-border-subtle py-1.5 pr-3 pl-8 text-xs outline-none focus:border-navy"
                            />
                        </div>
                        <button
                            type="submit"
                            className="rounded-xl border border-navy px-3.5 py-1.5 text-xs font-bold text-navy hover:bg-navy hover:text-white"
                        >
                            Cari
                        </button>
                    </form>
                </div>

                {/* Tabel Desktop */}
                <div className="hidden overflow-x-auto rounded-2xl border border-border-subtle bg-surface shadow-[0_1px_3px_rgba(17,24,39,0.03)] md:block">
                    <table className="w-full text-left text-xs">
                        <thead className="border-b border-border-subtle bg-surface-muted/70 text-[11px] font-semibold text-text-muted">
                            <tr>
                                <th className="px-4 py-3">Produk</th>
                                <th className="px-4 py-3 text-right">
                                    {canViewReports
                                        ? 'Harga Jual'
                                        : 'Mode Tampilan'}
                                </th>
                                <th className="px-4 py-3 text-right">
                                    Stok Gudang
                                </th>
                                <th className="px-4 py-3 text-right">
                                    Siap Jual / Aman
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
                                                <span className="font-mono font-bold text-navy">
                                                    {sku.sku}
                                                </span>
                                                {sku.accurate_code &&
                                                    sku.accurate_code.toUpperCase() !==
                                                        sku.sku.toUpperCase() && (
                                                        <span className="rounded border border-slate-200 bg-slate-100 px-1.5 py-0.5 font-mono text-[11px] font-semibold text-slate-700">
                                                            Kode Acc:{' '}
                                                            {sku.accurate_code}
                                                        </span>
                                                    )}
                                                {sku.is_bundle && (
                                                    <span className="rounded border border-indigo-200 bg-indigo-50 px-1.5 py-0.5 text-[11px] font-bold text-navy uppercase">
                                                        Paket
                                                    </span>
                                                )}
                                                {sku.is_sellable === false && (
                                                    <span className="rounded border border-amber-200 bg-amber-50 px-1.5 py-0.5 text-[11px] font-bold text-amber-800 uppercase">
                                                        Gudang Internal
                                                    </span>
                                                )}
                                                {!sku.is_active && (
                                                    <span className="rounded border border-border-subtle bg-surface-muted px-1.5 py-0.5 text-[11px] font-bold text-text-muted uppercase">
                                                        Nonaktif
                                                    </span>
                                                )}
                                            </div>
                                            <p className="mt-0.5 font-semibold text-text-primary">
                                                {sku.name}
                                            </p>
                                            {(sku.category_name || sku.unit) && (
                                                <p className="mt-0.5 text-[11px] text-text-muted">
                                                    {sku.category_name || 'Umum'} · Satuan {sku.unit || 'PCS'}
                                                </p>
                                            )}
                                            {sku.is_bundle &&
                                                sku.bundle_items.length > 0 && (
                                                    <p className="mt-0.5 text-[11px] text-text-muted">
                                                        Isi:{' '}
                                                        {sku.bundle_items
                                                            .map(
                                                                (b) =>
                                                                    `${b.component_sku} x${b.qty}`,
                                                            )
                                                            .join(' + ')}
                                                    </p>
                                                )}
                                        </td>
                                        <td className="tabular-nums px-4 py-2.5 text-right font-medium whitespace-nowrap">
                                            {canViewReports &&
                                            sku.price !== null ? (
                                                formatRupiah(sku.price)
                                            ) : (
                                                <span className="text-[11px] font-normal text-text-muted">
                                                    Fokus Gudang
                                                </span>
                                            )}
                                        </td>
                                        <td className="tabular-nums px-4 py-3 text-right">
                                            <span
                                                className={`text-sm font-bold ${
                                                    sku.is_low
                                                        ? 'text-danger'
                                                        : 'text-text-primary'
                                                }`}
                                            >
                                                {sku.effective_stock}
                                            </span>
                                            {sku.is_bundle && (
                                                <span className="block text-[10px] text-text-muted">
                                                    Hitung otomatis
                                                </span>
                                            )}
                                        </td>
                                        <td className="tabular-nums px-4 py-3 text-right">
                                            <span className="font-bold text-emerald-700">
                                                Jual: {sku.available_stock}
                                            </span>
                                            <span className="block text-[10px] text-text-muted">
                                                Cadangan: {sku.safety_buffer}
                                            </span>
                                        </td>
                                        <td className="px-4 py-3">
                                            <div className="flex flex-wrap gap-1">
                                                {sku.listings.length === 0 ? (
                                                    <span className="text-text-muted">
                                                        Belum ada
                                                    </span>
                                                ) : (
                                                    sku.listings.map((l) =>
                                                        canViewReports ? (
                                                            <button
                                                                key={l.id}
                                                                type="button"
                                                                onClick={() =>
                                                                    router.patch(
                                                                        `/inventory/listings/${l.id}`,
                                                                        {
                                                                            sync_stock:
                                                                                !l.sync_stock,
                                                                        },
                                                                    )
                                                                }
                                                                title="Klik untuk aktif/matikan kirim stok otomatis ke toko ini"
                                                                className={`rounded-lg border px-2 py-0.5 text-[10px] font-semibold ${
                                                                    l.sync_stock
                                                                        ? channelBadgeClass(
                                                                              l.channel_code,
                                                                          )
                                                                        : 'border-border-subtle bg-surface-muted text-text-muted line-through'
                                                                }`}
                                                            >
                                                                {l.channel_name}{' '}
                                                                (
                                                                {l.last_synced_stock ??
                                                                    '-'}
                                                                )
                                                            </button>
                                                        ) : (
                                                            <span
                                                                key={l.id}
                                                                className={`rounded-lg border px-2 py-0.5 text-[10px] font-semibold ${
                                                                    l.sync_stock
                                                                        ? channelBadgeClass(
                                                                              l.channel_code,
                                                                          )
                                                                        : 'border-border-subtle bg-surface-muted text-text-muted line-through'
                                                                }`}
                                                            >
                                                                {l.channel_name}{' '}
                                                                (
                                                                {l.last_synced_stock ??
                                                                    '-'}
                                                                )
                                                            </span>
                                                        ),
                                                    )
                                                )}
                                            </div>
                                        </td>
                                        <td className="px-4 py-2.5 text-right">
                                            <div className="inline-flex flex-wrap items-center justify-end gap-1">
                                                {canViewReports && (
                                                    <>
                                                        <button
                                                            type="button"
                                                            onClick={() =>
                                                                setEditing(sku)
                                                            }
                                                            className="inline-flex items-center gap-1 whitespace-nowrap rounded-lg border border-border-subtle px-2 py-1 text-[11px] font-semibold text-text-primary hover:border-navy hover:text-navy"
                                                        >
                                                            <Pencil className="h-3 w-3" />
                                                            Edit
                                                        </button>
                                                        <button
                                                            type="button"
                                                            onClick={() =>
                                                                setLinking(sku)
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
                                                            setAdjusting(sku)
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
                                                    className="inline-flex items-center gap-1 whitespace-nowrap rounded-lg border border-indigo-200 bg-indigo-50/70 px-2 py-1 text-[11px] font-bold text-navy hover:bg-navy hover:text-white disabled:opacity-60"
                                                >
                                                    <RefreshCw
                                                        className={`h-3 w-3 ${pushingSkuId === sku.id ? 'animate-spin' : ''}`}
                                                    />
                                                    {pushingSkuId === sku.id
                                                        ? 'Kirim...'
                                                        : 'Push'}
                                                </button>
                                            </div>
                                        </td>
                                    </tr>
                                ))
                            )}
                        </tbody>
                    </table>
                </div>

                {/* Kartu Mobile (< md) */}
                <div className="space-y-3 md:hidden">
                    {skus.length === 0 ? (
                        <div className="rounded-2xl border border-dashed border-border-subtle bg-surface p-8 text-center text-xs text-text-muted">
                            Belum ada data produk untuk filter ini.
                        </div>
                    ) : (
                        skus.map((sku) => (
                            <div
                                key={sku.id}
                                className="rounded-2xl border border-border-subtle bg-surface p-4"
                            >
                                <div className="flex items-start justify-between gap-2">
                                    <div className="min-w-0">
                                        <div className="flex flex-wrap items-center gap-1.5">
                                            <span className="font-mono text-xs font-bold text-navy">
                                                {sku.sku}
                                            </span>
                                            {sku.is_bundle && (
                                                <span className="rounded border border-indigo-200 bg-indigo-50 px-1.5 py-0.5 text-[11px] font-bold text-navy uppercase">
                                                    Paket
                                                </span>
                                            )}
                                            {!sku.is_active && (
                                                <span className="rounded border border-border-subtle bg-surface-muted px-1.5 py-0.5 text-[11px] font-bold text-text-muted uppercase">
                                                    Nonaktif
                                                </span>
                                            )}
                                        </div>
                                        <p className="mt-0.5 text-xs font-bold text-text-primary">
                                            {sku.name}
                                        </p>
                                        {canViewReports &&
                                            sku.price !== null && (
                                                <p className="tabular-nums mt-0.5 text-[11px] font-semibold text-navy">
                                                    {formatRupiah(sku.price)}
                                                </p>
                                            )}
                                        {sku.is_bundle &&
                                            sku.bundle_items.length > 0 && (
                                                <p className="mt-0.5 text-[11px] text-text-muted">
                                                    Isi:{' '}
                                                    {sku.bundle_items
                                                        .map(
                                                            (b) =>
                                                                `${b.component_sku} x${b.qty}`,
                                                        )
                                                        .join(' + ')}
                                                </p>
                                            )}
                                    </div>
                                    <div className="tabular-nums shrink-0 text-right">
                                        <p
                                            className={`text-sm font-bold ${sku.is_low ? 'text-danger' : 'text-text-primary'}`}
                                        >
                                            {sku.effective_stock} pcs
                                        </p>
                                        <p className="text-[10px] text-emerald-700">
                                            Jual {sku.available_stock} (aman{' '}
                                            {sku.safety_buffer})
                                        </p>
                                    </div>
                                </div>
                                {sku.listings.length > 0 && (
                                    <div className="mt-2.5 flex flex-wrap gap-1">
                                        {sku.listings.map((l) =>
                                            canViewReports ? (
                                                <button
                                                    key={l.id}
                                                    type="button"
                                                    onClick={() =>
                                                        router.patch(
                                                            `/inventory/listings/${l.id}`,
                                                            {
                                                                sync_stock:
                                                                    !l.sync_stock,
                                                            },
                                                            {
                                                                preserveScroll: true,
                                                            },
                                                        )
                                                    }
                                                    className={`rounded-lg border px-2 py-0.5 text-[10px] font-semibold ${
                                                        l.sync_stock
                                                            ? channelBadgeClass(
                                                                  l.channel_code,
                                                              )
                                                            : 'border-border-subtle bg-surface-muted text-text-muted line-through'
                                                    }`}
                                                >
                                                    {l.channel_name} (
                                                    {l.last_synced_stock ?? '-'}
                                                    )
                                                </button>
                                            ) : (
                                                <span
                                                    key={l.id}
                                                    className={`rounded-lg border px-2 py-0.5 text-[10px] font-semibold ${
                                                        l.sync_stock
                                                            ? channelBadgeClass(
                                                                  l.channel_code,
                                                              )
                                                            : 'border-border-subtle bg-surface-muted text-text-muted line-through'
                                                    }`}
                                                >
                                                    {l.channel_name} (
                                                    {l.last_synced_stock ?? '-'}
                                                    )
                                                </span>
                                            ),
                                        )}
                                    </div>
                                )}
                                <div className="mt-3 flex flex-wrap gap-2">
                                    {canViewReports && (
                                        <>
                                            <button
                                                type="button"
                                                onClick={() => setEditing(sku)}
                                                className="inline-flex items-center justify-center gap-1 rounded-xl border border-border-subtle px-3 py-1.5 text-xs font-semibold text-text-primary"
                                            >
                                                <Pencil className="h-3 w-3" />
                                                Edit
                                            </button>
                                            <button
                                                type="button"
                                                onClick={() => setLinking(sku)}
                                                className="inline-flex items-center justify-center gap-1 rounded-xl border border-border-subtle px-3 py-1.5 text-xs font-semibold text-text-primary"
                                            >
                                                <Link2 className="h-3 w-3" />
                                                Toko
                                            </button>
                                        </>
                                    )}
                                    {!sku.is_bundle && (
                                        <button
                                            type="button"
                                            onClick={() => setAdjusting(sku)}
                                            className="flex-1 rounded-xl border border-border-subtle px-3 py-1.5 text-xs font-semibold text-text-primary"
                                        >
                                            Ubah Stok
                                        </button>
                                    )}
                                    <button
                                        type="button"
                                        disabled={pushingSkuId === sku.id}
                                        onClick={() => handlePushStock(sku.id)}
                                        className="inline-flex flex-1 items-center justify-center gap-1 rounded-xl bg-navy px-3 py-1.5 text-xs font-bold text-white disabled:opacity-60"
                                    >
                                        <RefreshCw
                                            className={`h-3 w-3 ${pushingSkuId === sku.id ? 'animate-spin' : ''}`}
                                        />
                                        {pushingSkuId === sku.id
                                            ? 'Mengirim...'
                                            : 'Update Toko'}
                                    </button>
                                </div>
                            </div>
                        ))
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
                                            <span className="font-mono font-bold text-navy">
                                                {m.sku}
                                            </span>
                                            <span
                                                className={`tabular-nums rounded-lg px-2 py-0.5 text-[11px] font-bold ${
                                                    m.delta >= 0
                                                        ? 'bg-emerald-50 text-emerald-700'
                                                        : 'bg-rose-50 text-danger'
                                                }`}
                                            >
                                                {m.delta > 0
                                                    ? `+${m.delta}`
                                                    : m.delta}
                                                {' → '}Sisa {m.stock_after}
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
                                    <th className="py-2 pr-3">Kode Produk</th>
                                    <th className="py-2 pr-3 text-right">
                                        Perubahan
                                    </th>
                                    <th className="py-2 pr-3 text-right">
                                        Sisa Akhir
                                    </th>
                                    <th className="py-2 pr-3">Asal Kejadian</th>
                                    <th className="py-2">Keterangan</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-border-subtle tabular-nums">
                                {movements.map((m) => (
                                    <tr key={m.id}>
                                        <td className="py-2 pr-3 text-text-muted">
                                            {formatDateTime(m.created_at)}
                                        </td>
                                        <td className="py-2 pr-3 font-mono font-semibold text-navy">
                                            {m.sku}
                                        </td>
                                        <td
                                            className={`py-2 pr-3 text-right font-bold ${
                                                m.delta >= 0
                                                    ? 'text-emerald-700'
                                                    : 'text-danger'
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
                                            {m.note ?? m.reference_id ?? '—'}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                            </div>
                        </>
                    )}
                </SectionCard>

                {showCreate && (
                    <CreateSkuModal
                        componentOptions={componentOptions}
                        onClose={() => setShowCreate(false)}
                    />
                )}

                {editing && (
                    <EditSkuModal
                        sku={editing}
                        componentOptions={componentOptions}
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

                {adjusting && (
                    <AdjustStockModal
                        sku={adjusting}
                        onClose={() => setAdjusting(null)}
                    />
                )}

                {showImportCsv && (
                    <ImportAccurateCsvModal
                        onClose={() => setShowImportCsv(false)}
                    />
                )}
            </div>
        </>
    );
}

function ImportAccurateCsvModal({ onClose }: { onClose: () => void }) {
    const form = useForm<{ csv_file: File | null }>({
        csv_file: null,
    });

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        form.post('/inventory/import-accurate', {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: () => onClose(),
        });
    };

    return (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/50 p-4">
            <form
                onSubmit={submit}
                className="w-full max-w-md space-y-4 rounded-2xl border border-border-subtle bg-surface p-5 shadow-xl sm:p-6"
            >
                <div className="border-b border-border-subtle pb-3">
                    <h2 className="text-base font-bold text-text-primary">
                        Impor CSV Barang Accurate Online
                    </h2>
                    <p className="mt-1 text-xs text-text-muted">
                        Unggah file CSV hasil ekspor menu Barang Jasa atau
                        daftar-barang.xlsx. Baris ganda dari ekspor Accurate
                        otomatis disaring berdasarkan Kode Barang.
                    </p>
                </div>

                <div>
                    <label className="mb-1.5 block text-xs font-semibold text-text-primary">
                        Pilih File CSV (.csv)
                    </label>
                    <input
                        type="file"
                        accept=".csv,.txt"
                        required
                        onChange={(e) =>
                            form.setData(
                                'csv_file',
                                e.target.files?.[0] ?? null,
                            )
                        }
                        className="w-full rounded-xl border border-border-subtle bg-surface-muted/40 px-3 py-2 text-xs"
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
                        className="rounded-xl bg-navy px-4 py-2 text-xs font-bold text-white hover:bg-navy-hover disabled:opacity-60"
                    >
                        {form.processing ? 'Mengimpor...' : 'Mulai Impor CSV'}
                    </button>
                </div>
            </form>
        </div>
    );
}

function EditSkuModal({
    sku,
    componentOptions,
    onClose,
}: {
    sku: SkuRow;
    componentOptions: Array<{
        id: number;
        sku: string;
        name: string;
        stock_on_hand: number;
    }>;
    onClose: () => void;
}) {
    const form = useForm<{
        name: string;
        accurate_code: string;
        category_name: string;
        unit: string;
        price: number;
        cost_price: number;
        packaging_cost: number;
        safety_buffer: number;
        is_active: boolean;
        is_sellable: boolean;
        is_bundle: boolean;
        bundle_items: Array<{ component_sku_id: number; qty: number }>;
    }>({
        name: sku.name,
        accurate_code: sku.accurate_code ?? sku.sku,
        category_name: sku.category_name ?? 'Skincare',
        unit: sku.unit ?? (sku.is_bundle ? 'Paket' : 'PCS'),
        price: sku.price ?? 0,
        cost_price: sku.cost_price ?? 0,
        packaging_cost: sku.packaging_cost ?? 0,
        safety_buffer: sku.safety_buffer,
        is_active: sku.is_active,
        is_sellable: sku.is_sellable !== false,
        is_bundle: sku.is_bundle,
        bundle_items: sku.bundle_items.map((b) => ({
            component_sku_id: b.component_sku_id,
            qty: b.qty,
        })),
    });

    const addComponent = () => {
        const candidates = componentOptions.filter((c) => c.id !== sku.id);
        if (candidates.length === 0) return;
        form.setData('bundle_items', [
            ...form.data.bundle_items,
            { component_sku_id: candidates[0].id, qty: 1 },
        ]);
    };

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        form.put(`/inventory/skus/${sku.id}`, {
            preserveScroll: true,
            onSuccess: () => onClose(),
        });
    };

    return (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/50 p-4">
            <form
                onSubmit={submit}
                className="max-h-[90dvh] w-full max-w-lg space-y-4 overflow-y-auto rounded-2xl border border-border-subtle bg-surface p-5 shadow-xl sm:p-6"
            >
                <div className="border-b border-border-subtle pb-3">
                    <h2 className="text-base font-bold text-text-primary">
                        Edit Produk ({sku.sku})
                    </h2>
                    <p className="mt-0.5 text-[11px] text-text-muted">
                        Atur harga, modal HPP, kemasan, isi paket bundle, dan
                        cadangan aman lintas 3 toko.
                    </p>
                </div>

                <div>
                    <label className="mb-1 block text-xs font-semibold text-text-primary">
                        Nama Produk
                    </label>
                    <input
                        required
                        value={form.data.name}
                        onChange={(e) => form.setData('name', e.target.value)}
                        className="w-full rounded-xl border border-border-subtle px-3.5 py-2 text-xs outline-none focus:border-navy"
                    />
                    {form.errors.name && (
                        <p className="mt-1 text-[11px] text-rose-600">
                            {form.errors.name}
                        </p>
                    )}
                </div>

                <div className="grid grid-cols-3 gap-2.5">
                    <div>
                        <label className="mb-1 block text-xs font-semibold text-text-primary">
                            Kode Accurate
                        </label>
                        <input
                            value={form.data.accurate_code}
                            onChange={(e) =>
                                form.setData('accurate_code', e.target.value)
                            }
                            className="w-full rounded-xl border border-border-subtle px-3 py-2 font-mono text-xs outline-none focus:border-navy"
                        />
                    </div>
                    <div>
                        <label className="mb-1 block text-xs font-semibold text-text-primary">
                            Kategori
                        </label>
                        <input
                            value={form.data.category_name}
                            onChange={(e) =>
                                form.setData('category_name', e.target.value)
                            }
                            className="w-full rounded-xl border border-border-subtle px-3 py-2 text-xs outline-none focus:border-navy"
                        />
                    </div>
                    <div>
                        <label className="mb-1 block text-xs font-semibold text-text-primary">
                            Satuan
                        </label>
                        <select
                            value={form.data.unit}
                            onChange={(e) =>
                                form.setData('unit', e.target.value)
                            }
                            className="w-full rounded-xl border border-border-subtle bg-surface px-3 py-2 text-xs outline-none focus:border-navy"
                        >
                            <option value="PCS">PCS</option>
                            <option value="Paket">Paket</option>
                        </select>
                    </div>
                </div>

                <div className="grid grid-cols-2 gap-3">
                    <div>
                        <label className="mb-1 block text-xs font-semibold text-text-primary">
                            Harga Jual (Rp)
                        </label>
                        <input
                            type="number"
                            required
                            min={0}
                            value={form.data.price}
                            onChange={(e) =>
                                form.setData('price', Number(e.target.value))
                            }
                            className="w-full rounded-xl border border-border-subtle px-3.5 py-2 text-xs outline-none focus:border-navy"
                        />
                    </div>
                    <div>
                        <label className="mb-1 block text-xs font-semibold text-text-primary">
                            Stok Cadangan Aman
                        </label>
                        <input
                            type="number"
                            required
                            min={0}
                            value={form.data.safety_buffer}
                            onChange={(e) =>
                                form.setData(
                                    'safety_buffer',
                                    Number(e.target.value),
                                )
                            }
                            className="w-full rounded-xl border border-border-subtle px-3.5 py-2 text-xs outline-none focus:border-navy"
                        />
                    </div>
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
                                    'cost_price',
                                    Number(e.target.value),
                                )
                            }
                            className="w-full rounded-xl border border-border-subtle px-3.5 py-2 text-xs outline-none focus:border-navy disabled:bg-surface-muted"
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
                                    'packaging_cost',
                                    Number(e.target.value),
                                )
                            }
                            className="w-full rounded-xl border border-border-subtle px-3.5 py-2 text-xs outline-none focus:border-navy"
                        />
                    </div>
                </div>

                <label className="flex items-center gap-2 rounded-xl border border-border-subtle bg-surface-muted/50 px-3 py-2 text-xs">
                    <input
                        type="checkbox"
                        checked={form.data.is_sellable}
                        onChange={(e) =>
                            form.setData('is_sellable', e.target.checked)
                        }
                        className="accent-navy"
                    />
                    Produk dijual di toko online (hapus centang jika bahan kemas atau stok internal)
                </label>

                <label className="flex items-center gap-2 rounded-xl border border-border-subtle bg-surface-muted/50 px-3 py-2 text-xs">
                    <input
                        type="checkbox"
                        checked={form.data.is_bundle}
                        onChange={(e) =>
                            form.setData('is_bundle', e.target.checked)
                        }
                        className="accent-navy"
                    />
                    Paket Bundle (stok dan modal otomatis dihitung dari SKU
                    satuan)
                </label>

                {form.data.is_bundle && (
                    <div className="space-y-2 rounded-xl border border-border-subtle bg-surface-muted/40 p-3">
                        <div className="flex items-center justify-between">
                            <span className="text-xs font-bold text-text-primary">
                                Komponen Paket
                            </span>
                            <button
                                type="button"
                                onClick={addComponent}
                                className="text-xs font-bold text-navy hover:underline"
                            >
                                + Tambah Komponen
                            </button>
                        </div>
                        {form.data.bundle_items.map((item, idx) => (
                            <div key={idx} className="flex gap-2">
                                <select
                                    value={item.component_sku_id}
                                    onChange={(e) => {
                                        const next = [...form.data.bundle_items];
                                        next[idx] = {
                                            ...next[idx],
                                            component_sku_id: Number(
                                                e.target.value,
                                            ),
                                        };
                                        form.setData('bundle_items', next);
                                    }}
                                    className="flex-1 rounded-lg border border-border-subtle bg-surface px-2.5 py-1.5 text-xs"
                                >
                                    {componentOptions
                                        .filter((opt) => opt.id !== sku.id)
                                        .map((opt) => (
                                            <option key={opt.id} value={opt.id}>
                                                {opt.sku} — {opt.name}
                                            </option>
                                        ))}
                                </select>
                                <input
                                    type="number"
                                    min={1}
                                    value={item.qty}
                                    onChange={(e) => {
                                        const next = [...form.data.bundle_items];
                                        next[idx] = {
                                            ...next[idx],
                                            qty: Number(e.target.value),
                                        };
                                        form.setData('bundle_items', next);
                                    }}
                                    className="w-16 rounded-lg border border-border-subtle bg-surface px-2 py-1.5 text-xs"
                                />
                                <button
                                    type="button"
                                    onClick={() =>
                                        form.setData(
                                            'bundle_items',
                                            form.data.bundle_items.filter(
                                                (_, i) => i !== idx,
                                            ),
                                        )
                                    }
                                    className="rounded-lg border border-rose-200 px-2 text-xs text-rose-600"
                                >
                                    ×
                                </button>
                            </div>
                        ))}
                    </div>
                )}

                <label className="flex items-center gap-2 rounded-xl border border-border-subtle bg-surface-muted/50 px-3 py-2 text-xs">
                    <input
                        type="checkbox"
                        checked={form.data.is_active}
                        onChange={(e) =>
                            form.setData('is_active', e.target.checked)
                        }
                        className="accent-navy"
                    />
                    Produk aktif dijual dan dipantau stoknya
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
                        className="rounded-xl bg-navy px-4 py-2 text-xs font-bold text-white hover:bg-navy-hover disabled:opacity-60"
                    >
                        {form.processing ? 'Menyimpan...' : 'Simpan Perubahan'}
                    </button>
                </div>
            </form>
        </div>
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
        channels.find((c) => c.code !== 'web_junso') ?? channels[0];
    const form = useForm({
        channel_id: defaultChannel?.id ?? 1,
        external_product_id: '',
        external_variant_id: '',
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

    return (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/50 p-4">
            <form
                onSubmit={submit}
                className="max-h-[90dvh] w-full max-w-md space-y-4 overflow-y-auto rounded-2xl border border-border-subtle bg-surface p-5 shadow-xl sm:p-6"
            >
                <div className="border-b border-border-subtle pb-3">
                    <h2 className="text-base font-bold text-text-primary">
                        Tautkan {sku.sku} ke Toko / Marketplace
                    </h2>
                    <p className="mt-0.5 text-xs text-text-muted">
                        Petakan ID produk dan varian Shopee atau TikTok Shop
                        agar stok otomatis diperbarui ke semua toko.
                    </p>
                </div>

                <div>
                    <label className="mb-1 block text-xs font-semibold text-text-primary">
                        Pilih Kanal Toko
                    </label>
                    <select
                        value={form.data.channel_id}
                        onChange={(e) =>
                            form.setData('channel_id', Number(e.target.value))
                        }
                        className="w-full rounded-xl border border-border-subtle bg-surface px-3 py-2 text-xs outline-none focus:border-navy"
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
                                    'external_product_id',
                                    e.target.value,
                                )
                            }
                            placeholder="ID item Shopee/TikTok"
                            className="w-full rounded-xl border border-border-subtle px-3 py-2 text-xs outline-none focus:border-navy"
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
                                    'external_variant_id',
                                    e.target.value,
                                )
                            }
                            placeholder="Opsional"
                            className="w-full rounded-xl border border-border-subtle px-3 py-2 text-xs outline-none focus:border-navy"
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
                            form.setData('external_sku', e.target.value)
                        }
                        className="w-full rounded-xl border border-border-subtle px-3 py-2 text-xs outline-none focus:border-navy"
                    />
                </div>

                <label className="flex items-center gap-2 text-xs">
                    <input
                        type="checkbox"
                        checked={form.data.sync_stock}
                        onChange={(e) =>
                            form.setData('sync_stock', e.target.checked)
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
                        className="rounded-xl bg-navy px-4 py-2 text-xs font-bold text-white hover:bg-navy-hover disabled:opacity-60"
                    >
                        {form.processing ? 'Menyimpan...' : 'Simpan Tautan'}
                    </button>
                </div>
            </form>
        </div>
    );
}

function AdjustStockModal({
    sku,
    onClose,
}: {
    sku: SkuRow;
    onClose: () => void;
}) {
    const form = useForm({ delta: 0, note: '' });

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        form.post(`/inventory/skus/${sku.id}/adjust`, {
            onSuccess: () => onClose(),
        });
    };

    return (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/50 p-4">
            <form
                onSubmit={submit}
                className="max-h-[90dvh] w-full max-w-sm space-y-4 overflow-y-auto rounded-2xl border border-border-subtle bg-surface p-5 shadow-xl sm:p-6"
            >
                <h2 className="text-base font-bold text-text-primary">
                    Ubah Jumlah Stok ({sku.sku})
                </h2>
                <p className="text-xs leading-relaxed text-text-muted">
                    Stok gudang saat ini: <strong>{sku.stock_on_hand}</strong>.
                    Ketik angka positif (mis. <code>10</code>) untuk menambah
                    stok, atau angka minus (mis. <code>-2</code>) jika ada
                    barang rusak.
                </p>
                <div>
                    <label className="mb-1 block text-xs font-semibold text-text-primary">
                        Tambah / Kurangi Sebanyak
                    </label>
                    <input
                        type="number"
                        required
                        value={form.data.delta}
                        onChange={(e) =>
                            form.setData('delta', Number(e.target.value))
                        }
                        className="w-full rounded-xl border border-border-subtle px-3.5 py-2 text-xs outline-none focus:border-navy"
                    />
                </div>
                <div>
                    <label className="mb-1 block text-xs font-semibold text-text-primary">
                        Alasan / Catatan
                    </label>
                    <input
                        value={form.data.note}
                        onChange={(e) => form.setData('note', e.target.value)}
                        placeholder="Contoh: Barang baru datang / cek fisik gudang"
                        className="w-full rounded-xl border border-border-subtle px-3.5 py-2 text-xs outline-none focus:border-navy"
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
                        className="rounded-xl bg-navy px-4 py-2 text-xs font-bold text-white hover:bg-navy-hover"
                    >
                        Simpan
                    </button>
                </div>
            </form>
        </div>
    );
}

function CreateSkuModal({
    componentOptions,
    onClose,
}: {
    componentOptions: Array<{
        id: number;
        sku: string;
        name: string;
        stock_on_hand: number;
    }>;
    onClose: () => void;
}) {
    const form = useForm<{
        sku: string;
        name: string;
        category_name: string;
        price: number;
        stock_on_hand: number;
        safety_buffer: number;
        is_bundle: boolean;
        bundle_items: Array<{ component_sku_id: number; qty: number }>;
    }>({
        sku: '',
        name: '',
        category_name: '',
        price: 0,
        stock_on_hand: 0,
        safety_buffer: 2,
        is_bundle: false,
        bundle_items: [],
    });

    const addComponent = () => {
        if (componentOptions.length === 0) return;
        form.setData('bundle_items', [
            ...form.data.bundle_items,
            { component_sku_id: componentOptions[0].id, qty: 1 },
        ]);
    };

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        form.post('/inventory/skus', {
            onSuccess: () => onClose(),
        });
    };

    return (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/50 p-4">
            <form
                onSubmit={submit}
                className="max-h-[90vh] w-full max-w-lg space-y-4 overflow-y-auto rounded-2xl border border-border-subtle bg-surface p-6 shadow-xl"
            >
                <h2 className="text-base font-bold text-text-primary">
                    Tambah Produk atau Paket Baru
                </h2>

                <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                    <div>
                        <label className="mb-1 block text-xs font-semibold text-text-primary">
                            Kode Produk (SKU)
                        </label>
                        <input
                            required
                            value={form.data.sku}
                            onChange={(e) =>
                                form.setData('sku', e.target.value)
                            }
                            placeholder="JUNSO-PAKET-1"
                            className="w-full rounded-xl border border-border-subtle px-3.5 py-2 text-xs outline-none focus:border-navy"
                        />
                    </div>
                    <div>
                        <label className="mb-1 block text-xs font-semibold text-text-primary">
                            Harga Jual (Rp)
                        </label>
                        <input
                            type="number"
                            required
                            min={0}
                            value={form.data.price}
                            onChange={(e) =>
                                form.setData('price', Number(e.target.value))
                            }
                            className="w-full rounded-xl border border-border-subtle px-3.5 py-2 text-xs outline-none focus:border-navy"
                        />
                    </div>
                </div>

                <div>
                    <label className="mb-1 block text-xs font-semibold text-text-primary">
                        Nama Produk
                    </label>
                    <input
                        required
                        value={form.data.name}
                        onChange={(e) => form.setData('name', e.target.value)}
                        placeholder="Contoh: Paket Glowing Pagi & Malam"
                        className="w-full rounded-xl border border-border-subtle px-3.5 py-2 text-xs outline-none focus:border-navy"
                    />
                </div>

                <label className="flex items-center gap-2 rounded-xl border border-border-subtle bg-surface-muted/50 px-3 py-2 text-xs">
                    <input
                        type="checkbox"
                        checked={form.data.is_bundle}
                        onChange={(e) =>
                            form.setData('is_bundle', e.target.checked)
                        }
                        className="accent-navy"
                    />
                    Ini adalah paket gabungan (stok otomatis dihitung dari
                    produk isiannya)
                </label>

                <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                    {!form.data.is_bundle && (
                        <div>
                            <label className="mb-1 block text-xs font-semibold text-text-primary">
                                Stok Awal di Gudang
                            </label>
                            <input
                                type="number"
                                min={0}
                                value={form.data.stock_on_hand}
                                onChange={(e) =>
                                    form.setData(
                                        'stock_on_hand',
                                        Number(e.target.value),
                                    )
                                }
                                className="w-full rounded-xl border border-border-subtle px-3.5 py-2 text-xs outline-none focus:border-navy"
                            />
                        </div>
                    )}
                    <div>
                        <label className="mb-1 block text-xs font-semibold text-text-primary">
                            Stok Cadangan Aman
                        </label>
                        <input
                            type="number"
                            min={0}
                            value={form.data.safety_buffer}
                            onChange={(e) =>
                                form.setData(
                                    'safety_buffer',
                                    Number(e.target.value),
                                )
                            }
                            className="w-full rounded-xl border border-border-subtle px-3.5 py-2 text-xs outline-none focus:border-navy"
                        />
                    </div>
                </div>

                {form.data.is_bundle && (
                    <div className="space-y-2 rounded-xl border border-border-subtle bg-surface-muted/40 p-3">
                        <div className="flex items-center justify-between">
                            <span className="text-xs font-bold text-text-primary">
                                Produk Isi Paket
                            </span>
                            <button
                                type="button"
                                onClick={addComponent}
                                className="text-xs font-bold text-navy hover:underline"
                            >
                                + Tambah Isi Paket
                            </button>
                        </div>
                        {form.data.bundle_items.map((item, idx) => (
                            <div key={idx} className="flex gap-2">
                                <select
                                    value={item.component_sku_id}
                                    onChange={(e) => {
                                        const next = [...form.data.bundle_items];
                                        next[idx] = {
                                            ...next[idx],
                                            component_sku_id: Number(
                                                e.target.value,
                                            ),
                                        };
                                        form.setData('bundle_items', next);
                                    }}
                                    className="flex-1 rounded-lg border border-border-subtle bg-surface px-2.5 py-1.5 text-xs"
                                >
                                    {componentOptions.map((opt) => (
                                        <option key={opt.id} value={opt.id}>
                                            {opt.sku} — {opt.name}
                                        </option>
                                    ))}
                                </select>
                                <input
                                    type="number"
                                    min={1}
                                    value={item.qty}
                                    onChange={(e) => {
                                        const next = [...form.data.bundle_items];
                                        next[idx] = {
                                            ...next[idx],
                                            qty: Number(e.target.value),
                                        };
                                        form.setData('bundle_items', next);
                                    }}
                                    className="w-16 rounded-lg border border-border-subtle bg-surface px-2 py-1.5 text-xs"
                                />
                            </div>
                        ))}
                    </div>
                )}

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
                        className="rounded-xl bg-navy px-4 py-2 text-xs font-bold text-white hover:bg-navy-hover"
                    >
                        Simpan Produk
                    </button>
                </div>
            </form>
        </div>
    );
}
