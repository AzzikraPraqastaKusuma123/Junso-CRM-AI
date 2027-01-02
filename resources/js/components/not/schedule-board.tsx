import { router } from "@inertiajs/react";
import {
    ArrowUpRight,
    CalendarClock,
    CalendarDays,
    ChartGantt,
    Check,
    ChevronDown,
    ChevronLeft,
    ChevronRight,
    ChevronUp,
    Clapperboard,
    Clock,
    ExternalLink,
    KeyRound,
    LayoutGrid,
    Lock,
    Paperclip,
    Pencil,
    Plus,
    Radio,
    UploadCloud,
} from "lucide-react";
import { useEffect, useMemo, useRef, useState } from "react";
import { requestAccess } from "@/components/activity-feed";
import { GroupRoomAvatar } from "@/components/not/group-room-avatar";
import { RecipientPicker } from "@/components/not/recipient-picker";
import { AssistantBotMessage } from "@/components/not/assistant-bot-message";
import { RichMessage } from "@/components/not/rich-message";
import { SidePanel } from "@/components/side-panel";
import type {
    QuickAssigneeOption,
    TaskPriorityCode,
    TaskStatusCode,
} from "@/types";

export type ScheduleAssistantReport = {
    id: number;
    task_id: number;
    date_wib: string;
    day_label: string;
    time_wib: string;
    kind: string;
    kind_label: string;
    title: string;
    body: string;
};

export type ScheduleTechnicalIssue = {
    id: number;
    task_id: number;
    date_wib: string;
    day_label: string;
    time_wib: string;
    sender_name: string;
    sender_role: string;
    sender_role_label: string;
    message: string;
    has_attachment: boolean;
    attachment_name: string | null;
};

export type ScheduleItem = {
    id: number;
    title: string;
    description?: string | null;
    status: TaskStatusCode;
    status_label: string;
    priority: TaskPriorityCode;
    category?: string;
    category_label: string;
    start_date: string;
    end_date: string;
    start_time?: string | null;
    due_time: string | null;
    assigned_to: number | null;
    assignee_name: string;
    recipient_ids?: number[];
    is_daily_routine?: boolean;
    creator_name: string;
    is_overdue: boolean;
    can_act: boolean;
    can_schedule: boolean;
};

export type ScheduleLiveItem = {
    id: string;
    source: "host_slot" | "live_schedule";
    date_wib: string;
    day_label: string;
    start_time: string;
    time_label: string;
    platform: string;
    lane_label: string;
    host_name: string;
    title: string;
    location: string | null;
    note: string | null;
    status: string;
    status_label: string;
    live_url: string | null;
};

export type ScheduleContentPlanItem = {
    id: number;
    title: string;
    creator_name: string;
    start_date: string;
    end_date: string;
    post_date: string | null;
    work_date: string | null;
    post_time: string | null;
    platforms: string[];
    content_type: string | null;
    status: string;
    approval_status: string | null;
    hook: string | null;
    caption: string | null;
    post_link: string | null;
    video_link: string | null;
    note: string | null;
};

export type ScheduleUploadItem = {
    id: string;
    source: "social_post" | "social_broadcast";
    date_wib: string;
    day_label: string;
    time_wib: string;
    platform: string;
    platform_label: string;
    format_label: string;
    title: string;
    caption: string | null;
    status: string;
    status_label: string;
    post_url: string | null;
    last_error: string | null;
};

export type SchedulePayload = {
    mode: "week" | "timeline";
    from: string;
    to: string;
    span: number;
    today: string;
    can_edit?: boolean;
    items: ScheduleItem[];
    live_schedules?: ScheduleLiveItem[];
    content_plans?: ScheduleContentPlanItem[];
    upload_schedules?: ScheduleUploadItem[];
    assistant_room_id?: number | null;
    assistant_reports?: ScheduleAssistantReport[];
    technical_room_id?: number | null;
    technical_issues?: ScheduleTechnicalIssue[];
};

// ---------------------------------------------------------------------------
// Tanggal & jam: dihitung sebagai kalender WIB dalam format YYYY-MM-DD / HH:mm.
// ---------------------------------------------------------------------------

const DAY_SHORT = ["Min", "Sen", "Sel", "Rab", "Kam", "Jum", "Sab"];
const DAY_LONG = [
    "Minggu",
    "Senin",
    "Selasa",
    "Rabu",
    "Kamis",
    "Jumat",
    "Sabtu",
];
const MONTH_SHORT = [
    "Jan",
    "Feb",
    "Mar",
    "Apr",
    "Mei",
    "Jun",
    "Jul",
    "Agu",
    "Sep",
    "Okt",
    "Nov",
    "Des",
];

function toDate(iso: string): Date {
    const [y, m, d] = iso.split("-").map(Number);
    return new Date(Date.UTC(y, m - 1, d));
}

function toIso(d: Date): string {
    return d.toISOString().slice(0, 10);
}

export function addDays(iso: string, n: number): string {
    const d = toDate(iso);
    d.setUTCDate(d.getUTCDate() + n);
    return toIso(d);
}

function diffDays(a: string, b: string): number {
    return Math.round((toDate(b).getTime() - toDate(a).getTime()) / 86_400_000);
}

function dayOfWeek(iso: string): number {
    return toDate(iso).getUTCDay();
}

export function formatDay(iso: string): string {
    const d = toDate(iso);
    return `${d.getUTCDate()} ${MONTH_SHORT[d.getUTCMonth()]}`;
}

export function formatRange(start: string, end: string): string {
    if (start === end) return formatDay(start);
    const a = toDate(start);
    const b = toDate(end);
    if (a.getUTCMonth() === b.getUTCMonth()) {
        return `${a.getUTCDate()} sampai ${b.getUTCDate()} ${MONTH_SHORT[b.getUTCMonth()]}`;
    }
    return `${formatDay(start)} sampai ${formatDay(end)}`;
}

function formatCompactRange(start: string, end: string): string {
    if (start === end) return formatDay(start);
    const a = toDate(start);
    const b = toDate(end);
    if (a.getUTCMonth() === b.getUTCMonth()) {
        return `${a.getUTCDate()}–${b.getUTCDate()} ${MONTH_SHORT[b.getUTCMonth()]}`;
    }
    return `${formatDay(start)} – ${formatDay(end)}`;
}

function formatClockDot(time?: string | null): string {
    if (!time) return "";
    return time.replace(":", ".");
}

function platformShortLabel(name: string): string {
    const low = name.toLowerCase();
    if (low === "instagram") return "IG";
    if (low === "facebook") return "FB";
    if (low === "tiktok") return "TikTok";
    if (low === "threads") return "Threads";
    if (low === "youtube") return "YT";
    return name;
}

export function formatTimeRange(
    startTime?: string | null,
    dueTime?: string | null,
): string | null {
    if (startTime && dueTime) return `${startTime}–${dueTime} WIB`;
    if (startTime) return `Mulai ${startTime} WIB`;
    if (dueTime) return `s/d ${dueTime} WIB`;
    return null;
}

// ---------------------------------------------------------------------------
// Warna status. Teks label selalu ikut tampil, jadi identitas tidak hanya warna.
// ---------------------------------------------------------------------------

const STATUS_BAR: Record<TaskStatusCode, string> = {
    pending: "bg-amber-50/90 border-amber-300/90 text-amber-950",
    in_progress: "bg-sky-50/90 border-sky-300/90 text-sky-950",
    submitted: "bg-indigo-50/95 border-indigo-300/90 text-indigo-950",
    completed: "bg-emerald-50/90 border-emerald-300/90 text-emerald-950",
    revision: "bg-rose-50/90 border-rose-300/90 text-rose-950",
};

const STATUS_SWATCH: Record<TaskStatusCode, string> = {
    pending: "bg-amber-500",
    in_progress: "bg-sky-500",
    submitted: "bg-indigo-500",
    completed: "bg-emerald-600",
    revision: "bg-rose-600",
};

const LEGEND: Array<{ status: TaskStatusCode; label: string }> = [
    { status: "pending", label: "Belum mulai" },
    { status: "in_progress", label: "Dikerjakan" },
    { status: "submitted", label: "Menunggu cek" },
    { status: "revision", label: "Revisi" },
    { status: "completed", label: "Selesai" },
];

function isDone(s: TaskStatusCode): boolean {
    return s === "completed" || s === "submitted";
}

// ---------------------------------------------------------------------------

type ModalState =
    | { kind: "create"; defaultDate: string }
    | { kind: "edit"; item: ScheduleItem }
    | null;

type FocusSection =
    | "all"
    | "tasks"
    | "live"
    | "content"
    | "upload"
    | "assistant"
    | "technical";
type AiCategoryFilter = "all" | "report" | "live" | "content" | "stock";
type UploadPlatformFilter =
    | "all"
    | "instagram"
    | "facebook"
    | "threads"
    | "tiktok";
type LayoutMode = "both" | "week" | "timeline";

