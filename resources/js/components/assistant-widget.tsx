import { Link } from "@inertiajs/react";
import {
    AlertTriangle,
    ArrowRight,
    ArrowUp,
    Calculator,
    CalendarCheck,
    Check,
    Copy,
    Download,
    FileImage,
    FileSpreadsheet,
    FileText,
    History,
    Package,
    Radio,
    LifeBuoy,
    Loader2,
    Maximize2,
    Minimize2,
    Paperclip,
    RotateCcw,
    ShieldCheck,
    Sparkles,
    TrendingUp,
    X,
} from "lucide-react";
import { useCallback, useEffect, useRef, useState } from "react";
import { AssistantAvatar } from "@/components/assistant-avatar";
import { AssistantBotMessage } from "@/components/not/assistant-bot-message";
import { VoiceInputButton } from "@/components/voice-input-button";
import { useModalBehavior } from "@/hooks/use-modal-behavior";
import {
    PULSE_BRIEFING_EVENT,
    PULSE_NOT_EVENT,
} from "@/hooks/use-realtime-pulse";
import {
    safeLocalGet,
    safeLocalSet,
    safeSessionGet,
    safeSessionSet,
} from "@/lib/safe-storage";
import {
    AssistantBlockView,
    AssistantRichText,
    engineLabel,
    formatShortDate,
    formatTimeWib,
    OPEN_ASSISTANT_EVENT,
    stripLeadingEmojis,
} from "@/components/assistant-blocks";
import type {
    ActionBlock,
    ActionStatus,
    Block,
    Briefing,
    FileBlock,
    OpenAssistantDetail,
} from "@/components/assistant-blocks";

/* ------------------------------------------------------------------ */
/* Tipe jawaban (sama dengan App\Services\AssistantService)            */
/* ------------------------------------------------------------------ */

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

type AdminReply = {
    id: number;
    message: string;
    reply: string;
    resolved_at: string | null;
};

type LiveContentFeedItem = {
    id: number;
    kind: string;
    label: string;
    title: string;
    body: string;
    created_at: string | null;
    time_label: string | null;
};

type Message =
    | { id: string; role: "user"; text: string; files?: FileBlock[] }
    | ({
          id: string;
          role: "assistant";
          kind?: "briefing" | "admin_reply" | "live_content_update";
          dateLabel?: string;
          updatedAt?: string | null;
      } & AssistantReply)
    | { id: string; role: "error"; text: string };

const MAX_ATTACHMENTS = 5;
/** Batas panjang pesan, sama dengan batas di server. */
const MAX_MESSAGE = 8000;
const ACCEPT = ".jpg,.jpeg,.png,.webp,.pdf,.doc,.docx,.xls,.xlsx,.csv,.txt";

type Stored = { messages: Message[]; context: Record<string, unknown> };

const MAX_STORED = 40;

/** Pintasan kemampuan utama di layar pembuka per peran (angka uang disaring ketat di server). */
function capabilitiesForRole(role?: string) {
    if (role === "administrator") {
        return [
            {
                icon: ShieldCheck,
                title: "Kesehatan API",
                desc: "Status koneksi 12 platform dan gangguan",
                prompt: "Status koneksi dan antisipasi gangguan API",
            },
            {
                icon: TrendingUp,
                title: "Kuota Token AI",
                desc: "Pemakaian token dan proyeksi bulanan",
                prompt: "Analisis pemakaian token AI dan proyeksi kuota",
            },
            {
                icon: AlertTriangle,
                title: "Audit Keamanan",
                desc: "Login gagal 24 jam dan aktivitas akun",
                prompt: "Audit keamanan dan login gagal 24 jam",
            },
            {
                icon: CalendarCheck,
                title: "Jadwal Sistem",
                desc: "Sinkron otomatis dan notifikasi harian",
                prompt: "Cek jadwal notifikasi harian",
            },
        ] as const;
    }

    if (role === "owner") {
        return [
            {
                icon: TrendingUp,
                title: "Hub Semua Platform",
                desc: "Website, TikTok, Shopee, Meta, dan Agen AI + diagram",
                prompt: "Bandingkan seluruh platform (Website, TikTok, Shopee, Meta) beserta diagram",
            },
            {
                icon: AlertTriangle,
                title: "Radar Anomali",
                desc: "Cek bocor margin, retur, dan stok kritis",
                prompt: "Cek radar anomali dan kebocoran margin hari ini",
            },
            {
                icon: Calculator,
                title: "Promo Bertingkat",
                desc: "Hitung K1/K2 Beli 2+1 vs Beli 3+2 dan batas diskon",
                prompt: "Simulasi promo bertingkat Beli 2 Gratis 1 vs Beli 3 Gratis 2",
            },
            {
                icon: FileText,
                title: "Rapat Mingguan",
                desc: "Ringkasan 7 hari dan file Word siap unduh",
                prompt: "Buatkan paket bahan rapat mingguan dalam Word",
            },
        ] as const;
    }

    return [
        {
            icon: TrendingUp,
            title: "Hub Semua Platform",
            desc: "Performa lintas kanal, Meta, dan Agen AI + diagram",
            prompt: "Bandingkan seluruh platform (Website, TikTok, Shopee, Meta) beserta diagram",
        },
        {
            icon: AlertTriangle,
            title: "Radar Anomali",
            desc: "Paket terhambat, stok kritis, dan video 0 order",
            prompt: "Cek radar anomali operasional hari ini",
        },
        {
            icon: Radio,
            title: "Formula Menang",
            desc: "Jam beli WIB, host LIVE, dan hook konten",
            prompt: "Analisis formula menang jam beli WIB, host LIVE, dan pilar konten",
        },
        {
            icon: FileText,
            title: "Rapat Mingguan",
            desc: "Ringkasan 7 hari dan file Word siap unduh",
            prompt: "Buatkan paket bahan rapat mingguan dalam Word",
        },
    ] as const;
}

const LOADING_PHASES = [
    "Membaca data terbaru dari database…",
    "Menganalisis metrik dan tren penjualan…",
    "Menyusun ringkasan dan strategi prioritas…",
];

/* ------------------------------------------------------------------ */
/* Widget                                                              */
/* ------------------------------------------------------------------ */

