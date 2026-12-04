import { Head, Link, router, usePage } from '@inertiajs/react';
import {
    Activity,
    CheckCircle2,
    KeyRound,
    Radio,
    Settings,
    ShieldAlert,
    Users,
} from 'lucide-react';
import { PageHeader, SectionCard, WorkflowStepsBar } from '@/components/ui';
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
        case 'login_success':
            return 'Berhasil Masuk';
        case 'captcha_failed':
            return 'Salah CAPTCHA';
        case 'locked_out':
            return 'Terkunci Sementara';
        case 'login_failed':
            return 'Sandi Salah';
        case 'inactive_blocked':
            return 'Akun Nonaktif';
        case 'password_changed':
            return 'Ganti Sandi';
        case 'logout':
            return 'Keluar';
        default:
            return event;
    }
}

export default function AdminDashboard() {
    const {
        auth,
        channels,
        webOverview,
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
                <PageHeader
                    title="Kontrol Sistem"
                    actions={
                        <>
                            <Link
                                href="/users"
                                className="inline-flex items-center gap-1.5 rounded-xl bg-slate-800 px-4 py-2 text-xs font-bold text-white hover:bg-slate-900"
                            >
                                <Users className="h-3.5 w-3.5" />
                                Akun Tim
                            </Link>
                            <Link
                                href="/settings"
                                className="inline-flex items-center gap-1.5 rounded-xl border border-border-subtle bg-surface px-3.5 py-2 text-xs font-semibold text-text-primary hover:border-slate-400"
                            >
                                <Settings className="h-3.5 w-3.5" />
                                Setelan API
                            </Link>
                        </>
                    }
                />

                <WorkflowStepsBar
                    steps={[
                        {
                            step: 1,
                            title: 'Akun Tim',
                            count: securityStats.active_users,
                            countLabel: 'aktif',
                            href: '/users',
                            tone: 'slate',
                        },
                        {
                            step: 2,
                            title: 'Toko Online',
                            count: activeChannels,
                            countLabel: 'aktif',
                            href: '/channels',
                            tone: 'indigo',
                        },
                        {
                            step: 3,
                            title: 'Peringatan 24j',
                            count:
                                securityStats.login_blocked_24h +
                                systemConfig.sync_failed_24h,
                            countLabel: 'perlu cek',
                            href: '/sync-logs',
                            tone: 'amber',
                        },
                    ]}
                />

                {/* 4 Ringkasan Sistem & Keamanan */}
                <div className="grid grid-cols-2 gap-3 lg:grid-cols-4 lg:gap-4">
                    <Link
                        href="/users"
                        className="min-w-0 rounded-2xl border border-border-subtle bg-surface p-3.5 hover:border-slate-400 sm:p-4"
                    >
                        <div className="flex items-center justify-between gap-1 text-xs text-text-muted">
                            <span className="truncate">Akun Terdaftar</span>
                            <Users className="h-4 w-4 shrink-0 text-slate-700" />
                        </div>
                        <p className="tabular-nums mt-1.5 text-xl font-bold text-text-primary sm:text-2xl">
                            {securityStats.active_users}/{securityStats.total_users}
                        </p>
                        <p className="mt-1 text-[11px] text-text-muted">
                            {securityStats.admins} Admin · {securityStats.owners}{' '}
                            Owner · {securityStats.karyawans} Staf
                        </p>
                    </Link>

                    <Link
                        href="/users"
                        className="min-w-0 rounded-2xl border border-border-subtle bg-surface p-3.5 hover:border-slate-400 sm:p-4"
                    >
                        <div className="flex items-center justify-between gap-1 text-xs text-text-muted">
                            <span className="truncate">Aktivitas Login (24j)</span>
                            <ShieldAlert className="h-4 w-4 shrink-0 text-amber-600" />
                        </div>
                        <p className="tabular-nums mt-1.5 text-xl font-bold text-text-primary sm:text-2xl">
                            {securityStats.login_success_24h} Sukses
                        </p>
                        <p className="mt-1 text-[11px] text-rose-700">
                            {securityStats.login_blocked_24h} gagal atau ditolak
                        </p>
                    </Link>

                    <Link
                        href="/settings"
                        className="min-w-0 rounded-2xl border border-border-subtle bg-surface p-3.5 hover:border-slate-400 sm:p-4"
                    >
                        <div className="flex items-center justify-between gap-1 text-xs text-text-muted">
                            <span className="truncate">Koneksi Website junso.id</span>
                            <KeyRound className="h-4 w-4 shrink-0 text-emerald-600" />
                        </div>
                        <p className="mt-1.5 text-base font-bold text-text-primary sm:text-lg">
                            {systemConfig.junso_web_configured
                                ? 'Sudah Terpasang'
                                : 'Belum Lengkap'}
                        </p>
                        <p className="truncate text-[11px] text-text-muted">
                            {systemConfig.junso_web_url || 'URL belum diisi'}
                        </p>
                    </Link>

                    <Link
                        href="/sync-logs"
                        className="min-w-0 rounded-2xl border border-border-subtle bg-surface p-3.5 hover:border-slate-400 sm:p-4"
                    >
                        <div className="flex items-center justify-between gap-1 text-xs text-text-muted">
                            <span className="truncate">Sinkronisasi Toko (24j)</span>
                            <Activity className="h-4 w-4 shrink-0 text-navy" />
                        </div>
                        <p className="tabular-nums mt-1.5 text-xl font-bold text-emerald-700 sm:text-2xl">
                            {systemConfig.sync_success_24h} Berhasil
                        </p>
                        <p className="mt-1 text-[11px] text-rose-700">
                            {systemConfig.sync_failed_24h} gagal dikirim
                        </p>
                    </Link>
                </div>

                {webOverview && (
                    <SectionCard
                        title="Data Tersinkron Website junso.id"
                        subtitle={`Sumber Bridge: ${webOverview.source_url}${webOverview.last_synced_at ? ` · Terakhir ${formatDateTime(webOverview.last_synced_at)}` : ''}`}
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
                                <p className="tabular-nums mt-1 text-base font-bold text-text-primary">
                                    {webOverview.products} produk ·{' '}
                                    {webOverview.web_stock_total.toLocaleString(
                                        'id-ID',
                                    )}{' '}
                                    pcs
                                </p>
                                <p className="mt-0.5 text-[11px] text-text-muted">
                                    Gudang CRM:{' '}
                                    {webOverview.warehouse_sellable_stock.toLocaleString(
                                        'id-ID',
                                    )}{' '}
                                    pcs
                                </p>
                            </div>
                            <div className="rounded-xl border border-border-subtle bg-surface-muted/40 p-3">
                                <p className="text-[11px] font-semibold text-text-muted">
                                    Pesanan Web
                                </p>
                                <p className="tabular-nums mt-1 text-base font-bold text-text-primary">
                                    {webOverview.orders_total} order
                                </p>
                                <p className="mt-0.5 text-[11px] text-text-muted">
                                    {webOverview.orders_paid} selesai ·{' '}
                                    {webOverview.orders_cancelled} batal
                                </p>
                            </div>
                            <div className="rounded-xl border border-border-subtle bg-surface-muted/40 p-3">
                                <p className="text-[11px] font-semibold text-text-muted">
                                    Unit Pesanan Web
                                </p>
                                <p className="tabular-nums mt-1 text-base font-bold text-emerald-700">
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
                                <p className="tabular-nums mt-1 text-base font-bold text-text-primary">
                                    {webOverview.customers_count} akun
                                </p>
                                <p className="mt-0.5 text-[11px] text-text-muted">
                                    {webOverview.active_members} member ·{' '}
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
                                            className={`rounded-full border px-2 py-0.5 text-[10px] font-bold ${
                                                ch.is_configured
                                                    ? 'border-emerald-200 bg-emerald-50 text-emerald-700'
                                                    : 'border-amber-200 bg-amber-50 text-amber-800'
                                            }`}
                                        >
                                            {ch.is_configured
                                                ? 'Toko Asli'
                                                : 'Mode Simulasi'}
                                        </span>
                                    </div>
                                    <p className="mt-2 text-[11px] text-text-muted">
                                        Produk terhubung: {ch.listings_count} ·{' '}
                                        {ch.is_active ? 'Aktif' : 'Nonaktif'}
                                    </p>
                                    <p className="mt-0.5 text-[10px] text-text-muted">
                                        Terakhir sinkron:{' '}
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
                            · Kirim stok otomatis:{' '}
                            {systemConfig.auto_sync_stock ? 'Aktif' : 'Mati'}
                        </span>
                    </div>
                </SectionCard>

                {/* Riwayat Login & Sinkronisasi */}
                <div className="grid gap-3.5 lg:grid-cols-2">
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
                                        <span className="shrink-0 rounded-md border border-border-subtle bg-surface-muted px-2 py-0.5 text-[10px] font-semibold text-text-primary">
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
                                            <p className="truncate font-bold text-text-primary">
                                                {log.channel_name} · {log.topic}
                                            </p>
                                            <p className="truncate text-[11px] text-text-muted">
                                                {log.message || log.direction} ·{' '}
                                                {formatDateTime(log.created_at)}
                                            </p>
                                        </div>
                                        <span
                                            className={`shrink-0 rounded-md border px-2 py-0.5 text-[10px] font-bold uppercase ${statusBadgeClass(log.status)}`}
                                        >
                                            {log.status === 'success'
                                                ? 'Sukses'
                                                : log.status === 'failed'
                                                  ? 'Gagal'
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
