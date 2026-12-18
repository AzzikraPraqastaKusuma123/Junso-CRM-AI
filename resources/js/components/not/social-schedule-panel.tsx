import {
    AlertTriangle,
    CalendarClock,
    CheckCircle2,
    ExternalLink,
    Loader2,
    Pencil,
    RefreshCw,
    Sparkles,
    Trash2,
    Upload,
    X,
} from "lucide-react";
import { useCallback, useEffect, useMemo, useRef, useState } from "react";

type Platform = "instagram" | "facebook" | "tiktok";

const PLATFORMS: Platform[] = ["instagram", "facebook", "tiktok"];

const PLATFORM_LABEL: Record<Platform, string> = {
    instagram: "Instagram",
    facebook: "Facebook",
    tiktok: "TikTok",
};

const PLATFORM_DOT: Record<Platform, string> = {
    instagram: "bg-pink-500",
    facebook: "bg-blue-600",
    tiktok: "bg-slate-900",
};

const STATUS_STYLE: Record<string, string> = {
    scheduled: "border-sky-200 bg-sky-50 text-sky-800",
    publishing: "border-amber-200 bg-amber-50 text-amber-800",
    prepared: "border-indigo-200 bg-indigo-50 text-indigo-800",
    processing: "border-amber-200 bg-amber-50 text-amber-800",
    published: "border-emerald-200 bg-emerald-50 text-emerald-800",
    failed: "border-rose-200 bg-rose-50 text-rose-700",
    cancelled: "border-border-subtle bg-surface-muted text-text-muted",
};

const PRIVACY_LABEL: Record<string, string> = {
    PUBLIC_TO_EVERYONE: "Semua orang",
    MUTUAL_FOLLOW_FRIENDS: "Teman yang saling follow",
    FOLLOWER_OF_CREATOR: "Pengikut",
    SELF_ONLY: "Hanya saya",
};

type TikTokSettings = {
    privacy_level: string | null;
    allow_comment: boolean;
    allow_duet: boolean;
    allow_stitch: boolean;
    brand_organic: boolean;
    brand_content: boolean;
    creator_nickname?: string | null;
};

type SocialPostRow = {
    id: number;
    platform: Platform;
    label: string;
    scheduled_at: string;
    date: string;
    time: string;
    caption: string | null;
    status: string;
    status_label: string;
    post_url: string | null;
    last_error: string | null;
    published_at: string | null;
    editable: boolean;
    tiktok: TikTokSettings | null;
};

type VideoInfo = {
    name: string;
    size: number;
    mime: string;
    extension: string;
    duration: number | null;
    width: number | null;
    height: number | null;
    url: string;
    uploaded_at: string | null;
};

type SocialPayload = {
    item: {
        id: number;
        title: string;
        approved: boolean;
        caption: string | null;
        post_date: string | null;
        platforms: Platform[];
    };
    can_edit: boolean;
    today: string;
    video: VideoInfo | null;
    posts: SocialPostRow[];
    connections: Record<Platform, { ready: boolean; account: string | null }>;
    publish_enabled_here: boolean;
    limits: {
        video_max_mb: number;
        facebook_min_seconds: number;
        facebook_max_seconds: number;
        instagram_max_seconds: number;
        instagram_max_width: number;
        facebook_min_short_side: number;
        facebook_min_long_side: number;
        daily_limit: Partial<Record<Platform, number>>;
        caption_max: Record<Platform, number>;
    };
};

type Suggestion = {
    time: string | null;
    alternatives: string[];
    reason: string;
};

type Creator = {
    nickname: string;
    username: string;
    privacy_level_options: string[];
    comment_disabled: boolean;
    duet_disabled: boolean;
    stitch_disabled: boolean;
    max_video_post_duration_sec: number;
};

type Draft = {
    time: string;
    timeTouched: boolean;
    caption: string;
    tiktok: TikTokSettings & { promo: boolean; consent: boolean };
};

const ACTIVE = [
    "scheduled",
    "publishing",
    "prepared",
    "processing",
    "published",
];

const SOCIAL_CHANGED_EVENT = "social-schedule-changed";

const PLATFORM_SHORT: Record<Platform, string> = {
    instagram: "IG",
    facebook: "FB",
    tiktok: "TT",
};

const inputCls =
    "w-full rounded-lg border border-border-subtle bg-surface px-2.5 py-1.5 text-xs outline-none focus:border-navy";

function readXsrf(): string {
    const m = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);
    return m ? decodeURIComponent(m[1]) : "";
}

async function request<T>(
    method: string,
    url: string,
    body?: unknown,
): Promise<{
    ok: boolean;
    data: T & { message?: string; errors?: Record<string, string[]> };
}> {
    const res = await fetch(url, {
        method,
        headers: {
            Accept: "application/json",
            "X-Requested-With": "XMLHttpRequest",
            "X-XSRF-TOKEN": readXsrf(),
            ...(body !== undefined && !(body instanceof FormData)
                ? { "Content-Type": "application/json" }
                : {}),
        },
        credentials: "same-origin",
        body:
            body === undefined
                ? undefined
                : body instanceof FormData
                  ? body
                  : JSON.stringify(body),
    });
    let data: T & { message?: string; errors?: Record<string, string[]> };
    try {
        data = await res.json();
    } catch {
        data = { message: `Server membalas HTTP ${res.status}.` } as T & {
            message?: string;
        };
    }
    return { ok: res.ok, data };
}

function errorText(data: {
    message?: string;
    errors?: Record<string, string[]>;
}): string {
    const first = data.errors ? Object.values(data.errors)[0]?.[0] : undefined;
    return first ?? data.message ?? "Terjadi kesalahan.";
}

function formatSize(bytes: number): string {
    return `${(bytes / 1024 / 1024).toFixed(1)} MB`;
}

function formatDuration(sec: number | null): string {
    if (sec === null || Number.isNaN(sec)) return "durasi tidak terbaca";
    const s = Math.round(sec);
    return `${Math.floor(s / 60)}:${String(s % 60).padStart(2, "0")} menit`;
}

function formatDateId(date: string): string {
    const d = new Date(`${date}T00:00:00`);
    return d.toLocaleDateString("id-ID", {
        weekday: "long",
        day: "numeric",
        month: "short",
        year: "numeric",
    });
}

function readVideoMeta(file: File): Promise<{
    duration: number | null;
    width: number | null;
    height: number | null;
}> {
    return new Promise((resolve) => {
        const url = URL.createObjectURL(file);
        const el = document.createElement("video");
        el.preload = "metadata";
        const done = (v: {
            duration: number | null;
            width: number | null;
            height: number | null;
        }) => {
            URL.revokeObjectURL(url);
            resolve(v);
        };
        const timer = window.setTimeout(
            () => done({ duration: null, width: null, height: null }),
            8000,
        );
        el.onloadedmetadata = () => {
            window.clearTimeout(timer);
            done({
                duration: Number.isFinite(el.duration) ? el.duration : null,
                width: el.videoWidth || null,
                height: el.videoHeight || null,
            });
        };
        el.onerror = () => {
            window.clearTimeout(timer);
            done({ duration: null, width: null, height: null });
        };
        el.src = url;
    });
}

