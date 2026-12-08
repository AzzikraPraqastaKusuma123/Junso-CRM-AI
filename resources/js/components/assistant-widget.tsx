import { Link } from "@inertiajs/react";
import {
    ArrowRight,
    ArrowUp,
    CalendarCheck,
    Check,
    Download,
    FileImage,
    FileSpreadsheet,
    FileText,
    LifeBuoy,
    Loader2,
    Paperclip,
    RotateCcw,
    ShieldCheck,
    X,
} from "lucide-react";
import {
    Fragment,
    useCallback,
    useEffect,
    useMemo,
    useRef,
    useState,
} from "react";
import { AssistantAvatar } from "@/components/assistant-avatar";
import { formatRupiah, formatRupiahCompact } from "@/lib/format";

/* ------------------------------------------------------------------ */
/* Tipe jawaban (sama dengan App\Services\AssistantService)            */
/* ------------------------------------------------------------------ */

type Tone = "danger" | "warning" | "positive" | "info" | null | undefined;

type Block =
    | {
          type: "stats";
          items: Array<{
              label: string;
              value: string;
              hint?: string | null;
              tone?: Tone;
          }>;
      }
    | {
          type: "bar";
          title?: string;
          unit?: string;
          items: Array<{
              label: string;
              value: number;
              color?: string | null;
              tone?: Tone;
          }>;
      }
    | {
          type: "line";
          title?: string;
          unit?: string;
          points: Array<{ label: string; value: number }>;
      }
    | {
          type: "table";
          title?: string;
          columns: string[];
          rows: string[][];
      }
    | {
          type: "list";
          title?: string;
          items: Array<{ text: string; tone?: Tone }>;
      }
    | FileBlock
    | ActionBlock;

type FileBlock = {
    type: "file";
    id: string;
    name: string;
    mime: string | null;
    size: number;
    url: string;
    kind: "upload" | "generated";
};

type ActionStatus = "pending" | "approved" | "cancelled" | "failed" | "expired";

type ActionBlock = {
    type: "action";
    id: string;
    kind: "send_note" | "review_task" | "report_admin";
    title: string;
    fields: Array<{ label: string; value: string }>;
    files: Array<{ id: string; name: string }>;
    approve_label: string;
    status: ActionStatus;
    result: { message?: string; link?: string | null } | null;
};

type AssistantReply = {
    reply: string;
    blocks: Block[];
    suggestions: string[];
    link?: { label: string; href: string } | null;
    context: Record<string, unknown>;
    /** Catatan kecil, mis. AI sedang tidak bisa dihubungi. */
    notice?: string;
    engine?: string;
};

type Briefing = {
    id: string;
    date_label: string;
    reply: string;
    blocks: Block[];
    suggestions: string[];
    engine: string;
};

type AdminReply = {
    id: number;
    message: string;
    reply: string;
    resolved_at: string | null;
};

type Message =
    | { id: string; role: "user"; text: string; files?: FileBlock[] }
    | ({
          id: string;
          role: "assistant";
          kind?: "briefing" | "admin_reply";
          dateLabel?: string;
      } & AssistantReply)
    | { id: string; role: "error"; text: string };

const MAX_ATTACHMENTS = 5;
const ACCEPT = ".jpg,.jpeg,.png,.webp,.pdf,.doc,.docx,.xls,.xlsx,.csv,.txt";

type Stored = { messages: Message[]; context: Record<string, unknown> };

const MAX_STORED = 40;

/* ------------------------------------------------------------------ */
/* Widget                                                              */
/* ------------------------------------------------------------------ */

