import { Head, Link, router, usePage } from "@inertiajs/react";
import {
    AlertTriangle,
    CheckCircle2,
    Clock,
    DatabaseBackup,
    HardDrive,
    KeyRound,
    Radio,
    RefreshCw,
    Server,
    Settings,
    ShieldAlert,
    UserCheck,
    Users,
} from "lucide-react";
import { useState } from "react";
import {
    btn,
    PageHeader,
    RoleOnboardingChecklist,
    SectionCard,
} from "@/components/ui";
import { formatDateTime, statusBadgeClass } from "@/lib/format";
import type { AdminAlertsSummary, SharedProps } from "@/types";
import { DailyBriefingCard } from "@/components/daily-briefing-card";
import {
    DashboardKpiStrip,
    DashboardWorkspaceTabs,
} from "@/components/dashboard-chrome";
import type { WorkspaceTabItem } from "@/components/dashboard-chrome";
import { LiveMonitorCard } from "@/components/live-monitor";
import type { LiveMonitorData } from "@/components/live-monitor";
import { TikTokAffiliateCard } from "@/components/tiktok-affiliate-card";
import { AndroidAppReleaseCard } from "@/components/android-app-release-card";
import { ApiConnectionsCard } from "@/components/api-connections-card";
import type { TikTokAffiliateDashboardData } from "@/components/tiktok-affiliate-card";
import { MetaCommandCard } from "@/components/meta-command-card";
import type { MetaSuiteDashboardData } from "@/components/meta-command-card";
import {
    SchedulerHealthBanner,
    type SchedulerHealth,
} from "@/components/scheduler-health-banner";

type AdminDashboardProps = SharedProps & {
    schedulerHealth?: SchedulerHealth | null;
    channels: Array<{
        id: number;
        code: string;
        name: string;
        mode: string;
        is_configured: boolean;
        is_active: boolean;
        listings_count: number;
        last_synced_at: string | null;
    }>;
    webOverview?: {
        source_url: string;
        last_synced_at: string | null;
        products: number;
        variants: number;
        web_stock_total: number;
        warehouse_sellable_stock: number;
        orders_total: number;
        orders_paid: number;
        orders_cancelled: number;
        units_sold: number;
        units_total: number;
        customers_count: number;
        active_members: number;
        points_total: number;
    };
    systemAlerts?: AdminAlertsSummary;
    tokenMonitor?: {
        channel_tokens: Array<{
            id: number;
            code: string;
            name: string;
            shop_name: string;
            status: "active" | "expiring_soon" | "expired" | "unconfigured";
            remaining_label: string;
            expires_at: string | null;
        }>;
        ai_provider: string;
        ai_model: string;
        ai_api_key_set: boolean;
        ai_today: {
            requests: number;
            total_tokens: number;
            prompt_tokens: number;
            output_tokens: number;
        };
        ai_30d: {
            requests: number;
            total_tokens: number;
        };
    };
    liveMonitor?: LiveMonitorData;
    tiktokAffiliate?: TikTokAffiliateDashboardData;
    metaSuite?: MetaSuiteDashboardData;
    securityStats: {
        total_users: number;
        active_users: number;
        admins: number;
        owners: number;
        karyawans: number;
        login_success_24h: number;
        login_blocked_24h: number;
    };
    recentAuditLogs: Array<{
        id: number;
        email: string;
        role: string | null;
        event: string;
        ip_address: string | null;
        note: string | null;
        created_at: string | null;
    }>;
    recentSyncLogs: Array<{
        id: number;
        channel_name: string;
        direction: string;
        topic: string;
        status: string;
        message: string | null;
        created_at: string | null;
    }>;
    systemConfig: {
        junso_web_configured: boolean;
        junso_web_url: string;
        shopee_env: string;
        tiktok_env: string;
        ai_provider: string;
        auto_sync_stock: boolean;
        sync_failed_24h: number;
        sync_success_24h: number;
    };
    integrationMatrix?: Array<{
        key: string;
        code: string;
        channel_id: number | null;
        name: string;
        detail: string;
        listings_count: number | null;
        status: "active" | "expiring_soon" | "expired" | "unconfigured" | string;
        remaining_label: string;
        expires_at: string | null;
        last_synced_at: string | null;
        can_refresh: boolean;
        action_url: string;
    }>;
    actionQueue?: {
        pending_access_count: number;
        pending_access: Array<{
            id: number;
            user_name: string;
            permission_label: string;
            reason: string | null;
            created_at: string | null;
        }>;
        expiring_tokens: Array<{
            id: number;
            code: string;
            name: string;
            shop_name: string;
            status: string;
            remaining_label: string;
            expires_at: string | null;
        }>;
        latest_backup: {
            filename: string;
            size_bytes: number;
            created_at: string;
            type: string;
        } | null;
        backup_stale: boolean;
        backups_count: number;
    };
    serverHealth?: {
        scheduler_last_heartbeat_at: string | null;
        scheduler_alive: boolean;
        log_size_bytes: number;
        backups_count: number;
        latest_backup_at: string | null;
        ai_budget: {
            daily_limit: number;
            daily_used: number;
            daily_pct: number | null;
            daily_status: string;
        };
        php_version: string;
    };
};

function formatBytesCompact(bytes: number): string {
    if (bytes >= 1048576) {
        return `${(bytes / 1048576).toLocaleString("id-ID", { maximumFractionDigits: 1 })} MB`;
    }
    if (bytes >= 1024) {
        return `${(bytes / 1024).toLocaleString("id-ID", { maximumFractionDigits: 0 })} KB`;
    }
    return `${bytes} B`;
}

function humanEventLabel(event: string): string {
    switch (event) {
        case "login_success":
            return "Berhasil Masuk";
        case "captcha_failed":
            return "Salah CAPTCHA";
        case "locked_out":
            return "Terkunci Sementara";
        case "login_failed":
            return "Sandi Salah";
        case "inactive_blocked":
            return "Akun Nonaktif";
        case "not_app_blocked":
            return "Ditolak di Aplikasi HP";
        case "password_changed":
            return "Ganti Sandi";
        case "logout":
            return "Keluar";
        default:
            return event;
    }
}

