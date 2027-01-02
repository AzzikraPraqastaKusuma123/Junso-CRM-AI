import {
    AlertTriangle,
    CheckCircle2,
    ChevronDown,
    ChevronUp,
    ExternalLink,
    Info,
    RefreshCw,
    Sparkles,
    Table2,
    X,
} from "lucide-react";
import { useCallback, useEffect, useMemo, useState } from "react";
import {
    BoldText,
    clock,
    compact,
    duration,
    fmt,
    rupiah,
} from "@/components/live-monitor";
import { useModalBehavior } from "@/hooks/use-modal-behavior";

export type TrafficSourceRow = {
    code: string;
    name: string;
    parent: string | null;
    impressions: number;
    views: number;
    enter_room_rate_pct: number;
    product_click_rate_pct: number;
    ctor_sku_pct: number;
    impressions_share_pct: number;
    views_share_pct: number;
    gmv_share_pct: number;
    gmv_idr: number | null;
};

export type PinnedProductRow = {
    product_id: string;
    sku: string;
    name: string;
    impressions: number;
    clicks: number;
    atc: number;
    ctr_pct: number;
    ctor_main_pct: number;
    ctor_sku_pct: number;
    main_orders: number;
    sku_orders: number;
    created_sku_orders: number;
    items_sold: number;
    customers: number;
    payment_rate_pct: number;
    pinned: boolean;
    direct_gmv: number | null;
    avg_price: number | null;
    watch_gpm: number | null;
};

export type StoryPoint = {
    t: string;
    viewers: number;
    engaged: number;
    entering: number;
    views: number;
    impressions: number;
    likes: number;
    comments: number;
    shares: number;
    clicks: number;
    atc: number;
    orders: number;
    units: number;
    gmv: number | null;
};

export type LiveSessionDetail = {
    id: number;
    external_id?: string | null;
    host_name: string;
    title: string | null;
    platform: string;
    source: string;
    live_url: string | null;
    started_at: string;
    ended_at: string | null;
    minutes: number;
    views: number;
    live_impressions: number;
    enter_room_rate_pct: number;
    unique_viewers: number;
    peak: number;
    acu: number;
    engaged_viewers: number;
    over_1m_view_rate_pct: number;
    avg_watch_seconds: number;
    likes: number;
    comments: number;
    comment_rate_pct: number;
    shares: number;
    new_followers: number;
    product_clicks: number;
    add_to_cart_count: number;
    product_impressions: number;
    products_pinned: number;
    ctr_pct: number;
    click_to_order_pct: number;
    ctor_sku_pct: number;
    order_rate_sku_pct: number;
    payment_rate_pct: number;
    orders: number;
    main_orders: number;
    created_sku_orders: number;
    buyers: number;
    units: number;
    gmv: number | null;
    attributed_gmv: number | null;
    watch_gpm: number | null;
    show_gpm: number | null;
    gmv_per_hour: number | null;
    avg_price: number | null;
    aov: number | null;
    ad_spend: number | null;
    roas: number | null;
    orders_per_1000: number | null;
    snapshots: number;
    notes: string | null;
    created_by: string | null;
    traffic_sources: TrafficSourceRow[];
    pinned_products: PinnedProductRow[];
    extra_metrics?: Record<string, unknown>;
    products: { sku: string; name: string; units: number }[];
    story: StoryPoint[];
};

type FunnelStage = {
    key: string;
    label: string;
    metric: string;
    status: "strong" | "ok" | "leak" | "no_data";
    note: string;
};

type SessionAiAnalysis = {
    session_id: number;
    platform: string;
    verdict: { tone: string; title: string; subtitle: string };
    summary: string;
    engine: string;
    funnel_stages: FunnelStage[];
    actions: { owner: string; title: string; detail: string }[];
    generated_at: string;
};

function fmtPct(v: number): string {
    if (!Number.isFinite(v) || v <= 0) {
        return "0%";
    }
    return `${v.toLocaleString("id-ID", { maximumFractionDigits: 2 })}%`;
}

function fmtWatch(seconds: number): string {
    if (seconds <= 0) {
        return "–";
    }
    const h = Math.floor(seconds / 3600);
    const m = Math.floor((seconds % 3600) / 60);
    const s = seconds % 60;
    if (h > 0) {
        return `${String(h).padStart(2, "0")}:${String(m).padStart(2, "0")}:${String(s).padStart(2, "0")}`;
    }
    if (m > 0) {
        return `${m} mnt ${s} dtk`;
    }
    return `${s} dtk`;
}

function fmtWatchClock(seconds: number): string {
    if (seconds <= 0) {
        return "00:00:00";
    }
    const h = Math.floor(seconds / 3600);
    const m = Math.floor((seconds % 3600) / 60);
    const s = seconds % 60;
    return `${String(h).padStart(2, "0")}:${String(m).padStart(2, "0")}:${String(s).padStart(2, "0")}`;
}

function dateLong(iso: string): string {
    return new Date(iso).toLocaleDateString("id-ID", {
        weekday: "short",
        day: "numeric",
        month: "short",
        year: "numeric",
        timeZone: "Asia/Jakarta",
    });
}

/** Agregasi titik per menit ke bucket 5 menit (seperti LIVE Dashboard TikTok Shop). */
function aggregateFiveMin(points: StoryPoint[]): StoryPoint[] {
    if (points.length <= 24) {
        return points;
    }
    const buckets: StoryPoint[] = [];
    for (let i = 0; i < points.length; i += 5) {
        const slice = points.slice(i, i + 5);
        const last = slice[slice.length - 1];
        const first = slice[0];
        buckets.push({
            t: first.t,
            viewers: Math.max(...slice.map((p) => p.viewers)),
            engaged: Math.max(...slice.map((p) => p.engaged)),
            entering: slice.reduce((acc, p) => acc + p.entering, 0),
            views: last.views,
            impressions: slice.reduce((acc, p) => acc + p.impressions, 0),
            likes: slice.reduce((acc, p) => acc + p.likes, 0),
            comments: slice.reduce((acc, p) => acc + p.comments, 0),
            shares: slice.reduce((acc, p) => acc + p.shares, 0),
            clicks: slice.reduce((acc, p) => acc + p.clicks, 0),
            atc: slice.reduce((acc, p) => acc + p.atc, 0),
            orders: slice.reduce((acc, p) => acc + p.orders, 0),
            units: slice.reduce((acc, p) => acc + p.units, 0),
            gmv:
                slice[0].gmv === null
                    ? null
                    : slice.reduce((acc, p) => acc + (p.gmv ?? 0), 0),
        });
    }
    return buckets;
}

