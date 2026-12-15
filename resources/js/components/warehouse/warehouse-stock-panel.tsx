import { useForm } from "@inertiajs/react";
import {
    ArrowRightLeft,
    ClipboardPen,
    Plus,
    Store,
    Tent,
    X,
} from "lucide-react";
import { useMemo, useState } from "react";
import { SectionCard } from "@/components/ui";
import { formatDateTime, formatRupiah } from "@/lib/format";

export type WarehouseInfo = {
    id: number;
    code: string;
    name: string;
    description: string | null;
    is_primary: boolean;
    total_qty: number;
    total_value: number | null;
};

export type WarehouseStockRow = {
    id: number;
    sku: string;
    accurate_code: string | null;
    name: string;
    unit: string;
    cost_price: number | null;
    qty: Record<string, number>;
    total_qty: number;
};

export type WarehouseMovement = {
    id: number;
    sku: string | null;
    name: string;
    warehouse: string;
    source: string;
    delta: number;
    stock_after: number;
    note: string | null;
    created_at: string | null;
};

export type WarehouseStockData = {
    warehouses: WarehouseInfo[];
    rows: WarehouseStockRow[];
    total_qty: number;
    total_value: number | null;
    movements: WarehouseMovement[];
};

const qtyFmt = (n: number) => n.toLocaleString("id-ID");

function WarehouseIcon({ code }: { code: string }) {
    const Icon = code === "event" ? Tent : Store;

    return <Icon className="h-4 w-4" />;
}

