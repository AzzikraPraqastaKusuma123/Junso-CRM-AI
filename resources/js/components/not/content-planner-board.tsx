import { router } from "@inertiajs/react";
import {
    CalendarDays,
    Check,
    CheckCircle2,
    ChevronLeft,
    ChevronRight,
    ClipboardList,
    Clock,
    Copy,
    Download,
    ExternalLink,
    FileSpreadsheet,
    History,
    KeyRound,
    Lock,
    Pencil,
    Plus,
    Search,
    Sparkles,
    Trash2,
    Upload,
    Users,
    X,
} from "lucide-react";
import { useEffect, useMemo, useState } from "react";
import type { ReactNode } from "react";
import { requestAccess } from "@/components/activity-feed";
import { useConfirmDialog } from "@/components/confirm-dialog";
import { PlannerAnalysisPanel } from "@/components/not/planner-analysis-panel";
import { RecordHistoryButton } from "@/components/record-history";
import { useModalBehavior } from "@/hooks/use-modal-behavior";
import { isNotAppMode } from "@/lib/not-app-mode";

export type ContentPlannerItemRow = {
    id: number;
    post_date: string | null;
    post_time: string | null;
    hari: string;
    work_date: string | null;
    creator_name: string | null;
    title: string;
    products: string[];
    platforms: string[];
    content_pillars: string[];
    content_type: string;
    hook: string | null;
    key_message: string | null;
    cta: string | null;
    script_text: string | null;
    visual_reference: string | null;
    voice_over: string | null;
    asset_needed: string | null;
    approval_status: string | null;
    revision_notes: string | null;
    caption: string | null;
    video_link: string | null;
    post_link: string | null;
    link_source?: string | null;
    analysis?: {
        status: string;
        skor: number | null;
        rencana: number | null;
    } | null;
    status: string;
    note: string | null;
    source_sheet: string | null;
    created_by_name: string | null;
    created_at?: string | null;
    updated_by_name: string | null;
    approved_by_name: string | null;
    approved_at: string | null;
    updated_at: string | null;
};

export type ContentPlannerPayload = {
    can_edit: boolean;
    today: string;
    calendar_month: string;
    editors: Array<{ id: number; name: string; is_owner: boolean }>;
    options: {
        creators: string[];
        products: Array<{ code: string; label: string }>;
        platforms: string[];
        pillars: string[];
        content_types: string[];
        statuses: string[];
        approval_statuses: string[];
    };
    filters: {
        month: string;
        creator: string;
        status: string;
        approval: string;
        search: string;
        available_months: Array<{
            value: string;
            label: string;
            count: number;
        }>;
    };
    summary: {
        total: number;
        filtered: number;
        posted: number;
        scheduled: number;
        need_revision: number;
        approved: number;
        pending_approval: number;
    };
    creator_recap: Array<{
        creator: string;
        done_post: number;
        draft_post: number;
        approved: number;
        need_revision: number;
        total: number;
    }>;
    items: ContentPlannerItemRow[];
    logs: Array<{
        id: number;
        action: string;
        summary: string;
        affected_date: string | null;
        actor: string;
        at: string | null;
    }>;
};

type SubTab = "calendar" | "planner" | "recap" | "log";

type ItemDraft = {
    id?: number;
    post_date: string;
    post_time: string;
    work_date: string;
    creator_name: string;
    title: string;
    products: string[];
    platforms: string[];
    content_pillars: string[];
    content_type: string;
    hook: string;
    key_message: string;
    cta: string;
    script_text: string;
    visual_reference: string;
    voice_over: string;
    asset_needed: string;
    approval_status: string;
    revision_notes: string;
    caption: string;
    video_link: string;
    post_link: string;
    status: string;
    note: string;
};

const EMPTY_DRAFT: ItemDraft = {
    post_date: "",
    post_time: "",
    work_date: "",
    creator_name: "",
    title: "",
    products: [],
    platforms: ["INSTAGRAM", "TIKTOK", "YT SHORT", "FACEBOOK"],
    content_pillars: ["EDUKASI", "ENGAGEMENT"],
    content_type: "REEL",
    hook: "",
    key_message: "",
    cta: "",
    script_text: "",
    visual_reference: "",
    voice_over: "",
    asset_needed: "",
    approval_status: "",
    revision_notes: "",
    caption: "",
    video_link: "",
    post_link: "",
    status: "SCHEDULED",
    note: "",
};

const STATUS_STYLE: Record<string, string> = {
    POSTED: "border-emerald-200 bg-emerald-50 text-emerald-700",
    SCHEDULED: "border-sky-200 bg-sky-50 text-sky-700",
    "SCHEDULE POST": "border-indigo-200 bg-indigo-50 text-indigo-700",
    "BUTUH DIREVISI": "border-rose-200 bg-rose-50 text-rose-700",
    "SUDAH DIREVISI": "border-violet-200 bg-violet-50 text-violet-700",
};

/** Nama status yang mudah dipahami. Nilai aslinya tetap sama supaya cocok dengan spreadsheet. */
const STATUS_LABEL: Record<string, string> = {
    SCHEDULED: "Rencana",
    "SCHEDULE POST": "Dijadwalkan posting",
    POSTED: "Sudah tayang",
    "BUTUH DIREVISI": "Butuh revisi",
    "SUDAH DIREVISI": "Sudah direvisi",
};

function todayJakarta(): string {
    return new Date(Date.now() + 7 * 3600 * 1000).toISOString().slice(0, 10);
}

/** Rencana yang tanggal tayangnya sudah lewat tetapi belum tayang dan belum dijadwalkan posting. */
function isOverdue(it: { status: string; post_date: string | null }): boolean {
    return (
        Boolean(it.post_date) &&
        (it.post_date ?? "").slice(0, 10) < todayJakarta() &&
        it.status !== "POSTED" &&
        it.status !== "SCHEDULE POST"
    );
}

function statusText(it: { status: string; post_date: string | null }): string {
    const label = STATUS_LABEL[it.status] ?? it.status;
    return isOverdue(it) ? `${label} · Terlewat` : label;
}

function statusStyle(it: {
    status: string;
    post_date: string | null;
}): string | undefined {
    return isOverdue(it)
        ? "border-red-300 bg-red-50 text-red-700"
        : STATUS_STYLE[it.status];
}

const APPROVAL_STYLE: Record<string, string> = {
    APPROVED: "border-emerald-200 bg-emerald-50 text-emerald-700",
    "BUTUH REVISI": "border-amber-200 bg-amber-50 text-amber-800",
};

const DAY_HEADERS = ["Min", "Sen", "Sel", "Rab", "Kam", "Jum", "Sab"];

function buildMonthGrid(
    ym: string,
): Array<{ date: string; day: number; inMonth: boolean }> {
    const [yStr, mStr] = ym.split("-");
    const year = Number(yStr) || 2026;
    const monthIdx = (Number(mStr) || 1) - 1;
    const first = new Date(Date.UTC(year, monthIdx, 1));
    const startOffset = first.getUTCDay();
    const gridStart = new Date(Date.UTC(year, monthIdx, 1 - startOffset));
    const cells: Array<{ date: string; day: number; inMonth: boolean }> = [];

    for (let i = 0; i < 42; i++) {
        const d = new Date(gridStart.getTime() + i * 86400_000);
        const iso = d.toISOString().slice(0, 10);
        cells.push({
            date: iso,
            day: d.getUTCDate(),
            inMonth: d.getUTCMonth() === monthIdx,
        });
    }

    return cells;
}

function shiftYm(ym: string, delta: number): string {
    const [yStr, mStr] = ym.split("-");
    const d = new Date(
        Date.UTC(Number(yStr) || 2026, (Number(mStr) || 1) - 1 + delta, 1),
    );

    return `${d.getUTCFullYear()}-${String(d.getUTCMonth() + 1).padStart(2, "0")}`;
}

function formatDateId(iso: string | null): string {
    if (!iso) return "-";
    const [y, m, d] = iso.split("-");
    if (!y || !m || !d) return iso;

    return `${d}/${m}/${y}`;
}

function CopySnippet({ text, label }: { text: string; label: string }) {
    const [copied, setCopied] = useState(false);

    return (
        <button
            type="button"
            onClick={() => {
                void navigator.clipboard?.writeText(text).then(() => {
                    setCopied(true);
                    window.setTimeout(() => setCopied(false), 1500);
                });
            }}
            className="inline-flex items-center gap-1 rounded-md border border-border-subtle px-2 py-0.5 text-[11px] font-semibold text-text-muted hover:bg-surface-muted hover:text-text-primary"
        >
            {copied ? (
                <Check className="h-3 w-3 text-emerald-600" />
            ) : (
                <Copy className="h-3 w-3" />
            )}
            {copied ? "Tersalin" : label}
        </button>
    );
}

function ModalShell({
    title,
    subtitle,
    onClose,
    children,
    wide = false,
}: {
    title: string;
    subtitle?: string;
    onClose: () => void;
    children: ReactNode;
    wide?: boolean;
}) {
    useModalBehavior(true, onClose);
    return (
        <div
            className="fixed inset-0 z-50 flex items-end justify-center bg-slate-950/45 p-0 sm:items-center sm:p-4"
            onClick={(e) => {
                if (e.target === e.currentTarget) onClose();
            }}
        >
            <div
                role="dialog"
                aria-modal="true"
                className={`flex max-h-[92dvh] w-full flex-col overflow-hidden rounded-t-[12px] border border-border-subtle bg-surface shadow-xl sm:rounded-[12px] ${
                    wide ? "max-w-3xl" : "max-w-xl"
                }`}
            >
                <div className="flex items-start justify-between gap-3 border-b border-border-subtle px-4 py-3 sm:px-5">
                    <div className="min-w-0">
                        <h3 className="text-sm font-bold text-text-primary sm:text-base">
                            {title}
                        </h3>
                        {subtitle ? (
                            <p className="mt-0.5 text-xs text-text-muted">
                                {subtitle}
                            </p>
                        ) : null}
                    </div>
                    <button
                        type="button"
                        onClick={onClose}
                        aria-label="Tutup"
                        className="rounded-lg p-1.5 text-text-muted hover:bg-surface-muted hover:text-text-primary"
                    >
                        <X className="h-4 w-4" />
                    </button>
                </div>
                <div className="min-h-0 flex-1 overflow-y-auto p-4 pb-[max(1rem,env(safe-area-inset-bottom))] sm:p-5">
                    {children}
                </div>
            </div>
        </div>
    );
}

