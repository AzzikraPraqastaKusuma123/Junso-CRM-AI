import { Head, Link, router, usePage } from "@inertiajs/react";
import {
    CalendarClock,
    ExternalLink,
    Play,
    Radio,
    RefreshCw,
    Search,
    X,
} from "lucide-react";
import { useCallback, useEffect, useState } from "react";
import { useAccess } from "@/components/activity-feed";
import {
    BoldText,
    clock,
    compact,
    duration,
    fmt,
    inputCls,
    LiveAiInsight,
    LiveNowPanel,
    rupiah,
    ScheduleList,
    ScheduleLiveForm,
    TikTokSyncBanner,
    useLiveMonitor,
    ViewerChart,
} from "@/components/live-monitor";
import type { LiveMonitorData } from "@/components/live-monitor";
import { PageHeader, Pagination, Tabs } from "@/components/ui";
import type { Paginated, SharedProps } from "@/types";

type Tab = "now" | "history" | "content" | "ai";

type SessionRow = {
    id: number;
    host_name: string;
    title: string | null;
    platform: string;
    source: string;
    live_url: string | null;
    started_at: string;
    ended_at: string | null;
    minutes: number;
    views: number;
    unique_viewers: number;
    peak: number;
    avg_watch_seconds: number;
    likes: number;
    comments: number;
    shares: number;
    new_followers: number;
    product_clicks: number;
    product_impressions?: number;
    products_pinned?: number;
    ctr_pct?: number;
    click_to_order_pct?: number;
    orders: number;
    units: number;
    gmv: number | null;
    avg_price?: number | null;
    orders_per_1000: number | null;
    snapshots: number;
};

type SessionDetail = SessionRow & {
    notes: string | null;
    created_by: string | null;
    products: { sku: string; name: string; units: number }[];
    story: {
        t: string;
        viewers: number;
        views: number;
        likes: number;
        orders: number;
        gmv: number | null;
    }[];
};

type ContentRow = {
    id: number;
    external_id?: string | null;
    title: string;
    url: string | null;
    platform: string;
    pillar: string;
    posted_at: string | null;
    duration_seconds?: number;
    views: number;
    likes: number;
    comments: number;
    shares: number;
    product_clicks?: number;
    ctr_pct?: number;
    orders: number;
    units: number;
    avg_customers?: number;
    gmv: number | null;
    gpm?: number | null;
    gained_14d: number | null;
    trend: { d: string; v: number }[];
    products?: { sku: string; name: string; units: number }[];
    source: string;
};

type ContentSummary = {
    posts: number;
    views: number;
    likes: number;
    comments: number;
    shares: number;
    product_clicks: number;
    avg_ctr_pct?: number | null;
    orders: number;
    units: number;
    gmv: number | null;
    avg_gpm?: number | null;
};

type ConnectionItem = {
    key: string;
    label: string;
    platform: string;
    status: "connected" | "pending" | "disconnected" | "error" | "unconfigured";
    detail: string;
    last_synced_at: string | null;
    action_url: string | null;
};

type PageProps = SharedProps & {
    tab: Tab;
    filters: { q: string; from: string | null; to: string | null };
    monitor: LiveMonitorData;
    connections?: ConnectionItem[];
    canCheckConnections?: boolean;
    shopeeLiveStatus?: {
        connected: boolean;
        active_session_id: string | null;
    };
    history: Paginated<SessionRow>;
    historySummary: {
        sessions: number;
        minutes: number;
        views: number;
        avg_views: number;
        peak: number;
        likes?: number;
        comments?: number;
        shares?: number;
        orders: number;
        units: number;
        gmv: number | null;
    };
    contents: Paginated<ContentRow>;
    contentSummary?: ContentSummary;
    financial: boolean;
};

function watchDuration(seconds: number): string {
    if (seconds <= 0) {
        return "–";
    }
    if (seconds < 60) {
        return `${seconds} dtk`;
    }
    const mins = Math.floor(seconds / 60);
    const rem = seconds % 60;
    return rem > 0 ? `${mins} mnt ${rem} dtk` : `${mins} mnt`;
}

function extractTikTokVideoId(c: ContentRow): string | null {
    if (c.external_id && /^\d{6,}$/.test(c.external_id)) {
        return c.external_id;
    }
    if (c.url) {
        const m = c.url.match(/\/video\/(\d{6,})/);
        if (m) {
            return m[1];
        }
    }
    return null;
}