export function ScheduleBoard({
    schedule,
    isOwner,
    employees = [],
    currentUserId = null,
    categories = [],
    priorities = [],
    onOpenTask,
    onSwitchMode,
}: {
    schedule: SchedulePayload;
    isOwner: boolean;
    employees?: QuickAssigneeOption[];
    currentUserId?: number | null;
    categories?: Array<{ value: string; label: string }>;
    priorities?: Array<{ value: TaskPriorityCode; label: string }>;
    onOpenTask: (taskId: number, messageId?: number | null) => void;
    onSwitchMode?: (
        next: "chat" | "week" | "timeline" | "live" | "content" | "upload",
    ) => void;
}) {
    const [modal, setModal] = useState<ModalState>(null);
    const [layout, setLayout] = useState<LayoutMode>(() =>
        schedule.mode === "timeline" ? "timeline" : "both",
    );
    useEffect(() => {
        if (schedule.mode === "timeline") {
            setLayout("timeline");
        }
    }, [schedule.mode]);
    const [focusSection, setFocusSection] = useState<FocusSection>("all");
    const [aiCategory, setAiCategory] = useState<AiCategoryFilter>("all");
    const [uploadPlatform, setUploadPlatform] =
        useState<UploadPlatformFilter>("all");
    const [detail, setDetail] = useState<DayDetailModal>(null);
    const [completingId, setCompletingId] = useState<number | null>(null);
    const canEdit = schedule.can_edit ?? isOwner;

    const liveSchedules = schedule.live_schedules ?? [];
    const contentPlans = schedule.content_plans ?? [];
    const uploadSchedules = schedule.upload_schedules ?? [];
    const assistantReports = schedule.assistant_reports ?? [];
    const technicalIssues = schedule.technical_issues ?? [];

    const filteredAiReports = useMemo(() => {
        if (aiCategory === "all") return assistantReports;
        if (aiCategory === "report") {
            return assistantReports.filter(
                (r) => r.kind === "daily_report" || r.kind === "evening_recap",
            );
        }
        return assistantReports.filter((r) => r.kind === aiCategory);
    }, [assistantReports, aiCategory]);

    const filteredUploads = useMemo(() => {
        if (uploadPlatform === "all") return uploadSchedules;
        return uploadSchedules.filter(
            (u) => u.platform.toLowerCase() === uploadPlatform,
        );
    }, [uploadSchedules, uploadPlatform]);

    const go = (patch: Record<string, string | number>) => {
        router.get(
            "/tasks",
            {
                mode: schedule.mode,
                from: schedule.from,
                span: schedule.span,
                ...patch,
            },
            { preserveState: true, preserveScroll: true, replace: true },
        );
    };

    const step =
        layout === "timeline"
            ? Math.max(7, schedule.span >= 28 ? 28 : schedule.span)
            : 7;

    const toggleDone = (item: ScheduleItem) => {
        if (!item.can_act || isDone(item.status) || completingId === item.id) return;
        router.patch(
            `/tasks/${item.id}/status`,
            { status: isOwner ? "completed" : "submitted" },
            {
                preserveScroll: true,
                preserveState: true,
                onStart: () => setCompletingId(item.id),
                onFinish: () => setCompletingId(null),
            },
        );
    };

    const defaultCreateDate =
        schedule.today >= schedule.from && schedule.today <= schedule.to
            ? schedule.today
            : schedule.from;

    const showTasks = focusSection === "all" || focusSection === "tasks";
    const showLive = focusSection === "all" || focusSection === "live";
    const showContent = focusSection === "all" || focusSection === "content";
    const showUpload = focusSection === "all" || focusSection === "upload";
    const showAssistant =
        focusSection === "all" || focusSection === "assistant";
    const showTechnical =
        focusSection === "all" || focusSection === "technical";
    const totalAll =
        schedule.items.length +
        liveSchedules.length +
        contentPlans.length +
        uploadSchedules.length +
        assistantReports.length +
        technicalIssues.length;

    const weekEndIso = addDays(schedule.from, 6);
    const activeRangeLabel =
        layout === "week"
            ? `${formatCompactRange(schedule.from, weekEndIso)} ${toDate(weekEndIso).getUTCFullYear()}`
            : `${formatCompactRange(schedule.from, schedule.to)} ${toDate(schedule.to).getUTCFullYear()}`;
    const coreWorkCount =
        schedule.items.length +
        liveSchedules.length +
        contentPlans.length +
        uploadSchedules.length;

    return (
        <div className="flex min-h-0 flex-1 flex-col bg-surface-muted/40">
            {/* Baris 1: Navigasi tanggal, sakelar tampilan, rentang, dan tombol utama */}
            <div className="flex flex-wrap items-center justify-between gap-2.5 border-b border-border-subtle bg-surface px-3 py-2.5 sm:px-4">
                <div className="flex flex-wrap items-center gap-2">
                    <div className="inline-flex items-center overflow-hidden rounded-lg border border-border-subtle bg-surface">
                        <button
                            type="button"
                            onClick={() =>
                                go({ from: addDays(schedule.from, -step) })
                            }
                            aria-label="Sebelumnya"
                            className="inline-flex h-8 w-8 items-center justify-center text-text-muted transition-colors hover:bg-surface-muted hover:text-navy"
                        >
                            <ChevronLeft className="h-4 w-4" />
                        </button>
                        <button
                            type="button"
                            onClick={() => go({ from: schedule.today })}
                            className="h-8 border-x border-border-subtle px-2.5 text-[12px] font-medium text-text-primary transition-colors hover:bg-surface-muted"
                        >
                            Minggu ini
                        </button>
                        <button
                            type="button"
                            onClick={() =>
                                go({ from: addDays(schedule.from, step) })
                            }
                            aria-label="Berikutnya"
                            className="inline-flex h-8 w-8 items-center justify-center text-text-muted transition-colors hover:bg-surface-muted hover:text-navy"
                        >
                            <ChevronRight className="h-4 w-4" />
                        </button>
                    </div>
                    <h2 className="text-[14px] font-semibold tracking-tight text-text-primary tabular-nums">
                        {activeRangeLabel}
                    </h2>
                </div>

                <div className="flex flex-wrap items-center gap-2">
                    {/* Sakelar 3 tampilan: Gabung, 7 Hari, Timeline */}
                    <div
                        role="group"
                        aria-label="Mode tampilan Not Timeline"
                        className="inline-flex rounded-lg border border-border-subtle bg-surface-muted/80 p-0.5"
                    >
                        {(
                            [
                                {
                                    v: "both",
                                    l: "Gabung",
                                    icon: LayoutGrid,
                                },
                                {
                                    v: "week",
                                    l: "7 Hari",
                                    icon: CalendarDays,
                                },
                                {
                                    v: "timeline",
                                    l: "Timeline",
                                    icon: ChartGantt,
                                },
                            ] as const
                        ).map((opt) => {
                            const Icon = opt.icon;
                            const active = layout === opt.v;
                            return (
                                <button
                                    key={opt.v}
                                    type="button"
                                    onClick={() => setLayout(opt.v)}
                                    className={`inline-flex h-7 items-center gap-1.5 rounded-md px-2.5 text-[12px] transition-colors ${
                                        active
                                            ? "bg-surface font-semibold text-navy ring-1 ring-border-subtle"
                                            : "font-medium text-text-muted hover:text-text-primary"
                                    }`}
                                >
                                    <Icon className="h-3.5 w-3.5" />
                                    <span>{opt.l}</span>
                                </button>
                            );
                        })}
                    </div>

                    {(layout === "both" || layout === "timeline") && (
                        <div className="inline-flex rounded-lg border border-border-subtle bg-surface-muted/80 p-0.5">
                            {[
                                { v: 7, l: "1 minggu", short: "1 Mg" },
                                { v: 14, l: "2 minggu", short: "2 Mg" },
                                { v: 31, l: "1 bulan", short: "1 Bln" },
                            ].map((o) => (
                                <button
                                    key={o.v}
                                    type="button"
                                    onClick={() => go({ span: o.v })}
                                    className={`h-7 rounded-md px-2.5 text-[12px] transition-colors ${
                                        schedule.span === o.v
                                            ? "bg-surface font-semibold text-navy ring-1 ring-border-subtle"
                                            : "font-medium text-text-muted hover:text-text-primary"
                                    }`}
                                >
                                    <span className="sm:hidden">{o.short}</span>
                                    <span className="hidden sm:inline">
                                        {o.l}
                                    </span>
                                </button>
                            ))}
                        </div>
                    )}

                    {canEdit ? (
                        <button
                            type="button"
                            onClick={() =>
                                setModal({
                                    kind: "create",
                                    defaultDate: defaultCreateDate,
                                })
                            }
                            className="inline-flex h-8 items-center gap-1.5 rounded-lg bg-navy px-3 text-[12px] font-semibold text-white transition-colors hover:bg-navy-hover"
                        >
                            <Plus className="h-3.5 w-3.5" />
                            <span>Input Jadwal</span>
                        </button>
                    ) : (
                        <div className="flex items-center gap-1.5">
                            <span className="inline-flex h-8 items-center gap-1 rounded-lg bg-surface-muted px-2.5 text-[11.5px] font-medium text-text-muted">
                                <Lock className="h-3 w-3" />
                                Lihat saja
                            </span>
                            <button
                                type="button"
                                onClick={() => requestAccess("schedule.manage")}
                                className="inline-flex h-8 items-center gap-1.5 rounded-lg border border-border-subtle bg-surface px-2.5 text-[12px] font-semibold text-text-primary transition-colors hover:border-navy/35 hover:bg-surface-muted"
                            >
                                <KeyRound className="h-3.5 w-3.5" />
                                <span>Minta akses</span>
                            </button>
                        </div>
                    )}
                </div>
            </div>

            {/* Baris 2: Filter satu baris rapi (Jadwal Kerja + Aktivitas Grup) & pintasan grup */}
            <div className="flex items-center justify-between gap-3 border-b border-border-subtle bg-surface-muted/40 px-3 py-1.5 sm:px-4">
                <div className="no-scrollbar flex min-w-0 flex-1 items-center gap-1 overflow-x-auto py-0.5">
                    {(
                        [
                            {
                                key: "all",
                                label: "Semua",
                                count: totalAll,
                                dot: null,
                            },
                            {
                                key: "tasks",
                                label: "Tugas",
                                count: schedule.items.length,
                                dot: "bg-navy",
                            },
                            {
                                key: "live",
                                label: "Jadwal LIVE",
                                count: liveSchedules.length,
                                dot: "bg-rose-500",
                            },
                            {
                                key: "content",
                                label: "Konten",
                                count: contentPlans.length,
                                dot: "bg-violet-600",
                            },
                            {
                                key: "upload",
                                label: "Upload",
                                title: "Upload Meta dan TikTok",
                                count: uploadSchedules.length,
                                dot: "bg-emerald-600",
                            },
                        ] as ReadonlyArray<{
                            key: FocusSection;
                            label: string;
                            title?: string;
                            count: number;
                            dot: string | null;
                        }>
                    ).map((tab) => {
                        const active = focusSection === tab.key;
                        return (
                            <button
                                key={tab.key}
                                type="button"
                                title={tab.title ?? tab.label}
                                onClick={() => setFocusSection(tab.key)}
                                className={`inline-flex h-7 shrink-0 items-center gap-1.5 rounded-lg border px-2.5 text-[12px] transition-colors ${
                                    active
                                        ? "border-navy bg-navy font-semibold text-white"
                                        : "border-transparent bg-transparent font-medium text-text-secondary hover:border-border-subtle hover:bg-surface hover:text-text-primary"
                                }`}
                            >
                                {tab.dot && (
                                    <span
                                        className={`h-1.5 w-1.5 rounded-full ${active ? "bg-white/80" : tab.dot}`}
                                    />
                                )}
                                <span>{tab.label}</span>
                                <span
                                    className={`text-[11px] tabular-nums ${
                                        active
                                            ? "text-white/80"
                                            : "text-text-muted"
                                    }`}
                                >
                                    {tab.count}
                                </span>
                            </button>
                        );
                    })}

                    <span
                        aria-hidden="true"
                        className="mx-1 h-4 w-px shrink-0 bg-border-subtle"
                    />

                    {(
                        [
                            {
                                key: "assistant",
                                label: "Asisten Junso",
                                count: assistantReports.length,
                                dot: "bg-indigo-500",
                            },
                            {
                                key: "technical",
                                label: "Masalah Teknis",
                                count: technicalIssues.length,
                                dot: "bg-teal-600",
                            },
                        ] as ReadonlyArray<{
                            key: FocusSection;
                            label: string;
                            count: number;
                            dot: string;
                        }>
                    ).map((tab) => {
                        const active = focusSection === tab.key;
                        return (
                            <button
                                key={tab.key}
                                type="button"
                                onClick={() => setFocusSection(tab.key)}
                                className={`inline-flex h-7 shrink-0 items-center gap-1.5 rounded-lg border px-2.5 text-[12px] transition-colors ${
                                    active
                                        ? "border-navy bg-navy font-semibold text-white"
                                        : "border-transparent bg-transparent font-medium text-text-secondary hover:border-border-subtle hover:bg-surface hover:text-text-primary"
                                }`}
                            >
                                <span
                                    className={`h-1.5 w-1.5 rounded-full ${active ? "bg-white/80" : tab.dot}`}
                                />
                                <span>{tab.label}</span>
                                <span
                                    className={`text-[11px] tabular-nums ${
                                        active
                                            ? "text-white/80"
                                            : "text-text-muted"
                                    }`}
                                >
                                    {tab.count}
                                </span>
                            </button>
                        );
                    })}

                    {focusSection === "upload" &&
                        uploadSchedules.length > 0 && (
                            <div className="ml-1 flex shrink-0 items-center gap-1 border-l border-border-subtle pl-2">
                                {(
                                    [
                                        { k: "all", l: "Semua" },
                                        { k: "instagram", l: "Instagram" },
                                        { k: "facebook", l: "Facebook" },
                                        { k: "threads", l: "Threads" },
                                        { k: "tiktok", l: "TikTok" },
                                    ] as const
                                ).map((p) => (
                                    <button
                                        key={p.k}
                                        type="button"
                                        onClick={() => setUploadPlatform(p.k)}
                                        className={`h-6 shrink-0 rounded-md px-2 text-[11px] font-medium transition-colors ${
                                            uploadPlatform === p.k
                                                ? "bg-indigo-50 text-navy ring-1 ring-navy/25"
                                                : "bg-surface text-text-muted ring-1 ring-border-subtle hover:text-text-primary"
                                        }`}
                                    >
                                        {p.l}
                                    </button>
                                ))}
                            </div>
                        )}

                    {focusSection === "assistant" &&
                        assistantReports.length > 0 && (
                            <div className="ml-1 flex shrink-0 items-center gap-1 border-l border-border-subtle pl-2">
                                {(
                                    [
                                        { k: "all", l: "Semua" },
                                        { k: "report", l: "Laporan" },
                                        { k: "live", l: "LIVE" },
                                        { k: "content", l: "Konten" },
                                        { k: "stock", l: "Stok" },
                                    ] as const
                                ).map((c) => (
                                    <button
                                        key={c.k}
                                        type="button"
                                        onClick={() => setAiCategory(c.k)}
                                        className={`h-6 shrink-0 rounded-md px-2 text-[11px] font-medium transition-colors ${
                                            aiCategory === c.k
                                                ? "bg-indigo-50 text-navy ring-1 ring-navy/25"
                                                : "bg-surface text-text-muted ring-1 ring-border-subtle hover:text-text-primary"
                                        }`}
                                    >
                                        {c.l}
                                    </button>
                                ))}
                            </div>
                        )}

                    {/* Pintasan grup pada layar sempit agar selalu mudah dijangkau */}
                    <div className="ml-1 flex shrink-0 items-center gap-1 border-l border-border-subtle pl-2 lg:hidden">
                        {schedule.assistant_room_id && (
                            <button
                                type="button"
                                onClick={() =>
                                    onOpenTask(schedule.assistant_room_id!)
                                }
                                className="inline-flex h-7 items-center gap-1 rounded-lg border border-border-subtle bg-surface px-2 text-[11px] font-medium text-text-secondary"
                            >
                                <GroupRoomAvatar
                                    type="daily_assistant"
                                    size={14}
                                />
                                <span>Grup Asisten</span>
                                <ArrowUpRight className="h-3 w-3 opacity-60" />
                            </button>
                        )}
                        {schedule.technical_room_id && (
                            <button
                                type="button"
                                onClick={() =>
                                    onOpenTask(schedule.technical_room_id!)
                                }
                                className="inline-flex h-7 items-center gap-1 rounded-lg border border-border-subtle bg-surface px-2 text-[11px] font-medium text-text-secondary"
                            >
                                <GroupRoomAvatar
                                    type="tech_support"
                                    size={14}
                                />
                                <span>Grup Teknis</span>
                                <ArrowUpRight className="h-3 w-3 opacity-60" />
                            </button>
                        )}
                    </div>
                </div>

                {/* Pintasan grup pada desktop: sejajar rapi di kanan */}
                <div className="hidden shrink-0 items-center gap-1.5 lg:flex">
                    {schedule.assistant_room_id && (
                        <button
                            type="button"
                            onClick={() =>
                                onOpenTask(schedule.assistant_room_id!)
                            }
                            title="Buka ruang obrolan Asisten Junso"
                            className="inline-flex h-7 items-center gap-1.5 rounded-lg border border-border-subtle bg-surface px-2.5 text-[11.5px] font-medium text-text-secondary transition-colors hover:border-navy/35 hover:text-navy"
                        >
                            <GroupRoomAvatar
                                type="daily_assistant"
                                size={15}
                            />
                            <span>Asisten Junso</span>
                            <ArrowUpRight className="h-3 w-3 text-text-muted" />
                        </button>
                    )}
                    {schedule.technical_room_id && (
                        <button
                            type="button"
                            onClick={() =>
                                onOpenTask(schedule.technical_room_id!)
                            }
                            title="Buka ruang obrolan Masalah Teknis"
                            className="inline-flex h-7 items-center gap-1.5 rounded-lg border border-border-subtle bg-surface px-2.5 text-[11.5px] font-medium text-text-secondary transition-colors hover:border-teal-600/40 hover:text-teal-800"
                        >
                            <GroupRoomAvatar type="tech_support" size={15} />
                            <span>Masalah Teknis</span>
                            <ArrowUpRight className="h-3 w-3 text-text-muted" />
                        </button>
                    )}
                </div>
            </div>

            {layout === "both" ? (
                <div className="flex min-h-0 flex-1 flex-col gap-4 overflow-y-auto p-3 sm:p-4">
                    {/* Bagian 1: Kalender 7 Hari */}
                    <section className="overflow-hidden rounded-[10px] border border-border-subtle bg-surface">
                        <div className="flex flex-wrap items-center justify-between gap-2 border-b border-border-subtle px-3.5 py-2.5 sm:px-4">
                            <div className="flex flex-wrap items-center gap-2">
                                <h3 className="text-[13px] font-semibold text-text-primary">
                                    Kalender 7 Hari
                                </h3>
                                <span className="text-[12px] text-text-muted tabular-nums">
                                    {formatCompactRange(
                                        schedule.from,
                                        weekEndIso,
                                    )}
                                </span>
                                {focusSection === "all" && (
                                    <span className="hidden text-[11.5px] text-text-muted sm:inline">
                                        {coreWorkCount} jadwal kerja
                                    </span>
                                )}
                            </div>
                            <button
                                type="button"
                                onClick={() => setLayout("week")}
                                className="inline-flex h-7 items-center gap-1 rounded-lg border border-border-subtle bg-surface px-2.5 text-[11.5px] font-medium text-text-secondary transition-colors hover:border-navy/35 hover:text-navy"
                            >
                                <span>Fokus 7 Hari</span>
                                <ArrowUpRight className="h-3 w-3" />
                            </button>
                        </div>
                        <WeekView
                            embedded
                            schedule={schedule}
                            canEdit={canEdit}
                            focusSection={focusSection}
                            showTasks={showTasks}
                            showLive={showLive}
                            showContent={showContent}
                            showUpload={showUpload}
                            showAssistant={showAssistant}
                            showTechnical={showTechnical}
                            liveSchedules={liveSchedules}
                            contentPlans={contentPlans}
                            uploadSchedules={filteredUploads}
                            assistantReports={filteredAiReports}
                            technicalIssues={technicalIssues}
                            onOpenTask={onOpenTask}
                            onOpenDetail={setDetail}
                            onToggleDone={toggleDone}
                            onCreateForDay={(day) =>
                                setModal({ kind: "create", defaultDate: day })
                            }
                            onEdit={(item) => setModal({ kind: "edit", item })}
                        />
                    </section>

                    {/* Bagian 2: Lini Masa Terpadu (Gantt) */}
                    <section className="overflow-hidden rounded-[10px] border border-border-subtle bg-surface">
                        <div className="flex flex-wrap items-center justify-between gap-2 border-b border-border-subtle px-3.5 py-2.5 sm:px-4">
                            <div className="flex flex-wrap items-center gap-2">
                                <h3 className="text-[13px] font-semibold text-text-primary">
                                    Lini Masa
                                </h3>
                                <span className="text-[12px] text-text-muted">
                                    {schedule.span === 7
                                        ? "1 minggu"
                                        : schedule.span === 14
                                          ? "2 minggu"
                                          : "1 bulan"}
                                </span>
                            </div>
                            <div className="flex items-center gap-3">
                                {showTasks && schedule.items.length > 0 && (
                                    <Legend />
                                )}
                                <button
                                    type="button"
                                    onClick={() => setLayout("timeline")}
                                    className="inline-flex h-7 items-center gap-1 rounded-lg border border-border-subtle bg-surface px-2.5 text-[11.5px] font-medium text-text-secondary transition-colors hover:border-navy/35 hover:text-navy"
                                >
                                    <span>Fokus Timeline</span>
                                    <ArrowUpRight className="h-3 w-3" />
                                </button>
                            </div>
                        </div>
                        <TimelineView
                            embedded
                            schedule={schedule}
                            canEdit={canEdit}
                            focusSection={focusSection}
                            showTasks={showTasks}
                            showLive={showLive}
                            showContent={showContent}
                            showUpload={showUpload}
                            showAssistant={showAssistant}
                            showTechnical={showTechnical}
                            liveSchedules={liveSchedules}
                            contentPlans={contentPlans}
                            uploadSchedules={filteredUploads}
                            assistantReports={filteredAiReports}
                            technicalIssues={technicalIssues}
                            onOpenTask={onOpenTask}
                            onOpenDetail={setDetail}
                            onCreate={() =>
                                setModal({
                                    kind: "create",
                                    defaultDate: defaultCreateDate,
                                })
                            }
                            onEdit={(item) => setModal({ kind: "edit", item })}
                        />
                    </section>
                </div>
            ) : layout === "week" ? (
                <WeekView
                    schedule={schedule}
                    canEdit={canEdit}
                    focusSection={focusSection}
                    showTasks={showTasks}
                    showLive={showLive}
                    showContent={showContent}
                    showUpload={showUpload}
                    showAssistant={showAssistant}
                    showTechnical={showTechnical}
                    liveSchedules={liveSchedules}
                    contentPlans={contentPlans}
                    uploadSchedules={filteredUploads}
                    assistantReports={filteredAiReports}
                    technicalIssues={technicalIssues}
                    onOpenTask={onOpenTask}
                    onOpenDetail={setDetail}
                    onToggleDone={toggleDone}
                    onCreateForDay={(day) =>
                        setModal({ kind: "create", defaultDate: day })
                    }
                    onEdit={(item) => setModal({ kind: "edit", item })}
                />
            ) : (
                <div className="flex min-h-0 flex-1 flex-col overflow-hidden bg-surface">
                    {showTasks && schedule.items.length > 0 && (
                        <div className="hidden items-center justify-end border-b border-border-subtle bg-surface-muted/30 px-4 py-1.5 xl:flex">
                            <Legend />
                        </div>
                    )}
                    <TimelineView
                        schedule={schedule}
                        canEdit={canEdit}
                        focusSection={focusSection}
                        showTasks={showTasks}
                        showLive={showLive}
                        showContent={showContent}
                        showUpload={showUpload}
                        showAssistant={showAssistant}
                        showTechnical={showTechnical}
                        liveSchedules={liveSchedules}
                        contentPlans={contentPlans}
                        uploadSchedules={filteredUploads}
                        assistantReports={filteredAiReports}
                        technicalIssues={technicalIssues}
                        onOpenTask={onOpenTask}
                        onOpenDetail={setDetail}
                        onCreate={() =>
                            setModal({
                                kind: "create",
                                defaultDate: defaultCreateDate,
                            })
                        }
                        onEdit={(item) => setModal({ kind: "edit", item })}
                    />
                </div>
            )}

            {/* Panel detail bersama saat laporan Asisten Junso atau Masalah Teknis diklik dari Minggu Ini maupun Timeline */}
            {detail?.kind === "assistant" && (
                <SidePanel
                    title={detail.item.title}
                    description={`Grup Asisten Junso · ${detail.item.day_label} · ${detail.item.time_wib} WIB`}
                    onClose={() => setDetail(null)}
                    width="30rem"
                >
                    <div className="space-y-4">
                        <div className="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-border-subtle bg-surface-muted/40 px-3.5 py-2.5">
                            <div className="flex items-center gap-2.5">
                                <GroupRoomAvatar
                                    type="daily_assistant"
                                    size={32}
                                />
                                <div>
                                    <p className="text-xs font-semibold text-text-primary">
                                        Asisten Junso
                                    </p>
                                    <p className="text-[11px] text-text-muted">
                                        {detail.item.day_label} ·{" "}
                                        {detail.item.time_wib} WIB
                                    </p>
                                </div>
                            </div>
                            <span
                                className={`inline-flex items-center rounded-md border px-2 py-0.5 text-[11px] font-semibold ${assistantKindBadge(detail.item.kind)}`}
                            >
                                {detail.item.kind_label}
                            </span>
                        </div>

                        <div className="rounded-xl border border-border-subtle bg-surface p-4">
                            <AssistantBotMessage
                                text={detail.item.body}
                                collapseAfter={0}
                            />
                        </div>

                        <div className="flex justify-end">
                            <button
                                type="button"
                                onClick={() => {
                                    const target = detail.item;
                                    setDetail(null);
                                    onOpenTask(target.task_id, target.id);
                                }}
                                className="inline-flex h-9 items-center gap-1.5 rounded-xl bg-navy px-4 text-xs font-semibold text-white transition-colors hover:bg-navy-hover"
                            >
                                <span>Buka di Grup Asisten Junso</span>
                                <ArrowUpRight className="h-3.5 w-3.5" />
                            </button>
                        </div>
                    </div>
                </SidePanel>
            )}

            {detail?.kind === "technical" && (
                <SidePanel
                    title={`Masalah Teknis · ${detail.item.sender_name}`}
                    description={`Grup Masalah Teknis · ${detail.item.day_label} · ${detail.item.time_wib} WIB`}
                    onClose={() => setDetail(null)}
                    width="30rem"
                >
                    <div className="space-y-4">
                        <div className="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-teal-200/80 bg-teal-50/45 px-3.5 py-2.5">
                            <div className="flex items-center gap-2.5">
                                <GroupRoomAvatar
                                    type="tech_support"
                                    size={32}
                                />
                                <div>
                                    <div className="flex items-center gap-1.5">
                                        <p className="text-xs font-semibold text-text-primary">
                                            {detail.item.sender_name}
                                        </p>
                                        <span
                                            className={`rounded border px-1.5 py-px text-[10px] font-semibold ${techRoleBadge(detail.item.sender_role)}`}
                                        >
                                            {detail.item.sender_role_label}
                                        </span>
                                    </div>
                                    <p className="text-[11px] text-text-muted">
                                        {detail.item.day_label} ·{" "}
                                        {detail.item.time_wib} WIB
                                    </p>
                                </div>
                            </div>
                        </div>

                        <div className="rounded-xl border border-border-subtle bg-surface p-4">
                            <RichMessage
                                text={detail.item.message}
                                collapseAfter={60}
                                className="text-[13px] leading-relaxed text-text-primary"
                            />
                            {detail.item.has_attachment && (
                                <div className="mt-3 inline-flex items-center gap-1.5 rounded-lg border border-border-subtle bg-surface-muted/60 px-2.5 py-1 text-xs text-text-secondary">
                                    <Paperclip className="h-3.5 w-3.5" />
                                    <span>
                                        {detail.item.attachment_name ||
                                            "Lampiran file"}
                                    </span>
                                </div>
                            )}
                        </div>

                        <div className="flex justify-end">
                            <button
                                type="button"
                                onClick={() => {
                                    const target = detail.item;
                                    setDetail(null);
                                    onOpenTask(target.task_id, target.id);
                                }}
                                className="inline-flex h-9 items-center gap-1.5 rounded-xl bg-navy px-4 text-xs font-semibold text-white transition-colors hover:bg-navy-hover"
                            >
                                <span>Buka di Grup Masalah Teknis</span>
                                <ArrowUpRight className="h-3.5 w-3.5" />
                            </button>
                        </div>
                    </div>
                </SidePanel>
            )}

            {detail?.kind === "live" && (
                <SidePanel
                    title={detail.item.title}
                    description={`Jadwal LIVE · ${detail.item.day_label} · ${detail.item.time_label}`}
                    onClose={() => setDetail(null)}
                    width="30rem"
                >
                    <div className="space-y-4">
                        <div className="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-rose-200/80 bg-rose-50/45 px-3.5 py-2.5">
                            <div className="flex items-center gap-2.5">
                                <span className="inline-flex h-8 w-8 items-center justify-center rounded-xl bg-rose-600 text-white">
                                    <Radio className="h-4 w-4" />
                                </span>
                                <div>
                                    <p className="text-xs font-semibold text-text-primary">
                                        {detail.item.host_name}
                                    </p>
                                    <p className="text-[11px] text-text-muted">
                                        {detail.item.lane_label} ·{" "}
                                        {detail.item.time_label}
                                    </p>
                                </div>
                            </div>
                            <span className="inline-flex items-center rounded-md border border-rose-200 bg-white px-2 py-0.5 text-[11px] font-semibold text-rose-700">
                                {detail.item.status_label}
                            </span>
                        </div>

                        <div className="space-y-2 rounded-xl border border-border-subtle bg-surface p-4 text-xs">
                            <div className="flex items-center justify-between gap-2">
                                <span className="text-text-muted">Tanggal</span>
                                <span className="font-semibold text-text-primary">
                                    {detail.item.day_label} ({detail.item.date_wib})
                                </span>
                            </div>
                            <div className="flex items-center justify-between gap-2">
                                <span className="text-text-muted">Jam Tayang</span>
                                <span className="font-semibold text-text-primary tabular-nums">
                                    {detail.item.time_label}
                                </span>
                            </div>
                            {detail.item.location && (
                                <div className="flex items-center justify-between gap-2">
                                    <span className="text-text-muted">Lokasi</span>
                                    <span className="font-semibold text-text-primary">
                                        {detail.item.location}
                                    </span>
                                </div>
                            )}
                            {detail.item.note && (
                                <div className="border-t border-border-subtle/70 pt-2">
                                    <p className="text-[11px] text-text-muted">
                                        Catatan
                                    </p>
                                    <p className="mt-0.5 leading-relaxed text-text-primary">
                                        {detail.item.note}
                                    </p>
                                </div>
                            )}
                        </div>

                        <div className="flex flex-wrap items-center justify-end gap-2">
                            {detail.item.live_url && (
                                <a
                                    href={detail.item.live_url}
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    className="inline-flex h-9 items-center gap-1.5 rounded-xl border border-border-subtle bg-surface px-3.5 text-xs font-semibold text-text-primary transition-colors hover:border-navy/35 hover:text-navy"
                                >
                                    <span>Buka Link LIVE</span>
                                    <ExternalLink className="h-3.5 w-3.5" />
                                </a>
                            )}
                            {onSwitchMode && (
                                <button
                                    type="button"
                                    onClick={() => {
                                        setDetail(null);
                                        onSwitchMode("live");
                                    }}
                                    className="inline-flex h-9 items-center gap-1.5 rounded-xl bg-navy px-4 text-xs font-semibold text-white transition-colors hover:bg-navy-hover"
                                >
                                    <span>Buka Tab Jadwal Live</span>
                                    <ArrowUpRight className="h-3.5 w-3.5" />
                                </button>
                            )}
                        </div>
                    </div>
                </SidePanel>
            )}

            {detail?.kind === "content" && (
                <SidePanel
                    title={detail.item.title}
                    description={`Jadwal Konten · Kreator: ${detail.item.creator_name}`}
                    onClose={() => setDetail(null)}
                    width="30rem"
                >
                    <div className="space-y-4">
                        <div className="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-violet-200/80 bg-violet-50/45 px-3.5 py-2.5">
                            <div className="flex items-center gap-2.5">
                                <span className="inline-flex h-8 w-8 items-center justify-center rounded-xl bg-violet-700 text-white">
                                    <Clapperboard className="h-4 w-4" />
                                </span>
                                <div>
                                    <p className="text-xs font-semibold text-text-primary">
                                        {detail.item.creator_name}
                                    </p>
                                    <p className="text-[11px] text-text-muted">
                                        {formatRange(
                                            detail.item.start_date,
                                            detail.item.end_date,
                                        )}
                                        {detail.item.post_time
                                            ? ` · ${detail.item.post_time} WIB`
                                            : ""}
                                    </p>
                                </div>
                            </div>
                            <div className="flex flex-wrap items-center gap-1">
                                <span className="inline-flex items-center rounded-md border border-violet-200 bg-white px-2 py-0.5 text-[10.5px] font-semibold text-violet-800">
                                    {detail.item.status}
                                </span>
                                {detail.item.approval_status && (
                                    <span
                                        className={`inline-flex items-center rounded-md border px-2 py-0.5 text-[10.5px] font-semibold ${
                                            detail.item.approval_status ===
                                            "APPROVED"
                                                ? "border-emerald-200 bg-emerald-50 text-emerald-800"
                                                : "border-amber-200 bg-amber-50 text-amber-800"
                                        }`}
                                    >
                                        {detail.item.approval_status}
                                    </span>
                                )}
                            </div>
                        </div>

                        <div className="space-y-2.5 rounded-xl border border-border-subtle bg-surface p-4 text-xs">
                            {detail.item.platforms.length > 0 && (
                                <div className="flex flex-wrap items-center gap-1.5">
                                    {detail.item.platforms.map((pf) => (
                                        <span
                                            key={pf}
                                            className="rounded-md border border-border-subtle bg-surface-muted px-2 py-0.5 text-[10.5px] font-semibold text-text-secondary"
                                        >
                                            {pf}
                                        </span>
                                    ))}
                                    {detail.item.content_type && (
                                        <span className="rounded-md border border-indigo-200 bg-indigo-50 px-2 py-0.5 text-[10.5px] font-semibold text-navy">
                                            {detail.item.content_type}
                                        </span>
                                    )}
                                </div>
                            )}
                            {detail.item.hook && (
                                <div>
                                    <p className="text-[11px] font-medium text-text-muted">
                                        Hook
                                    </p>
                                    <p className="mt-0.5 leading-relaxed text-text-primary">
                                        {detail.item.hook}
                                    </p>
                                </div>
                            )}
                            {detail.item.caption && (
                                <div>
                                    <p className="text-[11px] font-medium text-text-muted">
                                        Caption
                                    </p>
                                    <p className="mt-0.5 whitespace-pre-line leading-relaxed text-text-primary">
                                        {detail.item.caption}
                                    </p>
                                </div>
                            )}
                            {detail.item.note && (
                                <div>
                                    <p className="text-[11px] font-medium text-text-muted">
                                        Catatan
                                    </p>
                                    <p className="mt-0.5 leading-relaxed text-text-secondary">
                                        {detail.item.note}
                                    </p>
                                </div>
                            )}
                        </div>

                        <div className="flex flex-wrap items-center justify-end gap-2">
                            {detail.item.post_link && (
                                <a
                                    href={detail.item.post_link}
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    className="inline-flex h-9 items-center gap-1.5 rounded-xl border border-border-subtle bg-surface px-3.5 text-xs font-semibold text-text-primary transition-colors hover:border-navy/35 hover:text-navy"
                                >
                                    <span>Link Postingan</span>
                                    <ExternalLink className="h-3.5 w-3.5" />
                                </a>
                            )}
                            {onSwitchMode && (
                                <button
                                    type="button"
                                    onClick={() => {
                                        setDetail(null);
                                        onSwitchMode("content");
                                    }}
                                    className="inline-flex h-9 items-center gap-1.5 rounded-xl bg-navy px-4 text-xs font-semibold text-white transition-colors hover:bg-navy-hover"
                                >
                                    <span>Buka Tab Jadwal Konten</span>
                                    <ArrowUpRight className="h-3.5 w-3.5" />
                                </button>
                            )}
                        </div>
                    </div>
                </SidePanel>
            )}

            {detail?.kind === "upload" && (
                <SidePanel
                    title={detail.item.title}
                    description={`Upload ${detail.item.platform_label} (${detail.item.format_label}) · ${detail.item.day_label} · ${detail.item.time_wib} WIB`}
                    onClose={() => setDetail(null)}
                    width="30rem"
                >
                    <div className="space-y-4">
                        <div className="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-border-subtle bg-surface-muted/45 px-3.5 py-2.5">
                            <div className="flex items-center gap-2.5">
                                <span className="inline-flex h-8 w-8 items-center justify-center rounded-xl bg-navy text-white">
                                    <UploadCloud className="h-4 w-4" />
                                </span>
                                <div>
                                    <p className="text-xs font-semibold text-text-primary">
                                        {detail.item.platform_label} ·{" "}
                                        {detail.item.format_label}
                                    </p>
                                    <p className="text-[11px] text-text-muted">
                                        {detail.item.day_label} ·{" "}
                                        {detail.item.time_wib} WIB
                                    </p>
                                </div>
                            </div>
                            <span
                                className={`inline-flex items-center rounded-md border px-2 py-0.5 text-[11px] font-semibold ${uploadStatusBadge(detail.item.status)}`}
                            >
                                {detail.item.status_label}
                            </span>
                        </div>

                        {detail.item.caption && (
                            <div className="rounded-xl border border-border-subtle bg-surface p-4 text-xs">
                                <p className="text-[11px] font-medium text-text-muted">
                                    Caption
                                </p>
                                <p className="mt-1 whitespace-pre-line leading-relaxed text-text-primary">
                                    {detail.item.caption}
                                </p>
                            </div>
                        )}

                        {detail.item.last_error && (
                            <div className="rounded-xl border border-rose-200 bg-rose-50/70 p-3.5 text-xs text-rose-800">
                                <p className="font-semibold">Kendala Upload</p>
                                <p className="mt-0.5 leading-relaxed">
                                    {detail.item.last_error}
                                </p>
                            </div>
                        )}

                        <div className="flex flex-wrap items-center justify-end gap-2">
                            {detail.item.post_url && (
                                <a
                                    href={detail.item.post_url}
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    className="inline-flex h-9 items-center gap-1.5 rounded-xl border border-border-subtle bg-surface px-3.5 text-xs font-semibold text-text-primary transition-colors hover:border-navy/35 hover:text-navy"
                                >
                                    <span>Lihat Postingan</span>
                                    <ExternalLink className="h-3.5 w-3.5" />
                                </a>
                            )}
                            {onSwitchMode && (
                                <button
                                    type="button"
                                    onClick={() => {
                                        setDetail(null);
                                        onSwitchMode("upload");
                                    }}
                                    className="inline-flex h-9 items-center gap-1.5 rounded-xl bg-navy px-4 text-xs font-semibold text-white transition-colors hover:bg-navy-hover"
                                >
                                    <span>Buka Tab Upload Konten</span>
                                    <ArrowUpRight className="h-3.5 w-3.5" />
                                </button>
                            )}
                        </div>
                    </div>
                </SidePanel>
            )}

            {modal?.kind === "create" && (
                <ScheduleFormModal
                    mode="create"
                    defaultDate={modal.defaultDate}
                    employees={employees}
                    currentUserId={currentUserId}
                    categories={categories}
                    priorities={priorities}
                    onClose={() => setModal(null)}
                />
            )}
            {modal?.kind === "edit" && (
                <ScheduleFormModal
                    mode="edit"
                    item={modal.item}
                    employees={employees}
                    currentUserId={currentUserId}
                    categories={categories}
                    priorities={priorities}
                    onClose={() => setModal(null)}
                />
            )}
        </div>
    );
}

