import { Head, router, useForm, usePage } from "@inertiajs/react";
import {
    ArrowLeft,
    Bell,
    Camera,
    Check,
    CheckCheck,
    Download,
    FileText,
    Film,
    Forward,
    Lock,
    Paperclip,
    Pencil,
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
import { AssistantAvatar } from "@/components/assistant-avatar";
import { LiveCameraModal } from "@/components/live-camera-modal";
import { PULSE_NOT_EVENT } from "@/hooks/use-realtime-pulse";
import { GroupRoomAvatar } from "@/components/not/group-room-avatar";
import {
    AttachmentBlock,
    formatChatDateDivider,
    formatClock,
    formatFullDateTimeWib,
    getWibDateKey,
    isSimpleInlineChatText,
    senderNameTone,
    WhatsAppBubbleTail,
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
import { MessageActionMenu } from "@/components/not/message-action-menu";
import { AssistantBotMessage } from "@/components/not/assistant-bot-message";
import { RichMessage, VideoCard } from "@/components/not/rich-message";
import { findUrls, isShortTikTok, videosInText } from "@/components/not/video-links";
import { RolePersonAvatar } from "@/components/owner-note-widgets";
import { SidePanel } from "@/components/side-panel";
import {
    buildOptimisticMessages,
    formatForwardedLabel,
    mergeChatMessages,
    postInstantFormData,
} from "@/lib/instant-chat";
import type { QuickAssigneeOption, SharedProps } from "@/types";

type TeamChatProps = SharedProps & {
    room: TaskRow;
    groups?: TaskRow[];
    selectedRoomId?: number | null;
    canCreateGroup?: boolean;
    groupMembers?: QuickAssigneeOption[];
    todayDate: string;
    memberCount: number;
    categories?: Array<{ value: string; label: string }>;
    errors?: Record<string, string>;
};

export default function TeamUpdateChatPage({
    room,
    groups = [],
    selectedRoomId = null,
    canCreateGroup = false,
    groupMembers = [],
    todayDate,
    memberCount,
    categories = [],
    errors = {},
}: TeamChatProps) {
    const { auth } = usePage<SharedProps>().props;
    const role = auth?.user?.role ?? "karyawan";
    const accentBg = "bg-navy hover:bg-navy-hover";
    const bubbleMine = "bg-[#E2E9F7] text-text-primary";

    const allRooms = useMemo(() => [room, ...groups], [room, groups]);
    const [activeRoomId, setActiveRoomId] = useState<number>(
        selectedRoomId && allRooms.some((r) => r.id === selectedRoomId)
            ? selectedRoomId
            : room.id,
    );
    const [mobileChatOpen, setMobileChatOpen] = useState<boolean>(
        Boolean(selectedRoomId),
    );
    const showSidebar = canCreateGroup || groups.length > 0;

    useEffect(() => {
        if (selectedRoomId && allRooms.some((r) => r.id === selectedRoomId)) {
            setActiveRoomId(selectedRoomId);
            setMobileChatOpen(true);
        }
    }, [selectedRoomId, allRooms]);

    useEffect(() => {
        if (typeof window === "undefined") {
            return;
        }
        const open = !showSidebar || mobileChatOpen;
        if (open) {
            document.body.dataset.mobileChatOpen = "1";
        } else {
            delete document.body.dataset.mobileChatOpen;
        }
        return () => {
            delete document.body.dataset.mobileChatOpen;
        };
    }, [showSidebar, mobileChatOpen]);

    const activeRoom = useMemo(
        () => allRooms.find((r) => r.id === activeRoomId) ?? room,
        [allRooms, activeRoomId, room],
    );
    const isSystemRoom = activeRoom.id === room.id;
    const isReadOnlyBotRoom = Boolean(
        activeRoom.is_notification_only ||
            activeRoom.room_avatar_type === "daily_assistant" ||
            activeRoom.room_avatar_type === "content_live",
    );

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
    const [actionsMsgId, setActionsMsgId] = useState<number | null>(null);
    const [confirmDeleteId, setConfirmDeleteId] = useState<number | null>(null);
    const [promoteMsgId, setPromoteMsgId] = useState<number | null>(null);
    const [promoteScope] = useState<"today" | "daily">("today");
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
    const [pendingByRoom, setPendingByRoom] = useState<
        Record<number, TaskMessageRow[]>
    >({});
    const [confirmedByRoom, setConfirmedByRoom] = useState<
        Record<number, TaskMessageRow[]>
    >({});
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
    const [groupModal, setGroupModal] = useState<{
        mode: "create" | "edit";
        group?: TaskRow;
    } | null>(null);
    const [confirmDeleteGroupId, setConfirmDeleteGroupId] = useState<
        number | null
    >(null);

    const sendingRef = useRef(false);
    const cancelUploadRef = useRef<{ cancel: () => void } | null>(null);
    const cancelledRef = useRef(false);
    const chatEndRef = useRef<HTMLDivElement | null>(null);
    const inputRef = useRef<HTMLTextAreaElement | null>(null);
    const fileInputRef = useRef<HTMLInputElement | null>(null);

    useEffect(() => {
        if (actionsMsgId === null) return;
        const closeMenu = () => {
            setActionsMsgId(null);
            setConfirmDeleteId(null);
        };
        const onKey = (e: KeyboardEvent) => {
            if (e.key === "Escape") closeMenu();
        };
        document.addEventListener("click", closeMenu);
        document.addEventListener("keydown", onKey);
        return () => {
            document.removeEventListener("click", closeMenu);
            document.removeEventListener("keydown", onKey);
        };
    }, [actionsMsgId]);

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
                activeRoom.messages,
                confirmedByRoom[activeRoom.id] ?? [],
                pendingByRoom[activeRoom.id] ?? [],
            ),
        [activeRoom.id, activeRoom.messages, confirmedByRoom, pendingByRoom],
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
    }, [activeRoom.id, mergedMessages.length]);

    // Real-time delta sync setiap 2.5 detik + langsung saat tab aktif / koneksi pulih.
    useEffect(() => {
        let checking = false;
        const checkLive = async () => {
            if (
                checking ||
                document.visibilityState !== "visible" ||
                lightbox ||
                cameraOpen ||
                groupModal ||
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
                        only: ["room", "groups", "navStats"],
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

        const kickoff = window.setTimeout(() => void checkLive(), 2_000);
        const timer = window.setInterval(() => void checkLive(), 5_000);
        const onWake = () => void checkLive();
        window.addEventListener("focus", onWake);
        window.addEventListener("online", onWake);
        window.addEventListener(PULSE_NOT_EVENT, onWake);

        return () => {
            window.clearTimeout(kickoff);
            window.clearInterval(timer);
            window.removeEventListener("focus", onWake);
            window.removeEventListener("online", onWake);
            window.removeEventListener(PULSE_NOT_EVENT, onWake);
        };
    }, [lightbox, cameraOpen, groupModal]);

    const selectRoom = (target: TaskRow) => {
        setActiveRoomId(target.id);
        setMobileChatOpen(true);
        setActionsMsgId(null);
        setConfirmDeleteId(null);
        setPromoteMsgId(null);
        setReplyTo(null);
        setConfirmDeleteGroupId(null);
        nearBottomRef.current = true;

        if (target.unread_count > 0) {
            const readUrl =
                target.id === room.id
                    ? "/update-tim/read"
                    : `/update-tim/rooms/${target.id}/read`;
            router.post(
                readUrl,
                {},
                {
                    preserveState: true,
                    preserveScroll: true,
                    only: ["room", "groups", "navStats"],
                },
            );
        }
    };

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
        targetRoomId: number,
        endpoint: string,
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
        const consumedCount = sendTogether ? batch.length : 1;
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

        const res = await postInstantFormData(endpoint, fd);
        setPendingByRoom((prev) => ({
            ...prev,
            [targetRoomId]: (prev[targetRoomId] ?? []).filter(
                (m) => !batchTempIds.includes(m.id),
            ),
        }));

        if (!res.ok) {
            setPendingByRoom((prev) => ({
                ...prev,
                [targetRoomId]: (prev[targetRoomId] ?? []).filter(
                    (m) => !restTempIds.includes(m.id),
                ),
            }));
            blobUrls.forEach((u) => URL.revokeObjectURL(u));
            if (text && index === 0) {
                setDraft((cur) => (cur.trim() === "" ? text : cur));
            }
            setFileNotice(res.error ?? "Gagal mengirim pesan.");
            endUpload();
            return;
        }

        if (res.messages && res.messages.length > 0) {
            setConfirmedByRoom((prev) => ({
                ...prev,
                [targetRoomId]: [...(prev[targetRoomId] ?? []), ...res.messages!],
            }));
        }

        const rest = sendTogether ? [] : queue.slice(1);
        if (!cancelledRef.current && rest.length > 0) {
            await sendQueue(
                targetRoomId,
                endpoint,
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
            only: ["room", "groups", "navStats"],
            showProgress: false,
            async: true,
        });
    };

    const submit = (e?: React.FormEvent) => {
        if (e) e.preventDefault();
        const msg = draft.trim();
        if (!msg && files.length === 0) return;

        const targetRoomId = activeRoom.id;
        const endpoint =
            targetRoomId === room.id
                ? "/update-tim/messages"
                : `/update-tim/rooms/${targetRoomId}/messages`;

        const queuedFiles = files;
        const curReply = replyTo;
        const scopeOpts = {
            note: isDailyNote,
            scope: targetRoomId === room.id ? permScope : ("none" as const),
            category: permCategory,
            priority: permPriority,
            batchKey:
                targetRoomId === room.id && permScope !== "none"
                    ? `${Date.now()}-${Math.random().toString(36).slice(2, 8)}`
                    : null,
        };

        const tempBase = Math.floor(Date.now() * 10 + Math.random() * 100);
        const { items: optimistic, blobUrls } = buildOptimisticMessages({
            user: auth?.user ?? null,
            text: msg,
            files: queuedFiles,
            replyTo: curReply,
            isDailyNote: isDailyNote || scopeOpts.scope !== "none",
            tempBase,
        });

        nearBottomRef.current = true;
        setPendingByRoom((prev) => ({
            ...prev,
            [targetRoomId]: [...(prev[targetRoomId] ?? []), ...optimistic],
        }));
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
            targetRoomId,
            endpoint,
            queuedFiles,
            msg,
            curReply?.id ?? null,
            scopeOpts,
            optimistic.map((m) => m.id),
            blobUrls,
        );
    };

    const deleteMessage = (msgId: number) => {
        const url = isSystemRoom
            ? `/update-tim/messages/${msgId}`
            : `/update-tim/rooms/${activeRoom.id}/messages/${msgId}`;
        router.delete(url, {
            preserveScroll: true,
            onSuccess: () => setConfirmDeleteId(null),
        });
    };

    const promoteMessage = (msgId: number) => {
        const url = isSystemRoom
            ? `/update-tim/messages/${msgId}/promote`
            : `/update-tim/rooms/${activeRoom.id}/messages/${msgId}/promote`;
        router.post(
            url,
            {
                scope: promoteScope,
                category: promoteCategory,
                priority: promotePriority,
            },
            {
                preserveScroll: true,
                onSuccess: () => setPromoteMsgId(null),
            },
        );
    };

    return (
        <>
            <Head title="Update Tim — Junso CRM" />

            <div
                className={`min-h-0 flex-1 overflow-hidden bg-surface ${
                    showSidebar
                        ? "grid grid-cols-1 lg:grid-cols-[300px_minmax(0,1fr)]"
                        : "flex flex-col"
                }`}
            >
                {showSidebar && (
                    <aside
                        className={`${
                            mobileChatOpen ? "hidden lg:flex" : "flex"
                        } min-h-0 flex-col border-b border-border-subtle bg-surface lg:border-r lg:border-b-0`}
                    >
                        <div className="flex items-center justify-between gap-2 border-b border-border-subtle px-3.5 py-3">
                            <div>
                                <p className="text-xs font-semibold text-text-primary">
                                    Ruang Chat Tim
                                </p>
                                <p className="text-[11px] text-text-muted">
                                    {allRooms.length} ruang aktif
                                </p>
                            </div>
                            {canCreateGroup && (
                                <button
                                    type="button"
                                    onClick={() =>
                                        setGroupModal({ mode: "create" })
                                    }
                                    className="inline-flex h-8 items-center gap-1 rounded-xl bg-navy px-2.5 text-[11px] font-semibold text-white hover:bg-navy-hover"
                                >
                                    <Plus className="h-3.5 w-3.5" />
                                    <span>Buat Grup</span>
                                </button>
                            )}
                        </div>

                        <div className="min-h-0 flex-1 divide-y divide-border-subtle overflow-y-auto">
                            {allRooms.map((item) => {
                                const selected = item.id === activeRoom.id;
                                const itemSys = item.id === room.id;
                                const last =
                                    item.messages.length > 0
                                        ? item.messages[item.messages.length - 1]
                                        : null;
                                const preview = last
                                    ? `${last.is_mine ? "Anda: " : `${last.sender_name}: `}${last.message}`
                                    : item.description || "Belum ada pesan";

                                return (
                                    <button
                                        key={item.id}
                                        type="button"
                                        onClick={() => selectRoom(item)}
                                        className={`flex w-full items-start gap-2.5 px-3.5 py-3 text-left transition-colors ${
                                            selected
                                                ? "border-l-[3px] border-l-navy bg-indigo-50/75"
                                                : "hover:bg-surface-muted/60"
                                        }`}
                                    >
                                        <GroupRoomAvatar
                                            type={
                                                item.room_avatar_type ??
                                                (itemSys
                                                    ? "all_team"
                                                    : item.is_assistant_room
                                                      ? "daily_assistant"
                                                      : "custom_group")
                                            }
                                            size={38}
                                            title={item.title}
                                            className="mt-0.5 shadow-2xs ring-1 ring-navy/15"
                                        />
                                        <div className="min-w-0 flex-1">
                                            <div className="flex items-center justify-between gap-1.5">
                                                <p className="flex min-w-0 items-center gap-1 text-xs font-semibold text-text-primary">
                                                    {itemSys && (
                                                        <Lock className="h-3 w-3 shrink-0 text-navy" />
                                                    )}
                                                    <span className="truncate">
                                                        {item.title}
                                                    </span>
                                                </p>
                                                {last && (
                                                    <span className="tabular-nums shrink-0 text-[10px] text-text-muted">
                                                        {formatClock(
                                                            last.created_at,
                                                        )}
                                                    </span>
                                                )}
                                            </div>
                                            <p className="mt-0.5 truncate text-[11px] text-text-muted">
                                                {itemSys
                                                    ? `Semua tim · ${memberCount} akun`
                                                    : `Grup · ${item.member_count ?? 0} anggota`}
                                            </p>
                                            <div className="mt-0.5 flex items-center justify-between gap-1.5">
                                                <p className="truncate text-[11px] text-text-primary/80">
                                                    {preview}
                                                </p>
                                                {item.unread_count > 0 && (
                                                    <span className="tabular-nums inline-flex h-4 min-w-[16px] shrink-0 items-center justify-center rounded-full bg-navy px-1 text-[10px] font-semibold text-white">
                                                        {item.unread_count}
                                                    </span>
                                                )}
                                            </div>
                                        </div>
                                    </button>
                                );
                            })}
                        </div>
                    </aside>
                )}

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
                    className={`relative min-h-0 min-w-0 flex-1 flex-col overflow-hidden bg-[#F3F5F9] ${
                        showSidebar && !mobileChatOpen ? "hidden lg:flex" : "flex"
                    }`}
                >
                    {draggingFile && (
                        <div className="pointer-events-none absolute inset-3 z-30 flex flex-col items-center justify-center rounded-[10px] border-2 border-dashed border-navy bg-indigo-50/90 text-center">
                            <Paperclip className="mb-2 h-7 w-7 text-navy" />
                            <p className="text-sm font-semibold text-navy">
                                Lepaskan file di sini
                            </p>
                            <p className="text-xs text-text-muted">
                                Sampai {MAX_FILES} file. File maks. {DOC_MAX_MB}{" "}
                                MB, video maks. {VIDEO_MAX_MB} MB
                            </p>
                        </div>
                    )}

                    {/* Header ruang aktif */}
                    <header className="flex flex-wrap items-center justify-between gap-2 border-b border-border-subtle bg-surface px-4 py-3">
                        <div className="flex min-w-0 items-center gap-2.5">
                            {showSidebar && (
                                <button
                                    type="button"
                                    onClick={() => setMobileChatOpen(false)}
                                    aria-label="Kembali ke daftar grup"
                                    className="rounded-xl border border-border-subtle p-1.5 text-text-primary hover:bg-surface-muted lg:hidden"
                                >
                                    <ArrowLeft className="h-4 w-4" />
                                </button>
                            )}
                            <GroupRoomAvatar
                                type={
                                    activeRoom.room_avatar_type ??
                                    (isSystemRoom
                                        ? "all_team"
                                        : activeRoom.is_assistant_room
                                          ? "daily_assistant"
                                          : "custom_group")
                                }
                                size={38}
                                title={activeRoom.title}
                                className="shadow-2xs ring-1 ring-navy/15"
                            />
                            <div className="min-w-0">
                                <div className="flex flex-wrap items-center gap-1.5">
                                    <h1 className="truncate text-sm font-semibold text-text-primary">
                                        {activeRoom.title}
                                    </h1>
                                    {isSystemRoom ? (
                                        <span className="inline-flex items-center gap-1 rounded-full border border-indigo-200 bg-indigo-50 px-2 py-0.5 text-[11px] font-semibold text-navy">
                                            <Users className="h-3 w-3" />
                                            Grup Semua Tim
                                        </span>
                                    ) : (
                                        <span className="inline-flex items-center gap-1 rounded-full border border-sky-200 bg-sky-50 px-2 py-0.5 text-[11px] font-semibold text-sky-800">
                                            Grup · {activeRoom.member_count ?? 0}{" "}
                                            anggota
                                        </span>
                                    )}
                                </div>
                                <p className="line-clamp-1 text-[11px] text-text-muted">
                                    {isSystemRoom
                                        ? `Owner, Admin & Karyawan (${memberCount} akun aktif) · Pengirim dapat hapus pesannya sendiri`
                                        : `Grup Tim (dibuat Admin) · ${(activeRoom.recipients ?? []).map((r) => r.name).join(", ") || `${activeRoom.member_count ?? 0} anggota`}`}
                                </p>
                            </div>
                        </div>

                        <div className="flex w-full flex-wrap items-center justify-end gap-1.5 sm:w-auto">
                            {canCreateGroup && !isSystemRoom && (
                                <>
                                    <button
                                        type="button"
                                        onClick={() =>
                                            setGroupModal({
                                                mode: "edit",
                                                group: activeRoom,
                                            })
                                        }
                                        className="inline-flex h-8 items-center gap-1 rounded-xl border border-border-subtle bg-surface px-2.5 text-[11px] font-semibold text-text-primary hover:bg-surface-muted"
                                    >
                                        <Pencil className="h-3 w-3" />
                                        <span>Edit Grup</span>
                                    </button>
                                    {confirmDeleteGroupId === activeRoom.id ? (
                                        <span className="inline-flex h-8 items-center gap-1.5 rounded-xl bg-rose-600 px-2.5 text-[11px] font-semibold text-white">
                                            <span>Hapus grup?</span>
                                            <button
                                                type="button"
                                                onClick={() => {
                                                    router.delete(
                                                        `/update-tim/groups/${activeRoom.id}`,
                                                        {
                                                            onSuccess: () => {
                                                                setConfirmDeleteGroupId(
                                                                    null,
                                                                );
                                                                setActiveRoomId(
                                                                    room.id,
                                                                );
                                                            },
                                                        },
                                                    );
                                                }}
                                                className="underline"
                                            >
                                                Ya
                                            </button>
                                            <button
                                                type="button"
                                                onClick={() =>
                                                    setConfirmDeleteGroupId(null)
                                                }
                                            >
                                                Batal
                                            </button>
                                        </span>
                                    ) : (
                                        <button
                                            type="button"
                                            onClick={() =>
                                                setConfirmDeleteGroupId(
                                                    activeRoom.id,
                                                )
                                            }
                                            className="inline-flex h-8 items-center gap-1 rounded-xl border border-rose-200 bg-rose-50 px-2.5 text-[11px] font-semibold text-rose-700 hover:bg-rose-100"
                                        >
                                            <Trash2 className="h-3 w-3" />
                                            <span>Hapus</span>
                                        </button>
                                    )}
                                </>
                            )}

                            <div className="relative w-full sm:w-56">
                                <Search className="pointer-events-none absolute top-1/2 left-2.5 h-3.5 w-3.5 -translate-y-1/2 text-text-muted" />
                                <input
                                    type="search"
                                    value={search}
                                    onChange={(e) => setSearch(e.target.value)}
                                    placeholder="Cari update di ruang ini..."
                                    className="h-8 w-full rounded-lg border border-border-subtle bg-surface-muted/60 pr-3 pl-8 text-[14px] sm:text-[13px] text-text-primary outline-none focus:border-navy focus:bg-surface"
                                />
                            </div>
                        </div>
                    </header>

                    {/* Area pesan */}
                    <div
                        onScroll={(e) => {
                            const el = e.currentTarget;
                            nearBottomRef.current =
                                el.scrollHeight -
                                    el.scrollTop -
                                    el.clientHeight <
                                110;
                        }}
                        className="wa-chat-canvas min-h-0 flex-1 overflow-x-hidden overflow-y-auto px-3 pt-3 pb-16 sm:px-6 sm:pt-4 sm:pb-16 lg:px-10 xl:px-14"
                    >
                        <div className="mx-auto mb-3 max-w-xl rounded-lg border border-border-subtle/80 bg-white/95 px-4 py-2 text-center shadow-[0_1px_2px_rgba(15,23,42,0.04)]">
                            <p className="text-xs font-semibold text-text-primary">
                                {isSystemRoom
                                    ? "Ruang Update Terbaru Semua Tim"
                                    : activeRoom.title}
                            </p>
                            {activeRoom.description && (
                                <p className="mt-0.5 text-[11px] text-text-muted">
                                    {activeRoom.description}
                                </p>
                            )}
                        </div>

                        {visibleMessages.length === 0 ? (
                            <div className="py-8 text-center text-xs text-text-muted">
                                {search.trim()
                                    ? "Tidak ada pesan yang cocok dengan pencarian."
                                    : "Belum ada update. Kirim update terbaru di bawah."}
                            </div>
                        ) : (
                            visibleMessages.map((msg, idx) => {
                                const curDateKey = getWibDateKey(
                                    msg.created_at,
                                );
                                const prevDateKey =
                                    idx > 0
                                        ? getWibDateKey(
                                              visibleMessages[idx - 1]
                                                  .created_at,
                                          )
                                        : "";
                                const showDateDivider =
                                    Boolean(curDateKey) &&
                                    curDateKey !== prevDateKey;
                                const msgClock = formatClock(msg.created_at);
                                const msgFullWib =
                                    msg.created_full_label ||
                                    formatFullDateTimeWib(msg.created_at);

                                const menuNode = (
                                    <MessageActionMenu
                                        msg={msg}
                                        isOpen={actionsMsgId === msg.id}
                                        onToggleOpen={() => {
                                            setConfirmDeleteId(null);
                                            setActionsMsgId(
                                                actionsMsgId === msg.id
                                                    ? null
                                                    : msg.id,
                                            );
                                        }}
                                        onClose={() => {
                                            setActionsMsgId(null);
                                            setConfirmDeleteId(null);
                                        }}
                                        openUpward={
                                            idx >= visibleMessages.length - 2
                                        }
                                        showReply={msg.id > 0}
                                        showPromote={
                                            msg.id > 0 &&
                                            !msg.routed_task_id &&
                                            categories.length > 0
                                        }
                                        showForward={false}
                                        showDelete={
                                            msg.id > 0 &&
                                            Boolean(msg.can_delete)
                                        }
                                        confirmDelete={
                                            confirmDeleteId === msg.id
                                        }
                                        onReply={() => {
                                            setReplyTo(msg);
                                            inputRef.current?.focus();
                                        }}
                                        onPromote={() =>
                                            setPromoteMsgId(
                                                promoteMsgId === msg.id
                                                    ? null
                                                    : msg.id,
                                            )
                                        }
                                        onRequestDelete={() =>
                                            setConfirmDeleteId(msg.id)
                                        }
                                        onConfirmDelete={() =>
                                            deleteMessage(msg.id)
                                        }
                                        onCancelDelete={() =>
                                            setConfirmDeleteId(null)
                                        }
                                    />
                                );

                                if (msg.is_bot) {
                                    const botClock = formatClock(msg.created_at);
                                    const botFullWib = formatFullDateTimeWib(
                                        msg.created_at,
                                    );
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
                                            <div className="flex items-start gap-2.5">
                                                <AssistantAvatar
                                                    size={36}
                                                    shape="circle"
                                                    className="mt-0.5 ring-1 ring-border-subtle"
                                                />
                                                <div className="min-w-0 max-w-2xl flex-1 rounded-[10px] rounded-tl-md border border-border-subtle bg-surface px-4 py-3 text-xs text-text-primary">
                                                    <div className="flex flex-wrap items-center justify-between gap-2 border-b border-border-subtle pb-2">
                                                        <div className="flex items-center gap-2">
                                                            <span className="text-[13px] font-semibold tracking-tight text-navy">
                                                                {msg.sender_name}
                                                            </span>
                                                            <span className="rounded-md border border-border-subtle bg-surface-muted px-2 py-0.5 text-[11px] font-medium text-text-secondary">
                                                                {msg.sender_role_label ||
                                                                    "Otomatis"}
                                                            </span>
                                                        </div>
                                                        <span
                                                            title={botFullWib}
                                                            className="text-[11px] text-text-muted tabular-nums"
                                                        >
                                                            {botClock
                                                                ? `${botClock} WIB`
                                                                : ""}
                                                        </span>
                                                    </div>
                                                    <AssistantBotMessage
                                                        text={msg.message}
                                                        collapseAfter={18}
                                                        className="mt-2.5"
                                                    />
                                                </div>
                                            </div>
                                        </Fragment>
                                    );
                                }

                                const prevMsg =
                                    idx > 0 ? visibleMessages[idx - 1] : null;
                                const isFirstInGroup =
                                    showDateDivider ||
                                    prevMsg === null ||
                                    Boolean(prevMsg.is_bot) ||
                                    prevMsg.user_id !== msg.user_id ||
                                    prevMsg.is_mine !== msg.is_mine;
                                const hasImageMedia = Boolean(
                                    msg.attachment_url &&
                                        msg.attachment_is_image,
                                );
                                const hasVideoMedia = Boolean(
                                    msg.attachment_url &&
                                        msg.attachment_is_video,
                                );
                                const hasMediaFrame =
                                    hasImageMedia || hasVideoMedia;
                                const hasFileMedia = Boolean(
                                    msg.attachment_url && !hasMediaFrame,
                                );
                                const photoOnlyOverlay =
                                    hasImageMedia &&
                                    !msg.message.trim() &&
                                    !msg.routed_task_id &&
                                    promoteMsgId !== msg.id;
                                const inlineTimestamp =
                                    !msg.attachment_url &&
                                    !msg.routed_task_id &&
                                    promoteMsgId !== msg.id &&
                                    isSimpleInlineChatText(msg.message);
                                const rowGapClass =
                                    idx === 0 || showDateDivider
                                        ? ""
                                        : isFirstInGroup
                                          ? "mt-2.5"
                                          : "mt-[3px]";

                                return (
                                    <Fragment key={msg.id}>
                                        {showDateDivider && (
                                            <div className="my-3 flex justify-center">
                                                <span className="rounded-lg border border-border-subtle/80 bg-white/95 px-3 py-1 text-[11px] font-medium text-text-secondary shadow-[0_1px_2px_rgba(15,23,42,0.04)]">
                                                    {formatChatDateDivider(
                                                        curDateKey,
                                                        todayDate,
                                                    )}
                                                </span>
                                            </div>
                                        )}
                                        <div
                                            className={`group flex min-w-0 max-w-full items-start gap-2.5 px-1.5 sm:gap-3 ${rowGapClass} ${
                                                msg.is_mine
                                                    ? "justify-end"
                                                    : "justify-start"
                                            }`}
                                        >
                                            {!msg.is_mine &&
                                                (isFirstInGroup ? (
                                                    <RolePersonAvatar
                                                        variant={
                                                            msg.sender_role ===
                                                            "owner"
                                                                ? "owner"
                                                                : msg.sender_role ===
                                                                    "administrator"
                                                                  ? "admin"
                                                                  : "karyawan"
                                                        }
                                                        avatarUrl={
                                                            msg.sender_avatar_url
                                                        }
                                                        preset={
                                                            msg.sender_avatar_preset
                                                        }
                                                        size="sm"
                                                        title={`${msg.sender_name} (${msg.sender_role_label})`}
                                                    />
                                                ) : (
                                                    <span
                                                        aria-hidden
                                                        className="w-7 shrink-0"
                                                    />
                                                ))}

                                            {msg.is_mine && menuNode}

                                            <div
                                                className={`relative min-w-0 [overflow-wrap:anywhere] ${
                                                    hasMediaFrame
                                                        ? "w-full max-w-[min(272px,calc(100%-4.5rem))] p-[5px] sm:w-[318px] sm:max-w-[84%]"
                                                        : hasFileMedia
                                                          ? "w-full max-w-[min(264px,calc(100%-4.5rem))] p-[6px] sm:w-[306px] sm:max-w-[84%]"
                                                          : "w-fit max-w-[84%] px-3 py-[7px] sm:max-w-[70%] lg:max-w-[62%]"
                                                } ${
                                                    msg.is_mine
                                                        ? `${bubbleMine} border border-[#C9D5EE]/85 shadow-[0_1px_0.5px_rgba(9,16,58,0.1)] ${
                                                              isFirstInGroup
                                                                  ? "rounded-[12px] rounded-tr-[2px]"
                                                                  : "rounded-[12px]"
                                                          }`
                                                        : `border border-border-subtle/85 bg-white text-text-primary shadow-[0_1px_0.5px_rgba(11,20,26,0.1)] ${
                                                              isFirstInGroup
                                                                  ? "rounded-[12px] rounded-tl-[2px]"
                                                                  : "rounded-[12px]"
                                                          }`
                                                }`}
                                            >
                                                {isFirstInGroup && (
                                                    <WhatsAppBubbleTail
                                                        mine={msg.is_mine}
                                                    />
                                                )}
                                                {msg.forwarded_from && (
                                                    <p
                                                        title={`Diteruskan dari ${msg.forwarded_from}`}
                                                        className={`mb-1 flex items-center gap-1 text-[11px] text-text-muted italic ${
                                                            hasMediaFrame ||
                                                            hasFileMedia
                                                                ? "px-1.5 pt-0.5"
                                                                : ""
                                                        }`}
                                                    >
                                                        <Forward className="h-3 w-3 shrink-0" />
                                                        <span className="max-w-[210px] truncate">
                                                            Diteruskan ·{" "}
                                                            {formatForwardedLabel(
                                                                msg.forwarded_from,
                                                            )}
                                                        </span>
                                                    </p>
                                                )}

                                                {!msg.is_mine &&
                                                    isFirstInGroup && (
                                                        <p
                                                            className={`mb-1 text-[12px] leading-snug font-semibold ${
                                                                hasMediaFrame ||
                                                                hasFileMedia
                                                                    ? "px-1.5 pt-0.5"
                                                                    : ""
                                                            } ${senderNameTone(msg.sender_role)}`}
                                                        >
                                                            {msg.sender_name}{" "}
                                                            <span className="text-[10.5px] font-normal text-text-muted">
                                                                ·{" "}
                                                                {
                                                                    msg.sender_role_label
                                                                }
                                                            </span>
                                                        </p>
                                                    )}

                                                {msg.reply_to && (
                                                    <div
                                                        className={`mb-1.5 rounded-[8px] border-l-[3px] px-2.5 py-1 text-[11.5px] ${
                                                            msg.is_mine
                                                                ? "border-navy bg-navy/[0.06] text-text-primary"
                                                                : "border-teal-600 bg-surface-muted/90 text-text-primary"
                                                        }`}
                                                    >
                                                        <p className="font-semibold text-navy">
                                                            {
                                                                msg.reply_to
                                                                    .sender_name
                                                            }
                                                        </p>
                                                        <p className="line-clamp-2 text-text-secondary">
                                                            {
                                                                msg.reply_to
                                                                    .excerpt
                                                            }
                                                        </p>
                                                    </div>
                                                )}

                                                {msg.attachment_url && (
                                                    <div
                                                        className={
                                                            photoOnlyOverlay
                                                                ? ""
                                                                : msg.message.trim()
                                                                  ? "mb-1.5"
                                                                  : "mb-1"
                                                        }
                                                    >
                                                        <AttachmentBlock
                                                            msg={msg}
                                                            mine={msg.is_mine}
                                                            onZoom={(
                                                                url,
                                                                name,
                                                            ) =>
                                                                setLightbox({
                                                                    url,
                                                                    name,
                                                                })
                                                            }
                                                            overlayTimestamp={
                                                                photoOnlyOverlay ? (
                                                                    <>
                                                                        <span
                                                                            title={
                                                                                msgFullWib
                                                                            }
                                                                        >
                                                                            {
                                                                                msgClock
                                                                            }
                                                                        </span>
                                                                        {msg.is_mine &&
                                                                            (msg.id >
                                                                            0 ? (
                                                                                <CheckCheck className="h-3.5 w-3.5 text-sky-300" />
                                                                            ) : (
                                                                                <Check className="h-3.5 w-3.5 opacity-80" />
                                                                            ))}
                                                                    </>
                                                                ) : undefined
                                                            }
                                                        />
                                                    </div>
                                                )}

                                                {photoOnlyOverlay ? null : inlineTimestamp ? (
                                                    <div className="flex flex-wrap items-end justify-between gap-x-2.5 gap-y-0.5">
                                                        <span className="text-[13.5px] leading-[1.42]">
                                                            {msg.message.trim()}
                                                        </span>
                                                        <span
                                                            title={msgFullWib}
                                                            className="ml-auto inline-flex shrink-0 translate-y-[1px] items-center gap-0.5 text-[10.5px] leading-none text-text-muted tabular-nums"
                                                        >
                                                            <span>
                                                                {msgClock}
                                                            </span>
                                                            {msg.is_mine &&
                                                                (msg.id > 0 ? (
                                                                    <CheckCheck className="h-3.5 w-3.5 text-[#2563EB]" />
                                                                ) : (
                                                                    <Check className="h-3.5 w-3.5 text-text-muted/80" />
                                                                ))}
                                                        </span>
                                                    </div>
                                                ) : (
                                                    <div
                                                        className={
                                                            hasMediaFrame ||
                                                            hasFileMedia
                                                                ? "px-1.5 pb-0.5"
                                                                : ""
                                                        }
                                                    >
                                                        {msg.message.trim() && (
                                                            <RichMessage
                                                                text={
                                                                    msg.message
                                                                }
                                                                tone="light"
                                                            />
                                                        )}

                                                        {msg.routed_task_id &&
                                                        role !==
                                                            "administrator" ? (
                                                            <a
                                                                href={`/tasks?task=${msg.routed_task_id}`}
                                                                className={`mt-1.5 inline-flex items-center gap-1 rounded-md border px-2 py-0.5 text-[11px] font-medium transition ${
                                                                    msg.is_mine
                                                                        ? "border-navy/15 bg-white/80 text-navy hover:bg-white"
                                                                        : "border-navy/15 bg-surface-muted/90 text-navy hover:bg-indigo-50"
                                                                }`}
                                                            >
                                                                Masuk NOT
                                                                {msg.routed_category_label
                                                                    ? ` · ${msg.routed_category_label}`
                                                                    : ""}{" "}
                                                                → Buka di NOT
                                                            </a>
                                                        ) : msg.routed_task_id ? (
                                                            <span
                                                                className={`mt-1.5 inline-flex items-center gap-1 rounded-md border px-2 py-0.5 text-[11px] font-medium ${
                                                                    msg.is_mine
                                                                        ? "border-navy/15 bg-white/80 text-navy"
                                                                        : "border-navy/15 bg-surface-muted/90 text-navy"
                                                                }`}
                                                            >
                                                                Masuk NOT
                                                                {msg.routed_category_label
                                                                    ? ` · ${msg.routed_category_label}`
                                                                    : ""}
                                                            </span>
                                                        ) : null}

                                                        <div className="mt-1 flex items-center justify-end gap-0.5 text-[10.5px] leading-none text-text-muted tabular-nums">
                                                            <span
                                                                title={
                                                                    msgFullWib
                                                                }
                                                            >
                                                                {msgClock}
                                                            </span>
                                                            {msg.is_mine &&
                                                                (msg.id > 0 ? (
                                                                    <CheckCheck className="h-3.5 w-3.5 text-[#2563EB]" />
                                                                ) : (
                                                                    <Check className="h-3.5 w-3.5 text-text-muted/80" />
                                                                ))}
                                                        </div>
                                                    </div>
                                                )}

                                                {promoteMsgId === msg.id && (
                                                    <div className="mt-2 space-y-1.5 rounded-xl border border-amber-200 bg-amber-50 p-2 text-[11px] text-slate-900">
                                                        <p className="font-bold text-amber-950">
                                                            Masukkan pesan ini
                                                            ke NOT:
                                                        </p>
                                                        <div className="flex flex-wrap gap-1.5">
                                                            <select
                                                                value={
                                                                    promoteCategory
                                                                }
                                                                onChange={(e) =>
                                                                    setPromoteCategory(
                                                                        e.target
                                                                            .value,
                                                                    )
                                                                }
                                                                className="rounded-lg border border-amber-300 bg-white px-2 py-1 text-[11px] font-semibold"
                                                            >
                                                                {categories.map(
                                                                    (cat) => (
                                                                        <option
                                                                            key={
                                                                                cat.value
                                                                            }
                                                                            value={
                                                                                cat.value
                                                                            }
                                                                        >
                                                                            {
                                                                                cat.label
                                                                            }
                                                                        </option>
                                                                    ),
                                                                )}
                                                            </select>
                                                            <select
                                                                value={
                                                                    promotePriority
                                                                }
                                                                onChange={(e) =>
                                                                    setPromotePriority(
                                                                        e.target
                                                                            .value as
                                                                            | "normal"
                                                                            | "high"
                                                                            | "urgent",
                                                                    )
                                                                }
                                                                className="rounded-lg border border-amber-300 bg-white px-2 py-1 text-[11px] font-semibold"
                                                            >
                                                                <option value="urgent">
                                                                    Urgen /
                                                                    Mendesak
                                                                </option>
                                                                <option value="high">
                                                                    Prioritas
                                                                    Tinggi
                                                                </option>
                                                                <option value="normal">
                                                                    Normal
                                                                </option>
                                                            </select>
                                                            <button
                                                                type="button"
                                                                onClick={() =>
                                                                    promoteMessage(
                                                                        msg.id,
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

                                            {!msg.is_mine && menuNode}
                                            {msg.is_mine &&
                                                (isFirstInGroup ? (
                                                    <RolePersonAvatar
                                                        variant={
                                                            msg.sender_role ===
                                                            "owner"
                                                                ? "owner"
                                                                : msg.sender_role ===
                                                                    "administrator"
                                                                  ? "admin"
                                                                  : "karyawan"
                                                        }
                                                        avatarUrl={
                                                            msg.sender_avatar_url ??
                                                            auth?.user
                                                                ?.avatar_url
                                                        }
                                                        preset={
                                                            msg.sender_avatar_preset ??
                                                            auth?.user
                                                                ?.avatar_preset
                                                        }
                                                        size="sm"
                                                        title={`${msg.sender_name} (${msg.sender_role_label})`}
                                                    />
                                                ) : (
                                                    <span
                                                        aria-hidden
                                                        className="w-7 shrink-0"
                                                    />
                                                ))}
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
                                                src={filePreviewUrls[i]!}
                                                alt={f.name}
                                                className="h-9 w-9 shrink-0 rounded-lg object-cover"
                                            />
                                        ) : (
                                            <div className="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg border border-border-subtle bg-surface-muted text-text-secondary">
                                                {isVideoFile(f) ? (
                                                    <Film className="h-4 w-4" />
                                                ) : (
                                                    <FileText className="h-4 w-4" />
                                                )}
                                            </div>
                                        )}
                                        <div className="min-w-0">
                                            <p className="truncate text-[11px] font-semibold text-text-primary">
                                                {f.name}
                                            </p>
                                            <p className="text-[10px] text-text-muted">
                                                {formatBytes(f.size)}
                                            </p>
                                        </div>
                                        <button
                                            type="button"
                                            onClick={() =>
                                                setFiles(
                                                    files.filter(
                                                        (_, j) => j !== i,
                                                    ),
                                                )
                                            }
                                            aria-label={`Hapus ${f.name}`}
                                            className="absolute top-1 right-1 rounded-md p-1 text-text-muted hover:bg-rose-50 hover:text-rose-600"
                                        >
                                            <X className="h-3 w-3" />
                                        </button>
                                    </li>
                                ))}
                            </ul>
                        </div>
                    )}

                    {draftVideos.length > 0 && (
                        <div className="border-t border-border-subtle bg-surface-muted/70 px-3.5 py-2">
                            <p className="mb-1.5 text-[11px] font-semibold text-text-muted">
                                Pratinjau video yang akan dikirim (
                                {draftVideos.length}):
                            </p>
                            <div className="grid max-w-xl grid-cols-1 gap-2 sm:grid-cols-2">
                                {draftVideos.slice(0, 2).map((video) => (
                                    <VideoCard
                                        key={video.url}
                                        video={video}
                                    />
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

                    {isSystemRoom && categories.length > 0 && (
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
                                        (val === "none" &&
                                            permScope === "none") ||
                                        (val !== "none" &&
                                            permScope !== "none")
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

                    {isReadOnlyBotRoom ? (
                        <div className="pb-safe flex shrink-0 items-center justify-center gap-2 border-t border-border-subtle bg-[#F0F2F5] px-4 pt-3 text-center text-[12px] text-text-muted sm:py-3">
                            <Bell className="h-3.5 w-3.5 shrink-0 text-navy" />
                            <span>
                                Saluran Notifikasi Otomatis · Hanya{" "}
                                {activeRoom.title} yang mengirim pembaruan di
                                ruang ini.
                            </span>
                        </div>
                    ) : (
                    <form
                        onSubmit={submit}
                        className="pb-safe flex shrink-0 flex-row items-end gap-1.5 border-t border-border-subtle bg-[#F0F2F5] px-2.5 py-2 sm:gap-2 sm:px-4 sm:py-2.5"
                    >
                        <input
                            ref={fileInputRef}
                            type="file"
                            multiple
                            className="hidden"
                            onChange={(e) =>
                                handlePickedFiles(
                                    Array.from(e.target.files ?? []),
                                )
                            }
                        />
                        <div className="flex shrink-0 items-center gap-0.5 sm:gap-1">
                            <button
                                type="button"
                                onClick={() => setCameraOpen(true)}
                                title="Buka Kamera Live"
                                aria-label="Kamera Live"
                                className="inline-flex h-9 w-9 shrink-0 items-center justify-center rounded-full text-text-secondary transition-colors duration-150 hover:bg-white hover:text-navy sm:w-auto sm:gap-1.5 sm:px-2.5 sm:text-[12.5px] sm:font-medium"
                            >
                                <Camera className="h-[18px] w-[18px] sm:h-4 sm:w-4" />
                                <span className="hidden sm:inline">Kamera</span>
                            </button>
                            <button
                                type="button"
                                onClick={() => fileInputRef.current?.click()}
                                title="Lampirkan foto, video, PDF, Excel, atau dokumen lainnya (maks. 20 file)"
                                aria-label="Lampirkan File"
                                className="inline-flex h-9 w-9 shrink-0 items-center justify-center rounded-full text-text-secondary transition-colors duration-150 hover:bg-white hover:text-navy sm:w-auto sm:gap-1.5 sm:px-2.5 sm:text-[12.5px] sm:font-medium"
                            >
                                <Paperclip className="h-[18px] w-[18px] sm:h-4 sm:w-4" />
                                <span className="hidden sm:inline">File</span>
                            </button>
                            {isSystemRoom && (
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
                                    aria-label="Tandai sebagai NOT"
                                    aria-pressed={
                                        isDailyNote || permScope !== "none"
                                    }
                                    className={`inline-flex h-9 w-9 shrink-0 items-center justify-center rounded-full transition-colors duration-150 sm:w-auto sm:gap-1.5 sm:px-2.5 sm:text-[12.5px] sm:font-medium ${
                                        isDailyNote || permScope !== "none"
                                            ? "bg-amber-100 font-semibold text-amber-900 ring-1 ring-amber-300/80"
                                            : "text-text-secondary hover:bg-white hover:text-navy"
                                    }`}
                                >
                                    <StickyNote className="h-[18px] w-[18px] sm:h-4 sm:w-4" />
                                    <span className="hidden sm:inline">NOT</span>
                                </button>
                            )}
                        </div>

                        <div className="flex min-w-0 flex-1 items-end gap-1.5 sm:gap-2">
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
                                placeholder={
                                    isSystemRoom
                                        ? "Ketik pesan untuk semua tim..."
                                        : `Kirim pesan ke ${activeRoom.title}...`
                                }
                                className="max-h-28 min-h-[38px] min-w-0 flex-1 resize-none rounded-[20px] border border-border-subtle/80 bg-white px-4 py-[8px] text-[14px] leading-[20px] text-text-primary shadow-[0_1px_1px_rgba(15,23,42,0.04)] outline-none transition-colors duration-150 placeholder:text-text-muted/80 focus:border-navy/40 focus:ring-2 focus:ring-navy/10 sm:text-[13.5px]"
                            />

                            <button
                                type="submit"
                                disabled={!draft.trim() && files.length === 0}
                                aria-label="Kirim pesan"
                                title="Kirim pesan (Enter)"
                                className={`inline-flex h-9 w-9 shrink-0 items-center justify-center rounded-full text-white shadow-xs transition-all duration-150 disabled:cursor-not-allowed disabled:bg-slate-300 disabled:text-white/90 ${accentBg}`}
                            >
                                <Send className="h-4 w-4 translate-x-[0.5px]" />
                            </button>
                        </div>
                    </form>
                    )}
                </section>
            </div>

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

            {canCreateGroup && groupModal && (
                <GroupFormModal
                    mode={groupModal.mode}
                    group={groupModal.group}
                    members={groupMembers}
                    onClose={() => setGroupModal(null)}
                />
            )}
        </>
    );
}

function GroupFormModal({
    mode,
    group,
    members,
    onClose,
}: {
    mode: "create" | "edit";
    group?: TaskRow;
    members: QuickAssigneeOption[];
    onClose: () => void;
}) {
    const [search, setSearch] = useState("");
    const form = useForm({
        name: mode === "edit" && group ? group.title : "",
        description: mode === "edit" && group ? (group.description ?? "") : "",
        member_ids:
            mode === "edit" && group
                ? (group.recipients ?? []).map((r) => r.id)
                : ([] as number[]),
    });

    const q = search.trim().toLowerCase();
    const filtered = q
        ? members.filter(
              (m) =>
                  m.name.toLowerCase().includes(q) ||
                  m.role_label.toLowerCase().includes(q),
          )
        : members;

    const toggleMember = (id: number) => {
        form.setData(
            "member_ids",
            form.data.member_ids.includes(id)
                ? form.data.member_ids.filter((v) => v !== id)
                : [...form.data.member_ids, id],
        );
    };

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        if (mode === "edit" && group) {
            form.patch(`/update-tim/groups/${group.id}`, {
                onSuccess: () => onClose(),
            });
        } else {
            form.post("/update-tim/groups", {
                onSuccess: () => onClose(),
            });
        }
    };

    return (
        <SidePanel
            title={mode === "edit" ? "Edit Grup Chat" : "Buat Grup Baru"}
            description="Khusus Administrator. Anggota terpilih bisa berdiskusi dan membuat NOT."
            onClose={onClose}
        >
            <form onSubmit={submit} className="space-y-4">
                <div>
                    <label
                        htmlFor="group-name-input"
                        className="mb-1 block text-xs font-semibold text-text-primary"
                    >
                        Nama Grup *
                    </label>
                    <input
                        id="group-name-input"
                        type="text"
                        required
                        autoFocus
                        value={form.data.name}
                        onChange={(e) => form.setData("name", e.target.value)}
                        placeholder="Misal: Tim Gudang & Event"
                        className="h-9 w-full rounded-lg border border-border-subtle px-3 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                    />
                    {form.errors.name && (
                        <p className="mt-1 text-[11px] text-rose-600">
                            {form.errors.name}
                        </p>
                    )}
                </div>

                {mode === "create" && (
                    <div>
                        <label
                            htmlFor="group-desc-input"
                            className="mb-1 block text-xs font-semibold text-text-primary"
                        >
                            Keterangan Grup (opsional)
                        </label>
                        <input
                            id="group-desc-input"
                            type="text"
                            value={form.data.description}
                            onChange={(e) =>
                                form.setData("description", e.target.value)
                            }
                            placeholder="Topik singkat atau tujuan grup..."
                            className="h-9 w-full rounded-lg border border-border-subtle px-3 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                        />
                    </div>
                )}

                <div>
                    <div className="mb-1.5 flex items-center justify-between">
                        <span className="text-xs font-semibold text-text-primary">
                            Pilih Anggota ({form.data.member_ids.length} dipilih)
                        </span>
                    </div>
                    <div className="relative mb-2">
                        <Search className="pointer-events-none absolute top-1/2 left-2.5 h-3.5 w-3.5 -translate-y-1/2 text-text-muted" />
                        <input
                            type="search"
                            value={search}
                            onChange={(e) => setSearch(e.target.value)}
                            placeholder="Cari nama atau peran..."
                            className="h-8 w-full rounded-lg border border-border-subtle bg-surface-muted/60 pr-2.5 pl-8 text-[14px] sm:text-[13px] outline-none focus:border-navy focus:bg-surface"
                        />
                    </div>
                    <ul className="max-h-60 divide-y divide-border-subtle overflow-y-auto rounded-xl border border-border-subtle">
                        {filtered.map((m) => {
                            const checked = form.data.member_ids.includes(m.id);
                            return (
                                <li key={m.id}>
                                    <button
                                        type="button"
                                        onClick={() => toggleMember(m.id)}
                                        className={`flex w-full items-center gap-2.5 px-3 py-2 text-left text-xs ${
                                            checked
                                                ? "bg-indigo-50/70"
                                                : "hover:bg-surface-muted/60"
                                        }`}
                                    >
                                        <RolePersonAvatar
                                            variant={
                                                m.role_label === "Owner"
                                                    ? "owner"
                                                    : "karyawan"
                                            }
                                            avatarUrl={m.avatar_url}
                                            preset={m.avatar_preset}
                                            size="sm"
                                        />
                                        <span className="min-w-0 flex-1">
                                            <span className="block truncate font-semibold text-text-primary">
                                                {m.name}
                                            </span>
                                            <span className="block text-[11px] text-text-muted">
                                                {m.role_label}
                                            </span>
                                        </span>
                                        <span
                                            aria-hidden
                                            className={`flex h-4.5 w-4.5 shrink-0 items-center justify-center rounded border ${
                                                checked
                                                    ? "border-navy bg-navy text-white"
                                                    : "border-border-subtle bg-surface"
                                            }`}
                                        >
                                            {checked && (
                                                <Check className="h-3 w-3" />
                                            )}
                                        </span>
                                    </button>
                                </li>
                            );
                        })}
                    </ul>
                    {form.errors.member_ids && (
                        <p className="mt-1 text-[11px] text-rose-600">
                            {form.errors.member_ids}
                        </p>
                    )}
                </div>

                <div className="flex items-center justify-end gap-2 border-t border-border-subtle pt-3">
                    <button
                        type="button"
                        onClick={onClose}
                        className="h-9 rounded-xl border border-border-subtle px-3.5 text-xs font-semibold text-text-muted hover:text-text-primary"
                    >
                        Batal
                    </button>
                    <button
                        type="submit"
                        disabled={
                            form.processing ||
                            !form.data.name.trim() ||
                            form.data.member_ids.length === 0
                        }
                        className="h-9 rounded-xl bg-navy px-4 text-xs font-semibold text-white hover:bg-navy-hover disabled:opacity-50"
                    >
                        {form.processing
                            ? "Menyimpan..."
                            : mode === "edit"
                              ? "Simpan Perubahan"
                              : "Buat Grup"}
                    </button>
                </div>
            </form>
        </SidePanel>
    );
}
