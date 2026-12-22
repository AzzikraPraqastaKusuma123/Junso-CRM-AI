import { router, useForm } from "@inertiajs/react";
import {
    AlertTriangle,
    ArrowLeft,
    ArrowRight,
    BarChart3,
    CalendarDays,
    Check,
    CheckCircle2,
    CircleAlert,
    Clock,
    Download,
    ExternalLink,
    FileSpreadsheet,
    Film,
    GalleryHorizontal,
    Image as ImageIcon,
    Inbox,
    Layers,
    Loader2,
    MessageCircle,
    Play,
    RefreshCw,
    RotateCcw,
    Sparkles,
    Trash2,
    Type,
    UploadCloud,
    X,
} from "lucide-react";
import { useCallback, useEffect, useMemo, useRef, useState } from "react";
import { field, label, readXsrf, wib } from "@/components/agents/agent-shell";
import { SectionCard, Segmented, btn } from "@/components/ui";

type PlatformKey = "facebook" | "instagram" | "threads" | "tiktok";
type Kind = "video" | "foto" | "carousel" | "campuran" | "teks";
type Level = "error" | "warning";
type Problem = { level: Level; text: string };

type VideoLimit = { min: number; max: number; min_short?: number; min_long?: number; max_width?: number; max_mb?: number; vertical?: boolean };

type Rules = {
    kinds: { key: Kind; label: string }[];
    formats: Record<Kind, Partial<Record<PlatformKey, string[]>>>;
    format_labels: Record<string, string>;
    video_limits: Record<string, VideoLimit>;
    video_max_mb: number;
    image_max_mb: number;
    carousel_min: number;
    carousel_max: number;
    text_max: Partial<Record<PlatformKey, number>>;
    comment_max: number;
};

type Quota = { ready: boolean; used: number; limit: number; upcoming: number; source: "api" | "catatan"; note: string };

type SlotPost = { status: string; url: string | null; error: string | null; broadcast_id: number | null };

type Slot = {
    id: number;
    platform: PlatformKey;
    label: string;
    format: string | null;
    format_label: string;
    formats: { key: string; label: string }[];
    caption: string | null;
    caption_max: number;
    first_comment: string | null;
    can_comment: boolean;
    first_comment_status: "terkirim" | "gagal" | "dilewati" | null;
    first_comment_error: string | null;
    date: string | null;
    time: string | null;
    when: string | null;
    reason: string | null;
    status: "draf" | "dijadwalkan" | "ditolak";
    post: SlotPost | null;
    views: number | null;
    likes: number | null;
    comments: number | null;
};

type PlanMedia = { url: string; type: "image" | "video"; duration: number | null; width: number | null; height: number | null };

type Plan = {
    id: number;
    status: "menyusun" | "draf" | "dijadwalkan" | "selesai";
    status_message: string | null;
    title: string | null;
    kind: Kind;
    kind_label: string;
    media: PlanMedia[];
    item_approved: boolean | null;
    ai_engine: string | null;
    video_summary: string | null;
    creator: string | null;
    created_at: string | null;
    slots: Slot[];
};

type SheetStatus = {
    has_key: boolean;
    client_email: string | null;
    sheet_id: string;
    sheet_url: string | null;
    synced_at: string | null;
    error: string | null;
    ready: boolean;
};

export type UploadBoardData = Props;

type Props = {
    canEdit: boolean;
    canToggleTikTok: boolean;
    today: string;
    rules: Rules;
    platforms: { key: PlatformKey; label: string; group: "meta" | "tiktok"; caption_max: number }[];
    connections: Record<PlatformKey, { ready: boolean; account: string | null }>;
    tiktokDraft: { enabled: boolean; ready: boolean };
    quotas: Record<PlatformKey, Quota>;
    sheet: SheetStatus;
    publishHere: boolean;
    plans: Plan[];
};

const META: PlatformKey[] = ["facebook", "instagram", "threads"];

const DOT: Record<PlatformKey, string> = {
    facebook: "bg-blue-600",
    instagram: "bg-pink-500",
    threads: "bg-neutral-800",
    tiktok: "bg-slate-950",
};

const KIND_ICON: Record<Kind, typeof Film> = {
    video: Film,
    foto: ImageIcon,
    carousel: GalleryHorizontal,
    campuran: Layers,
    teks: Type,
};

const KIND_HINT: Record<Kind, string> = {
    video: "Satu video, MP4, MOV, atau WebM",
    foto: "Satu foto untuk feed atau Story",
    carousel: "2 sampai 10 foto dalam satu postingan",
    campuran: "Foto dan video dalam satu carousel",
    teks: "Tanpa media, untuk Facebook dan Threads",
};

const PLAN_STATUS: Record<Plan["status"], { text: string; tone: string }> = {
    menyusun: { text: "AI sedang menonton video", tone: "bg-sky-50 text-sky-800 ring-sky-200" },
    draf: { text: "Menunggu persetujuan", tone: "bg-amber-50 text-amber-800 ring-amber-200" },
    dijadwalkan: { text: "Terjadwal", tone: "bg-indigo-50 text-indigo-800 ring-indigo-200" },
    selesai: { text: "Selesai tayang", tone: "bg-emerald-50 text-emerald-800 ring-emerald-200" },
};

const POST_STATUS: Record<string, { text: string; tone: string }> = {
    scheduled: { text: "Terjadwal", tone: "bg-indigo-50 text-indigo-800 ring-indigo-200" },
    prepared: { text: "Disiapkan", tone: "bg-indigo-50 text-indigo-800 ring-indigo-200" },
    publishing: { text: "Sedang diunggah", tone: "bg-sky-50 text-sky-800 ring-sky-200" },
    processing: { text: "Diproses platform", tone: "bg-sky-50 text-sky-800 ring-sky-200" },
    published: { text: "Tayang", tone: "bg-emerald-50 text-emerald-800 ring-emerald-200" },
    failed: { text: "Gagal", tone: "bg-red-50 text-red-800 ring-red-200" },
    cancelled: { text: "Dibatalkan", tone: "bg-slate-100 text-slate-600 ring-slate-200" },
};

const PRIVACY_LABEL: Record<string, string> = {
    PUBLIC_TO_EVERYONE: "Semua orang",
    MUTUAL_FOLLOW_FRIENDS: "Teman yang saling follow",
    FOLLOWER_OF_CREATOR: "Pengikut",
    SELF_ONLY: "Hanya saya",
};

const ENGINE_LABEL: Record<string, string> = {
    gemini: "Caption dari AI",
    "gemini-video": "AI sudah menonton video",
    "gemini-foto": "AI sudah melihat foto",
    template: "Caption templat",
};

const CHUNK = 1_500_000;

function Pill({ tone, children }: { tone: string; children: React.ReactNode }) {
    return <span className={`inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-[11.5px] font-medium ring-1 ring-inset ${tone}`}>{children}</span>;
}

function fmtDuration(s: number | null | undefined): string {
    if (s === null || s === undefined || !Number.isFinite(s)) return "";
    const total = Math.round(s);
    return `${Math.floor(total / 60)}:${String(total % 60).padStart(2, "0")}`;
}

function fmtSeconds(s: number): string {
    const v = Math.round(s);
    return v >= 60 ? `${Math.floor(v / 60)} menit${v % 60 ? ` ${v % 60} detik` : ""}` : `${v} detik`;
}

function fmtMb(bytes: number): string {
    return `${(bytes / 1048576).toLocaleString("id-ID", { maximumFractionDigits: bytes < 10485760 ? 1 : 0 })} MB`;
}

function randomId(): string {
    const chars = "ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnpqrstuvwxyz23456789";
    return Array.from(crypto.getRandomValues(new Uint8Array(24)), (b) => chars[b % chars.length]).join("");
}

function readVideoMeta(file: File): Promise<{ duration: number | null; width: number | null; height: number | null }> {
    return new Promise((resolve) => {
        const url = URL.createObjectURL(file);
        const el = document.createElement("video");
        el.preload = "metadata";
        const done = (v: { duration: number | null; width: number | null; height: number | null }) => {
            URL.revokeObjectURL(url);
            resolve(v);
        };
        const timer = window.setTimeout(() => done({ duration: null, width: null, height: null }), 8000);
        el.onloadedmetadata = () => {
            window.clearTimeout(timer);
            done({ duration: Number.isFinite(el.duration) ? el.duration : null, width: el.videoWidth || null, height: el.videoHeight || null });
        };
        el.onerror = () => {
            window.clearTimeout(timer);
            done({ duration: null, width: null, height: null });
        };
        el.src = url;
    });
}