export function AssistantWidget({
    userId,
    firstName,
    userRole,
    currentUrl,
    assistantName = "Asisten Junso",
    avatarUrl = null,
    aiEnabled = false,
}: {
    userId: number;
    firstName: string;
    userRole?: string;
    currentUrl: string;
    assistantName?: string;
    avatarUrl?: string | null;
    aiEnabled?: boolean;
}) {
    const capabilities = capabilitiesForRole(userRole);
    const storageKey = `junso.assistant.v1.${userId}`;
    const seenKey = `junso.assistant.briefing.${userId}`;
    const feedSeenKey = `junso.assistant.feed.${userId}`;
    const expandKey = `junso.assistant.fullscreen.${userId}`;
    const [open, setOpen] = useState(false);
    // HP: tombol asisten bersembunyi saat halaman atau panel chat digulir ke bawah agar tidak menutupi isi,
    // dan muncul lagi saat digulir ke atas (capture phase agar bekerja juga di ruang kerja overflow-hidden).
    const [fabTucked, setFabTucked] = useState(false);
    useEffect(() => {
        const lastByTarget = new WeakMap<EventTarget, number>();
        let lastWindowY = window.scrollY;
        const onScroll = (ev: Event) => {
            const target = ev.target;
            if (target === document || target === window || !target) {
                const y = window.scrollY;
                if (Math.abs(y - lastWindowY) < 8) return;
                setFabTucked(y > lastWindowY && y > 120);
                lastWindowY = y;
                return;
            }
            if (target instanceof HTMLElement && target.scrollHeight > target.clientHeight + 80) {
                const y = target.scrollTop;
                const prev = lastByTarget.get(target) ?? 0;
                if (Math.abs(y - prev) < 8) return;
                setFabTucked(y > prev && y > 120);
                lastByTarget.set(target, y);
            }
        };
        window.addEventListener("scroll", onScroll, { passive: true, capture: true });
        return () => window.removeEventListener("scroll", onScroll, { capture: true });
    }, []);
    const [expanded, setExpanded] = useState(false);
    const [messages, setMessages] = useState<Message[]>([]);
    const [context, setContext] = useState<Record<string, unknown>>({});
    const [input, setInput] = useState("");
    const [busy, setBusy] = useState(false);
    const [loadingPhase, setLoadingPhase] = useState(0);
    const [pageSuggestions, setPageSuggestions] = useState<string[]>([]);
    const [pageLabel, setPageLabel] = useState<string>("Halaman Ini");
    const [suggestionsLoaded, setSuggestionsLoaded] = useState(false);
    const [briefingLoaded, setBriefingLoaded] = useState(false);
    const [briefing, setBriefing] = useState<Briefing | null>(null);
    const [briefingHistory, setBriefingHistory] = useState<Briefing[]>([]);
    const [liveContentFeed, setLiveContentFeed] = useState<
        LiveContentFeedItem[]
    >([]);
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

    useEffect(() => {
        if (!busy) {
            setLoadingPhase(0);
            return;
        }
        const timer = window.setInterval(() => {
            setLoadingPhase((p) => (p + 1) % LOADING_PHASES.length);
        }, 2800);
        return () => window.clearInterval(timer);
    }, [busy]);

    // Kunci scroll halaman belakang saat Fullscreen atau di mobile
    useEffect(() => {
        if (!open) return;
        const shouldLock =
            expanded || window.matchMedia("(max-width: 767px)").matches;
        if (!shouldLock) return;
        const prev = document.body.style.overflow;
        document.body.style.overflow = "hidden";
        return () => {
            document.body.style.overflow = prev;
        };
    }, [open, expanded]);

    // Update harian (otomatis cek ulang tiap 5 menit dan saat tab aktif, agar laporan 07:00 WIB besok otomatis masuk tanpa refresh).
    useEffect(() => {
        let active = true;
        const fetchBriefing = (signal?: AbortSignal) => {
            fetch("/assistant/briefing", {
                headers: { Accept: "application/json" },
                signal,
            })
                .then((r) => (r.ok ? r.json() : null))
                .then(
                    (
                        d: {
                            briefing: Briefing | null;
                            history?: Briefing[];
                            live_content_feed?: LiveContentFeedItem[];
                            admin_replies?: AdminReply[];
                        } | null,
                    ) => {
                        if (active) setBriefingLoaded(true);
                        if (!active || !d) return;
                        if (d.history && Array.isArray(d.history)) {
                            setBriefingHistory(d.history);
                        }
                        if (
                            d.live_content_feed &&
                            Array.isArray(d.live_content_feed)
                        ) {
                            const feed = d.live_content_feed;
                            setLiveContentFeed(feed);
                            if (feed.length > 0) {
                                const maxId = Math.max(
                                    ...feed.map((item) => item.id),
                                );
                                const savedRaw =
                                    window.localStorage.getItem(feedSeenKey);
                                const lastSeen = savedRaw
                                    ? Number(savedRaw)
                                    : null;
                                if (lastSeen !== null && Number.isFinite(lastSeen)) {
                                    const fresh = [...feed]
                                        .filter((item) => item.id > lastSeen)
                                        .sort((a, b) => a.id - b.id);
                                    if (fresh.length > 0) {
                                        setMessages((prev) => {
                                            const existingIds = new Set(
                                                prev.map((p) => p.id),
                                            );
                                            const toAdd = fresh
                                                .filter(
                                                    (item) =>
                                                        !existingIds.has(
                                                            `feed-${item.id}`,
                                                        ),
                                                )
                                                .map(
                                                    (item): Message => ({
                                                        id: `feed-${item.id}`,
                                                        role: "assistant",
                                                        kind: "live_content_update",
                                                        dateLabel:
                                                            item.time_label ??
                                                            item.label,
                                                        reply: item.body,
                                                        blocks: [],
                                                        suggestions: [
                                                            "Analisis performa konten semua platform (TikTok, IG, FB)",
                                                            "Analisis performa LIVE 30 hari",
                                                        ],
                                                        link: {
                                                            label: "Buka LIVE dan Konten",
                                                            href: "/live",
                                                        },
                                                        context: {},
                                                    }),
                                                );
                                            return toAdd.length > 0
                                                ? [...prev, ...toAdd]
                                                : prev;
                                        });
                                        setUnreadAdmin(true);
                                    }
                                }
                                safeLocalSet(
                                    feedSeenKey,
                                    String(maxId),
                                );
                            }
                        }
                        if (d.admin_replies?.length) {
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
                        if (!d.briefing) return;
                        setBriefing(d.briefing);
                        setBriefingSeen(
                            safeLocalGet(seenKey) ===
                                d.briefing.id,
                        );
                    },
                )
                .catch(() => {
                    if (active) setBriefingLoaded(true);
                });
        };

        const ctrl = new AbortController();
        fetchBriefing(ctrl.signal);

        const intervalId = window.setInterval(
            () => {
                if (!document.hidden) fetchBriefing();
            },
            60 * 1000,
        );

        const onVis = () => {
            if (!document.hidden) fetchBriefing();
        };
        const onRealtimePulse = () => {
            if (!document.hidden) fetchBriefing();
        };
        document.addEventListener("visibilitychange", onVis);
        window.addEventListener(PULSE_NOT_EVENT, onRealtimePulse);
        window.addEventListener(PULSE_BRIEFING_EVENT, onRealtimePulse);

        return () => {
            active = false;
            ctrl.abort();
            window.clearInterval(intervalId);
            document.removeEventListener("visibilitychange", onVis);
            window.removeEventListener(PULSE_NOT_EVENT, onRealtimePulse);
            window.removeEventListener(PULSE_BRIEFING_EVENT, onRealtimePulse);
        };
    }, [seenKey, feedSeenKey]);

    const [mobileVh, setMobileVh] = useState<number | null>(null);

    useEffect(() => {
        if (!open || typeof window === "undefined") {
            setMobileVh(null);
            return;
        }
        const vv = window.visualViewport;
        if (!vv) return;
        const sync = () => {
            const isMobile = window.innerWidth < 768;
            if (!isMobile) {
                setMobileVh(null);
                return;
            }
            const h = Math.round(vv.height);
            setMobileVh(h < window.innerHeight - 100 ? h : null);
        };
        sync();
        vv.addEventListener("resize", sync);
        window.addEventListener("resize", sync);
        return () => {
            vv.removeEventListener("resize", sync);
            window.removeEventListener("resize", sync);
        };
    }, [open]);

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
                    ).slice(0, MAX_MESSAGE),
                })),
        [messages],
    );

    const pushError = (text: string) =>
        setMessages((m) => [...m, { id: uid(), role: "error", text }]);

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
                                ? "Ukuran file terlalu besar. Maksimal 10 MB."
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
                    updatedAt: item.updated_at,
                    reply: item.reply,
                    blocks: item.blocks,
                    suggestions: item.suggestions,
                    context: {},
                    engine: item.engine,
                },
            ]);
            safeLocalSet(seenKey, item.id);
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
                credentials: "same-origin",
                headers: {
                    Accept: "application/json",
                    "X-Requested-With": "XMLHttpRequest",
                    "X-XSRF-TOKEN": readXsrf(),
                },
            });
            if (res.ok) {
                const d = (await res.json().catch(() => null)) as {
                    briefing?: Briefing | null;
                    history?: Briefing[];
                } | null;
                if (d?.history) setBriefingHistory(d.history);
                if (d?.briefing) {
                    setBriefing(d.briefing);
                    showBriefingItem(d.briefing);
                }
            }
        } catch {
            setMessages((m) => [
                ...m,
                {
                    id: uid(),
                    role: "error",
                    text: "Gagal memperbarui laporan harian. Periksa koneksi lalu coba lagi.",
                },
            ]);
        } finally {
            setRefreshingBriefing(false);
        }
    }, [refreshingBriefing, showBriefingItem]);

    useEffect(() => {
        if (open && briefing && !briefingSeen) showBriefing();
    }, [open, briefing, briefingSeen, showBriefing]);

    // Klik notifikasi laporan harian: tampilkan laporan terbaru begitu datanya siap.
    const [pendingLatestBriefing, setPendingLatestBriefing] = useState(false);
    useEffect(() => {
        if (!pendingLatestBriefing || !briefing) return;
        setPendingLatestBriefing(false);
        // Laporan yang belum dibaca sudah ditampilkan otomatis oleh efek di atas.
        if (briefingSeen) showBriefing();
    }, [pendingLatestBriefing, briefing, briefingSeen, showBriefing]);

    useEffect(() => {
        try {
            const raw = safeSessionGet(storageKey);
            if (raw) {
                const data = JSON.parse(raw) as Stored;
                const safeMessages = Array.isArray(data.messages)
                    ? data.messages.map((msg) =>
                          msg.role === "assistant"
                              ? {
                                    ...msg,
                                    blocks: Array.isArray(msg.blocks)
                                        ? msg.blocks
                                        : [],
                                    suggestions: Array.isArray(msg.suggestions)
                                        ? msg.suggestions
                                        : [],
                                }
                              : msg,
                      )
                    : [];
                setMessages(safeMessages);
                setContext(data.context ?? {});
            }
            setOpen(safeSessionGet(`${storageKey}.open`) === "1");
            const savedExpand = safeLocalGet(expandKey);
            setExpanded(savedExpand === "1");
        } catch {
            /* data rusak: abaikan */
        }
    }, [storageKey, expandKey]);

    useEffect(() => {
        try {
            safeSessionSet(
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
        safeSessionSet(`${storageKey}.open`, open ? "1" : "0");
        if (open && window.matchMedia("(min-width: 768px)").matches) {
            window.setTimeout(() => inputRef.current?.focus(), 60);
        }
    }, [open, storageKey]);

    const toggleExpanded = () => {
        setExpanded((prev) => {
            const next = !prev;
            safeLocalSet(expandKey, next ? "1" : "0");
            return next;
        });
    };

    useEffect(() => {
        if (!open) return;
        const ctrl = new AbortController();
        fetch(`/assistant/suggestions?page=${encodeURIComponent(currentUrl)}`, {
            headers: { Accept: "application/json" },
            signal: ctrl.signal,
        })
            .then((r) => (r.ok ? r.json() : null))
            .then((d: { suggestions?: string[]; page_label?: string } | null) => {
                if (!d) return;
                setPageSuggestions(d.suggestions ?? []);
                if (d.page_label) setPageLabel(d.page_label);
            })
            .catch(() => undefined)
            .finally(() => {
                if (!ctrl.signal.aborted) setSuggestionsLoaded(true);
            });
        return () => ctrl.abort();
    }, [open, currentUrl]);

    useEffect(() => {
        // Layar pembuka (belum ada pesan) tetap dari atas agar sapaan dan pintasan terlihat.
        const el = scrollRef.current;
        if (!el) return;
        el.scrollTo({
            top: messages.length === 0 && !busy ? 0 : el.scrollHeight,
            behavior: "smooth",
        });
    }, [messages, busy, open]);

    useModalBehavior(
        open,
        () => {
            if (reportDraft !== null) {
                setReportDraft(null);
                return;
            }
            setOpen(false);
        },
        { lockScroll: expanded },
    );

    useEffect(() => {
        const onKey = (e: KeyboardEvent) => {
            if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === "j") {
                e.preventDefault();
                setOpen((v) => !v);
            }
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
            if (inputRef.current) {
                inputRef.current.style.height = "auto";
            }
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
                    {
                        id: uid(),
                        role: "assistant",
                        ...data,
                        reply: typeof data.reply === "string" ? data.reply : "",
                        blocks: Array.isArray(data.blocks) ? data.blocks : [],
                        suggestions: Array.isArray(data.suggestions)
                            ? data.suggestions
                            : [],
                    },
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

    useEffect(() => {
        const handler = (ev: Event) => {
            const detail =
                (ev as CustomEvent<OpenAssistantDetail>).detail ?? {};
            setOpen(true);
            if (detail.expand) {
                setExpanded(true);
            }
            if (detail.showBriefing) {
                showBriefingItem(detail.showBriefing);
            } else if (detail.openLatestBriefing) {
                setPendingLatestBriefing(true);
            }
            if (detail.prompt) {
                const q = detail.prompt;
                window.setTimeout(() => {
                    void ask(q);
                }, 120);
            }
        };
        window.addEventListener(OPEN_ASSISTANT_EVENT, handler);
        const checkBriefingHash = () => {
            if (window.location.hash === "#open-assistant-briefing") {
                setOpen(true);
                setExpanded(true);
                setPendingLatestBriefing(true);
                try {
                    window.history.replaceState(
                        null,
                        "",
                        window.location.pathname + window.location.search,
                    );
                } catch {
                    // Abaikan bila history tidak bisa diubah.
                }
            }
        };
        checkBriefingHash();
        window.addEventListener("hashchange", checkBriefingHash);
        return () => {
            window.removeEventListener(OPEN_ASSISTANT_EVENT, handler);
            window.removeEventListener("hashchange", checkBriefingHash);
        };
    }, [ask, showBriefingItem]);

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
    const briefingUpdatedTime = formatTimeWib(briefing?.updated_at);
    const briefingEngine = engineLabel(briefing?.engine);

    return (
        <>
            {/* Tombol pembuka floating */}
            {!open && (
                <button
                    type="button"
                    data-floating-assistant="1"
                    onClick={() => setOpen(true)}
                    aria-label="Buka asisten"
                    title="Asisten Junso · Ctrl + J"
                    className={`group fixed z-40 items-center justify-center rounded-full border border-white/15 bg-navy p-[2px] text-white shadow-md transition-colors duration-150 hover:bg-navy-hover ${
                        currentUrl.startsWith("/tasks") ||
                        currentUrl.startsWith("/update-tim") ||
                        currentUrl.startsWith("/web-chat")
                            ? `right-3.5 bottom-[calc(4.75rem+env(safe-area-inset-bottom))] inline-flex h-11 w-11 md:right-5 md:bottom-[4.5rem] md:h-11 md:w-11 ${
                                  fabTucked
                                      ? "max-md:pointer-events-none max-md:translate-y-6 max-md:opacity-0"
                                      : ""
                              }`
                            : `right-4 bottom-[calc(5.25rem+env(safe-area-inset-bottom))] inline-flex h-12 w-12 md:right-6 md:bottom-6 md:h-12 md:w-12 ${
                                  fabTucked
                                      ? "max-md:pointer-events-none max-md:translate-y-6 max-md:opacity-0"
                                      : ""
                              }`
                    }`}
                >
                    <span className="relative flex h-full w-full items-center justify-center rounded-full">
                        <AssistantAvatar
                            url={avatarUrl}
                            size={0}
                            className="h-full w-full"
                        />
                        {(!briefingSeen || unreadAdmin) && (
                            <span className="absolute -top-0.5 -right-0.5 inline-flex h-3 w-3 rounded-full border-2 border-navy bg-accent" />
                        )}
                    </span>
                </button>
            )}

            {/* Backdrop halus hanya saat mode Panel Samping di desktop */}
            {open && !expanded && (
                <div
                    aria-hidden
                    onClick={() => setOpen(false)}
                    className="fixed inset-0 z-[55] hidden bg-slate-950/30 transition-opacity md:block"
                />
            )}

            {open && (
                <div
                    role="dialog"
                    aria-modal="true"
                    aria-label={assistantName}
                    style={mobileVh ? { height: mobileVh } : undefined}
                    className={`animate-fade-up fixed z-[60] flex flex-col bg-surface transition-[width,height] duration-150 ${
                        expanded
                            ? "inset-0 h-[100dvh] w-full rounded-none border-0 shadow-none"
                            : "inset-0 h-[100dvh] w-full md:top-3 md:right-3 md:bottom-3 md:left-auto md:h-auto md:w-[560px] lg:w-[620px] md:overflow-hidden md:rounded-[12px] md:border md:border-border-subtle md:shadow-xl"
                    }`}
                >
                    {/* Header Executive Navy */}
                    <div className="pt-safe flex shrink-0 items-center justify-between gap-2 bg-navy px-3.5 py-3 text-white sm:px-5">
                        <div className="flex min-w-0 items-center gap-3">
                            <div className="relative shrink-0">
                                <AssistantAvatar
                                    url={avatarUrl}
                                    size={38}
                                    className="ring-2 ring-white/20"
                                />
                                <span
                                    className={`absolute right-0 bottom-0 h-2.5 w-2.5 rounded-full border-2 border-[#09103a] ${aiEnabled ? "bg-emerald-400" : "bg-sky-300"}`}
                                />
                            </div>
                            <div className="min-w-0 leading-tight">
                                <div className="flex items-center gap-2">
                                    <p className="truncate text-[14.5px] font-semibold tracking-tight text-white">
                                        {assistantName}
                                    </p>
                                </div>
                                <p className="mt-0.5 truncate text-[11.5px] text-white/75">
                                    {aiEnabled
                                        ? "Analisis dan strategi bisnis"
                                        : "Asisten data JUNSO"}
                                </p>
                            </div>
                        </div>

                        <div className="flex shrink-0 items-center gap-1">
                            <button
                                type="button"
                                onClick={toggleExpanded}
                                title={
                                    expanded
                                        ? "Kecilkan menjadi panel samping"
                                        : "Buka layar penuh 100%"
                                }
                                aria-label={
                                    expanded
                                        ? "Mode panel samping"
                                        : "Mode layar penuh"
                                }
                                className="hidden h-8 items-center gap-1.5 rounded-lg border border-white/18 bg-white/10 px-2.5 text-[11.5px] font-medium text-white transition-colors hover:bg-white/20 md:inline-flex"
                            >
                                {expanded ? (
                                    <>
                                        <Minimize2 className="h-3.5 w-3.5" />
                                        <span>Panel Samping</span>
                                    </>
                                ) : (
                                    <>
                                        <Maximize2 className="h-3.5 w-3.5" />
                                        <span>Layar Penuh</span>
                                    </>
                                )}
                            </button>
                            <button
                                type="button"
                                onClick={() =>
                                    setReportDraft((d) =>
                                        d === null ? "" : null,
                                    )
                                }
                                title="Hubungi Admin bila asisten bermasalah"
                                aria-label="Hubungi Admin"
                                aria-pressed={reportDraft !== null}
                                className={`inline-flex h-11 w-11 items-center justify-center rounded-lg transition-colors hover:bg-white/14 hover:text-white md:h-8 md:w-8 ${reportDraft !== null ? "bg-white/18 text-white" : "text-white/80"}`}
                            >
                                <LifeBuoy className="h-4 w-4" />
                            </button>
                            {messages.length > 0 && (
                                <button
                                    type="button"
                                    onClick={reset}
                                    title="Mulai percakapan baru"
                                    aria-label="Mulai percakapan baru"
                                    className="inline-flex h-11 w-11 items-center justify-center rounded-lg text-white/80 transition-colors hover:bg-white/14 hover:text-white md:h-8 md:w-8"
                                >
                                    <RotateCcw className="h-4 w-4" />
                                </button>
                            )}
                            <button
                                type="button"
                                onClick={() => setOpen(false)}
                                title="Tutup (Esc)"
                                aria-label="Tutup asisten"
                                className="inline-flex h-11 w-11 items-center justify-center rounded-lg text-white/85 transition-colors hover:bg-white/16 hover:text-white md:h-8 md:w-8"
                            >
                                <X className="h-[19px] w-[19px]" />
                            </button>
                        </div>
                    </div>

                    {/* Sub-bar Akses Cepat Laporan 07:00 WIB dan Arsip 7 Hari */}
                    {briefing && messages.length > 0 && (
                        <div className="shrink-0 border-b border-border-subtle/80 bg-surface-muted/55 px-3.5 py-2 sm:px-6">
                            <div
                                className={`mx-auto flex items-center justify-between gap-2 ${expanded ? "max-w-6xl" : "max-w-3xl"}`}
                            >
                                <div className="no-scrollbar flex min-w-0 flex-1 items-center gap-1.5 overflow-x-auto">
                                    <button
                                        type="button"
                                        onClick={showBriefing}
                                        className="inline-flex shrink-0 items-center gap-1.5 rounded-lg bg-navy px-2.5 py-1 text-[11px] font-semibold text-white shadow-2xs transition-colors hover:bg-navy-hover"
                                    >
                                        <CalendarCheck className="h-3.5 w-3.5" />
                                        <span>Hari Ini</span>
                                    </button>
                                    {briefingHistory.slice(1, 7).map((item) => (
                                        <button
                                            key={item.id}
                                            type="button"
                                            onClick={() =>
                                                showBriefingItem(item)
                                            }
                                            className="shrink-0 rounded-lg border border-border-subtle bg-surface px-2.5 py-1 text-[11px] font-medium text-text-muted transition-colors hover:border-navy/40 hover:text-navy"
                                        >
                                            {formatShortDate(item.date)}
                                        </button>
                                    ))}
                                    <span className="ml-1 hidden shrink-0 rounded border border-border-subtle bg-surface px-2 py-0.5 text-[11px] font-medium text-text-muted sm:inline-flex">
                                        Otomatis tiap{" "}
                                        {briefing.schedule_time || "07:00"} WIB
                                    </span>
                                </div>
                                <button
                                    type="button"
                                    disabled={refreshingBriefing}
                                    onClick={() => void refreshBriefingNow()}
                                    title="Perbarui laporan harian sekarang"
                                    className="inline-flex shrink-0 items-center gap-1 rounded-lg border border-border-subtle bg-surface px-2.5 py-1 text-[11px] font-semibold text-navy transition-colors hover:border-navy/40 hover:bg-indigo-50/50 disabled:opacity-50"
                                >
                                    <RotateCcw
                                        className={`h-3 w-3 ${refreshingBriefing ? "animate-spin" : ""}`}
                                    />
                                    <span className="hidden sm:inline">
                                        {refreshingBriefing
                                            ? "Memuat…"
                                            : "Perbarui"}
                                    </span>
                                </button>
                            </div>
                        </div>
                    )}

                    {/* Isi percakapan */}
                    <div
                        ref={scrollRef}
                        className="flex-1 space-y-4 overflow-y-auto bg-surface px-4 py-4 sm:px-6 sm:py-5"
                    >
                        {messages.length === 0 ? (
                            <div
                                className={`mx-auto space-y-4 pt-1 ${expanded ? "max-w-4xl" : "max-w-2xl"}`}
                            >
                                {/* Pembuka: sapaan + kemampuan utama */}
                                <div className="rounded-[10px] border border-border-subtle/90 bg-surface p-4 shadow-xs sm:p-5">
                                    <div className="flex items-start gap-3">
                                        <span className="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-indigo-50 text-navy ring-1 ring-indigo-100">
                                            <Sparkles className="h-4.5 w-4.5" />
                                        </span>
                                        <div className="min-w-0">
                                            <p className="text-[17px] font-semibold tracking-tight text-text-primary">
                                                Halo
                                                {firstName
                                                    ? `, ${firstName}`
                                                    : ""}
                                                . Ada yang bisa saya bantu?
                                            </p>
                                            <p className="mt-1 text-[13px] leading-relaxed text-text-muted">
                                                Jawaban disusun dari data CRM
                                                terbaru. Setiap aksi yang
                                                mengubah data tetap menunggu
                                                tombol{" "}
                                                <strong className="font-semibold text-text-primary">
                                                    ACC
                                                </strong>{" "}
                                                Anda.
                                            </p>
                                        </div>
                                    </div>
                                    <div
                                        className={`mt-4 grid grid-cols-1 gap-2 min-[420px]:grid-cols-2 ${expanded ? "lg:grid-cols-4" : ""}`}
                                    >
                                        {capabilities.map((c) => (
                                            <button
                                                key={c.title}
                                                type="button"
                                                onClick={() =>
                                                    void ask(c.prompt)
                                                }
                                                className="group flex min-w-0 items-start gap-2.5 rounded-[10px] border border-border-subtle bg-surface-muted/45 p-3 text-left transition-colors hover:border-navy/35 hover:bg-surface-muted"
                                            >
                                                <span className="inline-flex h-8 w-8 shrink-0 items-center justify-center rounded-lg bg-surface text-navy shadow-2xs ring-1 ring-border-subtle">
                                                    <c.icon className="h-4 w-4" />
                                                </span>
                                                <span className="min-w-0">
                                                    <span className="block truncate text-[12.5px] font-semibold text-text-primary group-hover:text-navy">
                                                        {c.title}
                                                    </span>
                                                    <span className="mt-0.5 line-clamp-2 block text-[11.5px] leading-snug text-text-muted">
                                                        {c.desc}
                                                    </span>
                                                </span>
                                            </button>
                                        ))}
                                    </div>
                                </div>

                                {/* Kerangka saat laporan harian masih dimuat */}
                                {!briefing && !briefingLoaded && (
                                    <div
                                        className="rounded-[10px] border border-border-subtle/90 bg-surface p-4 shadow-xs sm:p-5"
                                        aria-busy="true"
                                        aria-label="Memuat laporan hari ini"
                                    >
                                        <div className="flex items-center gap-2.5">
                                            <div className="junso-shimmer h-9 w-9 rounded-xl" />
                                            <div className="flex-1 space-y-1.5">
                                                <div className="junso-shimmer h-3 w-44 max-w-full rounded-full" />
                                                <div className="junso-shimmer h-2.5 w-28 rounded-full" />
                                            </div>
                                        </div>
                                        <div className="mt-4 space-y-1.5">
                                            <div className="junso-shimmer h-2.5 w-full rounded-full" />
                                            <div className="junso-shimmer h-2.5 w-4/5 rounded-full" />
                                        </div>
                                        <div className="junso-shimmer mt-4 h-9.5 w-full rounded-xl" />
                                    </div>
                                )}

                                {/* Hero Card Laporan dan Strategi Harian */}
                                {briefing && (
                                    <div className="overflow-hidden rounded-[10px] border border-border-subtle bg-surface-muted/60 p-4 text-text-primary shadow-2xs sm:p-5">
                                        <div className="flex flex-wrap items-start justify-between gap-2">
                                            <div className="flex items-center gap-2.5">
                                                <span className="inline-flex h-9 w-9 items-center justify-center rounded-xl bg-navy text-white">
                                                    <CalendarCheck className="h-4.5 w-4.5" />
                                                </span>
                                                <div>
                                                    <p className="text-[14px] font-semibold tracking-tight text-text-primary">
                                                        Laporan dan Strategi
                                                        Hari Ini
                                                    </p>
                                                    <p className="text-[11.5px] text-text-muted">
                                                        {briefing.date_label}
                                                        {briefingUpdatedTime
                                                            ? ` · ${briefingUpdatedTime} WIB`
                                                            : ""}
                                                    </p>
                                                </div>
                                            </div>
                                        </div>

                                        <p className="mt-3 line-clamp-2 text-[12.5px] leading-relaxed text-text-secondary">
                                            {stripLeadingEmojis(
                                                briefing.reply.replace(
                                                    /[#*`]/g,
                                                    "",
                                                ),
                                            )}
                                        </p>

                                        <div className="mt-4 flex flex-wrap items-center gap-2">
                                            <button
                                                type="button"
                                                onClick={showBriefing}
                                                className="inline-flex min-h-[48px] flex-1 items-center justify-center gap-1.5 rounded-xl bg-navy px-4 text-[14px] font-semibold text-white shadow-xs transition-all hover:bg-navy-hover active:scale-[0.98] sm:min-h-0 sm:h-9.5 sm:text-[13px]"
                                            >
                                                Buka Laporan Lengkap
                                                <ArrowRight className="h-4 w-4" />
                                            </button>
                                            <button
                                                type="button"
                                                disabled={refreshingBriefing}
                                                onClick={() =>
                                                    void refreshBriefingNow()
                                                }
                                                title="Perbarui laporan dan strategi hari ini dengan data terbaru"
                                                aria-label="Perbarui laporan hari ini"
                                                className="inline-flex min-h-[48px] items-center gap-1.5 rounded-xl border border-border-subtle bg-surface px-3.5 text-[13.5px] font-medium text-text-primary transition-colors hover:bg-surface-muted disabled:opacity-50 sm:min-h-0 sm:h-9.5 sm:text-[12.5px]"
                                            >
                                                <RotateCcw
                                                    className={`h-3.5 w-3.5 text-text-muted ${refreshingBriefing ? "animate-spin" : ""}`}
                                                />
                                                <span>
                                                    {refreshingBriefing
                                                        ? "Memperbarui…"
                                                        : "Perbarui"}
                                                </span>
                                            </button>
                                        </div>

                                        {briefingHistory.length > 1 && (
                                            <div className="no-scrollbar mt-3.5 flex items-center gap-1.5 overflow-x-auto border-t border-border-subtle pt-3">
                                                <span className="inline-flex shrink-0 items-center gap-1 text-[11px] font-medium text-text-muted">
                                                    <History className="h-3 w-3" />
                                                    Arsip:
                                                </span>
                                                {briefingHistory
                                                    .slice(1, 7)
                                                    .map((item) => (
                                                        <button
                                                            key={item.id}
                                                            type="button"
                                                            onClick={() =>
                                                                showBriefingItem(
                                                                    item,
                                                                )
                                                            }
                                                            className="shrink-0 rounded-lg border border-border-subtle bg-surface px-2.5 py-0.5 text-[11px] font-medium text-text-secondary transition-colors hover:border-navy/30 hover:text-navy"
                                                        >
                                                            {formatShortDate(
                                                                item.date,
                                                            )}
                                                        </button>
                                                    ))}
                                            </div>
                                        )}
                                    </div>
                                )}

                                {/* Feed Pembaruan LIVE dan Konten Lintas Platform (TikTok, IG, FB, Meta) */}
                                {liveContentFeed.length > 0 && (
                                    <div className="overflow-hidden rounded-[10px] border border-border-subtle bg-surface shadow-2xs">
                                        <div className="flex items-center justify-between gap-2 border-b border-border-subtle px-4 py-2.5">
                                            <span className="inline-flex items-center gap-1.5 text-[12.5px] font-semibold text-text-primary">
                                                <Radio className="h-3.5 w-3.5 text-accent" />
                                                Pembaruan LIVE dan Konten (TikTok, IG, FB)
                                            </span>
                                            <button
                                                type="button"
                                                onClick={() =>
                                                    void ask(
                                                        "Analisis performa konten semua platform (TikTok, Instagram, Facebook, Threads) dan LIVE terbaru",
                                                    )
                                                }
                                                className="text-[11.5px] font-medium text-navy hover:underline"
                                            >
                                                Bedah semua →
                                            </button>
                                        </div>
                                        <div className="divide-y divide-border-subtle">
                                            {liveContentFeed
                                                .slice(0, 3)
                                                .map((item) => (
                                                    <button
                                                        key={item.id}
                                                        type="button"
                                                        onClick={() =>
                                                            setMessages(
                                                                (prev) => [
                                                                    ...prev,
                                                                    {
                                                                        id: `feed-open-${item.id}-${Date.now()}`,
                                                                        role: "assistant",
                                                                        kind: "live_content_update",
                                                                        dateLabel:
                                                                            item.time_label ??
                                                                            item.label,
                                                                        reply: item.body,
                                                                        blocks: [],
                                                                        suggestions:
                                                                            [
                                                                                "Analisis performa konten semua platform (TikTok, IG, FB)",
                                                                                "Analisis performa LIVE 30 hari",
                                                                            ],
                                                                        link: {
                                                                            label: "Buka LIVE dan Konten",
                                                                            href: "/live",
                                                                        },
                                                                        context:
                                                                            {},
                                                                    },
                                                                ],
                                                            )
                                                        }
                                                        className="flex w-full items-start justify-between gap-2.5 px-4 py-2.5 text-left transition-colors hover:bg-surface-muted/60"
                                                    >
                                                        <div className="min-w-0 flex-1">
                                                            <p className="truncate text-[12.5px] font-semibold text-text-primary">
                                                                {item.title}
                                                            </p>
                                                            <p className="mt-0.5 line-clamp-2 text-[11.5px] text-text-muted">
                                                                {item.body
                                                                    .split("\n")
                                                                    .slice(1)
                                                                    .join(" · ")}
                                                            </p>
                                                        </div>
                                                        <span className="shrink-0 text-[10.5px] text-text-muted tabular-nums">
                                                            {item.time_label}
                                                        </span>
                                                    </button>
                                                ))}
                                        </div>
                                    </div>
                                )}

                                {/* Saran Pertanyaan Cepat */}
                                {!suggestionsLoaded && (
                                    <div
                                        className="grid grid-cols-1 gap-2 sm:grid-cols-2"
                                        aria-hidden
                                    >
                                        {[0, 1, 2, 3].map((i) => (
                                            <div
                                                key={i}
                                                className="junso-shimmer h-[46px] rounded-xl"
                                            />
                                        ))}
                                    </div>
                                )}
                                {pageSuggestions.length > 0 && (
                                    <div>
                                        <p className="mb-2 text-[11px] font-semibold tracking-wider text-text-muted uppercase">
                                            Saran untuk halaman {pageLabel}
                                        </p>
                                        <div
                                            className={`grid grid-cols-1 gap-2 sm:grid-cols-2 ${expanded ? "xl:grid-cols-3" : ""}`}
                                        >
                                            {pageSuggestions.map((s) => (
                                                <button
                                                    key={s}
                                                    type="button"
                                                    onClick={() => void ask(s)}
                                                    className="group flex items-center justify-between gap-2 rounded-xl border border-border-subtle bg-surface px-3.5 py-3 text-left text-[13px] font-medium text-text-primary shadow-2xs transition-all hover:border-navy/35 hover:bg-indigo-50/40 hover:text-navy"
                                                >
                                                    <span className="line-clamp-2">
                                                        {s}
                                                    </span>
                                                    <ArrowRight className="h-3.5 w-3.5 shrink-0 text-text-muted transition-transform group-hover:translate-x-0.5 group-hover:text-navy" />
                                                </button>
                                            ))}
                                        </div>
                                    </div>
                                )}
                            </div>
                        ) : (
                            <div
                                className={`mx-auto space-y-5 ${expanded ? "max-w-6xl" : "max-w-3xl"}`}
                            >
                                {messages.map((m) => (
                                    <MessageView
                                        key={m.id}
                                        message={m}
                                        avatarUrl={avatarUrl}
                                        assistantName={assistantName}
                                        wide={expanded}
                                        onActionUpdate={updateAction}
                                        onReport={(text) =>
                                            setReportDraft(text)
                                        }
                                        onRefreshBriefing={
                                            m.role === "assistant" &&
                                            m.kind === "briefing"
                                                ? refreshBriefingNow
                                                : undefined
                                        }
                                        refreshingBriefing={refreshingBriefing}
                                    />
                                ))}
                            </div>
                        )}

                        {busy && (
                            <div
                                className={`mx-auto flex items-start gap-2.5 py-1 ${expanded ? "max-w-6xl" : "max-w-3xl"}`}
                                aria-live="polite"
                            >
                                <AssistantAvatar
                                    url={avatarUrl}
                                    size={28}
                                    className="mt-0.5 hidden shrink-0 sm:block"
                                />
                                <div className="flex-1 space-y-2 rounded-[10px] border border-border-subtle bg-surface px-4 py-3.5 shadow-xs">
                                    <div className="flex items-center gap-2 text-[12.5px] font-medium text-navy">
                                        <Loader2 className="h-4 w-4 animate-spin text-accent" />
                                        <span>
                                            {LOADING_PHASES[loadingPhase]}
                                        </span>
                                    </div>
                                    <div className="space-y-1.5">
                                        <div className="junso-shimmer h-2 w-4/5 rounded-full" />
                                        <div className="junso-shimmer h-2 w-3/5 rounded-full" />
                                    </div>
                                </div>
                            </div>
                        )}

                        {!busy &&
                            messages.length > 0 &&
                            followUps.length > 0 && (
                                <div
                                    className={`mx-auto flex flex-wrap gap-1.5 pt-1 sm:pl-9 ${expanded ? "max-w-6xl" : "max-w-3xl"}`}
                                >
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

                    {/* Input Composer (fixed anti-clipping dan nyaman di mobile) */}
                    <form
                        onSubmit={(e) => {
                            e.preventDefault();
                            void ask(input);
                        }}
                        className="shrink-0 border-t border-border-subtle bg-surface px-3.5 pt-2.5 pb-[max(0.75rem,env(safe-area-inset-bottom))] sm:px-6 sm:pt-3"
                    >
                        <div
                            className={`mx-auto ${expanded ? "max-w-6xl" : "max-w-3xl"}`}
                        >
                            {reportDraft !== null && (
                                <div className="mb-2.5 rounded-xl border border-amber-200 bg-amber-50/85 p-3">
                                    <p className="flex items-center gap-1.5 text-[12px] font-semibold text-amber-900">
                                        <LifeBuoy className="h-3.5 w-3.5" />{" "}
                                        Hubungi Admin
                                    </p>
                                    <p className="mt-0.5 text-[11px] text-amber-900/80">
                                        Ceritakan masalahnya. Percakapan
                                        terakhir ikut terkirim agar Admin bisa
                                        memeriksa.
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
                                    <div className="mt-2 flex justify-end gap-1.5">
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
                                            className="inline-flex max-w-full items-center gap-1.5 rounded-lg border border-border-subtle bg-surface-muted/70 py-1 pr-1 pl-2 text-[12px] text-text-primary"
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
                                                            (x) =>
                                                                x.id !== f.id,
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

                            {messages.length > 0 &&
                                !busy &&
                                pageSuggestions.length > 0 &&
                                reportDraft === null && (
                                    <div className="no-scrollbar mb-2 flex items-center gap-1.5 overflow-x-auto">
                                        <span className="shrink-0 text-[11px] font-medium text-text-muted">
                                            {pageLabel}:
                                        </span>
                                        {pageSuggestions.slice(0, 3).map((s) => (
                                            <button
                                                key={s}
                                                type="button"
                                                onClick={() => void ask(s)}
                                                className="shrink-0 rounded-lg border border-border-subtle bg-surface px-2.5 py-1 text-[11.5px] font-medium text-text-secondary transition-colors hover:border-navy/35 hover:bg-surface-muted hover:text-navy"
                                            >
                                                {s}
                                            </button>
                                        ))}
                                    </div>
                                )}

                            <div className="flex items-end gap-2 rounded-[10px] border border-border-subtle bg-surface-muted/65 p-1.5 shadow-2xs transition-all focus-within:border-navy/50 focus-within:bg-surface focus-within:ring-3 focus-within:ring-navy/[0.08]">
                                <input
                                    ref={fileRef}
                                    type="file"
                                    multiple
                                    accept={ACCEPT}
                                    className="hidden"
                                    onChange={(e) =>
                                        void upload(e.target.files)
                                    }
                                />
                                <button
                                    type="button"
                                    onClick={() => fileRef.current?.click()}
                                    disabled={
                                        attachments.length >= MAX_ATTACHMENTS
                                    }
                                    title="Lampirkan foto atau dokumen, maksimal 10 MB"
                                    aria-label="Lampirkan file"
                                    className="inline-flex h-11 w-11 shrink-0 items-center justify-center rounded-xl text-text-muted transition-colors hover:bg-surface hover:text-navy disabled:opacity-35 sm:h-9 sm:w-9"
                                >
                                    <Paperclip className="h-4.5 w-4.5 sm:h-4 sm:w-4" />
                                </button>
                                <VoiceInputButton
                                    disabled={busy}
                                    onText={(text) => {
                                        setInput(text.slice(0, MAX_MESSAGE));
                                        inputRef.current?.focus();
                                    }}
                                />
                                <textarea
                                    ref={inputRef}
                                    value={input}
                                    rows={1}
                                    maxLength={MAX_MESSAGE}
                                    onChange={(e) => {
                                        setInput(e.target.value);
                                        e.target.style.height = "auto";
                                        e.target.style.height = `${Math.min(e.target.scrollHeight, 240)}px`;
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
                                    placeholder="Tanya data, strategi, stok, atau Excel…"
                                    aria-label="Pertanyaan untuk asisten"
                                    className="max-h-32 min-h-[44px] flex-1 resize-none bg-transparent py-2.5 text-[16px] leading-[22px] text-text-primary outline-none placeholder:truncate placeholder:text-text-muted/80 focus-visible:shadow-none sm:min-h-[38px] sm:py-2 sm:text-[14px]"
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
                                    className="inline-flex h-11 w-11 shrink-0 items-center justify-center rounded-xl bg-navy text-white shadow-xs transition-all hover:bg-navy-hover active:scale-95 disabled:opacity-35 sm:h-9 sm:w-9"
                                >
                                    <ArrowUp className="h-4.5 w-4.5" />
                                </button>
                            </div>
                            <p className="mt-1.5 hidden text-center text-[11px] text-text-muted md:block">
                                Enter kirim · Shift + Enter baris baru · Ctrl +
                                J buka/tutup
                            </p>
                            {input.length > 1000 && (
                                <p
                                    className={`mt-1 text-center text-[11px] ${input.length >= MAX_MESSAGE ? "font-semibold text-red-600" : "text-text-muted"}`}
                                >
                                    {input.length.toLocaleString("id-ID")} dari{" "}
                                    {MAX_MESSAGE.toLocaleString("id-ID")} huruf
                                </p>
                            )}
                        </div>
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
    assistantName,
    wide,
    onActionUpdate,
    onReport,
    onRefreshBriefing,
    refreshingBriefing,
}: {
    message: Message;
    avatarUrl: string | null;
    assistantName: string;
    wide: boolean;
    onActionUpdate: (a: ActionBlock) => void;
    onReport: (text: string) => void;
    onRefreshBriefing?: () => Promise<void>;
    refreshingBriefing?: boolean;
}) {
    const [copied, setCopied] = useState(false);

    if (message.role === "user") {
        return (
            <div className="flex flex-col items-end gap-1.5">
                {message.files?.map((f) => (
                    <div key={f.id} className="w-[88%] max-w-[320px]">
                        <FileCard file={f} compact />
                    </div>
                ))}
                <p className="max-w-[88%] rounded-[12px] rounded-br-sm bg-navy px-4 py-2.5 text-[13.5px] leading-relaxed whitespace-pre-wrap text-white shadow-xs">
                    {message.text}
                </p>
            </div>
        );
    }

    if (message.role === "error") {
        return (
            <div className="rounded-xl border border-rose-200 bg-rose-50 px-4 py-3 text-[13px] text-rose-800">
                <p>{message.text}</p>
                <button
                    type="button"
                    onClick={() => onReport(`Asisten error: ${message.text}`)}
                    className="mt-1.5 inline-flex items-center gap-1 text-[12px] font-semibold text-rose-900 underline-offset-2 hover:underline"
                >
                    <LifeBuoy className="h-3.5 w-3.5" /> Laporkan ke Admin
                </button>
            </div>
        );
    }

    const eng = engineLabel(message.engine);
    const updatedWib = formatTimeWib(message.updatedAt);
    const safeBlocks = Array.isArray(message.blocks) ? message.blocks : [];

    const handleCopy = () => {
        const plain = [
            stripLeadingEmojis(message.reply),
            ...safeBlocks
                .filter((b) => b.type === "list")
                .flatMap((b) =>
                    b.type === "list"
                        ? [
                              b.title ? `\n${b.title}:` : "",
                              ...(Array.isArray(b.items) ? b.items : []).map(
                                  (it) => `• ${it.text}`,
                              ),
                          ]
                        : [],
                ),
        ]
            .filter(Boolean)
            .join("\n");
        void navigator.clipboard?.writeText(plain).then(() => {
            setCopied(true);
            window.setTimeout(() => setCopied(false), 1800);
        });
    };

    return (
        <div className="animate-fade-up flex gap-2.5">
            <AssistantAvatar
                url={avatarUrl}
                size={28}
                className="mt-0.5 hidden shrink-0 sm:block"
            />
            <div className="min-w-0 flex-1 space-y-2.5">
                {/* Header pengirim ringkas khusus mobile (< sm) agar isi dapat lebar 100% */}
                {message.kind !== "briefing" && (
                    <div className="flex items-center gap-1.5 text-[11px] font-semibold text-text-muted sm:hidden">
                        <AssistantAvatar url={avatarUrl} size={18} />
                        <span>{assistantName}</span>
                    </div>
                )}

                {message.kind === "briefing" && (
                    <div className="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-indigo-200/80 bg-indigo-50/75 px-3.5 py-2">
                        <span className="inline-flex items-center gap-1.5 text-[11.5px] font-semibold text-navy">
                            <CalendarCheck className="h-3.5 w-3.5 shrink-0 text-accent" />
                            <span>
                                Laporan Harian · {message.dateLabel}
                                {updatedWib ? ` (${updatedWib} WIB)` : ""}
                            </span>
                        </span>
                        <div className="flex items-center gap-1.5">
                            <span className="inline-flex items-center gap-1 rounded-full bg-white px-2.5 py-0.5 text-[10px] font-semibold text-navy ring-1 ring-indigo-200/80">
                                {eng.ai && (
                                    <Sparkles className="h-2.5 w-2.5 text-amber-500" />
                                )}
                                {eng.label}
                            </span>
                            {onRefreshBriefing && (
                                <button
                                    type="button"
                                    disabled={refreshingBriefing}
                                    onClick={() => void onRefreshBriefing()}
                                    title="Perbarui laporan harian"
                                    className="inline-flex h-6 w-6 items-center justify-center rounded-md text-navy hover:bg-white/80 disabled:opacity-50"
                                >
                                    <RotateCcw
                                        className={`h-3 w-3 ${refreshingBriefing ? "animate-spin" : ""}`}
                                    />
                                </button>
                            )}
                        </div>
                    </div>
                )}

                {message.kind === "admin_reply" && (
                    <span className="inline-flex items-center gap-1.5 rounded-full border border-emerald-200 bg-emerald-50 px-2.5 py-0.5 text-[11px] font-semibold text-emerald-800">
                        <ShieldCheck className="h-3.5 w-3.5" />
                        Balasan Administrator
                    </span>
                )}

                {message.kind === "live_content_update" && (
                    <span className="inline-flex items-center gap-1.5 rounded-md border border-border-subtle bg-surface-muted px-2.5 py-0.5 text-[11px] font-semibold text-navy">
                        <Radio className="h-3 w-3 text-accent" />
                        Pembaruan LIVE dan Konten
                        {message.dateLabel ? ` · ${message.dateLabel}` : ""}
                    </span>
                )}

                <div className="rounded-[10px] border border-border-subtle/85 bg-surface px-3.5 py-3 shadow-2xs sm:rounded-tl-sm sm:px-4 sm:py-3.5">
                    {message.kind === "live_content_update" ? (
                        <AssistantBotMessage
                            text={message.reply}
                            collapseAfter={0}
                            compact
                        />
                    ) : (
                        <AssistantRichText text={message.reply} />
                    )}
                </div>

                {(() => {
                    const chartBlocks = safeBlocks.filter(
                        (b): b is Extract<Block, { type: "bar" | "line" }> =>
                            b.type === "bar" || b.type === "line",
                    );
                    const statsBlocks = safeBlocks.filter(
                        (b): b is Extract<Block, { type: "stats" }> =>
                            b.type === "stats",
                    );
                    const otherBlocks = safeBlocks.filter(
                        (b) =>
                            b.type !== "stats" &&
                            b.type !== "bar" &&
                            b.type !== "line",
                    );

                    // Di mode Layar Penuh: KPI di atas -> Grafik 2 kolom berdampingan -> Tabel Platform dan Strategi rapi!
                    if (wide && chartBlocks.length >= 2) {
                        return (
                            <div className="space-y-3">
                                {statsBlocks.map((b, i) => (
                                    <AssistantBlockView
                                        key={`st-${i}`}
                                        block={b}
                                        wide
                                    />
                                ))}
                                {/* Maks 2 grafik per baris agar sumbu dan label tetap terbaca; grafik terakhir yang ganjil dibuat selebar penuh. */}
                                <div className="grid grid-cols-1 gap-3 lg:grid-cols-2">
                                    {chartBlocks.map((b, i) => (
                                        <div
                                            key={`ch-${i}`}
                                            className={
                                                chartBlocks.length % 2 === 1 &&
                                                i === chartBlocks.length - 1
                                                    ? "lg:col-span-2"
                                                    : ""
                                            }
                                        >
                                            <AssistantBlockView
                                                block={b}
                                                wide
                                            />
                                        </div>
                                    ))}
                                </div>
                                {otherBlocks.map((b, i) =>
                                    b.type === "action" ? (
                                        <ActionCard
                                            key={b.id}
                                            action={b}
                                            onUpdate={onActionUpdate}
                                        />
                                    ) : b.type === "file" ? (
                                        <FileCard key={b.id} file={b} />
                                    ) : (
                                        <AssistantBlockView
                                            key={`ot-${i}`}
                                            block={b}
                                            wide
                                        />
                                    ),
                                )}
                            </div>
                        );
                    }

                    return safeBlocks.map((b, i) =>
                        b.type === "action" ? (
                            <ActionCard
                                key={b.id}
                                action={b}
                                onUpdate={onActionUpdate}
                            />
                        ) : b.type === "file" ? (
                            <FileCard key={b.id} file={b} />
                        ) : (
                            <AssistantBlockView key={i} block={b} wide={wide} />
                        ),
                    );
                })()}

                {/* Baris aksi bawah pesan: Link halaman + Salin jawaban */}
                <div className="flex flex-wrap items-center justify-between gap-2 pt-0.5">
                    <div className="flex flex-wrap items-center gap-2">
                        {message.link && (
                            <Link
                                href={message.link.href}
                                className="inline-flex items-center gap-1 rounded-lg border border-navy/20 bg-indigo-50/55 px-3 py-1 text-[12px] font-semibold text-navy transition-colors hover:bg-indigo-100/75"
                            >
                                {message.link.label}
                                <ArrowRight className="h-3.5 w-3.5" />
                            </Link>
                        )}
                    </div>
                    <button
                        type="button"
                        onClick={handleCopy}
                        className="inline-flex items-center gap-1 rounded-lg px-2.5 py-1 text-[11.5px] font-medium text-text-muted transition-colors hover:bg-surface-muted hover:text-navy"
                        title="Salin ringkasan untuk dibagikan ke WhatsApp atau catatan"
                    >
                        {copied ? (
                            <>
                                <Check className="h-3.5 w-3.5 text-emerald-600" />
                                <span className="text-emerald-700">
                                    Tersalin
                                </span>
                            </>
                        ) : (
                            <>
                                <Copy className="h-3.5 w-3.5" />
                                Salin
                            </>
                        )}
                    </button>
                </div>

                {message.notice && (
                    <p className="rounded-xl border border-border-subtle bg-surface-muted/65 px-3 py-2 text-[11.5px] text-text-muted">
                        {message.notice}{" "}
                        <button
                            type="button"
                            onClick={() =>
                                onReport(`Catatan asisten: ${message.notice}`)
                            }
                            className="font-semibold text-navy hover:underline"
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
/* File dan kartu ACC                                                    */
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
        <div className="overflow-hidden rounded-xl border border-border-subtle bg-surface shadow-xs">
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
            <div className="flex items-center gap-2.5 px-3 py-2.5">
                {!isImage && (
                    <span
                        className={`inline-flex h-9 w-9 shrink-0 items-center justify-center rounded-xl ${
                            ["XLSX", "XLS", "CSV"].includes(ext)
                                ? "bg-emerald-50 text-emerald-700 ring-1 ring-emerald-200/70"
                                : "bg-indigo-50 text-navy ring-1 ring-indigo-200/70"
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
                    <p className="truncate text-[13px] font-semibold text-text-primary">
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
                    className="inline-flex h-8 shrink-0 items-center gap-1 rounded-lg border border-border-subtle bg-surface px-2.5 text-[12px] font-semibold text-navy transition-colors hover:border-navy/40 hover:bg-indigo-50/40"
                >
                    <Download className="h-3.5 w-3.5" />
                    {!compact && "Unduh"}
                </a>
            </div>
        </div>
    );
}

const statusBadge: Record<ActionStatus, { label: string; cls: string }> = {
    pending: { label: "Menunggu ACC", cls: "bg-amber-100 text-amber-900" },
    approved: { label: "Sudah di-ACC", cls: "bg-emerald-100 text-emerald-800" },
    cancelled: { label: "Dibatalkan", cls: "bg-surface-muted text-text-muted" },
    failed: { label: "Gagal", cls: "bg-rose-100 text-rose-800" },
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
            className={`overflow-hidden rounded-xl border bg-surface shadow-xs ${pending ? "border-navy/35 ring-1 ring-navy/10" : "border-border-subtle"}`}
        >
            <div className="flex items-start justify-between gap-2 border-b border-border-subtle bg-surface-muted/60 px-3.5 py-2.5">
                <p className="min-w-0 text-[13px] font-semibold text-text-primary">
                    {action.title}
                </p>
                <span
                    className={`shrink-0 rounded-full px-2 py-0.5 text-[10px] font-semibold ${(statusBadge[action.status] ?? statusBadge.pending).cls}`}
                >
                    {(statusBadge[action.status] ?? statusBadge.pending).label}
                </span>
            </div>

            <dl className="space-y-1.5 px-3.5 py-3 text-[12px]">
                {(Array.isArray(action.fields) ? action.fields : []).map((f) => (
                    <div
                        key={f.label}
                        className="grid grid-cols-[88px_minmax(0,1fr)] gap-2"
                    >
                        <dt className="text-text-muted">{f.label}</dt>
                        <dd className="min-w-0 break-words [overflow-wrap:anywhere] whitespace-pre-line font-medium text-text-primary">
                            {f.value}
                        </dd>
                    </div>
                ))}
                {Array.isArray(action.files) && action.files.length > 0 && (
                    <div className="grid grid-cols-[88px_1fr] gap-2">
                        <dt className="text-text-muted">Lampiran</dt>
                        <dd className="space-y-1">
                            {action.files.map((f) => (
                                <a
                                    key={f.id}
                                    href={`/assistant/files/${f.id}?download=1`}
                                    className="flex items-center gap-1.5 font-medium text-navy hover:underline"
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
                <div className="flex items-center justify-end gap-2 border-t border-border-subtle px-3.5 py-2.5">
                    <button
                        type="button"
                        onClick={() => void run("cancel")}
                        disabled={busy !== null}
                        className="inline-flex min-h-[44px] items-center justify-center rounded-lg px-3.5 text-[13px] font-medium text-text-muted hover:bg-surface-muted hover:text-text-primary disabled:opacity-40 sm:min-h-0 sm:h-8.5 sm:px-3 sm:text-[12px]"
                    >
                        {busy === "cancel" ? "Membatalkan…" : "Batal"}
                    </button>
                    <button
                        type="button"
                        onClick={() => void run("approve")}
                        disabled={busy !== null}
                        className="inline-flex min-h-[44px] items-center justify-center gap-1.5 rounded-lg bg-emerald-600 px-4 text-[13px] font-semibold text-white shadow-xs hover:bg-emerald-700 disabled:opacity-50 sm:min-h-0 sm:h-8.5 sm:px-3.5 sm:text-[12px]"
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
                    <div className="flex flex-wrap items-center justify-between gap-2 border-t border-border-subtle px-3.5 py-2.5 text-[12px]">
                        <span
                            className={
                                action.status === "failed"
                                    ? "text-rose-700"
                                    : "text-text-muted"
                            }
                        >
                            {action.result.message}
                        </span>
                        {action.status === "approved" && action.result.link && (
                            <Link
                                href={action.result.link}
                                className="inline-flex items-center gap-1 font-semibold text-navy hover:underline"
                            >
                                Buka <ArrowRight className="h-3.5 w-3.5" />
                            </Link>
                        )}
                    </div>
                )
            )}
            {pending && (
                <p className="border-t border-border-subtle bg-surface-muted/45 px-3.5 py-1.5 text-[10.5px] text-text-muted">
                    Belum ada data yang berubah. Tindakan dijalankan hanya
                    setelah Anda menekan ACC.
                </p>
            )}
            {error && (
                <p className="border-t border-rose-100 bg-rose-50 px-3.5 py-1.5 text-[12px] text-rose-700">
                    {error}
                </p>
            )}
        </div>
    );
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
            className="rounded-full border border-border-subtle bg-surface px-3.5 py-1.5 text-left text-[12.5px] font-medium text-text-primary shadow-2xs transition-all hover:border-navy/40 hover:bg-indigo-50/50 hover:text-navy active:scale-[0.98]"
        >
            {text}
        </button>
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
