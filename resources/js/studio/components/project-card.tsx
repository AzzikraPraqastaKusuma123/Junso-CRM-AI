import { Link } from "@inertiajs/react";
import { Film, History, Play, Trash2, UserRound, X } from "lucide-react";
import { useEffect, useState } from "react";
import { loadCover } from "@/studio/editor/cover";
import type { ProjectHistoryEntry } from "@/studio/editor/types";

export type ProjectRow = {
    id: string;
    title: string;
    aspect: string;
    duration: number;
    revision?: number;
    owner: string | null;
    created_by_name?: string | null;
    created_by_role?: string | null;
    created_at?: string | null;
    updated_by_name?: string | null;
    updated_by_role?: string | null;
    updated_at: string | null;
    mine?: boolean;
    history?: ProjectHistoryEntry[];
};

const clock = (sec: number) =>
    `${Math.floor(sec / 60)}:${String(Math.floor(sec % 60)).padStart(2, "0")}`;

const FORMAT_NAME: Record<string, string> = {
    "9:16": "Tegak",
    "1:1": "Kotak",
    "16:9": "Lebar",
};

const ACTION_BADGE: Record<string, { label: string; cls: string }> = {
    dibuat: {
        label: "Dibuat",
        cls: "border-emerald-500/30 bg-emerald-500/15 text-emerald-300",
    },
    skrip_tim_ai: {
        label: "Skrip Tim AI",
        cls: "border-brand/40 bg-brand/15 text-brand",
    },
    claude_ai: {
        label: "Claude AI",
        cls: "border-violet-400/40 bg-violet-500/15 text-violet-200",
    },
    judul_diubah: {
        label: "Judul diubah",
        cls: "border-sky-400/35 bg-sky-500/15 text-sky-200",
    },
    diubah: {
        label: "Diedit",
        cls: "border-amber-400/35 bg-amber-500/15 text-amber-200",
    },
    kirim_crm: {
        label: "Kirim ke CRM",
        cls: "border-teal-400/35 bg-teal-500/15 text-teal-200",
    },
};

/** Sampul proyek dari laptop ini. Proyek yang belum pernah dibuka di sini memakai bentuk rasionya. */
function Cover({ project }: { project: ProjectRow }) {
    const [url, setUrl] = useState<string | null>(null);
    const [loading, setLoading] = useState(true);
    useEffect(() => {
        let made = "";
        let alive = true;
        void loadCover(project.id)
            .then((file) => {
                if (!file || !alive) return;
                made = URL.createObjectURL(file);
                setUrl(made);
            })
            .finally(() => alive && setLoading(false));
        return () => {
            alive = false;
            if (made) URL.revokeObjectURL(made);
        };
    }, [project.id]);
    const shape =
        project.aspect === "9:16"
            ? "h-24 w-[54px]"
            : project.aspect === "16:9"
              ? "h-[72px] w-32"
              : "h-20 w-20";
    return (
        <div className="relative flex aspect-[4/3] items-center justify-center overflow-hidden bg-[radial-gradient(circle_at_50%_30%,#1b2235,var(--color-stage)_75%)]">
            {loading ? (
                <span className="absolute inset-0 animate-pulse bg-panel-2" />
            ) : url ? (
                <img
                    src={url}
                    alt=""
                    className="h-full w-full object-contain transition-transform duration-300 group-hover:scale-[1.03]"
                />
            ) : (
                <span
                    className={`flex items-center justify-center rounded-lg bg-linear-to-b from-[#252d42] to-[#161b29] shadow-[0_12px_28px_-12px_rgba(0,0,0,0.9)] ring-1 ring-white/10 transition-transform duration-300 group-hover:scale-[1.05] ${shape}`}
                >
                    <Film className="h-5 w-5 text-white/30" />
                </span>
            )}
            <span className="pointer-events-none absolute inset-0 flex items-center justify-center bg-black/40 opacity-0 transition-opacity group-hover:opacity-100">
                <span className="flex h-11 w-11 items-center justify-center rounded-full bg-brand text-navy shadow-xl">
                    <Play className="ml-0.5 h-5 w-5 fill-current" />
                </span>
            </span>
            <span className="absolute top-2 left-2 rounded-md bg-black/60 px-1.5 text-[10px] leading-5 font-medium text-white/85 ring-1 ring-white/10 backdrop-blur">
                {FORMAT_NAME[project.aspect] ?? project.aspect} ·{" "}
                {project.aspect}
            </span>
            <span className="absolute right-2 bottom-2 rounded-md bg-black/60 px-1.5 text-[10px] leading-5 font-medium text-white/85 tabular-nums ring-1 ring-white/10 backdrop-blur">
                {clock(project.duration)}
            </span>
        </div>
    );
}