function readImageMeta(file: File): Promise<{ width: number | null; height: number | null }> {
    return new Promise((resolve) => {
        const url = URL.createObjectURL(file);
        const img = new Image();
        img.onload = () => {
            resolve({ width: img.naturalWidth || null, height: img.naturalHeight || null });
            URL.revokeObjectURL(url);
        };
        img.onerror = () => {
            resolve({ width: null, height: null });
            URL.revokeObjectURL(url);
        };
        img.src = url;
    });
}

type MediaEntry = {
    id: string;
    file: File;
    name: string;
    type: "image" | "video";
    size: number;
    preview: string;
    duration: number | null;
    width: number | null;
    height: number | null;
    progress: number;
    state: "uploading" | "done" | "error";
    path: string | null;
    error: string | null;
};

const VIDEO_EXT = ["mp4", "mov", "webm"];
const IMAGE_EXT = ["jpg", "jpeg", "png", "webp"];

function extOf(name: string): string {
    return name.split(".").pop()?.toLowerCase() ?? "";
}

/** Cek format di layar, sama dengan aturan server. */
function problemsFor(
    rules: Rules,
    kind: Kind,
    platform: PlatformKey,
    format: string,
    media: MediaEntry[],
    tiktokMax: number | null,
    platformLabel: string,
): Problem[] {
    const out: Problem[] = [];
    const allowed = rules.formats[kind]?.[platform] ?? [];
    if (!allowed.includes(format)) return [{ level: "error", text: `${platformLabel} tidak menerima jenis ini.` }];
    const videos = media.filter((m) => m.type === "video");
    const images = media.filter((m) => m.type === "image");
    const count = media.length;
    if (kind === "video" && !(videos.length === 1 && count === 1)) out.push({ level: "error", text: "Unggah satu video." });
    if (kind === "foto" && !(images.length === 1 && count === 1)) out.push({ level: "error", text: "Unggah satu foto." });
    if (kind === "carousel" && !(videos.length === 0 && count >= rules.carousel_min && count <= rules.carousel_max))
        out.push({ level: "error", text: `Carousel foto butuh ${rules.carousel_min} sampai ${rules.carousel_max} foto.` });
    if (kind === "campuran" && !(videos.length > 0 && count >= rules.carousel_min && count <= rules.carousel_max))
        out.push({ level: "error", text: "Butuh 2 sampai 10 media dengan minimal satu video." });

    const fmtLabel = format === "feed" && platform === "threads" ? "Postingan" : (rules.format_labels[format] ?? format);
    const base = rules.video_limits[`${platform}.${format}`];
    const limit = base && platform === "tiktok" && tiktokMax ? { ...base, max: Math.min(base.max, tiktokMax) } : base;
    videos.forEach((v, i) => {
        const name = videos.length > 1 ? `Video ${i + 1}` : "Video";
        const maxMb = limit?.max_mb ?? rules.video_max_mb;
        if (v.size > maxMb * 1048576) out.push({ level: "error", text: `${name} ${fmtMb(v.size)}. Maksimal ${maxMb} MB.` });
        if (!limit) return;
        if (v.duration === null) out.push({ level: "warning", text: `Durasi ${name} tidak terbaca, dicek lagi saat posting.` });
        else if (v.duration < limit.min || v.duration > limit.max)
            out.push({ level: "error", text: `${name} ${fmtSeconds(v.duration)}. ${fmtLabel} hanya ${fmtSeconds(limit.min)} sampai ${fmtSeconds(limit.max)}.` });
        if (v.width && v.height) {
            if (limit.max_width && v.width > limit.max_width) out.push({ level: "error", text: `Lebar ${name} ${v.width} piksel, maksimal ${limit.max_width}.` });
            if (limit.min_short && limit.min_long && (Math.min(v.width, v.height) < limit.min_short || Math.max(v.width, v.height) < limit.min_long))
                out.push({ level: "error", text: `Resolusi ${v.width}x${v.height}, minimal ${limit.min_short}x${limit.min_long}.` });
            if (limit.vertical && v.width >= v.height) out.push({ level: "warning", text: `${name} tidak tegak 9:16, tampil dengan bingkai.` });
        }
    });
    return out;
}

/** Tab Upload Konten di NOT, website dan aplikasi HP. */
export function UploadBoard({ data }: { data: Props }) {
    const props = data;
    const { canEdit, plans } = props;
    const composing = plans.some((p) => p.status === "menyusun");

    useEffect(() => {
        if (!composing) return;
        const t = window.setInterval(() => router.reload({ only: ["uploadContent"] }), 20000);
        return () => window.clearInterval(t);
    }, [composing]);

    return (
        <div className="min-h-0 flex-1 overflow-y-auto overscroll-contain">
            <div className="space-y-5 p-3 pb-[max(1.25rem,env(safe-area-inset-bottom))] sm:p-5">
                <header className="flex flex-wrap items-start justify-between gap-3">
                    <div className="min-w-0">
                        <h2 className="text-[17px] font-semibold tracking-tight text-text-primary">Upload Konten</h2>
                        <p className="mt-1 max-w-3xl text-[12.5px] leading-relaxed text-text-muted">
                            Unggah sekali untuk Facebook, Instagram, Threads, dan TikTok. Format, tanggal, jam, dan caption diatur per platform. AI menyiapkan draf, tim menyetujui per platform, lalu sistem memposting tepat waktu.
                        </p>
                    </div>
                    <div className="flex flex-wrap gap-2">
                        <a href="/agen/upload/spreadsheet" className={btn.secondary}>
                            <Download />
                            Unduh Excel
                        </a>
                        {props.sheet.sheet_url && (
                            <a href={props.sheet.sheet_url} target="_blank" rel="noreferrer" className={btn.secondary}>
                                <FileSpreadsheet />
                                Buka Google Sheets
                            </a>
                        )}
                    </div>
                </header>

                <QuotaStrip {...props} />

                {canEdit ? (
                    <Composer {...props} />
                ) : (
                    <p className="rounded-xl border border-border-subtle bg-surface px-3.5 py-2.5 text-[12.5px] text-text-muted">
                        Anda bisa melihat jadwal. Mengunggah dan menyetujui konten hanya untuk Owner atau Karyawan berizin Buat jadwal konten.
                    </p>
                )}

                <UploadList {...props} />

                <SpreadsheetCard {...props} />
            </div>
        </div>
    );
}

/* ------------------------------------------------------------------ */
/* Kuota dan sambungan                                                 */
/* ------------------------------------------------------------------ */

