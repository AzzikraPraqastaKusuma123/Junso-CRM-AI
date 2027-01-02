import { Link, router, usePage } from "@inertiajs/react";
import {
    CalendarClock,
    ChevronRight,
    ExternalLink,
    Eye,
    Plug,
    Radio,
    RefreshCw,
    Sparkles,
    Table2,
    TrendingUp,
    Video,
    X,
} from "lucide-react";
import { useCallback, useEffect, useRef, useState } from "react";
import { RecordHistoryButton } from "@/components/record-history";
import type { SharedProps } from "@/types";

export type LiveDayRow = {
    date: string;
    label: string;
    lives: number;
    minutes: number;
    live_views: number;
    peak: number;
    orders: number;
    units: number;
    gmv: number | null;
    content_views: number;
    new_posts: number;
};

export type LiveNowRow = {
    id: number;
    host_name: string;
    title: string | null;
    platform: string;
    source: string;
    live_url: string | null;
    started_at: string;
    minutes: number;
    current_viewers: number;
    views: number;
    peak: number;
    likes: number;
    orders: number;
    units: number;
    gmv: number | null;
    updated_at: string;
    timeline: { t: string; viewers: number; views: number; orders: number }[];
};

export type LiveScheduleRow = {
    id: number;
    host_name: string;
    title: string | null;
    platform: string;
    live_url: string | null;
    scheduled_at: string;
    planned_minutes: number;
    status: "scheduled" | "started" | "missed" | "cancelled";
    live_session_id: number | null;
    created_by_name?: string | null;
    created_at_label?: string | null;
};

export type LiveMonitorData = {
    now: LiveNowRow[];
    schedules: LiveScheduleRow[];
    today: LiveDayRow;
    yesterday: LiveDayRow | null;
    daily: LiveDayRow[];
    recent_sessions: {
        id: number;
        host_name: string;
        title: string | null;
        started_at: string;
        minutes: number;
        views: number;
        peak: number;
        orders: number;
        gmv: number | null;
    }[];
    today_sessions: {
        id: number;
        host_name: string;
        title: string | null;
        started_at: string;
        minutes: number;
        views: number;
        peak: number;
        orders: number;
        gmv: number | null;
    }[];
    top_content: {
        id: number;
        title: string;
        url: string | null;
        platform: string;
        views: number;
        gained: number;
        posted_at: string | null;
    }[];
    latest_live?: {
        id: number;
        host_name: string;
        title: string | null;
        live_url: string | null;
        is_live: boolean;
        started_at: string;
        ended_at: string | null;
        minutes: number;
        views: number;
        likes: number;
        comments: number;
    } | null;
    latest_content?: {
        id: number;
        title: string;
        url: string | null;
        posted_at: string | null;
        views: number;
        likes: number;
        comments: number;
        shares: number;
    } | null;
    connected: boolean;
    auto_sync: boolean;
    last_sync: string | null;
    sync_failed: boolean;
    financial: boolean;
    refreshed_at: string;
};

type Metric = "live_views" | "content_views" | "minutes" | "orders";

const METRICS: { key: Metric; label: string; unit: string }[] = [
    { key: "live_views", label: "View LIVE", unit: "view" },
    { key: "content_views", label: "View Konten", unit: "view baru" },
    { key: "minutes", label: "Durasi LIVE", unit: "menit" },
    { key: "orders", label: "Pesanan LIVE", unit: "pesanan" },
];

const nf = new Intl.NumberFormat("id-ID");
export const fmt = (n: number) => nf.format(n);
export const compact = (n: number) =>
    new Intl.NumberFormat("id-ID", {
        notation: "compact",
        maximumFractionDigits: 1,
    }).format(n);
export const rupiah = (n: number) =>
    new Intl.NumberFormat("id-ID", {
        style: "currency",
        currency: "IDR",
        maximumFractionDigits: 0,
    }).format(n);

export function duration(minutes: number): string {
    if (minutes < 60) {
        return `${minutes} mnt`;
    }
    const m = minutes % 60;
    return `${Math.floor(minutes / 60)} jam${m > 0 ? ` ${m} mnt` : ""}`;
}

export function clock(iso: string): string {
    return new Date(iso).toLocaleTimeString("id-ID", {
        hour: "2-digit",
        minute: "2-digit",
        timeZone: "Asia/Jakarta",
    });
}

function Delta({ now, before }: { now: number; before: number | undefined }) {
    if (before === undefined || (now === 0 && before === 0)) {
        return null;
    }
    if (before === 0) {
        return (
            <span className="text-[11px] text-text-muted">baru hari ini</span>
        );
    }
    const pct = Math.round(((now - before) / before) * 100);
    const up = pct >= 0;
    return (
        <span
            className={`text-[11px] font-medium tabular-nums ${up ? "text-emerald-700" : "text-rose-700"}`}
        >
            {up ? "▲" : "▼"} {Math.abs(pct)}% vs kemarin
        </span>
    );
}

/**
 * Data LIVE yang selalu segar: tiap 15 detik saat ada LIVE berjalan, tiap menit
 * bila tidak. Tidak pernah ada dua permintaan sekaligus, berhenti saat tab
 * disembunyikan, dan langsung menyegarkan saat tab dibuka lagi.
 */
export function useLiveMonitor(initial: LiveMonitorData) {
    const [data, setData] = useState<LiveMonitorData>(initial);
    const [, setTick] = useState(0);
    const inflight = useRef<AbortController | null>(null);

    useEffect(() => setData(initial), [initial]);

    const refresh = useCallback(async () => {
        if (inflight.current) {
            return;
        }
        const ctrl = new AbortController();
        inflight.current = ctrl;
        try {
            const res = await fetch("/live-monitor", {
                headers: { Accept: "application/json" },
                credentials: "same-origin",
                signal: ctrl.signal,
            });
            if (res.ok) {
                setData((await res.json()) as LiveMonitorData);
            }
        } catch {
            // Jaringan putus sesaat: coba lagi di putaran berikutnya.
        } finally {
            inflight.current = null;
        }
    }, []);

    const isLive = data.now.length > 0;
    useEffect(() => {
        const timer = window.setInterval(
            () => {
                if (document.visibilityState === "visible") {
                    void refresh();
                }
            },
            isLive ? 15_000 : 60_000,
        );
        const ticker = window.setInterval(() => setTick((t) => t + 1), 15_000);
        const onVisible = () => {
            if (document.visibilityState === "visible") {
                void refresh();
            }
        };
        document.addEventListener("visibilitychange", onVisible);
        return () => {
            window.clearInterval(timer);
            window.clearInterval(ticker);
            document.removeEventListener("visibilitychange", onVisible);
            inflight.current?.abort();
        };
    }, [isLive, refresh]);

    return { data, refresh, isLive };
}