function Legend() {
    return (
        <div className="hidden flex-wrap items-center gap-x-3 gap-y-1 text-[11px] text-text-muted xl:flex">
            {LEGEND.map((l) => (
                <span
                    key={l.status}
                    className="inline-flex items-center gap-1.5"
                >
                    <span
                        className={`h-2 w-2 rounded-full ${STATUS_SWATCH[l.status]}`}
                    />
                    {l.label}
                </span>
            ))}
            <span className="inline-flex items-center gap-1.5">
                <span className="h-2 w-2 rounded-full border border-rose-500 bg-rose-100" />
                Terlambat
            </span>
        </div>
    );
}

// ---------------------------------------------------------------------------
// Kalender 7 Hari (Senin sampai Minggu): jadwal kerja di atas, log grup terkelompok rapi.
// ---------------------------------------------------------------------------

function assistantKindBadge(kind: string): string {
    switch (kind) {
        case "daily_report":
            return "border-navy/20 bg-indigo-50 text-navy";
        case "evening_recap":
            return "border-slate-200 bg-slate-100 text-slate-700";
        case "live":
            return "border-rose-200 bg-rose-50 text-rose-700";
        case "content":
            return "border-sky-200 bg-sky-50 text-sky-800";
        case "stock":
            return "border-amber-200 bg-amber-50 text-amber-800";
        default:
            return "border-border-subtle bg-surface-muted text-text-secondary";
    }
}

function assistantKindDot(kind: string): string {
    switch (kind) {
        case "daily_report":
            return "bg-navy";
        case "evening_recap":
            return "bg-slate-500";
        case "live":
            return "bg-rose-500";
        case "content":
            return "bg-sky-600";
        case "stock":
            return "bg-amber-500";
        default:
            return "bg-indigo-500";
    }
}

function techRoleBadge(role: string): string {
    if (role === "administrator") {
        return "border-navy/25 bg-navy text-white";
    }
    if (role === "owner") {
        return "border-indigo-200 bg-indigo-50 text-navy";
    }
    return "border-border-subtle bg-surface-muted text-text-secondary";
}

function assistantExcerpt(rep: ScheduleAssistantReport): string {
    const lines = rep.body
        .split(/\r?\n/)
        .map((l) => l.trim())
        .filter(Boolean);
    if (lines.length === 0) return "";
    const normTitle = rep.title.trim().toLowerCase();
    const first = lines[0].toLowerCase();
    const bodyLines =
        first === normTitle || first.startsWith(normTitle)
            ? lines.slice(1)
            : lines;
    return bodyLines.slice(0, 2).join(" ");
}

function summarizeAssistantGroup(items: ScheduleAssistantReport[]): string {
    if (items.length === 0) return "";
    const counts = new Map<string, number>();
    for (const item of items) {
        const key = item.kind_label || item.title;
        counts.set(key, (counts.get(key) ?? 0) + 1);
    }
    if (counts.size === 1) {
        return items[0].title;
    }
    return Array.from(counts.entries())
        .slice(0, 2)
        .map(([label, n]) => (n > 1 ? `${n} ${label}` : label))
        .join(", ");
}

function uploadPlatformDot(platform: string): string {
    switch (platform.toLowerCase()) {
        case "instagram":
            return "bg-fuchsia-600";
        case "facebook":
            return "bg-blue-600";
        case "threads":
            return "bg-slate-800";
        case "tiktok":
            return "bg-emerald-600";
        default:
            return "bg-navy";
    }
}

function uploadStatusText(status: string): string {
    switch (status.toLowerCase()) {
        case "published":
            return "text-emerald-700";
        case "failed":
            return "text-accent";
        case "publishing":
        case "processing":
            return "text-sky-700";
        default:
            return "text-amber-700";
    }
}

