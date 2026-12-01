import { Head, router, useForm, usePage } from '@inertiajs/react';
import { Plus, RefreshCw, Search } from 'lucide-react';
import { useState } from 'react';
import { SectionCard } from '@/components/ui';
import {
    channelBadgeClass,
    formatDateTime,
    formatRupiah,
} from '@/lib/format';
import type { SharedProps } from '@/types';

type SkuRow = {
    id: number;
    sku: string;
    name: string;
    category_name: string | null;
    price: number;
    stock_on_hand: number;
    effective_stock: number;
    available_stock: number;
    safety_buffer: number;
    is_bundle: boolean;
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
    componentOptions: Array<{
        id: number;
        sku: string;
        name: string;
        stock_on_hand: number;
    }>;
    movements: MovementRow[];
    filters: { search: string; filter: string };
};

export default function InventoryIndex() {
    const { skus, componentOptions, movements, filters } =
        usePage<InventoryProps>().props;
    const [search, setSearch] = useState(filters.search);
    const [showCreate, setShowCreate] = useState(false);
    const [adjusting, setAdjusting] = useState<SkuRow | null>(null);

    const applyFilter = (nextFilter: string, nextSearch = search) => {
        router.get(
            '/inventory',
            { filter: nextFilter, search: nextSearch },
            { preserveState: true, replace: true },
        );
    };

    return (
        <>
            <Head title="Inventori & Master SKU" />

            <div className="space-y-6">
                <div className="flex flex-wrap items-end justify-between gap-4">
                    <div>
                        <p className="text-[11px] font-medium tracking-[0.2em] text-text-muted uppercase">
                            Stok Pusat & Bundling
                        </p>
                        <h1 className="font-display text-3xl font-medium text-navy">
                            Master SKU & Ledger Stok
                        </h1>
                    </div>

                    <button
                        type="button"
                        onClick={() => setShowCreate(true)}
                        className="inline-flex items-center gap-2 bg-navy px-4 py-2.5 text-[11px] font-medium tracking-[0.14em] text-white uppercase hover:bg-navy-hover"
                    >
                        <Plus className="h-3.5 w-3.5" />
                        Tambah SKU / Bundle
                    </button>
                </div>

                {/* Filter & Search Bar */}
                <div className="flex flex-wrap items-center justify-between gap-3 border border-border-subtle bg-surface p-3">
                    <div className="flex flex-wrap gap-1.5">
                        {[
                            { key: 'all', label: 'Semua SKU' },
                            { key: 'low_stock', label: 'Stok Menipis' },
                            { key: 'bundle', label: 'Bundle / Paket' },
                        ].map((tab) => (
                            <button
                                key={tab.key}
                                type="button"
                                onClick={() => applyFilter(tab.key)}
                                className={`border px-3 py-1.5 text-xs font-medium transition-colors ${
                                    filters.filter === tab.key
                                        ? 'border-navy bg-navy text-white'
                                        : 'border-border-subtle text-text-muted hover:border-navy'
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
                        className="flex gap-2"
                    >
                        <div className="relative">
                            <Search className="absolute top-2.5 left-2.5 h-3.5 w-3.5 text-text-muted" />
                            <input
                                value={search}
                                onChange={(e) => setSearch(e.target.value)}
                                placeholder="Cari SKU / nama..."
                                className="border border-border-subtle py-1.5 pr-3 pl-8 text-xs outline-none focus:border-navy"
                            />
                        </div>
                        <button
                            type="submit"
                            className="border border-navy px-3 py-1.5 text-xs font-medium text-navy uppercase hover:bg-navy hover:text-white"
                        >
                            Cari
                        </button>
                    </form>
                </div>

                {/* SKU Table */}
                <div className="overflow-x-auto border border-border-subtle bg-surface">
                    <table className="w-full text-left text-xs">
                        <thead className="border-b border-border-subtle bg-surface-muted text-[10px] tracking-[0.12em] text-text-muted uppercase">
                            <tr>
                                <th className="px-4 py-3">SKU & Produk</th>
                                <th className="px-4 py-3 text-right">Harga</th>
                                <th className="px-4 py-3 text-right">
                                    Fisik / Efektif
                                </th>
                                <th className="px-4 py-3 text-right">
                                    Buffer & Jual
                                </th>
                                <th className="px-4 py-3">Listing Kanal</th>
                                <th className="px-4 py-3 text-right">Aksi</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-border-subtle">
                            {skus.length === 0 ? (
                                <tr>
                                    <td
                                        colSpan={6}
                                        className="px-4 py-10 text-center text-text-muted"
                                    >
                                        Belum ada Master SKU. Klik “Tarik Produk”
                                        di menu Kanal Jualan atau buat manual.
                                    </td>
                                </tr>
                            ) : (
                                skus.map((sku) => (
                                    <tr
                                        key={sku.id}
                                        className="hover:bg-surface-muted/50"
                                    >
                                        <td className="px-4 py-3">
                                            <div className="flex items-center gap-2">
                                                <span className="font-mono font-semibold text-navy">
                                                    {sku.sku}
                                                </span>
                                                {sku.is_bundle && (
                                                    <span className="border border-indigo-200 bg-indigo-50 px-1.5 py-0.5 text-[9px] font-semibold text-indigo-800 uppercase">
                                                        Bundle
                                                    </span>
                                                )}
                                            </div>
                                            <p className="mt-0.5 font-medium text-text-primary">
                                                {sku.name}
                                            </p>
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
                                        <td className="px-4 py-3 text-right font-medium">
                                            {formatRupiah(sku.price)}
                                        </td>
                                        <td className="px-4 py-3 text-right">
                                            <span
                                                className={`text-sm font-semibold ${
                                                    sku.is_low
                                                        ? 'text-danger'
                                                        : 'text-navy'
                                                }`}
                                            >
                                                {sku.effective_stock}
                                            </span>
                                            {sku.is_bundle && (
                                                <span className="block text-[10px] text-text-muted">
                                                    Auto-BOM
                                                </span>
                                            )}
                                        </td>
                                        <td className="px-4 py-3 text-right">
                                            <span className="font-semibold text-emerald-700">
                                                Jual: {sku.available_stock}
                                            </span>
                                            <span className="block text-[10px] text-text-muted">
                                                Buffer: {sku.safety_buffer}
                                            </span>
                                        </td>
                                        <td className="px-4 py-3">
                                            <div className="flex flex-wrap gap-1">
                                                {sku.listings.length === 0 ? (
                                                    <span className="text-text-muted">
                                                        Belum terhubung
                                                    </span>
                                                ) : (
                                                    sku.listings.map((l) => (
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
                                                            title="Klik untuk toggle sync stok"
                                                            className={`border px-2 py-0.5 text-[10px] ${
                                                                l.sync_stock
                                                                    ? channelBadgeClass(
                                                                          l.channel_code,
                                                                      )
                                                                    : 'border-border-subtle bg-surface-muted text-text-muted line-through'
                                                            }`}
                                                        >
                                                            {l.channel_name} (
                                                            {l.last_synced_stock ??
                                                                '-'}
                                                            )
                                                        </button>
                                                    ))
                                                )}
                                            </div>
                                        </td>
                                        <td className="px-4 py-3 text-right">
                                            <div className="inline-flex gap-1.5">
                                                {!sku.is_bundle && (
                                                    <button
                                                        type="button"
                                                        onClick={() =>
                                                            setAdjusting(sku)
                                                        }
                                                        className="border border-border-subtle px-2.5 py-1 text-[11px] font-medium hover:border-navy"
                                                    >
                                                        +/- Stok
                                                    </button>
                                                )}
                                                <button
                                                    type="button"
                                                    onClick={() =>
                                                        router.post(
                                                            `/inventory/skus/${sku.id}/push`,
                                                        )
                                                    }
                                                    className="inline-flex items-center gap-1 border border-navy px-2.5 py-1 text-[11px] font-medium text-navy hover:bg-navy hover:text-white"
                                                >
                                                    <RefreshCw className="h-3 w-3" />
                                                    Push
                                                </button>
                                            </div>
                                        </td>
                                    </tr>
                                ))
                            )}
                        </tbody>
                    </table>
                </div>

                <SectionCard
                    title="Riwayat Mutasi Stok (Ledger)"
                    subtitle="15 perubahan stok terbaru dari adjustment, sinkronisasi awal, atau pemotongan order"
                >
                    <div className="overflow-x-auto">
                        <table className="w-full text-left text-xs">
                            <thead className="border-b border-border-subtle text-[10px] tracking-[0.1em] text-text-muted uppercase">
                                <tr>
                                    <th className="py-2 pr-3">Waktu</th>
                                    <th className="py-2 pr-3">SKU</th>
                                    <th className="py-2 pr-3 text-right">
                                        Delta
                                    </th>
                                    <th className="py-2 pr-3 text-right">
                                        Stok Akhir
                                    </th>
                                    <th className="py-2 pr-3">Sumber</th>
                                    <th className="py-2">Catatan</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-border-subtle">
                                {movements.map((m) => (
                                    <tr key={m.id}>
                                        <td className="py-2 pr-3 text-text-muted">
                                            {formatDateTime(m.created_at)}
                                        </td>
                                        <td className="py-2 pr-3 font-mono font-medium text-navy">
                                            {m.sku}
                                        </td>
                                        <td
                                            className={`py-2 pr-3 text-right font-semibold ${
                                                m.delta >= 0
                                                    ? 'text-emerald-700'
                                                    : 'text-danger'
                                            }`}
                                        >
                                            {m.delta > 0
                                                ? `+${m.delta}`
                                                : m.delta}
                                        </td>
                                        <td className="py-2 pr-3 text-right font-medium">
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
                </SectionCard>

                {showCreate && (
                    <CreateSkuModal
                        componentOptions={componentOptions}
                        onClose={() => setShowCreate(false)}
                    />
                )}

                {adjusting && (
                    <AdjustStockModal
                        sku={adjusting}
                        onClose={() => setAdjusting(null)}
                    />
                )}
            </div>
        </>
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
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4">
            <form
                onSubmit={submit}
                className="w-full max-w-sm space-y-4 border border-border-subtle bg-surface p-6"
            >
                <h2 className="font-display text-2xl font-medium text-navy">
                    Sesuaikan Stok {sku.sku}
                </h2>
                <p className="text-xs text-text-muted">
                    Stok saat ini: <strong>{sku.stock_on_hand}</strong>.
                    Masukkan angka positif (+10) atau negatif (-2).
                </p>
                <div>
                    <label className="mb-1 block text-[11px] font-medium uppercase">
                        Perubahan (Delta)
                    </label>
                    <input
                        type="number"
                        required
                        value={form.data.delta}
                        onChange={(e) =>
                            form.setData('delta', Number(e.target.value))
                        }
                        className="w-full border border-border-subtle px-3 py-2 text-sm outline-none focus:border-navy"
                    />
                </div>
                <div>
                    <label className="mb-1 block text-[11px] font-medium uppercase">
                        Catatan
                    </label>
                    <input
                        value={form.data.note}
                        onChange={(e) => form.setData('note', e.target.value)}
                        placeholder="Restock gudang / stock opname"
                        className="w-full border border-border-subtle px-3 py-2 text-sm outline-none focus:border-navy"
                    />
                </div>
                <div className="flex justify-end gap-2">
                    <button
                        type="button"
                        onClick={onClose}
                        className="border border-border-subtle px-4 py-2 text-xs uppercase"
                    >
                        Batal
                    </button>
                    <button
                        type="submit"
                        disabled={form.processing}
                        className="bg-navy px-4 py-2 text-xs font-medium text-white uppercase hover:bg-navy-hover"
                    >
                        Simpan & Sync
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
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4">
            <form
                onSubmit={submit}
                className="w-full max-w-lg space-y-4 border border-border-subtle bg-surface p-6"
            >
                <h2 className="font-display text-2xl font-medium text-navy">
                    Tambah Master SKU
                </h2>

                <div className="grid grid-cols-2 gap-3">
                    <div>
                        <label className="mb-1 block text-[11px] font-medium uppercase">
                            Kode SKU
                        </label>
                        <input
                            required
                            value={form.data.sku}
                            onChange={(e) =>
                                form.setData('sku', e.target.value)
                            }
                            placeholder="JUNSO-BUNDLE-1"
                            className="w-full border border-border-subtle px-3 py-2 text-sm outline-none focus:border-navy"
                        />
                    </div>
                    <div>
                        <label className="mb-1 block text-[11px] font-medium uppercase">
                            Harga (Rp)
                        </label>
                        <input
                            type="number"
                            required
                            min={0}
                            value={form.data.price}
                            onChange={(e) =>
                                form.setData('price', Number(e.target.value))
                            }
                            className="w-full border border-border-subtle px-3 py-2 text-sm outline-none focus:border-navy"
                        />
                    </div>
                </div>

                <div>
                    <label className="mb-1 block text-[11px] font-medium uppercase">
                        Nama Produk
                    </label>
                    <input
                        required
                        value={form.data.name}
                        onChange={(e) => form.setData('name', e.target.value)}
                        className="w-full border border-border-subtle px-3 py-2 text-sm outline-none focus:border-navy"
                    />
                </div>

                <label className="flex items-center gap-2 text-xs">
                    <input
                        type="checkbox"
                        checked={form.data.is_bundle}
                        onChange={(e) =>
                            form.setData('is_bundle', e.target.checked)
                        }
                        className="accent-navy"
                    />
                    Ini adalah SKU Bundle (stok dihitung otomatis dari komponen)
                </label>

                <div className="grid grid-cols-2 gap-3">
                    {!form.data.is_bundle && (
                        <div>
                            <label className="mb-1 block text-[11px] font-medium uppercase">
                                Stok Awal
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
                                className="w-full border border-border-subtle px-3 py-2 text-sm outline-none focus:border-navy"
                            />
                        </div>
                    )}
                    <div>
                        <label className="mb-1 block text-[11px] font-medium uppercase">
                            Safety Buffer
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
                            className="w-full border border-border-subtle px-3 py-2 text-sm outline-none focus:border-navy"
                        />
                    </div>
                </div>

                {form.data.is_bundle && (
                    <div className="space-y-2 border border-border-subtle p-3">
                        <div className="flex items-center justify-between">
                            <span className="text-[11px] font-medium uppercase">
                                Komponen Bundle
                            </span>
                            <button
                                type="button"
                                onClick={addComponent}
                                className="text-xs font-medium text-navy hover:underline"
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
                                    className="flex-1 border border-border-subtle px-2 py-1.5 text-xs"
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
                                    className="w-16 border border-border-subtle px-2 py-1.5 text-xs"
                                />
                            </div>
                        ))}
                    </div>
                )}

                <div className="flex justify-end gap-2">
                    <button
                        type="button"
                        onClick={onClose}
                        className="border border-border-subtle px-4 py-2 text-xs uppercase"
                    >
                        Batal
                    </button>
                    <button
                        type="submit"
                        disabled={form.processing}
                        className="bg-navy px-4 py-2 text-xs font-medium text-white uppercase hover:bg-navy-hover"
                    >
                        Simpan
                    </button>
                </div>
            </form>
        </div>
    );
}
