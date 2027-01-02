import { Link, usePage } from "@inertiajs/react";
import {
    AlertTriangle,
    ArrowLeft,
    Bot,
    CheckCheck,
    ExternalLink,
    Gift,
    Image as ImageIcon,
    KeyRound,
    Loader2,
    MessageSquare,
    Package,
    Plus,
    RefreshCw,
    Search,
    Send,
    Sparkles,
    Target,
    X,
} from "lucide-react";
import { Fragment, useEffect, useMemo, useRef, useState } from "react";
import type { ReactNode } from "react";
import { requestAccess } from "@/components/activity-feed";
import type { SharedProps } from "@/types";

export type InboxConversationItem = {
    conversation_id: string;
    creator_open_id: string;
    creator_im_id?: string;
    creator_username: string;
    creator_nickname: string | null;
    creator_avatar_url: string | null;
    unread_count: number;
    last_message_preview: string;
    last_message_at: string | null;
    last_sender_role?: "SELLER" | "CREATOR" | "SYSTEM" | null;
    has_real_messages?: boolean;
    creator_replied?: boolean;
    message_count?: number;
    preview_hydrated?: boolean;
};

export type InboxMessageCard =
    | {
          kind: "product";
          product_id: string;
          title: string | null;
          sku: string | null;
      }
    | {
          kind: "target_collaboration";
          id: string | null;
          title: string | null;
      }
    | {
          kind: "free_sample";
          id: string | null;
          title: string | null;
      };

export type InboxChatMessageItem = {
    message_id: string;
    conversation_index?: string;
    sender_id?: string;
    sender_role: "SELLER" | "CREATOR" | "SYSTEM";
    sender_name: string;
    type: string;
    content: string;
    image_url?: string | null;
    image_width?: number | null;
    image_height?: number | null;
    card?: InboxMessageCard | null;
    sent_at: string | null;
};

export type InboxProductOption = {
    product_id: string;
    title: string;
    sku: string | null;
};

export type InboxTargetOption = {
    id: string;
    name: string;
    status: string;
};

function initialsOf(name: string): string {
    const clean = name.replace(/^@+/, "").trim();
    if (!clean) return "KR";
    const parts = clean.split(/[\s._-]+/).filter(Boolean);
    if (parts.length >= 2) {
        return (parts[0][0] + parts[1][0]).toUpperCase();
    }
    return clean.slice(0, 2).toUpperCase();
}

function CreatorAvatar({
    url,
    username,
    size = "md",
}: {
    url: string | null;
    username: string;
    size?: "sm" | "md";
}) {
    const [broken, setBroken] = useState(false);
    const dim = size === "sm" ? "h-9 w-9 text-[11px]" : "h-10 w-10 text-xs";

    if (url && !broken) {
        return (
            <img
                src={url}
                alt={username}
                loading="lazy"
                onError={() => setBroken(true)}
                className={`${dim} shrink-0 rounded-full border border-border-subtle object-cover bg-surface-muted`}
            />
        );
    }

    return (
        <span
            className={`${dim} inline-flex shrink-0 items-center justify-center rounded-full border border-navy/15 bg-navy/[0.08] font-semibold text-navy`}
        >
            {initialsOf(username)}
        </span>
    );
}

function wibDateKey(iso: string | null): string {
    if (!iso) return "";
    const d = new Date(iso);
    if (Number.isNaN(d.getTime())) return "";
    return new Intl.DateTimeFormat("en-CA", {
        timeZone: "Asia/Jakarta",
        year: "numeric",
        month: "2-digit",
        day: "2-digit",
    }).format(d);
}

function formatDateBadge(iso: string | null): string {
    if (!iso) return "";
    const d = new Date(iso);
    if (Number.isNaN(d.getTime())) return "";
    const todayKey = wibDateKey(new Date().toISOString());
    const yestKey = wibDateKey(new Date(Date.now() - 86400000).toISOString());
    const key = wibDateKey(iso);
    if (key === todayKey) return "Hari Ini";
    if (key === yestKey) return "Kemarin";
    return new Intl.DateTimeFormat("id-ID", {
        timeZone: "Asia/Jakarta",
        day: "numeric",
        month: "short",
        year: "numeric",
    }).format(d);
}

function formatShortTime(iso: string | null): string {
    if (!iso) return "";
    const d = new Date(iso);
    if (Number.isNaN(d.getTime())) return "";
    return new Intl.DateTimeFormat("id-ID", {
        timeZone: "Asia/Jakarta",
        hour: "2-digit",
        minute: "2-digit",
    }).format(d);
}

function formatListTime(iso: string | null): string {
    if (!iso) return "";
    const d = new Date(iso);
    if (Number.isNaN(d.getTime())) return "";
    const todayKey = wibDateKey(new Date().toISOString());
    const yestKey = wibDateKey(new Date(Date.now() - 86400000).toISOString());
    const key = wibDateKey(iso);
    if (key === todayKey) return formatShortTime(iso);
    if (key === yestKey) return "Kemarin";
    return new Intl.DateTimeFormat("id-ID", {
        timeZone: "Asia/Jakarta",
        day: "numeric",
        month: "short",
    }).format(d);
}