export function AssistantWidget({
    userId,
    firstName,
    currentUrl,
    assistantName = "Asisten Junso",
    avatarUrl = null,
    aiEnabled = false,
}: {
    userId: number;
    firstName: string;
    currentUrl: string;
    assistantName?: string;
    avatarUrl?: string | null;
    aiEnabled?: boolean;
}) {
    const storageKey = `junso.assistant.v1.${userId}`;
    const seenKey = `junso.assistant.briefing.${userId}`;
    const [open, setOpen] = useState(false);
    const [messages, setMessages] = useState<Message[]>([]);
    const [context, setContext] = useState<Record<string, unknown>>({});
    const [input, setInput] = useState("");
    const [busy, setBusy] = useState(false);
    const [pageSuggestions, setPageSuggestions] = useState<string[]>([]);
    const [briefing, setBriefing] = useState<Briefing | null>(null);
    const [briefingHistory, setBriefingHistory] = useState<Briefing[]>([]);
    const [refreshingBriefing, setRefreshingBriefing] = useState(false);
    const [briefingSeen, setBriefingSeen] = useState(true);
    const [attachments, setAttachments] = useState<FileBlock[]>([]);
    const [uploading, setUploading] = useState(0);
    const [reportDraft, setReportDraft] = useState<string | null>(null);
    const [reportBusy, setReportBusy] = useState(false);
    const [unreadAdmin, setUnreadAdmin] = useState(false);
    const scrollRef = useRef<HTMLDivElement>(null);
    const inputRef = useRef<HTMLTextAreaElement>(null);
    const fileRef = useRef<HTMLInputElement>(null);

    // Update harian + balasan Admin: diambil sekali per muat halaman.
    useEffect(() => {
        const ctrl = new AbortController();
        fetch("/assistant/briefing", {
            headers: { Accept: "application/json" },
            signal: ctrl.signal,
        })
            .then((r) => (r.ok ? r.json() : null))
            .then(
                (
                    d: {
                        briefing: Briefing | null;
                        history?: Briefing[];
                        admin_replies?: AdminReply[];
                    } | null,
                ) => {
                    if (d?.history && Array.isArray(d.history)) {
                        setBriefingHistory(d.history);
                    }
                    if (d?.admin_replies?.length) {
                        setMessages((m) => [
                            ...m,
                            ...d.admin_replies!.map((r): Message => ({
                                id: uid(),
                                role: "assistant",
                                kind: "admin_reply",
                                reply: `${r.reply}\n\n*Laporan Anda: "${r.message.length > 140 ? `${r.message.slice(0, 140)}…` : r.message}"*`,
                                blocks: [],
                                suggestions: [],
                                context: {},
                            })),
                        ]);
                        setUnreadAdmin(true);
                    }
                    if (!d?.briefing) return;
                    setBriefing(d.briefing);
                    setBriefingSeen(
                        window.localStorage.getItem(seenKey) === d.briefing.id,
                    );
                },
            )
            .catch(() => undefined);
        return () => ctrl.abort();
    }, [seenKey]);

    useEffect(() => {
        if (open) setUnreadAdmin(false);
    }, [open]);

    const transcript = useCallback(
        () =>
            messages
                .filter((m) => m.role !== "error")
                .slice(-10)
                .map((m) => ({
                    role:
                        m.role === "user"
                            ? ("user" as const)
                            : ("assistant" as const),
                    text: (
                        (m.role === "user"
                            ? m.text
                            : (m as AssistantReply).reply) || "(kosong)"
                    ).slice(0, 4000),
                })),
        [messages],
    );

    const pushError = (text: string) =>
        setMessages((m) => [...m, { id: uid(), role: "error", text }]);

    // Lampiran: tiap file diunggah langsung, lalu dikirim bersama pesan.
    const upload = async (list: FileList | null) => {
        if (!list?.length) return;
        const room = MAX_ATTACHMENTS - attachments.length;
        const picked = Array.from(list).slice(0, Math.max(0, room));
        if (picked.length < list.length)
            pushError(`Maksimal ${MAX_ATTACHMENTS} lampiran per pesan.`);

        for (const file of picked) {
            setUploading((n) => n + 1);
            try {
                const body = new FormData();
                body.append("file", file);
                const res = await fetch("/assistant/uploads", {
                    method: "POST",
                    headers: {
                        Accept: "application/json",
                        "X-Requested-With": "XMLHttpRequest",
                        "X-XSRF-TOKEN": readXsrf(),
                    },
                    body,
                });
                const data = await res.json().catch(() => null);
                if (!res.ok) {
                    pushError(
                        data?.errors?.file?.[0] ??
                            (res.status === 413
                                ? "Ukuran file terlalu besar (maks. 10 MB)."
                                : `Gagal mengunggah ${file.name}.`),
                    );
                    continue;
                }
                setAttachments((a) => [...a, data as FileBlock]);
            } catch {
                pushError(`Gagal mengunggah ${file.name}. Periksa koneksi.`);
            } finally {
                setUploading((n) => n - 1);
            }
        }
        if (fileRef.current) fileRef.current.value = "";
    };

    // Kartu ACC diperbarui di tempat setelah disetujui/dibatalkan.
    const updateAction = useCallback((next: ActionBlock) => {
        setMessages((list) =>
            list.map((m) =>
                m.role === "assistant" &&
                m.blocks.some((b) => b.type === "action" && b.id === next.id)
                    ? {
                          ...m,
                          blocks: m.blocks.map((b) =>
                              b.type === "action" && b.id === next.id
                                  ? next
                                  : b,
                          ),
                      }
                    : m,
            ),
        );
    }, []);

    const sendReport = async () => {
        const text = (reportDraft ?? "").trim();
        if (!text || reportBusy) return;
        setReportBusy(true);
        try {
            const res = await fetch("/assistant/reports", {
                method: "POST",
                headers: {
                    "Content-Type": "application/json",
                    Accept: "application/json",
                    "X-Requested-With": "XMLHttpRequest",
                    "X-XSRF-TOKEN": readXsrf(),
                },
                body: JSON.stringify({
                    message: text,
                    page: currentUrl,
                    transcript: transcript(),
                }),
            });
            if (!res.ok) {
                pushError(
                    res.status === 429
                        ? "Laporan terlalu sering. Tunggu satu menit lalu coba lagi."
                        : "Laporan gagal terkirim. Coba lagi sebentar.",
                );
                return;
            }
            const data = (await res.json()) as { message: string };
            setMessages((m) => [
                ...m,
                { id: uid(), role: "user", text: `Laporan ke Admin: ${text}` },
                {
                    id: uid(),
                    role: "assistant",
                    reply: data.message,
                    blocks: [],
                    suggestions: [],
                    context: {},
                },
            ]);
            setReportDraft(null);
        } catch {
            pushError("Koneksi terputus. Laporan belum terkirim.");
        } finally {
            setReportBusy(false);
        }
    };

    const showBriefingItem = useCallback(
        (item: Briefing) => {
            setMessages((m) => [
                ...m,
                {
                    id: uid(),
                    role: "assistant",
                    kind: "briefing",
                    dateLabel: item.date_label,
                    reply: item.reply,
                    blocks: item.blocks,
                    suggestions: item.suggestions,
                    context: {},
                    engine: item.engine,
                },
            ]);
            window.localStorage.setItem(seenKey, item.id);
            setBriefingSeen(true);
        },
        [seenKey],
    );

    const showBriefing = useCallback(() => {
        if (!briefing) return;
        showBriefingItem(briefing);
    }, [briefing, showBriefingItem]);

    const refreshBriefingNow = useCallback(async () => {
        if (refreshingBriefing) return;
        setRefreshingBriefing(true);
        try {
            const res = await fetch("/assistant/briefing/refresh", {
                method: "POST",
                headers: {
                    Accept: "application/json",
                    "X-Requested-With": "XMLHttpRequest",
                    "X-XSRF-TOKEN": readXsrf(),
                },
            });
            if (res.ok) {
                const d = (await res.json()) as {
                    briefing: Briefing | null;
                    history?: Briefing[];
                };
                if (d.history) setBriefingHistory(d.history);
                if (d.briefing) {
                    setBriefing(d.briefing);
                    showBriefingItem(d.briefing);
                }
            }
        } finally {
            setRefreshingBriefing(false);
        }
    }, [refreshingBriefing, showBriefingItem]);

    // Update baru muncul otomatis saat chat dibuka.
    useEffect(() => {
        if (open && briefing && !briefingSeen) showBriefing();
    }, [open, briefing, briefingSeen, showBriefing]);

    // Pulihkan percakapan (bertahan saat pindah halaman / muat ulang tab).
    useEffect(() => {
        try {
            const raw = window.sessionStorage.getItem(storageKey);
            if (raw) {
                const data = JSON.parse(raw) as Stored;
                setMessages(data.messages ?? []);
                setContext(data.context ?? {});
            }
            setOpen(
                window.sessionStorage.getItem(`${storageKey}.open`) === "1",
            );
        } catch {
            /* data rusak: abaikan */
        }
    }, [storageKey]);

    useEffect(() => {
        try {
            window.sessionStorage.setItem(
                storageKey,
                JSON.stringify({
                    messages: messages.slice(-MAX_STORED),
                    context,
                }),
            );
        } catch {
            /* penyimpanan penuh: abaikan */
        }
    }, [messages, context, storageKey]);

    useEffect(() => {
        window.sessionStorage.setItem(`${storageKey}.open`, open ? "1" : "0");
        if (open) {
            window.setTimeout(() => inputRef.current?.focus(), 50);
        }
    }, [open, storageKey]);

    // Saran pertanyaan mengikuti halaman yang sedang dibuka.
    useEffect(() => {
        if (!open) return;
        const ctrl = new AbortController();
        fetch(`/assistant/suggestions?page=${encodeURIComponent(currentUrl)}`, {
            headers: { Accept: "application/json" },
            signal: ctrl.signal,
        })
            .then((r) => (r.ok ? r.json() : null))
            .then((d) => d && setPageSuggestions(d.suggestions ?? []))
            .catch(() => undefined);
        return () => ctrl.abort();
    }, [open, currentUrl]);

    useEffect(() => {
        scrollRef.current?.scrollTo({
            top: scrollRef.current.scrollHeight,
            behavior: "smooth",
        });
    }, [messages, busy, open]);

    // Pintasan: Ctrl/Cmd + J membuka; Esc menutup.
    useEffect(() => {
        const onKey = (e: KeyboardEvent) => {
            if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === "j") {
                e.preventDefault();
                setOpen((v) => !v);
            }
            if (e.key === "Escape") setOpen(false);
        };
        window.addEventListener("keydown", onKey);
        return () => window.removeEventListener("keydown", onKey);
    }, []);

    const ask = useCallback(
        async (raw: string) => {
            const files = attachments;
            const text = raw.trim() || (files.length ? "Ini lampirannya." : "");
            if (!text || busy || uploading > 0) return;

            setInput("");
            setAttachments([]);
            setMessages((m) => [
                ...m,
                {
                    id: uid(),
                    role: "user",
                    text,
                    files: files.length ? files : undefined,
                },
            ]);
            setBusy(true);

            try {
                const res = await fetch("/assistant/ask", {
                    method: "POST",
                    headers: {
                        "Content-Type": "application/json",
                        Accept: "application/json",
                        "X-Requested-With": "XMLHttpRequest",
                        "X-XSRF-TOKEN": readXsrf(),
                    },
                    body: JSON.stringify({
                        message: text,
                        page: currentUrl,
                        context,
                        attachments: files.map((f) => f.id),
                        // Riwayat singkat agar model AI paham pertanyaan lanjutan.
                        history: transcript(),
                    }),
                });

                if (!res.ok) {
                    const msg =
                        res.status === 429
                            ? "Terlalu banyak pertanyaan dalam satu menit. Tunggu sebentar lalu coba lagi."
                            : res.status === 419 || res.status === 401
                              ? "Sesi login Anda berakhir. Muat ulang halaman lalu coba lagi."
                              : "Maaf, terjadi kendala saat membaca data. Coba lagi sebentar.";
                    setMessages((m) => [
                        ...m,
                        { id: uid(), role: "error", text: msg },
                    ]);
                    return;
                }

                const data = (await res.json()) as AssistantReply;
                setContext(data.context ?? {});
                setMessages((m) => [
                    ...m,
                    { id: uid(), role: "assistant", ...data },
                ]);
            } catch {
                setMessages((m) => [
                    ...m,
                    {
                        id: uid(),
                        role: "error",
                        text: "Koneksi terputus. Periksa internet lalu coba lagi.",
                    },
                ]);
            } finally {
                setBusy(false);
            }
        },
        [attachments, busy, context, currentUrl, transcript, uploading],
    );

    const reset = () => {
        setMessages([]);
        setContext({});
        setAttachments([]);
        setReportDraft(null);
        inputRef.current?.focus();
    };

    const lastAssistant = [...messages]
        .reverse()
        .find((m) => m.role === "assistant") as
        (Message & { role: "assistant" }) | undefined;
    const followUps = lastAssistant?.suggestions ?? [];

    return (
        <>
            {/* Tombol pembuka */}
            {!open && (
                <button
                    type="button"
                    onClick={() => setOpen(true)}
                    aria-label="Buka asisten"
                    title="Asisten (Ctrl + J)"
                    className="group fixed right-3 bottom-[5.25rem] z-40 inline-flex items-center gap-2 rounded-full bg-navy p-1 text-white shadow-lg ring-1 ring-white/10 transition-transform hover:bg-navy-hover active:scale-95 md:right-6 md:bottom-6 md:py-1 md:pr-4 md:pl-1"
                >
                    <span className="relative">
                        <AssistantAvatar
                            url={avatarUrl}
                            size={40}
                            className="md:h-9 md:w-9"
                        />
                        {(!briefingSeen || unreadAdmin) && (
                            <span className="absolute -top-0.5 -right-0.5 h-3 w-3 rounded-full border-2 border-navy bg-accent" />
                        )}
                    </span>
                    <span className="hidden text-[13px] font-medium md:inline">
                        {unreadAdmin
                            ? "Balasan Admin"
                            : !briefingSeen
                              ? "Update hari ini"
                              : "Tanya asisten"}
                    </span>
                </button>
            )}

            {open && (
                <div
                    role="dialog"
                    aria-label={assistantName}
                    className="fixed inset-0 z-[60] flex flex-col bg-surface md:inset-auto md:right-6 md:bottom-6 md:h-[min(680px,calc(100vh-3rem))] md:w-[420px] md:overflow-hidden md:rounded-xl md:border md:border-border-subtle md:shadow-xl"
                >
                    {/* Kepala */}
                    <div className="flex h-14 shrink-0 items-center gap-3 border-b border-border-subtle px-4">
                        <AssistantAvatar url={avatarUrl} size={34} />
                        <div className="min-w-0 flex-1 leading-tight">
                            <p className="truncate text-[14px] font-semibold text-text-primary">
                                {assistantName}
                            </p>
                            <p className="flex items-center gap-1.5 truncate text-[11px] text-text-muted">
                                <span
                                    className={`h-1.5 w-1.5 shrink-0 rounded-full ${aiEnabled ? "bg-emerald-500" : "bg-text-muted/50"}`}
                                />
                                {aiEnabled
                                    ? "AI aktif · data CRM langsung"
                                    : "Menjawab dari data CRM"}
                            </p>
                        </div>
                        {briefing && (
                            <button
                                type="button"
                                onClick={showBriefing}
                                title="Tampilkan update hari ini"
                                aria-label="Tampilkan update hari ini"
                                className="inline-flex h-8 w-8 items-center justify-center rounded-md text-text-muted hover:bg-surface-muted hover:text-text-primary"
                            >
                                <CalendarCheck className="h-4 w-4" />
                            </button>
                        )}
                        <button
                            type="button"
                            onClick={() =>
                                setReportDraft((d) => (d === null ? "" : null))
                            }
                            title="Hubungi Admin bila asisten bermasalah"
                            aria-label="Hubungi Admin"
                            aria-pressed={reportDraft !== null}
                            className={`inline-flex h-8 w-8 items-center justify-center rounded-md hover:bg-surface-muted hover:text-text-primary ${reportDraft !== null ? "bg-surface-muted text-navy" : "text-text-muted"}`}
                        >
                            <LifeBuoy className="h-4 w-4" />
                        </button>
                        {messages.length > 0 && (
                            <button
                                type="button"
                                onClick={reset}
                                title="Mulai percakapan baru"
                                aria-label="Mulai percakapan baru"
                                className="inline-flex h-8 w-8 items-center justify-center rounded-md text-text-muted hover:bg-surface-muted hover:text-text-primary"
                            >
                                <RotateCcw className="h-4 w-4" />
                            </button>
                        )}
                        <button
                            type="button"
                            onClick={() => setOpen(false)}
                            title="Tutup (Esc)"
                            aria-label="Tutup asisten"
                            className="inline-flex h-8 w-8 items-center justify-center rounded-md text-text-muted hover:bg-surface-muted hover:text-text-primary"
                        >
                            <X className="h-[18px] w-[18px]" />
                        </button>
                    </div>

                    {/* Isi percakapan */}
                    <div
                        ref={scrollRef}
                        className="flex-1 space-y-4 overflow-y-auto px-4 py-4"
                    >
                        {messages.length === 0 ? (
                            <div className="pt-2">
                                <p className="text-[15px] font-semibold text-text-primary">
                                    Halo{firstName ? `, ${firstName}` : ""}.
                                </p>
                                <p className="mt-1 text-[13px] leading-relaxed text-text-muted">
                                    Saya {assistantName}. Tanyakan apa saja
                                    tentang penjualan, produk, stok, Live,
                                    konten, pesanan, atau pelanggan. Saya jawab
                                    dengan angka dan diagram dari data terbaru,
                                    dan bisa membuatkan file Excel atau Word.
                                    Data tidak pernah saya ubah tanpa tombol ACC
                                    dari Anda.
                                </p>
                                {briefing && (
                                    <div className="mt-4 space-y-2">
                                        <div className="flex items-stretch gap-1.5">
                                            <button
                                                type="button"
                                                onClick={showBriefing}
                                                className="flex min-w-0 flex-1 items-center gap-3 rounded-lg border border-border-subtle px-3 py-2.5 text-left hover:bg-surface-muted"
                                            >
                                                <CalendarCheck className="h-4 w-4 shrink-0 text-navy" />
                                                <span className="min-w-0 flex-1">
                                                    <span className="block text-[13px] font-medium text-text-primary">
                                                        Laporan &amp; Strategi Hari Ini
                                                    </span>
                                                    <span className="block truncate text-[11px] text-text-muted">
                                                        {briefing.date_label}
                                                    </span>
                                                </span>
                                                <ArrowRight className="h-4 w-4 text-text-muted" />
                                            </button>
                                            <button
                                                type="button"
                                                disabled={refreshingBriefing}
                                                onClick={() =>
                                                    void refreshBriefingNow()
                                                }
                                                title="Perbarui laporan & strategi hari ini dengan data terbaru"
                                                aria-label="Perbarui laporan hari ini"
                                                className="inline-flex shrink-0 items-center justify-center rounded-lg border border-border-subtle px-2.5 text-navy hover:bg-surface-muted disabled:opacity-50"
                                            >
                                                <RotateCcw
                                                    className={`h-4 w-4 ${refreshingBriefing ? "animate-spin" : ""}`}
                                                />
                                            </button>
                                        </div>
                                        {briefingHistory.length > 1 && (
                                            <div className="flex flex-wrap items-center gap-1">
                                                <span className="text-[10px] font-medium text-text-muted">
                                                    Arsip:
                                                </span>
                                                {briefingHistory
                                                    .slice(1, 5)
                                                    .map((item) => (
                                                        <button
                                                            key={item.id}
                                                            type="button"
                                                            onClick={() =>
                                                                showBriefingItem(
                                                                    item,
                                                                )
                                                            }
                                                            className="rounded-md border border-border-subtle px-2 py-0.5 text-[10px] text-text-muted hover:border-navy hover:text-navy"
                                                        >
                                                            {item.date}
                                                        </button>
                                                    ))}
                                            </div>
                                        )}
                                    </div>
                                )}
                                <p className="mt-5 mb-2 text-[11px] font-medium text-text-muted">
                                    Coba tanyakan
                                </p>
                                <div className="flex flex-col items-start gap-1.5">
                                    {pageSuggestions.map((s) => (
                                        <SuggestionChip
                                            key={s}
                                            text={s}
                                            onPick={ask}
                                        />
                                    ))}
                                </div>
                            </div>
                        ) : (
                            messages.map((m) => (
                                <MessageView
                                    key={m.id}
                                    message={m}
                                    avatarUrl={avatarUrl}
                                    onActionUpdate={updateAction}
                                    onReport={(text) => setReportDraft(text)}
                                />
                            ))
                        )}

                        {busy && (
                            <div
                                className="flex items-center gap-1.5 py-1 text-text-muted"
                                aria-live="polite"
                            >
                                <AssistantAvatar
                                    url={avatarUrl}
                                    size={24}
                                    className="mr-1.5"
                                />
                                <span className="sr-only">
                                    Sedang membaca data
                                </span>
                                {[0, 1, 2].map((i) => (
                                    <span
                                        key={i}
                                        className="h-1.5 w-1.5 animate-bounce rounded-full bg-text-muted/60"
                                        style={{
                                            animationDelay: `${i * 120}ms`,
                                        }}
                                    />
                                ))}
                            </div>
                        )}

                        {!busy &&
                            messages.length > 0 &&
                            followUps.length > 0 && (
                                <div className="flex flex-wrap gap-1.5 pt-1 pl-8">
                                    {followUps.map((s) => (
                                        <SuggestionChip
                                            key={s}
                                            text={s}
                                            onPick={ask}
                                        />
                                    ))}
                                </div>
                            )}
                    </div>

                    {/* Input */}
                    <form
                        onSubmit={(e) => {
                            e.preventDefault();
                            void ask(input);
                        }}
                        className="pb-safe shrink-0 border-t border-border-subtle bg-surface p-3"
                    >
                        {reportDraft !== null && (
                            <div className="mb-2.5 rounded-xl border border-amber-200 bg-amber-50/70 p-2.5">
                                <p className="flex items-center gap-1.5 text-[12px] font-semibold text-amber-900">
                                    <LifeBuoy className="h-3.5 w-3.5" /> Hubungi
                                    Admin
                                </p>
                                <p className="mt-0.5 text-[11px] text-amber-900/80">
                                    Ceritakan masalahnya. Percakapan terakhir
                                    ikut terkirim agar Admin bisa memeriksa.
                                </p>
                                <textarea
                                    value={reportDraft}
                                    onChange={(e) =>
                                        setReportDraft(e.target.value)
                                    }
                                    rows={2}
                                    maxLength={2000}
                                    autoFocus
                                    placeholder="Contoh: jawaban omzet tidak sesuai dengan laporan."
                                    aria-label="Pesan untuk Admin"
                                    className="mt-2 w-full resize-none rounded-lg border border-amber-200 bg-surface px-2.5 py-1.5 text-[13px] outline-none focus:border-amber-400"
                                />
                                <div className="mt-1.5 flex justify-end gap-1.5">
                                    <button
                                        type="button"
                                        onClick={() => setReportDraft(null)}
                                        className="h-8 rounded-lg px-3 text-[12px] font-medium text-text-muted hover:bg-surface"
                                    >
                                        Batal
                                    </button>
                                    <button
                                        type="button"
                                        onClick={() => void sendReport()}
                                        disabled={
                                            reportBusy ||
                                            reportDraft.trim() === ""
                                        }
                                        className="h-8 rounded-lg bg-navy px-3 text-[12px] font-medium text-white hover:bg-navy-hover disabled:opacity-40"
                                    >
                                        {reportBusy
                                            ? "Mengirim…"
                                            : "Kirim ke Admin"}
                                    </button>
                                </div>
                            </div>
                        )}

                        {(attachments.length > 0 || uploading > 0) && (
                            <div className="mb-2 flex flex-wrap gap-1.5">
                                {attachments.map((f) => (
                                    <span
                                        key={f.id}
                                        className="inline-flex max-w-full items-center gap-1.5 rounded-lg border border-border-subtle bg-surface-muted/60 py-1 pr-1 pl-2 text-[12px] text-text-primary"
                                    >
                                        <FileIcon
                                            mime={f.mime}
                                            name={f.name}
                                            className="h-3.5 w-3.5 shrink-0 text-navy"
                                        />
                                        <span className="max-w-[160px] truncate">
                                            {f.name}
                                        </span>
                                        <button
                                            type="button"
                                            onClick={() =>
                                                setAttachments((a) =>
                                                    a.filter(
                                                        (x) => x.id !== f.id,
                                                    ),
                                                )
                                            }
                                            aria-label={`Hapus lampiran ${f.name}`}
                                            className="inline-flex h-5 w-5 items-center justify-center rounded text-text-muted hover:bg-surface hover:text-text-primary"
                                        >
                                            <X className="h-3 w-3" />
                                        </button>
                                    </span>
                                ))}
                                {uploading > 0 && (
                                    <span className="inline-flex items-center gap-1.5 rounded-lg border border-dashed border-border-subtle px-2 py-1 text-[12px] text-text-muted">
                                        <Loader2 className="h-3.5 w-3.5 animate-spin" />{" "}
                                        Mengunggah…
                                    </span>
                                )}
                            </div>
                        )}

                        <div className="flex items-end gap-2 rounded-xl border border-border-subtle bg-surface-muted/50 p-1.5 pl-1.5 focus-within:border-navy/40 focus-within:bg-surface">
                            <input
                                ref={fileRef}
                                type="file"
                                multiple
                                accept={ACCEPT}
                                className="hidden"
                                onChange={(e) => void upload(e.target.files)}
                            />
                            <button
                                type="button"
                                onClick={() => fileRef.current?.click()}
                                disabled={attachments.length >= MAX_ATTACHMENTS}
                                title="Lampirkan foto atau dokumen (maks. 10 MB)"
                                aria-label="Lampirkan file"
                                className="inline-flex h-8 w-8 shrink-0 items-center justify-center rounded-lg text-text-muted hover:bg-surface hover:text-text-primary disabled:opacity-35"
                            >
                                <Paperclip className="h-4 w-4" />
                            </button>
                            <textarea
                                ref={inputRef}
                                value={input}
                                rows={1}
                                maxLength={500}
                                onChange={(e) => {
                                    setInput(e.target.value);
                                    e.target.style.height = "auto";
                                    e.target.style.height = `${Math.min(e.target.scrollHeight, 112)}px`;
                                }}
                                onKeyDown={(e) => {
                                    if (
                                        e.key === "Enter" &&
                                        !e.shiftKey &&
                                        !e.nativeEvent.isComposing
                                    ) {
                                        e.preventDefault();
                                        void ask(input);
                                    }
                                }}
                                placeholder="Tanya, minta file, atau kirim NOT…"
                                aria-label="Pertanyaan untuk asisten"
                                className="max-h-28 min-h-8 flex-1 resize-none bg-transparent py-1.5 text-[14px] text-text-primary outline-none placeholder:text-text-muted/80 focus-visible:shadow-none"
                            />
                            <button
                                type="submit"
                                disabled={
                                    busy ||
                                    uploading > 0 ||
                                    (input.trim() === "" &&
                                        attachments.length === 0)
                                }
                                aria-label="Kirim"
                                className="inline-flex h-8 w-8 shrink-0 items-center justify-center rounded-lg bg-navy text-white transition-opacity hover:bg-navy-hover disabled:opacity-35"
                            >
                                <ArrowUp className="h-4 w-4" />
                            </button>
                        </div>
                        <p className="mt-1.5 hidden text-center text-[11px] text-text-muted md:block">
                            Enter untuk kirim · Shift + Enter baris baru · Ctrl
                            + J buka/tutup
                        </p>
                    </form>
                </div>
            )}
        </>
    );
}

