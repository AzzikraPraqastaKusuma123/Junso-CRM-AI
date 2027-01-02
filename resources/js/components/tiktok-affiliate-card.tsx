import { Link } from "@inertiajs/react";
import {
    ArrowUpRight,
    BarChart3,
    ChevronDown,
    ChevronUp,
    FileText,
    Gift,
    Handshake,
    MessageSquare,
    Radio,
    RefreshCw,
    RotateCcw,
    Search,
    ShoppingBag,
    Sparkles,
    Store,
    Target,
    Upload,
    Video,
} from "lucide-react";
import { useCallback, useEffect, useState } from "react";
import { openAssistantPanel } from "@/components/assistant-blocks";
import { TikTokAffiliatePlatformHub } from "@/components/tiktok-affiliate-platform-hub";
import type { PlatformTabKey } from "@/components/tiktok-affiliate-platform-hub";
import { TikTokStoreSuite } from "@/components/tiktok-store-suite";
import type { StoreSuiteTabKey } from "@/components/tiktok-store-suite";
import { formatRupiahCompact } from "@/lib/format";

export type TikTokAffiliateDashboardData = {
    connected: boolean;
    shop_name: string | null;
    can_view_financials: boolean;
    sync_status: string;
    last_synced_at: string | null;
    scopes: {
        collaboration_read: boolean;
        collaboration_write: boolean;
        creator_marketplace: boolean;
        messages_write: boolean;
        shop_analytics: boolean;
    };
    kpis: {
        registered_creators: number;
        verified_creators: number;
        detected_creators: number;
        tiktok_listings?: number;
        orders_30d: number;
        units_30d: number;
        orders_all: number;
        units_all: number;
        videos_count: number;
        video_views_total: number;
        tracking_clicks: number;
        gmv_30d: number | null;
        commission_30d: number | null;
        gmv_all: number | null;
    };
    top_creators: Array<{
        handle: string;
        name: string | null;
        profile_url: string;
        videos_count: number;
        lives_count: number;
        views_total: number;
        orders_count: number;
        units_sold: number;
        gmv: number | null;
        registered: boolean;
    }>;
};

type LivePlatformCounts = {
    ok: boolean;
    connected: boolean;
    open_collabs_count: number;
    target_collabs_count: number;
    samples_total: number;
    samples_pending: number;
    inbox_total: number;
    inbox_unread: number;
    fetched_at: string;
};

