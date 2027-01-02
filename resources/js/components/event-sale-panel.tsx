import { useForm } from "@inertiajs/react";
import {
    CalendarHeart,
    Check,
    ChevronDown,
    Minus,
    Plus,
    Search,
    Trash2,
} from "lucide-react";
import { useEffect, useMemo, useRef, useState } from "react";
import { SidePanel } from "@/components/side-panel";

export type EventSkuOption = {
    id: number;
    sku: string;
    accurate_code?: string | null;
    name: string;
    unit?: string | null;
    price: number;
    stock_on_hand: number;
    /** Stok gudang Acara Event. Penjualan event memotong gudang ini. */
    event_stock?: number;
    is_sellable?: boolean;
};

type Row = {
    master_sku_id: number;
    qty: number;
    unit_price: number;
    discount_amount: number;
    /** Satuan jual baris ini, bawaannya satuan produk di katalog. */
    unit: string;
    /** Isi satu satuan jual dalam satuan dasar produk, misalnya 1 DUS isi 24 PCS. */
    unit_size: number;
};

/** Pilihan satuan umum. Satuan lain tetap bisa diketik sendiri. */
const COMMON_UNITS = [
    "PCS",
    "BOTOL",
    "TUBE",
    "POT",
    "SACHET",
    "PACK",
    "BOX",
    "DUS",
    "LUSIN",
    "SET",
    "PAKET",
];

function baseUnit(sku: EventSkuOption | undefined): string {
    return (sku?.unit || "PCS").toUpperCase();
}

function todayJakarta(): string {
    return new Intl.DateTimeFormat("en-CA", {
        timeZone: "Asia/Jakarta",
    }).format(new Date());
}

function daysAgo(iso: string, n: number): string {
    const d = new Date(`${iso}T00:00:00Z`);
    d.setUTCDate(d.getUTCDate() - n);
    return d.toISOString().slice(0, 10);
}

