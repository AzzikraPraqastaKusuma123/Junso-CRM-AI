import {
    ExternalLink,
    Film,
    Link2,
    Loader2,
    MessageSquare,
    Package,
    RefreshCw,
    Search,
    ShoppingBag,
    Target,
    X,
} from "lucide-react";
import { useEffect, useState } from "react";
import { formatDateTime, formatRupiahCompact } from "@/lib/format";

export type OpenSampleRule = {
    product_id: string;
    status: string;
    sample_quota: number;
    is_sample_time_unlimited: boolean;
    start_time: string | null;
    end_time: string | null;
    min_follower_count: number;
    min_avg_video_views: number;
    predicted_fulfillment_rank: string;
    refundable_enabled: boolean;
    refundable_min_sales: number;
};

export type OpenCreatorContentItem = {
    creator_open_id: string;
    username: string;
    nickname: string | null;
    avatar_url: string | null;
    followers: number;
    video_count: number;
    live_count: number;
    promotion_status: string;
    promotion_end_time: string | null;
};

export type TargetCollabDetail = {
    id: string;
    name: string;
    status: string;
    start_time: string | null;
    end_time: string | null;
    message: string;
    has_free_sample: boolean;
    is_sample_approval_exempt: boolean;
    creator_invited_count: number;
    content_creator_count: number;
    products: Array<{
        product_id: string;
        title: string;
        sku?: string | null;
        image_url?: string | null;
        commission_rate_bps: number;
        commission_percent: number;
    }>;
    creators: Array<{
        creator_open_id: string;
        username: string;
        nickname: string | null;
        avatar_url: string | null;
        collaboration_status: string;
        product_effective_status: string;
        showcase_product_count: number;
        content_product_count: number;
        region: string;
    }>;
};

export type SampleFulfillmentItem = {
    content_id: string;
    format: string;
    title: string;
    url: string | null;
    views: number;
    likes: number;
    comments: number;
    orders: number;
    status: string;
    published_at: string | null;
};

export type CreatorPerformanceProfile = {
    creator_user_id: string;
    creator_open_id: string;
    username: string;
    nickname: string | null;
    avatar_url: string | null;
    profile_url: string | null;
    creator_level: number | null;
    followers: number;
    avg_video_views: number;
    avg_live_views: number;
    gmv: number | null;
    gpm: number | null;
    units_sold_range: string;
    engagement_rate_pct: number;
    sample_fulfillment_rate_pct: number;
    brand_collab_count: number;
    categories: string[];
    top_genders: Array<Record<string, unknown>>;
    top_ages: Array<Record<string, unknown>>;
    bio: string | null;
};

export type AffiliateOrderItem = {
    id: number;
    external_order_id: string;
    creator_username: string;
    creator_profile_url: string | null;
    product_name: string;
    seller_sku: string | null;
    content_type: string;
    collaboration_type: string | null;
    order_status: string;
    is_cancelled: boolean;
    quantity: number;
    commission_percent: number;
    gross_amount: number | null;
    estimated_commission: number | null;
    actual_commission: number | null;
    ordered_at: string | null;
};

export type AffiliateOrdersSummary = {
    total_orders: number;
    total_units: number;
    gmv: number | null;
    commission: number | null;
};

function PanelFrame({
    title,
    subtitle,
    onClose,
    children,
}: {
    title: string;
    subtitle?: string;
    onClose: () => void;
    children: React.ReactNode;
}) {
    return (
        <div className="rounded-[10px] border border-border-subtle bg-surface">
            <div className="flex items-start justify-between gap-3 border-b border-border-subtle bg-surface-muted/50 px-4 py-3 sm:px-5">
                <div className="min-w-0">
                    <h4 className="truncate text-[14px] font-semibold text-text-primary">
                        {title}
                    </h4>
                    {subtitle && (
                        <p className="mt-0.5 truncate text-[12px] text-text-muted">
                            {subtitle}
                        </p>
                    )}
                </div>
                <button
                    type="button"
                    onClick={onClose}
                    aria-label="Tutup panel"
                    className="rounded-lg p-1 text-text-muted transition-colors hover:bg-surface hover:text-text-primary"
                >
                    <X className="h-4 w-4" />
                </button>
            </div>
            <div className="p-4">{children}</div>
        </div>
    );
}

/**
 * Panel Aturan Sampel Open Collaboration (Free Sample dan Refundable Sample).
 */
