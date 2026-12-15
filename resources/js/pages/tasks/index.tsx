import { Head, Link, router, useForm, usePage } from "@inertiajs/react";
import {
    Archive,
    ArrowLeft,
    CalendarDays,
    CalendarRange,
    Camera,
    ChartGantt,
    Radio,
    CircleHelp,
    MessagesSquare,
    SlidersHorizontal,
    StickyNote,
    CheckCheck,
    CheckCircle2,
    ChevronDown,
    ChevronUp,
    CopyPlus,
    Download,
    ExternalLink,
    Flag,
    FileText,
    MapPin,
    MessageCircle,
    MessageSquare,
    Paperclip,
    Pin,
    PinOff,
    Plus,
    RefreshCw,
    RotateCcw,
    Search,
    Send,
    Trash2,
    X,
    Film,
    Forward,
    Eye,
    EyeOff,
    Lock,
    MoreVertical,
} from "lucide-react";
import { Fragment, useEffect, useMemo, useRef, useState } from "react";
import { LiveCameraModal } from "@/components/live-camera-modal";
import { SidePanel } from "@/components/side-panel";
import { NotesFeed } from "@/components/not/notes-feed";
import type { NoteRow } from "@/components/not/notes-feed";
import {
    NotOnboarding,
    useNotOnboarding,
} from "@/components/not/not-onboarding";
import { RichMessage, VideoCard } from "@/components/not/rich-message";
import { ForwardModal } from "@/components/not/forward-modal";
import { RecipientPicker } from "@/components/not/recipient-picker";
import {
    formatRange,
    ScheduleBoard,
    ScheduleEditModal,
} from "@/components/not/schedule-board";
import type { SchedulePayload } from "@/components/not/schedule-board";
import { HostLiveBoard } from "@/components/not/host-live-board";
import type { HostLivePayload } from "@/components/not/host-live-board";
import {
    findUrls,
    isShortTikTok,
    videosInText,
} from "@/components/not/video-links";
import { WeeklyRecapModal } from "@/components/weekly-recap";
import type { WeeklyRecapRow } from "@/components/weekly-recap";
import {
    isStaffNavigablePath,
    RolePersonAvatar,
} from "@/components/owner-note-widgets";
import type {
    QuickAssigneeOption,
    SharedProps,
    TaskPriorityCode,
    TaskStatusCode,
} from "@/types";

type TaskMessageRow = {
    id: number;
    user_id: number;
    sender_name: string;
    sender_role: string;
    sender_role_label: string;
    sender_avatar_url?: string | null;
    sender_avatar_preset?: string | null;
    is_mine: boolean;
    message: string;
    /** Asal pesan yang diteruskan, contoh "Budi, dari NOT Promo 12.12". */
    forwarded_from?: string | null;
    message_type: string;
    attachment_url: string | null;
    attachment_name: string | null;
    attachment_mime: string | null;
    attachment_size: number | null;
    attachment_is_image: boolean;
    attachment_is_video?: boolean;
    is_proof: boolean;
    is_daily_note: boolean;
    is_decision?: boolean;
    decision_marked_by?: string | null;
    decision_marked_at?: string | null;
    created_at: string | null;
};

type TaskRow = {
    id: number;
    title: string;
    description: string | null;
    category: string;
    category_label: string;
    priority: TaskPriorityCode;
    priority_label: string;
    status: TaskStatusCode;
    status_label: string;
    task_date: string;
    start_date: string;
    end_date: string;
    is_overdue: boolean;
    can_schedule: boolean;
    due_time: string | null;
    is_pinned_note: boolean;
    source_path: string | null;
    source_label: string | null;
    creator_name: string;
    creator_role_label: string;
    creator_avatar_url?: string | null;
    creator_avatar_preset?: string | null;
    assigned_to: number | null;
    assignee_name: string;
    assignee_avatar_url?: string | null;
    assignee_avatar_preset?: string | null;
    /** NOT pribadi hanya terlihat oleh pembuat dan penerima yang dicentang. */
    is_private?: boolean;
    recipients?: Array<{
        id: number;
        name: string;
        avatar_url?: string | null;
        avatar_preset?: string | null;
    }>;
    /** Disembunyikan dari daftar orang ini saja. */
    is_hidden?: boolean;
    /** Boleh dihapus: Owner atau pembuat NOT. */
    can_delete?: boolean;
    submitted_at: string | null;
    completed_at: string | null;
    created_at: string | null;
    attachments_count: number;
    proof_count: number;
    decisions_count?: number;
    unread_count: number;
    /** Boleh mengubah status / menandai keputusan (Owner, pembuat, penerima, atau NOT tim). */
    can_act: boolean;
    /** Semua Owner dan Karyawan bebas chat / balas / kirim lampiran di NOT mana pun. */
    can_chat?: boolean;
    messages: TaskMessageRow[];
};

type TasksPageProps = SharedProps & {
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
        mode?: "chat" | "week" | "timeline" | "live";
    };
    schedule?: SchedulePayload | null;
    hostLive?: HostLivePayload | null;
    notes?: NoteRow[];
    notesCount?: number;
    archiveDays?: number;
    archivedCount?: number;
    hiddenCount?: number;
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

function formatClock(iso: string | null): string {
    if (!iso) {
        return "";
    }
    try {
        return new Date(iso).toLocaleTimeString("id-ID", {
            hour: "2-digit",
            minute: "2-digit",
        });
    } catch {
        return "";
    }
}

/** Jenis file yang bisa dipilih: foto, dokumen, dan video apa pun. */
const VIDEO_EXTENSIONS = [
    "mp4",
    "m4v",
    "mov",
    "qt",
    "webm",
    "mkv",
    "avi",
    "wmv",
    "asf",
    "flv",
    "f4v",
    "3gp",
    "3g2",
    "mpeg",
    "mpg",
    "mpe",
    "m2v",
    "ts",
    "mts",
    "m2ts",
    "ogv",
    "ogg",
    "vob",
    "hevc",
    "h264",
    "h265",
    "mxf",
    "dv",
    "rm",
    "rmvb",
    "divx",
    "xvid",
    "mod",
    "tod",
    "insv",
    "lrv",
];
/** File apa pun boleh dikirim, kecuali program dan skrip yang bisa dijalankan. */
const BLOCKED_EXTENSIONS = [
    "exe",
    "msi",
    "msp",
    "bat",
    "cmd",
    "com",
    "scr",
    "pif",
    "cpl",
    "msc",
    "dll",
    "sys",
    "drv",
    "ps1",
    "psm1",
    "vbs",
    "vbe",
    "js",
    "jse",
    "mjs",
    "wsf",
    "wsh",
    "hta",
    "jar",
    "reg",
    "lnk",
    "inf",
    "php",
    "phtml",
    "phar",
    "php3",
    "php4",
    "php5",
    "php7",
    "php8",
    "pht",
    "sh",
    "bash",
    "cgi",
    "pl",
    "py",
    "htaccess",
    "gadget",
    "application",
    "appref-ms",
    "ws",
    "scf",
    "url",
];
const DOC_MAX_MB = 50;
const VIDEO_MAX_MB = 200;
/** Jumlah file paling banyak dalam sekali kirim. */
const MAX_FILES = 10;

function isVideoFile(file: File): boolean {
    const ext = file.name.split(".").pop()?.toLowerCase() ?? "";
    return file.type.startsWith("video/") || VIDEO_EXTENSIONS.includes(ext);
}

/** Cek ukuran sebelum dikirim supaya tidak menunggu lama lalu ditolak server. */
function attachmentProblem(file: File): string | null {
    const parts = file.name.toLowerCase().split(".").slice(1);
    if (parts.some((p) => BLOCKED_EXTENSIONS.includes(p))) {
        return `${file.name} tidak bisa dikirim. File program atau skrip seperti EXE, BAT, PHP, atau JS ditolak demi keamanan.`;
    }
    const mb = file.size / (1024 * 1024);
    if (isVideoFile(file)) {
        return mb > VIDEO_MAX_MB
            ? `Video ${file.name} ${formatBytes(file.size)} terlalu besar. Maksimal ${VIDEO_MAX_MB} MB.`
            : null;
    }
    return mb > DOC_MAX_MB
        ? `${file.name} ${formatBytes(file.size)} terlalu besar. File maksimal ${DOC_MAX_MB} MB, video maksimal ${VIDEO_MAX_MB} MB.`
        : null;
}

