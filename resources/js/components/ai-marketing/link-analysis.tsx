import { router } from "@inertiajs/react";
import {
    ChevronDown,
    CircleAlert,
    Eye,
    Film,
    Image as ImageIcon,
    Link2,
    RotateCcw,
    Sparkles,
    Trash2,
    TrendingDown,
    TrendingUp,
    Upload,
} from "lucide-react";
import { useEffect, useRef, useState } from "react";
import { Callout, timeAgo } from "@/components/ai-marketing/shared";
import type { StatusTone } from "@/components/ai-marketing/shared";
import { btn, SectionCard } from "@/components/ui";

type AnalysisResult = {
    ringkasan: string;
    hook: string;
    alur: string;
    teks_layar: string;
    audio: string;
    cta: string;
    produk: string[];
    alasan_performa: string;
    kelebihan: string[];
    kekurangan: string[];
    saran: string[];
    ide_versi_baru: { judul: string; hook: string; alur: string };
    komentar?: {
        sentimen: string;
        pertanyaan: string[];
        keberatan: string[];
        minat_beli: string;
        kata_populer: string[];
    };
    skor: number;
};

type Metrics = {
    account_type?: "official" | "affiliate";
    source?: string;
    saves?: number | null;
    followers?: number | null;
    music?: string;
    hashtags?: string[];
    comments_read?: number;
    posted_at?: string | null;
    duration_seconds?: number | null;
    views?: number | null;
    likes?: number | null;
    comments?: number | null;
    shares?: number | null;
    avg_watch_seconds?: number | null;
    product_clicks?: number | null;
    ctr_pct?: number | null;
    orders_count?: number | null;
    gmv?: number | null;
    compare?: {
        sample: number;
        avg_views: number;
        views_x: number | null;
        likes_x: number | null;
        comments_x: number | null;
        shares_x: number | null;
    };
};

export type LinkAnalysisItem = {
    id: number;
    url: string;
    platform: string;
    platform_label: string;
    ownership: "junso" | "luar";
    mode: "video" | "sampul" | "teks" | null;
    status: "antre" | "proses" | "selesai" | "gagal" | "perlu_rekaman";
    title: string | null;
    author: string | null;
    cover_url: string | null;
    metrics: Metrics | null;
    result: AnalysisResult | null;
    claims: Array<{ phrase: string; level: string; reason: string }>;
    error: string | null;
    tokens: number;
    created_at: string | null;
    finished_at: string | null;
    by: string | null;
    can_control: boolean;
};

type WeeklyPost = {
    id: number;
    platform: string;
    platform_label: string;
    title: string;
    url: string;
    cover_url: string | null;
    posted_at: string | null;
    account_type?: "official" | "affiliate";
    views: number;
    likes: number;
    comments: number;
    shares: number;
};

export type LinkAnalysisData = {
    items: LinkAnalysisItem[];
    weekly: { days: number; best: WeeklyPost[]; worst: WeeklyPost[] };
    usedToday: number;
    dailyLimit: number;
    maxLinks: number;
    canRun: boolean;
    installed?: boolean;
};

const STATUS: Record<
    LinkAnalysisItem["status"],
    { label: string; tone: StatusTone }
> = {
    antre: { label: "Antre", tone: "neutral" },
    proses: { label: "Sedang dianalisis", tone: "info" },
    selesai: { label: "Selesai", tone: "success" },
    gagal: { label: "Gagal", tone: "danger" },
    perlu_rekaman: { label: "Perlu rekaman", tone: "warning" },
};

const BADGE: Record<StatusTone, string> = {
    info: "bg-sky-50 text-sky-800 ring-sky-200",
    neutral: "bg-slate-100 text-slate-700 ring-slate-200",
    warning: "bg-amber-50 text-amber-800 ring-amber-200",
    danger: "bg-rose-50 text-rose-700 ring-rose-200",
    success: "bg-emerald-50 text-emerald-700 ring-emerald-200",
};

const MODE_LABEL: Record<NonNullable<LinkAnalysisItem["mode"]>, string> = {
    video: "AI menonton video penuh",
    sampul: "AI hanya melihat sampul dan caption",
    teks: "AI hanya membaca caption dan angka",
};

const nf = new Intl.NumberFormat("id-ID");

