import { Link } from "@inertiajs/react";
import {
    AlertTriangle,
    BarChart3,
    Bell,
    Check,
    CheckCircle2,
    Copy,
    ExternalLink,
    FileText,
    Loader2,
    MessageSquare,
    Power,
    RefreshCw,
    RotateCcw,
    Save,
    ShieldCheck,
    Sparkles,
    Video,
    X,
} from "lucide-react";
import { useCallback, useEffect, useState } from "react";
import { TikTokBuyerCsInbox } from "@/components/tiktok-buyer-cs-inbox";
import { formatDateTime, formatRupiahCompact } from "@/lib/format";
import { csrfHeaders } from "@/lib/instant-chat";

const apiFetch = (input: RequestInfo | URL, init?: RequestInit) =>
    window.fetch(input, { credentials: "same-origin", ...init });

export type StoreSuiteTabKey =
    | "cs"
    | "editor"
    | "analytics"
    | "returns"
    | "content";

type ProductOption = {
    product_id: string;
    title: string;
    sku: string | null;
    is_active: boolean;
};

type ProductDetail = {
    product_id: string;
    title: string;
    description: string;
    status: string;
    audit_status: string;
    brand_name: string | null;
    category_path: string | null;
    main_images: string[];
    is_cod_allowed: boolean;
    package_weight_value: string;
    package_weight_unit: string;
    skus: Array<{
        id: string;
        seller_sku: string;
        price: number | null;
        stock: number;
    }>;
    updated_at: string | null;
};

type AiCopyResult = {
    provider: string;
    seo_title: string;
    description_html: string;
    bullet_highlights: string[];
    video_hooks: string[];
};

type ShopInterval = {
    start_date: string;
    end_date: string;
    impressions: number;
    page_views: number;
    avg_daily_visitors: number;
    buyers: number;
    orders: number;
    units_sold: number;
    gmv: number | null;
    avg_order_value: number | null;
    refunds_amount: number | null;
    cancellations_and_returns: number;
    ctr_pct: number;
    conversion_pct: number;
    impressions_by_source: { LIVE: number; VIDEO: number; PRODUCT_CARD: number };
    views_by_source: { LIVE: number; VIDEO: number; PRODUCT_CARD: number };
    gmv_by_source: { LIVE: number; VIDEO: number; PRODUCT_CARD: number } | null;
};

type AnalyticsData = {
    ok: boolean;
    message: string;
    days: number;
    can_view_financials: boolean;
    latest_available_date: string | null;
    shop: ShopInterval | null;
    comparison: ShopInterval | null;
    products: Array<{
        product_id: string;
        title: string;
        sku: string | null;
        stock: number | null;
        orders: number;
        units_sold: number;
        click_through_rate_pct: number;
        gmv: number | null;
        insight_tag: string;
        insight_label: string;
    }>;
    bestsellers_local: Array<{
        sku: string;
        product_name: string;
        units_sold: number;
        orders_count: number;
    }>;
};

type DiagnosisData = {
    provider: string;
    headline: string;
    strengths: string[];
    bottlenecks: string[];
    action_plan: string[];
};

type ReturnItem = {
    external_id: string;
    kind: "return" | "cancellation";
    order_id: string;
    status: string;
    return_type: string;
    reason_text: string;
    sku: string;
    product_name: string;
    quantity: number;
    refund_amount: number | null;
    created_at: string;
    deadline_at: string | null;
    synced_to_qc: boolean;
    qc_complaint_id: number | null;
    qc_status: string | null;
};

type CreatorContentData = {
    ok: boolean;
    message: string;
    summary: {
        total: number;
        awaiting_approval: number;
        awaiting_shipment: number;
        shipped_in_transit: number;
        content_pending: number;
        overdue_content: number;
        completed: number;
    };
    items: Array<{
        application_id: string;
        status: string;
        stage: string;
        stage_label: string;
        creator_open_id: string;
        creator_username: string;
        creator_nickname: string | null;
        creator_followers: number;
        creator_avg_video_views: number;
        product_id: string;
        product_title: string;
        tracking_number: string | null;
        applied_at: string | null;
        days_waiting: number;
        overdue: boolean;
        matched_videos_count: number;
        matched_lives_count: number;
        latest_video_url: string | null;
        latest_video_views: number;
        recommended_reminder_text: string;
    }>;
};

const SUITE_TABS: Array<{
    key: StoreSuiteTabKey;
    label: string;
    shortLabel: string;
    icon: typeof FileText;
}> = [
    {
        key: "cs",
        label: "Chat Pembeli TikTok",
        shortLabel: "Chat Pembeli",
        icon: MessageSquare,
    },
    {
        key: "editor",
        label: "Editor Produk dan AI",
        shortLabel: "Editor Produk",
        icon: FileText,
    },
    {
        key: "analytics",
        label: "Analisis Toko dan Bestselling",
        shortLabel: "Analisis Toko",
        icon: BarChart3,
    },
    {
        key: "returns",
        label: "Retur dan Refund QC",
        shortLabel: "Retur QC",
        icon: RotateCcw,
    },
    {
        key: "content",
        label: "Pantauan Konten Kreator",
        shortLabel: "Konten Kreator",
        icon: Video,
    },
];

const STAGE_BADGE: Record<string, string> = {
    content_pending: "border-rose-200 bg-rose-50 text-rose-700",
    awaiting_approval: "border-amber-200 bg-amber-50 text-amber-800",
    awaiting_shipment: "border-sky-200 bg-sky-50 text-sky-800",
    shipped_in_transit: "border-indigo-200 bg-indigo-50 text-navy",
    completed: "border-emerald-200 bg-emerald-50 text-emerald-700",
};

const INSIGHT_BADGE: Record<string, string> = {
    terlaris: "bg-emerald-50 text-emerald-700 border-emerald-200",
    konversi_rendah: "bg-amber-50 text-amber-800 border-amber-200",
    ctr_rendah: "bg-rose-50 text-rose-700 border-rose-200",
    sehat: "bg-slate-100 text-slate-700 border-slate-200",
};

