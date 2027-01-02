import {
    AudioLines,
    Eye,
    EyeOff,
    Layers,
    Trash2,
    Volume2,
    VolumeX,
} from "lucide-react";
import {
    memo,
    useEffect,
    useLayoutEffect,
    useRef,
    type PointerEvent as ReactPointerEvent,
    type RefObject,
} from "react";
import { Filmstrip, Waveform, type Visual } from "./media-visuals";
import type { Clip, ProjectData, SceneMeta, Track } from "./types";
import {
    clipSpeed,
    formatTime,
    projectDuration,
    transitionFrom,
    transitionLength,
    TRANSITION_LABEL,
} from "./types";

type Props = {
    data: ProjectData;
    time: number;
    timeRef: RefObject<number>;
    playing: boolean;
    pps: number;
    selectedId: string | null;
    readOnly: boolean;
    snapping: boolean;
    visuals: Record<string, Visual>;
    /** Adegan dari skrip Tim AI, tampil sebagai penanda di atas timeline. */
    scenes?: SceneMeta[];
    scrollRef: RefObject<HTMLDivElement | null>;
    onSelect: (id: string | null) => void;
    onSeek: (t: number) => void;
    onZoom: (pps: number) => void;
    onChange: (fn: (d: ProjectData) => ProjectData, commit: boolean) => void;
    onCheckpoint: () => void;
    /** Media diseret dari panel kiri ke lapisan. */
    onDropAsset: (assetId: string, at: number, trackId: string) => void;
};

const ROW = 56;
const RULER = 26;
const SCENES = 22;
export const HEAD = 156;
export const PPS_MIN = 4;
export const PPS_MAX = 240;
export const ASSET_MIME = "application/x-junso-media";
const SNAP_PX = 8;

const COLORS: Record<Clip["kind"], string> = {
    video: "bg-media-video",
    image: "bg-media-image",
    audio: "bg-media-audio",
    text: "bg-media-text",
    shape: "bg-violet-700",
};

/** Warna menurut peran lapisan, supaya Teks, Subtitle, Ajakan, dan Latar mudah dibedakan. */
const ROLES: { match: RegExp; clip: string; dot: string }[] = [
    { match: /subtitle|teks bawah/i, clip: "bg-sky-800", dot: "bg-sky-400" },
    { match: /ajakan|cta/i, clip: "bg-rose-800", dot: "bg-rose-400" },
    { match: /latar/i, clip: "bg-violet-800", dot: "bg-violet-400" },
    { match: /teks|judul/i, clip: "bg-media-text", dot: "bg-amber-400" },
    {
        match: /musik|suara|audio/i,
        clip: "bg-media-audio",
        dot: "bg-emerald-400",
    },
    { match: /video|gambar/i, clip: "bg-media-video", dot: "bg-blue-400" },
];

const roleOf = (track: Track) => ROLES.find((r) => r.match.test(track.name));

const clipColor = (clip: Clip, track: Track) => {
    const role = roleOf(track);
    // Video, foto, dan audio tetap memakai warna jenisnya supaya cuplikan gambar terbaca.
    return role && (clip.kind === "text" || clip.kind === "shape")
        ? role.clip
        : COLORS[clip.kind];
};

const fits = (clip: Clip, track: Track) =>
    clip.kind === "audio" ? track.kind === "audio" : track.kind === "visual";

const rulerLabel = (s: number) =>
    `${Math.floor(s / 60)}:${String(Math.floor(s % 60)).padStart(2, "0")}`;

type LaneProps = Pick<
    Props,
    | "data"
    | "timeRef"
    | "pps"
    | "selectedId"
    | "readOnly"
    | "snapping"
    | "visuals"
    | "scrollRef"
    | "onSelect"
    | "onChange"
    | "onCheckpoint"
    | "onDropAsset"
> & { top: number };