function uploadStatusBadge(status: string): string {
    switch (status.toLowerCase()) {
        case "published":
            return "border-emerald-200 bg-emerald-50 text-emerald-800";
        case "failed":
            return "border-rose-200 bg-rose-50 text-rose-800";
        case "publishing":
        case "processing":
            return "border-sky-200 bg-sky-50 text-sky-800";
        default:
            return "border-amber-200 bg-amber-50 text-amber-800";
    }
}

type DayDetailModal =
    | { kind: "assistant"; item: ScheduleAssistantReport }
    | { kind: "technical"; item: ScheduleTechnicalIssue }
    | { kind: "live"; item: ScheduleLiveItem }
    | { kind: "content"; item: ScheduleContentPlanItem }
    | { kind: "upload"; item: ScheduleUploadItem }
    | null;

function WeekView({
    embedded = false,
    schedule,
    canEdit,
    focusSection,
    showTasks,
    showLive,
    showContent,
    showUpload,
    showAssistant,
    showTechnical,
    liveSchedules,
    contentPlans,
    uploadSchedules,
    assistantReports,
    technicalIssues,
    onOpenTask,
    onOpenDetail,
    onToggleDone,
    onCreateForDay,
    onEdit,
}: {
    embedded?: boolean;
    schedule: SchedulePayload;
    canEdit: boolean;
    focusSection: FocusSection;
    showTasks: boolean;
    showLive: boolean;
    showContent: boolean;
    showUpload: boolean;
    showAssistant: boolean;
    showTechnical: boolean;
    liveSchedules: ScheduleLiveItem[];
    contentPlans: ScheduleContentPlanItem[];
    uploadSchedules: ScheduleUploadItem[];
    assistantReports: ScheduleAssistantReport[];
    technicalIssues: ScheduleTechnicalIssue[];
    onOpenTask: (id: number, messageId?: number | null) => void;
    onOpenDetail: (detail: DayDetailModal) => void;
    onToggleDone: (item: ScheduleItem) => void;
    onCreateForDay: (day: string) => void;
    onEdit: (item: ScheduleItem) => void;
}) {
    const days = useMemo(
        () => Array.from({ length: 7 }, (_, i) => addDays(schedule.from, i)),
        [schedule.from],
    );
    const scrollRef = useRef<HTMLDivElement | null>(null);

    const liveByDay = useMemo(() => {
        const map = new Map<string, ScheduleLiveItem[]>();
        for (const item of liveSchedules) {
            const list = map.get(item.date_wib) ?? [];
            list.push(item);
            map.set(item.date_wib, list);
        }
        return map;
    }, [liveSchedules]);

    const uploadByDay = useMemo(() => {
        const map = new Map<string, ScheduleUploadItem[]>();
        for (const item of uploadSchedules) {
            const list = map.get(item.date_wib) ?? [];
            list.push(item);
            map.set(item.date_wib, list);
        }
        return map;
    }, [uploadSchedules]);

    const aiByDay = useMemo(() => {
        const map = new Map<string, ScheduleAssistantReport[]>();
        const sorted = [...assistantReports].sort((a, b) =>
            a.time_wib === b.time_wib
                ? a.id - b.id
                : a.time_wib.localeCompare(b.time_wib),
        );
        for (const rep of sorted) {
            const list = map.get(rep.date_wib) ?? [];
            list.push(rep);
            map.set(rep.date_wib, list);
        }
        return map;
    }, [assistantReports]);

    const techByDay = useMemo(() => {
        const map = new Map<string, ScheduleTechnicalIssue[]>();
        const sorted = [...technicalIssues].sort((a, b) =>
            a.time_wib === b.time_wib
                ? a.id - b.id
                : a.time_wib.localeCompare(b.time_wib),
        );
        for (const iss of sorted) {
            const list = map.get(iss.date_wib) ?? [];
            list.push(iss);
            map.set(iss.date_wib, list);
        }
        return map;
    }, [technicalIssues]);

    const [expandedMap, setExpandedMap] = useState<Record<string, boolean>>({});
    const toggleExpanded = (key: string) =>
        setExpandedMap((prev) => ({ ...prev, [key]: !prev[key] }));

    // Di HP hari-hari tersusun ke bawah: langsung tampilkan hari ini (hanya pada mode fokus 7 hari).
    useEffect(() => {
        if (embedded) return;
        const box = scrollRef.current;
        const today = box?.querySelector<HTMLElement>("[data-today='1']");
        if (box && today && window.innerWidth < 1280) {
            box.scrollTop = Math.max(0, today.offsetTop - 12);
        }
    }, [schedule.from, embedded]);

    const emptyLabel = (isPast: boolean): string => {
        if (focusSection === "tasks") {
            return isPast ? "Tidak ada tugas" : "Belum ada tugas";
        }
        if (focusSection === "live") {
            return "Belum ada jadwal LIVE";
        }
        if (focusSection === "content") {
            return "Belum ada jadwal konten";
        }
        if (focusSection === "upload") {
            return "Belum ada upload terjadwal";
        }
        if (focusSection === "assistant") {
            return "Tidak ada laporan Asisten Junso";
        }
        if (focusSection === "technical") {
            return "Tidak ada kendala IT";
        }
        return isPast ? "Tidak ada aktivitas" : "Belum ada jadwal";
    };

    const groupLogsInAllMode = focusSection === "all";

    return (
        <div
            ref={scrollRef}
            className={
                embedded
                    ? "p-3 xl:p-0"
                    : "relative flex min-h-0 flex-1 flex-col overflow-y-auto bg-surface-muted/40 p-3 sm:p-4"
            }
        >
            <div
                className={`grid flex-1 grid-cols-1 gap-2.5 md:grid-cols-2 xl:grid-cols-7 xl:gap-0 xl:divide-x xl:divide-border-subtle ${
                    embedded
                        ? ""
                        : "xl:overflow-hidden xl:rounded-[10px] xl:border xl:border-border-subtle xl:bg-surface"
                }`}
            >
                {days.map((day) => {
                    const dayTasks = showTasks
                        ? schedule.items.filter(
                              (it) =>
                                  it.start_date <= day && it.end_date >= day,
                          )
                        : [];
                    const dayLives = showLive ? (liveByDay.get(day) ?? []) : [];
                    const dayContents = showContent
                        ? contentPlans.filter(
                              (cp) =>
                                  cp.start_date <= day && cp.end_date >= day,
                          )
                        : [];
                    const dayUploads = showUpload
                        ? (uploadByDay.get(day) ?? [])
                        : [];
                    const dayAi = showAssistant ? (aiByDay.get(day) ?? []) : [];
                    const dayTech = showTechnical
                        ? (techByDay.get(day) ?? [])
                        : [];
                    const coreCount =
                        dayTasks.length +
                        dayLives.length +
                        dayContents.length +
                        dayUploads.length;
                    const totalEntries =
                        coreCount + dayAi.length + dayTech.length;
                    const dow = dayOfWeek(day);
                    const isWeekend = dow === 0 || dow === 6;
                    const isToday = day === schedule.today;
                    const isPast = day < schedule.today;
                    const dateObj = toDate(day);
                    const dayNum = dateObj.getUTCDate();
                    const monthShort = MONTH_SHORT[dateObj.getUTCMonth()];
                    const doneCount = dayTasks.filter((it) =>
                        isDone(it.status),
                    ).length;
                    const onlyTasks =
                        dayTasks.length > 0 &&
                        dayLives.length === 0 &&
                        dayContents.length === 0 &&
                        dayUploads.length === 0 &&
                        dayAi.length === 0 &&
                        dayTech.length === 0;
                    const headerCountText = onlyTasks
                        ? `${doneCount}/${dayTasks.length}`
                        : `${totalEntries}`;
                    const headerTitle = `${dayTasks.length} tugas, ${dayLives.length} LIVE, ${dayContents.length} konten, ${dayUploads.length} upload, ${dayAi.length} Asisten Junso, ${dayTech.length} masalah teknis`;

                    const aiOpen = !!expandedMap[`${day}:ai`];
                    const techOpen = !!expandedMap[`${day}:tech`];
                    const aiShowAll = !!expandedMap[`${day}:ai-all`];
                    const techShowAll = !!expandedMap[`${day}:tech-all`];
                    const visibleAiItems =
                        aiShowAll || dayAi.length <= 6
                            ? dayAi
                            : dayAi.slice(0, 5);
                    const visibleTechItems =
                        techShowAll || dayTech.length <= 6
                            ? dayTech
                            : dayTech.slice(0, 5);

                    return (
                        <section
                            key={day}
                            data-today={isToday ? "1" : undefined}
                            className={`flex min-w-0 flex-col overflow-hidden rounded-[10px] border xl:rounded-none xl:border-0 ${
                                embedded
                                    ? "min-h-[140px] xl:min-h-[260px]"
                                    : "min-h-[160px] xl:min-h-[420px]"
                            } ${
                                isToday
                                    ? "border-navy/40 bg-indigo-50/[0.22]"
                                    : isWeekend
                                      ? "border-border-subtle bg-surface-muted/25"
                                      : "border-border-subtle bg-surface"
                            }`}
                        >
                            {/* Kepala hari bersih dan terukur */}
                            <header
                                className={`flex shrink-0 flex-col gap-1 border-b border-border-subtle px-2.5 py-2.5 ${
                                    isToday
                                        ? "border-t-2 border-t-navy bg-indigo-50/55"
                                        : isWeekend
                                          ? "bg-surface-muted/50"
                                          : "bg-surface"
                                }`}
                            >
                                <div className="flex items-center justify-between gap-1.5">
                                    <span
                                        className={`truncate text-[11px] ${
                                            isToday
                                                ? "font-semibold text-navy"
                                                : "font-medium text-text-muted"
                                        }`}
                                    >
                                        {DAY_LONG[dow]}
                                    </span>
                                    <div className="flex shrink-0 items-center gap-1">
                                        {totalEntries > 0 && (
                                            <span
                                                title={headerTitle}
                                                className={`rounded-md px-1.5 py-px text-[10.5px] font-semibold tabular-nums ${
                                                    isToday
                                                        ? "bg-navy/10 text-navy"
                                                        : "bg-surface-muted text-text-muted"
                                                }`}
                                            >
                                                {headerCountText}
                                            </span>
                                        )}
                                        {canEdit && (
                                            <button
                                                type="button"
                                                onClick={() =>
                                                    onCreateForDay(day)
                                                }
                                                aria-label={`Tambah jadwal ${DAY_LONG[dow]} ${formatDay(day)}`}
                                                title="Tambah jadwal di hari ini"
                                                className="inline-flex h-6 w-6 items-center justify-center rounded-md text-text-muted transition-colors hover:bg-surface-muted hover:text-navy"
                                            >
                                                <Plus className="h-3.5 w-3.5" />
                                            </button>
                                        )}
                                    </div>
                                </div>
                                <div className="flex items-baseline gap-1.5">
                                    {isToday ? (
                                        <>
                                            <span className="inline-flex h-6 min-w-6 items-center justify-center rounded-full bg-navy px-1.5 text-[12px] font-semibold text-white tabular-nums">
                                                {dayNum}
                                            </span>
                                            <span className="text-[11px] font-medium text-navy">
                                                Hari ini
                                            </span>
                                        </>
                                    ) : (
                                        <>
                                            <span className="text-[15px] leading-6 font-semibold text-text-primary tabular-nums">
                                                {dayNum}
                                            </span>
                                            <span className="text-[11px] text-text-muted">
                                                {monthShort}
                                            </span>
                                        </>
                                    )}
                                </div>
                            </header>

                            <ul className="flex flex-1 flex-col gap-1.5 p-2">
                                {totalEntries === 0 ? (
                                    <li className="flex flex-1 flex-col items-center justify-center gap-1.5 px-2 py-7 text-center">
                                        <span className="text-[11.5px] text-text-muted/75">
                                            {emptyLabel(isPast)}
                                        </span>
                                        {canEdit && showTasks && (
                                            <button
                                                type="button"
                                                onClick={() =>
                                                    onCreateForDay(day)
                                                }
                                                className="inline-flex items-center gap-1 rounded-md px-2 py-1 text-[11.5px] font-medium text-navy/80 transition-colors hover:bg-indigo-50 hover:text-navy"
                                            >
                                                <Plus className="h-3 w-3" />
                                                <span>Tambah</span>
                                            </button>
                                        )}
                                    </li>
                                ) : (
                                    <>
                                        {/* 1. Jadwal Tugas NOT */}
                                        {dayTasks.map((it) => {
                                            const totalDays =
                                                diffDays(
                                                    it.start_date,
                                                    it.end_date,
                                                ) + 1;
                                            const dayIndex =
                                                diffDays(it.start_date, day) +
                                                1;
                                            const done = isDone(it.status);
                                            const timeText = formatTimeRange(
                                                it.start_time,
                                                it.due_time,
                                            );
                                            return (
                                                <li
                                                    key={`task-${it.id}`}
                                                    className={`group rounded-lg border px-2.5 py-2 transition-colors ${
                                                        it.is_overdue
                                                            ? "border-rose-300 bg-rose-50/45 hover:border-rose-400"
                                                            : "border-border-subtle bg-surface hover:border-navy/35"
                                                    }`}
                                                >
                                                    <div className="flex items-start gap-2">
                                                        <button
                                                            type="button"
                                                            disabled={
                                                                !it.can_act ||
                                                                done
                                                            }
                                                            onClick={() =>
                                                                onToggleDone(it)
                                                            }
                                                            aria-label={
                                                                done
                                                                    ? "Sudah selesai"
                                                                    : "Tandai selesai"
                                                            }
                                                            title={
                                                                done
                                                                    ? it.status_label
                                                                    : it.can_act
                                                                      ? "Tandai selesai"
                                                                      : "Hanya penerima atau Owner yang bisa menandai"
                                                            }
                                                            className={`mt-0.5 flex h-4 w-4 shrink-0 items-center justify-center rounded border transition-colors ${
                                                                done
                                                                    ? "border-emerald-600 bg-emerald-600 text-white"
                                                                    : "border-slate-300 bg-surface hover:border-navy disabled:opacity-45"
                                                            }`}
                                                        >
                                                            {done && (
                                                                <Check className="h-3 w-3" />
                                                            )}
                                                        </button>
                                                        <button
                                                            type="button"
                                                            onClick={() =>
                                                                onOpenTask(
                                                                    it.id,
                                                                )
                                                            }
                                                            className="min-w-0 flex-1 text-left"
                                                        >
                                                            <div className="flex items-center justify-between gap-1.5">
                                                                <span className="inline-flex min-w-0 items-center gap-1.5 text-[10.5px] font-medium text-text-muted">
                                                                    <span
                                                                        className={`h-1.5 w-1.5 shrink-0 rounded-full ${
                                                                            it.is_overdue
                                                                                ? "bg-accent"
                                                                                : STATUS_SWATCH[
                                                                                      it
                                                                                          .status
                                                                                  ]
                                                                        }`}
                                                                    />
                                                                    <span
                                                                        className={`truncate ${it.is_overdue ? "font-semibold text-accent" : ""}`}
                                                                    >
                                                                        {it.is_overdue
                                                                            ? "Terlambat"
                                                                            : it.status_label}
                                                                    </span>
                                                                </span>
                                                                {timeText && (
                                                                    <span className="shrink-0 text-[10px] text-text-muted tabular-nums">
                                                                        {formatClockDot(
                                                                            it.start_time ??
                                                                                it.due_time,
                                                                        )}
                                                                    </span>
                                                                )}
                                                            </div>
                                                            <p
                                                                className={`mt-1 line-clamp-2 text-[12px] leading-snug font-semibold ${
                                                                    done
                                                                        ? "text-text-muted line-through"
                                                                        : "text-text-primary"
                                                                }`}
                                                            >
                                                                {it.title}
                                                            </p>
                                                            <p className="mt-1 truncate text-[11px] text-text-muted">
                                                                {
                                                                    it.assignee_name
                                                                }
                                                                {totalDays > 1
                                                                    ? ` (${dayIndex}/${totalDays})`
                                                                    : ""}
                                                            </p>
                                                        </button>
                                                        {it.can_schedule && (
                                                            <button
                                                                type="button"
                                                                onClick={() =>
                                                                    onEdit(it)
                                                                }
                                                                aria-label="Atur jadwal dan jam"
                                                                title="Edit jadwal dan jam"
                                                                className="rounded p-1 text-text-muted opacity-70 transition-opacity hover:bg-surface-muted hover:text-navy lg:opacity-0 lg:group-hover:opacity-100"
                                                            >
                                                                <Pencil className="h-3 w-3" />
                                                            </button>
                                                        )}
                                                    </div>
                                                </li>
                                            );
                                        })}

                                        {/* 2. Jadwal LIVE Host pada hari ini */}
                                        {dayLives.map((lv) => (
                                            <li key={`live-${lv.id}`}>
                                                <button
                                                    type="button"
                                                    onClick={() =>
                                                        onOpenDetail({
                                                            kind: "live",
                                                            item: lv,
                                                        })
                                                    }
                                                    className="group block w-full rounded-lg border border-border-subtle bg-surface px-2.5 py-2 text-left transition-colors hover:border-rose-300 hover:bg-rose-50/25"
                                                >
                                                    <div className="flex items-center justify-between gap-1.5">
                                                        <span className="inline-flex min-w-0 items-center gap-1.5 text-[10.5px] font-medium text-rose-700">
                                                            <span className="h-1.5 w-1.5 shrink-0 rounded-full bg-rose-500" />
                                                            <span className="truncate">
                                                                {lv.lane_label}
                                                            </span>
                                                        </span>
                                                        <span className="shrink-0 text-[10.5px] font-medium text-text-muted tabular-nums">
                                                            {formatClockDot(
                                                                lv.start_time,
                                                            )}
                                                        </span>
                                                    </div>
                                                    <p className="mt-1 line-clamp-2 text-[12px] leading-snug font-semibold text-text-primary group-hover:text-navy">
                                                        {lv.host_name}
                                                    </p>
                                                    <p className="mt-0.5 truncate text-[11px] text-text-muted">
                                                        {lv.time_label}
                                                        {lv.location
                                                            ? ` — ${lv.location}`
                                                            : ""}
                                                    </p>
                                                </button>
                                            </li>
                                        ))}

                                        {/* 3. Jadwal Konten (Content Planner) pada hari ini */}
                                        {dayContents.map((cp) => (
                                            <li key={`cp-${cp.id}`}>
                                                <button
                                                    type="button"
                                                    onClick={() =>
                                                        onOpenDetail({
                                                            kind: "content",
                                                            item: cp,
                                                        })
                                                    }
                                                    className="group block w-full rounded-lg border border-border-subtle bg-surface px-2.5 py-2 text-left transition-colors hover:border-violet-300 hover:bg-violet-50/25"
                                                >
                                                    <div className="flex items-center justify-between gap-1.5">
                                                        <span className="inline-flex min-w-0 items-center gap-1.5 text-[10.5px] font-medium text-violet-700">
                                                            <span className="h-1.5 w-1.5 shrink-0 rounded-full bg-violet-600" />
                                                            <span className="truncate">
                                                                Konten
                                                            </span>
                                                        </span>
                                                        {cp.approval_status && (
                                                            <span
                                                                className={`shrink-0 text-[10px] font-semibold ${
                                                                    cp.approval_status ===
                                                                    "APPROVED"
                                                                        ? "text-success"
                                                                        : "text-amber-700"
                                                                }`}
                                                            >
                                                                {cp.approval_status ===
                                                                "APPROVED"
                                                                    ? "Disetujui"
                                                                    : "Revisi"}
                                                            </span>
                                                        )}
                                                    </div>
                                                    <p className="mt-1 line-clamp-2 text-[12px] leading-snug font-semibold text-text-primary group-hover:text-navy">
                                                        {cp.title}
                                                    </p>
                                                    <div className="mt-1 flex items-center justify-between gap-1.5 text-[11px] text-text-muted">
                                                        <span className="min-w-0 truncate">
                                                            {cp.creator_name}
                                                        </span>
                                                        {cp.platforms.length >
                                                            0 && (
                                                            <span className="shrink-0 text-[10px] font-medium text-text-secondary">
                                                                {cp.platforms
                                                                    .slice(0, 2)
                                                                    .map(
                                                                        platformShortLabel,
                                                                    )
                                                                    .join(
                                                                        ", ",
                                                                    )}
                                                            </span>
                                                        )}
                                                    </div>
                                                </button>
                                            </li>
                                        ))}

                                        {/* 4. Upload Konten Terjadwal Meta dan TikTok */}
                                        {dayUploads.map((up) => (
                                            <li key={`up-${up.id}`}>
                                                <button
                                                    type="button"
                                                    onClick={() =>
                                                        onOpenDetail({
                                                            kind: "upload",
                                                            item: up,
                                                        })
                                                    }
                                                    className="group block w-full rounded-lg border border-border-subtle bg-surface px-2.5 py-2 text-left transition-colors hover:border-navy/35 hover:bg-surface-muted/40"
                                                >
                                                    <div className="flex items-center justify-between gap-1.5">
                                                        <span className="inline-flex min-w-0 items-center gap-1.5 text-[10.5px] font-medium text-text-secondary">
                                                            <span
                                                                className={`h-1.5 w-1.5 shrink-0 rounded-full ${uploadPlatformDot(up.platform)}`}
                                                            />
                                                            <span className="truncate">
                                                                {
                                                                    up.platform_label
                                                                }
                                                            </span>
                                                        </span>
                                                        <span className="shrink-0 text-[10.5px] text-text-muted tabular-nums">
                                                            {formatClockDot(
                                                                up.time_wib,
                                                            )}
                                                        </span>
                                                    </div>
                                                    <p className="mt-1 line-clamp-2 text-[12px] leading-snug font-semibold text-text-primary group-hover:text-navy">
                                                        {up.title}
                                                    </p>
                                                    <div className="mt-1 flex items-center justify-between gap-1.5 text-[10.5px]">
                                                        <span className="truncate text-text-muted">
                                                            {up.format_label}
                                                        </span>
                                                        <span
                                                            className={`shrink-0 font-semibold ${uploadStatusText(up.status)}`}
                                                        >
                                                            {up.status_label}
                                                        </span>
                                                    </div>
                                                </button>
                                            </li>
                                        ))}

                                        {/* 5. Laporan Grup Asisten Junso */}
                                        {dayAi.length > 0 &&
                                            (groupLogsInAllMode ? (
                                                <li
                                                    className={
                                                        coreCount > 0
                                                            ? "mt-0.5 border-t border-border-subtle/70 pt-1.5"
                                                            : ""
                                                    }
                                                >
                                                    <div className="overflow-hidden rounded-lg border border-border-subtle bg-surface-muted/45">
                                                        <button
                                                            type="button"
                                                            aria-expanded={
                                                                aiOpen
                                                            }
                                                            onClick={() =>
                                                                toggleExpanded(
                                                                    `${day}:ai`,
                                                                )
                                                            }
                                                            className="flex w-full items-start justify-between gap-1.5 px-2.5 py-2 text-left transition-colors hover:bg-surface-muted/80"
                                                        >
                                                            <div className="min-w-0 flex-1">
                                                                <div className="flex items-center gap-1.5">
                                                                    <GroupRoomAvatar
                                                                        type="daily_assistant"
                                                                        size={
                                                                            14
                                                                        }
                                                                    />
                                                                    <span className="truncate text-[11px] font-semibold text-text-primary">
                                                                        Asisten
                                                                        Junso
                                                                    </span>
                                                                    <span className="shrink-0 rounded bg-surface px-1.5 py-px text-[10px] font-semibold text-text-secondary tabular-nums ring-1 ring-border-subtle">
                                                                        {
                                                                            dayAi.length
                                                                        }
                                                                    </span>
                                                                </div>
                                                                {!aiOpen && (
                                                                    <p className="mt-1 truncate text-[10.5px] text-text-muted">
                                                                        {summarizeAssistantGroup(
                                                                            dayAi,
                                                                        )}
                                                                    </p>
                                                                )}
                                                            </div>
                                                            <span className="mt-0.5 shrink-0 text-text-muted">
                                                                {aiOpen ? (
                                                                    <ChevronUp className="h-3.5 w-3.5" />
                                                                ) : (
                                                                    <ChevronDown className="h-3.5 w-3.5" />
                                                                )}
                                                            </span>
                                                        </button>

                                                        {aiOpen && (
                                                            <div className="divide-y divide-border-subtle/70 border-t border-border-subtle bg-surface">
                                                                {visibleAiItems.map(
                                                                    (rep) => (
                                                                        <button
                                                                            key={`ai-row-${rep.id}`}
                                                                            type="button"
                                                                            onClick={() =>
                                                                                onOpenDetail(
                                                                                    {
                                                                                        kind: "assistant",
                                                                                        item: rep,
                                                                                    },
                                                                                )
                                                                            }
                                                                            className="block w-full px-2.5 py-1.5 text-left transition-colors hover:bg-surface-muted/60"
                                                                        >
                                                                            <div className="flex items-center justify-between gap-1.5">
                                                                                <span className="inline-flex min-w-0 items-center gap-1.5 text-[10px] font-medium text-text-muted">
                                                                                    <span
                                                                                        className={`h-1.5 w-1.5 shrink-0 rounded-full ${assistantKindDot(rep.kind)}`}
                                                                                    />
                                                                                    <span className="truncate">
                                                                                        {
                                                                                            rep.kind_label
                                                                                        }
                                                                                    </span>
                                                                                </span>
                                                                                <span className="shrink-0 text-[10px] text-text-muted tabular-nums">
                                                                                    {formatClockDot(
                                                                                        rep.time_wib,
                                                                                    )}
                                                                                </span>
                                                                            </div>
                                                                            <p className="mt-0.5 line-clamp-2 text-[11.5px] leading-snug font-medium text-text-primary">
                                                                                {
                                                                                    rep.title
                                                                                }
                                                                            </p>
                                                                        </button>
                                                                    ),
                                                                )}
                                                                {dayAi.length >
                                                                    6 && (
                                                                    <button
                                                                        type="button"
                                                                        onClick={() =>
                                                                            toggleExpanded(
                                                                                `${day}:ai-all`,
                                                                            )
                                                                        }
                                                                        className="w-full px-2.5 py-1.5 text-center text-[11px] font-medium text-navy hover:bg-indigo-50/60"
                                                                    >
                                                                        {aiShowAll
                                                                            ? "Tampilkan lebih sedikit"
                                                                            : `Lihat ${dayAi.length - 5} lainnya`}
                                                                    </button>
                                                                )}
                                                            </div>
                                                        )}
                                                    </div>
                                                </li>
                                            ) : (
                                                <>
                                                    {visibleAiItems.map(
                                                        (rep) => {
                                                            const excerpt =
                                                                assistantExcerpt(
                                                                    rep,
                                                                );
                                                            return (
                                                                <li
                                                                    key={`ai-${rep.id}`}
                                                                >
                                                                    <button
                                                                        type="button"
                                                                        onClick={() =>
                                                                            onOpenDetail(
                                                                                {
                                                                                    kind: "assistant",
                                                                                    item: rep,
                                                                                },
                                                                            )
                                                                        }
                                                                        className="group block w-full rounded-lg border border-border-subtle bg-surface px-2.5 py-2 text-left transition-colors hover:border-navy/35 hover:bg-surface-muted/40"
                                                                    >
                                                                        <div className="flex items-center justify-between gap-1.5">
                                                                            <span className="inline-flex min-w-0 items-center gap-1.5 text-[10.5px] font-medium text-text-secondary">
                                                                                <span
                                                                                    className={`h-1.5 w-1.5 shrink-0 rounded-full ${assistantKindDot(rep.kind)}`}
                                                                                />
                                                                                <span className="truncate">
                                                                                    {
                                                                                        rep.kind_label
                                                                                    }
                                                                                </span>
                                                                            </span>
                                                                            <span className="shrink-0 text-[10.5px] text-text-muted tabular-nums">
                                                                                {formatClockDot(
                                                                                    rep.time_wib,
                                                                                )}
                                                                            </span>
                                                                        </div>
                                                                        <p className="mt-1 line-clamp-2 text-[12px] leading-snug font-semibold text-text-primary group-hover:text-navy">
                                                                            {
                                                                                rep.title
                                                                            }
                                                                        </p>
                                                                        {excerpt !==
                                                                            "" && (
                                                                            <p className="mt-0.5 line-clamp-2 text-[11px] leading-relaxed text-text-muted">
                                                                                {
                                                                                    excerpt
                                                                                }
                                                                            </p>
                                                                        )}
                                                                    </button>
                                                                </li>
                                                            );
                                                        },
                                                    )}
                                                    {dayAi.length > 6 && (
                                                        <li>
                                                            <button
                                                                type="button"
                                                                onClick={() =>
                                                                    toggleExpanded(
                                                                        `${day}:ai-all`,
                                                                    )
                                                                }
                                                                className="w-full rounded-lg border border-border-subtle bg-surface-muted/40 px-2.5 py-1.5 text-center text-[11px] font-medium text-navy transition-colors hover:bg-indigo-50/70"
                                                            >
                                                                {aiShowAll
                                                                    ? "Tampilkan lebih sedikit"
                                                                    : `Lihat ${dayAi.length - 5} laporan lainnya`}
                                                            </button>
                                                        </li>
                                                    )}
                                                </>
                                            ))}

                                        {/* 6. Laporan Grup Masalah Teknis */}
                                        {dayTech.length > 0 &&
                                            (groupLogsInAllMode ? (
                                                <li
                                                    className={
                                                        coreCount > 0 &&
                                                        dayAi.length === 0
                                                            ? "mt-0.5 border-t border-border-subtle/70 pt-1.5"
                                                            : ""
                                                    }
                                                >
                                                    <div className="overflow-hidden rounded-lg border border-border-subtle bg-surface-muted/45">
                                                        <button
                                                            type="button"
                                                            aria-expanded={
                                                                techOpen
                                                            }
                                                            onClick={() =>
                                                                toggleExpanded(
                                                                    `${day}:tech`,
                                                                )
                                                            }
                                                            className="flex w-full items-start justify-between gap-1.5 px-2.5 py-2 text-left transition-colors hover:bg-surface-muted/80"
                                                        >
                                                            <div className="min-w-0 flex-1">
                                                                <div className="flex items-center gap-1.5">
                                                                    <GroupRoomAvatar
                                                                        type="tech_support"
                                                                        size={
                                                                            14
                                                                        }
                                                                    />
                                                                    <span className="truncate text-[11px] font-semibold text-text-primary">
                                                                        Masalah
                                                                        Teknis
                                                                    </span>
                                                                    <span className="shrink-0 rounded bg-surface px-1.5 py-px text-[10px] font-semibold text-text-secondary tabular-nums ring-1 ring-border-subtle">
                                                                        {
                                                                            dayTech.length
                                                                        }
                                                                    </span>
                                                                </div>
                                                                {!techOpen && (
                                                                    <p className="mt-1 truncate text-[10.5px] text-text-muted">
                                                                        {
                                                                            dayTech[
                                                                                dayTech.length -
                                                                                    1
                                                                            ]
                                                                                .sender_name
                                                                        }
                                                                        :{" "}
                                                                        {
                                                                            dayTech[
                                                                                dayTech.length -
                                                                                    1
                                                                            ]
                                                                                .message
                                                                        }
                                                                    </p>
                                                                )}
                                                            </div>
                                                            <span className="mt-0.5 shrink-0 text-text-muted">
                                                                {techOpen ? (
                                                                    <ChevronUp className="h-3.5 w-3.5" />
                                                                ) : (
                                                                    <ChevronDown className="h-3.5 w-3.5" />
                                                                )}
                                                            </span>
                                                        </button>

                                                        {techOpen && (
                                                            <div className="divide-y divide-border-subtle/70 border-t border-border-subtle bg-surface">
                                                                {visibleTechItems.map(
                                                                    (iss) => (
                                                                        <button
                                                                            key={`tech-row-${iss.id}`}
                                                                            type="button"
                                                                            onClick={() =>
                                                                                onOpenDetail(
                                                                                    {
                                                                                        kind: "technical",
                                                                                        item: iss,
                                                                                    },
                                                                                )
                                                                            }
                                                                            className="block w-full px-2.5 py-1.5 text-left transition-colors hover:bg-surface-muted/60"
                                                                        >
                                                                            <div className="flex items-center justify-between gap-1.5">
                                                                                <span className="truncate text-[11px] font-semibold text-text-primary">
                                                                                    {
                                                                                        iss.sender_name
                                                                                    }
                                                                                </span>
                                                                                <span className="shrink-0 text-[10px] text-text-muted tabular-nums">
                                                                                    {formatClockDot(
                                                                                        iss.time_wib,
                                                                                    )}
                                                                                </span>
                                                                            </div>
                                                                            <p className="mt-0.5 line-clamp-2 text-[11px] leading-snug text-text-secondary">
                                                                                {
                                                                                    iss.message
                                                                                }
                                                                            </p>
                                                                            {iss.has_attachment && (
                                                                                <span className="mt-0.5 inline-flex max-w-full items-center gap-1 truncate text-[10px] text-teal-700">
                                                                                    <Paperclip className="h-2.5 w-2.5 shrink-0" />
                                                                                    <span className="truncate">
                                                                                        {iss.attachment_name ||
                                                                                            "Lampiran"}
                                                                                    </span>
                                                                                </span>
                                                                            )}
                                                                        </button>
                                                                    ),
                                                                )}
                                                                {dayTech.length >
                                                                    6 && (
                                                                    <button
                                                                        type="button"
                                                                        onClick={() =>
                                                                            toggleExpanded(
                                                                                `${day}:tech-all`,
                                                                            )
                                                                        }
                                                                        className="w-full px-2.5 py-1.5 text-center text-[11px] font-medium text-navy hover:bg-indigo-50/60"
                                                                    >
                                                                        {techShowAll
                                                                            ? "Tampilkan lebih sedikit"
                                                                            : `Lihat ${dayTech.length - 5} pesan lainnya`}
                                                                    </button>
                                                                )}
                                                            </div>
                                                        )}
                                                    </div>
                                                </li>
                                            ) : (
                                                <>
                                                    {visibleTechItems.map(
                                                        (iss) => (
                                                            <li
                                                                key={`tech-${iss.id}`}
                                                            >
                                                                <button
                                                                    type="button"
                                                                    onClick={() =>
                                                                        onOpenDetail(
                                                                            {
                                                                                kind: "technical",
                                                                                item: iss,
                                                                            },
                                                                        )
                                                                    }
                                                                    className="group block w-full rounded-lg border border-border-subtle bg-surface px-2.5 py-2 text-left transition-colors hover:border-teal-400 hover:bg-teal-50/25"
                                                                >
                                                                    <div className="flex items-center justify-between gap-1.5">
                                                                        <span className="inline-flex min-w-0 items-center gap-1.5 text-[10.5px] font-medium text-teal-700">
                                                                            <span className="h-1.5 w-1.5 shrink-0 rounded-full bg-teal-600" />
                                                                            <span className="truncate">
                                                                                {
                                                                                    iss.sender_name
                                                                                }
                                                                            </span>
                                                                        </span>
                                                                        <span className="shrink-0 text-[10.5px] text-text-muted tabular-nums">
                                                                            {formatClockDot(
                                                                                iss.time_wib,
                                                                            )}
                                                                        </span>
                                                                    </div>
                                                                    <p className="mt-1 line-clamp-2 text-[11.5px] leading-snug text-text-primary">
                                                                        {
                                                                            iss.message
                                                                        }
                                                                    </p>
                                                                    {iss.has_attachment && (
                                                                        <span className="mt-1 inline-flex max-w-full items-center gap-1 truncate text-[10px] text-teal-700">
                                                                            <Paperclip className="h-2.5 w-2.5 shrink-0" />
                                                                            <span className="truncate">
                                                                                {iss.attachment_name ||
                                                                                    "Lampiran"}
                                                                            </span>
                                                                        </span>
                                                                    )}
                                                                </button>
                                                            </li>
                                                        ),
                                                    )}
                                                    {dayTech.length > 6 && (
                                                        <li>
                                                            <button
                                                                type="button"
                                                                onClick={() =>
                                                                    toggleExpanded(
                                                                        `${day}:tech-all`,
                                                                    )
                                                                }
                                                                className="w-full rounded-lg border border-border-subtle bg-surface-muted/40 px-2.5 py-1.5 text-center text-[11px] font-medium text-navy transition-colors hover:bg-indigo-50/70"
                                                            >
                                                                {techShowAll
                                                                    ? "Tampilkan lebih sedikit"
                                                                    : `Lihat ${dayTech.length - 5} pesan lainnya`}
                                                            </button>
                                                        </li>
                                                    )}
                                                </>
                                            ))}
                                    </>
                                )}
                            </ul>
                        </section>
                    );
                })}
            </div>
        </div>
    );
}

