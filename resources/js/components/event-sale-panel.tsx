import { useForm } from "@inertiajs/react";
import { CalendarHeart, Minus, Plus, Trash2 } from "lucide-react";
import { useMemo } from "react";
import { SidePanel } from "@/components/side-panel";

export type EventSkuOption = {
    id: number;
    sku: string;
    accurate_code?: string | null;
    name: string;
    unit?: string | null;
    price: number;
    stock_on_hand: number;
    /** Stok Gudang Event. Penjualan event memotong gudang ini. */
    event_stock?: number;
    is_sellable?: boolean;
};

type Row = {
    master_sku_id: number;
    qty: number;
    unit_price: number;
    discount_amount: number;
};

const EVENT_NAME_KEY = "junso.event.lastName";
const PAYMENT_METHODS = [
    "Tunai",
    "QRIS",
    "Transfer Bank",
    "Kartu Debit/Kredit",
    "E-wallet",
];

const rupiah = (n: number) =>
    new Intl.NumberFormat("id-ID", {
        style: "currency",
        currency: "IDR",
        maximumFractionDigits: 0,
    }).format(n);

const inputCls =
    "w-full rounded-xl border border-border-subtle bg-surface px-3 py-2 text-sm outline-none focus:border-navy";
const labelCls = "mb-1 block text-xs font-semibold text-text-primary";

/**
 * Input penjualan Event / Acara Offline untuk karyawan jaga booth.
 * Kanal selalu Event dan stok gudang langsung terpotong saat disimpan.
 */
