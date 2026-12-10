import {
    AlertTriangle,
    CheckCircle2,
    Circle,
    Gauge,
    Lightbulb,
    Loader2,
    MinusCircle,
    PenLine,
    RotateCcw,
    SearchCheck,
    ShieldCheck,
    XCircle,
} from "lucide-react";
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

export type StepOutput = {
    ringkasan?: string;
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

export type JobDetail = JobSummary & {
    brief: {
        produk: string | null;
        tujuan: string;
        platform: string;
        jumlah_konten: number;
        catatan: string;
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
            className={`inline-flex items-center gap-1.5 rounded-full border px-2.5 py-0.5 text-[11px] font-semibold whitespace-nowrap ${TONE[tone]}`}
        >
            {pulse ? (
                <span className="h-1.5 w-1.5 animate-pulse rounded-full bg-current" />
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
        <ol className="grid grid-cols-3 gap-2 @2xl:grid-cols-6">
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