// ---------------------------------------------------------------------------
// Timeline: Gantt & Lini Masa Terpadu (Asisten Junso, Masalah Teknis, dan Jadwal Staf).
// Menggunakan CSS Grid penuh agar 1 minggu / 2 minggu mengisi layar rapi tanpa ruang kosong.
// ---------------------------------------------------------------------------

const DAY_WIDTH: Record<number, number> = { 7: 112, 14: 74, 31: 46 };

const TIMELINE_AI_LANES: Array<{
    key: string;
    label: string;
    match: (kind: string) => boolean;
    pillCls: string;
    dotCls: string;
}> = [
    {
        key: "report",
        label: "Laporan Harian",
        match: (k) => k === "daily_report" || k === "evening_recap",
        pillCls:
            "border-navy/20 bg-indigo-50/90 text-navy hover:border-navy/45 hover:bg-indigo-100/80",
        dotCls: "bg-navy",
    },
    {
        key: "live",
        label: "LIVE Streaming",
        match: (k) => k === "live",
        pillCls:
            "border-rose-200 bg-rose-50/90 text-rose-800 hover:border-rose-400 hover:bg-rose-100/80",
        dotCls: "bg-rose-500",
    },
    {
        key: "content",
        label: "Konten Video",
        match: (k) => k === "content",
        pillCls:
            "border-sky-200 bg-sky-50/90 text-sky-900 hover:border-sky-400 hover:bg-sky-100/80",
        dotCls: "bg-sky-600",
    },
    {
        key: "other",
        label: "Stok dan Aktivitas",
        match: (k) =>
            k !== "daily_report" &&
            k !== "evening_recap" &&
            k !== "live" &&
            k !== "content",
        pillCls:
            "border-amber-200 bg-amber-50/90 text-amber-900 hover:border-amber-400 hover:bg-amber-100/80",
        dotCls: "bg-amber-500",
    },
];