export function OpenSampleRulePanel({
    productId,
    productTitle,
    rule,
    loading,
    saving,
    error,
    canManage,
    onSave,
    onClose,
}: {
    productId: string;
    productTitle: string;
    rule: OpenSampleRule | null;
    loading: boolean;
    saving: boolean;
    error: string | null;
    canManage: boolean;
    onSave: (payload: {
        product_id: string;
        sample_quota: number;
        is_sample_time_unlimited: boolean;
        min_follower_count: number;
        min_avg_video_views: number;
        predicted_fulfillment_rank: string;
        refundable_enabled: boolean;
        refundable_min_sales: number;
    }) => void;
    onClose: () => void;
}) {
    const [quota, setQuota] = useState("10");
    const [unlimited, setUnlimited] = useState(true);
    const [minFollowers, setMinFollowers] = useState("0");
    const [minViews, setMinViews] = useState("0");
    const [rank, setRank] = useState("UNKNOWN");
    const [refundable, setRefundable] = useState(false);
    const [refundableMinSales, setRefundableMinSales] = useState("3");

    useEffect(() => {
        if (rule) {
            setQuota(String(rule.sample_quota ?? 0));
            setUnlimited(Boolean(rule.is_sample_time_unlimited));
            setMinFollowers(String(rule.min_follower_count ?? 0));
            setMinViews(String(rule.min_avg_video_views ?? 0));
            setRank(rule.predicted_fulfillment_rank || "UNKNOWN");
            setRefundable(Boolean(rule.refundable_enabled));
            setRefundableMinSales(
                String(
                    rule.refundable_min_sales > 0
                        ? rule.refundable_min_sales
                        : 3,
                ),
            );
        }
    }, [rule]);

    return (
        <PanelFrame
            title={`Aturan Sampel Open Collaboration · ${productTitle}`}
            subtitle={`Product ID ${productId}${rule ? ` · Status ${rule.status}` : ""}`}
            onClose={onClose}
        >
            {loading ? (
                <div className="flex items-center justify-center gap-2 py-6 text-xs text-text-muted">
                    <Loader2 className="h-4 w-4 animate-spin text-navy" />
                    Memuat aturan sampel dari TikTok Shop...
                </div>
            ) : error ? (
                <div className="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2.5 text-xs text-amber-900">
                    {error}
                </div>
            ) : (
                <form
                    onSubmit={(e) => {
                        e.preventDefault();
                        onSave({
                            product_id: productId,
                            sample_quota: Math.max(0, Number(quota) || 0),
                            is_sample_time_unlimited: unlimited,
                            min_follower_count: Math.max(
                                0,
                                Number(minFollowers) || 0,
                            ),
                            min_avg_video_views: Math.max(
                                0,
                                Number(minViews) || 0,
                            ),
                            predicted_fulfillment_rank: rank,
                            refundable_enabled: refundable,
                            refundable_min_sales: Math.max(
                                1,
                                Number(refundableMinSales) || 3,
                            ),
                        });
                    }}
                    className="space-y-3"
                >
                    <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
                        <div>
                            <label className="mb-1 block text-[11px] font-medium text-text-secondary">
                                Kuota Sampel Gratis
                            </label>
                            <input
                                type="number"
                                min={0}
                                max={9999}
                                disabled={!canManage}
                                value={quota}
                                onChange={(e) => setQuota(e.target.value)}
                                className="h-9 w-full rounded-lg border border-border-subtle bg-surface px-3 text-[14px] sm:text-[13px] tabular-nums outline-none focus:border-navy disabled:bg-surface-muted/60"
                            />
                        </div>
                        <div>
                            <label className="mb-1 block text-[11px] font-medium text-text-secondary">
                                Minimal Followers Kreator
                            </label>
                            <input
                                type="number"
                                min={0}
                                disabled={!canManage}
                                value={minFollowers}
                                onChange={(e) =>
                                    setMinFollowers(e.target.value)
                                }
                                className="h-9 w-full rounded-lg border border-border-subtle bg-surface px-3 text-[14px] sm:text-[13px] tabular-nums outline-none focus:border-navy disabled:bg-surface-muted/60"
                            />
                        </div>
                        <div>
                            <label className="mb-1 block text-[11px] font-medium text-text-secondary">
                                Minimal Avg Views Video
                            </label>
                            <input
                                type="number"
                                min={0}
                                disabled={!canManage}
                                value={minViews}
                                onChange={(e) => setMinViews(e.target.value)}
                                className="h-9 w-full rounded-lg border border-border-subtle bg-surface px-3 text-[14px] sm:text-[13px] tabular-nums outline-none focus:border-navy disabled:bg-surface-muted/60"
                            />
                        </div>
                        <div>
                            <label className="mb-1 block text-[11px] font-medium text-text-secondary">
                                Skor Pemenuhan Kreator
                            </label>
                            <select
                                value={rank}
                                disabled={!canManage}
                                onChange={(e) => setRank(e.target.value)}
                                className="h-9 w-full rounded-lg border border-border-subtle bg-surface px-2.5 text-[14px] sm:text-[13px] outline-none focus:border-navy disabled:bg-surface-muted/60"
                            >
                                <option value="UNKNOWN">Semua Level</option>
                                <option value="ALL">Semua Terverifikasi</option>
                                <option value="LOW">Minimal Rendah</option>
                                <option value="MEDIUM">Minimal Sedang</option>
                                <option value="HIGH">Hanya Tinggi</option>
                            </select>
                        </div>
                    </div>

                    <div className="flex flex-wrap items-center justify-between gap-3 border-t border-border-subtle pt-3">
                        <div className="flex flex-wrap items-center gap-4">
                            <label className="inline-flex cursor-pointer items-center gap-2 text-xs text-text-primary">
                                <input
                                    type="checkbox"
                                    disabled={!canManage}
                                    checked={unlimited}
                                    onChange={(e) =>
                                        setUnlimited(e.target.checked)
                                    }
                                    className="h-4 w-4 rounded border-border-subtle text-navy"
                                />
                                Periode sampel tanpa batas waktu
                            </label>

                            <label className="inline-flex cursor-pointer items-center gap-2 text-xs text-text-primary">
                                <input
                                    type="checkbox"
                                    disabled={!canManage}
                                    checked={refundable}
                                    onChange={(e) =>
                                        setRefundable(e.target.checked)
                                    }
                                    className="h-4 w-4 rounded border-border-subtle text-navy"
                                />
                                Aktifkan Sampel Refundable
                            </label>

                            {refundable && (
                                <div className="inline-flex items-center gap-1.5 text-xs text-text-secondary">
                                    <span>Min. terjual:</span>
                                    <input
                                        type="number"
                                        min={1}
                                        max={1000}
                                        disabled={!canManage}
                                        value={refundableMinSales}
                                        onChange={(e) =>
                                            setRefundableMinSales(
                                                e.target.value,
                                            )
                                        }
                                        className="h-7 w-16 rounded-md border border-border-subtle bg-surface px-2 text-[14px] sm:text-[13px] tabular-nums outline-none focus:border-navy"
                                    />
                                    <span>pcs</span>
                                </div>
                            )}
                        </div>

                        {canManage ? (
                            <button
                                type="submit"
                                disabled={saving}
                                className="inline-flex h-8 items-center gap-1.5 rounded-lg bg-navy px-3.5 text-xs font-semibold text-white hover:bg-navy-hover disabled:opacity-60"
                            >
                                {saving && (
                                    <Loader2 className="h-3.5 w-3.5 animate-spin" />
                                )}
                                Simpan Aturan Sampel
                            </button>
                        ) : (
                            <span className="text-[11px] text-text-muted">
                                Hanya Owner dan Administrator yang dapat
                                mengubah aturan sampel.
                            </span>
                        )}
                    </div>
                </form>
            )}
        </PanelFrame>
    );
}

/**
 * Panel Kreator dan Konten Produk di Open Collaboration.
 */