/** Modal riwayat pembuat dan perubahan satu proyek. */
function ProjectHistoryModal({
    project,
    onClose,
}: {
    project: ProjectRow;
    onClose: () => void;
}) {
    const creatorName = project.created_by_name ?? project.owner ?? "Tim Junso";
    const updaterName = project.updated_by_name ?? creatorName;
    const history = project.history ?? [];

    return (
        <div
            role="dialog"
            aria-modal="true"
            aria-label="Riwayat proyek"
            className="fixed inset-0 z-50 flex items-center justify-center bg-black/75 p-4 backdrop-blur-xs"
            onClick={onClose}
        >
            <div
                className="flex max-h-[85dvh] w-full max-w-lg flex-col overflow-hidden rounded-xl border border-line-2 bg-panel shadow-2xl"
                onClick={(e) => e.stopPropagation()}
            >
                <header className="flex items-start justify-between gap-3 border-b border-line px-4 py-3.5">
                    <div className="min-w-0">
                        <p className="flex items-center gap-1.5 text-[11px] font-semibold text-brand uppercase">
                            <History className="h-3.5 w-3.5" />
                            Riwayat Proyek
                        </p>
                        <h3 className="mt-0.5 line-clamp-2 text-[13.5px] leading-snug font-semibold">
                            {project.title}
                        </h3>
                    </div>
                    <button
                        type="button"
                        onClick={onClose}
                        aria-label="Tutup riwayat"
                        className="flex h-9 w-9 shrink-0 items-center justify-center rounded-md text-muted hover:bg-panel-3 hover:text-white sm:h-8 sm:w-8"
                    >
                        <X className="h-4 w-4" />
                    </button>
                </header>

                <div className="grid grid-cols-1 gap-2 border-b border-line bg-panel-2/60 px-4 py-3 text-xs sm:grid-cols-2">
                    <div>
                        <p className="text-[11px] text-muted">Dibuat oleh</p>
                        <p className="mt-0.5 font-semibold text-white">
                            {creatorName}
                            {project.created_by_role ? (
                                <span className="ml-1.5 font-normal text-muted">
                                    ({project.created_by_role})
                                </span>
                            ) : null}
                        </p>
                        {project.created_at ? (
                            <p className="text-[11px] text-muted">
                                {project.created_at}
                            </p>
                        ) : null}
                    </div>
                    <div>
                        <p className="text-[11px] text-muted">
                            Terakhir diubah
                        </p>
                        <p className="mt-0.5 font-semibold text-white">
                            {updaterName}
                        </p>
                        <p className="text-[11px] text-muted">
                            {project.updated_at ?? "-"}
                            {project.revision
                                ? ` · Revisi #${project.revision}`
                                : ""}
                        </p>
                    </div>
                </div>

                <div className="min-h-0 flex-1 overflow-y-auto px-4 py-3">
                    {history.length === 0 ? (
                        <p className="py-6 text-center text-xs text-muted">
                            Dibuat oleh {creatorName}
                            {project.created_at
                                ? ` pada ${project.created_at}`
                                : ""}
                            . Perubahan berikutnya akan otomatis tercatat di
                            sini.
                        </p>
                    ) : (
                        <ol className="divide-y divide-line">
                            {history.map((entry, idx) => {
                                const badge = ACTION_BADGE[entry.action] ?? {
                                    label: entry.action,
                                    cls: "border-line-2 bg-panel-3 text-muted",
                                };
                                return (
                                    <li
                                        key={`${entry.at}-${idx}`}
                                        className="flex items-start gap-2.5 py-2.5 first:pt-0 last:pb-0"
                                    >
                                        <span
                                            className={`mt-0.5 shrink-0 rounded border px-1.5 py-0.5 text-[10px] font-semibold ${badge.cls}`}
                                        >
                                            {badge.label}
                                        </span>
                                        <div className="min-w-0 flex-1">
                                            <p className="text-xs font-medium text-white">
                                                {entry.actor_name}
                                                <span className="ml-1.5 text-[11px] font-normal text-muted">
                                                    {entry.actor_role}
                                                </span>
                                            </p>
                                            <p className="mt-0.5 text-xs text-muted">
                                                {entry.summary}
                                            </p>
                                        </div>
                                        <div className="shrink-0 text-right text-[10.5px] tabular-nums text-muted">
                                            <div>{entry.at}</div>
                                            {entry.revision ? (
                                                <div>Rev #{entry.revision}</div>
                                            ) : null}
                                        </div>
                                    </li>
                                );
                            })}
                        </ol>
                    )}
                </div>

                <footer className="flex items-center justify-end gap-2 border-t border-line px-4 py-3">
                    <button
                        type="button"
                        onClick={onClose}
                        className="rounded-lg border border-line-2 px-3 py-1.5 text-xs font-medium text-muted hover:bg-panel-3 hover:text-white"
                    >
                        Tutup
                    </button>
                    <Link
                        href={`/studio/proyek/${project.id}`}
                        className="rounded-lg bg-brand px-3.5 py-1.5 text-xs font-semibold text-navy hover:bg-brand-hover"
                    >
                        Buka editor
                    </Link>
                </footer>
            </div>
        </div>
    );
}

