import { router } from "@inertiajs/react";
import {
    CalendarClock,
    Check,
    ChevronLeft,
    ChevronRight,
    Clock,
    Pencil,
    X,
} from "lucide-react";
import { useEffect, useMemo, useRef, useState } from "react";
import type { TaskPriorityCode, TaskStatusCode } from "@/types";

export type ScheduleItem = {
    id: number;
    title: string;
    status: TaskStatusCode;
    status_label: string;
    priority: TaskPriorityCode;
    category_label: string;
    start_date: string;
    end_date: string;
    due_time: string | null;
    assigned_to: number | null;
    assignee_name: string;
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
    items: ScheduleItem[];
};

// ---------------------------------------------------------------------------
// Tanggal: semua dihitung sebagai tanggal kalender WIB dalam format YYYY-MM-DD.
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

export function ScheduleBoard({
    schedule,
    isOwner,
    onOpenTask,
}: {
    schedule: SchedulePayload;
    isOwner: boolean;
    onOpenTask: (taskId: number) => void;
}) {
    const [editing, setEditing] = useState<ScheduleItem | null>(null);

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

    return (
        <div className="flex min-h-0 flex-1 flex-col">
            {/* Navigasi rentang */}
            <div className="flex flex-wrap items-center justify-between gap-2 border-b border-border-subtle px-3 py-2.5 sm:px-4">
                <div className="flex items-center gap-1.5">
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
                </div>
            </div>

            {schedule.mode === "week" ? (
                <WeekView
                    schedule={schedule}
                    onOpenTask={onOpenTask}
                    onToggleDone={toggleDone}
                    onEdit={setEditing}
                />
            ) : (
                <TimelineView
                    schedule={schedule}
                    onOpenTask={onOpenTask}
                    onEdit={setEditing}
                />
            )}

            {editing && (
                <ScheduleEditModal
                    item={editing}
                    onClose={() => setEditing(null)}
                />
            )}
        </div>
    );
}

