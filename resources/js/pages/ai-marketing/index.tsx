import { Head, Link, router, usePage } from "@inertiajs/react";
import {
    ArrowRight,
    BookCheck,
    ChevronDown,
    CircleAlert,
    Clapperboard,
    ClipboardList,
    Film,
    KeyRound,
    Presentation,
    Send,
    Settings2,
    Sparkles,
    TriangleAlert,
} from "lucide-react";
import { useEffect, useState } from "react";
import { requestAccess } from "@/components/activity-feed";
import { AssistantAvatar } from "@/components/assistant-avatar";
import { openAssistantPanel } from "@/components/assistant-blocks";
import {
    BrandPanel,
    BriefPanel,
    SettingsPanel,
} from "@/components/ai-marketing/panels";
import type {
    Brand,
    ProductFact,
    ProductOption,
    RecipientOption,
    TeamSettings,
} from "@/components/ai-marketing/panels";
import { LinkAnalysisPanel } from "@/components/ai-marketing/link-analysis";
import type { LinkAnalysisData } from "@/components/ai-marketing/link-analysis";
import {
    AgentAvatar,
    Callout,
    MiniTimeline,
    RecipientAvatar,
    StatusBadge,
    timeAgo,
} from "@/components/ai-marketing/shared";
import type {
    Agent,
    AgentKey,
    JobSummary,
} from "@/components/ai-marketing/shared";
import { btn, PageHeader, SectionCard, Tabs } from "@/components/ui";
import type { SharedProps } from "@/types";

type FilterKey =
    "semua" | "berjalan" | "perlu_dicek" | "terkirim" | "dihentikan";

type Access = {
    run: boolean;
    seeAll: boolean;
    brand: boolean;
    settings: boolean;
    demo: boolean;
};

type PageProps = SharedProps & {
    agents: Agent[];
    jobs: JobSummary[];
    filter: FilterKey;
    counts: Record<FilterKey, number>;
    products: ProductOption[];
    goals: Record<string, string>;
    platforms: Record<string, string>;
    access: Access;
    recipients: RecipientOption[];
    defaultRecipient: number | null;
    aiReady: boolean;
    aiProvider?: string;
    defaultModel: string;
    maxDirectUploadBytes?: number;
    usage: { today: number; limit: number };
    readiness: {
        brand: boolean;
        products_total: number;
        products_filled: number;
    };
    brand: Brand | null;
    productFacts: ProductFact[] | null;
    settings: TeamSettings | null;
    preselect: AgentKey | null;
    linkAnalysis: LinkAnalysisData;
};

const FILTERS: Array<{ key: FilterKey; label: string }> = [
    { key: "semua", label: "Semua" },
    { key: "berjalan", label: "Dalam proses" },
    { key: "perlu_dicek", label: "Perlu dicek" },
    { key: "terkirim", label: "Terkirim ke NOT" },
    { key: "dihentikan", label: "Dihentikan" },
];

const SUMMARY: Array<{ key: FilterKey; label: string }> = [
    { key: "berjalan", label: "Dalam proses" },
    { key: "perlu_dicek", label: "Perlu dicek" },
    { key: "terkirim", label: "Terkirim ke NOT" },
];

const STEPS = [
    {
        title: "Isi brief",
        text: "Pilih produk, tujuan, platform, sampai agent mana tim bekerja, dan siapa penerima hasilnya di NOT.",
    },
    {
        title: "Tim AI bekerja",
        text: "Raka mencari ide, Cleo memeriksa klaim, Nara menulis skrip, Tara menilai, Ari mengaudit.",
    },
    {
        title: "Saling memeriksa",
        text: "Ide dengan klaim berbahaya dibuang. Skrip dengan skor rendah dikembalikan ke Nara untuk direvisi.",
    },
    {
        title: "Langsung ke NOT",
        text: "Hasil yang lolos audit Ari otomatis menjadi tugas di NOT untuk orang yang dipilih. Yang belum lolos ditandai perlu dicek.",
    },
];

