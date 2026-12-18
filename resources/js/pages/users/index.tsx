import { Head, Link, router, useForm, usePage } from "@inertiajs/react";
import {
    KeyRound,
    ShieldAlert,
    ShieldCheck,
    Trash2,
    UserPlus,
} from "lucide-react";
import { useState } from "react";
import { RolePersonAvatar } from "@/components/owner-note-widgets";
import { SectionCard } from "@/components/ui";
import {
    AccessRequestsCard,
    PasswordHelpCard,
    PermissionMatrixCard,
} from "@/components/user-permissions";
import type {
    AccessRequestRow,
    PasswordHelpRow,
} from "@/components/user-permissions";
import { formatDateTime } from "@/lib/format";
import type {
    PermissionCode,
    PermissionOption,
    SharedProps,
    UserRoleCode,
} from "@/types";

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
    password_changed_at: string | null;
    created_at: string | null;
    permissions?: PermissionCode[];
    eligible_permissions?: PermissionCode[];
};

type AuditRow = {
    id: number;
    email: string;
    role: string | null;
    event: string;
    ip_address: string | null;
    user_agent: string | null;
    note: string | null;
    created_at: string | null;
};

type UsersPageProps = SharedProps & {
    users: UserRow[];
    auditLogs: AuditRow[];
    roleOptions: Array<{ value: UserRoleCode; label: string }>;
    currentUserId: number;
    permissionOptions?: PermissionOption[];
    accessRequests?: AccessRequestRow[];
    passwordHelp?: PasswordHelpRow[];
};

