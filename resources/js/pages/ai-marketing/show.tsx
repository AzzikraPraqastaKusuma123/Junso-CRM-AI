import { Head, Link, router, usePage } from "@inertiajs/react";
import {
    ArrowDown,
    ArrowLeft,
    CheckCircle2,
    CircleAlert,
    ClipboardList,
    ExternalLink,
    FastForward,
    Film,
    Hourglass,
    Loader2,
    Play,
    Presentation,
    RefreshCw,
    RotateCcw,
    Send,
    Square,
    Video,
    XCircle,
} from "lucide-react";
import { useEffect, useRef, useState } from "react";
import type { ReactNode } from "react";
import {
    AriResult,
    CleoResult,
    NaraResult,
    RakaResult,
    TaraResult,
} from "@/components/ai-marketing/results";
import {
    AGENT_ORDER,
    AgentAvatar,
    Callout,
    ConversionEvaluationCard,
    RecipientAvatar,
    StatusBadge,
    stepSummary,
    TeamTimeline,
    timeAgo,
    WORKING_TEXT,
} from "@/components/ai-marketing/shared";
import type {
    Agent,
    AgentKey,
    JobAction,
    JobDetail,
    NodeState,
    ProductionState,
    StatusTone,
    Step,
    TimelineNode,
} from "@/components/ai-marketing/shared";
import { btn, SectionCard, Segmented, Tabs } from "@/components/ui";
import { formatDateTime } from "@/lib/format";
import type { SharedProps } from "@/types";

type PageProps = SharedProps & {
    job: JobDetail;
    agents: Agent[];
    demo: boolean;
    focus: AgentKey | null;
};

const TAB_LABEL: Record<AgentKey, string> = {
    raka: "Raka · Ide",
    cleo: "Cleo · Klaim",
    nara: "Nara · Skrip",
    tara: "Tara · Skor",
    ari: "Ari · Audit",
};

const ACTION_LABEL: Record<JobAction["type"], string> = {
    revise: "Minta revisi ke Nara",
    send: "Dikirim ke NOT apa adanya",
};

const FINAL_STATUSES = ["needs_review", "sent"];

const DEMO_STEP_MS = 1700;

const doneSteps = (steps: Step[], agent: AgentKey): Step[] =>
    steps.filter((s) => s.agent === agent && s.status === "done");

const latestDone = (steps: Step[], agent: AgentKey): Step | null =>
    doneSteps(steps, agent).at(-1) ?? null;

/** Tab yang dibuka otomatis: hasil terbaru, atau skrip Nara bila pekerjaan sudah selesai. */
function autoTab(status: string, steps: Step[]): AgentKey {
    const done = steps.filter((s) => s.status === "done");
    const last = steps.at(-1);

    if (
        FINAL_STATUSES.includes(status) &&
        done.some((s) => s.agent === "nara")
    ) {
        return "nara";
    }
    if (status === "failed" && last) {
        return last.agent;
    }

    return done.at(-1)?.agent ?? last?.agent ?? "raka";
}

/** Timeline Mode Presentasi yang dibangun dari langkah yang sudah tampil. */
function demoTimeline(
    job: JobDetail,
    steps: Step[],
    running: AgentKey | null,
): TimelineNode[] {
    const targetIdx = AGENT_ORDER.indexOf(job.target_agent);

    return job.timeline.map((node) => {
        if (node.key === "not") {
            return { ...node, state: "idle", summary: null };
        }

        const mine = steps.filter((s) => s.agent === node.key);
        const last = mine.at(-1);
        const idx = AGENT_ORDER.indexOf(node.key);
        const state: NodeState =
            node.key === running
                ? "running"
                : last
                  ? last.passed === false
                      ? "returned"
                      : "done"
                  : idx > targetIdx
                    ? "skipped"
                    : "waiting";

        return {
            ...node,
            state,
            summary: last ? stepSummary(last) : null,
            attempts: mine.length,
        };
    });
}

function demoMessage(
    steps: Step[],
    running: AgentKey,
    threshold: number,
): string {
    const last = steps.at(-1);

    if (running === "nara" && last?.agent === "tara" && last.passed === false) {
        return `Skor Tara ${last.score ?? 0} di bawah batas ${threshold}. Nara merevisi skrip sesuai catatan Tara.`;
    }

    return WORKING_TEXT[running];
}