function HowItWorks({ open }: { open: boolean }) {
    return (
        <details
            open={open}
            className="group rounded-[10px] border border-border-subtle/90 bg-surface shadow-xs"
        >
            <summary className="flex cursor-pointer list-none items-center justify-between gap-2 px-4 py-3 sm:px-5 [&::-webkit-details-marker]:hidden">
                <span className="flex items-center gap-2 text-[13.5px] font-semibold text-text-primary">
                    <AssistantAvatar size={20} shape="circle" />
                    Cara kerja tim
                </span>
                <ChevronDown className="h-4 w-4 text-text-muted transition group-open:rotate-180" />
            </summary>
            <ol className="grid grid-cols-1 gap-2 px-4 pb-4 sm:px-5 @lg:grid-cols-2 @4xl:grid-cols-4">
                {STEPS.map((s, i) => (
                    <li
                        key={s.title}
                        className="flex gap-3 rounded-xl bg-surface-muted/50 p-3"
                    >
                        <span className="inline-flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-navy text-xs font-bold text-white">
                            {i + 1}
                        </span>
                        <span className="min-w-0">
                            <span className="block text-[13px] font-semibold text-text-primary">
                                {s.title}
                            </span>
                            <span className="mt-0.5 block text-xs leading-relaxed text-text-muted">
                                {s.text}
                            </span>
                        </span>
                    </li>
                ))}
            </ol>
        </details>
    );
}

/**
 * Penghubung ke Studio Editor AI di kartu pekerjaan yang sudah lolos dan terkirim:
 * status produksi dan tombol untuk langsung mengedit videonya.
 */
function ProductionStrip({ job }: { job: JobSummary }) {
    const count = job.konten_count ?? 0;
    const states = Object.values(job.produksi ?? {});
    const editing = states.filter((s) => s.status === "diedit");
    const sent = states.filter((s) => s.status === "dikirim").length;
    const single = count === 1;
    const href = single
        ? `/editor/buka?job=${job.id}&k=0`
        : "/editor/buka?to=tim-ai";
    const label = single
        ? states.length > 0
            ? "Lanjut edit video"
            : "Edit video di Studio Editor"
        : `Pilih dari ${count} skrip di Studio Editor`;
    const status = [
        sent > 0 ? `${sent} video masuk Upload Konten` : null,
        editing.length > 0
            ? single && editing[0].by
                ? `Sedang diedit oleh ${editing[0].by}`
                : `${editing.length} sedang diedit`
            : null,
    ].filter(Boolean);

    return (
        <div className="flex flex-wrap items-center justify-between gap-2 border-t border-border-subtle bg-navy/[0.03] px-3 py-2">
            <span className="flex min-w-0 items-center gap-1.5 text-[11px] text-text-muted">
                <Clapperboard className="h-3.5 w-3.5 shrink-0 text-navy" />
                <span className="truncate">
                    {status.length > 0
                        ? status.join(" · ")
                        : `${count} skrip siap diproduksi`}
                </span>
            </span>
            <a
                href={href}
                className="inline-flex items-center gap-1 text-xs font-semibold text-navy hover:underline"
            >
                {label}
                <ArrowRight className="h-3.5 w-3.5" />
            </a>
        </div>
    );
}