export function WarehouseStockPanel({
    data,
    canManage,
    canInput,
}: {
    data: WarehouseStockData;
    canManage: boolean;
    /** Input stok gudang hanya untuk Owner. */
    canInput: boolean;
}) {
    const [mode, setMode] = useState<"transfer" | "input" | null>(null);
    const [search, setSearch] = useState("");
    const showCost = data.total_value !== null;

    const rows = useMemo(() => {
        const q = search.trim().toLowerCase();
        if (q === "") {
            return data.rows;
        }

        return data.rows.filter(
            (r) =>
                r.name.toLowerCase().includes(q) ||
                r.sku.toLowerCase().includes(q) ||
                (r.accurate_code ?? "").toLowerCase().includes(q),
        );
    }, [data.rows, search]);

    return (
        <div className="space-y-3.5">
            <div className="grid gap-3 sm:grid-cols-2">
                {data.warehouses.map((w) => (
                    <div
                        key={w.id}
                        className="rounded-2xl border border-border-subtle bg-surface p-4 shadow-xs"
                    >
                        <div className="flex items-center gap-2 text-navy">
                            <WarehouseIcon code={w.code} />
                            <p className="text-sm font-semibold">{w.name}</p>
                        </div>
                        <p className="mt-2 text-2xl font-bold tabular-nums text-text-primary">
                            {qtyFmt(w.total_qty)}{" "}
                            <span className="text-sm font-medium text-text-muted">
                                pcs
                            </span>
                        </p>
                        {w.total_value !== null && (
                            <p className="text-xs tabular-nums text-text-muted">
                                Nilai {formatRupiah(w.total_value)}
                            </p>
                        )}
                        {w.description && (
                            <p className="mt-1.5 text-[11px] leading-relaxed text-text-muted">
                                {w.description}
                            </p>
                        )}
                    </div>
                ))}
            </div>

            <SectionCard
                title="Kuantitas Barang per Gudang"
                subtitle="Format sama dengan laporan Accurate. Penjualan marketplace memotong Toko Online, penjualan dan checkout acara memotong Acara Event."
                action={
                    canManage || canInput ? (
                        <div className="flex flex-wrap gap-2">
                            {canInput && (
                                <button
                                    type="button"
                                    onClick={() => setMode("input")}
                                    className="inline-flex h-9 items-center gap-1.5 rounded-lg border border-border-subtle bg-surface px-3 text-[13px] font-medium text-text-primary shadow-xs hover:bg-surface-muted"
                                >
                                    <ClipboardPen className="h-3.5 w-3.5" />
                                    Input stok gudang
                                </button>
                            )}
                            {canManage && (
                                <button
                                    type="button"
                                    onClick={() => setMode("transfer")}
                                    className="inline-flex h-9 items-center gap-1.5 rounded-lg bg-navy px-3 text-[13px] font-medium text-white hover:bg-navy-hover"
                                >
                                    <ArrowRightLeft className="h-3.5 w-3.5" />
                                    Pindah stok
                                </button>
                            )}
                        </div>
                    ) : undefined
                }
            >
                <input
                    type="search"
                    value={search}
                    onChange={(e) => setSearch(e.target.value)}
                    placeholder="Cari nama barang atau kode"
                    className="mb-3 h-9 w-full max-w-xs rounded-lg border border-border-subtle px-3 text-xs outline-none focus:border-navy"
                />
                <div className="overflow-x-auto rounded-xl border border-border-subtle">
                    <table className="w-full min-w-[640px] text-xs">
                        <thead className="bg-surface-muted text-text-muted">
                            <tr>
                                <th
                                    rowSpan={2}
                                    className="px-3 py-2 text-left font-semibold"
                                >
                                    Nama Barang
                                </th>
                                {data.warehouses.map((w) => (
                                    <th
                                        key={w.id}
                                        colSpan={showCost ? 2 : 1}
                                        className="border-l border-border-subtle px-3 py-2 text-center font-semibold text-text-primary"
                                    >
                                        {w.name}
                                    </th>
                                ))}
                                <th
                                    colSpan={showCost ? 2 : 1}
                                    className="border-l border-border-subtle px-3 py-2 text-center font-semibold text-text-primary"
                                >
                                    Total
                                </th>
                            </tr>
                            <tr className="border-t border-border-subtle">
                                {[...data.warehouses, null].map((w, i) => (
                                    <SubHeads
                                        key={w?.id ?? `total-${i}`}
                                        showCost={showCost}
                                    />
                                ))}
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-border-subtle">
                            {rows.map((r) => (
                                <tr
                                    key={r.id}
                                    className="hover:bg-surface-muted/60"
                                >
                                    <td className="px-3 py-2">
                                        <p className="font-medium text-text-primary">
                                            {r.name}
                                        </p>
                                        <p className="text-[11px] text-text-muted">
                                            {r.accurate_code ?? r.sku}
                                        </p>
                                    </td>
                                    {data.warehouses.map((w) => (
                                        <Cells
                                            key={w.id}
                                            qty={r.qty[w.code] ?? 0}
                                            cost={r.cost_price}
                                            showCost={showCost}
                                        />
                                    ))}
                                    <Cells
                                        qty={r.total_qty}
                                        cost={r.cost_price}
                                        showCost={showCost}
                                        strong
                                    />
                                </tr>
                            ))}
                            {rows.length === 0 && (
                                <tr>
                                    <td
                                        colSpan={99}
                                        className="px-3 py-6 text-center text-text-muted"
                                    >
                                        Barang tidak ditemukan.
                                    </td>
                                </tr>
                            )}
                        </tbody>
                        <tfoot className="bg-surface-muted font-semibold text-text-primary">
                            <tr>
                                <td className="px-3 py-2">Total Nama Barang</td>
                                {data.warehouses.map((w) => (
                                    <TotalCells
                                        key={w.id}
                                        qty={w.total_qty}
                                        value={w.total_value}
                                        showCost={showCost}
                                    />
                                ))}
                                <TotalCells
                                    qty={data.total_qty}
                                    value={data.total_value}
                                    showCost={showCost}
                                />
                            </tr>
                        </tfoot>
                    </table>
                </div>
                {showCost && (
                    <p className="mt-2 text-[11px] text-text-muted">
                        Total Biaya dihitung dari kuantitas dikali HPP barang
                        yang tersimpan di CRM.
                    </p>
                )}
            </SectionCard>

            <SectionCard
                title="Riwayat pindah dan input stok"
                subtitle="20 catatan terakhir"
            >
                {data.movements.length === 0 ? (
                    <p className="text-xs text-text-muted">
                        Belum ada perpindahan atau input stok gudang.
                    </p>
                ) : (
                    <ul className="divide-y divide-border-subtle text-xs">
                        {data.movements.map((m) => (
                            <li
                                key={m.id}
                                className="flex flex-wrap items-start justify-between gap-2 py-2"
                            >
                                <div className="min-w-0">
                                    <p className="font-medium text-text-primary">
                                        {m.name}{" "}
                                        <span className="text-text-muted">
                                            · {m.warehouse}
                                        </span>
                                    </p>
                                    <p className="text-[11px] text-text-muted">
                                        {m.note}
                                    </p>
                                </div>
                                <div className="text-right tabular-nums">
                                    <p
                                        className={
                                            m.delta < 0
                                                ? "font-semibold text-rose-700"
                                                : "font-semibold text-emerald-700"
                                        }
                                    >
                                        {m.delta > 0 ? "+" : ""}
                                        {qtyFmt(m.delta)}
                                    </p>
                                    <p className="text-[11px] text-text-muted">
                                        Sisa {qtyFmt(m.stock_after)} ·{" "}
                                        {formatDateTime(m.created_at)}
                                    </p>
                                </div>
                            </li>
                        ))}
                    </ul>
                )}
            </SectionCard>

            {mode === "transfer" && (
                <TransferModal data={data} onClose={() => setMode(null)} />
            )}
            {mode === "input" && canInput && (
                <InputModal data={data} onClose={() => setMode(null)} />
            )}
        </div>
    );
}

