import {
    AlertTriangle,
    BarChart3,
    CheckCircle2,
    ChevronDown,
    Circle,
    Gauge,
    Info,
    Lightbulb,
    Loader2,
    MinusCircle,
    PenLine,
    RotateCcw,
    SearchCheck,
    ShieldCheck,
    XCircle,
} from "lucide-react";
import { useState } from "react";
import type { ComponentType, ReactNode } from "react";

import { RolePersonAvatar } from "@/components/owner-note-widgets";

import { AgentPortrait } from "./agent-avatars";
import type { AvatarSize } from "./agent-avatars";

export type AgentKey = "raka" | "cleo" | "nara" | "tara" | "ari";
/** "not" adalah langkah terakhir: hasil masuk ke NOT untuk penerima pilihan. */
export type NodeKey = AgentKey | "not";

export const AGENT_ORDER: AgentKey[] = ["raka", "cleo", "nara", "tara", "ari"];

/** Kalimat saat agent sedang bekerja, untuk layar yang menunggu. */
export const WORKING_TEXT: Record<AgentKey, string> = {
    raka: "Raka sedang mencari ide dari brief, penjualan, stok, dan konten yang ramai ditonton.",
    cleo: "Cleo sedang memeriksa setiap klaim dengan data resmi produk.",
    nara: "Nara sedang menulis skrip dari ide yang lolos.",
    tara: "Tara sedang menilai kualitas skrip.",
    ari: "Ari sedang melakukan audit akhir.",
};

export type Agent = {
    key: AgentKey;
    name: string;
    role: string;
    question: string;
    does: string;
    pass: string;
};

export type NodeState =
    | "done"
    | "returned"
    | "running"
    | "failed"
    | "waiting"
    | "skipped"
    | "review"
    | "idle";

/** Orang di NOT yang menerima hasil. Kosong berarti Semua Staf. */
export type Recipient = {
    id: number | null;
    name: string;
    avatar_url: string | null;
    avatar_preset: string | null;
    variant: "owner" | "karyawan" | "team";
};

export type TimelineNode = {
    key: NodeKey;
    name: string;
    state: NodeState;
    summary: string | null;
    attempts: number;
    person?: Recipient;
};

export type StatusTone = "info" | "neutral" | "warning" | "danger" | "success";

export type JobSummary = {
    id: number;
    title: string;
    mode?: "ide" | "video";
    video_name?: string | null;
    video_size?: number | null;
    video_url?: string | null;
    status: string;
    status_label: string;
    status_tone: StatusTone;
    status_message: string | null;
    product: string | null;
    goal: string | null;
    platform: string | null;
    target_agent: AgentKey;
    next_agent: AgentKey | null;
    creator: string | null;
    recipient: Recipient;
    created_at: string | null;
    updated_at: string | null;
    flags: { klaim_perlu_cek: number; temuan_sedang: number };
    timeline: TimelineNode[];
    /** Jumlah skrip siap produksi di Studio Editor AI; 0 bila belum terkirim. */
    konten_count?: number;
    produksi?: Record<string, ProductionState>;
};

export type Idea = {
    id: string;
    judul: string;
    angle: string;
    target_audiens: string;
    format: string;
    hook: string;
    klaim_utama: string[];
    alasan_data: string;
};

export type ClaimStatus = "valid" | "perlu_cek" | "ditolak";

export type Claim = {
    ide_id: string;
    klaim: string;
    status: ClaimStatus;
    alasan: string;
    sumber: string;
};

export type Scene = {
    waktu: string;
    visual: string;
    naskah: string;
    teks_layar: string;
};

export type Konten = {
    ide_id: string;
    judul: string;
    platform: string;
    durasi_detik: number;
    hook: string;
    adegan: Scene[];
    cta: string;
    caption: string;
    hashtag: string[];
    klaim_dipakai: string[];
};

export type Finding = {
    ide_id: string;
    tingkat: "tinggi" | "sedang" | "rendah";
    bagian: string;
    temuan: string;
    saran: string;
    oleh?: string;
};

export type ConversionVideoAudit = {
    tujuan_tindakan: string;
    skor_kesiapan_konversi: number;
    evaluasi_cta_dan_alur: string;
    rekomendasi_kpi_konversi: string[];
};

export type ConversionEvalRow = {
    key: string;
    kpi: string;
    hasil: string;
    target: string;
    evaluasi: string;
    tone: "ok" | "warn" | "neutral";
    rumus: string;
};

