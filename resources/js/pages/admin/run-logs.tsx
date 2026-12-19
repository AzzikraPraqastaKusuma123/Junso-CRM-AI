import { Head, router, usePage } from "@inertiajs/react";
import {
    Activity,
    AlertCircle,
    AlertTriangle,
    Check,
    CheckCircle2,
    ChevronDown,
    ChevronRight,
    Clock,
    Copy,
    Cpu,
    Database,
    Download,
    HardDrive,
    Info,
    Pause,
    Play,
    Search,
    Server,
    Terminal,
    Trash2,
} from "lucide-react";
import { useCallback, useEffect, useRef, useState } from "react";
import { PageHeader } from "@/components/ui";
import { formatDateTime } from "@/lib/format";
import type { SharedProps } from "@/types";

type LogEntry = {
    id: string;
    timestamp: string;
    timestamp_wib: string;
    env: string;
    level: string;
    severity: "error" | "warning" | "info" | "debug";
    message: string;
    trace: string;
};

type LogFileMeta = {
    name: string;
    size_bytes: number;
    updated_at: string | null;
};

type SyncRow = {
    id: number;
    channel_name: string;
    direction: string;
    topic: string;
    status: string;
    message: string;
    created_at: string | null;
};

type ActivityRow = {
    id: number;
    module: string;
    action: string;
    actor_name: string;
    message: string;
    created_at: string | null;
};

type ScheduleRow = {
    command: string;
    cadence: string;
    purpose: string;
};

type RunLogSnapshot = {
    runtime: {
        app_env: string;
        app_debug: boolean;
        php_version: string;
        laravel_version: string;
        timezone: string;
        server_time_wib: string;
        memory_usage_mb: number;
        memory_limit: string;
        db_ok: boolean;
        db_driver: string;
        db_latency_ms: number | null;
        scheduler_last_heartbeat_at: string | null;
        scheduler_age_minutes: number | null;
        scheduler_healthy: boolean;
        failed_jobs_count: number;
        queued_jobs_count: number;
        disk_free_gb: number | null;
        disk_total_gb: number | null;
    };
    files: LogFileMeta[];
    selected_file: string;
    file_meta: {
        size_bytes: number;
        updated_at: string | null;
        truncated: boolean;
        tail_kb: number;
    };
    summary: {
        total: number;
        errors: number;
        warnings: number;
        infos: number;
        debugs: number;
        testing_hidden: number;
    };
    entries: LogEntry[];
    total_matched: number;
    recent_syncs: SyncRow[];
    recent_activities: ActivityRow[];
    schedules: ScheduleRow[];
    generated_at: string;
};

type RunLogsProps = SharedProps & {
    snapshot: RunLogSnapshot;
    filters: {
        level: string;
        env: string;
        search: string;
        file: string;
    };
};

function formatFileSize(bytes: number): string {
    if (bytes >= 1_048_576) {
        return `${(bytes / 1_048_576).toFixed(2)} MB`;
    }
    if (bytes >= 1024) {
        return `${(bytes / 1024).toFixed(1)} KB`;
    }
    return `${bytes} B`;
}

function levelBadgeClass(severity: LogEntry["severity"]): string {
    switch (severity) {
        case "error":
            return "border-rose-500/40 bg-rose-500/20 text-rose-200";
        case "warning":
            return "border-amber-400/40 bg-amber-500/20 text-amber-200";
        case "info":
            return "border-sky-400/40 bg-sky-500/20 text-sky-200";
        default:
            return "border-slate-500/40 bg-slate-500/20 text-slate-300";
    }
}

function syncStatusClass(status: string): string {
    if (status === "success") {
        return "border-emerald-200 bg-emerald-50 text-emerald-700";
    }
    if (status === "failed") {
        return "border-rose-200 bg-rose-50 text-rose-700";
    }
    return "border-slate-200 bg-slate-50 text-slate-700";
}