function JobRow({ job }: { job: JobSummary }) {
    const needsAttention = [
        "running",
        "failed",
        "needs_review",
        "paused",
    ].includes(job.status);

    return (
        <li className="overflow-hidden rounded-xl border border-border-subtle bg-surface transition hover:border-navy/40 hover:shadow-xs">
            <Link href={`/ai-marketing/jobs/${job.id}`} className="block p-3">
                <div className="flex items-start justify-between gap-2">
                    <div className="min-w-0">
                        <p className="flex items-start gap-1.5 text-[13.5px] leading-snug font-semibold text-text-primary">
                            {job.mode === "video" ? (
                                <Film className="mt-0.5 h-3.5 w-3.5 shrink-0 text-navy" />
                            ) : null}
                            <span className="line-clamp-2">{job.title}</span>
                        </p>
                        <p className="mt-0.5 truncate text-xs text-text-muted">
                            {[
                                job.product ?? "Semua produk",
                                job.goal,
                                job.platform,
                            ]
                                .filter(Boolean)
                                .join(" · ")}
                        </p>
                    </div>
                    <StatusBadge
                        label={job.status_label}
                        tone={job.status_tone}
                        pulse={job.status === "running"}
                    />
                </div>

                {needsAttention && job.status_message ? (
                    <p className="mt-1.5 line-clamp-2 text-xs text-text-muted">
                        {job.status_message}
                    </p>
                ) : null}

                <div className="mt-2 flex flex-wrap items-center justify-between gap-x-3 gap-y-1.5">
                    <div className="flex items-center gap-2">
                        <MiniTimeline nodes={job.timeline} />
                        {job.flags.klaim_perlu_cek > 0 ? (
                            <span className="rounded-full bg-amber-50 px-2 py-0.5 text-[10.5px] font-semibold text-amber-800">
                                {job.flags.klaim_perlu_cek} klaim perlu dicek
                            </span>
                        ) : null}
                    </div>
                    <span className="flex min-w-0 items-center gap-1.5 text-[11px] text-text-muted">
                        <RecipientAvatar person={job.recipient} size="xs" />
                        <span className="truncate">
                            Untuk {job.recipient.name} ·{" "}
                            {timeAgo(job.created_at)}
                        </span>
                    </span>
                </div>
            </Link>
            {job.status === "sent" && (job.konten_count ?? 0) > 0 ? (
                <ProductionStrip job={job} />
            ) : null}
        </li>
    );
}

function TeamCard({
    agent,
    index,
    onStart,
}: {
    agent: Agent;
    index: number;
    onStart: (key: AgentKey) => void;
}) {
    return (
        <li className="flex flex-col rounded-[10px] border border-border-subtle bg-surface p-4">
            <div className="flex items-start gap-3">
                <AgentAvatar agent={agent.key} size="lg" />
                <div className="min-w-0">
                    <p className="text-[13px] font-semibold text-text-primary">
                        {index + 1}. {agent.name}
                        <span className="ml-1.5 text-xs font-medium text-text-muted">
                            {agent.role}
                        </span>
                    </p>
                    <p className="text-xs text-navy italic">
                        “{agent.question}”
                    </p>
                </div>
            </div>
            <p className="mt-2 text-xs leading-relaxed text-text-muted">
                {agent.does}
            </p>
            <p className="mt-1.5 text-[11px] leading-relaxed text-text-muted">
                <span className="font-semibold text-text-primary">
                    Lolos bila:
                </span>{" "}
                {agent.pass}
            </p>
            <div className="mt-auto pt-2.5">
                <button
                    type="button"
                    onClick={() => onStart(agent.key)}
                    className="inline-flex items-center gap-1 rounded-lg border border-navy/20 px-2.5 py-1 text-xs font-semibold text-navy transition hover:bg-navy hover:text-white"
                >
                    Kerjakan sampai {agent.name}
                    <ArrowRight className="h-3.5 w-3.5" />
                </button>
            </div>
        </li>
    );
}