export default function AdminDashboard() {
    const {
        channels,
        webOverview,
        systemAlerts,
        tokenMonitor,
        liveMonitor,
        tiktokAffiliate,
        metaSuite,
        securityStats,
        recentAuditLogs,
        recentSyncLogs,
        systemConfig,
        integrationMatrix = [],
        actionQueue,
        serverHealth,
        schedulerHealth,
    } = usePage<AdminDashboardProps>().props;

    const totalPendingActions =
        (actionQueue?.pending_access_count ?? 0) +
        (actionQueue?.expiring_tokens.length ?? 0) +
        (actionQueue?.backup_stale ? 1 : 0);

    const [workspaceTab, setWorkspaceTab] = useState<
        "system" | "live" | "tiktok" | "meta"
    >("system");
    const [busyAction, setBusyAction] = useState<string | null>(null);

    const workspaceTabs: WorkspaceTabItem<
        "system" | "live" | "tiktok" | "meta"
    >[] = [
        {
            key: "system",
            label: "Sistem dan Koneksi",
            badge:
                systemAlerts && systemAlerts.open_count > 0
                    ? `${systemAlerts.open_count} alert`
                    : null,
        },
        ...(liveMonitor
            ? [
                  {
                      key: "live" as const,
                      label: "LIVE dan Konten",
                      statusDot:
                          liveMonitor.now.length > 0
                              ? ("live" as const)
                              : undefined,
                      badge: liveMonitor.now.length > 0 ? "LIVE" : null,
                  },
              ]
            : []),
        ...(tiktokAffiliate
            ? [
                  {
                      key: "tiktok" as const,
                      label: "TikTok Shop",
                      statusDot: tiktokAffiliate.connected
                          ? ("connected" as const)
                          : undefined,
                  },
              ]
            : []),
        ...(metaSuite
            ? [
                  {
                      key: "meta" as const,
                      label: "Meta dan CAPI",
                      statusDot: metaSuite.connected
                          ? ("connected" as const)
                          : undefined,
                  },
              ]
            : []),
    ];

    return (
        <>
            <Head title="Beranda Administrator" />

            <div className="space-y-4 sm:space-y-6">
                <RoleOnboardingChecklist role="administrator" />
                <SchedulerHealthBanner health={schedulerHealth} />
                <PageHeader
                    title="Kontrol Sistem"
                    description="Kesehatan API, koneksi toko, token marketplace, dan keamanan akses tim."
                    actions={
                        <>
                            {systemAlerts && systemAlerts.open_count > 0 && (
                                <Link
                                    href="/admin/alerts"
                                    className="inline-flex h-9 items-center justify-center gap-1.5 rounded-lg border border-rose-200 bg-rose-50 px-3 text-[13px] font-medium text-rose-800 transition-colors hover:bg-rose-100 sm:h-8"
                                >
                                    <AlertTriangle className="h-4 w-4 text-danger" />
                                    Alert API ({systemAlerts.open_count})
                                </Link>
                            )}
                            <Link href="/admin/tokens" className={btn.secondary}>
                                <KeyRound className="h-4 w-4" />
                                Monitor Token
                            </Link>
                            <Link href="/users" className={btn.secondary}>
                                <Users className="h-4 w-4" />
                                Akun Tim
                            </Link>
                            <Link href="/settings" className={btn.primary}>
                                <Settings className="h-4 w-4" />
                                Setelan API
                            </Link>
                        </>
                    }
                />

                {/* 4 KPI Sistem dan Keamanan — Langsung di Atas */}
                <DashboardKpiStrip
                    ariaLabel="Ringkasan sistem dan keamanan"
                    items={[
                        {
                            key: "users",
                            label: "Akun aktif",
                            value: `${securityStats.active_users}/${securityStats.total_users}`,
                            hint: `${securityStats.admins} Admin · ${securityStats.owners} Owner · ${securityStats.karyawans} Staf`,
                            href: "/users",
                        },
                        {
                            key: "logins",
                            label: "Login berhasil (24 jam)",
                            value: securityStats.login_success_24h.toLocaleString(
                                "id-ID",
                            ),
                            hint: `${securityStats.login_blocked_24h} gagal atau ditolak`,
                            href: "/users",
                            tone:
                                securityStats.login_blocked_24h > 0
                                    ? "danger"
                                    : "default",
                        },
                        {
                            key: "web",
                            label: "Website junso.id",
                            value: systemConfig.junso_web_configured
                                ? "Terpasang"
                                : "Belum Lengkap",
                            hint:
                                systemConfig.junso_web_url || "URL belum diisi",
                            href: "/settings",
                            tone: systemConfig.junso_web_configured
                                ? "positive"
                                : "warning",
                        },
                        {
                            key: "sync",
                            label: "Sinkron toko (24 jam)",
                            value: `${systemConfig.sync_success_24h} sukses`,
                            hint: `${systemConfig.sync_failed_24h} gagal dikirim`,
                            href: "/sync-logs",
                            tone:
                                systemConfig.sync_failed_24h > 0
                                    ? "danger"
                                    : "positive",
                        },
                    ]}
                />

                {/* Strip Ringkas Kesehatan Server, Scheduler, Log, dan Kuota AI */}
                {serverHealth && (
                    <section
                        aria-label="Status server, scheduler, dan penyimpanan"
                        className="junso-kpi-grid grid grid-cols-2 gap-px overflow-hidden rounded-[10px] border border-border-subtle bg-border-subtle lg:grid-cols-4"
                    >
                        <div className="flex items-start gap-2.5 bg-surface px-3.5 py-2.5">
                            <Clock
                                className={`mt-0.5 h-4 w-4 shrink-0 ${serverHealth.scheduler_alive ? "text-success" : "text-amber-600"}`}
                            />
                            <div className="min-w-0">
                                <p className="text-[11px] font-medium text-text-muted">
                                    Mesin Cron (Scheduler)
                                </p>
                                <p className="mt-0.5 truncate text-[12.5px] font-semibold text-text-primary">
                                    {serverHealth.scheduler_alive
                                        ? "Aktif Real-Time"
                                        : serverHealth.scheduler_last_heartbeat_at
                                          ? "Jeda / Lokal"
                                          : "Belum Tercatat"}
                                </p>
                                <p className="truncate text-[11px] text-text-muted">
                                    {serverHealth.scheduler_last_heartbeat_at
                                        ? formatDateTime(
                                              serverHealth.scheduler_last_heartbeat_at,
                                          )
                                        : "Berjalan di cron Hostinger"}
                                </p>
                            </div>
                        </div>

                        <Link
                            href="/admin/backups"
                            className="flex items-start gap-2.5 bg-surface px-3.5 py-2.5 transition-colors hover:bg-surface-muted/60"
                        >
                            <DatabaseBackup
                                className={`mt-0.5 h-4 w-4 shrink-0 ${actionQueue?.backup_stale ? "text-amber-600" : "text-navy"}`}
                            />
                            <div className="min-w-0">
                                <p className="text-[11px] font-medium text-text-muted">
                                    Backup Database
                                </p>
                                <p className="mt-0.5 break-words text-[12.5px] leading-snug font-semibold text-text-primary tabular-nums">
                                    {serverHealth.backups_count} file tersimpan
                                </p>
                                <p className="truncate text-[11px] text-text-muted">
                                    {serverHealth.latest_backup_at
                                        ? formatDateTime(
                                              serverHealth.latest_backup_at,
                                          )
                                        : "Belum ada backup"}
                                </p>
                            </div>
                        </Link>

                        <Link
                            href="/admin/run-logs"
                            className="flex items-start gap-2.5 bg-surface px-3.5 py-2.5 transition-colors hover:bg-surface-muted/60"
                        >
                            <HardDrive className="mt-0.5 h-4 w-4 shrink-0 text-navy" />
                            <div className="min-w-0">
                                <p className="text-[11px] font-medium text-text-muted">
                                    Log Aplikasi dan PHP
                                </p>
                                <p className="mt-0.5 break-words text-[12.5px] leading-snug font-semibold text-text-primary tabular-nums">
                                    {formatBytesCompact(
                                        serverHealth.log_size_bytes,
                                    )}{" "}
                                    · PHP {serverHealth.php_version}
                                </p>
                                <p className="truncate text-[11px] text-text-muted">
                                    Buka Log Run Aplikasi →
                                </p>
                            </div>
                        </Link>

                        <Link
                            href="/admin/tokens"
                            className="flex items-start gap-2.5 bg-surface px-3.5 py-2.5 transition-colors hover:bg-surface-muted/60"
                        >
                            <Server className="mt-0.5 h-4 w-4 shrink-0 text-navy" />
                            <div className="min-w-0 flex-1">
                                <p className="text-[11px] font-medium text-text-muted">
                                    Kuota Token AI Hari Ini
                                </p>
                                <p className="mt-0.5 break-words text-[12.5px] leading-snug font-semibold text-text-primary tabular-nums">
                                    {serverHealth.ai_budget.daily_used.toLocaleString(
                                        "id-ID",
                                    )}
                                    {serverHealth.ai_budget.daily_limit > 0
                                        ? ` / ${serverHealth.ai_budget.daily_limit.toLocaleString("id-ID")}`
                                        : " token"}
                                </p>
                                {serverHealth.ai_budget.daily_pct !== null ? (
                                    <div className="mt-1 h-1.5 w-full overflow-hidden rounded-full bg-surface-muted">
                                        <div
                                            className={`h-full rounded-full ${
                                                serverHealth.ai_budget
                                                    .daily_status === "exceeded"
                                                    ? "bg-danger"
                                                    : serverHealth.ai_budget
                                                            .daily_status ===
                                                        "warning"
                                                      ? "bg-amber-500"
                                                      : "bg-navy"
                                            }`}
                                            style={{
                                                width: `${Math.min(100, serverHealth.ai_budget.daily_pct)}%`,
                                            }}
                                        />
                                    </div>
                                ) : (
                                    <p className="truncate text-[11px] text-text-muted">
                                        Tanpa batas harian ({systemConfig.ai_provider})
                                    </p>
                                )}
                            </div>
                        </Link>
                    </section>
                )}

                {/* Antrean Tindakan Prioritas Admin (ACC Akses, Token Segera Habis, Backup) */}
                {actionQueue && totalPendingActions > 0 && (
                    <section
                        aria-label="Antrean tindakan prioritas Administrator"
                        className="rounded-[10px] border border-border-subtle bg-surface p-4 sm:p-5"
                    >
                        <div className="mb-3 flex flex-wrap items-center justify-between gap-2">
                            <div className="flex items-center gap-2">
                                <ShieldAlert className="h-4 w-4 text-navy" />
                                <h2 className="text-[15px] font-semibold text-text-primary">
                                    Antrean Tindakan Admin ({totalPendingActions})
                                </h2>
                            </div>
                            <span className="text-[12px] text-text-muted">
                                Hal yang perlu keputusan atau perpanjangan hari ini
                            </span>
                        </div>
                        <div className="divide-y divide-border-subtle overflow-hidden rounded-lg border border-border-subtle">
                            {actionQueue.pending_access.map((req) => (
                                <div
                                    key={`ar-${req.id}`}
                                    className="flex flex-col gap-2 bg-surface px-3.5 py-2.5 text-[12.5px] sm:flex-row sm:items-center sm:justify-between"
                                >
                                    <div className="flex min-w-0 items-start gap-2.5">
                                        <UserCheck className="mt-0.5 h-4 w-4 shrink-0 text-navy" />
                                        <div className="min-w-0">
                                            <p className="font-medium text-text-primary">
                                                Permintaan akses{" "}
                                                <span className="font-semibold">
                                                    {req.permission_label}
                                                </span>{" "}
                                                dari {req.user_name}
                                            </p>
                                            <p className="text-[11.5px] text-text-muted">
                                                {req.reason
                                                    ? `Alasan: ${req.reason} · `
                                                    : ""}
                                                {formatDateTime(req.created_at)}
                                            </p>
                                        </div>
                                    </div>
                                    <Link
                                        href="/users#akses"
                                        className="inline-flex min-h-[40px] shrink-0 items-center justify-center rounded-lg bg-navy px-3 text-[12px] font-medium text-white transition-colors hover:bg-navy-hover sm:h-8 sm:min-h-0"
                                    >
                                        Tinjau dan ACC
                                    </Link>
                                </div>
                            ))}

                            {actionQueue.expiring_tokens.map((tk) => (
                                <div
                                    key={`tk-${tk.code}-${tk.id}`}
                                    className="flex flex-col gap-2 bg-[#FFFBEB]/60 px-3.5 py-2.5 text-[12.5px] sm:flex-row sm:items-center sm:justify-between"
                                >
                                    <div className="flex min-w-0 items-start gap-2.5">
                                        <KeyRound
                                            className={`mt-0.5 h-4 w-4 shrink-0 ${tk.status === "expired" ? "text-danger" : "text-amber-700"}`}
                                        />
                                        <div className="min-w-0">
                                            <p className="font-medium text-text-primary">
                                                {tk.name} ({tk.shop_name}):{" "}
                                                <span
                                                    className={
                                                        tk.status === "expired"
                                                            ? "font-semibold text-danger"
                                                            : "font-semibold text-amber-800"
                                                    }
                                                >
                                                    {tk.remaining_label}
                                                </span>
                                            </p>
                                            <p className="text-[11.5px] text-text-muted">
                                                {tk.status === "expired"
                                                    ? "Perlu sambungkan ulang agar sinkronisasi kembali normal."
                                                    : "Perpanjang sesi atau pastikan auto-refresh aktif sebelum habis."}
                                            </p>
                                        </div>
                                    </div>
                                    <Link
                                        href={
                                            tk.code === "tiktok_content"
                                                ? "/settings#sec-tiktok-content"
                                                : tk.code === "meta"
                                                  ? "/settings#sec-meta"
                                                  : "/admin/tokens"
                                        }
                                        className="inline-flex min-h-[40px] shrink-0 items-center justify-center rounded-lg border border-border-subtle bg-surface px-3 text-[12px] font-medium text-navy transition-colors hover:bg-surface-muted sm:h-8 sm:min-h-0"
                                    >
                                        {tk.status === "expired"
                                            ? "Sambungkan Ulang"
                                            : "Cek Token"}
                                    </Link>
                                </div>
                            ))}

                            {actionQueue.backup_stale && (
                                <div className="flex flex-col gap-2 bg-surface px-3.5 py-2.5 text-[12.5px] sm:flex-row sm:items-center sm:justify-between">
                                    <div className="flex min-w-0 items-start gap-2.5">
                                        <DatabaseBackup className="mt-0.5 h-4 w-4 shrink-0 text-amber-700" />
                                        <div className="min-w-0">
                                            <p className="font-medium text-text-primary">
                                                Backup database terakhir lebih dari 48 jam lalu
                                            </p>
                                            <p className="text-[11.5px] text-text-muted">
                                                {actionQueue.latest_backup
                                                    ? `Terakhir: ${formatDateTime(actionQueue.latest_backup.created_at)}`
                                                    : "Belum ada file backup tersimpan."}
                                            </p>
                                        </div>
                                    </div>
                                    <Link
                                        href="/admin/backups"
                                        className="inline-flex min-h-[40px] shrink-0 items-center justify-center rounded-lg border border-border-subtle bg-surface px-3 text-[12px] font-medium text-navy transition-colors hover:bg-surface-muted sm:h-8 sm:min-h-0"
                                    >
                                        Buat Backup
                                    </Link>
                                </div>
                            )}
                        </div>
                    </section>
                )}

                {/* Bar Kesehatan API dan Alert */}
                {systemAlerts && (
                    <section
                        aria-label="Kesehatan API dan alert"
                        className="rounded-[10px] border border-border-subtle bg-surface"
                    >
                        {systemAlerts.open_count === 0 ? (
                            <div className="flex flex-wrap items-center justify-between gap-3 px-4 py-3.5 sm:px-5">
                                <div className="flex min-w-0 items-center gap-2.5 text-[13.5px]">
                                    <span className="h-2 w-2 shrink-0 rounded-full bg-success" />
                                    <span className="font-medium text-text-primary">
                                        Semua koneksi API, webhook, dan token
                                        aktif sehat
                                    </span>
                                    <span className="hidden text-[12.5px] text-text-muted sm:inline">
                                        · 0 alert terbuka
                                    </span>
                                </div>
                                <div className="flex shrink-0 items-center gap-2.5">
                                    <button
                                        type="button"
                                        disabled={busyAction !== null}
                                        onClick={() =>
                                            router.post(
                                                "/admin/alerts/check-health",
                                                {},
                                                {
                                                    preserveScroll: true,
                                                    onStart: () => setBusyAction("check-health"),
                                                    onFinish: () => setBusyAction(null),
                                                },
                                            )
                                        }
                                        className="inline-flex min-h-[44px] items-center gap-1.5 rounded-lg border border-border-subtle bg-surface px-3.5 text-[13px] font-medium text-text-secondary transition-colors duration-150 hover:bg-surface-muted hover:text-text-primary disabled:opacity-50 sm:min-h-0 sm:h-8 sm:px-3 sm:text-[12.5px]"
                                    >
                                        <RefreshCw className={`h-3.5 w-3.5 ${busyAction === "check-health" ? "animate-spin" : ""}`} />
                                        {busyAction === "check-health" ? "Mengecek..." : "Cek Sekarang"}
                                    </button>
                                    <Link
                                        href="/admin/alerts"
                                        className="text-[13px] font-medium text-navy hover:underline"
                                    >
                                        Pusat Alert →
                                    </Link>
                                </div>
                            </div>
                        ) : (
                            <div className="p-4 sm:p-5">
                                <div className="mb-3 flex flex-wrap items-center justify-between gap-2">
                                    <div className="flex items-center gap-2">
                                        <span className="h-2 w-2 rounded-full bg-danger" />
                                        <h2 className="text-[15px] font-semibold text-text-primary">
                                            Perlu perhatian ({systemAlerts.open_count} alert API)
                                        </h2>
                                    </div>
                                    <div className="flex items-center gap-2.5">
                                        <button
                                            type="button"
                                            disabled={busyAction !== null}
                                            onClick={() =>
                                                router.post(
                                                    "/admin/alerts/check-health",
                                                    {},
                                                    {
                                                        preserveScroll: true,
                                                        onStart: () => setBusyAction("check-health"),
                                                        onFinish: () => setBusyAction(null),
                                                    },
                                                )
                                            }
                                            className="inline-flex min-h-[44px] items-center gap-1.5 rounded-lg border border-border-subtle bg-surface px-3.5 text-[13px] font-medium text-text-primary transition-colors duration-150 hover:bg-surface-muted disabled:opacity-50 sm:min-h-0 sm:h-8 sm:px-3 sm:text-[12.5px]"
                                        >
                                            <RefreshCw className={`h-3.5 w-3.5 ${busyAction === "check-health" ? "animate-spin" : ""}`} />
                                            {busyAction === "check-health" ? "Mengecek..." : "Cek Ulang"}
                                        </button>
                                        <Link
                                            href="/admin/alerts"
                                            className="text-[13px] font-medium text-navy hover:underline"
                                        >
                                            Pusat Alert →
                                        </Link>
                                    </div>
                                </div>
                                <div className="divide-y divide-border-subtle overflow-hidden rounded-lg border border-border-subtle">
                                    {systemAlerts.alerts.map((item) => (
                                        <div
                                            key={item.id}
                                            className={`flex flex-col gap-2.5 px-3.5 py-3 text-[12.5px] sm:flex-row sm:items-start sm:justify-between sm:gap-3 sm:px-4 ${
                                                item.severity === "critical"
                                                    ? "bg-rose-50/70 text-rose-950"
                                                    : "bg-[#FFFBEB] text-amber-950"
                                            }`}
                                        >
                                            <div className="min-w-0 flex-1">
                                                <div className="flex flex-wrap items-center gap-2">
                                                    <AlertTriangle className="h-4 w-4 shrink-0" />
                                                    <span className="font-semibold">
                                                        {item.title}
                                                    </span>
                                                    <span className="rounded border border-border-subtle bg-surface px-1.5 py-0.5 text-[11px] font-medium text-text-secondary">
                                                        {item.channel_name}
                                                    </span>
                                                    {item.occurrences > 1 && (
                                                        <span className="text-[11px] font-semibold tabular-nums">
                                                            ({item.occurrences}x)
                                                        </span>
                                                    )}
                                                </div>
                                                <p className="mt-1 text-[12.5px] opacity-90">
                                                    {item.message}
                                                </p>
                                                {item.action_hint && (
                                                    <p className="mt-1 text-[12px] font-medium">
                                                        Saran: {item.action_hint}
                                                    </p>
                                                )}
                                            </div>
                                            <div className="flex w-full items-center gap-1.5 sm:w-auto sm:shrink-0">
                                                {item.action_url && (
                                                    <Link
                                                        href={item.action_url}
                                                        className="inline-flex min-h-[40px] flex-1 items-center justify-center rounded-lg border border-border-subtle bg-surface px-2.5 text-[12px] font-medium text-navy transition-colors duration-150 hover:bg-surface-muted sm:min-h-0 sm:h-8 sm:flex-none"
                                                    >
                                                        Buka
                                                    </Link>
                                                )}
                                                <button
                                                    type="button"
                                                    disabled={busyAction !== null}
                                                    onClick={() =>
                                                        router.post(
                                                            `/admin/alerts/${item.id}/resolve`,
                                                            {},
                                                            {
                                                                preserveScroll: true,
                                                                onStart: () => setBusyAction(`resolve-${item.id}`),
                                                                onFinish: () => setBusyAction(null),
                                                            },
                                                        )
                                                    }
                                                    className="inline-flex min-h-[40px] flex-1 items-center justify-center rounded-lg bg-success px-2.5 text-[12px] font-medium text-white transition-colors duration-150 hover:opacity-90 disabled:opacity-50 sm:min-h-0 sm:h-8 sm:flex-none"
                                                >
                                                    {busyAction === `resolve-${item.id}` ? "Menyimpan..." : "Selesai"}
                                                </button>
                                            </div>
                                        </div>
                                    ))}
                                </div>
                            </div>
                        )}
                    </section>
                )}

                {/* Navigasi Ruang Kerja Beranda Admin */}
                <DashboardWorkspaceTabs
                    tabs={workspaceTabs}
                    value={workspaceTab}
                    onChange={setWorkspaceTab}
                    ariaLabel="Ruang kerja Beranda Administrator"
                />

                {workspaceTab === "live" && liveMonitor && (
                    <LiveMonitorCard initial={liveMonitor} />
                )}

                {workspaceTab === "tiktok" && tiktokAffiliate && (
                    <TikTokAffiliateCard
                        data={tiktokAffiliate}
                        canManage={true}
                        showNotShortcut={false}
                        showChannelsShortcut={true}
                        showAnalyticsShortcut={false}
                        defaultExpanded={true}
                    />
                )}

                {workspaceTab === "meta" && metaSuite && (
                    <MetaCommandCard
                        data={metaSuite}
                        canManageSettings={true}
                        canManageCapi={true}
                        canToggleCampaign={false}
                        defaultExpanded={true}
                    />
                )}

                {workspaceTab === "system" && (
                    <div className="space-y-4 sm:space-y-6">
                        <DailyBriefingCard role="administrator" />

                        {webOverview && (
                    <SectionCard
                        title="Data Tersinkron Website junso.id"
                        subtitle={`Sumber Bridge: ${webOverview.source_url}${webOverview.last_synced_at ? ` · Terakhir ${formatDateTime(webOverview.last_synced_at)}` : ""}`}
                        action={
                            <Link
                                href="/channels"
                                className="text-[13px] font-medium text-navy hover:underline"
                            >
                                Uji dan Sinkron →
                            </Link>
                        }
                    >
                        <div className="junso-kpi-grid grid grid-cols-2 gap-px overflow-hidden rounded-lg border border-border-subtle bg-border-subtle lg:grid-cols-4">
                            <div className="bg-surface p-3.5 sm:p-4">
                                <p className="text-[12px] font-medium text-text-muted">
                                    Produk dan Stok Web
                                </p>
                                <p className="mt-1 text-[16px] font-semibold text-text-primary tabular-nums">
                                    {webOverview.products} produk ·{" "}
                                    {webOverview.web_stock_total.toLocaleString(
                                        "id-ID",
                                    )}{" "}
                                    pcs
                                </p>
                                <p className="mt-0.5 text-[12px] text-text-muted tabular-nums">
                                    Gudang CRM:{" "}
                                    {webOverview.warehouse_sellable_stock.toLocaleString(
                                        "id-ID",
                                    )}{" "}
                                    pcs
                                </p>
                            </div>
                            <div className="bg-surface p-3.5 sm:p-4">
                                <p className="text-[12px] font-medium text-text-muted">
                                    Pesanan Web
                                </p>
                                <p className="mt-1 text-[16px] font-semibold text-text-primary tabular-nums">
                                    {webOverview.orders_total} order
                                </p>
                                <p className="mt-0.5 text-[12px] text-text-muted tabular-nums">
                                    {webOverview.orders_paid} selesai ·{" "}
                                    {webOverview.orders_cancelled} batal
                                </p>
                            </div>
                            <div className="bg-surface p-3.5 sm:p-4">
                                <p className="text-[12px] font-medium text-text-muted">
                                    Unit Pesanan Web
                                </p>
                                <p className="mt-1 text-[16px] font-semibold text-success tabular-nums">
                                    {webOverview.units_sold} pcs terjual
                                </p>
                                <p className="mt-0.5 text-[12px] text-text-muted tabular-nums">
                                    Total {webOverview.units_total} pcs dipesan
                                </p>
                            </div>
                            <div className="bg-surface p-3.5 sm:p-4">
                                <p className="text-[12px] font-medium text-text-muted">
                                    Pelanggan Web dan Member
                                </p>
                                <p className="mt-1 text-[16px] font-semibold text-text-primary tabular-nums">
                                    {webOverview.customers_count} akun
                                </p>
                                <p className="mt-0.5 text-[12px] text-text-muted tabular-nums">
                                    {webOverview.active_members} member ·{" "}
                                    {webOverview.points_total} poin
                                </p>
                            </div>
                        </div>
                    </SectionCard>
                )}

                {/* Matriks Integrasi dan Token 1-Klik (Pengganti Kartu Duplikat) */}
                <SectionCard
                    title="Matriks Integrasi dan Token"
                    subtitle={`Ringkasan setelan: Shopee (${systemConfig.shopee_env}), TikTok (${systemConfig.tiktok_env}), AI (${systemConfig.ai_provider}), kirim stok otomatis ${systemConfig.auto_sync_stock ? "aktif" : "mati"}.`}
                    action={
                        <div className="flex items-center gap-3 text-[12.5px] font-medium">
                            <Link
                                href="/channels"
                                className="text-navy hover:underline"
                            >
                                Toko Online
                            </Link>
                            <Link
                                href="/admin/tokens"
                                className="text-navy hover:underline"
                            >
                                Monitor Token →
                            </Link>
                        </div>
                    }
                >
                    {integrationMatrix.length > 0 ? (
                        <>
                            <div className="hidden overflow-x-auto rounded-lg border border-border-subtle md:block">
                                <table className="w-full text-left text-[12.5px]">
                                    <thead className="border-b border-border-subtle bg-surface-muted/70 text-[11.5px] font-medium text-text-muted">
                                        <tr>
                                            <th className="px-3.5 py-2.5">
                                                Kanal / Integrasi
                                            </th>
                                            <th className="px-3.5 py-2.5">
                                                Status
                                            </th>
                                            <th className="px-3.5 py-2.5">
                                                Sisa Sesi / Token
                                            </th>
                                            <th className="px-3.5 py-2.5">
                                                Sinkron Terakhir
                                            </th>
                                            <th className="px-3.5 py-2.5 text-right">
                                                Aksi Cepat
                                            </th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-border-subtle">
                                        {integrationMatrix.map((row) => (
                                            <tr
                                                key={row.key}
                                                className="hover:bg-surface-muted/40"
                                            >
                                                <td className="px-3.5 py-2.5">
                                                    <div className="flex items-center gap-2">
                                                        <Radio className="h-3.5 w-3.5 shrink-0 text-text-muted" />
                                                        <div className="min-w-0">
                                                            <p className="font-semibold text-text-primary">
                                                                {row.name}
                                                            </p>
                                                            <p className="truncate text-[11.5px] text-text-muted">
                                                                {row.detail}
                                                                {row.listings_count !==
                                                                null
                                                                    ? ` · ${row.listings_count} produk`
                                                                    : ""}
                                                            </p>
                                                        </div>
                                                    </div>
                                                </td>
                                                <td className="px-3.5 py-2.5 whitespace-nowrap">
                                                    <span
                                                        className={`inline-flex rounded-md border px-2 py-0.5 text-[11px] font-medium ${
                                                            row.status ===
                                                            "active"
                                                                ? "border-emerald-200 bg-emerald-50 text-success"
                                                                : row.status ===
                                                                    "expiring_soon"
                                                                  ? "border-amber-200 bg-[#FFFBEB] text-amber-800"
                                                                  : row.status ===
                                                                      "expired"
                                                                    ? "border-rose-200 bg-rose-50 text-danger"
                                                                    : "border-border-subtle bg-surface-muted text-text-muted"
                                                        }`}
                                                    >
                                                        {row.status === "active"
                                                            ? "Aktif"
                                                            : row.status ===
                                                                "expiring_soon"
                                                              ? "Segera Perpanjang"
                                                              : row.status ===
                                                                  "expired"
                                                                ? "Perlu Login Ulang"
                                                                : "Belum Terhubung"}
                                                    </span>
                                                </td>
                                                <td className="px-3.5 py-2.5 text-text-primary tabular-nums">
                                                    <p className="font-medium">
                                                        {row.remaining_label}
                                                    </p>
                                                    {row.expires_at && (
                                                        <p className="text-[11px] text-text-muted">
                                                            s/d{" "}
                                                            {formatDateTime(
                                                                row.expires_at,
                                                            )}
                                                        </p>
                                                    )}
                                                </td>
                                                <td className="px-3.5 py-2.5 whitespace-nowrap text-text-muted tabular-nums">
                                                    {row.last_synced_at
                                                        ? formatDateTime(
                                                              row.last_synced_at,
                                                          )
                                                        : "—"}
                                                </td>
                                                <td className="px-3.5 py-2.5 text-right whitespace-nowrap">
                                                    <div className="inline-flex items-center gap-1.5">
                                                        {row.channel_id !==
                                                            null && (
                                                            <button
                                                                type="button"
                                                                disabled={busyAction !== null}
                                                                onClick={() =>
                                                                    router.post(
                                                                        `/channels/${row.channel_id}/test`,
                                                                        {},
                                                                        {
                                                                            preserveScroll: true,
                                                                            onStart: () => setBusyAction(`test-${row.channel_id}`),
                                                                            onFinish: () => setBusyAction(null),
                                                                        },
                                                                    )
                                                                }
                                                                className="inline-flex h-7 items-center rounded-md border border-border-subtle bg-surface px-2.5 text-[11.5px] font-medium text-text-primary hover:bg-surface-muted disabled:opacity-50"
                                                            >
                                                                {busyAction === `test-${row.channel_id}` ? "Menguji..." : "Uji"}
                                                            </button>
                                                        )}
                                                        <Link
                                                            href={
                                                                row.action_url
                                                            }
                                                            className={`inline-flex h-7 items-center rounded-md px-2.5 text-[11.5px] font-medium ${
                                                                row.status ===
                                                                "expired"
                                                                    ? "bg-navy text-white hover:bg-navy-hover"
                                                                    : "border border-border-subtle bg-surface text-navy hover:bg-surface-muted"
                                                            }`}
                                                        >
                                                            {row.status ===
                                                            "expired"
                                                                ? "Sambungkan Ulang"
                                                                : "Atur"}
                                                        </Link>
                                                    </div>
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>

                            <div className="divide-y divide-border-subtle overflow-hidden rounded-lg border border-border-subtle md:hidden">
                                {integrationMatrix.map((row) => (
                                    <div
                                        key={`m-${row.key}`}
                                        className="space-y-2 bg-surface p-3.5 text-[12.5px]"
                                    >
                                        <div className="flex items-start justify-between gap-2">
                                            <div className="min-w-0">
                                                <p className="font-semibold text-text-primary">
                                                    {row.name}
                                                </p>
                                                <p className="truncate text-[11.5px] text-text-muted">
                                                    {row.detail}
                                                </p>
                                            </div>
                                            <span
                                                className={`shrink-0 rounded-md border px-2 py-0.5 text-[11px] font-medium ${
                                                    row.status === "active"
                                                        ? "border-emerald-200 bg-emerald-50 text-success"
                                                        : row.status ===
                                                            "expiring_soon"
                                                          ? "border-amber-200 bg-[#FFFBEB] text-amber-800"
                                                          : row.status ===
                                                              "expired"
                                                            ? "border-rose-200 bg-rose-50 text-danger"
                                                            : "border-border-subtle bg-surface-muted text-text-muted"
                                                }`}
                                            >
                                                {row.status === "active"
                                                    ? "Aktif"
                                                    : row.status ===
                                                        "expiring_soon"
                                                      ? "Segera Habis"
                                                      : row.status === "expired"
                                                        ? "Login Ulang"
                                                        : "Belum Aktif"}
                                            </span>
                                        </div>
                                        <p className="text-[12px] text-text-secondary tabular-nums">
                                            {row.remaining_label}
                                            {row.last_synced_at
                                                ? ` · Sinkron ${formatDateTime(row.last_synced_at)}`
                                                : ""}
                                        </p>
                                        <div className="flex items-center gap-2 pt-0.5">
                                            {row.channel_id !== null && (
                                                <button
                                                    type="button"
                                                    disabled={busyAction !== null}
                                                    onClick={() =>
                                                        router.post(
                                                            `/channels/${row.channel_id}/test`,
                                                            {},
                                                            {
                                                                preserveScroll: true,
                                                                onStart: () => setBusyAction(`test-${row.channel_id}`),
                                                                onFinish: () => setBusyAction(null),
                                                            },
                                                        )
                                                    }
                                                    className="inline-flex min-h-[40px] flex-1 items-center justify-center rounded-lg border border-border-subtle bg-surface px-2.5 text-[12px] font-medium text-text-primary hover:bg-surface-muted disabled:opacity-50"
                                                >
                                                    {busyAction === `test-${row.channel_id}` ? "Menguji..." : "Uji Koneksi"}
                                                </button>
                                            )}
                                            <Link
                                                href={row.action_url}
                                                className={`inline-flex min-h-[40px] flex-1 items-center justify-center rounded-lg px-2.5 text-[12px] font-medium ${
                                                    row.status === "expired"
                                                        ? "bg-navy text-white hover:bg-navy-hover"
                                                        : "border border-border-subtle bg-surface text-navy hover:bg-surface-muted"
                                                }`}
                                            >
                                                {row.status === "expired"
                                                    ? "Sambungkan Ulang"
                                                    : "Kelola"}
                                            </Link>
                                        </div>
                                    </div>
                                ))}
                            </div>
                        </>
                    ) : (
                        <div className="grid grid-cols-1 gap-px overflow-hidden rounded-lg border border-border-subtle bg-border-subtle sm:grid-cols-2 lg:grid-cols-3">
                            {channels.map((ch) => (
                                <div
                                    key={ch.id}
                                    className="bg-surface p-4 text-[13px]"
                                >
                                    <p className="font-semibold text-text-primary">
                                        {ch.name}
                                    </p>
                                    <p className="mt-1 text-[12px] text-text-muted">
                                        {ch.listings_count} produk ·{" "}
                                        {formatDateTime(ch.last_synced_at)}
                                    </p>
                                </div>
                            ))}
                        </div>
                    )}

                    {tokenMonitor && (
                        <div className="mt-3.5 flex flex-wrap items-center justify-between gap-2 rounded-lg border border-border-subtle bg-surface-muted/50 px-3.5 py-2.5 text-[12px]">
                            <div className="flex flex-wrap items-center gap-x-2.5 gap-y-1 text-text-secondary">
                                <span className="inline-flex items-center gap-1.5 font-semibold text-text-primary">
                                    <CheckCircle2 className="h-3.5 w-3.5 text-success" />
                                    Pemakaian AI ({tokenMonitor.ai_provider}):
                                </span>
                                <span className="tabular-nums">
                                    Hari ini{" "}
                                    <b>
                                        {tokenMonitor.ai_today.total_tokens.toLocaleString(
                                            "id-ID",
                                        )}
                                    </b>{" "}
                                    token
                                </span>
                                <span className="tabular-nums text-text-muted">
                                    · 30 hari{" "}
                                    {tokenMonitor.ai_30d.total_tokens.toLocaleString(
                                        "id-ID",
                                    )}{" "}
                                    token ({tokenMonitor.ai_30d.requests}{" "}
                                    panggilan)
                                </span>
                            </div>
                            <Link
                                href="/admin/tokens"
                                className="inline-flex items-center gap-1 font-medium text-navy hover:underline"
                            >
                                <KeyRound className="h-3.5 w-3.5" />
                                Rincian Token AI →
                            </Link>
                        </div>
                    )}
                </SectionCard>

                {/* Diagnostik real-time seluruh koneksi API (termasuk yang gagal berulang) */}
                <ApiConnectionsCard />

                {/* Riwayat Login dan Sinkronisasi */}
                <div className="grid grid-cols-1 items-start gap-4 sm:gap-5 lg:grid-cols-2 lg:gap-6">
                    <SectionCard
                        title="Riwayat Login"
                        action={
                            <Link
                                href="/users"
                                className="text-[13px] font-medium text-navy hover:underline"
                            >
                                Semua →
                            </Link>
                        }
                    >
                        <div className="divide-y divide-border-subtle">
                            {recentAuditLogs.length === 0 ? (
                                <p className="py-6 text-center text-[13px] text-text-muted">
                                    Belum ada catatan login terbaru.
                                </p>
                            ) : (
                                recentAuditLogs.map((log) => (
                                    <div
                                        key={log.id}
                                        className="flex flex-col gap-1.5 py-2.5 text-[12.5px] first:pt-0 last:pb-0 sm:flex-row sm:items-center sm:justify-between sm:gap-2"
                                    >
                                        <div className="min-w-0 flex-1">
                                            <p className="break-all font-medium text-text-primary">
                                                {log.email}
                                            </p>
                                            <p className="mt-0.5 break-all font-mono text-[11px] text-text-muted">
                                                {log.ip_address || "-"}
                                            </p>
                                            <p className="mt-0.5 break-words text-[12px] text-text-muted">
                                                {log.note} ·{" "}
                                                {formatDateTime(log.created_at)}
                                            </p>
                                        </div>
                                        <span className="shrink-0 rounded-md border border-border-subtle bg-surface-muted px-2 py-0.5 text-[11.5px] font-medium text-text-primary">
                                            {humanEventLabel(log.event)}
                                        </span>
                                    </div>
                                ))
                            )}
                        </div>
                    </SectionCard>

                    <SectionCard
                        title="Log Sinkron"
                        action={
                            <Link
                                href="/sync-logs"
                                className="text-[13px] font-medium text-navy hover:underline"
                            >
                                Semua →
                            </Link>
                        }
                    >
                        <div className="divide-y divide-border-subtle">
                            {recentSyncLogs.length === 0 ? (
                                <p className="py-6 text-center text-[13px] text-text-muted">
                                    Belum ada riwayat pengiriman data.
                                </p>
                            ) : (
                                recentSyncLogs.map((log) => (
                                    <div
                                        key={log.id}
                                        className="flex items-center justify-between gap-2.5 py-3 text-[13px] first:pt-0 last:pb-0"
                                    >
                                        <div className="min-w-0">
                                            <p className="truncate font-medium text-text-primary">
                                                {log.channel_name} · {log.topic}
                                            </p>
                                            <p className="mt-0.5 truncate text-[12px] text-text-muted">
                                                {log.message || log.direction} ·{" "}
                                                {formatDateTime(log.created_at)}
                                            </p>
                                        </div>
                                        <span
                                            className={`shrink-0 rounded-md border px-2 py-0.5 text-[11.5px] font-medium ${statusBadgeClass(log.status)}`}
                                        >
                                            {log.status === "success"
                                                ? "Sukses"
                                                : log.status === "failed"
                                                  ? "Gagal"
                                                  : log.status}
                                        </span>
                                    </div>
                                ))
                            )}
                        </div>
                    </SectionCard>
                </div>
                <div className="mt-4">
                    <AndroidAppReleaseCard />
                </div>
                    </div>
                )}
            </div>
        </>
    );
}
