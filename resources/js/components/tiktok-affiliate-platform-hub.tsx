import {
    AlertTriangle,
    Check,
    CheckCircle2,
    Copy,
    ExternalLink,
    Gift,
    Handshake,
    Loader2,
    MessageSquare,
    Plus,
    RefreshCw,
    Search,
    Send,
    Target,
    Trash2,
    UserPlus,
    X,
} from "lucide-react";
import { useCallback, useEffect, useMemo, useRef, useState } from "react";
import { formatDateTime, formatRupiahCompact } from "@/lib/format";
import { csrfHeaders } from "@/lib/instant-chat";

export type PlatformTabKey =
    | "open"
    | "target"
    | "samples"
    | "discover"
    | "inbox";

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
    product_count: number;
    creator_count: number;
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
];

const SAMPLE_FILTERS = [
    { key: "ALL", label: "Semua" },
    { key: "PENDING", label: "Menunggu" },
    { key: "AWAITING_SHIPMENT", label: "Siap Kirim" },
    { key: "SHIPPED", label: "Dikirim" },
    { key: "CONTENT_PENDING", label: "Menunggu Konten" },
    { key: "COMPLETED", label: "Selesai" },
    { key: "REJECTED", label: "Ditolak" },
];

const SAMPLE_STATUS_BADGE: Record<string, string> = {
    PENDING: "border-amber-200 bg-amber-50 text-amber-800",
    PENDING_APPROVAL: "border-amber-200 bg-amber-50 text-amber-800",
    AWAITING_SHIPMENT: "border-sky-200 bg-sky-50 text-sky-800",
    SHIPPED: "border-indigo-200 bg-indigo-50 text-navy",
    CONTENT_PENDING: "border-purple-200 bg-purple-50 text-purple-800",
    COMPLETED: "border-emerald-200 bg-emerald-50 text-emerald-700",
    REJECTED: "border-rose-200 bg-rose-50 text-rose-700",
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
        q === "inbox"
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

    const loadTargetCollaborations = useCallback(async () => {
        setTargetLoading(true);
        setTargetError(null);
        try {
            const res = await fetch(
                "/affiliates/tiktok-platform/target-collaborations",
                { headers: { Accept: "application/json" } },
            );
            const data = await res.json();
            if (data.ok) {
                setTargetItems(Array.isArray(data.items) ? data.items : []);
                setTargetMessage(data.message ?? null);
            } else {
                setTargetError(
                    data.message ?? "Gagal memuat Target Collaboration TikTok.",
                );
            }
        } catch {
            setTargetError(
                "Koneksi ke server terputus saat memuat Target Collab.",
            );
        } finally {
            setTargetLoading(false);
        }
    }, []);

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
        async (kw: string, minFol: string) => {
            setDiscoverLoading(true);
            setDiscoverError(null);
            setDiscoverQueried(true);
            try {
                const params = new URLSearchParams();
                if (kw.trim()) params.set("keyword", kw.trim());
                if (Number(minFol) > 0) params.set("min_followers", minFol);
                const res = await fetch(
                    `/affiliates/tiktok-platform/creators/discover?${params.toString()}`,
                    { headers: { Accept: "application/json" } },
                );
                const data = await res.json();
                if (data.ok) {
                    setDiscoverItems(
                        Array.isArray(data.creators) ? data.creators : [],
                    );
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
            void loadTargetCollaborations();
        } else if (activeTab === "samples") {
            void loadSampleApplications(sampleStatus);
        } else if (activeTab === "discover" && !discoverQueried) {
            void runDiscoverCreators(discoverKeyword, discoverMinFollowers);
        } else if (activeTab === "inbox") {
            void loadConversations(inboxFilter);
        }
    }, [
        activeTab,
        tiktokConnected,
        sampleStatus,
        inboxFilter,
        discoverQueried,
        discoverKeyword,
        discoverMinFollowers,
        openSearch,
        loadOpenCollaborations,
        loadTargetCollaborations,
        loadSampleApplications,
        runDiscoverCreators,
        loadConversations,
    ]);

    useEffect(() => {
        if (activeTab === "inbox" && selectedConvId) {
            void loadMessages(selectedConvId);
        } else if (!selectedConvId) {
            setMessages([]);
        }
    }, [activeTab, selectedConvId, loadMessages]);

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
                void loadTargetCollaborations();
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

    const handleRefreshActive = () => {
        if (activeTab === "open") void loadOpenCollaborations(openSearch);
        else if (activeTab === "target") void loadTargetCollaborations();
        else if (activeTab === "samples")
            void loadSampleApplications(sampleStatus);
        else if (activeTab === "discover")
            void runDiscoverCreators(discoverKeyword, discoverMinFollowers);
        else if (activeTab === "inbox") {
            void loadConversations(inboxFilter);
            if (selectedConvId) void loadMessages(selectedConvId);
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
                    : "overflow-hidden rounded-2xl border border-border-subtle bg-surface shadow-xs"
            }
        >
            {/* Header Executive (hanya saat standalone di /affiliates) */}
            {!embedded && (
            <div className="flex flex-wrap items-center justify-between gap-3 border-b border-border-subtle px-5 py-4">
                <div className="flex min-w-0 items-center gap-3">
                    <span className="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-navy text-white shadow-xs">
                        <Handshake className="h-5 w-5" />
                    </span>
                    <div className="min-w-0">
                        <div className="flex flex-wrap items-center gap-2">
                            <h2 className="text-[15px] font-semibold tracking-tight text-text-primary">
                                Pusat Kendali Platform TikTok Affiliate
                            </h2>
                            <span
                                className={`inline-flex items-center gap-1.5 rounded-full border px-2.5 py-0.5 text-[11px] font-medium ${
                                    tiktokConnected
                                        ? "border-emerald-200 bg-emerald-50 text-emerald-700"
                                        : "border-amber-200 bg-amber-50 text-amber-800"
                                }`}
                            >
                                <span
                                    className={`h-1.5 w-1.5 rounded-full ${
                                        tiktokConnected
                                            ? "bg-emerald-500"
                                            : "bg-amber-500"
                                    }`}
                                />
                                {tiktokConnected
                                    ? `${shopName ?? "JUNSO STORE"} · Live API`
                                    : "Belum Terhubung"}
                            </span>
                        </div>
                        <p className="mt-0.5 text-xs text-text-muted">
                            Atur komisi Open Collab, buat undangan Target
                            Collab, tinjau sampel gratis, cari kreator, dan
                            balas Inbox DM langsung ke TikTok Shop Seller
                            Center.
                        </p>
                    </div>
                </div>

                <div className="flex flex-wrap items-center gap-2">
                    {scopes && (
                        <div className="hidden items-center gap-1.5 xl:flex">
                            {[
                                {
                                    label: "Kolaborasi",
                                    ok:
                                        scopes.collaboration_read &&
                                        scopes.collaboration_write,
                                },
                                {
                                    label: "Creator Marketplace",
                                    ok: scopes.creator_marketplace,
                                },
                                {
                                    label: "Inbox Chat",
                                    ok: scopes.messages_write,
                                },
                            ].map((s) => (
                                <span
                                    key={s.label}
                                    className={`inline-flex items-center gap-1 rounded-md px-2 py-1 text-[10px] font-medium ${
                                        s.ok
                                            ? "bg-emerald-50 text-emerald-700"
                                            : "bg-slate-100 text-slate-500"
                                    }`}
                                >
                                    <CheckCircle2 className="h-3 w-3" />
                                    {s.label}
                                </span>
                            ))}
                        </div>
                    )}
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
                        Akun TikTok Shop belum terhubung ke Live API
                    </p>
                    <p className="mt-1 text-xs text-text-muted">
                        Sambungkan akun TikTok Shop terlebih dahulu di menu Toko
                        Online untuk mengaktifkan seluruh fitur Open Collab,
                        Target Collab, Sampel, Pencarian Kreator, dan Inbox
                        Chat.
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
                                            className="h-9 w-full rounded-xl border border-border-subtle bg-surface-muted/40 pr-3 pl-9 text-xs outline-none focus:border-navy focus:bg-surface"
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
                                                className="h-9 w-full rounded-xl border border-border-subtle bg-surface px-3 text-xs outline-none focus:border-navy"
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
                                                    className="mt-2 h-9 w-full rounded-xl border border-border-subtle bg-surface px-3 text-xs outline-none focus:border-navy"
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
                                                    className="h-9 w-24 rounded-xl border border-border-subtle bg-surface px-3 text-xs font-semibold outline-none focus:border-navy"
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
                                                {canManage && (
                                                    <th className="px-4 py-2.5 text-right">
                                                        Aksi
                                                    </th>
                                                )}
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
                                                    {canManage && (
                                                        <td className="px-4 py-3 text-right">
                                                            <div className="inline-flex items-center gap-1.5">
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
                                                                    Ubah Komisi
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
                                                            </div>
                                                        </td>
                                                    )}
                                                </tr>
                                            ))}
                                        </tbody>
                                    </table>
                                </div>
                            )}
                        </div>
                    )}

                    {/* ================= TAB 2: TARGET COLLABORATION ================= */}
                    {activeTab === "target" && (
                        <div className="space-y-4">
                            <div className="flex flex-wrap items-center justify-between gap-2.5">
                                <p className="text-xs text-text-muted">
                                    Undang kreator terpilih dengan komisi
                                    eksklusif dan opsi sampel gratis langsung
                                    dari CRM JUNSO.
                                </p>
                                {canManage && (
                                    <button
                                        type="button"
                                        onClick={() =>
                                            setTargetFormOpen((v) => !v)
                                        }
                                        className="inline-flex h-9 items-center gap-1.5 rounded-xl bg-navy px-3.5 text-xs font-semibold text-white hover:bg-navy-hover"
                                    >
                                        <Plus className="h-3.5 w-3.5" />
                                        {targetFormOpen
                                            ? "Tutup Form"
                                            : "Buat Kampanye Target"}
                                    </button>
                                )}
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
                                                className="h-9 w-full rounded-xl border border-border-subtle bg-surface px-3 text-xs outline-none focus:border-navy"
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
                                                className="h-9 w-full rounded-xl border border-border-subtle bg-surface px-3 text-xs outline-none focus:border-navy"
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
                                                className="h-9 w-full rounded-xl border border-border-subtle bg-surface px-3 text-xs outline-none focus:border-navy"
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
                                                    className="h-9 min-w-[200px] flex-1 rounded-xl border border-border-subtle bg-surface px-3 text-xs outline-none focus:border-navy"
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
                                                        className="h-9 w-20 rounded-xl border border-border-subtle bg-surface px-2.5 text-xs font-semibold outline-none focus:border-navy"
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
                                            className="h-9 w-full rounded-xl border border-border-subtle bg-surface px-3 text-xs outline-none focus:border-navy"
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
                                                className="w-full rounded-xl border border-border-subtle bg-surface p-2.5 text-xs outline-none focus:border-navy"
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
                                            className="rounded-xl border border-border-subtle bg-surface p-4"
                                        >
                                            <div className="flex items-start justify-between gap-2">
                                                <div className="min-w-0">
                                                    <h3 className="truncate text-sm font-semibold text-text-primary">
                                                        {camp.name}
                                                    </h3>
                                                    <p className="mt-0.5 text-[11px] text-text-muted">
                                                        ID {camp.id} ·{" "}
                                                        {camp.product_count}{" "}
                                                        produk ·{" "}
                                                        {camp.creator_count}{" "}
                                                        kreator
                                                    </p>
                                                </div>
                                                <span className="shrink-0 rounded-full border border-indigo-200 bg-indigo-50 px-2.5 py-0.5 text-[10px] font-semibold text-navy">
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
                                                            className="h-8 flex-1 rounded-lg border border-border-subtle px-2.5 text-xs outline-none focus:border-navy"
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
                                                        </span>
                                                        <div className="flex items-center gap-1.5">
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
                                    );
                                }}
                                className="flex flex-wrap items-center gap-2"
                            >
                                <div className="relative min-w-[220px] flex-1">
                                    <Search className="pointer-events-none absolute top-1/2 left-3 h-3.5 w-3.5 -translate-y-1/2 text-text-muted" />
                                    <input
                                        type="text"
                                        value={discoverKeyword}
                                        onChange={(e) =>
                                            setDiscoverKeyword(e.target.value)
                                        }
                                        placeholder="Kata kunci niche atau @username (misal: skincare, hair powder, men grooming)"
                                        className="h-9 w-full rounded-xl border border-border-subtle bg-surface-muted/40 pr-3 pl-9 text-xs outline-none focus:border-navy focus:bg-surface"
                                    />
                                </div>
                                <select
                                    value={discoverMinFollowers}
                                    onChange={(e) =>
                                        setDiscoverMinFollowers(e.target.value)
                                    }
                                    className="h-9 rounded-xl border border-border-subtle bg-surface px-3 text-xs outline-none focus:border-navy"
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
                                        className="h-8 w-52 rounded-lg border border-border-subtle bg-surface-muted/40 px-2.5 text-xs outline-none focus:border-navy focus:bg-surface"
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
                                                                    className={`max-w-[80%] rounded-2xl px-3.5 py-2.5 text-xs ${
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

                                            <form
                                                onSubmit={handleSendMessage}
                                                className="flex items-center gap-2 border-t border-border-subtle p-3"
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
                                                    className="h-9 flex-1 rounded-xl border border-border-subtle bg-surface-muted/40 px-3 text-xs outline-none focus:border-navy focus:bg-surface"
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
                </div>
            )}
        </section>
    );
}
