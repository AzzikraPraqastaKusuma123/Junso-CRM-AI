import { Link } from "@inertiajs/react";
import {
    BarChart3,
    ChevronDown,
    ChevronUp,
    ExternalLink,
    Radio,
    Video,
} from "lucide-react";
import { useState } from "react";

export type AssistantInsightsData = {
    updated_label: string;
    live_now: Array<{
        id: number;
        host_name: string;
        title: string | null;
        platform: string;
        live_url: string | null;
        current_viewers: number;
        views: number;
        peak_viewers: number;
        orders_count: number;
        minutes: number;
    }>;
    live: {
        sessions_7d: number;
        sessions_30d: number;
        tiktok_sessions_30d?: number;
        shopee_sessions_30d?: number;
        total_views_7d: number;
        avg_views_30d: number;
        peak_max_30d: number;
        avg_enter_room_rate_pct?: number | null;
        avg_watch_seconds?: number | null;
        avg_ctr_pct?: number | null;
        avg_ctor_pct?: number | null;
        total_clicks_7d?: number;
        total_atc_7d?: number;
        orders_7d: number;
        units_7d: number;
        orders_per_1000: number | null;
        best_host: string | null;
        best_hour: string | null;
        latest_session: {
            id: number;
            host_name: string;
            title: string | null;
            platform: string;
            live_url: string | null;
            date_label: string;
            duration_label: string;
            views: number;
            peak_viewers: number;
            likes: number;
            orders: number;
            units: number;
            avg_watch_seconds?: number;
            enter_room_rate_pct?: number | null;
            ctr_pct?: number | null;
            atc?: number;
            clicks?: number;
        } | null;
        analysis_note: string;
    };
    content: {
        posts_7d: number;
        posts_30d: number;
        total_views_7d: number;
        total_views_30d: number;
        avg_views_30d: number;
        total_likes_7d: number;
        total_comments_7d: number;
        total_shares_7d: number;
        engagement_rate_pct: number;
        clicks_7d?: number;
        avg_ctr_pct?: number | null;
        orders_7d: number;
        units_7d: number;
        ramai_sepi_count?: number;
        best_pillar: string | null;
        platform_breakdown?: Array<{
            key: string;
            platform: string;
            posts: number;
            views: number;
            er_pct: number;
            orders: number;
        }>;
        top_post: {
            id: number;
            title: string;
            platform: string;
            pillar: string;
            url: string | null;
            views: number;
            likes: number;
            comments: number;
            shares: number;
            er_pct: number;
            clicks?: number;
            ctr_pct?: number | null;
            orders: number;
            status_label?: string;
            posted_label: string | null;
        } | null;
        recent_posts: Array<{
            id: number;
            title: string;
            platform: string;
            pillar: string;
            url: string | null;
            views: number;
            likes: number;
            comments: number;
            shares: number;
            er_pct: number;
            clicks?: number;
            ctr_pct?: number | null;
            orders: number;
            status_label?: string;
            posted_label: string | null;
        }>;
        analysis_note: string;
    };
};

const fmtNum = (n: number) => n.toLocaleString("id-ID");

/**
 * Panel ringkasan Data LIVE dan Analisis Konten di bagian atas ruang bot Asisten Junso.
 * Seluruh data diambil langsung dari database tanpa angka omzet/rupiah (aman untuk semua peran).
 */