/** Semua lapisan dan klip. Tidak menerima waktu putar, jadi tidak digambar ulang di setiap frame. */
const Lanes = memo(function Lanes({
    data,
    timeRef,
    pps,
    selectedId,
    readOnly,
    snapping,
    visuals,
    scrollRef,
    top,
    onSelect,
    onChange,
    onCheckpoint,
    onDropAsset,
}: LaneProps) {
    const startDrag = (
        e: ReactPointerEvent,
        clip: Clip,
        mode: "move" | "left" | "right",
    ) => {
        if (e.button !== 0) return;
        e.stopPropagation();
        onSelect(clip.id);
        if (readOnly) return;
        const asset = data.assets.find((a) => a.id === clip.assetId);
        const sourceLimit =
            clip.kind === "video" || clip.kind === "audio"
                ? (asset?.duration ?? Infinity)
                : Infinity;
        const speed = clipSpeed(clip);
        const originX = e.clientX;
        const originY = e.clientY;
        const snaps = [
            0,
            timeRef.current,
            ...data.clips
                .filter((c) => c.id !== clip.id)
                .flatMap((c) => [
                    c.start,
                    c.start + c.duration,
                    // Tanda ketukan musik ikut jadi titik tempel, seperti fitur Beat di aplikasi edit.
                    ...(c.beats ?? []).map((b) => c.start + b),
                ]),
        ];
        const rowsTop =
            (scrollRef.current?.getBoundingClientRect().top ?? 0) + top;

        const snap = (value: number) => {
            if (!snapping) return null;
            for (const s of snaps)
                if (Math.abs(s - value) * pps < SNAP_PX) return s;
            return null;
        };

        // Titik batal dibuat saat klip benar-benar digeser, bukan saat hanya diklik.
        let moved = false;
        const move = (ev: PointerEvent) => {
            if (!moved) {
                if (
                    Math.abs(ev.clientX - originX) < 3 &&
                    Math.abs(ev.clientY - originY) < 3
                )
                    return;
                moved = true;
                onCheckpoint();
            }
            const d = (ev.clientX - originX) / pps;
            onChange((prev) => {
                const clips = prev.clips.map((c) => {
                    if (c.id !== clip.id) return c;
                    if (mode === "move") {
                        let start = Math.max(0, clip.start + d);
                        const sStart = snap(start);
                        const sEnd = snap(start + clip.duration);
                        if (sStart !== null) start = sStart;
                        else if (sEnd !== null) start = sEnd - clip.duration;
                        const row = Math.floor(
                            (ev.clientY -
                                rowsTop +
                                (scrollRef.current?.scrollTop ?? 0)) /
                                ROW,
                        );
                        const target = prev.tracks[row];
                        const trackId =
                            target && fits(clip, target)
                                ? target.id
                                : c.trackId;
                        return { ...c, start: Math.max(0, start), trackId };
                    }
                    if (mode === "left") {
                        let delta = Math.min(d, clip.duration - 0.1);
                        delta = Math.max(delta, -clip.start);
                        if (clip.kind === "video" || clip.kind === "audio")
                            delta = Math.max(delta, -clip.offset / speed);
                        const s = snap(clip.start + delta);
                        if (s !== null)
                            delta = Math.min(
                                Math.max(
                                    s - clip.start,
                                    clip.kind === "video" ||
                                        clip.kind === "audio"
                                        ? -clip.offset / speed
                                        : -clip.start,
                                ),
                                clip.duration - 0.1,
                            );
                        return {
                            ...c,
                            start: clip.start + delta,
                            offset:
                                clip.offset +
                                (clip.kind === "video" || clip.kind === "audio"
                                    ? delta * speed
                                    : 0),
                            duration: clip.duration - delta,
                        };
                    }
                    let dur = Math.max(0.1, clip.duration + d);
                    const s = snap(clip.start + dur);
                    if (s !== null && s - clip.start > 0.1)
                        dur = s - clip.start;
                    dur = Math.min(dur, (sourceLimit - clip.offset) / speed);
                    return { ...c, duration: dur };
                });
                return { ...prev, clips };
            }, false);
        };
        const up = () => {
            window.removeEventListener("pointermove", move);
            window.removeEventListener("pointerup", up);
        };
        window.addEventListener("pointermove", move);
        window.addEventListener("pointerup", up);
    };

    const toggleTrack = (id: string, key: "muted" | "hidden") =>
        onChange(
            (d) => ({
                ...d,
                tracks: d.tracks.map((t) =>
                    t.id === id ? { ...t, [key]: !t[key] } : t,
                ),
            }),
            true,
        );

    const removeTrack = (id: string) =>
        onChange(
            (d) => ({ ...d, tracks: d.tracks.filter((t) => t.id !== id) }),
            true,
        );

    const headBtn =
        "flex h-6 w-6 items-center justify-center rounded hover:bg-panel-3 hover:text-white";

    return data.tracks.map((t) => {
        const clips = data.clips.filter((c) => c.trackId === t.id);
        return (
            <div
                key={t.id}
                className="flex border-b border-line"
                style={{ height: ROW }}
            >
                <div
                    className="group sticky left-0 z-20 flex shrink-0 items-center gap-1.5 border-r border-line bg-panel pr-1.5 pl-2.5"
                    style={{ width: HEAD }}
                    onPointerDown={(e) => e.stopPropagation()}
                >
                    <span
                        aria-hidden
                        className={`absolute inset-y-2 left-0 w-[3px] rounded-r ${roleOf(t)?.dot ?? (t.kind === "audio" ? "bg-emerald-400" : "bg-blue-400")}`}
                    />
                    {t.kind === "audio" ? (
                        <AudioLines className="h-3.5 w-3.5 shrink-0 text-muted" />
                    ) : (
                        <Layers className="h-3.5 w-3.5 shrink-0 text-muted" />
                    )}
                    <span
                        className="min-w-0 flex-1 truncate font-medium"
                        title={t.name}
                    >
                        {t.name}
                    </span>
                    <span className="flex items-center text-muted">
                        {!clips.length && !readOnly ? (
                            <button
                                className={`${headBtn} [@media(hover:hover)]:opacity-0 [@media(hover:hover)]:group-hover:opacity-100 focus-visible:opacity-100`}
                                title="Hapus lapisan kosong"
                                aria-label={`Hapus lapisan ${t.name}`}
                                onClick={() => removeTrack(t.id)}
                            >
                                <Trash2 className="h-3.5 w-3.5" />
                            </button>
                        ) : null}
                        {t.kind === "visual" ? (
                            <button
                                className={`${headBtn} ${t.hidden ? "text-brand" : ""}`}
                                title={
                                    t.hidden
                                        ? "Tampilkan lapisan"
                                        : "Sembunyikan lapisan"
                                }
                                aria-label={`${t.hidden ? "Tampilkan" : "Sembunyikan"} lapisan ${t.name}`}
                                onClick={() => toggleTrack(t.id, "hidden")}
                            >
                                {t.hidden ? (
                                    <EyeOff className="h-3.5 w-3.5" />
                                ) : (
                                    <Eye className="h-3.5 w-3.5" />
                                )}
                            </button>
                        ) : null}
                        <button
                            className={`${headBtn} ${t.muted ? "text-brand" : ""}`}
                            title={
                                t.muted ? "Nyalakan suara" : "Bisukan lapisan"
                            }
                            aria-label={`${t.muted ? "Nyalakan suara" : "Bisukan"} lapisan ${t.name}`}
                            onClick={() => toggleTrack(t.id, "muted")}
                        >
                            {t.muted ? (
                                <VolumeX className="h-3.5 w-3.5" />
                            ) : (
                                <Volume2 className="h-3.5 w-3.5" />
                            )}
                        </button>
                    </span>
                </div>
                <div
                    data-lane={t.id}
                    className={`relative min-w-0 flex-1 bg-ink ${t.hidden || (t.kind === "audio" && t.muted) ? "opacity-40" : ""}`}
                    onDragOver={(e) => {
                        if (
                            !readOnly &&
                            e.dataTransfer.types.includes(ASSET_MIME)
                        )
                            e.preventDefault();
                    }}
                    onDrop={(e) => {
                        const id = e.dataTransfer.getData(ASSET_MIME);
                        if (!id) return;
                        e.preventDefault();
                        const rect = e.currentTarget.getBoundingClientRect();
                        onDropAsset(
                            id,
                            Math.max(0, (e.clientX - rect.left) / pps),
                            t.id,
                        );
                    }}
                >
                    {clips.map((c) => {
                        const asset = data.assets.find(
                            (a) => a.id === c.assetId,
                        );
                        const label =
                            c.kind === "text"
                                ? c.text || "Teks"
                                : c.kind === "shape"
                                  ? "Latar warna"
                                  : (asset?.name ?? "File hilang");
                        const width = Math.max(6, c.duration * pps);
                        const selected = selectedId === c.id;
                        const visual = c.assetId
                            ? visuals[c.assetId]
                            : undefined;
                        const speed = clipSpeed(c);
                        const span = c.duration * speed;
                        const edge = `absolute inset-y-0 z-10 w-2 cursor-ew-resize ${selected ? "bg-brand" : "hover:bg-white/50"}`;
                        return (
                            <div
                                key={c.id}
                                data-clip={c.id}
                                onPointerDown={(e) => startDrag(e, c, "move")}
                                className={`absolute inset-y-1 cursor-grab overflow-hidden rounded-[5px] active:cursor-grabbing ${clipColor(c, t)} ${selected ? "z-10 ring-2 ring-brand" : "ring-1 ring-black/50 hover:ring-white/40"}`}
                                style={{ left: c.start * pps, width }}
                                title={`${label} · ${c.duration.toFixed(1)} detik`}
                            >
                                {visual?.thumbs ? (
                                    <Filmstrip
                                        visual={visual}
                                        offset={
                                            c.kind === "video" ? c.offset : 0
                                        }
                                        span={span}
                                        width={width}
                                        height={ROW - 8}
                                    />
                                ) : null}
                                {visual?.wave ? (
                                    <Waveform
                                        wave={visual.wave}
                                        offset={c.offset}
                                        span={span}
                                        width={width}
                                    />
                                ) : null}
                                {width > 26 ? (
                                    <div
                                        className={`pointer-events-none relative flex h-[18px] items-center gap-1.5 px-2.5 text-[11px] leading-none ${visual?.thumbs ? "bg-black/60" : ""}`}
                                    >
                                        <span className="min-w-0 truncate font-medium">
                                            {label}
                                        </span>
                                        {width > 110 ? (
                                            <span className="ml-auto shrink-0 text-white/70 tabular-nums">
                                                {speed !== 1
                                                    ? `${speed}x · `
                                                    : ""}
                                                {c.duration.toFixed(1)}s
                                            </span>
                                        ) : null}
                                    </div>
                                ) : null}
                                {c.beats?.length ? (
                                    <span className="pointer-events-none absolute inset-x-0 bottom-0.5 h-2">
                                        {c.beats.map((b) => (
                                            <span
                                                key={b}
                                                className="absolute bottom-0 h-1.5 w-1.5 -translate-x-1/2 rounded-full bg-yellow-300 shadow-[0_0_0_1px_rgba(0,0,0,0.5)]"
                                                style={{ left: b * pps }}
                                            />
                                        ))}
                                    </span>
                                ) : null}
                                {c.keyframes?.length ? (
                                    <span className="pointer-events-none absolute inset-x-0 bottom-1 h-2.5">
                                        {c.keyframes.map((k) => (
                                            <span
                                                key={k.t}
                                                title={`Keyframe ${k.t.toFixed(2)} detik`}
                                                className="absolute bottom-0 h-2.5 w-2.5 -translate-x-1/2 rotate-45 rounded-[2px] border border-black/60 bg-white"
                                                style={{ left: k.t * pps }}
                                            />
                                        ))}
                                    </span>
                                ) : null}
                                {transitionFrom(data, c) ? (
                                    <span
                                        className="pointer-events-none absolute inset-y-0 left-0 bg-linear-to-r from-white/60 to-transparent"
                                        style={{
                                            width: Math.max(
                                                6,
                                                transitionLength(c) * pps,
                                            ),
                                        }}
                                        title={
                                            TRANSITION_LABEL[
                                                c.transition ?? "none"
                                            ]
                                        }
                                    />
                                ) : null}
                                {!readOnly && width > 20 ? (
                                    <>
                                        <span
                                            className={`${edge} left-0`}
                                            onPointerDown={(e) =>
                                                startDrag(e, c, "left")
                                            }
                                        />
                                        <span
                                            className={`${edge} right-0`}
                                            onPointerDown={(e) =>
                                                startDrag(e, c, "right")
                                            }
                                        />
                                    </>
                                ) : null}
                            </div>
                        );
                    })}
                </div>
            </div>
        );
    });
});

