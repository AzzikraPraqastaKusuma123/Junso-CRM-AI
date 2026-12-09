/**
 * Deteksi link video di chat NOT dan ubah menjadi alamat pemutar (embed)
 * yang bisa ditonton langsung tanpa keluar dari CRM.
 */

export type VideoProvider =
    "tiktok" | "youtube" | "instagram" | "drive" | "file";

export type VideoEmbed = {
    provider: VideoProvider;
    /** Link asli yang dikirim pengguna. */
    url: string;
    /** Alamat pemutar untuk iframe, atau file video langsung. */
    embedUrl: string;
    /** Video tegak seperti TikTok, Reels, dan Shorts. */
    vertical: boolean;
    /** Gambar sampul bila tersedia tanpa memanggil server lain. */
    thumbnail: string | null;
    label: string;
};

/** Link pendek TikTok yang belum sempat dibuka server. */
export type PendingVideoLink = { provider: "tiktok"; url: string };

const URL_PATTERN = /https?:\/\/[^\s<>"'`]+/gi;

export const PROVIDER_LABEL: Record<VideoProvider, string> = {
    tiktok: "TikTok",
    youtube: "YouTube",
    instagram: "Instagram",
    drive: "Google Drive",
    file: "Video",
};

/** Buang tanda baca penutup yang ikut tertangkap di akhir link. */
export function cleanUrl(raw: string): string {
    let url = raw.replace(/[.,;:!?]+$/, "");
    // Tutup kurung hanya dibuang bila tidak punya pasangan di dalam link.
    while (
        url.endsWith(")") &&
        (url.match(/\(/g)?.length ?? 0) < (url.match(/\)/g)?.length ?? 0)
    ) {
        url = url.slice(0, -1);
    }
    return url;
}

export function findUrls(text: string): string[] {
    const found = text.match(URL_PATTERN) ?? [];
    return Array.from(new Set(found.map(cleanUrl)));
}

function parse(url: string): URL | null {
    try {
        const u = new URL(url);
        return u.protocol === "https:" || u.protocol === "http:" ? u : null;
    } catch {
        return null;
    }
}

export function detectVideo(url: string): VideoEmbed | null {
    const u = parse(url);
    if (!u) return null;
    const host = u.hostname.replace(/^www\.|^m\./, "").toLowerCase();
    const path = u.pathname;

    if (host === "tiktok.com" || host.endsWith(".tiktok.com")) {
        const id = path.match(/\/video\/(\d{8,25})/)?.[1];
        if (!id) return null;
        return {
            provider: "tiktok",
            url,
            embedUrl: `https://www.tiktok.com/player/v1/${id}?description=1&music_info=1&rel=0`,
            vertical: true,
            thumbnail: null,
            label: PROVIDER_LABEL.tiktok,
        };
    }

    if (
        host === "youtube.com" ||
        host === "youtu.be" ||
        host === "music.youtube.com"
    ) {
        let id: string | null = null;
        let vertical = false;
        if (host === "youtu.be") {
            id = path.slice(1).split("/")[0] || null;
        } else if (path === "/watch") {
            id = u.searchParams.get("v");
        } else {
            const m = path.match(/^\/(shorts|live|embed)\/([^/?#]+)/);
            if (m) {
                id = m[2];
                vertical = m[1] === "shorts";
            }
        }
        if (!id || !/^[A-Za-z0-9_-]{6,20}$/.test(id)) return null;
        return {
            provider: "youtube",
            url,
            embedUrl: `https://www.youtube-nocookie.com/embed/${id}?rel=0&modestbranding=1`,
            vertical,
            thumbnail: `https://i.ytimg.com/vi/${id}/hqdefault.jpg`,
            label: vertical ? "YouTube Shorts" : PROVIDER_LABEL.youtube,
        };
    }

    if (host === "instagram.com") {
        const m = path.match(
            /^\/(?:[^/]+\/)?(reel|reels|p|tv)\/([A-Za-z0-9_-]+)/,
        );
        if (!m) return null;
        const kind = m[1] === "p" ? "p" : "reel";
        return {
            provider: "instagram",
            url,
            embedUrl: `https://www.instagram.com/${kind}/${m[2]}/embed`,
            vertical: true,
            thumbnail: null,
            label:
                kind === "reel" ? "Instagram Reels" : PROVIDER_LABEL.instagram,
        };
    }

    if (host === "drive.google.com") {
        const id =
            path.match(/\/file\/d\/([A-Za-z0-9_-]{10,})/)?.[1] ??
            (path === "/open" ? u.searchParams.get("id") : null);
        if (!id) return null;
        return {
            provider: "drive",
            url,
            embedUrl: `https://drive.google.com/file/d/${id}/preview`,
            vertical: false,
            thumbnail: null,
            label: PROVIDER_LABEL.drive,
        };
    }

    if (u.protocol === "https:" && /\.(mp4|webm|mov|m4v)$/i.test(path)) {
        return {
            provider: "file",
            url,
            embedUrl: url,
            vertical: false,
            thumbnail: null,
            label: PROVIDER_LABEL.file,
        };
    }

    return null;
}

export function isShortTikTok(url: string): boolean {
    const u = parse(url);
    if (!u) return false;
    const host = u.hostname.toLowerCase();
    return (
        host === "vt.tiktok.com" ||
        host === "vm.tiktok.com" ||
        (host.endsWith("tiktok.com") && u.pathname.startsWith("/t/"))
    );
}

/** Semua video dalam teks, paling banyak `limit`. */
export function videosInText(text: string, limit = 3): VideoEmbed[] {
    const out: VideoEmbed[] = [];
    for (const url of findUrls(text)) {
        const v = detectVideo(url);
        if (v) out.push(v);
        if (out.length >= limit) break;
    }
    return out;
}