function emptyDraft(caption: string): Draft {
    return {
        time: "",
        timeTouched: false,
        caption,
        tiktok: {
            privacy_level: null,
            allow_comment: false,
            allow_duet: false,
            allow_stitch: false,
            brand_organic: false,
            brand_content: false,
            promo: false,
            consent: false,
        },
    };
}

/** Masalah durasi atau format video untuk satu platform, atau null bila aman. */
function videoProblem(
    platform: Platform,
    video: VideoInfo | null,
    limits: SocialPayload["limits"],
    creator: Creator | null,
): string | null {
    if (!video) return "Unggah video dulu.";
    if (platform !== "tiktok" && !["mp4", "mov"].includes(video.extension)) {
        return `${PLATFORM_LABEL[platform]} hanya menerima video MP4 atau MOV.`;
    }
    const w = video.width;
    const h = video.height;
    if (platform === "facebook" && w && h) {
        const short = Math.min(w, h);
        const long = Math.max(w, h);
        if (
            short < limits.facebook_min_short_side ||
            long < limits.facebook_min_long_side
        ) {
            return `Resolusi video terlalu kecil untuk Reels Facebook: ${w}x${h}. Minimal 540x960, disarankan 1080x1920.`;
        }
        if (long / short > 16 / 9 + 0.01) {
            return `Rasio video ${w}x${h} tidak diterima Reels Facebook. Rasio harus antara 16:9 dan 9:16, disarankan tegak 9:16.`;
        }
    }
    if (platform === "instagram" && w && w > limits.instagram_max_width) {
        return `Lebar video Reels Instagram maksimal ${limits.instagram_max_width} piksel. Video ini ${w} piksel.`;
    }
    const d = video.duration;
    if (d === null) return null;
    if (
        platform === "facebook" &&
        (d < limits.facebook_min_seconds || d > limits.facebook_max_seconds)
    ) {
        return `Reels Facebook hanya untuk video ${limits.facebook_min_seconds} sampai ${limits.facebook_max_seconds} detik. Video ini ${Math.round(d)} detik.`;
    }
    if (
        platform === "instagram" &&
        (d < 3 || d > limits.instagram_max_seconds)
    ) {
        return "Reels Instagram hanya untuk video 3 detik sampai 15 menit.";
    }
    if (
        platform === "tiktok" &&
        creator &&
        creator.max_video_post_duration_sec > 0 &&
        d > creator.max_video_post_duration_sec
    ) {
        return `Akun TikTok ini hanya bisa posting video sampai ${creator.max_video_post_duration_sec} detik.`;
    }
    return null;
}

