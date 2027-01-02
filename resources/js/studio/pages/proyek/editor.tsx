import { Head, Link, router, usePage } from "@inertiajs/react";
import {
    ArrowLeft,
    AudioLines,
    Boxes,
    CircleAlert,
    CircleCheck,
    ClipboardCheck,
    Copy,
    Download,
    FileText,
    History,
    Images,
    Info,
    Keyboard,
    Layers,
    Palette,
    LoaderCircle,
    Magnet,
    Maximize2,
    Minimize2,
    Minus,
    MoveHorizontal,
    PanelBottom,
    PanelLeft,
    PanelRight,
    Pause,
    Play,
    Plus,
    Redo2,
    RotateCw,
    Scissors,
    Search,
    SkipBack,
    SkipForward,
    SlidersHorizontal,
    Smartphone,
    Square,
    StepBack,
    StepForward,
    Trash2,
    Type,
    Undo2,
    UserRound,
    X,
} from "lucide-react";
import {
    useCallback,
    useEffect,
    useLayoutEffect,
    useMemo,
    useRef,
    useState,
    type PointerEvent as ReactPointerEvent,
    type ReactNode,
} from "react";
import {
    BEAT_STEP,
    beatTimes,
    loudness,
    mergeRanges,
    speechThreshold,
    voicedRanges,
} from "@/studio/editor/audio-analysis";
import Inspector from "@/studio/editor/inspector";
import {
    CommandPalette,
    ContextMenu,
    Tour,
    type Command,
    type MenuItem,
    type TourStep,
} from "@/studio/editor/command";
import { saveCover } from "@/studio/editor/cover";
import { makeVisual, type Visual } from "@/studio/editor/media-visuals";
import {
    drawFrame,
    isActive,
    type Box,
    type Source,
} from "@/studio/editor/render";
import CrmProducts, {
    imageProxy,
    type CrmProduct,
} from "@/studio/editor/crm-products";
import {
    fetchRemoteFile,
    kindOf,
    loadAssetFile,
    probe,
    removeAssetFile,
    saveAssetFile,
    storageSupported,
    ensurePersistent,
    exportFileHandle,
    formatBytes,
    storageInfo,
    type StorageInfo,
} from "@/studio/editor/storage";
import {
    MEDIA_MAX_BYTES,
    SERVER_ACTIONS,
    mergeProjectData,
    uploadMedia,
} from "@/studio/editor/media-sync";
import DeviceGuard from "@/studio/editor/device-guard";
import ClaudeGate from "@/studio/components/claude-gate";
import ReviewPanel, {
    reviewProject,
    type FixId,
} from "@/studio/editor/review-panel";
import ScriptPanel from "@/studio/editor/script-panel";
import SendToCrm from "@/studio/editor/send-to-crm";
import {
    AudioPanel,
    MediaPanel,
    PanelHead,
    ShortcutList,
    TextPanel,
} from "@/studio/editor/side-panels";
import Timeline, { HEAD, PPS_MAX, PPS_MIN } from "@/studio/editor/timeline";
import {
    btnPrimary,
    btnSecondary,
    DEFAULT_LAYOUT,
    Dialog,
    Divider,
    IconButton,
    Range,
    ResizeHandle,
    useLayout,
} from "@/studio/editor/ui";
import type { SharedProps } from "@/studio/types";
import type {
    Asset,
    Clip,
    ProjectData,
    ProjectHistoryEntry,
    ProjectInfo,
    Track,
    Transition,
} from "@/studio/editor/types";
import {
    clipAtTime,
    clipSpeed,
    clipVolume,
    keyframeAt,
    patchClip,
    splitClipMarks,
    sourceTime,
    SPEED_MAX,
    SPEED_MIN,
    transitionFrom,
    transitionTail,
    emptyProject,
    formatTime,
    projectDuration,
    uid,
} from "@/studio/editor/types";

type SideTab = "skrip" | "media" | "produk" | "teks" | "audio" | "cek";

const FPS = 30;
const PREVIEW_SCALE = 0.5;

const csrf = () =>
    document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')
        ?.content ?? "";

/** Ambil token keamanan baru bila editor dibiarkan terbuka lama. */
async function refreshCsrf(): Promise<boolean> {
    try {
        const res = await fetch("/studio/sesi", {
            headers: { Accept: "application/json" },
            credentials: "same-origin",
        });
        if (!res.ok) return false;
        const { token } = await res.json();
        const meta = document.querySelector<HTMLMetaElement>(
            'meta[name="csrf-token"]',
        );
        if (meta && token) meta.content = token;
        return !!token;
    } catch {
        return false;
    }
}

/** Area yang tertutup tombol dan teks aplikasi TikTok atau Reels, dalam bagian dari lebar dan tinggi layar. */
const SAFE_ZONES = [
    { x: 0, y: 0, w: 1, h: 0.1 },
    { x: 0, y: 0.8, w: 1, h: 0.2 },
    { x: 0.84, y: 0.36, w: 0.16, h: 0.44 },
];

function baseClip(
    partial: Partial<Clip> &
        Pick<Clip, "trackId" | "kind" | "start" | "duration">,
): Clip {
    return {
        id: uid(),
        offset: 0,
        x: 0.5,
        y: 0.5,
        scale: 1,
        rotation: 0,
        opacity: 1,
        fit: "cover",
        volume: 1,
        animIn: "none",
        animOut: "none",
        ...partial,
    };
}

function freeTrack(
    data: ProjectData,
    kind: Track["kind"],
    start: number,
    duration: number,
    avoidName?: string,
): Track | null {
    return (
        data.tracks.find(
            (t) =>
                t.kind === kind &&
                t.name !== avoidName &&
                !data.clips.some(
                    (c) =>
                        c.trackId === t.id &&
                        c.start < start + duration &&
                        start < c.start + c.duration,
                ),
        ) ?? null
    );
}

