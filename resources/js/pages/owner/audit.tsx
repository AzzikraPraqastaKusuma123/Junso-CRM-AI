import { Head, Link, usePage } from "@inertiajs/react";
import { KeyRound, ShieldCheck } from "lucide-react";
import { RolePersonAvatar } from "@/components/owner-note-widgets";
import { PageHeader, SectionCard } from "@/components/ui";
import { formatDateTime } from "@/lib/format";
import type { SharedProps, UserRoleCode } from "@/types";

type UserRow = {
    id: number;
    name: string;
    email: string;
    role: UserRoleCode;
    role_label: string;
    avatar_url?: string | null;
    avatar_preset?: string | null;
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

            <div className="space-y-3.5">
                <PageHeader
                    title="Audit Login Tim"
                    actions={
                        <div className="flex items-center gap-2">
                            <Link
                                href="/owner"
                                className="rounded-xl border border-border-subtle bg-surface px-3.5 py-2 text-xs font-semibold text-text-muted hover:text-text-primary"
                            >
                                ← Beranda
                            </Link>
                            <Link
                                href="/account/security"
                                className="inline-flex justify-center items-center gap-1.5 rounded-lg bg-navy px-3.5 h-9 text-[13px] font-medium text-white"
                            >
                                <KeyRound className="h-3.5 w-3.5" />
                                Profil Saya
                            </Link>
                        </div>
                    }
                />

                <SectionCard title="Aktivitas Akun">
                    <div className="space-y-2 md:hidden">
                        {users.map((u) => (
                            <div
                                key={u.id}
                                className="rounded-xl border border-border-subtle bg-surface-muted/40 p-3 text-xs"
                            >
                                <div className="flex items-start justify-between gap-2">
                                    <div className="flex min-w-0 items-center gap-2.5">
                                        <RolePersonAvatar
                                            variant={
                                                u.role === "owner"
                                                    ? "owner"
                                                    : "karyawan"
                                            }
                                            avatarUrl={u.avatar_url}
                                            preset={u.avatar_preset}
                                            size="sm"
                                        />
                                        <div className="min-w-0">
                                            <p className="truncate font-semibold text-text-primary">
                                                {u.name}
                                            </p>
                                            <p className="truncate text-[11px] text-text-muted">
                                                {u.email}
                                            </p>
                                        </div>
                                    </div>
                                    <span
                                        className={`shrink-0 rounded-full px-2 py-0.5 text-[11px] font-semibold ${
                                            u.is_active
                                                ? "bg-emerald-50 text-emerald-700"
                                                : "bg-rose-50 text-rose-700"
                                        }`}
                                    >
                                        {u.is_active ? "Aktif" : "Nonaktif"}
                                    </span>
                                </div>
                                <div className="mt-2 flex flex-wrap items-center justify-between gap-1.5 border-t border-border-subtle pt-2 text-[11px] text-text-muted">
                                    <span className="rounded-md border border-border-subtle bg-surface px-2 py-0.5 text-[11px] font-semibold text-text-primary">
                                        {u.role_label}
                                    </span>
                                    <span className="tabular-nums">
                                        {formatDateTime(u.last_login_at)}
                                        {u.last_login_ip
                                            ? ` · IP ${u.last_login_ip}`
                                            : ""}
                                    </span>
                                </div>
                            </div>
                        ))}
                    </div>

                    <div className="hidden overflow-x-auto md:block">
                        <table className="w-full text-left text-xs">
                            <thead className="border-b border-border-subtle text-[11px] font-semibold text-text-muted">
                                <tr>
                                    <th className="py-2 pr-3">Nama Pengguna</th>
                                    <th className="px-2 py-2">Role</th>
                                    <th className="px-2 py-2">Status</th>
                                    <th className="py-2 pl-2">
                                        Login Terakhir
                                    </th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-border-subtle">
                                {users.map((u) => (
                                    <tr key={u.id}>
                                        <td className="py-2.5 pr-3">
                                            <div className="flex items-center gap-2.5">
                                                <RolePersonAvatar
                                                    variant={
                                                        u.role === "owner"
                                                            ? "owner"
                                                            : "karyawan"
                                                    }
                                                    avatarUrl={u.avatar_url}
                                                    preset={u.avatar_preset}
                                                    size="sm"
                                                />
                                                <div>
                                                    <p className="font-semibold text-text-primary">
                                                        {u.name}
                                                    </p>
                                                    <p className="text-[11px] text-text-muted">
                                                        {u.email}
                                                    </p>
                                                </div>
                                            </div>
                                        </td>
                                        <td className="px-2 py-2.5">
                                            <span className="rounded-md border border-border-subtle bg-surface-muted px-2 py-0.5 text-[11px] font-semibold">
                                                {u.role_label}
                                            </span>
                                        </td>
                                        <td className="px-2 py-2.5">
                                            <span
                                                className={`rounded-full px-2 py-0.5 text-[11px] font-semibold ${
                                                    u.is_active
                                                        ? "bg-emerald-50 text-emerald-700"
                                                        : "bg-rose-50 text-rose-700"
                                                }`}
                                            >
                                                {u.is_active
                                                    ? "Aktif"
                                                    : "Nonaktif"}
                                            </span>
                                        </td>
                                        <td className="tabular-nums py-2.5 pl-2 text-text-muted">
                                            {formatDateTime(u.last_login_at)}
                                            {u.last_login_ip
                                                ? ` · IP ${u.last_login_ip}`
                                                : ""}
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
                    {auditLogs.length === 0 ? (
                        <p className="py-6 text-center text-xs text-text-muted">
                            Belum ada riwayat otentikasi.
                        </p>
                    ) : (
                        <>
                            <div className="space-y-2 md:hidden">
                                {auditLogs.map((log) => (
                                    <div
                                        key={log.id}
                                        className="rounded-xl border border-border-subtle bg-surface-muted/40 p-3 text-xs"
                                    >
                                        <div className="flex items-center justify-between gap-2">
                                            <span className="font-semibold text-navy uppercase">
                                                {log.event}
                                            </span>
                                            <span className="tabular-nums text-[11px] text-text-muted">
                                                {formatDateTime(log.created_at)}
                                            </span>
                                        </div>
                                        <p className="mt-1 truncate font-semibold text-text-primary">
                                            {log.email}
                                        </p>
                                        <p className="mt-0.5 text-[11px] text-text-muted">
                                            IP {log.ip_address || "—"} ·{" "}
                                            {log.note || "—"}
                                        </p>
                                    </div>
                                ))}
                            </div>

                            <div className="hidden overflow-x-auto md:block">
                                <table className="w-full text-left text-xs">
                                    <thead className="border-b border-border-subtle text-[11px] font-semibold text-text-muted">
                                        <tr>
                                            <th className="py-2 pr-3">Waktu</th>
                                            <th className="px-2 py-2">Email</th>
                                            <th className="px-2 py-2">Event</th>
                                            <th className="px-2 py-2">IP</th>
                                            <th className="py-2 pl-2">
                                                Catatan
                                            </th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-border-subtle">
                                        {auditLogs.map((log) => (
                                            <tr key={log.id}>
                                                <td className="tabular-nums py-2.5 pr-3 text-text-muted">
                                                    {formatDateTime(
                                                        log.created_at,
                                                    )}
                                                </td>
                                                <td className="px-2 py-2.5 font-semibold">
                                                    {log.email}
                                                </td>
                                                <td className="px-2 py-2.5 uppercase font-semibold text-navy">
                                                    {log.event}
                                                </td>
                                                <td className="px-2 py-2.5 font-mono text-[11px] text-text-muted">
                                                    {log.ip_address || "—"}
                                                </td>
                                                <td className="py-2.5 pl-2 text-text-muted">
                                                    {log.note || "—"}
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        </>
                    )}
                </SectionCard>
            </div>
        </>
    );
}