export function OpenCreatorsPanel({
    openCollaborationId,
    productId,
    productTitle,
    creators,
    totalCount,
    loading,
    error,
    removingCreatorId,
    canManage,
    onChatCreator,
    onRemoveCreator,
    onClose,
}: {
    openCollaborationId: string;
    productId: string;
    productTitle: string;
    creators: OpenCreatorContentItem[];
    totalCount: number;
    loading: boolean;
    error: string | null;
    removingCreatorId: string | null;
    canManage: boolean;
    onChatCreator: (creatorIdOrHandle: string) => void;
    onRemoveCreator: (
        openCollaborationId: string,
        creatorOpenId: string,
        productId: string,
    ) => void;
    onClose: () => void;
}) {
    const [confirmCreatorId, setConfirmCreatorId] = useState<string | null>(
        null,
    );

    return (
        <PanelFrame
            title={`Kreator Mempromosikan · ${productTitle}`}
            subtitle={`${totalCount.toLocaleString("id-ID")} kreator tercatat di Open Collaboration produk ini`}
            onClose={onClose}
        >
            {loading ? (
                <div className="flex items-center justify-center gap-2 py-6 text-xs text-text-muted">
                    <Loader2 className="h-4 w-4 animate-spin text-navy" />
                    Mengambil daftar kreator dan konten dari TikTok Shop...
                </div>
            ) : error ? (
                <div className="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2.5 text-xs text-amber-900">
                    {error}
                </div>
            ) : creators.length === 0 ? (
                <p className="py-6 text-center text-xs text-text-muted">
                    Belum ada kreator yang menambahkan produk ini ke etalase
                    Open Collaboration.
                </p>
            ) : (
                <div className="grid max-h-[340px] grid-cols-1 gap-2 overflow-y-auto pr-1 md:grid-cols-2">
                    {creators.map((c) => {
                        const key = c.creator_open_id || c.username;
                        const isConfirming = confirmCreatorId === key;
                        return (
                            <div
                                key={key}
                                className="flex flex-col gap-2 rounded-lg border border-border-subtle bg-surface px-3 py-2.5 sm:flex-row sm:items-center sm:justify-between sm:gap-2.5"
                            >
                                <div className="flex min-w-0 items-center gap-2.5">
                                    {c.avatar_url ? (
                                        <img
                                            src={c.avatar_url}
                                            alt={c.username}
                                            className="h-9 w-9 shrink-0 rounded-full border border-border-subtle object-cover"
                                        />
                                    ) : (
                                        <span className="inline-flex h-9 w-9 shrink-0 items-center justify-center rounded-full bg-surface-muted text-[11px] font-semibold text-navy">
                                            {c.username
                                                .replace("@", "")
                                                .slice(0, 2)
                                                .toUpperCase()}
                                        </span>
                                    )}
                                    <div className="min-w-0">
                                        <p className="truncate text-xs font-semibold text-text-primary">
                                            {c.username}
                                        </p>
                                        <p className="text-[11px] text-text-muted tabular-nums">
                                            {c.followers.toLocaleString(
                                                "id-ID",
                                            )}{" "}
                                            followers · {c.video_count} video ·{" "}
                                            {c.live_count} LIVE
                                        </p>
                                    </div>
                                </div>

                                <div className="flex shrink-0 items-center gap-1">
                                    <button
                                        type="button"
                                        onClick={() =>
                                            onChatCreator(
                                                c.creator_open_id || c.username,
                                            )
                                        }
                                        className="inline-flex h-7 items-center gap-1 rounded-md border border-border-subtle px-2 text-[11px] font-medium text-text-primary hover:bg-surface-muted"
                                    >
                                        <MessageSquare className="h-3 w-3" />
                                        Chat
                                    </button>
                                    {canManage &&
                                        c.creator_open_id &&
                                        (isConfirming ? (
                                            <div className="inline-flex items-center gap-1">
                                                <button
                                                    type="button"
                                                    disabled={
                                                        removingCreatorId ===
                                                        c.creator_open_id
                                                    }
                                                    onClick={() => {
                                                        setConfirmCreatorId(
                                                            null,
                                                        );
                                                        onRemoveCreator(
                                                            openCollaborationId,
                                                            c.creator_open_id,
                                                            productId,
                                                        );
                                                    }}
                                                    className="inline-flex h-7 items-center rounded-md bg-rose-600 px-2 text-[11px] font-semibold text-white hover:bg-rose-700 disabled:opacity-50"
                                                >
                                                    Ya, Cabut
                                                </button>
                                                <button
                                                    type="button"
                                                    onClick={() =>
                                                        setConfirmCreatorId(
                                                            null,
                                                        )
                                                    }
                                                    className="inline-flex h-7 items-center rounded-md border border-border-subtle px-1.5 text-[11px] text-text-muted"
                                                >
                                                    Batal
                                                </button>
                                            </div>
                                        ) : (
                                            <button
                                                type="button"
                                                disabled={
                                                    removingCreatorId ===
                                                    c.creator_open_id
                                                }
                                                onClick={() =>
                                                    setConfirmCreatorId(key)
                                                }
                                                className="inline-flex h-7 items-center rounded-md border border-rose-200 px-2 text-[11px] font-medium text-rose-700 hover:bg-rose-50 disabled:opacity-50"
                                            >
                                                Cabut
                                            </button>
                                        ))}
                                </div>
                            </div>
                        );
                    })}
                </div>
            )}
        </PanelFrame>
    );
}

/**
 * Panel Detail Target Collaboration (semua produk dan daftar kreator yang diundang).
 */
