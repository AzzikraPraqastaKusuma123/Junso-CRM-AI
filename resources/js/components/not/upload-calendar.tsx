import {
    AlertTriangle,
    CalendarDays,
    ChevronLeft,
    ChevronRight,
    Clock,
    ExternalLink,
    Loader2,
    Plus,
    SquarePen,
    User as UserIcon,
    X,
} from "lucide-react";
import { useCallback, useEffect, useMemo, useState } from "react";
import type { ComposerPrefill } from "@/components/not/upload-composer";
import { PlatformGlyph } from "@/components/not/upload-preview";
import type { PlatformKey, Props } from "@/components/not/upload-shared";
import { Segmented, btn } from "@/components/ui";
import { useModalBehavior } from "@/hooks/use-modal-behavior";

/** Kalender Upload Konten: jadwal seluruh tim per hari, minggu, dan bulan, dalam WIB. */

type CalView = "hari" | "minggu" | "bulan";
type CalStatus = "menunggu" | "terjadwal" | "proses" | "tayang" | "gagal";

export type CalEvent = {
    id: string;
    at: string;
    date: string | null;
    time: string | null;
    platform: PlatformKey;
    format: string;
    title: string;
    caption: string;
    status: CalStatus;
    pic: string;
    mine: boolean;
    url: string | null;
    error: string | null;
    thumb: string | null;
    plan_id: number | null;
};

const STATUS: Record<CalStatus, { label: string; dot: string; chip: string }> = {
    menunggu: { label: "Menunggu persetujuan", dot: "bg-amber-500", chip: "border-amber-200 bg-amber-50 text-amber-900" },
    terjadwal: { label: "Terjadwal", dot: "bg-navy", chip: "border-[#CBD5EE] bg-[#EEF2FB] text-navy" },
    proses: { label: "Sedang diproses", dot: "bg-violet-500", chip: "border-violet-200 bg-violet-50 text-violet-900" },
    tayang: { label: "Tayang", dot: "bg-emerald-500", chip: "border-emerald-200 bg-emerald-50 text-emerald-900" },
    gagal: { label: "Gagal", dot: "bg-red-500", chip: "border-red-200 bg-red-50 text-red-800" },
};

const PLATFORM_LABEL: Record<PlatformKey, string> = { facebook: "Facebook", instagram: "Instagram", threads: "Threads", tiktok: "TikTok" };
const DAYS = ["Sen", "Sel", "Rab", "Kam", "Jum", "Sab", "Min"];
const DAYS_LONG = ["Minggu", "Senin", "Selasa", "Rabu", "Kamis", "Jumat", "Sabtu"];
const MONTHS = ["Januari", "Februari", "Maret", "April", "Mei", "Juni", "Juli", "Agustus", "September", "Oktober", "November", "Desember"];
const MONTHS_SHORT = ["Jan", "Feb", "Mar", "Apr", "Mei", "Jun", "Jul", "Agu", "Sep", "Okt", "Nov", "Des"];
const VIEW_KEY = "junso-upload-calendar-view";

/* -------------------------- Tanggal (string Y-m-d, tanpa zona) -------------------------- */

const pad = (n: number) => String(n).padStart(2, "0");
const toDate = (s: string) => {
    const [y, m, d] = s.split("-").map(Number);
    return new Date(Date.UTC(y, m - 1, d));
};
const toStr = (d: Date) => `${d.getUTCFullYear()}-${pad(d.getUTCMonth() + 1)}-${pad(d.getUTCDate())}`;
const addDays = (s: string, n: number) => {
    const d = toDate(s);
    d.setUTCDate(d.getUTCDate() + n);
    return toStr(d);
};
const weekStart = (s: string) => addDays(s, -((toDate(s).getUTCDay() + 6) % 7));
const monthStart = (s: string) => `${s.slice(0, 7)}-01`;
const addMonths = (s: string, n: number) => {
    const d = toDate(monthStart(s));
    d.setUTCMonth(d.getUTCMonth() + n);
    return toStr(d);
};
const dayName = (s: string) => DAYS_LONG[toDate(s).getUTCDay()];
const longDay = (s: string) => {
    const d = toDate(s);
    return `${dayName(s)}, ${d.getUTCDate()} ${MONTHS[d.getUTCMonth()]} ${d.getUTCFullYear()}`;
};

/** Tanggal dan jam sekarang dalam WIB. */
function nowWib(): { date: string; hour: number } {
    const t = new Date(Date.now() + 7 * 3_600_000);
    return { date: toStr(t), hour: t.getUTCHours() };
}