function QuotaStrip({ platforms, quotas, connections, tiktokDraft, canToggleTikTok }: Props) {
    const [refreshing, setRefreshing] = useState(false);
    const label = (k: PlatformKey) => platforms.find((p) => p.key === k)?.label ?? k;

    const card = (k: PlatformKey) => {
        const q = quotas[k];
        const c = connections[k];
        const pct = q.limit > 0 ? Math.min(100, Math.round((q.used / q.limit) * 100)) : 0;
        const bar = pct >= 100 ? "bg-red-500" : pct >= 80 ? "bg-amber-500" : "bg-navy";
        return (
            <div key={k} className="w-[232px] shrink-0 snap-start rounded-xl border border-border-subtle bg-surface p-3.5 sm:w-auto sm:min-w-0">
                <p className="flex items-center gap-1.5 text-[13px] font-semibold text-text-primary">
                    <span className={`h-2 w-2 shrink-0 rounded-full ${DOT[k]}`} />
                    {label(k)}
                </p>
                {c.ready ? (
                    <p className="mt-1 flex min-w-0 items-center gap-1 text-[11.5px] text-emerald-700">
                        <CheckCircle2 className="h-3.5 w-3.5 shrink-0" />
                        <span className="truncate">{c.account ? `Tersambung, @${c.account.replace(/^@/, "")}` : "Tersambung"}</span>
                    </p>
                ) : (
                    <p className="mt-1 flex items-center gap-1 text-[11.5px] text-amber-700">
                        <AlertTriangle className="h-3.5 w-3.5 shrink-0" />
                        Belum tersambung
                    </p>
                )}
                <div className="mt-3 flex items-baseline justify-between gap-2">
                    <p className="text-[18px] font-semibold tracking-tight text-text-primary tabular-nums">
                        {q.used}
                        <span className="text-[12px] font-normal text-text-muted"> dari {q.limit}</span>
                    </p>
                    <p className="text-[11px] text-text-muted">{k === "facebook" ? "Reels, 24 jam" : "24 jam terakhir"}</p>
                </div>
                <div className="mt-1.5 h-1.5 overflow-hidden rounded-full bg-surface-muted" role="meter" aria-valuenow={q.used} aria-valuemin={0} aria-valuemax={q.limit} aria-label={`Kuota ${label(k)}`}>
                    <div className={`h-full rounded-full ${bar} transition-all`} style={{ width: `${pct}%` }} />
                </div>
                <p className="mt-2 text-[11.5px] leading-relaxed text-text-muted" title={q.note}>
                    {q.upcoming > 0 ? `${q.upcoming} terjadwal 24 jam ke depan. ` : "Belum ada jadwal 24 jam ke depan. "}
                    {q.source === "api" ? "Angka dari platform." : "Perkiraan dari catatan CRM."}
                </p>
                {k === "tiktok" && (
                    <div className="mt-2.5 flex flex-wrap items-center justify-between gap-2 border-t border-border-subtle pt-2.5">
                        <p className="flex items-center gap-1.5 text-[11.5px] text-text-muted">
                            <Inbox className="h-3.5 w-3.5" />
                            Draf TikTok: {tiktokDraft.ready ? "siap" : tiktokDraft.enabled ? "menunggu sambung ulang" : "belum aktif"}
                        </p>
                        {canToggleTikTok && !tiktokDraft.ready && (
                            <button
                                type="button"
                                className="text-[11.5px] font-medium text-navy hover:underline"
                                onClick={() => router.post("/agen/upload/tiktok-draft", { enabled: !tiktokDraft.enabled }, { preserveScroll: true })}
                            >
                                {tiktokDraft.enabled ? "Matikan" : "Aktifkan"}
                            </button>
                        )}
                    </div>
                )}
            </div>
        );
    };

    return (
        <section aria-label="Kuota posting" className="space-y-2">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <h2 className="text-[13px] font-semibold text-text-primary">Sambungan dan sisa kuota hari ini</h2>
                <button
                    type="button"
                    className={btn.ghost}
                    disabled={refreshing}
                    onClick={() => {
                        setRefreshing(true);
                        router.reload({ only: ["uploadContent"], data: { fresh: 1 }, onFinish: () => setRefreshing(false) });
                    }}
                >
                    <RefreshCw className={refreshing ? "animate-spin" : ""} />
                    Perbarui
                </button>
            </div>
            <div className="grid gap-3 lg:grid-cols-[3fr_1fr]">
                <div className="rounded-2xl border border-border-subtle/90 bg-surface-muted/40 p-2.5">
                    <p className="px-1 pb-2 text-[11px] font-semibold tracking-[0.08em] text-text-muted uppercase">Meta</p>
                    <div className="no-scrollbar -mx-0.5 flex snap-x gap-2.5 overflow-x-auto px-0.5 pb-0.5 sm:grid sm:grid-cols-3 sm:overflow-visible">{META.map(card)}</div>
                </div>
                <div className="rounded-2xl border border-border-subtle/90 bg-surface-muted/40 p-2.5">
                    <p className="px-1 pb-2 text-[11px] font-semibold tracking-[0.08em] text-text-muted uppercase">TikTok</p>
                    <div className="flex [&>div]:w-full">{card("tiktok")}</div>
                </div>
            </div>
        </section>
    );
}

/* ------------------------------------------------------------------ */
/* Form upload                                                         */
/* ------------------------------------------------------------------ */

function StepTitle({ n, title, hint }: { n: number; title: string; hint?: string }) {
    return (
        <div className="mb-3 flex items-start gap-3">
            <span className="flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-navy text-[12px] font-semibold text-white">{n}</span>
            <div>
                <h3 className="text-[14px] font-semibold text-text-primary">{title}</h3>
                {hint && <p className="mt-0.5 text-[12px] leading-relaxed text-text-muted">{hint}</p>}
            </div>
        </div>
    );
}

