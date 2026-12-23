import { Link } from "@inertiajs/react";
import {
    ArrowUpRight,
    BarChart3,
    CheckCircle2,
    ChevronDown,
    ChevronUp,
    FileText,
    Gift,
    Handshake,
    MessageSquare,
    MousePointerClick,
    PlayCircle,
    Radio,
    RefreshCw,
    RotateCcw,
    Search,
    ShoppingBag,
    Store,
    Target,
    Upload,
    Users,
    Video,
    Wallet,
} from "lucide-react";
import { useCallback, useEffect, useState } from "react";
import { TikTokAffiliatePlatformHub } from "@/components/tiktok-affiliate-platform-hub";
import type { PlatformTabKey } from "@/components/tiktok-affiliate-platform-hub";
import { TikTokStoreSuite } from "@/components/tiktok-store-suite";
import type { StoreSuiteTabKey } from "@/components/tiktok-store-suite";
import { formatDateTime, formatRupiahCompact } from "@/lib/format";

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
}: {
    data: TikTokAffiliateDashboardData;
    canManage?: boolean;
    showNotShortcut?: boolean;
    showChannelsShortcut?: boolean;
}) {
    const [liveCounts, setLiveCounts] = useState<LivePlatformCounts | null>(
        null,
    );
    const [loadingCounts, setLoadingCounts] = useState(false);
    const [panelOpen, setPanelOpen] = useState(false);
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
                    { headers: { Accept: "application/json" } },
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
        if (panelOpen && panelMode === "affiliate" && selectedTab === tab) {
            setPanelOpen(false);
            return;
        }
        setPanelMode("affiliate");
        setSelectedTab(tab);
        setPanelOpen(true);
    };

    const openSuiteTab = (tab: StoreSuiteTabKey) => {
        if (panelOpen && panelMode === "suite" && selectedSuiteTab === tab) {
            setPanelOpen(false);
            return;
        }
        setPanelMode("suite");
        setSelectedSuiteTab(tab);
        setPanelOpen(true);
    };

    const scopeItems = [
        {
            label: "Kolaborasi",
            ok:
                data.scopes.collaboration_read &&
                data.scopes.collaboration_write,
        },
        {
            label: "Creator Marketplace",
            ok: data.scopes.creator_marketplace,
        },
        {
            label: "Inbox Chat",
            ok: data.scopes.messages_write,
        },
        {
            label: "Analitik Video",
            ok: data.scopes.shop_analytics,
        },
    ];

    const grantedCount = scopeItems.filter((s) => s.ok).length;

    const controlTiles: Array<{
        key: PlatformTabKey;
        label: string;
        sub: string;
        metric: string | null;
        highlight?: string | null;
        icon: typeof Handshake;
    }> = [
        {
            key: "open",
            label: "Open Collab",
            sub: "Atur komisi produk",
            metric: liveCounts
                ? `${liveCounts.open_collabs_count} produk`
                : null,
            icon: Handshake,
        },
        {
            key: "target",
            label: "Target Collab",
            sub: "Undang kreator pilihan",
            metric: liveCounts
                ? `${liveCounts.target_collabs_count} kampanye`
                : null,
            icon: Target,
        },
        {
            key: "samples",
            label: "Pengajuan Sampel",
            sub: "Setujui atau tolak",
            metric: liveCounts
                ? `${liveCounts.samples_total} pengajuan`
                : null,
            highlight:
                liveCounts && liveCounts.samples_pending > 0
                    ? `${liveCounts.samples_pending} menunggu`
                    : null,
            icon: Gift,
        },
        {
            key: "discover",
            label: "Cari Kreator",
            sub: "Creator Marketplace",
            metric: "Live Search",
            icon: Search,
        },
        {
            key: "inbox",
            label: "Inbox Kreator",
            sub: "Balas chat affiliate",
            metric: liveCounts ? `${liveCounts.inbox_total} chat` : null,
            highlight:
                liveCounts && liveCounts.inbox_unread > 0
                    ? `${liveCounts.inbox_unread} baru`
                    : null,
            icon: MessageSquare,
        },
    ];

    return (
        <section className="overflow-hidden rounded-2xl border border-border-subtle bg-surface shadow-xs">
            {/* Header Executive */}
            <div className="flex flex-wrap items-center justify-between gap-3 border-b border-border-subtle px-5 py-4">
                <div className="flex min-w-0 items-center gap-3">
                    <span className="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-navy text-white shadow-xs">
                        <Handshake className="h-5 w-5" />
                    </span>
                    <div className="min-w-0">
                        <div className="flex flex-wrap items-center gap-2">
                            <h2 className="text-[15px] font-semibold tracking-tight text-text-primary">
                                Pusat TikTok Shop dan Affiliate
                            </h2>
                            <span
                                className={`inline-flex items-center gap-1.5 rounded-full border px-2.5 py-0.5 text-[11px] font-medium ${
                                    data.connected
                                        ? "border-emerald-200 bg-emerald-50 text-emerald-700"
                                        : "border-amber-200 bg-amber-50 text-amber-800"
                                }`}
                            >
                                <span
                                    className={`h-1.5 w-1.5 rounded-full ${
                                        data.connected
                                            ? "bg-emerald-500"
                                            : "bg-amber-500"
                                    }`}
                                />
                                {data.connected
                                    ? `Terhubung · ${data.shop_name ?? "JUNSO STORE"}`
                                    : "Belum Terhubung"}
                            </span>
                            {data.connected && (
                                <span className="hidden rounded-full border border-indigo-200 bg-indigo-50 px-2 py-0.5 text-[11px] font-medium text-navy sm:inline-flex">
                                    {grantedCount}/4 Izin API Aktif
                                </span>
                            )}
                        </div>
                        <p className="mt-0.5 text-xs text-text-muted">
                            Kelola langsung Open Collab, Target Collab,
                            Pengajuan Sampel, Pencarian Kreator, dan Inbox DM
                            TikTok dari Beranda.
                            {data.last_synced_at
                                ? ` Sinkron terakhir ${formatDateTime(data.last_synced_at)}.`
                                : ""}
                        </p>
                    </div>
                </div>

                <div className="flex flex-wrap items-center gap-2">
                    {data.connected && (
                        <button
                            type="button"
                            onClick={() => void fetchCounts(true)}
                            disabled={loadingCounts}
                            title="Segarkan angka live dari TikTok Shop"
                            className="inline-flex h-9 items-center gap-1.5 rounded-xl border border-border-subtle bg-surface px-3 text-xs font-medium text-text-primary transition-colors hover:bg-surface-muted disabled:opacity-50"
                        >
                            <RefreshCw
                                className={`h-3.5 w-3.5 ${loadingCounts ? "animate-spin" : ""}`}
                            />
                            <span className="hidden sm:inline">Segarkan</span>
                        </button>
                    )}
                    <button
                        type="button"
                        onClick={() => setPanelOpen((v) => !v)}
                        className="inline-flex h-9 items-center gap-1.5 rounded-xl bg-navy px-3.5 text-xs font-semibold text-white shadow-xs transition-colors hover:bg-navy-hover"
                    >
                        {panelOpen
                            ? "Tutup Panel TikTok"
                            : "Buka Kontrol TikTok"}
                        {panelOpen ? (
                            <ChevronUp className="h-3.5 w-3.5" />
                        ) : (
                            <ChevronDown className="h-3.5 w-3.5" />
                        )}
                    </button>
                    <Link
                        href="/affiliates?platform=open"
                        className="inline-flex h-9 items-center gap-1 rounded-xl border border-border-subtle bg-surface px-3 text-xs font-semibold text-navy transition-colors hover:bg-indigo-50"
                    >
                        Halaman Penuh
                        <ArrowUpRight className="h-3.5 w-3.5" />
                    </Link>
                </div>
            </div>

            <div className="space-y-4 p-5">
                {/* 4 KPI Ringkas */}
                <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
                    <div className="rounded-xl border border-border-subtle/80 bg-surface-muted/40 p-3.5">
                        <div className="flex items-center justify-between gap-2">
                            <p className="text-[11px] font-medium text-text-muted">
                                Kreator Affiliate
                            </p>
                            <Users className="h-4 w-4 text-navy/70" />
                        </div>
                        <p className="mt-1.5 text-2xl font-bold tracking-tight text-text-primary tabular-nums">
                            {data.kpis.registered_creators.toLocaleString(
                                "id-ID",
                            )}
                        </p>
                        <p className="mt-1 text-[11px] text-text-muted tabular-nums">
                            {data.kpis.verified_creators} terverifikasi ·{" "}
                            {data.kpis.detected_creators} terdeteksi
                        </p>
                    </div>

                    <div className="rounded-xl border border-border-subtle/80 bg-surface-muted/40 p-3.5">
                        <div className="flex items-center justify-between gap-2">
                            <p className="text-[11px] font-medium text-text-muted">
                                Order Affiliate (30 Hari)
                            </p>
                            <ShoppingBag className="h-4 w-4 text-navy/70" />
                        </div>
                        <p className="mt-1.5 text-2xl font-bold tracking-tight text-text-primary tabular-nums">
                            {data.kpis.orders_30d.toLocaleString("id-ID")}
                        </p>
                        <p className="mt-1 text-[11px] text-text-muted tabular-nums">
                            {data.kpis.units_30d.toLocaleString("id-ID")} pcs ·{" "}
                            {(data.kpis.tiktok_listings ?? 0).toLocaleString(
                                "id-ID",
                            )}{" "}
                            listing TikTok
                        </p>
                    </div>

                    <div className="rounded-xl border border-border-subtle/80 bg-surface-muted/40 p-3.5">
                        <div className="flex items-center justify-between gap-2">
                            <p className="text-[11px] font-medium text-text-muted">
                                Konten Video Affiliate
                            </p>
                            <PlayCircle className="h-4 w-4 text-navy/70" />
                        </div>
                        <p className="mt-1.5 text-2xl font-bold tracking-tight text-text-primary tabular-nums">
                            {data.kpis.videos_count.toLocaleString("id-ID")}
                        </p>
                        <p className="mt-1 text-[11px] text-text-muted tabular-nums">
                            {data.kpis.video_views_total.toLocaleString(
                                "id-ID",
                            )}{" "}
                            total tayang
                        </p>
                    </div>

                    {data.can_view_financials ? (
                        <div className="rounded-xl border border-indigo-200/80 bg-indigo-50/40 p-3.5">
                            <div className="flex items-center justify-between gap-2">
                                <p className="text-[11px] font-medium text-navy">
                                    GMV Affiliate (30 Hari)
                                </p>
                                <Wallet className="h-4 w-4 text-navy" />
                            </div>
                            <p className="mt-1.5 text-2xl font-bold tracking-tight text-navy tabular-nums">
                                {formatRupiahCompact(data.kpis.gmv_30d ?? 0)}
                            </p>
                            <p className="mt-1 text-[11px] text-text-muted tabular-nums">
                                Komisi{" "}
                                {formatRupiahCompact(
                                    data.kpis.commission_30d ?? 0,
                                )}{" "}
                                · {data.kpis.tracking_clicks} klik link
                            </p>
                        </div>
                    ) : (
                        <div className="rounded-xl border border-border-subtle/80 bg-surface-muted/40 p-3.5">
                            <div className="flex items-center justify-between gap-2">
                                <p className="text-[11px] font-medium text-text-muted">
                                    Klik Link Pelacak
                                </p>
                                <MousePointerClick className="h-4 w-4 text-navy/70" />
                            </div>
                            <p className="mt-1.5 text-2xl font-bold tracking-tight text-text-primary tabular-nums">
                                {data.kpis.tracking_clicks.toLocaleString(
                                    "id-ID",
                                )}
                            </p>
                            <p className="mt-1 text-[11px] text-text-muted tabular-nums">
                                Total unit terjual{" "}
                                {data.kpis.units_all.toLocaleString("id-ID")}{" "}
                                pcs
                            </p>
                        </div>
                    )}
                </div>

                {/* 5 Kartu Kontrol Interaktif Langsung + Top Kreator */}
                <div className="grid grid-cols-1 gap-4 lg:grid-cols-12">
                    <div className="space-y-2.5 lg:col-span-7">
                        <div className="flex flex-wrap items-center justify-between gap-2">
                            <p className="text-xs font-semibold text-text-primary">
                                Klik untuk Kelola Langsung di Beranda
                            </p>
                            <div className="flex flex-wrap items-center gap-1.5">
                                {scopeItems.map((scope) => (
                                    <span
                                        key={scope.label}
                                        className={`inline-flex items-center gap-1 rounded-md px-2 py-0.5 text-[10px] font-medium ${
                                            scope.ok
                                                ? "bg-emerald-50 text-emerald-700"
                                                : "bg-slate-100 text-slate-500"
                                        }`}
                                    >
                                        <CheckCircle2 className="h-3 w-3" />
                                        {scope.label}
                                    </span>
                                ))}
                            </div>
                        </div>

                        <div className="grid grid-cols-2 gap-2 sm:grid-cols-5">
                            {controlTiles.map((tile) => {
                                const Icon = tile.icon;
                                const isActive =
                                    panelOpen &&
                                    panelMode === "affiliate" &&
                                    selectedTab === tile.key;
                                return (
                                    <button
                                        key={tile.key}
                                        type="button"
                                        onClick={() => openInlineTab(tile.key)}
                                        className={`group flex flex-col justify-between rounded-xl border p-3 text-left transition-all ${
                                            isActive
                                                ? "border-navy bg-indigo-50/70 ring-1 ring-navy/25"
                                                : "border-border-subtle bg-surface hover:border-navy/40 hover:bg-indigo-50/30"
                                        }`}
                                    >
                                        <div className="flex items-start justify-between gap-1">
                                            <span
                                                className={`inline-flex h-8 w-8 items-center justify-center rounded-lg transition-colors ${
                                                    isActive
                                                        ? "bg-navy text-white"
                                                        : "bg-surface-muted text-navy group-hover:bg-navy group-hover:text-white"
                                                }`}
                                            >
                                                <Icon className="h-4 w-4" />
                                            </span>
                                            {tile.highlight && (
                                                <span className="rounded-full bg-amber-100 px-1.5 py-0.5 text-[9px] font-bold text-amber-900">
                                                    {tile.highlight}
                                                </span>
                                            )}
                                        </div>
                                        <div className="mt-2.5">
                                            <p className="text-xs font-semibold text-text-primary">
                                                {tile.label}
                                            </p>
                                            <p className="mt-0.5 text-[10px] font-semibold text-navy tabular-nums">
                                                {tile.metric ?? tile.sub}
                                            </p>
                                        </div>
                                    </button>
                                );
                            })}
                        </div>

                        {/* 4 Modul Lanjutan Toko, Produk, Analitik AI, Retur QC, dan Konten Kreator */}
                        <div className="grid grid-cols-2 gap-2 sm:grid-cols-4">
                            {(
                                [
                                    {
                                        key: "editor",
                                        label: "Editor Produk + AI",
                                        sub: "Judul dan deskripsi",
                                        icon: FileText,
                                    },
                                    {
                                        key: "analytics",
                                        label: "Analisis Toko + AI",
                                        sub: "Trafik dan bestselling",
                                        icon: BarChart3,
                                    },
                                    {
                                        key: "returns",
                                        label: "Retur dan Refund",
                                        sub: "Sinkron ke QC",
                                        icon: RotateCcw,
                                    },
                                    {
                                        key: "content",
                                        label: "Pantauan Konten",
                                        sub: "Sampel belum tayang",
                                        icon: Video,
                                    },
                                ] as const
                            ).map((item) => {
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
                                        className={`flex items-center gap-2.5 rounded-xl border px-3 py-2.5 text-left transition-all ${
                                            active
                                                ? "border-navy bg-indigo-50/70 ring-1 ring-navy/25"
                                                : "border-border-subtle bg-surface-muted/35 hover:border-navy/40 hover:bg-surface"
                                        }`}
                                    >
                                        <span
                                            className={`inline-flex h-7 w-7 shrink-0 items-center justify-center rounded-lg ${
                                                active
                                                    ? "bg-navy text-white"
                                                    : "bg-surface text-navy ring-1 ring-border-subtle"
                                            }`}
                                        >
                                            <Icon className="h-3.5 w-3.5" />
                                        </span>
                                        <div className="min-w-0">
                                            <p className="truncate text-[11px] font-semibold text-text-primary">
                                                {item.label}
                                            </p>
                                            <p className="truncate text-[10px] text-text-muted">
                                                {item.sub}
                                            </p>
                                        </div>
                                    </button>
                                );
                            })}
                        </div>

                        {/* Pintasan Ekosistem TikTok Lengkap */}
                        <div className="flex flex-wrap items-center gap-1.5 pt-0.5">
                            <Link
                                href="/inventory?tab=toko"
                                className="inline-flex items-center gap-1.5 rounded-lg border border-border-subtle bg-surface-muted/40 px-2.5 py-1.5 text-[11px] font-medium text-text-primary transition-colors hover:border-navy/40 hover:bg-surface"
                            >
                                <Store className="h-3.5 w-3.5 text-navy" />
                                Stok, Harga dan Promo TikTok
                            </Link>
                            <Link
                                href="/sales-analytics"
                                className="inline-flex items-center gap-1.5 rounded-lg border border-border-subtle bg-surface-muted/40 px-2.5 py-1.5 text-[11px] font-medium text-text-primary transition-colors hover:border-navy/40 hover:bg-surface"
                            >
                                <Radio className="h-3.5 w-3.5 text-navy" />
                                Analitik LIVE dan Video TikTok
                            </Link>
                            {showNotShortcut && (
                                <Link
                                    href="/tasks"
                                    className="inline-flex items-center gap-1.5 rounded-lg border border-border-subtle bg-surface-muted/40 px-2.5 py-1.5 text-[11px] font-medium text-text-primary transition-colors hover:border-navy/40 hover:bg-surface"
                                >
                                    <Upload className="h-3.5 w-3.5 text-navy" />
                                    Jadwal dan Upload Konten TikTok
                                </Link>
                            )}
                            {showChannelsShortcut && (
                                <Link
                                    href="/channels"
                                    className="inline-flex items-center gap-1.5 rounded-lg border border-border-subtle bg-surface-muted/40 px-2.5 py-1.5 text-[11px] font-medium text-text-primary transition-colors hover:border-navy/40 hover:bg-surface"
                                >
                                    <RefreshCw className="h-3.5 w-3.5 text-navy" />
                                    Koneksi dan Token TikTok Shop
                                </Link>
                            )}
                        </div>
                    </div>

                    <div className="rounded-xl border border-border-subtle/80 bg-surface-muted/30 p-3.5 lg:col-span-5">
                        <div className="mb-2.5 flex items-center justify-between">
                            <p className="text-xs font-semibold text-text-primary">
                                Top Kreator Terdeteksi
                            </p>
                            <Link
                                href="/affiliates"
                                className="text-[11px] font-medium text-navy hover:underline"
                            >
                                Lihat semua
                            </Link>
                        </div>

                        {data.top_creators.length === 0 ? (
                            <p className="py-4 text-center text-xs text-text-muted">
                                Belum ada kreator terdeteksi. Klik kartu Cari
                                Kreator di samping untuk mulai mencari
                                affiliate.
                            </p>
                        ) : (
                            <div className="space-y-2">
                                {data.top_creators.map((creator) => (
                                    <div
                                        key={creator.handle}
                                        className="flex items-center justify-between gap-2 rounded-lg border border-border-subtle/70 bg-surface px-3 py-2"
                                    >
                                        <div className="min-w-0">
                                            <div className="flex items-center gap-1.5">
                                                <a
                                                    href={creator.profile_url}
                                                    target="_blank"
                                                    rel="noreferrer"
                                                    className="truncate text-xs font-semibold text-text-primary hover:text-navy hover:underline"
                                                >
                                                    {creator.handle}
                                                </a>
                                                {creator.registered && (
                                                    <span className="rounded bg-emerald-50 px-1.5 py-0.5 text-[10px] font-medium text-emerald-700">
                                                        CRM
                                                    </span>
                                                )}
                                            </div>
                                            <p className="text-[11px] text-text-muted tabular-nums">
                                                {creator.videos_count} video
                                                {creator.lives_count > 0
                                                    ? ` · ${creator.lives_count} LIVE`
                                                    : ""}{" "}
                                                ·{" "}
                                                {creator.views_total.toLocaleString(
                                                    "id-ID",
                                                )}{" "}
                                                tayang
                                            </p>
                                        </div>
                                        <div className="shrink-0 text-right tabular-nums">
                                            {data.can_view_financials &&
                                            creator.gmv !== null &&
                                            creator.gmv > 0 ? (
                                                <p className="text-xs font-semibold text-navy">
                                                    {formatRupiahCompact(
                                                        creator.gmv,
                                                    )}
                                                </p>
                                            ) : (
                                                <p className="text-xs font-semibold text-text-primary">
                                                    {creator.units_sold} pcs
                                                </p>
                                            )}
                                            <p className="text-[10px] text-text-muted">
                                                {creator.orders_count} order
                                            </p>
                                        </div>
                                    </div>
                                ))}
                            </div>
                        )}
                    </div>
                </div>
            </div>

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
