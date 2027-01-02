import { usePage } from "@inertiajs/react";
import L from "leaflet";
import "leaflet/dist/leaflet.css";
import {
    AlertTriangle,
    BellRing,
    CalendarCheck2,
    ChevronLeft,
    ChevronRight,
    Clock,
    FileText,
    LoaderCircle,
    LogIn,
    LogOut,
    MapPinOff,
    MapPinned,
    ShieldAlert,
    UserX,
} from "lucide-react";
import { useEffect, useRef, useState } from "react";
import type {
    StoryData,
    StoryEvent,
    TeamData,
} from "@/components/attendance/types";
import { SectionCard } from "@/components/ui";

const KIND_STYLE: Record<
    StoryEvent["kind"],
    {
        icon: React.ComponentType<{ className?: string }>;
        dot: string;
        text: string;
    }
> = {
    request: { icon: FileText, dot: "bg-sky-600", text: "text-sky-800" },
    late_start: { icon: Clock, dot: "bg-amber-500", text: "text-amber-800" },
    alert: { icon: BellRing, dot: "bg-rose-600", text: "text-rose-700" },
    in: { icon: LogIn, dot: "bg-emerald-600", text: "text-emerald-800" },
    exit: { icon: MapPinOff, dot: "bg-rose-500", text: "text-rose-700" },
    enter: { icon: MapPinned, dot: "bg-emerald-500", text: "text-emerald-700" },
    mock: { icon: ShieldAlert, dot: "bg-rose-700", text: "text-rose-800" },
    warning: { icon: AlertTriangle, dot: "bg-rose-600", text: "text-rose-700" },
    out: { icon: LogOut, dot: "bg-navy", text: "text-navy" },
    absent: { icon: UserX, dot: "bg-slate-500", text: "text-slate-700" },
    empty: {
        icon: CalendarCheck2,
        dot: "bg-slate-300",
        text: "text-text-muted",
    },
};

export function useStory(userId: number | null, date: string | null) {
    const [story, setStory] = useState<StoryData | null>(null);
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState("");
    useEffect(() => {
        if (!userId) return;
        let alive = true;
        setLoading(true);
        setError("");
        const q = date ? `?tanggal=${date}` : "";
        fetch(`/absensi/story/${userId}${q}`, {
            credentials: "same-origin",
            headers: { Accept: "application/json" },
        })
            .then(async (res) => {
                if (!res.ok) throw new Error();
                const data = (await res.json()) as StoryData;
                if (alive) setStory(data);
            })
            .catch(
                () => alive && setError("Story belum bisa dibuka. Coba lagi."),
            )
            .finally(() => alive && setLoading(false));
        return () => {
            alive = false;
        };
    }, [userId, date]);
    return { story, loading, error };
}