function Composer({ rules, platforms, connections, tiktokDraft, quotas, today }: Props) {
    const [kind, setKind] = useState<Kind>("video");
    const [media, setMedia] = useState<MediaEntry[]>([]);
    const [title, setTitle] = useState("");
    const [notes, setNotes] = useState("");
    const [startDate, setStartDate] = useState(today);
    const [selected, setSelected] = useState<PlatformKey[]>([]);
    const [formats, setFormats] = useState<Partial<Record<PlatformKey, string>>>({});
    const [dragging, setDragging] = useState(false);
    const [submitting, setSubmitting] = useState(false);
    const [tiktokMax, setTiktokMax] = useState<number | null>(null);
    const inputRef = useRef<HTMLInputElement>(null);
    const mediaRef = useRef<MediaEntry[]>([]);
    mediaRef.current = media;

    const labelOf = useCallback((k: PlatformKey) => platforms.find((p) => p.key === k)?.label ?? k, [platforms]);
    const allowedFor = useCallback((k: PlatformKey, kd: Kind = kind) => rules.formats[kd]?.[k] ?? [], [rules, kind]);

    // Ganti jenis: platform yang tidak menerima jenis baru dilepas, format kembali ke bawaan.
    const changeKind = (next: Kind) => {
        setKind(next);
        setSelected((prev) => prev.filter((p) => allowedFor(p, next).length > 0));
        setFormats({});
        if (next === "teks") setMedia([]);
        if (next === "video" || next === "foto") setMedia((prev) => prev.slice(0, 1));
    };

    useEffect(() => () => mediaRef.current.forEach((m) => URL.revokeObjectURL(m.preview)), []);

    // Batas durasi akun TikTok dibaca langsung dari TikTok saat video ke TikTok dipilih.
    useEffect(() => {
        if (tiktokMax !== null || !selected.includes("tiktok") || !connections.tiktok.ready) return;
        if (!media.some((m) => m.type === "video")) return;
        fetch("/agen/jadwal/tiktok-creator", { credentials: "same-origin", headers: { Accept: "application/json", "X-Requested-With": "XMLHttpRequest" } })
            .then((r) => (r.ok ? r.json() : null))
            .then((d: { creator?: { max_video_post_duration_sec?: number } } | null) => {
                const max = d?.creator?.max_video_post_duration_sec ?? 0;
                setTiktokMax(max > 0 ? max : 600);
            })
            .catch(() => setTiktokMax(600));
    }, [selected, media, connections.tiktok.ready, tiktokMax]);

    const patch = (id: string, change: Partial<MediaEntry>) => setMedia((prev) => prev.map((m) => (m.id === id ? { ...m, ...change } : m)));

    const upload = async (entry: MediaEntry) => {
        const uploadId = randomId();
        const total = Math.max(1, Math.ceil(entry.size / CHUNK));
        try {
            for (let i = 0; i < total; i++) {
                const body = new FormData();
                body.append("upload_id", uploadId);
                body.append("index", String(i));
                body.append("total", String(total));
                body.append("name", entry.name);
                body.append("size", String(entry.size));
                body.append("chunk", entry.file.slice(i * CHUNK, Math.min(entry.size, (i + 1) * CHUNK)), "chunk");
                const res = await fetch("/agen/upload/chunk", {
                    method: "POST",
                    body,
                    credentials: "same-origin",
                    headers: { Accept: "application/json", "X-XSRF-TOKEN": readXsrf(), "X-Requested-With": "XMLHttpRequest" },
                });
                const data = (await res.json().catch(() => ({}))) as { done?: boolean; path?: string; message?: string };
                if (!res.ok) throw new Error(data.message ?? `Unggah gagal (HTTP ${res.status}).`);
                patch(entry.id, { progress: Math.round(((i + 1) / total) * 100) });
                if (data.done && data.path) patch(entry.id, { state: "done", path: data.path, progress: 100 });
            }
        } catch (e) {
            patch(entry.id, { state: "error", error: e instanceof Error ? e.message : "Unggah gagal." });
        }
    };

    const addFiles = async (list: FileList | File[]) => {
        const files = Array.from(list);
        const room = kind === "video" || kind === "foto" ? 1 : rules.carousel_max - media.length;
        const accepted: MediaEntry[] = [];
        const rejected: string[] = [];
        for (const file of files) {
            if (accepted.length >= Math.max(0, room)) {
                rejected.push(`${file.name}: melebihi jumlah media.`);
                continue;
            }
            const ext = extOf(file.name);
            const isVideo = VIDEO_EXT.includes(ext);
            const isImage = IMAGE_EXT.includes(ext);
            const okType =
                (kind === "video" && isVideo) || ((kind === "foto" || kind === "carousel") && isImage) || (kind === "campuran" && (isVideo || isImage));
            if (!okType) {
                rejected.push(`${file.name}: jenis file tidak cocok untuk ${rules.kinds.find((k) => k.key === kind)?.label.toLowerCase()}.`);
                continue;
            }
            if (isVideo && file.size > rules.video_max_mb * 1048576) {
                rejected.push(`${file.name}: lebih dari ${rules.video_max_mb} MB.`);
                continue;
            }
            if (isImage && file.size > rules.image_max_mb * 1048576) {
                rejected.push(`${file.name}: foto lebih dari ${rules.image_max_mb} MB.`);
                continue;
            }
            const meta = isVideo ? await readVideoMeta(file) : { ...(await readImageMeta(file)), duration: null };
            accepted.push({
                id: randomId(),
                file,
                name: file.name,
                type: isVideo ? "video" : "image",
                size: file.size,
                preview: URL.createObjectURL(file),
                duration: meta.duration,
                width: meta.width,
                height: meta.height,
                progress: 0,
                state: "uploading",
                path: null,
                error: null,
            });
        }
        if (rejected.length) window.alert(rejected.join("\n"));
        if (!accepted.length) return;
        setMedia((prev) => {
            if (kind === "video" || kind === "foto") prev.forEach((m) => URL.revokeObjectURL(m.preview));
            return kind === "video" || kind === "foto" ? accepted : [...prev, ...accepted];
        });
        for (const entry of accepted) await upload(entry);
    };

    const remove = (id: string) =>
        setMedia((prev) => {
            const gone = prev.find((m) => m.id === id);
            if (gone) URL.revokeObjectURL(gone.preview);
            return prev.filter((m) => m.id !== id);
        });

    const move = (id: string, dir: -1 | 1) =>
        setMedia((prev) => {
            const i = prev.findIndex((m) => m.id === id);
            const j = i + dir;
            if (i < 0 || j < 0 || j >= prev.length) return prev;
            const next = [...prev];
            [next[i], next[j]] = [next[j], next[i]];
            return next;
        });

    const retry = (entry: MediaEntry) => {
        patch(entry.id, { state: "uploading", progress: 0, error: null });
        void upload(entry);
    };

    const toggle = (k: PlatformKey) => setSelected((prev) => (prev.includes(k) ? prev.filter((p) => p !== k) : [...prev, k]));
    const formatOf = (k: PlatformKey) => formats[k] ?? allowedFor(k)[0] ?? "feed";

    const checks = useMemo(() => {
        const out: Partial<Record<PlatformKey, Problem[]>> = {};
        for (const k of selected) {
            const fmt = formats[k] ?? rules.formats[kind]?.[k]?.[0] ?? "feed";
            const list = problemsFor(rules, kind, k, fmt, media, tiktokMax, labelOf(k));
            if (k === "tiktok" && fmt === "draf" && !tiktokDraft.ready) list.push({ level: "warning", text: "Izin draf TikTok belum aktif. Draf akan gagal dikirim sampai diaktifkan." });
            if (!connections[k].ready) list.push({ level: "warning", text: `${labelOf(k)} belum tersambung. Draf tetap bisa dibuat.` });
            out[k] = list;
        }
        return out;
    }, [selected, formats, kind, media, rules, tiktokMax, connections, tiktokDraft.ready, labelOf]);

    const uploading = media.some((m) => m.state === "uploading");
    const failed = media.some((m) => m.state === "error");
    const blocking = Object.values(checks).some((l) => l?.some((p) => p.level === "error"));
    const needsMedia = kind !== "teks" && media.length === 0;
    const ready = !uploading && !failed && !blocking && !needsMedia && title.trim() !== "" && selected.length > 0;

    const reason = uploading
        ? "Tunggu unggahan selesai."
        : failed
          ? "Ada file yang gagal diunggah."
          : needsMedia
            ? "Unggah media dulu."
            : title.trim() === ""
              ? "Isi judul konten."
              : selected.length === 0
                ? "Pilih minimal satu platform."
                : blocking
                  ? "Perbaiki format yang ditandai merah."
                  : "";

    const reset = () => {
        media.forEach((m) => URL.revokeObjectURL(m.preview));
        setMedia([]);
        setTitle("");
        setNotes("");
        setSelected([]);
        setFormats({});
    };

    const submit = () => {
        if (!ready) return;
        setSubmitting(true);
        router.post(
            "/agen/upload/draft",
            {
                kind,
                title: title.trim(),
                notes: notes.trim(),
                start_date: startDate,
                platforms: selected,
                formats: Object.fromEntries(selected.map((k) => [k, formatOf(k)])),
                media: media.map((m) => ({ path: m.path, type: m.type, name: m.name, duration: m.duration, width: m.width, height: m.height })),
            },
            {
                preserveScroll: true,
                onSuccess: (page) => {
                    const flash = (page.props as { flash?: { error?: string | null } }).flash;
                    if (!flash?.error) reset();
                },
                onFinish: () => setSubmitting(false),
            },
        );
    };

    const accept = kind === "video" ? "video/mp4,video/quicktime,video/webm" : kind === "campuran" ? "video/mp4,video/quicktime,video/webm,image/jpeg,image/png,image/webp" : "image/jpeg,image/png,image/webp";
    const multiple = kind === "carousel" || kind === "campuran";

    return (
        <section className="rounded-2xl border border-border-subtle/90 bg-surface shadow-xs" data-tour="upload-composer">
            <div className="flex flex-wrap items-center justify-between gap-2 border-b border-border-subtle px-4 py-3.5 sm:px-5">
                <div>
                    <h2 className="text-[15px] font-semibold tracking-tight text-text-primary">Upload baru</h2>
                    <p className="mt-0.5 text-[12.5px] text-text-muted">Tiga langkah. Tidak ada yang tayang sebelum disetujui per platform.</p>
                </div>
            </div>

            <div className="grid gap-0 lg:grid-cols-[minmax(0,1fr)_320px]">
                <div className="space-y-6 px-4 py-5 sm:px-5">
                    {/* Langkah 1 */}
                    <div>
                        <StepTitle n={1} title="Jenis konten dan media" hint="Pilih jenisnya, lalu tarik file ke kotak di bawah. File langsung diunggah sambil Anda mengisi langkah berikutnya." />
                        <div role="radiogroup" aria-label="Jenis konten" className="grid grid-cols-2 gap-2 sm:grid-cols-5">
                            {rules.kinds.map((k) => {
                                const Icon = KIND_ICON[k.key];
                                const on = kind === k.key;
                                const supported = (Object.keys(rules.formats[k.key] ?? {}) as PlatformKey[]).map(labelOf);
                                return (
                                    <button
                                        key={k.key}
                                        type="button"
                                        role="radio"
                                        aria-checked={on}
                                        onClick={() => changeKind(k.key)}
                                        className={`flex flex-col items-start gap-1.5 rounded-xl border p-3 text-left transition-all ${
                                            on ? "border-navy bg-navy/[0.04] ring-1 ring-navy" : "border-border-subtle hover:border-navy/40 hover:bg-surface-muted/50"
                                        }`}
                                    >
                                        <Icon className={`h-4.5 w-4.5 ${on ? "text-navy" : "text-text-muted"}`} />
                                        <span className="text-[12.5px] font-semibold text-text-primary">{k.label}</span>
                                        <span className="text-[11px] leading-snug text-text-muted">{supported.join(", ")}</span>
                                    </button>
                                );
                            })}
                        </div>

                        {kind !== "teks" && (
                            <div className="mt-3">
                                <button
                                    type="button"
                                    onClick={() => inputRef.current?.click()}
                                    onDragOver={(e) => {
                                        e.preventDefault();
                                        setDragging(true);
                                    }}
                                    onDragLeave={() => setDragging(false)}
                                    onDrop={(e) => {
                                        e.preventDefault();
                                        setDragging(false);
                                        if (e.dataTransfer.files.length) void addFiles(e.dataTransfer.files);
                                    }}
                                    className={`flex w-full flex-col items-center justify-center gap-2 rounded-xl border-2 border-dashed px-4 py-7 text-center transition-colors ${
                                        dragging ? "border-navy bg-navy/[0.05]" : "border-border-subtle bg-surface-muted/30 hover:border-navy/50 hover:bg-surface-muted/60"
                                    }`}
                                >
                                    <span className="flex h-11 w-11 items-center justify-center rounded-full bg-surface shadow-xs ring-1 ring-border-subtle">
                                        <UploadCloud className="h-5 w-5 text-navy" />
                                    </span>
                                    <span className="text-[13.5px] font-medium text-text-primary">Tarik file ke sini atau klik untuk memilih</span>
                                    <span className="text-[12px] text-text-muted">
                                        {KIND_HINT[kind]}. Video maksimal {rules.video_max_mb} MB, foto maksimal {rules.image_max_mb} MB.
                                    </span>
                                </button>
                                <input
                                    ref={inputRef}
                                    type="file"
                                    className="hidden"
                                    accept={accept}
                                    multiple={multiple}
                                    onChange={(e) => {
                                        if (e.target.files?.length) void addFiles(e.target.files);
                                        e.target.value = "";
                                    }}
                                />

                                {media.length > 0 && (
                                    <ul className="mt-3 grid grid-cols-2 gap-2.5 sm:grid-cols-3 xl:grid-cols-4">
                                        {media.map((m, i) => (
                                            <MediaCard
                                                key={m.id}
                                                entry={m}
                                                index={i}
                                                total={media.length}
                                                sortable={multiple}
                                                onRemove={() => remove(m.id)}
                                                onMove={(d) => move(m.id, d)}
                                                onRetry={() => retry(m)}
                                            />
                                        ))}
                                    </ul>
                                )}
                            </div>
                        )}
                    </div>

                    {/* Langkah 2 */}
                    <div>
                        <StepTitle n={2} title="Detail konten" hint="Judul dan catatan dipakai AI untuk menulis caption yang berbeda di tiap platform." />
                        <div className="grid gap-3 sm:grid-cols-[minmax(0,1fr)_180px]">
                            <div>
                                <label className={label} htmlFor="upload-title">
                                    Judul konten
                                </label>
                                <input id="upload-title" className={field} maxLength={200} value={title} onChange={(e) => setTitle(e.target.value)} placeholder="Contoh: Rutinitas pagi 30 detik pakai Face Wash" />
                            </div>
                            <div>
                                <label className={label} htmlFor="upload-date">
                                    Mulai tayang
                                </label>
                                <input id="upload-date" type="date" min={today} className={field} value={startDate} onChange={(e) => setStartDate(e.target.value)} />
                            </div>
                        </div>
                        <div className="mt-3">
                            <label className={label} htmlFor="upload-notes">
                                Catatan untuk AI, boleh kosong
                            </label>
                            <textarea
                                id="upload-notes"
                                rows={2}
                                maxLength={500}
                                className={field}
                                value={notes}
                                onChange={(e) => setNotes(e.target.value)}
                                placeholder="Produk yang dibahas, promo, atau ajakan yang diinginkan"
                            />
                        </div>
                    </div>

                    {/* Langkah 3 */}
                    <div>
                        <StepTitle n={3} title="Platform dan format" hint="Meta dan TikTok diatur terpisah. Tiap platform punya format dan pemeriksaannya sendiri." />
                        <div className="grid gap-3 md:grid-cols-2">
                            <PlatformGroup title="Meta" keys={META} />
                            <PlatformGroup title="TikTok" keys={["tiktok"]} />
                        </div>
                    </div>
                </div>

                {/* Ringkasan */}
                <aside className="border-t border-border-subtle bg-surface-muted/30 px-4 py-5 sm:px-5 lg:rounded-br-2xl lg:border-t-0 lg:border-l">
                    <div className="lg:sticky lg:top-4">
                        <p className="text-[11px] font-semibold tracking-[0.08em] text-text-muted uppercase">Ringkasan</p>
                        <dl className="mt-3 space-y-2.5 text-[12.5px]">
                            <div className="flex justify-between gap-3">
                                <dt className="text-text-muted">Jenis</dt>
                                <dd className="text-right font-medium">{rules.kinds.find((k) => k.key === kind)?.label}</dd>
                            </div>
                            <div className="flex justify-between gap-3">
                                <dt className="text-text-muted">Media</dt>
                                <dd className="text-right font-medium">
                                    {kind === "teks" ? "Tanpa media" : media.length === 0 ? "Belum ada" : `${media.filter((m) => m.state === "done").length} dari ${media.length} terunggah`}
                                </dd>
                            </div>
                            <div className="flex justify-between gap-3">
                                <dt className="text-text-muted">Mulai</dt>
                                <dd className="text-right font-medium">{startDate ? new Date(`${startDate}T00:00:00`).toLocaleDateString("id-ID", { weekday: "long", day: "numeric", month: "long" }) : "-"}</dd>
                            </div>
                        </dl>

                        <div className="mt-4 space-y-2">
                            {selected.length === 0 ? (
                                <p className="rounded-lg border border-dashed border-border-subtle px-3 py-2.5 text-[12px] text-text-muted">Belum ada platform dipilih.</p>
                            ) : (
                                selected
                                    .slice()
                                    .sort((a, b) => platforms.findIndex((p) => p.key === a) - platforms.findIndex((p) => p.key === b))
                                    .map((k) => {
                                        const list = checks[k] ?? [];
                                        const err = list.some((p) => p.level === "error");
                                        const warn = !err && list.length > 0;
                                        const fmt = formatOf(k);
                                        return (
                                            <div key={k} className="flex items-center justify-between gap-2 rounded-lg bg-surface px-3 py-2 ring-1 ring-border-subtle">
                                                <span className="flex min-w-0 items-center gap-1.5 text-[12.5px] font-medium">
                                                    <span className={`h-2 w-2 shrink-0 rounded-full ${DOT[k]}`} />
                                                    <span className="truncate">
                                                        {labelOf(k)} · {fmt === "feed" && k === "threads" ? "Postingan" : rules.format_labels[fmt]}
                                                    </span>
                                                </span>
                                                {err ? (
                                                    <CircleAlert className="h-4 w-4 shrink-0 text-red-600" aria-label="Ada masalah format" />
                                                ) : warn ? (
                                                    <AlertTriangle className="h-4 w-4 shrink-0 text-amber-600" aria-label="Ada peringatan" />
                                                ) : (
                                                    <CheckCircle2 className="h-4 w-4 shrink-0 text-emerald-600" aria-label="Format cocok" />
                                                )}
                                            </div>
                                        );
                                    })
                            )}
                        </div>

                        <button type="button" className={`${btn.primary} mt-4 h-10 w-full`} disabled={!ready || submitting} onClick={submit}>
                            {submitting ? <Loader2 className="animate-spin" /> : <Sparkles />}
                            {submitting ? "Menyiapkan draf" : "Buat draf dengan AI"}
                        </button>
                        {reason && <p className="mt-2 text-center text-[11.5px] text-text-muted">{reason}</p>}
                        <p className="mt-4 text-[11.5px] leading-relaxed text-text-muted">
                            AI menulis caption dan memilih jam dari data views Junso. Owner atau Karyawan berizin menyetujui per platform. Untuk video, persetujuan pertama juga menandai konten APPROVED di Content Planner.
                        </p>
                    </div>
                </aside>
            </div>
        </section>
    );

    function PlatformGroup({ title: groupTitle, keys }: { title: string; keys: PlatformKey[] }) {
        return (
            <div className="rounded-xl border border-border-subtle">
                <p className="border-b border-border-subtle px-3.5 py-2 text-[11px] font-semibold tracking-[0.08em] text-text-muted uppercase">{groupTitle}</p>
                <ul className="divide-y divide-border-subtle">
                    {keys.map((k) => {
                        const options = allowedFor(k);
                        const available = options.length > 0;
                        const on = selected.includes(k);
                        const list = checks[k] ?? [];
                        const q = quotas[k];
                        return (
                            <li key={k} className={`px-3.5 py-3 ${available ? "" : "opacity-55"}`}>
                                <label className={`flex items-center justify-between gap-3 ${available ? "cursor-pointer" : "cursor-not-allowed"}`}>
                                    <span className="flex min-w-0 items-center gap-2.5">
                                        <input type="checkbox" className="h-4 w-4 rounded accent-[var(--color-navy,#1e2a5a)]" checked={on} disabled={!available} onChange={() => toggle(k)} />
                                        <span className={`h-2 w-2 shrink-0 rounded-full ${DOT[k]}`} />
                                        <span className="text-[13px] font-medium text-text-primary">{labelOf(k)}</span>
                                    </span>
                                    <span className="shrink-0 text-[11.5px] text-text-muted">
                                        {!available ? "Tidak menerima jenis ini" : connections[k].ready ? `Sisa ${Math.max(0, q.limit - q.used)}` : "Belum tersambung"}
                                    </span>
                                </label>
                                {on && (
                                    <div className="mt-2.5 space-y-2 pl-6.5">
                                        {options.length > 1 && (
                                            <Segmented
                                                label={`Format ${labelOf(k)}`}
                                                value={formatOf(k)}
                                                onChange={(v) => setFormats((prev) => ({ ...prev, [k]: v }))}
                                                options={options.map((o) => ({ key: o, label: rules.format_labels[o] ?? o }))}
                                            />
                                        )}
                                        {k === "tiktok" && formatOf(k) === "draf" && (
                                            <p className="text-[11.5px] leading-relaxed text-text-muted">Masuk kotak draf aplikasi TikTok. Host menambah musik yang sedang ramai lalu memposting sendiri.</p>
                                        )}
                                        {list.length === 0 ? (
                                            <p className="flex items-center gap-1.5 text-[12px] text-emerald-700">
                                                <CheckCircle2 className="h-3.5 w-3.5" />
                                                {kind === "teks" || media.length > 0 ? "Format cocok" : "Menunggu media"}
                                            </p>
                                        ) : (
                                            <ul className="space-y-1">
                                                {list.map((p) => (
                                                    <li key={p.text} className={`flex items-start gap-1.5 text-[12px] leading-snug ${p.level === "error" ? "text-red-700" : "text-amber-700"}`}>
                                                        {p.level === "error" ? <CircleAlert className="mt-px h-3.5 w-3.5 shrink-0" /> : <AlertTriangle className="mt-px h-3.5 w-3.5 shrink-0" />}
                                                        {p.text}
                                                    </li>
                                                ))}
                                            </ul>
                                        )}
                                    </div>
                                )}
                            </li>
                        );
                    })}
                </ul>
            </div>
        );
    }
}

