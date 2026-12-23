import { router, useForm } from "@inertiajs/react";
import {
    CalendarDays,
    ChevronDown,
    ChevronUp,
    MapPin,
    PackagePlus,
    Play,
    Plus,
    Square,
    Tent,
    X,
} from "lucide-react";
import { useMemo, useState } from "react";
import { SectionCard } from "@/components/ui";
import { formatDateTime, formatRupiah } from "@/lib/format";

export type EventItem = {
    master_sku_id: number;
    sku: string | null;
    name: string;
    price: number;
    allocated: number;
    sold: number;
    waiting: number;
    remaining: number;
    returned: number | null;
};

export type BoothEventRow = {
    id: number;
    code: string;
    name: string;
    location: string | null;
    starts_on: string | null;
    ends_on: string | null;
    note: string | null;
    status: "persiapan" | "berjalan" | "selesai";
    status_label: string;
    created_by: string | null;
    created_at: string | null;
    started_by: string | null;
    started_at: string | null;
    closed_by: string | null;
    closed_at: string | null;
    items: EventItem[];
    totals: {
        allocated: number;
        sold: number;
        waiting: number;
        remaining: number;
        buyers: number;
        cod_total: number;
        waiting_checkouts: number;
    };
    logs: {
        name: string;
        qty: number;
        by: string | null;
        note: string | null;
        at: string | null;
    }[];
};

export type EventSku = {
    id: number;
    sku: string;
    name: string;
    warehouse_qty: number;
    reserved: number;
    free: number;
};

export type EventData = {
    events: BoothEventRow[];
    skus: EventSku[];
    warehouse: string;
};

const MONTHS = [
    "Jan",
    "Feb",
    "Mar",
    "Apr",
    "Mei",
    "Jun",
    "Jul",
    "Agu",
    "Sep",
    "Okt",
    "Nov",
    "Des",
];

export function formatEventDate(value: string | null): string {
    if (!value) {
        return "-";
    }
    const [y, m, d] = value.split("-").map(Number);

    return `${d} ${MONTHS[(m ?? 1) - 1]} ${y}`;
}

export function eventDateRange(e: {
    starts_on: string | null;
    ends_on: string | null;
}): string {
    if (!e.ends_on || e.ends_on === e.starts_on) {
        return formatEventDate(e.starts_on);
    }

    return `${formatEventDate(e.starts_on)} sampai ${formatEventDate(e.ends_on)}`;
}

const STATUS_STYLE: Record<BoothEventRow["status"], string> = {
    persiapan: "border-amber-200 bg-amber-50 text-amber-800",
    berjalan: "border-emerald-200 bg-emerald-50 text-emerald-700",
    selesai: "border-slate-200 bg-slate-50 text-slate-600",
};

const STEPS = [
    "Buat acara",
    "Input stok acara",
    "Mulai acara",
    "Checkout COD lalu Konfirmasi COD",
    "Selesaikan acara",
];