function Legend() {
    return (
        <div className="hidden flex-wrap items-center gap-x-3 gap-y-1 text-[11px] text-text-muted md:flex">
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
// Minggu Ini: to-do per hari, Senin sampai Minggu.
// ---------------------------------------------------------------------------

function WeekView({
    schedule,
    onOpenTask,
    onToggleDone,
    onEdit,
}: {
    schedule: SchedulePayload;
    onOpenTask: (id: number) => void;
    onToggleDone: (item: ScheduleItem) => void;
    onEdit: (item: ScheduleItem) => void;
}) {
    const days = useMemo(
        () => Array.from({ length: 7 }, (_, i) => addDays(schedule.from, i)),
        [schedule.from],
    );
    const scrollRef = useRef<HTMLDivElement | null>(null);

    // Di HP hari-hari tersusun ke bawah: langsung tampilkan hari ini.
    useEffect(() => {
        const box = scrollRef.current;
        const today = box?.querySelector<HTMLElement>("[data-today='1']");
        if (box && today && window.innerWidth < 1280) {
            box.scrollTop = Math.max(0, today.offsetTop - 12);
        }
    }, [schedule.from]);

    return (
        <div
            ref={scrollRef}
            className="relative min-h-0 flex-1 overflow-y-auto p-3 sm:p-4"
        >
            <div className="grid grid-cols-1 gap-3 md:grid-cols-2 xl:grid-cols-7">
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
                            className={`flex min-h-[120px] flex-col rounded-xl border bg-surface ${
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
                            </header>

                            <ul className="flex-1 space-y-1.5 p-2">
                                {items.length === 0 ? (
                                    <li className="px-1 py-3 text-center text-[11px] text-text-muted">
                                        {isPast
                                            ? "Tidak ada tugas"
                                            : "Belum ada tugas"}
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
                                                        <p className="mt-0.5 truncate text-[11px] opacity-80">
                                                            {it.assignee_name}
                                                            {it.due_time
                                                                ? ` · ${it.due_time}`
                                                                : ""}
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
                                                            aria-label="Atur jadwal"
                                                            className="rounded p-0.5 opacity-60 hover:bg-black/5 hover:opacity-100 sm:opacity-0 sm:group-hover:opacity-70"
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
        </div>
    );
}

// ---------------------------------------------------------------------------
// Timeline: Gantt chart per staf. Satu baris per NOT, batang dari mulai sampai selesai.
// ---------------------------------------------------------------------------

const DAY_WIDTH: Record<number, number> = { 7: 96, 14: 64, 31: 40 };

function TimelineView({
    schedule,
    onOpenTask,
    onEdit,
}: {
    schedule: SchedulePayload;
    onOpenTask: (id: number) => void;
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
    const [nameWidth] = useState(() =>
        typeof window !== "undefined" && window.innerWidth < 640 ? 116 : 168,
    );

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
                    Belum ada tugas di rentang ini
                </p>
                <p className="mt-1 text-xs text-text-muted">
                    Buat tugas lalu atur tanggal mulai dan selesai supaya muncul
                    di Timeline.
                </p>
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
                                            {it.due_time && width > 110 && (
                                                <span className="ml-auto inline-flex shrink-0 items-center gap-0.5 font-normal opacity-75">
                                                    <Clock className="h-2.5 w-2.5" />
                                                    {it.due_time}
                                                </span>
                                            )}
                                        </button>

                                        {it.can_schedule && (
                                            <button
                                                type="button"
                                                onClick={() => onEdit(it)}
                                                aria-label="Atur jadwal"
                                                title="Atur jadwal"
                                                className="absolute z-[6] rounded p-1 text-text-muted hover:bg-surface hover:text-navy"
                                                style={{
                                                    left: left + width + 2,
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
                            className="pointer-events-none absolute z-30 w-60 rounded-xl border border-border-subtle bg-surface p-2.5 text-xs shadow-lg"
                            style={{
                                left: Math.min(
                                    hover.x + 12,
                                    nameWidth + dayWidth * schedule.span - 250,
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
                                {hover.item.due_time
                                    ? `, batas ${hover.item.due_time} WIB`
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

export function ScheduleEditModal({
    item,
    onClose,
}: {
    item: Pick<
        ScheduleItem,
        "id" | "title" | "start_date" | "end_date" | "due_time"
    >;
    onClose: () => void;
}) {
    const [start, setStart] = useState(item.start_date);
    const [end, setEnd] = useState(item.end_date);
    const [due, setDue] = useState(item.due_time ?? "");
    const [error, setError] = useState<string | null>(null);
    const [saving, setSaving] = useState(false);

    const save = (e: React.FormEvent) => {
        e.preventDefault();
        if (end < start) {
            setError("Tanggal selesai tidak boleh sebelum tanggal mulai.");
            return;
        }
        setSaving(true);
        router.patch(
            `/tasks/${item.id}/schedule`,
            { start_date: start, end_date: end, due_time: due || null },
            {
                preserveScroll: true,
                preserveState: true,
                onSuccess: onClose,
                onError: (errs) =>
                    setError(
                        Object.values(errs)[0] ?? "Jadwal gagal disimpan.",
                    ),
                onFinish: () => setSaving(false),
            },
        );
    };

    const length = diffDays(start, end) + 1;

    return (
        <div
            className="fixed inset-0 z-50 flex items-end justify-center bg-slate-950/50 sm:items-center sm:p-4"
            role="dialog"
            aria-modal="true"
        >
            <div className="fixed inset-0" onClick={onClose} />
            <form
                onSubmit={save}
                className="relative z-10 w-full max-w-sm rounded-t-3xl border border-border-subtle bg-surface p-5 shadow-2xl sm:rounded-2xl"
            >
                <div className="mb-3 flex items-start justify-between gap-3">
                    <div className="min-w-0">
                        <h2 className="text-base font-semibold text-text-primary">
                            Atur jadwal
                        </h2>
                        <p className="mt-0.5 truncate text-xs text-text-muted">
                            {item.title}
                        </p>
                    </div>
                    <button
                        type="button"
                        onClick={onClose}
                        aria-label="Tutup"
                        className="rounded-lg p-1 text-text-muted hover:bg-surface-muted"
                    >
                        <X className="h-4 w-4" />
                    </button>
                </div>

                <div className="grid grid-cols-2 gap-2.5">
                    <label className="block">
                        <span className="mb-1 block text-[11px] font-semibold text-text-muted">
                            Mulai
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
                            Selesai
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
                    <label className="col-span-2 block">
                        <span className="mb-1 block text-[11px] font-semibold text-text-muted">
                            Batas jam di hari terakhir, WIB
                        </span>
                        <input
                            type="time"
                            value={due}
                            onChange={(e) => setDue(e.target.value)}
                            className="w-full rounded-xl border border-border-subtle bg-surface px-2.5 py-2 text-xs outline-none focus:border-navy"
                        />
                    </label>
                </div>

                <p className="mt-2.5 text-xs text-text-muted">
                    {length > 0
                        ? `Durasi ${length} hari, ${formatRange(start, end)}.`
                        : ""}
                </p>
                {error && (
                    <p className="mt-1.5 text-xs font-semibold text-rose-600">
                        {error}
                    </p>
                )}

                <div className="mt-4 flex justify-end gap-2">
                    <button
                        type="button"
                        onClick={onClose}
                        className="h-9 rounded-lg border border-border-subtle px-3.5 text-xs font-semibold text-text-muted"
                    >
                        Batal
                    </button>
                    <button
                        type="submit"
                        disabled={saving}
                        className="h-9 rounded-lg bg-navy px-3.5 text-xs font-semibold text-white hover:bg-navy-hover disabled:opacity-60"
                    >
                        Simpan jadwal
                    </button>
                </div>
            </form>
        </div>
    );
}