function rangeFor(view: CalView, anchor: string): { from: string; to: string; days: string[] } {
    if (view === "hari") return { from: anchor, to: anchor, days: [anchor] };
    if (view === "minggu") {
        const from = weekStart(anchor);
        return { from, to: addDays(from, 6), days: Array.from({ length: 7 }, (_, i) => addDays(from, i)) };
    }
    const first = monthStart(anchor);
    const from = weekStart(first);
    const last = addDays(addMonths(first, 1), -1);
    const to = addDays(weekStart(last), 6);
    const days: string[] = [];
    for (let d = from; d <= to; d = addDays(d, 1)) days.push(d);
    return { from, to, days };
}

function titleFor(view: CalView, anchor: string): string {
    const d = toDate(anchor);
    if (view === "hari") return longDay(anchor);
    if (view === "bulan") return `${MONTHS[d.getUTCMonth()]} ${d.getUTCFullYear()}`;
    const a = toDate(weekStart(anchor));
    const b = toDate(addDays(weekStart(anchor), 6));
    return a.getUTCMonth() === b.getUTCMonth()
        ? `${a.getUTCDate()} sampai ${b.getUTCDate()} ${MONTHS_SHORT[b.getUTCMonth()]} ${b.getUTCFullYear()}`
        : `${a.getUTCDate()} ${MONTHS_SHORT[a.getUTCMonth()]} sampai ${b.getUTCDate()} ${MONTHS_SHORT[b.getUTCMonth()]} ${b.getUTCFullYear()}`;
}

/* -------------------------- Komponen -------------------------- */

