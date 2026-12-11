import { Link, router, useForm } from "@inertiajs/react";
import {
    CheckCircle2,
    Clock,
    Plus,
    ShoppingBag,
    Store,
    Tent,
    X,
    XCircle,
} from "lucide-react";
import { useMemo, useState } from "react";
import { SectionCard } from "@/components/ui";
import { formatDateTime, formatRupiah } from "@/lib/format";
import type { WarehouseInfo } from "./warehouse-stock-panel";

export type CheckoutRow = {
    id: number;
    checkout_number: string;
    order_id: number | null;
    buyer_name: string;
    buyer_phone: string | null;
    warehouse: string | null;
    warehouse_code: string | null;
    status: "menunggu" | "selesai" | "batal";
    status_label: string;
    note: string | null;
    total_qty: number;
    total_amount: number;
    created_by: string | null;
    created_at: string | null;
    completed_by: string | null;
    completed_at: string | null;
    cancelled_by: string | null;
    cancelled_at: string | null;
    items: {
        name: string;
        sku: string | null;
        qty: number;
        unit_price: number;
        line_total: number;
    }[];
};

export type CheckoutSku = {
    id: number;
    sku: string;
    name: string;
    price: number;
    is_bundle: boolean;
    stock: Record<string, number>;
};

export type CheckoutData = {
    checkouts: CheckoutRow[];
    skus: CheckoutSku[];
    counts: Partial<Record<CheckoutRow["status"], number>>;
};

type Filter = CheckoutRow["status"];

const FILTERS: { key: Filter; label: string }[] = [
    { key: "menunggu", label: "Menunggu gudang" },
    { key: "selesai", label: "Selesai" },
    { key: "batal", label: "Dibatalkan" },
];

const STATUS_STYLE: Record<Filter, string> = {
    menunggu: "border-amber-200 bg-amber-50 text-amber-800",
    selesai: "border-emerald-200 bg-emerald-50 text-emerald-700",
    batal: "border-slate-200 bg-slate-50 text-slate-600",
};

function WarehouseBadge({
    code,
    name,
}: {
    code: string | null;
    name: string | null;
}) {
    const Icon = code === "event" ? Tent : Store;

    return (
        <span className="inline-flex items-center gap-1 rounded-full border border-border-subtle bg-surface-muted px-2 py-0.5 text-[11px] font-semibold text-navy">
            <Icon className="h-3 w-3" />
            {name ?? "Gudang"}
        </span>
    );
}

