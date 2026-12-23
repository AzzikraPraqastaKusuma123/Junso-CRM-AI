import {
    AlertTriangle,
    BarChart3,
    Check,
    CheckCheck,
    CheckCircle2,
    Copy,
    ExternalLink,
    Film,
    Gift,
    Handshake,
    Link2,
    Loader2,
    MessageSquare,
    Package,
    Pencil,
    Plus,
    RefreshCw,
    Search,
    Send,
    ShoppingBag,
    SlidersHorizontal,
    Sparkles,
    Target,
    Trash2,
    UserPlus,
    Users,
    X,
} from "lucide-react";
import { useCallback, useEffect, useMemo, useRef, useState } from "react";
import {
    AffiliateOrdersTab,
    CreatorPerformancePanel,
    OpenCreatorsPanel,
    OpenSampleRulePanel,
    SampleFulfillmentsPanel,
    TargetDetailPanel,
    TargetEditPanel,
} from "@/components/tiktok-affiliate-panels";
import type {
    AffiliateOrderItem,
    AffiliateOrdersSummary,
    CreatorPerformanceProfile,
    OpenCreatorContentItem,
    OpenSampleRule,
    SampleFulfillmentItem,
    TargetCollabDetail,
} from "@/components/tiktok-affiliate-panels";
import { openAssistantPanel } from "@/components/assistant-blocks";
import { formatDateTime, formatRupiahCompact } from "@/lib/format";
import { csrfHeaders } from "@/lib/instant-chat";

export type PlatformTabKey =
    | "open"
    | "target"
    | "samples"
    | "discover"
    | "inbox"
    | "orders";

type BootstrapData = {
    connected: boolean;
    shop_name: string | null;
    scopes: {
        collaboration_read: boolean;
        collaboration_write: boolean;
        creator_marketplace: boolean;
        messages_write: boolean;
        shop_analytics: boolean;
    };
    tiktok_products: Array<{
        product_id: string;
        title: string;
        sku: string | null;
        is_active: boolean;
    }>;
    crm_creators: Array<{
        id: number;
        name: string;
        username: string;
        creator_open_id: string | null;
        followers: number | null;
        verified: boolean;
        status: string;
    }>;
};

type OpenCollabItem = {
    open_collaboration_id: string;
    product_id: string;
    title: string;
    sku?: string | null;
    image_url: string | null;
    commission_rate_bps: number;
    commission_percent: number;
    require_approval: boolean;
    status: string;
    creator_count: number;
    sales_count: number;
    price: number | null;
};

type TargetCollabItem = {
    id: string;
    name: string;
    status: string;
    start_time: string | null;
    end_time: string | null;
    message: string;
    has_free_sample: boolean;
    is_sample_approval_exempt?: boolean;
    product_count: number;
    creator_count: number;
    content_creator_count?: number;
    products: Array<{
        product_id: string;
        title: string;
        sku?: string | null;
        commission_rate_bps: number;
        commission_percent: number;
    }>;
    creators: Array<{ id: string; username: string }>;
};

type SampleApplicationItem = {
    application_id: string;
    status: string;
    creator_open_id: string;
    creator_username: string;
    creator_nickname: string | null;
    creator_avatar_url: string | null;
    creator_followers: number;
    creator_avg_video_views: number;
    creator_gmv: number | null;
    product_id: string;
    product_title: string;
    product_image_url: string | null;
    sku_id: string;
    quantity: number;
    tracking_number: string | null;
    fulfillment_status: string;
    applied_at: string | null;
    approve_deadline: string | null;
};

type DiscoveredCreatorItem = {
    creator_user_id: string;
    creator_open_id: string;
    username: string;
    handle_normalized: string;
    profile_url: string | null;
    nickname: string | null;
    avatar_url: string | null;
    creator_level: number | null;
    followers: number;
    avg_video_views: number;
    avg_live_views: number;
    gmv: number | null;
    categories: string[];
    in_crm: boolean;
    crm_submission_id: number | null;
};

type ConversationItem = {
    conversation_id: string;
    creator_open_id: string;
    creator_username: string;
    creator_nickname: string | null;
    creator_avatar_url: string | null;
    unread_count: number;
    last_message_preview: string;
    last_message_at: string | null;
};

type ChatMessageItem = {
    message_id: string;
    sender_role: "SELLER" | "CREATOR" | "SYSTEM";
    sender_name: string;
    type: string;
    content: string;
    sent_at: string | null;
};

const PLATFORM_TABS: Array<{
    key: PlatformTabKey;
    label: string;
    shortLabel: string;
    icon: typeof Handshake;
}> = [
    {
        key: "open",
        label: "Open Collaboration",
        shortLabel: "Open Collab",
        icon: Handshake,
    },
    {
        key: "target",
        label: "Target Collaboration",
        shortLabel: "Target Collab",
        icon: Target,
    },
    {
        key: "samples",
        label: "Pengajuan Sampel",
        shortLabel: "Sampel",
        icon: Gift,
    },
    {
        key: "discover",
        label: "Cari Kreator TikTok",
        shortLabel: "Cari Kreator",
        icon: Search,
    },
    {
        key: "inbox",
        label: "Inbox Kreator TikTok",
        shortLabel: "Inbox Chat",
        icon: MessageSquare,
    },
    {
        key: "orders",
        label: "Pesanan Affiliate",
        shortLabel: "Pesanan",
        icon: ShoppingBag,
    },
];

const TARGET_STATUS_FILTERS: Array<{
    key: "ONGOING" | "EXPIRING" | "COMPLETED" | "CANCELING";
    label: string;
}> = [
    { key: "ONGOING", label: "Aktif" },
    { key: "EXPIRING", label: "Segera Berakhir" },
    { key: "COMPLETED", label: "Selesai" },
    { key: "CANCELING", label: "Dibatalkan" },
];

const SAMPLE_FILTERS = [
    { key: "ALL", label: "Semua" },
    { key: "PENDING", label: "Menunggu" },
    { key: "AWAITING_SHIPMENT", label: "Siap Kirim" },
    { key: "SHIPPED", label: "Dikirim" },
    { key: "CONTENT_PENDING", label: "Menunggu Konten" },
    { key: "COMPLETED", label: "Selesai" },
    { key: "REJECTED", label: "Ditolak" },
    { key: "OVERDUE_CANCELLED", label: "Lewat Batas" },
    { key: "REJECT_CANCELLED", label: "Dibatalkan" },
];

const SAMPLE_STATUS_BADGE: Record<string, string> = {
    PENDING: "border-amber-200 bg-amber-50 text-amber-800",
    PENDING_APPROVAL: "border-amber-200 bg-amber-50 text-amber-800",
    AWAITING_SHIPMENT: "border-sky-200 bg-sky-50 text-sky-800",
    SHIPPED: "border-indigo-200 bg-indigo-50 text-navy",
    CONTENT_PENDING: "border-purple-200 bg-purple-50 text-purple-800",
    COMPLETED: "border-emerald-200 bg-emerald-50 text-emerald-700",
    REJECTED: "border-rose-200 bg-rose-50 text-rose-700",
    OVERDUE_CANCELLED: "border-slate-200 bg-slate-100 text-slate-600",
    REJECT_CANCELLED: "border-rose-200 bg-rose-50 text-rose-700",
};

function todayIso(): string {
    const now = new Date();
    const y = now.getFullYear();
    const m = String(now.getMonth() + 1).padStart(2, "0");
    const d = String(now.getDate()).padStart(2, "0");
    return `${y}-${m}-${d}`;
}

function addDaysIso(days: number): string {
    const dt = new Date(Date.now() + days * 86_400_000);
    const y = dt.getFullYear();
    const m = String(dt.getMonth() + 1).padStart(2, "0");
    const d = String(dt.getDate()).padStart(2, "0");
    return `${y}-${m}-${d}`;
}

function readInitialPlatformTab(): {
    tab: PlatformTabKey;
    fromQuery: boolean;
} {
    if (typeof window === "undefined") {
        return { tab: "open", fromQuery: false };
    }
    const q = new URLSearchParams(window.location.search).get("platform");
    if (
        q === "open" ||
        q === "target" ||
        q === "samples" ||
        q === "discover" ||
        q === "inbox" ||
        q === "orders"
    ) {
        return { tab: q, fromQuery: true };
    }
    return { tab: "open", fromQuery: false };
}