function MultiChipToggle({
    options,
    selected,
    onChange,
}: {
    options: Array<{ value: string; label: string }>;
    selected: string[];
    onChange: (next: string[]) => void;
}) {
    const toggle = (val: string) => {
        onChange(
            selected.includes(val)
                ? selected.filter((v) => v !== val)
                : [...selected, val],
        );
    };

    return (
        <div className="flex flex-wrap gap-1.5">
            {options.map((opt) => {
                const active = selected.includes(opt.value);
                return (
                    <button
                        key={opt.value}
                        type="button"
                        onClick={() => toggle(opt.value)}
                        className={`rounded-lg border px-2.5 py-1 text-[11px] font-semibold transition-colors ${
                            active
                                ? "border-navy bg-navy text-white"
                                : "border-border-subtle bg-surface text-text-muted hover:border-navy/40 hover:text-text-primary"
                        }`}
                    >
                        {opt.label}
                    </button>
                );
            })}
        </div>
    );
}

const inputCls =
    "w-full rounded-lg border border-border-subtle bg-surface px-3 py-2 text-xs text-text-primary outline-none focus:border-navy sm:text-[13px]";
const labelCls =
    "mb-1 block text-[11px] font-semibold tracking-wide text-text-muted uppercase";
const QUICK_POST_TIMES = ["08:00", "12:00", "15:00", "19:00", "21:00"];

function ItemEditorModal({
    draft,
    options,
    onClose,
}: {
    draft: ItemDraft;
    options: ContentPlannerPayload["options"];
    onClose: () => void;
}) {
    const [form, setForm] = useState<ItemDraft>(draft);
    const [busy, setBusy] = useState(false);
    const [errorMsg, setErrorMsg] = useState<string | null>(null);
    const isEdit = typeof form.id === "number";

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        setBusy(true);
        setErrorMsg(null);
        const payload = {
            ...form,
            post_date: form.post_date || null,
            post_time: form.post_time || null,
            work_date: form.work_date || null,
            creator_name: form.creator_name || null,
            approval_status: form.approval_status || null,
        };
        const opts = {
            preserveScroll: true,
            onFinish: () => setBusy(false),
            onError: (errs: Record<string, string>) => {
                const first = Object.values(errs)[0];
                setErrorMsg(first || "Gagal menyimpan jadwal konten. Periksa kembali isian Anda.");
            },
            onSuccess: () => onClose(),
        };
        if (isEdit && form.id) {
            router.put(
                `/tasks/content-planner/items/${form.id}`,
                payload,
                opts,
            );
        } else {
            router.post("/tasks/content-planner/items", payload, opts);
        }
    };

    return (
        <ModalShell
            wide
            title={
                isEdit
                    ? "Ubah Jadwal & Brief Konten"
                    : "Buat Jadwal Konten Baru"
            }
            subtitle="Selaras dengan struktur Kalender Posting dan Content Planner Excel."
            onClose={onClose}
        >
            <form onSubmit={submit} className="space-y-4">
                {errorMsg && (
                    <div
                        role="alert"
                        className="rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-xs font-medium text-rose-800"
                    >
                        {errorMsg}
                    </div>
                )}
                <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
                    <div>
                        <label className={labelCls}>Date Post / Tanggal</label>
                        <input
                            type="date"
                            value={form.post_date}
                            onChange={(e) =>
                                setForm({ ...form, post_date: e.target.value })
                            }
                            className={inputCls}
                        />
                    </div>
                    <div>
                        <label className={labelCls}>Jam Tayang (WIB)</label>
                        <div className="flex items-center gap-1.5">
                            <input
                                type="time"
                                value={form.post_time}
                                onChange={(e) =>
                                    setForm({
                                        ...form,
                                        post_time: e.target.value,
                                    })
                                }
                                className={inputCls}
                            />
                            {form.post_time ? (
                                <button
                                    type="button"
                                    onClick={() =>
                                        setForm({ ...form, post_time: "" })
                                    }
                                    title="Hapus jam"
                                    className="rounded-lg border border-border-subtle px-2 py-2 text-xs text-text-muted hover:bg-surface-muted hover:text-text-primary"
                                >
                                    <X className="h-3.5 w-3.5" />
                                </button>
                            ) : null}
                        </div>
                        <div className="mt-1.5 flex flex-wrap gap-1">
                            {QUICK_POST_TIMES.map((t) => (
                                <button
                                    key={t}
                                    type="button"
                                    onClick={() =>
                                        setForm({ ...form, post_time: t })
                                    }
                                    className={`rounded-md border px-1.5 py-0.5 text-[10px] font-semibold transition ${
                                        form.post_time === t
                                            ? "border-navy bg-navy text-white"
                                            : "border-border-subtle bg-surface-muted/60 text-text-muted hover:border-navy/40 hover:text-text-primary"
                                    }`}
                                >
                                    {t}
                                </button>
                            ))}
                        </div>
                    </div>
                    <div>
                        <label className={labelCls}>Date Pengerjaan</label>
                        <input
                            type="date"
                            value={form.work_date}
                            onChange={(e) =>
                                setForm({ ...form, work_date: e.target.value })
                            }
                            className={inputCls}
                        />
                    </div>
                    <div>
                        <label className={labelCls}>Creator (Karyawan)</label>
                        <select
                            value={form.creator_name}
                            onChange={(e) =>
                                setForm({
                                    ...form,
                                    creator_name: e.target.value,
                                })
                            }
                            className={inputCls}
                        >
                            <option value="">Pilih Karyawan</option>
                            {form.creator_name &&
                            !options.creators.some(
                                (c) =>
                                    c.toUpperCase() ===
                                    form.creator_name.toUpperCase(),
                            ) ? (
                                <option value={form.creator_name}>
                                    {form.creator_name}
                                </option>
                            ) : null}
                            {options.creators.map((c) => (
                                <option key={c} value={c}>
                                    {c}
                                </option>
                            ))}
                        </select>
                    </div>
                </div>

                <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
                    <div className="sm:col-span-2">
                        <label className={labelCls}>
                            Judul Konten (Kolom KONTEN)
                        </label>
                        <input
                            type="text"
                            value={form.title}
                            onChange={(e) =>
                                setForm({ ...form, title: e.target.value })
                            }
                            placeholder="Boleh kosong jika Hook sudah diisi"
                            className={inputCls}
                        />
                    </div>
                    <div>
                        <label className={labelCls}>Content Type</label>
                        <select
                            value={form.content_type}
                            onChange={(e) =>
                                setForm({
                                    ...form,
                                    content_type: e.target.value,
                                })
                            }
                            className={inputCls}
                        >
                            {options.content_types.map((t) => (
                                <option key={t} value={t}>
                                    {t}
                                </option>
                            ))}
                        </select>
                    </div>
                </div>

                <div>
                    <p className={labelCls}>
                        Product (FW · HC · SS · TS · AS · ALL PRODUCT)
                    </p>
                    <MultiChipToggle
                        options={options.products.map((p) => ({
                            value: p.code,
                            label: p.label,
                        }))}
                        selected={form.products}
                        onChange={(next) =>
                            setForm({ ...form, products: next })
                        }
                    />
                </div>

                <div>
                    <p className={labelCls}>Platform</p>
                    <MultiChipToggle
                        options={options.platforms.map((p) => ({
                            value: p,
                            label: p,
                        }))}
                        selected={form.platforms}
                        onChange={(next) =>
                            setForm({ ...form, platforms: next })
                        }
                    />
                </div>

                <div>
                    <p className={labelCls}>Content Pilar</p>
                    <MultiChipToggle
                        options={options.pillars.map((p) => ({
                            value: p,
                            label: p,
                        }))}
                        selected={form.content_pillars}
                        onChange={(next) =>
                            setForm({ ...form, content_pillars: next })
                        }
                    />
                </div>

                <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                    <div>
                        <label className={labelCls}>Hook (3 Detik Awal)</label>
                        <textarea
                            rows={2}
                            value={form.hook}
                            onChange={(e) =>
                                setForm({ ...form, hook: e.target.value })
                            }
                            placeholder="Kalimat atau visual pembuka..."
                            className={inputCls}
                        />
                    </div>
                    <div>
                        <label className={labelCls}>Key Message</label>
                        <textarea
                            rows={2}
                            value={form.key_message}
                            onChange={(e) =>
                                setForm({
                                    ...form,
                                    key_message: e.target.value,
                                })
                            }
                            placeholder="Pesan inti yang ingin disampaikan..."
                            className={inputCls}
                        />
                    </div>
                </div>

                <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                    <div>
                        <label className={labelCls}>CTA (Call To Action)</label>
                        <input
                            type="text"
                            value={form.cta}
                            onChange={(e) =>
                                setForm({ ...form, cta: e.target.value })
                            }
                            placeholder="Cek keranjang kuning / link bio..."
                            className={inputCls}
                        />
                    </div>
                    <div>
                        <label className={labelCls}>Asset Needed</label>
                        <input
                            type="text"
                            value={form.asset_needed}
                            onChange={(e) =>
                                setForm({
                                    ...form,
                                    asset_needed: e.target.value,
                                })
                            }
                            placeholder="mis. Produk FW, handuk putih, lighting"
                            className={inputCls}
                        />
                    </div>
                </div>

                <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                    <div>
                        <label className={labelCls}>Script / Alur Scene</label>
                        <textarea
                            rows={4}
                            value={form.script_text}
                            onChange={(e) =>
                                setForm({
                                    ...form,
                                    script_text: e.target.value,
                                })
                            }
                            placeholder="Scene 1 - Hook, Scene 2 - Problem, dll."
                            className={inputCls}
                        />
                    </div>
                    <div>
                        <label className={labelCls}>Voice Over</label>
                        <textarea
                            rows={4}
                            value={form.voice_over}
                            onChange={(e) =>
                                setForm({ ...form, voice_over: e.target.value })
                            }
                            placeholder="Teks narasi Voice Over..."
                            className={inputCls}
                        />
                    </div>
                </div>

                <div>
                    <label className={labelCls}>Caption Posting</label>
                    <textarea
                        rows={2}
                        value={form.caption}
                        onChange={(e) =>
                            setForm({ ...form, caption: e.target.value })
                        }
                        className={inputCls}
                    />
                </div>

                <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
                    <div>
                        <label className={labelCls}>
                            Visual Reference (URL)
                        </label>
                        <input
                            type="text"
                            value={form.visual_reference}
                            onChange={(e) =>
                                setForm({
                                    ...form,
                                    visual_reference: e.target.value,
                                })
                            }
                            placeholder="https://vt.tiktok.com/..."
                            className={inputCls}
                        />
                    </div>
                    <div>
                        <label className={labelCls}>Link Video (Drive)</label>
                        <input
                            type="text"
                            value={form.video_link}
                            onChange={(e) =>
                                setForm({ ...form, video_link: e.target.value })
                            }
                            placeholder="https://drive.google.com/..."
                            className={inputCls}
                        />
                    </div>
                    <div>
                        <label className={labelCls}>
                            Link Post (IG / TikTok)
                        </label>
                        <input
                            type="text"
                            value={form.post_link}
                            onChange={(e) =>
                                setForm({ ...form, post_link: e.target.value })
                            }
                            placeholder="https://www.instagram.com/..."
                            className={inputCls}
                        />
                    </div>
                </div>

                <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
                    <div>
                        <label className={labelCls}>Status</label>
                        <select
                            value={form.status}
                            onChange={(e) =>
                                setForm({ ...form, status: e.target.value })
                            }
                            className={inputCls}
                        >
                            {options.statuses.map((s) => (
                                <option key={s} value={s}>
                                    {STATUS_LABEL[s] ?? s}
                                </option>
                            ))}
                        </select>
                    </div>
                    <div>
                        <label className={labelCls}>Approval Status</label>
                        <select
                            value={form.approval_status}
                            onChange={(e) =>
                                setForm({
                                    ...form,
                                    approval_status: e.target.value,
                                })
                            }
                            className={inputCls}
                        >
                            <option value="">Menunggu Review</option>
                            {options.approval_statuses.map((a) => (
                                <option key={a} value={a}>
                                    {a}
                                </option>
                            ))}
                        </select>
                    </div>
                    <div>
                        <label className={labelCls}>Note (Kolom NOTE)</label>
                        <input
                            type="text"
                            value={form.note}
                            onChange={(e) =>
                                setForm({ ...form, note: e.target.value })
                            }
                            placeholder="mis. KOLABORASI INSTAGRAM"
                            className={inputCls}
                        />
                    </div>
                </div>

                <div>
                    <label className={labelCls}>Revisi Notes</label>
                    <textarea
                        rows={2}
                        value={form.revision_notes}
                        onChange={(e) =>
                            setForm({ ...form, revision_notes: e.target.value })
                        }
                        placeholder="Catatan revisi bila Approval = BUTUH REVISI..."
                        className={inputCls}
                    />
                </div>

                <div className="flex justify-end gap-2 border-t border-border-subtle pt-3">
                    <button
                        type="button"
                        onClick={onClose}
                        className="rounded-xl border border-border-subtle px-4 py-2 text-xs font-semibold text-text-muted hover:text-text-primary"
                    >
                        Batal
                    </button>
                    <button
                        type="submit"
                        disabled={
                            busy || (!form.title.trim() && !form.hook.trim())
                        }
                        className="inline-flex items-center gap-1.5 rounded-xl bg-navy px-4 py-2 text-xs font-semibold text-white hover:bg-navy-hover disabled:opacity-50"
                    >
                        <CheckCircle2 className="h-3.5 w-3.5" />
                        {busy
                            ? "Menyimpan..."
                            : isEdit
                              ? "Simpan Perubahan"
                              : "Simpan Jadwal"}
                    </button>
                </div>
            </form>
        </ModalShell>
    );
}