export function CheckoutPanel({
    data,
    warehouses,
    canCheckout,
}: {
    data: CheckoutData;
    warehouses: WarehouseInfo[];
    canCheckout: boolean;
}) {
    const [filter, setFilter] = useState<Filter>("menunggu");
    const [creating, setCreating] = useState(false);
    const [busy, setBusy] = useState<string | null>(null);

    const rows = data.checkouts.filter((c) => c.status === filter);

    const act = (c: CheckoutRow, action: "complete" | "cancel") => {
        const question =
            action === "complete"
                ? `Barang untuk ${c.buyer_name} sudah disiapkan dan keluar dari gudang?`
                : `Batalkan checkout ${c.checkout_number}? Stok akan kembali ke ${c.warehouse}.`;
        if (!window.confirm(question)) {
            return;
        }
        router.post(
            `/warehouse/checkouts/${c.id}/${action}`,
            {},
            {
                preserveScroll: true,
                onStart: () => setBusy(`${action}-${c.id}`),
                onFinish: () => setBusy(null),
            },
        );
    };

    return (
        <SectionCard
            title="Checkout barang"
            subtitle="Rekap pembelian per pembeli. Stok gudang ditahan saat checkout dibuat, lalu bagian gudang menandai Selesai setelah barang disiapkan."
            action={
                canCheckout ? (
                    <button
                        type="button"
                        onClick={() => setCreating(true)}
                        className="inline-flex h-9 items-center gap-1.5 rounded-lg bg-navy px-3 text-[13px] font-medium text-white hover:bg-navy-hover"
                    >
                        <Plus className="h-3.5 w-3.5" />
                        Buat checkout
                    </button>
                ) : undefined
            }
        >
            <div className="mb-3 flex flex-wrap gap-2">
                {FILTERS.map((f) => (
                    <button
                        key={f.key}
                        type="button"
                        onClick={() => setFilter(f.key)}
                        className={`rounded-full border px-3 py-1 text-xs font-semibold ${
                            filter === f.key
                                ? "border-navy bg-navy text-white"
                                : "border-border-subtle text-text-primary hover:bg-surface-muted"
                        }`}
                    >
                        {f.label} · {data.counts[f.key] ?? 0}
                    </button>
                ))}
            </div>

            {rows.length === 0 ? (
                <div className="rounded-xl border border-dashed border-border-subtle px-4 py-8 text-center text-xs text-text-muted">
                    <ShoppingBag className="mx-auto mb-2 h-5 w-5" />
                    {filter === "menunggu"
                        ? "Tidak ada checkout yang menunggu gudang."
                        : "Belum ada data."}
                </div>
            ) : (
                <ul className="space-y-2.5">
                    {rows.map((c) => (
                        <li
                            key={c.id}
                            className="rounded-xl border border-border-subtle p-3.5"
                        >
                            <div className="flex flex-wrap items-start justify-between gap-2">
                                <div className="min-w-0">
                                    <div className="flex flex-wrap items-center gap-2">
                                        <p className="text-sm font-semibold text-text-primary">
                                            {c.buyer_name}
                                        </p>
                                        <WarehouseBadge
                                            code={c.warehouse_code}
                                            name={c.warehouse}
                                        />
                                        <span
                                            className={`rounded-full border px-2 py-0.5 text-[11px] font-semibold ${STATUS_STYLE[c.status]}`}
                                        >
                                            {c.status_label}
                                        </span>
                                    </div>
                                    <p className="mt-0.5 text-[11px] text-text-muted">
                                        {c.checkout_number}
                                        {c.buyer_phone
                                            ? ` · ${c.buyer_phone}`
                                            : ""}{" "}
                                        · dibuat {c.created_by ?? "-"},{" "}
                                        {formatDateTime(c.created_at)}
                                        {c.order_id && (
                                            <>
                                                {" · "}
                                                <Link
                                                    href={`/orders/${c.order_id}`}
                                                    className="font-semibold text-navy hover:underline"
                                                >
                                                    Lihat di Pesanan
                                                </Link>
                                            </>
                                        )}
                                    </p>
                                </div>
                                <div className="text-right">
                                    <p className="text-sm font-bold tabular-nums text-navy">
                                        {formatRupiah(c.total_amount)}
                                    </p>
                                    <p className="text-[11px] tabular-nums text-text-muted">
                                        {c.total_qty} pcs
                                    </p>
                                </div>
                            </div>

                            <ul className="mt-2 space-y-0.5 text-xs text-text-primary">
                                {c.items.map((it, i) => (
                                    <li
                                        key={i}
                                        className="flex justify-between gap-2"
                                    >
                                        <span className="min-w-0 truncate">
                                            {it.qty}x {it.name}
                                        </span>
                                        <span className="shrink-0 tabular-nums text-text-muted">
                                            {formatRupiah(it.line_total)}
                                        </span>
                                    </li>
                                ))}
                            </ul>
                            {c.note && (
                                <p className="mt-1.5 text-[11px] text-text-muted">
                                    Catatan: {c.note}
                                </p>
                            )}

                            {c.status === "selesai" && (
                                <p className="mt-2 inline-flex items-center gap-1 text-[11px] font-medium text-emerald-700">
                                    <CheckCircle2 className="h-3.5 w-3.5" />
                                    Selesai oleh {c.completed_by ?? "-"},{" "}
                                    {formatDateTime(c.completed_at)}
                                </p>
                            )}
                            {c.status === "batal" && (
                                <p className="mt-2 inline-flex items-center gap-1 text-[11px] font-medium text-slate-600">
                                    <XCircle className="h-3.5 w-3.5" />
                                    Dibatalkan oleh {c.cancelled_by ??
                                        "-"}, {formatDateTime(c.cancelled_at)}
                                </p>
                            )}

                            {c.status === "menunggu" && canCheckout && (
                                <div className="mt-3 flex flex-wrap justify-end gap-2">
                                    <button
                                        type="button"
                                        disabled={busy !== null}
                                        onClick={() => act(c, "cancel")}
                                        className="rounded-lg border border-border-subtle px-3 py-1.5 text-xs font-semibold text-text-muted hover:text-rose-700 disabled:opacity-60"
                                    >
                                        Batalkan
                                    </button>
                                    <button
                                        type="button"
                                        disabled={busy !== null}
                                        onClick={() => act(c, "complete")}
                                        className="inline-flex items-center gap-1 rounded-lg bg-emerald-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-emerald-700 disabled:opacity-60"
                                    >
                                        <CheckCircle2 className="h-3.5 w-3.5" />
                                        {busy === `complete-${c.id}`
                                            ? "Menyimpan..."
                                            : "Selesai"}
                                    </button>
                                </div>
                            )}
                            {c.status === "menunggu" && !canCheckout && (
                                <p className="mt-2 inline-flex items-center gap-1 text-[11px] text-amber-700">
                                    <Clock className="h-3.5 w-3.5" />
                                    Menunggu bagian gudang
                                </p>
                            )}
                        </li>
                    ))}
                </ul>
            )}

            {creating && (
                <CreateCheckoutModal
                    skus={data.skus}
                    warehouses={warehouses}
                    onClose={() => setCreating(false)}
                />
            )}
        </SectionCard>
    );
}

