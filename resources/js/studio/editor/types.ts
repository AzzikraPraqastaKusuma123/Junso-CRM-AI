export type AssetKind = "video" | "image" | "audio";
/** shape adalah latar warna bergerak yang digambar sendiri, tanpa file. */
export type ClipKind = AssetKind | "text" | "shape";
export type Anim = "none" | "fade" | "pop" | "slide-up" | "slide-left" | "zoom";
/** Gerakan yang berjalan terus selama klip tampil, bukan hanya saat masuk atau keluar. */
export type Motion =
    | "none"
    | "zoom-in"
    | "zoom-out"
    | "pan-left"
    | "pan-right"
    | "float"
    | "pulse"
    | "shake";
/** Cara teks muncul: sekaligus, atau kata demi kata seperti subtitle TikTok. */
export type TextReveal = "all" | "word";
export type TextStyle = "outline" | "box" | "plain";
export type Look =
    | "none"
    | "cerah"
    | "hangat"
    | "sejuk"
    | "hitam-putih"
    | "vintage"
    | "dramatis";
export type Transition =
    | "none"
    | "fade"
    | "dip-black"
    | "dip-white"
    | "slide-left"
    | "slide-up"
    | "wipe"
    | "zoom";

/** Titik animasi: posisi, ukuran, putaran, dan kepekatan klip pada detik t dari awal klip. */
export type Keyframe = {
    t: number;
    x: number;
    y: number;
    scale: number;
    rotation: number;
    opacity: number;
};

export type Asset = {
    id: string;
    name: string;
    kind: AssetKind;
    duration: number;
    width?: number;
    height?: number;
    size: number;
    /** Alamat file di server editor, misalnya foto produk CRM. Bisa diambil ulang di laptop mana pun. */
    src?: string;
    /** Id produk CRM bila aset ini foto produk. */
    productId?: number;
};

export type Clip = {
    id: string;
    trackId: string;
    kind: ClipKind;
    assetId?: string;
    /** Detik mulai di timeline. */
    start: number;
    /** Lama klip di timeline, dalam detik. */
    duration: number;
    /** Titik mulai di dalam file sumber, dalam detik. */
    offset: number;
    /** Titik tengah klip di layar, 0 sampai 1. */
    x: number;
    y: number;
    scale: number;
    rotation: number;
    opacity: number;
    fit: "cover" | "contain";
    /** Volume 0 sampai 1, sama persis di pratinjau dan hasil ekspor. */
    volume: number;
    /** Suara muncul perlahan di awal klip, dalam detik. */
    fadeIn?: number;
    /** Suara hilang perlahan di akhir klip, dalam detik. */
    fadeOut?: number;
    /** Kecepatan putar video atau suara, 0.25 sampai 4. Kosong berarti 1. */
    speed?: number;
    /** Transisi dari klip sebelumnya di lapisan yang sama ke klip ini. */
    transition?: Transition;
    /** Lama transisi dalam detik. */
    transitionDuration?: number;
    /** Bagian timeline, dalam detik, saat musik ini mengecil karena ada orang bicara. */
    duck?: [number, number][];
    /** Volume musik saat ada orang bicara, 0 sampai 1 dari volume biasa. */
    duckLevel?: number;
    /** Gaya warna siap pakai untuk video dan foto. */
    look?: Look;
    /** Kecerahan, kontras, dan saturasi dalam persen. Kosong berarti 100. */
    brightness?: number;
    contrast?: number;
    saturation?: number;
    /** Latar belakang dari gambar yang sama tapi diburamkan, supaya tidak ada garis hitam. */
    bgBlur?: boolean;
    /** Foto tampil sebagai kartu bersudut bulat dengan bayangan. */
    card?: boolean;
    text?: string;
    fontSize?: number;
    color?: string;
    textStyle?: TextStyle;
    bold?: boolean;
    /** Warna kotak untuk gaya teks kotak. Kosong berarti hitam transparan. */
    boxColor?: string;
    /** Warna kedua: kata yang sedang muncul pada teks, atau ujung gradasi pada latar. */
    color2?: string;
    reveal?: TextReveal;
    motion?: Motion;
    /** Titik animasi berurutan. Bila ada, posisi dan ukuran klip mengikuti titik-titik ini. */
    keyframes?: Keyframe[];
    /** Tanda ketukan musik, dalam detik dari awal klip. */
    beats?: number[];
    animIn: Anim;
    animOut: Anim;
};

