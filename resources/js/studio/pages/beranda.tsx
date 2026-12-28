import { Head, Link, router, usePage } from "@inertiajs/react";
import {
    ArrowRight,
    ChevronRight,
    Clapperboard,
    Download,
    FolderOpen,
    PenLine,
    Plug,
    Plus,
    ScrollText,
    Send,
    Sparkles,
    type LucideIcon,
} from "lucide-react";
import ProjectCard, { type ProjectRow } from "@/studio/components/project-card";
import StudioShell, {
    FORMATS,
    FormatThumb,
    useStudioShell,
} from "@/studio/components/shell";
import type { Command } from "@/studio/editor/command";
import type { SharedProps } from "@/studio/types";
import type { ReactNode } from "react";

type Ready = {
    job: number;
    index: number;
    judul: string;
    platform: string;
    durasi: number;
    product: string | null;
};

type Stats = { projects: number; ready: number; sent: number; claude: boolean };

const btnPrimary =
    "inline-flex h-10 items-center gap-2 rounded-lg bg-brand px-4 text-[13px] font-semibold text-navy shadow-[0_8px_24px_-10px_rgba(242,181,68,0.8),inset_0_1px_0_rgba(255,255,255,0.35)] transition-colors hover:bg-brand-hover";
const btnGhost =
    "inline-flex h-10 items-center gap-2 rounded-lg border border-white/10 bg-white/[0.04] px-4 text-[13px] font-medium text-white/90 backdrop-blur transition-colors hover:border-white/20 hover:bg-white/[0.08]";

function FormatCard({
    title,
    hint,
    badge,
    thumb,
    onClick,
    href,
    accent,
}: {
    title: string;
    hint: string;
    badge: string;
    thumb: Parameters<typeof FormatThumb>[0]["format"];
    onClick?: () => void;
    href?: string;
    accent?: boolean;
}) {
    const cls = `group relative flex flex-col overflow-hidden rounded-xl border text-left transition-all duration-300 hover:-translate-y-1 hover:shadow-[0_24px_48px_-24px_rgba(0,0,0,0.95)] ${accent ? "border-brand/30 bg-brand/[0.05] hover:border-brand/60" : "border-white/[0.08] bg-white/[0.03] hover:border-white/20 hover:bg-white/[0.06]"}`;
    const inner = (
        <>
            <span className="relative flex h-40 items-center justify-center">
                <span
                    aria-hidden
                    className="absolute inset-0 bg-[radial-gradient(circle_at_50%_55%,rgba(255,255,255,0.06),transparent_65%)] opacity-0 transition-opacity duration-300 group-hover:opacity-100"
                />
                <FormatThumb format={thumb} />
            </span>
            <span className="block border-t border-white/[0.06] px-4 py-3">
                <span className="flex items-center justify-between gap-2">
                    <span className="truncate text-[13px] font-semibold">
                        {title}
                    </span>
                    <span
                        className={`shrink-0 rounded px-1.5 py-px text-[10px] font-medium tabular-nums ${accent ? "bg-brand/15 text-brand" : "bg-white/[0.06] text-white/60"}`}
                    >
                        {badge}
                    </span>
                </span>
                <span className="mt-0.5 block truncate text-[11px] text-white/50">
                    {hint}
                </span>
            </span>
            <span className="absolute top-3 right-3 flex h-7 w-7 scale-90 items-center justify-center rounded-full bg-brand text-navy opacity-0 shadow-lg transition-all duration-200 group-hover:scale-100 group-hover:opacity-100">
                {accent ? (
                    <ArrowRight className="h-3.5 w-3.5" />
                ) : (
                    <Plus className="h-3.5 w-3.5" />
                )}
            </span>
        </>
    );
    return href ? (
        <Link href={href} className={cls}>
            {inner}
        </Link>
    ) : (
        <button type="button" onClick={onClick} className={cls}>
            {inner}
        </button>
    );
}