/* ------------------------------------------------------------------ */
/* Pesan                                                               */
/* ------------------------------------------------------------------ */

function MessageView({
    message,
    avatarUrl,
    onActionUpdate,
    onReport,
}: {
    message: Message;
    avatarUrl: string | null;
    onActionUpdate: (a: ActionBlock) => void;
    onReport: (text: string) => void;
}) {
    if (message.role === "user") {
        return (
            <div className="flex flex-col items-end gap-1.5">
                {message.files?.map((f) => (
                    <div key={f.id} className="w-[85%] max-w-[280px]">
                        <FileCard file={f} compact />
                    </div>
                ))}
                <p className="max-w-[85%] rounded-2xl rounded-br-md bg-navy px-3.5 py-2 text-[13px] leading-relaxed whitespace-pre-wrap text-white">
                    {message.text}
                </p>
            </div>
        );
    }

    if (message.role === "error") {
        return (
            <div className="rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-[13px] text-red-800">
                <p>{message.text}</p>
                <button
                    type="button"
                    onClick={() => onReport(`Asisten error: ${message.text}`)}
                    className="mt-1.5 inline-flex items-center gap-1 text-[12px] font-medium text-red-900 underline-offset-2 hover:underline"
                >
                    <LifeBuoy className="h-3.5 w-3.5" /> Laporkan ke Admin
                </button>
            </div>
        );
    }

    return (
        <div className="flex gap-2">
            <AssistantAvatar url={avatarUrl} size={24} className="mt-0.5" />
            <div className="min-w-0 flex-1 space-y-3">
                {message.kind === "briefing" && (
                    <p className="flex items-center gap-1.5 text-[11px] font-medium text-text-muted">
                        <CalendarCheck className="h-3.5 w-3.5 text-navy" />
                        Update harian · {message.dateLabel}
                    </p>
                )}
                {message.kind === "admin_reply" && (
                    <p className="flex items-center gap-1.5 text-[11px] font-semibold text-emerald-700">
                        <ShieldCheck className="h-3.5 w-3.5" />
                        Balasan Administrator
                    </p>
                )}
                <RichText text={message.reply} />
                {message.blocks.map((b, i) =>
                    b.type === "action" ? (
                        <ActionCard
                            key={b.id}
                            action={b}
                            onUpdate={onActionUpdate}
                        />
                    ) : b.type === "file" ? (
                        <FileCard key={b.id} file={b} />
                    ) : (
                        <BlockView key={i} block={b} />
                    ),
                )}
                {message.link && (
                    <Link
                        href={message.link.href}
                        className="inline-flex items-center gap-1 text-[13px] font-medium text-navy hover:underline"
                    >
                        {message.link.label}
                        <ArrowRight className="h-3.5 w-3.5" />
                    </Link>
                )}
                {message.notice && (
                    <p className="text-[11px] text-text-muted">
                        {message.notice}{" "}
                        <button
                            type="button"
                            onClick={() =>
                                onReport(`Catatan asisten: ${message.notice}`)
                            }
                            className="font-medium text-navy hover:underline"
                        >
                            Hubungi Admin
                        </button>
                    </p>
                )}
            </div>
        </div>
    );
}