export function SocialSchedulePanel({
    itemId,
    canEdit,
}: {
    itemId: number;
    canEdit: boolean;
}) {
    const base = `/tasks/content-planner/items/${itemId}/social`;
    const [data, setData] = useState<SocialPayload | null>(null);
    const [loadError, setLoadError] = useState<string | null>(null);
    const [notice, setNotice] = useState<{
        type: "ok" | "error";
        text: string;
    } | null>(null);
    const [formOpen, setFormOpen] = useState(false);
    const [editing, setEditing] = useState<SocialPostRow | null>(null);

    const loadedOnce = useRef(false);
    const load = useCallback(async () => {
        const res = await request<SocialPayload>("GET", base);
        if (res.ok) {
            setData(res.data);
            setLoadError(null);
            // Beri tahu kalender dan daftar Content Planner agar tanda jadwalnya ikut diperbarui.
            if (loadedOnce.current) {
                window.dispatchEvent(new Event(SOCIAL_CHANGED_EVENT));
            }
            loadedOnce.current = true;
        } else {
            setLoadError(errorText(res.data));
        }
    }, [base]);

    useEffect(() => {
        void load();
    }, [load]);

    // Selama ada video yang diproses platform, segarkan status tiap 20 detik.
    const hasRunning = !!data?.posts.some((p) =>
        ["publishing", "prepared", "processing"].includes(p.status),
    );
    useEffect(() => {
        if (!hasRunning) return;
        const t = window.setInterval(() => void load(), 20000);
        return () => window.clearInterval(t);
    }, [hasRunning, load]);

    if (loadError) {
        return (
            <div className="rounded-xl border border-rose-200 bg-rose-50 p-3 text-xs text-rose-700">
                Jadwal posting otomatis gagal dimuat: {loadError}
            </div>
        );
    }
    if (!data) {
        return (
            <div className="flex items-center gap-2 rounded-xl border border-border-subtle p-3 text-xs text-text-muted">
                <Loader2 className="h-3.5 w-3.5 animate-spin" />
                Memuat jadwal posting otomatis...
            </div>
        );
    }

    const editable = canEdit && data.can_edit;
    const activePlatforms = new Set(
        data.posts
            .filter((p) => ACTIVE.includes(p.status))
            .map((p) => p.platform),
    );
    const freePlatforms = PLATFORMS.filter((p) => !activePlatforms.has(p));

    const act = async (
        method: string,
        url: string,
        okText: string,
        confirmText?: string,
    ) => {
        if (confirmText && !window.confirm(confirmText)) return;
        const res = await request<unknown>(method, url);
        setNotice(
            res.ok
                ? { type: "ok", text: okText }
                : { type: "error", text: errorText(res.data) },
        );
        await load();
    };

    return (
        <div className="space-y-3 rounded-xl border border-border-subtle p-3">
            <div className="flex flex-wrap items-start justify-between gap-2">
                <div>
                    <p className="flex items-center gap-1.5 text-[11px] font-bold text-text-primary uppercase">
                        <CalendarClock className="h-3.5 w-3.5 text-navy" />
                        Posting Otomatis
                    </p>
                    <p className="mt-0.5 text-[11px] text-text-muted">
                        Satu video bisa tayang di Instagram, Facebook, dan
                        TikTok pada jam yang berbeda-beda.
                    </p>
                    <ol className="mt-1 flex flex-wrap gap-x-3 gap-y-0.5 text-[10px] font-semibold text-text-muted">
                        <li>1. Unggah video</li>
                        <li>2. Pilih tanggal, platform, dan jam</li>
                        <li>3. CRM memposting otomatis tepat jamnya</li>
                    </ol>
                </div>
                {editable &&
                    !formOpen &&
                    !editing &&
                    freePlatforms.some((p) => data.connections[p].ready) && (
                        <button
                            type="button"
                            onClick={() => {
                                setNotice(null);
                                setFormOpen(true);
                            }}
                            className="inline-flex items-center gap-1 rounded-lg bg-navy px-2.5 py-1.5 text-[11px] font-semibold text-white hover:bg-navy-hover"
                        >
                            <CalendarClock className="h-3.5 w-3.5" />
                            Jadwalkan Posting
                        </button>
                    )}
            </div>

            <ConnectionStatus connections={data.connections} />

            {!data.publish_enabled_here && (
                <p className="flex items-start gap-1.5 rounded-lg bg-amber-50 px-2.5 py-1.5 text-[11px] text-amber-800">
                    <AlertTriangle className="mt-0.5 h-3.5 w-3.5 shrink-0" />
                    Mesin posting tidak aktif di server ini, jadi jadwal yang
                    dibuat di sini tidak akan diposting. Posting otomatis
                    berjalan di server hosting.
                </p>
            )}

            {notice && (
                <p
                    className={`rounded-lg px-2.5 py-1.5 text-[11px] ${notice.type === "ok" ? "bg-emerald-50 text-emerald-800" : "bg-rose-50 text-rose-700"}`}
                >
                    {notice.text}
                </p>
            )}

            <VideoBlock
                base={base}
                video={data.video}
                editable={editable}
                maxMb={data.limits.video_max_mb}
                cleanedUp={
                    !data.video &&
                    data.posts.some((p) => p.status === "published")
                }
                onChanged={async (text, type) => {
                    setNotice({ type, text });
                    await load();
                }}
            />

            {data.posts.length > 0 && (
                <ul className="space-y-1.5">
                    {data.posts.map((p) => (
                        <li
                            key={p.id}
                            className="rounded-lg border border-border-subtle bg-surface px-2.5 py-2 text-xs"
                        >
                            <div className="flex flex-wrap items-center justify-between gap-2">
                                <div className="flex min-w-0 flex-wrap items-center gap-2">
                                    <span className="inline-flex items-center gap-1.5 font-semibold text-text-primary">
                                        <span
                                            className={`h-2 w-2 rounded-full ${PLATFORM_DOT[p.platform]}`}
                                        />
                                        {p.label}
                                    </span>
                                    <span className="text-text-muted">
                                        {formatDateId(p.date)}, {p.time} WIB
                                    </span>
                                    <span
                                        className={`rounded-full border px-2 py-0.5 text-[10px] font-bold ${STATUS_STYLE[p.status] ?? STATUS_STYLE.cancelled}`}
                                    >
                                        {p.status_label}
                                    </span>
                                    {p.tiktok?.privacy_level && (
                                        <span className="text-[10px] text-text-muted">
                                            Privasi:{" "}
                                            {PRIVACY_LABEL[
                                                p.tiktok.privacy_level
                                            ] ?? p.tiktok.privacy_level}
                                        </span>
                                    )}
                                </div>
                                <div className="flex flex-wrap gap-1">
                                    {p.post_url && (
                                        <a
                                            href={p.post_url}
                                            target="_blank"
                                            rel="noreferrer"
                                            className="inline-flex items-center gap-1 rounded-md border border-emerald-200 bg-emerald-50 px-2 py-1 text-[10px] font-semibold text-emerald-800"
                                        >
                                            <ExternalLink className="h-3 w-3" />
                                            Lihat postingan
                                        </a>
                                    )}
                                    {editable &&
                                        p.editable &&
                                        !editing &&
                                        !formOpen && (
                                            <button
                                                type="button"
                                                onClick={() => {
                                                    setNotice(null);
                                                    setEditing(p);
                                                }}
                                                className="inline-flex items-center gap-1 rounded-md border border-border-subtle px-2 py-1 text-[10px] font-semibold text-text-primary hover:bg-surface-muted"
                                            >
                                                <Pencil className="h-3 w-3" />
                                                Ubah
                                            </button>
                                        )}
                                    {editable && p.status === "failed" && (
                                        <button
                                            type="button"
                                            onClick={() =>
                                                act(
                                                    "POST",
                                                    `${base}/posts/${p.id}/retry`,
                                                    `Posting ${p.label} dijadwalkan ulang.`,
                                                    `Coba posting ulang ke ${p.label}? Pastikan dulu videonya belum tayang di akun ${p.label}, supaya tidak dobel.`,
                                                )
                                            }
                                            className="inline-flex items-center gap-1 rounded-md border border-border-subtle px-2 py-1 text-[10px] font-semibold text-text-primary hover:bg-surface-muted"
                                        >
                                            <RefreshCw className="h-3 w-3" />
                                            Coba lagi
                                        </button>
                                    )}
                                    {editable &&
                                        [
                                            "scheduled",
                                            "prepared",
                                            "failed",
                                        ].includes(p.status) && (
                                            <button
                                                type="button"
                                                onClick={() =>
                                                    act(
                                                        "POST",
                                                        `${base}/posts/${p.id}/cancel`,
                                                        `Jadwal ${p.label} dibatalkan.`,
                                                        p.status === "prepared"
                                                            ? `Video sudah disiapkan di ${p.label}. Batalkan jadwalnya? CRM juga akan menghapus video yang sudah disiapkan di ${p.label} agar tidak ikut tayang.`
                                                            : `Batalkan jadwal posting ${p.label}?`,
                                                    )
                                                }
                                                className="inline-flex items-center gap-1 rounded-md border border-rose-200 bg-rose-50 px-2 py-1 text-[10px] font-semibold text-rose-700"
                                            >
                                                <X className="h-3 w-3" />
                                                Batalkan
                                            </button>
                                        )}
                                </div>
                            </div>
                            {p.last_error && (
                                <p className="mt-1 text-[11px] text-rose-700">
                                    {p.last_error}
                                </p>
                            )}
                            {p.caption && (
                                <p className="mt-1 line-clamp-2 text-[11px] whitespace-pre-line text-text-muted">
                                    {p.caption}
                                </p>
                            )}
                        </li>
                    ))}
                </ul>
            )}

            {data.posts.length === 0 && !formOpen && (
                <p className="text-[11px] text-text-muted">
                    Belum ada jadwal posting otomatis untuk konten ini.
                </p>
            )}

            {editable && (formOpen || editing) && (
                <ScheduleForm
                    key={editing ? `edit-${editing.id}` : "new"}
                    base={base}
                    data={data}
                    editing={editing}
                    freePlatforms={freePlatforms}
                    onClose={() => {
                        setFormOpen(false);
                        setEditing(null);
                    }}
                    onSaved={async (text) => {
                        setFormOpen(false);
                        setEditing(null);
                        setNotice({ type: "ok", text });
                        await load();
                    }}
                />
            )}
        </div>
    );
}