export default function Editor({ project }: { project: ProjectInfo }) {
    const W = project.width;
    const H = project.height;
    const readOnly = !project.can_edit;

    // Riwayat batal dan ulangi.
    const [data, setData] = useState<ProjectData>(
        () => project.data ?? emptyProject(),
    );
    const dataRef = useRef(data);
    dataRef.current = data;
    /** Susunan terakhir yang sama persis dengan di server, dasar untuk menggabungkan tambahan dari Claude. */
    const baseData = useRef<ProjectData>(data);
    const past = useRef<ProjectData[]>([]);
    const future = useRef<ProjectData[]>([]);
    const liveOpen = useRef(false);
    const [, forceHistory] = useState(0);

    const checkpoint = useCallback(() => {
        past.current.push(dataRef.current);
        if (past.current.length > 150) past.current.shift();
        future.current = [];
        forceHistory((n) => n + 1);
    }, []);

    const change = useCallback(
        (fn: (d: ProjectData) => ProjectData, commit: boolean) => {
            if (readOnly) return;
            if (commit) checkpoint();
            setData((d) => fn(d));
        },
        [checkpoint, readOnly],
    );

    const undo = useCallback(() => {
        const prev = past.current.pop();
        if (!prev) return;
        future.current.push(dataRef.current);
        setData(prev);
        forceHistory((n) => n + 1);
    }, []);

    const redo = useCallback(() => {
        const next = future.current.pop();
        if (!next) return;
        past.current.push(dataRef.current);
        setData(next);
        forceHistory((n) => n + 1);
    }, []);

    const [title, setTitle] = useState(project.title);
    const [selectedId, setSelectedId] = useState<string | null>(null);
    const [focusTextId, setFocusTextId] = useState<string | null>(null);
    const [time, setTime] = useState(0);
    const timeRef = useRef(0);
    const [playing, setPlaying] = useState(false);
    const playingRef = useRef(false);
    const [pps, setPps] = useState(60);
    const [saveState, setSaveState] = useState<string>("Tersimpan");
    const [historyList, setHistoryList] = useState<ProjectHistoryEntry[]>(
        () => project.history ?? [],
    );
    const [lastUpdater, setLastUpdater] = useState<string | null>(
        () => project.updated_by_name ?? project.created_by_name ?? null,
    );
    const [historyOpen, setHistoryOpen] = useState(false);
    const [missing, setMissing] = useState<Set<string>>(new Set());
    const [notice, setNotice] = useState<string | null>(null);
    /** Nama analisis suara yang sedang berjalan, misalnya mencari jeda diam. */
    const [analyzing, setAnalyzing] = useState<string | null>(null);
    const [exporting, setExporting] = useState<{
        p: number;
        label: string;
    } | null>(null);
    const [result, setResult] = useState<string | null>(null);
    const cancelExport = useRef(false);
    const meta =
        project.meta?.source === "tim-ai" || project.meta?.source === "claude"
            ? project.meta
            : null;
    const [sideTab, setSideTab] = useState<SideTab>(meta ? "skrip" : "media");
    // Adegan skrip yang sudah diisi video atau foto di lapisan Rekaman.
    const filledScenes = useMemo(() => {
        const track = data.tracks.find(
            (t) => t.kind === "visual" && t.name === "Rekaman",
        );
        const out = new Set<number>();
        if (!meta || !track) return out;
        meta.adegan.forEach((s, i) => {
            if (
                data.clips.some(
                    (c) =>
                        c.trackId === track.id &&
                        c.start < s.end - 0.01 &&
                        c.start + c.duration > s.start + 0.01,
                )
            )
                out.add(i);
        });
        return out;
    }, [data.clips, data.tracks, meta]);
    const [layout, patchLayout] = useLayout();
    const [visuals, setVisuals] = useState<Record<string, Visual>>({});
    /** Naik setiap ada file media yang siap dibaca, untuk membuat gambar kecil dan gelombang suara. */
    const [fileTick, setFileTick] = useState(0);
    const [snapping, setSnapping] = useState(true);
    const [shortcuts, setShortcuts] = useState(false);
    const [palette, setPalette] = useState(false);
    const [menu, setMenu] = useState<{ x: number; y: number } | null>(null);
    const [fullscreen, setFullscreen] = useState(false);
    const [tour, setTour] = useState(false);
    const [showInspector, setShowInspector] = useState(false);
    const sectionRef = useRef<HTMLElement>(null);
    const toolbarRef = useRef<HTMLDivElement>(null);
    const pressed = useRef(false);
    /** Zoom layar pratinjau: "fit" mengikuti ruang yang ada, angka berarti persen ukuran asli. */
    const [zoom, setZoom] = useState<"fit" | number>("fit");
    const [stage, setStage] = useState({ w: 0, h: 0 });
    const [guides, setGuides] = useState({ x: false, y: false });
    const stageRef = useRef<HTMLDivElement>(null);
    const overlayRef = useRef<HTMLDivElement>(null);
    const timelineScroll = useRef<HTMLDivElement>(null);
    const [windowH, setWindowH] = useState(() => window.innerHeight);
    const resultBlob = useRef<Blob | null>(null);
    const { auth, crmUrl } = usePage<SharedProps>().props;
    const home = auth.user?.home ?? crmUrl ?? "/";
    const titleRef = useRef(title);
    titleRef.current = title;
    const revision = useRef(project.revision ?? 0);
    const dirty = useRef(false);
    const exportingRef = useRef(false);
    const [blocked, setBlocked] = useState<"conflict" | "session" | null>(null);
    const [backup, setBackup] = useState<{
        at: number;
        title: string;
        data: ProjectData;
    } | null>(null);
    const [store, setStore] = useState<StorageInfo | null>(null);
    const [safeZone, setSafeZone] = useState(false);
    const safeZoneRef = useRef(false);
    safeZoneRef.current = safeZone;
    const clipboard = useRef<Clip | null>(null);
    const recorder = useRef<MediaRecorder | null>(null);
    const [recording, setRecording] = useState<{ since: number } | null>(null);
    const [recordSeconds, setRecordSeconds] = useState(0);
    const backupKey = `junso-editor-cadangan-${project.id}`;

    const mounted = useRef(true);
    useEffect(() => {
        mounted.current = true;
        if (window.innerWidth < 1180) {
            patchLayout({ rightOpen: false });
        }
        return () => {
            mounted.current = false;
        };
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    const duration = projectDuration(data);
    const selected = data.clips.find((c) => c.id === selectedId) ?? null;

    // Media proyek juga disimpan di server, satu per satu di belakang layar,
    // supaya terlihat dari browser lain, laptop lain, dan panel browser Claude.
    const syncQueue = useRef<{ asset: Asset; file: File }[]>([]);
    const syncing = useRef(false);
    const [mediaSync, setMediaSync] = useState<{
        name: string;
        pct: number;
    } | null>(null);
    const runSync = async () => {
        if (syncing.current) return;
        syncing.current = true;
        try {
            while (syncQueue.current.length) {
                const { asset, file } = syncQueue.current[0];
                try {
                    const saved = await uploadMedia(project.id, asset, file, {
                        onProgress: (pct) =>
                            mounted.current &&
                            setMediaSync({ name: asset.name, pct }),
                    });
                    if (mounted.current && saved.src)
                        setData((d) => ({
                            ...d,
                            assets: d.assets.map((a) =>
                                a.id === asset.id
                                    ? { ...a, src: saved.src }
                                    : a,
                            ),
                        }));
                } catch (e) {
                    if (mounted.current)
                        setNotice(
                            e instanceof Error
                                ? `${asset.name}: ${e.message}`
                                : `${asset.name} belum tersimpan di server.`,
                        );
                }
                syncQueue.current.shift();
            }
        } finally {
            syncing.current = false;
            if (mounted.current) setMediaSync(null);
        }
    };
    const queueServerMedia = (asset: Asset, file: File) => {
        if (readOnly || asset.src) return;
        if (file.size > MEDIA_MAX_BYTES) {
            setNotice(
                `${asset.name} lebih dari 200 MB, jadi hanya tersimpan di browser ini.`,
            );
            return;
        }
        if (syncQueue.current.some((q) => q.asset.id === asset.id)) return;
        syncQueue.current.push({ asset, file });
        void runSync();
    };

    // File media dari penyimpanan browser.
    const files = useRef(new Map<string, File>());
    const urls = useRef(new Map<string, string>());
    const images = useRef(new Map<string, HTMLImageElement>());
    const clipEls = useRef(new Map<string, HTMLMediaElement>());
    const canvasRef = useRef<HTMLCanvasElement>(null);
    const boxes = useRef<Box[]>([]);
    const drawPending = useRef(false);

    const supported = useMemo(
        () =>
            typeof window !== "undefined" &&
            storageSupported() &&
            "VideoEncoder" in window,
        [],
    );

    const registerFile = useCallback((asset: Asset, file: File) => {
        files.current.set(asset.id, file);
        const old = urls.current.get(asset.id);
        if (old) URL.revokeObjectURL(old);
        const url = URL.createObjectURL(file);
        urls.current.set(asset.id, url);
        if (asset.kind === "image") {
            const img = new Image();
            img.onload = () => requestDraw();
            img.src = url;
            images.current.set(asset.id, img);
        }
        for (const [clipId, el] of clipEls.current) {
            const clip = dataRef.current.clips.find((c) => c.id === clipId);
            if (clip?.assetId === asset.id) {
                el.pause();
                clipEls.current.delete(clipId);
            }
        }
        setMissing((m) => {
            const n = new Set(m);
            n.delete(asset.id);
            return n;
        });
        setFileTick((n) => n + 1);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    useEffect(() => {
        if (!supported) return;
        let alive = true;
        (async () => {
            const lost = new Set<string>();
            for (const asset of dataRef.current.assets) {
                const file =
                    (await loadAssetFile(project.id, asset.id)) ??
                    (await fetchRemoteFile(project.id, asset));
                if (!alive) return;
                if (!file) {
                    lost.add(asset.id);
                    continue;
                }
                registerFile(asset, file);
                // Media lama yang baru ada di browser ini ikut disimpan ke server.
                if (!asset.src) queueServerMedia(asset, file);
                // Aset dari server, misalnya video mentah Tim AI, baru diketahui durasi dan ukurannya di sini.
                if (asset.src && asset.size === 0 && !readOnly) {
                    try {
                        const probed = await probe(file, asset.kind, asset.id);
                        setData((d) => ({
                            ...d,
                            assets: d.assets.map((a) =>
                                a.id === asset.id
                                    ? {
                                          ...a,
                                          duration: probed.duration,
                                          width: probed.width,
                                          height: probed.height,
                                          size: probed.size,
                                      }
                                    : a,
                            ),
                            clips:
                                asset.kind === "video" && probed.duration > 0
                                    ? d.clips.map((c) =>
                                          c.assetId === asset.id
                                              ? {
                                                    ...c,
                                                    duration: Math.max(
                                                        0.1,
                                                        Math.min(
                                                            c.duration,
                                                            (probed.duration -
                                                                c.offset) /
                                                                clipSpeed(c),
                                                        ),
                                                    ),
                                                }
                                              : c,
                                      )
                                    : d.clips,
                        }));
                    } catch {
                        // Tetap bisa dipakai dengan durasi dari skrip.
                    }
                }
            }
            setMissing(lost);
            requestDraw();
        })();
        document.fonts?.load('800 40px "Inter"').then(() => requestDraw());
        return () => {
            alive = false;
            for (const el of clipEls.current.values()) el.pause();
        };
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    const mediaEl = (clip: Clip): HTMLMediaElement | null => {
        if (!clip.assetId || (clip.kind !== "video" && clip.kind !== "audio"))
            return null;
        const url = urls.current.get(clip.assetId);
        if (!url) return null;
        let el = clipEls.current.get(clip.id);
        if (!el) {
            el = document.createElement(
                clip.kind === "video" ? "video" : "audio",
            );
            el.preload = "auto";
            if (el instanceof HTMLVideoElement) el.playsInline = true;
            el.src = url;
            el.addEventListener("seeked", () => requestDraw());
            el.addEventListener("loadeddata", () => requestDraw());
            clipEls.current.set(clip.id, el);
        }
        return el;
    };

    const getSource = (clip: Clip): Source => {
        if (clip.kind === "image" && clip.assetId) {
            const img = images.current.get(clip.assetId);
            return img && img.complete && img.naturalWidth > 0
                ? {
                      image: img,
                      width: img.naturalWidth,
                      height: img.naturalHeight,
                  }
                : null;
        }
        if (clip.kind === "video") {
            const el = mediaEl(clip) as HTMLVideoElement | null;
            return el && el.readyState >= 2
                ? { image: el, width: el.videoWidth, height: el.videoHeight }
                : null;
        }
        return null;
    };

    const draw = (t: number) => {
        const canvas = canvasRef.current;
        if (!canvas) return;
        const ctx = canvas.getContext("2d");
        if (!ctx) return;
        const d = dataRef.current;
        ctx.setTransform(PREVIEW_SCALE, 0, 0, PREVIEW_SCALE, 0, 0);
        boxes.current = drawFrame(ctx, W, H, d, t, getSource);
        const sel = boxes.current.find((b) => b.clipId === selectedRef.current);
        const overlay = overlayRef.current;
        if (overlay) {
            // Kotak pilihan digeser langsung supaya selalu menempel pada gambar di frame yang sama.
            overlay.style.display = sel ? "block" : "none";
            if (sel) {
                const clip = d.clips.find((c) => c.id === sel.clipId);
                overlay.style.left = `${(sel.x / W) * 100}%`;
                overlay.style.top = `${(sel.y / H) * 100}%`;
                overlay.style.width = `${(sel.w / W) * 100}%`;
                overlay.style.height = `${(sel.h / H) * 100}%`;
                // Klip yang lebih besar dari layar: gagangnya ditahan di tepi supaya tetap terjangkau.
                const flat = !clip?.rotation;
                const out = (n: number, size: number) =>
                    `${flat ? Math.min(45, Math.max(0, (n / size) * 100)) : 0}%`;
                overlay.style.setProperty("--kiri", out(-sel.x, sel.w));
                overlay.style.setProperty("--atas", out(-sel.y, sel.h));
                overlay.style.setProperty(
                    "--kanan",
                    out(sel.x + sel.w - W, sel.w),
                );
                overlay.style.setProperty(
                    "--bawah",
                    out(sel.y + sel.h - H, sel.h),
                );
                overlay.dataset.putar = sel.y / H < 0.08 ? "dalam" : "luar";
                overlay.style.transform = `rotate(${clip?.rotation ?? 0}deg)`;
            }
        }
        // Toolbar cepat menempel di bawah pilihan, atau di atasnya bila sudah dekat tepi bawah.
        const bar = toolbarRef.current;
        if (bar) {
            bar.style.display = sel && !playingRef.current ? "flex" : "none";
            if (sel) {
                const clip = d.clips.find((c) => c.id === sel.clipId);
                const rad = ((clip?.rotation ?? 0) * Math.PI) / 180;
                const cx = sel.x + sel.w / 2;
                const cy = sel.y + sel.h / 2;
                const half =
                    (Math.abs(Math.sin(rad)) * sel.w +
                        Math.abs(Math.cos(rad)) * sel.h) /
                    2;
                const bottom = (cy + half) / H;
                const top = (cy - half) / H;
                bar.style.left = `${Math.min(0.8, Math.max(0.2, cx / W)) * 100}%`;
                if (bottom < 0.86) {
                    bar.style.top = `${bottom * 100}%`;
                    bar.style.transform = "translate(-50%, 10px)";
                } else if (top > 0.16) {
                    // Beri jarak untuk gagang putar di atas kotak pilihan.
                    bar.style.top = `${top * 100}%`;
                    bar.style.transform = "translate(-50%, calc(-100% - 44px))";
                } else {
                    bar.style.top = "100%";
                    bar.style.transform = "translate(-50%, calc(-100% - 12px))";
                }
            }
        }
        // Garis aman hanya di pratinjau, tidak ikut ke video.
        if (safeZoneRef.current) {
            ctx.fillStyle = "rgba(239, 68, 68, 0.22)";
            ctx.strokeStyle = "rgba(239, 68, 68, 0.9)";
            ctx.lineWidth = 3;
            ctx.setLineDash([12, 8]);
            for (const z of SAFE_ZONES) {
                ctx.fillRect(z.x * W, z.y * H, z.w * W, z.h * H);
                ctx.strokeRect(z.x * W, z.y * H, z.w * W, z.h * H);
            }
            ctx.setLineDash([]);
            ctx.fillStyle = "#ffffff";
            ctx.font = "600 34px Inter, sans-serif";
            ctx.textAlign = "center";
            ctx.fillText("Hindari teks di area merah", W / 2, H * 0.86);
        }
    };

    const selectedRef = useRef<string | null>(null);
    selectedRef.current = selectedId;

    function requestDraw() {
        if (drawPending.current || playingRef.current) return;
        drawPending.current = true;
        requestAnimationFrame(() => {
            drawPending.current = false;
            draw(timeRef.current);
        });
    }

    /** Samakan video dan audio dengan waktu t. */
    const syncMedia = (t: number, isPlaying: boolean) => {
        const d = dataRef.current;
        for (const clip of d.clips) {
            if (clip.kind !== "video" && clip.kind !== "audio") continue;
            const el = mediaEl(clip);
            if (!el) continue;
            const track = d.tracks.find((tr) => tr.id === clip.trackId);
            const active = isActive(clip, t);
            // Selama transisi ke klip berikutnya, gambar klip ini tetap tampil tanpa suara.
            const inTail =
                !active &&
                clip.kind === "video" &&
                t >= clip.start + clip.duration &&
                t < clip.start + clip.duration + transitionTail(d, clip);
            el.volume = active
                ? Math.min(1, Math.max(0, clipVolume(clip, t)))
                : 0;
            el.muted = !track || track.muted || track.hidden || !active;
            if (!active && !inTail) {
                if (!el.paused) el.pause();
                continue;
            }
            const speed = clipSpeed(clip);
            // Nada suara ikut berubah, sama persis dengan hasil ekspor.
            el.preservesPitch = false;
            const last = Number.isFinite(el.duration)
                ? Math.max(0, el.duration - 0.05)
                : Infinity;
            const target = Math.min(last, sourceTime(clip, t));
            if (isPlaying) {
                const drift = el.currentTime - target;
                if (el.paused) {
                    el.playbackRate = speed;
                    if (Math.abs(el.currentTime - target) > 0.01)
                        el.currentTime = target;
                    if (target < last) el.play().catch(() => undefined);
                } else if (Math.abs(drift) > 0.25 * speed) {
                    el.playbackRate = speed;
                    el.currentTime = target;
                } else if (Math.abs(drift) > 0.04 * speed) {
                    // Koreksi halus supaya gambar dan suara tidak melompat.
                    el.playbackRate = speed * (drift > 0 ? 0.96 : 1.04);
                } else if (el.playbackRate !== speed) {
                    el.playbackRate = speed;
                }
            } else {
                if (!el.paused) el.pause();
                el.playbackRate = speed;
                if (Math.abs(el.currentTime - target) > 0.01)
                    el.currentTime = target;
            }
        }
    };

    /** Sampul untuk daftar proyek: frame di garis waktu, disimpan di laptop ini saja. */
    const captureCover = () => {
        const d = dataRef.current;
        const total = projectDuration(d);
        if (!supported || total <= 0) return;
        const canvas = document.createElement("canvas");
        const k = 320 / Math.max(W, H);
        canvas.width = Math.round(W * k);
        canvas.height = Math.round(H * k);
        const ctx = canvas.getContext("2d");
        if (!ctx) return;
        ctx.scale(k, k);
        const boxesDrawn = drawFrame(
            ctx,
            W,
            H,
            d,
            Math.min(timeRef.current, total - 0.05),
            getSource,
        );
        if (boxesDrawn.length === 0) return;
        canvas.toBlob(
            (blob) => {
                if (blob)
                    saveCover(project.id, blob).catch(() => {
                        // Sampul hanya hiasan daftar proyek.
                    });
            },
            "image/jpeg",
            0.75,
        );
    };

    const seek = useCallback((t: number) => {
        const clamped = Math.max(
            0,
            Math.min(t, Math.max(projectDuration(dataRef.current), 0)),
        );
        timeRef.current = clamped;
        setTime(clamped);
        if (!playingRef.current) {
            syncMedia(clamped, false);
            requestDraw();
        } else {
            playBase.current = { t: clamped, at: performance.now() };
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    const playBase = useRef({ t: 0, at: 0 });
    const raf = useRef(0);

    const stop = useCallback(() => {
        playingRef.current = false;
        setPlaying(false);
        cancelAnimationFrame(raf.current);
        syncMedia(timeRef.current, false);
        requestDraw();
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    const play = useCallback(() => {
        const total = projectDuration(dataRef.current);
        if (total <= 0) return;
        if (timeRef.current >= total - 0.01) timeRef.current = 0;
        playingRef.current = true;
        setPlaying(true);
        playBase.current = { t: timeRef.current, at: performance.now() };
        const loop = () => {
            if (!playingRef.current) return;
            const t =
                playBase.current.t +
                (performance.now() - playBase.current.at) / 1000;
            const end = projectDuration(dataRef.current);
            if (t >= end) {
                timeRef.current = end;
                setTime(end);
                stop();
                return;
            }
            timeRef.current = t;
            setTime(t);
            syncMedia(t, true);
            draw(t);
            raf.current = requestAnimationFrame(loop);
        };
        raf.current = requestAnimationFrame(loop);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [stop]);

    useEffect(() => {
        requestDraw();
        if (!playingRef.current) syncMedia(timeRef.current, false);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [data, selectedId]);

    // Simpan otomatis 1,2 detik setelah perubahan terakhir.
    // Setiap perubahan juga dicadangkan di laptop, jadi tidak hilang walau koneksi atau sesi putus.
    const firstSave = useRef(true);
    const retryTimer = useRef(0);
    // Simpan satu per satu: perubahan yang datang saat penyimpanan masih berjalan
    // dikirim sesudahnya dengan revisi terbaru, jadi tidak dianggap bentrok.
    const saveInFlight = useRef(false);
    const saveQueued = useRef(false);

    /** Muat file media yang baru muncul di susunan, dari browser ini atau dari server. */
    const loadNewFiles = async (assets: Asset[]) => {
        for (const asset of assets) {
            if (files.current.has(asset.id)) continue;
            const file =
                (await loadAssetFile(project.id, asset.id)) ??
                (await fetchRemoteFile(project.id, asset));
            if (!mounted.current) return;
            if (file) registerFile(asset, file);
            else setMissing((m) => new Set(m).add(asset.id));
        }
        requestDraw();
    };

    /**
     * Penyimpanan ditolak karena server lebih baru. Bila perubahan di server hanya tambahan dari Claude
     * atau tautan unggah, gabungkan dengan suntingan di sini lalu simpan ulang, tanpa meminta muat ulang.
     */
    const mergeRemote = async (): Promise<boolean> => {
        const since = revision.current;
        try {
            const res = await fetch(
                `/studio/proyek/${project.id}/versi?sejak=${since}`,
                {
                    headers: { Accept: "application/json" },
                    credentials: "same-origin",
                },
            );
            if (!res.ok) return false;
            const body = await res.json();
            const server = body?.data as ProjectData | undefined;
            const history = Array.isArray(body?.history)
                ? (body.history as ProjectHistoryEntry[])
                : [];
            const newer = history.filter((h) => (h.revision ?? 0) > since);
            if (
                !server?.tracks ||
                newer.length === 0 ||
                newer.some((h) => !SERVER_ACTIONS.includes(h.action))
            )
                return false;
            const merged = mergeProjectData(
                baseData.current,
                dataRef.current,
                server,
            );
            revision.current = body.revision;
            baseData.current = server;
            setData(merged);
            setHistoryList(history);
            setNotice(
                "Tambahan dari Claude atau tautan unggah digabung dengan suntingan Anda.",
            );
            void loadNewFiles(merged.assets);
            return true;
        } catch {
            return false;
        }
    };
    const save = useCallback(
        async (force = false): Promise<void> => {
            if (saveInFlight.current) {
                saveQueued.current = true;
                return;
            }
            saveInFlight.current = true;
            window.clearTimeout(retryTimer.current);
            const payload: Record<string, unknown> = {
                title: titleRef.current.trim() || "Tanpa judul",
                data: dataRef.current,
                duration: projectDuration(dataRef.current),
            };
            if (!force) payload.revision = revision.current;
            const put = () =>
                fetch(`/studio/proyek/${project.id}`, {
                    method: "PUT",
                    credentials: "same-origin",
                    headers: {
                        "Content-Type": "application/json",
                        Accept: "application/json",
                        "X-CSRF-TOKEN": csrf(),
                        "X-Requested-With": "XMLHttpRequest",
                    },
                    body: JSON.stringify(payload),
                });
            try {
                let res = await put();
                if (res.status === 419 && (await refreshCsrf()))
                    res = await put();
                const body = await res.json().catch(() => ({}));
                if (res.ok) {
                    revision.current = body.revision ?? revision.current + 1;
                    baseData.current = payload.data as ProjectData;
                    if (Array.isArray(body.history)) {
                        setHistoryList(body.history as ProjectHistoryEntry[]);
                    }
                    if (
                        typeof body.updated_by_name === "string" &&
                        body.updated_by_name
                    ) {
                        setLastUpdater(body.updated_by_name);
                    }
                    setBlocked(null);
                    if (!saveQueued.current) {
                        dirty.current = false;
                        try {
                            localStorage.removeItem(backupKey);
                        } catch {
                            // Penyimpanan lokal penuh atau dimatikan.
                        }
                        setSaveState(`Tersimpan ${body.saved_at ?? ""}`);
                        captureCover();
                    }
                } else if (res.status === 409) {
                    if (force || !(await mergeRemote())) {
                        setBlocked("conflict");
                        setSaveState("Belum disimpan");
                    }
                } else if (res.status === 401 || res.status === 419) {
                    setBlocked("session");
                    setSaveState("Belum disimpan");
                } else {
                    setSaveState("Gagal menyimpan, dicoba lagi");
                    retryTimer.current = window.setTimeout(
                        () => void save(),
                        5000,
                    );
                }
            } catch {
                setSaveState("Koneksi putus, perubahan aman di laptop ini");
                retryTimer.current = window.setTimeout(() => void save(), 5000);
            } finally {
                saveInFlight.current = false;
            }
            if (saveQueued.current) {
                saveQueued.current = false;
                void save();
            }
        },
        // eslint-disable-next-line react-hooks/exhaustive-deps
        [project.id],
    );

    useEffect(() => {
        if (readOnly) return;
        if (firstSave.current) {
            firstSave.current = false;
            return;
        }
        dirty.current = true;
        try {
            localStorage.setItem(
                backupKey,
                JSON.stringify({
                    at: Date.now(),
                    revision: revision.current,
                    title,
                    data,
                }),
            );
        } catch {
            // Cadangan lokal gagal, simpan ke server tetap berjalan.
        }
        if (blocked) return;
        setSaveState("Menyimpan…");
        const timer = window.setTimeout(() => void save(), 1200);
        return () => window.clearTimeout(timer);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [data, title, project.id, readOnly, blocked]);

    // Perubahan dari luar editor ini, misalnya media dari tautan unggah atau klip yang dipasang Claude,
    // dimuat otomatis selama tidak ada perubahan yang belum tersimpan di sini.
    useEffect(() => {
        let alive = true;
        const check = async () => {
            if (
                document.hidden ||
                dirty.current ||
                saveInFlight.current ||
                exportingRef.current ||
                blocked
            )
                return;
            try {
                const res = await fetch(
                    `/studio/proyek/${project.id}/versi?sejak=${revision.current}`,
                    {
                        headers: { Accept: "application/json" },
                        credentials: "same-origin",
                    },
                );
                if (!res.ok || !alive) return;
                const body = await res.json();
                if (
                    !body?.data?.tracks ||
                    body.revision <= revision.current ||
                    dirty.current
                )
                    return;
                const next = body.data as ProjectData;
                revision.current = body.revision;
                // Susunan yang baru dimuat tidak perlu disimpan ulang.
                firstSave.current = true;
                baseData.current = next;
                setData(next);
                if (typeof body.title === "string") setTitle(body.title);
                if (Array.isArray(body.history))
                    setHistoryList(body.history as ProjectHistoryEntry[]);
                setNotice(
                    "Perubahan dari Claude atau tautan unggah sudah dimuat.",
                );
                await loadNewFiles(next.assets);
            } catch {
                // Coba lagi pada pemeriksaan berikutnya.
            }
        };
        const timer = window.setInterval(() => void check(), 8000);
        // Saat kembali ke tab editor, langsung periksa tanpa menunggu.
        const onVisible = () => {
            if (!document.hidden) void check();
        };
        document.addEventListener("visibilitychange", onVisible);
        return () => {
            alive = false;
            window.clearInterval(timer);
            document.removeEventListener("visibilitychange", onVisible);
        };
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [project.id, blocked]);

    // Cadangan dari sesi sebelumnya yang belum sempat tersimpan ke server.
    useEffect(() => {
        if (readOnly) return;
        try {
            const raw = localStorage.getItem(backupKey);
            if (!raw) return;
            const saved = JSON.parse(raw);
            const same =
                JSON.stringify(saved.data) === JSON.stringify(project.data) &&
                saved.title === project.title;
            if (same || !saved.data?.tracks) localStorage.removeItem(backupKey);
            else setBackup(saved);
        } catch {
            // Cadangan rusak: abaikan.
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    const restoreBackup = () => {
        if (!backup) return;
        checkpoint();
        setData(backup.data);
        setTitle(backup.title);
        setBackup(null);
    };

    // Peringatan sebelum menutup tab saat perubahan belum tersimpan atau ekspor berjalan.
    useEffect(() => {
        const warn = (e: BeforeUnloadEvent) => {
            if (dirty.current || exportingRef.current || recorder.current) {
                e.preventDefault();
                e.returnValue = "";
            }
        };
        window.addEventListener("beforeunload", warn);
        return () => window.removeEventListener("beforeunload", warn);
    }, []);

    // Ruang penyimpanan browser.
    const refreshStore = useCallback(async () => {
        setStore(await storageInfo());
    }, []);
    useEffect(() => {
        if (supported) void refreshStore();
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    useEffect(() => {
        requestDraw();
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [safeZone]);

    // Gambar kecil dan gelombang suara dibuat satu per satu di belakang layar.
    const visualBusy = useRef(false);
    const visualDone = useRef(
        new Map<string, { file: File; duration: number }>(),
    );
    useEffect(() => {
        if (visualBusy.current) return;
        // Video dari server baru diketahui durasinya setelah dibaca, jadi gambarnya dibuat ulang saat itu.
        const next = () =>
            dataRef.current.assets.find((a) => {
                const file = files.current.get(a.id);
                const done = visualDone.current.get(a.id);
                return (
                    file &&
                    (done?.file !== file || done.duration !== a.duration)
                );
            });
        (async () => {
            visualBusy.current = true;
            for (let a = next(); a && mounted.current; a = next()) {
                // Saat video diputar atau diekspor, laptop dipakai untuk itu dulu.
                if (playingRef.current || exportingRef.current) {
                    await new Promise((r) => window.setTimeout(r, 500));
                    continue;
                }
                const file = files.current.get(a.id) as File;
                visualDone.current.set(a.id, { file, duration: a.duration });
                try {
                    const v = await makeVisual(a, file);
                    const id = a.id;
                    if (mounted.current) setVisuals((m) => ({ ...m, [id]: v }));
                } catch {
                    // Tanpa gambar kecil, klip tetap bisa diedit.
                }
            }
            visualBusy.current = false;
        })();
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [fileTick, data.assets]);

    // Ruang untuk layar pratinjau.
    useLayoutEffect(() => {
        const el = stageRef.current;
        if (!el) return;
        const watch = new ResizeObserver(() =>
            setStage({ w: el.clientWidth, h: el.clientHeight }),
        );
        watch.observe(el);
        const onResize = () => setWindowH(window.innerHeight);
        window.addEventListener("resize", onResize);
        return () => {
            watch.disconnect();
            window.removeEventListener("resize", onResize);
        };
    }, []);

    // Pemberitahuan hilang sendiri, lebih lama untuk kalimat yang panjang.
    useEffect(() => {
        if (!notice) return;
        const timer = window.setTimeout(
            () => setNotice(null),
            4000 + notice.length * 60,
        );
        return () => window.clearTimeout(timer);
    }, [notice]);

    // Panel pengaturan hanya tampil saat ada klip terpilih, supaya layar pratinjau lebih lega.
    // Perubahan ditunda sampai tombol mouse dilepas, jadi kanvas tidak bergeser saat klip sedang ditarik.
    useEffect(() => {
        const down = () => (pressed.current = true);
        const up = () => (pressed.current = false);
        window.addEventListener("pointerdown", down, true);
        window.addEventListener("pointerup", up, true);
        window.addEventListener("pointercancel", up, true);
        return () => {
            window.removeEventListener("pointerdown", down, true);
            window.removeEventListener("pointerup", up, true);
            window.removeEventListener("pointercancel", up, true);
        };
    }, []);
    useEffect(() => {
        if (!!selectedId === showInspector) return;
        if (!pressed.current) {
            setShowInspector(!!selectedId);
            return;
        }
        const up = () => setShowInspector(!!selectedRef.current);
        window.addEventListener("pointerup", up, { once: true });
        return () => window.removeEventListener("pointerup", up);
    }, [selectedId, showInspector]);

    // Layar penuh untuk pratinjau.
    useEffect(() => {
        const sync = () =>
            setFullscreen(
                !!sectionRef.current &&
                    document.fullscreenElement === sectionRef.current,
            );
        document.addEventListener("fullscreenchange", sync);
        return () => document.removeEventListener("fullscreenchange", sync);
    }, []);
    const toggleFullscreen = useCallback(() => {
        if (document.fullscreenElement) void document.exitFullscreen();
        else void sectionRef.current?.requestFullscreen?.().catch(() => {});
    }, []);
    const leaveFullscreen = () => {
        if (document.fullscreenElement) void document.exitFullscreen();
    };

    // Tur singkat sekali untuk pemakaian pertama di laptop ini.
    useEffect(() => {
        if (!supported || window.innerWidth < 900) return;
        try {
            if (!localStorage.getItem(TOUR_KEY)) setTour(true);
        } catch {
            // Penyimpanan browser tidak bisa dipakai, tur dilewati.
        }
    }, [supported]);
    const endTour = useCallback(() => {
        setTour(false);
        try {
            localStorage.setItem(TOUR_KEY, "1");
        } catch {
            // Abaikan.
        }
    }, []);

    // Impor file.
    const importFiles = async (list: FileList | File[]): Promise<Asset[]> => {
        const added: Asset[] = [];
        if (readOnly) return added;
        await ensurePersistent();
        for (const file of Array.from(list)) {
            const kind = kindOf(file);
            if (!kind) {
                setNotice(`${file.name} bukan video, foto, atau audio.`);
                continue;
            }
            const info = await storageInfo();
            if (info && file.size > info.free - 200 * 1024 * 1024) {
                setNotice(
                    `Ruang penyimpanan tidak cukup untuk ${file.name}. Sisa ${formatBytes(info.free)}. Kosongkan disk laptop atau hapus proyek lama.`,
                );
                continue;
            }
            try {
                const id = uid();
                const asset = await probe(file, kind, id);
                await saveAssetFile(project.id, id, file);
                registerFile(asset, file);
                change((d) => ({ ...d, assets: [...d.assets, asset] }), true);
                added.push(asset);
                queueServerMedia(asset, file);
            } catch (e) {
                setNotice(
                    e instanceof Error
                        ? e.message
                        : `Gagal memuat ${file.name}.`,
                );
            }
        }
        void refreshStore();
        return added;
    };

    /**
     * Isi satu adegan skrip dengan video mentah atau foto. Klip ditaruh tepat di waktu adegan pada lapisan
     * Rekaman, di atas foto produk dan di bawah teks. Isi lama di adegan itu diganti.
     */
    const fillScene = async (index: number, source: File | string) => {
        const scene = meta?.adegan[index];
        if (!scene || readOnly) return;
        const asset =
            typeof source === "string"
                ? dataRef.current.assets.find((a) => a.id === source)
                : (await importFiles([source]))[0];
        if (!asset) return;
        if (asset.kind === "audio") {
            setNotice("Adegan diisi dengan video atau foto, bukan audio.");
            return;
        }
        const length = Math.max(0.1, scene.end - scene.start);
        const duration =
            asset.kind === "video" && asset.duration > 0
                ? Math.min(length, asset.duration)
                : length;
        change((d) => {
            let track = d.tracks.find(
                (t) => t.kind === "visual" && t.name === "Rekaman",
            );
            let tracks = d.tracks;
            if (!track) {
                track = {
                    id: uid(),
                    kind: "visual",
                    name: "Rekaman",
                    muted: false,
                    hidden: false,
                };
                const base = d.tracks.findIndex(
                    (t) => t.kind === "visual" && t.name === "Video",
                );
                const at =
                    base >= 0
                        ? base
                        : d.tracks.findIndex((t) => t.kind === "audio");
                tracks = [...d.tracks];
                tracks.splice(at >= 0 ? at : tracks.length, 0, track);
            }
            const trackId = track.id;
            const clip = baseClip({
                trackId,
                kind: asset.kind,
                assetId: asset.id,
                start: scene.start,
                duration,
            });
            return {
                ...d,
                tracks,
                clips: [
                    ...d.clips.filter(
                        (c) =>
                            c.trackId !== trackId ||
                            c.start + c.duration <= scene.start + 0.01 ||
                            c.start >= scene.end - 0.01,
                    ),
                    clip,
                ],
            };
        }, true);
        seek(scene.start);
        setNotice(
            asset.kind === "video" && asset.duration < length - 0.1
                ? `Adegan ${index + 1} terisi. Videonya ${asset.duration.toFixed(1)} detik, lebih pendek dari adegan ${length.toFixed(1)} detik.`
                : `Adegan ${index + 1} terisi dengan ${asset.name}.`,
        );
    };

    // Rekam narasi dari mikrofon sambil video diputar dari garis waktu.
    useEffect(() => {
        if (!recording) return;
        const timer = window.setInterval(
            () =>
                setRecordSeconds((performance.now() - recording.since) / 1000),
            250,
        );
        return () => window.clearInterval(timer);
    }, [recording]);

    const addRecording = async (file: File, at: number, seconds: number) => {
        const id = uid();
        let asset: Asset;
        try {
            asset = await probe(file, "audio", id);
        } catch {
            asset = {
                id,
                name: file.name,
                kind: "audio",
                duration: seconds,
                size: file.size,
            };
        }
        if (!Number.isFinite(asset.duration) || asset.duration <= 0)
            asset = { ...asset, duration: seconds };
        await saveAssetFile(project.id, id, file);
        registerFile(asset, file);
        queueServerMedia(asset, file);
        change((d) => {
            const tracks = [...d.tracks];
            let track =
                tracks.find(
                    (t) =>
                        t.kind === "audio" &&
                        t.name.startsWith("Narasi") &&
                        !d.clips.some(
                            (c) =>
                                c.trackId === t.id &&
                                c.start < at + asset.duration &&
                                at < c.start + c.duration,
                        ),
                ) ?? null;
            if (!track) {
                track = {
                    id: uid(),
                    kind: "audio",
                    name: `Narasi ${tracks.filter((t) => t.name.startsWith("Narasi")).length + 1}`,
                    muted: false,
                    hidden: false,
                };
                tracks.push(track);
            }
            const clip = baseClip({
                trackId: track.id,
                kind: "audio",
                assetId: id,
                start: at,
                duration: asset.duration,
            });
            setSelectedId(clip.id);
            return {
                ...d,
                tracks,
                assets: [...d.assets, asset],
                clips: [...d.clips, clip],
            };
        }, true);
        void refreshStore();
    };

    const startRecording = async () => {
        if (readOnly || recorder.current) return;
        let stream: MediaStream;
        try {
            stream = await navigator.mediaDevices.getUserMedia({
                audio: { echoCancellation: true, noiseSuppression: true },
            });
        } catch {
            setNotice(
                "Mikrofon tidak bisa dipakai. Izinkan akses mikrofon untuk situs ini di browser.",
            );
            return;
        }
        const type =
            [
                "audio/mp4;codecs=mp4a.40.2",
                "audio/mp4",
                "audio/webm;codecs=opus",
                "audio/webm",
            ].find((t) => MediaRecorder.isTypeSupported(t)) ?? "";
        const rec = new MediaRecorder(
            stream,
            type ? { mimeType: type } : undefined,
        );
        const chunks: Blob[] = [];
        const at = timeRef.current;
        const since = performance.now();
        rec.ondataavailable = (e) => {
            if (e.data.size) chunks.push(e.data);
        };
        rec.onstop = () => {
            stream.getTracks().forEach((t) => t.stop());
            const seconds = (performance.now() - since) / 1000;
            const mime = (rec.mimeType || type || "audio/webm").split(";")[0];
            const ext = mime.includes("mp4") ? "m4a" : "webm";
            const stamp = new Date()
                .toLocaleTimeString("id-ID", {
                    hour: "2-digit",
                    minute: "2-digit",
                    second: "2-digit",
                })
                .replace(/[:.]/g, ".");
            if (seconds < 0.5 || chunks.length === 0) return;
            void addRecording(
                new File(chunks, `Narasi ${stamp}.${ext}`, { type: mime }),
                at,
                seconds,
            );
        };
        rec.start(1000);
        recorder.current = rec;
        setRecordSeconds(0);
        setRecording({ since });
        if (!playingRef.current) play();
    };

    const stopRecording = () => {
        const rec = recorder.current;
        recorder.current = null;
        setRecording(null);
        if (rec && rec.state !== "inactive") rec.stop();
        stop();
    };

    const relink = async (asset: Asset, file: File) => {
        await saveAssetFile(project.id, asset.id, file);
        registerFile(asset, file);
        if (!asset.src) queueServerMedia(asset, file);
        requestDraw();
    };

    const removeAsset = async (asset: Asset) => {
        if (!confirm(`Hapus ${asset.name} dan semua klipnya dari proyek?`))
            return;
        await removeAssetFile(project.id, asset.id);
        change(
            (d) => ({
                ...d,
                assets: d.assets.filter((a) => a.id !== asset.id),
                clips: d.clips.filter((c) => c.assetId !== asset.id),
            }),
            true,
        );
    };

    // Foto produk dari CRM: diambil lewat server editor supaya kanvas bersih dan ekspor tetap jalan.
    const addProduct = async (p: CrmProduct) => {
        if (readOnly || !p.image_url) return;
        const src = imageProxy(p.image_url);
        const existing = dataRef.current.assets.find(
            (a) => a.src === src && !missing.has(a.id),
        );
        if (existing) {
            addAssetClip(existing);
            return;
        }
        const id = uid();
        const file = await fetchRemoteFile(project.id, {
            id,
            name: p.name,
            kind: "image",
            duration: 3,
            size: 0,
            src,
        });
        if (!file) {
            setNotice(`Foto ${p.name} tidak bisa diambil dari CRM.`);
            return;
        }
        try {
            const probed = await probe(file, "image", id);
            const asset: Asset = {
                ...probed,
                name: p.name,
                src,
                productId: p.id,
            };
            registerFile(asset, file);
            change((d) => ({ ...d, assets: [...d.assets, asset] }), true);
            addAssetClip(asset);
        } catch (e) {
            setNotice(
                e instanceof Error
                    ? e.message
                    : `Foto ${p.name} tidak bisa dibaca.`,
            );
        }
    };

    const addAssetClip = (
        asset: Asset,
        at = timeRef.current,
        preferTrack?: string,
    ) => {
        const dur = asset.kind === "image" ? 3 : Math.max(0.1, asset.duration);
        const kind: Track["kind"] = asset.kind === "audio" ? "audio" : "visual";
        change((d) => {
            const wanted = d.tracks.find(
                (t) => t.id === preferTrack && t.kind === kind,
            );
            const busy = d.clips.some(
                (c) =>
                    c.trackId === wanted?.id &&
                    c.start < at + dur &&
                    at < c.start + c.duration,
            );
            let track =
                wanted && !busy
                    ? wanted
                    : freeTrack(
                          d,
                          kind,
                          at,
                          dur,
                          kind === "visual" ? "Teks" : undefined,
                      );
            const tracks = [...d.tracks];
            if (!track) {
                track = {
                    id: uid(),
                    kind,
                    name:
                        kind === "audio"
                            ? `Audio ${tracks.filter((t) => t.kind === "audio").length + 1}`
                            : `Video ${tracks.filter((t) => t.kind === "visual").length}`,
                    muted: false,
                    hidden: false,
                };
                if (kind === "audio") tracks.push(track);
                else
                    tracks.splice(
                        tracks.findIndex((t) => t.kind === "audio") === -1
                            ? tracks.length
                            : tracks.findIndex((t) => t.kind === "audio"),
                        0,
                        track,
                    );
            }
            const clip = baseClip({
                trackId: track.id,
                kind: asset.kind,
                assetId: asset.id,
                start: at,
                duration: dur,
            });
            setSelectedId(clip.id);
            return { ...d, tracks, clips: [...d.clips, clip] };
        }, true);
    };

    const dropAsset = useCallback(
        (assetId: string, at: number, trackId: string) => {
            const asset = dataRef.current.assets.find((a) => a.id === assetId);
            if (asset) addAssetClip(asset, at, trackId);
        },
        // eslint-disable-next-line react-hooks/exhaustive-deps
        [change],
    );

    const addText = (preset: Partial<Clip> = {}) => {
        change((d) => {
            let track =
                d.tracks.find(
                    (t) => t.name === "Teks" && t.kind === "visual",
                ) ?? freeTrack(d, "visual", timeRef.current, 3);
            const tracks = [...d.tracks];
            if (
                !track ||
                d.clips.some(
                    (c) =>
                        c.trackId === track!.id &&
                        c.start < timeRef.current + 3 &&
                        timeRef.current < c.start + c.duration,
                )
            ) {
                track = {
                    id: uid(),
                    kind: "visual",
                    name: `Teks ${tracks.filter((t) => t.name.startsWith("Teks")).length + 1}`,
                    muted: false,
                    hidden: false,
                };
                tracks.unshift(track);
            }
            const clip = baseClip({
                trackId: track.id,
                kind: "text",
                start: timeRef.current,
                duration: 3,
                y: 0.3,
                text: "Ketik teks di sini",
                fontSize: 84,
                color: "#ffffff",
                textStyle: "outline",
                bold: true,
                ...preset,
            });
            setSelectedId(clip.id);
            setFocusTextId(clip.id);
            patchLayout({ rightOpen: true });
            return { ...d, tracks, clips: [...d.clips, clip] };
        }, true);
    };

    const [rebuilding, setRebuilding] = useState(false);
    const [arrangementAt, setArrangementAt] = useState<string | null>(
        project.backup_at ?? null,
    );
    /**
     * Skrip disusun ulang di server jadi slide teks bergerak, lalu diterapkan di sini supaya bisa diurungkan.
     * Susunan lama dicadangkan di server, jadi tetap bisa dipulihkan walau tab sudah ditutup.
     */
    const rebuildAnimation = async () => {
        if (readOnly || rebuilding) return;
        if (
            !confirm(
                "Susun ulang skrip jadi slide teks? Teks, subtitle, latar warna, dan foto produk diganti susunan baru. Editor tidak menggambar tokoh kartun. Rekaman per adegan dan musik tetap. Susunan sekarang dicadangkan dan bisa dipulihkan dari panel Skrip.",
            )
        )
            return;
        setRebuilding(true);
        try {
            const post = () =>
                fetch(`/studio/proyek/${project.id}/susun-animasi`, {
                    method: "POST",
                    credentials: "same-origin",
                    headers: {
                        Accept: "application/json",
                        "X-CSRF-TOKEN": csrf(),
                        "X-Requested-With": "XMLHttpRequest",
                    },
                });
            let res = await post();
            if (res.status === 419 && (await refreshCsrf())) res = await post();
            const body = await res.json().catch(() => ({}));
            if (!res.ok || !body.data) {
                setNotice(body.message ?? "Gagal menyusun ulang. Coba lagi.");
                return;
            }
            change(() => body.data as ProjectData, true);
            setSelectedId(null);
            if (typeof body.backup_at === "string")
                setArrangementAt(body.backup_at);
            setNotice(
                "Skrip disusun ulang jadi slide teks. Susunan lama bisa dipulihkan dari panel Skrip.",
            );
        } catch {
            setNotice("Koneksi putus. Coba lagi.");
        } finally {
            setRebuilding(false);
        }
    };

    /** Kembalikan susunan sebelum terakhir kali disusun ulang. Bisa diurungkan. */
    const restoreArrangement = async () => {
        if (readOnly || rebuilding || !arrangementAt) return;
        if (
            !confirm(
                `Pulihkan susunan sebelum disusun ulang pada ${arrangementAt}? Susunan sekarang bisa dikembalikan dengan Urungkan.`,
            )
        )
            return;
        setRebuilding(true);
        try {
            const post = () =>
                fetch(`/studio/proyek/${project.id}/pulihkan-susunan`, {
                    method: "POST",
                    credentials: "same-origin",
                    headers: {
                        Accept: "application/json",
                        "X-CSRF-TOKEN": csrf(),
                        "X-Requested-With": "XMLHttpRequest",
                    },
                });
            let res = await post();
            if (res.status === 419 && (await refreshCsrf())) res = await post();
            const body = await res.json().catch(() => ({}));
            if (!res.ok || !body.data?.tracks) {
                setNotice(body.message ?? "Gagal memulihkan. Coba lagi.");
                return;
            }
            change(() => body.data as ProjectData, true);
            setSelectedId(null);
            setNotice(
                "Susunan lama dipulihkan. Tekan Urungkan bila ingin kembali.",
            );
        } catch {
            setNotice("Koneksi putus. Coba lagi.");
        } finally {
            setRebuilding(false);
        }
    };

    /** Latar warna bergerak di lapisan paling bawah, supaya tidak menutup video dan teks. */
    const addShape = () => {
        change((d) => {
            const at = timeRef.current;
            const tracks = [...d.tracks];
            let track =
                tracks.find(
                    (t) =>
                        t.kind === "visual" &&
                        t.name.startsWith("Latar") &&
                        !d.clips.some(
                            (c) =>
                                c.trackId === t.id &&
                                c.start < at + 3 &&
                                at < c.start + c.duration,
                        ),
                ) ?? null;
            if (!track) {
                track = {
                    id: uid(),
                    kind: "visual",
                    name: `Latar ${tracks.filter((t) => t.name.startsWith("Latar")).length + 1}`,
                    muted: false,
                    hidden: false,
                };
                const audio = tracks.findIndex((t) => t.kind === "audio");
                tracks.splice(audio >= 0 ? audio : tracks.length, 0, track);
            }
            const clip = baseClip({
                trackId: track.id,
                kind: "shape",
                start: at,
                duration: 3,
                color: "#1e3a8a",
                color2: "#0f172a",
            });
            setSelectedId(clip.id);
            patchLayout({ rightOpen: true });
            return { ...d, tracks, clips: [...d.clips, clip] };
        }, true);
    };

    const addTrack = (kind: Track["kind"]) =>
        change((d) => {
            const track: Track = {
                id: uid(),
                kind,
                name:
                    kind === "audio"
                        ? `Audio ${d.tracks.filter((t) => t.kind === "audio").length + 1}`
                        : `Lapisan ${d.tracks.filter((t) => t.kind === "visual").length + 1}`,
                muted: false,
                hidden: false,
            };
            return {
                ...d,
                tracks:
                    kind === "audio"
                        ? [...d.tracks, track]
                        : [track, ...d.tracks],
            };
        }, true);

    const splitSelected = useCallback(() => {
        const c = dataRef.current.clips.find(
            (x) => x.id === selectedRef.current,
        );
        const t = timeRef.current;
        if (!c || t <= c.start + 0.05 || t >= c.start + c.duration - 0.05) {
            setNotice(
                "Pilih klip dan taruh garis waktu di tengah klip untuk membelah.",
            );
            return;
        }
        const left = t - c.start;
        const [leftMarks, rightMarks] = splitClipMarks(c, left);
        const right: Clip = {
            ...c,
            ...rightMarks,
            id: uid(),
            start: t,
            duration: c.duration - left,
            offset:
                c.kind === "video" || c.kind === "audio"
                    ? c.offset + left * clipSpeed(c)
                    : c.offset,
            animIn: "none",
            transition: "none",
        };
        change(
            (d) => ({
                ...d,
                clips: d.clips.flatMap((x) =>
                    x.id === c.id
                        ? [
                              {
                                  ...x,
                                  ...leftMarks,
                                  duration: left,
                                  animOut: "none" as const,
                              },
                              right,
                          ]
                        : [x],
                ),
            }),
            true,
        );
        setSelectedId(right.id);
    }, [change]);

    const transitionAll = useCallback(
        (type: Transition, duration: number) => {
            const sel = dataRef.current.clips.find(
                (x) => x.id === selectedRef.current,
            );
            if (!sel) return;
            const joins = (d: ProjectData) =>
                new Set(
                    d.clips
                        .filter(
                            (c) =>
                                c.trackId === sel.trackId &&
                                transitionFrom(d, { ...c, transition: "fade" }),
                        )
                        .map((c) => c.id),
                );
            const count = joins(dataRef.current).size;
            change((d) => {
                const ids = joins(d);
                return {
                    ...d,
                    clips: d.clips.map((c) =>
                        ids.has(c.id)
                            ? {
                                  ...c,
                                  transition: type,
                                  transitionDuration: duration,
                              }
                            : c,
                    ),
                };
            }, true);
            setNotice(`Transisi dipakai di ${count} sambungan.`);
        },
        [change],
    );

    /**
     * Potong jeda diam di klip terpilih. Suara diukur di browser tanpa AI, bagian yang sunyi lebih dari
     * 0,6 detik dibuang, lalu potongan yang tersisa dirapatkan dan klip sesudahnya ikut bergeser.
     */
    const cutSilence = async () => {
        const c = dataRef.current.clips.find(
            (x) => x.id === selectedRef.current,
        );
        const file = c?.assetId ? files.current.get(c.assetId) : undefined;
        if (!c || (c.kind !== "video" && c.kind !== "audio") || !file) return;
        setAnalyzing("Mencari jeda diam");
        try {
            const speed = clipSpeed(c);
            const from = c.offset;
            const span = c.duration * speed;
            const db = await loudness(file, from, from + span);
            if (!db) {
                setNotice(
                    "Klip ini tidak punya suara, jadi tidak ada jeda yang bisa dipotong.",
                );
                return;
            }
            const PAD = 0.15;
            const kept = mergeRanges(
                voicedRanges(db, speechThreshold(db), 0.6).map(
                    ([a, b]): [number, number] => [
                        Math.max(0, a - PAD),
                        Math.min(span, b + PAD),
                    ],
                ),
                0,
            );
            const keptLength = kept.reduce((n, [a, b]) => n + (b - a), 0);
            if (kept.length === 0) {
                setNotice("Tidak ada suara bicara yang terdengar di klip ini.");
                return;
            }
            if ((span - keptLength) / speed < 0.3) {
                setNotice("Tidak ada jeda diam yang panjang di klip ini.");
                return;
            }
            const removed = c.duration - keptLength / speed;
            change((d) => {
                const now = d.clips.find((x) => x.id === c.id);
                // Klip diubah saat analisis berjalan: jangan timpa perubahan itu.
                if (
                    !now ||
                    now.start !== c.start ||
                    now.duration !== c.duration ||
                    now.offset !== c.offset
                )
                    return d;
                let cursor = c.start;
                const pieces: Clip[] = kept.map(([a, b], i) => {
                    const piece: Clip = {
                        ...c,
                        id: i === 0 ? c.id : uid(),
                        start: cursor,
                        duration: (b - a) / speed,
                        offset: from + a,
                        animIn: i === 0 ? c.animIn : "none",
                        animOut: i === kept.length - 1 ? c.animOut : "none",
                        transition: i === 0 ? c.transition : "none",
                        fadeIn: i === 0 ? c.fadeIn : 0,
                        fadeOut: i === kept.length - 1 ? c.fadeOut : 0,
                    };
                    cursor += piece.duration;
                    return piece;
                });
                const end = c.start + c.duration;
                return {
                    ...d,
                    clips: d.clips.flatMap((x) => {
                        if (x.id === c.id) return pieces;
                        if (x.trackId === c.trackId && x.start >= end - 0.05)
                            return [
                                { ...x, start: Math.max(0, x.start - removed) },
                            ];
                        return [x];
                    }),
                };
            }, true);
            const gaps =
                kept.length -
                1 +
                (kept[0][0] > 0.01 ? 1 : 0) +
                (span - kept[kept.length - 1][1] > 0.01 ? 1 : 0);
            setNotice(
                `${gaps} jeda diam dipotong. Video lebih pendek ${removed.toFixed(1)} detik. Tekan Ctrl+Z bila ingin membatalkan.`,
            );
        } catch {
            setNotice("Suara klip ini tidak bisa dibaca browser.");
        } finally {
            setAnalyzing(null);
        }
    };

    /**
     * Musik otomatis mengecil saat ada orang bicara, dari narasi atau suara video di lapisan lain.
     * Bagian bicara dicari di browser tanpa AI, lalu disimpan di klip musik.
     */
    const duckMusic = async (off = false) => {
        const music = dataRef.current.clips.find(
            (x) => x.id === selectedRef.current,
        );
        if (!music || music.kind !== "audio") return;
        if (off) {
            change(
                (d) => ({
                    ...d,
                    clips: d.clips.map((x) =>
                        x.id === music.id ? { ...x, duck: undefined } : x,
                    ),
                }),
                true,
            );
            return;
        }
        const d0 = dataRef.current;
        const mStart = music.start;
        const mEnd = music.start + music.duration;
        const voices = d0.clips.filter((v) => {
            const track = d0.tracks.find((t) => t.id === v.trackId);
            return (
                (v.kind === "video" || v.kind === "audio") &&
                v.id !== music.id &&
                v.trackId !== music.trackId &&
                v.volume > 0 &&
                track &&
                !track.muted &&
                !track.hidden &&
                v.assetId &&
                files.current.has(v.assetId) &&
                v.start < mEnd &&
                v.start + v.duration > mStart
            );
        });
        if (voices.length === 0) {
            setNotice(
                "Belum ada narasi atau video bersuara di lapisan lain yang berbarengan dengan musik ini.",
            );
            return;
        }
        setAnalyzing("Mencari bagian orang bicara");
        try {
            const ranges: [number, number][] = [];
            for (const v of voices) {
                const speed = clipSpeed(v);
                const db = await loudness(
                    files.current.get(v.assetId as string) as File,
                    v.offset,
                    v.offset + v.duration * speed,
                );
                if (!db) continue;
                for (const [a, b] of voicedRanges(db, speechThreshold(db), 0.4))
                    ranges.push([v.start + a / speed, v.start + b / speed]);
            }
            const duck = mergeRanges(ranges, 0.4)
                .map(([a, b]): [number, number] => [
                    Math.round(Math.max(a, mStart) * 100) / 100,
                    Math.round(Math.min(b, mEnd) * 100) / 100,
                ])
                .filter(([a, b]) => b > a)
                .slice(0, 400);
            if (duck.length === 0) {
                setNotice(
                    "Tidak ada suara bicara yang berbarengan dengan musik ini.",
                );
                return;
            }
            change(
                (d) => ({
                    ...d,
                    clips: d.clips.map((x) =>
                        x.id === music.id
                            ? { ...x, duck, duckLevel: x.duckLevel ?? 0.25 }
                            : x,
                    ),
                }),
                true,
            );
            setNotice(
                `Musik otomatis mengecil di ${duck.length} bagian saat ada orang bicara.`,
            );
        } catch {
            setNotice("Suara narasi atau video tidak bisa dibaca browser.");
        } finally {
            setAnalyzing(null);
        }
    };

    const copySelected = useCallback(() => {
        const c = dataRef.current.clips.find(
            (x) => x.id === selectedRef.current,
        );
        if (c) clipboard.current = c;
    }, []);

    const pasteClip = useCallback(() => {
        const src = clipboard.current;
        if (!src || readOnly) return;
        const t = timeRef.current;
        change((d) => {
            if (src.assetId && !d.assets.some((a) => a.id === src.assetId))
                return d;
            const tracks = [...d.tracks];
            const busy = (id: string) =>
                d.clips.some(
                    (c) =>
                        c.trackId === id &&
                        c.start < t + src.duration &&
                        t < c.start + c.duration,
                );
            let track = tracks.find((tr) => tr.id === src.trackId) ?? null;
            if (!track || busy(track.id)) {
                const kind: Track["kind"] =
                    src.kind === "audio" ? "audio" : "visual";
                track =
                    tracks.find((tr) => tr.kind === kind && !busy(tr.id)) ??
                    null;
                if (!track) {
                    track = {
                        id: uid(),
                        kind,
                        name:
                            kind === "audio"
                                ? `Audio ${tracks.filter((x) => x.kind === "audio").length + 1}`
                                : src.kind === "text"
                                  ? `Teks ${tracks.filter((x) => x.name.startsWith("Teks")).length + 1}`
                                  : `Video ${tracks.filter((x) => x.kind === "visual").length}`,
                        muted: false,
                        hidden: false,
                    };
                    if (kind === "audio") tracks.push(track);
                    else tracks.unshift(track);
                }
            }
            const clip: Clip = {
                ...src,
                id: uid(),
                trackId: track.id,
                start: t,
            };
            setSelectedId(clip.id);
            return { ...d, tracks, clips: [...d.clips, clip] };
        }, true);
    }, [change, readOnly]);

    const deleteSelected = useCallback(() => {
        const id = selectedRef.current;
        if (!id) return;
        change(
            (d) => ({ ...d, clips: d.clips.filter((c) => c.id !== id) }),
            true,
        );
        setSelectedId(null);
    }, [change]);

    const duplicateSelected = useCallback(() => {
        const c = dataRef.current.clips.find(
            (x) => x.id === selectedRef.current,
        );
        if (!c) return;
        const copy: Clip = { ...c, id: uid(), start: c.start + c.duration };
        change((d) => ({ ...d, clips: [...d.clips, copy] }), true);
        setSelectedId(copy.id);
    }, [change]);

    const patchSelected = (patch: Partial<Clip>, commit: boolean) => {
        const id = selectedRef.current;
        if (!id || readOnly) return;
        if (!commit) {
            if (!liveOpen.current) {
                checkpoint();
                liveOpen.current = true;
            }
            setData((d) => ({
                ...d,
                clips: d.clips.map((c) =>
                    c.id === id ? patchClip(c, patch, timeRef.current) : c,
                ),
            }));
            return;
        }
        if (Object.keys(patch).length === 0) {
            liveOpen.current = false;
            return;
        }
        liveOpen.current = false;
        change(
            (d) => ({
                ...d,
                clips: d.clips.map((c) =>
                    c.id === id ? patchClip(c, patch, timeRef.current) : c,
                ),
            }),
            true,
        );
    };

    /** Keyframe klip terpilih. Nilai yang tampil di panel ikut nilai pada titik garis waktu. */
    const keyframeAction = (
        action: "add" | "remove" | "clear" | "seek",
        t?: number,
    ) => {
        const c = dataRef.current.clips.find(
            (x) => x.id === selectedRef.current,
        );
        if (!c || readOnly) return;
        if (action === "seek") {
            if (t === undefined) return;
            seek(c.start + t);
            change(
                (d) => ({
                    ...d,
                    clips: d.clips.map((x) =>
                        x.id === c.id ? { ...x, ...keyframeAt(x, t) } : x,
                    ),
                }),
                false,
            );
            return;
        }
        if (action === "clear") {
            const now = keyframeAt(c, timeRef.current - c.start);
            change(
                (d) => ({
                    ...d,
                    clips: d.clips.map((x) =>
                        x.id === c.id
                            ? { ...x, ...now, keyframes: undefined }
                            : x,
                    ),
                }),
                true,
            );
            return;
        }
        if (action === "remove") {
            change(
                (d) => ({
                    ...d,
                    clips: d.clips.map((x) => {
                        if (x.id !== c.id) return x;
                        const rest = (x.keyframes ?? []).filter(
                            (k) => Math.abs(k.t - (t ?? -1)) > 0.001,
                        );
                        return {
                            ...x,
                            keyframes: rest.length ? rest : undefined,
                        };
                    }),
                }),
                true,
            );
            return;
        }
        const local = timeRef.current - c.start;
        if (local < 0 || local > c.duration) {
            setNotice("Taruh garis waktu di dalam klip ini dulu.");
            return;
        }
        const at = Math.round(local * 100) / 100;
        const values = keyframeAt(c, at);
        change(
            (d) => ({
                ...d,
                clips: d.clips.map((x) =>
                    x.id === c.id
                        ? {
                              ...x,
                              ...values,
                              keyframes: [
                                  ...(x.keyframes ?? []).filter(
                                      (k) => Math.abs(k.t - at) > 0.04,
                                  ),
                                  { t: at, ...values },
                              ].sort((a, b) => a.t - b.t),
                          }
                        : x,
                ),
            }),
            true,
        );
        setNotice(
            (c.keyframes?.length ?? 0) === 0
                ? "Keyframe pertama dipasang. Geser garis waktu, lalu ubah posisi atau ukuran klip untuk membuat gerakan."
                : "Keyframe ditambah di garis waktu.",
        );
    };

    /** Tanda ketukan musik dari suara file di laptop ini, tanpa AI. */
    const detectBeats = async (off = false) => {
        const music = dataRef.current.clips.find(
            (x) => x.id === selectedRef.current,
        );
        if (!music || music.kind !== "audio" || readOnly) return;
        if (off) {
            change(
                (d) => ({
                    ...d,
                    clips: d.clips.map((x) =>
                        x.id === music.id ? { ...x, beats: undefined } : x,
                    ),
                }),
                true,
            );
            return;
        }
        const file = music.assetId ? files.current.get(music.assetId) : null;
        if (!file) {
            setNotice("File musik ini belum ada di laptop ini.");
            return;
        }
        setAnalyzing("Mencari ketukan musik");
        try {
            const speed = clipSpeed(music);
            const db = await loudness(
                file,
                music.offset,
                music.offset + music.duration * speed,
                BEAT_STEP,
            );
            if (!db) {
                setNotice("File ini tidak punya suara.");
                return;
            }
            const { beats, bpm } = beatTimes(db);
            const local = beats
                .map((b) => Math.round((b / speed) * 1000) / 1000)
                .filter((b) => b > 0.05 && b < music.duration - 0.05)
                .slice(0, 800);
            if (local.length < 2) {
                setNotice(
                    "Ketukan tidak terbaca jelas di musik ini. Coba musik dengan irama yang lebih tegas.",
                );
                return;
            }
            change(
                (d) => ({
                    ...d,
                    clips: d.clips.map((x) =>
                        x.id === music.id ? { ...x, beats: local } : x,
                    ),
                }),
                true,
            );
            setNotice(
                `${local.length} ketukan ditandai${bpm ? `, sekitar ${Math.round(bpm * speed)} BPM` : ""}. Klip yang digeser kini menempel ke tanda kuning.`,
            );
        } catch {
            setNotice("Gagal membaca suara musik ini.");
        } finally {
            setAnalyzing(null);
        }
    };

    /**
     * Rapikan foto, video, dan latar di satu lapisan supaya berganti tepat di ketukan musik.
     * Klip disusun berurutan tanpa celah, dan video tidak dibuat lebih panjang dari filenya.
     */
    const alignToBeats = () => {
        const d0 = dataRef.current;
        const picked = d0.clips.find((x) => x.id === selectedRef.current);
        const music =
            picked?.kind === "audio" && picked.beats?.length
                ? picked
                : d0.clips.find((x) => x.kind === "audio" && x.beats?.length);
        if (!music?.beats?.length) {
            setNotice("Tandai ketukan di klip musik dulu.");
            return;
        }
        const beats = music.beats.map((b) => music.start + b);
        const lane = d0.tracks
            .filter((t) => t.kind === "visual" && !t.hidden)
            .map((t) => ({
                t,
                clips: d0.clips
                    .filter(
                        (c) =>
                            c.trackId === t.id &&
                            (c.kind === "image" ||
                                c.kind === "video" ||
                                c.kind === "shape"),
                    )
                    .sort((a, b) => a.start - b.start),
            }))
            .filter((x) => x.clips.length >= 2)
            .sort((a, b) => b.clips.length - a.clips.length)[0];
        if (!lane) {
            setNotice(
                "Butuh minimal dua foto atau video berurutan di satu lapisan.",
            );
            return;
        }
        const updates = new Map<string, { start: number; duration: number }>();
        let cursor = lane.clips[0].start;
        for (const c of lane.clips) {
            const asset = d0.assets.find((a) => a.id === c.assetId);
            const cap =
                c.kind === "video" && asset
                    ? Math.max(0.3, (asset.duration - c.offset) / clipSpeed(c))
                    : Infinity;
            const want = cursor + Math.min(c.duration, cap);
            const options = beats.filter(
                (b) => b - cursor >= 0.4 && b - cursor <= cap,
            );
            const end = options.length
                ? options.reduce((p, b) =>
                      Math.abs(b - want) < Math.abs(p - want) ? b : p,
                  )
                : want;
            updates.set(c.id, {
                start: Math.round(cursor * 1000) / 1000,
                duration: Math.round((end - cursor) * 1000) / 1000,
            });
            cursor = end;
        }
        change(
            (d) => ({
                ...d,
                clips: d.clips.map((x) =>
                    updates.has(x.id) ? { ...x, ...updates.get(x.id) } : x,
                ),
            }),
            true,
        );
        setNotice(
            `${updates.size} klip di lapisan ${lane.t.name} kini berganti pas di ketukan musik.`,
        );
    };

    /** Perbaikan sekali klik dari panel Cek. */
    const fixReview = async (id: FixId, at?: number) => {
        const selectMusic = () => {
            const music = dataRef.current.clips.find((x) => x.kind === "audio");
            if (!music) return false;
            setSelectedId(music.id);
            selectedRef.current = music.id;
            return true;
        };
        const openTab = (tab: SideTab) => {
            setSideTab(tab);
            patchLayout({ leftOpen: true });
        };
        switch (id) {
            case "seek":
                if (at !== undefined) seek(at);
                return;
            case "skrip":
            case "media":
            case "audio":
                openTab(id);
                return;
            case "hook":
                seek(0);
                addText({
                    text: meta?.hook || "Tulis hook yang bikin penasaran",
                    y: 0.3,
                    animIn: "pop",
                    reveal: "word",
                    color2: "#ffd54a",
                });
                return;
            case "cta":
                seek(Math.max(0, projectDuration(dataRef.current) - 3));
                addText({
                    text: meta?.cta || "Cek keranjang kuning",
                    y: 0.72,
                    textStyle: "box",
                    boxColor: "#111827",
                    color: "#ffd54a",
                    animIn: "pop",
                    motion: "pulse",
                });
                return;
            case "safe":
                change(
                    (d) => ({
                        ...d,
                        clips: d.clips.map((x) =>
                            x.kind === "text" && (x.y > 0.84 || x.y < 0.08)
                                ? { ...x, y: x.y > 0.84 ? 0.78 : 0.12 }
                                : x,
                        ),
                    }),
                    true,
                );
                setNotice("Teks dipindah ke area aman TikTok dan Reels.");
                return;
            case "motion": {
                let n = 0;
                change(
                    (d) => ({
                        ...d,
                        clips: d.clips.map((x) => {
                            if (
                                x.kind !== "image" ||
                                (x.motion && x.motion !== "none") ||
                                x.keyframes?.length
                            )
                                return x;
                            n++;
                            return {
                                ...x,
                                motion: n % 2 ? "zoom-in" : "zoom-out",
                            };
                        }),
                    }),
                    true,
                );
                setNotice("Foto diam kini bergerak zoom pelan.");
                return;
            }
            case "reveal":
                change(
                    (d) => ({
                        ...d,
                        clips: d.clips.map((x) =>
                            x.kind === "text" &&
                            x.reveal !== "word" &&
                            (x.text ?? "").length > 15
                                ? {
                                      ...x,
                                      reveal: "word",
                                      color2: x.color2 ?? "#ffd54a",
                                  }
                                : x,
                        ),
                    }),
                    true,
                );
                setNotice("Teks kini muncul kata demi kata.");
                return;
            case "transisi":
                change(
                    (d) => ({
                        ...d,
                        clips: d.clips.map((x) =>
                            (!x.transition || x.transition === "none") &&
                            transitionFrom(d, { ...x, transition: "fade" })
                                ? {
                                      ...x,
                                      transition: "fade",
                                      transitionDuration: 0.4,
                                  }
                                : x,
                        ),
                    }),
                    true,
                );
                setNotice("Sambungan klip kini memakai transisi memudar.");
                return;
            case "duck":
                if (selectMusic()) await duckMusic();
                return;
            case "beats":
                if (selectMusic()) await detectBeats();
                return;
            case "align":
                alignToBeats();
                return;
        }
    };

    /**
     * Ubah kecepatan klip terpilih. Bagian file yang dipakai tetap sama, jadi panjang klip menyesuaikan,
     * dan klip sesudahnya di lapisan yang sama ikut bergeser supaya tidak ada celah hitam atau tumpukan.
     */
    const speedSelected = (value: number, commit: boolean) => {
        const id = selectedRef.current;
        if (!id || readOnly) return;
        const update = (d: ProjectData): ProjectData => {
            const c = d.clips.find((x) => x.id === id);
            if (!c || (c.kind !== "video" && c.kind !== "audio")) return d;
            const next = Math.min(SPEED_MAX, Math.max(SPEED_MIN, value));
            const duration = Math.max(0.1, (c.duration * clipSpeed(c)) / next);
            const end = c.start + c.duration;
            const delta = duration - c.duration;
            return {
                ...d,
                clips: d.clips.map((x) => {
                    if (x.id === id) return { ...x, speed: next, duration };
                    if (x.trackId === c.trackId && x.start >= end - 0.05)
                        return { ...x, start: Math.max(0, x.start + delta) };
                    return x;
                }),
            };
        };
        if (!commit) {
            if (!liveOpen.current) {
                checkpoint();
                liveOpen.current = true;
            }
            setData(update);
            return;
        }
        liveOpen.current = false;
        change(update, true);
    };

    const fitTimeline = useCallback(() => {
        const total = projectDuration(dataRef.current);
        const view = timelineScroll.current?.clientWidth ?? 0;
        if (total <= 0 || view <= HEAD) return;
        setPps(
            Math.min(
                PPS_MAX,
                Math.max(PPS_MIN, (view - HEAD - 32) / Math.max(total, 1)),
            ),
        );
        if (timelineScroll.current) timelineScroll.current.scrollLeft = 0;
    }, []);

    // Pintasan keyboard.
    useEffect(() => {
        const onKey = (e: KeyboardEvent) => {
            const target = e.target as HTMLElement;
            const tag = target?.tagName;
            const range =
                tag === "INPUT" &&
                (target as HTMLInputElement).type === "range";
            if (
                (tag === "INPUT" && !range) ||
                tag === "TEXTAREA" ||
                tag === "SELECT" ||
                // Panah menggeser nilai bila penggeser sedang dipakai.
                (range && e.key.startsWith("Arrow")) ||
                document.querySelector('[role="dialog"]')
            )
                return;
            const ctrl = e.ctrlKey || e.metaKey;
            if (e.code === "Space") {
                e.preventDefault();
                if (playingRef.current) stop();
                else play();
            } else if (!ctrl && e.shiftKey && e.key.toLowerCase() === "z") {
                fitTimeline();
            } else if (!ctrl && e.key.toLowerCase() === "n") {
                setSnapping((v) => !v);
            } else if (!ctrl && !e.altKey && e.key.toLowerCase() === "f") {
                toggleFullscreen();
            } else if (e.key === "Escape") {
                setSelectedId(null);
            } else if (ctrl && e.key.toLowerCase() === "k") {
                e.preventDefault();
                setMenu(null);
                setPalette(true);
            } else if (ctrl && e.key.toLowerCase() === "z") {
                e.preventDefault();
                if (e.shiftKey) redo();
                else undo();
            } else if (ctrl && e.key.toLowerCase() === "y") {
                e.preventDefault();
                redo();
            } else if (ctrl && e.key.toLowerCase() === "d") {
                e.preventDefault();
                duplicateSelected();
            } else if (ctrl && e.key.toLowerCase() === "c") {
                copySelected();
            } else if (ctrl && e.key.toLowerCase() === "v") {
                e.preventDefault();
                pasteClip();
            } else if (!ctrl && e.key.toLowerCase() === "s") {
                splitSelected();
            } else if (e.key === "Delete") {
                deleteSelected();
            } else if (e.key === "ArrowLeft") {
                seek(timeRef.current - (e.shiftKey ? 1 : 1 / FPS));
            } else if (e.key === "ArrowRight") {
                seek(timeRef.current + (e.shiftKey ? 1 : 1 / FPS));
            }
        };
        window.addEventListener("keydown", onKey);
        return () => window.removeEventListener("keydown", onKey);
    }, [
        copySelected,
        pasteClip,
        play,
        stop,
        undo,
        redo,
        splitSelected,
        deleteSelected,
        duplicateSelected,
        seek,
        fitTimeline,
        toggleFullscreen,
    ]);

    // Klik dan geser langsung di layar pratinjau.
    const onCanvasDown = (e: ReactPointerEvent<HTMLCanvasElement>) => {
        const rect = e.currentTarget.getBoundingClientRect();
        const px = ((e.clientX - rect.left) / rect.width) * W;
        const py = ((e.clientY - rect.top) / rect.height) * H;
        const hit = [...boxes.current]
            .reverse()
            .find(
                (b) =>
                    px >= b.x &&
                    px <= b.x + b.w &&
                    py >= b.y &&
                    py <= b.y + b.h,
            );
        setSelectedId(hit?.clipId ?? null);
        selectedRef.current = hit?.clipId ?? null;
        if (!hit || readOnly || e.button !== 0) return;
        const raw = dataRef.current.clips.find((c) => c.id === hit.clipId);
        if (!raw) return;
        const clip = clipAtTime(raw, timeRef.current);
        const startX = e.clientX;
        const startY = e.clientY;
        trackPointer((ev) => {
            let x = clip.x + (ev.clientX - startX) / rect.width;
            let y = clip.y + (ev.clientY - startY) / rect.height;
            // Menempel ke tengah layar bila sudah dekat. Tahan Alt untuk mematikan sementara.
            const nearX = !ev.altKey && Math.abs(x - 0.5) * rect.width < 7;
            const nearY = !ev.altKey && Math.abs(y - 0.5) * rect.height < 7;
            if (nearX) x = 0.5;
            if (nearY) y = 0.5;
            setGuides({ x: nearX, y: nearY });
            return { x, y };
        });
    };

    /** Ikuti penunjuk dan ubah klip terpilih. Titik batal dibuat saat gerakan pertama, bukan saat klik. */
    const trackPointer = (fn: (ev: PointerEvent) => Partial<Clip>) => {
        const id = selectedRef.current;
        let moved = false;
        const move = (ev: PointerEvent) => {
            if (!moved) {
                moved = true;
                checkpoint();
            }
            const patch = fn(ev);
            setData((d) => ({
                ...d,
                clips: d.clips.map((c) =>
                    c.id === id ? patchClip(c, patch, timeRef.current) : c,
                ),
            }));
        };
        const up = () => {
            setGuides({ x: false, y: false });
            window.removeEventListener("pointermove", move);
            window.removeEventListener("pointerup", up);
        };
        window.addEventListener("pointermove", move);
        window.addEventListener("pointerup", up);
    };

    /** Tarik sudut kotak untuk ukuran, tarik gagang atas untuk memutar. */
    const onHandleDown = (e: ReactPointerEvent, mode: "scale" | "rotate") => {
        e.preventDefault();
        e.stopPropagation();
        const raw = dataRef.current.clips.find(
            (c) => c.id === selectedRef.current,
        );
        const rect = overlayRef.current?.getBoundingClientRect();
        if (!raw || !rect || readOnly) return;
        const clip = clipAtTime(raw, timeRef.current);
        const cx = rect.left + rect.width / 2;
        const cy = rect.top + rect.height / 2;
        const dist = (x: number, y: number) => Math.hypot(x - cx, y - cy);
        const angle = (x: number, y: number) =>
            (Math.atan2(y - cy, x - cx) * 180) / Math.PI;
        const d0 = Math.max(1, dist(e.clientX, e.clientY));
        const a0 = angle(e.clientX, e.clientY);
        trackPointer((ev) => {
            if (mode === "scale") {
                const scale = (clip.scale * dist(ev.clientX, ev.clientY)) / d0;
                return {
                    scale:
                        Math.round(Math.min(4, Math.max(0.1, scale)) * 100) /
                        100,
                };
            }
            let r = clip.rotation + angle(ev.clientX, ev.clientY) - a0;
            r = ((((r + 180) % 360) + 360) % 360) - 180;
            const right = Math.round(r / 90) * 90;
            if (ev.shiftKey) r = Math.round(r / 15) * 15;
            else if (Math.abs(r - right) < 4) r = right;
            return { rotation: Math.round(r) };
        });
    };

    const startExport = async () => {
        stop();
        leaveFullscreen();
        if (missing.size > 0) {
            setNotice(
                "Ada file yang belum ada di laptop ini. Sambungkan ulang file bertanda merah dulu.",
            );
            return;
        }
        const info = await storageInfo();
        const needed = duration * 2 * 1024 * 1024;
        if (info && info.free < needed) {
            setNotice(
                `Ruang penyimpanan tidak cukup untuk ekspor. Butuh sekitar ${formatBytes(needed)}, sisa ${formatBytes(info.free)}.`,
            );
            return;
        }
        cancelExport.current = false;
        if (result) URL.revokeObjectURL(result);
        resultBlob.current = null;
        setResult(null);
        setExporting({ p: 0, label: "Menyiapkan" });
        exportingRef.current = true;
        try {
            const fileHandle = await exportFileHandle(project.id).catch(
                () => undefined,
            );
            // Mesin ekspor MP4 baru dimuat saat tombol Ekspor ditekan, jadi editor terbuka lebih cepat.
            const { exportMp4 } = await import("@/studio/editor/export");
            const blob = await exportMp4({
                fileHandle,
                data: dataRef.current,
                width: W,
                height: H,
                fps: FPS,
                files: files.current,
                images: images.current,
                onProgress: (p, label) => setExporting({ p, label }),
                isCanceled: () => cancelExport.current,
            });
            resultBlob.current = blob;
            setResult(URL.createObjectURL(blob));
            setExporting(null);
        } catch (e) {
            setExporting(null);
            setNotice(e instanceof Error ? e.message : "Ekspor gagal.");
        } finally {
            exportingRef.current = false;
        }
    };

    // Panel kanan tidak bergantung pada waktu putar, jadi tidak digambar ulang di setiap frame.
    const inspector = useMemo(
        () => (
            <Inspector
                data={data}
                clip={selected}
                readOnly={readOnly}
                format={`${project.aspect} · ${W} × ${H}`}
                onPatch={patchSelected}
                onSpeed={speedSelected}
                analyzing={analyzing}
                onCutSilence={() => void cutSilence()}
                onDuck={(off) => void duckMusic(off)}
                onTransitionAll={transitionAll}
                onKeyframe={keyframeAction}
                onBeats={(off) => void detectBeats(off)}
                onAlignBeats={alignToBeats}
                onShortcuts={() => setShortcuts(true)}
                focusText={!!selected && selected.id === focusTextId}
            />
        ),
        // eslint-disable-next-line react-hooks/exhaustive-deps
        [data, selected, readOnly, analyzing, focusTextId],
    );

    // Pemeriksaan siap tayang ikut berubah setiap kali proyek diedit.
    const review = useMemo(
        () =>
            reviewProject(
                data,
                meta,
                projectDuration(data),
                H > W,
                missing.size,
                filledScenes.size,
            ),
        [data, meta, missing, filledScenes, W, H],
    );

    const rail: { key: SideTab; label: string; icon: typeof Images }[] = [
        ...(meta
            ? [{ key: "skrip" as const, label: "Skrip", icon: FileText }]
            : []),
        { key: "media", label: "Media", icon: Images },
        { key: "produk", label: "Produk", icon: Boxes },
        { key: "teks", label: "Teks", icon: Type },
        { key: "audio", label: "Audio", icon: AudioLines },
        { key: "cek", label: "Cek", icon: ClipboardCheck },
    ];

    const assetProps = {
        assets: data.assets,
        visuals,
        missing,
        readOnly,
        onImport: (list: File[]) => void importFiles(list),
        onAdd: (a: Asset) => addAssetClip(a),
        onRemove: (a: Asset) => void removeAsset(a),
        onRelink: (a: Asset, file: File) => void relink(a, file),
    };

    // Ukuran layar pratinjau: sisakan tepi supaya gagang di sudut tetap terjangkau.
    const EDGE = 28;
    const fitScale = Math.max(
        0.05,
        Math.min((stage.w - EDGE * 2) / W, (stage.h - EDGE * 2) / H),
    );
    const viewScale = zoom === "fit" ? fitScale : zoom;
    const bottomMax = Math.max(180, Math.round(windowH * 0.55));
    const bottomH = Math.min(layout.bottom, bottomMax);

    const closeMenu = useCallback(() => setMenu(null), []);
    const noClip = !selected || readOnly;
    const openTab = (key: SideTab) => {
        setSideTab(key);
        patchLayout({ leftOpen: true });
    };
    const commands: Command[] = palette
        ? [
              {
                  id: "putar",
                  group: "Putar",
                  label: playing ? "Jeda" : "Putar",
                  hint: "Spasi",
                  icon: playing ? Pause : Play,
                  run: () => (playingRef.current ? stop() : play()),
              },
              {
                  id: "awal",
                  group: "Putar",
                  label: "Ke awal video",
                  icon: SkipBack,
                  run: () => seek(0),
              },
              {
                  id: "akhir",
                  group: "Putar",
                  label: "Ke akhir video",
                  icon: SkipForward,
                  run: () => seek(duration),
              },
              {
                  id: "penuh",
                  group: "Putar",
                  label: fullscreen
                      ? "Keluar dari layar penuh"
                      : "Pratinjau layar penuh",
                  hint: "F",
                  icon: Maximize2,
                  keywords: "fullscreen",
                  run: toggleFullscreen,
              },
              {
                  id: "belah",
                  group: "Edit klip",
                  label: "Belah klip di garis waktu",
                  hint: "S",
                  icon: Scissors,
                  keywords: "potong split",
                  disabled: noClip,
                  run: splitSelected,
              },
              {
                  id: "ganda",
                  group: "Edit klip",
                  label: "Gandakan klip",
                  hint: "Ctrl+D",
                  icon: Copy,
                  keywords: "duplikat",
                  disabled: noClip,
                  run: duplicateSelected,
              },
              {
                  id: "salin",
                  group: "Edit klip",
                  label: "Salin klip",
                  hint: "Ctrl+C",
                  icon: Copy,
                  keywords: "copy",
                  disabled: !selected,
                  run: copySelected,
              },
              {
                  id: "tempel",
                  group: "Edit klip",
                  label: "Tempel di garis waktu",
                  hint: "Ctrl+V",
                  icon: Copy,
                  keywords: "paste",
                  disabled: readOnly,
                  run: pasteClip,
              },
              {
                  id: "atur",
                  group: "Edit klip",
                  label: "Atur klip terpilih",
                  icon: SlidersHorizontal,
                  keywords: "pengaturan inspector",
                  disabled: !selected,
                  run: () => patchLayout({ rightOpen: true }),
              },
              {
                  id: "hapus",
                  group: "Edit klip",
                  label: "Hapus klip",
                  hint: "Delete",
                  icon: Trash2,
                  danger: true,
                  disabled: noClip,
                  run: deleteSelected,
              },
              {
                  id: "batal",
                  group: "Edit klip",
                  label: "Batalkan langkah terakhir",
                  hint: "Ctrl+Z",
                  icon: Undo2,
                  keywords: "undo",
                  disabled: readOnly || past.current.length === 0,
                  run: undo,
              },
              {
                  id: "ulang",
                  group: "Edit klip",
                  label: "Ulangi langkah",
                  hint: "Ctrl+Y",
                  icon: Redo2,
                  keywords: "redo",
                  disabled: readOnly || future.current.length === 0,
                  run: redo,
              },
              {
                  id: "teks",
                  group: "Tambah",
                  label: "Tambah teks",
                  icon: Type,
                  keywords: "judul tulisan",
                  disabled: readOnly,
                  run: () => addText(),
              },
              {
                  id: "latar",
                  group: "Tambah",
                  label: "Tambah latar warna bergerak",
                  icon: Palette,
                  keywords: "background",
                  disabled: readOnly,
                  run: addShape,
              },
              {
                  id: "lapis-gambar",
                  group: "Tambah",
                  label: "Tambah lapisan gambar",
                  icon: Layers,
                  keywords: "track",
                  disabled: readOnly,
                  run: () => addTrack("visual"),
              },
              {
                  id: "lapis-audio",
                  group: "Tambah",
                  label: "Tambah lapisan audio",
                  icon: AudioLines,
                  keywords: "track musik",
                  disabled: readOnly,
                  run: () => addTrack("audio"),
              },
              ...rail.map((r) => ({
                  id: `tab-${r.key}`,
                  group: "Panel",
                  label: `Buka panel ${r.label}`,
                  icon: r.icon,
                  run: () => openTab(r.key),
              })),
              {
                  id: "kiri",
                  group: "Panel",
                  label: layout.leftOpen
                      ? "Tutup panel kiri"
                      : "Buka panel kiri",
                  icon: PanelLeft,
                  run: () => patchLayout({ leftOpen: !layout.leftOpen }),
              },
              {
                  id: "bawah",
                  group: "Panel",
                  label: layout.bottomOpen
                      ? "Sembunyikan timeline"
                      : "Tampilkan timeline",
                  icon: PanelBottom,
                  run: () => patchLayout({ bottomOpen: !layout.bottomOpen }),
              },
              {
                  id: "kanan",
                  group: "Panel",
                  label: layout.rightOpen
                      ? "Matikan panel pengaturan"
                      : "Nyalakan panel pengaturan",
                  icon: PanelRight,
                  run: () => patchLayout({ rightOpen: !layout.rightOpen }),
              },
              {
                  id: "magnet",
                  group: "Tampilan",
                  label: snapping ? "Matikan magnet" : "Nyalakan magnet",
                  hint: "N",
                  icon: Magnet,
                  run: () => setSnapping((v) => !v),
              },
              {
                  id: "pas",
                  group: "Tampilan",
                  label: "Paskan seluruh video di timeline",
                  hint: "Shift+Z",
                  icon: MoveHorizontal,
                  disabled: duration <= 0,
                  run: fitTimeline,
              },
              ...(H > W
                  ? [
                        {
                            id: "aman",
                            group: "Tampilan",
                            label: safeZone
                                ? "Sembunyikan garis aman"
                                : "Tampilkan garis aman TikTok dan Reels",
                            icon: Smartphone,
                            run: () => setSafeZone((v) => !v),
                        },
                    ]
                  : []),
              {
                  id: "zoom-pas",
                  group: "Tampilan",
                  label: "Pratinjau pas layar",
                  icon: Search,
                  keywords: "zoom",
                  run: () => setZoom("fit"),
              },
              {
                  id: "ekspor",
                  group: "Proyek",
                  label: "Ekspor MP4",
                  icon: Download,
                  keywords: "unduh export render",
                  disabled: duration <= 0 || !supported || !!exporting,
                  run: () => void startExport(),
              },
              {
                  id: "pintasan",
                  group: "Proyek",
                  label: "Lihat pintasan keyboard",
                  icon: Keyboard,
                  run: () => {
                      leaveFullscreen();
                      setShortcuts(true);
                  },
              },
              {
                  id: "tur",
                  group: "Proyek",
                  label: "Ulangi tur singkat",
                  icon: Info,
                  keywords: "bantuan panduan",
                  run: () => {
                      leaveFullscreen();
                      setTour(true);
                  },
              },
              {
                  id: "kembali",
                  group: "Proyek",
                  label: "Kembali ke daftar proyek",
                  icon: ArrowLeft,
                  run: () => router.visit("/studio/proyek"),
              },
          ]
        : [];
    const menuItems: MenuItem[] = selected
        ? [
              {
                  label: "Atur klip",
                  icon: SlidersHorizontal,
                  run: () => patchLayout({ rightOpen: true }),
              },
              "pemisah",
              {
                  label: "Belah",
                  hint: "S",
                  icon: Scissors,
                  disabled: readOnly,
                  run: splitSelected,
              },
              {
                  label: "Gandakan",
                  hint: "Ctrl+D",
                  icon: Copy,
                  disabled: readOnly,
                  run: duplicateSelected,
              },
              { label: "Salin", hint: "Ctrl+C", icon: Copy, run: copySelected },
              {
                  label: "Tempel",
                  hint: "Ctrl+V",
                  icon: Copy,
                  disabled: readOnly,
                  run: pasteClip,
              },
              "pemisah",
              {
                  label: "Hapus",
                  hint: "Delete",
                  icon: Trash2,
                  danger: true,
                  disabled: readOnly,
                  run: deleteSelected,
              },
          ]
        : [
              {
                  label: "Tempel",
                  hint: "Ctrl+V",
                  icon: Copy,
                  disabled: readOnly,
                  run: pasteClip,
              },
              {
                  label: "Tambah teks",
                  icon: Type,
                  disabled: readOnly,
                  run: () => addText(),
              },
              {
                  label: "Tambah latar warna",
                  icon: Palette,
                  disabled: readOnly,
                  run: addShape,
              },
              "pemisah",
              {
                  label: "Cari perintah",
                  hint: "Ctrl+K",
                  icon: Search,
                  run: () => setPalette(true),
              },
          ];
    const quickBtn =
        "flex h-7 items-center justify-center gap-1 rounded-md px-1.5 text-white/85 hover:bg-panel-3 hover:text-white";

    const saved = saveState.startsWith("Tersimpan");
    const saving = saveState.startsWith("Menyimpan");

    return (
        <div className="flex h-full flex-col overflow-hidden bg-ink">
            <Head title={title} />
            <header className="flex h-12 shrink-0 items-center gap-2 border-b border-line bg-panel px-2">
                <Link
                    href="/studio/proyek"
                    aria-label="Kembali ke daftar proyek"
                    title="Kembali ke daftar proyek"
                    className="flex h-8 w-8 items-center justify-center rounded-md text-muted hover:bg-panel-3 hover:text-white"
                >
                    <ArrowLeft className="h-4 w-4" />
                </Link>
                <a
                    href={home}
                    title="Kembali ke Dasbor CRM"
                    aria-label="Kembali ke Dasbor CRM"
                    className="hidden h-7 shrink-0 items-center rounded-md border border-line-2 px-2 text-[11px] font-medium text-muted transition-colors hover:border-white/25 hover:text-white sm:inline-flex"
                >
                    CRM
                </a>
                <input
                    value={title}
                    readOnly={readOnly}
                    onChange={(e) => setTitle(e.target.value)}
                    onKeyDown={(e) =>
                        e.key === "Enter" && e.currentTarget.blur()
                    }
                    title="Nama proyek. Bukan teks yang tampil di video."
                    aria-label="Nama proyek"
                    placeholder="Nama proyek"
                    className="max-w-sm min-w-24 truncate rounded-md border border-transparent bg-transparent px-2 py-1 text-sm font-semibold outline-none [field-sizing:content] hover:border-line-2 focus:border-brand"
                />
                <span
                    role="status"
                    className="flex min-w-0 items-center gap-1.5 text-xs text-muted"
                >
                    {readOnly ? (
                        "Hanya lihat"
                    ) : (
                        <>
                            {saved ? (
                                <CircleCheck className="h-3.5 w-3.5 shrink-0 text-emerald-400" />
                            ) : saving ? (
                                <LoaderCircle className="h-3.5 w-3.5 shrink-0 animate-spin" />
                            ) : (
                                <CircleAlert className="h-3.5 w-3.5 shrink-0 text-red-400" />
                            )}
                            <span className="truncate">{saveState}</span>
                            {mediaSync ? (
                                <span
                                    title={mediaSync.name}
                                    className="hidden shrink-0 text-brand xl:inline"
                                >
                                    · Media ke server {mediaSync.pct}%
                                </span>
                            ) : null}
                        </>
                    )}
                </span>
                {project.created_by_name ? (
                    <span
                        title={`Dibuat oleh ${project.created_by_name}${project.created_by_role ? ` (${project.created_by_role})` : ""}`}
                        className="hidden items-center gap-1 rounded-md border border-line bg-panel-2 px-2 py-0.5 text-[11px] text-muted lg:inline-flex"
                    >
                        <UserRound className="h-3 w-3 text-brand" />
                        <span className="max-w-32 truncate text-white/90">
                            {project.created_by_name}
                        </span>
                    </span>
                ) : null}
                <button
                    type="button"
                    onClick={() => setHistoryOpen(true)}
                    title="Lihat pembuat dan riwayat perubahan proyek"
                    className="inline-flex h-7 shrink-0 items-center gap-1 rounded-md border border-line-2 bg-panel-2 px-2 text-[11px] font-medium text-white/90 transition-colors hover:border-brand/60 hover:text-brand"
                >
                    <History className="h-3.5 w-3.5" />
                    <span className="hidden sm:inline">Riwayat</span>
                </button>
                <div
                    data-tur="aksi"
                    className="ml-auto flex shrink-0 items-center"
                >
                    <button
                        type="button"
                        onClick={() => setPalette(true)}
                        title="Cari dan jalankan perintah"
                        className="mr-2 hidden h-8 items-center gap-2 rounded-md border border-line-2 bg-panel-2 pr-1.5 pl-2.5 text-xs text-muted hover:border-line-2 hover:text-white lg:flex"
                    >
                        <Search className="h-3.5 w-3.5" /> Cari perintah
                        <kbd className="rounded border border-line-2 bg-panel px-1 py-px font-sans text-[10px]">
                            Ctrl K
                        </kbd>
                    </button>
                    <IconButton
                        label="Batal, Ctrl+Z"
                        onClick={undo}
                        disabled={past.current.length === 0 || readOnly}
                    >
                        <Undo2 className="h-4 w-4" />
                    </IconButton>
                    <IconButton
                        label="Ulangi, Ctrl+Y"
                        onClick={redo}
                        disabled={future.current.length === 0 || readOnly}
                    >
                        <Redo2 className="h-4 w-4" />
                    </IconButton>
                    <Divider />
                    <IconButton
                        label="Panel kiri"
                        active={layout.leftOpen}
                        onClick={() =>
                            patchLayout({ leftOpen: !layout.leftOpen })
                        }
                    >
                        <PanelLeft className="h-4 w-4" />
                    </IconButton>
                    <IconButton
                        label="Timeline"
                        active={layout.bottomOpen}
                        onClick={() =>
                            patchLayout({ bottomOpen: !layout.bottomOpen })
                        }
                    >
                        <PanelBottom className="h-4 w-4" />
                    </IconButton>
                    <IconButton
                        label="Panel pengaturan, tampil saat klip dipilih"
                        active={layout.rightOpen}
                        onClick={() =>
                            patchLayout({ rightOpen: !layout.rightOpen })
                        }
                    >
                        <PanelRight className="h-4 w-4" />
                    </IconButton>
                    <Divider />
                    <IconButton
                        label="Pintasan keyboard"
                        onClick={() => setShortcuts(true)}
                    >
                        <Keyboard className="h-4 w-4" />
                    </IconButton>
                    <button
                        onClick={startExport}
                        disabled={duration <= 0 || !supported || !!exporting}
                        className={`${btnPrimary} ml-2 h-8`}
                    >
                        <Download className="h-4 w-4" /> Ekspor MP4
                    </button>
                </div>
            </header>

            <div className="flex min-h-0 flex-1">
                <nav
                    data-tur="alat"
                    aria-label="Alat"
                    className="flex w-16 shrink-0 flex-col gap-1 border-r border-line bg-panel px-1.5 py-2"
                >
                    {rail.map(({ key, label, icon: Icon }) => {
                        const active = layout.leftOpen && sideTab === key;
                        const alert =
                            (key === "media" && missing.size > 0) ||
                            (key === "audio" && !!recording) ||
                            (key === "cek" &&
                                review.items.some(
                                    (i) => i.level === "penting",
                                ));
                        return (
                            <button
                                key={key}
                                aria-pressed={active}
                                onClick={() => {
                                    patchLayout({ leftOpen: !active });
                                    setSideTab(key);
                                }}
                                className={`relative flex h-[52px] flex-col items-center justify-center gap-1 rounded-lg text-[11px] ${active ? "bg-panel-3 text-white" : "text-muted hover:text-white"}`}
                            >
                                <Icon
                                    className={`h-[18px] w-[18px] ${active ? "text-brand" : ""}`}
                                />
                                {label}
                                {alert ? (
                                    <span className="absolute top-1.5 right-2.5 h-2 w-2 rounded-full bg-danger" />
                                ) : null}
                            </button>
                        );
                    })}
                </nav>

                {layout.leftOpen ? (
                    <>
                        <aside
                            className="flex shrink-0 flex-col bg-panel"
                            style={{ width: layout.left }}
                            onDragOver={(e) => {
                                if (e.dataTransfer.types.includes("Files"))
                                    e.preventDefault();
                            }}
                            onDrop={(e) => {
                                if (!e.dataTransfer.files.length) return;
                                e.preventDefault();
                                setSideTab("media");
                                void importFiles(e.dataTransfer.files);
                            }}
                        >
                            {sideTab === "skrip" && meta ? (
                                <>
                                    <PanelHead title="Skrip" />
                                    <ScriptPanel
                                        meta={meta}
                                        time={time}
                                        onSeek={seek}
                                        readOnly={readOnly}
                                        assets={data.assets}
                                        filled={filledScenes}
                                        onFill={(i, src) =>
                                            void fillScene(i, src)
                                        }
                                        rebuilding={rebuilding}
                                        onRebuild={() =>
                                            void rebuildAnimation()
                                        }
                                        backupAt={arrangementAt}
                                        onRestore={() =>
                                            void restoreArrangement()
                                        }
                                    />
                                </>
                            ) : sideTab === "produk" ? (
                                <>
                                    <PanelHead title="Produk CRM" />
                                    <CrmProducts
                                        readOnly={readOnly}
                                        onAdd={addProduct}
                                    />
                                </>
                            ) : sideTab === "teks" ? (
                                <TextPanel
                                    readOnly={readOnly}
                                    onAdd={addText}
                                />
                            ) : sideTab === "cek" ? (
                                <>
                                    <PanelHead title="Cek siap tayang" />
                                    <ReviewPanel
                                        score={review.score}
                                        items={review.items}
                                        readOnly={readOnly}
                                        onFix={(id, at) =>
                                            void fixReview(id, at)
                                        }
                                    />
                                </>
                            ) : sideTab === "audio" ? (
                                <AudioPanel
                                    {...assetProps}
                                    recording={!!recording}
                                    recordSeconds={recordSeconds}
                                    canRecord={!readOnly && supported}
                                    onRecord={() => void startRecording()}
                                    onStop={stopRecording}
                                />
                            ) : (
                                <MediaPanel {...assetProps} store={store} />
                            )}
                        </aside>
                        <ResizeHandle
                            side="left"
                            label="Lebar panel kiri"
                            value={layout.left}
                            min={232}
                            max={440}
                            initial={DEFAULT_LAYOUT.left}
                            onChange={(left) => patchLayout({ left })}
                        />
                    </>
                ) : null}

                <section
                    ref={sectionRef}
                    className="relative flex min-w-0 flex-1 flex-col bg-stage"
                >
                    <div
                        ref={stageRef}
                        className={`flex min-h-0 flex-1 ${zoom === "fit" ? "overflow-hidden" : "overflow-auto"}`}
                        onPointerDown={(e) => {
                            if (
                                !(e.target as HTMLElement).closest(
                                    "[data-kanvas]",
                                )
                            )
                                setSelectedId(null);
                        }}
                    >
                        <div
                            className="m-auto overflow-clip"
                            style={{ padding: EDGE }}
                        >
                            <div
                                data-kanvas
                                className="relative"
                                style={{
                                    width: Math.floor(W * viewScale),
                                    height: Math.floor(H * viewScale),
                                }}
                            >
                                <canvas
                                    ref={canvasRef}
                                    width={W * PREVIEW_SCALE}
                                    height={H * PREVIEW_SCALE}
                                    onPointerDown={onCanvasDown}
                                    onContextMenu={(e) => {
                                        e.preventDefault();
                                        setMenu({ x: e.clientX, y: e.clientY });
                                    }}
                                    className="block h-full w-full bg-black ring-1 ring-line-2"
                                />
                                {guides.x ? (
                                    <span className="pointer-events-none absolute inset-y-0 left-1/2 w-px bg-sky-400" />
                                ) : null}
                                {guides.y ? (
                                    <span className="pointer-events-none absolute inset-x-0 top-1/2 h-px bg-sky-400" />
                                ) : null}
                                <div
                                    ref={overlayRef}
                                    data-pilihan
                                    className="group/pilih pointer-events-none absolute border-[1.5px] border-brand"
                                    style={{ display: "none" }}
                                >
                                    {!readOnly && !playing ? (
                                        <div className="absolute top-(--atas) right-(--kanan) bottom-(--bawah) left-(--kiri)">
                                            {(
                                                [
                                                    "-top-1.5 -left-1.5 cursor-nwse-resize",
                                                    "-top-1.5 -right-1.5 cursor-nesw-resize",
                                                    "-bottom-1.5 -left-1.5 cursor-nesw-resize",
                                                    "-right-1.5 -bottom-1.5 cursor-nwse-resize",
                                                ] as const
                                            ).map((c) => (
                                                <span
                                                    key={c}
                                                    data-gagang="ukuran"
                                                    title="Tarik untuk mengubah ukuran"
                                                    onPointerDown={(e) =>
                                                        onHandleDown(e, "scale")
                                                    }
                                                    className={`pointer-events-auto absolute h-3 w-3 touch-none rounded-full border-2 border-brand bg-white ${c}`}
                                                />
                                            ))}
                                            <span
                                                data-gagang="putar"
                                                title="Tarik untuk memutar. Tahan Shift untuk kelipatan 15 derajat"
                                                onPointerDown={(e) =>
                                                    onHandleDown(e, "rotate")
                                                }
                                                className="pointer-events-auto absolute -top-8 left-1/2 flex h-6 w-6 -translate-x-1/2 cursor-grab touch-none items-center justify-center rounded-full bg-white text-navy shadow group-data-[putar=dalam]/pilih:top-2"
                                            >
                                                <RotateCw className="h-3.5 w-3.5" />
                                            </span>
                                        </div>
                                    ) : null}
                                </div>
                                {!readOnly ? (
                                    <div
                                        ref={toolbarRef}
                                        role="toolbar"
                                        aria-label="Aksi cepat klip"
                                        data-toolbar-cepat
                                        className="absolute z-10 items-center gap-0.5 rounded-lg border border-line-2 bg-panel-2/95 p-1 text-[11px] whitespace-nowrap shadow-xl backdrop-blur"
                                        style={{ display: "none" }}
                                        onPointerDown={(e) =>
                                            e.stopPropagation()
                                        }
                                    >
                                        <button
                                            type="button"
                                            title="Atur klip"
                                            className={quickBtn}
                                            onClick={() =>
                                                patchLayout({ rightOpen: true })
                                            }
                                        >
                                            <SlidersHorizontal className="h-3.5 w-3.5" />{" "}
                                            Atur
                                        </button>
                                        <button
                                            type="button"
                                            title="Belah di garis waktu, S"
                                            aria-label="Belah"
                                            className={quickBtn}
                                            onClick={splitSelected}
                                        >
                                            <Scissors className="h-3.5 w-3.5" />
                                        </button>
                                        <button
                                            type="button"
                                            title="Gandakan, Ctrl+D"
                                            aria-label="Gandakan"
                                            className={quickBtn}
                                            onClick={duplicateSelected}
                                        >
                                            <Copy className="h-3.5 w-3.5" />
                                        </button>
                                        <button
                                            type="button"
                                            title="Hapus, Delete"
                                            aria-label="Hapus"
                                            className={`${quickBtn} hover:text-red-300`}
                                            onClick={deleteSelected}
                                        >
                                            <Trash2 className="h-3.5 w-3.5" />
                                        </button>
                                    </div>
                                ) : null}
                            </div>
                        </div>
                    </div>

                    {data.clips.length === 0 ? (
                        <div className="pointer-events-none absolute inset-0 flex items-center justify-center p-6 pb-16">
                            <div className="pointer-events-auto max-w-xs rounded-xl border border-line-2 bg-panel p-5 text-center text-sm shadow-xl">
                                <p className="font-semibold">
                                    Mulai dari media atau teks
                                </p>
                                <p className="mt-1.5 text-xs leading-relaxed text-muted">
                                    Impor video di panel Media lalu seret ke
                                    timeline, atau mulai dari teks.
                                </p>
                                {!readOnly ? (
                                    <div className="mt-4 flex justify-center gap-2">
                                        <button
                                            className={btnPrimary}
                                            onClick={() => {
                                                setSideTab("media");
                                                patchLayout({ leftOpen: true });
                                            }}
                                        >
                                            Buka Media
                                        </button>
                                        <button
                                            className={btnSecondary}
                                            onClick={() => addText()}
                                        >
                                            Tambah teks
                                        </button>
                                    </div>
                                ) : null}
                            </div>
                        </div>
                    ) : null}

                    {/* Pemberitahuan mengambang, tidak menggeser ruang kerja. */}
                    <div className="pointer-events-none absolute inset-x-0 top-3 z-20 flex flex-col items-center gap-2 px-4 *:pointer-events-auto">
                        {!supported ? (
                            <Banner tone="danger">
                                Browser ini belum mendukung editor. Buka di
                                Chrome atau Edge versi terbaru di laptop.
                            </Banner>
                        ) : null}
                        {backup && !blocked ? (
                            <Banner tone="info">
                                Ada perubahan dari sesi sebelumnya yang belum
                                tersimpan ke server.
                                <span className="flex shrink-0 gap-2">
                                    <button
                                        className={btnPrimary}
                                        onClick={restoreBackup}
                                    >
                                        Pulihkan
                                    </button>
                                    <button
                                        className={btnSecondary}
                                        onClick={() => {
                                            localStorage.removeItem(backupKey);
                                            setBackup(null);
                                        }}
                                    >
                                        Abaikan
                                    </button>
                                </span>
                            </Banner>
                        ) : null}
                        {blocked === "conflict" ? (
                            <Banner tone="danger">
                                Proyek ini baru disimpan dari tab atau laptop
                                lain. Perubahan di tab ini aman tersimpan
                                sementara di laptop.
                                <span className="flex shrink-0 flex-col gap-2">
                                    <button
                                        className={btnSecondary}
                                        onClick={() => window.location.reload()}
                                    >
                                        Muat versi terbaru
                                    </button>
                                    <button
                                        className={btnSecondary}
                                        onClick={() => {
                                            if (
                                                confirm(
                                                    "Timpa versi di server dengan isi tab ini?",
                                                )
                                            )
                                                void save(true);
                                        }}
                                    >
                                        Pakai versi tab ini
                                    </button>
                                </span>
                            </Banner>
                        ) : null}
                        {blocked === "session" ? (
                            <Banner tone="danger">
                                Sesi editor habis. Perubahan aman tersimpan
                                sementara di laptop ini. Buka lagi editor dari
                                menu Studio Editor AI di CRM, lalu pilih
                                Pulihkan.
                            </Banner>
                        ) : null}
                        {recording ? (
                            <button
                                onClick={stopRecording}
                                className="flex items-center gap-2 rounded-full bg-danger px-4 py-2 text-xs font-semibold tabular-nums shadow-xl"
                            >
                                <Square className="h-3 w-3 fill-current" />{" "}
                                Merekam {formatTime(recordSeconds)}. Klik untuk
                                berhenti
                            </button>
                        ) : null}
                    </div>
                    <div
                        aria-live="polite"
                        className="pointer-events-none absolute inset-x-0 bottom-14 z-20 flex justify-center px-4"
                    >
                        {notice ? (
                            <div className="studio-pop pointer-events-auto flex max-w-lg items-start gap-2.5 rounded-lg border border-line-2 bg-panel-3 py-2.5 pr-2 pl-3 text-xs leading-relaxed shadow-xl">
                                <Info className="mt-0.5 h-4 w-4 shrink-0 text-brand" />
                                <span className="flex-1">{notice}</span>
                                <button
                                    aria-label="Tutup pemberitahuan"
                                    className="rounded p-0.5 text-muted hover:text-white"
                                    onClick={() => setNotice(null)}
                                >
                                    <X className="h-4 w-4" />
                                </button>
                            </div>
                        ) : null}
                    </div>

                    <div className="grid h-12 shrink-0 grid-cols-[1fr_auto_1fr] items-center border-t border-line bg-panel px-3 text-xs">
                        <span className="truncate text-muted tabular-nums">
                            <span className="font-medium text-white">
                                {formatTime(time)}
                            </span>{" "}
                            / {formatTime(duration)}
                        </span>
                        <div className="flex items-center">
                            <IconButton label="Ke awal" onClick={() => seek(0)}>
                                <SkipBack className="h-4 w-4" />
                            </IconButton>
                            <IconButton
                                label="Mundur satu frame"
                                onClick={() => seek(timeRef.current - 1 / FPS)}
                            >
                                <StepBack className="h-4 w-4" />
                            </IconButton>
                            <button
                                onClick={() => (playing ? stop() : play())}
                                className="mx-1.5 flex h-9 w-9 items-center justify-center rounded-full bg-brand text-navy hover:bg-brand-hover"
                                title="Putar atau jeda, Spasi"
                                aria-label={playing ? "Jeda" : "Putar"}
                            >
                                {playing ? (
                                    <Pause className="h-4 w-4 fill-current" />
                                ) : (
                                    <Play className="ml-0.5 h-4 w-4 fill-current" />
                                )}
                            </button>
                            <IconButton
                                label="Maju satu frame"
                                onClick={() => seek(timeRef.current + 1 / FPS)}
                            >
                                <StepForward className="h-4 w-4" />
                            </IconButton>
                            <IconButton
                                label="Ke akhir"
                                onClick={() => seek(duration)}
                            >
                                <SkipForward className="h-4 w-4" />
                            </IconButton>
                        </div>
                        <div className="flex min-w-0 items-center justify-end gap-1">
                            <IconButton
                                label={
                                    fullscreen
                                        ? "Keluar dari layar penuh, F"
                                        : "Pratinjau layar penuh, F"
                                }
                                active={fullscreen}
                                onClick={toggleFullscreen}
                            >
                                {fullscreen ? (
                                    <Minimize2 className="h-4 w-4" />
                                ) : (
                                    <Maximize2 className="h-4 w-4" />
                                )}
                            </IconButton>
                            {H > W ? (
                                <IconButton
                                    label="Garis aman: area yang tertutup tombol TikTok dan Reels"
                                    active={safeZone}
                                    onClick={() => setSafeZone((v) => !v)}
                                >
                                    <Smartphone className="h-4 w-4" />
                                </IconButton>
                            ) : null}
                            <select
                                aria-label="Zoom layar pratinjau"
                                title="Zoom layar pratinjau"
                                className="h-8 rounded-md border border-transparent bg-panel px-1 text-muted hover:border-line-2 hover:text-white"
                                value={String(zoom)}
                                onChange={(e) =>
                                    setZoom(
                                        e.target.value === "fit"
                                            ? "fit"
                                            : Number(e.target.value),
                                    )
                                }
                            >
                                <option value="fit">Pas layar</option>
                                <option value="0.25">25%</option>
                                <option value="0.5">50%</option>
                                <option value="0.75">75%</option>
                                <option value="1">100%</option>
                            </select>
                        </div>
                    </div>
                </section>

                {layout.rightOpen && showInspector && !fullscreen ? (
                    <>
                        <ResizeHandle
                            side="right"
                            label="Lebar panel pengaturan"
                            value={layout.right}
                            min={264}
                            max={420}
                            initial={DEFAULT_LAYOUT.right}
                            onChange={(right) => patchLayout({ right })}
                        />
                        <aside
                            className="shrink-0 overflow-auto bg-panel"
                            style={{ width: layout.right }}
                        >
                            {inspector}
                        </aside>
                    </>
                ) : null}
            </div>

            {layout.bottomOpen ? (
                <>
                    <ResizeHandle
                        side="bottom"
                        label="Tinggi timeline"
                        value={bottomH}
                        min={150}
                        max={bottomMax}
                        initial={DEFAULT_LAYOUT.bottom}
                        onChange={(bottom) => patchLayout({ bottom })}
                    />
                    <div
                        className="flex shrink-0 flex-col"
                        style={{ height: bottomH }}
                    >
                        <div className="flex h-10 shrink-0 items-center border-b border-line bg-panel px-2">
                            <IconButton
                                label="Belah di garis waktu, S"
                                onClick={splitSelected}
                                disabled={!selected || readOnly}
                            >
                                <Scissors className="h-4 w-4" /> Belah
                            </IconButton>
                            <IconButton
                                label="Gandakan, Ctrl+D"
                                onClick={duplicateSelected}
                                disabled={!selected || readOnly}
                            >
                                <Copy className="h-4 w-4" /> Gandakan
                            </IconButton>
                            <IconButton
                                label="Hapus, Delete"
                                onClick={deleteSelected}
                                disabled={!selected || readOnly}
                            >
                                <Trash2 className="h-4 w-4" /> Hapus
                            </IconButton>
                            <Divider />
                            <IconButton
                                label="Tambah latar warna bergerak"
                                onClick={addShape}
                                disabled={readOnly}
                            >
                                <Palette className="h-4 w-4" /> Latar warna
                            </IconButton>
                            <IconButton
                                label="Tambah lapisan gambar"
                                onClick={() => addTrack("visual")}
                                disabled={readOnly}
                            >
                                <Layers className="h-4 w-4" /> Lapisan gambar
                            </IconButton>
                            <IconButton
                                label="Tambah lapisan audio"
                                onClick={() => addTrack("audio")}
                                disabled={readOnly}
                            >
                                <AudioLines className="h-4 w-4" /> Lapisan audio
                            </IconButton>
                            <div className="ml-auto flex items-center">
                                <IconButton
                                    label={`Magnet ${snapping ? "nyala" : "mati"}, N`}
                                    active={snapping}
                                    onClick={() => setSnapping((v) => !v)}
                                >
                                    <Magnet className="h-4 w-4" />
                                </IconButton>
                                <IconButton
                                    label="Paskan seluruh video, Shift+Z"
                                    onClick={fitTimeline}
                                    disabled={duration <= 0}
                                >
                                    <MoveHorizontal className="h-4 w-4" />
                                </IconButton>
                                <Divider />
                                <IconButton
                                    label="Perkecil timeline"
                                    onClick={() =>
                                        setPps((v) =>
                                            Math.max(PPS_MIN, v / 1.4),
                                        )
                                    }
                                >
                                    <Minus className="h-4 w-4" />
                                </IconButton>
                                {/* Skala logaritmik supaya geseran terasa rata dari kecil ke besar. */}
                                <Range
                                    aria-label="Zoom timeline"
                                    className="w-28"
                                    min={0}
                                    max={100}
                                    step={1}
                                    value={
                                        (Math.log(pps / PPS_MIN) /
                                            Math.log(PPS_MAX / PPS_MIN)) *
                                        100
                                    }
                                    onChange={(e) =>
                                        setPps(
                                            PPS_MIN *
                                                Math.pow(
                                                    PPS_MAX / PPS_MIN,
                                                    Number(e.target.value) /
                                                        100,
                                                ),
                                        )
                                    }
                                />
                                <IconButton
                                    label="Perbesar timeline"
                                    onClick={() =>
                                        setPps((v) =>
                                            Math.min(PPS_MAX, v * 1.4),
                                        )
                                    }
                                >
                                    <Plus className="h-4 w-4" />
                                </IconButton>
                            </div>
                        </div>
                        <div
                            data-tur="timeline"
                            className="min-h-0 flex-1"
                            onContextMenu={(e) => {
                                const el = (e.target as HTMLElement).closest(
                                    "[data-clip]",
                                );
                                e.preventDefault();
                                const id = el?.getAttribute("data-clip");
                                if (id) setSelectedId(id);
                                setMenu({ x: e.clientX, y: e.clientY });
                            }}
                        >
                            <Timeline
                                data={data}
                                time={time}
                                timeRef={timeRef}
                                playing={playing}
                                pps={pps}
                                selectedId={selectedId}
                                readOnly={readOnly}
                                snapping={snapping}
                                visuals={visuals}
                                scenes={meta?.adegan}
                                scrollRef={timelineScroll}
                                onSelect={setSelectedId}
                                onSeek={seek}
                                onZoom={setPps}
                                onChange={change}
                                onCheckpoint={checkpoint}
                                onDropAsset={dropAsset}
                            />
                        </div>
                    </div>
                </>
            ) : null}

            {shortcuts ? (
                <Dialog
                    label="Pintasan keyboard"
                    onClose={() => setShortcuts(false)}
                >
                    <div className="flex items-center justify-between">
                        <h2 className="font-semibold">Pintasan keyboard</h2>
                        <IconButton
                            label="Tutup"
                            onClick={() => setShortcuts(false)}
                        >
                            <X className="h-4 w-4" />
                        </IconButton>
                    </div>
                    <ShortcutList />
                </Dialog>
            ) : null}

            {exporting ? (
                <Dialog label="Membuat video MP4">
                    <div className="flex items-baseline justify-between">
                        <h2 className="font-semibold">Membuat video MP4</h2>
                        <span className="text-2xl font-semibold tabular-nums">
                            {Math.round(exporting.p * 100)}%
                        </span>
                    </div>
                    <div
                        role="progressbar"
                        aria-label="Kemajuan ekspor"
                        aria-valuemin={0}
                        aria-valuemax={100}
                        aria-valuenow={Math.round(exporting.p * 100)}
                        className="mt-4 h-1.5 overflow-hidden rounded-full bg-panel-3"
                    >
                        <div
                            className="h-full bg-brand transition-all"
                            style={{
                                width: `${Math.round(exporting.p * 100)}%`,
                            }}
                        />
                    </div>
                    <p className="mt-3 text-xs text-muted">
                        {exporting.label}. Biarkan tab ini terbuka.
                    </p>
                    <div className="mt-5 flex justify-end">
                        <button
                            className={btnSecondary}
                            onClick={() => (cancelExport.current = true)}
                        >
                            Batalkan
                        </button>
                    </div>
                </Dialog>
            ) : result ? (
                <Dialog label="Video siap" className="max-w-3xl">
                    <div className="flex items-center justify-between">
                        <h2 className="font-semibold">Video siap</h2>
                        <IconButton
                            label="Tutup"
                            onClick={() => setResult(null)}
                        >
                            <X className="h-4 w-4" />
                        </IconButton>
                    </div>
                    <div className="mt-4 grid items-start gap-6 md:grid-cols-2">
                        <video
                            src={result}
                            controls
                            className="max-h-[60vh] w-full rounded-lg bg-black"
                        />
                        <div>
                            <dl className="grid grid-cols-[auto_1fr] gap-x-4 gap-y-1.5 text-xs">
                                <dt className="text-muted">Ukuran</dt>
                                <dd className="text-right">
                                    {W} × {H}, {FPS} fps
                                </dd>
                                <dt className="text-muted">Durasi</dt>
                                <dd className="text-right tabular-nums">
                                    {formatTime(duration)}
                                </dd>
                                {resultBlob.current ? (
                                    <>
                                        <dt className="text-muted">File</dt>
                                        <dd className="text-right">
                                            {formatBytes(
                                                resultBlob.current.size,
                                            )}
                                        </dd>
                                    </>
                                ) : null}
                            </dl>
                            <a
                                href={result}
                                download={`${title.trim() || "video-junso"}.mp4`}
                                className={`${btnSecondary} mt-4 w-full py-2.5 hover:bg-panel-3`}
                            >
                                <Download className="h-4 w-4" /> Unduh MP4
                            </a>
                            {resultBlob.current &&
                            !readOnly &&
                            project.can_send ? (
                                <SendToCrm
                                    projectId={project.id}
                                    blob={resultBlob.current}
                                    title={title}
                                    meta={meta}
                                    duration={duration}
                                    width={W}
                                    height={H}
                                    crmUrl={crmUrl}
                                    lastSent={
                                        historyList.find(
                                            (h) => h.action === "kirim_crm",
                                        )?.at ?? null
                                    }
                                    onSent={setHistoryList}
                                />
                            ) : resultBlob.current && !readOnly ? (
                                <p className="mt-4 rounded-md border border-line-2 px-3 py-2 text-xs text-muted">
                                    Akun ini belum bisa mengirim ke Upload
                                    Konten. Unduh MP4, lalu minta Owner atau
                                    Admin mengunggahnya.
                                </p>
                            ) : null}
                        </div>
                    </div>
                </Dialog>
            ) : null}
            {palette ? (
                <CommandPalette
                    commands={commands}
                    onClose={() => setPalette(false)}
                />
            ) : null}
            {menu ? (
                <ContextMenu
                    x={menu.x}
                    y={menu.y}
                    items={menuItems}
                    onClose={closeMenu}
                />
            ) : null}
            {tour ? <Tour steps={TOUR} onDone={endTour} /> : null}
            {historyOpen ? (
                <Dialog
                    label="Riwayat proyek"
                    onClose={() => setHistoryOpen(false)}
                >
                    <div className="flex items-center justify-between gap-2">
                        <h2 className="font-semibold">Riwayat proyek</h2>
                        <IconButton
                            label="Tutup"
                            onClick={() => setHistoryOpen(false)}
                        >
                            <X className="h-4 w-4" />
                        </IconButton>
                    </div>
                    <div className="mt-3 space-y-3 text-xs">
                        <div className="grid grid-cols-1 gap-2 rounded-lg border border-line bg-panel-2 p-3 sm:grid-cols-2">
                            <div>
                                <p className="text-[11px] text-muted">
                                    Dibuat oleh
                                </p>
                                <p className="mt-0.5 font-semibold text-white">
                                    {project.created_by_name ?? "Tim Junso"}
                                    {project.created_by_role ? (
                                        <span className="ml-1 font-normal text-muted">
                                            ({project.created_by_role})
                                        </span>
                                    ) : null}
                                </p>
                                {project.created_at ? (
                                    <p className="text-[11px] text-muted">
                                        {project.created_at}
                                    </p>
                                ) : null}
                            </div>
                            <div>
                                <p className="text-[11px] text-muted">
                                    Terakhir diubah
                                </p>
                                <p className="mt-0.5 font-semibold text-white">
                                    {lastUpdater ??
                                        project.created_by_name ??
                                        "-"}
                                </p>
                                <p className="text-[11px] text-muted">
                                    Revisi #{revision.current}
                                </p>
                            </div>
                        </div>

                        <div className="max-h-72 overflow-y-auto rounded-lg border border-line bg-panel-2/40 px-3 py-2">
                            {historyList.length === 0 ? (
                                <p className="py-4 text-center text-muted">
                                    Belum ada riwayat tambahan selain pembuatan
                                    awal.
                                </p>
                            ) : (
                                <ol className="divide-y divide-line">
                                    {historyList.map((entry, idx) => (
                                        <li
                                            key={`${entry.at}-${idx}`}
                                            className="flex items-start justify-between gap-2.5 py-2 first:pt-0 last:pb-0"
                                        >
                                            <div className="min-w-0">
                                                <p className="font-medium text-white">
                                                    {entry.actor_name}
                                                    <span className="ml-1.5 text-[11px] font-normal text-muted">
                                                        {entry.actor_role}
                                                    </span>
                                                </p>
                                                <p className="mt-0.5 text-muted">
                                                    {entry.summary}
                                                </p>
                                            </div>
                                            <div className="shrink-0 text-right text-[10.5px] tabular-nums text-muted">
                                                <div>{entry.at}</div>
                                                {entry.revision ? (
                                                    <div>
                                                        Rev #{entry.revision}
                                                    </div>
                                                ) : null}
                                            </div>
                                        </li>
                                    ))}
                                </ol>
                            )}
                        </div>
                    </div>
                </Dialog>
            ) : null}
            <ClaudeGate />
            <DeviceGuard home={home} />
        </div>
    );
}

const TOUR_KEY = "junso-studio-tur-v1";

const TOUR: TourStep[] = [
    {
        target: '[data-tur="alat"]',
        title: "Semua bahan ada di sini",
        body: "Skrip dari Tim AI, media, foto produk CRM, teks, audio, dan cek siap tayang. Klik salah satu untuk membuka panelnya.",
    },
    {
        target: "[data-kanvas]",
        title: "Edit langsung di layar",
        body: "Klik objek untuk memilih, tarik untuk menggeser, tarik sudut untuk ukuran. Toolbar cepat muncul di bawah pilihan, dan klik kanan membuka menu.",
    },
    {
        target: '[data-tur="timeline"]',
        title: "Atur urutan di timeline",
        body: "Tiap lapisan punya warna sendiri. Tarik klip untuk memindah, tarik ujungnya untuk memotong durasi.",
    },
    {
        target: '[data-tur="aksi"]',
        title: "Cari perintah dan ekspor",
        body: "Tekan Ctrl+K untuk mencari perintah apa saja. Kalau sudah siap, Ekspor MP4 lalu kirim ke CRM.",
    },
];

/** Pemberitahuan penting yang tetap tampil sampai ditangani. */
function Banner({
    tone,
    children,
}: {
    tone: "danger" | "info";
    children: ReactNode;
}) {
    return (
        <div
            role="alert"
            className={`flex max-w-xl items-center gap-4 rounded-lg border bg-panel-2 px-4 py-3 text-xs leading-relaxed shadow-xl ${tone === "danger" ? "border-danger" : "border-line-2"}`}
        >
            {children}
        </div>
    );
}
