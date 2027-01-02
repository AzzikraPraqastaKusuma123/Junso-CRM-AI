import { Head, router, useForm, usePage } from "@inertiajs/react";
import {
    BarChart3,
    Check,
    ExternalLink,
    ImagePlus,
    Link2,
    Loader2,
    Megaphone,
    Radio,
    RotateCcw,
    Sparkles,
    Upload,
    X,
} from "lucide-react";
import { useEffect, useRef, useState } from "react";
import {
    AccessNotice,
    AgentMenu,
    field,
    label,
    readXsrf,
    textareaField,
    wib,
} from "@/components/agents/agent-shell";
import { PageHeader, SectionCard, btn } from "@/components/ui";
import type { SharedProps } from "@/types";

type PlatformKey = "tiktok" | "instagram" | "facebook" | "threads";

type Slot = {
    id: number;
    platform: PlatformKey;
    label: string;
    caption: string | null;
    date: string | null;
    time: string | null;
    when: string | null;
    reason: string | null;
    status: "draf" | "dijadwalkan" | "ditolak";
    post: { status: string; url: string | null; error: string | null; broadcast_id: number | null } | null;
    views: number | null;
    likes: number | null;
    comments: number | null;
    stats_checked_at: string | null;
    stats_error: string | null;
};

type MediaKind = "video" | "foto" | "carousel" | "teks";

type Plan = {
    id: number;
    status: "menyusun" | "draf" | "dijadwalkan" | "selesai";
    status_message: string | null;
    title: string | null;
    media_kind: MediaKind;
    kind_label: string;
    images: string[];
    video_summary: string | null;
    item: { id: number; title: string; approved: boolean } | null;
    brief: { id: number; title: string; status: string } | null;
    has_video: boolean;
    ai_engine: string | null;
    notes: string | null;
    creator: string | null;
    created_at: string | null;
    slots: Slot[];
};

type Item = {
    id: number;
    title: string;
    approved: boolean;
    post_date: string | null;
    status: string | null;
    video: string | null;
};

type LiveBroadcast = {
    id: number;
    kind: string;
    platform: string;
    format: string;
    status: string;
    status_label: string;
    when: string | null;
    url: string | null;
    error: string | null;
};

type LiveNotice = {
    id: number;
    status: "draf" | "disetujui" | "dibatalkan";
    drafts: Record<string, Record<string, string>>;
    channels: string[];
    poster_url: string | null;
    ai_engine: string | null;
    approved_by: string | null;
    started_at: string | null;
    broadcasts: LiveBroadcast[];
    wa: { status: string; when: string | null }[];
};

type LiveRow = {
    schedule_id: number;
    host: string;
    title: string | null;
    platform: string | null;
    status: string;
    when: string;
    notice: LiveNotice | null;
};

type Props = SharedProps & {
    canEdit: boolean;
    isAdmin: boolean;
    today: string;
    platforms: { key: PlatformKey; label: string; caption_max: number }[];
    connections: Record<PlatformKey, { ready: boolean; account: string | null; note: string | null }>;
    threads: { configured: boolean; connected: boolean; username: string | null; expires_at: string | null; redirect_uri: string };
    publishHere: boolean;
    items: Item[];
    briefs: { id: number; title: string; status: string }[];
    plans: Plan[];
    kinds: { key: MediaKind; label: string; platforms: PlatformKey[] }[];
    liveStages: { key: string; label: string }[];
    liveChannels: { key: string; label: string }[];
    lives: LiveRow[];
};

const PLAN_STATUS: Record<Plan["status"], string> = {
    menyusun: "AI sedang menonton video",
    draf: "Menunggu persetujuan",
    dijadwalkan: "Dijadwalkan",
    selesai: "Selesai tayang",
};

const POST_STATUS: Record<string, string> = {
    scheduled: "Terjadwal",
    waiting_live: "Menunggu LIVE dimulai",
    publishing: "Sedang diunggah",
    prepared: "Disiapkan, tayang tepat jam",
    processing: "Diproses platform",
    published: "Tayang",
    failed: "Gagal",
    cancelled: "Dibatalkan",
};

const PRIVACY_LABEL: Record<string, string> = {
    PUBLIC_TO_EVERYONE: "Semua orang",
    MUTUAL_FOLLOW_FRIENDS: "Teman yang saling follow",
    FOLLOWER_OF_CREATOR: "Pengikut",
    SELF_ONLY: "Hanya saya",
};

const DOT: Record<PlatformKey, string> = {
    tiktok: "bg-slate-900",
    instagram: "bg-pink-500",
    facebook: "bg-blue-600",
    threads: "bg-neutral-500",
};

export default function ScheduleAgent(props: Props) {
    const { canEdit, plans } = props;
    const composing = plans.some((p) => p.status === "menyusun");

    // Selama AI menonton video, halaman memeriksa ulang tiap 20 detik.
    useEffect(() => {
        if (!composing) return;
        const t = window.setInterval(() => router.reload({ only: ["plans"] }), 20000);
        return () => window.clearInterval(t);
    }, [composing]);

    return (
        <>
            <Head title="Jadwal AI" />
            <div className="space-y-5">
                <PageHeader
                    context="Agen AI SOP"
                    title="Jadwal AI"
                    description="Draf caption AI, jam tayang WIB, dan pengumuman LIVE per platform."
                />
                <AgentMenu active="/agen/jadwal" />
                <AccessNotice />

                <Connections {...props} />

                {canEdit ? (
                    <DraftForm {...props} />
                ) : (
                    <p className="rounded-xl border border-border-subtle bg-surface px-3.5 py-2.5 text-[12.5px] text-text-muted">
                        Anda bisa melihat jadwal. Membuat dan menyetujui draf hanya untuk Owner atau Karyawan berizin Buat jadwal konten.
                    </p>
                )}

                <SectionCard
                    title={`Rencana Jadwal AI (${plans.length})`}
                    subtitle="Persetujuan dilakukan per platform sesuai aturan jadwal dan jarak tayang."
                >
                    {plans.length === 0 ? (
                        <p className="py-6 text-center text-[13px] text-text-muted">
                            Belum ada rencana. Pilih konten dan platform di atas lalu tekan Buat draf AI.
                        </p>
                    ) : (
                        <ul className="space-y-4" data-tour="schedule-plans">
                            {plans.map((p) => (
                                <PlanCard key={p.id} plan={p} canEdit={canEdit} platforms={props.platforms} />
                            ))}
                        </ul>
                    )}
                </SectionCard>

                <LiveSection {...props} />
            </div>
        </>
    );
}

