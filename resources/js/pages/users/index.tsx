import { Head, Link, router, useForm, usePage } from "@inertiajs/react";
import {
    KeyRound,
    Lock,
    LogOut,
    ShieldAlert,
    ShieldCheck,
    Sparkles,
    Trash2,
    UserPlus,
} from "lucide-react";
import { useCallback, useState } from "react";
import { PasswordInput } from "@/components/password-input";
import { UserStoryDialog } from "@/components/attendance/user-story-dialog";
import { RolePersonAvatar } from "@/components/owner-note-widgets";
import { SectionCard } from "@/components/ui";
import { useModalBehavior } from "@/hooks/use-modal-behavior";
import {
    AccessRequestsCard,
    PasswordHelpCard,
    PermissionMatrixCard,
} from "@/components/user-permissions";
import type {
    AccessRequestRow,
    PasswordHelpRow,
} from "@/components/user-permissions";
import { formatDateTime, humanAuditEvent } from "@/lib/format";
import {
    evaluatePasswordStrength,
    generateStrongPassword,
} from "@/lib/password-strength";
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
    password_health?: {
        score: number;
        label: string;
        needs_rotation: boolean;
        warnings: string[];
    };
    active_sessions_count?: number;
    created_at: string | null;
    permissions?: PermissionCode[];
    eligible_permissions?: PermissionCode[];
};