function extractTikTokHandle(url: string | null): string | null {
    if (!url) {
        return null;
    }
    const m = url.match(/tiktok\.com\/(@[A-Za-z0-9._]+)/i);
    return m ? m[1] : null;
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

function dateTimeExact(iso: string): string {
    return `${dateLong(iso)} · ${clock(iso)} WIB`;
}

export default function LivePage() {
    const props = usePage<PageProps>().props;
    const {
        history,
        historySummary,
        contents,
        contentSummary,
        financial,
        filters,
        connections: initialConnections = [],
        canCheckConnections = false,
        shopeeLiveStatus,
    } = props;
    const { can } = useAccess();
    const [connections, setConnections] =
        useState<ConnectionItem[]>(initialConnections);
    const [checkingConn, setCheckingConn] = useState(false);
    const [checkSummary, setCheckSummary] = useState<{
        ok: boolean;
        message: string;
    } | null>(null);
    const [shopeeSessionInput, setShopeeSessionInput] = useState(
        shopeeLiveStatus?.active_session_id ?? "",
    );
    const [syncingShopeeLive, setSyncingShopeeLive] = useState(false);

    useEffect(() => {
        setConnections(initialConnections);
    }, [initialConnections]);

    const runConnectionCheck = async () => {
        setCheckingConn(true);
        setCheckSummary(null);
        try {
            const xsrf = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);
            const res = await fetch("/live/check-connections", {
                method: "POST",
                headers: {
                    Accept: "application/json",
                    "X-Requested-With": "XMLHttpRequest",
                    "X-XSRF-TOKEN": xsrf ? decodeURIComponent(xsrf[1]) : "",
                },
            });
            if (res.ok) {
                const payload = await res.json();
                if (Array.isArray(payload.connections)) {
                    setConnections(payload.connections);
                }
                setCheckSummary({
                    ok: Boolean(payload.ok),
                    message: String(payload.summary ?? "Pemeriksaan selesai."),
                });
            } else {
                setCheckSummary({
                    ok: false,
                    message:
                        "Gagal memeriksa koneksi API (HTTP " +
                        res.status +
                        ").",
                });
            }
        } catch {
            setCheckSummary({
                ok: false,
                message: "Koneksi ke server CRM terputus saat menguji API.",
            });
        } finally {
            setCheckingConn(false);
        }
    };

    const submitShopeeLiveSession = (e: React.FormEvent) => {
        e.preventDefault();
        const sid = shopeeSessionInput.trim();
        if (!/^\d+$/.test(sid)) {
            return;
        }
        router.post(
            "/live/shopee-session",
            { session_id: Number(sid) },
            {
                preserveScroll: true,
                onStart: () => setSyncingShopeeLive(true),
                onFinish: () => setSyncingShopeeLive(false),
            },
        );
    };
    const canManage = can("sales.manage");
    const { data: monitor, refresh, isLive } = useLiveMonitor(props.monitor);

    const [tab, setTab] = useState<Tab>(props.tab);
    const [scheduleOpen, setScheduleOpen] = useState(false);
    const [syncing, setSyncing] = useState(false);
    const [selectedContent, setSelectedContent] = useState<ContentRow | null>(
        null,
    );
    const [sessionId, setSessionId] = useState<number | null>(() => {
        if (typeof window === "undefined") {
            return null;
        }
        const id = Number(
            new URLSearchParams(window.location.search).get("session"),
        );
        return Number.isFinite(id) && id > 0 ? id : null;
    });

    const closeStory = useCallback(() => setSessionId(null), []);
    const closeContent = useCallback(() => setSelectedContent(null), []);

    const syncTikTokNow = () => {
        router.post(
            "/sales-analytics/sync-live",
            { days: 29 },
            {
                preserveScroll: true,
                onStart: () => setSyncing(true),
                onFinish: () => {
                    setSyncing(false);
                    void refresh();
                },
            },
        );
    };

    // Tab dan sesi yang dibuka tersimpan di URL (bisa dibagikan / tombol kembali).
    useEffect(() => {
        const url = new URL(window.location.href);
        url.searchParams.set("tab", tab);
        if (sessionId) {
            url.searchParams.set("session", String(sessionId));
        } else {
            url.searchParams.delete("session");
        }
        window.history.replaceState(window.history.state, "", url);
    }, [tab, sessionId]);

    const tabs = [
        {
            key: "now" as const,
            label: isLive ? "Sedang LIVE" : "Sekarang dan Jadwal",
            count: monitor.now.length || undefined,
        },
        {
            key: "history" as const,
            label: "Riwayat LIVE",
            count: history.total,
        },
        {
            key: "content" as const,
            label: "Riwayat Konten",
            count: contents.total,
        },
        { key: "ai" as const, label: "Analisis AI" },
    ];

    return (
        <>
            <Head title="LIVE dan Konten" />
            <div className="space-y-4">
                <PageHeader
                    title="LIVE dan Konten"
                    description="Data otomatis dari TikTok Shop, TikTok Organik, serta Shopee Live dan Video. Rupiah hanya terlihat oleh Owner."
                    actions={
                        canManage ? (
                            <div className="flex flex-wrap items-center gap-2">
                                <button
                                    type="button"
                                    disabled={syncing}
                                    onClick={syncTikTokNow}
                                    className="inline-flex h-9 items-center gap-1.5 rounded-lg bg-navy px-3 text-[13px] font-medium text-white shadow-xs hover:bg-navy-hover disabled:opacity-60"
                                >
                                    <RefreshCw
                                        className={`h-3.5 w-3.5 ${syncing ? "animate-spin" : ""}`}
                                    />
                                    {syncing
                                        ? "Menyinkronkan..."
                                        : "Sinkron TikTok"}
                                </button>
                                {tab === "now" && (
                                    <button
                                        type="button"
                                        onClick={() =>
                                            setScheduleOpen((v) => !v)
                                        }
                                        className="inline-flex h-9 items-center gap-1.5 rounded-lg border border-border-subtle bg-surface px-3 text-[13px] font-medium text-text-primary shadow-xs hover:bg-surface-muted"
                                    >
                                        <CalendarClock className="h-4 w-4 text-rose-600" />
                                        Jadwalkan LIVE
                                    </button>
                                )}
                            </div>
                        ) : undefined
                    }
                />

                {(monitor.latest_live || monitor.latest_content) && (
                    <div className="grid grid-cols-1 gap-2.5 sm:grid-cols-2">
                        {monitor.latest_live && (
                            <div className="flex items-start justify-between gap-3 rounded-xl border border-border-subtle bg-surface px-3.5 py-2.5 shadow-2xs">
                                <div className="min-w-0">
                                    <div className="flex flex-wrap items-center gap-1.5">
                                        <span className="inline-flex items-center gap-1 rounded-full bg-rose-50 px-2 py-0.5 text-[10px] font-semibold text-rose-700">
                                            <Radio className="h-2.5 w-2.5" />
                                            {monitor.latest_live.is_live
                                                ? "Sedang LIVE"
                                                : "LIVE Terakhir"}
                                        </span>
                                        <span className="text-[11px] font-medium text-text-secondary tabular-nums">
                                            {dateTimeExact(
                                                monitor.latest_live.started_at,
                                            )}
                                            {monitor.latest_live.ended_at &&
                                                ` – ${clock(monitor.latest_live.ended_at)} WIB`}
                                        </span>
                                    </div>
                                    <p className="mt-1 truncate text-[13px] font-semibold text-text-primary">
                                        {monitor.latest_live.host_name}
                                        {monitor.latest_live.title
                                            ? ` — ${monitor.latest_live.title}`
                                            : ""}
                                    </p>
                                    <p className="mt-0.5 text-[11px] text-text-muted tabular-nums">
                                        {duration(monitor.latest_live.minutes)}{" "}
                                        · {fmt(monitor.latest_live.views)} view
                                        · {fmt(monitor.latest_live.likes)} like
                                        · {fmt(monitor.latest_live.comments)}{" "}
                                        komen
                                    </p>
                                </div>
                                <button
                                    type="button"
                                    onClick={() =>
                                        setSessionId(monitor.latest_live!.id)
                                    }
                                    className="shrink-0 rounded-lg border border-border-subtle px-2.5 py-1 text-[11px] font-medium text-navy hover:border-navy"
                                >
                                    Story
                                </button>
                            </div>
                        )}
                        {monitor.latest_content && (
                            <div className="flex items-start justify-between gap-3 rounded-xl border border-border-subtle bg-surface px-3.5 py-2.5 shadow-2xs">
                                <div className="min-w-0">
                                    <div className="flex flex-wrap items-center gap-1.5">
                                        <span className="inline-flex items-center gap-1 rounded-full bg-sky-50 px-2 py-0.5 text-[10px] font-semibold text-sky-700">
                                            <Play className="h-2.5 w-2.5" />
                                            Konten Terakhir
                                        </span>
                                        <span className="text-[11px] font-medium text-text-secondary tabular-nums">
                                            {monitor.latest_content.posted_at
                                                ? dateTimeExact(
                                                      monitor.latest_content
                                                          .posted_at,
                                                  )
                                                : "Tanggal belum tersedia"}
                                        </span>
                                    </div>
                                    <p className="mt-1 truncate text-[13px] font-semibold text-text-primary">
                                        {monitor.latest_content.title}
                                    </p>
                                    <p className="mt-0.5 text-[11px] text-text-muted tabular-nums">
                                        {fmt(monitor.latest_content.views)} view
                                        · {fmt(monitor.latest_content.likes)}{" "}
                                        like ·{" "}
                                        {fmt(monitor.latest_content.comments)}{" "}
                                        komen ·{" "}
                                        {fmt(monitor.latest_content.shares)}{" "}
                                        share
                                    </p>
                                </div>
                                {monitor.latest_content.url && (
                                    <a
                                        href={monitor.latest_content.url}
                                        target="_blank"
                                        rel="noreferrer noopener"
                                        className="inline-flex shrink-0 items-center gap-1 rounded-lg border border-border-subtle px-2.5 py-1 text-[11px] font-medium text-navy hover:border-navy"
                                    >
                                        TikTok
                                        <ExternalLink className="h-3 w-3" />
                                    </a>
                                )}
                            </div>
                        )}
                    </div>
                )}

                {connections.length > 0 && (
                    <section className="overflow-hidden rounded-2xl border border-border-subtle/90 bg-surface shadow-xs">
                        <div className="flex flex-wrap items-center justify-between gap-2.5 border-b border-border-subtle/80 bg-surface-muted/45 px-4 py-3">
                            <div>
                                <p className="text-[13px] font-semibold tracking-tight text-text-primary">
                                    Status Koneksi API Konten dan LIVE (TikTok
                                    dan Shopee)
                                </p>
                                <p className="text-[11.5px] text-text-muted">
                                    Pantau sambungan langsung tiap jalur konten
                                    dan live; gangguan otomatis memicu alert
                                    sistem.
                                </p>
                            </div>
                            {canCheckConnections && (
                                <button
                                    type="button"
                                    disabled={checkingConn}
                                    onClick={() => void runConnectionCheck()}
                                    className="inline-flex h-8.5 items-center gap-1.5 rounded-xl border border-navy/25 bg-surface px-3 text-xs font-semibold text-navy shadow-2xs transition-all hover:border-navy hover:bg-indigo-50/50 disabled:opacity-60"
                                >
                                    <RefreshCw
                                        className={`h-3.5 w-3.5 ${checkingConn ? "animate-spin" : ""}`}
                                    />
                                    {checkingConn
                                        ? "Menguji API..."
                                        : "Cek Koneksi Sekarang"}
                                </button>
                            )}
                        </div>
                        <div className="p-3.5 sm:p-4">
                            {checkSummary && (
                                <p
                                    className={`mb-3 rounded-xl border px-3.5 py-2 text-xs font-medium ${
                                        checkSummary.ok
                                            ? "border-emerald-200 bg-emerald-50/80 text-emerald-800"
                                            : "border-amber-200 bg-amber-50/80 text-amber-900"
                                    }`}
                                >
                                    {checkSummary.message}
                                </p>
                            )}
                            <div className="grid grid-cols-1 gap-2.5 sm:grid-cols-2 lg:grid-cols-5">
                                {connections.map((conn) => {
                                    const isOk = conn.status === "connected";
                                    const isErr = conn.status === "error";
                                    const isPending = conn.status === "pending";
                                    const cardBorder = isOk
                                        ? "border-emerald-200/80 bg-emerald-50/25 hover:border-emerald-300"
                                        : isErr
                                          ? "border-rose-200/90 bg-rose-50/35 hover:border-rose-300"
                                          : isPending
                                            ? "border-amber-200/80 bg-amber-50/30 hover:border-amber-300"
                                            : "border-border-subtle bg-surface-muted/35 hover:border-navy/25";
                                    const badgeCls = isOk
                                        ? "bg-emerald-100/80 text-emerald-800"
                                        : isErr
                                          ? "bg-rose-100/90 text-rose-800"
                                          : isPending
                                            ? "bg-amber-100/80 text-amber-900"
                                            : "bg-surface-muted text-text-muted ring-1 ring-border-subtle";
                                    const badgeLabel = isOk
                                        ? "Terhubung"
                                        : isErr
                                          ? "Gangguan"
                                          : isPending
                                            ? "Perlu OAuth"
                                            : "Belum Diatur";

                                    return (
                                        <div
                                            key={conn.key}
                                            className={`flex flex-col justify-between gap-2 rounded-xl border p-3 transition-all duration-150 ${cardBorder}`}
                                        >
                                            <div className="space-y-1.5">
                                                <div className="flex items-start justify-between gap-1.5">
                                                    <span className="inline-flex items-center gap-1.5 text-[11.5px] font-semibold text-text-primary">
                                                        <span className="relative flex h-2 w-2 shrink-0">
                                                            {isOk && (
                                                                <span className="absolute inline-flex h-full w-full animate-ping rounded-full bg-emerald-400 opacity-60" />
                                                            )}
                                                            <span
                                                                className={`relative inline-flex h-2 w-2 rounded-full ${
                                                                    isOk
                                                                        ? "bg-emerald-500"
                                                                        : isErr
                                                                          ? "bg-rose-500"
                                                                          : isPending
                                                                            ? "bg-amber-500"
                                                                            : "bg-slate-400"
                                                                }`}
                                                            />
                                                        </span>
                                                        <span className="line-clamp-1">
                                                            {conn.label}
                                                        </span>
                                                    </span>
                                                    <span
                                                        className={`shrink-0 rounded-full px-2 py-0.5 text-[10px] font-semibold ${badgeCls}`}
                                                    >
                                                        {badgeLabel}
                                                    </span>
                                                </div>
                                                <p className="line-clamp-2 text-[11px] leading-relaxed text-text-muted">
                                                    {conn.detail}
                                                </p>
                                            </div>
                                            <div className="flex items-center justify-between gap-2 border-t border-border-subtle/60 pt-1.5 text-[10.5px]">
                                                <span className="truncate text-text-muted tabular-nums">
                                                    {conn.last_synced_at
                                                        ? `Sync ${dateTimeExact(conn.last_synced_at)}`
                                                        : conn.platform}
                                                </span>
                                                {conn.action_url && !isOk && (
                                                    <Link
                                                        href={conn.action_url}
                                                        className="shrink-0 font-semibold text-navy hover:underline"
                                                    >
                                                        Atur →
                                                    </Link>
                                                )}
                                            </div>
                                        </div>
                                    );
                                })}
                            </div>
                        </div>
                    </section>
                )}

                <Tabs
                    tabs={tabs}
                    value={tab}
                    onChange={setTab}
                    label="Bagian LIVE dan Konten"
                />

                {tab === "now" && (
                    <section className="overflow-hidden rounded-2xl border border-border-subtle bg-surface shadow-xs">
                        <TikTokSyncBanner data={monitor} />
                        {shopeeLiveStatus?.connected && canCheckConnections && (
                            <form
                                onSubmit={submitShopeeLiveSession}
                                className="flex flex-wrap items-center gap-2 border-b border-border-subtle bg-orange-50/40 px-4 py-2 text-xs"
                            >
                                <span className="font-semibold text-orange-900">
                                    Pantau Shopee Live lewat Session ID:
                                </span>
                                <input
                                    type="text"
                                    inputMode="numeric"
                                    value={shopeeSessionInput}
                                    onChange={(e) =>
                                        setShopeeSessionInput(
                                            e.target.value.replace(/\D/g, ""),
                                        )
                                    }
                                    placeholder="Masukkan angka Session ID Shopee Live"
                                    className="h-8 w-full rounded-lg border border-orange-200 bg-white px-2.5 text-xs outline-none focus:border-navy sm:h-7 sm:w-56"
                                />
                                <button
                                    type="submit"
                                    disabled={
                                        syncingShopeeLive ||
                                        shopeeSessionInput.trim() === ""
                                    }
                                    className="inline-flex h-7 items-center gap-1 rounded-lg bg-navy px-2.5 text-xs font-medium text-white hover:bg-navy-hover disabled:opacity-50"
                                >
                                    <RefreshCw
                                        className={`h-3 w-3 ${syncingShopeeLive ? "animate-spin" : ""}`}
                                    />
                                    Tarik Metrik Live
                                </button>
                            </form>
                        )}
                        {scheduleOpen && canManage && (
                            <ScheduleLiveForm
                                onDone={() => {
                                    setScheduleOpen(false);
                                    void refresh();
                                }}
                            />
                        )}

                        {monitor.now.length === 0 ? (
                            <div className="flex items-center gap-3 border-b border-border-subtle px-4 py-5">
                                <span className="flex h-10 w-10 shrink-0 items-center justify-center rounded-full bg-surface-muted">
                                    <Radio className="h-5 w-5 text-text-muted" />
                                </span>
                                <div>
                                    <p className="text-sm font-medium text-text-primary">
                                        Tidak ada LIVE yang sedang berjalan
                                    </p>
                                    <p className="text-xs text-text-muted">
                                        Begitu LIVE dimulai di TikTok, sesi,
                                        penonton, dan pesanannya muncul sendiri
                                        di sini.
                                    </p>
                                </div>
                            </div>
                        ) : (
                            monitor.now.map((s) => (
                                <LiveNowPanel
                                    key={s.id}
                                    s={s}
                                    financial={monitor.financial}
                                />
                            ))
                        )}

                        <ScheduleList
                            rows={monitor.schedules}
                            canManage={canManage}
                            onChanged={() => void refresh()}
                        />
                        {monitor.schedules.length === 0 && (
                            <p className="px-4 py-4 text-xs text-text-muted">
                                Belum ada jadwal LIVE 7 hari ke depan.
                            </p>
                        )}
                    </section>
                )}

                {tab === "history" && (
                    <HistoryTab
                        history={history}
                        summary={historySummary}
                        filters={filters}
                        financial={financial}
                        onOpen={setSessionId}
                    />
                )}

                {tab === "content" && (
                    <ContentTab
                        contents={contents}
                        summary={contentSummary}
                        filters={filters}
                        financial={financial}
                        onSelect={setSelectedContent}
                    />
                )}

                {tab === "ai" && (
                    <section className="rounded-2xl border border-border-subtle bg-surface p-4 shadow-xs">
                        <LiveAiInsight />
                    </section>
                )}
            </div>

            {sessionId !== null && (
                <SessionStory
                    id={sessionId}
                    financial={financial}
                    onClose={closeStory}
                />
            )}

            {selectedContent !== null && (
                <ContentPreviewDrawer
                    content={selectedContent}
                    financial={financial}
                    onClose={closeContent}
                />
            )}
        </>
    );
}

