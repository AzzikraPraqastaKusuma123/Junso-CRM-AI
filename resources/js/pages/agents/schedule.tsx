import { Head, router, useForm } from "@inertiajs/react";
import {
    BarChart3,
    Check,
    ExternalLink,
    Link2,
    Sparkles,
    Upload,
    X,
} from "lucide-react";
import { useRef, useState } from "react";
import {
    AccessNotice,
    AgentMenu,
    field,
    label,
    readXsrf,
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
    post: { status: string; url: string | null; error: string | null } | null;
    views: number | null;
    likes: number | null;
    comments: number | null;
    stats_checked_at: string | null;
    stats_error: string | null;
};

type Plan = {
    id: number;
    status: "draf" | "dijadwalkan" | "selesai";
    item: { id: number; title: string; approved: boolean };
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
};

const PLAN_STATUS: Record<Plan["status"], string> = {
    draf: "Menunggu persetujuan",
    dijadwalkan: "Dijadwalkan",
    selesai: "Selesai tayang",
};

const POST_STATUS: Record<string, string> = {
    scheduled: "Terjadwal",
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

    return (
        <>
            <Head title="Jadwal AI" />
            <div className="space-y-5">
                <PageHeader
                    context="Agen AI SOP"
                    title="Jadwal AI"
                    description="Unggah video sekali. AI membuat caption khusus tiap platform dan memilih tanggal serta jam tayang WIB dari data views Junso. Tim memeriksa dan menyetujui per platform, lalu mesin posting Content Planner yang memposting."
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
                    subtitle="Setiap platform disetujui sendiri. Aturan jadwal sama dengan Content Planner: konten APPROVED, video ada, batas harian dan jarak antar jadwal."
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
            </div>
        </>
    );
}

