import {
    CalendarDays,
    ChevronLeft,
    ChevronRight,
    LoaderCircle,
    X,
} from "lucide-react";
import { useEffect, useRef, useState } from "react";
import { useModalBehavior } from "@/hooks/use-modal-behavior";
import { StoryTimeline, useStory } from "@/components/attendance/story-panel";
import type { RecapData, RecapDay } from "@/components/attendance/types";

const STATE_TONE: Record<string, string> = {
    on_time: "bg-emerald-50 text-emerald-700 ring-emerald-200",
    late: "bg-amber-50 text-amber-800 ring-amber-200",
    absent: "bg-rose-50 text-rose-700 ring-rose-200",
    field: "bg-sky-50 text-sky-700 ring-sky-200",
    excused: "bg-sky-50 text-sky-700 ring-sky-200",
    sick: "bg-sky-50 text-sky-700 ring-sky-200",
    leave: "bg-sky-50 text-sky-700 ring-sky-200",
    request: "bg-sky-50 text-sky-700 ring-sky-200",
    pending: "bg-amber-50 text-amber-800 ring-amber-200",
    none: "bg-rose-50 text-rose-700 ring-rose-200",
    off: "bg-surface-muted text-text-muted ring-border-subtle",
};

const duration = (minutes: number | null) =>
    minutes === null
        ? "-"
        : `${Math.floor(minutes / 60)} j ${String(minutes % 60).padStart(2, "0")} m`;

function useRecap(userId: number, month: string | null) {
    const [recap, setRecap] = useState<RecapData | null>(null);
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState("");
    useEffect(() => {
        let alive = true;
        setLoading(true);
        setError("");
        fetch(`/absensi/rekap/${userId}${month ? `?bulan=${month}` : ""}`, {
            credentials: "same-origin",
            headers: { Accept: "application/json" },
        })
            .then(async (res) => {
                if (!res.ok) throw new Error();
                const data = (await res.json()) as RecapData;
                if (alive) setRecap(data);
            })
            .catch(
                () => alive && setError("Rekap belum bisa dibuka. Coba lagi."),
            )
            .finally(() => alive && setLoading(false));
        return () => {
            alive = false;
        };
    }, [userId, month]);
    return { recap, loading, error };
}

/** Foto absen kecil di baris rekap; diklik untuk diperbesar tanpa membuka story hari itu. */
function Thumb({
    src,
    label,
    late,
    onPhoto,
}: {
    src: string | null;
    label: string;
    late?: boolean;
    onPhoto: (src: string, label: string) => void;
}) {
    if (!src) return null;
    return (
        <button
            type="button"
            onClick={(e) => {
                e.stopPropagation();
                onPhoto(src, label);
            }}
            className={`relative shrink-0 overflow-hidden rounded-md ring-2 ${late ? "ring-amber-400" : "ring-border-subtle"}`}
            aria-label={`Perbesar ${label}`}
        >
            <img
                src={src}
                alt={label}
                className="h-11 w-11 object-cover sm:h-12 sm:w-12"
                loading="lazy"
            />
        </button>
    );
}

function DayRow({
    day,
    active,
    onPick,
    onPhoto,
}: {
    day: RecapDay;
    active: boolean;
    onPick: () => void;
    onPhoto: (src: string, label: string) => void;
}) {
    const late = day.state === "late";
    return (
        <tr
            className={`cursor-pointer border-t border-border-subtle text-[12.5px] hover:bg-surface-muted/60 ${active ? "bg-indigo-50/70" : ""}`}
            onClick={onPick}
        >
            <td className="py-2 pr-2 pl-3">
                <p className="font-semibold text-text-primary">{day.day}</p>
                <p className="text-[11.5px] text-text-muted">
                    {day.date_label}
                </p>
            </td>
            <td className="px-2 py-2 font-semibold text-text-primary tabular-nums">
                <div className="flex items-center gap-2">
                    <Thumb
                        src={day.photo_in}
                        late={late}
                        label={`Foto datang ${day.day}, ${day.date_label}, ${day.check_in ?? ""} WIB${late ? `, telat ${day.late_minutes} menit` : ""}`}
                        onPhoto={onPhoto}
                    />
                    <span>{day.check_in ?? "-"}</span>
                </div>
            </td>
            <td className="px-2 py-2 font-semibold text-text-primary tabular-nums">
                <div className="flex items-center gap-2">
                    <Thumb
                        src={day.photo_out}
                        late={day.out_flag === true}
                        label={`Foto pulang ${day.day}, ${day.date_label}, ${day.check_out ?? ""} WIB${day.out_flag ? ", foto perlu dicek" : ""}`}
                        onPhoto={onPhoto}
                    />
                    <span>
                        {day.check_out ??
                            (day.check_in && day.state !== "pending"
                                ? "Belum"
                                : "-")}
                    </span>
                </div>
            </td>
            <td className="hidden px-2 py-2 text-text-muted tabular-nums sm:table-cell">
                {duration(day.work_minutes)}
            </td>
            <td className="py-2 pr-3 pl-2">
                <span
                    className={`inline-flex rounded-full px-2 py-0.5 text-[11px] font-semibold ring-1 ${STATE_TONE[day.state] ?? STATE_TONE.off}`}
                >
                    {day.label}
                    {day.late_minutes > 0 ? ` ${day.late_minutes} menit` : ""}
                </span>
                {day.review && (
                    <span className="ml-1 text-[11px] text-amber-700">
                        menunggu dicek
                    </span>
                )}
            </td>
        </tr>
    );
}

