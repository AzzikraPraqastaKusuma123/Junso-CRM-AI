import { Head, router, usePage } from "@inertiajs/react";
import {
    Camera,
    Download,
    FileText,
    Film,
    Lock,
    Paperclip,
    Plus,
    Reply,
    Search,
    Send,
    StickyNote,
    Trash2,
    Users,
    X,
} from "lucide-react";
import { Fragment, useEffect, useMemo, useRef, useState } from "react";
import { LiveCameraModal } from "@/components/live-camera-modal";
import {
    AttachmentBlock,
    formatChatDateDivider,
    formatClock,
    formatFullDateTimeWib,
    getWibDateKey,
} from "@/components/not/attachment-block";
import type { TaskMessageRow, TaskRow } from "@/components/not/attachment-block";
import {
    attachmentProblem,
    DOC_MAX_MB,
    formatBytes,
    isVideoFile,
    MAX_FILES,
    VIDEO_MAX_MB,
} from "@/components/not/file-rules";
import { RichMessage, VideoCard } from "@/components/not/rich-message";
import { findUrls, isShortTikTok, videosInText } from "@/components/not/video-links";
import { RolePersonAvatar } from "@/components/owner-note-widgets";
import CrmLayout from "@/layouts/crm-layout";
import {
    buildOptimisticMessages,
    mergeChatMessages,
    postInstantFormData,
} from "@/lib/instant-chat";
import type { SharedProps } from "@/types";

type TeamChatProps = SharedProps & {
    room: TaskRow;
    todayDate: string;
    memberCount: number;
    categories?: Array<{ value: string; label: string }>;
    errors?: Record<string, string>;
};

