import { Head, Link, router, useForm, usePage } from "@inertiajs/react";
import {
    Archive,
    ArrowLeft,
    Bell,
    CalendarDays,
    CalendarRange,
    Camera,
    Clapperboard,
    Radio,
    MessagesSquare,
    SlidersHorizontal,
    StickyNote,
    Check,
    CheckCheck,
    CheckCircle2,
    CheckSquare,
    ChevronDown,
    ChevronUp,
    CopyPlus,
    Download,
    Flag,
    FileText,
    MapPin,
    MessageCircle,
    MessageSquare,
    Paperclip,
    Pin,
    PinOff,
    Plus,
    Reply,
    RotateCcw,
    Search,
    Send,
    Trash2,
    Users,
    X,
    Film,
    Forward,
    Eye,
    EyeOff,
    Lock,
    MoreVertical,
    UploadCloud,
} from "lucide-react";
import { Fragment, lazy, Suspense, useCallback, useEffect, useMemo, useRef, useState } from "react";
import { useModalBehavior } from "@/hooks/use-modal-behavior";
import { LiveCameraModal } from "@/components/live-camera-modal";
import { useConfirmDialog } from "@/components/confirm-dialog";
import { AssistantAvatar } from "@/components/assistant-avatar";
import {
    AttachmentBlock,
    formatChatDateDivider,
    formatClock,
    formatFullDateTimeWib,
    formatSidebarDateTime,
    getWibDateKey,
    isSimpleInlineChatText,
    senderNameTone,
    WhatsAppBubbleTail,
} from "@/components/not/attachment-block";
import type { TaskMessageRow, TaskRow } from "@/components/not/attachment-block";
import { SidePanel } from "@/components/side-panel";
import { NotesFeed } from "@/components/not/notes-feed";
import type { NoteRow } from "@/components/not/notes-feed";
import {
    NotOnboarding,
    useNotOnboarding,
} from "@/components/not/not-onboarding";
import { AssistantBotMessage } from "@/components/not/assistant-bot-message";
import { RichMessage, VideoCard } from "@/components/not/rich-message";
import { ForwardModal } from "@/components/not/forward-modal";
import { MessageActionMenu } from "@/components/not/message-action-menu";
import { PhotoZoomLightbox } from "@/components/not/photo-zoom-lightbox";
import {
    attachmentProblem,
    DOC_MAX_MB,
    formatBytes,
    isVideoFile,
    MAX_FILES,
    VIDEO_MAX_MB,
} from "@/components/not/file-rules";
import { GroupRoomAvatar } from "@/components/not/group-room-avatar";
import { RecipientPicker } from "@/components/not/recipient-picker";
import {
    formatRange,
    ScheduleBoard,
    ScheduleEditModal,
} from "@/components/not/schedule-board";
import type { SchedulePayload } from "@/components/not/schedule-board";
import type { HostLivePayload } from "@/components/not/host-live-board";
import { PULSE_NOT_EVENT } from "@/hooks/use-realtime-pulse";
import type { UploadBoardData } from "@/components/not/upload-board";
import type { ContentPlannerPayload } from "@/components/not/content-planner-board";
import {
    findUrls,
    isShortTikTok,
    videosInText,
} from "@/components/not/video-links";
import type { WeeklyRecapRow } from "@/components/weekly-recap";
import {
    isStaffNavigablePath,
    RolePersonAvatar,
} from "@/components/owner-note-widgets";
import {
    buildOptimisticMessages,
    formatForwardedLabel,
    mergeChatMessages,
    postInstantFormData,
} from "@/lib/instant-chat";
import { useNotAppBack } from "@/lib/not-app-back";
import { isNotAppMode } from "@/lib/not-app-mode";

// Tab besar NOT dimuat hanya saat dibuka, supaya NOT di HP terbuka lebih cepat.
const HostLiveBoard = lazy(() => import("@/components/not/host-live-board").then((m) => ({ default: m.HostLiveBoard })));
const ContentPlannerBoard = lazy(() => import("@/components/not/content-planner-board").then((m) => ({ default: m.ContentPlannerBoard })));
const UploadBoard = lazy(() => import("@/components/not/upload-board").then((m) => ({ default: m.UploadBoard })));
const WeeklyRecapModal = lazy(() => import("@/components/weekly-recap").then((m) => ({ default: m.WeeklyRecapModal })));

function BoardLoading() {
    return (
        <div className="space-y-2 p-4" aria-busy="true" aria-label="Memuat">
            {[0, 1, 2, 3].map((i) => (
                <div key={i} className="h-16 animate-pulse rounded-xl bg-surface-muted" />
            ))}
        </div>
    );
}
import type {
    QuickAssigneeOption,
    QuickGroupOption,
    SharedProps,
    TaskPriorityCode,
    TaskStatusCode,
} from "@/types";

type TasksPageProps = SharedProps & {
    globalRoom?: TaskRow | null;
    tasks: TaskRow[];
    selectedTaskId: number | null;
    canAssign: boolean;
    canCreateNote?: boolean;
    employees: QuickAssigneeOption[];
    todayDate: string;
    filters: {
        date: string;
        status: string;
        assignee: string;
        view?: "active" | "archive" | "notes" | "hidden";
        category?: string;
        mode?: "chat" | "week" | "timeline" | "live" | "content" | "upload";
    };
    schedule?: SchedulePayload | null;
    hostLive?: HostLivePayload | null;
    contentPlanner?: ContentPlannerPayload | null;
    uploadContent?: UploadBoardData | null;
    notes?: NoteRow[];
    notesCount?: number;
    archiveDays?: number;
    archivedCount?: number;
    hiddenCount?: number;
    dailyRoutineCount?: number;
    weeklyRecaps?: WeeklyRecapRow[];
    selectedRecapId?: number | null;
    stats: {
        total_all: number;
        today_total: number;
        pending: number;
        in_progress: number;
        submitted: number;
        completed: number;
        revision: number;
    };
    statuses: Array<{ value: TaskStatusCode; label: string }>;
    priorities: Array<{ value: TaskPriorityCode; label: string }>;
    categories: Array<{ value: string; label: string }>;
    errors?: Record<string, string>;
};

function getInitials(name: string): string {
    return name
        .split(" ")
        .filter(Boolean)
        .slice(0, 2)
        .map((p) => p[0]?.toUpperCase() ?? "")
        .join("");
}

function statusPillClass(s: TaskStatusCode): string {
    switch (s) {
        case "completed":
            return "border-emerald-200 bg-emerald-50 text-emerald-700";
        case "submitted":
            return "border-indigo-200 bg-indigo-50 text-navy";
        case "in_progress":
            return "border-sky-200 bg-sky-50 text-sky-700";
        case "revision":
            return "border-rose-200 bg-rose-50 text-rose-700";
        default:
            return "border-amber-200 bg-amber-50 text-amber-800";
    }
}

function statusDotClass(s: TaskStatusCode): string {
    switch (s) {
        case "completed":
            return "bg-emerald-500";
        case "submitted":
            return "bg-indigo-600";
        case "in_progress":
            return "bg-sky-500";
        case "revision":
            return "bg-rose-500";
        default:
            return "bg-amber-500";
    }
}

function priorityPillClass(p: TaskPriorityCode): string {
    if (p === "urgent") return "border-rose-200 bg-rose-50 text-rose-700";
    if (p === "high") return "border-amber-200 bg-amber-50 text-amber-800";
    return "border-border-subtle bg-surface-muted text-text-muted";
}

// Aplikasi HP: penanda data terakhir tetap diingat saat pindah ke Profil Akun dan kembali,
// supaya halaman lama dari riwayat langsung disegarkan.
const appPulse: { current: string | null } = { current: null };