function Connections({ connections, platforms, isAdmin, threads, publishHere }: Props) {
    return (
        <div className="rounded-[10px] border border-border-subtle bg-surface px-4 py-3" data-tour="schedule-connections">
            <div className="flex flex-wrap items-center gap-2">
                {platforms.map((p) => {
                    const c = connections[p.key];
                    return (
                        <span
                            key={p.key}
                            title={c.note ?? undefined}
                            className={`inline-flex items-center gap-1.5 rounded-md border px-2.5 py-1 text-[12px] font-medium ${
                                c.ready ? "border-emerald-200 bg-emerald-50 text-success" : "border-border-subtle bg-surface-muted text-text-muted"
                            }`}
                        >
                            <span className={`h-2 w-2 rounded-full ${DOT[p.key]}`} />
                            {p.label}: {c.ready ? `tersambung${c.account ? ` (${c.account})` : ""}` : "belum tersambung"}
                        </span>
                    );
                })}
                {isAdmin &&
                    (threads.connected ? (
                        <button
                            type="button"
                            className={btn.secondary}
                            onClick={() => {
                                if (confirm("Putuskan sambungan Threads?")) router.delete("/agen/jadwal/threads");
                            }}
                        >
                            Putuskan Threads
                        </button>
                    ) : (
                        <a href="/agen/jadwal/threads/connect" className={btn.secondary}>
                            <Link2 className="h-3.5 w-3.5" />
                            Sambungkan Threads
                        </a>
                    ))}
            </div>
            <ul className="mt-2 space-y-0.5 text-[11.5px] text-text-muted">
                {!publishHere && (
                    <li>Server ini tidak menjalankan mesin posting. Jadwal yang disetujui baru diposting dari hosting.</li>
                )}
                {platforms
                    .map((p) => connections[p.key].note)
                    .filter(Boolean)
                    .map((n) => (
                        <li key={n}>{n}</li>
                    ))}
                {isAdmin && !threads.configured && (
                    <li>Untuk Threads, isi Threads App ID dan Threads App Secret di Pengaturan API (/settings), simpan, lalu tekan Sambungkan Threads.</li>
                )}
            </ul>
        </div>
    );
}

