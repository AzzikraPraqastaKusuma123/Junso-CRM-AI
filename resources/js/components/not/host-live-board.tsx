import { router } from "@inertiajs/react";
import {
    AlertTriangle,
    CalendarDays,
    ChevronLeft,
    ChevronRight,
    Copy,
    History,
    KeyRound,
    PenLine,
    Plus,
    Radio,
    Trash2,
    Users,
} from "lucide-react";
import { useEffect, useMemo, useRef, useState } from "react";
import type { FormEvent, ReactNode } from "react";
import { requestAccess } from "@/components/activity-feed";
import { useConfirmDialog } from "@/components/confirm-dialog";
import { RecordHistoryButton } from "@/components/record-history";
import { SidePanel } from "@/components/side-panel";

// ---------------------------------------------------------------------------
// Tipe data dari HostLiveScheduleService::pageData
// ---------------------------------------------------------------------------

export type LaneCode =
    "tiktok" | "shopee" | "external" | "content" | "break" | "operator";

export type HostLiveSlot = {
    id: number;
    start_hour: number;
    end_hour: number;
    lane: LaneCode;
    crew_id: number | null;
    crew_name: string | null;
    is_freelance: boolean;
    location: string | null;
    note: string | null;
    conflict: string | null;
    off_day: string | null;
    outside_hours: number;
    created_by_name?: string | null;
    created_at_label?: string | null;
    updated_by_name?: string | null;
    updated_at_label?: string | null;
    input_by: string | null;
    input_at: string | null;
};

export type HostLiveCrew = {
    id: number;
    name: string;
    role: "host" | "operator";
    is_freelance: boolean;
    is_active: boolean;
};

export type HostLiveSummary = {
    crew_id: number;
    name: string;
    role: "host" | "operator";
    is_freelance: boolean;
    tiktok: number;
    shopee: number;
    external: number;
    content: number;
    operator: number;
    live_total: number;
    live_days: number;
    outside_hours: number;
    work_days: number;
    libur: number;
    cuti: number;
    sick: number;
    unpaid: number;
};

export type HostLivePayload = {
    date: string;
    month: string;
    today: string;
    now_hour: number;
    can_edit: boolean;
    lanes: { value: LaneCode; label: string }[];
    shift_codes: { code: string; label: string; work: boolean }[];
    shift_times: Record<string, string>;
    crews: HostLiveCrew[];
    shifts: Record<
        string,
        Record<
            string,
            {
                code: string;
                note: string | null;
                time: string | null;
                by: string | null;
            }
        >
    >;
    days: Record<
        string,
        {
            slots: number;
            live_hours: number;
            conflicts: number;
            off_day: number;
            empty_host: number;
        }
    >;
    day_slots: HostLiveSlot[];
    summary: HostLiveSummary[];
    last_update: { by: string | null; at: string | null } | null;
    editors: HostLiveEditor[];
    logs: HostLiveLog[];
};

export type HostLiveEditor = { id: number; name: string; is_owner: boolean };

export type HostLiveLog = {
    id: number;
    by: string;
    action: string;
    summary: string;
    date: string | null;
    at: string | null;
};