/* ------------------------------------------------------------------ */
/* File & kartu ACC                                                    */
/* ------------------------------------------------------------------ */

function FileIcon({
    mime,
    name,
    className,
}: {
    mime: string | null;
    name: string;
    className?: string;
}) {
    const ext = name.split(".").pop()?.toLowerCase() ?? "";
    if (mime?.startsWith("image/")) return <FileImage className={className} />;
    if (["xlsx", "xls", "csv"].includes(ext))
        return <FileSpreadsheet className={className} />;
    return <FileText className={className} />;
}

function formatSize(bytes: number) {
    if (bytes < 1024) return `${bytes} B`;
    if (bytes < 1024 * 1024) return `${Math.round(bytes / 1024)} KB`;
    return `${(bytes / 1024 / 1024).toLocaleString("id-ID", { maximumFractionDigits: 1 })} MB`;
}

function FileCard({
    file,
    compact = false,
}: {
    file: FileBlock;
    compact?: boolean;
}) {
    const isImage = file.mime?.startsWith("image/") ?? false;
    const ext = file.name.split(".").pop()?.toUpperCase() ?? "";
    const download = `${file.url}${file.url.includes("?") ? "&" : "?"}download=1`;

    return (
        <div className="overflow-hidden rounded-lg border border-border-subtle bg-surface">
            {isImage && (
                <a
                    href={file.url}
                    target="_blank"
                    rel="noreferrer"
                    className="block bg-surface-muted"
                >
                    <img
                        src={file.url}
                        alt={file.name}
                        className={`w-full object-cover ${compact ? "max-h-32" : "max-h-48"}`}
                    />
                </a>
            )}
            <div className="flex items-center gap-2.5 px-3 py-2">
                {!isImage && (
                    <span
                        className={`inline-flex h-9 w-9 shrink-0 items-center justify-center rounded-lg ${
                            ["XLSX", "XLS", "CSV"].includes(ext)
                                ? "bg-emerald-50 text-emerald-700"
                                : "bg-navy/[0.07] text-navy"
                        }`}
                    >
                        <FileIcon
                            mime={file.mime}
                            name={file.name}
                            className="h-[18px] w-[18px]"
                        />
                    </span>
                )}
                <div className="min-w-0 flex-1">
                    <p className="truncate text-[13px] font-medium text-text-primary">
                        {file.name}
                    </p>
                    <p className="text-[11px] text-text-muted">
                        {ext} · {formatSize(file.size)}
                        {file.kind === "generated" && " · dibuat asisten"}
                    </p>
                </div>
                <a
                    href={download}
                    title="Unduh"
                    aria-label={`Unduh ${file.name}`}
                    className="inline-flex h-8 shrink-0 items-center gap-1 rounded-lg border border-border-subtle px-2.5 text-[12px] font-medium text-text-primary hover:bg-surface-muted"
                >
                    <Download className="h-3.5 w-3.5" />
                    {!compact && "Unduh"}
                </a>
            </div>
        </div>
    );
}