function readXsrfToken(): string {
    const m = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);

    return m ? decodeURIComponent(m[1]) : "";
}

async function uploadRecording(
    file: File,
    maxDirectUploadBytes: number,
    onPct: (pct: number) => void,
): Promise<{ token: string; name: string }> {
    const chunkSize = Math.max(
        262144,
        Math.min(1024 * 1024, Math.floor(maxDirectUploadBytes * 0.7)),
    );
    const total = Math.max(1, Math.ceil(file.size / chunkSize));
    const uploadId = `l${Date.now()}_${Math.random().toString(36).slice(2, 10)}`;
    let token = "";
    let name = file.name;

    for (let i = 0; i < total; i++) {
        const fd = new FormData();
        fd.append("upload_id", uploadId);
        fd.append("chunk_index", String(i));
        fd.append("total_chunks", String(total));
        fd.append("file_name", file.name);
        fd.append("file_mime", file.type || "video/mp4");
        fd.append(
            "chunk",
            file.slice(i * chunkSize, Math.min(file.size, (i + 1) * chunkSize)),
            `${file.name}.part`,
        );
        const res = await fetch("/ai-marketing/analisis-link/rekaman", {
            method: "POST",
            headers: {
                Accept: "application/json",
                "X-XSRF-TOKEN": readXsrfToken(),
            },
            body: fd,
        });
        const json = (await res.json().catch(() => ({}))) as {
            complete?: boolean;
            token?: string;
            name?: string;
            message?: string;
        };
        if (!res.ok) {
            throw new Error(json.message || "Gagal mengunggah rekaman.");
        }
        onPct(Math.round(((i + 1) / total) * 100));
        if (json.complete && json.token) {
            token = json.token;
            name = json.name ?? name;
        }
    }

    if (!token) {
        throw new Error("Rekaman belum selesai disusun di server.");
    }

    return { token, name };
}

function notesFrom(item: LinkAnalysisItem): string {
    const r = item.result;
    if (!r) {
        return "";
    }
    const lines = [
        `Buat versi baru dari analisis link ${item.platform_label}: ${item.url}`,
        r.kelebihan.length
            ? `Kekuatan yang ditiru: ${r.kelebihan.slice(0, 3).join("; ")}`
            : "",
        r.hook ? `Hook asli: ${r.hook}` : "",
        r.ide_versi_baru.judul
            ? `Ide: ${r.ide_versi_baru.judul}. Hook: ${r.ide_versi_baru.hook}. Alur: ${r.ide_versi_baru.alur}`
            : "",
        r.saran.length ? `Saran: ${r.saran.join("; ")}` : "",
        "Jangan menjiplak. Sesuaikan dengan produk Junso dan klaim resmi.",
    ];

    return lines.filter(Boolean).join("\n").slice(0, 1000);
}

function Badge({ tone, children }: { tone: StatusTone; children: string }) {
    return (
        <span
            className={`inline-flex shrink-0 items-center rounded-full px-2 py-0.5 text-[11px] font-semibold ring-1 ${BADGE[tone]}`}
        >
            {children}
        </span>
    );
}

function Times({ value }: { value: number | null | undefined }) {
    if (value === null || value === undefined) {
        return null;
    }
    const up = value >= 1;

    return (
        <span
            className={`block text-[11px] font-semibold ${up ? "text-emerald-700" : "text-rose-700"}`}
        >
            {value.toLocaleString("id-ID")}x rata-rata
        </span>
    );
}