export default function TeamUpdateChatPage({
    room,
    todayDate,
    memberCount,
    categories = [],
    errors = {},
}: TeamChatProps) {
    const { auth } = usePage<SharedProps>().props;
    const role = auth?.user?.role ?? "karyawan";
    const accentBg =
        role === "karyawan"
            ? "bg-teal-700 hover:bg-teal-800"
            : "bg-navy hover:bg-navy-hover";
    const bubbleMine =
        role === "karyawan" ? "bg-teal-700 text-white" : "bg-navy text-white";

    const [search, setSearch] = useState("");
    const [draft, setDraft] = useState<string>(() => {
        if (typeof window === "undefined") return "";
        try {
            return (
                window.localStorage.getItem("junso_team_chat_draft_v1") ?? ""
            );
        } catch {
            return "";
        }
    });
    const [liveClockWib, setLiveClockWib] = useState<string>(() =>
        formatFullDateTimeWib(new Date().toISOString()),
    );
    const pulseFingerprintRef = useRef<string | null>(null);
    const nearBottomRef = useRef(true);
    const [isDailyNote, setIsDailyNote] = useState(false);
    const [permScope, setPermScope] = useState<"none" | "daily" | "today">(
        "none",
    );
    const [permCategory, setPermCategory] = useState<string>(
        categories[0]?.value ?? "operasional",
    );
    const [permPriority, setPermPriority] = useState<"normal" | "urgent">(
        "normal",
    );
    const [confirmDeleteId, setConfirmDeleteId] = useState<number | null>(null);
    const [promoteMsgId, setPromoteMsgId] = useState<number | null>(null);
    const [promoteScope, setPromoteScope] = useState<"today" | "daily">(
        "today",
    );
    const [promoteCategory, setPromoteCategory] = useState<string>(
        categories[0]?.value ?? "operasional",
    );
    const [promotePriority, setPromotePriority] = useState<
        "normal" | "high" | "urgent"
    >("urgent");
    const [files, setFiles] = useState<File[]>([]);
    const [replyTo, setReplyTo] = useState<TaskMessageRow | null>(null);
    const [cameraOpen, setCameraOpen] = useState(false);
    const [draggingFile, setDraggingFile] = useState(false);
    const [sending, setSending] = useState(false);
    const [fileNotice, setFileNotice] = useState<string | null>(null);
    const [pendingMessages, setPendingMessages] = useState<TaskMessageRow[]>(
        [],
    );
    const [confirmedMessages, setConfirmedMessages] = useState<
        TaskMessageRow[]
    >([]);
    const [uploadPct, setUploadPct] = useState<number | null>(null);
    const [uploadStep, setUploadStep] = useState<{
        index: number;
        total: number;
        name: string;
        video: boolean;
    } | null>(null);
    const [lightbox, setLightbox] = useState<{
        url: string;
        name: string;
    } | null>(null);

    const sendingRef = useRef(false);
    const cancelUploadRef = useRef<{ cancel: () => void } | null>(null);
    const cancelledRef = useRef(false);
    const chatEndRef = useRef<HTMLDivElement | null>(null);
    const inputRef = useRef<HTMLTextAreaElement | null>(null);
    const fileInputRef = useRef<HTMLInputElement | null>(null);

    const filePreviewUrls = useMemo(
        () =>
            files.map((f) =>
                f.type.startsWith("image/") ? URL.createObjectURL(f) : null,
            ),
        [files],
    );

    useEffect(() => {
        return () => {
            filePreviewUrls.forEach((u) => u && URL.revokeObjectURL(u));
        };
    }, [filePreviewUrls]);

    const mergedMessages = useMemo(
        () =>
            mergeChatMessages(
                room.messages,
                confirmedMessages,
                pendingMessages,
            ),
        [room.messages, confirmedMessages, pendingMessages],
    );

    const visibleMessages = useMemo(() => {
        const q = search.trim().toLowerCase();
        if (!q) return mergedMessages;
        return mergedMessages.filter(
            (m) =>
                m.message.toLowerCase().includes(q) ||
                m.sender_name.toLowerCase().includes(q) ||
                (m.attachment_name ?? "").toLowerCase().includes(q),
        );
    }, [mergedMessages, search]);

    const draftVideos = useMemo(() => videosInText(draft), [draft]);
    const draftHasShortTikTok = useMemo(
        () => findUrls(draft).some(isShortTikTok),
        [draft],
    );

    useEffect(() => {
        if (typeof window === "undefined") return;
        try {
            if (draft) {
                window.localStorage.setItem("junso_team_chat_draft_v1", draft);
            } else {
                window.localStorage.removeItem("junso_team_chat_draft_v1");
            }
        } catch {
            // Abaikan bila storage penuh.
        }
    }, [draft]);

    useEffect(() => {
        const updateClock = () =>
            setLiveClockWib(formatFullDateTimeWib(new Date().toISOString()));
        const t = window.setInterval(updateClock, 15000);
        return () => window.clearInterval(t);
    }, []);

    useEffect(() => {
        if (chatEndRef.current && nearBottomRef.current) {
            const box = chatEndRef.current.parentElement;
            if (box) {
                box.scrollTo({ top: box.scrollHeight, behavior: "smooth" });
            }
        }
    }, [mergedMessages.length]);

    // Real-time delta sync setiap 2.5 detik + langsung saat tab aktif / koneksi pulih.
    useEffect(() => {
        let checking = false;
        const checkLive = async () => {
            if (
                checking ||
                document.visibilityState !== "visible" ||
                lightbox ||
                cameraOpen ||
                sendingRef.current
            ) {
                return;
            }
            checking = true;
            try {
                const res = await fetch("/update-tim/live-pulse", {
                    headers: { Accept: "application/json" },
                    credentials: "same-origin",
                });
                if (!res.ok) return;
                const data = (await res.json()) as {
                    fingerprint?: string;
                    server_clock?: string;
                };
                if (data.server_clock) {
                    setLiveClockWib(data.server_clock);
                }
                if (
                    data.fingerprint &&
                    pulseFingerprintRef.current !== null &&
                    data.fingerprint !== pulseFingerprintRef.current
                ) {
                    pulseFingerprintRef.current = data.fingerprint;
                    router.reload({
                        only: ["room", "navStats"],
                        showProgress: false,
                        async: true,
                    });
                } else if (data.fingerprint) {
                    pulseFingerprintRef.current = data.fingerprint;
                }
            } catch {
                // Abaikan gangguan jaringan sesaat.
            } finally {
                checking = false;
            }
        };

        void checkLive();
        const timer = window.setInterval(() => void checkLive(), 2500);
        const onWake = () => void checkLive();
        window.addEventListener("focus", onWake);
        window.addEventListener("online", onWake);

        return () => {
            window.clearInterval(timer);
            window.removeEventListener("focus", onWake);
            window.removeEventListener("online", onWake);
        };
    }, [lightbox, cameraOpen]);

    const handlePickedFiles = (picked: File[]) => {
        if (picked.length === 0) return;
        const problems: string[] = [];
        const ok = picked.filter((f) => {
            const problem = attachmentProblem(f);
            if (problem) problems.push(problem);
            return !problem;
        });
        const space = Math.max(0, MAX_FILES - files.length);
        if (ok.length > space) {
            problems.push(
                `Maksimal ${MAX_FILES} file sekali kirim. ${ok.length - space} file tidak ditambahkan.`,
            );
        }
        setFileNotice(problems.length > 0 ? problems.join(" ") : null);
        if (fileInputRef.current) fileInputRef.current.value = "";
        setFiles([...files, ...ok.slice(0, space)]);
    };

    const endUpload = () => {
        setSending(false);
        sendingRef.current = false;
        setUploadPct(null);
        setUploadStep(null);
        cancelUploadRef.current = null;
    };

    const sendQueue = async (
        queue: File[],
        text: string,
        replyToId: number | null,
        scopeOpts: {
            note: boolean;
            scope: "none" | "daily" | "today";
            category: string;
            priority: "normal" | "urgent";
            batchKey: string | null;
        },
        tempIds: number[],
        blobUrls: string[],
        index = 0,
        total = queue.length,
    ): Promise<void> => {
        const totalBytes = queue.reduce((s, f) => s + f.size, 0);
        const sendTogether = queue.length > 1 && totalBytes <= 12 * 1024 * 1024;
        const batch = sendTogether ? queue : queue.slice(0, 1);
        const file = batch[0] ?? null;
        const consumedCount = sendTogether ? batch.length : file ? 1 : 1;
        const batchTempIds = tempIds.slice(0, consumedCount);
        const restTempIds = tempIds.slice(consumedCount);

        if (file) {
            setUploadStep({
                index: index + 1,
                total,
                name: sendTogether
                    ? `${batch.length} file (${file.name}, ...)`
                    : file.name,
                video: batch.some(isVideoFile),
            });
        }

        const fd = new FormData();
        fd.append("message", text);
        if (sendTogether) {
            batch.forEach((f) => fd.append("attachments[]", f));
        } else if (file) {
            fd.append("attachment", file);
        }
        if (index === 0 && replyToId) {
            fd.append("reply_to_message_id", String(replyToId));
        }
        if (index === 0 && scopeOpts.note) {
            fd.append("is_daily_note", "1");
        }
        if (scopeOpts.scope !== "none") {
            fd.append("instruction_scope", scopeOpts.scope);
            fd.append("instruction_category", scopeOpts.category);
            fd.append("instruction_priority", scopeOpts.priority);
            if (scopeOpts.batchKey) {
                fd.append("instruction_batch_key", scopeOpts.batchKey);
            }
        }

        const res = await postInstantFormData("/update-tim/messages", fd);
        setPendingMessages((prev) =>
            prev.filter((m) => !batchTempIds.includes(m.id)),
        );

        if (!res.ok) {
            setPendingMessages((prev) =>
                prev.filter((m) => !restTempIds.includes(m.id)),
            );
            blobUrls.forEach((u) => URL.revokeObjectURL(u));
            if (text && index === 0) {
                setDraft((cur) => (cur.trim() === "" ? text : cur));
            }
            setFileNotice(res.error ?? "Gagal mengirim pesan.");
            endUpload();
            return;
        }

        if (res.messages && res.messages.length > 0) {
            setConfirmedMessages((prev) => [...prev, ...res.messages!]);
        }

        const rest = sendTogether ? [] : queue.slice(1);
        if (!cancelledRef.current && rest.length > 0) {
            await sendQueue(
                rest,
                "",
                null,
                scopeOpts,
                restTempIds,
                blobUrls,
                index + 1,
                total,
            );
            return;
        }

        blobUrls.forEach((u) => URL.revokeObjectURL(u));
        setFileNotice(null);
        endUpload();
        router.reload({
            only: ["room", "navStats"],
            showProgress: false,
            async: true,
        });
    };

    const submit = (e?: React.FormEvent) => {
        if (e) e.preventDefault();
        const msg = draft.trim();
        if (!msg && files.length === 0) return;

        const queuedFiles = files;
        const curReply = replyTo;
        const scopeOpts = {
            note: isDailyNote,
            scope: permScope,
            category: permCategory,
            priority: permPriority,
            batchKey:
                permScope !== "none"
                    ? `${Date.now()}-${Math.random().toString(36).slice(2, 8)}`
                    : null,
        };

        const tempBase = Math.floor(Date.now() * 10 + Math.random() * 100);
        const { items: optimistic, blobUrls } = buildOptimisticMessages({
            user: auth?.user ?? null,
            text: msg,
            files: queuedFiles,
            replyTo: curReply,
            isDailyNote: isDailyNote || permScope !== "none",
            tempBase,
        });

        // Langsung tampilkan pesan di chat & bersihkan kotak ketik tanpa menunggu loading.
        nearBottomRef.current = true;
        setPendingMessages((prev) => [...prev, ...optimistic]);
        setDraft("");
        setFiles([]);
        setReplyTo(null);
        setIsDailyNote(false);
        setPermScope("none");
        setPermPriority("normal");
        setFileNotice(null);
        if (fileInputRef.current) fileInputRef.current.value = "";
        inputRef.current?.focus();

        if (queuedFiles.length > 0) {
            setSending(true);
            sendingRef.current = true;
        }
        cancelledRef.current = false;

        void sendQueue(
            queuedFiles,
            msg,
            curReply?.id ?? null,
            scopeOpts,
            optimistic.map((m) => m.id),
            blobUrls,
        );
    };

    return (
        <CrmLayout>
            <Head title="Update Tim — Junso CRM" />

            <section
                onDragOver={(e) => {
                    e.preventDefault();
                    if (!draggingFile) setDraggingFile(true);
                }}
                onDragLeave={(e) => {
                    if (
                        !e.currentTarget.contains(e.relatedTarget as Node)
                    ) {
                        setDraggingFile(false);
                    }
                }}
                onDrop={(e) => {
                    e.preventDefault();
                    setDraggingFile(false);
                    handlePickedFiles(Array.from(e.dataTransfer.files ?? []));
                }}
                className="relative flex h-[calc(100dvh-11.75rem)] min-h-[380px] flex-col overflow-hidden rounded-2xl border border-border-subtle bg-[#F3F5F9] shadow-2xs sm:h-[calc(100dvh-10.5rem)] sm:min-h-[460px]"
            >
                {draggingFile && (
                    <div className="pointer-events-none absolute inset-3 z-30 flex flex-col items-center justify-center rounded-2xl border-2 border-dashed border-navy bg-indigo-50/90 text-center">
                        <Paperclip className="mb-2 h-7 w-7 text-navy" />
                        <p className="text-sm font-semibold text-navy">
                            Lepaskan file di sini
                        </p>
                        <p className="text-xs text-text-muted">
                            Sampai {MAX_FILES} file. File maks. {DOC_MAX_MB} MB,
                            video maks. {VIDEO_MAX_MB} MB
                        </p>
                    </div>
                )}

                {/* Header ruang permanen */}
                <header className="flex flex-wrap items-center justify-between gap-2 border-b border-border-subtle bg-surface px-4 py-3">
                    <div className="flex min-w-0 items-center gap-3">
                        <span className="flex h-10 w-10 shrink-0 items-center justify-center rounded-full bg-indigo-100 text-navy">
                            <Users className="h-5 w-5" />
                        </span>
                        <div className="min-w-0">
                            <div className="flex flex-wrap items-center gap-1.5">
                                <h1 className="truncate text-sm font-semibold text-text-primary">
                                    {room.title}
                                </h1>
                                <span className="inline-flex items-center gap-1 rounded-full border border-indigo-200 bg-indigo-50 px-2 py-0.5 text-[11px] font-semibold text-navy">
                                    <Lock className="h-3 w-3" />
                                    Permanen · Anti-Hapus
                                </span>
                                <span
                                    title={liveClockWib}
                                    className="inline-flex items-center gap-1 rounded-full border border-emerald-200 bg-emerald-50 px-2 py-0.5 text-[11px] font-semibold text-emerald-800"
                                >
                                    <span className="h-1.5 w-1.5 animate-pulse rounded-full bg-emerald-500" />
                                    Live WIB
                                </span>
                            </div>
                            <p className="line-clamp-2 text-[11px] text-text-muted sm:truncate">
                                Owner, Admin &amp; Karyawan ({memberCount} akun
                                aktif) · Pesan urut hari &amp; jam WIB, ruang
                                permanen &amp; pengirim dapat hapus pesannya
                                sendiri
                            </p>
                        </div>
                    </div>

                    <div className="relative w-full sm:w-64">
                        <Search className="pointer-events-none absolute top-1/2 left-2.5 h-3.5 w-3.5 -translate-y-1/2 text-text-muted" />
                        <input
                            type="search"
                            value={search}
                            onChange={(e) => setSearch(e.target.value)}
                            placeholder="Cari update di ruang ini..."
                            className="h-8 w-full rounded-xl border border-border-subtle bg-surface-muted/60 pr-3 pl-8 text-xs text-text-primary outline-none focus:border-navy focus:bg-surface"
                        />
                    </div>
                </header>

                {/* Area pesan */}
                <div
                    onScroll={(e) => {
                        const el = e.currentTarget;
                        nearBottomRef.current =
                            el.scrollHeight - el.scrollTop - el.clientHeight <
                            110;
                    }}
                    className="min-h-0 flex-1 space-y-3 overflow-y-auto p-3.5 sm:p-4"
                    style={{
                        backgroundImage:
                            "radial-gradient(#DFE3EC 1px, transparent 1px)",
                        backgroundSize: "18px 18px",
                    }}
                >
                    <div className="mx-auto max-w-xl rounded-2xl border border-indigo-200/80 bg-white/95 px-4 py-3 text-center shadow-2xs">
                        <p className="text-xs font-semibold text-text-primary">
                            Ruang Update Terbaru Semua Tim
                        </p>
                        <p className="mt-0.5 text-[11px] text-text-muted">
                            {room.description}
                        </p>
                    </div>

                    {visibleMessages.length === 0 ? (
                        <div className="py-8 text-center text-xs text-text-muted">
                            {search.trim()
                                ? "Tidak ada pesan yang cocok dengan pencarian."
                                : "Belum ada update. Kirim update terbaru di bawah."}
                        </div>
                    ) : (
                        visibleMessages.map((msg, idx) => {
                            const curDateKey = getWibDateKey(msg.created_at);
                            const prevDateKey =
                                idx > 0
                                    ? getWibDateKey(
                                          visibleMessages[idx - 1].created_at,
                                      )
                                    : "";
                            const showDateDivider =
                                Boolean(curDateKey) &&
                                curDateKey !== prevDateKey;
                            const msgClock = formatClock(msg.created_at);
                            const msgFullWib =
                                msg.created_full_label ||
                                formatFullDateTimeWib(msg.created_at);

                            return (
                                <Fragment key={msg.id}>
                                    {showDateDivider && (
                                        <div className="my-1 flex justify-center">
                                            <span className="rounded-full border border-border-subtle bg-surface/95 px-3 py-0.5 text-[11px] font-semibold text-text-muted shadow-2xs">
                                                {formatChatDateDivider(
                                                    curDateKey,
                                                    todayDate,
                                                )}
                                            </span>
                                        </div>
                                    )}
                                    <div
                                        className={`flex items-end gap-2 ${
                                    msg.is_mine
                                        ? "justify-end"
                                        : "justify-start"
                                }`}
                            >
                                {!msg.is_mine && (
                                    <RolePersonAvatar
                                        variant={
                                            msg.sender_role === "owner"
                                                ? "owner"
                                                : "karyawan"
                                        }
                                        avatarUrl={msg.sender_avatar_url}
                                        preset={msg.sender_avatar_preset}
                                        size="sm"
                                        title={`${msg.sender_name} (${msg.sender_role_label})`}
                                    />
                                )}
                                <div
                                    className={`group max-w-[85%] rounded-2xl px-3.5 py-2.5 text-xs shadow-2xs sm:max-w-[74%] ${
                                        msg.is_mine
                                            ? `${bubbleMine} rounded-br-sm`
                                            : "rounded-bl-sm border border-border-subtle bg-surface text-text-primary"
                                    }`}
                                >
                                    {!msg.is_mine && (
                                        <p className="mb-1 text-[11px] font-semibold text-text-muted">
                                            {msg.sender_name}{" "}
                                            <span className="font-normal">
                                                ({msg.sender_role_label})
                                            </span>
                                        </p>
                                    )}

                                    {msg.reply_to && (
                                        <div
                                            className={`mb-1.5 rounded-lg border-l-2 px-2.5 py-1.5 text-[11px] ${
                                                msg.is_mine
                                                    ? "border-white/70 bg-white/15 text-white"
                                                    : "border-navy bg-surface-muted text-text-primary"
                                            }`}
                                        >
                                            <p className="font-semibold">
                                                {msg.reply_to.sender_name}
                                            </p>
                                            <p className="line-clamp-2 opacity-85">
                                                {msg.reply_to.excerpt}
                                            </p>
                                        </div>
                                    )}

                                    {msg.attachment_url && (
                                        <div className="mb-1.5">
                                            <AttachmentBlock
                                                msg={msg}
                                                mine={msg.is_mine}
                                                onZoom={(url, name) =>
                                                    setLightbox({ url, name })
                                                }
                                            />
                                        </div>
                                    )}

                                    <RichMessage
                                        text={msg.message}
                                        tone={msg.is_mine ? "dark" : "light"}
                                    />

                                    {msg.routed_task_id ? (
                                        <a
                                            href={`/tasks?task=${msg.routed_task_id}`}
                                            className={`mt-1.5 inline-flex items-center gap-1 rounded-lg border px-2 py-0.5 text-[11px] font-semibold transition ${
                                                msg.is_mine
                                                    ? "border-white/35 bg-white/15 text-white hover:bg-white/25"
                                                    : "border-teal-200 bg-teal-50 text-teal-800 hover:bg-teal-100"
                                            }`}
                                        >
                                            Masuk NOT
                                            {msg.routed_category_label
                                                ? ` · ${msg.routed_category_label}`
                                                : ""}{" "}
                                            → Buka di NOT
                                        </a>
                                    ) : null}

                                    <div
                                        className={`mt-1 flex flex-wrap items-center justify-end gap-1.5 text-[11px] ${
                                            msg.is_mine
                                                ? "text-white/75"
                                                : "text-text-muted"
                                        }`}
                                    >
                                        {msg.id > 0 &&
                                            !msg.routed_task_id &&
                                            categories.length > 0 && (
                                                <button
                                                    type="button"
                                                    onClick={() =>
                                                        setPromoteMsgId(
                                                            promoteMsgId ===
                                                                msg.id
                                                                ? null
                                                                : msg.id,
                                                        )
                                                    }
                                                    title="Jadikan NOT ke bagian (jika urgen)"
                                                    className="inline-flex items-center gap-0.5 rounded px-1 py-0.5 opacity-85 transition-opacity hover:bg-black/10 sm:opacity-70 sm:group-hover:opacity-100"
                                                >
                                                    <Plus className="h-3 w-3" />
                                                    <span>NOT</span>
                                                </button>
                                            )}
                                        {msg.id > 0 && (
                                            <button
                                                type="button"
                                                onClick={() => {
                                                    setReplyTo(msg);
                                                    inputRef.current?.focus();
                                                }}
                                                className="inline-flex items-center gap-0.5 rounded px-1 py-0.5 opacity-80 transition-opacity hover:bg-black/10 sm:opacity-60 sm:group-hover:opacity-100"
                                            >
                                                <Reply className="h-3 w-3" />
                                                <span>Balas</span>
                                            </button>
                                        )}
                                        {msg.id > 0 && msg.can_delete &&
                                            (confirmDeleteId === msg.id ? (
                                                <span className="inline-flex items-center gap-1 rounded bg-rose-600 px-1.5 py-0.5 text-[10px] font-semibold text-white">
                                                    <span>Hapus?</span>
                                                    <button
                                                        type="button"
                                                        onClick={() =>
                                                            router.delete(
                                                                `/update-tim/messages/${msg.id}`,
                                                                {
                                                                    preserveScroll: true,
                                                                    onSuccess:
                                                                        () =>
                                                                            setConfirmDeleteId(
                                                                                null,
                                                                            ),
                                                                },
                                                            )
                                                        }
                                                        className="underline"
                                                    >
                                                        Ya
                                                    </button>
                                                    <button
                                                        type="button"
                                                        onClick={() =>
                                                            setConfirmDeleteId(
                                                                null,
                                                            )
                                                        }
                                                    >
                                                        Batal
                                                    </button>
                                                </span>
                                            ) : (
                                                <button
                                                    type="button"
                                                    onClick={() =>
                                                        setConfirmDeleteId(
                                                            msg.id,
                                                        )
                                                    }
                                                    title="Hapus pesan Anda"
                                                    className="inline-flex items-center gap-0.5 rounded px-1 py-0.5 opacity-90 transition-opacity hover:bg-rose-500/20 sm:opacity-85 sm:group-hover:opacity-100"
                                                >
                                                    <Trash2 className="h-3 w-3" />
                                                    <span>Hapus</span>
                                                </button>
                                            ))}
                                        <span
                                            title={msgFullWib}
                                            className="tabular-nums"
                                        >
                                            {msgClock ? `${msgClock} WIB` : ""}
                                        </span>
                                    </div>
                                    {promoteMsgId === msg.id && (
                                        <div className="mt-2 space-y-1.5 rounded-xl border border-amber-200 bg-amber-50 p-2 text-[11px] text-slate-900">
                                            <p className="font-bold text-amber-950">
                                                Masukkan pesan ini ke NOT:
                                            </p>
                                            <div className="flex flex-wrap gap-1.5">
                                                <select
                                                    value={promoteCategory}
                                                    onChange={(e) =>
                                                        setPromoteCategory(
                                                            e.target.value,
                                                        )
                                                    }
                                                    className="rounded-lg border border-amber-300 bg-white px-2 py-1 text-[11px] font-semibold"
                                                >
                                                    {categories.map((cat) => (
                                                        <option
                                                            key={cat.value}
                                                            value={cat.value}
                                                        >
                                                            {cat.label}
                                                        </option>
                                                    ))}
                                                </select>
                                                <select
                                                    value={promotePriority}
                                                    onChange={(e) =>
                                                        setPromotePriority(
                                                            e.target.value as
                                                                | "normal"
                                                                | "high"
                                                                | "urgent",
                                                        )
                                                    }
                                                    className="rounded-lg border border-amber-300 bg-white px-2 py-1 text-[11px] font-semibold"
                                                >
                                                    <option value="urgent">
                                                        Urgen / Mendesak
                                                    </option>
                                                    <option value="high">
                                                        Prioritas Tinggi
                                                    </option>
                                                    <option value="normal">
                                                        Normal
                                                    </option>
                                                </select>
                                                <button
                                                    type="button"
                                                    onClick={() =>
                                                        router.post(
                                                            `/update-tim/messages/${msg.id}/promote`,
                                                            {
                                                                scope: promoteScope,
                                                                category:
                                                                    promoteCategory,
                                                                priority:
                                                                    promotePriority,
                                                            },
                                                            {
                                                                preserveScroll: true,
                                                                onSuccess: () =>
                                                                    setPromoteMsgId(
                                                                        null,
                                                                    ),
                                                            },
                                                        )
                                                    }
                                                    className="rounded-lg bg-navy px-2.5 py-1 font-semibold text-white"
                                                >
                                                    Kirim ke NOT
                                                </button>
                                            </div>
                                        </div>
                                    )}
                                </div>
                            </div>
                                </Fragment>
                            );
                        })
                    )}

                    <div ref={chatEndRef} />
                </div>

                {replyTo && (
                    <div className="flex items-center justify-between gap-2 border-t border-indigo-200 bg-indigo-50/75 px-3.5 py-2 text-xs">
                        <div className="min-w-0 border-l-2 border-navy pl-2.5">
                            <p className="flex items-center gap-1 font-semibold text-navy">
                                <Reply className="h-3 w-3 shrink-0" />
                                Membalas {replyTo.sender_name}
                            </p>
                            <p className="line-clamp-2 text-[11px] text-text-muted sm:truncate">
                                {replyTo.message ||
                                    replyTo.attachment_name ||
                                    "Lampiran"}
                            </p>
                        </div>
                        <button
                            type="button"
                            onClick={() => setReplyTo(null)}
                            aria-label="Batalkan balasan"
                            className="shrink-0 rounded-lg p-1 text-text-muted hover:bg-surface hover:text-text-primary"
                        >
                            <X className="h-3.5 w-3.5" />
                        </button>
                    </div>
                )}

                {(fileNotice || errors.attachment || errors.message) && (
                    <div className="border-t border-rose-200 bg-rose-50 px-3.5 py-2 text-[11px] font-semibold text-rose-700">
                        {fileNotice || errors.attachment || errors.message}
                    </div>
                )}

                {uploadPct !== null && uploadStep && (
                    <div className="flex items-center gap-3 border-t border-border-subtle bg-surface px-3.5 py-2.5">
                        <div className="min-w-0 flex-1">
                            <div className="flex items-center justify-between gap-2 text-[11px]">
                                <span className="truncate font-semibold text-text-primary">
                                    {uploadStep.total > 1
                                        ? `File ${uploadStep.index} dari ${uploadStep.total} · `
                                        : ""}
                                    {uploadPct >= 100
                                        ? "Menyimpan di server..."
                                        : `Mengirim ${uploadStep.video ? "video" : uploadStep.name}...`}
                                </span>
                                <span className="tabular-nums font-semibold text-text-muted">
                                    {uploadPct}%
                                </span>
                            </div>
                            <div className="mt-1.5 h-1.5 overflow-hidden rounded-full bg-surface-muted">
                                <div
                                    className="h-full rounded-full bg-navy transition-[width]"
                                    style={{ width: `${uploadPct}%` }}
                                />
                            </div>
                        </div>
                        <button
                            type="button"
                            onClick={() => {
                                cancelledRef.current = true;
                                cancelUploadRef.current?.cancel();
                            }}
                            className="inline-flex h-8 shrink-0 items-center gap-1 rounded-lg border border-rose-200 bg-rose-50 px-3 text-xs font-semibold text-rose-700 hover:bg-rose-100"
                        >
                            <X className="h-3.5 w-3.5" />
                            Batal
                        </button>
                    </div>
                )}

                {files.length > 0 && (
                    <div className="border-t border-border-subtle bg-surface-muted/70 px-3.5 py-2">
                        <div className="mb-1.5 flex items-center justify-between gap-2">
                            <span className="text-[11px] font-semibold text-text-muted">
                                {files.length} file siap dikirim
                            </span>
                            {!sending && (
                                <button
                                    type="button"
                                    onClick={() => {
                                        setFiles([]);
                                        setFileNotice(null);
                                        if (fileInputRef.current) {
                                            fileInputRef.current.value = "";
                                        }
                                    }}
                                    className="rounded-lg px-2 py-1 text-[11px] font-semibold text-text-muted hover:bg-surface hover:text-rose-600"
                                >
                                    Hapus antrean
                                </button>
                            )}
                        </div>
                        <ul className="no-scrollbar flex gap-2 overflow-x-auto pb-0.5">
                            {files.map((f, i) => (
                                <li
                                    key={`${f.name}-${f.size}-${i}`}
                                    className="relative flex w-44 shrink-0 items-center gap-2 rounded-xl border border-border-subtle bg-surface p-1.5 pr-7"
                                >
                                    {filePreviewUrls[i] ? (
                                        <img
                                            src={filePreviewUrls[i] ?? ""}
                                            alt={f.name}
                                            className="h-9 w-9 shrink-0 rounded-lg object-cover"
                                        />
                                    ) : (
                                        <span className="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg bg-indigo-50 text-navy">
                                            {isVideoFile(f) ? (
                                                <Film className="h-4 w-4" />
                                            ) : (
                                                <FileText className="h-4 w-4" />
                                            )}
                                        </span>
                                    )}
                                    <span className="min-w-0">
                                        <span className="block truncate text-[11px] font-semibold text-text-primary">
                                            {f.name}
                                        </span>
                                        <span className="block text-[11px] text-text-muted">
                                            {formatBytes(f.size)}
                                        </span>
                                    </span>
                                    {!sending && (
                                        <button
                                            type="button"
                                            onClick={() =>
                                                setFiles((prev) =>
                                                    prev.filter(
                                                        (_, idx) => idx !== i,
                                                    ),
                                                )
                                            }
                                            aria-label={`Hapus ${f.name}`}
                                            className="absolute top-1 right-1 rounded-md p-0.5 text-text-muted hover:bg-surface-muted hover:text-rose-600"
                                        >
                                            <X className="h-3.5 w-3.5" />
                                        </button>
                                    )}
                                </li>
                            ))}
                        </ul>
                    </div>
                )}

                {draftVideos.length > 0 && (
                    <div className="border-t border-border-subtle bg-surface-muted/60 px-3.5 py-2.5">
                        <div className="no-scrollbar flex gap-2 overflow-x-auto">
                            {draftVideos.map((v) => (
                                <VideoCard key={v.url} video={v} compact />
                            ))}
                        </div>
                    </div>
                )}
                {draftVideos.length === 0 && draftHasShortTikTok && (
                    <div className="border-t border-border-subtle bg-surface-muted/60 px-3.5 py-2 text-[11px] text-text-muted">
                        Link pendek TikTok terdeteksi. Videonya disiapkan
                        otomatis setelah pesan dikirim.
                    </div>
                )}

                {categories.length > 0 && (
                    <div className="flex flex-wrap items-center gap-1.5 border-t border-indigo-200/70 bg-indigo-50/40 px-3 py-1.5 text-[11px]">
                        <span className="font-semibold text-navy">
                            Instruksi ke Bagian:
                        </span>
                        {(
                            [
                                ["none", "Chat Biasa"],
                                ["today", "+ Masuk NOT"],
                            ] as const
                        ).map(([val, lbl]) => (
                            <button
                                key={val}
                                type="button"
                                onClick={() => setPermScope(val)}
                                className={`rounded-lg border px-2 py-0.5 font-semibold transition ${
                                    (val === "none" && permScope === "none") ||
                                    (val !== "none" && permScope !== "none")
                                        ? "border-navy bg-navy text-white"
                                        : "border-border-subtle bg-surface text-text-muted hover:text-text-primary"
                                }`}
                            >
                                {lbl}
                            </button>
                        ))}
                        {permScope !== "none" && (
                            <>
                                <select
                                    value={permCategory}
                                    onChange={(e) =>
                                        setPermCategory(e.target.value)
                                    }
                                    aria-label="Masuk ke bagian"
                                    className="h-6 rounded-lg border border-navy/30 bg-surface px-2 text-[11px] font-semibold text-text-primary outline-none"
                                >
                                    {categories.map((cat) => (
                                        <option
                                            key={cat.value}
                                            value={cat.value}
                                        >
                                            Masuk: {cat.label}
                                        </option>
                                    ))}
                                </select>
                                <button
                                    type="button"
                                    onClick={() =>
                                        setPermPriority((p) =>
                                            p === "urgent"
                                                ? "normal"
                                                : "urgent",
                                        )
                                    }
                                    className={`h-6 rounded-lg border px-2 font-semibold transition ${
                                        permPriority === "urgent"
                                            ? "border-rose-600 bg-rose-600 text-white"
                                            : "border-border-subtle bg-surface text-text-muted hover:text-rose-700"
                                    }`}
                                >
                                    {permPriority === "urgent"
                                        ? "Urgen"
                                        : "Normal"}
                                </button>
                            </>
                        )}
                    </div>
                )}

                <form
                    onSubmit={submit}
                    className="flex flex-col gap-2 border-t border-border-subtle bg-surface p-2.5 sm:flex-row sm:items-end sm:p-3"
                >
                    <input
                        ref={fileInputRef}
                        type="file"
                        multiple
                        className="hidden"
                        onChange={(e) =>
                            handlePickedFiles(Array.from(e.target.files ?? []))
                        }
                    />
                    <div className="flex flex-wrap items-center gap-1.5 sm:shrink-0">
                        <button
                            type="button"
                            onClick={() => setCameraOpen(true)}
                            className="inline-flex h-[34px] shrink-0 items-center gap-1 rounded-xl border border-teal-200 bg-teal-50/80 px-2.5 text-[11px] font-semibold text-teal-800 hover:bg-teal-100 sm:h-[38px]"
                        >
                            <Camera className="h-3.5 w-3.5" />
                            <span>Kamera</span>
                        </button>
                        <button
                            type="button"
                            onClick={() => fileInputRef.current?.click()}
                            title="Pilih banyak foto, video, atau dokumen sekaligus (maks. 20 file)"
                            className="inline-flex h-[34px] shrink-0 items-center gap-1 rounded-xl border border-border-subtle bg-surface-muted/60 px-2.5 text-[11px] font-semibold text-text-primary hover:border-navy hover:text-navy sm:h-[38px]"
                        >
                            <Paperclip className="h-3.5 w-3.5" />
                            <span>Foto / Video</span>
                        </button>
                        <button
                            type="button"
                            onClick={() => {
                                const next = !isDailyNote;
                                setIsDailyNote(next);
                                if (next && permScope === "none") {
                                    setPermScope("today");
                                } else if (!next) {
                                    setPermScope("none");
                                }
                            }}
                            title="Tandai pesan urgen agar masuk ke bagian NOT & Note"
                            aria-pressed={isDailyNote || permScope !== "none"}
                            className={`inline-flex h-[34px] shrink-0 items-center gap-1 rounded-xl border px-2.5 text-[11px] font-semibold sm:h-[38px] ${
                                isDailyNote || permScope !== "none"
                                    ? "border-amber-400 bg-amber-50 text-amber-900"
                                    : "border-border-subtle bg-surface-muted/60 text-text-muted hover:text-text-primary"
                            }`}
                        >
                            <StickyNote className="h-3.5 w-3.5" />
                            <span>NOT</span>
                        </button>
                    </div>

                    <div className="flex min-w-0 flex-1 items-end gap-1.5">
                        <textarea
                            ref={inputRef}
                            rows={1}
                            value={draft}
                            onChange={(e) => setDraft(e.target.value)}
                            onPaste={(e) => {
                                const pasted = Array.from(
                                    e.clipboardData?.files ?? [],
                                );
                                if (pasted.length > 0) {
                                    e.preventDefault();
                                    handlePickedFiles(pasted);
                                }
                            }}
                            onKeyDown={(e) => {
                                if (e.key === "Enter" && !e.shiftKey) {
                                    e.preventDefault();
                                    submit();
                                }
                            }}
                            placeholder="Tulis update terbaru untuk semua tim..."
                            className="max-h-28 min-h-[38px] min-w-0 flex-1 resize-none rounded-2xl border border-border-subtle bg-surface-muted/60 px-3.5 py-2 text-xs text-text-primary outline-none focus:border-navy focus:bg-surface"
                        />

                        <button
                            type="submit"
                            disabled={!draft.trim() && files.length === 0}
                            className={`inline-flex h-[38px] shrink-0 items-center gap-1.5 rounded-2xl px-3.5 text-xs font-semibold text-white disabled:opacity-50 sm:px-4 ${accentBg}`}
                        >
                            <Send className="h-3.5 w-3.5" />
                            <span>
                                Kirim
                                <span className="hidden sm:inline">
                                    {" "}
                                    Update
                                </span>
                            </span>
                        </button>
                    </div>
                </form>
            </section>

            {lightbox && (
                <div
                    className="fixed inset-0 z-50 flex flex-col items-center justify-center bg-slate-950/85 p-4"
                    onClick={() => setLightbox(null)}
                >
                    <div
                        className="mb-3 flex w-full max-w-3xl items-center justify-between text-white"
                        onClick={(e) => e.stopPropagation()}
                    >
                        <span className="truncate text-xs font-semibold">
                            {lightbox.name}
                        </span>
                        <div className="flex items-center gap-2">
                            <a
                                href={`${lightbox.url}?download=1`}
                                className="inline-flex items-center gap-1 rounded-lg bg-white/15 px-3 py-1.5 text-xs font-semibold hover:bg-white/25"
                            >
                                <Download className="h-3.5 w-3.5" />
                                Unduh
                            </a>
                            <button
                                type="button"
                                onClick={() => setLightbox(null)}
                                aria-label="Tutup gambar"
                                className="rounded-lg bg-white/15 p-1.5 hover:bg-white/25"
                            >
                                <X className="h-4 w-4" />
                            </button>
                        </div>
                    </div>
                    <img
                        src={lightbox.url}
                        alt={lightbox.name}
                        onClick={(e) => e.stopPropagation()}
                        className="max-h-[82vh] max-w-full rounded-xl object-contain"
                    />
                </div>
            )}

            <LiveCameraModal
                open={cameraOpen}
                onClose={() => setCameraOpen(false)}
                title="Kamera Update Tim"
                onCapture={(f) => handlePickedFiles([f])}
                onCaptureMany={(picked) => handlePickedFiles(picked)}
            />
        </CrmLayout>
    );
}
