import { Head, Link, router, usePage } from "@inertiajs/react";
import {
    ArrowLeft,
    CheckCircle2,
    ExternalLink,
    Globe,
    Headphones,
    Info,
    Mail,
    MessageSquare,
    Phone,
    Search,
    Send,
    Sparkles,
    UserCheck,
} from "lucide-react";
import { useEffect, useMemo, useRef, useState } from "react";
import { OmnichannelCsPanel } from "@/components/omnichannel-cs-tabs";
import { SidePanel } from "@/components/side-panel";
import { PageHeader, Tabs } from "@/components/ui";
import { formatDateTime, formatRupiah } from "@/lib/format";
import type { SharedProps } from "@/types";

type WebChatCustomer = {
    id: number;
    name: string;
    phone: string | null;
    email: string | null;
    rfm_segment: string | null;
    orders_count: number;
    membership_status: string | null;
};

type WebChatSessionRow = {
    id: number;
    session_token: string;
    visitor_name: string;
    raw_visitor_name: string | null;
    visitor_phone: string | null;
    visitor_email: string | null;
    mode: "bot" | "admin" | "closed" | string;
    needs_admin: boolean;
    handoff_reason: string | null;
    page_url: string | null;
    assigned_user_name: string | null;
    unread_for_admin: number;
    last_message_preview: string | null;
    last_message_at: string | null;
    created_at: string | null;
    customer: WebChatCustomer | null;
};

type RecommendedProduct = {
    sku: string;
    name: string;
    price: number;
    promo_price: number | null;
    in_stock: boolean;
    stock: number;
};

type WebChatMessageRow = {
    id: number;
    sender_type: "visitor" | "bot" | "admin" | "system" | string;
    sender_name: string;
    body: string;
    meta?: {
        products?: RecommendedProduct[];
        suggest_admin?: boolean;
        handoff?: boolean;
        engine?: string;
    };
    created_at: string | null;
};

type BuyerOrderSummary = {
    id: number;
    order_number: string;
    channel_code: string | null;
    channel_name: string;
    status_unified: string;
    status_label: string;
    airwaybill_number: string | null;
    items_count: number;
    ordered_at: string | null;
};

type WebChatPageProps = SharedProps & {
    filter: string;
    counts: {
        all: number;
        waiting_admin: number;
        admin_mode: number;
        bot_mode: number;
        closed: number;
    };
    sessions: WebChatSessionRow[];
    activeSession: WebChatSessionRow | null;
    messages: WebChatMessageRow[];
    buyerOrders?: BuyerOrderSummary[];
};

function modeBadge(s: WebChatSessionRow): { label: string; cls: string } {
    if (s.needs_admin) {
        return {
            label: "Butuh Admin",
            cls: "border-rose-200 bg-rose-50 text-rose-700",
        };
    }
    if (s.mode === "admin") {
        return {
            label: "Mode Admin",
            cls: "border-indigo-200 bg-indigo-50 text-navy",
        };
    }
    if (s.mode === "closed") {
        return {
            label: "Selesai",
            cls: "border-slate-200 bg-slate-100 text-slate-600",
        };
    }
    return {
        label: "Asisten JUNSO",
        cls: "border-border-subtle bg-surface-muted text-text-secondary",
    };
}

function waLink(phone: string | null): string | null {
    if (!phone) return null;
    const digits = phone.replace(/\D+/g, "");
    if (digits.length < 8) return null;
    const normalized = digits.startsWith("0")
        ? `62${digits.slice(1)}`
        : digits.startsWith("62")
          ? digits
          : `62${digits}`;
    return `https://wa.me/${normalized}`;
}

