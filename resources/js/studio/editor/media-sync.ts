import type { Asset, ProjectData } from "./types";

/** Batas satu file media di server, sama dengan batas di CRM. */
export const MEDIA_MAX_BYTES = 200 * 1024 * 1024;
const CHUNK = 2 * 1024 * 1024;
const RETRIES = 3;

const csrf = () =>
    document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')
        ?.content ?? "";

async function refreshCsrf(): Promise<boolean> {
    try {
        const res = await fetch("/studio/sesi", {
            headers: { Accept: "application/json" },
            credentials: "same-origin",
        });
        if (!res.ok) return false;
        const { token } = await res.json();
        const tag = document.querySelector<HTMLMetaElement>(
            'meta[name="csrf-token"]',
        );
        if (tag && token) tag.content = token;
        return !!token;
    } catch {
        return false;
    }
}

const wait = (attempt: number) =>
    new Promise((r) => setTimeout(r, 1000 * 2 ** attempt));

/** Satu potongan, dicoba ulang saat internet putus atau server sibuk. */
async function sendChunk(url: string, form: FormData) {
    let refreshed = false;
    for (let attempt = 0; ; attempt++) {
        let res: Response;
        try {
            res = await fetch(url, {
                method: "POST",
                credentials: "same-origin",
                headers: { Accept: "application/json", "X-CSRF-TOKEN": csrf() },
                body: form,
            });
        } catch {
            if (attempt < RETRIES) {
                await wait(attempt);
                continue;
            }
            throw new Error(
                "Koneksi internet terputus saat menyimpan media ke server.",
            );
        }
        if (res.status === 419 && !refreshed && (await refreshCsrf())) {
            refreshed = true;
            attempt--;
            continue;
        }
        if ((res.status >= 500 || res.status === 429) && attempt < RETRIES) {
            await wait(attempt);
            continue;
        }
        const json = await res.json().catch(() => null);
        if (!res.ok || json?.ok === false) {
            throw new Error(
                json?.message ??
                    (res.status === 401 || res.status === 419
                        ? "Sesi CRM habis. Muat ulang halaman."
                        : res.status === 403
                          ? "Hanya pemilik proyek yang bisa mengunggah media."
                          : "Gagal menyimpan media ke server."),
            );
        }
        return json;
    }
}

/**
 * Unggah file media ke server proyek, potong demi potong.
 * attach: file langsung ditambahkan ke Media proyek di server, dipakai halaman tautan unggah.
 */
export async function uploadMedia(
    projectId: string,
    asset: Asset,
    file: File,
    opts: { attach?: boolean; onProgress?: (pct: number) => void } = {},
): Promise<Asset> {
    if (file.size > MEDIA_MAX_BYTES)
        throw new Error(
            `${file.name} lebih dari 200 MB, jadi tidak disimpan di server.`,
        );
    const url = `/studio/proyek/${projectId}/media/chunk`;
    const total = Math.max(1, Math.ceil(file.size / CHUNK));
    for (let index = 0; index < total; index++) {
        const form = new FormData();
        form.append("asset_id", asset.id);
        form.append("index", String(index));
        form.append("total", String(total));
        form.append("size", String(file.size));
        form.append("name", asset.name);
        form.append("kind", asset.kind);
        if (asset.duration) form.append("duration", String(asset.duration));
        if (asset.width) form.append("width", String(asset.width));
        if (asset.height) form.append("height", String(asset.height));
        if (opts.attach) form.append("attach", "1");
        form.append(
            "chunk",
            file.slice(index * CHUNK, (index + 1) * CHUNK),
            "chunk",
        );
        const json = await sendChunk(url, form);
        opts.onProgress?.(Math.round(((index + 1) / total) * 100));
        if (json?.done && json.asset) return json.asset as Asset;
    }
    throw new Error("Server tidak menyelesaikan unggahan. Coba lagi.");
}

/** Riwayat dari server yang hanya menambah, jadi aman digabung dengan suntingan di editor. */
export const SERVER_ACTIONS = ["media_ditambah", "claude_ai", "kirim_crm"];

/**
 * Gabungkan tiga susunan: base adalah susunan terakhir yang sama dengan server,
 * local suntingan di editor, server susunan terbaru di server.
 * Yang ditambah di server ikut masuk, yang dihapus di editor tetap terhapus, dan suntingan editor menang.
 */
export function mergeProjectData(
    base: ProjectData,
    local: ProjectData,
    server: ProjectData,
): ProjectData {
    const added = <T extends { id: string }>(b: T[], l: T[], s: T[]): T[] => {
        const known = new Set([...b, ...l].map((x) => x.id));
        return s.filter((x) => !known.has(x.id));
    };
    const tracks = [...local.tracks];
    const known = new Set([...base.tracks, ...local.tracks].map((t) => t.id));
    server.tracks.forEach((t, i) => {
        if (known.has(t.id)) return;
        // Lapisan baru ditaruh di atas lapisan yang memang berada di bawahnya di server.
        const next = server.tracks
            .slice(i + 1)
            .find((n) => tracks.some((x) => x.id === n.id));
        const at = next
            ? tracks.findIndex((x) => x.id === next.id)
            : t.kind === "visual"
              ? tracks.findIndex((x) => x.kind === "audio")
              : -1;
        tracks.splice(at < 0 ? tracks.length : at, 0, t);
    });
    const trackIds = new Set(tracks.map((t) => t.id));
    return {
        version: 1,
        tracks,
        assets: [
            ...local.assets,
            ...added(base.assets, local.assets, server.assets),
        ],
        clips: [
            ...local.clips,
            ...added(base.clips, local.clips, server.clips),
        ].filter((c) => trackIds.has(c.trackId)),
    };
}
