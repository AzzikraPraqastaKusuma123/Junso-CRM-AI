import { Link, usePage } from "@inertiajs/react";
import { CalendarHeart, KeyRound, PackageCheck, Truck } from "lucide-react";
import { useState } from "react";
import { channelBadgeClass, formatDateTime } from "@/lib/format";
import type { SharedProps } from "@/types";

export type StockOutflow = {
    channels: Array<{
        code: string;
        name: string;
        pcs_today: number;
        pcs_7d: number;
        pcs_30d: number;
        orders_30d: number;
    }>;
    waiting: Array<{
        id: number;
        order_number: string;
        channel: string;
        channel_code: string;
        buyer_name: string | null;
        ordered_at: string | null;
        status: string;
        pcs: number;
        items: string;
        stock_deducted: boolean;
    }>;
    products: Array<{
        id: number;
        sku: string;
        name: string;
        on_hand: number;
        waiting: number;
        physical: number;
        sellable: number;
        out_30d: number;
    }>;
    totals: {
        waiting_orders: number;
        waiting_pcs: number;
        out_7d: number;
        out_30d: number;
    };
};

const SHORT_NAME: Record<string, string> = {
    tiktok: "TikTok Shop",
    shopee: "Shopee",
    web_junso: "Website",
    offline_event: "Event / Acara",
};

const CHANNEL_ORDER = ["tiktok", "shopee", "web_junso", "offline_event"];

const num = (n: number) => new Intl.NumberFormat("id-ID").format(n);

/**
 * Bagian "Pesanan dan Stok Keluar" di Stok Gudang. Semua angka dibaca dari
 * riwayat potong stok, jadi pesanan lama tidak pernah dipotong ulang.
 */