function Hero({ greet, first }: { greet: string; first: string }) {
    const { openCreate } = useStudioShell();
    return (
        <section className="relative overflow-hidden rounded-2xl border border-white/[0.08] bg-[#0d1224] p-6 shadow-[0_30px_80px_-40px_rgba(0,0,0,0.9)] lg:p-8">
            <span
                aria-hidden
                className="studio-grid pointer-events-none absolute inset-0"
            />
            <span
                aria-hidden
                className="pointer-events-none absolute -top-48 -left-24 h-96 w-[40rem] rounded-full bg-brand/[0.12] blur-[100px]"
            />
            <span
                aria-hidden
                className="pointer-events-none absolute -right-32 -bottom-56 h-[28rem] w-[36rem] rounded-full bg-indigo-500/[0.14] blur-[100px]"
            />
            <div className="relative flex flex-wrap items-end justify-between gap-6">
                <div className="max-w-xl">
                    <span className="inline-flex items-center gap-2 rounded-full border border-white/10 bg-white/[0.04] py-1 pr-3 pl-2.5 text-xs text-white/70">
                        <span className="h-1.5 w-1.5 rounded-full bg-emerald-400 shadow-[0_0_8px_rgba(52,211,153,0.9)]" />
                        {greet}
                        {first ? `, ${first}` : ""}
                    </span>
                    <h1 className="mt-4 text-[30px] leading-[1.15] font-semibold tracking-[-0.025em] lg:text-[34px]">
                        Mau buat apa{" "}
                        <span className="bg-linear-to-r from-[#ffd27a] to-brand bg-clip-text text-transparent">
                            hari ini?
                        </span>
                    </h1>
                    <p className="mt-2.5 text-sm leading-relaxed text-white/60">
                        Pilih format, kanvas dan timeline langsung siap. Atau
                        mulai dari skrip Tim AI supaya animasinya tersusun
                        sendiri.
                    </p>
                </div>
                <div className="flex flex-wrap gap-2">
                    <button
                        type="button"
                        onClick={() => openCreate()}
                        className={btnPrimary}
                    >
                        <Plus className="h-4 w-4" /> Proyek baru
                    </button>
                    <Link href="/studio/tim-ai" className={btnGhost}>
                        <Sparkles className="h-4 w-4 text-brand" /> Skrip Tim AI
                    </Link>
                </div>
            </div>
            <div className="relative mt-8 grid grid-cols-2 gap-3 md:grid-cols-3 xl:grid-cols-5">
                {FORMATS.map((f) => (
                    <FormatCard
                        key={f.key}
                        title={f.label}
                        hint={f.hint}
                        badge={f.aspect}
                        thumb={f.key}
                        onClick={() => openCreate(f.key)}
                    />
                ))}
                <FormatCard
                    title="Dari skrip Tim AI"
                    hint="Animasi tersusun otomatis"
                    badge="AI"
                    thumb="skrip"
                    href="/studio/tim-ai"
                    accent
                />
            </div>
        </section>
    );
}

function SectionHead({
    title,
    count,
    href,
    link,
}: {
    title: string;
    count?: number;
    href?: string;
    link?: string;
}) {
    return (
        <div className="mb-4 flex items-center justify-between gap-3">
            <h2 className="flex items-center gap-2 text-[15px] font-semibold tracking-tight">
                {title}
                {count ? (
                    <span className="rounded-full bg-white/[0.06] px-2 py-px text-[11px] font-medium text-muted tabular-nums">
                        {count}
                    </span>
                ) : null}
            </h2>
            {href ? (
                <Link
                    href={href}
                    className="group inline-flex items-center gap-1 text-xs font-medium text-muted hover:text-white"
                >
                    {link}
                    <ChevronRight className="h-3.5 w-3.5 transition-transform group-hover:translate-x-0.5" />
                </Link>
            ) : null}
        </div>
    );
}

