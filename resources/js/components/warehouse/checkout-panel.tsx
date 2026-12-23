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
import type { BoothEventRow } from "./event-panel";

export type CheckoutRow = {
    id: number;
    checkout_number: string;
    order_id: number | null;
    buyer_name: string;
    buyer_phone: string | null;
    warehouse: string | null;
    warehouse_code: string | null;
    event_id: number | null;
    event: string | null;
    payment_method: string | null;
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

export type CheckoutData = {
    checkouts: CheckoutRow[];
    counts: Partial<Record<CheckoutRow["status"], number>>;
};

type Filter = CheckoutRow["status"];

const FILTERS: { key: Filter; label: string }[] = [
    { key: "menunggu", label: "Menunggu konfirmasi" },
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
    events,
    canCheckout,
}: {
    data: CheckoutData;
    events: BoothEventRow[];
    canCheckout: boolean;
}) {
    const running = events.filter((e) => e.status === "berjalan");
    const [filter, setFilter] = useState<Filter>("menunggu");
    const [creating, setCreating] = useState(false);
    const [busy, setBusy] = useState<string | null>(null);

    const rows = data.checkouts.filter((c) => c.status === filter);

    const act = (c: CheckoutRow, action: "complete" | "cancel") => {
        const question =
            action === "complete"
                ? `Konfirmasi COD untuk ${c.buyer_name}? Barang sudah diserahkan dan uang ${formatRupiah(c.total_amount)} sudah diterima.`
                : `Batalkan checkout ${c.checkout_number}? Stok akan kembali ke ${c.event ? `acara ${c.event}` : c.warehouse}.`;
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
            subtitle="Checkout COD di acara. Stok acara ditahan saat checkout dibuat. Setelah barang diserahkan dan uang diterima, bagian gudang menekan Konfirmasi COD sehingga pesanan Selesai dan masuk omzet."
            action={
                canCheckout ? (
                    <button
                        type="button"
                        disabled={running.length === 0}
                        title={
                            running.length === 0
                                ? "Belum ada acara yang berjalan"
                                : undefined
                        }
                        onClick={() => setCreating(true)}
                        className="inline-flex h-9 items-center gap-1.5 rounded-lg bg-navy px-3 text-[13px] font-medium text-white hover:bg-navy-hover disabled:opacity-50"
                    >
                        <Plus className="h-3.5 w-3.5" />
                        Buat checkout
                    </button>
                ) : undefined
            }
        >
            {canCheckout && running.length === 0 && (
                <p className="mb-3 rounded-lg bg-amber-50 px-3 py-2 text-xs font-medium text-amber-800">
                    Belum ada acara yang berjalan. Checkout COD bisa dibuat
                    setelah Owner membuat acara, menginput stok acara, lalu
                    menekan Mulai acara di tab Acara event.
                </p>
            )}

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
                        ? "Tidak ada checkout yang menunggu konfirmasi."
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
                                            name={
                                                c.event
                                                    ? `Acara ${c.event}`
                                                    : c.warehouse
                                            }
                                        />
                                        {c.payment_method === "cod" && (
                                            <span className="rounded-full border border-sky-200 bg-sky-50 px-2 py-0.5 text-[11px] font-semibold text-sky-700">
                                                COD
                                            </span>
                                        )}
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

                            <p className="mt-2 text-[11px] font-semibold text-text-muted">
                                List barang
                            </p>
                            <ul className="mt-0.5 space-y-0.5 text-xs text-text-primary">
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
                                    {c.payment_method === "cod"
                                        ? "COD dikonfirmasi"
                                        : "Selesai"}{" "}
                                    oleh {c.completed_by ?? "-"},{" "}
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
                                            : "Konfirmasi COD"}
                                    </button>
                                </div>
                            )}
                            {c.status === "menunggu" && !canCheckout && (
                                <p className="mt-2 inline-flex items-center gap-1 text-[11px] text-amber-700">
                                    <Clock className="h-3.5 w-3.5" />
                                    Menunggu konfirmasi bagian gudang
                                </p>
                            )}
                        </li>
                    ))}
                </ul>
            )}

            {creating && (
                <CreateCheckoutModal
                    events={running}
                    onClose={() => setCreating(false)}
                />
            )}
        </SectionCard>
    );
}

const fieldClass =
    "h-9 w-full rounded-lg border border-border-subtle bg-surface px-2.5 text-[14px] sm:text-[13px] outline-none focus:border-navy";

type ItemRow = { master_sku_id: number; qty: number; unit_price: number };