export function UploadCalendar({ data, onCreate, onManage }: { data: Props; onCreate: (p: ComposerPrefill) => void; onManage: () => void }) {
    const { canUpload, canEdit, plans, today } = data;
    const [view, setView] = useState<CalView>(() => {
        if (typeof window === "undefined") return "bulan";
        const savedView = window.localStorage.getItem(VIEW_KEY) as CalView | null;
        if (savedView && ["hari", "minggu", "bulan"].includes(savedView)) return savedView;
        return window.matchMedia("(max-width: 767px)").matches ? "minggu" : "bulan";
    });
    const [anchor, setAnchor] = useState(today);
    const [platform, setPlatform] = useState<PlatformKey | "semua">("semua");
    const [status, setStatus] = useState<CalStatus | "semua">("semua");
    const [mineOnly, setMineOnly] = useState(false);
    const [events, setEvents] = useState<CalEvent[]>([]);
    const [loading, setLoading] = useState(true);
    const [error, setError] = useState("");
    const [open, setOpen] = useState<CalEvent | null>(null);
    const [picked, setPicked] = useState<string | null>(null);

    const range = useMemo(() => rangeFor(view, anchor), [view, anchor]);
    // Muat ulang saat data Upload Konten berubah lewat denyut NOT.
    const pulse = useMemo(() => plans.map((p) => `${p.id}:${p.status}:${p.slots.map((s) => s.status + (s.post?.status ?? "")).join(",")}`).join("|"), [plans]);

    const load = useCallback(
        async (signal?: AbortSignal) => {
            setError("");
            try {
                const qs = new URLSearchParams({ from: range.from, to: range.to });
                const res = await fetch(`/agen/upload/calendar?${qs.toString()}`, {
                    credentials: "same-origin",
                    headers: { Accept: "application/json", "X-Requested-With": "XMLHttpRequest" },
                    signal,
                });
                const d = (await res.json().catch(() => ({}))) as { events?: CalEvent[]; message?: string };
                if (!res.ok) {
                    setError(d.message ?? "Kalender belum bisa dimuat. Coba lagi sebentar.");
                    return;
                }
                setEvents(d.events ?? []);
            } catch (e) {
                if ((e as Error).name !== "AbortError") setError("Kalender belum bisa dimuat. Periksa koneksi lalu coba lagi.");
            } finally {
                if (!signal?.aborted) setLoading(false);
            }
        },
        [range.from, range.to],
    );

    useEffect(() => {
        const c = new AbortController();
        setLoading(true);
        void load(c.signal);
        return () => c.abort();
    }, [load, pulse]);

    useEffect(() => {
        try {
            window.localStorage.setItem(VIEW_KEY, view);
        } catch {
            // Abaikan.
        }
    }, [view]);

    useEffect(() => {
        if (!open) return;
        const onKey = (e: KeyboardEvent) => e.key === "Escape" && setOpen(null);
        window.addEventListener("keydown", onKey);
        return () => window.removeEventListener("keydown", onKey);
    }, [open]);

    const shown = useMemo(
        () => events.filter((e) => (platform === "semua" || e.platform === platform) && (status === "semua" || e.status === status) && (!mineOnly || e.mine)),
        [events, platform, status, mineOnly],
    );
    const byDay = useMemo(() => {
        const m = new Map<string, CalEvent[]>();
        shown.forEach((e) => {
            if (!e.date) return;
            m.set(e.date, [...(m.get(e.date) ?? []), e]);
        });
        return m;
    }, [shown]);
    const counts = useMemo(() => {
        const c: Partial<Record<CalStatus, number>> = {};
        shown.forEach((e) => (c[e.status] = (c[e.status] ?? 0) + 1));
        return c;
    }, [shown]);

    const now = nowWib();
    const isPast = (date: string, hour?: number) => date < now.date || (date === now.date && hour !== undefined && hour < now.hour);
    const create = (date: string, hour: number | null = null) => {
        if (!canUpload || isPast(date, hour ?? undefined)) return;
        onCreate({ date, hour: hour === null ? null : pad(hour), key: Date.now() });
    };

    const step = (dir: 1 | -1) => {
        setPicked(null);
        setAnchor((a) => (view === "hari" ? addDays(a, dir) : view === "minggu" ? addDays(a, 7 * dir) : addMonths(a, dir)));
    };
    const goDay = (date: string) => {
        setAnchor(date);
        setView("hari");
    };

    return (
        <div className="space-y-3 p-3 pb-[max(1.25rem,env(safe-area-inset-bottom))] sm:p-5">
            {/* Bilah atas */}
            <section className="rounded-xl border border-border-subtle bg-surface p-3 shadow-xs sm:p-4">
                <div className="flex flex-wrap items-center gap-2">
                    <div className="flex items-center gap-1">
                        <button type="button" className={`${btn.secondary} px-2`} onClick={() => step(-1)} aria-label="Sebelumnya">
                            <ChevronLeft />
                        </button>
                        <button type="button" className={`${btn.secondary} px-2`} onClick={() => step(1)} aria-label="Berikutnya">
                            <ChevronRight />
                        </button>
                        <button
                            type="button"
                            className={btn.secondary}
                            onClick={() => {
                                setAnchor(today);
                                setPicked(null);
                            }}
                        >
                            Hari ini
                        </button>
                    </div>
                    <h2 className="min-w-0 flex-1 truncate text-[16px] font-semibold text-text-primary sm:text-[17px]" aria-live="polite">
                        {titleFor(view, anchor)}
                    </h2>
                    {loading && <Loader2 className="h-4 w-4 animate-spin text-text-muted" aria-label="Memuat" />}
                    {canUpload && (
                        <button type="button" className={`${btn.primary} max-sm:hidden`} onClick={() => create(isPast(anchor) ? today : anchor)}>
                            <SquarePen />
                            Buat konten
                        </button>
                    )}
                </div>

                <div className="mt-3 flex flex-wrap items-center gap-2">
                    <Segmented
                        label="Tampilan kalender"
                        value={view}
                        onChange={(v) => {
                            setView(v);
                            setPicked(null);
                        }}
                        options={[
                            { key: "hari", label: "Harian" },
                            { key: "minggu", label: "Mingguan" },
                            { key: "bulan", label: "Bulanan" },
                        ]}
                    />
                    <select
                        aria-label="Saring platform"
                        className="h-9 rounded-lg border border-border-subtle bg-surface px-2.5 text-[13px] text-text-primary"
                        value={platform}
                        onChange={(e) => setPlatform(e.target.value as PlatformKey | "semua")}
                    >
                        <option value="semua">Semua platform</option>
                        {(Object.keys(PLATFORM_LABEL) as PlatformKey[]).map((k) => (
                            <option key={k} value={k}>
                                {PLATFORM_LABEL[k]}
                            </option>
                        ))}
                    </select>
                    <select
                        aria-label="Saring status"
                        className="h-9 rounded-lg border border-border-subtle bg-surface px-2.5 text-[13px] text-text-primary"
                        value={status}
                        onChange={(e) => setStatus(e.target.value as CalStatus | "semua")}
                    >
                        <option value="semua">Semua status</option>
                        {(Object.keys(STATUS) as CalStatus[]).map((k) => (
                            <option key={k} value={k}>
                                {STATUS[k].label}
                            </option>
                        ))}
                    </select>
                    <label className="flex h-9 cursor-pointer items-center gap-2 rounded-lg border border-border-subtle px-2.5 text-[13px] text-text-primary">
                        <input type="checkbox" className="accent-navy" checked={mineOnly} onChange={(e) => setMineOnly(e.target.checked)} />
                        Konten saya
                    </label>
                </div>

                <ul className="mt-3 flex flex-wrap gap-x-4 gap-y-1 text-[12px] text-text-muted" aria-label="Keterangan status">
                    {(Object.keys(STATUS) as CalStatus[]).map((k) => (
                        <li key={k} className="flex items-center gap-1.5">
                            <span className={`h-2 w-2 rounded-full ${STATUS[k].dot}`} />
                            {STATUS[k].label}
                            <span className="font-medium text-text-primary">{counts[k] ?? 0}</span>
                        </li>
                    ))}
                </ul>
            </section>

            {error && (
                <p className="flex items-center gap-2 rounded-xl border border-red-200 bg-red-50 px-3.5 py-2.5 text-[13px] text-red-800">
                    <AlertTriangle className="h-4 w-4 shrink-0" />
                    {error}
                    <button type="button" className="ml-auto font-medium underline" onClick={() => void load()}>
                        Coba lagi
                    </button>
                </p>
            )}

            {view === "bulan" && (
                <MonthView
                    days={range.days}
                    month={anchor.slice(0, 7)}
                    today={today}
                    byDay={byDay}
                    picked={picked}
                    canUpload={canUpload}
                    isPast={isPast}
                    onPick={setPicked}
                    onOpen={setOpen}
                    onCreate={create}
                    onMore={goDay}
                />
            )}
            {view === "minggu" && <WeekView days={range.days} today={today} byDay={byDay} canUpload={canUpload} isPast={isPast} onOpen={setOpen} onCreate={create} onDay={goDay} />}
            {view === "hari" && <DayView date={anchor} today={today} events={byDay.get(anchor) ?? []} canUpload={canUpload} isPast={isPast} nowHour={now.hour} onOpen={setOpen} onCreate={create} />}

            {canUpload && (
                <button
                    type="button"
                    className="fixed left-4 bottom-[calc(5.25rem+env(safe-area-inset-bottom))] z-30 flex h-12 w-12 items-center justify-center rounded-full bg-navy text-white shadow-lg sm:hidden"
                    aria-label="Buat konten"
                    onClick={() => create(isPast(anchor) ? today : anchor)}
                >
                    <Plus className="h-5 w-5" />
                </button>
            )}

            {open && <EventDrawer event={open} canEdit={canEdit} onClose={() => setOpen(null)} onManage={onManage} />}
        </div>
    );
}