/** Platform mana yang siap diposting, dan siapa yang harus menyambungkan bila belum. */
function ConnectionStatus({
    connections,
}: {
    connections: SocialPayload["connections"];
}) {
    const missing = PLATFORMS.filter((p) => !connections[p].ready);
    const metaMissing = missing.filter((p) => p !== "tiktok");

    return (
        <div className="space-y-1.5">
            <div className="flex flex-wrap gap-1.5">
                {PLATFORMS.map((p) => {
                    const c = connections[p];
                    return (
                        <span
                            key={p}
                            className={`inline-flex items-center gap-1.5 rounded-full border px-2 py-0.5 text-[10px] font-semibold ${c.ready ? "border-emerald-200 bg-emerald-50 text-emerald-800" : "border-border-subtle bg-surface-muted text-text-muted"}`}
                        >
                            <span
                                className={`h-1.5 w-1.5 rounded-full ${PLATFORM_DOT[p]}`}
                            />
                            {PLATFORM_LABEL[p]}
                            {c.ready
                                ? ` siap${c.account ? ` · ${p === "instagram" ? "@" : ""}${c.account}` : ""}`
                                : " belum tersambung"}
                        </span>
                    );
                })}
            </div>
            {missing.length > 0 && (
                <div className="rounded-lg border border-amber-200 bg-amber-50 px-2.5 py-1.5 text-[11px] text-amber-900">
                    <p className="font-semibold">
                        {missing.length === PLATFORMS.length
                            ? "Belum ada platform yang tersambung, jadi jadwal belum bisa dibuat."
                            : `Jadwal hanya bisa dibuat untuk platform yang sudah siap.`}
                    </p>
                    <p className="mt-0.5">
                        Yang bisa menyambungkan: <b>Administrator</b>, di menu
                        Setelan API
                        {metaMissing.length > 0
                            ? `, bagian Meta untuk ${metaMissing.map((p) => PLATFORM_LABEL[p]).join(" dan ")}`
                            : ""}
                        {missing.includes("tiktok")
                            ? `${metaMissing.length > 0 ? "," : ""} bagian TikTok dengan mencentang izin posting video otomatis lalu menyambungkan ulang akun TikTok`
                            : ""}
                        .
                    </p>
                </div>
            )}
        </div>
    );
}

function VideoBlock({
    base,
    video,
    editable,
    maxMb,
    cleanedUp,
    onChanged,
}: {
    base: string;
    video: VideoInfo | null;
    editable: boolean;
    maxMb: number;
    cleanedUp: boolean;
    onChanged: (text: string, type: "ok" | "error") => Promise<void>;
}) {
    const inputRef = useRef<HTMLInputElement>(null);
    const [progress, setProgress] = useState<number | null>(null);

    const upload = async (file: File) => {
        const ext = file.name.split(".").pop()?.toLowerCase() ?? "";
        if (!["mp4", "mov", "webm"].includes(ext)) {
            await onChanged("Format video harus MP4, MOV, atau WebM.", "error");
            return;
        }
        if (file.size > maxMb * 1024 * 1024) {
            await onChanged(`Ukuran video maksimal ${maxMb} MB.`, "error");
            return;
        }

        const meta = await readVideoMeta(file);
        const chunkSize = 1024 * 1024;
        const total = Math.max(1, Math.ceil(file.size / chunkSize));
        const uploadId = `s${Date.now()}_${Math.random().toString(36).slice(2, 10)}`;
        setProgress(0);

        try {
            for (let i = 0; i < total; i++) {
                const fd = new FormData();
                fd.append("upload_id", uploadId);
                fd.append("chunk_index", String(i));
                fd.append("total_chunks", String(total));
                fd.append("file_name", file.name);
                fd.append("file_mime", file.type || "video/mp4");
                if (meta.duration !== null)
                    fd.append("duration", meta.duration.toFixed(2));
                if (meta.width) fd.append("width", String(meta.width));
                if (meta.height) fd.append("height", String(meta.height));
                fd.append(
                    "chunk",
                    file.slice(
                        i * chunkSize,
                        Math.min(file.size, (i + 1) * chunkSize),
                    ),
                    `${file.name}.part`,
                );

                const res = await request<{ complete?: boolean }>(
                    "POST",
                    `${base}/video/chunk`,
                    fd,
                );
                if (!res.ok) {
                    throw new Error(errorText(res.data));
                }
                setProgress(Math.round(((i + 1) / total) * 100));
            }
            await onChanged("Video berhasil diunggah.", "ok");
        } catch (e) {
            await onChanged(
                e instanceof Error ? e.message : "Unggah video gagal.",
                "error",
            );
        } finally {
            setProgress(null);
            if (inputRef.current) inputRef.current.value = "";
        }
    };

    const remove = async () => {
        if (!window.confirm("Hapus video posting konten ini?")) return;
        const res = await request<unknown>("DELETE", `${base}/video`);
        await onChanged(
            res.ok ? "Video dihapus." : errorText(res.data),
            res.ok ? "ok" : "error",
        );
    };

    return (
        <div className="rounded-lg bg-surface-muted/50 p-2.5">
            {cleanedUp && (
                <p className="mb-2 text-[11px] text-text-muted">
                    File video sudah dihapus otomatis dari server 7 hari setelah
                    semua jadwalnya selesai, agar ruang hosting tidak penuh.
                    Unggah lagi bila ingin memposting ulang.
                </p>
            )}
            {video ? (
                <div className="flex flex-col gap-2.5 sm:flex-row">
                    <video
                        src={video.url}
                        controls
                        preload="metadata"
                        className="max-h-56 w-full rounded-lg bg-black sm:w-36"
                    />
                    <div className="min-w-0 flex-1 space-y-1 text-[11px]">
                        <p className="truncate font-semibold text-text-primary">
                            {video.name}
                        </p>
                        <p className="text-text-muted">
                            {formatSize(video.size)} ·{" "}
                            {formatDuration(video.duration)}
                            {video.width && video.height
                                ? ` · ${video.width}×${video.height}`
                                : ""}
                        </p>
                        {video.duration === null && (
                            <p className="text-amber-700">
                                Durasi tidak terbaca browser. Pastikan video
                                Facebook berdurasi 3 sampai 90 detik.
                            </p>
                        )}
                        <p className="text-text-muted">
                            Disimpan sampai 7 hari setelah semua jadwalnya
                            selesai, lalu dihapus otomatis.
                        </p>
                        {editable && (
                            <div className="flex flex-wrap gap-1.5 pt-1">
                                <button
                                    type="button"
                                    disabled={progress !== null}
                                    onClick={() => inputRef.current?.click()}
                                    className="inline-flex items-center gap-1 rounded-md border border-border-subtle bg-surface px-2 py-1 text-[10px] font-semibold text-text-primary hover:bg-surface-muted disabled:opacity-50"
                                >
                                    <Upload className="h-3 w-3" />
                                    Ganti video
                                </button>
                                <button
                                    type="button"
                                    disabled={progress !== null}
                                    onClick={remove}
                                    className="inline-flex items-center gap-1 rounded-md border border-rose-200 bg-rose-50 px-2 py-1 text-[10px] font-semibold text-rose-700 disabled:opacity-50"
                                >
                                    <Trash2 className="h-3 w-3" />
                                    Hapus
                                </button>
                            </div>
                        )}
                    </div>
                </div>
            ) : editable ? (
                <button
                    type="button"
                    disabled={progress !== null}
                    onClick={() => inputRef.current?.click()}
                    className="flex w-full items-center justify-center gap-1.5 rounded-lg border border-dashed border-border-subtle bg-surface px-3 py-3 text-xs font-semibold text-navy hover:bg-surface-muted disabled:opacity-60"
                >
                    <Upload className="h-4 w-4" />
                    Unggah video untuk diposting (MP4, MOV, atau WebM, maksimal{" "}
                    {maxMb} MB)
                </button>
            ) : (
                <p className="text-[11px] text-text-muted">
                    Belum ada video untuk diposting.
                </p>
            )}
            {progress !== null && (
                <div className="mt-2">
                    <div className="h-1.5 overflow-hidden rounded-full bg-border-subtle">
                        <div
                            className="h-full bg-navy transition-all"
                            style={{ width: `${progress}%` }}
                        />
                    </div>
                    <p className="mt-1 text-[10px] text-text-muted">
                        Mengunggah {progress}%
                    </p>
                </div>
            )}
            <input
                ref={inputRef}
                type="file"
                accept="video/mp4,video/quicktime,video/webm,.mp4,.mov,.webm"
                className="hidden"
                onChange={(e) => {
                    const f = e.target.files?.[0];
                    if (f) void upload(f);
                }}
            />
        </div>
    );
}