function ImportExcelModal({ onClose }: { onClose: () => void }) {
    const [file, setFile] = useState<File | null>(null);
    const [replace, setReplace] = useState(false);
    const [busy, setBusy] = useState(false);
    const [errorMsg, setErrorMsg] = useState<string | null>(null);

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        if (!file) return;
        setBusy(true);
        setErrorMsg(null);
        router.post(
            "/tasks/content-planner/import",
            { file, replace },
            {
                forceFormData: true,
                preserveScroll: true,
                onFinish: () => setBusy(false),
                onError: (errs) => {
                    const first = Object.values(errs)[0];
                    setErrorMsg(first || "Impor Excel gagal. Periksa format file Anda.");
                },
                onSuccess: () => onClose(),
            },
        );
    };

    return (
        <ModalShell
            title="Impor Jadwal Konten dari Excel (.xlsx)"
            subtitle="Membaca langsung sheet Kalender Posting dari file Excel (contoh: CALENDAR PLANNER FAHMI.xlsx)."
            onClose={onClose}
        >
            <form onSubmit={submit} className="space-y-4">
                {errorMsg && (
                    <div
                        role="alert"
                        className="rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-xs font-medium text-rose-800"
                    >
                        {errorMsg}
                    </div>
                )}
                <div className="rounded-xl border border-dashed border-border-subtle bg-surface-muted/40 p-4 text-center">
                    <FileSpreadsheet className="mx-auto h-7 w-7 text-emerald-600" />
                    <p className="mt-1.5 text-xs font-semibold text-text-primary">
                        Pilih file .xlsx atau .csv Content Planner
                    </p>
                    <p className="mt-0.5 text-[11px] text-text-muted">
                        Kolom Tanggal, Creator, Konten, Produk, Platform, Hook,
                        Key Message, CTA, Script, Voice Over, Approval &amp;
                        Status dikenali otomatis.
                    </p>
                    <input
                        type="file"
                        accept=".xlsx,.csv,.txt"
                        onChange={(e) => setFile(e.target.files?.[0] ?? null)}
                        className="mt-3 block w-full text-[14px] sm:text-[13px] text-text-muted file:mr-3 file:rounded-lg file:border-0 file:bg-navy file:px-3 file:py-1.5 file:text-[14px] sm:text-[13px] file:font-semibold file:text-white hover:file:bg-navy-hover"
                    />
                </div>

                <label className="flex items-start gap-2 rounded-xl border border-border-subtle p-3 text-xs text-text-primary">
                    <input
                        type="checkbox"
                        checked={replace}
                        onChange={(e) => setReplace(e.target.checked)}
                        className="mt-0.5 rounded border-border-subtle"
                    />
                    <span>
                        <span className="font-semibold">
                            Ganti seluruh jadwal lama sebelum impor
                        </span>
                        <span className="mt-0.5 block text-[11px] text-text-muted">
                            Jika tidak dicentang, sistem menambahkan item baru
                            dan otomatis melewati baris duplikat.
                        </span>
                    </span>
                </label>

                <div className="flex justify-end gap-2 pt-1">
                    <button
                        type="button"
                        onClick={onClose}
                        className="rounded-xl border border-border-subtle px-4 py-2 text-xs font-semibold text-text-muted"
                    >
                        Batal
                    </button>
                    <button
                        type="submit"
                        disabled={!file || busy}
                        className="inline-flex items-center gap-1.5 rounded-xl bg-navy px-4 py-2 text-xs font-semibold text-white hover:bg-navy-hover disabled:opacity-50"
                    >
                        <Upload className="h-3.5 w-3.5" />
                        {busy ? "Mengimpor..." : "Impor Sekarang"}
                    </button>
                </div>
            </form>
        </ModalShell>
    );
}

/** Lencana skor analisis AI terakhir di kartu dan tabel Jadwal Konten. */
function AnalysisBadge({
    analysis,
}: {
    analysis?: ContentPlannerItemRow["analysis"];
}) {
    if (!analysis) return null;
    if (analysis.status === "antre" || analysis.status === "proses") {
        return (
            <span className="rounded-full bg-indigo-50 px-1.5 py-0.5 text-[10px] font-semibold text-indigo-700">
                AI menganalisis
            </span>
        );
    }
    if (analysis.skor === null) return null;
    const tone =
        analysis.skor >= 75
            ? "bg-emerald-100 text-emerald-800"
            : analysis.skor >= 50
              ? "bg-amber-100 text-amber-800"
              : "bg-rose-100 text-rose-700";
    return (
        <span
            className={`rounded-full px-1.5 py-0.5 text-[10px] font-semibold ${tone}`}
            title={
                analysis.rencana !== null
                    ? `Skor AI ${analysis.skor}, sesuai rencana ${analysis.rencana}`
                    : `Skor AI ${analysis.skor}`
            }
        >
            AI {analysis.skor}
        </span>
    );
}