export type Track = {
    id: string;
    kind: "visual" | "audio";
    name: string;
    muted: boolean;
    hidden: boolean;
};

export type ProjectData = {
    version: 1;
    tracks: Track[];
    clips: Clip[];
    assets: Asset[];
};

export type SceneMeta = {
    start: number;
    end: number;
    waktu: string;
    visual: string;
    naskah: string;
    teks_layar: string;
};

/** Asal proyek dari skrip Tim AI Marketing di CRM atau dari skrip yang ditulis Claude. */
export type ProjectMeta = {
    source: "tim-ai" | "claude";
    job_id: number | null;
    konten: number | null;
    judul: string;
    platform: string;
    hook: string;
    cta: string;
    caption: string;
    hashtag: string[];
    product: { id: number; name: string } | null;
    raw_video: boolean;
    adegan: SceneMeta[];
};

export type ProjectHistoryEntry = {
    actor_name: string;
    actor_role: string;
    action: string;
    summary: string;
    revision?: number | null;
    at: string;
};

export type ProjectInfo = {
    id: string;
    title: string;
    aspect: string;
    width: number;
    height: number;
    data: ProjectData | null;
    meta?: ProjectMeta | null;
    revision?: number;
    can_edit: boolean;
    /** Boleh mengirim video jadi ke Upload Konten CRM. */
    can_send?: boolean;
    created_by_name?: string | null;
    created_by_role?: string | null;
    created_at?: string | null;
    updated_by_name?: string | null;
    updated_at?: string | null;
    history?: ProjectHistoryEntry[];
    /** Waktu cadangan susunan sebelum terakhir kali disusun ulang, untuk tombol Pulihkan. */
    backup_at?: string | null;
};

export const ANIM_LABEL: Record<Anim, string> = {
    none: "Tanpa animasi",
    fade: "Memudar",
    pop: "Muncul memantul",
    "slide-up": "Naik dari bawah",
    "slide-left": "Geser dari kanan",
    zoom: "Zoom pelan",
};

export const TRANSITION_LABEL: Record<Transition, string> = {
    none: "Tanpa transisi",
    fade: "Memudar silang",
    "dip-black": "Gelap sesaat",
    "dip-white": "Kilat putih",
    "slide-left": "Geser ke kiri",
    "slide-up": "Geser ke atas",
    wipe: "Sapu dari kiri",
    zoom: "Zoom masuk",
};

export const LOOK_LABEL: Record<Look, string> = {
    none: "Asli",
    cerah: "Cerah",
    hangat: "Hangat",
    sejuk: "Sejuk",
    "hitam-putih": "Hitam putih",
    vintage: "Vintage",
    dramatis: "Dramatis",
};

const LOOK_FILTER: Record<Look, string> = {
    none: "",
    cerah: "brightness(1.08) saturate(1.18)",
    hangat: "sepia(0.22) saturate(1.2) hue-rotate(-8deg)",
    sejuk: "saturate(1.05) hue-rotate(12deg) brightness(1.02)",
    "hitam-putih": "grayscale(1) contrast(1.1)",
    vintage: "sepia(0.42) contrast(0.92) brightness(1.05)",
    dramatis: "contrast(1.3) saturate(0.85) brightness(0.96)",
};

/** Filter warna kanvas untuk satu klip. Sama di pratinjau dan ekspor. */
export const MOTION_LABEL: Record<Motion, string> = {
    none: "Diam",
    "zoom-in": "Zoom masuk pelan",
    "zoom-out": "Zoom keluar pelan",
    "pan-left": "Geser ke kiri",
    "pan-right": "Geser ke kanan",
    float: "Melayang",
    pulse: "Berdenyut",
    shake: "Goyang di awal",
};

export function clipFilter(c: Clip): string {
    if (c.kind !== "video" && c.kind !== "image") return "none";
    const parts = [LOOK_FILTER[c.look ?? "none"] ?? ""];
    const pct = (v: number | undefined) =>
        Math.min(200, Math.max(0, v ?? 100)) / 100;
    if ((c.brightness ?? 100) !== 100)
        parts.push(`brightness(${pct(c.brightness)})`);
    if ((c.contrast ?? 100) !== 100) parts.push(`contrast(${pct(c.contrast)})`);
    if ((c.saturation ?? 100) !== 100)
        parts.push(`saturate(${pct(c.saturation)})`);
    const out = parts.filter(Boolean).join(" ");
    return out || "none";
}