function MediaCard({
    entry,
    index,
    total,
    sortable,
    onRemove,
    onMove,
    onRetry,
}: {
    entry: MediaEntry;
    index: number;
    total: number;
    sortable: boolean;
    onRemove: () => void;
    onMove: (dir: -1 | 1) => void;
    onRetry: () => void;
}) {
    return (
        <li className="group overflow-hidden rounded-xl border border-border-subtle bg-surface">
            <div className="relative aspect-[4/5] bg-slate-900/90">
                {entry.type === "video" ? (
                    <video src={entry.preview} muted playsInline preload="metadata" className="h-full w-full object-contain" />
                ) : (
                    <img src={entry.preview} alt={entry.name} className="h-full w-full object-cover" />
                )}
                <span className="absolute top-2 left-2 rounded-md bg-black/60 px-1.5 py-0.5 text-[11px] font-medium text-white">{index + 1}</span>
                {entry.type === "video" && (
                    <span className="absolute bottom-2 left-2 inline-flex items-center gap-1 rounded-md bg-black/60 px-1.5 py-0.5 text-[11px] font-medium text-white">
                        <Play className="h-3 w-3" />
                        {fmtDuration(entry.duration) || "Video"}
                    </span>
                )}
                <button
                    type="button"
                    onClick={onRemove}
                    aria-label={`Hapus ${entry.name}`}
                    className="absolute top-2 right-2 rounded-full bg-black/60 p-1 text-white opacity-90 transition hover:bg-black/80"
                >
                    <X className="h-3.5 w-3.5" />
                </button>
                {entry.state === "uploading" && (
                    <div className="absolute inset-x-0 bottom-0 h-1 bg-white/20">
                        <div className="h-full bg-white transition-all" style={{ width: `${entry.progress}%` }} />
                    </div>
                )}
            </div>
            <div className="space-y-1 px-2.5 py-2">
                <p className="truncate text-[12px] font-medium text-text-primary" title={entry.name}>
                    {entry.name}
                </p>
                <p className="text-[11px] text-text-muted">
                    {entry.width && entry.height ? `${entry.width}x${entry.height} · ` : ""}
                    {fmtMb(entry.size)}
                </p>
                {entry.state === "uploading" && <p className="text-[11px] text-navy">Mengunggah {entry.progress}%</p>}
                {entry.state === "done" && (
                    <p className="flex items-center gap-1 text-[11px] text-emerald-700">
                        <Check className="h-3 w-3" />
                        Terunggah
                    </p>
                )}
                {entry.state === "error" && (
                    <div className="space-y-1">
                        <p className="text-[11px] leading-snug text-red-700">{entry.error}</p>
                        <button type="button" onClick={onRetry} className="inline-flex items-center gap-1 text-[11px] font-medium text-navy hover:underline">
                            <RotateCcw className="h-3 w-3" />
                            Coba lagi
                        </button>
                    </div>
                )}
                {sortable && total > 1 && (
                    <div className="flex gap-1 pt-0.5">
                        <button type="button" disabled={index === 0} onClick={() => onMove(-1)} aria-label="Geser ke kiri" className="rounded-md border border-border-subtle p-1 text-text-muted hover:text-text-primary disabled:opacity-40">
                            <ArrowLeft className="h-3 w-3" />
                        </button>
                        <button type="button" disabled={index === total - 1} onClick={() => onMove(1)} aria-label="Geser ke kanan" className="rounded-md border border-border-subtle p-1 text-text-muted hover:text-text-primary disabled:opacity-40">
                            <ArrowRight className="h-3 w-3" />
                        </button>
                    </div>
                )}
            </div>
        </li>
    );
}