export function EventSalePanel({
    skus,
    onClose,
}: {
    skus: EventSkuOption[];
    onClose: () => void;
}) {
    const options = useMemo(
        () => skus.filter((s) => s.is_sellable !== false),
        [skus],
    );
    const first = options[0];

    const form = useForm<{
        event_name: string;
        payment_method: string;
        buyer_name: string;
        buyer_phone: string;
        notes: string;
        discount_amount: number;
        items: Row[];
    }>({
        event_name:
            typeof window !== "undefined"
                ? (window.localStorage.getItem(EVENT_NAME_KEY) ?? "")
                : "",
        payment_method: "Tunai",
        buyer_name: "",
        buyer_phone: "",
        notes: "",
        discount_amount: 0,
        items: first
            ? [
                  {
                      master_sku_id: first.id,
                      qty: 1,
                      unit_price: first.price,
                      discount_amount: 0,
                  },
              ]
            : [],
    });

    const skuById = useMemo(
        () => new Map(options.map((s) => [s.id, s])),
        [options],
    );

    const update = (idx: number, patch: Partial<Row>) =>
        form.setData(
            "items",
            form.data.items.map((r, i) => (i === idx ? { ...r, ...patch } : r)),
        );

    const addRow = () => {
        const used = new Set(form.data.items.map((r) => r.master_sku_id));
        const next = options.find((s) => !used.has(s.id)) ?? first;

        if (!next) {
            return;
        }

        form.setData("items", [
            ...form.data.items,
            {
                master_sku_id: next.id,
                qty: 1,
                unit_price: next.price,
                discount_amount: 0,
            },
        ]);
    };

    const subtotal = form.data.items.reduce(
        (sum, r) =>
            sum + Math.max(0, r.qty * r.unit_price - (r.discount_amount || 0)),
        0,
    );
    const total = Math.max(0, subtotal - (form.data.discount_amount || 0));
    const pcs = form.data.items.reduce((sum, r) => sum + r.qty, 0);
    const shortages = form.data.items.filter((r) => {
        const sku = skuById.get(r.master_sku_id);

        return sku !== undefined && r.qty > eventStock(sku);
    });

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        window.localStorage.setItem(EVENT_NAME_KEY, form.data.event_name);
        form.post("/orders/event", {
            preserveScroll: true,
            onSuccess: () => onClose(),
        });
    };

    const firstError = Object.values(form.errors)[0];

    return (
        <SidePanel
            title={
                <span
                    className="flex items-center gap-2"
                    aria-label="Input Penjualan Event"
                >
                    <CalendarHeart className="h-4 w-4 text-navy" />
                    Input Penjualan Event
                </span>
            }
            description="Kanal Event / Acara Offline. Stok Gudang Event langsung terpotong saat disimpan."
            onClose={onClose}
            width="34rem"
        >
            {options.length === 0 ? (
                <p className="rounded-xl border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900">
                    Belum ada produk jual yang aktif. Minta Owner menandai
                    produk sebagai produk jual di Stok Gudang.
                </p>
            ) : (
                <form onSubmit={submit} className="space-y-4">
                    <div>
                        <label className={labelCls} htmlFor="event_name">
                            Nama acara atau booth *
                        </label>
                        <input
                            id="event_name"
                            required
                            value={form.data.event_name}
                            onChange={(e) =>
                                form.setData("event_name", e.target.value)
                            }
                            placeholder="mis. Bazaar Kemang, Booth A12"
                            className={inputCls}
                        />
                    </div>

                    <section className="space-y-2.5 rounded-2xl border border-border-subtle bg-surface-muted/40 p-3">
                        <div className="flex items-center justify-between gap-2">
                            <h3 className="text-xs font-semibold text-text-primary">
                                Produk terjual
                            </h3>
                            <button
                                type="button"
                                onClick={addRow}
                                className="inline-flex items-center gap-1 rounded-lg border border-navy/20 bg-surface px-2.5 py-1 text-xs font-semibold text-navy hover:bg-navy hover:text-white"
                            >
                                <Plus className="h-3.5 w-3.5" />
                                Tambah produk
                            </button>
                        </div>

                        {form.data.items.map((row, idx) => {
                            const sku = skuById.get(row.master_sku_id);
                            const short =
                                sku !== undefined && row.qty > eventStock(sku);

                            return (
                                <div
                                    key={idx}
                                    className="space-y-2 rounded-xl border border-border-subtle bg-surface p-2.5"
                                >
                                    <div className="flex items-start gap-2">
                                        <select
                                            aria-label="Produk"
                                            value={row.master_sku_id}
                                            onChange={(e) => {
                                                const picked = skuById.get(
                                                    Number(e.target.value),
                                                );
                                                update(idx, {
                                                    master_sku_id: Number(
                                                        e.target.value,
                                                    ),
                                                    unit_price:
                                                        picked?.price ?? 0,
                                                });
                                            }}
                                            className="min-w-0 flex-1 rounded-lg border border-border-subtle bg-surface px-2.5 py-2 text-sm outline-none focus:border-navy"
                                        >
                                            {options.map((s) => (
                                                <option key={s.id} value={s.id}>
                                                    {s.name} · stok event{" "}
                                                    {eventStock(s)}
                                                </option>
                                            ))}
                                        </select>
                                        <button
                                            type="button"
                                            disabled={
                                                form.data.items.length <= 1
                                            }
                                            onClick={() =>
                                                form.setData(
                                                    "items",
                                                    form.data.items.filter(
                                                        (_, i) => i !== idx,
                                                    ),
                                                )
                                            }
                                            aria-label="Hapus produk"
                                            className="inline-flex h-9 w-9 shrink-0 items-center justify-center rounded-lg border border-border-subtle text-text-muted hover:border-rose-200 hover:bg-rose-50 hover:text-rose-700 disabled:opacity-35"
                                        >
                                            <Trash2 className="h-4 w-4" />
                                        </button>
                                    </div>
                                    <div className="grid grid-cols-[auto_1fr_1fr] items-end gap-2">
                                        <div>
                                            <span className="mb-1 block text-[11px] font-semibold text-text-muted">
                                                Jumlah
                                            </span>
                                            <div className="flex items-center rounded-lg border border-border-subtle">
                                                <button
                                                    type="button"
                                                    aria-label="Kurangi"
                                                    onClick={() =>
                                                        update(idx, {
                                                            qty: Math.max(
                                                                1,
                                                                row.qty - 1,
                                                            ),
                                                        })
                                                    }
                                                    className="h-9 w-9 text-text-muted hover:text-navy"
                                                >
                                                    <Minus className="mx-auto h-4 w-4" />
                                                </button>
                                                <input
                                                    type="number"
                                                    inputMode="numeric"
                                                    min={1}
                                                    max={999}
                                                    aria-label="Jumlah"
                                                    value={row.qty}
                                                    onChange={(e) =>
                                                        update(idx, {
                                                            qty: Math.max(
                                                                1,
                                                                Number(
                                                                    e.target
                                                                        .value,
                                                                ) || 1,
                                                            ),
                                                        })
                                                    }
                                                    className="h-9 w-12 border-x border-border-subtle text-center text-sm tabular-nums outline-none"
                                                />
                                                <button
                                                    type="button"
                                                    aria-label="Tambah"
                                                    onClick={() =>
                                                        update(idx, {
                                                            qty: Math.min(
                                                                999,
                                                                row.qty + 1,
                                                            ),
                                                        })
                                                    }
                                                    className="h-9 w-9 text-text-muted hover:text-navy"
                                                >
                                                    <Plus className="mx-auto h-4 w-4" />
                                                </button>
                                            </div>
                                        </div>
                                        <label className="block">
                                            <span className="mb-1 block text-[11px] font-semibold text-text-muted">
                                                Harga satuan (Rp)
                                            </span>
                                            <input
                                                type="number"
                                                inputMode="numeric"
                                                min={0}
                                                value={row.unit_price}
                                                onChange={(e) =>
                                                    update(idx, {
                                                        unit_price: Math.max(
                                                            0,
                                                            Number(
                                                                e.target.value,
                                                            ) || 0,
                                                        ),
                                                    })
                                                }
                                                className="h-9 w-full rounded-lg border border-border-subtle px-2 text-sm tabular-nums outline-none focus:border-navy"
                                            />
                                        </label>
                                        <label className="block">
                                            <span className="mb-1 block text-[11px] font-semibold text-text-muted">
                                                Diskon (Rp)
                                            </span>
                                            <input
                                                type="number"
                                                inputMode="numeric"
                                                min={0}
                                                value={row.discount_amount}
                                                onChange={(e) =>
                                                    update(idx, {
                                                        discount_amount:
                                                            Math.max(
                                                                0,
                                                                Number(
                                                                    e.target
                                                                        .value,
                                                                ) || 0,
                                                            ),
                                                    })
                                                }
                                                className="h-9 w-full rounded-lg border border-border-subtle px-2 text-sm tabular-nums outline-none focus:border-navy"
                                            />
                                        </label>
                                    </div>
                                    {short ? (
                                        <p className="text-[11px] font-medium text-amber-700">
                                            Stok Gudang Event tinggal{" "}
                                            {sku ? eventStock(sku) : 0}. Minta
                                            admin memindahkan stok dari Gudang
                                            Online Shop dulu.
                                        </p>
                                    ) : null}
                                </div>
                            );
                        })}
                    </section>

                    <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                        <div>
                            <label className={labelCls} htmlFor="payment">
                                Metode bayar *
                            </label>
                            <select
                                id="payment"
                                value={form.data.payment_method}
                                onChange={(e) =>
                                    form.setData(
                                        "payment_method",
                                        e.target.value,
                                    )
                                }
                                className={inputCls}
                            >
                                {PAYMENT_METHODS.map((m) => (
                                    <option key={m} value={m}>
                                        {m}
                                    </option>
                                ))}
                            </select>
                        </div>
                        <div>
                            <label className={labelCls} htmlFor="disc">
                                Diskon total (Rp)
                            </label>
                            <input
                                id="disc"
                                type="number"
                                inputMode="numeric"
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
                                className={inputCls}
                            />
                        </div>
                        <div>
                            <label className={labelCls} htmlFor="buyer">
                                Nama pembeli
                            </label>
                            <input
                                id="buyer"
                                value={form.data.buyer_name}
                                onChange={(e) =>
                                    form.setData("buyer_name", e.target.value)
                                }
                                placeholder="Boleh dikosongkan"
                                className={inputCls}
                            />
                        </div>
                        <div>
                            <label className={labelCls} htmlFor="phone">
                                No. WA pembeli
                            </label>
                            <input
                                id="phone"
                                inputMode="tel"
                                value={form.data.buyer_phone}
                                onChange={(e) =>
                                    form.setData("buyer_phone", e.target.value)
                                }
                                placeholder="Boleh dikosongkan"
                                className={inputCls}
                            />
                        </div>
                    </div>

                    <div>
                        <label className={labelCls} htmlFor="notes">
                            Catatan
                        </label>
                        <textarea
                            id="notes"
                            rows={2}
                            value={form.data.notes}
                            onChange={(e) =>
                                form.setData("notes", e.target.value)
                            }
                            placeholder="mis. promo bundling, tester dibuka 1"
                            className={inputCls}
                        />
                    </div>

                    <div className="sticky bottom-0 -mx-4 space-y-2 border-t border-border-subtle bg-surface px-4 pt-3 pb-1 sm:-mx-5 sm:px-5">
                        {firstError ? (
                            <p className="rounded-lg bg-rose-50 px-3 py-2 text-xs font-medium text-rose-700">
                                {firstError}
                            </p>
                        ) : null}
                        {shortages.length > 0 ? (
                            <p className="text-[11px] text-amber-700">
                                {shortages.length} produk melebihi stok Gudang
                                Event.
                            </p>
                        ) : null}
                        <div className="flex items-center justify-between gap-3">
                            <div>
                                <p className="text-[11px] text-text-muted">
                                    Total bayar · {pcs} pcs
                                </p>
                                <p className="text-lg font-bold text-navy tabular-nums">
                                    {rupiah(total)}
                                </p>
                            </div>
                            <div className="flex gap-2">
                                <button
                                    type="button"
                                    onClick={onClose}
                                    className="rounded-xl border border-border-subtle px-4 py-2.5 text-sm font-semibold text-text-muted hover:text-text-primary"
                                >
                                    Tutup
                                </button>
                                <button
                                    type="submit"
                                    disabled={
                                        form.processing || shortages.length > 0
                                    }
                                    className="rounded-xl bg-navy px-5 py-2.5 text-sm font-semibold text-white hover:bg-navy-hover disabled:opacity-60"
                                >
                                    {form.processing
                                        ? "Menyimpan..."
                                        : "Simpan penjualan"}
                                </button>
                            </div>
                        </div>
                    </div>
                </form>
            )}
        </SidePanel>
    );
}

function eventStock(sku: EventSkuOption): number {
    return sku.event_stock ?? sku.stock_on_hand;
}
