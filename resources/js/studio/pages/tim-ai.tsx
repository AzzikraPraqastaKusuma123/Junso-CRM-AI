import { Head, usePage } from "@inertiajs/react";
import { Clapperboard, ExternalLink } from "lucide-react";
import { useState } from "react";
import StudioShell from "@/studio/components/shell";
import type { SharedProps } from "@/studio/types";

type Production = { status: "diedit" | "dikirim"; by?: string };

type Job = {
    id: number;
    mode: "ide" | "video";
    product: string | null;
    finished_at: string | null;
    konten: {
        index: number;
        judul: string;
        platform: string;
        durasi_detik: number;
    }[];
    produksi: Record<string, Production>;
};

type Filter = "semua" | "baru" | "diedit" | "dikirim";

const FILTERS: { key: Filter; label: string }[] = [
    { key: "semua", label: "Semua" },
    { key: "baru", label: "Belum dibuat" },
    { key: "diedit", label: "Sedang diedit" },
    { key: "dikirim", label: "Terkirim" },
];

const tanggal = (iso: string | null) =>
    iso
        ? new Date(iso).toLocaleString("id-ID", {
              day: "numeric",
              month: "short",
              hour: "2-digit",
              minute: "2-digit",
          })
        : "";

/**
 * Halaman Skrip Tim AI: skrip yang sudah lolos audit di CRM, siap dijadikan video.
 * Satu klik menyusun proyek dari skrip tanpa memanggil AI lagi.
 */