const STATUS_ICON: Record<StatusTone, ReactNode> = {
    info: <Loader2 className="h-4 w-4 animate-spin" />,
    neutral: <CircleAlert className="h-4 w-4" />,
    warning: <Hourglass className="h-4 w-4" />,
    danger: <CircleAlert className="h-4 w-4" />,
    success: <CheckCircle2 className="h-4 w-4" />,
};

function Detail({ label, value }: { label: string; value: ReactNode }) {
    return (
        <div className="min-w-0">
            <dt className="text-[11px] text-text-muted">{label}</dt>
            <dd className="text-[13px] font-medium break-words text-text-primary">
                {value}
            </dd>
        </div>
    );
}

function WorkingState({
    agent,
    isVideo = false,
}: {
    agent: AgentKey;
    isVideo?: boolean;
}) {
    return (
        <div className="flex flex-col items-center gap-3 rounded-[10px] border border-dashed border-navy/30 bg-navy/[0.02] px-4 py-10 text-center">
            <span className="relative">
                <AgentAvatar agent={agent} size="lg" />
                <Loader2 className="absolute -right-1.5 -bottom-1.5 h-5 w-5 animate-spin rounded-full bg-surface text-navy" />
            </span>
            <p className="max-w-sm text-[13px] text-text-primary">
                {isVideo && agent === "raka"
                    ? "Raka sedang menonton dan membedah video yang Anda upload."
                    : WORKING_TEXT[agent]}
            </p>
            <p className="text-[11px] text-text-muted">
                Biasanya 10 sampai 60 detik. Hasilnya muncul di sini begitu
                selesai.
            </p>
        </div>
    );
}

/** Hasil belum lolos pemeriksaan: pembuat memilih revisi atau tetap kirim. */
function ReviewCard({ job }: { job: JobDetail }) {
    const [note, setNote] = useState("");
    const [busy, setBusy] = useState<JobAction["type"] | null>(null);
    const [error, setError] = useState<string | null>(null);
    const tara = latestDone(job.steps, "tara");
    const ari = latestDone(job.steps, "ari");

    const submit = (type: JobAction["type"]) => {
        if (type === "revise" && note.trim() === "") {
            setError(
                "Tulis catatan revisi supaya Nara tahu apa yang harus diperbaiki.",
            );

            return;
        }
        if (
            type === "send" &&
            !window.confirm(
                `Kirim ke NOT untuk ${job.recipient.name} walau belum lolos pemeriksaan? Tugas diberi catatan perlu dicek.`,
            )
        ) {
            return;
        }

        setError(null);
        setBusy(type);
        router.post(
            `/ai-marketing/jobs/${job.id}/${type}`,
            type === "revise" ? { note: note.trim() } : {},
            {
                preserveScroll: true,
                onError: (errors) =>
                    setError(
                        Object.values(errors)[0] ??
                            "Belum tersimpan. Coba lagi.",
                    ),
                onFinish: () => setBusy(null),
            },
        );
    };

    return (
        <section
            id="tindakan"
            className="scroll-mt-4 rounded-[10px] border border-amber-300 bg-amber-50/50 p-4 shadow-xs sm:p-5"
        >
            <div className="flex items-center gap-2">
                <CircleAlert className="h-4 w-4 text-amber-700" />
                <h2 className="text-[15px] font-semibold text-text-primary">
                    Perlu dicek sebelum ke NOT
                </h2>
            </div>
            <p className="mt-1 text-xs leading-relaxed text-text-muted">
                Tim belum mencapai standar setelah revisi otomatis, jadi hasil
                belum dikirim. Baca skrip di tab Nara dan temuan di tab Ari,
                lalu pilih salah satu.
            </p>

            <ul className="mt-3 space-y-1.5 text-xs text-text-primary">
                <li className="flex items-center justify-between gap-2">
                    <span className="text-text-muted">Skor kualitas Tara</span>
                    <span className="font-semibold">
                        {tara?.score ?? "-"} dari 100
                    </span>
                </li>
                <li className="flex items-center justify-between gap-2">
                    <span className="text-text-muted">Audit Ari</span>
                    <span
                        className={`font-semibold ${ari?.passed ? "text-emerald-700" : "text-rose-700"}`}
                    >
                        {ari
                            ? ari.passed
                                ? "Lolos"
                                : "Ada temuan wajib diperbaiki"
                            : "Belum ada"}
                    </span>
                </li>
                <li className="flex items-center justify-between gap-2">
                    <span className="text-text-muted">Tujuan di NOT</span>
                    <span className="flex min-w-0 items-center gap-1.5 font-semibold">
                        <RecipientAvatar person={job.recipient} size="xs" />
                        <span className="truncate">{job.recipient.name}</span>
                    </span>
                </li>
            </ul>

            <label
                htmlFor="revise_note"
                className="mt-3 mb-1 block text-xs font-semibold text-text-primary"
            >
                Catatan untuk Nara
            </label>
            <textarea
                id="revise_note"
                rows={3}
                maxLength={1500}
                value={note}
                onChange={(e) => setNote(e.target.value)}
                placeholder="Contoh: hapus klaim tentang jerawat, buka video dengan pertanyaan."
                className="w-full rounded-lg border border-border-subtle bg-surface px-3 py-2 text-sm outline-none focus:border-navy"
            />
            {error ? (
                <p className="mt-1.5 rounded-lg bg-rose-50 px-3 py-2 text-xs font-medium text-rose-700">
                    {error}
                </p>
            ) : null}

            <div className="mt-3 space-y-2">
                {job.can.revise ? (
                    <button
                        type="button"
                        disabled={busy !== null}
                        onClick={() => submit("revise")}
                        className={`${btn.primary} w-full`}
                    >
                        {busy === "revise" ? (
                            <Loader2 className="animate-spin" />
                        ) : (
                            <RotateCcw />
                        )}
                        Minta revisi ke Nara
                    </button>
                ) : null}
                {job.can.send ? (
                    <button
                        type="button"
                        disabled={busy !== null}
                        onClick={() => submit("send")}
                        className={`${btn.secondary} w-full`}
                    >
                        {busy === "send" ? (
                            <Loader2 className="animate-spin" />
                        ) : (
                            <Send />
                        )}
                        Kirim ke NOT apa adanya
                    </button>
                ) : null}
                <p className="text-[11px] leading-relaxed text-text-muted">
                    Minta revisi mengirim catatan ke Nara, lalu Tara dan Ari
                    memeriksa ulang. Bila lolos, hasil langsung masuk NOT. Bila
                    hasil tidak dipakai, klik Hentikan di atas.
                </p>
            </div>
        </section>
    );
}