export default function AdminRunLogs() {
    const { snapshot: initialSnapshot, filters: initialFilters } =
        usePage<RunLogsProps>().props;

    const [data, setData] = useState<RunLogSnapshot>(initialSnapshot);
    const [tab, setTab] = useState<"console" | "activity" | "schedules">(
        "console",
    );
    const [level, setLevel] = useState(initialFilters.level || "all");
    const [envFilter, setEnvFilter] = useState(initialFilters.env || "runtime");
    const [search, setSearch] = useState(initialFilters.search || "");
    const [selectedFile, setSelectedFile] = useState(
        initialFilters.file || initialSnapshot.selected_file || "laravel.log",
    );
    const [liveEnabled, setLiveEnabled] = useState(true);
    const [liveError, setLiveError] = useState(false);
    const [expandedIds, setExpandedIds] = useState<Record<string, boolean>>({});
    const [copiedId, setCopiedId] = useState<string | null>(null);
    const [confirmClear, setConfirmClear] = useState(false);
    const [clearing, setClearing] = useState(false);
    const inflightRef = useRef<AbortController | null>(null);

    useEffect(() => {
        setData(initialSnapshot);
    }, [initialSnapshot]);

    const fetchLive = useCallback(
        async (signal?: AbortSignal) => {
            if (!signal) {
                inflightRef.current?.abort();
                inflightRef.current = new AbortController();
            }
            const activeSignal = signal ?? inflightRef.current?.signal;
            const params = new URLSearchParams();
            params.set("level", level);
            params.set("env", envFilter);
            if (search.trim() !== "") {
                params.set("search", search.trim());
            }
            if (selectedFile !== "") {
                params.set("file", selectedFile);
            }
            try {
                const res = await fetch(
                    `/admin/run-logs/live?${params.toString()}`,
                    {
                        headers: { Accept: "application/json" },
                        credentials: "same-origin",
                        signal: activeSignal,
                    },
                );
                if (!res.ok) {
                    setLiveError(true);
                    return;
                }
                const json = (await res.json()) as RunLogSnapshot;
                setData(json);
                setLiveError(false);
            } catch (err) {
                if ((err as { name?: string })?.name !== "AbortError") {
                    setLiveError(true);
                }
            }
        },
        [level, envFilter, search, selectedFile],
    );

    useEffect(() => {
        return () => inflightRef.current?.abort();
    }, []);

    // Ambil ulang otomatis saat filter berubah (debounce ringan untuk pencarian)
    const firstRenderRef = useRef(true);
    useEffect(() => {
        if (firstRenderRef.current) {
            firstRenderRef.current = false;
            return;
        }
        const ctrl = new AbortController();
        const timer = window.setTimeout(() => {
            void fetchLive(ctrl.signal);
        }, 250);
        return () => {
            window.clearTimeout(timer);
            ctrl.abort();
        };
    }, [fetchLive]);

    // Auto-polling real-time setiap 5 detik di latar belakang saat tab browser aktif
    useEffect(() => {
        if (!liveEnabled) return;
        const timer = window.setInterval(() => {
            if (document.visibilityState === "visible") {
                void fetchLive();
            }
        }, 5000);
        return () => window.clearInterval(timer);
    }, [liveEnabled, fetchLive]);

    const toggleExpand = (id: string) => {
        setExpandedIds((prev) => ({ ...prev, [id]: !prev[id] }));
    };

    const copyEntry = (entry: LogEntry) => {
        const text = `[${entry.timestamp_wib}] ${entry.env}.${entry.level}: ${entry.message}${entry.trace ? `\n${entry.trace}` : ""}`;
        void navigator.clipboard?.writeText(text).then(() => {
            setCopiedId(entry.id);
            window.setTimeout(() => setCopiedId(null), 1800);
        });
    };

    const handleClearLog = () => {
        setClearing(true);
        router.post(
            "/admin/run-logs/clear",
            { file: selectedFile },
            {
                preserveScroll: true,
                onFinish: () => {
                    setClearing(false);
                    setConfirmClear(false);
                    void fetchLive();
                },
            },
        );
    };

    const rt = data.runtime;
    const downloadHref = `/admin/run-logs/download?file=${encodeURIComponent(data.selected_file)}`;

    return (
        <>
            <Head title="Log Run Aplikasi" />

            <div className="space-y-4">
                <PageHeader
                    title="Log Run Aplikasi"
                    description="Monitor log runtime server, error & warning Laravel, detak scheduler latar belakang, dan proses berjalan secara real-time."
                    actions={
                        <div className="flex flex-wrap items-center gap-2">
                            <span
                                className={`inline-flex h-9 items-center gap-1.5 rounded-xl border px-3 text-xs font-semibold ${
                                    liveError
                                        ? "border-amber-200 bg-amber-50 text-amber-800"
                                        : liveEnabled
                                          ? "border-emerald-200 bg-emerald-50 text-emerald-700"
                                          : "border-border-subtle bg-surface-muted text-text-muted"
                                }`}
                            >
                                <span
                                    className={`h-2 w-2 rounded-full ${
                                        liveError
                                            ? "bg-amber-500"
                                            : liveEnabled
                                              ? "animate-pulse bg-emerald-500"
                                              : "bg-slate-400"
                                    }`}
                                />
                                {liveError
                                    ? "Menyambung ulang..."
                                    : liveEnabled
                                      ? "Live · Auto 5 detik"
                                      : "Live Dijeda"}
                            </span>

                            <button
                                type="button"
                                onClick={() => setLiveEnabled((v) => !v)}
                                className="inline-flex h-9 items-center gap-1.5 rounded-xl border border-border-subtle bg-surface px-3 text-xs font-semibold text-text-primary shadow-2xs transition hover:bg-surface-muted"
                            >
                                {liveEnabled ? (
                                    <>
                                        <Pause className="h-3.5 w-3.5" />
                                        Jeda
                                    </>
                                ) : (
                                    <>
                                        <Play className="h-3.5 w-3.5 text-emerald-600" />
                                        Lanjut
                                    </>
                                )}
                            </button>

                            <a
                                href={downloadHref}
                                className="inline-flex h-9 items-center gap-1.5 rounded-xl border border-border-subtle bg-surface px-3 text-xs font-semibold text-text-primary shadow-2xs transition hover:bg-surface-muted"
                            >
                                <Download className="h-3.5 w-3.5" />
                                Unduh Log
                            </a>

                            {!confirmClear ? (
                                <button
                                    type="button"
                                    onClick={() => setConfirmClear(true)}
                                    className="inline-flex h-9 items-center gap-1.5 rounded-xl border border-rose-200 bg-rose-50 px-3 text-xs font-semibold text-rose-700 transition hover:bg-rose-100"
                                >
                                    <Trash2 className="h-3.5 w-3.5" />
                                    Bersihkan
                                </button>
                            ) : (
                                <div className="flex items-center gap-1.5 rounded-xl border border-rose-300 bg-rose-50 px-2 py-1">
                                    <button
                                        type="button"
                                        disabled={clearing}
                                        onClick={handleClearLog}
                                        className="rounded-lg bg-rose-600 px-2.5 py-1 text-xs font-semibold text-white hover:bg-rose-700 disabled:opacity-60"
                                    >
                                        {clearing
                                            ? "Membersihkan..."
                                            : "Ya, Kosongkan"}
                                    </button>
                                    <button
                                        type="button"
                                        disabled={clearing}
                                        onClick={() => setConfirmClear(false)}
                                        className="rounded-lg px-2 py-1 text-xs font-semibold text-text-muted hover:text-text-primary"
                                    >
                                        Batal
                                    </button>
                                </div>
                            )}
                        </div>
                    }
                />

                {/* Kartu Status Runtime Server, Database, Scheduler & Log */}
                <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-4">
                    <div className="rounded-2xl border border-border-subtle bg-surface p-4 shadow-2xs">
                        <div className="flex items-center justify-between gap-2">
                            <span className="text-[11px] font-semibold tracking-wide text-text-muted uppercase">
                                Server & Database
                            </span>
                            <span
                                className={`inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-[11px] font-semibold ${
                                    rt.db_ok
                                        ? "bg-emerald-50 text-emerald-700"
                                        : "bg-rose-50 text-rose-700"
                                }`}
                            >
                                <Database className="h-3 w-3" />
                                {rt.db_ok
                                    ? `${rt.db_latency_ms ?? 0} ms`
                                    : "Putus"}
                            </span>
                        </div>
                        <p className="mt-2 text-sm font-bold text-text-primary">
                            PHP {rt.php_version} · Laravel {rt.laravel_version}
                        </p>
                        <p className="mt-1 text-xs text-text-muted">
                            Mode:{" "}
                            <span className="font-semibold text-text-primary uppercase">
                                {rt.app_env}
                            </span>{" "}
                            · DB {rt.db_driver.toUpperCase()}
                        </p>
                    </div>

                    <div className="rounded-2xl border border-border-subtle bg-surface p-4 shadow-2xs">
                        <div className="flex items-center justify-between gap-2">
                            <span className="text-[11px] font-semibold tracking-wide text-text-muted uppercase">
                                Scheduler Background
                            </span>
                            <span
                                className={`inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-[11px] font-semibold ${
                                    rt.scheduler_healthy
                                        ? "bg-emerald-50 text-emerald-700"
                                        : "bg-amber-50 text-amber-800"
                                }`}
                            >
                                {rt.scheduler_healthy ? (
                                    <CheckCircle2 className="h-3 w-3" />
                                ) : (
                                    <Clock className="h-3 w-3" />
                                )}
                                {rt.scheduler_healthy
                                    ? "Aktif"
                                    : "Perlu Cron"}
                            </span>
                        </div>
                        <p className="mt-2 text-sm font-bold text-text-primary">
                            {rt.scheduler_age_minutes !== null
                                ? rt.scheduler_age_minutes === 0
                                    ? "Berjalan < 1 menit lalu"
                                    : `Detak ${rt.scheduler_age_minutes} menit lalu`
                                : "Belum ada detak cron"}
                        </p>
                        <p className="mt-1 text-xs text-text-muted tabular-nums">
                            Antrean: {rt.queued_jobs_count} · Gagal:{" "}
                            <span
                                className={
                                    rt.failed_jobs_count > 0
                                        ? "font-semibold text-rose-600"
                                        : ""
                                }
                            >
                                {rt.failed_jobs_count}
                            </span>
                        </p>
                    </div>

                    <div className="rounded-2xl border border-border-subtle bg-surface p-4 shadow-2xs">
                        <div className="flex items-center justify-between gap-2">
                            <span className="text-[11px] font-semibold tracking-wide text-text-muted uppercase">
                                Error & Peringatan
                            </span>
                            {data.summary.errors > 0 ? (
                                <AlertCircle className="h-4 w-4 text-rose-600" />
                            ) : (
                                <CheckCircle2 className="h-4 w-4 text-emerald-600" />
                            )}
                        </div>
                        <p className="mt-2 text-sm font-bold text-text-primary tabular-nums">
                            <span
                                className={
                                    data.summary.errors > 0
                                        ? "text-rose-700"
                                        : "text-emerald-700"
                                }
                            >
                                {data.summary.errors} error
                            </span>{" "}
                            ·{" "}
                            <span className="text-amber-700">
                                {data.summary.warnings} warning
                            </span>
                        </p>
                        <p className="mt-1 text-xs text-text-muted tabular-nums">
                            {data.summary.infos} info · {data.summary.total}{" "}
                            baris di {data.file_meta.tail_kb} KB terakhir
                        </p>
                    </div>

                    <div className="rounded-2xl border border-border-subtle bg-surface p-4 shadow-2xs">
                        <div className="flex items-center justify-between gap-2">
                            <span className="text-[11px] font-semibold tracking-wide text-text-muted uppercase">
                                File Log & Resource
                            </span>
                            <HardDrive className="h-4 w-4 text-navy" />
                        </div>
                        <p className="mt-2 truncate text-sm font-bold text-text-primary tabular-nums">
                            {data.selected_file} (
                            {formatFileSize(data.file_meta.size_bytes)})
                        </p>
                        <p className="mt-1 text-xs text-text-muted tabular-nums">
                            RAM {rt.memory_usage_mb} MB / {rt.memory_limit}
                            {rt.disk_free_gb !== null
                                ? ` · Disk sisa ${rt.disk_free_gb} GB`
                                : ""}
                        </p>
                    </div>
                </div>

                {/* Tab Navigasi */}
                <div className="flex flex-wrap items-center justify-between gap-2">
                    <div
                        role="tablist"
                        className="no-scrollbar inline-flex max-w-full overflow-x-auto rounded-xl border border-border-subtle bg-surface p-1 shadow-2xs"
                    >
                        {(
                            [
                                {
                                    key: "console",
                                    label: "Console Log Aplikasi",
                                    icon: Terminal,
                                },
                                {
                                    key: "activity",
                                    label: "Proses & Sinkron Berjalan",
                                    icon: Activity,
                                },
                                {
                                    key: "schedules",
                                    label: "Jadwal Cron Sistem",
                                    icon: Server,
                                },
                            ] as const
                        ).map((t) => {
                            const Icon = t.icon;
                            const active = tab === t.key;
                            return (
                                <button
                                    key={t.key}
                                    type="button"
                                    role="tab"
                                    aria-selected={active}
                                    onClick={() => setTab(t.key)}
                                    className={`inline-flex h-8 shrink-0 items-center gap-1.5 rounded-lg px-3 text-xs font-semibold whitespace-nowrap transition ${
                                        active
                                            ? "bg-navy text-white shadow-2xs"
                                            : "text-text-muted hover:bg-surface-muted hover:text-text-primary"
                                    }`}
                                >
                                    <Icon className="h-3.5 w-3.5" />
                                    {t.label}
                                </button>
                            );
                        })}
                    </div>

                    <span className="text-xs text-text-muted tabular-nums">
                        Waktu server: {rt.server_time_wib}
                    </span>
                </div>

                {/* TAB 1: CONSOLE LOG LARAVEL */}
                {tab === "console" && (
                    <div className="space-y-3">
                        <div className="flex flex-wrap items-center gap-2 rounded-2xl border border-border-subtle bg-surface p-3 text-xs shadow-2xs">
                            <div className="relative min-w-[200px] flex-1">
                                <Search className="pointer-events-none absolute top-1/2 left-3 h-3.5 w-3.5 -translate-y-1/2 text-text-muted" />
                                <input
                                    type="search"
                                    value={search}
                                    onChange={(e) => setSearch(e.target.value)}
                                    placeholder="Cari pesan error, route, controller, atau kata kunci..."
                                    className="h-9 w-full rounded-xl border border-border-subtle bg-surface-muted/60 pr-3 pl-8 text-xs text-text-primary outline-none focus:border-navy focus:bg-surface"
                                />
                            </div>

                            <div className="flex flex-wrap items-center gap-1">
                                {(
                                    [
                                        ["all", "Semua"],
                                        ["error", "Error"],
                                        ["warning", "Warning"],
                                        ["info", "Info"],
                                        ["debug", "Debug"],
                                    ] as const
                                ).map(([val, lbl]) => (
                                    <button
                                        key={val}
                                        type="button"
                                        onClick={() => setLevel(val)}
                                        className={`h-8 rounded-lg px-2.5 text-xs font-semibold transition ${
                                            level === val
                                                ? val === "error"
                                                    ? "bg-rose-600 text-white"
                                                    : val === "warning"
                                                      ? "bg-amber-500 text-white"
                                                      : "bg-navy text-white"
                                                : "bg-surface-muted text-text-muted hover:text-text-primary"
                                        }`}
                                    >
                                        {lbl}
                                    </button>
                                ))}
                            </div>

                            <select
                                value={envFilter}
                                onChange={(e) => setEnvFilter(e.target.value)}
                                aria-label="Filter lingkungan log"
                                className="h-9 rounded-xl border border-border-subtle bg-surface px-2.5 text-xs font-semibold text-text-primary outline-none focus:border-navy"
                            >
                                <option value="runtime">
                                    Runtime Aktif (tanpa test)
                                </option>
                                <option value="all">
                                    Semua (termasuk testing)
                                </option>
                                <option value="production">Production</option>
                                <option value="local">Local</option>
                                <option value="testing">Testing</option>
                            </select>

                            {data.files.length > 1 && (
                                <select
                                    value={selectedFile}
                                    onChange={(e) =>
                                        setSelectedFile(e.target.value)
                                    }
                                    aria-label="Pilih file log"
                                    className="h-9 rounded-xl border border-border-subtle bg-surface px-2.5 text-xs font-semibold text-text-primary outline-none focus:border-navy"
                                >
                                    {data.files.map((f) => (
                                        <option key={f.name} value={f.name}>
                                            {f.name} (
                                            {formatFileSize(f.size_bytes)})
                                        </option>
                                    ))}
                                </select>
                            )}
                        </div>

                        {/* Terminal Console View */}
                        <div className="overflow-hidden rounded-2xl border border-slate-800 bg-[#0B1120] text-slate-100 shadow-sm">
                            <div className="flex flex-wrap items-center justify-between gap-2 border-b border-slate-800/90 bg-[#0F172A] px-4 py-2.5 text-[11px]">
                                <div className="flex items-center gap-2 font-mono text-slate-300">
                                    <span className="h-2.5 w-2.5 rounded-full bg-rose-500/80" />
                                    <span className="h-2.5 w-2.5 rounded-full bg-amber-400/80" />
                                    <span className="h-2.5 w-2.5 rounded-full bg-emerald-400/80" />
                                    <span className="ml-1 font-semibold text-slate-200">
                                        storage/logs/{data.selected_file}
                                    </span>
                                    {data.file_meta.truncated && (
                                        <span className="rounded bg-slate-800 px-1.5 py-0.5 text-[10px] text-slate-400">
                                            tail {data.file_meta.tail_kb} KB
                                            terakhir
                                        </span>
                                    )}
                                </div>
                                <div className="flex items-center gap-3 text-slate-400 tabular-nums">
                                    <span>
                                        Menampilkan {data.entries.length} dari{" "}
                                        {data.total_matched} baris cocok
                                    </span>
                                    {data.file_meta.updated_at && (
                                        <span className="hidden sm:inline">
                                            Diubah:{" "}
                                            {formatDateTime(
                                                data.file_meta.updated_at,
                                            )}
                                        </span>
                                    )}
                                </div>
                            </div>

                            {data.entries.length === 0 ? (
                                <div className="flex flex-col items-center justify-center px-6 py-14 text-center">
                                    <CheckCircle2 className="mb-2.5 h-8 w-8 text-emerald-400" />
                                    <p className="text-sm font-semibold text-slate-100">
                                        Tidak ada catatan error / log pada
                                        filter ini
                                    </p>
                                    <p className="mt-1 max-w-md text-xs text-slate-400">
                                        Aplikasi berjalan normal. Buka tab{" "}
                                        <strong className="text-slate-200">
                                            Proses & Sinkron Berjalan
                                        </strong>{" "}
                                        untuk melihat aktivitas sinkron API &
                                        pekerjaan latar belakang secara
                                        real-time.
                                    </p>
                                </div>
                            ) : (
                                <div className="max-h-[62vh] divide-y divide-slate-800/80 overflow-y-auto font-mono text-xs">
                                    {data.entries.map((entry) => {
                                        const hasTrace =
                                            entry.trace.trim() !== "";
                                        const open = Boolean(
                                            expandedIds[entry.id],
                                        );
                                        return (
                                            <div
                                                key={entry.id}
                                                className="px-4 py-2.5 transition-colors hover:bg-slate-900/70"
                                            >
                                                <div className="flex items-start gap-2.5">
                                                    <button
                                                        type="button"
                                                        disabled={!hasTrace}
                                                        onClick={() =>
                                                            toggleExpand(
                                                                entry.id,
                                                            )
                                                        }
                                                        aria-label="Buka detail stack trace"
                                                        className={`mt-0.5 shrink-0 text-slate-400 ${
                                                            hasTrace
                                                                ? "hover:text-white"
                                                                : "cursor-default opacity-30"
                                                        }`}
                                                    >
                                                        {open ? (
                                                            <ChevronDown className="h-3.5 w-3.5" />
                                                        ) : (
                                                            <ChevronRight className="h-3.5 w-3.5" />
                                                        )}
                                                    </button>

                                                    <div className="min-w-0 flex-1">
                                                        <div className="flex flex-wrap items-center gap-1.5">
                                                            <span
                                                                className={`inline-flex items-center gap-1 rounded border px-1.5 py-0.5 text-[10px] font-bold tracking-wider uppercase ${levelBadgeClass(entry.severity)}`}
                                                            >
                                                                {entry.severity ===
                                                                "error" ? (
                                                                    <AlertCircle className="h-2.5 w-2.5" />
                                                                ) : entry.severity ===
                                                                  "warning" ? (
                                                                    <AlertTriangle className="h-2.5 w-2.5" />
                                                                ) : (
                                                                    <Info className="h-2.5 w-2.5" />
                                                                )}
                                                                {entry.level}
                                                            </span>
                                                            <span className="rounded bg-slate-800 px-1.5 py-0.5 text-[10px] font-medium text-slate-300">
                                                                {entry.env}
                                                            </span>
                                                            <span className="text-[11px] text-slate-400 tabular-nums">
                                                                {
                                                                    entry.timestamp_wib
                                                                }
                                                            </span>
                                                        </div>
                                                        <p className="mt-1 break-words text-[12px] leading-relaxed text-slate-100">
                                                            {entry.message}
                                                        </p>
                                                    </div>

                                                    <button
                                                        type="button"
                                                        onClick={() =>
                                                            copyEntry(entry)
                                                        }
                                                        title="Salin baris log"
                                                        className="shrink-0 rounded-lg border border-slate-700/80 bg-slate-800/70 p-1.5 text-slate-300 transition hover:bg-slate-700 hover:text-white"
                                                    >
                                                        {copiedId ===
                                                        entry.id ? (
                                                            <Check className="h-3.5 w-3.5 text-emerald-400" />
                                                        ) : (
                                                            <Copy className="h-3.5 w-3.5" />
                                                        )}
                                                    </button>
                                                </div>

                                                {hasTrace && open && (
                                                    <pre className="mt-2.5 ml-6 max-h-72 overflow-auto rounded-xl border border-slate-800 bg-slate-950/90 p-3 text-[11px] leading-relaxed whitespace-pre-wrap break-words text-slate-300">
                                                        {entry.trace}
                                                    </pre>
                                                )}
                                            </div>
                                        );
                                    })}
                                </div>
                            )}
                        </div>
                    </div>
                )}

                {/* TAB 2: PROSES SINKRON & AKTIVITAS BERJALAN */}
                {tab === "activity" && (
                    <div className="grid grid-cols-1 gap-4 xl:grid-cols-2">
                        <div className="overflow-hidden rounded-2xl border border-border-subtle bg-surface shadow-2xs">
                            <div className="flex items-center justify-between border-b border-border-subtle px-4 py-3">
                                <div className="flex items-center gap-2">
                                    <Cpu className="h-4 w-4 text-navy" />
                                    <h2 className="text-sm font-bold text-text-primary">
                                        Eksekusi Sinkron API Terbaru
                                    </h2>
                                </div>
                                <span className="text-xs text-text-muted tabular-nums">
                                    {data.recent_syncs.length} proses terakhir
                                </span>
                            </div>
                            <div className="max-h-[55vh] divide-y divide-border-subtle overflow-y-auto">
                                {data.recent_syncs.length === 0 ? (
                                    <p className="p-6 text-center text-xs text-text-muted">
                                        Belum ada catatan sinkronisasi.
                                    </p>
                                ) : (
                                    data.recent_syncs.map((row) => (
                                        <div
                                            key={row.id}
                                            className="px-4 py-2.5 text-xs"
                                        >
                                            <div className="flex flex-wrap items-center justify-between gap-2">
                                                <div className="flex items-center gap-1.5">
                                                    <span className="font-semibold text-text-primary">
                                                        {row.channel_name}
                                                    </span>
                                                    <span className="text-text-muted">
                                                        · {row.topic}
                                                    </span>
                                                </div>
                                                <span
                                                    className={`rounded-md border px-1.5 py-0.5 text-[10.5px] font-semibold ${syncStatusClass(row.status)}`}
                                                >
                                                    {row.status === "success"
                                                        ? "Berhasil"
                                                        : row.status ===
                                                            "failed"
                                                          ? "Gagal"
                                                          : row.status}
                                                </span>
                                            </div>
                                            {row.message && (
                                                <p className="mt-1 line-clamp-2 text-[11.5px] text-text-muted">
                                                    {row.message}
                                                </p>
                                            )}
                                            <p className="mt-1 text-[10.5px] text-text-muted/80 tabular-nums">
                                                {row.created_at}
                                            </p>
                                        </div>
                                    ))
                                )}
                            </div>
                        </div>

                        <div className="overflow-hidden rounded-2xl border border-border-subtle bg-surface shadow-2xs">
                            <div className="flex items-center justify-between border-b border-border-subtle px-4 py-3">
                                <div className="flex items-center gap-2">
                                    <Activity className="h-4 w-4 text-navy" />
                                    <h2 className="text-sm font-bold text-text-primary">
                                        Aktivitas Sistem & Pengguna Terbaru
                                    </h2>
                                </div>
                                <span className="text-xs text-text-muted tabular-nums">
                                    {data.recent_activities.length} aktivitas
                                </span>
                            </div>
                            <div className="max-h-[55vh] divide-y divide-border-subtle overflow-y-auto">
                                {data.recent_activities.length === 0 ? (
                                    <p className="p-6 text-center text-xs text-text-muted">
                                        Belum ada aktivitas tercatat.
                                    </p>
                                ) : (
                                    data.recent_activities.map((ev) => (
                                        <div
                                            key={ev.id}
                                            className="px-4 py-2.5 text-xs"
                                        >
                                            <div className="flex flex-wrap items-center justify-between gap-2">
                                                <span className="rounded-md bg-indigo-50 px-1.5 py-0.5 text-[10.5px] font-semibold text-navy">
                                                    {ev.module}
                                                </span>
                                                <span className="text-[10.5px] text-text-muted tabular-nums">
                                                    {ev.created_at}
                                                </span>
                                            </div>
                                            <p className="mt-1 text-[12px] text-text-primary">
                                                {ev.message}
                                            </p>
                                            <p className="mt-0.5 text-[11px] text-text-muted">
                                                Oleh: {ev.actor_name}
                                            </p>
                                        </div>
                                    ))
                                )}
                            </div>
                        </div>
                    </div>
                )}

                {/* TAB 3: JADWAL CRON SISTEM */}
                {tab === "schedules" && (
                    <div className="overflow-hidden rounded-2xl border border-border-subtle bg-surface shadow-2xs">
                        <div className="flex flex-wrap items-center justify-between gap-2 border-b border-border-subtle px-4 py-3">
                            <div>
                                <h2 className="text-sm font-bold text-text-primary">
                                    Daftar Tugas Otomatis (Laravel Scheduler)
                                </h2>
                                <p className="mt-0.5 text-xs text-text-muted">
                                    Semua proses berjalan otomatis di latar
                                    belakang ketika cron{" "}
                                    <code className="rounded bg-surface-muted px-1.5 py-0.5 font-mono text-[11px] text-navy">
                                        php artisan schedule:run
                                    </code>{" "}
                                    aktif setiap menit.
                                </p>
                            </div>
                            <span
                                className={`inline-flex items-center gap-1.5 rounded-full px-2.5 py-1 text-xs font-semibold ${
                                    rt.scheduler_healthy
                                        ? "bg-emerald-50 text-emerald-700"
                                        : "bg-amber-50 text-amber-800"
                                }`}
                            >
                                <span
                                    className={`h-2 w-2 rounded-full ${
                                        rt.scheduler_healthy
                                            ? "bg-emerald-500"
                                            : "bg-amber-500"
                                    }`}
                                />
                                {rt.scheduler_healthy
                                    ? "Scheduler Aktif"
                                    : "Menunggu Detak Cron"}
                            </span>
                        </div>
                        <div className="overflow-x-auto">
                            <table className="w-full text-left text-xs">
                                <thead className="border-b border-border-subtle bg-surface-muted/60 text-[11px] font-semibold text-text-muted uppercase">
                                    <tr>
                                        <th className="px-4 py-2.5">
                                            Perintah
                                        </th>
                                        <th className="px-4 py-2.5">
                                            Interval
                                        </th>
                                        <th className="px-4 py-2.5">Fungsi</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-border-subtle">
                                    {data.schedules.map((job) => (
                                        <tr
                                            key={job.command}
                                            className="hover:bg-surface-muted/40"
                                        >
                                            <td className="px-4 py-2.5 font-mono font-semibold whitespace-nowrap text-navy">
                                                {job.command}
                                            </td>
                                            <td className="px-4 py-2.5 whitespace-nowrap">
                                                <span className="rounded-md bg-surface-muted px-2 py-0.5 font-semibold text-text-primary">
                                                    {job.cadence}
                                                </span>
                                            </td>
                                            <td className="px-4 py-2.5 text-text-muted">
                                                {job.purpose}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    </div>
                )}
            </div>
        </>
    );
}
