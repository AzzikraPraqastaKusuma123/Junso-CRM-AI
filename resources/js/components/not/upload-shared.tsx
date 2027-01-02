import { Film, GalleryHorizontal, Image as ImageIcon, Layers, Type } from "lucide-react";

/* Bagian bersama Upload Konten: tipe data, aturan format di layar, dan pembaca media. */

export type PlatformKey = "facebook" | "instagram" | "threads" | "tiktok";
export type Kind = "video" | "foto" | "carousel" | "campuran" | "teks";
export type Level = "error" | "warning";
export type Problem = { level: Level; text: string };

export type VideoLimit = { min: number; max: number; min_short?: number; min_long?: number; max_width?: number; max_mb?: number; vertical?: boolean };

export type Rules = {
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

export type Quota = { ready: boolean; used: number; limit: number; upcoming: number; source: "api" | "catatan"; note: string };

export type SlotPost = { status: string; url: string | null; error: string | null; broadcast_id: number | null };

export type Slot = {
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

export type PlanMedia = { url: string; type: "image" | "video"; duration: number | null; width: number | null; height: number | null };

export type Plan = {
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

export type SheetStatus = {
    has_key: boolean;
    client_email: string | null;
    sheet_id: string;
    sheet_url: string | null;
    synced_at: string | null;
    error: string | null;
    ready: boolean;
};

export type UploadBoardData = Props;

export type Props = {
    canEdit: boolean;
    canUpload: boolean;
    userId: number | null;
    canToggleTikTok: boolean;
    today: string;
    rules: Rules;
    platforms: { key: PlatformKey; label: string; group: "meta" | "tiktok"; caption_max: number }[];
    connections: Record<PlatformKey, { ready: boolean; account: string | null; problem?: string | null }>;
    tiktokDraft: { enabled: boolean; ready: boolean };
    quotas: Record<PlatformKey, Quota>;
    sheet: SheetStatus;
    publishHere: boolean;
    connectLinks: Partial<Record<PlatformKey, string>> | null;
    hashtags: string[];
    plans: Plan[];
};

export const META: PlatformKey[] = ["facebook", "instagram", "threads"];

export const DOT: Record<PlatformKey, string> = {
    facebook: "bg-blue-600",
    instagram: "bg-pink-500",
    threads: "bg-neutral-800",
    tiktok: "bg-slate-950",
};

export const KIND_ICON: Record<Kind, typeof Film> = {
    video: Film,
    foto: ImageIcon,
    carousel: GalleryHorizontal,
    campuran: Layers,
    teks: Type,
};

export const KIND_HINT: Record<Kind, string> = {
    video: "Satu video, MP4, MOV, atau WebM",
    foto: "Satu foto untuk feed atau Story",
    carousel: "2 sampai 10 foto dalam satu postingan",
    campuran: "Foto dan video dalam satu carousel",
    teks: "Tanpa media, untuk Facebook dan Threads",
};

export const PLAN_STATUS: Record<Plan["status"], { text: string; tone: string }> = {
    menyusun: { text: "AI sedang menonton video", tone: "bg-sky-50 text-sky-800 ring-sky-200" },
    draf: { text: "Menunggu persetujuan", tone: "bg-amber-50 text-amber-800 ring-amber-200" },
    dijadwalkan: { text: "Terjadwal", tone: "bg-indigo-50 text-indigo-800 ring-indigo-200" },
    selesai: { text: "Selesai tayang", tone: "bg-emerald-50 text-emerald-800 ring-emerald-200" },
};

export const POST_STATUS: Record<string, { text: string; tone: string }> = {
    scheduled: { text: "Terjadwal", tone: "bg-indigo-50 text-indigo-800 ring-indigo-200" },
    prepared: { text: "Disiapkan", tone: "bg-indigo-50 text-indigo-800 ring-indigo-200" },
    publishing: { text: "Sedang diunggah", tone: "bg-sky-50 text-sky-800 ring-sky-200" },
    processing: { text: "Diproses platform", tone: "bg-sky-50 text-sky-800 ring-sky-200" },
    published: { text: "Tayang", tone: "bg-emerald-50 text-emerald-800 ring-emerald-200" },
    failed: { text: "Gagal", tone: "bg-red-50 text-red-800 ring-red-200" },
    cancelled: { text: "Dibatalkan", tone: "bg-slate-100 text-slate-600 ring-slate-200" },
};

export const PRIVACY_LABEL: Record<string, string> = {
    PUBLIC_TO_EVERYONE: "Semua orang",
    MUTUAL_FOLLOW_FRIENDS: "Teman yang saling follow",
    FOLLOWER_OF_CREATOR: "Pengikut",
    SELF_ONLY: "Hanya saya",
};

export const ENGINE_LABEL: Record<string, string> = {
    gemini: "Caption dari AI",
    "gemini-video": "AI sudah menonton video",
    "gemini-foto": "AI sudah melihat foto",
    template: "Caption templat",
    manual: "Caption dari tim",
};

export const CHUNK = 1_500_000;

export function Pill({ tone, children }: { tone: string; children: React.ReactNode }) {
    return <span className={`inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-[11.5px] font-medium ring-1 ring-inset ${tone}`}>{children}</span>;
}

export function fmtDuration(s: number | null | undefined): string {
    if (s === null || s === undefined || !Number.isFinite(s)) return "";
    const total = Math.round(s);
    return `${Math.floor(total / 60)}:${String(total % 60).padStart(2, "0")}`;
}

export function fmtSeconds(s: number): string {
    const v = Math.round(s);
    return v >= 60 ? `${Math.floor(v / 60)} menit${v % 60 ? ` ${v % 60} detik` : ""}` : `${v} detik`;
}

export function fmtMb(bytes: number): string {
    return `${(bytes / 1048576).toLocaleString("id-ID", { maximumFractionDigits: bytes < 10485760 ? 1 : 0 })} MB`;
}

export function randomId(): string {
    const chars = "ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnpqrstuvwxyz23456789";
    return Array.from(crypto.getRandomValues(new Uint8Array(24)), (b) => chars[b % chars.length]).join("");
}

export function readVideoMeta(file: File): Promise<{ duration: number | null; width: number | null; height: number | null }> {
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

export function readImageMeta(file: File): Promise<{ width: number | null; height: number | null }> {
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

export type MediaEntry = {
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

export const VIDEO_EXT = ["mp4", "mov", "webm"];
export const IMAGE_EXT = ["jpg", "jpeg", "png", "webp"];

export function extOf(name: string): string {
    return name.split(".").pop()?.toLowerCase() ?? "";
}

/** Cek format di layar, sama dengan aturan server. */
export function problemsFor(
    rules: Rules,
    kind: Kind,
    platform: PlatformKey,
    format: string,
    media: Pick<MediaEntry, "type" | "size" | "duration" | "width" | "height">[],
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
