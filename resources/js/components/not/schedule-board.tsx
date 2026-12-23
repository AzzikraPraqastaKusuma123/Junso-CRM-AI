import { router } from "@inertiajs/react";
import {
    ArrowUpRight,
    CalendarClock,
    Check,
    ChevronDown,
    ChevronLeft,
    ChevronRight,
    ChevronUp,
    Clock,
    KeyRound,
    Lock,
    Paperclip,
    Pencil,
    Plus,
} from "lucide-react";
import { useEffect, useMemo, useRef, useState } from "react";
import { requestAccess } from "@/components/activity-feed";
import { GroupRoomAvatar } from "@/components/not/group-room-avatar";
import { RecipientPicker } from "@/components/not/recipient-picker";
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

export type SchedulePayload = {
    mode: "week" | "timeline";
    from: string;
    to: string;
    span: number;
    today: string;
    can_edit?: boolean;
    items: ScheduleItem[];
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
    pending: "bg-amber-100 border-amber-300 text-amber-950",
    in_progress: "bg-sky-100 border-sky-300 text-sky-950",
    submitted: "bg-indigo-100 border-indigo-300 text-indigo-950",
    completed: "bg-emerald-100 border-emerald-300 text-emerald-950",
    revision: "bg-rose-100 border-rose-300 text-rose-950",
};

const STATUS_SWATCH: Record<TaskStatusCode, string> = {
    pending: "bg-amber-400",
    in_progress: "bg-sky-500",
    submitted: "bg-indigo-500",
    completed: "bg-emerald-500",
    revision: "bg-rose-500",
};

const LEGEND: Array<{ status: TaskStatusCode; label: string }> = [
    { status: "pending", label: "Belum mulai" },
    { status: "in_progress", label: "Dikerjakan" },
    { status: "submitted", label: "Menunggu cek" },
    { status: "revision", label: "Revisi" },
    { status: "completed", label: "Selesai" },
];

const OVERDUE_STRIPES = {
    backgroundImage:
        "repeating-linear-gradient(135deg, rgba(225,29,72,0.16) 0 6px, transparent 6px 12px)",
};

function isDone(s: TaskStatusCode): boolean {
    return s === "completed" || s === "submitted";
}

// ---------------------------------------------------------------------------

type ModalState =
    | { kind: "create"; defaultDate: string }
    | { kind: "edit"; item: ScheduleItem }
    | null;