function CreateCheckoutModal({
    events,
    onClose,
}: {
    events: BoothEventRow[];
    onClose: () => void;
}) {
    const firstItem = (e: BoothEventRow | undefined) =>
        e?.items.find((i) => i.remaining > 0);
    const start = events[0];
    const startItem = firstItem(start);
    const form = useForm<{
        booth_event_id: number;
        buyer_name: string;
        buyer_phone: string;
        note: string;
        items: ItemRow[];
    }>({
        booth_event_id: start?.id ?? 0,
        buyer_name: "",
        buyer_phone: "",
        note: "",
        items: startItem
            ? [
                  {
                      master_sku_id: startItem.master_sku_id,
                      qty: 1,
                      unit_price: startItem.price,
                  },
              ]
            : [],
    });

    const event = events.find((e) => e.id === form.data.booth_event_id);
    const itemById = useMemo(
        () => new Map((event?.items ?? []).map((i) => [i.master_sku_id, i])),
        [event],
    );
    const remainingOf = (id: number) => itemById.get(id)?.remaining ?? 0;
    const choices = (event?.items ?? []).filter((i) => i.remaining > 0);

    const pickEvent = (id: number) => {
        const next = events.find((e) => e.id === id);
        const item = firstItem(next);
        form.setData({
            ...form.data,
            booth_event_id: id,
            items: item
                ? [
                      {
                          master_sku_id: item.master_sku_id,
                          qty: 1,
                          unit_price: item.price,
                      },
                  ]
                : [],
        });
    };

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
        (it) => it.qty > remainingOf(it.master_sku_id),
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
        <div
            role="dialog"
            aria-modal="true"
            aria-label="Buat checkout COD"
            className="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/50 p-4"
        >
            <form
                onSubmit={submit}
                className="max-h-[90dvh] w-full max-w-2xl space-y-4 overflow-y-auto rounded-[12px] border border-border-subtle bg-surface p-5 shadow-lg sm:p-6"
            >
                <div className="flex items-center justify-between border-b border-border-subtle pb-3">
                    <h2 className="text-base font-semibold text-text-primary">
                        Buat checkout COD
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

                <div>
                    <p className="mb-1 text-xs font-semibold text-text-primary">
                        Acara *
                    </p>
                    <div className="flex flex-wrap gap-2">
                        {events.map((e) => (
                            <button
                                key={e.id}
                                type="button"
                                onClick={() => pickEvent(e.id)}
                                className={`inline-flex items-center gap-1.5 rounded-lg border px-3 py-1.5 text-xs font-semibold ${
                                    e.id === form.data.booth_event_id
                                        ? "border-navy bg-navy text-white"
                                        : "border-border-subtle text-text-primary hover:bg-surface-muted"
                                }`}
                            >
                                <Tent className="h-3.5 w-3.5" />
                                {e.name}
                            </button>
                        ))}
                    </div>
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

                <div className="space-y-2">
                    <p className="text-xs font-semibold text-text-primary">
                        List barang *
                    </p>
                    {choices.length === 0 && (
                        <p className="rounded-lg bg-amber-50 px-3 py-2 text-xs font-medium text-amber-800">
                            Stok acara ini sudah habis. Owner bisa menambah stok
                            acara di tab Acara event.
                        </p>
                    )}
                    <div className="hidden grid-cols-[1fr_5rem_7rem_2rem] gap-2 text-[11px] font-semibold text-text-muted sm:grid">
                        <span>Barang</span>
                        <span>Jumlah</span>
                        <span>Harga satuan</span>
                        <span />
                    </div>
                    {form.data.items.map((it, idx) => {
                        const have = remainingOf(it.master_sku_id);

                        return (
                            <div key={idx}>
                                <div className="grid grid-cols-[1fr_1fr_auto] items-center gap-2 sm:grid-cols-[1fr_5rem_7rem_2rem]">
                                    <select
                                        value={it.master_sku_id}
                                        onChange={(e) => {
                                            const item = itemById.get(
                                                Number(e.target.value),
                                            );
                                            setItem(idx, {
                                                master_sku_id: Number(
                                                    e.target.value,
                                                ),
                                                unit_price: item?.price ?? 0,
                                            });
                                        }}
                                        aria-label="Barang"
                                        className={`col-span-3 sm:col-span-1 ${fieldClass}`}
                                    >
                                        {choices.map((i) => (
                                            <option
                                                key={i.master_sku_id}
                                                value={i.master_sku_id}
                                            >
                                                {i.name} · sisa {i.remaining}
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
                                        Sisa stok acara hanya {have}.
                                    </p>
                                )}
                            </div>
                        );
                    })}
                    {choices.length > 0 && (
                        <button
                            type="button"
                            onClick={() => {
                                const next =
                                    choices.find(
                                        (c) =>
                                            !form.data.items.some(
                                                (i) =>
                                                    i.master_sku_id ===
                                                    c.master_sku_id,
                                            ),
                                    ) ?? choices[0];
                                form.setData("items", [
                                    ...form.data.items,
                                    {
                                        master_sku_id: next.master_sku_id,
                                        qty: 1,
                                        unit_price: next.price,
                                    },
                                ]);
                            }}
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
                        className={`mt-1 ${fieldClass}`}
                    />
                </label>

                <p className="rounded-lg bg-sky-50 px-3 py-2 text-[11px] font-medium text-sky-800">
                    Pembayaran COD. Pesanan baru masuk omzet setelah bagian
                    gudang menekan Konfirmasi COD.
                </p>

                {firstError && (
                    <p className="rounded-lg bg-rose-50 px-3 py-2 text-xs font-medium text-rose-700">
                        {firstError}
                    </p>
                )}

                <div className="flex flex-wrap items-center justify-between gap-3 border-t border-border-subtle pt-3">
                    <div>
                        <p className="text-[11px] text-text-muted">
                            Total COD · {pcs} pcs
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