function Connections({ connections, platforms, isAdmin, threads, publishHere }: Props) {
    return (
        <div className="rounded-xl border border-border-subtle bg-surface px-3.5 py-3" data-tour="schedule-connections">
            <div className="flex flex-wrap items-center gap-2">
                {platforms.map((p) => {
                    const c = connections[p.key];
                    return (
                        <span
                            key={p.key}
                            title={c.note ?? undefined}
                            className={`inline-flex items-center gap-1.5 rounded-full border px-2.5 py-1 text-[12px] ${
                                c.ready ? "border-emerald-200 bg-emerald-50 text-emerald-800" : "border-border-subtle text-text-muted"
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
                    <li>Untuk Threads, isi THREADS_APP_ID dan THREADS_APP_SECRET di file .env server, lalu tekan Sambungkan Threads.</li>
                )}
            </ul>
        </div>
    );
}

function DraftForm({ items, briefs, platforms, today, connections }: Props) {
    const form = useForm({
        item_id: items[0]?.id ? String(items[0].id) : "",
        platforms: platforms.map((p) => p.key) as PlatformKey[],
        start_date: today,
        brief_id: "",
        notes: "",
    });
    const item = items.find((i) => String(i.id) === form.data.item_id);

    const toggle = (key: PlatformKey) =>
        form.setData(
            "platforms",
            form.data.platforms.includes(key) ? form.data.platforms.filter((k) => k !== key) : [...form.data.platforms, key],
        );

    return (
        <SectionCard title="Buat draf AI" subtitle="Satu video untuk semua platform. Caption dan jam tiap platform dibuat terpisah.">
            <form
                className="grid gap-3 md:grid-cols-2"
                data-tour="schedule-form"
                onSubmit={(e) => {
                    e.preventDefault();
                    form.post("/agen/jadwal/draft", { preserveScroll: true });
                }}
            >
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
                </div>

                <div className="md:col-span-2">
                    <span className={label}>Platform</span>
                    <div className="flex flex-wrap gap-2" data-tour="schedule-platforms">
                        {platforms.map((p) => {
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
                    <textarea id="notes" rows={2} maxLength={500} className={field} value={form.data.notes} onChange={(e) => form.setData("notes", e.target.value)} placeholder="Misalnya: fokus promo 12.12, sebut gratis ongkir" />
                </div>
                <div className="md:col-span-2">
                    <button type="submit" className={btn.primary} disabled={form.processing || !form.data.item_id || form.data.platforms.length === 0}>
                        <Sparkles className="h-4 w-4" />
                        {form.processing ? "AI sedang menyusun..." : "Buat draf AI"}
                    </button>
                </div>
            </form>
        </SectionCard>
    );
}

/** Unggah video ke konten lewat jalur unggah Content Planner yang sama. */
function VideoBox({ item }: { item: Item }) {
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
            <input ref={ref} type="file" accept="video/mp4,video/quicktime,video/webm" className="hidden" onChange={(e) => e.target.files?.[0] && upload(e.target.files[0])} />
            <button type="button" className={btn.secondary} disabled={progress !== null} onClick={() => ref.current?.click()}>
                <Upload className="h-3.5 w-3.5" />
                {progress !== null ? `Mengunggah ${progress}%` : item.video ? "Ganti video" : "Unggah video"}
            </button>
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

function PlanCard({ plan, canEdit, platforms }: { plan: Plan; canEdit: boolean; platforms: Props["platforms"] }) {
    const max = Object.fromEntries(platforms.map((p) => [p.key, p.caption_max])) as Record<PlatformKey, number>;
    const hasPublished = plan.slots.some((s) => s.post?.status === "published");

    return (
        <li className="rounded-xl border border-border-subtle bg-surface p-3.5">
            <div className="flex flex-wrap items-start justify-between gap-2">
                <div>
                    <p className="text-[14px] font-semibold">{plan.item.title}</p>
                    <p className="text-[12px] text-text-muted">
                        {PLAN_STATUS[plan.status]} · dibuat {wib(plan.created_at)}
                        {plan.creator ? ` oleh ${plan.creator}` : ""} · {plan.ai_engine === "gemini" ? "caption dari AI" : "caption templat"}
                        {plan.brief ? ` · brief: ${plan.brief.title} (${plan.brief.status})` : ""}
                    </p>
                    {!plan.has_video && <p className="text-[12px] text-amber-700">Video belum diunggah untuk konten ini.</p>}
                    {!plan.item.approved && <p className="text-[12px] text-amber-700">Konten belum APPROVED di Content Planner.</p>}
                </div>
                {hasPublished && (
                    <button type="button" className={btn.secondary} onClick={() => router.post(`/agen/jadwal/plans/${plan.id}/stats`, {}, { preserveScroll: true })}>
                        <BarChart3 className="h-3.5 w-3.5" />
                        Perbarui views
                    </button>
                )}
            </div>
            {plan.notes && <p className="mt-2 whitespace-pre-line text-[12.5px] text-text-muted">{plan.notes}</p>}
            <div className="mt-3 grid gap-3 lg:grid-cols-2">
                {plan.slots.map((s) => (
                    <SlotCard key={s.id} slot={s} itemId={plan.item.id} canEdit={canEdit} max={max[s.platform] ?? 2200} />
                ))}
            </div>
        </li>
    );
}

function SlotCard({ slot, itemId, canEdit, max }: { slot: Slot; itemId: number; canEdit: boolean; max: number }) {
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
    const [tiktokError, setTiktokError] = useState("");
    const dirty = form.isDirty;

    const loadCreator = async () => {
        setTiktokError("");
        const res = await fetch(`/tasks/content-planner/items/${itemId}/social/tiktok-creator`, {
            credentials: "same-origin",
            headers: { Accept: "application/json", "X-Requested-With": "XMLHttpRequest" },
        });
        const data = await res.json().catch(() => ({}));
        if (!res.ok) {
            setTiktokError((data as { message?: string }).message ?? "Info akun TikTok tidak bisa dibaca.");
            return;
        }
        setPrivacyOptions((data as { creator: { privacy_level_options: string[] } }).creator.privacy_level_options);
    };

    const approve = () => {
        const run = () =>
            router.post(`/agen/jadwal/slots/${slot.id}/approve`, slot.platform === "tiktok" ? { tiktok } : {}, { preserveScroll: true });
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
                    <div className="grid grid-cols-2 gap-2">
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
                        <textarea rows={5} maxLength={max} className={field} value={form.data.caption} onChange={(e) => form.setData("caption", e.target.value)} />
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
                            {(["allow_comment", "allow_duet", "allow_stitch"] as const).map((k) => (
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
                    <div className="flex flex-wrap gap-2">
                        <button type="button" className={btn.primary} onClick={approve}>
                            <Check className="h-3.5 w-3.5" />
                            Setujui dan jadwalkan
                        </button>
                        {dirty && (
                            <button type="button" className={btn.secondary} onClick={() => form.put(`/agen/jadwal/slots/${slot.id}`, { preserveScroll: true })}>
                                Simpan draf
                            </button>
                        )}
                        <button type="button" className={btn.secondary} onClick={() => router.post(`/agen/jadwal/slots/${slot.id}/reject`, {}, { preserveScroll: true })}>
                            <X className="h-3.5 w-3.5" />
                            Tolak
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