/**
 * Sinkronisasi TikTok berjalan otomatis di latar belakang tanpa strip status API di UI.
 */
export function TikTokSyncBanner({ data }: { data: LiveMonitorData }) {
    void data;
    return null;
}

/** Kartu dashboard: hanya menampilkan data (kontrol LIVE ada di halaman LIVE dan Konten). */
export function LiveMonitorCard({ initial }: { initial: LiveMonitorData }) {
    const { data, isLive } = useLiveMonitor(initial);
    const [metric, setMetric] = useState<Metric>("live_views");
    const [showTable, setShowTable] = useState(false);
    const [hover, setHover] = useState<number | null>(null);

    const t = data.today;
    const y = data.yesterday ?? undefined;
    const metricInfo = METRICS.find((m) => m.key === metric)!;
    const max = Math.max(1, ...data.daily.map((d) => d[metric]));
    const hovered = hover !== null ? data.daily[hover] : null;
    const hasAnyData =
        data.daily.some(
            (d) => d.lives > 0 || d.content_views > 0 || d.new_posts > 0,
        ) || isLive;

    return (
        <section className="overflow-hidden rounded-[10px] border border-border-subtle bg-surface">
            <div className="flex flex-wrap items-center justify-between gap-2 border-b border-border-subtle px-5 py-3.5 sm:px-6">
                <div className="min-w-0">
                    <h2 className="flex items-center gap-2 text-[16px] font-semibold tracking-[-0.015em] text-text-primary">
                        {isLive && (
                            <span className="h-2 w-2 rounded-full bg-accent" />
                        )}
                        LIVE dan Konten
                    </h2>
                </div>
                <div className="flex items-center gap-2">
                    <Link
                        href="/live"
                        className="inline-flex min-h-[40px] items-center gap-1 rounded-lg border border-border-subtle bg-surface px-3 text-[13px] font-medium text-text-primary transition-colors hover:bg-surface-muted sm:min-h-0 sm:h-8 sm:px-2.5 sm:text-xs"
                    >
                        Halaman LIVE
                        <ChevronRight className="h-3.5 w-3.5" />
                    </Link>
                </div>
            </div>

            <TikTokSyncBanner data={data} />

            {/* Ringkasan Tanggal Persis LIVE Terakhir dan Konten Terakhir */}
            {(data.latest_live || data.latest_content) && (
                <div className="grid grid-cols-1 gap-px border-b border-border-subtle bg-border-subtle sm:grid-cols-2">
                    <div className="min-w-0 bg-surface/90 px-4 py-2.5 text-xs">
                        <p className="text-[10px] font-semibold tracking-wide text-text-muted uppercase">
                            LIVE Terakhir (TikTok)
                        </p>
                        {data.latest_live ? (
                            <>
                                <p className="mt-0.5 font-semibold text-text-primary">
                                    {new Date(
                                        data.latest_live.started_at,
                                    ).toLocaleString("id-ID", {
                                        weekday: "short",
                                        day: "numeric",
                                        month: "short",
                                        year: "numeric",
                                        hour: "2-digit",
                                        minute: "2-digit",
                                        timeZone: "Asia/Jakarta",
                                    })}{" "}
                                    WIB
                                    {data.latest_live.is_live && (
                                        <span className="ml-1.5 rounded-full bg-rose-600 px-1.5 py-0.5 text-[10px] font-semibold text-white">
                                            SEDANG LIVE
                                        </span>
                                    )}
                                </p>
                                <p className="mt-0.5 truncate text-[11px] text-text-muted">
                                    {data.latest_live.host_name} ·{" "}
                                    {fmt(data.latest_live.views)} view ·{" "}
                                    {fmt(data.latest_live.likes)} like ·{" "}
                                    {fmt(data.latest_live.comments)} komen
                                </p>
                            </>
                        ) : (
                            <p className="mt-0.5 text-text-muted">
                                Belum ada sesi LIVE tercatat
                            </p>
                        )}
                    </div>
                    <div className="min-w-0 bg-surface/90 px-4 py-2.5 text-xs">
                        <p className="text-[10px] font-semibold tracking-wide text-text-muted uppercase">
                            Konten Terakhir Diunggah (TikTok)
                        </p>
                        {data.latest_content ? (
                            <>
                                <p className="mt-0.5 font-semibold text-text-primary">
                                    {data.latest_content.posted_at
                                        ? `${new Date(
                                              data.latest_content.posted_at,
                                          ).toLocaleString("id-ID", {
                                              weekday: "short",
                                              day: "numeric",
                                              month: "short",
                                              year: "numeric",
                                              hour: "2-digit",
                                              minute: "2-digit",
                                              timeZone: "Asia/Jakarta",
                                          })} WIB`
                                        : "—"}
                                </p>
                                <p className="mt-0.5 truncate text-[11px] text-text-muted">
                                    {data.latest_content.title} ·{" "}
                                    {fmt(data.latest_content.views)} view ·{" "}
                                    {fmt(data.latest_content.likes)} like ·{" "}
                                    {fmt(data.latest_content.comments)} komen
                                </p>
                            </>
                        ) : (
                            <p className="mt-0.5 text-text-muted">
                                Belum ada konten video tercatat
                            </p>
                        )}
                    </div>
                </div>
            )}

            {/* Sedang LIVE: angka realtime dari TikTok (hanya tampilan) */}
            {data.now.map((s) => (
                <LiveNowPanel key={s.id} s={s} financial={data.financial} />
            ))}

            {/* Jadwal LIVE (hanya tampilan) */}
            <ScheduleList
                rows={data.schedules}
                canManage={false}
                onChanged={() => {}}
            />

            {/* Hari ini vs kemarin */}
            <div className="grid grid-cols-2 gap-px bg-border-subtle sm:grid-cols-4">
                {[
                    {
                        label: "LIVE hari ini",
                        value: `${t.lives} sesi`,
                        sub: t.minutes > 0 ? duration(t.minutes) : null,
                        now: t.minutes,
                        before: y?.minutes,
                    },
                    {
                        label: "View LIVE",
                        value: fmt(t.live_views),
                        sub: t.peak > 0 ? `puncak ${fmt(t.peak)}` : null,
                        now: t.live_views,
                        before: y?.live_views,
                    },
                    {
                        label: "View konten baru",
                        value: fmt(t.content_views),
                        sub:
                            t.new_posts > 0
                                ? `${t.new_posts} konten diunggah`
                                : null,
                        now: t.content_views,
                        before: y?.content_views,
                    },
                    {
                        label: "Pesanan dari LIVE",
                        value: fmt(t.orders),
                        sub:
                            data.financial && t.gmv
                                ? rupiah(t.gmv)
                                : t.units > 0
                                  ? `${fmt(t.units)} pcs`
                                  : null,
                        now: t.orders,
                        before: y?.orders,
                    },
                ].map((k) => (
                    <div key={k.label} className="bg-surface px-4 py-3">
                        <p className="text-[11px] text-text-muted">{k.label}</p>
                        <p className="text-lg font-semibold text-text-primary tabular-nums">
                            {k.value}
                        </p>
                        <div className="flex flex-wrap items-center gap-x-2">
                            {k.sub && (
                                <span className="text-[11px] text-text-muted">
                                    {k.sub}
                                </span>
                            )}
                            <Delta now={k.now} before={k.before} />
                        </div>
                    </div>
                ))}
            </div>

            {/* Data harian 14 hari */}
            <div className="border-t border-border-subtle px-4 py-3">
                <div className="mb-2 flex flex-wrap items-center gap-2">
                    <h3 className="text-[13px] font-semibold text-text-primary">
                        Harian 14 hari
                    </h3>
                    <div className="flex flex-wrap gap-1.5 sm:gap-1">
                        {METRICS.map((m) => (
                            <button
                                key={m.key}
                                type="button"
                                onClick={() => setMetric(m.key)}
                                className={`min-h-[38px] rounded-md px-2.5 text-[12px] font-medium sm:min-h-0 sm:h-6 sm:px-2 sm:text-[11px] ${
                                    metric === m.key
                                        ? "bg-navy text-white"
                                        : "bg-surface-muted text-text-muted hover:text-text-primary"
                                }`}
                            >
                                {m.label}
                            </button>
                        ))}
                    </div>
                    <button
                        type="button"
                        onClick={() => setShowTable((v) => !v)}
                        className="ml-auto inline-flex min-h-[38px] items-center gap-1 rounded-md px-2.5 text-[12px] text-text-muted hover:bg-surface-muted hover:text-text-primary sm:min-h-0 sm:h-6 sm:px-2 sm:text-[11px]"
                    >
                        <Table2 className="h-3 w-3" />
                        {showTable ? "Grafik" : "Tabel"}
                    </button>
                </div>

                {!hasAnyData ? (
                    <p className="rounded-lg border border-dashed border-border-subtle px-3 py-6 text-center text-xs text-text-muted">
                        Belum ada LIVE atau konten dalam 14 hari terakhir. Data
                        muncul setelah LIVE dicatat di halaman LIVE dan Konten
                        atau TikTok Shop tersambung.
                    </p>
                ) : showTable ? (
                    <DailyTable rows={data.daily} financial={data.financial} />
                ) : (
                    <div>
                        <div className="mb-1.5 min-h-5 text-[11px] leading-snug text-text-muted tabular-nums">
                            {hovered ? (
                                <>
                                    <b className="text-text-primary">
                                        {hovered.label}
                                    </b>{" "}
                                    · {fmt(hovered[metric])} {metricInfo.unit} ·{" "}
                                    {hovered.lives} LIVE (
                                    {duration(hovered.minutes)}) ·{" "}
                                    {hovered.new_posts} konten baru
                                </>
                            ) : (
                                <>Ketuk atau arahkan ke batang untuk melihat rincian.</>
                            )}
                        </div>
                        <div
                            className="flex h-36 items-end gap-0.5 border-b border-border-subtle"
                            role="img"
                            aria-label={`${metricInfo.label} per hari, 14 hari terakhir`}
                            onMouseLeave={() => setHover(null)}
                        >
                            {data.daily.map((d, i) => {
                                const v = d[metric];
                                const h =
                                    v > 0 ? Math.max(3, (v / max) * 100) : 0;
                                const isToday = i === data.daily.length - 1;
                                return (
                                    <div
                                        key={d.date}
                                        className="flex h-full flex-1 cursor-default items-end justify-center"
                                        onMouseEnter={() => setHover(i)}
                                        onClick={() => setHover(i)}
                                        onFocus={() => setHover(i)}
                                        tabIndex={0}
                                        aria-label={`${d.label}: ${fmt(v)} ${metricInfo.unit}`}
                                    >
                                        <div
                                            className={`w-full max-w-7 rounded-t-[3px] transition-opacity duration-150 ${
                                                isToday
                                                    ? "bg-accent"
                                                    : "bg-navy/85"
                                            } ${hover === i ? "opacity-100" : hover !== null ? "opacity-45" : ""}`}
                                            style={{ height: `${h}%` }}
                                        />
                                    </div>
                                );
                            })}
                        </div>
                        <div className="mt-1.5 flex justify-between text-[11px] text-text-muted tabular-nums">
                            <span>{data.daily[0]?.label}</span>
                            <span className="font-medium text-accent">Hari ini</span>
                        </div>
                    </div>
                )}
            </div>

            <div className="grid gap-px border-t border-border-subtle bg-border-subtle md:grid-cols-2">
                {/* Riwayat LIVE terbaru → story di halaman LIVE */}
                <div className="min-w-0 bg-surface px-4 py-3">
                    <h3 className="mb-1.5 flex items-center gap-1.5 text-[13px] font-semibold text-text-primary">
                        <Video className="h-3.5 w-3.5 text-rose-600" />
                        Riwayat LIVE terbaru
                        <Link
                            href="/live?tab=history"
                            className="ml-auto text-[11px] font-normal text-text-muted hover:text-text-primary"
                        >
                            Semua
                        </Link>
                    </h3>
                    {data.recent_sessions.length === 0 ? (
                        <p className="text-xs text-text-muted">
                            Belum ada LIVE yang selesai.
                        </p>
                    ) : (
                        <ul className="-mx-1.5">
                            {data.recent_sessions.map((s) => (
                                <li key={s.id}>
                                    <Link
                                        href={`/live?tab=history&session=${s.id}`}
                                        className="flex flex-col gap-0.5 rounded-md px-1.5 py-1.5 text-xs hover:bg-surface-muted sm:flex-row sm:items-center sm:justify-between sm:gap-2 sm:py-1"
                                    >
                                        <span className="min-w-0 truncate">
                                            <b className="text-text-primary">
                                                {s.host_name}
                                            </b>{" "}
                                            <span className="text-text-muted">
                                                {dayLabel(s.started_at)}{" "}
                                                {clock(s.started_at)} ·{" "}
                                                {duration(s.minutes)}
                                            </span>
                                        </span>
                                        <span className="shrink-0 text-[11px] text-text-secondary tabular-nums sm:text-xs">
                                            {compact(s.views)} view ·{" "}
                                            {fmt(s.orders)} pesanan
                                        </span>
                                    </Link>
                                </li>
                            ))}
                        </ul>
                    )}
                </div>

                {/* Konten aktif ditonton 7 hari terakhir (menampilkan tanggal unggah asli) */}
                <div className="min-w-0 bg-surface px-4 py-3">
                    <h3 className="mb-1.5 flex items-center gap-1.5 text-[13px] font-semibold text-text-primary">
                        <TrendingUp className="h-3.5 w-3.5 text-emerald-600" />
                        Konten aktif ditonton 7 hari
                        <Link
                            href="/live?tab=content"
                            className="ml-auto text-[11px] font-normal text-text-muted hover:text-text-primary"
                        >
                            Semua
                        </Link>
                    </h3>
                    {data.top_content.length === 0 ? (
                        <p className="text-xs text-text-muted">
                            Belum ada kenaikan view konten yang tercatat.
                        </p>
                    ) : (
                        <ul className="space-y-2">
                            {data.top_content.map((c) => {
                                const handleMatch = c.url?.match(
                                    /tiktok\.com\/(@[A-Za-z0-9._]+)/i,
                                );
                                const handle = handleMatch
                                    ? handleMatch[1]
                                    : null;
                                return (
                                    <li
                                        key={c.id}
                                        className="flex items-start justify-between gap-2 text-xs"
                                    >
                                        <div className="min-w-0">
                                            <span className="flex min-w-0 items-center gap-1 text-text-primary">
                                                <span className="truncate font-medium">
                                                    {c.title}
                                                </span>
                                                {c.url && (
                                                    <a
                                                        href={c.url}
                                                        target="_blank"
                                                        rel="noreferrer noopener"
                                                        aria-label="Buka konten"
                                                        className="shrink-0 text-text-muted hover:text-text-primary"
                                                    >
                                                        <ExternalLink className="h-3 w-3" />
                                                    </a>
                                                )}
                                            </span>
                                            <p className="text-[10px] text-text-muted tabular-nums">
                                                {c.posted_at
                                                    ? `Diunggah ${new Date(c.posted_at).toLocaleDateString("id-ID", { day: "numeric", month: "short", year: "numeric", timeZone: "Asia/Jakarta" })} · ${clock(c.posted_at)} WIB`
                                                    : "Tanggal belum tersedia"}
                                                {handle ? ` · ${handle}` : ""}
                                            </p>
                                        </div>
                                        <span className="shrink-0 text-right text-text-secondary tabular-nums">
                                            <Eye className="mr-0.5 inline h-3 w-3" />
                                            +{compact(c.gained)}
                                        </span>
                                    </li>
                                );
                            })}
                        </ul>
                    )}
                </div>
            </div>

            <div className="border-t border-border-subtle px-4 py-3">
                <LiveAiInsight compact />
            </div>
        </section>
    );
}