function EmptyProjects() {
    const { openCreate } = useStudioShell();
    return (
        <div className="relative flex flex-col items-center overflow-hidden rounded-2xl border border-white/[0.07] bg-panel/60 px-6 py-12 text-center">
            <span
                aria-hidden
                className="studio-grid pointer-events-none absolute inset-0 opacity-60"
            />
            <div aria-hidden className="relative flex h-24 items-end">
                <span className="h-20 w-12 -rotate-12 rounded-lg bg-linear-to-br from-[#6d3df5]/70 to-[#c0398f]/60 ring-1 ring-white/10" />
                <span className="relative z-10 -mx-2 h-24 w-14 rounded-lg bg-linear-to-br from-[#2de2e6]/50 to-[#ff3b68]/50 shadow-xl ring-1 ring-white/15" />
                <span className="h-20 w-12 rotate-12 rounded-lg bg-linear-to-br from-[#1d4ed8]/70 to-[#0f766e]/60 ring-1 ring-white/10" />
            </div>
            <p className="relative mt-5 text-[15px] font-semibold">
                Belum ada proyek
            </p>
            <p className="relative mt-1 max-w-sm text-[13px] leading-relaxed text-muted">
                Proyek yang Anda buat muncul di sini, lengkap dengan sampulnya,
                supaya mudah dilanjutkan.
            </p>
            <div className="relative mt-5 flex flex-wrap justify-center gap-2">
                <button
                    type="button"
                    onClick={() => openCreate()}
                    className={btnPrimary}
                >
                    <Plus className="h-4 w-4" /> Proyek baru
                </button>
                <Link href="/studio/tim-ai" className={btnGhost}>
                    <Sparkles className="h-4 w-4 text-brand" /> Dari skrip Tim
                    AI
                </Link>
            </div>
        </div>
    );
}

function ReadyCard({ r }: { r: Ready }) {
    return (
        <a
            href={`/studio/dari-tim-ai/${r.job}/${r.index}`}
            className="group flex items-center gap-4 rounded-xl border border-white/[0.07] bg-panel p-3 pr-4 transition-all hover:-translate-y-0.5 hover:border-brand/40 hover:bg-panel-2"
        >
            <span className="relative flex h-16 w-9 shrink-0 items-center justify-center overflow-hidden rounded-md bg-linear-to-b from-[#3a2c0c] to-[#151007] ring-1 ring-white/10">
                <Clapperboard className="h-4 w-4 text-brand" />
            </span>
            <span className="min-w-0 flex-1">
                <span className="block truncate text-[13px] font-semibold">
                    {r.judul || `Konten ${r.index + 1}`}
                </span>
                <span className="mt-1.5 flex flex-wrap gap-1.5 text-[11px] text-muted">
                    <span className="max-w-40 truncate rounded bg-white/[0.05] px-1.5 py-px">
                        {r.product ?? "Tanpa produk"}
                    </span>
                    <span className="rounded bg-white/[0.05] px-1.5 py-px">
                        {r.platform}
                    </span>
                    <span className="rounded bg-white/[0.05] px-1.5 py-px tabular-nums">
                        {r.durasi} detik
                    </span>
                </span>
            </span>
            <span className="inline-flex shrink-0 items-center gap-1.5 rounded-lg bg-brand/10 px-3 py-2 text-xs font-semibold text-brand transition-colors group-hover:bg-brand group-hover:text-navy">
                Buat video <ArrowRight className="h-3.5 w-3.5" />
            </span>
        </a>
    );
}

function Card({
    title,
    children,
    action,
}: {
    title: string;
    children: ReactNode;
    action?: ReactNode;
}) {
    return (
        <section className="rounded-2xl border border-white/[0.07] bg-panel/80 p-5">
            <div className="flex items-center justify-between">
                <h3 className="text-[13px] font-semibold">{title}</h3>
                {action}
            </div>
            {children}
        </section>
    );
}

function StatRow({
    icon: Icon,
    label,
    value,
    href,
    tone,
}: {
    icon: LucideIcon;
    label: string;
    value: ReactNode;
    href: string;
    tone: string;
}) {
    return (
        <Link
            href={href}
            className="group -mx-2 flex items-center gap-3 rounded-lg px-2 py-2.5 transition-colors hover:bg-white/[0.04]"
        >
            <span
                className={`flex h-8 w-8 shrink-0 items-center justify-center rounded-lg ${tone}`}
            >
                <Icon className="h-4 w-4" />
            </span>
            <span className="min-w-0 flex-1 truncate text-[13px] text-white/80">
                {label}
            </span>
            <span className="text-[15px] font-semibold tabular-nums">
                {value}
            </span>
            <ChevronRight className="h-3.5 w-3.5 shrink-0 text-muted/60 transition-transform group-hover:translate-x-0.5 group-hover:text-white" />
        </Link>
    );
}