function FilterBar({
    filters,
    placeholder,
    tab,
}: {
    filters: PageProps["filters"];
    placeholder: string;
    tab: Tab;
}) {
    const [q, setQ] = useState(filters.q);
    const [from, setFrom] = useState(filters.from ?? "");
    const [to, setTo] = useState(filters.to ?? "");
    const active =
        filters.q !== "" || filters.from !== null || filters.to !== null;

    const apply = (next: { q: string; from: string; to: string }) =>
        router.get(
            "/live",
            {
                tab,
                ...(next.q ? { q: next.q } : {}),
                ...(next.from ? { from: next.from } : {}),
                ...(next.to ? { to: next.to } : {}),
            },
            {
                preserveState: true,
                preserveScroll: true,
                replace: true,
                only: [
                    "history",
                    "historySummary",
                    "contents",
                    "contentSummary",
                    "filters",
                ],
            },
        );

    return (
        <form
            className="grid grid-cols-1 gap-2 sm:flex sm:flex-wrap sm:items-end"
            onSubmit={(e) => {
                e.preventDefault();
                apply({ q, from, to });
            }}
        >
            <label className="relative sm:min-w-56 sm:flex-1">
                <span className="sr-only">Cari</span>
                <Search className="pointer-events-none absolute top-1/2 left-2.5 h-3.5 w-3.5 -translate-y-1/2 text-text-muted" />
                <input
                    type="search"
                    value={q}
                    onChange={(e) => setQ(e.target.value)}
                    placeholder={placeholder}
                    className={`${inputCls} h-9 pl-8`}
                />
            </label>
            <label className="text-[11px] text-text-muted">
                Dari
                <input
                    type="date"
                    value={from}
                    onChange={(e) => setFrom(e.target.value)}
                    className={`${inputCls} h-9`}
                />
            </label>
            <label className="text-[11px] text-text-muted">
                Sampai
                <input
                    type="date"
                    value={to}
                    onChange={(e) => setTo(e.target.value)}
                    className={`${inputCls} h-9`}
                />
            </label>
            <div className="flex gap-2">
                <button
                    type="submit"
                    className="h-9 flex-1 rounded-lg bg-navy px-3 text-xs font-medium text-white hover:bg-navy-hover sm:flex-none"
                >
                    Terapkan
                </button>
                {active && (
                    <button
                        type="button"
                        onClick={() => {
                            setQ("");
                            setFrom("");
                            setTo("");
                            apply({ q: "", from: "", to: "" });
                        }}
                        className="h-9 rounded-lg border border-border-subtle px-3 text-xs text-text-muted hover:bg-surface-muted"
                    >
                        Reset
                    </button>
                )}
            </div>
        </form>
    );
}

