import { usePage } from "@inertiajs/react";
import { Check, Clock, FileSpreadsheet, FileText, Minus, X } from "lucide-react";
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

/**
 * Kartu "Bulan ini": menggantikan 5 kotak statistik dan daftar riwayat menjadi satu
 * kalender bulan berjalan (warna + bentuk/ikon) beserta detail tanggal terpilih dan
 * daftar ringkasan label-angka di sampingnya.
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
    const [recap, setRecap] = useState<RecapData | null>(null);

    useEffect(() => {
        if (!userId) return;
        let alive = true;
        fetch(`/absensi/rekap/${userId}?bulan=${encodeURIComponent(month)}`, {
            credentials: "same-origin",
            headers: { Accept: "application/json" },
        })
            .then(async (res) => {
                if (!res.ok) return;
                const data = (await res.json()) as RecapData;
                if (alive) setRecap(data);
            })
            .catch(() => undefined);
        return () => {
            alive = false;
        };
    }, [userId, month, history.length]);

    const { year, monthIdx, monthLabel, leadingBlanks, cells } = useMemo(() => {
        const [yStr, mStr] = month.split("-");
        const y = Number(yStr) || new Date().getFullYear();
        const m = (Number(mStr) || new Date().getMonth() + 1) - 1;
        const firstDay = new Date(y, m, 1);
        const daysInMonth = new Date(y, m + 1, 0).getDate();
        // Senin = 0 .. Minggu = 6
        const blanks = (firstDay.getDay() + 6) % 7;

        const historyByDate = new Map<string, RecordView>();
        for (const r of history) {
            historyByDate.set(r.date, r);
        }
        const recapByDate = new Map<string, RecapDay>();
        for (const d of recap?.days ?? []) {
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
                    lateMinutes: rDay.late_minutes,
                    note: null,
                });
            } else {
                const jsDow = new Date(y, m, day).getDay();
                list.push({
                    date: iso,
                    dayNum: day,
                    dateLabel,
                    kind: jsDow === 0 ? "off" : "empty",
                    statusLabel: jsDow === 0 ? "Libur" : "Belum ada catatan",
                    checkIn: null,
                    checkOut: null,
                    photoIn: null,
                    photoOut: null,
                    lateMinutes: 0,
                    note: null,
                });
            }
        }

        return {
            year: y,
            monthIdx: m,
            monthLabel: `${MONTH_NAMES[m] ?? ""} ${y}`,
            leadingBlanks: blanks,
            cells: list,
        };
    }, [month, history, recap]);

    const defaultSelected = useMemo(() => {
        if (history.length > 0) return history[0].date;
        const todayCell = cells.find((c) => c.date === todayDate);
        return todayCell?.date ?? cells[0]?.date ?? "";
    }, [history, cells, todayDate]);

    const [selectedDate, setSelectedDate] = useState<string>(defaultSelected);

    useEffect(() => {
        setSelectedDate((prev) =>
            cells.some((c) => c.date === prev) ? prev : defaultSelected,
        );
    }, [cells, defaultSelected]);

    const selected = cells.find((c) => c.date === selectedDate) ?? null;
    const hasAnyRecord =
        history.length > 0 ||
        (recap?.days ?? []).some(
            (d) =>
                d.state !== "off" &&
                d.state !== "pending" &&
                d.state !== "none",
        );

    const summaryRows = stats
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
                  tone: stats.late > 0 ? "text-danger" : "text-text-primary",
              },
              {
                  label: "Alpha",
                  value: `${stats.absent} hari`,
                  tone: stats.absent > 0 ? "text-danger" : "text-text-primary",
              },
              {
                  label: "Beruntun",
                  value: `${stats.streak} hari`,
                  tone: "text-text-primary",
              },
          ]
        : [];

    void year;
    void monthIdx;

    return (
        <SectionCard
            title="Bulan ini"
            className={`flex h-full flex-col ${className}`}
            action={
                <div className="flex flex-wrap items-center gap-2.5">
                    <span className="text-[13px] font-medium text-text-muted">
                        {monthLabel}
                    </span>
                    {excelExport?.enabled && (
                        <a
                            href={`/absensi/ekspor-excel?bulan=${month}`}
                            title={`Unduh rekap Excel absensi Anda (${excelExport.period_label})`}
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
                {/* Kiri: kalender bulan berjalan + detail tanggal terpilih */}
                <div className="flex flex-col gap-4 sm:col-span-8">
                    <div className="space-y-1.5">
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
                                        aria-label={`${c.dateLabel}, ${c.statusLabel}`}
                                        className={`flex min-h-[42px] flex-col items-center justify-center gap-0.5 rounded-lg border text-[13px] tabular-nums transition-colors ${tone} ${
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
                            Izin/Sakit/Cuti
                        </span>
                        <span className="inline-flex items-center gap-1">
                            <Minus className="h-3.5 w-3.5 text-text-muted" />
                            Libur
                        </span>
                    </div>

                    {/* Rincian tanggal terpilih atau status kosong bulan ini */}
                    <div className="border-t border-border-subtle pt-3">
                        {!hasAnyRecord ? (
                            <p className="text-[14px] leading-relaxed text-text-muted">
                                Belum ada catatan bulan ini. Catatan pertama
                                muncul setelah Anda absen masuk.
                            </p>
                        ) : selected ? (
                            <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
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
                                    {(selected.checkIn || selected.checkOut) && (
                                        <p className="text-[13px] text-text-muted tabular-nums">
                                            Masuk {dotTime(selected.checkIn)},
                                            Pulang {dotTime(selected.checkOut)}
                                        </p>
                                    )}
                                    {selected.note && (
                                        <p className="text-[13px] text-text-muted">
                                            {selected.note}
                                        </p>
                                    )}
                                </div>

                                {(selected.photoIn || selected.photoOut) && (
                                    <div className="flex shrink-0 items-center gap-2">
                                        {selected.photoIn && (
                                            <button
                                                type="button"
                                                onClick={() =>
                                                    onPhoto(selected.photoIn!)
                                                }
                                                className="overflow-hidden rounded-lg border border-border-subtle"
                                                aria-label={`Lihat foto masuk ${selected.dateLabel}`}
                                            >
                                                <img
                                                    src={selected.photoIn}
                                                    alt={`Foto masuk ${selected.dateLabel}`}
                                                    className="h-14 w-14 object-cover"
                                                    loading="lazy"
                                                />
                                            </button>
                                        )}
                                        {selected.photoOut && (
                                            <button
                                                type="button"
                                                onClick={() =>
                                                    onPhoto(selected.photoOut!)
                                                }
                                                className="overflow-hidden rounded-lg border border-border-subtle"
                                                aria-label={`Lihat foto pulang ${selected.dateLabel}`}
                                            >
                                                <img
                                                    src={selected.photoOut}
                                                    alt={`Foto pulang ${selected.dateLabel}`}
                                                    className="h-14 w-14 object-cover"
                                                    loading="lazy"
                                                />
                                            </button>
                                        )}
                                    </div>
                                )}
                            </div>
                        ) : null}
                    </div>
                </div>

                {/* Kanan: daftar label dan angka ringkasan bulan ini (bukan kotak) */}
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