export type KpiConversionSummary = {
    inputs: {
        impressions: number | null;
        link_clicks: number | null;
        landing_page_views: number | null;
        conversions: number | null;
        ad_spend: number | null;
        revenue: number | null;
    };
    targets: {
        target_link_clicks: number;
        target_conversions: number;
        target_cvr: number;
        target_cpa: number;
        target_roas: number;
    };
    metrics: {
        cvr: number | null;
        cpa: number | null;
        roas: number | null;
        ctr: number | null;
    };
    rows: ConversionEvalRow[];
    summary_text: string;
};

export type VideoAnalysis = {
    ringkasan_isi: string;
    skor_awal: number;
    hook_3_detik: string;
    kualitas_produksi: string;
    kekuatan: string[];
    kelemahan: string[];
    saran_perbaikan: string[];
    klaim_terdeteksi: string[];
    evaluasi_konversi?: ConversionVideoAudit | null;
};

export type StepOutput = {
    ringkasan?: string;
    analisis_video?: VideoAnalysis;
    ide?: Idea[];
    klaim?: Claim[];
    ide_lolos?: string[];
    ide_dibuang?: Array<{ ide_id: string; judul: string; alasan: string }>;
    tanpa_data_resmi?: boolean;
    riset?: string;
    konten?: Konten[];
    skor?: number;
    batas?: number;
    per_konten?: Array<{
        ide_id: string;
        skor: number;
        kekuatan: string[];
        masalah: Array<{ bagian: string; masalah: string; saran: string }>;
    }>;
    lolos?: boolean;
    temuan?: Finding[];
    klaim_perlu_cek_dipakai?: string[];
    perlu_review_manusia?: boolean;
};

export type Step = {
    id: number;
    agent: AgentKey;
    round: number;
    attempt: number;
    status: "done" | "failed";
    passed: boolean | null;
    score: number | null;
    output: StepOutput | null;
    sources: Array<{ title: string; uri: string }>;
    feedback: string | null;
    model: string | null;
    tokens: number;
    duration_ms: number;
    error: string | null;
    created_at: string | null;
};

/** Tindakan manusia pada hasil yang perlu dicek. */
export type JobAction = {
    type: "revise" | "send";
    note: string;
    by: string;
    at: string;
};

export type ProductionState = {
    status: "diedit" | "dikirim";
    project_url?: string;
    plan_id?: number;
    by?: string;
    at?: string;
};

export type JobDetail = JobSummary & {
    brief: {
        produk: string | null;
        tujuan: string;
        platform: string;
        jumlah_konten: number;
        catatan: string;
        kpi_conversion?: KpiConversionSummary | null;
    };
    revision_count: number;
    max_revisions: number;
    human_revisions: number;
    ai_calls: number;
    max_calls: number;
    total_tokens: number;
    threshold: number;
    actions: JobAction[];
    task_id: number | null;
    finished_at: string | null;
    steps: Step[];
    can: {
        revise: boolean;
        send: boolean;
        continue: boolean;
        retry: boolean;
        stop: boolean;
        drive: boolean;
    };
};

/** Warna identitas tiap anggota tim. Selalu tampil bersama namanya. */
export const AGENT_STYLE: Record<
    AgentKey,
    { icon: ComponentType<{ className?: string }>; chip: string; ring: string }
> = {
    raka: {
        icon: Lightbulb,
        chip: "bg-sky-100 text-sky-800",
        ring: "ring-sky-300",
    },
    cleo: {
        icon: SearchCheck,
        chip: "bg-teal-100 text-teal-800",
        ring: "ring-teal-300",
    },
    nara: {
        icon: PenLine,
        chip: "bg-violet-100 text-violet-800",
        ring: "ring-violet-300",
    },
    tara: {
        icon: Gauge,
        chip: "bg-amber-100 text-amber-800",
        ring: "ring-amber-300",
    },
    ari: {
        icon: ShieldCheck,
        chip: "bg-emerald-100 text-emerald-800",
        ring: "ring-emerald-300",
    },
};

/** Avatar karakter agent AI, lengkap dengan lencana AI kecil. */
export function AgentAvatar({
    agent,
    size = "md",
    badge = true,
    title,
}: {
    agent: AgentKey;
    size?: AvatarSize;
    badge?: boolean;
    title?: string;
}) {
    return (
        <AgentPortrait agent={agent} size={size} badge={badge} title={title} />
    );
}