/** Hasil yang sudah menjadi tugas di NOT, atau contohnya di Mode Presentasi. */
function DeliveryCard({
    job,
    preview = false,
    canOpenNot = true,
}: {
    job: JobDetail;
    preview?: boolean;
    canOpenNot?: boolean;
}) {
    const konten = latestDone(job.steps, "nara")?.output?.konten ?? [];
    const check =
        latestDone(job.steps, "ari")?.output?.klaim_perlu_cek_dipakai ?? [];

    return (
        <section className="rounded-[10px] border border-emerald-300 bg-emerald-50/50 p-4 shadow-xs sm:p-5">
            <div className="flex items-center gap-2">
                <ClipboardList className="h-4 w-4 text-emerald-700" />
                <h2 className="text-[15px] font-semibold text-text-primary">
                    {preview
                        ? "Contoh tugas di NOT"
                        : "Sudah menjadi tugas di NOT"}
                </h2>
            </div>
            <p className="mt-1 text-xs leading-relaxed text-text-muted">
                {preview
                    ? "Di pekerjaan sungguhan, hasil yang lolos audit Ari langsung muncul seperti ini di NOT."
                    : "Skrip lengkap ada di halaman ini. Tugas di NOT berisi ringkasan dan tautan kembali ke sini."}
            </p>

            <div className="mt-3 flex items-center gap-2.5 rounded-xl bg-white/80 p-2.5 ring-1 ring-emerald-200">
                <RecipientAvatar person={job.recipient} size="md" />
                <div className="min-w-0">
                    <p className="text-[11px] text-text-muted">Untuk</p>
                    <p className="truncate text-[13px] font-semibold text-text-primary">
                        {job.recipient.name}
                    </p>
                </div>
                <span className="ml-auto rounded-full bg-rose-50 px-2 py-0.5 text-[10.5px] font-semibold text-rose-700 ring-1 ring-rose-200">
                    Prioritas tinggi
                </span>
            </div>

            {konten.length > 0 ? (
                <ol className="mt-3 space-y-1.5">
                    {konten.map((k, i) => (
                        <li
                            key={`${k.ide_id}-${i}`}
                            className="rounded-lg bg-white/70 px-2.5 py-1.5 text-xs"
                        >
                            <p className="font-semibold text-text-primary">
                                {i + 1}. {k.judul}
                            </p>
                            <p className="text-[11px] text-text-muted">
                                {k.platform} · {k.durasi_detik} detik
                            </p>
                            {!preview ? (
                                <ProductionActions
                                    jobId={job.id}
                                    index={i}
                                    state={job.produksi?.[String(i)]}
                                    canOpenNot={canOpenNot}
                                />
                            ) : null}
                        </li>
                    ))}
                </ol>
            ) : null}

            {check.length > 0 ? (
                <p className="mt-2 rounded-lg bg-amber-100/70 px-2.5 py-1.5 text-xs font-medium text-amber-900">
                    {check.length} klaim perlu dicek sebelum tayang. Tertulis
                    juga di tugas NOT.
                </p>
            ) : null}

            {!preview && job.task_id && canOpenNot ? (
                <Link
                    href={`/tasks?task=${job.task_id}`}
                    className={`${btn.primary} mt-3 w-full`}
                >
                    <ExternalLink />
                    Buka tugas di NOT
                </Link>
            ) : null}
        </section>
    );
}