export function ScheduleBoard({
    schedule,
    isOwner,
    employees = [],
    currentUserId = null,
    categories = [],
    priorities = [],
    onOpenTask,
}: {
    schedule: SchedulePayload;
    isOwner: boolean;
    employees?: QuickAssigneeOption[];
    currentUserId?: number | null;
    categories?: Array<{ value: string; label: string }>;
    priorities?: Array<{ value: TaskPriorityCode; label: string }>;
    onOpenTask: (taskId: number, messageId?: number | null) => void;
}) {
    const [modal, setModal] = useState<ModalState>(null);
    const canEdit = schedule.can_edit ?? isOwner;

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
        schedule.mode === "week"
            ? 7
            : Math.max(7, schedule.span >= 28 ? 28 : schedule.span);

    const toggleDone = (item: ScheduleItem) => {
        if (!item.can_act || isDone(item.status)) return;
        router.patch(
            `/tasks/${item.id}/status`,
            { status: isOwner ? "completed" : "submitted" },
            { preserveScroll: true, preserveState: true },
        );
    };

    const defaultCreateDate =
        schedule.today >= schedule.from && schedule.today <= schedule.to
            ? schedule.today
            : schedule.from;

    return (
        <div className="flex min-h-0 flex-1 flex-col">
            {/* Navigasi rentang & tombol input / hak akses */}
            <div className="flex flex-wrap items-center justify-between gap-2 border-b border-border-subtle px-3 py-2.5 sm:px-4">
                <div className="flex flex-wrap items-center gap-1.5">
                    <button
                        type="button"
                        onClick={() =>
                            go({ from: addDays(schedule.from, -step) })
                        }
                        aria-label="Sebelumnya"
                        className="inline-flex h-8 w-8 items-center justify-center rounded-lg border border-border-subtle bg-surface text-text-muted hover:text-text-primary"
                    >
                        <ChevronLeft className="h-4 w-4" />
                    </button>
                    <button
                        type="button"
                        onClick={() => go({ from: schedule.today })}
                        className="h-8 rounded-lg border border-border-subtle bg-surface px-2.5 text-xs font-semibold text-text-primary hover:bg-surface-muted"
                    >
                        Minggu ini
                    </button>
                    <button
                        type="button"
                        onClick={() =>
                            go({ from: addDays(schedule.from, step) })
                        }
                        aria-label="Berikutnya"
                        className="inline-flex h-8 w-8 items-center justify-center rounded-lg border border-border-subtle bg-surface text-text-muted hover:text-text-primary"
                    >
                        <ChevronRight className="h-4 w-4" />
                    </button>
                    <p className="ml-1.5 text-sm font-semibold text-text-primary tabular-nums">
                        {formatRange(schedule.from, schedule.to)}{" "}
                        {toDate(schedule.to).getUTCFullYear()}
                    </p>
                </div>

                <div className="flex flex-wrap items-center gap-2">
                    {schedule.mode === "timeline" && (
                        <div className="inline-flex rounded-lg border border-border-subtle bg-surface-muted/60 p-0.5">
                            {[
                                { v: 7, l: "1 minggu" },
                                { v: 14, l: "2 minggu" },
                                { v: 31, l: "1 bulan" },
                            ].map((o) => (
                                <button
                                    key={o.v}
                                    type="button"
                                    onClick={() => go({ span: o.v })}
                                    className={`h-7 rounded-md px-2.5 text-xs font-medium ${
                                        schedule.span === o.v
                                            ? "bg-surface text-text-primary shadow-xs"
                                            : "text-text-muted hover:text-text-primary"
                                    }`}
                                >
                                    {o.l}
                                </button>
                            ))}
                        </div>
                    )}
                    <Legend />

                    {canEdit ? (
                        <button
                            type="button"
                            onClick={() =>
                                setModal({
                                    kind: "create",
                                    defaultDate: defaultCreateDate,
                                })
                            }
                            className="inline-flex h-8 items-center gap-1.5 rounded-lg bg-navy px-3 text-xs font-semibold text-white hover:bg-navy-hover"
                        >
                            <Plus className="h-3.5 w-3.5" />
                            Input Jadwal
                        </button>
                    ) : (
                        <div className="flex items-center gap-1.5">
                            <span className="inline-flex h-8 items-center gap-1 rounded-lg bg-surface-muted px-2.5 text-[11px] font-semibold text-text-muted">
                                <Lock className="h-3 w-3" />
                                Lihat saja
                            </span>
                            <button
                                type="button"
                                onClick={() => requestAccess("schedule.manage")}
                                className="inline-flex h-8 items-center gap-1.5 rounded-lg border border-border-subtle px-2.5 text-xs font-semibold text-text-primary hover:bg-surface-muted"
                            >
                                <KeyRound className="h-3.5 w-3.5" />
                                Minta akses
                                <span className="hidden sm:inline">
                                    atur jadwal
                                </span>
                            </button>
                        </div>
                    )}
                </div>
            </div>

            {schedule.mode === "week" ? (
                <WeekView
                    schedule={schedule}
                    canEdit={canEdit}
                    onOpenTask={onOpenTask}
                    onToggleDone={toggleDone}
                    onCreateForDay={(day) =>
                        setModal({ kind: "create", defaultDate: day })
                    }
                    onEdit={(item) => setModal({ kind: "edit", item })}
                />
            ) : (
                <TimelineView
                    schedule={schedule}
                    canEdit={canEdit}
                    onOpenTask={onOpenTask}
                    onCreate={() =>
                        setModal({
                            kind: "create",
                            defaultDate: defaultCreateDate,
                        })
                    }
                    onEdit={(item) => setModal({ kind: "edit", item })}
                />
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
        <div className="flex flex-wrap items-center gap-x-2.5 gap-y-1 text-[11px] text-text-muted">
            {LEGEND.map((l) => (
                <span
                    key={l.status}
                    className="inline-flex items-center gap-1.5"
                >
                    <span
                        className={`h-2.5 w-2.5 rounded-sm ${STATUS_SWATCH[l.status]}`}
                    />
                    {l.label}
                </span>
            ))}
            <span className="inline-flex items-center gap-1.5">
                <span
                    className="h-2.5 w-2.5 rounded-sm border border-rose-300"
                    style={OVERDUE_STRIPES}
                />
                Terlambat
            </span>
        </div>
    );
}

// ---------------------------------------------------------------------------
// Minggu Ini: to-do & jadwal per hari, Senin sampai Minggu.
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

function techRoleBadge(role: string): string {
    if (role === "administrator") {
        return "border-navy/25 bg-navy text-white";
    }
    if (role === "owner") {
        return "border-indigo-200 bg-indigo-50 text-navy";
    }
    return "border-border-subtle bg-surface-muted text-text-secondary";
}

function WeekView({
    schedule,
    canEdit,
    onOpenTask,
    onToggleDone,
    onCreateForDay,
    onEdit,
}: {
    schedule: SchedulePayload;
    canEdit: boolean;
    onOpenTask: (id: number, messageId?: number | null) => void;
    onToggleDone: (item: ScheduleItem) => void;
    onCreateForDay: (day: string) => void;
    onEdit: (item: ScheduleItem) => void;
}) {
    const days = useMemo(
        () => Array.from({ length: 7 }, (_, i) => addDays(schedule.from, i)),
        [schedule.from],
    );
    const scrollRef = useRef<HTMLDivElement | null>(null);
    const [focusSection, setFocusSection] = useState<
        "all" | "tasks" | "assistant" | "technical"
    >("all");
    const [aiCategory, setAiCategory] = useState<
        "all" | "report" | "live" | "content" | "stock"
    >("all");
    const [expandedAiIds, setExpandedAiIds] = useState<number[]>([]);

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

    const toggleExpandAi = (id: number) => {
        setExpandedAiIds((prev) =>
            prev.includes(id) ? prev.filter((x) => x !== id) : [...prev, id],
        );
    };

    // Di HP hari-hari tersusun ke bawah: langsung tampilkan hari ini.
    useEffect(() => {
        const box = scrollRef.current;
        const today = box?.querySelector<HTMLElement>("[data-today='1']");
        if (box && today && window.innerWidth < 1280) {
            box.scrollTop = Math.max(0, today.offsetTop - 12);
        }
    }, [schedule.from]);

    const showCalendar = focusSection === "all" || focusSection === "tasks";
    const showAssistant =
        focusSection === "all" || focusSection === "assistant";
    const showTechnical =
        focusSection === "all" || focusSection === "technical";

    return (
        <div
            ref={scrollRef}
            className="relative min-h-0 flex-1 space-y-4 overflow-y-auto bg-surface-muted/30 p-3 sm:p-4"
        >
            {/* Bar filter tampilan fleksibel: lihat semua sekaligus atau fokus per bagian */}
            <div className="no-scrollbar flex items-center gap-1.5 overflow-x-auto pb-0.5">
                {(
                    [
                        {
                            key: "all",
                            label: "Semua Tampilan",
                            count: null,
                        },
                        {
                            key: "tasks",
                            label: "Jadwal Tugas",
                            count: schedule.items.length,
                        },
                        {
                            key: "assistant",
                            label: "Laporan Asisten AI",
                            count: assistantReports.length,
                        },
                        {
                            key: "technical",
                            label: "Masalah Teknis",
                            count: technicalIssues.length,
                        },
                    ] as const
                ).map((tab) => {
                    const active = focusSection === tab.key;
                    return (
                        <button
                            key={tab.key}
                            type="button"
                            onClick={() => setFocusSection(tab.key)}
                            className={`inline-flex h-8 shrink-0 items-center gap-1.5 rounded-xl border px-3 text-xs font-medium transition-colors ${
                                active
                                    ? "border-navy bg-navy text-white shadow-2xs"
                                    : "border-border-subtle bg-surface text-text-secondary hover:border-navy/30 hover:text-text-primary"
                            }`}
                        >
                            <span>{tab.label}</span>
                            {tab.count !== null && (
                                <span
                                    className={`rounded-full px-1.5 py-px text-[10.5px] font-semibold tabular-nums ${
                                        active
                                            ? "bg-white/15 text-white"
                                            : "bg-surface-muted text-text-muted"
                                    }`}
                                >
                                    {tab.count}
                                </span>
                            )}
                        </button>
                    );
                })}
            </div>

            {showCalendar && (
            <div className="grid grid-cols-1 gap-2.5 md:grid-cols-2 xl:grid-cols-7">
                {days.map((day) => {
                    const items = schedule.items.filter(
                        (it) => it.start_date <= day && it.end_date >= day,
                    );
                    const isToday = day === schedule.today;
                    const isPast = day < schedule.today;
                    const doneCount = items.filter((it) =>
                        isDone(it.status),
                    ).length;

                    return (
                        <section
                            key={day}
                            data-today={isToday ? "1" : undefined}
                            className={`flex min-h-[112px] flex-col rounded-xl border bg-surface shadow-2xs ${
                                isToday
                                    ? "border-navy shadow-[0_0_0_1px_var(--color-navy)]"
                                    : "border-border-subtle"
                            }`}
                        >
                            <header
                                className={`flex items-center justify-between gap-2 rounded-t-xl border-b px-3 py-2 ${
                                    isToday
                                        ? "border-navy/20 bg-navy text-white"
                                        : "border-border-subtle bg-surface-muted/50"
                                }`}
                            >
                                <div>
                                    <p
                                        className={`text-xs font-semibold ${isToday ? "text-white" : "text-text-primary"}`}
                                    >
                                        {DAY_LONG[dayOfWeek(day)]}
                                        {isToday && " · Hari ini"}
                                    </p>
                                    <p
                                        className={`text-[11px] ${isToday ? "text-white/75" : "text-text-muted"}`}
                                    >
                                        {formatDay(day)}
                                    </p>
                                </div>
                                <div className="flex items-center gap-1">
                                    {items.length > 0 && (
                                        <span
                                            className={`rounded-full px-2 py-0.5 text-[11px] font-semibold tabular-nums ${
                                                isToday
                                                    ? "bg-white/15 text-white"
                                                    : "bg-surface text-text-muted"
                                            }`}
                                        >
                                            {doneCount}/{items.length}
                                        </span>
                                    )}
                                    {canEdit && (
                                        <button
                                            type="button"
                                            onClick={() => onCreateForDay(day)}
                                            aria-label={`Tambah jadwal ${DAY_LONG[dayOfWeek(day)]} ${formatDay(day)}`}
                                            title="Tambah jadwal di hari ini"
                                            className={`inline-flex h-6 w-6 items-center justify-center rounded-md transition ${
                                                isToday
                                                    ? "bg-white/15 text-white hover:bg-white/25"
                                                    : "border border-border-subtle bg-surface text-text-muted hover:border-navy hover:text-navy"
                                            }`}
                                        >
                                            <Plus className="h-3.5 w-3.5" />
                                        </button>
                                    )}
                                </div>
                            </header>

                            <ul className="flex-1 space-y-1.5 p-2">
                                {items.length === 0 ? (
                                    <li className="flex flex-col items-center justify-center gap-1.5 px-1 py-4 text-center text-[11px] text-text-muted">
                                        <span>
                                            {isPast
                                                ? "Tidak ada tugas"
                                                : "Belum ada tugas"}
                                        </span>
                                        {canEdit && (
                                            <button
                                                type="button"
                                                onClick={() =>
                                                    onCreateForDay(day)
                                                }
                                                className="inline-flex items-center gap-1 rounded-lg border border-dashed border-border-subtle px-2.5 py-1 text-[11px] font-semibold text-navy hover:border-navy hover:bg-indigo-50/50"
                                            >
                                                <Plus className="h-3 w-3" />
                                                Tambah jadwal
                                            </button>
                                        )}
                                    </li>
                                ) : (
                                    items.map((it) => {
                                        const totalDays =
                                            diffDays(
                                                it.start_date,
                                                it.end_date,
                                            ) + 1;
                                        const dayIndex =
                                            diffDays(it.start_date, day) + 1;
                                        const done = isDone(it.status);
                                        const timeText = formatTimeRange(
                                            it.start_time,
                                            it.due_time,
                                        );
                                        return (
                                            <li
                                                key={it.id}
                                                className={`group rounded-lg border px-2 py-1.5 ${STATUS_BAR[it.status]}`}
                                                style={
                                                    it.is_overdue
                                                        ? OVERDUE_STRIPES
                                                        : undefined
                                                }
                                            >
                                                <div className="flex items-start gap-2">
                                                    <button
                                                        type="button"
                                                        disabled={
                                                            !it.can_act || done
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
                                                        className={`mt-0.5 flex h-4 w-4 shrink-0 items-center justify-center rounded border ${
                                                            done
                                                                ? "border-emerald-600 bg-emerald-600 text-white"
                                                                : "border-current/40 bg-white/80 hover:border-current disabled:opacity-50"
                                                        }`}
                                                    >
                                                        {done && (
                                                            <Check className="h-3 w-3" />
                                                        )}
                                                    </button>
                                                    <button
                                                        type="button"
                                                        onClick={() =>
                                                            onOpenTask(it.id)
                                                        }
                                                        className="min-w-0 flex-1 text-left"
                                                    >
                                                        <p
                                                            className={`line-clamp-2 text-xs font-semibold ${done ? "line-through opacity-70" : ""}`}
                                                        >
                                                            {it.title}
                                                        </p>
                                                        {timeText && (
                                                            <p className="mt-0.5 inline-flex items-center gap-1 rounded bg-white/65 px-1.5 py-0.5 text-[10px] font-semibold tabular-nums">
                                                                <Clock className="h-2.5 w-2.5 shrink-0" />
                                                                {timeText}
                                                            </p>
                                                        )}
                                                        <p className="mt-0.5 truncate text-[11px] opacity-80">
                                                            {it.assignee_name}
                                                            {totalDays > 1
                                                                ? ` · hari ${dayIndex}/${totalDays}`
                                                                : ""}
                                                        </p>
                                                    </button>
                                                    {it.can_schedule && (
                                                        <button
                                                            type="button"
                                                            onClick={() =>
                                                                onEdit(it)
                                                            }
                                                            aria-label="Atur jadwal & jam"
                                                            title="Edit jadwal & jam"
                                                            className="rounded p-0.5 opacity-75 hover:bg-black/5 hover:opacity-100 lg:opacity-0 lg:group-hover:opacity-70"
                                                        >
                                                            <Pencil className="h-3 w-3" />
                                                        </button>
                                                    )}
                                                </div>
                                            </li>
                                        );
                                    })
                                )}
                            </ul>
                        </section>
                    );
                })}
            </div>
            )}

            {/* Bagian Laporan Mingguan dari Grup Asisten AI dan Masalah Teknis */}
            {(showAssistant || showTechnical) && (
                <div
                    className={`grid grid-cols-1 gap-4 ${
                        showAssistant && showTechnical ? "lg:grid-cols-2" : ""
                    }`}
                >
                    {showAssistant && (
                        <section className="flex flex-col overflow-hidden rounded-2xl border border-border-subtle bg-surface shadow-xs">
                            <header className="flex flex-wrap items-center justify-between gap-2.5 border-b border-border-subtle/80 px-4 py-3">
                                <div className="flex min-w-0 items-center gap-2.5">
                                    <GroupRoomAvatar
                                        type="daily_assistant"
                                        size={34}
                                        className="shadow-2xs ring-1 ring-navy/15"
                                    />
                                    <div className="min-w-0">
                                        <div className="flex items-center gap-2">
                                            <h3 className="truncate text-[13.5px] font-semibold text-text-primary">
                                                Laporan Asisten AI
                                            </h3>
                                            <span className="rounded-full bg-indigo-50 px-2 py-0.5 text-[10.5px] font-semibold text-navy tabular-nums">
                                                {assistantReports.length}
                                            </span>
                                        </div>
                                        <p className="truncate text-[11.5px] text-text-muted">
                                            Laporan harian, LIVE, konten dan stok pada minggu ini
                                        </p>
                                    </div>
                                </div>
                                {schedule.assistant_room_id && (
                                    <button
                                        type="button"
                                        onClick={() =>
                                            onOpenTask(
                                                schedule.assistant_room_id!,
                                            )
                                        }
                                        className="inline-flex h-8 shrink-0 items-center gap-1 rounded-xl border border-border-subtle bg-surface px-2.5 text-[11.5px] font-medium text-navy transition-colors hover:border-navy/40 hover:bg-indigo-50/50"
                                    >
                                        <span>Buka Grup</span>
                                        <ArrowUpRight className="h-3.5 w-3.5" />
                                    </button>
                                )}
                            </header>

                            {assistantReports.length > 0 && (
                                <div className="no-scrollbar flex items-center gap-1.5 overflow-x-auto border-b border-border-subtle/60 bg-surface-muted/40 px-4 py-2">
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
                                            className={`shrink-0 rounded-lg px-2.5 py-1 text-[11px] font-medium transition-colors ${
                                                aiCategory === c.k
                                                    ? "bg-navy text-white"
                                                    : "bg-surface text-text-muted ring-1 ring-border-subtle hover:text-text-primary"
                                            }`}
                                        >
                                            {c.l}
                                        </button>
                                    ))}
                                </div>
                            )}

                            <div className="max-h-[460px] divide-y divide-border-subtle/70 overflow-y-auto">
                                {filteredAiReports.length === 0 ? (
                                    <div className="px-4 py-10 text-center">
                                        <p className="text-xs font-medium text-text-primary">
                                            Belum ada laporan Asisten AI pada minggu ini
                                        </p>
                                        <p className="mt-1 text-[11.5px] text-text-muted">
                                            Laporan harian, kabar LIVE, konten baru tayang, dan peringatan stok otomatis muncul di sini.
                                        </p>
                                    </div>
                                ) : (
                                    filteredAiReports.map((rep) => {
                                        const isExpanded =
                                            expandedAiIds.includes(rep.id);
                                        const isLong =
                                            rep.body.length > 180 ||
                                            rep.body.split("\n").length > 3;
                                        return (
                                            <article
                                                key={rep.id}
                                                className="px-4 py-3 transition-colors hover:bg-surface-muted/35"
                                            >
                                                <div className="flex flex-wrap items-center justify-between gap-2">
                                                    <span
                                                        className={`inline-flex items-center rounded-md border px-2 py-0.5 text-[10.5px] font-semibold ${assistantKindBadge(rep.kind)}`}
                                                    >
                                                        {rep.kind_label}
                                                    </span>
                                                    <div className="flex items-center gap-2">
                                                        <span className="text-[11px] text-text-muted tabular-nums">
                                                            {rep.day_label} ·{" "}
                                                            {rep.time_wib} WIB
                                                        </span>
                                                        <button
                                                            type="button"
                                                            onClick={() =>
                                                                onOpenTask(
                                                                    rep.task_id,
                                                                    rep.id,
                                                                )
                                                            }
                                                            title="Buka pesan di grup Asisten AI"
                                                            className="inline-flex items-center gap-0.5 rounded-lg px-1.5 py-0.5 text-[11px] font-medium text-navy hover:bg-indigo-50"
                                                        >
                                                            Chat
                                                            <ArrowUpRight className="h-3 w-3" />
                                                        </button>
                                                    </div>
                                                </div>

                                                <p className="mt-1.5 text-[13px] font-semibold text-text-primary">
                                                    {rep.title}
                                                </p>

                                                <div className="mt-1">
                                                    {isExpanded || !isLong ? (
                                                        <RichMessage
                                                            text={rep.body}
                                                            collapseAfter={30}
                                                            className="text-[12px] leading-relaxed text-text-secondary"
                                                        />
                                                    ) : (
                                                        <p className="line-clamp-3 whitespace-pre-line text-[12px] leading-relaxed text-text-secondary">
                                                            {rep.body}
                                                        </p>
                                                    )}
                                                </div>

                                                {isLong && (
                                                    <button
                                                        type="button"
                                                        onClick={() =>
                                                            toggleExpandAi(
                                                                rep.id,
                                                            )
                                                        }
                                                        className="mt-1.5 inline-flex items-center gap-1 text-[11px] font-semibold text-navy hover:underline"
                                                    >
                                                        {isExpanded ? (
                                                            <>
                                                                Ringkas
                                                                <ChevronUp className="h-3 w-3" />
                                                            </>
                                                        ) : (
                                                            <>
                                                                Lihat lengkap
                                                                <ChevronDown className="h-3 w-3" />
                                                            </>
                                                        )}
                                                    </button>
                                                )}
                                            </article>
                                        );
                                    })
                                )}
                            </div>
                        </section>
                    )}

                    {showTechnical && (
                        <section className="flex flex-col overflow-hidden rounded-2xl border border-border-subtle bg-surface shadow-xs">
                            <header className="flex flex-wrap items-center justify-between gap-2.5 border-b border-border-subtle/80 px-4 py-3">
                                <div className="flex min-w-0 items-center gap-2.5">
                                    <GroupRoomAvatar
                                        type="tech_support"
                                        size={34}
                                        className="shadow-2xs ring-1 ring-teal-900/15"
                                    />
                                    <div className="min-w-0">
                                        <div className="flex items-center gap-2">
                                            <h3 className="truncate text-[13.5px] font-semibold text-text-primary">
                                                Laporan Masalah Teknis
                                            </h3>
                                            <span className="rounded-full bg-surface-muted px-2 py-0.5 text-[10.5px] font-semibold text-text-secondary tabular-nums">
                                                {technicalIssues.length}
                                            </span>
                                        </div>
                                        <p className="truncate text-[11.5px] text-text-muted">
                                            Laporan kendala tim dan balasan Staf IT (Admin) minggu ini
                                        </p>
                                    </div>
                                </div>
                                {schedule.technical_room_id && (
                                    <button
                                        type="button"
                                        onClick={() =>
                                            onOpenTask(
                                                schedule.technical_room_id!,
                                            )
                                        }
                                        className="inline-flex h-8 shrink-0 items-center gap-1 rounded-xl border border-border-subtle bg-surface px-2.5 text-[11.5px] font-medium text-navy transition-colors hover:border-navy/40 hover:bg-indigo-50/50"
                                    >
                                        <span>Buka Grup</span>
                                        <ArrowUpRight className="h-3.5 w-3.5" />
                                    </button>
                                )}
                            </header>

                            <div className="max-h-[460px] divide-y divide-border-subtle/70 overflow-y-auto">
                                {technicalIssues.length === 0 ? (
                                    <div className="px-4 py-10 text-center">
                                        <p className="text-xs font-medium text-text-primary">
                                            Tidak ada laporan masalah teknis minggu ini
                                        </p>
                                        <p className="mt-1 text-[11.5px] text-text-muted">
                                            Jika ada error aplikasi atau kendala IT, kirim laporan dan screenshot di grup Masalah Teknis.
                                        </p>
                                        {schedule.technical_room_id && (
                                            <button
                                                type="button"
                                                onClick={() =>
                                                    onOpenTask(
                                                        schedule.technical_room_id!,
                                                    )
                                                }
                                                className="mt-3 inline-flex h-8 items-center gap-1.5 rounded-xl bg-navy px-3 text-xs font-medium text-white transition-colors hover:bg-navy-hover"
                                            >
                                                Lapor ke Staf IT
                                                <ArrowUpRight className="h-3.5 w-3.5" />
                                            </button>
                                        )}
                                    </div>
                                ) : (
                                    technicalIssues.map((iss) => (
                                        <button
                                            key={iss.id}
                                            type="button"
                                            onClick={() =>
                                                onOpenTask(iss.task_id, iss.id)
                                            }
                                            className="block w-full px-4 py-3 text-left transition-colors hover:bg-surface-muted/45"
                                        >
                                            <div className="flex flex-wrap items-center justify-between gap-2">
                                                <div className="flex min-w-0 items-center gap-1.5">
                                                    <span className="truncate text-[12.5px] font-semibold text-text-primary">
                                                        {iss.sender_name}
                                                    </span>
                                                    <span
                                                        className={`shrink-0 rounded-md border px-1.5 py-px text-[10px] font-semibold ${techRoleBadge(iss.sender_role)}`}
                                                    >
                                                        {iss.sender_role_label}
                                                    </span>
                                                </div>
                                                <span className="shrink-0 text-[11px] text-text-muted tabular-nums">
                                                    {iss.day_label} ·{" "}
                                                    {iss.time_wib} WIB
                                                </span>
                                            </div>
                                            <p className="mt-1.5 line-clamp-3 whitespace-pre-line text-[12.5px] leading-relaxed text-text-secondary">
                                                {iss.message}
                                            </p>
                                            {iss.has_attachment && (
                                                <span className="mt-1.5 inline-flex items-center gap-1 rounded-lg border border-border-subtle bg-surface-muted/70 px-2 py-0.5 text-[11px] text-text-muted">
                                                    <Paperclip className="h-3 w-3" />
                                                    {iss.attachment_name ||
                                                        "Lampiran file"}
                                                </span>
                                            )}
                                        </button>
                                    ))
                                )}
                            </div>
                        </section>
                    )}
                </div>
            )}
        </div>
    );
}