export function EventPanel({
    data,
    canManage,
}: {
    data: EventData;
    canManage: boolean;
}) {
    const [creating, setCreating] = useState(false);
    const [stocking, setStocking] = useState<BoothEventRow | null>(null);
    const [open, setOpen] = useState<Record<number, boolean>>({});
    const [busy, setBusy] = useState<string | null>(null);

    const isOpen = (e: BoothEventRow) => open[e.id] ?? e.status !== "selesai";

    const act = (e: BoothEventRow, action: "start" | "close") => {
        const question =
            action === "start"
                ? `Mulai acara ${e.name}? Setelah dimulai, checkout COD bisa dibuat.`
                : `Selesaikan acara ${e.name}? Sisa ${e.totals.remaining} pcs kembali ke gudang ${data.warehouse}.`;
        if (!window.confirm(question)) {
            return;
        }
        router.post(
            `/warehouse/events/${e.id}/${action}`,
            {},
            {
                preserveScroll: true,
                onStart: () => setBusy(`${action}-${e.id}`),
                onFinish: () => setBusy(null),
            },
        );
    };

    return (
        <SectionCard
            title="Acara event"
            subtitle={`Stok acara wajib diinput dulu sebelum acara dimulai. Stok diambil dari gudang ${data.warehouse} dan ditahan untuk acara itu sampai acara selesai.`}
            action={
                canManage ? (
                    <button
                        type="button"
                        onClick={() => setCreating(true)}
                        className="inline-flex h-9 items-center gap-1.5 rounded-lg bg-navy px-3 text-[13px] font-medium text-white hover:bg-navy-hover"
                    >
                        <Plus className="h-3.5 w-3.5" />
                        Tambah acara
                    </button>
                ) : undefined
            }
        >
            <ol className="mb-4 flex flex-wrap gap-2 text-[11px] font-medium text-text-muted">
                {STEPS.map((s, i) => (
                    <li
                        key={s}
                        className="inline-flex items-center gap-1.5 rounded-full border border-border-subtle px-2.5 py-1"
                    >
                        <span className="flex h-4 w-4 items-center justify-center rounded-full bg-navy text-[10px] font-bold text-white">
                            {i + 1}
                        </span>
                        {s}
                    </li>
                ))}
            </ol>

            {data.events.length === 0 ? (
                <div className="rounded-xl border border-dashed border-border-subtle px-4 py-8 text-center text-xs text-text-muted">
                    <Tent className="mx-auto mb-2 h-5 w-5" />
                    Belum ada acara.
                    {canManage
                        ? " Tekan Tambah acara untuk mulai."
                        : " Owner yang membuat acara."}
                </div>
            ) : (
                <ul className="space-y-3">
                    {data.events.map((e) => (
                        <li
                            key={e.id}
                            className="rounded-xl border border-border-subtle"
                        >
                            <button
                                type="button"
                                onClick={() =>
                                    setOpen({ ...open, [e.id]: !isOpen(e) })
                                }
                                className="flex w-full flex-wrap items-start justify-between gap-2 p-3.5 text-left"
                            >
                                <div className="min-w-0">
                                    <div className="flex flex-wrap items-center gap-2">
                                        <p className="text-sm font-semibold text-text-primary">
                                            {e.name}
                                        </p>
                                        <span
                                            className={`rounded-full border px-2 py-0.5 text-[11px] font-semibold ${STATUS_STYLE[e.status]}`}
                                        >
                                            {e.status_label}
                                        </span>
                                    </div>
                                    <p className="mt-0.5 flex flex-wrap items-center gap-x-3 gap-y-0.5 text-[11px] text-text-muted">
                                        <span>{e.code}</span>
                                        <span className="inline-flex items-center gap-1">
                                            <CalendarDays className="h-3 w-3" />
                                            {eventDateRange(e)}
                                        </span>
                                        {e.location && (
                                            <span className="inline-flex items-center gap-1">
                                                <MapPin className="h-3 w-3" />
                                                {e.location}
                                            </span>
                                        )}
                                        <span>
                                            Dibuat oleh {e.created_by ?? "-"}
                                        </span>
                                    </p>
                                </div>
                                <div className="flex items-center gap-3">
                                    <div className="text-right">
                                        <p className="text-sm font-bold tabular-nums text-navy">
                                            {formatRupiah(e.totals.cod_total)}
                                        </p>
                                        <p className="text-[11px] text-text-muted">
                                            Uang COD · {e.totals.buyers} pembeli
                                        </p>
                                    </div>
                                    {isOpen(e) ? (
                                        <ChevronUp className="h-4 w-4 text-text-muted" />
                                    ) : (
                                        <ChevronDown className="h-4 w-4 text-text-muted" />
                                    )}
                                </div>
                            </button>

                            {isOpen(e) && (
                                <div className="space-y-3 border-t border-border-subtle p-3.5">
                                    <div className="grid grid-cols-2 gap-2 sm:grid-cols-4">
                                        {[
                                            {
                                                label: "Dibawa",
                                                value: e.totals.allocated,
                                            },
                                            {
                                                label: "Terjual",
                                                value: e.totals.sold,
                                            },
                                            {
                                                label: "Menunggu",
                                                value: e.totals.waiting,
                                            },
                                            {
                                                label:
                                                    e.status === "selesai"
                                                        ? "Kembali ke gudang"
                                                        : "Sisa",
                                                value: e.totals.remaining,
                                            },
                                        ].map((s) => (
                                            <div
                                                key={s.label}
                                                className="rounded-lg bg-surface-muted px-3 py-2"
                                            >
                                                <p className="text-[11px] text-text-muted">
                                                    {s.label}
                                                </p>
                                                <p className="text-base font-bold tabular-nums text-text-primary">
                                                    {s.value} pcs
                                                </p>
                                            </div>
                                        ))}
                                    </div>

                                    {e.items.length === 0 ? (
                                        <p className="rounded-lg bg-amber-50 px-3 py-2 text-xs font-medium text-amber-800">
                                            Stok acara belum diinput. Acara
                                            belum bisa dimulai.
                                        </p>
                                    ) : (
                                        <div className="overflow-x-auto">
                                            <table className="w-full min-w-[480px] text-xs">
                                                <thead>
                                                    <tr className="border-b border-border-subtle text-left text-[11px] text-text-muted">
                                                        <th className="py-1.5 pr-2 font-semibold">
                                                            Produk
                                                        </th>
                                                        <th className="px-2 py-1.5 text-right font-semibold">
                                                            Dibawa
                                                        </th>
                                                        <th className="px-2 py-1.5 text-right font-semibold">
                                                            Terjual
                                                        </th>
                                                        <th className="px-2 py-1.5 text-right font-semibold">
                                                            Menunggu
                                                        </th>
                                                        <th className="py-1.5 pl-2 text-right font-semibold">
                                                            {e.status ===
                                                            "selesai"
                                                                ? "Kembali"
                                                                : "Sisa"}
                                                        </th>
                                                    </tr>
                                                </thead>
                                                <tbody>
                                                    {e.items.map((it) => (
                                                        <tr
                                                            key={
                                                                it.master_sku_id
                                                            }
                                                            className="border-b border-border-subtle last:border-0"
                                                        >
                                                            <td className="py-1.5 pr-2 text-text-primary">
                                                                {it.name}
                                                            </td>
                                                            <td className="px-2 py-1.5 text-right tabular-nums">
                                                                {it.allocated}
                                                            </td>
                                                            <td className="px-2 py-1.5 text-right tabular-nums text-emerald-700">
                                                                {it.sold}
                                                            </td>
                                                            <td className="px-2 py-1.5 text-right tabular-nums text-amber-700">
                                                                {it.waiting}
                                                            </td>
                                                            <td className="py-1.5 pl-2 text-right font-semibold tabular-nums">
                                                                {e.status ===
                                                                "selesai"
                                                                    ? (it.returned ??
                                                                      it.remaining)
                                                                    : it.remaining}
                                                            </td>
                                                        </tr>
                                                    ))}
                                                </tbody>
                                            </table>
                                        </div>
                                    )}

                                    <div className="space-y-0.5 text-[11px] text-text-muted">
                                        {e.started_by && (
                                            <p>
                                                Dimulai oleh {e.started_by},{" "}
                                                {formatDateTime(e.started_at)}
                                            </p>
                                        )}
                                        {e.closed_by && (
                                            <p>
                                                Diselesaikan oleh {e.closed_by},{" "}
                                                {formatDateTime(e.closed_at)}
                                            </p>
                                        )}
                                        {e.note && <p>Catatan: {e.note}</p>}
                                    </div>

                                    {e.logs.length > 0 && (
                                        <details className="rounded-lg border border-border-subtle px-3 py-2">
                                            <summary className="cursor-pointer text-xs font-semibold text-text-primary">
                                                Riwayat input stok acara ·{" "}
                                                {e.logs.length}
                                            </summary>
                                            <ul className="mt-2 space-y-1 text-[11px] text-text-muted">
                                                {e.logs.map((l, i) => (
                                                    <li key={i}>
                                                        <span className="font-semibold text-text-primary">
                                                            +{l.qty} {l.name}
                                                        </span>{" "}
                                                        · diinput oleh{" "}
                                                        {l.by ?? "-"},{" "}
                                                        {formatDateTime(l.at)}
                                                        {l.note
                                                            ? ` · ${l.note}`
                                                            : ""}
                                                    </li>
                                                ))}
                                            </ul>
                                        </details>
                                    )}

                                    {canManage && e.status !== "selesai" && (
                                        <div className="flex flex-wrap items-center justify-end gap-2">
                                            {e.status === "berjalan" &&
                                                e.totals.waiting_checkouts >
                                                    0 && (
                                                    <p className="mr-auto text-[11px] text-amber-700">
                                                        {
                                                            e.totals
                                                                .waiting_checkouts
                                                        }{" "}
                                                        checkout belum
                                                        dikonfirmasi. Acara
                                                        belum bisa diselesaikan.
                                                    </p>
                                                )}
                                            <button
                                                type="button"
                                                onClick={() => setStocking(e)}
                                                className="inline-flex items-center gap-1 rounded-lg border border-border-subtle px-3 py-1.5 text-xs font-semibold text-navy hover:bg-surface-muted"
                                            >
                                                <PackagePlus className="h-3.5 w-3.5" />
                                                {e.items.length === 0
                                                    ? "Input stok acara"
                                                    : "Tambah stok acara"}
                                            </button>
                                            {e.status === "persiapan" && (
                                                <button
                                                    type="button"
                                                    disabled={
                                                        busy !== null ||
                                                        e.totals.allocated === 0
                                                    }
                                                    onClick={() =>
                                                        act(e, "start")
                                                    }
                                                    className="inline-flex items-center gap-1 rounded-lg bg-emerald-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-emerald-700 disabled:opacity-50"
                                                >
                                                    <Play className="h-3.5 w-3.5" />
                                                    Mulai acara
                                                </button>
                                            )}
                                            {e.status === "berjalan" && (
                                                <button
                                                    type="button"
                                                    disabled={
                                                        busy !== null ||
                                                        e.totals
                                                            .waiting_checkouts >
                                                            0
                                                    }
                                                    onClick={() =>
                                                        act(e, "close")
                                                    }
                                                    className="inline-flex items-center gap-1 rounded-lg bg-navy px-3 py-1.5 text-xs font-semibold text-white hover:bg-navy-hover disabled:opacity-50"
                                                >
                                                    <Square className="h-3.5 w-3.5" />
                                                    Selesaikan acara
                                                </button>
                                            )}
                                        </div>
                                    )}
                                </div>
                            )}
                        </li>
                    ))}
                </ul>
            )}

            {creating && (
                <CreateEventModal onClose={() => setCreating(false)} />
            )}
            {stocking && (
                <EventStockModal
                    event={stocking}
                    skus={data.skus}
                    warehouse={data.warehouse}
                    onClose={() => setStocking(null)}
                />
            )}
        </SectionCard>
    );
}