function renderTextWithLinks(text: string, dark: boolean): ReactNode[] {
    const out: ReactNode[] = [];
    const regex = /(https?:\/\/[^\s<>"'`]+)/gi;
    let last = 0;
    let match: RegExpExecArray | null;
    let key = 0;

    while ((match = regex.exec(text)) !== null) {
        if (match.index > last) {
            out.push(text.slice(last, match.index));
        }
        const rawUrl = match[1];
        const clean = rawUrl.replace(/[.,);!?]+$/, "");
        const tail = rawUrl.slice(clean.length);
        out.push(
            <a
                key={`u-${key++}`}
                href={clean}
                target="_blank"
                rel="noopener noreferrer"
                className={`break-all underline underline-offset-2 ${
                    dark
                        ? "text-white decoration-white/60 hover:decoration-white"
                        : "text-navy decoration-navy/40 hover:decoration-navy"
                }`}
            >
                {clean}
            </a>,
        );
        if (tail) out.push(tail);
        last = match.index + rawUrl.length;
    }

    if (last < text.length) {
        out.push(text.slice(last));
    }

    return out;
}

export function TikTokCreatorInbox({
    conversations,
    totalCount,
    hydratedCount,
    hydratingPreviews,
    inboxFilter,
    onChangeFilter,
    inboxLoading,
    inboxError,
    selectedConvId,
    mobileChatOpen,
    onSelectConversation,
    onBackToList,
    onRefreshConversations,
    onHydrateMorePreviews,
    onHydrateIds,
    newChatCreator,
    onChangeNewChatCreator,
    startingChat,
    onStartChat,
    messages,
    messagesLoading,
    loadingOlderMessages,
    messagesHasMore,
    onLoadOlderMessages,
    onRefreshMessages,
    markingRead,
    onMarkRead,
    composerText,
    onChangeComposerText,
    sendingMsg,
    onSendMessage,
    inboxCardMode,
    onChangeInboxCardMode,
    inboxSelectedProductId,
    onChangeProductId,
    inboxSelectedTargetId,
    onChangeTargetId,
    productList,
    targetItems,
    onEnsureTargetsLoaded,
    onSendRichCard,
    draftingAiReply,
    onDraftAiReply,
}: {
    conversations: InboxConversationItem[];
    totalCount: number;
    hydratedCount: number;
    hydratingPreviews: boolean;
    inboxFilter: "ALL" | "UNREAD" | "UNREPLIED";
    onChangeFilter: (f: "ALL" | "UNREAD" | "UNREPLIED") => void;
    inboxLoading: boolean;
    inboxError: string | null;
    selectedConvId: string | null;
    mobileChatOpen: boolean;
    onSelectConversation: (conversationId: string) => void;
    onBackToList: () => void;
    onRefreshConversations: () => void;
    onHydrateMorePreviews: () => void;
    onHydrateIds: (ids: string[]) => void;
    newChatCreator: string;
    onChangeNewChatCreator: (v: string) => void;
    startingChat: boolean;
    onStartChat: (identifier: string) => void;
    messages: InboxChatMessageItem[];
    messagesLoading: boolean;
    loadingOlderMessages: boolean;
    messagesHasMore: boolean;
    onLoadOlderMessages: () => void;
    onRefreshMessages: (conversationId: string) => void;
    markingRead: boolean;
    onMarkRead: (conversationId: string) => void;
    composerText: string;
    onChangeComposerText: (v: string) => void;
    sendingMsg: boolean;
    onSendMessage: (e: React.FormEvent) => void;
    inboxCardMode: null | "product" | "target";
    onChangeInboxCardMode: (mode: null | "product" | "target") => void;
    inboxSelectedProductId: string;
    onChangeProductId: (id: string) => void;
    inboxSelectedTargetId: string;
    onChangeTargetId: (id: string) => void;
    productList: InboxProductOption[];
    targetItems: InboxTargetOption[];
    onEnsureTargetsLoaded: () => void;
    onSendRichCard: (cardType: "PRODUCT_CARD" | "TARGET_COLLABORATION_CARD") => void;
    draftingAiReply: boolean;
    onDraftAiReply: (goal: "reply" | "outreach") => void;
}) {
    const [searchQuery, setSearchQuery] = useState("");
    const [onlyWithChat, setOnlyWithChat] = useState(false);
    const [showNewChatForm, setShowNewChatForm] = useState(false);
    const [zoomImageUrl, setZoomImageUrl] = useState<string | null>(null);
    const [aiMeta, setAiMeta] = useState<{
        auto_reply_enabled: boolean;
        auto_reply_mode: string;
        outreach_enabled: boolean;
        states: Record<
            string,
            {
                id: number;
                ai_status: string;
                draft_reply: string | null;
                draft_reason: string | null;
                escalation_reason: string | null;
            }
        >;
    } | null>(null);
    const messagesEndRef = useRef<HTMLDivElement | null>(null);
    const prevConvIdRef = useRef<string | null>(null);
    const prevMsgCountRef = useRef<number>(0);

    const { auth } = usePage<SharedProps>().props;
    const userRole = auth.user?.role;
    const canManageAutoChat =
        userRole === "administrator" ||
        userRole === "owner" ||
        Boolean(auth.user?.permissions?.includes("affiliate.auto_chat"));

    useEffect(() => {
        let alive = true;
        fetch("/affiliates/auto-chat/inbox-states", {
            credentials: "same-origin",
            headers: { Accept: "application/json" },
        })
            .then((r) => (r.ok ? r.json() : null))
            .then((d) => {
                if (alive && d?.ok) {
                    setAiMeta({
                        auto_reply_enabled: Boolean(d.auto_reply_enabled),
                        auto_reply_mode: String(d.auto_reply_mode ?? "semi_auto"),
                        outreach_enabled: Boolean(d.outreach_enabled),
                        states: d.states ?? {},
                    });
                }
            })
            .catch(() => {});
        return () => {
            alive = false;
        };
    }, []);

    const activeConversation = useMemo(
        () =>
            conversations.find((c) => c.conversation_id === selectedConvId) ??
            null,
        [conversations, selectedConvId],
    );

    const withChatCount = useMemo(
        () => conversations.filter((c) => Boolean(c.has_real_messages)).length,
        [conversations],
    );

    const filteredConversations = useMemo(() => {
        const kw = searchQuery.trim().toLowerCase();
        return conversations.filter((c) => {
            if (onlyWithChat && !c.has_real_messages) {
                return false;
            }
            if (!kw) return true;
            const hay =
                `${c.creator_username} ${c.creator_nickname ?? ""} ${c.last_message_preview ?? ""}`.toLowerCase();
            return hay.includes(kw);
        });
    }, [conversations, searchQuery, onlyWithChat]);

    // Saat pengguna mencari @username tertentu, langsung muat pratinjau hasil pencarian yang belum ter-cache.
    useEffect(() => {
        const kw = searchQuery.trim();
        if (kw.length < 2) return;
        const timer = window.setTimeout(() => {
            const missingIds = filteredConversations
                .filter((c) => !c.preview_hydrated)
                .slice(0, 12)
                .map((c) => c.conversation_id);
            if (missingIds.length > 0) {
                onHydrateIds(missingIds);
            }
        }, 450);
        return () => window.clearTimeout(timer);
    }, [searchQuery, filteredConversations, onHydrateIds]);

    // Auto-scroll ke pesan terbaru saat pindah percakapan atau saat pesan baru masuk (bukan saat muat pesan lama).
    useEffect(() => {
        const switchedConv = prevConvIdRef.current !== selectedConvId;
        const appendedNew =
            !switchedConv &&
            !loadingOlderMessages &&
            messages.length > prevMsgCountRef.current;
        if (switchedConv || appendedNew) {
            messagesEndRef.current?.scrollIntoView({
                behavior: switchedConv ? "auto" : "smooth",
                block: "end",
            });
        }
        prevConvIdRef.current = selectedConvId;
        prevMsgCountRef.current = messages.length;
    }, [selectedConvId, messages.length, loadingOlderMessages]);

    const realMessageCountInRoom = useMemo(
        () => messages.filter((m) => m.sender_role !== "SYSTEM").length,
        [messages],
    );

    const remainingUnhydrated = Math.max(0, totalCount - hydratedCount);

    const cleanProfileHandle = activeConversation
        ? activeConversation.creator_username.replace(/^@+/, "")
        : "";

    const activeAiState = selectedConvId
        ? (aiMeta?.states?.[selectedConvId] ?? null)
        : null;

    return (
        <div className="space-y-3">
            {/* Strip Kontrol Auto-Chat dan AI Inbox (Owner/Admin langsung masuk, Karyawan Minta Akses dulu) */}
            <div className="flex flex-wrap items-center justify-between gap-2 rounded-[10px] border border-border-subtle bg-surface px-3.5 py-2.5">
                <div className="flex min-w-0 flex-wrap items-center gap-2 text-xs">
                    <Bot className="h-4 w-4 shrink-0 text-navy" />
                    <span className="font-semibold text-text-primary">
                        Auto-Chat dan AI Inbox
                    </span>
                    {aiMeta && (
                        <>
                            <span
                                className={`inline-flex items-center rounded-md border px-2 py-0.5 text-[11px] font-medium ${
                                    aiMeta.outreach_enabled
                                        ? "border-emerald-200 bg-emerald-50 text-[#15803D]"
                                        : "border-border-subtle bg-surface-muted text-text-muted"
                                }`}
                            >
                                Outreach:{" "}
                                {aiMeta.outreach_enabled ? "Aktif" : "Nonaktif"}
                            </span>
                            <span
                                className={`inline-flex items-center rounded-md border px-2 py-0.5 text-[11px] font-medium ${
                                    aiMeta.auto_reply_enabled
                                        ? "border-navy/20 bg-navy/[0.08] text-navy"
                                        : "border-border-subtle bg-surface-muted text-text-muted"
                                }`}
                            >
                                Auto-Reply:{" "}
                                {!aiMeta.auto_reply_enabled
                                    ? "Nonaktif"
                                    : aiMeta.auto_reply_mode === "full_auto"
                                      ? "Otomatis"
                                      : "Semi-Auto"}
                            </span>
                        </>
                    )}
                </div>

                <div className="flex items-center gap-1.5">
                    {canManageAutoChat ? (
                        <Link
                            href="/affiliates/auto-chat"
                            className="inline-flex h-8 items-center gap-1.5 rounded-lg bg-navy px-3 text-xs font-semibold text-white transition-colors hover:bg-navy-hover"
                        >
                            <Sparkles className="h-3.5 w-3.5" />
                            Atur Auto-Chat dan AI
                        </Link>
                    ) : (
                        <button
                            type="button"
                            onClick={() => requestAccess("affiliate.auto_chat")}
                            className="inline-flex h-8 items-center gap-1.5 rounded-lg border border-navy bg-surface px-3 text-xs font-semibold text-navy transition-colors hover:bg-surface-muted"
                        >
                            <KeyRound className="h-3.5 w-3.5" />
                            Minta Akses Auto-Chat
                        </button>
                    )}
                </div>
            </div>

            {inboxError && (
                <div className="rounded-lg border border-amber-200 bg-[#FFFBEB] px-4 py-2.5 text-xs text-[#B42318]">
                    {inboxError}
                </div>
            )}

            {/* Container Utama Inbox: tinggi terukur dan scroll independen di desktop maupun mobile */}
            <div className="grid h-[min(76dvh,660px)] min-h-[240px] grid-cols-1 overflow-hidden rounded-[10px] border border-border-subtle bg-surface lg:h-[min(74dvh,680px)] lg:min-h-[540px] lg:grid-cols-12">
                {/* KOLOM KIRI: DAFTAR PERCAKAPAN KREATOR */}
                <aside
                    className={`min-h-0 flex-col border-border-subtle bg-surface lg:col-span-4 lg:flex lg:border-r ${
                        mobileChatOpen ? "hidden" : "flex"
                    }`}
                >
                    {/* Header Pencarian, Filter & Mulai Chat Baru */}
                    <div className="shrink-0 space-y-2 border-b border-border-subtle bg-surface p-3">
                        <div className="flex items-center gap-1.5">
                            <div className="relative flex-1">
                                <Search className="pointer-events-none absolute top-1/2 left-2.5 h-3.5 w-3.5 -translate-y-1/2 text-text-muted" />
                                <input
                                    type="text"
                                    value={searchQuery}
                                    onChange={(e) =>
                                        setSearchQuery(e.target.value)
                                    }
                                    placeholder={`Cari ${totalCount > 0 ? totalCount : ""} kreator atau isi chat...`}
                                    className="h-9 w-full rounded-lg border border-border-subtle bg-surface-muted/50 pr-7 pl-8 text-[14px] text-text-primary outline-none transition-colors focus:border-navy focus:bg-surface sm:h-8 sm:text-[12.5px]"
                                />
                                {searchQuery && (
                                    <button
                                        type="button"
                                        onClick={() => setSearchQuery("")}
                                        aria-label="Hapus pencarian"
                                        className="absolute top-1/2 right-2 -translate-y-1/2 text-text-muted hover:text-text-primary"
                                    >
                                        <X className="h-3.5 w-3.5" />
                                    </button>
                                )}
                            </div>
                            <button
                                type="button"
                                onClick={() =>
                                    setShowNewChatForm((v) => !v)
                                }
                                title="Mulai chat baru dengan @username kreator"
                                className={`inline-flex h-9 shrink-0 items-center gap-1 rounded-lg border px-2.5 text-xs font-medium transition-colors sm:h-8 ${
                                    showNewChatForm
                                        ? "border-navy bg-navy text-white"
                                        : "border-border-subtle bg-surface text-navy hover:bg-surface-muted"
                                }`}
                            >
                                <Plus className="h-3.5 w-3.5" />
                                <span className="hidden sm:inline">Baru</span>
                            </button>
                            <button
                                type="button"
                                onClick={onRefreshConversations}
                                disabled={inboxLoading}
                                title="Muat ulang daftar percakapan dari TikTok"
                                className="inline-flex h-9 w-9 shrink-0 items-center justify-center rounded-lg border border-border-subtle bg-surface text-text-secondary transition-colors hover:bg-surface-muted hover:text-navy disabled:opacity-50 sm:h-8 sm:w-8"
                            >
                                <RefreshCw
                                    className={`h-3.5 w-3.5 ${inboxLoading ? "animate-spin text-navy" : ""}`}
                                />
                            </button>
                        </div>

                        {showNewChatForm && (
                            <form
                                onSubmit={(e) => {
                                    e.preventDefault();
                                    onStartChat(newChatCreator);
                                }}
                                className="flex items-center gap-1.5 rounded-lg border border-border-subtle bg-surface-muted/50 p-1.5"
                            >
                                <input
                                    type="text"
                                    value={newChatCreator}
                                    onChange={(e) =>
                                        onChangeNewChatCreator(e.target.value)
                                    }
                                    placeholder="Ketik @username kreator TikTok..."
                                    className="h-8 flex-1 rounded-md border border-border-subtle bg-surface px-2.5 text-[14px] text-text-primary outline-none focus:border-navy sm:text-[12.5px]"
                                />
                                <button
                                    type="submit"
                                    disabled={
                                        startingChat || !newChatCreator.trim()
                                    }
                                    className="inline-flex h-8 shrink-0 items-center gap-1 rounded-md bg-navy px-2.5 text-xs font-medium text-white hover:bg-navy-hover disabled:opacity-50"
                                >
                                    {startingChat ? (
                                        <Loader2 className="h-3.5 w-3.5 animate-spin" />
                                    ) : (
                                        <MessageSquare className="h-3.5 w-3.5" />
                                    )}
                                    Chat
                                </button>
                            </form>
                        )}

                        {/* Filter Pills */}
                        <div className="flex flex-wrap items-center gap-1.5">
                            {(
                                [
                                    ["ALL", "Semua"],
                                    ["UNREAD", "Belum Dibaca"],
                                    ["UNREPLIED", "Belum Dibalas"],
                                ] as const
                            ).map(([key, label]) => {
                                const active =
                                    inboxFilter === key && !onlyWithChat;
                                return (
                                    <button
                                        key={key}
                                        type="button"
                                        onClick={() => {
                                            setOnlyWithChat(false);
                                            onChangeFilter(key);
                                        }}
                                        className={`inline-flex h-7 items-center gap-1 rounded-md border px-2.5 text-[11.5px] font-medium transition-colors ${
                                            active
                                                ? "border-navy bg-navy text-white"
                                                : "border-border-subtle bg-surface text-text-secondary hover:bg-surface-muted hover:text-text-primary"
                                        }`}
                                    >
                                        <span>{label}</span>
                                        {key === "ALL" && totalCount > 0 && (
                                            <span
                                                className={`text-[10.5px] tabular-nums ${active ? "text-white/80" : "text-text-muted"}`}
                                            >
                                                {totalCount}
                                            </span>
                                        )}
                                    </button>
                                );
                            })}

                            <button
                                type="button"
                                onClick={() => {
                                    if (inboxFilter !== "ALL") {
                                        onChangeFilter("ALL");
                                    }
                                    setOnlyWithChat((v) => !v);
                                }}
                                className={`inline-flex h-7 items-center gap-1 rounded-md border px-2.5 text-[11.5px] font-medium transition-colors ${
                                    onlyWithChat
                                        ? "border-navy bg-navy text-white"
                                        : "border-border-subtle bg-surface text-text-secondary hover:bg-surface-muted hover:text-text-primary"
                                }`}
                            >
                                <span>Ada Isi Chat</span>
                                {withChatCount > 0 && (
                                    <span
                                        className={`text-[10.5px] tabular-nums ${onlyWithChat ? "text-white/80" : "text-navy"}`}
                                    >
                                        {withChatCount}
                                    </span>
                                )}
                            </button>
                        </div>

                        {/* Status sinkronisasi pratinjau pesan */}
                        {(hydratingPreviews || remainingUnhydrated > 0) &&
                            inboxFilter === "ALL" &&
                            conversations.length > 0 && (
                                <div className="flex items-center justify-between gap-2 rounded-md bg-surface-muted/70 px-2.5 py-1.5 text-[11px] text-text-muted">
                                    <span className="flex items-center gap-1.5 truncate tabular-nums">
                                        {hydratingPreviews && (
                                            <Loader2 className="h-3 w-3 shrink-0 animate-spin text-navy" />
                                        )}
                                        {hydratingPreviews
                                            ? `Membaca riwayat chat (${hydratedCount}/${totalCount})...`
                                            : `Riwayat terbaca: ${hydratedCount} dari ${totalCount} kreator`}
                                    </span>
                                    {!hydratingPreviews &&
                                        remainingUnhydrated > 0 && (
                                            <button
                                                type="button"
                                                onClick={onHydrateMorePreviews}
                                                className="shrink-0 font-semibold text-navy hover:underline"
                                            >
                                                Muat lainnya
                                            </button>
                                        )}
                                </div>
                            )}
                    </div>

                    {/* List Scrollable Kreator */}
                    <div className="min-h-0 flex-1 divide-y divide-border-subtle/70 overflow-y-auto overscroll-contain">
                        {inboxLoading ? (
                            <div className="flex flex-col items-center justify-center gap-2 py-14 text-xs text-text-muted">
                                <Loader2 className="h-5 w-5 animate-spin text-navy" />
                                <span>Memuat daftar Inbox Kreator...</span>
                            </div>
                        ) : filteredConversations.length === 0 ? (
                            <div className="px-5 py-12 text-center text-xs text-text-muted">
                                <MessageSquare className="mx-auto mb-2 h-6 w-6 text-text-muted/50" />
                                {onlyWithChat ? (
                                    <>
                                        <p className="font-medium text-text-primary">
                                            Belum ada percakapan berisi chat di
                                            batch yang terbaca
                                        </p>
                                        <p className="mt-1">
                                            Klik{" "}
                                            <button
                                                type="button"
                                                onClick={onHydrateMorePreviews}
                                                className="font-semibold text-navy underline"
                                            >
                                                Muat lainnya
                                            </button>{" "}
                                            untuk memindai riwayat chat lama
                                            atau pilih filter Semua.
                                        </p>
                                    </>
                                ) : searchQuery ? (
                                    <p>
                                        Tidak ada kreator cocok dengan "
                                        {searchQuery}".
                                    </p>
                                ) : (
                                    <p>
                                        Belum ada percakapan kreator pada filter
                                        ini. Klik tombol <strong>+ Baru</strong>{" "}
                                        untuk memulai chat.
                                    </p>
                                )}
                            </div>
                        ) : (
                            filteredConversations.map((conv) => {
                                const active =
                                    conv.conversation_id === selectedConvId;
                                const timeLabel = formatListTime(
                                    conv.last_message_at,
                                );
                                const preview = conv.last_message_preview
                                    ? conv.last_message_preview
                                    : conv.preview_hydrated
                                      ? "Belum ada chat (batas 5 pesan awal)"
                                      : "Ketuk untuk lihat riwayat chat";
                                const isCreatorLast =
                                    conv.last_sender_role === "CREATOR";

                                return (
                                    <button
                                        key={conv.conversation_id}
                                        type="button"
                                        onClick={() =>
                                            onSelectConversation(
                                                conv.conversation_id,
                                            )
                                        }
                                        className={`flex w-full items-center gap-3 px-3.5 py-3 text-left transition-colors ${
                                            active
                                                ? "border-l-[3px] border-l-navy bg-[#F4F6FA] pl-[11px]"
                                                : "hover:bg-surface-muted/60"
                                        }`}
                                    >
                                        <CreatorAvatar
                                            url={conv.creator_avatar_url}
                                            username={conv.creator_username}
                                            size="md"
                                        />
                                        <div className="min-w-0 flex-1">
                                            <div className="flex items-center justify-between gap-2">
                                                <p className="truncate text-[13px] font-semibold text-text-primary">
                                                    {conv.creator_username}
                                                </p>
                                                {timeLabel && (
                                                    <span className="shrink-0 text-[11px] text-text-muted tabular-nums">
                                                        {timeLabel}
                                                    </span>
                                                )}
                                            </div>
                                            <div className="mt-0.5 flex items-center justify-between gap-2">
                                                <p
                                                    className={`truncate text-[12px] ${
                                                        conv.has_real_messages
                                                            ? isCreatorLast
                                                                ? "font-medium text-text-primary"
                                                                : "text-text-secondary"
                                                            : "text-text-muted/80"
                                                    }`}
                                                >
                                                    {preview}
                                                </p>
                                                <div className="flex shrink-0 items-center gap-1">
                                                    {conv.has_real_messages &&
                                                        (conv.message_count ??
                                                            0) > 0 &&
                                                        conv.unread_count ===
                                                            0 && (
                                                            <span className="rounded bg-surface-muted px-1.5 py-0.5 text-[10px] font-medium text-text-muted tabular-nums">
                                                                {
                                                                    conv.message_count
                                                                }
                                                            </span>
                                                        )}
                                                    {conv.unread_count > 0 && (
                                                        <span className="inline-flex h-5 min-w-5 items-center justify-center rounded-full bg-accent px-1.5 text-[10px] font-bold text-white tabular-nums">
                                                            {conv.unread_count}
                                                        </span>
                                                    )}
                                                </div>
                                            </div>
                                        </div>
                                    </button>
                                );
                            })
                        )}
                    </div>
                </aside>

                {/* KOLOM KANAN: RUANG PERCAKAPAN AKTIF */}
                <section
                    className={`min-h-0 flex-col bg-[#F4F6FA] lg:col-span-8 lg:flex ${
                        mobileChatOpen ? "flex" : "hidden"
                    }`}
                >
                    {activeConversation ? (
                        <>
                            {/* Header Ruang Chat */}
                            <header className="flex shrink-0 items-center justify-between gap-2 border-b border-border-subtle bg-surface px-3 py-2.5 sm:px-4">
                                <div className="flex min-w-0 items-center gap-2.5">
                                    <button
                                        type="button"
                                        onClick={onBackToList}
                                        aria-label="Kembali ke daftar kreator"
                                        className="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-lg border border-border-subtle bg-surface text-text-primary hover:bg-surface-muted lg:hidden"
                                    >
                                        <ArrowLeft className="h-4 w-4" />
                                    </button>
                                    <CreatorAvatar
                                        url={
                                            activeConversation.creator_avatar_url
                                        }
                                        username={
                                            activeConversation.creator_username
                                        }
                                        size="sm"
                                    />
                                    <div className="min-w-0">
                                        <div className="flex items-center gap-1.5">
                                            <p className="truncate text-[13.5px] font-semibold text-text-primary">
                                                {
                                                    activeConversation.creator_username
                                                }
                                            </p>
                                            {cleanProfileHandle && (
                                                <a
                                                    href={`https://www.tiktok.com/@${encodeURIComponent(cleanProfileHandle)}`}
                                                    target="_blank"
                                                    rel="noopener noreferrer"
                                                    title="Buka profil TikTok kreator"
                                                    className="inline-flex shrink-0 items-center text-text-muted hover:text-navy"
                                                >
                                                    <ExternalLink className="h-3.5 w-3.5" />
                                                </a>
                                            )}
                                        </div>
                                        <p className="truncate text-[11px] text-text-muted tabular-nums">
                                            TikTok Affiliate Chat
                                            {realMessageCountInRoom > 0
                                                ? ` · ${realMessageCountInRoom} pesan`
                                                : ""}
                                        </p>
                                    </div>
                                </div>

                                <div className="flex shrink-0 items-center gap-1.5">
                                    <button
                                        type="button"
                                        disabled={markingRead}
                                        onClick={() =>
                                            onMarkRead(
                                                activeConversation.conversation_id,
                                            )
                                        }
                                        title="Tandai percakapan sudah dibaca"
                                        className="inline-flex h-9 items-center gap-1.5 rounded-lg border border-border-subtle bg-surface px-2.5 text-[11.5px] font-medium text-text-primary transition-colors hover:bg-surface-muted disabled:opacity-50 sm:h-8"
                                    >
                                        <CheckCheck className="h-3.5 w-3.5 text-navy" />
                                        <span className="hidden sm:inline">
                                            Tandai Dibaca
                                        </span>
                                    </button>
                                    <button
                                        type="button"
                                        disabled={messagesLoading}
                                        onClick={() =>
                                            onRefreshMessages(
                                                activeConversation.conversation_id,
                                            )
                                        }
                                        title="Segarkan riwayat pesan"
                                        className="inline-flex h-9 items-center gap-1.5 rounded-lg border border-border-subtle bg-surface px-2.5 text-[11.5px] font-medium text-text-primary transition-colors hover:bg-surface-muted disabled:opacity-50 sm:h-8"
                                    >
                                        <RefreshCw
                                            className={`h-3.5 w-3.5 ${messagesLoading ? "animate-spin text-navy" : ""}`}
                                        />
                                        <span className="hidden sm:inline">
                                            Segarkan
                                        </span>
                                    </button>
                                </div>
                            </header>

                            {/* Area Pesan Scrollable */}
                            <div className="min-h-0 flex-1 space-y-3 overflow-y-auto overscroll-contain px-3.5 py-4 sm:px-5">
                                {messagesHasMore && !messagesLoading && (
                                    <div className="flex justify-center">
                                        <button
                                            type="button"
                                            disabled={loadingOlderMessages}
                                            onClick={onLoadOlderMessages}
                                            className="inline-flex h-8 items-center gap-1.5 rounded-md border border-border-subtle bg-surface px-3 text-[11.5px] font-medium text-navy hover:bg-surface-muted disabled:opacity-50"
                                        >
                                            {loadingOlderMessages && (
                                                <Loader2 className="h-3 w-3 animate-spin" />
                                            )}
                                            Muat pesan lebih lama
                                        </button>
                                    </div>
                                )}

                                {messagesLoading ? (
                                    <div className="flex h-full min-h-[240px] flex-col items-center justify-center gap-2 text-xs text-text-muted">
                                        <Loader2 className="h-5 w-5 animate-spin text-navy" />
                                        <span>Memuat riwayat pesan...</span>
                                    </div>
                                ) : messages.length === 0 ? (
                                    <div className="flex h-full min-h-[240px] flex-col items-center justify-center text-center text-xs text-text-muted">
                                        <MessageSquare className="mb-2 h-7 w-7 text-text-muted/40" />
                                        <p className="font-medium text-text-primary">
                                            Belum ada pesan di ruang chat ini
                                        </p>
                                        <p className="mt-0.5 max-w-xs text-[11.5px]">
                                            Kirim sapaan pertama, kartu produk,
                                            atau klik{" "}
                                            <strong>Bantu Tulis AI</strong> di
                                            bawah.
                                        </p>
                                    </div>
                                ) : (
                                    messages.map((m, idx) => {
                                        const curDate = wibDateKey(m.sent_at);
                                        const prevDate =
                                            idx > 0
                                                ? wibDateKey(
                                                      messages[idx - 1].sent_at,
                                                  )
                                                : "";
                                        const showDateDivider =
                                            curDate !== "" &&
                                            curDate !== prevDate;

                                        const dateNode = showDateDivider ? (
                                            <div className="my-2 flex justify-center">
                                                <span className="rounded-md border border-border-subtle bg-surface px-2.5 py-0.5 text-[11px] font-medium text-text-muted">
                                                    {formatDateBadge(m.sent_at)}
                                                </span>
                                            </div>
                                        ) : null;

                                        if (m.sender_role === "SYSTEM") {
                                            return (
                                                <Fragment key={m.message_id}>
                                                    {dateNode}
                                                    <div className="flex justify-center">
                                                        <div className="max-w-[90%] rounded-lg border border-border-subtle bg-surface px-3 py-1.5 text-center text-[11.5px] text-text-muted">
                                                            <span>
                                                                {m.content}
                                                            </span>
                                                            {m.sent_at && (
                                                                <span className="ml-2 text-[10.5px] opacity-75 tabular-nums">
                                                                    {formatShortTime(
                                                                        m.sent_at,
                                                                    )}{" "}
                                                                    WIB
                                                                </span>
                                                            )}
                                                        </div>
                                                    </div>
                                                </Fragment>
                                            );
                                        }

                                        const isSeller =
                                            m.sender_role === "SELLER";
                                        const timeStr = formatShortTime(
                                            m.sent_at,
                                        );

                                        return (
                                            <Fragment key={m.message_id}>
                                                {dateNode}
                                                <div
                                                    className={`flex ${isSeller ? "justify-end" : "justify-start"}`}
                                                >
                                                    <div
                                                        className={`max-w-[85%] rounded-[12px] px-3.5 py-2.5 text-[13px] sm:max-w-[76%] ${
                                                            isSeller
                                                                ? "rounded-br-[4px] bg-navy text-white"
                                                                : "rounded-bl-[4px] border border-border-subtle bg-surface text-text-primary"
                                                        }`}
                                                    >
                                                        {!isSeller && (
                                                            <p className="mb-1 text-[11px] font-semibold text-navy">
                                                                {activeConversation.creator_username}
                                                            </p>
                                                        )}

                                                        {/* Foto terlampir */}
                                                        {m.image_url ? (
                                                            <div className="space-y-1.5">
                                                                <button
                                                                    type="button"
                                                                    onClick={() =>
                                                                        setZoomImageUrl(
                                                                            m.image_url ??
                                                                                null,
                                                                        )
                                                                    }
                                                                    className="group relative block overflow-hidden rounded-lg border border-black/10"
                                                                >
                                                                    <img
                                                                        src={
                                                                            m.image_url
                                                                        }
                                                                        alt="Lampiran foto chat"
                                                                        loading="lazy"
                                                                        className="max-h-60 w-auto max-w-full rounded-lg object-cover transition-opacity group-hover:opacity-95"
                                                                    />
                                                                    <span className="absolute right-2 bottom-2 inline-flex items-center gap-1 rounded bg-black/60 px-2 py-0.5 text-[10px] font-medium text-white">
                                                                        <ImageIcon className="h-3 w-3" />
                                                                        Perbesar
                                                                    </span>
                                                                </button>
                                                            </div>
                                                        ) : m.card ? (
                                                            /* Kartu Produk / Target Collaboration / Sampel */
                                                            <div
                                                                className={`flex items-start gap-2.5 rounded-lg border p-2.5 ${
                                                                    isSeller
                                                                        ? "border-white/20 bg-white/10"
                                                                        : "border-border-subtle bg-surface-muted/60"
                                                                }`}
                                                            >
                                                                <span
                                                                    className={`mt-0.5 inline-flex h-8 w-8 shrink-0 items-center justify-center rounded-md ${
                                                                        isSeller
                                                                            ? "bg-white/15 text-white"
                                                                            : "bg-navy/10 text-navy"
                                                                    }`}
                                                                >
                                                                    {m.card
                                                                        .kind ===
                                                                    "product" ? (
                                                                        <Package className="h-4 w-4" />
                                                                    ) : m.card
                                                                          .kind ===
                                                                      "target_collaboration" ? (
                                                                        <Target className="h-4 w-4" />
                                                                    ) : (
                                                                        <Gift className="h-4 w-4" />
                                                                    )}
                                                                </span>
                                                                <div className="min-w-0 flex-1">
                                                                    <p
                                                                        className={`text-[11px] font-semibold ${
                                                                            isSeller
                                                                                ? "text-white/80"
                                                                                : "text-text-muted"
                                                                        }`}
                                                                    >
                                                                        {m.card
                                                                            .kind ===
                                                                        "product"
                                                                            ? "Kartu Produk JUNSO"
                                                                            : m
                                                                                    .card
                                                                                    .kind ===
                                                                                "target_collaboration"
                                                                              ? "Undangan Target Collaboration"
                                                                              : "Kartu Pengajuan Sampel"}
                                                                    </p>
                                                                    <p className="mt-0.5 text-[12.5px] font-semibold leading-snug">
                                                                        {m.card
                                                                            .kind ===
                                                                        "product"
                                                                            ? (m
                                                                                  .card
                                                                                  .title ??
                                                                              `Produk #${m.card.product_id}`)
                                                                            : (m
                                                                                  .card
                                                                                  .title ??
                                                                              (m
                                                                                  .card
                                                                                  .id
                                                                                  ? `ID #${m.card.id}`
                                                                                  : "Undangan Kolaborasi TikTok"))}
                                                                    </p>
                                                                    {m.card
                                                                        .kind ===
                                                                        "product" &&
                                                                        m.card
                                                                            .sku && (
                                                                            <p
                                                                                className={`mt-0.5 text-[11px] tabular-nums ${
                                                                                    isSeller
                                                                                        ? "text-white/70"
                                                                                        : "text-text-muted"
                                                                                }`}
                                                                            >
                                                                                SKU:{" "}
                                                                                {
                                                                                    m
                                                                                        .card
                                                                                        .sku
                                                                                }
                                                                            </p>
                                                                        )}
                                                                </div>
                                                            </div>
                                                        ) : (
                                                            <p className="whitespace-pre-wrap break-words leading-relaxed">
                                                                {renderTextWithLinks(
                                                                    m.content,
                                                                    isSeller,
                                                                )}
                                                            </p>
                                                        )}

                                                        <div
                                                            className={`mt-1.5 flex items-center justify-end gap-1.5 text-[10.5px] tabular-nums ${
                                                                isSeller
                                                                    ? "text-white/70"
                                                                    : "text-text-muted"
                                                            }`}
                                                        >
                                                            {isSeller && (
                                                                <span>
                                                                    JUNSO
                                                                </span>
                                                            )}
                                                            {timeStr && (
                                                                <span>
                                                                    {isSeller
                                                                        ? "· "
                                                                        : ""}
                                                                    {timeStr}{" "}
                                                                    WIB
                                                                </span>
                                                            )}
                                                        </div>
                                                    </div>
                                                </div>
                                            </Fragment>
                                        );
                                    })
                                )}
                                <div ref={messagesEndRef} />
                            </div>

                            {/* Composer Sticky di Bawah */}
                            <footer className="shrink-0 border-t border-border-subtle bg-surface">
                                {activeAiState?.ai_status === "needs_admin" &&
                                    activeAiState.escalation_reason && (
                                        <div className="flex items-start gap-2 border-b border-amber-200 bg-[#FFFBEB] px-3 py-2 text-[11.5px] text-[#B42318]">
                                            <AlertTriangle className="mt-0.5 h-3.5 w-3.5 shrink-0" />
                                            <span>
                                                <strong>Perlu Admin:</strong>{" "}
                                                {
                                                    activeAiState.escalation_reason
                                                }
                                            </span>
                                        </div>
                                    )}

                                {activeAiState?.ai_status === "draft_ready" &&
                                    activeAiState.draft_reply && (
                                        <div className="flex flex-wrap items-center justify-between gap-2 border-b border-navy/15 bg-[#F4F6FA] px-3 py-2 text-[11.5px]">
                                            <div className="min-w-0 flex-1">
                                                <p className="font-semibold text-navy">
                                                    Saran Balasan AI Siap:
                                                </p>
                                                <p className="truncate text-text-secondary">
                                                    {activeAiState.draft_reply}
                                                </p>
                                            </div>
                                            <button
                                                type="button"
                                                onClick={() =>
                                                    onChangeComposerText(
                                                        activeAiState.draft_reply ??
                                                            "",
                                                    )
                                                }
                                                className="inline-flex h-7 shrink-0 items-center gap-1 rounded-md bg-navy px-2.5 text-[11px] font-semibold text-white hover:bg-navy-hover"
                                            >
                                                Pakai ke Kotak Ketik
                                            </button>
                                        </div>
                                    )}

                                {/* Baris Tombol Kartu & Bantu Tulis AI */}
                                <div className="flex flex-wrap items-center gap-1.5 border-b border-border-subtle/70 bg-surface-muted/35 px-3 py-2">
                                    <button
                                        type="button"
                                        onClick={() => {
                                            const next =
                                                inboxCardMode === "product"
                                                    ? null
                                                    : "product";
                                            onChangeInboxCardMode(next);
                                            if (
                                                next === "product" &&
                                                !inboxSelectedProductId &&
                                                productList.length > 0
                                            ) {
                                                onChangeProductId(
                                                    productList[0].product_id,
                                                );
                                            }
                                        }}
                                        className={`inline-flex h-8 items-center gap-1 rounded-md border px-2.5 text-[11.5px] font-medium transition-colors sm:h-7 ${
                                            inboxCardMode === "product"
                                                ? "border-navy bg-navy text-white"
                                                : "border-border-subtle bg-surface text-text-secondary hover:text-text-primary"
                                        }`}
                                    >
                                        <Package className="h-3.5 w-3.5" />
                                        Kirim Produk
                                    </button>
                                    <button
                                        type="button"
                                        onClick={() => {
                                            const next =
                                                inboxCardMode === "target"
                                                    ? null
                                                    : "target";
                                            onChangeInboxCardMode(next);
                                            if (
                                                next === "target" &&
                                                targetItems.length === 0
                                            ) {
                                                onEnsureTargetsLoaded();
                                            }
                                        }}
                                        className={`inline-flex h-8 items-center gap-1 rounded-md border px-2.5 text-[11.5px] font-medium transition-colors sm:h-7 ${
                                            inboxCardMode === "target"
                                                ? "border-navy bg-navy text-white"
                                                : "border-border-subtle bg-surface text-text-secondary hover:text-text-primary"
                                        }`}
                                    >
                                        <Target className="h-3.5 w-3.5" />
                                        Kirim Target Collab
                                    </button>
                                    <button
                                        type="button"
                                        disabled={draftingAiReply}
                                        onClick={() =>
                                            onDraftAiReply(
                                                messages.some(
                                                    (m) =>
                                                        m.sender_role ===
                                                        "CREATOR",
                                                )
                                                    ? "reply"
                                                    : "outreach",
                                            )
                                        }
                                        className="inline-flex h-8 items-center gap-1 rounded-md border border-border-subtle bg-surface px-2.5 text-[11.5px] font-medium text-navy transition-colors hover:bg-surface-muted disabled:opacity-50 sm:h-7"
                                    >
                                        {draftingAiReply ? (
                                            <Loader2 className="h-3.5 w-3.5 animate-spin" />
                                        ) : (
                                            <Sparkles className="h-3.5 w-3.5" />
                                        )}
                                        Bantu Tulis AI
                                    </button>
                                </div>

                                {inboxCardMode === "product" && (
                                    <div className="flex flex-wrap items-center gap-2 border-b border-border-subtle/70 bg-surface-muted/45 px-3 py-2">
                                        <select
                                            value={inboxSelectedProductId}
                                            onChange={(e) =>
                                                onChangeProductId(
                                                    e.target.value,
                                                )
                                            }
                                            className="h-9 min-w-[200px] flex-1 rounded-lg border border-border-subtle bg-surface px-2.5 text-[14px] outline-none focus:border-navy sm:h-8 sm:text-[13px]"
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
                                                    {p.sku ? ` (${p.sku})` : ""}
                                                </option>
                                            ))}
                                        </select>
                                        <button
                                            type="button"
                                            disabled={
                                                sendingMsg ||
                                                !inboxSelectedProductId
                                            }
                                            onClick={() =>
                                                onSendRichCard("PRODUCT_CARD")
                                            }
                                            className="inline-flex h-9 items-center gap-1 rounded-lg bg-navy px-3 text-xs font-semibold text-white hover:bg-navy-hover disabled:opacity-50 sm:h-8"
                                        >
                                            <Send className="h-3 w-3" />
                                            Kirim Kartu
                                        </button>
                                    </div>
                                )}

                                {inboxCardMode === "target" && (
                                    <div className="flex flex-wrap items-center gap-2 border-b border-border-subtle/70 bg-surface-muted/45 px-3 py-2">
                                        <select
                                            value={inboxSelectedTargetId}
                                            onChange={(e) =>
                                                onChangeTargetId(e.target.value)
                                            }
                                            className="h-9 min-w-[200px] flex-1 rounded-lg border border-border-subtle bg-surface px-2.5 text-[14px] outline-none focus:border-navy sm:h-8 sm:text-[13px]"
                                        >
                                            <option value="">
                                                -- Pilih kampanye Target
                                                Collaboration --
                                            </option>
                                            {targetItems.map((c) => (
                                                <option key={c.id} value={c.id}>
                                                    {c.name} ({c.status})
                                                </option>
                                            ))}
                                        </select>
                                        <button
                                            type="button"
                                            disabled={
                                                sendingMsg ||
                                                !inboxSelectedTargetId
                                            }
                                            onClick={() =>
                                                onSendRichCard(
                                                    "TARGET_COLLABORATION_CARD",
                                                )
                                            }
                                            className="inline-flex h-9 items-center gap-1 rounded-lg bg-navy px-3 text-xs font-semibold text-white hover:bg-navy-hover disabled:opacity-50 sm:h-8"
                                        >
                                            <Send className="h-3 w-3" />
                                            Kirim Undangan
                                        </button>
                                    </div>
                                )}

                                <form
                                    onSubmit={onSendMessage}
                                    className="flex items-end gap-2 p-2.5 sm:p-3"
                                >
                                    <textarea
                                        rows={1}
                                        value={composerText}
                                        onChange={(e) =>
                                            onChangeComposerText(e.target.value)
                                        }
                                        onKeyDown={(e) => {
                                            if (
                                                e.key === "Enter" &&
                                                !e.shiftKey &&
                                                !sendingMsg &&
                                                composerText.trim()
                                            ) {
                                                e.preventDefault();
                                                onSendMessage(e);
                                            }
                                        }}
                                        placeholder={`Tulis balasan untuk ${activeConversation.creator_username}...`}
                                        className="max-h-28 min-h-[42px] flex-1 resize-none rounded-lg border border-border-subtle bg-surface-muted/40 px-3 py-2.5 text-[14px] leading-snug text-text-primary outline-none transition-colors focus:border-navy focus:bg-surface sm:min-h-[38px] sm:py-2 sm:text-[13px]"
                                    />
                                    <button
                                        type="submit"
                                        disabled={
                                            sendingMsg || !composerText.trim()
                                        }
                                        className="inline-flex h-[42px] shrink-0 items-center gap-1.5 rounded-lg bg-navy px-4 text-xs font-semibold text-white transition-colors hover:bg-navy-hover disabled:opacity-50 sm:h-[38px]"
                                    >
                                        {sendingMsg ? (
                                            <Loader2 className="h-3.5 w-3.5 animate-spin" />
                                        ) : (
                                            <Send className="h-3.5 w-3.5" />
                                        )}
                                        <span>Kirim</span>
                                    </button>
                                </form>
                            </footer>
                        </>
                    ) : (
                        <div className="flex flex-1 flex-col items-center justify-center p-8 text-center">
                            <div className="flex h-12 w-12 items-center justify-center rounded-xl border border-border-subtle bg-surface text-navy">
                                <MessageSquare className="h-5 w-5" />
                            </div>
                            <p className="mt-3 text-[13.5px] font-semibold text-text-primary">
                                Pilih kreator di daftar kiri
                            </p>
                            <p className="mt-1 max-w-xs text-[12px] text-text-muted">
                                Cari berdasarkan @username, aktifkan filter{" "}
                                <strong>Ada Isi Chat</strong> untuk melihat chat
                                yang sudah pernah dikirim, atau klik{" "}
                                <strong>+ Baru</strong>.
                            </p>
                        </div>
                    )}
                </section>
            </div>

            {/* Lightbox Foto Chat */}
            {zoomImageUrl && (
                <div
                    role="dialog"
                    aria-modal="true"
                    aria-label="Pratinjau foto chat"
                    onClick={() => setZoomImageUrl(null)}
                    className="fixed inset-0 z-50 flex items-center justify-center bg-black/75 p-4"
                >
                    <div
                        className="relative max-h-[90dvh] max-w-3xl"
                        onClick={(e) => e.stopPropagation()}
                    >
                        <button
                            type="button"
                            onClick={() => setZoomImageUrl(null)}
                            aria-label="Tutup foto"
                            className="absolute top-2 right-2 inline-flex h-10 w-10 items-center justify-center rounded-full bg-white/95 text-text-primary shadow-md hover:bg-white sm:h-9 sm:w-9"
                        >
                            <X className="h-4 w-4" />
                        </button>
                        <img
                            src={zoomImageUrl}
                            alt="Lampiran foto penuh"
                            className="max-h-[85dvh] max-w-full rounded-lg bg-black object-contain"
                        />
                    </div>
                </div>
            )}
        </div>
    );
}