/* ------------------------------------------------------------------ */
/* Daftar upload                                                       */
/* ------------------------------------------------------------------ */

type Filter = "semua" | "draf" | "dijadwalkan" | "selesai";

function UploadList({ plans, canEdit }: Props) {
    const [filter, setFilter] = useState<Filter>("semua");
    const counts = {
        semua: plans.length,
        draf: plans.filter((p) => p.status === "draf" || p.status === "menyusun").length,
        dijadwalkan: plans.filter((p) => p.status === "dijadwalkan").length,
        selesai: plans.filter((p) => p.status === "selesai").length,
    };
    const shown = plans.filter((p) => filter === "semua" || p.status === filter || (filter === "draf" && p.status === "menyusun"));

    return (
        <SectionCard
            title="Daftar upload"
            subtitle="Setiap platform disetujui sendiri. Setelah disetujui, sistem memposting tepat pada tanggal dan jam yang tertulis."
            action={
                <Segmented
                    label="Saring daftar upload"
                    value={filter}
                    onChange={setFilter}
                    options={[
                        { key: "semua", label: `Semua ${counts.semua}` },
                        { key: "draf", label: `Menunggu ${counts.draf}` },
                        { key: "dijadwalkan", label: `Terjadwal ${counts.dijadwalkan}` },
                        { key: "selesai", label: `Selesai ${counts.selesai}` },
                    ]}
                />
            }
        >
            {shown.length === 0 ? (
                <div className="flex flex-col items-center gap-2 py-10 text-center">
                    <span className="flex h-11 w-11 items-center justify-center rounded-full bg-surface-muted">
                        <UploadCloud className="h-5 w-5 text-text-muted" />
                    </span>
                    <p className="text-[13px] font-medium text-text-primary">{plans.length === 0 ? "Belum ada upload" : "Tidak ada upload di kategori ini"}</p>
                    <p className="max-w-sm text-[12px] text-text-muted">Upload pertama akan muncul di sini lengkap dengan draf caption, jam tayang, dan status tiap platform.</p>
                </div>
            ) : (
                <ul className="space-y-4">
                    {shown.map((p) => (
                        <PlanCard key={p.id} plan={p} canEdit={canEdit} />
                    ))}
                </ul>
            )}
        </SectionCard>
    );
}

function PlanCard({ plan, canEdit }: { plan: Plan; canEdit: boolean }) {
    const composing = plan.status === "menyusun";
    const status = PLAN_STATUS[plan.status];
    const hasPublished = plan.slots.some((s) => s.post?.status === "published");
    const cover = plan.media[0];

    return (
        <li className="overflow-hidden rounded-xl border border-border-subtle">
            <div className="flex flex-wrap items-start gap-3.5 border-b border-border-subtle bg-surface-muted/30 p-3.5">
                <div className="relative h-16 w-14 shrink-0 overflow-hidden rounded-lg bg-slate-900/90 ring-1 ring-border-subtle">
                    {cover ? (
                        cover.type === "video" ? (
                            <video src={`${cover.url}#t=0.5`} muted playsInline preload="metadata" className="h-full w-full object-cover" />
                        ) : (
                            <img src={cover.url} alt="" className="h-full w-full object-cover" loading="lazy" />
                        )
                    ) : (
                        <div className="flex h-full w-full items-center justify-center bg-surface-muted">
                            <Type className="h-5 w-5 text-text-muted" />
                        </div>
                    )}
                    {plan.media.length > 1 && <span className="absolute right-1 bottom-1 rounded bg-black/65 px-1 text-[10px] font-medium text-white">+{plan.media.length - 1}</span>}
                </div>
                <div className="min-w-0 flex-1">
                    <div className="flex flex-wrap items-center gap-2">
                        <p className="text-[14px] font-semibold text-text-primary">{plan.title ?? "Tanpa judul"}</p>
                        <Pill tone="bg-surface text-text-muted ring-border-subtle">{plan.kind_label}</Pill>
                        <Pill tone={status.tone}>{status.text}</Pill>
                    </div>
                    <p className="mt-1 text-[12px] text-text-muted">
                        Dibuat {wib(plan.created_at)}
                        {plan.creator ? ` oleh ${plan.creator}` : ""}
                        {!composing && plan.ai_engine ? ` · ${ENGINE_LABEL[plan.ai_engine] ?? "Caption dari AI"}` : ""}
                        {plan.kind === "video" && plan.item_approved === false ? " · Konten belum APPROVED" : ""}
                    </p>
                    {composing && (
                        <p className="mt-1.5 inline-flex items-center gap-1.5 text-[12px] text-sky-800">
                            <Loader2 className="h-3.5 w-3.5 animate-spin" />
                            {plan.status_message ?? "AI sedang menonton video."}
                        </p>
                    )}
                    {!composing && plan.status_message && <p className="mt-1 text-[12px] text-amber-700">{plan.status_message}</p>}
                    {plan.video_summary && <p className="mt-1.5 text-[12px] leading-relaxed text-text-muted">Isi video menurut AI: {plan.video_summary}</p>}
                </div>
                {hasPublished && (
                    <button type="button" className={btn.secondary} onClick={() => router.post(`/agen/jadwal/plans/${plan.id}/stats`, {}, { preserveScroll: true })}>
                        <BarChart3 />
                        Perbarui views
                    </button>
                )}
            </div>
            <div className="grid gap-3 p-3.5 lg:grid-cols-2">
                {plan.slots.map((s) => (
                    <SlotPanel key={s.id} slot={s} canEdit={canEdit && !composing} kind={plan.kind} />
                ))}
            </div>
        </li>
    );
}

