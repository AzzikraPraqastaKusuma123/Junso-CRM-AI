import { Head, Link, router, usePage } from "@inertiajs/react";
import { FolderOpen, Plus, Search, Sparkles } from "lucide-react";
import { useMemo, useState } from "react";
import ProjectCard, { type ProjectRow } from "@/studio/components/project-card";
import type { Command } from "@/studio/editor/command";
import StudioShell, { useStudioShell } from "@/studio/components/shell";
import type { SharedProps } from "@/studio/types";

const FILTERS = [
    { value: "semua", label: "Semua" },
    { value: "9:16", label: "Tegak 9:16" },
    { value: "1:1", label: "Kotak 1:1" },
    { value: "16:9", label: "Lebar 16:9" },
];

function Empty() {
    const { openCreate } = useStudioShell();
    return (
        <div className="flex flex-col items-center rounded-2xl border border-white/[0.07] bg-panel/60 px-6 py-16 text-center">
            <span className="flex h-14 w-14 items-center justify-center rounded-2xl bg-brand/10 text-brand ring-1 ring-brand/20">
                <FolderOpen className="h-7 w-7" />
            </span>
            <p className="mt-4 font-semibold">Belum ada proyek</p>
            <p className="mt-1 max-w-sm text-sm text-muted">
                Mulai dari format kosong, atau dari skrip Tim AI supaya video
                animasinya langsung tersusun.
            </p>
            <div className="mt-5 flex flex-wrap justify-center gap-2">
                <button
                    onClick={() => openCreate()}
                    className="inline-flex h-10 items-center gap-2 rounded-lg bg-brand px-4 text-sm font-semibold text-navy hover:bg-brand-hover"
                >
                    <Plus className="h-4 w-4" /> Buat baru
                </button>
                <Link
                    href="/studio/tim-ai"
                    className="inline-flex h-10 items-center gap-2 rounded-lg border border-line-2 px-4 text-sm font-medium hover:bg-panel-3"
                >
                    <Sparkles className="h-4 w-4 text-brand" /> Dari skrip Tim
                    AI
                </Link>
            </div>
        </div>
    );
}