/** Peta jejak perjalanan satu hari: lingkaran radius kantor dan garis titik karyawan. */
function PathMap({ story }: { story: StoryData }) {
    const box = useRef<HTMLDivElement>(null);
    useEffect(() => {
        if (!box.current || (!story.office && story.path.length === 0)) return;
        const m = L.map(box.current, {
            scrollWheelZoom: false,
            attributionControl: true,
        });
        L.tileLayer("https://tile.openstreetmap.org/{z}/{x}/{y}.png", {
            maxZoom: 19,
            attribution: "&copy; OpenStreetMap",
        }).addTo(m);
        let bounds: L.LatLngBounds | null = null;
        if (story.office) {
            const c = L.latLng(story.office.lat, story.office.lng);
            L.circle(c, {
                radius: story.office.radius,
                color: "#e11d48",
                weight: 2,
                fillColor: "#e11d48",
                fillOpacity: 0.1,
            }).addTo(m);
            L.circleMarker(c, {
                radius: 6,
                color: "#fff",
                weight: 2,
                fillColor: "#e11d48",
                fillOpacity: 1,
            })
                .bindTooltip(story.office.name)
                .addTo(m);
            bounds = c.toBounds(story.office.radius * 2.4);
        }
        if (story.path.length > 0) {
            const pts = story.path.map((p) => L.latLng(p.lat, p.lng));
            L.polyline(pts, {
                color: "#2563eb",
                weight: 3,
                opacity: 0.85,
            }).addTo(m);
            const last = pts[pts.length - 1];
            L.circleMarker(last, {
                radius: 7,
                color: "#fff",
                weight: 3,
                fillColor: "#2563eb",
                fillOpacity: 1,
            })
                .bindTooltip(
                    `Titik terakhir ${story.path[story.path.length - 1].at} WIB`,
                )
                .addTo(m);
            const pb = L.latLngBounds(pts);
            bounds = bounds ? bounds.extend(pb) : pb.pad(0.3);
        }
        if (bounds) m.fitBounds(bounds, { padding: [20, 20], maxZoom: 18 });
        const ro = new ResizeObserver(() => m.invalidateSize());
        ro.observe(box.current);
        return () => {
            ro.disconnect();
            m.remove();
        };
    }, [story]);
    if (!story.office && story.path.length === 0) return null;
    return (
        <div
            ref={box}
            className="relative z-0 h-[220px] w-full overflow-hidden rounded-lg border border-border-subtle bg-surface-muted sm:h-[260px]"
            role="img"
            aria-label={`Peta jejak ${story.name} pada ${story.date_label}`}
        />
    );
}

export function StoryTimeline({
    story,
    onPhoto,
    showMap = true,
}: {
    story: StoryData;
    onPhoto?: (src: string) => void;
    showMap?: boolean;
}) {
    return (
        <div className="grid gap-4 lg:grid-cols-[minmax(0,1fr)_minmax(0,1fr)]">
            <ol className="relative space-y-0">
                {story.events.map((e, i) => {
                    const st = KIND_STYLE[e.kind] ?? KIND_STYLE.in;
                    const Icon = st.icon;
                    const last = i === story.events.length - 1;
                    return (
                        <li
                            key={`${e.kind}-${i}`}
                            className="relative flex gap-3 pb-4"
                        >
                            {!last && (
                                <span
                                    aria-hidden
                                    className="absolute top-8 bottom-0 left-[15px] w-px bg-border-subtle"
                                />
                            )}
                            <span
                                className={`relative z-[1] flex h-8 w-8 shrink-0 items-center justify-center rounded-full text-white ring-4 ring-surface ${st.dot}`}
                            >
                                <Icon className="h-4 w-4" />
                            </span>
                            <div className="min-w-0 flex-1 pt-0.5">
                                <div className="flex flex-wrap items-baseline gap-x-2">
                                    <p
                                        className={`text-[13.5px] font-semibold ${st.text}`}
                                    >
                                        {e.title}
                                    </p>
                                    {e.at && (
                                        <span className="text-[12px] text-text-muted tabular-nums">
                                            {e.at} WIB
                                        </span>
                                    )}
                                    {e.heavy && (
                                        <span className="rounded-full bg-rose-600 px-2 py-0.5 text-[10.5px] font-bold text-white">
                                            Telat berat
                                        </span>
                                    )}
                                </div>
                                {e.detail && (
                                    <p className="mt-0.5 text-[12.5px] leading-relaxed text-text-secondary">
                                        {e.detail}
                                    </p>
                                )}
                                {e.photo && (
                                    <button
                                        type="button"
                                        onClick={() => onPhoto?.(e.photo!)}
                                        className="mt-2 overflow-hidden rounded-lg ring-1 ring-border-subtle"
                                        aria-label={`Perbesar foto ${e.title}`}
                                    >
                                        <img
                                            src={e.photo}
                                            alt={`Foto ${e.title}`}
                                            className="h-24 w-24 object-cover sm:h-28 sm:w-28"
                                            loading="lazy"
                                        />
                                    </button>
                                )}
                                {e.attachment_url && (
                                    <a
                                        href={e.attachment_url}
                                        target="_blank"
                                        rel="noreferrer"
                                        className="mt-1 inline-block text-[12.5px] font-medium text-navy underline"
                                    >
                                        Lihat surat atau lampiran
                                    </a>
                                )}
                            </div>
                        </li>
                    );
                })}
            </ol>
            {showMap && <PathMap story={story} />}
        </div>
    );
}