export default function TasksIndex() {
    const {
        globalRoom = null,
        tasks,
        selectedTaskId,
        canAssign,
        canCreateNote = true,
        employees,
        todayDate,
        filters,
        stats,
        statuses,
        priorities,
        categories,
        archiveDays = 7,
        archivedCount = 0,
        hiddenCount = 0,
        dailyRoutineCount = 0,
        weeklyRecaps = [],
        selectedRecapId = null,
        schedule = null,
        hostLive = null,
        contentPlanner = null,
        uploadContent = null,
        notes = [],
        notesCount = 0,
        auth,
        errors = {},
    } = usePage<TasksPageProps>().props;
    const mode = filters.mode ?? "chat";
    const notApp = isNotAppMode();
    const boardHeightClass = "min-h-0 flex-1";
    const boardFrameClass = notApp
        ? "rounded-none border-0 bg-surface lg:rounded-[10px] lg:border lg:border-border-subtle lg:shadow-xs"
        : "bg-surface";
    const isNotesView = filters.view === "notes";
    const [guideOpen, , closeGuide] = useNotOnboarding();
    const [showFilters, setShowFilters] = useState(false);
    const [scheduleEditOpen, setScheduleEditOpen] = useState(false);
    const { ask: askConfirm, dialog: confirmDialog } = useConfirmDialog();
    const activeFilterCount =
        (filters.category && filters.category !== "all" ? 1 : 0) +
        (filters.status !== "all" ? 1 : 0) +
        (filters.assignee !== "all" ? 1 : 0) +
        (filters.view === "archive" || filters.view === "hidden" ? 1 : 0);

    const isOwner = canAssign;
    const accentBg = "bg-navy hover:bg-navy-hover";
    const bubbleMine = "bg-[#E2E9F7] text-text-primary";
    const activeRowClass = "bg-navy/[0.06] border-l-[3px] border-l-navy";

    const [extraDirectRooms, setExtraDirectRooms] = useState<TaskRow[]>([]);
    const [openingDirectPeerId, setOpeningDirectPeerId] = useState<
        number | null
    >(null);

    useEffect(() => {
        if (extraDirectRooms.length === 0) return;
        const serverIds = new Set(tasks.map((t) => t.id));
        const remaining = extraDirectRooms.filter((r) => !serverIds.has(r.id));
        if (remaining.length !== extraDirectRooms.length) {
            setExtraDirectRooms(remaining);
        }
    }, [tasks, extraDirectRooms]);

    const mergedTasks = useMemo(() => {
        if (extraDirectRooms.length === 0) return tasks;
        const serverIds = new Set(tasks.map((t) => t.id));
        const extras = extraDirectRooms.filter((r) => !serverIds.has(r.id));
        return extras.length > 0 ? [...extras, ...tasks] : tasks;
    }, [tasks, extraDirectRooms]);

    const allConversations = useMemo(
        () => (globalRoom ? [globalRoom, ...mergedTasks] : mergedTasks),
        [globalRoom, mergedTasks],
    );

    const [activeId, setActiveId] = useState<number | null>(
        selectedTaskId ?? tasks[0]?.id ?? globalRoom?.id ?? null,
    );
    const [mobileChatOpen, setMobileChatOpen] = useState<boolean>(
        Boolean(selectedTaskId),
    );
    const [searchText, setSearchText] = useState("");
    const [showCreateModal, setShowCreateModal] = useState(false);
    const [showRecap, setShowRecap] = useState<boolean>(
        selectedRecapId !== null,
    );
    // Aplikasi HP: tab yang diketuk langsung aktif, isinya menyusul tanpa layar muat.
    const [openingMode, setOpeningMode] = useState<typeof mode | null>(null);
    const openingTokenRef = useRef(0);
    const shownMode = openingMode ?? mode;

    // Mode HP: sembunyikan bar navigasi bawah & header ganda saat masuk ruang chat agar input & tombol Kirim tidak terpotong.
    useEffect(() => {
        if (typeof window === "undefined") {
            return;
        }
        const open = shownMode === "chat" && mobileChatOpen;
        if (open) {
            document.body.dataset.mobileChatOpen = "1";
        } else {
            delete document.body.dataset.mobileChatOpen;
        }
        if (notApp) {
            window.dispatchEvent(
                new CustomEvent("junso:not-mobile-chat", { detail: { open } }),
            );
        }
        return () => {
            delete document.body.dataset.mobileChatOpen;
            if (notApp) {
                window.dispatchEvent(
                    new CustomEvent("junso:not-mobile-chat", {
                        detail: { open: false },
                    }),
                );
            }
        };
    }, [notApp, shownMode, mobileChatOpen]);
    const [cameraOpen, setCameraOpen] = useState(false);
    const [drafts, setDrafts] = useState<Record<number, string>>(() => {
        if (typeof window === "undefined") return {};
        try {
            const raw = window.localStorage.getItem("junso_not_drafts_v1");
            return raw ? (JSON.parse(raw) as Record<number, string>) : {};
        } catch {
            return {};
        }
    });
    const [liveClockWib, setLiveClockWib] = useState<string>(() =>
        formatFullDateTimeWib(new Date().toISOString()),
    );
    const ownPulseRef = useRef<string | null>(null);
    const pulseFingerprintRef = notApp ? appPulse : ownPulseRef;
    // Kiriman terakhir yang gagal per ruang. Bila isi yang sama dikirim ulang, nomornya dipakai lagi agar tidak dobel.
    const failedSendRef = useRef<
        Record<number, { signature: string; key: string }>
    >({});
    const nearBottomRef = useRef(true);
    const prevActiveIdRef = useRef<number | null>(null);
    // Banyak file per NOT, dikirim satu per satu supaya progres dan batal kirim jelas.
    const [draftFiles, setDraftFiles] = useState<Record<number, File[]>>({});
    const [forwarding, setForwarding] = useState<TaskMessageRow | null>(null);
    const [permScope, setPermScope] = useState<"none" | "daily" | "today">(
        "none",
    );
    const [permCategory, setPermCategory] = useState<string>("operasional");
    const [permPriority, setPermPriority] = useState<"normal" | "urgent">(
        "normal",
    );
    const [permRecipientIds, setPermRecipientIds] = useState<number[]>([]);
    const [promoteMsgId, setPromoteMsgId] = useState<number | null>(null);
    const [promoteScope, setPromoteScope] = useState<"today" | "daily">(
        "today",
    );
    const [promoteRecipientIds, setPromoteRecipientIds] = useState<number[]>(
        [],
    );
    const [promoteCategory, setPromoteCategory] =
        useState<string>("operasional");
    const [promotePriority, setPromotePriority] = useState<
        "normal" | "high" | "urgent"
    >("urgent");
    const [replyingTo, setReplyingTo] = useState<
        Record<number, TaskMessageRow | null>
    >({});
    const [confirmDeleteMsgId, setConfirmDeleteMsgId] = useState<number | null>(
        null,
    );
    const [actionsMsgId, setActionsMsgId] = useState<number | null>(null);
    const [selectMsgsMode, setSelectMsgsMode] = useState(false);
    const [selectedMsgIds, setSelectedMsgIds] = useState<number[]>([]);
    const [selectTasksMode, setSelectTasksMode] = useState(false);
    const [selectedTaskIds, setSelectedTaskIds] = useState<number[]>([]);
    const [confirmBulkTasks, setConfirmBulkTasks] = useState(false);
    const [confirmBulkMsgs, setConfirmBulkMsgs] = useState(false);
    const [markAsProof, setMarkAsProof] = useState<Record<number, boolean>>({});
    const [markAsDailyNote, setMarkAsDailyNote] = useState<
        Record<number, boolean>
    >({});
    const [lightbox, setLightbox] = useState<{
        url: string;
        name: string;
    } | null>(null);
    const closeLightbox = useCallback(() => setLightbox(null), []);
    useModalBehavior(lightbox !== null, closeLightbox);
    const [mutatingBusy, setMutatingBusy] = useState(false);
    const [draggingFile, setDraggingFile] = useState(false);
    const [sending, setSending] = useState(false);
    const [pendingMessages, setPendingMessages] = useState<
        Record<number, TaskMessageRow[]>
    >({});
    const [confirmedMessages, setConfirmedMessages] = useState<
        Record<number, TaskMessageRow[]>
    >({});
    const [locallyReadMsgId, setLocallyReadMsgId] = useState<
        Record<number, number>
    >({});
    const totalUnread = useMemo(
        () =>
            allConversations.reduce((sum, c) => {
                const lastId =
                    c.messages.length > 0
                        ? c.messages[c.messages.length - 1].id
                        : 0;
                const readHere = (locallyReadMsgId[c.id] ?? 0) >= lastId;
                return sum + (readHere ? 0 : c.unread_count);
            }, 0),
        [allConversations, locallyReadMsgId],
    );
    const sendingRef = useRef(false);
    // Persen unggahan saat mengirim file, dan pegangan untuk membatalkannya.
    const [uploadPct, setUploadPct] = useState<number | null>(null);
    const [uploadStep, setUploadStep] = useState<{
        index: number;
        total: number;
        name: string;
        video: boolean;
    } | null>(null);
    const cancelUploadRef = useRef<{ cancel: () => void } | null>(null);
    const cancelledRef = useRef(false);
    const [fileNotice, setFileNotice] = useState<string | null>(null);
    const selectNewestRef = useRef(false);
    const leftListRef = useRef<HTMLDivElement | null>(null);
    const chatEndRef = useRef<HTMLDivElement | null>(null);
    const chatInputRef = useRef<HTMLTextAreaElement | null>(null);
    const fileInputRef = useRef<HTMLInputElement | null>(null);
    const openedSelectedRef = useRef<number | null>(null);

    useEffect(() => {
        if (
            selectedTaskId &&
            allConversations.some((t) => t.id === selectedTaskId)
        ) {
            // Aplikasi HP: pesan baru tidak membuka lagi chat yang sudah ditutup.
            if (notApp && openedSelectedRef.current === selectedTaskId) {
                return;
            }
            openedSelectedRef.current = selectedTaskId;
            setActiveId(selectedTaskId);
            setMobileChatOpen(true);
        }
    }, [selectedTaskId, allConversations, notApp]);

    useEffect(() => {
        if (selectNewestRef.current && tasks.length > 0) {
            setActiveId(tasks[0].id);
            setMobileChatOpen(true);
            selectNewestRef.current = false;
        }
    }, [tasks]);

    const filteredTasks = useMemo(() => {
        const q = searchText.trim().toLowerCase();
        if (!q) {
            return mergedTasks;
        }
        return mergedTasks.filter(
            (t) =>
                t.title.toLowerCase().includes(q) ||
                t.assignee_name.toLowerCase().includes(q) ||
                t.creator_name.toLowerCase().includes(q) ||
                (t.peer_name ?? "").toLowerCase().includes(q) ||
                (t.description ?? "").toLowerCase().includes(q) ||
                t.messages.some((m) => m.message.toLowerCase().includes(q)),
        );
    }, [mergedTasks, searchText]);

    const showGlobalRoomCard = useMemo(() => {
        if (!globalRoom) return false;
        const q = searchText.trim().toLowerCase();
        if (!q) return true;
        return (
            globalRoom.title.toLowerCase().includes(q) ||
            (globalRoom.description ?? "").toLowerCase().includes(q) ||
            globalRoom.messages.some(
                (m) =>
                    m.message.toLowerCase().includes(q) ||
                    m.sender_name.toLowerCase().includes(q),
            )
        );
    }, [globalRoom, searchText]);

    const activeTask = useMemo(
        () =>
            allConversations.find((t) => t.id === activeId) ??
            filteredTasks[0] ??
            allConversations[0] ??
            null,
        [allConversations, filteredTasks, activeId],
    );

    const isReadOnlyBotRoom = Boolean(
        activeTask &&
            (activeTask.is_notification_only ||
                activeTask.room_avatar_type === "daily_assistant" ||
                activeTask.room_avatar_type === "content_live"),
    );

    // Aplikasi HP: jumlah anggota sudah tampil di label grup, jadi tidak diulang di baris keterangan.
    const roomMemberSuffix =
        notApp && /anggota/i.test(activeTask?.status_label ?? "")
            ? ""
            : ` · ${activeTask?.member_count ?? 0} anggota`;

    const activeMessages = useMemo(
        () =>
            activeTask
                ? mergeChatMessages(
                      activeTask.messages,
                      confirmedMessages[activeTask.id] ?? [],
                      pendingMessages[activeTask.id] ?? [],
                  )
                : [],
        [activeTask, confirmedMessages, pendingMessages],
    );
    const activeMessageCount = activeMessages.length;

    useEffect(() => {
        if (typeof window === "undefined") return;
        try {
            window.localStorage.setItem(
                "junso_not_drafts_v1",
                JSON.stringify(drafts),
            );
        } catch {
            // Abaikan kuota storage penuh.
        }
    }, [drafts]);

    useEffect(() => {
        if (actionsMsgId === null) return;
        const closeMenu = () => {
            setActionsMsgId(null);
            setConfirmDeleteMsgId(null);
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

    useEffect(() => {
        const updateClock = () =>
            setLiveClockWib(formatFullDateTimeWib(new Date().toISOString()));
        const clockTimer = window.setInterval(updateClock, 15000);
        return () => window.clearInterval(clockTimer);
    }, []);

    const handledDeepMsgRef = useRef<string | null>(null);

    useEffect(() => {
        if (typeof window === "undefined" || mode !== "chat" || !activeTask) {
            return;
        }
        const raw = new URLSearchParams(window.location.search).get("msg");
        const msgId = raw ? Number(raw) : 0;
        if (!Number.isFinite(msgId) || msgId <= 0) {
            return;
        }
        const key = `${activeTask.id}:${msgId}`;
        if (handledDeepMsgRef.current === key) {
            return;
        }
        if (!activeMessages.some((m) => m.id === msgId)) {
            return;
        }
        handledDeepMsgRef.current = key;
        setMobileChatOpen(true);
        window.setTimeout(() => jumpToMessage(msgId), 220);
    }, [mode, activeTask?.id, activeMessageCount]);

    useEffect(() => {
        const changedTask = prevActiveIdRef.current !== activeTask?.id;
        prevActiveIdRef.current = activeTask?.id ?? null;
        const hasPendingDeepMsg =
            typeof window !== "undefined" &&
            new URLSearchParams(window.location.search).get("msg") !== null &&
            handledDeepMsgRef.current === null;
        if (
            activeTask &&
            chatEndRef.current &&
            !hasPendingDeepMsg &&
            (changedTask || nearBottomRef.current)
        ) {
            // Gulir area chat saja bila baru buka room atau sedang di posisi bawah.
            const box = chatEndRef.current.parentElement;
            if (box) {
                box.scrollTo({
                    top: box.scrollHeight,
                    behavior: changedTask ? "auto" : "smooth",
                });
            }
        }
    }, [activeTask?.id, activeMessageCount]);

    // Aplikasi HP: pesan terakhir tetap terlihat saat chat dibuka atau keyboard muncul.
    const activeTaskId = activeTask?.id ?? null;
    useEffect(() => {
        const box = chatEndRef.current?.parentElement;
        if (!notApp || !box) {
            return;
        }
        const observer = new ResizeObserver(() => {
            if (nearBottomRef.current) {
                box.scrollTop = box.scrollHeight;
            }
        });
        observer.observe(box);
        return () => observer.disconnect();
    }, [notApp, activeTaskId, mode, shownMode]);

    // Real-time delta sync adaptif: 5 detik saat Chat aktif, 15 detik di tab Jadwal/Upload,
    // plus pemicu cepat saat tab fokus, koneksi pulih, atau sinyal PULSE_NOT_EVENT masuk.
    useEffect(() => {
        let checking = false;
        const intervalMs = mode === "chat" ? 5_000 : 15_000;
        const checkLive = async () => {
            if (
                checking ||
                document.visibilityState !== "visible" ||
                ((mode === "live" || mode === "content") &&
                    document.body.dataset.sidePanel === "open") ||
                showCreateModal ||
                showRecap ||
                lightbox ||
                cameraOpen ||
                guideOpen ||
                scheduleEditOpen ||
                sendingRef.current
            ) {
                return;
            }
            checking = true;
            try {
                const res = await fetch(
                    `/update-tim/live-pulse${mode === "live" || mode === "content" || mode === "upload" ? `?mode=${mode}` : ""}`,
                    {
                        headers: { Accept: "application/json" },
                        credentials: "same-origin",
                    },
                );
                if (notApp && res.status === 401) {
                    // Sesi habis: buka halaman login, lalu kembali ke aplikasi. Ketikan tersimpan di HP.
                    window.location.assign("/tasks?app=not");
                    return;
                }
                if (!res.ok) return;
                const data = (await res.json()) as {
                    fingerprint?: string;
                    server_now_iso?: string;
                    server_clock?: string;
                };
                if (data.server_clock) {
                    setLiveClockWib(data.server_clock);
                }
                const fingerprint = data.fingerprint
                    ? `${mode}|${data.fingerprint}`
                    : null;
                if (
                    fingerprint &&
                    pulseFingerprintRef.current?.startsWith(`${mode}|`) &&
                    fingerprint !== pulseFingerprintRef.current
                ) {
                    pulseFingerprintRef.current = fingerprint;
                    router.reload({
                        only: [
                            "globalRoom",
                            "tasks",
                            "assistantInsights",
                            "stats",
                            "pinnedNotes",
                            "navStats",
                            "notes",
                            "notesCount",
                            "schedule",
                            ...(mode === "live" ? ["hostLive"] : []),
                            ...(mode === "content" ? ["contentPlanner"] : []),
                            ...(mode === "upload" ? ["uploadContent"] : []),
                        ],
                        showProgress: false,
                        async: true,
                    });
                } else if (fingerprint) {
                    pulseFingerprintRef.current = fingerprint;
                }
            } catch {
                // Abaikan gangguan jaringan sesaat; cek ulang pada siklus berikutnya.
            } finally {
                checking = false;
            }
        };

        const kickoff = window.setTimeout(() => void checkLive(), 2_000);
        const timer = window.setInterval(() => void checkLive(), intervalMs);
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
    }, [
        showCreateModal,
        lightbox,
        cameraOpen,
        showRecap,
        guideOpen,
        scheduleEditOpen,
        mode,
        notApp,
        pulseFingerprintRef,
    ]);

    const currentFiles = useMemo(
        () => (activeTask ? (draftFiles[activeTask.id] ?? []) : []),
        [activeTask, draftFiles],
    );
    const currentFile = currentFiles[0] ?? null;
    const filePreviewUrls = useMemo(
        () =>
            currentFiles.map((f) =>
                f.type.startsWith("image/") ? URL.createObjectURL(f) : null,
            ),
        [currentFiles],
    );

    useEffect(() => {
        return () => {
            filePreviewUrls.forEach((u) => u && URL.revokeObjectURL(u));
        };
    }, [filePreviewUrls]);

    const navigateFilter = (patch: Partial<TasksPageProps["filters"]>) => {
        router.get(
            "/tasks",
            { ...filters, mode: "chat", ...patch },
            { preserveState: true, replace: true },
        );
    };

    const switchMode = (
        next: "chat" | "week" | "timeline" | "live" | "content" | "upload",
    ) => {
        const token = ++openingTokenRef.current;
        if (notApp) {
            if (next === shownMode) {
                return;
            }
            setOpeningMode(next);
        }
        router.get(
            "/tasks",
            next === "chat"
                ? {
                      ...filters,
                      mode: "chat",
                      view: isNotesView ? "notes" : filters.view,
                  }
                : next === "live" || next === "content" || next === "upload"
                  ? { mode: next }
                  : { mode: next, assignee: filters.assignee },
            {
                preserveState: true,
                replace: true,
                // Hanya ketukan tab terakhir yang boleh menutup status membuka.
                onFinish: () => {
                    if (openingTokenRef.current === token) {
                        setOpeningMode(null);
                    }
                },
            },
        );
    };

    const appLayers = [
        lightbox !== null,
        cameraOpen,
        showCreateModal,
        showRecap,
        shownMode === "chat" && mobileChatOpen,
        shownMode !== "chat",
    ];
    useNotAppBack(notApp ? appLayers.filter(Boolean).length : 0, () => {
        if (lightbox) {
            setLightbox(null);
        } else if (cameraOpen) {
            setCameraOpen(false);
        } else if (showCreateModal) {
            setShowCreateModal(false);
        } else if (showRecap) {
            setShowRecap(false);
        } else {
            setMobileChatOpen(false);
            if (shownMode !== "chat") {
                switchMode("chat");
            }
        }
    });

    /** Buka chat NOT dari Timeline atau Note, sekaligus lompat ke pesannya. */
    const openTaskChat = (taskId: number, messageId: number | null = null) => {
        const goToMessage = () => {
            if (messageId) {
                window.setTimeout(() => jumpToMessage(messageId), 350);
            }
        };
        if (mode === "chat" && allConversations.some((t) => t.id === taskId)) {
            selectTask(taskId);
            goToMessage();
            return;
        }
        router.get(
            "/tasks",
            {
                task: taskId,
                view: "active",
                mode: "chat",
                ...(messageId ? { msg: messageId } : {}),
            },
            { preserveState: false, replace: notApp },
        );
    };

    const groupRooms = useMemo(
        () =>
            filteredTasks.filter(
                (t) => t.room_kind === "group" || Boolean(t.is_group),
            ),
        [filteredTasks],
    );
    const nonGroupTasks = useMemo(
        () =>
            filteredTasks.filter(
                (t) => t.room_kind !== "group" && !t.is_group,
            ),
        [filteredTasks],
    );
    const existingGroups = useMemo<QuickGroupOption[]>(
        () =>
            tasks
                .filter((t) => t.room_kind === "group" || Boolean(t.is_group))
                .map((g) => ({
                    id: g.id,
                    title: g.title,
                    member_count: g.member_count ?? null,
                })),
        [tasks],
    );

    // Pisahkan ruang chat personal (direct) dan tugas NOT lama agar seluruh chat personal
    // menyatu rapi di satu bagian "Chat Personal" tanpa pemisah "7 hari terakhir".
    const directRooms = useMemo(
        () => nonGroupTasks.filter((t) => t.room_kind === "direct"),
        [nonGroupTasks],
    );
    const taskRooms = useMemo(
        () => nonGroupTasks.filter((t) => t.room_kind !== "direct"),
        [nonGroupTasks],
    );

    // Karyawan dan Owner aktif yang belum tampil sebagai ruang chat personal di daftar atas,
    // supaya seluruh tim langsung bisa diketuk untuk mulai chat personal dari sidebar.
    const availableDirectPeers = useMemo(() => {
        if (filters.view === "archive" || filters.view === "hidden") {
            return [];
        }
        if (filters.assignee === "team") {
            return [];
        }
        const shownDirectPeerIds = new Set<number>();
        const shownDirectPeerNames = new Set<string>();
        for (const t of nonGroupTasks) {
            if (t.room_kind === "direct") {
                if (t.peer_id != null) {
                    shownDirectPeerIds.add(t.peer_id);
                }
                const label = (t.peer_name ?? t.title).trim().toLowerCase();
                if (label) {
                    shownDirectPeerNames.add(label);
                }
            }
        }
        const currentUid = auth.user?.id ?? null;
        const specificAssigneeId = /^\d+$/.test(filters.assignee)
            ? Number(filters.assignee)
            : null;
        const q = searchText.trim().toLowerCase();

        return employees.filter((emp) => {
            if (currentUid !== null && emp.id === currentUid) {
                return false;
            }
            if (
                specificAssigneeId !== null &&
                emp.id !== specificAssigneeId
            ) {
                return false;
            }
            if (
                shownDirectPeerIds.has(emp.id) ||
                shownDirectPeerNames.has(emp.name.trim().toLowerCase())
            ) {
                return false;
            }
            if (!q) {
                return true;
            }
            return (
                emp.name.toLowerCase().includes(q) ||
                emp.role_label.toLowerCase().includes(q) ||
                (emp.email ?? "").toLowerCase().includes(q)
            );
        });
    }, [
        employees,
        nonGroupTasks,
        auth.user?.id,
        filters.view,
        filters.assignee,
        searchText,
    ]);

    const openDirectChat = async (emp: QuickAssigneeOption) => {
        if (selectTasksMode || openingDirectPeerId !== null) {
            return;
        }
        const existing = mergedTasks.find(
            (t) => t.room_kind === "direct" && t.peer_id === emp.id,
        );
        if (existing) {
            selectTask(existing.id);
            return;
        }
        setOpeningDirectPeerId(emp.id);
        try {
            const xsrf = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);
            const res = await fetch("/tasks/direct", {
                method: "POST",
                credentials: "same-origin",
                headers: {
                    "Content-Type": "application/json",
                    Accept: "application/json",
                    "X-Requested-With": "XMLHttpRequest",
                    "X-XSRF-TOKEN": xsrf ? decodeURIComponent(xsrf[1]) : "",
                },
                body: JSON.stringify({ peer_id: emp.id }),
            });
            if (!res.ok) {
                const errBody = (await res.json().catch(() => ({}))) as {
                    message?: string;
                };
                setFileNotice(
                    errBody.message ||
                        `Gagal membuka chat langsung dengan ${emp.name}. Silakan coba lagi.`,
                );
                return;
            }
            const data = (await res.json().catch(() => ({}))) as { task?: TaskRow };
            if (data.task) {
                const room = data.task;
                setExtraDirectRooms((prev) => [
                    room,
                    ...prev.filter((r) => r.id !== room.id),
                ]);
                setActiveId(room.id);
                setMobileChatOpen(true);
                setSelectMsgsMode(false);
                setSelectedMsgIds([]);
                setConfirmDeleteMsgId(null);
                setActionsMsgId(null);
                setConfirmBulkMsgs(false);
                window.setTimeout(() => chatInputRef.current?.focus(), 60);
                router.reload({
                    only: ["tasks", "stats", "navStats"],
                    showProgress: false,
                    async: true,
                });
            }
        } catch {
            setFileNotice(
                `Gagal membuka chat langsung dengan ${emp.name}. Periksa koneksi internet lalu coba lagi.`,
            );
        } finally {
            setOpeningDirectPeerId(null);
        }
    };

    const selectTask = (taskId: number) => {
        setActiveId(taskId);
        setMobileChatOpen(true);
        setSelectMsgsMode(false);
        setSelectedMsgIds([]);
        setConfirmDeleteMsgId(null);
        setActionsMsgId(null);
        setConfirmBulkMsgs(false);

        const targetTask = allConversations.find((item) => item.id === taskId);
        if (targetTask && targetTask.unread_count > 0) {
            const maxId =
                targetTask.messages[targetTask.messages.length - 1]?.id ?? 0;
            setLocallyReadMsgId((prev) => ({
                ...prev,
                [taskId]: Math.max(prev[taskId] ?? 0, maxId),
            }));
            router.post(
                `/tasks/${taskId}/read`,
                {},
                {
                    preserveState: true,
                    preserveScroll: true,
                    only: ["globalRoom", "tasks", "navStats"],
                },
            );
        }
    };

    const currentDraft = activeTask ? (drafts[activeTask.id] ?? "") : "";
    const draftVideos = useMemo(
        () => videosInText(currentDraft),
        [currentDraft],
    );
    const draftHasShortTikTok = useMemo(
        () => findUrls(currentDraft).some(isShortTikTok),
        [currentDraft],
    );
    const isProofChecked = activeTask
        ? (markAsProof[activeTask.id] ?? (!isOwner && Boolean(currentFile)))
        : false;
    const isDailyNoteChecked = activeTask
        ? (markAsDailyNote[activeTask.id] ?? false)
        : false;
    const currentReply = activeTask ? (replyingTo[activeTask.id] ?? null) : null;

    const setCurrentDraft = (val: string) => {
        if (!activeTask) return;
        setDrafts((prev) => ({ ...prev, [activeTask.id]: val }));
    };

    /** Tambah file ke antrean kirim. File yang bermasalah dilewati dan disebutkan. */
    const handlePickedFiles = (picked: File[]) => {
        if (!activeTask || picked.length === 0) return;
        const problems: string[] = [];
        const ok = picked.filter((f) => {
            const problem = attachmentProblem(f);
            if (problem) problems.push(problem);
            return !problem;
        });
        const existing = draftFiles[activeTask.id] ?? [];
        const room = Math.max(0, MAX_FILES - existing.length);
        if (ok.length > room) {
            problems.push(
                `Maksimal ${MAX_FILES} file sekali kirim. ${ok.length - room} file tidak ditambahkan.`,
            );
        }
        const next = [...existing, ...ok.slice(0, room)];
        setFileNotice(problems.length > 0 ? problems.join(" ") : null);
        if (fileInputRef.current) fileInputRef.current.value = "";
        setDraftFiles((prev) => ({ ...prev, [activeTask.id]: next }));
        if (next.length > 0 && !isOwner && !activeTask.is_system_room) {
            setMarkAsProof((prev) => ({ ...prev, [activeTask.id]: true }));
        }
    };
    const handlePickedFile = (file: File | null) =>
        handlePickedFiles(file ? [file] : []);

    const removeDraftFile = (index: number) => {
        if (!activeTask) return;
        setDraftFiles((prev) => ({
            ...prev,
            [activeTask.id]: (prev[activeTask.id] ?? []).filter(
                (_, i) => i !== index,
            ),
        }));
    };

    const clearComposerAttachment = (taskId?: number) => {
        const id = taskId ?? activeTask?.id;
        if (!id) return;
        setDraftFiles((prev) => ({ ...prev, [id]: [] }));
        setMarkAsProof((prev) => ({ ...prev, [id]: false }));
        setFileNotice(null);
        if (fileInputRef.current) fileInputRef.current.value = "";
    };

    /** Progres unggah dan tombol batal, hanya saat ada file yang dikirim. */
    const uploadCallbacks = (withFile: boolean) =>
        withFile
            ? {
                  onCancelToken: (token: { cancel: () => void }) => {
                      cancelUploadRef.current = token;
                  },
                  onStart: () => {
                      setUploadPct(0);
                  },
                  onProgress: (p?: { percentage?: number }) => {
                      setUploadPct(
                          Math.min(100, Math.round(p?.percentage ?? 0)),
                      );
                  },
                  onCancel: () => {
                      cancelledRef.current = true;
                  },
              }
            : {};

    /** Batal kirim: hentikan file yang sedang terkirim dan sisa antreannya. */
    const cancelUpload = () => {
        cancelledRef.current = true;
        cancelUploadRef.current?.cancel();
    };

    const endUpload = () => {
        setSending(false);
        sendingRef.current = false;
        setUploadPct(null);
        setUploadStep(null);
        cancelUploadRef.current = null;
    };

    /**
     * Kirim antrean file satu per satu. Pesan teks ikut file pertama.
     * File yang sudah terkirim dikeluarkan dari antrean, jadi bila dibatalkan
     * sisanya tetap terpilih dan bisa dikirim ulang.
     */
    const sendQueue = async (
        taskId: number,
        files: File[],
        text: string,
        opts: {
            proof: boolean;
            note: boolean;
            replyToId?: number | null;
            instructionScope?: "none" | "daily" | "today";
            instructionCategory?: string;
            instructionPriority?: "normal" | "urgent";
            instructionRecipientIds?: number[];
            batchKey?: string | null;
            clientKey: string;
            signature: string;
        },
        tempIds: number[],
        blobUrls: string[],
        index = 0,
        total = files.length,
    ): Promise<void> => {
        const totalBytes = files.reduce((s, f) => s + f.size, 0);
        const sendTogether = files.length > 1 && totalBytes <= 12 * 1024 * 1024;
        const batch = sendTogether ? files : files.slice(0, 1);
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
        fd.append("client_key", `${opts.clientKey}-${index}`);
        if (sendTogether) {
            batch.forEach((f) => fd.append("attachments[]", f));
        } else if (file) {
            fd.append("attachment", file);
        }
        if (file && opts.proof) {
            fd.append("is_proof", "1");
        }
        if (opts.note) {
            fd.append("is_daily_note", "1");
        }
        if (index === 0 && opts.replyToId) {
            fd.append("reply_to_message_id", String(opts.replyToId));
        }
        if (opts.instructionScope && opts.instructionScope !== "none") {
            fd.append("instruction_scope", opts.instructionScope);
            fd.append(
                "instruction_category",
                opts.instructionCategory ?? "operasional",
            );
            fd.append("instruction_priority", opts.instructionPriority ?? "normal");
            (opts.instructionRecipientIds ?? []).forEach((id) =>
                fd.append("instruction_recipient_ids[]", String(id)),
            );
            if (opts.batchKey) {
                fd.append("instruction_batch_key", opts.batchKey);
            }
        }

        const res = await postInstantFormData(`/tasks/${taskId}/messages`, fd);
        setPendingMessages((prev) => ({
            ...prev,
            [taskId]: (prev[taskId] ?? []).filter(
                (m) => !batchTempIds.includes(m.id),
            ),
        }));

        if (!res.ok) {
            if (res.status === 0 || res.status >= 500) {
                failedSendRef.current[taskId] = {
                    signature: opts.signature,
                    key: opts.clientKey,
                };
            }
            setPendingMessages((prev) => ({
                ...prev,
                [taskId]: (prev[taskId] ?? []).filter(
                    (m) => !restTempIds.includes(m.id),
                ),
            }));
            blobUrls.forEach((u) => URL.revokeObjectURL(u));
            if (text && index === 0) {
                setDrafts((prev) => ({
                    ...prev,
                    [taskId]: (prev[taskId] ?? "").trim()
                        ? prev[taskId]
                        : text,
                }));
            }
            setFileNotice(res.error ?? "Gagal mengirim pesan.");
            endUpload();
            return;
        }

        if (res.messages && res.messages.length > 0) {
            setConfirmedMessages((prev) => ({
                ...prev,
                [taskId]: [...(prev[taskId] ?? []), ...res.messages!],
            }));
        }

        const rest = sendTogether ? [] : files.slice(1);
        if (!cancelledRef.current && rest.length > 0) {
            await sendQueue(
                taskId,
                rest,
                "",
                { ...opts, note: false },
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
        leftListRef.current?.scrollTo({ top: 0, behavior: "smooth" });
        router.reload({
            only: [
                "globalRoom",
                "tasks",
                "stats",
                "notes",
                "notesCount",
                "navStats",
            ],
            showProgress: false,
            async: true,
        });
    };

    /** Nomor kiriman. Isi yang sama dengan kiriman gagal terakhir memakai nomor lama, jadi server tidak menyimpannya dua kali. */
    const sendIdentity = (taskId: number, text: string, files: File[]) => {
        const signature = JSON.stringify([
            text,
            ...files.map((f) => [f.name, f.size, f.lastModified]),
        ]);
        const failed = failedSendRef.current[taskId];
        delete failedSendRef.current[taskId];
        return {
            signature,
            clientKey:
                failed?.signature === signature
                    ? failed.key
                    : `${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 12)}`,
        };
    };

    const sendChatMessage = (e?: React.FormEvent) => {
        if (e) e.preventDefault();
        if (!activeTask) return;
        const msg = currentDraft.trim();
        if (!msg && currentFiles.length === 0) return;

        const taskId = activeTask.id;
        const queuedFiles = currentFiles;
        if (queuedFiles.length > 0 && sendingRef.current) {
            setFileNotice("Tunggu unggahan file sebelumnya selesai.");
            return;
        }
        const reply = currentReply;
        const opts = {
            ...sendIdentity(taskId, msg, queuedFiles),
            proof: !activeTask.is_system_room && isProofChecked,
            note: Boolean(isDailyNoteChecked),
            replyToId: reply?.id ?? null,
            instructionScope: activeTask.is_system_room ? permScope : "none",
            instructionCategory: permCategory,
            instructionPriority: permPriority,
            instructionRecipientIds: activeTask.is_system_room
                ? permRecipientIds
                : [],
            batchKey:
                activeTask.is_system_room && permScope !== "none"
                    ? `${Date.now()}-${Math.random().toString(36).slice(2, 8)}`
                    : null,
        } as const;

        const tempBase = Math.floor(Date.now() * 10 + Math.random() * 100);
        const { items: optimistic, blobUrls } = buildOptimisticMessages({
            user: auth?.user ?? null,
            text: msg,
            files: queuedFiles,
            replyTo: reply,
            isProof: opts.proof,
            isDailyNote: opts.note || opts.instructionScope !== "none",
            tempBase,
        });

        // Langsung tampilkan pesan di thread & kosongkan input tanpa loading.
        nearBottomRef.current = true;
        setPendingMessages((prev) => ({
            ...prev,
            [taskId]: [...(prev[taskId] ?? []), ...optimistic],
        }));
        setDrafts((prev) => ({ ...prev, [taskId]: "" }));
        setDraftFiles((prev) => ({ ...prev, [taskId]: [] }));
        setReplyingTo((prev) => ({ ...prev, [taskId]: null }));
        setMarkAsDailyNote((prev) => ({ ...prev, [taskId]: false }));
        setMarkAsProof((prev) => ({ ...prev, [taskId]: false }));
        if (opts.instructionScope !== "none") {
            setPermScope("none");
            setPermPriority("normal");
            setPermRecipientIds([]);
        }
        setFileNotice(null);
        if (fileInputRef.current) fileInputRef.current.value = "";
        chatInputRef.current?.focus();

        if (queuedFiles.length > 0) {
            setSending(true);
            sendingRef.current = true;
        }
        cancelledRef.current = false;

        void sendQueue(
            taskId,
            queuedFiles,
            msg,
            opts,
            optimistic.map((m) => m.id),
            blobUrls,
        );
    };

    const toggleMsgSelection = (msgId: number) => {
        setConfirmBulkMsgs(false);
        setSelectedMsgIds((prev) =>
            prev.includes(msgId)
                ? prev.filter((id) => id !== msgId)
                : [...prev, msgId],
        );
    };

    const toggleTaskSelection = (taskId: number) => {
        setConfirmBulkTasks(false);
        setSelectedTaskIds((prev) =>
            prev.includes(taskId)
                ? prev.filter((id) => id !== taskId)
                : [...prev, taskId],
        );
    };

    const deleteSingleMessage = (taskId: number, msgId: number) => {
        if (mutatingBusy) return;
        setMutatingBusy(true);
        router.delete(`/tasks/${taskId}/messages/${msgId}`, {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => {
                setConfirmDeleteMsgId(null);
                setReplyingTo((prev) =>
                    prev[taskId]?.id === msgId
                        ? { ...prev, [taskId]: null }
                        : prev,
                );
            },
            onFinish: () => setMutatingBusy(false),
        });
    };

    const deleteSelectedMessages = (taskId: number) => {
        if (selectedMsgIds.length === 0 || mutatingBusy) return;
        setMutatingBusy(true);
        router.post(
            `/tasks/${taskId}/messages/bulk-delete`,
            { message_ids: selectedMsgIds },
            {
                preserveScroll: true,
                preserveState: true,
                onSuccess: () => {
                    setSelectedMsgIds([]);
                    setSelectMsgsMode(false);
                    setConfirmBulkMsgs(false);
                },
                onFinish: () => setMutatingBusy(false),
            },
        );
    };

    const deleteSelectedTasks = () => {
        if (selectedTaskIds.length === 0 || mutatingBusy) return;
        setMutatingBusy(true);
        router.post(
            "/tasks/bulk-delete",
            { task_ids: selectedTaskIds },
            {
                preserveScroll: true,
                onSuccess: () => {
                    setSelectedTaskIds([]);
                    setSelectTasksMode(false);
                    setConfirmBulkTasks(false);
                    setMobileChatOpen(false);
                },
                onFinish: () => setMutatingBusy(false),
            },
        );
    };

    const startReplyMessage = (msg: TaskMessageRow) => {
        if (!activeTask) return;
        setReplyingTo((prev) => ({ ...prev, [activeTask.id]: msg }));
        window.setTimeout(() => chatInputRef.current?.focus(), 40);
    };

    const replyPrivately = (taskId: number, msgId: number) => {
        router.post(
            `/tasks/${taskId}/messages/${msgId}/reply-private`,
            {},
            { preserveScroll: true },
        );
    };

    // "Keputusan penting": tandai / batalkan, dan lompat ke pesannya.
    const [showDecisions, setShowDecisions] = useState(!notApp);
    const [flashMsgId, setFlashMsgId] = useState<number | null>(null);
    const toggleDecision = (taskId: number, messageId: number) => {
        router.patch(
            `/tasks/${taskId}/messages/${messageId}/decision`,
            {},
            { preserveScroll: true, preserveState: true },
        );
    };
    const jumpToMessage = (messageId: number) => {
        document
            .getElementById(`msg-${messageId}`)
            ?.scrollIntoView({ behavior: "smooth", block: "center" });
        setFlashMsgId(messageId);
        window.setTimeout(() => setFlashMsgId(null), 1600);
    };

    const changeStatus = (
        nextStatus: TaskStatusCode,
        includeAttachment = false,
    ) => {
        if (!activeTask || sending) return;
        const attachedNote =
            nextStatus === "submitted" ? currentDraft.trim() : "";
        const attachedFile =
            includeAttachment || nextStatus === "submitted"
                ? currentFile
                : null;

        setSending(true);
        sendingRef.current = true;

        const taskId = activeTask.id;
        const restFiles = attachedFile ? currentFiles.slice(1) : [];
        let failed = false;
        cancelledRef.current = false;
        if (attachedFile) {
            setUploadStep({
                index: 1,
                total: currentFiles.length,
                name: attachedFile.name,
                video: isVideoFile(attachedFile),
            });
        }
        const onDone = {
            preserveState: true,
            preserveScroll: true,
            onError: () => {
                failed = true;
            },
            onSuccess: () => {
                if (attachedNote) {
                    setDrafts((prev) => ({ ...prev, [taskId]: "" }));
                }
                if (attachedFile) {
                    setDraftFiles((prev) => ({
                        ...prev,
                        [taskId]: (prev[taskId] ?? []).slice(1),
                    }));
                }
            },
            onFinish: () => {
                if (!failed && !cancelledRef.current && restFiles.length > 0) {
                    void sendQueue(
                        taskId,
                        restFiles,
                        "",
                        {
                            ...sendIdentity(taskId, "", restFiles),
                            proof: true,
                            note: false,
                        },
                        [],
                        [],
                        1,
                        restFiles.length + 1,
                    );
                    return;
                }
                endUpload();
            },
        };

        if (attachedFile) {
            router.post(
                `/tasks/${activeTask.id}/status`,
                {
                    _method: "patch",
                    status: nextStatus,
                    note: attachedNote || null,
                    attachment: attachedFile,
                },
                {
                    forceFormData: true,
                    showProgress: false,
                    ...onDone,
                    ...uploadCallbacks(true),
                },
            );
            return;
        }

        router.patch(
            `/tasks/${activeTask.id}/status`,
            { status: nextStatus, note: attachedNote || null },
            { showProgress: false, ...onDone },
        );
    };

    return (
        <>
            <Head title="NOT" />

            <div
                className={
                    notApp
                        ? "relative flex min-h-0 flex-1 flex-col sm:gap-2"
                        : "flex min-h-0 flex-1 flex-col overflow-hidden bg-surface"
                }
            >
                {/* Bar Navigasi Workspace Executive Minimal. Saat chat dibuka di HP disembunyikan agar ruang chat lega. */}
                <div
                    className={`items-center justify-between gap-1.5 sm:gap-2 ${
                        notApp
                            ? shownMode === "chat" && mobileChatOpen
                                ? "hidden lg:flex"
                                : "hidden flex-wrap sm:flex sm:px-3 sm:pt-2 lg:px-0 lg:pt-0"
                            : shownMode === "chat" && mobileChatOpen
                              ? "hidden shrink-0 flex-nowrap border-b border-slate-200/80 bg-surface px-2.5 sm:px-4 lg:flex"
                              : "flex shrink-0 flex-nowrap border-b border-slate-200/80 bg-surface px-2.5 sm:px-4"
                    }`}
                >
                    <div
                        role="tablist"
                        aria-label="Tampilan NOT"
                        className={
                            notApp
                                ? "grid w-full max-w-full min-w-0 grid-cols-5 rounded-xl border border-border-subtle bg-surface p-1 shadow-xs sm:inline-flex sm:w-auto"
                                : "no-scrollbar -mb-px flex min-w-0 flex-1 items-center gap-0.5 overflow-x-auto"
                        }
                    >
                        {(
                            [
                                { v: "chat", l: "Chat", icon: MessagesSquare },
                                {
                                    v: "week",
                                    l: "Not Timeline",
                                    shortLabel: "Timeline",
                                    icon: CalendarDays,
                                },
                                {
                                    v: "live",
                                    l: "Jadwal Live",
                                    shortLabel: "Live",
                                    icon: Radio,
                                },
                                {
                                    v: "content",
                                    l: "Jadwal Konten",
                                    shortLabel: "Konten",
                                    icon: Clapperboard,
                                },
                                {
                                    v: "upload",
                                    l: "Upload Konten",
                                    shortLabel: "Upload",
                                    icon: UploadCloud,
                                },
                            ] as const
                        ).map((o) => {
                            const Icon = o.icon;
                            const active =
                                o.v === "week"
                                    ? shownMode === "week" ||
                                      shownMode === "timeline"
                                    : shownMode === o.v;
                            return (
                                <button
                                    key={o.v}
                                    type="button"
                                    role="tab"
                                    aria-selected={active}
                                    aria-label={o.l}
                                    onClick={() => switchMode(o.v)}
                                    className={
                                        notApp
                                            ? `inline-flex h-12 flex-col items-center justify-center gap-0.5 rounded-lg px-1 text-[11px] font-medium whitespace-nowrap transition-colors sm:h-9 sm:flex-row sm:gap-1.5 sm:px-3 sm:text-[13px] ${
                                                  active
                                                      ? `${accentBg} text-white shadow-xs`
                                                      : "text-text-muted hover:bg-surface-muted hover:text-text-primary"
                                              }`
                                            : `inline-flex h-11 shrink-0 items-center gap-1.5 border-b-2 px-2.5 text-[12.5px] whitespace-nowrap transition-colors sm:px-3 sm:text-[13px] ${
                                                  active
                                                      ? "border-navy font-semibold text-navy"
                                                      : "border-transparent font-medium text-text-muted hover:border-slate-300 hover:text-text-primary"
                                              }`
                                    }
                                >
                                    <Icon
                                        className={
                                            notApp
                                                ? "h-4 w-4"
                                                : `h-3.5 w-3.5 ${active ? "text-navy" : "text-slate-400"}`
                                        }
                                    />
                                    {notApp
                                        ? "shortLabel" in o
                                            ? o.shortLabel
                                            : o.l
                                        : o.l}
                                </button>
                            );
                        })}
                    </div>

                    <div
                        className={`shrink-0 items-center gap-1.5 py-1.5 text-xs ${
                            shownMode === "chat" ? "hidden lg:flex" : "flex"
                        }`}
                    >
                        <span className="hidden h-8 items-center gap-1.5 rounded-lg border border-border-subtle bg-surface-muted/60 px-2.5 text-[12px] text-text-muted tabular-nums xl:inline-flex">
                            <span className="h-1.5 w-1.5 rounded-full bg-navy" />
                            <span>
                                <strong className="font-semibold text-text-primary">
                                    {stats.pending +
                                        stats.in_progress +
                                        stats.revision}
                                </strong>{" "}
                                aktif
                            </span>
                            <span className="text-border-subtle">·</span>
                            <span>
                                <strong className="font-semibold text-text-primary">
                                    {stats.submitted}
                                </strong>{" "}
                                cek
                            </span>
                            <span className="text-border-subtle">·</span>
                            <span className="text-success">
                                <strong className="font-semibold">
                                    {stats.completed}
                                </strong>{" "}
                                selesai
                            </span>
                        </span>
                        <button
                            type="button"
                            onClick={() => setShowRecap(true)}
                            title="Ringkasan mingguan: selesai, tertunda, dan keputusan penting"
                            className="inline-flex h-8 items-center gap-1.5 rounded-lg border border-slate-200 bg-surface px-2.5 text-[12.5px] font-medium text-text-primary transition-colors hover:bg-surface-muted"
                        >
                            <CalendarRange className="h-3.5 w-3.5 text-navy" />
                            <span className="hidden sm:inline">Ringkasan</span>
                        </button>
                    </div>
                </div>

                {notApp && shownMode !== mode ? (
                    <div
                        aria-busy="true"
                        className={`min-h-0 flex-1 space-y-3 overflow-hidden p-3 ${boardFrameClass}`}
                    >
                        {[0, 1, 2, 3, 4].map((i) => (
                            <div
                                key={i}
                                className="h-16 animate-pulse rounded-xl bg-surface-muted"
                            />
                        ))}
                    </div>
                ) : mode === "live" && hostLive ? (
                    <div className={`flex ${boardHeightClass} flex-col overflow-hidden ${boardFrameClass}`}>
                        <Suspense fallback={<BoardLoading />}>
                            <HostLiveBoard data={hostLive} />
                        </Suspense>
                    </div>
                ) : mode === "content" && contentPlanner ? (
                    <div className={`flex ${boardHeightClass} flex-col overflow-hidden ${boardFrameClass}`}>
                        <Suspense fallback={<BoardLoading />}>
                            <ContentPlannerBoard data={contentPlanner} />
                        </Suspense>
                    </div>
                ) : mode === "upload" && uploadContent ? (
                    <div className={`flex ${boardHeightClass} flex-col overflow-hidden ${boardFrameClass}`}>
                        <Suspense fallback={<BoardLoading />}>
                            <UploadBoard data={uploadContent} />
                        </Suspense>
                    </div>
                ) : mode !== "chat" && schedule ? (
                    <div className={`flex ${boardHeightClass} flex-col overflow-hidden ${boardFrameClass}`}>
                        <ScheduleBoard
                            schedule={schedule}
                            isOwner={isOwner}
                            employees={employees}
                            currentUserId={auth?.user?.id ?? null}
                            categories={categories}
                            priorities={priorities}
                            onOpenTask={(id, msgId) =>
                                openTaskChat(id, msgId ?? null)
                            }
                            onSwitchMode={switchMode}
                        />
                    </div>
                ) : (
                    /* Split-Pane WhatsApp Layout */
                    <div className={`grid ${boardHeightClass} grid-cols-1 overflow-hidden lg:grid-cols-[312px_minmax(0,1fr)] xl:grid-cols-[336px_minmax(0,1fr)] ${boardFrameClass}`}>
                        {/* PANEL KIRI: Daftar Obrolan Tugas */}
                        <aside
                            className={`min-h-0 min-w-0 flex-col border-border-subtle bg-surface lg:flex lg:border-r ${
                                mobileChatOpen ? "hidden" : "flex"
                            }`}
                        >
                            <div
                                className={`space-y-2 border-b border-border-subtle ${
                                    notApp ? "px-3 py-2.5 sm:p-3" : "px-2.5 py-2.5 sm:p-3"
                                }`}
                            >
                                <div className="flex items-center gap-1.5">
                                    <div className="relative min-w-0 flex-1">
                                        <Search
                                            className={`pointer-events-none absolute top-1/2 -translate-y-1/2 text-text-muted ${
                                                notApp
                                                    ? "left-3 h-3.5 w-3.5"
                                                    : "left-2.5 h-3.5 w-3.5"
                                            }`}
                                        />
                                        <input
                                            type="search"
                                            value={searchText}
                                            onChange={(e) =>
                                                setSearchText(e.target.value)
                                            }
                                            placeholder={
                                                isNotesView
                                                    ? "Cari isi Note..."
                                                    : "Cari tugas, staf, atau isi chat..."
                                            }
                                            className={
                                                notApp
                                                    ? "h-9 w-full rounded-lg border border-border-subtle/80 bg-surface-muted/80 pr-2.5 pl-8 text-[13.5px] text-text-primary outline-none transition focus:border-navy focus:bg-surface focus:ring-2 focus:ring-navy/10 sm:text-[13px]"
                                                    : "h-9 w-full rounded-lg border border-border-subtle bg-surface-muted/70 pr-2.5 pl-8 text-[13.5px] text-text-primary outline-none transition focus:border-navy focus:bg-surface focus:ring-2 focus:ring-navy/10 sm:text-[13px]"
                                            }
                                        />
                                    </div>
                                    <div className="flex shrink-0 items-center gap-1">
                                        {!isNotesView && (
                                            <div
                                                className={
                                                    notApp
                                                        ? "hidden shrink-0 items-center gap-1 sm:flex"
                                                        : "flex shrink-0 items-center gap-1"
                                                }
                                            >
                                                {filteredTasks.some(
                                                    (t) => t.can_delete,
                                                ) && (
                                                    <button
                                                        type="button"
                                                        onClick={() => {
                                                            setSelectTasksMode(
                                                                (v) => !v,
                                                            );
                                                            setSelectedTaskIds(
                                                                [],
                                                            );
                                                            setConfirmBulkTasks(
                                                                false,
                                                            );
                                                        }}
                                                        aria-label={
                                                            selectTasksMode
                                                                ? "Batal pilih chat"
                                                                : "Pilih beberapa NOT"
                                                        }
                                                        title={
                                                            selectTasksMode
                                                                ? "Batal pilih"
                                                                : "Pilih beberapa NOT untuk dihapus"
                                                        }
                                                        className={`inline-flex h-9 shrink-0 items-center justify-center gap-1 rounded-lg border text-xs font-semibold transition-colors ${
                                                            selectTasksMode
                                                                ? "border-rose-300 bg-rose-50 px-2 text-rose-700"
                                                                : "w-8 border-border-subtle bg-surface text-text-muted hover:border-navy/35 hover:bg-surface-muted/60 hover:text-navy min-[400px]:w-9"
                                                        }`}
                                                    >
                                                        <CheckSquare className="h-4 w-4" />
                                                        {selectTasksMode && (
                                                            <span>Batal</span>
                                                        )}
                                                    </button>
                                                )}
                                                <button
                                                    type="button"
                                                    onClick={() =>
                                                        setShowFilters(
                                                            (v) => !v,
                                                        )
                                                    }
                                                    aria-expanded={showFilters}
                                                    aria-label="Filter daftar chat"
                                                    title="Filter status, kategori, dan staf"
                                                    className={`relative inline-flex h-9 w-8 shrink-0 items-center justify-center rounded-lg border transition-colors min-[400px]:w-9 ${
                                                        showFilters ||
                                                        activeFilterCount > 0
                                                            ? "border-navy/35 bg-indigo-50 text-navy"
                                                            : "border-border-subtle bg-surface text-text-muted hover:border-navy/35 hover:bg-surface-muted/60 hover:text-navy"
                                                    }`}
                                                >
                                                    <SlidersHorizontal className="h-4 w-4" />
                                                    {activeFilterCount > 0 && (
                                                        <span className="absolute -top-1 -right-1 flex h-4 min-w-4 items-center justify-center rounded-full bg-navy px-1 text-[10px] font-bold text-white tabular-nums ring-2 ring-surface">
                                                            {activeFilterCount}
                                                        </span>
                                                    )}
                                                </button>
                                            </div>
                                        )}
                                        {(isOwner || canCreateNote) && (
                                            <button
                                                type="button"
                                                onClick={() =>
                                                    setShowCreateModal(true)
                                                }
                                                aria-label={
                                                    isOwner
                                                        ? "Buat tugas atau NOT baru"
                                                        : "Buat NOT baru"
                                                }
                                                title={
                                                    isOwner
                                                        ? "Buat tugas atau NOT baru"
                                                        : "Buat NOT baru"
                                                }
                                                className={`inline-flex h-9 w-9 shrink-0 items-center justify-center rounded-lg text-white transition-colors ${accentBg}`}
                                            >
                                                <Plus className="h-4 w-4" />
                                            </button>
                                        )}
                                        <button
                                            type="button"
                                            onClick={() => setShowRecap(true)}
                                            aria-label="Ringkasan mingguan"
                                            title="Ringkasan mingguan: selesai, tertunda, dan keputusan penting"
                                            className="inline-flex h-9 w-8 shrink-0 items-center justify-center rounded-lg border border-border-subtle bg-surface text-navy transition-colors hover:border-navy/35 hover:bg-surface-muted/60 min-[400px]:w-9 lg:hidden"
                                        >
                                            <CalendarRange className="h-4 w-4" />
                                        </button>
                                    </div>
                                </div>

                                <div
                                    className={
                                        notApp
                                            ? "no-scrollbar flex items-center gap-1.5 overflow-x-auto sm:grid sm:grid-cols-3 sm:gap-1 sm:overflow-visible sm:rounded-lg sm:border sm:border-border-subtle sm:bg-surface-muted sm:p-0.5"
                                            : "grid grid-cols-3 gap-0.5 rounded-lg border border-border-subtle bg-surface-muted p-0.5"
                                    }
                                >
                                    {(
                                        [
                                            {
                                                key: "all",
                                                label: "Semua",
                                                count: 0,
                                                active:
                                                    !isNotesView &&
                                                    filters.date === "all",
                                                go: () =>
                                                    navigateFilter({
                                                        date: "all",
                                                        view: "active",
                                                    }),
                                            },
                                            {
                                                key: "today",
                                                label: "Hari Ini",
                                                count: stats.today_total,
                                                active:
                                                    !isNotesView &&
                                                    (filters.date === "today" ||
                                                        filters.date ===
                                                            "daily"),
                                                go: () =>
                                                    navigateFilter({
                                                        date: "today",
                                                        view: "active",
                                                    }),
                                            },
                                        ] as const
                                    ).map((tab) => (
                                        <button
                                            key={tab.key}
                                            type="button"
                                            onClick={tab.go}
                                            className={`inline-flex h-8 shrink-0 items-center justify-center gap-1.5 px-2.5 text-[12.5px] font-medium whitespace-nowrap transition-colors duration-150 ${
                                                notApp
                                                    ? "rounded-lg sm:rounded-[6px]"
                                                    : "rounded-[6px]"
                                            } ${
                                                tab.active
                                                    ? `${accentBg} text-white`
                                                    : notApp
                                                      ? "bg-surface-muted text-text-secondary hover:text-text-primary sm:bg-transparent sm:hover:bg-surface"
                                                      : "text-text-secondary hover:bg-surface/80 hover:text-text-primary"
                                            }`}
                                        >
                                            <span>{tab.label}</span>
                                            {tab.count > 0 && (
                                                <span
                                                    className={`rounded px-1.5 py-px text-[11px] font-medium tabular-nums ${
                                                        tab.active
                                                            ? "bg-white/15 text-white"
                                                            : "bg-surface text-text-muted"
                                                    }`}
                                                >
                                                    {tab.count}
                                                </span>
                                            )}
                                        </button>
                                    ))}
                                    <button
                                        type="button"
                                        title="Kumpulan pesan yang ditandai Note, dikelompokkan per tanggal"
                                        onClick={() =>
                                            navigateFilter({
                                                view: isNotesView
                                                    ? "active"
                                                    : "notes",
                                                date: "all",
                                            })
                                        }
                                        className={`inline-flex h-8 shrink-0 items-center justify-center gap-1.5 px-2.5 text-[12.5px] font-medium whitespace-nowrap transition-colors duration-150 ${
                                            notApp
                                                ? "rounded-lg sm:rounded-[6px]"
                                                : "rounded-[6px]"
                                        } ${
                                            isNotesView
                                                ? "bg-navy text-white"
                                                : "text-text-secondary hover:bg-surface/80 hover:text-text-primary"
                                        }`}
                                    >
                                        <StickyNote className="h-3.5 w-3.5 shrink-0" />
                                        <span>Note</span>
                                        {notesCount > 0 && (
                                            <span
                                                className={`rounded px-1.5 py-px text-[11px] font-medium tabular-nums ${
                                                    isNotesView
                                                        ? "bg-white/15 text-white"
                                                        : "border border-amber-200 bg-[#FFFBEB] text-amber-800"
                                                }`}
                                            >
                                                {notesCount}
                                            </span>
                                        )}
                                    </button>
                                    {notApp && !isNotesView && (
                                        <div className="ml-auto flex shrink-0 items-center gap-1 sm:hidden">
                                            {filteredTasks.some(
                                                (t) => t.can_delete,
                                            ) && (
                                                <button
                                                    type="button"
                                                    onClick={() => {
                                                        setSelectTasksMode(
                                                            (v) => !v,
                                                        );
                                                        setSelectedTaskIds([]);
                                                        setConfirmBulkTasks(
                                                            false,
                                                        );
                                                    }}
                                                    aria-label={
                                                        selectTasksMode
                                                            ? "Batal pilih"
                                                            : "Pilih chat"
                                                    }
                                                    className={`inline-flex h-8 shrink-0 items-center justify-center gap-1 rounded-full border text-xs font-semibold ${
                                                        selectTasksMode
                                                            ? "border-rose-300 bg-rose-50 px-2.5 text-rose-700"
                                                            : "w-8 border-border-subtle bg-surface text-text-muted"
                                                    }`}
                                                >
                                                    <CheckSquare className="h-3.5 w-3.5" />
                                                    {selectTasksMode && (
                                                        <span>Batal</span>
                                                    )}
                                                </button>
                                            )}
                                            <button
                                                type="button"
                                                onClick={() =>
                                                    setShowFilters((v) => !v)
                                                }
                                                aria-expanded={showFilters}
                                                aria-label="Filter daftar chat"
                                                className={`relative inline-flex h-8 w-8 shrink-0 items-center justify-center rounded-full border ${
                                                    showFilters ||
                                                    activeFilterCount > 0
                                                        ? "border-navy/35 bg-indigo-50 text-navy"
                                                        : "border-border-subtle bg-surface text-text-muted"
                                                }`}
                                            >
                                                <SlidersHorizontal className="h-3.5 w-3.5" />
                                                {activeFilterCount > 0 && (
                                                    <span className="absolute -top-1 -right-1 flex h-4 min-w-4 items-center justify-center rounded-full bg-navy px-1 text-[10px] text-white tabular-nums">
                                                        {activeFilterCount}
                                                    </span>
                                                )}
                                            </button>
                                        </div>
                                    )}
                                </div>

                                {selectTasksMode && !isNotesView && (
                                    <div className="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-rose-200 bg-rose-50/80 px-2.5 py-2 text-xs">
                                        <span className="font-semibold text-rose-900">
                                            {selectedTaskIds.length} NOT dipilih
                                        </span>
                                        <div className="flex flex-wrap items-center gap-1.5">
                                            {!confirmBulkTasks ? (
                                                <button
                                                    type="button"
                                                    disabled={
                                                        selectedTaskIds.length ===
                                                        0
                                                    }
                                                    onClick={() =>
                                                        setConfirmBulkTasks(
                                                            true,
                                                        )
                                                    }
                                                    className="inline-flex h-7 items-center gap-1 rounded-lg bg-rose-600 px-2.5 text-[11px] font-semibold text-white hover:bg-rose-700 disabled:opacity-40"
                                                >
                                                    <Trash2 className="h-3 w-3" />
                                                    Hapus NOT Terpilih
                                                </button>
                                            ) : (
                                                <>
                                                    <button
                                                        type="button"
                                                        onClick={
                                                            deleteSelectedTasks
                                                        }
                                                        className="inline-flex h-7 items-center gap-1 rounded-lg bg-rose-700 px-2.5 text-[11px] font-semibold text-white hover:bg-rose-800"
                                                    >
                                                        Ya, Hapus ({selectedTaskIds.length})
                                                    </button>
                                                    <button
                                                        type="button"
                                                        onClick={() =>
                                                            setConfirmBulkTasks(
                                                                false,
                                                            )
                                                        }
                                                        className="inline-flex h-7 items-center rounded-lg border border-border-subtle bg-surface px-2 text-[11px] font-semibold text-text-muted"
                                                    >
                                                        Batal
                                                    </button>
                                                </>
                                            )}
                                        </div>
                                    </div>
                                )}

                                {showFilters && !isNotesView && (
                                    <div className="grid grid-cols-1 gap-2 rounded-xl border border-border-subtle bg-surface-muted/40 p-2.5 sm:grid-cols-2">
                                        <label className="block">
                                            <span className="mb-1 block text-[11px] font-semibold text-text-muted">
                                                Label
                                            </span>
                                            <select
                                                value={
                                                    filters.category ?? "all"
                                                }
                                                onChange={(e) =>
                                                    navigateFilter({
                                                        category:
                                                            e.target.value,
                                                    })
                                                }
                                                className="h-10 w-full rounded-lg border border-border-subtle bg-surface px-2 text-[14px] text-text-primary outline-none focus:border-navy sm:h-8 sm:text-[13px]"
                                            >
                                                <option value="all">
                                                    Semua label
                                                </option>
                                                {categories.map((c) => (
                                                    <option
                                                        key={c.value}
                                                        value={c.value}
                                                    >
                                                        {c.label}
                                                    </option>
                                                ))}
                                            </select>
                                        </label>
                                        <label className="block">
                                            <span className="mb-1 block text-[11px] font-semibold text-text-muted">
                                                Status
                                            </span>
                                            <select
                                                value={filters.status}
                                                onChange={(e) =>
                                                    navigateFilter({
                                                        status: e.target.value,
                                                    })
                                                }
                                                className="h-10 w-full rounded-lg border border-border-subtle bg-surface px-2 text-[14px] text-text-primary outline-none focus:border-navy sm:h-8 sm:text-[13px]"
                                            >
                                                <option value="all">
                                                    Semua status
                                                </option>
                                                {statuses.map((s) => (
                                                    <option
                                                        key={s.value}
                                                        value={s.value}
                                                    >
                                                        {s.label}
                                                    </option>
                                                ))}
                                            </select>
                                        </label>
                                        {employees.length > 0 && (
                                            <label className="block">
                                                <span className="mb-1 block text-[11px] font-semibold text-text-muted">
                                                    Staf
                                                </span>
                                                <select
                                                    value={filters.assignee}
                                                    onChange={(e) =>
                                                        navigateFilter({
                                                            assignee:
                                                                e.target.value,
                                                        })
                                                    }
                                                    className="h-10 w-full rounded-lg border border-border-subtle bg-surface px-2 text-[14px] text-text-primary outline-none focus:border-navy sm:h-8 sm:text-[13px]"
                                                >
                                                    <option value="all">
                                                        Semua staf
                                                    </option>
                                                    {!isOwner && (
                                                        <option value="mine">
                                                            NOT untuk saya
                                                        </option>
                                                    )}
                                                    <option value="team">
                                                        NOT semua tim
                                                    </option>
                                                    <option value="private">
                                                        NOT pribadi saja
                                                    </option>
                                                    {employees.map((emp) => (
                                                        <option
                                                            key={emp.id}
                                                            value={String(
                                                                emp.id,
                                                            )}
                                                        >
                                                            {emp.name}
                                                        </option>
                                                    ))}
                                                </select>
                                            </label>
                                        )}
                                        <label className="flex cursor-pointer items-center gap-2 self-end rounded-lg border border-border-subtle bg-surface px-2.5 py-1.5 text-xs text-text-primary">
                                            <input
                                                type="checkbox"
                                                checked={
                                                    filters.view === "archive"
                                                }
                                                onChange={(e) =>
                                                    navigateFilter({
                                                        view: e.target.checked
                                                            ? "archive"
                                                            : "active",
                                                        date: "all",
                                                    })
                                                }
                                                className="accent-navy"
                                            />
                                            <Archive className="h-3.5 w-3.5 text-text-muted" />
                                            <span>
                                                Selesai lebih dari {archiveDays}{" "}
                                                hari
                                                {archivedCount > 0
                                                    ? `, ${archivedCount}`
                                                    : ""}
                                            </span>
                                        </label>
                                        <label className="flex cursor-pointer items-center gap-2 self-end rounded-lg border border-border-subtle bg-surface px-2.5 py-1.5 text-xs text-text-primary">
                                            <input
                                                type="checkbox"
                                                checked={
                                                    filters.view === "hidden"
                                                }
                                                onChange={(e) =>
                                                    navigateFilter({
                                                        view: e.target.checked
                                                            ? "hidden"
                                                            : "active",
                                                        date: "all",
                                                    })
                                                }
                                                className="accent-navy"
                                            />
                                            <EyeOff className="h-3.5 w-3.5 text-text-muted" />
                                            <span>
                                                Yang saya sembunyikan
                                                {hiddenCount > 0
                                                    ? `, ${hiddenCount}`
                                                    : ""}
                                            </span>
                                        </label>
                                        {activeFilterCount > 0 && (
                                            <button
                                                type="button"
                                                onClick={() =>
                                                    navigateFilter({
                                                        category: "all",
                                                        status: "all",
                                                        assignee: "all",
                                                        view: "active",
                                                    })
                                                }
                                                className="text-left text-xs font-semibold text-navy hover:underline sm:col-span-2"
                                            >
                                                Hapus semua filter
                                            </button>
                                        )}
                                    </div>
                                )}
                            </div>

                            <div
                                ref={leftListRef}
                                className={`min-h-0 flex-1 divide-y divide-border-subtle/80 overflow-y-auto ${
                                    notApp ? "pb-20 sm:pb-0" : ""
                                }`}
                            >
                                {isNotesView ? (
                                    <NotesFeed
                                        notes={notes}
                                        today={todayDate}
                                        search={searchText}
                                        isOwner={isOwner}
                                        currentUserId={auth?.user?.id ?? null}
                                        onOpen={(taskId, msgId) =>
                                            openTaskChat(taskId, msgId)
                                        }
                                    />
                                ) : (
                                    <>
                                        {filters.view !== "hidden" &&
                                            ((showGlobalRoomCard &&
                                                Boolean(globalRoom)) ||
                                                groupRooms.length > 0) && (
                                                <Fragment>
                                                    <div className="sticky top-0 z-10 flex items-center justify-between border-b border-border-subtle bg-surface-muted px-3.5 py-2 text-[11px] font-semibold tracking-wide text-navy uppercase">
                                                        <span>Grup Chat</span>
                                                        <span className="tabular-nums">
                                                            {(showGlobalRoomCard &&
                                                            globalRoom
                                                                ? 1
                                                                : 0) +
                                                                groupRooms.length}
                                                        </span>
                                                    </div>

                                                    {showGlobalRoomCard &&
                                                        globalRoom && (() => {
                                                            const gSelected =
                                                                activeTask?.id ===
                                                                globalRoom.id;
                                                            const gLast =
                                                                globalRoom
                                                                    .messages
                                                                    .length > 0
                                                                    ? globalRoom
                                                                          .messages[
                                                                          globalRoom
                                                                              .messages
                                                                              .length -
                                                                              1
                                                                      ]
                                                                    : null;
                                                            const gLatestId =
                                                                gLast?.id ?? 0;
                                                            const gLocallyRead =
                                                                (locallyReadMsgId[
                                                                    globalRoom
                                                                        .id
                                                                ] ?? 0) >=
                                                                gLatestId;
                                                            const gUnread =
                                                                gLocallyRead
                                                                    ? 0
                                                                    : globalRoom.unread_count;
                                                            const gTime = gLast
                                                                ? formatSidebarDateTime(
                                                                      gLast.created_at,
                                                                      todayDate,
                                                                  )
                                                                : "";
                                                            const gPreview = gLast
                                                                ? `${gLast.is_mine ? "Anda: " : `${gLast.sender_name}: `}${gLast.message}`
                                                                : "Kirim update terbaru untuk Owner, Admin, dan Karyawan";

                                                            return (
                                                                <div className="bg-slate-50/40">
                                                                    <button
                                                                        type="button"
                                                                        onClick={() => {
                                                                            if (
                                                                                selectTasksMode
                                                                            ) {
                                                                                return;
                                                                            }
                                                                            selectTask(
                                                                                globalRoom.id,
                                                                            );
                                                                        }}
                                                                        className={`flex w-full items-center gap-3 px-3.5 py-3 text-left transition-colors ${
                                                                            gSelected
                                                                                ? activeRowClass
                                                                                : "hover:bg-surface-muted/60"
                                                                        } ${selectTasksMode ? "opacity-60" : ""}`}
                                                                    >
                                                                        <GroupRoomAvatar
                                                                            type={
                                                                                globalRoom.room_avatar_type ??
                                                                                "all_team"
                                                                            }
                                                                            size={40}
                                                                            title={
                                                                                globalRoom.title
                                                                            }
                                                                            className="shadow-2xs ring-1 ring-navy/15"
                                                                        />
                                                                        <div className="min-w-0 flex-1">
                                                                            <div className="flex items-center justify-between gap-2">
                                                                                <p className="truncate text-[13px] font-semibold text-text-primary">
                                                                                    {
                                                                                        globalRoom.title
                                                                                    }
                                                                                </p>
                                                                                {gTime && (
                                                                                    <span className="shrink-0 text-[11px] text-text-muted tabular-nums">
                                                                                        {
                                                                                            gTime
                                                                                        }
                                                                                    </span>
                                                                                )}
                                                                            </div>
                                                                            <div className="mt-0.5 flex items-center justify-between gap-2">
                                                                                <p className="min-w-0 flex-1 truncate text-xs text-text-muted">
                                                                                    {
                                                                                        gPreview
                                                                                    }
                                                                                </p>
                                                                                {gUnread >
                                                                                    0 && (
                                                                                    <span className="inline-flex h-5 min-w-5 shrink-0 items-center justify-center rounded-full bg-navy px-1.5 text-[11px] font-semibold text-white tabular-nums">
                                                                                        {
                                                                                            gUnread
                                                                                        }
                                                                                    </span>
                                                                                )}
                                                                            </div>
                                                                        </div>
                                                                    </button>
                                                                </div>
                                                            );
                                                        })()}

                                                    {groupRooms.map((g) => {
                                                        const selected =
                                                            activeTask?.id ===
                                                            g.id;
                                                        const lastMsg =
                                                            g.messages.length >
                                                            0
                                                                ? g.messages[
                                                                      g.messages
                                                                          .length -
                                                                          1
                                                                  ]
                                                                : null;
                                                        const latestMsgId =
                                                            lastMsg?.id ?? 0;
                                                        const hasLocallyRead =
                                                            (locallyReadMsgId[
                                                                g.id
                                                            ] ?? 0) >=
                                                            latestMsgId;
                                                        const incomingUnread =
                                                            hasLocallyRead
                                                                ? 0
                                                                : g.unread_count;
                                                        const lastTime =
                                                            formatSidebarDateTime(
                                                                lastMsg?.created_at ??
                                                                    g.created_at,
                                                                todayDate,
                                                                g.task_date,
                                                            );
                                                        const previewText =
                                                            lastMsg
                                                                ? `${lastMsg.is_mine ? "Anda: " : `${lastMsg.sender_name}: `}${lastMsg.forwarded_from ? "Diteruskan: " : ""}${lastMsg.message}`
                                                                : g.description ||
                                                                  "Belum ada pesan";
                                                        const picked =
                                                            selectedTaskIds.includes(
                                                                g.id,
                                                            );

                                                        return (
                                                            <button
                                                                key={g.id}
                                                                type="button"
                                                                onClick={() => {
                                                                    if (
                                                                        selectTasksMode
                                                                    ) {
                                                                        if (
                                                                            g.can_delete
                                                                        ) {
                                                                            toggleTaskSelection(
                                                                                g.id,
                                                                            );
                                                                        }
                                                                        return;
                                                                    }
                                                                    selectTask(
                                                                        g.id,
                                                                    );
                                                                }}
                                                                className={`flex w-full items-center gap-3 px-3.5 py-3 text-left transition-colors ${
                                                                    selectTasksMode &&
                                                                    picked
                                                                        ? "bg-rose-50/70"
                                                                        : selected
                                                                          ? activeRowClass
                                                                          : "hover:bg-surface-muted/60"
                                                                } ${selectTasksMode && !g.can_delete ? "opacity-50" : ""}`}
                                                            >
                                                                {selectTasksMode && (
                                                                    <span
                                                                        aria-hidden
                                                                        className={`flex h-4.5 w-4.5 shrink-0 items-center justify-center rounded border ${
                                                                            !g.can_delete
                                                                                ? "border-border-subtle bg-surface-muted"
                                                                                : picked
                                                                                  ? "border-rose-600 bg-rose-600 text-white"
                                                                                  : "border-border-subtle bg-surface"
                                                                        }`}
                                                                    >
                                                                        {picked && (
                                                                            <Check className="h-3 w-3" />
                                                                        )}
                                                                    </span>
                                                                )}
                                                                <GroupRoomAvatar
                                                                    type={
                                                                        g.room_avatar_type ??
                                                                        (g.is_assistant_room
                                                                            ? "daily_assistant"
                                                                            : "custom_group")
                                                                    }
                                                                    size={40}
                                                                    title={`Grup ${g.title}`}
                                                                    className="shadow-2xs ring-1 ring-navy/15"
                                                                />
                                                                <div className="min-w-0 flex-1">
                                                                    <div className="flex items-center justify-between gap-2">
                                                                        <p className="truncate text-[13px] font-semibold text-text-primary">
                                                                            {
                                                                                g.title
                                                                            }
                                                                        </p>
                                                                        <span className="shrink-0 text-[11px] text-text-muted tabular-nums">
                                                                            {
                                                                                lastTime
                                                                            }
                                                                        </span>
                                                                    </div>
                                                                    <div className="mt-0.5 flex items-center justify-between gap-2">
                                                                        <p className="min-w-0 flex-1 truncate text-xs text-text-muted">
                                                                            {
                                                                                previewText
                                                                            }
                                                                        </p>
                                                                        {incomingUnread >
                                                                            0 && (
                                                                            <span
                                                                                title={`${incomingUnread} chat masuk belum dibaca`}
                                                                                className="inline-flex h-5 min-w-5 shrink-0 items-center justify-center rounded-full bg-navy px-1.5 text-[11px] font-semibold text-white tabular-nums"
                                                                            >
                                                                                {
                                                                                    incomingUnread
                                                                                }
                                                                            </span>
                                                                        )}
                                                                    </div>
                                                                </div>
                                                            </button>
                                                        );
                                                    })}
                                                </Fragment>
                                            )}

                                        {nonGroupTasks.length === 0 &&
                                        availableDirectPeers.length === 0 ? (
                                            <div
                                                className={`flex flex-col items-center justify-center p-8 text-center text-xs text-text-muted ${
                                                    filters.view !== "hidden" &&
                                                    ((showGlobalRoomCard &&
                                                        Boolean(globalRoom)) ||
                                                        groupRooms.length > 0)
                                                        ? "py-6"
                                                        : "h-full"
                                                }`}
                                            >
                                                <MessageSquare className="mb-2 h-6 w-6 text-text-muted/60" />
                                                {filters.view === "hidden"
                                                    ? "Tidak ada NOT yang Anda sembunyikan."
                                                    : groupRooms.length > 0 ||
                                                        (showGlobalRoomCard &&
                                                            Boolean(globalRoom))
                                                      ? "Belum ada chat personal atau tugas lain pada filter ini."
                                                      : "Belum ada NOT pada filter ini."}
                                            </div>
                                        ) : (
                                            <>
                                                {(directRooms.length > 0 ||
                                                    availableDirectPeers.length >
                                                        0) && (
                                                    <Fragment>
                                                        <div className="sticky top-0 z-10 flex items-center justify-between border-b border-border-subtle bg-surface-muted px-3.5 py-2 text-[11px] font-semibold tracking-wide text-text-muted uppercase">
                                                            <span>
                                                                Chat Personal
                                                            </span>
                                                            <span className="tabular-nums">
                                                                {directRooms.length +
                                                                    availableDirectPeers.length}
                                                            </span>
                                                        </div>
                                                        {directRooms.map(
                                                            (t) => {
                                                                const selected =
                                                                    activeTask?.id ===
                                                                    t.id;
                                                                const lastMsg =
                                                                    t.messages
                                                                        .length >
                                                                    0
                                                                        ? t
                                                                              .messages[
                                                                              t
                                                                                  .messages
                                                                                  .length -
                                                                                  1
                                                                          ]
                                                                        : null;
                                                                const latestMsgId =
                                                                    lastMsg?.id ??
                                                                    0;
                                                                const hasLocallyRead =
                                                                    (locallyReadMsgId[
                                                                        t.id
                                                                    ] ?? 0) >=
                                                                    latestMsgId;
                                                                const incomingUnread =
                                                                    hasLocallyRead
                                                                        ? 0
                                                                        : t.unread_count;
                                                                const peerVariant:
                                                                    | "owner"
                                                                    | "karyawan" =
                                                                    t.peer_role_label ===
                                                                    "Owner"
                                                                        ? "owner"
                                                                        : "karyawan";
                                                                const lastTime =
                                                                    formatSidebarDateTime(
                                                                        lastMsg?.created_at ??
                                                                            t.created_at,
                                                                        todayDate,
                                                                        t.task_date,
                                                                    );
                                                                const previewText =
                                                                    lastMsg
                                                                        ? `${lastMsg.is_mine ? "Anda: " : `${lastMsg.sender_name}: `}${lastMsg.forwarded_from ? "Diteruskan: " : ""}${lastMsg.message}`
                                                                        : "Belum ada pesan";
                                                                const taskPicked =
                                                                    selectedTaskIds.includes(
                                                                        t.id,
                                                                    );
                                                                return (
                                                                    <button
                                                                        key={
                                                                            t.id
                                                                        }
                                                                        type="button"
                                                                        onClick={() => {
                                                                            if (
                                                                                selectTasksMode
                                                                            ) {
                                                                                if (
                                                                                    t.can_delete
                                                                                ) {
                                                                                    toggleTaskSelection(
                                                                                        t.id,
                                                                                    );
                                                                                }
                                                                                return;
                                                                            }
                                                                            selectTask(
                                                                                t.id,
                                                                            );
                                                                        }}
                                                                        className={`flex w-full items-start gap-3 px-3.5 py-3 text-left transition-colors ${
                                                                            selectTasksMode &&
                                                                            taskPicked
                                                                                ? "bg-rose-50/70"
                                                                                : selected
                                                                                  ? activeRowClass
                                                                                  : "hover:bg-surface-muted/50"
                                                                        } ${selectTasksMode && !t.can_delete ? "opacity-50" : ""}`}
                                                                    >
                                                                        {selectTasksMode && (
                                                                            <span
                                                                                aria-hidden
                                                                                className={`mt-2 flex h-4.5 w-4.5 shrink-0 items-center justify-center rounded border ${
                                                                                    !t.can_delete
                                                                                        ? "border-border-subtle bg-surface-muted"
                                                                                        : taskPicked
                                                                                          ? "border-rose-600 bg-rose-600 text-white"
                                                                                          : "border-border-subtle bg-surface"
                                                                                }`}
                                                                            >
                                                                                {taskPicked && (
                                                                                    <Check className="h-3 w-3" />
                                                                                )}
                                                                            </span>
                                                                        )}
                                                                        <RolePersonAvatar
                                                                            variant={
                                                                                peerVariant
                                                                            }
                                                                            avatarUrl={
                                                                                t.peer_avatar_url
                                                                            }
                                                                            preset={
                                                                                t.peer_avatar_preset
                                                                            }
                                                                            size="md"
                                                                            title={`Chat personal dengan ${t.peer_name ?? t.title}`}
                                                                        />
                                                                        <div className="min-w-0 flex-1">
                                                                            <div className="flex items-center justify-between gap-2">
                                                                                <p className="truncate text-[13px] font-semibold text-text-primary">
                                                                                    {t.peer_name ??
                                                                                        t.title}
                                                                                </p>
                                                                                <span className="shrink-0 text-[11px] text-text-muted tabular-nums">
                                                                                    {
                                                                                        lastTime
                                                                                    }
                                                                                </span>
                                                                            </div>
                                                                            <div className="mt-0.5 flex items-center justify-between gap-2">
                                                                                <p className="min-w-0 flex-1 truncate text-xs text-text-muted">
                                                                                    {
                                                                                        previewText
                                                                                    }
                                                                                </p>
                                                                                {incomingUnread >
                                                                                    0 && (
                                                                                    <span
                                                                                        title={`${incomingUnread} chat masuk belum dibaca`}
                                                                                        className="inline-flex h-5 min-w-5 shrink-0 items-center justify-center rounded-full bg-navy px-1.5 text-[11px] font-semibold text-white tabular-nums"
                                                                                    >
                                                                                        {
                                                                                            incomingUnread
                                                                                        }
                                                                                    </span>
                                                                                )}
                                                                            </div>
                                                                        </div>
                                                                    </button>
                                                                );
                                                            },
                                                        )}
                                                        {availableDirectPeers.map(
                                                            (emp) => {
                                                                const opening =
                                                                    openingDirectPeerId ===
                                                                    emp.id;
                                                                const peerVariant:
                                                                    | "owner"
                                                                    | "karyawan" =
                                                                    emp.role_label ===
                                                                    "Owner"
                                                                        ? "owner"
                                                                        : "karyawan";
                                                                return (
                                                                    <button
                                                                        key={`peer-${emp.id}`}
                                                                        type="button"
                                                                        disabled={
                                                                            selectTasksMode ||
                                                                            openingDirectPeerId !==
                                                                                null
                                                                        }
                                                                        onClick={() =>
                                                                            void openDirectChat(
                                                                                emp,
                                                                            )
                                                                        }
                                                                        className={`flex w-full items-start gap-3 px-3.5 py-3 text-left transition-colors ${
                                                                            selectTasksMode
                                                                                ? "opacity-45"
                                                                                : "hover:bg-surface-muted/50"
                                                                        }`}
                                                                    >
                                                                        <RolePersonAvatar
                                                                            variant={
                                                                                peerVariant
                                                                            }
                                                                            avatarUrl={
                                                                                emp.avatar_url
                                                                            }
                                                                            preset={
                                                                                emp.avatar_preset
                                                                            }
                                                                            size="md"
                                                                            title={`Chat personal dengan ${emp.name}`}
                                                                        />
                                                                        <div className="min-w-0 flex-1">
                                                                            <div className="flex items-center justify-between gap-2">
                                                                                <p className="truncate text-[13px] font-semibold text-text-primary">
                                                                                    {
                                                                                        emp.name
                                                                                    }
                                                                                </p>
                                                                                <span className="shrink-0 text-[11px] text-text-muted">
                                                                                    {
                                                                                        emp.role_label
                                                                                    }
                                                                                </span>
                                                                            </div>
                                                                            <p className="mt-0.5 truncate text-xs text-text-muted">
                                                                                {opening
                                                                                    ? "Membuka ruang chat..."
                                                                                    : "Ketuk untuk mulai chat personal"}
                                                                            </p>
                                                                        </div>
                                                                    </button>
                                                                );
                                                            },
                                                        )}
                                                    </Fragment>
                                                )}

                                                {taskRooms.length > 0 && (
                                                    <Fragment>
                                                        <div className="sticky top-0 z-10 flex items-center justify-between border-b border-border-subtle bg-surface-muted px-3.5 py-2 text-[11px] font-semibold tracking-wide text-text-muted uppercase">
                                                            <span>
                                                                Tugas NOT
                                                            </span>
                                                            <span className="tabular-nums">
                                                                {
                                                                    taskRooms.length
                                                                }
                                                            </span>
                                                        </div>
                                                        {taskRooms.map((t) => {
                                                            const selected =
                                                                activeTask?.id ===
                                                                t.id;
                                                            const lastMsg =
                                                                t.messages
                                                                    .length > 0
                                                                    ? t
                                                                          .messages[
                                                                          t
                                                                              .messages
                                                                              .length -
                                                                              1
                                                                      ]
                                                                    : null;
                                                            const latestMsgId =
                                                                lastMsg?.id ??
                                                                0;
                                                            const hasLocallyRead =
                                                                (locallyReadMsgId[
                                                                    t.id
                                                                ] ?? 0) >=
                                                                latestMsgId;
                                                            const incomingUnread =
                                                                hasLocallyRead
                                                                    ? 0
                                                                    : t.unread_count;
                                                            const peerVariant:
                                                                | "owner"
                                                                | "karyawan"
                                                                | "team" =
                                                                isOwner
                                                                    ? t.assigned_to ===
                                                                          null &&
                                                                      !t.is_private
                                                                        ? "team"
                                                                        : "karyawan"
                                                                    : "owner";
                                                            const lastTime =
                                                                formatSidebarDateTime(
                                                                    lastMsg?.created_at ??
                                                                        t.created_at,
                                                                    todayDate,
                                                                    t.task_date,
                                                                );
                                                            const previewText =
                                                                lastMsg
                                                                    ? `${lastMsg.is_mine ? "Anda: " : `${lastMsg.sender_name}: `}${lastMsg.forwarded_from ? "Diteruskan: " : ""}${lastMsg.message}`
                                                                    : t.description ||
                                                                      "Belum ada pesan";
                                                            const taskPicked =
                                                                selectedTaskIds.includes(
                                                                    t.id,
                                                                );
                                                            return (
                                                                <button
                                                                    key={t.id}
                                                                    type="button"
                                                                    onClick={() => {
                                                                        if (
                                                                            selectTasksMode
                                                                        ) {
                                                                            if (
                                                                                t.can_delete
                                                                            ) {
                                                                                toggleTaskSelection(
                                                                                    t.id,
                                                                                );
                                                                            }
                                                                            return;
                                                                        }
                                                                        selectTask(
                                                                            t.id,
                                                                        );
                                                                    }}
                                                                    className={`flex w-full items-start gap-3 px-3.5 py-3 text-left transition-colors ${
                                                                        selectTasksMode &&
                                                                        taskPicked
                                                                            ? "bg-rose-50/70"
                                                                            : selected
                                                                              ? activeRowClass
                                                                              : "hover:bg-surface-muted/50"
                                                                    } ${selectTasksMode && !t.can_delete ? "opacity-50" : ""}`}
                                                                >
                                                                    {selectTasksMode && (
                                                                        <span
                                                                            aria-hidden
                                                                            className={`mt-2 flex h-4.5 w-4.5 shrink-0 items-center justify-center rounded border ${
                                                                                !t.can_delete
                                                                                    ? "border-border-subtle bg-surface-muted"
                                                                                    : taskPicked
                                                                                      ? "border-rose-600 bg-rose-600 text-white"
                                                                                      : "border-border-subtle bg-surface"
                                                                            }`}
                                                                        >
                                                                            {taskPicked && (
                                                                                <Check className="h-3 w-3" />
                                                                            )}
                                                                        </span>
                                                                    )}
                                                                    <RolePersonAvatar
                                                                        variant={
                                                                            peerVariant
                                                                        }
                                                                        avatarUrl={
                                                                            isOwner
                                                                                ? t.assignee_avatar_url
                                                                                : t.creator_avatar_url
                                                                        }
                                                                        preset={
                                                                            isOwner
                                                                                ? t.assignee_avatar_preset
                                                                                : t.creator_avatar_preset
                                                                        }
                                                                        size="md"
                                                                        dotClass={statusDotClass(
                                                                            t.status,
                                                                        )}
                                                                        title={
                                                                            isOwner
                                                                                ? `Untuk ${t.assignee_name}`
                                                                                : `Dari ${t.creator_name}`
                                                                        }
                                                                    />
                                                                    <div className="min-w-0 flex-1">
                                                                        <div className="flex items-center justify-between gap-2">
                                                                            <p className="flex min-w-0 items-center gap-1 text-[13px] font-semibold text-text-primary">
                                                                                {t.is_private && (
                                                                                    <Lock
                                                                                        aria-label="NOT pribadi"
                                                                                        className="h-3 w-3 shrink-0 text-violet-700"
                                                                                    />
                                                                                )}
                                                                                <span className="truncate">
                                                                                    {
                                                                                        t.title
                                                                                    }
                                                                                </span>
                                                                            </p>
                                                                            <span className="shrink-0 text-[11px] text-text-muted tabular-nums">
                                                                                {
                                                                                    lastTime
                                                                                }
                                                                            </span>
                                                                        </div>
                                                                        <div className="mt-0.5 flex items-center justify-between gap-2">
                                                                            <p className="min-w-0 flex-1 truncate text-xs text-text-muted">
                                                                                {
                                                                                    previewText
                                                                                }
                                                                            </p>
                                                                            {incomingUnread >
                                                                                0 && (
                                                                                <span
                                                                                    title={`${incomingUnread} chat masuk belum dibaca`}
                                                                                    className="inline-flex h-5 min-w-5 shrink-0 items-center justify-center rounded-full bg-navy px-1.5 text-[11px] font-semibold text-white tabular-nums"
                                                                                >
                                                                                    {
                                                                                        incomingUnread
                                                                                    }
                                                                                </span>
                                                                            )}
                                                                        </div>
                                                                        <div className="mt-1.5 flex items-center gap-1 overflow-hidden">
                                                                            <span
                                                                                className={`rounded-md border px-1.5 py-0.5 text-[10.5px] font-medium whitespace-nowrap ${statusPillClass(t.status)}`}
                                                                            >
                                                                                {
                                                                                    t.status_label
                                                                                }
                                                                            </span>
                                                                            <span
                                                                                className="truncate rounded-md border border-border-subtle bg-surface-muted/70 px-1.5 py-0.5 text-[10.5px] whitespace-nowrap text-text-muted"
                                                                                title="Label NOT"
                                                                            >
                                                                                {
                                                                                    t.category_label
                                                                                }
                                                                            </span>
                                                                            {t.is_overdue && (
                                                                                <span className="shrink-0 rounded border border-rose-200 bg-rose-50 px-1.5 py-0.5 text-[10.5px] font-semibold whitespace-nowrap text-rose-700">
                                                                                    Terlambat
                                                                                </span>
                                                                            )}
                                                                            {t.start_date !==
                                                                                t.end_date && (
                                                                                <span className="inline-flex shrink-0 items-center gap-0.5 rounded border border-border-subtle bg-surface px-1.5 py-0.5 text-[10.5px] whitespace-nowrap text-text-muted">
                                                                                    <CalendarDays className="h-2.5 w-2.5" />
                                                                                    {formatRange(
                                                                                        t.start_date,
                                                                                        t.end_date,
                                                                                    )}
                                                                                </span>
                                                                            )}
                                                                            {t.proof_count >
                                                                                0 && (
                                                                                <span className="inline-flex shrink-0 items-center gap-0.5 rounded border border-emerald-200 bg-emerald-50 px-1.5 py-0.5 text-[10.5px] font-semibold whitespace-nowrap text-emerald-700">
                                                                                    <Paperclip className="h-2.5 w-2.5" />
                                                                                    {
                                                                                        t.proof_count
                                                                                    }{" "}
                                                                                    bukti
                                                                                </span>
                                                                            )}
                                                                            {(t.decisions_count ??
                                                                                0) >
                                                                                0 && (
                                                                                <span
                                                                                    className="inline-flex shrink-0 items-center gap-0.5 rounded border border-indigo-200 bg-indigo-50 px-1.5 py-0.5 text-[10.5px] font-semibold whitespace-nowrap text-navy"
                                                                                    title="Keputusan penting"
                                                                                >
                                                                                    <Flag className="h-2.5 w-2.5" />
                                                                                    {
                                                                                        t.decisions_count
                                                                                    }
                                                                                </span>
                                                                            )}
                                                                            {t.is_pinned_note && (
                                                                                <Pin className="h-3 w-3 shrink-0 text-navy" />
                                                                            )}
                                                                        </div>
                                                                    </div>
                                                                </button>
                                                            );
                                                        })}
                                                    </Fragment>
                                                )}
                                            </>
                                        )}
                                    </>
                                )}
                            </div>
                        </aside>

                        {/* PANEL KANAN: Ruang Chat Utama (mendukung Drag dan Drop file) */}
                        <section
                            onDragOver={(e) => {
                                if (!activeTask || isReadOnlyBotRoom) return;
                                e.preventDefault();
                                if (!draggingFile) setDraggingFile(true);
                            }}
                            onDragLeave={(e) => {
                                if (
                                    !e.currentTarget.contains(
                                        e.relatedTarget as Node,
                                    )
                                ) {
                                    setDraggingFile(false);
                                }
                            }}
                            onDrop={(e) => {
                                e.preventDefault();
                                setDraggingFile(false);
                                if (isReadOnlyBotRoom) return;
                                const dropped = Array.from(
                                    e.dataTransfer.files ?? [],
                                );
                                if (dropped.length > 0 && activeTask) {
                                    handlePickedFiles(dropped);
                                }
                            }}
                            className={`relative flex min-h-0 min-w-0 flex-col overflow-hidden bg-[#F3F5F9] lg:flex ${
                                mobileChatOpen ? "flex" : "hidden"
                            }`}
                        >
                            {draggingFile && (
                                <div className="pointer-events-none absolute inset-3 z-30 flex flex-col items-center justify-center rounded-[10px] border-2 border-dashed border-navy bg-indigo-50/90 text-center">
                                    <Paperclip className="mb-2 h-7 w-7 text-navy" />
                                    <p className="text-sm font-semibold text-navy">
                                        Lepaskan file di sini
                                    </p>
                                    <p className="text-xs text-text-muted">
                                        Boleh banyak sekaligus, sampai{" "}
                                        {MAX_FILES} file. File maks.{" "}
                                        {DOC_MAX_MB} MB, video maks.{" "}
                                        {VIDEO_MAX_MB} MB
                                    </p>
                                </div>
                            )}
                            {!activeTask ? (
                                <div className="flex flex-1 flex-col items-center justify-center p-8 text-center">
                                    <MessageSquare className="mb-2 h-8 w-8 text-text-muted/50" />
                                    <p className="text-sm font-semibold text-text-primary">
                                        Pilih tugas di sebelah kiri
                                    </p>
                                    <p className="mt-1 text-xs text-text-muted">
                                        Kirim arahan, foto bukti kerja, atau
                                        dokumen langsung dari ruang chat.
                                    </p>
                                </div>
                            ) : (
                                <>
                                    {/* Header Chat (Di Aplikasi HP tampil sebagai header native tunggal tanpa double header) */}
                                    <header
                                        className={`z-10 flex items-center justify-between gap-2 border-b px-3 sm:px-4 ${
                                            notApp
                                                ? "border-navy/15 bg-navy pt-[max(env(safe-area-inset-top),0.65rem)] pb-2.5 text-white lg:border-border-subtle lg:bg-surface lg:py-2.5 lg:text-text-primary"
                                                : "border-border-subtle bg-surface py-2.5"
                                        }`}
                                    >
                                        <div className="flex min-w-0 flex-1 items-center gap-2">
                                            <button
                                                type="button"
                                                onClick={() =>
                                                    setMobileChatOpen(false)
                                                }
                                                aria-label="Kembali ke daftar tugas"
                                                className={`-ml-1 flex h-9 w-9 shrink-0 items-center justify-center rounded-full transition lg:hidden ${
                                                    notApp
                                                        ? "text-white hover:bg-white/15 active:bg-white/20"
                                                        : "text-text-primary hover:bg-surface-muted active:bg-surface-muted"
                                                }`}
                                            >
                                                <ArrowLeft className="h-5 w-5" />
                                            </button>

                                            {activeTask.is_system_room ||
                                            activeTask.room_kind === "group" ||
                                            activeTask.is_group ? (
                                                <GroupRoomAvatar
                                                    type={
                                                        activeTask.room_avatar_type ??
                                                        (activeTask.is_system_room
                                                            ? "all_team"
                                                            : activeTask.is_assistant_room
                                                              ? "daily_assistant"
                                                              : "custom_group")
                                                    }
                                                    size={38}
                                                    title={activeTask.title}
                                                    className="shadow-2xs ring-1 ring-white/25 lg:ring-navy/15"
                                                />
                                            ) : (
                                                <RolePersonAvatar
                                                    variant={
                                                        activeTask.room_kind ===
                                                        "direct"
                                                            ? activeTask.peer_role_label ===
                                                              "Owner"
                                                                ? "owner"
                                                                : "karyawan"
                                                            : isOwner
                                                              ? activeTask.assigned_to ===
                                                                    null &&
                                                                !activeTask.is_private
                                                                  ? "team"
                                                                  : "karyawan"
                                                              : "owner"
                                                    }
                                                    avatarUrl={
                                                        activeTask.room_kind ===
                                                        "direct"
                                                            ? activeTask.peer_avatar_url
                                                            : isOwner
                                                              ? activeTask.assignee_avatar_url
                                                              : activeTask.creator_avatar_url
                                                    }
                                                    preset={
                                                        activeTask.room_kind ===
                                                        "direct"
                                                            ? activeTask.peer_avatar_preset
                                                            : isOwner
                                                              ? activeTask.assignee_avatar_preset
                                                              : activeTask.creator_avatar_preset
                                                    }
                                                    size="md"
                                                />
                                            )}

                                            <div className="min-w-0 flex-1">
                                                <div className="flex min-w-0 items-center gap-1.5">
                                                    <h2
                                                        className={`truncate text-sm font-semibold ${
                                                            notApp
                                                                ? "text-white lg:text-text-primary"
                                                                : "text-text-primary"
                                                        }`}
                                                    >
                                                        {activeTask.room_kind ===
                                                        "direct"
                                                            ? (activeTask.peer_name ??
                                                              activeTask.title)
                                                            : activeTask.title}
                                                    </h2>
                                                    <span
                                                        className={`hidden shrink-0 rounded border px-1.5 py-0.5 text-[11px] font-semibold whitespace-nowrap sm:inline ${
                                                            activeTask.is_system_room ||
                                                            activeTask.room_kind ===
                                                                "group" ||
                                                            activeTask.is_group
                                                                ? "border-indigo-200 bg-indigo-50 text-navy"
                                                                : activeTask.room_kind ===
                                                                    "direct"
                                                                  ? "border-slate-200 bg-slate-100 text-slate-700"
                                                                  : statusPillClass(
                                                                        activeTask.status,
                                                                    )
                                                        }`}
                                                    >
                                                        {activeTask.is_system_room
                                                            ? "Semua Tim"
                                                            : activeTask.room_kind ===
                                                                "direct"
                                                              ? "Personal"
                                                              : activeTask.status_label}
                                                    </span>
                                                </div>
                                                <p
                                                    className={`flex min-w-0 items-center gap-1 truncate text-[11px] ${
                                                        notApp
                                                            ? "text-white/75 lg:text-text-muted"
                                                            : "text-text-muted"
                                                    }`}
                                                >
                                                    <span
                                                        className={`shrink-0 rounded border px-1 py-px font-semibold whitespace-nowrap sm:hidden ${
                                                            notApp
                                                                ? "border-white/25 bg-white/15 text-white"
                                                                : activeTask.is_system_room ||
                                                                    activeTask.room_kind ===
                                                                        "group" ||
                                                                    activeTask.is_group
                                                                  ? "border-indigo-200 bg-indigo-50 text-navy"
                                                                  : activeTask.room_kind ===
                                                                      "direct"
                                                                    ? "border-slate-200 bg-slate-100 text-slate-700"
                                                                    : statusPillClass(
                                                                          activeTask.status,
                                                                      )
                                                        }`}
                                                    >
                                                        {activeTask.is_system_room
                                                            ? "Semua Tim"
                                                            : activeTask.room_kind ===
                                                                "direct"
                                                              ? "Personal"
                                                              : activeTask.status_label}
                                                    </span>
                                                    {activeTask.is_private &&
                                                        activeTask.room_kind !==
                                                            "direct" &&
                                                        activeTask.room_kind !==
                                                            "group" &&
                                                        !activeTask.is_group && (
                                                            <span
                                                                title="NOT pribadi: hanya pembuat dan penerima yang bisa melihat"
                                                                className="inline-flex shrink-0 items-center gap-0.5 rounded bg-violet-50 px-1 py-px font-semibold text-violet-800"
                                                            >
                                                                <Lock className="h-2.5 w-2.5" />
                                                                Pribadi
                                                            </span>
                                                        )}
                                                    <span className="truncate">
                                                        {activeTask.is_system_room
                                                            ? "Owner, Admin dan seluruh Karyawan"
                                                            : activeTask.room_kind ===
                                                                "direct"
                                                              ? (activeTask.peer_role_label ??
                                                                "Tim")
                                                              : activeTask.room_kind ===
                                                                      "group" ||
                                                                  activeTask.is_group
                                                                ? activeTask.room_avatar_type ===
                                                                  "tech_support"
                                                                    ? `Admin (Staf IT), Owner, dan Karyawan${roomMemberSuffix}`
                                                                    : activeTask.room_avatar_type ===
                                                                        "daily_assistant"
                                                                      ? `Asisten Otomatis${roomMemberSuffix}`
                                                                      : activeTask.is_assistant_room
                                                                        ? `Asisten Otomatis${roomMemberSuffix}`
                                                                        : `Grup Tim${roomMemberSuffix}`
                                                                : `Dari ${activeTask.creator_name} untuk ${activeTask.assignee_name} · ${formatRange(activeTask.start_date, activeTask.end_date)}${activeTask.due_time ? `, batas ${activeTask.due_time} WIB` : ""}`}
                                                        {activeTask.attachments_count >
                                                        0
                                                            ? ` · ${activeTask.attachments_count} lampiran`
                                                            : ""}
                                                    </span>
                                                </p>
                                            </div>
                                        </div>

                                        {/* Aksi Header: tombol utama terlihat, sisanya di menu titik tiga. */}
                                        <div className="flex shrink-0 items-center gap-1.5">
                                            {!notApp &&
                                                activeTask.source_label &&
                                                (isOwner ||
                                                    isStaffNavigablePath(
                                                        activeTask.source_path,
                                                    )) &&
                                                activeTask.source_path &&
                                                activeTask.source_path !==
                                                    "/tasks" && (
                                                    <Link
                                                        href={
                                                            activeTask.source_path
                                                        }
                                                        title={`Buka halaman ${activeTask.source_label}`}
                                                        className="hidden h-8 items-center gap-1 rounded-lg border border-indigo-200 bg-indigo-50 px-2 text-[11px] font-semibold text-navy hover:bg-indigo-100 sm:inline-flex"
                                                    >
                                                        <MapPin className="h-3.5 w-3.5" />
                                                        <span className="hidden xl:inline">
                                                            {
                                                                activeTask.source_label
                                                            }
                                                        </span>
                                                    </Link>
                                                )}

                                            {activeTask.is_system_room ||
                                            activeTask.room_kind === "direct" ||
                                            activeTask.room_kind === "group" ||
                                            activeTask.is_group ? null : !isOwner &&
                                              !activeTask.can_act ? (
                                                <span className="hidden h-8 items-center gap-1 rounded-lg border border-slate-200 bg-slate-100 px-2.5 text-[11px] font-semibold text-slate-700 sm:inline-flex">
                                                    <MessageCircle className="h-3.5 w-3.5" />
                                                    Diskusi Tim
                                                </span>
                                            ) : !isOwner ? (
                                                <>
                                                    {activeTask.status !==
                                                        "in_progress" &&
                                                        activeTask.status !==
                                                            "completed" &&
                                                        activeTask.status !==
                                                            "submitted" && (
                                                            <button
                                                                type="button"
                                                                onClick={() =>
                                                                    changeStatus(
                                                                        "in_progress",
                                                                    )
                                                                }
                                                                className="hidden h-8 items-center rounded-lg border border-sky-200 bg-sky-50 px-2.5 text-[11px] font-semibold text-sky-700 hover:bg-sky-100 sm:inline-flex"
                                                            >
                                                                Kerjakan
                                                            </button>
                                                        )}
                                                    {activeTask.status !==
                                                        "submitted" &&
                                                        activeTask.status !==
                                                            "completed" && (
                                                            <button
                                                                type="button"
                                                                onClick={() =>
                                                                    changeStatus(
                                                                        "submitted",
                                                                        true,
                                                                    )
                                                                }
                                                                className="inline-flex h-8 items-center gap-1 rounded-lg bg-emerald-600 px-2.5 text-[11px] font-semibold text-white hover:bg-emerald-700"
                                                            >
                                                                <CheckCircle2 className="h-3.5 w-3.5" />
                                                                <span>
                                                                    Selesai
                                                                </span>
                                                                {currentFile && (
                                                                    <span className="hidden sm:inline">
                                                                        + Bukti
                                                                    </span>
                                                                )}
                                                            </button>
                                                        )}
                                                </>
                                            ) : (
                                                <>
                                                    {activeTask.status !==
                                                        "revision" &&
                                                        activeTask.status !==
                                                            "completed" && (
                                                            <button
                                                                type="button"
                                                                onClick={() =>
                                                                    changeStatus(
                                                                        "revision",
                                                                    )
                                                                }
                                                                title="Minta revisi"
                                                                aria-label="Minta revisi"
                                                                className="inline-flex h-8 items-center gap-1 rounded-lg border border-amber-200 bg-amber-50 px-2.5 text-[11px] font-semibold text-amber-800 hover:bg-amber-100"
                                                            >
                                                                <RotateCcw className="h-3.5 w-3.5" />
                                                                <span className="hidden sm:inline">
                                                                    Revisi
                                                                </span>
                                                            </button>
                                                        )}
                                                    {activeTask.status !==
                                                        "completed" && (
                                                        <button
                                                            type="button"
                                                            onClick={() =>
                                                                changeStatus(
                                                                    "completed",
                                                                )
                                                            }
                                                            title="Setujui selesai"
                                                            aria-label="Setujui selesai"
                                                            className="inline-flex h-8 items-center gap-1 rounded-lg bg-emerald-600 px-2.5 text-[11px] font-semibold text-white hover:bg-emerald-700"
                                                        >
                                                            <CheckCircle2 className="h-3.5 w-3.5" />
                                                            <span className="hidden sm:inline">
                                                                Setujui
                                                            </span>
                                                        </button>
                                                    )}
                                                </>
                                            )}

                                            <TaskActionsMenu
                                                darkOnMobile={notApp}
                                                items={[
                                                    !activeTask.is_system_room &&
                                                        activeTask.can_schedule && {
                                                        label: "Atur jadwal",
                                                        icon: CalendarDays,
                                                        run: () =>
                                                            setScheduleEditOpen(
                                                                true,
                                                            ),
                                                    },
                                                    !activeTask.is_system_room &&
                                                        isOwner && {
                                                        label: "Ulangi untuk hari ini",
                                                        icon: CopyPlus,
                                                        run: () =>
                                                            router.post(
                                                                `/tasks/${activeTask.id}/repeat-today`,
                                                            ),
                                                    },
                                                    !activeTask.is_system_room &&
                                                        isOwner &&
                                                        activeTask.status ===
                                                            "completed" && {
                                                            label: "Minta revisi",
                                                            icon: RotateCcw,
                                                            run: () =>
                                                                changeStatus(
                                                                    "revision",
                                                                ),
                                                        },
                                                    !activeTask.is_system_room &&
                                                        isOwner && {
                                                        label: activeTask.is_pinned_note
                                                            ? "Lepas dari layar staf"
                                                            : "Tempel di layar staf",
                                                        icon: activeTask.is_pinned_note
                                                            ? PinOff
                                                            : Pin,
                                                        run: () =>
                                                            router.patch(
                                                                `/tasks/${activeTask.id}/pin`,
                                                                {},
                                                                {
                                                                    preserveScroll: true,
                                                                },
                                                            ),
                                                    },
                                                    !activeTask.is_system_room && {
                                                        label: activeTask.is_hidden
                                                            ? "Tampilkan lagi di daftar saya"
                                                            : "Sembunyikan dari daftar saya",
                                                        hint: activeTask.is_hidden
                                                            ? undefined
                                                            : "Orang lain tetap melihat",
                                                        icon: activeTask.is_hidden
                                                            ? Eye
                                                            : EyeOff,
                                                        run: () =>
                                                            router.patch(
                                                                `/tasks/${activeTask.id}/hide`,
                                                                {},
                                                                {
                                                                    preserveScroll: true,
                                                                    onSuccess:
                                                                        () =>
                                                                            setMobileChatOpen(
                                                                                false,
                                                                            ),
                                                                },
                                                            ),
                                                    },
                                                    activeTask.messages.some(
                                                        (m) =>
                                                            m.can_delete ??
                                                            (!activeTask.is_system_room &&
                                                                (isOwner ||
                                                                    m.is_mine)),
                                                    ) && {
                                                            label: selectMsgsMode
                                                                ? "Batal pilih chat"
                                                                : "Pilih dan hapus chat",
                                                            hint: "Hapus gabung / beberapa chat",
                                                            icon: CheckSquare,
                                                            run: () => {
                                                                setSelectMsgsMode(
                                                                    (v) => !v,
                                                                );
                                                                setSelectedMsgIds(
                                                                    [],
                                                                );
                                                                setConfirmBulkMsgs(
                                                                    false,
                                                                );
                                                            },
                                                        },
                                                    !notApp &&
                                                        Boolean(
                                                            activeTask.source_label,
                                                        ) &&
                                                        (isOwner ||
                                                            isStaffNavigablePath(
                                                                activeTask.source_path,
                                                            )) &&
                                                        Boolean(
                                                            activeTask.source_path,
                                                        ) &&
                                                        activeTask.source_path !==
                                                            "/tasks" && {
                                                            label: `Buka ${activeTask.source_label}`,
                                                            icon: MapPin,
                                                            run: () =>
                                                                router.visit(
                                                                    activeTask.source_path!,
                                                                ),
                                                        },
                                                    !activeTask.is_system_room &&
                                                        !isOwner &&
                                                        activeTask.can_act &&
                                                        activeTask.room_kind !==
                                                            "direct" &&
                                                        activeTask.room_kind !==
                                                            "group" &&
                                                        !activeTask.is_group &&
                                                        activeTask.status !==
                                                            "in_progress" &&
                                                        activeTask.status !==
                                                            "completed" &&
                                                        activeTask.status !==
                                                            "submitted" && {
                                                            label: "Tandai sedang dikerjakan",
                                                            icon: CheckCircle2,
                                                            run: () =>
                                                                changeStatus(
                                                                    "in_progress",
                                                                ),
                                                        },
                                                    !activeTask.is_system_room &&
                                                        activeTask.can_delete && {
                                                        label: "Hapus NOT",
                                                        hint: "Untuk semua orang",
                                                        icon: Trash2,
                                                        danger: true,
                                                        run: async () => {
                                                            const ok =
                                                                await askConfirm(
                                                                    {
                                                                        title: `Hapus NOT "${activeTask.title}"?`,
                                                                        message:
                                                                            "Seluruh isi chat dan lampiran di ruang ini akan ikut terhapus untuk semua orang.",
                                                                        confirmLabel:
                                                                            "Hapus NOT",
                                                                        danger: true,
                                                                    },
                                                                );
                                                            if (!ok) return;
                                                            router.delete(
                                                                `/tasks/${activeTask.id}`,
                                                                {
                                                                    preserveScroll: true,
                                                                    onSuccess:
                                                                        () =>
                                                                            setMobileChatOpen(
                                                                                false,
                                                                            ),
                                                                },
                                                            );
                                                        },
                                                    },
                                                ]}
                                            />
                                        </div>
                                    </header>

                                    {/* Bar Pin Keputusan Penting — tepat di bawah header, tidak mengambang menutupi pesan chat */}
                                    {activeTask.messages.some(
                                        (m) => m.is_decision,
                                    ) && (
                                        <div className="shrink-0 border-b border-indigo-200/70 bg-indigo-50/75 px-3.5 py-2 text-xs sm:px-5">
                                            <button
                                                type="button"
                                                onClick={() =>
                                                    setShowDecisions((v) => !v)
                                                }
                                                className="flex w-full items-center justify-between gap-2 font-semibold text-navy"
                                            >
                                                <span className="inline-flex items-center gap-1.5">
                                                    <Flag className="h-3.5 w-3.5 text-navy" />
                                                    Keputusan penting (
                                                    {
                                                        activeTask.messages.filter(
                                                            (m) =>
                                                                m.is_decision,
                                                        ).length
                                                    }
                                                    )
                                                </span>
                                                <span className="inline-flex items-center gap-1 text-[11px] font-medium text-text-muted">
                                                    {showDecisions
                                                        ? "Tutup"
                                                        : "Lihat"}
                                                    {showDecisions ? (
                                                        <ChevronUp className="h-3.5 w-3.5" />
                                                    ) : (
                                                        <ChevronDown className="h-3.5 w-3.5" />
                                                    )}
                                                </span>
                                            </button>
                                            {showDecisions && (
                                                <ul className="mt-2 max-h-40 space-y-1 overflow-y-auto border-t border-indigo-200/60 pt-2">
                                                    {activeTask.messages
                                                        .filter(
                                                            (m) =>
                                                                m.is_decision,
                                                        )
                                                        .map((m) => (
                                                            <li key={m.id}>
                                                                <button
                                                                    type="button"
                                                                    onClick={() =>
                                                                        jumpToMessage(
                                                                            m.id,
                                                                        )
                                                                    }
                                                                    className="w-full rounded-lg bg-surface/80 px-2.5 py-1.5 text-left transition-colors hover:bg-surface"
                                                                >
                                                                    <span className="line-clamp-2 text-text-primary">
                                                                        {(
                                                                            m.message ||
                                                                            m.attachment_name ||
                                                                            "Lampiran"
                                                                        ).replace(
                                                                            /\*/g,
                                                                            "",
                                                                        )}
                                                                    </span>
                                                                    <span className="text-[11px] text-text-muted">
                                                                        {
                                                                            m.sender_name
                                                                        }{" "}
                                                                        ·{" "}
                                                                        {formatClock(
                                                                            m.created_at,
                                                                        )}
                                                                        {m.decision_marked_by
                                                                            ? ` · ditandai ${m.decision_marked_by}`
                                                                            : ""}
                                                                    </span>
                                                                </button>
                                                            </li>
                                                        ))}
                                                </ul>
                                            )}
                                        </div>
                                    )}

                                    {/* Area Bubble Chat */}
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
                                        {activeTask.room_kind === "direct" ? (
                                            activeMessages.length === 0 ? (
                                                <div className="mb-3 flex justify-center">
                                                    <span className="inline-flex items-center gap-1.5 rounded-lg bg-white/95 px-3 py-1 text-[11px] font-medium text-text-secondary shadow-[0_1px_1px_rgba(11,20,26,0.08)]">
                                                        <Lock className="h-3 w-3 text-navy" />
                                                        Percakapan pribadi dengan{" "}
                                                        {activeTask.peer_name ??
                                                            activeTask.title}
                                                    </span>
                                                </div>
                                            ) : null
                                        ) : activeTask.is_system_room ? (
                                            <div className="mb-3 flex justify-center">
                                                <span className="inline-flex items-center gap-1.5 rounded-lg bg-white/95 px-3 py-1 text-[11px] font-medium text-navy shadow-[0_1px_1px_rgba(11,20,26,0.08)]">
                                                    <Users className="h-3 w-3" />
                                                    Grup Junso · Owner, Admin dan
                                                    Karyawan
                                                </span>
                                            </div>
                                        ) : activeTask.room_kind ===
                                              "group" || activeTask.is_group ? (
                                            <div className="mb-3 flex justify-center">
                                                <span className="inline-flex items-center gap-1.5 rounded-lg bg-white/95 px-3 py-1 text-[11px] font-medium text-navy shadow-[0_1px_1px_rgba(11,20,26,0.08)]">
                                                    <Users className="h-3 w-3" />
                                                    Grup Tim ·{" "}
                                                    {activeTask.title} (
                                                    {activeTask.member_count ??
                                                        0}{" "}
                                                    anggota)
                                                </span>
                                            </div>
                                        ) : (
                                            <>
                                                <div className="mb-2.5 flex justify-center">
                                                    <span className="rounded-lg border border-border-subtle/80 bg-white/95 px-3 py-1 text-[11px] font-medium text-text-secondary shadow-[0_1px_2px_rgba(15,23,42,0.04)]">
                                                        {formatRange(
                                                            activeTask.start_date,
                                                            activeTask.end_date,
                                                        )}{" "}
                                                        ·{" "}
                                                        {
                                                            activeTask.category_label
                                                        }
                                                        {activeTask.is_overdue && (
                                                            <span className="ml-1.5 text-rose-600">
                                                                · Terlambat
                                                            </span>
                                                        )}
                                                    </span>
                                                </div>

                                                {/* Kartu Instruksi Awal */}
                                                <div className="mx-auto mb-3 max-w-xl rounded-[12px] border border-border-subtle bg-surface p-3.5 shadow-[0_1px_2px_rgba(15,23,42,0.05)]">
                                                    <div className="flex flex-wrap items-center justify-between gap-2">
                                                        <span className="inline-flex items-center gap-2 text-[11px] font-semibold text-navy">
                                                            <RolePersonAvatar
                                                                variant={
                                                                    activeTask.creator_role_label ===
                                                                    "Owner"
                                                                        ? "owner"
                                                                        : "karyawan"
                                                                }
                                                                avatarUrl={
                                                                    activeTask.creator_avatar_url
                                                                }
                                                                preset={
                                                                    activeTask.creator_avatar_preset
                                                                }
                                                                size="xs"
                                                            />
                                                            Instruksi{" "}
                                                            {
                                                                activeTask.creator_name
                                                            }
                                                        </span>
                                                        <span
                                                            className={`rounded border px-1.5 py-0.5 text-[11px] font-semibold ${priorityPillClass(activeTask.priority)}`}
                                                        >
                                                            {
                                                                activeTask.priority_label
                                                            }
                                                        </span>
                                                    </div>
                                                    <p className="mt-1 text-xs font-semibold text-text-primary">
                                                        {activeTask.title}
                                                    </p>
                                                    {activeTask.description && (
                                                        <RichMessage
                                                            text={
                                                                activeTask.description
                                                            }
                                                            collapseAfter={10}
                                                            className="mt-1.5 text-text-primary"
                                                        />
                                                    )}
                                                </div>
                                            </>
                                        )}

                                        {/* Pesan dan Lampiran */}
                                        {activeMessages.length === 0 ? (
                                            activeTask.room_avatar_type ===
                                            "tech_support" ? (
                                                <div className="mx-auto my-8 flex max-w-md flex-col items-center rounded-[10px] border border-slate-200/80 bg-surface px-6 py-6 text-center shadow-2xs">
                                                    <GroupRoomAvatar
                                                        type="tech_support"
                                                        size={48}
                                                        className="mb-3 shadow-sm ring-1 ring-teal-900/15"
                                                    />
                                                    <p className="text-sm font-semibold text-text-primary">
                                                        Grup Masalah Teknis · Staf IT
                                                    </p>
                                                    <p className="mt-1.5 text-xs leading-relaxed text-text-muted">
                                                        Khusus chat Admin (Staf IT), Owner, dan Karyawan. Laporkan kendala aplikasi, error, atau kirim screenshot di sini agar segera ditangani Staf IT.
                                                    </p>
                                                </div>
                                            ) : (
                                                <div className="py-6 text-center text-xs text-text-muted">
                                                    Belum ada pesan. Kirim arahan,
                                                    foto bukti, atau dokumen di
                                                    bawah.
                                                </div>
                                            )
                                        ) : (
                                            activeMessages.map((msg, idx) => {
                                                const curDateKey =
                                                    getWibDateKey(
                                                        msg.created_at,
                                                    );
                                                const prevDateKey =
                                                    idx > 0
                                                        ? getWibDateKey(
                                                              activeMessages[
                                                                  idx - 1
                                                              ].created_at,
                                                          )
                                                        : "";
                                                const showDateDivider =
                                                    Boolean(curDateKey) &&
                                                    curDateKey !== prevDateKey;
                                                const msgClock = formatClock(
                                                    msg.created_at,
                                                );
                                                const msgFullWib =
                                                    msg.created_full_label ||
                                                    formatFullDateTimeWib(
                                                        msg.created_at,
                                                    );
                                                const canDeleteMsg =
                                                    msg.id > 0 &&
                                                    (msg.can_delete ??
                                                        (!activeTask.is_system_room
                                                            ? isOwner ||
                                                              msg.is_mine
                                                            : msg.is_mine));
                                                const canReplyPrivate =
                                                    msg.id > 0 &&
                                                    (msg.can_reply_private ??
                                                        !msg.is_mine);
                                                const msgPicked =
                                                    selectedMsgIds.includes(
                                                        msg.id,
                                                    );
                                                const senderVariant:
                                                    | "owner"
                                                    | "karyawan"
                                                    | "admin" =
                                                    msg.sender_role === "owner"
                                                        ? "owner"
                                                        : msg.sender_role ===
                                                            "administrator"
                                                          ? "admin"
                                                          : "karyawan";

                                                const dateDividerNode =
                                                    showDateDivider && (
                                                        <div className="my-3 flex justify-center">
                                                            <span className="rounded-lg border border-border-subtle/80 bg-white/95 px-3 py-1 text-[11px] font-medium text-text-secondary shadow-[0_1px_2px_rgba(15,23,42,0.04)]">
                                                                {formatChatDateDivider(
                                                                    curDateKey,
                                                                    todayDate,
                                                                )}
                                                            </span>
                                                        </div>
                                                    );

                                                const isDirectRoom =
                                                    activeTask.room_kind ===
                                                    "direct";
                                                const prevMsg =
                                                    idx > 0
                                                        ? activeMessages[
                                                              idx - 1
                                                          ]
                                                        : null;
                                                const isFirstInGroup =
                                                    showDateDivider ||
                                                    prevMsg === null ||
                                                    prevMsg.message_type ===
                                                        "status_update" ||
                                                    Boolean(prevMsg.is_bot) ||
                                                    prevMsg.user_id !==
                                                        msg.user_id ||
                                                    prevMsg.is_mine !==
                                                        msg.is_mine;
                                                const showSenderHeader =
                                                    (!msg.is_mine &&
                                                        !isDirectRoom &&
                                                        isFirstInGroup) ||
                                                    msg.is_daily_note ||
                                                    msg.is_decision ||
                                                    msg.is_proof;
                                                const hasImageMedia = Boolean(
                                                    msg.attachment_url &&
                                                        msg.attachment_is_image,
                                                );
                                                const hasVideoMedia = Boolean(
                                                    msg.attachment_url &&
                                                        msg.attachment_is_video,
                                                );
                                                const hasMediaFrame =
                                                    hasImageMedia ||
                                                    hasVideoMedia;
                                                const hasFileMedia = Boolean(
                                                    msg.attachment_url &&
                                                        !hasMediaFrame,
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
                                                    isSimpleInlineChatText(
                                                        msg.message,
                                                    );
                                                const rowGapClass =
                                                    idx === 0 || showDateDivider
                                                        ? ""
                                                        : isFirstInGroup
                                                          ? "mt-2.5"
                                                          : "mt-[3px]";

                                                if (
                                                    msg.message_type ===
                                                    "status_update"
                                                ) {
                                                    if (msg.is_bot) {
                                                        return (
                                                            <Fragment
                                                                key={msg.id}
                                                            >
                                                                {
                                                                    dateDividerNode
                                                                }
                                                                <div className="mt-2.5 flex items-start gap-2.5">
                                                                    <AssistantAvatar
                                                                        size={36}
                                                                        shape="circle"
                                                                        className="mt-0.5 ring-1 ring-border-subtle"
                                                                    />
                                                                    <div className="min-w-0 flex-1 rounded-[10px] rounded-tl-md border border-border-subtle bg-surface px-4 py-3 text-xs text-text-primary">
                                                                        <div className="flex flex-wrap items-center justify-between gap-2 border-b border-border-subtle pb-2">
                                                                            <div className="flex items-center gap-2">
                                                                                <span className="text-[13px] font-semibold tracking-tight text-navy">
                                                                                    {
                                                                                        msg.sender_name
                                                                                    }
                                                                                </span>
                                                                                <span className="rounded-md border border-border-subtle bg-surface-muted px-2 py-0.5 text-[11px] font-medium text-text-secondary">
                                                                                    {msg.sender_role_label ||
                                                                                        "Otomatis"}
                                                                                </span>
                                                                            </div>
                                                                            <span
                                                                                title={
                                                                                    msgFullWib
                                                                                }
                                                                                className="text-[11px] text-text-muted tabular-nums"
                                                                            >
                                                                                {msgClock
                                                                                    ? `${msgClock} WIB`
                                                                                    : ""}
                                                                            </span>
                                                                        </div>
                                                                        <AssistantBotMessage
                                                                            text={
                                                                                msg.message
                                                                            }
                                                                            collapseAfter={
                                                                                18
                                                                            }
                                                                            className="mt-2.5"
                                                                        />
                                                                    </div>
                                                                </div>
                                                            </Fragment>
                                                        );
                                                    }
                                                    return (
                                                        <Fragment key={msg.id}>
                                                            {dateDividerNode}
                                                            <div className="my-2 flex justify-center">
                                                            <div className="max-w-md rounded-[10px] border border-emerald-200/80 bg-emerald-50/95 px-3.5 py-2.5 text-center text-xs text-emerald-950 shadow-2xs">
                                                                <div className="flex items-center justify-center gap-1.5 text-[11px] font-semibold text-emerald-800">
                                                                    <RolePersonAvatar
                                                                        variant={
                                                                            senderVariant
                                                                        }
                                                                        avatarUrl={
                                                                            msg.sender_avatar_url
                                                                        }
                                                                        preset={
                                                                            msg.sender_avatar_preset
                                                                        }
                                                                        size="xs"
                                                                    />
                                                                    <span
                                                                        title={
                                                                            msgFullWib
                                                                        }
                                                                    >
                                                                        {
                                                                            msg.sender_name
                                                                        }{" "}
                                                                        ·{" "}
                                                                        {msgClock
                                                                            ? `${msgClock} WIB`
                                                                            : ""}
                                                                    </span>
                                                                    {msg.is_proof && (
                                                                        <span className="rounded bg-emerald-700 px-1.5 py-0.5 text-[11px] text-white">
                                                                            Bukti
                                                                        </span>
                                                                    )}
                                                                </div>
                                                                <RichMessage
                                                                    text={
                                                                        msg.message
                                                                    }
                                                                    collapseAfter={
                                                                        8
                                                                    }
                                                                    className="mt-1 text-left"
                                                                />
                                                                {msg.attachment_url && (
                                                                    <div className="mx-auto mt-2 w-full max-w-[300px]">
                                                                        <AttachmentBlock
                                                                            msg={
                                                                                msg
                                                                            }
                                                                            mine={
                                                                                false
                                                                            }
                                                                            onZoom={(
                                                                                url,
                                                                                name,
                                                                            ) =>
                                                                                setLightbox(
                                                                                    {
                                                                                        url,
                                                                                        name,
                                                                                    },
                                                                                )
                                                                            }
                                                                        />
                                                                    </div>
                                                                )}
                                                            </div>
                                                        </div>
                                                        </Fragment>
                                                    );
                                                }

                                                return (
                                                    <Fragment key={msg.id}>
                                                        {dateDividerNode}
                                                        <div
                                                        id={`msg-${msg.id}`}
                                                        onClick={() => {
                                                            if (
                                                                selectMsgsMode &&
                                                                canDeleteMsg
                                                            ) {
                                                                toggleMsgSelection(
                                                                    msg.id,
                                                                );
                                                            }
                                                        }}
                                                        className={`group flex min-w-0 max-w-full scroll-mt-24 items-start gap-2.5 rounded-[10px] px-1.5 transition-colors sm:gap-3 ${rowGapClass} ${
                                                            msg.is_mine
                                                                ? "justify-end"
                                                                : "justify-start"
                                                        } ${
                                                            selectMsgsMode &&
                                                            canDeleteMsg
                                                                ? "cursor-pointer"
                                                                : ""
                                                        } ${
                                                            msgPicked
                                                                ? "bg-rose-100/70 p-1"
                                                                : flashMsgId ===
                                                                    msg.id
                                                                  ? "bg-violet-200/50"
                                                                  : ""
                                                        }`}
                                                    >
                                                        {selectMsgsMode &&
                                                            canDeleteMsg && (
                                                                <span
                                                                    aria-hidden
                                                                    className={`mt-1.5 flex h-5 w-5 shrink-0 items-center justify-center rounded border ${
                                                                        msgPicked
                                                                            ? "border-rose-600 bg-rose-600 text-white"
                                                                            : "border-border-subtle bg-surface"
                                                                    }`}
                                                                >
                                                                    {msgPicked && (
                                                                        <Check className="h-3.5 w-3.5" />
                                                                    )}
                                                                </span>
                                                            )}
                                                        {!msg.is_mine &&
                                                            (isFirstInGroup ? (
                                                                <RolePersonAvatar
                                                                    variant={
                                                                        senderVariant
                                                                    }
                                                                    avatarUrl={
                                                                        msg.sender_avatar_url ??
                                                                        (isDirectRoom
                                                                            ? activeTask.peer_avatar_url
                                                                            : null)
                                                                    }
                                                                    preset={
                                                                        msg.sender_avatar_preset ??
                                                                        (isDirectRoom
                                                                            ? activeTask.peer_avatar_preset
                                                                            : null)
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
                                                        {msg.is_mine && (
                                                            <MessageActionMenu
                                                                msg={msg}
                                                                isOpen={
                                                                    actionsMsgId ===
                                                                    msg.id
                                                                }
                                                                onToggleOpen={() => {
                                                                    setConfirmDeleteMsgId(
                                                                        null,
                                                                    );
                                                                    setActionsMsgId(
                                                                        actionsMsgId ===
                                                                            msg.id
                                                                            ? null
                                                                            : msg.id,
                                                                    );
                                                                }}
                                                                onClose={() => {
                                                                    setActionsMsgId(
                                                                        null,
                                                                    );
                                                                    setConfirmDeleteMsgId(
                                                                        null,
                                                                    );
                                                                }}
                                                                openUpward={
                                                                    idx >=
                                                                    activeMessages.length -
                                                                        2
                                                                }
                                                                showReply={
                                                                    msg.id > 0
                                                                }
                                                                showPromote={
                                                                    msg.id >
                                                                        0 &&
                                                                    !msg.routed_task_id
                                                                }
                                                                showReplyPrivate={
                                                                    canReplyPrivate &&
                                                                    activeTask.room_kind !==
                                                                        "direct"
                                                                }
                                                                showForward={
                                                                    msg.id > 0
                                                                }
                                                                showToggleNote={
                                                                    msg.id >
                                                                        0 &&
                                                                    (isOwner ||
                                                                        msg.is_mine)
                                                                }
                                                                showToggleDecision={
                                                                    Boolean(
                                                                        activeTask.can_act,
                                                                    )
                                                                }
                                                                showDelete={
                                                                    canDeleteMsg
                                                                }
                                                                confirmDelete={
                                                                    confirmDeleteMsgId ===
                                                                    msg.id
                                                                }
                                                                onReply={() =>
                                                                    startReplyMessage(
                                                                        msg,
                                                                    )
                                                                }
                                                                onPromote={() =>
                                                                    setPromoteMsgId(
                                                                        promoteMsgId ===
                                                                            msg.id
                                                                            ? null
                                                                            : msg.id,
                                                                    )
                                                                }
                                                                onReplyPrivate={() =>
                                                                    replyPrivately(
                                                                        activeTask.id,
                                                                        msg.id,
                                                                    )
                                                                }
                                                                onForward={() =>
                                                                    setForwarding(
                                                                        msg,
                                                                    )
                                                                }
                                                                onToggleNote={() =>
                                                                    router.patch(
                                                                        `/tasks/${activeTask.id}/messages/${msg.id}/note`,
                                                                        {},
                                                                        {
                                                                            preserveScroll: true,
                                                                            preserveState: true,
                                                                        },
                                                                    )
                                                                }
                                                                onToggleDecision={() =>
                                                                    toggleDecision(
                                                                        activeTask.id,
                                                                        msg.id,
                                                                    )
                                                                }
                                                                onRequestDelete={() =>
                                                                    setConfirmDeleteMsgId(
                                                                        msg.id,
                                                                    )
                                                                }
                                                                onConfirmDelete={() =>
                                                                    deleteSingleMessage(
                                                                        activeTask.id,
                                                                        msg.id,
                                                                    )
                                                                }
                                                                onCancelDelete={() =>
                                                                    setConfirmDeleteMsgId(
                                                                        null,
                                                                    )
                                                                }
                                                            />
                                                        )}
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
                                                                    mine={
                                                                        msg.is_mine
                                                                    }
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
                                                                        Diteruskan
                                                                        ·{" "}
                                                                        {formatForwardedLabel(
                                                                            msg.forwarded_from,
                                                                        )}
                                                                    </span>
                                                                </p>
                                                            )}
                                                            {msg.reply_to && (
                                                                <button
                                                                    type="button"
                                                                    onClick={(
                                                                        e,
                                                                    ) => {
                                                                        e.stopPropagation();
                                                                        jumpToMessage(
                                                                            msg
                                                                                .reply_to!
                                                                                .id,
                                                                        );
                                                                    }}
                                                                    className={`mb-1.5 block w-full rounded-[8px] border-l-[3px] px-2.5 py-1 text-left text-[11.5px] transition-colors ${
                                                                        msg.is_mine
                                                                            ? "border-navy bg-navy/[0.06] text-text-primary hover:bg-navy/[0.1]"
                                                                            : "border-teal-600 bg-surface-muted/90 text-text-primary hover:bg-surface-muted"
                                                                    }`}
                                                                >
                                                                    <span className="block truncate font-semibold text-navy">
                                                                        {
                                                                            msg
                                                                                .reply_to
                                                                                .sender_name
                                                                        }
                                                                    </span>
                                                                    <span className="line-clamp-2 text-text-secondary">
                                                                        {
                                                                            msg
                                                                                .reply_to
                                                                                .excerpt
                                                                        }
                                                                    </span>
                                                                </button>
                                                            )}
                                                            {showSenderHeader && (
                                                                <div
                                                                    className={`mb-1 flex flex-wrap items-center gap-1.5 ${
                                                                        hasMediaFrame ||
                                                                        hasFileMedia
                                                                            ? "px-1.5 pt-0.5"
                                                                            : ""
                                                                    }`}
                                                                >
                                                                    {!msg.is_mine &&
                                                                        !isDirectRoom &&
                                                                        isFirstInGroup && (
                                                                            <span
                                                                                className={`text-[12px] leading-snug font-semibold ${senderNameTone(msg.sender_role)}`}
                                                                            >
                                                                                {
                                                                                    msg.sender_name
                                                                                }{" "}
                                                                                <span className="text-[10.5px] font-normal text-text-muted">
                                                                                    ·{" "}
                                                                                    {
                                                                                        msg.sender_role_label
                                                                                    }
                                                                                </span>
                                                                            </span>
                                                                        )}
                                                                    {msg.is_daily_note && (
                                                                        <span className="inline-flex items-center gap-0.5 rounded-full bg-amber-100/95 px-2 py-0.5 text-[10.5px] font-semibold text-amber-900">
                                                                            <StickyNote className="h-2.5 w-2.5" />
                                                                            Note
                                                                        </span>
                                                                    )}
                                                                    {msg.is_decision && (
                                                                        <span
                                                                            title={
                                                                                msg.decision_marked_by
                                                                                    ? `Ditandai oleh ${msg.decision_marked_by}`
                                                                                    : undefined
                                                                            }
                                                                            className="inline-flex items-center gap-0.5 rounded-full bg-indigo-100 px-2 py-0.5 text-[10.5px] font-semibold text-navy"
                                                                        >
                                                                            <Flag className="h-2.5 w-2.5" />
                                                                            Keputusan
                                                                        </span>
                                                                    )}
                                                                    {msg.is_proof && (
                                                                        <span className="rounded-full bg-emerald-100 px-2 py-0.5 text-[10.5px] font-semibold text-emerald-800">
                                                                            Bukti
                                                                            Kerja
                                                                        </span>
                                                                    )}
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
                                                                        msg={
                                                                            msg
                                                                        }
                                                                        mine={
                                                                            msg.is_mine
                                                                        }
                                                                        onZoom={(
                                                                            url,
                                                                            name,
                                                                        ) =>
                                                                            setLightbox(
                                                                                {
                                                                                    url,
                                                                                    name,
                                                                                },
                                                                            )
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
                                                                        title={
                                                                            msgFullWib
                                                                        }
                                                                        className="ml-auto inline-flex shrink-0 translate-y-[1px] items-center gap-0.5 text-[10.5px] leading-none text-text-muted tabular-nums"
                                                                    >
                                                                        <span>
                                                                            {
                                                                                msgClock
                                                                            }
                                                                        </span>
                                                                        {msg.is_mine &&
                                                                            (msg.id >
                                                                            0 ? (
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

                                                                    {msg.routed_task_id ? (
                                                                        <button
                                                                            type="button"
                                                                            onClick={(
                                                                                e,
                                                                            ) => {
                                                                                e.stopPropagation();
                                                                                selectTask(
                                                                                    msg.routed_task_id!,
                                                                                );
                                                                            }}
                                                                            className={`mt-1.5 inline-flex items-center gap-1 rounded-md border px-2 py-0.5 text-[11px] font-medium transition ${
                                                                                msg.is_mine
                                                                                    ? "border-navy/15 bg-white/80 text-navy hover:bg-white"
                                                                                    : "border-navy/15 bg-surface-muted/90 text-navy hover:bg-indigo-50"
                                                                            }`}
                                                                        >
                                                                            <span>
                                                                                Masuk
                                                                                NOT
                                                                                {msg.routed_category_label
                                                                                    ? ` · ${msg.routed_category_label}`
                                                                                    : ""}{" "}
                                                                                →
                                                                                Buka
                                                                                NOT
                                                                            </span>
                                                                        </button>
                                                                    ) : null}

                                                                    <div className="mt-1 flex items-center justify-end gap-0.5 text-[10.5px] leading-none text-text-muted tabular-nums">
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
                                                                                <CheckCheck className="h-3.5 w-3.5 text-[#2563EB]" />
                                                                            ) : (
                                                                                <Check className="h-3.5 w-3.5 text-text-muted/80" />
                                                                            ))}
                                                                    </div>
                                                                </div>
                                                            )}
                                                            {promoteMsgId ===
                                                                msg.id && (
                                                                <div
                                                                    onClick={(
                                                                        e,
                                                                    ) =>
                                                                        e.stopPropagation()
                                                                    }
                                                                    className="mt-2 space-y-1.5 rounded-xl border border-amber-200 bg-amber-50 p-2 text-[11px] text-slate-900"
                                                                >
                                                                    <p className="font-bold text-amber-950">
                                                                        Jadikan NOT (masuk ke chat yang sudah ada):
                                                                    </p>
                                                                    <div className="flex flex-wrap gap-1">
                                                                        <button
                                                                            type="button"
                                                                            onClick={() =>
                                                                                setPromoteRecipientIds(
                                                                                    [],
                                                                                )
                                                                            }
                                                                            className={`rounded-md border px-2 py-0.5 text-[10.5px] font-semibold ${
                                                                                promoteRecipientIds.length ===
                                                                                0
                                                                                    ? "border-navy bg-navy text-white"
                                                                                    : "border-amber-200 bg-white text-slate-700"
                                                                            }`}
                                                                        >
                                                                            Semua Tim (Ruang ini)
                                                                        </button>
                                                                        {employees
                                                                            .filter(
                                                                                (
                                                                                    emp,
                                                                                ) =>
                                                                                    emp.id !==
                                                                                    auth
                                                                                        ?.user
                                                                                        ?.id,
                                                                            )
                                                                            .map(
                                                                                (
                                                                                    emp,
                                                                                ) => {
                                                                                    const on =
                                                                                        promoteRecipientIds.includes(
                                                                                            emp.id,
                                                                                        );
                                                                                    return (
                                                                                        <button
                                                                                            key={
                                                                                                emp.id
                                                                                            }
                                                                                            type="button"
                                                                                            onClick={() =>
                                                                                                setPromoteRecipientIds(
                                                                                                    (
                                                                                                        prev,
                                                                                                    ) =>
                                                                                                        prev.includes(
                                                                                                            emp.id,
                                                                                                        )
                                                                                                            ? prev.filter(
                                                                                                                  (
                                                                                                                      id,
                                                                                                                  ) =>
                                                                                                                      id !==
                                                                                                                      emp.id,
                                                                                                              )
                                                                                                            : [
                                                                                                                  ...prev,
                                                                                                                  emp.id,
                                                                                                              ],
                                                                                                )
                                                                                            }
                                                                                            className={`rounded-md border px-2 py-0.5 text-[10.5px] font-semibold ${
                                                                                                on
                                                                                                    ? "border-navy bg-navy text-white"
                                                                                                    : "border-amber-200 bg-white text-slate-700 hover:border-navy/50"
                                                                                            }`}
                                                                                        >
                                                                                            {
                                                                                                emp.name
                                                                                            }
                                                                                        </button>
                                                                                    );
                                                                                },
                                                                            )}
                                                                    </div>
                                                                    <div className="flex flex-wrap gap-1.5">
                                                                        <select
                                                                            value={
                                                                                promoteCategory
                                                                            }
                                                                            onChange={(
                                                                                e,
                                                                            ) =>
                                                                                setPromoteCategory(
                                                                                    e
                                                                                        .target
                                                                                        .value,
                                                                                )
                                                                            }
                                                                            className="rounded-lg border border-amber-300 bg-white px-2 py-1 text-[11px] font-semibold"
                                                                        >
                                                                            {categories.map(
                                                                                (
                                                                                    cat,
                                                                                ) => (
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
                                                                            onChange={(
                                                                                e,
                                                                            ) =>
                                                                                setPromotePriority(
                                                                                    e
                                                                                        .target
                                                                                        .value as
                                                                                        | "normal"
                                                                                        | "high"
                                                                                        | "urgent",
                                                                                )
                                                                            }
                                                                            className="rounded-lg border border-amber-300 bg-white px-2 py-1 text-[11px] font-semibold"
                                                                        >
                                                                            <option value="urgent">
                                                                                Urgen
                                                                                /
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
                                                                            disabled={mutatingBusy}
                                                                            onClick={() => {
                                                                                if (mutatingBusy) return;
                                                                                setMutatingBusy(true);
                                                                                router.post(
                                                                                    `/tasks/${activeTask.id}/messages/${msg.id}/promote`,
                                                                                    {
                                                                                        scope: promoteScope,
                                                                                        category:
                                                                                            promoteCategory,
                                                                                        priority:
                                                                                            promotePriority,
                                                                                        recipient_ids:
                                                                                            promoteRecipientIds,
                                                                                    },
                                                                                    {
                                                                                        preserveScroll: true,
                                                                                        onSuccess:
                                                                                            () => {
                                                                                                setPromoteMsgId(
                                                                                                    null,
                                                                                                );
                                                                                                setPromoteRecipientIds(
                                                                                                    [],
                                                                                                );
                                                                                            },
                                                                                        onFinish: () =>
                                                                                            setMutatingBusy(
                                                                                                false,
                                                                                            ),
                                                                                    },
                                                                                );
                                                                            }}
                                                                            className="rounded-lg bg-navy px-2.5 py-1 font-semibold text-white disabled:opacity-50"
                                                                        >
                                                                            {promoteRecipientIds.length >
                                                                            0
                                                                                ? `Kirim Japri (${promoteRecipientIds.length})`
                                                                                : "Simpan NOT"}
                                                                        </button>
                                                                    </div>
                                                                </div>
                                                            )}
                                                        </div>
                                                        {!msg.is_mine && (
                                                            <MessageActionMenu
                                                                msg={msg}
                                                                isOpen={
                                                                    actionsMsgId ===
                                                                    msg.id
                                                                }
                                                                onToggleOpen={() => {
                                                                    setConfirmDeleteMsgId(
                                                                        null,
                                                                    );
                                                                    setActionsMsgId(
                                                                        actionsMsgId ===
                                                                            msg.id
                                                                            ? null
                                                                            : msg.id,
                                                                    );
                                                                }}
                                                                onClose={() => {
                                                                    setActionsMsgId(
                                                                        null,
                                                                    );
                                                                    setConfirmDeleteMsgId(
                                                                        null,
                                                                    );
                                                                }}
                                                                openUpward={
                                                                    idx >=
                                                                    activeMessages.length -
                                                                        2
                                                                }
                                                                showReply={
                                                                    msg.id > 0
                                                                }
                                                                showPromote={
                                                                    msg.id >
                                                                        0 &&
                                                                    !msg.routed_task_id
                                                                }
                                                                showReplyPrivate={
                                                                    canReplyPrivate &&
                                                                    activeTask.room_kind !==
                                                                        "direct"
                                                                }
                                                                showForward={
                                                                    msg.id > 0
                                                                }
                                                                showToggleNote={
                                                                    msg.id >
                                                                        0 &&
                                                                    (isOwner ||
                                                                        msg.is_mine)
                                                                }
                                                                showToggleDecision={
                                                                    Boolean(
                                                                        activeTask.can_act,
                                                                    )
                                                                }
                                                                showDelete={
                                                                    canDeleteMsg
                                                                }
                                                                confirmDelete={
                                                                    confirmDeleteMsgId ===
                                                                    msg.id
                                                                }
                                                                onReply={() =>
                                                                    startReplyMessage(
                                                                        msg,
                                                                    )
                                                                }
                                                                onPromote={() =>
                                                                    setPromoteMsgId(
                                                                        promoteMsgId ===
                                                                            msg.id
                                                                            ? null
                                                                            : msg.id,
                                                                    )
                                                                }
                                                                onReplyPrivate={() =>
                                                                    replyPrivately(
                                                                        activeTask.id,
                                                                        msg.id,
                                                                    )
                                                                }
                                                                onForward={() =>
                                                                    setForwarding(
                                                                        msg,
                                                                    )
                                                                }
                                                                onToggleNote={() =>
                                                                    router.patch(
                                                                        `/tasks/${activeTask.id}/messages/${msg.id}/note`,
                                                                        {},
                                                                        {
                                                                            preserveScroll: true,
                                                                            preserveState: true,
                                                                        },
                                                                    )
                                                                }
                                                                onToggleDecision={() =>
                                                                    toggleDecision(
                                                                        activeTask.id,
                                                                        msg.id,
                                                                    )
                                                                }
                                                                onRequestDelete={() =>
                                                                    setConfirmDeleteMsgId(
                                                                        msg.id,
                                                                    )
                                                                }
                                                                onConfirmDelete={() =>
                                                                    deleteSingleMessage(
                                                                        activeTask.id,
                                                                        msg.id,
                                                                    )
                                                                }
                                                                onCancelDelete={() =>
                                                                    setConfirmDeleteMsgId(
                                                                        null,
                                                                    )
                                                                }
                                                            />
                                                        )}
                                                        {msg.is_mine &&
                                                            (isFirstInGroup ? (
                                                                <RolePersonAvatar
                                                                    variant={
                                                                        senderVariant
                                                                    }
                                                                    avatarUrl={
                                                                        msg.sender_avatar_url ??
                                                                        auth
                                                                            ?.user
                                                                            ?.avatar_url
                                                                    }
                                                                    preset={
                                                                        msg.sender_avatar_preset ??
                                                                        auth
                                                                            ?.user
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

                                    {/* Toolbar pilih & hapus banyak pesan (hapus gabungnya) */}
                                    {selectMsgsMode && (
                                        <div className="flex flex-wrap items-center justify-between gap-2 border-t border-rose-200 bg-rose-50/90 px-3.5 py-2 text-xs">
                                            <span className="font-semibold text-rose-900">
                                                {selectedMsgIds.length} pesan
                                                chat dipilih
                                            </span>
                                            <div className="flex flex-wrap items-center gap-1.5">
                                                <button
                                                    type="button"
                                                    onClick={() =>
                                                        setSelectedMsgIds(
                                                            activeTask.messages
                                                                .filter(
                                                                    (m) =>
                                                                        m.can_delete ??
                                                                        (!activeTask.is_system_room
                                                                            ? isOwner ||
                                                                              m.is_mine
                                                                            : m.is_mine),
                                                                )
                                                                .map(
                                                                    (m) => m.id,
                                                                ),
                                                        )
                                                    }
                                                    className="rounded-lg border border-border-subtle bg-surface px-2.5 py-1 text-[11px] font-semibold text-text-primary hover:bg-surface-muted"
                                                >
                                                    Pilih semua
                                                </button>
                                                {!confirmBulkMsgs ? (
                                                    <button
                                                        type="button"
                                                        disabled={
                                                            selectedMsgIds.length ===
                                                            0
                                                        }
                                                        onClick={() =>
                                                            setConfirmBulkMsgs(
                                                                true,
                                                            )
                                                        }
                                                        className="inline-flex items-center gap-1 rounded-lg bg-rose-600 px-2.5 py-1 text-[11px] font-semibold text-white hover:bg-rose-700 disabled:opacity-40"
                                                    >
                                                        <Trash2 className="h-3 w-3" />
                                                        Hapus Terpilih
                                                    </button>
                                                ) : (
                                                    <>
                                                        <button
                                                            type="button"
                                                            onClick={() =>
                                                                deleteSelectedMessages(
                                                                    activeTask.id,
                                                                )
                                                            }
                                                            className="inline-flex items-center gap-1 rounded-lg bg-rose-700 px-2.5 py-1 text-[11px] font-semibold text-white hover:bg-rose-800"
                                                        >
                                                            Ya, Hapus (
                                                            {
                                                                selectedMsgIds.length
                                                            }
                                                            )
                                                        </button>
                                                        <button
                                                            type="button"
                                                            onClick={() =>
                                                                setConfirmBulkMsgs(
                                                                    false,
                                                                )
                                                            }
                                                            className="rounded-lg border border-border-subtle bg-surface px-2 py-1 text-[11px] font-semibold text-text-muted"
                                                        >
                                                            Batal
                                                        </button>
                                                    </>
                                                )}
                                                <button
                                                    type="button"
                                                    onClick={() => {
                                                        setSelectMsgsMode(
                                                            false,
                                                        );
                                                        setSelectedMsgIds([]);
                                                        setConfirmBulkMsgs(
                                                            false,
                                                        );
                                                    }}
                                                    className="rounded-lg px-2 py-1 text-[11px] font-semibold text-text-muted hover:text-text-primary"
                                                >
                                                    Tutup
                                                </button>
                                            </div>
                                        </div>
                                    )}

                                    {/* Bar kutipan pesan yang sedang dibalas */}
                                    {currentReply && (
                                        <div className="flex items-center justify-between gap-2 border-t border-indigo-200 bg-indigo-50/75 px-3.5 py-2 text-xs">
                                            <div className="min-w-0 border-l-2 border-navy pl-2.5">
                                                <p className="flex items-center gap-1 font-semibold text-navy">
                                                    <Reply className="h-3 w-3 shrink-0" />
                                                    Membalas{" "}
                                                    {currentReply.sender_name}
                                                </p>
                                                <p className="truncate text-[11px] text-text-muted">
                                                    {currentReply.message ||
                                                        currentReply.attachment_name ||
                                                        "Lampiran"}
                                                </p>
                                            </div>
                                            <button
                                                type="button"
                                                onClick={() =>
                                                    setReplyingTo((prev) => ({
                                                        ...prev,
                                                        [activeTask.id]: null,
                                                    }))
                                                }
                                                aria-label="Batalkan balasan"
                                                className="shrink-0 rounded-lg p-1 text-text-muted hover:bg-surface hover:text-text-primary"
                                            >
                                                <X className="h-3.5 w-3.5" />
                                            </button>
                                        </div>
                                    )}

                                    {/* Pratinjau File Terpilih + Pesan Error */}
                                    {(fileNotice ||
                                        errors.attachment ||
                                        errors.message) && (
                                        <div className="border-t border-rose-200 bg-rose-50 px-3.5 py-2 text-[11px] font-semibold text-rose-700">
                                            {fileNotice ||
                                                errors.attachment ||
                                                errors.message}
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
                                                    <span className="shrink-0 font-semibold text-text-muted tabular-nums">
                                                        {uploadPct}%
                                                    </span>
                                                </div>
                                                <div
                                                    role="progressbar"
                                                    aria-label="Progres kirim file"
                                                    aria-valuenow={uploadPct}
                                                    aria-valuemin={0}
                                                    aria-valuemax={100}
                                                    className="mt-1.5 h-1.5 overflow-hidden rounded-full bg-surface-muted"
                                                >
                                                    <div
                                                        className="h-full rounded-full bg-navy transition-[width]"
                                                        style={{
                                                            width: `${uploadPct}%`,
                                                        }}
                                                    />
                                                </div>
                                            </div>
                                            <button
                                                type="button"
                                                onClick={cancelUpload}
                                                className="inline-flex h-8 shrink-0 items-center gap-1 rounded-lg border border-rose-200 bg-rose-50 px-3 text-xs font-semibold text-rose-700 hover:bg-rose-100"
                                            >
                                                <X className="h-3.5 w-3.5" />
                                                Batal kirim
                                            </button>
                                        </div>
                                    )}

                                    {currentFiles.length > 0 && (
                                        <div className="border-t border-border-subtle bg-surface-muted/70 px-3.5 py-2">
                                            <div className="mb-1.5 flex flex-wrap items-center justify-between gap-2">
                                                <span className="text-[11px] font-semibold text-text-muted">
                                                    {currentFiles.length} file
                                                    siap dikirim
                                                    {currentFiles.length > 1
                                                        ? ", dikirim satu per satu"
                                                        : ""}
                                                </span>
                                                <div className="flex flex-wrap items-center gap-1.5">
                                                    {!activeTask.is_system_room && (
                                                        <label className="flex cursor-pointer items-center gap-1 rounded-lg border border-border-subtle bg-surface px-2 py-1 text-[11px] font-semibold text-text-primary">
                                                            <input
                                                                type="checkbox"
                                                                checked={
                                                                    isProofChecked
                                                                }
                                                                onChange={(e) =>
                                                                    setMarkAsProof(
                                                                        (
                                                                            prev,
                                                                        ) => ({
                                                                            ...prev,
                                                                            [activeTask.id]:
                                                                                e
                                                                                    .target
                                                                                    .checked,
                                                                        }),
                                                                    )
                                                                }
                                                                className="accent-teal-700"
                                                            />
                                                            Bukti
                                                        </label>
                                                    )}
                                                    {!activeTask.is_system_room &&
                                                        !isOwner &&
                                                        activeTask.can_act &&
                                                        activeTask.status !==
                                                            "completed" && (
                                                            <button
                                                                type="button"
                                                                disabled={
                                                                    sending
                                                                }
                                                                onClick={() =>
                                                                    changeStatus(
                                                                        "submitted",
                                                                        true,
                                                                    )
                                                                }
                                                                className="inline-flex items-center gap-1 rounded-lg bg-emerald-600 px-2.5 py-1 text-[11px] font-semibold text-white hover:bg-emerald-700"
                                                            >
                                                                <CheckCircle2 className="h-3 w-3" />
                                                                Kirim Selesai
                                                            </button>
                                                        )}
                                                    {!sending && (
                                                        <button
                                                            type="button"
                                                            onClick={() =>
                                                                clearComposerAttachment()
                                                            }
                                                            className="rounded-lg px-2 py-1 text-[11px] font-semibold text-text-muted hover:bg-surface hover:text-rose-600"
                                                        >
                                                            Hapus semua
                                                        </button>
                                                    )}
                                                </div>
                                            </div>
                                            <ul className="no-scrollbar flex gap-2 overflow-x-auto pb-0.5">
                                                {currentFiles.map((f, i) => (
                                                    <li
                                                        key={`${f.name}-${f.size}-${i}`}
                                                        className="relative flex w-44 shrink-0 items-center gap-2 rounded-xl border border-border-subtle bg-surface p-1.5 pr-7"
                                                    >
                                                        {filePreviewUrls[i] ? (
                                                            <img
                                                                src={
                                                                    filePreviewUrls[
                                                                        i
                                                                    ] ?? ""
                                                                }
                                                                alt={f.name}
                                                                className="h-9 w-9 shrink-0 rounded-lg object-cover"
                                                            />
                                                        ) : (
                                                            <span className="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg border border-border-subtle bg-surface-muted text-text-secondary">
                                                                {isVideoFile(
                                                                    f,
                                                                ) ? (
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
                                                                {formatBytes(
                                                                    f.size,
                                                                )}
                                                            </span>
                                                        </span>
                                                        {!sending && (
                                                            <button
                                                                type="button"
                                                                onClick={() =>
                                                                    removeDraftFile(
                                                                        i,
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
                                            <p className="mb-1.5 text-[11px] font-semibold text-text-muted">
                                                Pratinjau video, akan tampil di
                                                chat dan bisa langsung ditonton
                                            </p>
                                            <div className="no-scrollbar flex gap-2 overflow-x-auto">
                                                {draftVideos.map((v) => (
                                                    <VideoCard
                                                        key={v.url}
                                                        video={v}
                                                        compact
                                                    />
                                                ))}
                                            </div>
                                        </div>
                                    )}
                                    {draftVideos.length === 0 &&
                                        draftHasShortTikTok && (
                                            <div className="border-t border-border-subtle bg-surface-muted/60 px-3.5 py-2 text-[11px] text-text-muted">
                                                Link pendek TikTok terdeteksi.
                                                Videonya disiapkan otomatis
                                                setelah pesan dikirim.
                                            </div>
                                        )}

                                    {/* Opsi routing ke NOT: muncul rapi hanya saat tombol NOT diaktifkan */}
                                    {activeTask.is_system_room &&
                                        permScope !== "none" && (
                                            <div className="space-y-1.5 border-t border-indigo-200/70 bg-indigo-50/40 px-3 py-2 text-[11px]">
                                                <div className="flex flex-wrap items-center gap-1.5">
                                                    <span className="font-semibold text-navy">
                                                        NOT:
                                                    </span>
                                                    <select
                                                        value={permCategory}
                                                        onChange={(e) =>
                                                            setPermCategory(
                                                                e.target.value,
                                                            )
                                                        }
                                                        aria-label="Masuk ke bagian"
                                                        className="h-6 rounded-lg border border-navy/30 bg-surface px-2 text-[11px] font-semibold text-text-primary outline-none"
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
                                                                    {cat.label}
                                                                </option>
                                                            ),
                                                        )}
                                                    </select>
                                                    <button
                                                        type="button"
                                                        onClick={() =>
                                                            setPermPriority(
                                                                (p) =>
                                                                    p ===
                                                                    "urgent"
                                                                        ? "normal"
                                                                        : "urgent",
                                                            )
                                                        }
                                                        className={`h-6 rounded-lg border px-2 font-semibold transition ${
                                                            permPriority ===
                                                            "urgent"
                                                                ? "border-rose-600 bg-rose-600 text-white"
                                                                : "border-border-subtle bg-surface text-text-muted hover:text-rose-700"
                                                        }`}
                                                    >
                                                        {permPriority ===
                                                        "urgent"
                                                            ? "Urgen"
                                                            : "Normal"}
                                                    </button>
                                                    <button
                                                        type="button"
                                                        onClick={() => {
                                                            setPermScope(
                                                                "none",
                                                            );
                                                            setPermRecipientIds(
                                                                [],
                                                            );
                                                            setMarkAsDailyNote(
                                                                (prev) => ({
                                                                    ...prev,
                                                                    [activeTask.id]:
                                                                        false,
                                                                }),
                                                            );
                                                        }}
                                                        className="ml-auto inline-flex h-6 items-center gap-1 rounded-lg px-2 font-semibold text-text-muted hover:bg-surface hover:text-text-primary"
                                                    >
                                                        <X className="h-3 w-3" />
                                                        Batal
                                                    </button>
                                                </div>
                                                <div className="flex flex-wrap items-center gap-1">
                                                    <span className="text-[10.5px] font-medium text-text-muted">
                                                        Tujuan:
                                                    </span>
                                                    <button
                                                        type="button"
                                                        onClick={() =>
                                                            setPermRecipientIds(
                                                                [],
                                                            )
                                                        }
                                                        className={`rounded-md border px-2 py-0.5 text-[10.5px] font-semibold transition ${
                                                            permRecipientIds.length ===
                                                            0
                                                                ? "border-navy bg-navy text-white"
                                                                : "border-border-subtle bg-surface text-text-muted hover:text-text-primary"
                                                        }`}
                                                    >
                                                        Semua Tim (Grup ini)
                                                    </button>
                                                    {employees
                                                        .filter(
                                                            (emp) =>
                                                                emp.id !==
                                                                auth?.user?.id,
                                                        )
                                                        .map((emp) => {
                                                            const picked =
                                                                permRecipientIds.includes(
                                                                    emp.id,
                                                                );
                                                            return (
                                                                <button
                                                                    key={emp.id}
                                                                    type="button"
                                                                    onClick={() =>
                                                                        setPermRecipientIds(
                                                                            (
                                                                                prev,
                                                                            ) =>
                                                                                prev.includes(
                                                                                    emp.id,
                                                                                )
                                                                                    ? prev.filter(
                                                                                          (
                                                                                              id,
                                                                                          ) =>
                                                                                              id !==
                                                                                              emp.id,
                                                                                      )
                                                                                    : [
                                                                                          ...prev,
                                                                                          emp.id,
                                                                                      ],
                                                                        )
                                                                    }
                                                                    className={`rounded-md border px-2 py-0.5 text-[10.5px] font-semibold transition ${
                                                                        picked
                                                                            ? "border-navy bg-navy text-white"
                                                                            : "border-border-subtle bg-surface text-text-muted hover:border-navy/40 hover:text-text-primary"
                                                                    }`}
                                                                >
                                                                    {emp.name}
                                                                </button>
                                                            );
                                                        })}
                                                </div>
                                            </div>
                                        )}

                                    {isReadOnlyBotRoom ? (
                                        <div className="pb-safe flex shrink-0 items-center justify-center gap-2 border-t border-border-subtle bg-[#F0F2F5] px-3.5 pt-2.5 text-center text-[12px] text-text-muted sm:px-4 sm:py-2.5">
                                            <Bell className="h-3.5 w-3.5 shrink-0 text-navy" />
                                            <span>
                                                Saluran Notifikasi Otomatis ·
                                                Hanya {activeTask.title} yang
                                                mengirim pembaruan di ruang ini.
                                            </span>
                                        </div>
                                    ) : (
                                    <form
                                        onSubmit={sendChatMessage}
                                        className="pb-safe flex shrink-0 flex-row items-end gap-1.5 border-t border-border-subtle bg-[#F0F2F5] px-2.5 py-2 sm:gap-2 sm:px-4 sm:py-2.5"
                                    >
                                        <input
                                            ref={fileInputRef}
                                            type="file"
                                            multiple
                                            className="hidden"
                                            onChange={(e) =>
                                                handlePickedFiles(
                                                    Array.from(
                                                        e.target.files ?? [],
                                                    ),
                                                )
                                            }
                                        />

                                        <div className="flex shrink-0 items-center gap-0.5 sm:gap-1">
                                            <button
                                                type="button"
                                                onClick={() =>
                                                    setCameraOpen(true)
                                                }
                                                title="Buka Kamera Live"
                                                aria-label="Kamera Live"
                                                className="inline-flex h-9 w-9 shrink-0 items-center justify-center rounded-full text-text-secondary transition-colors duration-150 hover:bg-white hover:text-navy sm:w-auto sm:gap-1.5 sm:px-2.5 sm:text-[12.5px] sm:font-medium"
                                            >
                                                <Camera className="h-[18px] w-[18px] sm:h-4 sm:w-4" />
                                                <span className="hidden sm:inline">
                                                    Kamera
                                                </span>
                                            </button>

                                            <button
                                                type="button"
                                                onClick={() =>
                                                    fileInputRef.current?.click()
                                                }
                                                title="Lampirkan foto, video, PDF, Excel, atau dokumen lainnya (maks. 20 file)"
                                                aria-label="Lampirkan File"
                                                className="inline-flex h-9 w-9 shrink-0 items-center justify-center rounded-full text-text-secondary transition-colors duration-150 hover:bg-white hover:text-navy sm:w-auto sm:gap-1.5 sm:px-2.5 sm:text-[12.5px] sm:font-medium"
                                            >
                                                <Paperclip className="h-[18px] w-[18px] sm:h-4 sm:w-4" />
                                                <span className="hidden sm:inline">
                                                    File
                                                </span>
                                            </button>

                                            <button
                                                type="button"
                                                onClick={() => {
                                                    const nextNote =
                                                        !isDailyNoteChecked;
                                                    setMarkAsDailyNote(
                                                        (prev) => ({
                                                            ...prev,
                                                            [activeTask.id]:
                                                                nextNote,
                                                        }),
                                                    );
                                                    if (
                                                        activeTask.is_system_room &&
                                                        nextNote &&
                                                        permScope === "none"
                                                    ) {
                                                        setPermScope("today");
                                                    } else if (
                                                        activeTask.is_system_room &&
                                                        !nextNote
                                                    ) {
                                                        setPermScope("none");
                                                    }
                                                }}
                                                title={
                                                    activeTask.is_system_room
                                                        ? "Jadikan NOT / Note penting (masuk bagian NOT)"
                                                        : "Simpan pesan ini ke tab Note"
                                                }
                                                aria-label={
                                                    activeTask.is_system_room
                                                        ? "Tandai sebagai NOT"
                                                        : "Tandai sebagai Note"
                                                }
                                                aria-pressed={
                                                    isDailyNoteChecked ||
                                                    (activeTask.is_system_room &&
                                                        permScope !== "none")
                                                }
                                                className={`inline-flex h-9 w-9 shrink-0 items-center justify-center rounded-full transition-colors duration-150 sm:w-auto sm:gap-1.5 sm:px-2.5 sm:text-[12.5px] sm:font-medium ${
                                                    isDailyNoteChecked ||
                                                    (activeTask.is_system_room &&
                                                        permScope !== "none")
                                                        ? "bg-amber-100 font-semibold text-amber-900 ring-1 ring-amber-300/80"
                                                        : "text-text-secondary hover:bg-white hover:text-navy"
                                                }`}
                                            >
                                                <StickyNote className="h-[18px] w-[18px] sm:h-4 sm:w-4" />
                                                <span className="hidden sm:inline">
                                                    {activeTask.is_system_room
                                                        ? "NOT"
                                                        : "Note"}
                                                </span>
                                            </button>
                                        </div>

                                        <div className="flex min-w-0 flex-1 items-end gap-1.5 sm:gap-2">
                                            <textarea
                                                ref={chatInputRef}
                                                rows={1}
                                                value={currentDraft}
                                                onChange={(e) =>
                                                    setCurrentDraft(
                                                        e.target.value,
                                                    )
                                                }
                                                onPaste={(e) => {
                                                    const pasted = Array.from(
                                                        e.clipboardData
                                                            ?.files ?? [],
                                                    );
                                                    if (pasted.length > 0) {
                                                        e.preventDefault();
                                                        handlePickedFiles(
                                                            pasted,
                                                        );
                                                    }
                                                }}
                                                onKeyDown={(e) => {
                                                    if (
                                                        e.key === "Enter" &&
                                                        !e.shiftKey
                                                    ) {
                                                        e.preventDefault();
                                                        sendChatMessage();
                                                    }
                                                }}
                                                placeholder={
                                                    notApp
                                                        ? activeTask.is_assistant_room
                                                            ? "Ketik /cekstok, /ringkasan, /restock, /paket..."
                                                            : "Ketik pesan..."
                                                        : activeTask.is_assistant_room
                                                          ? "Ketik perintah cepat (/cekstok, /ringkasan, /restock, /paket) atau pesan..."
                                                          : activeTask.is_system_room
                                                            ? "Ketik pesan untuk semua tim..."
                                                            : isDailyNoteChecked
                                                              ? "Tulis catatan penting, akan tersimpan di Note..."
                                                              : "Ketik pesan, tempel link video, atau seret file..."
                                                }
                                                className="max-h-28 min-h-[38px] min-w-0 flex-1 resize-none rounded-[20px] border border-border-subtle/80 bg-white px-4 py-[8px] text-base leading-[20px] text-text-primary shadow-[0_1px_1px_rgba(15,23,42,0.04)] outline-none transition-colors duration-150 placeholder:text-text-muted/80 focus:border-navy/40 focus:ring-2 focus:ring-navy/10 sm:text-[13.5px]"
                                            />

                                            <button
                                                type="submit"
                                                disabled={
                                                    !currentDraft.trim() &&
                                                    currentFiles.length === 0
                                                }
                                                aria-label="Kirim pesan"
                                                title="Kirim pesan (Enter)"
                                                className={`inline-flex h-9 w-9 shrink-0 items-center justify-center rounded-full text-white shadow-xs transition-all duration-150 disabled:cursor-not-allowed disabled:bg-slate-300 disabled:text-white/90 ${accentBg}`}
                                            >
                                                <Send className="h-4 w-4 translate-x-[0.5px]" />
                                            </button>
                                        </div>
                                    </form>
                                    )}
                                </>
                            )}
                        </section>
                    </div>
                )}

                {notApp &&
                    shownMode === "chat" &&
                    !mobileChatOpen &&
                    (isOwner || canCreateNote) && (
                        <button
                            type="button"
                            onClick={() => setShowCreateModal(true)}
                            aria-label={isOwner ? "Buat tugas" : "Buat NOT"}
                            title={isOwner ? "Buat tugas" : "Buat NOT"}
                            className={`fixed right-4 bottom-[calc(4.6rem+env(safe-area-inset-bottom))] z-30 flex h-12 w-12 items-center justify-center rounded-[10px] text-white shadow-lg transition-colors duration-150 sm:hidden ${accentBg}`}
                        >
                            <Plus className="h-5 w-5 stroke-[2.25]" />
                        </button>
                    )}

                {notApp && !(shownMode === "chat" && mobileChatOpen) && (
                    <nav
                        aria-label="Navigasi utama NOT Junso"
                        className="z-30 grid shrink-0 grid-cols-5 border-t border-border-subtle bg-surface px-1 pt-1.5 pb-[max(env(safe-area-inset-bottom),0.5rem)] sm:hidden"
                    >
                        {(
                            [
                                { v: "chat", l: "Chat", icon: MessagesSquare },
                                {
                                    v: "week",
                                    l: "Timeline",
                                    icon: CalendarDays,
                                },
                                { v: "live", l: "Live", icon: Radio },
                                {
                                    v: "content",
                                    l: "Konten",
                                    icon: Clapperboard,
                                },
                                {
                                    v: "upload",
                                    l: "Upload",
                                    icon: UploadCloud,
                                },
                            ] as const
                        ).map((item) => {
                            const Icon = item.icon;
                            const active =
                                item.v === "week"
                                    ? shownMode === "week" ||
                                      shownMode === "timeline"
                                    : shownMode === item.v;
                            return (
                                <button
                                    key={item.v}
                                    type="button"
                                    onClick={() => switchMode(item.v)}
                                    aria-current={active ? "page" : undefined}
                                    className={`relative flex flex-col items-center justify-center gap-0.5 rounded-xl py-1 transition active:scale-95 ${
                                        active ? "text-navy" : "text-text-muted"
                                    }`}
                                >
                                    <span
                                        className={`relative flex h-7 w-12 items-center justify-center rounded-full transition-colors ${
                                            active ? "bg-indigo-100/90" : ""
                                        }`}
                                    >
                                        <Icon
                                            className={`h-[19px] w-[19px] ${
                                                active
                                                    ? "stroke-[2.25]"
                                                    : "stroke-[1.9]"
                                            }`}
                                        />
                                        {item.v === "chat" &&
                                            totalUnread > 0 && (
                                                <span className="absolute -top-0.5 right-1 flex h-4 min-w-4 items-center justify-center rounded-full bg-rose-500 px-1 text-[10px] font-bold text-white tabular-nums ring-2 ring-surface">
                                                    {totalUnread > 99
                                                        ? "99+"
                                                        : totalUnread}
                                                </span>
                                            )}
                                    </span>
                                    <span
                                        className={`max-w-full truncate px-0.5 text-[10px] leading-tight ${
                                            active
                                                ? "font-bold"
                                                : "font-medium"
                                        }`}
                                    >
                                        {item.l}
                                    </span>
                                </button>
                            );
                        })}
                    </nav>
                )}
            </div>

            {/* Lightbox Zoom Foto */}
            {lightbox && (
                <PhotoZoomLightbox
                    url={lightbox.url}
                    name={lightbox.name}
                    onClose={() => setLightbox(null)}
                />
            )}

            {showRecap && (
                <Suspense fallback={null}>
                <WeeklyRecapModal
                    recaps={weeklyRecaps}
                    initialId={selectedRecapId}
                    canRegenerate={isOwner}
                    onClose={() => setShowRecap(false)}
                    onOpenTask={(taskId, messageId) => {
                        setShowRecap(false);
                        openTaskChat(taskId, messageId ?? null);
                    }}
                />
                </Suspense>
            )}

            {(isOwner || canCreateNote) && showCreateModal && (
                <CreateTaskModal
                    employees={employees}
                    groups={existingGroups}
                    currentUserId={auth?.user?.id ?? null}
                    categories={categories}
                    priorities={priorities}
                    todayDate={todayDate}
                    canPin={isOwner}
                    onCreated={(isTeam, targetGroupId, createdTaskId) => {
                        const targetId = createdTaskId ?? targetGroupId;
                        if (targetId) {
                            setActiveId(targetId);
                            setMobileChatOpen(true);
                        } else if (isTeam && globalRoom) {
                            setActiveId(globalRoom.id);
                            setMobileChatOpen(true);
                        } else {
                            selectNewestRef.current = true;
                        }
                        setShowCreateModal(false);
                    }}
                    onClose={() => setShowCreateModal(false)}
                />
            )}

            {guideOpen && <NotOnboarding onClose={closeGuide} />}

            {forwarding && activeTask && (
                <ForwardModal
                    taskId={activeTask.id}
                    messageId={forwarding.id}
                    preview={
                        forwarding.message ||
                        forwarding.attachment_name ||
                        "Lampiran"
                    }
                    targets={globalRoom ? [globalRoom, ...tasks] : tasks}
                    people={employees}
                    currentUserId={auth?.user?.id ?? null}
                    onClose={() => setForwarding(null)}
                />
            )}

            {scheduleEditOpen && activeTask && (
                <ScheduleEditModal
                    item={{
                        ...activeTask,
                        recipient_ids: activeTask.recipients?.map((r) => r.id),
                    }}
                    employees={employees}
                    currentUserId={auth?.user?.id ?? null}
                    categories={categories}
                    priorities={priorities}
                    onClose={() => setScheduleEditOpen(false)}
                />
            )}

            <LiveCameraModal
                open={cameraOpen}
                onClose={() => setCameraOpen(false)}
                title={
                    isOwner
                        ? "Kamera Lampiran Tugas"
                        : "Kamera Live Bukti Kerja"
                }
                onCapture={(file) => handlePickedFile(file)}
                onCaptureMany={(picked) => handlePickedFiles(picked)}
            />
            {confirmDialog}
        </>
    );
}

type TaskMenuItem = {
    label: string;
    hint?: string;
    icon: typeof Pin;
    danger?: boolean;
    run: () => void;
};

/** Menu titik tiga untuk aksi yang jarang dipakai, supaya kepala chat tetap rapi. */
function TaskActionsMenu({
    items,
    darkOnMobile = false,
}: {
    items: Array<TaskMenuItem | false | null | undefined>;
    darkOnMobile?: boolean;
}) {
    const [open, setOpen] = useState(false);
    const boxRef = useRef<HTMLDivElement | null>(null);
    const list = items.filter(Boolean) as TaskMenuItem[];

    useEffect(() => {
        if (!open) return;
        const close = (e: MouseEvent) => {
            if (!boxRef.current?.contains(e.target as Node)) setOpen(false);
        };
        const esc = (e: KeyboardEvent) => e.key === "Escape" && setOpen(false);
        document.addEventListener("mousedown", close);
        document.addEventListener("keydown", esc);
        return () => {
            document.removeEventListener("mousedown", close);
            document.removeEventListener("keydown", esc);
        };
    }, [open]);

    if (list.length === 0) return null;

    return (
        <div ref={boxRef} className="relative">
            <button
                type="button"
                onClick={() => setOpen((v) => !v)}
                aria-haspopup="menu"
                aria-expanded={open}
                aria-label="Aksi lain"
                title="Aksi lain"
                className={`inline-flex h-8 w-8 items-center justify-center rounded-lg border transition-colors ${
                    darkOnMobile
                        ? "border-white/20 bg-white/10 text-white hover:bg-white/20 lg:border-border-subtle lg:bg-surface lg:text-text-muted lg:hover:bg-surface-muted lg:hover:text-text-primary"
                        : "border-border-subtle bg-surface text-text-muted hover:bg-surface-muted hover:text-text-primary"
                }`}
            >
                <MoreVertical className="h-4 w-4" />
            </button>
            {open && (
                <div
                    role="menu"
                    className="absolute top-full right-0 z-30 mt-1.5 w-60 overflow-hidden rounded-xl border border-border-subtle bg-surface py-1 shadow-lg"
                >
                    {list.map((it) => {
                        const Icon = it.icon;
                        return (
                            <button
                                key={it.label}
                                type="button"
                                role="menuitem"
                                onClick={() => {
                                    setOpen(false);
                                    it.run();
                                }}
                                className={`flex w-full items-start gap-2.5 px-3 py-2 text-left text-xs hover:bg-surface-muted ${
                                    it.danger
                                        ? "text-rose-700"
                                        : "text-text-primary"
                                }`}
                            >
                                <Icon className="mt-0.5 h-3.5 w-3.5 shrink-0" />
                                <span className="min-w-0">
                                    <span className="block font-semibold">
                                        {it.label}
                                    </span>
                                    {it.hint && (
                                        <span className="block text-[11px] text-text-muted">
                                            {it.hint}
                                        </span>
                                    )}
                                </span>
                            </button>
                        );
                    })}
                </div>
            )}
        </div>
    );
}

function CreateTaskModal({
    employees,
    groups = [],
    currentUserId = null,
    categories,
    priorities,
    todayDate,
    canPin = true,
    onCreated,
    onClose,
}: {
    employees: QuickAssigneeOption[];
    groups?: QuickGroupOption[];
    currentUserId?: number | null;
    categories: Array<{ value: string; label: string }>;
    priorities: Array<{ value: TaskPriorityCode; label: string }>;
    todayDate: string;
    canPin?: boolean;
    onCreated: (
        isTeam: boolean,
        targetGroupId: number | null,
        createdTaskId?: number | null,
    ) => void;
    onClose: () => void;
}) {
    const form = useForm({
        title: "",
        description: "",
        group_id: null as number | null,
        recipient_ids: [] as number[],
        category: "operasional",
        priority: "normal" as TaskPriorityCode,
        task_date: todayDate,
        start_date: todayDate,
        end_date: todayDate,
        start_time: "09:00",
        due_time: "17:00",
        is_pinned_note: canPin,
        is_daily_routine: false,
        source_path: "/tasks",
        source_label: "Chat",
        attachments: [] as File[],
    });
    const [cameraOpen, setCameraOpen] = useState(false);
    const [showOptions, setShowOptions] = useState(false);
    const modalFileRef = useRef<HTMLInputElement | null>(null);
    const [modalFileNotice, setModalFileNotice] = useState<string | null>(null);

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        if (
            !form.data.description.trim() &&
            !form.data.title.trim() &&
            form.data.attachments.length === 0
        ) {
            return;
        }
        form.transform((data) => ({
            ...data,
            title: data.title,
            start_time: showOptions ? data.start_time : "",
            due_time: showOptions ? data.due_time : "",
            task_date: showOptions ? data.start_date : todayDate,
            start_date: showOptions ? data.start_date : todayDate,
            end_date: showOptions ? data.end_date : todayDate,
        }));
        form.post("/tasks", {
            forceFormData: form.data.attachments.length > 0,
            showProgress: false,
            onSuccess: (page) => {
                const targetGroupId = form.data.group_id;
                const isTeam =
                    targetGroupId === null &&
                    form.data.recipient_ids.length === 0;
                const createdTaskId =
                    (
                        page.props as {
                            flash?: { created_task_id?: number | null };
                        }
                    ).flash?.created_task_id ?? null;
                form.reset("title", "description", "attachments", "group_id");
                if (modalFileRef.current) modalFileRef.current.value = "";
                onCreated(isTeam, targetGroupId, createdTaskId);
            },
        });
    };

    const noteError = form.errors.title || form.errors.description;
    const fileErrors = form.errors as Record<string, string | undefined>;
    const attachmentError =
        fileErrors.attachments ??
        Object.entries(fileErrors).find(([k]) =>
            k.startsWith("attachments."),
        )?.[1];
    const recipientError =
        fileErrors.recipient_ids ??
        Object.entries(fileErrors).find(([k]) =>
            k.startsWith("recipient_ids."),
        )?.[1];

    const addFiles = (picked: File[]) => {
        const problems: string[] = [];
        const ok = picked.filter((f) => {
            const problem = attachmentProblem(f);
            if (problem) problems.push(problem);
            return !problem;
        });
        const room = Math.max(0, MAX_FILES - form.data.attachments.length);
        if (ok.length > room) {
            problems.push(
                `Maksimal ${MAX_FILES} file sekali kirim. ${ok.length - room} file tidak ditambahkan.`,
            );
        }
        const next = [...form.data.attachments, ...ok.slice(0, room)];
        const totalMb =
            next.reduce((sum, f) => sum + f.size, 0) / (1024 * 1024);
        if (totalMb > 250) {
            problems.push(
                "Total file lebih dari 250 MB. Kirim sebagian dulu, sisanya lewat chat NOT setelah dibuat.",
            );
            setModalFileNotice(problems.join(" "));
            return;
        }
        setModalFileNotice(problems.length > 0 ? problems.join(" ") : null);
        form.setData("attachments", next);
    };

    return (
        <SidePanel title="Buat Catatan Baru" onClose={onClose}>
            <div>
                <form onSubmit={submit} className="space-y-3.5">
                    <RecipientPicker
                        people={employees}
                        value={form.data.recipient_ids}
                        groups={groups}
                        selectedGroupId={form.data.group_id}
                        onSelectGroup={(groupId) =>
                            form.setData("group_id", groupId)
                        }
                        currentUserId={currentUserId}
                        allowMulti
                        onChange={(ids) => form.setData("recipient_ids", ids)}
                    />
                    {recipientError && (
                        <p className="-mt-2 text-[11px] text-danger">
                            {recipientError}
                        </p>
                    )}

                    <div>
                        <label
                            htmlFor="create-task-note"
                            className="mb-1 block text-xs font-semibold text-text-primary"
                        >
                            {canPin
                                ? "Tulis Note / Tugas *"
                                : "Tulis Note / Chat *"}
                        </label>
                        <textarea
                            id="create-task-note"
                            rows={3}
                            autoFocus
                            value={form.data.description}
                            onChange={(e) =>
                                form.setData("description", e.target.value)
                            }
                            placeholder={
                                canPin
                                    ? "Contoh: Packing order Shopee + kirim foto bukti resi..."
                                    : "Contoh: Update packing selesai, kendala stok, atau koordinasi tim..."
                            }
                            className="w-full rounded-lg border border-border-subtle px-3.5 py-2.5 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                        />
                        {noteError && (
                            <p className="mt-1 text-[11px] text-danger">
                                {noteError}
                            </p>
                        )}
                    </div>

                    <div className="grid grid-cols-1 gap-2 sm:grid-cols-2">
                        <div>
                            <p className="mb-1 text-[11px] font-semibold text-text-muted">
                                Jadwal NOT
                            </p>
                            <div className="grid grid-cols-2 gap-1">
                                {(
                                    [
                                        ["today", "Hari Ini"],
                                        ["range", "Rentang Tanggal"],
                                    ] as const
                                ).map(([k, l]) => {
                                    const active =
                                        k === "range"
                                            ? showOptions
                                            : !showOptions;
                                    return (
                                        <button
                                            key={k}
                                            type="button"
                                            onClick={() => {
                                                form.setData(
                                                    "is_daily_routine",
                                                    false,
                                                );
                                                setShowOptions(k === "range");
                                            }}
                                            className={`rounded-lg border px-2 py-1.5 text-[11px] font-semibold transition ${
                                                active
                                                    ? "border-navy bg-navy text-white"
                                                    : "border-border-subtle bg-surface-muted/50 text-text-muted hover:text-text-primary"
                                            }`}
                                        >
                                            {l}
                                        </button>
                                    );
                                })}
                            </div>
                        </div>
                        <div>
                            <label className="mb-1 block text-[11px] font-semibold text-text-muted">
                                Masuk ke Bagian
                            </label>
                            <select
                                value={form.data.category}
                                onChange={(e) =>
                                    form.setData("category", e.target.value)
                                }
                                className="w-full rounded-lg border border-border-subtle bg-surface px-2.5 py-1.5 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                            >
                                {categories.map((cat) => (
                                    <option key={cat.value} value={cat.value}>
                                        {cat.label}
                                    </option>
                                ))}
                            </select>
                        </div>
                    </div>

                    <div className="flex flex-wrap items-center justify-between gap-2">
                        <div className="flex flex-wrap items-center gap-1">
                            {priorities.map((p) => {
                                const active = form.data.priority === p.value;
                                return (
                                    <button
                                        key={p.value}
                                        type="button"
                                        onClick={() =>
                                            form.setData("priority", p.value)
                                        }
                                        className={`rounded-lg border px-2.5 py-1 text-[11px] font-semibold transition-colors ${
                                            active
                                                ? p.value === "urgent"
                                                    ? "border-rose-600 bg-rose-600 text-white"
                                                    : p.value === "high"
                                                      ? "border-amber-500 bg-amber-500 text-white"
                                                      : "border-navy bg-navy text-white"
                                                : "border-border-subtle bg-surface-muted/50 text-text-muted hover:text-text-primary"
                                        }`}
                                    >
                                        {p.label}
                                    </button>
                                );
                            })}
                        </div>

                        {canPin &&
                            form.data.group_id === null &&
                            form.data.recipient_ids.length > 0 && (
                            <label className="flex cursor-pointer items-center gap-1.5 rounded-lg border border-teal-200 bg-teal-50/70 px-2.5 py-1 text-[11px] font-semibold text-teal-900">
                                <input
                                    type="checkbox"
                                    checked={form.data.is_pinned_note}
                                    onChange={(e) =>
                                        form.setData(
                                            "is_pinned_note",
                                            e.target.checked,
                                        )
                                    }
                                    className="h-3.5 w-3.5 accent-teal-700"
                                />
                                Tempel di layar staf
                            </label>
                        )}
                    </div>

                    <div>
                        <input
                            ref={modalFileRef}
                            type="file"
                            multiple
                            onChange={(e) => {
                                addFiles(Array.from(e.target.files ?? []));
                                e.target.value = "";
                            }}
                            className="hidden"
                        />
                        <div className="flex flex-wrap items-center gap-2">
                            <button
                                type="button"
                                onClick={() => setCameraOpen(true)}
                                className="inline-flex items-center gap-1.5 rounded-xl border border-teal-200 bg-teal-50 px-3 py-1.5 text-xs font-semibold text-teal-800 hover:bg-teal-100"
                            >
                                <Camera className="h-3.5 w-3.5" />
                                Kamera Live
                            </button>
                            <button
                                type="button"
                                onClick={() => modalFileRef.current?.click()}
                                className="inline-flex items-center gap-1.5 rounded-xl border border-border-subtle bg-surface-muted/60 px-3 py-1.5 text-xs font-semibold text-text-primary hover:border-navy hover:text-navy"
                            >
                                <Paperclip className="h-3.5 w-3.5" />
                                Pilih File
                            </button>
                            <span className="text-[11px] text-text-muted">
                                Boleh banyak, sampai {MAX_FILES} file
                            </span>
                        </div>
                        {form.data.attachments.length > 0 && (
                            <ul className="mt-2 flex flex-wrap gap-1.5">
                                {form.data.attachments.map((f, i) => (
                                    <li
                                        key={`${f.name}-${f.size}-${i}`}
                                        className="inline-flex max-w-full items-center gap-1.5 rounded-lg border border-indigo-200 bg-indigo-50 px-2.5 py-1 text-[11px] font-semibold text-navy"
                                    >
                                        {isVideoFile(f) ? (
                                            <Film className="h-3 w-3 shrink-0" />
                                        ) : (
                                            <FileText className="h-3 w-3 shrink-0" />
                                        )}
                                        <span className="max-w-[150px] truncate">
                                            {f.name}
                                        </span>
                                        <span className="font-normal text-text-muted">
                                            {formatBytes(f.size)}
                                        </span>
                                        <button
                                            type="button"
                                            aria-label={`Hapus ${f.name}`}
                                            onClick={() =>
                                                form.setData(
                                                    "attachments",
                                                    form.data.attachments.filter(
                                                        (_, j) => j !== i,
                                                    ),
                                                )
                                            }
                                            className="text-rose-600 hover:text-rose-800"
                                        >
                                            <X className="h-3 w-3" />
                                        </button>
                                    </li>
                                ))}
                            </ul>
                        )}
                        {(modalFileNotice || attachmentError) && (
                            <p className="mt-1 text-[11px] text-rose-600">
                                {modalFileNotice || attachmentError}
                            </p>
                        )}
                        {form.processing &&
                            form.data.attachments.length > 0 && (
                                <div className="mt-2 flex items-center gap-2.5 rounded-xl border border-border-subtle p-2.5">
                                    <div className="min-w-0 flex-1">
                                        <div className="flex justify-between text-[11px] font-semibold text-text-primary">
                                            <span>
                                                {(form.progress?.percentage ??
                                                    0) >= 100
                                                    ? "Menyimpan di server..."
                                                    : "Mengirim file..."}
                                            </span>
                                            <span className="text-text-muted tabular-nums">
                                                {Math.round(
                                                    form.progress?.percentage ??
                                                        0,
                                                )}
                                                %
                                            </span>
                                        </div>
                                        <div className="mt-1.5 h-1.5 overflow-hidden rounded-full bg-surface-muted">
                                            <div
                                                className="h-full rounded-full bg-navy transition-[width]"
                                                style={{
                                                    width: `${form.progress?.percentage ?? 0}%`,
                                                }}
                                            />
                                        </div>
                                    </div>
                                    <button
                                        type="button"
                                        onClick={() => {
                                            form.cancel();
                                            setModalFileNotice(
                                                "Pengiriman dibatalkan. Semua file masih terpilih, bisa dikirim ulang.",
                                            );
                                        }}
                                        className="inline-flex h-8 shrink-0 items-center gap-1 rounded-lg border border-rose-200 bg-rose-50 px-3 text-xs font-semibold text-rose-700 hover:bg-rose-100"
                                    >
                                        <X className="h-3.5 w-3.5" />
                                        Batal kirim
                                    </button>
                                </div>
                            )}
                    </div>

                    <div>
                        <button
                            type="button"
                            onClick={() => setShowOptions((prev) => !prev)}
                            className="inline-flex items-center gap-1 text-[11px] font-semibold text-text-muted hover:text-navy"
                        >
                            {showOptions ? (
                                <ChevronUp className="h-3.5 w-3.5" />
                            ) : (
                                <ChevronDown className="h-3.5 w-3.5" />
                            )}
                            {showOptions
                                ? "Sembunyikan jam dan kategori"
                                : "Atur jadwal beberapa hari, jam, atau kategori"}
                        </button>

                        {showOptions && (
                            <div className="mt-2.5 space-y-2.5 rounded-xl border border-border-subtle bg-surface-muted/40 p-3">
                                <div>
                                    <label className="mb-1 block text-[11px] font-semibold text-text-muted">
                                        Judul di dalam pesan (opsional — tidak membuat ruang chat baru)
                                    </label>
                                    <input
                                        type="text"
                                        value={form.data.title}
                                        onChange={(e) =>
                                            form.setData(
                                                "title",
                                                e.target.value,
                                            )
                                        }
                                        placeholder="Contoh: Cek stok gudang sore ini"
                                        className="w-full rounded-lg border border-border-subtle bg-surface px-3 py-1.5 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                                    />
                                </div>
                                <div className="grid grid-cols-1 gap-2 sm:grid-cols-2 lg:grid-cols-3">
                                    <div>
                                        <label className="mb-1 block text-[11px] font-semibold text-text-muted">
                                            Kategori
                                        </label>
                                        <select
                                            value={form.data.category}
                                            onChange={(e) =>
                                                form.setData(
                                                    "category",
                                                    e.target.value,
                                                )
                                            }
                                            className="w-full rounded-lg border border-border-subtle bg-surface px-2.5 py-1.5 text-[14px] sm:text-[13px] outline-none focus:border-navy"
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
                                    </div>
                                    <div>
                                        <label className="mb-1 block text-[11px] font-semibold text-text-muted">
                                            Mulai
                                        </label>
                                        <input
                                            type="date"
                                            value={form.data.start_date}
                                            onChange={(e) => {
                                                const v = e.target.value;
                                                form.setData((d) => ({
                                                    ...d,
                                                    start_date: v,
                                                    task_date: v,
                                                    end_date:
                                                        d.end_date < v
                                                            ? v
                                                            : d.end_date,
                                                }));
                                            }}
                                            className="w-full rounded-xl border border-border-subtle bg-surface px-2.5 py-1.5 text-xs outline-none focus:border-navy"
                                        />
                                    </div>
                                    <div>
                                        <label className="mb-1 block text-[11px] font-semibold text-text-muted">
                                            Selesai
                                        </label>
                                        <input
                                            type="date"
                                            value={form.data.end_date}
                                            min={form.data.start_date}
                                            onChange={(e) =>
                                                form.setData(
                                                    "end_date",
                                                    e.target.value,
                                                )
                                            }
                                            className="w-full rounded-lg border border-border-subtle bg-surface px-2.5 py-1.5 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                                        />
                                        {form.errors.end_date && (
                                            <p className="mt-1 text-[11px] text-rose-600">
                                                {form.errors.end_date}
                                            </p>
                                        )}
                                    </div>
                                    <div>
                                        <label className="mb-1 block text-[11px] font-semibold text-text-muted">
                                            Jam mulai, WIB
                                        </label>
                                        <input
                                            type="time"
                                            value={form.data.start_time}
                                            onChange={(e) =>
                                                form.setData(
                                                    "start_time",
                                                    e.target.value,
                                                )
                                            }
                                            className="w-full rounded-lg border border-border-subtle bg-surface px-2.5 py-1.5 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                                        />
                                    </div>
                                    <div>
                                        <label className="mb-1 block text-[11px] font-semibold text-text-muted">
                                            Batas jam, WIB
                                        </label>
                                        <input
                                            type="time"
                                            value={form.data.due_time}
                                            onChange={(e) =>
                                                form.setData(
                                                    "due_time",
                                                    e.target.value,
                                                )
                                            }
                                            className="w-full rounded-lg border border-border-subtle bg-surface px-2.5 py-1.5 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                                        />
                                    </div>
                                </div>
                            </div>
                        )}
                    </div>

                    <div className="flex justify-end gap-2 pt-1">
                        <button
                            type="button"
                            onClick={onClose}
                            className="rounded-xl border border-border-subtle px-4 py-2 text-xs font-semibold text-text-muted"
                        >
                            Batal
                        </button>
                        <button
                            type="submit"
                            disabled={
                                form.processing ||
                                (!form.data.description.trim() &&
                                    !form.data.title.trim() &&
                                    form.data.attachments.length === 0)
                            }
                            className="inline-flex justify-center items-center gap-1.5 rounded-lg bg-navy px-3.5 h-9 text-[13px] font-medium text-white hover:bg-navy-hover disabled:opacity-60"
                        >
                            <Send className="h-3.5 w-3.5" />
                            Kirim
                        </button>
                    </div>
                </form>
            </div>

            <LiveCameraModal
                open={cameraOpen}
                onClose={() => setCameraOpen(false)}
                title="Kamera Lampiran Tugas"
                onCapture={(file) => addFiles([file])}
                onCaptureMany={(picked) => addFiles(picked)}
            />
        </SidePanel>
    );
}