const statusBadge: Record<ActionStatus, { label: string; cls: string }> = {
    pending: { label: "Menunggu ACC", cls: "bg-amber-50 text-amber-800" },
    approved: { label: "Sudah di-ACC", cls: "bg-emerald-50 text-emerald-700" },
    cancelled: { label: "Dibatalkan", cls: "bg-surface-muted text-text-muted" },
    failed: { label: "Gagal", cls: "bg-red-50 text-red-700" },
    expired: { label: "Kedaluwarsa", cls: "bg-surface-muted text-text-muted" },
};

function ActionCard({
    action,
    onUpdate,
}: {
    action: ActionBlock;
    onUpdate: (a: ActionBlock) => void;
}) {
    const [busy, setBusy] = useState<"approve" | "cancel" | null>(null);
    const [error, setError] = useState<string | null>(null);
    const pending = action.status === "pending";

    const run = async (op: "approve" | "cancel") => {
        setBusy(op);
        setError(null);
        try {
            const res = await fetch(`/assistant/actions/${action.id}/${op}`, {
                method: "POST",
                headers: {
                    Accept: "application/json",
                    "X-Requested-With": "XMLHttpRequest",
                    "X-XSRF-TOKEN": readXsrf(),
                },
            });
            const data = await res.json().catch(() => null);
            if (!res.ok) {
                setError(
                    res.status === 403
                        ? "Anda tidak berhak menjalankan usulan ini."
                        : res.status === 409
                          ? "Usulan ini sudah diproses sebelumnya."
                          : res.status === 419
                            ? "Sesi login berakhir. Muat ulang halaman."
                            : (data?.message ?? "Gagal memproses. Coba lagi."),
                );
                return;
            }
            onUpdate(data.action as ActionBlock);
        } catch {
            setError("Koneksi terputus. Coba lagi.");
        } finally {
            setBusy(null);
        }
    };

    return (
        <div
            className={`overflow-hidden rounded-lg border bg-surface ${pending ? "border-navy/30 shadow-xs" : "border-border-subtle"}`}
        >
            <div className="flex items-start justify-between gap-2 border-b border-border-subtle bg-surface-muted/50 px-3 py-2">
                <p className="min-w-0 text-[13px] font-semibold text-text-primary">
                    {action.title}
                </p>
                {pending ? (
                    <span className="shrink-0 rounded-md bg-amber-50 px-1.5 py-0.5 text-[10px] font-semibold text-amber-800">
                        Menunggu ACC
                    </span>
                ) : (
                    <span
                        className={`shrink-0 rounded-md px-1.5 py-0.5 text-[10px] font-semibold ${statusBadge[action.status].cls}`}
                    >
                        {statusBadge[action.status].label}
                    </span>
                )}
            </div>

            <dl className="space-y-1.5 px-3 py-2.5 text-[12px]">
                {action.fields.map((f) => (
                    <div
                        key={f.label}
                        className="grid grid-cols-[84px_1fr] gap-2"
                    >
                        <dt className="text-text-muted">{f.label}</dt>
                        <dd className="whitespace-pre-line text-text-primary">
                            {f.value}
                        </dd>
                    </div>
                ))}
                {action.files.length > 0 && (
                    <div className="grid grid-cols-[84px_1fr] gap-2">
                        <dt className="text-text-muted">Lampiran</dt>
                        <dd className="space-y-1">
                            {action.files.map((f) => (
                                <a
                                    key={f.id}
                                    href={`/assistant/files/${f.id}?download=1`}
                                    className="flex items-center gap-1.5 text-navy hover:underline"
                                >
                                    <FileIcon
                                        mime={null}
                                        name={f.name}
                                        className="h-3.5 w-3.5 shrink-0"
                                    />
                                    <span className="truncate">{f.name}</span>
                                </a>
                            ))}
                        </dd>
                    </div>
                )}
            </dl>

            {pending ? (
                <div className="flex items-center justify-end gap-1.5 border-t border-border-subtle px-3 py-2">
                    <button
                        type="button"
                        onClick={() => void run("cancel")}
                        disabled={busy !== null}
                        className="h-8 rounded-lg px-3 text-[12px] font-medium text-text-muted hover:bg-surface-muted hover:text-text-primary disabled:opacity-40"
                    >
                        {busy === "cancel" ? "Membatalkan…" : "Batal"}
                    </button>
                    <button
                        type="button"
                        onClick={() => void run("approve")}
                        disabled={busy !== null}
                        className="inline-flex h-8 items-center gap-1.5 rounded-lg bg-emerald-600 px-3.5 text-[12px] font-semibold text-white hover:bg-emerald-700 disabled:opacity-50"
                    >
                        {busy === "approve" ? (
                            <Loader2 className="h-3.5 w-3.5 animate-spin" />
                        ) : (
                            <Check className="h-3.5 w-3.5" />
                        )}
                        {action.approve_label}
                    </button>
                </div>
            ) : (
                action.result?.message && (
                    <div className="flex flex-wrap items-center justify-between gap-2 border-t border-border-subtle px-3 py-2 text-[12px]">
                        <span
                            className={
                                action.status === "failed"
                                    ? "text-red-700"
                                    : "text-text-muted"
                            }
                        >
                            {action.result.message}
                        </span>
                        {action.status === "approved" && action.result.link && (
                            <Link
                                href={action.result.link}
                                className="inline-flex items-center gap-1 font-medium text-navy hover:underline"
                            >
                                Buka <ArrowRight className="h-3.5 w-3.5" />
                            </Link>
                        )}
                    </div>
                )
            )}
            {pending && (
                <p className="border-t border-border-subtle bg-surface-muted/40 px-3 py-1.5 text-[10.5px] text-text-muted">
                    Belum ada data yang berubah. Tindakan dijalankan hanya
                    setelah Anda menekan ACC.
                </p>
            )}
            {error && (
                <p className="border-t border-red-100 bg-red-50 px-3 py-1.5 text-[12px] text-red-700">
                    {error}
                </p>
            )}
        </div>
    );
}

