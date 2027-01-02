import {
    ArrowLeft,
    MessageCircle,
    RefreshCw,
    Send,
    Sparkles,
    Store,
} from "lucide-react";
import { useCallback, useEffect, useState } from "react";
import { TikTokBuyerCsInbox } from "@/components/tiktok-buyer-cs-inbox";
import { btn } from "@/components/ui";
import { fetchJson } from "@/lib/fetch-json";
import { formatDateTime } from "@/lib/format";

type CsChannel = "tiktok" | "shopee" | "whatsapp";

type BuyerConversation = {
    conversation_id: string;
    to_id?: string;
    buyer_id: string;
    buyer_name: string;
    buyer_avatar?: string | null;
    unread_count: number;
    last_message: string;
    last_message_at?: string | null;
    updated_at: string | null;
};

type BuyerMessage = {
    message_id: string;
    sender_role: "SELLER" | "BUYER" | string;
    sender_name: string;
    content: string;
    sent_at: string | null;
};

type WaQueueItem = {
    order_id: number;
    order_number: string;
    channel_name: string;
    status: string;
    buyer_name: string;
    phone: string;
    airwaybill_number: string | null;
    ordered_at: string | null;
    suggested_message: string;
};

export function OmnichannelCsPanel({
    channel,
    initialConversationId = null,
    initialBuyerQuery = null,
}: {
    channel: CsChannel;
    initialConversationId?: string | null;
    initialBuyerQuery?: string | null;
}) {
    if (channel === "whatsapp") {
        return <WaFollowupPanel />;
    }

    if (channel === "tiktok") {
        return (
            <TikTokBuyerCsInbox
                initialConversationId={initialConversationId}
                initialBuyerQuery={initialBuyerQuery}
            />
        );
    }

    return <MarketplaceChatPanel channel={channel} />;
}

