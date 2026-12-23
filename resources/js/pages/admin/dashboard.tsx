import { Head, Link, router, usePage } from "@inertiajs/react";
import {
    Activity,
    AlertTriangle,
    CheckCircle2,
    KeyRound,
    Radio,
    RefreshCw,
    Settings,
    ShieldAlert,
    Users,
} from "lucide-react";
import {
    PageHeader,
    RoleOnboardingChecklist,
    SectionCard,
} from "@/components/ui";
import { formatDateTime, statusBadgeClass } from "@/lib/format";
import type { AdminAlertsSummary, SharedProps } from "@/types";
import { DailyBriefingCard } from "@/components/daily-briefing-card";
import { LiveMonitorCard } from "@/components/live-monitor";
import type { LiveMonitorData } from "@/components/live-monitor";
import { TikTokAffiliateCard } from "@/components/tiktok-affiliate-card";
import type { TikTokAffiliateDashboardData } from "@/components/tiktok-affiliate-card";
import { MetaCommandCard } from "@/components/meta-command-card";
import type { MetaSuiteDashboardData } from "@/components/meta-command-card";

type AdminDashboardProps = SharedProps & {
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
};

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
        auth,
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
    } = usePage<AdminDashboardProps>().props;

    const activeChannels = channels.filter((c) => c.is_active).length;

    return (
        <>
            <Head title="Beranda Administrator" />

            <div className="space-y-3.5">
                <RoleOnboardingChecklist role="administrator" />
                <PageHeader
                    title="Kontrol Sistem"
                    description="Kesehatan API, token marketplace, kuota AI, dan keamanan akses tim."
                    actions={
                        <>
                            <Link
                                href="/users"
                                className="inline-flex h-9 items-center justify-center gap-1.5 rounded-xl bg-navy px-3.5 text-[13px] font-medium text-white shadow-xs transition-all hover:bg-navy-hover"
                            >
                                <Users className="h-3.5 w-3.5" />
                                Akun Tim
                            </Link>
                            <Link
                                href="/settings"
                                className="inline-flex h-9 items-center justify-center gap-1.5 rounded-xl border border-border-subtle bg-surface px-3.5 text-[13px] font-medium text-text-primary shadow-xs transition-all hover:border-navy/35 hover:bg-surface-muted/60"
                            >
                                <Settings className="h-3.5 w-3.5" />
                                Setelan API
                            </Link>
                        </>
                    }
                />

                <DailyBriefingCard role="administrator" />

                {systemAlerts && (
                    <SectionCard
                        title="Kesehatan API dan alert"
                        action={
                            <div className="flex items-center gap-2">
                                <button
                                    type="button"
                                    onClick={() =>
                                        router.post(
                                            "/admin/alerts/check-health",
                                            {},
                                            { preserveScroll: true },
                                        )
                                    }
                                    className="inline-flex items-center gap-1 rounded-lg border border-border-subtle bg-surface px-2.5 py-1 text-[11px] font-semibold text-text-primary hover:border-navy"
                                >
                                    <RefreshCw className="h-3 w-3" />
                                    Cek Sekarang
                                </button>
                                <Link
                                    href="/admin/alerts"
                                    className="text-xs font-semibold text-navy hover:underline"
                                >
                                    Pusat Alert →
                                </Link>
                            </div>
                        }
                    >
                        {systemAlerts.open_count === 0 ? (
                            <div className="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-emerald-200 bg-emerald-50/70 px-3.5 py-2.5 text-xs text-emerald-900">
                                <span className="inline-flex items-center gap-2 font-semibold">
                                    <CheckCircle2 className="h-4 w-4 text-emerald-600" />
                                    Semua koneksi API, Webhook, dan Token aktif
                                    dalam kondisi sehat (0 alert aktif).
                                </span>
                                <Link
                                    href="/settings"
                                    className="font-semibold text-emerald-800 hover:underline"
                                >
                                    Atur Notifikasi Telegram / Email →
                                </Link>
                            </div>
                        ) : (
                            <div className="space-y-2">
                                {systemAlerts.alerts.map((item) => (
                                    <div
                                        key={item.id}
                                        className={`flex flex-wrap items-start justify-between gap-2 rounded-xl border px-3.5 py-2.5 text-xs ${
                                            item.severity === "critical"
                                                ? "border-rose-200 bg-rose-50/70 text-rose-950"
                                                : "border-amber-200 bg-amber-50/70 text-amber-950"
                                        }`}
                                    >
                                        <div className="min-w-0 flex-1">
                                            <div className="flex flex-wrap items-center gap-2">
                                                <AlertTriangle className="h-3.5 w-3.5 shrink-0" />
                                                <span className="font-semibold">
                                                    {item.title}
                                                </span>
                                                <span className="rounded bg-white/80 px-1.5 py-0.5 text-[10px] font-medium">
                                                    {item.channel_name}
                                                </span>
                                                {item.occurrences > 1 && (
                                                    <span className="text-[10px] font-semibold">
                                                        ({item.occurrences}x)
                                                    </span>
                                                )}
                                            </div>
                                            <p className="mt-0.5 text-[11px] opacity-90">
                                                {item.message}
                                            </p>
                                            {item.action_hint && (
                                                <p className="mt-1 text-[11px] font-medium">
                                                    Saran: {item.action_hint}
                                                </p>
                                            )}
                                        </div>
                                        <div className="flex shrink-0 items-center gap-1.5">
                                            {item.action_url && (
                                                <Link
                                                    href={item.action_url}
                                                    className="rounded-lg bg-white px-2.5 py-1 text-[11px] font-semibold text-navy shadow-xs hover:bg-surface-muted"
                                                >
                                                    Buka
                                                </Link>
                                            )}
                                            <button
                                                type="button"
                                                onClick={() =>
                                                    router.post(
                                                        `/admin/alerts/${item.id}/resolve`,
                                                        {},
                                                        {
                                                            preserveScroll: true,
                                                        },
                                                    )
                                                }
                                                className="rounded-lg bg-emerald-600 px-2.5 py-1 text-[11px] font-semibold text-white hover:bg-emerald-700"
                                            >
                                                Selesai
                                            </button>
                                        </div>
                                    </div>
                                ))}
                            </div>
                        )}
                    </SectionCard>
                )}

                {liveMonitor && <LiveMonitorCard initial={liveMonitor} />}

                {tiktokAffiliate && (
                    <TikTokAffiliateCard
                        data={tiktokAffiliate}
                        canManage={true}
                        showNotShortcut={false}
                        showChannelsShortcut={true}
                    />
                )}

                {metaSuite && (
                    <MetaCommandCard
                        data={metaSuite}
                        canManageSettings={true}
                        canManageCapi={true}
                        canToggleCampaign={false}
                    />
                )}

                {/* 4 Ringkasan Sistem dan Keamanan */}
                <div className="grid grid-cols-2 gap-3 lg:grid-cols-4 lg:gap-4">
                    <Link
                        href="/users"
                        className="min-w-0 rounded-2xl border border-border-subtle bg-surface p-3.5 hover:border-slate-400 sm:p-4"
                    >
                        <div className="flex items-center justify-between gap-1 text-xs text-text-muted">
                            <span className="truncate">Akun Terdaftar</span>
                            <Users className="h-4 w-4 shrink-0 text-slate-700" />
                        </div>
                        <p className="tabular-nums mt-1.5 text-xl font-semibold text-text-primary sm:text-2xl">
                            {securityStats.active_users}/
                            {securityStats.total_users}
                        </p>
                        <p className="mt-1 text-[11px] text-text-muted">
                            {securityStats.admins} Admin ·{" "}
                            {securityStats.owners} Owner ·{" "}
                            {securityStats.karyawans} Staf
                        </p>
                    </Link>

                    <Link
                        href="/users"
                        className="min-w-0 rounded-2xl border border-border-subtle bg-surface p-3.5 hover:border-slate-400 sm:p-4"
                    >
                        <div className="flex items-center justify-between gap-1 text-xs text-text-muted">
                            <span className="truncate">
                                Aktivitas Login (24j)
                            </span>
                            <ShieldAlert className="h-4 w-4 shrink-0 text-amber-600" />
                        </div>
                        <p className="tabular-nums mt-1.5 text-xl font-semibold text-text-primary sm:text-2xl">
                            {securityStats.login_success_24h} Sukses
                        </p>
                        <p
                            className={`mt-1 text-[11px] tabular-nums ${
                                securityStats.login_blocked_24h > 0
                                    ? "font-medium text-rose-700"
                                    : "text-text-muted"
                            }`}
                        >
                            {securityStats.login_blocked_24h} gagal atau ditolak
                        </p>
                    </Link>

                    <Link
                        href="/settings"
                        className="min-w-0 rounded-2xl border border-border-subtle bg-surface p-3.5 hover:border-slate-400 sm:p-4"
                    >
                        <div className="flex items-center justify-between gap-1 text-xs text-text-muted">
                            <span className="truncate">
                                Koneksi Website junso.id
                            </span>
                            <KeyRound className="h-4 w-4 shrink-0 text-emerald-600" />
                        </div>
                        <p className="mt-1.5 text-xl font-semibold text-text-primary sm:text-2xl">
                            {systemConfig.junso_web_configured
                                ? "Terpasang"
                                : "Belum Lengkap"}
                        </p>
                        <p className="truncate text-[11px] text-text-muted">
                            {systemConfig.junso_web_url || "URL belum diisi"}
                        </p>
                    </Link>

                    <Link
                        href="/sync-logs"
                        className="min-w-0 rounded-2xl border border-border-subtle bg-surface p-3.5 hover:border-slate-400 sm:p-4"
                    >
                        <div className="flex items-center justify-between gap-1 text-xs text-text-muted">
                            <span className="truncate">
                                Sinkronisasi Toko (24j)
                            </span>
                            <Activity className="h-4 w-4 shrink-0 text-navy" />
                        </div>
                        <p className="tabular-nums mt-1.5 text-xl font-semibold text-emerald-700 sm:text-2xl">
                            {systemConfig.sync_success_24h} Berhasil
                        </p>
                        <p
                            className={`mt-1 text-[11px] tabular-nums ${
                                systemConfig.sync_failed_24h > 0
                                    ? "font-medium text-rose-700"
                                    : "text-text-muted"
                            }`}
                        >
                            {systemConfig.sync_failed_24h} gagal dikirim
                        </p>
                    </Link>
                </div>

                {webOverview && (
                    <SectionCard
                        title="Data Tersinkron Website junso.id"
                        subtitle={`Sumber Bridge: ${webOverview.source_url}${webOverview.last_synced_at ? ` · Terakhir ${formatDateTime(webOverview.last_synced_at)}` : ""}`}
                        action={
                            <Link
                                href="/channels"
                                className="text-xs font-semibold text-navy hover:underline"
                            >
                                Uji dan Sinkron →
                            </Link>
                        }
                    >
                        <div className="grid grid-cols-2 gap-2.5 lg:grid-cols-4">
                            <div className="rounded-xl border border-border-subtle bg-surface-muted/40 p-3">
                                <p className="text-[11px] font-semibold text-text-muted">
                                    Produk dan Stok Web
                                </p>
                                <p className="tabular-nums mt-1 text-base font-semibold text-text-primary">
                                    {webOverview.products} produk ·{" "}
                                    {webOverview.web_stock_total.toLocaleString(
                                        "id-ID",
                                    )}{" "}
                                    pcs
                                </p>
                                <p className="mt-0.5 text-[11px] text-text-muted">
                                    Gudang CRM:{" "}
                                    {webOverview.warehouse_sellable_stock.toLocaleString(
                                        "id-ID",
                                    )}{" "}
                                    pcs
                                </p>
                            </div>
                            <div className="rounded-xl border border-border-subtle bg-surface-muted/40 p-3">
                                <p className="text-[11px] font-semibold text-text-muted">
                                    Pesanan Web
                                </p>
                                <p className="tabular-nums mt-1 text-base font-semibold text-text-primary">
                                    {webOverview.orders_total} order
                                </p>
                                <p className="mt-0.5 text-[11px] text-text-muted">
                                    {webOverview.orders_paid} selesai ·{" "}
                                    {webOverview.orders_cancelled} batal
                                </p>
                            </div>
                            <div className="rounded-xl border border-border-subtle bg-surface-muted/40 p-3">
                                <p className="text-[11px] font-semibold text-text-muted">
                                    Unit Pesanan Web
                                </p>
                                <p className="tabular-nums mt-1 text-base font-semibold text-emerald-700">
                                    {webOverview.units_sold} pcs terjual
                                </p>
                                <p className="mt-0.5 text-[11px] text-text-muted">
                                    Total {webOverview.units_total} pcs dipesan
                                </p>
                            </div>
                            <div className="rounded-xl border border-border-subtle bg-surface-muted/40 p-3">
                                <p className="text-[11px] font-semibold text-text-muted">
                                    Pelanggan Web dan Member
                                </p>
                                <p className="tabular-nums mt-1 text-base font-semibold text-text-primary">
                                    {webOverview.customers_count} akun
                                </p>
                                <p className="mt-0.5 text-[11px] text-text-muted">
                                    {webOverview.active_members} member ·{" "}
                                    {webOverview.points_total} poin
                                </p>
                            </div>
                        </div>
                    </SectionCard>
                )}

                {/* Status Koneksi Toko */}
                <SectionCard
                    title="Koneksi Toko Online"
                    action={
                        <Link
                            href="/channels"
                            className="text-xs font-semibold text-navy hover:underline"
                        >
                            Semua Toko →
                        </Link>
                    }
                >
                    <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-3">
                        {channels.map((ch) => (
                            <div
                                key={ch.id}
                                className="flex flex-col justify-between rounded-xl border border-border-subtle bg-surface-muted/40 p-4"
                            >
                                <div>
                                    <div className="flex items-center justify-between gap-2">
                                        <span className="inline-flex items-center gap-1.5 text-xs font-semibold text-text-primary">
                                            <Radio className="h-3.5 w-3.5 text-slate-700" />
                                            {ch.name}
                                        </span>
                                        <span
                                            className={`rounded-full border px-2 py-0.5 text-[11px] font-semibold ${
                                                ch.is_configured
                                                    ? "border-emerald-200 bg-emerald-50 text-emerald-700"
                                                    : "border-amber-200 bg-amber-50 text-amber-800"
                                            }`}
                                        >
                                            {ch.is_configured
                                                ? "Toko Asli"
                                                : "Belum Terhubung"}
                                        </span>
                                    </div>
                                    <p className="mt-2 text-[11px] text-text-muted">
                                        Produk terhubung: {ch.listings_count} ·{" "}
                                        {ch.is_active ? "Aktif" : "Nonaktif"}
                                    </p>
                                    <p className="mt-0.5 text-[11px] text-text-muted">
                                        Terakhir sinkron:{" "}
                                        {formatDateTime(ch.last_synced_at)}
                                    </p>
                                </div>

                                <div className="mt-3 flex flex-wrap gap-2">
                                    <button
                                        type="button"
                                        onClick={() =>
                                            router.post(
                                                `/channels/${ch.id}/test`,
                                            )
                                        }
                                        className="flex-1 rounded-xl bg-navy px-3 py-1.5 text-[11px] font-semibold text-white transition-colors hover:bg-navy-hover"
                                    >
                                        Cek Koneksi
                                    </button>
                                    <Link
                                        href="/channels"
                                        className="rounded-lg border border-border-subtle bg-surface px-3 py-1.5 text-[11px] font-semibold text-text-primary hover:border-slate-400"
                                    >
                                        Detail
                                    </Link>
                                </div>
                            </div>
                        ))}
                    </div>

                    <div className="mt-4 flex flex-wrap items-center gap-3 rounded-xl border border-border-subtle bg-surface-muted/50 px-4 py-2.5 text-xs text-text-muted">
                        <span className="inline-flex items-center gap-1 font-semibold text-text-primary">
                            <CheckCircle2 className="h-3.5 w-3.5 text-emerald-600" />
                            Ringkasan setelan:
                        </span>
                        <span>Shopee ({systemConfig.shopee_env})</span>
                        <span>· TikTok ({systemConfig.tiktok_env})</span>
                        <span>· Analisis ({systemConfig.ai_provider})</span>
                        <span>
                            · Kirim stok otomatis:{" "}
                            {systemConfig.auto_sync_stock ? "Aktif" : "Mati"}
                        </span>
                    </div>
                </SectionCard>

                {/* Ringkasan Kunci Login Toko (Gratis) dan Pemakaian Token AI Riil */}
                {tokenMonitor && (
                    <SectionCard
                        title="Kunci API toko dan pemakaian token AI"
                        subtitle="Sesi login API toko online diperpanjang otomatis. Kuota token hanya untuk AI."
                        action={
                            <Link
                                href="/admin/tokens"
                                className="inline-flex items-center gap-1 text-xs font-semibold text-navy hover:underline"
                            >
                                <KeyRound className="h-3.5 w-3.5" />
                                Buka Monitor Token dan AI →
                            </Link>
                        }
                    >
                        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-4">
                            {tokenMonitor.channel_tokens.map((tk) => (
                                <div
                                    key={tk.id}
                                    className="rounded-xl border border-border-subtle bg-surface-muted/40 p-3 text-xs"
                                >
                                    <div className="flex flex-wrap items-center justify-between gap-1.5">
                                        <span className="font-semibold text-text-primary">
                                            {tk.name}
                                        </span>
                                        <span
                                            className={`rounded-full border px-2 py-0.5 text-[10px] font-semibold ${
                                                tk.status === "active"
                                                    ? "border-emerald-200 bg-emerald-50 text-emerald-700"
                                                    : tk.status ===
                                                        "expiring_soon"
                                                      ? "border-amber-200 bg-amber-50 text-amber-800"
                                                      : tk.status === "expired"
                                                        ? "border-red-200 bg-red-50 text-red-700"
                                                        : "border-border-subtle bg-surface text-text-muted"
                                            }`}
                                        >
                                            {tk.status === "active"
                                                ? "Aktif · Gratis"
                                                : tk.status === "expiring_soon"
                                                  ? "Segera Perpanjang"
                                                  : tk.status === "expired"
                                                    ? "Perlu Login Ulang"
                                                    : "Belum Terhubung"}
                                        </span>
                                    </div>
                                    <p className="mt-1.5 font-semibold text-text-primary tabular-nums">
                                        {tk.remaining_label}
                                    </p>
                                    {tk.expires_at && (
                                        <p className="mt-0.5 text-[11px] text-text-muted">
                                            {tk.code === "meta"
                                                ? "Login ulang sebelum: "
                                                : "Auto-perpanjang s/d: "}
                                            {formatDateTime(tk.expires_at)}
                                        </p>
                                    )}
                                </div>
                            ))}
                            <div className="rounded-xl border border-indigo-200/80 bg-indigo-50/40 p-3 text-xs">
                                <div className="flex items-center justify-between gap-2">
                                    <span className="font-semibold text-text-primary">
                                        Token AI ({tokenMonitor.ai_provider})
                                    </span>
                                    <span
                                        className={`rounded-full border px-2 py-0.5 text-[10px] font-semibold ${
                                            tokenMonitor.ai_api_key_set &&
                                            tokenMonitor.ai_provider !== "local"
                                                ? "border-emerald-200 bg-emerald-50 text-emerald-700"
                                                : "border-amber-200 bg-amber-50 text-amber-800"
                                        }`}
                                    >
                                        {tokenMonitor.ai_api_key_set &&
                                        tokenMonitor.ai_provider !== "local"
                                            ? "API Aktif"
                                            : "Lokal"}
                                    </span>
                                </div>
                                <p className="mt-1.5 text-sm font-bold text-navy tabular-nums">
                                    {tokenMonitor.ai_today.total_tokens.toLocaleString(
                                        "id-ID",
                                    )}{" "}
                                    token hari ini
                                </p>
                                <p className="mt-0.5 text-[11px] text-text-muted tabular-nums">
                                    30 hari:{" "}
                                    {tokenMonitor.ai_30d.total_tokens.toLocaleString(
                                        "id-ID",
                                    )}{" "}
                                    token · {tokenMonitor.ai_30d.requests}{" "}
                                    panggilan
                                </p>
                            </div>
                        </div>
                    </SectionCard>
                )}

                {/* Riwayat Login dan Sinkronisasi */}
                <div className="grid grid-cols-1 gap-3.5 lg:grid-cols-2">
                    <SectionCard
                        title="Riwayat Login"
                        action={
                            <Link
                                href="/users"
                                className="text-xs font-semibold text-navy hover:underline"
                            >
                                Semua →
                            </Link>
                        }
                    >
                        <div className="divide-y divide-border-subtle">
                            {recentAuditLogs.length === 0 ? (
                                <p className="py-6 text-center text-xs text-text-muted">
                                    Belum ada catatan login terbaru.
                                </p>
                            ) : (
                                recentAuditLogs.map((log) => (
                                    <div
                                        key={log.id}
                                        className="flex items-center justify-between gap-2 py-2.5 text-xs"
                                    >
                                        <div className="min-w-0">
                                            <p className="truncate font-semibold text-text-primary">
                                                {log.email}{" "}
                                                <span className="font-mono text-[11px] font-normal text-text-muted">
                                                    ({log.ip_address || "-"})
                                                </span>
                                            </p>
                                            <p className="truncate text-[11px] text-text-muted">
                                                {log.note} ·{" "}
                                                {formatDateTime(log.created_at)}
                                            </p>
                                        </div>
                                        <span className="shrink-0 rounded-md border border-border-subtle bg-surface-muted px-2 py-0.5 text-[11px] font-semibold text-text-primary">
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
                                className="text-xs font-semibold text-navy hover:underline"
                            >
                                Semua →
                            </Link>
                        }
                    >
                        <div className="divide-y divide-border-subtle">
                            {recentSyncLogs.length === 0 ? (
                                <p className="py-6 text-center text-xs text-text-muted">
                                    Belum ada riwayat pengiriman data.
                                </p>
                            ) : (
                                recentSyncLogs.map((log) => (
                                    <div
                                        key={log.id}
                                        className="flex items-center justify-between gap-2 py-2.5 text-xs"
                                    >
                                        <div className="min-w-0">
                                            <p className="truncate font-semibold text-text-primary">
                                                {log.channel_name} · {log.topic}
                                            </p>
                                            <p className="truncate text-[11px] text-text-muted">
                                                {log.message || log.direction} ·{" "}
                                                {formatDateTime(log.created_at)}
                                            </p>
                                        </div>
                                        <span
                                            className={`shrink-0 rounded-md border px-2 py-0.5 text-[11px] font-semibold ${statusBadgeClass(log.status)}`}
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
            </div>
        </>
    );
}
