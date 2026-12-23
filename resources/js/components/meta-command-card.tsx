import { Link } from "@inertiajs/react";
import {
    Activity,
    BarChart3,
    CheckCircle2,
    ChevronDown,
    ChevronUp,
    ExternalLink,
    EyeOff,
    Globe,
    Loader2,
    Megaphone,
    MessageCircle,
    MessageSquare,
    Pause,
    Play,
    RefreshCw,
    Send,
    Settings,
    Sparkles,
    UserPlus,
    X,
} from "lucide-react";
import { useCallback, useEffect, useMemo, useState } from "react";
import { formatDateTime, formatRupiahCompact } from "@/lib/format";
import { csrfHeaders } from "@/lib/instant-chat";

export type MetaSuiteDashboardData = {
    connected: boolean;
    meta_connected: boolean;
    meta_configured: boolean;
    page_name: string | null;
    ig_username: string | null;
    threads_connected: boolean;
    threads_username: string | null;
    ads_ready: boolean;
    ad_account_id: string | null;
    capi_enabled: boolean;
    capi_sent_30d: number;
    can_view_financials: boolean;
    scopes: {
        publish: boolean;
        insights: boolean;
        comments: boolean;
        messages: boolean;
        ads: boolean;
    };
    kpis: {
        posts_count: number;
        views_total: number;
        likes_total: number;
        comments_total: number;
        ads_clicks: number;
        ads_spend_30d: number | null;
        ads_roas_30d: number | null;
        capi_events_30d: number;
    };
    recent_posts: Array<{
        id: number;
        platform: string;
        title: string;
        url: string | null;
        views: number;
        likes: number;
        comments: number;
        posted_at: string | null;
    }>;
};

type MetaTabKey = "analytics" | "comments" | "inbox" | "ads" | "capi";

type MetaAnalyticsData = {
    ok: boolean;
    connected: boolean;
    days: number;
    ig_profile: {
        username: string;
        followers: number;
        media_count: number;
        avatar_url: string | null;
    } | null;
    fb_profile: { name: string; followers: number; fans: number } | null;
    threads_username: string | null;
    ig_insights: {
        reach: number;
        profile_views: number;
        accounts_engaged: number;
    };
    top_posts: Array<{
        id: number;
        platform: string;
        title: string;
        url: string | null;
        views: number;
        likes: number;
        comments: number;
        shares: number;
        engagement_rate_pct: number;
        posted_at: string | null;
    }>;
    message: string;
};

type MetaCommentItem = {
    comment_id: string;
    platform: "instagram" | "facebook";
    post_id: string;
    post_caption: string;
    post_url: string;
    author_name: string;
    text: string;
    like_count: number;
    is_hidden: boolean;
    created_at: string | null;
};

type MetaConversationItem = {
    conversation_id: string;
    platform: "instagram" | "messenger";
    recipient_id: string;
    sender_name: string;
    sender_username: string | null;
    unread_count: number;
    last_message_preview: string;
    updated_at: string | null;
};

type MetaChatMessage = {
    message_id: string;
    sender_role: "SELLER" | "CUSTOMER";
    sender_name: string;
    content: string;
    sent_at: string | null;
};

type MetaAdsData = {
    ok: boolean;
    configured: boolean;
    message: string;
    days: number;
    can_view_financials: boolean;
    summary: {
        impressions: number;
        reach: number;
        clicks: number;
        ctr: number;
        frequency: number;
        purchases: number;
        spend: number | null;
        cpc: number | null;
        cpm: number | null;
        cpa: number | null;
        purchase_value: number | null;
        roas: number | null;
        web_revenue_compare: number | null;
    } | null;
    campaigns: Array<{
        id: string;
        name: string;
        status: string;
        effective_status: string;
        objective: string;
        daily_budget: number | null;
        impressions: number;
        clicks: number;
        ctr: number;
        frequency: number;
        purchases: number;
        spend: number | null;
        purchase_value: number | null;
        roas: number | null;
    }>;
};

type MetaCapiStatus = {
    pixel_id: string | null;
    token_set: boolean;
    enabled: boolean;
    test_event_code: string | null;
    sent_30d: number;
    failed_30d: number;
    last_sent_at: string | null;
    recent_logs: Array<{
        id: number;
        external_id: string;
        status: string;
        message: string;
        created_at: string | null;
    }>;
};

const META_TABS: Array<{
    key: MetaTabKey;
    label: string;
    sub: string;
    icon: typeof BarChart3;
}> = [
    {
        key: "analytics",
        label: "Analitik dan Feed",
        sub: "IG, FB, Threads + AI",
        icon: BarChart3,
    },
    {
        key: "comments",
        label: "Komentar IG dan FB",
        sub: "Balas AI dan hide spam",
        icon: MessageCircle,
    },
    {
        key: "inbox",
        label: "Inbox DM Meta",
        sub: "IG DM dan Messenger",
        icon: MessageSquare,
    },
    {
        key: "ads",
        label: "Meta Ads",
        sub: "Kampanye dan ROAS",
        icon: Megaphone,
    },
    {
        key: "capi",
        label: "Pixel CAPI junso.id",
        sub: "Event konversi server",
        icon: Activity,
    },
];