export function StockOutflowSection({
    data,
    onInputEvent,
    eventLocked,
}: {
    data: StockOutflow;
    onInputEvent?: () => void;
    eventLocked?: boolean;
}) {
    const { auth } = usePage<SharedProps>().props;
    const canOpenOrders = auth.user?.role !== "administrator";
    const [showAll, setShowAll] = useState(false);
    const channels = [...data.channels].sort(
        (a, b) => CHANNEL_ORDER.indexOf(a.code) - CHANNEL_ORDER.indexOf(b.code),
    );
    const max30 = Math.max(1, ...channels.map((c) => c.pcs_30d));
    const products = showAll ? data.products : data.products.slice(0, 8);

    return (
        <section className="@container min-w-0 rounded-[10px] border border-border-subtle/90 bg-surface p-4 shadow-xs sm:p-5">
            <div className="mb-4 flex flex-wrap items-start justify-between gap-3">
                <div className="min-w-0">
                    <h2 className="text-[15px] font-semibold tracking-tight text-text-primary">
                        Pesanan dan Stok Keluar
                    </h2>
                    <p className="mt-0.5 max-w-2xl text-[12.5px] leading-relaxed text-text-muted">
                        Setiap pesanan yang sudah dibayar dari TikTok Shop,
                        Shopee, Website, dan Event memotong stok gudang satu
                        kali. Angka di bawah dihitung dari riwayat potong stok
                        itu.
                    </p>
                </div>
                <div className="flex flex-wrap gap-2">
                    {onInputEvent ? (
                        <button
                            type="button"
                            onClick={onInputEvent}
                            title={
                                eventLocked
                                    ? "Perlu izin Input penjualan event. Klik untuk minta akses."
                                    : undefined
                            }
                            className="inline-flex h-9 items-center gap-1.5 rounded-lg bg-navy px-3.5 text-[13px] font-medium text-white hover:bg-navy-hover"
                        >
                            {eventLocked ? (
                                <KeyRound className="h-3.5 w-3.5" />
                            ) : (
                                <CalendarHeart className="h-3.5 w-3.5" />
                            )}
                            {eventLocked
                                ? "Minta akses Input Event"
                                : "Input Penjualan Event"}
                        </button>
                    ) : null}
                    {canOpenOrders && (
                        <Link
                            href="/orders?status=ready_to_ship"
                            className="inline-flex h-9 items-center gap-1.5 rounded-lg border border-border-subtle bg-surface px-3.5 text-[13px] font-medium text-text-primary hover:border-navy hover:text-navy"
                        >
                            <Truck className="h-3.5 w-3.5" />
                            Buka antrean kemas
                        </Link>
                    )}
                </div>
            </div>

            <div className="grid grid-cols-1 gap-3 @4xl:grid-cols-[minmax(0,15rem)_minmax(0,1fr)]">
                <div className="grid grid-cols-1 gap-2 sm:grid-cols-3 @4xl:grid-cols-1">
                    <Stat
                        label="Menunggu dikemas"
                        value={`${num(data.totals.waiting_orders)} pesanan`}
                        hint={`${num(data.totals.waiting_pcs)} pcs`}
                        tone={data.totals.waiting_orders > 0 ? "warn" : "plain"}
                    />
                    <Stat
                        label="Stok keluar 7 hari"
                        value={`${num(data.totals.out_7d)} pcs`}
                    />
                    <Stat
                        label="Stok keluar 30 hari"
                        value={`${num(data.totals.out_30d)} pcs`}
                    />
                </div>

                <div className="grid grid-cols-2 content-start gap-2 self-start @2xl:grid-cols-4">
                    {channels.map((c) => (
                        <div
                            key={c.code}
                            className="rounded-xl border border-border-subtle bg-surface-muted/30 p-3"
                        >
                            <span
                                className={`inline-flex rounded-full border px-2 py-0.5 text-[11px] font-semibold ${channelBadgeClass(c.code)}`}
                            >
                                {SHORT_NAME[c.code] ?? c.name}
                            </span>
                            <p className="mt-2 text-xl font-bold text-text-primary tabular-nums">
                                {num(c.pcs_30d)}
                                <span className="ml-1 text-xs font-medium text-text-muted">
                                    pcs / 30 hari
                                </span>
                            </p>
                            <div
                                className="mt-1.5 h-1.5 w-full rounded-full bg-border-subtle/60"
                                aria-hidden
                            >
                                <div
                                    className="h-1.5 rounded-full bg-navy"
                                    style={{
                                        width: `${(c.pcs_30d / max30) * 100}%`,
                                    }}
                                />
                            </div>
                            <p className="mt-1.5 text-[11px] text-text-muted">
                                {num(c.orders_30d)} pesanan · 7 hari{" "}
                                {num(c.pcs_7d)} pcs · hari ini{" "}
                                {num(c.pcs_today)} pcs
                            </p>
                        </div>
                    ))}
                </div>
            </div>

            <div className="mt-4 grid grid-cols-1 gap-4 @5xl:grid-cols-2">
                <div className="min-w-0">
                    <h3 className="mb-2 flex items-center gap-1.5 text-xs font-semibold text-text-primary">
                        <PackageCheck className="h-3.5 w-3.5 text-navy" />
                        Pesanan perlu dikemas
                    </h3>
                    {data.waiting.length === 0 ? (
                        <p className="rounded-xl border border-dashed border-border-subtle px-3 py-4 text-center text-xs text-text-muted">
                            Tidak ada pesanan yang menunggu dikemas.
                        </p>
                    ) : (
                        <ul className="divide-y divide-border-subtle rounded-xl border border-border-subtle">
                            {data.waiting.slice(0, 8).map((o) => (
                                <li
                                    key={o.id}
                                    className="flex items-start justify-between gap-3 px-3 py-2.5"
                                >
                                    <div className="min-w-0">
                                        <p className="flex flex-wrap items-center gap-1.5 text-xs font-semibold text-text-primary">
                                            <span
                                                className={`rounded-full border px-1.5 py-px text-[10px] ${channelBadgeClass(o.channel_code)}`}
                                            >
                                                {SHORT_NAME[o.channel_code] ??
                                                    o.channel}
                                            </span>
                                            {canOpenOrders ? (
                                                <Link
                                                    href={`/orders/${o.id}`}
                                                    className="font-mono hover:text-navy"
                                                >
                                                    {o.order_number}
                                                </Link>
                                            ) : (
                                                <span className="font-mono">
                                                    {o.order_number}
                                                </span>
                                            )}
                                        </p>
                                        <p className="mt-0.5 truncate text-[11px] text-text-muted">
                                            {o.items}
                                        </p>
                                        <p className="text-[11px] text-text-muted">
                                            {o.buyer_name ?? "Pembeli"} ·{" "}
                                            {o.ordered_at
                                                ? formatDateTime(o.ordered_at)
                                                : "-"}
                                        </p>
                                    </div>
                                    <div className="shrink-0 text-right">
                                        <p className="text-sm font-bold text-text-primary tabular-nums">
                                            {o.pcs} pcs
                                        </p>
                                        <p
                                            className={`text-[10px] font-semibold ${o.stock_deducted ? "text-emerald-700" : "text-amber-700"}`}
                                        >
                                            {o.stock_deducted
                                                ? "Stok sudah dipotong"
                                                : "Stok belum dipotong"}
                                        </p>
                                    </div>
                                </li>
                            ))}
                        </ul>
                    )}
                    {data.waiting.length > 8 && canOpenOrders ? (
                        <Link
                            href="/orders?status=ready_to_ship"
                            className="mt-2 inline-block text-xs font-semibold text-navy hover:underline"
                        >
                            Lihat {data.waiting.length - 8} pesanan lainnya
                        </Link>
                    ) : null}
                </div>

                <div className="min-w-0">
                    <h3 className="mb-2 text-xs font-semibold text-text-primary">
                        Stok per produk
                    </h3>
                    {data.products.length === 0 ? (
                        <p className="rounded-xl border border-dashed border-border-subtle px-3 py-4 text-center text-xs text-text-muted">
                            Belum ada stok keluar dalam 30 hari terakhir.
                        </p>
                    ) : (
                        <div className="overflow-x-auto rounded-xl border border-border-subtle">
                            <table className="w-full min-w-[26rem] text-xs">
                                <thead className="bg-surface-muted/60 text-[11px] text-text-muted">
                                    <tr>
                                        <th className="px-3 py-2 text-left font-semibold">
                                            Produk
                                        </th>
                                        <th className="px-2 py-2 text-right font-semibold">
                                            Stok fisik
                                        </th>
                                        <th className="px-2 py-2 text-right font-semibold">
                                            Dipesan belum dikirim
                                        </th>
                                        <th className="px-2 py-2 text-right font-semibold">
                                            Sisa bisa dijual
                                        </th>
                                        <th className="px-3 py-2 text-right font-semibold">
                                            Keluar 30 hari
                                        </th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-border-subtle">
                                    {products.map((p) => (
                                        <tr key={p.id}>
                                            <td className="max-w-[14rem] px-3 py-2">
                                                <p className="truncate font-medium text-text-primary">
                                                    {p.name}
                                                </p>
                                                <p className="font-mono text-[10px] text-text-muted">
                                                    {p.sku}
                                                </p>
                                            </td>
                                            <td className="px-2 py-2 text-right tabular-nums">
                                                {num(p.physical)}
                                            </td>
                                            <td
                                                className={`px-2 py-2 text-right tabular-nums ${p.waiting > 0 ? "font-semibold text-amber-700" : "text-text-muted"}`}
                                            >
                                                {num(p.waiting)}
                                            </td>
                                            <td
                                                className={`px-2 py-2 text-right font-semibold tabular-nums ${p.sellable <= 0 ? "text-rose-700" : "text-text-primary"}`}
                                            >
                                                {num(p.sellable)}
                                            </td>
                                            <td className="px-3 py-2 text-right text-text-muted tabular-nums">
                                                {num(p.out_30d)}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    )}
                    {data.products.length > 8 ? (
                        <button
                            type="button"
                            onClick={() => setShowAll((v) => !v)}
                            className="mt-2 text-xs font-semibold text-navy hover:underline"
                        >
                            {showAll
                                ? "Tampilkan lebih sedikit"
                                : `Tampilkan semua ${data.products.length} produk`}
                        </button>
                    ) : null}
                </div>
            </div>
        </section>
    );
}

function Stat({
    label,
    value,
    hint,
    tone = "plain",
}: {
    label: string;
    value: string;
    hint?: string;
    tone?: "plain" | "warn";
}) {
    return (
        <div
            className={`rounded-xl border p-3 ${tone === "warn" ? "border-amber-200 bg-amber-50" : "border-border-subtle bg-surface"}`}
        >
            <p className="text-[11px] font-semibold text-text-muted">{label}</p>
            <p className="mt-1 text-base font-bold text-text-primary tabular-nums">
                {value}
            </p>
            {hint ? (
                <p className="text-[11px] text-text-muted">{hint}</p>
            ) : null}
        </div>
    );
}