function DetailModal({
    item,
    canEdit,
    onEdit,
    onClose,
}: {
    item: ContentPlannerItemRow;
    canEdit: boolean;
    onEdit: () => void;
    onClose: () => void;
}) {
    const [revNote, setRevNote] = useState(item.revision_notes ?? "");
    const [postLinkDraft, setPostLinkDraft] = useState(item.post_link ?? "");
    const [busy, setBusy] = useState(false);
    const [errorMsg, setErrorMsg] = useState<string | null>(null);
    const { ask: askConfirm, dialog: confirmDialog } = useConfirmDialog();

    const quickUpdate = (patch: Record<string, string | null>) => {
        setBusy(true);
        setErrorMsg(null);
        router.patch(`/tasks/content-planner/items/${item.id}/status`, patch, {
            preserveScroll: true,
            onFinish: () => setBusy(false),
            onError: (errs) => {
                const first = Object.values(errs)[0];
                setErrorMsg(first || "Gagal memperbarui status jadwal konten.");
            },
            onSuccess: () => onClose(),
        });
    };

    const removeItem = async () => {
        const ok = await askConfirm({
            title: "Hapus jadwal konten ini?",
            message: `Jadwal "${item.title}" akan dihapus dari kalender konten.`,
            confirmLabel: "Hapus jadwal",
            danger: true,
        });
        if (!ok) return;
        setBusy(true);
        setErrorMsg(null);
        router.delete(`/tasks/content-planner/items/${item.id}`, {
            preserveScroll: true,
            onFinish: () => setBusy(false),
            onError: (errs) => {
                const first = Object.values(errs)[0];
                setErrorMsg(first || "Gagal menghapus jadwal konten.");
            },
            onSuccess: () => onClose(),
        });
    };

    return (
        <>
        <ModalShell
            wide
            title={item.title}
            subtitle={`${item.creator_name ?? "TIM"} · Tanggal Posting: ${formatDateId(item.post_date)}${item.post_time ? ` ${item.post_time} WIB` : ""} (${item.hari}) · Pengerjaan: ${formatDateId(item.work_date)}`}
            onClose={onClose}
        >
            <div className="space-y-3.5">
                {errorMsg && (
                    <div
                        role="alert"
                        className="rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-xs font-medium text-rose-800"
                    >
                        {errorMsg}
                    </div>
                )}
                <div className="flex flex-wrap items-center gap-1.5">
                    <span
                        className={`rounded-full border px-2.5 py-0.5 text-[11px] font-bold ${
                            statusStyle(item) ??
                            "border-border-subtle bg-surface-muted text-text-primary"
                        }`}
                    >
                        {statusText(item)}
                    </span>
                    <span
                        className={`rounded-full border px-2.5 py-0.5 text-[11px] font-bold ${
                            item.approval_status
                                ? (APPROVAL_STYLE[item.approval_status] ??
                                  "border-border-subtle bg-surface-muted")
                                : "border-border-subtle bg-surface-muted text-text-muted"
                        }`}
                    >
                        {item.approval_status ?? "Menunggu Approval"}
                    </span>
                    <span className="rounded-full bg-surface-muted px-2.5 py-0.5 text-[11px] font-semibold text-text-primary">
                        {item.content_type}
                    </span>
                    {item.products.map((p) => (
                        <span
                            key={p}
                            className="rounded-md bg-indigo-50 px-2 py-0.5 text-[11px] font-semibold text-indigo-800"
                        >
                            {p}
                        </span>
                    ))}
                    {item.platforms.map((p) => (
                        <span
                            key={p}
                            className="rounded-md bg-slate-100 px-2 py-0.5 text-[11px] font-semibold text-slate-700"
                        >
                            {p}
                        </span>
                    ))}
                    {item.content_pillars.map((p) => (
                        <span
                            key={p}
                            className="rounded-md bg-amber-50 px-2 py-0.5 text-[11px] font-semibold text-amber-800"
                        >
                            {p}
                        </span>
                    ))}
                </div>

                {(item.hook || item.key_message || item.cta) && (
                    <div className="grid grid-cols-1 gap-2.5 sm:grid-cols-3">
                        {item.hook ? (
                            <div className="rounded-xl border border-border-subtle bg-surface-muted/40 p-2.5">
                                <p className={labelCls}>Hook</p>
                                <p className="text-xs whitespace-pre-line text-text-primary">
                                    {item.hook}
                                </p>
                            </div>
                        ) : null}
                        {item.key_message ? (
                            <div className="rounded-xl border border-border-subtle bg-surface-muted/40 p-2.5">
                                <p className={labelCls}>Key Message</p>
                                <p className="text-xs whitespace-pre-line text-text-primary">
                                    {item.key_message}
                                </p>
                            </div>
                        ) : null}
                        {item.cta ? (
                            <div className="rounded-xl border border-border-subtle bg-surface-muted/40 p-2.5">
                                <p className={labelCls}>CTA</p>
                                <p className="text-xs whitespace-pre-line text-text-primary">
                                    {item.cta}
                                </p>
                            </div>
                        ) : null}
                    </div>
                )}

                {item.script_text ? (
                    <div className="rounded-xl border border-border-subtle p-3">
                        <div className="mb-1.5 flex items-center justify-between">
                            <p className={labelCls}>Script &amp; Alur Adegan</p>
                            <CopySnippet
                                text={item.script_text}
                                label="Salin script"
                            />
                        </div>
                        <p className="text-xs leading-relaxed whitespace-pre-line text-text-primary">
                            {item.script_text}
                        </p>
                    </div>
                ) : null}

                {item.voice_over ? (
                    <div className="rounded-xl border border-border-subtle p-3">
                        <div className="mb-1.5 flex items-center justify-between">
                            <p className={labelCls}>Voice Over</p>
                            <CopySnippet
                                text={item.voice_over}
                                label="Salin VO"
                            />
                        </div>
                        <p className="text-xs leading-relaxed whitespace-pre-line text-text-primary">
                            {item.voice_over}
                        </p>
                    </div>
                ) : null}

                {item.caption ? (
                    <div className="rounded-xl border border-border-subtle p-3">
                        <div className="mb-1.5 flex items-center justify-between">
                            <p className={labelCls}>Caption</p>
                            <CopySnippet
                                text={item.caption}
                                label="Salin caption"
                            />
                        </div>
                        <p className="text-xs leading-relaxed whitespace-pre-line text-text-primary">
                            {item.caption}
                        </p>
                    </div>
                ) : null}

                {(item.asset_needed || item.note || item.revision_notes) && (
                    <div className="grid grid-cols-1 gap-2.5 sm:grid-cols-2">
                        {item.asset_needed ? (
                            <div className="rounded-xl border border-border-subtle p-2.5">
                                <p className={labelCls}>Asset Needed</p>
                                <p className="text-xs text-text-primary">
                                    {item.asset_needed}
                                </p>
                            </div>
                        ) : null}
                        {item.note ? (
                            <div className="rounded-xl border border-border-subtle p-2.5">
                                <p className={labelCls}>Note</p>
                                <p className="text-xs text-text-primary">
                                    {item.note}
                                </p>
                            </div>
                        ) : null}
                        {item.revision_notes ? (
                            <div className="rounded-xl border border-amber-200 bg-amber-50/70 p-2.5 sm:col-span-2">
                                <p className="text-[11px] font-bold text-amber-900 uppercase">
                                    Revisi Notes
                                </p>
                                <p className="mt-0.5 text-xs whitespace-pre-line text-amber-950">
                                    {item.revision_notes}
                                </p>
                            </div>
                        ) : null}
                    </div>
                )}

                <div className="flex flex-wrap gap-2">
                    {item.visual_reference ? (
                        <a
                            href={item.visual_reference}
                            target="_blank"
                            rel="noreferrer"
                            className="inline-flex items-center gap-1 rounded-lg border border-border-subtle px-2.5 py-1.5 text-xs font-semibold text-navy hover:bg-surface-muted"
                        >
                            <ExternalLink className="h-3.5 w-3.5" />
                            Visual Reference
                        </a>
                    ) : null}
                    {item.video_link ? (
                        <a
                            href={item.video_link}
                            target="_blank"
                            rel="noreferrer"
                            className="inline-flex items-center gap-1 rounded-lg border border-border-subtle px-2.5 py-1.5 text-xs font-semibold text-navy hover:bg-surface-muted"
                        >
                            <ExternalLink className="h-3.5 w-3.5" />
                            Link Video (Drive)
                        </a>
                    ) : null}
                    {item.post_link ? (
                        <a
                            href={item.post_link}
                            target="_blank"
                            rel="noreferrer"
                            className="inline-flex items-center gap-1 rounded-lg border border-emerald-200 bg-emerald-50 px-2.5 py-1.5 text-xs font-semibold text-emerald-800 hover:bg-emerald-100"
                        >
                            <ExternalLink className="h-3.5 w-3.5" />
                            Link Post
                        </a>
                    ) : null}
                </div>

                <PlannerAnalysisPanel itemId={item.id} />

                <div className="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-border-subtle bg-surface-muted/40 px-3 py-2 text-[11px] text-text-muted">
                    <div className="space-y-0.5">
                        <p>
                            Diinput oleh:{" "}
                            <span className="font-semibold text-text-primary">
                                {item.created_by_name ?? "Impor Excel"}
                            </span>
                            {item.created_at ? ` (${item.created_at})` : ""}
                        </p>
                        <p>
                            Terakhir diubah:{" "}
                            <span className="font-semibold text-text-primary">
                                {item.updated_by_name ??
                                    item.created_by_name ??
                                    "-"}
                            </span>
                            {item.updated_at ? ` (${item.updated_at})` : ""}
                            {item.approved_by_name
                                ? ` · Disetujui: ${item.approved_by_name} (${item.approved_at ?? "-"})`
                                : ""}
                        </p>
                    </div>
                    <RecordHistoryButton
                        type="rencana-konten"
                        id={item.id}
                        label="Riwayat lengkap"
                    />
                </div>

                {canEdit ? (
                    <div className="space-y-2.5 rounded-xl border border-border-subtle bg-surface-muted/40 p-3">
                        <p className="text-[11px] font-bold text-text-primary uppercase">
                            Kontrol Alur &amp; Persetujuan (Owner / Pemegang
                            Izin)
                        </p>
                        <div className="grid grid-cols-1 gap-2 sm:grid-cols-2">
                            <input
                                type="text"
                                value={revNote}
                                onChange={(e) => setRevNote(e.target.value)}
                                placeholder="Tulis catatan revisi (jika butuh revisi)..."
                                className={inputCls}
                            />
                            <input
                                type="text"
                                value={postLinkDraft}
                                onChange={(e) =>
                                    setPostLinkDraft(e.target.value)
                                }
                                placeholder="Tempel link postingan saat sudah tayang..."
                                className={inputCls}
                            />
                        </div>
                        <div className="flex flex-wrap items-center justify-between gap-2">
                            <div className="flex flex-wrap gap-1.5">
                                <button
                                    type="button"
                                    disabled={busy}
                                    onClick={() =>
                                        quickUpdate({
                                            approval_status: "APPROVED",
                                            revision_notes: revNote || null,
                                        })
                                    }
                                    className="rounded-lg bg-emerald-600 px-2.5 py-1.5 text-[11px] font-semibold text-white hover:bg-emerald-700 disabled:opacity-50"
                                >
                                    Setujui
                                </button>
                                <button
                                    type="button"
                                    disabled={busy}
                                    onClick={() =>
                                        quickUpdate({
                                            approval_status: "BUTUH REVISI",
                                            status: "BUTUH DIREVISI",
                                            revision_notes: revNote || null,
                                        })
                                    }
                                    className="rounded-lg bg-amber-600 px-2.5 py-1.5 text-[11px] font-semibold text-white hover:bg-amber-700 disabled:opacity-50"
                                >
                                    Butuh Revisi
                                </button>
                                <button
                                    type="button"
                                    disabled={busy}
                                    onClick={() =>
                                        quickUpdate({
                                            status: "SUDAH DIREVISI",
                                        })
                                    }
                                    className="rounded-lg border border-border-subtle bg-surface px-2.5 py-1.5 text-[11px] font-semibold text-text-primary hover:bg-surface-muted disabled:opacity-50"
                                >
                                    Sudah Direvisi
                                </button>
                                <button
                                    type="button"
                                    disabled={busy}
                                    onClick={() =>
                                        quickUpdate({ status: "SCHEDULE POST" })
                                    }
                                    className="rounded-lg border border-border-subtle bg-surface px-2.5 py-1.5 text-[11px] font-semibold text-text-primary hover:bg-surface-muted disabled:opacity-50"
                                >
                                    Jadwalkan
                                </button>
                                <button
                                    type="button"
                                    disabled={busy}
                                    onClick={() =>
                                        quickUpdate({
                                            status: "POSTED",
                                            post_link: postLinkDraft || null,
                                        })
                                    }
                                    className="rounded-lg bg-navy px-2.5 py-1.5 text-[11px] font-semibold text-white hover:bg-navy-hover disabled:opacity-50"
                                >
                                    Tandai Tayang
                                </button>
                            </div>
                            <div className="flex gap-1.5">
                                <button
                                    type="button"
                                    disabled={busy}
                                    onClick={onEdit}
                                    className="inline-flex items-center gap-1 rounded-lg border border-border-subtle bg-surface px-2.5 py-1.5 text-[11px] font-semibold text-text-primary hover:bg-surface-muted"
                                >
                                    <Pencil className="h-3.5 w-3.5" />
                                    Edit Lengkap
                                </button>
                                <button
                                    type="button"
                                    disabled={busy}
                                    onClick={() => void removeItem()}
                                    className="inline-flex items-center gap-1 rounded-lg border border-rose-200 bg-rose-50 px-2.5 py-1.5 text-[11px] font-semibold text-rose-700 hover:bg-rose-100"
                                >
                                    <Trash2 className="h-3.5 w-3.5" />
                                    Hapus
                                </button>
                            </div>
                        </div>
                    </div>
                ) : null}
            </div>
        </ModalShell>
        {confirmDialog}
        </>
    );
}