export default function UsersIndex() {
    const {
        auth,
        users,
        auditLogs,
        roleOptions,
        currentUserId,
        permissionOptions = [],
        accessRequests = [],
        passwordHelp = [],
    } = usePage<UsersPageProps>().props;

    const canManageUsers = Boolean(auth.user?.can_manage_users);
    const [resetTarget, setResetTarget] = useState<UserRow | null>(null);

    const createForm = useForm({
        name: "",
        email: "",
        role: "karyawan" as UserRoleCode,
        password: "",
        password_confirmation: "",
    });

    const resetForm = useForm({
        password: "",
        password_confirmation: "",
    });

    const submitCreate = (e: React.FormEvent) => {
        e.preventDefault();
        createForm.post("/users", {
            onSuccess: () => {
                createForm.reset();
                createForm.setData("role", "karyawan");
            },
        });
    };

    const submitReset = (e: React.FormEvent) => {
        e.preventDefault();
        if (!resetTarget) return;
        resetForm.post(`/users/${resetTarget.id}/reset-password`, {
            onSuccess: () => {
                resetForm.reset();
                setResetTarget(null);
            },
        });
    };

    const roleBadge = (role: UserRoleCode) => {
        switch (role) {
            case "administrator":
                return "border-navy/30 bg-navy text-white";
            case "owner":
                return "border-pink-200 bg-pink-50 text-pink-800";
            default:
                return "border-slate-200 bg-slate-100 text-slate-700";
        }
    };

    const eventBadge = (event: string) => {
        switch (event) {
            case "login_success":
            case "password_changed":
                return "border-emerald-200 bg-emerald-50 text-emerald-700";
            case "logout":
                return "border-slate-200 bg-slate-100 text-slate-700";
            case "captcha_failed":
            case "login_failed":
                return "border-amber-200 bg-amber-50 text-amber-800";
            default:
                return "border-rose-200 bg-rose-50 text-rose-700";
        }
    };

    return (
        <>
            <Head title="Akun Tim" />

            <div className="space-y-3.5">
                <div className="flex flex-wrap items-end justify-between gap-4">
                    <div>
                        <h1 className="text-xl font-semibold tracking-tight text-text-primary sm:text-2xl">
                            Akun Tim
                        </h1>
                    </div>
                    <Link
                        href="/account/security"
                        className="inline-flex justify-center items-center gap-1.5 rounded-lg border border-border-subtle bg-surface px-3.5 h-9 text-[13px] font-medium text-navy hover:border-navy"
                    >
                        <KeyRound className="h-3.5 w-3.5" />
                        Sandi Saya
                    </Link>
                </div>

                {/* Hak Akses 3 Role */}
                <div className="grid grid-cols-1 gap-3 md:grid-cols-3">
                    <div className="rounded-2xl border border-slate-300 bg-surface p-4">
                        <span className="inline-block rounded-lg bg-slate-800 px-2.5 py-0.5 text-[11px] font-semibold text-white">
                            Administrator
                        </span>
                        <p className="mt-2 text-xs text-text-muted">
                            Kelola akun, toko online, API Key, keamanan login.
                        </p>
                    </div>
                    <div className="rounded-2xl border border-indigo-200 bg-surface p-4">
                        <span className="inline-block rounded-lg bg-indigo-50 px-2.5 py-0.5 text-[11px] font-semibold text-navy">
                            Owner
                        </span>
                        <p className="mt-2 text-xs text-text-muted">
                            Pantau omzet, laporan penjualan, tugas staf, audit.
                        </p>
                    </div>
                    <div className="rounded-2xl border border-teal-200 bg-surface p-4">
                        <span className="inline-block rounded-lg bg-teal-50 px-2.5 py-0.5 text-[11px] font-semibold text-teal-800">
                            Karyawan
                        </span>
                        <p className="mt-2 text-xs text-text-muted">
                            Kerjakan tugas, kemas paket, cek stok gudang.
                        </p>
                    </div>
                </div>

                {/* Form Tambah Akun (Hanya Administrator) */}
                {canManageUsers && (
                    <SectionCard
                        title="Tambah Akun Pengguna Baru"
                        subtitle="Password wajib minimal 8 karakter dan mengandung kombinasi huruf serta angka"
                    >
                        <form
                            onSubmit={submitCreate}
                            className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-5"
                        >
                            <div>
                                <label className="mb-1 block text-xs font-semibold">
                                    Nama Lengkap
                                </label>
                                <input
                                    type="text"
                                    required
                                    value={createForm.data.name}
                                    onChange={(e) =>
                                        createForm.setData(
                                            "name",
                                            e.target.value,
                                        )
                                    }
                                    placeholder="Budi Santoso"
                                    className="w-full rounded-xl border border-border-subtle px-3 py-2 text-xs outline-none focus:border-navy"
                                />
                                {createForm.errors.name && (
                                    <p className="mt-1 text-[11px] text-danger">
                                        {createForm.errors.name}
                                    </p>
                                )}
                            </div>

                            <div>
                                <label className="mb-1 block text-xs font-semibold">
                                    Email Login
                                </label>
                                <input
                                    type="email"
                                    required
                                    value={createForm.data.email}
                                    onChange={(e) =>
                                        createForm.setData(
                                            "email",
                                            e.target.value,
                                        )
                                    }
                                    placeholder="staff@junso.id"
                                    className="w-full rounded-xl border border-border-subtle px-3 py-2 text-xs outline-none focus:border-navy"
                                />
                                {createForm.errors.email && (
                                    <p className="mt-1 text-[11px] text-danger">
                                        {createForm.errors.email}
                                    </p>
                                )}
                            </div>

                            <div>
                                <label className="mb-1 block text-xs font-semibold">
                                    Role Akses
                                </label>
                                <select
                                    value={createForm.data.role}
                                    onChange={(e) =>
                                        createForm.setData(
                                            "role",
                                            e.target.value as UserRoleCode,
                                        )
                                    }
                                    className="w-full rounded-xl border border-border-subtle bg-surface px-3 py-2 text-xs font-semibold outline-none focus:border-navy"
                                >
                                    {roleOptions.map((opt) => (
                                        <option
                                            key={opt.value}
                                            value={opt.value}
                                        >
                                            {opt.label}
                                        </option>
                                    ))}
                                </select>
                            </div>

                            <div>
                                <label className="mb-1 block text-xs font-semibold">
                                    Kata Sandi
                                </label>
                                <input
                                    type="password"
                                    required
                                    value={createForm.data.password}
                                    onChange={(e) =>
                                        createForm.setData(
                                            "password",
                                            e.target.value,
                                        )
                                    }
                                    placeholder="Min. 8 huruf + angka"
                                    className="w-full rounded-xl border border-border-subtle px-3 py-2 text-xs outline-none focus:border-navy"
                                />
                                {createForm.errors.password && (
                                    <p className="mt-1 text-[11px] text-danger">
                                        {createForm.errors.password}
                                    </p>
                                )}
                            </div>

                            <div className="flex flex-col justify-between gap-2">
                                <div>
                                    <label className="mb-1 block text-xs font-semibold">
                                        Konfirmasi Sandi
                                    </label>
                                    <input
                                        type="password"
                                        required
                                        value={
                                            createForm.data
                                                .password_confirmation
                                        }
                                        onChange={(e) =>
                                            createForm.setData(
                                                "password_confirmation",
                                                e.target.value,
                                            )
                                        }
                                        placeholder="Ulangi sandi"
                                        className="w-full rounded-xl border border-border-subtle px-3 py-2 text-xs outline-none focus:border-navy"
                                    />
                                </div>
                                <button
                                    type="submit"
                                    disabled={createForm.processing}
                                    className="inline-flex items-center justify-center gap-1.5 rounded-lg bg-navy px-3.5 h-9 text-[13px] font-medium text-white hover:bg-navy-hover disabled:opacity-60"
                                >
                                    <UserPlus className="h-3.5 w-3.5" />
                                    Buat Akun
                                </button>
                            </div>
                        </form>
                    </SectionCard>
                )}

                {/* Daftar Akun */}
                <SectionCard
                    title="Daftar Akun Terdaftar"
                    subtitle={
                        canManageUsers
                            ? "Administrator dapat mengganti role, nonaktifkan akses, atau reset kata sandi"
                            : "Mode baca Owner (pengaturan dan tambah user hanya oleh Administrator)"
                    }
                >
                    <div className="space-y-2.5 md:hidden">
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
                                                {u.id === currentUserId && (
                                                    <span className="ml-1.5 text-[11px] font-semibold text-navy">
                                                        (Anda)
                                                    </span>
                                                )}
                                            </p>
                                            <p className="truncate text-[11px] text-text-muted">
                                                {u.email}
                                            </p>
                                        </div>
                                    </div>
                                    <span
                                        className={`shrink-0 rounded-full border px-2 py-0.5 text-[11px] font-semibold ${
                                            u.is_active
                                                ? "border-emerald-200 bg-emerald-50 text-emerald-700"
                                                : "border-rose-200 bg-rose-50 text-rose-700"
                                        }`}
                                    >
                                        {u.is_active ? "Aktif" : "Nonaktif"}
                                    </span>
                                </div>

                                <div className="mt-2 flex flex-wrap items-center justify-between gap-2 text-[11px] text-text-muted">
                                    {canManageUsers &&
                                    u.id !== currentUserId ? (
                                        <select
                                            value={u.role}
                                            onChange={(e) =>
                                                router.patch(`/users/${u.id}`, {
                                                    name: u.name,
                                                    role: e.target.value,
                                                    is_active: u.is_active,
                                                })
                                            }
                                            className="rounded-lg border border-border-subtle bg-surface px-2 py-1 text-xs font-semibold text-text-primary outline-none focus:border-navy"
                                        >
                                            {roleOptions.map((opt) => (
                                                <option
                                                    key={opt.value}
                                                    value={opt.value}
                                                >
                                                    {opt.label}
                                                </option>
                                            ))}
                                        </select>
                                    ) : (
                                        <span
                                            className={`rounded-lg border px-2 py-0.5 text-[11px] font-semibold ${roleBadge(u.role)}`}
                                        >
                                            {u.role_label}
                                        </span>
                                    )}
                                    <span className="tabular-nums">
                                        {formatDateTime(u.last_login_at)}
                                    </span>
                                </div>

                                {canManageUsers && (
                                    <div className="mt-2.5 flex flex-wrap gap-1.5 border-t border-border-subtle pt-2">
                                        <button
                                            type="button"
                                            onClick={() => setResetTarget(u)}
                                            className="rounded-lg border border-border-subtle bg-surface px-2.5 py-1 text-[11px] font-semibold text-navy"
                                        >
                                            Reset Sandi
                                        </button>
                                        {u.id !== currentUserId && (
                                            <>
                                                <button
                                                    type="button"
                                                    onClick={() =>
                                                        router.patch(
                                                            `/users/${u.id}`,
                                                            {
                                                                name: u.name,
                                                                role: u.role,
                                                                is_active:
                                                                    !u.is_active,
                                                            },
                                                        )
                                                    }
                                                    className="rounded-lg border border-border-subtle bg-surface px-2.5 py-1 text-[11px] font-semibold text-text-muted"
                                                >
                                                    {u.is_active
                                                        ? "Nonaktifkan"
                                                        : "Aktifkan"}
                                                </button>
                                                <button
                                                    type="button"
                                                    onClick={() => {
                                                        if (
                                                            window.confirm(
                                                                `Hapus akun ${u.name}?`,
                                                            )
                                                        ) {
                                                            router.delete(
                                                                `/users/${u.id}`,
                                                            );
                                                        }
                                                    }}
                                                    className="rounded-lg border border-rose-200 px-2.5 py-1 text-[11px] font-semibold text-rose-600"
                                                >
                                                    Hapus
                                                </button>
                                            </>
                                        )}
                                    </div>
                                )}
                            </div>
                        ))}
                    </div>

                    <div className="hidden overflow-x-auto md:block">
                        <table className="w-full text-left text-xs">
                            <thead className="border-b border-border-subtle text-[11px] font-semibold text-text-muted">
                                <tr>
                                    <th className="py-2.5 pr-3">
                                        Nama Pengguna
                                    </th>
                                    <th className="px-2 py-2.5">Role</th>
                                    <th className="px-2 py-2.5">Status</th>
                                    <th className="px-2 py-2.5">
                                        Login Terakhir
                                    </th>
                                    {canManageUsers && (
                                        <th className="py-2.5 pl-2 text-right">
                                            Aksi
                                        </th>
                                    )}
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-border-subtle">
                                {users.map((u) => (
                                    <tr key={u.id}>
                                        <td className="py-3 pr-3">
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
                                                <div className="min-w-0">
                                                    <p className="font-semibold text-text-primary">
                                                        {u.name}
                                                        {u.id ===
                                                            currentUserId && (
                                                            <span className="ml-1.5 text-[11px] font-semibold text-navy">
                                                                (Anda)
                                                            </span>
                                                        )}
                                                    </p>
                                                    <p className="text-[11px] text-text-muted">
                                                        {u.email}
                                                    </p>
                                                </div>
                                            </div>
                                        </td>
                                        <td className="px-2 py-3">
                                            {canManageUsers &&
                                            u.id !== currentUserId ? (
                                                <select
                                                    value={u.role}
                                                    onChange={(e) =>
                                                        router.patch(
                                                            `/users/${u.id}`,
                                                            {
                                                                name: u.name,
                                                                role: e.target
                                                                    .value,
                                                                is_active:
                                                                    u.is_active,
                                                            },
                                                        )
                                                    }
                                                    className="rounded-lg border border-border-subtle bg-surface px-2 py-1 text-xs font-semibold outline-none focus:border-navy"
                                                >
                                                    {roleOptions.map((opt) => (
                                                        <option
                                                            key={opt.value}
                                                            value={opt.value}
                                                        >
                                                            {opt.label}
                                                        </option>
                                                    ))}
                                                </select>
                                            ) : (
                                                <span
                                                    className={`rounded-lg border px-2 py-0.5 text-[11px] font-semibold ${roleBadge(u.role)}`}
                                                >
                                                    {u.role_label}
                                                </span>
                                            )}
                                        </td>
                                        <td className="px-2 py-3">
                                            <span
                                                className={`rounded-full border px-2 py-0.5 text-[11px] font-semibold ${
                                                    u.is_active
                                                        ? "border-emerald-200 bg-emerald-50 text-emerald-700"
                                                        : "border-rose-200 bg-rose-50 text-rose-700"
                                                }`}
                                            >
                                                {u.is_active
                                                    ? "Aktif"
                                                    : "Nonaktif"}
                                            </span>
                                        </td>
                                        <td className="px-2 py-3 text-[11px] text-text-muted">
                                            <p>
                                                {formatDateTime(
                                                    u.last_login_at,
                                                )}
                                            </p>
                                            {u.last_login_ip && (
                                                <p className="font-mono text-[11px]">
                                                    IP {u.last_login_ip}
                                                </p>
                                            )}
                                        </td>
                                        {canManageUsers && (
                                            <td className="py-3 pl-2 text-right">
                                                <div className="inline-flex flex-wrap justify-end gap-1.5">
                                                    <button
                                                        type="button"
                                                        onClick={() =>
                                                            setResetTarget(u)
                                                        }
                                                        className="rounded-lg border border-border-subtle px-2.5 py-1 text-[11px] font-semibold text-navy hover:border-navy"
                                                    >
                                                        Reset Sandi
                                                    </button>
                                                    {u.id !== currentUserId && (
                                                        <>
                                                            <button
                                                                type="button"
                                                                onClick={() =>
                                                                    router.patch(
                                                                        `/users/${u.id}`,
                                                                        {
                                                                            name: u.name,
                                                                            role: u.role,
                                                                            is_active:
                                                                                !u.is_active,
                                                                        },
                                                                    )
                                                                }
                                                                className="rounded-lg border border-border-subtle px-2.5 py-1 text-[11px] font-semibold text-text-muted hover:text-text-primary"
                                                            >
                                                                {u.is_active
                                                                    ? "Nonaktifkan"
                                                                    : "Aktifkan"}
                                                            </button>
                                                            <button
                                                                type="button"
                                                                onClick={() => {
                                                                    if (
                                                                        window.confirm(
                                                                            `Hapus akun ${u.name}?`,
                                                                        )
                                                                    ) {
                                                                        router.delete(
                                                                            `/users/${u.id}`,
                                                                        );
                                                                    }
                                                                }}
                                                                className="rounded-lg border border-rose-200 px-2 py-1 text-rose-600 hover:bg-rose-50"
                                                                aria-label="Hapus akun"
                                                            >
                                                                <Trash2 className="h-3.5 w-3.5" />
                                                            </button>
                                                        </>
                                                    )}
                                                </div>
                                            </td>
                                        )}
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                </SectionCard>

                {/* Permintaan lupa kata sandi dari halaman login */}
                {canManageUsers && (
                    <PasswordHelpCard
                        requests={passwordHelp}
                        canManage={canManageUsers}
                        onReset={(userId) => {
                            const target = users.find((u) => u.id === userId);
                            if (target) setResetTarget(target);
                        }}
                    />
                )}

                {/* Permintaan akses dan izin ubah data */}
                <AccessRequestsCard
                    requests={accessRequests}
                    canDecide={canManageUsers}
                />
                {permissionOptions.length > 0 && (
                    <PermissionMatrixCard
                        users={users}
                        options={permissionOptions}
                        canManage={canManageUsers}
                    />
                )}

                {/* Audit Log Login dan Percobaan Gagal */}
                <SectionCard
                    title="Audit Log Keamanan Login"
                    subtitle="Mencatat setiap keberhasilan login, salah CAPTCHA, salah password, pemblokiran brute-force, dan perubahan sandi"
                    action={
                        <span className="inline-flex items-center gap-1 text-xs font-semibold text-navy">
                            <ShieldCheck className="h-4 w-4" />
                            40 Aktivitas Terbaru
                        </span>
                    }
                >
                    {auditLogs.length === 0 ? (
                        <p className="py-6 text-center text-xs text-text-muted">
                            Belum ada catatan aktivitas login.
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
                                            <span
                                                className={`rounded-md border px-2 py-0.5 text-[11px] font-semibold ${eventBadge(log.event)}`}
                                            >
                                                {log.event}
                                            </span>
                                            <span className="tabular-nums text-[11px] text-text-muted">
                                                {formatDateTime(log.created_at)}
                                            </span>
                                        </div>
                                        <p className="mt-1.5 truncate font-semibold text-text-primary">
                                            {log.email}
                                            {log.role && (
                                                <span className="ml-1.5 text-[11px] font-semibold text-navy">
                                                    ({log.role})
                                                </span>
                                            )}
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
                                            <th className="px-2 py-2">
                                                Akun dan Peran
                                            </th>
                                            <th className="px-2 py-2">
                                                Status
                                            </th>
                                            <th className="px-2 py-2">
                                                IP Address
                                            </th>
                                            <th className="py-2 pl-2">
                                                Keterangan
                                            </th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-border-subtle">
                                        {auditLogs.map((log) => (
                                            <tr key={log.id}>
                                                <td className="tabular-nums py-2.5 pr-3 whitespace-nowrap text-text-muted">
                                                    {formatDateTime(
                                                        log.created_at,
                                                    )}
                                                </td>
                                                <td className="px-2 py-2.5">
                                                    <span className="font-semibold text-text-primary">
                                                        {log.email}
                                                    </span>
                                                    {log.role && (
                                                        <span className="ml-1.5 text-[11px] font-semibold text-navy">
                                                            ({log.role})
                                                        </span>
                                                    )}
                                                </td>
                                                <td className="px-2 py-2.5">
                                                    <span
                                                        className={`rounded-md border px-2 py-0.5 text-[11px] font-semibold ${eventBadge(log.event)}`}
                                                    >
                                                        {log.event}
                                                    </span>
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

            {/* Modal Reset Password */}
            {resetTarget && (
                <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/50 p-4">
                    <form
                        onSubmit={submitReset}
                        className="max-h-[90dvh] w-full max-w-md overflow-y-auto rounded-2xl border border-border-subtle bg-surface p-5 shadow-xl sm:p-6"
                    >
                        <div className="flex items-center gap-2">
                            <ShieldAlert className="h-5 w-5 text-navy" />
                            <h3 className="text-sm font-semibold text-text-primary">
                                Reset Kata Sandi: {resetTarget.name}
                            </h3>
                        </div>
                        <p className="mt-1 text-xs text-text-muted">
                            Minimal 8 karakter dengan kombinasi huruf dan angka.
                        </p>

                        <div className="mt-4 space-y-3">
                            <div>
                                <label className="mb-1 block text-xs font-semibold">
                                    Kata Sandi Baru
                                </label>
                                <input
                                    type="password"
                                    required
                                    value={resetForm.data.password}
                                    onChange={(e) =>
                                        resetForm.setData(
                                            "password",
                                            e.target.value,
                                        )
                                    }
                                    className="w-full rounded-xl border border-border-subtle px-3 py-2 text-sm outline-none focus:border-navy"
                                />
                                {resetForm.errors.password && (
                                    <p className="mt-1 text-xs text-danger">
                                        {resetForm.errors.password}
                                    </p>
                                )}
                            </div>
                            <div>
                                <label className="mb-1 block text-xs font-semibold">
                                    Ulangi Kata Sandi Baru
                                </label>
                                <input
                                    type="password"
                                    required
                                    value={resetForm.data.password_confirmation}
                                    onChange={(e) =>
                                        resetForm.setData(
                                            "password_confirmation",
                                            e.target.value,
                                        )
                                    }
                                    className="w-full rounded-xl border border-border-subtle px-3 py-2 text-sm outline-none focus:border-navy"
                                />
                            </div>
                        </div>

                        <div className="mt-5 flex justify-end gap-2">
                            <button
                                type="button"
                                onClick={() => {
                                    setResetTarget(null);
                                    resetForm.reset();
                                }}
                                className="rounded-xl border border-border-subtle px-4 py-2 text-xs font-semibold text-text-muted"
                            >
                                Batal
                            </button>
                            <button
                                type="submit"
                                disabled={resetForm.processing}
                                className="rounded-xl bg-navy px-4 py-2 text-xs font-semibold text-white hover:bg-navy-hover"
                            >
                                Simpan Sandi Baru
                            </button>
                        </div>
                    </form>
                </div>
            )}
        </>
    );
}