function SubHeads({ showCost }: { showCost: boolean }) {
    return (
        <>
            <th className="border-l border-border-subtle px-3 py-1.5 text-right font-medium">
                Kuantitas
            </th>
            {showCost && (
                <th className="px-3 py-1.5 text-right font-medium">
                    Total Biaya
                </th>
            )}
        </>
    );
}

function Cells({
    qty,
    cost,
    showCost,
    strong = false,
}: {
    qty: number;
    cost: number | null;
    showCost: boolean;
    strong?: boolean;
}) {
    const tone = qty === 0 ? "text-text-muted" : "text-text-primary";

    return (
        <>
            <td
                className={`border-l border-border-subtle px-3 py-2 text-right tabular-nums ${tone} ${strong ? "font-semibold" : ""}`}
            >
                {qtyFmt(qty)}
            </td>
            {showCost && (
                <td className={`px-3 py-2 text-right tabular-nums ${tone}`}>
                    {formatRupiah(qty * (cost ?? 0))}
                </td>
            )}
        </>
    );
}

function TotalCells({
    qty,
    value,
    showCost,
}: {
    qty: number;
    value: number | null;
    showCost: boolean;
}) {
    return (
        <>
            <td className="border-l border-border-subtle px-3 py-2 text-right tabular-nums">
                {qtyFmt(qty)}
            </td>
            {showCost && (
                <td className="px-3 py-2 text-right tabular-nums">
                    {formatRupiah(value ?? 0)}
                </td>
            )}
        </>
    );
}

function ModalShell({
    title,
    onClose,
    onSubmit,
    children,
}: {
    title: string;
    onClose: () => void;
    onSubmit: (e: React.FormEvent) => void;
    children: React.ReactNode;
}) {
    return (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/50 p-4">
            <form
                onSubmit={onSubmit}
                className="max-h-[90dvh] w-full max-w-2xl space-y-4 overflow-y-auto rounded-2xl border border-border-subtle bg-surface p-5 shadow-xl sm:p-6"
            >
                <div className="flex items-center justify-between border-b border-border-subtle pb-3">
                    <h2 className="text-base font-semibold text-text-primary">
                        {title}
                    </h2>
                    <button
                        type="button"
                        onClick={onClose}
                        aria-label="Tutup"
                        className="rounded-lg p-1 text-text-muted hover:bg-surface-muted"
                    >
                        <X className="h-4 w-4" />
                    </button>
                </div>
                {children}
            </form>
        </div>
    );
}

function ErrorLine({ errors }: { errors: Record<string, string> }) {
    const first = Object.values(errors)[0];

    return first ? (
        <p className="rounded-lg bg-rose-50 px-3 py-2 text-xs font-medium text-rose-700">
            {first}
        </p>
    ) : null;
}

const fieldClass =
    "h-9 w-full rounded-lg border border-border-subtle bg-surface px-2.5 text-xs outline-none focus:border-navy";