function MetricsGrid({ m }: { m: Metrics }) {
    const own = m.compare !== undefined;
    const num = (v: number | null | undefined) =>
        v === null || v === undefined ? null : nf.format(v);
    const cells: Array<[string, string | null, number | null | undefined]> = [
        [
            "Views",
            own ? nf.format(m.views ?? 0) : num(m.views),
            m.compare?.views_x,
        ],
        [
            "Likes",
            own ? nf.format(m.likes ?? 0) : num(m.likes),
            m.compare?.likes_x,
        ],
        [
            "Komentar",
            own ? nf.format(m.comments ?? 0) : num(m.comments),
            m.compare?.comments_x,
        ],
        [
            "Share",
            own ? nf.format(m.shares ?? 0) : num(m.shares),
            m.compare?.shares_x,
        ],
        ["Simpan", num(m.saves), null],
        ["Pengikut akun", num(m.followers), null],
    ];
    if (m.avg_watch_seconds) {
        cells.push([
            "Rata-rata ditonton",
            `${m.avg_watch_seconds} detik`,
            null,
        ]);
    }
    if (m.duration_seconds && !own) {
        cells.push(["Durasi", `${m.duration_seconds} detik`, null]);
    }
    cells.push(["Klik produk", num(m.product_clicks), null]);
    cells.push(["Pesanan", num(m.orders_count), null]);
    if (m.gmv !== null && m.gmv !== undefined) {
        cells.push(["GMV", `Rp ${nf.format(Math.round(m.gmv))}`, null]);
    }
    const shown = cells.filter(([, value]) => value !== null);

    return (
        <div>
            {shown.length ? (
                <div className="grid grid-cols-2 gap-2 @xl:grid-cols-4">
                    {shown.map(([label, value, x]) => (
                        <div
                            key={label}
                            className="rounded-lg border border-border-subtle bg-surface-muted/40 px-2.5 py-2"
                        >
                            <p className="text-[11px] text-text-muted">
                                {label}
                            </p>
                            <p className="text-sm font-semibold text-text-primary tabular-nums">
                                {value}
                                <Times value={x} />
                            </p>
                        </div>
                    ))}
                </div>
            ) : null}
            {m.compare && m.compare.sample > 1 ? (
                <p className="mt-1.5 text-[11px] text-text-muted">
                    Dibanding rata-rata {m.compare.sample} konten akun ini di
                    platform yang sama selama 90 hari, rata-rata{" "}
                    {nf.format(m.compare.avg_views)} views.
                </p>
            ) : null}
            {m.music || m.hashtags?.length ? (
                <p className="mt-1.5 text-[11px] text-text-muted">
                    {m.music ? `Musik: ${m.music}. ` : ""}
                    {m.hashtags?.length
                        ? `Hashtag: ${m.hashtags.map((h) => `#${h}`).join(" ")}`
                        : ""}
                </p>
            ) : null}
            {m.source || m.comments_read ? (
                <p className="mt-1 text-[11px] text-text-muted">
                    {m.source ? `Sumber angka: ${m.source}. ` : ""}
                    {m.comments_read
                        ? `${m.comments_read} komentar teratas ikut dibaca AI.`
                        : ""}
                </p>
            ) : null}
        </div>
    );
}

function Block({ title, children }: { title: string; children: string }) {
    if (!children) {
        return null;
    }

    return (
        <div>
            <p className="text-[12px] font-semibold text-text-primary">
                {title}
            </p>
            <p className="mt-0.5 text-[13px] leading-relaxed whitespace-pre-line text-text-secondary">
                {children}
            </p>
        </div>
    );
}

function List({ title, items }: { title: string; items: string[] }) {
    if (!items.length) {
        return null;
    }

    return (
        <div>
            <p className="text-[12px] font-semibold text-text-primary">
                {title}
            </p>
            <ul className="mt-0.5 list-disc space-y-0.5 pl-4 text-[13px] leading-relaxed text-text-secondary">
                {items.map((t, i) => (
                    <li key={i}>{t}</li>
                ))}
            </ul>
        </div>
    );
}

function RecordingPicker({
    file,
    onChange,
    disabled,
    label,
}: {
    file: File | null;
    onChange: (f: File | null) => void;
    disabled?: boolean;
    label?: string;
}) {
    const ref = useRef<HTMLInputElement | null>(null);

    return (
        <div className="flex flex-wrap items-center gap-2">
            <input
                ref={ref}
                type="file"
                accept="video/*"
                className="hidden"
                onChange={(e) => {
                    onChange(e.target.files?.[0] ?? null);
                    e.target.value = "";
                }}
            />
            <button
                type="button"
                disabled={disabled}
                onClick={() => ref.current?.click()}
                className={btn.secondary}
            >
                <Upload className="h-4 w-4" />
                {label ?? (file ? "Ganti rekaman" : "Pasang rekaman layar")}
            </button>
            {file ? (
                <span className="text-xs text-text-muted">
                    {file.name} ({(file.size / 1048576).toFixed(1)} MB)
                    <button
                        type="button"
                        onClick={() => onChange(null)}
                        className="ml-2 font-semibold text-rose-700 underline"
                    >
                        Lepas
                    </button>
                </span>
            ) : null}
        </div>
    );
}