/** Markdown minimal: **tebal**, *miring*, baris baru, butir "• ". */
function RichText({ text }: { text: string }) {
    const paragraphs = text.split(/\n{2,}/);
    return (
        <div className="space-y-2 text-[13px] leading-relaxed text-text-primary">
            {paragraphs.map((p, i) => (
                <p key={i}>
                    {p.split("\n").map((line, j, arr) => (
                        <Fragment key={j}>
                            {inline(line)}
                            {j < arr.length - 1 && <br />}
                        </Fragment>
                    ))}
                </p>
            ))}
        </div>
    );
}

function inline(line: string) {
    const parts = line.split(/(\*\*[^*]+\*\*|\*[^*]+\*)/g);
    return parts.map((part, i) => {
        if (part.startsWith("**") && part.endsWith("**")) {
            return (
                <strong key={i} className="font-semibold">
                    {part.slice(2, -2)}
                </strong>
            );
        }
        if (part.startsWith("*") && part.endsWith("*") && part.length > 2) {
            return <em key={i}>{part.slice(1, -1)}</em>;
        }
        return <Fragment key={i}>{part}</Fragment>;
    });
}

function SuggestionChip({
    text,
    onPick,
}: {
    text: string;
    onPick: (t: string) => void;
}) {
    return (
        <button
            type="button"
            onClick={() => onPick(text)}
            className="rounded-full border border-border-subtle bg-surface px-3 py-1.5 text-left text-[12px] text-text-primary transition-colors hover:border-navy/30 hover:bg-surface-muted"
        >
            {text}
        </button>
    );
}