export const SPEED_MIN = 0.25;
export const SPEED_MAX = 4;
export const SPEED_PRESETS = [0.5, 1, 1.5, 2, 3];

/** Kecepatan klip, selalu di antara batas aman. */
export const KEYFRAME_KEYS = [
    "x",
    "y",
    "scale",
    "rotation",
    "opacity",
] as const;

const easeInOutQuad = (p: number) =>
    p < 0.5 ? 2 * p * p : 1 - Math.pow(-2 * p + 2, 2) / 2;

/** Posisi, ukuran, putaran, dan kepekatan klip pada detik local dari awal klip. */
export function keyframeAt(c: Clip, local: number): Omit<Keyframe, "t"> {
    const base = {
        x: c.x,
        y: c.y,
        scale: c.scale,
        rotation: c.rotation,
        opacity: c.opacity,
    };
    const k = c.keyframes;
    if (!k || k.length === 0) return base;
    if (local <= k[0].t) return { ...base, ...pickKeyframe(k[0]) };
    const last = k[k.length - 1];
    if (local >= last.t) return { ...base, ...pickKeyframe(last) };
    for (let i = 0; i < k.length - 1; i++) {
        const a = k[i];
        const b = k[i + 1];
        if (local >= a.t && local <= b.t) {
            const p = easeInOutQuad(
                b.t - a.t > 0 ? (local - a.t) / (b.t - a.t) : 1,
            );
            const mix = (u: number, v: number) => u + (v - u) * p;
            return {
                x: mix(a.x, b.x),
                y: mix(a.y, b.y),
                scale: mix(a.scale, b.scale),
                rotation: mix(a.rotation, b.rotation),
                opacity: mix(a.opacity, b.opacity),
            };
        }
    }
    return base;
}

function pickKeyframe(k: Keyframe): Omit<Keyframe, "t"> {
    return {
        x: k.x,
        y: k.y,
        scale: k.scale,
        rotation: k.rotation,
        opacity: k.opacity,
    };
}

/** Klip dengan posisi dan ukuran yang berlaku pada detik timeline t. */
export function clipAtTime(c: Clip, t: number): Clip {
    if (!c.keyframes?.length) return c;
    return { ...c, ...keyframeAt(c, t - c.start) };
}

/**
 * Terapkan perubahan ke klip. Bila klip punya keyframe dan yang diubah posisi, ukuran, putaran,
 * atau kepekatan, perubahan itu disimpan sebagai keyframe di titik garis waktu sekarang.
 */
export function patchClip(c: Clip, patch: Partial<Clip>, time: number): Clip {
    const next = { ...c, ...patch };
    if (
        !c.keyframes?.length ||
        "keyframes" in patch ||
        !KEYFRAME_KEYS.some((k) => k in patch)
    )
        return next;
    const local =
        Math.round(Math.max(0, Math.min(c.duration, time - c.start)) * 100) /
        100;
    const values = { ...keyframeAt(c, local) };
    for (const key of KEYFRAME_KEYS)
        if (typeof patch[key] === "number") values[key] = patch[key] as number;
    next.keyframes = [
        ...c.keyframes.filter((k) => Math.abs(k.t - local) > 0.04),
        { t: local, ...values },
    ].sort((a, b) => a.t - b.t);
    return next;
}

/** Keyframe dan tanda ketukan untuk dua bagian klip yang dibelah pada detik at dari awal klip. */
export function splitClipMarks(
    c: Clip,
    at: number,
): [Partial<Clip>, Partial<Clip>] {
    const left: Partial<Clip> = {};
    const right: Partial<Clip> = {};
    if (c.keyframes?.length) {
        const edge = keyframeAt(c, at);
        left.keyframes = [
            ...c.keyframes.filter((k) => k.t < at - 0.01),
            { t: Math.round(at * 100) / 100, ...edge },
        ];
        right.keyframes = [
            { t: 0, ...edge },
            ...c.keyframes
                .filter((k) => k.t > at + 0.01)
                .map((k) => ({ ...k, t: Math.round((k.t - at) * 100) / 100 })),
        ];
    }
    if (c.beats?.length) {
        left.beats = c.beats.filter((b) => b < at);
        right.beats = c.beats
            .filter((b) => b >= at)
            .map((b) => Math.round((b - at) * 1000) / 1000);
    }
    return [left, right];
}

export function clipSpeed(c: Clip): number {
    if (c.kind !== "video" && c.kind !== "audio") return 1;
    const v = c.speed ?? 1;
    return Number.isFinite(v) ? Math.min(SPEED_MAX, Math.max(SPEED_MIN, v)) : 1;
}