function Detail({
    item,
    maxDirectUploadBytes,
    onCreateVersion,
}: {
    item: LinkAnalysisItem;
    maxDirectUploadBytes: number;
    onCreateVersion: (notes: string) => void;
}) {
    const r = item.result;
    const [file, setFile] = useState<File | null>(null);
    const [pct, setPct] = useState<number | null>(null);
    const [err, setErr] = useState<string | null>(null);
    const canRetry =
        item.can_control &&
        (item.status === "gagal" ||
            item.status === "perlu_rekaman" ||
            item.status === "selesai");

    const retry = async (chosen: File | null = file) => {
        setErr(null);
        let token = "";
        try {
            if (chosen) {
                const up = await uploadRecording(
                    chosen,
                    maxDirectUploadBytes,
                    setPct,
                );
                token = up.token;
            }
        } catch (e) {
            setErr(e instanceof Error ? e.message : "Gagal mengunggah.");
            setPct(null);

            return;
        }
        router.post(
            `/ai-marketing/analisis-link/${item.id}/ulang`,
            token ? { recording_token: token } : {},
            {
                preserveScroll: true,
                onFinish: () => {
                    setPct(null);
                    setFile(null);
                },
            },
        );
    };

    const remove = () => {
        if (!window.confirm("Hapus analisis ini?")) {
            return;
        }
        router.delete(`/ai-marketing/analisis-link/${item.id}`, {
            preserveScroll: true,
        });
    };

    return (
        <div className="space-y-3 border-t border-border-subtle px-3 pt-3 pb-3.5">
            <a
                href={item.url}
                target="_blank"
                rel="noopener noreferrer nofollow"
                className="block truncate text-xs font-medium text-navy underline"
            >
                {item.url}
            </a>

            {item.metrics ? <MetricsGrid m={item.metrics} /> : null}

            {item.error && item.status !== "selesai" ? (
                <Callout
                    tone={item.status === "proses" ? "info" : "warning"}
                    icon={<CircleAlert className="h-4 w-4" />}
                >
                    {item.error}
                </Callout>
            ) : null}

            {r ? (
                <div className="space-y-2.5">
                    <div className="flex flex-wrap items-center gap-2">
                        <span className="rounded-lg bg-navy px-2 py-0.5 text-sm font-semibold text-white tabular-nums">
                            Skor {r.skor}
                        </span>
                        {item.mode ? (
                            <span className="text-xs text-text-muted">
                                {MODE_LABEL[item.mode]}
                            </span>
                        ) : null}
                    </div>
                    <Block title="Ringkasan">{r.ringkasan}</Block>
                    <Block title="Hook 3 detik pertama">{r.hook}</Block>
                    <Block title="Alur dan tempo">{r.alur}</Block>
                    <Block title="Teks di layar">{r.teks_layar}</Block>
                    <Block title="Audio">{r.audio}</Block>
                    <Block title="Ajakan atau CTA">{r.cta}</Block>
                    <List title="Produk yang tampil" items={r.produk} />
                    <Block title="Kenapa performanya begini">
                        {r.alasan_performa}
                    </Block>
                    <div className="grid grid-cols-1 gap-2.5 @xl:grid-cols-2">
                        <List title="Kelebihan" items={r.kelebihan} />
                        <List title="Kekurangan" items={r.kekurangan} />
                    </div>
                    {r.komentar &&
                    (r.komentar.sentimen || r.komentar.pertanyaan.length) ? (
                        <div className="rounded-lg border border-sky-200 bg-sky-50/50 p-2.5">
                            <p className="text-[12px] font-semibold text-sky-900">
                                Analisis komentar
                            </p>
                            <div className="mt-1 space-y-1.5">
                                <Block title="Sentimen">
                                    {r.komentar.sentimen}
                                </Block>
                                <List
                                    title="Pertanyaan yang sering muncul"
                                    items={r.komentar.pertanyaan}
                                />
                                <List
                                    title="Keberatan penonton"
                                    items={r.komentar.keberatan}
                                />
                                <Block title="Tanda minat beli">
                                    {r.komentar.minat_beli}
                                </Block>
                                <List
                                    title="Kata yang sering dipakai"
                                    items={r.komentar.kata_populer}
                                />
                            </div>
                        </div>
                    ) : null}
                    <List title="3 saran" items={r.saran} />
                    {r.ide_versi_baru.judul ? (
                        <div className="rounded-lg border border-emerald-200 bg-emerald-50/50 p-2.5">
                            <p className="text-[12px] font-semibold text-emerald-800">
                                Ide versi baru: {r.ide_versi_baru.judul}
                            </p>
                            <p className="mt-0.5 text-[13px] text-text-secondary">
                                <span className="font-semibold">Hook:</span>{" "}
                                {r.ide_versi_baru.hook}
                            </p>
                            <p className="mt-0.5 text-[13px] whitespace-pre-line text-text-secondary">
                                {r.ide_versi_baru.alur}
                            </p>
                        </div>
                    ) : null}
                    {item.claims.length ? (
                        <Callout
                            tone="danger"
                            icon={<CircleAlert className="h-4 w-4" />}
                        >
                            <p className="font-semibold">
                                Kata berisiko ditemukan
                            </p>
                            <ul className="mt-0.5 list-disc pl-4">
                                {item.claims.map((c) => (
                                    <li key={c.phrase + c.level}>
                                        "{c.phrase}": {c.reason}
                                    </li>
                                ))}
                            </ul>
                        </Callout>
                    ) : null}
                </div>
            ) : null}

            {item.status === "perlu_rekaman" && item.can_control ? (
                <div className="rounded-lg border border-amber-200 bg-amber-50/60 p-2.5">
                    <p className="text-[12.5px] font-semibold text-amber-900">
                        Supaya AI bisa menonton video ini
                    </p>
                    <p className="mt-0.5 text-[12.5px] leading-relaxed text-amber-900">
                        Buka link di HP, putar videonya sambil rekam layar
                        sampai selesai, lalu pilih file rekamannya di sini.
                        Analisis langsung berjalan setelah rekaman terunggah.
                    </p>
                    <div className="mt-2">
                        <RecordingPicker
                            file={file}
                            onChange={(f) => {
                                setFile(f);
                                if (f) {
                                    void retry(f);
                                }
                            }}
                            disabled={pct !== null}
                            label="Pilih rekaman dan analisis"
                        />
                    </div>
                </div>
            ) : null}
            {item.status === "gagal" && item.can_control ? (
                <RecordingPicker
                    file={file}
                    onChange={setFile}
                    disabled={pct !== null}
                />
            ) : null}
            {item.status === "selesai" &&
            item.mode !== "video" &&
            item.can_control ? (
                <div className="space-y-1.5">
                    <p className="text-[11.5px] text-text-muted">
                        Video ini belum ditonton AI. Pasang rekaman layar bila
                        ingin analisis video penuh.
                    </p>
                    <RecordingPicker
                        file={file}
                        onChange={(f) => {
                            setFile(f);
                            if (f) {
                                void retry(f);
                            }
                        }}
                        disabled={pct !== null}
                        label="Pilih rekaman dan analisis ulang"
                    />
                </div>
            ) : null}
            {pct !== null ? (
                <p className="text-xs text-text-muted">
                    Mengunggah rekaman {pct}%
                </p>
            ) : null}
            {err ? <p className="text-xs text-rose-700">{err}</p> : null}

            <div className="flex flex-wrap items-center gap-2">
                {r ? (
                    <button
                        type="button"
                        onClick={() => onCreateVersion(notesFrom(item))}
                        className={btn.primary}
                    >
                        <Sparkles className="h-4 w-4" />
                        Buat versi baru dari analisis ini
                    </button>
                ) : null}
                {canRetry ? (
                    <button
                        type="button"
                        onClick={() => void retry()}
                        disabled={pct !== null}
                        className={btn.secondary}
                    >
                        <RotateCcw className="h-4 w-4" />
                        {item.status === "selesai"
                            ? "Analisis ulang"
                            : "Coba lagi"}
                    </button>
                ) : null}
                {item.can_control ? (
                    <button
                        type="button"
                        onClick={remove}
                        className={btn.ghost}
                    >
                        <Trash2 className="h-4 w-4" />
                        Hapus
                    </button>
                ) : null}
                <span className="ml-auto text-[11px] text-text-muted">
                    {item.by ? `${item.by} · ` : ""}
                    {timeAgo(item.created_at)}
                    {item.tokens ? ` · ${nf.format(item.tokens)} token` : ""}
                </span>
            </div>
        </div>
    );
}