/** Daftar semua proyek dengan cari, saring format, pembuat, dan urutan. */
export default function ProjectsIndex({
    projects,
    canSeeAll = false,
}: {
    projects: ProjectRow[];
    canSeeAll?: boolean;
}) {
    const { auth } = usePage<SharedProps>().props;
    const [q, setQ] = useState("");
    const [aspect, setAspect] = useState("semua");
    const [creator, setCreator] = useState("semua");
    const [sort, setSort] = useState("baru");
    const [deletingId, setDeletingId] = useState<string | null>(null);

    const isTeamView =
        canSeeAll ||
        auth.user?.role === "owner" ||
        auth.user?.role === "administrator";

    const creators = useMemo(() => {
        const names = new Set<string>();
        projects.forEach((p) => {
            const name = (p.created_by_name ?? p.owner ?? "").trim();
            if (name) names.add(name);
        });
        return Array.from(names).sort((a, b) => a.localeCompare(b, "id"));
    }, [projects]);

    const remove = (p: ProjectRow) => {
        if (deletingId !== null) return;
        if (
            confirm(
                `Hapus proyek "${p.title}"? File mentah di laptop ini juga tidak dipakai lagi.`,
            )
        ) {
            router.delete(`/studio/proyek/${p.id}`, {
                onStart: () => setDeletingId(p.id),
                onFinish: () => setDeletingId(null),
            });
        }
    };

    // Server sudah mengurutkan dari yang terakhir diubah.
    const shown = projects.filter((p) => {
        const creatorName = p.created_by_name ?? p.owner ?? "";
        return (
            (aspect === "semua" || p.aspect === aspect) &&
            (creator === "semua" || creatorName === creator) &&
            `${p.title} ${creatorName} ${p.updated_by_name ?? ""}`
                .toLowerCase()
                .includes(q.trim().toLowerCase())
        );
    });
    if (sort === "nama")
        shown.sort((a, b) => a.title.localeCompare(b.title, "id"));

    // Semua proyek bisa dibuka lewat Ctrl+K.
    const commands: Command[] = projects.map((p) => ({
        id: `proyek-${p.id}`,
        group: "Proyek",
        label: p.title,
        hint: p.created_by_name ?? p.owner ?? p.aspect,
        icon: FolderOpen,
        keywords: `${p.created_by_name ?? p.owner ?? ""} ${p.aspect}`,
        run: () => router.visit(`/studio/proyek/${p.id}`),
    }));

    return (
        <StudioShell
            title={isTeamView ? "Proyek tim" : "Proyek saya"}
            subtitle={`${projects.length} proyek tersimpan`}
            commands={commands}
        >
            <Head title="Proyek" />

            {projects.length === 0 ? (
                <Empty />
            ) : (
                <>
                    <div className="flex flex-wrap items-center gap-3">
                        <div
                            role="group"
                            aria-label="Saring format"
                            className="flex overflow-x-auto rounded-lg border border-white/[0.07] bg-panel p-1"
                        >
                            {FILTERS.map((f) => {
                                const count =
                                    f.value === "semua"
                                        ? projects.length
                                        : projects.filter(
                                              (p) => p.aspect === f.value,
                                          ).length;
                                return (
                                    <button
                                        key={f.value}
                                        aria-pressed={aspect === f.value}
                                        onClick={() => setAspect(f.value)}
                                        className={`rounded-md px-3 py-1.5 text-xs whitespace-nowrap transition-colors ${aspect === f.value ? "bg-panel-3 font-semibold text-white" : "text-muted hover:text-white"}`}
                                    >
                                        {f.label}
                                        <span className="ml-1.5 text-muted tabular-nums">
                                            {count}
                                        </span>
                                    </button>
                                );
                            })}
                        </div>
                        <div className="flex flex-1 flex-wrap items-center justify-end gap-2">
                            <label className="flex h-9 min-w-[180px] flex-1 items-center gap-2 rounded-lg border border-white/[0.07] bg-panel px-3 text-[13px] transition-colors focus-within:border-brand sm:max-w-72">
                                <Search className="h-4 w-4 shrink-0 text-muted" />
                                <input
                                    aria-label="Cari proyek"
                                    value={q}
                                    onChange={(e) => setQ(e.target.value)}
                                    placeholder="Cari nama proyek atau pembuat"
                                    className="min-w-0 flex-1 bg-transparent outline-none"
                                />
                            </label>
                            {creators.length > 1 || isTeamView ? (
                                <select
                                    aria-label="Saring pembuat"
                                    value={creator}
                                    onChange={(e) => setCreator(e.target.value)}
                                    className="h-9 rounded-lg border border-white/[0.07] bg-panel px-2.5 text-[13px]"
                                >
                                    <option value="semua">Semua pembuat</option>
                                    {creators.map((name) => (
                                        <option key={name} value={name}>
                                            {name}
                                        </option>
                                    ))}
                                </select>
                            ) : null}
                            <select
                                aria-label="Urutkan"
                                value={sort}
                                onChange={(e) => setSort(e.target.value)}
                                className="h-9 rounded-lg border border-white/[0.07] bg-panel px-2.5 text-[13px]"
                            >
                                <option value="baru">Terakhir diubah</option>
                                <option value="nama">Nama A sampai Z</option>
                            </select>
                        </div>
                    </div>

                    {shown.length === 0 ? (
                        <div className="mt-5 rounded-xl border border-dashed border-line-2 p-12 text-center text-sm text-muted">
                            Tidak ada proyek yang cocok.{" "}
                            <button
                                className="font-medium text-brand hover:underline"
                                onClick={() => {
                                    setQ("");
                                    setAspect("semua");
                                    setCreator("semua");
                                }}
                            >
                                Tampilkan semua
                            </button>
                        </div>
                    ) : (
                        <div className="mt-6 grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4">
                            {shown.map((p) => (
                                <ProjectCard
                                    key={p.id}
                                    project={p}
                                    onDelete={p.mine ? remove : undefined}
                                />
                            ))}
                        </div>
                    )}
                </>
            )}
        </StudioShell>
    );
}
