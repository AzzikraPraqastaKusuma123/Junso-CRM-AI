import { usePage } from "@inertiajs/react";
import {
    AlertTriangle,
    Camera,
    Check,
    ChevronLeft,
    ChevronRight,
    Clock,
    FileSpreadsheet,
    FileText,
    Minus,
    X,
} from "lucide-react";
import { useEffect, useMemo, useState } from "react";
import type {
    ExcelExportMeta,
    MonthStat,
    RecapData,
    RecapDay,
    RecordView,
} from "@/components/attendance/types";
import { SectionCard, btn } from "@/components/ui";

const WEEKDAYS = ["Sen", "Sel", "Rab", "Kam", "Jum", "Sab", "Min"] as const;
const MONTH_NAMES = [
    "Januari",
    "Februari",
    "Maret",
    "April",
    "Mei",
    "Juni",
    "Juli",
    "Agustus",
    "September",
    "Oktober",
    "November",
    "Desember",
];

function dotTime(val: string | null): string {
    if (!val) return "—";
    return val.replace(":", ".").slice(0, 5);
}

function shiftMonth(month: string, delta: number): string {
    const [y, m] = month.split("-").map(Number);
    const d = new Date(y, m - 1 + delta, 1);
    return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, "0")}`;
}

type DayKind = "on_time" | "late" | "absent" | "leave" | "off" | "empty";

type CalendarCellData = {
    date: string;
    dayNum: number;
    dateLabel: string;
    kind: DayKind;
    statusLabel: string;
    checkIn: string | null;
    checkOut: string | null;
    photoIn: string | null;
    photoOut: string | null;
    outFlag: boolean;
    lateMinutes: number;
    note: string | null;
};

function classifyState(state: string): DayKind {
    if (state === "on_time" || state === "field") return "on_time";
    if (state === "late") return "late";
    if (state === "absent") return "absent";
    if (
        state === "excused" ||
        state === "sick" ||
        state === "leave" ||
        state === "request"
    ) {
        return "leave";
    }
    if (state === "off") return "off";
    return "empty";
}

function DayMark({ kind, selected }: { kind: DayKind; selected: boolean }) {
    const cls = selected
        ? "h-3 w-3 text-white"
        : kind === "on_time"
          ? "h-3 w-3 text-success"
          : kind === "late"
            ? "h-3 w-3 text-danger"
            : kind === "absent"
              ? "h-3 w-3 text-text-secondary"
              : kind === "leave"
                ? "h-3 w-3 text-navy"
                : "h-3 w-3 text-text-muted";

    switch (kind) {
        case "on_time":
            return <Check className={cls} aria-hidden />;
        case "late":
            return <Clock className={cls} aria-hidden />;
        case "absent":
            return <X className={cls} aria-hidden />;
        case "leave":
            return <FileText className={cls} aria-hidden />;
        case "off":
            return <Minus className={cls} aria-hidden />;
        default:
            return <span className="h-3 w-3" aria-hidden />;
    }
}

/** Satu kotak foto absen: foto bisa diketuk untuk diperbesar, atau keterangan bila belum ada foto. */
function PhotoSlot({
    label,
    time,
    src,
    emptyText,
    flagged,
    dateLabel,
    onPhoto,
}: {
    label: string;
    time: string | null;
    src: string | null;
    emptyText: string;
    flagged?: boolean;
    dateLabel: string;
    onPhoto: (src: string) => void;
}) {
    return (
        <figure className="min-w-0 space-y-1.5">
            <figcaption className="flex items-baseline justify-between gap-2 text-[13px]">
                <span className="font-medium text-text-secondary">{label}</span>
                <span className="text-text-muted tabular-nums">
                    {time ? `${dotTime(time)} WIB` : "—"}
                </span>
            </figcaption>
            {src ? (
                <button
                    type="button"
                    onClick={() => onPhoto(src)}
                    className={`relative block aspect-[4/3] w-full overflow-hidden rounded-lg border ${
                        flagged ? "border-amber-400" : "border-border-subtle"
                    }`}
                    aria-label={`Lihat foto ${label.toLowerCase()} ${dateLabel}`}
                >
                    <img
                        src={src}
                        alt={`Foto ${label.toLowerCase()} ${dateLabel}`}
                        className="h-full w-full object-cover"
                        loading="lazy"
                    />
                    {flagged && (
                        <span className="absolute inset-x-0 bottom-0 inline-flex items-center gap-1 bg-amber-400/95 px-2 py-0.5 text-[12px] font-medium text-amber-950">
                            <AlertTriangle className="h-3 w-3" aria-hidden />
                            Perlu dicek Owner
                        </span>
                    )}
                </button>
            ) : (
                <div className="flex aspect-[4/3] w-full flex-col items-center justify-center gap-1 rounded-lg border border-dashed border-border-subtle bg-surface-muted/50 px-2 text-center text-[13px] text-text-muted">
                    <Camera className="h-4 w-4" aria-hidden />
                    {emptyText}
                </div>
            )}
        </figure>
    );
}

/**
 * Kalender absensi: riwayat setiap tanggal dengan foto masuk dan foto pulang.
 * Bisa mundur ke bulan sebelumnya; data bulan lain diambil dari rekap server.
 */
export function MonthCalendarCard({
    month,
    stats,
    history,
    todayDate,
    excelExport,
    onPhoto,
    className = "",
}: {
    month: string;
    stats: MonthStat | null;
    history: RecordView[];
    todayDate: string;
    excelExport?: ExcelExportMeta;
    onPhoto: (src: string) => void;
    className?: string;
}) {
    const page = usePage<{ auth: { user: { id: number } | null } }>();
    const userId = page.props.auth.user?.id ?? null;
    const [viewMonth, setViewMonth] = useState<string>(month);
    const [recap, setRecap] = useState<RecapData | null>(null);
    const [loading, setLoading] = useState(false);
    const isCurrent = viewMonth === month;

    useEffect(() => {
        setViewMonth(month);
    }, [month]);

    useEffect(() => {
        if (!userId) return;
        let alive = true;
        setLoading(true);
        fetch(
            `/absensi/rekap/${userId}?bulan=${encodeURIComponent(viewMonth)}`,
            {
                credentials: "same-origin",
                headers: { Accept: "application/json" },
            },
        )
            .then(async (res) => {
                if (!res.ok) return;
                const data = (await res.json()) as RecapData;
                if (alive) setRecap(data);
            })
            .catch(() => undefined)
            .finally(() => {
                if (alive) setLoading(false);
            });
        return () => {
            alive = false;
        };
    }, [userId, viewMonth, history.length]);

    // Rekap lama dari bulan lain tidak dipakai sampai rekap bulan yang dipilih tiba.
    const activeRecap = recap?.month === viewMonth ? recap : null;

    const { monthLabel, leadingBlanks, cells } = useMemo(() => {
        const [yStr, mStr] = viewMonth.split("-");
        const y = Number(yStr) || new Date().getFullYear();
        const m = (Number(mStr) || new Date().getMonth() + 1) - 1;
        const firstDay = new Date(y, m, 1);
        const daysInMonth = new Date(y, m + 1, 0).getDate();
        // Senin = 0 .. Minggu = 6
        const blanks = (firstDay.getDay() + 6) % 7;

        const historyByDate = new Map<string, RecordView>();
        if (isCurrent) {
            for (const r of history) {
                historyByDate.set(r.date, r);
            }
        }
        const recapByDate = new Map<string, RecapDay>();
        for (const d of activeRecap?.days ?? []) {
            recapByDate.set(d.date, d);
        }

        const list: CalendarCellData[] = [];
        for (let day = 1; day <= daysInMonth; day++) {
            const iso = `${y}-${String(m + 1).padStart(2, "0")}-${String(day).padStart(2, "0")}`;
            const rec = historyByDate.get(iso);
            const rDay = recapByDate.get(iso);
            const dateLabel =
                rDay?.date_label ?? `${day} ${MONTH_NAMES[m] ?? ""} ${y}`;

            if (rec) {
                list.push({
                    date: iso,
                    dayNum: day,
                    dateLabel,
                    kind: classifyState(rec.status),
                    statusLabel: rec.status_label,
                    checkIn: rec.check_in,
                    checkOut: rec.check_out,
                    photoIn: rec.photo_in,
                    photoOut: rec.photo_out,
                    outFlag: rDay?.out_flag ?? false,
                    lateMinutes: rec.late_minutes,
                    note: rec.note,
                });
            } else if (rDay) {
                list.push({
                    date: iso,
                    dayNum: day,
                    dateLabel,
                    kind: classifyState(rDay.state),
                    statusLabel: rDay.label,
                    checkIn: rDay.check_in,
                    checkOut: rDay.check_out,
                    photoIn: rDay.photo_in,
                    photoOut: rDay.photo_out,
                    outFlag: rDay.out_flag ?? false,
                    lateMinutes: rDay.late_minutes,
                    note: null,
                });
            } else {
                const jsDow = new Date(y, m, day).getDay();
                const future = iso > todayDate;
                list.push({
                    date: iso,
                    dayNum: day,
                    dateLabel,
                    kind: jsDow === 0 ? "off" : "empty",
                    statusLabel:
                        jsDow === 0
                            ? "Libur"
                            : future
                              ? "Belum tiba"
                              : "Belum ada catatan",
                    checkIn: null,
                    checkOut: null,
                    photoIn: null,
                    photoOut: null,
                    outFlag: false,
                    lateMinutes: 0,
                    note: null,
                });
            }
        }

        return {
            monthLabel: `${MONTH_NAMES[m] ?? ""} ${y}`,
            leadingBlanks: blanks,
            cells: list,
        };
    }, [viewMonth, isCurrent, history, activeRecap, todayDate]);

    const defaultSelected = useMemo(() => {
        if (isCurrent) {
            if (history.length > 0) return history[0].date;
            const todayCell = cells.find((c) => c.date === todayDate);
            if (todayCell) return todayCell.date;
        }
        const lastWithPhoto = [...cells].reverse().find((c) => c.checkIn);
        return lastWithPhoto?.date ?? cells[0]?.date ?? "";
    }, [isCurrent, history, cells, todayDate]);

    // Tanggal yang diketuk karyawan tetap terpilih; sebelum itu ikut tanggal bawaan bulan tersebut.
    const [picked, setPicked] = useState<string | null>(null);

    useEffect(() => {
        setPicked(null);
    }, [viewMonth]);

    const selectedDate =
        picked && cells.some((c) => c.date === picked)
            ? picked
            : defaultSelected;
    const setSelectedDate = setPicked;
    const selected = cells.find((c) => c.date === selectedDate) ?? null;
    const hasAnyRecord =
        (isCurrent && history.length > 0) ||
        (activeRecap?.days ?? []).some(
            (d) =>
                d.state !== "off" &&
                d.state !== "pending" &&
                d.state !== "none" &&
                d.state !== "before",
        );

    const canNext = activeRecap ? activeRecap.next !== null : !isCurrent;

    const summaryRows =
        isCurrent && stats
            ? [
                  {
                      label: "Skor disiplin",
                      value: stats.score !== null ? `${stats.score}/100` : "—",
                      tone:
                          stats.score === null
                              ? "text-text-muted"
                              : stats.score >= 85
                                ? "text-success"
                                : stats.score >= 65
                                  ? "text-text-primary"
                                  : "text-danger",
                  },
                  {
                      label: "Tepat waktu",
                      value: `${stats.on_time + stats.field} hari`,
                      tone: "text-text-primary",
                  },
                  {
                      label: "Terlambat",
                      value: `${stats.late} hari`,
                      tone:
                          stats.late > 0 ? "text-danger" : "text-text-primary",
                  },
                  {
                      label: "Alpha",
                      value: `${stats.absent} hari`,
                      tone:
                          stats.absent > 0
                              ? "text-danger"
                              : "text-text-primary",
                  },
                  {
                      label: "Beruntun",
                      value: `${stats.streak} hari`,
                      tone: "text-text-primary",
                  },
              ]
            : activeRecap
              ? [
                    {
                        label: "Hadir",
                        value: `${activeRecap.summary.present} hari`,
                        tone: "text-text-primary",
                    },
                    {
                        label: "Tepat waktu",
                        value: `${activeRecap.summary.on_time} hari`,
                        tone: "text-text-primary",
                    },
                    {
                        label: "Terlambat",
                        value: `${activeRecap.summary.late} hari`,
                        tone:
                            activeRecap.summary.late > 0
                                ? "text-danger"
                                : "text-text-primary",
                    },
                    {
                        label: "Izin, sakit, cuti",
                        value: `${activeRecap.summary.leave} hari`,
                        tone: "text-text-primary",
                    },
                    {
                        label: "Alpha",
                        value: `${activeRecap.summary.absent} hari`,
                        tone:
                            activeRecap.summary.absent > 0
                                ? "text-danger"
                                : "text-text-primary",
                    },
                    {
                        label: "Lupa absen pulang",
                        value: `${activeRecap.summary.no_checkout} hari`,
                        tone:
                            activeRecap.summary.no_checkout > 0
                                ? "text-danger"
                                : "text-text-primary",
                    },
                ]
              : [];

    const outEmptyText = (c: CalendarCellData): string => {
        if (!c.checkIn) return "Tidak ada foto";
        if (!c.checkOut) {
            return c.date === todayDate
                ? "Belum absen pulang"
                : "Lupa absen pulang";
        }
        return "Tanpa foto pulang";
    };

    return (
        <SectionCard
            title="Kalender absensi"
            className={`flex h-full flex-col ${className}`}
            action={
                <div className="flex flex-wrap items-center gap-2">
                    <div className="inline-flex items-center gap-1">
                        <button
                            type="button"
                            onClick={() =>
                                setViewMonth((v) => shiftMonth(v, -1))
                            }
                            className={`${btn.secondary} h-8 min-h-0 w-8 px-0`}
                            aria-label="Bulan sebelumnya"
                            title="Bulan sebelumnya"
                        >
                            <ChevronLeft className="h-4 w-4" aria-hidden />
                        </button>
                        <span
                            className="min-w-[118px] text-center text-[13px] font-medium text-text-secondary tabular-nums"
                            aria-live="polite"
                        >
                            {monthLabel}
                        </span>
                        <button
                            type="button"
                            onClick={() =>
                                setViewMonth((v) => shiftMonth(v, 1))
                            }
                            disabled={!canNext}
                            className={`${btn.secondary} h-8 min-h-0 w-8 px-0 disabled:opacity-40`}
                            aria-label="Bulan berikutnya"
                            title="Bulan berikutnya"
                        >
                            <ChevronRight className="h-4 w-4" aria-hidden />
                        </button>
                    </div>
                    {!isCurrent && (
                        <button
                            type="button"
                            onClick={() => setViewMonth(month)}
                            className={`${btn.secondary} h-8 min-h-0 px-2.5 text-[13px]`}
                        >
                            Bulan ini
                        </button>
                    )}
                    {excelExport?.enabled && (
                        <a
                            href={`/absensi/ekspor-excel?bulan=${viewMonth}`}
                            title={`Unduh rekap Excel absensi Anda ${monthLabel}`}
                            className={`${btn.secondary} h-8 min-h-0 px-2.5 text-[13px]`}
                        >
                            <FileSpreadsheet
                                className="h-3.5 w-3.5"
                                aria-hidden
                            />
                            Unduh Excel
                        </a>
                    )}
                </div>
            }
        >
            <div className="grid flex-1 gap-6 sm:grid-cols-12">
                {/* Kiri: kalender bulan terpilih dan rincian tanggal terpilih */}
                <div className="flex flex-col gap-4 sm:col-span-8">
                    <div
                        className={`space-y-1.5 transition-opacity ${loading && !activeRecap ? "opacity-60" : ""}`}
                    >
                        <div className="grid grid-cols-7 gap-1 text-center text-[13px] font-medium text-text-muted">
                            {WEEKDAYS.map((w) => (
                                <span key={w} className="py-1">
                                    {w}
                                </span>
                            ))}
                        </div>
                        <div
                            className="grid grid-cols-7 gap-1"
                            role="grid"
                            aria-label={`Kalender absensi ${monthLabel}`}
                        >
                            {Array.from({ length: leadingBlanks }, (_, i) => (
                                <span key={`b-${i}`} aria-hidden />
                            ))}
                            {cells.map((c) => {
                                const isToday = c.date === todayDate;
                                const isSelected = c.date === selectedDate;
                                const photoCount =
                                    (c.photoIn ? 1 : 0) + (c.photoOut ? 1 : 0);
                                const tone = isSelected
                                    ? "border-navy bg-navy text-white"
                                    : c.kind === "on_time"
                                      ? "border-emerald-200 bg-emerald-50/70 text-text-primary hover:bg-emerald-50"
                                      : c.kind === "late"
                                        ? "border-rose-200 bg-rose-50/75 text-text-primary hover:bg-rose-50"
                                        : c.kind === "absent"
                                          ? "border-border-subtle bg-surface-muted text-text-secondary hover:bg-surface-muted/80"
                                          : c.kind === "leave"
                                            ? "border-indigo-200 bg-indigo-50 text-text-primary hover:bg-indigo-100/70"
                                            : c.kind === "off"
                                              ? "border-transparent bg-surface-muted/55 text-text-muted"
                                              : "border-transparent bg-surface text-text-secondary hover:bg-surface-muted/60";

                                return (
                                    <button
                                        key={c.date}
                                        type="button"
                                        onClick={() => setSelectedDate(c.date)}
                                        aria-pressed={isSelected}
                                        aria-label={`${c.dateLabel}, ${c.statusLabel}${photoCount > 0 ? `, ${photoCount} foto` : ""}`}
                                        className={`relative flex min-h-[42px] flex-col items-center justify-center gap-0.5 rounded-lg border text-[13px] tabular-nums transition-colors ${tone} ${
                                            isToday && !isSelected
                                                ? "ring-1 ring-navy"
                                                : ""
                                        }`}
                                    >
                                        <span className="leading-none font-medium">
                                            {c.dayNum}
                                        </span>
                                        <DayMark
                                            kind={c.kind}
                                            selected={isSelected}
                                        />
                                        {photoCount > 0 && (
                                            <span
                                                className="absolute top-1 right-1 flex gap-[2px]"
                                                aria-hidden
                                            >
                                                {Array.from(
                                                    { length: photoCount },
                                                    (_, i) => (
                                                        <span
                                                            key={i}
                                                            className={`h-1 w-1 rounded-full ${isSelected ? "bg-white" : "bg-navy/60"}`}
                                                        />
                                                    ),
                                                )}
                                            </span>
                                        )}
                                    </button>
                                );
                            })}
                        </div>
                    </div>

                    {/* Legenda ringkas warna dan ikon */}
                    <div className="flex flex-wrap gap-x-4 gap-y-1.5 text-[13px] text-text-muted">
                        <span className="inline-flex items-center gap-1">
                            <Check className="h-3.5 w-3.5 text-success" />
                            Tepat waktu
                        </span>
                        <span className="inline-flex items-center gap-1">
                            <Clock className="h-3.5 w-3.5 text-danger" />
                            Terlambat
                        </span>
                        <span className="inline-flex items-center gap-1">
                            <X className="h-3.5 w-3.5 text-text-secondary" />
                            Alpha
                        </span>
                        <span className="inline-flex items-center gap-1">
                            <FileText className="h-3.5 w-3.5 text-navy" />
                            Izin, sakit, cuti
                        </span>
                        <span className="inline-flex items-center gap-1">
                            <Minus className="h-3.5 w-3.5 text-text-muted" />
                            Libur
                        </span>
                        <span className="inline-flex items-center gap-1">
                            <span className="flex gap-[2px]" aria-hidden>
                                <span className="h-1 w-1 rounded-full bg-navy/60" />
                                <span className="h-1 w-1 rounded-full bg-navy/60" />
                            </span>
                            Jumlah foto
                        </span>
                    </div>

                    {/* Rincian tanggal terpilih: jam dan dua foto, masuk dan pulang */}
                    <div className="border-t border-border-subtle pt-3">
                        {!hasAnyRecord ? (
                            <p className="text-[14px] leading-relaxed text-text-muted">
                                {loading
                                    ? "Memuat riwayat..."
                                    : isCurrent
                                      ? "Belum ada catatan bulan ini. Catatan pertama muncul setelah Anda absen masuk."
                                      : `Tidak ada catatan absen di ${monthLabel}.`}
                            </p>
                        ) : selected ? (
                            <div className="space-y-3">
                                <div className="min-w-0 space-y-1">
                                    <p className="text-[14px] font-semibold text-text-primary">
                                        {selected.dateLabel}
                                    </p>
                                    <p className="text-[13px] text-text-secondary">
                                        {selected.statusLabel}
                                        {selected.kind === "late" &&
                                        selected.lateMinutes > 0
                                            ? `, terlambat ${selected.lateMinutes} menit`
                                            : ""}
                                    </p>
                                    {selected.note && (
                                        <p className="text-[13px] text-text-muted">
                                            {selected.note}
                                        </p>
                                    )}
                                </div>

                                {selected.checkIn && (
                                    <div className="grid max-w-md grid-cols-2 gap-3">
                                        <PhotoSlot
                                            label="Masuk"
                                            time={selected.checkIn}
                                            src={selected.photoIn}
                                            emptyText="Tanpa foto masuk"
                                            dateLabel={selected.dateLabel}
                                            onPhoto={onPhoto}
                                        />
                                        <PhotoSlot
                                            label="Pulang"
                                            time={selected.checkOut}
                                            src={selected.photoOut}
                                            emptyText={outEmptyText(selected)}
                                            flagged={selected.outFlag}
                                            dateLabel={selected.dateLabel}
                                            onPhoto={onPhoto}
                                        />
                                    </div>
                                )}
                            </div>
                        ) : null}
                    </div>
                </div>

                {/* Kanan: ringkasan angka bulan terpilih */}
                {summaryRows.length > 0 && (
                    <dl className="divide-y divide-border-subtle border-t border-border-subtle pt-4 sm:col-span-4 sm:border-t-0 sm:border-l sm:pt-0 sm:pl-5">
                        {summaryRows.map((row) => (
                            <div
                                key={row.label}
                                className="flex items-baseline justify-between gap-2 py-2.5 first:pt-0 last:pb-0"
                            >
                                <dt className="text-[14px] text-text-secondary">
                                    {row.label}
                                </dt>
                                <dd
                                    className={`text-[16px] font-semibold tabular-nums ${row.tone}`}
                                >
                                    {row.value}
                                </dd>
                            </div>
                        ))}
                    </dl>
                )}
            </div>
        </SectionCard>
    );
}