/** Avatar penerima di NOT: foto atau avatar pilihan, atau ikon tim untuk Semua Staf. */
export function RecipientAvatar({
    person,
    size = "sm",
}: {
    person: Recipient;
    size?: "xs" | "sm" | "md" | "lg";
}) {
    return (
        <RolePersonAvatar
            variant={person.variant}
            avatarUrl={person.avatar_url}
            preset={person.avatar_preset}
            size={size}
            title={person.name}
        />
    );
}

const TONE: Record<StatusTone, string> = {
    info: "border-sky-200 bg-sky-50 text-sky-800",
    neutral: "border-slate-200 bg-slate-100 text-slate-700",
    warning: "border-amber-200 bg-amber-50 text-amber-800",
    danger: "border-rose-200 bg-rose-50 text-rose-700",
    success: "border-emerald-200 bg-emerald-50 text-emerald-700",
};

export function StatusBadge({
    label,
    tone,
    pulse = false,
}: {
    label: string;
    tone: StatusTone;
    pulse?: boolean;
}) {
    return (
        <span
            className={`inline-flex items-center gap-1.5 rounded-md border px-2 py-0.5 text-[11.5px] font-medium whitespace-nowrap ${TONE[tone]}`}
        >
            {pulse ? (
                <span className="h-1.5 w-1.5 rounded-full bg-current" />
            ) : null}
            {label}
        </span>
    );
}

export const NODE_LABEL: Record<NodeState, string> = {
    done: "Selesai",
    returned: "Minta revisi",
    running: "Sedang bekerja",
    failed: "Gagal",
    waiting: "Menunggu giliran",
    skipped: "Tidak dijalankan",
    review: "Perlu dicek",
    idle: "Belum",
};

const NODE_ICON: Record<
    NodeState,
    { icon: ComponentType<{ className?: string }>; cls: string }
> = {
    done: { icon: CheckCircle2, cls: "text-emerald-600" },
    returned: { icon: RotateCcw, cls: "text-amber-600" },
    running: { icon: Loader2, cls: "animate-spin text-navy" },
    failed: { icon: XCircle, cls: "text-rose-600" },
    waiting: { icon: Circle, cls: "text-slate-300" },
    skipped: { icon: MinusCircle, cls: "text-slate-300" },
    review: { icon: AlertTriangle, cls: "text-amber-600" },
    idle: { icon: Circle, cls: "text-slate-300" },
};

export function NodeStateIcon({
    state,
    className = "h-4 w-4",
}: {
    state: NodeState;
    className?: string;
}) {
    const { icon: Icon, cls } = NODE_ICON[state];

    return <Icon className={`${className} shrink-0 ${cls}`} />;
}

/** Titik kecil per anggota tim untuk daftar pekerjaan. */
export function MiniTimeline({ nodes }: { nodes: TimelineNode[] }) {
    return (
        <ol className="flex items-center gap-1" aria-label="Progres tim">
            {nodes.map((n, i) => (
                <li
                    key={n.key}
                    className="flex items-center gap-1"
                    title={`${n.name}: ${NODE_LABEL[n.state]}`}
                >
                    <NodeStateIcon state={n.state} className="h-3.5 w-3.5" />
                    {i < nodes.length - 1 ? (
                        <span className="h-px w-2 bg-border-subtle" />
                    ) : null}
                </li>
            ))}
        </ol>
    );
}

/**
 * Timeline besar: satu kartu per agent, lalu kartu NOT untuk penerima hasil.
 * Di HP tersusun 3 kolom, di layar lebar berjajar 6.
 */