export function TargetDetailPanel({
    detail,
    loading,
    error,
    generatingLink,
    onGenerateLink,
    onChatCreator,
    onClose,
}: {
    detail: TargetCollabDetail | null;
    loading: boolean;
    error: string | null;
    generatingLink: boolean;
    onGenerateLink: (collaborationId: string) => void;
    onChatCreator: (creatorIdOrHandle: string) => void;
    onClose: () => void;
}) {
    const [creatorQuery, setCreatorQuery] = useState("");
    const filteredCreators = (detail?.creators ?? []).filter((c) => {
        const q = creatorQuery.trim().toLowerCase();
        if (!q) return true;
        return (
            c.username.toLowerCase().includes(q) ||
            (c.nickname ?? "").toLowerCase().includes(q)
        );
    });

    return (
        <PanelFrame
            title={
                detail
                    ? `Detail Kampanye · ${detail.name}`
                    : "Detail Kampanye Target Collaboration"
            }
            subtitle={
                detail
                    ? `ID ${detail.id} · ${detail.status} · ${detail.creator_invited_count} kreator diundang · ${detail.content_creator_count} sudah buat konten`
                    : undefined
            }
            onClose={onClose}
        >
            {loading ? (
                <div className="flex items-center justify-center gap-2 py-6 text-xs text-text-muted">
                    <Loader2 className="h-4 w-4 animate-spin text-navy" />
                    Memuat detail kampanye dan kreator dari TikTok Shop...
                </div>
            ) : error ? (
                <div className="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2.5 text-xs text-amber-900">
                    {error}
                </div>
            ) : !detail ? null : (
                <div className="space-y-4">
                    <div className="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-border-subtle bg-surface-muted/35 px-3.5 py-2.5 text-xs">
                        <div className="space-y-0.5 text-text-secondary">
                            <p>
                                Periode:{" "}
                                <strong className="text-text-primary">
                                    {detail.start_time
                                        ? formatDateTime(detail.start_time)
                                        : "-"}{" "}
                                    s/d{" "}
                                    {detail.end_time
                                        ? formatDateTime(detail.end_time)
                                        : "-"}
                                </strong>
                            </p>
                            <p>
                                Sampel gratis:{" "}
                                <strong className="text-text-primary">
                                    {detail.has_free_sample
                                        ? detail.is_sample_approval_exempt
                                            ? "Aktif (Persetujuan Otomatis)"
                                            : "Aktif (Tinjau Manual)"
                                        : "Tidak Aktif"}
                                </strong>
                            </p>
                            {detail.message && (
                                <p className="text-[11px] text-text-muted">
                                    Pesan undangan: &quot;{detail.message}&quot;
                                </p>
                            )}
                        </div>
                        <button
                            type="button"
                            disabled={generatingLink}
                            onClick={() => onGenerateLink(detail.id)}
                            className="inline-flex h-8 items-center gap-1.5 rounded-lg bg-navy px-3 text-xs font-semibold text-white hover:bg-navy-hover disabled:opacity-50"
                        >
                            {generatingLink ? (
                                <Loader2 className="h-3.5 w-3.5 animate-spin" />
                            ) : (
                                <Link2 className="h-3.5 w-3.5" />
                            )}
                            Buat Link Undangan
                        </button>
                    </div>

                    {detail.products.length > 0 && (
                        <div>
                            <p className="mb-1.5 text-[11px] font-semibold text-text-secondary">
                                Produk dan Komisi ({detail.products.length})
                            </p>
                            <div className="flex flex-wrap gap-1.5">
                                {detail.products.map((p) => (
                                    <span
                                        key={p.product_id}
                                        className="inline-flex items-center gap-1.5 rounded-md border border-border-subtle bg-surface px-2.5 py-1 text-[11px] text-text-primary"
                                    >
                                        <Package className="h-3 w-3 text-text-muted" />
                                        <span className="max-w-[220px] truncate">
                                            {p.title}
                                        </span>
                                        <strong className="text-navy tabular-nums">
                                            {p.commission_percent}%
                                        </strong>
                                    </span>
                                ))}
                            </div>
                        </div>
                    )}

                    <div>
                        <div className="mb-2 flex flex-wrap items-center justify-between gap-2">
                            <p className="text-[11px] font-semibold text-text-secondary">
                                Daftar Kreator Diundang ({detail.creators.length}
                                )
                            </p>
                            {detail.creators.length > 6 && (
                                <div className="relative w-52">
                                    <Search className="pointer-events-none absolute top-1/2 left-2.5 h-3 w-3 -translate-y-1/2 text-text-muted" />
                                    <input
                                        type="text"
                                        value={creatorQuery}
                                        onChange={(e) =>
                                            setCreatorQuery(e.target.value)
                                        }
                                        placeholder="Cari kreator..."
                                        className="h-7 w-full rounded-md border border-border-subtle bg-surface pr-2 pl-7 text-[11px] outline-none focus:border-navy"
                                    />
                                </div>
                            )}
                        </div>
                        {filteredCreators.length === 0 ? (
                            <p className="py-4 text-center text-xs text-text-muted">
                                Tidak ada kreator ditemukan pada kampanye ini.
                            </p>
                        ) : (
                            <div className="grid max-h-[300px] grid-cols-1 gap-2 overflow-y-auto pr-1 md:grid-cols-2">
                                {filteredCreators.map((c) => (
                                    <div
                                        key={c.creator_open_id || c.username}
                                        className="flex items-center justify-between gap-2 rounded-lg border border-border-subtle px-3 py-2"
                                    >
                                        <div className="flex min-w-0 items-center gap-2">
                                            {c.avatar_url ? (
                                                <img
                                                    src={c.avatar_url}
                                                    alt={c.username}
                                                    className="h-8 w-8 shrink-0 rounded-full border border-border-subtle object-cover"
                                                />
                                            ) : (
                                                <span className="inline-flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-surface-muted text-[10px] font-semibold text-navy">
                                                    {c.username
                                                        .replace("@", "")
                                                        .slice(0, 2)
                                                        .toUpperCase()}
                                                </span>
                                            )}
                                            <div className="min-w-0">
                                                <p className="truncate text-xs font-semibold text-text-primary">
                                                    {c.username}
                                                </p>
                                                <p className="text-[10.5px] text-text-muted tabular-nums">
                                                    {c.collaboration_status} ·
                                                    Etalase{" "}
                                                    {c.showcase_product_count} ·
                                                    Konten{" "}
                                                    {c.content_product_count}
                                                </p>
                                            </div>
                                        </div>
                                        <button
                                            type="button"
                                            onClick={() =>
                                                onChatCreator(
                                                    c.creator_open_id ||
                                                        c.username,
                                                )
                                            }
                                            className="inline-flex h-7 shrink-0 items-center gap-1 rounded-md border border-border-subtle px-2 text-[11px] font-medium text-text-primary hover:bg-surface-muted"
                                        >
                                            <MessageSquare className="h-3 w-3" />
                                            Chat
                                        </button>
                                    </div>
                                ))}
                            </div>
                        )}
                    </div>
                </div>
            )}
        </PanelFrame>
    );
}

/**
 * Panel Edit Kampanye Target Collaboration.
 */