export function ContentPlannerBoard({ data }: { data: ContentPlannerPayload }) {
    const notApp = isNotAppMode();
    const [tab, setTab] = useState<SubTab>("calendar");
    const [gridMonth, setGridMonth] = useState<string>(data.calendar_month);
    useEffect(() => {
        setGridMonth(data.calendar_month);
    }, [data.calendar_month]);
    const [searchText, setSearchText] = useState<string>(data.filters.search);
    const [selectedItem, setSelectedItem] =
        useState<ContentPlannerItemRow | null>(null);
    const [editorDraft, setEditorDraft] = useState<ItemDraft | null>(null);
    const [importOpen, setImportOpen] = useState(false);

    const applyFilter = (patch: Partial<Record<string, string>>) => {
        router.get(
            "/tasks",
            {
                mode: "content",
                cp_month: data.filters.month,
                cp_creator: data.filters.creator,
                cp_status: data.filters.status,
                cp_approval: data.filters.approval,
                cp_search: searchText,
                ...patch,
            },
            {
                preserveState: true,
                preserveScroll: true,
                replace: true,
                only: ["contentPlanner", "filters"],
            },
        );
    };

    const byDate = useMemo(() => {
        const map: Record<string, ContentPlannerItemRow[]> = {};
        for (const item of data.items) {
            if (!item.post_date) continue;
            if (!map[item.post_date]) map[item.post_date] = [];
            map[item.post_date].push(item);
        }
        return map;
    }, [data.items]);

    const monthCells = useMemo(() => buildMonthGrid(gridMonth), [gridMonth]);

    const openEdit = (item: ContentPlannerItemRow) => {
        setSelectedItem(null);
        setEditorDraft({
            id: item.id,
            post_date: item.post_date ?? "",
            post_time: item.post_time ?? "",
            work_date: item.work_date ?? "",
            creator_name: item.creator_name ?? "",
            title: item.title,
            products: item.products,
            platforms: item.platforms,
            content_pillars: item.content_pillars,
            content_type: item.content_type || "REEL",
            hook: item.hook ?? "",
            key_message: item.key_message ?? "",
            cta: item.cta ?? "",
            script_text: item.script_text ?? "",
            visual_reference: item.visual_reference ?? "",
            voice_over: item.voice_over ?? "",
            asset_needed: item.asset_needed ?? "",
            approval_status: item.approval_status ?? "",
            revision_notes: item.revision_notes ?? "",
            caption: item.caption ?? "",
            video_link: item.video_link ?? "",
            post_link: item.post_link ?? "",
            status: item.status || "SCHEDULED",
            note: item.note ?? "",
        });
    };

    return (
        <div className="flex h-full min-h-0 flex-col">
            {/* Bar atas */}
            <div className="flex flex-wrap items-center gap-2 border-b border-border-subtle px-3 py-2.5 sm:px-4">
                <div
                    role="tablist"
                    aria-label="Bagian Jadwal Konten"
                    className="flex w-full min-w-0 overflow-x-auto rounded-lg border border-border-subtle bg-surface-muted p-0.5 sm:inline-flex sm:w-auto"
                >
                    {(
                        [
                            ["calendar", "Kalender Posting", "Kalender"],
                            ["planner", "Content Planner (Brief)", "Planner"],
                            ["recap", "Rekap Creator", "Rekap"],
                            ["log", "Riwayat", "Riwayat"],
                        ] as const
                    ).map(([v, l, short]) => (
                        <button
                            key={v}
                            type="button"
                            role="tab"
                            aria-selected={tab === v}
                            onClick={() => setTab(v)}
                            className={`h-8 flex-1 rounded-md px-2.5 text-xs font-semibold whitespace-nowrap sm:h-7 sm:flex-none ${
                                tab === v
                                    ? "bg-surface text-text-primary shadow-xs"
                                    : "text-text-muted hover:text-text-primary"
                            }`}
                        >
                            <span className="sm:hidden">{short}</span>
                            <span className="hidden sm:inline">{l}</span>
                        </button>
                    ))}
                </div>

                <div className="ml-auto flex flex-wrap items-center gap-1.5">
                    <a
                        href="/tasks/content-planner/export"
                        aria-label="Unduh Excel"
                        title="Unduh Excel"
                        className="inline-flex h-8 items-center gap-1.5 rounded-lg border border-border-subtle px-2.5 text-xs font-semibold text-text-primary hover:bg-surface-muted"
                    >
                        <Download className="h-3.5 w-3.5" />
                        <span className="hidden sm:inline">Unduh Excel</span>
                    </a>

                    {!data.can_edit ? (
                        <>
                            <span className="inline-flex h-8 items-center gap-1 rounded-lg bg-surface-muted px-2.5 text-[11px] font-semibold text-text-muted">
                                <Lock className="h-3 w-3" />
                                Lihat saja
                            </span>
                            <button
                                type="button"
                                onClick={() =>
                                    requestAccess("content_planner.manage")
                                }
                                className="inline-flex h-8 items-center gap-1.5 rounded-lg border border-border-subtle px-2.5 text-xs font-semibold text-text-primary hover:bg-surface-muted"
                            >
                                <KeyRound className="h-3.5 w-3.5" />
                                Minta izin
                                <span className="hidden sm:inline">
                                    buat jadwal
                                </span>
                            </button>
                        </>
                    ) : (
                        <>
                            <button
                                type="button"
                                onClick={() => setImportOpen(true)}
                                aria-label="Impor Excel"
                                title="Impor Excel"
                                className="inline-flex h-8 items-center gap-1.5 rounded-lg border border-border-subtle px-2.5 text-xs font-semibold text-text-primary hover:bg-surface-muted"
                            >
                                <Upload className="h-3.5 w-3.5" />
                                <span className="hidden sm:inline">
                                    Impor Excel
                                </span>
                            </button>
                            <button
                                type="button"
                                onClick={() =>
                                    setEditorDraft({ ...EMPTY_DRAFT })
                                }
                                className="inline-flex h-8 items-center gap-1.5 rounded-lg bg-navy px-3 text-xs font-semibold text-white hover:bg-navy-hover"
                            >
                                <Plus className="h-3.5 w-3.5" />
                                Buat Jadwal
                            </button>
                        </>
                    )}
                </div>
            </div>

            {/* Filter & ringkasan */}
            <div className="space-y-2 border-b border-border-subtle bg-surface-muted/30 px-3 py-2 sm:px-4">
                <div className="flex flex-wrap items-center gap-2">
                    <div className="flex w-full min-w-[200px] items-center gap-1.5 sm:w-auto sm:flex-1 sm:max-w-xs">
                        <div className="relative flex-1">
                            <Search className="pointer-events-none absolute top-1/2 left-2.5 h-3.5 w-3.5 -translate-y-1/2 text-text-muted" />
                            <input
                                type="search"
                                value={searchText}
                                onChange={(e) => setSearchText(e.target.value)}
                                onKeyDown={(e) => {
                                    if (e.key === "Enter") {
                                        applyFilter({ cp_search: searchText });
                                    }
                                }}
                                placeholder="Cari konten, hook, kreator..."
                                className="h-10 w-full rounded-lg border border-border-subtle bg-surface pr-2.5 pl-8 text-[14px] outline-none focus:border-navy sm:h-8 sm:text-[13px]"
                            />
                        </div>
                        <button
                            type="button"
                            onClick={() => applyFilter({ cp_search: searchText })}
                            className="h-10 shrink-0 rounded-lg border border-border-subtle bg-surface px-3 text-xs font-semibold text-text-primary hover:bg-surface-muted sm:hidden"
                        >
                            Cari
                        </button>
                    </div>
                    <select
                        value={data.filters.month}
                        onChange={(e) => {
                            const val = e.target.value;
                            if (val !== "all") setGridMonth(val);
                            applyFilter({ cp_month: val });
                        }}
                        aria-label="Filter bulan"
                        className="h-9 min-w-0 basis-[calc(50%-0.25rem)] grow rounded-lg border border-border-subtle bg-surface px-2 text-base font-medium text-text-primary outline-none focus:border-navy sm:h-8 sm:basis-auto sm:grow-0 sm:text-[13px]"
                    >
                        <option value="all">
                            Semua Bulan ({data.summary.total})
                        </option>
                        {data.filters.available_months.map((m) => (
                            <option key={m.value} value={m.value}>
                                {m.label}
                            </option>
                        ))}
                    </select>
                    <select
                        value={data.filters.creator}
                        onChange={(e) =>
                            applyFilter({ cp_creator: e.target.value })
                        }
                        aria-label="Filter creator"
                        className="h-9 min-w-0 basis-[calc(50%-0.25rem)] grow rounded-lg border border-border-subtle bg-surface px-2 text-base font-medium text-text-primary outline-none focus:border-navy sm:h-8 sm:basis-auto sm:grow-0 sm:text-[13px]"
                    >
                        <option value="all">Semua Creator</option>
                        {data.options.creators.map((c) => (
                            <option key={c} value={c}>
                                {c}
                            </option>
                        ))}
                    </select>
                    <select
                        value={data.filters.status}
                        onChange={(e) =>
                            applyFilter({ cp_status: e.target.value })
                        }
                        aria-label="Filter status"
                        className="h-9 min-w-0 basis-[calc(50%-0.25rem)] grow rounded-lg border border-border-subtle bg-surface px-2 text-base font-medium text-text-primary outline-none focus:border-navy sm:h-8 sm:basis-auto sm:grow-0 sm:text-[13px]"
                    >
                        <option value="all">Semua Status</option>
                        {data.options.statuses.map((s) => (
                            <option key={s} value={s}>
                                {STATUS_LABEL[s] ?? s}
                            </option>
                        ))}
                    </select>
                    <select
                        value={data.filters.approval}
                        onChange={(e) =>
                            applyFilter({ cp_approval: e.target.value })
                        }
                        aria-label="Filter approval"
                        className="h-9 min-w-0 basis-[calc(50%-0.25rem)] grow rounded-lg border border-border-subtle bg-surface px-2 text-base font-medium text-text-primary outline-none focus:border-navy sm:h-8 sm:basis-auto sm:grow-0 sm:text-[13px]"
                    >
                        <option value="all">Semua Approval</option>
                        <option value="PENDING">Menunggu Approval</option>
                        {data.options.approval_statuses.map((a) => (
                            <option key={a} value={a}>
                                {a}
                            </option>
                        ))}
                    </select>
                </div>

                <div className="flex flex-wrap items-center gap-2 text-[11px]">
                    <span className="rounded-md bg-surface px-2 py-0.5 font-semibold text-text-primary">
                        Tampil: {data.summary.filtered} / {data.summary.total}
                    </span>
                    <span className="rounded-md border border-emerald-200 bg-emerald-50 px-2 py-0.5 font-semibold text-emerald-700">
                        Sudah Tayang: {data.summary.posted}
                    </span>
                    <span className="rounded-md border border-sky-200 bg-sky-50 px-2 py-0.5 font-semibold text-sky-700">
                        Terjadwal: {data.summary.scheduled}
                    </span>
                    <span className="rounded-md border border-emerald-200 bg-emerald-50 px-2 py-0.5 font-semibold text-emerald-800">
                        Disetujui: {data.summary.approved}
                    </span>
                    <span className="rounded-md border border-amber-200 bg-amber-50 px-2 py-0.5 font-semibold text-amber-800">
                        Revisi: {data.summary.need_revision}
                    </span>
                    {data.logs[0] ? (
                        <button
                            type="button"
                            onClick={() => setTab("log")}
                            className="inline-flex min-w-0 items-center gap-1 font-medium text-navy hover:underline sm:ml-auto"
                        >
                            <History className="h-3.5 w-3.5 shrink-0" />
                            <span className="truncate">
                                Terakhir: {data.logs[0].actor},{" "}
                                {data.logs[0].at ?? "-"}
                            </span>
                        </button>
                    ) : null}
                </div>
            </div>

            {/* Area isi utama */}
            <div className="min-h-0 flex-1 overflow-y-auto p-3 sm:p-4">
                {tab === "calendar" ? (
                    <div className="space-y-4">
                        {/* Grid Kalender Bulanan */}
                        <div className="rounded-xl border border-border-subtle bg-surface">
                            <div className="flex items-center justify-between border-b border-border-subtle px-3 py-2">
                                <div className="flex items-center gap-1.5">
                                    <CalendarDays className="h-4 w-4 text-navy" />
                                    <span className="text-xs font-bold text-text-primary">
                                        Kalender Posting —{" "}
                                        {(() => {
                                            const [yy, mm] = gridMonth
                                                .split("-")
                                                .map(Number);
                                            const names = [
                                                "Januari",
                                                "Februari",
                                                "Maret",
                                                "April",
                                                "Mei",
                                                "Juni",
                                                "Juli",
                                                "Agustus",
                                                "September",
                                                "Oktober",
                                                "November",
                                                "Desember",
                                            ];
                                            return mm >= 1 && mm <= 12 && yy
                                                ? `${names[mm - 1]} ${yy}`
                                                : gridMonth;
                                        })()}
                                    </span>
                                </div>
                                <div className="flex items-center gap-1">
                                    <button
                                        type="button"
                                        onClick={() => {
                                            const nextYm = shiftYm(gridMonth, -1);
                                            setGridMonth(nextYm);
                                            if (data.filters.month !== "all") {
                                                applyFilter({ cp_month: nextYm });
                                            }
                                        }}
                                        className="rounded-lg border border-border-subtle p-1 text-text-muted hover:bg-surface-muted hover:text-text-primary"
                                        aria-label="Bulan sebelumnya"
                                    >
                                        <ChevronLeft className="h-4 w-4" />
                                    </button>
                                    <button
                                        type="button"
                                        onClick={() => {
                                            const nextYm = shiftYm(gridMonth, 1);
                                            setGridMonth(nextYm);
                                            if (data.filters.month !== "all") {
                                                applyFilter({ cp_month: nextYm });
                                            }
                                        }}
                                        className="rounded-lg border border-border-subtle p-1 text-text-muted hover:bg-surface-muted hover:text-text-primary"
                                        aria-label="Bulan berikutnya"
                                    >
                                        <ChevronRight className="h-4 w-4" />
                                    </button>
                                </div>
                            </div>

                            <div className="hidden overflow-x-auto md:block">
                                <div className="grid min-w-[680px] grid-cols-7 border-b border-border-subtle bg-surface-muted/60 text-center text-[11px] font-bold text-text-muted">
                                    {DAY_HEADERS.map((d) => (
                                        <div key={d} className="py-1.5">
                                            {d}
                                        </div>
                                    ))}
                                </div>
                                <div className="grid min-w-[680px] grid-cols-7 divide-x divide-y divide-border-subtle">
                                    {monthCells.map((cell) => {
                                        const list = byDate[cell.date] ?? [];
                                        const isToday =
                                            cell.date === data.today;

                                        return (
                                            <div
                                                key={cell.date}
                                                className={`min-h-[82px] min-w-0 ${notApp ? "p-0.5 md:p-1.5" : "p-1.5"} ${
                                                    cell.inMonth
                                                        ? "bg-surface"
                                                        : "bg-surface-muted/35 opacity-60"
                                                }`}
                                            >
                                                <div
                                                    className={`mb-1 flex items-center justify-between ${
                                                        notApp
                                                            ? "relative h-9 px-0.5"
                                                            : ""
                                                    }`}
                                                >
                                                    <span
                                                        className={`inline-flex h-5 min-w-5 items-center justify-center rounded-full px-1 text-[10px] font-bold ${
                                                            isToday
                                                                ? "bg-navy text-white"
                                                                : "text-text-muted"
                                                        }`}
                                                    >
                                                        {cell.day}
                                                    </span>
                                                    {data.can_edit &&
                                                    cell.inMonth ? (
                                                        <button
                                                            type="button"
                                                            onClick={() =>
                                                                setEditorDraft({
                                                                    ...EMPTY_DRAFT,
                                                                    post_date:
                                                                        cell.date,
                                                                })
                                                            }
                                                            title={`Tambah jadwal tanggal ${cell.date}`}
                                                            aria-label={`Tambah jadwal tanggal ${cell.date}`}
                                                            className={`rounded text-text-muted hover:text-navy ${
                                                                notApp
                                                                    ? "absolute inset-0 flex items-center justify-end pr-1"
                                                                    : "p-0.5 hover:bg-surface-muted"
                                                            }`}
                                                        >
                                                            <Plus className="h-3 w-3" />
                                                        </button>
                                                    ) : null}
                                                </div>
                                                <div className="space-y-1">
                                                    {list
                                                        .slice(0, 3)
                                                        .map((it) => (
                                                            <button
                                                                key={it.id}
                                                                type="button"
                                                                onClick={() =>
                                                                    setSelectedItem(
                                                                        it,
                                                                    )
                                                                }
                                                                className={`flex w-full items-center gap-1 rounded border text-left text-[10px] font-semibold transition hover:opacity-85 ${
                                                                    notApp
                                                                        ? "px-0.5 py-1.5"
                                                                        : "px-1.5 py-0.5"
                                                                } ${
                                                                    statusStyle(it) ??
                                                                    "border-border-subtle bg-surface-muted text-text-primary"
                                                                }`}
                                                                title={`${it.creator_name ?? ""} — ${it.title}${it.post_time ? ` · Jam ${it.post_time} WIB` : ""}`}
                                                            >
                                                                <span className="min-w-0 flex-1 truncate">
                                                                    {it.post_time ? (
                                                                        <span className="mr-1 font-bold tabular-nums opacity-85">
                                                                            {
                                                                                it.post_time
                                                                            }
                                                                        </span>
                                                                    ) : null}
                                                                    {it.creator_name
                                                                        ? `${it.creator_name}: `
                                                                        : ""}
                                                                    {it.title}
                                                                </span>
                                                            </button>
                                                        ))}
                                                    {list.length > 3 ? (
                                                        <span className="block text-center text-[10px] font-semibold text-text-muted">
                                                            +{list.length - 3}{" "}
                                                            lainnya
                                                        </span>
                                                    ) : null}
                                                </div>
                                            </div>
                                        );
                                    })}
                                </div>
                            </div>
                        </div>

                        {/* Kartu Mobile Kalender Posting (< md) */}
                        <div className="space-y-2.5 md:hidden">
                            {data.items.length === 0 ? (
                                <div className="rounded-xl border border-border-subtle bg-surface p-6 text-center text-xs text-text-muted">
                                    Belum ada jadwal konten yang cocok.
                                    {data.can_edit
                                        ? ' Klik "+ Buat Jadwal" atau "Impor Excel" untuk mengisi.'
                                        : ""}
                                </div>
                            ) : (
                                data.items.map((it) => (
                                    <div
                                        key={it.id}
                                        onClick={() => setSelectedItem(it)}
                                        role="button"
                                        tabIndex={0}
                                        onKeyDown={(e) => {
                                            if (
                                                e.key === "Enter" ||
                                                e.key === " "
                                            ) {
                                                e.preventDefault();
                                                setSelectedItem(it);
                                            }
                                        }}
                                        className="cursor-pointer rounded-xl border border-border-subtle bg-surface p-3 text-xs transition hover:border-navy/40"
                                    >
                                        <div className="flex items-start justify-between gap-2">
                                            <div className="min-w-0">
                                                <p className="text-[11px] font-semibold text-navy">
                                                    {formatDateId(it.post_date)}
                                                    {it.post_time
                                                        ? ` · ${it.post_time} WIB`
                                                        : ""}{" "}
                                                    · {it.hari} ·{" "}
                                                    {it.creator_name ?? "-"}
                                                </p>
                                                <p className="mt-0.5 line-clamp-2 font-semibold text-text-primary">
                                                    {it.title}
                                                </p>
                                            </div>
                                            <span
                                                className={`shrink-0 rounded-full border px-2 py-0.5 text-[10px] font-bold ${
                                                    statusStyle(it) ??
                                                    "border-border-subtle bg-surface-muted text-text-primary"
                                                }`}
                                            >
                                                {statusText(it)}
                                            </span>
                                        </div>
                                        {it.products.length > 0 && (
                                            <div className="mt-1.5 flex flex-wrap gap-1">
                                                {it.products.map((p) => (
                                                    <span
                                                        key={p}
                                                        className="rounded bg-indigo-50 px-1.5 py-0.5 text-[10px] font-bold text-indigo-800"
                                                    >
                                                        {p}
                                                    </span>
                                                ))}
                                            </div>
                                        )}
                                        <div className="mt-2 flex flex-wrap items-center justify-between gap-2 text-[11px] text-text-muted">
                                            <span>
                                                {it.platforms.join(", ") || "-"}
                                            </span>
                                            <div
                                                className="flex items-center gap-2.5"
                                                onClick={(e) =>
                                                    e.stopPropagation()
                                                }
                                            >
                                                {it.video_link ? (
                                                    <a
                                                        href={it.video_link}
                                                        target="_blank"
                                                        rel="noreferrer"
                                                        className="font-semibold text-navy underline"
                                                    >
                                                        Video
                                                    </a>
                                                ) : null}
                                                {it.post_link ? (
                                                    <a
                                                        href={it.post_link}
                                                        target="_blank"
                                                        rel="noreferrer"
                                                        className="font-semibold text-emerald-700 underline"
                                                    >
                                                        Post
                                                    </a>
                                                ) : null}
                                                <AnalysisBadge
                                                    analysis={it.analysis}
                                                />
                                            </div>
                                        </div>
                                        {it.note ? (
                                            <p className="mt-1.5 line-clamp-2 text-[11px] text-text-muted">
                                                {it.note}
                                            </p>
                                        ) : null}
                                        <div
                                            className="mt-2 flex flex-wrap items-center justify-between gap-2 border-t border-border-subtle/70 pt-2 text-[11px] text-text-muted"
                                            onClick={(e) => e.stopPropagation()}
                                        >
                                            <span className="min-w-0 truncate">
                                                Input:{" "}
                                                <b className="font-medium text-text-primary">
                                                    {it.created_by_name ??
                                                        "Impor Excel"}
                                                </b>
                                                {it.updated_by_name &&
                                                it.updated_by_name !==
                                                    it.created_by_name
                                                    ? ` · Edit: ${it.updated_by_name}`
                                                    : ""}
                                            </span>
                                            <RecordHistoryButton
                                                type="rencana-konten"
                                                id={it.id}
                                                label="Riwayat"
                                            />
                                        </div>
                                    </div>
                                ))
                            )}
                        </div>

                        {/* Tabel Kalender Posting (Format Sheet1) */}
                        <div className="hidden overflow-x-auto rounded-xl border border-border-subtle bg-surface md:block">
                            <table className="w-full min-w-[780px] border-collapse text-left text-xs">
                                <thead className="bg-surface-muted/70 text-[11px] font-bold text-text-muted uppercase">
                                    <tr>
                                        <th className="px-3 py-2">Tanggal</th>
                                        <th className="px-2 py-2">Hari</th>
                                        <th className="px-3 py-2">Creator</th>
                                        <th className="px-3 py-2">Konten</th>
                                        <th className="px-2 py-2">Product</th>
                                        <th className="px-3 py-2">Platform</th>
                                        <th className="px-2 py-2">Tautan</th>
                                        <th className="px-3 py-2">Status</th>
                                        <th className="px-3 py-2">
                                            Diinput oleh
                                        </th>
                                        <th className="px-3 py-2">Note</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-border-subtle">
                                    {data.items.length === 0 ? (
                                        <tr>
                                            <td
                                                colSpan={10}
                                                className="px-4 py-8 text-center text-xs text-text-muted"
                                            >
                                                Belum ada jadwal konten yang
                                                cocok.
                                                {data.can_edit
                                                    ? ' Klik "+ Buat Jadwal" atau "Impor Excel" untuk mengisi.'
                                                    : ""}
                                            </td>
                                        </tr>
                                    ) : (
                                        data.items.map((it) => (
                                            <tr
                                                key={it.id}
                                                onClick={() =>
                                                    setSelectedItem(it)
                                                }
                                                className="cursor-pointer hover:bg-surface-muted/50"
                                            >
                                                <td className="px-3 py-2 font-medium whitespace-nowrap text-text-primary tabular-nums">
                                                    <div>
                                                        {formatDateId(
                                                            it.post_date,
                                                        )}
                                                    </div>
                                                    {it.post_time ? (
                                                        <span className="mt-0.5 inline-flex items-center gap-0.5 rounded bg-navy/10 px-1.5 py-0.5 text-[10px] font-semibold text-navy">
                                                            <Clock className="h-2.5 w-2.5" />
                                                            {it.post_time} WIB
                                                        </span>
                                                    ) : null}
                                                </td>
                                                <td className="px-2 py-2 whitespace-nowrap text-text-muted">
                                                    {it.hari}
                                                </td>
                                                <td className="px-3 py-2 font-semibold whitespace-nowrap text-navy">
                                                    {it.creator_name ?? "-"}
                                                </td>
                                                <td className="max-w-[240px] px-3 py-2 font-medium text-text-primary">
                                                    <p className="line-clamp-2">
                                                        {it.title}
                                                    </p>
                                                </td>
                                                <td className="px-2 py-2">
                                                    <div className="flex flex-wrap gap-1">
                                                        {it.products.map(
                                                            (p) => (
                                                                <span
                                                                    key={p}
                                                                    className="rounded bg-indigo-50 px-1.5 py-0.5 text-[10px] font-bold text-indigo-800"
                                                                >
                                                                    {p}
                                                                </span>
                                                            ),
                                                        )}
                                                    </div>
                                                </td>
                                                <td className="px-3 py-2 text-[11px] text-text-muted">
                                                    {it.platforms.join(", ") ||
                                                        "-"}
                                                </td>
                                                <td
                                                    className="px-2 py-2 whitespace-nowrap"
                                                    onClick={(e) =>
                                                        e.stopPropagation()
                                                    }
                                                >
                                                    <div className="flex gap-1.5">
                                                        {it.video_link ? (
                                                            <a
                                                                href={
                                                                    it.video_link
                                                                }
                                                                target="_blank"
                                                                rel="noreferrer"
                                                                className="text-[11px] font-semibold text-navy underline"
                                                            >
                                                                Video
                                                            </a>
                                                        ) : null}
                                                        {it.post_link ? (
                                                            <a
                                                                href={
                                                                    it.post_link
                                                                }
                                                                target="_blank"
                                                                rel="noreferrer"
                                                                className="text-[11px] font-semibold text-emerald-700 underline"
                                                            >
                                                                Post
                                                            </a>
                                                        ) : null}
                                                        <AnalysisBadge
                                                            analysis={
                                                                it.analysis
                                                            }
                                                        />
                                                        {!it.video_link &&
                                                        !it.post_link
                                                            ? "-"
                                                            : null}
                                                    </div>
                                                </td>
                                                <td className="px-3 py-2 whitespace-nowrap">
                                                    <span
                                                        className={`inline-block rounded-full border px-2 py-0.5 text-[10px] font-bold ${
                                                            statusStyle(it) ??
                                                            "border-border-subtle bg-surface-muted text-text-primary"
                                                        }`}
                                                    >
                                                        {statusText(it)}
                                                    </span>
                                                </td>
                                                <td
                                                    className="px-3 py-2 whitespace-nowrap"
                                                    onClick={(e) =>
                                                        e.stopPropagation()
                                                    }
                                                >
                                                    <div className="flex items-center gap-2">
                                                        <div className="min-w-0 text-[11px]">
                                                            <p className="font-semibold text-text-primary">
                                                                {it.created_by_name ??
                                                                    "Impor Excel"}
                                                            </p>
                                                            <p className="text-[10px] text-text-muted">
                                                                {it.updated_by_name &&
                                                                it.updated_by_name !==
                                                                    it.created_by_name
                                                                    ? `Edit: ${it.updated_by_name}`
                                                                    : (it.updated_at ??
                                                                      it.created_at ??
                                                                      "")}
                                                            </p>
                                                        </div>
                                                        <RecordHistoryButton
                                                            type="rencana-konten"
                                                            id={it.id}
                                                            label="Riwayat"
                                                        />
                                                    </div>
                                                </td>
                                                <td className="max-w-[160px] truncate px-3 py-2 text-[11px] text-text-muted">
                                                    {it.note ?? "-"}
                                                </td>
                                            </tr>
                                        ))
                                    )}
                                </tbody>
                            </table>
                        </div>
                    </div>
                ) : tab === "planner" ? (
                    <div className="space-y-3">
                        {data.items.length === 0 ? (
                            <div className="rounded-xl border border-dashed border-border-subtle p-8 text-center text-xs text-text-muted">
                                Belum ada brief Content Planner yang sesuai
                                filter.
                            </div>
                        ) : (
                            data.items.map((it) => (
                                <article
                                    key={it.id}
                                    onClick={() => setSelectedItem(it)}
                                    className="cursor-pointer space-y-2 rounded-xl border border-border-subtle bg-surface p-3.5 transition hover:border-navy/40"
                                >
                                    <div className="flex flex-wrap items-start justify-between gap-2">
                                        <div className="min-w-0">
                                            <div className="flex flex-wrap items-center gap-1.5 text-[11px]">
                                                <span className="font-bold text-navy">
                                                    {it.creator_name ??
                                                        "PLANNER"}
                                                </span>
                                                <span className="text-text-muted">
                                                    · Post:{" "}
                                                    {formatDateId(it.post_date)}
                                                    {it.work_date
                                                        ? ` · Kerjakan: ${formatDateId(it.work_date)}`
                                                        : ""}
                                                </span>
                                                <span className="rounded bg-surface-muted px-1.5 py-0.5 font-semibold text-text-primary">
                                                    {it.content_type}
                                                </span>
                                            </div>
                                            <h4 className="mt-1 text-sm font-bold text-text-primary">
                                                {it.title}
                                            </h4>
                                        </div>

                                        <div className="flex flex-wrap items-center gap-1.5">
                                            {it.approval_status ? (
                                                <span
                                                    className={`rounded-full border px-2 py-0.5 text-[10px] font-bold ${
                                                        APPROVAL_STYLE[
                                                            it.approval_status
                                                        ] ??
                                                        "border-border-subtle"
                                                    }`}
                                                >
                                                    {it.approval_status}
                                                </span>
                                            ) : null}
                                            <span
                                                className={`rounded-full border px-2 py-0.5 text-[10px] font-bold ${
                                                    statusStyle(it) ??
                                                    "border-border-subtle"
                                                }`}
                                            >
                                                {statusText(it)}
                                            </span>
                                        </div>
                                    </div>

                                    <div className="flex flex-wrap gap-1.5">
                                        {it.content_pillars.map((p) => (
                                            <span
                                                key={p}
                                                className="rounded bg-amber-50 px-1.5 py-0.5 text-[10px] font-semibold text-amber-800"
                                            >
                                                {p}
                                            </span>
                                        ))}
                                        {it.products.map((p) => (
                                            <span
                                                key={p}
                                                className="rounded bg-indigo-50 px-1.5 py-0.5 text-[10px] font-semibold text-indigo-800"
                                            >
                                                {p}
                                            </span>
                                        ))}
                                        {it.platforms.map((p) => (
                                            <span
                                                key={p}
                                                className="rounded bg-slate-100 px-1.5 py-0.5 text-[10px] font-semibold text-slate-700"
                                            >
                                                {p}
                                            </span>
                                        ))}
                                    </div>

                                    {(it.hook || it.key_message || it.cta) && (
                                        <div className="grid grid-cols-1 gap-2 rounded-lg bg-surface-muted/40 p-2.5 text-xs sm:grid-cols-3">
                                            <div>
                                                <span className="font-bold text-text-muted">
                                                    Hook:{" "}
                                                </span>
                                                <span className="text-text-primary">
                                                    {it.hook ?? "-"}
                                                </span>
                                            </div>
                                            <div>
                                                <span className="font-bold text-text-muted">
                                                    Key Message:{" "}
                                                </span>
                                                <span className="text-text-primary">
                                                    {it.key_message ?? "-"}
                                                </span>
                                            </div>
                                            <div>
                                                <span className="font-bold text-text-muted">
                                                    CTA:{" "}
                                                </span>
                                                <span className="text-text-primary">
                                                    {it.cta ?? "-"}
                                                </span>
                                            </div>
                                        </div>
                                    )}

                                    {it.revision_notes ? (
                                        <p className="rounded-lg border border-amber-200 bg-amber-50 px-2.5 py-1.5 text-[11px] font-medium text-amber-900">
                                            Revisi: {it.revision_notes}
                                        </p>
                                    ) : null}

                                    <div
                                        className="flex flex-wrap items-center justify-between gap-2 border-t border-border-subtle/70 pt-2 text-[11px] text-text-muted"
                                        onClick={(e) => e.stopPropagation()}
                                    >
                                        <span>
                                            Diinput oleh:{" "}
                                            <b className="font-medium text-text-primary">
                                                {it.created_by_name ??
                                                    "Impor Excel"}
                                            </b>
                                            {it.updated_by_name &&
                                            it.updated_by_name !==
                                                it.created_by_name
                                                ? ` · Diubah oleh: ${it.updated_by_name}`
                                                : ""}
                                            {it.updated_at
                                                ? ` · ${it.updated_at}`
                                                : ""}
                                        </span>
                                        <RecordHistoryButton
                                            type="rencana-konten"
                                            id={it.id}
                                            label="Riwayat"
                                        />
                                    </div>
                                </article>
                            ))
                        )}
                    </div>
                ) : tab === "recap" ? (
                    <div className="grid grid-cols-1 gap-4 lg:grid-cols-3">
                        <div className="rounded-xl border border-border-subtle bg-surface lg:col-span-2">
                            <div className="border-b border-border-subtle px-3.5 py-2.5">
                                <p className="flex items-center gap-1.5 text-xs font-bold text-text-primary uppercase">
                                    <Sparkles className="h-3.5 w-3.5 text-navy" />
                                    Postingan Konten Creator (Rekap Otomatis)
                                </p>
                            </div>
                            <div className="divide-y divide-border-subtle md:hidden">
                                {data.creator_recap.map((r) => (
                                    <div key={r.creator} className="p-3 text-xs">
                                        <div className="flex items-center justify-between gap-2">
                                            <span className="font-bold text-text-primary">
                                                {r.creator}
                                            </span>
                                            <span className="font-bold text-text-primary tabular-nums">
                                                Total {r.total}
                                            </span>
                                        </div>
                                        <div className="mt-1.5 grid grid-cols-2 gap-1.5 text-[11px] tabular-nums sm:grid-cols-4">
                                            <span className="rounded bg-emerald-50 px-1.5 py-0.5 text-center font-semibold text-emerald-700">
                                                Done {r.done_post}
                                            </span>
                                            <span className="rounded bg-sky-50 px-1.5 py-0.5 text-center font-semibold text-sky-700">
                                                Draft {r.draft_post}
                                            </span>
                                            <span className="rounded bg-surface-muted px-1.5 py-0.5 text-center text-text-primary">
                                                Appr {r.approved}
                                            </span>
                                            <span className="rounded bg-amber-50 px-1.5 py-0.5 text-center font-semibold text-amber-700">
                                                Rev {r.need_revision}
                                            </span>
                                        </div>
                                    </div>
                                ))}
                            </div>
                            <div className="hidden overflow-x-auto md:block">
                            <table className="w-full border-collapse text-left text-xs">
                                <thead className="bg-surface-muted/70 text-[11px] font-bold text-text-muted uppercase">
                                    <tr>
                                        <th className="px-3.5 py-2">Creator</th>
                                        <th className="px-3 py-2 text-right">
                                            Done Post
                                        </th>
                                        <th className="px-3 py-2 text-right">
                                            Draft / Scheduled
                                        </th>
                                        <th className="px-3 py-2 text-right">
                                            Approved
                                        </th>
                                        <th className="px-3 py-2 text-right">
                                            Butuh Revisi
                                        </th>
                                        <th className="px-3.5 py-2 text-right">
                                            Total
                                        </th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-border-subtle">
                                    {data.creator_recap.map((r) => (
                                        <tr key={r.creator}>
                                            <td className="px-3.5 py-2.5 font-bold text-text-primary">
                                                {r.creator}
                                            </td>
                                            <td className="px-3 py-2.5 text-right font-semibold text-emerald-700 tabular-nums">
                                                {r.done_post}
                                            </td>
                                            <td className="px-3 py-2.5 text-right font-semibold text-sky-700 tabular-nums">
                                                {r.draft_post}
                                            </td>
                                            <td className="px-3 py-2.5 text-right text-text-primary tabular-nums">
                                                {r.approved}
                                            </td>
                                            <td className="px-3 py-2.5 text-right font-semibold text-amber-700 tabular-nums">
                                                {r.need_revision}
                                            </td>
                                            <td className="px-3.5 py-2.5 text-right font-bold text-text-primary tabular-nums">
                                                {r.total}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                            </div>
                        </div>

                        <div className="rounded-xl border border-border-subtle bg-surface p-3.5">
                            <p className="flex items-center gap-1.5 text-xs font-bold text-text-primary uppercase">
                                <Users className="h-3.5 w-3.5 text-navy" />
                                Pemegang Izin Kelola Jadwal Konten
                            </p>
                            <p className="mt-1 text-[11px] text-text-muted">
                                Semua karyawan di NOT bisa melihat seluruh
                                jadwal ini, tetapi hanya nama di bawah yang
                                dapat menambah, mengubah, menyetujui, atau
                                mengimpor jadwal:
                            </p>
                            <ul className="mt-2.5 space-y-1.5">
                                {data.editors.map((ed) => (
                                    <li
                                        key={ed.id}
                                        className="flex items-center justify-between rounded-lg border border-border-subtle px-2.5 py-1.5 text-xs"
                                    >
                                        <span className="font-semibold text-text-primary">
                                            {ed.name}
                                        </span>
                                        <span className="rounded bg-surface-muted px-2 py-0.5 text-[10px] font-semibold text-text-muted">
                                            {ed.is_owner
                                                ? "Owner"
                                                : "Izin Admin"}
                                        </span>
                                    </li>
                                ))}
                            </ul>
                        </div>
                    </div>
                ) : (
                    <div className="space-y-2">
                        {data.logs.length === 0 ? (
                            <p className="py-8 text-center text-xs text-text-muted">
                                Belum ada riwayat perubahan jadwal konten.
                            </p>
                        ) : (
                            data.logs.map((l) => (
                                <div
                                    key={l.id}
                                    className="flex items-start justify-between gap-2 rounded-xl border border-border-subtle bg-surface px-3 py-2 text-xs"
                                >
                                    <div className="min-w-0">
                                        <p className="font-semibold text-text-primary">
                                            <ClipboardList className="mr-1 inline h-3.5 w-3.5 text-navy" />
                                            {l.summary}
                                        </p>
                                        <p className="mt-0.5 text-[11px] text-text-muted">
                                            Oleh {l.actor}
                                            {l.affected_date
                                                ? ` · Tanggal ${formatDateId(l.affected_date)}`
                                                : ""}
                                        </p>
                                    </div>
                                    <span className="shrink-0 text-[11px] text-text-muted">
                                        {l.at ?? ""}
                                    </span>
                                </div>
                            ))
                        )}
                    </div>
                )}
            </div>

            {selectedItem ? (
                <DetailModal
                    item={selectedItem}
                    canEdit={data.can_edit}
                    onEdit={() => openEdit(selectedItem)}
                    onClose={() => setSelectedItem(null)}
                />
            ) : null}

            {editorDraft && data.can_edit ? (
                <ItemEditorModal
                    draft={editorDraft}
                    options={data.options}
                    onClose={() => setEditorDraft(null)}
                />
            ) : null}

            {importOpen && data.can_edit ? (
                <ImportExcelModal onClose={() => setImportOpen(false)} />
            ) : null}
        </div>
    );
}