function HistoryTab({
    history,
    summary,
    filters,
    financial,
    onOpen,
}: {
    history: PageProps["history"];
    summary: PageProps["historySummary"];
    filters: PageProps["filters"];
    financial: boolean;
    onOpen: (id: number) => void;
}) {
    const tiles: [string, string][] = [
        ["Jumlah LIVE", fmt(summary.sessions)],
        ["Total durasi", summary.minutes > 0 ? duration(summary.minutes) : "–"],
        ["Total view", fmt(summary.views)],
        ["Total like", fmt(summary.likes ?? 0)],
        ["Total komentar", fmt(summary.comments ?? 0)],
        financial && summary.gmv !== null
            ? ["Omzet LIVE", rupiah(summary.gmv)]
            : ["Pesanan", `${fmt(summary.orders)} · ${fmt(summary.units)} pcs`],
    ];

    return (
        <section className="space-y-3 rounded-2xl border border-border-subtle bg-surface p-3 shadow-xs sm:p-4">
            <FilterBar
                filters={filters}
                placeholder="Cari host atau judul LIVE..."
                tab="history"
            />

            <div className="grid grid-cols-2 gap-2 sm:grid-cols-3 xl:grid-cols-6">
                {tiles.map(([label, value]) => (
                    <div
                        key={label}
                        className="rounded-lg border border-border-subtle px-3 py-2"
                    >
                        <p className="text-[11px] text-text-muted">{label}</p>
                        <p className="text-base font-semibold text-text-primary tabular-nums">
                            {value}
                        </p>
                    </div>
                ))}
            </div>

            {history.data.length === 0 ? (
                <p className="rounded-lg border border-dashed border-border-subtle px-3 py-8 text-center text-xs text-text-muted">
                    Belum ada LIVE yang selesai
                    {filters.q || filters.from || filters.to
                        ? " untuk filter ini"
                        : ""}
                    .
                </p>
            ) : (
                <>
                    {/* HP: kartu */}
                    <ul className="space-y-2 md:hidden">
                        {history.data.map((s) => (
                            <li key={s.id}>
                                <button
                                    type="button"
                                    onClick={() => onOpen(s.id)}
                                    className="w-full rounded-xl border border-border-subtle p-3 text-left active:bg-surface-muted"
                                >
                                    <div className="flex items-start justify-between gap-2">
                                        <div className="min-w-0">
                                            <p className="truncate text-sm font-semibold text-text-primary">
                                                {s.host_name}
                                            </p>
                                            <p className="truncate text-xs text-text-muted">
                                                {s.title ?? "Tanpa judul"}
                                            </p>
                                        </div>
                                        <p className="shrink-0 text-right text-[11px] text-text-muted tabular-nums">
                                            {dateLong(s.started_at)}
                                            <br />
                                            {clock(s.started_at)}
                                            {s.ended_at
                                                ? `–${clock(s.ended_at)}`
                                                : ""}{" "}
                                            WIB · {duration(s.minutes)}
                                        </p>
                                    </div>
                                    <div className="mt-2 grid grid-cols-4 gap-1 text-center tabular-nums">
                                        {[
                                            ["View", compact(s.views)],
                                            ["Like", compact(s.likes)],
                                            ["Komen", compact(s.comments)],
                                            ["Pesanan", fmt(s.orders)],
                                        ].map(([l, v]) => (
                                            <div
                                                key={l}
                                                className="rounded-md bg-surface-muted/70 py-1"
                                            >
                                                <p className="text-[10px] text-text-muted">
                                                    {l}
                                                </p>
                                                <p className="text-[13px] font-semibold text-text-primary">
                                                    {v}
                                                </p>
                                            </div>
                                        ))}
                                    </div>
                                </button>
                            </li>
                        ))}
                    </ul>

                    {/* iPad dan desktop: tabel */}
                    <div className="hidden overflow-x-auto rounded-xl border border-border-subtle md:block">
                        <table className="w-full text-[13px] tabular-nums md:min-w-[760px]">
                            <thead className="bg-surface-muted text-[11px] text-text-muted">
                                <tr>
                                    <th className="sticky left-0 z-10 border-r border-border-subtle bg-surface-muted px-3 py-2 text-left font-medium shadow-[2px_0_4px_-2px_rgba(0,0,0,0.06)]">
                                        LIVE
                                    </th>
                                    <th className="px-3 py-2 text-left font-medium">
                                        Waktu
                                    </th>
                                    <th className="px-3 py-2 text-right font-medium">
                                        Durasi
                                    </th>
                                    <th className="px-3 py-2 text-right font-medium">
                                        View
                                    </th>
                                    <th className="px-3 py-2 text-right font-medium">
                                        Like
                                    </th>
                                    <th className="px-3 py-2 text-right font-medium">
                                        Komen
                                    </th>
                                    <th className="hidden px-3 py-2 text-right font-medium lg:table-cell">
                                        Share
                                    </th>
                                    <th className="hidden px-3 py-2 text-right font-medium xl:table-cell">
                                        Puncak
                                    </th>
                                    <th className="px-3 py-2 text-right font-medium">
                                        Pesanan
                                    </th>
                                    {financial && (
                                        <th className="px-3 py-2 text-right font-medium">
                                            Omzet
                                        </th>
                                    )}
                                    <th className="px-3 py-2 text-right font-medium">
                                        Story
                                    </th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-border-subtle/70">
                                {history.data.map((s) => (
                                    <tr
                                        key={s.id}
                                        onClick={() => onOpen(s.id)}
                                        className="group cursor-pointer hover:bg-surface-muted/60"
                                    >
                                        <td className="sticky left-0 z-10 max-w-56 border-r border-border-subtle bg-surface px-3 py-2 shadow-[2px_0_4px_-2px_rgba(0,0,0,0.06)] group-hover:bg-surface-muted">
                                            <div className="flex items-center gap-1.5">
                                                <p className="truncate font-medium text-text-primary">
                                                    {s.host_name}
                                                </p>
                                                {s.live_url && (
                                                    <a
                                                        href={s.live_url}
                                                        target="_blank"
                                                        rel="noreferrer noopener"
                                                        onClick={(e) =>
                                                            e.stopPropagation()
                                                        }
                                                        aria-label="Buka LIVE TikTok"
                                                        className="shrink-0 text-text-muted hover:text-navy"
                                                    >
                                                        <ExternalLink className="h-3 w-3" />
                                                    </a>
                                                )}
                                            </div>
                                            <p className="truncate text-[11px] text-text-muted">
                                                {s.title ?? "Tanpa judul"}
                                            </p>
                                        </td>
                                        <td className="px-3 py-2 whitespace-nowrap text-text-secondary">
                                            <p>{dateLong(s.started_at)}</p>
                                            <p className="text-[11px] text-text-muted">
                                                {clock(s.started_at)}
                                                {s.ended_at
                                                    ? ` – ${clock(s.ended_at)}`
                                                    : ""}{" "}
                                                WIB
                                            </p>
                                        </td>
                                        <td className="px-3 py-2 text-right whitespace-nowrap">
                                            {duration(s.minutes)}
                                        </td>
                                        <td className="px-3 py-2 text-right font-medium text-text-primary">
                                            {fmt(s.views)}
                                        </td>
                                        <td className="px-3 py-2 text-right">
                                            {fmt(s.likes)}
                                        </td>
                                        <td className="px-3 py-2 text-right">
                                            {fmt(s.comments)}
                                        </td>
                                        <td className="hidden px-3 py-2 text-right lg:table-cell">
                                            {fmt(s.shares)}
                                        </td>
                                        <td className="hidden px-3 py-2 text-right xl:table-cell">
                                            {s.peak > 0 ? fmt(s.peak) : "–"}
                                        </td>
                                        <td className="px-3 py-2 text-right">
                                            {fmt(s.orders)}
                                        </td>
                                        {financial && (
                                            <td className="px-3 py-2 text-right whitespace-nowrap">
                                                {rupiah(s.gmv ?? 0)}
                                            </td>
                                        )}
                                        <td className="px-3 py-2 text-right whitespace-nowrap">
                                            <span className="inline-flex items-center rounded-md border border-border-subtle bg-surface px-2 py-0.5 text-[11px] font-medium text-navy group-hover:border-navy">
                                                Detail Story
                                            </span>
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                    <Pagination
                        links={history.links}
                        lastPage={history.last_page}
                    />
                </>
            )}
        </section>
    );
}

function TrendLine({ points }: { points: { d: string; v: number }[] }) {
    if (points.length < 2) {
        return <span className="text-[11px] text-text-muted">–</span>;
    }
    const min = Math.min(...points.map((p) => p.v));
    const max = Math.max(min + 1, ...points.map((p) => p.v));
    const d = points
        .map(
            (p, i) =>
                `${i ? "L" : "M"}${((i / (points.length - 1)) * 80).toFixed(1)},${(22 - ((p.v - min) / (max - min)) * 20).toFixed(1)}`,
        )
        .join(" ");
    return (
        <svg
            viewBox="0 0 80 24"
            className="h-6 w-20"
            role="img"
            aria-label="Tren view 14 hari"
        >
            <path
                d={d}
                fill="none"
                className="stroke-navy"
                strokeWidth="1.5"
                vectorEffect="non-scaling-stroke"
            />
        </svg>
    );
}

function ContentTab({
    contents,
    summary,
    filters,
    financial,
    onSelect,
}: {
    contents: PageProps["contents"];
    summary?: ContentSummary;
    filters: PageProps["filters"];
    financial: boolean;
    onSelect: (c: ContentRow) => void;
}) {
    const tiles: [string, string][] = summary
        ? [
              ["Total konten", fmt(summary.posts)],
              ["Total view", fmt(summary.views)],
              ["Total like", fmt(summary.likes)],
              ["Total komentar", fmt(summary.comments)],
              ["Total share", fmt(summary.shares)],
              financial && summary.gmv !== null
                  ? ["Omzet konten", rupiah(summary.gmv)]
                  : [
                        "Pesanan",
                        `${fmt(summary.orders)} · ${fmt(summary.units)} pcs`,
                    ],
          ]
        : [];

    return (
        <section className="space-y-3 rounded-2xl border border-border-subtle bg-surface p-3 shadow-xs sm:p-4">
            <div className="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-teal-200/70 bg-teal-50/40 px-3 py-2 text-[11px] text-teal-950">
                <p>
                    <strong>Khusus Akun Resmi @junsoofficial</strong> —
                    menampilkan video bertautan produk TikTok Shop (Shoppable
                    Video, 180 hari terakhir) milik akun resmi JUNSO. Video
                    kreator affiliate dipisahkan ke menu Affiliate.
                </p>
                <Link
                    href="/affiliates"
                    className="shrink-0 font-semibold text-navy underline-offset-2 hover:underline"
                >
                    Lihat Konten Affiliate →
                </Link>
            </div>

            <FilterBar
                filters={filters}
                placeholder="Cari judul konten @junsoofficial..."
                tab="content"
            />

            {tiles.length > 0 && (
                <div className="grid grid-cols-2 gap-2 sm:grid-cols-3 xl:grid-cols-6">
                    {tiles.map(([label, value]) => (
                        <div
                            key={label}
                            className="rounded-lg border border-border-subtle px-3 py-2"
                        >
                            <p className="text-[11px] text-text-muted">
                                {label}
                            </p>
                            <p className="text-base font-semibold text-text-primary tabular-nums">
                                {value}
                            </p>
                        </div>
                    ))}
                </div>
            )}

            {contents.data.length === 0 ? (
                <p className="rounded-lg border border-dashed border-border-subtle px-3 py-8 text-center text-xs text-text-muted">
                    Belum ada konten tercatat
                    {filters.q || filters.from || filters.to
                        ? " untuk filter ini"
                        : ""}
                    . Konten masuk otomatis dari TikTok Shop atau dicatat di
                    Analisis Penjualan.
                </p>
            ) : (
                <>
                    <ul className="space-y-2 md:hidden">
                        {contents.data.map((c) => (
                            <li
                                key={c.id}
                                onClick={() => onSelect(c)}
                                className="cursor-pointer rounded-xl border border-border-subtle p-3 active:bg-surface-muted"
                            >
                                <div className="flex items-start justify-between gap-2">
                                    <div className="min-w-0">
                                        <p className="line-clamp-2 text-sm font-medium text-text-primary">
                                            {c.title}
                                        </p>
                                        <p className="text-[11px] text-text-muted tabular-nums">
                                            {extractTikTokHandle(c.url) && (
                                                <span className="mr-1 font-semibold text-navy">
                                                    {extractTikTokHandle(c.url)}
                                                </span>
                                            )}
                                            {c.pillar}
                                            {c.posted_at &&
                                                ` · ${dateTimeExact(c.posted_at)}`}
                                        </p>
                                    </div>
                                    <div className="flex shrink-0 items-center gap-1">
                                        <button
                                            type="button"
                                            onClick={(e) => {
                                                e.stopPropagation();
                                                onSelect(c);
                                            }}
                                            aria-label="Putar konten"
                                            className="rounded-md border border-navy/30 bg-navy/5 p-1.5 text-navy"
                                        >
                                            <Play className="h-3.5 w-3.5" />
                                        </button>
                                        {c.url && (
                                            <a
                                                href={c.url}
                                                target="_blank"
                                                rel="noreferrer noopener"
                                                onClick={(e) =>
                                                    e.stopPropagation()
                                                }
                                                aria-label="Buka konten di TikTok"
                                                className="rounded-md border border-border-subtle p-1.5 text-text-muted"
                                            >
                                                <ExternalLink className="h-3.5 w-3.5" />
                                            </a>
                                        )}
                                    </div>
                                </div>
                                <div className="mt-2 flex items-center justify-between gap-2">
                                    <div className="grid flex-1 grid-cols-4 gap-1 text-center tabular-nums">
                                        {[
                                            ["View", compact(c.views)],
                                            ["Like", compact(c.likes)],
                                            ["Komen", compact(c.comments)],
                                            ["Pesanan", fmt(c.orders)],
                                        ].map(([l, v]) => (
                                            <div
                                                key={l}
                                                className="rounded-md bg-surface-muted/70 py-1"
                                            >
                                                <p className="text-[10px] text-text-muted">
                                                    {l}
                                                </p>
                                                <p className="text-[13px] font-semibold text-text-primary">
                                                    {v}
                                                </p>
                                            </div>
                                        ))}
                                    </div>
                                    <TrendLine points={c.trend} />
                                </div>
                            </li>
                        ))}
                    </ul>

                    <div className="hidden overflow-x-auto rounded-xl border border-border-subtle md:block">
                        <table className="w-full text-[13px] tabular-nums md:min-w-[820px]">
                            <thead className="bg-surface-muted text-[11px] text-text-muted">
                                <tr>
                                    <th className="sticky left-0 z-10 border-r border-border-subtle bg-surface-muted px-3 py-2 text-left font-medium shadow-[2px_0_4px_-2px_rgba(0,0,0,0.06)]">
                                        Konten Asli
                                    </th>
                                    <th className="px-3 py-2 text-left font-medium">
                                        Diunggah
                                    </th>
                                    <th className="px-3 py-2 text-right font-medium">
                                        View
                                    </th>
                                    <th className="px-3 py-2 text-right font-medium">
                                        Like
                                    </th>
                                    <th className="px-3 py-2 text-right font-medium">
                                        Komen
                                    </th>
                                    <th className="hidden px-3 py-2 text-right font-medium lg:table-cell">
                                        Share
                                    </th>
                                    <th className="hidden px-3 py-2 text-center font-medium xl:table-cell">
                                        Tren 14 Hari
                                    </th>
                                    <th className="px-3 py-2 text-right font-medium">
                                        Pesanan
                                    </th>
                                    {financial && (
                                        <th className="px-3 py-2 text-right font-medium">
                                            Omzet
                                        </th>
                                    )}
                                    <th className="px-3 py-2 text-right font-medium">
                                        Aksi
                                    </th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-border-subtle/70">
                                {contents.data.map((c) => (
                                    <tr
                                        key={c.id}
                                        onClick={() => onSelect(c)}
                                        className="group cursor-pointer hover:bg-surface-muted/60"
                                    >
                                        <td className="sticky left-0 z-10 max-w-64 border-r border-border-subtle bg-surface px-3 py-2 shadow-[2px_0_4px_-2px_rgba(0,0,0,0.06)] group-hover:bg-surface-muted">
                                            <p className="truncate font-medium text-text-primary">
                                                {c.title}
                                            </p>
                                            <p className="text-[11px] text-text-muted">
                                                {extractTikTokHandle(c.url) && (
                                                    <span className="mr-1.5 font-semibold text-navy">
                                                        {extractTikTokHandle(
                                                            c.url,
                                                        )}
                                                    </span>
                                                )}
                                                {c.pillar}
                                                {(c.duration_seconds ?? 0) >
                                                    0 && (
                                                    <span className="ml-1.5">
                                                        ·{" "}
                                                        {watchDuration(
                                                            c.duration_seconds ??
                                                                0,
                                                        )}
                                                    </span>
                                                )}
                                                {(c.ctr_pct ?? 0) > 0 && (
                                                    <span className="ml-1.5 font-medium text-teal-700">
                                                        CTR{" "}
                                                        {(
                                                            c.ctr_pct ?? 0
                                                        ).toLocaleString(
                                                            "id-ID",
                                                            {
                                                                maximumFractionDigits: 2,
                                                            },
                                                        )}
                                                        %
                                                    </span>
                                                )}
                                                {c.gained_14d !== null &&
                                                    c.gained_14d > 0 && (
                                                        <span className="ml-1.5 font-medium text-emerald-700">
                                                            +
                                                            {compact(
                                                                c.gained_14d,
                                                            )}{" "}
                                                            (14 hr)
                                                        </span>
                                                    )}
                                            </p>
                                        </td>
                                        <td className="px-3 py-2 whitespace-nowrap text-text-secondary">
                                            {c.posted_at ? (
                                                <>
                                                    <p>
                                                        {dateLong(c.posted_at)}
                                                    </p>
                                                    <p className="text-[11px] text-text-muted">
                                                        {clock(c.posted_at)} WIB
                                                    </p>
                                                </>
                                            ) : (
                                                "–"
                                            )}
                                        </td>
                                        <td className="px-3 py-2 text-right font-medium text-text-primary">
                                            {fmt(c.views)}
                                        </td>
                                        <td className="px-3 py-2 text-right">
                                            {fmt(c.likes)}
                                        </td>
                                        <td className="px-3 py-2 text-right">
                                            {fmt(c.comments)}
                                        </td>
                                        <td className="hidden px-3 py-2 text-right lg:table-cell">
                                            {fmt(c.shares)}
                                        </td>
                                        <td className="hidden px-3 py-2 xl:table-cell">
                                            <div className="flex justify-center">
                                                <TrendLine points={c.trend} />
                                            </div>
                                        </td>
                                        <td className="px-3 py-2 text-right">
                                            {fmt(c.orders)}
                                        </td>
                                        {financial && (
                                            <td className="px-3 py-2 text-right whitespace-nowrap">
                                                {rupiah(c.gmv ?? 0)}
                                            </td>
                                        )}
                                        <td className="px-3 py-2 text-right whitespace-nowrap">
                                            <div className="inline-flex items-center gap-1.5">
                                                <button
                                                    type="button"
                                                    onClick={(e) => {
                                                        e.stopPropagation();
                                                        onSelect(c);
                                                    }}
                                                    className="inline-flex items-center gap-1 rounded-md border border-border-subtle bg-surface px-2 py-0.5 text-[11px] font-medium text-navy hover:border-navy"
                                                >
                                                    <Play className="h-3 w-3" />
                                                    Tonton
                                                </button>
                                                {c.url && (
                                                    <a
                                                        href={c.url}
                                                        target="_blank"
                                                        rel="noreferrer noopener"
                                                        onClick={(e) =>
                                                            e.stopPropagation()
                                                        }
                                                        aria-label="Buka video asli di TikTok"
                                                        className="inline-flex items-center rounded-md border border-border-subtle p-1 text-text-muted hover:border-navy hover:text-navy"
                                                    >
                                                        <ExternalLink className="h-3 w-3" />
                                                    </a>
                                                )}
                                            </div>
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                    <Pagination
                        links={contents.links}
                        lastPage={contents.last_page}
                    />
                </>
            )}
        </section>
    );
}

/** Pratinjau konten asli TikTok + data view, interaksi, dan produk tertaut. */
function ContentPreviewDrawer({
    content,
    financial,
    onClose,
}: {
    content: ContentRow;
    financial: boolean;
    onClose: () => void;
}) {
    const videoId = extractTikTokVideoId(content);

    useEffect(() => {
        const onKey = (e: KeyboardEvent) => e.key === "Escape" && onClose();
        window.addEventListener("keydown", onKey);
        return () => window.removeEventListener("keydown", onKey);
    }, [onClose]);

    const metrics: [string, string][] = [
        ["Total view", fmt(content.views)],
        [
            "Kenaikan 14 hr",
            content.gained_14d !== null && content.gained_14d > 0
                ? `+${fmt(content.gained_14d)}`
                : "–",
        ],
        [
            "Durasi video",
            (content.duration_seconds ?? 0) > 0
                ? watchDuration(content.duration_seconds ?? 0)
                : "–",
        ],
        [
            "CTR produk",
            (content.ctr_pct ?? 0) > 0
                ? `${(content.ctr_pct ?? 0).toLocaleString("id-ID", { maximumFractionDigits: 2 })}%`
                : "–",
        ],
        ["Like", fmt(content.likes)],
        ["Komentar", fmt(content.comments)],
        ["Share", fmt(content.shares)],
        ["Klik produk", fmt(content.product_clicks ?? 0)],
        ["Pesanan", fmt(content.orders)],
        ["Pcs terjual", fmt(content.units)],
        ...(financial && content.gmv !== null
            ? ([
                  ["Omzet", rupiah(content.gmv)],
                  ["GPM per 1.000 view", rupiah(content.gpm ?? 0)],
              ] as [string, string][])
            : []),
    ];

    return (
        <div
            className="fixed inset-0 z-50 flex items-end justify-center bg-black/40 sm:items-stretch sm:justify-end"
            onClick={onClose}
        >
            <aside
                role="dialog"
                aria-modal="true"
                aria-label="Detail dan Video Asli Konten"
                onClick={(e) => e.stopPropagation()}
                className="flex max-h-[92dvh] w-full flex-col overflow-hidden rounded-t-2xl bg-surface shadow-xl sm:max-h-none sm:max-w-xl sm:rounded-none md:max-w-2xl"
            >
                <div className="flex items-start justify-between gap-3 border-b border-border-subtle px-4 py-3">
                    <div className="min-w-0">
                        <p className="text-[11px] font-semibold tracking-wide text-navy uppercase">
                            Konten Asli · {content.pillar}
                        </p>
                        <h2 className="line-clamp-2 text-sm font-semibold text-text-primary">
                            {content.title}
                        </h2>
                        {content.posted_at && (
                            <p className="mt-0.5 text-xs text-text-muted tabular-nums">
                                Diunggah {dateTimeExact(content.posted_at)}
                            </p>
                        )}
                    </div>
                    <div className="flex shrink-0 items-center gap-1.5">
                        {content.url && (
                            <a
                                href={content.url}
                                target="_blank"
                                rel="noreferrer noopener"
                                className="inline-flex h-8 items-center gap-1 rounded-lg bg-navy px-2.5 text-xs font-medium text-white hover:bg-navy-hover"
                            >
                                <ExternalLink className="h-3.5 w-3.5" />
                                Buka di TikTok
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

                <div className="min-h-0 flex-1 space-y-4 overflow-y-auto px-4 py-4">
                    <div className="grid grid-cols-2 gap-2 sm:grid-cols-3">
                        {metrics.map(([l, v]) => (
                            <div
                                key={l}
                                className="rounded-lg border border-border-subtle px-2.5 py-1.5"
                            >
                                <p className="text-[10px] text-text-muted">
                                    {l}
                                </p>
                                <p className="text-[15px] font-semibold text-text-primary tabular-nums">
                                    {v}
                                </p>
                            </div>
                        ))}
                    </div>

                    {content.source === "api" &&
                        content.likes === 0 &&
                        content.comments === 0 && (
                            <p className="rounded-lg border border-sky-200 bg-sky-50/70 px-3 py-2 text-[11px] text-sky-900">
                                Jika angka like dan komentar masih 0, klik{" "}
                                <strong>Sinkron TikTok</strong> untuk menarik
                                detail video 30 hari terakhir (atau buka
                                langsung di TikTok jika video tidak ditautkan
                                keranjang kuning).
                            </p>
                        )}

                    {videoId ? (
                        <div className="overflow-hidden rounded-xl border border-border-subtle bg-slate-950/5">
                            <div className="flex items-center justify-between border-b border-border-subtle bg-surface-muted/60 px-3 py-1.5 text-[11px] text-text-muted">
                                <span>Pratinjau Video TikTok Asli</span>
                                <span className="font-mono">ID {videoId}</span>
                            </div>
                            <div className="flex justify-center bg-black/5 p-2">
                                <iframe
                                    src={`https://www.tiktok.com/embed/v2/${videoId}`}
                                    title={content.title}
                                    className="h-[520px] w-full max-w-[340px] rounded-lg border-0 bg-white"
                                    allow="encrypted-media;"
                                    allowFullScreen
                                />
                            </div>
                        </div>
                    ) : (
                        content.url && (
                            <a
                                href={content.url}
                                target="_blank"
                                rel="noreferrer noopener"
                                className="flex items-center justify-center gap-2 rounded-xl border border-dashed border-border-subtle px-4 py-6 text-xs font-medium text-navy hover:bg-surface-muted"
                            >
                                <ExternalLink className="h-4 w-4" />
                                Buka Konten Asli di Tab Baru
                            </a>
                        )
                    )}

                    {content.products && content.products.length > 0 && (
                        <div>
                            <h3 className="mb-1 text-[13px] font-semibold text-text-primary">
                                Produk keranjang kuning tertaut
                            </h3>
                            <ul className="divide-y divide-border-subtle/60 rounded-lg border border-border-subtle">
                                {content.products.map((p) => (
                                    <li
                                        key={p.sku}
                                        className="flex justify-between gap-2 px-3 py-1.5 text-xs"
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
                        </div>
                    )}
                </div>
            </aside>
        </div>
    );
}

/** Story satu LIVE: angka akhir + perjalanan angka dari menit ke menit. */
function SessionStory({
    id,
    financial,
    onClose,
}: {
    id: number;
    financial: boolean;
    onClose: () => void;
}) {
    const [data, setData] = useState<SessionDetail | null>(null);
    const [error, setError] = useState(false);

    useEffect(() => {
        const ctrl = new AbortController();
        setData(null);
        setError(false);
        fetch(`/live/sessions/${id}`, {
            headers: { Accept: "application/json" },
            credentials: "same-origin",
            signal: ctrl.signal,
        })
            .then((r) => {
                if (!r.ok) {
                    throw new Error(String(r.status));
                }
                return r.json() as Promise<SessionDetail>;
            })
            .then(setData)
            .catch((e: unknown) => {
                if (!(e instanceof DOMException && e.name === "AbortError")) {
                    setError(true);
                }
            });
        const onKey = (e: KeyboardEvent) => e.key === "Escape" && onClose();
        window.addEventListener("keydown", onKey);
        return () => {
            ctrl.abort();
            window.removeEventListener("keydown", onKey);
        };
    }, [id, onClose]);

    const audienceStats: [string, string][] = data
        ? [
              ["Total view", fmt(data.views)],
              ["Penonton unik", fmt(data.unique_viewers)],
              [
                  "Puncak penonton",
                  data.peak > 0 ? fmt(data.peak) : "– (belum ada data TikTok)",
              ],
              ["Rata-rata tonton", watchDuration(data.avg_watch_seconds)],
              ["Like", fmt(data.likes)],
              ["Komentar", fmt(data.comments)],
              ["Share", fmt(data.shares)],
              ["Follower baru", fmt(data.new_followers)],
          ]
        : [];

    const salesStats: [string, string][] = data
        ? [
              ["Impresi produk", fmt(data.product_impressions ?? 0)],
              ["Klik produk", fmt(data.product_clicks)],
              [
                  "CTR produk",
                  (data.ctr_pct ?? 0) > 0
                      ? `${(data.ctr_pct ?? 0).toLocaleString("id-ID", { maximumFractionDigits: 2 })}%`
                      : "–",
              ],
              [
                  "Klik → Order",
                  (data.click_to_order_pct ?? 0) > 0
                      ? `${(data.click_to_order_pct ?? 0).toLocaleString("id-ID", { maximumFractionDigits: 2 })}%`
                      : "–",
              ],
              ["Produk dipin", fmt(data.products_pinned ?? 0)],
              ["Pesanan", fmt(data.orders)],
              ["Pcs terjual", fmt(data.units)],
              ...(financial && data.gmv !== null
                  ? ([
                        ["Omzet", rupiah(data.gmv)],
                        ...(data.avg_price && data.avg_price > 0
                            ? [["Harga rata-rata", rupiah(data.avg_price)]]
                            : []),
                    ] as [string, string][])
                  : ([
                        [
                            "Per 1.000 view",
                            data.orders_per_1000 !== null
                                ? `${data.orders_per_1000} pesanan`
                                : "–",
                        ],
                    ] as [string, string][])),
          ]
        : [];

    return (
        <div
            className="fixed inset-0 z-50 flex items-end justify-center bg-black/40 sm:items-stretch sm:justify-end"
            onClick={onClose}
        >
            <aside
                role="dialog"
                aria-modal="true"
                aria-label="Story LIVE"
                onClick={(e) => e.stopPropagation()}
                className="flex max-h-[92dvh] w-full flex-col overflow-hidden rounded-t-2xl bg-surface shadow-xl sm:max-h-none sm:max-w-xl sm:rounded-none md:max-w-2xl"
            >
                <div className="flex items-start justify-between gap-3 border-b border-border-subtle px-4 py-3">
                    <div className="min-w-0">
                        <p className="text-[11px] font-semibold tracking-wide text-rose-600 uppercase">
                            Story LIVE
                        </p>
                        <h2 className="truncate text-base font-semibold text-text-primary">
                            {data ? data.host_name : "Memuat..."}
                        </h2>
                        {data && (
                            <p className="text-xs text-text-muted">
                                {data.title ? `${data.title} · ` : ""}
                                {dateLong(data.started_at)},{" "}
                                {clock(data.started_at)}
                                {data.ended_at
                                    ? `–${clock(data.ended_at)}`
                                    : ""}{" "}
                                · {duration(data.minutes)}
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
                                Buka TikTok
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

                <div className="min-h-0 flex-1 space-y-4 overflow-y-auto px-4 py-4">
                    {error ? (
                        <p className="text-sm text-text-muted">
                            LIVE ini tidak ditemukan atau gagal dimuat.
                        </p>
                    ) : data === null ? (
                        <div className="space-y-2" aria-busy="true">
                            {[0, 1, 2].map((i) => (
                                <div
                                    key={i}
                                    className="h-14 animate-pulse rounded-lg bg-surface-muted"
                                />
                            ))}
                        </div>
                    ) : (
                        <>
                            <div>
                                <h3 className="mb-1.5 text-[12px] font-semibold text-text-secondary">
                                    Penonton dan Interaksi LIVE
                                </h3>
                                <div className="grid grid-cols-2 gap-2 sm:grid-cols-4">
                                    {audienceStats.map(([l, v]) => (
                                        <div
                                            key={l}
                                            className="rounded-lg border border-border-subtle px-2.5 py-1.5"
                                        >
                                            <p className="text-[10px] text-text-muted">
                                                {l}
                                            </p>
                                            <p className="text-[15px] font-semibold text-text-primary tabular-nums">
                                                {v}
                                            </p>
                                        </div>
                                    ))}
                                </div>
                            </div>

                            <div>
                                <h3 className="mb-1.5 text-[12px] font-semibold text-text-secondary">
                                    Konversi dan Penjualan LIVE
                                </h3>
                                <div className="grid grid-cols-2 gap-2 sm:grid-cols-4">
                                    {salesStats.map(([l, v]) => (
                                        <div
                                            key={l}
                                            className="rounded-lg border border-border-subtle bg-surface-muted/35 px-2.5 py-1.5"
                                        >
                                            <p className="text-[10px] text-text-muted">
                                                {l}
                                            </p>
                                            <p className="text-[15px] font-semibold text-text-primary tabular-nums">
                                                {v}
                                            </p>
                                        </div>
                                    ))}
                                </div>
                            </div>

                            <div>
                                <h3 className="text-[13px] font-semibold text-text-primary">
                                    Perjalanan LIVE
                                </h3>
                                <p className="text-[11px] text-text-muted">
                                    {data.story.length > 0
                                        ? `${data.story.length} catatan angka selama LIVE${data.source === "api" ? " dari TikTok Shop" : " dari tim"}.`
                                        : "LIVE ini hanya punya angka akhir, tanpa catatan per menit."}
                                </p>
                                <ViewerChart
                                    points={data.story.map((p) => ({
                                        t: p.t,
                                        viewers: p.viewers,
                                        views: p.views,
                                        orders: p.orders,
                                    }))}
                                />
                            </div>

                            {data.story.length > 0 && (
                                <div className="max-h-64 overflow-auto rounded-lg border border-border-subtle">
                                    <table className="w-full text-xs tabular-nums">
                                        <thead className="sticky top-0 bg-surface-muted text-[11px] text-text-muted">
                                            <tr>
                                                <th className="px-2 py-1.5 text-left font-medium">
                                                    Jam
                                                </th>
                                                <th className="px-2 py-1.5 text-right font-medium">
                                                    Penonton
                                                </th>
                                                <th className="px-2 py-1.5 text-right font-medium">
                                                    Total view
                                                </th>
                                                <th className="px-2 py-1.5 text-right font-medium">
                                                    Like
                                                </th>
                                                <th className="px-2 py-1.5 text-right font-medium">
                                                    Pesanan
                                                </th>
                                                {financial && (
                                                    <th className="px-2 py-1.5 text-right font-medium">
                                                        Omzet
                                                    </th>
                                                )}
                                            </tr>
                                        </thead>
                                        <tbody className="divide-y divide-border-subtle/60">
                                            {[...data.story]
                                                .reverse()
                                                .map((p) => (
                                                    <tr key={p.t}>
                                                        <td className="px-2 py-1.5">
                                                            {clock(p.t)}
                                                        </td>
                                                        <td className="px-2 py-1.5 text-right">
                                                            {fmt(p.viewers)}
                                                        </td>
                                                        <td className="px-2 py-1.5 text-right">
                                                            {fmt(p.views)}
                                                        </td>
                                                        <td className="px-2 py-1.5 text-right">
                                                            {fmt(p.likes)}
                                                        </td>
                                                        <td className="px-2 py-1.5 text-right">
                                                            {fmt(p.orders)}
                                                        </td>
                                                        {financial && (
                                                            <td className="px-2 py-1.5 text-right whitespace-nowrap">
                                                                {rupiah(
                                                                    p.gmv ?? 0,
                                                                )}
                                                            </td>
                                                        )}
                                                    </tr>
                                                ))}
                                        </tbody>
                                    </table>
                                </div>
                            )}

                            {data.products.length > 0 && (
                                <div>
                                    <h3 className="mb-1 text-[13px] font-semibold text-text-primary">
                                        Produk terjual
                                    </h3>
                                    <ul className="divide-y divide-border-subtle/60 rounded-lg border border-border-subtle">
                                        {data.products.map((p) => (
                                            <li
                                                key={p.sku}
                                                className="flex justify-between gap-2 px-3 py-1.5 text-xs"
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
                                </div>
                            )}

                            {data.notes && (
                                <p className="rounded-lg bg-surface-muted/70 px-3 py-2 text-xs text-text-secondary">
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