type SecuritySummary = {
    bcrypt_rounds: number;
    admin_count: number;
    unrotated_count: number;
    aging_count: number;
    failed_logins_24h: number;
    admin_failed_24h: number;
    session_lifetime_minutes: number;
    session_encrypt: boolean;
    admin_min_password: number;
    staff_min_password: number;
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
    securitySummary?: SecuritySummary;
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
        securitySummary,
        roleOptions,
        currentUserId,
        permissionOptions = [],
        accessRequests = [],
        passwordHelp = [],
    } = usePage<UsersPageProps>().props;

    const canManageUsers = Boolean(auth.user?.can_manage_users);
    const [resetTarget, setResetTarget] = useState<UserRow | null>(null);
    const [checkTarget, setCheckTarget] = useState<UserRow | null>(null);
    const [checkAdminPwd, setCheckAdminPwd] = useState("");
    const [checkCandidatePwd, setCheckCandidatePwd] = useState("");
    const [checkBusy, setCheckBusy] = useState(false);
    const [checkError, setCheckError] = useState<string | null>(null);
    const [checkResult, setCheckResult] = useState<{
        hash_algorithm: string;
        uses_weak_common: boolean;
        matches: boolean | null;
        password_health: {
            score: number;
            label: string;
            needs_rotation: boolean;
            warnings: string[];
        };
        password_changed_at: string | null;
    } | null>(null);
    const [adminConfirmAction, setAdminConfirmAction] = useState<{
        title: string;
        description: string;
        method: "patch" | "post" | "delete";
        url: string;
        payload?: Record<string, unknown>;
        danger?: boolean;
    } | null>(null);
    const [confirmAdminPwd, setConfirmAdminPwd] = useState("");
    const [confirmAdminErr, setConfirmAdminErr] = useState<string | null>(null);
    const [confirmSubmitting, setConfirmSubmitting] = useState(false);

    const closeResetModal = useCallback(() => setResetTarget(null), []);
    const closeAdminConfirm = useCallback(() => {
        setAdminConfirmAction(null);
        setConfirmAdminPwd("");
        setConfirmAdminErr(null);
    }, []);
    const closeCheckModal = useCallback(() => setCheckTarget(null), []);
    useModalBehavior(resetTarget !== null, closeResetModal);
    useModalBehavior(adminConfirmAction !== null, closeAdminConfirm);
    useModalBehavior(checkTarget !== null, closeCheckModal);

    const createForm = useForm({
        name: "",
        email: "",
        role: "karyawan" as UserRoleCode,
        password: "",
        password_confirmation: "",
        current_admin_password: "",
    });

    const resetForm = useForm({
        password: "",
        password_confirmation: "",
        current_admin_password: "",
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

    const openResetModal = (u: UserRow) => {
        resetForm.reset();
        resetForm.clearErrors();
        setResetTarget(u);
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

    const readXsrf = (): string => {
        const m = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);
        return m ? decodeURIComponent(m[1]) : "";
    };

    const [storyTarget, setStoryTarget] = useState<UserRow | null>(null);
    const hasStory = (u: UserRow) =>
        u.role === "karyawan" || u.role === "owner";

    const openCheckModal = (u: UserRow) => {
        setCheckTarget(u);
        setCheckAdminPwd("");
        setCheckCandidatePwd("");
        setCheckError(null);
        setCheckResult(null);
    };

    const submitCheckPassword = async (e: React.FormEvent) => {
        e.preventDefault();
        if (!checkTarget) return;
        setCheckBusy(true);
        setCheckError(null);
        try {
            const res = await fetch(
                `/users/${checkTarget.id}/check-password`,
                {
                    method: "POST",
                    headers: {
                        Accept: "application/json",
                        "Content-Type": "application/json",
                        "X-Requested-With": "XMLHttpRequest",
                        "X-XSRF-TOKEN": readXsrf(),
                    },
                    credentials: "same-origin",
                    body: JSON.stringify({
                        current_admin_password: checkAdminPwd,
                        candidate_password: checkCandidatePwd || null,
                    }),
                },
            );
            const data = await res.json();
            if (!res.ok) {
                const firstErr = data?.errors
                    ? (Object.values(data.errors)[0] as string[])?.[0]
                    : undefined;
                setCheckError(
                    firstErr ??
                        data?.message ??
                        "Pemeriksaan kata sandi gagal.",
                );
            } else {
                setCheckResult(data);
            }
        } catch {
            setCheckError("Gagal menghubungi server.");
        } finally {
            setCheckBusy(false);
        }
    };
    const [rowBusyId, setRowBusyId] = useState<number | null>(null);

    const submitAdminConfirm = (e: React.FormEvent) => {
        e.preventDefault();
        if (!adminConfirmAction) return;
        setConfirmSubmitting(true);
        setConfirmAdminErr(null);
        const body = {
            ...(adminConfirmAction.payload ?? {}),
            current_admin_password: confirmAdminPwd,
        };
        const opts = {
            preserveScroll: true,
            onSuccess: () => {
                setAdminConfirmAction(null);
                setConfirmAdminPwd("");
                setConfirmAdminErr(null);
            },
            onError: (errs: Record<string, string>) => {
                setConfirmAdminErr(
                    errs.current_admin_password ??
                        Object.values(errs)[0] ??
                        "Konfirmasi sandi Admin gagal.",
                );
            },
            onFinish: () => setConfirmSubmitting(false),
        };

        if (adminConfirmAction.method === "patch") {
            router.patch(adminConfirmAction.url, body as never, opts);
        } else if (adminConfirmAction.method === "post") {
            router.post(adminConfirmAction.url, body as never, opts);
        } else {
            router.delete(adminConfirmAction.url, { data: body, ...opts });
        }
    };

    const handleRoleChange = (u: UserRow, nextRole: UserRoleCode) => {
        if (nextRole === u.role) return;
        if (nextRole === "administrator" || u.role === "administrator") {
            setConfirmAdminPwd("");
            setConfirmAdminErr(null);
            setAdminConfirmAction({
                title: `Ubah Role ${u.name}`,
                description: `Konfirmasikan kata sandi Admin Anda untuk mengubah role ${u.name} menjadi ${nextRole}. Semua sesi akun tersebut akan dikeluarkan.`,
                method: "patch",
                url: `/users/${u.id}`,
                payload: {
                    name: u.name,
                    role: nextRole,
                    is_active: u.is_active,
                },
            });
            return;
        }
        if (rowBusyId === u.id) return;
        router.patch(
            `/users/${u.id}`,
            {
                name: u.name,
                role: nextRole,
                is_active: u.is_active,
            },
            {
                preserveScroll: true,
                onStart: () => setRowBusyId(u.id),
                onFinish: () => setRowBusyId(null),
            },
        );
    };

    const handleToggleActive = (u: UserRow) => {
        const nextActive = !u.is_active;
        if (!nextActive && (u.role === "administrator" || u.role === "owner")) {
            setConfirmAdminPwd("");
            setConfirmAdminErr(null);
            setAdminConfirmAction({
                title: `Nonaktifkan ${u.name}`,
                description: `Akun ${u.role_label} akan diblokir dan semua sesinya diputus. Masukkan kata sandi Admin Anda untuk konfirmasi.`,
                method: "patch",
                url: `/users/${u.id}`,
                payload: {
                    name: u.name,
                    role: u.role,
                    is_active: false,
                },
                danger: true,
            });
            return;
        }
        if (rowBusyId === u.id) return;
        router.patch(
            `/users/${u.id}`,
            {
                name: u.name,
                role: u.role,
                is_active: nextActive,
            },
            {
                preserveScroll: true,
                onStart: () => setRowBusyId(u.id),
                onFinish: () => setRowBusyId(null),
            },
        );
    };

    const handleDeleteUser = (u: UserRow) => {
        setConfirmAdminPwd("");
        setConfirmAdminErr(null);
        setAdminConfirmAction({
            title: `Hapus Akun ${u.name}`,
            description: `Akun ${u.name} (${u.email}) akan dihapus permanen. Masukkan kata sandi Admin Anda untuk melanjutkan.`,
            method: "delete",
            url: `/users/${u.id}`,
            danger: true,
        });
    };

    const handleRevokeUserSessions = (u: UserRow) => {
        if (
            (u.role === "administrator" || u.role === "owner") &&
            u.id !== currentUserId
        ) {
            setConfirmAdminPwd("");
            setConfirmAdminErr(null);
            setAdminConfirmAction({
                title: `Putus Semua Sesi ${u.name}`,
                description: `Semua perangkat yang login ke akun ${u.role_label} ini akan dikeluarkan paksa.`,
                method: "post",
                url: `/users/${u.id}/revoke-sessions`,
            });
            return;
        }
        if (rowBusyId === u.id) return;
        router.post(
            `/users/${u.id}/revoke-sessions`,
            {},
            {
                preserveScroll: true,
                onStart: () => setRowBusyId(u.id),
                onFinish: () => setRowBusyId(null),
            },
        );
    };

    const roleBadge = (role: UserRoleCode) => {
        switch (role) {
            case "administrator":
                return "border-navy/30 bg-navy text-white";
            case "owner":
                return "border-indigo-200 bg-indigo-50 text-navy";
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

            <div className="space-y-4 sm:space-y-6">
                <div className="junso-page-header flex flex-wrap items-end justify-between gap-x-6 gap-y-3 pb-1">
                    <div>
                        <h1 className="text-[18px] leading-[1.25] font-semibold tracking-[-0.02em] text-text-primary sm:text-[21px]">
                            Akun Tim
                        </h1>
                    </div>
                    <div className="junso-page-actions flex items-center gap-2">
                        <Link
                            href="/account/security"
                            className="inline-flex h-11 items-center justify-center gap-2 rounded-lg border border-border-subtle bg-surface px-3.5 text-[14px] font-medium text-text-primary transition-colors duration-150 hover:border-navy/35 hover:bg-surface-muted/70 sm:h-9 sm:text-[13.5px]"
                        >
                            <KeyRound className="h-4 w-4 text-navy" />
                            Sandi Saya
                        </Link>
                    </div>
                </div>

                {/* Panduan ringkas hak akses 3 role (bisa dibuka bila perlu) */}
                <details className="rounded-[10px] border border-border-subtle bg-surface">
                    <summary className="cursor-pointer list-none px-4 py-3 text-[13px] font-medium text-text-secondary transition-colors hover:text-navy sm:px-5">
                        Lihat ringkasan hak akses 3 peran (Administrator, Owner, Karyawan)
                    </summary>
                    <div className="grid grid-cols-1 gap-px border-t border-border-subtle bg-border-subtle md:grid-cols-3">
                        <div className="bg-surface p-4 sm:p-5">
                            <span className="inline-block rounded-md bg-navy px-2.5 py-0.5 text-[11.5px] font-medium text-white">
                                Administrator
                            </span>
                            <p className="mt-2 text-[13px] leading-relaxed text-text-secondary">
                                Kelola akun, toko online, API Key, dan keamanan login.
                            </p>
                        </div>
                        <div className="bg-surface p-4 sm:p-5">
                            <span className="inline-block rounded-md border border-navy/20 bg-navy/[0.06] px-2.5 py-0.5 text-[11.5px] font-medium text-navy">
                                Owner
                            </span>
                            <p className="mt-2 text-[13px] leading-relaxed text-text-secondary">
                                Pantau omzet, laporan penjualan, tugas staf, dan audit.
                            </p>
                        </div>
                        <div className="bg-surface p-4 sm:p-5">
                            <span className="inline-block rounded-md border border-border-subtle bg-surface-muted px-2.5 py-0.5 text-[11.5px] font-medium text-text-primary">
                                Karyawan
                            </span>
                            <p className="mt-2 text-[13px] leading-relaxed text-text-secondary">
                                Kerjakan tugas harian, kemas paket, dan cek stok gudang.
                            </p>
                        </div>
                    </div>
                </details>

                {securitySummary && (
                    <div className="grid grid-cols-2 gap-px overflow-hidden rounded-[10px] border border-border-subtle bg-border-subtle lg:grid-cols-4">
                        <div className="bg-surface p-4 sm:px-5">
                            <p className="text-[12px] font-medium text-text-muted">
                                Enkripsi Sandi
                            </p>
                            <p className="mt-1.5 text-[18px] font-semibold text-text-primary tabular-nums">
                                Bcrypt Cost {securitySummary.bcrypt_rounds}
                            </p>
                            <p className="mt-1 text-[12px] text-success">
                                Min. Admin {securitySummary.admin_min_password}{" "}
                                kar + simbol
                            </p>
                        </div>
                        <div className="bg-surface p-4 sm:px-5">
                            <p className="text-[12px] font-medium text-text-muted">
                                Akun Belum Ganti Sandi Awal
                            </p>
                            <p
                                className={`mt-1.5 text-[18px] font-semibold tabular-nums ${
                                    securitySummary.unrotated_count > 0
                                        ? "text-amber-700"
                                        : "text-success"
                                }`}
                            >
                                {securitySummary.unrotated_count} akun
                            </p>
                            <p className="mt-1 text-[12px] text-text-muted tabular-nums">
                                {securitySummary.aging_count} akun &gt; 90 hari
                            </p>
                        </div>
                        <div className="bg-surface p-4 sm:px-5">
                            <p className="text-[12px] font-medium text-text-muted">
                                Gagal Login (24 Jam)
                            </p>
                            <p
                                className={`mt-1.5 text-[18px] font-semibold tabular-nums ${
                                    securitySummary.admin_failed_24h > 0
                                        ? "text-danger"
                                        : "text-text-primary"
                                }`}
                            >
                                {securitySummary.failed_logins_24h} percobaan
                            </p>
                            <p className="mt-1 text-[12px] text-text-muted tabular-nums">
                                Ke akun Admin: {securitySummary.admin_failed_24h}x
                            </p>
                        </div>
                        <div className="bg-surface p-4 sm:px-5">
                            <p className="text-[12px] font-medium text-text-muted">
                                Proteksi Sesi dan Brute-Force
                            </p>
                            <p className="mt-1.5 text-[18px] font-semibold text-text-primary tabular-nums">
                                Maks. 6x / 15m (Admin)
                            </p>
                            <p className="mt-1 text-[12px] text-text-muted tabular-nums">
                                Timeout {securitySummary.session_lifetime_minutes}{" "}
                                mnt · Step-up aktif
                            </p>
                        </div>
                    </div>
                )}

                {/* Form Tambah Akun (Hanya Administrator) */}
                {canManageUsers && (
                    <SectionCard
                        title="Tambah Akun Pengguna Baru"
                        subtitle={
                            createForm.data.role === "administrator"
                                ? "Khusus Administrator: wajib minimal 12 karakter (huruf besar, kecil, angka, simbol) dan konfirmasi sandi Anda"
                                : "Password minimal 8 karakter (huruf dan angka); khusus Administrator minimal 12 karakter + simbol"
                        }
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
                                    className="w-full rounded-lg border border-border-subtle px-3 py-2 text-[14px] sm:text-[13px] outline-none focus:border-navy"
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
                                    className="w-full rounded-lg border border-border-subtle px-3 py-2 text-[14px] sm:text-[13px] outline-none focus:border-navy"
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
                                    className="w-full rounded-lg border border-border-subtle bg-surface px-3 py-2 text-[14px] sm:text-[13px] font-semibold outline-none focus:border-navy"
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
                                <div className="mb-1 flex items-center justify-between gap-1">
                                    <label className="block text-xs font-semibold">
                                        Kata Sandi
                                    </label>
                                    <button
                                        type="button"
                                        onClick={() => {
                                            const gen = generateStrongPassword(
                                                createForm.data.role ===
                                                    "administrator"
                                                    ? 16
                                                    : 12,
                                            );
                                            createForm.setData((prev) => ({
                                                ...prev,
                                                password: gen,
                                                password_confirmation: gen,
                                            }));
                                        }}
                                        className="inline-flex items-center gap-0.5 text-[10px] font-semibold text-navy hover:underline"
                                    >
                                        <Sparkles className="h-2.5 w-2.5" />
                                        Acak Kuat
                                    </button>
                                </div>
                                <PasswordInput
                                    required
                                    value={createForm.data.password}
                                    onChange={(e) =>
                                        createForm.setData(
                                            "password",
                                            e.target.value,
                                        )
                                    }
                                    placeholder={
                                        createForm.data.role === "administrator"
                                            ? "Min. 12 + simbol"
                                            : "Min. 8 huruf + angka"
                                    }
                                    className="w-full rounded-lg border border-border-subtle px-3 py-2 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                                />
                                {createForm.data.password.length > 0 && (() => {
                                    const st = evaluatePasswordStrength(
                                        createForm.data.password,
                                        createForm.data.role ===
                                            "administrator",
                                    );
                                    return (
                                        <p
                                            className={`mt-1 text-[10px] font-semibold ${
                                                st.ok
                                                    ? "text-emerald-700"
                                                    : "text-amber-700"
                                            }`}
                                        >
                                            {st.label}
                                            {st.hints.length > 0
                                                ? ` · ${st.hints[0]}`
                                                : ""}
                                        </p>
                                    );
                                })()}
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
                                    <PasswordInput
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
                                        className="w-full rounded-lg border border-border-subtle px-3 py-2 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                                    />
                                </div>
                                <button
                                    type="submit"
                                    disabled={createForm.processing}
                                    className="inline-flex h-9 items-center justify-center gap-1.5 rounded-lg bg-navy px-3.5 text-[13px] font-medium text-white hover:bg-navy-hover disabled:opacity-60"
                                >
                                    <UserPlus className="h-3.5 w-3.5" />
                                    Buat Akun
                                </button>
                            </div>

                            {createForm.data.role === "administrator" && (
                                <div className="rounded-xl border border-amber-200 bg-amber-50/70 p-3 sm:col-span-2 lg:col-span-5">
                                    <label className="mb-1 flex items-center gap-1.5 text-xs font-semibold text-amber-950">
                                        <Lock className="h-3.5 w-3.5" />
                                        Konfirmasi Kata Sandi Admin Anda (Wajib untuk menambah Administrator)
                                    </label>
                                    <PasswordInput
                                        required
                                        wrapperClassName="max-w-md"
                                        value={
                                            createForm.data
                                                .current_admin_password
                                        }
                                        onChange={(e) =>
                                            createForm.setData(
                                                "current_admin_password",
                                                e.target.value,
                                            )
                                        }
                                        placeholder="Masukkan kata sandi akun Administrator Anda saat ini..."
                                        className="w-full rounded-lg border border-amber-300 bg-white px-3 py-2 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                                    />
                                    {createForm.errors.current_admin_password && (
                                        <p className="mt-1 text-[11px] font-semibold text-rose-700">
                                            {
                                                createForm.errors
                                                    .current_admin_password
                                            }
                                        </p>
                                    )}
                                </div>
                            )}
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
                                                handleRoleChange(
                                                    u,
                                                    e.target
                                                        .value as UserRoleCode,
                                                )
                                            }
                                            className="rounded-lg border border-border-subtle bg-surface px-2 py-1 text-[14px] sm:text-[13px] font-semibold text-text-primary outline-none focus:border-navy"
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
                                        {hasStory(u) && (
                                            <button
                                                type="button"
                                                onClick={() => setStoryTarget(u)}
                                                className="rounded-lg border border-emerald-200 bg-emerald-50 px-2.5 py-1 text-[11px] font-semibold text-emerald-800"
                                            >
                                                Story
                                            </button>
                                        )}
                                        <button
                                            type="button"
                                            onClick={() => openCheckModal(u)}
                                            className="rounded-lg border border-indigo-200 bg-indigo-50 px-2.5 py-1 text-[11px] font-semibold text-navy"
                                        >
                                            Cek Sandi
                                        </button>
                                        <button
                                            type="button"
                                            onClick={() => openResetModal(u)}
                                            className="rounded-lg border border-border-subtle bg-surface px-2.5 py-1 text-[11px] font-semibold text-navy"
                                        >
                                            Reset Sandi
                                        </button>
                                        {u.id !== currentUserId && (
                                            <>
                                                <button
                                                    type="button"
                                                    onClick={() =>
                                                        handleToggleActive(u)
                                                    }
                                                    className="rounded-lg border border-border-subtle bg-surface px-2.5 py-1 text-[11px] font-semibold text-text-muted"
                                                >
                                                    {u.is_active
                                                        ? "Nonaktifkan"
                                                        : "Aktifkan"}
                                                </button>
                                                <button
                                                    type="button"
                                                    onClick={() =>
                                                        handleRevokeUserSessions(
                                                            u,
                                                        )
                                                    }
                                                    className="rounded-lg border border-border-subtle bg-surface px-2.5 py-1 text-[11px] font-semibold text-text-muted"
                                                >
                                                    Putus Sesi
                                                </button>
                                                <button
                                                    type="button"
                                                    onClick={() =>
                                                        handleDeleteUser(u)
                                                    }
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
                                                        handleRoleChange(
                                                            u,
                                                            e.target
                                                                .value as UserRoleCode,
                                                        )
                                                    }
                                                    className="rounded-lg border border-border-subtle bg-surface px-2 py-1 text-[14px] sm:text-[13px] font-semibold outline-none focus:border-navy"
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
                                            <div className="flex flex-wrap items-center gap-1">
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
                                                {u.password_health && (
                                                    <span
                                                        title={
                                                            u.password_health.warnings.join(
                                                                " · ",
                                                            ) || "Sandi sehat"
                                                        }
                                                        className={`rounded-full border px-2 py-0.5 text-[10px] font-semibold ${
                                                            u.password_health
                                                                .label ===
                                                            "Kuat"
                                                                ? "border-emerald-200 bg-emerald-50 text-emerald-700"
                                                                : u
                                                                        .password_health
                                                                        .label ===
                                                                    "Perlu Perhatian"
                                                                  ? "border-amber-200 bg-amber-50 text-amber-800"
                                                                  : "border-rose-200 bg-rose-50 text-rose-700"
                                                        }`}
                                                    >
                                                        Sandi:{" "}
                                                        {
                                                            u.password_health
                                                                .label
                                                        }
                                                    </span>
                                                )}
                                                {(u.active_sessions_count ??
                                                    0) > 0 && (
                                                    <span className="rounded-full border border-indigo-200 bg-indigo-50 px-2 py-0.5 text-[10px] font-semibold text-navy">
                                                        {
                                                            u.active_sessions_count
                                                        }{" "}
                                                        sesi
                                                    </span>
                                                )}
                                            </div>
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
                                                    {hasStory(u) && (
                                                        <button
                                                            type="button"
                                                            onClick={() =>
                                                                setStoryTarget(u)
                                                            }
                                                            className="rounded-lg border border-emerald-200 bg-emerald-50 px-2.5 py-1 text-[11px] font-semibold text-emerald-800 hover:border-emerald-500"
                                                        >
                                                            Story
                                                        </button>
                                                    )}
                                                    <button
                                                        type="button"
                                                        onClick={() =>
                                                            openCheckModal(u)
                                                        }
                                                        className="rounded-lg border border-indigo-200 bg-indigo-50 px-2.5 py-1 text-[11px] font-semibold text-navy hover:border-navy"
                                                    >
                                                        Cek Sandi
                                                    </button>
                                                    <button
                                                        type="button"
                                                        onClick={() =>
                                                            openResetModal(u)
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
                                                                    handleToggleActive(
                                                                        u,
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
                                                                onClick={() =>
                                                                    handleRevokeUserSessions(
                                                                        u,
                                                                    )
                                                                }
                                                                title="Keluarkan semua sesi login akun ini"
                                                                className="inline-flex items-center gap-1 rounded-lg border border-border-subtle px-2 py-1 text-[11px] font-semibold text-text-muted hover:border-navy hover:text-navy"
                                                            >
                                                                <LogOut className="h-3 w-3" />
                                                                <span>
                                                                    Putus Sesi
                                                                </span>
                                                            </button>
                                                            <button
                                                                type="button"
                                                                onClick={() =>
                                                                    handleDeleteUser(
                                                                        u,
                                                                    )
                                                                }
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
                            if (target) openResetModal(target);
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
                    subtitle="Mencatat login berhasil, salah CAPTCHA atau password, pemblokiran, dan perubahan sandi."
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
                                {auditLogs.map((log) => {
                                    const ev = humanAuditEvent(log.event);
                                    return (
                                        <div
                                            key={log.id}
                                            className="rounded-xl border border-border-subtle bg-surface-muted/40 p-3 text-xs"
                                        >
                                            <div className="flex items-center justify-between gap-2">
                                                <span
                                                    className={`rounded-md border px-2 py-0.5 text-[11px] font-semibold ${ev.tone}`}
                                                >
                                                    {ev.label}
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
                                    );
                                })}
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
                                        {auditLogs.map((log) => {
                                            const ev = humanAuditEvent(log.event);
                                            return (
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
                                                            className={`rounded-md border px-2 py-0.5 text-[11px] font-semibold ${ev.tone}`}
                                                        >
                                                            {ev.label}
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

            {storyTarget && (
                <UserStoryDialog
                    userId={storyTarget.id}
                    name={storyTarget.name}
                    onClose={() => setStoryTarget(null)}
                />
            )}

            {/* Modal Reset Password */}
            {resetTarget && (
                <div
                    role="dialog"
                    aria-modal="true"
                    aria-label="Reset Kata Sandi"
                    onClick={(e) => {
                        if (e.target === e.currentTarget) closeResetModal();
                    }}
                    className="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/50 p-4"
                >
                    <form
                        onSubmit={submitReset}
                        className="max-h-[90dvh] w-full max-w-md overflow-y-auto rounded-[12px] border border-border-subtle bg-surface p-5 shadow-lg sm:p-6"
                    >
                        <div className="flex items-center gap-2">
                            <ShieldAlert className="h-5 w-5 text-navy" />
                            <h3 className="text-sm font-semibold text-text-primary">
                                Reset Kata Sandi: {resetTarget.name}
                            </h3>
                        </div>
                        <p className="mt-1 text-xs text-text-muted">
                            {resetTarget.role === "administrator"
                                ? "Khusus Administrator: minimal 12 karakter (huruf besar, kecil, angka, simbol)."
                                : "Minimal 8 karakter dengan kombinasi huruf dan angka."}
                        </p>

                        <div className="mt-4 space-y-3">
                            <div>
                                <div className="mb-1 flex items-center justify-between">
                                    <label className="block text-xs font-semibold">
                                        Kata Sandi Baru
                                    </label>
                                    <button
                                        type="button"
                                        onClick={() => {
                                            const gen = generateStrongPassword(
                                                resetTarget.role ===
                                                    "administrator"
                                                    ? 16
                                                    : 12,
                                            );
                                            resetForm.setData((prev) => ({
                                                ...prev,
                                                password: gen,
                                                password_confirmation: gen,
                                            }));
                                        }}
                                        className="inline-flex items-center gap-1 text-[11px] font-semibold text-navy hover:underline"
                                    >
                                        <Sparkles className="h-3 w-3" />
                                        Buat Sandi Kuat
                                    </button>
                                </div>
                                <PasswordInput
                                    required
                                    value={resetForm.data.password}
                                    onChange={(e) =>
                                        resetForm.setData(
                                            "password",
                                            e.target.value,
                                        )
                                    }
                                    className="w-full rounded-lg border border-border-subtle px-3 py-2 text-sm outline-none focus:border-navy"
                                />
                                {resetForm.data.password.length > 0 && (() => {
                                    const st = evaluatePasswordStrength(
                                        resetForm.data.password,
                                        resetTarget.role === "administrator",
                                    );
                                    return (
                                        <p
                                            className={`mt-1 text-[11px] font-semibold ${
                                                st.ok
                                                    ? "text-emerald-700"
                                                    : "text-amber-700"
                                            }`}
                                        >
                                            {st.label}
                                            {st.hints.length > 0
                                                ? ` · Kurang: ${st.hints.join(", ")}`
                                                : ""}
                                        </p>
                                    );
                                })()}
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
                                <PasswordInput
                                    required
                                    value={resetForm.data.password_confirmation}
                                    onChange={(e) =>
                                        resetForm.setData(
                                            "password_confirmation",
                                            e.target.value,
                                        )
                                    }
                                    className="w-full rounded-lg border border-border-subtle px-3 py-2 text-sm outline-none focus:border-navy"
                                />
                                {resetForm.data.password_confirmation.length >
                                    0 &&
                                    resetForm.data.password_confirmation !==
                                        resetForm.data.password && (
                                        <p className="mt-1 text-[11px] font-semibold text-rose-700">
                                            Konfirmasi kata sandi tidak cocok.
                                        </p>
                                    )}
                            </div>

                            {(resetTarget.role === "administrator" ||
                                resetTarget.role === "owner") && (
                                <div className="rounded-xl border border-amber-200 bg-amber-50/70 p-3">
                                    <label className="mb-1 flex items-center gap-1.5 text-xs font-semibold text-amber-950">
                                        <Lock className="h-3.5 w-3.5" />
                                        Konfirmasi Kata Sandi Admin Anda *
                                    </label>
                                    <PasswordInput
                                        required
                                        value={
                                            resetForm.data
                                                .current_admin_password
                                        }
                                        onChange={(e) =>
                                            resetForm.setData(
                                                "current_admin_password",
                                                e.target.value,
                                            )
                                        }
                                        placeholder="Sandi akun Administrator Anda saat ini..."
                                        className="w-full rounded-lg border border-amber-300 bg-white px-3 py-2 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                                    />
                                    {resetForm.errors.current_admin_password && (
                                        <p className="mt-1 text-[11px] font-semibold text-rose-700">
                                            {
                                                resetForm.errors
                                                    .current_admin_password
                                            }
                                        </p>
                                    )}
                                </div>
                            )}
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

            {/* Modal Konfirmasi Sandi Admin untuk Aksi Kritis */}
            {adminConfirmAction && (
                <div
                    role="dialog"
                    aria-modal="true"
                    aria-label="Konfirmasi Kata Sandi Admin"
                    onClick={(e) => {
                        if (e.target === e.currentTarget) closeAdminConfirm();
                    }}
                    className="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/50 p-4"
                >
                    <form
                        onSubmit={submitAdminConfirm}
                        className="max-h-[90dvh] w-full max-w-md overflow-y-auto rounded-[12px] border border-border-subtle bg-surface p-5 shadow-lg sm:p-6"
                    >
                        <div className="flex items-center gap-2">
                            <Lock
                                className={`h-5 w-5 ${
                                    adminConfirmAction.danger
                                        ? "text-rose-600"
                                        : "text-navy"
                                }`}
                            />
                            <h3 className="text-sm font-semibold text-text-primary">
                                {adminConfirmAction.title}
                            </h3>
                        </div>
                        <p className="mt-1.5 text-xs text-text-muted">
                            {adminConfirmAction.description}
                        </p>

                        <div className="mt-4">
                            <label className="mb-1 block text-xs font-semibold">
                                Kata Sandi Admin Anda Saat Ini *
                            </label>
                            <PasswordInput
                                required
                                autoFocus
                                value={confirmAdminPwd}
                                onChange={(e) =>
                                    setConfirmAdminPwd(e.target.value)
                                }
                                placeholder="Masukkan sandi Admin untuk melanjutkan..."
                                className="w-full rounded-lg border border-border-subtle px-3 py-2 text-sm outline-none focus:border-navy"
                            />
                            {confirmAdminErr && (
                                <p className="mt-1 text-xs font-semibold text-rose-700">
                                    {confirmAdminErr}
                                </p>
                            )}
                        </div>

                        <div className="mt-5 flex justify-end gap-2">
                            <button
                                type="button"
                                onClick={() => {
                                    setAdminConfirmAction(null);
                                    setConfirmAdminPwd("");
                                    setConfirmAdminErr(null);
                                }}
                                className="rounded-xl border border-border-subtle px-4 py-2 text-xs font-semibold text-text-muted"
                            >
                                Batal
                            </button>
                            <button
                                type="submit"
                                disabled={confirmSubmitting}
                                className={`rounded-xl px-4 py-2 text-xs font-semibold text-white disabled:opacity-50 ${
                                    adminConfirmAction.danger
                                        ? "bg-rose-600 hover:bg-rose-700"
                                        : "bg-navy hover:bg-navy-hover"
                                }`}
                            >
                                {confirmSubmitting
                                    ? "Memverifikasi..."
                                    : "Konfirmasi dan Jalankan"}
                            </button>
                        </div>
                    </form>
                </div>
            )}

            {/* Modal Cek Sandi Akun (Khusus Administrator) */}
            {checkTarget && (
                <div
                    role="dialog"
                    aria-modal="true"
                    aria-label="Cek Kata Sandi"
                    onClick={(e) => {
                        if (e.target === e.currentTarget) closeCheckModal();
                    }}
                    className="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/50 p-4"
                >
                    <form
                        onSubmit={submitCheckPassword}
                        className="max-h-[90dvh] w-full max-w-md overflow-y-auto rounded-[12px] border border-border-subtle bg-surface p-5 shadow-lg sm:p-6"
                    >
                        <div className="flex items-center gap-2">
                            <KeyRound className="h-5 w-5 text-navy" />
                            <h3 className="text-sm font-semibold text-text-primary">
                                Cek Kata Sandi: {checkTarget.name}
                            </h3>
                        </div>
                        <p className="mt-1 text-xs text-text-muted">
                            {checkTarget.role_label} ({checkTarget.email}).
                            Untuk keamanan, kata sandi tersimpan sebagai hash{" "}
                            <span className="font-mono">bcrypt</span> satu arah.
                            Admin dapat menguji kecocokan sandi dan memeriksa
                            apakah akun memakai sandi bawaan/lemah.
                        </p>

                        <div className="mt-4 space-y-3">
                            <div>
                                <label className="mb-1 block text-xs font-semibold">
                                    Konfirmasi Kata Sandi Admin Anda *
                                </label>
                                <PasswordInput
                                    required
                                    value={checkAdminPwd}
                                    onChange={(e) =>
                                        setCheckAdminPwd(e.target.value)
                                    }
                                    placeholder="Masukkan sandi Administrator Anda..."
                                    className="w-full rounded-lg border border-border-subtle px-3 py-2 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                                />
                            </div>
                            <div>
                                <label className="mb-1 block text-xs font-semibold">
                                    Uji Kecocokan Kata Sandi Akun Ini (Opsional)
                                </label>
                                <PasswordInput
                                    value={checkCandidatePwd}
                                    onChange={(e) =>
                                        setCheckCandidatePwd(e.target.value)
                                    }
                                    placeholder="Isi sandi yang ingin dicek kecocokannya..."
                                    className="w-full rounded-lg border border-border-subtle px-3 py-2 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                                />
                            </div>

                            {checkError && (
                                <p className="rounded-lg bg-rose-50 px-3 py-2 text-xs font-semibold text-rose-700">
                                    {checkError}
                                </p>
                            )}

                            {checkResult && (
                                <div className="space-y-2 rounded-xl border border-border-subtle bg-surface-muted/40 p-3 text-xs">
                                    <div className="flex flex-wrap items-center justify-between gap-2">
                                        <span className="font-semibold text-text-primary">
                                            Algoritma Hash
                                        </span>
                                        <span className="font-mono text-[11px] font-semibold text-navy">
                                            {checkResult.hash_algorithm}
                                        </span>
                                    </div>
                                    <div className="flex flex-wrap items-center justify-between gap-2">
                                        <span className="font-semibold text-text-primary">
                                            Skor Keamanan
                                        </span>
                                        <span className="font-semibold">
                                            {checkResult.password_health.label}{" "}
                                            ({checkResult.password_health.score}
                                            /100)
                                        </span>
                                    </div>
                                    <div className="flex flex-wrap items-center justify-between gap-2">
                                        <span className="font-semibold text-text-primary">
                                            Cek Sandi Lemah/Umum
                                        </span>
                                        <span
                                            className={`font-semibold ${
                                                checkResult.uses_weak_common
                                                    ? "text-rose-700"
                                                    : "text-emerald-700"
                                            }`}
                                        >
                                            {checkResult.uses_weak_common
                                                ? "Terdeteksi memakai sandi lemah/bawaan (segera Reset!)"
                                                : "Aman · tidak memakai daftar sandi umum"}
                                        </span>
                                    </div>
                                    {checkResult.matches !== null && (
                                        <div className="flex flex-wrap items-center justify-between gap-2 border-t border-border-subtle pt-2">
                                            <span className="font-semibold text-text-primary">
                                                Hasil Uji Kecocokan
                                            </span>
                                            <span
                                                className={`rounded-full px-2 py-0.5 text-[11px] font-bold ${
                                                    checkResult.matches
                                                        ? "bg-emerald-100 text-emerald-800"
                                                        : "bg-rose-100 text-rose-700"
                                                }`}
                                            >
                                                {checkResult.matches
                                                    ? "Cocok dengan kata sandi akun"
                                                    : "Tidak cocok"}
                                            </span>
                                        </div>
                                    )}
                                    {checkResult.password_health.warnings
                                        .length > 0 && (
                                        <ul className="list-disc space-y-0.5 pl-4 text-[11px] text-amber-800">
                                            {checkResult.password_health.warnings.map(
                                                (w, idx) => (
                                                    <li key={idx}>{w}</li>
                                                ),
                                            )}
                                        </ul>
                                    )}
                                </div>
                            )}
                        </div>

                        <div className="mt-5 flex justify-end gap-2">
                            <button
                                type="button"
                                onClick={() => setCheckTarget(null)}
                                className="rounded-xl border border-border-subtle px-4 py-2 text-xs font-semibold text-text-muted"
                            >
                                Tutup
                            </button>
                            <button
                                type="submit"
                                disabled={checkBusy}
                                className="rounded-xl bg-navy px-4 py-2 text-xs font-semibold text-white hover:bg-navy-hover disabled:opacity-50"
                            >
                                {checkBusy ? "Memeriksa..." : "Periksa Sandi"}
                            </button>
                        </div>
                    </form>
                </div>
            )}
        </>
    );
}