const fieldClass =
    "h-9 w-full rounded-lg border border-border-subtle bg-surface px-2.5 text-[14px] sm:text-[13px] outline-none focus:border-navy";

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
                className="max-h-[90dvh] w-full max-w-xl space-y-4 overflow-y-auto rounded-[12px] border border-border-subtle bg-surface p-5 shadow-lg sm:p-6"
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

function todayJakarta(): string {
    return new Date(Date.now() + 7 * 3600 * 1000).toISOString().slice(0, 10);
}

function CreateEventModal({ onClose }: { onClose: () => void }) {
    const form = useForm({
        name: "",
        location: "",
        starts_on: todayJakarta(),
        ends_on: "",
        note: "",
    });
    const firstError = Object.values(form.errors)[0];

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        form.post("/warehouse/events", {
            preserveScroll: true,
            onSuccess: () => onClose(),
        });
    };

    return (
        <ModalShell title="Tambah acara" onClose={onClose} onSubmit={submit}>
            <label className="block text-xs font-semibold text-text-primary">
                Nama acara *
                <input
                    required
                    value={form.data.name}
                    onChange={(e) => form.setData("name", e.target.value)}
                    maxLength={150}
                    placeholder="Contoh: Bazar Ramadhan Mall Ciputra"
                    className={`mt-1 ${fieldClass}`}
                />
            </label>
            <label className="block text-xs font-semibold text-text-primary">
                Lokasi
                <input
                    value={form.data.location}
                    onChange={(e) => form.setData("location", e.target.value)}
                    maxLength={150}
                    className={`mt-1 ${fieldClass}`}
                />
            </label>
            <div className="grid gap-3 sm:grid-cols-2">
                <label className="text-xs font-semibold text-text-primary">
                    Tanggal mulai *
                    <input
                        type="date"
                        required
                        value={form.data.starts_on}
                        onChange={(e) =>
                            form.setData("starts_on", e.target.value)
                        }
                        className={`mt-1 ${fieldClass}`}
                    />
                </label>
                <label className="text-xs font-semibold text-text-primary">
                    Tanggal selesai
                    <input
                        type="date"
                        value={form.data.ends_on}
                        min={form.data.starts_on}
                        onChange={(e) =>
                            form.setData("ends_on", e.target.value)
                        }
                        className={`mt-1 ${fieldClass}`}
                    />
                </label>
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
            {firstError && (
                <p className="rounded-lg bg-rose-50 px-3 py-2 text-xs font-medium text-rose-700">
                    {firstError}
                </p>
            )}
            <div className="flex justify-end gap-2 border-t border-border-subtle pt-3">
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
                    {form.processing ? "Menyimpan..." : "Simpan acara"}
                </button>
            </div>
        </ModalShell>
    );
}

