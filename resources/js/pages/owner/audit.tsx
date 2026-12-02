import { Head, Link, usePage } from '@inertiajs/react';
import { KeyRound, ShieldCheck } from 'lucide-react';
import { SectionCard } from '@/components/ui';
import { formatDateTime } from '@/lib/format';
import type { SharedProps, UserRoleCode } from '@/types';

type UserRow = {
    id: number;
    name: string;
    email: string;
    role: UserRoleCode;
    role_label: string;
    is_active: boolean;
    last_login_at: string | null;
    last_login_ip: string | null;
};

type AuditRow = {
    id: number;
    email: string;
    role: string | null;
    event: string;
    ip_address: string | null;
    note: string | null;
    created_at: string | null;
};

type OwnerAuditProps = SharedProps & {
    users: UserRow[];
    auditLogs: AuditRow[];
};

export default function OwnerAudit() {
    const { users, auditLogs } = usePage<OwnerAuditProps>().props;

    return (
        <>
            <Head title="Audit Keamanan Tim (Owner)" />

            <div className="space-y-6">
                <div className="flex flex-wrap items-end justify-between gap-3">
                    <div>
                        <h1 className="text-xl font-extrabold tracking-tight text-text-primary sm:text-2xl">
                            Audit Keamanan Akun &amp; Login Tim
                        </h1>
                        <p className="mt-0.5 text-xs text-text-muted sm:text-sm">
                            Mode pantau Owner. Penambahan user atau ubah sandi
                            akun lain dikelola oleh Administrator.
                        </p>
                    </div>

                    <div className="flex items-center gap-2">
                        <Link
                            href="/owner"
                            className="rounded-xl border border-border-subtle bg-surface px-3.5 py-2 text-xs font-semibold text-text-muted hover:text-text-primary"
                        >
                            ← Laporan Owner
                        </Link>
                        <Link
                            href="/account/security"
                            className="inline-flex items-center gap-1.5 rounded-xl bg-navy px-3.5 py-2 text-xs font-bold text-white"
                        >
                            <KeyRound className="h-3.5 w-3.5" />
                            Ubah Sandi Saya
                        </Link>
                    </div>
                </div>

                <SectionCard title="Daftar Akun & Aktivitas Terakhir">
                    <div className="overflow-x-auto">
                        <table className="w-full text-left text-xs">
                            <thead className="border-b border-border-subtle text-[11px] font-semibold text-text-muted">
                                <tr>
                                    <th className="py-2 pr-3">Nama &amp; Email</th>
                                    <th className="px-2 py-2">Role</th>
                                    <th className="px-2 py-2">Status</th>
                                    <th className="py-2 pl-2">Login Terakhir</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-border-subtle">
                                {users.map((u) => (
                                    <tr key={u.id}>
                                        <td className="py-2.5 pr-3">
                                            <p className="font-bold text-text-primary">
                                                {u.name}
                                            </p>
                                            <p className="text-[11px] text-text-muted">
                                                {u.email}
                                            </p>
                                        </td>
                                        <td className="px-2 py-2.5">
                                            <span className="rounded-md border border-border-subtle bg-surface-muted px-2 py-0.5 text-[10px] font-bold uppercase">
                                                {u.role_label}
                                            </span>
                                        </td>
                                        <td className="px-2 py-2.5">
                                            <span
                                                className={`rounded-full px-2 py-0.5 text-[10px] font-bold ${
                                                    u.is_active
                                                        ? 'bg-emerald-50 text-emerald-700'
                                                        : 'bg-rose-50 text-rose-700'
                                                }`}
                                            >
                                                {u.is_active
                                                    ? 'Aktif'
                                                    : 'Nonaktif'}
                                            </span>
                                        </td>
                                        <td className="tabular-nums py-2.5 pl-2 text-text-muted">
                                            {formatDateTime(u.last_login_at)}
                                            {u.last_login_ip
                                                ? ` · IP ${u.last_login_ip}`
                                                : ''}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                </SectionCard>

                <SectionCard
                    title="Riwayat Keamanan Login CAPTCHA"
                    action={
                        <span className="inline-flex items-center gap-1 text-xs font-semibold text-navy">
                            <ShieldCheck className="h-4 w-4" />
                            Log Real-Time
                        </span>
                    }
                >
                    <div className="overflow-x-auto">
                        <table className="w-full text-left text-xs">
                            <thead className="border-b border-border-subtle text-[11px] font-semibold text-text-muted">
                                <tr>
                                    <th className="py-2 pr-3">Waktu</th>
                                    <th className="px-2 py-2">Email</th>
                                    <th className="px-2 py-2">Event</th>
                                    <th className="px-2 py-2">IP</th>
                                    <th className="py-2 pl-2">Catatan</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-border-subtle">
                                {auditLogs.length === 0 ? (
                                    <tr>
                                        <td
                                            colSpan={5}
                                            className="py-6 text-center text-text-muted"
                                        >
                                            Belum ada riwayat otentikasi.
                                        </td>
                                    </tr>
                                ) : (
                                    auditLogs.map((log) => (
                                        <tr key={log.id}>
                                            <td className="tabular-nums py-2.5 pr-3 text-text-muted">
                                                {formatDateTime(log.created_at)}
                                            </td>
                                            <td className="px-2 py-2.5 font-semibold">
                                                {log.email}
                                            </td>
                                            <td className="px-2 py-2.5 uppercase font-bold text-navy">
                                                {log.event}
                                            </td>
                                            <td className="px-2 py-2.5 font-mono text-[11px] text-text-muted">
                                                {log.ip_address || '—'}
                                            </td>
                                            <td className="py-2.5 pl-2 text-text-muted">
                                                {log.note || '—'}
                                            </td>
                                        </tr>
                                    ))
                                )}
                            </tbody>
                        </table>
                    </div>
                </SectionCard>
            </div>
        </>
    );
}