export default function AiMarketingIndex() {
    const {
        agents,
        jobs,
        filter,
        counts,
        products,
        goals,
        platforms,
        access,
        recipients,
        defaultRecipient,
        aiReady,
        aiProvider = "gemini",
        defaultModel,
        maxDirectUploadBytes,
        usage,
        readiness,
        brand,
        productFacts,
        settings,
        preselect,
        linkAnalysis,
    } = usePage<PageProps>().props;
    const [briefTarget, setBriefTarget] = useState<AgentKey | null>(
        access.run ? preselect : null,
    );
    const [briefMode, setBriefMode] = useState<"ide" | "video">("ide");
    const [briefNotes, setBriefNotes] = useState("");
    const [view, setView] = useState<"tim" | "link">(() =>
        typeof window !== "undefined" &&
        new URLSearchParams(window.location.search).get("tab") === "link"
            ? "link"
            : "tim",
    );
    const [showBrand, setShowBrand] = useState(false);
    const [showSettings, setShowSettings] = useState(false);
    const hasRunning = jobs.some((j) => j.status === "running");
    const missingFacts = readiness.products_total - readiness.products_filled;
    const incomplete = !readiness.brand || missingFacts > 0;

    // Pekerjaan yang berjalan diperbarui sendiri tanpa memuat ulang halaman.
    useEffect(() => {
        if (!hasRunning) {
            return;
        }

        const id = window.setInterval(
            () => router.reload({ only: ["jobs", "counts"] }),
            8000,
        );

        return () => window.clearInterval(id);
    }, [hasRunning]);

    const start = (target: AgentKey, mode: "ide" | "video" = "ide") => {
        if (!access.run) {
            requestAccess("ai_marketing.run");

            return;
        }
        setBriefMode(mode);
        setBriefNotes("");
        setBriefTarget(target);
    };

    // Dari Analisis Link: buka brief dengan catatan hasil analisis.
    const startFromAnalysis = (notes: string) => {
        if (!access.run) {
            requestAccess("ai_marketing.run");

            return;
        }
        setBriefMode("ide");
        setBriefNotes(notes);
        setBriefTarget("ari");
    };

    const changeView = (next: "tim" | "link") => {
        setView(next);
        const url = new URL(window.location.href);
        if (next === "link") {
            url.searchParams.set("tab", "link");
        } else {
            url.searchParams.delete("tab");
        }
        window.history.replaceState(window.history.state, "", url.toString());
    };

    const linkPending = linkAnalysis.items.filter(
        (i) => i.status === "antre" || i.status === "proses",
    ).length;

    const changeFilter = (key: FilterKey) =>
        router.get("/ai-marketing", key === "semua" ? {} : { status: key }, {
            preserveScroll: true,
            preserveState: true,
            replace: true,
            only: ["jobs", "filter", "counts"],
        });

    return (
        <>
            <Head title="AI Marketing Konten" />

            <div className="@container space-y-4 sm:space-y-6">
                <PageHeader
                    title="AI Marketing Konten"
                    description="Lima agent AI menyiapkan konten dari ide sampai skrip, lalu dikirim ke NOT."
                    actions={
                        <>
                            <button
                                type="button"
                                onClick={() =>
                                    openAssistantPanel({
                                        expand: true,
                                        prompt: "Ringkas hasil semua Agen AI SOP dan Tim AI Marketing beserta diagram",
                                    })
                                }
                                className={btn.secondary}
                            >
                                <Sparkles className="h-4 w-4" />
                                Bedah di Asisten AI
                            </button>
                            <a
                                href="/editor/buka?to=tim-ai"
                                className={btn.secondary}
                            >
                                <Clapperboard className="h-4 w-4" />
                                Buka Studio Editor AI
                            </a>
                            {access.demo ? (
                                <Link
                                    href="/ai-marketing/demo"
                                    className={btn.secondary}
                                >
                                    <Presentation />
                                    Mode Presentasi
                                </Link>
                            ) : null}
                            <button
                                type="button"
                                onClick={() => start("ari", "video")}
                                className={btn.secondary}
                            >
                                <Film />
                                Analisis video
                            </button>
                            <button
                                type="button"
                                onClick={() => start("ari", "ide")}
                                className={btn.primary}
                            >
                                <Sparkles />
                                Mulai pekerjaan
                            </button>
                        </>
                    }
                />

                {!aiReady ? (
                    <Callout
                        tone="danger"
                        icon={<TriangleAlert className="h-4 w-4" />}
                    >
                        <span className="font-semibold">AI belum diatur.</span>{" "}
                        {access.settings ? (
                            <>
                                Isi kunci AI di{" "}
                                <Link
                                    href="/settings"
                                    className="font-semibold underline"
                                >
                                    Setelan API
                                </Link>{" "}
                                supaya tim bisa bekerja.
                            </>
                        ) : (
                            "Minta Administrator mengisi kunci AI di Setelan API supaya tim bisa bekerja."
                        )}
                    </Callout>
                ) : null}

                {!access.run && view === "tim" ? (
                    <Callout
                        tone="info"
                        icon={<KeyRound className="h-4 w-4" />}
                    >
                        <div className="flex flex-wrap items-center justify-between gap-2">
                            <span>
                                Anda bisa melihat cara kerja tim. Untuk memulai
                                pekerjaan, minta izin Jalankan Tim AI Marketing
                                ke Administrator.
                            </span>
                            <button
                                type="button"
                                onClick={() =>
                                    requestAccess("ai_marketing.run")
                                }
                                className="rounded-lg bg-white px-2.5 py-1 text-xs font-semibold text-sky-800 ring-1 ring-sky-200 hover:bg-sky-100"
                            >
                                Minta akses
                            </button>
                        </div>
                    </Callout>
                ) : null}

                {access.run &&
                counts.perlu_dicek > 0 &&
                filter !== "perlu_dicek" ? (
                    <Callout
                        tone="warning"
                        icon={<CircleAlert className="h-4 w-4" />}
                    >
                        <div className="flex flex-wrap items-center justify-between gap-2">
                            <span>
                                <span className="font-semibold">
                                    {counts.perlu_dicek} pekerjaan perlu dicek.
                                </span>{" "}
                                Hasilnya belum dikirim ke NOT.
                            </span>
                            <button
                                type="button"
                                onClick={() => changeFilter("perlu_dicek")}
                                className="rounded-lg bg-white px-2.5 py-1 text-xs font-semibold text-amber-800 ring-1 ring-amber-200 hover:bg-amber-100"
                            >
                                Lihat sekarang
                            </button>
                        </div>
                    </Callout>
                ) : null}

                {incomplete ? (
                    <Callout
                        tone="warning"
                        icon={<CircleAlert className="h-4 w-4" />}
                    >
                        <div className="flex flex-wrap items-center justify-between gap-2">
                            <span>
                                <span className="font-semibold">
                                    Pegangan tim belum lengkap.
                                </span>{" "}
                                {!readiness.brand
                                    ? "Profil brand belum diisi. "
                                    : ""}
                                {readiness.products_filled} dari{" "}
                                {readiness.products_total} produk sudah punya
                                data klaim resmi. Selama belum lengkap, klaim
                                ditandai perlu dicek manusia.
                            </span>
                            {access.brand ? (
                                <button
                                    type="button"
                                    onClick={() => setShowBrand(true)}
                                    className="rounded-lg bg-white px-2.5 py-1 text-xs font-semibold text-amber-800 ring-1 ring-amber-200 hover:bg-amber-100"
                                >
                                    Lengkapi sekarang
                                </button>
                            ) : (
                                <span className="text-xs">
                                    Minta Owner melengkapinya.
                                </span>
                            )}
                        </div>
                    </Callout>
                ) : null}

                <Tabs
                    label="Bagian AI Marketing"
                    value={view}
                    onChange={changeView}
                    tabs={[
                        { key: "tim", label: "Tim AI", count: counts.semua },
                        {
                            key: "link",
                            label: "Analisis Link",
                            ...(linkPending > 0 ? { count: linkPending } : {}),
                        },
                    ]}
                />

                {view === "link" ? (
                    <LinkAnalysisPanel
                        data={linkAnalysis}
                        aiReady={aiReady}
                        maxDirectUploadBytes={maxDirectUploadBytes}
                        onCreateVersion={startFromAnalysis}
                    />
                ) : (
                <>
                <HowItWorks open={counts.semua === 0} />

                <div className="grid grid-cols-1 items-start gap-3.5 @4xl:grid-cols-[minmax(0,1fr)_20rem]">
                    <SectionCard
                        title={
                            access.seeAll ? "Pekerjaan tim" : "Pekerjaan saya"
                        }
                        subtitle={
                            access.seeAll
                                ? "Semua pekerjaan dari seluruh tim. Klik untuk melihat hasil tiap agent."
                                : "Pekerjaan yang Anda mulai dan hasil yang dikirim untuk Anda. Klik untuk melihat hasil tiap agent."
                        }
                    >
                        <Tabs
                            label="Saring pekerjaan"
                            value={filter}
                            onChange={changeFilter}
                            tabs={FILTERS.map((f) => ({
                                ...f,
                                count: counts[f.key],
                            }))}
                            className="mb-3"
                        />

                        {jobs.length > 0 ? (
                            <ul className="space-y-2">
                                {jobs.map((job) => (
                                    <JobRow key={job.id} job={job} />
                                ))}
                            </ul>
                        ) : counts.semua === 0 ? (
                            <div className="flex flex-col items-center gap-2 rounded-[10px] border border-dashed border-border-subtle px-4 py-10 text-center">
                                <AssistantAvatar size={44} shape="circle" className="shadow-xs ring-1 ring-navy/15" />
                                <p className="text-sm font-semibold text-text-primary">
                                    Belum ada pekerjaan
                                </p>
                                <p className="max-w-sm text-xs text-text-muted">
                                    Isi brief singkat, lalu lihat tim bekerja
                                    langkah demi langkah. Hasil setiap agent
                                    bisa dibaca dan dicek.
                                </p>
                                <div className="mt-1 flex flex-wrap justify-center gap-2">
                                    <button
                                        type="button"
                                        onClick={() => start("ari")}
                                        className={btn.primary}
                                    >
                                        <Sparkles />
                                        Mulai pekerjaan pertama
                                    </button>
                                    {access.demo ? (
                                        <Link
                                            href="/ai-marketing/demo"
                                            className={btn.secondary}
                                        >
                                            <Presentation />
                                            Lihat contoh
                                        </Link>
                                    ) : null}
                                </div>
                            </div>
                        ) : (
                            <p className="rounded-xl border border-dashed border-border-subtle px-4 py-8 text-center text-xs text-text-muted">
                                Tidak ada pekerjaan di bagian ini.
                            </p>
                        )}
                        {jobs.length >= 40 ? (
                            <p className="mt-2 text-center text-[11px] text-text-muted">
                                Menampilkan 40 pekerjaan terbaru.
                            </p>
                        ) : null}
                    </SectionCard>

                    <div className="space-y-3.5">
                        <SectionCard
                            title="Ringkasan"
                            subtitle="Klik angka untuk menyaring daftar pekerjaan."
                        >
                            <div className="grid grid-cols-2 gap-2">
                                <div className="rounded-xl bg-surface-muted/60 p-3">
                                    <p className="text-[11px] text-text-muted">
                                        Pekerjaan Anda hari ini
                                    </p>
                                    <p className="mt-0.5 text-lg font-semibold text-text-primary tabular-nums">
                                        {usage.today}
                                        <span className="text-xs font-medium text-text-muted">
                                            {" "}
                                            dari {usage.limit}
                                        </span>
                                    </p>
                                </div>
                                {SUMMARY.map((s) => (
                                    <button
                                        key={s.key}
                                        type="button"
                                        onClick={() => changeFilter(s.key)}
                                        className={`rounded-xl p-3 text-left transition ${
                                            filter === s.key
                                                ? "bg-navy/[0.07] ring-1 ring-navy/30"
                                                : "bg-surface-muted/60 hover:bg-navy/[0.05]"
                                        }`}
                                    >
                                        <p className="text-[11px] text-text-muted">
                                            {s.label}
                                        </p>
                                        <p className="mt-0.5 text-lg font-semibold text-text-primary tabular-nums">
                                            {counts[s.key]}
                                        </p>
                                    </button>
                                ))}
                            </div>
                        </SectionCard>

                        {access.brand ? (
                            <SectionCard
                                title="Pegangan tim"
                                subtitle="Data yang dibaca Cleo dan Ari supaya klaim tidak dikarang."
                            >
                                <dl className="space-y-1.5 text-xs">
                                    <div className="flex items-center justify-between gap-2">
                                        <dt className="text-text-muted">
                                            Profil brand
                                        </dt>
                                        <dd
                                            className={`font-semibold ${readiness.brand ? "text-emerald-700" : "text-amber-700"}`}
                                        >
                                            {readiness.brand
                                                ? "Sudah diisi"
                                                : "Belum diisi"}
                                        </dd>
                                    </div>
                                    <div className="flex items-center justify-between gap-2">
                                        <dt className="text-text-muted">
                                            Data klaim produk
                                        </dt>
                                        <dd
                                            className={`font-semibold ${missingFacts === 0 ? "text-emerald-700" : "text-amber-700"}`}
                                        >
                                            {readiness.products_filled} dari{" "}
                                            {readiness.products_total} lengkap
                                        </dd>
                                    </div>
                                </dl>
                                <div className="mt-3 flex flex-wrap gap-2">
                                    <button
                                        type="button"
                                        onClick={() => setShowBrand(true)}
                                        className={btn.secondary}
                                    >
                                        <BookCheck />
                                        Profil brand dan klaim
                                    </button>
                                    {access.settings && settings ? (
                                        <button
                                            type="button"
                                            onClick={() =>
                                                setShowSettings(true)
                                            }
                                            className={btn.secondary}
                                        >
                                            <Settings2 />
                                            Pengaturan
                                        </button>
                                    ) : null}
                                </div>
                            </SectionCard>
                        ) : null}
                    </div>
                </div>

                <SectionCard
                    title="Anggota tim"
                    subtitle="Lima agent AI bekerja berurutan, hasilnya dikirim ke NOT. Pilih sampai agent mana tim bekerja."
                >
                    <ol className="grid grid-cols-1 gap-2 @xl:grid-cols-2 @4xl:grid-cols-3">
                        {agents.map((a, i) => (
                            <TeamCard
                                key={a.key}
                                agent={a}
                                index={i}
                                onStart={start}
                            />
                        ))}
                        <li className="flex flex-col rounded-xl border border-emerald-200 bg-emerald-50/40 p-3">
                            <div className="flex items-start gap-3">
                                <span
                                    aria-hidden
                                    className="inline-flex h-12 w-12 shrink-0 items-center justify-center rounded-full bg-navy text-white"
                                >
                                    <ClipboardList className="h-5 w-5" />
                                </span>
                                <div className="min-w-0">
                                    <p className="text-[13px] font-semibold text-text-primary">
                                        6. Kirim ke NOT
                                        <span className="ml-1.5 text-xs font-medium text-text-muted">
                                            Otomatis
                                        </span>
                                    </p>
                                    <p className="text-xs text-navy italic">
                                        “Siapa yang memproduksi?”
                                    </p>
                                </div>
                            </div>
                            <p className="mt-2 text-xs leading-relaxed text-text-muted">
                                Hasil yang lolos audit Ari langsung menjadi
                                tugas di NOT untuk orang yang dipilih di brief,
                                lengkap dengan skrip dan klaim yang perlu dicek.
                            </p>
                            <p className="mt-1.5 text-[11px] leading-relaxed text-text-muted">
                                <span className="font-semibold text-text-primary">
                                    Bila belum lolos:
                                </span>{" "}
                                pembuat pekerjaan memilih minta revisi ke Nara
                                atau tetap kirim dengan catatan.
                            </p>
                            <div className="mt-auto flex items-center gap-2 pt-2.5">
                                <Send className="h-3.5 w-3.5 text-emerald-700" />
                                <span className="text-[11px] font-semibold text-emerald-800">
                                    {recipients.length} orang bisa dipilih, atau
                                    Semua Staf
                                </span>
                            </div>
                        </li>
                    </ol>
                </SectionCard>
                </>
                )}
            </div>

            {briefTarget ? (
                <BriefPanel
                    key={`${briefTarget}-${briefMode}`}
                    agents={agents}
                    products={products}
                    goals={goals}
                    platforms={platforms}
                    initialTarget={briefTarget}
                    initialMode={briefMode}
                    initialNotes={briefNotes}
                    canDemo={access.demo}
                    usage={usage}
                    aiReady={aiReady}
                    aiProvider={aiProvider}
                    maxDirectUploadBytes={maxDirectUploadBytes}
                    readiness={readiness}
                    recipients={recipients}
                    defaultRecipient={defaultRecipient}
                    onClose={() => setBriefTarget(null)}
                />
            ) : null}

            {showBrand && brand && productFacts ? (
                <BrandPanel
                    brand={brand}
                    facts={productFacts}
                    onClose={() => setShowBrand(false)}
                />
            ) : null}

            {showSettings && settings ? (
                <SettingsPanel
                    settings={settings}
                    agents={agents}
                    defaultModel={defaultModel}
                    onClose={() => setShowSettings(false)}
                />
            ) : null}
        </>
    );
}