export default function WebChatIndex() {
    const props = usePage<WebChatPageProps>().props;
    const canOpenCustomerAndOrder = props.auth.user?.role !== "administrator";
    const [filter, setFilter] = useState(props.filter || "all");
    const [counts, setCounts] = useState(props.counts);
    const [sessions, setSessions] = useState<WebChatSessionRow[]>(
        props.sessions,
    );
    const [activeSession, setActiveSession] =
        useState<WebChatSessionRow | null>(props.activeSession);
    const [messages, setMessages] = useState<WebChatMessageRow[]>(
        props.messages,
    );
    const [buyerOrders, setBuyerOrders] = useState<BuyerOrderSummary[]>(
        props.buyerOrders ?? [],
    );
    const [search, setSearch] = useState("");
    const [draft, setDraft] = useState("");
    const [draftingAi, setDraftingAi] = useState(false);
    const [chatError, setChatError] = useState<string | null>(null);
    const [sending, setSending] = useState(false);
    const [busyAction, setBusyAction] = useState<string | null>(null);
    const [mobileShowChat, setMobileShowChat] = useState(
        Boolean(props.activeSession),
    );
    const [infoDrawerOpen, setInfoDrawerOpen] = useState(false);
    const [csChannel, setCsChannel] = useState<
        "website" | "tiktok" | "shopee" | "whatsapp"
    >(() => {
        if (typeof window !== "undefined") {
            const ch = new URLSearchParams(window.location.search).get(
                "channel",
            );
            if (ch === "tiktok" || ch === "shopee" || ch === "whatsapp") {
                return ch;
            }
        }
        return "website";
    });
    const initialTikTokConv = useMemo(() => {
        if (typeof window === "undefined") return null;
        return new URLSearchParams(window.location.search).get("conversation");
    }, []);
    const initialTikTokBuyer = useMemo(() => {
        if (typeof window === "undefined") return null;
        return new URLSearchParams(window.location.search).get("buyer");
    }, []);
    const bottomRef = useRef<HTMLDivElement | null>(null);

    useEffect(() => {
        setFilter(props.filter || "all");
        setCounts(props.counts);
        setSessions(props.sessions);
        setActiveSession(props.activeSession);
        setMessages(props.messages);
        setBuyerOrders(props.buyerOrders ?? []);
    }, [
        props.filter,
        props.counts,
        props.sessions,
        props.activeSession,
        props.messages,
        props.buyerOrders,
    ]);

    useEffect(() => {
        if (typeof document === "undefined") return;
        const hideChrome =
            csChannel === "website" &&
            mobileShowChat &&
            activeSession !== null;
        if (hideChrome) {
            document.body.dataset.mobileChatOpen = "1";
        } else {
            delete document.body.dataset.mobileChatOpen;
        }
        return () => {
            delete document.body.dataset.mobileChatOpen;
        };
    }, [csChannel, mobileShowChat, activeSession]);

    const prevSessionIdRef = useRef<number | null>(null);
    useEffect(() => {
        const el = bottomRef.current;
        if (!el) return;
        const container = el.parentElement;
        const sessionChanged = prevSessionIdRef.current !== (activeSession?.id ?? null);
        prevSessionIdRef.current = activeSession?.id ?? null;
        if (!container) return;
        const nearBottom =
            container.scrollHeight - container.scrollTop - container.clientHeight < 140;
        if (sessionChanged || nearBottom) {
            container.scrollTo({
                top: container.scrollHeight,
                behavior: sessionChanged ? "auto" : "smooth",
            });
        }
    }, [messages.length, activeSession?.id]);

    // Auto-polling live tiap 8 detik hanya saat tab Chat Website aktif, dengan guard anti-tumpuk.
    useEffect(() => {
        if (csChannel !== "website") return;
        let cancelled = false;
        let inFlight = false;
        const poll = async () => {
            if (document.visibilityState !== "visible" || inFlight) return;
            inFlight = true;
            try {
                const params = new URLSearchParams({ filter });
                if (activeSession?.id) {
                    params.set("session", String(activeSession.id));
                }
                const res = await fetch(`/web-chat/live?${params.toString()}`, {
                    headers: { Accept: "application/json" },
                    credentials: "same-origin",
                });
                if (!res.ok || cancelled) return;
                const data = (await res.json()) as Partial<WebChatPageProps>;
                if (cancelled) return;
                if (data.counts) setCounts(data.counts);
                if (Array.isArray(data.sessions)) setSessions(data.sessions);
                if (data.activeSession !== undefined) {
                    setActiveSession(data.activeSession ?? null);
                }
                if (Array.isArray(data.messages)) setMessages(data.messages);
                if (Array.isArray(data.buyerOrders)) {
                    setBuyerOrders(data.buyerOrders);
                }
            } catch {
                // Abaikan error jaringan sesaat.
            } finally {
                inFlight = false;
            }
        };

        const timer = window.setInterval(poll, 8000);
        return () => {
            cancelled = true;
            window.clearInterval(timer);
        };
    }, [filter, activeSession?.id, csChannel]);

    const visibleSessions = useMemo(() => {
        const q = search.trim().toLowerCase();
        if (q === "") return sessions;
        return sessions.filter(
            (s) =>
                s.visitor_name.toLowerCase().includes(q) ||
                (s.visitor_phone ?? "").toLowerCase().includes(q) ||
                (s.visitor_email ?? "").toLowerCase().includes(q) ||
                (s.last_message_preview ?? "").toLowerCase().includes(q),
        );
    }, [sessions, search]);

    const selectSession = (sessionId: number, nextFilter = filter) => {
        setMobileShowChat(true);
        router.get(
            "/web-chat",
            { filter: nextFilter, session: sessionId },
            { preserveState: true, preserveScroll: true, replace: true },
        );
    };

    const changeFilter = (nextFilter: string) => {
        setFilter(nextFilter);
        router.get(
            "/web-chat",
            { filter: nextFilter },
            { preserveState: true, preserveScroll: true, replace: true },
        );
    };

    const handleSendReply = (e: React.FormEvent) => {
        e.preventDefault();
        if (!activeSession || !draft.trim() || sending) return;
        const body = draft.trim();
        setChatError(null);
        router.post(
            `/web-chat/${activeSession.id}/reply`,
            { body },
            {
                preserveScroll: true,
                onStart: () => setSending(true),
                onFinish: () => setSending(false),
                onSuccess: () => setDraft(""),
                onError: (errs) => {
                    const msg = Object.values(errs)[0];
                    setChatError(
                        typeof msg === "string"
                            ? msg
                            : "Gagal mengirim balasan. Coba lagi.",
                    );
                },
            },
        );
    };

    const handleDraftAi = async () => {
        if (!activeSession || draftingAi) return;
        setDraftingAi(true);
        setChatError(null);
        try {
            const xsrf = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);
            const res = await fetch(`/web-chat/${activeSession.id}/draft-ai`, {
                method: "POST",
                headers: {
                    Accept: "application/json",
                    "X-Requested-With": "XMLHttpRequest",
                    "X-XSRF-TOKEN": xsrf ? decodeURIComponent(xsrf[1]) : "",
                },
                credentials: "same-origin",
            });
            const data = (await res.json().catch(() => null)) as {
                ok?: boolean;
                draft?: string;
                reply?: string;
                message?: string;
            } | null;
            if (!res.ok || !data) {
                setChatError(
                    data?.message ||
                        (res.status === 419
                            ? "Sesi kedaluwarsa. Muat ulang halaman lalu coba lagi."
                            : `Gagal menyusun draf AI (HTTP ${res.status}).`),
                );
                return;
            }
            const nextDraft = data.draft || data.reply || "";
            if (nextDraft) {
                setDraft(nextDraft);
            } else {
                setChatError(data.message || "AI belum menghasilkan draf balasan.");
            }
        } catch {
            setChatError(
                "Tidak dapat terhubung ke server saat menyusun draf AI.",
            );
        } finally {
            setDraftingAi(false);
        }
    };

    const runAction = (action: "takeover" | "resume-bot" | "close") => {
        if (!activeSession || busyAction) return;
        router.post(
            `/web-chat/${activeSession.id}/${action}`,
            {},
            {
                preserveScroll: true,
                onStart: () => setBusyAction(action),
                onFinish: () => setBusyAction(null),
            },
        );
    };

    return (
        <>
            <Head title="Inbox CS Pembeli" />

            <div className="space-y-4 sm:space-y-5">
                <PageHeader title="Inbox CS Pembeli" />

                <Tabs
                    label="Kanal CS Pembeli"
                    value={csChannel}
                    onChange={setCsChannel}
                    tabs={[
                        {
                            key: "website",
                            label: "Chat Website junso.id",
                            count: counts.all,
                        },
                        { key: "tiktok", label: "CS TikTok Shop" },
                        { key: "shopee", label: "CS Shopee" },
                        { key: "whatsapp", label: "Follow-up WA" },
                    ]}
                />

                {csChannel !== "website" ? (
                    <OmnichannelCsPanel
                        channel={csChannel}
                        initialConversationId={initialTikTokConv}
                        initialBuyerQuery={initialTikTokBuyer}
                    />
                ) : (
                    <>
                {/* Filter bar */}
                <div className="flex flex-wrap items-center justify-between gap-2">
                    <div className="flex flex-wrap items-center gap-1.5">
                        {[
                            {
                                key: "all",
                                label: `Semua (${counts.all})`,
                            },
                            {
                                key: "admin",
                                label: `Butuh / Mode Admin (${counts.waiting_admin + counts.admin_mode})`,
                            },
                            {
                                key: "bot",
                                label: `Asisten JUNSO (${counts.bot_mode})`,
                            },
                            {
                                key: "closed",
                                label: `Selesai (${counts.closed})`,
                            },
                        ].map((tab) => (
                            <button
                                key={tab.key}
                                type="button"
                                onClick={() => changeFilter(tab.key)}
                                className={`inline-flex h-9 items-center rounded-lg border px-3 text-[12.5px] font-medium transition-colors duration-150 sm:h-8 ${
                                    filter === tab.key
                                        ? "border-navy bg-navy text-white"
                                        : "border-border-subtle bg-surface text-text-secondary hover:bg-surface-muted hover:text-text-primary"
                                }`}
                            >
                                {tab.label}
                            </button>
                        ))}
                    </div>

                    <div className="relative w-full sm:w-64">
                        <Search className="pointer-events-none absolute top-1/2 left-3 h-4 w-4 -translate-y-1/2 text-text-muted" />
                        <input
                            value={search}
                            onChange={(e) => setSearch(e.target.value)}
                            placeholder="Cari nama, nomor WA, pesan..."
                            className="h-10 w-full rounded-lg border border-border-subtle bg-surface pr-3 pl-9 text-[13.5px] text-text-primary outline-none transition-colors duration-150 focus:border-navy focus:ring-2 focus:ring-navy/10 sm:h-9 sm:text-[13px]"
                        />
                    </div>
                </div>

                {/* Layout 3 Kolom — di HP/Tablet berganti antara daftar dan ruang chat */}
                <div className="grid h-[calc(100dvh-14.5rem)] min-h-[220px] grid-cols-1 overflow-hidden rounded-[10px] border border-border-subtle bg-surface sm:h-[calc(100dvh-14rem)] sm:min-h-[300px] lg:min-h-[480px] lg:grid-cols-12">
                    {/* Kolom Kiri: Daftar Sesi */}
                    <div
                        className={`min-h-0 flex-col border-b border-border-subtle lg:col-span-4 lg:flex lg:border-r lg:border-b-0 xl:col-span-3 ${
                            mobileShowChat && activeSession ? "hidden" : "flex"
                        }`}
                    >
                        <div className="shrink-0 border-b border-border-subtle bg-surface-muted/50 px-3.5 py-2.5 text-[11px] font-semibold text-text-muted">
                            Daftar Percakapan ({visibleSessions.length})
                        </div>
                        <div className="min-h-0 flex-1 divide-y divide-border-subtle overflow-y-auto">
                            {visibleSessions.length === 0 ? (
                                <div className="px-4 py-12 text-center text-xs text-text-muted">
                                    Belum ada chat dari website junso.id pada
                                    filter ini.
                                </div>
                            ) : (
                                visibleSessions.map((s) => {
                                    const badge = modeBadge(s);
                                    const isSelected =
                                        activeSession?.id === s.id;

                                    return (
                                        <button
                                            key={s.id}
                                            type="button"
                                            onClick={() => selectSession(s.id)}
                                            className={`block w-full px-3.5 py-3 text-left transition-colors ${
                                                isSelected
                                                    ? "bg-navy/[0.06]"
                                                    : "hover:bg-surface-muted/60"
                                            }`}
                                        >
                                            <div className="flex items-center justify-between gap-2">
                                                <p className="truncate text-xs font-semibold text-text-primary">
                                                    {s.visitor_name}
                                                </p>
                                                <span
                                                    className={`shrink-0 rounded border px-1.5 py-0.5 text-[10px] font-medium ${badge.cls}`}
                                                >
                                                    {badge.label}
                                                </span>
                                            </div>
                                            <p className="mt-1 line-clamp-2 text-[11px] text-text-muted">
                                                {s.last_message_preview ||
                                                    "Percakapan baru"}
                                            </p>
                                            <div className="mt-1.5 flex items-center justify-between text-[10px] text-text-muted">
                                                <span>
                                                    {s.last_message_at
                                                        ? formatDateTime(
                                                              s.last_message_at,
                                                          )
                                                        : "-"}
                                                </span>
                                                {s.unread_for_admin > 0 && (
                                                    <span className="inline-flex h-4 min-w-4 items-center justify-center rounded-full bg-rose-600 px-1 text-[10px] font-semibold text-white">
                                                        {s.unread_for_admin}
                                                    </span>
                                                )}
                                            </div>
                                        </button>
                                    );
                                })
                            )}
                        </div>
                    </div>

                    {/* Kolom Tengah: Ruang Percakapan */}
                    <div
                        className={`min-h-0 min-w-0 flex-col overflow-hidden lg:col-span-8 lg:flex xl:col-span-6 xl:border-r xl:border-border-subtle ${
                            mobileShowChat && activeSession ? "flex" : "hidden"
                        }`}
                    >
                        {activeSession ? (
                            <>
                                {/* Header Sesi */}
                                <div className="flex shrink-0 flex-wrap items-center justify-between gap-2 border-b border-border-subtle bg-surface-muted/40 px-3.5 py-3 sm:px-4">
                                    <div className="flex min-w-0 items-center gap-2">
                                        <button
                                            type="button"
                                            onClick={() =>
                                                setMobileShowChat(false)
                                            }
                                            aria-label="Kembali ke daftar percakapan"
                                            className="inline-flex h-8 w-8 shrink-0 items-center justify-center rounded-lg border border-border-subtle bg-surface text-text-primary hover:bg-surface-muted lg:hidden"
                                        >
                                            <ArrowLeft className="h-4 w-4" />
                                        </button>
                                        <div className="min-w-0">
                                            <div className="flex items-center gap-2">
                                                <h2 className="truncate text-sm font-semibold text-text-primary">
                                                    {activeSession.visitor_name}
                                                </h2>
                                                <span
                                                    className={`rounded border px-1.5 py-0.5 text-[10px] font-semibold ${
                                                        modeBadge(activeSession).cls
                                                    }`}
                                                >
                                                    {modeBadge(activeSession).label}
                                                </span>
                                            </div>
                                            <p className="mt-0.5 truncate text-[11px] text-text-muted">
                                                {activeSession.visitor_phone ||
                                                    activeSession.visitor_email ||
                                                    "Pengunjung Website junso.id"}
                                                {activeSession.assigned_user_name
                                                    ? ` · Ditangani ${activeSession.assigned_user_name}`
                                                    : ""}
                                            </p>
                                        </div>
                                    </div>

                                    <div className="flex flex-wrap items-center gap-1.5">
                                        <button
                                            type="button"
                                            onClick={() =>
                                                setInfoDrawerOpen(true)
                                            }
                                            className="inline-flex h-8 items-center gap-1 rounded-xl border border-border-subtle bg-surface px-2.5 text-[11px] font-medium text-text-primary hover:bg-surface-muted xl:hidden"
                                        >
                                            <Info className="h-3.5 w-3.5 text-navy" />
                                            Info
                                        </button>
                                        {activeSession.mode === "bot" && (
                                            <button
                                                type="button"
                                                disabled={busyAction !== null}
                                                onClick={() =>
                                                    runAction("takeover")
                                                }
                                                className="inline-flex h-8 items-center gap-1 rounded-xl border border-navy bg-navy px-2.5 text-[11px] font-medium text-white hover:bg-navy-hover disabled:opacity-60"
                                            >
                                                <Headphones className="h-3.5 w-3.5" />
                                                Ambil Alih
                                            </button>
                                        )}
                                        {activeSession.mode === "admin" && (
                                            <button
                                                type="button"
                                                disabled={busyAction !== null}
                                                onClick={() =>
                                                    runAction("resume-bot")
                                                }
                                                className="inline-flex h-8 items-center gap-1 rounded-xl border border-border-subtle bg-surface px-2.5 text-[11px] font-medium text-text-primary hover:bg-surface-muted disabled:opacity-60"
                                            >
                                                <Sparkles className="h-3.5 w-3.5 text-navy" />
                                                Aktifkan Asisten
                                            </button>
                                        )}
                                        {activeSession.mode !== "closed" && (
                                            <button
                                                type="button"
                                                disabled={busyAction !== null}
                                                onClick={() =>
                                                    runAction("close")
                                                }
                                                className="inline-flex h-8 items-center gap-1 rounded-xl border border-emerald-200 bg-emerald-50 px-2.5 text-[11px] font-medium text-emerald-700 hover:bg-emerald-100 disabled:opacity-60"
                                            >
                                                <CheckCircle2 className="h-3.5 w-3.5" />
                                                Selesai
                                            </button>
                                        )}
                                    </div>
                                </div>

                                {/* Stream Pesan */}
                                <div className="min-h-0 flex-1 space-y-3 overflow-y-auto bg-surface-muted/25 p-4">
                                    {messages.map((msg) => {
                                        if (msg.sender_type === "system") {
                                            return (
                                                <div
                                                    key={msg.id}
                                                    className="flex justify-center"
                                                >
                                                    <span className="rounded-full border border-border-subtle bg-surface px-3 py-1 text-[11px] text-text-muted">
                                                        {msg.body}
                                                    </span>
                                                </div>
                                            );
                                        }

                                        const isAdmin =
                                            msg.sender_type === "admin";
                                        const isBot = msg.sender_type === "bot";

                                        return (
                                            <div
                                                key={msg.id}
                                                className={`flex flex-col ${
                                                    isAdmin
                                                        ? "items-end"
                                                        : "items-start"
                                                }`}
                                            >
                                                <span className="mb-1 text-[10px] font-medium text-text-muted">
                                                    {msg.sender_name}
                                                    {isBot ? " (Bot AI)" : ""} ·{" "}
                                                    {msg.created_at
                                                        ? formatDateTime(
                                                              msg.created_at,
                                                          )
                                                        : ""}
                                                </span>
                                                <div
                                                    className={`max-w-[85%] break-words [overflow-wrap:anywhere] rounded-[12px] px-3.5 py-2.5 text-[13px] leading-relaxed whitespace-pre-line sm:text-xs ${
                                                        isAdmin
                                                            ? "rounded-br-sm bg-navy text-white"
                                                            : isBot
                                                              ? "rounded-bl-sm border border-indigo-200/80 bg-indigo-50/70 text-text-primary"
                                                              : "rounded-bl-sm border border-border-subtle bg-surface text-text-primary shadow-2xs"
                                                    }`}
                                                >
                                                    {msg.body}

                                                    {msg.meta?.products &&
                                                        msg.meta.products
                                                            .length > 0 && (
                                                            <div className="mt-2 space-y-1.5 border-t border-indigo-200/60 pt-2">
                                                                {msg.meta.products.map(
                                                                    (p) => (
                                                                        <div
                                                                            key={
                                                                                p.sku
                                                                            }
                                                                            className="flex items-center justify-between gap-2 rounded-lg border border-border-subtle bg-surface px-2.5 py-1.5 text-[11px]"
                                                                        >
                                                                            <span className="truncate font-medium text-text-primary">
                                                                                {
                                                                                    p.name
                                                                                }
                                                                            </span>
                                                                            <span className="shrink-0 font-semibold tabular-nums text-navy">
                                                                                {formatRupiah(
                                                                                    p.promo_price ??
                                                                                        p.price,
                                                                                )}
                                                                            </span>
                                                                        </div>
                                                                    ),
                                                                )}
                                                            </div>
                                                        )}
                                                </div>
                                            </div>
                                        );
                                    })}
                                    <div ref={bottomRef} />
                                </div>

                                {/* Composer Balasan Admin */}
                                <form
                                    onSubmit={handleSendReply}
                                    className="border-t border-border-subtle bg-surface p-3"
                                >
                                    <div className="flex items-end gap-2">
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
                                                    handleSendReply(e);
                                                }
                                            }}
                                            placeholder="Ketik balasan untuk pengunjung junso.id (Asisten otomatis jeda saat Anda membalas)..."
                                            className="min-w-0 flex-1 resize-none rounded-lg border border-border-subtle px-3 py-2 text-base outline-none focus:border-navy sm:text-[13px]"
                                        />
                                        <button
                                            type="button"
                                            disabled={draftingAi}
                                            onClick={() => void handleDraftAi()}
                                            title="Susun draf balasan otomatis dengan AI sesuai produk dan pengetahuan JUNSO"
                                            className="inline-flex h-10 shrink-0 items-center gap-1.5 rounded-lg border border-border-subtle bg-surface px-3 text-[12.5px] font-medium text-text-primary transition-colors duration-150 hover:bg-surface-muted disabled:opacity-50"
                                        >
                                            <Sparkles className="h-3.5 w-3.5 text-navy" />
                                            <span className="hidden sm:inline">
                                                {draftingAi
                                                    ? "Menyusun..."
                                                    : "Draf AI"}
                                            </span>
                                        </button>
                                        <button
                                            type="submit"
                                            disabled={
                                                sending || !draft.trim()
                                            }
                                            aria-label="Kirim balasan"
                                            className="inline-flex h-10 w-10 shrink-0 items-center justify-center gap-1.5 rounded-lg bg-navy px-0 text-[13px] font-medium text-white transition-colors duration-150 hover:bg-navy-hover disabled:opacity-50 sm:w-auto sm:px-4"
                                        >
                                            <Send className="h-3.5 w-3.5" />
                                            <span className="hidden sm:inline">
                                                Kirim
                                            </span>
                                        </button>
                                    </div>
                                    {chatError && (
                                        <p
                                            role="alert"
                                            className="mt-2 rounded-lg border border-danger/30 bg-rose-50 px-3 py-1.5 text-[12px] font-medium text-danger"
                                        >
                                            {chatError}
                                        </p>
                                    )}
                                </form>
                            </>
                        ) : (
                            <div className="flex flex-1 flex-col items-center justify-center p-8 text-center">
                                <MessageSquare className="h-10 w-10 text-text-muted/40" />
                                <p className="mt-3 text-sm font-semibold text-text-primary">
                                    Pilih Percakapan Website
                                </p>
                                <p className="mt-1 max-w-sm text-xs text-text-muted">
                                    Semua chat pengunjung dari widget{" "}
                                    <span className="font-medium text-text-primary">
                                        Tanya JUNSO
                                    </span>{" "}
                                    di website junso.id akan masuk ke sini
                                    secara otomatis.
                                </p>
                            </div>
                        )}
                    </div>

                    {/* Kolom Kanan: Info Pengunjung & Konteks CRM */}
                    <div className="hidden min-h-0 flex-col overflow-y-auto bg-surface-muted/20 p-4 xl:col-span-3 xl:flex">
                        <h3 className="text-xs font-semibold text-text-primary">
                            Info Pengunjung
                        </h3>
                        {activeSession ? (
                            <div className="mt-3 space-y-3 text-xs">
                                <div className="space-y-2 rounded-xl border border-border-subtle bg-surface p-3">
                                    <div>
                                        <p className="text-[10px] text-text-muted">
                                            Nama
                                        </p>
                                        <p className="font-semibold text-text-primary">
                                            {activeSession.visitor_name}
                                        </p>
                                    </div>
                                    {activeSession.visitor_phone && (
                                        <div>
                                            <p className="text-[10px] text-text-muted">
                                                WhatsApp
                                            </p>
                                            <div className="flex items-center justify-between gap-2">
                                                <span className="inline-flex items-center gap-1 font-mono text-text-primary">
                                                    <Phone className="h-3 w-3 text-text-muted" />
                                                    {
                                                        activeSession.visitor_phone
                                                    }
                                                </span>
                                                {waLink(
                                                    activeSession.visitor_phone,
                                                ) && (
                                                    <a
                                                        href={
                                                            waLink(
                                                                activeSession.visitor_phone,
                                                            )!
                                                        }
                                                        target="_blank"
                                                        rel="noreferrer"
                                                        className="inline-flex items-center gap-0.5 text-[11px] font-medium text-emerald-700 hover:underline"
                                                    >
                                                        WA
                                                        <ExternalLink className="h-3 w-3" />
                                                    </a>
                                                )}
                                            </div>
                                        </div>
                                    )}
                                    {activeSession.visitor_email && (
                                        <div>
                                            <p className="text-[10px] text-text-muted">
                                                Email
                                            </p>
                                            <p className="inline-flex items-center gap-1 text-text-primary">
                                                <Mail className="h-3 w-3 text-text-muted" />
                                                {activeSession.visitor_email}
                                            </p>
                                        </div>
                                    )}
                                    {activeSession.page_url && (
                                        <div>
                                            <p className="text-[10px] text-text-muted">
                                                Halaman Dibuka
                                            </p>
                                            <p className="inline-flex items-center gap-1 break-all text-[11px] text-text-muted">
                                                <Globe className="h-3 w-3 shrink-0" />
                                                {activeSession.page_url}
                                            </p>
                                        </div>
                                    )}
                                    {activeSession.handoff_reason && (
                                        <div className="rounded-lg border border-amber-200 bg-amber-50 p-2 text-[11px] text-amber-900">
                                            <p className="font-semibold">
                                                Alasan Pengalihan:
                                            </p>
                                            <p className="mt-0.5">
                                                {activeSession.handoff_reason}
                                            </p>
                                        </div>
                                    )}
                                </div>

                                {activeSession.customer && (
                                    <div className="space-y-2 rounded-xl border border-border-subtle bg-surface p-3">
                                        <div className="flex items-center justify-between gap-2">
                                            <span className="flex items-center gap-1.5 text-[11px] font-semibold text-navy">
                                                <UserCheck className="h-3.5 w-3.5" />
                                                Terdaftar di CRM Pelanggan
                                            </span>
                                            {canOpenCustomerAndOrder && (
                                                <Link
                                                    href={`/customers/${activeSession.customer.id}`}
                                                    className="text-[11px] font-semibold text-navy hover:underline"
                                                >
                                                    Buka →
                                                </Link>
                                            )}
                                        </div>
                                        <p className="text-[11px] text-text-muted">
                                            Total pesanan:{" "}
                                            <strong className="text-text-primary">
                                                {
                                                    activeSession.customer
                                                        .orders_count
                                                }
                                            </strong>
                                        </p>
                                        {activeSession.customer.rfm_segment && (
                                            <p className="text-[11px] text-text-muted">
                                                Segmen:{" "}
                                                <strong className="text-text-primary uppercase">
                                                    {
                                                        activeSession.customer
                                                            .rfm_segment
                                                    }
                                                </strong>
                                            </p>
                                        )}
                                        {activeSession.customer
                                            .membership_status && (
                                            <p className="text-[11px] text-text-muted">
                                                Skin Club:{" "}
                                                <strong className="text-text-primary">
                                                    {
                                                        activeSession.customer
                                                            .membership_status
                                                    }
                                                </strong>
                                            </p>
                                        )}
                                    </div>
                                )}

                                {buyerOrders.length > 0 && (
                                    <div className="space-y-2 rounded-lg border border-border-subtle bg-surface p-3">
                                        <p className="text-[11px] font-semibold text-text-primary">
                                            Riwayat Pesanan ({buyerOrders.length})
                                        </p>
                                        <div className="divide-y divide-border-subtle">
                                            {buyerOrders.map((ord) => (
                                                <div
                                                    key={ord.id}
                                                    className="py-2 first:pt-0 last:pb-0"
                                                >
                                                    <div className="flex items-center justify-between gap-2">
                                                        {canOpenCustomerAndOrder ? (
                                                            <Link
                                                                href={`/orders/${ord.id}`}
                                                                className="truncate font-mono text-[11.5px] font-semibold text-navy hover:underline"
                                                            >
                                                                {ord.order_number}
                                                            </Link>
                                                        ) : (
                                                            <span className="truncate font-mono text-[11.5px] font-semibold text-text-primary">
                                                                {ord.order_number}
                                                            </span>
                                                        )}
                                                        <span className="shrink-0 rounded border border-border-subtle bg-surface-muted px-1.5 py-0.5 text-[10px] font-medium text-text-secondary">
                                                            {ord.status_label}
                                                        </span>
                                                    </div>
                                                    <p className="mt-0.5 text-[10.5px] text-text-muted">
                                                        {ord.channel_name} ·{" "}
                                                        {ord.items_count} pcs
                                                        {ord.airwaybill_number
                                                            ? ` · Resi ${ord.airwaybill_number}`
                                                            : ""}
                                                    </p>
                                                </div>
                                            ))}
                                        </div>
                                    </div>
                                )}
                            </div>
                        ) : (
                            <p className="mt-3 text-xs text-text-muted">
                                Pilih sesi chat untuk melihat detail pengunjung.
                            </p>
                        )}
                    </div>
                </div>
                    </>
                )}
            </div>

            {/* Panel Info Pengunjung untuk layar Laptop / Tablet / HP (< xl) */}
            {infoDrawerOpen && activeSession && (
                <SidePanel
                    title="Info Pengunjung"
                    description={activeSession.visitor_name}
                    onClose={() => setInfoDrawerOpen(false)}
                    width="24rem"
                >
                    <div className="space-y-3 text-xs">
                        <div className="space-y-2.5 rounded-xl border border-border-subtle bg-surface-muted/40 p-3.5">
                            <div>
                                <p className="text-[10.5px] text-text-muted">Nama</p>
                                <p className="font-semibold text-text-primary">
                                    {activeSession.visitor_name}
                                </p>
                            </div>
                            {activeSession.visitor_phone && (
                                <div>
                                    <p className="text-[10.5px] text-text-muted">WhatsApp</p>
                                    <div className="flex items-center justify-between gap-2">
                                        <span className="inline-flex items-center gap-1 font-mono text-text-primary">
                                            <Phone className="h-3 w-3 text-text-muted" />
                                            {activeSession.visitor_phone}
                                        </span>
                                        {waLink(activeSession.visitor_phone) && (
                                            <a
                                                href={waLink(activeSession.visitor_phone)!}
                                                target="_blank"
                                                rel="noreferrer"
                                                className="inline-flex items-center gap-0.5 text-[11px] font-medium text-emerald-700 hover:underline"
                                            >
                                                WA
                                                <ExternalLink className="h-3 w-3" />
                                            </a>
                                        )}
                                    </div>
                                </div>
                            )}
                            {activeSession.visitor_email && (
                                <div>
                                    <p className="text-[10.5px] text-text-muted">Email</p>
                                    <p className="inline-flex items-center gap-1 text-text-primary">
                                        <Mail className="h-3 w-3 text-text-muted" />
                                        {activeSession.visitor_email}
                                    </p>
                                </div>
                            )}
                            {activeSession.page_url && (
                                <div>
                                    <p className="text-[10.5px] text-text-muted">Halaman Dibuka</p>
                                    <p className="inline-flex items-center gap-1 break-all text-[11px] text-text-muted">
                                        <Globe className="h-3 w-3 shrink-0" />
                                        {activeSession.page_url}
                                    </p>
                                </div>
                            )}
                            {activeSession.handoff_reason && (
                                <div className="rounded-lg border border-amber-200 bg-amber-50 p-2.5 text-[11px] text-amber-900">
                                    <p className="font-semibold">Alasan Pengalihan:</p>
                                    <p className="mt-0.5">{activeSession.handoff_reason}</p>
                                </div>
                            )}
                        </div>

                        {activeSession.customer && (
                            <div className="space-y-2 rounded-xl border border-border-subtle bg-surface p-3.5">
                                <div className="flex items-center justify-between gap-2">
                                    <span className="flex items-center gap-1.5 text-[11px] font-semibold text-navy">
                                        <UserCheck className="h-3.5 w-3.5" />
                                        Terdaftar di CRM Pelanggan
                                    </span>
                                    {canOpenCustomerAndOrder && (
                                        <Link
                                            href={`/customers/${activeSession.customer.id}`}
                                            className="text-[11px] font-semibold text-navy hover:underline"
                                        >
                                            Buka →
                                        </Link>
                                    )}
                                </div>
                                <p className="text-[11px] text-text-muted">
                                    Total pesanan:{" "}
                                    <strong className="text-text-primary tabular-nums">
                                        {activeSession.customer.orders_count}
                                    </strong>
                                </p>
                                {activeSession.customer.rfm_segment && (
                                    <p className="text-[11px] text-text-muted">
                                        Segmen:{" "}
                                        <strong className="text-text-primary uppercase">
                                            {activeSession.customer.rfm_segment}
                                        </strong>
                                    </p>
                                )}
                                {activeSession.customer.membership_status && (
                                    <p className="text-[11px] text-text-muted">
                                        Skin Club:{" "}
                                        <strong className="text-text-primary">
                                            {activeSession.customer.membership_status}
                                        </strong>
                                    </p>
                                )}
                            </div>
                        )}

                        {buyerOrders.length > 0 && (
                            <div className="space-y-2 rounded-xl border border-border-subtle bg-surface p-3.5">
                                <p className="text-[11px] font-semibold text-text-primary">
                                    Riwayat Pesanan ({buyerOrders.length})
                                </p>
                                <div className="divide-y divide-border-subtle">
                                    {buyerOrders.map((ord) => (
                                        <div
                                            key={ord.id}
                                            className="py-2 first:pt-0 last:pb-0"
                                        >
                                            <div className="flex items-center justify-between gap-2">
                                                {canOpenCustomerAndOrder ? (
                                                    <Link
                                                        href={`/orders/${ord.id}`}
                                                        className="truncate font-mono text-[11.5px] font-semibold text-navy hover:underline"
                                                    >
                                                        {ord.order_number}
                                                    </Link>
                                                ) : (
                                                    <span className="truncate font-mono text-[11.5px] font-semibold text-text-primary">
                                                        {ord.order_number}
                                                    </span>
                                                )}
                                                <span className="shrink-0 rounded border border-border-subtle bg-surface-muted px-1.5 py-0.5 text-[10px] font-medium text-text-secondary">
                                                    {ord.status_label}
                                                </span>
                                            </div>
                                            <p className="mt-0.5 text-[10.5px] text-text-muted">
                                                {ord.channel_name} ·{" "}
                                                {ord.items_count} pcs
                                                {ord.airwaybill_number
                                                    ? ` · Resi ${ord.airwaybill_number}`
                                                    : ""}
                                            </p>
                                        </div>
                                    ))}
                                </div>
                            </div>
                        )}
                    </div>
                </SidePanel>
            )}
        </>
    );
}