function Row({
    item,
    maxDirectUploadBytes,
    onCreateVersion,
}: {
    item: LinkAnalysisItem;
    maxDirectUploadBytes: number;
    onCreateVersion: (notes: string) => void;
}) {
    const [open, setOpen] = useState(item.status === "perlu_rekaman");
    const s = STATUS[item.status];

    // Link yang butuh rekaman langsung terbuka supaya tombol unggah terlihat.
    useEffect(() => {
        if (item.status === "perlu_rekaman") {
            setOpen(true);
        }
    }, [item.status]);

    return (
        <li className="rounded-xl border border-border-subtle bg-surface">
            <button
                type="button"
                onClick={() => setOpen(!open)}
                aria-expanded={open}
                className="flex w-full items-center gap-3 px-3 py-2.5 text-left"
            >
                <span className="flex h-12 w-12 shrink-0 items-center justify-center overflow-hidden rounded-lg bg-surface-muted text-text-muted">
                    {item.cover_url ? (
                        <img
                            src={item.cover_url}
                            alt=""
                            loading="lazy"
                            referrerPolicy="no-referrer"
                            className="h-full w-full object-cover"
                            onError={(e) => {
                                e.currentTarget.style.display = "none";
                            }}
                        />
                    ) : (
                        <Link2 className="h-5 w-5" />
                    )}
                </span>
                <span className="min-w-0 flex-1">
                    <span className="flex flex-wrap items-center gap-1.5">
                        <span className="text-[12px] font-semibold text-text-primary">
                            {item.platform_label}
                        </span>
                        <span className="text-[11px] text-text-muted">
                            {item.ownership !== "junso"
                                ? "Akun lain"
                                : item.metrics?.account_type === "affiliate"
                                  ? "Video affiliate"
                                  : "Konten Junso"}
                        </span>
                        <Badge tone={s.tone}>{s.label}</Badge>
                    </span>
                    <span className="mt-0.5 block truncate text-[13px] text-text-secondary">
                        {item.title || item.url}
                    </span>
                    {item.mode ? (
                        <span className="mt-0.5 flex items-center gap-1 text-[11px] text-text-muted">
                            {item.mode === "video" ? (
                                <Film className="h-3 w-3" />
                            ) : (
                                <ImageIcon className="h-3 w-3" />
                            )}
                            {MODE_LABEL[item.mode]}
                        </span>
                    ) : null}
                </span>
                {item.result ? (
                    <span className="shrink-0 text-sm font-semibold text-navy tabular-nums">
                        {item.result.skor}
                    </span>
                ) : null}
                <ChevronDown
                    className={`h-4 w-4 shrink-0 text-text-muted transition-transform ${open ? "rotate-180" : ""}`}
                />
            </button>
            {open ? (
                <Detail
                    item={item}
                    maxDirectUploadBytes={maxDirectUploadBytes}
                    onCreateVersion={onCreateVersion}
                />
            ) : null}
        </li>
    );
}