export default function TimAi({
    jobs,
    projects,
    error,
    crmAiUrl,
}: {
    jobs: Job[];
    projects: Record<string, string>;
    error: string | null;
    crmAiUrl: string;
}) {
    const { flash } = usePage<SharedProps>().props;

    const [filter, setFilter] = useState<Filter>("semua");
    const status = (job: Job, index: number): Filter =>
        job.produksi?.[String(index)]?.status ??
        (projects[`${job.id}-${index}`] ? "diedit" : "baru");
    const all = jobs.flatMap((j) => j.konten.map((k) => status(j, k.index)));
    const shown = jobs
        .map((j) => ({
            ...j,
            konten: j.konten.filter(
                (k) => filter === "semua" || status(j, k.index) === filter,
            ),
        }))
        .filter((j) => j.konten.length > 0);

    return (
        <StudioShell
            title="Skrip Tim AI Marketing"
            subtitle="Skrip yang lolos audit Ari, siap diproduksi jadi video"
            actions={
                <a
                    href={crmAiUrl}
                    className="inline-flex h-9 items-center gap-1.5 rounded-lg border border-line-2 px-3 text-xs font-medium hover:bg-panel-3"
                >
                    <ExternalLink className="h-3.5 w-3.5" /> Buat skrip baru di
                    CRM
                </a>
            }
        >
            <Head title="Skrip Tim AI" />

            {flash?.error || error ? (
                <p
                    role="alert"
                    className="mb-5 rounded-lg border border-danger/50 bg-danger/10 p-3.5 text-sm text-red-100"
                >
                    {flash?.error || error}
                </p>
            ) : null}

            <ol className="grid gap-x-6 gap-y-4 rounded-xl border border-line bg-linear-to-r from-panel to-panel-2 p-5 text-xs leading-relaxed sm:grid-cols-2 lg:grid-cols-4">
                {[
                    "Tim AI Marketing di CRM menulis dan memeriksa skrip",
                    "Klik Buat video, timeline tersusun otomatis",
                    "Rekam sesuai daftar shot, rapikan, ekspor MP4",
                    "Kirim ke Upload Konten, setujui, lalu tayang otomatis",
                ].map((text, i) => (
                    <li key={i} className="flex gap-3">
                        <span className="flex h-7 w-7 shrink-0 items-center justify-center rounded-lg bg-brand/15 font-semibold text-brand">
                            {i + 1}
                        </span>
                        <span className="pt-0.5 text-muted">{text}</span>
                    </li>
                ))}
            </ol>

            {all.length > 0 ? (
                <div className="mt-8 flex w-fit flex-wrap gap-1 rounded-lg border border-line bg-panel p-1">
                    {FILTERS.map((f) => {
                        const count =
                            f.key === "semua"
                                ? all.length
                                : all.filter((s) => s === f.key).length;
                        return (
                            <button
                                key={f.key}
                                aria-pressed={filter === f.key}
                                onClick={() => setFilter(f.key)}
                                className={`rounded-md px-3 py-1.5 text-xs transition-colors ${filter === f.key ? "bg-panel-3 font-semibold" : "text-muted hover:text-white"}`}
                            >
                                {f.label}
                                <span className="ml-1.5 text-muted">
                                    {count}
                                </span>
                            </button>
                        );
                    })}
                </div>
            ) : null}

            {!error && jobs.length === 0 ? (
                <div className="mt-6 rounded-xl border border-dashed border-line-2 p-12 text-center text-sm text-muted">
                    Belum ada skrip yang lolos audit. Jalankan Tim AI Marketing
                    di CRM dulu.
                </div>
            ) : null}
            {jobs.length > 0 && shown.length === 0 ? (
                <p className="mt-4 rounded-xl border border-dashed border-line-2 p-12 text-center text-sm text-muted">
                    Tidak ada skrip dengan status ini.
                </p>
            ) : null}

            <div className="mt-4 space-y-5">
                {shown.map((job) => (
                    <section
                        key={job.id}
                        className="overflow-hidden rounded-xl border border-line bg-panel transition-colors hover:border-line-2"
                    >
                        <div className="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1 border-b border-line px-5 py-3.5">
                            <h2 className="text-sm font-semibold">
                                {job.product ?? "Tanpa produk"}
                            </h2>
                            <span className="text-xs text-muted">
                                {job.mode === "video"
                                    ? "Dari video mentah"
                                    : "Dari ide"}{" "}
                                · Pekerjaan #{job.id} ·{" "}
                                {tanggal(job.finished_at)}
                            </span>
                        </div>
                        <ul className="divide-y divide-line">
                            {job.konten.map((k) => {
                                const state = job.produksi?.[String(k.index)];
                                const projectId =
                                    projects[`${job.id}-${k.index}`];
                                return (
                                    <li
                                        key={k.index}
                                        className="flex flex-wrap items-center gap-x-5 gap-y-3 px-5 py-3.5 transition-colors hover:bg-panel-2/60"
                                    >
                                        <div className="min-w-0 flex-1 basis-60">
                                            <p className="truncate text-sm font-medium">
                                                {k.judul ||
                                                    `Konten ${k.index + 1}`}
                                            </p>
                                            <p className="mt-0.5 text-xs text-muted">
                                                {k.platform} · {k.durasi_detik}{" "}
                                                detik
                                            </p>
                                        </div>
                                        {state?.status === "dikirim" ? (
                                            <span className="flex items-center gap-2 text-xs text-emerald-300">
                                                <span className="h-2 w-2 rounded-full bg-emerald-400" />
                                                Sudah di Upload Konten
                                            </span>
                                        ) : state?.status === "diedit" ? (
                                            <span className="flex items-center gap-2 text-xs text-sky-300">
                                                <span className="h-2 w-2 rounded-full bg-sky-400" />
                                                Sedang diedit
                                                {state.by
                                                    ? ` oleh ${state.by}`
                                                    : ""}
                                            </span>
                                        ) : null}
                                        <a
                                            href={
                                                projectId
                                                    ? `/studio/proyek/${projectId}`
                                                    : `/studio/dari-tim-ai/${job.id}/${k.index}`
                                            }
                                            className={`inline-flex w-32 items-center justify-center gap-1.5 rounded-md px-3 py-2 text-xs font-semibold ${projectId ? "border border-line-2 bg-panel-2 hover:bg-panel-3" : "bg-brand text-navy hover:bg-brand-hover"}`}
                                        >
                                            <Clapperboard className="h-4 w-4" />
                                            {projectId
                                                ? "Lanjut edit"
                                                : "Buat video"}
                                        </a>
                                    </li>
                                );
                            })}
                        </ul>
                    </section>
                ))}
            </div>
        </StudioShell>
    );
}