type InsightHighlight = { tone: string; title: string; text: string };
type InsightData = {
    summary: string;
    engine: string;
    highlights: InsightHighlight[];
    generated_at: string;
};

const TONE: Record<string, string> = {
    positive: "border-emerald-100 bg-emerald-50/60 text-emerald-800",
    warning: "border-amber-100 bg-amber-50/60 text-amber-800",
    info: "border-sky-100 bg-sky-50/60 text-sky-800",
};

export function BoldText({ text }: { text?: string | null }) {
    return (
        <>
            {String(text ?? "")
                .split(/(\*\*[^*]+\*\*)/g)
                .map((part, i) =>
                    part.startsWith("**") && part.endsWith("**") ? (
                        <strong
                            key={i}
                            className="font-semibold text-text-primary"
                        >
                            {part.slice(2, -2)}
                        </strong>
                    ) : (
                        <span key={i}>{part}</span>
                    ),
                )}
        </>
    );
}

/**
 * Analisis AI LIVE dan konten 30 hari. Dimuat terpisah setelah halaman tampil
 * (tidak memperlambat dashboard) dan di-cache server 1 jam.
 */
export function LiveAiInsight({ compact = false }: { compact?: boolean }) {
    const [data, setData] = useState<InsightData | null>(null);
    const [loading, setLoading] = useState(true);
    const [failed, setFailed] = useState(false);

    const load = useCallback(async (refresh: boolean) => {
        setLoading(true);
        setFailed(false);
        try {
            const res = await fetch(
                `/live/insight${refresh ? "?refresh=1" : ""}`,
                {
                    headers: { Accept: "application/json" },
                    credentials: "same-origin",
                },
            );
            if (!res.ok) {
                throw new Error(String(res.status));
            }
            const payload = (await res.json()) as Partial<InsightData> | null;
            if (!payload || typeof payload.summary !== "string") {
                throw new Error("invalid-insight-payload");
            }
            setData({
                summary: payload.summary,
                highlights: Array.isArray(payload.highlights)
                    ? payload.highlights
                    : [],
                engine: payload.engine === "gemini" ? "gemini" : "rules",
                generated_at: payload.generated_at ?? "",
            });
        } catch {
            setFailed(true);
        } finally {
            setLoading(false);
        }
    }, []);

    useEffect(() => {
        void load(false);
    }, [load]);

    return (
        <div>
            <div className="mb-2 flex flex-wrap items-center gap-2">
                <h3 className="flex items-center gap-1.5 text-[13px] font-semibold text-text-primary">
                    <Sparkles className="h-3.5 w-3.5 text-navy" />
                    Analisis LIVE dan Konten
                </h3>
                <span className="text-[11px] text-text-muted">
                    30 hari terakhir
                </span>
                {data && (
                    <span className="rounded-full bg-indigo-50 px-2 py-0.5 text-[10px] font-medium text-navy">
                        {data.engine === "gemini" ? "Asisten AI" : "Otomatis"}
                    </span>
                )}
                <button
                    type="button"
                    onClick={() => void load(true)}
                    disabled={loading}
                    title="Analisis ulang dengan data terbaru"
                    className="ml-auto inline-flex h-7 items-center gap-1 rounded-md px-2 text-[11px] text-text-muted hover:bg-surface-muted hover:text-text-primary disabled:opacity-60"
                >
                    <RefreshCw
                        className={`h-3 w-3 ${loading ? "animate-spin" : ""}`}
                    />
                    {loading ? "Menganalisis..." : "Analisis ulang"}
                </button>
            </div>

            {loading && data === null ? (
                <div className="space-y-2" aria-busy="true">
                    <div className="h-3 w-full animate-pulse rounded bg-surface-muted" />
                    <div className="h-3 w-11/12 animate-pulse rounded bg-surface-muted" />
                    <div className="h-3 w-3/4 animate-pulse rounded bg-surface-muted" />
                </div>
            ) : failed && data === null ? (
                <p className="text-xs text-text-muted">
                    Analisis belum bisa dimuat. Coba tekan Analisis ulang
                    sebentar lagi.
                </p>
            ) : data ? (
                <>
                    <div
                        className={`max-w-[72ch] space-y-2 text-[13px] leading-relaxed text-text-secondary ${compact ? "line-clamp-4 sm:line-clamp-none" : ""}`}
                    >
                        {(data.summary ?? "")
                            .split(/\n{2,}/)
                            .map((p) => p.trim())
                            .filter(Boolean)
                            .map((para, idx) => (
                                <p key={idx}>
                                    <BoldText text={para.replace(/\n/g, " ")} />
                                </p>
                            ))}
                    </div>
                    {Array.isArray(data.highlights) &&
                        data.highlights.length > 0 && (
                        <div
                            className={`mt-3 grid gap-2 ${compact ? "sm:grid-cols-2" : "sm:grid-cols-2 xl:grid-cols-4"}`}
                        >
                            {data.highlights.map((h) => (
                                <div
                                    key={h.title}
                                    className={`rounded-lg border px-3 py-2 ${TONE[h.tone] ?? TONE.info}`}
                                >
                                    <p className="text-xs font-semibold">
                                        {h.title}
                                    </p>
                                    <p className="mt-0.5 text-[11px] opacity-90">
                                        {h.text}
                                    </p>
                                </div>
                            ))}
                        </div>
                    )}
                </>
            ) : null}
        </div>
    );
}

