import { router } from "@inertiajs/react";
import {
    ArrowUpRight,
    CalendarClock,
    Check,
    ChevronLeft,
    ChevronRight,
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

type FocusSection = "all" | "tasks" | "assistant" | "technical";
type AiCategoryFilter = "all" | "report" | "live" | "content" | "stock";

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
    const [focusSection, setFocusSection] = useState<FocusSection>("all");
    const [aiCategory, setAiCategory] = useState<AiCategoryFilter>("all");
    const [detail, setDetail] = useState<DayDetailModal>(null);
    const canEdit = schedule.can_edit ?? isOwner;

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

    const showTasks = focusSection === "all" || focusSection === "tasks";
    const showAssistant =
        focusSection === "all" || focusSection === "assistant";
    const showTechnical =
        focusSection === "all" || focusSection === "technical";
    const totalAll =
        schedule.items.length +
        assistantReports.length +
        technicalIssues.length;

    return (
        <div className="flex min-h-0 flex-1 flex-col">
            {/* Baris 1: Navigasi tanggal, rentang Timeline, dan tombol input jadwal */}
            <div className="flex flex-wrap items-center justify-between gap-2 border-b border-border-subtle bg-surface px-3 py-2.5 sm:px-4">
                <div className="flex flex-wrap items-center gap-1.5">
                    <button
                        type="button"
                        onClick={() =>
                            go({ from: addDays(schedule.from, -step) })
                        }
                        aria-label="Sebelumnya"
                        className="inline-flex h-8 w-8 items-center justify-center rounded-lg border border-border-subtle bg-surface text-text-muted transition-colors hover:border-navy/35 hover:text-navy"
                    >
                        <ChevronLeft className="h-4 w-4" />
                    </button>
                    <button
                        type="button"
                        onClick={() => go({ from: schedule.today })}
                        className="h-8 rounded-lg border border-border-subtle bg-surface px-2.5 text-xs font-semibold text-text-primary transition-colors hover:border-navy/35 hover:bg-surface-muted"
                    >
                        Minggu ini
                    </button>
                    <button
                        type="button"
                        onClick={() =>
                            go({ from: addDays(schedule.from, step) })
                        }
                        aria-label="Berikutnya"
                        className="inline-flex h-8 w-8 items-center justify-center rounded-lg border border-border-subtle bg-surface text-text-muted transition-colors hover:border-navy/35 hover:text-navy"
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
                        <div className="inline-flex rounded-xl border border-border-subtle bg-surface-muted/70 p-0.5">
                            {[
                                { v: 7, l: "1 minggu" },
                                { v: 14, l: "2 minggu" },
                                { v: 31, l: "1 bulan" },
                            ].map((o) => (
                                <button
                                    key={o.v}
                                    type="button"
                                    onClick={() => go({ span: o.v })}
                                    className={`h-7 rounded-lg px-2.5 text-xs font-medium transition-colors ${
                                        schedule.span === o.v
                                            ? "bg-navy text-white shadow-2xs"
                                            : "text-text-muted hover:text-text-primary"
                                    }`}
                                >
                                    {o.l}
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
                            className="inline-flex h-8 items-center gap-1.5 rounded-xl bg-navy px-3 text-xs font-semibold text-white transition-colors hover:bg-navy-hover"
                        >
                            <Plus className="h-3.5 w-3.5" />
                            Input Jadwal
                        </button>
                    ) : (
                        <div className="flex items-center gap-1.5">
                            <span className="inline-flex h-8 items-center gap-1 rounded-xl bg-surface-muted px-2.5 text-[11px] font-semibold text-text-muted">
                                <Lock className="h-3 w-3" />
                                Lihat saja
                            </span>
                            <button
                                type="button"
                                onClick={() => requestAccess("schedule.manage")}
                                className="inline-flex h-8 items-center gap-1.5 rounded-xl border border-border-subtle bg-surface px-2.5 text-xs font-semibold text-text-primary transition-colors hover:border-navy/35 hover:bg-surface-muted"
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

            {/* Baris 2: Filter terpadu (Minggu Ini & Timeline) + pintasan grup */}
            <div className="flex flex-wrap items-center justify-between gap-2 border-b border-border-subtle/80 bg-surface-muted/30 px-3 py-2 sm:px-4">
                <div className="no-scrollbar flex items-center gap-1.5 overflow-x-auto pb-0.5">
                    {(
                        [
                            {
                                key: "all",
                                label: "Semua",
                                count: totalAll,
                            },
                            {
                                key: "tasks",
                                label: "Tugas",
                                count: schedule.items.length,
                            },
                            {
                                key: "assistant",
                                label: "Asisten Junso",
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
                                <span
                                    className={`rounded-full px-1.5 py-px text-[10.5px] font-semibold tabular-nums ${
                                        active
                                            ? "bg-white/15 text-white"
                                            : "bg-surface-muted text-text-muted"
                                    }`}
                                >
                                    {tab.count}
                                </span>
                            </button>
                        );
                    })}

                    {focusSection === "assistant" &&
                        assistantReports.length > 0 && (
                            <div className="ml-1 flex items-center gap-1 border-l border-border-subtle pl-2">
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
                                        className={`h-7 shrink-0 rounded-lg px-2.5 text-[11px] font-medium transition-colors ${
                                            aiCategory === c.k
                                                ? "bg-indigo-100 text-navy ring-1 ring-navy/25"
                                                : "bg-surface text-text-muted ring-1 ring-border-subtle hover:text-text-primary"
                                        }`}
                                    >
                                        {c.l}
                                    </button>
                                ))}
                            </div>
                        )}
                </div>

                <div className="flex flex-wrap items-center gap-2">
                    {showTasks && schedule.items.length > 0 && <Legend />}
                    <div className="flex items-center gap-1.5">
                        {schedule.assistant_room_id && (
                            <button
                                type="button"
                                onClick={() =>
                                    onOpenTask(schedule.assistant_room_id!)
                                }
                                className="inline-flex h-8 items-center gap-1.5 rounded-xl border border-border-subtle bg-surface px-2.5 text-[11.5px] font-medium text-text-secondary transition-colors hover:border-navy/35 hover:text-navy"
                            >
                                <GroupRoomAvatar
                                    type="daily_assistant"
                                    size={16}
                                />
                                <span>Asisten Junso</span>
                                <ArrowUpRight className="h-3 w-3 opacity-70" />
                            </button>
                        )}
                        {schedule.technical_room_id && (
                            <button
                                type="button"
                                onClick={() =>
                                    onOpenTask(schedule.technical_room_id!)
                                }
                                className="inline-flex h-8 items-center gap-1.5 rounded-xl border border-border-subtle bg-surface px-2.5 text-[11.5px] font-medium text-text-secondary transition-colors hover:border-teal-600/40 hover:text-teal-800"
                            >
                                <GroupRoomAvatar
                                    type="tech_support"
                                    size={16}
                                />
                                <span>Masalah Teknis</span>
                                <ArrowUpRight className="h-3 w-3 opacity-70" />
                            </button>
                        )}
                    </div>
                </div>
            </div>

            {schedule.mode === "week" ? (
                <WeekView
                    schedule={schedule}
                    canEdit={canEdit}
                    focusSection={focusSection}
                    showTasks={showTasks}
                    showAssistant={showAssistant}
                    showTechnical={showTechnical}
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
                <TimelineView
                    schedule={schedule}
                    canEdit={canEdit}
                    focusSection={focusSection}
                    showTasks={showTasks}
                    showAssistant={showAssistant}
                    showTechnical={showTechnical}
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
                            <RichMessage
                                text={detail.item.body}
                                collapseAfter={60}
                                className="text-[13px] leading-relaxed text-text-primary"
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
        <div className="hidden flex-wrap items-center gap-x-2.5 gap-y-1 text-[11px] text-text-muted xl:flex">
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
// Minggu Ini: 7 kotak harian (Senin sampai Minggu) berisi Tugas, Asisten Junso, dan Masalah Teknis.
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

function assistantCardAccent(kind: string): string {
    switch (kind) {
        case "daily_report":
            return "border-l-navy border-indigo-200/80 bg-indigo-50/35 hover:border-indigo-300 hover:bg-indigo-50/75";
        case "evening_recap":
            return "border-l-slate-500 border-slate-200 bg-slate-50/60 hover:border-slate-300 hover:bg-slate-100/70";
        case "live":
            return "border-l-rose-500 border-rose-200/80 bg-rose-50/35 hover:border-rose-300 hover:bg-rose-50/75";
        case "content":
            return "border-l-sky-600 border-sky-200/80 bg-sky-50/35 hover:border-sky-300 hover:bg-sky-50/75";
        case "stock":
            return "border-l-amber-500 border-amber-200/80 bg-amber-50/40 hover:border-amber-300 hover:bg-amber-50/80";
        default:
            return "border-l-navy/60 border-border-subtle bg-surface-muted/35 hover:border-navy/35 hover:bg-surface-muted/70";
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
    return bodyLines.slice(0, 2).join(" · ");
}

type DayDetailModal =
    | { kind: "assistant"; item: ScheduleAssistantReport }
    | { kind: "technical"; item: ScheduleTechnicalIssue }
    | null;

function WeekView({
    schedule,
    canEdit,
    focusSection,
    showTasks,
    showAssistant,
    showTechnical,
    assistantReports,
    technicalIssues,
    onOpenTask,
    onOpenDetail,
    onToggleDone,
    onCreateForDay,
    onEdit,
}: {
    schedule: SchedulePayload;
    canEdit: boolean;
    focusSection: FocusSection;
    showTasks: boolean;
    showAssistant: boolean;
    showTechnical: boolean;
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

    // Di HP hari-hari tersusun ke bawah: langsung tampilkan hari ini.
    useEffect(() => {
        const box = scrollRef.current;
        const today = box?.querySelector<HTMLElement>("[data-today='1']");
        if (box && today && window.innerWidth < 1280) {
            box.scrollTop = Math.max(0, today.offsetTop - 12);
        }
    }, [schedule.from]);

    const emptyLabel = (isPast: boolean): string => {
        if (focusSection === "tasks") {
            return isPast ? "Tidak ada tugas" : "Belum ada tugas";
        }
        if (focusSection === "assistant") {
            return "Tidak ada laporan Asisten Junso";
        }
        if (focusSection === "technical") {
            return "Tidak ada kendala IT";
        }
        return isPast ? "Tidak ada aktivitas" : "Belum ada jadwal";
    };

    return (
        <div
            ref={scrollRef}
            className="relative flex min-h-0 flex-1 flex-col overflow-y-auto bg-surface-muted/30 p-3 sm:p-4"
        >
            <div className="grid flex-1 grid-cols-1 gap-2.5 md:grid-cols-2 xl:grid-cols-7">
                {days.map((day) => {
                    const dayTasks = showTasks
                        ? schedule.items.filter(
                              (it) =>
                                  it.start_date <= day && it.end_date >= day,
                          )
                        : [];
                    const dayAi = showAssistant ? (aiByDay.get(day) ?? []) : [];
                    const dayTech = showTechnical
                        ? (techByDay.get(day) ?? [])
                        : [];
                    const totalEntries =
                        dayTasks.length + dayAi.length + dayTech.length;
                    const isToday = day === schedule.today;
                    const isPast = day < schedule.today;
                    const doneCount = dayTasks.filter((it) =>
                        isDone(it.status),
                    ).length;
                    const headerCountText =
                        dayTasks.length > 0 &&
                        dayAi.length === 0 &&
                        dayTech.length === 0
                            ? `${doneCount}/${dayTasks.length}`
                            : `${totalEntries}`;
                    const headerTitle = `${dayTasks.length} tugas · ${dayAi.length} laporan Asisten Junso · ${dayTech.length} masalah teknis`;

                    return (
                        <section
                            key={day}
                            data-today={isToday ? "1" : undefined}
                            className={`flex min-h-[200px] flex-col overflow-hidden rounded-xl border bg-surface shadow-2xs xl:min-h-[460px] xl:max-h-[680px] ${
                                isToday
                                    ? "border-navy shadow-[0_0_0_1px_var(--color-navy)]"
                                    : "border-border-subtle"
                            }`}
                        >
                            <header
                                className={`flex shrink-0 items-center justify-between gap-2 border-b px-3 py-2 ${
                                    isToday
                                        ? "border-navy/20 bg-navy text-white"
                                        : "border-border-subtle bg-surface-muted/50"
                                }`}
                            >
                                <div className="min-w-0">
                                    <p
                                        className={`truncate text-xs font-semibold ${isToday ? "text-white" : "text-text-primary"}`}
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
                                <div className="flex shrink-0 items-center gap-1">
                                    {totalEntries > 0 && (
                                        <span
                                            title={headerTitle}
                                            className={`rounded-full px-2 py-0.5 text-[11px] font-semibold tabular-nums ${
                                                isToday
                                                    ? "bg-white/15 text-white"
                                                    : "bg-surface text-text-secondary ring-1 ring-border-subtle"
                                            }`}
                                        >
                                            {headerCountText}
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

                            <ul className="flex-1 space-y-2 overflow-y-auto p-2">
                                {totalEntries === 0 ? (
                                    <li className="flex h-full min-h-[120px] flex-col items-center justify-center gap-1.5 px-2 py-6 text-center text-[11px] text-text-muted">
                                        <span>{emptyLabel(isPast)}</span>
                                        {canEdit && showTasks && (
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
                                                                onOpenTask(
                                                                    it.id,
                                                                )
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
                                                                {
                                                                    it.assignee_name
                                                                }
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
                                                                aria-label="Atur jadwal dan jam"
                                                                title="Edit jadwal dan jam"
                                                                className="rounded p-0.5 opacity-75 hover:bg-black/5 hover:opacity-100 lg:opacity-0 lg:group-hover:opacity-70"
                                                            >
                                                                <Pencil className="h-3 w-3" />
                                                            </button>
                                                        )}
                                                    </div>
                                                </li>
                                            );
                                        })}

                                        {/* 2. Laporan Grup Asisten Junso pada hari ini */}
                                        {dayAi.map((rep) => {
                                            const excerpt =
                                                assistantExcerpt(rep);
                                            return (
                                                <li key={`ai-${rep.id}`}>
                                                    <button
                                                        type="button"
                                                        onClick={() =>
                                                            onOpenDetail({
                                                                kind: "assistant",
                                                                item: rep,
                                                            })
                                                        }
                                                        className={`group block w-full rounded-lg border border-l-[3px] px-2.5 py-2 text-left transition-all hover:shadow-2xs ${assistantCardAccent(rep.kind)}`}
                                                    >
                                                        <div className="flex items-center justify-between gap-1.5">
                                                            <span
                                                                className={`inline-flex max-w-[74%] items-center gap-1 truncate rounded-md border px-1.5 py-px text-[10px] font-semibold ${assistantKindBadge(rep.kind)}`}
                                                            >
                                                                <GroupRoomAvatar
                                                                    type="daily_assistant"
                                                                    size={12}
                                                                />
                                                                <span className="truncate">
                                                                    {
                                                                        rep.kind_label
                                                                    }
                                                                </span>
                                                            </span>
                                                            <span className="shrink-0 text-[10px] font-medium text-text-muted tabular-nums">
                                                                {rep.time_wib}
                                                            </span>
                                                        </div>
                                                        <p className="mt-1.5 line-clamp-2 text-[11.5px] font-semibold leading-snug text-text-primary group-hover:text-navy">
                                                            {rep.title}
                                                        </p>
                                                        {excerpt !== "" && (
                                                            <p className="mt-1 line-clamp-2 text-[10.5px] leading-relaxed text-text-secondary">
                                                                {excerpt}
                                                            </p>
                                                        )}
                                                    </button>
                                                </li>
                                            );
                                        })}

                                        {/* 3. Laporan Grup Masalah Teknis pada hari ini */}
                                        {dayTech.map((iss) => (
                                            <li key={`tech-${iss.id}`}>
                                                <button
                                                    type="button"
                                                    onClick={() =>
                                                        onOpenDetail({
                                                            kind: "technical",
                                                            item: iss,
                                                        })
                                                    }
                                                    className="group block w-full rounded-lg border border-teal-200/85 border-l-[3px] border-l-teal-600 bg-teal-50/40 px-2.5 py-2 text-left transition-all hover:border-teal-400 hover:bg-teal-50/80 hover:shadow-2xs"
                                                >
                                                    <div className="flex items-center justify-between gap-1.5">
                                                        <span className="inline-flex max-w-[74%] items-center gap-1 truncate rounded-md border border-teal-200 bg-white/85 px-1.5 py-px text-[10px] font-semibold text-teal-800">
                                                            <GroupRoomAvatar
                                                                type="tech_support"
                                                                size={12}
                                                            />
                                                            <span className="truncate">
                                                                Masalah Teknis
                                                            </span>
                                                        </span>
                                                        <span className="shrink-0 text-[10px] font-medium text-text-muted tabular-nums">
                                                            {iss.time_wib}
                                                        </span>
                                                    </div>
                                                    <div className="mt-1.5 flex items-center gap-1">
                                                        <span className="truncate text-[11.5px] font-semibold text-text-primary">
                                                            {iss.sender_name}
                                                        </span>
                                                        <span
                                                            className={`shrink-0 rounded border px-1 py-px text-[9.5px] font-semibold ${techRoleBadge(iss.sender_role)}`}
                                                        >
                                                            {
                                                                iss.sender_role_label
                                                            }
                                                        </span>
                                                    </div>
                                                    <p className="mt-1 line-clamp-2 text-[10.5px] leading-relaxed text-text-secondary">
                                                        {iss.message}
                                                    </p>
                                                    {iss.has_attachment && (
                                                        <span className="mt-1 inline-flex max-w-full items-center gap-1 truncate rounded bg-white/80 px-1.5 py-px text-[10px] text-teal-800">
                                                            <Paperclip className="h-2.5 w-2.5 shrink-0" />
                                                            <span className="truncate">
                                                                {iss.attachment_name ||
                                                                    "Lampiran"}
                                                            </span>
                                                        </span>
                                                    )}
                                                </button>
                                            </li>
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
    schedule,
    canEdit,
    focusSection,
    showTasks,
    showAssistant,
    showTechnical,
    assistantReports,
    technicalIssues,
    onOpenTask,
    onOpenDetail,
    onCreate,
    onEdit,
}: {
    schedule: SchedulePayload;
    canEdit: boolean;
    focusSection: FocusSection;
    showTasks: boolean;
    showAssistant: boolean;
    showTechnical: boolean;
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
        groups.length > 0 || visibleAiLanes.length > 0 || visibleTechCount > 0;

    const gridCols = `${nameWidth}px repeat(${schedule.span}, minmax(${dayWidth}px, 1fr))`;
    const minTotalWidth = nameWidth + dayWidth * schedule.span;
    const isDense = schedule.span >= 31;

    if (!hasAnything) {
        return (
            <div className="flex flex-1 flex-col items-center justify-center bg-surface-muted/20 p-10 text-center">
                <CalendarClock className="mb-2.5 h-8 w-8 text-text-muted/55" />
                <p className="text-sm font-semibold text-text-primary">
                    {focusSection === "assistant"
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
                {canEdit && focusSection !== "technical" && (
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
        <div className="relative min-h-0 flex-1 overflow-auto bg-surface">
            <div
                style={{ minWidth: minTotalWidth }}
                className="relative w-full"
            >
                {/* Kepala tanggal sticky */}
                <div
                    style={{ gridTemplateColumns: gridCols }}
                    className="sticky top-0 z-20 grid border-b border-border-subtle bg-surface shadow-2xs"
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
                                        ? "bg-navy/[0.06]"
                                        : weekend
                                          ? "bg-surface-muted/60"
                                          : ""
                                }`}
                            >
                                <p
                                    className={`text-[10px] ${isToday ? "font-bold text-navy" : "text-text-muted"}`}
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

                {/* 1. Lini Masa Laporan Asisten Junso */}
                {visibleAiLanes.length > 0 && (
                    <div>
                        <div className="flex items-center justify-between border-b border-border-subtle bg-indigo-50/55 px-3 py-2">
                            <div className="sticky left-3 flex items-center gap-2">
                                <GroupRoomAvatar
                                    type="daily_assistant"
                                    size={20}
                                />
                                <span className="text-xs font-semibold text-navy">
                                    Asisten Junso
                                </span>
                                <span className="rounded-full bg-white px-2 py-px text-[10.5px] font-semibold text-navy tabular-nums ring-1 ring-navy/15">
                                    {assistantReports.length}
                                </span>
                                <span className="hidden text-[11px] text-text-muted sm:inline">
                                    · Klik item untuk membaca detail laporan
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
                                        className={`h-2 w-2 shrink-0 rounded-full ${lane.dotCls}`}
                                    />
                                    <span className="min-w-0 flex-1 truncate text-xs font-medium text-text-primary">
                                        {lane.label}
                                    </span>
                                    <span className="shrink-0 rounded-full bg-surface-muted px-1.5 py-px text-[10px] font-semibold text-text-muted tabular-nums">
                                        {lane.count}
                                    </span>
                                </div>

                                {days.map((d) => {
                                    const dow = dayOfWeek(d);
                                    const weekend = dow === 0 || dow === 6;
                                    const isToday = d === schedule.today;
                                    const list = lane.byDay.get(d) ?? [];

                                    return (
                                        <div
                                            key={d}
                                            className={`flex min-h-[46px] flex-col justify-center gap-1 border-r border-border-subtle/50 p-1 ${
                                                isToday
                                                    ? "bg-navy/[0.035]"
                                                    : weekend
                                                      ? "bg-surface-muted/35"
                                                      : ""
                                            }`}
                                        >
                                            {list.map((rep) => (
                                                <button
                                                    key={rep.id}
                                                    type="button"
                                                    onClick={() =>
                                                        onOpenDetail({
                                                            kind: "assistant",
                                                            item: rep,
                                                        })
                                                    }
                                                    title={`${rep.time_wib} WIB · ${rep.title}`}
                                                    className={`w-full rounded-md border px-1.5 py-1 text-left transition-all hover:shadow-2xs ${lane.pillCls}`}
                                                >
                                                    <div className="flex items-center justify-between gap-1">
                                                        <span className="truncate text-[10px] font-semibold tabular-nums">
                                                            {rep.time_wib}
                                                        </span>
                                                        {!isDense && (
                                                            <span className="truncate text-[9.5px] opacity-80">
                                                                {rep.kind_label}
                                                            </span>
                                                        )}
                                                    </div>
                                                    {!isDense && (
                                                        <p className="mt-0.5 truncate text-[10.5px] font-medium leading-tight">
                                                            {rep.title}
                                                        </p>
                                                    )}
                                                </button>
                                            ))}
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
                        <div className="flex items-center justify-between border-b border-border-subtle bg-teal-50/55 px-3 py-2">
                            <div className="sticky left-3 flex items-center gap-2">
                                <GroupRoomAvatar
                                    type="tech_support"
                                    size={20}
                                />
                                <span className="text-xs font-semibold text-teal-900">
                                    Masalah Teknis
                                </span>
                                <span className="rounded-full bg-white px-2 py-px text-[10.5px] font-semibold text-teal-800 tabular-nums ring-1 ring-teal-200">
                                    {visibleTechCount}
                                </span>
                            </div>
                        </div>

                        <div
                            style={{ gridTemplateColumns: gridCols }}
                            className="grid border-b border-border-subtle/70"
                        >
                            <div className="sticky left-0 z-10 flex items-center gap-2 border-r border-border-subtle bg-surface px-3 py-2">
                                <span className="h-2 w-2 shrink-0 rounded-full bg-teal-600" />
                                <span className="min-w-0 flex-1 truncate text-xs font-medium text-text-primary">
                                    Laporan Kendala IT
                                </span>
                                <span className="shrink-0 rounded-full bg-surface-muted px-1.5 py-px text-[10px] font-semibold text-text-muted tabular-nums">
                                    {visibleTechCount}
                                </span>
                            </div>

                            {days.map((d) => {
                                const dow = dayOfWeek(d);
                                const weekend = dow === 0 || dow === 6;
                                const isToday = d === schedule.today;
                                const list = techByDay.get(d) ?? [];

                                return (
                                    <div
                                        key={d}
                                        className={`flex min-h-[48px] flex-col justify-center gap-1 border-r border-border-subtle/50 p-1 ${
                                            isToday
                                                ? "bg-navy/[0.035]"
                                                : weekend
                                                  ? "bg-surface-muted/35"
                                                  : ""
                                        }`}
                                    >
                                        {list.map((iss) => (
                                            <button
                                                key={iss.id}
                                                type="button"
                                                onClick={() =>
                                                    onOpenDetail({
                                                        kind: "technical",
                                                        item: iss,
                                                    })
                                                }
                                                title={`${iss.sender_name} (${iss.time_wib} WIB): ${iss.message}`}
                                                className="w-full rounded-md border border-teal-200 bg-teal-50/90 px-1.5 py-1 text-left text-teal-900 transition-all hover:border-teal-400 hover:bg-teal-100/80 hover:shadow-2xs"
                                            >
                                                <div className="flex items-center justify-between gap-1">
                                                    <span className="truncate text-[10px] font-semibold tabular-nums">
                                                        {iss.time_wib}
                                                    </span>
                                                    {iss.has_attachment && (
                                                        <Paperclip className="h-2.5 w-2.5 shrink-0 opacity-75" />
                                                    )}
                                                </div>
                                                {!isDense && (
                                                    <p className="mt-0.5 truncate text-[10.5px] font-medium leading-tight">
                                                        {iss.sender_name}:{" "}
                                                        {iss.message}
                                                    </p>
                                                )}
                                            </button>
                                        ))}
                                    </div>
                                );
                            })}
                        </div>
                    </div>
                )}

                {/* 3. Lini Masa Jadwal Tugas per Staf (Gantt Grid Penuh) */}
                {groups.map(([name, items]) => (
                    <div key={name}>
                        <div className="flex items-center border-b border-border-subtle bg-surface-muted/75 px-3 py-1.5">
                            <div className="sticky left-3 flex items-center gap-2">
                                <span className="truncate text-xs font-semibold text-text-primary">
                                    {name}
                                </span>
                                <span className="shrink-0 rounded-full bg-surface px-1.5 text-[10px] font-semibold text-text-muted tabular-nums ring-1 ring-border-subtle">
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
                                                        ? "bg-navy/[0.035]"
                                                        : weekend
                                                          ? "bg-surface-muted/35"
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
                                        className="sticky left-0 z-10 flex h-full items-center gap-1.5 border-r border-border-subtle bg-surface px-3 text-left hover:bg-surface-muted/60"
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
                                            title={`${it.title} · ${formatRange(it.start_date, it.end_date)}${timeText ? ` (${timeText})` : ""} · ${it.status_label}`}
                                            aria-label={`${it.title}, ${formatRange(it.start_date, it.end_date)}, ${it.status_label}`}
                                            className={`flex h-7 min-w-0 flex-1 items-center gap-1 overflow-hidden border px-2 text-left text-[11px] font-semibold shadow-2xs transition-shadow hover:shadow-md focus:ring-2 focus:ring-navy/40 focus:outline-none ${STATUS_BAR[it.status]} ${
                                                clippedLeft
                                                    ? "rounded-l-none border-l-0"
                                                    : "rounded-l-md"
                                            } ${clippedRight ? "rounded-r-none border-r-0" : "rounded-r-md"}`}
                                            style={
                                                it.is_overdue
                                                    ? OVERDUE_STRIPES
                                                    : undefined
                                            }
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
