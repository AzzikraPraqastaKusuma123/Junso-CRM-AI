import { Head, Link, router, usePage } from '@inertiajs/react';
import {
    Activity,
    CheckCircle2,
    KeyRound,
    Radio,
    Settings,
    ShieldAlert,
    ShieldCheck,
    Users,
} from 'lucide-react';
import { SectionCard } from '@/components/ui';
import { formatDateTime, statusBadgeClass } from '@/lib/format';
import type { SharedProps } from '@/types';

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

export default function AdminDashboard() {
    const {
        auth,
        channels,
        securityStats,
        recentAuditLogs,
        recentSyncLogs,
        systemConfig,
    } = usePage<AdminDashboardProps>().props;

    return (
        <>
            <Head title="Administrator System Center" />

            <div className="space-y-6">
                {/* Admin Dark Slate Banner */}
                <div className="flex flex-col justify-between gap-4 rounded-2xl bg-gradient-to-br from-slate-800 via-slate-900 to-indigo-950 p-5 text-white shadow-lg sm:flex-row sm:items-center sm:p-6">
                    <div>
                        <span className="inline-flex items-center gap-1.5 rounded-full bg-white/15 px-3 py-0.5 text-[10px] font-bold tracking-wider uppercase">
                            <ShieldCheck className="h-3.5 w-3.5" />
                            Administrator · IT &amp; Security Control
                        </span>
                        <h1 className="mt-2 text-xl font-extrabold sm:text-2xl">
                            Pusat Sistem, API &amp; Keamanan Akun
                        </h1>
                        <p className="mt-1 text-xs text-slate-300">
                            Halo {auth.user?.name}. Halaman khusus Administrator
                            untuk mengelola user/role, keamanan login CAPTCHA,
                            kredensial API, dan kesehatan webhook.
                        </p>
                    </div>

                    <div className="flex flex-wrap gap-2">
                        <Link
                            href="/users"
                            className="inline-flex items-center gap-1.5 rounded-xl bg-white px-4 py-2 text-xs font-bold text-slate-900 hover:bg-slate-100"
                        >
                            <Users className="h-3.5 w-3.5" />
                            Kelola User
                        </Link>
                        <Link
                            href="/settings"
                            className="inline-flex items-center gap-1.5 rounded-xl border border-white/25 bg-white/10 px-4 py-2 text-xs font-bold text-white hover:bg-white/20"
                        >
                            <Settings className="h-3.5 w-3.5" />
                            API &amp; Bridge
                        </Link>
                    </div>
                </div>

                {/* 4 Metrik Sistem & Keamanan */}
                <div className="grid grid-cols-2 gap-3 lg:grid-cols-4 lg:gap-4">
                    <Link
                        href="/users"
                        className="rounded-2xl border border-border-subtle bg-surface p-4 shadow-xs hover:border-slate-400"
                    >
                        <div className="flex items-center justify-between text-xs text-text-muted">
                            <span>Akun Terdaftar</span>
                            <Users className="h-4 w-4 text-slate-700" />
                        </div>
                        <p className="tabular-nums mt-1.5 text-2xl font-extrabold text-text-primary">
                            {securityStats.active_users}/{securityStats.total_users}
                        </p>
                        <p className="mt-1 text-[11px] text-text-muted">
                            {securityStats.admins} Admin · {securityStats.owners}{' '}
                            Owner · {securityStats.karyawans} Karyawan
                        </p>
                    </Link>

                    <Link
                        href="/users"
                        className="rounded-2xl border border-border-subtle bg-surface p-4 shadow-xs hover:border-slate-400"
                    >
                        <div className="flex items-center justify-between text-xs text-text-muted">
                            <span>Keamanan Login (24j)</span>
                            <ShieldAlert className="h-4 w-4 text-amber-600" />
                        </div>
                        <p className="tabular-nums mt-1.5 text-2xl font-extrabold text-text-primary">
                            {securityStats.login_success_24h} Sukses
                        </p>
                        <p className="mt-1 text-[11px] text-rose-600">
                            {securityStats.login_blocked_24h} gagal / blokir
                            CAPTCHA
                        </p>
                    </Link>

                    <Link
                        href="/settings"
                        className="rounded-2xl border border-border-subtle bg-surface p-4 shadow-xs hover:border-slate-400"
                    >
                        <div className="flex items-center justify-between text-xs text-text-muted">
                            <span>Bridge Website junso.id</span>
                            <KeyRound className="h-4 w-4 text-emerald-600" />
                        </div>
                        <p className="mt-1.5 text-lg font-extrabold text-text-primary">
                            {systemConfig.junso_web_configured
                                ? 'Terpasang'
                                : 'Belum Lengkap'}
                        </p>
                        <p className="truncate text-[11px] text-text-muted">
                            {systemConfig.junso_web_url || 'URL belum diatur'}
                        </p>
                    </Link>

                    <Link
                        href="/sync-logs"
                        className="rounded-2xl border border-border-subtle bg-surface p-4 shadow-xs hover:border-slate-400"
                    >
                        <div className="flex items-center justify-between text-xs text-text-muted">
                            <span>Log Webhook (24j)</span>
                            <Activity className="h-4 w-4 text-navy" />
                        </div>
                        <p className="tabular-nums mt-1.5 text-2xl font-extrabold text-emerald-600">
                            {systemConfig.sync_success_24h} OK
                        </p>
                        <p className="mt-1 text-[11px] text-rose-600">
                            {systemConfig.sync_failed_24h} gagal sinkronisasi
                        </p>
                    </Link>
                </div>

                {/* Status Konektivitas Kanal & Konfigurasi */}
                <SectionCard
                    title="Konektivitas Kanal & Diagnostik API"
                    subtitle="Uji koneksi langsung dan konfigurasi environment Sandbox / Production"
                    action={
                        <Link
                            href="/channels"
                            className="text-xs font-bold text-navy hover:underline"
                        >
                            Kelola Semua Kanal →
                        </Link>
                    }
                >
                    <div className="grid gap-3 md:grid-cols-3">
                        {channels.map((ch) => (
                            <div
                                key={ch.id}
                                className="flex flex-col justify-between rounded-xl border border-border-subtle bg-surface-muted/40 p-4"
                            >
                                <div>
                                    <div className="flex items-center justify-between gap-2">
                                        <span className="inline-flex items-center gap-1.5 text-xs font-bold text-text-primary">
                                            <Radio className="h-3.5 w-3.5 text-slate-700" />
                                            {ch.name}
                                        </span>
                                        <span
                                            className={`rounded-full border px-2 py-0.5 text-[10px] font-bold uppercase ${
                                                ch.is_configured
                                                    ? 'border-emerald-200 bg-emerald-50 text-emerald-700'
                                                    : 'border-amber-200 bg-amber-50 text-amber-800'
                                            }`}
                                        >
                                            {ch.is_configured
                                                ? 'LIVE'
                                                : 'SANDBOX'}
                                        </span>
                                    </div>
                                    <p className="mt-2 text-[11px] text-text-muted">
                                        Listing aktif: {ch.listings_count} SKU ·
                                        Status:{' '}
                                        {ch.is_active ? 'Aktif' : 'Nonaktif'}
                                    </p>
                                    <p className="mt-0.5 text-[10px] text-text-muted">
                                        Sync:{' '}
                                        {formatDateTime(ch.last_synced_at)}
                                    </p>
                                </div>

                                <div className="mt-3 flex gap-2">
                                    <button
                                        type="button"
                                        onClick={() =>
                                            router.post(
                                                `/channels/${ch.id}/test`,
                                            )
                                        }
                                        className="flex-1 rounded-lg bg-slate-800 px-3 py-1.5 text-[11px] font-bold text-white hover:bg-slate-900"
                                    >
                                        Uji Koneksi
                                    </button>
                                    <Link
                                        href="/channels"
                                        className="rounded-lg border border-border-subtle bg-surface px-3 py-1.5 text-[11px] font-semibold text-text-primary"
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
                            Environment:
                        </span>
                        <span>Shopee ({systemConfig.shopee_env})</span>
                        <span>· TikTok ({systemConfig.tiktok_env})</span>
                        <span>· AI Engine ({systemConfig.ai_provider})</span>
                        <span>
                            · Auto Sync Stok:{' '}
                            {systemConfig.auto_sync_stock ? 'ON' : 'OFF'}
                        </span>
                    </div>
                </SectionCard>

                {/* Audit Log Keamanan + Log Sinkronisasi Sistem */}
                <div className="grid gap-5 lg:grid-cols-2">
                    <SectionCard
                        title="Audit Aktivitas Login Terbaru"
                        action={
                            <Link
                                href="/users"
                                className="text-xs font-bold text-navy hover:underline"
                            >
                                Lihat Semua →
                            </Link>
                        }
                    >
                        <div className="divide-y divide-border-subtle">
                            {recentAuditLogs.length === 0 ? (
                                <p className="py-6 text-center text-xs text-text-muted">
                                    Belum ada riwayat otentikasi.
                                </p>
                            ) : (
                                recentAuditLogs.map((log) => (
                                    <div
                                        key={log.id}
                                        className="flex items-center justify-between gap-2 py-2.5 text-xs"
                                    >
                                        <div className="min-w-0">
                                            <p className="truncate font-bold text-text-primary">
                                                {log.email}{' '}
                                                <span className="font-mono text-[10px] font-normal text-text-muted">
                                                    ({log.ip_address || '-'})
                                                </span>
                                            </p>
                                            <p className="truncate text-[11px] text-text-muted">
                                                {log.note} ·{' '}
                                                {formatDateTime(log.created_at)}
                                            </p>
                                        </div>
                                        <span className="shrink-0 rounded-md border border-border-subtle bg-surface-muted px-2 py-0.5 text-[10px] font-bold uppercase">
                                            {log.event}
                                        </span>
                                    </div>
                                ))
                            )}
                        </div>
                    </SectionCard>

                    <SectionCard
                        title="Log Sinkronisasi API & Webhook"
                        action={
                            <Link
                                href="/sync-logs"
                                className="text-xs font-bold text-navy hover:underline"
                            >
                                Buka Log →
                            </Link>
                        }
                    >
                        <div className="divide-y divide-border-subtle">
                            {recentSyncLogs.length === 0 ? (
                                <p className="py-6 text-center text-xs text-text-muted">
                                    Belum ada aktivitas sinkronisasi.
                                </p>
                            ) : (
                                recentSyncLogs.map((log) => (
                                    <div
                                        key={log.id}
                                        className="flex items-center justify-between gap-2 py-2.5 text-xs"
                                    >
                                        <div className="min-w-0">
                                            <p className="truncate font-bold text-text-primary">
                                                [{log.channel_name}] {log.topic}
                                            </p>
                                            <p className="truncate text-[11px] text-text-muted">
                                                {log.message || log.direction} ·{' '}
                                                {formatDateTime(log.created_at)}
                                            </p>
                                        </div>
                                        <span
                                            className={`shrink-0 rounded-md border px-2 py-0.5 text-[10px] font-bold uppercase ${statusBadgeClass(log.status)}`}
                                        >
                                            {log.status}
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