function WeeklyList({
    title,
    icon,
    posts,
    canRun,
    onAnalyze,
    empty,
}: {
    title: string;
    icon: React.ReactNode;
    posts: WeeklyPost[];
    canRun: boolean;
    onAnalyze: (postId: number) => void;
    empty: string;
}) {
    return (
        <div className="min-w-0">
            <p className="flex items-center gap-1.5 text-[13px] font-semibold text-text-primary">
                {icon}
                {title}
            </p>
            {posts.length === 0 ? (
                <p className="mt-1.5 text-xs text-text-muted">{empty}</p>
            ) : (
                <ol className="mt-1.5 space-y-1.5">
                    {posts.map((p) => (
                        <li
                            key={p.id}
                            className="flex items-center gap-2 rounded-lg border border-border-subtle px-2.5 py-2"
                        >
                            <span className="min-w-0 flex-1">
                                <span className="block truncate text-[12.5px] font-medium text-text-primary">
                                    {p.title}
                                </span>
                                <span className="flex items-center gap-1 text-[11px] text-text-muted">
                                    {p.platform_label} ·{" "}
                                    {p.account_type === "affiliate"
                                        ? "Affiliate · "
                                        : ""}
                                    <Eye className="h-3 w-3" />
                                    {nf.format(p.views)} ·{" "}
                                    {timeAgo(p.posted_at)}
                                </span>
                            </span>
                            {canRun ? (
                                <button
                                    type="button"
                                    onClick={() => onAnalyze(p.id)}
                                    className="shrink-0 rounded-lg px-2 py-1 text-xs font-semibold text-navy ring-1 ring-navy/25 hover:bg-navy/5"
                                >
                                    Analisis
                                </button>
                            ) : null}
                        </li>
                    ))}
                </ol>
            )}
        </div>
    );
}