function TimelineView({
    embedded = false,
    schedule,
    canEdit,
    focusSection,
    showTasks,
    showLive,
    showContent,
    showUpload,
    showAssistant,
    showTechnical,
    liveSchedules,
    contentPlans,
    uploadSchedules,
    assistantReports,
    technicalIssues,
    onOpenTask,
    onOpenDetail,
    onCreate,
    onEdit,
}: {
    embedded?: boolean;
    schedule: SchedulePayload;
    canEdit: boolean;
    focusSection: FocusSection;
    showTasks: boolean;
    showLive: boolean;
    showContent: boolean;
    showUpload: boolean;
    showAssistant: boolean;
    showTechnical: boolean;
    liveSchedules: ScheduleLiveItem[];
    contentPlans: ScheduleContentPlanItem[];
    uploadSchedules: ScheduleUploadItem[];
    assistantReports: ScheduleAssistantReport[];
    technicalIssues: ScheduleTechnicalIssue[];
    onOpenTask: (id: number, messageId?: number | null) => void;
    onOpenDetail: (detail: DayDetailModal) => void;
    onCreate: () => void;
    onEdit: (item: ScheduleItem) => void;
}) {
    const days = useMemo(
        () =>
            Array.from({ length: schedule.span }, (_, i) =>
                addDays(schedule.from, i),
            ),
        [schedule.from, schedule.span],
    );
    const dayWidth = DAY_WIDTH[schedule.span] ?? 54;
    const [nameWidth, setNameWidth] = useState(() =>
        typeof window !== "undefined" && window.innerWidth < 640 ? 128 : 188,
    );
    const [expandedCells, setExpandedCells] = useState<Record<string, boolean>>(
        {},
    );
    const toggleCell = (key: string) =>
        setExpandedCells((prev) => ({ ...prev, [key]: !prev[key] }));
    const maxCellItems = 2;
    useEffect(() => {
        const onResize = () =>
            setNameWidth(window.innerWidth < 640 ? 128 : 188);
        window.addEventListener("resize", onResize);
        return () => window.removeEventListener("resize", onResize);
    }, []);

    const groups = useMemo(() => {
        if (!showTasks) return [];
        const map = new Map<string, ScheduleItem[]>();
        for (const it of schedule.items) {
            const key = it.assignee_name;
            map.set(key, [...(map.get(key) ?? []), it]);
        }
        return Array.from(map.entries()).sort(([a], [b]) =>
            a === "Semua Karyawan"
                ? -1
                : b === "Semua Karyawan"
                  ? 1
                  : a.localeCompare(b),
        );
    }, [schedule.items, showTasks]);

    const visibleLiveLanes = useMemo(() => {
        if (!showLive || liveSchedules.length === 0) return [];
        const map = new Map<
            string,
            {
                key: string;
                label: string;
                byDay: Map<string, ScheduleLiveItem[]>;
                count: number;
            }
        >();
        for (const lv of liveSchedules) {
            const key = lv.lane_label || "Jadwal LIVE";
            const lane = map.get(key) ?? {
                key,
                label: key,
                byDay: new Map<string, ScheduleLiveItem[]>(),
                count: 0,
            };
            const list = lane.byDay.get(lv.date_wib) ?? [];
            list.push(lv);
            lane.byDay.set(lv.date_wib, list);
            lane.count += 1;
            map.set(key, lane);
        }
        return Array.from(map.values());
    }, [liveSchedules, showLive]);

    const visibleContentPlans = useMemo(() => {
        if (!showContent) return [];
        return contentPlans;
    }, [contentPlans, showContent]);

    const visibleUploadLanes = useMemo(() => {
        if (!showUpload || uploadSchedules.length === 0) return [];
        const order = ["instagram", "facebook", "threads", "tiktok"];
        const labels: Record<string, string> = {
            instagram: "Instagram",
            facebook: "Facebook",
            threads: "Threads",
            tiktok: "TikTok",
        };
        const dots: Record<string, string> = {
            instagram: "bg-fuchsia-600",
            facebook: "bg-blue-600",
            threads: "bg-slate-800",
            tiktok: "bg-emerald-600",
        };
        const pills: Record<string, string> = {
            instagram:
                "border-fuchsia-200 bg-fuchsia-50/90 text-fuchsia-900 hover:border-fuchsia-400 hover:bg-fuchsia-100/80",
            facebook:
                "border-blue-200 bg-blue-50/90 text-blue-900 hover:border-blue-400 hover:bg-blue-100/80",
            threads:
                "border-slate-300 bg-slate-100/90 text-slate-900 hover:border-slate-500 hover:bg-slate-200/80",
            tiktok: "border-emerald-200 bg-emerald-50/90 text-emerald-900 hover:border-emerald-400 hover:bg-emerald-100/80",
        };

        const map = new Map<
            string,
            {
                key: string;
                label: string;
                dotCls: string;
                pillCls: string;
                byDay: Map<string, ScheduleUploadItem[]>;
                count: number;
            }
        >();
        for (const up of uploadSchedules) {
            const key = up.platform.toLowerCase();
            const lane = map.get(key) ?? {
                key,
                label: labels[key] ?? up.platform_label,
                dotCls: dots[key] ?? "bg-navy",
                pillCls:
                    pills[key] ??
                    "border-indigo-200 bg-indigo-50/90 text-navy hover:border-navy/45",
                byDay: new Map<string, ScheduleUploadItem[]>(),
                count: 0,
            };
            const list = lane.byDay.get(up.date_wib) ?? [];
            list.push(up);
            lane.byDay.set(up.date_wib, list);
            lane.count += 1;
            map.set(key, lane);
        }
        return Array.from(map.values()).sort((a, b) => {
            const ia = order.indexOf(a.key);
            const ib = order.indexOf(b.key);
            return (ia === -1 ? 99 : ia) - (ib === -1 ? 99 : ib);
        });
    }, [uploadSchedules, showUpload]);

    const visibleAiLanes = useMemo(() => {
        if (!showAssistant || assistantReports.length === 0) return [];
        const sorted = [...assistantReports].sort((a, b) =>
            a.time_wib === b.time_wib
                ? a.id - b.id
                : a.time_wib.localeCompare(b.time_wib),
        );
        return TIMELINE_AI_LANES.map((lane) => {
            const byDay = new Map<string, ScheduleAssistantReport[]>();
            let count = 0;
            for (const rep of sorted) {
                if (!lane.match(rep.kind)) continue;
                const list = byDay.get(rep.date_wib) ?? [];
                list.push(rep);
                byDay.set(rep.date_wib, list);
                count += 1;
            }
            return { ...lane, byDay, count };
        }).filter((lane) => lane.count > 0);
    }, [assistantReports, showAssistant]);

    const techByDay = useMemo(() => {
        const map = new Map<string, ScheduleTechnicalIssue[]>();
        if (!showTechnical) return map;
        const sorted = [...technicalIssues].sort((a, b) =>
            a.time_wib === b.time_wib
                ? a.id - b.id
                : a.time_wib.localeCompare(b.time_wib),
        );
        for (const iss of sorted) {
            const list = map.get(iss.date_wib) ?? [];
            list.push(iss);
            map.set(iss.date_wib, list);
        }
        return map;
    }, [technicalIssues, showTechnical]);

    const visibleTechCount = showTechnical ? technicalIssues.length : 0;
    const hasAnything =
        groups.length > 0 ||
        visibleLiveLanes.length > 0 ||
        visibleContentPlans.length > 0 ||
        visibleUploadLanes.length > 0 ||
        visibleAiLanes.length > 0 ||
        visibleTechCount > 0;

    const gridCols = `${nameWidth}px repeat(${schedule.span}, minmax(${dayWidth}px, 1fr))`;
    const minTotalWidth = nameWidth + dayWidth * schedule.span;
    const isDense = schedule.span >= 31;

    if (!hasAnything) {
        return (
            <div className="flex flex-1 flex-col items-center justify-center bg-surface-muted/20 p-10 text-center">
                <CalendarClock className="mb-2.5 h-8 w-8 text-text-muted/55" />
                <p className="text-sm font-semibold text-text-primary">
                    {focusSection === "live"
                        ? "Belum ada jadwal LIVE di rentang ini"
                        : focusSection === "content"
                          ? "Belum ada jadwal konten di rentang ini"
                          : focusSection === "upload"
                            ? "Belum ada upload Meta atau TikTok di rentang ini"
                            : focusSection === "assistant"
                              ? "Belum ada laporan Asisten Junso di rentang ini"
                              : focusSection === "technical"
                                ? "Tidak ada laporan masalah teknis di rentang ini"
                                : "Belum ada jadwal atau laporan di rentang ini"}
                </p>
                <p className="mt-1 max-w-md text-xs text-text-muted">
                    {focusSection === "technical"
                        ? "Jika ada kendala aplikasi atau error, kirim laporan di grup Masalah Teknis agar langsung tercatat di lini masa ini."
                        : canEdit
                          ? "Klik Input Jadwal untuk menambahkan tugas dengan tanggal dan jam kerja, atau geser rentang minggu."
                          : "Coba geser rentang waktu untuk melihat jadwal dan laporan pada periode lain."}
                </p>
                {canEdit &&
                    focusSection !== "technical" &&
                    focusSection !== "assistant" && (
                        <button
                            type="button"
                            onClick={onCreate}
                            className="mt-4 inline-flex h-9 items-center gap-1.5 rounded-xl bg-navy px-3.5 text-xs font-semibold text-white hover:bg-navy-hover"
                        >
                            <Plus className="h-3.5 w-3.5" />
                            Input Jadwal Pertama
                        </button>
                    )}
            </div>
        );
    }

    return (
        <div
            className={
                embedded
                    ? "relative max-h-[70vh] overflow-auto bg-surface"
                    : "relative min-h-0 flex-1 overflow-auto bg-surface"
            }
        >
            <div
                style={{ minWidth: minTotalWidth }}
                className="relative w-full"
            >
                {/* Kepala tanggal sticky */}
                <div
                    style={{ gridTemplateColumns: gridCols }}
                    className="sticky top-0 z-20 grid border-b border-border-subtle bg-surface"
                >
                    <div className="sticky left-0 z-30 flex items-center border-r border-border-subtle bg-surface px-3 py-2 text-[11px] font-semibold text-text-muted">
                        Aktivitas dan Staf
                    </div>
                    {days.map((d) => {
                        const dow = dayOfWeek(d);
                        const weekend = dow === 0 || dow === 6;
                        const isToday = d === schedule.today;
                        return (
                            <div
                                key={d}
                                className={`border-r border-border-subtle/70 py-1.5 text-center ${
                                    isToday
                                        ? "border-t-2 border-t-navy bg-indigo-50/45"
                                        : weekend
                                          ? "bg-surface-muted/55"
                                          : ""
                                }`}
                            >
                                <p
                                    className={`text-[10px] ${isToday ? "font-semibold text-navy" : "text-text-muted"}`}
                                >
                                    {DAY_SHORT[dow]}
                                </p>
                                <p
                                    className={`mx-auto mt-0.5 flex h-5 w-5 items-center justify-center rounded-full text-[11px] tabular-nums ${
                                        isToday
                                            ? "bg-navy font-semibold text-white"
                                            : "font-medium text-text-primary"
                                    }`}
                                >
                                    {toDate(d).getUTCDate()}
                                </p>
                                {!isDense && (
                                    <p className="text-[9.5px] text-text-muted/80">
                                        {MONTH_SHORT[toDate(d).getUTCMonth()]}
                                    </p>
                                )}
                            </div>
                        );
                    })}
                </div>

                {/* 0A. Lini Masa Jadwal LIVE */}
                {visibleLiveLanes.length > 0 && (
                    <div>
                        <div className="flex items-center justify-between border-b border-border-subtle bg-surface-muted/70 px-3 py-2">
                            <div className="sticky left-3 flex items-center gap-2">
                                <span className="h-2 w-2 rounded-full bg-rose-500" />
                                <span className="text-[12px] font-semibold text-text-primary">
                                    Jadwal LIVE Host
                                </span>
                                <span className="rounded-md bg-surface px-1.5 py-px text-[10.5px] font-semibold text-text-secondary tabular-nums ring-1 ring-border-subtle">
                                    {liveSchedules.length}
                                </span>
                            </div>
                        </div>

                        {visibleLiveLanes.map((lane) => (
                            <div
                                key={lane.key}
                                style={{ gridTemplateColumns: gridCols }}
                                className="grid border-b border-border-subtle/70"
                            >
                                <div className="sticky left-0 z-10 flex items-center gap-2 border-r border-border-subtle bg-surface px-3 py-2">
                                    <span className="h-1.5 w-1.5 shrink-0 rounded-full bg-rose-500" />
                                    <span className="min-w-0 flex-1 truncate text-[12px] font-medium text-text-primary">
                                        {lane.label}
                                    </span>
                                    <span className="shrink-0 text-[10.5px] font-medium text-text-muted tabular-nums">
                                        {lane.count}
                                    </span>
                                </div>

                                {days.map((d) => {
                                    const dow = dayOfWeek(d);
                                    const weekend = dow === 0 || dow === 6;
                                    const isToday = d === schedule.today;
                                    const list = lane.byDay.get(d) ?? [];
                                    const cellKey = `live:${lane.key}:${d}`;
                                    const isOpen = !!expandedCells[cellKey];
                                    const shown =
                                        isOpen || list.length <= maxCellItems
                                            ? list
                                            : list.slice(0, maxCellItems);

                                    return (
                                        <div
                                            key={d}
                                            className={`flex min-h-[44px] flex-col justify-center gap-1 border-r border-border-subtle/50 p-1 ${
                                                isToday
                                                    ? "bg-indigo-50/25"
                                                    : weekend
                                                      ? "bg-surface-muted/30"
                                                      : ""
                                            }`}
                                        >
                                            {shown.map((lv) => (
                                                <button
                                                    key={lv.id}
                                                    type="button"
                                                    onClick={() =>
                                                        onOpenDetail({
                                                            kind: "live",
                                                            item: lv,
                                                        })
                                                    }
                                                    title={`${lv.time_label} — ${lv.host_name}`}
                                                    className="w-full rounded-md border border-rose-200/90 bg-rose-50/75 px-1.5 py-1 text-left text-rose-950 transition-colors hover:border-rose-400 hover:bg-rose-100/75"
                                                >
                                                    <div className="flex items-center justify-between gap-1">
                                                        <span className="truncate text-[10px] font-semibold tabular-nums">
                                                            {formatClockDot(
                                                                lv.start_time,
                                                            )}
                                                        </span>
                                                        {!isDense && (
                                                            <span className="truncate text-[9.5px] opacity-80">
                                                                {
                                                                    lv.status_label
                                                                }
                                                            </span>
                                                        )}
                                                    </div>
                                                    {!isDense && (
                                                        <p className="mt-0.5 truncate text-[10.5px] leading-tight font-medium">
                                                            {lv.host_name}
                                                        </p>
                                                    )}
                                                </button>
                                            ))}
                                            {list.length > maxCellItems && (
                                                <button
                                                    type="button"
                                                    onClick={() =>
                                                        toggleCell(cellKey)
                                                    }
                                                    className="w-full rounded px-1 py-0.5 text-center text-[10px] font-semibold text-navy hover:bg-indigo-50"
                                                >
                                                    {isOpen
                                                        ? "Ringkas"
                                                        : `+${list.length - maxCellItems} lainnya`}
                                                </button>
                                            )}
                                        </div>
                                    );
                                })}
                            </div>
                        ))}
                    </div>
                )}

                {/* 0B. Lini Masa Jadwal Konten */}
                {visibleContentPlans.length > 0 && (
                    <div>
                        <div className="flex items-center justify-between border-b border-border-subtle bg-surface-muted/70 px-3 py-2">
                            <div className="sticky left-3 flex items-center gap-2">
                                <span className="h-2 w-2 rounded-full bg-violet-600" />
                                <span className="text-[12px] font-semibold text-text-primary">
                                    Jadwal Konten
                                </span>
                                <span className="rounded-md bg-surface px-1.5 py-px text-[10.5px] font-semibold text-text-secondary tabular-nums ring-1 ring-border-subtle">
                                    {visibleContentPlans.length}
                                </span>
                            </div>
                        </div>

                        {visibleContentPlans.map((cp) => {
                            const startIdx = Math.max(
                                0,
                                diffDays(schedule.from, cp.start_date),
                            );
                            const endIdx = Math.min(
                                schedule.span - 1,
                                diffDays(schedule.from, cp.end_date),
                            );
                            if (endIdx < 0 || startIdx > schedule.span - 1) {
                                return null;
                            }
                            const clippedLeft =
                                diffDays(schedule.from, cp.start_date) < 0;
                            const clippedRight =
                                diffDays(schedule.from, cp.end_date) >
                                schedule.span - 1;
                            const spanCols = Math.max(
                                1,
                                endIdx - startIdx + 1,
                            );

                            return (
                                <div
                                    key={`cp-row-${cp.id}`}
                                    style={{ gridTemplateColumns: gridCols }}
                                    className="relative grid min-h-[40px] items-center border-b border-border-subtle/60"
                                >
                                    {days.map((d, idx) => {
                                        const dow = dayOfWeek(d);
                                        const weekend =
                                            dow === 0 || dow === 6;
                                        const isToday = d === schedule.today;
                                        return (
                                            <div
                                                key={d}
                                                style={{
                                                    gridRow: 1,
                                                    gridColumn: idx + 2,
                                                }}
                                                className={`h-full border-r border-border-subtle/45 ${
                                                    isToday
                                                        ? "bg-indigo-50/25"
                                                        : weekend
                                                          ? "bg-surface-muted/30"
                                                          : ""
                                                }`}
                                            />
                                        );
                                    })}

                                    <button
                                        type="button"
                                        onClick={() =>
                                            onOpenDetail({
                                                kind: "content",
                                                item: cp,
                                            })
                                        }
                                        style={{ gridRow: 1, gridColumn: 1 }}
                                        className="sticky left-0 z-10 flex h-full items-center gap-2 border-r border-border-subtle bg-surface px-3 text-left hover:bg-surface-muted/60"
                                    >
                                        <span className="h-1.5 w-1.5 shrink-0 rounded-full bg-violet-600" />
                                        <span className="truncate text-[12px] text-text-primary">
                                            {cp.title}
                                        </span>
                                    </button>

                                    <div
                                        style={{
                                            gridRow: 1,
                                            gridColumn: `${startIdx + 2} / span ${spanCols}`,
                                        }}
                                        className="z-[5] flex items-center px-1 py-1"
                                    >
                                        <button
                                            type="button"
                                            onClick={() =>
                                                onOpenDetail({
                                                    kind: "content",
                                                    item: cp,
                                                })
                                            }
                                            title={`${cp.title} — ${cp.creator_name} (${cp.status})`}
                                            className={`flex h-7 min-w-0 flex-1 items-center gap-1.5 overflow-hidden border border-violet-300/90 bg-violet-50/90 px-2 text-left text-[11px] font-semibold text-violet-950 transition-colors hover:border-violet-400 hover:bg-violet-100/80 ${
                                                clippedLeft
                                                    ? "rounded-l-none border-l-0"
                                                    : "rounded-l-md"
                                            } ${clippedRight ? "rounded-r-none border-r-0" : "rounded-r-md"}`}
                                        >
                                            <span className="truncate">
                                                {cp.title}
                                            </span>
                                            {!isDense && (
                                                <span className="ml-auto hidden shrink-0 text-[10px] font-medium opacity-75 sm:inline">
                                                    {cp.creator_name}
                                                </span>
                                            )}
                                        </button>
                                    </div>
                                </div>
                            );
                        })}
                    </div>
                )}

                {/* 0C. Lini Masa Upload Konten Meta dan TikTok */}
                {visibleUploadLanes.length > 0 && (
                    <div>
                        <div className="flex items-center justify-between border-b border-border-subtle bg-surface-muted/70 px-3 py-2">
                            <div className="sticky left-3 flex items-center gap-2">
                                <span className="h-2 w-2 rounded-full bg-emerald-600" />
                                <span className="text-[12px] font-semibold text-text-primary">
                                    Upload Meta dan TikTok
                                </span>
                                <span className="rounded-md bg-surface px-1.5 py-px text-[10.5px] font-semibold text-text-secondary tabular-nums ring-1 ring-border-subtle">
                                    {uploadSchedules.length}
                                </span>
                            </div>
                        </div>

                        {visibleUploadLanes.map((lane) => (
                            <div
                                key={lane.key}
                                style={{ gridTemplateColumns: gridCols }}
                                className="grid border-b border-border-subtle/70"
                            >
                                <div className="sticky left-0 z-10 flex items-center gap-2 border-r border-border-subtle bg-surface px-3 py-2">
                                    <span
                                        className={`h-1.5 w-1.5 shrink-0 rounded-full ${lane.dotCls}`}
                                    />
                                    <span className="min-w-0 flex-1 truncate text-[12px] font-medium text-text-primary">
                                        {lane.label}
                                    </span>
                                    <span className="shrink-0 text-[10.5px] font-medium text-text-muted tabular-nums">
                                        {lane.count}
                                    </span>
                                </div>

                                {days.map((d) => {
                                    const dow = dayOfWeek(d);
                                    const weekend = dow === 0 || dow === 6;
                                    const isToday = d === schedule.today;
                                    const list = lane.byDay.get(d) ?? [];
                                    const cellKey = `up:${lane.key}:${d}`;
                                    const isOpen = !!expandedCells[cellKey];
                                    const shown =
                                        isOpen || list.length <= maxCellItems
                                            ? list
                                            : list.slice(0, maxCellItems);

                                    return (
                                        <div
                                            key={d}
                                            className={`flex min-h-[44px] flex-col justify-center gap-1 border-r border-border-subtle/50 p-1 ${
                                                isToday
                                                    ? "bg-indigo-50/25"
                                                    : weekend
                                                      ? "bg-surface-muted/30"
                                                      : ""
                                            }`}
                                        >
                                            {shown.map((up) => (
                                                <button
                                                    key={up.id}
                                                    type="button"
                                                    onClick={() =>
                                                        onOpenDetail({
                                                            kind: "upload",
                                                            item: up,
                                                        })
                                                    }
                                                    title={`${formatClockDot(up.time_wib)} WIB — ${up.platform_label} (${up.format_label}): ${up.title}`}
                                                    className={`w-full rounded-md border px-1.5 py-1 text-left transition-colors ${lane.pillCls}`}
                                                >
                                                    <div className="flex items-center justify-between gap-1">
                                                        <span className="truncate text-[10px] font-semibold tabular-nums">
                                                            {formatClockDot(
                                                                up.time_wib,
                                                            )}
                                                        </span>
                                                        {!isDense && (
                                                            <span className="truncate text-[9.5px] opacity-80">
                                                                {
                                                                    up.status_label
                                                                }
                                                            </span>
                                                        )}
                                                    </div>
                                                    {!isDense && (
                                                        <p className="mt-0.5 truncate text-[10.5px] leading-tight font-medium">
                                                            {up.title}
                                                        </p>
                                                    )}
                                                </button>
                                            ))}
                                            {list.length > maxCellItems && (
                                                <button
                                                    type="button"
                                                    onClick={() =>
                                                        toggleCell(cellKey)
                                                    }
                                                    className="w-full rounded px-1 py-0.5 text-center text-[10px] font-semibold text-navy hover:bg-indigo-50"
                                                >
                                                    {isOpen
                                                        ? "Ringkas"
                                                        : `+${list.length - maxCellItems} lainnya`}
                                                </button>
                                            )}
                                        </div>
                                    );
                                })}
                            </div>
                        ))}
                    </div>
                )}

                {/* 1. Lini Masa Laporan Asisten Junso */}
                {visibleAiLanes.length > 0 && (
                    <div>
                        <div className="flex items-center justify-between border-b border-border-subtle bg-surface-muted/70 px-3 py-2">
                            <div className="sticky left-3 flex items-center gap-2">
                                <GroupRoomAvatar
                                    type="daily_assistant"
                                    size={18}
                                />
                                <span className="text-[12px] font-semibold text-text-primary">
                                    Asisten Junso
                                </span>
                                <span className="rounded-md bg-surface px-1.5 py-px text-[10.5px] font-semibold text-text-secondary tabular-nums ring-1 ring-border-subtle">
                                    {assistantReports.length}
                                </span>
                            </div>
                        </div>

                        {visibleAiLanes.map((lane) => (
                            <div
                                key={lane.key}
                                style={{ gridTemplateColumns: gridCols }}
                                className="grid border-b border-border-subtle/70"
                            >
                                <div className="sticky left-0 z-10 flex items-center gap-2 border-r border-border-subtle bg-surface px-3 py-2">
                                    <span
                                        className={`h-1.5 w-1.5 shrink-0 rounded-full ${lane.dotCls}`}
                                    />
                                    <span className="min-w-0 flex-1 truncate text-[12px] font-medium text-text-primary">
                                        {lane.label}
                                    </span>
                                    <span className="shrink-0 text-[10.5px] font-medium text-text-muted tabular-nums">
                                        {lane.count}
                                    </span>
                                </div>

                                {days.map((d) => {
                                    const dow = dayOfWeek(d);
                                    const weekend = dow === 0 || dow === 6;
                                    const isToday = d === schedule.today;
                                    const list = lane.byDay.get(d) ?? [];
                                    const cellKey = `ai:${lane.key}:${d}`;
                                    const isOpen = !!expandedCells[cellKey];
                                    const shown =
                                        isOpen || list.length <= maxCellItems
                                            ? list
                                            : list.slice(0, maxCellItems);

                                    return (
                                        <div
                                            key={d}
                                            className={`flex min-h-[44px] flex-col justify-center gap-1 border-r border-border-subtle/50 p-1 ${
                                                isToday
                                                    ? "bg-indigo-50/25"
                                                    : weekend
                                                      ? "bg-surface-muted/30"
                                                      : ""
                                            }`}
                                        >
                                            {shown.map((rep) => (
                                                <button
                                                    key={rep.id}
                                                    type="button"
                                                    onClick={() =>
                                                        onOpenDetail({
                                                            kind: "assistant",
                                                            item: rep,
                                                        })
                                                    }
                                                    title={`${formatClockDot(rep.time_wib)} WIB — ${rep.title}`}
                                                    className={`w-full rounded-md border px-1.5 py-1 text-left transition-colors ${lane.pillCls}`}
                                                >
                                                    <div className="flex items-center justify-between gap-1">
                                                        <span className="truncate text-[10px] font-semibold tabular-nums">
                                                            {formatClockDot(
                                                                rep.time_wib,
                                                            )}
                                                        </span>
                                                        {!isDense && (
                                                            <span className="truncate text-[9.5px] opacity-80">
                                                                {rep.kind_label}
                                                            </span>
                                                        )}
                                                    </div>
                                                    {!isDense && (
                                                        <p className="mt-0.5 truncate text-[10.5px] leading-tight font-medium">
                                                            {rep.title}
                                                        </p>
                                                    )}
                                                </button>
                                            ))}
                                            {list.length > maxCellItems && (
                                                <button
                                                    type="button"
                                                    onClick={() =>
                                                        toggleCell(cellKey)
                                                    }
                                                    className="w-full rounded px-1 py-0.5 text-center text-[10px] font-semibold text-navy hover:bg-indigo-50"
                                                >
                                                    {isOpen
                                                        ? "Ringkas"
                                                        : `+${list.length - maxCellItems} lainnya`}
                                                </button>
                                            )}
                                        </div>
                                    );
                                })}
                            </div>
                        ))}
                    </div>
                )}

                {/* 2. Lini Masa Masalah Teknis */}
                {visibleTechCount > 0 && (
                    <div>
                        <div className="flex items-center justify-between border-b border-border-subtle bg-surface-muted/70 px-3 py-2">
                            <div className="sticky left-3 flex items-center gap-2">
                                <GroupRoomAvatar
                                    type="tech_support"
                                    size={18}
                                />
                                <span className="text-[12px] font-semibold text-text-primary">
                                    Masalah Teknis
                                </span>
                                <span className="rounded-md bg-surface px-1.5 py-px text-[10.5px] font-semibold text-text-secondary tabular-nums ring-1 ring-border-subtle">
                                    {visibleTechCount}
                                </span>
                            </div>
                        </div>

                        <div
                            style={{ gridTemplateColumns: gridCols }}
                            className="grid border-b border-border-subtle/70"
                        >
                            <div className="sticky left-0 z-10 flex items-center gap-2 border-r border-border-subtle bg-surface px-3 py-2">
                                <span className="h-1.5 w-1.5 shrink-0 rounded-full bg-teal-600" />
                                <span className="min-w-0 flex-1 truncate text-[12px] font-medium text-text-primary">
                                    Laporan Kendala IT
                                </span>
                                <span className="shrink-0 text-[10.5px] font-medium text-text-muted tabular-nums">
                                    {visibleTechCount}
                                </span>
                            </div>

                            {days.map((d) => {
                                const dow = dayOfWeek(d);
                                const weekend = dow === 0 || dow === 6;
                                const isToday = d === schedule.today;
                                const list = techByDay.get(d) ?? [];
                                const cellKey = `tech:${d}`;
                                const isOpen = !!expandedCells[cellKey];
                                const shown =
                                    isOpen || list.length <= maxCellItems
                                        ? list
                                        : list.slice(0, maxCellItems);

                                return (
                                    <div
                                        key={d}
                                        className={`flex min-h-[44px] flex-col justify-center gap-1 border-r border-border-subtle/50 p-1 ${
                                            isToday
                                                ? "bg-indigo-50/25"
                                                : weekend
                                                  ? "bg-surface-muted/30"
                                                  : ""
                                        }`}
                                    >
                                        {shown.map((iss) => (
                                            <button
                                                key={iss.id}
                                                type="button"
                                                onClick={() =>
                                                    onOpenDetail({
                                                        kind: "technical",
                                                        item: iss,
                                                    })
                                                }
                                                title={`${iss.sender_name} (${formatClockDot(iss.time_wib)} WIB): ${iss.message}`}
                                                className="w-full rounded-md border border-teal-200/90 bg-teal-50/75 px-1.5 py-1 text-left text-teal-950 transition-colors hover:border-teal-400 hover:bg-teal-100/75"
                                            >
                                                <div className="flex items-center justify-between gap-1">
                                                    <span className="truncate text-[10px] font-semibold tabular-nums">
                                                        {formatClockDot(
                                                            iss.time_wib,
                                                        )}
                                                    </span>
                                                    {iss.has_attachment && (
                                                        <Paperclip className="h-2.5 w-2.5 shrink-0 opacity-75" />
                                                    )}
                                                </div>
                                                {!isDense && (
                                                    <p className="mt-0.5 truncate text-[10.5px] leading-tight font-medium">
                                                        {iss.sender_name}:{" "}
                                                        {iss.message}
                                                    </p>
                                                )}
                                            </button>
                                        ))}
                                        {list.length > maxCellItems && (
                                            <button
                                                type="button"
                                                onClick={() =>
                                                    toggleCell(cellKey)
                                                }
                                                className="w-full rounded px-1 py-0.5 text-center text-[10px] font-semibold text-navy hover:bg-indigo-50"
                                            >
                                                {isOpen
                                                    ? "Ringkas"
                                                    : `+${list.length - maxCellItems} lainnya`}
                                            </button>
                                        )}
                                    </div>
                                );
                            })}
                        </div>
                    </div>
                )}

                {/* 3. Lini Masa Jadwal Tugas per Staf (Gantt Grid Penuh) */}
                {groups.map(([name, items]) => (
                    <div key={name}>
                        <div className="flex items-center border-b border-border-subtle bg-surface-muted/70 px-3 py-2">
                            <div className="sticky left-3 flex items-center gap-2">
                                <span className="truncate text-[12px] font-semibold text-text-primary">
                                    {name}
                                </span>
                                <span className="shrink-0 rounded-md bg-surface px-1.5 py-px text-[10.5px] font-semibold text-text-secondary tabular-nums ring-1 ring-border-subtle">
                                    {items.length}
                                </span>
                            </div>
                        </div>

                        {items.map((it) => {
                            const startIdx = Math.max(
                                0,
                                diffDays(schedule.from, it.start_date),
                            );
                            const endIdx = Math.min(
                                schedule.span - 1,
                                diffDays(schedule.from, it.end_date),
                            );
                            const clippedLeft =
                                diffDays(schedule.from, it.start_date) < 0;
                            const clippedRight =
                                diffDays(schedule.from, it.end_date) >
                                schedule.span - 1;
                            const done = isDone(it.status);
                            const timeText = formatTimeRange(
                                it.start_time,
                                it.due_time,
                            );
                            const spanCols = Math.max(
                                1,
                                endIdx - startIdx + 1,
                            );

                            return (
                                <div
                                    key={it.id}
                                    style={{ gridTemplateColumns: gridCols }}
                                    className="relative grid min-h-[42px] items-center border-b border-border-subtle/60"
                                >
                                    {/* Latar sel tanggal */}
                                    {days.map((d, idx) => {
                                        const dow = dayOfWeek(d);
                                        const weekend =
                                            dow === 0 || dow === 6;
                                        const isToday = d === schedule.today;
                                        return (
                                            <div
                                                key={d}
                                                style={{
                                                    gridRow: 1,
                                                    gridColumn: idx + 2,
                                                }}
                                                className={`h-full border-r border-border-subtle/45 ${
                                                    isToday
                                                        ? "bg-indigo-50/25"
                                                        : weekend
                                                          ? "bg-surface-muted/30"
                                                          : ""
                                                }`}
                                            />
                                        );
                                    })}

                                    {/* Label kiri sticky */}
                                    <button
                                        type="button"
                                        onClick={() => onOpenTask(it.id)}
                                        style={{ gridRow: 1, gridColumn: 1 }}
                                        className="sticky left-0 z-10 flex h-full items-center gap-2 border-r border-border-subtle bg-surface px-3 text-left hover:bg-surface-muted/60"
                                    >
                                        <span
                                            className={`h-1.5 w-1.5 shrink-0 rounded-full ${
                                                it.is_overdue
                                                    ? "bg-accent"
                                                    : STATUS_SWATCH[it.status]
                                            }`}
                                        />
                                        <span
                                            className={`truncate text-[12px] text-text-primary ${done ? "text-text-muted line-through" : ""}`}
                                        >
                                            {it.title}
                                        </span>
                                    </button>

                                    {/* Batang Gantt selaras 100% dengan kolom tanggal */}
                                    <div
                                        style={{
                                            gridRow: 1,
                                            gridColumn: `${startIdx + 2} / span ${spanCols}`,
                                        }}
                                        className="z-[5] flex items-center gap-1 px-1 py-1.5"
                                    >
                                        <button
                                            type="button"
                                            onClick={() => onOpenTask(it.id)}
                                            title={`${it.title} — ${formatRange(it.start_date, it.end_date)}${timeText ? ` (${timeText})` : ""} (${it.status_label})`}
                                            aria-label={`${it.title}, ${formatRange(it.start_date, it.end_date)}, ${it.status_label}`}
                                            className={`flex h-7 min-w-0 flex-1 items-center gap-1.5 overflow-hidden border px-2 text-left text-[11px] font-semibold transition-colors hover:border-navy/45 focus:ring-2 focus:ring-navy/30 focus:outline-none ${
                                                it.is_overdue
                                                    ? "border-rose-400 bg-rose-50 text-rose-950"
                                                    : STATUS_BAR[it.status]
                                            } ${
                                                clippedLeft
                                                    ? "rounded-l-none border-l-0"
                                                    : "rounded-l-md"
                                            } ${clippedRight ? "rounded-r-none border-r-0" : "rounded-r-md"}`}
                                        >
                                            <span className="truncate">
                                                {it.title}
                                            </span>
                                            {timeText && !isDense && (
                                                <span className="ml-auto hidden shrink-0 items-center gap-0.5 font-normal opacity-80 sm:inline-flex">
                                                    <Clock className="h-2.5 w-2.5" />
                                                    {timeText}
                                                </span>
                                            )}
                                        </button>

                                        {it.can_schedule && (
                                            <button
                                                type="button"
                                                onClick={() => onEdit(it)}
                                                aria-label="Atur jadwal dan jam"
                                                title="Edit jadwal dan jam"
                                                className="shrink-0 rounded bg-surface/90 p-1 text-text-muted ring-1 ring-border-subtle hover:bg-surface hover:text-navy"
                                            >
                                                <Pencil className="h-3 w-3" />
                                            </button>
                                        )}
                                    </div>
                                </div>
                            );
                        })}
                    </div>
                ))}
            </div>
        </div>
    );
}