const FLOW: { icon: LucideIcon; title: string; body: string }[] = [
    {
        icon: Sparkles,
        title: "Skrip dari Tim AI",
        body: "Ditulis dan diaudit di AI Marketing CRM",
    },
    {
        icon: PenLine,
        title: "Edit di Studio",
        body: "Timeline animasi tersusun, isi dengan video",
    },
    {
        icon: Download,
        title: "Ekspor MP4",
        body: "Cek siap tayang lalu ekspor di laptop",
    },
    {
        icon: Send,
        title: "Kirim ke Upload Konten",
        body: "Disetujui, lalu tayang sesuai jadwal",
    },
];

const KEYS: [string, string][] = [
    ["Ctrl K", "Cari perintah"],
    ["Spasi", "Putar atau jeda"],
    ["S", "Belah klip"],
    ["F", "Layar penuh"],
];

/** Beranda Studio: pilih format, lanjutkan proyek, dan skrip Tim AI yang siap dibuat. */
export default function Beranda({
    recent,
    ready,
    stats,
}: {
    recent: ProjectRow[];
    ready: Ready[];
    stats: Stats;
}) {
    const { auth } = usePage<SharedProps>().props;
    const first = (auth.user?.name ?? "").split(/\s+/)[0];
    const hour = new Date().getHours();
    const greet =
        hour < 11
            ? "Selamat pagi"
            : hour < 15
              ? "Selamat siang"
              : hour < 18
                ? "Selamat sore"
                : "Selamat malam";

    // Proyek terbaru dan skrip siap ikut bisa dicari lewat Ctrl+K.
    const commands: Command[] = [
        ...recent.map((p) => ({
            id: `proyek-${p.id}`,
            group: "Proyek terbaru",
            label: p.title,
            hint: p.aspect,
            icon: FolderOpen,
            run: () => router.visit(`/studio/proyek/${p.id}`),
        })),
        ...ready.map((r) => ({
            id: `skrip-${r.job}-${r.index}`,
            group: "Skrip siap dibuat",
            label: r.judul || `Konten ${r.index + 1}`,
            icon: Clapperboard,
            keywords: r.product ?? "",
            run: () =>
                window.location.assign(
                    `/studio/dari-tim-ai/${r.job}/${r.index}`,
                ),
        })),
    ];

    return (
        <StudioShell title="Beranda" heading={false} commands={commands}>
            <Head title="Beranda" />

            <div className="grid gap-8 2xl:grid-cols-[minmax(0,1fr)_320px]">
                <div className="min-w-0 space-y-10">
                    <Hero greet={greet} first={first} />

                    <section>
                        <SectionHead
                            title="Lanjutkan edit"
                            count={recent.length}
                            href={recent.length ? "/studio/proyek" : undefined}
                            link="Semua proyek"
                        />
                        {recent.length ? (
                            <div className="grid grid-cols-[repeat(auto-fill,minmax(200px,1fr))] gap-4">
                                {recent.map((p) => (
                                    <ProjectCard key={p.id} project={p} />
                                ))}
                            </div>
                        ) : (
                            <EmptyProjects />
                        )}
                    </section>

                    <section>
                        <SectionHead
                            title="Skrip Tim AI siap dibuat"
                            count={stats.ready}
                            href={ready.length ? "/studio/tim-ai" : undefined}
                            link="Semua skrip"
                        />
                        {ready.length ? (
                            <div className="grid gap-3 lg:grid-cols-2">
                                {ready.map((r) => (
                                    <ReadyCard
                                        key={`${r.job}-${r.index}`}
                                        r={r}
                                    />
                                ))}
                            </div>
                        ) : (
                            <div className="flex flex-wrap items-center gap-4 rounded-xl border border-white/[0.07] bg-panel/60 p-4">
                                <span className="flex h-10 w-10 shrink-0 items-center justify-center rounded-lg bg-emerald-500/10 text-emerald-300">
                                    <ScrollText className="h-[18px] w-[18px]" />
                                </span>
                                <span className="min-w-0 flex-1">
                                    <span className="block text-[13px] font-medium">
                                        Semua skrip sudah dibuat jadi video
                                    </span>
                                    <span className="block text-xs text-muted">
                                        Skrip baru yang lolos audit Tim AI akan
                                        muncul di sini.
                                    </span>
                                </span>
                                <a href="/ai-marketing" className={btnGhost}>
                                    <Sparkles className="h-4 w-4 text-brand" />{" "}
                                    Buat skrip di AI Marketing
                                </a>
                            </div>
                        )}
                    </section>
                </div>

                <aside className="grid content-start gap-4 md:grid-cols-3 2xl:grid-cols-1">
                    <Card title="Ringkasan">
                        <div className="mt-2">
                            <StatRow
                                icon={FolderOpen}
                                label="Proyek saya"
                                value={stats.projects}
                                href="/studio/proyek"
                                tone="bg-sky-500/12 text-sky-300"
                            />
                            <StatRow
                                icon={ScrollText}
                                label="Skrip siap dibuat"
                                value={stats.ready}
                                href="/studio/tim-ai"
                                tone="bg-brand/12 text-brand"
                            />
                            <StatRow
                                icon={Send}
                                label="Terkirim ke Upload Konten"
                                value={stats.sent}
                                href="/studio/tim-ai"
                                tone="bg-emerald-500/12 text-emerald-300"
                            />
                            <StatRow
                                icon={Plug}
                                label="Connector Claude"
                                value={
                                    <span
                                        className={`inline-flex items-center gap-1.5 text-xs font-medium ${stats.claude ? "text-emerald-300" : "text-muted"}`}
                                    >
                                        <span
                                            className={`h-1.5 w-1.5 rounded-full ${stats.claude ? "bg-emerald-400" : "bg-muted/60"}`}
                                        />
                                        {stats.claude ? "Tersambung" : "Belum"}
                                    </span>
                                }
                                href="/studio/claude"
                                tone="bg-violet-500/12 text-violet-300"
                            />
                        </div>
                    </Card>

                    <Card title="Alur kerja">
                        <ol className="mt-4 space-y-0">
                            {FLOW.map((s, i) => (
                                <li
                                    key={s.title}
                                    className="relative flex gap-3 pb-4 last:pb-0"
                                >
                                    {i < FLOW.length - 1 ? (
                                        <span
                                            aria-hidden
                                            className="absolute top-8 bottom-0 left-[15px] w-px bg-linear-to-b from-white/15 to-white/[0.03]"
                                        />
                                    ) : null}
                                    <span className="relative flex h-8 w-8 shrink-0 items-center justify-center rounded-full border border-white/10 bg-panel-2 text-brand">
                                        <s.icon className="h-3.5 w-3.5" />
                                    </span>
                                    <span className="min-w-0 pt-0.5">
                                        <span className="block text-[13px] font-medium">
                                            {s.title}
                                        </span>
                                        <span className="block text-[11px] leading-relaxed text-muted">
                                            {s.body}
                                        </span>
                                    </span>
                                </li>
                            ))}
                        </ol>
                    </Card>

                    <Card title="Pintasan editor">
                        <dl className="mt-3 space-y-2">
                            {KEYS.map(([k, v]) => (
                                <div
                                    key={k}
                                    className="flex items-center justify-between text-[13px]"
                                >
                                    <dt className="text-white/75">{v}</dt>
                                    <dd>
                                        <kbd className="rounded-md border border-white/10 border-b-white/20 bg-panel-2 px-2 py-0.5 font-sans text-[11px] text-white/80">
                                            {k}
                                        </kbd>
                                    </dd>
                                </div>
                            ))}
                        </dl>
                    </Card>
                </aside>
            </div>
        </StudioShell>
    );
}