function initials(name: string): string {
    return name
        .split(/\s+/)
        .filter(Boolean)
        .slice(0, 2)
        .map((w) => w[0]?.toUpperCase() ?? "")
        .join("");
}

/** Warna cincin story: hijau tepat waktu, merah telat atau belum absen lewat jam peringatan, biru izin, abu belum ada. */
function ringClass(row: TeamData["board"][number]): string {
    if (row.status === "late") return "ring-rose-500";
    if (row.status === "on_time" || row.status === "field")
        return "ring-emerald-500";
    if (row.status === "absent") return "ring-slate-400";
    if (row.status) return "ring-sky-500";
    return "ring-slate-200";
}

/** Story absensi untuk Owner: geser antar karyawan seperti story, lalu baca linimasa dan peta jejaknya. */
export function StoryPanel({
    team,
    onPhoto,
    focusUser,
}: {
    team: TeamData;
    onPhoto: (src: string) => void;
    focusUser?: number | null;
}) {
    const people = team.board;
    const startIndex = Math.max(
        0,
        people.findIndex((p) => p.user_id === focusUser),
    );
    const [index, setIndex] = useState(startIndex);
    useEffect(() => {
        if (focusUser) {
            const i = people.findIndex((p) => p.user_id === focusUser);
            if (i >= 0) setIndex(i);
        }
    }, [focusUser, people]);
    useEffect(() => {
        if (people.length > 0 && index >= people.length) {
            setIndex(0);
        }
    }, [people.length, index]);
    const safeIndex = people.length > 0 ? Math.min(index, people.length - 1) : 0;
    const current = people[safeIndex] ?? null;
    const { story, loading, error } = useStory(
        current?.user_id ?? null,
        team.date,
    );
    const touch = useRef<number | null>(null);

    if (people.length === 0) return null;
    const go = (d: number) =>
        setIndex((i) => (i + d + people.length) % people.length);

    return (
        <SectionCard
            title="Story absensi"
            subtitle={`Linimasa ${team.date_label}: peringatan telat, absen masuk, keluar dan kembali ke zona, sampai absen pulang. Geser atau ketuk nama.`}
        >
            <div
                className="-mx-4 mb-4 flex gap-3 overflow-x-auto px-4 pt-1.5 pb-1 sm:mx-0 sm:px-1"
                role="tablist"
                aria-label="Pilih karyawan"
            >
                {people.map((p, i) => (
                    <button
                        key={p.user_id}
                        type="button"
                        role="tab"
                        aria-selected={i === index}
                        onClick={() => setIndex(i)}
                        className="flex w-16 shrink-0 flex-col items-center gap-1"
                    >
                        <span
                            className={`flex h-12 w-12 items-center justify-center rounded-full bg-surface-muted text-[13px] font-bold text-text-primary ring-[3px] ring-offset-2 ring-offset-surface ${ringClass(p)} ${i === index ? "scale-105" : "opacity-80"} transition`}
                        >
                            {initials(p.name)}
                        </span>
                        <span
                            className={`w-full truncate text-center text-[11.5px] ${i === index ? "font-semibold text-text-primary" : "text-text-muted"}`}
                        >
                            {p.name.split(" ")[0]}
                        </span>
                    </button>
                ))}
            </div>

            <div
                className="rounded-[12px] border border-border-subtle bg-surface p-3.5 sm:p-4"
                onTouchStart={(e) =>
                    (touch.current = e.touches[0]?.clientX ?? null)
                }
                onTouchEnd={(e) => {
                    const start = touch.current;
                    const end = e.changedTouches[0]?.clientX;
                    touch.current = null;
                    if (start === null || end === undefined) return;
                    if (Math.abs(end - start) > 60) go(end < start ? 1 : -1);
                }}
            >
                <div className="mb-3 flex items-center justify-between gap-2">
                    <button
                        type="button"
                        onClick={() => go(-1)}
                        className="inline-flex h-9 w-9 items-center justify-center rounded-full border border-border-subtle text-text-secondary hover:bg-surface-muted"
                        aria-label="Karyawan sebelumnya"
                    >
                        <ChevronLeft className="h-4 w-4" />
                    </button>
                    <div className="min-w-0 text-center">
                        <p className="truncate text-[15px] font-semibold text-text-primary">
                            {current?.name}
                        </p>
                        <p className="text-[12px] text-text-muted">
                            {story?.status_label ??
                                (current?.status ? "" : "Belum absen")}{" "}
                            · {safeIndex + 1} dari {people.length}
                        </p>
                    </div>
                    <button
                        type="button"
                        onClick={() => go(1)}
                        className="inline-flex h-9 w-9 items-center justify-center rounded-full border border-border-subtle text-text-secondary hover:bg-surface-muted"
                        aria-label="Karyawan berikutnya"
                    >
                        <ChevronRight className="h-4 w-4" />
                    </button>
                </div>
                {loading && !story && (
                    <p className="flex items-center gap-2 py-6 text-[13px] text-text-muted">
                        <LoaderCircle className="h-4 w-4 animate-spin" />{" "}
                        Membuka story...
                    </p>
                )}
                {error && (
                    <p className="py-4 text-[13px] text-danger">{error}</p>
                )}
                {story && story.user_id === current?.user_id && (
                    <StoryTimeline story={story} onPhoto={onPhoto} />
                )}
            </div>
        </SectionCard>
    );
}