export default function Timeline({
    data,
    time,
    timeRef,
    playing,
    pps,
    selectedId,
    readOnly,
    snapping,
    visuals,
    scenes,
    scrollRef,
    onSelect,
    onSeek,
    onZoom,
    onChange,
    onCheckpoint,
    onDropAsset,
}: Props) {
    const duration = projectDuration(data);
    const width = Math.max((duration + 4) * pps, 1600);
    const top = RULER + (scenes?.length ? SCENES : 0);

    const timeFromEvent = (clientX: number) => {
        const el = scrollRef.current;
        if (!el) return 0;
        const rect = el.getBoundingClientRect();
        return Math.max(0, (clientX - rect.left - HEAD + el.scrollLeft) / pps);
    };

    const startSeek = (e: ReactPointerEvent) => {
        onSeek(timeFromEvent(e.clientX));
        const move = (ev: PointerEvent) => onSeek(timeFromEvent(ev.clientX));
        const up = () => {
            window.removeEventListener("pointermove", move);
            window.removeEventListener("pointerup", up);
        };
        window.addEventListener("pointermove", move);
        window.addEventListener("pointerup", up);
    };

    // Ctrl + roda mouse: perbesar timeline tepat di bawah penunjuk.
    const anchor = useRef<{ t: number; x: number } | null>(null);
    useEffect(() => {
        const el = scrollRef.current;
        if (!el) return;
        const wheel = (e: WheelEvent) => {
            if (!e.ctrlKey && !e.metaKey) return;
            e.preventDefault();
            const x = Math.max(
                0,
                e.clientX - el.getBoundingClientRect().left - HEAD,
            );
            const next = Math.min(
                PPS_MAX,
                Math.max(PPS_MIN, pps * Math.exp(-e.deltaY * 0.002)),
            );
            anchor.current = { t: (x + el.scrollLeft) / pps, x };
            onZoom(next);
        };
        el.addEventListener("wheel", wheel, { passive: false });
        return () => el.removeEventListener("wheel", wheel);
    }, [pps, onZoom, scrollRef]);
    useLayoutEffect(() => {
        const el = scrollRef.current;
        if (el && anchor.current)
            el.scrollLeft = anchor.current.t * pps - anchor.current.x;
        anchor.current = null;
    }, [pps, scrollRef]);

    // Saat diputar, timeline ikut bergeser supaya garis waktu selalu terlihat.
    useEffect(() => {
        const el = scrollRef.current;
        if (!playing || !el) return;
        const x = time * pps - el.scrollLeft;
        const view = el.clientWidth - HEAD;
        if (x < 0 || x > view - 24) el.scrollLeft = time * pps - 24;
    }, [time, playing, pps, scrollRef]);

    const step =
        [1, 2, 5, 10, 15, 30, 60, 120, 300].find((s) => s * pps >= 56) ?? 600;
    const ticks: number[] = [];
    for (let s = 0; s * pps <= width; s += step) ticks.push(s);

    return (
        <div
            ref={scrollRef}
            className="relative h-full min-h-0 overflow-auto bg-ink text-xs select-none"
            onPointerDown={(e) => {
                // Klik batang gulir tidak membatalkan pilihan klip.
                if (e.target !== e.currentTarget) onSelect(null);
            }}
        >
            <div className="relative" style={{ width: HEAD + width }}>
                <div
                    className="sticky top-0 z-30 flex bg-panel-2"
                    style={{ height: top }}
                    onPointerDown={(e) => e.stopPropagation()}
                >
                    <div
                        className="sticky left-0 z-20 flex shrink-0 flex-col border-r border-b border-line bg-panel-2 text-muted"
                        style={{ width: HEAD }}
                    >
                        <span
                            className="flex items-center px-2.5 font-medium text-white tabular-nums"
                            style={{ height: RULER }}
                        >
                            {formatTime(time)}
                        </span>
                        {scenes?.length ? (
                            <span className="flex flex-1 items-center px-2.5 text-[11px]">
                                Adegan skrip
                            </span>
                        ) : null}
                    </div>
                    <div className="relative min-w-0 flex-1 border-b border-line">
                        <div
                            data-ruler
                            className="relative cursor-pointer overflow-hidden"
                            style={{ height: RULER }}
                            onPointerDown={startSeek}
                        >
                            {ticks.map((s) => (
                                <span
                                    key={s}
                                    className="absolute bottom-0 h-full border-l border-line-2 pl-1.5 text-[11px] leading-[26px] text-muted tabular-nums"
                                    style={{ left: s * pps }}
                                >
                                    {rulerLabel(s)}
                                </span>
                            ))}
                            {ticks.map((s) => (
                                <span
                                    key={`m${s}`}
                                    className="absolute bottom-0 h-1.5 border-l border-line-2"
                                    style={{ left: (s + step / 2) * pps }}
                                />
                            ))}
                        </div>
                        {scenes?.map((s, i) => {
                            const active = time >= s.start && time < s.end;
                            return (
                                <button
                                    key={i}
                                    onClick={() => onSeek(s.start)}
                                    title={`Adegan ${i + 1}: ${s.teks_layar || s.naskah || s.visual}`}
                                    className={`absolute truncate rounded-sm px-1.5 text-left text-[11px] leading-[18px] ${active ? "bg-brand text-navy" : "bg-panel-3 text-muted hover:text-white"}`}
                                    style={{
                                        top: RULER + 1,
                                        height: 18,
                                        left: s.start * pps + 1,
                                        width: Math.max(
                                            4,
                                            (s.end - s.start) * pps - 2,
                                        ),
                                    }}
                                >
                                    {i + 1}. {s.teks_layar || s.visual}
                                </button>
                            );
                        })}
                        <span
                            className="pointer-events-none absolute top-0 -ml-[5px] h-3.5 w-[11px] bg-brand [clip-path:polygon(0_0,100%_0,100%_60%,50%_100%,0_60%)]"
                            style={{ left: time * pps }}
                        />
                    </div>
                </div>
                <Lanes
                    data={data}
                    timeRef={timeRef}
                    pps={pps}
                    selectedId={selectedId}
                    readOnly={readOnly}
                    snapping={snapping}
                    visuals={visuals}
                    scrollRef={scrollRef}
                    top={top}
                    onSelect={onSelect}
                    onChange={onChange}
                    onCheckpoint={onCheckpoint}
                    onDropAsset={onDropAsset}
                />
                <div
                    className="pointer-events-none absolute bottom-0 z-[15] w-px bg-brand"
                    style={{ left: HEAD + time * pps, top }}
                />
            </div>
        </div>
    );
}