export function TargetEditPanel({
    campaign,
    saving,
    onSave,
    onClose,
}: {
    campaign: {
        id: string;
        name: string;
        end_time: string | null;
        message: string;
        has_free_sample: boolean;
        is_sample_approval_exempt?: boolean;
    };
    saving: boolean;
    onSave: (
        collaborationId: string,
        payload: {
            name: string;
            end_date?: string;
            message: string;
            has_free_sample: boolean;
            is_sample_approval_exempt: boolean;
            creators?: string[];
        },
    ) => void;
    onClose: () => void;
}) {
    const initialEndDate = campaign.end_time
        ? campaign.end_time.slice(0, 10)
        : "";
    const [name, setName] = useState(campaign.name);
    const [endDate, setEndDate] = useState(initialEndDate);
    const [message, setMessage] = useState(campaign.message || "");
    const [freeSample, setFreeSample] = useState(campaign.has_free_sample);
    const [autoApprove, setAutoApprove] = useState(
        Boolean(campaign.is_sample_approval_exempt),
    );
    const [extraCreators, setExtraCreators] = useState("");

    return (
        <PanelFrame
            title={`Edit Target Collaboration · ${campaign.name}`}
            subtitle={`ID ${campaign.id}`}
            onClose={onClose}
        >
            <form
                onSubmit={(e) => {
                    e.preventDefault();
                    const added = extraCreators
                        .split(/[\n,]+/)
                        .map((s) => s.trim())
                        .filter(Boolean);
                    onSave(campaign.id, {
                        name: name.trim(),
                        end_date: endDate || undefined,
                        message: message.trim(),
                        has_free_sample: freeSample,
                        is_sample_approval_exempt: autoApprove,
                        creators: added.length > 0 ? added : undefined,
                    });
                }}
                className="space-y-3"
            >
                <div className="grid grid-cols-1 gap-3 md:grid-cols-2">
                    <div>
                        <label className="mb-1 block text-[11px] font-medium text-text-secondary">
                            Nama Kampanye
                        </label>
                        <input
                            type="text"
                            required
                            minLength={3}
                            maxLength={120}
                            value={name}
                            onChange={(e) => setName(e.target.value)}
                            className="h-9 w-full rounded-lg border border-border-subtle bg-surface px-3 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                        />
                    </div>
                    <div>
                        <label className="mb-1 block text-[11px] font-medium text-text-secondary">
                            Perpanjang Tanggal Berakhir
                        </label>
                        <input
                            type="date"
                            value={endDate}
                            onChange={(e) => setEndDate(e.target.value)}
                            className="h-9 w-full rounded-lg border border-border-subtle bg-surface px-3 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                        />
                    </div>
                </div>

                <div>
                    <label className="mb-1 block text-[11px] font-medium text-text-secondary">
                        Pesan Undangan ke Kreator
                    </label>
                    <textarea
                        rows={2}
                        value={message}
                        onChange={(e) => setMessage(e.target.value)}
                        className="w-full rounded-lg border border-border-subtle bg-surface p-2.5 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                    />
                </div>

                <div>
                    <label className="mb-1 block text-[11px] font-medium text-text-secondary">
                        Tambah Kreator Baru (opsional, pisahkan dengan koma)
                    </label>
                    <input
                        type="text"
                        value={extraCreators}
                        onChange={(e) => setExtraCreators(e.target.value)}
                        placeholder="Contoh: @kreatorbaru1, @kreatorbaru2"
                        className="h-9 w-full rounded-lg border border-border-subtle bg-surface px-3 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                    />
                </div>

                <div className="flex flex-wrap items-center justify-between gap-3 border-t border-border-subtle pt-3">
                    <div className="flex flex-wrap items-center gap-4">
                        <label className="inline-flex cursor-pointer items-center gap-2 text-xs text-text-primary">
                            <input
                                type="checkbox"
                                checked={freeSample}
                                onChange={(e) =>
                                    setFreeSample(e.target.checked)
                                }
                                className="h-4 w-4 rounded border-border-subtle text-navy"
                            />
                            Sediakan sampel gratis
                        </label>
                        {freeSample && (
                            <label className="inline-flex cursor-pointer items-center gap-2 text-xs text-text-secondary">
                                <input
                                    type="checkbox"
                                    checked={autoApprove}
                                    onChange={(e) =>
                                        setAutoApprove(e.target.checked)
                                    }
                                    className="h-4 w-4 rounded border-border-subtle text-navy"
                                />
                                Setujui sampel otomatis
                            </label>
                        )}
                    </div>
                    <div className="flex items-center gap-2">
                        <button
                            type="button"
                            onClick={onClose}
                            className="h-8 rounded-lg border border-border-subtle px-3 text-xs font-medium text-text-secondary hover:bg-surface-muted"
                        >
                            Batal
                        </button>
                        <button
                            type="submit"
                            disabled={saving}
                            className="inline-flex h-8 items-center gap-1.5 rounded-lg bg-navy px-3.5 text-xs font-semibold text-white hover:bg-navy-hover disabled:opacity-60"
                        >
                            {saving && (
                                <Loader2 className="h-3.5 w-3.5 animate-spin" />
                            )}
                            Simpan Perubahan
                        </button>
                    </div>
                </div>
            </form>
        </PanelFrame>
    );
}

/**
 * Panel Pemenuhan Konten Sampel (video atau LIVE yang sudah diunggah kreator).
 */
export function SampleFulfillmentsPanel({
    applicationId,
    creatorUsername,
    productTitle,
    items,
    loading,
    message,
    error,
    onClose,
}: {
    applicationId: string;
    creatorUsername: string;
    productTitle: string;
    items: SampleFulfillmentItem[];
    loading: boolean;
    message: string | null;
    error: string | null;
    onClose: () => void;
}) {
    return (
        <PanelFrame
            title={`Pemenuhan Konten Sampel · ${creatorUsername}`}
            subtitle={`${productTitle} · Pengajuan #${applicationId}`}
            onClose={onClose}
        >
            {loading ? (
                <div className="flex items-center justify-center gap-2 py-6 text-xs text-text-muted">
                    <Loader2 className="h-4 w-4 animate-spin text-navy" />
                    Memeriksa bukti video dan LIVE pemenuhan dari TikTok Shop...
                </div>
            ) : error ? (
                <div className="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2.5 text-xs text-amber-900">
                    {error}
                </div>
            ) : items.length === 0 ? (
                <p className="py-5 text-center text-xs text-text-muted">
                    {message ??
                        "Belum ada video atau sesi LIVE pemenuhan yang tercatat untuk sampel ini."}
                </p>
            ) : (
                <div className="space-y-2">
                    {items.map((item, idx) => (
                        <div
                            key={item.content_id || String(idx)}
                            className="flex flex-col gap-2 rounded-lg border border-border-subtle px-3 py-2.5 text-xs sm:flex-row sm:items-center sm:justify-between"
                        >
                            <div className="min-w-0 flex-1">
                                <div className="flex items-center gap-1.5">
                                    <Film className="h-3.5 w-3.5 shrink-0 text-navy" />
                                    <span className="rounded bg-surface-muted px-1.5 py-0.5 text-[10px] font-semibold text-text-secondary">
                                        {item.format}
                                    </span>
                                    <span className="rounded bg-emerald-50 px-1.5 py-0.5 text-[10px] font-semibold text-emerald-700">
                                        {item.status}
                                    </span>
                                    {item.published_at && (
                                        <span className="text-[10.5px] text-text-muted">
                                            {formatDateTime(item.published_at)}
                                        </span>
                                    )}
                                </div>
                                <p className="mt-1 truncate font-medium text-text-primary">
                                    {item.title}
                                </p>
                                <p className="mt-0.5 text-[11px] text-text-muted tabular-nums">
                                    {item.views.toLocaleString("id-ID")} views ·{" "}
                                    {item.likes.toLocaleString("id-ID")} likes ·{" "}
                                    {item.comments.toLocaleString("id-ID")}{" "}
                                    komentar ·{" "}
                                    {item.orders.toLocaleString("id-ID")} order
                                </p>
                            </div>
                            {item.url && (
                                <a
                                    href={item.url}
                                    target="_blank"
                                    rel="noreferrer"
                                    className="inline-flex h-7 items-center gap-1 rounded-md border border-border-subtle px-2.5 text-[11px] font-medium text-navy hover:bg-surface-muted"
                                >
                                    Lihat Konten
                                    <ExternalLink className="h-3 w-3" />
                                </a>
                            )}
                        </div>
                    ))}
                </div>
            )}
        </PanelFrame>
    );
}