/**
 * Lanjutan skrip ke Studio Editor AI: buka proyek yang tersusun dari skrip,
 * lalu video jadi dikirim ke Upload Konten untuk disetujui dan diposting.
 */
function ProductionActions({
    jobId,
    index,
    state,
    canOpenNot = true,
}: {
    jobId: number;
    index: number;
    state?: ProductionState;
    canOpenNot?: boolean;
}) {
    return (
        <div className="mt-1.5 flex flex-wrap items-center gap-1.5">
            <a
                href={`/editor/buka?job=${jobId}&k=${index}`}
                className="inline-flex items-center gap-1 rounded-md bg-navy px-2 py-1 text-[11px] font-semibold text-white hover:bg-navy-hover"
            >
                <Video className="h-3.5 w-3.5" />
                {state
                    ? "Lanjut edit di Studio Editor"
                    : "Produksi di Studio Editor"}
            </a>
            {state?.status === "diedit" ? (
                <span className="rounded-full bg-sky-50 px-2 py-0.5 text-[10.5px] font-semibold text-sky-700 ring-1 ring-sky-200">
                    Sedang diedit{state.by ? ` oleh ${state.by}` : ""}
                </span>
            ) : null}
            {state?.status === "dikirim" ? (
                canOpenNot ? (
                    <Link
                        href="/tasks?mode=upload"
                        className="rounded-full bg-emerald-50 px-2 py-0.5 text-[10.5px] font-semibold text-emerald-700 ring-1 ring-emerald-200 hover:underline"
                    >
                        Video jadi, menunggu persetujuan di Upload Konten
                    </Link>
                ) : (
                    <span className="rounded-full bg-emerald-50 px-2 py-0.5 text-[10.5px] font-semibold text-emerald-700 ring-1 ring-emerald-200">
                        Video jadi, menunggu persetujuan di Upload Konten
                    </span>
                )
            ) : null}
        </div>
    );
}

function ActionHistory({ actions }: { actions: JobAction[] }) {
    if (actions.length === 0) {
        return null;
    }

    return (
        <SectionCard title="Riwayat tindakan">
            <ol className="space-y-2">
                {[...actions].reverse().map((d, i) => (
                    <li
                        key={`${d.at}-${i}`}
                        className="rounded-xl border border-border-subtle p-2.5"
                    >
                        <p className="flex items-center gap-1.5 text-xs font-semibold text-text-primary">
                            {d.type === "send" ? (
                                <Send className="h-3.5 w-3.5 text-emerald-600" />
                            ) : (
                                <RotateCcw className="h-3.5 w-3.5 text-amber-600" />
                            )}
                            {ACTION_LABEL[d.type] ?? d.type} · {d.by}
                        </p>
                        <p className="mt-0.5 text-[11px] text-text-muted">
                            {formatDateTime(d.at)}
                        </p>
                        {d.note ? (
                            <p className="mt-1 text-xs whitespace-pre-line text-text-primary">
                                {d.note}
                            </p>
                        ) : null}
                    </li>
                ))}
            </ol>
        </SectionCard>
    );
}