const fieldClass =
    "h-9 w-full rounded-lg border border-border-subtle bg-surface px-2.5 text-xs outline-none focus:border-navy";

type ItemRow = { master_sku_id: number; qty: number; unit_price: number };

function CreateCheckoutModal({
    skus,
    warehouses,
    onClose,
}: {
    skus: CheckoutSku[];
    warehouses: WarehouseInfo[];
    onClose: () => void;
}) {
    const first = skus[0];
    const form = useForm<{
        warehouse_id: number;
        buyer_name: string;
        buyer_phone: string;
        note: string;
        items: ItemRow[];
    }>({
        warehouse_id: warehouses[0]?.id ?? 0,
        buyer_name: "",
        buyer_phone: "",
        note: "",
        items: first
            ? [{ master_sku_id: first.id, qty: 1, unit_price: first.price }]
            : [],
    });

    const warehouse = warehouses.find((w) => w.id === form.data.warehouse_id);
    const skuById = useMemo(() => new Map(skus.map((s) => [s.id, s])), [skus]);
    const stockOf = (id: number) =>
        warehouse ? (skuById.get(id)?.stock[warehouse.code] ?? 0) : 0;

    const setItem = (idx: number, patch: Partial<ItemRow>) =>
        form.setData(
            "items",
            form.data.items.map((it, i) =>
                i === idx ? { ...it, ...patch } : it,
            ),
        );

    const total = form.data.items.reduce(
        (sum, it) => sum + it.qty * it.unit_price,
        0,
    );
    const pcs = form.data.items.reduce((sum, it) => sum + it.qty, 0);
    const over = form.data.items.some(
        (it) => it.qty > stockOf(it.master_sku_id),
    );
    const firstError = Object.values(form.errors)[0];

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        form.post("/warehouse/checkouts", {
            preserveScroll: true,
            onSuccess: () => onClose(),
        });
    };

    return (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/50 p-4">
            <form
                onSubmit={submit}
                className="max-h-[90dvh] w-full max-w-2xl space-y-4 overflow-y-auto rounded-2xl border border-border-subtle bg-surface p-5 shadow-xl sm:p-6"
            >
                <div className="flex items-center justify-between border-b border-border-subtle pb-3">
                    <h2 className="text-base font-semibold text-text-primary">
                        Buat checkout barang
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

                <div className="grid gap-3 sm:grid-cols-2">
                    <label className="text-xs font-semibold text-text-primary">
                        Nama pembeli *
                        <input
                            required
                            value={form.data.buyer_name}
                            onChange={(e) =>
                                form.setData("buyer_name", e.target.value)
                            }
                            maxLength={120}
                            placeholder="Contoh: Ibu Rina"
                            className={`mt-1 ${fieldClass}`}
                        />
                    </label>
                    <label className="text-xs font-semibold text-text-primary">
                        No. HP pembeli
                        <input
                            value={form.data.buyer_phone}
                            onChange={(e) =>
                                form.setData("buyer_phone", e.target.value)
                            }
                            maxLength={40}
                            inputMode="tel"
                            className={`mt-1 ${fieldClass}`}
                        />
                    </label>
                </div>

                <div>
                    <p className="mb-1 text-xs font-semibold text-text-primary">
                        Dari gudang *
                    </p>
                    <div className="flex flex-wrap gap-2">
                        {warehouses.map((w) => (
                            <button
                                key={w.id}
                                type="button"
                                onClick={() =>
                                    form.setData("warehouse_id", w.id)
                                }
                                className={`inline-flex items-center gap-1.5 rounded-lg border px-3 py-1.5 text-xs font-semibold ${
                                    w.id === form.data.warehouse_id
                                        ? "border-navy bg-navy text-white"
                                        : "border-border-subtle text-text-primary hover:bg-surface-muted"
                                }`}
                            >
                                {w.code === "event" ? (
                                    <Tent className="h-3.5 w-3.5" />
                                ) : (
                                    <Store className="h-3.5 w-3.5" />
                                )}
                                {w.name}
                            </button>
                        ))}
                    </div>
                </div>

                <div className="space-y-2">
                    <div className="hidden grid-cols-[1fr_5rem_7rem_2rem] gap-2 text-[11px] font-semibold text-text-muted sm:grid">
                        <span>Barang</span>
                        <span>Jumlah</span>
                        <span>Harga satuan</span>
                        <span />
                    </div>
                    {form.data.items.map((it, idx) => {
                        const have = stockOf(it.master_sku_id);

                        return (
                            <div key={idx}>
                                <div className="grid grid-cols-[1fr_5rem_7rem_2rem] items-center gap-2">
                                    <select
                                        value={it.master_sku_id}
                                        onChange={(e) => {
                                            const s = skuById.get(
                                                Number(e.target.value),
                                            );
                                            setItem(idx, {
                                                master_sku_id: Number(
                                                    e.target.value,
                                                ),
                                                unit_price: s?.price ?? 0,
                                            });
                                        }}
                                        aria-label="Barang"
                                        className={fieldClass}
                                    >
                                        {skus.map((s) => (
                                            <option key={s.id} value={s.id}>
                                                {s.name} · stok{" "}
                                                {warehouse
                                                    ? (s.stock[
                                                          warehouse.code
                                                      ] ?? 0)
                                                    : 0}
                                            </option>
                                        ))}
                                    </select>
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
                                        className={`text-right tabular-nums ${fieldClass}`}
                                    />
                                    <input
                                        type="number"
                                        min={0}
                                        value={it.unit_price}
                                        onChange={(e) =>
                                            setItem(idx, {
                                                unit_price: Math.max(
                                                    0,
                                                    Number(e.target.value) || 0,
                                                ),
                                            })
                                        }
                                        aria-label="Harga satuan"
                                        className={`text-right tabular-nums ${fieldClass}`}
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
                                {it.qty > have && (
                                    <p className="mt-1 text-[11px] text-rose-700">
                                        Stok di {warehouse?.name} hanya {have}.
                                    </p>
                                )}
                            </div>
                        );
                    })}
                    {first && (
                        <button
                            type="button"
                            onClick={() =>
                                form.setData("items", [
                                    ...form.data.items,
                                    {
                                        master_sku_id: first.id,
                                        qty: 1,
                                        unit_price: first.price,
                                    },
                                ])
                            }
                            className="inline-flex items-center gap-1 text-xs font-semibold text-navy"
                        >
                            <Plus className="h-3.5 w-3.5" />
                            Tambah barang
                        </button>
                    )}
                </div>

                <label className="block text-xs font-semibold text-text-primary">
                    Catatan
                    <input
                        value={form.data.note}
                        onChange={(e) => form.setData("note", e.target.value)}
                        maxLength={300}
                        placeholder="Contoh: diambil langsung di kantor"
                        className={`mt-1 ${fieldClass}`}
                    />
                </label>

                {firstError && (
                    <p className="rounded-lg bg-rose-50 px-3 py-2 text-xs font-medium text-rose-700">
                        {firstError}
                    </p>
                )}

                <div className="flex flex-wrap items-center justify-between gap-3 border-t border-border-subtle pt-3">
                    <div>
                        <p className="text-[11px] text-text-muted">
                            Total · {pcs} pcs
                        </p>
                        <p className="text-lg font-bold tabular-nums text-navy">
                            {formatRupiah(total)}
                        </p>
                    </div>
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
                            disabled={
                                form.processing ||
                                over ||
                                form.data.items.length === 0
                            }
                            className="rounded-xl bg-navy px-4 py-2 text-xs font-semibold text-white hover:bg-navy-hover disabled:opacity-60"
                        >
                            {form.processing
                                ? "Menyimpan..."
                                : "Simpan checkout"}
                        </button>
                    </div>
                </div>
            </form>
        </div>
    );
}