/**
 * Panel Detail Performa Kreator dari TikTok Creator Marketplace.
 * Isolasi keuangan ketat: GMV dan GPM HANYA ditampilkan ketika `canViewFinancials === true`.
 */
export function CreatorPerformancePanel({
    profile,
    loading,
    error,
    canViewFinancials,
    canManage,
    onInviteTarget,
    onChatCreator,
    onClose,
}: {
    profile: CreatorPerformanceProfile | null;
    loading: boolean;
    error: string | null;
    canViewFinancials: boolean;
    canManage: boolean;
    onInviteTarget: (token: string) => void;
    onChatCreator: (token: string) => void;
    onClose: () => void;
}) {
    return (
        <PanelFrame
            title={
                profile
                    ? `Detail Performa Kreator · ${profile.username}`
                    : "Detail Performa Kreator TikTok"
            }
            subtitle={profile?.nickname ?? undefined}
            onClose={onClose}
        >
            {loading ? (
                <div className="flex items-center justify-center gap-2 py-6 text-xs text-text-muted">
                    <Loader2 className="h-4 w-4 animate-spin text-navy" />
                    Mengambil profil performa mendalam dari TikTok Creator
                    Marketplace...
                </div>
            ) : error ? (
                <div className="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2.5 text-xs text-amber-900">
                    {error}
                </div>
            ) : !profile ? null : (
                <div className="space-y-4">
                    <div className="flex flex-wrap items-center justify-between gap-3">
                        <div className="flex items-center gap-3">
                            {profile.avatar_url ? (
                                <img
                                    src={profile.avatar_url}
                                    alt={profile.username}
                                    className="h-12 w-12 rounded-full border border-border-subtle object-cover"
                                />
                            ) : (
                                <span className="inline-flex h-12 w-12 items-center justify-center rounded-full bg-surface-muted text-xs font-bold text-navy">
                                    {profile.username
                                        .replace("@", "")
                                        .slice(0, 2)
                                        .toUpperCase()}
                                </span>
                            )}
                            <div>
                                <div className="flex items-center gap-1.5">
                                    <p className="text-sm font-semibold text-text-primary">
                                        {profile.username}
                                    </p>
                                    {profile.creator_level !== null && (
                                        <span className="rounded bg-surface-muted px-1.5 py-0.5 text-[10px] font-semibold text-navy">
                                            Lv.{profile.creator_level}
                                        </span>
                                    )}
                                </div>
                                {profile.bio && (
                                    <p className="mt-0.5 max-w-lg text-xs text-text-muted">
                                        {profile.bio}
                                    </p>
                                )}
                            </div>
                        </div>

                        <div className="flex items-center gap-1.5">
                            {canManage && (
                                <button
                                    type="button"
                                    onClick={() =>
                                        onInviteTarget(
                                            profile.creator_open_id ||
                                                profile.username,
                                        )
                                    }
                                    className="inline-flex h-8 items-center gap-1 rounded-lg border border-border-subtle px-2.5 text-xs font-medium text-text-primary hover:bg-surface-muted"
                                >
                                    <Target className="h-3.5 w-3.5" />
                                    Undang Target
                                </button>
                            )}
                            <button
                                type="button"
                                onClick={() =>
                                    onChatCreator(
                                        profile.creator_open_id ||
                                            profile.username,
                                    )
                                }
                                className="inline-flex h-8 items-center gap-1 rounded-lg bg-navy px-3 text-xs font-semibold text-white hover:bg-navy-hover"
                            >
                                <MessageSquare className="h-3.5 w-3.5" />
                                Chat DM
                            </button>
                        </div>
                    </div>

                    <div className="grid grid-cols-2 gap-2.5 sm:grid-cols-3 lg:grid-cols-6">
                        <div className="rounded-lg border border-border-subtle px-3 py-2">
                            <p className="text-[10.5px] text-text-muted">
                                Followers
                            </p>
                            <p className="mt-0.5 text-sm font-semibold text-text-primary tabular-nums">
                                {profile.followers.toLocaleString("id-ID")}
                            </p>
                        </div>
                        <div className="rounded-lg border border-border-subtle px-3 py-2">
                            <p className="text-[10.5px] text-text-muted">
                                Avg Views Video
                            </p>
                            <p className="mt-0.5 text-sm font-semibold text-text-primary tabular-nums">
                                {profile.avg_video_views.toLocaleString(
                                    "id-ID",
                                )}
                            </p>
                        </div>
                        <div className="rounded-lg border border-border-subtle px-3 py-2">
                            <p className="text-[10.5px] text-text-muted">
                                Avg Views LIVE
                            </p>
                            <p className="mt-0.5 text-sm font-semibold text-text-primary tabular-nums">
                                {profile.avg_live_views.toLocaleString("id-ID")}
                            </p>
                        </div>
                        <div className="rounded-lg border border-border-subtle px-3 py-2">
                            <p className="text-[10.5px] text-text-muted">
                                Engagement Rate
                            </p>
                            <p className="mt-0.5 text-sm font-semibold text-text-primary tabular-nums">
                                {profile.engagement_rate_pct}%
                            </p>
                        </div>
                        <div className="rounded-lg border border-border-subtle px-3 py-2">
                            <p className="text-[10.5px] text-text-muted">
                                Pemenuhan Sampel
                            </p>
                            <p className="mt-0.5 text-sm font-semibold text-text-primary tabular-nums">
                                {profile.sample_fulfillment_rate_pct}%
                            </p>
                        </div>
                        <div className="rounded-lg border border-border-subtle px-3 py-2">
                            <p className="text-[10.5px] text-text-muted">
                                Kolaborasi Brand
                            </p>
                            <p className="mt-0.5 text-sm font-semibold text-text-primary tabular-nums">
                                {profile.brand_collab_count.toLocaleString(
                                    "id-ID",
                                )}
                            </p>
                        </div>
                    </div>

                    {canViewFinancials && (
                        <div className="grid grid-cols-1 gap-2.5 sm:grid-cols-3">
                            <div className="rounded-lg border border-border-subtle bg-surface-muted/35 px-3 py-2">
                                <p className="text-[10.5px] text-text-muted">
                                    Estimasi GMV Kreator
                                </p>
                                <p className="mt-0.5 text-sm font-semibold text-navy tabular-nums">
                                    {profile.gmv !== null && profile.gmv > 0
                                        ? formatRupiahCompact(profile.gmv)
                                        : "-"}
                                </p>
                            </div>
                            <div className="rounded-lg border border-border-subtle bg-surface-muted/35 px-3 py-2">
                                <p className="text-[10.5px] text-text-muted">
                                    GPM Video
                                </p>
                                <p className="mt-0.5 text-sm font-semibold text-navy tabular-nums">
                                    {profile.gpm !== null && profile.gpm > 0
                                        ? formatRupiahCompact(profile.gpm)
                                        : "-"}
                                </p>
                            </div>
                            <div className="rounded-lg border border-border-subtle bg-surface-muted/35 px-3 py-2">
                                <p className="text-[10.5px] text-text-muted">
                                    Rentang Unit Terjual
                                </p>
                                <p className="mt-0.5 text-sm font-semibold text-text-primary tabular-nums">
                                    {profile.units_sold_range || "-"}
                                </p>
                            </div>
                        </div>
                    )}

                    {profile.categories.length > 0 && (
                        <div className="flex flex-wrap items-center gap-1.5">
                            <span className="text-[11px] font-medium text-text-muted">
                                Kategori:
                            </span>
                            {profile.categories.map((cat) => (
                                <span
                                    key={cat}
                                    className="rounded-md border border-border-subtle bg-surface-muted/40 px-2 py-0.5 text-[11px] text-text-secondary"
                                >
                                    {cat}
                                </span>
                            ))}
                        </div>
                    )}
                </div>
            )}
        </PanelFrame>
    );
}