// ---------------------------------------------------------------------------
// Timeline: Gantt chart per staf. Satu baris per NOT, batang dari mulai sampai selesai.
// ---------------------------------------------------------------------------

const DAY_WIDTH: Record<number, number> = { 7: 96, 14: 64, 31: 40 };

function TimelineView({
    schedule,
    canEdit,
    onOpenTask,
    onCreate,
    onEdit,
}: {
    schedule: SchedulePayload;
    canEdit: boolean;
    onOpenTask: (id: number) => void;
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
    const dayWidth = DAY_WIDTH[schedule.span] ?? 48;
    const [nameWidth, setNameWidth] = useState(() =>
        typeof window !== "undefined" && window.innerWidth < 640 ? 116 : 168,
    );
    useEffect(() => {
        const onResize = () =>
            setNameWidth(window.innerWidth < 640 ? 116 : 168);
        window.addEventListener("resize", onResize);
        return () => window.removeEventListener("resize", onResize);
    }, []);

    const groups = useMemo(() => {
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
    }, [schedule.items]);

    const todayIndex = diffDays(schedule.from, schedule.today);
    const showToday = todayIndex >= 0 && todayIndex < schedule.span;
    const [hover, setHover] = useState<{
        item: ScheduleItem;
        x: number;
        y: number;
    } | null>(null);

    if (schedule.items.length === 0) {
        return (
            <div className="flex flex-1 flex-col items-center justify-center p-10 text-center">
                <CalendarClock className="mb-2 h-8 w-8 text-text-muted/60" />
                <p className="text-sm font-semibold text-text-primary">
                    Belum ada jadwal di rentang ini
                </p>
                <p className="mt-1 text-xs text-text-muted">
                    {canEdit
                        ? "Klik Input Jadwal untuk menambahkan tugas, tanggal, dan jam kerja."
                        : "Belum ada jadwal yang masuk ke rentang ini."}
                </p>
                {canEdit && (
                    <button
                        type="button"
                        onClick={onCreate}
                        className="mt-4 inline-flex h-9 items-center gap-1.5 rounded-lg bg-navy px-3.5 text-xs font-semibold text-white hover:bg-navy-hover"
                    >
                        <Plus className="h-3.5 w-3.5" />
                        Input Jadwal Pertama
                    </button>
                )}
            </div>
        );
    }

    return (
        <div className="relative min-h-0 flex-1 overflow-auto">
            <div
                style={{ width: nameWidth + dayWidth * schedule.span }}
                className="relative"
            >
                {/* Kepala tanggal */}
                <div className="sticky top-0 z-20 flex border-b border-border-subtle bg-surface">
                    <div
                        style={{ width: nameWidth }}
                        className="sticky left-0 z-10 shrink-0 border-r border-border-subtle bg-surface px-3 py-2 text-[11px] font-semibold text-text-muted"
                    >
                        Staf dan tugas
                    </div>
                    {days.map((d) => {
                        const dow = dayOfWeek(d);
                        const weekend = dow === 0 || dow === 6;
                        const isToday = d === schedule.today;
                        return (
                            <div
                                key={d}
                                style={{ width: dayWidth }}
                                className={`shrink-0 border-r border-border-subtle/70 py-1.5 text-center ${
                                    weekend ? "bg-surface-muted/60" : ""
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
                                            : "text-text-primary"
                                    }`}
                                >
                                    {toDate(d).getUTCDate()}
                                </p>
                            </div>
                        );
                    })}
                </div>

                {/* Baris */}
                <div className="relative">
                    {/* Latar kolom akhir pekan */}
                    <div
                        className="pointer-events-none absolute inset-0 flex"
                        style={{ paddingLeft: nameWidth }}
                    >
                        {days.map((d) => {
                            const dow = dayOfWeek(d);
                            return (
                                <div
                                    key={d}
                                    style={{ width: dayWidth }}
                                    className={`shrink-0 border-r border-border-subtle/50 ${
                                        dow === 0 || dow === 6
                                            ? "bg-surface-muted/40"
                                            : ""
                                    }`}
                                />
                            );
                        })}
                    </div>

                    {showToday && (
                        <div
                            className="pointer-events-none absolute top-0 bottom-0 z-10 w-0.5 bg-navy/70"
                            style={{
                                left:
                                    nameWidth +
                                    dayWidth * todayIndex +
                                    dayWidth / 2 -
                                    1,
                            }}
                        />
                    )}

                    {groups.map(([name, items]) => (
                        <div key={name} className="relative">
                            <div
                                className="sticky left-0 z-10 flex items-center gap-2 border-b border-border-subtle bg-surface-muted/80 px-3 py-1.5 backdrop-blur"
                                style={{ width: nameWidth }}
                            >
                                <span className="truncate text-xs font-semibold text-text-primary">
                                    {name}
                                </span>
                                <span className="shrink-0 rounded-full bg-surface px-1.5 text-[10px] font-semibold text-text-muted tabular-nums">
                                    {items.length}
                                </span>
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
                                const left =
                                    nameWidth + startIdx * dayWidth + 3;
                                const width = Math.max(
                                    dayWidth - 6,
                                    (endIdx - startIdx + 1) * dayWidth - 6,
                                );
                                const done = isDone(it.status);
                                const timeText = formatTimeRange(
                                    it.start_time,
                                    it.due_time,
                                );

                                return (
                                    <div
                                        key={it.id}
                                        className="relative flex h-10 items-center border-b border-border-subtle/60"
                                    >
                                        <button
                                            type="button"
                                            onClick={() => onOpenTask(it.id)}
                                            style={{ width: nameWidth }}
                                            className="sticky left-0 z-10 flex h-full shrink-0 items-center gap-1.5 border-r border-border-subtle bg-surface px-3 text-left hover:bg-surface-muted/60"
                                        >
                                            <span
                                                className={`h-2 w-2 shrink-0 rounded-full ${STATUS_SWATCH[it.status]}`}
                                            />
                                            <span
                                                className={`truncate text-xs text-text-primary ${done ? "line-through opacity-60" : ""}`}
                                            >
                                                {it.title}
                                            </span>
                                        </button>

                                        <button
                                            type="button"
                                            onClick={() => onOpenTask(it.id)}
                                            onMouseEnter={(e) => {
                                                const r = (
                                                    e.currentTarget
                                                        .offsetParent as HTMLElement | null
                                                )?.getBoundingClientRect();
                                                setHover({
                                                    item: it,
                                                    x:
                                                        e.clientX -
                                                        (r?.left ?? 0),
                                                    y: e.currentTarget
                                                        .offsetTop,
                                                });
                                            }}
                                            onMouseLeave={() => setHover(null)}
                                            onFocus={() => setHover(null)}
                                            aria-label={`${it.title}, ${formatRange(it.start_date, it.end_date)}, ${it.status_label}`}
                                            className={`absolute z-[5] flex h-7 items-center gap-1 overflow-hidden border px-2 text-left text-[11px] font-semibold shadow-2xs transition-shadow hover:shadow-md focus:ring-2 focus:ring-navy/40 focus:outline-none ${STATUS_BAR[it.status]} ${
                                                clippedLeft
                                                    ? "rounded-l-none border-l-0"
                                                    : "rounded-l-md"
                                            } ${clippedRight ? "rounded-r-none border-r-0" : "rounded-r-md"}`}
                                            style={{
                                                left,
                                                width,
                                                ...(it.is_overdue
                                                    ? OVERDUE_STRIPES
                                                    : {}),
                                            }}
                                        >
                                            <span className="truncate">
                                                {it.title}
                                            </span>
                                            {timeText && width > 120 && (
                                                <span className="ml-auto inline-flex shrink-0 items-center gap-0.5 font-normal opacity-80">
                                                    <Clock className="h-2.5 w-2.5" />
                                                    {timeText}
                                                </span>
                                            )}
                                        </button>

                                        {it.can_schedule && (
                                            <button
                                                type="button"
                                                onClick={() => onEdit(it)}
                                                aria-label="Atur jadwal & jam"
                                                title="Edit jadwal & jam"
                                                className="absolute z-[6] rounded bg-surface/85 p-1 text-text-muted backdrop-blur-2xs hover:bg-surface hover:text-navy"
                                                style={{
                                                    left: Math.min(
                                                        left + width + 2,
                                                        nameWidth +
                                                            dayWidth *
                                                                schedule.span -
                                                            24,
                                                    ),
                                                }}
                                            >
                                                <Pencil className="h-3 w-3" />
                                            </button>
                                        )}
                                    </div>
                                );
                            })}
                        </div>
                    ))}

                    {hover && (
                        <div
                            className="pointer-events-none absolute z-30 w-64 rounded-xl border border-border-subtle bg-surface p-2.5 text-xs shadow-lg"
                            style={{
                                left: Math.min(
                                    hover.x + 12,
                                    nameWidth + dayWidth * schedule.span - 260,
                                ),
                                top: hover.y + 36,
                            }}
                        >
                            <p className="font-semibold text-text-primary">
                                {hover.item.title}
                            </p>
                            <p className="mt-1 text-text-muted">
                                {formatRange(
                                    hover.item.start_date,
                                    hover.item.end_date,
                                )}
                                {formatTimeRange(
                                    hover.item.start_time,
                                    hover.item.due_time,
                                )
                                    ? ` · ${formatTimeRange(hover.item.start_time, hover.item.due_time)}`
                                    : ""}
                            </p>
                            <p className="mt-0.5 text-text-muted">
                                Untuk {hover.item.assignee_name}, dari{" "}
                                {hover.item.creator_name}
                            </p>
                            <p className="mt-1.5 inline-flex items-center gap-1.5 font-semibold text-text-primary">
                                <span
                                    className={`h-2 w-2 rounded-full ${STATUS_SWATCH[hover.item.status]}`}
                                />
                                {hover.item.is_overdue
                                    ? `${hover.item.status_label}, terlambat`
                                    : hover.item.status_label}
                            </p>
                        </div>
                    )}
                </div>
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
            title={isCreate ? "Input Jadwal Baru" : "Atur Jadwal & Jam"}
            description={
                isCreate
                    ? "Tambahkan jadwal kerja lengkap dengan jam mulai & selesai ke Minggu Ini dan Timeline."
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
                                placeholder="Contoh: Briefing Tim Live & Cek Stok Gudang"
                                required={isCreate && !description.trim()}
                                className="w-full rounded-xl border border-border-subtle bg-surface px-3 py-2 text-xs outline-none focus:border-navy"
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
                                className="w-full rounded-xl border border-border-subtle bg-surface px-3 py-2 text-xs outline-none focus:border-navy"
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
                            className="w-full rounded-xl border border-border-subtle bg-surface px-2.5 py-2 text-xs outline-none focus:border-navy"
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
                            className="w-full rounded-xl border border-border-subtle bg-surface px-2.5 py-2 text-xs outline-none focus:border-navy"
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
                            className="w-full rounded-xl border border-border-subtle bg-surface px-2.5 py-2 text-xs outline-none focus:border-navy"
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
                            className="w-full rounded-xl border border-border-subtle bg-surface px-2.5 py-2 text-xs outline-none focus:border-navy"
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
                                className="w-full rounded-xl border border-border-subtle bg-surface px-2.5 py-2 text-xs outline-none focus:border-navy"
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