function DraftForm({ items, briefs, platforms, today, connections, kinds }: Props) {
    const form = useForm<{
        media_kind: MediaKind;
        item_id: string;
        title: string;
        images: File[];
        platforms: PlatformKey[];
        start_date: string;
        brief_id: string;
        notes: string;
    }>({
        media_kind: "video",
        item_id: items[0]?.id ? String(items[0].id) : "",
        title: "",
        images: [],
        platforms: platforms.map((p) => p.key),
        start_date: today,
        brief_id: "",
        notes: "",
    });
    const item = items.find((i) => String(i.id) === form.data.item_id);
    const kind = kinds.find((k) => k.key === form.data.media_kind) ?? kinds[0];
    const isVideo = form.data.media_kind === "video";
    const needsImages = form.data.media_kind === "foto" || form.data.media_kind === "carousel";
    const maxImages = form.data.media_kind === "foto" ? 1 : 10;
    const imagesOk = !needsImages || (form.data.media_kind === "foto" ? form.data.images.length === 1 : form.data.images.length >= 2);
    const chosen = form.data.platforms.filter((p) => kind.platforms.includes(p));

    const toggle = (key: PlatformKey) =>
        form.setData(
            "platforms",
            form.data.platforms.includes(key) ? form.data.platforms.filter((k) => k !== key) : [...form.data.platforms, key],
        );

    const pickKind = (key: MediaKind) => {
        const allowed = kinds.find((k) => k.key === key)?.platforms ?? [];
        form.setData((d) => ({
            ...d,
            media_kind: key,
            images: key === "foto" ? d.images.slice(0, 1) : d.images,
            platforms: d.platforms.filter((p) => allowed.includes(p)).length > 0 ? d.platforms : allowed,
        }));
    };

    const errors = form.errors as Record<string, string | undefined>;
    const imageError = Object.entries(errors).find(([k]) => k.startsWith("images"))?.[1];

    return (
        <SectionCard title="Buat draf AI" subtitle="Pilih jenis postingan. Caption dan jam tiap platform dibuat terpisah.">
            <form
                className="grid gap-3 md:grid-cols-2"
                data-tour="schedule-form"
                onSubmit={(e) => {
                    e.preventDefault();
                    form.transform((d) => ({
                        ...d,
                        platforms: d.platforms.filter((p) => kind.platforms.includes(p)),
                        item_id: d.media_kind === "video" ? d.item_id : "",
                        images: needsImages ? d.images : [],
                    }));
                    form.post("/agen/jadwal/draft", {
                        preserveScroll: true,
                        forceFormData: needsImages,
                        onSuccess: () => form.setData("images", []),
                    });
                }}
            >
                <div className="md:col-span-2">
                    <span className={label}>Jenis postingan</span>
                    <div className="flex flex-wrap gap-2" data-tour="schedule-kind">
                        {kinds.map((k) => (
                            <button
                                key={k.key}
                                type="button"
                                onClick={() => pickKind(k.key)}
                                className={`rounded-xl border px-3 py-1.5 text-[12.5px] ${
                                    form.data.media_kind === k.key ? "border-navy bg-navy text-white" : "border-border-subtle bg-surface text-text-muted"
                                }`}
                            >
                                {k.label}
                            </button>
                        ))}
                    </div>
                    {form.data.media_kind === "teks" && (
                        <p className="mt-1 text-[11.5px] text-text-muted">Teks saja hanya bisa ke Facebook dan Threads. TikTok dan Instagram wajib gambar atau video.</p>
                    )}
                </div>

                {isVideo ? (
                    <div className="md:col-span-2">
                        <label className={label} htmlFor="item">Konten dari Content Planner</label>
                        <select id="item" className={field} value={form.data.item_id} onChange={(e) => form.setData("item_id", e.target.value)}>
                            {items.length === 0 && <option value="">Belum ada konten di Content Planner</option>}
                            {items.map((i) => (
                                <option key={i.id} value={i.id}>
                                    {i.title} {i.approved ? "" : "(belum APPROVED)"} {i.video ? "" : "(belum ada video)"}
                                </option>
                            ))}
                        </select>
                        {item && <VideoBox item={item} />}
                        <p className="mt-1 text-[11.5px] text-text-muted">Bila AI Gemini aktif, AI menonton videonya dulu sebelum menulis caption. Lonceng berbunyi saat draf siap.</p>
                        {errors.item_id && <p className="mt-1 text-[12px] text-red-700">{errors.item_id}</p>}
                    </div>
                ) : (
                    <div className="md:col-span-2">
                        <label className={label} htmlFor="title">Judul postingan</label>
                        <input id="title" className={field} maxLength={200} value={form.data.title} onChange={(e) => form.setData("title", e.target.value)} placeholder="Misalnya: Promo 12.12 Face Wash" />
                        {errors.title && <p className="mt-1 text-[12px] text-red-700">{errors.title}</p>}
                    </div>
                )}

                {needsImages && (
                    <div className="md:col-span-2" data-tour="schedule-images">
                        <span className={label}>
                            {form.data.media_kind === "foto" ? "Foto (1)" : `Foto carousel (${form.data.images.length}/10, minimal 2)`}
                        </span>
                        <ImagePicker files={form.data.images} max={maxImages} onChange={(files) => form.setData("images", files)} />
                        <p className="mt-1 text-[11.5px] text-text-muted">JPG, PNG, atau WebP, maksimal 8 MB per foto. Disimpan sebagai JPEG agar diterima semua platform. AI melihat fotonya untuk menulis caption.</p>
                        {imageError && <p className="mt-1 text-[12px] text-red-700">{imageError}</p>}
                    </div>
                )}

                <div className="md:col-span-2">
                    <span className={label}>Platform</span>
                    <div className="flex flex-wrap gap-2" data-tour="schedule-platforms">
                        {platforms
                            .filter((p) => kind.platforms.includes(p.key))
                            .map((p) => {
                                const on = form.data.platforms.includes(p.key);
                                return (
                                    <button
                                        key={p.key}
                                        type="button"
                                        onClick={() => toggle(p.key)}
                                        className={`inline-flex items-center gap-1.5 rounded-xl border px-3 py-1.5 text-[12.5px] ${
                                            on ? "border-navy bg-navy text-white" : "border-border-subtle bg-surface text-text-muted"
                                        }`}
                                    >
                                        <span className={`h-2 w-2 rounded-full ring-1 ring-white/70 ${DOT[p.key]}`} />
                                        {connections[p.key].ready ? p.label : `${p.label}, belum tersambung`}
                                    </button>
                                );
                            })}
                    </div>
                    {form.errors.platforms && <p className="mt-1 text-[12px] text-red-700">{form.errors.platforms}</p>}
                </div>

                <div>
                    <label className={label} htmlFor="start">Mulai tanggal</label>
                    <input id="start" type="date" min={today} className={field} value={form.data.start_date} onChange={(e) => form.setData("start_date", e.target.value)} />
                </div>
                <div>
                    <label className={label} htmlFor="brief">Brief Asisten Konten (opsional)</label>
                    <select id="brief" className={field} value={form.data.brief_id} onChange={(e) => form.setData("brief_id", e.target.value)}>
                        <option value="">Tidak dihubungkan</option>
                        {briefs.map((b) => (
                            <option key={b.id} value={b.id}>
                                {b.title} ({b.status})
                            </option>
                        ))}
                    </select>
                    <p className="mt-1 text-[11.5px] text-text-muted">Brief otomatis menjadi terjadwal lalu tayang saat platform mengonfirmasi.</p>
                </div>
                <div className="md:col-span-2">
                    <label className={label} htmlFor="notes">Catatan untuk AI (opsional)</label>
                    <textarea id="notes" rows={2} maxLength={500} className={textareaField} value={form.data.notes} onChange={(e) => form.setData("notes", e.target.value)} placeholder="Misalnya: fokus promo 12.12, sebut gratis ongkir" />
                </div>
                <div className="md:col-span-2">
                    <button
                        type="submit"
                        className={btn.primary}
                        disabled={form.processing || chosen.length === 0 || !imagesOk || (isVideo ? !form.data.item_id : form.data.title.trim() === "")}
                    >
                        <Sparkles className="h-4 w-4" />
                        {form.processing ? "AI sedang menyusun..." : "Buat draf AI"}
                    </button>
                </div>
            </form>
        </SectionCard>
    );
}

