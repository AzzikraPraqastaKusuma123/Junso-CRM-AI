import { Head, Link, router, usePage } from "@inertiajs/react";
import {
    AlertTriangle,
    ArrowUpRight,
    CheckCircle2,
    RefreshCw,
    ShieldAlert,
    ShieldCheck,
} from "lucide-react";
import { useState } from "react";
import { PageHeader, SectionCard, btn } from "@/components/ui";
import { formatDateTime } from "@/lib/format";
import type { Paginated, SharedProps, SystemAlertItem } from "@/types";

type AdminAlertsPageProps = SharedProps & {
    alerts: Paginated<SystemAlertItem>;
    stats: {
        open: number;
        critical: number;
        warning: number;
        resolved_7d: number;
    };
    channels: Array<{ code: string; name: string }>;
    filters: {
        status: "open" | "resolved" | "all";
        severity: "all" | "critical" | "warning" | "info";
        channel: string;
    };
};

export default function AdminAlertsPage() {
    const { alerts, stats, channels, filters } =
        usePage<AdminAlertsPageProps>().props;
    const [busyKey, setBusyKey] = useState<string | null>(null);

    const navigate = (next: Partial<AdminAlertsPageProps["filters"]>) => {
        router.get(
            "/admin/alerts",
            { ...filters, ...next },
            { preserveState: true, preserveScroll: true },
        );
    };

    const runPost = (key: string, url: string) => {
        router.post(
            url,
            {},
            {
                preserveScroll: true,
                onStart: () => setBusyKey(key),
                onFinish: () => setBusyKey(null),
            },
        );
    };

    return (
        <>
            <Head title="Alert Sistem dan Kesehatan API" />

            <div className="space-y-4 sm:space-y-6">
                <PageHeader
                    title="Alert Sistem dan Kesehatan API"
                    description="Peringatan saat API, webhook, push stok, atau token bermasalah."
                    actions={
                        <>
                            <button
                                type="button"
                                disabled={busyKey !== null}
                                onClick={() =>
                                    runPost(
                                        "check-health",
                                        "/admin/alerts/check-health",
                                    )
                                }
                                className={btn.primary}
                            >
                                <RefreshCw
                                    className={
                                        busyKey === "check-health"
                                            ? "animate-spin"
                                            : ""
                                    }
                                />
                                {busyKey === "check-health"
                                    ? "Mengecek..."
                                    : "Cek Kesehatan Sekarang"}
                            </button>
                            {stats.open > 0 && (
                                <button
                                    type="button"
                                    disabled={busyKey !== null}
                                    onClick={() =>
                                        runPost(
                                            "resolve-all",
                                            "/admin/alerts/resolve-all",
                                        )
                                    }
                                    className={btn.secondary}
                                >
                                    <CheckCircle2 />
                                    Tandai Semua Selesai
                                </button>
                            )}
                        </>
                    }
                />

                {/* 4 Ringkasan Alert */}
                <div className="junso-kpi-grid grid grid-cols-2 gap-px overflow-hidden rounded-[10px] border border-border-subtle bg-border-subtle lg:grid-cols-4">
                    <div className="min-w-0 bg-surface p-3.5 sm:px-5 sm:py-4">
                        <p className="text-[12px] font-medium text-text-muted">Alert Aktif</p>
                        <p
                            className={`mt-1.5 text-[20px] leading-none font-semibold tracking-[-0.02em] tabular-nums sm:text-[28px] ${stats.open > 0 ? "text-danger" : "text-success"}`}
                        >
                            {stats.open}
                        </p>
                        <p className="mt-1.5 text-[12px] text-text-muted">
                            {stats.open === 0
                                ? "Semua koneksi sehat"
                                : "Perlu dicek Administrator"}
                        </p>
                    </div>
                    <div className="min-w-0 bg-surface p-3.5 sm:px-5 sm:py-4">
                        <p className="text-[12px] font-medium text-text-muted">
                            Tingkat Kritis
                        </p>
                        <p className="mt-1.5 text-[20px] leading-none font-semibold tracking-[-0.02em] text-danger tabular-nums sm:text-[28px]">
                            {stats.critical}
                        </p>
                        <p className="mt-1.5 text-[12px] text-text-muted">
                            Token mati / sinkron gagal / webhook ditolak
                        </p>
                    </div>
                    <div className="min-w-0 bg-surface p-3.5 sm:px-5 sm:py-4">
                        <p className="text-[12px] font-medium text-text-muted">Peringatan</p>
                        <p className="mt-1.5 text-[20px] leading-none font-semibold tracking-[-0.02em] text-amber-700 tabular-nums sm:text-[28px]">
                            {stats.warning}
                        </p>
                        <p className="mt-1.5 text-[12px] text-text-muted">
                            Token segera habis / scope analitik
                        </p>
                    </div>
                    <div className="min-w-0 bg-surface p-3.5 sm:px-5 sm:py-4">
                        <p className="text-[12px] font-medium text-text-muted">
                            Selesai (7 hari)
                        </p>
                        <p className="mt-1.5 text-[20px] leading-none font-semibold tracking-[-0.02em] text-success tabular-nums sm:text-[28px]">
                            {stats.resolved_7d}
                        </p>
                        <p className="mt-1.5 text-[12px] text-text-muted">
                            Pulih otomatis dan ditangani
                        </p>
                    </div>
                </div>

                {/* Filter */}
                <SectionCard title="Filter Gangguan">
                    <div className="flex flex-wrap items-center gap-2">
                        <div className="inline-flex rounded-xl border border-border-subtle bg-surface-muted/60 p-0.5 text-xs">
                            {(
                                [
                                    { key: "open", label: "Aktif" },
                                    { key: "resolved", label: "Selesai" },
                                    { key: "all", label: "Semua" },
                                ] as const
                            ).map((opt) => (
                                <button
                                    key={opt.key}
                                    type="button"
                                    onClick={() =>
                                        navigate({ status: opt.key })
                                    }
                                    className={`rounded-lg px-3 py-1.5 font-medium transition-colors ${
                                        filters.status === opt.key
                                            ? "bg-navy text-white"
                                            : "text-text-muted hover:text-text-primary"
                                    }`}
                                >
                                    {opt.label}
                                </button>
                            ))}
                        </div>

                        <select
                            aria-label="Filter tingkat"
                            value={filters.severity}
                            onChange={(e) =>
                                navigate({
                                    severity: e.target
                                        .value as AdminAlertsPageProps["filters"]["severity"],
                                })
                            }
                            className="h-9 rounded-lg border border-border-subtle bg-surface px-3 text-[14px] sm:text-[13px] text-text-primary outline-none focus:border-navy"
                        >
                            <option value="all">Semua tingkat</option>
                            <option value="critical">Kritis</option>
                            <option value="warning">Peringatan</option>
                            <option value="info">Info</option>
                        </select>

                        <select
                            aria-label="Filter kanal"
                            value={filters.channel}
                            onChange={(e) =>
                                navigate({ channel: e.target.value })
                            }
                            className="h-9 rounded-lg border border-border-subtle bg-surface px-3 text-[14px] sm:text-[13px] text-text-primary outline-none focus:border-navy"
                        >
                            <option value="all">Semua kanal</option>
                            {channels.map((c) => (
                                <option key={c.code} value={c.code}>
                                    {c.name}
                                </option>
                            ))}
                            <option value="system">Sistem</option>
                        </select>

                        <Link
                            href="/settings"
                            className="ml-auto text-xs font-semibold text-navy hover:underline"
                        >
                            Atur notifikasi Telegram / Email →
                        </Link>
                    </div>
                </SectionCard>

                {/* Daftar Insiden */}
                {alerts.data.length === 0 ? (
                    <div className="flex flex-col items-center justify-center rounded-[10px] border border-emerald-200 bg-emerald-50/50 px-6 py-12 text-center">
                        <ShieldCheck className="h-10 w-10 text-emerald-600" />
                        <p className="mt-3 text-sm font-semibold text-emerald-950">
                            {filters.status === "open"
                                ? "Tidak ada gangguan aktif saat ini"
                                : "Tidak ada data alert pada filter ini"}
                        </p>
                        <p className="mt-1 max-w-md text-xs text-emerald-800/80">
                            CRM memantau API, Webhook, push stok, dan masa aktif
                            token secara otomatis. Begitu ada gangguan, alert
                            akan langsung muncul di sini dan di banner atas.
                        </p>
                    </div>
                ) : (
                    <div className="space-y-3">
                        {alerts.data.map((alert) => {
                            const isOpen = alert.status === "open";
                            const isCritical = alert.severity === "critical";

                            return (
                                <div
                                    key={alert.id}
                                    className={`rounded-[10px] border p-4 shadow-xs ${
                                        !isOpen
                                            ? "border-border-subtle bg-surface/80"
                                            : isCritical
                                              ? "border-rose-200 bg-rose-50/50"
                                              : "border-amber-200 bg-amber-50/50"
                                    }`}
                                >
                                    <div className="flex flex-wrap items-start justify-between gap-3">
                                        <div className="min-w-0 flex-1 space-y-1.5">
                                            <div className="flex flex-wrap items-center gap-2 text-[11px] font-semibold">
                                                <span
                                                    className={`inline-flex items-center gap-1 rounded-full px-2.5 py-0.5 ${
                                                        !isOpen
                                                            ? "bg-emerald-100 text-emerald-800"
                                                            : isCritical
                                                              ? "bg-rose-600 text-white"
                                                              : "bg-amber-500 text-white"
                                                    }`}
                                                >
                                                    {!isOpen ? (
                                                        <CheckCircle2 className="h-3 w-3" />
                                                    ) : isCritical ? (
                                                        <ShieldAlert className="h-3 w-3" />
                                                    ) : (
                                                        <AlertTriangle className="h-3 w-3" />
                                                    )}
                                                    {!isOpen
                                                        ? "Selesai"
                                                        : isCritical
                                                          ? "Kritis"
                                                          : "Peringatan"}
                                                </span>
                                                <span className="rounded-full bg-surface px-2.5 py-0.5 text-text-primary ring-1 ring-border-subtle">
                                                    {alert.channel_name}
                                                </span>
                                                <span className="font-mono text-text-muted">
                                                    {alert.code}
                                                </span>
                                                {alert.occurrences > 1 && (
                                                    <span className="rounded-full bg-rose-100 px-2 py-0.5 text-rose-800 tabular-nums">
                                                        Terjadi{" "}
                                                        {alert.occurrences}x
                                                    </span>
                                                )}
                                            </div>

                                            <h3 className="text-sm font-semibold text-text-primary">
                                                {alert.title}
                                            </h3>

                                            <p className="text-xs leading-relaxed text-text-primary/90">
                                                {alert.message}
                                            </p>

                                            {alert.action_hint && (
                                                <p className="rounded-xl border border-border-subtle bg-surface px-3 py-2 text-xs text-text-muted">
                                                    <strong className="text-text-primary">
                                                        Langkah perbaikan:{" "}
                                                    </strong>
                                                    {alert.action_hint}
                                                </p>
                                            )}

                                            <div className="flex flex-wrap gap-x-4 gap-y-1 pt-0.5 text-[11px] text-text-muted">
                                                <span>
                                                    Terakhir:{" "}
                                                    {formatDateTime(
                                                        alert.last_occurred_at,
                                                    )}
                                                </span>
                                                <span>
                                                    Pertama:{" "}
                                                    {formatDateTime(
                                                        alert.first_occurred_at,
                                                    )}
                                                </span>
                                                {alert.notified_at && (
                                                    <span>
                                                        Terkirim keluar:{" "}
                                                        {formatDateTime(
                                                            alert.notified_at,
                                                        )}
                                                    </span>
                                                )}
                                                {!isOpen &&
                                                    alert.resolution_note && (
                                                        <span className="text-emerald-700">
                                                            Catatan:{" "}
                                                            {
                                                                alert.resolution_note
                                                            }
                                                        </span>
                                                    )}
                                            </div>
                                        </div>

                                        <div className="flex shrink-0 flex-wrap items-center gap-2">
                                            {alert.action_url && (
                                                <Link
                                                    href={alert.action_url}
                                                    className="inline-flex h-8 items-center gap-1 rounded-lg border border-border-subtle bg-surface px-3 text-xs font-semibold text-navy hover:border-navy"
                                                >
                                                    Buka Halaman
                                                    <ArrowUpRight className="h-3.5 w-3.5" />
                                                </Link>
                                            )}
                                            {isOpen && (
                                                <button
                                                    type="button"
                                                    disabled={busyKey !== null}
                                                    onClick={() =>
                                                        runPost(
                                                            `resolve-${alert.id}`,
                                                            `/admin/alerts/${alert.id}/resolve`,
                                                        )
                                                    }
                                                    className="inline-flex h-8 items-center gap-1 rounded-lg bg-emerald-600 px-3 text-xs font-semibold text-white hover:bg-emerald-700 disabled:opacity-60"
                                                >
                                                    <CheckCircle2 className="h-3.5 w-3.5" />
                                                    Tandai Selesai
                                                </button>
                                            )}
                                        </div>
                                    </div>
                                </div>
                            );
                        })}
                    </div>
                )}

                {alerts.last_page > 1 && (
                    <div className="flex flex-wrap items-center justify-center gap-1.5 pt-2">
                        {alerts.links.map((link, idx) => (
                            <Link
                                key={idx}
                                href={link.url ?? "#"}
                                preserveScroll
                                className={`rounded-lg px-3 py-1.5 text-xs font-medium ${
                                    link.active
                                        ? "bg-navy text-white"
                                        : link.url
                                          ? "border border-border-subtle bg-surface text-text-primary hover:bg-surface-muted"
                                          : "pointer-events-none text-text-muted/50"
                                }`}
                                dangerouslySetInnerHTML={{ __html: link.label }}
                            />
                        ))}
                    </div>
                )}
            </div>
        </>
    );
}