/** Detik di dalam file sumber yang tampil pada detik t di timeline. */
export function sourceTime(c: Clip, t: number): number {
    return c.offset + (t - c.start) * clipSpeed(c);
}

const JOIN_GAP = 0.05;
const canTransition = (c: Clip) =>
    c.kind === "video" || c.kind === "image" || c.kind === "shape";

/** Klip sebelumnya yang menempel tepat di depan klip ini, untuk transisi. */
export function transitionFrom(data: ProjectData, c: Clip): Clip | null {
    if (!canTransition(c) || !c.transition || c.transition === "none")
        return null;
    let best: Clip | null = null;
    for (const p of data.clips) {
        if (p.id === c.id || p.trackId !== c.trackId || !canTransition(p))
            continue;
        if (Math.abs(p.start + p.duration - c.start) > JOIN_GAP) continue;
        if (!best || p.start > best.start) best = p;
    }
    return best;
}

/** Lama transisi yang benar-benar dipakai, tidak lebih panjang dari klipnya. */
export function transitionLength(c: Clip): number {
    const d = c.transitionDuration ?? 0.5;
    return Math.max(0.1, Math.min(d, 2, c.duration));
}

/** Klip berikutnya yang memakai transisi dari klip ini. Klip ini tetap tampil selama transisi itu. */
export function transitionTail(data: ProjectData, p: Clip): number {
    if (!canTransition(p)) return 0;
    const end = p.start + p.duration;
    let tail = 0;
    for (const c of data.clips) {
        if (c.trackId !== p.trackId || c.id === p.id) continue;
        if (Math.abs(c.start - end) > JOIN_GAP) continue;
        if (transitionFrom(data, c)?.id === p.id)
            tail = Math.max(tail, transitionLength(c));
    }
    return tail;
}

export const uid = (): string =>
    Math.random().toString(36).slice(2, 8) + Date.now().toString(36).slice(-4);

export function emptyProject(): ProjectData {
    return {
        version: 1,
        tracks: [
            {
                id: uid(),
                kind: "visual",
                name: "Teks",
                muted: false,
                hidden: false,
            },
            {
                id: uid(),
                kind: "visual",
                name: "Video",
                muted: false,
                hidden: false,
            },
            {
                id: uid(),
                kind: "audio",
                name: "Musik",
                muted: false,
                hidden: false,
            },
        ],
        clips: [],
        assets: [],
    };
}

const DUCK_RAMP = 0.25;

/** Faktor pengecil musik pada detik t, turun dan naik perlahan supaya tidak kasar. */
function duckFactor(c: Clip, t: number): number {
    if (!c.duck?.length) return 1;
    const level = Math.min(1, Math.max(0, c.duckLevel ?? 0.25));
    let factor = 1;
    for (const [a, b] of c.duck) {
        if (t < a - DUCK_RAMP || t > b + DUCK_RAMP) continue;
        let f = level;
        if (t < a) f = level + (1 - level) * ((a - t) / DUCK_RAMP);
        else if (t > b) f = level + (1 - level) * ((t - b) / DUCK_RAMP);
        factor = Math.min(factor, f);
    }
    return factor;
}

/** Volume klip pada detik tertentu, termasuk suara muncul dan hilang perlahan serta musik mengecil. */
export function clipVolume(c: Clip, t: number): number {
    const base = Math.min(1, Math.max(0, c.volume));
    const local = t - c.start;
    const fadeIn = Math.min(c.fadeIn ?? 0, c.duration / 2);
    const fadeOut = Math.min(c.fadeOut ?? 0, c.duration / 2);
    let factor = 1;
    if (fadeIn > 0 && local < fadeIn) factor = Math.max(0, local / fadeIn);
    const left = c.duration - local;
    if (fadeOut > 0 && left < fadeOut)
        factor = Math.min(factor, Math.max(0, left / fadeOut));
    return base * factor * duckFactor(c, t);
}

export function projectDuration(data: ProjectData): number {
    return data.clips.reduce(
        (max, c) => Math.max(max, c.start + c.duration),
        0,
    );
}

export function formatTime(sec: number): string {
    const s = Math.max(0, sec);
    const m = Math.floor(s / 60);
    const rest = s - m * 60;
    return `${String(m).padStart(2, "0")}.${rest.toFixed(2).padStart(5, "0")}`;
}
