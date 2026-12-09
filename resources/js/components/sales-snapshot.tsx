import { Link } from "@inertiajs/react";
import { AlertTriangle, ArrowRight } from "lucide-react";
import { channelColorHex, formatGrowth } from "@/lib/format";

type ChannelCode = "web_junso" | "shopee" | "tiktok";

export type SalesSnapshotProduct = {
    id: number;
    sku: string;
    name: string;
    total_out: number;
    growth: number | null;
    channels: Record<ChannelCode, number>;
    stock: number;
    days_left: number | null;
};

export type SalesSnapshot = {
    days: number;
    is_all_time?: boolean;
    total_units: number;
    units_growth: number | null;
    top: SalesSnapshotProduct[];
    stock_risks: SalesSnapshotProduct[];
    live_units: number;
    content_units: number;
};

const CHANNELS: Array<{ code: ChannelCode; label: string }> = [
    { code: "web_junso", label: "Web" },
    { code: "shopee", label: "Shopee" },
    { code: "tiktok", label: "TikTok" },
];

const nf = (n: number) => n.toLocaleString("id-ID");

/**
 * Ringkasan pcs terjual per produk N hari terakhir (tanpa rupiah), dipakai
 * di Beranda Owner dan Karyawan. Rincian lengkap ada di /sales-analytics.
 */
export function SalesSnapshotBody({ snapshot }: { snapshot: SalesSnapshot }) {
    const max = Math.max(1, ...snapshot.top.map((p) => p.total_out));

    return (
        <div className="space-y-4">
            <div className="flex flex-wrap items-baseline gap-x-3 gap-y-1">
                <p className="text-xl font-semibold text-text-primary tabular-nums">
                    {nf(snapshot.total_units)} pcs
                </p>
                <span className="text-xs text-text-muted">
                    {snapshot.is_all_time
                        ? "Semua periode tercatat"
                        : `${snapshot.days} hari terakhir`}
                    {!snapshot.is_all_time &&
                        snapshot.units_growth !== null &&
                        ` · ${formatGrowth(snapshot.units_growth)} vs sebelumnya`}
                </span>
                {(snapshot.live_units > 0 || snapshot.content_units > 0) && (
                    <span className="text-xs text-text-muted">
                        · Live {nf(snapshot.live_units)} · Konten{" "}
                        {nf(snapshot.content_units)} pcs
                    </span>
                )}
            </div>

            {snapshot.top.length === 0 ? (
                <p className="rounded-xl border border-dashed border-border-subtle bg-surface-muted/40 px-3 py-4 text-center text-xs text-text-muted">
                    Belum ada produk terjual dalam {snapshot.days} hari
                    terakhir.
                </p>
            ) : (
                <ul className="space-y-2.5">
                    {snapshot.top.map((p) => (
                        <li key={p.id}>
                            <div className="flex items-baseline justify-between gap-3 text-[13px]">
                                <span className="truncate font-medium text-text-primary">
                                    {p.name}
                                </span>
                                <span className="shrink-0 text-text-muted tabular-nums">
                                    {nf(p.total_out)} pcs
                                </span>
                            </div>
                            <div className="mt-1 flex h-1.5 overflow-hidden rounded-full bg-surface-muted">
                                {CHANNELS.map((c) =>
                                    p.channels[c.code] > 0 ? (
                                        <div
                                            key={c.code}
                                            title={`${c.label}: ${p.channels[c.code]} pcs`}
                                            style={{
                                                width: `${(p.channels[c.code] / max) * 100}%`,
                                                backgroundColor:
                                                    channelColorHex(c.code),
                                            }}
                                        />
                                    ) : null,
                                )}
                            </div>
                        </li>
                    ))}
                </ul>
            )}

            {snapshot.stock_risks.length > 0 && (
                <div className="space-y-1.5 rounded-xl border border-amber-200 bg-amber-50/60 p-3">
                    <p className="flex items-center gap-1.5 text-xs font-semibold text-amber-800">
                        <AlertTriangle className="h-3.5 w-3.5" />
                        Perkiraan stok habis menurut laju jual saat ini
                    </p>
                    {snapshot.stock_risks.map((p) => (
                        <div
                            key={p.id}
                            className="flex items-center justify-between gap-2 text-xs"
                        >
                            <span className="truncate text-text-primary">
                                {p.name}
                            </span>
                            <span
                                className={`shrink-0 font-semibold tabular-nums ${
                                    (p.days_left ?? 99) <= 7
                                        ? "text-danger"
                                        : "text-amber-800"
                                }`}
                            >
                                ±{nf(p.days_left ?? 0)} hari · stok{" "}
                                {nf(p.stock)}
                            </span>
                        </div>
                    ))}
                </div>
            )}

            <Link
                href="/sales-analytics"
                className="inline-flex items-center gap-1 text-xs font-semibold text-navy hover:underline"
            >
                Lihat analisis penjualan lengkap
                <ArrowRight className="h-3.5 w-3.5" />
            </Link>
        </div>
    );
}