/* ------------------------------------------------------------------ */
/* Blok data & diagram                                                 */
/* ------------------------------------------------------------------ */

const toneText: Record<string, string> = {
    danger: "text-danger",
    warning: "text-amber-700",
    positive: "text-emerald-700",
    info: "text-navy",
};

function formatValue(v: number, unit?: string) {
    if (unit === "rp") return formatRupiahCompact(v);
    const n = Number.isInteger(v)
        ? v.toLocaleString("id-ID")
        : v.toLocaleString("id-ID", { maximumFractionDigits: 2 });
    return unit ? `${n} ${unit}` : n;
}

function BlockShell({
    title,
    children,
}: {
    title?: string;
    children: React.ReactNode;
}) {
    return (
        <div className="rounded-lg border border-border-subtle bg-surface p-3">
            {title && (
                <p className="mb-2.5 text-[12px] font-medium text-text-muted">
                    {title}
                </p>
            )}
            {children}
        </div>
    );
}

function BlockView({ block }: { block: Block }) {
    switch (block.type) {
        case "stats":
            return (
                <div className="grid grid-cols-2 gap-px overflow-hidden rounded-lg border border-border-subtle bg-border-subtle">
                    {block.items.map((s, i) => (
                        <div
                            key={s.label}
                            className={`bg-surface px-3 py-2.5 ${i === block.items.length - 1 && block.items.length % 2 === 1 ? "col-span-2" : ""}`}
                        >
                            <p className="text-[11px] text-text-muted">
                                {s.label}
                            </p>
                            <p
                                className={`mt-0.5 text-[15px] font-semibold tabular-nums ${s.tone ? (toneText[s.tone] ?? "text-text-primary") : "text-text-primary"}`}
                            >
                                {s.value}
                            </p>
                            {s.hint && (
                                <p className="mt-0.5 text-[11px] text-text-muted">
                                    {s.hint}
                                </p>
                            )}
                        </div>
                    ))}
                </div>
            );

        case "file":
            return <FileCard file={block} />;

        case "action":
            return null;

        case "bar":
            return <BarChart block={block} />;

        case "line":
            return <LineChart block={block} />;

        case "table":
            return (
                <BlockShell title={block.title}>
                    <div className="-mx-3 overflow-x-auto px-3">
                        <table className="w-full text-[12px] tabular-nums">
                            <thead>
                                <tr className="text-left text-text-muted">
                                    {block.columns.map((c, i) => (
                                        <th
                                            key={c}
                                            className={`pb-1.5 font-medium whitespace-nowrap ${i > 0 ? "pl-3 text-right" : ""}`}
                                        >
                                            {c}
                                        </th>
                                    ))}
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-border-subtle">
                                {block.rows.map((r, i) => (
                                    <tr key={i}>
                                        {r.map((cell, j) => (
                                            <td
                                                key={j}
                                                className={`py-1.5 align-top ${j === 0 ? "max-w-[160px] text-text-primary" : "pl-3 text-right whitespace-nowrap text-text-primary"}`}
                                            >
                                                {cell}
                                            </td>
                                        ))}
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                </BlockShell>
            );

        case "list":
            return (
                <BlockShell title={block.title}>
                    <ul className="space-y-2">
                        {block.items.map((it, i) => (
                            <li
                                key={i}
                                className="flex gap-2 text-[12px] leading-relaxed text-text-primary"
                            >
                                <span
                                    className={`mt-1.5 h-1.5 w-1.5 shrink-0 rounded-full ${
                                        it.tone === "warning" ||
                                        it.tone === "danger"
                                            ? "bg-amber-500"
                                            : it.tone === "positive"
                                              ? "bg-emerald-500"
                                              : "bg-navy/40"
                                    }`}
                                />
                                {it.text}
                            </li>
                        ))}
                    </ul>
                </BlockShell>
            );
    }
}

function BarChart({ block }: { block: Extract<Block, { type: "bar" }> }) {
    const max = Math.max(1, ...block.items.map((i) => Math.abs(i.value)));
    return (
        <BlockShell title={block.title}>
            <ul className="space-y-2">
                {block.items.map((it) => {
                    const color =
                        it.color ??
                        (it.tone === "danger"
                            ? "#b42318"
                            : it.tone === "warning"
                              ? "#d97706"
                              : it.value < 0
                                ? "#b42318"
                                : "#2c3b7e");
                    return (
                        <li key={it.label}>
                            <div className="flex items-baseline justify-between gap-3 text-[12px]">
                                <span className="truncate text-text-primary">
                                    {it.label}
                                </span>
                                <span className="shrink-0 font-medium text-text-primary tabular-nums">
                                    {block.unit === "rp"
                                        ? formatRupiah(it.value)
                                        : formatValue(it.value)}
                                </span>
                            </div>
                            <div className="mt-1 h-1.5 overflow-hidden rounded-full bg-surface-muted">
                                <div
                                    className="h-full rounded-full"
                                    style={{
                                        width: `${Math.max(it.value === 0 ? 0 : 2, (Math.abs(it.value) / max) * 100)}%`,
                                        backgroundColor: color,
                                    }}
                                />
                            </div>
                        </li>
                    );
                })}
            </ul>
        </BlockShell>
    );
}

function LineChart({ block }: { block: Extract<Block, { type: "line" }> }) {
    const W = 360;
    const H = 120;
    const PAD_Y = 10;
    const pts = block.points;
    const max = Math.max(1, ...pts.map((p) => p.value));
    const total = pts.reduce((a, p) => a + p.value, 0);
    const peak = pts.reduce((a, p) => (p.value > a.value ? p : a), pts[0]);

    const coords = useMemo(
        () =>
            pts.map((p, i) => ({
                x: pts.length === 1 ? W / 2 : (i / (pts.length - 1)) * W,
                y: H - PAD_Y - (p.value / max) * (H - PAD_Y * 2),
            })),
        [pts, max],
    );

    const path = coords
        .map(
            (c, i) =>
                `${i === 0 ? "M" : "L"}${c.x.toFixed(1)},${c.y.toFixed(1)}`,
        )
        .join(" ");
    const area = `${path} L${W},${H} L0,${H} Z`;

    return (
        <BlockShell title={block.title}>
            <div className="mb-2 flex items-baseline justify-between text-[11px] text-text-muted">
                <span>
                    Total{" "}
                    <strong className="font-semibold text-text-primary tabular-nums">
                        {formatValue(total, block.unit)}
                    </strong>
                </span>
                {peak && peak.value > 0 && (
                    <span>
                        Tertinggi {peak.label} ({formatValue(peak.value)})
                    </span>
                )}
            </div>
            <svg
                viewBox={`0 0 ${W} ${H}`}
                className="h-28 w-full overflow-visible"
                preserveAspectRatio="none"
                role="img"
                aria-label={block.title}
            >
                <defs>
                    <linearGradient id="asst-area" x1="0" x2="0" y1="0" y2="1">
                        <stop
                            offset="0%"
                            stopColor="#2c3b7e"
                            stopOpacity="0.16"
                        />
                        <stop
                            offset="100%"
                            stopColor="#2c3b7e"
                            stopOpacity="0"
                        />
                    </linearGradient>
                </defs>
                {[0.25, 0.5, 0.75].map((g) => (
                    <line
                        key={g}
                        x1="0"
                        x2={W}
                        y1={H * g}
                        y2={H * g}
                        stroke="#e2e5eb"
                        strokeDasharray="3 4"
                        vectorEffect="non-scaling-stroke"
                    />
                ))}
                <path d={area} fill="url(#asst-area)" />
                <path
                    d={path}
                    fill="none"
                    stroke="#2c3b7e"
                    strokeWidth="2"
                    strokeLinejoin="round"
                    vectorEffect="non-scaling-stroke"
                />
                {pts.length <= 24 &&
                    coords.map((c, i) =>
                        pts[i].value > 0 ? (
                            <circle
                                key={i}
                                cx={c.x}
                                cy={c.y}
                                r="2.5"
                                fill="#fff"
                                stroke="#2c3b7e"
                                strokeWidth="1.5"
                                vectorEffect="non-scaling-stroke"
                            />
                        ) : null,
                    )}
            </svg>
            <div className="mt-1 flex justify-between text-[11px] text-text-muted tabular-nums">
                <span>{pts[0]?.label}</span>
                {pts.length > 2 && (
                    <span>{pts[Math.floor(pts.length / 2)]?.label}</span>
                )}
                <span>{pts[pts.length - 1]?.label}</span>
            </div>
        </BlockShell>
    );
}

/* ------------------------------------------------------------------ */

function uid() {
    return Math.random().toString(36).slice(2, 10);
}

function readXsrf(): string {
    const m = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);
    return m ? decodeURIComponent(m[1]) : "";
}
