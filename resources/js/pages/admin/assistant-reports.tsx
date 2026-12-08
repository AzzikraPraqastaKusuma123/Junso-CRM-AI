import { Head, router, usePage } from "@inertiajs/react";
import { CheckCircle2, ChevronDown, LifeBuoy } from "lucide-react";
import { useState } from "react";
import { PageHeader, Tabs, btn } from "@/components/ui";
import { formatDateTime } from "@/lib/format";
import type { SharedProps } from "@/types";

type Report = {
    id: number;
    user: string | null;
    role: string | null;
    message: string;
    page: string | null;
    transcript: Array<{ role: "user" | "assistant"; text: string }>;
    admin_note: string | null;
    resolver: string | null;
    created_at: string | null;
    resolved_at: string | null;
};

type Props = SharedProps & {
    status: "open" | "resolved";
    counts: { open: number; resolved: number };
    reports: Report[];
};

export default function AssistantReports() {
    const { status, counts, reports } = usePage<Props>().props;

    return (
        <>
            <Head title="Laporan Asisten" />

            <div className="space-y-3.5">
                <PageHeader
                    title="Laporan Asisten"
                    description="Masalah yang dilaporkan pengguna lewat asisten AI. Balasan Anda muncul di chat asisten milik pelapor."
                />

                <Tabs
                    label="Status laporan"
                    value={status}
                    onChange={(next) =>
                        router.get(
                            "/admin/assistant-reports",
                            next === "open" ? {} : { status: next },
                            { preserveState: true, replace: true },
                        )
                    }
                    tabs={[
                        {
                            key: "open",
                            label: "Perlu ditangani",
                            count: counts.open,
                        },
                        {
                            key: "resolved",
                            label: "Selesai",
                            count: counts.resolved,
                        },
                    ]}
                />

                {reports.length === 0 ? (
                    <div className="flex flex-col items-center gap-2 rounded-2xl border border-dashed border-border-subtle bg-surface px-4 py-12 text-center">
                        <LifeBuoy className="h-6 w-6 text-text-muted" />
                        <p className="text-[13px] text-text-muted">
                            {status === "open"
                                ? "Tidak ada laporan yang menunggu. Semua aman."
                                : "Belum ada laporan yang diselesaikan."}
                        </p>
                    </div>
                ) : (
                    <div className="space-y-2.5">
                        {reports.map((r) => (
                            <ReportCard key={r.id} report={r} />
                        ))}
                    </div>
                )}
            </div>
        </>
    );
}

function ReportCard({ report }: { report: Report }) {
    const [showTranscript, setShowTranscript] = useState(false);
    const [note, setNote] = useState("");
    const [busy, setBusy] = useState(false);
    const open = report.resolved_at === null;

    const resolve = () => {
        setBusy(true);
        router.patch(
            `/admin/assistant-reports/${report.id}`,
            { admin_note: note.trim() || null },
            { preserveScroll: true, onFinish: () => setBusy(false) },
        );
    };

    return (
        <article className="rounded-2xl border border-border-subtle bg-surface p-4 shadow-xs">
            <div className="flex flex-wrap items-start justify-between gap-2">
                <div className="min-w-0">
                    <p className="text-[13px] font-semibold text-text-primary">
                        {report.user ?? "Pengguna terhapus"}
                        {report.role && (
                            <span className="ml-1.5 rounded-md bg-surface-muted px-1.5 py-px text-[11px] font-medium text-text-muted">
                                {report.role}
                            </span>
                        )}
                    </p>
                    <p className="mt-0.5 text-xs text-text-muted">
                        {formatDateTime(report.created_at)}
                        {report.page && <> · halaman {report.page}</>}
                    </p>
                </div>
                {!open && (
                    <span className="inline-flex items-center gap-1 rounded-md bg-emerald-50 px-2 py-0.5 text-[11px] font-semibold text-emerald-700">
                        <CheckCircle2 className="h-3.5 w-3.5" /> Selesai
                    </span>
                )}
            </div>

            <p className="mt-3 text-[13px] whitespace-pre-line text-text-primary">
                {report.message}
            </p>

            {report.transcript.length > 0 && (
                <div className="mt-3">
                    <button
                        type="button"
                        onClick={() => setShowTranscript((v) => !v)}
                        className="inline-flex items-center gap-1 text-xs font-medium text-navy"
                    >
                        <ChevronDown
                            className={`h-3.5 w-3.5 transition-transform ${showTranscript ? "rotate-180" : ""}`}
                        />
                        {showTranscript ? "Sembunyikan" : "Lihat"} percakapan (
                        {report.transcript.length} pesan)
                    </button>
                    {showTranscript && (
                        <div className="mt-2 max-h-80 space-y-1.5 overflow-y-auto rounded-xl bg-surface-muted/60 p-2.5">
                            {report.transcript.map((m, i) => (
                                <div
                                    key={i}
                                    className={`rounded-lg px-2.5 py-1.5 text-xs whitespace-pre-line ${
                                        m.role === "user"
                                            ? "ml-6 bg-navy/[0.07] text-text-primary"
                                            : "mr-6 bg-surface text-text-primary"
                                    }`}
                                >
                                    <span className="mb-0.5 block text-[10px] font-semibold text-text-muted uppercase">
                                        {m.role === "user"
                                            ? "Pengguna"
                                            : "Asisten"}
                                    </span>
                                    {m.text}
                                </div>
                            ))}
                        </div>
                    )}
                </div>
            )}

            {open ? (
                <div className="mt-3 flex flex-col gap-2 border-t border-border-subtle pt-3 sm:flex-row sm:items-end">
                    <label className="min-w-0 flex-1">
                        <span className="mb-1 block text-xs font-medium text-text-muted">
                            Balasan untuk pelapor (opsional)
                        </span>
                        <textarea
                            value={note}
                            onChange={(e) => setNote(e.target.value)}
                            rows={2}
                            maxLength={2000}
                            placeholder="Contoh: Kunci API sudah diperbarui, silakan coba lagi."
                            className="w-full rounded-lg border border-border-subtle bg-surface px-3 py-2 text-[13px] focus:border-navy focus:outline-none"
                        />
                    </label>
                    <button
                        type="button"
                        onClick={resolve}
                        disabled={busy}
                        className={btn.primary}
                    >
                        <CheckCircle2 /> Tandai selesai
                    </button>
                </div>
            ) : (
                <div className="mt-3 rounded-xl bg-emerald-50/60 px-3 py-2 text-xs text-emerald-900">
                    <span className="font-semibold">
                        {report.resolver ?? "Admin"} ·{" "}
                        {formatDateTime(report.resolved_at)}
                    </span>
                    {report.admin_note && (
                        <p className="mt-0.5 whitespace-pre-line">
                            {report.admin_note}
                        </p>
                    )}
                </div>
            )}
        </article>
    );
}