function TransferModal({
    data,
    onClose,
}: {
    data: WarehouseStockData;
    onClose: () => void;
}) {
    const primary =
        data.warehouses.find((w) => w.is_primary) ?? data.warehouses[0];
    const other = data.warehouses.find((w) => w.id !== primary?.id) ?? primary;
    const firstSku = data.rows[0]?.id ?? 0;

    const form = useForm({
        from_warehouse_id: primary?.id ?? 0,
        to_warehouse_id: other?.id ?? 0,
        note: "",
        items: [{ master_sku_id: firstSku, qty: 1 }],
    });

    const from = data.warehouses.find(
        (w) => w.id === form.data.from_warehouse_id,
    );
    const rowById = new Map(data.rows.map((r) => [r.id, r]));
    const available = (skuId: number) =>
        from ? (rowById.get(skuId)?.qty[from.code] ?? 0) : 0;

    const setItem = (
        idx: number,
        patch: Partial<{ master_sku_id: number; qty: number }>,
    ) =>
        form.setData(
            "items",
            form.data.items.map((it, i) =>
                i === idx ? { ...it, ...patch } : it,
            ),
        );

    const swap = () =>
        form.setData((d) => ({
            ...d,
            from_warehouse_id: d.to_warehouse_id,
            to_warehouse_id: d.from_warehouse_id,
        }));

    const over = form.data.items.some(
        (it) => it.qty > available(it.master_sku_id),
    );

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        form.post("/warehouse/stock/transfer", {
            preserveScroll: true,
            onSuccess: () => onClose(),
        });
    };

    return (
        <ModalShell
            title="Pindah stok antar gudang"
            onClose={onClose}
            onSubmit={submit}
        >
            <div className="grid grid-cols-[1fr_auto_1fr] items-end gap-2">
                <label className="text-xs font-semibold text-text-primary">
                    Dari
                    <select
                        value={form.data.from_warehouse_id}
                        onChange={(e) =>
                            form.setData(
                                "from_warehouse_id",
                                Number(e.target.value),
                            )
                        }
                        className={`mt-1 ${fieldClass}`}
                    >
                        {data.warehouses.map((w) => (
                            <option key={w.id} value={w.id}>
                                {w.name}
                            </option>
                        ))}
                    </select>
                </label>
                <button
                    type="button"
                    onClick={swap}
                    aria-label="Tukar arah"
                    className="mb-0.5 rounded-lg border border-border-subtle p-2 text-text-muted hover:bg-surface-muted"
                >
                    <ArrowRightLeft className="h-3.5 w-3.5" />
                </button>
                <label className="text-xs font-semibold text-text-primary">
                    Ke
                    <select
                        value={form.data.to_warehouse_id}
                        onChange={(e) =>
                            form.setData(
                                "to_warehouse_id",
                                Number(e.target.value),
                            )
                        }
                        className={`mt-1 ${fieldClass}`}
                    >
                        {data.warehouses.map((w) => (
                            <option key={w.id} value={w.id}>
                                {w.name}
                            </option>
                        ))}
                    </select>
                </label>
            </div>

            <div className="space-y-2">
                {form.data.items.map((it, idx) => {
                    const have = available(it.master_sku_id);

                    return (
                        <div key={idx} className="flex items-start gap-2">
                            <div className="min-w-0 flex-1">
                                <select
                                    value={it.master_sku_id}
                                    onChange={(e) =>
                                        setItem(idx, {
                                            master_sku_id: Number(
                                                e.target.value,
                                            ),
                                        })
                                    }
                                    className={fieldClass}
                                >
                                    {data.rows.map((r) => (
                                        <option key={r.id} value={r.id}>
                                            {r.name} · ada{" "}
                                            {from ? (r.qty[from.code] ?? 0) : 0}
                                        </option>
                                    ))}
                                </select>
                                {it.qty > have && (
                                    <p className="mt-1 text-[11px] text-rose-700">
                                        Stok di {from?.name} hanya{" "}
                                        {qtyFmt(have)}.
                                    </p>
                                )}
                            </div>
                            <input
                                type="number"
                                min={1}
                                value={it.qty}
                                onChange={(e) =>
                                    setItem(idx, {
                                        qty: Math.max(
                                            1,
                                            Number(e.target.value) || 1,
                                        ),
                                    })
                                }
                                aria-label="Jumlah"
                                className="h-9 w-24 shrink-0 rounded-lg border border-border-subtle bg-surface px-2.5 text-xs tabular-nums outline-none focus:border-navy"
                            />
                            <button
                                type="button"
                                disabled={form.data.items.length === 1}
                                onClick={() =>
                                    form.setData(
                                        "items",
                                        form.data.items.filter(
                                            (_, i) => i !== idx,
                                        ),
                                    )
                                }
                                aria-label="Hapus baris"
                                className="rounded-lg p-2 text-text-muted hover:bg-surface-muted disabled:opacity-30"
                            >
                                <X className="h-3.5 w-3.5" />
                            </button>
                        </div>
                    );
                })}
                <button
                    type="button"
                    onClick={() =>
                        form.setData("items", [
                            ...form.data.items,
                            { master_sku_id: firstSku, qty: 1 },
                        ])
                    }
                    className="inline-flex items-center gap-1 text-xs font-semibold text-navy"
                >
                    <Plus className="h-3.5 w-3.5" />
                    Tambah barang
                </button>
            </div>

            <label className="block text-xs font-semibold text-text-primary">
                Catatan
                <input
                    value={form.data.note}
                    onChange={(e) => form.setData("note", e.target.value)}
                    placeholder="Contoh: bawa ke bazar Jakarta Fair"
                    maxLength={200}
                    className={`mt-1 ${fieldClass}`}
                />
            </label>

            <ErrorLine errors={form.errors} />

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
                    disabled={
                        form.processing ||
                        over ||
                        form.data.from_warehouse_id ===
                            form.data.to_warehouse_id
                    }
                    className="rounded-xl bg-navy px-4 py-2 text-xs font-semibold text-white hover:bg-navy-hover disabled:opacity-60"
                >
                    {form.processing ? "Memindah..." : "Pindahkan"}
                </button>
            </div>
        </ModalShell>
    );
}