type StockRow = { master_sku_id: number; qty: number };

function EventStockModal({
    event,
    skus,
    warehouse,
    onClose,
}: {
    event: BoothEventRow;
    skus: EventSku[];
    warehouse: string;
    onClose: () => void;
}) {
    const choices = useMemo(
        () => [...skus].sort((a, b) => Number(b.free > 0) - Number(a.free > 0)),
        [skus],
    );
    const first = choices.find((s) => s.free > 0) ?? choices[0];
    const form = useForm<{ items: StockRow[]; note: string }>({
        items: first ? [{ master_sku_id: first.id, qty: 1 }] : [],
        note: "",
    });
    const skuById = useMemo(() => new Map(skus.map((s) => [s.id, s])), [skus]);
    const freeOf = (id: number) => skuById.get(id)?.free ?? 0;
    const over = form.data.items.some(
        (it) => it.qty > freeOf(it.master_sku_id),
    );
    const pcs = form.data.items.reduce((sum, it) => sum + it.qty, 0);
    const firstError = Object.values(form.errors)[0];
    const noStock = skus.every((s) => s.free === 0);

    const setItem = (idx: number, patch: Partial<StockRow>) =>
        form.setData(
            "items",
            form.data.items.map((it, i) =>
                i === idx ? { ...it, ...patch } : it,
            ),
        );

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        form.post(`/warehouse/events/${event.id}/stock`, {
            preserveScroll: true,
            onSuccess: () => onClose(),
        });
    };

    return (
        <ModalShell
            title={`Stok acara · ${event.name}`}
            onClose={onClose}
            onSubmit={submit}
        >
            <p className="text-xs text-text-muted">
                Pilih produk yang dibawa ke acara. Stok diambil dari gudang{" "}
                {warehouse}. Angka "bebas" adalah stok gudang yang belum dipakai
                acara lain.
            </p>
            {noStock && (
                <p className="rounded-lg bg-amber-50 px-3 py-2 text-xs font-medium text-amber-800">
                    Stok gudang {warehouse} masih kosong. Pindahkan stok dari
                    Toko Online dulu di tab Stok per gudang.
                </p>
            )}

            <div className="space-y-2">
                {form.data.items.map((it, idx) => {
                    const free = freeOf(it.master_sku_id);

                    return (
                        <div key={idx}>
                            <div className="grid grid-cols-[minmax(0,1fr)_5.5rem_2rem] items-center gap-2">
                                <select
                                    value={it.master_sku_id}
                                    onChange={(e) =>
                                        setItem(idx, {
                                            master_sku_id: Number(
                                                e.target.value,
                                            ),
                                        })
                                    }
                                    aria-label="Produk"
                                    className={`${fieldClass} min-w-0`}
                                >
                                    {choices.map((s) => (
                                        <option key={s.id} value={s.id}>
                                            {s.name} · bebas {s.free}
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
                            {it.qty > free && (
                                <p className="mt-1 text-[11px] text-rose-700">
                                    Stok bebas di gudang {warehouse} hanya{" "}
                                    {free}.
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
                                    master_sku_id: (
                                        choices.find(
                                            (s) =>
                                                s.free > 0 &&
                                                !form.data.items.some(
                                                    (i) =>
                                                        i.master_sku_id ===
                                                        s.id,
                                                ),
                                        ) ?? first
                                    ).id,
                                    qty: 1,
                                },
                            ])
                        }
                        className="inline-flex items-center gap-1 text-xs font-semibold text-navy"
                    >
                        <Plus className="h-3.5 w-3.5" />
                        Tambah produk
                    </button>
                )}
            </div>

            <label className="block text-xs font-semibold text-text-primary">
                Catatan
                <input
                    value={form.data.note}
                    onChange={(e) => form.setData("note", e.target.value)}
                    maxLength={200}
                    placeholder="Contoh: dibawa hari pertama"
                    className={`mt-1 ${fieldClass}`}
                />
            </label>

            {firstError && (
                <p className="rounded-lg bg-rose-50 px-3 py-2 text-xs font-medium text-rose-700">
                    {firstError}
                </p>
            )}

            <div className="flex flex-wrap items-center justify-between gap-3 border-t border-border-subtle pt-3">
                <p className="text-xs text-text-muted">
                    Total dibawa: <b className="text-text-primary">{pcs} pcs</b>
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
                        disabled={
                            form.processing ||
                            over ||
                            form.data.items.length === 0
                        }
                        className="rounded-xl bg-navy px-4 py-2 text-xs font-semibold text-white hover:bg-navy-hover disabled:opacity-60"
                    >
                        {form.processing ? "Menyimpan..." : "Simpan stok acara"}
                    </button>
                </div>
            </div>
        </ModalShell>
    );
}
