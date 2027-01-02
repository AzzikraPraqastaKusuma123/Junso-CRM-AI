import { Link } from "@inertiajs/react";
import {
    AlertTriangle,
    ArrowLeft,
    CheckCheck,
    ExternalLink,
    ImagePlus,
    Info,
    Loader2,
    MessageSquare,
    Package,
    RefreshCw,
    RotateCcw,
    Search,
    Send,
    ShoppingBag,
    Sparkles,
    Store,
    Truck,
    X,
    Zap,
} from "lucide-react";
import { useCallback, useEffect, useMemo, useRef, useState } from "react";
import { useModalBehavior } from "@/hooks/use-modal-behavior";
import { formatDateTime, formatRupiah, statusBadgeClass } from "@/lib/format";
import { csrfHeaders } from "@/lib/instant-chat";

type BuyerConversation = {
    conversation_id: string;
    buyer_id: string;
    buyer_name: string;
    buyer_avatar?: string | null;
    unread_count: number;
    can_send_message?: boolean;
    last_message: string;
    last_message_type?: string;
    last_message_at: string | null;
    updated_at?: string | null;
    matched_orders_count?: number;
    latest_order_number?: string | null;
    latest_order_status?: string | null;
};

type BuyerMessageCard = {
    kind: "product" | "order" | "logistics" | "return_refund" | "coupon" | string;
    product_id?: string | null;
    order_id?: string | null;
    return_id?: string | null;
    coupon_id?: string | null;
    tracking_number?: string | null;
    title?: string | null;
    sku?: string | null;
};

type BuyerMessage = {
    message_id: string;
    type?: string;
    sender_role: "SELLER" | "BUYER" | "SYSTEM" | string;
    sender_name: string;
    content: string;
    image_url?: string | null;
    video_url?: string | null;
    card?: BuyerMessageCard | null;
    sent_at: string | null;
};

type CatalogProduct = {
    product_id: string;
    title: string;
    sku: string | null;
    stock: number | null;
};

type MatchedOrder = {
    id: number;
    external_order_id: string;
    order_number: string;
    buyer_name?: string;
    buyer_user_id?: string | null;
    status_unified: string;
    status_label: string;
    shipping_provider: string | null;
    airwaybill_number: string | null;
    shipping_city: string | null;
    items_count: number;
    items_summary: string;
    gross_amount: number | null;
    ordered_at: string | null;
};

type MatchedComplaint = {
    id: number;
    batch_code: string | null;
    product_name: string;
    category: string;
    status: string;
    description: string;
    reported_on: string;
};

type TrackingEvent = {
    timestamp: string | null;
    description: string;
    status: string;
};

type CsPerformance = {
    support_session_count: number;
    response_percentage: string;
    response_time_mins: number;
    satisfaction_percentage: string;
};

const QUICK_REPLIES = [
    {
        label: "Cek Stok Ready",
        text: "Halo Kak, semua produk resmi JUNSO yang tampil di etalase saat ini tersedia dan siap diproses di hari yang sama sebelum batas jam kirim. Boleh info varian yang Kakak cari ya Kak.",
    },
    {
        label: "Info Pengiriman",
        text: "Halo Kak, pesanan yang sudah terkonfirmasi sebelum batas cutoff diproses dan diserahkan ke kurir di hari yang sama. Resi akan otomatis terupdate setelah dipindai kurir ya Kak.",
    },
    {
        label: "Cara Pakai BPOM",
        text: "Halo Kak, seluruh produk JUNSO diformulasikan khusus perawatan kulit dan grooming pria sehari-hari serta sudah terdaftar resmi BPOM. Boleh info jenis kulit Kakak supaya kami bantu urutan pemakaiannya.",
    },
    {
        label: "Panduan Komplain",
        text: "Halo Kak, mohon maaf atas ketidaknyamanannya. Boleh kirimkan foto paket dan video unboxing tanpa jeda beserta nomor pesanan agar tim QC kami segera membantu penanganannya ya Kak.",
    },
];

function formatShortTime(iso: string | null | undefined): string {
    if (!iso) return "";
    const d = new Date(iso);
    if (Number.isNaN(d.getTime())) return "";
    const now = new Date();
    const sameDay =
        d.getFullYear() === now.getFullYear() &&
        d.getMonth() === now.getMonth() &&
        d.getDate() === now.getDate();
    if (sameDay) {
        return d.toLocaleTimeString("id-ID", {
            hour: "2-digit",
            minute: "2-digit",
            hour12: false,
        });
    }
    return d.toLocaleDateString("id-ID", { day: "2-digit", month: "short" });
}

function dateDividerLabel(iso: string | null | undefined): string {
    if (!iso) return "";
    const d = new Date(iso);
    if (Number.isNaN(d.getTime())) return "";
    const now = new Date();
    const startNow = new Date(now.getFullYear(), now.getMonth(), now.getDate());
    const startD = new Date(d.getFullYear(), d.getMonth(), d.getDate());
    const diffDays = Math.round(
        (startNow.getTime() - startD.getTime()) / 86_400_000,
    );
    if (diffDays === 0) return "Hari Ini";
    if (diffDays === 1) return "Kemarin";
    return d.toLocaleDateString("id-ID", {
        day: "numeric",
        month: "short",
        year: "numeric",
    });
}

function initials(name: string): string {
    const clean = name.replace(/^@/, "").trim();
    if (!clean) return "PB";
    const parts = clean.split(/\s+/);
    if (parts.length >= 2) {
        return `${parts[0][0]}${parts[1][0]}`.toUpperCase();
    }
    return clean.slice(0, 2).toUpperCase();
}