export function TikTokStoreSuite({
    canManage,
    canViewFinancials,
    tiktokConnected,
    forcedTab = "editor",
    onOpenCreatorInbox,
}: {
    canManage: boolean;
    canViewFinancials: boolean;
    tiktokConnected: boolean;
    forcedTab?: StoreSuiteTabKey;
    onOpenCreatorInbox?: (creatorIdentifier: string) => void;
}) {
    const [activeTab, setActiveTab] = useState<StoreSuiteTabKey>(forcedTab);
    const [banner, setBanner] = useState<{
        tone: "success" | "error";
        text: string;
    } | null>(null);

    // Tab 1: Product Editor + AI Copywriter
    const [products, setProducts] = useState<ProductOption[]>([]);
    const [selectedProductId, setSelectedProductId] = useState("");
    const [detail, setDetail] = useState<ProductDetail | null>(null);
    const [detailLoading, setDetailLoading] = useState(false);
    const [editTitle, setEditTitle] = useState("");
    const [editDescription, setEditDescription] = useState("");
    const [editWeight, setEditWeight] = useState("");
    const [editCod, setEditCod] = useState(true);
    const [aiFocusNotes, setAiFocusNotes] = useState("");
    const [aiBusy, setAiBusy] = useState(false);
    const [aiCopy, setAiCopy] = useState<AiCopyResult | null>(null);
    const [savingProduct, setSavingProduct] = useState(false);
    const [prodDiagLoading, setProdDiagLoading] = useState(false);
    const [prodDiagnosis, setProdDiagnosis] = useState<{
        quality_tier: string;
        issues_count: number;
        issues: Array<{
            field: string;
            code: string;
            how_to_solve: string;
            quality_tier: string;
        }>;
    } | null>(null);

    // Tab 2: Store & Product Analytics + AI Diagnosis
    const [analyticsDays, setAnalyticsDays] = useState<7 | 14 | 30>(14);
    const [analytics, setAnalytics] = useState<AnalyticsData | null>(null);
    const [analyticsLoading, setAnalyticsLoading] = useState(false);
    const [diagnosis, setDiagnosis] = useState<DiagnosisData | null>(null);
    const [diagnosing, setDiagnosing] = useState(false);

    // Tab 3: Returns & Refunds -> QC + Approve/Reject Langsung
    const [returnDays, setReturnDays] = useState<30 | 90>(30);
    const [returns, setReturns] = useState<ReturnItem[]>([]);
    const [returnsLoading, setReturnsLoading] = useState(false);
    const [returnsMessage, setReturnsMessage] = useState<string | null>(null);
    const [syncingQc, setSyncingQc] = useState(false);
    const [reviewingKey, setReviewingKey] = useState<string | null>(null);
    const [rejectTargetKey, setRejectTargetKey] = useState<string | null>(null);
    const [rejectReason, setRejectReason] = useState(
        "seller_reject_apply_package_has_been_delivered",
    );
    const [rejectComment, setRejectComment] = useState("");

    // Tab 4: Creator Content & Pending Sample Reminders
    const [contentData, setContentData] = useState<CreatorContentData | null>(
        null,
    );
    const [contentLoading, setContentLoading] = useState(false);
    const [remindingGroup, setRemindingGroup] = useState(false);
    const [copiedAppId, setCopiedAppId] = useState<string | null>(null);

    useEffect(() => {
        setActiveTab(forcedTab);
    }, [forcedTab]);

    const flash = useCallback((tone: "success" | "error", text: string) => {
        setBanner({ tone, text });
    }, []);

    // Muat daftar produk JUNSO dari bootstrap.
    useEffect(() => {
        if (!tiktokConnected) return;
        let active = true;
        apiFetch("/affiliates/tiktok-platform/bootstrap", {
            headers: { Accept: "application/json" },
        })
            .then((r) => (r.ok ? r.json() : null))
            .then((data) => {
                if (!active || !data) return;
                const list = Array.isArray(data.tiktok_products)
                    ? (data.tiktok_products as ProductOption[])
                    : [];
                setProducts(list);
                if (list.length > 0) {
                    setSelectedProductId((prev) =>
                        prev ? prev : list[0].product_id,
                    );
                }
            })
            .catch(() => {});
        return () => {
            active = false;
        };
    }, [tiktokConnected]);

    const loadProductDetail = useCallback(async (pid: string) => {
        if (!pid) return;
        setDetailLoading(true);
        setAiCopy(null);
        setProdDiagnosis(null);
        try {
            const res = await apiFetch(
                `/tiktok-suite/products/${encodeURIComponent(pid)}`,
                { headers: { Accept: "application/json" } },
            );
            const data = await res.json();
            if (data.ok && data.product) {
                const p = data.product as ProductDetail;
                setDetail(p);
                setEditTitle(p.title);
                setEditDescription(p.description);
                setEditWeight(p.package_weight_value);
                setEditCod(p.is_cod_allowed);
            } else {
                setDetail(null);
                flash(
                    "error",
                    data.message ?? "Gagal memuat detail produk TikTok.",
                );
            }
        } catch {
            flash("error", "Koneksi terputus saat memuat detail produk.");
        } finally {
            setDetailLoading(false);
        }
    }, [flash]);

    const loadAnalytics = useCallback(async (days: number) => {
        setAnalyticsLoading(true);
        try {
            const res = await apiFetch(`/tiktok-suite/analytics?days=${days}`, {
                headers: { Accept: "application/json" },
            });
            const data = (await res.json().catch(() => null)) as AnalyticsData | null;
            if (!res.ok || !data) {
                setAnalytics(null);
                flash("error", `Gagal memuat analitik toko TikTok (HTTP ${res.status}).`);
                return;
            }
            setAnalytics(data);
        } catch {
            setAnalytics(null);
            flash("error", "Koneksi terputus saat memuat analitik toko TikTok.");
        } finally {
            setAnalyticsLoading(false);
        }
    }, [flash]);

    const loadReturns = useCallback(async (days: number) => {
        setReturnsLoading(true);
        try {
            const res = await apiFetch(`/tiktok-suite/returns?days=${days}`, {
                headers: { Accept: "application/json" },
            });
            const data = await res.json();
            if (data.ok) {
                setReturns(Array.isArray(data.items) ? data.items : []);
                setReturnsMessage(data.message ?? null);
            } else {
                setReturns([]);
                setReturnsMessage(data.message ?? "Gagal memuat data retur.");
            }
        } catch {
            setReturnsMessage("Koneksi terputus saat memuat data retur.");
        } finally {
            setReturnsLoading(false);
        }
    }, []);

    const loadCreatorContent = useCallback(async () => {
        setContentLoading(true);
        try {
            const res = await apiFetch("/tiktok-suite/creator-content", {
                headers: { Accept: "application/json" },
            });
            const data = (await res.json().catch(() => null)) as CreatorContentData | null;
            if (!res.ok || !data) {
                setContentData(null);
                flash("error", `Gagal memuat konten kreator TikTok (HTTP ${res.status}).`);
                return;
            }
            setContentData(data);
        } catch {
            setContentData(null);
            flash("error", "Koneksi terputus saat memuat konten kreator TikTok.");
        } finally {
            setContentLoading(false);
        }
    }, [flash]);

    useEffect(() => {
        if (!tiktokConnected) return;
        if (activeTab === "editor" && selectedProductId) {
            void loadProductDetail(selectedProductId);
        } else if (activeTab === "analytics") {
            void loadAnalytics(analyticsDays);
        } else if (activeTab === "returns") {
            void loadReturns(returnDays);
        } else if (activeTab === "content") {
            void loadCreatorContent();
        }
    }, [
        activeTab,
        tiktokConnected,
        selectedProductId,
        analyticsDays,
        returnDays,
        loadProductDetail,
        loadAnalytics,
        loadReturns,
        loadCreatorContent,
    ]);

    const handleGenerateAiCopy = async () => {
        if (!editTitle.trim()) return;
        setAiBusy(true);
        try {
            const res = await apiFetch("/tiktok-suite/products/ai-copy", {
                method: "POST",
                headers: {
                    "Content-Type": "application/json",
                    Accept: "application/json",
                    ...csrfHeaders(),
                },
                body: JSON.stringify({
                    title: editTitle.trim(),
                    current_description: editDescription,
                    category_path: detail?.category_path ?? undefined,
                    brand_name: detail?.brand_name ?? "JUNSO",
                    focus_notes: aiFocusNotes.trim() || undefined,
                }),
            });
            const data = await res.json();
            if (res.ok && data.ok) {
                setAiCopy(data as AiCopyResult);
                flash(
                    "success",
                    `Draf penjelasan produk dan hook video selesai disusun (${data.provider === "gemini" ? "Gemini AI" : "Asisten Lokal"}).`,
                );
            } else {
                flash("error", data.message ?? "Gagal menyusun deskripsi AI.");
            }
        } catch {
            flash("error", "Koneksi terputus saat menghubungi AI.");
        } finally {
            setAiBusy(false);
        }
    };

    const handleSaveProduct = async (e: React.FormEvent) => {
        e.preventDefault();
        if (!selectedProductId) return;
        setSavingProduct(true);
        try {
            const res = await apiFetch(
                `/tiktok-suite/products/${encodeURIComponent(selectedProductId)}`,
                {
                    method: "POST",
                    headers: {
                        "Content-Type": "application/json",
                        Accept: "application/json",
                        ...csrfHeaders(),
                    },
                    body: JSON.stringify({
                        title: editTitle.trim(),
                        description: editDescription.trim(),
                        package_weight_value: editWeight
                            ? Number(editWeight)
                            : undefined,
                        package_weight_unit:
                            detail?.package_weight_unit || "GRAM",
                        is_cod_allowed: editCod,
                    }),
                },
            );
            const data = await res.json();
            if (res.ok && data.ok) {
                flash(
                    "success",
                    `${data.message}${data.audit_note ? ` ${data.audit_note}` : ""}`,
                );
                void loadProductDetail(selectedProductId);
            } else {
                flash(
                    "error",
                    data.message ?? "Gagal menyimpan perubahan produk.",
                );
            }
        } catch {
            flash("error", "Gagal menghubungi server saat menyimpan produk.");
        } finally {
            setSavingProduct(false);
        }
    };

    const handleToggleProductStatus = async (
        action: "activate" | "deactivate",
    ) => {
        if (!selectedProductId) return;
        if (
            action === "deactivate" &&
            !window.confirm(
                "Nonaktifkan produk ini di TikTok Shop? Pembeli tidak akan bisa membelinya sampai diaktifkan kembali.",
            )
        ) {
            return;
        }
        setSavingProduct(true);
        try {
            const res = await apiFetch(
                `/tiktok-suite/products/${encodeURIComponent(selectedProductId)}`,
                {
                    method: "POST",
                    headers: {
                        "Content-Type": "application/json",
                        Accept: "application/json",
                        ...csrfHeaders(),
                    },
                    body: JSON.stringify({ status_action: action }),
                },
            );
            const data = await res.json();
            if (res.ok && data.ok) {
                flash("success", data.message ?? "Status produk diperbarui.");
                void loadProductDetail(selectedProductId);
            } else {
                flash("error", data.message ?? "Gagal mengubah status produk.");
            }
        } catch {
            flash("error", "Koneksi terputus.");
        } finally {
            setSavingProduct(false);
        }
    };

    const handleDiagnoseAi = async () => {
        setDiagnosing(true);
        try {
            const res = await apiFetch("/tiktok-suite/analytics/diagnose", {
                method: "POST",
                headers: {
                    "Content-Type": "application/json",
                    Accept: "application/json",
                    ...csrfHeaders(),
                },
                body: JSON.stringify({ days: analyticsDays }),
            });
            const data = await res.json();
            if (res.ok && data.ok && data.diagnosis) {
                setDiagnosis({
                    provider: data.provider ?? "local",
                    ...data.diagnosis,
                });
            } else {
                flash("error", data.message ?? "Diagnosis AI gagal dijalankan.");
            }
        } catch {
            flash("error", "Gagal menghubungi server untuk diagnosis AI.");
        } finally {
            setDiagnosing(false);
        }
    };

    const handleSyncReturnsToQc = async () => {
        setSyncingQc(true);
        try {
            const res = await apiFetch("/tiktok-suite/returns/sync-qc", {
                method: "POST",
                headers: {
                    "Content-Type": "application/json",
                    Accept: "application/json",
                    ...csrfHeaders(),
                },
                body: JSON.stringify({ days: returnDays }),
            });
            const data = await res.json();
            if (res.ok && data.ok) {
                flash(
                    "success",
                    data.message ?? "Sinkronisasi retur ke QC selesai.",
                );
                void loadReturns(returnDays);
            } else {
                flash(
                    "error",
                    data.message ?? "Gagal menyinkronkan retur ke QC.",
                );
            }
        } catch {
            flash("error", "Koneksi terputus saat sinkron retur.");
        } finally {
            setSyncingQc(false);
        }
    };

    const handleSendReminderToGroup = async () => {
        setRemindingGroup(true);
        try {
            const res = await apiFetch("/tiktok-suite/creator-content/remind", {
                method: "POST",
                headers: {
                    Accept: "application/json",
                    ...csrfHeaders(),
                },
            });
            const data = await res.json();
            if (res.ok && data.ok) {
                flash("success", data.message ?? "Pengingat terkirim.");
            } else {
                flash("error", data.message ?? "Gagal mengirim pengingat.");
            }
        } catch {
            flash("error", "Koneksi terputus.");
        } finally {
            setRemindingGroup(false);
        }
    };

    const handleDiagnoseProduct = async () => {
        if (!selectedProductId || prodDiagLoading) return;
        setProdDiagLoading(true);
        try {
            const res = await apiFetch(
                `/tiktok-suite/products/${encodeURIComponent(selectedProductId)}/diagnose`,
                { headers: { Accept: "application/json" } },
            );
            const data = await res.json();
            if (res.ok && data.ok && data.diagnosis) {
                setProdDiagnosis(data.diagnosis);
                flash(
                    "success",
                    data.message ?? "Diagnosa kualitas listing selesai.",
                );
            } else {
                flash(
                    "error",
                    data.message ?? "Gagal mendiagnosa produk TikTok.",
                );
            }
        } catch {
            flash("error", "Koneksi terputus saat mendiagnosa produk.");
        } finally {
            setProdDiagLoading(false);
        }
    };

    const handleReviewReturnOrCancel = async (
        item: ReturnItem,
        action: "approve" | "reject",
    ) => {
        if (
            action === "approve" &&
            !window.confirm(
                `Setujui pengajuan ${item.kind === "return" ? "retur/refund" : "pembatalan"} pesanan ${item.order_id ?? item.external_id} di TikTok Shop? Tindakan ini langsung diproses oleh TikTok.`,
            )
        ) {
            return;
        }
        const key = `${item.kind}-${item.external_id}`;
        setReviewingKey(key);
        try {
            const url =
                item.kind === "return"
                    ? `/tiktok-suite/returns/${encodeURIComponent(item.external_id)}/review`
                    : `/tiktok-suite/cancellations/${encodeURIComponent(item.external_id)}/review`;

            const body: Record<string, string> = { action };
            if (item.kind === "return") {
                body.decision =
                    action === "approve"
                        ? item.return_type === "REFUND_ONLY"
                            ? "APPROVE_REFUND"
                            : "APPROVE_RETURN"
                        : item.return_type === "REFUND_ONLY"
                          ? "REJECT_REFUND"
                          : "REJECT_RETURN";
            }
            if (action === "reject") {
                body.reject_reason = rejectReason;
                if (rejectComment.trim()) {
                    body.comment = rejectComment.trim();
                }
            }

            const res = await apiFetch(url, {
                method: "POST",
                headers: {
                    "Content-Type": "application/json",
                    Accept: "application/json",
                    ...csrfHeaders(),
                },
                body: JSON.stringify(body),
            });
            const data = await res.json();
            if (res.ok && data.ok) {
                flash("success", data.message ?? "Keputusan berhasil dikirim.");
                setRejectTargetKey(null);
                setRejectComment("");
                await loadReturns(returnDays);
            } else {
                flash(
                    "error",
                    data.message ?? "Gagal memproses keputusan di TikTok Shop.",
                );
            }
        } catch {
            flash("error", "Koneksi terputus saat memproses keputusan.");
        } finally {
            setReviewingKey(null);
        }
    };

    return (
        <div className="border-t border-border-subtle bg-surface">
            {/* 4 Sub-Tab Header */}
            <div className="flex items-center justify-between gap-2 overflow-x-auto border-b border-border-subtle bg-surface-muted/40 px-4 pt-2">
                <div className="flex items-center gap-1">
                    {SUITE_TABS.map((t) => {
                        const Icon = t.icon;
                        const active = activeTab === t.key;
                        return (
                            <button
                                key={t.key}
                                type="button"
                                onClick={() => setActiveTab(t.key)}
                                className={`inline-flex shrink-0 items-center gap-1.5 border-b-2 px-3.5 py-2.5 text-xs font-semibold transition-colors ${
                                    active
                                        ? "border-navy text-navy"
                                        : "border-transparent text-text-muted hover:text-text-primary"
                                }`}
                            >
                                <Icon className="h-3.5 w-3.5" />
                                <span className="hidden sm:inline">
                                    {t.label}
                                </span>
                                <span className="sm:hidden">
                                    {t.shortLabel}
                                </span>
                            </button>
                        );
                    })}
                </div>
            </div>

            {banner && (
                <div
                    className={`mx-5 mt-4 flex items-center justify-between gap-2 rounded-xl border px-3.5 py-2.5 text-xs ${
                        banner.tone === "success"
                            ? "border-emerald-200 bg-emerald-50 text-emerald-800"
                            : "border-rose-200 bg-rose-50 text-rose-800"
                    }`}
                >
                    <span className="font-medium">{banner.text}</span>
                    <button
                        type="button"
                        onClick={() => setBanner(null)}
                        aria-label="Tutup pemberitahuan"
                        className="inline-flex h-7 w-7 shrink-0 items-center justify-center rounded-md hover:bg-black/5"
                    >
                        <X className="h-3.5 w-3.5" />
                    </button>
                </div>
            )}

            {!tiktokConnected ? (
                <div className="p-8 text-center">
                    <AlertTriangle className="mx-auto h-7 w-7 text-amber-500" />
                    <p className="mt-2 text-xs font-semibold text-text-primary">
                        Sambungkan akun TikTok Shop terlebih dahulu di menu Toko
                        Online.
                    </p>
                </div>
            ) : (
                <div className="p-5">
                    {/* ================ 0. CHAT PEMBELI TIKTOK SHOP ================ */}
                    {activeTab === "cs" && <TikTokBuyerCsInbox embedded />}

                    {/* ================ 1. EDITOR PRODUK + AI ================ */}
                    {activeTab === "editor" && (
                        <div className="space-y-4">
                            <div className="flex flex-wrap items-center gap-2.5">
                                <select
                                    value={selectedProductId}
                                    onChange={(e) =>
                                        setSelectedProductId(e.target.value)
                                    }
                                    className="h-9 min-w-[240px] flex-1 rounded-lg border border-border-subtle bg-surface px-3 text-[14px] sm:text-[13px] font-medium outline-none focus:border-navy"
                                >
                                    {products.length === 0 && (
                                        <option value="">
                                            Memuat katalog produk TikTok
                                            JUNSO...
                                        </option>
                                    )}
                                    {products.map((p) => (
                                        <option
                                            key={p.product_id}
                                            value={p.product_id}
                                        >
                                            {p.title}
                                            {p.sku ? ` (${p.sku})` : ""}
                                        </option>
                                    ))}
                                </select>
                                <button
                                    type="button"
                                    onClick={() =>
                                        void loadProductDetail(
                                            selectedProductId,
                                        )
                                    }
                                    disabled={
                                        detailLoading || !selectedProductId
                                    }
                                    className="inline-flex h-9 items-center gap-1.5 rounded-xl border border-border-subtle px-3 text-xs font-medium text-text-primary hover:bg-surface-muted disabled:opacity-50"
                                >
                                    <RefreshCw
                                        className={`h-3.5 w-3.5 ${detailLoading ? "animate-spin" : ""}`}
                                    />
                                    Muat Detail
                                </button>
                                <button
                                    type="button"
                                    onClick={() => void handleDiagnoseProduct()}
                                    disabled={
                                        prodDiagLoading || !selectedProductId
                                    }
                                    className="inline-flex h-9 items-center gap-1.5 rounded-xl border border-indigo-200 bg-indigo-50/70 px-3 text-xs font-semibold text-navy hover:bg-indigo-100 disabled:opacity-50"
                                >
                                    {prodDiagLoading ? (
                                        <Loader2 className="h-3.5 w-3.5 animate-spin" />
                                    ) : (
                                        <ShieldCheck className="h-3.5 w-3.5" />
                                    )}
                                    Diagnosa Kualitas Listing
                                </button>
                                {canManage && detail && (
                                    <button
                                        type="button"
                                        disabled={savingProduct}
                                        onClick={() =>
                                            void handleToggleProductStatus(
                                                detail.status === "ACTIVATE"
                                                    ? "deactivate"
                                                    : "activate",
                                            )
                                        }
                                        className={`inline-flex h-9 items-center gap-1.5 rounded-xl border px-3 text-xs font-semibold ${
                                            detail.status === "ACTIVATE"
                                                ? "border-amber-200 bg-amber-50 text-amber-800 hover:bg-amber-100"
                                                : "border-emerald-200 bg-emerald-50 text-emerald-700 hover:bg-emerald-100"
                                        }`}
                                    >
                                        <Power className="h-3.5 w-3.5" />
                                        {detail.status === "ACTIVATE"
                                            ? "Nonaktifkan Produk"
                                            : "Aktifkan Produk"}
                                    </button>
                                )}
                            </div>

                            {detailLoading ? (
                                <div className="flex items-center justify-center gap-2 py-10 text-xs text-text-muted">
                                    <Loader2 className="h-4 w-4 animate-spin text-navy" />
                                    Mengambil judul, deskripsi, dan foto produk
                                    dari TikTok Shop...
                                </div>
                            ) : detail ? (
                                <div className="grid grid-cols-1 gap-4 lg:grid-cols-12">
                                    {/* Form Editor Produk */}
                                    <form
                                        onSubmit={handleSaveProduct}
                                        className="space-y-3 lg:col-span-7"
                                    >
                                        <div className="flex flex-wrap items-center gap-2 text-[11px] text-text-muted">
                                            <span className="rounded-full bg-emerald-50 px-2.5 py-0.5 font-semibold text-emerald-700">
                                                Status: {detail.status}
                                            </span>
                                            {detail.category_path && (
                                                <span>
                                                    {detail.category_path}
                                                </span>
                                            )}
                                            {detail.brand_name && (
                                                <span>
                                                    · Brand: {detail.brand_name}
                                                </span>
                                            )}
                                        </div>

                                        {detail.main_images.length > 0 && (
                                            <div className="flex gap-2 overflow-x-auto pb-1">
                                                {detail.main_images
                                                    .slice(0, 6)
                                                    .map((img, i) => (
                                                        <img
                                                            key={i}
                                                            src={img}
                                                            alt={`Foto ${i + 1}`}
                                                            className="h-14 w-14 shrink-0 rounded-xl border border-border-subtle object-cover"
                                                        />
                                                    ))}
                                            </div>
                                        )}

                                        <div>
                                            <label className="mb-1 block text-[11px] font-semibold text-text-primary">
                                                Judul Produk TikTok Shop (
                                                {editTitle.length}/255)
                                            </label>
                                            <input
                                                type="text"
                                                value={editTitle}
                                                onChange={(e) =>
                                                    setEditTitle(e.target.value)
                                                }
                                                disabled={!canManage}
                                                className="h-9 w-full rounded-lg border border-border-subtle bg-surface px-3 text-[14px] sm:text-[13px] outline-none focus:border-navy disabled:bg-surface-muted/50"
                                            />
                                        </div>

                                        <div>
                                            <label className="mb-1 block text-[11px] font-semibold text-text-primary">
                                                Penjelasan / Deskripsi Produk
                                                (HTML TikTok Shop)
                                            </label>
                                            <textarea
                                                rows={8}
                                                value={editDescription}
                                                onChange={(e) =>
                                                    setEditDescription(
                                                        e.target.value,
                                                    )
                                                }
                                                disabled={!canManage}
                                                className="w-full rounded-lg border border-border-subtle bg-surface p-3 font-mono text-[11px] leading-relaxed outline-none focus:border-navy disabled:bg-surface-muted/50"
                                            />
                                        </div>

                                        <div className="flex flex-wrap items-center justify-between gap-3">
                                            <div className="flex flex-wrap items-center gap-3">
                                                <div className="flex items-center gap-1.5">
                                                    <span className="text-[11px] font-semibold text-text-muted">
                                                        Berat:
                                                    </span>
                                                    <input
                                                        type="number"
                                                        min={1}
                                                        value={editWeight}
                                                        onChange={(e) =>
                                                            setEditWeight(
                                                                e.target.value,
                                                            )
                                                        }
                                                        disabled={!canManage}
                                                        className="h-8 w-20 rounded-lg border border-border-subtle px-2 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                                                    />
                                                    <span className="text-[11px] text-text-muted">
                                                        {
                                                            detail.package_weight_unit
                                                        }
                                                    </span>
                                                </div>
                                                <label className="inline-flex cursor-pointer items-center gap-1.5 text-xs text-text-primary">
                                                    <input
                                                        type="checkbox"
                                                        checked={editCod}
                                                        disabled={!canManage}
                                                        onChange={(e) =>
                                                            setEditCod(
                                                                e.target
                                                                    .checked,
                                                            )
                                                        }
                                                        className="h-4 w-4 rounded border-border-subtle text-navy"
                                                    />
                                                    Aktifkan COD
                                                </label>
                                            </div>

                                            {canManage ? (
                                                <button
                                                    type="submit"
                                                    disabled={savingProduct}
                                                    className="inline-flex h-9 items-center gap-1.5 rounded-xl bg-navy px-4 text-xs font-semibold text-white hover:bg-navy-hover disabled:opacity-60"
                                                >
                                                    {savingProduct ? (
                                                        <Loader2 className="h-3.5 w-3.5 animate-spin" />
                                                    ) : (
                                                        <Save className="h-3.5 w-3.5" />
                                                    )}
                                                    Simpan ke TikTok Shop
                                                </button>
                                            ) : (
                                                <span className="text-[11px] text-text-muted">
                                                    Simpan perubahan produk
                                                    khusus Owner dan
                                                    Administrator.
                                                </span>
                                            )}
                                        </div>
                                    </form>

                                    {/* Panel Bantu Tulis AI */}
                                    <div className="space-y-3 rounded-xl border border-indigo-200/80 bg-indigo-50/30 p-4 lg:col-span-5">
                                        {prodDiagnosis && (
                                            <div className="space-y-2 rounded-xl border border-border-subtle bg-surface p-3 text-xs">
                                                <div className="flex items-center justify-between gap-2">
                                                    <span className="inline-flex items-center gap-1.5 font-semibold text-text-primary">
                                                        <ShieldCheck className="h-4 w-4 text-navy" />
                                                        Kualitas Listing TikTok
                                                    </span>
                                                    <span
                                                        className={`rounded-md border px-2 py-0.5 text-[10.5px] font-semibold ${
                                                            prodDiagnosis.quality_tier ===
                                                            "GOOD"
                                                                ? "border-emerald-200 bg-emerald-50 text-emerald-700"
                                                                : prodDiagnosis.quality_tier ===
                                                                    "POOR"
                                                                  ? "border-rose-200 bg-rose-50 text-rose-700"
                                                                  : "border-amber-200 bg-amber-50 text-amber-800"
                                                        }`}
                                                    >
                                                        {
                                                            prodDiagnosis.quality_tier
                                                        }
                                                    </span>
                                                </div>
                                                {prodDiagnosis.issues.length ===
                                                0 ? (
                                                    <p className="text-[11px] text-emerald-700">
                                                        Judul, deskripsi, foto,
                                                        dan kepatuhan BPOM
                                                        produk ini sudah optimal.
                                                    </p>
                                                ) : (
                                                    <>
                                                        <ul className="space-y-1.5">
                                                            {prodDiagnosis.issues.map(
                                                                (iss, idx) => (
                                                                    <li
                                                                        key={
                                                                            idx
                                                                        }
                                                                        className="rounded-lg border border-border-subtle bg-surface-muted/50 p-2 text-[11px]"
                                                                    >
                                                                        <span className="font-mono text-[10px] font-semibold text-navy">
                                                                            {
                                                                                iss.field
                                                                            }
                                                                        </span>
                                                                        <p className="mt-0.5 text-text-primary">
                                                                            {
                                                                                iss.how_to_solve
                                                                            }
                                                                        </p>
                                                                    </li>
                                                                ),
                                                            )}
                                                        </ul>
                                                        <button
                                                            type="button"
                                                            onClick={() => {
                                                                setAiFocusNotes(
                                                                    prodDiagnosis.issues
                                                                        .map(
                                                                            (
                                                                                i,
                                                                            ) =>
                                                                                i.how_to_solve,
                                                                        )
                                                                        .join(
                                                                            " ",
                                                                        )
                                                                        .slice(
                                                                            0,
                                                                            400,
                                                                        ),
                                                                );
                                                            }}
                                                            className="inline-flex h-8 items-center gap-1 rounded-lg border border-border-subtle bg-surface px-2.5 text-[11px] font-medium text-navy hover:bg-indigo-50"
                                                        >
                                                            <Sparkles className="h-3 w-3" />
                                                            Masukkan Temuan ke
                                                            Fokus AI
                                                        </button>
                                                    </>
                                                )}
                                            </div>
                                        )}
                                        <div className="flex items-center gap-2">
                                            <Sparkles className="h-4 w-4 text-navy" />
                                            <h3 className="text-xs font-semibold text-navy">
                                                Bantu Tulis Deskripsi dan Hook
                                                AI
                                            </h3>
                                        </div>
                                        <p className="text-[11px] leading-relaxed text-text-muted">
                                            Susun judul SEO TikTok Shop,
                                            penjelasan manfaat produk yang rapi,
                                            dan 3 ide hook video/LIVE dari data
                                            produk ini.
                                        </p>
                                        <input
                                            type="text"
                                            value={aiFocusNotes}
                                            onChange={(e) =>
                                                setAiFocusNotes(e.target.value)
                                            }
                                            placeholder="Fokus opsional (misal: tahan keringat, aman kulit berjerawat)"
                                            className="h-9 w-full rounded-lg border border-border-subtle bg-surface px-3 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                                        />
                                        <button
                                            type="button"
                                            onClick={() =>
                                                void handleGenerateAiCopy()
                                            }
                                            disabled={aiBusy}
                                            className="inline-flex h-9 w-full items-center justify-center gap-1.5 rounded-xl bg-navy px-4 text-xs font-semibold text-white hover:bg-navy-hover disabled:opacity-60"
                                        >
                                            {aiBusy ? (
                                                <Loader2 className="h-3.5 w-3.5 animate-spin" />
                                            ) : (
                                                <Sparkles className="h-3.5 w-3.5" />
                                            )}
                                            Susun Penjelasan Produk dengan AI
                                        </button>

                                        {aiCopy && (
                                            <div className="space-y-2.5 rounded-xl border border-border-subtle bg-surface p-3 text-xs">
                                                <div>
                                                    <p className="text-[10px] font-semibold text-text-muted uppercase">
                                                        Usulan Judul SEO
                                                    </p>
                                                    <p className="mt-0.5 font-semibold text-text-primary">
                                                        {aiCopy.seo_title}
                                                    </p>
                                                </div>
                                                {aiCopy.bullet_highlights
                                                    .length > 0 && (
                                                    <div>
                                                        <p className="text-[10px] font-semibold text-text-muted uppercase">
                                                            Poin Keunggulan
                                                        </p>
                                                        <ul className="mt-1 list-disc space-y-0.5 pl-4 text-[11px] text-text-primary">
                                                            {aiCopy.bullet_highlights.map(
                                                                (b, i) => (
                                                                    <li key={i}>
                                                                        {b}
                                                                    </li>
                                                                ),
                                                            )}
                                                        </ul>
                                                    </div>
                                                )}
                                                {aiCopy.video_hooks.length >
                                                    0 && (
                                                    <div>
                                                        <p className="text-[10px] font-semibold text-text-muted uppercase">
                                                            Ide Hook Video dan
                                                            LIVE
                                                        </p>
                                                        <ul className="mt-1 space-y-1 text-[11px] text-navy">
                                                            {aiCopy.video_hooks.map(
                                                                (h, i) => (
                                                                    <li
                                                                        key={i}
                                                                        className="rounded-lg bg-indigo-50/70 px-2.5 py-1.5"
                                                                    >
                                                                        &ldquo;
                                                                        {h}
                                                                        &rdquo;
                                                                    </li>
                                                                ),
                                                            )}
                                                        </ul>
                                                    </div>
                                                )}
                                                {canManage && (
                                                    <button
                                                        type="button"
                                                        onClick={() => {
                                                            setEditTitle(
                                                                aiCopy.seo_title,
                                                            );
                                                            setEditDescription(
                                                                aiCopy.description_html,
                                                            );
                                                            flash(
                                                                "success",
                                                                "Hasil AI diterapkan ke form editor. Periksa lalu klik Simpan ke TikTok Shop.",
                                                            );
                                                        }}
                                                        className="inline-flex h-8 w-full items-center justify-center gap-1.5 rounded-lg border border-navy/30 bg-indigo-50 text-[11px] font-semibold text-navy hover:bg-indigo-100"
                                                    >
                                                        <Check className="h-3.5 w-3.5" />
                                                        Terapkan Judul dan
                                                        Deskripsi ke Form
                                                    </button>
                                                )}
                                            </div>
                                        )}
                                    </div>
                                </div>
                            ) : (
                                <p className="py-8 text-center text-xs text-text-muted">
                                    Pilih produk JUNSO di atas untuk melihat dan
                                    mengedit penjelasannya.
                                </p>
                            )}
                        </div>
                    )}

                    {/* ================ 2. ANALISIS TOKO, PRODUK, TRAFIK + DIAGNOSIS AI ================ */}
                    {activeTab === "analytics" && (
                        <div className="space-y-4">
                            <div className="flex flex-wrap items-center justify-between gap-2">
                                <div className="flex items-center gap-1.5">
                                    {([7, 14, 30] as const).map((d) => (
                                        <button
                                            key={d}
                                            type="button"
                                            onClick={() => setAnalyticsDays(d)}
                                            className={`rounded-full border px-3 py-1 text-xs font-medium ${
                                                analyticsDays === d
                                                    ? "border-navy bg-navy text-white"
                                                    : "border-border-subtle bg-surface text-text-primary hover:bg-surface-muted"
                                            }`}
                                        >
                                            {d} Hari
                                        </button>
                                    ))}
                                </div>
                                <button
                                    type="button"
                                    onClick={() => void handleDiagnoseAi()}
                                    disabled={diagnosing || analyticsLoading}
                                    className="inline-flex h-9 items-center gap-1.5 rounded-xl bg-navy px-4 text-xs font-semibold text-white hover:bg-navy-hover disabled:opacity-60"
                                >
                                    {diagnosing ? (
                                        <Loader2 className="h-3.5 w-3.5 animate-spin" />
                                    ) : (
                                        <Sparkles className="h-3.5 w-3.5" />
                                    )}
                                    Diagnosis AI Performa TikTok
                                </button>
                            </div>

                            {analyticsLoading ? (
                                <div className="flex items-center justify-center gap-2 py-10 text-xs text-text-muted">
                                    <Loader2 className="h-4 w-4 animate-spin text-navy" />
                                    Menarik data performa toko dan produk dari
                                    TikTok Shop Analytics...
                                </div>
                            ) : analytics?.shop ? (
                                <>
                                    {/* KPI Toko */}
                                    <div className="grid grid-cols-2 gap-3 lg:grid-cols-5">
                                        <div className="rounded-xl border border-border-subtle bg-surface-muted/40 p-3">
                                            <p className="text-[11px] text-text-muted">
                                                Tayangan Produk
                                            </p>
                                            <p className="mt-1 text-xl font-bold text-text-primary tabular-nums">
                                                {analytics.shop.impressions.toLocaleString(
                                                    "id-ID",
                                                )}
                                            </p>
                                            <p className="text-[10px] text-text-muted tabular-nums">
                                                CTR {analytics.shop.ctr_pct}%
                                            </p>
                                        </div>
                                        <div className="rounded-xl border border-border-subtle bg-surface-muted/40 p-3">
                                            <p className="text-[11px] text-text-muted">
                                                Kunjungan Produk
                                            </p>
                                            <p className="mt-1 text-xl font-bold text-text-primary tabular-nums">
                                                {analytics.shop.page_views.toLocaleString(
                                                    "id-ID",
                                                )}
                                            </p>
                                            <p className="text-[10px] text-text-muted tabular-nums">
                                                Konversi{" "}
                                                {analytics.shop.conversion_pct}%
                                            </p>
                                        </div>
                                        <div className="rounded-xl border border-border-subtle bg-surface-muted/40 p-3">
                                            <p className="text-[11px] text-text-muted">
                                                Pesanan dan Unit
                                            </p>
                                            <p className="mt-1 text-xl font-bold text-text-primary tabular-nums">
                                                {analytics.shop.orders} order
                                            </p>
                                            <p className="text-[10px] text-text-muted tabular-nums">
                                                {analytics.shop.units_sold} pcs
                                                terjual
                                            </p>
                                        </div>
                                        <div className="rounded-xl border border-border-subtle bg-surface-muted/40 p-3">
                                            <p className="text-[11px] text-text-muted">
                                                Sumber Trafik Terbesar
                                            </p>
                                            <p className="mt-1 text-xs font-semibold text-navy tabular-nums">
                                                LIVE:{" "}
                                                {analytics.shop.impressions_by_source.LIVE.toLocaleString(
                                                    "id-ID",
                                                )}
                                            </p>
                                            <p className="text-[10px] text-text-muted tabular-nums">
                                                Video:{" "}
                                                {analytics.shop.impressions_by_source.VIDEO.toLocaleString(
                                                    "id-ID",
                                                )}{" "}
                                                · Kartu:{" "}
                                                {analytics.shop.impressions_by_source.PRODUCT_CARD.toLocaleString(
                                                    "id-ID",
                                                )}
                                            </p>
                                        </div>
                                        {canViewFinancials ? (
                                            <div className="rounded-xl border border-indigo-200 bg-indigo-50/40 p-3">
                                                <p className="text-[11px] font-medium text-navy">
                                                    GMV Toko TikTok
                                                </p>
                                                <p className="mt-1 text-xl font-bold text-navy tabular-nums">
                                                    {formatRupiahCompact(
                                                        analytics.shop.gmv ?? 0,
                                                    )}
                                                </p>
                                                <p className="text-[10px] text-text-muted tabular-nums">
                                                    AOV{" "}
                                                    {formatRupiahCompact(
                                                        analytics.shop
                                                            .avg_order_value ??
                                                            0,
                                                    )}
                                                </p>
                                            </div>
                                        ) : (
                                            <div className="rounded-xl border border-border-subtle bg-surface-muted/40 p-3">
                                                <p className="text-[11px] text-text-muted">
                                                    Retur dan Batal
                                                </p>
                                                <p className="mt-1 text-xl font-bold text-text-primary tabular-nums">
                                                    {
                                                        analytics.shop
                                                            .cancellations_and_returns
                                                    }
                                                </p>
                                                <p className="text-[10px] text-text-muted">
                                                    {analyticsDays} hari
                                                    terakhir
                                                </p>
                                            </div>
                                        )}
                                    </div>

                                    {/* Hasil Diagnosis AI */}
                                    {diagnosis && (
                                        <div className="space-y-3 rounded-xl border border-indigo-200 bg-indigo-50/35 p-4 text-xs">
                                            <div className="flex items-center justify-between gap-2">
                                                <p className="inline-flex items-center gap-1.5 font-semibold text-navy">
                                                    <Sparkles className="h-4 w-4" />
                                                    {diagnosis.headline}
                                                </p>
                                                <span className="rounded bg-white px-2 py-0.5 text-[10px] font-medium text-text-muted">
                                                    {diagnosis.provider ===
                                                    "gemini"
                                                        ? "Gemini AI"
                                                        : "Analisis Sistem"}
                                                </span>
                                            </div>
                                            <div className="grid grid-cols-1 gap-3 md:grid-cols-3">
                                                <div className="rounded-lg bg-surface p-3">
                                                    <p className="text-[11px] font-semibold text-emerald-700">
                                                        Sudah Baik
                                                    </p>
                                                    <ul className="mt-1 list-disc space-y-1 pl-4 text-[11px] text-text-primary">
                                                        {diagnosis.strengths.map(
                                                            (s, i) => (
                                                                <li key={i}>
                                                                    {s}
                                                                </li>
                                                            ),
                                                        )}
                                                    </ul>
                                                </div>
                                                <div className="rounded-lg bg-surface p-3">
                                                    <p className="text-[11px] font-semibold text-amber-800">
                                                        Hambatan Utama
                                                    </p>
                                                    <ul className="mt-1 list-disc space-y-1 pl-4 text-[11px] text-text-primary">
                                                        {diagnosis.bottlenecks.map(
                                                            (b, i) => (
                                                                <li key={i}>
                                                                    {b}
                                                                </li>
                                                            ),
                                                        )}
                                                    </ul>
                                                </div>
                                                <div className="rounded-lg bg-surface p-3">
                                                    <p className="text-[11px] font-semibold text-navy">
                                                        Langkah Aksi Disarankan
                                                    </p>
                                                    <ul className="mt-1 list-disc space-y-1 pl-4 text-[11px] text-text-primary">
                                                        {diagnosis.action_plan.map(
                                                            (a, i) => (
                                                                <li key={i}>
                                                                    {a}
                                                                </li>
                                                            ),
                                                        )}
                                                    </ul>
                                                </div>
                                            </div>
                                        </div>
                                    )}

                                    {/* Tabel Produk dan Bestselling */}
                                    <div className="overflow-x-auto rounded-xl border border-border-subtle">
                                        <table className="w-full text-left text-xs">
                                            <thead className="border-b border-border-subtle bg-surface-muted/60 text-[11px] font-semibold text-text-muted">
                                                <tr>
                                                    <th className="px-4 py-2.5">
                                                        Produk TikTok Shop
                                                    </th>
                                                    <th className="px-4 py-2.5">
                                                        CTR Klik
                                                    </th>
                                                    <th className="px-4 py-2.5">
                                                        Order / Unit
                                                    </th>
                                                    {canViewFinancials && (
                                                        <th className="px-4 py-2.5 text-right">
                                                            GMV
                                                        </th>
                                                    )}
                                                    <th className="px-4 py-2.5">
                                                        Diagnosis
                                                    </th>
                                                    <th className="px-4 py-2.5 text-right">
                                                        Aksi
                                                    </th>
                                                </tr>
                                            </thead>
                                            <tbody className="divide-y divide-border-subtle">
                                                {analytics.products.length ===
                                                0 ? (
                                                    <tr>
                                                        <td
                                                            colSpan={
                                                                canViewFinancials
                                                                    ? 6
                                                                    : 5
                                                            }
                                                            className="px-4 py-8 text-center text-text-muted"
                                                        >
                                                            Belum ada transaksi
                                                            produk pada rentang{" "}
                                                            {analyticsDays} hari
                                                            ini.
                                                        </td>
                                                    </tr>
                                                ) : (
                                                    analytics.products.map(
                                                        (p) => (
                                                            <tr
                                                                key={
                                                                    p.product_id
                                                                }
                                                                className="hover:bg-surface-muted/30"
                                                            >
                                                                <td className="px-4 py-2.5">
                                                                    <p className="max-w-xs truncate font-semibold text-text-primary">
                                                                        {
                                                                            p.title
                                                                        }
                                                                    </p>
                                                                    <p className="text-[10px] text-text-muted">
                                                                        {p.sku
                                                                            ? `SKU ${p.sku}`
                                                                            : `ID ${p.product_id}`}
                                                                        {p.stock !==
                                                                        null
                                                                            ? ` · Stok ${p.stock}`
                                                                            : ""}
                                                                    </p>
                                                                </td>
                                                                <td className="px-4 py-2.5 font-semibold text-navy tabular-nums">
                                                                    {
                                                                        p.click_through_rate_pct
                                                                    }
                                                                    %
                                                                </td>
                                                                <td className="px-4 py-2.5 tabular-nums">
                                                                    {p.orders}{" "}
                                                                    order ·{" "}
                                                                    {
                                                                        p.units_sold
                                                                    }{" "}
                                                                    pcs
                                                                </td>
                                                                {canViewFinancials && (
                                                                    <td className="px-4 py-2.5 text-right font-semibold text-navy tabular-nums">
                                                                        {formatRupiahCompact(
                                                                            p.gmv ??
                                                                                0,
                                                                        )}
                                                                    </td>
                                                                )}
                                                                <td className="px-4 py-2.5">
                                                                    <span
                                                                        className={`inline-flex rounded-full border px-2 py-0.5 text-[10px] font-semibold ${INSIGHT_BADGE[p.insight_tag] ?? INSIGHT_BADGE.sehat}`}
                                                                    >
                                                                        {
                                                                            p.insight_label
                                                                        }
                                                                    </span>
                                                                </td>
                                                                <td className="px-4 py-2.5 text-right">
                                                                    <button
                                                                        type="button"
                                                                        onClick={() => {
                                                                            setSelectedProductId(
                                                                                p.product_id,
                                                                            );
                                                                            setActiveTab(
                                                                                "editor",
                                                                            );
                                                                        }}
                                                                        className="rounded-lg border border-border-subtle px-2.5 py-1 text-[11px] font-medium text-navy hover:bg-indigo-50"
                                                                    >
                                                                        Poles
                                                                        Produk
                                                                    </button>
                                                                </td>
                                                            </tr>
                                                        ),
                                                    )
                                                )}
                                            </tbody>
                                        </table>
                                    </div>
                                </>
                            ) : (
                                <p className="py-8 text-center text-xs text-text-muted">
                                    {analytics?.message ??
                                        "Belum ada data analitik TikTok Shop."}
                                </p>
                            )}
                        </div>
                    )}

                    {/* ================ 3. RETUR DAN REFUND -> QC ================ */}
                    {activeTab === "returns" && (
                        <div className="space-y-4">
                            <div className="flex flex-wrap items-center justify-between gap-2">
                                <div className="flex items-center gap-1.5">
                                    {([30, 90] as const).map((d) => (
                                        <button
                                            key={d}
                                            type="button"
                                            onClick={() => setReturnDays(d)}
                                            className={`rounded-full border px-3 py-1 text-xs font-medium ${
                                                returnDays === d
                                                    ? "border-navy bg-navy text-white"
                                                    : "border-border-subtle bg-surface text-text-primary hover:bg-surface-muted"
                                            }`}
                                        >
                                            {d} Hari Terakhir
                                        </button>
                                    ))}
                                </div>

                                <div className="flex items-center gap-2">
                                    <Link
                                        href="/agen/qc"
                                        className="inline-flex h-9 items-center gap-1 rounded-xl border border-border-subtle px-3 text-xs font-semibold text-navy hover:bg-indigo-50"
                                    >
                                        Buka Modul QC
                                        <ExternalLink className="h-3.5 w-3.5" />
                                    </Link>
                                    <button
                                        type="button"
                                        onClick={() =>
                                            void handleSyncReturnsToQc()
                                        }
                                        disabled={syncingQc}
                                        className="inline-flex h-9 items-center gap-1.5 rounded-xl bg-navy px-4 text-xs font-semibold text-white hover:bg-navy-hover disabled:opacity-60"
                                    >
                                        {syncingQc ? (
                                            <Loader2 className="h-3.5 w-3.5 animate-spin" />
                                        ) : (
                                            <RotateCcw className="h-3.5 w-3.5" />
                                        )}
                                        Sinkron ke QC dan Komplain
                                    </button>
                                </div>
                            </div>

                            {returnsLoading ? (
                                <div className="flex items-center justify-center gap-2 py-10 text-xs text-text-muted">
                                    <Loader2 className="h-4 w-4 animate-spin text-navy" />
                                    Menarik data retur dan pembatalan dari
                                    TikTok Shop...
                                </div>
                            ) : returns.length === 0 ? (
                                <div className="rounded-xl border border-dashed border-border-subtle py-10 text-center">
                                    <CheckCircle2 className="mx-auto h-6 w-6 text-emerald-600" />
                                    <p className="mt-2 text-xs font-medium text-text-primary">
                                        {returnsMessage ??
                                            "Tidak ada retur atau pembatalan TikTok pada periode ini."}
                                    </p>
                                </div>
                            ) : (
                                <div className="space-y-2.5">
                                    {returns.map((item) => (
                                        <div
                                            key={`${item.kind}-${item.external_id}`}
                                            className="flex flex-col gap-2.5 rounded-xl border border-border-subtle bg-surface p-3.5 sm:flex-row sm:items-center sm:justify-between sm:gap-3"
                                        >
                                            <div className="min-w-0 flex-1">
                                                <div className="flex flex-wrap items-center gap-1.5">
                                                    <span
                                                        className={`rounded-full px-2 py-0.5 text-[10px] font-semibold ${
                                                            item.kind ===
                                                            "return"
                                                                ? "bg-rose-50 text-rose-700"
                                                                : "bg-amber-50 text-amber-800"
                                                        }`}
                                                    >
                                                        {item.kind === "return"
                                                            ? "Retur / Refund"
                                                            : "Pembatalan"}
                                                    </span>
                                                    <span className="text-xs font-semibold text-text-primary">
                                                        Order #{item.order_id}
                                                    </span>
                                                    <span className="rounded bg-surface-muted px-2 py-0.5 text-[10px] font-medium text-text-muted">
                                                        {item.status}
                                                    </span>
                                                    {item.synced_to_qc && (
                                                        <span className="inline-flex items-center gap-1 rounded bg-emerald-50 px-2 py-0.5 text-[10px] font-semibold text-emerald-700">
                                                            <CheckCircle2 className="h-3 w-3" />
                                                            Sudah di QC
                                                        </span>
                                                    )}
                                                </div>
                                                <p className="mt-1 text-xs font-medium text-text-primary">
                                                    {item.product_name} (×
                                                    {item.quantity})
                                                </p>
                                                <p className="mt-0.5 text-[11px] text-text-muted">
                                                    Alasan: {item.reason_text} ·{" "}
                                                    {formatDateTime(
                                                        item.created_at,
                                                    )}
                                                </p>
                                            </div>
                                            <div className="flex flex-wrap items-center gap-2">
                                                {canViewFinancials &&
                                                    item.refund_amount !==
                                                        null &&
                                                    item.refund_amount > 0 && (
                                                        <p className="text-xs font-bold text-navy tabular-nums">
                                                            {formatRupiahCompact(
                                                                item.refund_amount,
                                                            )}
                                                        </p>
                                                    )}
                                                {canManage &&
                                                    ![
                                                        "COMPLETED",
                                                        "CANCELLED",
                                                        "CLOSED",
                                                        "RETURN_OR_REFUND_REQUEST_COMPLETE",
                                                        "CANCELLATION_REQUEST_COMPLETE",
                                                    ].includes(item.status) && (
                                                        <div className="flex items-center gap-1.5">
                                                            <button
                                                                type="button"
                                                                disabled={
                                                                    reviewingKey ===
                                                                    `${item.kind}-${item.external_id}`
                                                                }
                                                                onClick={() =>
                                                                    void handleReviewReturnOrCancel(
                                                                        item,
                                                                        "approve",
                                                                    )
                                                                }
                                                                className="inline-flex h-8 items-center gap-1 rounded-lg bg-emerald-700 px-2.5 text-[11px] font-semibold text-white hover:bg-emerald-800 disabled:opacity-50"
                                                            >
                                                                <Check className="h-3 w-3" />
                                                                Setujui
                                                            </button>
                                                            <button
                                                                type="button"
                                                                disabled={
                                                                    reviewingKey ===
                                                                    `${item.kind}-${item.external_id}`
                                                                }
                                                                onClick={() => {
                                                                    const k = `${item.kind}-${item.external_id}`;
                                                                    setRejectTargetKey(
                                                                        rejectTargetKey ===
                                                                            k
                                                                            ? null
                                                                            : k,
                                                                    );
                                                                    setRejectReason(
                                                                        item.kind ===
                                                                            "return"
                                                                            ? "seller_reject_apply_package_has_been_delivered"
                                                                            : "seller_reject_apply_package_has_been_packed",
                                                                    );
                                                                }}
                                                                className="inline-flex h-8 items-center gap-1 rounded-lg border border-rose-200 bg-rose-50 px-2.5 text-[11px] font-semibold text-rose-700 hover:bg-rose-100 disabled:opacity-50"
                                                            >
                                                                <X className="h-3 w-3" />
                                                                Tolak
                                                            </button>
                                                        </div>
                                                    )}
                                            </div>
                                            {rejectTargetKey ===
                                                `${item.kind}-${item.external_id}` && (
                                                <div className="mt-2.5 flex w-full flex-wrap items-center gap-2 border-t border-border-subtle pt-2.5">
                                                    <select
                                                        value={rejectReason}
                                                        onChange={(e) =>
                                                            setRejectReason(
                                                                e.target.value,
                                                            )
                                                        }
                                                        className="h-8 rounded-lg border border-border-subtle bg-surface px-2.5 text-xs outline-none focus:border-navy"
                                                    >
                                                        {item.kind ===
                                                        "return" ? (
                                                            <>
                                                                <option value="seller_reject_apply_package_has_been_delivered">
                                                                    Paket sudah
                                                                    diterima
                                                                    sesuai
                                                                    pesanan
                                                                </option>
                                                                <option value="seller_reject_apply_product_not_eligible">
                                                                    Produk sudah
                                                                    dibuka /
                                                                    tidak
                                                                    memenuhi
                                                                    syarat retur
                                                                </option>
                                                                <option value="seller_reject_apply_buyer_fault">
                                                                    Kesalahan
                                                                    pemesanan
                                                                    pembeli
                                                                </option>
                                                            </>
                                                        ) : (
                                                            <>
                                                                <option value="seller_reject_apply_package_has_been_packed">
                                                                    Paket sudah
                                                                    dikemas dan
                                                                    siap serah
                                                                    kurir
                                                                </option>
                                                                <option value="seller_reject_apply_package_has_been_shipped">
                                                                    Paket sudah
                                                                    dikirim ke
                                                                    kurir
                                                                </option>
                                                            </>
                                                        )}
                                                    </select>
                                                    <input
                                                        type="text"
                                                        value={rejectComment}
                                                        onChange={(e) =>
                                                            setRejectComment(
                                                                e.target.value,
                                                            )
                                                        }
                                                        placeholder="Catatan bukti untuk TikTok Shop (opsional)"
                                                        className="h-8 min-w-[200px] flex-1 rounded-lg border border-border-subtle bg-surface px-2.5 text-xs outline-none focus:border-navy"
                                                    />
                                                    <button
                                                        type="button"
                                                        disabled={
                                                            reviewingKey ===
                                                            `${item.kind}-${item.external_id}`
                                                        }
                                                        onClick={() =>
                                                            void handleReviewReturnOrCancel(
                                                                item,
                                                                "reject",
                                                            )
                                                        }
                                                        className="inline-flex h-8 items-center gap-1 rounded-lg bg-rose-700 px-3 text-xs font-semibold text-white hover:bg-rose-800 disabled:opacity-50"
                                                    >
                                                        Konfirmasi Tolak
                                                    </button>
                                                </div>
                                            )}
                                        </div>
                                    ))}
                                </div>
                            )}
                        </div>
                    )}

                    {/* ================ 4. PANTAUAN KONTEN KREATOR & SAMPEL ================ */}
                    {activeTab === "content" && (
                        <div className="space-y-4">
                            <div className="flex flex-wrap items-center justify-between gap-2">
                                <p className="text-xs text-text-muted">
                                    Pantau sampel kreator yang belum mengunggah
                                    video promosi dan kirim pengingat ke grup
                                    Asisten Junso atau DM TikTok.
                                </p>
                                <div className="flex items-center gap-2">
                                    <button
                                        type="button"
                                        onClick={() =>
                                            void loadCreatorContent()
                                        }
                                        className="inline-flex h-9 items-center gap-1.5 rounded-xl border border-border-subtle px-3 text-xs font-medium text-text-primary hover:bg-surface-muted"
                                    >
                                        <RefreshCw
                                            className={`h-3.5 w-3.5 ${contentLoading ? "animate-spin" : ""}`}
                                        />
                                        Muat Ulang
                                    </button>
                                    <button
                                        type="button"
                                        onClick={() =>
                                            void handleSendReminderToGroup()
                                        }
                                        disabled={remindingGroup}
                                        className="inline-flex h-9 items-center gap-1.5 rounded-xl bg-navy px-4 text-xs font-semibold text-white hover:bg-navy-hover disabled:opacity-60"
                                    >
                                        {remindingGroup ? (
                                            <Loader2 className="h-3.5 w-3.5 animate-spin" />
                                        ) : (
                                            <Bell className="h-3.5 w-3.5" />
                                        )}
                                        Kirim Pengingat ke Asisten Junso
                                    </button>
                                </div>
                            </div>

                            {contentLoading ? (
                                <div className="flex items-center justify-center gap-2 py-10 text-xs text-text-muted">
                                    <Loader2 className="h-4 w-4 animate-spin text-navy" />
                                    Mencocokkan sampel kreator dengan video
                                    TikTok...
                                </div>
                            ) : contentData ? (
                                <>
                                    <div className="grid grid-cols-2 gap-2.5 sm:grid-cols-3 lg:grid-cols-5">
                                        <div className="rounded-xl border border-rose-200 bg-rose-50/50 p-3">
                                            <p className="text-[10px] font-semibold text-rose-700">
                                                Belum Upload Video
                                            </p>
                                            <p className="mt-1 text-xl font-bold text-rose-800 tabular-nums">
                                                {
                                                    contentData.summary
                                                        .content_pending
                                                }
                                            </p>
                                            <p className="text-[10px] text-rose-700/80">
                                                {
                                                    contentData.summary
                                                        .overdue_content
                                                }{" "}
                                                lewat 7 hari
                                            </p>
                                        </div>
                                        <div className="rounded-xl border border-amber-200 bg-amber-50/50 p-3">
                                            <p className="text-[10px] font-semibold text-amber-800">
                                                Menunggu Setuju
                                            </p>
                                            <p className="mt-1 text-xl font-bold text-amber-900 tabular-nums">
                                                {
                                                    contentData.summary
                                                        .awaiting_approval
                                                }
                                            </p>
                                        </div>
                                        <div className="rounded-xl border border-sky-200 bg-sky-50/50 p-3">
                                            <p className="text-[10px] font-semibold text-sky-800">
                                                Siap Kirim
                                            </p>
                                            <p className="mt-1 text-xl font-bold text-sky-900 tabular-nums">
                                                {
                                                    contentData.summary
                                                        .awaiting_shipment
                                                }
                                            </p>
                                        </div>
                                        <div className="rounded-xl border border-indigo-200 bg-indigo-50/50 p-3">
                                            <p className="text-[10px] font-semibold text-navy">
                                                Dalam Pengiriman
                                            </p>
                                            <p className="mt-1 text-xl font-bold text-navy tabular-nums">
                                                {
                                                    contentData.summary
                                                        .shipped_in_transit
                                                }
                                            </p>
                                        </div>
                                        <div className="rounded-xl border border-emerald-200 bg-emerald-50/50 p-3">
                                            <p className="text-[10px] font-semibold text-emerald-700">
                                                Sudah Tayang / Selesai
                                            </p>
                                            <p className="mt-1 text-xl font-bold text-emerald-800 tabular-nums">
                                                {contentData.summary.completed}
                                            </p>
                                        </div>
                                    </div>

                                    {contentData.items.length === 0 ? (
                                        <p className="py-8 text-center text-xs text-text-muted">
                                            Belum ada sampel kreator aktif untuk
                                            dipantau.
                                        </p>
                                    ) : (
                                        <div className="space-y-2.5">
                                            {contentData.items.map((row) => (
                                                <div
                                                    key={row.application_id}
                                                    className="flex flex-col gap-2.5 rounded-xl border border-border-subtle bg-surface p-3.5 sm:flex-row sm:items-center sm:justify-between sm:gap-3"
                                                >
                                                    <div className="min-w-0 flex-1">
                                                        <div className="flex flex-wrap items-center gap-1.5">
                                                            <p className="text-xs font-semibold text-text-primary">
                                                                {
                                                                    row.creator_username
                                                                }
                                                            </p>
                                                            <span
                                                                className={`rounded-full border px-2 py-0.5 text-[10px] font-semibold ${STAGE_BADGE[row.stage] ?? STAGE_BADGE.content_pending}`}
                                                            >
                                                                {
                                                                    row.stage_label
                                                                }
                                                            </span>
                                                            {row.overdue && (
                                                                <span className="rounded bg-rose-600 px-1.5 py-0.5 text-[10px] font-bold text-white">
                                                                    Lewat{" "}
                                                                    {
                                                                        row.days_waiting
                                                                    }{" "}
                                                                    hari
                                                                </span>
                                                            )}
                                                        </div>
                                                        <p className="mt-1 text-xs text-text-primary">
                                                            {row.product_title}
                                                        </p>
                                                        <p className="mt-0.5 text-[11px] text-text-muted tabular-nums">
                                                            {row.creator_followers.toLocaleString(
                                                                "id-ID",
                                                            )}{" "}
                                                            followers ·{" "}
                                                            {
                                                                row.matched_videos_count
                                                            }{" "}
                                                            video terdeteksi ·{" "}
                                                            {row.days_waiting}{" "}
                                                            hari sejak pengajuan
                                                        </p>
                                                    </div>

                                                    <div className="flex flex-wrap items-center gap-1.5">
                                                        {row.latest_video_url && (
                                                            <a
                                                                href={
                                                                    row.latest_video_url
                                                                }
                                                                target="_blank"
                                                                rel="noreferrer"
                                                                className="inline-flex h-8 items-center gap-1 rounded-lg border border-emerald-200 bg-emerald-50 px-2.5 text-[11px] font-semibold text-emerald-700 hover:bg-emerald-100"
                                                            >
                                                                <ExternalLink className="h-3 w-3" />
                                                                Lihat Video
                                                            </a>
                                                        )}
                                                        <button
                                                            type="button"
                                                            onClick={() => {
                                                                void navigator.clipboard.writeText(
                                                                    row.recommended_reminder_text,
                                                                );
                                                                setCopiedAppId(
                                                                    row.application_id,
                                                                );
                                                                setTimeout(
                                                                    () =>
                                                                        setCopiedAppId(
                                                                            null,
                                                                        ),
                                                                    2000,
                                                                );
                                                            }}
                                                            className="inline-flex h-8 items-center gap-1 rounded-lg border border-border-subtle px-2.5 text-[11px] font-medium text-text-primary hover:bg-surface-muted"
                                                        >
                                                            {copiedAppId ===
                                                            row.application_id ? (
                                                                <Check className="h-3 w-3 text-emerald-600" />
                                                            ) : (
                                                                <Copy className="h-3 w-3" />
                                                            )}
                                                            {copiedAppId ===
                                                            row.application_id
                                                                ? "Tersalin"
                                                                : "Salin Teks"}
                                                        </button>
                                                        {onOpenCreatorInbox && (
                                                            <button
                                                                type="button"
                                                                onClick={() =>
                                                                    onOpenCreatorInbox(
                                                                        row.creator_open_id ||
                                                                            row.creator_username,
                                                                    )
                                                                }
                                                                className="inline-flex h-8 items-center gap-1 rounded-lg bg-navy px-2.5 text-[11px] font-semibold text-white hover:bg-navy-hover"
                                                            >
                                                                <MessageSquare className="h-3 w-3" />
                                                                Ingatkan DM
                                                            </button>
                                                        )}
                                                    </div>
                                                </div>
                                            ))}
                                        </div>
                                    )}
                                </>
                            ) : (
                                <p className="py-8 text-center text-xs text-text-muted">
                                    Gagal memuat pantauan konten kreator.
                                </p>
                            )}
                        </div>
                    )}
                </div>
            )}
        </div>
    );
}