// ---------------------------------------------------------------------------
// SidePanel Input & Edit Jadwal (dipakai bersama oleh Minggu Ini, Timeline, Chat)
// ---------------------------------------------------------------------------

export type EditableScheduleItem = Pick<
    ScheduleItem,
    "id" | "title" | "start_date" | "end_date" | "due_time"
> &
    Partial<
        Pick<
            ScheduleItem,
            | "start_time"
            | "description"
            | "category"
            | "priority"
            | "is_daily_routine"
            | "recipient_ids"
        >
    >;

const TIME_PRESETS: Array<{ label: string; start: string; end: string }> = [
    { label: "09:00–17:00", start: "09:00", end: "17:00" },
    { label: "08:00–12:00", start: "08:00", end: "12:00" },
    { label: "13:00–17:00", start: "13:00", end: "17:00" },
    { label: "19:00–22:00", start: "19:00", end: "22:00" },
];

type ScheduleFormModalProps = (
    | { mode: "create"; defaultDate: string; item?: undefined }
    | { mode: "edit"; item: EditableScheduleItem; defaultDate?: undefined }
) & {
    employees?: QuickAssigneeOption[];
    currentUserId?: number | null;
    categories?: Array<{ value: string; label: string }>;
    priorities?: Array<{ value: TaskPriorityCode; label: string }>;
    onClose: () => void;
};