function ScheduleForm({
    base,
    data,
    editing,
    freePlatforms,
    onClose,
    onSaved,
}: {
    base: string;
    data: SocialPayload;
    editing: SocialPostRow | null;
    freePlatforms: Platform[];
    onClose: () => void;
    onSaved: (text: string) => Promise<void>;
}) {
    const initialDate =
        editing?.date ??
        (data.item.post_date && data.item.post_date >= data.today
            ? data.item.post_date
            : data.today);
    const [date, setDate] = useState(initialDate);
    const [selected, setSelected] = useState<Platform[]>(() =>
        editing
            ? [editing.platform]
            : freePlatforms.filter(
                  (p) =>
                      data.item.platforms.includes(p) &&
                      data.connections[p].ready,
              ),
    );
    const [drafts, setDrafts] = useState<Record<Platform, Draft>>(() => {
        const caption = data.item.caption ?? "";
        const d = {
            instagram: emptyDraft(caption),
            facebook: emptyDraft(caption),
            tiktok: emptyDraft(caption),
        };
        if (editing) {
            d[editing.platform] = {
                time: editing.time,
                timeTouched: true,
                caption: editing.caption ?? "",
                tiktok: {
                    privacy_level: editing.tiktok?.privacy_level ?? null,
                    allow_comment: editing.tiktok?.allow_comment ?? false,
                    allow_duet: editing.tiktok?.allow_duet ?? false,
                    allow_stitch: editing.tiktok?.allow_stitch ?? false,
                    brand_organic: editing.tiktok?.brand_organic ?? false,
                    brand_content: editing.tiktok?.brand_content ?? false,
                    promo: !!(
                        editing.tiktok?.brand_organic ||
                        editing.tiktok?.brand_content
                    ),
                    consent: false,
                },
            };
        }
        return d;
    });
    const [suggestions, setSuggestions] = useState<
        Partial<Record<Platform, Suggestion>>
    >({});
    const [suggesting, setSuggesting] = useState(false);
    const [creator, setCreator] = useState<Creator | null>(null);
    const [creatorError, setCreatorError] = useState<string | null>(null);
    const [saving, setSaving] = useState(false);
    const [errors, setErrors] = useState<Partial<Record<Platform, string>>>({});

    const selectedKey = useMemo(
        () => [...selected].sort().join(","),
        [selected],
    );

    const updateDraft = (p: Platform, patch: Partial<Draft>) =>
        setDrafts((prev) => ({ ...prev, [p]: { ...prev[p], ...patch } }));
    const updateTikTok = (patch: Partial<Draft["tiktok"]>) =>
        setDrafts((prev) => ({
            ...prev,
            tiktok: {
                ...prev.tiktok,
                tiktok: { ...prev.tiktok.tiktok, ...patch },
            },
        }));

    const runSuggest = useCallback(
        async (force: boolean) => {
            if (selected.length === 0 || !date) return;
            setSuggesting(true);
            const params = new URLSearchParams({ date });
            selected.forEach((p) => params.append("platforms[]", p));
            const res = await request<{
                suggestions: Partial<Record<Platform, Suggestion>>;
            }>("GET", `${base}/suggest?${params.toString()}`);
            setSuggesting(false);
            if (!res.ok) return;
            setSuggestions(res.data.suggestions);
            setDrafts((prev) => {
                const next = { ...prev };
                (Object.keys(res.data.suggestions) as Platform[]).forEach(
                    (p) => {
                        const s = res.data.suggestions[p];
                        if (s?.time && (force || !next[p].timeTouched)) {
                            next[p] = {
                                ...next[p],
                                time: s.time,
                                timeTouched: false,
                            };
                        }
                    },
                );
                return next;
            });
        },
        // eslint-disable-next-line react-hooks/exhaustive-deps
        [base, date, selectedKey],
    );

    // Saran jam otomatis setiap tanggal atau pilihan platform berubah. Jam yang sudah diubah manual tidak ditimpa.
    useEffect(() => {
        void runSuggest(false);
    }, [runSuggest]);

    const tiktokOn = selected.includes("tiktok");
    useEffect(() => {
        if (!tiktokOn || creator || !data.connections.tiktok.ready) return;
        void (async () => {
            const res = await request<{ creator: Creator }>(
                "GET",
                `${base}/tiktok-creator`,
            );
            if (res.ok) {
                setCreator(res.data.creator);
                setCreatorError(null);
            } else {
                setCreatorError(errorText(res.data));
            }
        })();
    }, [tiktokOn, creator, base, data.connections.tiktok.ready]);

    const toggle = (p: Platform) =>
        setSelected((prev) =>
            prev.includes(p) ? prev.filter((x) => x !== p) : [...prev, p],
        );

    const blockers = (p: Platform): string | null => {
        if (!data.connections[p].ready) {
            return p === "tiktok"
                ? "Akun TikTok belum tersambung dengan izin posting. Minta Administrator mengaktifkannya di Setelan API."
                : `${PLATFORM_LABEL[p]} belum tersambung. Minta Administrator menyambungkan Meta di Setelan API.`;
        }
        if (p === "tiktok" && creatorError) return creatorError;
        return videoProblem(p, data.video, data.limits, creator);
    };

    const tiktokProblem = (): string | null => {
        const t = drafts.tiktok.tiktok;
        if (!t.privacy_level)
            return "Pilih siapa yang boleh menonton video di TikTok.";
        if (t.promo && !t.brand_organic && !t.brand_content) {
            return "Pilih jenis promosi: brand sendiri atau konten berbayar.";
        }
        if (t.brand_content && t.privacy_level === "SELF_ONLY") {
            return "Konten berbayar tidak boleh diposting dengan privasi Hanya saya.";
        }
        if (!t.consent)
            return "Centang persetujuan Music Usage Confirmation TikTok.";
        return null;
    };

    const save = async () => {
        const nextErrors: Partial<Record<Platform, string>> = {};
        selected.forEach((p) => {
            const b = blockers(p);
            if (b) nextErrors[p] = b;
            else if (!drafts[p].time) nextErrors[p] = "Isi jam posting.";
            else if (p === "tiktok") {
                const tp = tiktokProblem();
                if (tp) nextErrors[p] = tp;
            }
        });
        if (selected.length === 0) {
            setErrors({ instagram: "Pilih minimal satu platform." });
            return;
        }
        setErrors(nextErrors);
        if (Object.keys(nextErrors).length > 0) return;

        setSaving(true);
        const saved: string[] = [];
        const failed: Partial<Record<Platform, string>> = {};
        for (const p of selected) {
            const d = drafts[p];
            const body: Record<string, unknown> = {
                platform: p,
                date,
                time: d.time,
                caption: d.caption,
            };
            if (p === "tiktok") {
                const t = d.tiktok;
                body.tiktok = {
                    privacy_level: t.privacy_level,
                    allow_comment: t.allow_comment,
                    allow_duet: t.allow_duet,
                    allow_stitch: t.allow_stitch,
                    brand_organic: t.promo && t.brand_organic,
                    brand_content: t.promo && t.brand_content,
                    consent: t.consent,
                };
            }
            const res = editing
                ? await request<unknown>(
                      "PUT",
                      `${base}/posts/${editing.id}`,
                      body,
                  )
                : await request<unknown>("POST", `${base}/posts`, body);
            if (res.ok) saved.push(`${PLATFORM_LABEL[p]} ${d.time}`);
            else failed[p] = errorText(res.data);
        }
        setSaving(false);

        if (Object.keys(failed).length === 0) {
            await onSaved(
                editing
                    ? `Jadwal ${saved.join(", ")} WIB disimpan.`
                    : `Jadwal posting disimpan: ${saved.join(", ")} WIB.`,
            );
            return;
        }
        setErrors(failed);
        if (saved.length > 0) {
            setSelected((prev) => prev.filter((p) => failed[p] !== undefined));
        }
    };

    const t = drafts.tiktok.tiktok;

    return (
        <div className="space-y-3 rounded-lg border border-navy/30 bg-surface p-3">
            <div className="flex items-center justify-between">
                <p className="text-xs font-bold text-text-primary">
                    {editing
                        ? `Ubah jadwal ${editing.label}`
                        : "Jadwal posting baru"}
                </p>
                <button
                    type="button"
                    onClick={onClose}
                    aria-label="Tutup"
                    className="rounded-md p-1 text-text-muted hover:bg-surface-muted"
                >
                    <X className="h-3.5 w-3.5" />
                </button>
            </div>

            {!data.item.approved && (
                <p className="rounded-lg bg-amber-50 px-2.5 py-1.5 text-[11px] text-amber-800">
                    Konten harus disetujui (APPROVED) dulu sebelum bisa
                    dijadwalkan.
                </p>
            )}
            {!data.video && (
                <p className="rounded-lg bg-amber-50 px-2.5 py-1.5 text-[11px] text-amber-800">
                    Unggah video konten ini dulu di atas.
                </p>
            )}

            <div className="grid grid-cols-1 gap-2 sm:grid-cols-[180px_1fr]">
                <label className="block">
                    <span className="mb-1 block text-[11px] font-semibold text-text-primary">
                        Tanggal posting
                    </span>
                    <input
                        type="date"
                        value={date}
                        min={data.today}
                        onChange={(e) => setDate(e.target.value)}
                        className={inputCls}
                    />
                </label>
                {!editing && (
                    <div>
                        <span className="mb-1 block text-[11px] font-semibold text-text-primary">
                            Platform
                        </span>
                        <div className="flex flex-wrap gap-1.5">
                            {PLATFORMS.map((p) => {
                                const taken = !freePlatforms.includes(p);
                                const offline = !data.connections[p].ready;
                                return (
                                    <label
                                        key={p}
                                        className={`inline-flex items-center gap-1.5 rounded-lg border px-2.5 py-1.5 text-[11px] font-semibold ${selected.includes(p) ? "border-navy bg-navy/5 text-navy" : "border-border-subtle text-text-primary"} ${taken || offline ? "opacity-50" : ""}`}
                                    >
                                        <input
                                            type="checkbox"
                                            disabled={taken || offline}
                                            checked={selected.includes(p)}
                                            onChange={() => toggle(p)}
                                            className="accent-navy"
                                        />
                                        <span
                                            className={`h-2 w-2 rounded-full ${PLATFORM_DOT[p]}`}
                                        />
                                        {PLATFORM_LABEL[p]}
                                        {taken ? (
                                            <span className="font-normal">
                                                (sudah ada)
                                            </span>
                                        ) : offline ? (
                                            <span className="font-normal">
                                                (belum tersambung)
                                            </span>
                                        ) : null}
                                    </label>
                                );
                            })}
                        </div>
                    </div>
                )}
            </div>

            {selected.some((p) => p !== "tiktok") && (
                <div className="rounded-lg bg-indigo-50 px-2.5 py-1.5 text-[11px] text-indigo-900">
                    <p>
                        Agar tayang tepat jamnya, CRM menyiapkan video lebih
                        awal: Instagram 30 menit dan Facebook sampai 60 menit
                        sebelum jam tayang. Jadwal yang sudah disiapkan masih
                        bisa diubah atau dibatalkan sampai 1 menit sebelum
                        tayang.
                    </p>
                    <p className="mt-0.5 text-indigo-800/80">
                        Jadwal Facebook kurang dari 20 menit dari sekarang
                        diunggah saat jamnya tiba, jadi bisa tayang beberapa
                        menit terlambat. Batas Meta lewat API: Instagram{" "}
                        {data.limits.daily_limit.instagram ?? 50} dan Facebook{" "}
                        {data.limits.daily_limit.facebook ?? 30} posting per 24
                        jam.
                    </p>
                </div>
            )}

            {selected.length > 0 && (
                <button
                    type="button"
                    disabled={suggesting}
                    onClick={() => void runSuggest(true)}
                    className="inline-flex items-center gap-1 rounded-lg border border-border-subtle px-2.5 py-1.5 text-[11px] font-semibold text-navy hover:bg-surface-muted disabled:opacity-50"
                >
                    {suggesting ? (
                        <Loader2 className="h-3.5 w-3.5 animate-spin" />
                    ) : (
                        <Sparkles className="h-3.5 w-3.5" />
                    )}
                    Sarankan jam lagi
                </button>
            )}

            {selected.map((p) => {
                const d = drafts[p];
                const s = suggestions[p];
                const block = blockers(p);
                const max = data.limits.caption_max[p];
                return (
                    <div
                        key={p}
                        className="space-y-2 rounded-lg border border-border-subtle p-2.5"
                    >
                        <div className="flex flex-wrap items-center justify-between gap-2">
                            <span className="inline-flex items-center gap-1.5 text-xs font-bold text-text-primary">
                                <span
                                    className={`h-2 w-2 rounded-full ${PLATFORM_DOT[p]}`}
                                />
                                {PLATFORM_LABEL[p]}
                                {data.connections[p].account && (
                                    <span className="font-normal text-text-muted">
                                        · {p === "instagram" ? "@" : ""}
                                        {data.connections[p].account}
                                    </span>
                                )}
                            </span>
                            <label className="inline-flex items-center gap-1.5 text-[11px] font-semibold text-text-primary">
                                Jam
                                <input
                                    type="time"
                                    value={d.time}
                                    onChange={(e) =>
                                        updateDraft(p, {
                                            time: e.target.value,
                                            timeTouched: true,
                                        })
                                    }
                                    className="rounded-lg border border-border-subtle bg-surface px-2 py-1 text-xs outline-none focus:border-navy"
                                />
                                WIB
                            </label>
                        </div>

                        {s && (
                            <div className="rounded-md bg-sky-50 px-2 py-1.5 text-[11px] text-sky-900">
                                <p className="flex items-start gap-1">
                                    <Sparkles className="mt-0.5 h-3 w-3 shrink-0" />
                                    <span>
                                        {s.time ? (
                                            <>
                                                Saran CRM: <b>{s.time} WIB</b>.{" "}
                                                {s.reason}
                                            </>
                                        ) : (
                                            s.reason
                                        )}
                                    </span>
                                </p>
                                {s.alternatives.length > 0 && (
                                    <div className="mt-1 flex flex-wrap items-center gap-1">
                                        <span>Jam lain:</span>
                                        {s.alternatives.map((alt) => (
                                            <button
                                                key={alt}
                                                type="button"
                                                onClick={() =>
                                                    updateDraft(p, {
                                                        time: alt,
                                                        timeTouched: true,
                                                    })
                                                }
                                                className="rounded-md border border-sky-200 bg-white px-1.5 py-0.5 text-[10px] font-semibold hover:bg-sky-100"
                                            >
                                                {alt}
                                            </button>
                                        ))}
                                    </div>
                                )}
                            </div>
                        )}

                        <label className="block">
                            <span className="mb-1 flex justify-between text-[11px] font-semibold text-text-primary">
                                Caption {PLATFORM_LABEL[p]}
                                <span
                                    className={`font-normal ${d.caption.length > max ? "text-rose-600" : "text-text-muted"}`}
                                >
                                    {d.caption.length}/{max}
                                </span>
                            </span>
                            <textarea
                                rows={3}
                                value={d.caption}
                                onChange={(e) =>
                                    updateDraft(p, { caption: e.target.value })
                                }
                                className={inputCls}
                            />
                        </label>

                        {p === "tiktok" && data.connections.tiktok.ready && (
                            <div className="space-y-2 rounded-md bg-surface-muted/60 p-2 text-[11px]">
                                {creator ? (
                                    <p className="text-text-primary">
                                        Akun TikTok:{" "}
                                        <b>
                                            {creator.nickname ||
                                                creator.username}
                                        </b>
                                    </p>
                                ) : !creatorError ? (
                                    <p className="flex items-center gap-1 text-text-muted">
                                        <Loader2 className="h-3 w-3 animate-spin" />
                                        Membaca akun TikTok...
                                    </p>
                                ) : null}
                                {creator && (
                                    <>
                                        <label className="block">
                                            <span className="mb-1 block font-semibold text-text-primary">
                                                Siapa yang boleh menonton
                                            </span>
                                            <select
                                                value={t.privacy_level ?? ""}
                                                onChange={(e) =>
                                                    updateTikTok({
                                                        privacy_level:
                                                            e.target.value ||
                                                            null,
                                                    })
                                                }
                                                className={inputCls}
                                            >
                                                <option value="">
                                                    Pilih privasi
                                                </option>
                                                {creator.privacy_level_options.map(
                                                    (o) => (
                                                        <option
                                                            key={o}
                                                            value={o}
                                                            disabled={
                                                                o ===
                                                                    "SELF_ONLY" &&
                                                                t.promo &&
                                                                t.brand_content
                                                            }
                                                        >
                                                            {PRIVACY_LABEL[o] ??
                                                                o}
                                                        </option>
                                                    ),
                                                )}
                                            </select>
                                        </label>
                                        <div className="flex flex-wrap gap-3">
                                            {(
                                                [
                                                    [
                                                        "allow_comment",
                                                        "Izinkan komentar",
                                                        creator.comment_disabled,
                                                    ],
                                                    [
                                                        "allow_duet",
                                                        "Izinkan Duet",
                                                        creator.duet_disabled,
                                                    ],
                                                    [
                                                        "allow_stitch",
                                                        "Izinkan Stitch",
                                                        creator.stitch_disabled,
                                                    ],
                                                ] as const
                                            ).map(([key, label, disabled]) => (
                                                <label
                                                    key={key}
                                                    className={`inline-flex items-center gap-1.5 ${disabled ? "opacity-50" : ""}`}
                                                >
                                                    <input
                                                        type="checkbox"
                                                        disabled={disabled}
                                                        checked={
                                                            !disabled && t[key]
                                                        }
                                                        onChange={(e) =>
                                                            updateTikTok({
                                                                [key]: e.target
                                                                    .checked,
                                                            })
                                                        }
                                                        className="accent-navy"
                                                    />
                                                    {label}
                                                </label>
                                            ))}
                                        </div>
                                        <p className="text-[10px] text-text-muted">
                                            Duet artinya orang lain merekam
                                            video berdampingan dengan video ini.
                                            Stitch artinya orang lain memakai
                                            potongan video ini di videonya.
                                        </p>
                                        <label className="inline-flex items-center gap-1.5 font-semibold text-text-primary">
                                            <input
                                                type="checkbox"
                                                checked={t.promo}
                                                onChange={(e) =>
                                                    updateTikTok({
                                                        promo: e.target.checked,
                                                        brand_organic: false,
                                                        brand_content: false,
                                                    })
                                                }
                                                className="accent-navy"
                                            />
                                            Video ini berisi promosi
                                        </label>
                                        {t.promo && (
                                            <div className="space-y-1 pl-5">
                                                <label className="flex items-start gap-1.5">
                                                    <input
                                                        type="checkbox"
                                                        checked={
                                                            t.brand_organic
                                                        }
                                                        onChange={(e) =>
                                                            updateTikTok({
                                                                brand_organic:
                                                                    e.target
                                                                        .checked,
                                                            })
                                                        }
                                                        className="accent-navy"
                                                    />
                                                    <span>
                                                        Brand sendiri: diberi
                                                        label "Promotional
                                                        content"
                                                        <span className="block text-[10px] text-text-muted">
                                                            Artinya konten
                                                            promosi produk Junso
                                                            sendiri.
                                                        </span>
                                                    </span>
                                                </label>
                                                <label className="flex items-start gap-1.5">
                                                    <input
                                                        type="checkbox"
                                                        checked={
                                                            t.brand_content
                                                        }
                                                        onChange={(e) =>
                                                            updateTikTok({
                                                                brand_content:
                                                                    e.target
                                                                        .checked,
                                                                privacy_level:
                                                                    e.target
                                                                        .checked &&
                                                                    t.privacy_level ===
                                                                        "SELF_ONLY"
                                                                        ? null
                                                                        : t.privacy_level,
                                                            })
                                                        }
                                                        className="accent-navy"
                                                    />
                                                    <span>
                                                        Konten berbayar atau
                                                        kerja sama: diberi label
                                                        "Paid partnership"
                                                        <span className="block text-[10px] text-text-muted">
                                                            Artinya kemitraan
                                                            berbayar dengan
                                                            brand lain. Tidak
                                                            bisa memakai privasi
                                                            Hanya saya.
                                                        </span>
                                                    </span>
                                                </label>
                                            </div>
                                        )}
                                        <label className="flex items-start gap-1.5 text-text-primary">
                                            <input
                                                type="checkbox"
                                                checked={t.consent}
                                                onChange={(e) =>
                                                    updateTikTok({
                                                        consent:
                                                            e.target.checked,
                                                    })
                                                }
                                                className="mt-0.5 accent-navy"
                                            />
                                            <span>
                                                Dengan memposting, saya
                                                menyetujui Music Usage
                                                Confirmation TikTok
                                                {t.promo && t.brand_content
                                                    ? " dan Branded Content Policy TikTok"
                                                    : ""}
                                                .
                                                <span className="block text-[10px] text-text-muted">
                                                    Artinya Anda menyatakan
                                                    musik di video ini boleh
                                                    dipakai sesuai aturan TikTok
                                                    {t.promo && t.brand_content
                                                        ? ", dan konten berbayar ini mengikuti aturan iklan TikTok"
                                                        : ""}
                                                    . Kalimat berbahasa Inggris
                                                    diwajibkan TikTok.
                                                </span>
                                            </span>
                                        </label>
                                        <p className="text-text-muted">
                                            Setelah diposting, TikTok butuh
                                            beberapa menit sampai videonya
                                            terlihat di akun.
                                        </p>
                                    </>
                                )}
                            </div>
                        )}

                        {(errors[p] || block) && (
                            <p className="flex items-start gap-1 text-[11px] text-rose-700">
                                <AlertTriangle className="mt-0.5 h-3 w-3 shrink-0" />
                                {errors[p] ?? block}
                            </p>
                        )}
                    </div>
                );
            })}

            <div className="flex flex-wrap justify-end gap-1.5">
                <button
                    type="button"
                    onClick={onClose}
                    className="rounded-lg border border-border-subtle px-3 py-1.5 text-[11px] font-semibold text-text-primary hover:bg-surface-muted"
                >
                    Batal
                </button>
                <button
                    type="button"
                    disabled={
                        saving ||
                        selected.length === 0 ||
                        !data.item.approved ||
                        !data.video
                    }
                    onClick={() => void save()}
                    className="inline-flex items-center gap-1 rounded-lg bg-navy px-3 py-1.5 text-[11px] font-semibold text-white hover:bg-navy-hover disabled:opacity-50"
                >
                    {saving ? (
                        <Loader2 className="h-3.5 w-3.5 animate-spin" />
                    ) : (
                        <CheckCircle2 className="h-3.5 w-3.5" />
                    )}
                    {editing ? "Simpan perubahan" : "Simpan jadwal"}
                </button>
            </div>
        </div>
    );
}