export function TikTokAffiliateCard({
    data,
    canManage = false,
    showNotShortcut = true,
    showChannelsShortcut = false,
    showAnalyticsShortcut = true,
    defaultExpanded = false,
}: {
    data: TikTokAffiliateDashboardData;
    canManage?: boolean;
    showNotShortcut?: boolean;
    showChannelsShortcut?: boolean;
    showAnalyticsShortcut?: boolean;
    defaultExpanded?: boolean;
}) {
    const [liveCounts, setLiveCounts] = useState<LivePlatformCounts | null>(
        null,
    );
    const [loadingCounts, setLoadingCounts] = useState(false);
    const [panelOpen, setPanelOpen] = useState(defaultExpanded);
    const [panelMode, setPanelMode] = useState<"affiliate" | "suite">(
        "affiliate",
    );
    const [selectedTab, setSelectedTab] = useState<PlatformTabKey>("open");
    const [selectedSuiteTab, setSelectedSuiteTab] =
        useState<StoreSuiteTabKey>("editor");

    const fetchCounts = useCallback(
        async (fresh = false) => {
            if (!data.connected) return;
            setLoadingCounts(true);
            try {
                const res = await fetch(
                    `/affiliates/tiktok-platform/live-counts${fresh ? "?fresh=1" : ""}`,
                    {
                        credentials: "same-origin",
                        headers: { Accept: "application/json" },
                    },
                );
                if (!res.ok) return;
                const json = (await res.json()) as LivePlatformCounts;
                setLiveCounts(json);
            } catch {
                // Abaikan agar Beranda tetap bersih.
            } finally {
                setLoadingCounts(false);
            }
        },
        [data.connected],
    );

    useEffect(() => {
        void fetchCounts(false);
    }, [fetchCounts]);

    const openInlineTab = (tab: PlatformTabKey) => {
        setPanelMode("affiliate");
        setSelectedTab(tab);
        setPanelOpen(true);
    };

    const openSuiteTab = (tab: StoreSuiteTabKey) => {
        setPanelMode("suite");
        setSelectedSuiteTab(tab);
        setPanelOpen(true);
    };

    const controlTiles: Array<{
        key: PlatformTabKey;
        label: string;
        count?: number | null;
        highlight?: string | null;
        icon: typeof Handshake;
    }> = [
        {
            key: "open",
            label: "Open Collab",
            count: liveCounts?.open_collabs_count ?? null,
            icon: Handshake,
        },
        {
            key: "target",
            label: "Target Collab",
            count: liveCounts?.target_collabs_count ?? null,
            icon: Target,
        },
        {
            key: "samples",
            label: "Sampel",
            count: liveCounts?.samples_total ?? null,
            highlight:
                liveCounts && liveCounts.samples_pending > 0
                    ? `${liveCounts.samples_pending}`
                    : null,
            icon: Gift,
        },
        {
            key: "discover",
            label: "Cari Kreator",
            icon: Search,
        },
        {
            key: "inbox",
            label: "Inbox Kreator",
            count: liveCounts?.inbox_total ?? null,
            highlight:
                liveCounts && liveCounts.inbox_unread > 0
                    ? `${liveCounts.inbox_unread}`
                    : null,
            icon: MessageSquare,
        },
        {
            key: "orders",
            label: "Pesanan",
            count: data.kpis.orders_30d,
            icon: ShoppingBag,
        },
    ];

    const suiteTabs: Array<{
        key: StoreSuiteTabKey;
        label: string;
        icon: typeof FileText;
    }> = [
        { key: "cs", label: "Chat Pembeli", icon: MessageSquare },
        { key: "editor", label: "Editor Produk", icon: FileText },
        { key: "analytics", label: "Analisis Toko", icon: BarChart3 },
        { key: "returns", label: "Retur dan QC", icon: RotateCcw },
        { key: "content", label: "Pantauan Konten", icon: Video },
    ];

    return (
        <section className="overflow-hidden rounded-[10px] border border-border-subtle bg-surface">
            {/* Header tenang dan presisi */}
            <div className="flex flex-wrap items-center justify-between gap-3 border-b border-border-subtle px-5 py-3.5 sm:px-6">
                <div className="min-w-0">
                    <h2 className="text-[16px] font-semibold tracking-[-0.015em] text-text-primary">
                        TikTok Shop dan Affiliate
                    </h2>
                </div>

                <div className="flex flex-wrap items-center gap-1.5">
                    <button
                        type="button"
                        onClick={() =>
                            openAssistantPanel({
                                expand: true,
                                prompt: "Bandingkan performa TikTok Shop vs Shopee dan funnel Seller Center beserta diagram",
                            })
                        }
                        className="inline-flex h-8 items-center gap-1.5 rounded-lg border border-border-subtle bg-surface px-2.5 text-xs font-medium text-navy transition-colors hover:bg-surface-muted"
                    >
                        <Sparkles className="h-3.5 w-3.5" />
                        Bedah di Asisten AI
                    </button>
                    {data.connected && (
                        <button
                            type="button"
                            onClick={() => void fetchCounts(true)}
                            disabled={loadingCounts}
                            title="Segarkan angka live dari TikTok Shop"
                            className="inline-flex h-8 items-center gap-1.5 rounded-lg border border-border-subtle bg-surface px-2.5 text-xs font-medium text-text-secondary transition-colors hover:bg-surface-muted hover:text-text-primary disabled:opacity-50"
                        >
                            <RefreshCw
                                className={`h-3.5 w-3.5 ${loadingCounts ? "animate-spin" : ""}`}
                            />
                            <span className="hidden sm:inline">Segarkan</span>
                        </button>
                    )}
                    {!defaultExpanded && (
                        <button
                            type="button"
                            onClick={() => setPanelOpen((v) => !v)}
                            className="inline-flex h-8 items-center gap-1 rounded-lg bg-navy px-3 text-xs font-medium text-white transition-colors hover:bg-navy-hover"
                        >
                            {panelOpen ? "Tutup Panel" : "Buka Panel"}
                            {panelOpen ? (
                                <ChevronUp className="h-3.5 w-3.5" />
                            ) : (
                                <ChevronDown className="h-3.5 w-3.5" />
                            )}
                        </button>
                    )}
                    <Link
                        href="/affiliates?platform=open"
                        className="inline-flex h-8 items-center gap-1 rounded-lg border border-border-subtle bg-surface px-2.5 text-xs font-medium text-text-primary transition-colors hover:bg-surface-muted"
                    >
                        Halaman Penuh
                        <ArrowUpRight className="h-3.5 w-3.5" />
                    </Link>
                </div>
            </div>

            {/* 4 KPI Strip Datar */}
            <div className="grid grid-cols-2 divide-y divide-border-subtle border-b border-border-subtle sm:divide-x lg:grid-cols-4 lg:divide-y-0">
                <div className="px-4 py-3.5 sm:px-5">
                    <p className="text-[12px] font-medium text-text-muted">
                        Kreator Affiliate
                    </p>
                    <p className="mt-1 text-[20px] font-semibold tracking-tight text-text-primary tabular-nums">
                        {data.kpis.registered_creators.toLocaleString("id-ID")}
                    </p>
                    <p className="mt-0.5 text-[11.5px] text-text-muted tabular-nums">
                        {data.kpis.verified_creators} terverifikasi ·{" "}
                        {data.kpis.detected_creators} terdeteksi
                    </p>
                </div>

                <div className="px-4 py-3.5 sm:px-5">
                    <p className="text-[12px] font-medium text-text-muted">
                        Order Affiliate (30 Hari)
                    </p>
                    <p className="mt-1 text-[20px] font-semibold tracking-tight text-text-primary tabular-nums">
                        {data.kpis.orders_30d.toLocaleString("id-ID")}
                    </p>
                    <p className="mt-0.5 text-[11.5px] text-text-muted tabular-nums">
                        {data.kpis.units_30d.toLocaleString("id-ID")} pcs ·{" "}
                        {(data.kpis.tiktok_listings ?? 0).toLocaleString(
                            "id-ID",
                        )}{" "}
                        listing
                    </p>
                </div>

                <div className="px-4 py-3.5 sm:px-5">
                    <p className="text-[12px] font-medium text-text-muted">
                        Video Affiliate
                    </p>
                    <p className="mt-1 text-[20px] font-semibold tracking-tight text-text-primary tabular-nums">
                        {data.kpis.videos_count.toLocaleString("id-ID")}
                    </p>
                    <p className="mt-0.5 text-[11.5px] text-text-muted tabular-nums">
                        {data.kpis.video_views_total.toLocaleString("id-ID")}{" "}
                        tayangan
                    </p>
                </div>

                {data.can_view_financials ? (
                    <div className="px-4 py-3.5 sm:px-5">
                        <p className="text-[12px] font-medium text-text-muted">
                            GMV Affiliate (30 Hari)
                        </p>
                        <p className="mt-1 text-[20px] font-semibold tracking-tight text-text-primary tabular-nums">
                            {formatRupiahCompact(data.kpis.gmv_30d ?? 0)}
                        </p>
                        <p className="mt-0.5 text-[11.5px] text-text-muted tabular-nums">
                            Komisi{" "}
                            {formatRupiahCompact(data.kpis.commission_30d ?? 0)}{" "}
                            · {data.kpis.tracking_clicks} klik
                        </p>
                    </div>
                ) : (
                    <div className="px-4 py-3.5 sm:px-5">
                        <p className="text-[12px] font-medium text-text-muted">
                            Klik Link Pelacak
                        </p>
                        <p className="mt-1 text-[20px] font-semibold tracking-tight text-text-primary tabular-nums">
                            {data.kpis.tracking_clicks.toLocaleString("id-ID")}
                        </p>
                        <p className="mt-0.5 text-[11.5px] text-text-muted tabular-nums">
                            Total {data.kpis.units_all.toLocaleString("id-ID")}{" "}
                            pcs terjual
                        </p>
                    </div>
                )}
            </div>

            {/* Baris Navigasi Modul TikTok (Ringkas, tanpa 9 kotak ikon ramai) */}
            <div className="flex flex-wrap items-center justify-between gap-2 border-b border-border-subtle bg-surface-muted/35 px-4 py-2 sm:px-5">
                <div className="no-scrollbar flex items-center gap-1 overflow-x-auto">
                    {controlTiles.map((tile) => {
                        const Icon = tile.icon;
                        const active =
                            panelOpen &&
                            panelMode === "affiliate" &&
                            selectedTab === tile.key;
                        return (
                            <button
                                key={tile.key}
                                type="button"
                                onClick={() => openInlineTab(tile.key)}
                                className={`inline-flex h-8 shrink-0 items-center gap-1.5 rounded-lg px-2.5 text-xs font-medium transition-colors ${
                                    active
                                        ? "bg-navy text-white"
                                        : "text-text-secondary hover:bg-surface hover:text-text-primary"
                                }`}
                            >
                                <Icon className="h-3.5 w-3.5" />
                                <span>{tile.label}</span>
                                {tile.highlight ? (
                                    <span
                                        className={`rounded px-1.5 py-px text-[10px] font-semibold tabular-nums ${
                                            active
                                                ? "bg-white/20 text-white"
                                                : "bg-amber-100 text-amber-800"
                                        }`}
                                    >
                                        {tile.highlight}
                                    </span>
                                ) : tile.count !== null &&
                                  tile.count !== undefined ? (
                                    <span
                                        className={`text-[10.5px] tabular-nums ${
                                            active
                                                ? "text-white/75"
                                                : "text-text-muted"
                                        }`}
                                    >
                                        {tile.count}
                                    </span>
                                ) : null}
                            </button>
                        );
                    })}

                    <span className="mx-1 h-4 w-px shrink-0 bg-border-subtle" />

                    {suiteTabs.map((item) => {
                        const Icon = item.icon;
                        const active =
                            panelOpen &&
                            panelMode === "suite" &&
                            selectedSuiteTab === item.key;
                        return (
                            <button
                                key={item.key}
                                type="button"
                                onClick={() => openSuiteTab(item.key)}
                                className={`inline-flex h-8 shrink-0 items-center gap-1.5 rounded-lg px-2.5 text-xs font-medium transition-colors ${
                                    active
                                        ? "bg-navy text-white"
                                        : "text-text-secondary hover:bg-surface hover:text-text-primary"
                                }`}
                            >
                                <Icon className="h-3.5 w-3.5" />
                                <span>{item.label}</span>
                            </button>
                        );
                    })}
                </div>

                <div className="hidden items-center gap-2 xl:flex">
                    <Link
                        href="/inventory?tab=toko"
                        className="inline-flex items-center gap-1 text-[11.5px] font-medium text-text-muted hover:text-navy"
                    >
                        <Store className="h-3.5 w-3.5" />
                        Stok dan Harga
                    </Link>
                    {showAnalyticsShortcut && (
                        <Link
                            href="/sales-analytics"
                            className="inline-flex items-center gap-1 text-[11.5px] font-medium text-text-muted hover:text-navy"
                        >
                            <Radio className="h-3.5 w-3.5" />
                            Analitik
                        </Link>
                    )}
                    {showNotShortcut && (
                        <Link
                            href="/tasks?mode=upload"
                            className="inline-flex items-center gap-1 text-[11.5px] font-medium text-text-muted hover:text-navy"
                        >
                            <Upload className="h-3.5 w-3.5" />
                            Upload
                        </Link>
                    )}
                    {showChannelsShortcut && (
                        <Link
                            href="/channels"
                            className="inline-flex items-center gap-1 text-[11.5px] font-medium text-text-muted hover:text-navy"
                        >
                            Token
                        </Link>
                    )}
                </div>
            </div>

            {data.top_creators.length > 0 && !panelOpen && (
                <div className="px-5 py-3.5">
                    <div className="mb-2 flex items-center justify-between">
                        <p className="text-xs font-medium text-text-muted">
                            Top Kreator Terdeteksi
                        </p>
                        <Link
                            href="/affiliates"
                            className="text-xs font-medium text-navy hover:underline"
                        >
                            Lihat semua
                        </Link>
                    </div>
                    <div className="grid grid-cols-1 gap-2 sm:grid-cols-2 lg:grid-cols-4">
                        {data.top_creators.slice(0, 4).map((creator) => (
                            <div
                                key={creator.handle}
                                className="flex items-center justify-between gap-2 rounded-lg border border-border-subtle px-3 py-2"
                            >
                                <div className="min-w-0">
                                    <a
                                        href={creator.profile_url}
                                        target="_blank"
                                        rel="noreferrer"
                                        className="block truncate text-xs font-semibold text-text-primary hover:text-navy hover:underline"
                                    >
                                        {creator.handle}
                                    </a>
                                    <p className="text-[11px] text-text-muted tabular-nums">
                                        {creator.videos_count} video ·{" "}
                                        {creator.views_total.toLocaleString(
                                            "id-ID",
                                        )}{" "}
                                        tayang
                                    </p>
                                </div>
                                <div className="shrink-0 text-right tabular-nums">
                                    <p className="text-xs font-semibold text-text-primary">
                                        {data.can_view_financials &&
                                        creator.gmv !== null &&
                                        creator.gmv > 0
                                            ? formatRupiahCompact(creator.gmv)
                                            : `${creator.units_sold} pcs`}
                                    </p>
                                    <p className="text-[10.5px] text-text-muted">
                                        {creator.orders_count} order
                                    </p>
                                </div>
                            </div>
                        ))}
                    </div>
                </div>
            )}

            {/* Pusat Kendali Interaktif (5 Tab Affiliate atau 4 Tab Toko dan AI) Langsung di Dalam Beranda */}
            {panelOpen && panelMode === "affiliate" && (
                <TikTokAffiliatePlatformHub
                    embedded
                    syncUrl={false}
                    forcedTab={selectedTab}
                    canManage={canManage}
                    canViewFinancials={data.can_view_financials}
                    tiktokConnected={data.connected}
                    shopName={data.shop_name}
                    onCreatorImported={() => void fetchCounts(true)}
                />
            )}
            {panelOpen && panelMode === "suite" && (
                <TikTokStoreSuite
                    canManage={canManage}
                    canViewFinancials={data.can_view_financials}
                    tiktokConnected={data.connected}
                    forcedTab={selectedSuiteTab}
                    onOpenCreatorInbox={() => {
                        setPanelMode("affiliate");
                        setSelectedTab("inbox");
                    }}
                />
            )}
        </section>
    );
}