function SlotPanel({ slot, canEdit, kind }: { slot: Slot; canEdit: boolean; kind: Kind }) {
    const editable = canEdit && slot.status === "draf";
    const form = useForm({
        caption: slot.caption ?? "",
        date: slot.date ?? "",
        time: slot.time ?? "",
        first_comment: slot.first_comment ?? "",
        format: slot.format ?? "",
    });
    const [tiktok, setTiktok] = useState({ privacy_level: "", allow_comment: true, allow_duet: false, allow_stitch: false, brand_organic: false, brand_content: false, consent: false });
    const [privacy, setPrivacy] = useState<string[] | null>(null);
    const [tiktokError, setTiktokError] = useState("");
    const [expanded, setExpanded] = useState(false);
    const fmt = form.data.format || slot.format || "";
    const direct = slot.platform === "tiktok" && fmt !== "draf";
    const canComment = ["instagram", "facebook"].includes(slot.platform) && ["reels", "feed"].includes(fmt);
    const isStory = fmt === "story";

    const loadCreator = async () => {
        setTiktokError("");
        const res = await fetch("/agen/jadwal/tiktok-creator", { credentials: "same-origin", headers: { Accept: "application/json", "X-Requested-With": "XMLHttpRequest" } });
        const data = (await res.json().catch(() => ({}))) as { message?: string; creator?: { privacy_level_options: string[] } };
        if (!res.ok || !data.creator) {
            setTiktokError(data.message ?? "Info akun TikTok tidak bisa dibaca.");
            return;
        }
        setPrivacy(data.creator.privacy_level_options);
    };

    const save = (then?: () => void) => form.put(`/agen/upload/slots/${slot.id}`, { preserveScroll: true, onSuccess: () => then?.() });
    const approve = () => {
        const run = () => router.post(`/agen/upload/slots/${slot.id}/approve`, direct ? { tiktok } : {}, { preserveScroll: true });
        if (form.isDirty) save(run);
        else run();
    };

    const post = slot.post;
    const postStatus = post ? (fmt === "draf" && post.status === "published" ? { text: "Masuk draf TikTok", tone: POST_STATUS.published.tone } : POST_STATUS[post.status]) : null;
    const pill =
        slot.status === "draf"
            ? { text: "Menunggu persetujuan", tone: "bg-amber-50 text-amber-800 ring-amber-200" }
            : slot.status === "ditolak"
              ? { text: "Ditolak", tone: "bg-slate-100 text-slate-600 ring-slate-200" }
              : (postStatus ?? { text: "Terjadwal", tone: POST_STATUS.scheduled.tone });

    return (
        <div className="rounded-xl border border-border-subtle bg-surface p-3.5">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <p className="flex items-center gap-2 text-[13px] font-semibold text-text-primary">
                    <span className={`h-2 w-2 rounded-full ${DOT[slot.platform]}`} />
                    {slot.label}
                    <span className="rounded-md bg-surface-muted px-1.5 py-0.5 text-[11px] font-medium text-text-muted">{slot.format_label}</span>
                </p>
                <Pill tone={pill.tone}>{pill.text}</Pill>
            </div>

            {editable ? (
                <div className="mt-3 space-y-3">
                    {slot.formats.length > 1 && (
                        <Segmented label={`Format ${slot.label}`} value={fmt} onChange={(v) => form.setData("format", v)} options={slot.formats} />
                    )}
                    <div className="grid grid-cols-2 gap-2">
                        <div>
                            <label className={label}>
                                <CalendarDays className="mr-1 inline h-3 w-3" />
                                Tanggal
                            </label>
                            <input type="date" className={field} value={form.data.date} onChange={(e) => form.setData("date", e.target.value)} />
                        </div>
                        <div>
                            <label className={label}>
                                <Clock className="mr-1 inline h-3 w-3" />
                                Jam WIB
                            </label>
                            <input type="time" className={field} value={form.data.time} onChange={(e) => form.setData("time", e.target.value)} />
                        </div>
                    </div>
                    {isStory ? (
                        <p className="rounded-lg bg-surface-muted/60 px-3 py-2 text-[12px] text-text-muted">Story tidak memakai caption dan hilang setelah 24 jam.</p>
                    ) : (
                        <div>
                            <label className={`${label} flex justify-between`}>
                                <span>Caption</span>
                                <span className={form.data.caption.length > slot.caption_max ? "text-red-700" : ""}>
                                    {form.data.caption.length}/{slot.caption_max}
                                </span>
                            </label>
                            <textarea rows={5} maxLength={slot.caption_max} className={field} value={form.data.caption} onChange={(e) => form.setData("caption", e.target.value)} />
                        </div>
                    )}
                    {canComment && (
                        <div>
                            <label className={`${label} flex items-center gap-1`}>
                                <MessageCircle className="h-3 w-3" />
                                Komentar pertama, boleh kosong
                            </label>
                            <textarea
                                rows={2}
                                maxLength={2200}
                                className={field}
                                value={form.data.first_comment}
                                onChange={(e) => form.setData("first_comment", e.target.value)}
                                placeholder="Contoh: Link produk ada di sini, cek keranjang kuning"
                            />
                            <p className="mt-1 text-[11px] text-text-muted">Dikirim sekali setelah postingan tayang, isinya persis seperti yang disetujui.</p>
                        </div>
                    )}
                    {slot.platform === "tiktok" && fmt === "draf" && (
                        <p className="flex items-start gap-1.5 rounded-lg bg-surface-muted/60 px-3 py-2 text-[12px] text-text-muted">
                            <Inbox className="mt-px h-3.5 w-3.5 shrink-0" />
                            Pada jam ini video atau foto dikirim ke kotak draf aplikasi TikTok. Host menambah musik lalu memposting sendiri.
                        </p>
                    )}
                    {direct && (
                        <div className="space-y-2 rounded-lg bg-surface-muted/60 p-3 text-[12px]">
                            {privacy === null ? (
                                <button type="button" className={btn.secondary} onClick={loadCreator}>
                                    Muat pilihan privasi TikTok
                                </button>
                            ) : (
                                <select className={field} value={tiktok.privacy_level} onChange={(e) => setTiktok({ ...tiktok, privacy_level: e.target.value })}>
                                    <option value="">Pilih siapa yang boleh melihat</option>
                                    {privacy.map((o) => (
                                        <option key={o} value={o}>
                                            {PRIVACY_LABEL[o] ?? o}
                                        </option>
                                    ))}
                                </select>
                            )}
                            <div className="flex flex-wrap gap-x-4 gap-y-1">
                                {(kind === "video" ? (["allow_comment", "allow_duet", "allow_stitch"] as const) : (["allow_comment"] as const)).map((k) => (
                                    <label key={k} className="inline-flex items-center gap-1.5">
                                        <input type="checkbox" checked={tiktok[k]} onChange={(e) => setTiktok({ ...tiktok, [k]: e.target.checked })} />
                                        {k === "allow_comment" ? "Komentar" : k === "allow_duet" ? "Duet" : "Stitch"}
                                    </label>
                                ))}
                            </div>
                            <label className="flex items-start gap-1.5">
                                <input type="checkbox" className="mt-0.5" checked={tiktok.consent} onChange={(e) => setTiktok({ ...tiktok, consent: e.target.checked })} />
                                Saya setuju dengan Music Usage Confirmation TikTok.
                            </label>
                            {tiktokError && <p className="text-red-700">{tiktokError}</p>}
                        </div>
                    )}
                    <div className="flex flex-wrap gap-2 pt-0.5">
                        <button type="button" className={btn.primary} onClick={approve} disabled={form.processing}>
                            <Check />
                            Setujui dan jadwalkan
                        </button>
                        {form.isDirty && (
                            <button type="button" className={btn.secondary} onClick={() => save()} disabled={form.processing}>
                                Simpan
                            </button>
                        )}
                        <button type="button" className={btn.ghost} onClick={() => router.post(`/agen/jadwal/slots/${slot.id}/reject`, {}, { preserveScroll: true })}>
                            <X />
                            Tolak
                        </button>
                    </div>
                </div>
            ) : (
                <div className="mt-2.5 space-y-2 text-[12.5px]">
                    <p className="flex items-center gap-1.5 font-medium text-text-primary">
                        <CalendarDays className="h-3.5 w-3.5 text-text-muted" />
                        {slot.when ? `${slot.when} WIB` : "Jam belum diisi"}
                    </p>
                    {slot.caption && !isStory && (
                        <div>
                            <p className={`whitespace-pre-line text-text-muted ${expanded ? "" : "line-clamp-3"}`}>{slot.caption}</p>
                            {slot.caption.length > 160 && (
                                <button type="button" className="mt-0.5 text-[11.5px] font-medium text-navy hover:underline" onClick={() => setExpanded(!expanded)}>
                                    {expanded ? "Ringkas" : "Lihat semua"}
                                </button>
                            )}
                        </div>
                    )}
                    {slot.first_comment && (
                        <p className="flex items-start gap-1.5 text-text-muted">
                            <MessageCircle className="mt-0.5 h-3.5 w-3.5 shrink-0" />
                            <span>
                                Komentar pertama:{" "}
                                {slot.first_comment_status === "terkirim"
                                    ? "terkirim"
                                    : slot.first_comment_status === "gagal"
                                      ? `gagal, ${slot.first_comment_error ?? ""}`
                                      : slot.first_comment_status === "dilewati"
                                        ? (slot.first_comment_error ?? "tidak dikirim")
                                        : "dikirim setelah tayang"}
                            </span>
                        </p>
                    )}
                    {post?.url && (
                        <a href={post.url} target="_blank" rel="noreferrer" className="inline-flex items-center gap-1 font-medium text-navy hover:underline">
                            Buka postingan <ExternalLink className="h-3 w-3" />
                        </a>
                    )}
                    {post?.error && <p className="rounded-lg bg-red-50 px-3 py-2 text-red-800">{post.error}</p>}
                    {canEdit && post?.broadcast_id && ["failed", "scheduled"].includes(post.status) && (
                        <div className="flex flex-wrap gap-2">
                            {post.status === "failed" && (
                                <button type="button" className={btn.secondary} onClick={() => router.post(`/agen/jadwal/broadcasts/${post.broadcast_id}/retry`, {}, { preserveScroll: true })}>
                                    <RotateCcw />
                                    Coba lagi
                                </button>
                            )}
                            <button
                                type="button"
                                className={btn.danger}
                                onClick={() => {
                                    if (window.confirm("Batalkan postingan ini?")) router.post(`/agen/jadwal/broadcasts/${post.broadcast_id}/cancel`, {}, { preserveScroll: true });
                                }}
                            >
                                <Trash2 />
                                Batalkan
                            </button>
                        </div>
                    )}
                    {post?.status === "published" && fmt !== "draf" && (
                        <p className="text-text-muted tabular-nums">
                            Views {slot.views?.toLocaleString("id-ID") ?? "-"} · Suka {slot.likes?.toLocaleString("id-ID") ?? "-"} · Komentar {slot.comments?.toLocaleString("id-ID") ?? "-"}
                        </p>
                    )}
                </div>
            )}
            {slot.reason && slot.status === "draf" && <p className="mt-2.5 border-t border-border-subtle pt-2 text-[11.5px] leading-relaxed text-text-muted">Alasan jam: {slot.reason}</p>}
        </div>
    );
}