/** Grafik garis dual-series yang bersih dan ringan (tanpa dekorasi berlebih). */
function DualTrendChart({
    title,
    subtitle,
    points,
    series,
}: {
    title: string;
    subtitle?: string;
    points: StoryPoint[];
    series: {
        label: string;
        colorClass: string;
        dotClass: string;
        value: (p: StoryPoint) => number;
    }[];
}) {
    if (points.length < 2) {
        return (
            <div className="rounded-lg border border-border-subtle bg-surface p-3">
                <p className="text-[12.5px] font-semibold text-text-primary">
                    {title}
                </p>
                <p className="mt-2 text-[11.5px] text-text-muted">
                    Belum cukup titik interval untuk menggambar grafik tren.
                </p>
            </div>
        );
    }

    const W = 360;
    const H = 104;
    const padX = 6;
    const padY = 10;

    return (
        <div className="rounded-lg border border-border-subtle bg-surface p-3">
            <div className="flex flex-wrap items-baseline justify-between gap-2">
                <div>
                    <p className="text-[12.5px] font-semibold text-text-primary">
                        {title}
                    </p>
                    {subtitle && (
                        <p className="text-[11px] text-text-muted">{subtitle}</p>
                    )}
                </div>
                <div className="flex flex-wrap items-center gap-3 text-[11px] text-text-secondary">
                    {series.map((s) => (
                        <span key={s.label} className="inline-flex items-center gap-1">
                            <span className={`h-2 w-2 rounded-full ${s.dotClass}`} />
                            {s.label}
                        </span>
                    ))}
                </div>
            </div>
            <svg
                viewBox={`0 0 ${W} ${H}`}
                className="mt-2.5 h-28 w-full"
                role="img"
                aria-label={title}
            >
                <line
                    x1={padX}
                    y1={H - padY}
                    x2={W - padX}
                    y2={H - padY}
                    className="stroke-border-subtle"
                    strokeWidth="1"
                />
                <line
                    x1={padX}
                    y1={H / 2}
                    x2={W - padX}
                    y2={H / 2}
                    className="stroke-border-subtle/70"
                    strokeDasharray="3 3"
                    strokeWidth="1"
                />
                {series.map((s) => {
                    const vals = points.map((p) => Math.max(0, s.value(p)));
                    const maxVal = Math.max(1, ...vals);
                    const d = vals
                        .map((v, idx) => {
                            const x =
                                padX +
                                (idx / Math.max(1, vals.length - 1)) *
                                    (W - padX * 2);
                            const y =
                                H - padY - (v / maxVal) * (H - padY * 2);
                            return `${idx === 0 ? "M" : "L"}${x.toFixed(1)},${y.toFixed(1)}`;
                        })
                        .join(" ");
                    return (
                        <path
                            key={s.label}
                            d={d}
                            fill="none"
                            className={s.colorClass}
                            strokeWidth="1.75"
                            strokeLinecap="round"
                            strokeLinejoin="round"
                            vectorEffect="non-scaling-stroke"
                        />
                    );
                })}
            </svg>
            <div className="mt-1 flex justify-between text-[10.5px] text-text-muted tabular-nums">
                <span>{clock(points[0].t)} WIB</span>
                <span>
                    {clock(points[Math.floor(points.length / 2)].t)} WIB
                </span>
                <span>{clock(points[points.length - 1].t)} WIB</span>
            </div>
        </div>
    );
}

/** Render narasi analisis AI (paragraf + daftar bullet + penebalan angka). */
export function MarketingProse({ text }: { text: string }) {
    const blocks = text
        .split(/\n{2,}/)
        .map((b) => b.trim())
        .filter(Boolean);

    return (
        <div className="max-w-[72ch] space-y-2.5 text-[13.5px] leading-relaxed text-text-secondary">
            {blocks.map((block, idx) => {
                const lines = block.split("\n").map((l) => l.trim());
                const isList = lines.every(
                    (l) => l.startsWith("- ") || l.startsWith("* ") || /^\d+\.\s/.test(l),
                );
                if (isList) {
                    return (
                        <ul key={idx} className="space-y-1.5 pl-4">
                            {lines.map((line, li) => (
                                <li key={li} className="list-disc">
                                    <BoldText
                                        text={line.replace(/^([-*]|\d+\.)\s+/, "")}
                                    />
                                </li>
                            ))}
                        </ul>
                    );
                }
                if (lines.length > 1 && lines.slice(1).every((l) => l.startsWith("- ") || l.startsWith("* "))) {
                    return (
                        <div key={idx} className="space-y-1">
                            <p className="text-text-primary">
                                <BoldText text={lines[0]} />
                            </p>
                            <ul className="space-y-1 pl-4">
                                {lines.slice(1).map((line, li) => (
                                    <li key={li} className="list-disc">
                                        <BoldText text={line.replace(/^[-*]\s+/, "")} />
                                    </li>
                                ))}
                            </ul>
                        </div>
                    );
                }
                return (
                    <p key={idx}>
                        <BoldText text={block.replace(/\n/g, " ")} />
                    </p>
                );
            })}
        </div>
    );
}

const STAGE_STYLE: Record<FunnelStage["status"], { dot: string; badge: string; label: string }> = {
    strong: {
        dot: "bg-emerald-600",
        badge: "bg-emerald-50 text-emerald-800 border-emerald-200",
        label: "Kuat",
    },
    ok: {
        dot: "bg-sky-600",
        badge: "bg-sky-50 text-sky-800 border-sky-200",
        label: "Cukup",
    },
    leak: {
        dot: "bg-rose-600",
        badge: "bg-rose-50 text-rose-800 border-rose-200",
        label: "Perlu Benahi",
    },
    no_data: {
        dot: "bg-slate-400",
        badge: "bg-surface-muted text-text-muted border-border-subtle",
        label: "Terbatas",
    },
};