/** Jumlah dalam satuan dasar produk, dipakai untuk cek stok gudang. */
function baseQty(row: Row, sku: EventSkuOption | undefined): number {
    return row.unit.toUpperCase() === baseUnit(sku)
        ? row.qty
        : row.qty * Math.max(1, row.unit_size);
}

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
    "w-full rounded-lg border border-border-subtle bg-surface px-3 py-2 text-sm outline-none focus:border-navy";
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

    const today = useMemo(() => todayJakarta(), []);
    const form = useForm<{
        event_name: string;
        sale_date: string;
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
        sale_date: today,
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
                      unit: baseUnit(first),
                      unit_size: 1,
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
                unit: baseUnit(next),
                unit_size: 1,
            },
        ]);
    };

    const subtotal = form.data.items.reduce(
        (sum, r) =>
            sum + Math.max(0, r.qty * r.unit_price - (r.discount_amount || 0)),
        0,
    );
    const total = Math.max(0, subtotal - (form.data.discount_amount || 0));
    // Ringkasan jumlah per satuan, contoh "3 BOTOL, 2 DUS".
    const unitSummary = Object.entries(
        form.data.items.reduce<Record<string, number>>((acc, r) => {
            const u = r.unit.toUpperCase() || "PCS";
            acc[u] = (acc[u] ?? 0) + r.qty;
            return acc;
        }, {}),
    )
        .map(([u, n]) => `${n} ${u}`)
        .join(", ");
    const shortages = form.data.items.filter((r) => {
        const sku = skuById.get(r.master_sku_id);

        return sku !== undefined && baseQty(r, sku) > eventStock(sku);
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
            description="Kanal Event / Acara Offline. Stok Gudang Acara langsung terpotong saat disimpan."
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

                    <div>
                        <label className={labelCls} htmlFor="sale_date">
                            Tanggal acara *
                        </label>
                        <input
                            id="sale_date"
                            type="date"
                            required
                            value={form.data.sale_date}
                            max={today}
                            min={daysAgo(today, 90)}
                            onChange={(e) =>
                                form.setData("sale_date", e.target.value)
                            }
                            className={inputCls}
                        />
                        <p className="mt-1 text-[11px] text-text-muted">
                            Tanggal penjualan terjadi. Bisa diisi mundur sampai
                            90 hari kalau mencatat acara yang sudah lewat.
                        </p>
                    </div>
                    <section className="space-y-2.5 rounded-[10px] border border-border-subtle bg-surface-muted/40 p-3">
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

                        <datalist id="event-units">
                            {COMMON_UNITS.map((u) => (
                                <option key={u} value={u} />
                            ))}
                        </datalist>

                        {form.data.items.map((row, idx) => {
                            const sku = skuById.get(row.master_sku_id);
                            const short =
                                sku !== undefined &&
                                baseQty(row, sku) > eventStock(sku);

                            return (
                                <div
                                    key={idx}
                                    className="space-y-2 rounded-xl border border-border-subtle bg-surface p-2.5"
                                >
                                    <div className="flex items-start gap-2">
                                        <ProductPicker
                                            options={options}
                                            value={row.master_sku_id}
                                            stockOf={eventStock}
                                            onChange={(picked) =>
                                                update(idx, {
                                                    master_sku_id: picked.id,
                                                    unit_price: picked.price,
                                                    unit: baseUnit(picked),
                                                    unit_size: 1,
                                                })
                                            }
                                        />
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
                                    <div className="grid grid-cols-2 items-end gap-2 sm:grid-cols-[auto_1fr_1fr]">
                                        <div className="col-span-2 sm:col-span-1">
                                            <span className="mb-1 block text-[11px] font-semibold text-text-muted">
                                                Jumlah ({row.unit || "PCS"})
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
                                                Harga per {row.unit || "PCS"}{" "}
                                                (Rp)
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
                                    <div className="grid grid-cols-2 gap-2">
                                        <label className="block">
                                            <span className="mb-1 block text-[11px] font-semibold text-text-muted">
                                                Satuan
                                            </span>
                                            <input
                                                list="event-units"
                                                value={row.unit}
                                                maxLength={24}
                                                onChange={(e) => {
                                                    const unit =
                                                        e.target.value.toUpperCase();
                                                    const same =
                                                        unit === baseUnit(sku);
                                                    update(idx, {
                                                        unit,
                                                        unit_size: same
                                                            ? 1
                                                            : row.unit_size,
                                                        unit_price:
                                                            (sku?.price ?? 0) *
                                                            (same
                                                                ? 1
                                                                : row.unit_size),
                                                    });
                                                }}
                                                placeholder="Pilih atau ketik"
                                                className="h-9 w-full rounded-lg border border-border-subtle px-2 text-sm uppercase outline-none focus:border-navy"
                                            />
                                        </label>
                                        {row.unit.toUpperCase() !==
                                        baseUnit(sku) ? (
                                            <label className="block">
                                                <span className="mb-1 block text-[11px] font-semibold text-text-muted">
                                                    Isi 1 {row.unit || "?"} (
                                                    {baseUnit(sku)})
                                                </span>
                                                <input
                                                    type="number"
                                                    inputMode="numeric"
                                                    min={1}
                                                    max={1000}
                                                    value={row.unit_size}
                                                    onChange={(e) => {
                                                        const size = Math.max(
                                                            1,
                                                            Number(
                                                                e.target.value,
                                                            ) || 1,
                                                        );
                                                        update(idx, {
                                                            unit_size: size,
                                                            unit_price:
                                                                (sku?.price ??
                                                                    0) * size,
                                                        });
                                                    }}
                                                    className="h-9 w-full rounded-lg border border-border-subtle px-2 text-sm tabular-nums outline-none focus:border-navy"
                                                />
                                            </label>
                                        ) : (
                                            <p className="self-end pb-2 text-[11px] text-text-muted">
                                                Satuan katalog produk ini.
                                            </p>
                                        )}
                                    </div>
                                    {row.unit.toUpperCase() !==
                                        baseUnit(sku) && (
                                        <p className="text-[11px] text-text-muted">
                                            {row.qty} {row.unit} ={" "}
                                            {baseQty(row, sku)} {baseUnit(sku)}{" "}
                                            dipotong dari gudang.
                                        </p>
                                    )}
                                    {short ? (
                                        <p className="text-[11px] font-medium text-amber-700">
                                            Stok Gudang Acara tinggal{" "}
                                            {sku ? eventStock(sku) : 0}{" "}
                                            {baseUnit(sku)}. Minta admin / staf
                                            gudang memindahkan stok ke Gudang
                                            Acara dulu.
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

                    <div className="sticky -bottom-[max(2rem,env(safe-area-inset-bottom))] -mx-4 space-y-2 border-t border-border-subtle bg-surface px-4 pt-3 pb-[max(1rem,env(safe-area-inset-bottom))] sm:-mx-5 sm:px-5">
                        {firstError ? (
                            <p className="rounded-lg bg-rose-50 px-3 py-2 text-xs font-medium text-rose-700">
                                {firstError}
                            </p>
                        ) : null}
                        {shortages.length > 0 ? (
                            <p className="text-[11px] text-amber-700">
                                {shortages.length} produk melebihi stok Gudang
                                Acara.
                            </p>
                        ) : null}
                        <div className="flex flex-wrap items-center justify-between gap-3">
                            <div>
                                <p className="text-[11px] text-text-muted">
                                    Total bayar · {unitSummary}
                                </p>
                                <p className="text-lg font-bold text-navy tabular-nums">
                                    {rupiah(total)}
                                </p>
                            </div>
                            <div className="flex flex-wrap gap-2">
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

/**
 * Kotak pilih produk: ketik untuk mencari nama, SKU, atau kode Accurate,
 * atau buka daftarnya lalu pilih.
 */
function ProductPicker({
    options,
    value,
    stockOf,
    onChange,
}: {
    options: EventSkuOption[];
    value: number;
    stockOf: (s: EventSkuOption) => number;
    onChange: (s: EventSkuOption) => void;
}) {
    const selected = options.find((s) => s.id === value);
    const [open, setOpen] = useState(false);
    const [query, setQuery] = useState("");
    const [active, setActive] = useState(0);
    const boxRef = useRef<HTMLDivElement>(null);

    useEffect(() => {
        if (!open) return;
        const close = (e: MouseEvent) => {
            if (!boxRef.current?.contains(e.target as Node)) setOpen(false);
        };
        document.addEventListener("mousedown", close);
        return () => document.removeEventListener("mousedown", close);
    }, [open]);

    const list = useMemo(() => {
        const q = query.trim().toLowerCase();
        const found = q
            ? options.filter((s) =>
                  [s.name, s.sku, s.accurate_code ?? ""].some((t) =>
                      t.toLowerCase().includes(q),
                  ),
              )
            : options;
        return found.slice(0, 50);
    }, [options, query]);

    const pick = (s: EventSkuOption) => {
        onChange(s);
        setOpen(false);
        setQuery("");
    };

    return (
        <div ref={boxRef} className="relative min-w-0 flex-1">
            <div className="flex h-10 items-center gap-2 rounded-lg border border-border-subtle bg-surface px-2.5 focus-within:border-navy">
                <Search className="h-4 w-4 shrink-0 text-text-muted" />
                <input
                    role="combobox"
                    aria-expanded={open}
                    aria-label="Cari produk"
                    value={open ? query : (selected?.name ?? "")}
                    placeholder={selected?.name ?? "Ketik nama produk"}
                    onFocus={() => {
                        setOpen(true);
                        setActive(0);
                    }}
                    onChange={(e) => {
                        setQuery(e.target.value);
                        setOpen(true);
                        setActive(0);
                    }}
                    onKeyDown={(e) => {
                        if (e.key === "ArrowDown") {
                            e.preventDefault();
                            setActive((a) => Math.min(list.length - 1, a + 1));
                        } else if (e.key === "ArrowUp") {
                            e.preventDefault();
                            setActive((a) => Math.max(0, a - 1));
                        } else if (e.key === "Enter" && open && list[active]) {
                            e.preventDefault();
                            pick(list[active]);
                        } else if (e.key === "Escape") {
                            setOpen(false);
                        }
                    }}
                    className="min-w-0 flex-1 bg-transparent text-sm outline-none"
                />
                <button
                    type="button"
                    aria-label="Buka daftar produk"
                    onClick={() => setOpen((o) => !o)}
                    className="shrink-0 text-text-muted hover:text-navy"
                >
                    <ChevronDown className="h-4 w-4" />
                </button>
            </div>
            {selected && !open && (
                <p className="mt-1 truncate text-[11px] text-text-muted">
                    {selected.sku} · stok event {stockOf(selected)}{" "}
                    {baseUnit(selected)}
                </p>
            )}
            {open && (
                <ul
                    role="listbox"
                    className="absolute top-11 right-0 left-0 z-30 max-h-64 overflow-y-auto rounded-xl border border-border-subtle bg-surface py-1 shadow-lg"
                >
                    {list.length === 0 ? (
                        <li className="px-3 py-2.5 text-xs text-text-muted">
                            Produk tidak ditemukan. Coba kata lain atau kode
                            SKU.
                        </li>
                    ) : (
                        list.map((s, i) => (
                            <li
                                key={s.id}
                                role="option"
                                aria-selected={s.id === value}
                            >
                                <button
                                    type="button"
                                    onMouseDown={(e) => e.preventDefault()}
                                    onClick={() => pick(s)}
                                    onMouseEnter={() => setActive(i)}
                                    className={`flex w-full items-center gap-2 px-3 py-2 text-left ${i === active ? "bg-surface-muted" : ""}`}
                                >
                                    <span className="min-w-0 flex-1">
                                        <span className="block truncate text-sm font-medium text-text-primary">
                                            {s.name}
                                        </span>
                                        <span className="block truncate text-[11px] text-text-muted">
                                            {s.sku} · stok event {stockOf(s)}{" "}
                                            {baseUnit(s)}
                                        </span>
                                    </span>
                                    {s.id === value && (
                                        <Check className="h-4 w-4 shrink-0 text-navy" />
                                    )}
                                </button>
                            </li>
                        ))
                    )}
                </ul>
            )}
        </div>
    );
}