export type SocialMark = {
    platform: Platform;
    label: string;
    date: string | null;
    time: string | null;
    status: string;
    status_label: string;
};

/**
 * Jadwal posting otomatis untuk banyak konten sekaligus, dipakai sebagai tanda di
 * kalender dan daftar Content Planner. Ikut diperbarui saat jadwal diubah di detail konten.
 */
export function useSocialSummary(
    itemIds: number[],
): Record<number, SocialMark[]> {
    const [marks, setMarks] = useState<Record<number, SocialMark[]>>({});
    const key = useMemo(
        () => [...new Set(itemIds)].sort((a, b) => a - b).join(","),
        [itemIds],
    );

    const load = useCallback(async () => {
        if (key === "") {
            setMarks({});
            return;
        }
        const res = await request<{ items: Record<number, SocialMark[]> }>(
            "GET",
            `/tasks/content-planner/social-summary?ids=${key}`,
        );
        if (res.ok) setMarks(res.data.items ?? {});
    }, [key]);

    useEffect(() => {
        void load();
        const onChange = () => void load();
        window.addEventListener(SOCIAL_CHANGED_EVENT, onChange);
        return () => window.removeEventListener(SOCIAL_CHANGED_EVENT, onChange);
    }, [load]);

    return marks;
}

const MARK_STYLE: Record<string, string> = {
    scheduled: "border-sky-200 bg-sky-50 text-sky-800",
    publishing: "border-amber-200 bg-amber-50 text-amber-800",
    prepared: "border-indigo-200 bg-indigo-50 text-indigo-800",
    processing: "border-amber-200 bg-amber-50 text-amber-800",
    published: "border-emerald-200 bg-emerald-50 text-emerald-800",
    failed: "border-rose-200 bg-rose-50 text-rose-700",
};