const ORDER_STATUS_FILTERS = [
    { key: "ALL", label: "Semua" },
    { key: "COMPLETED", label: "Selesai" },
    { key: "ACTIVE", label: "Diproses" },
    { key: "CANCELLED", label: "Dibatalkan" },
];

/**
 * Tab 6: Pesanan Affiliate TikTok Shop (`POST /affiliate_seller/202410/orders/search`).
 * Isolasi keuangan ketat: kolom GMV dan Komisi HANYA tampil bila `canViewFinancials === true`.
 */
export function AffiliateOrdersTab({
    orders,
    summary,
    lastSyncedAt,
    statusFilter,
    searchQuery,
    loading,
    syncing,
    error,
    canViewFinancials,
    onChangeStatus,
    onChangeSearch,
    onSubmitSearch,
    onSyncOrders,
    onChatCreator,
}: {
    orders: AffiliateOrderItem[];
    summary: AffiliateOrdersSummary;
    lastSyncedAt: string | null;
    statusFilter: string;
    searchQuery: string;
    loading: boolean;
    syncing: boolean;
    error: string | null;
    canViewFinancials: boolean;
    onChangeStatus: (st: string) => void;
    onChangeSearch: (q: string) => void;
    onSubmitSearch: () => void;
    onSyncOrders: () => void;
    onChatCreator: (handle: string) => void;
}) {
    return (
        <div className="space-y-4">
            {/* Strip KPI Ringkas */}
            <div
                className={`grid grid-cols-2 divide-x divide-border-subtle overflow-hidden rounded-xl border border-border-subtle bg-surface ${
                    canViewFinancials ? "lg:grid-cols-4" : "lg:grid-cols-2"
                }`}
            >
                <div className="px-4 py-3">
                    <p className="text-[11px] font-medium text-text-muted">
                        Pesanan Affiliate
                    </p>
                    <p className="mt-0.5 text-lg font-semibold text-text-primary tabular-nums">
                        {summary.total_orders.toLocaleString("id-ID")}
                    </p>
                </div>
                <div className="px-4 py-3">
                    <p className="text-[11px] font-medium text-text-muted">
                        Total Unit Terjual
                    </p>
                    <p className="mt-0.5 text-lg font-semibold text-text-primary tabular-nums">
                        {summary.total_units.toLocaleString("id-ID")} pcs
                    </p>
                </div>
                {canViewFinancials && (
                    <>
                        <div className="border-t border-border-subtle px-4 py-3 lg:border-t-0">
                            <p className="text-[11px] font-medium text-text-muted">
                                GMV Affiliate
                            </p>
                            <p className="mt-0.5 text-lg font-semibold text-navy tabular-nums">
                                {formatRupiahCompact(summary.gmv ?? 0)}
                            </p>
                        </div>
                        <div className="border-t border-border-subtle px-4 py-3 lg:border-t-0">
                            <p className="text-[11px] font-medium text-text-muted">
                                Komisi Affiliate
                            </p>
                            <p className="mt-0.5 text-lg font-semibold text-emerald-700 tabular-nums">
                                {formatRupiahCompact(summary.commission ?? 0)}
                            </p>
                        </div>
                    </>
                )}
            </div>

            {/* Baris Filter, Pencarian, dan Sinkron */}
            <div className="flex flex-wrap items-center justify-between gap-2.5">
                <div className="flex flex-wrap items-center gap-1.5">
                    {ORDER_STATUS_FILTERS.map((f) => (
                        <button
                            key={f.key}
                            type="button"
                            onClick={() => onChangeStatus(f.key)}
                            className={`rounded-lg border px-3 py-1.5 text-xs font-medium transition-colors ${
                                statusFilter === f.key
                                    ? "border-navy bg-navy text-white"
                                    : "border-border-subtle bg-surface text-text-secondary hover:bg-surface-muted hover:text-text-primary"
                            }`}
                        >
                            {f.label}
                        </button>
                    ))}
                </div>

                <div className="flex flex-wrap items-center gap-2">
                    <form
                        onSubmit={(e) => {
                            e.preventDefault();
                            onSubmitSearch();
                        }}
                        className="flex w-full items-center gap-1.5 sm:w-auto"
                    >
                        <div className="relative min-w-0 flex-1 sm:flex-none">
                            <Search className="pointer-events-none absolute top-1/2 left-2.5 h-3.5 w-3.5 -translate-y-1/2 text-text-muted" />
                            <input
                                type="text"
                                value={searchQuery}
                                onChange={(e) => onChangeSearch(e.target.value)}
                                placeholder="Cari order, @kreator, SKU..."
                                className="h-8 w-full rounded-lg border border-border-subtle bg-surface pr-2.5 pl-8 text-[14px] sm:w-52 sm:text-[13px] outline-none focus:border-navy"
                            />
                        </div>
                        <button
                            type="submit"
                            className="h-8 rounded-lg border border-border-subtle px-2.5 text-xs font-medium text-text-primary hover:bg-surface-muted"
                        >
                            Cari
                        </button>
                    </form>

                    <button
                        type="button"
                        disabled={syncing}
                        onClick={onSyncOrders}
                        className="inline-flex h-8 items-center gap-1.5 rounded-lg bg-navy px-3 text-xs font-semibold text-white hover:bg-navy-hover disabled:opacity-60"
                    >
                        <RefreshCw
                            className={`h-3.5 w-3.5 ${syncing ? "animate-spin" : ""}`}
                        />
                        {syncing ? "Menyinkronkan..." : "Sinkron Pesanan"}
                    </button>
                </div>
            </div>

            {lastSyncedAt && (
                <p className="text-[11px] text-text-muted">
                    Sinkron pesanan affiliate terakhir:{" "}
                    {formatDateTime(lastSyncedAt)}
                </p>
            )}

            {error && (
                <div className="rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-xs text-amber-900">
                    {error}
                </div>
            )}

            {loading ? (
                <div className="flex items-center justify-center gap-2 py-10 text-xs text-text-muted">
                    <Loader2 className="h-4 w-4 animate-spin text-navy" />
                    Memuat pesanan affiliate TikTok Shop...
                </div>
            ) : orders.length === 0 ? (
                <div className="rounded-xl border border-dashed border-border-subtle py-10 text-center">
                    <ShoppingBag className="mx-auto h-7 w-7 text-text-muted/50" />
                    <p className="mt-2 text-xs font-medium text-text-primary">
                        Belum ada pesanan affiliate pada filter ini.
                    </p>
                    <p className="mt-0.5 text-[11px] text-text-muted">
                        Klik &quot;Sinkron Pesanan&quot; untuk menarik pesanan
                        terbaru 30 hari terakhir dari TikTok Shop API.
                    </p>
                </div>
            ) : (
                <div className="overflow-x-auto rounded-xl border border-border-subtle">
                    <table className="w-full text-left text-xs">
                        <thead className="border-b border-border-subtle bg-surface-muted/60 text-[11px] font-semibold text-text-muted">
                            <tr>
                                <th className="px-3.5 py-2.5">
                                    Order dan Waktu
                                </th>
                                <th className="px-3.5 py-2.5">Kreator</th>
                                <th className="px-3.5 py-2.5">Produk</th>
                                <th className="px-3.5 py-2.5">Sumber</th>
                                <th className="px-3.5 py-2.5 text-right">
                                    Qty
                                </th>
                                <th className="px-3.5 py-2.5 text-right">
                                    Komisi
                                </th>
                                {canViewFinancials && (
                                    <>
                                        <th className="px-3.5 py-2.5 text-right">
                                            GMV
                                        </th>
                                        <th className="px-3.5 py-2.5 text-right">
                                            Nominal Komisi
                                        </th>
                                    </>
                                )}
                                <th className="px-3.5 py-2.5 text-right">
                                    Status
                                </th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-border-subtle">
                            {orders.map((ord) => (
                                <tr
                                    key={ord.id}
                                    className="hover:bg-surface-muted/30"
                                >
                                    <td className="px-3.5 py-2.5">
                                        <p className="font-mono text-[11px] font-semibold text-text-primary">
                                            {ord.external_order_id}
                                        </p>
                                        <p className="text-[10.5px] text-text-muted">
                                            {ord.ordered_at
                                                ? formatDateTime(ord.ordered_at)
                                                : "-"}
                                        </p>
                                    </td>
                                    <td className="px-3.5 py-2.5">
                                        <div className="flex items-center gap-1.5">
                                            {ord.creator_profile_url ? (
                                                <a
                                                    href={
                                                        ord.creator_profile_url
                                                    }
                                                    target="_blank"
                                                    rel="noreferrer"
                                                    className="font-medium text-text-primary hover:text-navy hover:underline"
                                                >
                                                    {ord.creator_username}
                                                </a>
                                            ) : (
                                                <span className="font-medium text-text-primary">
                                                    {ord.creator_username}
                                                </span>
                                            )}
                                            {ord.creator_username.startsWith(
                                                "@",
                                            ) && (
                                                <button
                                                    type="button"
                                                    onClick={() =>
                                                        onChatCreator(
                                                            ord.creator_username,
                                                        )
                                                    }
                                                    title="Chat kreator ini di Inbox"
                                                    className="rounded p-0.5 text-text-muted hover:bg-surface-muted hover:text-navy"
                                                >
                                                    <MessageSquare className="h-3 w-3" />
                                                </button>
                                            )}
                                        </div>
                                    </td>
                                    <td className="px-3.5 py-2.5">
                                        <p className="max-w-[200px] truncate font-medium text-text-primary">
                                            {ord.product_name}
                                        </p>
                                        {ord.seller_sku && (
                                            <p className="text-[10.5px] text-text-muted">
                                                SKU {ord.seller_sku}
                                            </p>
                                        )}
                                    </td>
                                    <td className="px-3.5 py-2.5 text-[11px] text-text-secondary">
                                        <span>{ord.content_type}</span>
                                        {ord.collaboration_type && (
                                            <span className="ml-1 rounded bg-surface-muted px-1.5 py-0.5 text-[10px] text-text-muted">
                                                {ord.collaboration_type}
                                            </span>
                                        )}
                                    </td>
                                    <td className="px-3.5 py-2.5 text-right font-medium text-text-primary tabular-nums">
                                        {ord.quantity}
                                    </td>
                                    <td className="px-3.5 py-2.5 text-right font-semibold text-navy tabular-nums">
                                        {ord.commission_percent}%
                                    </td>
                                    {canViewFinancials && (
                                        <>
                                            <td className="px-3.5 py-2.5 text-right font-medium text-text-primary tabular-nums">
                                                {ord.gross_amount !== null
                                                    ? formatRupiahCompact(
                                                          ord.gross_amount,
                                                      )
                                                    : "-"}
                                            </td>
                                            <td className="px-3.5 py-2.5 text-right font-medium text-emerald-700 tabular-nums">
                                                {formatRupiahCompact(
                                                    (ord.actual_commission ??
                                                        0) > 0
                                                        ? (ord.actual_commission ??
                                                              0)
                                                        : (ord.estimated_commission ??
                                                              0),
                                                )}
                                            </td>
                                        </>
                                    )}
                                    <td className="px-3.5 py-2.5 text-right">
                                        <span
                                            className={`inline-flex rounded-md border px-2 py-0.5 text-[10.5px] font-medium ${
                                                ord.is_cancelled
                                                    ? "border-rose-200 bg-rose-50 text-rose-700"
                                                    : ord.order_status ===
                                                            "COMPLETED" ||
                                                        ord.order_status ===
                                                            "SETTLED"
                                                      ? "border-emerald-200 bg-emerald-50 text-emerald-700"
                                                      : "border-border-subtle bg-surface-muted text-text-secondary"
                                            }`}
                                        >
                                            {ord.order_status}
                                        </span>
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
        </div>
    );
}