function formatBytes(bytes: number | null | undefined): string {
    const n = Number(bytes ?? 0);
    if (!n) return "";
    if (n < 1024) return `${n} B`;
    if (n < 1024 * 1024) return `${Math.round(n / 1024)} KB`;
    return `${(n / (1024 * 1024)).toFixed(1)} MB`;
}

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

export default function TasksIndex() {
    const {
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
        weeklyRecaps = [],
        selectedRecapId = null,
        schedule = null,
        hostLive = null,
        notes = [],
        notesCount = 0,
        auth,
        errors = {},
    } = usePage<TasksPageProps>().props;
    const mode = filters.mode ?? "chat";
    const isNotesView = filters.view === "notes";
    const [guideOpen, openGuide, closeGuide] = useNotOnboarding();
    const [showFilters, setShowFilters] = useState(false);
    const [scheduleEditOpen, setScheduleEditOpen] = useState(false);
    const activeFilterCount =
        (filters.category && filters.category !== "all" ? 1 : 0) +
        (filters.status !== "all" ? 1 : 0) +
        (filters.assignee !== "all" ? 1 : 0) +
        (filters.view === "archive" || filters.view === "hidden" ? 1 : 0);

    const isOwner = canAssign;
    const accentBg = isOwner
        ? "bg-navy hover:bg-navy-hover"
        : "bg-teal-700 hover:bg-teal-800";
    const bubbleMine = isOwner
        ? "bg-navy text-white"
        : "bg-teal-700 text-white";
    const activeRowClass = isOwner
        ? "bg-indigo-50/75 border-l-[3px] border-l-navy"
        : "bg-teal-50/75 border-l-[3px] border-l-teal-700";

    const [activeId, setActiveId] = useState<number | null>(
        selectedTaskId ?? tasks[0]?.id ?? null,
    );
    const [mobileChatOpen, setMobileChatOpen] = useState<boolean>(
        Boolean(selectedTaskId),
    );
    const [searchText, setSearchText] = useState("");
    const [showCreateModal, setShowCreateModal] = useState(false);
    const [showRecap, setShowRecap] = useState<boolean>(
        selectedRecapId !== null,
    );
    const [cameraOpen, setCameraOpen] = useState(false);
    const [drafts, setDrafts] = useState<Record<number, string>>({});
    // Banyak file per NOT, dikirim satu per satu supaya progres dan batal kirim jelas.
    const [draftFiles, setDraftFiles] = useState<Record<number, File[]>>({});
    const [forwarding, setForwarding] = useState<TaskMessageRow | null>(null);
    const [markAsProof, setMarkAsProof] = useState<Record<number, boolean>>({});
    const [markAsDailyNote, setMarkAsDailyNote] = useState<
        Record<number, boolean>
    >({});
    const [lightbox, setLightbox] = useState<{
        url: string;
        name: string;
    } | null>(null);
    const [draggingFile, setDraggingFile] = useState(false);
    const [sending, setSending] = useState(false);
    const [locallyReadMsgId, setLocallyReadMsgId] = useState<
        Record<number, number>
    >({});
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
    const fileInputRef = useRef<HTMLInputElement | null>(null);

    useEffect(() => {
        if (selectedTaskId && tasks.some((t) => t.id === selectedTaskId)) {
            setActiveId(selectedTaskId);
            setMobileChatOpen(true);
        }
    }, [selectedTaskId, tasks]);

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
            return tasks;
        }
        return tasks.filter(
            (t) =>
                t.title.toLowerCase().includes(q) ||
                t.assignee_name.toLowerCase().includes(q) ||
                t.creator_name.toLowerCase().includes(q) ||
                (t.description ?? "").toLowerCase().includes(q) ||
                t.messages.some((m) => m.message.toLowerCase().includes(q)),
        );
    }, [tasks, searchText]);

    const activeTask = useMemo(
        () =>
            tasks.find((t) => t.id === activeId) ??
            filteredTasks[0] ??
            tasks[0] ??
            null,
        [tasks, filteredTasks, activeId],
    );

    const activeMessageCount = activeTask?.messages.length ?? 0;

    useEffect(() => {
        if (activeTask && chatEndRef.current) {
            // Gulir area chat saja, bukan seluruh halaman, supaya judul tetap terlihat.
            const box = chatEndRef.current.parentElement;
            if (box) {
                box.scrollTo({ top: box.scrollHeight, behavior: "smooth" });
            }
        }
    }, [activeTask?.id, activeMessageCount]);

    // Auto-refresh pesan setiap 8 detik saat tab aktif
    useEffect(() => {
        const timer = window.setInterval(() => {
            if (
                document.visibilityState === "visible" &&
                mode !== "live" &&
                !showCreateModal &&
                !showRecap &&
                !lightbox &&
                !cameraOpen &&
                !guideOpen &&
                !scheduleEditOpen &&
                !sendingRef.current
            ) {
                router.reload({
                    only: [
                        "tasks",
                        "stats",
                        "pinnedNotes",
                        "navStats",
                        "notes",
                        "notesCount",
                        "schedule",
                    ],
                    showProgress: false,
                    async: true,
                });
            }
        }, 8000);

        return () => window.clearInterval(timer);
    }, [
        showCreateModal,
        lightbox,
        cameraOpen,
        showRecap,
        guideOpen,
        scheduleEditOpen,
        mode,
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

    const switchMode = (next: "chat" | "week" | "timeline" | "live") => {
        router.get(
            "/tasks",
            next === "chat"
                ? {
                      ...filters,
                      mode: "chat",
                      view: isNotesView ? "notes" : filters.view,
                  }
                : next === "live"
                  ? { mode: next }
                  : { mode: next, assignee: filters.assignee },
            { preserveState: true, replace: true },
        );
    };

    /** Buka chat NOT dari Timeline atau Note, sekaligus lompat ke pesannya. */
    const openTaskChat = (taskId: number, messageId: number | null = null) => {
        const goToMessage = () => {
            if (messageId) {
                window.setTimeout(() => jumpToMessage(messageId), 350);
            }
        };
        if (mode === "chat" && tasks.some((t) => t.id === taskId)) {
            selectTask(taskId);
            goToMessage();
            return;
        }
        router.get(
            "/tasks",
            { task: taskId, view: "active", mode: "chat" },
            { preserveState: false, onSuccess: goToMessage },
        );
    };

    // Kelompokkan daftar menurut aktivitas terakhir supaya mudah dipindai.
    const groupedTasks = useMemo(() => {
        const dayOf = (iso: string | null) =>
            iso
                ? new Intl.DateTimeFormat("en-CA", {
                      timeZone: "Asia/Jakarta",
                      year: "numeric",
                      month: "2-digit",
                      day: "2-digit",
                  }).format(new Date(iso))
                : todayDate;
        const shift = (n: number) => {
            const d = new Date(`${todayDate}T00:00:00Z`);
            d.setUTCDate(d.getUTCDate() + n);
            return d.toISOString().slice(0, 10);
        };
        const yesterday = shift(-1);
        const weekAgo = shift(-6);
        const order = ["Hari ini", "Kemarin", "7 hari terakhir", "Lebih lama"];
        const buckets = new Map<string, TaskRow[]>();
        for (const t of filteredTasks) {
            const last =
                t.messages[t.messages.length - 1]?.created_at ?? t.created_at;
            const day = dayOf(last);
            const label =
                day >= todayDate
                    ? order[0]
                    : day === yesterday
                      ? order[1]
                      : day >= weekAgo
                        ? order[2]
                        : order[3];
            buckets.set(label, [...(buckets.get(label) ?? []), t]);
        }
        return order
            .filter((l) => buckets.has(l))
            .map((label) => ({ label, items: buckets.get(label)! }));
    }, [filteredTasks, todayDate]);

    const selectTask = (taskId: number) => {
        setActiveId(taskId);
        setMobileChatOpen(true);

        const targetTask = tasks.find((item) => item.id === taskId);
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
                    only: ["tasks", "navStats"],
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
        if (next.length > 0 && !isOwner) {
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
    const sendQueue = (
        taskId: number,
        files: File[],
        text: string,
        opts: { proof: boolean; note: boolean },
        index = 0,
        total = files.length,
    ) => {
        const file = files[0] ?? null;
        if (file) {
            setUploadStep({
                index: index + 1,
                total,
                name: file.name,
                video: isVideoFile(file),
            });
        }
        let failed = false;
        router.post(
            `/tasks/${taskId}/messages`,
            {
                message: text,
                attachment: file,
                is_proof: Boolean(file && opts.proof),
                is_daily_note: opts.note,
            },
            {
                forceFormData: Boolean(file),
                preserveScroll: true,
                preserveState: true,
                ...uploadCallbacks(Boolean(file)),
                onError: () => {
                    failed = true;
                },
                onSuccess: () => {
                    if (index === 0) {
                        setDrafts((prev) => ({ ...prev, [taskId]: "" }));
                        setMarkAsDailyNote((prev) => ({
                            ...prev,
                            [taskId]: false,
                        }));
                    }
                    setDraftFiles((prev) => ({
                        ...prev,
                        [taskId]: (prev[taskId] ?? []).slice(1),
                    }));
                },
                onFinish: () => {
                    const rest = files.slice(1);
                    if (!failed && !cancelledRef.current && rest.length > 0) {
                        sendQueue(
                            taskId,
                            rest,
                            "",
                            { ...opts, note: false },
                            index + 1,
                            total,
                        );
                        return;
                    }
                    if (cancelledRef.current) {
                        setFileNotice(
                            `Pengiriman dibatalkan. ${index} dari ${total} file sudah terkirim, sisanya masih terpilih.`,
                        );
                    } else if (!failed) {
                        setFileNotice(null);
                        setMarkAsProof((prev) => ({
                            ...prev,
                            [taskId]: false,
                        }));
                        leftListRef.current?.scrollTo({
                            top: 0,
                            behavior: "smooth",
                        });
                    }
                    endUpload();
                },
            },
        );
    };

    const sendChatMessage = (e?: React.FormEvent) => {
        if (e) e.preventDefault();
        if (!activeTask || sending) return;
        const msg = currentDraft.trim();
        if (!msg && currentFiles.length === 0) return;

        setSending(true);
        sendingRef.current = true;
        cancelledRef.current = false;
        setFileNotice(null);
        sendQueue(activeTask.id, currentFiles, msg, {
            proof: isProofChecked,
            note: Boolean(isDailyNoteChecked),
        });
    };

    // "Keputusan penting": tandai / batalkan, dan lompat ke pesannya.
    const [showDecisions, setShowDecisions] = useState(true);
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
                    sendQueue(
                        taskId,
                        restFiles,
                        "",
                        { proof: true, note: false },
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
                    ...onDone,
                    ...uploadCallbacks(true),
                },
            );
            return;
        }

        router.patch(
            `/tasks/${activeTask.id}/status`,
            { status: nextStatus, note: attachedNote || null },
            onDone,
        );
    };

    return (
        <>
            <Head title="NOT" />

            <div className="space-y-3">
                {/* Bar Atas */}
                <div className="flex items-center justify-between gap-2">
                    <div className="min-w-0">
                        <h1 className="text-xl font-semibold tracking-tight text-text-primary sm:text-[22px]">
                            NOT
                        </h1>
                        <p className="mt-0.5 truncate text-[13px] text-text-muted">
                            Catatan dan tugas tim, lengkap dengan bukti kerja.
                        </p>
                    </div>

                    <div className="flex shrink-0 items-center gap-2 text-xs">
                        <span className="hidden rounded-lg border border-border-subtle bg-surface px-2.5 py-1.5 text-xs text-text-muted tabular-nums md:inline-block">
                            {stats.pending + stats.in_progress + stats.revision}{" "}
                            aktif · {stats.submitted} cek · {stats.completed}{" "}
                            selesai
                        </span>
                        <button
                            type="button"
                            onClick={() =>
                                router.reload({
                                    only: ["tasks", "stats", "pinnedNotes"],
                                })
                            }
                            aria-label="Muat ulang pesan"
                            title="Muat ulang"
                            className="inline-flex h-9 w-9 items-center justify-center rounded-lg border border-border-subtle bg-surface text-text-muted shadow-xs hover:bg-surface-muted hover:text-text-primary"
                        >
                            <RefreshCw className="h-4 w-4" />
                        </button>
                        <button
                            type="button"
                            onClick={() => setShowRecap(true)}
                            title="Ringkasan mingguan: selesai, tertunda, dan keputusan penting"
                            className="inline-flex h-9 items-center gap-1.5 rounded-lg border border-border-subtle bg-surface px-2.5 text-[13px] font-medium text-text-primary shadow-xs hover:bg-surface-muted"
                        >
                            <CalendarRange className="h-4 w-4 text-violet-600" />
                            <span className="hidden sm:inline">Ringkasan</span>
                        </button>
                        {(isOwner || canCreateNote) && (
                            <button
                                type="button"
                                onClick={() => setShowCreateModal(true)}
                                className="inline-flex h-9 items-center gap-1.5 rounded-lg bg-navy px-3 text-[13px] font-medium text-white shadow-xs hover:bg-navy-hover sm:px-3.5"
                            >
                                <Plus className="h-4 w-4" />
                                {isOwner ? "Buat tugas" : "Buat NOT"}
                            </button>
                        )}
                    </div>
                </div>

                {/* Pilihan tampilan */}
                <div className="flex items-center justify-between gap-2">
                    <div
                        role="tablist"
                        aria-label="Tampilan NOT"
                        className="inline-flex max-w-full min-w-0 overflow-x-auto rounded-xl border border-border-subtle bg-surface p-1 shadow-xs"
                    >
                        {(
                            [
                                { v: "chat", l: "Chat", icon: MessagesSquare },
                                {
                                    v: "week",
                                    l: "Minggu Ini",
                                    icon: CalendarDays,
                                },
                                {
                                    v: "timeline",
                                    l: "Timeline",
                                    icon: ChartGantt,
                                },
                                {
                                    v: "live",
                                    l: "Jadwal Live",
                                    icon: Radio,
                                },
                            ] as const
                        ).map((o) => {
                            const Icon = o.icon;
                            const active = mode === o.v;
                            return (
                                <button
                                    key={o.v}
                                    type="button"
                                    role="tab"
                                    aria-selected={active}
                                    onClick={() => switchMode(o.v)}
                                    className={`inline-flex h-8 items-center gap-1.5 rounded-lg px-2.5 text-[13px] font-medium whitespace-nowrap transition-colors sm:px-3 ${
                                        active
                                            ? `${accentBg} text-white shadow-xs`
                                            : "text-text-muted hover:bg-surface-muted hover:text-text-primary"
                                    }`}
                                >
                                    <Icon className="h-4 w-4" />
                                    {o.l}
                                </button>
                            );
                        })}
                    </div>
                    <button
                        type="button"
                        onClick={openGuide}
                        aria-label="Buka panduan NOT"
                        title="Panduan NOT"
                        className="inline-flex h-8 shrink-0 items-center gap-1.5 rounded-lg px-2 text-xs font-medium text-text-muted hover:bg-surface hover:text-text-primary sm:px-2.5"
                    >
                        <CircleHelp className="h-4 w-4" />
                        <span className="hidden sm:inline">Panduan</span>
                    </button>
                </div>

                {mode === "live" && hostLive ? (
                    <div className="flex h-[calc(100dvh-14rem)] min-h-[520px] flex-col overflow-hidden rounded-2xl border border-border-subtle bg-surface shadow-xs lg:h-[calc(100vh-14rem)]">
                        <HostLiveBoard data={hostLive} />
                    </div>
                ) : mode !== "chat" && schedule ? (
                    <div className="flex h-[calc(100dvh-14rem)] min-h-[460px] flex-col overflow-hidden rounded-2xl border border-border-subtle bg-surface shadow-xs lg:h-[calc(100vh-14rem)]">
                        <ScheduleBoard
                            schedule={schedule}
                            isOwner={isOwner}
                            onOpenTask={(id) => openTaskChat(id)}
                        />
                    </div>
                ) : (
                    /* Split-Pane WhatsApp Layout */
                    <div className="grid h-[calc(100dvh-15.5rem)] min-h-[400px] grid-cols-1 max-h-[680px] overflow-hidden rounded-2xl border border-border-subtle bg-surface shadow-xs sm:h-[calc(100dvh-14.5rem)] lg:h-[calc(100vh-14.5rem)] lg:min-h-[540px] lg:max-h-none lg:grid-cols-12">
                        {/* PANEL KIRI: Daftar Obrolan Tugas */}
                        <aside
                            className={`min-h-0 min-w-0 flex-col border-border-subtle bg-surface lg:col-span-4 lg:flex lg:border-r ${
                                mobileChatOpen ? "hidden" : "flex"
                            }`}
                        >
                            <div className="space-y-2 border-b border-border-subtle p-3">
                                <div className="relative">
                                    <Search className="pointer-events-none absolute top-1/2 left-3 h-3.5 w-3.5 -translate-y-1/2 text-text-muted" />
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
                                        className="h-9 w-full rounded-lg border border-border-subtle bg-surface-muted/70 pr-3 pl-8 text-[13px] outline-none focus:border-navy focus:bg-surface"
                                    />
                                </div>

                                <div className="flex items-center gap-1.5">
                                    {(
                                        [
                                            {
                                                key: "all",
                                                label: "Semua",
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
                                                active:
                                                    !isNotesView &&
                                                    filters.date === "today",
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
                                            className={`h-8 rounded-lg px-3 text-xs font-semibold ${
                                                tab.active
                                                    ? `${accentBg} text-white`
                                                    : "bg-surface-muted text-text-muted hover:text-text-primary"
                                            }`}
                                        >
                                            {tab.label}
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
                                        className={`inline-flex h-8 items-center gap-1 rounded-lg px-3 text-xs font-semibold ${
                                            isNotesView
                                                ? "bg-amber-500 text-white"
                                                : "bg-amber-50 text-amber-900 hover:bg-amber-100"
                                        }`}
                                    >
                                        <StickyNote className="h-3.5 w-3.5" />
                                        Note
                                        {notesCount > 0 && (
                                            <span className="tabular-nums opacity-80">
                                                {notesCount}
                                            </span>
                                        )}
                                    </button>
                                    {!isNotesView && (
                                        <button
                                            type="button"
                                            onClick={() =>
                                                setShowFilters((v) => !v)
                                            }
                                            aria-expanded={showFilters}
                                            className={`ml-auto inline-flex h-8 items-center gap-1 rounded-lg border px-2.5 text-xs font-semibold ${
                                                showFilters ||
                                                activeFilterCount > 0
                                                    ? "border-navy/30 bg-indigo-50 text-navy"
                                                    : "border-border-subtle bg-surface text-text-muted hover:text-text-primary"
                                            }`}
                                        >
                                            <SlidersHorizontal className="h-3.5 w-3.5" />
                                            Filter
                                            {activeFilterCount > 0 && (
                                                <span className="flex h-4 min-w-4 items-center justify-center rounded-full bg-navy px-1 text-[10px] text-white tabular-nums">
                                                    {activeFilterCount}
                                                </span>
                                            )}
                                        </button>
                                    )}
                                </div>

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
                                                className="h-8 w-full rounded-lg border border-border-subtle bg-surface px-2 text-xs text-text-primary outline-none focus:border-navy"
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
                                                className="h-8 w-full rounded-lg border border-border-subtle bg-surface px-2 text-xs text-text-primary outline-none focus:border-navy"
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
                                                    className="h-8 w-full rounded-lg border border-border-subtle bg-surface px-2 text-xs text-text-primary outline-none focus:border-navy"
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
                                className="min-h-0 flex-1 divide-y divide-border-subtle overflow-y-auto"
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
                                ) : filteredTasks.length === 0 ? (
                                    <div className="flex h-full flex-col items-center justify-center p-8 text-center text-xs text-text-muted">
                                        <MessageSquare className="mb-2 h-6 w-6 text-text-muted/60" />
                                        {filters.view === "hidden"
                                            ? "Tidak ada NOT yang Anda sembunyikan."
                                            : "Belum ada NOT pada filter ini."}
                                    </div>
                                ) : (
                                    groupedTasks.map((group) => (
                                        <Fragment key={group.label}>
                                            <div className="sticky top-0 z-10 flex items-center justify-between bg-surface-muted/90 px-3.5 py-1.5 text-[11px] font-semibold tracking-wide text-text-muted uppercase backdrop-blur">
                                                <span>{group.label}</span>
                                                <span className="tabular-nums">
                                                    {group.items.length}
                                                </span>
                                            </div>
                                            {group.items.map((t) => {
                                                const selected =
                                                    activeTask?.id === t.id;
                                                const lastMsg =
                                                    t.messages.length > 0
                                                        ? t.messages[
                                                              t.messages
                                                                  .length - 1
                                                          ]
                                                        : null;
                                                const latestMsgId =
                                                    lastMsg?.id ?? 0;
                                                const hasLocallyRead =
                                                    (locallyReadMsgId[t.id] ??
                                                        0) >= latestMsgId;
                                                const incomingUnread =
                                                    hasLocallyRead
                                                        ? 0
                                                        : t.unread_count;
                                                const peerVariant:
                                                    | "owner"
                                                    | "karyawan"
                                                    | "team" = isOwner
                                                    ? t.assigned_to === null &&
                                                      !t.is_private
                                                        ? "team"
                                                        : "karyawan"
                                                    : "owner";
                                                const lastTime = lastMsg
                                                    ? formatClock(
                                                          lastMsg.created_at,
                                                      )
                                                    : t.task_date.slice(5);
                                                const previewText = lastMsg
                                                    ? `${lastMsg.is_mine ? "Anda: " : `${lastMsg.sender_name}: `}${lastMsg.forwarded_from ? "Diteruskan: " : ""}${lastMsg.message}`
                                                    : t.description ||
                                                      "Belum ada pesan";

                                                return (
                                                    <button
                                                        key={t.id}
                                                        type="button"
                                                        onClick={() =>
                                                            selectTask(t.id)
                                                        }
                                                        className={`flex w-full items-start gap-3 px-3.5 py-3 text-left transition-colors ${
                                                            selected
                                                                ? activeRowClass
                                                                : "hover:bg-surface-muted/50"
                                                        }`}
                                                    >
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
                                                                <span className="tabular-nums shrink-0 text-[11px] text-text-muted">
                                                                    {lastTime}
                                                                </span>
                                                            </div>

                                                            <p className="mt-0.5 truncate text-[11px] text-text-muted">
                                                                {t.is_private
                                                                    ? `Pribadi · ${t.creator_name} dengan ${t.assignee_name}`
                                                                    : isOwner
                                                                      ? `Untuk ${t.assignee_name}`
                                                                      : `Dari ${t.creator_name}`}
                                                            </p>

                                                            <p className="mt-0.5 truncate text-xs text-text-primary/80">
                                                                {previewText}
                                                            </p>

                                                            <div className="mt-1.5 flex items-center justify-between gap-1.5">
                                                                <div className="flex items-center gap-1 overflow-hidden">
                                                                    <span
                                                                        className={`rounded-md border px-1.5 py-0.5 text-[11px] font-medium whitespace-nowrap ${statusPillClass(t.status)}`}
                                                                    >
                                                                        {
                                                                            t.status_label
                                                                        }
                                                                    </span>
                                                                    <span
                                                                        className="truncate rounded-md border border-border-subtle bg-surface-muted/70 px-1.5 py-0.5 text-[11px] whitespace-nowrap text-text-muted"
                                                                        title="Label NOT"
                                                                    >
                                                                        {
                                                                            t.category_label
                                                                        }
                                                                    </span>
                                                                    {t.is_overdue && (
                                                                        <span className="shrink-0 rounded border border-rose-200 bg-rose-50 px-1.5 py-0.5 text-[11px] font-semibold whitespace-nowrap text-rose-700">
                                                                            Terlambat
                                                                        </span>
                                                                    )}
                                                                    {t.start_date !==
                                                                        t.end_date && (
                                                                        <span className="inline-flex shrink-0 items-center gap-0.5 rounded border border-border-subtle bg-surface px-1.5 py-0.5 text-[11px] whitespace-nowrap text-text-muted">
                                                                            <CalendarDays className="h-2.5 w-2.5" />
                                                                            {formatRange(
                                                                                t.start_date,
                                                                                t.end_date,
                                                                            )}
                                                                        </span>
                                                                    )}
                                                                    {t.proof_count >
                                                                        0 && (
                                                                        <span className="inline-flex shrink-0 items-center gap-0.5 rounded border border-emerald-200 bg-emerald-50 px-1.5 py-0.5 text-[11px] font-semibold whitespace-nowrap text-emerald-700">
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
                                                                            className="inline-flex shrink-0 items-center gap-0.5 rounded border border-violet-200 bg-violet-50 px-1.5 py-0.5 text-[11px] font-semibold whitespace-nowrap text-violet-800"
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

                                                                {incomingUnread >
                                                                    0 && (
                                                                    <span
                                                                        title={`${incomingUnread} chat masuk belum dibaca`}
                                                                        className={`tabular-nums inline-flex shrink-0 items-center gap-1 rounded-full px-1.5 py-0.5 text-[11px] font-semibold text-white ${
                                                                            isOwner
                                                                                ? "bg-navy"
                                                                                : "bg-teal-700"
                                                                        }`}
                                                                    >
                                                                        <MessageCircle className="h-3 w-3" />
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
                                    ))
                                )}
                            </div>
                        </aside>

                        {/* PANEL KANAN: Ruang Chat Utama (mendukung Drag dan Drop file) */}
                        <section
                            onDragOver={(e) => {
                                if (!activeTask) return;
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
                                const dropped = Array.from(
                                    e.dataTransfer.files ?? [],
                                );
                                if (dropped.length > 0 && activeTask) {
                                    handlePickedFiles(dropped);
                                }
                            }}
                            className={`relative flex min-h-0 flex-col bg-[#F3F5F9] lg:col-span-8 lg:flex ${
                                mobileChatOpen ? "flex" : "hidden"
                            }`}
                        >
                            {draggingFile && (
                                <div className="pointer-events-none absolute inset-3 z-30 flex flex-col items-center justify-center rounded-2xl border-2 border-dashed border-navy bg-indigo-50/90 text-center">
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
                                    {/* Header Chat */}
                                    <header className="flex items-center justify-between gap-2 border-b border-border-subtle bg-surface px-3 py-2.5 sm:px-4">
                                        <div className="flex min-w-0 flex-1 items-center gap-2.5">
                                            <button
                                                type="button"
                                                onClick={() =>
                                                    setMobileChatOpen(false)
                                                }
                                                aria-label="Kembali ke daftar tugas"
                                                className="rounded-xl border border-border-subtle p-1.5 text-text-primary hover:bg-surface-muted lg:hidden"
                                            >
                                                <ArrowLeft className="h-4 w-4" />
                                            </button>

                                            <RolePersonAvatar
                                                variant={
                                                    isOwner
                                                        ? activeTask.assigned_to ===
                                                              null &&
                                                          !activeTask.is_private
                                                            ? "team"
                                                            : "karyawan"
                                                        : "owner"
                                                }
                                                avatarUrl={
                                                    isOwner
                                                        ? activeTask.assignee_avatar_url
                                                        : activeTask.creator_avatar_url
                                                }
                                                preset={
                                                    isOwner
                                                        ? activeTask.assignee_avatar_preset
                                                        : activeTask.creator_avatar_preset
                                                }
                                                size="md"
                                            />

                                            <div className="min-w-0 flex-1">
                                                <div className="flex min-w-0 items-center gap-1.5">
                                                    <h2 className="truncate text-sm font-semibold text-text-primary">
                                                        {activeTask.title}
                                                    </h2>
                                                    <span
                                                        className={`hidden shrink-0 rounded border px-1.5 py-0.5 text-[11px] font-semibold whitespace-nowrap sm:inline ${statusPillClass(activeTask.status)}`}
                                                    >
                                                        {
                                                            activeTask.status_label
                                                        }
                                                    </span>
                                                </div>
                                                <p className="flex min-w-0 items-center gap-1 truncate text-[11px] text-text-muted">
                                                    <span
                                                        className={`shrink-0 rounded border px-1 py-px font-semibold whitespace-nowrap sm:hidden ${statusPillClass(activeTask.status)}`}
                                                    >
                                                        {
                                                            activeTask.status_label
                                                        }
                                                    </span>
                                                    {activeTask.is_private && (
                                                        <span
                                                            title="NOT pribadi: hanya pembuat dan penerima yang bisa melihat"
                                                            className="inline-flex shrink-0 items-center gap-0.5 rounded bg-violet-50 px-1 py-px font-semibold text-violet-800"
                                                        >
                                                            <Lock className="h-2.5 w-2.5" />
                                                            Pribadi
                                                        </span>
                                                    )}
                                                    <span className="truncate">
                                                        {`Dari ${activeTask.creator_name} untuk ${activeTask.assignee_name}`}
                                                        {` ·${formatRange(activeTask.start_date, activeTask.end_date)}`}
                                                        {activeTask.due_time
                                                            ? `, batas ${activeTask.due_time} WIB`
                                                            : ""}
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
                                            {activeTask.source_label &&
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
                                                        className="inline-flex h-8 items-center gap-1 rounded-lg border border-teal-200 bg-teal-50 px-2 text-[11px] font-semibold text-teal-800 hover:bg-teal-100"
                                                    >
                                                        <MapPin className="h-3.5 w-3.5" />
                                                        <span className="hidden xl:inline">
                                                            {
                                                                activeTask.source_label
                                                            }
                                                        </span>
                                                    </Link>
                                                )}

                                            {!isOwner && !activeTask.can_act ? (
                                                <span className="inline-flex h-8 items-center gap-1 rounded-lg border border-teal-200 bg-teal-50 px-2.5 text-[11px] font-semibold text-teal-800">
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
                                                                className="inline-flex h-8 items-center rounded-lg border border-sky-200 bg-sky-50 px-2.5 text-[11px] font-semibold text-sky-700 hover:bg-sky-100"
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
                                                                className="inline-flex h-8 items-center gap-1 rounded-lg bg-teal-700 px-2.5 text-[11px] font-semibold text-white hover:bg-teal-800"
                                                            >
                                                                <CheckCircle2 className="h-3.5 w-3.5" />
                                                                {currentFile
                                                                    ? "Selesai + Bukti"
                                                                    : "Selesai"}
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
                                                items={[
                                                    activeTask.can_schedule && {
                                                        label: "Atur jadwal",
                                                        icon: CalendarDays,
                                                        run: () =>
                                                            setScheduleEditOpen(
                                                                true,
                                                            ),
                                                    },
                                                    isOwner && {
                                                        label: "Ulangi untuk hari ini",
                                                        icon: CopyPlus,
                                                        run: () =>
                                                            router.post(
                                                                `/tasks/${activeTask.id}/repeat-today`,
                                                            ),
                                                    },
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
                                                    {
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
                                                    activeTask.can_delete && {
                                                        label: "Hapus NOT",
                                                        hint: "Untuk semua orang",
                                                        icon: Trash2,
                                                        danger: true,
                                                        run: () => {
                                                            if (
                                                                window.confirm(
                                                                    `Hapus NOT "${activeTask.title}" untuk semua orang? Chat dan filenya ikut terhapus.`,
                                                                )
                                                            ) {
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
                                                            }
                                                        },
                                                    },
                                                ]}
                                            />
                                        </div>
                                    </header>

                                    {/* Area Bubble Chat */}
                                    <div
                                        className="min-h-0 flex-1 space-y-3 overflow-y-auto p-3.5 sm:p-4"
                                        style={{
                                            backgroundImage:
                                                "radial-gradient(#DFE3EC 1px, transparent 1px)",
                                            backgroundSize: "18px 18px",
                                        }}
                                    >
                                        <div className="flex justify-center">
                                            <span className="rounded-full border border-border-subtle bg-surface/95 px-3 py-1 text-[11px] font-semibold text-text-muted shadow-2xs">
                                                {formatRange(
                                                    activeTask.start_date,
                                                    activeTask.end_date,
                                                )}{" "}
                                                · {activeTask.category_label}
                                                {activeTask.is_overdue && (
                                                    <span className="ml-1.5 text-rose-600">
                                                        · Terlambat
                                                    </span>
                                                )}
                                            </span>
                                        </div>

                                        {/* Kartu Instruksi Awal */}
                                        <div className="mx-auto max-w-xl rounded-2xl border border-indigo-200/70 bg-surface p-3.5 shadow-2xs">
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
                                                    {activeTask.creator_name}
                                                </span>
                                                <span
                                                    className={`rounded border px-1.5 py-0.5 text-[11px] font-semibold ${priorityPillClass(activeTask.priority)}`}
                                                >
                                                    {activeTask.priority_label}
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

                                        {/* Ringkasan Keputusan Penting */}
                                        {activeTask.messages.some(
                                            (m) => m.is_decision,
                                        ) && (
                                            <div className="sticky top-0 z-10 rounded-xl border border-violet-200 bg-violet-50/95 p-2.5 text-xs shadow-2xs backdrop-blur">
                                                <button
                                                    type="button"
                                                    onClick={() =>
                                                        setShowDecisions(
                                                            (v) => !v,
                                                        )
                                                    }
                                                    className="flex w-full items-center justify-between gap-2 font-semibold text-violet-900"
                                                >
                                                    <span className="inline-flex items-center gap-1.5">
                                                        <Flag className="h-3.5 w-3.5" />
                                                        Keputusan penting (
                                                        {
                                                            activeTask.messages.filter(
                                                                (m) =>
                                                                    m.is_decision,
                                                            ).length
                                                        }
                                                        )
                                                    </span>
                                                    {showDecisions ? (
                                                        <ChevronUp className="h-3.5 w-3.5" />
                                                    ) : (
                                                        <ChevronDown className="h-3.5 w-3.5" />
                                                    )}
                                                </button>
                                                {showDecisions && (
                                                    <ul className="mt-1.5 space-y-1">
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
                                                                        className="w-full rounded-lg px-2 py-1 text-left hover:bg-violet-100"
                                                                    >
                                                                        <span className="line-clamp-2 text-text-primary">
                                                                            {m.message ||
                                                                                m.attachment_name ||
                                                                                "Lampiran"}
                                                                        </span>
                                                                        <span className="text-[11px] text-violet-800/80">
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

                                        {/* Pesan dan Lampiran */}
                                        {activeTask.messages.length === 0 ? (
                                            <div className="py-6 text-center text-xs text-text-muted">
                                                Belum ada pesan. Kirim arahan,
                                                foto bukti, atau dokumen di
                                                bawah.
                                            </div>
                                        ) : (
                                            activeTask.messages.map((msg) => {
                                                const senderVariant:
                                                    "owner" | "karyawan" =
                                                    msg.sender_role === "owner"
                                                        ? "owner"
                                                        : "karyawan";

                                                if (
                                                    msg.message_type ===
                                                    "status_update"
                                                ) {
                                                    return (
                                                        <div
                                                            key={msg.id}
                                                            className="flex justify-center"
                                                        >
                                                            <div className="max-w-md rounded-2xl border border-emerald-200/80 bg-emerald-50/95 px-3.5 py-2.5 text-center text-xs text-emerald-950 shadow-2xs">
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
                                                                    <span>
                                                                        {
                                                                            msg.sender_name
                                                                        }{" "}
                                                                        ·{" "}
                                                                        {formatClock(
                                                                            msg.created_at,
                                                                        )}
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
                                                                    <div className="mt-2">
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
                                                    );
                                                }

                                                return (
                                                    <div
                                                        key={msg.id}
                                                        id={`msg-${msg.id}`}
                                                        className={`group flex scroll-mt-24 items-end gap-2 rounded-2xl transition-colors ${
                                                            msg.is_mine
                                                                ? "justify-end"
                                                                : "justify-start"
                                                        } ${
                                                            flashMsgId ===
                                                            msg.id
                                                                ? "bg-violet-200/50"
                                                                : ""
                                                        }`}
                                                    >
                                                        {!msg.is_mine && (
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
                                                                size="sm"
                                                                title={`${msg.sender_name} (${msg.sender_role_label})`}
                                                            />
                                                        )}
                                                        <div
                                                            className={`max-w-[86%] rounded-2xl px-3.5 py-2.5 shadow-[0_1px_2px_rgba(17,24,39,0.06)] sm:max-w-[72%] ${
                                                                msg.is_mine
                                                                    ? `${bubbleMine} rounded-br-sm`
                                                                    : "rounded-bl-sm border border-border-subtle bg-surface text-text-primary"
                                                            } ${
                                                                msg.is_decision
                                                                    ? "ring-2 ring-violet-400/80"
                                                                    : msg.is_daily_note
                                                                      ? "ring-2 ring-amber-400/70"
                                                                      : ""
                                                            }`}
                                                        >
                                                            {msg.forwarded_from && (
                                                                <p
                                                                    className={`mb-1 flex items-center gap-1 text-[11px] italic ${
                                                                        msg.is_mine
                                                                            ? "text-white/80"
                                                                            : "text-text-muted"
                                                                    }`}
                                                                >
                                                                    <Forward className="h-3 w-3 shrink-0" />
                                                                    <span className="truncate">
                                                                        Diteruskan
                                                                        dari{" "}
                                                                        {
                                                                            msg.forwarded_from
                                                                        }
                                                                    </span>
                                                                </p>
                                                            )}
                                                            {(!msg.is_mine ||
                                                                msg.is_daily_note ||
                                                                msg.is_decision ||
                                                                msg.is_proof) && (
                                                                <div className="mb-1 flex flex-wrap items-center gap-1.5">
                                                                    {!msg.is_mine && (
                                                                        <span className="text-[11px] font-semibold text-navy">
                                                                            {
                                                                                msg.sender_name
                                                                            }{" "}
                                                                            <span className="font-normal text-text-muted">
                                                                                ·{" "}
                                                                                {
                                                                                    msg.sender_role_label
                                                                                }
                                                                            </span>
                                                                        </span>
                                                                    )}
                                                                    {msg.is_daily_note && (
                                                                        <span
                                                                            className={`inline-flex items-center gap-0.5 rounded px-1.5 py-0.5 text-[11px] font-semibold ${
                                                                                msg.is_mine
                                                                                    ? "bg-amber-300 text-slate-900"
                                                                                    : "bg-amber-100 text-amber-900"
                                                                            }`}
                                                                        >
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
                                                                            className={`inline-flex items-center gap-0.5 rounded px-1.5 py-0.5 text-[11px] font-semibold ${
                                                                                msg.is_mine
                                                                                    ? "bg-violet-300 text-slate-900"
                                                                                    : "bg-violet-100 text-violet-900"
                                                                            }`}
                                                                        >
                                                                            <Flag className="h-2.5 w-2.5" />
                                                                            Keputusan
                                                                        </span>
                                                                    )}
                                                                    {msg.is_proof && (
                                                                        <span
                                                                            className={`rounded px-1.5 py-0.5 text-[11px] font-semibold ${
                                                                                msg.is_mine
                                                                                    ? "bg-emerald-400/25 text-white"
                                                                                    : "bg-emerald-100 text-emerald-800"
                                                                            }`}
                                                                        >
                                                                            Bukti
                                                                            Kerja
                                                                        </span>
                                                                    )}
                                                                </div>
                                                            )}

                                                            {msg.attachment_url && (
                                                                <div className="mb-1.5">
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
                                                                    />
                                                                </div>
                                                            )}

                                                            <RichMessage
                                                                text={
                                                                    msg.message
                                                                }
                                                                tone={
                                                                    msg.is_mine
                                                                        ? "dark"
                                                                        : "light"
                                                                }
                                                            />

                                                            <div
                                                                className={`mt-1 flex items-center justify-end gap-1 text-[11px] ${
                                                                    msg.is_mine
                                                                        ? "text-white/75"
                                                                        : "text-text-muted"
                                                                }`}
                                                            >
                                                                {activeTask.can_act && (
                                                                    <button
                                                                        type="button"
                                                                        onClick={() =>
                                                                            toggleDecision(
                                                                                activeTask.id,
                                                                                msg.id,
                                                                            )
                                                                        }
                                                                        title={
                                                                            msg.is_decision
                                                                                ? "Batalkan tanda keputusan"
                                                                                : "Tandai sebagai keputusan penting"
                                                                        }
                                                                        aria-label={
                                                                            msg.is_decision
                                                                                ? "Batalkan tanda keputusan"
                                                                                : "Tandai sebagai keputusan penting"
                                                                        }
                                                                        className={`mr-auto inline-flex items-center gap-0.5 rounded px-1 py-0.5 transition-opacity ${
                                                                            msg.is_decision
                                                                                ? "opacity-100"
                                                                                : "opacity-60 sm:opacity-0 sm:group-hover:opacity-100 focus:opacity-100"
                                                                        } hover:bg-black/10`}
                                                                    >
                                                                        <Flag
                                                                            className={`h-3 w-3 ${msg.is_decision ? "fill-current" : ""}`}
                                                                        />
                                                                        <span>
                                                                            {msg.is_decision
                                                                                ? "Keputusan"
                                                                                : "Tandai"}
                                                                        </span>
                                                                    </button>
                                                                )}
                                                                {(isOwner ||
                                                                    msg.is_mine) && (
                                                                    <button
                                                                        type="button"
                                                                        onClick={() =>
                                                                            router.patch(
                                                                                `/tasks/${activeTask.id}/messages/${msg.id}/note`,
                                                                                {},
                                                                                {
                                                                                    preserveScroll: true,
                                                                                    preserveState: true,
                                                                                },
                                                                            )
                                                                        }
                                                                        title={
                                                                            msg.is_daily_note
                                                                                ? "Lepas dari Note"
                                                                                : "Simpan ke Note"
                                                                        }
                                                                        aria-label={
                                                                            msg.is_daily_note
                                                                                ? "Lepas dari Note"
                                                                                : "Simpan ke Note"
                                                                        }
                                                                        className={`inline-flex items-center rounded px-1 py-0.5 transition-opacity hover:bg-black/10 ${
                                                                            msg.is_daily_note
                                                                                ? "opacity-100"
                                                                                : "opacity-60 sm:opacity-0 sm:group-hover:opacity-100 focus:opacity-100"
                                                                        }`}
                                                                    >
                                                                        <StickyNote
                                                                            className={`h-3 w-3 ${msg.is_daily_note ? "fill-current" : ""}`}
                                                                        />
                                                                    </button>
                                                                )}
                                                                <button
                                                                    type="button"
                                                                    onClick={() =>
                                                                        setForwarding(
                                                                            msg,
                                                                        )
                                                                    }
                                                                    title="Teruskan ke NOT lain atau ke orang"
                                                                    aria-label="Teruskan pesan"
                                                                    className="inline-flex items-center gap-0.5 rounded px-1 py-0.5 opacity-60 transition-opacity hover:bg-black/10 focus:opacity-100 sm:opacity-0 sm:group-hover:opacity-100"
                                                                >
                                                                    <Forward className="h-3 w-3" />
                                                                    <span className="hidden sm:inline">
                                                                        Teruskan
                                                                    </span>
                                                                </button>
                                                                <span className="tabular-nums">
                                                                    {formatClock(
                                                                        msg.created_at,
                                                                    )}
                                                                </span>
                                                                {msg.is_mine && (
                                                                    <CheckCheck className="h-3.5 w-3.5" />
                                                                )}
                                                            </div>
                                                        </div>
                                                        {msg.is_mine && (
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
                                                                size="sm"
                                                                title={`Anda (${msg.sender_role_label})`}
                                                            />
                                                        )}
                                                    </div>
                                                );
                                            })
                                        )}

                                        <div ref={chatEndRef} />
                                    </div>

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
                                            <div className="mb-1.5 flex items-center justify-between gap-2">
                                                <span className="text-[11px] font-semibold text-text-muted">
                                                    {currentFiles.length} file
                                                    siap dikirim
                                                    {currentFiles.length > 1
                                                        ? ", dikirim satu per satu"
                                                        : ""}
                                                </span>
                                                <div className="flex items-center gap-1.5">
                                                    <label className="flex cursor-pointer items-center gap-1 rounded-lg border border-border-subtle bg-surface px-2 py-1 text-[11px] font-semibold text-text-primary">
                                                        <input
                                                            type="checkbox"
                                                            checked={
                                                                isProofChecked
                                                            }
                                                            onChange={(e) =>
                                                                setMarkAsProof(
                                                                    (prev) => ({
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
                                                    {!isOwner &&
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
                                                            <span className="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg bg-indigo-50 text-navy">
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

                                    {/* Composer: Kamera, File, Note, Teks, Kirim untuk semua Owner dan Karyawan */}
                                    <form
                                        onSubmit={sendChatMessage}
                                        className="flex flex-col gap-2 border-t border-border-subtle bg-surface p-2.5 sm:flex-row sm:items-end sm:p-3"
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

                                        <div className="flex flex-wrap items-center gap-1.5 sm:shrink-0">
                                            <button
                                                type="button"
                                                onClick={() =>
                                                    setCameraOpen(true)
                                                }
                                                title="Buka Kamera Live"
                                                aria-label="Kamera Live"
                                                className="inline-flex h-[34px] shrink-0 items-center gap-1 rounded-xl border border-teal-200 bg-teal-50/80 px-2.5 text-[11px] font-semibold text-teal-800 hover:bg-teal-100 sm:h-[38px]"
                                            >
                                                <Camera className="h-3.5 w-3.5" />
                                                <span>Kamera</span>
                                            </button>

                                            <button
                                                type="button"
                                                onClick={() =>
                                                    fileInputRef.current?.click()
                                                }
                                                title="Lampirkan file apa pun, boleh banyak sekaligus"
                                                aria-label="Lampirkan File"
                                                className="inline-flex h-[34px] shrink-0 items-center gap-1 rounded-xl border border-border-subtle bg-surface-muted/60 px-2.5 text-[11px] font-semibold text-text-primary hover:border-navy hover:text-navy sm:h-[38px]"
                                            >
                                                <Paperclip className="h-3.5 w-3.5" />
                                                <span>File</span>
                                            </button>

                                            {
                                                <button
                                                    type="button"
                                                    onClick={() =>
                                                        setMarkAsDailyNote(
                                                            (prev) => ({
                                                                ...prev,
                                                                [activeTask.id]:
                                                                    !isDailyNoteChecked,
                                                            }),
                                                        )
                                                    }
                                                    title="Simpan pesan ini ke tab Note"
                                                    aria-pressed={
                                                        isDailyNoteChecked
                                                    }
                                                    className={`inline-flex h-[34px] shrink-0 items-center gap-1 rounded-xl border px-2.5 text-[11px] font-semibold sm:h-[38px] ${
                                                        isDailyNoteChecked
                                                            ? "border-amber-400 bg-amber-50 text-amber-900"
                                                            : "border-border-subtle bg-surface-muted/60 text-text-muted hover:text-text-primary"
                                                    }`}
                                                >
                                                    <StickyNote className="h-3.5 w-3.5" />
                                                    <span>Note</span>
                                                </button>
                                            }
                                        </div>

                                        <div className="flex min-w-0 flex-1 items-end gap-1.5">
                                            <textarea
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
                                                    isDailyNoteChecked
                                                        ? "Tulis catatan penting, akan tersimpan di Note..."
                                                        : "Ketik pesan, tempel link video, atau seret file..."
                                                }
                                                className="max-h-28 min-h-[38px] min-w-0 flex-1 resize-none rounded-2xl border border-border-subtle bg-surface-muted/60 px-3.5 py-2 text-xs text-text-primary outline-none focus:border-navy focus:bg-surface"
                                            />

                                            <button
                                                type="submit"
                                                disabled={
                                                    sending ||
                                                    (!currentDraft.trim() &&
                                                        currentFiles.length ===
                                                            0)
                                                }
                                                className={`inline-flex h-[38px] shrink-0 items-center gap-1.5 rounded-2xl px-3.5 text-xs font-semibold text-white disabled:opacity-50 sm:px-4 ${accentBg}`}
                                            >
                                                <Send className="h-3.5 w-3.5" />
                                                <span>
                                                    {sending
                                                        ? "Mengirim"
                                                        : "Kirim"}
                                                </span>
                                            </button>
                                        </div>
                                    </form>
                                </>
                            )}
                        </section>
                    </div>
                )}
            </div>

            {/* Lightbox Zoom Foto */}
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
                        className="max-h-[82vh] max-w-full rounded-xl object-contain shadow-2xl"
                    />
                </div>
            )}

            {showRecap && (
                <WeeklyRecapModal
                    recaps={weeklyRecaps}
                    initialId={selectedRecapId}
                    canRegenerate={isOwner}
                    onClose={() => setShowRecap(false)}
                    onOpenTask={(taskId) =>
                        router.get(
                            "/tasks",
                            { task: taskId, view: "active" },
                            { preserveScroll: true },
                        )
                    }
                />
            )}

            {(isOwner || canCreateNote) && showCreateModal && (
                <CreateTaskModal
                    employees={employees}
                    currentUserId={auth?.user?.id ?? null}
                    categories={categories}
                    priorities={priorities}
                    todayDate={todayDate}
                    canPin={isOwner}
                    onCreated={() => {
                        selectNewestRef.current = true;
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
                    targets={tasks}
                    people={employees}
                    currentUserId={auth?.user?.id ?? null}
                    onClose={() => setForwarding(null)}
                />
            )}

            {scheduleEditOpen && activeTask && (
                <ScheduleEditModal
                    item={activeTask}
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
            />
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
}: {
    items: Array<TaskMenuItem | false | null | undefined>;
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
                className="inline-flex h-8 w-8 items-center justify-center rounded-lg border border-border-subtle bg-surface text-text-muted hover:bg-surface-muted hover:text-text-primary"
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

function AttachmentBlock({
    msg,
    mine,
    onZoom,
}: {
    msg: TaskMessageRow;
    mine: boolean;
    onZoom: (url: string, name: string) => void;
}) {
    if (!msg.attachment_url) {
        return null;
    }

    const displayName = msg.attachment_name || "Lampiran";

    if (msg.attachment_is_image) {
        return (
            <button
                type="button"
                onClick={() => onZoom(msg.attachment_url!, displayName)}
                className="group relative block overflow-hidden rounded-xl border border-black/10"
            >
                <img
                    src={msg.attachment_url}
                    alt={displayName}
                    className="max-h-56 w-full max-w-[260px] object-cover transition-transform group-hover:scale-[1.02]"
                />
                <span className="absolute right-2 bottom-2 rounded bg-slate-950/65 px-2 py-0.5 text-[11px] font-semibold text-white">
                    Perbesar
                </span>
            </button>
        );
    }

    if (msg.attachment_is_video) {
        return (
            <div className="w-full max-w-[300px] space-y-1">
                <video
                    src={msg.attachment_url}
                    controls
                    playsInline
                    preload="metadata"
                    className="max-h-80 w-full rounded-xl border border-black/10 bg-black"
                >
                    Browser ini tidak bisa memutar video ini.
                </video>
                <div
                    className={`flex items-center justify-between gap-2 text-[11px] ${
                        mine ? "text-white/80" : "text-text-muted"
                    }`}
                >
                    <span className="flex min-w-0 items-center gap-1">
                        <Film className="h-3 w-3 shrink-0" />
                        <span className="truncate">{displayName}</span>
                        {msg.attachment_size ? (
                            <span className="shrink-0">
                                {formatBytes(msg.attachment_size)}
                            </span>
                        ) : null}
                    </span>
                    <a
                        href={`${msg.attachment_url}?download=1`}
                        className="inline-flex shrink-0 items-center gap-1 font-semibold hover:underline"
                    >
                        <Download className="h-3 w-3" />
                        Unduh
                    </a>
                </div>
            </div>
        );
    }

    const isPdf = msg.attachment_mime === "application/pdf";

    return (
        <div
            className={`flex items-center justify-between gap-2.5 rounded-xl border p-2.5 text-xs ${
                mine
                    ? "border-white/20 bg-white/10 text-white"
                    : "border-border-subtle bg-surface-muted/70 text-text-primary"
            }`}
        >
            <div className="flex min-w-0 items-center gap-2">
                <span
                    className={`flex h-8 w-8 shrink-0 items-center justify-center rounded-lg ${
                        mine ? "bg-white/15 text-white" : "bg-white text-navy"
                    }`}
                >
                    <FileText className="h-4 w-4" />
                </span>
                <div className="min-w-0">
                    <p className="truncate font-semibold">{displayName}</p>
                    {msg.attachment_size ? (
                        <p
                            className={`text-[11px] ${
                                mine ? "text-white/75" : "text-text-muted"
                            }`}
                        >
                            {formatBytes(msg.attachment_size)}
                        </p>
                    ) : null}
                </div>
            </div>

            <div className="flex shrink-0 items-center gap-1">
                {isPdf && (
                    <a
                        href={msg.attachment_url}
                        target="_blank"
                        rel="noreferrer"
                        aria-label="Buka PDF"
                        className={`rounded-lg p-1.5 ${
                            mine ? "hover:bg-white/20" : "hover:bg-surface"
                        }`}
                    >
                        <ExternalLink className="h-3.5 w-3.5" />
                    </a>
                )}
                <a
                    href={`${msg.attachment_url}?download=1`}
                    aria-label="Unduh file"
                    className={`rounded-lg p-1.5 ${
                        mine ? "hover:bg-white/20" : "hover:bg-surface"
                    }`}
                >
                    <Download className="h-3.5 w-3.5" />
                </a>
            </div>
        </div>
    );
}

function CreateTaskModal({
    employees,
    currentUserId = null,
    categories,
    priorities,
    todayDate,
    canPin = true,
    onCreated,
    onClose,
}: {
    employees: QuickAssigneeOption[];
    currentUserId?: number | null;
    categories: Array<{ value: string; label: string }>;
    priorities: Array<{ value: TaskPriorityCode; label: string }>;
    todayDate: string;
    canPin?: boolean;
    onCreated: () => void;
    onClose: () => void;
}) {
    const form = useForm({
        title: "",
        description: "",
        recipient_ids: [] as number[],
        category: "operasional",
        priority: "normal" as TaskPriorityCode,
        task_date: todayDate,
        start_date: todayDate,
        end_date: todayDate,
        due_time: "17:00",
        is_pinned_note: canPin,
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
            due_time: showOptions ? data.due_time : "",
            task_date: showOptions ? data.start_date : todayDate,
            start_date: showOptions ? data.start_date : todayDate,
            end_date: showOptions ? data.end_date : todayDate,
        }));
        form.post("/tasks", {
            forceFormData: form.data.attachments.length > 0,
            onSuccess: () => {
                form.reset("title", "description", "attachments");
                if (modalFileRef.current) modalFileRef.current.value = "";
                onCreated();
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
                        currentUserId={currentUserId}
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
                            className="w-full rounded-xl border border-border-subtle px-3.5 py-2.5 text-xs outline-none focus:border-navy"
                        />
                        {noteError && (
                            <p className="mt-1 text-[11px] text-danger">
                                {noteError}
                            </p>
                        )}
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

                        {canPin && (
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
                                        Judul singkat, boleh dikosongkan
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
                                        placeholder="Otomatis dari baris pertama catatan"
                                        className="w-full rounded-xl border border-border-subtle bg-surface px-3 py-1.5 text-xs outline-none focus:border-navy"
                                    />
                                </div>
                                <div className="grid grid-cols-2 gap-2 sm:grid-cols-4">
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
                                            className="w-full rounded-xl border border-border-subtle bg-surface px-2.5 py-1.5 text-xs outline-none focus:border-navy"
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
                                            className="w-full rounded-xl border border-border-subtle bg-surface px-2.5 py-1.5 text-xs outline-none focus:border-navy"
                                        />
                                        {form.errors.end_date && (
                                            <p className="mt-1 text-[11px] text-rose-600">
                                                {form.errors.end_date}
                                            </p>
                                        )}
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
                                            className="w-full rounded-xl border border-border-subtle bg-surface px-2.5 py-1.5 text-xs outline-none focus:border-navy"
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
            />
        </SidePanel>
    );
}