function ScheduleFormModal(props: ScheduleFormModalProps) {
    const isCreate = props.mode === "create";
    const initial = props.mode === "edit" ? props.item : null;

    const [title, setTitle] = useState(initial?.title ?? "");
    const [description, setDescription] = useState(
        initial?.description ?? "",
    );
    const [start, setStart] = useState(
        initial?.start_date ?? props.defaultDate ?? "",
    );
    const [end, setEnd] = useState(
        initial?.end_date ?? props.defaultDate ?? "",
    );
    const [startTime, setStartTime] = useState(
        initial?.start_time ?? (isCreate ? "09:00" : ""),
    );
    const [due, setDue] = useState(
        initial?.due_time ?? (isCreate ? "17:00" : ""),
    );
    const [category, setCategory] = useState(
        initial?.category ?? props.categories?.[0]?.value ?? "operasional",
    );
    const [priority, setPriority] = useState<TaskPriorityCode>(
        initial?.priority ?? "normal",
    );
    const [isRoutine, setIsRoutine] = useState(
        initial?.is_daily_routine ?? false,
    );
    const [recipientIds, setRecipientIds] = useState<number[]>(
        initial?.recipient_ids ?? [],
    );
    const [error, setError] = useState<string | null>(null);
    const [saving, setSaving] = useState(false);

    const hasMetadataOptions =
        (props.categories?.length ?? 0) > 0 ||
        (props.priorities?.length ?? 0) > 0 ||
        isCreate;

    const save = (e: React.FormEvent) => {
        e.preventDefault();
        if (isCreate && !title.trim() && !description.trim()) {
            setError("Tulis judul atau detail jadwal terlebih dahulu.");
            return;
        }
        if (end < start) {
            setError("Tanggal selesai tidak boleh sebelum tanggal mulai.");
            return;
        }
        if (start === end && startTime && due && due < startTime) {
            setError(
                "Jam selesai tidak boleh sebelum jam mulai pada hari yang sama.",
            );
            return;
        }

        setError(null);
        setSaving(true);

        const payload: Record<string, string | number | boolean | null | number[]> = {
            start_date: start,
            end_date: end,
            start_time: startTime || null,
            due_time: due || null,
        };

        if (isCreate || initial?.description !== undefined) {
            if (title.trim()) payload.title = title.trim();
            payload.description = description.trim() || null;
        }
        if ((props.categories?.length ?? 0) > 0) {
            payload.category = category;
        }
        if ((props.priorities?.length ?? 0) > 0) {
            payload.priority = priority;
        }
        if (isCreate || initial?.is_daily_routine !== undefined) {
            payload.is_daily_routine = isRoutine;
        }
        if ((props.employees?.length ?? 0) > 0 && (isCreate || initial?.recipient_ids !== undefined)) {
            payload.recipient_ids = recipientIds;
        }

        const callbacks = {
            preserveScroll: true,
            preserveState: true,
            onSuccess: props.onClose,
            onError: (errs: Record<string, string>) =>
                setError(Object.values(errs)[0] ?? "Jadwal gagal disimpan."),
            onFinish: () => setSaving(false),
        };

        if (isCreate) {
            router.post("/tasks/schedule", payload, callbacks);
        } else {
            router.patch(`/tasks/${initial!.id}/schedule`, payload, callbacks);
        }
    };

    const length = diffDays(start, end) + 1;

    return (
        <SidePanel
            title={isCreate ? "Input Jadwal Baru" : "Atur Jadwal dan Jam"}
            description={
                isCreate
                    ? "Tambahkan jadwal kerja lengkap dengan jam mulai dan selesai ke Minggu Ini dan Timeline."
                    : initial?.title
            }
            onClose={props.onClose}
            width="30rem"
        >
            <form onSubmit={save} className="space-y-3">
                {(props.employees?.length ?? 0) > 0 &&
                    (isCreate || initial?.recipient_ids !== undefined) && (
                        <RecipientPicker
                            people={props.employees!}
                            value={recipientIds}
                            currentUserId={props.currentUserId}
                            allowMulti
                            onChange={setRecipientIds}
                        />
                    )}

                {hasMetadataOptions && (
                    <>
                        <label className="block">
                            <span className="mb-1 block text-[11px] font-semibold text-text-muted">
                                Judul jadwal{isCreate ? " *" : ""}
                            </span>
                            <input
                                type="text"
                                value={title}
                                onChange={(e) => setTitle(e.target.value)}
                                placeholder="Contoh: Briefing Tim Live dan Cek Stok Gudang"
                                required={isCreate && !description.trim()}
                                className="min-h-[40px] w-full rounded-lg border border-border-subtle bg-surface px-3 py-2 text-[15px] outline-none focus:border-navy focus:ring-2 focus:ring-navy/10 sm:min-h-[36px] sm:text-[13px]"
                            />
                        </label>
                        <label className="block">
                            <span className="mb-1 block text-[11px] font-semibold text-text-muted">
                                Detail / instruksi (opsional)
                            </span>
                            <textarea
                                rows={2}
                                value={description}
                                onChange={(e) => setDescription(e.target.value)}
                                placeholder="Catatan tambahan untuk staf yang bertugas..."
                                className="w-full rounded-lg border border-border-subtle bg-surface px-3 py-2 text-[15px] outline-none focus:border-navy focus:ring-2 focus:ring-navy/10 sm:text-[13px]"
                            />
                        </label>
                    </>
                )}

                <div className="grid grid-cols-1 gap-2.5 sm:grid-cols-2">
                    <label className="block">
                        <span className="mb-1 block text-[11px] font-semibold text-text-muted">
                            Tanggal mulai
                        </span>
                        <input
                            type="date"
                            value={start}
                            onChange={(e) => {
                                setStart(e.target.value);
                                if (e.target.value > end)
                                    setEnd(e.target.value);
                            }}
                            required
                            className="min-h-[40px] w-full rounded-lg border border-border-subtle bg-surface px-2.5 py-2 text-[15px] outline-none focus:border-navy focus:ring-2 focus:ring-navy/10 sm:min-h-[36px] sm:text-[13px]"
                        />
                    </label>
                    <label className="block">
                        <span className="mb-1 block text-[11px] font-semibold text-text-muted">
                            Tanggal selesai
                        </span>
                        <input
                            type="date"
                            value={end}
                            min={start}
                            onChange={(e) => setEnd(e.target.value)}
                            required
                            className="min-h-[40px] w-full rounded-lg border border-border-subtle bg-surface px-2.5 py-2 text-[15px] outline-none focus:border-navy focus:ring-2 focus:ring-navy/10 sm:min-h-[36px] sm:text-[13px]"
                        />
                    </label>

                    <label className="block">
                        <span className="mb-1 block text-[11px] font-semibold text-text-muted">
                            Jam mulai (WIB)
                        </span>
                        <input
                            type="time"
                            value={startTime}
                            onChange={(e) => setStartTime(e.target.value)}
                            className="min-h-[40px] w-full rounded-lg border border-border-subtle bg-surface px-2.5 py-2 text-[15px] outline-none focus:border-navy focus:ring-2 focus:ring-navy/10 sm:min-h-[36px] sm:text-[13px]"
                        />
                    </label>
                    <label className="block">
                        <span className="mb-1 block text-[11px] font-semibold text-text-muted">
                            Jam selesai / batas (WIB)
                        </span>
                        <input
                            type="time"
                            value={due}
                            onChange={(e) => setDue(e.target.value)}
                            className="min-h-[40px] w-full rounded-lg border border-border-subtle bg-surface px-2.5 py-2 text-[15px] outline-none focus:border-navy focus:ring-2 focus:ring-navy/10 sm:min-h-[36px] sm:text-[13px]"
                        />
                    </label>
                </div>

                {/* Preset jam cepat */}
                <div className="flex flex-wrap items-center gap-1.5">
                    <span className="text-[11px] text-text-muted">
                        Jam cepat:
                    </span>
                    {TIME_PRESETS.map((p) => {
                        const active = startTime === p.start && due === p.end;
                        return (
                            <button
                                key={p.label}
                                type="button"
                                onClick={() => {
                                    setStartTime(p.start);
                                    setDue(p.end);
                                }}
                                className={`rounded-md border px-2 py-0.5 text-[11px] font-medium tabular-nums transition ${
                                    active
                                        ? "border-navy bg-navy text-white"
                                        : "border-border-subtle bg-surface-muted/60 text-text-muted hover:text-text-primary"
                                }`}
                            >
                                {p.label}
                            </button>
                        );
                    })}
                    {(startTime || due) && (
                        <button
                            type="button"
                            onClick={() => {
                                setStartTime("");
                                setDue("");
                            }}
                            className="rounded-md px-1.5 py-0.5 text-[11px] text-text-muted hover:bg-surface-muted hover:text-text-primary"
                        >
                            Hapus jam
                        </button>
                    )}
                </div>

                {(props.categories?.length ?? 0) > 0 && (
                    <div className="grid grid-cols-1 gap-2.5 sm:grid-cols-2">
                        <label className="block">
                            <span className="mb-1 block text-[11px] font-semibold text-text-muted">
                                Bagian
                            </span>
                            <select
                                value={category}
                                onChange={(e) => setCategory(e.target.value)}
                                className="w-full rounded-lg border border-border-subtle bg-surface px-2.5 py-2 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                            >
                                {props.categories!.map((cat) => (
                                    <option key={cat.value} value={cat.value}>
                                        {cat.label}
                                    </option>
                                ))}
                            </select>
                        </label>

                        {(props.priorities?.length ?? 0) > 0 && (
                            <div>
                                <span className="mb-1 block text-[11px] font-semibold text-text-muted">
                                    Prioritas
                                </span>
                                <div className="flex flex-wrap gap-1">
                                    {props.priorities!.map((p) => {
                                        const active = priority === p.value;
                                        return (
                                            <button
                                                key={p.value}
                                                type="button"
                                                onClick={() =>
                                                    setPriority(p.value)
                                                }
                                                className={`rounded-lg border px-2.5 py-1.5 text-[11px] font-semibold transition ${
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
                            </div>
                        )}
                    </div>
                )}

                <p className="text-xs text-text-muted">
                    {length > 0
                        ? `Durasi ${length} hari, ${formatRange(start, end)}${
                              formatTimeRange(startTime, due)
                                  ? ` · ${formatTimeRange(startTime, due)}`
                                  : ""
                          }.`
                        : ""}
                </p>
                {error && (
                    <p className="text-xs font-semibold text-rose-600">
                        {error}
                    </p>
                )}

                <div className="flex justify-end gap-2 pt-2">
                    <button
                        type="button"
                        onClick={props.onClose}
                        className="h-9 rounded-lg border border-border-subtle px-3.5 text-xs font-semibold text-text-muted"
                    >
                        Batal
                    </button>
                    <button
                        type="submit"
                        disabled={saving}
                        className="h-9 rounded-lg bg-navy px-3.5 text-xs font-semibold text-white hover:bg-navy-hover disabled:opacity-60"
                    >
                        {isCreate ? "Simpan jadwal" : "Perbarui jadwal"}
                    </button>
                </div>
            </form>
        </SidePanel>
    );
}

export function ScheduleEditModal({
    item,
    employees,
    currentUserId,
    categories,
    priorities,
    onClose,
}: {
    item: EditableScheduleItem;
    employees?: QuickAssigneeOption[];
    currentUserId?: number | null;
    categories?: Array<{ value: string; label: string }>;
    priorities?: Array<{ value: TaskPriorityCode; label: string }>;
    onClose: () => void;
}) {
    return (
        <ScheduleFormModal
            mode="edit"
            item={item}
            employees={employees}
            currentUserId={currentUserId}
            categories={categories}
            priorities={priorities}
            onClose={onClose}
        />
    );
}