export function LiveSessionInsightDrawer({
    id,
    financial,
    onClose,
}: {
    id: number;
    financial: boolean;
    onClose: () => void;
}) {
    const [data, setData] = useState<LiveSessionDetail | null>(null);
    const [error, setError] = useState(false);
    const [analysis, setAnalysis] = useState<SessionAiAnalysis | null>(null);
    const [loadingAi, setLoadingAi] = useState(false);
    const [aiError, setAiError] = useState<string | null>(null);
    const [showMinuteTable, setShowMinuteTable] = useState(false);

    useModalBehavior(true, onClose);

    useEffect(() => {
        const ctrl = new AbortController();
        setData(null);
        setError(false);
        setAnalysis(null);
        setAiError(null);
        setShowMinuteTable(false);

        fetch(`/live/sessions/${id}`, {
            headers: { Accept: "application/json" },
            credentials: "same-origin",
            signal: ctrl.signal,
        })
            .then((r) => {
                if (!r.ok) {
                    throw new Error(String(r.status));
                }
                return r.json() as Promise<LiveSessionDetail>;
            })
            .then(setData)
            .catch((e: unknown) => {
                if (!(e instanceof DOMException && e.name === "AbortError")) {
                    setError(true);
                }
            });

        return () => {
            ctrl.abort();
        };
    }, [id]);

    const loadAnalysis = useCallback(
        async (refresh: boolean) => {
            setLoadingAi(true);
            setAiError(null);
            try {
                const res = await fetch(
                    `/live/sessions/${id}/analysis${refresh ? "?refresh=1" : ""}`,
                    {
                        headers: { Accept: "application/json" },
                        credentials: "same-origin",
                    },
                );
                const payload = (await res.json().catch(() => null)) as
                    | (SessionAiAnalysis & { message?: string })
                    | null;
                if (res.ok && payload) {
                    setAnalysis(payload);
                } else {
                    setAiError(
                        payload?.message ||
                            `Gagal memuat analisis sesi LIVE (HTTP ${res.status}).`,
                    );
                }
            } catch {
                setAiError(
                    "Tidak dapat terhubung ke server saat memuat analisis sesi LIVE.",
                );
            } finally {
                setLoadingAi(false);
            }
        },
        [id],
    );

    useEffect(() => {
        if (data !== null && analysis === null && aiError === null) {
            void loadAnalysis(false);
        }
    }, [data, analysis, aiError, loadAnalysis]);

    const isShopee = data?.platform === "shopee";
    const chartPoints = useMemo(
        () => (data ? aggregateFiveMin(data.story) : []),
        [data],
    );

    const tiktokMetricCells: [string, string][] = useMemo(() => {
        if (!data || isShopee) {
            return [];
        }
        const cells: [string, string][] = [];
        if (financial && data.ad_spend !== null && data.ad_spend > 0) {
            cells.push([
                "Ads Cost",
                `${rupiah(data.ad_spend)}${data.roas ? ` (ROAS ${data.roas}x)` : ""}`,
            ]);
        }
        cells.push(
            ["Impressions", fmt(data.live_impressions)],
            ["Enter Room Rate", fmtPct(data.enter_room_rate_pct)],
            ["Views", fmt(data.views)],
            ["Unique Viewers", fmt(data.unique_viewers)],
            ["Avg. Viewing Duration", fmtWatch(data.avg_watch_seconds)],
            [
                "Betah > 1 Menit",
                data.engaged_viewers > 0
                    ? `${fmt(data.engaged_viewers)} (${fmtPct(data.over_1m_view_rate_pct)})`
                    : "–",
            ],
            [
                "PCU / ACU",
                `${data.peak > 0 ? fmt(data.peak) : "–"} / ${data.acu > 0 ? fmt(data.acu) : "–"}`,
            ],
            [
                "Interaksi",
                `${compact(data.likes)} like · ${fmt(data.comments)} komen · ${fmt(data.shares)} share`,
            ],
            ["Product Click Rate (CTR)", fmtPct(data.ctr_pct)],
            [
                "Main Orders",
                fmt(data.main_orders > 0 ? data.main_orders : data.orders),
            ],
            ["CTOR (Main Orders)", fmtPct(data.click_to_order_pct)],
            [
                "Created SKU Orders",
                fmt(
                    data.created_sku_orders > 0
                        ? data.created_sku_orders
                        : data.orders,
                ),
            ],
            ["CTOR (SKU Orders)", fmtPct(data.ctor_sku_pct)],
            ["Order Rate (SKU)", fmtPct(data.order_rate_sku_pct)],
            [
                "Klik Produk / ATC",
                `${fmt(data.product_clicks)} klik${data.add_to_cart_count > 0 ? ` · ${fmt(data.add_to_cart_count)} ATC` : ""}`,
            ],
            ["Pembeli Unik", fmt(data.buyers)],
        );

        if (financial) {
            cells.push(
                [
                    "Watch GPM",
                    data.watch_gpm && data.watch_gpm > 0
                        ? rupiah(data.watch_gpm)
                        : "–",
                ],
                [
                    "GMV per Jam",
                    data.gmv_per_hour && data.gmv_per_hour > 0
                        ? rupiah(data.gmv_per_hour)
                        : "–",
                ],
                [
                    "AOV / Avg. Price",
                    data.aov && data.aov > 0
                        ? rupiah(data.aov)
                        : data.avg_price && data.avg_price > 0
                          ? rupiah(data.avg_price)
                          : "–",
                ],
                [
                    "Attributed GMV",
                    data.attributed_gmv !== null
                        ? rupiah(data.attributed_gmv)
                        : "–",
                ],
            );
        } else {
            cells.push(
                [
                    "Order / 1.000 View",
                    data.orders_per_1000 !== null
                        ? `${data.orders_per_1000} pesanan`
                        : "–",
                ],
                [
                    "Payment Rate",
                    data.payment_rate_pct > 0
                        ? fmtPct(data.payment_rate_pct)
                        : "–",
                ],
                ["Impresi Produk", fmt(data.product_impressions)],
                ["Produk Dipin", fmt(data.products_pinned)],
            );
        }
        return cells;
    }, [data, financial, isShopee]);

    const shopeeMetricCells: [string, string][] = useMemo(() => {
        if (!data || !isShopee) {
            return [];
        }
        return [
            ["Total Views", fmt(data.views)],
            ["Avg. Viewing Duration", fmtWatchClock(data.avg_watch_seconds)],
            ["Comments Rate", fmtPct(data.comment_rate_pct)],
            financial
                ? [
                      "GPM (Rp)",
                      data.watch_gpm && data.watch_gpm > 0
                          ? rupiah(data.watch_gpm)
                          : "–",
                  ]
                : ["Total Likes", fmt(data.likes)],
            ["Orders", fmt(data.orders)],
            financial
                ? [
                      "ABS (Rp)",
                      data.aov && data.aov > 0 ? rupiah(data.aov) : "–",
                  ]
                : ["Total Shares", fmt(data.shares)],
            ["Total Viewers", fmt(data.unique_viewers)],
            ["PCU", data.peak > 0 ? fmt(data.peak) : "–"],
            ["CTR", fmtPct(data.ctr_pct)],
            ["Click to Order Rate", fmtPct(data.click_to_order_pct)],
            ["Buyers", fmt(data.buyers)],
            ["Items Sold", fmt(data.units)],
        ];
    }, [data, financial, isShopee]);

    return (
        <div
            className="fixed inset-0 z-50 flex items-end justify-center bg-black/45 sm:items-stretch sm:justify-end"
            onClick={onClose}
        >
            <aside
                role="dialog"
                aria-modal="true"
                aria-label="Detail Hasil LIVE"
                onClick={(e) => e.stopPropagation()}
                className="flex max-h-[94dvh] w-full flex-col overflow-hidden rounded-t-[12px] bg-surface-muted shadow-xl sm:max-h-none sm:max-w-3xl sm:rounded-none xl:max-w-4xl"
            >
                {/* Header Drawer */}
                <div className="flex items-start justify-between gap-3 border-b border-border-subtle bg-surface px-4 py-3 sm:px-5">
                    <div className="min-w-0">
                        <div className="flex flex-wrap items-center gap-2">
                            <span
                                className={`inline-flex items-center rounded-md px-2 py-0.5 text-[11px] font-semibold ${
                                    isShopee
                                        ? "bg-orange-50 text-orange-800 border border-orange-200"
                                        : "bg-navy text-white"
                                }`}
                            >
                                {isShopee ? "Shopee LIVE Insight" : "TikTok LIVE Dashboard"}
                            </span>
                            {isShopee &&
                                typeof data?.extra_metrics?.order_type === "string" && (
                                    <span className="rounded-md border border-border-subtle bg-surface-muted px-2 py-0.5 text-[11px] text-text-secondary">
                                        {data.extra_metrics.order_type}
                                    </span>
                                )}
                            {data?.external_id && (
                                <span className="font-mono text-[11px] text-text-muted">
                                    ID {data.external_id}
                                </span>
                            )}
                        </div>
                        <h2 className="mt-1 truncate text-[16px] font-semibold text-text-primary">
                            {data ? data.host_name : "Memuat data LIVE..."}
                            {data?.title ? ` — ${data.title}` : ""}
                        </h2>
                        {data && (
                            <p className="mt-0.5 text-[12px] text-text-muted tabular-nums">
                                {dateLong(data.started_at)} · {clock(data.started_at)}
                                {data.ended_at ? `–${clock(data.ended_at)}` : ""} WIB · Durasi{" "}
                                {duration(data.minutes)}
                            </p>
                        )}
                    </div>
                    <div className="flex shrink-0 items-center gap-1.5">
                        {data?.live_url && (
                            <a
                                href={data.live_url}
                                target="_blank"
                                rel="noreferrer noopener"
                                className="inline-flex h-8 items-center gap-1 rounded-lg bg-navy px-2.5 text-xs font-medium text-white hover:bg-navy-hover"
                            >
                                <ExternalLink className="h-3.5 w-3.5" />
                                {isShopee ? "Buka Shopee" : "Buka TikTok"}
                            </a>
                        )}
                        <button
                            type="button"
                            onClick={onClose}
                            aria-label="Tutup"
                            className="rounded-lg p-1.5 text-text-muted hover:bg-surface-muted hover:text-text-primary"
                        >
                            <X className="h-4 w-4" />
                        </button>
                    </div>
                </div>

                {/* Body */}
                <div className="min-h-0 flex-1 space-y-4 overflow-y-auto px-4 py-4 sm:px-5">
                    {error ? (
                        <div className="rounded-lg border border-border-subtle bg-surface p-5 text-sm text-text-muted">
                            Sesi LIVE ini tidak ditemukan atau gagal dimuat.
                        </div>
                    ) : data === null ? (
                        <div className="space-y-3" aria-busy="true">
                            {[0, 1, 2, 3].map((i) => (
                                <div
                                    key={i}
                                    className="h-20 animate-pulse rounded-lg bg-surface"
                                />
                            ))}
                        </div>
                    ) : (
                        <>
                            {/* 1. HERO + METRIC GRID RESMI */}
                            {isShopee ? (
                                <section className="overflow-hidden rounded-[10px] border border-border-subtle bg-surface">
                                    <div className="border-b border-border-subtle bg-navy px-5 py-4 text-white">
                                        <p className="text-[11.5px] font-medium text-white/75">
                                            {financial ? "Sales (Rp)" : "Total Pesanan dan Terjual"}
                                        </p>
                                        <p className="mt-0.5 text-[20px] leading-tight font-semibold tracking-tight tabular-nums sm:text-[22px]">
                                            {financial && data.gmv !== null
                                                ? rupiah(data.gmv)
                                                : `${fmt(data.orders)} pesanan · ${fmt(data.units)} pcs`}
                                        </p>
                                        <div className="mt-3 grid grid-cols-1 gap-2 min-[360px]:grid-cols-3">
                                            {[
                                                ["Engaged Viewer", fmt(data.engaged_viewers)],
                                                ["Comments", fmt(data.comments)],
                                                ["ATC", fmt(data.add_to_cart_count)],
                                            ].map(([label, val]) => (
                                                <div
                                                    key={label}
                                                    className="rounded-lg border border-white/15 bg-white/10 px-2.5 py-2 sm:px-3"
                                                >
                                                    <p className="text-[11px] text-white/75">
                                                        {label}
                                                    </p>
                                                    <p className="mt-0.5 text-[16px] font-semibold tabular-nums sm:text-[18px]">
                                                        {val}
                                                    </p>
                                                </div>
                                            ))}
                                        </div>
                                    </div>
                                    <div className="grid grid-cols-2 gap-px bg-border-subtle sm:grid-cols-3 lg:grid-cols-6">
                                        {shopeeMetricCells.map(([label, val]) => (
                                            <div key={label} className="bg-surface px-3 py-2.5">
                                                <p className="text-[11px] text-text-muted">
                                                    {label}
                                                </p>
                                                <p className="mt-0.5 text-[14.5px] font-semibold text-text-primary tabular-nums">
                                                    {val}
                                                </p>
                                            </div>
                                        ))}
                                    </div>
                                </section>
                            ) : (
                                <section className="overflow-hidden rounded-[10px] border border-border-subtle bg-surface">
                                    <div className="flex flex-wrap items-end justify-between gap-4 border-b border-border-subtle bg-navy px-5 py-4 text-white">
                                        <div>
                                            <p className="text-[11.5px] font-medium text-white/75">
                                                {financial ? "Direct GMV (Rp)" : "Pesanan LIVE"}
                                            </p>
                                            <p className="mt-0.5 text-[20px] leading-tight font-semibold tracking-tight tabular-nums sm:text-[22px]">
                                                {financial && data.gmv !== null
                                                    ? rupiah(data.gmv)
                                                    : `${fmt(data.orders)} pesanan`}
                                            </p>
                                        </div>
                                        <div className="flex flex-wrap gap-5 tabular-nums">
                                            <div>
                                                <p className="text-[11px] text-white/75">
                                                    Items Sold
                                                </p>
                                                <p className="text-[18px] font-semibold">
                                                    {fmt(data.units)}
                                                </p>
                                            </div>
                                            <div>
                                                <p className="text-[11px] text-white/75">
                                                    Viewers
                                                </p>
                                                <p className="text-[18px] font-semibold">
                                                    {fmt(data.unique_viewers)}
                                                </p>
                                            </div>
                                            <div>
                                                <p className="text-[11px] text-white/75">
                                                    Views
                                                </p>
                                                <p className="text-[18px] font-semibold">
                                                    {fmt(data.views)}
                                                </p>
                                            </div>
                                        </div>
                                    </div>
                                    <div className="grid grid-cols-2 gap-px bg-border-subtle sm:grid-cols-4">
                                        {tiktokMetricCells.map(([label, val]) => (
                                            <div key={label} className="bg-surface px-3.5 py-2.5">
                                                <p className="text-[11px] text-text-muted">
                                                    {label}
                                                </p>
                                                <p className="mt-0.5 text-[14px] font-semibold text-text-primary tabular-nums">
                                                    {val}
                                                </p>
                                            </div>
                                        ))}
                                    </div>
                                </section>
                            )}

                            {/* 2. ANALISIS AI GAYA MANUSIA MARKETING */}
                            <section className="rounded-[10px] border border-border-subtle bg-surface p-4">
                                <div className="flex flex-wrap items-center justify-between gap-2 border-b border-border-subtle pb-2.5">
                                    <div className="flex items-center gap-2">
                                        <Sparkles className="h-4 w-4 text-navy" />
                                        <h3 className="text-[14px] font-semibold text-text-primary">
                                            Evaluasi Marketing Sesi Ini
                                        </h3>
                                        {analysis && (
                                            <span className="rounded-md border border-border-subtle bg-surface-muted px-2 py-0.5 text-[10.5px] font-medium text-text-secondary">
                                                {analysis.engine === "gemini"
                                                    ? "Head of Marketing AI"
                                                    : "Analisis Terukur"}
                                            </span>
                                        )}
                                    </div>
                                    <button
                                        type="button"
                                        onClick={() => void loadAnalysis(true)}
                                        disabled={loadingAi}
                                        className="inline-flex h-7 items-center gap-1 rounded-md border border-border-subtle bg-surface px-2.5 text-[11.5px] font-medium text-text-secondary hover:bg-surface-muted hover:text-text-primary disabled:opacity-60"
                                    >
                                        <RefreshCw
                                            className={`h-3 w-3 ${loadingAi ? "animate-spin" : ""}`}
                                        />
                                        {loadingAi ? "Menganalisis..." : "Analisis Ulang"}
                                    </button>
                                </div>

                                {aiError && (
                                    <div
                                        role="alert"
                                        className="mt-3 flex flex-wrap items-center justify-between gap-2 rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-xs text-rose-800"
                                    >
                                        <span>{aiError}</span>
                                        <button
                                            type="button"
                                            disabled={loadingAi}
                                            onClick={() => void loadAnalysis(true)}
                                            className="rounded-md border border-rose-300 bg-white px-2.5 py-1 text-[11px] font-semibold text-rose-800 hover:bg-rose-50 disabled:opacity-50"
                                        >
                                            Coba lagi
                                        </button>
                                    </div>
                                )}

                                {loadingAi && analysis === null ? (
                                    <div className="mt-3 space-y-2" aria-busy="true">
                                        <div className="h-3.5 w-3/4 animate-pulse rounded bg-surface-muted" />
                                        <div className="h-3 w-full animate-pulse rounded bg-surface-muted" />
                                        <div className="h-3 w-11/12 animate-pulse rounded bg-surface-muted" />
                                    </div>
                                ) : analysis ? (
                                    <div className="mt-3 space-y-4">
                                        {/* Verdict */}
                                        <div
                                            className={`flex items-start gap-2.5 rounded-lg border px-3.5 py-2.5 ${
                                                analysis.verdict.tone === "positive"
                                                    ? "border-emerald-200 bg-emerald-50/50 text-emerald-950"
                                                    : analysis.verdict.tone === "warning"
                                                      ? "border-amber-200 bg-amber-50/60 text-amber-950"
                                                      : "border-border-subtle bg-surface-muted/60 text-text-primary"
                                            }`}
                                        >
                                            {analysis.verdict.tone === "positive" ? (
                                                <CheckCircle2 className="mt-0.5 h-4 w-4 shrink-0 text-emerald-700" />
                                            ) : analysis.verdict.tone === "warning" ? (
                                                <AlertTriangle className="mt-0.5 h-4 w-4 shrink-0 text-amber-700" />
                                            ) : (
                                                <Info className="mt-0.5 h-4 w-4 shrink-0 text-navy" />
                                            )}
                                            <div>
                                                <p className="text-[13px] font-semibold">
                                                    {analysis.verdict.title}
                                                </p>
                                                <p className="mt-0.5 text-[12px] opacity-85">
                                                    {analysis.verdict.subtitle}
                                                </p>
                                            </div>
                                        </div>

                                        {/* 4-Stage Funnel Strip */}
                                        <div className="grid grid-cols-1 gap-2 sm:grid-cols-2 lg:grid-cols-4">
                                            {analysis.funnel_stages.map((st) => {
                                                const sty = STAGE_STYLE[st.status];
                                                return (
                                                    <div
                                                        key={st.key}
                                                        className="rounded-lg border border-border-subtle bg-surface-muted/35 p-2.5"
                                                    >
                                                        <div className="flex items-center justify-between gap-1">
                                                            <p className="text-[11px] font-semibold text-text-secondary">
                                                                {st.label}
                                                            </p>
                                                            <span
                                                                className={`inline-flex items-center gap-1 rounded border px-1.5 py-0.5 text-[10px] font-medium ${sty.badge}`}
                                                            >
                                                                <span
                                                                    className={`h-1.5 w-1.5 rounded-full ${sty.dot}`}
                                                                />
                                                                {sty.label}
                                                            </span>
                                                        </div>
                                                        <p className="mt-1 text-[12.5px] font-semibold text-text-primary tabular-nums">
                                                            {st.metric}
                                                        </p>
                                                        <p className="mt-1 text-[11px] leading-snug text-text-muted">
                                                            {st.note}
                                                        </p>
                                                    </div>
                                                );
                                            })}
                                        </div>

                                        {/* Narasi Lengkap Head of Marketing */}
                                        <MarketingProse text={analysis.summary} />

                                        {/* 3 Aksi Prioritas */}
                                        {analysis.actions.length > 0 && (
                                            <div className="border-t border-border-subtle pt-3">
                                                <p className="mb-2 text-[12px] font-semibold text-text-primary">
                                                    Rencana Aksi untuk LIVE Berikutnya
                                                </p>
                                                <ol className="space-y-2">
                                                    {analysis.actions.map((act, idx) => (
                                                        <li
                                                            key={act.title}
                                                            className="rounded-lg border border-border-subtle bg-surface-muted/30 px-3 py-2 text-[12.5px]"
                                                        >
                                                            <div className="flex flex-wrap items-center gap-2">
                                                                <span className="inline-flex h-5 w-5 shrink-0 items-center justify-center rounded-full bg-navy text-[11px] font-semibold text-white">
                                                                    {idx + 1}
                                                                </span>
                                                                <span className="font-semibold text-text-primary">
                                                                    {act.title}
                                                                </span>
                                                                <span className="ml-auto rounded border border-border-subtle bg-surface px-1.5 py-0.5 text-[10.5px] text-text-muted">
                                                                    {act.owner}
                                                                </span>
                                                            </div>
                                                            <p className="mt-1 pl-7 text-[12px] leading-relaxed text-text-secondary">
                                                                {act.detail}
                                                            </p>
                                                        </li>
                                                    ))}
                                                </ol>
                                            </div>
                                        )}
                                    </div>
                                ) : null}
                            </section>

                            {/* 3. GRAFIK TREN PERFORMA (TIKTOK 5-MENIT / SHOPEE 3-CHART) */}
                            {isShopee ? (
                                <div className="grid grid-cols-1 gap-3 md:grid-cols-3">
                                    <DualTrendChart
                                        title="Sales Trends"
                                        points={chartPoints}
                                        series={
                                            financial
                                                ? [
                                                      {
                                                          label: "Sales",
                                                          colorClass: "stroke-accent",
                                                          dotClass: "bg-accent",
                                                          value: (p) => p.gmv ?? 0,
                                                      },
                                                      {
                                                          label: "Orders",
                                                          colorClass: "stroke-navy",
                                                          dotClass: "bg-navy",
                                                          value: (p) => p.orders,
                                                      },
                                                  ]
                                                : [
                                                      {
                                                          label: "Orders",
                                                          colorClass: "stroke-navy",
                                                          dotClass: "bg-navy",
                                                          value: (p) => p.orders,
                                                      },
                                                      {
                                                          label: "Units",
                                                          colorClass: "stroke-emerald-600",
                                                          dotClass: "bg-emerald-600",
                                                          value: (p) => p.units,
                                                      },
                                                  ]
                                        }
                                    />
                                    <DualTrendChart
                                        title="Traffic Trends"
                                        points={chartPoints}
                                        series={[
                                            {
                                                label: "CCU",
                                                colorClass: "stroke-accent",
                                                dotClass: "bg-accent",
                                                value: (p) => p.viewers,
                                            },
                                            {
                                                label: "Engaged",
                                                colorClass: "stroke-emerald-600",
                                                dotClass: "bg-emerald-600",
                                                value: (p) => p.engaged,
                                            },
                                            {
                                                label: "Entering",
                                                colorClass: "stroke-navy",
                                                dotClass: "bg-navy",
                                                value: (p) => p.entering,
                                            },
                                        ]}
                                    />
                                    <DualTrendChart
                                        title="Interaction Trends"
                                        points={chartPoints}
                                        series={[
                                            {
                                                label: "Comment",
                                                colorClass: "stroke-accent",
                                                dotClass: "bg-accent",
                                                value: (p) => p.comments,
                                            },
                                            {
                                                label: "ATC",
                                                colorClass: "stroke-navy",
                                                dotClass: "bg-navy",
                                                value: (p) => p.atc,
                                            },
                                        ]}
                                    />
                                </div>
                            ) : (
                                <DualTrendChart
                                    title="Performance Trends"
                                    subtitle={
                                        data.story.length > 24
                                            ? `Agregasi interval 5 menit (${data.story.length} titik menit dari TikTok Shop)`
                                            : `${data.story.length} titik catatan performa LIVE`
                                    }
                                    points={chartPoints}
                                    series={
                                        financial
                                            ? [
                                                  {
                                                      label: "Direct GMV",
                                                      colorClass: "stroke-accent",
                                                      dotClass: "bg-accent",
                                                      value: (p) => p.gmv ?? 0,
                                                  },
                                                  {
                                                      label: "Impressions",
                                                      colorClass: "stroke-navy",
                                                      dotClass: "bg-navy",
                                                      value: (p) =>
                                                          p.impressions > 0
                                                              ? p.impressions
                                                              : p.viewers,
                                                  },
                                              ]
                                            : [
                                                  {
                                                      label: "Impressions",
                                                      colorClass: "stroke-navy",
                                                      dotClass: "bg-navy",
                                                      value: (p) =>
                                                          p.impressions > 0
                                                              ? p.impressions
                                                              : p.viewers,
                                                  },
                                                  {
                                                      label: "Penonton (CCU)",
                                                      colorClass: "stroke-emerald-600",
                                                      dotClass: "bg-emerald-600",
                                                      value: (p) => p.viewers,
                                                  },
                                              ]
                                    }
                                />
                            )}

                            {/* 4. SUMBER TRAFIK RESMI (Traffic Source — seperti TikTok LIVE Dashboard) */}
                            {data.traffic_sources.length > 0 && (
                                <section className="overflow-hidden rounded-[10px] border border-border-subtle bg-surface">
                                    <div className="border-b border-border-subtle px-4 py-2.5">
                                        <h3 className="text-[13.5px] font-semibold text-text-primary">
                                            Sumber Trafik (Traffic Source)
                                        </h3>
                                    </div>
                                    <div className="overflow-x-auto">
                                        <table className="w-full min-w-[560px] text-[12.5px] tabular-nums">
                                            <thead className="bg-surface-muted text-[11px] text-text-muted">
                                                <tr>
                                                    <th className="px-3.5 py-2 text-left font-medium">
                                                        Kanal
                                                    </th>
                                                    {financial && (
                                                        <th className="px-3 py-2 text-right font-medium">
                                                            Porsi GMV
                                                        </th>
                                                    )}
                                                    <th className="px-3 py-2 text-right font-medium">
                                                        Impresi
                                                    </th>
                                                    <th className="px-3 py-2 text-right font-medium">
                                                        Views
                                                    </th>
                                                    <th className="px-3 py-2 text-right font-medium">
                                                        Enter Rate
                                                    </th>
                                                    <th className="px-3 py-2 text-right font-medium">
                                                        Click Rate
                                                    </th>
                                                    <th className="px-3.5 py-2 text-right font-medium">
                                                        CTOR
                                                    </th>
                                                </tr>
                                            </thead>
                                            <tbody className="divide-y divide-border-subtle/70">
                                                {data.traffic_sources.map((ts) => {
                                                    const isChild = ts.parent !== null;
                                                    return (
                                                        <tr
                                                            key={`${ts.parent ?? "root"}-${ts.code}`}
                                                            className={
                                                                isChild
                                                                    ? "bg-surface-muted/35 text-text-secondary"
                                                                    : "font-medium text-text-primary"
                                                            }
                                                        >
                                                            <td className="px-3.5 py-2">
                                                                <div
                                                                    className={
                                                                        isChild ? "pl-4 text-[12px]" : ""
                                                                    }
                                                                >
                                                                    <span>{ts.name}</span>
                                                                    {!isChild && (
                                                                        <div className="mt-1 h-1.5 w-28 overflow-hidden rounded-full bg-surface-muted">
                                                                            <div
                                                                                className="h-full rounded-full bg-navy"
                                                                                style={{
                                                                                    width: `${Math.min(100, Math.max(2, ts.impressions_share_pct))}%`,
                                                                                }}
                                                                            />
                                                                        </div>
                                                                    )}
                                                                </div>
                                                            </td>
                                                            {financial && (
                                                                <td className="px-3 py-2 text-right whitespace-nowrap">
                                                                    <p>{fmtPct(ts.gmv_share_pct)}</p>
                                                                    {ts.gmv_idr !== null &&
                                                                        ts.gmv_idr > 0 && (
                                                                            <p className="text-[11px] font-normal text-text-muted">
                                                                                {rupiah(ts.gmv_idr)}
                                                                            </p>
                                                                        )}
                                                                </td>
                                                            )}
                                                            <td className="px-3 py-2 text-right whitespace-nowrap">
                                                                <p>{fmt(ts.impressions)}</p>
                                                                <p className="text-[11px] font-normal text-text-muted">
                                                                    {fmtPct(ts.impressions_share_pct)}
                                                                </p>
                                                            </td>
                                                            <td className="px-3 py-2 text-right whitespace-nowrap">
                                                                <p>{fmt(ts.views)}</p>
                                                                <p className="text-[11px] font-normal text-text-muted">
                                                                    {fmtPct(ts.views_share_pct)}
                                                                </p>
                                                            </td>
                                                            <td className="px-3 py-2 text-right">
                                                                {fmtPct(ts.enter_room_rate_pct)}
                                                            </td>
                                                            <td className="px-3 py-2 text-right">
                                                                {fmtPct(ts.product_click_rate_pct)}
                                                            </td>
                                                            <td className="px-3.5 py-2 text-right">
                                                                {fmtPct(ts.ctor_sku_pct)}
                                                            </td>
                                                        </tr>
                                                    );
                                                })}
                                            </tbody>
                                        </table>
                                    </div>
                                </section>
                            )}

                            {/* 5. TABEL PRODUK PIN / KERANJANG RESMI */}
                            {data.pinned_products.length > 0 && (
                                <section className="overflow-hidden rounded-[10px] border border-border-subtle bg-surface">
                                    <div className="border-b border-border-subtle px-4 py-2.5">
                                        <h3 className="text-[13.5px] font-semibold text-text-primary">
                                            {isShopee
                                                ? `Produk Keranjang Oranye (${data.pinned_products.length})`
                                                : `Performa Produk Pin LIVE (${data.pinned_products.length})`}
                                        </h3>
                                    </div>
                                    <div className="overflow-x-auto">
                                        <table className="w-full min-w-[600px] text-[12.5px] tabular-nums">
                                            <thead className="bg-surface-muted text-[11px] text-text-muted">
                                                <tr>
                                                    <th className="px-3.5 py-2 text-left font-medium">
                                                        # · Produk
                                                    </th>
                                                    {financial && (
                                                        <th className="px-3 py-2 text-right font-medium">
                                                            Direct GMV
                                                        </th>
                                                    )}
                                                    <th className="px-3 py-2 text-right font-medium">
                                                        Impresi
                                                    </th>
                                                    <th className="px-3 py-2 text-right font-medium">
                                                        Klik · CTR
                                                    </th>
                                                    <th className="px-3 py-2 text-right font-medium">
                                                        ATC
                                                    </th>
                                                    <th className="px-3 py-2 text-right font-medium">
                                                        Orders
                                                    </th>
                                                    <th className="px-3 py-2 text-right font-medium">
                                                        Terjual
                                                    </th>
                                                    <th className="px-3.5 py-2 text-right font-medium">
                                                        CTOR
                                                    </th>
                                                </tr>
                                            </thead>
                                            <tbody className="divide-y divide-border-subtle/70">
                                                {data.pinned_products.map((p, idx) => (
                                                    <tr
                                                        key={`${p.product_id}-${idx}`}
                                                        className="hover:bg-surface-muted/40"
                                                    >
                                                        <td className="max-w-64 px-3.5 py-2">
                                                            <div className="flex items-start gap-2">
                                                                <span className="mt-0.5 text-[11px] font-semibold text-text-muted">
                                                                    {idx + 1}
                                                                </span>
                                                                <div className="min-w-0">
                                                                    <p className="line-clamp-2 font-medium text-text-primary">
                                                                        {p.name}
                                                                    </p>
                                                                    <p className="text-[10.5px] text-text-muted">
                                                                        {p.sku
                                                                            ? `SKU ${p.sku}`
                                                                            : p.product_id
                                                                              ? `ID ${p.product_id}`
                                                                              : ""}
                                                                    </p>
                                                                </div>
                                                            </div>
                                                        </td>
                                                        {financial && (
                                                            <td className="px-3 py-2 text-right font-semibold whitespace-nowrap text-text-primary">
                                                                {rupiah(p.direct_gmv ?? 0)}
                                                            </td>
                                                        )}
                                                        <td className="px-3 py-2 text-right">
                                                            {fmt(p.impressions)}
                                                        </td>
                                                        <td className="px-3 py-2 text-right whitespace-nowrap">
                                                            {fmt(p.clicks)} ·{" "}
                                                            <span className="text-text-muted">
                                                                {fmtPct(p.ctr_pct)}
                                                            </span>
                                                        </td>
                                                        <td className="px-3 py-2 text-right">
                                                            {fmt(p.atc)}
                                                        </td>
                                                        <td className="px-3 py-2 text-right">
                                                            {fmt(
                                                                p.sku_orders > 0
                                                                    ? p.sku_orders
                                                                    : p.main_orders,
                                                            )}
                                                        </td>
                                                        <td className="px-3 py-2 text-right font-medium">
                                                            {fmt(p.items_sold)}
                                                        </td>
                                                        <td className="px-3.5 py-2 text-right">
                                                            {fmtPct(
                                                                p.ctor_sku_pct > 0
                                                                    ? p.ctor_sku_pct
                                                                    : p.ctor_main_pct,
                                                            )}
                                                        </td>
                                                    </tr>
                                                ))}
                                            </tbody>
                                        </table>
                                    </div>
                                </section>
                            )}

                            {/* 6. PRODUK TAUTAN GUDANG (fallback bila pinned_products kosong) */}
                            {data.pinned_products.length === 0 &&
                                data.products.length > 0 && (
                                    <section className="overflow-hidden rounded-[10px] border border-border-subtle bg-surface">
                                        <div className="border-b border-border-subtle px-4 py-2.5">
                                            <h3 className="text-[13.5px] font-semibold text-text-primary">
                                                Produk Terjual
                                            </h3>
                                        </div>
                                        <ul className="divide-y divide-border-subtle/70">
                                            {data.products.map((p) => (
                                                <li
                                                    key={p.sku}
                                                    className="flex justify-between gap-2 px-4 py-2 text-xs"
                                                >
                                                    <span className="min-w-0 truncate text-text-primary">
                                                        {p.sku} · {p.name}
                                                    </span>
                                                    <span className="shrink-0 tabular-nums text-text-secondary">
                                                        {fmt(p.units)} pcs
                                                    </span>
                                                </li>
                                            ))}
                                        </ul>
                                    </section>
                                )}

                            {/* 7. TABEL RINCIAN PER MENIT (bisa dibuka/tutup agar drawer tetap ringkas) */}
                            {data.story.length > 0 && (
                                <section className="overflow-hidden rounded-[10px] border border-border-subtle bg-surface">
                                    <button
                                        type="button"
                                        onClick={() => setShowMinuteTable((v) => !v)}
                                        className="flex w-full items-center justify-between gap-2 px-4 py-2.5 text-left text-[13px] font-semibold text-text-primary hover:bg-surface-muted/50"
                                    >
                                        <span className="inline-flex items-center gap-1.5">
                                            <Table2 className="h-3.5 w-3.5 text-text-muted" />
                                            Rincian Per Menit ({data.story.length} catatan)
                                        </span>
                                        {showMinuteTable ? (
                                            <ChevronUp className="h-4 w-4 text-text-muted" />
                                        ) : (
                                            <ChevronDown className="h-4 w-4 text-text-muted" />
                                        )}
                                    </button>
                                    {showMinuteTable && (
                                        <div className="max-h-64 overflow-auto border-t border-border-subtle">
                                            <table className="w-full text-xs tabular-nums">
                                                <thead className="sticky top-0 bg-surface-muted text-[11px] text-text-muted">
                                                    <tr>
                                                        <th className="px-2.5 py-1.5 text-left font-medium">
                                                            Jam
                                                        </th>
                                                        <th className="px-2 py-1.5 text-right font-medium">
                                                            CCU
                                                        </th>
                                                        <th className="px-2 py-1.5 text-right font-medium">
                                                            Impresi
                                                        </th>
                                                        <th className="px-2 py-1.5 text-right font-medium">
                                                            Views
                                                        </th>
                                                        <th className="px-2 py-1.5 text-right font-medium">
                                                            Like
                                                        </th>
                                                        <th className="px-2 py-1.5 text-right font-medium">
                                                            Komen
                                                        </th>
                                                        <th className="px-2 py-1.5 text-right font-medium">
                                                            Klik/ATC
                                                        </th>
                                                        <th className="px-2 py-1.5 text-right font-medium">
                                                            Order
                                                        </th>
                                                        {financial && (
                                                            <th className="px-2.5 py-1.5 text-right font-medium">
                                                                GMV
                                                            </th>
                                                        )}
                                                    </tr>
                                                </thead>
                                                <tbody className="divide-y divide-border-subtle/60">
                                                    {[...data.story]
                                                        .reverse()
                                                        .map((p) => (
                                                            <tr key={p.t}>
                                                                <td className="px-2.5 py-1.5">
                                                                    {clock(p.t)}
                                                                </td>
                                                                <td className="px-2 py-1.5 text-right">
                                                                    {fmt(p.viewers)}
                                                                </td>
                                                                <td className="px-2 py-1.5 text-right">
                                                                    {fmt(p.impressions)}
                                                                </td>
                                                                <td className="px-2 py-1.5 text-right">
                                                                    {fmt(p.views)}
                                                                </td>
                                                                <td className="px-2 py-1.5 text-right">
                                                                    {fmt(p.likes)}
                                                                </td>
                                                                <td className="px-2 py-1.5 text-right">
                                                                    {fmt(p.comments)}
                                                                </td>
                                                                <td className="px-2 py-1.5 text-right">
                                                                    {fmt(isShopee ? p.atc : p.clicks)}
                                                                </td>
                                                                <td className="px-2 py-1.5 text-right">
                                                                    {fmt(p.orders)}
                                                                </td>
                                                                {financial && (
                                                                    <td className="px-2.5 py-1.5 text-right whitespace-nowrap">
                                                                        {rupiah(p.gmv ?? 0)}
                                                                    </td>
                                                                )}
                                                            </tr>
                                                        ))}
                                                </tbody>
                                            </table>
                                        </div>
                                    )}
                                </section>
                            )}

                            {data.notes && (
                                <p className="rounded-lg border border-border-subtle bg-surface px-3.5 py-2.5 text-xs text-text-secondary">
                                    <BoldText text={data.notes} />
                                </p>
                            )}
                        </>
                    )}
                </div>
            </aside>
        </div>
    );
}