function formatStoryTime(at: string | null): string {
    if (!at) return "";
    return at.replace(":", ".").slice(0, 5);
}

/** Story milik karyawan sendiri untuk hari ini, di Absen Saya (linimasa ringkas + langkah berikutnya). */
export function MyStoryCard({
    today = null,
    scheduleEnd = "17:00",
    scheduleStart = "09:00",
    leave = null,
    workday = true,
    onPhoto,
    className = "",
}: {
    today?: { check_in: string | null; check_out: string | null } | null;
    scheduleStart?: string;
    scheduleEnd?: string;
    leave?: string | null;
    workday?: boolean;
    onPhoto?: (src: string) => void;
    className?: string;
}) {
    const page = usePage<{ auth: { user: { id: number } | null } }>();
    const id = page.props.auth.user?.id ?? null;
    const { story, loading } = useStory(id, null);

    const rawEvents = (story?.events ?? []).filter((e) => e.kind !== "empty");

    const nextStep: { time: string; title: string; detail: string } | null = (() => {
        if (leave) return null;
        if (today?.check_out) return null;
        if (today?.check_in) {
            return {
                time: formatStoryTime(scheduleEnd),
                title: "Absen pulang",
                detail: "Belum tercatat hari ini",
            };
        }
        if (!workday) return null;
        const alreadyLate = rawEvents.some(
            (e) => e.kind === "late_start" || e.kind === "alert",
        );
        return {
            time: alreadyLate ? "—" : formatStoryTime(scheduleStart),
            title: "Absen masuk",
            detail: "Langkah berikutnya",
        };
    })();

    return (
        <SectionCard
            title="Story absensi saya hari ini"
            subtitle="Juga dilihat Owner"
            className={`flex h-full flex-col ${className}`}
        >
            <div className="flex flex-1 flex-col justify-between">
                {loading && !story ? (
                    <p className="flex items-center gap-2 py-4 text-[13px] text-text-muted">
                        <LoaderCircle className="h-4 w-4 animate-spin" />
                        Memuat catatan hari ini...
                    </p>
                ) : rawEvents.length === 0 && !nextStep ? (
                    <p className="py-2 text-[14px] text-text-muted">
                        Belum ada catatan hari ini.
                    </p>
                ) : (
                    <ol className="space-y-0">
                        {rawEvents.map((e, i) => {
                            const st = KIND_STYLE[e.kind] ?? KIND_STYLE.in;
                            const hasNext = i < rawEvents.length - 1 || nextStep !== null;
                            const isAttendancePhoto =
                                (e.kind === "in" || e.kind === "out") && !!e.photo;
                            return (
                                <li
                                    key={`${e.kind}-${i}`}
                                    className="relative grid grid-cols-[3rem_1rem_minmax(0,1fr)] gap-x-3 pb-4 last:pb-0"
                                >
                                    <span className="pt-0.5 text-right text-[13px] text-text-muted tabular-nums">
                                        {formatStoryTime(e.at) || "—"}
                                    </span>

                                    <div className="relative flex flex-col items-center">
                                        <span
                                            aria-hidden
                                            className={`mt-1.5 h-2.5 w-2.5 shrink-0 rounded-full ${st.dot}`}
                                        />
                                        {hasNext && (
                                            <span
                                                aria-hidden
                                                className="mt-1 w-px flex-1 bg-border-subtle"
                                            />
                                        )}
                                    </div>

                                    <div className="min-w-0 pb-1">
                                        <p className="text-[14px] font-medium text-text-primary">
                                            {e.title.replace(/(\d{2}):(\d{2})/g, "$1.$2").replace(/\s+WIB\b/g, "")}
                                        </p>
                                        {e.detail && (
                                            <p className="mt-0.5 text-[13px] leading-relaxed text-text-secondary">
                                                {e.detail.replace(/(\d{2}):(\d{2})/g, "$1.$2").replace(/\s+WIB\b/g, "")}
                                            </p>
                                        )}
                                        {isAttendancePhoto && e.photo && (
                                            <button
                                                type="button"
                                                onClick={() => onPhoto?.(e.photo!)}
                                                className="mt-2 overflow-hidden rounded-lg border border-border-subtle"
                                                aria-label={`Perbesar foto ${e.title}`}
                                            >
                                                <img
                                                    src={e.photo}
                                                    alt={`Foto ${e.title}`}
                                                    className="h-16 w-16 object-cover"
                                                    loading="lazy"
                                                />
                                            </button>
                                        )}
                                        {e.attachment_url && (
                                            <a
                                                href={e.attachment_url}
                                                target="_blank"
                                                rel="noreferrer"
                                                className="mt-1 inline-block text-[13px] font-medium text-navy hover:underline"
                                            >
                                                Lihat lampiran
                                            </a>
                                        )}
                                    </div>
                                </li>
                            );
                        })}

                        {nextStep && (
                            <li className="relative grid grid-cols-[3rem_1rem_minmax(0,1fr)] gap-x-3 text-text-muted">
                                <span className="pt-0.5 text-right text-[13px] tabular-nums">
                                    {nextStep.time}
                                </span>
                                <div className="flex flex-col items-center">
                                    <span
                                        aria-hidden
                                        className="mt-1.5 h-2.5 w-2.5 shrink-0 rounded-full border border-dashed border-text-muted bg-surface"
                                    />
                                </div>
                                <div className="min-w-0">
                                    <p className="text-[14px] font-medium text-text-muted">
                                        {nextStep.title}
                                    </p>
                                    <p className="mt-0.5 text-[13px] text-text-muted">
                                        {nextStep.detail}
                                    </p>
                                </div>
                            </li>
                        )}
                    </ol>
                )}
            </div>
        </SectionCard>
    );
}