export function TikTokBuyerCsInbox({
    initialConversationId = null,
    initialBuyerQuery = null,
    embedded = false,
}: {
    initialConversationId?: string | null;
    initialBuyerQuery?: string | null;
    embedded?: boolean;
}) {
    const [loading, setLoading] = useState(false);
    const [loadingMoreConvs, setLoadingMoreConvs] = useState(false);
    const [scopeMissing, setScopeMissing] = useState(false);
    const [shopName, setShopName] = useState<string>("JUNSO STORE");
    const [notice, setNotice] = useState<{
        tone: "info" | "success" | "error";
        text: string;
    } | null>(null);

    const [conversations, setConversations] = useState<BuyerConversation[]>([]);
    const [hasMoreConvs, setHasMoreConvs] = useState(false);
    const [nextConvToken, setNextConvToken] = useState<string | null>(null);
    const [unreadTotal, setUnreadTotal] = useState(0);
    const [catalogProducts, setCatalogProducts] = useState<CatalogProduct[]>(
        [],
    );
    const [recentOrders, setRecentOrders] = useState<MatchedOrder[]>([]);

    const [filter, setFilter] = useState<"all" | "unread">("all");
    const [search, setSearch] = useState(initialBuyerQuery ?? "");
    const [active, setActive] = useState<BuyerConversation | null>(null);
    const [mobileView, setMobileView] = useState<"list" | "chat">("list");
    const [mobileInfoOpen, setMobileInfoOpen] = useState(false);

    const [messages, setMessages] = useState<BuyerMessage[]>([]);
    const [loadingMsg, setLoadingMsg] = useState(false);
    const [loadingOlderMsg, setLoadingOlderMsg] = useState(false);
    const [hasMoreMsg, setHasMoreMsg] = useState(false);
    const [nextMsgToken, setNextMsgToken] = useState<string | null>(null);
    const [buyerOrders, setBuyerOrders] = useState<MatchedOrder[]>([]);
    const [buyerComplaints, setBuyerComplaints] = useState<MatchedComplaint[]>(
        [],
    );

    const [performance, setPerformance] = useState<CsPerformance | null>(null);

    const [draft, setDraft] = useState("");
    const [sending, setSending] = useState(false);
    const [uploadingImage, setUploadingImage] = useState(false);
    const [draftingAi, setDraftingAi] = useState(false);
    const [showQuickReplies, setShowQuickReplies] = useState(false);
    const [cardPicker, setCardPicker] = useState<"none" | "product" | "order">(
        "none",
    );
    const [lightboxUrl, setLightboxUrl] = useState<string | null>(null);
    const closeMobileInfo = useCallback(() => setMobileInfoOpen(false), []);
    const closeLightbox = useCallback(() => setLightboxUrl(null), []);
    useModalBehavior(mobileInfoOpen, closeMobileInfo);
    useModalBehavior(lightboxUrl !== null, closeLightbox);

    const [trackingOrderId, setTrackingOrderId] = useState<number | null>(null);
    const [trackingLoading, setTrackingLoading] = useState(false);
    const [trackingEvents, setTrackingEvents] = useState<TrackingEvent[]>([]);
    const [trackingMessage, setTrackingMessage] = useState<string | null>(null);

    const fileInputRef = useRef<HTMLInputElement | null>(null);
    const bottomRef = useRef<HTMLDivElement | null>(null);
    const initialSelectDoneRef = useRef(false);

    const loadConversations = useCallback(
        async (appendToken?: string | null) => {
            if (appendToken) {
                setLoadingMoreConvs(true);
            } else {
                setLoading(true);
            }
            try {
                const params = new URLSearchParams();
                if (filter !== "all") params.set("filter", filter);
                if (search.trim()) params.set("search", search.trim());
                if (appendToken) params.set("page_token", appendToken);

                const res = await fetch(
                    `/cs/tiktok/conversations?${params.toString()}`,
                    {
                        headers: { Accept: "application/json" },
                        credentials: "same-origin",
                    },
                );
                const data = await res.json();
                const list: BuyerConversation[] = Array.isArray(
                    data.conversations,
                )
                    ? data.conversations
                    : [];

                setScopeMissing(Boolean(data.scope_missing));
                if (data.shop_name) setShopName(String(data.shop_name));
                setHasMoreConvs(Boolean(data.has_more));
                setNextConvToken(
                    typeof data.next_page_token === "string"
                        ? data.next_page_token
                        : null,
                );
                if (typeof data.unread_total === "number") {
                    setUnreadTotal(data.unread_total);
                }
                if (Array.isArray(data.catalog_products)) {
                    setCatalogProducts(data.catalog_products);
                }
                if (Array.isArray(data.recent_orders)) {
                    setRecentOrders(data.recent_orders);
                }

                if (appendToken) {
                    setConversations((prev) => {
                        const existing = new Set(
                            prev.map((c) => c.conversation_id),
                        );
                        return [
                            ...prev,
                            ...list.filter(
                                (c) => !existing.has(c.conversation_id),
                            ),
                        ];
                    });
                } else {
                    setConversations(list);
                    if (!data.ok && !data.scope_missing && data.message) {
                        setNotice({
                            tone: "error",
                            text: String(data.message),
                        });
                    } else if (data.ok) {
                        setNotice(null);
                    }

                    if (!initialSelectDoneRef.current && list.length > 0) {
                        initialSelectDoneRef.current = true;
                        const matched = initialConversationId
                            ? list.find(
                                  (c) =>
                                      c.conversation_id ===
                                      initialConversationId,
                              )
                            : null;
                        if (matched) {
                            setActive(matched);
                            setMobileView("chat");
                        } else if (!active) {
                            setActive(list[0]);
                        }
                    }
                }
            } catch {
                setNotice({
                    tone: "error",
                    text: "Gagal menghubungi server saat memuat chat pembeli TikTok Shop.",
                });
            } finally {
                setLoading(false);
                setLoadingMoreConvs(false);
            }
        },
        // eslint-disable-next-line react-hooks/exhaustive-deps
        [filter, search, initialConversationId],
    );

    const loadPerformance = useCallback(async () => {
        try {
            const res = await fetch("/cs/tiktok/performance?days=30", {
                headers: { Accept: "application/json" },
                credentials: "same-origin",
            });
            if (!res.ok) return;
            const data = await res.json();
            if (data.ok && data.performance) {
                setPerformance(data.performance as CsPerformance);
            }
        } catch {
            // Opsional — abaikan jika scope belum aktif.
        }
    }, []);

    useEffect(() => {
        const t = window.setTimeout(() => {
            void loadConversations(null);
        }, 180);
        return () => window.clearTimeout(t);
    }, [loadConversations]);

    useEffect(() => {
        void loadPerformance();
    }, [loadPerformance]);

    const loadMessages = useCallback(
        async (conv: BuyerConversation, olderToken?: string | null) => {
            if (olderToken) {
                setLoadingOlderMsg(true);
            } else {
                setLoadingMsg(true);
            }
            try {
                const params = new URLSearchParams();
                if (olderToken) params.set("page_token", olderToken);
                if (conv.buyer_name) params.set("buyer_name", conv.buyer_name);
                if (conv.buyer_id) params.set("buyer_id", conv.buyer_id);

                const res = await fetch(
                    `/cs/tiktok/conversations/${encodeURIComponent(conv.conversation_id)}/messages?${params.toString()}`,
                    {
                        headers: { Accept: "application/json" },
                        credentials: "same-origin",
                    },
                );
                const data = await res.json();
                const incoming: BuyerMessage[] = Array.isArray(data.messages)
                    ? data.messages
                    : [];

                setHasMoreMsg(Boolean(data.has_more));
                setNextMsgToken(
                    typeof data.next_page_token === "string"
                        ? data.next_page_token
                        : null,
                );

                if (data.buyer_context) {
                    setBuyerOrders(
                        Array.isArray(data.buyer_context.orders)
                            ? data.buyer_context.orders
                            : [],
                    );
                    setBuyerComplaints(
                        Array.isArray(data.buyer_context.complaints)
                            ? data.buyer_context.complaints
                            : [],
                    );
                }

                if (olderToken) {
                    setMessages((prev) => {
                        const ids = new Set(prev.map((m) => m.message_id));
                        return [
                            ...incoming.filter((m) => !ids.has(m.message_id)),
                            ...prev,
                        ];
                    });
                } else {
                    setMessages(incoming);
                    if (!data.ok && data.message) {
                        setNotice({
                            tone: "error",
                            text: String(data.message),
                        });
                    }
                    // Tandai otomatis sudah dibaca bila masih ada badge belum dibaca.
                    if (conv.unread_count > 0 && data.ok) {
                        void fetch(
                            `/cs/tiktok/conversations/${encodeURIComponent(conv.conversation_id)}/read`,
                            {
                                method: "POST",
                                credentials: "same-origin",
                                headers: {
                                    Accept: "application/json",
                                    ...csrfHeaders(),
                                },
                            },
                        ).then(() => {
                            setConversations((prev) =>
                                prev.map((c) =>
                                    c.conversation_id === conv.conversation_id
                                        ? { ...c, unread_count: 0 }
                                        : c,
                                ),
                            );
                            setActive((prev) =>
                                prev?.conversation_id === conv.conversation_id
                                    ? { ...prev, unread_count: 0 }
                                    : prev,
                            );
                        }).catch(() => undefined);
                    }
                }
            } catch {
                setNotice({
                    tone: "error",
                    text: "Gagal memuat riwayat pesan pembeli TikTok Shop.",
                });
            } finally {
                setLoadingMsg(false);
                setLoadingOlderMsg(false);
            }
        },
        [],
    );

    useEffect(() => {
        if (active) {
            setCardPicker("none");
            setTrackingOrderId(null);
            setTrackingEvents([]);
            setTrackingMessage(null);
            void loadMessages(active, null);
        }
    }, [active?.conversation_id, loadMessages]);

    useEffect(() => {
        if (!loadingOlderMsg) {
            bottomRef.current?.scrollIntoView({ behavior: "smooth" });
        }
    }, [messages.length, active?.conversation_id, loadingOlderMsg]);

    const handleSelectConversation = (conv: BuyerConversation) => {
        setActive(conv);
        setMobileView("chat");
        setMobileInfoOpen(false);
    };

    const handleSendMessage = async (
        payload:
            | { type: "TEXT"; content: string }
            | { type: "PRODUCT_CARD"; product_id: string }
            | {
                  type: "ORDER_CARD" | "LOGISTICS_CARD";
                  order_id: string;
                  tracking_number?: string | null;
              },
    ) => {
        if (!active || sending) return;
        setSending(true);
        setNotice(null);
        try {
            const res = await fetch(
                `/cs/tiktok/conversations/${encodeURIComponent(active.conversation_id)}/reply`,
                {
                    method: "POST",
                    credentials: "same-origin",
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
                if (payload.type === "TEXT") setDraft("");
                setCardPicker("none");
                await loadMessages(active, null);
            } else {
                setNotice({
                    tone: "error",
                    text: String(data.message || "Gagal mengirim pesan."),
                });
            }
        } catch {
            setNotice({
                tone: "error",
                text: "Koneksi terputus saat mengirim balasan.",
            });
        } finally {
            setSending(false);
        }
    };

    const handleSubmitText = (e: React.FormEvent) => {
        e.preventDefault();
        if (!draft.trim()) return;
        void handleSendMessage({ type: "TEXT", content: draft.trim() });
    };

    const handleUploadImage = async (
        e: React.ChangeEvent<HTMLInputElement>,
    ) => {
        const file = e.target.files?.[0];
        e.target.value = "";
        if (!file || !active || uploadingImage) return;
        setUploadingImage(true);
        setNotice(null);
        try {
            const form = new FormData();
            form.append("image", file);
            const res = await fetch(
                `/cs/tiktok/conversations/${encodeURIComponent(active.conversation_id)}/image`,
                {
                    method: "POST",
                    credentials: "same-origin",
                    headers: {
                        Accept: "application/json",
                        ...csrfHeaders(),
                    },
                    body: form,
                },
            );
            const data = await res.json();
            if (res.ok && data.ok) {
                await loadMessages(active, null);
            } else {
                setNotice({
                    tone: "error",
                    text: String(data.message || "Gagal mengirim foto."),
                });
            }
        } catch {
            setNotice({
                tone: "error",
                text: "Gagal mengunggah foto ke CS TikTok Shop.",
            });
        } finally {
            setUploadingImage(false);
        }
    };

    const handleAiDraft = async () => {
        if (!active || draftingAi) return;
        setDraftingAi(true);
        try {
            const lastBuyerMsg = [...messages]
                .reverse()
                .find((m) => m.sender_role === "BUYER");
            const latestOrder = buyerOrders[0] ?? null;

            const res = await fetch("/cs/ai-reply", {
                method: "POST",
                credentials: "same-origin",
                headers: {
                    "Content-Type": "application/json",
                    Accept: "application/json",
                    ...csrfHeaders(),
                },
                body: JSON.stringify({
                    channel: "TikTok Shop",
                    buyer_name: active.buyer_name,
                    last_message:
                        lastBuyerMsg?.content || active.last_message || "",
                    order_number: latestOrder?.order_number ?? null,
                    status_label: latestOrder?.status_label ?? null,
                    shipping_provider: latestOrder?.shipping_provider ?? null,
                    airwaybill_number: latestOrder?.airwaybill_number ?? null,
                    items_summary: latestOrder?.items_summary ?? null,
                }),
            });
            const data = (await res.json().catch(() => ({}))) as {
                ok?: boolean;
                reply?: string;
                message?: string;
            };
            if (res.ok && data.ok && data.reply) {
                setDraft(String(data.reply));
            } else {
                setNotice({
                    tone: "error",
                    text:
                        data.message ||
                        `Gagal membuat draf balasan AI (HTTP ${res.status}).`,
                });
            }
        } catch {
            setNotice({
                tone: "error",
                text: "Tidak dapat terhubung ke server saat membuat draf AI.",
            });
        } finally {
            setDraftingAi(false);
        }
    };

    const handleTrackOrder = async (orderId: number) => {
        if (trackingOrderId === orderId && trackingEvents.length > 0) {
            setTrackingOrderId(null);
            return;
        }
        setTrackingOrderId(orderId);
        setTrackingLoading(true);
        setTrackingEvents([]);
        setTrackingMessage(null);
        try {
            const res = await fetch(`/cs/tiktok/orders/${orderId}/tracking`, {
                headers: { Accept: "application/json" },
                credentials: "same-origin",
            });
            const data = (await res.json().catch(() => ({}))) as {
                tracking?: TrackingEvent[];
                message?: string;
            };
            if (!res.ok) {
                setTrackingMessage(
                    String(
                        data.message ||
                            `Gagal memuat pelacakan paket (HTTP ${res.status}).`,
                    ),
                );
                return;
            }
            setTrackingEvents(Array.isArray(data.tracking) ? data.tracking : []);
            setTrackingMessage(
                String(
                    data.message ||
                        "Riwayat pelacakan paket berhasil dimuat.",
                ),
            );
        } catch {
            setTrackingMessage("Gagal mengambil pelacakan paket dari TikTok.");
        } finally {
            setTrackingLoading(false);
        }
    };

    const groupedMessages = useMemo(() => {
        const result: Array<{
            dateLabel: string;
            items: BuyerMessage[];
        }> = [];
        let lastDate = "";
        for (const msg of messages) {
            const dl = dateDividerLabel(msg.sent_at) || "Percakapan";
            if (dl !== lastDate) {
                result.push({ dateLabel: dl, items: [msg] });
                lastDate = dl;
            } else {
                result[result.length - 1].items.push(msg);
            }
        }
        return result;
    }, [messages]);

    const selectableOrders =
        buyerOrders.length > 0 ? buyerOrders : recentOrders.slice(0, 10);

    const renderOrderContextContent = () => (
        <div className="space-y-4">
            <div>
                <div className="mb-2 flex items-center justify-between">
                    <h4 className="text-[11px] font-semibold tracking-wide text-text-muted uppercase">
                        Pesanan Pembeli ({buyerOrders.length})
                    </h4>
                    <Link
                        href="/orders?channel=tiktok"
                        className="text-[11px] font-medium text-navy hover:underline"
                    >
                        Semua Order
                    </Link>
                </div>

                {buyerOrders.length === 0 ? (
                    <div className="rounded-lg border border-dashed border-border-subtle bg-surface-muted/40 p-3 text-[11.5px] text-text-muted">
                        Belum ada pesanan TikTok yang cocok otomatis dengan nama
                        pembeli ini. Anda tetap bisa kirim kartu pesanan dari
                        daftar pesanan terbaru di toolbar chat.
                    </div>
                ) : (
                    <div className="space-y-2.5">
                        {buyerOrders.map((ord) => (
                            <div
                                key={ord.id}
                                className="rounded-lg border border-border-subtle bg-surface p-3 text-xs"
                            >
                                <div className="flex items-start justify-between gap-2">
                                    <Link
                                        href={`/orders/${ord.id}`}
                                        className="font-mono text-[11.5px] font-semibold text-navy hover:underline"
                                    >
                                        #{ord.order_number}
                                    </Link>
                                    <span
                                        className={`inline-flex rounded-md border px-1.5 py-0.5 text-[10px] font-semibold ${statusBadgeClass(ord.status_unified)}`}
                                    >
                                        {ord.status_label}
                                    </span>
                                </div>
                                <p className="mt-1 line-clamp-2 text-[11.5px] text-text-primary">
                                    {ord.items_summary ||
                                        `${ord.items_count} item`}
                                </p>
                                <div className="mt-1.5 flex flex-wrap items-center gap-x-2 gap-y-0.5 text-[10.5px] text-text-muted">
                                    {ord.shipping_provider && (
                                        <span>{ord.shipping_provider}</span>
                                    )}
                                    {ord.airwaybill_number && (
                                        <span className="font-mono text-text-secondary">
                                            {ord.airwaybill_number}
                                        </span>
                                    )}
                                    {ord.gross_amount !== null && (
                                        <span className="font-semibold text-text-primary tabular-nums">
                                            {formatRupiah(ord.gross_amount)}
                                        </span>
                                    )}
                                </div>

                                <div className="mt-2.5 flex flex-wrap gap-1.5">
                                    <button
                                        type="button"
                                        onClick={() =>
                                            void handleTrackOrder(ord.id)
                                        }
                                        className="inline-flex h-7 items-center gap-1 rounded-md border border-border-subtle bg-surface-muted/60 px-2 text-[11px] font-medium text-text-primary hover:border-navy/40 hover:bg-surface-muted"
                                    >
                                        <Truck className="h-3 w-3 text-navy" />
                                        Lacak Paket
                                    </button>
                                    {active &&
                                        active.can_send_message !== false && (
                                            <button
                                                type="button"
                                                disabled={sending}
                                                onClick={() =>
                                                    void handleSendMessage({
                                                        type: "ORDER_CARD",
                                                        order_id:
                                                            ord.external_order_id,
                                                    })
                                                }
                                                className="inline-flex h-7 items-center gap-1 rounded-md border border-border-subtle bg-surface px-2 text-[11px] font-medium text-navy hover:bg-indigo-50"
                                            >
                                                <Package className="h-3 w-3" />
                                                Kirim Kartu
                                            </button>
                                        )}
                                </div>

                                {trackingOrderId === ord.id && (
                                    <div className="mt-2.5 rounded-lg border border-border-subtle bg-surface-muted/50 p-2.5">
                                        {trackingLoading ? (
                                            <p className="flex items-center gap-1.5 text-[11px] text-text-muted">
                                                <Loader2 className="h-3 w-3 animate-spin" />
                                                Mengambil status kurir TikTok...
                                            </p>
                                        ) : trackingEvents.length === 0 ? (
                                            <p className="text-[11px] text-text-muted">
                                                {trackingMessage ||
                                                    "Belum ada titik pelacakan."}
                                            </p>
                                        ) : (
                                            <ol className="space-y-1.5 border-l border-navy/25 pl-2.5">
                                                {trackingEvents
                                                    .slice(0, 6)
                                                    .map((ev, idx) => (
                                                        <li
                                                            key={idx}
                                                            className="text-[11px]"
                                                        >
                                                            <p className="font-medium text-text-primary">
                                                                {ev.description}
                                                            </p>
                                                            {ev.timestamp && (
                                                                <p className="text-[10px] text-text-muted">
                                                                    {formatDateTime(
                                                                        ev.timestamp,
                                                                    )}
                                                                </p>
                                                            )}
                                                        </li>
                                                    ))}
                                            </ol>
                                        )}
                                    </div>
                                )}
                            </div>
                        ))}
                    </div>
                )}
            </div>

            {buyerComplaints.length > 0 && (
                <div>
                    <h4 className="mb-2 text-[11px] font-semibold tracking-wide text-rose-700 uppercase">
                        Riwayat Retur / QC ({buyerComplaints.length})
                    </h4>
                    <div className="space-y-2">
                        {buyerComplaints.map((c) => (
                            <div
                                key={c.id}
                                className="rounded-lg border border-rose-200/80 bg-rose-50/40 p-2.5 text-[11.5px]"
                            >
                                <div className="flex items-center justify-between gap-2">
                                    <span className="font-semibold text-rose-900">
                                        {c.product_name}
                                    </span>
                                    <span className="rounded bg-white px-1.5 py-0.5 text-[10px] font-semibold text-rose-700">
                                        {c.status}
                                    </span>
                                </div>
                                <p className="mt-1 text-[11px] text-text-secondary">
                                    {c.description}
                                </p>
                            </div>
                        ))}
                    </div>
                </div>
            )}
        </div>
    );

    return (
        <div className="space-y-3">
            {/* Baris Kontrol & SLA CS */}
            <div className="flex flex-wrap items-center justify-between gap-2.5">
                <div className="flex flex-wrap items-center gap-2">
                    <span className="inline-flex items-center gap-1.5 text-xs font-semibold text-text-primary">
                        <Store className="h-4 w-4 text-navy" />
                        Chat Pemesan {shopName}
                    </span>
                    <span className="rounded-md border border-border-subtle bg-surface-muted px-2 py-0.5 text-[11px] font-medium text-text-secondary tabular-nums">
                        {conversations.length} chat
                    </span>
                    {unreadTotal > 0 && (
                        <span className="rounded-md bg-rose-600 px-2 py-0.5 text-[11px] font-semibold text-white tabular-nums">
                            {unreadTotal} belum dibaca
                        </span>
                    )}
                    {performance && (
                        <span className="hidden items-center gap-2 rounded-md border border-emerald-200 bg-emerald-50/70 px-2.5 py-0.5 text-[11px] font-medium text-emerald-800 sm:inline-flex tabular-nums">
                            <span>SLA Balas {performance.response_percentage}</span>
                            <span>·</span>
                            <span>{performance.response_time_mins} mnt</span>
                            <span>·</span>
                            <span>
                                Puas {performance.satisfaction_percentage}
                            </span>
                        </span>
                    )}
                </div>

                <div className="flex flex-wrap items-center gap-1.5">
                    {(
                        [
                            { key: "all", label: "Semua" },
                            { key: "unread", label: "Belum Dibaca" },
                        ] as const
                    ).map((f) => (
                        <button
                            key={f.key}
                            type="button"
                            onClick={() => setFilter(f.key)}
                            className={`h-8 rounded-lg border px-2.5 text-xs font-medium transition-colors ${
                                filter === f.key
                                    ? "border-navy bg-navy text-white"
                                    : "border-border-subtle bg-surface text-text-secondary hover:bg-surface-muted"
                            }`}
                        >
                            {f.label}
                        </button>
                    ))}

                    <button
                        type="button"
                        disabled={loading}
                        onClick={() => void loadConversations(null)}
                        className="inline-flex h-8 items-center gap-1.5 rounded-lg border border-border-subtle bg-surface px-2.5 text-xs font-medium text-text-primary hover:bg-surface-muted disabled:opacity-50"
                    >
                        <RefreshCw
                            className={`h-3.5 w-3.5 ${loading ? "animate-spin" : ""}`}
                        />
                        Muat Ulang
                    </button>
                </div>
            </div>

            {notice && (
                <div
                    className={`flex items-center justify-between gap-2 rounded-lg border px-3.5 py-2.5 text-xs ${
                        notice.tone === "error"
                            ? "border-rose-200 bg-rose-50 text-rose-800"
                            : notice.tone === "success"
                              ? "border-emerald-200 bg-emerald-50 text-emerald-800"
                              : "border-amber-200 bg-amber-50 text-amber-900"
                    }`}
                >
                    <span>{notice.text}</span>
                    <button
                        type="button"
                        onClick={() => setNotice(null)}
                        className="rounded p-0.5 hover:bg-black/5"
                    >
                        <X className="h-3.5 w-3.5" />
                    </button>
                </div>
            )}

            {/* Panduan Aktivasi Scope Customer Service bila belum dicentang di TikTok Partner Center */}
            {scopeMissing ? (
                <div className="space-y-4">
                    <div className="rounded-[10px] border border-amber-200 bg-amber-50/60 p-4 sm:p-5">
                        <div className="flex flex-wrap items-start justify-between gap-3">
                            <div className="flex items-start gap-3">
                                <AlertTriangle className="mt-0.5 h-5 w-5 shrink-0 text-amber-700" />
                                <div className="space-y-1.5 text-xs text-amber-950">
                                    <p className="text-sm font-semibold">
                                        Izin Layanan Pembeli (Customer Service)
                                        Belum Aktif di TikTok Shop
                                    </p>
                                    <p className="leading-relaxed text-amber-900">
                                        Antarmuka chat pembeli, kirim foto,
                                        kartu produk, kartu pesanan, dan AI CS
                                        sudah siap. Minta Administrator
                                        mengaktifkan izin Customer Service untuk{" "}
                                        {shopName} agar pesan pembeli langsung
                                        masuk ke sini:
                                    </p>
                                    <ol className="list-decimal space-y-1 pl-4 text-amber-900">
                                        <li>
                                            Administrator membuka{" "}
                                            <strong>
                                                TikTok Shop Partner Center
                                            </strong>{" "}
                                            → <strong>App dan Service</strong> →{" "}
                                            <strong>Manage</strong>.
                                        </li>
                                        <li>
                                            Aktifkan izin{" "}
                                            <strong>Customer Service</strong>{" "}
                                            lalu klik <strong>Publish</strong>.
                                        </li>
                                        <li>
                                            Kembali ke CRM JUNSO menu{" "}
                                            <strong>Toko Online</strong> lalu
                                            klik{" "}
                                            <strong>
                                                Sambungkan Ulang TikTok Shop
                                            </strong>
                                            .
                                        </li>
                                    </ol>
                                </div>
                            </div>
                            <Link
                                href="/channels"
                                className="inline-flex h-9 shrink-0 items-center gap-1.5 rounded-lg bg-navy px-3.5 text-xs font-semibold text-white hover:bg-navy-hover"
                            >
                                Buka Toko Online
                                <ExternalLink className="h-3.5 w-3.5" />
                            </Link>
                        </div>
                    </div>

                    {/* Pesanan TikTok Terbaru tetap bisa dilacak real-time sambil menunggu aktivasi scope CS */}
                    {recentOrders.length > 0 && (
                        <div className="rounded-[10px] border border-border-subtle bg-surface">
                            <div className="flex flex-wrap items-center justify-between gap-2 border-b border-border-subtle px-4 py-3">
                                <div>
                                    <h3 className="text-xs font-semibold text-text-primary">
                                        Pesanan TikTok Shop Terbaru — Lacak
                                        Paket Real-Time
                                    </h3>
                                    <p className="text-[11px] text-text-muted">
                                        Fitur lacak paket sudah aktif
                                        menggunakan izin Fulfillment JUNSO.
                                    </p>
                                </div>
                                <Link
                                    href="/orders?channel=tiktok"
                                    className="text-xs font-medium text-navy hover:underline"
                                >
                                    Lihat Semua Pesanan →
                                </Link>
                            </div>
                            <div className="divide-y divide-border-subtle">
                                {recentOrders.slice(0, 8).map((ord) => (
                                    <div key={ord.id} className="px-4 py-3">
                                        <div className="flex flex-wrap items-center justify-between gap-2">
                                            <div className="min-w-0">
                                                <div className="flex flex-wrap items-center gap-2">
                                                    <Link
                                                        href={`/orders/${ord.id}`}
                                                        className="font-mono text-xs font-semibold text-navy hover:underline"
                                                    >
                                                        #{ord.order_number}
                                                    </Link>
                                                    <span className="text-xs font-medium text-text-primary">
                                                        {ord.buyer_name}
                                                    </span>
                                                    <span
                                                        className={`rounded-md border px-1.5 py-0.5 text-[10px] font-semibold ${statusBadgeClass(ord.status_unified)}`}
                                                    >
                                                        {ord.status_label}
                                                    </span>
                                                </div>
                                                <p className="mt-0.5 truncate text-[11px] text-text-muted">
                                                    {ord.items_summary}
                                                    {ord.airwaybill_number
                                                        ? ` · Resi ${ord.airwaybill_number}`
                                                        : ""}
                                                </p>
                                            </div>
                                            <button
                                                type="button"
                                                onClick={() =>
                                                    void handleTrackOrder(
                                                        ord.id,
                                                    )
                                                }
                                                className="inline-flex h-8 items-center gap-1.5 rounded-lg border border-border-subtle bg-surface px-2.5 text-xs font-medium text-text-primary hover:bg-surface-muted"
                                            >
                                                <Truck className="h-3.5 w-3.5 text-navy" />
                                                Lacak Paket
                                            </button>
                                        </div>

                                        {trackingOrderId === ord.id && (
                                            <div className="mt-2.5 rounded-lg border border-border-subtle bg-surface-muted/50 p-3">
                                                {trackingLoading ? (
                                                    <p className="flex items-center gap-1.5 text-xs text-text-muted">
                                                        <Loader2 className="h-3.5 w-3.5 animate-spin" />
                                                        Memuat timeline kurir
                                                        dari TikTok Shop...
                                                    </p>
                                                ) : trackingEvents.length ===
                                                  0 ? (
                                                    <p className="text-xs text-text-muted">
                                                        {trackingMessage ||
                                                            "Belum ada riwayat perpindahan paket."}
                                                    </p>
                                                ) : (
                                                    <ol className="space-y-1.5 border-l-2 border-navy/25 pl-3">
                                                        {trackingEvents.map(
                                                            (ev, idx) => (
                                                                <li
                                                                    key={idx}
                                                                    className="text-xs"
                                                                >
                                                                    <p className="font-medium text-text-primary">
                                                                        {
                                                                            ev.description
                                                                        }
                                                                    </p>
                                                                    {ev.timestamp && (
                                                                        <p className="text-[10.5px] text-text-muted">
                                                                            {formatDateTime(
                                                                                ev.timestamp,
                                                                            )}
                                                                        </p>
                                                                    )}
                                                                </li>
                                                            ),
                                                        )}
                                                    </ol>
                                                )}
                                            </div>
                                        )}
                                    </div>
                                ))}
                            </div>
                        </div>
                    )}
                </div>
            ) : (
                /* Workspace 3 Kolom Desktop + WhatsApp Master-Detail Mobile */
                <div
                    className={`grid grid-cols-1 overflow-hidden rounded-[10px] border border-border-subtle bg-surface lg:grid-cols-12 ${
                        embedded
                            ? "h-[min(75dvh,640px)] min-h-[280px] lg:h-[640px]"
                            : "h-[calc(100dvh-14.5rem)] min-h-[280px] max-h-[760px] sm:h-[calc(100dvh-14rem)] lg:min-h-[520px]"
                    }`}
                >
                    {/* KOLOM 1: Daftar Percakapan Pembeli */}
                    <div
                        className={`min-h-0 flex-col border-border-subtle lg:col-span-3 lg:flex lg:border-r ${
                            mobileView === "chat" && active ? "hidden" : "flex"
                        }`}
                    >
                        <div className="shrink-0 border-b border-border-subtle p-2.5">
                            <div className="relative">
                                <Search className="pointer-events-none absolute top-1/2 left-2.5 h-3.5 w-3.5 -translate-y-1/2 text-text-muted" />
                                <input
                                    type="text"
                                    value={search}
                                    onChange={(e) => setSearch(e.target.value)}
                                    placeholder="Cari pembeli, pesan, order..."
                                    className="h-9 w-full rounded-lg border border-border-subtle bg-surface-muted/40 pr-2.5 pl-8 text-[13.5px] text-text-primary outline-none focus:border-navy focus:bg-surface sm:text-xs"
                                />
                            </div>
                        </div>

                        <div className="min-h-0 flex-1 divide-y divide-border-subtle overflow-y-auto">
                            {loading && conversations.length === 0 ? (
                                <div className="flex items-center justify-center gap-2 py-12 text-xs text-text-muted">
                                    <Loader2 className="h-4 w-4 animate-spin text-navy" />
                                    Memuat chat pembeli TikTok...
                                </div>
                            ) : conversations.length === 0 ? (
                                <div className="px-4 py-12 text-center text-xs text-text-muted">
                                    <MessageSquare className="mx-auto mb-2 h-6 w-6 text-text-muted/60" />
                                    Belum ada percakapan pembeli pada filter
                                    ini.
                                </div>
                            ) : (
                                <>
                                    {conversations.map((conv) => {
                                        const isSelected =
                                            active?.conversation_id ===
                                            conv.conversation_id;
                                        return (
                                            <button
                                                key={conv.conversation_id}
                                                type="button"
                                                onClick={() =>
                                                    handleSelectConversation(
                                                        conv,
                                                    )
                                                }
                                                className={`flex w-full items-start gap-2.5 px-3 py-3 text-left transition-colors ${
                                                    isSelected
                                                        ? "bg-navy/[0.06]"
                                                        : "hover:bg-surface-muted/60"
                                                }`}
                                            >
                                                {conv.buyer_avatar ? (
                                                    <img
                                                        src={conv.buyer_avatar}
                                                        alt={conv.buyer_name}
                                                        className="h-9 w-9 shrink-0 rounded-full border border-border-subtle object-cover"
                                                    />
                                                ) : (
                                                    <div className="flex h-9 w-9 shrink-0 items-center justify-center rounded-full bg-navy/10 text-xs font-semibold text-navy">
                                                        {initials(
                                                            conv.buyer_name,
                                                        )}
                                                    </div>
                                                )}
                                                <div className="min-w-0 flex-1">
                                                    <div className="flex items-center justify-between gap-1.5">
                                                        <p className="truncate text-xs font-semibold text-text-primary">
                                                            {conv.buyer_name}
                                                        </p>
                                                        <span className="shrink-0 text-[10px] text-text-muted tabular-nums">
                                                            {formatShortTime(
                                                                conv.last_message_at,
                                                            )}
                                                        </span>
                                                    </div>
                                                    <p className="mt-0.5 truncate text-[11.5px] text-text-muted">
                                                        {conv.last_message ||
                                                            "Ketuk untuk membuka percakapan"}
                                                    </p>
                                                    <div className="mt-1 flex items-center justify-between gap-1.5">
                                                        {conv.latest_order_number ? (
                                                            <span className="truncate rounded bg-surface-muted px-1.5 py-0.5 font-mono text-[10px] text-text-secondary">
                                                                #
                                                                {
                                                                    conv.latest_order_number
                                                                }
                                                            </span>
                                                        ) : conv.can_send_message ===
                                                          false ? (
                                                            <span className="text-[10px] text-amber-700">
                                                                Jendela balas
                                                                habis
                                                            </span>
                                                        ) : (
                                                            <span />
                                                        )}
                                                        {conv.unread_count >
                                                            0 && (
                                                            <span className="rounded-full bg-rose-600 px-1.5 py-0.5 text-[10px] font-semibold text-white tabular-nums">
                                                                {
                                                                    conv.unread_count
                                                                }
                                                            </span>
                                                        )}
                                                    </div>
                                                </div>
                                            </button>
                                        );
                                    })}
                                    {hasMoreConvs && nextConvToken && (
                                        <div className="p-2.5 text-center">
                                            <button
                                                type="button"
                                                disabled={loadingMoreConvs}
                                                onClick={() =>
                                                    void loadConversations(
                                                        nextConvToken,
                                                    )
                                                }
                                                className="inline-flex h-8 items-center gap-1.5 rounded-lg border border-border-subtle px-3 text-xs font-medium text-navy hover:bg-surface-muted"
                                            >
                                                {loadingMoreConvs && (
                                                    <Loader2 className="h-3 w-3 animate-spin" />
                                                )}
                                                Muat Lebih Banyak
                                            </button>
                                        </div>
                                    )}
                                </>
                            )}
                        </div>
                    </div>

                    {/* KOLOM 2: Ruang Chat Pembeli */}
                    <div
                        className={`min-h-0 flex-col lg:col-span-6 lg:flex lg:border-r lg:border-border-subtle ${
                            mobileView === "chat" && active
                                ? "flex"
                                : "hidden lg:flex"
                        }`}
                    >
                        {!active ? (
                            <div className="flex flex-1 flex-col items-center justify-center p-8 text-center">
                                <MessageSquare className="h-8 w-8 text-text-muted/50" />
                                <p className="mt-2 text-xs font-medium text-text-primary">
                                    Pilih percakapan pembeli di sebelah kiri
                                </p>
                                <p className="mt-1 max-w-xs text-[11.5px] text-text-muted">
                                    Anda dapat membalas teks, kirim foto, kartu
                                    produk, kartu pesanan, dan meminta Bantu
                                    Tulis AI berbasis status resi.
                                </p>
                            </div>
                        ) : (
                            <>
                                {/* Header Ruang Chat */}
                                <div className="flex shrink-0 items-center justify-between gap-2 border-b border-border-subtle px-3.5 py-2.5">
                                    <div className="flex min-w-0 items-center gap-2">
                                        <button
                                            type="button"
                                            onClick={() =>
                                                setMobileView("list")
                                            }
                                            className="inline-flex h-9 w-9 shrink-0 items-center justify-center rounded-lg border border-border-subtle text-text-primary hover:bg-surface-muted lg:hidden"
                                            aria-label="Kembali ke daftar chat"
                                        >
                                            <ArrowLeft className="h-4 w-4" />
                                        </button>
                                        {active.buyer_avatar ? (
                                            <img
                                                src={active.buyer_avatar}
                                                alt={active.buyer_name}
                                                className="h-8 w-8 shrink-0 rounded-full border border-border-subtle object-cover"
                                            />
                                        ) : (
                                            <div className="flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-navy/10 text-xs font-semibold text-navy">
                                                {initials(active.buyer_name)}
                                            </div>
                                        )}
                                        <div className="min-w-0">
                                            <p className="truncate text-sm font-semibold text-text-primary">
                                                {active.buyer_name}
                                            </p>
                                            <p className="truncate text-[11px] text-text-muted">
                                                {active.can_send_message ===
                                                false
                                                    ? "Jendela balas berakhir (lewat 30 hari chat / 60 hari order)"
                                                    : `Pembeli TikTok Shop · ${buyerOrders.length} pesanan cocok`}
                                            </p>
                                        </div>
                                    </div>

                                    <div className="flex shrink-0 items-center gap-1.5">
                                        <button
                                            type="button"
                                            onClick={() =>
                                                setMobileInfoOpen(true)
                                            }
                                            className="inline-flex h-9 items-center gap-1 rounded-lg border border-border-subtle px-2.5 text-xs font-medium text-text-primary hover:bg-surface-muted lg:hidden"
                                        >
                                            <Info className="h-3.5 w-3.5 text-navy" />
                                            Order ({buyerOrders.length})
                                        </button>
                                        <button
                                            type="button"
                                            disabled={loadingMsg}
                                            onClick={() =>
                                                void loadMessages(active, null)
                                            }
                                            className="inline-flex h-8 w-8 items-center justify-center rounded-lg border border-border-subtle text-text-secondary hover:bg-surface-muted"
                                            title="Segarkan pesan"
                                        >
                                            <RefreshCw
                                                className={`h-3.5 w-3.5 ${loadingMsg ? "animate-spin" : ""}`}
                                            />
                                        </button>
                                    </div>
                                </div>

                                {/* Feed Pesan */}
                                <div className="min-h-0 flex-1 space-y-3 overflow-y-auto bg-surface-muted/35 p-3.5 sm:p-4">
                                    {hasMoreMsg && nextMsgToken && (
                                        <div className="text-center">
                                            <button
                                                type="button"
                                                disabled={loadingOlderMsg}
                                                onClick={() =>
                                                    void loadMessages(
                                                        active,
                                                        nextMsgToken,
                                                    )
                                                }
                                                className="inline-flex h-7 items-center gap-1 rounded-full border border-border-subtle bg-surface px-3 text-[11px] font-medium text-navy hover:bg-surface-muted"
                                            >
                                                {loadingOlderMsg && (
                                                    <Loader2 className="h-3 w-3 animate-spin" />
                                                )}
                                                Muat pesan lebih lama
                                            </button>
                                        </div>
                                    )}

                                    {loadingMsg ? (
                                        <div className="flex items-center justify-center gap-2 py-12 text-xs text-text-muted">
                                            <Loader2 className="h-4 w-4 animate-spin text-navy" />
                                            Memuat percakapan...
                                        </div>
                                    ) : messages.length === 0 ? (
                                        <div className="py-12 text-center text-xs text-text-muted">
                                            Belum ada riwayat pesan pada
                                            percakapan ini.
                                        </div>
                                    ) : (
                                        groupedMessages.map((group) => (
                                            <div
                                                key={group.dateLabel}
                                                className="space-y-2.5"
                                            >
                                                <div className="flex justify-center">
                                                    <span className="rounded-full border border-border-subtle bg-surface px-2.5 py-0.5 text-[10.5px] font-medium text-text-muted">
                                                        {group.dateLabel}
                                                    </span>
                                                </div>

                                                {group.items.map((m) => {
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
                                                                <span className="max-w-md rounded-lg border border-border-subtle bg-surface px-3 py-1 text-center text-[11px] text-text-muted">
                                                                    {m.content}
                                                                </span>
                                                            </div>
                                                        );
                                                    }

                                                    const isSeller =
                                                        m.sender_role ===
                                                        "SELLER";
                                                    return (
                                                        <div
                                                            key={m.message_id}
                                                            className={`flex ${isSeller ? "justify-end" : "justify-start"}`}
                                                        >
                                                            <div
                                                                className={`max-w-[85%] rounded-xl px-3.5 py-2.5 text-[13px] leading-relaxed sm:max-w-[78%] ${
                                                                    isSeller
                                                                        ? "bg-navy text-white"
                                                                        : "border border-border-subtle bg-surface text-text-primary"
                                                                }`}
                                                            >
                                                                {m.image_url && (
                                                                    <button
                                                                        type="button"
                                                                        onClick={() =>
                                                                            setLightboxUrl(
                                                                                m.image_url ??
                                                                                    null,
                                                                            )
                                                                        }
                                                                        className="mb-1.5 block overflow-hidden rounded-lg border border-black/10"
                                                                    >
                                                                        <img
                                                                            src={
                                                                                m.image_url
                                                                            }
                                                                            alt="Lampiran chat"
                                                                            className="max-h-56 w-auto object-cover"
                                                                        />
                                                                    </button>
                                                                )}

                                                                {m.card && (
                                                                    <div
                                                                        className={`mb-1.5 rounded-lg border p-2.5 text-xs ${
                                                                            isSeller
                                                                                ? "border-white/20 bg-white/10 text-white"
                                                                                : "border-border-subtle bg-surface-muted text-text-primary"
                                                                        }`}
                                                                    >
                                                                        <div className="flex items-center gap-1.5 text-[10.5px] font-semibold opacity-80">
                                                                            {m
                                                                                .card
                                                                                .kind ===
                                                                            "product" ? (
                                                                                <ShoppingBag className="h-3.5 w-3.5" />
                                                                            ) : m
                                                                                  .card
                                                                                  .kind ===
                                                                              "logistics" ? (
                                                                                <Truck className="h-3.5 w-3.5" />
                                                                            ) : m
                                                                                  .card
                                                                                  .kind ===
                                                                              "return_refund" ? (
                                                                                <RotateCcw className="h-3.5 w-3.5" />
                                                                            ) : (
                                                                                <Package className="h-3.5 w-3.5" />
                                                                            )}
                                                                            <span>
                                                                                {m
                                                                                    .card
                                                                                    .kind ===
                                                                                "product"
                                                                                    ? "Kartu Produk"
                                                                                    : m
                                                                                            .card
                                                                                            .kind ===
                                                                                        "logistics"
                                                                                      ? "Kartu Pengiriman"
                                                                                      : m
                                                                                              .card
                                                                                              .kind ===
                                                                                          "return_refund"
                                                                                        ? "Kartu Retur / Refund"
                                                                                        : m
                                                                                                .card
                                                                                                .kind ===
                                                                                            "coupon"
                                                                                          ? "Kartu Voucher"
                                                                                          : "Kartu Pesanan"}
                                                                            </span>
                                                                        </div>
                                                                        <p className="mt-1 font-semibold">
                                                                            {m
                                                                                .card
                                                                                .title ||
                                                                                (m
                                                                                    .card
                                                                                    .order_id
                                                                                    ? `Order #${m.card.order_id}`
                                                                                    : m
                                                                                            .card
                                                                                            .product_id
                                                                                      ? `Produk #${m.card.product_id}`
                                                                                      : m.content)}
                                                                        </p>
                                                                        {m.card
                                                                            .sku && (
                                                                            <p className="mt-0.5 font-mono text-[10.5px] opacity-80">
                                                                                SKU{" "}
                                                                                {
                                                                                    m
                                                                                        .card
                                                                                        .sku
                                                                                }
                                                                            </p>
                                                                        )}
                                                                        {m.card
                                                                            .tracking_number && (
                                                                            <p className="mt-0.5 font-mono text-[10.5px] opacity-80">
                                                                                Resi:{" "}
                                                                                {
                                                                                    m
                                                                                        .card
                                                                                        .tracking_number
                                                                                }
                                                                            </p>
                                                                        )}
                                                                    </div>
                                                                )}

                                                                {!m.image_url &&
                                                                    !m.card && (
                                                                        <p className="whitespace-pre-wrap break-words">
                                                                            {
                                                                                m.content
                                                                            }
                                                                        </p>
                                                                    )}

                                                                <div
                                                                    className={`mt-1 flex items-center justify-end gap-1 text-[10px] ${
                                                                        isSeller
                                                                            ? "text-white/70"
                                                                            : "text-text-muted"
                                                                    }`}
                                                                >
                                                                    {m.sent_at && (
                                                                        <span>
                                                                            {formatShortTime(
                                                                                m.sent_at,
                                                                            )}
                                                                        </span>
                                                                    )}
                                                                    {isSeller && (
                                                                        <CheckCheck className="h-3 w-3" />
                                                                    )}
                                                                </div>
                                                            </div>
                                                        </div>
                                                    );
                                                })}
                                            </div>
                                        ))
                                    )}
                                    <div ref={bottomRef} />
                                </div>

                                {/* Panel Picker Kartu Produk / Pesanan */}
                                {cardPicker !== "none" && (
                                    <div className="shrink-0 border-t border-border-subtle bg-surface-muted/70 px-3.5 py-2.5">
                                        <div className="mb-2 flex items-center justify-between">
                                            <span className="text-[11px] font-semibold text-text-primary">
                                                {cardPicker === "product"
                                                    ? "Pilih Produk TikTok untuk Dikirim"
                                                    : "Pilih Pesanan untuk Kirim Kartu Order / Resi"}
                                            </span>
                                            <button
                                                type="button"
                                                onClick={() =>
                                                    setCardPicker("none")
                                                }
                                                className="rounded p-0.5 text-text-muted hover:bg-black/5"
                                            >
                                                <X className="h-3.5 w-3.5" />
                                            </button>
                                        </div>
                                        {cardPicker === "product" ? (
                                            <div className="flex max-h-36 flex-col gap-1.5 overflow-y-auto">
                                                {catalogProducts.length ===
                                                0 ? (
                                                    <p className="text-[11px] text-text-muted">
                                                        Belum ada katalog produk
                                                        TikTok tersinkron.
                                                    </p>
                                                ) : (
                                                    catalogProducts.map((p) => (
                                                        <button
                                                            key={p.product_id}
                                                            type="button"
                                                            disabled={sending}
                                                            onClick={() =>
                                                                void handleSendMessage(
                                                                    {
                                                                        type: "PRODUCT_CARD",
                                                                        product_id:
                                                                            p.product_id,
                                                                    },
                                                                )
                                                            }
                                                            className="flex items-center justify-between gap-2 rounded-lg border border-border-subtle bg-surface px-2.5 py-1.5 text-left text-xs hover:border-navy/40"
                                                        >
                                                            <span className="truncate font-medium text-text-primary">
                                                                {p.title}
                                                            </span>
                                                            <span className="shrink-0 font-mono text-[10.5px] text-text-muted">
                                                                {p.sku ||
                                                                    `#${p.product_id}`}
                                                            </span>
                                                        </button>
                                                    ))
                                                )}
                                            </div>
                                        ) : (
                                            <div className="flex max-h-36 flex-col gap-1.5 overflow-y-auto">
                                                {selectableOrders.length ===
                                                0 ? (
                                                    <p className="text-[11px] text-text-muted">
                                                        Belum ada pesanan TikTok
                                                        di CRM.
                                                    </p>
                                                ) : (
                                                    selectableOrders.map(
                                                        (o) => (
                                                            <div
                                                                key={o.id}
                                                                className="flex items-center justify-between gap-2 rounded-lg border border-border-subtle bg-surface px-2.5 py-1.5 text-xs"
                                                            >
                                                                <div className="min-w-0">
                                                                    <p className="truncate font-mono text-[11px] font-semibold text-navy">
                                                                        #
                                                                        {
                                                                            o.order_number
                                                                        }{" "}
                                                                        ·{" "}
                                                                        {
                                                                            o.status_label
                                                                        }
                                                                    </p>
                                                                    <p className="truncate text-[10.5px] text-text-muted">
                                                                        {
                                                                            o.items_summary
                                                                        }
                                                                    </p>
                                                                </div>
                                                                <div className="flex shrink-0 gap-1">
                                                                    <button
                                                                        type="button"
                                                                        disabled={
                                                                            sending
                                                                        }
                                                                        onClick={() =>
                                                                            void handleSendMessage(
                                                                                {
                                                                                    type: "ORDER_CARD",
                                                                                    order_id:
                                                                                        o.external_order_id,
                                                                                },
                                                                            )
                                                                        }
                                                                        className="rounded-md bg-navy px-2 py-1 text-[10.5px] font-medium text-white hover:bg-navy-hover"
                                                                    >
                                                                        Order
                                                                    </button>
                                                                    {o.airwaybill_number && (
                                                                        <button
                                                                            type="button"
                                                                            disabled={
                                                                                sending
                                                                            }
                                                                            onClick={() =>
                                                                                void handleSendMessage(
                                                                                    {
                                                                                        type: "LOGISTICS_CARD",
                                                                                        order_id:
                                                                                            o.external_order_id,
                                                                                        tracking_number:
                                                                                            o.airwaybill_number,
                                                                                    },
                                                                                )
                                                                            }
                                                                            className="rounded-md border border-border-subtle bg-surface px-2 py-1 text-[10.5px] font-medium text-navy hover:bg-indigo-50"
                                                                        >
                                                                            Resi
                                                                        </button>
                                                                    )}
                                                                </div>
                                                            </div>
                                                        ),
                                                    )
                                                )}
                                            </div>
                                        )}
                                    </div>
                                )}

                                {/* Baris Balas Cepat */}
                                {showQuickReplies && (
                                    <div className="flex shrink-0 flex-wrap gap-1.5 border-t border-border-subtle bg-surface-muted/50 px-3.5 py-2">
                                        {QUICK_REPLIES.map((qr) => (
                                            <button
                                                key={qr.label}
                                                type="button"
                                                onClick={() => {
                                                    setDraft(qr.text);
                                                    setShowQuickReplies(false);
                                                }}
                                                className="rounded-md border border-border-subtle bg-surface px-2.5 py-1 text-[11px] font-medium text-text-primary hover:border-navy/40 hover:text-navy"
                                            >
                                                {qr.label}
                                            </button>
                                        ))}
                                    </div>
                                )}

                                {/* Composer */}
                                {active.can_send_message === false ? (
                                    <div className="shrink-0 border-t border-border-subtle bg-amber-50/70 px-4 py-3 text-xs text-amber-900">
                                        Jendela balasan TikTok Shop untuk
                                        percakapan ini sudah berakhir (lebih
                                        dari 30 hari sejak chat terakhir dan 60
                                        hari sejak pesanan terakhir).
                                    </div>
                                ) : (
                                    <div className="shrink-0 border-t border-border-subtle bg-surface p-2.5 sm:p-3">
                                        <div className="mb-2 flex flex-wrap items-center gap-1.5">
                                            <input
                                                ref={fileInputRef}
                                                type="file"
                                                accept="image/jpeg,image/png,image/webp,image/gif"
                                                className="hidden"
                                                onChange={handleUploadImage}
                                            />
                                            <button
                                                type="button"
                                                disabled={uploadingImage}
                                                onClick={() =>
                                                    fileInputRef.current?.click()
                                                }
                                                className="inline-flex h-7 items-center gap-1 rounded-md border border-border-subtle bg-surface px-2 text-[11px] font-medium text-text-secondary hover:bg-surface-muted hover:text-text-primary"
                                            >
                                                {uploadingImage ? (
                                                    <Loader2 className="h-3 w-3 animate-spin" />
                                                ) : (
                                                    <ImagePlus className="h-3.5 w-3.5" />
                                                )}
                                                Foto
                                            </button>
                                            <button
                                                type="button"
                                                onClick={() =>
                                                    setCardPicker(
                                                        cardPicker === "product"
                                                            ? "none"
                                                            : "product",
                                                    )
                                                }
                                                className={`inline-flex h-7 items-center gap-1 rounded-md border px-2 text-[11px] font-medium ${
                                                    cardPicker === "product"
                                                        ? "border-navy bg-navy text-white"
                                                        : "border-border-subtle bg-surface text-text-secondary hover:bg-surface-muted hover:text-text-primary"
                                                }`}
                                            >
                                                <ShoppingBag className="h-3.5 w-3.5" />
                                                Produk
                                            </button>
                                            <button
                                                type="button"
                                                onClick={() =>
                                                    setCardPicker(
                                                        cardPicker === "order"
                                                            ? "none"
                                                            : "order",
                                                    )
                                                }
                                                className={`inline-flex h-7 items-center gap-1 rounded-md border px-2 text-[11px] font-medium ${
                                                    cardPicker === "order"
                                                        ? "border-navy bg-navy text-white"
                                                        : "border-border-subtle bg-surface text-text-secondary hover:bg-surface-muted hover:text-text-primary"
                                                }`}
                                            >
                                                <Package className="h-3.5 w-3.5" />
                                                Order / Resi
                                            </button>
                                            <button
                                                type="button"
                                                onClick={() =>
                                                    setShowQuickReplies((v) => !v)
                                                }
                                                className={`inline-flex h-7 items-center gap-1 rounded-md border px-2 text-[11px] font-medium ${
                                                    showQuickReplies
                                                        ? "border-navy bg-navy text-white"
                                                        : "border-border-subtle bg-surface text-text-secondary hover:bg-surface-muted hover:text-text-primary"
                                                }`}
                                            >
                                                <Zap className="h-3.5 w-3.5" />
                                                Balas Cepat
                                            </button>
                                            <button
                                                type="button"
                                                disabled={draftingAi}
                                                onClick={() =>
                                                    void handleAiDraft()
                                                }
                                                className="ml-auto inline-flex h-7 items-center gap-1 rounded-md border border-indigo-200 bg-indigo-50/70 px-2.5 text-[11px] font-semibold text-navy hover:bg-indigo-100 disabled:opacity-60"
                                            >
                                                {draftingAi ? (
                                                    <Loader2 className="h-3 w-3 animate-spin" />
                                                ) : (
                                                    <Sparkles className="h-3.5 w-3.5" />
                                                )}
                                                {draftingAi
                                                    ? "Menyusun..."
                                                    : "Bantu Tulis AI"}
                                            </button>
                                        </div>

                                        <form
                                            onSubmit={handleSubmitText}
                                            className="flex items-end gap-2"
                                        >
                                            <textarea
                                                rows={2}
                                                value={draft}
                                                onChange={(e) =>
                                                    setDraft(e.target.value)
                                                }
                                                onKeyDown={(e) => {
                                                    if (
                                                        e.key === "Enter" &&
                                                        !e.shiftKey
                                                    ) {
                                                        e.preventDefault();
                                                        if (draft.trim()) {
                                                            void handleSendMessage(
                                                                {
                                                                    type: "TEXT",
                                                                    content:
                                                                        draft.trim(),
                                                                },
                                                            );
                                                        }
                                                    }
                                                }}
                                                placeholder={`Tulis balasan untuk ${active.buyer_name}... (Enter untuk kirim)`}
                                                className="min-h-[44px] flex-1 resize-none rounded-lg border border-border-subtle bg-surface px-3 py-2 text-[14px] text-text-primary outline-none focus:border-navy sm:text-[13px]"
                                            />
                                            <button
                                                type="submit"
                                                disabled={
                                                    sending || !draft.trim()
                                                }
                                                className="inline-flex h-11 shrink-0 items-center justify-center gap-1.5 rounded-lg bg-navy px-4 text-xs font-semibold text-white transition-colors hover:bg-navy-hover disabled:opacity-50 sm:h-10"
                                            >
                                                {sending ? (
                                                    <Loader2 className="h-4 w-4 animate-spin" />
                                                ) : (
                                                    <Send className="h-4 w-4" />
                                                )}
                                                <span className="hidden sm:inline">
                                                    Kirim
                                                </span>
                                            </button>
                                        </form>
                                    </div>
                                )}
                            </>
                        )}
                    </div>

                    {/* KOLOM 3 (Desktop): Panel Konteks Pesanan dan Lacak Paket */}
                    <div className="hidden min-h-0 flex-col bg-surface-muted/20 lg:col-span-3 lg:flex">
                        <div className="shrink-0 border-b border-border-subtle px-3.5 py-3 text-xs font-semibold text-text-primary">
                            Konteks Pembeli dan Pesanan
                        </div>
                        <div className="min-h-0 flex-1 overflow-y-auto p-3.5">
                            {!active ? (
                                <p className="text-xs text-text-muted">
                                    Pilih chat pembeli untuk melihat riwayat
                                    pesanan, status pengiriman, dan resi
                                    otomatis.
                                </p>
                            ) : (
                                renderOrderContextContent()
                            )}
                        </div>
                    </div>
                </div>
            )}

            {/* Drawer Info Pesanan (Mobile/Tablet) */}
            {mobileInfoOpen && active && (
                <div
                    className="fixed inset-0 z-50 flex justify-end bg-black/40 lg:hidden"
                    role="dialog"
                    aria-modal="true"
                    aria-label={`Pesanan ${active.buyer_name}`}
                    onClick={(e) => {
                        if (e.target === e.currentTarget) setMobileInfoOpen(false);
                    }}
                >
                    <div className="pt-safe pb-safe flex h-full w-full max-w-sm flex-col bg-surface shadow-xl">
                        <div className="flex items-center justify-between border-b border-border-subtle px-4 py-3">
                            <p className="text-sm font-semibold text-text-primary">
                                Pesanan {active.buyer_name}
                            </p>
                            <button
                                type="button"
                                aria-label="Tutup panel pesanan"
                                onClick={() => setMobileInfoOpen(false)}
                                className="inline-flex h-9 w-9 items-center justify-center rounded-lg border border-border-subtle text-text-secondary"
                            >
                                <X className="h-4 w-4" />
                            </button>
                        </div>
                        <div className="min-h-0 flex-1 overflow-y-auto p-4">
                            {renderOrderContextContent()}
                        </div>
                    </div>
                </div>
            )}

            {/* Lightbox Preview Foto */}
            {lightboxUrl && (
                <div
                    className="fixed inset-0 z-50 flex items-center justify-center bg-black/80 p-4"
                    role="dialog"
                    aria-modal="true"
                    aria-label="Pratinjau foto chat"
                    onClick={() => setLightboxUrl(null)}
                >
                    <button
                        type="button"
                        aria-label="Tutup pratinjau foto"
                        onClick={() => setLightboxUrl(null)}
                        className="absolute top-[max(1rem,env(safe-area-inset-top))] right-4 inline-flex h-10 w-10 items-center justify-center rounded-full bg-white/15 text-white hover:bg-white/25"
                    >
                        <X className="h-5 w-5" />
                    </button>
                    <img
                        src={lightboxUrl}
                        alt="Pratinjau foto chat"
                        className="max-h-[88dvh] max-w-[92vw] rounded-lg object-contain"
                        onClick={(e) => e.stopPropagation()}
                    />
                </div>
            )}
        </div>
    );
}