export function socialMarksTitle(marks: SocialMark[] | undefined): string {
    if (!marks || marks.length === 0) return "";
    return marks
        .map((m) => `${m.label} ${m.time ?? ""} WIB: ${m.status_label}`)
        .join(" · ");
}

/** Tanda kecil jadwal posting per platform, contoh: IG 13.00, FB 08.00, TT 15.00. */
export function SocialMarks({
    marks,
    compact = false,
}: {
    marks: SocialMark[] | undefined;
    compact?: boolean;
}) {
    if (!marks || marks.length === 0) return null;

    if (compact) {
        const failed = marks.some((m) => m.status === "failed");
        const allDone = marks.every((m) => m.status === "published");
        return (
            <span
                className={`inline-flex shrink-0 items-center gap-0.5 rounded px-1 text-[9px] font-bold ${failed ? "bg-rose-100 text-rose-700" : allDone ? "bg-emerald-100 text-emerald-800" : "bg-sky-100 text-sky-800"}`}
                title={socialMarksTitle(marks)}
            >
                <CalendarClock className="h-2.5 w-2.5" />
                {marks.length}
            </span>
        );
    }

    return (
        <span className="flex flex-wrap gap-1" title={socialMarksTitle(marks)}>
            {marks.map((m, i) => (
                <span
                    key={`${m.platform}-${i}`}
                    className={`inline-flex items-center gap-1 rounded border px-1.5 py-0.5 text-[10px] font-semibold ${MARK_STYLE[m.status] ?? "border-border-subtle bg-surface-muted text-text-muted"}`}
                >
                    <span
                        className={`h-1.5 w-1.5 rounded-full ${PLATFORM_DOT[m.platform]}`}
                    />
                    {PLATFORM_SHORT[m.platform]} {m.time}
                    {m.status === "published"
                        ? " tayang"
                        : m.status === "failed"
                          ? " gagal"
                          : ""}
                </span>
            ))}
        </span>
    );
}