export function DailyTable({
    rows,
    financial,
}: {
    rows: LiveDayRow[];
    financial: boolean;
}) {
    const ordered = [...rows].reverse();

    return (
        <>
            <div className="max-h-80 space-y-2 overflow-y-auto md:hidden">
                {ordered.map((r) => (
                    <div
                        key={r.date}
                        className="rounded-lg border border-border-subtle bg-surface-muted/35 p-2.5 text-xs tabular-nums"
                    >
                        <div className="flex items-center justify-between gap-2">
                            <span className="font-semibold text-text-primary">
                                {r.label}
                            </span>
                            <span className="text-[11px] text-text-muted">
                                {r.lives} LIVE
                                {r.minutes > 0 ? ` · ${duration(r.minutes)}` : ""}
                            </span>
                        </div>
                        <div className="mt-2 grid grid-cols-3 gap-1.5 text-[11px]">
                            <div className="rounded bg-surface px-2 py-1">
                                <span className="block text-[10px] text-text-muted">
                                    View LIVE
                                </span>
                                <span className="font-semibold text-text-primary">
                                    {fmt(r.live_views)}
                                </span>
                            </div>
                            <div className="rounded bg-surface px-2 py-1">
                                <span className="block text-[10px] text-text-muted">
                                    Puncak / Ord
                                </span>
                                <span className="font-semibold text-text-primary">
                                    {r.peak > 0 ? fmt(r.peak) : "–"} / {fmt(r.orders)}
                                </span>
                            </div>
                            <div className="rounded bg-surface px-2 py-1">
                                <span className="block text-[10px] text-text-muted">
                                    Konten ({r.new_posts})
                                </span>
                                <span className="font-semibold text-text-primary">
                                    {fmt(r.content_views)}
                                </span>
                            </div>
                        </div>
                        {financial && (
                            <div className="mt-1.5 flex items-center justify-between border-t border-border-subtle/70 pt-1.5 text-[11px]">
                                <span className="text-text-muted">Omzet LIVE</span>
                                <span className="font-semibold text-navy">
                                    {rupiah(r.gmv ?? 0)}
                                </span>
                            </div>
                        )}
                    </div>
                ))}
            </div>

            <div className="hidden max-h-64 overflow-auto rounded-lg border border-border-subtle md:block">
                <table className="w-full min-w-[680px] text-xs tabular-nums">
                    <thead className="sticky top-0 bg-surface-muted text-[11px] text-text-muted">
                        <tr>
                            <th className="px-2 py-1.5 text-left font-medium whitespace-nowrap">
                                Tanggal
                            </th>
                            <th className="px-2 py-1.5 text-right font-medium whitespace-nowrap">
                                LIVE
                            </th>
                            <th className="px-2 py-1.5 text-right font-medium whitespace-nowrap">
                                Durasi
                            </th>
                            <th className="px-2 py-1.5 text-right font-medium whitespace-nowrap">
                                View LIVE
                            </th>
                            <th className="px-2 py-1.5 text-right font-medium whitespace-nowrap">
                                Puncak
                            </th>
                            <th className="px-2 py-1.5 text-right font-medium whitespace-nowrap">
                                Pesanan
                            </th>
                            {financial && (
                                <th className="px-2 py-1.5 text-right font-medium whitespace-nowrap">
                                    Omzet LIVE
                                </th>
                            )}
                            <th className="px-2 py-1.5 text-right font-medium whitespace-nowrap">
                                View Konten
                            </th>
                            <th className="px-2 py-1.5 text-right font-medium whitespace-nowrap">
                                Konten Baru
                            </th>
                        </tr>
                    </thead>
                    <tbody className="divide-y divide-border-subtle/60">
                        {ordered.map((r) => (
                            <tr key={r.date}>
                                <td className="px-2 py-1.5 whitespace-nowrap text-text-primary">
                                    {r.label}
                                </td>
                                <td className="px-2 py-1.5 text-right">
                                    {r.lives}
                                </td>
                                <td className="px-2 py-1.5 text-right whitespace-nowrap">
                                    {r.minutes > 0 ? duration(r.minutes) : "–"}
                                </td>
                                <td className="px-2 py-1.5 text-right">
                                    {fmt(r.live_views)}
                                </td>
                                <td className="px-2 py-1.5 text-right">
                                    {r.peak > 0 ? fmt(r.peak) : "–"}
                                </td>
                                <td className="px-2 py-1.5 text-right">
                                    {fmt(r.orders)}
                                </td>
                                {financial && (
                                    <td className="px-2 py-1.5 text-right whitespace-nowrap">
                                        {rupiah(r.gmv ?? 0)}
                                    </td>
                                )}
                                <td className="px-2 py-1.5 text-right">
                                    {fmt(r.content_views)}
                                </td>
                                <td className="px-2 py-1.5 text-right">
                                    {r.new_posts}
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
        </>
    );
}

export const inputCls =
    "h-11 w-full rounded-lg border border-border-subtle bg-surface px-3 text-[16px] text-text-primary outline-none focus:border-navy sm:h-8 sm:px-2 sm:text-[13px]";

function errorText(errs: Record<string, string>, fallback: string): string {
    return Object.values(errs)[0] ?? fallback;
}

function Field({
    label,
    className = "",
    children,
}: {
    label: string;
    className?: string;
    children: React.ReactNode;
}) {
    return (
        <label className={`text-[11px] text-text-muted ${className}`}>
            {label}
            {children}
        </label>
    );
}

/** Nilai awal input datetime-local: jam bulat berikutnya (WIB). */
function nextHourWib(): string {
    const wib = new Date(Date.now() + 7 * 3600_000);
    wib.setUTCMinutes(0, 0, 0);
    wib.setUTCHours(wib.getUTCHours() + 1);
    return wib.toISOString().slice(0, 16);
}

export function ScheduleLiveForm({ onDone }: { onDone: () => void }) {
    const [form, setForm] = useState({
        host_name: "",
        title: "",
        live_url: "",
        scheduled_at: nextHourWib(),
        planned_minutes: "60",
    });
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const set = (k: keyof typeof form, v: string) =>
        setForm((f) => ({ ...f, [k]: v }));

    return (
        <form
            className="grid grid-cols-1 gap-2 border-b border-border-subtle bg-surface-muted/50 px-4 py-3 sm:grid-cols-6"
            onSubmit={(e) => {
                e.preventDefault();
                setBusy(true);
                setError(null);
                router.post("/live-schedules", form, {
                    preserveScroll: true,
                    preserveState: true,
                    onSuccess: onDone,
                    onError: (errs) =>
                        setError(errorText(errs, "Gagal menyimpan jadwal.")),
                    onFinish: () => setBusy(false),
                });
            }}
        >
            <Field label="Tanggal dan jam (WIB)" className="sm:col-span-2">
                <input
                    type="datetime-local"
                    required
                    value={form.scheduled_at}
                    onChange={(e) => set("scheduled_at", e.target.value)}
                    className={inputCls}
                />
            </Field>
            <Field label="Host" className="sm:col-span-2">
                <input
                    required
                    maxLength={120}
                    value={form.host_name}
                    onChange={(e) => set("host_name", e.target.value)}
                    placeholder="Nama host"
                    className={inputCls}
                />
            </Field>
            <Field label="Durasi (menit)" className="sm:col-span-2">
                <input
                    type="number"
                    min={10}
                    max={720}
                    value={form.planned_minutes}
                    onChange={(e) => set("planned_minutes", e.target.value)}
                    className={inputCls}
                />
            </Field>
            <Field label="Judul / tema" className="sm:col-span-3">
                <input
                    maxLength={180}
                    value={form.title}
                    onChange={(e) => set("title", e.target.value)}
                    placeholder="mis. Flash sale sunscreen"
                    className={inputCls}
                />
            </Field>
            <Field label="Link LIVE" className="sm:col-span-3">
                <input
                    type="url"
                    maxLength={500}
                    value={form.live_url}
                    onChange={(e) => set("live_url", e.target.value)}
                    placeholder="https://www.tiktok.com/@junso/live"
                    className={inputCls}
                />
            </Field>
            <div className="flex flex-wrap items-center justify-between gap-2 sm:col-span-6">
                <p className="text-[11px] text-text-muted">
                    Owner dan karyawan diberi tahu sekarang dan 15 menit sebelum
                    LIVE.
                </p>
                <button
                    type="submit"
                    disabled={busy || form.host_name.trim() === ""}
                    className="h-11 w-full shrink-0 rounded-lg bg-navy px-4 text-[14px] font-medium text-white hover:bg-navy-hover disabled:opacity-60 sm:h-8 sm:w-auto sm:px-3 sm:text-xs"
                >
                    {busy ? "Menyimpan..." : "Simpan jadwal"}
                </button>
            </div>
            {error && (
                <p className="text-xs text-rose-700 sm:col-span-6">
                    {error}
                </p>
            )}
        </form>
    );
}

export function minutesAgo(iso: string): string {
    const m = Math.floor((Date.now() - new Date(iso).getTime()) / 60_000);
    if (m < 1) {
        return "baru saja";
    }
    return m < 60 ? `${m} menit lalu` : `${Math.floor(m / 60)} jam lalu`;
}

/** Panel LIVE yang sedang berjalan: angka dari TikTok, hanya tampilan. */
export function LiveNowPanel({
    s,
    financial,
}: {
    s: LiveNowRow;
    financial: boolean;
}) {
    const elapsed = Math.max(
        0,
        Math.floor((Date.now() - new Date(s.started_at).getTime()) / 60_000),
    );
    const stale = Date.now() - new Date(s.updated_at).getTime() > 10 * 60_000;

    const stats: { label: string; value: string; strong?: boolean }[] = [
        {
            label: "Penonton saat ini",
            value: fmt(s.current_viewers),
            strong: true,
        },
        { label: "Total view", value: fmt(s.views) },
        { label: "Puncak", value: s.peak > 0 ? fmt(s.peak) : "–" },
        { label: "Like", value: fmt(s.likes) },
        { label: "Pesanan", value: fmt(s.orders) },
        financial && s.gmv !== null
            ? { label: "Omzet", value: rupiah(s.gmv) }
            : { label: "Pcs terjual", value: fmt(s.units) },
    ];

    return (
        <div className="junso-fold-tabletop border-b border-rose-100 bg-rose-50/50 px-4 py-3">
            <div>
            <div className="flex flex-wrap items-center gap-x-3 gap-y-1.5">
                <span className="inline-flex items-center gap-1.5 rounded-md bg-accent px-2 py-0.5 text-[11px] font-semibold tracking-wide text-white">
                    <span className="h-1.5 w-1.5 rounded-full bg-white" />
                    SEDANG LIVE
                </span>
                <span className="text-sm font-semibold text-text-primary">
                    {s.host_name}
                </span>
                {s.title && (
                    <span className="min-w-0 truncate text-[13px] text-text-secondary">
                        {s.title}
                    </span>
                )}
                <span className="text-xs text-text-muted tabular-nums">
                    mulai {clock(s.started_at)} · {duration(elapsed)}
                </span>
                {s.live_url && (
                    <a
                        href={s.live_url}
                        target="_blank"
                        rel="noreferrer noopener"
                        className="ml-auto inline-flex min-h-[40px] items-center gap-1.5 rounded-md bg-rose-600 px-3 text-[13px] font-medium text-white hover:bg-rose-700 sm:min-h-0 sm:h-7 sm:px-2.5 sm:text-xs"
                    >
                        <ExternalLink className="h-3.5 w-3.5 sm:h-3 sm:w-3" />
                        Tonton LIVE
                    </a>
                )}
            </div>

            <div className="mt-3 grid grid-cols-2 gap-2 sm:grid-cols-3 lg:grid-cols-6">
                {stats.map((k) => (
                    <div
                        key={k.label}
                        className={`rounded-lg border px-2.5 py-1.5 ${k.strong ? "border-rose-200 bg-surface" : "border-border-subtle bg-surface/70"}`}
                    >
                        <p className="text-[11px] text-text-muted sm:text-[10px]">
                            {k.label}
                        </p>
                        <p
                            className={`font-semibold text-text-primary tabular-nums ${k.strong ? "text-lg" : "text-[15px]"}`}
                        >
                            {k.value}
                        </p>
                    </div>
                ))}
            </div>
            </div>

            <div>
            <ViewerChart points={s.timeline} />

            <p className="mt-2 flex flex-wrap items-center gap-2 text-[11px] text-text-muted">
                <span>
                    Otomatis dari TikTok Shop · diperbarui{" "}
                    {minutesAgo(s.updated_at)}
                </span>
                {stale && (
                    <span className="rounded bg-amber-50 px-1.5 py-0.5 text-amber-700">
                        Belum ada data baru dari TikTok lebih dari 10 menit
                    </span>
                )}
            </p>
            </div>
        </div>
    );
}
/** Grafik garis penonton selama LIVE (satu seri, dengan penunjuk saat diarahkan). */
export function ViewerChart({ points }: { points: LiveNowRow["timeline"] }) {
    const [hover, setHover] = useState<number | null>(null);
    if (points.length < 2) {
        return (
            <p className="mt-2 text-[11px] text-text-muted">
                Grafik penonton muncul setelah angka diperbarui minimal 2 kali.
            </p>
        );
    }

    const useViewers = points.some((p) => p.viewers > 0);
    const key = useViewers ? "viewers" : "views";
    const label = useViewers ? "penonton" : "view";
    const W = 600;
    const H = 90;
    const max = Math.max(1, ...points.map((p) => p[key]));
    const t0 = new Date(points[0].t).getTime();
    const t1 = Math.max(
        t0 + 1,
        new Date(points[points.length - 1].t).getTime(),
    );
    const xy = points.map((p) => [
        ((new Date(p.t).getTime() - t0) / (t1 - t0)) * W,
        H - 4 - (p[key] / max) * (H - 12),
    ]);
    const path = xy
        .map(([x, y], i) => `${i ? "L" : "M"}${x.toFixed(1)},${y.toFixed(1)}`)
        .join(" ");
    const h = hover !== null ? points[hover] : points[points.length - 1];

    return (
        <div className="mt-3">
            <div className="mb-1 flex justify-between text-[11px] text-text-muted tabular-nums">
                <span>
                    {hover !== null ? clock(h.t) : "Terakhir"}:{" "}
                    <b className="text-text-primary">{fmt(h[key])}</b> {label}
                    {" · "}
                    {fmt(h.orders)} pesanan
                </span>
                <span>Puncak grafik {fmt(max)}</span>
            </div>
            <svg
                viewBox={`0 0 ${W} ${H}`}
                preserveAspectRatio="none"
                className="h-20 w-full overflow-visible"
                role="img"
                aria-label={`Jumlah ${label} selama LIVE`}
                onMouseLeave={() => setHover(null)}
                onMouseMove={(e) => {
                    const r = e.currentTarget.getBoundingClientRect();
                    const x = ((e.clientX - r.left) / r.width) * W;
                    let best = 0;
                    xy.forEach(([px], i) => {
                        if (Math.abs(px - x) < Math.abs(xy[best][0] - x)) {
                            best = i;
                        }
                    });
                    setHover(best);
                }}
            >
                <line
                    x1="0"
                    x2={W}
                    y1={H - 4}
                    y2={H - 4}
                    className="stroke-border-subtle"
                    strokeWidth="1"
                    vectorEffect="non-scaling-stroke"
                />
                <path
                    d={path}
                    fill="none"
                    className="stroke-navy"
                    strokeWidth="2"
                    vectorEffect="non-scaling-stroke"
                    strokeLinejoin="round"
                />
                {hover !== null && (
                    <line
                        x1={xy[hover][0]}
                        x2={xy[hover][0]}
                        y1="0"
                        y2={H}
                        className="stroke-text-muted"
                        strokeWidth="1"
                        strokeDasharray="3 3"
                        vectorEffect="non-scaling-stroke"
                    />
                )}
            </svg>
            <div className="flex justify-between text-[10px] text-text-muted">
                <span>{clock(points[0].t)}</span>
                <span>{clock(points[points.length - 1].t)}</span>
            </div>
        </div>
    );
}

export function dayLabel(iso: string): string {
    const fmtDay = (d: Date) =>
        d.toLocaleDateString("en-CA", { timeZone: "Asia/Jakarta" });
    const day = fmtDay(new Date(iso));
    if (day === fmtDay(new Date())) {
        return "Hari ini";
    }
    if (day === fmtDay(new Date(Date.now() + 86_400_000))) {
        return "Besok";
    }
    return new Date(iso).toLocaleDateString("id-ID", {
        weekday: "short",
        day: "numeric",
        month: "short",
        timeZone: "Asia/Jakarta",
    });
}

function countdown(iso: string): string | null {
    const m = Math.round((new Date(iso).getTime() - Date.now()) / 60_000);
    if (m <= 0 || m > 24 * 60) {
        return null;
    }
    return m < 60
        ? `${m} menit lagi`
        : `${Math.floor(m / 60)} jam ${m % 60} menit lagi`;
}

const STATUS_BADGE: Record<LiveScheduleRow["status"], [string, string]> = {
    scheduled: ["Terjadwal", "bg-sky-50 text-sky-700"],
    started: ["Sudah LIVE", "bg-emerald-50 text-emerald-700"],
    missed: ["Terlewat", "bg-amber-50 text-amber-700"],
    cancelled: ["Dibatalkan", "bg-surface-muted text-text-muted"],
};

export function ScheduleList({
    rows,
    canManage,
    onChanged,
}: {
    rows: LiveScheduleRow[];
    canManage: boolean;
    onChanged: () => void;
}) {
    const [busyId, setBusyId] = useState<number | null>(null);
    if (rows.length === 0) {
        return null;
    }

    const cancel = (id: number) => {
        if (
            !window.confirm(
                "Batalkan jadwal LIVE ini? Pengingat otomatis untuk jadwal ini akan dihentikan.",
            )
        ) {
            return;
        }
        setBusyId(id);
        router.visit(`/live-schedules/${id}`, {
            method: "delete",
            preserveScroll: true,
            preserveState: true,
            onSuccess: onChanged,
            onFinish: () => setBusyId(null),
        });
    };

    return (
        <div className="border-b border-border-subtle px-4 py-3">
            <h3 className="mb-1.5 flex items-center gap-1.5 text-[13px] font-semibold text-text-primary">
                <CalendarClock className="h-3.5 w-3.5 text-rose-600" />
                Jadwal LIVE 7 hari
            </h3>
            <ul className="divide-y divide-border-subtle/70">
                {rows.map((r) => {
                    const [statusLabel, statusCls] = STATUS_BADGE[r.status];
                    const cd =
                        r.status === "scheduled"
                            ? countdown(r.scheduled_at)
                            : null;
                    return (
                        <li
                            key={r.id}
                            className="flex flex-wrap items-center gap-x-3 gap-y-1 py-2"
                        >
                            <div className="w-24 shrink-0 tabular-nums">
                                <p className="text-[15px] font-semibold text-text-primary">
                                    {clock(r.scheduled_at)}
                                </p>
                                <p className="text-[11px] text-text-muted">
                                    {dayLabel(r.scheduled_at)}
                                </p>
                            </div>
                            <div className="min-w-0 flex-1">
                                <p className="truncate text-[13px] font-medium text-text-primary">
                                    {r.host_name}
                                    {r.title && (
                                        <span className="font-normal text-text-secondary">
                                            {" "}
                                            · {r.title}
                                        </span>
                                    )}
                                </p>
                                <p className="flex flex-wrap items-center gap-1.5 text-[11px] text-text-muted">
                                    <span
                                        className={`rounded px-1.5 py-px ${statusCls}`}
                                    >
                                        {statusLabel}
                                    </span>
                                    <span>{duration(r.planned_minutes)}</span>
                                    {cd && (
                                        <span className="text-rose-700">
                                            {cd}
                                        </span>
                                    )}
                                    {r.created_by_name && (
                                        <span>
                                            · Diinput oleh{" "}
                                            <b className="font-medium text-text-secondary">
                                                {r.created_by_name}
                                            </b>
                                            {r.created_at_label
                                                ? ` (${r.created_at_label})`
                                                : ""}
                                        </span>
                                    )}
                                </p>
                            </div>
                            <div className="flex shrink-0 items-center gap-1.5">
                                <RecordHistoryButton
                                    type="jadwal-live"
                                    id={r.id}
                                    label="Riwayat"
                                />
                                {r.live_url && (
                                    <a
                                        href={r.live_url}
                                        target="_blank"
                                        rel="noreferrer noopener"
                                        className="inline-flex h-7 items-center gap-1 rounded-md border border-border-subtle px-2 text-xs text-text-primary hover:bg-surface-muted"
                                    >
                                        <ExternalLink className="h-3 w-3" />
                                        Link
                                    </a>
                                )}
                                {canManage && r.status === "scheduled" && (
                                    <button
                                        type="button"
                                        disabled={busyId === r.id}
                                        aria-label="Batalkan jadwal"
                                        title="Batalkan jadwal"
                                        onClick={() => {
                                            if (
                                                window.confirm(
                                                    `Batalkan jadwal LIVE ${r.host_name} jam ${clock(r.scheduled_at)}?`,
                                                )
                                            ) {
                                                cancel(r.id);
                                            }
                                        }}
                                        className="inline-flex h-7 w-7 items-center justify-center rounded-md text-text-muted hover:bg-surface-muted hover:text-rose-700"
                                    >
                                        <X className="h-3.5 w-3.5" />
                                    </button>
                                )}
                            </div>
                        </li>
                    );
                })}
            </ul>
        </div>
    );
}