export function TeamTimeline({
    nodes,
    active,
    onSelect,
}: {
    nodes: TimelineNode[];
    active?: NodeKey | null;
    onSelect?: (key: NodeKey) => void;
}) {
    return (
        <ol className="grid grid-cols-2 gap-2 sm:grid-cols-3 @2xl:grid-cols-6">
            {nodes.map((n) => {
                const clickable =
                    onSelect !== undefined &&
                    n.key !== "not" &&
                    ["done", "returned", "failed"].includes(n.state);
                const isActive = active === n.key;
                const content = (
                    <>
                        <div className="flex items-center justify-between gap-1">
                            {n.key === "not" ? (
                                n.person ? (
                                    <RecipientAvatar
                                        person={n.person}
                                        size="sm"
                                    />
                                ) : null
                            ) : (
                                <AgentAvatar agent={n.key} size="sm" />
                            )}
                            <NodeStateIcon state={n.state} />
                        </div>
                        <p className="mt-1.5 truncate text-[13px] font-semibold text-text-primary">
                            {n.key === "not" ? `NOT · ${n.name}` : n.name}
                        </p>
                        <p
                            className={`truncate text-[11px] ${
                                n.state === "running" || n.state === "review"
                                    ? "font-semibold text-navy"
                                    : "text-text-muted"
                            }`}
                        >
                            {n.state === "done" && n.summary
                                ? n.summary
                                : n.key === "not" && n.state === "idle"
                                  ? "Tujuan hasil"
                                  : NODE_LABEL[n.state]}
                        </p>
                        {n.attempts > 1 ? (
                            <p className="text-[10px] font-semibold text-amber-700">
                                {n.attempts} kali dikerjakan
                            </p>
                        ) : null}
                    </>
                );
                const base = `relative block h-full w-full rounded-xl border p-2 text-left transition ${
                    n.state === "running"
                        ? "border-navy/40 bg-navy/[0.04] shadow-sm"
                        : n.state === "review"
                          ? "border-amber-300 bg-amber-50/60"
                          : n.key === "not" && n.state === "done"
                            ? "border-emerald-300 bg-emerald-50/60"
                            : n.state === "skipped" || n.state === "idle"
                              ? "border-dashed border-border-subtle bg-surface"
                              : "border-border-subtle bg-surface"
                } ${isActive ? "ring-2 ring-navy/40" : ""}`;

                return (
                    <li key={n.key} className="min-w-0">
                        {clickable ? (
                            <button
                                type="button"
                                onClick={() => onSelect?.(n.key)}
                                className={`${base} hover:border-navy/40`}
                                aria-pressed={isActive}
                            >
                                {content}
                            </button>
                        ) : (
                            <div className={base}>{content}</div>
                        )}
                    </li>
                );
            })}
        </ol>
    );
}

export function Callout({
    tone,
    icon,
    children,
}: {
    tone: StatusTone;
    icon?: ReactNode;
    children: ReactNode;
}) {
    return (
        <div
            className={`flex items-start gap-2 rounded-xl border px-3 py-2.5 text-[13px] leading-relaxed ${TONE[tone]}`}
        >
            {icon ? <span className="mt-0.5 shrink-0">{icon}</span> : null}
            <div className="min-w-0 flex-1">{children}</div>
        </div>
    );
}

export const timeAgo = (iso: string | null): string => {
    if (!iso) {
        return "-";
    }

    const diff = (Date.now() - new Date(iso).getTime()) / 1000;
    if (diff < 60) {
        return "baru saja";
    }
    if (diff < 3600) {
        return `${Math.floor(diff / 60)} menit lalu`;
    }
    if (diff < 86400) {
        return `${Math.floor(diff / 3600)} jam lalu`;
    }

    return new Intl.DateTimeFormat("id-ID", {
        day: "numeric",
        month: "short",
        hour: "2-digit",
        minute: "2-digit",
    }).format(new Date(iso));
};

/** Ringkasan satu baris hasil agent, sama dengan ringkasan di server. */
export const stepSummary = (step: Step): string => {
    const out = step.output ?? {};

    switch (step.agent) {
        case "raka":
            return `${out.ide?.length ?? 0} ide`;
        case "cleo": {
            const claims = out.klaim ?? [];
            const parts = (
                [
                    ["valid", "valid"],
                    ["perlu_cek", "perlu cek"],
                    ["ditolak", "ditolak"],
                ] as const
            )
                .map(([status, label]) => {
                    const n = claims.filter((c) => c.status === status).length;

                    return n > 0 ? `${n} ${label}` : null;
                })
                .filter(Boolean);

            return parts.length > 0 ? parts.join(" · ") : "Tanpa klaim";
        }
        case "nara":
            return `${out.konten?.length ?? 0} skrip${step.attempt > 1 ? ` · versi ${step.attempt}` : ""}`;
        case "tara":
            return `Skor ${step.score ?? 0}`;
        case "ari":
            return step.passed ? "Lolos" : "Ada temuan";
    }
};

export const CONVERSION_CHARACTERISTICS = [
    "Fokus pada hasil tindakan (conversion) yang terukur",
    "Mengarah pada goals bisnis seperti pembelian, pendaftaran, atau pemesanan",
    "Diukur dari kinerja trafik, interaksi, hingga konversi",
    "Memerlukan optimasi konten, CTA, dan alur konversi (landing page / bio link)",
];