export function LinkAnalysisPanel({
    data,
    aiReady,
    maxDirectUploadBytes = 1500000,
    onCreateVersion,
}: {
    data: LinkAnalysisData;
    aiReady: boolean;
    maxDirectUploadBytes?: number;
    onCreateVersion: (notes: string) => void;
}) {
    const [urls, setUrls] = useState("");
    const [file, setFile] = useState<File | null>(null);
    const [pct, setPct] = useState<number | null>(null);
    const [err, setErr] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);
    const inFlight = useRef(false);
    const left = Math.max(0, data.dailyLimit - data.usedToday);
    const linkCount = urls.split(/[\s,]+/).filter(Boolean).length;
    const pendingId =
        [...data.items]
            .reverse()
            .find((i) => i.status === "antre" || i.status === "proses")?.id ??
        null;

    // Analisis yang antre dijalankan dari halaman ini, lalu daftar diperbarui sendiri.
    useEffect(() => {
        if (pendingId === null) {
            return;
        }
        const tick = async () => {
            if (inFlight.current) {
                return;
            }
            inFlight.current = true;
            try {
                await fetch(`/ai-marketing/analisis-link/${pendingId}/proses`, {
                    method: "POST",
                    headers: {
                        Accept: "application/json",
                        "X-XSRF-TOKEN": readXsrfToken(),
                    },
                });
            } catch {
                // Dicoba lagi di putaran berikutnya.
            } finally {
                inFlight.current = false;
                router.reload({ only: ["linkAnalysis"] });
            }
        };
        const first = window.setTimeout(tick, 800);
        const id = window.setInterval(tick, 7000);

        return () => {
            window.clearTimeout(first);
            window.clearInterval(id);
        };
    }, [pendingId]);

    const analyzePost = (postId: number) =>
        router.post(
            "/ai-marketing/analisis-link",
            { post_id: postId },
            { preserveScroll: true },
        );

    const send = async (raw: string, recording: File | null) => {
        setErr(null);
        let token = "";
        let name = "";
        setBusy(true);
        try {
            if (recording) {
                const up = await uploadRecording(
                    recording,
                    maxDirectUploadBytes,
                    setPct,
                );
                token = up.token;
                name = up.name;
            }
        } catch (e) {
            setErr(e instanceof Error ? e.message : "Gagal mengunggah.");
            setPct(null);
            setBusy(false);

            return;
        }
        router.post(
            "/ai-marketing/analisis-link",
            {
                urls: raw,
                ...(token
                    ? { recording_token: token, recording_name: name }
                    : {}),
            },
            {
                preserveScroll: true,
                onSuccess: () => {
                    if (raw === urls) {
                        setUrls("");
                        setFile(null);
                    }
                },
                onFinish: () => {
                    setBusy(false);
                    setPct(null);
                },
            },
        );
    };

    return (
        <div className="space-y-3.5">
            <SectionCard
                title="Analisis link konten"
                subtitle="Tempel link video akun mana pun dari TikTok, Instagram, Facebook, YouTube, Shopee Video, atau Threads. AI membedah hook, alur, CTA, angka, komentar penonton, dan alasan performanya, lalu memberi saran dan ide versi baru untuk Junso."
            >
                {data.installed === false ? (
                    <Callout
                        tone="warning"
                        icon={<CircleAlert className="h-4 w-4" />}
                    >
                        Analisis Link belum siap. Minta Administrator
                        menjalankan migrasi database terbaru.
                    </Callout>
                ) : !data.canRun ? (
                    <Callout tone="info">
                        Untuk menganalisis link, minta izin Jalankan Tim AI
                        Marketing ke Administrator.
                    </Callout>
                ) : (
                    <div className="space-y-2.5">
                        <textarea
                            rows={3}
                            value={urls}
                            onChange={(e) => setUrls(e.target.value)}
                            maxLength={3000}
                            placeholder={`Satu link per baris, maksimal ${data.maxLinks} link`}
                            aria-label="Link video"
                            className="w-full rounded-lg border border-border-subtle bg-surface px-3 py-2 text-[13.5px] text-text-primary focus:border-navy focus:ring-2 focus:ring-navy/15 focus:outline-none"
                        />
                        <RecordingPicker
                            file={file}
                            onChange={setFile}
                            disabled={busy || linkCount > 1}
                        />
                        <p className="text-[11.5px] leading-relaxed text-text-muted">
                            Untuk konten akun lain, AI membaca angka, caption,
                            sampul, dan komentar yang terbuka untuk umum, lalu
                            menonton videonya bila bisa diambil. YouTube memakai
                            API resmi, Instagram akun bisnis atau kreator
                            memakai koneksi Instagram Junso, dan TikTok,
                            Facebook, Threads, serta Shopee dibaca dari halaman
                            publiknya. Bila halaman menolak, pasang rekaman
                            layar. Rekaman hanya bisa untuk satu link.
                        </p>
                        {pct !== null ? (
                            <p className="text-xs text-text-muted">
                                Mengunggah rekaman {pct}%
                            </p>
                        ) : null}
                        {err ? (
                            <p className="text-xs text-rose-700">{err}</p>
                        ) : null}
                        <div className="flex flex-wrap items-center gap-2">
                            <button
                                type="button"
                                disabled={
                                    busy ||
                                    !aiReady ||
                                    linkCount === 0 ||
                                    linkCount > data.maxLinks ||
                                    left === 0 ||
                                    (file !== null && linkCount !== 1)
                                }
                                onClick={() => send(urls, file)}
                                className={btn.primary}
                            >
                                <Sparkles className="h-4 w-4" />
                                {busy ? "Mengirim" : "Analisis sekarang"}
                            </button>
                            <span className="text-xs text-text-muted">
                                Sisa jatah hari ini {left} dari{" "}
                                {data.dailyLimit}
                            </span>
                        </div>
                    </div>
                )}
            </SectionCard>

            <SectionCard
                title={
                    data.weekly.days === 7
                        ? "Konten Junso minggu ini"
                        : "Konten Junso 30 hari terakhir"
                }
                subtitle="Diurutkan dari views. Tekan Analisis untuk tahu kenapa konten ini naik atau turun. AI hanya berjalan saat tombol ditekan."
            >
                <div className="grid grid-cols-1 gap-3.5 @3xl:grid-cols-2">
                    <WeeklyList
                        title="Terbaik"
                        icon={
                            <TrendingUp className="h-4 w-4 text-emerald-700" />
                        }
                        posts={data.weekly.best}
                        canRun={data.canRun && aiReady && left > 0}
                        onAnalyze={analyzePost}
                        empty="Belum ada konten tersinkron di periode ini."
                    />
                    <WeeklyList
                        title="Terlemah"
                        icon={
                            <TrendingDown className="h-4 w-4 text-rose-700" />
                        }
                        posts={data.weekly.worst}
                        canRun={data.canRun && aiReady && left > 0}
                        onAnalyze={analyzePost}
                        empty="Konten terlemah muncul setelah konten berumur 2 hari."
                    />
                </div>
            </SectionCard>

            <SectionCard
                title="Riwayat analisis"
                subtitle="20 analisis terakhir. Klik untuk melihat hasil lengkap."
            >
                {data.items.length === 0 ? (
                    <p className="text-sm text-text-muted">
                        Belum ada analisis. Tempel link di atas untuk mulai.
                    </p>
                ) : (
                    <ul className="space-y-2">
                        {data.items.map((item) => (
                            <Row
                                key={item.id}
                                item={item}
                                maxDirectUploadBytes={maxDirectUploadBytes}
                                onCreateVersion={onCreateVersion}
                            />
                        ))}
                    </ul>
                )}
            </SectionCard>
        </div>
    );
}