/* -------------------------- Potongan -------------------------- */

function statusStyle(status: string) {
    return (
        (STATUS as Record<string, (typeof STATUS)[keyof typeof STATUS]>)[
            status
        ] ?? {
            label: status || "Terjadwal",
            dot: "bg-slate-400",
            chip: "border-border-subtle bg-surface-muted text-text-secondary",
        }
    );
}

function Chip({ e, onOpen, compact = false }: { e: CalEvent; onOpen: (e: CalEvent) => void; compact?: boolean }) {
    const s = statusStyle(e.status);
    return (
        <button
            type="button"
            onClick={(ev) => {
                ev.stopPropagation();
                onOpen(e);
            }}
            title={`${e.time ?? ""} ${PLATFORM_LABEL[e.platform]} · ${e.title} · ${s.label}${e.pic ? ` · ${e.pic}` : ""}`}
            className={`flex w-full min-w-0 items-center gap-1.5 rounded-md border px-1.5 py-1 text-left text-[11.5px] leading-tight transition hover:brightness-95 ${s.chip}`}
        >
            <span className={`h-1.5 w-1.5 shrink-0 rounded-full ${s.dot}`} aria-hidden />
            <PlatformGlyph platform={e.platform} className="h-3.5 w-3.5 shrink-0" />
            <span className="shrink-0 font-semibold tabular-nums">{e.time}</span>
            {!compact && <span className="min-w-0 truncate">{e.title}</span>}
            <span className="sr-only">{s.label}</span>
        </button>
    );
}

function Row({ e, onOpen }: { e: CalEvent; onOpen: (e: CalEvent) => void }) {
    const s = statusStyle(e.status);
    return (
        <button
            type="button"
            onClick={(ev) => {
                ev.stopPropagation();
                onOpen(e);
            }}
            className="flex w-full items-center gap-3 rounded-lg border border-border-subtle bg-surface p-2.5 text-left transition hover:border-navy/30 hover:shadow-xs"
        >
            <span className="relative h-11 w-11 shrink-0 overflow-hidden rounded-md bg-slate-100">
                {e.thumb ? <img src={e.thumb} alt="" className="h-full w-full object-cover" loading="lazy" /> : <PlatformGlyph platform={e.platform} className="absolute inset-0 m-auto h-6 w-6" />}
                {e.thumb && <PlatformGlyph platform={e.platform} className="absolute right-0.5 bottom-0.5 h-4 w-4 rounded-sm bg-white" />}
            </span>
            <span className="min-w-0 flex-1">
                <span className="block truncate text-[13.5px] font-medium text-text-primary">{e.title}</span>
                <span className="mt-0.5 flex flex-wrap items-center gap-x-2 gap-y-0.5 text-[12px] text-text-muted">
                    <span className="font-semibold text-text-primary tabular-nums">{e.time} WIB</span>
                    <span>
                        {PLATFORM_LABEL[e.platform]} · {e.format}
                    </span>
                    {e.pic && (
                        <span className="flex items-center gap-1">
                            <UserIcon className="h-3 w-3" />
                            {e.pic}
                            {e.mine && " (saya)"}
                        </span>
                    )}
                </span>
            </span>
            <span className={`shrink-0 rounded-full border px-2 py-0.5 text-[11px] font-medium ${s.chip}`}>{s.label}</span>
        </button>
    );
}