export function TikTokAffiliatePlatformHub({
    canManage,
    canViewFinancials,
    tiktokConnected,
    shopName,
    onCreatorImported,
    embedded = false,
    forcedTab,
    syncUrl = true,
}: {
    canManage: boolean;
    canViewFinancials: boolean;
    tiktokConnected: boolean;
    shopName: string | null;
    onCreatorImported?: () => void;
    embedded?: boolean;
    forcedTab?: PlatformTabKey;
    syncUrl?: boolean;
}) {
    const initial = useMemo(
        () =>
            forcedTab
                ? { tab: forcedTab, fromQuery: false }
                : readInitialPlatformTab(),
        [forcedTab],
    );
    const [activeTab, setActiveTab] = useState<PlatformTabKey>(initial.tab);
    const containerRef = useRef<HTMLElement | null>(null);

    useEffect(() => {
        if (forcedTab) {
            setActiveTab(forcedTab);
        }
    }, [forcedTab]);

    const [bootstrap, setBootstrap] = useState<BootstrapData | null>(null);
    const [banner, setBanner] = useState<{
        tone: "success" | "error";
        text: string;
    } | null>(null);

    // Tab 1: Open Collaboration
    const [openItems, setOpenItems] = useState<OpenCollabItem[]>([]);
    const [openLoading, setOpenLoading] = useState(false);
    const [openMessage, setOpenMessage] = useState<string | null>(null);
    const [openError, setOpenError] = useState<string | null>(null);
    const [openSearch, setOpenSearch] = useState("");
    const [openFormOpen, setOpenFormOpen] = useState(false);
    const [openProductId, setOpenProductId] = useState("");
    const [openManualProductId, setOpenManualProductId] = useState("");
    const [openCommission, setOpenCommission] = useState("10");
    const [openRequireApproval, setOpenRequireApproval] = useState(false);
    const [openSaving, setOpenSaving] = useState(false);
    const [openDeletingId, setOpenDeletingId] = useState<string | null>(null);

    // Tab 2: Target Collaboration
    const [targetItems, setTargetItems] = useState<TargetCollabItem[]>([]);
    const [targetLoading, setTargetLoading] = useState(false);
    const [targetMessage, setTargetMessage] = useState<string | null>(null);
    const [targetError, setTargetError] = useState<string | null>(null);
    const [targetFormOpen, setTargetFormOpen] = useState(false);
    const [targetName, setTargetName] = useState("");
    const [targetStartDate, setTargetStartDate] = useState(todayIso);
    const [targetEndDate, setTargetEndDate] = useState(() => addDaysIso(30));
    const [targetFreeSample, setTargetFreeSample] = useState(true);
    const [targetAutoApproveSample, setTargetAutoApproveSample] =
        useState(false);
    const [targetInviteMessage, setTargetInviteMessage] = useState(
        "Halo Kak, kami dari JUNSO mengundang Kakak berkolaborasi mempromosikan produk JUNSO dengan komisi khusus.",
    );
    const [targetProducts, setTargetProducts] = useState<
        Array<{ product_id: string; commission_percent: string }>
    >([{ product_id: "", commission_percent: "15" }]);
    const [targetSelectedCreators, setTargetSelectedCreators] = useState<
        string[]
    >([]);
    const [targetManualCreators, setTargetManualCreators] = useState("");
    const [targetSaving, setTargetSaving] = useState(false);
    const [targetCreatedLink, setTargetCreatedLink] = useState<string | null>(
        null,
    );
    const [copiedLink, setCopiedLink] = useState(false);

    // Tab 3: Sample Applications
    const [sampleStatus, setSampleStatus] = useState("ALL");
    const [sampleItems, setSampleItems] = useState<SampleApplicationItem[]>([]);
    const [sampleLoading, setSampleLoading] = useState(false);
    const [sampleMessage, setSampleMessage] = useState<string | null>(null);
    const [sampleError, setSampleError] = useState<string | null>(null);
    const [sampleBusyId, setSampleBusyId] = useState<string | null>(null);
    const [rejectingSampleId, setRejectingSampleId] = useState<string | null>(
        null,
    );
    const [rejectReason, setRejectReason] = useState("");

    // Tab 4: Discover Creators
    const [discoverKeyword, setDiscoverKeyword] = useState("skincare");
    const [discoverMinFollowers, setDiscoverMinFollowers] = useState("0");
    const [discoverItems, setDiscoverItems] = useState<DiscoveredCreatorItem[]>(
        [],
    );
    const [discoverLoading, setDiscoverLoading] = useState(false);
    const [discoverMessage, setDiscoverMessage] = useState<string | null>(null);
    const [discoverError, setDiscoverError] = useState<string | null>(null);
    const [importingHandle, setImportingHandle] = useState<string | null>(null);
    const [discoverQueried, setDiscoverQueried] = useState(false);

    // Tab 5: Inbox Chat
    const [inboxFilter, setInboxFilter] = useState<
        "ALL" | "UNREAD" | "UNREPLIED"
    >("ALL");
    const [conversations, setConversations] = useState<ConversationItem[]>([]);
    const [inboxLoading, setInboxLoading] = useState(false);
    const [inboxError, setInboxError] = useState<string | null>(null);
    const [selectedConvId, setSelectedConvId] = useState<string | null>(null);
    const [messages, setMessages] = useState<ChatMessageItem[]>([]);
    const [messagesLoading, setMessagesLoading] = useState(false);
    const [composerText, setComposerText] = useState("");
    const [sendingMsg, setSendingMsg] = useState(false);
    const [newChatCreator, setNewChatCreator] = useState("");
    const [startingChat, setStartingChat] = useState(false);
    const [inboxCardMode, setInboxCardMode] = useState<
        null | "product" | "target"
    >(null);
    const [inboxSelectedProductId, setInboxSelectedProductId] = useState("");
    const [inboxSelectedTargetId, setInboxSelectedTargetId] = useState("");
    const [draftingAiReply, setDraftingAiReply] = useState(false);
    const [markingRead, setMarkingRead] = useState(false);

    // Tab 1 lanjutan: Aturan Sampel dan Kreator Open Collaboration
    const [sampleRuleTarget, setSampleRuleTarget] = useState<{
        product_id: string;
        title: string;
    } | null>(null);
    const [sampleRuleData, setSampleRuleData] = useState<OpenSampleRule | null>(
        null,
    );
    const [sampleRuleLoading, setSampleRuleLoading] = useState(false);
    const [sampleRuleSaving, setSampleRuleSaving] = useState(false);
    const [sampleRuleError, setSampleRuleError] = useState<string | null>(null);

    const [openCreatorsTarget, setOpenCreatorsTarget] = useState<{
        open_collaboration_id: string;
        product_id: string;
        title: string;
    } | null>(null);
    const [openCreatorsList, setOpenCreatorsList] = useState<
        OpenCreatorContentItem[]
    >([]);
    const [openCreatorsTotal, setOpenCreatorsTotal] = useState(0);
    const [openCreatorsLoading, setOpenCreatorsLoading] = useState(false);
    const [openCreatorsError, setOpenCreatorsError] = useState<string | null>(
        null,
    );
    const [removingOpenCreatorId, setRemovingOpenCreatorId] = useState<
        string | null
    >(null);

    // Tab 2 lanjutan: Filter, Detail 50 Kreator, Link Undangan, Edit, dan Hapus Target Collaboration
    const [targetStatus, setTargetStatus] = useState<
        "ONGOING" | "EXPIRING" | "COMPLETED" | "CANCELING"
    >("ONGOING");
    const [targetKeyword, setTargetKeyword] = useState("");
    const [targetFreeSampleOnly, setTargetFreeSampleOnly] = useState(false);
    const [targetDetailOpen, setTargetDetailOpen] = useState(false);
    const [targetDetail, setTargetDetail] = useState<TargetCollabDetail | null>(
        null,
    );
    const [targetDetailLoading, setTargetDetailLoading] = useState(false);
    const [targetDetailError, setTargetDetailError] = useState<string | null>(
        null,
    );
    const [editingTarget, setEditingTarget] = useState<TargetCollabItem | null>(
        null,
    );
    const [targetUpdating, setTargetUpdating] = useState(false);
    const [confirmDeleteTargetId, setConfirmDeleteTargetId] = useState<
        string | null
    >(null);
    const [deletingTargetId, setDeletingTargetId] = useState<string | null>(
        null,
    );
    const [generatingLinkId, setGeneratingLinkId] = useState<string | null>(
        null,
    );

    // Tab 3 lanjutan: Pemenuhan Konten Sampel
    const [fulfillmentTarget, setFulfillmentTarget] = useState<{
        application_id: string;
        creator_username: string;
        product_title: string;
    } | null>(null);
    const [fulfillmentItems, setFulfillmentItems] = useState<
        SampleFulfillmentItem[]
    >([]);
    const [fulfillmentLoading, setFulfillmentLoading] = useState(false);
    const [fulfillmentMessage, setFulfillmentMessage] = useState<string | null>(
        null,
    );
    const [fulfillmentError, setFulfillmentError] = useState<string | null>(
        null,
    );

    // Tab 4 lanjutan: Filter Demografi, Urutkan, Paginasi, dan Detail Performa Kreator
    const [discoverGender, setDiscoverGender] = useState<"" | "MALE" | "FEMALE">(
        "",
    );
    const [discoverAge, setDiscoverAge] = useState("");
    const [discoverSortBy, setDiscoverSortBy] = useState<
        "" | "FOLLOWERS" | "VIEWS" | "GMV"
    >("");
    const [discoverNextPageToken, setDiscoverNextPageToken] = useState<
        string | null
    >(null);
    const [discoverSearchKey, setDiscoverSearchKey] = useState<string | null>(
        null,
    );
    const [discoverLoadingMore, setDiscoverLoadingMore] = useState(false);
    const [perfOpen, setPerfOpen] = useState(false);
    const [perfProfile, setPerfProfile] =
        useState<CreatorPerformanceProfile | null>(null);
    const [perfLoading, setPerfLoading] = useState(false);
    const [perfError, setPerfError] = useState<string | null>(null);

    // Tab 6: Pesanan Affiliate
    const [orderStatus, setOrderStatus] = useState("ALL");
    const [orderSearch, setOrderSearch] = useState("");
    const [orderItems, setOrderItems] = useState<AffiliateOrderItem[]>([]);
    const [orderSummary, setOrderSummary] = useState<AffiliateOrdersSummary>({
        total_orders: 0,
        total_units: 0,
        gmv: null,
        commission: null,
    });
    const [ordersLastSyncedAt, setOrdersLastSyncedAt] = useState<string | null>(
        null,
    );
    const [ordersLoading, setOrdersLoading] = useState(false);
    const [ordersSyncing, setOrdersSyncing] = useState(false);
    const [ordersError, setOrdersError] = useState<string | null>(null);

    const flash = useCallback((tone: "success" | "error", text: string) => {
        setBanner({ tone, text });
    }, []);

    // Muat data bootstrap (produk TikTok JUNSO dan daftar kreator CRM) 1x saat komponen tampil.
    const loadBootstrap = useCallback(async () => {
        try {
            const res = await fetch("/affiliates/tiktok-platform/bootstrap", {
                headers: { Accept: "application/json" },
            });
            if (!res.ok) return;
            const data = (await res.json()) as BootstrapData;
            setBootstrap(data);
            if (data.tiktok_products.length > 0) {
                setOpenProductId((prev) =>
                    prev ? prev : data.tiktok_products[0].product_id,
                );
                setTargetProducts((prev) =>
                    prev.length === 1 && prev[0].product_id === ""
                        ? [
                              {
                                  product_id:
                                      data.tiktok_products[0].product_id,
                                  commission_percent: "15",
                              },
                          ]
                        : prev,
                );
            }
        } catch {
            // Diabaikan agar tidak memblokir halaman utama.
        }
    }, []);

    useEffect(() => {
        void loadBootstrap();
    }, [loadBootstrap]);

    useEffect(() => {
        if (initial.fromQuery && containerRef.current) {
            containerRef.current.scrollIntoView({
                behavior: "smooth",
                block: "start",
            });
        }
    }, [initial.fromQuery]);

    const switchTab = (tab: PlatformTabKey) => {
        setActiveTab(tab);
        if (syncUrl && typeof window !== "undefined") {
            const url = new URL(window.location.href);
            url.searchParams.set("platform", tab);
            window.history.replaceState({}, "", url.toString());
        }
    };

    const loadOpenCollaborations = useCallback(async (searchTerm = "") => {
        setOpenLoading(true);
        setOpenError(null);
        try {
            const qs = searchTerm.trim()
                ? `?search=${encodeURIComponent(searchTerm.trim())}`
                : "";
            const res = await fetch(
                `/affiliates/tiktok-platform/open-collaborations${qs}`,
                { headers: { Accept: "application/json" } },
            );
            const data = await res.json();
            if (data.ok) {
                setOpenItems(Array.isArray(data.items) ? data.items : []);
                setOpenMessage(data.message ?? null);
            } else {
                setOpenError(
                    data.message ?? "Gagal memuat Open Collaboration TikTok.",
                );
            }
        } catch {
            setOpenError("Koneksi ke server terputus saat memuat Open Collab.");
        } finally {
            setOpenLoading(false);
        }
    }, []);

    const loadTargetCollaborations = useCallback(
        async (
            status: "ONGOING" | "EXPIRING" | "COMPLETED" | "CANCELING" = "ONGOING",
            keyword = "",
            freeSampleOnly = false,
        ) => {
            setTargetLoading(true);
            setTargetError(null);
            try {
                const params = new URLSearchParams({ status });
                if (keyword.trim()) params.set("keyword", keyword.trim());
                if (freeSampleOnly)
                    params.set("free_sample", "WITH_FREE_SAMPLE");
                const res = await fetch(
                    `/affiliates/tiktok-platform/target-collaborations?${params.toString()}`,
                    { headers: { Accept: "application/json" } },
                );
                const data = await res.json();
                if (data.ok) {
                    setTargetItems(Array.isArray(data.items) ? data.items : []);
                    setTargetMessage(data.message ?? null);
                } else {
                    setTargetError(
                        data.message ??
                            "Gagal memuat Target Collaboration TikTok.",
                    );
                }
            } catch {
                setTargetError(
                    "Koneksi ke server terputus saat memuat Target Collab.",
                );
            } finally {
                setTargetLoading(false);
            }
        },
        [],
    );

    const loadSampleApplications = useCallback(async (statusFilter: string) => {
        setSampleLoading(true);
        setSampleError(null);
        try {
            const res = await fetch(
                `/affiliates/tiktok-platform/sample-applications?status=${encodeURIComponent(statusFilter)}`,
                { headers: { Accept: "application/json" } },
            );
            const data = await res.json();
            if (data.ok) {
                setSampleItems(Array.isArray(data.items) ? data.items : []);
                setSampleMessage(data.message ?? null);
            } else {
                setSampleError(
                    data.message ?? "Gagal memuat pengajuan sampel TikTok.",
                );
            }
        } catch {
            setSampleError(
                "Koneksi ke server terputus saat memuat pengajuan sampel.",
            );
        } finally {
            setSampleLoading(false);
        }
    }, []);

    const runDiscoverCreators = useCallback(
        async (
            kw: string,
            minFol: string,
            opts?: {
                gender?: string;
                age?: string;
                sortBy?: string;
                pageToken?: string | null;
                searchKey?: string | null;
                append?: boolean;
            },
        ) => {
            const isAppend = Boolean(opts?.append);
            if (isAppend) {
                setDiscoverLoadingMore(true);
            } else {
                setDiscoverLoading(true);
                setDiscoverNextPageToken(null);
                setDiscoverSearchKey(null);
            }
            setDiscoverError(null);
            setDiscoverQueried(true);
            try {
                const params = new URLSearchParams();
                if (kw.trim()) params.set("keyword", kw.trim());
                if (Number(minFol) > 0) params.set("min_followers", minFol);
                if (opts?.gender) params.set("gender", opts.gender);
                if (opts?.age) params.set("age_segment", opts.age);
                if (opts?.sortBy) params.set("sort_by", opts.sortBy);
                if (opts?.pageToken) params.set("page_token", opts.pageToken);
                if (opts?.searchKey) params.set("search_key", opts.searchKey);
                const res = await fetch(
                    `/affiliates/tiktok-platform/creators/discover?${params.toString()}`,
                    { headers: { Accept: "application/json" } },
                );
                const data = await res.json();
                if (data.ok) {
                    const rows = Array.isArray(data.creators)
                        ? (data.creators as DiscoveredCreatorItem[])
                        : [];
                    setDiscoverItems((prev) =>
                        isAppend ? [...prev, ...rows] : rows,
                    );
                    setDiscoverNextPageToken(data.next_page_token ?? null);
                    setDiscoverSearchKey(data.search_key ?? null);
                    setDiscoverMessage(data.message ?? null);
                } else {
                    setDiscoverError(
                        data.message ??
                            "Gagal mencari kreator di TikTok Creator Marketplace.",
                    );
                }
            } catch {
                setDiscoverError(
                    "Koneksi ke server terputus saat mencari kreator.",
                );
            } finally {
                setDiscoverLoading(false);
                setDiscoverLoadingMore(false);
            }
        },
        [],
    );

    const loadAffiliateOrders = useCallback(
        async (status = "ALL", search = "") => {
            setOrdersLoading(true);
            setOrdersError(null);
            try {
                const params = new URLSearchParams({ status });
                if (search.trim()) params.set("search", search.trim());
                const res = await fetch(
                    `/affiliates/tiktok-platform/orders?${params.toString()}`,
                    { headers: { Accept: "application/json" } },
                );
                const data = await res.json();
                if (data.ok) {
                    setOrderItems(
                        Array.isArray(data.orders) ? data.orders : [],
                    );
                    if (data.summary) {
                        setOrderSummary(data.summary);
                    }
                    setOrdersLastSyncedAt(data.last_synced_at ?? null);
                } else {
                    setOrdersError(
                        data.message ?? "Gagal memuat pesanan affiliate.",
                    );
                }
            } catch {
                setOrdersError(
                    "Koneksi ke server terputus saat memuat pesanan affiliate.",
                );
            } finally {
                setOrdersLoading(false);
            }
        },
        [],
    );

    const loadConversations = useCallback(
        async (filter: "ALL" | "UNREAD" | "UNREPLIED") => {
            setInboxLoading(true);
            setInboxError(null);
            try {
                const res = await fetch(
                    `/affiliates/tiktok-platform/conversations?status=${filter}`,
                    { headers: { Accept: "application/json" } },
                );
                const data = await res.json();
                if (data.ok) {
                    const list = Array.isArray(data.conversations)
                        ? (data.conversations as ConversationItem[])
                        : [];
                    setConversations(list);
                    setSelectedConvId((prev) =>
                        prev && list.some((c) => c.conversation_id === prev)
                            ? prev
                            : (list[0]?.conversation_id ?? null),
                    );
                } else {
                    setInboxError(
                        data.message ??
                            "Gagal memuat percakapan kreator TikTok.",
                    );
                }
            } catch {
                setInboxError(
                    "Koneksi ke server terputus saat memuat Inbox Kreator.",
                );
            } finally {
                setInboxLoading(false);
            }
        },
        [],
    );

    const loadMessages = useCallback(async (conversationId: string) => {
        setMessagesLoading(true);
        try {
            const res = await fetch(
                `/affiliates/tiktok-platform/conversations/${encodeURIComponent(conversationId)}/messages`,
                { headers: { Accept: "application/json" } },
            );
            const data = await res.json();
            if (data.ok) {
                setMessages(Array.isArray(data.messages) ? data.messages : []);
            }
        } catch {
            // Biarkan pesan terakhir tampil.
        } finally {
            setMessagesLoading(false);
        }
    }, []);

    // Muat data otomatis saat berpindah tab (jika TikTok tersambung).
    useEffect(() => {
        if (!tiktokConnected) return;
        if (activeTab === "open") {
            void loadOpenCollaborations(openSearch);
        } else if (activeTab === "target") {
            void loadTargetCollaborations(
                targetStatus,
                targetKeyword,
                targetFreeSampleOnly,
            );
        } else if (activeTab === "samples") {
            void loadSampleApplications(sampleStatus);
        } else if (activeTab === "discover" && !discoverQueried) {
            void runDiscoverCreators(discoverKeyword, discoverMinFollowers, {
                gender: discoverGender,
                age: discoverAge,
                sortBy: discoverSortBy,
            });
        } else if (activeTab === "inbox") {
            void loadConversations(inboxFilter);
        } else if (activeTab === "orders") {
            void loadAffiliateOrders(orderStatus, orderSearch);
        }
    }, [
        activeTab,
        tiktokConnected,
        targetStatus,
        targetFreeSampleOnly,
        sampleStatus,
        inboxFilter,
        orderStatus,
        discoverQueried,
        discoverKeyword,
        discoverMinFollowers,
        discoverGender,
        discoverAge,
        discoverSortBy,
        openSearch,
        targetKeyword,
        orderSearch,
        loadOpenCollaborations,
        loadTargetCollaborations,
        loadSampleApplications,
        runDiscoverCreators,
        loadConversations,
        loadAffiliateOrders,
    ]);

    const handleMarkConversationRead = useCallback(
        async (conversationId: string, silent = false) => {
            setMarkingRead(true);
            try {
                const res = await fetch(
                    `/affiliates/tiktok-platform/conversations/${encodeURIComponent(conversationId)}/read`,
                    {
                        method: "POST",
                        headers: {
                            Accept: "application/json",
                            ...csrfHeaders(),
                        },
                    },
                );
                const data = await res.json();
                if (res.ok && data.ok) {
                    setConversations((prev) =>
                        prev.map((c) =>
                            c.conversation_id === conversationId
                                ? { ...c, unread_count: 0 }
                                : c,
                        ),
                    );
                    if (!silent) {
                        flash("success", "Percakapan ditandai sudah dibaca.");
                    }
                } else if (!silent) {
                    flash(
                        "error",
                        data.message ?? "Gagal menandai pesan sudah dibaca.",
                    );
                }
            } catch {
                if (!silent) {
                    flash("error", "Koneksi terputus saat menandai dibaca.");
                }
            } finally {
                setMarkingRead(false);
            }
        },
        [flash],
    );

    const conversationsRef = useRef<ConversationItem[]>([]);
    useEffect(() => {
        conversationsRef.current = conversations;
    }, [conversations]);

    useEffect(() => {
        if (activeTab === "inbox" && selectedConvId) {
            void loadMessages(selectedConvId);
            const selected = conversationsRef.current.find(
                (c) => c.conversation_id === selectedConvId,
            );
            if (selected && selected.unread_count > 0) {
                void handleMarkConversationRead(selectedConvId, true);
            }
        } else if (!selectedConvId) {
            setMessages([]);
        }
    }, [activeTab, selectedConvId, loadMessages, handleMarkConversationRead]);

    // Handlers
    const handleSaveOpenCollab = async (e: React.FormEvent) => {
        e.preventDefault();
        const pid =
            openProductId === "__manual__"
                ? openManualProductId.trim()
                : openProductId.trim();
        if (!pid) {
            flash("error", "Pilih produk TikTok Shop JUNSO terlebih dahulu.");
            return;
        }
        setOpenSaving(true);
        try {
            const res = await fetch(
                "/affiliates/tiktok-platform/open-collaborations",
                {
                    method: "POST",
                    headers: {
                        "Content-Type": "application/json",
                        Accept: "application/json",
                        ...csrfHeaders(),
                    },
                    body: JSON.stringify({
                        product_id: pid,
                        commission_percent: Number(openCommission),
                        require_approval: openRequireApproval,
                    }),
                },
            );
            const data = await res.json();
            if (res.ok && data.ok) {
                flash(
                    "success",
                    data.message ?? "Open Collaboration disimpan.",
                );
                setOpenFormOpen(false);
                void loadOpenCollaborations(openSearch);
            } else {
                flash(
                    "error",
                    data.message ?? "Gagal menyimpan Open Collaboration.",
                );
            }
        } catch {
            flash(
                "error",
                "Gagal terhubung ke server saat menyimpan komisi Open Collab.",
            );
        } finally {
            setOpenSaving(false);
        }
    };

    const handleDeleteOpenCollab = async (productId: string) => {
        setOpenDeletingId(productId);
        try {
            const res = await fetch(
                `/affiliates/tiktok-platform/open-collaborations/${encodeURIComponent(productId)}`,
                {
                    method: "DELETE",
                    headers: {
                        Accept: "application/json",
                        ...csrfHeaders(),
                    },
                },
            );
            const data = await res.json();
            if (res.ok && data.ok) {
                flash(
                    "success",
                    data.message ?? "Produk dikeluarkan dari Open Collab.",
                );
                void loadOpenCollaborations(openSearch);
            } else {
                flash(
                    "error",
                    data.message ?? "Gagal mengeluarkan produk Open Collab.",
                );
            }
        } catch {
            flash("error", "Gagal menghubungi server.");
        } finally {
            setOpenDeletingId(null);
        }
    };

    const handleCreateTargetCollab = async (e: React.FormEvent) => {
        e.preventDefault();
        const validProducts = targetProducts
            .filter((p) => p.product_id.trim() !== "")
            .map((p) => ({
                product_id: p.product_id.trim(),
                commission_percent: Number(p.commission_percent),
            }));
        if (validProducts.length === 0) {
            flash("error", "Pilih minimal 1 produk JUNSO.");
            return;
        }
        const manualList = targetManualCreators
            .split(/[\n,]+/)
            .map((s) => s.trim())
            .filter(Boolean);
        const allCreators = Array.from(
            new Set([...targetSelectedCreators, ...manualList]),
        );

        setTargetSaving(true);
        setTargetCreatedLink(null);
        try {
            const res = await fetch(
                "/affiliates/tiktok-platform/target-collaborations",
                {
                    method: "POST",
                    headers: {
                        "Content-Type": "application/json",
                        Accept: "application/json",
                        ...csrfHeaders(),
                    },
                    body: JSON.stringify({
                        name: targetName.trim(),
                        start_date: targetStartDate,
                        end_date: targetEndDate,
                        message: targetInviteMessage.trim(),
                        has_free_sample: targetFreeSample,
                        is_sample_approval_exempt: targetAutoApproveSample,
                        products: validProducts,
                        creators: allCreators,
                    }),
                },
            );
            const data = await res.json();
            if (res.ok && data.ok) {
                flash(
                    "success",
                    data.message ?? "Target Collaboration berhasil dibuat.",
                );
                if (data.share_link) {
                    setTargetCreatedLink(String(data.share_link));
                }
                setTargetName("");
                setTargetSelectedCreators([]);
                setTargetManualCreators("");
                setTargetFormOpen(false);
                void loadTargetCollaborations(
                    targetStatus,
                    targetKeyword,
                    targetFreeSampleOnly,
                );
            } else {
                flash(
                    "error",
                    data.message ?? "Gagal membuat Target Collaboration.",
                );
            }
        } catch {
            flash(
                "error",
                "Gagal terhubung ke server saat membuat kampanye Target Collab.",
            );
        } finally {
            setTargetSaving(false);
        }
    };

    const handleReviewSample = async (
        applicationId: string,
        decision: "APPROVE" | "REJECT",
        reason = "",
    ) => {
        setSampleBusyId(applicationId);
        try {
            const res = await fetch(
                `/affiliates/tiktok-platform/sample-applications/${encodeURIComponent(applicationId)}/review`,
                {
                    method: "POST",
                    headers: {
                        "Content-Type": "application/json",
                        Accept: "application/json",
                        ...csrfHeaders(),
                    },
                    body: JSON.stringify({
                        decision,
                        reject_reason: reason.trim() || undefined,
                    }),
                },
            );
            const data = await res.json();
            if (res.ok && data.ok) {
                flash("success", data.message ?? "Keputusan sampel tersimpan.");
                setRejectingSampleId(null);
                setRejectReason("");
                void loadSampleApplications(sampleStatus);
            } else {
                flash(
                    "error",
                    data.message ?? "Gagal memproses keputusan sampel.",
                );
            }
        } catch {
            flash("error", "Gagal menghubungi server saat review sampel.");
        } finally {
            setSampleBusyId(null);
        }
    };

    const handleImportCreator = async (creator: DiscoveredCreatorItem) => {
        setImportingHandle(creator.username);
        try {
            const res = await fetch(
                "/affiliates/tiktok-platform/creators/import",
                {
                    method: "POST",
                    headers: {
                        "Content-Type": "application/json",
                        Accept: "application/json",
                        ...csrfHeaders(),
                    },
                    body: JSON.stringify({
                        username: creator.username,
                        nickname: creator.nickname,
                        creator_open_id: creator.creator_open_id,
                        creator_user_id: creator.creator_user_id,
                        avatar_url: creator.avatar_url,
                        creator_level: creator.creator_level,
                        followers: creator.followers,
                        avg_video_views: creator.avg_video_views,
                        avg_live_views: creator.avg_live_views,
                        gmv: creator.gmv,
                    }),
                },
            );
            const data = await res.json();
            if (res.ok && data.ok) {
                flash("success", data.message ?? "Kreator disimpan ke CRM.");
                setDiscoverItems((prev) =>
                    prev.map((c) =>
                        c.handle_normalized === creator.handle_normalized
                            ? {
                                  ...c,
                                  in_crm: true,
                                  crm_submission_id: data.submission_id ?? null,
                              }
                            : c,
                    ),
                );
                void loadBootstrap();
                onCreatorImported?.();
            } else {
                flash("error", data.message ?? "Gagal menyimpan kreator.");
            }
        } catch {
            flash("error", "Gagal menghubungi server.");
        } finally {
            setImportingHandle(null);
        }
    };

    const handleOpenChatWithCreator = async (creatorIdentifier: string) => {
        if (!creatorIdentifier.trim()) return;
        setStartingChat(true);
        try {
            const res = await fetch(
                "/affiliates/tiktok-platform/conversations",
                {
                    method: "POST",
                    headers: {
                        "Content-Type": "application/json",
                        Accept: "application/json",
                        ...csrfHeaders(),
                    },
                    body: JSON.stringify({ creator: creatorIdentifier.trim() }),
                },
            );
            const data = await res.json();
            if (res.ok && data.ok && data.conversation_id) {
                switchTab("inbox");
                setNewChatCreator("");
                await loadConversations(inboxFilter);
                setSelectedConvId(String(data.conversation_id));
                flash("success", data.message ?? "Ruang chat kreator dibuka.");
            } else {
                flash(
                    "error",
                    data.message ?? "Gagal membuka chat dengan kreator.",
                );
            }
        } catch {
            flash("error", "Gagal menghubungi server saat membuka chat.");
        } finally {
            setStartingChat(false);
        }
    };

    const handleSendMessage = async (e: React.FormEvent) => {
        e.preventDefault();
        if (!selectedConvId || !composerText.trim()) return;
        setSendingMsg(true);
        const textToSend = composerText.trim();
        try {
            const res = await fetch(
                `/affiliates/tiktok-platform/conversations/${encodeURIComponent(selectedConvId)}/messages`,
                {
                    method: "POST",
                    headers: {
                        "Content-Type": "application/json",
                        Accept: "application/json",
                        ...csrfHeaders(),
                    },
                    body: JSON.stringify({ content: textToSend }),
                },
            );
            const data = await res.json();
            if (res.ok && data.ok) {
                setComposerText("");
                setMessages((prev) => [
                    ...prev,
                    {
                        message_id:
                            data.message_id || `local_${Date.now()}`,
                        sender_role: "SELLER",
                        sender_name: shopName ?? "JUNSO STORE",
                        type: "TEXT",
                        content: textToSend,
                        sent_at: new Date().toISOString(),
                    },
                ]);
                void loadMessages(selectedConvId);
            } else {
                flash("error", data.message ?? "Gagal mengirim pesan.");
            }
        } catch {
            flash("error", "Koneksi terputus saat mengirim pesan.");
        } finally {
            setSendingMsg(false);
        }
    };

    const handleOpenSampleRule = async (item: OpenCollabItem) => {
        setOpenCreatorsTarget(null);
        setSampleRuleTarget({
            product_id: item.product_id,
            title: item.title,
        });
        setSampleRuleData(null);
        setSampleRuleError(null);
        setSampleRuleLoading(true);
        try {
            const res = await fetch(
                `/affiliates/tiktok-platform/open-collaborations/sample-rules?product_ids=${encodeURIComponent(item.product_id)}`,
                { headers: { Accept: "application/json" } },
            );
            const data = await res.json();
            if (res.ok && data.ok) {
                const map = (data.rules ?? {}) as Record<
                    string,
                    OpenSampleRule
                >;
                setSampleRuleData(map[item.product_id] ?? null);
            } else {
                setSampleRuleError(
                    data.message ?? "Gagal memuat aturan sampel produk.",
                );
            }
        } catch {
            setSampleRuleError(
                "Koneksi terputus saat memuat aturan sampel produk.",
            );
        } finally {
            setSampleRuleLoading(false);
        }
    };

    const handleSaveOpenSampleRule = async (payload: {
        product_id: string;
        sample_quota: number;
        is_sample_time_unlimited: boolean;
        min_follower_count: number;
        min_avg_video_views: number;
        predicted_fulfillment_rank: string;
        refundable_enabled: boolean;
        refundable_min_sales: number;
    }) => {
        setSampleRuleSaving(true);
        try {
            const res = await fetch(
                "/affiliates/tiktok-platform/open-collaborations/sample-rules",
                {
                    method: "POST",
                    headers: {
                        "Content-Type": "application/json",
                        Accept: "application/json",
                        ...csrfHeaders(),
                    },
                    body: JSON.stringify(payload),
                },
            );
            const data = await res.json();
            if (res.ok && data.ok) {
                flash(
                    "success",
                    data.message ?? "Aturan sampel Open Collaboration disimpan.",
                );
                setSampleRuleTarget(null);
            } else {
                flash(
                    "error",
                    data.message ?? "Gagal menyimpan aturan sampel produk.",
                );
            }
        } catch {
            flash("error", "Koneksi terputus saat menyimpan aturan sampel.");
        } finally {
            setSampleRuleSaving(false);
        }
    };

    const handleOpenCreators = async (item: OpenCollabItem) => {
        setSampleRuleTarget(null);
        setOpenCreatorsTarget({
            open_collaboration_id: item.open_collaboration_id,
            product_id: item.product_id,
            title: item.title,
        });
        setOpenCreatorsList([]);
        setOpenCreatorsTotal(0);
        setOpenCreatorsError(null);
        setOpenCreatorsLoading(true);
        try {
            const res = await fetch(
                `/affiliates/tiktok-platform/open-collaborations/creators?product_id=${encodeURIComponent(item.product_id)}`,
                { headers: { Accept: "application/json" } },
            );
            const data = await res.json();
            if (res.ok && data.ok) {
                setOpenCreatorsList(
                    Array.isArray(data.creators) ? data.creators : [],
                );
                setOpenCreatorsTotal(Number(data.total_count ?? 0));
            } else {
                setOpenCreatorsError(
                    data.message ??
                        "Gagal memuat kreator untuk produk Open Collab ini.",
                );
            }
        } catch {
            setOpenCreatorsError(
                "Koneksi terputus saat memuat daftar kreator Open Collab.",
            );
        } finally {
            setOpenCreatorsLoading(false);
        }
    };

    const handleRemoveOpenCreator = async (
        openCollaborationId: string,
        creatorOpenId: string,
        productId: string,
    ) => {
        setRemovingOpenCreatorId(creatorOpenId);
        try {
            const res = await fetch(
                `/affiliates/tiktok-platform/open-collaborations/${encodeURIComponent(openCollaborationId)}/remove-creator`,
                {
                    method: "POST",
                    headers: {
                        "Content-Type": "application/json",
                        Accept: "application/json",
                        ...csrfHeaders(),
                    },
                    body: JSON.stringify({
                        creator_open_id: creatorOpenId,
                        product_id: productId,
                    }),
                },
            );
            const data = await res.json();
            if (res.ok && data.ok) {
                flash(
                    "success",
                    data.message ?? "Kreator berhasil dicabut dari produk.",
                );
                setOpenCreatorsList((prev) =>
                    prev.filter((c) => c.creator_open_id !== creatorOpenId),
                );
                setOpenCreatorsTotal((n) => Math.max(0, n - 1));
                void loadOpenCollaborations(openSearch);
            } else {
                flash(
                    "error",
                    data.message ??
                        "Gagal mencabut kreator dari Open Collaboration.",
                );
            }
        } catch {
            flash("error", "Koneksi terputus saat mencabut kreator.");
        } finally {
            setRemovingOpenCreatorId(null);
        }
    };

    const handleViewTargetDetail = async (collaborationId: string) => {
        setEditingTarget(null);
        setTargetDetailOpen(true);
        setTargetDetail(null);
        setTargetDetailError(null);
        setTargetDetailLoading(true);
        try {
            const res = await fetch(
                `/affiliates/tiktok-platform/target-collaborations/${encodeURIComponent(collaborationId)}`,
                { headers: { Accept: "application/json" } },
            );
            const data = await res.json();
            if (res.ok && data.ok && data.detail) {
                setTargetDetail(data.detail as TargetCollabDetail);
            } else {
                setTargetDetailError(
                    data.message ?? "Gagal memuat detail Target Collaboration.",
                );
            }
        } catch {
            setTargetDetailError(
                "Koneksi terputus saat memuat detail kampanye.",
            );
        } finally {
            setTargetDetailLoading(false);
        }
    };

    const handleGenerateTargetLink = async (collaborationId: string) => {
        setGeneratingLinkId(collaborationId);
        try {
            const res = await fetch(
                `/affiliates/tiktok-platform/target-collaborations/${encodeURIComponent(collaborationId)}/link`,
                {
                    method: "POST",
                    headers: {
                        Accept: "application/json",
                        ...csrfHeaders(),
                    },
                },
            );
            const data = await res.json();
            if (res.ok && data.ok && data.link) {
                setTargetCreatedLink(String(data.link));
                try {
                    await navigator.clipboard.writeText(String(data.link));
                    setCopiedLink(true);
                    setTimeout(() => setCopiedLink(false), 2000);
                } catch {
                    // Clipboard opsional jika browser membatasi.
                }
                flash(
                    "success",
                    "Link undangan resmi Target Collaboration siap dibagikan.",
                );
            } else {
                flash(
                    "error",
                    data.message ?? "Gagal membuat link undangan kampanye.",
                );
            }
        } catch {
            flash("error", "Koneksi terputus saat membuat link undangan.");
        } finally {
            setGeneratingLinkId(null);
        }
    };

    const handleUpdateTargetCollab = async (
        collaborationId: string,
        payload: {
            name: string;
            end_date?: string;
            message: string;
            has_free_sample: boolean;
            is_sample_approval_exempt: boolean;
            creators?: string[];
        },
    ) => {
        setTargetUpdating(true);
        try {
            const res = await fetch(
                `/affiliates/tiktok-platform/target-collaborations/${encodeURIComponent(collaborationId)}`,
                {
                    method: "PUT",
                    headers: {
                        "Content-Type": "application/json",
                        Accept: "application/json",
                        ...csrfHeaders(),
                    },
                    body: JSON.stringify(payload),
                },
            );
            const data = await res.json();
            if (res.ok && data.ok) {
                flash(
                    "success",
                    data.message ?? "Kampanye Target Collaboration diperbarui.",
                );
                setEditingTarget(null);
                void loadTargetCollaborations(
                    targetStatus,
                    targetKeyword,
                    targetFreeSampleOnly,
                );
            } else {
                flash(
                    "error",
                    data.message ?? "Gagal memperbarui kampanye Target Collab.",
                );
            }
        } catch {
            flash("error", "Koneksi terputus saat memperbarui kampanye.");
        } finally {
            setTargetUpdating(false);
        }
    };

    const handleDeleteTargetCollab = async (collaborationId: string) => {
        setDeletingTargetId(collaborationId);
        try {
            const res = await fetch(
                `/affiliates/tiktok-platform/target-collaborations/${encodeURIComponent(collaborationId)}`,
                {
                    method: "DELETE",
                    headers: {
                        Accept: "application/json",
                        ...csrfHeaders(),
                    },
                },
            );
            const data = await res.json();
            if (res.ok && data.ok) {
                flash(
                    "success",
                    data.message ?? "Kampanye Target Collaboration dihapus.",
                );
                setConfirmDeleteTargetId(null);
                if (targetDetail?.id === collaborationId) {
                    setTargetDetailOpen(false);
                    setTargetDetail(null);
                }
                void loadTargetCollaborations(
                    targetStatus,
                    targetKeyword,
                    targetFreeSampleOnly,
                );
            } else {
                flash(
                    "error",
                    data.message ?? "Gagal menghapus kampanye Target Collab.",
                );
            }
        } catch {
            flash("error", "Koneksi terputus saat menghapus kampanye.");
        } finally {
            setDeletingTargetId(null);
        }
    };

    const handleCheckFulfillments = async (app: SampleApplicationItem) => {
        setFulfillmentTarget({
            application_id: app.application_id,
            creator_username: app.creator_username,
            product_title: app.product_title,
        });
        setFulfillmentItems([]);
        setFulfillmentMessage(null);
        setFulfillmentError(null);
        setFulfillmentLoading(true);
        try {
            const res = await fetch(
                `/affiliates/tiktok-platform/sample-applications/${encodeURIComponent(app.application_id)}/fulfillments`,
                { headers: { Accept: "application/json" } },
            );
            const data = await res.json();
            if (res.ok && data.ok) {
                setFulfillmentItems(
                    Array.isArray(data.fulfillments) ? data.fulfillments : [],
                );
                setFulfillmentMessage(data.message ?? null);
            } else {
                setFulfillmentError(
                    data.message ?? "Gagal memeriksa pemenuhan konten sampel.",
                );
            }
        } catch {
            setFulfillmentError(
                "Koneksi terputus saat memeriksa pemenuhan konten sampel.",
            );
        } finally {
            setFulfillmentLoading(false);
        }
    };

    const handleViewCreatorPerformance = async (
        creator: DiscoveredCreatorItem,
    ) => {
        const cid = creator.creator_user_id || creator.creator_open_id;
        if (!cid) return;
        setPerfOpen(true);
        setPerfProfile(null);
        setPerfError(null);
        setPerfLoading(true);
        try {
            const res = await fetch(
                `/affiliates/tiktok-platform/creators/${encodeURIComponent(cid)}/performance`,
                { headers: { Accept: "application/json" } },
            );
            const data = await res.json();
            if (res.ok && data.ok && data.creator) {
                setPerfProfile(data.creator as CreatorPerformanceProfile);
            } else {
                setPerfError(
                    data.message ?? "Gagal memuat detail performa kreator.",
                );
            }
        } catch {
            setPerfError(
                "Koneksi terputus saat memuat detail performa kreator.",
            );
        } finally {
            setPerfLoading(false);
        }
    };

    const handleSendRichCard = async (
        cardType: "PRODUCT_CARD" | "TARGET_COLLABORATION_CARD",
    ) => {
        if (!selectedConvId) return;
        const pid =
            cardType === "PRODUCT_CARD" ? inboxSelectedProductId.trim() : "";
        const tid =
            cardType === "TARGET_COLLABORATION_CARD"
                ? inboxSelectedTargetId.trim()
                : "";
        if (cardType === "PRODUCT_CARD" && !pid) {
            flash("error", "Pilih produk JUNSO terlebih dahulu.");
            return;
        }
        if (cardType === "TARGET_COLLABORATION_CARD" && !tid) {
            flash(
                "error",
                "Pilih kampanye Target Collaboration terlebih dahulu.",
            );
            return;
        }
        setSendingMsg(true);
        try {
            const res = await fetch(
                `/affiliates/tiktok-platform/conversations/${encodeURIComponent(selectedConvId)}/messages`,
                {
                    method: "POST",
                    headers: {
                        "Content-Type": "application/json",
                        Accept: "application/json",
                        ...csrfHeaders(),
                    },
                    body: JSON.stringify(
                        cardType === "PRODUCT_CARD"
                            ? { type: "PRODUCT_CARD", product_id: pid }
                            : {
                                  type: "TARGET_COLLABORATION_CARD",
                                  target_collaboration_id: tid,
                              },
                    ),
                },
            );
            const data = await res.json();
            if (res.ok && data.ok) {
                flash(
                    "success",
                    cardType === "PRODUCT_CARD"
                        ? "Kartu Produk JUNSO berhasil dikirim ke kreator."
                        : "Kartu Target Collaboration berhasil dikirim ke kreator.",
                );
                setInboxCardMode(null);
                void loadMessages(selectedConvId);
            } else {
                flash("error", data.message ?? "Gagal mengirim kartu pesan.");
            }
        } catch {
            flash("error", "Koneksi terputus saat mengirim kartu pesan.");
        } finally {
            setSendingMsg(false);
        }
    };

    const handleDraftAiReply = async (goal: "reply" | "outreach") => {
        if (!activeConversation) return;
        setDraftingAiReply(true);
        try {
            const lastCreatorMsg = [...messages]
                .reverse()
                .find((m) => m.sender_role === "CREATOR");
            const res = await fetch(
                "/affiliates/tiktok-platform/inbox/ai-reply",
                {
                    method: "POST",
                    headers: {
                        "Content-Type": "application/json",
                        Accept: "application/json",
                        ...csrfHeaders(),
                    },
                    body: JSON.stringify({
                        creator_name:
                            activeConversation.creator_nickname ||
                            activeConversation.creator_username,
                        last_message: lastCreatorMsg?.content ?? "",
                        goal,
                    }),
                },
            );
            const data = await res.json();
            if (res.ok && data.ok && data.reply) {
                setComposerText(String(data.reply));
            } else {
                flash("error", "Gagal menyiapkan draf balasan AI.");
            }
        } catch {
            flash("error", "Koneksi terputus saat meminta Bantu Tulis AI.");
        } finally {
            setDraftingAiReply(false);
        }
    };

    const handleSyncAffiliateOrders = async () => {
        setOrdersSyncing(true);
        try {
            const res = await fetch(
                "/affiliates/tiktok-platform/orders/sync",
                {
                    method: "POST",
                    headers: {
                        Accept: "application/json",
                        ...csrfHeaders(),
                    },
                },
            );
            const data = await res.json();
            if (res.ok && data.ok) {
                flash(
                    "success",
                    data.message ??
                        "Sinkronisasi pesanan affiliate TikTok selesai.",
                );
                void loadAffiliateOrders(orderStatus, orderSearch);
            } else {
                flash(
                    "error",
                    data.message ??
                        "Gagal menyinkronkan pesanan affiliate TikTok.",
                );
            }
        } catch {
            flash(
                "error",
                "Koneksi terputus saat menyinkronkan pesanan affiliate.",
            );
        } finally {
            setOrdersSyncing(false);
        }
    };

    const handleRefreshActive = () => {
        if (activeTab === "open") void loadOpenCollaborations(openSearch);
        else if (activeTab === "target")
            void loadTargetCollaborations(
                targetStatus,
                targetKeyword,
                targetFreeSampleOnly,
            );
        else if (activeTab === "samples")
            void loadSampleApplications(sampleStatus);
        else if (activeTab === "discover")
            void runDiscoverCreators(discoverKeyword, discoverMinFollowers, {
                gender: discoverGender,
                age: discoverAge,
                sortBy: discoverSortBy,
            });
        else if (activeTab === "inbox") {
            void loadConversations(inboxFilter);
            if (selectedConvId) void loadMessages(selectedConvId);
        } else if (activeTab === "orders") {
            void loadAffiliateOrders(orderStatus, orderSearch);
        }
    };

    const activeConversation = useMemo(
        () =>
            conversations.find((c) => c.conversation_id === selectedConvId) ??
            null,
        [conversations, selectedConvId],
    );

    const scopes = bootstrap?.scopes;
    const productList = bootstrap?.tiktok_products ?? [];
    const crmCreators = bootstrap?.crm_creators ?? [];

    return (
        <section
            id={embedded ? undefined : "tiktok-affiliate-platform"}
            ref={containerRef}
            className={
                embedded
                    ? "border-t border-border-subtle bg-surface"
                    : "overflow-hidden rounded-[10px] border border-border-subtle bg-surface"
            }
        >
            {/* Header Executive (hanya saat standalone di /affiliates) */}
            {!embedded && (
            <div className="flex flex-wrap items-center justify-between gap-3 border-b border-border-subtle px-5 py-4 sm:px-6">
                <div className="min-w-0">
                    <h2 className="text-[16px] font-semibold tracking-[-0.015em] text-text-primary">
                        Pusat Kendali Platform TikTok Affiliate
                    </h2>
                </div>

                <div className="flex flex-wrap items-center gap-2">
                    <button
                        type="button"
                        onClick={() =>
                            openAssistantPanel({
                                expand: true,
                                prompt: "Bandingkan performa TikTok Shop vs Shopee dan funnel Seller Center beserta diagram",
                            })
                        }
                        className="inline-flex h-8 items-center gap-1.5 rounded-lg border border-border-subtle bg-surface px-3 text-xs font-medium text-navy transition-colors hover:bg-surface-muted"
                    >
                        <Sparkles className="h-3.5 w-3.5" />
                        Bedah di Asisten AI
                    </button>
                    <button
                        type="button"
                        onClick={handleRefreshActive}
                        disabled={!tiktokConnected}
                        className="inline-flex h-8 items-center gap-1.5 rounded-lg border border-border-subtle bg-surface px-3 text-xs font-medium text-text-primary transition-colors hover:bg-surface-muted disabled:opacity-50"
                    >
                        <RefreshCw className="h-3.5 w-3.5" />
                        Muat Ulang
                    </button>
                </div>
            </div>
            )}

            {/* 5 Tabs Bar */}
            <div className="flex items-center justify-between gap-2 overflow-x-auto border-b border-border-subtle bg-surface-muted/40 px-4 pt-2">
                <div className="flex items-center gap-1">
                    {PLATFORM_TABS.map((t) => {
                        const Icon = t.icon;
                        const active = activeTab === t.key;
                        return (
                            <button
                                key={t.key}
                                type="button"
                                onClick={() => switchTab(t.key)}
                                className={`inline-flex shrink-0 items-center gap-1.5 border-b-2 px-3.5 py-2.5 text-xs font-semibold transition-colors ${
                                    active
                                        ? "border-navy text-navy"
                                        : "border-transparent text-text-muted hover:text-text-primary"
                                }`}
                            >
                                <Icon className="h-3.5 w-3.5" />
                                <span className="hidden sm:inline">{t.label}</span>
                                <span className="sm:hidden">{t.shortLabel}</span>
                            </button>
                        );
                    })}
                </div>
                {embedded && (
                    <button
                        type="button"
                        onClick={handleRefreshActive}
                        disabled={!tiktokConnected}
                        className="mb-1.5 inline-flex h-7 shrink-0 items-center gap-1 rounded-lg border border-border-subtle bg-surface px-2.5 text-[11px] font-medium text-text-primary hover:bg-surface-muted disabled:opacity-50"
                    >
                        <RefreshCw className="h-3 w-3" />
                        Muat Ulang
                    </button>
                )}
            </div>

            {/* Flash Feedback Banner */}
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
                        className="rounded p-0.5 hover:bg-black/5"
                    >
                        <X className="h-3.5 w-3.5" />
                    </button>
                </div>
            )}

            {/* Disconnected Guard */}
            {!tiktokConnected ? (
                <div className="p-8 text-center">
                    <AlertTriangle className="mx-auto h-8 w-8 text-amber-500" />
                    <p className="mt-2 text-sm font-semibold text-text-primary">
                        Akun TikTok Shop belum aktif
                    </p>
                    <p className="mt-1 text-xs text-text-muted">
                        Atur akun TikTok Shop terlebih dahulu di menu Toko
                        Online untuk menggunakan fitur Open Collab, Target
                        Collab, Sampel, Pencarian Kreator, Inbox Chat, dan
                        Pesanan Affiliate.
                    </p>
                </div>
            ) : (
                <div className="p-5">
                    {/* ================= TAB 1: OPEN COLLABORATION ================= */}
                    {activeTab === "open" && (
                        <div className="space-y-4">
                            <div className="flex flex-wrap items-center justify-between gap-2.5">
                                <form
                                    onSubmit={(e) => {
                                        e.preventDefault();
                                        void loadOpenCollaborations(openSearch);
                                    }}
                                    className="flex min-w-[220px] flex-1 items-center gap-2 sm:max-w-sm"
                                >
                                    <div className="relative flex-1">
                                        <Search className="pointer-events-none absolute top-1/2 left-3 h-3.5 w-3.5 -translate-y-1/2 text-text-muted" />
                                        <input
                                            type="text"
                                            value={openSearch}
                                            onChange={(e) =>
                                                setOpenSearch(e.target.value)
                                            }
                                            placeholder="Cari produk di Open Collab..."
                                            className="h-9 w-full rounded-lg border border-border-subtle bg-surface-muted/40 pr-3 pl-9 text-[14px] sm:text-[13px] outline-none focus:border-navy focus:bg-surface"
                                        />
                                    </div>
                                    <button
                                        type="submit"
                                        className="h-9 rounded-xl border border-border-subtle bg-surface px-3 text-xs font-medium text-text-primary hover:bg-surface-muted"
                                    >
                                        Cari
                                    </button>
                                </form>

                                {canManage ? (
                                    <button
                                        type="button"
                                        onClick={() =>
                                            setOpenFormOpen((v) => !v)
                                        }
                                        className="inline-flex h-9 items-center gap-1.5 rounded-xl bg-navy px-3.5 text-xs font-semibold text-white hover:bg-navy-hover"
                                    >
                                        <Plus className="h-3.5 w-3.5" />
                                        {openFormOpen
                                            ? "Tutup Form"
                                            : "Atur Komisi Produk"}
                                    </button>
                                ) : (
                                    <span className="text-[11px] text-text-muted">
                                        Pengaturan persentase komisi khusus
                                        Owner dan Administrator.
                                    </span>
                                )}
                            </div>

                            {canManage && openFormOpen && (
                                <form
                                    onSubmit={handleSaveOpenCollab}
                                    className="space-y-3 rounded-xl border border-indigo-200/80 bg-indigo-50/30 p-4"
                                >
                                    <div className="grid grid-cols-1 gap-3 md:grid-cols-3">
                                        <div className="md:col-span-2">
                                            <label className="mb-1 block text-[11px] font-semibold text-text-primary">
                                                Pilih Produk TikTok Shop JUNSO
                                            </label>
                                            <select
                                                value={openProductId}
                                                onChange={(e) =>
                                                    setOpenProductId(
                                                        e.target.value,
                                                    )
                                                }
                                                className="h-9 w-full rounded-lg border border-border-subtle bg-surface px-3 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                                            >
                                                <option value="">
                                                    -- Pilih produk JUNSO --
                                                </option>
                                                {productList.map((p) => (
                                                    <option
                                                        key={p.product_id}
                                                        value={p.product_id}
                                                    >
                                                        {p.title}
                                                        {p.sku
                                                            ? ` (${p.sku})`
                                                            : ""}{" "}
                                                        · ID {p.product_id}
                                                    </option>
                                                ))}
                                                <option value="__manual__">
                                                    Masukkan Product ID TikTok
                                                    secara manual...
                                                </option>
                                            </select>
                                            {openProductId === "__manual__" && (
                                                <input
                                                    type="text"
                                                    value={openManualProductId}
                                                    onChange={(e) =>
                                                        setOpenManualProductId(
                                                            e.target.value,
                                                        )
                                                    }
                                                    placeholder="Contoh: 1732476445514335398"
                                                    className="mt-2 h-9 w-full rounded-lg border border-border-subtle bg-surface px-3 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                                                />
                                            )}
                                        </div>

                                        <div>
                                            <label className="mb-1 block text-[11px] font-semibold text-text-primary">
                                                Komisi Affiliate (%)
                                            </label>
                                            <div className="flex items-center gap-1.5">
                                                <input
                                                    type="number"
                                                    min={1}
                                                    max={80}
                                                    step="0.5"
                                                    value={openCommission}
                                                    onChange={(e) =>
                                                        setOpenCommission(
                                                            e.target.value,
                                                        )
                                                    }
                                                    className="h-9 w-24 rounded-lg border border-border-subtle bg-surface px-3 text-[14px] sm:text-[13px] font-semibold outline-none focus:border-navy"
                                                />
                                                <div className="flex gap-1">
                                                    {["5", "10", "15", "20"].map(
                                                        (pct) => (
                                                            <button
                                                                key={pct}
                                                                type="button"
                                                                onClick={() =>
                                                                    setOpenCommission(
                                                                        pct,
                                                                    )
                                                                }
                                                                className={`rounded-lg border px-2 py-1 text-[11px] font-medium ${
                                                                    openCommission ===
                                                                    pct
                                                                        ? "border-navy bg-navy text-white"
                                                                        : "border-border-subtle bg-surface text-text-primary hover:bg-surface-muted"
                                                                }`}
                                                            >
                                                                {pct}%
                                                            </button>
                                                        ),
                                                    )}
                                                </div>
                                            </div>
                                        </div>
                                    </div>

                                    <div className="flex flex-wrap items-center justify-between gap-3 pt-1">
                                        <label className="inline-flex cursor-pointer items-center gap-2 text-xs text-text-primary">
                                            <input
                                                type="checkbox"
                                                checked={openRequireApproval}
                                                onChange={(e) =>
                                                    setOpenRequireApproval(
                                                        e.target.checked,
                                                    )
                                                }
                                                className="h-4 w-4 rounded border-border-subtle text-navy focus:ring-navy"
                                            />
                                            Wajib persetujuan seller sebelum
                                            kreator mempromosikan produk ini
                                        </label>

                                        <button
                                            type="submit"
                                            disabled={openSaving}
                                            className="inline-flex h-9 items-center gap-1.5 rounded-xl bg-navy px-4 text-xs font-semibold text-white hover:bg-navy-hover disabled:opacity-60"
                                        >
                                            {openSaving && (
                                                <Loader2 className="h-3.5 w-3.5 animate-spin" />
                                            )}
                                            Simpan ke TikTok Shop
                                        </button>
                                    </div>
                                </form>
                            )}

                            {openError && (
                                <div className="rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-xs text-amber-900">
                                    {openError}
                                </div>
                            )}

                            {openLoading ? (
                                <div className="flex items-center justify-center gap-2 py-10 text-xs text-text-muted">
                                    <Loader2 className="h-4 w-4 animate-spin text-navy" />
                                    Mengambil daftar Open Collaboration dari
                                    TikTok Shop...
                                </div>
                            ) : openItems.length === 0 ? (
                                <div className="rounded-xl border border-dashed border-border-subtle py-10 text-center">
                                    <p className="text-xs font-medium text-text-primary">
                                        {openMessage ??
                                            "Belum ada produk Open Collaboration aktif di TikTok Shop."}
                                    </p>
                                    {canManage && (
                                        <p className="mt-1 text-[11px] text-text-muted">
                                            Klik tombol &quot;Atur Komisi
                                            Produk&quot; di atas untuk
                                            mendaftarkan produk JUNSO agar
                                            kreator bisa mempromosikannya.
                                        </p>
                                    )}
                                </div>
                            ) : (
                                <div className="overflow-x-auto rounded-xl border border-border-subtle">
                                    <table className="w-full text-left text-xs">
                                        <thead className="border-b border-border-subtle bg-surface-muted/60 text-[11px] font-semibold text-text-muted">
                                            <tr>
                                                <th className="px-4 py-2.5">
                                                    Produk TikTok Shop
                                                </th>
                                                <th className="px-4 py-2.5">
                                                    Komisi
                                                </th>
                                                <th className="px-4 py-2.5">
                                                    Persetujuan
                                                </th>
                                                <th className="px-4 py-2.5">
                                                    Kreator / Terjual
                                                </th>
                                                {canViewFinancials && (
                                                    <th className="px-4 py-2.5 text-right">
                                                        Harga
                                                    </th>
                                                )}
                                                <th className="px-4 py-2.5 text-right">
                                                    Aksi
                                                </th>
                                            </tr>
                                        </thead>
                                        <tbody className="divide-y divide-border-subtle">
                                            {openItems.map((item) => (
                                                <tr
                                                    key={item.product_id}
                                                    className="hover:bg-surface-muted/30"
                                                >
                                                    <td className="px-4 py-3">
                                                        <div className="flex items-center gap-2.5">
                                                            {item.image_url ? (
                                                                <img
                                                                    src={
                                                                        item.image_url
                                                                    }
                                                                    alt={
                                                                        item.title
                                                                    }
                                                                    className="h-9 w-9 shrink-0 rounded-lg border border-border-subtle object-cover"
                                                                />
                                                            ) : (
                                                                <span className="inline-flex h-9 w-9 shrink-0 items-center justify-center rounded-lg bg-surface-muted text-navy">
                                                                    <Handshake className="h-4 w-4" />
                                                                </span>
                                                            )}
                                                            <div className="min-w-0">
                                                                <p className="max-w-xs truncate font-semibold text-text-primary">
                                                                    {item.title}
                                                                </p>
                                                                <p className="text-[11px] text-text-muted">
                                                                    {item.sku
                                                                        ? `SKU ${item.sku} · `
                                                                        : ""}
                                                                    ID{" "}
                                                                    {
                                                                        item.product_id
                                                                    }
                                                                </p>
                                                            </div>
                                                        </div>
                                                    </td>
                                                    <td className="px-4 py-3">
                                                        <span className="inline-flex rounded-full bg-indigo-50 px-2.5 py-0.5 text-xs font-bold text-navy tabular-nums">
                                                            {
                                                                item.commission_percent
                                                            }
                                                            %
                                                        </span>
                                                    </td>
                                                    <td className="px-4 py-3">
                                                        <span
                                                            className={`inline-flex rounded-full px-2 py-0.5 text-[11px] font-medium ${
                                                                item.require_approval
                                                                    ? "bg-amber-50 text-amber-800"
                                                                    : "bg-emerald-50 text-emerald-700"
                                                            }`}
                                                        >
                                                            {item.require_approval
                                                                ? "Perlu Persetujuan"
                                                                : "Terbuka Langsung"}
                                                        </span>
                                                    </td>
                                                    <td className="px-4 py-3 text-text-muted tabular-nums">
                                                        {item.creator_count}{" "}
                                                        kreator ·{" "}
                                                        {item.sales_count} pcs
                                                    </td>
                                                    {canViewFinancials && (
                                                        <td className="px-4 py-3 text-right font-medium text-text-primary tabular-nums">
                                                            {item.price !==
                                                                null &&
                                                            item.price > 0
                                                                ? formatRupiahCompact(
                                                                      item.price,
                                                                  )
                                                                : "-"}
                                                        </td>
                                                    )}
                                                    <td className="px-4 py-3 text-right">
                                                        <div className="inline-flex flex-wrap items-center justify-end gap-1.5">
                                                            <button
                                                                type="button"
                                                                onClick={() =>
                                                                    void handleOpenSampleRule(
                                                                        item,
                                                                    )
                                                                }
                                                                className="inline-flex items-center gap-1 rounded-lg border border-border-subtle px-2 py-1 text-[11px] font-medium text-text-primary hover:bg-surface-muted"
                                                            >
                                                                <SlidersHorizontal className="h-3 w-3" />
                                                                Aturan Sampel
                                                            </button>
                                                            <button
                                                                type="button"
                                                                onClick={() =>
                                                                    void handleOpenCreators(
                                                                        item,
                                                                    )
                                                                }
                                                                className="inline-flex items-center gap-1 rounded-lg border border-border-subtle px-2 py-1 text-[11px] font-medium text-text-primary hover:bg-surface-muted"
                                                            >
                                                                <Users className="h-3 w-3" />
                                                                Kreator (
                                                                {
                                                                    item.creator_count
                                                                }
                                                                )
                                                            </button>
                                                            {canManage && (
                                                                <>
                                                                    <button
                                                                        type="button"
                                                                        onClick={() => {
                                                                            const hasInSelect =
                                                                                productList.some(
                                                                                    (
                                                                                        p,
                                                                                    ) =>
                                                                                        p.product_id ===
                                                                                        item.product_id,
                                                                                );
                                                                            if (
                                                                                hasInSelect
                                                                            ) {
                                                                                setOpenProductId(
                                                                                    item.product_id,
                                                                                );
                                                                            } else {
                                                                                setOpenProductId(
                                                                                    "__manual__",
                                                                                );
                                                                                setOpenManualProductId(
                                                                                    item.product_id,
                                                                                );
                                                                            }
                                                                            setOpenCommission(
                                                                                String(
                                                                                    item.commission_percent,
                                                                                ),
                                                                            );
                                                                            setOpenRequireApproval(
                                                                                item.require_approval,
                                                                            );
                                                                            setOpenFormOpen(
                                                                                true,
                                                                            );
                                                                        }}
                                                                        className="rounded-lg border border-border-subtle px-2.5 py-1 text-[11px] font-medium text-navy hover:bg-indigo-50"
                                                                    >
                                                                        Ubah
                                                                        Komisi
                                                                    </button>
                                                                    <button
                                                                        type="button"
                                                                        disabled={
                                                                            openDeletingId ===
                                                                            item.product_id
                                                                        }
                                                                        onClick={() =>
                                                                            void handleDeleteOpenCollab(
                                                                                item.product_id,
                                                                            )
                                                                        }
                                                                        className="inline-flex items-center gap-1 rounded-lg border border-rose-200 px-2 py-1 text-[11px] font-medium text-rose-700 hover:bg-rose-50 disabled:opacity-50"
                                                                    >
                                                                        <Trash2 className="h-3 w-3" />
                                                                        Hapus
                                                                    </button>
                                                                </>
                                                            )}
                                                        </div>
                                                    </td>
                                                </tr>
                                            ))}
                                        </tbody>
                                    </table>
                                </div>
                            )}

                            {sampleRuleTarget && (
                                <OpenSampleRulePanel
                                    productId={sampleRuleTarget.product_id}
                                    productTitle={sampleRuleTarget.title}
                                    rule={sampleRuleData}
                                    loading={sampleRuleLoading}
                                    saving={sampleRuleSaving}
                                    error={sampleRuleError}
                                    canManage={canManage}
                                    onSave={(payload) =>
                                        void handleSaveOpenSampleRule(payload)
                                    }
                                    onClose={() => setSampleRuleTarget(null)}
                                />
                            )}

                            {openCreatorsTarget && (
                                <OpenCreatorsPanel
                                    openCollaborationId={
                                        openCreatorsTarget.open_collaboration_id
                                    }
                                    productId={openCreatorsTarget.product_id}
                                    productTitle={openCreatorsTarget.title}
                                    creators={openCreatorsList}
                                    totalCount={openCreatorsTotal}
                                    loading={openCreatorsLoading}
                                    error={openCreatorsError}
                                    removingCreatorId={removingOpenCreatorId}
                                    canManage={canManage}
                                    onChatCreator={(id) =>
                                        void handleOpenChatWithCreator(id)
                                    }
                                    onRemoveCreator={(oid, cid, pid) =>
                                        void handleRemoveOpenCreator(
                                            oid,
                                            cid,
                                            pid,
                                        )
                                    }
                                    onClose={() => setOpenCreatorsTarget(null)}
                                />
                            )}
                        </div>
                    )}

                    {/* ================= TAB 2: TARGET COLLABORATION ================= */}
                    {activeTab === "target" && (
                        <div className="space-y-4">
                            <div className="flex flex-wrap items-center justify-between gap-2.5">
                                <div className="flex flex-wrap items-center gap-1.5">
                                    {TARGET_STATUS_FILTERS.map((f) => (
                                        <button
                                            key={f.key}
                                            type="button"
                                            onClick={() =>
                                                setTargetStatus(f.key)
                                            }
                                            className={`rounded-lg border px-3 py-1.5 text-xs font-medium transition-colors ${
                                                targetStatus === f.key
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
                                            void loadTargetCollaborations(
                                                targetStatus,
                                                targetKeyword,
                                                targetFreeSampleOnly,
                                            );
                                        }}
                                        className="flex items-center gap-1.5"
                                    >
                                        <div className="relative">
                                            <Search className="pointer-events-none absolute top-1/2 left-2.5 h-3.5 w-3.5 -translate-y-1/2 text-text-muted" />
                                            <input
                                                type="text"
                                                value={targetKeyword}
                                                onChange={(e) =>
                                                    setTargetKeyword(
                                                        e.target.value,
                                                    )
                                                }
                                                placeholder="Cari nama kampanye..."
                                                className="h-8 w-44 rounded-lg border border-border-subtle bg-surface pr-2.5 pl-8 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                                            />
                                        </div>
                                        <button
                                            type="submit"
                                            className="h-8 rounded-lg border border-border-subtle px-2.5 text-xs font-medium text-text-primary hover:bg-surface-muted"
                                        >
                                            Cari
                                        </button>
                                    </form>

                                    <label className="inline-flex cursor-pointer items-center gap-1.5 rounded-lg border border-border-subtle bg-surface px-2.5 py-1.5 text-xs text-text-secondary">
                                        <input
                                            type="checkbox"
                                            checked={targetFreeSampleOnly}
                                            onChange={(e) =>
                                                setTargetFreeSampleOnly(
                                                    e.target.checked,
                                                )
                                            }
                                            className="h-3.5 w-3.5 rounded border-border-subtle text-navy"
                                        />
                                        Sampel Gratis
                                    </label>

                                    {canManage && (
                                        <button
                                            type="button"
                                            onClick={() =>
                                                setTargetFormOpen((v) => !v)
                                            }
                                            className="inline-flex h-8 items-center gap-1.5 rounded-lg bg-navy px-3 text-xs font-semibold text-white hover:bg-navy-hover"
                                        >
                                            <Plus className="h-3.5 w-3.5" />
                                            {targetFormOpen
                                                ? "Tutup Form"
                                                : "Buat Kampanye Target"}
                                        </button>
                                    )}
                                </div>
                            </div>

                            {targetCreatedLink && (
                                <div className="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-xs text-emerald-900">
                                    <div className="min-w-0">
                                        <p className="font-semibold">
                                            Link Undangan Target Collaboration
                                            Resmi Siap Dibagikan:
                                        </p>
                                        <p className="mt-0.5 truncate font-mono text-[11px]">
                                            {targetCreatedLink}
                                        </p>
                                    </div>
                                    <button
                                        type="button"
                                        onClick={() => {
                                            void navigator.clipboard.writeText(
                                                targetCreatedLink,
                                            );
                                            setCopiedLink(true);
                                            setTimeout(
                                                () => setCopiedLink(false),
                                                2000,
                                            );
                                        }}
                                        className="inline-flex items-center gap-1.5 rounded-lg bg-emerald-700 px-3 py-1.5 text-[11px] font-semibold text-white hover:bg-emerald-800"
                                    >
                                        {copiedLink ? (
                                            <Check className="h-3.5 w-3.5" />
                                        ) : (
                                            <Copy className="h-3.5 w-3.5" />
                                        )}
                                        {copiedLink ? "Tersalin" : "Salin Link"}
                                    </button>
                                </div>
                            )}

                            {canManage && targetFormOpen && (
                                <form
                                    onSubmit={handleCreateTargetCollab}
                                    className="space-y-4 rounded-xl border border-indigo-200/80 bg-indigo-50/30 p-4"
                                >
                                    <div className="grid grid-cols-1 gap-3 md:grid-cols-3">
                                        <div>
                                            <label className="mb-1 block text-[11px] font-semibold text-text-primary">
                                                Nama Kampanye
                                            </label>
                                            <input
                                                type="text"
                                                required
                                                value={targetName}
                                                onChange={(e) =>
                                                    setTargetName(
                                                        e.target.value,
                                                    )
                                                }
                                                placeholder="Contoh: Kampanye Kreator VIP Akhir Bulan"
                                                className="h-9 w-full rounded-lg border border-border-subtle bg-surface px-3 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                                            />
                                        </div>
                                        <div>
                                            <label className="mb-1 block text-[11px] font-semibold text-text-primary">
                                                Tanggal Mulai
                                            </label>
                                            <input
                                                type="date"
                                                required
                                                value={targetStartDate}
                                                onChange={(e) =>
                                                    setTargetStartDate(
                                                        e.target.value,
                                                    )
                                                }
                                                className="h-9 w-full rounded-lg border border-border-subtle bg-surface px-3 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                                            />
                                        </div>
                                        <div>
                                            <label className="mb-1 block text-[11px] font-semibold text-text-primary">
                                                Tanggal Berakhir
                                            </label>
                                            <input
                                                type="date"
                                                required
                                                value={targetEndDate}
                                                onChange={(e) =>
                                                    setTargetEndDate(
                                                        e.target.value,
                                                    )
                                                }
                                                className="h-9 w-full rounded-lg border border-border-subtle bg-surface px-3 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                                            />
                                        </div>
                                    </div>

                                    {/* Produk & Komisi Khusus */}
                                    <div className="space-y-2">
                                        <div className="flex items-center justify-between">
                                            <label className="text-[11px] font-semibold text-text-primary">
                                                Produk JUNSO dan Komisi Khusus
                                            </label>
                                            <button
                                                type="button"
                                                onClick={() =>
                                                    setTargetProducts((prev) => [
                                                        ...prev,
                                                        {
                                                            product_id:
                                                                productList[0]
                                                                    ?.product_id ??
                                                                "",
                                                            commission_percent:
                                                                "15",
                                                        },
                                                    ])
                                                }
                                                className="inline-flex items-center gap-1 text-[11px] font-semibold text-navy hover:underline"
                                            >
                                                <Plus className="h-3 w-3" />
                                                Tambah Produk
                                            </button>
                                        </div>
                                        {targetProducts.map((row, idx) => (
                                            <div
                                                key={idx}
                                                className="flex flex-wrap items-center gap-2"
                                            >
                                                <select
                                                    value={row.product_id}
                                                    onChange={(e) =>
                                                        setTargetProducts(
                                                            (prev) =>
                                                                prev.map(
                                                                    (p, i) =>
                                                                        i ===
                                                                        idx
                                                                            ? {
                                                                                  ...p,
                                                                                  product_id:
                                                                                      e
                                                                                          .target
                                                                                          .value,
                                                                              }
                                                                            : p,
                                                                ),
                                                        )
                                                    }
                                                    className="h-9 min-w-[200px] flex-1 rounded-lg border border-border-subtle bg-surface px-3 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                                                >
                                                    <option value="">
                                                        -- Pilih produk JUNSO --
                                                    </option>
                                                    {productList.map((p) => (
                                                        <option
                                                            key={p.product_id}
                                                            value={p.product_id}
                                                        >
                                                            {p.title}
                                                            {p.sku
                                                                ? ` (${p.sku})`
                                                                : ""}
                                                        </option>
                                                    ))}
                                                </select>
                                                <div className="flex items-center gap-1">
                                                    <input
                                                        type="number"
                                                        min={1}
                                                        max={80}
                                                        step="0.5"
                                                        value={
                                                            row.commission_percent
                                                        }
                                                        onChange={(e) =>
                                                            setTargetProducts(
                                                                (prev) =>
                                                                    prev.map(
                                                                        (
                                                                            p,
                                                                            i,
                                                                        ) =>
                                                                            i ===
                                                                            idx
                                                                                ? {
                                                                                      ...p,
                                                                                      commission_percent:
                                                                                          e
                                                                                              .target
                                                                                              .value,
                                                                                  }
                                                                                : p,
                                                                    ),
                                                            )
                                                        }
                                                        className="h-9 w-20 rounded-lg border border-border-subtle bg-surface px-2.5 text-[14px] sm:text-[13px] font-semibold outline-none focus:border-navy"
                                                    />
                                                    <span className="text-xs font-semibold text-text-muted">
                                                        %
                                                    </span>
                                                </div>
                                                {targetProducts.length > 1 && (
                                                    <button
                                                        type="button"
                                                        onClick={() =>
                                                            setTargetProducts(
                                                                (prev) =>
                                                                    prev.filter(
                                                                        (
                                                                            _,
                                                                            i,
                                                                        ) =>
                                                                            i !==
                                                                            idx,
                                                                    ),
                                                            )
                                                        }
                                                        className="rounded-lg p-1.5 text-rose-600 hover:bg-rose-50"
                                                    >
                                                        <X className="h-4 w-4" />
                                                    </button>
                                                )}
                                            </div>
                                        ))}
                                    </div>

                                    {/* Pilih Kreator */}
                                    <div className="space-y-2">
                                        <label className="block text-[11px] font-semibold text-text-primary">
                                            Pilih Kreator dari CRM atau Ketik
                                            @username TikTok
                                        </label>
                                        {crmCreators.length > 0 && (
                                            <div className="flex max-h-28 flex-wrap gap-1.5 overflow-y-auto rounded-xl border border-border-subtle bg-surface p-2">
                                                {crmCreators
                                                    .slice(0, 30)
                                                    .map((c) => {
                                                        const token =
                                                            c.creator_open_id ||
                                                            c.username;
                                                        const selected =
                                                            targetSelectedCreators.includes(
                                                                token,
                                                            );
                                                        return (
                                                            <button
                                                                key={c.id}
                                                                type="button"
                                                                onClick={() =>
                                                                    setTargetSelectedCreators(
                                                                        (
                                                                            prev,
                                                                        ) =>
                                                                            selected
                                                                                ? prev.filter(
                                                                                      (
                                                                                          x,
                                                                                      ) =>
                                                                                          x !==
                                                                                          token,
                                                                                  )
                                                                                : [
                                                                                      ...prev,
                                                                                      token,
                                                                                  ],
                                                                    )
                                                                }
                                                                className={`inline-flex items-center gap-1 rounded-full border px-2.5 py-1 text-[11px] font-medium transition-colors ${
                                                                    selected
                                                                        ? "border-navy bg-navy text-white"
                                                                        : "border-border-subtle bg-surface-muted/50 text-text-primary hover:border-navy/40"
                                                                }`}
                                                            >
                                                                {c.username}
                                                                {c.followers !==
                                                                    null && (
                                                                    <span className="opacity-75">
                                                                        (
                                                                        {c.followers.toLocaleString(
                                                                            "id-ID",
                                                                        )}
                                                                        )
                                                                    </span>
                                                                )}
                                                            </button>
                                                        );
                                                    })}
                                            </div>
                                        )}
                                        <input
                                            type="text"
                                            value={targetManualCreators}
                                            onChange={(e) =>
                                                setTargetManualCreators(
                                                    e.target.value,
                                                )
                                            }
                                            placeholder="Tambahkan @username kreator lain, pisahkan dengan koma (misal: @kreator1, @kreator2)"
                                            className="h-9 w-full rounded-lg border border-border-subtle bg-surface px-3 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                                        />
                                    </div>

                                    {/* Pesan & Opsi Sampel */}
                                    <div className="grid grid-cols-1 gap-3 md:grid-cols-2">
                                        <div>
                                            <label className="mb-1 block text-[11px] font-semibold text-text-primary">
                                                Pesan Undangan ke Kreator
                                            </label>
                                            <textarea
                                                rows={2}
                                                value={targetInviteMessage}
                                                onChange={(e) =>
                                                    setTargetInviteMessage(
                                                        e.target.value,
                                                    )
                                                }
                                                className="w-full rounded-lg border border-border-subtle bg-surface p-2.5 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                                            />
                                        </div>
                                        <div className="flex flex-col justify-center gap-2">
                                            <label className="inline-flex cursor-pointer items-center gap-2 text-xs text-text-primary">
                                                <input
                                                    type="checkbox"
                                                    checked={targetFreeSample}
                                                    onChange={(e) =>
                                                        setTargetFreeSample(
                                                            e.target.checked,
                                                        )
                                                    }
                                                    className="h-4 w-4 rounded border-border-subtle text-navy"
                                                />
                                                Sediakan sampel produk gratis
                                            </label>
                                            {targetFreeSample && (
                                                <label className="inline-flex cursor-pointer items-center gap-2 text-xs text-text-muted">
                                                    <input
                                                        type="checkbox"
                                                        checked={
                                                            targetAutoApproveSample
                                                        }
                                                        onChange={(e) =>
                                                            setTargetAutoApproveSample(
                                                                e.target
                                                                    .checked,
                                                            )
                                                        }
                                                        className="h-4 w-4 rounded border-border-subtle text-navy"
                                                    />
                                                    Setujui pengajuan sampel
                                                    secara otomatis
                                                </label>
                                            )}
                                        </div>
                                    </div>

                                    <div className="flex justify-end">
                                        <button
                                            type="submit"
                                            disabled={targetSaving}
                                            className="inline-flex h-9 items-center gap-1.5 rounded-xl bg-navy px-4 text-xs font-semibold text-white hover:bg-navy-hover disabled:opacity-60"
                                        >
                                            {targetSaving && (
                                                <Loader2 className="h-3.5 w-3.5 animate-spin" />
                                            )}
                                            Kirim Kampanye ke TikTok Shop
                                        </button>
                                    </div>
                                </form>
                            )}

                            {targetDetailOpen && (
                                <TargetDetailPanel
                                    detail={targetDetail}
                                    loading={targetDetailLoading}
                                    error={targetDetailError}
                                    generatingLink={
                                        generatingLinkId !== null &&
                                        generatingLinkId === targetDetail?.id
                                    }
                                    onGenerateLink={(id) =>
                                        void handleGenerateTargetLink(id)
                                    }
                                    onChatCreator={(id) =>
                                        void handleOpenChatWithCreator(id)
                                    }
                                    onClose={() => {
                                        setTargetDetailOpen(false);
                                        setTargetDetail(null);
                                    }}
                                />
                            )}

                            {canManage && editingTarget && (
                                <TargetEditPanel
                                    campaign={editingTarget}
                                    saving={targetUpdating}
                                    onSave={(id, payload) =>
                                        void handleUpdateTargetCollab(
                                            id,
                                            payload,
                                        )
                                    }
                                    onClose={() => setEditingTarget(null)}
                                />
                            )}

                            {targetError && (
                                <div className="rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-xs text-amber-900">
                                    {targetError}
                                </div>
                            )}

                            {targetLoading ? (
                                <div className="flex items-center justify-center gap-2 py-10 text-xs text-text-muted">
                                    <Loader2 className="h-4 w-4 animate-spin text-navy" />
                                    Mengambil daftar Target Collaboration dari
                                    TikTok Shop...
                                </div>
                            ) : targetItems.length === 0 ? (
                                <div className="rounded-xl border border-dashed border-border-subtle py-10 text-center">
                                    <p className="text-xs font-medium text-text-primary">
                                        {targetMessage ??
                                            "Belum ada kampanye Target Collaboration di TikTok Shop."}
                                    </p>
                                </div>
                            ) : (
                                <div className="grid grid-cols-1 gap-3 md:grid-cols-2">
                                    {targetItems.map((camp) => (
                                        <div
                                            key={camp.id}
                                            className="flex flex-col justify-between gap-3 rounded-xl border border-border-subtle bg-surface p-4"
                                        >
                                            <div>
                                                <div className="flex items-start justify-between gap-2">
                                                    <div className="min-w-0">
                                                        <h3 className="truncate text-sm font-semibold text-text-primary">
                                                            {camp.name}
                                                        </h3>
                                                        <p className="mt-0.5 text-[11px] text-text-muted tabular-nums">
                                                            ID {camp.id} ·{" "}
                                                            {camp.product_count}{" "}
                                                            produk ·{" "}
                                                            {camp.creator_count}{" "}
                                                            kreator diundang
                                                            {camp.has_free_sample
                                                                ? " · Sampel Gratis"
                                                                : ""}
                                                        </p>
                                                    </div>
                                                    <span className="shrink-0 rounded-md border border-border-subtle bg-surface-muted px-2 py-0.5 text-[10px] font-semibold text-navy">
                                                        {camp.status}
                                                    </span>
                                                </div>
                                                {(camp.start_time ||
                                                    camp.end_time) && (
                                                    <p className="mt-2 text-[11px] text-text-muted">
                                                        Periode:{" "}
                                                        {camp.start_time
                                                            ? formatDateTime(
                                                                  camp.start_time,
                                                              )
                                                            : "-"}{" "}
                                                        s/d{" "}
                                                        {camp.end_time
                                                            ? formatDateTime(
                                                                  camp.end_time,
                                                              )
                                                            : "-"}
                                                    </p>
                                                )}
                                                {camp.products.length > 0 && (
                                                    <div className="mt-2.5 flex flex-wrap gap-1.5">
                                                        {camp.products
                                                            .slice(0, 4)
                                                            .map((p) => (
                                                                <span
                                                                    key={
                                                                        p.product_id
                                                                    }
                                                                    className="rounded-md bg-surface-muted px-2 py-0.5 text-[11px] text-text-primary"
                                                                >
                                                                    {p.title} (
                                                                    <strong className="text-navy">
                                                                        {
                                                                            p.commission_percent
                                                                        }
                                                                        %
                                                                    </strong>
                                                                    )
                                                                </span>
                                                            ))}
                                                    </div>
                                                )}
                                            </div>

                                            <div className="flex flex-wrap items-center justify-between gap-1.5 border-t border-border-subtle pt-3">
                                                <div className="flex flex-wrap items-center gap-1.5">
                                                    <button
                                                        type="button"
                                                        onClick={() =>
                                                            void handleViewTargetDetail(
                                                                camp.id,
                                                            )
                                                        }
                                                        className="inline-flex h-7 items-center gap-1 rounded-md border border-border-subtle px-2.5 text-[11px] font-medium text-text-primary hover:bg-surface-muted"
                                                    >
                                                        <Users className="h-3 w-3" />
                                                        Detail dan Kreator
                                                    </button>
                                                    <button
                                                        type="button"
                                                        disabled={
                                                            generatingLinkId ===
                                                            camp.id
                                                        }
                                                        onClick={() =>
                                                            void handleGenerateTargetLink(
                                                                camp.id,
                                                            )
                                                        }
                                                        className="inline-flex h-7 items-center gap-1 rounded-md border border-border-subtle px-2.5 text-[11px] font-medium text-navy hover:bg-surface-muted disabled:opacity-50"
                                                    >
                                                        {generatingLinkId ===
                                                        camp.id ? (
                                                            <Loader2 className="h-3 w-3 animate-spin" />
                                                        ) : (
                                                            <Link2 className="h-3 w-3" />
                                                        )}
                                                        Link Undangan
                                                    </button>
                                                </div>

                                                {canManage && (
                                                    <div className="flex items-center gap-1">
                                                        <button
                                                            type="button"
                                                            onClick={() => {
                                                                setTargetDetailOpen(
                                                                    false,
                                                                );
                                                                setEditingTarget(
                                                                    camp,
                                                                );
                                                            }}
                                                            className="inline-flex h-7 items-center gap-1 rounded-md border border-border-subtle px-2 text-[11px] font-medium text-text-primary hover:bg-surface-muted"
                                                        >
                                                            <Pencil className="h-3 w-3" />
                                                            Edit
                                                        </button>
                                                        {confirmDeleteTargetId ===
                                                        camp.id ? (
                                                            <>
                                                                <button
                                                                    type="button"
                                                                    disabled={
                                                                        deletingTargetId ===
                                                                        camp.id
                                                                    }
                                                                    onClick={() =>
                                                                        void handleDeleteTargetCollab(
                                                                            camp.id,
                                                                        )
                                                                    }
                                                                    className="inline-flex h-7 items-center rounded-md bg-rose-600 px-2 text-[11px] font-semibold text-white hover:bg-rose-700 disabled:opacity-50"
                                                                >
                                                                    Ya, Hapus
                                                                </button>
                                                                <button
                                                                    type="button"
                                                                    onClick={() =>
                                                                        setConfirmDeleteTargetId(
                                                                            null,
                                                                        )
                                                                    }
                                                                    className="inline-flex h-7 items-center rounded-md border border-border-subtle px-1.5 text-[11px] text-text-muted"
                                                                >
                                                                    Batal
                                                                </button>
                                                            </>
                                                        ) : (
                                                            <button
                                                                type="button"
                                                                onClick={() =>
                                                                    setConfirmDeleteTargetId(
                                                                        camp.id,
                                                                    )
                                                                }
                                                                className="inline-flex h-7 items-center gap-1 rounded-md border border-rose-200 px-2 text-[11px] font-medium text-rose-700 hover:bg-rose-50"
                                                            >
                                                                <Trash2 className="h-3 w-3" />
                                                                Hapus
                                                            </button>
                                                        )}
                                                    </div>
                                                )}
                                            </div>
                                        </div>
                                    ))}
                                </div>
                            )}
                        </div>
                    )}

                    {/* ================= TAB 3: PENGAJUAN SAMPEL ================= */}
                    {activeTab === "samples" && (
                        <div className="space-y-4">
                            <div className="flex flex-wrap items-center gap-1.5">
                                {SAMPLE_FILTERS.map((f) => (
                                    <button
                                        key={f.key}
                                        type="button"
                                        onClick={() => setSampleStatus(f.key)}
                                        className={`rounded-full border px-3 py-1 text-xs font-medium transition-colors ${
                                            sampleStatus === f.key
                                                ? "border-navy bg-navy text-white"
                                                : "border-border-subtle bg-surface text-text-primary hover:bg-surface-muted"
                                        }`}
                                    >
                                        {f.label}
                                    </button>
                                ))}
                            </div>

                            {fulfillmentTarget && (
                                <SampleFulfillmentsPanel
                                    applicationId={
                                        fulfillmentTarget.application_id
                                    }
                                    creatorUsername={
                                        fulfillmentTarget.creator_username
                                    }
                                    productTitle={
                                        fulfillmentTarget.product_title
                                    }
                                    items={fulfillmentItems}
                                    loading={fulfillmentLoading}
                                    message={fulfillmentMessage}
                                    error={fulfillmentError}
                                    onClose={() => setFulfillmentTarget(null)}
                                />
                            )}

                            {sampleError && (
                                <div className="rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-xs text-amber-900">
                                    {sampleError}
                                </div>
                            )}

                            {sampleLoading ? (
                                <div className="flex items-center justify-center gap-2 py-10 text-xs text-text-muted">
                                    <Loader2 className="h-4 w-4 animate-spin text-navy" />
                                    Mengambil daftar pengajuan sampel dari
                                    TikTok Shop...
                                </div>
                            ) : sampleItems.length === 0 ? (
                                <div className="rounded-xl border border-dashed border-border-subtle py-10 text-center">
                                    <p className="text-xs font-medium text-text-primary">
                                        {sampleMessage ??
                                            "Belum ada pengajuan sampel pada status ini."}
                                    </p>
                                </div>
                            ) : (
                                <div className="grid grid-cols-1 gap-3 lg:grid-cols-2">
                                    {sampleItems.map((app) => {
                                        const isPending =
                                            app.status === "PENDING" ||
                                            app.status === "PENDING_APPROVAL";
                                        const badgeCls =
                                            SAMPLE_STATUS_BADGE[app.status] ??
                                            "border-slate-200 bg-slate-100 text-slate-700";

                                        return (
                                            <div
                                                key={app.application_id}
                                                className="flex flex-col justify-between gap-3 rounded-xl border border-border-subtle bg-surface p-4"
                                            >
                                                <div className="flex items-start justify-between gap-3">
                                                    <div className="min-w-0">
                                                        <div className="flex flex-wrap items-center gap-1.5">
                                                            <p className="text-sm font-semibold text-text-primary">
                                                                {
                                                                    app.creator_username
                                                                }
                                                            </p>
                                                            <span
                                                                className={`rounded-full border px-2 py-0.5 text-[10px] font-semibold ${badgeCls}`}
                                                            >
                                                                {app.status}
                                                            </span>
                                                        </div>
                                                        <p className="mt-0.5 text-[11px] text-text-muted tabular-nums">
                                                            {app.creator_followers.toLocaleString(
                                                                "id-ID",
                                                            )}{" "}
                                                            followers ·{" "}
                                                            {app.creator_avg_video_views.toLocaleString(
                                                                "id-ID",
                                                            )}{" "}
                                                            rata-rata views
                                                            {canViewFinancials &&
                                                            app.creator_gmv !==
                                                                null &&
                                                            app.creator_gmv > 0
                                                                ? ` · GMV ${formatRupiahCompact(app.creator_gmv)}`
                                                                : ""}
                                                        </p>
                                                        <p className="mt-2 text-xs font-medium text-text-primary">
                                                            {app.product_title}{" "}
                                                            <span className="text-text-muted">
                                                                (×{app.quantity}
                                                                )
                                                            </span>
                                                        </p>
                                                        {app.tracking_number && (
                                                            <p className="mt-1 text-[11px] text-navy">
                                                                Resi:{" "}
                                                                {
                                                                    app.tracking_number
                                                                }
                                                            </p>
                                                        )}
                                                    </div>
                                                </div>

                                                {rejectingSampleId ===
                                                app.application_id ? (
                                                    <div className="flex flex-wrap items-center gap-2 border-t border-border-subtle pt-3">
                                                        <input
                                                            type="text"
                                                            value={rejectReason}
                                                            onChange={(e) =>
                                                                setRejectReason(
                                                                    e.target
                                                                        .value,
                                                                )
                                                            }
                                                            placeholder="Alasan penolakan (opsional)"
                                                            className="h-8 flex-1 rounded-lg border border-border-subtle px-2.5 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                                                        />
                                                        <button
                                                            type="button"
                                                            disabled={
                                                                sampleBusyId ===
                                                                app.application_id
                                                            }
                                                            onClick={() =>
                                                                void handleReviewSample(
                                                                    app.application_id,
                                                                    "REJECT",
                                                                    rejectReason,
                                                                )
                                                            }
                                                            className="h-8 rounded-lg bg-rose-600 px-3 text-xs font-semibold text-white hover:bg-rose-700"
                                                        >
                                                            Konfirmasi Tolak
                                                        </button>
                                                        <button
                                                            type="button"
                                                            onClick={() => {
                                                                setRejectingSampleId(
                                                                    null,
                                                                );
                                                                setRejectReason(
                                                                    "",
                                                                );
                                                            }}
                                                            className="h-8 rounded-lg border border-border-subtle px-2.5 text-xs text-text-muted"
                                                        >
                                                            Batal
                                                        </button>
                                                    </div>
                                                ) : (
                                                    <div className="flex flex-wrap items-center justify-between gap-2 border-t border-border-subtle pt-3">
                                                        <span className="text-[11px] text-text-muted">
                                                            {app.applied_at
                                                                ? formatDateTime(
                                                                      app.applied_at,
                                                                  )
                                                                : `ID ${app.application_id}`}
                                                            {app.approve_deadline
                                                                ? ` · Batas ${formatDateTime(app.approve_deadline)}`
                                                                : ""}
                                                        </span>
                                                        <div className="flex flex-wrap items-center gap-1.5">
                                                            <button
                                                                type="button"
                                                                onClick={() =>
                                                                    void handleCheckFulfillments(
                                                                        app,
                                                                    )
                                                                }
                                                                className="inline-flex h-8 items-center gap-1 rounded-lg border border-border-subtle px-2.5 text-[11px] font-medium text-text-primary hover:bg-surface-muted"
                                                            >
                                                                <Film className="h-3 w-3" />
                                                                Cek Pemenuhan
                                                            </button>
                                                            {(app.creator_open_id ||
                                                                app.creator_username !==
                                                                    "-") && (
                                                                <button
                                                                    type="button"
                                                                    onClick={() =>
                                                                        void handleOpenChatWithCreator(
                                                                            app.creator_open_id ||
                                                                                app.creator_username,
                                                                        )
                                                                    }
                                                                    className="inline-flex h-8 items-center gap-1 rounded-lg border border-border-subtle px-2.5 text-[11px] font-medium text-navy hover:bg-indigo-50"
                                                                >
                                                                    <MessageSquare className="h-3 w-3" />
                                                                    Chat
                                                                </button>
                                                            )}
                                                            {isPending && (
                                                                <>
                                                                    <button
                                                                        type="button"
                                                                        disabled={
                                                                            sampleBusyId ===
                                                                            app.application_id
                                                                        }
                                                                        onClick={() =>
                                                                            void handleReviewSample(
                                                                                app.application_id,
                                                                                "APPROVE",
                                                                            )
                                                                        }
                                                                        className="inline-flex h-8 items-center gap-1 rounded-lg bg-emerald-600 px-3 text-[11px] font-semibold text-white hover:bg-emerald-700 disabled:opacity-50"
                                                                    >
                                                                        <Check className="h-3.5 w-3.5" />
                                                                        Setujui
                                                                    </button>
                                                                    <button
                                                                        type="button"
                                                                        disabled={
                                                                            sampleBusyId ===
                                                                            app.application_id
                                                                        }
                                                                        onClick={() =>
                                                                            setRejectingSampleId(
                                                                                app.application_id,
                                                                            )
                                                                        }
                                                                        className="inline-flex h-8 items-center gap-1 rounded-lg border border-rose-200 px-2.5 text-[11px] font-semibold text-rose-700 hover:bg-rose-50"
                                                                    >
                                                                        Tolak
                                                                    </button>
                                                                </>
                                                            )}
                                                        </div>
                                                    </div>
                                                )}
                                            </div>
                                        );
                                    })}
                                </div>
                            )}
                        </div>
                    )}

                    {/* ================= TAB 4: CARI KREATOR TIKTOK ================= */}
                    {activeTab === "discover" && (
                        <div className="space-y-4">
                            <form
                                onSubmit={(e) => {
                                    e.preventDefault();
                                    void runDiscoverCreators(
                                        discoverKeyword,
                                        discoverMinFollowers,
                                        {
                                            gender: discoverGender,
                                            age: discoverAge,
                                            sortBy: discoverSortBy,
                                        },
                                    );
                                }}
                                className="flex flex-wrap items-center gap-2"
                            >
                                <div className="relative min-w-[200px] flex-1">
                                    <Search className="pointer-events-none absolute top-1/2 left-3 h-3.5 w-3.5 -translate-y-1/2 text-text-muted" />
                                    <input
                                        type="text"
                                        value={discoverKeyword}
                                        onChange={(e) =>
                                            setDiscoverKeyword(e.target.value)
                                        }
                                        placeholder="Kata kunci niche atau @username (misal: skincare, hair powder, men grooming)"
                                        className="h-9 w-full rounded-lg border border-border-subtle bg-surface-muted/40 pr-3 pl-9 text-[14px] sm:text-[13px] outline-none focus:border-navy focus:bg-surface"
                                    />
                                </div>
                                <select
                                    value={discoverMinFollowers}
                                    onChange={(e) =>
                                        setDiscoverMinFollowers(e.target.value)
                                    }
                                    className="h-9 rounded-lg border border-border-subtle bg-surface px-2.5 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                                >
                                    <option value="0">Semua Followers</option>
                                    <option value="1000">1.000+ Followers</option>
                                    <option value="5000">5.000+ Followers</option>
                                    <option value="10000">
                                        10.000+ Followers
                                    </option>
                                    <option value="50000">
                                        50.000+ Followers
                                    </option>
                                    <option value="100000">
                                        100.000+ Followers
                                    </option>
                                </select>
                                <select
                                    value={discoverGender}
                                    onChange={(e) =>
                                        setDiscoverGender(
                                            e.target.value as
                                                | ""
                                                | "MALE"
                                                | "FEMALE",
                                        )
                                    }
                                    className="h-9 rounded-lg border border-border-subtle bg-surface px-2.5 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                                >
                                    <option value="">Semua Gender</option>
                                    <option value="MALE">Audiens Pria</option>
                                    <option value="FEMALE">
                                        Audiens Wanita
                                    </option>
                                </select>
                                <select
                                    value={discoverAge}
                                    onChange={(e) =>
                                        setDiscoverAge(e.target.value)
                                    }
                                    className="h-9 rounded-lg border border-border-subtle bg-surface px-2.5 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                                >
                                    <option value="">Semua Usia</option>
                                    <option value="18-24">Usia 18-24</option>
                                    <option value="25-34">Usia 25-34</option>
                                    <option value="35-44">Usia 35-44</option>
                                    <option value="45-54">Usia 45-54</option>
                                </select>
                                <select
                                    value={discoverSortBy}
                                    onChange={(e) =>
                                        setDiscoverSortBy(
                                            e.target.value as
                                                | ""
                                                | "FOLLOWERS"
                                                | "VIEWS"
                                                | "GMV",
                                        )
                                    }
                                    className="h-9 rounded-lg border border-border-subtle bg-surface px-2.5 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                                >
                                    <option value="">Urut: Relevan</option>
                                    <option value="FOLLOWERS">
                                        Urut: Followers
                                    </option>
                                    <option value="VIEWS">
                                        Urut: Avg Views
                                    </option>
                                    {canViewFinancials && (
                                        <option value="GMV">
                                            Urut: GMV Tertinggi
                                        </option>
                                    )}
                                </select>
                                <button
                                    type="submit"
                                    disabled={discoverLoading}
                                    className="inline-flex h-9 items-center gap-1.5 rounded-xl bg-navy px-4 text-xs font-semibold text-white hover:bg-navy-hover disabled:opacity-60"
                                >
                                    {discoverLoading && (
                                        <Loader2 className="h-3.5 w-3.5 animate-spin" />
                                    )}
                                    Cari di TikTok
                                </button>
                            </form>

                            {perfOpen && (
                                <CreatorPerformancePanel
                                    profile={perfProfile}
                                    loading={perfLoading}
                                    error={perfError}
                                    canViewFinancials={canViewFinancials}
                                    canManage={canManage}
                                    onInviteTarget={(token) => {
                                        setTargetSelectedCreators((prev) =>
                                            prev.includes(token)
                                                ? prev
                                                : [...prev, token],
                                        );
                                        setTargetFormOpen(true);
                                        setPerfOpen(false);
                                        switchTab("target");
                                    }}
                                    onChatCreator={(token) => {
                                        setPerfOpen(false);
                                        void handleOpenChatWithCreator(token);
                                    }}
                                    onClose={() => {
                                        setPerfOpen(false);
                                        setPerfProfile(null);
                                    }}
                                />
                            )}

                            {discoverError && (
                                <div className="rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-xs text-amber-900">
                                    {discoverError}
                                </div>
                            )}

                            {discoverLoading ? (
                                <div className="flex items-center justify-center gap-2 py-10 text-xs text-text-muted">
                                    <Loader2 className="h-4 w-4 animate-spin text-navy" />
                                    Mencari kreator di TikTok Creator
                                    Marketplace...
                                </div>
                            ) : discoverItems.length === 0 ? (
                                <div className="rounded-xl border border-dashed border-border-subtle py-10 text-center">
                                    <p className="text-xs font-medium text-text-primary">
                                        {discoverMessage ??
                                            "Masukkan kata kunci lalu klik Cari di TikTok untuk menemukan kreator potensial."}
                                    </p>
                                </div>
                            ) : (
                                <div className="grid grid-cols-1 gap-3 md:grid-cols-2">
                                    {discoverItems.map((creator) => (
                                        <div
                                            key={`${creator.username}-${creator.creator_open_id}`}
                                            className="flex flex-col justify-between gap-3 rounded-xl border border-border-subtle bg-surface p-4"
                                        >
                                            <div className="flex items-start gap-3">
                                                {creator.avatar_url ? (
                                                    <img
                                                        src={creator.avatar_url}
                                                        alt={creator.username}
                                                        className="h-11 w-11 shrink-0 rounded-full border border-border-subtle object-cover"
                                                    />
                                                ) : (
                                                    <span className="inline-flex h-11 w-11 shrink-0 items-center justify-center rounded-full bg-indigo-50 text-xs font-bold text-navy">
                                                        {creator.username
                                                            .replace("@", "")
                                                            .slice(0, 2)
                                                            .toUpperCase()}
                                                    </span>
                                                )}
                                                <div className="min-w-0 flex-1">
                                                    <div className="flex flex-wrap items-center gap-1.5">
                                                        {creator.profile_url ? (
                                                            <a
                                                                href={
                                                                    creator.profile_url
                                                                }
                                                                target="_blank"
                                                                rel="noreferrer"
                                                                className="inline-flex items-center gap-1 truncate text-sm font-semibold text-text-primary hover:text-navy hover:underline"
                                                            >
                                                                {
                                                                    creator.username
                                                                }
                                                                <ExternalLink className="h-3 w-3" />
                                                            </a>
                                                        ) : (
                                                            <p className="truncate text-sm font-semibold text-text-primary">
                                                                {
                                                                    creator.username
                                                                }
                                                            </p>
                                                        )}
                                                        {creator.creator_level !==
                                                            null && (
                                                            <span className="rounded bg-indigo-50 px-1.5 py-0.5 text-[10px] font-semibold text-navy">
                                                                Lv.
                                                                {
                                                                    creator.creator_level
                                                                }
                                                            </span>
                                                        )}
                                                        {creator.in_crm && (
                                                            <span className="rounded bg-emerald-50 px-1.5 py-0.5 text-[10px] font-semibold text-emerald-700">
                                                                Sudah di CRM
                                                            </span>
                                                        )}
                                                    </div>
                                                    {creator.nickname && (
                                                        <p className="truncate text-xs text-text-muted">
                                                            {creator.nickname}
                                                        </p>
                                                    )}

                                                    <div className="mt-2.5 grid grid-cols-3 gap-2 rounded-lg bg-surface-muted/50 p-2 text-center tabular-nums">
                                                        <div>
                                                            <p className="text-[10px] text-text-muted">
                                                                Followers
                                                            </p>
                                                            <p className="text-xs font-bold text-text-primary">
                                                                {creator.followers.toLocaleString(
                                                                    "id-ID",
                                                                )}
                                                            </p>
                                                        </div>
                                                        <div>
                                                            <p className="text-[10px] text-text-muted">
                                                                Avg Video
                                                            </p>
                                                            <p className="text-xs font-bold text-text-primary">
                                                                {creator.avg_video_views.toLocaleString(
                                                                    "id-ID",
                                                                )}
                                                            </p>
                                                        </div>
                                                        <div>
                                                            <p className="text-[10px] text-text-muted">
                                                                {canViewFinancials
                                                                    ? "Est. GMV"
                                                                    : "Avg LIVE"}
                                                            </p>
                                                            <p className="text-xs font-bold text-navy">
                                                                {canViewFinancials
                                                                    ? creator.gmv !==
                                                                          null &&
                                                                      creator.gmv >
                                                                          0
                                                                        ? formatRupiahCompact(
                                                                              creator.gmv,
                                                                          )
                                                                        : "-"
                                                                    : creator.avg_live_views.toLocaleString(
                                                                          "id-ID",
                                                                      )}
                                                            </p>
                                                        </div>
                                                    </div>
                                                </div>
                                            </div>

                                            <div className="flex flex-wrap items-center justify-end gap-1.5 border-t border-border-subtle pt-3">
                                                {(creator.creator_user_id ||
                                                    creator.creator_open_id) && (
                                                    <button
                                                        type="button"
                                                        onClick={() =>
                                                            void handleViewCreatorPerformance(
                                                                creator,
                                                            )
                                                        }
                                                        className="inline-flex h-8 items-center gap-1 rounded-lg border border-border-subtle px-2.5 text-[11px] font-medium text-text-primary hover:bg-surface-muted"
                                                    >
                                                        <BarChart3 className="h-3.5 w-3.5" />
                                                        Detail Performa
                                                    </button>
                                                )}
                                                <button
                                                    type="button"
                                                    disabled={
                                                        importingHandle ===
                                                        creator.username
                                                    }
                                                    onClick={() =>
                                                        void handleImportCreator(
                                                            creator,
                                                        )
                                                    }
                                                    className="inline-flex h-8 items-center gap-1 rounded-lg border border-border-subtle px-2.5 text-[11px] font-semibold text-text-primary hover:bg-surface-muted disabled:opacity-50"
                                                >
                                                    <UserPlus className="h-3.5 w-3.5" />
                                                    {creator.in_crm
                                                        ? "Perbarui CRM"
                                                        : "Simpan ke CRM"}
                                                </button>
                                                {canManage && (
                                                    <button
                                                        type="button"
                                                        onClick={() => {
                                                            const token =
                                                                creator.creator_open_id ||
                                                                creator.username;
                                                            setTargetSelectedCreators(
                                                                (prev) =>
                                                                    prev.includes(
                                                                        token,
                                                                    )
                                                                        ? prev
                                                                        : [
                                                                              ...prev,
                                                                              token,
                                                                          ],
                                                            );
                                                            setTargetFormOpen(
                                                                true,
                                                            );
                                                            switchTab("target");
                                                        }}
                                                        className="inline-flex h-8 items-center gap-1 rounded-lg border border-navy/25 bg-indigo-50/50 px-2.5 text-[11px] font-semibold text-navy hover:bg-indigo-100/60"
                                                    >
                                                        <Target className="h-3.5 w-3.5" />
                                                        Undang Target
                                                    </button>
                                                )}
                                                <button
                                                    type="button"
                                                    disabled={startingChat}
                                                    onClick={() =>
                                                        void handleOpenChatWithCreator(
                                                            creator.creator_open_id ||
                                                                creator.username,
                                                        )
                                                    }
                                                    className="inline-flex h-8 items-center gap-1 rounded-lg bg-navy px-3 text-[11px] font-semibold text-white hover:bg-navy-hover disabled:opacity-50"
                                                >
                                                    <MessageSquare className="h-3.5 w-3.5" />
                                                    Chat DM
                                                </button>
                                            </div>
                                        </div>
                                    ))}
                                </div>
                            )}

                            {discoverNextPageToken && !discoverLoading && (
                                <div className="flex justify-center pt-1">
                                    <button
                                        type="button"
                                        disabled={discoverLoadingMore}
                                        onClick={() =>
                                            void runDiscoverCreators(
                                                discoverKeyword,
                                                discoverMinFollowers,
                                                {
                                                    gender: discoverGender,
                                                    age: discoverAge,
                                                    sortBy: discoverSortBy,
                                                    pageToken:
                                                        discoverNextPageToken,
                                                    searchKey:
                                                        discoverSearchKey,
                                                    append: true,
                                                },
                                            )
                                        }
                                        className="inline-flex h-9 items-center gap-1.5 rounded-lg border border-border-subtle bg-surface px-4 text-xs font-medium text-text-primary hover:bg-surface-muted disabled:opacity-50"
                                    >
                                        {discoverLoadingMore && (
                                            <Loader2 className="h-3.5 w-3.5 animate-spin text-navy" />
                                        )}
                                        Muat Halaman Berikutnya
                                    </button>
                                </div>
                            )}
                        </div>
                    )}

                    {/* ================= TAB 5: INBOX KREATOR TIKTOK ================= */}
                    {activeTab === "inbox" && (
                        <div className="space-y-3">
                            <div className="flex flex-wrap items-center justify-between gap-2">
                                <div className="flex items-center gap-1.5">
                                    {(
                                        [
                                            ["ALL", "Semua"],
                                            ["UNREAD", "Belum Dibaca"],
                                            ["UNREPLIED", "Belum Dibalas"],
                                        ] as const
                                    ).map(([key, label]) => (
                                        <button
                                            key={key}
                                            type="button"
                                            onClick={() => setInboxFilter(key)}
                                            className={`rounded-full border px-3 py-1 text-xs font-medium transition-colors ${
                                                inboxFilter === key
                                                    ? "border-navy bg-navy text-white"
                                                    : "border-border-subtle bg-surface text-text-primary hover:bg-surface-muted"
                                            }`}
                                        >
                                            {label}
                                        </button>
                                    ))}
                                </div>

                                <form
                                    onSubmit={(e) => {
                                        e.preventDefault();
                                        void handleOpenChatWithCreator(
                                            newChatCreator,
                                        );
                                    }}
                                    className="flex items-center gap-1.5"
                                >
                                    <input
                                        type="text"
                                        value={newChatCreator}
                                        onChange={(e) =>
                                            setNewChatCreator(e.target.value)
                                        }
                                        placeholder="Mulai chat: ketik @username"
                                        className="h-8 w-52 rounded-lg border border-border-subtle bg-surface-muted/40 px-2.5 text-[14px] sm:text-[13px] outline-none focus:border-navy focus:bg-surface"
                                    />
                                    <button
                                        type="submit"
                                        disabled={
                                            startingChat ||
                                            !newChatCreator.trim()
                                        }
                                        className="inline-flex h-8 items-center gap-1 rounded-lg bg-navy px-3 text-xs font-semibold text-white hover:bg-navy-hover disabled:opacity-50"
                                    >
                                        {startingChat ? (
                                            <Loader2 className="h-3.5 w-3.5 animate-spin" />
                                        ) : (
                                            <Plus className="h-3.5 w-3.5" />
                                        )}
                                        Chat
                                    </button>
                                </form>
                            </div>

                            {inboxError && (
                                <div className="rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-xs text-amber-900">
                                    {inboxError}
                                </div>
                            )}

                            <div className="grid min-h-[420px] grid-cols-1 overflow-hidden rounded-xl border border-border-subtle lg:grid-cols-12">
                                {/* Daftar Percakapan */}
                                <div className="divide-y divide-border-subtle border-b border-border-subtle bg-surface-muted/30 lg:col-span-4 lg:border-r lg:border-b-0">
                                    {inboxLoading ? (
                                        <div className="flex items-center justify-center gap-2 py-12 text-xs text-text-muted">
                                            <Loader2 className="h-4 w-4 animate-spin text-navy" />
                                            Memuat Inbox Kreator...
                                        </div>
                                    ) : conversations.length === 0 ? (
                                        <div className="p-6 text-center text-xs text-text-muted">
                                            Belum ada percakapan kreator pada
                                            filter ini. Ketik @username di atas
                                            untuk memulai chat.
                                        </div>
                                    ) : (
                                        conversations.map((conv) => {
                                            const active =
                                                conv.conversation_id ===
                                                selectedConvId;
                                            return (
                                                <button
                                                    key={conv.conversation_id}
                                                    type="button"
                                                    onClick={() =>
                                                        setSelectedConvId(
                                                            conv.conversation_id,
                                                        )
                                                    }
                                                    className={`flex w-full items-start justify-between gap-2 px-3.5 py-3 text-left transition-colors ${
                                                        active
                                                            ? "bg-indigo-50/70"
                                                            : "hover:bg-surface"
                                                    }`}
                                                >
                                                    <div className="min-w-0 flex-1">
                                                        <p className="truncate text-xs font-semibold text-text-primary">
                                                            {
                                                                conv.creator_username
                                                            }
                                                        </p>
                                                        <p className="mt-0.5 truncate text-[11px] text-text-muted">
                                                            {conv.last_message_preview ||
                                                                "Belum ada pesan"}
                                                        </p>
                                                    </div>
                                                    <div className="shrink-0 text-right">
                                                        {conv.unread_count >
                                                            0 && (
                                                            <span className="inline-flex h-5 min-w-5 items-center justify-center rounded-full bg-navy px-1.5 text-[10px] font-bold text-white">
                                                                {
                                                                    conv.unread_count
                                                                }
                                                            </span>
                                                        )}
                                                    </div>
                                                </button>
                                            );
                                        })
                                    )}
                                </div>

                                {/* Ruang Pesan */}
                                <div className="flex flex-col bg-surface lg:col-span-8">
                                    {activeConversation ? (
                                        <>
                                            <div className="flex items-center justify-between border-b border-border-subtle px-4 py-3">
                                                <div>
                                                    <p className="text-sm font-semibold text-text-primary">
                                                        {
                                                            activeConversation.creator_username
                                                        }
                                                    </p>
                                                    <p className="text-[11px] text-text-muted">
                                                        TikTok Shop Affiliate
                                                        Chat · ID{" "}
                                                        {
                                                            activeConversation.conversation_id
                                                        }
                                                    </p>
                                                </div>
                                                <div className="flex items-center gap-1.5">
                                                    <button
                                                        type="button"
                                                        disabled={markingRead}
                                                        onClick={() =>
                                                            void handleMarkConversationRead(
                                                                activeConversation.conversation_id,
                                                                false,
                                                            )
                                                        }
                                                        className="inline-flex h-8 items-center gap-1 rounded-lg border border-border-subtle px-2.5 text-[11px] font-medium text-text-primary hover:bg-surface-muted disabled:opacity-50"
                                                    >
                                                        <CheckCheck className="h-3.5 w-3.5" />
                                                        Tandai Dibaca
                                                    </button>
                                                    <button
                                                        type="button"
                                                        onClick={() =>
                                                            void loadMessages(
                                                                activeConversation.conversation_id,
                                                            )
                                                        }
                                                        className="inline-flex h-8 items-center gap-1 rounded-lg border border-border-subtle px-2.5 text-[11px] font-medium text-text-primary hover:bg-surface-muted"
                                                    >
                                                        <RefreshCw className="h-3 w-3" />
                                                        Segarkan
                                                    </button>
                                                </div>
                                            </div>

                                            <div className="flex-1 space-y-2.5 overflow-y-auto bg-surface-muted/20 p-4">
                                                {messagesLoading ? (
                                                    <div className="flex items-center justify-center gap-2 py-12 text-xs text-text-muted">
                                                        <Loader2 className="h-4 w-4 animate-spin text-navy" />
                                                        Memuat riwayat pesan...
                                                    </div>
                                                ) : messages.length === 0 ? (
                                                    <p className="py-12 text-center text-xs text-text-muted">
                                                        Belum ada pesan di ruang
                                                        chat ini. Kirim sapaan
                                                        pertama ke kreator.
                                                    </p>
                                                ) : (
                                                    messages.map((m) => {
                                                        if (
                                                            m.sender_role ===
                                                            "SYSTEM"
                                                        ) {
                                                            return (
                                                                <div
                                                                    key={
                                                                        m.message_id
                                                                    }
                                                                    className="flex justify-center"
                                                                >
                                                                    <div className="max-w-[85%] rounded-lg border border-border-subtle bg-surface-muted/70 px-3 py-1.5 text-center text-[11px] text-text-muted">
                                                                        <span>
                                                                            {
                                                                                m.content
                                                                            }
                                                                        </span>
                                                                        {m.sent_at && (
                                                                            <span className="ml-2 text-[10px] opacity-75">
                                                                                {formatDateTime(
                                                                                    m.sent_at,
                                                                                )}
                                                                            </span>
                                                                        )}
                                                                    </div>
                                                                </div>
                                                            );
                                                        }
                                                        const isSeller =
                                                            m.sender_role ===
                                                            "SELLER";
                                                        return (
                                                            <div
                                                                key={
                                                                    m.message_id
                                                                }
                                                                className={`flex ${isSeller ? "justify-end" : "justify-start"}`}
                                                            >
                                                                <div
                                                                    className={`max-w-[80%] rounded-[12px] px-3.5 py-2.5 text-xs ${
                                                                        isSeller
                                                                            ? "bg-navy text-white"
                                                                            : "border border-border-subtle bg-surface text-text-primary"
                                                                    }`}
                                                                >
                                                                    <p className="whitespace-pre-wrap leading-relaxed">
                                                                        {
                                                                            m.content
                                                                        }
                                                                    </p>
                                                                    {m.sent_at && (
                                                                        <p
                                                                            className={`mt-1 text-[10px] ${
                                                                                isSeller
                                                                                    ? "text-white/70"
                                                                                    : "text-text-muted"
                                                                            }`}
                                                                        >
                                                                            {formatDateTime(
                                                                                m.sent_at,
                                                                            )}
                                                                        </p>
                                                                    )}
                                                                </div>
                                                            </div>
                                                        );
                                                    })
                                                )}
                                            </div>

                                            <div className="border-t border-border-subtle bg-surface">
                                                {/* Toolbar Kartu Produk, Kartu Target Collab, dan Bantu Tulis AI */}
                                                <div className="flex flex-wrap items-center gap-1.5 border-b border-border-subtle/70 bg-surface-muted/30 px-3 py-2">
                                                    <button
                                                        type="button"
                                                        onClick={() => {
                                                            const next =
                                                                inboxCardMode ===
                                                                "product"
                                                                    ? null
                                                                    : "product";
                                                            setInboxCardMode(
                                                                next,
                                                            );
                                                            if (
                                                                next ===
                                                                    "product" &&
                                                                !inboxSelectedProductId &&
                                                                productList.length >
                                                                    0
                                                            ) {
                                                                setInboxSelectedProductId(
                                                                    productList[0]
                                                                        .product_id,
                                                                );
                                                            }
                                                        }}
                                                        className={`inline-flex h-7 items-center gap-1 rounded-md border px-2.5 text-[11px] font-medium transition-colors ${
                                                            inboxCardMode ===
                                                            "product"
                                                                ? "border-navy bg-navy text-white"
                                                                : "border-border-subtle bg-surface text-text-secondary hover:text-text-primary"
                                                        }`}
                                                    >
                                                        <Package className="h-3 w-3" />
                                                        Kirim Produk
                                                    </button>
                                                    <button
                                                        type="button"
                                                        onClick={() => {
                                                            const next =
                                                                inboxCardMode ===
                                                                "target"
                                                                    ? null
                                                                    : "target";
                                                            setInboxCardMode(
                                                                next,
                                                            );
                                                            if (
                                                                next ===
                                                                    "target" &&
                                                                targetItems.length ===
                                                                    0
                                                            ) {
                                                                void loadTargetCollaborations(
                                                                    "ONGOING",
                                                                    "",
                                                                    false,
                                                                );
                                                            }
                                                        }}
                                                        className={`inline-flex h-7 items-center gap-1 rounded-md border px-2.5 text-[11px] font-medium transition-colors ${
                                                            inboxCardMode ===
                                                            "target"
                                                                ? "border-navy bg-navy text-white"
                                                                : "border-border-subtle bg-surface text-text-secondary hover:text-text-primary"
                                                        }`}
                                                    >
                                                        <Target className="h-3 w-3" />
                                                        Kirim Target Collab
                                                    </button>
                                                    <button
                                                        type="button"
                                                        disabled={
                                                            draftingAiReply
                                                        }
                                                        onClick={() =>
                                                            void handleDraftAiReply(
                                                                messages.some(
                                                                    (m) =>
                                                                        m.sender_role ===
                                                                        "CREATOR",
                                                                )
                                                                    ? "reply"
                                                                    : "outreach",
                                                            )
                                                        }
                                                        className="inline-flex h-7 items-center gap-1 rounded-md border border-border-subtle bg-surface px-2.5 text-[11px] font-medium text-navy hover:bg-surface-muted disabled:opacity-50"
                                                    >
                                                        {draftingAiReply ? (
                                                            <Loader2 className="h-3 w-3 animate-spin" />
                                                        ) : (
                                                            <Sparkles className="h-3 w-3" />
                                                        )}
                                                        Bantu Tulis AI
                                                    </button>
                                                </div>

                                                {inboxCardMode ===
                                                    "product" && (
                                                    <div className="flex flex-wrap items-center gap-2 border-b border-border-subtle/70 bg-surface-muted/40 px-3 py-2">
                                                        <select
                                                            value={
                                                                inboxSelectedProductId
                                                            }
                                                            onChange={(e) =>
                                                                setInboxSelectedProductId(
                                                                    e.target
                                                                        .value,
                                                                )
                                                            }
                                                            className="h-8 min-w-[200px] flex-1 rounded-lg border border-border-subtle bg-surface px-2.5 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                                                        >
                                                            <option value="">
                                                                -- Pilih produk
                                                                JUNSO --
                                                            </option>
                                                            {productList.map(
                                                                (p) => (
                                                                    <option
                                                                        key={
                                                                            p.product_id
                                                                        }
                                                                        value={
                                                                            p.product_id
                                                                        }
                                                                    >
                                                                        {
                                                                            p.title
                                                                        }
                                                                        {p.sku
                                                                            ? ` (${p.sku})`
                                                                            : ""}
                                                                    </option>
                                                                ),
                                                            )}
                                                        </select>
                                                        <button
                                                            type="button"
                                                            disabled={
                                                                sendingMsg ||
                                                                !inboxSelectedProductId
                                                            }
                                                            onClick={() =>
                                                                void handleSendRichCard(
                                                                    "PRODUCT_CARD",
                                                                )
                                                            }
                                                            className="inline-flex h-8 items-center gap-1 rounded-lg bg-navy px-3 text-xs font-semibold text-white hover:bg-navy-hover disabled:opacity-50"
                                                        >
                                                            <Send className="h-3 w-3" />
                                                            Kirim Kartu
                                                        </button>
                                                    </div>
                                                )}

                                                {inboxCardMode === "target" && (
                                                    <div className="flex flex-wrap items-center gap-2 border-b border-border-subtle/70 bg-surface-muted/40 px-3 py-2">
                                                        <select
                                                            value={
                                                                inboxSelectedTargetId
                                                            }
                                                            onChange={(e) =>
                                                                setInboxSelectedTargetId(
                                                                    e.target
                                                                        .value,
                                                                )
                                                            }
                                                            className="h-8 min-w-[200px] flex-1 rounded-lg border border-border-subtle bg-surface px-2.5 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                                                        >
                                                            <option value="">
                                                                -- Pilih
                                                                kampanye Target
                                                                Collaboration --
                                                            </option>
                                                            {targetItems.map(
                                                                (c) => (
                                                                    <option
                                                                        key={
                                                                            c.id
                                                                        }
                                                                        value={
                                                                            c.id
                                                                        }
                                                                    >
                                                                        {c.name}{" "}
                                                                        (
                                                                        {
                                                                            c.status
                                                                        }
                                                                        )
                                                                    </option>
                                                                ),
                                                            )}
                                                        </select>
                                                        <button
                                                            type="button"
                                                            disabled={
                                                                sendingMsg ||
                                                                !inboxSelectedTargetId
                                                            }
                                                            onClick={() =>
                                                                void handleSendRichCard(
                                                                    "TARGET_COLLABORATION_CARD",
                                                                )
                                                            }
                                                            className="inline-flex h-8 items-center gap-1 rounded-lg bg-navy px-3 text-xs font-semibold text-white hover:bg-navy-hover disabled:opacity-50"
                                                        >
                                                            <Send className="h-3 w-3" />
                                                            Kirim Undangan
                                                        </button>
                                                    </div>
                                                )}

                                                <form
                                                    onSubmit={handleSendMessage}
                                                    className="flex items-center gap-2 p-3"
                                                >
                                                    <input
                                                        type="text"
                                                        value={composerText}
                                                        onChange={(e) =>
                                                            setComposerText(
                                                                e.target.value,
                                                            )
                                                        }
                                                        placeholder="Tulis balasan untuk kreator TikTok..."
                                                        className="h-9 flex-1 rounded-lg border border-border-subtle bg-surface-muted/40 px-3 text-[14px] sm:text-[13px] outline-none focus:border-navy focus:bg-surface"
                                                    />
                                                    <button
                                                        type="submit"
                                                        disabled={
                                                            sendingMsg ||
                                                            !composerText.trim()
                                                        }
                                                        className="inline-flex h-9 items-center gap-1.5 rounded-xl bg-navy px-4 text-xs font-semibold text-white hover:bg-navy-hover disabled:opacity-50"
                                                    >
                                                        {sendingMsg ? (
                                                            <Loader2 className="h-3.5 w-3.5 animate-spin" />
                                                        ) : (
                                                            <Send className="h-3.5 w-3.5" />
                                                        )}
                                                        Kirim
                                                    </button>
                                                </form>
                                            </div>
                                        </>
                                    ) : (
                                        <div className="flex flex-1 flex-col items-center justify-center p-8 text-center">
                                            <MessageSquare className="h-8 w-8 text-text-muted/50" />
                                            <p className="mt-2 text-xs font-medium text-text-primary">
                                                Pilih percakapan di samping
                                                kiri
                                            </p>
                                            <p className="mt-0.5 text-[11px] text-text-muted">
                                                Atau ketik @username kreator di
                                                kanan atas untuk memulai obrolan
                                                DM TikTok Affiliate.
                                            </p>
                                        </div>
                                    )}
                                </div>
                            </div>
                        </div>
                    )}

                    {/* ================= TAB 6: PESANAN AFFILIATE ================= */}
                    {activeTab === "orders" && (
                        <AffiliateOrdersTab
                            orders={orderItems}
                            summary={orderSummary}
                            lastSyncedAt={ordersLastSyncedAt}
                            statusFilter={orderStatus}
                            searchQuery={orderSearch}
                            loading={ordersLoading}
                            syncing={ordersSyncing}
                            error={ordersError}
                            canViewFinancials={canViewFinancials}
                            onChangeStatus={(st) => setOrderStatus(st)}
                            onChangeSearch={(q) => setOrderSearch(q)}
                            onSubmitSearch={() =>
                                void loadAffiliateOrders(
                                    orderStatus,
                                    orderSearch,
                                )
                            }
                            onSyncOrders={() => void handleSyncAffiliateOrders()}
                            onChatCreator={(handle) =>
                                void handleOpenChatWithCreator(handle)
                            }
                        />
                    )}
                </div>
            )}
        </section>
    );
}