function InputModal({
    data,
    onClose,
}: {
    data: WarehouseStockData;
    onClose: () => void;
}) {
    const [warehouseId, setWarehouseId] = useState(data.warehouses[0]?.id ?? 0);
    const warehouse = data.warehouses.find((w) => w.id === warehouseId);
    const current = (row: WarehouseStockRow) =>
        warehouse ? (row.qty[warehouse.code] ?? 0) : 0;
    // Total Biaya dan HPP hanya dikirim ke Owner. Form ini sendiri khusus Owner.
    const showCost = data.total_value !== null;

    const [counts, setCounts] = useState<Record<number, string>>({});
    const [costs, setCosts] = useState<Record<number, string>>({});
    const [adding, setAdding] = useState(false);
    const form = useForm<{
        warehouse_id: number;
        note: string;
        items: {
            master_sku_id: number;
            qty: number;
            total_cost: number | null;
        }[];
    }>({ warehouse_id: warehouseId, note: "", items: [] });

    const qtyOf = (r: WarehouseStockRow) => {
        const v = counts[r.id];

        return v !== undefined && v !== ""
            ? Math.max(0, Math.floor(Number(v)))
            : current(r);
    };
    const costOf = (r: WarehouseStockRow) => {
        const v = costs[r.id];

        return v !== undefined && v !== "" ? Math.max(0, Number(v)) : null;
    };
    const isChanged = (r: WarehouseStockRow) =>
        qtyOf(r) !== current(r) || costOf(r) !== null;
    const changed = data.rows.filter(isChanged);

    const switchWarehouse = (id: number) => {
        setWarehouseId(id);
        setCounts({});
        setCosts({});
    };

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        form.transform((d) => ({
            ...d,
            warehouse_id: warehouseId,
            items: changed.map((r) => ({
                master_sku_id: r.id,
                qty: qtyOf(r),
                total_cost: costOf(r),
            })),
        }));
        form.post("/warehouse/stock/input", {
            preserveScroll: true,
            onSuccess: () => onClose(),
        });
    };

    return (
        <ModalShell
            title="Input stok gudang"
            onClose={onClose}
            onSubmit={submit}
        >
            <p className="text-xs leading-relaxed text-text-muted">
                Ketik angka dari laporan Accurate atau hitung fisik. Stok gudang
                akan disamakan persis dengan Kuantitas yang Anda isi.
                {showCost &&
                    " Kalau Total Biaya diisi, HPP barang dihitung otomatis dari Total Biaya dibagi Kuantitas."}{" "}
                Kolom yang dikosongkan tidak diubah.
            </p>

            <div className="flex flex-wrap items-center justify-between gap-2">
                <div className="flex flex-wrap gap-2">
                    {data.warehouses.map((w) => (
                        <button
                            key={w.id}
                            type="button"
                            onClick={() => switchWarehouse(w.id)}
                            className={`inline-flex items-center gap-1.5 rounded-lg border px-3 py-1.5 text-xs font-semibold ${
                                w.id === warehouseId
                                    ? "border-navy bg-navy text-white"
                                    : "border-border-subtle text-text-primary hover:bg-surface-muted"
                            }`}
                        >
                            <WarehouseIcon code={w.code} />
                            {w.name}
                        </button>
                    ))}
                </div>
                <button
                    type="button"
                    onClick={() => setAdding((v) => !v)}
                    className="inline-flex items-center gap-1 text-xs font-semibold text-navy"
                >
                    <Plus className="h-3.5 w-3.5" />
                    Barang baru
                </button>
            </div>

            {adding && <NewItemForm onDone={() => setAdding(false)} />}

            <div className="overflow-x-auto rounded-xl border border-border-subtle">
                <table className="w-full min-w-[560px] text-xs">
                    <thead className="bg-surface-muted text-text-muted">
                        <tr>
                            <th className="px-3 py-2 text-left font-semibold">
                                Nama Barang
                            </th>
                            <th className="px-3 py-2 text-right font-semibold">
                                Sekarang
                            </th>
                            <th className="w-28 px-3 py-2 text-right font-semibold">
                                Kuantitas
                            </th>
                            {showCost && (
                                <th className="w-40 px-3 py-2 text-right font-semibold">
                                    Total Biaya
                                </th>
                            )}
                        </tr>
                    </thead>
                    <tbody className="divide-y divide-border-subtle">
                        {data.rows.map((r) => {
                            const cost = costOf(r);
                            const qty = qtyOf(r);
                            const newHpp =
                                cost !== null && qty > 0
                                    ? Math.round(cost / qty)
                                    : null;

                            return (
                                <tr
                                    key={r.id}
                                    className={
                                        isChanged(r) ? "bg-amber-50/70" : ""
                                    }
                                >
                                    <td className="px-3 py-1.5">
                                        <p className="font-medium text-text-primary">
                                            {r.name}
                                        </p>
                                        <p className="text-[11px] text-text-muted">
                                            {r.accurate_code ?? r.sku}
                                            {showCost &&
                                                ` · HPP ${formatRupiah(r.cost_price ?? 0)}`}
                                        </p>
                                    </td>
                                    <td className="px-3 py-1.5 text-right tabular-nums text-text-muted">
                                        {qtyFmt(current(r))}
                                    </td>
                                    <td className="px-3 py-1.5">
                                        <input
                                            type="number"
                                            min={0}
                                            inputMode="numeric"
                                            value={counts[r.id] ?? ""}
                                            placeholder={String(current(r))}
                                            onChange={(e) =>
                                                setCounts((c) => ({
                                                    ...c,
                                                    [r.id]: e.target.value,
                                                }))
                                            }
                                            aria-label={`Kuantitas ${r.name}`}
                                            className={`text-right tabular-nums ${fieldClass}`}
                                        />
                                    </td>
                                    {showCost && (
                                        <td className="px-3 py-1.5">
                                            <input
                                                type="number"
                                                min={0}
                                                step="0.01"
                                                inputMode="decimal"
                                                value={costs[r.id] ?? ""}
                                                placeholder="Rp"
                                                onChange={(e) =>
                                                    setCosts((c) => ({
                                                        ...c,
                                                        [r.id]: e.target.value,
                                                    }))
                                                }
                                                aria-label={`Total Biaya ${r.name}`}
                                                className={`text-right tabular-nums ${fieldClass}`}
                                            />
                                            {newHpp !== null && (
                                                <p className="mt-0.5 text-right text-[11px] text-emerald-700">
                                                    HPP baru{" "}
                                                    {formatRupiah(newHpp)}
                                                </p>
                                            )}
                                        </td>
                                    )}
                                </tr>
                            );
                        })}
                    </tbody>
                </table>
            </div>

            <label className="block text-xs font-semibold text-text-primary">
                Catatan
                <input
                    value={form.data.note}
                    onChange={(e) => form.setData("note", e.target.value)}
                    placeholder="Contoh: samakan dengan Accurate 10 Des 2026"
                    maxLength={200}
                    className={`mt-1 ${fieldClass}`}
                />
            </label>

            {warehouse?.is_primary && changed.length > 0 && (
                <p className="rounded-lg bg-amber-50 px-3 py-2 text-xs text-amber-900">
                    Ini stok {warehouse.name}. Angka barunya akan ikut dikirim
                    ke Shopee, TikTok dan website.
                </p>
            )}

            <ErrorLine errors={form.errors} />

            <div className="flex items-center justify-between gap-2">
                <p className="text-xs text-text-muted">
                    {changed.length} barang berubah
                </p>
                <div className="flex gap-2">
                    <button
                        type="button"
                        onClick={onClose}
                        className="rounded-xl border border-border-subtle px-4 py-2 text-xs font-semibold text-text-muted"
                    >
                        Batal
                    </button>
                    <button
                        type="submit"
                        disabled={form.processing || changed.length === 0}
                        className="rounded-xl bg-navy px-4 py-2 text-xs font-semibold text-white hover:bg-navy-hover disabled:opacity-60"
                    >
                        {form.processing ? "Menyimpan..." : "Simpan stok"}
                    </button>
                </div>
            </div>
        </ModalShell>
    );
}