type Common = {
    today: string;
    byDay: Map<string, CalEvent[]>;
    canUpload: boolean;
    isPast: (date: string, hour?: number) => boolean;
    onOpen: (e: CalEvent) => void;
    onCreate: (date: string, hour?: number | null) => void;
};

function MonthView({
    days,
    month,
    today,
    byDay,
    picked,
    canUpload,
    isPast,
    onPick,
    onOpen,
    onCreate,
    onMore,
}: Common & { days: string[]; month: string; picked: string | null; onPick: (d: string | null) => void; onMore: (d: string) => void }) {
    const MAX = 3;
    const pickedEvents = picked ? (byDay.get(picked) ?? []) : [];
    return (
        <>
            <section className="overflow-hidden rounded-xl border border-border-subtle bg-surface shadow-xs">
                <div className="grid grid-cols-7 border-b border-border-subtle bg-surface-muted/50">
                    {DAYS.map((d, i) => (
                        <div key={d} className={`px-0.5 py-2 text-center text-[11px] font-semibold tracking-wide uppercase sm:px-2 sm:text-[11.5px] ${i === 6 ? "text-red-600" : "text-text-muted"}`}>
                            {d}
                        </div>
                    ))}
                </div>
                <div className="grid grid-cols-7">
                    {days.map((d, i) => {
                        const list = byDay.get(d) ?? [];
                        const out = d.slice(0, 7) !== month;
                        const isToday = d === today;
                        const past = isPast(d);
                        const on = picked === d;
                        return (
                            <div
                                key={d}
                                role="button"
                                tabIndex={0}
                                aria-label={`${longDay(d)}, ${list.length} konten${canUpload && !past ? ". Klik untuk membuat konten di tanggal ini" : ""}`}
                                onClick={() => {
                                    if (window.matchMedia("(max-width: 767px)").matches) onPick(on ? null : d);
                                    else if (list.length === 0) onCreate(d);
                                    else onPick(d);
                                }}
                                onKeyDown={(e) => {
                                    if (e.key === "Enter" || e.key === " ") {
                                        e.preventDefault();
                                        onPick(d);
                                    }
                                }}
                                className={`group relative min-h-[64px] cursor-pointer border-border-subtle p-1 transition outline-none focus-visible:ring-2 focus-visible:ring-navy/40 md:min-h-[118px] md:p-1.5 ${
                                    i % 7 !== 6 ? "border-r" : ""
                                } ${i < days.length - 7 ? "border-b" : ""} ${out ? "bg-surface-muted/40" : "bg-surface hover:bg-[#F7F9FC]"} ${on ? "ring-2 ring-navy/50 ring-inset" : ""}`}
                            >
                                <div className="flex items-center justify-between">
                                    <span
                                        className={`flex h-6 min-w-6 items-center justify-center rounded-full px-1 text-[12.5px] tabular-nums ${
                                            isToday ? "bg-navy font-semibold text-white" : out ? "text-text-muted/60" : "font-medium text-text-primary"
                                        }`}
                                    >
                                        {Number(d.slice(8))}
                                    </span>
                                    {canUpload && !past && (
                                        <button
                                            type="button"
                                            aria-label={`Buat konten ${longDay(d)}`}
                                            onClick={(e) => {
                                                e.stopPropagation();
                                                onCreate(d);
                                            }}
                                            className="hidden h-7 w-7 items-center justify-center rounded-md text-text-muted transition hover:bg-[#E9EDF7] hover:text-navy focus-visible:opacity-100 md:flex [@media(hover:hover)]:opacity-0 [@media(hover:hover)]:group-hover:opacity-100"
                                        >
                                            <Plus className="h-4 w-4" />
                                        </button>
                                    )}
                                </div>
                                {/* HP: titik per konten */}
                                {list.length > 0 && (
                                    <div className="mt-1 flex flex-wrap justify-center gap-0.5 md:hidden">
                                        {list.slice(0, 6).map((e) => (
                                            <span key={e.id} className={`h-1.5 w-1.5 rounded-full ${statusStyle(e.status).dot}`} />
                                        ))}
                                        {list.length > 6 && <span className="text-[9px] leading-none text-text-muted">+{list.length - 6}</span>}
                                    </div>
                                )}
                                {/* Layar lebar: chip */}
                                <div className="mt-1 hidden space-y-1 md:block">
                                    {list.slice(0, MAX).map((e) => (
                                        <Chip key={e.id} e={e} onOpen={onOpen} />
                                    ))}
                                    {list.length > MAX && (
                                        <button
                                            type="button"
                                            onClick={(ev) => {
                                                ev.stopPropagation();
                                                onMore(d);
                                            }}
                                            className="w-full rounded-md px-1.5 py-0.5 text-left text-[11.5px] font-medium text-navy hover:bg-[#E9EDF7]"
                                        >
                                            +{list.length - MAX} lagi
                                        </button>
                                    )}
                                </div>
                            </div>
                        );
                    })}
                </div>
            </section>

            {picked && (
                <section className="rounded-xl border border-border-subtle bg-surface p-3 shadow-xs sm:p-4">
                    <div className="mb-2 flex items-center justify-between gap-2">
                        <p className="text-[14px] font-semibold text-text-primary">{longDay(picked)}</p>
                        <div className="flex items-center gap-1">
                            {canUpload && !isPast(picked) && (
                                <button type="button" className={btn.secondary} onClick={() => onCreate(picked)}>
                                    <Plus />
                                    Buat di tanggal ini
                                </button>
                            )}
                            <button type="button" className={`${btn.ghost} px-2`} aria-label="Tutup" onClick={() => onPick(null)}>
                                <X />
                            </button>
                        </div>
                    </div>
                    {pickedEvents.length === 0 ? (
                        <p className="py-4 text-center text-[13px] text-text-muted">Belum ada konten di tanggal ini.</p>
                    ) : (
                        <div className="space-y-2">
                            {pickedEvents.map((e) => (
                                <Row key={e.id} e={e} onOpen={onOpen} />
                            ))}
                        </div>
                    )}
                </section>
            )}
        </>
    );
}