// ---------------------------------------------------------------------------
// Tanggal kalender WIB dalam format YYYY-MM-DD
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
const MONTH_LONG = [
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
/** Urutan pilihan hari: Senin dulu, sesuai kebiasaan jadwal kerja. */
const WEEK_ORDER = [1, 2, 3, 4, 5, 6, 0];

function toDate(iso: string): Date {
    const [y, m, d] = iso.split("-").map(Number);
    return new Date(Date.UTC(y, m - 1, d));
}

function toIso(d: Date): string {
    return d.toISOString().slice(0, 10);
}

function addDays(iso: string, n: number): string {
    const d = toDate(iso);
    d.setUTCDate(d.getUTCDate() + n);
    return toIso(d);
}

function weekday(iso: string): number {
    return toDate(iso).getUTCDay();
}

function longDate(iso: string): string {
    const d = toDate(iso);
    return `${DAY_LONG[d.getUTCDay()]}, ${d.getUTCDate()} ${MONTH_LONG[d.getUTCMonth()]} ${d.getUTCFullYear()}`;
}

function monthLabel(month: string): string {
    const [y, m] = month.split("-").map(Number);
    return `${MONTH_LONG[m - 1]} ${y}`;
}

function monthDays(month: string): string[] {
    const [y, m] = month.split("-").map(Number);
    const count = new Date(Date.UTC(y, m, 0)).getUTCDate();
    return Array.from({ length: count }, (_, i) =>
        toIso(new Date(Date.UTC(y, m - 1, i + 1))),
    );
}

function hh(h: number): string {
    return String(h).padStart(2, "0");
}

function range(start: number, end: number): string {
    return `${hh(start)}.00 sampai ${hh(end)}.00`;
}

// ---------------------------------------------------------------------------
// Warna. Nama kolom dan kode shift selalu ikut tampil, jadi warna bukan satu-satunya penanda.
// ---------------------------------------------------------------------------

const LANE_STYLE: Record<LaneCode, string> = {
    tiktok: "border-rose-300 bg-rose-50 text-rose-950",
    shopee: "border-orange-300 bg-orange-50 text-orange-950",
    external: "border-violet-300 bg-violet-50 text-violet-950",
    content: "border-sky-300 bg-sky-50 text-sky-950",
    break: "border-dashed border-stone-300 bg-stone-50 text-stone-700",
    operator: "border-emerald-300 bg-emerald-50 text-emerald-950",
};

const LANE_DOT: Record<LaneCode, string> = {
    tiktok: "bg-rose-500",
    shopee: "bg-orange-500",
    external: "bg-violet-500",
    content: "bg-sky-500",
    break: "bg-stone-400",
    operator: "bg-emerald-500",
};

const SHIFT_STYLE: Record<string, string> = {
    A: "bg-sky-100 text-sky-900",
    B: "bg-indigo-100 text-indigo-900",
    C: "bg-violet-100 text-violet-900",
    FULL: "bg-teal-100 text-teal-900",
    HALF: "bg-teal-50 text-teal-800",
    LIBUR: "bg-stone-100 text-stone-500",
    CUTI: "bg-amber-100 text-amber-900",
    SICK: "bg-rose-100 text-rose-900",
    UNPAID: "bg-orange-100 text-orange-900",
};

const SHIFT_SHORT: Record<string, string> = {
    A: "A",
    B: "B",
    C: "C",
    FULL: "F",
    HALF: "½",
    LIBUR: "L",
    CUTI: "Ct",
    SICK: "S",
    UNPAID: "I",
};

const ROW_H = 40;

/** Layar HP: di bawah 768 piksel tampilan memakai daftar, bukan tabel lebar. */
function useIsPhone(): boolean {
    const query = "(max-width: 767px)";
    const [phone, setPhone] = useState(
        () => typeof window !== "undefined" && window.matchMedia(query).matches,
    );
    useEffect(() => {
        const mq = window.matchMedia(query);
        const on = () => setPhone(mq.matches);
        mq.addEventListener("change", on);
        return () => mq.removeEventListener("change", on);
    }, []);
    return phone;
}

type Layout = "list" | "table";

/** Pilihan Daftar atau Tabel. Bawaannya mengikuti lebar layar. */
function useLayout(): [Layout, (v: Layout) => void] {
    const phone = useIsPhone();
    const [chosen, setChosen] = useState<Layout | null>(null);
    return [chosen ?? (phone ? "list" : "table"), setChosen];
}

function LayoutToggle({
    value,
    onChange,
    tableLabel,
}: {
    value: Layout;
    onChange: (v: Layout) => void;
    tableLabel: string;
}) {
    return (
        <div
            role="group"
            aria-label="Bentuk tampilan"
            className="inline-flex rounded-lg border border-border-subtle bg-surface-muted p-0.5"
        >
            {(
                [
                    ["list", "Daftar"],
                    ["table", tableLabel],
                ] as const
            ).map(([v, l]) => (
                <button
                    key={v}
                    type="button"
                    aria-pressed={value === v}
                    onClick={() => onChange(v)}
                    className={`h-7 rounded-md px-2.5 text-xs font-semibold whitespace-nowrap ${
                        value === v
                            ? "bg-surface text-text-primary shadow-xs"
                            : "text-text-muted hover:text-text-primary"
                    }`}
                >
                    {l}
                </button>
            ))}
        </div>
    );
}
const LOCATION_HINTS = ["Amatera", "Studio BHI", "Kabes", "Hint"];

// ---------------------------------------------------------------------------
// Papan utama
// ---------------------------------------------------------------------------

type Tab = "day" | "shift" | "recap" | "log";

type SlotDraft = {
    id?: number;
    lane: LaneCode;
    start_hour: number;
    end_hour: number;
    crew_id: number | null;
    location: string;
    note: string;
    created_by_name?: string | null;
    created_at_label?: string | null;
    updated_by_name?: string | null;
    updated_at_label?: string | null;
    input_by?: string | null;
    input_at?: string | null;
};

export function HostLiveBoard({ data }: { data: HostLivePayload }) {
    const [tab, setTab] = useState<Tab>("day");
    const [slotDraft, setSlotDraft] = useState<SlotDraft | null>(null);
    const [copyOpen, setCopyOpen] = useState(false);
    const [crewOpen, setCrewOpen] = useState(false);
    const [shiftCell, setShiftCell] = useState<{
        crew: HostLiveCrew;
        date: string;
    } | null>(null);

    const goto = (date: string) => {
        router.get(
            "/tasks",
            { mode: "live", date_live: date },
            {
                preserveState: true,
                preserveScroll: true,
                replace: true,
                only: ["hostLive", "filters"],
            },
        );
    };

    const shiftMonth = (delta: number) => {
        const d = toDate(`${data.month}-01`);
        d.setUTCMonth(d.getUTCMonth() + delta);
        goto(toIso(d));
    };

    return (
        <div className="flex h-full min-h-0 flex-col">
            {/* Bar atas: tanggal dan pilihan tampilan */}
            <div className="flex flex-wrap items-center gap-2 border-b border-border-subtle px-3 py-2.5 sm:px-4">
                <div className="flex flex-wrap items-center gap-1">
                    <IconButton
                        label={
                            tab === "day"
                                ? "Hari sebelumnya"
                                : "Bulan sebelumnya"
                        }
                        onClick={() =>
                            tab === "day"
                                ? goto(addDays(data.date, -1))
                                : shiftMonth(-1)
                        }
                    >
                        <ChevronLeft className="h-4 w-4" />
                    </IconButton>
                    <input
                        type="date"
                        value={data.date}
                        onChange={(e) => e.target.value && goto(e.target.value)}
                        aria-label="Pilih tanggal"
                        className="h-9 min-w-0 rounded-lg border border-border-subtle bg-surface px-2 text-base font-semibold text-text-primary outline-none focus:border-navy sm:h-8 sm:text-[13px]"
                    />
                    <IconButton
                        label={
                            tab === "day"
                                ? "Hari berikutnya"
                                : "Bulan berikutnya"
                        }
                        onClick={() =>
                            tab === "day"
                                ? goto(addDays(data.date, 1))
                                : shiftMonth(1)
                        }
                    >
                        <ChevronRight className="h-4 w-4" />
                    </IconButton>
                    {data.date !== data.today && (
                        <button
                            type="button"
                            onClick={() => goto(data.today)}
                            className="h-8 rounded-lg px-2 text-xs font-semibold text-navy hover:bg-surface-muted"
                        >
                            Hari ini
                        </button>
                    )}
                </div>

                <div
                    role="tablist"
                    aria-label="Tampilan jadwal host"
                    className="order-last flex w-full min-w-0 overflow-x-auto rounded-lg border border-border-subtle bg-surface-muted p-0.5 sm:order-none sm:inline-flex sm:w-auto"
                >
                    {(
                        [
                            ["day", "Jadwal harian", "Harian"],
                            ["shift", "Shift bulanan", "Shift"],
                            ["recap", "Rekap bulan", "Rekap"],
                            ["log", "Riwayat input", "Riwayat"],
                        ] as const
                    ).map(([v, l, short]) => (
                        <button
                            key={v}
                            type="button"
                            role="tab"
                            aria-selected={tab === v}
                            onClick={() => setTab(v)}
                            className={`h-8 flex-1 rounded-md px-2.5 text-xs font-semibold whitespace-nowrap sm:h-7 sm:flex-none ${
                                tab === v
                                    ? "bg-surface text-text-primary shadow-xs"
                                    : "text-text-muted hover:text-text-primary"
                            }`}
                        >
                            <span className="sm:hidden">{short}</span>
                            <span className="hidden sm:inline">{l}</span>
                        </button>
                    ))}
                </div>

                <div className="ml-auto flex items-center gap-1.5">
                    {!data.can_edit && (
                        <button
                            type="button"
                            onClick={() =>
                                requestAccess("live_schedule.manage")
                            }
                            className="inline-flex h-8 items-center gap-1.5 rounded-lg border border-border-subtle px-2.5 text-xs font-semibold text-text-primary hover:bg-surface-muted"
                        >
                            <KeyRound className="h-3.5 w-3.5" />
                            Minta akses
                            <span className="hidden sm:inline">
                                buat jadwal
                            </span>
                        </button>
                    )}
                    {data.can_edit && (
                        <button
                            type="button"
                            onClick={() => setCrewOpen(true)}
                            aria-label="Atur crew"
                            title="Atur crew"
                            className="inline-flex h-8 items-center gap-1.5 rounded-lg border border-border-subtle px-2.5 text-xs font-semibold text-text-primary hover:bg-surface-muted"
                        >
                            <Users className="h-3.5 w-3.5" />
                            <span className="hidden sm:inline">Crew</span>
                        </button>
                    )}
                </div>
            </div>

            <EditorsBar data={data} onLog={() => setTab("log")} />

            <div className="min-h-0 flex-1 overflow-auto">
                {tab === "day" && (
                    <DayView
                        data={data}
                        onPickDay={goto}
                        onAdd={(lane, hour) =>
                            setSlotDraft({
                                lane,
                                start_hour: hour,
                                end_hour: Math.min(24, hour + 3),
                                crew_id: null,
                                location: "",
                                note: "",
                            })
                        }
                        onEdit={(s) =>
                            setSlotDraft({
                                id: s.id,
                                lane: s.lane,
                                start_hour: s.start_hour,
                                end_hour: s.end_hour,
                                crew_id: s.crew_id,
                                location: s.location ?? "",
                                note: s.note ?? "",
                                created_by_name: s.created_by_name,
                                created_at_label: s.created_at_label,
                                updated_by_name: s.updated_by_name,
                                updated_at_label: s.updated_at_label,
                                input_by: s.input_by,
                                input_at: s.input_at,
                            })
                        }
                        onCopy={() => setCopyOpen(true)}
                    />
                )}
                {tab === "shift" && (
                    <ShiftView
                        data={data}
                        onCell={(crew, date) =>
                            data.can_edit && setShiftCell({ crew, date })
                        }
                        onOpenDay={(date) => {
                            setTab("day");
                            goto(date);
                        }}
                    />
                )}
                {tab === "log" && (
                    <LogView
                        data={data}
                        onOpenDay={(date) => {
                            setTab("day");
                            goto(date);
                        }}
                    />
                )}
                {tab === "recap" && (
                    <RecapView
                        data={data}
                        onOpenDay={(date) => {
                            setTab("day");
                            goto(date);
                        }}
                    />
                )}
            </div>

            {slotDraft && (
                <SlotPanel
                    data={data}
                    draft={slotDraft}
                    onClose={() => setSlotDraft(null)}
                />
            )}
            {copyOpen && (
                <CopyPanel data={data} onClose={() => setCopyOpen(false)} />
            )}
            {crewOpen && (
                <CrewPanel data={data} onClose={() => setCrewOpen(false)} />
            )}
            {shiftCell && (
                <ShiftPanel
                    data={data}
                    crew={shiftCell.crew}
                    date={shiftCell.date}
                    onClose={() => setShiftCell(null)}
                />
            )}
        </div>
    );
}

function IconButton({
    label,
    onClick,
    children,
}: {
    label: string;
    onClick: () => void;
    children: ReactNode;
}) {
    return (
        <button
            type="button"
            onClick={onClick}
            aria-label={label}
            title={label}
            className="inline-flex h-8 w-8 items-center justify-center rounded-lg border border-border-subtle text-text-muted hover:bg-surface-muted hover:text-text-primary"
        >
            {children}
        </button>
    );
}

// ---------------------------------------------------------------------------
// Siapa yang membuat jadwal, dan riwayat inputnya
// ---------------------------------------------------------------------------

function EditorsBar({
    data,
    onLog,
}: {
    data: HostLivePayload;
    onLog: () => void;
}) {
    const latest = data.logs[0];
    if (data.can_edit && !latest) {
        return null;
    }

    return (
        <div className="flex flex-wrap items-center gap-x-3 gap-y-1 border-b border-border-subtle bg-surface-muted/50 px-3 py-1.5 text-[11px] text-text-muted sm:px-4">
            {!data.can_edit && (
                <span className="shrink-0 rounded-full bg-surface px-2 py-0.5 font-semibold ring-1 ring-border-subtle">
                    Hanya lihat
                </span>
            )}
            {latest && (
                <button
                    type="button"
                    onClick={onLog}
                    className="inline-flex min-w-0 items-center gap-1 font-medium text-navy hover:underline sm:ml-auto"
                >
                    <History className="h-3.5 w-3.5 shrink-0" />
                    <span className="truncate">
                        Terakhir: {latest.by}, {latest.at}
                    </span>
                </button>
            )}
        </div>
    );
}

const ACTION_LABEL: Record<string, string> = {
    tambah: "Tambah",
    ubah: "Ubah",
    hapus: "Hapus",
    salin: "Salin",
    shift: "Shift",
    crew: "Crew",
};

const ACTION_STYLE: Record<string, string> = {
    tambah: "bg-emerald-100 text-emerald-900",
    ubah: "bg-sky-100 text-sky-900",
    hapus: "bg-rose-100 text-rose-900",
    salin: "bg-violet-100 text-violet-900",
    shift: "bg-indigo-100 text-indigo-900",
    crew: "bg-stone-100 text-stone-700",
};

function LogView({
    data,
    onOpenDay,
}: {
    data: HostLivePayload;
    onOpenDay: (date: string) => void;
}) {
    return (
        <div className="mx-auto max-w-3xl space-y-4 p-3 sm:p-4">
            <section className="rounded-xl border border-border-subtle p-3">
                <h2 className="text-sm font-semibold text-text-primary">
                    Pembuat jadwal
                </h2>
                <p className="mt-0.5 text-xs text-text-muted">
                    Hanya orang di daftar ini yang bisa menambah, mengubah, atau
                    menghapus jadwal. Karyawan ditunjuk lewat izin "Buat jadwal
                    host live" di halaman Akun Tim, atau dengan menyetujui
                    permintaan akses.
                </p>
                <ul className="mt-2 flex flex-wrap gap-1.5">
                    {data.editors.map((e) => (
                        <li
                            key={e.id}
                            className="rounded-full border border-border-subtle px-2.5 py-1 text-xs font-semibold text-text-primary"
                        >
                            {e.name}
                            <span className="ml-1 font-normal text-text-muted">
                                {e.is_owner ? "Owner" : "Karyawan"}
                            </span>
                        </li>
                    ))}
                </ul>
            </section>

            <section>
                <h2 className="text-sm font-semibold text-text-primary">
                    Riwayat input
                </h2>
                <p className="mt-0.5 text-xs text-text-muted">
                    40 perubahan terakhir. Jadwal hasil impor spreadsheet tidak
                    tercatat di sini.
                </p>
                {data.logs.length === 0 ? (
                    <p className="mt-3 rounded-xl border border-dashed border-border-subtle p-6 text-center text-xs text-text-muted">
                        Belum ada perubahan jadwal yang tercatat.
                    </p>
                ) : (
                    <ol className="mt-2 divide-y divide-border-subtle rounded-xl border border-border-subtle">
                        {data.logs.map((l) => (
                            <li
                                key={l.id}
                                className="flex flex-wrap items-start gap-x-2 gap-y-1 px-3 py-2 text-xs"
                            >
                                <span
                                    className={`rounded-md px-1.5 py-0.5 text-[10px] font-semibold ${ACTION_STYLE[l.action] ?? "bg-stone-100 text-stone-700"}`}
                                >
                                    {ACTION_LABEL[l.action] ?? l.action}
                                </span>
                                <span className="min-w-0 flex-1 text-text-primary">
                                    {l.summary}
                                    <span className="mt-0.5 block text-[11px] text-text-muted">
                                        {l.by}, {l.at}
                                    </span>
                                </span>
                                {l.date && (
                                    <button
                                        type="button"
                                        onClick={() => onOpenDay(l.date!)}
                                        className="shrink-0 rounded-md px-1.5 py-0.5 text-[11px] font-semibold text-navy hover:bg-surface-muted"
                                    >
                                        Buka {l.date.slice(8)}/
                                        {l.date.slice(5, 7)}
                                    </button>
                                )}
                            </li>
                        ))}
                    </ol>
                )}
            </section>
        </div>
    );
}

// ---------------------------------------------------------------------------
// Jadwal harian: jam ke bawah, kolom per tempat live
// ---------------------------------------------------------------------------

function DayView({
    data,
    onPickDay,
    onAdd,
    onEdit,
    onCopy,
}: {
    data: HostLivePayload;
    onPickDay: (date: string) => void;
    onAdd: (lane: LaneCode, hour: number) => void;
    onEdit: (slot: HostLiveSlot) => void;
    onCopy: () => void;
}) {
    const [fullDay, setFullDay] = useState(false);
    const [layout, setLayout] = useLayout();
    const slots = data.day_slots;
    const isToday = data.date === data.today;

    const [first, last] = useMemo(() => {
        if (fullDay) return [0, 24];
        let a = 7;
        let b = 22;
        for (const s of slots) {
            a = Math.min(a, s.start_hour);
            b = Math.max(b, s.end_hour);
        }
        return [a, b];
    }, [slots, fullDay]);
    const hours = Array.from({ length: last - first }, (_, i) => first + i);

    const liveNow = isToday
        ? slots.filter(
              (s) =>
                  s.start_hour <= data.now_hour &&
                  s.end_hour > data.now_hour &&
                  s.lane !== "break",
          )
        : [];

    const issues = slots.filter(
        (s) => s.conflict || s.off_day || s.crew_id === null,
    );
    const liveHours = slots
        .filter((s) => ["tiktok", "shopee", "external"].includes(s.lane))
        .reduce((n, s) => n + s.end_hour - s.start_hour, 0);

    return (
        <div className="space-y-3 p-3 sm:p-4">
            <MonthStrip data={data} onPick={onPickDay} />

            <div className="flex flex-wrap items-center gap-2">
                <div className="min-w-0">
                    <h2 className="text-sm font-semibold text-text-primary">
                        {longDate(data.date)}
                    </h2>
                    <p className="text-xs text-text-muted">
                        {slots.length === 0
                            ? "Belum ada jadwal live di tanggal ini."
                            : `${liveHours} jam live, ${slots.length} blok jadwal.`}
                    </p>
                </div>
                <div className="flex w-full flex-wrap items-center gap-1.5 sm:ml-auto sm:w-auto">
                    <LayoutToggle
                        value={layout}
                        onChange={setLayout}
                        tableLabel="Papan jam"
                    />
                    {layout === "table" && (
                        <button
                            type="button"
                            onClick={() => setFullDay((v) => !v)}
                            className="h-8 rounded-lg px-2.5 text-xs font-semibold text-text-muted hover:bg-surface-muted hover:text-text-primary"
                        >
                            {fullDay ? "Jam kerja saja" : "Tampilkan 24 jam"}
                        </button>
                    )}
                    <span className="flex-1 sm:hidden" />
                    {data.can_edit && slots.length > 0 && (
                        <button
                            type="button"
                            onClick={onCopy}
                            className="inline-flex h-8 items-center gap-1.5 rounded-lg border border-border-subtle px-2.5 text-xs font-semibold text-text-primary hover:bg-surface-muted"
                        >
                            <Copy className="h-3.5 w-3.5" />
                            Salin
                            <span className="hidden sm:inline">
                                ke hari lain
                            </span>
                        </button>
                    )}
                    {data.can_edit && (
                        <button
                            type="button"
                            onClick={() => onAdd("tiktok", 19)}
                            className="inline-flex h-8 items-center gap-1.5 rounded-lg bg-navy px-3 text-xs font-semibold text-white hover:bg-navy-hover"
                        >
                            <Plus className="h-3.5 w-3.5" />
                            Tambah
                            <span className="hidden sm:inline">jadwal</span>
                        </button>
                    )}
                </div>
            </div>

            {isToday && liveNow.length > 0 && (
                <div className="flex flex-wrap items-center gap-2 rounded-xl border border-rose-200 bg-rose-50/60 px-3 py-2 text-xs text-text-primary">
                    <span className="inline-flex items-center gap-1.5 font-semibold text-rose-700">
                        <Radio className="h-3.5 w-3.5" />
                        Jam {hh(data.now_hour)}.00 sekarang
                    </span>
                    {liveNow.map((s) => (
                        <span
                            key={s.id}
                            className="inline-flex items-center gap-1.5 rounded-full bg-surface px-2 py-0.5 ring-1 ring-border-subtle"
                        >
                            <span
                                className={`h-2 w-2 rounded-full ${LANE_DOT[s.lane]}`}
                            />
                            {laneLabel(data, s.lane)}:{" "}
                            <b>{s.crew_name ?? "belum diisi"}</b>
                        </span>
                    ))}
                </div>
            )}

            {issues.length > 0 && (
                <ul className="space-y-1 rounded-xl border border-amber-200 bg-amber-50/70 px-3 py-2 text-xs text-amber-950">
                    {issues.map((s) => (
                        <li key={s.id} className="flex items-start gap-1.5">
                            <AlertTriangle className="mt-0.5 h-3.5 w-3.5 shrink-0 text-amber-600" />
                            <span>
                                <b>{laneLabel(data, s.lane)}</b>{" "}
                                {range(s.start_hour, s.end_hour)}
                                {": "}
                                {s.crew_id === null
                                    ? "host belum diisi."
                                    : `${s.crew_name}. ${s.conflict ?? s.off_day}.`}
                            </span>
                        </li>
                    ))}
                </ul>
            )}

            {layout === "list" && (
                <DayList data={data} onAdd={onAdd} onEdit={onEdit} />
            )}

            {/* Papan jam */}
            {layout === "table" && (
                <div className="overflow-x-auto rounded-xl border border-border-subtle">
                    <div className="min-w-[760px]">
                        <div
                            className="grid border-b border-border-subtle bg-surface-muted text-[11px] font-semibold text-text-muted"
                            style={{
                                gridTemplateColumns: `56px repeat(${data.lanes.length}, minmax(0, 1fr))`,
                            }}
                        >
                            <div className="sticky left-0 z-10 border-r border-border-subtle bg-surface-muted px-2 py-2 shadow-[2px_0_4px_-2px_rgba(0,0,0,0.08)]">
                                Jam
                            </div>
                            {data.lanes.map((l) => (
                                <div
                                    key={l.value}
                                    className="flex items-center gap-1.5 border-l border-border-subtle px-2 py-2"
                                >
                                    <span
                                        className={`h-2 w-2 rounded-full ${LANE_DOT[l.value]}`}
                                    />
                                    {l.label}
                                </div>
                            ))}
                        </div>
                        <div
                            className="grid"
                            style={{
                                gridTemplateColumns: `56px repeat(${data.lanes.length}, minmax(0, 1fr))`,
                            }}
                        >
                            <div className="sticky left-0 z-10 border-r border-border-subtle bg-surface shadow-[2px_0_4px_-2px_rgba(0,0,0,0.08)]">
                                {hours.map((h) => (
                                    <div
                                        key={h}
                                        style={{ height: ROW_H }}
                                        className={`border-b border-border-subtle px-2 pt-1 text-[11px] tabular-nums ${
                                            isToday && h === data.now_hour
                                                ? "font-bold text-rose-600"
                                                : "text-text-muted"
                                        }`}
                                    >
                                        {hh(h)}.00
                                    </div>
                                ))}
                            </div>
                            {data.lanes.map((l) => (
                                <LaneColumn
                                    key={l.value}
                                    lane={l.value}
                                    hours={hours}
                                    first={first}
                                    last={last}
                                    slots={slots.filter(
                                        (s) => s.lane === l.value,
                                    )}
                                    canEdit={data.can_edit}
                                    nowHour={isToday ? data.now_hour : null}
                                    onAdd={onAdd}
                                    onEdit={onEdit}
                                />
                            ))}
                        </div>
                    </div>
                </div>
            )}
            {data.can_edit && layout === "table" && (
                <p className="text-[11px] text-text-muted">
                    Klik kotak kosong untuk mengisi jadwal di jam itu. Klik nama
                    untuk mengubah atau menghapus.
                </p>
            )}
        </div>
    );
}

/** Jadwal harian dalam bentuk daftar per kolom live, nyaman dibaca di HP. */
function DayList({
    data,
    onAdd,
    onEdit,
}: {
    data: HostLivePayload;
    onAdd: (lane: LaneCode, hour: number) => void;
    onEdit: (slot: HostLiveSlot) => void;
}) {
    const nowHour = data.date === data.today ? data.now_hour : null;
    const groups = data.lanes
        .map((l) => ({
            lane: l,
            slots: data.day_slots
                .filter((s) => s.lane === l.value)
                .sort(
                    (a, b) =>
                        a.start_hour - b.start_hour || a.end_hour - b.end_hour,
                ),
        }))
        .filter((g) => g.slots.length > 0);
    const emptyLive = data.lanes.filter(
        (l) =>
            ["tiktok", "shopee"].includes(l.value) &&
            !groups.some((g) => g.lane.value === l.value),
    );

    if (groups.length === 0 && !data.can_edit) {
        return (
            <p className="rounded-xl border border-dashed border-border-subtle p-6 text-center text-sm text-text-muted">
                Belum ada jadwal live di tanggal ini.
            </p>
        );
    }

    return (
        <div className="space-y-3">
            {groups.map(({ lane, slots }) => {
                const hours = slots.reduce(
                    (n, s) => n + s.end_hour - s.start_hour,
                    0,
                );
                const lastEnd = Math.max(...slots.map((s) => s.end_hour));
                return (
                    <section
                        key={lane.value}
                        className="overflow-hidden rounded-xl border border-border-subtle"
                    >
                        <header className="flex items-center gap-2 bg-surface-muted px-3 py-2">
                            <span
                                className={`h-2.5 w-2.5 rounded-full ${LANE_DOT[lane.value]}`}
                            />
                            <h3 className="text-sm font-semibold text-text-primary">
                                {lane.label}
                            </h3>
                            <span className="text-xs text-text-muted">
                                {hours} jam
                            </span>
                            {data.can_edit && lastEnd < 24 && (
                                <button
                                    type="button"
                                    onClick={() => onAdd(lane.value, lastEnd)}
                                    aria-label={`Tambah jadwal ${lane.label}`}
                                    className="ml-auto inline-flex h-7 items-center gap-1 rounded-lg px-2 text-xs font-semibold text-navy hover:bg-surface"
                                >
                                    <Plus className="h-3.5 w-3.5" />
                                    Tambah
                                </button>
                            )}
                        </header>
                        <ul className="divide-y divide-border-subtle">
                            {slots.map((s) => {
                                const live =
                                    nowHour !== null &&
                                    s.start_hour <= nowHour &&
                                    s.end_hour > nowHour;
                                const warn =
                                    s.crew_id === null
                                        ? "Host belum diisi"
                                        : (s.conflict ?? s.off_day);
                                return (
                                    <li
                                        key={s.id}
                                        className={`flex items-center gap-2 pr-2.5 ${live ? "bg-rose-50/70" : ""}`}
                                    >
                                        <button
                                            type="button"
                                            onClick={() => onEdit(s)}
                                            className="flex min-w-0 flex-1 items-center gap-3 px-3 py-2.5 text-left hover:bg-surface-muted"
                                        >
                                            <span className="w-12 shrink-0 text-right tabular-nums">
                                                <span className="block text-sm font-semibold text-text-primary">
                                                    {hh(s.start_hour)}.00
                                                </span>
                                                <span className="block text-xs text-text-muted">
                                                    {hh(s.end_hour)}.00
                                                </span>
                                            </span>
                                            <span
                                                className={`w-1 self-stretch rounded-full ${LANE_DOT[s.lane]}`}
                                            />
                                            <span className="min-w-0 flex-1">
                                                <span className="flex items-center gap-1.5">
                                                    <span
                                                        className={`truncate text-sm font-semibold ${s.crew_id === null ? "text-amber-700" : "text-text-primary"}`}
                                                    >
                                                        {s.crew_name ??
                                                            "Belum diisi"}
                                                    </span>
                                                    {s.is_freelance && (
                                                        <span className="shrink-0 rounded bg-surface-muted px-1 text-[10px] text-text-muted">
                                                            FL
                                                        </span>
                                                    )}
                                                    {live && (
                                                        <span className="inline-flex shrink-0 items-center gap-1 rounded-full bg-rose-600 px-1.5 py-0.5 text-[10px] font-semibold text-white">
                                                            <Radio className="h-3 w-3" />
                                                            Live
                                                        </span>
                                                    )}
                                                </span>
                                                <span className="block truncate text-xs text-text-muted">
                                                    {[
                                                        `${s.end_hour - s.start_hour} jam`,
                                                        s.location,
                                                        s.note,
                                                    ]
                                                        .filter(Boolean)
                                                        .join(", ")}
                                                </span>
                                                <span className="mt-0.5 block truncate text-[11px] text-text-muted">
                                                    Input:{" "}
                                                    <span className="font-medium text-text-secondary">
                                                        {s.created_by_name ??
                                                            s.input_by ??
                                                            "Impor spreadsheet"}
                                                    </span>
                                                    {s.updated_by_name &&
                                                    s.updated_by_name !==
                                                        (s.created_by_name ??
                                                            s.input_by)
                                                        ? ` · Edit: ${s.updated_by_name}`
                                                        : ""}
                                                    {s.input_at
                                                        ? ` · ${s.input_at}`
                                                        : ""}
                                                </span>
                                                {warn && (
                                                    <span className="mt-0.5 flex items-start gap-1 text-xs text-amber-800">
                                                        <AlertTriangle className="mt-0.5 h-3 w-3 shrink-0" />
                                                        {warn}
                                                    </span>
                                                )}
                                                {s.outside_hours > 0 && (
                                                    <span className="mt-0.5 block text-xs text-text-muted">
                                                        {s.outside_hours} jam di
                                                        luar shift
                                                    </span>
                                                )}
                                            </span>
                                            {data.can_edit && (
                                                <ChevronRight className="h-4 w-4 shrink-0 text-text-muted" />
                                            )}
                                        </button>
                                        <div className="shrink-0">
                                            <RecordHistoryButton
                                                type="slot-live"
                                                id={s.id}
                                                label="Riwayat"
                                            />
                                        </div>
                                    </li>
                                );
                            })}
                        </ul>
                    </section>
                );
            })}

            {data.can_edit && emptyLive.length > 0 && (
                <div className="flex flex-wrap gap-2">
                    {emptyLive.map((l) => (
                        <button
                            key={l.value}
                            type="button"
                            onClick={() => onAdd(l.value, 19)}
                            className="inline-flex h-10 flex-1 items-center justify-center gap-1.5 rounded-xl border border-dashed border-border-subtle px-3 text-xs font-semibold text-text-muted hover:bg-surface-muted hover:text-text-primary"
                        >
                            <Plus className="h-3.5 w-3.5" />
                            Isi {l.label}
                        </button>
                    ))}
                </div>
            )}
        </div>
    );
}

function LaneColumn({
    lane,
    hours,
    first,
    last,
    slots,
    canEdit,
    nowHour,
    onAdd,
    onEdit,
}: {
    lane: LaneCode;
    hours: number[];
    first: number;
    last: number;
    slots: HostLiveSlot[];
    canEdit: boolean;
    nowHour: number | null;
    onAdd: (lane: LaneCode, hour: number) => void;
    onEdit: (slot: HostLiveSlot) => void;
}) {
    // Blok yang jamnya bertumpuk di kolom yang sama, contoh dua host bareng, dibagi lebarnya.
    const placed = useMemo(() => {
        const sorted = [...slots].sort(
            (a, b) => a.start_hour - b.start_hour || a.end_hour - b.end_hour,
        );
        const ends: number[] = [];
        const out = sorted.map((s) => {
            let col = ends.findIndex((e) => e <= s.start_hour);
            if (col === -1) {
                col = ends.length;
                ends.push(s.end_hour);
            } else {
                ends[col] = s.end_hour;
            }
            return { s, col };
        });
        return { out, cols: Math.max(1, ends.length) };
    }, [slots]);

    return (
        <div className="relative border-l border-border-subtle">
            {hours.map((h) => (
                <button
                    key={h}
                    type="button"
                    disabled={!canEdit}
                    onClick={() => onAdd(lane, h)}
                    aria-label={`Isi jam ${hh(h)}.00`}
                    style={{ height: ROW_H }}
                    className={`block w-full border-b border-border-subtle ${
                        nowHour === h ? "bg-rose-50/50" : ""
                    } ${canEdit ? "hover:bg-surface-muted" : "cursor-default"}`}
                />
            ))}
            {placed.out.map(({ s, col }) => {
                const top = (Math.max(s.start_hour, first) - first) * ROW_H;
                const height =
                    (Math.min(s.end_hour, last) -
                        Math.max(s.start_hour, first)) *
                    ROW_H;
                if (height <= 0) return null;
                const width = 100 / placed.cols;
                const flagged = s.conflict || s.off_day || s.crew_id === null;
                return (
                    <button
                        key={s.id}
                        type="button"
                        onClick={() => onEdit(s)}
                        title={[
                            s.crew_name ?? "Host belum diisi",
                            range(s.start_hour, s.end_hour),
                            s.location,
                            s.note,
                            s.conflict,
                            s.off_day,
                            s.outside_hours > 0
                                ? `${s.outside_hours} jam di luar shift`
                                : null,
                            s.created_by_name
                                ? `Diinput oleh ${s.created_by_name}${s.created_at_label ? `, ${s.created_at_label}` : ""}`
                                : s.input_by
                                  ? `Diinput oleh ${s.input_by}, ${s.input_at}`
                                  : "Dari impor spreadsheet",
                            s.updated_by_name &&
                            s.updated_by_name !== s.created_by_name
                                ? `Diubah oleh ${s.updated_by_name}${s.updated_at_label ? `, ${s.updated_at_label}` : ""}`
                                : null,
                        ]
                            .filter(Boolean)
                            .join("\n")}
                        style={{
                            top: top + 2,
                            height: height - 4,
                            left: `calc(${col * width}% + 3px)`,
                            width: `calc(${width}% - 6px)`,
                        }}
                        className={`absolute flex flex-col justify-start overflow-hidden rounded-lg border px-1.5 py-1 text-left text-[11px] leading-tight shadow-xs hover:brightness-95 ${
                            LANE_STYLE[lane]
                        } ${flagged ? "ring-2 ring-amber-400" : ""}`}
                    >
                        <span className="block truncate font-semibold">
                            {s.crew_name ?? "Belum diisi"}
                        </span>
                        <span className="block truncate tabular-nums opacity-80">
                            {hh(s.start_hour)} sampai {hh(s.end_hour)}
                        </span>
                        {s.location && (
                            <span className="block truncate opacity-80">
                                {s.location}
                            </span>
                        )}
                        {(s.created_by_name || s.input_by) &&
                            height >= ROW_H * 2 && (
                                <span className="block truncate text-[10px] opacity-75">
                                    Input: {s.created_by_name ?? s.input_by}
                                </span>
                            )}
                        {s.outside_hours > 0 && height >= ROW_H * 2 && (
                            <span className="block truncate opacity-70">
                                +{s.outside_hours} jam luar shift
                            </span>
                        )}
                    </button>
                );
            })}
        </div>
    );
}

/** Deretan tanggal sebulan: titik menandai hari yang sudah punya jadwal. */
function MonthStrip({
    data,
    onPick,
    selected,
}: {
    data: HostLivePayload;
    onPick: (d: string) => void;
    selected?: string;
}) {
    const current = selected ?? data.date;
    const days = monthDays(data.month);
    const boxRef = useRef<HTMLDivElement>(null);
    // Geser deretan tanggal supaya tanggal terpilih terlihat, terutama di layar HP.
    useEffect(() => {
        const box = boxRef.current;
        const el = box?.querySelector<HTMLElement>("[data-active=true]");
        if (box && el) {
            box.scrollLeft =
                el.offsetLeft - box.clientWidth / 2 + el.clientWidth / 2;
        }
    }, [current]);
    return (
        <div ref={boxRef} className="relative overflow-x-auto">
            <div className="flex min-w-max gap-1">
                {days.map((d) => {
                    const info = data.days[d];
                    const active = d === current;
                    const warn =
                        info &&
                        (info.conflicts > 0 ||
                            info.off_day > 0 ||
                            info.empty_host > 0);
                    const wd = weekday(d);
                    return (
                        <button
                            key={d}
                            type="button"
                            data-active={active}
                            onClick={() => onPick(d)}
                            title={
                                info
                                    ? `${longDate(d)}: ${info.live_hours} jam live${warn ? ", ada yang perlu dicek" : ""}`
                                    : `${longDate(d)}: belum ada jadwal`
                            }
                            className={`flex w-9 flex-col items-center rounded-lg py-1 text-[11px] ${
                                active
                                    ? "bg-navy text-white"
                                    : d === data.today
                                      ? "bg-rose-50 text-text-primary ring-1 ring-rose-200"
                                      : "text-text-primary hover:bg-surface-muted"
                            }`}
                        >
                            <span
                                className={`text-[10px] ${active ? "text-white/80" : wd === 0 || wd === 6 ? "text-rose-500" : "text-text-muted"}`}
                            >
                                {DAY_SHORT[wd]}
                            </span>
                            <span className="font-semibold tabular-nums">
                                {Number(d.slice(8))}
                            </span>
                            <span
                                className={`mt-0.5 h-1.5 w-1.5 rounded-full ${
                                    !info
                                        ? "bg-transparent"
                                        : warn
                                          ? "bg-amber-500"
                                          : active
                                            ? "bg-white"
                                            : "bg-emerald-500"
                                }`}
                            />
                        </button>
                    );
                })}
            </div>
        </div>
    );
}

function laneLabel(data: HostLivePayload, lane: LaneCode): string {
    return data.lanes.find((l) => l.value === lane)?.label ?? lane;
}

// ---------------------------------------------------------------------------
// Shift bulanan: baris crew, kolom tanggal
// ---------------------------------------------------------------------------

function ShiftView({
    data,
    onCell,
    onOpenDay,
}: {
    data: HostLivePayload;
    onCell: (crew: HostLiveCrew, date: string) => void;
    onOpenDay: (date: string) => void;
}) {
    const days = monthDays(data.month);
    const crews = data.crews.filter(
        (c) =>
            (c.is_active && !c.is_freelance) ||
            data.shifts[String(c.id)] !== undefined,
    );
    const codeLabel = (code: string) =>
        data.shift_codes.find((c) => c.code === code)?.label ?? code;
    const [layout, setLayout] = useLayout();
    const [day, setDay] = useState(
        data.date.startsWith(data.month) ? data.date : days[0],
    );

    return (
        <div className="space-y-3 p-3 sm:p-4">
            <div className="flex flex-wrap items-end gap-3">
                <div className="min-w-0 flex-1">
                    <h2 className="text-sm font-semibold text-text-primary">
                        Shift {monthLabel(data.month)}
                    </h2>
                    <p className="text-xs text-text-muted">
                        {data.can_edit
                            ? layout === "list"
                                ? "Ketuk nama untuk mengisi atau mengubah shift."
                                : "Klik kotak untuk mengisi shift. Bisa langsung untuk beberapa hari sekaligus."
                            : "Shift kerja host dan operator bulan ini."}
                    </p>
                </div>
                <LayoutToggle
                    value={layout}
                    onChange={setLayout}
                    tableLabel="Tabel"
                />
            </div>

            {layout === "list" ? (
                <>
                    <MonthStrip data={data} onPick={setDay} selected={day} />
                    <ShiftDayList
                        data={data}
                        crews={crews}
                        day={day}
                        codeLabel={codeLabel}
                        onCell={onCell}
                        onOpenDay={onOpenDay}
                    />
                </>
            ) : (
                <>
                    <div className="flex flex-wrap items-end gap-3">
                        <div className="flex flex-wrap gap-1.5 text-[11px]">
                            {data.shift_codes.map((c) => (
                                <span
                                    key={c.code}
                                    className={`inline-flex items-center gap-1 rounded-md px-1.5 py-0.5 ${SHIFT_STYLE[c.code]}`}
                                >
                                    <b>{SHIFT_SHORT[c.code]}</b>
                                    {c.label}
                                    {data.shift_times[c.code]
                                        ? ` ${data.shift_times[c.code].replace("-", " sampai ")}`
                                        : ""}
                                </span>
                            ))}
                        </div>
                    </div>

                    <div className="overflow-x-auto rounded-xl border border-border-subtle">
                        <table className="w-max min-w-full border-collapse text-[11px]">
                            <thead>
                                <tr className="bg-surface-muted text-text-muted">
                                    <th className="sticky left-0 z-10 min-w-[92px] border-r border-border-subtle bg-surface-muted px-2 py-1.5 text-left font-semibold shadow-[2px_0_4px_-2px_rgba(0,0,0,0.08)] sm:min-w-[120px]">
                                        Nama
                                    </th>
                                    {days.map((d) => {
                                        const wd = weekday(d);
                                        return (
                                            <th
                                                key={d}
                                                className={`w-8 min-w-8 border-l border-border-subtle px-0.5 py-1 text-center font-semibold ${
                                                    d === data.today
                                                        ? "bg-rose-100 text-rose-800"
                                                        : wd === 0 || wd === 6
                                                          ? "text-rose-500"
                                                          : ""
                                                }`}
                                            >
                                                <button
                                                    type="button"
                                                    onClick={() => onOpenDay(d)}
                                                    title={`Buka jadwal ${longDate(d)}`}
                                                    className="block w-full"
                                                >
                                                    <span className="block text-[9px] font-normal">
                                                        {DAY_SHORT[wd]}
                                                    </span>
                                                    {Number(d.slice(8))}
                                                </button>
                                            </th>
                                        );
                                    })}
                                    {[
                                        "Kerja",
                                        "Libur",
                                        "Sakit",
                                        "Cuti",
                                        "Izin",
                                    ].map((h) => (
                                        <th
                                            key={h}
                                            className="border-l border-border-subtle px-1.5 py-1 text-center font-semibold"
                                        >
                                            {h}
                                        </th>
                                    ))}
                                </tr>
                            </thead>
                            <tbody>
                                {crews.map((c) => {
                                    const row = data.shifts[String(c.id)] ?? {};
                                    const count = (codes: string[]) =>
                                        Object.values(row).filter((s) =>
                                            codes.includes(s.code),
                                        ).length;
                                    return (
                                        <tr
                                            key={c.id}
                                            className="border-t border-border-subtle"
                                        >
                                            <th className="sticky left-0 z-10 border-r border-border-subtle bg-surface px-2 py-1 text-left font-semibold text-text-primary shadow-[2px_0_4px_-2px_rgba(0,0,0,0.08)]">
                                                {c.name}
                                                <span className="ml-1 font-normal text-text-muted">
                                                    {c.role === "host"
                                                        ? "Host"
                                                        : "OP"}
                                                </span>
                                            </th>
                                            {days.map((d) => {
                                                const s = row[d];
                                                return (
                                                    <td
                                                        key={d}
                                                        className={`border-l border-border-subtle p-0.5 text-center ${d === data.today ? "bg-rose-50/60" : ""}`}
                                                    >
                                                        <button
                                                            type="button"
                                                            disabled={
                                                                !data.can_edit
                                                            }
                                                            onClick={() =>
                                                                onCell(c, d)
                                                            }
                                                            title={
                                                                s
                                                                    ? `${c.name}, ${longDate(d)}: ${codeLabel(s.code)}${s.time ? ` ${s.time}` : ""}${s.note ? `. ${s.note}` : ""}${s.by ? `\nDiisi oleh ${s.by}` : ""}`
                                                                    : `${c.name}, ${longDate(d)}: belum diisi`
                                                            }
                                                            className={`relative flex h-7 w-7 items-center justify-center rounded-md font-semibold ${
                                                                s
                                                                    ? SHIFT_STYLE[
                                                                          s.code
                                                                      ]
                                                                    : "text-text-muted/40"
                                                            } ${data.can_edit ? "hover:ring-2 hover:ring-navy/30" : "cursor-default"}`}
                                                        >
                                                            {s
                                                                ? SHIFT_SHORT[
                                                                      s.code
                                                                  ]
                                                                : "·"}
                                                            {s?.note && (
                                                                <span className="absolute top-0.5 right-0.5 h-1.5 w-1.5 rounded-full bg-amber-500" />
                                                            )}
                                                        </button>
                                                    </td>
                                                );
                                            })}
                                            {[
                                                ["A", "B", "C", "FULL", "HALF"],
                                                ["LIBUR"],
                                                ["SICK"],
                                                ["CUTI"],
                                                ["UNPAID"],
                                            ].map((codes) => (
                                                <td
                                                    key={codes.join()}
                                                    className="border-l border-border-subtle px-1.5 text-center tabular-nums text-text-primary"
                                                >
                                                    {count(codes) || ""}
                                                </td>
                                            ))}
                                        </tr>
                                    );
                                })}
                            </tbody>
                        </table>
                    </div>
                </>
            )}
        </div>
    );
}

const WORK_CODES = ["A", "B", "C", "FULL", "HALF"];

/** Shift satu hari: siapa masuk jam berapa, siapa tidak masuk. */
function ShiftDayList({
    data,
    crews,
    day,
    codeLabel,
    onCell,
    onOpenDay,
}: {
    data: HostLivePayload;
    crews: HostLiveCrew[];
    day: string;
    codeLabel: (code: string) => string;
    onCell: (crew: HostLiveCrew, date: string) => void;
    onOpenDay: (date: string) => void;
}) {
    const rows = crews.map((c) => ({
        crew: c,
        shift: data.shifts[String(c.id)]?.[day] ?? null,
    }));
    const working = rows
        .filter((r) => r.shift && WORK_CODES.includes(r.shift.code))
        .sort((a, b) =>
            (a.shift?.time ?? "").localeCompare(b.shift?.time ?? ""),
        );
    const away = rows.filter(
        (r) => r.shift && !WORK_CODES.includes(r.shift.code),
    );
    const empty = rows.filter((r) => !r.shift);

    const group = (title: string, list: typeof rows) =>
        list.length > 0 && (
            <section className="overflow-hidden rounded-xl border border-border-subtle">
                <h3 className="bg-surface-muted px-3 py-2 text-xs font-semibold text-text-muted">
                    {title}
                    <span className="ml-1 font-normal">
                        {list.length} orang
                    </span>
                </h3>
                <ul className="divide-y divide-border-subtle">
                    {list.map(({ crew, shift }) => (
                        <li key={crew.id}>
                            <button
                                type="button"
                                disabled={!data.can_edit}
                                onClick={() => onCell(crew, day)}
                                className={`flex w-full items-center gap-3 px-3 py-2.5 text-left ${data.can_edit ? "hover:bg-surface-muted" : "cursor-default"}`}
                            >
                                <span
                                    className={`flex h-9 w-9 shrink-0 items-center justify-center rounded-lg text-sm font-bold ${
                                        shift
                                            ? SHIFT_STYLE[shift.code]
                                            : "border border-dashed border-border-subtle text-text-muted"
                                    }`}
                                >
                                    {shift ? SHIFT_SHORT[shift.code] : "?"}
                                </span>
                                <span className="min-w-0 flex-1">
                                    <span className="block truncate text-sm font-semibold text-text-primary">
                                        {crew.name}
                                        <span className="ml-1.5 text-xs font-normal text-text-muted">
                                            {crew.role === "host"
                                                ? "Host"
                                                : "Operator"}
                                        </span>
                                    </span>
                                    <span className="block truncate text-xs text-text-muted">
                                        {shift
                                            ? [
                                                  codeLabel(shift.code),
                                                  shift.time
                                                      ?.replace(":", ".")
                                                      .replace(":", ".")
                                                      .replace("-", " sampai "),
                                                  shift.note,
                                              ]
                                                  .filter(Boolean)
                                                  .join(", ")
                                            : "Shift belum diisi"}
                                    </span>
                                    {shift?.by && (
                                        <span className="block truncate text-[11px] text-text-muted/80">
                                            Diisi oleh {shift.by}
                                        </span>
                                    )}
                                </span>
                                {data.can_edit && (
                                    <ChevronRight className="h-4 w-4 shrink-0 text-text-muted" />
                                )}
                            </button>
                        </li>
                    ))}
                </ul>
            </section>
        );

    return (
        <div className="space-y-3">
            <div className="flex flex-wrap items-center gap-2">
                <h3 className="text-sm font-semibold text-text-primary">
                    {longDate(day)}
                </h3>
                <button
                    type="button"
                    onClick={() => onOpenDay(day)}
                    className="ml-auto inline-flex h-8 items-center gap-1 rounded-lg px-2 text-xs font-semibold text-navy hover:bg-surface-muted"
                >
                    <CalendarDays className="h-3.5 w-3.5" />
                    Lihat jadwal live
                </button>
            </div>
            {group("Masuk kerja", working)}
            {group("Tidak masuk", away)}
            {group("Belum diisi", empty)}
        </div>
    );
}

// ---------------------------------------------------------------------------
// Rekap bulan
// ---------------------------------------------------------------------------

function RecapView({
    data,
    onOpenDay,
}: {
    data: HostLivePayload;
    onOpenDay: (d: string) => void;
}) {
    const hosts = data.summary.filter((r) => r.role === "host");
    const ops = data.summary.filter((r) => r.role === "operator");
    const maxLive = Math.max(1, ...hosts.map((r) => r.live_total));
    const problemDays = Object.entries(data.days)
        .filter(([, i]) => i.conflicts + i.off_day + i.empty_host > 0)
        .sort(([a], [b]) => a.localeCompare(b));
    const totalLive = hosts.reduce((n, r) => n + r.live_total, 0);

    return (
        <div className="space-y-4 p-3 sm:p-4">
            <div>
                <h2 className="text-sm font-semibold text-text-primary">
                    Rekap {monthLabel(data.month)}
                </h2>
                <p className="text-xs text-text-muted">
                    Dihitung dari jadwal di aplikasi. Total {totalLive} jam live
                    terjadwal. Jam di luar shift adalah jam jadwal yang melewati
                    jam shift A, B, atau C orang tersebut.
                </p>
            </div>

            <RecapTable
                title="Host"
                rows={hosts}
                columns={[
                    [
                        "Jam live",
                        (r) => <LiveBar value={r.live_total} max={maxLive} />,
                    ],
                    ...HOST_STATS,
                ]}
            />
            <RecapCards
                title="Host"
                rows={hosts}
                headline="jam live"
                value={(r) => r.live_total}
                max={maxLive}
                stats={HOST_STATS}
            />
            <RecapTable
                title="Operator"
                rows={ops}
                columns={[
                    ["Jam operator", (r) => r.operator],
                    ...OPERATOR_STATS,
                ]}
            />
            <RecapCards
                title="Operator"
                rows={ops}
                headline="jam operator"
                value={(r) => r.operator}
                max={Math.max(1, ...ops.map((r) => r.operator))}
                stats={OPERATOR_STATS}
            />

            <div className="rounded-xl border border-border-subtle p-3">
                <h3 className="text-xs font-semibold text-text-primary">
                    Hari yang perlu dicek
                </h3>
                {problemDays.length === 0 ? (
                    <p className="mt-1 text-xs text-text-muted">
                        Tidak ada bentrok atau host kosong bulan ini.
                    </p>
                ) : (
                    <ul className="mt-1.5 flex flex-wrap gap-1.5">
                        {problemDays.map(([d, i]) => (
                            <li key={d}>
                                <button
                                    type="button"
                                    onClick={() => onOpenDay(d)}
                                    className="inline-flex items-center gap-1 rounded-lg border border-amber-200 bg-amber-50 px-2 py-1 text-[11px] text-amber-950 hover:bg-amber-100"
                                >
                                    <CalendarDays className="h-3 w-3" />
                                    <b>
                                        {Number(d.slice(8))}{" "}
                                        {MONTH_LONG[
                                            Number(d.slice(5, 7)) - 1
                                        ].slice(0, 3)}
                                    </b>
                                    {[
                                        i.conflicts
                                            ? `${i.conflicts} bentrok`
                                            : null,
                                        i.off_day
                                            ? `${i.off_day} saat tidak masuk`
                                            : null,
                                        i.empty_host
                                            ? `${i.empty_host} host kosong`
                                            : null,
                                    ]
                                        .filter(Boolean)
                                        .join(", ")}
                                </button>
                            </li>
                        ))}
                    </ul>
                )}
            </div>
        </div>
    );
}

type RecapColumn = [string, (r: HostLiveSummary) => ReactNode];
type RecapStat = [string, (r: HostLiveSummary) => number];

const LEAVE_STATS: RecapStat[] = [
    ["Hari kerja", (r) => r.work_days],
    ["Libur", (r) => r.libur],
    ["Sakit", (r) => r.sick],
    ["Cuti", (r) => r.cuti],
    ["Izin", (r) => r.unpaid],
];

const HOST_STATS: RecapStat[] = [
    ["TikTok", (r) => r.tiktok],
    ["Shopee", (r) => r.shopee],
    ["Live luar", (r) => r.external],
    ["Konten", (r) => r.content],
    ["Hari live", (r) => r.live_days],
    ["Luar shift", (r) => r.outside_hours],
    ...LEAVE_STATS,
];

const OPERATOR_STATS: RecapStat[] = [
    ["Hari tugas", (r) => r.live_days],
    ["Luar shift", (r) => r.outside_hours],
    ...LEAVE_STATS,
];

/** Rekap versi HP: satu kartu per orang, angka tersusun tiga kolom. */
function RecapCards({
    title,
    rows,
    headline,
    value,
    max,
    stats,
}: {
    title: string;
    rows: HostLiveSummary[];
    headline: string;
    value: (r: HostLiveSummary) => number;
    max: number;
    stats: RecapStat[];
}) {
    if (rows.length === 0) return null;
    return (
        <section className="space-y-2 md:hidden">
            <h3 className="text-xs font-semibold text-text-muted">{title}</h3>
            {rows.map((r) => (
                <div
                    key={r.crew_id}
                    className="rounded-xl border border-border-subtle p-3"
                >
                    <div className="flex items-baseline gap-2">
                        <span className="min-w-0 flex-1 truncate text-sm font-semibold text-text-primary">
                            {r.name}
                            {r.is_freelance && (
                                <span className="ml-1.5 text-xs font-normal text-text-muted">
                                    freelance
                                </span>
                            )}
                        </span>
                        <span className="shrink-0 text-lg font-bold tabular-nums text-text-primary">
                            {value(r)}
                        </span>
                        <span className="shrink-0 text-xs text-text-muted">
                            {headline}
                        </span>
                    </div>
                    <div className="mt-1.5 h-1.5 overflow-hidden rounded-full bg-surface-muted">
                        <div
                            className="h-full rounded-full bg-navy"
                            style={{ width: `${(value(r) / max) * 100}%` }}
                        />
                    </div>
                    <dl className="mt-2.5 grid grid-cols-2 gap-x-3 gap-y-2 min-[380px]:grid-cols-3">
                        {stats.map(([label, f]) => {
                            const v = f(r);
                            return (
                                <div key={label} className="min-w-0">
                                    <dt className="truncate text-[11px] text-text-muted">
                                        {label}
                                    </dt>
                                    <dd
                                        className={`text-sm font-semibold tabular-nums ${v === 0 ? "text-text-muted/50" : "text-text-primary"}`}
                                    >
                                        {v}
                                    </dd>
                                </div>
                            );
                        })}
                    </dl>
                </div>
            ))}
        </section>
    );
}

function LiveBar({ value, max }: { value: number; max: number }) {
    return (
        <span className="flex items-center gap-1.5">
            <span className="h-1.5 w-16 overflow-hidden rounded-full bg-surface-muted">
                <span
                    className="block h-full rounded-full bg-navy"
                    style={{ width: `${(value / max) * 100}%` }}
                />
            </span>
            <b className="tabular-nums">{value}</b>
        </span>
    );
}

function RecapTable({
    title,
    rows,
    columns,
}: {
    title: string;
    rows: HostLiveSummary[];
    columns: RecapColumn[];
}) {
    if (rows.length === 0) return null;
    return (
        <div className="hidden overflow-x-auto rounded-xl border border-border-subtle md:block">
            <table className="w-full min-w-[640px] text-xs">
                <thead className="bg-surface-muted text-[11px] text-text-muted">
                    <tr>
                        <th className="px-2.5 py-2 text-left font-semibold">
                            {title}
                        </th>
                        {columns.map(([h]) => (
                            <th
                                key={h}
                                className="px-2 py-2 text-right font-semibold whitespace-nowrap"
                            >
                                {h}
                            </th>
                        ))}
                    </tr>
                </thead>
                <tbody>
                    {rows.map((r) => (
                        <tr
                            key={r.crew_id}
                            className="border-t border-border-subtle"
                        >
                            <td className="px-2.5 py-1.5 font-semibold text-text-primary">
                                {r.name}
                                {r.is_freelance && (
                                    <span className="ml-1 text-[10px] font-normal text-text-muted">
                                        freelance
                                    </span>
                                )}
                            </td>
                            {columns.map(([h, f]) => {
                                const v = f(r);
                                return (
                                    <td
                                        key={h}
                                        className="px-2 py-1.5 text-right tabular-nums text-text-primary"
                                    >
                                        {v === 0 ? (
                                            <span className="text-text-muted/50">
                                                0
                                            </span>
                                        ) : (
                                            v
                                        )}
                                    </td>
                                );
                            })}
                        </tr>
                    ))}
                </tbody>
            </table>
        </div>
    );
}

// ---------------------------------------------------------------------------
// Panel input
// ---------------------------------------------------------------------------

const fieldClass =
    "w-full rounded-lg border border-border-subtle bg-surface px-2.5 py-2 text-[14px] sm:text-[13px] outline-none focus:border-navy";

function Field({
    label,
    children,
    className = "",
}: {
    label: string;
    children: ReactNode;
    className?: string;
}) {
    return (
        <label className={`block ${className}`}>
            <span className="mb-1 block text-[11px] font-semibold text-text-muted">
                {label}
            </span>
            {children}
        </label>
    );
}

function WeekdayPicker({
    value,
    onChange,
}: {
    value: number[];
    onChange: (v: number[]) => void;
}) {
    return (
        <div className="flex flex-wrap gap-1">
            {WEEK_ORDER.map((d) => {
                const on = value.includes(d);
                return (
                    <button
                        key={d}
                        type="button"
                        aria-pressed={on}
                        onClick={() =>
                            onChange(
                                on
                                    ? value.filter((x) => x !== d)
                                    : [...value, d],
                            )
                        }
                        className={`h-7 w-10 rounded-lg text-[11px] font-semibold ${
                            on
                                ? "bg-navy text-white"
                                : "border border-border-subtle text-text-muted hover:bg-surface-muted"
                        }`}
                    >
                        {DAY_SHORT[d]}
                    </button>
                );
            })}
        </div>
    );
}

function firstError(errors: Record<string, string>): string {
    return Object.values(errors)[0] ?? "Gagal menyimpan.";
}

function PanelActions({
    saving,
    onClose,
    submitLabel,
    extra,
}: {
    saving: boolean;
    onClose: () => void;
    submitLabel: string;
    extra?: ReactNode;
}) {
    return (
        <div className="mt-4 flex items-center gap-2">
            {extra}
            <div className="ml-auto flex gap-2">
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
                    {submitLabel}
                </button>
            </div>
        </div>
    );
}

function CrewSelect({
    crews,
    lane,
    value,
    onChange,
}: {
    crews: HostLiveCrew[];
    lane: LaneCode;
    value: number | null;
    onChange: (v: number | null) => void;
}) {
    const usable = crews.filter((c) => c.is_active || c.id === value);
    const primaryRole = lane === "operator" ? "operator" : "host";
    const groups: [string, HostLiveCrew[]][] = [
        [
            primaryRole === "host" ? "Host" : "Operator",
            usable.filter((c) => c.role === primaryRole && !c.is_freelance),
        ],
        ["Freelance", usable.filter((c) => c.is_freelance)],
        [
            primaryRole === "host" ? "Operator" : "Host",
            usable.filter((c) => c.role !== primaryRole && !c.is_freelance),
        ],
    ];
    return (
        <select
            value={value ?? ""}
            onChange={(e) =>
                onChange(e.target.value ? Number(e.target.value) : null)
            }
            className={fieldClass}
        >
            <option value="">Belum ditentukan</option>
            {groups.map(([label, list]) =>
                list.length ? (
                    <optgroup key={label} label={label}>
                        {list.map((c) => (
                            <option key={c.id} value={c.id}>
                                {c.name}
                            </option>
                        ))}
                    </optgroup>
                ) : null,
            )}
        </select>
    );
}

function SlotPanel({
    data,
    draft,
    onClose,
}: {
    data: HostLivePayload;
    draft: SlotDraft;
    onClose: () => void;
}) {
    const [form, setForm] = useState<SlotDraft>(draft);
    const [repeat, setRepeat] = useState(false);
    const [until, setUntil] = useState(addDays(data.date, 6));
    const [days, setDays] = useState<number[]>([1, 2, 3, 4, 5]);
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const { ask: askConfirm, dialog: confirmDialog } = useConfirmDialog();
    const isEdit = draft.id !== undefined;

    const set = <K extends keyof SlotDraft>(k: K, v: SlotDraft[K]) =>
        setForm((f) => ({ ...f, [k]: v }));

    const submit = (e: FormEvent) => {
        e.preventDefault();
        setSaving(true);
        setError(null);
        const payload = {
            lane: form.lane,
            start_hour: form.start_hour,
            end_hour: form.end_hour,
            live_crew_id: form.crew_id,
            location: form.location || null,
            note: form.note || null,
        };
        const opts = {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => onClose(),
            onError: (errs: Record<string, string>) =>
                setError(firstError(errs)),
            onFinish: () => setSaving(false),
        };
        if (isEdit) {
            router.put(`/tasks/host-live/slots/${draft.id}`, payload, opts);
        } else {
            router.post(
                "/tasks/host-live/slots",
                {
                    ...payload,
                    slot_date: data.date,
                    repeat_until: repeat ? until : null,
                    weekdays: repeat ? days : null,
                },
                opts,
            );
        }
    };

    const remove = async () => {
        if (!isEdit) return;
        const ok = await askConfirm({
            title: "Hapus jadwal LIVE ini?",
            message: "Slot jadwal yang dipilih akan dihapus dari daftar.",
            confirmLabel: "Hapus jadwal",
            danger: true,
        });
        if (!ok) return;
        setSaving(true);
        setError(null);
        router.delete(`/tasks/host-live/slots/${draft.id}`, {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => onClose(),
            onError: (errs: Record<string, string>) =>
                setError(firstError(errs)),
            onFinish: () => setSaving(false),
        });
    };

    if (isEdit && !data.can_edit) {
        const crewName =
            data.crews.find((c) => c.id === draft.crew_id)?.name ??
            "Host belum diisi";
        return (
            <SidePanel
                title="Detail jadwal dan riwayat input"
                description={longDate(data.date)}
                onClose={onClose}
                width="28rem"
            >
                <div className="space-y-3 text-xs">
                    <div className="rounded-xl border border-border-subtle bg-surface-muted/40 p-3 space-y-1.5">
                        <p className="text-sm font-semibold text-text-primary">
                            {crewName}
                        </p>
                        <p className="text-text-secondary">
                            {laneLabel(data, draft.lane)} ·{" "}
                            {range(draft.start_hour, draft.end_hour)} (
                            {draft.end_hour - draft.start_hour} jam)
                        </p>
                        {draft.location && (
                            <p className="text-text-muted">
                                Tempat: {draft.location}
                            </p>
                        )}
                        {draft.note && (
                            <p className="text-text-muted">
                                Catatan: {draft.note}
                            </p>
                        )}
                    </div>

                    <div className="rounded-xl border border-border-subtle bg-surface p-3 space-y-2">
                        <div className="flex items-start justify-between gap-2">
                            <div className="space-y-0.5 text-[11.5px] text-text-muted">
                                <p>
                                    Diinput oleh:{" "}
                                    <span className="font-semibold text-text-primary">
                                        {draft.created_by_name ??
                                            draft.input_by ??
                                            "Impor spreadsheet"}
                                    </span>
                                    {draft.created_at_label
                                        ? ` (${draft.created_at_label})`
                                        : draft.input_at
                                          ? ` (${draft.input_at})`
                                          : ""}
                                </p>
                                {draft.updated_by_name && (
                                    <p>
                                        Terakhir diubah:{" "}
                                        <span className="font-semibold text-text-primary">
                                            {draft.updated_by_name}
                                        </span>
                                        {draft.updated_at_label
                                            ? ` (${draft.updated_at_label})`
                                            : ""}
                                    </p>
                                )}
                            </div>
                            {draft.id && (
                                <RecordHistoryButton
                                    type="slot-live"
                                    id={draft.id}
                                    label="Riwayat"
                                />
                            )}
                        </div>
                    </div>

                    <div className="flex justify-end pt-1">
                        <button
                            type="button"
                            onClick={onClose}
                            className="h-9 rounded-lg border border-border-subtle px-4 text-xs font-semibold text-text-primary hover:bg-surface-muted"
                        >
                            Tutup
                        </button>
                    </div>
                </div>
            </SidePanel>
        );
    }

    return (
        <SidePanel
            title={isEdit ? "Ubah jadwal" : "Tambah jadwal"}
            description={longDate(data.date)}
            onClose={onClose}
            width="28rem"
        >
            <form onSubmit={submit} className="space-y-3">
                {isEdit && (
                    <div className="flex flex-wrap items-center justify-between gap-2 rounded-lg bg-surface-muted px-2.5 py-2 text-[11px] text-text-muted">
                        <div className="min-w-0 flex-1 space-y-0.5">
                            <p className="flex items-center gap-1.5">
                                <PenLine className="h-3.5 w-3.5 shrink-0" />
                                <span>
                                    Diinput:{" "}
                                    <b className="text-text-primary">
                                        {draft.created_by_name ??
                                            draft.input_by ??
                                            "Impor spreadsheet"}
                                    </b>
                                    {draft.created_at_label
                                        ? ` (${draft.created_at_label})`
                                        : draft.input_at
                                          ? ` (${draft.input_at})`
                                          : ""}
                                </span>
                            </p>
                            {draft.updated_by_name &&
                                draft.updated_by_name !==
                                    draft.created_by_name && (
                                    <p className="pl-5">
                                        Diubah:{" "}
                                        <b className="text-text-primary">
                                            {draft.updated_by_name}
                                        </b>
                                        {draft.updated_at_label
                                            ? ` (${draft.updated_at_label})`
                                            : ""}
                                    </p>
                                )}
                        </div>
                        {draft.id && (
                            <RecordHistoryButton
                                type="slot-live"
                                id={draft.id}
                                label="Riwayat"
                            />
                        )}
                    </div>
                )}
                <div>
                    <span className="mb-1 block text-[11px] font-semibold text-text-muted">
                        Kolom
                    </span>
                    <div className="grid grid-cols-2 gap-1.5 sm:grid-cols-3">
                        {data.lanes.map((l) => (
                            <button
                                key={l.value}
                                type="button"
                                aria-pressed={form.lane === l.value}
                                onClick={() => set("lane", l.value)}
                                className={`flex h-9 items-center gap-1.5 rounded-lg border px-2 text-[11px] font-semibold ${
                                    form.lane === l.value
                                        ? "border-navy bg-navy/5 text-text-primary"
                                        : "border-border-subtle text-text-muted hover:bg-surface-muted"
                                }`}
                            >
                                <span
                                    className={`h-2 w-2 shrink-0 rounded-full ${LANE_DOT[l.value]}`}
                                />
                                <span className="truncate">{l.label}</span>
                            </button>
                        ))}
                    </div>
                </div>

                <div className="grid grid-cols-2 gap-2.5">
                    <Field label="Jam mulai">
                        <select
                            value={form.start_hour}
                            onChange={(e) => {
                                const v = Number(e.target.value);
                                setForm((f) => ({
                                    ...f,
                                    start_hour: v,
                                    end_hour:
                                        f.end_hour <= v
                                            ? Math.min(24, v + 1)
                                            : f.end_hour,
                                }));
                            }}
                            className={fieldClass}
                        >
                            {Array.from({ length: 24 }, (_, h) => (
                                <option key={h} value={h}>
                                    {hh(h)}.00
                                </option>
                            ))}
                        </select>
                    </Field>
                    <Field label="Jam selesai">
                        <select
                            value={form.end_hour}
                            onChange={(e) =>
                                set("end_hour", Number(e.target.value))
                            }
                            className={fieldClass}
                        >
                            {Array.from(
                                { length: 24 - form.start_hour },
                                (_, i) => form.start_hour + 1 + i,
                            ).map((h) => (
                                <option key={h} value={h}>
                                    {hh(h)}.00
                                </option>
                            ))}
                        </select>
                    </Field>
                </div>
                <p className="-mt-1 text-[11px] text-text-muted">
                    Durasi {form.end_hour - form.start_hour} jam.
                </p>

                <Field label={form.lane === "operator" ? "Operator" : "Host"}>
                    <CrewSelect
                        crews={data.crews}
                        lane={form.lane}
                        value={form.crew_id}
                        onChange={(v) => set("crew_id", v)}
                    />
                </Field>

                {(form.lane === "external" || form.location) && (
                    <Field label="Tempat">
                        <input
                            list="host-live-locations"
                            value={form.location}
                            onChange={(e) => set("location", e.target.value)}
                            placeholder="Contoh: Amatera, Studio BHI"
                            maxLength={80}
                            className={fieldClass}
                        />
                        <datalist id="host-live-locations">
                            {LOCATION_HINTS.map((l) => (
                                <option key={l} value={l} />
                            ))}
                        </datalist>
                    </Field>
                )}

                <Field label="Catatan">
                    <input
                        value={form.note}
                        onChange={(e) => set("note", e.target.value)}
                        maxLength={160}
                        placeholder="Opsional"
                        className={fieldClass}
                    />
                </Field>

                {!isEdit && (
                    <div className="rounded-xl border border-border-subtle p-2.5">
                        <label className="flex items-center gap-2 text-xs font-semibold text-text-primary">
                            <input
                                type="checkbox"
                                checked={repeat}
                                onChange={(e) => setRepeat(e.target.checked)}
                            />
                            Ulangi di hari lain
                        </label>
                        {repeat && (
                            <div className="mt-2 space-y-2">
                                <Field label="Sampai tanggal">
                                    <input
                                        type="date"
                                        value={until}
                                        min={data.date}
                                        onChange={(e) =>
                                            setUntil(e.target.value)
                                        }
                                        className={fieldClass}
                                    />
                                </Field>
                                <div className="sticky left-0 z-10 border-r border-border-subtle bg-surface shadow-[2px_0_4px_-2px_rgba(0,0,0,0.08)]">
                                    <span className="mb-1 block text-[11px] font-semibold text-text-muted">
                                        Hanya di hari
                                    </span>
                                    <WeekdayPicker
                                        value={days}
                                        onChange={setDays}
                                    />
                                </div>
                                <p className="text-[11px] text-text-muted">
                                    Tanggal yang bentrok dengan jadwal orang
                                    yang sama akan dilewati.
                                </p>
                            </div>
                        )}
                    </div>
                )}

                {error && (
                    <p className="text-xs font-semibold text-rose-600">
                        {error}
                    </p>
                )}
                <PanelActions
                    saving={saving}
                    onClose={onClose}
                    submitLabel={isEdit ? "Simpan perubahan" : "Simpan jadwal"}
                    extra={
                        isEdit ? (
                            <button
                                type="button"
                                onClick={() => void remove()}
                                disabled={saving}
                                className="inline-flex h-9 items-center gap-1.5 rounded-lg px-2.5 text-xs font-semibold text-rose-600 hover:bg-rose-50"
                            >
                                <Trash2 className="h-3.5 w-3.5" />
                                Hapus
                            </button>
                        ) : null
                    }
                />
            </form>
            {confirmDialog}
        </SidePanel>
    );
}

function CopyPanel({
    data,
    onClose,
}: {
    data: HostLivePayload;
    onClose: () => void;
}) {
    const [start, setStart] = useState(addDays(data.date, 1));
    const [end, setEnd] = useState(addDays(data.date, 7));
    const [days, setDays] = useState<number[]>([0, 1, 2, 3, 4, 5, 6]);
    const [replace, setReplace] = useState(false);
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState<string | null>(null);

    const submit = (e: FormEvent) => {
        e.preventDefault();
        setSaving(true);
        setError(null);
        router.post(
            "/tasks/host-live/copy-day",
            {
                from: data.date,
                to_start: start,
                to_end: end,
                weekdays: days,
                replace,
            },
            {
                preserveScroll: true,
                preserveState: true,
                onSuccess: () => onClose(),
                onError: (errs) => setError(firstError(errs)),
                onFinish: () => setSaving(false),
            },
        );
    };

    return (
        <SidePanel
            title="Salin jadwal ke hari lain"
            description={`Sumber: ${longDate(data.date)}, ${data.day_slots.length} blok`}
            onClose={onClose}
            width="26rem"
        >
            <form onSubmit={submit} className="space-y-3">
                <div className="grid grid-cols-2 gap-2.5">
                    <Field label="Dari tanggal">
                        <input
                            type="date"
                            value={start}
                            onChange={(e) => setStart(e.target.value)}
                            className={fieldClass}
                            required
                        />
                    </Field>
                    <Field label="Sampai tanggal">
                        <input
                            type="date"
                            value={end}
                            min={start}
                            onChange={(e) => setEnd(e.target.value)}
                            className={fieldClass}
                            required
                        />
                    </Field>
                </div>
                <div>
                    <span className="mb-1 block text-[11px] font-semibold text-text-muted">
                        Hanya di hari
                    </span>
                    <WeekdayPicker value={days} onChange={setDays} />
                </div>
                <label className="flex items-start gap-2 rounded-xl border border-border-subtle p-2.5 text-xs text-text-primary">
                    <input
                        type="checkbox"
                        className="mt-0.5"
                        checked={replace}
                        onChange={(e) => setReplace(e.target.checked)}
                    />
                    <span>
                        <b>Ganti jadwal yang sudah ada.</b>
                        <span className="block text-text-muted">
                            Bila tidak dicentang, tanggal yang sudah punya
                            jadwal dilewati.
                        </span>
                    </span>
                </label>
                {error && (
                    <p className="text-xs font-semibold text-rose-600">
                        {error}
                    </p>
                )}
                <PanelActions
                    saving={saving}
                    onClose={onClose}
                    submitLabel="Salin jadwal"
                />
            </form>
        </SidePanel>
    );
}

function ShiftPanel({
    data,
    crew,
    date,
    onClose,
}: {
    data: HostLivePayload;
    crew: HostLiveCrew;
    date: string;
    onClose: () => void;
}) {
    const current = data.shifts[String(crew.id)]?.[date];
    const [code, setCode] = useState<string | null>(current?.code ?? null);
    const [note, setNote] = useState(current?.note ?? "");
    const [until, setUntil] = useState(date);
    const [days, setDays] = useState<number[]>([0, 1, 2, 3, 4, 5, 6]);
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const multi = until > date;

    const send = (value: string | null) => {
        setSaving(true);
        setError(null);
        router.put(
            "/tasks/host-live/shifts",
            {
                live_crew_id: crew.id,
                date_from: date,
                date_to: until,
                code: value,
                note: value ? note || null : null,
                weekdays: multi ? days : null,
            },
            {
                preserveScroll: true,
                preserveState: true,
                onSuccess: () => onClose(),
                onError: (errs) => setError(firstError(errs)),
                onFinish: () => setSaving(false),
            },
        );
    };

    return (
        <SidePanel
            title={`Shift ${crew.name}`}
            description={longDate(date)}
            onClose={onClose}
            width="26rem"
        >
            <form
                onSubmit={(e) => {
                    e.preventDefault();
                    if (code) send(code);
                }}
                className="space-y-3"
            >
                <div className="grid grid-cols-2 gap-1.5 sm:grid-cols-3">
                    {data.shift_codes.map((c) => (
                        <button
                            key={c.code}
                            type="button"
                            aria-pressed={code === c.code}
                            onClick={() => setCode(c.code)}
                            className={`rounded-lg px-2 py-1.5 text-left text-[11px] ${SHIFT_STYLE[c.code]} ${
                                code === c.code
                                    ? "ring-2 ring-navy"
                                    : "opacity-80 hover:opacity-100"
                            }`}
                        >
                            <b className="block text-xs">{c.label}</b>
                            {data.shift_times[c.code]
                                ? data.shift_times[c.code].replace(
                                      "-",
                                      " sampai ",
                                  )
                                : c.work
                                  ? "Masuk"
                                  : "Tidak masuk"}
                        </button>
                    ))}
                </div>
                <Field label="Catatan">
                    <input
                        value={note}
                        onChange={(e) => setNote(e.target.value)}
                        maxLength={120}
                        placeholder="Contoh: setengah hari, tukar shift"
                        className={fieldClass}
                    />
                </Field>
                <Field label="Berlaku sampai tanggal">
                    <input
                        type="date"
                        value={until}
                        min={date}
                        onChange={(e) => setUntil(e.target.value)}
                        className={fieldClass}
                    />
                </Field>
                {multi && (
                    <div>
                        <span className="mb-1 block text-[11px] font-semibold text-text-muted">
                            Hanya di hari
                        </span>
                        <WeekdayPicker value={days} onChange={setDays} />
                    </div>
                )}
                {error && (
                    <p className="text-xs font-semibold text-rose-600">
                        {error}
                    </p>
                )}
                <PanelActions
                    saving={saving || !code}
                    onClose={onClose}
                    submitLabel="Simpan shift"
                    extra={
                        current ? (
                            <button
                                type="button"
                                onClick={() => send(null)}
                                disabled={saving}
                                className="h-9 rounded-lg px-2.5 text-xs font-semibold text-rose-600 hover:bg-rose-50"
                            >
                                Kosongkan
                            </button>
                        ) : null
                    }
                />
            </form>
        </SidePanel>
    );
}

function CrewPanel({
    data,
    onClose,
}: {
    data: HostLivePayload;
    onClose: () => void;
}) {
    const [name, setName] = useState("");
    const [role, setRole] = useState<"host" | "operator">("host");
    const [freelance, setFreelance] = useState(false);
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState<string | null>(null);

    const add = (e: FormEvent) => {
        e.preventDefault();
        setSaving(true);
        setError(null);
        router.post(
            "/tasks/host-live/crews",
            { name, role, is_freelance: freelance },
            {
                preserveScroll: true,
                preserveState: true,
                onSuccess: () => setName(""),
                onError: (errs) => setError(firstError(errs)),
                onFinish: () => setSaving(false),
            },
        );
    };

    const toggle = (c: HostLiveCrew) => {
        router.put(
            `/tasks/host-live/crews/${c.id}`,
            {
                name: c.name,
                role: c.role,
                is_freelance: c.is_freelance,
                is_active: !c.is_active,
            },
            { preserveScroll: true, preserveState: true },
        );
    };

    return (
        <SidePanel
            title="Daftar crew live"
            description="Host dan operator yang bisa dipilih di jadwal"
            onClose={onClose}
            width="26rem"
        >
            <form
                onSubmit={add}
                className="space-y-2 rounded-xl border border-border-subtle p-2.5"
            >
                <Field label="Nama baru">
                    <input
                        value={name}
                        onChange={(e) => setName(e.target.value)}
                        required
                        maxLength={60}
                        placeholder="Contoh: Nabila (FL)"
                        className={fieldClass}
                    />
                </Field>
                <div className="flex flex-wrap items-center gap-2 text-xs">
                    <select
                        value={role}
                        onChange={(e) =>
                            setRole(e.target.value as "host" | "operator")
                        }
                        className="rounded-lg border border-border-subtle bg-surface px-2 py-1.5 text-[14px] sm:text-[13px]"
                    >
                        <option value="host">Host</option>
                        <option value="operator">Operator</option>
                    </select>
                    <label className="flex items-center gap-1.5 text-text-primary">
                        <input
                            type="checkbox"
                            checked={freelance}
                            onChange={(e) => setFreelance(e.target.checked)}
                        />
                        Freelance
                    </label>
                    <button
                        type="submit"
                        disabled={saving}
                        className="ml-auto inline-flex h-8 items-center gap-1 rounded-lg bg-navy px-3 font-semibold text-white disabled:opacity-60"
                    >
                        <Plus className="h-3.5 w-3.5" />
                        Tambah
                    </button>
                </div>
                {error && (
                    <p className="text-xs font-semibold text-rose-600">
                        {error}
                    </p>
                )}
            </form>

            <ul className="mt-3 divide-y divide-border-subtle rounded-xl border border-border-subtle">
                {data.crews.map((c) => (
                    <li
                        key={c.id}
                        className="flex items-center gap-2 px-3 py-2 text-xs"
                    >
                        <span
                            className={`font-semibold ${c.is_active ? "text-text-primary" : "text-text-muted line-through"}`}
                        >
                            {c.name}
                        </span>
                        <span className="text-text-muted">
                            {c.role === "host" ? "Host" : "Operator"}
                            {c.is_freelance ? ", freelance" : ""}
                        </span>
                        <button
                            type="button"
                            onClick={() => toggle(c)}
                            className="ml-auto rounded-lg px-2 py-1 font-semibold text-navy hover:bg-surface-muted"
                        >
                            {c.is_active ? "Nonaktifkan" : "Aktifkan"}
                        </button>
                    </li>
                ))}
            </ul>
            <p className="mt-2 text-[11px] text-text-muted">
                Crew nonaktif tidak muncul di pilihan jadwal baru, tetapi jadwal
                lamanya tetap tersimpan.
            </p>
        </SidePanel>
    );
}