/* ------------------------------------------------------------------ */
/* Spreadsheet                                                         */
/* ------------------------------------------------------------------ */

function SpreadsheetCard({ sheet, canEdit }: Props) {
    const form = useForm({ sheet: sheet.sheet_url ?? "" });

    return (
        <SectionCard
            title="Spreadsheet jadwal konten"
            subtitle="Berisi data jadwal saja, tanpa file video. Tab Meta dibagi Facebook, Instagram, dan Threads. Tab TikTok terpisah."
        >
            <div className="grid items-start gap-4 lg:grid-cols-2">
                <div className="rounded-xl border border-border-subtle p-4">
                    <p className="flex items-center gap-2 text-[13.5px] font-semibold text-text-primary">
                        <FileSpreadsheet className="h-4 w-4 text-emerald-700" />
                        Excel
                    </p>
                    <p className="mt-1 text-[12.5px] leading-relaxed text-text-muted">
                        File terbaru dibuat saat diunduh. Kolomnya tanggal, hari, jam, judul, jenis, caption, PIC, status, link tayang, dan views.
                    </p>
                    <a href="/agen/upload/spreadsheet" className={`${btn.secondary} mt-3`}>
                        <Download />
                        Unduh Excel
                    </a>
                </div>

                <div className="rounded-xl border border-border-subtle p-4">
                    <div className="flex flex-wrap items-center justify-between gap-2">
                        <p className="flex items-center gap-2 text-[13.5px] font-semibold text-text-primary">
                            <FileSpreadsheet className="h-4 w-4 text-green-600" />
                            Google Sheets otomatis
                        </p>
                        {sheet.ready ? (
                            <Pill tone="bg-emerald-50 text-emerald-800 ring-emerald-200">
                                <Check className="h-3 w-3" />
                                Tersambung
                            </Pill>
                        ) : (
                            <Pill tone="bg-slate-100 text-slate-600 ring-slate-200">Belum tersambung</Pill>
                        )}
                    </div>
                    <p className="mt-1 text-[12.5px] leading-relaxed text-text-muted">Diisi ulang dari sistem tiap 10 menit. Perubahan di Sheets tidak masuk ke sistem.</p>

                    {sheet.ready ? (
                        <p className="mt-2 text-[12px] text-text-muted">{sheet.synced_at ? `Terakhir diperbarui ${wib(sheet.synced_at)}.` : "Belum pernah diperbarui."}</p>
                    ) : (
                        <ol className="mt-3 list-decimal space-y-1.5 pl-4 text-[12px] leading-relaxed text-text-muted">
                            <li className={sheet.has_key ? "text-emerald-700" : ""}>
                                Buat akun layanan di Google Cloud, aktifkan Google Sheets API, lalu unduh kunci JSON-nya.
                            </li>
                            <li className={sheet.has_key ? "text-emerald-700" : ""}>
                                Pasang file itu sendiri di server sebagai <span className="font-mono text-[11.5px]">storage/app/private/google-sheets.json</span>. Jangan dikirim lewat halaman atau chat.
                            </li>
                            <li>
                                Bagikan Google Sheets ke email akun layanan sebagai Editor
                                {sheet.client_email ? (
                                    <>
                                        : <span className="font-mono text-[11.5px] break-all text-text-primary">{sheet.client_email}</span>
                                    </>
                                ) : (
                                    ". Email muncul di sini setelah kunci dipasang"
                                )}
                                .
                            </li>
                            <li className={sheet.sheet_id ? "text-emerald-700" : ""}>Tempel tautan Google Sheets di bawah.</li>
                        </ol>
                    )}
                    {sheet.error && <p className="mt-2 rounded-lg bg-red-50 px-3 py-2 text-[12px] text-red-800">{sheet.error}</p>}

                    {canEdit && (
                        <form
                            className="mt-3 flex flex-col gap-2 sm:flex-row"
                            onSubmit={(e) => {
                                e.preventDefault();
                                form.post("/agen/upload/sheets", { preserveScroll: true });
                            }}
                        >
                            <input className={field} placeholder="https://docs.google.com/spreadsheets/d/..." value={form.data.sheet} onChange={(e) => form.setData("sheet", e.target.value)} />
                            <div className="flex shrink-0 gap-2">
                                <button type="submit" className={btn.primary} disabled={form.processing}>
                                    Simpan
                                </button>
                                {sheet.ready && (
                                    <button type="button" className={btn.secondary} onClick={() => router.post("/agen/upload/sheets/sync", {}, { preserveScroll: true })}>
                                        <RefreshCw />
                                        Perbarui
                                    </button>
                                )}
                            </div>
                        </form>
                    )}
                </div>
            </div>
        </SectionCard>
    );
}