/** Kartu proyek dengan sampul, pembuat, riwayat perubahan, dan waktu terakhir diubah. */
export default function ProjectCard({
    project,
    onDelete,
}: {
    project: ProjectRow;
    onDelete?: (p: ProjectRow) => void;
}) {
    const [historyOpen, setHistoryOpen] = useState(false);
    const creatorName = project.created_by_name ?? project.owner ?? "Tim Junso";
    const updaterName = project.updated_by_name ?? creatorName;
    const historyCount = project.history?.length ?? 0;

    return (
        <>
            <article className="group flex flex-col overflow-hidden rounded-xl border border-white/[0.07] bg-panel transition-all duration-200 hover:-translate-y-0.5 hover:border-white/15 hover:shadow-[0_24px_48px_-24px_rgba(0,0,0,0.95)]">
                <Link
                    href={`/studio/proyek/${project.id}`}
                    className="block flex-1"
                >
                    <Cover project={project} />
                    <div className="border-t border-white/[0.05] p-3.5 pb-2.5">
                        <h3
                            className="line-clamp-2 text-[13px] leading-snug font-semibold"
                            title={project.title}
                        >
                            {project.title}
                        </h3>
                        <div className="mt-1.5 flex items-center gap-1.5 text-[11.5px] text-white/85">
                            <UserRound className="h-3.5 w-3.5 shrink-0 text-brand" />
                            <span className="truncate font-medium">
                                {creatorName}
                            </span>
                            {project.created_by_role ? (
                                <span className="shrink-0 rounded bg-white/[0.06] px-1.5 py-px text-[10px] text-muted">
                                    {project.created_by_role}
                                </span>
                            ) : null}
                        </div>
                        <p className="mt-1 truncate text-[11px] text-muted">
                            {updaterName !== creatorName
                                ? `Diubah ${updaterName} · `
                                : "Diubah "}
                            {project.updated_at ?? "-"}
                            {project.revision
                                ? ` · Rev #${project.revision}`
                                : ""}
                        </p>
                    </div>
                </Link>
                <div className="flex items-center justify-between gap-2 border-t border-white/[0.05] bg-panel-2/40 px-3 py-2">
                    <button
                        type="button"
                        onClick={() => setHistoryOpen(true)}
                        className="inline-flex items-center gap-1.5 rounded-md border border-white/10 bg-panel px-2 py-1 text-[11px] font-medium text-white/85 transition-colors hover:border-brand/50 hover:text-brand"
                    >
                        <History className="h-3.5 w-3.5" />
                        Riwayat
                        {historyCount > 0 ? (
                            <span className="rounded bg-white/[0.07] px-1 text-[10px] tabular-nums text-muted">
                                {historyCount}
                            </span>
                        ) : null}
                    </button>
                    {onDelete ? (
                        <button
                            type="button"
                            onClick={() => onDelete(project)}
                            title="Hapus proyek"
                            aria-label={`Hapus proyek ${project.title}`}
                            className="flex h-7 w-7 items-center justify-center rounded-md text-muted hover:bg-panel-3 hover:text-red-300"
                        >
                            <Trash2 className="h-3.5 w-3.5" />
                        </button>
                    ) : project.mine === false ? (
                        <span className="text-[10px] text-muted">
                            Lihat saja
                        </span>
                    ) : null}
                </div>
            </article>
            {historyOpen ? (
                <ProjectHistoryModal
                    project={project}
                    onClose={() => setHistoryOpen(false)}
                />
            ) : null}
        </>
    );
}