/**
 * Daftarkan barang fisik baru, misalnya botol atau label dari Accurate.
 * Formnya tidak bersarang di form input supaya tombol Enter tidak saling mengirim.
 */
function NewItemForm({ onDone }: { onDone: () => void }) {
    const item = useForm({
        name: "",
        accurate_code: "",
        unit: "PCS",
        is_sellable: false,
    });

    const save = () => {
        item.post("/warehouse/stock/items", {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => {
                item.reset();
                onDone();
            },
        });
    };

    return (
        <div className="space-y-2 rounded-xl border border-navy/20 bg-surface-muted/60 p-3">
            <p className="text-xs font-semibold text-text-primary">
                Daftarkan barang baru
            </p>
            <div className="grid gap-2 sm:grid-cols-[1fr_9rem_6rem]">
                <input
                    value={item.data.name}
                    onChange={(e) => item.setData("name", e.target.value)}
                    placeholder="Nama barang, contoh: junso facewash bottle"
                    maxLength={150}
                    aria-label="Nama barang baru"
                    className={fieldClass}
                />
                <input
                    value={item.data.accurate_code}
                    onChange={(e) =>
                        item.setData("accurate_code", e.target.value)
                    }
                    placeholder="Kode Accurate"
                    maxLength={64}
                    aria-label="Kode Accurate"
                    className={fieldClass}
                />
                <input
                    value={item.data.unit}
                    onChange={(e) => item.setData("unit", e.target.value)}
                    placeholder="Satuan"
                    maxLength={24}
                    aria-label="Satuan"
                    className={fieldClass}
                />
            </div>
            <label className="flex items-center gap-2 text-xs text-text-primary">
                <input
                    type="checkbox"
                    checked={item.data.is_sellable}
                    onChange={(e) =>
                        item.setData("is_sellable", e.target.checked)
                    }
                />
                Barang ini dijual ke pembeli. Kosongkan untuk kemasan seperti
                botol dan label.
            </label>
            <ErrorLine errors={item.errors} />
            <div className="flex justify-end gap-2">
                <button
                    type="button"
                    onClick={onDone}
                    className="rounded-lg border border-border-subtle px-3 py-1.5 text-xs font-semibold text-text-muted"
                >
                    Batal
                </button>
                <button
                    type="button"
                    onClick={save}
                    disabled={item.processing || item.data.name.trim() === ""}
                    className="rounded-lg bg-navy px-3 py-1.5 text-xs font-semibold text-white disabled:opacity-60"
                >
                    {item.processing ? "Menyimpan..." : "Daftarkan"}
                </button>
            </div>
        </div>
    );
}