export const CONVERSION_GLOSSARY: Array<{
    istilah: string;
    arti: string;
    rumus?: string;
    contoh: string;
}> = [
    {
        istilah: "Link Clicks",
        arti: "Jumlah klik pada link di bio, caption, CTA, atau iklan.",
        contoh: "Link Clicks: 1.860 klik (target ≥ 1.500)",
    },
    {
        istilah: "Landing Page Views",
        arti: "Jumlah kunjungan ke halaman tujuan (landing page).",
        contoh: "Landing Page Views: 1.350 kunjungan",
    },
    {
        istilah: "Conversion",
        arti: "Jumlah tindakan sesuai tujuan (pembelian, registrasi, pemesanan).",
        contoh: "Conversion: 124 transaksi (target ≥ 100)",
    },
    {
        istilah: "Conversion Rate (CVR)",
        arti: "Persentase audiens yang melakukan conversion dari total link clicks.",
        rumus: "(Conversion ÷ Total Link Clicks) × 100%",
        contoh: "CVR: 6,7% (target ≥ 5,0%)",
    },
    {
        istilah: "Cost per Conversion (CPA)",
        arti: "Biaya rata-rata untuk mendapatkan 1 conversion.",
        rumus: "Total Biaya Iklan ÷ Conversion",
        contoh: "CPA: Rp 24.194 (target ≤ Rp 30.000)",
    },
    {
        istilah: "Return on Ad Spend (ROAS)",
        arti: "Perbandingan pendapatan yang dihasilkan dengan biaya iklan.",
        rumus: "Total Pendapatan ÷ Total Biaya Iklan",
        contoh: "ROAS: 3,9 (setiap Rp 1 biaya iklan menghasilkan Rp 3,9)",
    },
    {
        istilah: "Click-Through Rate (CTR)",
        arti: "Persentase klik link dari total tayangan (impressions).",
        rumus: "(Link Clicks ÷ Impressions) × 100%",
        contoh: "CTR: 1,3%",
    },
];

export function ConversionGuidePanel({
    compact = false,
}: {
    compact?: boolean;
}) {
    const [open, setOpen] = useState(false);

    return (
        <div className="rounded-xl border border-rose-200/80 bg-rose-50/40 p-3">
            <button
                type="button"
                onClick={() => setOpen((v) => !v)}
                className="flex w-full items-center justify-between gap-2 text-left"
            >
                <span className="flex items-center gap-1.5 text-xs font-semibold text-rose-900">
                    <Info className="h-3.5 w-3.5 shrink-0 text-rose-700" />
                    Panduan Evaluasi Objective: Conversion (Rumus &amp; KPI)
                </span>
                <ChevronDown
                    className={`h-4 w-4 shrink-0 text-rose-700 transition-transform ${open ? "rotate-180" : ""}`}
                />
            </button>
            {open ? (
                <div className="mt-2.5 space-y-2.5 text-[11px] leading-relaxed text-text-primary">
                    <div className="rounded-lg border border-rose-200/70 bg-surface p-2.5">
                        <p className="font-semibold text-rose-900">
                            Ciri Khas Objective Conversion
                        </p>
                        <ul className="mt-1 list-disc space-y-0.5 pl-4 text-text-muted">
                            {CONVERSION_CHARACTERISTICS.map((c) => (
                                <li key={c}>{c}</li>
                            ))}
                        </ul>
                    </div>
                    <div className="space-y-1.5">
                        {CONVERSION_GLOSSARY.map((item) => (
                            <div
                                key={item.istilah}
                                className="rounded-lg border border-border-subtle bg-surface px-2.5 py-2"
                            >
                                <div className="flex flex-wrap items-center justify-between gap-1">
                                    <span className="font-semibold text-text-primary">
                                        {item.istilah}
                                    </span>
                                    {item.rumus ? (
                                        <span className="rounded bg-rose-50 px-1.5 py-0.5 font-mono text-[10px] font-semibold text-rose-800">
                                            {item.rumus}
                                        </span>
                                    ) : null}
                                </div>
                                <p className="mt-0.5 text-text-muted">
                                    {item.arti}
                                </p>
                                {!compact ? (
                                    <p className="mt-0.5 text-[10px] font-medium text-text-primary">
                                        Contoh: {item.contoh}
                                    </p>
                                ) : null}
                            </div>
                        ))}
                    </div>
                </div>
            ) : null}
        </div>
    );
}