export default function AiMarketingShow() {
    const { auth, job, agents, demo, focus } = usePage<PageProps>().props;
    const canOpenNot = auth?.user?.role !== "administrator";
    const total = job.steps.length;
    const [revealed, setRevealed] = useState(demo ? 0 : total);
    const [pinned, setPinned] = useState<AgentKey | null>(demo ? null : focus);
    const [versions, setVersions] = useState<Partial<Record<AgentKey, number>>>(
        {},
    );
    const [busy, setBusy] = useState<string | null>(null);
    const [tick, setTick] = useState(0);
    const pace = useRef({ sig: "", delay: 400 });

    const animating = demo && revealed < total;
    const steps = animating ? job.steps.slice(0, revealed) : job.steps;
    const running: AgentKey | null = animating
        ? (job.steps[revealed]?.agent ?? null)
        : job.status === "running"
          ? job.next_agent
          : null;
    const timeline = animating
        ? demoTimeline(job, steps, running)
        : job.timeline;
    const statusLabel = animating ? "Sedang dikerjakan" : job.status_label;
    const statusTone: StatusTone = animating ? "info" : job.status_tone;
    const statusMessage =
        animating && running
            ? demoMessage(steps, running, job.threshold)
            : job.status_message;
    const hasScript = steps.some(
        (s) => s.agent === "nara" && s.status === "done",
    );
    const title =
        demo && !hasScript
            ? `${job.brief.produk ?? "Semua produk"} · ${job.brief.tujuan}`
            : job.title;
    const name = (key: AgentKey) =>
        agents.find((a) => a.key === key)?.name ?? key;

    const tab = pinned ?? autoTab(animating ? "running" : job.status, steps);
    const tabAgent = agents.find((a) => a.key === tab);
    const tabVersions = doneSteps(steps, tab);
    const selected =
        tabVersions.find((s) => s.id === versions[tab]) ??
        tabVersions.at(-1) ??
        null;
    const lastOfTab = steps.filter((s) => s.agent === tab).at(-1);
    const tabFailed = lastOfTab?.status === "failed" ? lastOfTab : null;

    // Mode Presentasi: hasil tiap agent muncul bergantian.
    useEffect(() => {
        if (!demo || revealed >= total) {
            return;
        }

        const t = window.setTimeout(
            () => setRevealed((n) => n + 1),
            revealed === 0 ? 900 : DEMO_STEP_MS,
        );

        return () => window.clearTimeout(t);
    }, [demo, revealed, total]);

    // Pekerjaan sungguhan: halaman menjalankan agent berikutnya satu per satu.
    const driving = !demo && job.status === "running" && job.can.drive;
    const signature = `${job.status}|${job.next_agent}|${job.ai_calls}|${job.steps.length}`;

    useEffect(() => {
        if (!driving) {
            return;
        }

        // Tanpa kemajuan, jeda diperpanjang supaya server tidak dibanjiri.
        const p = pace.current;
        if (p.sig === signature) {
            p.delay = Math.min(p.delay * 2, 15000);
        } else {
            p.sig = signature;
            p.delay = 400;
        }

        let active = true;
        const timer = window.setTimeout(() => {
            router.post(
                `/ai-marketing/jobs/${job.id}/advance`,
                {},
                {
                    async: true,
                    preserveScroll: true,
                    preserveState: true,
                    showProgress: false,
                    replace: true,
                    onFinish: () => {
                        if (active) {
                            setTick((t) => t + 1);
                        }
                    },
                },
            );
        }, p.delay);

        return () => {
            active = false;
            window.clearTimeout(timer);
        };
    }, [driving, signature, tick, job.id]);

    const control = (action: "continue" | "retry" | "stop") => {
        if (
            action === "stop" &&
            !window.confirm(
                "Hentikan pekerjaan ini? Hasil yang sudah ada tetap tersimpan.",
            )
        ) {
            return;
        }

        setBusy(action);
        router.post(
            `/ai-marketing/jobs/${job.id}/${action}`,
            {},
            { preserveScroll: true, onFinish: () => setBusy(null) },
        );
    };

    const emptyText = (agent: AgentKey): string => {
        const idx = AGENT_ORDER.indexOf(agent);
        const target = AGENT_ORDER.indexOf(job.target_agent);

        if (job.status === "stopped" && !animating) {
            return `${name(agent)} tidak bekerja karena pekerjaan dihentikan.`;
        }
        if (idx > target) {
            return `${name(agent)} tidak dijalankan karena pekerjaan diatur berhenti di ${name(job.target_agent)}.`;
        }
        if (running) {
            return `${name(agent)} menunggu giliran dan mulai setelah agent sebelumnya selesai.`;
        }

        return `Belum ada hasil dari ${name(agent)}.`;
    };

    const result = (step: Step): ReactNode => {
        switch (step.agent) {
            case "raka":
                return (
                    <RakaResult step={step} cleo={latestDone(steps, "cleo")} />
                );
            case "cleo":
                return (
                    <CleoResult step={step} raka={latestDone(steps, "raka")} />
                );
            case "nara":
                return (
                    <NaraResult step={step} cleo={latestDone(steps, "cleo")} />
                );
            case "tara":
                return <TaraResult step={step} />;
            case "ari":
                return <AriResult step={step} />;
        }
    };

    const showReview = !demo && (job.can.revise || job.can.send);
    const showDelivery = !demo && job.status === "sent";
    const showPreview =
        demo && !animating && job.target_agent === "ari" && total > 0;
    const hasAside = showReview || showDelivery || showPreview || !demo;

    return (
        <>
            <Head title={demo ? "Mode Presentasi · Tim AI Marketing" : title} />

            <div className="@container space-y-4 sm:space-y-6">
                <Link
                    href="/ai-marketing"
                    className="inline-flex items-center gap-1 text-xs font-medium text-text-muted transition-colors hover:text-navy"
                >
                    <ArrowLeft className="h-3.5 w-3.5" />
                    AI Marketing Konten
                </Link>

                {demo ? (
                    <Callout
                        tone="info"
                        icon={<Presentation className="h-4 w-4" />}
                    >
                        <span className="font-semibold">Mode Presentasi.</span>{" "}
                        Ini contoh cara kerja tim, bukan pekerjaan sungguhan.
                        Tidak memanggil AI, tidak memakai kuota, dan tidak
                        disimpan.
                    </Callout>
                ) : null}

                <section className="rounded-[10px] border border-border-subtle bg-surface p-5 sm:p-6">
                    <div className="flex flex-col gap-3 lg:flex-row lg:items-start lg:justify-between">
                        <div className="min-w-0">
                            <div className="flex flex-wrap items-center gap-2">
                                <StatusBadge
                                    label={statusLabel}
                                    tone={statusTone}
                                    pulse={running !== null}
                                />
                                {job.mode === "video" ? (
                                    <span className="inline-flex items-center gap-1 rounded-md border border-navy/20 bg-navy/[0.06] px-2 py-0.5 text-[11.5px] font-medium text-navy">
                                        <Film className="h-3 w-3" />
                                        Analisis Video
                                    </span>
                                ) : null}
                                <span className="text-[11px] text-text-muted">
                                    {demo ? "Contoh" : `Pekerjaan #${job.id}`} ·{" "}
                                    {job.creator ?? "-"} ·{" "}
                                    {demo
                                        ? "sekarang"
                                        : timeAgo(job.created_at)}
                                </span>
                            </div>
                            <h1 className="mt-1.5 text-lg leading-snug font-semibold tracking-tight text-text-primary sm:text-xl">
                                {title}
                            </h1>
                            <p className="mt-1 text-xs text-text-muted">
                                {[
                                    job.brief.produk ?? "Semua produk",
                                    job.brief.tujuan,
                                    job.brief.platform,
                                    `${job.brief.jumlah_konten} konten`,
                                ].join(" · ")}
                            </p>
                        </div>

                        <div className="flex flex-wrap gap-2 lg:justify-end">
                            {demo ? (
                                <>
                                    {animating ? (
                                        <button
                                            type="button"
                                            onClick={() => setRevealed(total)}
                                            className={btn.secondary}
                                        >
                                            <FastForward />
                                            Lewati animasi
                                        </button>
                                    ) : (
                                        <button
                                            type="button"
                                            onClick={() => {
                                                setPinned(null);
                                                setRevealed(0);
                                            }}
                                            className={btn.secondary}
                                        >
                                            <RotateCcw />
                                            Putar ulang
                                        </button>
                                    )}
                                    <Link
                                        href="/ai-marketing"
                                        className={btn.primary}
                                    >
                                        Buat pekerjaan sungguhan
                                    </Link>
                                </>
                            ) : null}
                            {job.can.continue ? (
                                <button
                                    type="button"
                                    disabled={busy !== null}
                                    onClick={() => control("continue")}
                                    className={btn.primary}
                                >
                                    <Play />
                                    Lanjutkan sampai Ari
                                </button>
                            ) : null}
                            {job.can.retry ? (
                                <button
                                    type="button"
                                    disabled={busy !== null}
                                    onClick={() => control("retry")}
                                    className={btn.primary}
                                >
                                    <RefreshCw
                                        className={
                                            busy === "retry"
                                                ? "animate-spin"
                                                : ""
                                        }
                                    />
                                    Coba lagi
                                </button>
                            ) : null}
                            {job.can.stop ? (
                                <button
                                    type="button"
                                    disabled={busy !== null}
                                    onClick={() => control("stop")}
                                    className={btn.danger}
                                >
                                    <Square />
                                    Hentikan
                                </button>
                            ) : null}
                            {showReview ? (
                                <a
                                    href="#tindakan"
                                    className={`${btn.secondary} @5xl:hidden`}
                                >
                                    <ArrowDown />
                                    Ke tindakan
                                </a>
                            ) : null}
                        </div>
                    </div>

                    {statusMessage ? (
                        <div className="mt-3">
                            <Callout
                                tone={statusTone}
                                icon={STATUS_ICON[statusTone]}
                            >
                                {statusMessage}
                                {job.status === "sent" &&
                                job.task_id &&
                                canOpenNot &&
                                !demo ? (
                                    <>
                                        {" "}
                                        <Link
                                            href={`/tasks?task=${job.task_id}`}
                                            className="font-semibold underline"
                                        >
                                            Buka di NOT
                                        </Link>
                                    </>
                                ) : null}
                            </Callout>
                        </div>
                    ) : null}
                </section>

                <SectionCard
                    title="Alur tim"
                    subtitle="Klik tiap agent yang sudah selesai untuk melihat hasilnya."
                >
                    <TeamTimeline
                        nodes={timeline}
                        active={tab}
                        onSelect={(key) => setPinned(key as AgentKey)}
                    />
                </SectionCard>

                {job.mode === "video" && job.video_url ? (
                    <SectionCard
                        title="Video yang dianalisis"
                        subtitle={
                            job.video_name ??
                            "Putar video sambil membaca hasil bedah tim di bawah."
                        }
                    >
                        <video
                            src={job.video_url}
                            controls
                            playsInline
                            preload="metadata"
                            className="max-h-80 w-full max-w-lg rounded-xl border border-border-subtle bg-black"
                        />
                    </SectionCard>
                ) : null}

                {job.brief.kpi_conversion ? (
                    <ConversionEvaluationCard data={job.brief.kpi_conversion} />
                ) : null}

                <div
                    className={`grid grid-cols-1 items-start gap-3.5 ${
                        hasAside ? "@5xl:grid-cols-[minmax(0,1fr)_21rem]" : ""
                    }`}
                >
                    <SectionCard
                        title="Hasil kerja tim"
                        subtitle="Setiap agent menulis hasilnya di sini. Pilih tab untuk membaca."
                    >
                        <Tabs
                            label="Hasil per agent"
                            value={tab}
                            onChange={(key) => setPinned(key)}
                            tabs={AGENT_ORDER.map((key) => ({
                                key,
                                label: TAB_LABEL[key],
                            }))}
                            className="mb-3"
                        />

                        <div className="mb-3 flex flex-wrap items-center justify-between gap-2">
                            {tabAgent ? (
                                <div className="flex min-w-0 items-center gap-2">
                                    <AgentAvatar agent={tab} size="sm" />
                                    <p className="min-w-0 text-xs text-text-muted">
                                        <span className="font-semibold text-text-primary">
                                            {tabAgent.name}, {tabAgent.role}.
                                        </span>{" "}
                                        {tabAgent.question}
                                    </p>
                                </div>
                            ) : null}
                            {tabVersions.length > 1 && selected ? (
                                <Segmented
                                    label="Versi hasil"
                                    value={String(selected.id)}
                                    onChange={(id) =>
                                        setVersions((v) => ({
                                            ...v,
                                            [tab]: Number(id),
                                        }))
                                    }
                                    options={tabVersions.map((s, i) => ({
                                        key: String(s.id),
                                        label:
                                            i === tabVersions.length - 1
                                                ? `Versi ${i + 1}, terbaru`
                                                : `Versi ${i + 1}`,
                                    }))}
                                />
                            ) : null}
                        </div>

                        {pinned && running ? (
                            <button
                                type="button"
                                onClick={() => setPinned(null)}
                                className="mb-3 inline-flex items-center gap-1 rounded-lg bg-navy/[0.06] px-2.5 py-1 text-xs font-semibold text-navy hover:bg-navy/10"
                            >
                                <Loader2 className="h-3.5 w-3.5 animate-spin" />
                                Ikuti progres tim
                            </button>
                        ) : null}

                        {tabFailed ? (
                            <div className="mb-3">
                                <Callout
                                    tone="danger"
                                    icon={<XCircle className="h-4 w-4" />}
                                >
                                    <span className="font-semibold">
                                        {name(tab)} gagal.
                                    </span>{" "}
                                    {tabFailed.error ?? "Terjadi kendala."}
                                    {job.can.retry
                                        ? " Klik Coba lagi di atas."
                                        : ""}
                                </Callout>
                            </div>
                        ) : null}

                        {selected ? (
                            <>
                                {result(selected)}
                                {!demo ? (
                                    <p className="mt-3 border-t border-border-subtle pt-2 text-[11px] text-text-muted">
                                        Selesai {timeAgo(selected.created_at)} ·{" "}
                                        {Math.max(
                                            1,
                                            Math.round(
                                                selected.duration_ms / 1000,
                                            ),
                                        )}{" "}
                                        detik
                                        {selected.model
                                            ? ` · ${selected.model}`
                                            : ""}
                                    </p>
                                ) : null}
                            </>
                        ) : running === tab ? (
                            <WorkingState
                                agent={tab}
                                isVideo={job.mode === "video"}
                            />
                        ) : (
                            <div className="flex flex-col items-center gap-2 rounded-[10px] border border-dashed border-border-subtle px-4 py-8 text-center">
                                <AgentAvatar agent={tab} />
                                <p className="max-w-sm text-xs text-text-muted">
                                    {emptyText(tab)}
                                </p>
                                {job.can.continue &&
                                AGENT_ORDER.indexOf(tab) >
                                    AGENT_ORDER.indexOf(job.target_agent) ? (
                                    <button
                                        type="button"
                                        disabled={busy !== null}
                                        onClick={() => control("continue")}
                                        className={btn.primary}
                                    >
                                        <Play />
                                        Lanjutkan sampai Ari
                                    </button>
                                ) : null}
                            </div>
                        )}
                    </SectionCard>

                    {hasAside ? (
                        <aside className="space-y-3.5 @5xl:sticky @5xl:top-[4.75rem]">
                            {showReview ? <ReviewCard job={job} /> : null}
                            {showDelivery ? (
                                <DeliveryCard
                                    job={job}
                                    canOpenNot={canOpenNot}
                                />
                            ) : null}
                            {showPreview ? (
                                <DeliveryCard job={job} preview />
                            ) : null}

                            {!demo ? (
                                <SectionCard title="Rincian pekerjaan">
                                    <dl className="grid grid-cols-2 gap-x-3 gap-y-2.5">
                                        <Detail
                                            label="Produk"
                                            value={
                                                job.brief.produk ??
                                                "Semua produk"
                                            }
                                        />
                                        <Detail
                                            label="Tujuan"
                                            value={job.brief.tujuan}
                                        />
                                        <Detail
                                            label="Platform"
                                            value={job.brief.platform}
                                        />
                                        <Detail
                                            label="Jumlah konten"
                                            value={`${job.brief.jumlah_konten} konten`}
                                        />
                                        <Detail
                                            label="Tim bekerja sampai"
                                            value={name(job.target_agent)}
                                        />
                                        <Detail
                                            label="Dibuat oleh"
                                            value={job.creator ?? "-"}
                                        />
                                        <Detail
                                            label="Hasil dikirim ke"
                                            value={`NOT · ${job.recipient.name}`}
                                        />
                                        <Detail
                                            label="Revisi otomatis"
                                            value={`${job.revision_count} dari ${job.max_revisions}`}
                                        />
                                        <Detail
                                            label="Panggilan AI"
                                            value={`${job.ai_calls} dari ${job.max_calls}`}
                                        />
                                        {job.human_revisions > 0 ? (
                                            <Detail
                                                label="Revisi dari manusia"
                                                value={`${job.human_revisions} kali`}
                                            />
                                        ) : null}
                                        {job.finished_at ? (
                                            <Detail
                                                label="Selesai"
                                                value={formatDateTime(
                                                    job.finished_at,
                                                )}
                                            />
                                        ) : null}
                                    </dl>
                                    {job.brief.catatan ? (
                                        <div className="mt-3 rounded-xl bg-surface-muted/60 p-2.5">
                                            <p className="text-[11px] font-semibold text-text-primary">
                                                Catatan brief
                                            </p>
                                            <p className="mt-0.5 text-xs whitespace-pre-line text-text-muted">
                                                {job.brief.catatan}
                                            </p>
                                        </div>
                                    ) : null}
                                </SectionCard>
                            ) : null}

                            <ActionHistory actions={job.actions} />
                        </aside>
                    ) : null}
                </div>
            </div>
        </>
    );
}
