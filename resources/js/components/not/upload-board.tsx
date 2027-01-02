import { router, useForm } from "@inertiajs/react";
import {
    AlertTriangle,
    BarChart3,
    CalendarDays,
    Check,
    CheckCircle2,
    Clock,
    Download,
    ExternalLink,
    FileSpreadsheet,
    Inbox,
    Loader2,
    MessageCircle,
    RefreshCw,
    RotateCcw,
    Trash2,
    Type,
    UploadCloud,
    X,
    LayoutList,
    PlugZap,
    SquarePen,
    Images,
} from "lucide-react";
import {
    useEffect,
    useState,
} from "react";
import { field, label, wib } from "@/components/agents/agent-shell";
import { useConfirmDialog } from "@/components/confirm-dialog";
import { UploadAnalytics } from "@/components/not/upload-analytics";
import { UploadCalendar } from "@/components/not/upload-calendar";
import { UploadLibrary, type LibraryPicked } from "@/components/not/upload-library";
import { UploadComposer, type ComposerPrefill } from "@/components/not/upload-composer";
import { SectionCard, Segmented, btn } from "@/components/ui";

import {
    META,
    DOT,
    PLAN_STATUS,
    POST_STATUS,
    PRIVACY_LABEL,
    ENGINE_LABEL,
    Pill,
    type PlatformKey,
    type Kind,
    type Slot,
    type Plan,
    type Props,
} from "@/components/not/upload-shared";

export type { UploadBoardData } from "@/components/not/upload-shared";

/** Tab Upload Konten di NOT, website dan aplikasi HP. */
type View = "buat" | "kalender" | "kelola" | "media" | "analitik" | "akun";

const VIEWS: { key: View; label: string; icon: typeof UploadCloud; upload?: boolean }[] = [
    { key: "buat", label: "Buat konten", icon: SquarePen, upload: true },
    { key: "kalender", label: "Kalender", icon: CalendarDays },
    { key: "kelola", label: "Kelola konten", icon: LayoutList },
    { key: "media", label: "Media Library", icon: Images },
    { key: "analitik", label: "Analitik", icon: BarChart3 },
    { key: "akun", label: "Akun dan kuota", icon: PlugZap },
];