function WeekView({ days, today, byDay, canUpload, isPast, onOpen, onCreate, onDay }: Common & { days: string[]; onDay: (d: string) => void }) {
    return (
        <>
            {/* Layar lebar: 7 kolom */}
            <section className="hidden overflow-hidden rounded-xl border border-border-subtle bg-surface shadow-xs lg:grid lg:grid-cols-7">
                {days.map((d, i) => {
                    const list = byDay.get(d) ?? [];
                    const isToday = d === today;
                    const past = isPast(d);
                    return (
                        <div key={d} className={`flex min-h-[420px] flex-col ${i < 6 ? "border-r border-border-subtle" : ""} ${isToday ? "bg-[#F7F9FC]" : ""}`}>
                            <button
                                type="button"
                                onClick={() => onDay(d)}
                                className="border-b border-border-subtle px-2 py-2 text-center hover:bg-surface-muted/60"
                                aria-label={`Buka ${longDay(d)}`}
                            >
                                <span className={`block text-[11.5px] font-semibold uppercase ${i === 6 ? "text-red-600" : "text-text-muted"}`}>{DAYS[i]}</span>
                                <span
                                    className={`mx-auto mt-0.5 flex h-7 w-7 items-center justify-center rounded-full text-[14px] tabular-nums ${
                                        isToday ? "bg-navy font-semibold text-white" : "font-medium text-text-primary"
                                    }`}
                                >
                                    {Number(d.slice(8))}
                                </span>
                            </button>
                            <div className="flex-1 space-y-1.5 p-1.5">
                                {list.map((e) => (
                                    <WeekCard key={e.id} e={e} onOpen={onOpen} />
                                ))}
                            </div>
                            {canUpload && !past && (
                                <button
                                    type="button"
                                    onClick={() => onCreate(d)}
                                    className="m-1.5 flex items-center justify-center gap-1 rounded-lg border border-dashed border-border-subtle py-1.5 text-[12px] text-text-muted transition hover:border-navy/40 hover:bg-[#E9EDF7] hover:text-navy"
                                >
                                    <Plus className="h-3.5 w-3.5" />
                                    Tambah
                                </button>
                            )}
                        </div>
                    );
                })}
            </section>

            {/* HP dan Tablet: daftar per hari */}
            <section className="space-y-2 lg:hidden">
                {days.map((d) => {
                    const list = byDay.get(d) ?? [];
                    const isToday = d === today;
                    const past = isPast(d);
                    return (
                        <div key={d} className={`rounded-xl border bg-surface p-3 shadow-xs ${isToday ? "border-navy/40" : "border-border-subtle"}`}>
                            <div className="flex items-center justify-between gap-2">
                                <button type="button" onClick={() => onDay(d)} className="flex items-center gap-2 text-left">
                                    <span
                                        className={`flex h-8 w-8 items-center justify-center rounded-full text-[14px] tabular-nums ${
                                            isToday ? "bg-navy font-semibold text-white" : "bg-surface-muted font-medium text-text-primary"
                                        }`}
                                    >
                                        {Number(d.slice(8))}
                                    </span>
                                    <span>
                                        <span className="block text-[13.5px] font-medium text-text-primary">{dayName(d)}</span>
                                        <span className="block text-[11.5px] text-text-muted">{list.length ? `${list.length} konten` : "Kosong"}</span>
                                    </span>
                                </button>
                                {canUpload && !past && (
                                    <button type="button" className={`${btn.ghost} px-2`} aria-label={`Buat konten ${longDay(d)}`} onClick={() => onCreate(d)}>
                                        <Plus />
                                    </button>
                                )}
                            </div>
                            {list.length > 0 && (
                                <div className="mt-2 space-y-1.5">
                                    {list.map((e) => (
                                        <Row key={e.id} e={e} onOpen={onOpen} />
                                    ))}
                                </div>
                            )}
                        </div>
                    );
                })}
            </section>
        </>
    );
}