const EVAL_TONE: Record<"ok" | "warn" | "neutral", string> = {
    ok: "border-emerald-200 bg-emerald-50 text-emerald-700",
    warn: "border-amber-200 bg-amber-50 text-amber-800",
    neutral: "border-border-subtle bg-surface-muted text-text-muted",
};

export function ConversionEvaluationCard({
    data,
}: {
    data: KpiConversionSummary;
}) {
    return (
        <section className="space-y-3 rounded-[10px] border border-rose-200/80 bg-surface p-4 shadow-xs">
            <div className="flex flex-wrap items-start justify-between gap-2">
                <div>
                    <p className="inline-flex items-center gap-1.5 text-xs font-bold tracking-wide text-rose-800 uppercase">
                        <BarChart3 className="h-3.5 w-3.5" />
                        Evaluasi Social Media Objective: Conversion
                    </p>
                    <p className="mt-0.5 text-xs text-text-muted">
                        Dihitung otomatis sesuai rumus Link Clicks, Landing Page
                        Views, Conversion, CVR, CPA, ROAS, dan CTR.
                    </p>
                </div>
            </div>

            <div className="space-y-2 md:hidden">
                {data.rows.map((row) => (
                    <div
                        key={row.key}
                        className="rounded-xl border border-border-subtle bg-surface p-3 text-xs"
                    >
                        <div className="flex items-start justify-between gap-2">
                            <div className="min-w-0">
                                <p className="font-semibold text-text-primary">
                                    {row.kpi}
                                </p>
                                <p className="text-[10px] text-text-muted">
                                    {row.rumus}
                                </p>
                            </div>
                            <span
                                className={`inline-flex shrink-0 items-center gap-1 rounded-full border px-2 py-0.5 text-[11px] font-semibold ${EVAL_TONE[row.tone]}`}
                            >
                                {row.tone === "ok" ? (
                                    <CheckCircle2 className="h-3 w-3" />
                                ) : row.tone === "warn" ? (
                                    <AlertTriangle className="h-3 w-3" />
                                ) : null}
                                {row.evaluasi}
                            </span>
                        </div>
                        <div className="mt-2 flex items-center justify-between gap-2 border-t border-border-subtle/70 pt-2 tabular-nums">
                            <span className="font-semibold text-text-primary">
                                Hasil: {row.hasil}
                            </span>
                            <span className="text-text-muted">
                                Target: {row.target}
                            </span>
                        </div>
                    </div>
                ))}
            </div>

            <div className="hidden overflow-x-auto rounded-xl border border-border-subtle md:block">
                <table className="w-full min-w-[520px] border-collapse text-left text-xs">
                    <thead className="bg-surface-muted/70 text-[11px] font-semibold tracking-wide text-text-muted uppercase">
                        <tr>
                            <th className="px-3 py-2">KPI</th>
                            <th className="px-3 py-2">Hasil</th>
                            <th className="px-3 py-2">Target</th>
                            <th className="px-3 py-2">Evaluasi</th>
                        </tr>
                    </thead>
                    <tbody className="divide-y divide-border-subtle">
                        {data.rows.map((row) => (
                            <tr key={row.key} className="bg-surface">
                                <td className="px-3 py-2 align-top">
                                    <p className="font-semibold text-text-primary">
                                        {row.kpi}
                                    </p>
                                    <p className="text-[10px] text-text-muted">
                                        {row.rumus}
                                    </p>
                                </td>
                                <td className="px-3 py-2 font-semibold text-text-primary tabular-nums">
                                    {row.hasil}
                                </td>
                                <td className="px-3 py-2 text-text-muted tabular-nums">
                                    {row.target}
                                </td>
                                <td className="px-3 py-2">
                                    <span
                                        className={`inline-flex items-center gap-1 rounded-full border px-2 py-0.5 text-[11px] font-semibold ${EVAL_TONE[row.tone]}`}
                                    >
                                        {row.tone === "ok" ? (
                                            <CheckCircle2 className="h-3 w-3" />
                                        ) : row.tone === "warn" ? (
                                            <AlertTriangle className="h-3 w-3" />
                                        ) : null}
                                        {row.evaluasi}
                                    </span>
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>

            <ConversionGuidePanel />
        </section>
    );
}