function MarketplaceChatPanel({ channel }: { channel: "tiktok" | "shopee" }) {
    const label = channel === "tiktok" ? "TikTok Shop" : "Shopee";
    const [loading, setLoading] = useState(false);
    const [notice, setNotice] = useState<string | null>(null);
    const [conversations, setConversations] = useState<BuyerConversation[]>([]);
    const [active, setActive] = useState<BuyerConversation | null>(null);
    const [mobileShowChat, setMobileShowChat] = useState(false);
    const [messages, setMessages] = useState<BuyerMessage[]>([]);
    const [loadingMsg, setLoadingMsg] = useState(false);
    const [draft, setDraft] = useState("");
    const [sending, setSending] = useState(false);
    const [draftingAi, setDraftingAi] = useState(false);

    const loadConversations = useCallback(async () => {
        setLoading(true);
        setNotice(null);
        try {
            const { ok, data, error } = await fetchJson<{
                ok?: boolean;
                message?: string;
                conversations?: BuyerConversation[];
            }>(`/cs/${channel}/conversations`);
            if (!ok) {
                setNotice(error ?? `Gagal memuat daftar chat pembeli ${label}.`);
                return;
            }
            const list: BuyerConversation[] = Array.isArray(data?.conversations)
                ? data.conversations
                : [];
            setConversations(list);
            if (!data?.ok && data?.message) {
                setNotice(String(data.message));
            }
            if (list.length > 0 && !active) {
                setActive(list[0]);
            }
        } finally {
            setLoading(false);
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [channel, label]);

    useEffect(() => {
        setActive(null);
        setMessages([]);
        setDraft("");
        void loadConversations();
    }, [channel, loadConversations]);

    const loadMessages = useCallback(
        async (conv: BuyerConversation) => {
            setLoadingMsg(true);
            try {
                const { ok, data, error } = await fetchJson<{
                    ok?: boolean;
                    message?: string;
                    messages?: BuyerMessage[];
                }>(
                    `/cs/${channel}/conversations/${encodeURIComponent(conv.conversation_id)}/messages`,
                );
                if (!ok) {
                    setNotice(error ?? `Gagal memuat isi chat pembeli ${label}.`);
                    return;
                }
                setMessages(Array.isArray(data?.messages) ? data.messages : []);
                if (!data?.ok && data?.message) {
                    setNotice(String(data.message));
                }
            } finally {
                setLoadingMsg(false);
            }
        },
        [channel, label],
    );

    useEffect(() => {
        if (typeof document === "undefined") return;
        if (mobileShowChat && active !== null) {
            document.body.dataset.mobileChatOpen = "1";
        } else {
            delete document.body.dataset.mobileChatOpen;
        }
        return () => {
            delete document.body.dataset.mobileChatOpen;
        };
    }, [mobileShowChat, active]);

    useEffect(() => {
        if (active) {
            void loadMessages(active);
        }
    }, [active, loadMessages]);

    const handleAiDraft = async () => {
        if (!active || draftingAi) return;
        setDraftingAi(true);
        setNotice(null);
        try {
            const lastBuyerMsg = [...messages]
                .reverse()
                .find((m) => m.sender_role !== "SELLER");
            const { ok, data, error } = await fetchJson<{
                ok?: boolean;
                reply?: string;
                message?: string;
            }>("/cs/ai-reply", {
                method: "POST",
                headers: { "Content-Type": "application/json" },
                body: JSON.stringify({
                    channel: label,
                    buyer_name: active.buyer_name,
                    last_message:
                        lastBuyerMsg?.content || active.last_message || "",
                }),
            });
            if (!ok) {
                setNotice(error ?? "Gagal menyusun draf balasan AI.");
                return;
            }
            if (data?.ok && data.reply) {
                setDraft(String(data.reply));
            } else if (data?.message) {
                setNotice(String(data.message));
            }
        } finally {
            setDraftingAi(false);
        }
    };

    const handleSend = async (e: React.FormEvent) => {
        e.preventDefault();
        if (!active || !draft.trim() || sending) return;
        setSending(true);
        setNotice(null);
        try {
            const url =
                channel === "tiktok"
                    ? `/cs/tiktok/conversations/${encodeURIComponent(active.conversation_id)}/reply`
                    : "/cs/shopee/reply";
            const payload =
                channel === "tiktok"
                    ? { content: draft.trim() }
                    : { to_id: active.to_id || active.buyer_id, content: draft.trim() };

            const { ok, data, error } = await fetchJson<{
                ok?: boolean;
                message?: string;
            }>(url, {
                method: "POST",
                headers: { "Content-Type": "application/json" },
                body: JSON.stringify(payload),
            });
            if (ok && data?.ok) {
                setDraft("");
                await loadMessages(active);
            } else {
                setNotice(error ?? String(data?.message || "Gagal mengirim balasan."));
            }
        } finally {
            setSending(false);
        }
    };

    return (
        <div className="space-y-3">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <div className="flex items-center gap-2 text-xs font-semibold text-text-primary">
                    <Store className="h-4 w-4 text-navy" />
                    <span>Inbox Pembeli {label}</span>
                    <span className="rounded-md bg-surface-muted px-2 py-0.5 text-[11px] font-medium text-text-muted tabular-nums">
                        {conversations.length} percakapan
                    </span>
                </div>
                <button
                    type="button"
                    disabled={loading}
                    onClick={() => void loadConversations()}
                    className={btn.secondary}
                >
                    <RefreshCw
                        className={`h-3.5 w-3.5 ${loading ? "animate-spin" : ""}`}
                    />
                    Muat Ulang
                </button>
            </div>

            {notice && (
                <div className="rounded-xl border border-amber-200 bg-amber-50/70 px-3.5 py-2.5 text-xs text-amber-900">
                    {notice}
                </div>
            )}

            <div className="grid h-[calc(100dvh-14.5rem)] min-h-[220px] max-h-[720px] grid-cols-1 overflow-hidden rounded-[10px] border border-border-subtle bg-surface sm:h-[calc(100dvh-14rem)] sm:min-h-[300px] lg:min-h-[480px] lg:grid-cols-[20rem_minmax(0,1fr)]">
                <div
                    className={`min-h-0 flex-col divide-y divide-border-subtle overflow-y-auto border-border-subtle lg:flex lg:border-r ${
                        mobileShowChat && active ? "hidden" : "flex"
                    }`}
                >
                    {conversations.length === 0 ? (
                        <div className="p-6 text-center text-xs text-text-muted">
                            {loading
                                ? `Memuat percakapan ${label}...`
                                : `Belum ada percakapan pembeli ${label}.`}
                        </div>
                    ) : (
                        conversations.map((conv) => (
                            <button
                                key={conv.conversation_id}
                                type="button"
                                onClick={() => {
                                    setActive(conv);
                                    setMobileShowChat(true);
                                }}
                                className={`flex w-full items-start justify-between gap-2 px-3.5 py-3 text-left transition-colors ${
                                    active?.conversation_id ===
                                    conv.conversation_id
                                        ? "bg-surface-muted"
                                        : "hover:bg-surface-muted/50"
                                }`}
                            >
                                <div className="min-w-0 flex-1">
                                    <p className="truncate text-xs font-semibold text-text-primary">
                                        {conv.buyer_name}
                                    </p>
                                    <p className="mt-0.5 truncate text-[11px] text-text-muted">
                                        {conv.last_message || "Buka percakapan"}
                                    </p>
                                </div>
                                {conv.unread_count > 0 && (
                                    <span className="rounded-full bg-navy px-2 py-0.5 text-[10px] font-semibold text-white tabular-nums">
                                        {conv.unread_count}
                                    </span>
                                )}
                            </button>
                        ))
                    )}
                </div>

                <div
                    className={`min-h-0 min-w-0 flex-col overflow-hidden lg:flex ${
                        mobileShowChat && active ? "flex" : "hidden lg:flex"
                    }`}
                >
                    {!active ? (
                        <div className="flex flex-1 items-center justify-center p-8 text-xs text-text-muted">
                            Pilih percakapan pembeli di sebelah kiri untuk
                            melihat pesan dan membalas.
                        </div>
                    ) : (
                        <>
                            <div className="flex shrink-0 flex-wrap items-center justify-between gap-2 border-b border-border-subtle px-4 py-3">
                                <div className="flex min-w-0 items-center gap-2">
                                    <button
                                        type="button"
                                        onClick={() => setMobileShowChat(false)}
                                        className="inline-flex h-9 w-9 shrink-0 items-center justify-center rounded-lg border border-border-subtle text-text-primary lg:hidden"
                                        aria-label="Kembali ke daftar chat"
                                    >
                                        <ArrowLeft className="h-4 w-4" />
                                    </button>
                                    <div className="min-w-0">
                                        <p className="truncate text-sm font-semibold text-text-primary">
                                            {active.buyer_name}
                                        </p>
                                        <p className="text-[11px] text-text-muted">
                                            Kanal {label}
                                        </p>
                                    </div>
                                </div>
                                <button
                                    type="button"
                                    disabled={draftingAi}
                                    onClick={() => void handleAiDraft()}
                                    className={btn.secondary}
                                >
                                    <Sparkles className="h-3.5 w-3.5" />
                                    {draftingAi
                                        ? "Menyusun..."
                                        : "Bantu Tulis AI"}
                                </button>
                            </div>

                            <div className="flex-1 space-y-2.5 overflow-y-auto p-4">
                                {loadingMsg ? (
                                    <p className="text-center text-xs text-text-muted">
                                        Memuat pesan...
                                    </p>
                                ) : messages.length === 0 ? (
                                    <p className="text-center text-xs text-text-muted">
                                        Belum ada riwayat pesan pada percakapan
                                        ini.
                                    </p>
                                ) : (
                                    messages.map((m) => {
                                        const isSeller =
                                            m.sender_role === "SELLER";
                                        return (
                                            <div
                                                key={m.message_id}
                                                className={`flex ${isSeller ? "justify-end" : "justify-start"}`}
                                            >
                                                <div
                                                    className={`max-w-[82%] rounded-[12px] px-3.5 py-2.5 text-xs ${
                                                        isSeller
                                                            ? "bg-navy text-white"
                                                            : "border border-border-subtle bg-surface-muted text-text-primary"
                                                    }`}
                                                >
                                                    <p className="whitespace-pre-wrap">
                                                        {m.content}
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
                                onSubmit={handleSend}
                                className="flex items-center gap-2 border-t border-border-subtle p-3"
                            >
                                <input
                                    type="text"
                                    value={draft}
                                    onChange={(e) => setDraft(e.target.value)}
                                    placeholder={`Tulis balasan untuk ${active.buyer_name}...`}
                                    className="h-9 flex-1 rounded-lg border border-border-subtle bg-surface px-3 text-[14px] sm:text-[13px] text-text-primary outline-none focus:border-navy"
                                />
                                <button
                                    type="submit"
                                    disabled={sending || !draft.trim()}
                                    className={btn.primary}
                                >
                                    <Send className="h-3.5 w-3.5" />
                                    {sending ? "Mengirim..." : "Kirim"}
                                </button>
                            </form>
                        </>
                    )}
                </div>
            </div>
        </div>
    );
}

function WaFollowupPanel() {
    const [type, setType] = useState<"unpaid" | "shipped" | "completed">(
        "unpaid",
    );
    const [loading, setLoading] = useState(false);
    const [items, setItems] = useState<WaQueueItem[]>([]);
    const [drafts, setDrafts] = useState<Record<number, string>>({});
    const [sendingId, setSendingId] = useState<number | null>(null);
    const [feedback, setFeedback] = useState<string | null>(null);

    const loadQueue = useCallback(async (nextType: string) => {
        setLoading(true);
        setFeedback(null);
        try {
            const { ok, data, error } = await fetchJson<{
                items?: WaQueueItem[];
            }>(`/cs/whatsapp/queue?type=${encodeURIComponent(nextType)}`);
            if (!ok) {
                setFeedback(error ?? "Gagal memuat antrean WhatsApp.");
                return;
            }
            const list: WaQueueItem[] = Array.isArray(data?.items)
                ? data.items
                : [];
            setItems(list);
            setDrafts((prev) => {
                const next = { ...prev };
                for (const item of list) {
                    if (!next[item.order_id]) {
                        next[item.order_id] = item.suggested_message;
                    }
                }
                return next;
            });
        } finally {
            setLoading(false);
        }
    }, []);

    useEffect(() => {
        void loadQueue(type);
    }, [type, loadQueue]);

    const sendWa = async (item: WaQueueItem) => {
        const message = (
            drafts[item.order_id] ?? item.suggested_message
        ).trim();
        if (!message) return;
        setSendingId(item.order_id);
        setFeedback(null);
        try {
            const { ok, data, error } = await fetchJson<{
                ok?: boolean;
                message?: string;
            }>("/cs/whatsapp/send", {
                method: "POST",
                headers: { "Content-Type": "application/json" },
                body: JSON.stringify({ phone: item.phone, message }),
            });
            if (!ok) {
                setFeedback(error ?? "Gagal mengirim pesan WhatsApp.");
                return;
            }
            setFeedback(
                String(
                    data?.message ||
                        (data?.ok
                            ? "Pesan WhatsApp terkirim."
                            : "Gagal mengirim pesan WhatsApp."),
                ),
            );
        } finally {
            setSendingId(null);
        }
    };

    return (
        <div className="space-y-3">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <div className="flex flex-wrap gap-1.5">
                    {(
                        [
                            { key: "unpaid", label: "Belum Dibayar" },
                            { key: "shipped", label: "Sudah Dikirim (Resi)" },
                            { key: "completed", label: "Selesai (Repeat Order)" },
                        ] as const
                    ).map((t) => (
                        <button
                            key={t.key}
                            type="button"
                            onClick={() => setType(t.key)}
                            className={`h-8.5 rounded-xl border px-3 text-xs font-medium transition-colors ${
                                type === t.key
                                    ? "border-navy bg-navy text-white"
                                    : "border-border-subtle bg-surface text-text-muted hover:text-text-primary"
                            }`}
                        >
                            {t.label}
                        </button>
                    ))}
                </div>
                <button
                    type="button"
                    disabled={loading}
                    onClick={() => void loadQueue(type)}
                    className={btn.secondary}
                >
                    <RefreshCw
                        className={`h-3.5 w-3.5 ${loading ? "animate-spin" : ""}`}
                    />
                    Muat Ulang
                </button>
            </div>

            {feedback && (
                <div className="rounded-xl border border-indigo-200 bg-indigo-50/70 px-3.5 py-2.5 text-xs text-navy">
                    {feedback}
                </div>
            )}

            {items.length === 0 ? (
                <div className="rounded-[10px] border border-border-subtle bg-surface p-8 text-center text-xs text-text-muted">
                    {loading
                        ? "Memuat antrean follow-up WhatsApp..."
                        : "Belum ada pesanan dengan nomor WhatsApp pada kategori ini."}
                </div>
            ) : (
                <div className="grid grid-cols-1 gap-3 lg:grid-cols-2">
                    {items.map((item) => {
                        const cleanDigits = item.phone.replace(/\D+/g, "");
                        const waWebPhone = cleanDigits.startsWith("0")
                            ? `62${cleanDigits.slice(1)}`
                            : cleanDigits;
                        const text =
                            drafts[item.order_id] ?? item.suggested_message;
                        return (
                            <div
                                key={item.order_id}
                                className="rounded-[10px] border border-border-subtle bg-surface p-4"
                            >
                                <div className="flex flex-wrap items-start justify-between gap-2">
                                    <div>
                                        <p className="text-xs font-semibold text-text-primary">
                                            {item.buyer_name}
                                        </p>
                                        <p className="mt-0.5 text-[11px] text-text-muted">
                                            {item.order_number} ·{" "}
                                            {item.channel_name} · {item.phone}
                                        </p>
                                    </div>
                                    {item.airwaybill_number && (
                                        <span className="rounded-md border border-border-subtle bg-surface-muted px-2 py-0.5 font-mono text-[10.5px] text-text-secondary">
                                            {item.airwaybill_number}
                                        </span>
                                    )}
                                </div>
                                <textarea
                                    rows={3}
                                    value={text}
                                    onChange={(e) =>
                                        setDrafts((prev) => ({
                                            ...prev,
                                            [item.order_id]: e.target.value,
                                        }))
                                    }
                                    className="mt-2.5 w-full rounded-lg border border-border-subtle bg-surface p-2.5 text-[14px] sm:text-[13px] text-text-primary outline-none focus:border-navy"
                                />
                                <div className="mt-2.5 flex flex-wrap items-center justify-end gap-2">
                                    <a
                                        href={`https://wa.me/${waWebPhone}?text=${encodeURIComponent(text)}`}
                                        target="_blank"
                                        rel="noreferrer"
                                        className={btn.secondary}
                                    >
                                        <MessageCircle className="h-3.5 w-3.5" />
                                        Buka WA Web
                                    </a>
                                    <button
                                        type="button"
                                        disabled={sendingId === item.order_id}
                                        onClick={() => void sendWa(item)}
                                        className={btn.primary}
                                    >
                                        <Send className="h-3.5 w-3.5" />
                                        {sendingId === item.order_id
                                            ? "Mengirim..."
                                            : "Kirim via Gateway"}
                                    </button>
                                </div>
                            </div>
                        );
                    })}
                </div>
            )}
        </div>
    );
}