function WeekCard({ e, onOpen }: { e: CalEvent; onOpen: (e: CalEvent) => void }) {
    const s = statusStyle(e.status);
    return (
        <button type="button" onClick={() => onOpen(e)} className={`block w-full rounded-lg border p-1.5 text-left transition hover:brightness-95 ${s.chip}`}>
            <span className="flex items-center gap-1.5 text-[11.5px]">
                <PlatformGlyph platform={e.platform} className="h-4 w-4 shrink-0" />
                <span className="font-semibold tabular-nums">{e.time}</span>
                <span className={`ml-auto h-1.5 w-1.5 rounded-full ${s.dot}`} aria-hidden />
            </span>
            <span className="mt-1 line-clamp-2 block text-[12px] leading-snug font-medium">{e.title}</span>
            {e.pic && <span className="mt-0.5 block truncate text-[11px] opacity-75">{e.pic}</span>}
            <span className="sr-only">{s.label}</span>
        </button>
    );
}

function DayView({
    date,
    today,
    events,
    canUpload,
    isPast,
    nowHour,
    onOpen,
    onCreate,
}: Omit<Common, "byDay"> & { date: string; events: CalEvent[]; nowHour: number }) {
    const hours = useMemo(() => {
        const used = events.map((e) => Number((e.time ?? "00").slice(0, 2)));
        const lo = Math.min(6, ...used);
        const hi = Math.max(23, ...used);
        return Array.from({ length: hi - lo + 1 }, (_, i) => lo + i);
    }, [events]);
    return (
        <section className="overflow-hidden rounded-xl border border-border-subtle bg-surface shadow-xs">
            <div className="flex items-center justify-between border-b border-border-subtle px-3 py-2.5 sm:px-4">
                <p className="flex items-center gap-2 text-[13.5px] font-medium text-text-primary">
                    <CalendarDays className="h-4 w-4 text-navy" />
                    {events.length ? `${events.length} konten` : "Belum ada konten"}
                    {date === today && <span className="rounded-full bg-navy px-2 py-0.5 text-[11px] font-semibold text-white">Hari ini</span>}
                </p>
                <p className="text-[12px] text-text-muted">Semua jam dalam WIB</p>
            </div>
            <ol>
                {hours.map((h) => {
                    const list = events.filter((e) => Number((e.time ?? "00").slice(0, 2)) === h);
                    const past = isPast(date, h);
                    const current = date === today && h === nowHour;
                    return (
                        <li key={h} className={`grid grid-cols-[56px_minmax(0,1fr)] border-b border-border-subtle last:border-b-0 ${current ? "bg-[#F7F9FC]" : ""}`}>
                            <span className={`border-r border-border-subtle px-2 pt-2.5 text-right text-[12px] tabular-nums ${current ? "font-semibold text-navy" : "text-text-muted"}`}>
                                {pad(h)}.00
                            </span>
                            <div className="group min-h-[52px] space-y-1.5 p-1.5">
                                {list.map((e) => (
                                    <Row key={e.id} e={e} onOpen={onOpen} />
                                ))}
                                {canUpload && !past && (
                                    <button
                                        type="button"
                                        onClick={() => onCreate(date, h)}
                                        className={`flex w-full items-center gap-1.5 rounded-lg px-2 py-2 text-[12px] text-text-muted transition hover:bg-[#E9EDF7] hover:text-navy ${
                                            list.length ? "" : "[@media(hover:hover)]:opacity-0 [@media(hover:hover)]:group-hover:opacity-100 focus-visible:opacity-100"
                                        }`}
                                    >
                                        <Plus className="h-3.5 w-3.5" />
                                        Buat konten pukul {pad(h)}.00
                                    </button>
                                )}
                            </div>
                        </li>
                    );
                })}
            </ol>
        </section>
    );
}