/** Pilih foto untuk postingan foto atau carousel, dengan pratinjau dan urutan sesuai pilihan. */
function ImagePicker({ files, max, onChange }: { files: File[]; max: number; onChange: (files: File[]) => void }) {
    const ref = useRef<HTMLInputElement>(null);
    const [urls, setUrls] = useState<string[]>([]);

    useEffect(() => {
        const next = files.map((f) => URL.createObjectURL(f));
        setUrls(next);
        return () => next.forEach((u) => URL.revokeObjectURL(u));
    }, [files]);

    return (
        <div className="flex flex-wrap items-center gap-2">
            {urls.map((u, i) => (
                <div key={u} className="relative h-20 w-20 overflow-hidden rounded-lg border border-border-subtle">
                    <img src={u} alt={`Foto ${i + 1}`} className="h-full w-full object-cover" />
                    <span className="absolute left-1 top-1 rounded bg-black/60 px-1 text-[10px] text-white">{i + 1}</span>
                    <button
                        type="button"
                        aria-label={`Hapus foto ${i + 1}`}
                        className="absolute right-1 top-1 rounded-full bg-white/90 p-0.5"
                        onClick={() => onChange(files.filter((_, j) => j !== i))}
                    >
                        <X className="h-3 w-3" />
                    </button>
                </div>
            ))}
            {files.length < max && (
                <button type="button" className={btn.secondary} onClick={() => ref.current?.click()}>
                    <ImagePlus className="h-3.5 w-3.5" />
                    Tambah foto
                </button>
            )}
            <input
                ref={ref}
                type="file"
                accept="image/jpeg,image/png,image/webp"
                multiple={max > 1}
                className="hidden"
                onChange={(e) => {
                    const picked = Array.from(e.target.files ?? []);
                    onChange([...files, ...picked].slice(0, max));
                    e.target.value = "";
                }}
            />
        </div>
    );
}