/** Tab Upload Konten di NOT, website dan aplikasi HP. Tata letak ala ruang kerja Meta: menu kecil di kiri, isi di kanan. */
export function UploadBoard({ data }: { data: Props }) {
    const props = data;
    const { canEdit, canUpload, plans } = props;
    const composing = plans.some((p) => p.status === "menyusun");
    const waiting = plans.reduce((n, p) => n + p.slots.filter((s) => s.status === "draf").length, 0);
    const views = VIEWS.filter((v) => !v.upload || canUpload);
    const [view, setView] = useState<View>("kalender");
    const [prefill, setPrefill] = useState<ComposerPrefill | null>(null);
    const [incoming, setIncoming] = useState<{ items: LibraryPicked[]; key: number } | null>(null);

    useEffect(() => {
        if (!composing) return;
        const t = window.setInterval(() => router.reload({ only: ["uploadContent"] }), 20000);
        return () => window.clearInterval(t);
    }, [composing]);

    return (
        <div className="flex min-h-0 flex-1 flex-col bg-[#F7F8FA]">
            <nav
                aria-label="Menu Upload Konten"
                className="flex shrink-0 items-center justify-between gap-3 border-b border-slate-200/80 bg-surface px-3 py-2 sm:px-5"
            >
                <div className="flex min-w-0 flex-1 items-center gap-3">
                    <div className="hidden shrink-0 items-center gap-2 border-r border-slate-200 pr-3 xl:flex">
                        <span className="flex h-7 w-7 items-center justify-center rounded-lg bg-navy/8 text-navy">
                            <UploadCloud className="h-4 w-4" />
                        </span>
                        <div className="leading-tight">
                            <p className="text-[13px] font-semibold text-text-primary">
                                Upload Konten
                            </p>
                            <p className="text-[11px] text-text-muted">
                                Meta &amp; TikTok
                            </p>
                        </div>
                    </div>
                    <ul className="no-scrollbar flex min-w-0 flex-1 items-center gap-1 overflow-x-auto">
                        {views.map((v) => {
                            const on = view === v.key;
                            return (
                                <li key={v.key} className="shrink-0">
                                    <button
                                        type="button"
                                        aria-current={on ? "page" : undefined}
                                        onClick={() => {
                                            if (v.key === "buat") setPrefill(null);
                                            setView(v.key);
                                        }}
                                        className={`inline-flex h-8 items-center gap-1.5 rounded-lg px-2.5 text-[12.5px] font-medium whitespace-nowrap transition-colors sm:px-3 ${
                                            on
                                                ? "bg-navy/10 font-semibold text-navy"
                                                : "text-text-muted hover:bg-surface-muted hover:text-text-primary"
                                        }`}
                                    >
                                        <v.icon className="h-3.5 w-3.5 shrink-0" />
                                        <span>{v.label}</span>
                                        {v.key === "kelola" && waiting > 0 && (
                                            <span className="rounded-full bg-amber-100 px-1.5 py-0.5 text-[10.5px] leading-none font-semibold text-amber-800 tabular-nums">
                                                {waiting}
                                            </span>
                                        )}
                                    </button>
                                </li>
                            );
                        })}
                    </ul>
                </div>
            </nav>

            <div className="min-h-0 flex-1 overflow-y-auto overscroll-contain">
                {view === "buat" && canUpload ? (
                    <UploadComposer data={props} prefill={prefill} incoming={incoming} onDone={() => setView(canEdit ? "kelola" : "kalender")} />
                ) : view === "media" ? (
                    <UploadLibrary
                        canUpload={canUpload}
                        onUse={(items) => {
                            setIncoming({ items, key: Date.now() });
                            setPrefill(null);
                            setView("buat");
                        }}
                    />
                ) : view === "analitik" ? (
                    <UploadAnalytics />
                ) : view === "kalender" ? (
                    <UploadCalendar
                        data={props}
                        onManage={() => setView("kelola")}
                        onCreate={(p) => {
                            setPrefill(p);
                            setView("buat");
                        }}
                    />
                ) : (
                    <div className="space-y-5 p-3 pb-[max(1.25rem,env(safe-area-inset-bottom))] sm:p-5">
                        {view === "kelola" && (
                            <>
                                {!canEdit && (
                                    <p className="rounded-xl border border-border-subtle bg-surface px-3.5 py-2.5 text-[12.5px] text-text-muted">
                                        Anda bisa melihat dan mengusulkan konten. Menyetujui konten hanya untuk Owner atau Karyawan berizin Buat jadwal konten.
                                    </p>
                                )}
                                <UploadList {...props} />
                            </>
                        )}
                        {view === "akun" && <QuotaStrip {...props} />}
                    </div>
                )}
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
                {c.ready && c.account && (
                    <p className="mt-1 truncate text-[11.5px] text-text-muted">
                        @{c.account.replace(/^@/, "")}
                    </p>
                )}
                {c.ready && c.problem && (
                    <p className="mt-1.5 line-clamp-3 rounded-md bg-red-50 px-2 py-1 text-[11px] leading-snug text-red-800" title={c.problem}>
                        Perlu sambung ulang. {c.problem}
                    </p>
                )}
                <div className="mt-3 flex items-baseline justify-between gap-2">
                    <p className="text-[18px] font-semibold tracking-tight text-text-primary tabular-nums">
                        {q.used}
                        <span className="text-[12px] font-normal text-text-muted"> dari {q.limit}</span>
                    </p>
                    <p className="text-[11px] text-text-muted">{k === "facebook" ? "Reels, 24 jam" : "24 jam terakhir"}</p>
                </div>
                <div className="mt-1.5 h-1.5 overflow-hidden rounded-full bg-surface-muted" role="meter" aria-valuenow={q.used} aria-valuemin={0} aria-valuemax={q.limit} aria-label={`Batas posting ${label(k)}`}>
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
        <section aria-label="Batas posting per hari" className="space-y-2">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <div>
                    <h2 className="text-[13px] font-semibold text-text-primary">Sambungan dan batas posting per hari</h2>
                    <p className="text-[11.5px] text-text-muted">Posting gratis. Angkanya batas jumlah posting dari Meta dan TikTok supaya tidak dianggap spam.</p>
                </div>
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
                <div className="rounded-[10px] border border-border-subtle/90 bg-surface-muted/40 p-2.5">
                    <p className="px-1 pb-2 text-[11px] font-semibold tracking-[0.08em] text-text-muted uppercase">Meta</p>
                    <div className="no-scrollbar -mx-0.5 flex snap-x gap-2.5 overflow-x-auto px-0.5 pb-0.5 sm:grid sm:grid-cols-3 sm:overflow-visible">{META.map(card)}</div>
                </div>
                <div className="rounded-[10px] border border-border-subtle/90 bg-surface-muted/40 p-2.5">
                    <p className="px-1 pb-2 text-[11px] font-semibold tracking-[0.08em] text-text-muted uppercase">TikTok</p>
                    <div className="flex [&>div]:w-full">{card("tiktok")}</div>
                </div>
            </div>
        </section>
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
            subtitle="Disetujui per platform; tayang otomatis tepat pada tanggal dan jam terpilih."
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
    const status = PLAN_STATUS[plan.status] ?? {
        text: plan.status,
        tone: "bg-slate-100 text-slate-600 ring-slate-200",
    };
    const [updatingStats, setUpdatingStats] = useState(false);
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
                    <button
                        type="button"
                        disabled={updatingStats}
                        className={btn.secondary}
                        onClick={() =>
                            router.post(
                                `/agen/jadwal/plans/${plan.id}/stats`,
                                {},
                                {
                                    preserveScroll: true,
                                    onStart: () => setUpdatingStats(true),
                                    onFinish: () => setUpdatingStats(false),
                                },
                            )
                        }
                    >
                        <BarChart3 />
                        {updatingStats ? "Memperbarui..." : "Perbarui views"}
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
    const [loadingCreator, setLoadingCreator] = useState(false);
    const [slotBusy, setSlotBusy] = useState<string | null>(null);
    const [tiktokError, setTiktokError] = useState("");
    const [expanded, setExpanded] = useState(false);
    const fmt = form.data.format || slot.format || "";
    const direct = slot.platform === "tiktok" && fmt !== "draf";
    const canComment = ["instagram", "facebook"].includes(slot.platform) && ["reels", "feed"].includes(fmt);
    const isStory = fmt === "story";
    const { ask: askConfirm, dialog: confirmDialog } = useConfirmDialog();

    const loadCreator = async () => {
        if (loadingCreator) return;
        setLoadingCreator(true);
        setTiktokError("");
        try {
            const res = await fetch("/agen/jadwal/tiktok-creator", { credentials: "same-origin", headers: { Accept: "application/json", "X-Requested-With": "XMLHttpRequest" } });
            const data = (await res.json().catch(() => ({}))) as { message?: string; creator?: { privacy_level_options?: string[] } };
            if (!res.ok || !data.creator) {
                setTiktokError(data.message ?? "Info akun TikTok tidak bisa dibaca.");
                return;
            }
            setPrivacy(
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

    const save = (then?: () => void) => form.put(`/agen/upload/slots/${slot.id}`, { preserveScroll: true, onSuccess: () => then?.() });
    const approve = () => {
        if (slotBusy || form.processing) return;
        const run = () =>
            router.post(`/agen/upload/slots/${slot.id}/approve`, direct ? { tiktok } : {}, {
                preserveScroll: true,
                onStart: () => setSlotBusy("approve"),
                onFinish: () => setSlotBusy(null),
            });
        if (form.isDirty) save(run);
        else run();
    };

    const post = slot.post;
    const postStatus = post ? (fmt === "draf" && post.status === "published" ? { text: "Masuk draf TikTok", tone: POST_STATUS.published.tone } : (POST_STATUS[post.status] ?? POST_STATUS.scheduled)) : null;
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
                    <div className="grid grid-cols-1 gap-2 sm:grid-cols-2">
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
                                <button type="button" className={btn.secondary} disabled={loadingCreator} onClick={() => void loadCreator()}>
                                    {loadingCreator ? "Memuat..." : "Muat pilihan privasi TikTok"}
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
                    {Object.values(form.errors).length > 0 && (
                        <p role="alert" className="rounded-lg border border-danger/30 bg-rose-50 px-3 py-2 text-[12px] text-danger">
                            {Object.values(form.errors)[0]}
                        </p>
                    )}
                    <div className="flex flex-wrap gap-2 pt-0.5">
                        <button type="button" className={btn.primary} onClick={approve} disabled={form.processing || slotBusy !== null}>
                            <Check />
                            {slotBusy === "approve" ? "Memproses..." : "Setujui dan jadwalkan"}
                        </button>
                        {form.isDirty && (
                            <button type="button" className={btn.secondary} onClick={() => save()} disabled={form.processing || slotBusy !== null}>
                                Simpan
                            </button>
                        )}
                        <button
                            type="button"
                            className={btn.ghost}
                            disabled={form.processing || slotBusy !== null}
                            onClick={() =>
                                router.post(`/agen/jadwal/slots/${slot.id}/reject`, {}, {
                                    preserveScroll: true,
                                    onStart: () => setSlotBusy("reject"),
                                    onFinish: () => setSlotBusy(null),
                                })
                            }
                        >
                            <X />
                            {slotBusy === "reject" ? "Menolak..." : "Tolak"}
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
                                <button
                                    type="button"
                                    className={btn.secondary}
                                    disabled={slotBusy !== null}
                                    onClick={() =>
                                        router.post(`/agen/jadwal/broadcasts/${post.broadcast_id}/retry`, {}, {
                                            preserveScroll: true,
                                            onStart: () => setSlotBusy("retry"),
                                            onFinish: () => setSlotBusy(null),
                                        })
                                    }
                                >
                                    <RotateCcw />
                                    {slotBusy === "retry" ? "Mengirim..." : "Coba lagi"}
                                </button>
                            )}
                            <button
                                type="button"
                                className={btn.danger}
                                disabled={slotBusy !== null}
                                onClick={async () => {
                                    const ok = await askConfirm({
                                        title: "Batalkan postingan ini?",
                                        message:
                                            "Jadwal postingan ini akan dibatalkan dan tidak akan dikirim ke platform.",
                                        confirmLabel: "Batalkan postingan",
                                        danger: true,
                                    });
                                    if (!ok) return;
                                    router.post(`/agen/jadwal/broadcasts/${post.broadcast_id}/cancel`, {}, {
                                        preserveScroll: true,
                                        onStart: () => setSlotBusy("cancel"),
                                        onFinish: () => setSlotBusy(null),
                                    });
                                }}
                            >
                                <Trash2 />
                                {slotBusy === "cancel" ? "Membatalkan..." : "Batalkan"}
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
            {confirmDialog}
        </div>
    );
}

/* ------------------------------------------------------------------ */
/* Spreadsheet                                                         */
/* ------------------------------------------------------------------ */

/** Disimpan dulu, tidak tampil. Rencananya dipindah ke bagian Jadwal Konten dan disesuaikan dengan fiturnya. */
export function SpreadsheetCard({ sheet, canEdit }: Props) {
    const form = useForm({ sheet: sheet.sheet_url ?? "" });

    return (
        <SectionCard
            title="Spreadsheet jadwal konten"
            subtitle="Berisi data jadwal (tanpa file video), terpisah untuk tab Meta dan TikTok."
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
                                Minta Administrator menyiapkan akun layanan Google Sheets lalu mengunduh kunci akses JSON-nya.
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