function EventDrawer({ event: e, canEdit, onClose, onManage }: { event: CalEvent; canEdit: boolean; onClose: () => void; onManage: () => void }) {
    useModalBehavior(true, onClose);
    const s = statusStyle(e.status);
    return (
        <div className="fixed inset-0 z-50 flex justify-end bg-slate-950/40" role="dialog" aria-modal="true" aria-labelledby="cal-drawer-title" onClick={onClose}>
            <aside
                className="flex h-full w-full max-w-md flex-col border-l border-border-subtle bg-surface shadow-lg max-sm:mt-auto max-sm:h-auto max-sm:max-h-[88dvh] max-sm:rounded-t-[12px] max-sm:border-t max-sm:border-l-0"
                onClick={(ev) => ev.stopPropagation()}
            >
                <div className="flex items-start justify-between gap-3 border-b border-border-subtle px-5 py-4">
                    <div className="min-w-0">
                        <p className="flex items-center gap-2 text-[12px] text-text-muted">
                            <PlatformGlyph platform={e.platform} className="h-4 w-4" />
                            {PLATFORM_LABEL[e.platform]} · {e.format}
                        </p>
                        <h3 id="cal-drawer-title" className="mt-1 text-[16px] leading-snug font-semibold text-text-primary">
                            {e.title}
                        </h3>
                    </div>
                    <button type="button" aria-label="Tutup" onClick={onClose} className="rounded-lg p-1.5 text-text-muted hover:bg-surface-muted">
                        <X className="h-4 w-4" />
                    </button>
                </div>
                <div className="flex-1 space-y-4 overflow-y-auto px-5 py-4 text-[13.5px]">
                    {e.thumb && <img src={e.thumb} alt="" className="max-h-60 w-full rounded-lg bg-slate-100 object-contain" />}
                    <dl className="space-y-2.5">
                        <div className="flex justify-between gap-3">
                            <dt className="text-text-muted">Status</dt>
                            <dd>
                                <span className={`inline-flex items-center gap-1.5 rounded-full border px-2 py-0.5 text-[12px] font-medium ${s.chip}`}>
                                    <span className={`h-1.5 w-1.5 rounded-full ${s.dot}`} />
                                    {s.label}
                                </span>
                            </dd>
                        </div>
                        <div className="flex justify-between gap-3">
                            <dt className="text-text-muted">Tayang</dt>
                            <dd className="flex items-center gap-1.5 text-right font-medium">
                                <Clock className="h-3.5 w-3.5 text-navy" />
                                {e.date ? `${longDay(e.date)}, ${e.time} WIB` : "Belum diatur"}
                            </dd>
                        </div>
                        <div className="flex justify-between gap-3">
                            <dt className="text-text-muted">Diunggah oleh</dt>
                            <dd className="font-medium">
                                {e.pic || "Tidak tercatat"}
                                {e.mine && <span className="ml-1 text-text-muted">(saya)</span>}
                            </dd>
                        </div>
                    </dl>
                    {e.caption && (
                        <div>
                            <p className="mb-1 text-text-muted">Caption</p>
                            <p className="max-h-48 overflow-y-auto rounded-lg border border-border-subtle px-3 py-2 text-[12.5px] whitespace-pre-line">{e.caption}</p>
                        </div>
                    )}
                    {e.error && e.status === "gagal" && (
                        <p className="flex items-start gap-1.5 rounded-lg bg-red-50 px-3 py-2 text-[12.5px] text-red-800">
                            <AlertTriangle className="mt-0.5 h-3.5 w-3.5 shrink-0" />
                            {e.error}
                        </p>
                    )}
                    {e.status === "menunggu" && (
                        <p className="rounded-lg bg-amber-50 px-3 py-2 text-[12.5px] text-amber-900">
                            {canEdit ? "Konten ini menunggu persetujuan Anda. Periksa lalu setujui per platform di Kelola konten." : "Konten ini menunggu persetujuan Owner atau tim yang berizin."}
                        </p>
                    )}
                </div>
                <div className="flex flex-wrap justify-end gap-2 border-t border-border-subtle px-5 py-3 pb-[max(0.75rem,env(safe-area-inset-bottom))]">
                    {e.url && (
                        <a href={e.url} target="_blank" rel="noopener noreferrer" className={btn.secondary}>
                            <ExternalLink />
                            Lihat postingan
                        </a>
                    )}
                    {e.plan_id && (
                        <button
                            type="button"
                            className={canEdit && e.status === "menunggu" ? btn.primary : btn.secondary}
                            onClick={() => {
                                onClose();
                                onManage();
                            }}
                        >
                            {canEdit && e.status === "menunggu" ? "Periksa dan setujui" : "Buka di Kelola konten"}
                        </button>
                    )}
                </div>
            </aside>
        </div>
    );
}