/** Unggah video ke konten lewat jalur unggah Content Planner yang sama. */
function VideoBox({ item }: { item: Item }) {
    const { auth } = usePage<SharedProps>().props;
    const canUploadVideo =
        auth.user?.role === "owner" ||
        (auth.user?.role === "karyawan" &&
            Boolean(auth.user.permissions?.includes("content_planner.manage")));
    const ref = useRef<HTMLInputElement>(null);
    const [progress, setProgress] = useState<number | null>(null);
    const [error, setError] = useState("");

    const upload = async (file: File) => {
        setError("");
        const ext = file.name.split(".").pop()?.toLowerCase() ?? "";
        if (!["mp4", "mov", "webm"].includes(ext)) {
            setError("Format video harus MP4, MOV, atau WebM.");
            return;
        }
        if (file.size > 200 * 1024 * 1024) {
            setError("Ukuran video maksimal 200 MB.");
            return;
        }
        const meta = await readVideoMeta(file);
        const chunk = 1024 * 1024;
        const total = Math.max(1, Math.ceil(file.size / chunk));
        const uploadId = `j${Date.now()}_${Math.random().toString(36).slice(2, 10)}`;
        setProgress(0);
        try {
            for (let i = 0; i < total; i++) {
                const fd = new FormData();
                fd.append("upload_id", uploadId);
                fd.append("chunk_index", String(i));
                fd.append("total_chunks", String(total));
                fd.append("file_name", file.name);
                fd.append("file_mime", file.type || "video/mp4");
                if (meta.duration !== null) fd.append("duration", meta.duration.toFixed(2));
                if (meta.width) fd.append("width", String(meta.width));
                if (meta.height) fd.append("height", String(meta.height));
                fd.append("chunk", file.slice(i * chunk, Math.min(file.size, (i + 1) * chunk)), `${file.name}.part`);
                const res = await fetch(`/tasks/content-planner/items/${item.id}/social/video/chunk`, {
                    method: "POST",
                    credentials: "same-origin",
                    headers: { Accept: "application/json", "X-Requested-With": "XMLHttpRequest", "X-XSRF-TOKEN": readXsrf() },
                    body: fd,
                });
                if (!res.ok) {
                    const data = await res.json().catch(() => ({}));
                    throw new Error((data as { message?: string }).message ?? "Unggah video gagal.");
                }
                setProgress(Math.round(((i + 1) / total) * 100));
            }
            router.reload({ only: ["items", "plans"] });
        } catch (e) {
            setError((e as Error).message);
        } finally {
            setProgress(null);
            if (ref.current) ref.current.value = "";
        }
    };

    return (
        <div className="mt-2 flex flex-wrap items-center gap-2 text-[12.5px]" data-tour="schedule-video">
            <span className="text-text-muted">Video: {item.video ?? "belum ada"}</span>
            {canUploadVideo && (
                <>
                    <input ref={ref} type="file" accept="video/mp4,video/quicktime,video/webm" className="hidden" onChange={(e) => e.target.files?.[0] && upload(e.target.files[0])} />
                    <button type="button" className={btn.secondary} disabled={progress !== null} onClick={() => ref.current?.click()}>
                        <Upload className="h-3.5 w-3.5" />
                        {progress !== null ? `Mengunggah ${progress}%` : item.video ? "Ganti video" : "Unggah video"}
                    </button>
                </>
            )}
            {!item.approved && <span className="text-amber-700">Konten harus APPROVED di Content Planner sebelum dijadwalkan.</span>}
            {error && <span className="text-red-700">{error}</span>}
        </div>
    );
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

const ENGINE_LABEL: Record<string, string> = {
    gemini: "caption dari AI",
    "gemini-video": "AI sudah menonton video",
    "gemini-foto": "AI sudah melihat foto",
    template: "caption templat",
};

function PlanCard({ plan, canEdit, platforms }: { plan: Plan; canEdit: boolean; platforms: Props["platforms"] }) {
    const max = Object.fromEntries(platforms.map((p) => [p.key, p.caption_max])) as Record<PlatformKey, number>;
    const [updatingStats, setUpdatingStats] = useState(false);
    const hasPublished = plan.slots.some((s) => s.post?.status === "published");
    const composing = plan.status === "menyusun";

    return (
        <li className="rounded-xl border border-border-subtle bg-surface p-3.5">
            <div className="flex flex-wrap items-start justify-between gap-2">
                <div>
                    <p className="text-[14px] font-semibold">
                        {plan.title ?? plan.item?.title}
                        <span className="ml-2 rounded-md bg-surface-muted px-1.5 py-0.5 text-[11px] font-medium text-text-muted">{plan.kind_label}</span>
                    </p>
                    <p className="text-[12px] text-text-muted">
                        {PLAN_STATUS[plan.status]} · dibuat {wib(plan.created_at)}
                        {plan.creator ? ` oleh ${plan.creator}` : ""}
                        {composing ? "" : ` · ${ENGINE_LABEL[plan.ai_engine ?? "template"] ?? "caption dari AI"}`}
                        {plan.brief ? ` · brief: ${plan.brief.title} (${plan.brief.status})` : ""}
                    </p>
                    {composing && (
                        <p className="mt-1 inline-flex items-center gap-1.5 text-[12px] text-navy">
                            <Loader2 className="h-3.5 w-3.5 animate-spin" />
                            {plan.status_message ?? "AI sedang menonton video."}
                        </p>
                    )}
                    {!composing && plan.status_message && <p className="text-[12px] text-amber-700">{plan.status_message}</p>}
                    {plan.media_kind === "video" && !plan.has_video && <p className="text-[12px] text-amber-700">Video belum diunggah untuk konten ini.</p>}
                    {plan.item && !plan.item.approved && plan.media_kind === "video" && <p className="text-[12px] text-amber-700">Konten belum APPROVED di Content Planner.</p>}
                </div>
                {hasPublished && (
                    <button
                        type="button"
                        disabled={updatingStats}
                        className={btn.secondary}
                        onClick={() =>
                            router.post(`/agen/jadwal/plans/${plan.id}/stats`, {}, {
                                preserveScroll: true,
                                onStart: () => setUpdatingStats(true),
                                onFinish: () => setUpdatingStats(false),
                            })
                        }
                    >
                        <BarChart3 className="h-3.5 w-3.5" />
                        {updatingStats ? "Memperbarui..." : "Perbarui views"}
                    </button>
                )}
            </div>
            {plan.images.length > 0 && (
                <div className="mt-2 flex flex-wrap gap-1.5">
                    {plan.images.map((u, i) => (
                        <img key={u} src={u} alt={`Foto ${i + 1}`} className="h-16 w-16 rounded-md border border-border-subtle object-cover" loading="lazy" />
                    ))}
                </div>
            )}
            {plan.video_summary && <p className="mt-2 text-[12.5px] text-text-muted">Isi video menurut AI: {plan.video_summary}</p>}
            {plan.notes && <p className="mt-2 whitespace-pre-line text-[12.5px] text-text-muted">{plan.notes}</p>}
            <div className="mt-3 grid gap-3 lg:grid-cols-2">
                {plan.slots.map((s) => (
                    <SlotCard key={s.id} slot={s} itemId={plan.item?.id ?? null} canEdit={canEdit && !composing} max={max[s.platform] ?? 2200} kind={plan.media_kind} />
                ))}
            </div>
        </li>
    );
}

function SlotCard({ slot, itemId, canEdit, max, kind }: { slot: Slot; itemId: number | null; canEdit: boolean; max: number; kind: MediaKind }) {
    const editable = canEdit && slot.status === "draf";
    const form = useForm({ caption: slot.caption ?? "", date: slot.date ?? "", time: slot.time ?? "" });
    const [tiktok, setTiktok] = useState({
        privacy_level: "",
        allow_comment: true,
        allow_duet: false,
        allow_stitch: false,
        brand_organic: false,
        brand_content: false,
        consent: false,
    });
    const [privacyOptions, setPrivacyOptions] = useState<string[] | null>(null);
    const [loadingCreator, setLoadingCreator] = useState(false);
    const [slotBusy, setSlotBusy] = useState<string | null>(null);
    const [tiktokError, setTiktokError] = useState("");
    const dirty = form.isDirty;

    const loadCreator = async () => {
        if (loadingCreator) return;
        setLoadingCreator(true);
        setTiktokError("");
        try {
            const res = await fetch(kind === "video" && itemId ? `/tasks/content-planner/items/${itemId}/social/tiktok-creator` : "/agen/jadwal/tiktok-creator", {
                credentials: "same-origin",
                headers: { Accept: "application/json", "X-Requested-With": "XMLHttpRequest" },
            });
            const data = (await res.json().catch(() => ({}))) as { message?: string; creator?: { privacy_level_options?: string[] } };
            if (!res.ok || !data.creator) {
                setTiktokError(data.message ?? "Info akun TikTok tidak bisa dibaca.");
                return;
            }
            setPrivacyOptions(
                Array.isArray(data.creator.privacy_level_options)
                    ? data.creator.privacy_level_options
                    : [],
            );
        } catch {
            setTiktokError("Tidak dapat terhubung ke server saat memuat info akun TikTok.");
        } finally {
            setLoadingCreator(false);
        }
    };

    const approve = () => {
        if (slotBusy || form.processing) return;
        const run = () =>
            router.post(`/agen/jadwal/slots/${slot.id}/approve`, slot.platform === "tiktok" ? { tiktok } : {}, {
                preserveScroll: true,
                onStart: () => setSlotBusy("approve"),
                onFinish: () => setSlotBusy(null),
            });
        if (dirty) {
            form.put(`/agen/jadwal/slots/${slot.id}`, { preserveScroll: true, onSuccess: run });
        } else {
            run();
        }
    };

    return (
        <div className="rounded-lg border border-border-subtle p-3" data-tour="schedule-slot">
            <div className="flex items-center justify-between gap-2">
                <p className="inline-flex items-center gap-1.5 text-[13px] font-semibold">
                    <span className={`h-2 w-2 rounded-full ${DOT[slot.platform]}`} />
                    {slot.label}
                </p>
                <span className="text-[11.5px] text-text-muted">
                    {slot.status === "draf" ? "Draf" : slot.status === "ditolak" ? "Ditolak" : POST_STATUS[slot.post?.status ?? ""] ?? "Dijadwalkan"}
                </span>
            </div>

            {editable ? (
                <div className="mt-2 space-y-2">
                    <div className="grid grid-cols-1 gap-2 sm:grid-cols-2">
                        <div>
                            <label className={label}>Tanggal</label>
                            <input type="date" className={field} value={form.data.date} onChange={(e) => form.setData("date", e.target.value)} />
                        </div>
                        <div>
                            <label className={label}>Jam WIB</label>
                            <input type="time" className={field} value={form.data.time} onChange={(e) => form.setData("time", e.target.value)} />
                        </div>
                    </div>
                    <div>
                        <label className={label}>
                            Caption ({form.data.caption.length}/{max})
                        </label>
                        <textarea rows={5} maxLength={max} className={textareaField} value={form.data.caption} onChange={(e) => form.setData("caption", e.target.value)} />
                    </div>
                    {slot.platform === "tiktok" && (
                        <div className="space-y-1.5 rounded-lg bg-slate-50 p-2.5 text-[12px]">
                            {privacyOptions === null ? (
                                <button type="button" className={btn.secondary} onClick={loadCreator}>
                                    Muat pilihan privasi TikTok
                                </button>
                            ) : (
                                <select className={field} value={tiktok.privacy_level} onChange={(e) => setTiktok({ ...tiktok, privacy_level: e.target.value })}>
                                    <option value="">Pilih siapa yang boleh menonton</option>
                                    {privacyOptions.map((o) => (
                                        <option key={o} value={o}>
                                            {PRIVACY_LABEL[o] ?? o}
                                        </option>
                                    ))}
                                </select>
                            )}
                            {(kind === "video" ? (["allow_comment", "allow_duet", "allow_stitch"] as const) : (["allow_comment"] as const)).map((k) => (
                                <label key={k} className="mr-3 inline-flex items-center gap-1">
                                    <input type="checkbox" checked={tiktok[k]} onChange={(e) => setTiktok({ ...tiktok, [k]: e.target.checked })} />
                                    {k === "allow_comment" ? "Komentar" : k === "allow_duet" ? "Duet" : "Stitch"}
                                </label>
                            ))}
                            <label className="flex items-start gap-1.5">
                                <input type="checkbox" checked={tiktok.consent} onChange={(e) => setTiktok({ ...tiktok, consent: e.target.checked })} />
                                Saya setuju dengan Music Usage Confirmation TikTok.
                            </label>
                            {tiktokError && <p className="text-red-700">{tiktokError}</p>}
                        </div>
                    )}
                    {Object.values(form.errors).length > 0 && (
                        <p role="alert" className="rounded-lg border border-danger/30 bg-rose-50 px-3 py-1.5 text-[12px] text-danger">
                            {Object.values(form.errors)[0]}
                        </p>
                    )}
                    <div className="flex flex-wrap gap-2">
                        <button type="button" className={btn.primary} disabled={form.processing || slotBusy !== null} onClick={approve}>
                            <Check className="h-3.5 w-3.5" />
                            {slotBusy === "approve" ? "Memproses..." : "Setujui dan jadwalkan"}
                        </button>
                        {dirty && (
                            <button type="button" className={btn.secondary} disabled={form.processing || slotBusy !== null} onClick={() => form.put(`/agen/jadwal/slots/${slot.id}`, { preserveScroll: true })}>
                                Simpan draf
                            </button>
                        )}
                        <button
                            type="button"
                            className={btn.secondary}
                            disabled={form.processing || slotBusy !== null}
                            onClick={() =>
                                router.post(`/agen/jadwal/slots/${slot.id}/reject`, {}, {
                                    preserveScroll: true,
                                    onStart: () => setSlotBusy("reject"),
                                    onFinish: () => setSlotBusy(null),
                                })
                            }
                        >
                            <X className="h-3.5 w-3.5" />
                            {slotBusy === "reject" ? "Menolak..." : "Tolak"}
                        </button>
                    </div>
                </div>
            ) : (
                <div className="mt-2 space-y-1.5 text-[12.5px]">
                    <p className="font-medium">{slot.when ? `${slot.when} WIB` : "Jam belum diisi"}</p>
                    <p className="whitespace-pre-line text-text-muted">{slot.caption}</p>
                    {slot.post?.url && (
                        <a href={slot.post.url} target="_blank" rel="noreferrer" className="inline-flex items-center gap-1 text-navy underline">
                            Buka postingan <ExternalLink className="h-3 w-3" />
                        </a>
                    )}
                    {slot.post?.error && <p className="text-red-700">{slot.post.error}</p>}
                    {canEdit && slot.post?.broadcast_id && <BroadcastActions id={slot.post.broadcast_id} status={slot.post.status} />}
                    {slot.post?.status === "published" && (
                        <p className="text-text-muted">
                            Views {slot.views ?? "belum tersedia"} · Suka {slot.likes ?? "belum tersedia"} · Komentar {slot.comments ?? "belum tersedia"}
                            {slot.stats_checked_at ? ` · dicek ${wib(slot.stats_checked_at)}` : ""}
                        </p>
                    )}
                    {slot.stats_error && <p className="text-amber-700">{slot.stats_error}</p>}
                </div>
            )}
            {slot.reason && <p className="mt-2 text-[11.5px] leading-relaxed text-text-muted">Alasan jam: {slot.reason}</p>}
        </div>
    );
}

/** Coba lagi postingan yang gagal, atau batalkan yang belum dikirim. */
function BroadcastActions({ id, status }: { id: number; status: string }) {
    const [busy, setBusy] = useState<string | null>(null);
    if (!["failed", "scheduled", "waiting_live"].includes(status)) return null;
    return (
        <span className="inline-flex flex-wrap gap-2">
            {status === "failed" && (
                <button
                    type="button"
                    className={btn.secondary}
                    disabled={busy !== null}
                    onClick={() =>
                        router.post(`/agen/jadwal/broadcasts/${id}/retry`, {}, {
                            preserveScroll: true,
                            onStart: () => setBusy("retry"),
                            onFinish: () => setBusy(null),
                        })
                    }
                >
                    <RotateCcw className="h-3.5 w-3.5" />
                    {busy === "retry" ? "Mengirim..." : "Coba lagi"}
                </button>
            )}
            <button
                type="button"
                className={btn.danger}
                disabled={busy !== null}
                onClick={() => {
                    if (window.confirm("Batalkan postingan ini?")) {
                        router.post(`/agen/jadwal/broadcasts/${id}/cancel`, {}, {
                            preserveScroll: true,
                            onStart: () => setBusy("cancel"),
                            onFinish: () => setBusy(null),
                        });
                    }
                }}
            >
                <X className="h-3.5 w-3.5" />
                {busy === "cancel" ? "Membatalkan..." : "Batalkan"}
            </button>
        </span>
    );
}

const LIVE_STATUS: Record<LiveNotice["status"], string> = {
    draf: "Menunggu persetujuan",
    disetujui: "Disetujui, dikirim otomatis",
    dibatalkan: "Dibatalkan",
};

const WA_STATUS: Record<string, string> = {
    scheduled: "terjadwal",
    sent: "terkirim",
    failed: "gagal",
    cancelled: "dibatalkan",
};

/** Pengumuman LIVE ke pengikut: 3 jam sebelum, 30 menit sebelum, dan saat LIVE dimulai. */
function LiveSection({ lives, canEdit, liveStages, liveChannels }: Props) {
    return (
        <section id="live" className="scroll-mt-20" data-tour="schedule-live">
            <SectionCard
                title={`Pengumuman LIVE (${lives.length})`}
                subtitle="Draf pengumuman LIVE otomatis (3 jam, 30 menit, dan saat mulai) setelah disetujui tim."
            >
                {lives.length === 0 ? (
                    <p className="py-6 text-center text-[13px] text-text-muted">Belum ada jadwal LIVE dalam 14 hari ke depan. Buat jadwal di menu LIVE.</p>
                ) : (
                    <ul className="space-y-4">
                        {lives.map((l) => (
                            <LiveCard key={l.schedule_id} live={l} canEdit={canEdit} stages={liveStages} channels={liveChannels} />
                        ))}
                    </ul>
                )}
            </SectionCard>
        </section>
    );
}

function LiveCard({ live, canEdit, stages, channels }: { live: LiveRow; canEdit: boolean; stages: Props["liveStages"]; channels: Props["liveChannels"] }) {
    const notice = live.notice;
    const posterRef = useRef<HTMLInputElement>(null);
    const [drafts, setDrafts] = useState<Record<string, Record<string, string>>>(notice?.drafts ?? {});
    const [picked, setPicked] = useState<string[]>(notice?.channels ?? []);
    const [busy, setBusy] = useState(false);
    const editable = canEdit && notice?.status === "draf";

    useEffect(() => {
        setDrafts(notice?.drafts ?? {});
        setPicked(notice?.channels ?? []);
        // Hanya disegarkan saat pengumuman lain atau statusnya berubah, agar ketikan tidak hilang.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [notice?.id, notice?.status]);

    const send = (url: string, extra: Record<string, unknown> = {}) => {
        setBusy(true);
        router.post(url, extra as never, { preserveScroll: true, onFinish: () => setBusy(false) });
    };
    const payload = { channels: picked, drafts };

    return (
        <li className="rounded-xl border border-border-subtle bg-surface p-3.5">
            <div className="flex flex-wrap items-start justify-between gap-2">
                <div>
                    <p className="inline-flex items-center gap-1.5 text-[14px] font-semibold">
                        <Radio className="h-4 w-4 text-red-600" />
                        LIVE {live.host}
                        {live.title ? ` · ${live.title}` : ""}
                    </p>
                    <p className="text-[12px] text-text-muted">
                        {live.when} · {live.status === "started" ? "sedang LIVE" : "terjadwal"}
                        {notice ? ` · ${LIVE_STATUS[notice.status]}` : " · belum ada draf pengumuman"}
                        {notice?.approved_by ? ` oleh ${notice.approved_by}` : ""}
                        {notice ? (notice.ai_engine === "gemini" ? " · teks dari AI" : " · teks templat") : ""}
                    </p>
                </div>
                {canEdit && !notice && (
                    <button type="button" className={btn.secondary} disabled={busy} onClick={() => send(`/agen/jadwal/live/${live.schedule_id}/draft`)}>
                        <Sparkles className="h-3.5 w-3.5" />
                        Buat draf pengumuman
                    </button>
                )}
                {canEdit && notice?.status === "disetujui" && !notice.started_at && (
                    <button
                        type="button"
                        className={btn.primary}
                        disabled={busy}
                        onClick={() => {
                            if (confirm("Kirim pengumuman LIVE dimulai sekarang ke semua kanal yang dipilih?")) send(`/agen/jadwal/live-notices/${notice.id}/announce`);
                        }}
                    >
                        <Megaphone className="h-3.5 w-3.5" />
                        Umumkan LIVE mulai sekarang
                    </button>
                )}
            </div>

            {notice && notice.status !== "dibatalkan" && (
                <div className="mt-3 space-y-3">
                    <div className="flex flex-wrap items-center gap-3">
                        {notice.poster_url ? (
                            <img src={notice.poster_url} alt="Poster LIVE" className="h-20 w-20 rounded-lg border border-border-subtle object-cover" />
                        ) : (
                            <span className="text-[12px] text-amber-700">Belum ada poster. Instagram hanya menerima gambar, jadi Instagram butuh poster.</span>
                        )}
                        {editable && (
                            <>
                                <input
                                    ref={posterRef}
                                    type="file"
                                    accept="image/jpeg,image/png,image/webp"
                                    className="hidden"
                                    onChange={(e) => {
                                        const file = e.target.files?.[0];
                                        if (!file) return;
                                        setBusy(true);
                                        router.post(`/agen/jadwal/live-notices/${notice.id}/poster`, { poster: file }, {
                                            preserveScroll: true,
                                            forceFormData: true,
                                            onFinish: () => setBusy(false),
                                        });
                                        e.target.value = "";
                                    }}
                                />
                                <button type="button" className={btn.secondary} disabled={busy} onClick={() => posterRef.current?.click()}>
                                    <ImagePlus className="h-3.5 w-3.5" />
                                    {notice.poster_url ? "Ganti poster" : "Unggah poster"}
                                </button>
                            </>
                        )}
                    </div>

                    <div>
                        <span className={label}>Kanal</span>
                        <div className="flex flex-wrap gap-2">
                            {channels.map((c) => {
                                const on = picked.includes(c.key);
                                return (
                                    <button
                                        key={c.key}
                                        type="button"
                                        disabled={!editable}
                                        onClick={() => setPicked(on ? picked.filter((k) => k !== c.key) : [...picked, c.key])}
                                        className={`rounded-xl border px-3 py-1.5 text-[12.5px] ${
                                            on ? "border-navy bg-navy text-white" : "border-border-subtle bg-surface text-text-muted"
                                        } disabled:cursor-default`}
                                    >
                                        {c.label}
                                    </button>
                                );
                            })}
                        </div>
                        <p className="mt-1 text-[11.5px] text-text-muted">Grup WA menerima pengumuman 30 menit sebelum dan saat LIVE dimulai. Instagram 3 jam sebelum sebagai foto, lalu sebagai Story.</p>
                    </div>

                    {editable && (
                        <div className="grid gap-3 lg:grid-cols-3">
                            {stages.map((st) => (
                                <div key={st.key} className="space-y-2 rounded-lg border border-border-subtle p-2.5">
                                    <p className="text-[12.5px] font-semibold">{st.label}</p>
                                    {channels
                                        .filter((c) => picked.includes(c.key) && (drafts[st.key]?.[c.key] ?? "") !== "")
                                        .map((c) => (
                                            <div key={c.key}>
                                                <label className={label}>
                                                    {c.key === "instagram" && st.key !== "live_teaser" ? "Instagram Story, hanya catatan tim karena Story menampilkan poster tanpa teks" : c.label}
                                                </label>
                                                <textarea
                                                    rows={3}
                                                    maxLength={c.key === "wa" || c.key === "facebook" ? 1000 : 480}
                                                    className={textareaField}
                                                    value={drafts[st.key]?.[c.key] ?? ""}
                                                    onChange={(e) => setDrafts({ ...drafts, [st.key]: { ...drafts[st.key], [c.key]: e.target.value } })}
                                                />
                                            </div>
                                        ))}
                                </div>
                            ))}
                        </div>
                    )}

                    {editable && (
                        <div className="flex flex-wrap gap-2">
                            <button type="button" className={btn.primary} disabled={busy || picked.length === 0} onClick={() => send(`/agen/jadwal/live-notices/${notice.id}/approve`, payload)}>
                                <Check className="h-3.5 w-3.5" />
                                Setujui pengumuman
                            </button>
                            <button
                                type="button"
                                className={btn.secondary}
                                disabled={busy}
                                onClick={() => {
                                    setBusy(true);
                                    router.put(`/agen/jadwal/live-notices/${notice.id}`, payload as never, { preserveScroll: true, onFinish: () => setBusy(false) });
                                }}
                            >
                                Simpan draf
                            </button>
                        </div>
                    )}

                    {notice.status === "disetujui" && (
                        <ul className="space-y-1.5 text-[12.5px]">
                            {notice.broadcasts.map((b) => (
                                <li key={b.id} className="flex flex-wrap items-center gap-2">
                                    <span className="font-medium">{b.kind}</span>
                                    <span className="text-text-muted">
                                        {b.platform} · {b.status_label}
                                        {b.when ? ` · ${b.when} WIB` : ""}
                                    </span>
                                    {b.url && (
                                        <a href={b.url} target="_blank" rel="noreferrer" className="inline-flex items-center gap-1 text-navy underline">
                                            Buka <ExternalLink className="h-3 w-3" />
                                        </a>
                                    )}
                                    {b.error && <span className="text-red-700">{b.error}</span>}
                                    {canEdit && <BroadcastActions id={b.id} status={b.status} />}
                                </li>
                            ))}
                            {notice.wa.map((w, i) => (
                                <li key={`wa${i}`} className="text-text-muted">
                                    <span className="font-medium text-text-primary">Grup WA</span> · {WA_STATUS[w.status] ?? w.status}
                                    {w.when ? ` · ${w.when} WIB` : ""}
                                </li>
                            ))}
                        </ul>
                    )}

                    {canEdit && (
                        <button
                            type="button"
                            className={btn.danger}
                            disabled={busy}
                            onClick={() => {
                                if (confirm("Batalkan semua pengumuman LIVE ini yang belum terkirim?")) send(`/agen/jadwal/live-notices/${notice.id}/cancel`);
                            }}
                        >
                            <X className="h-3.5 w-3.5" />
                            Batalkan pengumuman
                        </button>
                    )}
                </div>
            )}
        </li>
    );
}
