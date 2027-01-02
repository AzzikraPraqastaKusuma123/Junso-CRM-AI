import { router, useForm } from "@inertiajs/react";
import {
    ArrowRightLeft,
    Building2,
    CalendarPlus,
    ClipboardPen,
    Download,
    FileSpreadsheet,
    PackagePlus,
    Plus,
    ShieldCheck,
    Store,
    Tent,
    Upload,
    Warehouse as WarehouseGlyph,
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
    category_name?: string | null;
    is_sellable?: boolean;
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

export type ValuationRow = {
    id: number;
    sku: string;
    accurate_code: string;
    name: string;
    category_name: string | null;
    is_sellable: boolean;
    unit: string;
    cost_price: number | null;
    opening_qty: number;
    opening_value: number | null;
    in_qty: number;
    in_value: number | null;
    out_qty: number;
    out_value: number | null;
    closing_qty: number;
    closing_value: number | null;
};

export type ValuationReportData = {
    warehouse_id: number | null;
    from: string;
    to: string;
    rows: ValuationRow[];
    totals: {
        opening_qty: number;
        opening_value: number | null;
        in_qty: number;
        in_value: number | null;
        out_qty: number;
        out_value: number | null;
        closing_qty: number;
        closing_value: number | null;
    };
};

const qtyFmt = (n: number) => n.toLocaleString("id-ID");

function WarehouseIcon({ code }: { code: string }) {
    if (code === "event") {
        return <Tent className="h-4 w-4" />;
    }
    if (code === "online") {
        return <Store className="h-4 w-4" />;
    }
    if (code === "pusat") {
        return <WarehouseGlyph className="h-4 w-4" />;
    }

    return <Building2 className="h-4 w-4" />;
}

export function WarehouseStockPanel({
    data,
    canManage,
    canInput,
    valuationReport,
    valuationBasePath = "/inventory",
}: {
    data: WarehouseStockData;
    canManage: boolean;
    /** Input barang, persediaan awal, stok gudang, & impor Excel Accurate (Owner atau Karyawan berizin stock.manage). */
    canInput: boolean;
    valuationReport?: ValuationReportData;
    valuationBasePath?: string;
}) {
    const [mode, setMode] = useState<
        "transfer" | "input" | "opening" | "new_item" | "import" | null
    >(null);
    const [viewMode, setViewMode] = useState<"matrix" | "valuation">("matrix");
    const [search, setSearch] = useState("");
    const [groupFilter, setGroupFilter] = useState<
        "all" | "sellable" | "material"
    >("all");
    const showCost = data.total_value !== null;

    const [valWh, setValWh] = useState<string>(
        valuationReport?.warehouse_id ? String(valuationReport.warehouse_id) : "",
    );
    const [valFrom, setValFrom] = useState<string>(
        valuationReport?.from ?? "",
    );
    const [valTo, setValTo] = useState<string>(valuationReport?.to ?? "");

    const applyValuationFilter = (
        nextWh = valWh,
        nextFrom = valFrom,
        nextTo = valTo,
    ) => {
        router.get(
            valuationBasePath,
            {
                ...(nextWh ? { val_wh: nextWh } : {}),
                ...(nextFrom ? { val_from: nextFrom } : {}),
                ...(nextTo ? { val_to: nextTo } : {}),
            },
            { preserveState: true, preserveScroll: true, replace: true },
        );
    };

    const valuationRows = useMemo(() => {
        if (!valuationReport) {
            return [];
        }
        const q = search.trim().toLowerCase();

        return valuationReport.rows.filter((r) => {
            if (groupFilter === "sellable" && r.is_sellable === false) {
                return false;
            }
            if (groupFilter === "material" && r.is_sellable !== false) {
                return false;
            }
            if (q === "") {
                return true;
            }

            return (
                r.name.toLowerCase().includes(q) ||
                r.sku.toLowerCase().includes(q) ||
                r.accurate_code.toLowerCase().includes(q) ||
                (r.category_name ?? "").toLowerCase().includes(q)
            );
        });
    }, [valuationReport, search, groupFilter]);

    const rows = useMemo(() => {
        const q = search.trim().toLowerCase();

        return data.rows.filter((r) => {
            if (groupFilter === "sellable" && r.is_sellable === false) {
                return false;
            }
            if (groupFilter === "material" && r.is_sellable !== false) {
                return false;
            }
            if (q === "") {
                return true;
            }

            return (
                r.name.toLowerCase().includes(q) ||
                r.sku.toLowerCase().includes(q) ||
                (r.accurate_code ?? "").toLowerCase().includes(q) ||
                (r.category_name ?? "").toLowerCase().includes(q)
            );
        });
    }, [data.rows, search, groupFilter]);

    return (
        <div className="space-y-4 sm:space-y-5">
            <div className="flex flex-wrap items-center justify-between gap-2 rounded-[10px] border border-border-subtle bg-surface px-4 py-3 text-[13px] text-text-secondary">
                <div className="flex items-center gap-2">
                    <ShieldCheck className="h-4 w-4 shrink-0 text-navy" />
                    <span>
                        <strong className="font-semibold text-text-primary">
                            Stok {data.warehouses.length} Gudang Internal
                        </strong>{" "}
                        dikelola terpisah dari stok toko online (Website, TikTok
                        Shop, dan Shopee).
                    </span>
                </div>
            </div>

            <div className="grid gap-px overflow-hidden rounded-[10px] border border-border-subtle bg-border-subtle sm:grid-cols-2 lg:grid-cols-3">
                {data.warehouses.map((w) => (
                    <div
                        key={w.id}
                        className="bg-surface p-4 sm:p-5"
                    >
                        <div className="flex items-center gap-2 text-text-primary">
                            <WarehouseIcon code={w.code} />
                            <p className="text-[14px] font-semibold">{w.name}</p>
                        </div>
                        <p className="mt-1.5 text-[19px] leading-none font-semibold tracking-[-0.02em] text-text-primary tabular-nums sm:text-[21px]">
                            {qtyFmt(w.total_qty)}{" "}
                            <span className="text-[13px] font-medium text-text-muted">
                                pcs
                            </span>
                        </p>
                        {w.total_value !== null && (
                            <p className="mt-1.5 text-[12.5px] text-text-muted tabular-nums">
                                Nilai {formatRupiah(w.total_value)}
                            </p>
                        )}
                        {w.description && (
                            <p className="mt-1.5 text-[12px] leading-relaxed text-text-muted">
                                {w.description}
                            </p>
                        )}
                    </div>
                ))}
            </div>

            <SectionCard
                title={
                    viewMode === "valuation"
                        ? "Nilai Persediaan Gudang"
                        : "Kuantitas Barang per Gudang"
                }
                subtitle={
                    viewMode === "valuation"
                        ? "Laporan Persediaan Awal, Masuk, Keluar, dan Saldo Akhir per gudang."
                        : "Ringkasan jumlah dan nilai stok di setiap gudang."
                }
                action={
                    canManage || canInput ? (
                        <div className="grid grid-cols-2 gap-2 sm:flex sm:flex-wrap">
                            {canInput && (
                                <>
                                    <button
                                        type="button"
                                        onClick={() => setMode("new_item")}
                                        className="inline-flex h-10 items-center justify-center gap-1.5 rounded-lg border border-border-subtle bg-surface px-3 text-[13px] font-medium text-text-primary transition-colors duration-150 hover:bg-surface-muted sm:h-9"
                                    >
                                        <PackagePlus className="h-4 w-4 shrink-0 text-text-secondary" />
                                        <span className="truncate">
                                            Input barang baru
                                        </span>
                                    </button>
                                    <button
                                        type="button"
                                        onClick={() => setMode("opening")}
                                        className="inline-flex h-10 items-center justify-center gap-1.5 rounded-lg border border-border-subtle bg-surface px-3 text-[13px] font-medium text-text-primary transition-colors duration-150 hover:bg-surface-muted sm:h-9"
                                    >
                                        <CalendarPlus className="h-4 w-4 shrink-0 text-text-secondary" />
                                        <span className="truncate">
                                            Persediaan awal
                                        </span>
                                    </button>
                                    <button
                                        type="button"
                                        onClick={() => setMode("import")}
                                        className="inline-flex h-10 items-center justify-center gap-1.5 rounded-lg border border-border-subtle bg-surface px-3 text-[13px] font-medium text-text-primary transition-colors duration-150 hover:bg-surface-muted sm:h-9"
                                    >
                                        <FileSpreadsheet className="h-4 w-4 shrink-0 text-text-secondary" />
                                        <span className="truncate">
                                            Impor Excel
                                        </span>
                                    </button>
                                    <button
                                        type="button"
                                        onClick={() => setMode("input")}
                                        className="inline-flex h-10 items-center justify-center gap-1.5 rounded-lg border border-border-subtle bg-surface px-3 text-[13px] font-medium text-text-primary transition-colors duration-150 hover:bg-surface-muted sm:h-9"
                                    >
                                        <ClipboardPen className="h-4 w-4 shrink-0 text-text-secondary" />
                                        <span className="truncate">
                                            Input stok gudang
                                        </span>
                                    </button>
                                </>
                            )}
                            {canManage && (
                                <button
                                    type="button"
                                    onClick={() => setMode("transfer")}
                                    className={`inline-flex h-10 items-center justify-center gap-1.5 rounded-lg bg-navy px-3.5 text-[13px] font-medium text-white transition-colors duration-150 hover:bg-navy-hover sm:h-9 ${canInput ? "col-span-2 sm:col-auto" : "col-span-2 sm:col-auto"}`}
                                >
                                    <ArrowRightLeft className="h-4 w-4 shrink-0" />
                                    Pindah stok
                                </button>
                            )}
                        </div>
                    ) : undefined
                }
            >
                {valuationReport && (
                    <div className="mb-4 flex flex-wrap items-center justify-between gap-2 rounded-lg border border-border-subtle bg-surface-muted p-1">
                        <div className="flex flex-wrap gap-1">
                            <button
                                type="button"
                                onClick={() => setViewMode("matrix")}
                                className={`rounded-md px-3 py-1.5 text-[12.5px] font-medium transition-colors duration-150 ${
                                    viewMode === "matrix"
                                        ? "bg-navy text-white"
                                        : "text-text-secondary hover:text-text-primary"
                                }`}
                            >
                                Stok per Gudang ({data.warehouses.length})
                            </button>
                            <button
                                type="button"
                                onClick={() => setViewMode("valuation")}
                                className={`rounded-md px-3 py-1.5 text-[12.5px] font-medium transition-colors duration-150 ${
                                    viewMode === "valuation"
                                        ? "bg-navy text-white"
                                        : "text-text-secondary hover:text-text-primary"
                                }`}
                            >
                                Nilai Persediaan (Awal · Masuk · Keluar · Akhir)
                            </button>
                        </div>

                        {viewMode === "valuation" && (
                            <div className="flex flex-wrap items-center gap-2 text-xs">
                                <select
                                    value={valWh}
                                    onChange={(e) => {
                                        const v = e.target.value;
                                        setValWh(v);
                                        applyValuationFilter(v, valFrom, valTo);
                                    }}
                                    aria-label="Filter gudang Nilai Persediaan"
                                    className="h-8 rounded-lg border border-border-subtle bg-surface px-2 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                                >
                                    <option value="">Semua Gudang</option>
                                    {data.warehouses.map((w) => (
                                        <option key={w.id} value={w.id}>
                                            {w.name}
                                        </option>
                                    ))}
                                </select>
                                <input
                                    type="date"
                                    value={valFrom}
                                    onChange={(e) => setValFrom(e.target.value)}
                                    aria-label="Tanggal mulai Nilai Persediaan"
                                    className="h-8 rounded-lg border border-border-subtle bg-surface px-2 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                                />
                                <span className="text-text-muted">s/d</span>
                                <input
                                    type="date"
                                    value={valTo}
                                    onChange={(e) => setValTo(e.target.value)}
                                    aria-label="Tanggal akhir Nilai Persediaan"
                                    className="h-8 rounded-lg border border-border-subtle bg-surface px-2 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                                />
                                <button
                                    type="button"
                                    onClick={() =>
                                        applyValuationFilter(
                                            valWh,
                                            valFrom,
                                            valTo,
                                        )
                                    }
                                    className="h-8 rounded-lg border border-border-subtle bg-surface px-2.5 text-xs font-semibold text-navy hover:bg-surface-muted"
                                >
                                    Terapkan
                                </button>
                            </div>
                        )}
                    </div>
                )}

                <div className="mb-3 flex flex-wrap items-center justify-between gap-2">
                    <input
                        type="search"
                        value={search}
                        onChange={(e) => setSearch(e.target.value)}
                        placeholder="Cari nama barang, kode, atau kategori"
                        className="h-9 w-full max-w-xs rounded-lg border border-border-subtle px-3 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                    />
                    <div className="flex flex-wrap gap-1.5">
                        {(
                            [
                                ["all", "Semua Barang"],
                                ["sellable", "Produk Jadi"],
                                ["material", "Kemasan dan Bahan"],
                            ] as const
                        ).map(([key, label]) => (
                            <button
                                key={key}
                                type="button"
                                onClick={() => setGroupFilter(key)}
                                className={`rounded-lg border px-2.5 py-1.5 text-[11px] font-semibold transition ${
                                    groupFilter === key
                                        ? "border-navy bg-navy text-white"
                                        : "border-border-subtle bg-surface text-text-muted hover:bg-surface-muted"
                                }`}
                            >
                                {label}
                            </button>
                        ))}
                    </div>
                </div>

                {viewMode === "valuation" && valuationReport ? (
                    <>
                        <div className="space-y-2 md:hidden">
                            {valuationRows.length === 0 ? (
                                <p className="rounded-xl border border-border-subtle px-3 py-6 text-center text-xs text-text-muted">
                                    Barang tidak ditemukan.
                                </p>
                            ) : (
                                valuationRows.map((r) => (
                                    <div
                                        key={r.id}
                                        className="rounded-xl border border-border-subtle bg-surface p-3 text-xs"
                                    >
                                        <div className="flex items-start justify-between gap-2">
                                            <div className="min-w-0">
                                                <p className="font-semibold text-text-primary">
                                                    {r.name}
                                                </p>
                                                <p className="font-mono text-[11px] text-text-muted">
                                                    {r.accurate_code}
                                                </p>
                                            </div>
                                            <div className="shrink-0 text-right tabular-nums">
                                                <span className="inline-flex rounded-md bg-navy/[0.08] px-2 py-0.5 text-[11px] font-semibold text-navy">
                                                    Akhir {qtyFmt(r.closing_qty)}
                                                </span>
                                                {showCost && r.closing_value !== null && (
                                                    <p className="mt-0.5 text-[11px] font-semibold text-text-primary">
                                                        {formatRupiah(r.closing_value)}
                                                    </p>
                                                )}
                                            </div>
                                        </div>
                                        <div className="mt-2.5 grid grid-cols-3 gap-1.5 border-t border-border-subtle pt-2 text-[11px] tabular-nums">
                                            <div className="rounded-lg bg-surface-muted/60 px-2 py-1.5">
                                                <p className="text-text-muted">Awal</p>
                                                <p className="font-semibold text-text-primary">
                                                    {qtyFmt(r.opening_qty)}
                                                </p>
                                                {showCost && r.opening_value !== null && (
                                                    <p className="truncate text-[10px] text-text-muted">
                                                        {formatRupiah(r.opening_value)}
                                                    </p>
                                                )}
                                            </div>
                                            <div className="rounded-lg bg-surface-muted/60 px-2 py-1.5">
                                                <p className="text-text-muted">Masuk</p>
                                                <p className="font-semibold text-emerald-700">
                                                    +{qtyFmt(r.in_qty)}
                                                </p>
                                                {showCost && r.in_value !== null && (
                                                    <p className="truncate text-[10px] text-text-muted">
                                                        {formatRupiah(r.in_value)}
                                                    </p>
                                                )}
                                            </div>
                                            <div className="rounded-lg bg-surface-muted/60 px-2 py-1.5">
                                                <p className="text-text-muted">Keluar</p>
                                                <p className="font-semibold text-danger">
                                                    -{qtyFmt(r.out_qty)}
                                                </p>
                                                {showCost && r.out_value !== null && (
                                                    <p className="truncate text-[10px] text-text-muted">
                                                        {formatRupiah(r.out_value)}
                                                    </p>
                                                )}
                                            </div>
                                        </div>
                                    </div>
                                ))
                            )}
                            <div className="rounded-xl border border-navy/20 bg-surface-muted p-3 text-xs font-semibold text-text-primary tabular-nums">
                                <div className="flex items-center justify-between gap-2">
                                    <span>Total Saldo Akhir</span>
                                    <span>
                                        {qtyFmt(valuationReport.totals.closing_qty)}
                                        {showCost &&
                                            valuationReport.totals.closing_value !== null &&
                                            ` · ${formatRupiah(valuationReport.totals.closing_value)}`}
                                    </span>
                                </div>
                                <p className="mt-1 text-[11px] font-normal text-text-muted">
                                    Awal {qtyFmt(valuationReport.totals.opening_qty)} · Masuk +
                                    {qtyFmt(valuationReport.totals.in_qty)} · Keluar -
                                    {qtyFmt(valuationReport.totals.out_qty)}
                                </p>
                            </div>
                        </div>

                        <div className="hidden overflow-x-auto rounded-xl border border-border-subtle md:block">
                            <table
                                className={`w-full text-xs ${showCost ? "min-w-[1060px]" : "min-w-[720px]"}`}
                            >
                                <thead className="bg-surface-muted text-text-muted">
                                    <tr>
                                        <th
                                            rowSpan={2}
                                            className="sticky left-0 z-10 min-w-[140px] border-r border-border-subtle bg-surface-muted px-3 py-2 text-left font-semibold whitespace-nowrap shadow-[2px_0_4px_-2px_rgba(0,0,0,0.08)] lg:min-w-[180px]"
                                        >
                                            Nama Barang
                                        </th>
                                        <th
                                            rowSpan={2}
                                            className="px-3 py-2 text-left font-semibold whitespace-nowrap"
                                        >
                                            Kode Barang
                                        </th>
                                        <th
                                            colSpan={showCost ? 2 : 1}
                                            className="border-l border-border-subtle px-3 py-2 text-center font-semibold text-text-primary"
                                        >
                                            Saldo Awal
                                        </th>
                                        <th
                                            colSpan={showCost ? 2 : 1}
                                            className="border-l border-border-subtle px-3 py-2 text-center font-semibold text-text-primary"
                                        >
                                            Masuk
                                        </th>
                                        <th
                                            colSpan={showCost ? 2 : 1}
                                            className="border-l border-border-subtle px-3 py-2 text-center font-semibold text-text-primary"
                                        >
                                            Keluar
                                        </th>
                                        <th
                                            colSpan={showCost ? 2 : 1}
                                            className="border-l border-border-subtle px-3 py-2 text-center font-semibold text-text-primary"
                                        >
                                            Saldo Akhir
                                        </th>
                                    </tr>
                                    <tr className="border-t border-border-subtle">
                                        {["awal", "masuk", "keluar", "akhir"].map(
                                            (k) => (
                                                <SubHeads
                                                    key={k}
                                                    showCost={showCost}
                                                    costLabel="Nilai"
                                                />
                                            ),
                                        )}
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-border-subtle">
                                    {valuationRows.map((r) => (
                                        <tr
                                            key={r.id}
                                            className="hover:bg-surface-muted/60"
                                        >
                                            <td className="sticky left-0 z-10 border-r border-border-subtle bg-surface px-3 py-2 font-medium text-text-primary shadow-[2px_0_4px_-2px_rgba(0,0,0,0.06)]">
                                                {r.name}
                                            </td>
                                            <td className="px-3 py-2 font-mono text-[11px] whitespace-nowrap text-text-muted">
                                                {r.accurate_code}
                                            </td>
                                            <TotalCells
                                                qty={r.opening_qty}
                                                value={r.opening_value}
                                                showCost={showCost}
                                            />
                                            <TotalCells
                                                qty={r.in_qty}
                                                value={r.in_value}
                                                showCost={showCost}
                                            />
                                            <TotalCells
                                                qty={r.out_qty}
                                                value={r.out_value}
                                                showCost={showCost}
                                            />
                                            <TotalCells
                                                qty={r.closing_qty}
                                                value={r.closing_value}
                                                showCost={showCost}
                                                strong
                                            />
                                        </tr>
                                    ))}
                                    {valuationRows.length === 0 && (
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
                                        <td className="sticky left-0 z-10 border-r border-border-subtle bg-surface-muted px-3 py-2 shadow-[2px_0_4px_-2px_rgba(0,0,0,0.08)]">
                                            Total Nama Barang
                                        </td>
                                        <td className="px-3 py-2" />
                                        <TotalCells
                                            qty={
                                                valuationReport.totals.opening_qty
                                            }
                                            value={
                                                valuationReport.totals.opening_value
                                            }
                                            showCost={showCost}
                                        />
                                        <TotalCells
                                            qty={valuationReport.totals.in_qty}
                                            value={valuationReport.totals.in_value}
                                            showCost={showCost}
                                        />
                                        <TotalCells
                                            qty={valuationReport.totals.out_qty}
                                            value={valuationReport.totals.out_value}
                                            showCost={showCost}
                                        />
                                        <TotalCells
                                            qty={
                                                valuationReport.totals.closing_qty
                                            }
                                            value={
                                                valuationReport.totals.closing_value
                                            }
                                            showCost={showCost}
                                        />
                                    </tr>
                                </tfoot>
                            </table>
                        </div>
                    </>
                ) : (
                    <>
                        <div className="space-y-2 md:hidden">
                            {rows.length === 0 ? (
                                <p className="rounded-xl border border-border-subtle px-3 py-6 text-center text-xs text-text-muted">
                                    Barang tidak ditemukan.
                                </p>
                            ) : (
                                rows.map((r) => (
                                    <div
                                        key={r.id}
                                        className="rounded-xl border border-border-subtle bg-surface p-3 text-xs"
                                    >
                                        <div className="flex items-start justify-between gap-2">
                                            <div className="min-w-0">
                                                <p className="font-semibold text-text-primary">
                                                    {r.name}
                                                </p>
                                                <p className="text-[11px] text-text-muted">
                                                    {r.accurate_code ?? r.sku}
                                                    {r.category_name
                                                        ? ` · ${r.category_name}`
                                                        : ""}
                                                </p>
                                            </div>
                                            <div className="shrink-0 text-right tabular-nums">
                                                <span className="inline-flex rounded-md bg-navy/[0.08] px-2 py-0.5 text-[11px] font-semibold text-navy">
                                                    Total {qtyFmt(r.total_qty)}
                                                </span>
                                                {showCost && r.cost_price !== null && (
                                                    <p className="mt-0.5 text-[11px] font-semibold text-text-primary">
                                                        {formatRupiah(
                                                            r.total_qty * r.cost_price,
                                                        )}
                                                    </p>
                                                )}
                                            </div>
                                        </div>
                                        <div className="mt-2.5 grid grid-cols-2 gap-1.5 border-t border-border-subtle pt-2 text-[11px] tabular-nums">
                                            {data.warehouses.map((w) => {
                                                const q = r.qty[w.code] ?? 0;
                                                return (
                                                    <div
                                                        key={w.id}
                                                        className="flex items-center justify-between gap-2 rounded-lg bg-surface-muted/60 px-2.5 py-1.5"
                                                    >
                                                        <span className="truncate text-text-muted">
                                                            {w.name}
                                                        </span>
                                                        <span
                                                            className={
                                                                q > 0
                                                                    ? "font-semibold text-text-primary"
                                                                    : "text-text-muted"
                                                            }
                                                        >
                                                            {qtyFmt(q)}
                                                        </span>
                                                    </div>
                                                );
                                            })}
                                        </div>
                                    </div>
                                ))
                            )}
                            <div className="rounded-xl border border-navy/20 bg-surface-muted p-3 text-xs font-semibold text-text-primary tabular-nums">
                                <div className="flex items-center justify-between gap-2">
                                    <span>Total Seluruh Gudang</span>
                                    <span>
                                        {qtyFmt(data.total_qty)}
                                        {showCost &&
                                            data.total_value !== null &&
                                            ` · ${formatRupiah(data.total_value)}`}
                                    </span>
                                </div>
                            </div>
                        </div>

                        <div className="hidden overflow-x-auto rounded-xl border border-border-subtle md:block">
                            <table
                                className={`w-full text-xs ${showCost ? "min-w-[1180px]" : "min-w-[820px]"}`}
                            >
                                <thead className="bg-surface-muted text-text-muted">
                                    <tr>
                                        <th
                                            rowSpan={2}
                                            className="sticky left-0 z-10 min-w-[140px] border-r border-border-subtle bg-surface-muted px-3 py-2 text-left font-semibold whitespace-nowrap shadow-[2px_0_4px_-2px_rgba(0,0,0,0.08)] lg:min-w-[180px]"
                                        >
                                            Nama Barang
                                        </th>
                                        {data.warehouses.map((w) => (
                                            <th
                                                key={w.id}
                                                colSpan={showCost ? 2 : 1}
                                                className="border-l border-border-subtle px-3 py-2 text-center font-semibold whitespace-nowrap text-text-primary"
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
                                            <td className="sticky left-0 z-10 border-r border-border-subtle bg-surface px-3 py-2 shadow-[2px_0_4px_-2px_rgba(0,0,0,0.06)]">
                                                <p className="font-medium text-text-primary">
                                                    {r.name}
                                                </p>
                                                <p className="text-[11px] text-text-muted">
                                                    {r.accurate_code ?? r.sku}
                                                    {r.category_name
                                                        ? ` · ${r.category_name}`
                                                        : ""}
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
                                        <td className="sticky left-0 z-10 border-r border-border-subtle bg-surface-muted px-3 py-2 shadow-[2px_0_4px_-2px_rgba(0,0,0,0.08)]">
                                            Total Nama Barang
                                        </td>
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
                    </>
                )}
                {showCost && (
                    <p className="mt-2 text-[11px] text-text-muted">
                        Total Biaya dihitung dari kuantitas dikali HPP barang
                        yang tersimpan di CRM. Hanya terlihat oleh Owner.
                    </p>
                )}
            </SectionCard>

            <SectionCard
                title="Riwayat mutasi gudang"
                subtitle="25 catatan perpindahan dan input stok terakhir"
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
            {mode === "opening" && canInput && (
                <OpeningStockModal data={data} onClose={() => setMode(null)} />
            )}
            {mode === "new_item" && canInput && (
                <NewItemModal data={data} onClose={() => setMode(null)} />
            )}
            {mode === "import" && canInput && (
                <ImportWarehouseModal
                    warehouses={data.warehouses}
                    showCost={showCost}
                    onClose={() => setMode(null)}
                />
            )}
        </div>
    );
}

function SubHeads({
    showCost,
    costLabel = "Total Biaya",
}: {
    showCost: boolean;
    costLabel?: string;
}) {
    return (
        <>
            <th className="border-l border-border-subtle px-3 py-1.5 text-right font-medium whitespace-nowrap">
                Kuantitas
            </th>
            {showCost && (
                <th className="px-3 py-1.5 text-right font-medium whitespace-nowrap">
                    {costLabel}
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
                className={`border-l border-border-subtle px-3 py-2 text-right tabular-nums whitespace-nowrap ${tone} ${strong ? "font-semibold" : ""}`}
            >
                {qtyFmt(qty)}
            </td>
            {showCost && (
                <td
                    className={`px-3 py-2 text-right tabular-nums whitespace-nowrap ${tone}`}
                >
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
    strong = false,
}: {
    qty: number;
    value: number | null;
    showCost: boolean;
    strong?: boolean;
}) {
    const tone = qty === 0 ? "text-text-muted" : "text-text-primary";

    return (
        <>
            <td
                className={`border-l border-border-subtle px-3 py-2 text-right tabular-nums whitespace-nowrap ${tone} ${strong ? "font-semibold" : ""}`}
            >
                {qtyFmt(qty)}
            </td>
            {showCost && (
                <td
                    className={`px-3 py-2 text-right tabular-nums whitespace-nowrap ${tone}`}
                >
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
        <div
            role="dialog"
            aria-modal="true"
            aria-label={title}
            className="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/50 p-4"
        >
            <form
                onSubmit={onSubmit}
                className="max-h-[90dvh] w-full max-w-2xl space-y-4 overflow-y-auto rounded-[12px] border border-border-subtle bg-surface p-5 shadow-lg sm:p-6"
            >
                <div className="sticky top-0 z-10 -mx-5 -mt-5 mb-2 flex items-center justify-between border-b border-border-subtle bg-surface px-5 py-3.5 sm:-mx-6 sm:-mt-6 sm:px-6">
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
    "h-9 w-full rounded-lg border border-border-subtle bg-surface px-2.5 text-[14px] sm:text-[13px] outline-none focus:border-navy";

function TransferModal({
    data,
    onClose,
}: {
    data: WarehouseStockData;
    onClose: () => void;
}) {
    const first = data.warehouses[0];
    const second =
        data.warehouses.find((w) => w.code === "online") ??
        data.warehouses[1] ??
        first;
    const firstSku = data.rows[0]?.id ?? 0;

    const form = useForm({
        from_warehouse_id: first?.id ?? 0,
        to_warehouse_id: second?.id ?? 0,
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
            <div className="grid grid-cols-1 gap-2 sm:grid-cols-[1fr_auto_1fr] sm:items-end">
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
                    className="inline-flex h-9 items-center justify-center gap-1.5 rounded-lg border border-border-subtle px-3 text-xs font-medium text-text-muted hover:bg-surface-muted sm:mb-0.5 sm:px-2"
                >
                    <ArrowRightLeft className="h-3.5 w-3.5" />
                    <span className="sm:hidden">
                        Tukar gudang asal dan tujuan
                    </span>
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
                        <div
                            key={idx}
                            className="grid grid-cols-[minmax(0,1fr)_auto] items-start gap-2 sm:flex"
                        >
                            <div className="col-span-2 min-w-0 sm:flex-1">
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
                                className="h-9 w-28 shrink-0 rounded-lg border border-border-subtle bg-surface px-2.5 text-[14px] sm:text-[13px] tabular-nums outline-none focus:border-navy sm:w-24"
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
                    placeholder="Contoh: siapkan stok packing Gudang Online Shop atau bawa ke bazar"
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
    const showCost = data.total_value !== null;

    const [counts, setCounts] = useState<Record<number, string>>({});
    const [costs, setCosts] = useState<Record<number, string>>({});
    const [adding, setAdding] = useState(false);
    const [modalSearch, setModalSearch] = useState("");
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

    const visibleRows = useMemo(() => {
        const q = modalSearch.trim().toLowerCase();
        if (q === "") {
            return data.rows;
        }

        return data.rows.filter(
            (r) =>
                r.name.toLowerCase().includes(q) ||
                r.sku.toLowerCase().includes(q) ||
                (r.accurate_code ?? "").toLowerCase().includes(q),
        );
    }, [data.rows, modalSearch]);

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
                Pilih gudang lalu masukkan jumlah stok fisik terbaru.
                {showCost &&
                    " Kalau Total Biaya diisi, HPP dihitung otomatis dari Total Biaya dibagi Kuantitas."}{" "}
                Stok toko online tidak ikut berubah.
            </p>

            <div className="flex flex-wrap items-center justify-between gap-2">
                <div className="flex flex-wrap gap-1.5">
                    {data.warehouses.map((w) => (
                        <button
                            key={w.id}
                            type="button"
                            onClick={() => switchWarehouse(w.id)}
                            className={`inline-flex items-center gap-1.5 rounded-lg border px-2.5 py-1.5 text-xs font-semibold ${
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

            {adding && (
                <NewItemForm
                    warehouses={data.warehouses}
                    showCost={showCost}
                    defaultWarehouseId={warehouseId}
                    onDone={() => setAdding(false)}
                />
            )}

            <input
                type="search"
                value={modalSearch}
                onChange={(e) => setModalSearch(e.target.value)}
                placeholder="Filter barang di daftar..."
                className={fieldClass}
            />

            <div className="overflow-x-auto rounded-xl border border-border-subtle">
                <table className="w-full min-w-[540px] text-xs">
                    <thead className="bg-surface-muted text-text-muted">
                        <tr>
                            <th className="px-3 py-2 text-left font-semibold whitespace-nowrap">
                                Nama Barang
                            </th>
                            <th className="px-3 py-2 text-right font-semibold whitespace-nowrap">
                                Sekarang
                            </th>
                            <th className="w-28 px-3 py-2 text-right font-semibold whitespace-nowrap">
                                Kuantitas
                            </th>
                            {showCost && (
                                <th className="w-40 px-3 py-2 text-right font-semibold whitespace-nowrap">
                                    Total Biaya
                                </th>
                            )}
                        </tr>
                    </thead>
                    <tbody className="divide-y divide-border-subtle">
                        {visibleRows.map((r) => {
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
                    placeholder="Contoh: penyesuaian stok 10 Des 2026"
                    maxLength={200}
                    className={`mt-1 ${fieldClass}`}
                />
            </label>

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

function NewItemModal({
    data,
    onClose,
}: {
    data: WarehouseStockData;
    onClose: () => void;
}) {
    const showCost = data.total_value !== null;

    return (
        <div
            role="dialog"
            aria-modal="true"
            aria-label="Input Barang Baru ke Gudang"
            className="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/50 p-4"
        >
            <div className="max-h-[90dvh] w-full max-w-xl space-y-4 overflow-y-auto rounded-[12px] border border-border-subtle bg-surface p-5 shadow-lg sm:p-6">
                <div className="flex items-center justify-between border-b border-border-subtle pb-3">
                    <div>
                        <h2 className="text-base font-semibold text-text-primary">
                            Input Barang Baru ke Gudang
                        </h2>
                        <p className="text-[11px] text-text-muted">
                            Masuk ke stok gudang internal saja (Website, TikTok
                            Shop, dan Shopee tidak berubah).
                        </p>
                    </div>
                    <button
                        type="button"
                        onClick={onClose}
                        aria-label="Tutup"
                        className="rounded-lg p-1 text-text-muted hover:bg-surface-muted"
                    >
                        <X className="h-4 w-4" />
                    </button>
                </div>
                <NewItemForm
                    warehouses={data.warehouses}
                    showCost={showCost}
                    defaultWarehouseId={data.warehouses[0]?.id}
                    onDone={onClose}
                />
            </div>
        </div>
    );
}

function OpeningStockModal({
    data,
    onClose,
}: {
    data: WarehouseStockData;
    onClose: () => void;
}) {
    const defaultWh =
        data.warehouses.find((w) => w.code === "pusat") ?? data.warehouses[0];
    const [warehouseId, setWarehouseId] = useState(defaultWh?.id ?? 0);
    const warehouse = data.warehouses.find((w) => w.id === warehouseId);
    const current = (row: WarehouseStockRow) =>
        warehouse ? (row.qty[warehouse.code] ?? 0) : 0;
    const showCost = data.total_value !== null;

    const todayStr = new Date().toISOString().slice(0, 10);
    const [openingDate, setOpeningDate] = useState(todayStr);
    const [counts, setCounts] = useState<Record<number, string>>({});
    const [costs, setCosts] = useState<Record<number, string>>({});
    const [modalSearch, setModalSearch] = useState("");
    const form = useForm<{
        warehouse_id: number;
        opening_date: string;
        note: string;
        items: {
            master_sku_id: number;
            qty: number;
            total_cost: number | null;
        }[];
    }>({
        warehouse_id: warehouseId,
        opening_date: todayStr,
        note: "",
        items: [],
    });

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
        counts[r.id] !== undefined && counts[r.id] !== "";
    const changed = data.rows.filter(
        (r) => isChanged(r) || costOf(r) !== null,
    );

    const visibleRows = useMemo(() => {
        const q = modalSearch.trim().toLowerCase();
        if (q === "") {
            return data.rows;
        }

        return data.rows.filter(
            (r) =>
                r.name.toLowerCase().includes(q) ||
                r.sku.toLowerCase().includes(q) ||
                (r.accurate_code ?? "").toLowerCase().includes(q),
        );
    }, [data.rows, modalSearch]);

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
            opening_date: openingDate,
            items: changed.map((r) => ({
                master_sku_id: r.id,
                qty: qtyOf(r),
                total_cost: showCost ? costOf(r) : null,
            })),
        }));
        form.post("/warehouse/stock/opening", {
            preserveScroll: true,
            onSuccess: () => onClose(),
        });
    };

    return (
        <ModalShell
            title="Persediaan Gudang Awal (Saldo Awal)"
            onClose={onClose}
            onSubmit={submit}
        >
            <p className="text-xs leading-relaxed text-text-muted">
                Catat saldo awal persediaan fisik per gudang. Mutasi ini masuk
                ke kolom <strong>Saldo Awal</strong> pada laporan Nilai
                Persediaan tanpa mengubah stok toko online.
            </p>

            <div className="grid gap-2 sm:grid-cols-2">
                <label className="text-xs font-semibold text-text-primary">
                    Pilih Gudang
                    <select
                        value={warehouseId}
                        onChange={(e) =>
                            switchWarehouse(Number(e.target.value))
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
                <label className="text-xs font-semibold text-text-primary">
                    Tanggal Persediaan Awal
                    <input
                        type="date"
                        max={todayStr}
                        required
                        value={openingDate}
                        onChange={(e) => setOpeningDate(e.target.value)}
                        className={`mt-1 ${fieldClass}`}
                    />
                </label>
            </div>

            <input
                type="search"
                value={modalSearch}
                onChange={(e) => setModalSearch(e.target.value)}
                placeholder="Cari nama barang atau kode..."
                className={fieldClass}
            />

            <div className="overflow-x-auto rounded-xl border border-border-subtle">
                <table className="w-full min-w-[520px] text-xs">
                    <thead className="bg-surface-muted text-text-muted">
                        <tr>
                            <th className="px-3 py-2 text-left font-semibold whitespace-nowrap">
                                Nama Barang
                            </th>
                            <th className="px-3 py-2 text-right font-semibold whitespace-nowrap">
                                Saat Ini
                            </th>
                            <th className="w-28 px-3 py-2 text-right font-semibold whitespace-nowrap">
                                Kts. Awal
                            </th>
                            {showCost && (
                                <th className="w-40 px-3 py-2 text-right font-semibold whitespace-nowrap">
                                    Total Nilai (Rp)
                                </th>
                            )}
                        </tr>
                    </thead>
                    <tbody className="divide-y divide-border-subtle">
                        {visibleRows.map((r) => {
                            const qty = qtyOf(r);
                            const c = costOf(r);
                            const hpp =
                                c !== null && qty > 0
                                    ? Math.round(c / qty)
                                    : null;

                            return (
                                <tr
                                    key={r.id}
                                    className={
                                        isChanged(r) || c !== null
                                            ? "bg-indigo-50/60"
                                            : ""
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
                                            value={counts[r.id] ?? ""}
                                            placeholder={String(current(r))}
                                            onChange={(e) =>
                                                setCounts((prev) => ({
                                                    ...prev,
                                                    [r.id]: e.target.value,
                                                }))
                                            }
                                            className={`text-right tabular-nums ${fieldClass}`}
                                        />
                                    </td>
                                    {showCost && (
                                        <td className="px-3 py-1.5">
                                            <input
                                                type="number"
                                                min={0}
                                                step="0.01"
                                                value={costs[r.id] ?? ""}
                                                placeholder="Rp"
                                                onChange={(e) =>
                                                    setCosts((prev) => ({
                                                        ...prev,
                                                        [r.id]: e.target.value,
                                                    }))
                                                }
                                                className={`text-right tabular-nums ${fieldClass}`}
                                            />
                                            {hpp !== null && (
                                                <p className="mt-0.5 text-right text-[11px] text-emerald-700">
                                                    HPP {formatRupiah(hpp)}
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
                Catatan Saldo Awal
                <input
                    value={form.data.note}
                    onChange={(e) => form.setData("note", e.target.value)}
                    placeholder="Contoh: Persediaan Awal per 16 Des 2026"
                    maxLength={200}
                    className={`mt-1 ${fieldClass}`}
                />
            </label>

            <ErrorLine errors={form.errors} />

            <div className="flex items-center justify-between gap-2">
                <p className="text-xs text-text-muted">
                    {changed.length} barang diisi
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
                        {form.processing
                            ? "Menyimpan..."
                            : "Simpan Persediaan Awal"}
                    </button>
                </div>
            </div>
        </ModalShell>
    );
}

function ImportWarehouseModal({
    warehouses,
    showCost,
    onClose,
}: {
    warehouses: WarehouseInfo[];
    showCost: boolean;
    onClose: () => void;
}) {
    const defaultPusat =
        warehouses.find((w) => w.code === "pusat") ?? warehouses[0];
    const form = useForm<{ file: File | null; warehouse_id: string }>({
        file: null,
        warehouse_id: String(defaultPusat?.id ?? ""),
    });

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        form.post("/warehouse/stock/import-accurate", {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: () => onClose(),
        });
    };

    return (
        <ModalShell
            title="Impor Excel Stok Gudang"
            onClose={onClose}
            onSubmit={submit}
        >
            <p className="text-xs leading-relaxed text-text-muted">
                Unggah file Excel laporan{" "}
                <strong>Kuantitas Barang per Gudang</strong>, laporan{" "}
                <strong>Nilai Persediaan</strong>, atau template CRM.{" "}
                {showCost
                    ? "Total Biaya otomatis menghitung HPP per barang."
                    : "Angka kuantitas akan diperbarui tanpa mengubah HPP."}{" "}
                <strong>
                    Stok toko online (Website, TikTok Shop, Shopee) tidak akan
                    diubah.
                </strong>
            </p>

            <label className="block text-xs font-semibold text-text-primary">
                Gudang Tujuan (khusus jika mengimpor laporan Nilai Persediaan)
                <select
                    value={form.data.warehouse_id}
                    onChange={(e) =>
                        form.setData("warehouse_id", e.target.value)
                    }
                    className={`mt-1 ${fieldClass}`}
                >
                    {warehouses.map((w) => (
                        <option key={w.id} value={w.id}>
                            {w.name}
                        </option>
                    ))}
                </select>
            </label>

            <div className="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-border-subtle bg-surface-muted/50 px-3.5 py-2.5 text-xs">
                <span className="text-text-muted">
                    Butuh format siap isi untuk {warehouses.length} gudang?
                </span>
                <a
                    href="/warehouse/stock/template"
                    className="inline-flex items-center gap-1.5 rounded-lg border border-border-subtle bg-surface px-3 py-1.5 font-semibold text-navy shadow-xs hover:bg-surface-muted"
                >
                    <Download className="h-3.5 w-3.5" />
                    Unduh Template Excel {warehouses.length} Gudang
                </a>
            </div>

            <label className="block rounded-xl border border-dashed border-navy/30 bg-surface-muted/30 p-4 text-center text-xs">
                <Upload className="mx-auto mb-2 h-5 w-5 text-navy" />
                <span className="block font-semibold text-text-primary">
                    {form.data.file
                        ? form.data.file.name
                        : "Pilih file .xlsx atau .csv dari komputer"}
                </span>
                <span className="mt-1 block text-[11px] text-text-muted">
                    Maksimal 10 MB
                </span>
                <input
                    type="file"
                    accept=".xlsx,.csv,.txt"
                    onChange={(e) =>
                        form.setData("file", e.target.files?.[0] ?? null)
                    }
                    className="sr-only"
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
                    disabled={form.processing || !form.data.file}
                    className="rounded-xl bg-navy px-4 py-2 text-xs font-semibold text-white hover:bg-navy-hover disabled:opacity-60"
                >
                    {form.processing
                        ? "Mengimpor..."
                        : "Impor ke Stok Gudang"}
                </button>
            </div>
        </ModalShell>
    );
}

/**
 * Daftarkan barang fisik baru (produk jadi, botol, label, kemasan, atau perlengkapan acara)
 * lengkap dengan stok awal di gudang pilihan.
 */
function NewItemForm({
    warehouses,
    showCost,
    defaultWarehouseId,
    onDone,
}: {
    warehouses?: WarehouseInfo[];
    showCost?: boolean;
    defaultWarehouseId?: number;
    onDone: () => void;
}) {
    const item = useForm({
        name: "",
        accurate_code: "",
        category_name: "Kemasan",
        unit: "PCS",
        is_sellable: false,
        warehouse_id: String(defaultWarehouseId ?? warehouses?.[0]?.id ?? ""),
        initial_qty: "",
        total_cost: "",
        note: "",
    });

    const save = () => {
        item.transform((d) => ({
            ...d,
            warehouse_id: d.warehouse_id ? Number(d.warehouse_id) : null,
            initial_qty: d.initial_qty !== "" ? Number(d.initial_qty) : 0,
            total_cost:
                showCost && d.total_cost !== "" ? Number(d.total_cost) : null,
        }));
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
        <div className="space-y-2.5 rounded-xl border border-navy/20 bg-surface-muted/60 p-3.5">
            <p className="text-xs font-semibold text-text-primary">
                Detail barang baru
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
                    placeholder="Kode Barang (opsional)"
                    maxLength={64}
                    aria-label="Kode Barang"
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

            <div className="grid gap-2 sm:grid-cols-3">
                <label className="text-[11px] font-semibold text-text-muted">
                    Kategori
                    <select
                        value={item.data.category_name}
                        onChange={(e) =>
                            item.setData("category_name", e.target.value)
                        }
                        className={`mt-1 ${fieldClass}`}
                    >
                        <option value="Kemasan">
                            Kemasan / Botol / Label
                        </option>
                        <option value="Skincare">Produk Jadi Skincare</option>
                        <option value="Haircare">Produk Jadi Haircare</option>
                        <option value="Acara">Perlengkapan Acara</option>
                        <option value="Umum">Lainnya / Umum</option>
                    </select>
                </label>

                {warehouses && warehouses.length > 0 && (
                    <label className="text-[11px] font-semibold text-text-muted">
                        Masukkan ke Gudang
                        <select
                            value={item.data.warehouse_id}
                            onChange={(e) =>
                                item.setData("warehouse_id", e.target.value)
                            }
                            className={`mt-1 ${fieldClass}`}
                        >
                            {warehouses.map((w) => (
                                <option key={w.id} value={w.id}>
                                    {w.name}
                                </option>
                            ))}
                        </select>
                    </label>
                )}

                <label className="text-[11px] font-semibold text-text-muted">
                    Stok Awal (pcs)
                    <input
                        type="number"
                        min={0}
                        value={item.data.initial_qty}
                        onChange={(e) =>
                            item.setData("initial_qty", e.target.value)
                        }
                        placeholder="0"
                        aria-label="Stok awal"
                        className={`mt-1 text-right tabular-nums ${fieldClass}`}
                    />
                </label>
            </div>

            {showCost && (
                <div className="grid gap-2 sm:grid-cols-2">
                    <label className="text-[11px] font-semibold text-text-muted">
                        Total Biaya Awal (Rp, khusus Owner)
                        <input
                            type="number"
                            min={0}
                            step="0.01"
                            value={item.data.total_cost}
                            onChange={(e) =>
                                item.setData("total_cost", e.target.value)
                            }
                            placeholder="Opsional, otomatis hitung HPP"
                            className={`mt-1 text-right tabular-nums ${fieldClass}`}
                        />
                    </label>
                    <label className="text-[11px] font-semibold text-text-muted">
                        Catatan
                        <input
                            value={item.data.note}
                            onChange={(e) =>
                                item.setData("note", e.target.value)
                            }
                            placeholder="Contoh: saldo awal Lt.4"
                            maxLength={200}
                            className={`mt-1 ${fieldClass}`}
                        />
                    </label>
                </div>
            )}

            <label className="flex items-center gap-2 text-xs text-text-primary">
                <input
                    type="checkbox"
                    checked={item.data.is_sellable}
                    onChange={(e) => {
                        const checked = e.target.checked;
                        item.setData((prev) => ({
                            ...prev,
                            is_sellable: checked,
                            category_name:
                                checked && prev.category_name === "Kemasan"
                                    ? "Skincare"
                                    : !checked &&
                                        prev.category_name === "Skincare"
                                      ? "Kemasan"
                                      : prev.category_name,
                        }));
                    }}
                />
                Barang ini produk siap jual. Kosongkan untuk botol, box, label,
                atau bahan kemasan.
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
                    {item.processing ? "Menyimpan..." : "Simpan Barang"}
                </button>
            </div>
        </div>
    );
}