export function AssistantLiveContentPanel({
    insights,
    showLiveLink = true,
}: {
    insights: AssistantInsightsData;
    showLiveLink?: boolean;
}) {
    const [expanded, setExpanded] = useState(true);
    const hasLiveNow = insights.live_now.length > 0;

    return (
        <div className="shrink-0 border-b border-border-subtle bg-surface">
            <div className="flex flex-wrap items-center justify-between gap-2 px-3.5 py-2.5 sm:px-5">
                <div className="flex min-w-0 items-center gap-2">
                    <BarChart3 className="h-4 w-4 shrink-0 text-navy" />
                    <span className="truncate text-[13px] font-semibold text-text-primary">
                        Data LIVE dan Analisis Konten
                    </span>
                    {hasLiveNow ? (
                        <span className="inline-flex shrink-0 items-center gap-1 rounded-md bg-accent px-2 py-0.5 text-[10.5px] font-semibold text-white">
                            <span className="h-1.5 w-1.5 rounded-full bg-white" />
                            SEDANG LIVE ({insights.live_now.length})
                        </span>
                    ) : (
                        <span className="hidden shrink-0 text-[11px] text-text-muted tabular-nums sm:inline">
                            Update {insights.updated_label}
                        </span>
                    )}
                </div>

                <div className="flex items-center gap-2">
                    {showLiveLink && (
                        <Link
                            href="/live"
                            className="inline-flex min-h-[32px] items-center gap-1 rounded-md border border-border-subtle bg-surface px-2.5 text-[11.5px] font-medium text-navy transition-colors hover:bg-surface-muted"
                        >
                            Halaman LIVE
                            <ExternalLink className="h-3 w-3" />
                        </Link>
                    )}
                    <button
                        type="button"
                        onClick={() => setExpanded((v) => !v)}
                        aria-expanded={expanded}
                        className="inline-flex min-h-[32px] items-center gap-1 rounded-md px-2 text-[11.5px] font-medium text-text-muted transition-colors hover:bg-surface-muted hover:text-text-primary"
                    >
                        {expanded ? "Ringkas" : "Tampilkan"}
                        {expanded ? (
                            <ChevronUp className="h-3.5 w-3.5" />
                        ) : (
                            <ChevronDown className="h-3.5 w-3.5" />
                        )}
                    </button>
                </div>
            </div>

            {expanded && (
                <div className="border-t border-border-subtle">
                    {hasLiveNow && (
                        <div className="divide-y divide-rose-100 border-b border-rose-100 bg-rose-50/55">
                            {insights.live_now.map((s) => (
                                <div
                                    key={s.id}
                                    className="flex flex-wrap items-center justify-between gap-2 px-3.5 py-2 text-[12px] sm:px-5"
                                >
                                    <div className="min-w-0 flex-1">
                                        <span className="font-semibold text-text-primary">
                                            {s.host_name}
                                        </span>
                                        <span className="text-text-secondary">
                                            {" "}
                                            · {s.platform}
                                            {s.title ? ` — ${s.title}` : ""}
                                        </span>
                                        <span className="ml-2 text-text-muted tabular-nums">
                                            {fmtNum(s.current_viewers)} penonton aktif ·{" "}
                                            {fmtNum(s.orders_count)} pesanan ·{" "}
                                            {s.minutes} mnt
                                        </span>
                                    </div>
                                    {s.live_url && (
                                        <a
                                            href={s.live_url}
                                            target="_blank"
                                            rel="noreferrer noopener"
                                            className="inline-flex min-h-[32px] shrink-0 items-center gap-1 rounded-md bg-accent px-2.5 text-[11.5px] font-medium text-white hover:opacity-90"
                                        >
                                            <Radio className="h-3 w-3" />
                                            Tonton LIVE
                                        </a>
                                    )}
                                </div>
                            ))}
                        </div>
                    )}

                    <div className="grid grid-cols-1 divide-y divide-border-subtle md:grid-cols-2 md:divide-x md:divide-y-0">
                        {/* Kolom 1: Data & Analisis LIVE */}
                        <div className="space-y-2 px-3.5 py-3 sm:px-5">
                            <div className="flex items-center justify-between gap-2">
                                <p className="flex items-center gap-1.5 text-[12px] font-semibold text-text-primary">
                                    <Radio className="h-3.5 w-3.5 text-accent" />
                                    LIVE (7 dan 30 Hari)
                                </p>
                                {insights.live.best_hour && (
                                    <span className="text-[11px] text-text-muted tabular-nums">
                                        Ramai: {insights.live.best_hour}
                                    </span>
                                )}
                            </div>

                            <div className="grid grid-cols-1 gap-2 text-[12px] tabular-nums min-[360px]:grid-cols-3">
                                <div>
                                    <p className="text-[11px] text-text-muted">
                                        Sesi 7 hr
                                    </p>
                                    <p className="font-semibold text-text-primary">
                                        {fmtNum(insights.live.sessions_7d)}{" "}
                                        <span className="text-[11px] font-normal text-text-muted">
                                            ({fmtNum(insights.live.sessions_30d)}/30h)
                                        </span>
                                    </p>
                                </div>
                                <div>
                                    <p className="text-[11px] text-text-muted">
                                        View 7 hr
                                    </p>
                                    <p className="font-semibold text-text-primary">
                                        {fmtNum(insights.live.total_views_7d)}
                                    </p>
                                </div>
                                <div>
                                    <p className="text-[11px] text-text-muted">
                                        Pesanan LIVE
                                    </p>
                                    <p className="font-semibold text-text-primary">
                                        {fmtNum(insights.live.orders_7d)}
                                        {insights.live.orders_per_1000 !== null
                                            ? ` (${insights.live.orders_per_1000.toLocaleString("id-ID")}/1rb)`
                                            : ""}
                                    </p>
                                </div>
                            </div>

                            {insights.live.latest_session && (
                                <p className="truncate text-[11.5px] text-text-secondary tabular-nums">
                                    Terakhir:{" "}
                                    <strong className="font-medium text-text-primary">
                                        {insights.live.latest_session.host_name}
                                    </strong>{" "}
                                    ({insights.live.latest_session.date_label}) ·{" "}
                                    {fmtNum(insights.live.latest_session.views)} view ·{" "}
                                    {fmtNum(insights.live.latest_session.orders)} order
                                </p>
                            )}

                            <p className="text-[12px] leading-relaxed text-text-secondary">
                                <span className="font-semibold text-navy">
                                    Analisis LIVE:
                                </span>{" "}
                                {insights.live.analysis_note}
                            </p>
                        </div>

                        {/* Kolom 2: Data & Analisis Konten */}
                        <div className="space-y-2 px-3.5 py-3 sm:px-5">
                            <div className="flex items-center justify-between gap-2">
                                <p className="flex items-center gap-1.5 text-[12px] font-semibold text-text-primary">
                                    <Video className="h-3.5 w-3.5 text-navy" />
                                    Analisis Konten (7 dan 30 Hari)
                                </p>
                                {insights.content.best_pillar && (
                                    <span className="truncate text-[11px] text-text-muted">
                                        Pilar kuat: {insights.content.best_pillar}
                                    </span>
                                )}
                            </div>

                            <div className="grid grid-cols-1 gap-2 text-[12px] tabular-nums min-[360px]:grid-cols-3">
                                <div>
                                    <p className="text-[11px] text-text-muted">
                                        Konten 7 hr
                                    </p>
                                    <p className="font-semibold text-text-primary">
                                        {fmtNum(insights.content.posts_7d)}{" "}
                                        <span className="text-[11px] font-normal text-text-muted">
                                            ({fmtNum(insights.content.posts_30d)}/30h)
                                        </span>
                                    </p>
                                </div>
                                <div>
                                    <p className="text-[11px] text-text-muted">
                                        View 7 hr
                                    </p>
                                    <p className="font-semibold text-text-primary">
                                        {fmtNum(insights.content.total_views_7d)}
                                    </p>
                                </div>
                                <div>
                                    <p className="text-[11px] text-text-muted">
                                        ER / Pesanan
                                    </p>
                                    <p className="font-semibold text-text-primary">
                                        {insights.content.engagement_rate_pct.toLocaleString(
                                            "id-ID",
                                        )}
                                        % · {fmtNum(insights.content.orders_7d)}
                                    </p>
                                </div>
                            </div>

                            {insights.content.top_post && (
                                <div className="flex items-center justify-between gap-2 text-[11.5px] text-text-secondary tabular-nums">
                                    <span className="min-w-0 truncate">
                                        Teratas:{" "}
                                        <strong className="font-medium text-text-primary">
                                            {insights.content.top_post.title}
                                        </strong>{" "}
                                        ({fmtNum(insights.content.top_post.views)}{" "}
                                        view · ER{" "}
                                        {insights.content.top_post.er_pct.toLocaleString(
                                            "id-ID",
                                        )}
                                        %)
                                    </span>
                                    {insights.content.top_post.url && (
                                        <a
                                            href={insights.content.top_post.url}
                                            target="_blank"
                                            rel="noreferrer noopener"
                                            className="inline-flex shrink-0 items-center gap-0.5 font-medium text-navy hover:underline"
                                        >
                                            Buka
                                            <ExternalLink className="h-3 w-3" />
                                        </a>
                                    )}
                                </div>
                            )}

                            <p className="text-[12px] leading-relaxed text-text-secondary">
                                <span className="font-semibold text-navy">
                                    Analisis Konten:
                                </span>{" "}
                                {insights.content.analysis_note}
                            </p>
                        </div>
                    </div>
                </div>
            )}
        </div>
    );
}