export function MetaCommandCard({
    data,
    canManageSettings = false,
    canManageCapi = false,
    canToggleCampaign = false,
}: {
    data: MetaSuiteDashboardData;
    canManageSettings?: boolean;
    canManageCapi?: boolean;
    canToggleCampaign?: boolean;
}) {
    const [panelOpen, setPanelOpen] = useState(false);
    const [activeTab, setActiveTab] = useState<MetaTabKey>("analytics");
    const [banner, setBanner] = useState<{
        tone: "success" | "error";
        text: string;
    } | null>(null);

    // Tab 1: Analytics & Feed
    const [analyticsDays, setAnalyticsDays] = useState<7 | 14 | 30>(30);
    const [analytics, setAnalytics] = useState<MetaAnalyticsData | null>(null);
    const [analyticsLoading, setAnalyticsLoading] = useState(false);
    const [syncingFeeds, setSyncingFeeds] = useState(false);
    const [contentDiag, setContentDiag] = useState<{
        provider: string;
        headline: string;
        strengths: string[];
        bottlenecks: string[];
        content_ideas: string[];
    } | null>(null);
    const [diagnosingContent, setDiagnosingContent] = useState(false);

    // Tab 2: Comments
    const [commentPlatform, setCommentPlatform] = useState<
        "all" | "instagram" | "facebook"
    >("all");
    const [comments, setComments] = useState<MetaCommentItem[]>([]);
    const [commentsLoading, setCommentsLoading] = useState(false);
    const [commentsMsg, setCommentsMsg] = useState<string | null>(null);
    const [replyDrafts, setReplyDrafts] = useState<Record<string, string>>({});
    const [commentBusyId, setCommentBusyId] = useState<string | null>(null);

    // Tab 3: Inbox DM
    const [inboxPlatform, setInboxPlatform] = useState<
        "all" | "instagram" | "messenger"
    >("all");
    const [conversations, setConversations] = useState<MetaConversationItem[]>(
        [],
    );
    const [inboxLoading, setInboxLoading] = useState(false);
    const [inboxMsg, setInboxMsg] = useState<string | null>(null);
    const [selectedConvId, setSelectedConvId] = useState<string | null>(null);
    const [messages, setMessages] = useState<MetaChatMessage[]>([]);
    const [messagesLoading, setMessagesLoading] = useState(false);
    const [dmText, setDmText] = useState("");
    const [sendingDm, setSendingDm] = useState(false);
    const [draftingDm, setDraftingDm] = useState(false);
    const [savingCustomer, setSavingCustomer] = useState(false);

    // Tab 4: Meta Ads
    const [adsDays, setAdsDays] = useState<7 | 14 | 30>(30);
    const [adsData, setAdsData] = useState<MetaAdsData | null>(null);
    const [adsLoading, setAdsLoading] = useState(false);
    const [togglingCampId, setTogglingCampId] = useState<string | null>(null);
    const [adsDiag, setAdsDiag] = useState<{
        provider: string;
        headline: string;
        strengths: string[];
        warnings: string[];
        action_plan: string[];
    } | null>(null);
    const [diagnosingAds, setDiagnosingAds] = useState(false);

    // Tab 5: Meta CAPI
    const [capiStatus, setCapiStatus] = useState<MetaCapiStatus | null>(null);
    const [capiLoading, setCapiLoading] = useState(false);
    const [capiBusy, setCapiBusy] = useState(false);

    const flash = useCallback((tone: "success" | "error", text: string) => {
        setBanner({ tone, text });
    }, []);

    const openTab = (tab: MetaTabKey) => {
        if (panelOpen && activeTab === tab) {
            setPanelOpen(false);
            return;
        }
        setActiveTab(tab);
        setPanelOpen(true);
    };

    const loadAnalytics = useCallback(async (days: number) => {
        setAnalyticsLoading(true);
        try {
            const res = await fetch(`/meta-suite/analytics?days=${days}`, {
                headers: { Accept: "application/json" },
            });
            setAnalytics((await res.json()) as MetaAnalyticsData);
        } catch {
            setAnalytics(null);
        } finally {
            setAnalyticsLoading(false);
        }
    }, []);

    const loadComments = useCallback(async (plat: string) => {
        setCommentsLoading(true);
        try {
            const res = await fetch(
                `/meta-suite/comments?platform=${encodeURIComponent(plat)}`,
                { headers: { Accept: "application/json" } },
            );
            const json = await res.json();
            setComments(Array.isArray(json.items) ? json.items : []);
            setCommentsMsg(json.message ?? null);
        } catch {
            setCommentsMsg("Gagal memuat komentar Meta.");
        } finally {
            setCommentsLoading(false);
        }
    }, []);

    const loadInbox = useCallback(async (plat: string) => {
        setInboxLoading(true);
        try {
            const res = await fetch(
                `/meta-suite/inbox/conversations?platform=${encodeURIComponent(plat)}`,
                { headers: { Accept: "application/json" } },
            );
            const json = await res.json();
            const list = Array.isArray(json.conversations)
                ? (json.conversations as MetaConversationItem[])
                : [];
            setConversations(list);
            setInboxMsg(json.message ?? null);
            setSelectedConvId((prev) =>
                prev && list.some((c) => c.conversation_id === prev)
                    ? prev
                    : (list[0]?.conversation_id ?? null),
            );
        } catch {
            setInboxMsg("Gagal memuat Inbox DM Meta.");
        } finally {
            setInboxLoading(false);
        }
    }, []);

    const loadInboxMessages = useCallback(async (convId: string) => {
        setMessagesLoading(true);
        try {
            const res = await fetch(
                `/meta-suite/inbox/conversations/${encodeURIComponent(convId)}/messages`,
                { headers: { Accept: "application/json" } },
            );
            const json = await res.json();
            setMessages(Array.isArray(json.messages) ? json.messages : []);
        } catch {
            setMessages([]);
        } finally {
            setMessagesLoading(false);
        }
    }, []);

    const loadAds = useCallback(async (days: number) => {
        setAdsLoading(true);
        try {
            const res = await fetch(`/meta-suite/ads?days=${days}`, {
                headers: { Accept: "application/json" },
            });
            setAdsData((await res.json()) as MetaAdsData);
        } catch {
            setAdsData(null);
        } finally {
            setAdsLoading(false);
        }
    }, []);

    const loadCapi = useCallback(async () => {
        setCapiLoading(true);
        try {
            const res = await fetch("/meta-suite/capi/status", {
                headers: { Accept: "application/json" },
            });
            setCapiStatus((await res.json()) as MetaCapiStatus);
        } catch {
            setCapiStatus(null);
        } finally {
            setCapiLoading(false);
        }
    }, []);

    useEffect(() => {
        if (!panelOpen) return;
        if (activeTab === "analytics") void loadAnalytics(analyticsDays);
        else if (activeTab === "comments") void loadComments(commentPlatform);
        else if (activeTab === "inbox") void loadInbox(inboxPlatform);
        else if (activeTab === "ads") void loadAds(adsDays);
        else if (activeTab === "capi") void loadCapi();
    }, [
        panelOpen,
        activeTab,
        analyticsDays,
        commentPlatform,
        inboxPlatform,
        adsDays,
        loadAnalytics,
        loadComments,
        loadInbox,
        loadAds,
        loadCapi,
    ]);

    useEffect(() => {
        if (panelOpen && activeTab === "inbox" && selectedConvId) {
            void loadInboxMessages(selectedConvId);
        }
    }, [panelOpen, activeTab, selectedConvId, loadInboxMessages]);

    const activeConversation = useMemo(
        () =>
            conversations.find((c) => c.conversation_id === selectedConvId) ??
            null,
        [conversations, selectedConvId],
    );

    const handleSyncFeeds = async () => {
        setSyncingFeeds(true);
        try {
            const res = await fetch("/meta-suite/sync-feeds", {
                method: "POST",
                headers: { Accept: "application/json", ...csrfHeaders() },
            });
            const json = await res.json();
            flash(
                res.ok && json.ok ? "success" : "error",
                json.message ?? "Sinkron feed selesai.",
            );
            void loadAnalytics(analyticsDays);
        } catch {
            flash("error", "Gagal menghubungi server saat sinkron feed Meta.");
        } finally {
            setSyncingFeeds(false);
        }
    };

    const handleDiagnoseContent = async () => {
        setDiagnosingContent(true);
        try {
            const res = await fetch("/meta-suite/analytics/diagnose", {
                method: "POST",
                headers: {
                    "Content-Type": "application/json",
                    Accept: "application/json",
                    ...csrfHeaders(),
                },
                body: JSON.stringify({ days: analyticsDays }),
            });
            const json = await res.json();
            if (res.ok && json.ok && json.diagnosis) {
                setContentDiag({
                    provider: json.provider ?? "local",
                    ...json.diagnosis,
                });
            }
        } finally {
            setDiagnosingContent(false);
        }
    };

    const handleAiCommentReply = async (c: MetaCommentItem) => {
        setCommentBusyId(c.comment_id);
        try {
            const res = await fetch("/meta-suite/comments/ai-reply", {
                method: "POST",
                headers: {
                    "Content-Type": "application/json",
                    Accept: "application/json",
                    ...csrfHeaders(),
                },
                body: JSON.stringify({
                    text: c.text,
                    post_caption: c.post_caption,
                }),
            });
            const json = await res.json();
            if (res.ok && json.reply) {
                setReplyDrafts((prev) => ({
                    ...prev,
                    [c.comment_id]: String(json.reply),
                }));
            }
        } finally {
            setCommentBusyId(null);
        }
    };

    const handleSendCommentReply = async (c: MetaCommentItem) => {
        const msg = (replyDrafts[c.comment_id] ?? "").trim();
        if (!msg) return;
        setCommentBusyId(c.comment_id);
        try {
            const res = await fetch(
                `/meta-suite/comments/${encodeURIComponent(c.comment_id)}/reply`,
                {
                    method: "POST",
                    headers: {
                        "Content-Type": "application/json",
                        Accept: "application/json",
                        ...csrfHeaders(),
                    },
                    body: JSON.stringify({
                        platform: c.platform,
                        message: msg,
                    }),
                },
            );
            const json = await res.json();
            flash(
                res.ok && json.ok ? "success" : "error",
                json.message ?? "Selesai.",
            );
            if (res.ok && json.ok) {
                setReplyDrafts((prev) => ({ ...prev, [c.comment_id]: "" }));
            }
        } finally {
            setCommentBusyId(null);
        }
    };

    const handleHideComment = async (c: MetaCommentItem) => {
        setCommentBusyId(c.comment_id);
        try {
            const res = await fetch(
                `/meta-suite/comments/${encodeURIComponent(c.comment_id)}/hide`,
                {
                    method: "POST",
                    headers: {
                        "Content-Type": "application/json",
                        Accept: "application/json",
                        ...csrfHeaders(),
                    },
                    body: JSON.stringify({
                        platform: c.platform,
                        hide: !c.is_hidden,
                    }),
                },
            );
            const json = await res.json();
            flash(
                res.ok && json.ok ? "success" : "error",
                json.message ?? "Selesai.",
            );
            if (res.ok && json.ok) {
                setComments((prev) =>
                    prev.map((row) =>
                        row.comment_id === c.comment_id
                            ? { ...row, is_hidden: !c.is_hidden }
                            : row,
                    ),
                );
            }
        } finally {
            setCommentBusyId(null);
        }
    };

    const handleDraftAiDm = async () => {
        if (!activeConversation) return;
        const lastIncoming =
            [...messages]
                .reverse()
                .find((m) => m.sender_role === "CUSTOMER")?.content ||
            activeConversation.last_message_preview ||
            "Halo kak";
        setDraftingDm(true);
        try {
            const res = await fetch("/meta-suite/inbox/ai-reply", {
                method: "POST",
                headers: {
                    "Content-Type": "application/json",
                    Accept: "application/json",
                    ...csrfHeaders(),
                },
                body: JSON.stringify({
                    text: lastIncoming,
                    sender_name: activeConversation.sender_name,
                }),
            });
            const json = await res.json();
            if (res.ok && json.reply) setDmText(String(json.reply));
        } finally {
            setDraftingDm(false);
        }
    };

    const handleSendDm = async (e: React.FormEvent) => {
        e.preventDefault();
        if (!activeConversation || !dmText.trim()) return;
        setSendingDm(true);
        const text = dmText.trim();
        try {
            const res = await fetch("/meta-suite/inbox/messages/send", {
                method: "POST",
                headers: {
                    "Content-Type": "application/json",
                    Accept: "application/json",
                    ...csrfHeaders(),
                },
                body: JSON.stringify({
                    platform: activeConversation.platform,
                    recipient_id: activeConversation.recipient_id,
                    content: text,
                }),
            });
            const json = await res.json();
            if (res.ok && json.ok) {
                setDmText("");
                setMessages((prev) => [
                    ...prev,
                    {
                        message_id: json.message_id || `local_${Date.now()}`,
                        sender_role: "SELLER",
                        sender_name: data.page_name ?? "JUNSO",
                        content: text,
                        sent_at: new Date().toISOString(),
                    },
                ]);
            } else {
                flash("error", json.message ?? "Gagal mengirim DM.");
            }
        } finally {
            setSendingDm(false);
        }
    };

    const handleSaveDmToCrm = async () => {
        if (!activeConversation) return;
        setSavingCustomer(true);
        try {
            const res = await fetch("/meta-suite/inbox/save-customer", {
                method: "POST",
                headers: {
                    "Content-Type": "application/json",
                    Accept: "application/json",
                    ...csrfHeaders(),
                },
                body: JSON.stringify({
                    name: activeConversation.sender_name,
                    platform: activeConversation.platform,
                    username: activeConversation.sender_username,
                    notes: activeConversation.last_message_preview,
                }),
            });
            const json = await res.json();
            flash(
                res.ok && json.ok ? "success" : "error",
                json.message ?? "Kontak disimpan.",
            );
        } finally {
            setSavingCustomer(false);
        }
    };

    const handleToggleCampaign = async (
        campaignId: string,
        nextStatus: "ACTIVE" | "PAUSED",
    ) => {
        setTogglingCampId(campaignId);
        try {
            const res = await fetch(
                `/meta-suite/ads/campaigns/${encodeURIComponent(campaignId)}/status`,
                {
                    method: "POST",
                    headers: {
                        "Content-Type": "application/json",
                        Accept: "application/json",
                        ...csrfHeaders(),
                    },
                    body: JSON.stringify({ status: nextStatus }),
                },
            );
            const json = await res.json();
            flash(
                res.ok && json.ok ? "success" : "error",
                json.message ?? "Status kampanye diperbarui.",
            );
            if (res.ok && json.ok) void loadAds(adsDays);
        } finally {
            setTogglingCampId(null);
        }
    };

    const handleDiagnoseAds = async () => {
        setDiagnosingAds(true);
        try {
            const res = await fetch("/meta-suite/ads/diagnose", {
                method: "POST",
                headers: {
                    "Content-Type": "application/json",
                    Accept: "application/json",
                    ...csrfHeaders(),
                },
                body: JSON.stringify({ days: adsDays }),
            });
            const json = await res.json();
            if (res.ok && json.ok && json.diagnosis) {
                setAdsDiag({
                    provider: json.provider ?? "local",
                    ...json.diagnosis,
                });
            } else {
                flash("error", json.message ?? "Diagnosis iklan gagal.");
            }
        } finally {
            setDiagnosingAds(false);
        }
    };

    const handleCapiAction = async (kind: "sync" | "test") => {
        setCapiBusy(true);
        try {
            const res = await fetch(`/meta-suite/capi/${kind}`, {
                method: "POST",
                headers: {
                    "Content-Type": "application/json",
                    Accept: "application/json",
                    ...csrfHeaders(),
                },
                body: JSON.stringify({ days: 7 }),
            });
            const json = await res.json();
            flash(
                res.ok && json.ok ? "success" : "error",
                json.message ?? "Selesai.",
            );
            void loadCapi();
        } finally {
            setCapiBusy(false);
        }
    };

    return (
        <section className="overflow-hidden rounded-2xl border border-border-subtle bg-surface shadow-xs">
            {/* Header Executive */}
            <div className="flex flex-wrap items-center justify-between gap-3 border-b border-border-subtle px-5 py-4">
                <div className="flex min-w-0 items-center gap-3">
                    <span className="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-navy text-white shadow-xs">
                        <Globe className="h-5 w-5" />
                    </span>
                    <div className="min-w-0">
                        <div className="flex flex-wrap items-center gap-2">
                            <h2 className="text-[15px] font-semibold tracking-tight text-text-primary">
                                Pusat Meta (Instagram, Facebook, Threads, dan
                                Meta Ads)
                            </h2>
                            <span
                                className={`inline-flex items-center gap-1.5 rounded-full border px-2.5 py-0.5 text-[11px] font-medium ${
                                    data.meta_connected
                                        ? "border-emerald-200 bg-emerald-50 text-emerald-700"
                                        : "border-amber-200 bg-amber-50 text-amber-800"
                                }`}
                            >
                                <span
                                    className={`h-1.5 w-1.5 rounded-full ${
                                        data.meta_connected
                                            ? "bg-emerald-500"
                                            : "bg-amber-500"
                                    }`}
                                />
                                {data.meta_connected
                                    ? `${data.ig_username ? `@${data.ig_username}` : (data.page_name ?? "Terhubung")}`
                                    : "Belum Tersambung"}
                            </span>
                            {data.threads_connected && (
                                <span className="rounded-full border border-indigo-200 bg-indigo-50 px-2 py-0.5 text-[10px] font-medium text-navy">
                                    Threads @{data.threads_username ?? "aktif"}
                                </span>
                            )}
                            {data.capi_enabled && (
                                <span className="rounded-full border border-emerald-200 bg-emerald-50 px-2 py-0.5 text-[10px] font-medium text-emerald-700">
                                    Pixel CAPI Aktif
                                </span>
                            )}
                        </div>
                        <p className="mt-0.5 text-xs text-text-muted">
                            Sinkron feed organik, analitik akun dan diagnosis
                            AI, balas komentar, Inbox DM IG/Messenger, Meta Ads,
                            dan Pixel CAPI website junso.id.
                        </p>
                    </div>
                </div>

                <div className="flex flex-wrap items-center gap-2">
                    <button
                        type="button"
                        onClick={() => setPanelOpen((v) => !v)}
                        className="inline-flex h-9 items-center gap-1.5 rounded-xl bg-navy px-3.5 text-xs font-semibold text-white shadow-xs transition-colors hover:bg-navy-hover"
                    >
                        {panelOpen ? "Tutup Panel Meta" : "Buka Kontrol Meta"}
                        {panelOpen ? (
                            <ChevronUp className="h-3.5 w-3.5" />
                        ) : (
                            <ChevronDown className="h-3.5 w-3.5" />
                        )}
                    </button>
                    {canManageSettings && (
                        <Link
                            href="/settings"
                            className="inline-flex h-9 items-center gap-1.5 rounded-xl border border-border-subtle bg-surface px-3 text-xs font-semibold text-navy hover:bg-indigo-50"
                        >
                            <Settings className="h-3.5 w-3.5" />
                            Setelan Meta
                        </Link>
                    )}
                </div>
            </div>

            <div className="space-y-4 p-5">
                {/* 4 KPI Ringkas */}
                <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
                    <div className="rounded-xl border border-border-subtle/80 bg-surface-muted/40 p-3.5">
                        <p className="text-[11px] font-medium text-text-muted">
                            Konten Meta Tersinkron
                        </p>
                        <p className="mt-1.5 text-2xl font-bold text-text-primary tabular-nums">
                            {data.kpis.posts_count.toLocaleString("id-ID")}
                        </p>
                        <p className="mt-1 text-[11px] text-text-muted">
                            IG, Facebook Page, dan Threads
                        </p>
                    </div>

                    <div className="rounded-xl border border-border-subtle/80 bg-surface-muted/40 p-3.5">
                        <p className="text-[11px] font-medium text-text-muted">
                            Total Tayangan dan Interaksi
                        </p>
                        <p className="mt-1.5 text-2xl font-bold text-text-primary tabular-nums">
                            {data.kpis.views_total.toLocaleString("id-ID")}
                        </p>
                        <p className="mt-1 text-[11px] text-text-muted tabular-nums">
                            {data.kpis.likes_total.toLocaleString("id-ID")} suka
                            · {data.kpis.comments_total.toLocaleString("id-ID")}{" "}
                            komentar
                        </p>
                    </div>

                    <div className="rounded-xl border border-border-subtle/80 bg-surface-muted/40 p-3.5">
                        <p className="text-[11px] font-medium text-text-muted">
                            Meta Pixel CAPI (junso.id)
                        </p>
                        <p className="mt-1.5 text-2xl font-bold text-text-primary tabular-nums">
                            {data.kpis.capi_events_30d.toLocaleString("id-ID")}
                        </p>
                        <p className="mt-1 text-[11px] text-text-muted">
                            {data.capi_enabled
                                ? "Event Purchase terkirim (30h)"
                                : "Siap diaktifkan di Setelan API"}
                        </p>
                    </div>

                    {data.can_view_financials ? (
                        <div className="rounded-xl border border-indigo-200/80 bg-indigo-50/40 p-3.5">
                            <p className="text-[11px] font-medium text-navy">
                                Meta Ads (30 Hari)
                            </p>
                            <p className="mt-1.5 text-2xl font-bold text-navy tabular-nums">
                                {data.kpis.ads_spend_30d !== null
                                    ? formatRupiahCompact(
                                          data.kpis.ads_spend_30d,
                                      )
                                    : data.ads_ready
                                      ? "Siap Tarik"
                                      : "-"}
                            </p>
                            <p className="mt-1 text-[11px] text-text-muted tabular-nums">
                                {data.kpis.ads_roas_30d !== null
                                    ? `ROAS ${data.kpis.ads_roas_30d}x · ${data.kpis.ads_clicks} klik`
                                    : "Klik tab Meta Ads untuk pantau ROAS"}
                            </p>
                        </div>
                    ) : (
                        <div className="rounded-xl border border-border-subtle/80 bg-surface-muted/40 p-3.5">
                            <p className="text-[11px] font-medium text-text-muted">
                                Klik Iklan Meta (30 Hari)
                            </p>
                            <p className="mt-1.5 text-2xl font-bold text-text-primary tabular-nums">
                                {data.kpis.ads_clicks.toLocaleString("id-ID")}
                            </p>
                            <p className="mt-1 text-[11px] text-text-muted">
                                Performa kreatif dan CTR iklan
                            </p>
                        </div>
                    )}
                </div>

                {/* 5 Tombol Kontrol Langsung di Beranda */}
                <div className="grid grid-cols-2 gap-2 sm:grid-cols-5">
                    {META_TABS.map((tile) => {
                        const Icon = tile.icon;
                        const active = panelOpen && activeTab === tile.key;
                        return (
                            <button
                                key={tile.key}
                                type="button"
                                onClick={() => openTab(tile.key)}
                                className={`group flex flex-col justify-between rounded-xl border p-3 text-left transition-all ${
                                    active
                                        ? "border-navy bg-indigo-50/70 ring-1 ring-navy/25"
                                        : "border-border-subtle bg-surface hover:border-navy/40 hover:bg-indigo-50/30"
                                }`}
                            >
                                <span
                                    className={`inline-flex h-8 w-8 items-center justify-center rounded-lg transition-colors ${
                                        active
                                            ? "bg-navy text-white"
                                            : "bg-surface-muted text-navy group-hover:bg-navy group-hover:text-white"
                                    }`}
                                >
                                    <Icon className="h-4 w-4" />
                                </span>
                                <div className="mt-2.5">
                                    <p className="text-xs font-semibold text-text-primary">
                                        {tile.label}
                                    </p>
                                    <p className="mt-0.5 text-[10px] text-text-muted">
                                        {tile.sub}
                                    </p>
                                </div>
                            </button>
                        );
                    })}
                </div>
            </div>

            {/* Panel 5 Tab Interaktif */}
            {panelOpen && (
                <div className="border-t border-border-subtle bg-surface">
                    <div className="flex items-center gap-1 overflow-x-auto border-b border-border-subtle bg-surface-muted/40 px-4 pt-2">
                        {META_TABS.map((t) => {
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
                                    {t.label}
                                </button>
                            );
                        })}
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
                            >
                                <X className="h-3.5 w-3.5" />
                            </button>
                        </div>
                    )}

                    <div className="p-5">
                        {/* ===== TAB 1: ANALITIK & FEED ORGANIK + DIAGNOSIS AI ===== */}
                        {activeTab === "analytics" && (
                            <div className="space-y-4">
                                <div className="flex flex-wrap items-center justify-between gap-2">
                                    <div className="flex items-center gap-1.5">
                                        {([7, 14, 30] as const).map((d) => (
                                            <button
                                                key={d}
                                                type="button"
                                                onClick={() =>
                                                    setAnalyticsDays(d)
                                                }
                                                className={`rounded-full border px-3 py-1 text-xs font-medium ${
                                                    analyticsDays === d
                                                        ? "border-navy bg-navy text-white"
                                                        : "border-border-subtle bg-surface text-text-primary"
                                                }`}
                                            >
                                                {d} Hari
                                            </button>
                                        ))}
                                    </div>
                                    <div className="flex flex-wrap items-center gap-2">
                                        <button
                                            type="button"
                                            onClick={() =>
                                                void handleSyncFeeds()
                                            }
                                            disabled={syncingFeeds}
                                            className="inline-flex h-9 items-center gap-1.5 rounded-xl border border-border-subtle px-3 text-xs font-semibold text-navy hover:bg-indigo-50 disabled:opacity-50"
                                        >
                                            <RefreshCw
                                                className={`h-3.5 w-3.5 ${syncingFeeds ? "animate-spin" : ""}`}
                                            />
                                            Tarik Feed IG/FB/Threads
                                        </button>
                                        <button
                                            type="button"
                                            onClick={() =>
                                                void handleDiagnoseContent()
                                            }
                                            disabled={diagnosingContent}
                                            className="inline-flex h-9 items-center gap-1.5 rounded-xl bg-navy px-4 text-xs font-semibold text-white hover:bg-navy-hover disabled:opacity-50"
                                        >
                                            {diagnosingContent ? (
                                                <Loader2 className="h-3.5 w-3.5 animate-spin" />
                                            ) : (
                                                <Sparkles className="h-3.5 w-3.5" />
                                            )}
                                            Diagnosis AI Konten Meta
                                        </button>
                                    </div>
                                </div>

                                {analyticsLoading ? (
                                    <div className="flex items-center justify-center gap-2 py-10 text-xs text-text-muted">
                                        <Loader2 className="h-4 w-4 animate-spin text-navy" />
                                        Memuat analitik Meta...
                                    </div>
                                ) : (
                                    <>
                                        <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
                                            <div className="rounded-xl border border-border-subtle bg-surface-muted/40 p-3">
                                                <p className="text-[11px] text-text-muted">
                                                    Followers Instagram
                                                </p>
                                                <p className="mt-1 text-xl font-bold text-text-primary tabular-nums">
                                                    {(
                                                        analytics?.ig_profile
                                                            ?.followers ?? 0
                                                    ).toLocaleString("id-ID")}
                                                </p>
                                                <p className="text-[10px] text-text-muted">
                                                    {analytics?.ig_profile
                                                        ?.username ??
                                                        "Belum tersambung"}
                                                </p>
                                            </div>
                                            <div className="rounded-xl border border-border-subtle bg-surface-muted/40 p-3">
                                                <p className="text-[11px] text-text-muted">
                                                    Followers Facebook Page
                                                </p>
                                                <p className="mt-1 text-xl font-bold text-text-primary tabular-nums">
                                                    {(
                                                        analytics?.fb_profile
                                                            ?.followers ?? 0
                                                    ).toLocaleString("id-ID")}
                                                </p>
                                                <p className="text-[10px] text-text-muted">
                                                    {analytics?.fb_profile
                                                        ?.name ??
                                                        "Belum tersambung"}
                                                </p>
                                            </div>
                                            <div className="rounded-xl border border-border-subtle bg-surface-muted/40 p-3">
                                                <p className="text-[11px] text-text-muted">
                                                    Jangkauan (Reach{" "}
                                                    {analyticsDays}h)
                                                </p>
                                                <p className="mt-1 text-xl font-bold text-navy tabular-nums">
                                                    {(
                                                        analytics?.ig_insights
                                                            ?.reach ?? 0
                                                    ).toLocaleString("id-ID")}
                                                </p>
                                            </div>
                                            <div className="rounded-xl border border-border-subtle bg-surface-muted/40 p-3">
                                                <p className="text-[11px] text-text-muted">
                                                    Kunjungan Profil dan
                                                    Interaksi
                                                </p>
                                                <p className="mt-1 text-xl font-bold text-text-primary tabular-nums">
                                                    {(
                                                        analytics?.ig_insights
                                                            ?.profile_views ?? 0
                                                    ).toLocaleString("id-ID")}
                                                </p>
                                                <p className="text-[10px] text-text-muted tabular-nums">
                                                    {(
                                                        analytics?.ig_insights
                                                            ?.accounts_engaged ??
                                                        0
                                                    ).toLocaleString(
                                                        "id-ID",
                                                    )}{" "}
                                                    akun berinteraksi
                                                </p>
                                            </div>
                                        </div>

                                        {contentDiag && (
                                            <div className="space-y-2.5 rounded-xl border border-indigo-200 bg-indigo-50/35 p-4 text-xs">
                                                <p className="inline-flex items-center gap-1.5 font-semibold text-navy">
                                                    <Sparkles className="h-4 w-4" />
                                                    {contentDiag.headline}
                                                </p>
                                                <div className="grid grid-cols-1 gap-3 md:grid-cols-3">
                                                    <div className="rounded-lg bg-surface p-3">
                                                        <p className="text-[11px] font-semibold text-emerald-700">
                                                            Kekuatan
                                                        </p>
                                                        <ul className="mt-1 list-disc space-y-1 pl-4 text-[11px]">
                                                            {contentDiag.strengths.map(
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
                                                            Perlu Ditingkatkan
                                                        </p>
                                                        <ul className="mt-1 list-disc space-y-1 pl-4 text-[11px]">
                                                            {contentDiag.bottlenecks.map(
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
                                                            3 Ide Konten Meta
                                                        </p>
                                                        <ul className="mt-1 list-disc space-y-1 pl-4 text-[11px]">
                                                            {contentDiag.content_ideas.map(
                                                                (c, i) => (
                                                                    <li key={i}>
                                                                        {c}
                                                                    </li>
                                                                ),
                                                            )}
                                                        </ul>
                                                    </div>
                                                </div>
                                            </div>
                                        )}

                                        {(analytics?.top_posts?.length ?? 0) >
                                        0 ? (
                                            <div className="overflow-x-auto rounded-xl border border-border-subtle">
                                                <table className="w-full text-left text-xs">
                                                    <thead className="border-b border-border-subtle bg-surface-muted/60 text-[11px] font-semibold text-text-muted">
                                                        <tr>
                                                            <th className="px-4 py-2.5">
                                                                Konten
                                                            </th>
                                                            <th className="px-4 py-2.5">
                                                                Platform
                                                            </th>
                                                            <th className="px-4 py-2.5 text-right">
                                                                Views
                                                            </th>
                                                            <th className="px-4 py-2.5 text-right">
                                                                Like / Komentar
                                                            </th>
                                                            <th className="px-4 py-2.5 text-right">
                                                                ER
                                                            </th>
                                                        </tr>
                                                    </thead>
                                                    <tbody className="divide-y divide-border-subtle">
                                                        {analytics!.top_posts.map(
                                                            (p) => (
                                                                <tr key={p.id}>
                                                                    <td className="px-4 py-2.5">
                                                                        {p.url ? (
                                                                            <a
                                                                                href={
                                                                                    p.url
                                                                                }
                                                                                target="_blank"
                                                                                rel="noreferrer"
                                                                                className="inline-flex items-center gap-1 font-medium text-text-primary hover:text-navy hover:underline"
                                                                            >
                                                                                <span className="max-w-xs truncate">
                                                                                    {
                                                                                        p.title
                                                                                    }
                                                                                </span>
                                                                                <ExternalLink className="h-3 w-3 shrink-0" />
                                                                            </a>
                                                                        ) : (
                                                                            <span className="font-medium">
                                                                                {
                                                                                    p.title
                                                                                }
                                                                            </span>
                                                                        )}
                                                                    </td>
                                                                    <td className="px-4 py-2.5 uppercase">
                                                                        <span className="rounded bg-indigo-50 px-2 py-0.5 text-[10px] font-semibold text-navy">
                                                                            {
                                                                                p.platform
                                                                            }
                                                                        </span>
                                                                    </td>
                                                                    <td className="px-4 py-2.5 text-right font-semibold tabular-nums">
                                                                        {p.views.toLocaleString(
                                                                            "id-ID",
                                                                        )}
                                                                    </td>
                                                                    <td className="px-4 py-2.5 text-right text-text-muted tabular-nums">
                                                                        {
                                                                            p.likes
                                                                        }{" "}
                                                                        /{" "}
                                                                        {
                                                                            p.comments
                                                                        }
                                                                    </td>
                                                                    <td className="px-4 py-2.5 text-right font-semibold text-navy tabular-nums">
                                                                        {
                                                                            p.engagement_rate_pct
                                                                        }
                                                                        %
                                                                    </td>
                                                                </tr>
                                                            ),
                                                        )}
                                                    </tbody>
                                                </table>
                                            </div>
                                        ) : (
                                            <p className="rounded-xl border border-dashed border-border-subtle py-8 text-center text-xs text-text-muted">
                                                {analytics?.message ??
                                                    "Sambungkan Meta di Setelan API lalu klik Tarik Feed IG/FB/Threads."}
                                            </p>
                                        )}
                                    </>
                                )}
                            </div>
                        )}

                        {/* ===== TAB 2: KOMENTAR IG & FB + BANTU BALAS AI ===== */}
                        {activeTab === "comments" && (
                            <div className="space-y-4">
                                <div className="flex flex-wrap items-center justify-between gap-2">
                                    <div className="flex items-center gap-1.5">
                                        {(
                                            [
                                                ["all", "Semua"],
                                                ["instagram", "Instagram"],
                                                ["facebook", "Facebook"],
                                            ] as const
                                        ).map(([k, lbl]) => (
                                            <button
                                                key={k}
                                                type="button"
                                                onClick={() =>
                                                    setCommentPlatform(k)
                                                }
                                                className={`rounded-full border px-3 py-1 text-xs font-medium ${
                                                    commentPlatform === k
                                                        ? "border-navy bg-navy text-white"
                                                        : "border-border-subtle bg-surface text-text-primary"
                                                }`}
                                            >
                                                {lbl}
                                            </button>
                                        ))}
                                    </div>
                                    <button
                                        type="button"
                                        onClick={() =>
                                            void loadComments(commentPlatform)
                                        }
                                        className="inline-flex h-8 items-center gap-1 rounded-lg border border-border-subtle px-3 text-xs font-medium hover:bg-surface-muted"
                                    >
                                        <RefreshCw className="h-3.5 w-3.5" />
                                        Muat Ulang
                                    </button>
                                </div>

                                {commentsLoading ? (
                                    <div className="flex items-center justify-center gap-2 py-10 text-xs text-text-muted">
                                        <Loader2 className="h-4 w-4 animate-spin text-navy" />
                                        Memuat komentar Instagram dan
                                        Facebook...
                                    </div>
                                ) : comments.length === 0 ? (
                                    <p className="rounded-xl border border-dashed border-border-subtle py-8 text-center text-xs text-text-muted">
                                        {commentsMsg ??
                                            "Belum ada komentar masuk."}
                                    </p>
                                ) : (
                                    <div className="space-y-3">
                                        {comments.map((c) => (
                                            <div
                                                key={c.comment_id}
                                                className="space-y-2.5 rounded-xl border border-border-subtle bg-surface p-3.5"
                                            >
                                                <div className="flex flex-wrap items-start justify-between gap-2">
                                                    <div className="min-w-0">
                                                        <div className="flex flex-wrap items-center gap-1.5">
                                                            <span className="rounded bg-indigo-50 px-2 py-0.5 text-[10px] font-semibold text-navy uppercase">
                                                                {c.platform}
                                                            </span>
                                                            <span className="text-xs font-semibold text-text-primary">
                                                                {c.author_name}
                                                            </span>
                                                            {c.is_hidden && (
                                                                <span className="rounded bg-rose-50 px-1.5 py-0.5 text-[10px] font-semibold text-rose-700">
                                                                    Disembunyikan
                                                                </span>
                                                            )}
                                                        </div>
                                                        <p className="mt-1 text-xs text-text-primary">
                                                            {c.text}
                                                        </p>
                                                        <p className="mt-0.5 text-[10px] text-text-muted">
                                                            Pada:{" "}
                                                            {c.post_caption}
                                                        </p>
                                                    </div>
                                                    <button
                                                        type="button"
                                                        disabled={
                                                            commentBusyId ===
                                                            c.comment_id
                                                        }
                                                        onClick={() =>
                                                            void handleHideComment(
                                                                c,
                                                            )
                                                        }
                                                        className="inline-flex h-7 items-center gap-1 rounded-lg border border-border-subtle px-2 text-[11px] font-medium text-text-muted hover:bg-surface-muted"
                                                    >
                                                        <EyeOff className="h-3 w-3" />
                                                        {c.is_hidden
                                                            ? "Tampilkan"
                                                            : "Sembunyikan"}
                                                    </button>
                                                </div>

                                                <div className="flex flex-wrap items-center gap-1.5">
                                                    <input
                                                        type="text"
                                                        value={
                                                            replyDrafts[
                                                                c.comment_id
                                                            ] ?? ""
                                                        }
                                                        onChange={(e) =>
                                                            setReplyDrafts(
                                                                (prev) => ({
                                                                    ...prev,
                                                                    [c.comment_id]:
                                                                        e.target
                                                                            .value,
                                                                }),
                                                            )
                                                        }
                                                        placeholder="Tulis balasan komentar..."
                                                        className="h-8 min-w-[200px] flex-1 rounded-lg border border-border-subtle bg-surface-muted/40 px-2.5 text-xs outline-none focus:border-navy focus:bg-surface"
                                                    />
                                                    <button
                                                        type="button"
                                                        disabled={
                                                            commentBusyId ===
                                                            c.comment_id
                                                        }
                                                        onClick={() =>
                                                            void handleAiCommentReply(
                                                                c,
                                                            )
                                                        }
                                                        className="inline-flex h-8 items-center gap-1 rounded-lg border border-navy/25 bg-indigo-50 px-2.5 text-[11px] font-semibold text-navy hover:bg-indigo-100"
                                                    >
                                                        <Sparkles className="h-3 w-3" />
                                                        Bantu AI
                                                    </button>
                                                    <button
                                                        type="button"
                                                        disabled={
                                                            commentBusyId ===
                                                                c.comment_id ||
                                                            !(
                                                                replyDrafts[
                                                                    c.comment_id
                                                                ] ?? ""
                                                            ).trim()
                                                        }
                                                        onClick={() =>
                                                            void handleSendCommentReply(
                                                                c,
                                                            )
                                                        }
                                                        className="inline-flex h-8 items-center gap-1 rounded-lg bg-navy px-3 text-[11px] font-semibold text-white hover:bg-navy-hover disabled:opacity-50"
                                                    >
                                                        <Send className="h-3 w-3" />
                                                        Balas
                                                    </button>
                                                </div>
                                            </div>
                                        ))}
                                    </div>
                                )}
                            </div>
                        )}

                        {/* ===== TAB 3: INBOX DM INSTAGRAM & MESSENGER ===== */}
                        {activeTab === "inbox" && (
                            <div className="space-y-3">
                                <div className="flex flex-wrap items-center justify-between gap-2">
                                    <div className="flex items-center gap-1.5">
                                        {(
                                            [
                                                ["all", "Semua"],
                                                ["instagram", "Instagram DM"],
                                                ["messenger", "FB Messenger"],
                                            ] as const
                                        ).map(([k, lbl]) => (
                                            <button
                                                key={k}
                                                type="button"
                                                onClick={() =>
                                                    setInboxPlatform(k)
                                                }
                                                className={`rounded-full border px-3 py-1 text-xs font-medium ${
                                                    inboxPlatform === k
                                                        ? "border-navy bg-navy text-white"
                                                        : "border-border-subtle bg-surface text-text-primary"
                                                }`}
                                            >
                                                {lbl}
                                            </button>
                                        ))}
                                    </div>
                                    <button
                                        type="button"
                                        onClick={() =>
                                            void loadInbox(inboxPlatform)
                                        }
                                        className="inline-flex h-8 items-center gap-1 rounded-lg border border-border-subtle px-3 text-xs font-medium hover:bg-surface-muted"
                                    >
                                        <RefreshCw className="h-3.5 w-3.5" />
                                        Muat Ulang
                                    </button>
                                </div>

                                <div className="grid min-h-[380px] grid-cols-1 overflow-hidden rounded-xl border border-border-subtle lg:grid-cols-12">
                                    <div className="divide-y divide-border-subtle border-b border-border-subtle bg-surface-muted/30 lg:col-span-4 lg:border-r lg:border-b-0">
                                        {inboxLoading ? (
                                            <div className="flex items-center justify-center gap-2 py-12 text-xs text-text-muted">
                                                <Loader2 className="h-4 w-4 animate-spin text-navy" />
                                                Memuat DM Meta...
                                            </div>
                                        ) : conversations.length === 0 ? (
                                            <p className="p-6 text-center text-xs text-text-muted">
                                                {inboxMsg ??
                                                    "Belum ada DM masuk dari Instagram atau Messenger."}
                                            </p>
                                        ) : (
                                            conversations.map((conv) => (
                                                <button
                                                    key={conv.conversation_id}
                                                    type="button"
                                                    onClick={() =>
                                                        setSelectedConvId(
                                                            conv.conversation_id,
                                                        )
                                                    }
                                                    className={`flex w-full items-start justify-between gap-2 px-3.5 py-3 text-left ${
                                                        conv.conversation_id ===
                                                        selectedConvId
                                                            ? "bg-indigo-50/70"
                                                            : "hover:bg-surface"
                                                    }`}
                                                >
                                                    <div className="min-w-0 flex-1">
                                                        <div className="flex items-center gap-1.5">
                                                            <span className="rounded bg-surface-muted px-1.5 py-0.5 text-[9px] font-bold text-navy uppercase">
                                                                {conv.platform ===
                                                                "instagram"
                                                                    ? "IG"
                                                                    : "FB"}
                                                            </span>
                                                            <p className="truncate text-xs font-semibold text-text-primary">
                                                                {
                                                                    conv.sender_name
                                                                }
                                                            </p>
                                                        </div>
                                                        <p className="mt-0.5 truncate text-[11px] text-text-muted">
                                                            {conv.last_message_preview ||
                                                                "Percakapan baru"}
                                                        </p>
                                                    </div>
                                                    {conv.unread_count > 0 && (
                                                        <span className="inline-flex h-5 min-w-5 items-center justify-center rounded-full bg-navy px-1.5 text-[10px] font-bold text-white">
                                                            {conv.unread_count}
                                                        </span>
                                                    )}
                                                </button>
                                            ))
                                        )}
                                    </div>

                                    <div className="flex flex-col bg-surface lg:col-span-8">
                                        {activeConversation ? (
                                            <>
                                                <div className="flex flex-wrap items-center justify-between gap-2 border-b border-border-subtle px-4 py-3">
                                                    <div>
                                                        <p className="text-sm font-semibold text-text-primary">
                                                            {
                                                                activeConversation.sender_name
                                                            }
                                                        </p>
                                                        <p className="text-[11px] text-text-muted">
                                                            {activeConversation.platform ===
                                                            "instagram"
                                                                ? "Instagram Direct"
                                                                : "Facebook Messenger"}
                                                            {activeConversation.sender_username
                                                                ? ` · ${activeConversation.sender_username}`
                                                                : ""}
                                                        </p>
                                                    </div>
                                                    <button
                                                        type="button"
                                                        disabled={
                                                            savingCustomer
                                                        }
                                                        onClick={() =>
                                                            void handleSaveDmToCrm()
                                                        }
                                                        className="inline-flex h-8 items-center gap-1 rounded-lg border border-border-subtle px-2.5 text-[11px] font-semibold text-navy hover:bg-indigo-50"
                                                    >
                                                        <UserPlus className="h-3.5 w-3.5" />
                                                        Simpan ke Pelanggan CRM
                                                    </button>
                                                </div>

                                                <div className="flex-1 space-y-2.5 overflow-y-auto bg-surface-muted/20 p-4">
                                                    {messagesLoading ? (
                                                        <div className="flex items-center justify-center gap-2 py-12 text-xs text-text-muted">
                                                            <Loader2 className="h-4 w-4 animate-spin text-navy" />
                                                            Memuat pesan...
                                                        </div>
                                                    ) : (
                                                        messages.map((m) => (
                                                            <div
                                                                key={
                                                                    m.message_id
                                                                }
                                                                className={`flex ${m.sender_role === "SELLER" ? "justify-end" : "justify-start"}`}
                                                            >
                                                                <div
                                                                    className={`max-w-[80%] rounded-2xl px-3.5 py-2.5 text-xs ${
                                                                        m.sender_role ===
                                                                        "SELLER"
                                                                            ? "bg-navy text-white"
                                                                            : "border border-border-subtle bg-surface text-text-primary"
                                                                    }`}
                                                                >
                                                                    <p className="whitespace-pre-wrap">
                                                                        {
                                                                            m.content
                                                                        }
                                                                    </p>
                                                                </div>
                                                            </div>
                                                        ))
                                                    )}
                                                </div>

                                                <form
                                                    onSubmit={handleSendDm}
                                                    className="flex flex-wrap items-center gap-2 border-t border-border-subtle p-3"
                                                >
                                                    <input
                                                        type="text"
                                                        value={dmText}
                                                        onChange={(e) =>
                                                            setDmText(
                                                                e.target.value,
                                                            )
                                                        }
                                                        placeholder="Balas pesan pelanggan..."
                                                        className="h-9 min-w-[200px] flex-1 rounded-xl border border-border-subtle bg-surface-muted/40 px-3 text-xs outline-none focus:border-navy focus:bg-surface"
                                                    />
                                                    <button
                                                        type="button"
                                                        disabled={draftingDm}
                                                        onClick={() =>
                                                            void handleDraftAiDm()
                                                        }
                                                        className="inline-flex h-9 items-center gap-1 rounded-xl border border-navy/25 bg-indigo-50 px-3 text-xs font-semibold text-navy hover:bg-indigo-100"
                                                    >
                                                        <Sparkles className="h-3.5 w-3.5" />
                                                        Bantu AI
                                                    </button>
                                                    <button
                                                        type="submit"
                                                        disabled={
                                                            sendingDm ||
                                                            !dmText.trim()
                                                        }
                                                        className="inline-flex h-9 items-center gap-1.5 rounded-xl bg-navy px-4 text-xs font-semibold text-white hover:bg-navy-hover disabled:opacity-50"
                                                    >
                                                        <Send className="h-3.5 w-3.5" />
                                                        Kirim
                                                    </button>
                                                </form>
                                            </>
                                        ) : (
                                            <div className="flex flex-1 items-center justify-center p-8 text-xs text-text-muted">
                                                Pilih percakapan DM di sisi kiri
                                                untuk membalas.
                                            </div>
                                        )}
                                    </div>
                                </div>
                            </div>
                        )}

                        {/* ===== TAB 4: META ADS (MARKETING API) ===== */}
                        {activeTab === "ads" && (
                            <div className="space-y-4">
                                <div className="flex flex-wrap items-center justify-between gap-2">
                                    <div className="flex items-center gap-1.5">
                                        {([7, 14, 30] as const).map((d) => (
                                            <button
                                                key={d}
                                                type="button"
                                                onClick={() => setAdsDays(d)}
                                                className={`rounded-full border px-3 py-1 text-xs font-medium ${
                                                    adsDays === d
                                                        ? "border-navy bg-navy text-white"
                                                        : "border-border-subtle bg-surface text-text-primary"
                                                }`}
                                            >
                                                {d} Hari
                                            </button>
                                        ))}
                                    </div>
                                    <button
                                        type="button"
                                        onClick={() => void handleDiagnoseAds()}
                                        disabled={diagnosingAds || adsLoading}
                                        className="inline-flex h-9 items-center gap-1.5 rounded-xl bg-navy px-4 text-xs font-semibold text-white hover:bg-navy-hover disabled:opacity-50"
                                    >
                                        {diagnosingAds ? (
                                            <Loader2 className="h-3.5 w-3.5 animate-spin" />
                                        ) : (
                                            <Sparkles className="h-3.5 w-3.5" />
                                        )}
                                        Diagnosis AI Iklan Meta
                                    </button>
                                </div>

                                {adsLoading ? (
                                    <div className="flex items-center justify-center gap-2 py-10 text-xs text-text-muted">
                                        <Loader2 className="h-4 w-4 animate-spin text-navy" />
                                        Memuat data Meta Marketing API...
                                    </div>
                                ) : adsData?.ok && adsData.summary ? (
                                    <>
                                        <div className="grid grid-cols-2 gap-3 lg:grid-cols-5">
                                            {data.can_view_financials && (
                                                <>
                                                    <div className="rounded-xl border border-indigo-200 bg-indigo-50/40 p-3">
                                                        <p className="text-[11px] font-medium text-navy">
                                                            Biaya Iklan (Spend)
                                                        </p>
                                                        <p className="mt-1 text-xl font-bold text-navy tabular-nums">
                                                            {formatRupiahCompact(
                                                                adsData.summary
                                                                    .spend ?? 0,
                                                            )}
                                                        </p>
                                                        <p className="text-[10px] text-text-muted">
                                                            CPC{" "}
                                                            {formatRupiahCompact(
                                                                adsData.summary
                                                                    .cpc ?? 0,
                                                            )}
                                                        </p>
                                                    </div>
                                                    <div className="rounded-xl border border-emerald-200 bg-emerald-50/40 p-3">
                                                        <p className="text-[11px] font-medium text-emerald-800">
                                                            ROAS dan Nilai
                                                            Konversi
                                                        </p>
                                                        <p className="mt-1 text-xl font-bold text-emerald-700 tabular-nums">
                                                            {adsData.summary
                                                                .roas ?? 0}
                                                            x
                                                        </p>
                                                        <p className="text-[10px] text-text-muted">
                                                            CPA{" "}
                                                            {formatRupiahCompact(
                                                                adsData.summary
                                                                    .cpa ?? 0,
                                                            )}
                                                        </p>
                                                    </div>
                                                </>
                                            )}
                                            <div className="rounded-xl border border-border-subtle bg-surface-muted/40 p-3">
                                                <p className="text-[11px] text-text-muted">
                                                    Tayangan dan Jangkauan
                                                </p>
                                                <p className="mt-1 text-xl font-bold text-text-primary tabular-nums">
                                                    {adsData.summary.impressions.toLocaleString(
                                                        "id-ID",
                                                    )}
                                                </p>
                                                <p className="text-[10px] text-text-muted">
                                                    Frekuensi{" "}
                                                    {adsData.summary.frequency}x
                                                </p>
                                            </div>
                                            <div className="rounded-xl border border-border-subtle bg-surface-muted/40 p-3">
                                                <p className="text-[11px] text-text-muted">
                                                    Klik dan CTR
                                                </p>
                                                <p className="mt-1 text-xl font-bold text-text-primary tabular-nums">
                                                    {adsData.summary.clicks.toLocaleString(
                                                        "id-ID",
                                                    )}
                                                </p>
                                                <p className="text-[10px] text-navy">
                                                    CTR {adsData.summary.ctr}%
                                                </p>
                                            </div>
                                            <div className="rounded-xl border border-border-subtle bg-surface-muted/40 p-3">
                                                <p className="text-[11px] text-text-muted">
                                                    Konversi Pembelian
                                                </p>
                                                <p className="mt-1 text-xl font-bold text-text-primary tabular-nums">
                                                    {adsData.summary.purchases}
                                                </p>
                                                {data.can_view_financials &&
                                                    adsData.summary
                                                        .web_revenue_compare !==
                                                        null && (
                                                        <p className="text-[10px] text-text-muted">
                                                            Web junso.id{" "}
                                                            {formatRupiahCompact(
                                                                adsData.summary
                                                                    .web_revenue_compare,
                                                            )}
                                                        </p>
                                                    )}
                                            </div>
                                        </div>

                                        {adsDiag && (
                                            <div className="space-y-2.5 rounded-xl border border-indigo-200 bg-indigo-50/35 p-4 text-xs">
                                                <p className="inline-flex items-center gap-1.5 font-semibold text-navy">
                                                    <Sparkles className="h-4 w-4" />
                                                    {adsDiag.headline}
                                                </p>
                                                <div className="grid grid-cols-1 gap-3 md:grid-cols-3">
                                                    <div className="rounded-lg bg-surface p-3">
                                                        <p className="text-[11px] font-semibold text-emerald-700">
                                                            Bagus
                                                        </p>
                                                        <ul className="mt-1 list-disc space-y-1 pl-4 text-[11px]">
                                                            {adsDiag.strengths.map(
                                                                (s, i) => (
                                                                    <li key={i}>
                                                                        {s}
                                                                    </li>
                                                                ),
                                                            )}
                                                        </ul>
                                                    </div>
                                                    <div className="rounded-lg bg-surface p-3">
                                                        <p className="text-[11px] font-semibold text-rose-700">
                                                            Peringatan
                                                        </p>
                                                        <ul className="mt-1 list-disc space-y-1 pl-4 text-[11px]">
                                                            {adsDiag.warnings.map(
                                                                (w, i) => (
                                                                    <li key={i}>
                                                                        {w}
                                                                    </li>
                                                                ),
                                                            )}
                                                        </ul>
                                                    </div>
                                                    <div className="rounded-lg bg-surface p-3">
                                                        <p className="text-[11px] font-semibold text-navy">
                                                            Aksi Optimasi
                                                        </p>
                                                        <ul className="mt-1 list-disc space-y-1 pl-4 text-[11px]">
                                                            {adsDiag.action_plan.map(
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

                                        <div className="overflow-x-auto rounded-xl border border-border-subtle">
                                            <table className="w-full text-left text-xs">
                                                <thead className="border-b border-border-subtle bg-surface-muted/60 text-[11px] font-semibold text-text-muted">
                                                    <tr>
                                                        <th className="px-4 py-2.5">
                                                            Kampanye Meta Ads
                                                        </th>
                                                        <th className="px-4 py-2.5">
                                                            Status
                                                        </th>
                                                        <th className="px-4 py-2.5 text-right">
                                                            Klik / CTR
                                                        </th>
                                                        <th className="px-4 py-2.5 text-right">
                                                            Konversi
                                                        </th>
                                                        {data.can_view_financials && (
                                                            <th className="px-4 py-2.5 text-right">
                                                                Spend / ROAS
                                                            </th>
                                                        )}
                                                        {canToggleCampaign && (
                                                            <th className="px-4 py-2.5 text-right">
                                                                Kontrol
                                                            </th>
                                                        )}
                                                    </tr>
                                                </thead>
                                                <tbody className="divide-y divide-border-subtle">
                                                    {adsData.campaigns.map(
                                                        (camp) => (
                                                            <tr key={camp.id}>
                                                                <td className="px-4 py-2.5">
                                                                    <p className="font-semibold text-text-primary">
                                                                        {
                                                                            camp.name
                                                                        }
                                                                    </p>
                                                                    <p className="text-[10px] text-text-muted">
                                                                        {
                                                                            camp.objective
                                                                        }
                                                                    </p>
                                                                </td>
                                                                <td className="px-4 py-2.5">
                                                                    <span
                                                                        className={`rounded-full px-2 py-0.5 text-[10px] font-semibold ${
                                                                            camp.status ===
                                                                            "ACTIVE"
                                                                                ? "bg-emerald-50 text-emerald-700"
                                                                                : "bg-slate-100 text-slate-600"
                                                                        }`}
                                                                    >
                                                                        {
                                                                            camp.status
                                                                        }
                                                                    </span>
                                                                </td>
                                                                <td className="px-4 py-2.5 text-right tabular-nums">
                                                                    {
                                                                        camp.clicks
                                                                    }{" "}
                                                                    ({camp.ctr}
                                                                    %)
                                                                </td>
                                                                <td className="px-4 py-2.5 text-right font-semibold tabular-nums">
                                                                    {
                                                                        camp.purchases
                                                                    }
                                                                </td>
                                                                {data.can_view_financials && (
                                                                    <td className="px-4 py-2.5 text-right font-semibold text-navy tabular-nums">
                                                                        {formatRupiahCompact(
                                                                            camp.spend ??
                                                                                0,
                                                                        )}{" "}
                                                                        ·{" "}
                                                                        {camp.roas ??
                                                                            0}
                                                                        x
                                                                    </td>
                                                                )}
                                                                {canToggleCampaign && (
                                                                    <td className="px-4 py-2.5 text-right">
                                                                        <button
                                                                            type="button"
                                                                            disabled={
                                                                                togglingCampId ===
                                                                                camp.id
                                                                            }
                                                                            onClick={() =>
                                                                                void handleToggleCampaign(
                                                                                    camp.id,
                                                                                    camp.status ===
                                                                                        "ACTIVE"
                                                                                        ? "PAUSED"
                                                                                        : "ACTIVE",
                                                                                )
                                                                            }
                                                                            className="inline-flex h-7 items-center gap-1 rounded-lg border border-border-subtle px-2.5 text-[11px] font-semibold text-navy hover:bg-indigo-50"
                                                                        >
                                                                            {camp.status ===
                                                                            "ACTIVE" ? (
                                                                                <>
                                                                                    <Pause className="h-3 w-3" />
                                                                                    Jeda
                                                                                </>
                                                                            ) : (
                                                                                <>
                                                                                    <Play className="h-3 w-3" />
                                                                                    Aktifkan
                                                                                </>
                                                                            )}
                                                                        </button>
                                                                    </td>
                                                                )}
                                                            </tr>
                                                        ),
                                                    )}
                                                </tbody>
                                            </table>
                                        </div>
                                    </>
                                ) : (
                                    <p className="rounded-xl border border-dashed border-border-subtle py-8 text-center text-xs text-text-muted">
                                        {adsData?.message ??
                                            "Isi Meta Ad Account ID dan sambungkan akun Meta di Setelan API untuk memantau kampanye iklan."}
                                    </p>
                                )}
                            </div>
                        )}

                        {/* ===== TAB 5: META CONVERSIONS API (CAPI) ===== */}
                        {activeTab === "capi" && (
                            <div className="space-y-4">
                                {capiLoading ? (
                                    <div className="flex items-center justify-center gap-2 py-10 text-xs text-text-muted">
                                        <Loader2 className="h-4 w-4 animate-spin text-navy" />
                                        Memuat status Meta Pixel CAPI...
                                    </div>
                                ) : capiStatus ? (
                                    <>
                                        <div className="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-border-subtle bg-surface-muted/40 p-4">
                                            <div>
                                                <p className="flex items-center gap-2 text-xs font-semibold text-text-primary">
                                                    <CheckCircle2
                                                        className={`h-4 w-4 ${capiStatus.enabled ? "text-emerald-600" : "text-amber-500"}`}
                                                    />
                                                    {capiStatus.enabled
                                                        ? `Meta Pixel CAPI Aktif (Pixel ID: ${capiStatus.pixel_id})`
                                                        : "Meta Pixel CAPI belum aktif"}
                                                </p>
                                                <p className="mt-1 text-[11px] text-text-muted">
                                                    30 hari terakhir:{" "}
                                                    <b>{capiStatus.sent_30d}</b>{" "}
                                                    event berhasil terkirim ·{" "}
                                                    <b>
                                                        {capiStatus.failed_30d}
                                                    </b>{" "}
                                                    gagal.
                                                    {capiStatus.last_sent_at
                                                        ? ` Terakhir ${formatDateTime(capiStatus.last_sent_at)}.`
                                                        : ""}
                                                </p>
                                            </div>
                                            {canManageCapi && (
                                                <div className="flex flex-wrap gap-2">
                                                    <button
                                                        type="button"
                                                        disabled={capiBusy}
                                                        onClick={() =>
                                                            void handleCapiAction(
                                                                "test",
                                                            )
                                                        }
                                                        className="inline-flex h-8 items-center gap-1 rounded-lg border border-border-subtle bg-surface px-3 text-xs font-semibold text-navy hover:bg-indigo-50"
                                                    >
                                                        Uji Event CAPI
                                                    </button>
                                                    <button
                                                        type="button"
                                                        disabled={capiBusy}
                                                        onClick={() =>
                                                            void handleCapiAction(
                                                                "sync",
                                                            )
                                                        }
                                                        className="inline-flex h-8 items-center gap-1 rounded-lg bg-navy px-3 text-xs font-semibold text-white hover:bg-navy-hover"
                                                    >
                                                        Kirim Order Lunas 7 Hari
                                                    </button>
                                                </div>
                                            )}
                                        </div>

                                        {capiStatus.recent_logs.length > 0 && (
                                            <div className="space-y-1.5">
                                                <p className="text-xs font-semibold text-text-primary">
                                                    Riwayat Pengiriman Event
                                                    Terakhir
                                                </p>
                                                {capiStatus.recent_logs.map(
                                                    (log) => (
                                                        <div
                                                            key={log.id}
                                                            className="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-border-subtle px-3 py-2 text-[11px]"
                                                        >
                                                            <span className="font-medium text-text-primary">
                                                                {log.message}
                                                            </span>
                                                            <span
                                                                className={`rounded px-2 py-0.5 text-[10px] font-semibold ${
                                                                    log.status ===
                                                                    "success"
                                                                        ? "bg-emerald-50 text-emerald-700"
                                                                        : "bg-rose-50 text-rose-700"
                                                                }`}
                                                            >
                                                                {log.status}
                                                            </span>
                                                        </div>
                                                    ),
                                                )}
                                            </div>
                                        )}
                                    </>
                                ) : null}
                            </div>
                        )}
                    </div>
                </div>
            )}
        </section>
    );
}