/**
 * Story absensi satu karyawan dari halaman Akun Tim: linimasa hari terpilih dan rekap absen datang
 * dan pulang setiap hari dalam satu bulan, lengkap dengan hari dan tanggal.
 */
export function UserStoryDialog({
    userId,
    name,
    onClose,
}: {
    userId: number;
    name: string;
    onClose: () => void;
}) {
    const [month, setMonth] = useState<string | null>(null);
    const [date, setDate] = useState<string | null>(null);
    const { recap, loading, error } = useRecap(userId, month);
    const story = useStory(userId, date);
    const s = recap?.summary;
    const panel = useRef<HTMLDivElement>(null);
    const [photo, setPhoto] = useState<{ src: string; label: string } | null>(
        null,
    );
    const showPhoto = (src: string, label: string) => setPhoto({ src, label });

    useModalBehavior(true, onClose);
    useModalBehavior(photo !== null, () => setPhoto(null), {
        lockScroll: false,
    });

    return (
        <div
            role="dialog"
            aria-modal="true"
            aria-label={`Story absensi ${name}`}
            className="fixed inset-0 z-50 flex items-end justify-center bg-slate-950/50 sm:items-center sm:p-4"
            onClick={onClose}
        >
            <div
                ref={panel}
                className="max-h-[92dvh] w-full max-w-4xl overflow-y-auto rounded-t-[14px] border border-border-subtle bg-surface p-4 shadow-lg sm:rounded-[12px] sm:p-5"
                onClick={(e) => e.stopPropagation()}
            >
                <div className="flex items-start justify-between gap-3">
                    <div>
                        <h3 className="text-[16px] font-semibold text-text-primary">
                            Story absensi {name}
                        </h3>
                        <p className="text-[12.5px] text-text-muted">
                            Linimasa per hari dan rekap absen datang dan pulang
                            setiap hari.
                        </p>
                    </div>
                    <button
                        type="button"
                        onClick={onClose}
                        className="rounded-lg p-1.5 text-text-muted hover:bg-surface-muted"
                        aria-label="Tutup"
                    >
                        <X className="h-5 w-5" />
                    </button>
                </div>

                <section className="mt-4 rounded-[10px] border border-border-subtle p-3.5">
                    <p className="flex items-center gap-1.5 text-[13px] font-semibold text-text-primary">
                        <CalendarDays className="h-4 w-4 text-navy" />
                        {story.story
                            ? `${story.story.date_label}${story.story.status_label ? ` · ${story.story.status_label}` : ""}`
                            : "Story hari ini"}
                    </p>
                    <div className="mt-3">
                        {story.loading && !story.story ? (
                            <LoaderCircle className="h-5 w-5 animate-spin text-text-muted" />
                        ) : story.error ? (
                            <p className="text-[12.5px] text-rose-700">
                                {story.error}
                            </p>
                        ) : story.story ? (
                            <StoryTimeline
                                story={story.story}
                                onPhoto={(src) => showPhoto(src, "Foto absen")}
                            />
                        ) : null}
                    </div>
                </section>

                <section className="mt-4">
                    <div className="flex flex-wrap items-center justify-between gap-2">
                        <h4 className="text-[14px] font-semibold text-text-primary">
                            Rekap {recap?.month_label ?? "bulan ini"}
                        </h4>
                        <div className="flex items-center gap-1.5">
                            <button
                                type="button"
                                disabled={!recap}
                                onClick={() => recap && setMonth(recap.prev)}
                                className="inline-flex items-center gap-1 rounded-lg border border-border-subtle px-2.5 py-1 text-[12px] font-semibold text-navy disabled:opacity-40"
                            >
                                <ChevronLeft className="h-3.5 w-3.5" />
                                Bulan lalu
                            </button>
                            <button
                                type="button"
                                disabled={!recap?.next}
                                onClick={() =>
                                    recap?.next && setMonth(recap.next)
                                }
                                className="inline-flex items-center gap-1 rounded-lg border border-border-subtle px-2.5 py-1 text-[12px] font-semibold text-navy disabled:opacity-40"
                            >
                                Bulan berikutnya
                                <ChevronRight className="h-3.5 w-3.5" />
                            </button>
                        </div>
                    </div>
                    {s && (
                        <div className="mt-2.5 grid grid-cols-2 gap-2 sm:grid-cols-5">
                            {[
                                ["Hadir", `${s.present} hari`],
                                [
                                    "Telat",
                                    `${s.late} kali, ${s.late_minutes} menit`,
                                ],
                                ["Izin, sakit, cuti", `${s.leave} hari`],
                                ["Alpha", `${s.absent} hari`],
                                ["Total jam kerja", duration(s.work_minutes)],
                            ].map(([k, v]) => (
                                <div
                                    key={k}
                                    className="rounded-lg bg-surface-muted px-3 py-2"
                                >
                                    <p className="text-[11px] text-text-muted">
                                        {k}
                                    </p>
                                    <p className="text-[13px] font-semibold text-text-primary tabular-nums">
                                        {v}
                                    </p>
                                </div>
                            ))}
                        </div>
                    )}
                    {s && s.no_checkout > 0 && (
                        <p className="mt-2 text-[12px] text-amber-800">
                            {s.no_checkout} hari belum absen pulang.
                        </p>
                    )}
                    <div className="mt-3 overflow-x-auto rounded-[10px] border border-border-subtle">
                        {loading && !recap ? (
                            <div className="p-4">
                                <LoaderCircle className="h-5 w-5 animate-spin text-text-muted" />
                            </div>
                        ) : error ? (
                            <p className="p-4 text-[12.5px] text-rose-700">
                                {error}
                            </p>
                        ) : (
                            <table className="w-full min-w-[440px] text-left">
                                <thead className="bg-surface-muted text-[11.5px] text-text-muted">
                                    <tr>
                                        <th className="py-2 pr-2 pl-3 font-semibold">
                                            Hari dan tanggal
                                        </th>
                                        <th className="px-2 py-2 font-semibold">
                                            Datang
                                        </th>
                                        <th className="px-2 py-2 font-semibold">
                                            Pulang
                                        </th>
                                        <th className="hidden px-2 py-2 font-semibold sm:table-cell">
                                            Lama kerja
                                        </th>
                                        <th className="py-2 pr-3 pl-2 font-semibold">
                                            Status
                                        </th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {recap?.days.map((d) => (
                                        <DayRow
                                            key={d.date}
                                            day={d}
                                            active={
                                                (story.story?.date ?? null) ===
                                                d.date
                                            }
                                            onPhoto={showPhoto}
                                            onPick={() => {
                                                setDate(d.date);
                                                panel.current?.scrollTo({
                                                    top: 0,
                                                    behavior: "smooth",
                                                });
                                            }}
                                        />
                                    ))}
                                </tbody>
                            </table>
                        )}
                    </div>
                    <p className="mt-2 text-[11.5px] text-text-muted">
                        Klik satu hari untuk melihat story lengkapnya di atas.
                        Klik foto untuk memperbesar. Bingkai kuning menandai
                        foto datang yang telat.
                    </p>
                </section>
            </div>
            {photo && (
                <div
                    className="fixed inset-0 z-[60] flex flex-col items-center justify-center gap-3 bg-slate-950/85 p-4"
                    onClick={(e) => {
                        e.stopPropagation();
                        setPhoto(null);
                    }}
                    role="dialog"
                    aria-modal="true"
                    aria-label={photo.label}
                >
                    <img
                        src={photo.src}
                        alt={photo.label}
                        className="max-h-[80dvh] max-w-full rounded-lg object-contain shadow-lg"
                    />
                    <p className="max-w-md text-center text-[13px] font-semibold text-white">
                        {photo.label}
                    </p>
                    <button
                        type="button"
                        className="rounded-lg bg-white/15 px-3 py-1.5 text-[12.5px] font-semibold text-white"
                    >
                        Tutup
                    </button>
                </div>
            )}
        </div>
    );
}
