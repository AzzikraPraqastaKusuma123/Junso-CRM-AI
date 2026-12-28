import {
    CalendarClock,
    CheckCircle2,
    Loader2,
    Send,
    Sparkles,
} from "lucide-react";
import { useEffect, useState } from "react";
import type { ProjectHistoryEntry, ProjectMeta } from "./types";

const PLATFORMS = [
    { key: "tiktok", label: "TikTok" },
    { key: "instagram", label: "Instagram" },
    { key: "facebook", label: "Facebook" },
    { key: "threads", label: "Threads" },
] as const;

const CHUNK = 2 * 1024 * 1024;
/** Batas video Upload Konten di CRM. */
const MAX_BYTES = 200 * 1024 * 1024;
/** Berapa kali satu potongan dicoba ulang saat internet putus atau server sibuk. */
const CHUNK_RETRIES = 3;

type Slot = { date: string; time: string; reason?: string };
type Scheduled = { platform: string; at: string | null; reason?: string };

const pad = (n: number) => String(n).padStart(2, "0");
const ymd = (d: Date) =>
    `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;

/** Besok jam 19.00, jam ramai penonton yang aman sebagai awal. */
function defaultSlot(): Slot {
    const d = new Date();
    d.setDate(d.getDate() + 1);
    return { date: ymd(d), time: "19:00" };
}

const labelOf = (key: string) =>
    PLATFORMS.find((p) => p.key === key)?.label ?? key;

const csrf = () =>
    document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')
        ?.content ?? "";

function defaultPlatforms(meta?: ProjectMeta | null): string[] {
    const p = (meta?.platform ?? "").toLowerCase();
    const picked = PLATFORMS.filter((x) => p.includes(x.key)).map((x) => x.key);
    return picked.length ? picked : ["tiktok", "instagram"];
}

function defaultCaption(meta?: ProjectMeta | null): string {
    if (!meta) return "";
    const tags = meta.hashtag.filter((h) => !meta.caption.includes(h));
    return [meta.caption.trim(), tags.join(" ")].filter(Boolean).join("\n\n");
}

/** Ambil token keamanan baru bila editor dibiarkan terbuka lama. */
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

/**
 * Kirim ke CRM. Potongan video boleh dicoba ulang saat internet putus atau server sibuk.
 * Kiriman akhir tidak dicoba ulang, agar draf di CRM tidak terbuat dua kali.
 */
async function postJson(url: string, body: FormData | object, retries = 0) {
    const isForm = body instanceof FormData;
    let refreshed = false;
    for (let attempt = 0; ; attempt++) {
        let res: Response;
        try {
            res = await fetch(url, {
                method: "POST",
                credentials: "same-origin",
                headers: {
                    Accept: "application/json",
                    "X-CSRF-TOKEN": csrf(),
                    ...(isForm ? {} : { "Content-Type": "application/json" }),
                },
                body: isForm ? body : JSON.stringify(body),
            });
        } catch {
            if (attempt < retries) {
                await wait(attempt);
                continue;
            }
            throw new Error(
                "Koneksi internet terputus. Periksa internet lalu klik Kirim lagi.",
            );
        }
        if (res.status === 419 && !refreshed && (await refreshCsrf())) {
            refreshed = true;
            attempt--;
            continue;
        }
        if ((res.status >= 500 || res.status === 429) && attempt < retries) {
            await wait(attempt);
            continue;
        }
        let json: any = null;
        try {
            json = await res.json();
        } catch {
            json = null;
        }
        if (!res.ok || json?.ok === false) {
            throw new Error(
                json?.message ??
                    (res.status === 401 || res.status === 419
                        ? "Sesi CRM habis. Muat ulang halaman lalu kirim lagi."
                        : "Gagal mengirim ke CRM."),
            );
        }
        return json;
    }
}

/**
 * Kirim video jadi ke Upload Konten CRM sebagai draf. Caption dan hashtag dari Tim AI sudah terisi.
 * Video tetap perlu disetujui di CRM sebelum mesin posting menayangkannya.
 */
export default function SendToCrm({
    projectId,
    blob,
    title,
    meta,
    duration,
    width,
    height,
    crmUrl,
    lastSent = null,
    onSent,
}: {
    projectId: string;
    blob: Blob;
    title: string;
    meta?: ProjectMeta | null;
    duration: number;
    width: number;
    height: number;
    crmUrl: string;
    /** Waktu terakhir video proyek ini dikirim ke Upload Konten. */
    lastSent?: string | null;
    onSent?: (history: ProjectHistoryEntry[]) => void;
}) {
    const tooBig = blob.size > MAX_BYTES;
    const [platforms, setPlatforms] = useState<string[]>(() =>
        defaultPlatforms(meta),
    );
    const [caption, setCaption] = useState(() => defaultCaption(meta));
    const [progress, setProgress] = useState<number | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [done, setDone] = useState<{
        url: string;
        count: number;
        jadwal: Scheduled[];
    } | null>(null);
    // Kapan tayang: jam dipilih sendiri, atau diusulkan CRM dari data views Junso.
    const [when, setWhen] = useState<"pilih" | "usul">("pilih");
    const [same, setSame] = useState(true);
    const [shared, setShared] = useState<Slot>(defaultSlot);
    const [slots, setSlots] = useState<Record<string, Slot>>({});
    const [suggesting, setSuggesting] = useState(false);

    // Jangan sampai halaman tertutup saat video masih diunggah.
    const sending = progress !== null;
    useEffect(() => {
        if (!sending) return;
        const stay = (e: BeforeUnloadEvent) => {
            e.preventDefault();
            e.returnValue = "";
        };
        window.addEventListener("beforeunload", stay);
        return () => window.removeEventListener("beforeunload", stay);
    }, [sending]);

    const slotOf = (key: string): Slot =>
        same ? shared : (slots[key] ?? shared);
    const setSlot = (key: string, patch: Partial<Slot>) =>
        setSlots((s) => ({
            ...s,
            [key]: { ...(s[key] ?? shared), ...patch, reason: undefined },
        }));

    /** Isi jam terbaik per platform dari CRM, tanpa AI dan tanpa token. */
    const suggest = async () => {
        setError(null);
        setSuggesting(true);
        try {
            const q = new URLSearchParams({ date: shared.date });
            platforms.forEach((p) => q.append("platforms[]", p));
            const res = await fetch(`/studio/crm/jam-terbaik?${q}`, {
                credentials: "same-origin",
                headers: { Accept: "application/json" },
            });
            const json = await res.json().catch(() => null);
            if (!res.ok || !json?.times)
                throw new Error(
                    json?.message ?? "Jam terbaik belum bisa diambil.",
                );
            const next: Record<string, Slot> = {};
            for (const p of platforms) {
                const t = json.times[p];
                next[p] =
                    t?.date && t?.time
                        ? { date: t.date, time: t.time, reason: t.reason }
                        : shared;
            }
            setSlots(next);
            setSame(false);
        } catch (e) {
            setError(
                e instanceof Error
                    ? e.message
                    : "Jam terbaik belum bisa diambil.",
            );
        } finally {
            setSuggesting(false);
        }
    };

    /** Jam tayang per platform untuk CRM, atau null bila ada yang salah. */
    const times = (): Record<string, string> | null => {
        if (when === "usul") return {};
        const out: Record<string, string> = {};
        const soonest = Date.now() + 5 * 60 * 1000;
        for (const p of platforms) {
            const s = slotOf(p);
            if (!s.date || !s.time) {
                setError(`Isi tanggal dan jam tayang ${labelOf(p)}.`);
                return null;
            }
            if (new Date(`${s.date}T${s.time}`).getTime() < soonest) {
                setError(
                    `Jam tayang ${labelOf(p)} minimal 5 menit dari sekarang.`,
                );
                return null;
            }
            out[p] = `${s.date} ${s.time}`;
        }
        return out;
    };

    const toggle = (key: string) =>
        setPlatforms((list) =>
            list.includes(key) ? list.filter((k) => k !== key) : [...list, key],
        );

    const send = async () => {
        setError(null);
        if (tooBig) return;
        const picked = times();
        if (picked === null) return;
        setProgress(0);
        try {
            const uploadId = Array.from(
                crypto.getRandomValues(new Uint8Array(12)),
            )
                .map((b) => b.toString(16).padStart(2, "0"))
                .join("");
            const total = Math.max(1, Math.ceil(blob.size / CHUNK));
            let path = "";
            for (let i = 0; i < total; i++) {
                const form = new FormData();
                form.append("upload_id", uploadId);
                form.append("index", String(i));
                form.append("total", String(total));
                form.append("size", String(blob.size));
                form.append(
                    "chunk",
                    blob.slice(i * CHUNK, (i + 1) * CHUNK),
                    "chunk.bin",
                );
                const res = await postJson(
                    `/studio/proyek/${projectId}/kirim/chunk`,
                    form,
                    CHUNK_RETRIES,
                );
                if (res.path) path = res.path;
                setProgress((i + 1) / total);
            }
            if (!path) throw new Error("Unggahan belum selesai. Kirim ulang.");
            const res = await postJson(`/studio/proyek/${projectId}/kirim`, {
                path,
                title,
                caption,
                platforms,
                duration: Math.round(duration * 100) / 100,
                width,
                height,
                times: picked,
            });
            if (Array.isArray(res.history)) onSent?.(res.history);
            setDone({
                url: res.url ?? `${crmUrl}/tasks?mode=upload`,
                count: res.platforms ?? platforms.length,
                jadwal: Array.isArray(res.jadwal) ? res.jadwal : [],
            });
        } catch (e) {
            setError(e instanceof Error ? e.message : "Gagal mengirim ke CRM.");
        } finally {
            setProgress(null);
        }
    };

    if (done) {
        return (
            <div className="mt-3 rounded-lg border border-emerald-500/40 bg-emerald-500/10 p-3 text-xs">
                <p className="flex items-center gap-1.5 font-semibold text-emerald-200">
                    <CheckCircle2 className="h-4 w-4" /> Terjadwal di dasbor
                    untuk {done.count} platform
                </p>
                {done.jadwal.length > 0 ? (
                    <ul className="mt-2 space-y-1">
                        {done.jadwal.map((j) => (
                            <li key={j.platform} className="flex gap-2">
                                <span className="w-20 shrink-0 font-medium text-white">
                                    {j.platform}
                                </span>
                                <span className="text-emerald-100/90">
                                    {j.at ?? "Jam diatur di Upload Konten"}
                                </span>
                            </li>
                        ))}
                    </ul>
                ) : null}
                <p className="mt-2 text-emerald-100/80">
                    Tayang otomatis sesuai jam setelah disetujui per platform di
                    Upload Konten. Jamnya masih bisa diubah di sana.
                </p>
                <a
                    href={done.url}
                    target="_blank"
                    rel="noreferrer"
                    className="mt-2 inline-block font-semibold text-brand underline"
                >
                    Buka Upload Konten di CRM
                </a>
            </div>
        );
    }

    return (
        <div className="mt-5 space-y-3 border-t border-line pt-5 text-xs">
            <p className="text-[13px] font-semibold">
                Kirim ke Upload Konten CRM
            </p>
            <div className="flex flex-wrap gap-1.5">
                {PLATFORMS.map((p) => (
                    <label
                        key={p.key}
                        className={`cursor-pointer rounded-full border px-3 py-1 focus-within:outline-2 focus-within:outline-brand ${platforms.includes(p.key) ? "border-brand bg-brand/15 text-white" : "border-line-2 text-muted"}`}
                    >
                        <input
                            type="checkbox"
                            className="sr-only"
                            checked={platforms.includes(p.key)}
                            onChange={() => toggle(p.key)}
                        />
                        {p.label}
                    </label>
                ))}
            </div>
            <textarea
                value={caption}
                onChange={(e) => setCaption(e.target.value)}
                rows={4}
                maxLength={2200}
                placeholder="Caption dan hashtag"
                className="w-full rounded-md border border-line-2 bg-panel-2 p-2.5 leading-relaxed outline-none focus:border-brand"
            />
            <div className="space-y-2 rounded-md border border-line-2 p-3">
                <p className="flex items-center gap-1.5 font-semibold">
                    <CalendarClock className="h-4 w-4 text-brand" /> Kapan
                    tayang?
                </p>
                <div className="grid grid-cols-2 gap-1 rounded-md bg-panel-2 p-1">
                    {(
                        [
                            ["pilih", "Pilih jam"],
                            ["usul", "Biar CRM usulkan"],
                        ] as const
                    ).map(([key, label]) => (
                        <button
                            key={key}
                            type="button"
                            onClick={() => setWhen(key)}
                            className={`rounded px-2 py-1.5 font-medium ${when === key ? "bg-brand text-navy" : "text-muted hover:text-white"}`}
                        >
                            {label}
                        </button>
                    ))}
                </div>
                {when === "usul" ? (
                    <p className="text-muted">
                        CRM memilih jam ramai penonton per platform dari data
                        views Junso. Jamnya bisa diubah di Upload Konten.
                    </p>
                ) : (
                    <>
                        <label className="flex items-center gap-2">
                            <input
                                type="checkbox"
                                checked={same}
                                onChange={(e) => setSame(e.target.checked)}
                            />
                            Jam sama untuk semua platform
                        </label>
                        {(same ? ["semua"] : platforms).map((key) => {
                            const s = key === "semua" ? shared : slotOf(key);
                            const update = (patch: Partial<Slot>) =>
                                key === "semua"
                                    ? setShared((v) => ({ ...v, ...patch }))
                                    : setSlot(key, patch);
                            return (
                                <div key={key}>
                                    <div className="flex items-center gap-2">
                                        <span className="w-20 shrink-0 text-muted">
                                            {key === "semua"
                                                ? "Semua"
                                                : labelOf(key)}
                                        </span>
                                        <input
                                            type="date"
                                            value={s.date}
                                            min={ymd(new Date())}
                                            onChange={(e) =>
                                                update({ date: e.target.value })
                                            }
                                            className="min-w-0 flex-1 rounded-md border border-line-2 bg-panel-2 px-2 py-1.5 outline-none focus:border-brand"
                                        />
                                        <input
                                            type="time"
                                            value={s.time}
                                            onChange={(e) =>
                                                update({ time: e.target.value })
                                            }
                                            className="w-24 rounded-md border border-line-2 bg-panel-2 px-2 py-1.5 outline-none focus:border-brand"
                                        />
                                    </div>
                                    {s.reason ? (
                                        <p className="mt-0.5 pl-22 text-[11px] text-muted">
                                            {s.reason}
                                        </p>
                                    ) : null}
                                </div>
                            );
                        })}
                        <button
                            type="button"
                            onClick={suggest}
                            disabled={suggesting || platforms.length === 0}
                            className="inline-flex items-center gap-1.5 text-brand hover:underline disabled:opacity-50"
                        >
                            {suggesting ? (
                                <Loader2 className="h-3.5 w-3.5 animate-spin" />
                            ) : (
                                <Sparkles className="h-3.5 w-3.5" />
                            )}
                            Isi jam terbaik dari data views
                        </button>
                    </>
                )}
            </div>
            {tooBig ? (
                <p className="text-red-300">
                    Video ini {(blob.size / 1024 / 1024).toFixed(0)} MB, batas
                    Upload Konten 200 MB. Pendekkan durasi video lalu ekspor
                    lagi.
                </p>
            ) : null}
            {lastSent && !tooBig ? (
                <p className="rounded-md border border-amber-400/30 bg-amber-400/10 px-3 py-2 text-amber-200">
                    Video proyek ini sudah pernah dikirim ke Upload Konten pada{" "}
                    {lastSent}. Kirim lagi akan membuat draf baru di CRM.
                </p>
            ) : null}
            {progress !== null ? (
                <p className="text-muted">
                    Jangan tutup halaman ini sampai unggahan selesai. Kalau
                    internet putus sebentar, unggahan dicoba ulang otomatis.
                </p>
            ) : null}
            {error ? <p className="text-red-300">{error}</p> : null}
            <button
                onClick={send}
                disabled={progress !== null || platforms.length === 0 || tooBig}
                className="inline-flex w-full items-center justify-center gap-1.5 rounded-md bg-brand px-3 py-2.5 font-semibold text-navy hover:bg-brand-hover disabled:opacity-40"
            >
                {progress !== null ? (
                    <>
                        <Loader2 className="h-4 w-4 animate-spin" /> Mengirim{" "}
                        {Math.round(progress * 100)}%
                    </>
                ) : (
                    <>
                        <Send className="h-4 w-4" />{" "}
                        {when === "usul"
                            ? "Kirim, jam diusulkan CRM"
                            : "Kirim dan jadwalkan"}
                    </>
                )}
            </button>
        </div>
    );
}
