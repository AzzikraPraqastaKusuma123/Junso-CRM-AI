import { Head, Link, usePage } from "@inertiajs/react";
import { KeyRound, Search, ShieldCheck } from "lucide-react";
import { useMemo, useState } from "react";
import { RolePersonAvatar } from "@/components/owner-note-widgets";
import { PageHeader, SectionCard } from "@/components/ui";
import { formatDateTime } from "@/lib/format";
import type { SharedProps, UserRoleCode } from "@/types";

function humanAuditEvent(event: string): { label: string; tone: string } {
    switch (event) {
        case "login_success":
            return { label: "Berhasil Masuk", tone: "border-emerald-200 bg-emerald-50 text-emerald-800" };
        case "captcha_failed":
            return { label: "Salah CAPTCHA", tone: "border-amber-200 bg-amber-50 text-amber-800" };
        case "locked_out":
            return { label: "Terkunci Sementara", tone: "border-rose-200 bg-rose-50 text-rose-700" };
        case "login_failed":
            return { label: "Sandi Salah", tone: "border-rose-200 bg-rose-50 text-rose-700" };
        case "inactive_blocked":
            return { label: "Akun Nonaktif", tone: "border-rose-200 bg-rose-50 text-rose-700" };
        case "not_app_blocked":
            return { label: "Ditolak di Aplikasi HP", tone: "border-amber-200 bg-amber-50 text-amber-800" };
        case "password_changed":
            return { label: "Ganti Sandi", tone: "border-indigo-200 bg-indigo-50 text-navy" };
        case "logout":
            return { label: "Keluar", tone: "border-border-subtle bg-surface-muted text-text-secondary" };
        default:
            return {
                label: event.replace(/_/g, " "),
                tone: "border-border-subtle bg-surface-muted text-text-primary",
            };
    }
}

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
    const [auditQuery, setAuditQuery] = useState("");
    const [eventFilter, setEventFilter] = useState("all");

    const filteredLogs = useMemo(() => {
        const q = auditQuery.trim().toLowerCase();
        return auditLogs.filter((log) => {
            if (eventFilter === "alert" && !["login_failed", "captcha_failed", "locked_out", "inactive_blocked"].includes(log.event)) {
                return false;
            }
            if (eventFilter === "success" && log.event !== "login_success") {
                return false;
            }
            if (!q) return true;
            return (
                log.email.toLowerCase().includes(q) ||
                humanAuditEvent(log.event).label.toLowerCase().includes(q) ||
                (log.ip_address ?? "").toLowerCase().includes(q) ||
                (log.note ?? "").toLowerCase().includes(q)
            );
        });
    }, [auditLogs, auditQuery, eventFilter]);

    return (
        <>
            <Head title="Audit Keamanan Tim (Owner)" />

            <div className="space-y-4 sm:space-y-6">
                <PageHeader
                    title="Audit Login Tim"
                    actions={
                        <div className="flex flex-wrap items-center gap-2">
                            <Link
                                href="/owner"
                                className="inline-flex h-11 items-center justify-center rounded-lg border border-border-subtle bg-surface px-3.5 text-[13.5px] font-medium text-text-primary transition-colors duration-150 hover:bg-surface-muted sm:h-9"
                            >
                                ← Beranda
                            </Link>
                            <Link
                                href="/account/security"
                                className="inline-flex h-11 items-center justify-center gap-1.5 rounded-lg bg-navy px-3.5 text-[13.5px] font-medium text-white transition-colors duration-150 hover:bg-navy-hover sm:h-9"
                            >
                                <KeyRound className="h-4 w-4" />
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
                                    <span className="min-w-0 break-all tabular-nums">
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
                    title="Riwayat Keamanan Login"
                    subtitle="Catatan masuk, gagal sandi, dan penguncian otomatis akun tim."
                    action={
                        <div className="flex flex-wrap items-center gap-2">
                            <div className="relative w-full sm:w-52">
                                <Search className="pointer-events-none absolute top-1/2 left-2.5 h-3.5 w-3.5 -translate-y-1/2 text-text-muted" />
                                <input
                                    type="search"
                                    value={auditQuery}
                                    onChange={(e) => setAuditQuery(e.target.value)}
                                    placeholder="Cari email atau IP..."
                                    aria-label="Cari riwayat login"
                                    className="h-9 w-full rounded-lg border border-border-subtle bg-surface pr-3 pl-8 text-[13px] outline-none focus:border-navy sm:h-8"
                                />
                            </div>
                            <select
                                value={eventFilter}
                                onChange={(e) => setEventFilter(e.target.value)}
                                aria-label="Saring jenis aktivitas"
                                className="h-9 rounded-lg border border-border-subtle bg-surface px-2.5 text-[12.5px] outline-none focus:border-navy sm:h-8"
                            >
                                <option value="all">Semua aktivitas</option>
                                <option value="alert">Gagal / Terkunci</option>
                                <option value="success">Berhasil Masuk</option>
                            </select>
                        </div>
                    }
                >
                    {filteredLogs.length === 0 ? (
                        <p className="py-6 text-center text-xs text-text-muted">
                            {auditLogs.length === 0
                                ? "Belum ada riwayat otentikasi."
                                : "Tidak ada catatan yang cocok dengan filter."}
                        </p>
                    ) : (
                        <>
                            <div className="space-y-2 md:hidden">
                                {filteredLogs.map((log) => {
                                    const badge = humanAuditEvent(log.event);
                                    return (
                                        <div
                                            key={log.id}
                                            className="rounded-xl border border-border-subtle bg-surface-muted/40 p-3 text-xs"
                                        >
                                            <div className="flex items-center justify-between gap-2">
                                                <span
                                                    className={`rounded-md border px-2 py-0.5 text-[11px] font-semibold ${badge.tone}`}
                                                >
                                                    {badge.label}
                                                </span>
                                                <span className="tabular-nums text-[11px] text-text-muted">
                                                    {formatDateTime(log.created_at)}
                                                </span>
                                            </div>
                                            <p className="mt-1.5 truncate font-semibold text-text-primary">
                                                {log.email}
                                            </p>
                                            <p className="mt-0.5 text-[11px] text-text-muted">
                                                IP {log.ip_address || "—"}
                                                {log.note ? ` · ${log.note}` : ""}
                                            </p>
                                        </div>
                                    );
                                })}
                            </div>

                            <div className="hidden overflow-x-auto md:block">
                                <table className="w-full text-left text-xs">
                                    <thead className="border-b border-border-subtle text-[11px] font-semibold text-text-muted">
                                        <tr>
                                            <th className="py-2 pr-3">Waktu</th>
                                            <th className="px-2 py-2">Email</th>
                                            <th className="px-2 py-2">Status</th>
                                            <th className="px-2 py-2">IP</th>
                                            <th className="py-2 pl-2">
                                                Catatan
                                            </th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-border-subtle">
                                        {filteredLogs.map((log) => {
                                            const badge = humanAuditEvent(log.event);
                                            return (
                                                <tr key={log.id}>
                                                    <td className="tabular-nums py-2.5 pr-3 whitespace-nowrap text-text-muted">
                                                        {formatDateTime(
                                                            log.created_at,
                                                        )}
                                                    </td>
                                                    <td className="px-2 py-2.5 font-semibold">
                                                        {log.email}
                                                    </td>
                                                    <td className="px-2 py-2.5 whitespace-nowrap">
                                                        <span
                                                            className={`rounded-md border px-2 py-0.5 text-[11px] font-semibold ${badge.tone}`}
                                                        >
                                                            {badge.label}
                                                        </span>
                                                    </td>
                                                    <td className="px-2 py-2.5 font-mono text-[11px] text-text-muted">
                                                        {log.ip_address || "—"}
                                                    </td>
                                                    <td className="py-2.5 pl-2 text-text-muted">
                                                        {log.note || "—"}
                                                    </td>
                                                </tr>
                                            );
                                        })}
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
